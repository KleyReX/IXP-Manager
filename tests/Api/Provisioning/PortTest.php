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

use IXP\Models\PatchPanel;
use IXP\Models\PatchPanelPort;
use IXP\Models\PhysicalInterface;
use IXP\Models\SwitchPort;
use IXP\Models\Switcher;

use Tests\Api\Provisioning\Concerns\ProvisionsConnections;
use Tests\TestCase;

/**
 * Test the read-only port discovery endpoints.
 *
 * The important assertions here are the negative ones: a port which is already in use, or
 * which belongs to the infrastructure rather than to a member, must never be offered to an
 * ordering system.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class PortTest extends TestCase
{
    use ProvisionsConnections;

    private function key(): static
    {
        return $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER );
    }

    public function testFreePortsExcludeThoseInUse(): void
    {
        $used = PhysicalInterface::whereNotNull( 'switchportid' )->first();
        $this->assertNotNull( $used, 'the CI dataset has no physical interface to test against' );

        $response = $this->key()->get( '/admin/api/v4/provisioning/port/free?limit=1000' );
        $response->assertStatus( 200 );

        $offered = array_column( $response->json( 'ports' ), 'switchport' );

        $this->assertNotContains(
            $used->switchportid,
            $offered,
            'a switch port which already has a physical interface was offered as free'
        );
    }

    /**
     * Core, management, monitor, fanout and reseller ports are infrastructure, not member
     * capacity - offering them would let a caller reassign the fabric.
     */
    public function testFreePortsOnlyOfferUnsetOrPeeringTypes(): void
    {
        $response = $this->key()->get( '/admin/api/v4/provisioning/port/free?limit=1000' );
        $response->assertStatus( 200 );

        foreach( $response->json( 'ports' ) as $port ) {
            $this->assertContains(
                $port[ 'type' ],
                [ SwitchPort::TYPE_UNSET, SwitchPort::TYPE_PEERING ],
                "port {$port['name']} on {$port['switch_name']} has type {$port['type']}, which must not be offered"
            );
        }
    }

    /**
     * A genuinely free port must actually appear, or the endpoint is uselessly conservative.
     */
    public function testAKnownFreePortIsOffered(): void
    {
        $free = SwitchPort::whereIn( 'type', [ SwitchPort::TYPE_UNSET, SwitchPort::TYPE_PEERING ] )
            ->whereDoesntHave( 'physicalInterface' )
            ->whereHas( 'switcher', fn( $q ) => $q->where( 'active', true ) )
            ->first();

        $this->assertNotNull( $free, 'the CI dataset has no free switch port to test against' );

        $response = $this->key()->get( '/admin/api/v4/provisioning/port/free?limit=1000' );

        $this->assertContains( $free->id, array_column( $response->json( 'ports' ), 'switchport' ) );
    }

    public function testFreePortsRespectLimit(): void
    {
        $response = $this->key()->get( '/admin/api/v4/provisioning/port/free?limit=2' );

        $response->assertStatus( 200 );
        $this->assertLessThanOrEqual( 2, count( $response->json( 'ports' ) ) );
    }

    public function testFreePortsRejectUnknownSwitch(): void
    {
        $this->key()->get( '/admin/api/v4/provisioning/port/free?switch=99999999' )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'switch' ] );
    }

    public function testSwitchListing(): void
    {
        $response = $this->key()->get( '/admin/api/v4/provisioning/switch' );

        $response->assertStatus( 200 );
        $response->assertJsonStructure( [ 'switches' => [ [ 'id', 'name', 'infrastructure' ] ] ] );
    }

    public function testInfrastructureListingIncludesVlans(): void
    {
        $response = $this->key()->get( '/admin/api/v4/provisioning/infrastructure' );

        $response->assertStatus( 200 );
        $response->assertJsonStructure( [ 'infrastructures' => [ [ 'id', 'name', 'vlans' ] ] ] );
    }

    /**
     * Cable switch ports to the ports of a new duplex fibre panel: the first one to a duplex
     * pair (ports 1 and 2), the others to ports 3, 4, ... Returns the patch panel port ids by
     * switch port id.
     *
     * @param  array<int,array{0:SwitchPort,1:int}>  $cabled  switch port and state
     *
     * @return array<int,int>
     */
    private function cable( array $cabled ): array
    {
        $ppId = DB::table( 'patch_panel' )->insertGetId( [
            'name' => 'PP-FREE', 'colo_reference' => 'COLO-PP-FREE', 'cable_type' => PatchPanel::CABLE_TYPE_SMF,
            'connector_type' => PatchPanel::CONNECTOR_TYPE_LC, 'port_prefix' => 'F', 'active' => 1, 'cabinet_id' => 1,
            'colo_pp_type' => PatchPanel::COLO_PP_TYPE_DUPLEX, 'chargeable' => 0, 'location_notes' => '',
        ] );

        $ids = [];
        $number = 1;

        foreach( $cabled as $i => [ $sp, $state ] ) {
            $ids[ $sp->id ] = DB::table( 'patch_panel_port' )->insertGetId( [
                'patch_panel_id' => $ppId, 'number' => $number++, 'state' => $state, 'switch_port_id' => $sp->id,
                'chargeable' => 2, 'internal_use' => 0, 'owned_by' => 0,
                'notes' => 'marker-free-notes', 'private_notes' => 'marker-free-private', 'loa_code' => 'markerFreeLoaCode',
            ] );

            if( $i === 0 ) {
                DB::table( 'patch_panel_port' )->insert( [
                    'patch_panel_id' => $ppId, 'number' => $number++, 'state' => PatchPanelPort::STATE_AVAILABLE,
                    'duplex_master_id' => $ids[ $sp->id ], 'chargeable' => 2, 'internal_use' => 0, 'owned_by' => 0,
                ] );
            }
        }

        return $ids;
    }

    /**
     * port/free, every port, by switch port id.
     *
     * @return array<int,array<string,mixed>>
     */
    private function freePorts(): array
    {
        return collect( $this->provisioning( 'GET', 'port/free?limit=1000' )->assertOk()->json( 'ports' ) )
            ->keyBy( 'switchport' )->all();
    }

    /**
     * Each port names the patch panel port it is cabled to, or null; cabling a port changes
     * neither the values nor the types nor the order of the fields before it.
     */
    public function testEachFreePortNamesItsPatchPanelPort(): void
    {
        $prewired  = $this->freePort( 1 );
        $available = $this->freePort( 2 );

        $before = $this->freePorts();
        $ppp    = $this->cable( [ [ $prewired, PatchPanelPort::STATE_PREWIRED ], [ $available, PatchPanelPort::STATE_AVAILABLE ] ] );
        $after  = $this->freePorts();

        $this->assertSame( array_keys( $before ), array_keys( $after ) );

        $switches = Switcher::all()->keyBy( 'id' );

        foreach( $after as $id => $port ) {
            $this->assertSame(
                [ 'switchport', 'name', 'type', 'switch', 'switch_name', 'infrastructure', 'patch_panel_port' ],
                array_keys( $port )
            );

            $sp = SwitchPort::find( $id );

            $this->assertSame( [
                'switchport'     => $sp->id,
                'name'           => $sp->name,
                'type'           => (int)$sp->type,
                'switch'         => $sp->switchid,
                'switch_name'    => $switches[ $sp->switchid ]->name,
                'infrastructure' => $switches[ $sp->switchid ]->infrastructure,
            ], array_slice( $port, 0, 6 ) );

            $this->assertSame( array_slice( $before[ $id ], 0, 6 ), array_slice( $port, 0, 6 ) );

            if( !isset( $ppp[ $id ] ) ) {
                $this->assertNull( $port[ 'patch_panel_port' ], "switch port {$id}" );
            }
        }

        $this->assertSame( [
            'id'                => $ppp[ $prewired->id ],
            'circuit_reference' => sprintf( 'PPP-%05d', $ppp[ $prewired->id ] ),
            'name'              => 'F1/F2 (Fibre, duplex port: 1)',
            'number'            => 1,
            'patch_panel'       => DB::table( 'patch_panel' )->where( 'name', 'PP-FREE' )->value( 'id' ),
            'patch_panel_name'  => 'PP-FREE',
            'state'             => PatchPanelPort::STATE_PREWIRED,
            'custid'            => null,
        ], $after[ $prewired->id ][ 'patch_panel_port' ] );

        $this->assertSame( 'F3', $after[ $available->id ][ 'patch_panel_port' ][ 'name' ] );
        $this->assertSame( PatchPanelPort::STATE_AVAILABLE, $after[ $available->id ][ 'patch_panel_port' ][ 'state' ] );

        $raw = $this->provisioning( 'GET', 'port/free?limit=1000' )->getContent();

        foreach( [ 'marker-free-notes', 'marker-free-private', 'markerFreeLoaCode', '"notes"', '"loa_code"' ] as $secret ) {
            $this->assertStringNotContainsString( $secret, $raw );
        }
    }

    /**
     * patch_panel_id is nullable, and a patch panel port without a panel - written to the
     * database directly, or left behind by an older version - is named by its number alone. One
     * such row must not cost every caller of port/free a 500: PatchPanelPort::name() reads the
     * panel's port prefix, of the port and of each of its duplex slaves.
     */
    public function testAPatchPanelPortWithoutAPanelIsNamedByItsNumber(): void
    {
        $alone  = $this->freePort( 1 );
        $master = $this->freePort( 2 );

        $loose = DB::table( 'patch_panel_port' )->insertGetId( [
            'patch_panel_id' => null, 'number' => 1, 'state' => PatchPanelPort::STATE_PREWIRED, 'switch_port_id' => $alone->id,
            'chargeable' => 2, 'internal_use' => 0, 'owned_by' => 0,
        ] );

        // a duplex pair whose slave has lost its panel
        $ppp = $this->cable( [ [ $master, PatchPanelPort::STATE_PREWIRED ] ] )[ $master->id ];
        DB::table( 'patch_panel_port' )->where( 'duplex_master_id', $ppp )->update( [ 'patch_panel_id' => null ] );

        $ports = $this->freePorts();

        $this->assertSame( [
            'id'                => $loose,
            'circuit_reference' => sprintf( 'PPP-%05d', $loose ),
            'name'              => '1',
            'number'            => 1,
            'patch_panel'       => null,
            'patch_panel_name'  => null,
            'state'             => PatchPanelPort::STATE_PREWIRED,
            'custid'            => null,
        ], $ports[ $alone->id ][ 'patch_panel_port' ] );

        $this->assertSame( '1', $ports[ $master->id ][ 'patch_panel_port' ][ 'name' ] );
        $this->assertSame( 'PP-FREE', $ports[ $master->id ][ 'patch_panel_port' ][ 'patch_panel_name' ] );
    }

    /**
     * The patch panel ports are loaded per switch, not per port.
     */
    public function testFreePortsTakeAFixedNumberOfQueriesWhateverIsCabled(): void
    {
        // a key's last_seen_at is written again whenever the second has changed since
        $this->freezeTime();

        $queries = function(): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->provisioning( 'GET', 'port/free?limit=1000' )->assertOk();
            DB::disableQueryLog();

            return count( DB::getQueryLog() );
        };

        // the first request of a key records when it was last seen; that is not the list's
        $this->provisioning( 'GET', 'ping' )->assertOk();

        $this->cable( [ [ $this->freePort( 1 ), PatchPanelPort::STATE_PREWIRED ] ] );
        $one = $queries();

        DB::table( 'patch_panel_port' )->whereNotNull( 'duplex_master_id' )->delete();
        DB::table( 'patch_panel_port' )->delete();
        DB::table( 'patch_panel' )->delete();

        $this->cable( array_map( fn( int $skip ) => [ $this->freePort( 1, $skip ), PatchPanelPort::STATE_PREWIRED ], range( 0, 5 ) ) );

        $this->assertSame( 6, count( array_filter( array_column( $this->freePorts(), 'patch_panel_port' ) ) ) );
        $this->assertSame( $one, $queries() );
    }

    public function testPortEndpointsRequireSuperuser(): void
    {
        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_CUSTADMIN )
            ->get( '/admin/api/v4/provisioning/port/free' )
            ->assertStatus( 403 );
    }
}
