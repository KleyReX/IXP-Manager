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

use Carbon\Carbon;

use Closure;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\{
    DB,
    Event,
    Log
};

use Mockery;

use OSS_SNMP\MIBS\{
    Iface,
    LAG,
    MAU
};

use IXP\Models\{
    Log as ChangeLog,
    PhysicalInterface,
    Switcher,
    SwitchPort,
    VirtualInterface
};

use IXP\Support\DatabaseLock;
use IXP\Support\Provisioning\{
    BoundedSnmp,
    SnmpHostFactory
};
use IXP\Support\Provisioning\Presenters\SwitchPresenter;

use Tests\Api\Provisioning\Concerns\{
    FakesSnmp,
    ProbesTextStorage,
    ScriptedSnmp,
    UsesSecondConnection
};
use Tests\TestCase;

/**
 * POST switch/{switch}/snmp-poll: a switch and its ports read by SNMP, as the scheduled
 * switch:snmp-poll reads them - against a switch which answers from a script.
 *
 * Each test polls a switch of its own: ports 1 and 2 which the switch still reports, port 9 which
 * it no longer does, and a port added by hand, without an ifIndex. The switch reports interfaces
 * 1 and 2, a new VLAN interface 3, and a loopback 4, which is not of a type the poll takes.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class SnmpPollTest extends TestCase
{
    use FakesSnmp;
    use ProbesTextStorage;
    use UsesSecondConnection;

    private Switcher $switch;

    private SwitchPort $one;
    private SwitchPort $two;
    private SwitchPort $gone;
    private SwitchPort $manual;

    #[\Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->switch = $this->snmpSwitch();
        $this->one    = $this->snmpPort( $this->switch, 1, 'Ethernet1' );
        $this->two    = $this->snmpPort( $this->switch, 2, 'Ethernet2' );
        $this->gone   = $this->snmpPort( $this->switch, 9, 'Ethernet9' );
        $this->manual = $this->snmpPort( $this->switch, null, 'dummy-1', [ 'type' => SwitchPort::TYPE_UNSET ] );
    }

    /**
     * The interfaces the switch reports, with changes.
     *
     * @param  array<int,array<string,mixed>|null>  $changes  by ifIndex; null leaves one out
     *
     * @return array<int,array<string,mixed>>
     */
    private static function interfaces( array $changes = [] ): array
    {
        return array_filter( array_replace( [
            1 => [ 'descr' => 'Ethernet1' ],
            2 => [ 'descr' => 'Ethernet2' ],
            3 => [ 'descr' => 'Ethernet3/1.501', 'type' => Iface::IF_TYPE_L2VLAN ],
            4 => [ 'descr' => 'Loopback0', 'type' => Iface::IF_TYPE_SOFTWARELOOPBACK ],
        ], $changes ), fn( ?array $i ) => $i !== null );
    }

    /**
     * A port as the answer shows it.
     *
     * @param  SwitchPort  $sp
     *
     * @return array<string,mixed>
     */
    private function port( SwitchPort $sp ): array
    {
        $pi = $sp->physicalInterface;

        return [
            'id'                    => $sp->id,
            'name'                  => $sp->name,
            'switch'                => $this->switch->id,
            'switch_name'           => 'snmp-test-sw',
            'infrastructure'        => (int)$this->switch->infrastructure,
            'type'                  => (int)$sp->type,
            'active'                => (bool)$sp->active,
            'physical_interface'    => $pi?->id,
            'connection'            => $pi?->virtualinterfaceid,
            'custid'                => $pi?->virtualInterface?->custid,
            'free'                  => $pi === null && in_array( (int)$sp->type, [ 0, 1 ], true ),
            'if_index'              => $sp->ifIndex,
            'if_name'               => $sp->ifName,
        ];
    }

    /**
     * The rows of the switch and its ports, as stored.
     *
     * @return array<string,mixed>
     */
    private function stored(): array
    {
        return [
            'switch'    => $this->storedRow( 'switch', $this->switch->id ),
            'ports'     => DB::table( 'switchport' )->where( 'switchid', $this->switch->id )->orderBy( 'id' )->get()->map( fn( $r ) => (array)$r )->all(),
        ];
    }

    /**
     * The name of the switch's lock on the database server.
     *
     * @return string
     */
    private function lock(): string
    {
        return DatabaseLock::name( 'ixpm_snmp_poll_' . $this->switch->id );
    }

    // ----------------------------------------------------------------------------- the poll

    /**
     * A new interface becomes a port of type unset which can be ordered at once; a port the
     * switch no longer reports, and one added by hand, are left exactly as they are.
     */
    public function testANewInterfaceBecomesAPortAndAMissingOneIsReported(): void
    {
        $this->fakeSnmp( self::ifMib( self::interfaces() ) );

        $gone   = $this->storedRow( 'switchport', $this->gone->id );
        $manual = $this->storedRow( 'switchport', $this->manual->id );
        $count  = SwitchPort::count();

        $response = $this->poll( $this->switch )->assertOk();

        $this->assertSame( $count + 1, SwitchPort::count() );

        $new = SwitchPort::where( 'switchid', $this->switch->id )->where( 'ifIndex', 3 )->firstOrFail();
        $this->assertSame( 'Ethernet3/1.501', $new->name );
        $this->assertSame( SwitchPort::TYPE_UNSET, (int)$new->type );
        $this->assertTrue( (bool)$new->active );
        $this->assertSame( 10000, (int)$new->ifHighSpeed );

        $switch = $this->switch->fresh();
        $this->assertNotNull( $switch->lastPolled );
        $this->assertSame( 'Dummy', $switch->os );
        $this->assertSame( 0, (int)$switch->mauSupported, 'the switch answers the MAU MIB with an error' );

        $this->assertSame( 9000, (int)$this->one->fresh()->ifMtu );
        $this->assertNotNull( $this->two->fresh()->lastSnmpPoll );

        $this->assertEquals( $gone, $this->storedRow( 'switchport', $this->gone->id ) );
        $this->assertEquals( $manual, $this->storedRow( 'switchport', $this->manual->id ) );

        $this->assertSame( [
            'switch'    => SwitchPresenter::toArray( $switch ),
            'dry_run'   => false,
            'polled_at' => Carbon::parse( $switch->lastPolled )->toIso8601String(),
            'counts'    => [ 'seen' => 3, 'new' => 1, 'changed' => 0, 'missing' => 1, 'duplicates' => 0, 'manual' => 1 ],
            'new'       => [ $this->port( $new ) ],
            'changed'   => [],
            'missing'   => [ $this->port( $this->gone ) ],
            'warnings'  => [ 'Not reported by the switch, and left as they are (see missing): 1 port.' ],
        ], $response->json() );

        $this->assertTrue( $response->json( 'new.0.free' ), 'a new port can be ordered at once' );

        $this->getJson( '/admin/api/v4/provisioning/port/free?limit=1000', [ 'X-IXP-Manager-API-Key' => self::API_KEY_SUPERUSER ] )
            ->assertOk()
            ->assertJsonFragment( [ 'switchport' => $new->id ] );
    }

    /**
     * A port whose name or ifName the switch reports changed is updated, and reported with what
     * they were.
     */
    public function testAChangedPortIsReportedWithWhatItWas(): void
    {
        $this->fakeSnmp( self::ifMib( self::interfaces( [ 1 => [ 'descr' => 'Ethernet1/1', 'name' => 'Et1/1' ] ] ) ) );

        $response = $this->poll( $this->switch )->assertOk();

        $one = $this->one->fresh();
        $this->assertSame( 'Ethernet1/1', $one->name );
        $this->assertSame( 'Et1/1', $one->ifName );

        $this->assertSame( [ $this->port( $one ) + [ 'previous' => [ 'name' => 'Ethernet1', 'if_name' => 'Ethernet1' ] ] ],
            $response->json( 'changed' ) );
        $this->assertSame( 1, $response->json( 'counts.changed' ) );
    }

    /**
     * A poll which finds nothing new is answered the same way, and a repeat of a poll finds
     * nothing new: it is idempotent.
     */
    public function testARepeatedPollFindsNothingNew(): void
    {
        $this->fakeSnmp( self::ifMib( self::interfaces() ) );

        $this->poll( $this->switch )->assertOk()->assertJsonPath( 'counts.new', 1 );

        $count = SwitchPort::count();

        $this->poll( $this->switch )->assertOk()
            ->assertJsonPath( 'counts', [ 'seen' => 3, 'new' => 0, 'changed' => 0, 'missing' => 1, 'duplicates' => 0, 'manual' => 1 ] )
            ->assertJsonPath( 'new', [] );

        $this->assertSame( $count, SwitchPort::count() );
    }

    /**
     * A dry run reads the switch as the poll does and answers alike - a new port without an id -
     * but writes nothing, and logs nothing.
     *
     * @return array<string,array{0:array<string,mixed>}>
     */
    public static function dryRuns(): array
    {
        return [
            'true'          => [ [ 'dry_run' => true ] ],
            '"true"'        => [ [ 'dry_run' => 'true' ] ],
            '1'             => [ [ 'dry_run' => 1 ] ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider( 'dryRuns' )]
    public function testADryRunWritesNothing( array $body ): void
    {
        $this->fakeSnmp( self::ifMib( self::interfaces( [ 1 => [ 'descr' => 'Ethernet1/1', 'name' => 'Ethernet1' ] ] ) ) );

        $before = $this->stored();
        $count  = SwitchPort::count();
        $logged = [];

        Event::listen( MessageLogged::class, function( MessageLogged $e ) use ( &$logged ) {
            $logged[] = $e->message;
        } );

        $response = $this->poll( $this->switch, $body )->assertOk()
            ->assertJsonPath( 'dry_run', true )
            ->assertJsonPath( 'counts', [ 'seen' => 3, 'new' => 1, 'changed' => 1, 'missing' => 1, 'duplicates' => 0, 'manual' => 1 ] );

        $this->assertNull( $response->json( 'new.0.id' ) );
        $this->assertSame( 'Ethernet3/1.501', $response->json( 'new.0.name' ) );
        $this->assertSame( 3, $response->json( 'new.0.if_index' ) );
        $this->assertSame( 'Ethernet1/1', $response->json( 'changed.0.name' ) );
        $this->assertSame( [ 'name' => 'Ethernet1' ], $response->json( 'changed.0.previous' ) );
        $this->assertNotNull( $response->json( 'polled_at' ) );

        $this->assertSame( $count, SwitchPort::count() );
        $this->assertEquals( $before, $this->stored() );
        $this->assertSame( [], $logged );
    }

    /**
     * A port of the switch's own name in a renumbered interface, a port added by hand with the
     * name of a new interface, and two ports with one ifIndex are reported as warnings - and do
     * not stop the poll, which goes on as the scheduled one does.
     */
    public function testWhatIsWorthALookIsAWarning(): void
    {
        $twin   = $this->snmpPort( $this->switch, 1, 'Ethernet1-old' );
        $eight  = $this->snmpPort( $this->switch, null, 'Ethernet8' );
        $vi     = VirtualInterface::orderBy( 'id' )->firstOrFail();
        $pi     = PhysicalInterface::create( [ 'switchportid' => $this->two->id, 'virtualinterfaceid' => $vi->id,
            'status' => 1, 'speed' => 10000, 'duplex' => 'full', 'autoneg' => 1 ] );

        // interface 2 is reported under ifIndex 7 now
        $this->fakeSnmp( self::ifMib( self::interfaces( [ 2 => null, 7 => [ 'descr' => 'Ethernet2' ], 8 => [ 'descr' => 'Ethernet8' ] ] ) ) );

        $response = $this->poll( $this->switch )->assertOk()
            ->assertJsonPath( 'counts', [ 'seen' => 4, 'new' => 3, 'changed' => 0, 'missing' => 2, 'duplicates' => 1, 'manual' => 2 ] );

        $seven = SwitchPort::where( 'switchid', $this->switch->id )->where( 'ifIndex', 7 )->firstOrFail();
        $new8  = SwitchPort::where( 'switchid', $this->switch->id )->where( 'ifIndex', 8 )->firstOrFail();

        $this->assertSame( [ $this->two->id, $this->gone->id ], array_column( $response->json( 'missing' ), 'id' ) );
        $this->assertSame( $vi->custid, $response->json( 'missing.0.custid' ) );
        $this->assertSame( $pi->id, (int)$this->two->fresh()->physicalInterface->id, 'the connection stays on its port' );

        $this->assertSame( [
            'Not reported by the switch, and left as they are (see missing): 2 ports, 1 of them assigned to a connection.',
            "Port Ethernet1-old (id {$twin->id}) has ifIndex 1, as port Ethernet1 (id {$this->one->id}) has, which the poll "
                . 'updated in its stead. It was left as it is.',
            "Interface Ethernet2 is reported under ifIndex 7 now, while port {$this->two->id} with its name and ifIndex 2 is no "
                . "longer reported: the switch may have renumbered its interfaces. The poll added it as port {$seven->id} and "
                . "left port {$this->two->id} as it is. Port {$this->two->id} is assigned to connection {$vi->id}: move its "
                . "physical interface to the new port (POST physical-interface/{$pi->id}/move).",
            "New port Ethernet8 (ifIndex 8) has the name of port {$eight->id}, which has no ifIndex - a port added by hand. "
                . 'Both are kept.',
        ], $response->json( 'warnings' ) );

        $this->assertSame( 'Ethernet8', $new8->name );
    }

    /**
     * A port without a type, which the database allows, is shown with a type of null.
     */
    public function testAPortWithoutATypeIsShownWithNull(): void
    {
        DB::table( 'switchport' )->where( 'id', $this->gone->id )->update( [ 'type' => null ] );

        $this->fakeSnmp( self::ifMib( self::interfaces() ) );

        $missing = $this->poll( $this->switch, [ 'dry_run' => true ] )->assertOk()->json( 'missing.0' );

        $this->assertSame( $this->gone->id, $missing[ 'id' ] );
        $this->assertArrayHasKey( 'type', $missing );
        $this->assertNull( $missing[ 'type' ] );
    }

    /**
     * A switch which reports no interface of the types polled - a restricted SNMP view, say - is
     * a warning as well; its ports are left as they are.
     */
    public function testNoInterfaceIsAWarning(): void
    {
        $this->fakeSnmp( self::ifMib( [] ) );

        $before = $this->storedRow( 'switchport', $this->one->id );

        $this->poll( $this->switch )->assertOk()
            ->assertJsonPath( 'counts.seen', 0 )
            ->assertJsonPath( 'counts.missing', 3 )
            ->assertJsonPath( 'warnings.0', 'The switch reported no interface of the types polled (IXP_SNMP_ALLOWED_INTERFACE_TYPES). '
                . 'Its SNMP view may be restricted.' );

        $this->assertEquals( $before, $this->storedRow( 'switchport', $this->one->id ) );
    }

    /**
     * A real poll is logged, without the community.
     */
    public function testAPollIsLogged(): void
    {
        Log::spy();

        $this->fakeSnmp( self::ifMib( self::interfaces() ) );

        $this->poll( $this->switch )->assertOk();

        Log::shouldHaveReceived( 'notice' )->once()->with( "Provisioning API: SNMP poll of switch snmp-test-sw (id {$this->switch->id}): "
            . '1 new, 0 changed, 1 missing ports as travis' );
    }

    // ----------------------------------------------------------------------------- refusals

    /**
     * A switch which the scheduled poll leaves out, or which cannot be polled, is refused before
     * anything is sent to it.
     *
     * @return array<string,array{0:array<string,mixed>,1:string}>
     */
    public static function refusedSwitches(): array
    {
        return [
            'inactive'              => [ [ 'active' => 0 ], 'switch_inactive' ],
            'active NULL'           => [ [ 'active' => null ], 'switch_inactive' ],
            'not to be polled'      => [ [ 'poll' => 0 ], 'polling_disabled' ],
            'no hostname'           => [ [ 'hostname' => '' ], 'no_hostname' ],
            'hostname NULL'         => [ [ 'hostname' => null ], 'no_hostname' ],
            'no community'          => [ [ 'snmppasswd' => '' ], 'no_community' ],
            'blank community'       => [ [ 'snmppasswd' => '   ' ], 'no_community' ],
            'community NULL'        => [ [ 'snmppasswd' => null ], 'no_community' ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider( 'refusedSwitches' )]
    public function testASwitchWhichCannotBePolledIsRefused( array $columns, string $reason ): void
    {
        $this->snmpMustNotBeReached();

        DB::table( 'switch' )->where( 'id', $this->switch->id )->update( $columns );
        $before = $this->stored();

        $response = $this->poll( $this->switch )->assertStatus( 409 )->assertJsonPath( 'reason', $reason );

        $this->assertStringEndsWith( 'Nothing was changed.', $response->json( 'message' ) );
        $this->assertSame( [ 'message', 'reason' ], array_keys( $response->json() ) );
        $this->assertEquals( $before, $this->stored() );
    }

    /**
     * A key the endpoint does not know - a misspelt dry_run - and a dry_run which is not a
     * boolean are refused before anything is sent: neither is read as the real poll.
     *
     * @return array<string,array{0:array<string,mixed>,1:string}>
     */
    public static function invalidBodies(): array
    {
        return [
            'dryrun'            => [ [ 'dryrun' => true ], 'dryrun' ],
            'dry-run'           => [ [ 'dry-run' => true ], 'dry-run' ],
            'maybe'             => [ [ 'dry_run' => 'maybe' ], 'dry_run' ],
            'empty'             => [ [ 'dry_run' => '' ], 'dry_run' ],
            'null'              => [ [ 'dry_run' => null ], 'dry_run' ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider( 'invalidBodies' )]
    public function testAnInvalidBodyIsRefused( array $body, string $field ): void
    {
        $this->snmpMustNotBeReached();

        $this->poll( $this->switch, $body )->assertStatus( 422 )->assertJsonValidationErrors( [ $field ] );
    }

    /**
     * An unknown switch, one which is not a number, and GET are not polls; without a superuser
     * key there is no poll either.
     */
    public function testRouting(): void
    {
        $this->snmpMustNotBeReached();

        $key = [ 'X-IXP-Manager-API-Key' => self::API_KEY_SUPERUSER ];

        $this->postJson( '/admin/api/v4/provisioning/switch/999999/snmp-poll', [], $key )->assertNotFound();
        $this->postJson( "/admin/api/v4/provisioning/switch/{$this->switch->id}abc/snmp-poll", [], $key )->assertNotFound();
        $this->getJson( "/admin/api/v4/provisioning/switch/{$this->switch->id}/snmp-poll", $key )->assertStatus( 405 );

        $this->postJson( "/admin/api/v4/provisioning/switch/{$this->switch->id}/snmp-poll" )->assertUnauthorized();
        $this->poll( $this->switch, [], self::API_KEY_CUSTADMIN )->assertForbidden();
    }

    /**
     * Without the PHP SNMP extension - OSS_SNMP would end the process - the answer is 503.
     */
    public function testWithoutTheSnmpExtension(): void
    {
        $factory = Mockery::mock( SnmpHostFactory::class )->makePartial()->shouldAllowMockingProtectedMethods();
        $factory->allows( 'extensionLoaded' )->andReturn( false );
        $this->instance( SnmpHostFactory::class, $factory );

        $before = $this->stored();

        $this->poll( $this->switch )->assertStatus( 503 )->assertExactJson( [
            'message' => 'The PHP SNMP extension is not installed on this IXP Manager server, so no switch can be polled. '
                . 'Nothing was changed.',
            'reason'  => 'snmp_unavailable',
        ] );

        $this->assertEquals( $before, $this->stored() );
    }

    /**
     * A poll of the same switch through this API while one is running is refused; once that
     * one has ended, the switch can be polled again.
     */
    public function testAPollWhileTheSwitchIsBeingPolledIsRefused(): void
    {
        if( !DatabaseLock::available() ) {
            $this->markTestSkipped( 'named locks need MySQL or MariaDB' );
        }

        $this->fakeSnmp( self::ifMib( self::interfaces() ) );

        $this->assertSame( 1, (int)$this->otherConnection()->selectOne( 'SELECT GET_LOCK(?, 0) AS l', [ $this->lock() ] )->l );

        $before = $this->stored();

        $this->poll( $this->switch )->assertStatus( 409 )->assertExactJson( [
            'message' => 'Switch snmp-test-sw is being polled through this API right now. Nothing was changed; try again once '
                . 'that poll has ended.',
            'reason'  => 'poll_in_progress',
        ] );

        $this->assertEquals( $before, $this->stored() );
        $this->assertSame( [], $this->snmpHosts[ 0 ]->sent ?? [], 'nothing was sent to the switch' );

        $this->closeOtherConnection( $this->lock() );

        $this->poll( $this->switch )->assertOk()->assertJsonPath( 'counts.new', 1 );
        $this->assertTrue( $this->lockIsFree( $this->lock() ), 'the lock is released after the poll' );
    }

    // ----------------------------------------------------------------------------- failures

    /**
     * A switch which does not answer is a 503: the poll stops at the first request without an
     * answer - not a request more is sent - and nothing is written.
     */
    public function testASwitchWhichDoesNotAnswerIsA503(): void
    {
        Log::spy();

        // the first request the poll sends, as OSS_SNMP's test mode does not ask for the platform
        $this->fakeSnmp( [ MAU::OID_TYPE => ScriptedSnmp::TIMEOUT ] + self::ifMib( self::interfaces() ) );

        $before = $this->stored();

        $this->poll( $this->switch )->assertStatus( 503 )->assertExactJson( [
            'message' => 'Switch snmp-test-sw (snmp-test-sw.example.net) did not answer an SNMP request within 1000 ms and '
                . '5 retries: it cannot be reached, does not accept the community, or a filter drops the requests. The poll '
                . 'stopped there. Nothing was changed.',
            'reason'  => BoundedSnmp::NO_RESPONSE,
        ] );

        $this->assertSame( [ 'walk ' . MAU::OID_TYPE ], $this->snmpHosts[ 0 ]->sent );
        $this->assertEquals( $before, $this->stored() );

        Log::shouldNotHaveReceived( 'warning' );
        Log::shouldNotHaveReceived( 'notice' );

        if( DatabaseLock::available() ) {
            $this->assertTrue( $this->lockIsFree( $this->lock() ), 'the lock is released after a failure' );
        }
    }

    /**
     * A request the switch does not answer stops the poll as well where the poll would go on
     * without its answer - a MIB it takes as unsupported. The poll is not one transaction: what
     * it wrote before stays, and says so, and is logged. It does not go on to the next port.
     */
    public function testARequestWithoutAnswerDuringThePortsStopsThePoll(): void
    {
        Log::spy();

        $this->fakeSnmp( [ LAG::OID_LAG_AGGREGATE_OR_INDIVIDUAL => ScriptedSnmp::TIMEOUT ] + self::ifMib( self::interfaces() ) );

        $two   = $this->storedRow( 'switchport', $this->two->id );
        $count = SwitchPort::count();

        $this->poll( $this->switch )->assertStatus( 503 )
            ->assertJsonPath( 'reason', BoundedSnmp::NO_RESPONSE )
            ->assertJsonPath( 'message', 'Switch snmp-test-sw (snmp-test-sw.example.net) did not answer an SNMP request '
                . 'within 1000 ms and 5 retries: it cannot be reached, does not accept the community, or a filter drops the '
                . 'requests. The poll stopped there. What the poll had written by then stays: repeat it once the switch '
                . 'answers, which completes it.' );

        $this->assertCount( 1, array_filter( $this->snmpHosts[ 0 ]->sent,
            fn( string $request ) => $request === 'walk ' . LAG::OID_LAG_AGGREGATE_OR_INDIVIDUAL ), 'asked once, for the first port only' );

        $this->assertSame( 'walk ' . LAG::OID_LAG_AGGREGATE_OR_INDIVIDUAL, end( $this->snmpHosts[ 0 ]->sent ), 'nothing is sent after it' );

        $this->assertNotNull( $this->switch->fresh()->lastPolled );
        $this->assertNotNull( $this->one->fresh()->lastSnmpPoll, 'the port read when the switch stopped answering is written' );
        $this->assertEquals( $two, $this->storedRow( 'switchport', $this->two->id ), 'the next port is not' );
        $this->assertSame( $count, SwitchPort::count(), 'nor is the new interface added' );

        Log::shouldHaveReceived( 'warning' )->once()->with( "Provisioning API: SNMP poll of switch snmp-test-sw (id {$this->switch->id}) "
            . 'stopped (no_response) after it had begun to write, as travis' );
        Log::shouldNotHaveReceived( 'notice' );
    }

    /**
     * Once a switch which supports the MAU MIB leaves a MAU request unanswered, the poll goes no
     * further than the port it was reading - although OSS_SNMP's cache holds the IF-MIB of every
     * port, and the poll goes on without a MAU request which fails: it would empty the MAU
     * columns of every remaining port, and add the new interface, after it stopped.
     */
    public function testAMauRequestWithoutAnswerStopsThePollAtThatPort(): void
    {
        $this->assertThePollStopsAtTheFirstPort( [ MAU::OID_STATUS => ScriptedSnmp::TIMEOUT ], BoundedSnmp::NO_RESPONSE,
            'Switch snmp-test-sw (snmp-test-sw.example.net) did not answer an SNMP request within 1000 ms and 5 retries: it '
                . 'cannot be reached, does not accept the community, or a filter drops the requests. The poll stopped there.' );
    }

    /**
     * The same where the deadline passes while a port is read.
     */
    public function testADeadlineWhichPassesDuringAPortStopsThePollAtThatPort(): void
    {
        config()->set( 'ixp_api.provisioning.snmp_poll.deadline', 30 );

        // the deadline passes while the switch answers the first port's MAU status
        $this->assertThePollStopsAtTheFirstPort( [], BoundedSnmp::DEADLINE,
            'The SNMP poll of switch snmp-test-sw stopped after 30 seconds (IXP_API_PROVISIONING_SNMP_POLL_DEADLINE).',
            function( ScriptedSnmp $host ) {
                $host->before = function( string $kind, string $oid ) use ( $host ) {
                    if( $oid === MAU::OID_STATUS ) {
                        $host->elapsed = 31 * 1_000_000_000;
                    }
                };
            } );
    }

    /**
     * Poll the switch, which supports the MAU MIB, and see the poll stop while it reads the
     * first port: that port is written - the MAU columns whose requests were not answered, or
     * not sent, emptied, as the scheduled poll empties those of a MAU request which fails - and
     * nothing after it.
     *
     * @param  array<string,mixed>  $script   what the switch answers otherwise
     * @param  string               $reason
     * @param  string               $message  the message, but what it says of what was written
     * @param  Closure|null         $prepare
     *
     * @return void
     */
    private function assertThePollStopsAtTheFirstPort( array $script, string $reason, string $message, ?Closure $prepare = null ): void
    {
        DB::table( 'switchport' )->whereIn( 'id', [ $this->one->id, $this->two->id ] )->update( [
            'mauType' => '10GbaseLR', 'mauState' => 'operational', 'mauAvailability' => 'available',
            'lastSnmpPoll' => '2026-01-02 03:04:05',
        ] );

        $this->fakeSnmp( $script + self::withMau( self::ifMib( self::interfaces() ) ), $prepare );

        $two    = $this->storedRow( 'switchport', $this->two->id );
        $gone   = $this->storedRow( 'switchport', $this->gone->id );
        $count  = SwitchPort::count();

        $this->poll( $this->switch )->assertStatus( 503 )->assertExactJson( [
            'message' => $message . ' What the poll had written by then stays: repeat it once the switch answers, which completes it.',
            'reason'  => $reason,
        ] );

        $this->assertSame( 1, (int)$this->switch->fresh()->mauSupported );

        $one = $this->one->fresh();
        $this->assertNotEquals( '2026-01-02 03:04:05', (string)$one->lastSnmpPoll, 'the port read at the stop is written' );
        $this->assertNull( $one->mauAvailability );

        $this->assertSame( 'walk ' . MAU::OID_STATUS, end( $this->snmpHosts[ 0 ]->sent ), 'nothing is sent after the stop' );
        $this->assertEquals( $two, $this->storedRow( 'switchport', $this->two->id ), 'the next port is left as it was' );
        $this->assertEquals( $gone, $this->storedRow( 'switchport', $this->gone->id ) );
        $this->assertSame( $count, SwitchPort::count(), 'no port is added after the stop' );
    }

    /**
     * A script with the MAU MIB's type, status and media availability of interfaces 1 to 3
     * added - those of a switch which supports it.
     *
     * @param  array<string,mixed>  $script
     *
     * @return array<string,mixed>
     */
    private static function withMau( array $script ): array
    {
        foreach( [ MAU::OID_TYPE => '.1.3.6.1.2.1.26.4.54', MAU::OID_STATUS => 3, MAU::OID_MEDIA_AVAILABLE => 4 ] as $oid => $value ) {
            $script[ $oid ] = array_fill_keys( [ '1.1', '2.1', '3.1' ], $value );
        }

        return $script;
    }

    /**
     * A switch which answers a request the poll cannot do without with an error is a 503 as
     * well, naming the request.
     */
    public function testAnErrorOfARequiredRequestIsA503(): void
    {
        $this->fakeSnmp( [ Iface::OID_IF_NAME => ScriptedSnmp::ERROR ] + self::ifMib( self::interfaces() ) );

        $before = $this->stored();

        $this->poll( $this->switch, [ 'dry_run' => true ] )->assertStatus( 503 )->assertExactJson( [
            'message' => 'An SNMP request to switch snmp-test-sw (snmp-test-sw.example.net) failed: Could not perform walk for OID '
                . Iface::OID_IF_NAME . '. The switch may have answered it with an error, or its hostname cannot be resolved. '
                . 'Nothing was changed.',
            'reason'  => 'snmp_error',
        ] );

        $this->assertEquals( $before, $this->stored() );

        $this->poll( $this->switch )->assertStatus( 503 )
            ->assertJsonPath( 'reason', 'snmp_error' )
            ->assertJsonPath( 'message', 'An SNMP request to switch snmp-test-sw (snmp-test-sw.example.net) failed: Could not perform '
                . 'walk for OID ' . Iface::OID_IF_NAME . '. The switch may have answered it with an error, or its hostname cannot '
                . 'be resolved. What the poll had written by then stays: repeat it once the switch answers, which completes it.' );
    }

    /**
     * A request which fails without an answer the PHP SNMP extension can tell - for a hostname
     * which cannot be resolved, say - is an SNMP error as well, which does not claim that the
     * switch answered.
     */
    public function testAHostnameWhichCannotBeResolvedIsAnSnmpError(): void
    {
        // every request fails - OSS_SNMP's test mode does not ask for the platform, which would be the first
        $this->fakeSnmp( array_map( fn() => ScriptedSnmp::UNRESOLVED, [ MAU::OID_TYPE => [] ] + self::ifMib( self::interfaces() ) ) );

        $before = $this->stored();

        $this->poll( $this->switch, [ 'dry_run' => true ] )->assertStatus( 503 )->assertExactJson( [
            'message' => 'An SNMP request to switch snmp-test-sw (snmp-test-sw.example.net) failed: Could not perform walk for OID '
                . Iface::OID_IF_INDEX . '. The switch may have answered it with an error, or its hostname cannot be resolved. '
                . 'Nothing was changed.',
            'reason'  => 'snmp_error',
        ] );

        $this->assertNull( $this->snmpHosts[ 0 ]->aborted(), 'a request which failed at once does not stop the host' );
        $this->assertEquals( $before, $this->stored() );
    }

    /**
     * A switch whose tables do not fit together - an interface in ifIndex without its
     * ifLastChange, as when one is added or removed between two requests - is a 503 as well. What
     * the poll had written by then stays - the port of the new interface, added before it was
     * read, included - and is logged; a repeat completes it.
     */
    public function testTablesWhichDoNotFitTogetherAreA503(): void
    {
        Log::spy();

        $script = self::ifMib( self::interfaces() );
        unset( $script[ Iface::OID_IF_LAST_CHANGE ][ 3 ] );
        $this->fakeSnmp( $script );

        $before  = $this->stored();
        $message = 'Switch snmp-test-sw answered the SNMP requests of the poll with tables which do not fit together - an '
            . 'interface added or removed while they were read, say. The poll stopped there.';

        $this->poll( $this->switch, [ 'dry_run' => true ] )->assertStatus( 503 )->assertExactJson( [
            'message' => $message . ' Nothing was changed.',
            'reason'  => 'inconsistent_data',
        ] );

        $this->assertEquals( $before, $this->stored() );
        Log::shouldNotHaveReceived( 'warning' );

        $this->poll( $this->switch )->assertStatus( 503 )->assertExactJson( [
            'message' => $message . ' What the poll had written by then stays: repeat it once the switch answers consistently, '
                . 'which completes it.',
            'reason'  => 'inconsistent_data',
        ] );

        Log::shouldHaveReceived( 'warning' )->once()->with( "Provisioning API: SNMP poll of switch snmp-test-sw (id {$this->switch->id}) "
            . 'stopped (inconsistent_data) after it had begun to write, as travis' );

        $three = SwitchPort::where( 'switchid', $this->switch->id )->where( 'ifIndex', 3 )->firstOrFail();
        $this->assertNull( $three->name );

        $this->fakeSnmp( self::ifMib( self::interfaces() ) );

        $this->poll( $this->switch )->assertOk()
            ->assertJsonPath( 'counts.new', 0 )
            ->assertJsonPath( 'changed.0.id', $three->id )
            ->assertJsonPath( 'changed.0.previous', [ 'name' => null, 'if_name' => null ] );

        $this->assertSame( 'Ethernet3/1.501', $three->fresh()->name );
    }

    /**
     * Text of the switch which the database cannot store - an emoji in an interface's
     * description, for a switchport table in utf8mb3 - stops the poll at that port, as MySQL 8
     * refuses the statement: 503 with `unsupported_characters`, not a 500. The caller has nothing
     * to correct; what the poll had written by then stays, and a repeat stops at the same port.
     */
    public function testTextTheDatabaseCannotStoreStopsThePoll(): void
    {
        Log::spy();

        $this->fakeSnmp( self::ifMib( self::interfaces() ) );

        SwitchPort::saving( function( SwitchPort $sp ): void {
            if( (int)$sp->ifIndex === 2 ) {
                throw UnsupportedCharactersTest::refusal();
            }
        } );

        $this->poll( $this->switch )->assertStatus( 503 )->assertExactJson( [
            'message' => 'Switch snmp-test-sw reported text - the name or description of an interface, say - with characters '
                . 'the database cannot store: characters outside the Basic Multilingual Plane, such as emoji, or bytes which '
                . 'are not UTF-8. The poll stopped there. What the poll had written by then stays. A repeat stops at the same '
                . "place until the text is changed on the switch, or the database's tables are converted to utf8mb4.",
            'reason'  => 'unsupported_characters',
        ] );

        Log::shouldHaveReceived( 'warning' )->once()->with( "Provisioning API: SNMP poll of switch snmp-test-sw (id {$this->switch->id}) "
            . 'stopped (unsupported_characters) after it had begun to write, as travis' );

        $this->assertSame( 9000, (int)$this->one->fresh()->ifMtu, 'the port before it was written' );
    }

    /**
     * The same with the database's own character set: where switchport.name cannot store an
     * emoji and the database refuses it - MySQL 8 with the v5 schema's utf8mb3 - the poll stops
     * with 503; where it stores it, or `?` for it, the poll goes on.
     */
    public function testAnEmojiInADescriptionOfTheSwitch(): void
    {
        $this->fakeSnmp( self::ifMib( self::interfaces( [ 2 => [ 'descr' => 'Ethernet2 🚀' ] ] ) ) );

        $probe    = $this->probeText( 'switchport', 'name', $this->two->id, 'Ethernet2 🚀' );
        $response = $this->poll( $this->switch );

        if( $probe === self::REFUSED ) {
            $response->assertStatus( 503 )->assertJsonPath( 'reason', 'unsupported_characters' );
        } else {
            $response->assertOk();
            $this->assertSame( $probe === self::STORED ? 'Ethernet2 🚀' : 'Ethernet2 ?', $this->two->fresh()->name );
        }
    }

    /**
     * Once the deadline has passed, no further request is sent: 503.
     */
    public function testThePollStopsAtTheDeadline(): void
    {
        config()->set( 'ixp_api.provisioning.snmp_poll.deadline', 30 );

        // half a minute passes with the first request
        $this->fakeSnmp( self::ifMib( self::interfaces() ), function( ScriptedSnmp $host ) {
            $host->before = function() use ( $host ) {
                $host->elapsed = 30 * 1_000_000_000;
            };
        } );

        $before = $this->stored();

        $this->poll( $this->switch )->assertStatus( 503 )->assertExactJson( [
            'message' => 'The SNMP poll of switch snmp-test-sw stopped after 30 seconds (IXP_API_PROVISIONING_SNMP_POLL_DEADLINE). '
                . 'Nothing was changed.',
            'reason'  => BoundedSnmp::DEADLINE,
        ] );

        $this->assertCount( 1, $this->snmpHosts[ 0 ]->sent );
        $this->assertEquals( $before, $this->stored() );
    }

    // ----------------------------------------------------------------------------- the community

    /**
     * The SNMP community is in no answer, no log line and no row of the change log - the switch
     * is saved quietly, which a change log entry of a request would otherwise record, row and
     * community.
     */
    public function testTheCommunityIsNeverShown(): void
    {
        // the change log as Observable writes it outside the console
        Switcher::saved( fn( Model $m ) => Switcher::logChange( $m, $m->wasRecentlyCreated ? ChangeLog::ACTION_CREATED : ChangeLog::ACTION_UPDATED ) );

        $logged = [];
        Event::listen( MessageLogged::class, function( MessageLogged $e ) use ( &$logged ) {
            $logged[] = $e->message . json_encode( $e->context );
        } );

        $answers = [];

        $this->fakeSnmp( self::ifMib( self::interfaces() ) );
        $answers[] = $this->poll( $this->switch )->assertOk()->getContent();
        $answers[] = $this->poll( $this->switch, [ 'dry_run' => true ] )->assertOk()->getContent();

        $this->fakeSnmp( [ LAG::OID_LAG_AGGREGATE_OR_INDIVIDUAL => ScriptedSnmp::TIMEOUT ] + self::ifMib( self::interfaces() ) );
        $answers[] = $this->poll( $this->switch )->assertStatus( 503 )->getContent();

        foreach( $answers as $answer ) {
            $this->assertStringNotContainsString( self::COMMUNITY, (string)$answer );
        }

        $this->assertNotEmpty( $logged );
        $this->assertStringNotContainsString( self::COMMUNITY, implode( "\n", $logged ) );

        $this->assertSame( 0, DB::table( 'log' )->where( 'model', 'Switcher' )->where( 'model_id', $this->switch->id )->count() );

        // whereas a save would have recorded it
        $switch        = $this->switch->fresh();
        $switch->notes = 'polled';
        $switch->save();

        $this->assertStringContainsString( self::COMMUNITY, (string)DB::table( 'log' )->where( 'model', 'Switcher' )
            ->where( 'model_id', $this->switch->id )->value( 'models' ) );
    }

    // ----------------------------------------------------------------------------- the host

    /**
     * The host is made with the switch's hostname and community, and the timeout, retries and
     * deadline of the installation - a value which is no whole number, or out of range, is read
     * as the default.
     */
    public function testTheHostIsMadeWithTheSettings(): void
    {
        if( !function_exists( 'snmp2_get' ) ) {
            $this->markTestSkipped( 'the PHP SNMP extension is not installed' );
        }

        config()->set( 'ixp_api.provisioning.snmp_poll', [ 'timeout_ms' => '250', 'retries' => '0', 'deadline' => '45' ] );

        $host = app( SnmpHostFactory::class )->forSwitch( $this->switch );

        $this->assertSame( 'snmp-test-sw.example.net', $host->getHost() );
        $this->assertSame( self::COMMUNITY, $host->getCommunity() );
        $this->assertSame( '2c', $host->getVersion() );
        $this->assertSame( 250000, $host->getTimeout() );
        $this->assertSame( 0, $host->getRetry() );
        $this->assertSame( 45, SnmpHostFactory::deadline() );

        foreach( [ [ 'abc', '-1', 'x' ], [ '0', '', '-5' ], [ null, null, null ] ] as [ $timeout, $retries, $deadline ] ) {
            config()->set( 'ixp_api.provisioning.snmp_poll', [ 'timeout_ms' => $timeout, 'retries' => $retries, 'deadline' => $deadline ] );

            $this->assertSame( [ 1000, 5, 0 ], [ SnmpHostFactory::timeoutMs(), SnmpHostFactory::retries(), SnmpHostFactory::deadline() ] );
        }
    }
}
