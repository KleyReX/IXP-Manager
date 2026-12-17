<?php
/*
 * Copyright (C) 2026 KleyReX. All Rights Reserved.
 *
 * This file is part of IXP Manager.
 *
 * IXP Manager is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the Free
 * Software Foundation, version v2.0 of the License.
 *
 * IXP Manager is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
 * FITNESS FOR A PARTICULAR PURPOSE.  See the GNU General Public License for
 * more details.
 *
 * You should have received a copy of the GNU General Public License v2.0
 * along with IXP Manager.  If not, see:
 *
 * http://www.gnu.org/licenses/gpl-2.0.html
 */

declare(strict_types=1);

namespace Tests\Api\Provisioning\Webhooks;

use OSS_SNMP\MIBS\LAG;

use IXP\Models\{
    Switcher,
    SwitchPort
};

use Tests\Api\Provisioning\Concerns\{
    FakesSnmp,
    ScriptedSnmp
};
use Tests\Api\Provisioning\Webhooks\Concerns\UsesWebhooks;
use Tests\TestCase;

/**
 * What a receiver hears of POST switch/{switch}/snmp-poll: a switch_port.created for each port
 * the poll adds and a switch_port.updated for each port it renames - from the provisioning API,
 * with the caller's correlation id. A poll which finds nothing new, and a dry run, say nothing.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning\Webhooks
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class SnmpPollWebhookTest extends TestCase
{
    use FakesSnmp;
    use UsesWebhooks;

    private Switcher $switch;

    private SwitchPort $one;

    #[\Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->enableWebhooks();

        $this->switch = $this->snmpSwitch();
        $this->one    = $this->snmpPort( $this->switch, 1, 'Ethernet1' );
        $this->snmpPort( $this->switch, 2, 'Ethernet2' );
    }

    /**
     * The interfaces the switch reports: those of its ports, and changes.
     *
     * @param  array<int,array<string,mixed>>  $changes  by ifIndex
     *
     * @return array<int,array<string,mixed>>
     */
    private static function interfaces( array $changes = [] ): array
    {
        return array_replace( [ 1 => [ 'descr' => 'Ethernet1' ], 2 => [ 'descr' => 'Ethernet2' ] ], $changes );
    }

    public function testANewPortIsCreated(): void
    {
        $this->fakeSnmp( self::ifMib( self::interfaces( [ 3 => [ 'descr' => 'Ethernet3/1.501' ] ] ) ) );

        $id = $this->provisioningWith( 'POST', "switch/{$this->switch->id}/snmp-poll", [], [ 'X-Correlation-Id' => 'order-4711' ] )
            ->assertOk()->json( 'new.0.id' );

        $this->assertSame( [ 'switch_port.created' ], $this->eventTypes() );

        $event = $this->onlyEnvelope( 'switch_port.created' );

        $this->assertSame( [ 'type' => 'switch_port', 'id' => $id, 'member_id' => null ], $event[ 'resource' ] );
        $this->assertSame( 'Ethernet3/1.501', $event[ 'data' ][ 'name' ] );
        $this->assertSame( SwitchPort::TYPE_UNSET, $event[ 'data' ][ 'type' ] );
        $this->assertTrue( $event[ 'data' ][ 'free' ] );
        $this->assertSame( [], $event[ 'changes' ] );

        $this->assertSame( 'provisioning_api', $event[ 'origin' ][ 'channel' ] );
        $this->assertSame( 'api-v4-provisioning@switch-snmp-poll', $event[ 'origin' ][ 'route' ] );
        $this->assertSame( 'order-4711', $event[ 'origin' ][ 'correlation_id' ] );
        $this->assertSame( $this->apiKeyId(), $event[ 'origin' ][ 'api_key_id' ] );
    }

    public function testARenamedPortIsUpdated(): void
    {
        $this->fakeSnmp( self::ifMib( self::interfaces( [ 1 => [ 'descr' => 'Ethernet1/1' ] ] ) ) );

        $this->poll( $this->switch )->assertOk();

        $this->assertSame( [ 'switch_port.updated' ], $this->eventTypes() );

        $event = $this->onlyEnvelope( 'switch_port.updated' );

        $this->assertSame( $this->one->id, $event[ 'resource' ][ 'id' ] );
        $this->assertSame( [ [ 'path' => '/name', 'old' => 'Ethernet1', 'new' => 'Ethernet1/1' ] ], $event[ 'changes' ] );
        $this->assertSame( 'api-v4-provisioning@switch-snmp-poll', $event[ 'origin' ][ 'route' ] );
    }

    /**
     * The poll updates every port it finds - states, speed, the time of the poll - which no
     * receiver is told of: a poll which finds nothing new says nothing, a repeat neither.
     */
    public function testAPollWhichFindsNothingNewSaysNothing(): void
    {
        $this->fakeSnmp( self::ifMib( self::interfaces() ) );

        $this->poll( $this->switch )->assertOk()->assertJsonPath( 'counts.seen', 2 );
        $this->poll( $this->switch )->assertOk();

        $this->assertNotNull( $this->one->fresh()->lastSnmpPoll );
        $this->assertNoWebhooks();
    }

    public function testADryRunSaysNothing(): void
    {
        $this->fakeSnmp( self::ifMib( self::interfaces( [ 1 => [ 'descr' => 'Ethernet1/1' ], 3 => [ 'descr' => 'Ethernet3' ] ] ) ) );

        $this->poll( $this->switch, [ 'dry_run' => true ] )->assertOk()
            ->assertJsonPath( 'counts.new', 1 )
            ->assertJsonPath( 'counts.changed', 1 );

        $this->assertNoWebhooks();
    }

    /**
     * A poll which stopped after it had written - it is no transaction - tells of what it
     * wrote: the receiver hears of the port all the same. The switch reports the new interface
     * first, and stops answering while the poll reads it.
     */
    public function testAPollWhichStoppedTellsOfWhatItWrote(): void
    {
        $this->fakeSnmp( [ LAG::OID_LAG_AGGREGATE_OR_INDIVIDUAL => ScriptedSnmp::TIMEOUT ]
            + self::ifMib( [ 3 => [ 'descr' => 'Ethernet3' ] ] + self::interfaces() ) );

        $this->poll( $this->switch )->assertStatus( 503 )->assertJsonPath( 'reason', 'no_response' );

        $port = SwitchPort::where( 'switchid', $this->switch->id )->where( 'ifIndex', 3 )->firstOrFail();

        $this->assertSame( [ 'switch_port.created' ], $this->eventTypes() );
        $this->assertSame( $port->id, $this->onlyEnvelope( 'switch_port.created' )[ 'resource' ][ 'id' ] );
    }
}
