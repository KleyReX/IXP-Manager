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

use IXP\Models\{
    Aggregators\PatchPanelPortAggregator,
    PatchPanel,
    PatchPanelPort
};

use Tests\Api\Provisioning\Concerns\ProvisionsConnections;
use Tests\TestCase;

/**
 * GET patch-panel, GET patch-panel/{pp} and GET patch-panel-port.
 *
 * The CI dataset has no patch panels. fixtures() adds a second facility with a rack, and three
 * panels:
 *
 *   PP-A  active, SMF/LC, duplex, in the new rack:
 *         A1+A2 a duplex pair, the master connected for HEAnet and cabled to a switch port;
 *         A3+A4 a duplex pair, the master prewired to a switch port on switch 2 - the slave
 *               left "available", as the web UI leaves it;
 *         A5 available; A6 awaiting cease for PCH DNS.
 *   PP-B  active, UTP/RJ45, simplex, in the CI rack: B1 available, B2 broken.
 *   PP-C  inactive, SMF/LC, in the new rack: C1 prewired to a switch port.
 *
 * RefreshDatabase rolls all of it back.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class PatchPanelTest extends TestCase
{
    use ProvisionsConnections;

    private const int HEANET   = 2;
    private const int PCH_DNS  = 3;

    /**
     * Text which must never appear in a response.
     */
    private const array SECRETS = [
        'notes'          => 'marker-ppp-notes-7f3a',
        'private_notes'  => 'marker-ppp-private-9c1e',
        'loa_code'       => 'markerLoaCode5b2d0000000',
        'file'           => 'marker-ppp-file-4e8b.pdf',
        'location_notes' => 'marker-pp-location-2a6c',
    ];

    /**
     * The fields of a patch panel, in order.
     */
    private const array PANEL_FIELDS = [
        'id', 'name', 'active', 'rack', 'facility', 'colo_reference', 'cable_type', 'connector_type',
        'colo_pp_type', 'port_prefix', 'chargeable', 'installation_date', 'u_position', 'mounted_at', 'ports',
        'created_at', 'updated_at',
    ];

    /**
     * The fields of a patch panel port, in order.
     */
    private const array PORT_FIELDS = [
        'id', 'circuit_reference', 'name', 'number', 'patch_panel', 'patch_panel_name', 'state', 'custid',
        'available_for_use', 'patch_panel_active', 'rack', 'facility', 'cable_type', 'connector_type',
        'switchport', 'switchport_name', 'switch', 'switch_name', 'duplex_slaves', 'internal_use', 'chargeable',
        'owned_by', 'description', 'colo_circuit_ref', 'colo_billing_ref', 'ticket_ref', 'assigned_at',
        'connected_at', 'cease_requested_at', 'ceased_at', 'last_state_change', 'created_at', 'updated_at',
    ];

    /**
     * @var array<string,int>
     */
    private array $ids = [];

    // ---- fixtures ------------------------------------------------------------------------------

    private function panel( string $name, array $values ): int
    {
        return $this->ids[ $name ] = DB::table( 'patch_panel' )->insertGetId( array_merge( [
            'name' => $name, 'colo_reference' => "COLO-{$name}", 'cable_type' => PatchPanel::CABLE_TYPE_SMF,
            'connector_type' => PatchPanel::CONNECTOR_TYPE_LC, 'port_prefix' => 'F', 'active' => 1,
            'colo_pp_type' => PatchPanel::COLO_PP_TYPE_DUPLEX, 'chargeable' => 0, 'location_notes' => '',
            'created_at' => '2026-01-05 10:00:00', 'updated_at' => '2026-01-05 10:00:00',
        ], $values ) );
    }

    private function port( string $name, string $panel, int $number, int $state, array $values = [] ): int
    {
        return $this->ids[ $name ] = DB::table( 'patch_panel_port' )->insertGetId( array_merge( [
            'patch_panel_id' => $this->ids[ $panel ], 'number' => $number, 'state' => $state, 'chargeable' => 2,
            'internal_use' => 0, 'owned_by' => 0, 'created_at' => '2026-01-05 10:00:00', 'updated_at' => '2026-01-05 10:00:00',
        ], $values ) );
    }

    /**
     * The panels and ports described above. Returns the ids by name - also `facility`, `rack`,
     * and the switch ports `spA1`, `spA3` and `spC1`.
     *
     * @return array<string,int>
     */
    private function fixtures(): array
    {
        $this->ids[ 'facility' ] = DB::table( 'location' )->insertGetId( [
            'name' => 'Patch Panel Test Facility', 'shortname' => 'pptestfac', 'created_at' => now(), 'updated_at' => now(),
        ] );

        $this->ids[ 'rack' ] = DB::table( 'cabinet' )->insertGetId( [
            'locationid' => $this->ids[ 'facility' ], 'name' => 'Patch Panel Test Rack', 'created_at' => now(), 'updated_at' => now(),
        ] );

        $this->ids[ 'spA1' ] = $this->freePort( 1 )->id;
        $this->ids[ 'spA3' ] = $this->freePort( 2 )->id;
        $this->ids[ 'spC1' ] = $this->freePort( 1, 1 )->id;

        $this->panel( 'PP-A', [
            'cabinet_id' => $this->ids[ 'rack' ], 'installation_date' => '2025-03-01', 'u_position' => 40,
            'mounted_at' => PatchPanel::MOUNTED_AT_REAR, 'location_notes' => self::SECRETS[ 'location_notes' ],
        ] );
        $this->panel( 'PP-B', [
            'cabinet_id' => 1, 'cable_type' => PatchPanel::CABLE_TYPE_UTP, 'connector_type' => PatchPanel::CONNECTOR_TYPE_RJ45,
            'colo_pp_type' => PatchPanel::COLO_PP_TYPE_SIMPLEX, 'port_prefix' => 'P',
        ] );
        $this->panel( 'PP-C', [ 'cabinet_id' => $this->ids[ 'rack' ], 'active' => 0 ] );

        $this->port( 'A1', 'PP-A', 1, PatchPanelPort::STATE_CONNECTED, [
            'customer_id' => self::HEANET, 'switch_port_id' => $this->ids[ 'spA1' ], 'chargeable' => PatchPanelPort::CHARGEABLE_YES,
            'owned_by' => PatchPanelPort::OWNED_IXP, 'colo_circuit_ref' => 'XC-4711', 'colo_billing_ref' => 'BILL-17',
            'ticket_ref' => 'TICKET-99', 'description' => 'Uplink HEAnet', 'assigned_at' => '2026-01-10',
            'connected_at' => '2026-01-12', 'last_state_change' => '2026-01-12',
            'notes' => self::SECRETS[ 'notes' ], 'private_notes' => self::SECRETS[ 'private_notes' ], 'loa_code' => self::SECRETS[ 'loa_code' ],
        ] );
        $this->port( 'A2', 'PP-A', 2, PatchPanelPort::STATE_AVAILABLE, [ 'duplex_master_id' => $this->ids[ 'A1' ] ] );
        $this->port( 'A3', 'PP-A', 3, PatchPanelPort::STATE_PREWIRED, [
            'switch_port_id' => $this->ids[ 'spA3' ], 'description' => '', 'ticket_ref' => '', 'colo_circuit_ref' => '',
            'assigned_at' => '0000-00-00',
        ] );
        $this->port( 'A4', 'PP-A', 4, PatchPanelPort::STATE_AVAILABLE, [ 'duplex_master_id' => $this->ids[ 'A3' ] ] );
        $this->port( 'A5', 'PP-A', 5, PatchPanelPort::STATE_AVAILABLE, [ 'chargeable' => 0 ] );
        $this->port( 'A6', 'PP-A', 6, PatchPanelPort::STATE_AWAITING_CEASE, [ 'customer_id' => self::PCH_DNS ] );
        $this->port( 'B1', 'PP-B', 1, PatchPanelPort::STATE_AVAILABLE );
        $this->port( 'B2', 'PP-B', 2, PatchPanelPort::STATE_BROKEN );
        $this->port( 'C1', 'PP-C', 1, PatchPanelPort::STATE_PREWIRED, [ 'switch_port_id' => $this->ids[ 'spC1' ] ] );

        DB::table( 'patch_panel_port_file' )->insert( [
            'patch_panel_port_id' => $this->ids[ 'A1' ], 'name' => self::SECRETS[ 'file' ], 'type' => 'application/pdf',
            'uploaded_at' => now(), 'uploaded_by' => 'travis', 'size' => 1234, 'is_private' => 1,
            'storage_location' => 'ppp/' . self::SECRETS[ 'file' ], 'created_at' => now(), 'updated_at' => now(),
        ] );

        return $this->ids;
    }

    // ---- helpers -------------------------------------------------------------------------------

    /**
     * The panel names GET patch-panel lists for a query string.
     *
     * @return array<int,string>
     */
    private function panelNames( string $query = '' ): array
    {
        return array_column( $this->provisioning( 'GET', 'patch-panel' . $query )->assertOk()->json( 'patch_panels' ), 'name' );
    }

    /**
     * The fixture names of the ports GET patch-panel-port lists for a query string, in order.
     *
     * @return array<int,string>
     */
    private function portNames( string $query = '' ): array
    {
        $byId = array_flip( $this->ids );

        return array_map( fn( int $id ) => $byId[ $id ] ?? "id {$id}",
            array_column( $this->provisioning( 'GET', 'patch-panel-port' . $query )->assertOk()->json( 'patch_panel_ports' ), 'id' ) );
    }

    // ---- patch panels --------------------------------------------------------------------------

    /**
     * The active panels by default, by name; `active=0` the others, `active=all` every one.
     */
    public function testPanelsAreListedActiveOnlyByDefault(): void
    {
        $this->fixtures();

        $this->assertSame( [ 'PP-A', 'PP-B' ], $this->panelNames() );
        $this->assertSame( [ 'PP-A', 'PP-B' ], $this->panelNames( '?active=1' ) );
        $this->assertSame( [ 'PP-C' ], $this->panelNames( '?active=0' ) );
        $this->assertSame( [ 'PP-A', 'PP-B', 'PP-C' ], $this->panelNames( '?active=all' ) );
    }

    public function testPanelFilters(): void
    {
        $ids = $this->fixtures();

        $this->assertSame( [ 'PP-A' ], $this->panelNames( "?facility={$ids['facility']}" ) );
        $this->assertSame( [ 'PP-A', 'PP-C' ], $this->panelNames( "?facility={$ids['facility']}&active=all" ) );
        $this->assertSame( [ 'PP-B' ], $this->panelNames( '?facility=1' ) );
        $this->assertSame( [ 'PP-A', 'PP-C' ], $this->panelNames( "?rack={$ids['rack']}&active=all" ) );
        $this->assertSame( [ 'PP-B' ], $this->panelNames( '?cable_type=' . PatchPanel::CABLE_TYPE_UTP ) );
        $this->assertSame( [ 'PP-A', 'PP-C' ], $this->panelNames( '?connector_type=' . PatchPanel::CONNECTOR_TYPE_LC . '&active=all' ) );
        $this->assertSame( [], $this->panelNames( '?cable_type=' . PatchPanel::CABLE_TYPE_MMF ) );
    }

    /**
     * Every field, in order; the single panel is the list entry, an inactive one included.
     */
    public function testAPanelsRepresentation(): void
    {
        $ids = $this->fixtures();

        $listed = $this->provisioning( 'GET', 'patch-panel' )->assertOk()->json( 'patch_panels.0' );

        $this->assertSame( self::PANEL_FIELDS, array_keys( $listed ) );
        $this->assertSame( [
            'id'                => $ids[ 'PP-A' ],
            'name'              => 'PP-A',
            'active'            => true,
            'rack'              => $ids[ 'rack' ],
            'facility'          => $ids[ 'facility' ],
            'colo_reference'    => 'COLO-PP-A',
            'cable_type'        => PatchPanel::CABLE_TYPE_SMF,
            'connector_type'    => PatchPanel::CONNECTOR_TYPE_LC,
            'colo_pp_type'      => PatchPanel::COLO_PP_TYPE_DUPLEX,
            'port_prefix'       => 'F',
            'chargeable'        => 0,
            'installation_date' => '2025-03-01',
            'u_position'        => 40,
            'mounted_at'        => PatchPanel::MOUNTED_AT_REAR,
            // a duplex pair counts once: A1, A3, A5 and A6, of which A3, A5 and A6 are available for use
            'ports'             => [ 'total' => 4, 'available_for_use' => 3 ],
            'created_at'        => '2026-01-05T10:00:00+00:00',
            'updated_at'        => '2026-01-05T10:00:00+00:00',
        ], $listed );

        $this->provisioning( 'GET', "patch-panel/{$ids['PP-A']}" )->assertOk()->assertExactJson( [ 'patch_panel' => $listed ] );

        $this->provisioning( 'GET', "patch-panel/{$ids['PP-C']}" )->assertOk()
            ->assertJsonPath( 'patch_panel.active', false )
            ->assertJsonPath( 'patch_panel.ports', [ 'total' => 1, 'available_for_use' => 1 ] );
    }

    /**
     * `ports` counts in the unit of the port list: what GET patch-panel-port reports as
     * `total` for the panel, and for its ports available for use.
     */
    public function testThePortCountsAreThoseOfThePortList(): void
    {
        $this->fixtures();

        foreach( $this->provisioning( 'GET', 'patch-panel?active=all' )->json( 'patch_panels' ) as $panel ) {
            $this->assertSame( $panel[ 'ports' ][ 'total' ],
                $this->provisioning( 'GET', "patch-panel-port?patch_panel={$panel['id']}&active=all" )->json( 'total' ), $panel[ 'name' ] );
            $this->assertSame( $panel[ 'ports' ][ 'available_for_use' ],
                $this->provisioning( 'GET', "patch-panel-port?patch_panel={$panel['id']}&active=all&available=1" )->json( 'total' ), $panel[ 'name' ] );
        }
    }

    // ---- patch panel ports ---------------------------------------------------------------------

    /**
     * Master and simplex ports of the active panels, by id; never a duplex slave.
     */
    public function testPortsAreListedWithoutDuplexSlavesAndInactivePanels(): void
    {
        $this->fixtures();

        $this->assertSame( [ 'A1', 'A3', 'A5', 'A6', 'B1', 'B2' ], $this->portNames() );
        $this->assertSame( [ 'C1' ], $this->portNames( '?active=0' ) );
        $this->assertSame( [ 'A1', 'A3', 'A5', 'A6', 'B1', 'B2', 'C1' ], $this->portNames( '?active=all' ) );

        // a panel which is inactive, without active: nothing - its ports need active=0 or all
        $this->assertSame( [], $this->portNames( "?patch_panel={$this->ids['PP-C']}" ) );
    }

    public function testPortFilters(): void
    {
        $ids = $this->fixtures();

        $cases = [
            '?state=' . PatchPanelPort::STATE_AVAILABLE                         => [ 'A5', 'B1' ],
            '?state=' . PatchPanelPort::STATE_PREWIRED                          => [ 'A3' ],
            '?state=' . PatchPanelPort::STATE_PREWIRED . '&active=all'          => [ 'A3', 'C1' ],
            '?state=' . PatchPanelPort::STATE_AWAITING_CEASE                    => [ 'A6' ],
            '?available=1'                                                      => [ 'A3', 'A5', 'A6', 'B1' ],
            '?available=0'                                                      => [ 'A1', 'B2' ],
            "?switchport={$ids['spA1']}"                                        => [ 'A1' ],
            '?switch=2'                                                         => [ 'A3' ],
            '?switch=1&active=all'                                              => [ 'A1', 'C1' ],
            '?member=' . self::HEANET                                           => [ 'A1' ],
            '?member=' . self::PCH_DNS                                          => [ 'A6' ],
            "?facility={$ids['facility']}"                                      => [ 'A1', 'A3', 'A5', 'A6' ],
            '?rack=1'                                                           => [ 'B1', 'B2' ],
            "?patch_panel={$ids['PP-B']}"                                       => [ 'B1', 'B2' ],
            '?cable_type=' . PatchPanel::CABLE_TYPE_UTP                         => [ 'B1', 'B2' ],
            '?connector_type=' . PatchPanel::CONNECTOR_TYPE_LC                  => [ 'A1', 'A3', 'A5', 'A6' ],
            "?facility={$ids['facility']}&connector_type=3&available=1&state=1" => [ 'A5' ],
            // contradictory: nothing, and no error
            '?state=' . PatchPanelPort::STATE_CONNECTED . '&available=1'         => [],
        ];

        foreach( $cases as $query => $expected ) {
            $this->assertSame( $expected, $this->portNames( $query ), $query );
        }

        $this->provisioning( 'GET', 'patch-panel-port?state=3&available=1' )->assertOk()
            ->assertJsonPath( 'count', 0 )->assertJsonPath( 'total', 0 );
    }

    /**
     * A duplex slave keeps the state the web UI gave it before the pair was made - usually
     * available. It is neither listed as available nor as anything else; its master names it.
     */
    public function testADuplexSlaveIsRepresentedByItsMaster(): void
    {
        $ids = $this->fixtures();

        $this->assertNotContains( 'A2', $this->portNames( '?state=1' ) );
        $this->assertNotContains( 'A4', $this->portNames( '?available=1&active=all' ) );

        $master = $this->provisioning( 'GET', "patch-panel-port?switchport={$ids['spA1']}" )->json( 'patch_panel_ports.0' );

        $this->assertSame( [ $ids[ 'A2' ] ], $master[ 'duplex_slaves' ] );
        $this->assertSame( 'F1/F2 (Fibre, duplex port: 1)', $master[ 'name' ] );
        $this->assertFalse( $master[ 'available_for_use' ] );
    }

    /**
     * patch_panel_id is nullable. A master whose slave belongs to no panel is listed all the
     * same, named by its number: PatchPanelPort::name() names both fibres from their panels.
     */
    public function testAMasterWhoseSlaveHasNoPanelIsNamedByItsNumber(): void
    {
        $ids = $this->fixtures();

        DB::table( 'patch_panel_port' )->where( 'id', $ids[ 'A2' ] )->update( [ 'patch_panel_id' => null ] );

        $master = $this->provisioning( 'GET', "patch-panel-port?switchport={$ids['spA1']}" )->assertOk()->json( 'patch_panel_ports.0' );

        $this->assertSame( $ids[ 'A1' ], $master[ 'id' ] );
        $this->assertSame( '1', $master[ 'name' ] );
        $this->assertSame( $ids[ 'PP-A' ], $master[ 'patch_panel' ] );
        $this->assertSame( 'PP-A', $master[ 'patch_panel_name' ] );
        $this->assertSame( [ $ids[ 'A2' ] ], $master[ 'duplex_slaves' ] );
    }

    /**
     * Every field, in order, from the rows as stored.
     */
    public function testAPortsRepresentation(): void
    {
        $ids = $this->fixtures();

        $ports = collect( $this->provisioning( 'GET', 'patch-panel-port?active=all' )->assertOk()->json( 'patch_panel_ports' ) )->keyBy( 'id' );
        $a1    = $ports[ $ids[ 'A1' ] ];

        $this->assertSame( self::PORT_FIELDS, array_keys( $a1 ) );
        $this->assertSame( [
            'id'                    => $ids[ 'A1' ],
            'circuit_reference'     => sprintf( 'PPP-%05d', $ids[ 'A1' ] ),
            'name'                  => 'F1/F2 (Fibre, duplex port: 1)',
            'number'                => 1,
            'patch_panel'           => $ids[ 'PP-A' ],
            'patch_panel_name'      => 'PP-A',
            'state'                 => PatchPanelPort::STATE_CONNECTED,
            'custid'                => self::HEANET,
            'available_for_use'     => false,
            'patch_panel_active'    => true,
            'rack'                  => $ids[ 'rack' ],
            'facility'              => $ids[ 'facility' ],
            'cable_type'            => PatchPanel::CABLE_TYPE_SMF,
            'connector_type'        => PatchPanel::CONNECTOR_TYPE_LC,
            'switchport'            => $ids[ 'spA1' ],
            'switchport_name'       => DB::table( 'switchport' )->where( 'id', $ids[ 'spA1' ] )->value( 'name' ),
            'switch'                => 1,
            'switch_name'           => 'switch1',
            'duplex_slaves'         => [ $ids[ 'A2' ] ],
            'internal_use'          => false,
            'chargeable'            => PatchPanelPort::CHARGEABLE_YES,
            'owned_by'              => PatchPanelPort::OWNED_IXP,
            'description'           => 'Uplink HEAnet',
            'colo_circuit_ref'      => 'XC-4711',
            'colo_billing_ref'      => 'BILL-17',
            'ticket_ref'            => 'TICKET-99',
            'assigned_at'           => '2026-01-10',
            'connected_at'          => '2026-01-12',
            'cease_requested_at'    => null,
            'ceased_at'             => null,
            'last_state_change'     => '2026-01-12',
            'created_at'            => '2026-01-05T10:00:00+00:00',
            'updated_at'            => '2026-01-05T10:00:00+00:00',
        ], $a1 );

        // the empty strings the web UI's reset leaves, and a zero date, are no values
        $a3 = $ports[ $ids[ 'A3' ] ];

        $this->assertNull( $a3[ 'description' ] );
        $this->assertNull( $a3[ 'ticket_ref' ] );
        $this->assertNull( $a3[ 'colo_circuit_ref' ] );
        $this->assertNull( $a3[ 'assigned_at' ] );
        $this->assertNull( $a3[ 'custid' ] );
        $this->assertSame( 2, $a3[ 'switch' ] );
        $this->assertTrue( $a3[ 'available_for_use' ] );

        // a simplex port: no partner in its name; a chargeable value the web UI does not know reads as no
        $this->assertSame( 'F5', $ports[ $ids[ 'A5' ] ][ 'name' ] );
        $this->assertSame( [], $ports[ $ids[ 'A5' ] ][ 'duplex_slaves' ] );
        $this->assertSame( PatchPanelPort::CHARGEABLE_NO, $ports[ $ids[ 'A5' ] ][ 'chargeable' ] );

        // a port of an inactive panel says so
        $this->assertFalse( $ports[ $ids[ 'C1' ] ][ 'patch_panel_active' ] );
    }

    /**
     * Notes, private notes, the LoA code, files and the panel's location notes appear in no
     * answer - not even as a flag that they exist.
     */
    public function testNotesLoaCodesAndFilesAreNeverReturned(): void
    {
        $ids = $this->fixtures();

        $responses = [
            $this->provisioning( 'GET', 'patch-panel?active=all' ),
            $this->provisioning( 'GET', "patch-panel/{$ids['PP-A']}" ),
            $this->provisioning( 'GET', 'patch-panel-port?active=all' ),
            $this->provisioning( 'GET', 'port/free?limit=1000' ),
        ];

        foreach( $responses as $response ) {
            $response->assertOk();

            foreach( self::SECRETS as $what => $secret ) {
                $this->assertStringNotContainsString( $secret, $response->getContent(), $what );
            }

            foreach( [ '"notes"', '"private_notes"', '"loa_code"', '"location_notes"', '"files"' ] as $key ) {
                $this->assertStringNotContainsString( $key, $response->getContent() );
            }
        }
    }

    // ---- paging --------------------------------------------------------------------------------

    public function testPortsArePaged(): void
    {
        $this->fixtures();

        $this->provisioning( 'GET', 'patch-panel-port?limit=2&offset=1' )->assertOk()
            ->assertJsonPath( 'count', 2 )
            ->assertJsonPath( 'total', 6 )
            ->assertJsonPath( 'limit', 2 )
            ->assertJsonPath( 'offset', 1 );

        $this->assertSame( [ 'A3', 'A5' ], $this->portNames( '?limit=2&offset=1' ) );
        $this->assertSame( [ 'B2' ], $this->portNames( '?limit=2&offset=5' ) );
        $this->assertSame( [], $this->portNames( '?offset=6' ) );

        $this->provisioning( 'GET', 'patch-panel-port' )->assertJsonPath( 'limit', 100 )->assertJsonPath( 'offset', 0 );

        foreach( [ 'limit=0', 'limit=1001', 'offset=-1', 'limit=x' ] as $query ) {
            $field = explode( '=', $query )[ 0 ];

            $this->provisioning( 'GET', "patch-panel-port?{$query}" )->assertStatus( 422 )->assertJsonValidationErrors( [ $field ] );
        }
    }

    /**
     * The port list's queries do not grow with the number of ports.
     */
    public function testThePortListTakesAFixedNumberOfQueries(): void
    {
        // a key's last_seen_at is written again whenever the second has changed since
        $this->freezeTime();
        $this->fixtures();

        $queries = function( string $query ): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->provisioning( 'GET', 'patch-panel-port' . $query )->assertOk();
            DB::disableQueryLog();

            return count( DB::getQueryLog() );
        };

        // the first request of a key records when it was last seen; that is not the list's
        $this->provisioning( 'GET', 'ping' )->assertOk();

        $two = $queries( '?limit=2' );

        for( $n = 10; $n < 24; $n++ ) {
            $this->port( "D{$n}", 'PP-A', $n, PatchPanelPort::STATE_AVAILABLE );
        }

        $this->assertSame( 20, count( $this->provisioning( 'GET', 'patch-panel-port?limit=20' )->json( 'patch_panel_ports' ) ) );
        $this->assertSame( $two, $queries( '?limit=20' ) );
    }

    // ---- refusals ------------------------------------------------------------------------------

    public function testInvalidFiltersAreRefused(): void
    {
        $this->fixtures();

        $shared = [
            'facility=999999'       => 'facility',
            'rack=999999'           => 'rack',
            'cable_type=4'          => 'cable_type',
            'connector_type=5'      => 'connector_type',
            'active=yes'            => 'active',
            'shortname=PP-A'        => 'shortname',
        ];

        $ports = [
            'patch_panel=999999'    => 'patch_panel',
            'state=10'              => 'state',
            'available=true'        => 'available',
            'switchport=999999'     => 'switchport',
            'switch=999999'         => 'switch',
            'member=999999'         => 'member',
            'patchpanel=1'          => 'patchpanel',
        ];

        foreach( $shared as $query => $field ) {
            $this->provisioning( 'GET', "patch-panel?{$query}" )->assertStatus( 422 )->assertJsonValidationErrors( [ $field ] );
            $this->provisioning( 'GET', "patch-panel-port?{$query}" )->assertStatus( 422 )->assertJsonValidationErrors( [ $field ] );
        }

        foreach( $ports as $query => $field ) {
            $this->provisioning( 'GET', "patch-panel-port?{$query}" )->assertStatus( 422 )->assertJsonValidationErrors( [ $field ] );
        }

        // the port filters are not the panel list's
        $this->provisioning( 'GET', 'patch-panel?state=1' )->assertStatus( 422 )->assertJsonValidationErrors( [ 'state' ] );

        $this->provisioning( 'GET', 'patch-panel-port?patchpanel=1' )
            ->assertJsonPath( 'errors.patchpanel.0', fn( string $m ) => str_contains( $m, "Unknown parameter 'patchpanel'" ) );
    }

    public function testAnUnknownPanelIsNotFound(): void
    {
        $ids = $this->fixtures();

        $this->provisioning( 'GET', 'patch-panel/999999' )->assertNotFound();
        $this->provisioning( 'GET', "patch-panel/{$ids['PP-A']}abc" )->assertNotFound();
    }

    public function testOnlySuperusersMayRead(): void
    {
        $ids = $this->fixtures();

        foreach( [ 'patch-panel', "patch-panel/{$ids['PP-A']}", 'patch-panel-port' ] as $uri ) {
            foreach( [ self::API_KEY_CUSTADMIN, self::API_KEY_CUSTUSER ] as $key ) {
                $this->provisioning( 'GET', $uri, [], $key )->assertForbidden();
            }
        }
    }

    /**
     * Nothing here writes: other methods are not routed, and the rows are as they were.
     */
    public function testTheEndpointsOnlyRead(): void
    {
        $ids = $this->fixtures();

        $rows = fn() => [
            DB::table( 'patch_panel' )->orderBy( 'id' )->get()->map( fn( $r ) => (array)$r )->all(),
            DB::table( 'patch_panel_port' )->orderBy( 'id' )->get()->map( fn( $r ) => (array)$r )->all(),
        ];

        $before = $rows();

        foreach( [ 'patch-panel', "patch-panel/{$ids['PP-A']}", 'patch-panel-port' ] as $uri ) {
            $this->provisioning( 'GET', $uri . ( str_contains( $uri, '/' ) ? '' : '?active=all' ) )->assertOk();

            foreach( [ 'POST', 'PATCH', 'DELETE' ] as $method ) {
                $this->provisioning( $method, $uri, [ 'state' => PatchPanelPort::STATE_CEASED ] )->assertStatus( 405 );
            }
        }

        $this->assertEquals( $before, $rows() );
    }

    // ---- parity with the web list ----------------------------------------------------------------

    /**
     * For the filters both have, the API lists exactly the ports the web UI's list does
     * (PatchPanelPortAggregator::list() without `advanced`) - with `active=all`, since the web
     * list does not look at the panel's state.
     */
    public function testTheListMatchesTheWebList(): void
    {
        $ids = $this->fixtures();

        // a port without a panel is in neither
        $this->port( 'orphan', 'PP-A', 99, PatchPanelPort::STATE_AVAILABLE, [ 'patch_panel_id' => null ] );

        $cases = [
            // query                                          ppid, location, cabinet, cabletype, available, prewired
            ''                                             => [ null, null, null, null, false, false ],
            "patch_panel={$ids['PP-A']}"                  => [ $ids[ 'PP-A' ], null, null, null, false, false ],
            "facility={$ids['facility']}"                 => [ null, $ids[ 'facility' ], null, null, false, false ],
            'rack=1'                                       => [ null, null, 1, null, false, false ],
            'cable_type=2'                                 => [ null, null, null, 2, false, false ],
            'available=1'                                  => [ null, null, null, null, true, false ],
            'state=' . PatchPanelPort::STATE_PREWIRED      => [ null, null, null, null, false, true ],
            "facility={$ids['facility']}&available=1"     => [ null, $ids[ 'facility' ], null, null, true, false ],
        ];

        foreach( $cases as $query => [ $ppid, $location, $cabinet, $cabletype, $available, $prewired ] ) {
            $api = array_column( $this->provisioning( 'GET', "patch-panel-port?active=all&limit=1000&{$query}" )->assertOk()
                ->json( 'patch_panel_ports' ), 'id' );

            $web = PatchPanelPortAggregator::list( $ppid, false, $location, $cabinet, $cabletype, $available, $prewired )
                ->keys()->map( fn( $id ) => (int)$id )->sort()->values()->all();

            $this->assertSame( $web, $api, $query === '' ? '(no filter)' : $query );
        }
    }
}
