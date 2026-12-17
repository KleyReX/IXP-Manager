<?php

namespace Tests\Api\Provisioning;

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

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

use IXP\Models\{
    PhysicalInterface,
    SwitchPort
};

use IXP\Support\Provisioning\OrderablePorts;
use IXP\Support\Provisioning\Presenters\SwitchPortPresenter;

use Tests\Api\Provisioning\Concerns\ProvisionsConnections;
use Tests\TestCase;

/**
 * Which switch ports can be ordered: GET port/free, every write which takes a port, and the
 * `free` of a port's representation answer the same.
 *
 * An inactive port - taken out of service, or gone from the switch while the SNMP poll left
 * it in the database - was offered and accepted; and an installation which classifies its
 * member ports as peering had no way to keep the unset ports the poll adds from being sold.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class OrderablePortsTest extends TestCase
{
    use ProvisionsConnections;

    /**
     * CI data: a plain connection with one port on switch 1.
     */
    private const int PLAIN    = 3;
    private const int PLAIN_PI = 4;

    /**
     * The switch port ids GET port/free offers.
     *
     * @return array<int,int>
     */
    private function offered(): array
    {
        return array_column( $this->provisioning( 'GET', 'port/free?limit=1000' )->assertOk()->json( 'ports' ), 'switchport' );
    }

    /**
     * POST member/{cust}/connection on a port, the response.
     *
     * @param  SwitchPort  $sp
     *
     * @return TestResponse
     */
    private function order( SwitchPort $sp ): TestResponse
    {
        return $this->provisioning( 'POST', 'member/5/connection', [
            'vlanid'        => 1,
            'switch'        => $sp->switchid,
            'switchportid'  => $sp->id,
            'speed'         => 10000,
            'ipv4enabled'   => true,
            'ipv4address'   => 'auto',
            'ipv4hostname'  => 'orderable-test.example.com',
        ] );
    }

    /**
     * A free port on switch 1, given a type.
     *
     * @param  int  $type
     * @param  int  $skip
     *
     * @return SwitchPort
     */
    private function freePortOfType( int $type, int $skip = 0 ): SwitchPort
    {
        $sp = $this->freePort( 1, $skip );

        DB::table( 'switchport' )->where( 'id', $sp->id )->update( [ 'type' => $type ] );

        return $sp->fresh();
    }

    // ---- inactive ports ----------------------------------------------------------------------

    public function testAnInactivePortIsNotOffered(): void
    {
        $sp = $this->freePort( 1 );

        $this->assertContains( $sp->id, $this->offered() );

        DB::table( 'switchport' )->where( 'id', $sp->id )->update( [ 'active' => false ] );

        $this->assertNotContains( $sp->id, $this->offered() );
        $this->assertFalse( SwitchPortPresenter::isFree( $sp->fresh() ) );
    }

    public function testAnInactivePortCannotBeOrdered(): void
    {
        $sp = $this->freePort( 1 );

        DB::table( 'switchport' )->where( 'id', $sp->id )->update( [ 'active' => false ] );

        $this->order( $sp )
            ->assertStatus( 422 )
            ->assertJsonPath( 'message', "Switch port {$sp->name} is not active: it has been taken out of service, or no longer exists on the switch." );

        $this->assertNull( PhysicalInterface::where( 'switchportid', $sp->id )->first() );
    }

    public function testAnInactivePortCannotBeAddedToAConnectionNorMovedTo(): void
    {
        $sp = $this->freePort( 1 );

        DB::table( 'switchport' )->where( 'id', $sp->id )->update( [ 'active' => false ] );

        $this->provisioning( 'POST', 'connection/1/physical-interface', [ 'switch' => 1, 'switchportid' => $sp->id, 'speed' => 1000 ] )
            ->assertStatus( 422 )
            ->assertJsonPath( 'message', fn( $m ) => str_contains( $m, 'is not active' ) );

        $this->provisioning( 'POST', 'physical-interface/' . self::PLAIN_PI . '/move', [ 'switch' => 1, 'switchportid' => $sp->id ] )
            ->assertStatus( 422 )
            ->assertJsonPath( 'message', fn( $m ) => str_contains( $m, 'is not active' ) );

        $this->assertNull( PhysicalInterface::where( 'switchportid', $sp->id )->first() );
    }

    public function testAnInactivePortCannotBeOnboarded(): void
    {
        $sp = $this->freePort( 1 );

        DB::table( 'switchport' )->where( 'id', $sp->id )->update( [ 'active' => false ] );

        $this->provisioning( 'POST', 'onboarding', [
            'member'     => [
                'name'              => 'Orderable Test',
                'shortname'         => 'orderabletest',
                'abbreviatedName'   => 'orderabletest',
                'type'              => 1,
                'status'            => 1,
                'datejoin'          => '2026-01-01',
                'autsys'            => 65555,
            ],
            'connection' => [
                'vlanid'        => 1,
                'switch'        => 1,
                'switchportid'  => $sp->id,
                'speed'         => 10000,
                'ipv4enabled'   => true,
                'ipv4address'   => 'auto',
                'ipv4hostname'  => 'orderable-test.example.com',
            ],
        ] )
            ->assertStatus( 422 )
            ->assertJsonPath( 'message', fn( $m ) => str_contains( $m, 'is not active' ) );

        $this->assertDatabaseMissing( 'cust', [ 'shortname' => 'orderabletest' ] );
    }

    // ---- orderable types -----------------------------------------------------------------------

    /**
     * The default: unset and peering ports, as the web UI.
     */
    public function testUnsetAndPeeringPortsAreOrderableByDefault(): void
    {
        $unset   = $this->freePortOfType( SwitchPort::TYPE_UNSET );
        $peering = $this->freePortOfType( SwitchPort::TYPE_PEERING, 1 );

        $this->assertContains( $unset->id, $this->offered() );
        $this->assertContains( $peering->id, $this->offered() );

        $this->order( $unset )->assertStatus( 201 );
    }

    /**
     * An installation which classifies its member ports: only peering ports are offered and
     * accepted, and an unset port the SNMP poll added is neither.
     */
    public function testOnlyPeeringPortsWhenConfigured(): void
    {
        config( [ 'ixp_api.provisioning.orderable_port_types' => '1' ] );

        $unset   = $this->freePortOfType( SwitchPort::TYPE_UNSET );
        $peering = $this->freePortOfType( SwitchPort::TYPE_PEERING, 1 );

        $offered = $this->offered();

        $this->assertNotContains( $unset->id, $offered );
        $this->assertContains( $peering->id, $offered );
        $this->assertSame( [ SwitchPort::TYPE_PEERING ], array_values( array_unique(
            array_column( $this->provisioning( 'GET', 'port/free?limit=1000' )->json( 'ports' ), 'type' ) ) ) );

        $this->order( $unset )
            ->assertStatus( 422 )
            ->assertJsonPath( 'message', "Switch port {$unset->name} has type 0, which this installation does not offer for ordering (orderable types: 1)." );

        $this->assertFalse( SwitchPortPresenter::isFree( $unset->fresh() ) );

        $this->order( $peering )->assertStatus( 201 );
    }

    /**
     * Only member port types count: an infrastructure type is never orderable, whatever is
     * configured. Nothing configured is the default; a value with nothing usable in it is
     * peering only - a typo restricts ordering, rather than widening it to the default.
     */
    public function testTheConfiguredTypesAreLimitedToMemberPorts(): void
    {
        $cases = [
            '0,1'        => [ 0, 1 ],
            '1'          => [ 1 ],
            ' 1 , 3 '    => [ 1 ],
            '3,6,7'      => [ 1 ],
            ''           => [ 0, 1 ],
            ' '          => [ 0, 1 ],
            'peering'    => [ 1 ],
            '1;'         => [ 1 ],
            '1,1'        => [ 1 ],
            '1,0'        => [ 0, 1 ],
        ];

        foreach( $cases as $configured => $expected ) {
            config( [ 'ixp_api.provisioning.orderable_port_types' => $configured ] );
            $this->assertSame( $expected, OrderablePorts::types(), "configured '{$configured}'" );
        }

        config( [ 'ixp_api.provisioning.orderable_port_types' => '3' ] );

        $core = SwitchPort::where( 'type', SwitchPort::TYPE_CORE )->whereDoesntHave( 'physicalInterface' )->firstOrFail();

        $this->assertNotContains( $core->id, $this->offered() );
        $this->order( $core )->assertStatus( 422 );
    }

    /**
     * A typo where peering only was meant: an unset port the SNMP poll added is neither offered
     * nor accepted.
     */
    public function testAnUnusableSettingOffersPeeringPortsOnly(): void
    {
        config( [ 'ixp_api.provisioning.orderable_port_types' => 'peering' ] );

        $unset   = $this->freePortOfType( SwitchPort::TYPE_UNSET );
        $peering = $this->freePortOfType( SwitchPort::TYPE_PEERING, 1 );

        $this->assertNotContains( $unset->id, $this->offered() );
        $this->assertContains( $peering->id, $this->offered() );

        $this->order( $unset )
            ->assertStatus( 422 )
            ->assertJsonPath( 'message', "Switch port {$unset->name} has type 0, which this installation does not offer for ordering (orderable types: 1)." );
    }

    // ---- one predicate -----------------------------------------------------------------------------

    /**
     * Every port of the CI data, in every state the predicate looks at: GET port/free offers a
     * port exactly when its representation says `free`, and an order is refused for the rest.
     */
    public function testPortFreeAndTheRepresentationAgreeOnEveryPort(): void
    {
        DB::table( 'switchport' )->where( 'id', $this->freePort( 1 )->id )->update( [ 'active' => false ] );
        DB::table( 'switchport' )->where( 'id', $this->freePort( 2 )->id )->update( [ 'type' => null ] );

        foreach( [ '0,1', '1' ] as $types ) {
            config( [ 'ixp_api.provisioning.orderable_port_types' => $types ] );

            $offered = $this->offered();

            foreach( SwitchPort::with( SwitchPortPresenter::RELATIONS )->get() as $sp ) {
                $this->assertSame( in_array( $sp->id, $offered, true ), SwitchPortPresenter::isFree( $sp ),
                    "port {$sp->id} ({$sp->name}) with types {$types}" );
            }
        }
    }
}
