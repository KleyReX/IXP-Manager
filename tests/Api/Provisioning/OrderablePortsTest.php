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

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

use IXP\Models\{
    PatchPanel,
    PatchPanelPort,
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
 * it in the database - is neither offered nor accepted; an installation which classifies its
 * member ports as peering can keep the unset ports the poll adds from being sold
 * (IXP_API_PROVISIONING_ORDERABLE_PORT_TYPES); and a port cabled to another member's
 * cross-connect, or to one which is not available for use, is neither offered nor accepted
 * either.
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
     * CI data: the member order() orders for, and another one.
     */
    private const int ORDERING = 5;
    private const int OTHER    = 2;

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
     * POST onboarding with a connection on a port, the response.
     *
     * @param  SwitchPort  $sp
     *
     * @return TestResponse
     */
    private function onboard( SwitchPort $sp ): TestResponse
    {
        return $this->provisioning( 'POST', 'onboarding', [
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
                'switch'        => $sp->switchid,
                'switchportid'  => $sp->id,
                'speed'         => 10000,
                'ipv4enabled'   => true,
                'ipv4address'   => 'auto',
                'ipv4hostname'  => 'orderable-test.example.com',
            ],
        ] );
    }

    /**
     * Cable a switch port to a patch panel port of a new patch panel, as the web UI's patch
     * panel port form does.
     *
     * @param  SwitchPort  $sp
     * @param  int         $state
     * @param  int|null    $custId  the member the patch panel port is allocated to
     *
     * @return int  the patch panel port's id
     */
    private function cable( SwitchPort $sp, int $state, ?int $custId ): int
    {
        $panel = DB::table( 'patch_panel' )->insertGetId( [
            'name' => "PP-ORDERABLE-{$sp->id}", 'colo_reference' => "COLO-{$sp->id}",
            'cable_type' => PatchPanel::CABLE_TYPE_SMF, 'connector_type' => PatchPanel::CONNECTOR_TYPE_LC,
            'port_prefix' => 'F', 'active' => 1, 'colo_pp_type' => 1, 'chargeable' => 0, 'location_notes' => '',
            'created_at' => now(), 'updated_at' => now(),
        ] );

        return DB::table( 'patch_panel_port' )->insertGetId( [
            'patch_panel_id' => $panel, 'number' => 1, 'state' => $state, 'customer_id' => $custId,
            'switch_port_id' => $sp->id, 'chargeable' => 2, 'internal_use' => 0, 'owned_by' => 0,
            'created_at' => now(), 'updated_at' => now(),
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
            // a key such as '1' is an int by now; env() and the config file give a string
            config( [ 'ixp_api.provisioning.orderable_port_types' => (string)$configured ] );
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

    // ---- patch panel ports -------------------------------------------------------------------

    /**
     * An offboarding releases a member's ports and leaves its cross-connects allocated until
     * somebody ceases them. Offered at once and accepted for the next member, such a port would
     * get that member's connection configured on a cable which still leads to the old member's
     * router.
     */
    public function testAPortCabledToAnotherMembersCrossConnectIsNeitherOfferedNorAccepted(): void
    {
        $sp  = $this->freePort( 1 );
        $ppp = $this->cable( $sp, PatchPanelPort::STATE_CONNECTED, self::OTHER );

        $this->assertNotContains( $sp->id, $this->offered() );

        $this->order( $sp )
            ->assertStatus( 422 )
            ->assertJsonPath( 'message', sprintf( 'Switch port %s is cabled to patch panel port PPP-%05d, which is '
                . 'allocated to another member (state Connected).', $sp->name, $ppp ) );

        $this->onboard( $sp )
            ->assertStatus( 422 )
            ->assertJsonPath( 'message', fn( $m ) => str_contains( $m, 'which is allocated to another member' ) );

        $this->assertNull( PhysicalInterface::where( 'switchportid', $sp->id )->first() );
        $this->assertDatabaseMissing( 'cust', [ 'shortname' => 'orderabletest' ] );
    }

    /**
     * The member a cross-connect is allocated to can order the port it is cabled to - in
     * whatever state the cross-connect is: an operator who prepared it in the web UI before the
     * order arrives has usually left it awaiting the cross-connect.
     */
    public function testAPortCabledToTheOrderingMembersCrossConnectIsAccepted(): void
    {
        $sp = $this->freePort( 1 );
        $this->cable( $sp, PatchPanelPort::STATE_AWAITING_XCONNECT, self::ORDERING );

        // GET port/free knows no member, so it offers the port to nobody:
        $this->assertNotContains( $sp->id, $this->offered() );

        $this->order( $sp )->assertStatus( 201 );
    }

    /**
     * Adding a port to a connection and moving one apply the gate for the connection's member:
     * its own cross-connect is accepted, another member's is not.
     */
    public function testAPortOfTheConnectionsMembersCrossConnectCanBeAddedAndMovedTo(): void
    {
        $own   = $this->freePort( 1 );
        $other = $this->freePort( 1, 1 );
        $moved = $this->freePort( 1, 2 );

        // connection 1 is HEAnet's (OTHER), the plain connection PCH DNS's (member 3):
        $this->cable( $own, PatchPanelPort::STATE_AWAITING_XCONNECT, self::OTHER );
        $this->cable( $other, PatchPanelPort::STATE_AWAITING_XCONNECT, self::ORDERING );
        $this->cable( $moved, PatchPanelPort::STATE_CONNECTED, 3 );

        $this->provisioning( 'POST', 'connection/1/physical-interface', [ 'switch' => 1, 'switchportid' => $other->id, 'speed' => 1000 ] )
            ->assertStatus( 422 )
            ->assertJsonPath( 'message', fn( $m ) => str_contains( $m, 'which is allocated to another member' ) );

        $this->provisioning( 'POST', 'connection/1/physical-interface', [ 'switch' => 1, 'switchportid' => $own->id, 'speed' => 1000 ] )
            ->assertStatus( 201 );

        $this->provisioning( 'POST', 'physical-interface/' . self::PLAIN_PI . '/move', [ 'switch' => 1, 'switchportid' => $other->id ] )
            ->assertStatus( 422 )
            ->assertJsonPath( 'message', fn( $m ) => str_contains( $m, 'which is allocated to another member' ) );

        $this->provisioning( 'POST', 'physical-interface/' . self::PLAIN_PI . '/move', [ 'switch' => 1, 'switchportid' => $moved->id ] )
            ->assertOk();

        $this->assertNull( PhysicalInterface::where( 'switchportid', $other->id )->first() );
    }

    /**
     * A prewired port - cabled to a patch panel port allocated to nobody - is what prewiring is
     * for: it is offered and accepted. One which is out of use is neither.
     */
    public function testAPrewiredPortIsOrderableAndABrokenOneIsNot(): void
    {
        $prewired = $this->freePort( 1 );
        $broken   = $this->freePort( 1, 1 );

        $this->cable( $prewired, PatchPanelPort::STATE_PREWIRED, null );
        $ppp = $this->cable( $broken, PatchPanelPort::STATE_BROKEN, null );

        $offered = $this->offered();

        $this->assertContains( $prewired->id, $offered );
        $this->assertNotContains( $broken->id, $offered );

        $this->order( $broken )
            ->assertStatus( 422 )
            ->assertJsonPath( 'message', sprintf( 'Switch port %s is cabled to patch panel port PPP-%05d, which is '
                . 'not available for use (state Broken).', $broken->name, $ppp ) );

        $this->order( $prewired )->assertStatus( 201 );
    }

    /**
     * A port without a patch panel port is not affected - whatever its type, peering included.
     */
    public function testAPortWithoutPatchPanelPortIsUnaffected(): void
    {
        $peering = $this->freePortOfType( SwitchPort::TYPE_PEERING );

        $this->assertNull( $peering->patchPanelPort );
        $this->assertContains( $peering->id, $this->offered() );

        $this->order( $peering )->assertStatus( 201 );
    }

    /**
     * Every state, for a patch panel port allocated to another member, to the member ordering
     * and to nobody: GET port/free and the gate of an order agree, but for the ordering
     * member's own cross-connect, which only the gate knows about.
     */
    public function testWhichPatchPanelPortsStandInTheWay(): void
    {
        $sp  = $this->freePort( 1 );
        $ppp = $this->cable( $sp, PatchPanelPort::STATE_AVAILABLE, null );

        foreach( array_keys( PatchPanelPort::$STATES ) as $state ) {
            foreach( [ null, self::OTHER, self::ORDERING ] as $custId ) {
                DB::table( 'patch_panel_port' )->where( 'id', $ppp )->update( [ 'state' => $state, 'customer_id' => $custId ] );

                $case      = "state {$state}, allocated to " . ( $custId ?? 'nobody' );
                $available = in_array( $state, PatchPanelPort::$AVAILABLE_STATES, true );
                $offered   = in_array( $sp->id, $this->offered(), true );
                $accepted  = OrderablePorts::rejection( $sp->fresh(), self::ORDERING ) === null;

                $this->assertSame( $custId === null && $available, $offered, "offered: {$case}" );
                $this->assertSame( $custId === self::ORDERING || ( $custId === null && $available ), $accepted, "accepted: {$case}" );
            }
        }
    }

    // ---- one predicate -----------------------------------------------------------------------------

    /**
     * Every port of the CI data, in every state the predicate looks at - a cross-connect cabled
     * to it included: GET port/free offers a port exactly when its representation says `free`,
     * and an order is refused for the rest.
     */
    public function testPortFreeAndTheRepresentationAgreeOnEveryPort(): void
    {
        DB::table( 'switchport' )->where( 'id', $this->freePort( 1 )->id )->update( [ 'active' => false ] );
        DB::table( 'switchport' )->where( 'id', $this->freePort( 2 )->id )->update( [ 'type' => null ] );

        $this->cable( $this->freePort( 1, 1 ), PatchPanelPort::STATE_CONNECTED, self::OTHER );
        $this->cable( $this->freePort( 1, 2 ), PatchPanelPort::STATE_BROKEN, null );
        $this->cable( $this->freePort( 2, 1 ), PatchPanelPort::STATE_PREWIRED, null );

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
