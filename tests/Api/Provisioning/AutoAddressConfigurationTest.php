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

namespace Tests\Api\Provisioning;

use Illuminate\Testing\TestResponse;

use IXP\Models\{
    Customer,
    VirtualInterface,
    VlanInterface
};

use Tests\Api\Provisioning\Concerns\SecondVlan;
use Tests\TestCase;

/**
 * A broken exclusion list for "auto" (IXP_API_PROVISIONING_AUTO_IP_EXCLUDE) at every endpoint
 * which allocates: 503 with a reason, nothing written - and explicit addresses still work.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class AutoAddressConfigurationTest extends TestCase
{
    use SecondVlan;
    use VlanInterfaceFixtures;

    public function setUp(): void
    {
        parent::setUp();

        $this->moveVlan2BesideVlan1();
    }

    private function breakTheList(): void
    {
        config( [ 'ixp_api.provisioning.auto_ip.exclude' => '10.1.0.0/28,10.1.0.5/24' ] );
    }

    private function assertUnavailable( TestResponse $response ): void
    {
        $response->assertStatus( 503 )
            ->assertJsonPath( 'reason', 'auto_ip_exclude_invalid' )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, "'10.1.0.5/24'" ) );
    }

    public function testANewConnection(): void
    {
        $cust = $this->createMember( 'autocfgconn' );
        $sp   = $this->freeSwitchPort( 1 );

        $this->breakTheList();

        $payload = [
            'vlanid' => 1, 'switch' => $sp->switchid, 'switchportid' => $sp->id, 'speed' => 10000,
            'ipv4enabled' => true, 'ipv4address' => 'auto', 'ipv4hostname' => 'autocfg.example.com',
        ];

        $this->assertUnavailable( $this->withKey()->postJson( self::BASE . "/member/{$cust->id}/connection", $payload ) );
        $this->assertSame( 0, VirtualInterface::where( 'custid', $cust->id )->count(), 'a connection was created' );

        $explicit = $this->freeAddress( 1 );

        $this->withKey()->postJson( self::BASE . "/member/{$cust->id}/connection", array_merge( $payload, [ 'ipv4address' => $explicit->address ] ) )
            ->assertStatus( 201 )
            ->assertJsonPath( 'connection.vlan_interfaces.0.ipv4address', $explicit->address );
    }

    public function testANewAndAChangedVlanInterface(): void
    {
        $vi = $this->createConnection( 'autocfgvli' );

        $this->breakTheList();

        $this->assertUnavailable( $this->addVlanInterface( $vi ) );
        $this->assertSame( 1, $vi->vlanInterfaces()->count(), 'a VLAN interface was created' );

        $vli = $vi->vlanInterfaces()->firstOrFail();

        $this->assertUnavailable( $this->patchVlanInterface( $vli, [ 'ipv6enabled' => true, 'ipv6address' => 'auto',
            'ipv6hostname' => 'autocfgvli.example.com' ] ) );
        $this->assertNull( VlanInterface::findOrFail( $vli->id )->ipv6addressid );

        // "auto" for a family which has an address keeps it, and needs no allocation:
        $this->patchVlanInterface( $vli, [ 'ipv4address' => 'auto' ] )->assertStatus( 200 );
    }

    public function testAnOnboarding(): void
    {
        $sp = $this->freeSwitchPort( 1 );

        $this->breakTheList();

        $this->assertUnavailable( $this->withKey()->postJson( self::BASE . '/onboarding', [
            'reference'  => 'autocfg-1',
            'member'     => [
                'name' => 'Auto Config Test', 'shortname' => 'autocfgonb', 'abbreviatedName' => 'autocfgonb',
                'type' => Customer::TYPE_FULL, 'status' => Customer::STATUS_NORMAL, 'datejoin' => '2026-01-01',
                'autsys' => 65553,
            ],
            'connection' => [
                'vlanid' => 1, 'switch' => $sp->switchid, 'switchportid' => $sp->id, 'speed' => 10000,
                'ipv4enabled' => true, 'ipv4address' => 'auto', 'ipv4hostname' => 'autocfgonb.example.com',
            ],
        ] ) );

        $this->assertNull( Customer::where( 'shortname', 'autocfgonb' )->first(), 'the order was not rolled back' );
    }
}
