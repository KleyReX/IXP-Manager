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

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{
    DB,
    Log
};
use Illuminate\Testing\TestResponse;

use IXP\Models\{
    Customer,
    CustomerToUser,
    PhysicalInterface,
    Router,
    User
};

use IXP\Services\Diagnostics\DiagnosticResult;

use IXP\Support\Provisioning\Readiness\{
    Check,
    ReadinessInspector,
    Report,
    Status
};

use OSS_SNMP\MIBS\Iface;

use Tests\Api\Provisioning\Concerns\ReadyMembers;
use Tests\TestCase;

/**
 * GET member/{cust}/readiness: the answer, its guards, and the checks of the member, its users,
 * connections, ports, addresses, IRRDB data and route servers.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class ReadinessTest extends TestCase
{
    use ReadyMembers;

    /**
     * The queries ReadinessInspector::inspect() runs for an IRRDB filtered route server client
     * with connections in one VLAN - however many it has.
     */
    private const int QUERIES = 29;

    /**
     * Put the database session in app.timezone's current offset.
     *
     * `is_current` and the selections the route server configuration and the scheduled IRRDB
     * update take members from compare with MySQL's CURRENT_DATE(), in the session's time zone;
     * the dates of the test data, `left` and the times the checks compare are PHP's, in
     * app.timezone. With the session in another time zone - MySQL in UTC and app.timezone
     * Europe/Dublin, as in the CI - the two have a different today for the hours between their
     * midnights, and the cases either side of a join or leave date would fail then.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        DB::statement( "SET time_zone = '" . now()->format( 'P' ) . "'" );
    }

    // ------------------------------------------------------------------------------ helpers

    /**
     * What every answer is: the contract of the representation.
     *
     * @param  TestResponse  $r
     * @param  bool          $evaluated  whether every check is to have been evaluated
     *
     * @return void
     */
    private function assertContract( TestResponse $r, bool $evaluated = true ): void
    {
        $r->assertOk();

        $readiness = $r->json( 'readiness' );

        $this->assertSame( [ 'custid', 'verdict', 'ready', 'generated_at', 'counts', 'checks' ], array_keys( $readiness ) );
        $this->assertContains( $readiness[ 'verdict' ], Report::VERDICTS );
        $this->assertSame( in_array( $readiness[ 'verdict' ], [ 'ready', 'ready_with_warnings' ], true ), $readiness[ 'ready' ] );
        $this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $readiness[ 'generated_at' ] );

        $counts = array_fill_keys( array_column( Status::cases(), 'value' ), 0 );

        foreach( $readiness[ 'checks' ] as $check ) {
            $this->assertSame( [ 'key', 'id', 'group', 'status', 'source', 'subject', 'protocol', 'router', 'message', 'data' ], array_keys( $check ) );
            $this->assertArrayHasKey( $check[ 'id' ], ReadinessInspector::CHECKS );
            $this->assertSame( ReadinessInspector::CHECKS[ $check[ 'id' ] ], array_keys( $check[ 'data' ] ), $check[ 'key' ] );
            $this->assertSame( explode( '.', $check[ 'id' ] )[ 0 ], $check[ 'group' ] );
            $this->assertSame( 'database', $check[ 'source' ] );
            $this->assertContains( $check[ 'subject' ][ 'type' ], Check::SUBJECT_TYPES );
            $this->assertIsInt( $check[ 'subject' ][ 'id' ] );

            if( $evaluated ) {
                $this->assertNotSame( ReadinessInspector::UNEVALUATED, $check[ 'message' ], $check[ 'key' ] );
            }

            $counts[ $check[ 'status' ] ]++;
        }

        $this->assertSame( $counts, $readiness[ 'counts' ] );

        $keys = array_column( $readiness[ 'checks' ], 'key' );
        $this->assertSame( $keys, array_values( array_unique( $keys ) ), 'the keys are unique' );

        // every check is in every answer, in the order of the catalogue
        $ids = array_values( array_unique( array_column( $readiness[ 'checks' ], 'id' ) ) );
        $this->assertSame( array_keys( ReadinessInspector::CHECKS ), $ids );
    }

    /**
     * Run the inspector directly and count its queries.
     *
     * @param  Customer  $c
     *
     * @return int
     */
    private function queriesOf( Customer $c ): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        app( ReadinessInspector::class )->inspect( $c );

        $n = count( DB::getQueryLog() );

        DB::disableQueryLog();

        return $n;
    }

    /**
     * The statements which write, of what a request runs.
     *
     * @param  callable  $request
     *
     * @return array<int,string>
     */
    private function writesOf( callable $request ): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $request();

        $sql = array_column( DB::getQueryLog(), 'query' );

        DB::disableQueryLog();

        return array_values( array_unique( array_filter( $sql, fn( string $q ) => (bool)preg_match( '/^\s*(insert|update|delete|replace)\b/i', $q ) ) ) );
    }

    // ------------------------------------------------------------------------------ the answer

    public function test_a_member_set_up_completely_is_ready(): void
    {
        $c = $this->readyMember( 'readyall' );

        $r = $this->readiness( $c );

        $this->assertContract( $r );

        $r->assertJsonPath( 'readiness.custid', $c->id )
            ->assertJsonPath( 'readiness.verdict', 'ready' )
            ->assertJsonPath( 'readiness.ready', true );

        $this->assertSame( [], array_diff( $this->statuses( $r ), [ 'pass', 'skip' ] ) );

        $check = $this->checkOf( $r, 'member.current' );
        $this->assertSame( [ 'type' => 'member', 'id' => $c->id ], $check[ 'subject' ] );
        $this->assertNull( $check[ 'protocol' ] );
        $this->assertNull( $check[ 'router' ] );
    }

    public function test_the_ci_member_with_two_lags(): void
    {
        $r = $this->readiness( 2 );

        $this->assertContract( $r );

        // HEAnet: virtual interface 1 with physical interfaces 1 and 2, virtual interface 2 with 3
        foreach( [ 'connection.config:connection=1', 'connection.config:connection=2', 'port.status:physical_interface=1',
                     'port.status:physical_interface=2', 'port.status:physical_interface=3', 'port.link:physical_interface=3',
                     'addresses.ip:vlan_interface=1:ipv4', 'addresses.ip:vlan_interface=2:ipv6', 'addresses.mac:vlan_interface=2' ] as $key ) {
            $this->checkOf( $r, $key );
        }

        // never polled in the CI data
        $this->assertSame( 'unknown', $this->checkOf( $r, 'port.link:physical_interface=1' )[ 'status' ] );

        // the CI data has IRRDB prefixes, but no update of them recorded
        $prefixes = $this->checkOf( $r, 'irrdb.prefixes:ipv4' );
        $this->assertSame( 'fail', $prefixes[ 'status' ] );
        $this->assertTrue( $prefixes[ 'data' ][ 'expected' ] );
        $this->assertTrue( $prefixes[ 'data' ][ 'stored' ] );
        $this->assertNull( $prefixes[ 'data' ][ 'updated_at' ] );
        $this->assertSame( 'pass', $this->checkOf( $r, 'irrdb.source' )[ 'status' ] );

        // in the configuration of the route servers of both VLANs, which never reported an update
        $this->assertSame( [ 'vlan' => 2, 'routers' => [ 7 ], 'included' => true ],
            $this->checkOf( $r, 'route_server.configured:vlan_interface=2:ipv4' )[ 'data' ] );
        $this->assertSame( 'unknown', $this->checkOf( $r, 'route_server.deployed:vlan_interface=1:ipv6:router=30' )[ 'status' ] );

        $r->assertJsonPath( 'readiness.verdict', 'not_ready' );
    }

    public function test_an_unknown_member_or_an_id_which_is_not_a_number_is_404(): void
    {
        $this->readiness( 99999999 )->assertNotFound();
        $this->provisioning( 'GET', 'member/2abc/readiness' )->assertNotFound();
    }

    public function test_only_a_superuser_key_may_ask(): void
    {
        $this->readiness( 2, self::API_KEY_CUSTUSER )->assertForbidden();
        $this->readiness( 2, self::API_KEY_CUSTADMIN )->assertForbidden();
    }

    public function test_any_parameter_is_refused(): void
    {
        foreach( [
            'live=bgp'              => [ 'live' ],
            'timeout=3'             => [ 'timeout' ],
            'live=bgp&timeout=2'    => [ 'live', 'timeout' ],
            'verbose=1'             => [ 'verbose' ],
        ] as $query => $fields ) {
            $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
                ->getJson( "/admin/api/v4/provisioning/member/2/readiness?{$query}" )
                ->assertStatus( 422 )
                ->assertJsonValidationErrors( $fields )
                ->assertJsonPath( "errors.{$fields[0]}.0", "Unknown parameter '{$fields[0]}'. This endpoint takes no parameters." );
        }
    }

    public function test_it_writes_nothing(): void
    {
        $c  = $this->readyMember( 'readyro' );
        $sp = DB::table( 'switchport' )->where( 'id', $this->onlyPhysicalInterface( $this->onlyConnection( $c ) )->switchportid )->first();

        $writes = $this->writesOf( fn() => $this->readiness( $c )->assertOk() );

        // nothing but what authentication writes for every request: when the key was last used
        $this->assertSame( [], array_values( array_filter( $writes, fn( string $q ) => !str_starts_with( $q, 'update `api_keys` set `last_seen_at`' ) ) ) );

        $this->assertEquals( $sp, DB::table( 'switchport' )->where( 'id', $sp->id )->first() );
    }

    public function test_the_number_of_queries_does_not_grow_with_the_connections(): void
    {
        $c = $this->readyMember( 'readyqueries' );
        $this->filterByIrrdb( $c, now() );
        $this->routeServersUpdated();

        $this->assertSame( self::QUERIES, $this->queriesOf( $c ) );

        // a LAG of two ports, and one with IPv4 only
        $second = $this->createConnection( $c->id, $this->freePort( 1 ), [ 'vlanid' => 1, 'lag_framing' => true ] );
        $this->createConnection( $c->id, $this->freePort( 1 ), [ 'vlanid' => 1, 'ipv6enabled' => false ] );

        $this->provisioning( 'POST', "connection/{$second->id}/physical-interface", [
            'switch' => 1, 'switchportid' => $this->freePort( 1 )->id, 'speed' => 10000,
        ] )->assertStatus( 201 );

        $this->filterByIrrdb( $c, now(), false );

        $this->assertSame( self::QUERIES, $this->queriesOf( $c->fresh() ) );

        // IRRDB data never fetched: one more, for whether the scheduled update takes the member in
        DB::table( 'irrdb_update_logs' )->where( 'cust_id', $c->id )->delete();

        $this->assertSame( self::QUERIES + 1, $this->queriesOf( $c->fresh() ) );
    }

    // ------------------------------------------------------------------------------ member

    public function test_a_member_without_a_connection_is_not_ready(): void
    {
        $id = $this->provisioning( 'POST', 'member', [
            'name' => 'Readiness Test bare', 'shortname' => 'readybare', 'abbreviatedName' => 'readybare',
            'type' => Customer::TYPE_FULL, 'status' => Customer::STATUS_NORMAL, 'datejoin' => '2026-01-01', 'autsys' => 65554,
        ] )->assertStatus( 201 )->json( 'member.id' );

        $r = $this->readiness( $id );

        $this->assertContract( $r );
        $r->assertJsonPath( 'readiness.verdict', 'not_ready' )->assertJsonPath( 'readiness.ready', false );

        $this->assertSame( 'fail', $this->checkOf( $r, 'connection.present' )[ 'status' ] );
        $this->assertSame( [ 'connections' => 0, 'with_physical_interface' => 0, 'with_vlan_interface' => 0 ],
            $this->checkOf( $r, 'connection.present' )[ 'data' ] );
        $this->assertSame( 'fail', $this->checkOf( $r, 'users.enabled' )[ 'status' ] );
        $this->assertSame( 'skip', $this->checkOf( $r, 'users.admin' )[ 'status' ] );
        $this->assertSame( 'warn', $this->checkOf( $r, 'member.contact' )[ 'status' ] );

        foreach( [ 'connection.config', 'port.status', 'port.link', 'addresses.ip', 'addresses.mac' ] as $key ) {
            $check = $this->checkOf( $r, $key );
            $this->assertSame( 'skip', $check[ 'status' ], $key );
            $this->assertSame( [ 'type' => 'member', 'id' => $id ], $check[ 'subject' ] );
            $this->assertSame( [], array_filter( $check[ 'data' ], fn( $v ) => $v !== null ) );
        }
    }

    public function test_current_joined_and_left(): void
    {
        $c = $this->readyMember( 'readydates' );

        $cases = [
            // datejoin, dateleave => status, is_current, has_left, left
            [ now()->addDay(), null,                 'pending', false, false, false ],
            [ null, null,                            'fail',    false, false, false ],
            [ now()->subYear(), now()->subDay(),     'fail',    false, true,  true  ],
            [ now()->subYear(), now(),               'fail',    true,  true,  true  ],
            [ now()->subYear(), now()->addMonth(),   'warn',    true,  true,  false ],
            [ now()->subYear(), null,                'pass',    true,  false, false ],
        ];

        foreach( $cases as [ $join, $leave, $status, $current, $hasLeft, $left ] ) {
            DB::table( 'cust' )->where( 'id', $c->id )->update( [ 'datejoin' => $join?->format( 'Y-m-d' ), 'dateleave' => $leave?->format( 'Y-m-d' ) ] );

            $check = $this->checkOf( $this->readiness( $c ), 'member.current' );

            $label = 'join ' . ( $join?->format( 'Y-m-d' ) ?? 'null' ) . ', leave ' . ( $leave?->format( 'Y-m-d' ) ?? 'null' );
            $this->assertSame( $status, $check[ 'status' ], $label );
            $this->assertSame( [
                'is_current'    => $current,
                'has_left'      => $hasLeft,
                'left'          => $left,
                'datejoin'      => $join?->format( 'Y-m-d' ),
                'dateleave'     => $leave?->format( 'Y-m-d' ),
            ], $check[ 'data' ], $label );
        }
    }

    public function test_status(): void
    {
        $c = $this->readyMember( 'readystatus' );

        DB::table( 'cust' )->where( 'id', $c->id )->update( [ 'status' => Customer::STATUS_SUSPENDED ] );
        $r = $this->readiness( $c );
        $this->assertSame( 'fail', $this->checkOf( $r, 'member.status' )[ 'status' ] );
        $this->assertSame( [ 'status' => Customer::STATUS_SUSPENDED ], $this->checkOf( $r, 'member.status' )[ 'data' ] );
        $r->assertJsonPath( 'readiness.verdict', 'not_ready' );

        DB::table( 'cust' )->where( 'id', $c->id )->update( [ 'status' => Customer::STATUS_NOTCONNECTED ] );
        $r = $this->readiness( $c );
        $this->assertSame( 'pending', $this->checkOf( $r, 'member.status' )[ 'status' ] );
        $r->assertJsonPath( 'readiness.verdict', 'pending' )->assertJsonPath( 'readiness.ready', false );

        DB::table( 'cust' )->where( 'id', $c->id )->update( [ 'status' => 9 ] );
        $this->assertSame( 'unknown', $this->checkOf( $this->readiness( $c ), 'member.status' )[ 'status' ] );
    }

    public function test_an_internal_member_is_ready_with_a_warning(): void
    {
        $c = $this->readyMember( 'readyinternal' );

        DB::table( 'cust' )->where( 'id', $c->id )->update( [ 'type' => Customer::TYPE_INTERNAL ] );

        $r = $this->readiness( $c );

        $this->assertSame( 'warn', $this->checkOf( $r, 'member.type' )[ 'status' ] );
        $r->assertJsonPath( 'readiness.verdict', 'ready_with_warnings' )->assertJsonPath( 'readiness.ready', true );

        DB::table( 'cust' )->where( 'id', $c->id )->update( [ 'type' => Customer::TYPE_PROBONO ] );
        $this->readiness( $c )->assertJsonPath( 'readiness.verdict', 'ready' );
    }

    public function test_an_associate_member_needs_no_connection(): void
    {
        $id = $this->provisioning( 'POST', 'member', [
            'name' => 'Readiness Test associate', 'shortname' => 'readyassoc', 'abbreviatedName' => 'readyassoc',
            'type' => Customer::TYPE_ASSOCIATE, 'status' => Customer::STATUS_NORMAL, 'datejoin' => '2026-01-01',
        ] )->assertStatus( 201 )->json( 'member.id' );

        $this->provisioning( 'POST', "member/{$id}/user", [
            'name' => 'Readiness Test User', 'username' => 'readyassoc-user', 'email' => 'readyassoc@example.com',
            'privs' => User::AUTH_CUSTADMIN, 'send_welcome_email' => false,
        ] )->assertStatus( 201 );

        $r = $this->readiness( $id );

        $this->assertContract( $r );
        $r->assertJsonPath( 'readiness.verdict', 'ready' );

        $this->assertSame( [ 'type' => Customer::TYPE_ASSOCIATE, 'connections_expected' => false ], $this->checkOf( $r, 'member.type' )[ 'data' ] );
        $this->assertSame( 'pass', $this->checkOf( $r, 'member.type' )[ 'status' ] );
        $this->assertSame( 'skip', $this->checkOf( $r, 'member.asn' )[ 'status' ] );
        $this->assertSame( 'skip', $this->checkOf( $r, 'member.contact' )[ 'status' ] );

        foreach( $r->json( 'readiness.checks' ) as $check ) {
            if( !in_array( $check[ 'group' ], [ 'member', 'users' ], true ) ) {
                $this->assertSame( 'skip', $check[ 'status' ], $check[ 'key' ] );
                $this->assertSame( 'Associate members have no connections.', $check[ 'message' ] );
            }
        }
    }

    public function test_asn_and_contacts(): void
    {
        $c = $this->readyMember( 'readyasn' );

        DB::table( 'cust' )->where( 'id', $c->id )->update( [ 'autsys' => null, 'nocemail' => '' ] );

        $r = $this->readiness( $c );

        $this->assertSame( 'fail', $this->checkOf( $r, 'member.asn' )[ 'status' ] );
        $this->assertSame( [ 'autsys' => null ], $this->checkOf( $r, 'member.asn' )[ 'data' ] );
        $this->assertSame( 'warn', $this->checkOf( $r, 'member.contact' )[ 'status' ] );
        $this->assertSame( [ 'missing' => [ 'nocemail' ] ], $this->checkOf( $r, 'member.contact' )[ 'data' ] );
    }

    // ------------------------------------------------------------------------------ users

    public function test_users(): void
    {
        $c    = $this->readyMember( 'readyusers' );
        $link = CustomerToUser::where( 'customer_id', $c->id )->firstOrFail();

        $r = $this->readiness( $c );
        $this->assertSame( [ 'users' => [ [ 'user_id' => $link->user_id, 'privs' => User::AUTH_CUSTADMIN, 'enabled' => true, 'last_login_date' => null ] ],
            'peeringdb_oauth' => false ], $this->checkOf( $r, 'users.enabled' )[ 'data' ] );
        $this->assertSame( [ 'admins' => 1 ], $this->checkOf( $r, 'users.admin' )[ 'data' ] );

        // a user, but none who administers the member
        DB::table( 'customer_to_users' )->where( 'id', $link->id )->update( [ 'privs' => User::AUTH_CUSTUSER ] );
        $r = $this->readiness( $c );
        $this->assertSame( 'pass', $this->checkOf( $r, 'users.enabled' )[ 'status' ] );
        $this->assertSame( 'warn', $this->checkOf( $r, 'users.admin' )[ 'status' ] );
        $this->assertSame( [ 'admins' => 0 ], $this->checkOf( $r, 'users.admin' )[ 'data' ] );

        // only a disabled user
        DB::table( 'user' )->where( 'id', $link->user_id )->update( [ 'disabled' => 1 ] );
        $r = $this->readiness( $c );
        $this->assertSame( 'fail', $this->checkOf( $r, 'users.enabled' )[ 'status' ] );
        $this->assertFalse( $this->checkOf( $r, 'users.enabled' )[ 'data' ][ 'users' ][ 0 ][ 'enabled' ] );
        $this->assertSame( 'skip', $this->checkOf( $r, 'users.admin' )[ 'status' ] );

        // ... whose users can log in with PeeringDB instead
        config( [ 'auth.peeringdb.enabled' => true ] );
        DB::table( 'cust' )->where( 'id', $c->id )->update( [ 'peeringdb_oauth' => true ] );
        $r = $this->readiness( $c );
        $this->assertSame( 'warn', $this->checkOf( $r, 'users.enabled' )[ 'status' ] );
        $this->assertTrue( $this->checkOf( $r, 'users.enabled' )[ 'data' ][ 'peeringdb_oauth' ] );
    }

    // ------------------------------------------------------------------------------ connections

    public function test_the_configuration_of_a_connection_comes_from_the_diagnostics(): void
    {
        $c  = $this->readyMember( 'readyconfig' );
        $vi = $this->onlyConnection( $c );

        DB::table( 'virtualinterface' )->where( 'id', $vi->id )->update( [ 'mtu' => 1400 ] );

        $check = $this->checkOf( $this->readiness( $c ), "connection.config:connection={$vi->id}" );

        $this->assertSame( 'fail', $check[ 'status' ] );
        $this->assertSame( [ 'type' => 'connection', 'id' => $vi->id ], $check[ 'subject' ] );
        $this->assertSame( [ [ 'status' => 'fail', 'name' => 'L2 MTU - <1500 (1400)' ] ], $check[ 'data' ][ 'findings' ] );

        DB::table( 'virtualinterface' )->where( 'id', $vi->id )->update( [ 'mtu' => 4000 ] );
        $this->assertSame( 'warn', $this->checkOf( $this->readiness( $c ), "connection.config:connection={$vi->id}" )[ 'status' ] );
    }

    public function test_a_check_which_throws_is_unknown_and_logged(): void
    {
        $c  = $this->readyMember( 'readythrows' );
        $vi = $this->onlyConnection( $c );
        $pi = $this->onlyPhysicalInterface( $vi );

        // the port types of the diagnostics read the switch port of every physical interface
        DB::table( 'physicalinterface' )->where( 'id', $pi->id )->update( [ 'switchportid' => null ] );

        Log::spy();

        $r = $this->readiness( $c );

        $this->assertContract( $r, false );

        $check = $this->checkOf( $r, "connection.config:connection={$vi->id}" );
        $this->assertSame( 'unknown', $check[ 'status' ] );
        $this->assertSame( ReadinessInspector::UNEVALUATED, $check[ 'message' ] );
        $this->assertSame( [ 'findings' => null ], $check[ 'data' ] );

        $this->assertSame( 'fail', $this->checkOf( $r, "port.status:physical_interface={$pi->id}" )[ 'status' ] );
        $this->assertSame( 'skip', $this->checkOf( $r, "port.link:physical_interface={$pi->id}" )[ 'status' ] );

        Log::shouldHaveReceived( 'warning' )->withArgs( fn( string $m ) => str_contains( $m, "readiness check connection.config (connection {$vi->id})" ) )->once();
    }

    // ------------------------------------------------------------------------------ ports

    public function test_the_status_of_a_port(): void
    {
        $c  = $this->readyMember( 'readyport' );
        $pi = $this->onlyPhysicalInterface( $this->onlyConnection( $c ) );

        foreach( [
            PhysicalInterface::STATUS_XCONNECT      => 'pending',
            PhysicalInterface::STATUS_QUARANTINE    => 'pending',
            PhysicalInterface::STATUS_NOTCONNECTED  => 'pending',
            PhysicalInterface::STATUS_DISABLED      => 'fail',
            PhysicalInterface::STATUS_CONNECTED     => 'pass',
        ] as $status => $expected ) {
            DB::table( 'physicalinterface' )->where( 'id', $pi->id )->update( [ 'status' => $status ] );

            $check = $this->checkOf( $this->readiness( $c ), "port.status:physical_interface={$pi->id}" );

            $this->assertSame( $expected, $check[ 'status' ], "status {$status}" );
            $this->assertSame( $status, $check[ 'data' ][ 'status' ] );
        }

        $this->assertSame( [
            'status'                    => PhysicalInterface::STATUS_CONNECTED,
            'speed'                     => 10000,
            'switch'                    => 1,
            'switch_name'               => 'switch1',
            'switchport'                => $pi->switchportid,
            'switchport_name'           => $pi->switchPort->name,
            'fanout_physical_interface' => null,
        ], $check[ 'data' ] );
    }

    public function test_the_link_of_a_port_as_the_snmp_poll_stored_it(): void
    {
        $c   = $this->readyMember( 'readylink' );
        $pi  = $this->onlyPhysicalInterface( $this->onlyConnection( $c ) );
        $key = "port.link:physical_interface={$pi->id}";

        $link = function( array $state, array $interface = [], array $switch = [] ) use( $c, $key ) : array {
            $p = $this->onlyPhysicalInterface( $this->onlyConnection( $c ) );

            DB::table( 'physicalinterface' )->where( 'id', $p->id )->update( array_merge( [ 'status' => PhysicalInterface::STATUS_CONNECTED ], $interface ) );
            DB::table( 'switch' )->where( 'id', 1 )->update( array_merge( [ 'active' => true, 'poll' => true, 'snmppasswd' => 'public' ], $switch ) );
            $this->snmpState( $p, $state );

            return $this->checkOf( $this->readiness( $c ), $key );
        };

        $this->assertSame( 'pass', $link( [] )[ 'status' ] );
        $this->assertSame( 'fail', $link( [ 'ifOperStatus' => Iface::IF_OPER_STATUS_DOWN ] )[ 'status' ] );
        $this->assertSame( 'fail', $link( [ 'ifAdminStatus' => Iface::IF_ADMIN_STATUS_DOWN, 'ifOperStatus' => Iface::IF_OPER_STATUS_DOWN ] )[ 'status' ] );
        $this->assertSame( 'pending', $link( [ 'ifOperStatus' => Iface::IF_OPER_STATUS_DOWN ], [ 'status' => PhysicalInterface::STATUS_XCONNECT ] )[ 'status' ] );
        $this->assertSame( 'pass', $link( [], [ 'status' => PhysicalInterface::STATUS_QUARANTINE ] )[ 'status' ] );
        $this->assertSame( 'skip', $link( [], [ 'status' => PhysicalInterface::STATUS_DISABLED ] )[ 'status' ] );
        $this->assertSame( 'warn', $link( [ 'ifHighSpeed' => 1000 ] )[ 'status' ] );
        $this->assertSame( 'unknown', $link( [ 'lastSnmpPoll' => now()->subHours( 2 )->format( 'Y-m-d H:i:s' ) ] )[ 'status' ] );
        $this->assertSame( 'unknown', $link( [ 'lastSnmpPoll' => null ] )[ 'status' ] );

        // a switch which is not polled cannot tell
        $this->assertSame( 'skip', $link( [ 'ifOperStatus' => Iface::IF_OPER_STATUS_DOWN ], [], [ 'poll' => false ] )[ 'status' ] );
        $this->assertSame( 'skip', $link( [ 'ifOperStatus' => Iface::IF_OPER_STATUS_DOWN ], [], [ 'active' => false ] )[ 'status' ] );
        $this->assertSame( 'skip', $link( [ 'ifOperStatus' => Iface::IF_OPER_STATUS_DOWN ], [], [ 'snmppasswd' => '' ] )[ 'status' ] );

        // the age limit is configurable
        config( [ 'ixp_api.provisioning.readiness.snmp_max_age_minutes' => 180 ] );
        $check = $link( [ 'lastSnmpPoll' => now()->subHours( 2 )->format( 'Y-m-d H:i:s' ), 'ifHighSpeed' => 1000 ] );
        $this->assertSame( 'warn', $check[ 'status' ] );
        $this->assertSame( [ 'ifAdminStatus', 'ifOperStatus', 'ifHighSpeed', 'speed', 'lastSnmpPoll' ], array_keys( $check[ 'data' ] ) );
        $this->assertSame( [ Iface::IF_ADMIN_STATUS_UP, Iface::IF_OPER_STATUS_UP, 1000, 10000 ], array_slice( array_values( $check[ 'data' ] ), 0, 4 ) );

        // the SNMP community decides whether the switch is polled, but is not in the answer
        $this->assertSame( 'warn', $link( [ 'ifHighSpeed' => 1000 ], [], [ 'snmppasswd' => 'readiness-snmp-community' ] )[ 'status' ] );
        $this->assertStringNotContainsString( 'readiness-snmp-community', $this->readiness( $c )->getContent() );
    }

    // ------------------------------------------------------------------------------ addresses

    public function test_addresses_and_macs(): void
    {
        $c   = $this->readyMember( 'readyaddr' );
        $vli = $this->onlyVlanInterface( $this->onlyConnection( $c ) );

        // IPv6 enabled without an address
        DB::table( 'vlaninterface' )->where( 'id', $vli->id )->update( [ 'ipv6addressid' => null, 'ipv6hostname' => 'v6.example.com' ] );
        DB::table( 'l2address' )->where( 'vlan_interface_id', $vli->id )->delete();

        $r = $this->readiness( $c );

        $check = $this->checkOf( $r, "addresses.ip:vlan_interface={$vli->id}:ipv6" );
        $this->assertSame( 'fail', $check[ 'status' ] );
        $this->assertSame( 6, $check[ 'protocol' ] );
        $this->assertSame( [ 'vlan' => 1, 'vlan_name' => 'Peering LAN 1', 'enabled' => true, 'address' => null, 'hostname' => 'v6.example.com' ], $check[ 'data' ] );
        $this->assertSame( 'pass', $this->checkOf( $r, "addresses.ip:vlan_interface={$vli->id}:ipv4" )[ 'status' ] );

        $this->assertSame( 'warn', $this->checkOf( $r, "addresses.mac:vlan_interface={$vli->id}" )[ 'status' ] );
        $this->assertSame( [ 'vlan' => 1, 'mac_count' => 0 ], $this->checkOf( $r, "addresses.mac:vlan_interface={$vli->id}" )[ 'data' ] );

        // neither protocol: one check without a protocol
        DB::table( 'vlaninterface' )->where( 'id', $vli->id )->update( [ 'ipv4enabled' => false, 'ipv6enabled' => false ] );
        $r = $this->readiness( $c );
        $this->assertSame( 'fail', $this->checkOf( $r, "addresses.ip:vlan_interface={$vli->id}" )[ 'status' ] );
        $this->assertNull( $this->checkOf( $r, "addresses.ip:vlan_interface={$vli->id}" )[ 'protocol' ] );

        // ... which a private VLAN does not need
        DB::table( 'vlan' )->where( 'id', 1 )->update( [ 'private' => true ] );
        $this->assertSame( 'skip', $this->checkOf( $this->readiness( $c ), "addresses.ip:vlan_interface={$vli->id}" )[ 'status' ] );
    }

    // ------------------------------------------------------------------------------ irrdb

    public function test_irrdb_checks_skip_a_member_which_is_not_filtered(): void
    {
        $c = $this->readyMember( 'readynoirrdb' );

        $r = $this->readiness( $c );

        $this->assertContract( $r );

        foreach( [ 'irrdb.source', 'irrdb.filtering', 'irrdb.prefixes:ipv4', 'irrdb.prefixes:ipv6', 'irrdb.asns:ipv4', 'irrdb.asns:ipv6' ] as $key ) {
            $this->assertSame( 'skip', $this->checkOf( $r, $key )[ 'status' ], $key );
        }

        $this->assertSame( [ 'fully_filtered' => null, 'more_specifics_allowed' => null ], $this->checkOf( $r, 'irrdb.filtering' )[ 'data' ] );
        $this->assertSame( [ 'irrdb' => null, 'source' => null ], $this->checkOf( $r, 'irrdb.source' )[ 'data' ] );

        // a route server client which is not IRRDB filtered
        DB::table( 'vlaninterface' )->where( 'id', $this->onlyVlanInterface( $this->onlyConnection( $c ) )->id )
            ->update( [ 'rsclient' => true, 'irrdbfilter' => false ] );

        $this->routeServersUpdated();

        $r = $this->readiness( $c );

        $this->assertSame( 'skip', $this->checkOf( $r, 'irrdb.source' )[ 'status' ] );
        $this->assertSame( 'skip', $this->checkOf( $r, 'irrdb.prefixes:ipv4' )[ 'status' ] );

        $filtering = $this->checkOf( $r, 'irrdb.filtering' );
        $this->assertSame( 'warn', $filtering[ 'status' ] );
        $this->assertSame( [ 'fully_filtered' => false, 'more_specifics_allowed' => false ], $filtering[ 'data' ] );
        $r->assertJsonPath( 'readiness.verdict', 'ready_with_warnings' );
    }

    public function test_irrdb_filtering_without_a_source_fails(): void
    {
        $c = $this->readyMember( 'readynosource' );
        $this->filterByIrrdb( $c, now() );

        DB::table( 'cust' )->where( 'id', $c->id )->update( [ 'irrdb' => null ] );

        $r = $this->readiness( $c );

        $this->assertContract( $r );

        $source = $this->checkOf( $r, 'irrdb.source' );
        $this->assertSame( 'fail', $source[ 'status' ] );
        $this->assertSame( [ 'irrdb' => null, 'source' => null ], $source[ 'data' ] );

        // nothing is queried without a source
        $this->assertSame( 'skip', $this->checkOf( $r, 'irrdb.prefixes:ipv4' )[ 'status' ] );
        $this->assertFalse( $this->checkOf( $r, 'irrdb.prefixes:ipv4' )[ 'data' ][ 'expected' ] );

        $r->assertJsonPath( 'readiness.verdict', 'not_ready' );
    }

    public function test_irrdb_data_as_the_tasks_recorded_it(): void
    {
        $c = $this->readyMember( 'readyirrdb', [ 'autsys' => 65554 ] );

        $this->filterByIrrdb( $c, now()->subHour() );
        $this->routeServersUpdated();

        $r = $this->readiness( $c );

        $this->assertContract( $r );
        $r->assertJsonPath( 'readiness.verdict', 'ready' );

        $source = $this->checkOf( $r, 'irrdb.source' );
        $this->assertSame( 'pass', $source[ 'status' ] );
        $this->assertSame( 'RIPE', $source[ 'data' ][ 'source' ] );

        $filtering = $this->checkOf( $r, 'irrdb.filtering' );
        $this->assertSame( 'pass', $filtering[ 'status' ] );
        $this->assertSame( [ 'fully_filtered' => true, 'more_specifics_allowed' => false ], $filtering[ 'data' ] );

        foreach( [ 'irrdb.prefixes', 'irrdb.asns' ] as $id ) {
            foreach( [ 4, 6 ] as $p ) {
                $check = $this->checkOf( $r, "{$id}:ipv{$p}" );

                $this->assertSame( 'pass', $check[ 'status' ], $check[ 'key' ] );
                $this->assertSame( [ 'type' => 'member', 'id' => $c->id ], $check[ 'subject' ] );
                $this->assertSame( $p, $check[ 'protocol' ] );
                $this->assertTrue( $check[ 'data' ][ 'expected' ] );
                $this->assertTrue( $check[ 'data' ][ 'stored' ] );
                $this->assertSame( 'as65554', $check[ 'data' ][ 'query' ] );
                $this->assertSame( 24, $check[ 'data' ][ 'max_age_hours' ] );
                $this->assertEqualsWithDelta( now()->subHour()->getTimestamp(), strtotime( $check[ 'data' ][ 'updated_at' ] ), 5 );
                $this->assertNotNull( $check[ 'data' ][ 'eligible_since' ] );
            }
        }

        // the AS macro is what is queried
        DB::table( 'cust' )->where( 'id', $c->id )->update( [ 'peeringmacro' => 'AS-READINESS' ] );
        $this->assertSame( 'AS-READINESS', $this->checkOf( $this->readiness( $c ), 'irrdb.asns:ipv6' )[ 'data' ][ 'query' ] );

        // more specifics
        DB::table( 'vlaninterface' )->where( 'id', $this->onlyVlanInterface( $this->onlyConnection( $c ) )->id )->update( [ 'rsmorespecifics' => true ] );
        $filtering = $this->checkOf( $this->readiness( $c ), 'irrdb.filtering' );
        $this->assertSame( 'pass', $filtering[ 'status' ] );
        $this->assertTrue( $filtering[ 'data' ][ 'more_specifics_allowed' ] );
    }

    public function test_irrdb_data_not_fetched_yet_is_pending_then_failed(): void
    {
        // just made an IRRDB filtered route server client
        $c = $this->readyMember( 'readyirrdbnew' );
        $this->filterByIrrdb( $c, null, false );

        $r = $this->readiness( $c );

        $check = $this->checkOf( $r, 'irrdb.prefixes:ipv4' );
        $this->assertSame( 'pending', $check[ 'status' ] );
        $this->assertSame( [ true, false, null ], [ $check[ 'data' ][ 'expected' ], $check[ 'data' ][ 'stored' ], $check[ 'data' ][ 'updated_at' ] ] );
        $this->assertSame( 'pending', $this->checkOf( $r, 'irrdb.asns:ipv6' )[ 'status' ] );
        $r->assertJsonPath( 'readiness.verdict', 'pending' );

        // made one longer ago than the IRRDB data may be old
        $this->filterByIrrdb( $c, null, false, now()->subHours( 25 ) );

        $r = $this->readiness( $c );

        $check = $this->checkOf( $r, 'irrdb.prefixes:ipv4' );
        $this->assertSame( 'fail', $check[ 'status' ] );
        $this->assertEqualsWithDelta( now()->subHours( 25 )->getTimestamp(), strtotime( $check[ 'data' ][ 'eligible_since' ] ), 5 );
        $r->assertJsonPath( 'readiness.verdict', 'not_ready' );

        // a later change of its VLAN interface starts the time again
        $vli = $this->onlyVlanInterface( $this->onlyConnection( $c ) );
        DB::table( 'vlaninterface' )->where( 'id', $vli->id )->update( [ 'updated_at' => now()->subHour() ] );
        $this->assertSame( 'pending', $this->checkOf( $this->readiness( $c ), 'irrdb.prefixes:ipv4' )[ 'status' ] );

        // and the limit is configurable
        DB::table( 'vlaninterface' )->where( 'id', $vli->id )->update( [ 'updated_at' => now()->subHours( 25 ) ] );
        config( [ 'ixp_api.provisioning.readiness.irrdb_max_age_hours' => 48 ] );
        $check = $this->checkOf( $this->readiness( $c ), 'irrdb.prefixes:ipv4' );
        $this->assertSame( 'pending', $check[ 'status' ] );
        $this->assertSame( 48, $check[ 'data' ][ 'max_age_hours' ] );
    }

    public function test_saving_the_member_does_not_start_the_time_for_its_irrdb_data_again(): void
    {
        $c = $this->readyMember( 'readyirrdbsaved' );
        $this->filterByIrrdb( $c, null, false, now()->subHours( 25 ) );

        $this->assertSame( 'fail', $this->checkOf( $this->readiness( $c ), 'irrdb.prefixes:ipv4' )[ 'status' ] );

        // as ixp-manager:update-in-peeringdb and update-in-manrs save every member they find listed, every day
        $member = Customer::findOrFail( $c->id );
        $member->in_peeringdb = true;
        $member->save();

        $this->assertGreaterThan( now()->subMinute(), Customer::findOrFail( $c->id )->updated_at );

        $r = $this->readiness( $c );

        $check = $this->checkOf( $r, 'irrdb.prefixes:ipv4' );
        $this->assertSame( 'fail', $check[ 'status' ] );
        $this->assertEqualsWithDelta( now()->subHours( 25 )->getTimestamp(), strtotime( $check[ 'data' ][ 'eligible_since' ] ), 5 );
        $this->assertSame( 'fail', $this->checkOf( $r, 'irrdb.asns:ipv6' )[ 'status' ] );
        $r->assertJsonPath( 'readiness.verdict', 'not_ready' );

        // joining does: a member which joins today, set up before, is fetched from today on
        DB::table( 'cust' )->where( 'id', $c->id )->update( [ 'datejoin' => now()->format( 'Y-m-d' ), 'updated_at' => now()->subHours( 25 ) ] );

        $check = $this->checkOf( $this->readiness( $c ), 'irrdb.prefixes:ipv4' );
        $this->assertSame( 'pending', $check[ 'status' ] );
        $this->assertSame( now()->startOfDay()->toIso8601String(), $check[ 'data' ][ 'eligible_since' ] );
    }

    public function test_irrdb_data_the_scheduled_update_does_not_fetch_stays_pending(): void
    {
        $c = $this->readyMember( 'readyirrdbunsched' );
        $this->filterByIrrdb( $c, null, false, now()->subDays( 3 ) );

        $cases = [
            // the member checks which say why
            'not connected'  => [ [ 'status' => Customer::STATUS_NOTCONNECTED ],                  'member.status',  'pending' ],
            'joins tomorrow' => [ [ 'datejoin' => now()->addDay()->format( 'Y-m-d' ) ],          'member.current', 'pending' ],
            'suspended'      => [ [ 'status' => Customer::STATUS_SUSPENDED ],                     'member.status',  'not_ready' ],
        ];

        foreach( $cases as $label => [ $member, $why, $verdict ] ) {
            DB::table( 'cust' )->where( 'id', $c->id )->update( $member );

            $r = $this->readiness( $c );

            foreach( [ 'irrdb.prefixes:ipv4', 'irrdb.prefixes:ipv6', 'irrdb.asns:ipv4', 'irrdb.asns:ipv6' ] as $key ) {
                $check = $this->checkOf( $r, $key );

                $this->assertSame( 'pending', $check[ 'status' ], "{$label}: {$key}" );
                $this->assertTrue( $check[ 'data' ][ 'expected' ], "{$label}: {$key}" );
                $this->assertNull( $check[ 'data' ][ 'updated_at' ], "{$label}: {$key}" );
                $this->assertStringContainsString( 'POST member/{cust}/irrdb/refresh', $check[ 'message' ], "{$label}: {$key}" );
            }

            $this->assertNotSame( 'pass', $this->checkOf( $r, $why )[ 'status' ], $label );
            $r->assertJsonPath( 'readiness.verdict', $verdict );

            DB::table( 'cust' )->where( 'id', $c->id )->update( [ 'status' => Customer::STATUS_NORMAL, 'datejoin' => now()->subYear()->format( 'Y-m-d' ) ] );
        }

        // once the scheduled update takes the member in, the time counts as before
        $r = $this->readiness( $c );
        $this->assertSame( 'fail', $this->checkOf( $r, 'irrdb.prefixes:ipv4' )[ 'status' ] );
        $r->assertJsonPath( 'readiness.verdict', 'not_ready' );

        // ... and for data it has fetched once, the member's status does not matter
        DB::table( 'irrdb_update_logs' )->insert( [ 'cust_id' => $c->id, 'prefix_v4' => now()->subHour(), 'created_at' => now(), 'updated_at' => now() ] );
        DB::table( 'irrdb_prefix' )->insert( [ 'customer_id' => $c->id, 'prefix' => '192.0.2.0/24', 'protocol' => 4, 'first_seen' => now(), 'last_seen' => now() ] );
        DB::table( 'cust' )->where( 'id', $c->id )->update( [ 'status' => Customer::STATUS_NOTCONNECTED ] );

        $r = $this->readiness( $c );
        $this->assertSame( 'pass', $this->checkOf( $r, 'irrdb.prefixes:ipv4' )[ 'status' ] );
        $this->assertSame( 'pending', $this->checkOf( $r, 'irrdb.prefixes:ipv6' )[ 'status' ] );
    }

    public function test_irrdb_data_updated_long_ago_or_updated_to_nothing(): void
    {
        $c = $this->readyMember( 'readyirrdbold' );

        // two days old
        $this->filterByIrrdb( $c, now()->subDays( 2 ), true, now()->subDays( 3 ) );
        $this->routeServersUpdated();

        $r = $this->readiness( $c );

        $this->assertSame( 'warn', $this->checkOf( $r, 'irrdb.prefixes:ipv4' )[ 'status' ] );
        $this->assertSame( 'warn', $this->checkOf( $r, 'irrdb.asns:ipv6' )[ 'status' ] );
        $r->assertJsonPath( 'readiness.verdict', 'ready_with_warnings' );

        config( [ 'ixp_api.provisioning.readiness.irrdb_max_age_hours' => 72 ] );
        $this->assertSame( 'pass', $this->checkOf( $this->readiness( $c ), 'irrdb.prefixes:ipv4' )[ 'status' ] );

        // updated, but nothing stored
        DB::table( 'irrdb_prefix' )->where( 'customer_id', $c->id )->where( 'protocol', 6 )->delete();

        $r = $this->readiness( $c );

        $check = $this->checkOf( $r, 'irrdb.prefixes:ipv6' );
        $this->assertSame( 'fail', $check[ 'status' ] );
        $this->assertFalse( $check[ 'data' ][ 'stored' ] );
        $this->assertSame( 'pass', $this->checkOf( $r, 'irrdb.prefixes:ipv4' )[ 'status' ] );
        $this->assertSame( 'pass', $this->checkOf( $r, 'irrdb.asns:ipv6' )[ 'status' ] );
    }

    public function test_irrdb_data_of_a_protocol_which_is_not_routed_is_not_expected(): void
    {
        $c = $this->readyMember( 'readyirrdbv4' );
        $this->filterByIrrdb( $c, null, false );

        DB::table( 'vlaninterface' )->where( 'id', $this->onlyVlanInterface( $this->onlyConnection( $c ) )->id )->update( [ 'ipv6enabled' => false ] );

        $r = $this->readiness( $c );

        $this->assertSame( 'pending', $this->checkOf( $r, 'irrdb.prefixes:ipv4' )[ 'status' ] );

        $check = $this->checkOf( $r, 'irrdb.prefixes:ipv6' );
        $this->assertSame( 'skip', $check[ 'status' ] );
        $this->assertFalse( $check[ 'data' ][ 'expected' ] );
        $this->assertNull( $check[ 'data' ][ 'stored' ] );
    }

    // ------------------------------------------------------------------------------ route servers

    public function test_route_server_checks_skip_a_member_which_is_no_route_server_client(): void
    {
        $c   = $this->readyMember( 'readynors' );
        $vli = $this->onlyVlanInterface( $this->onlyConnection( $c ) );

        $r = $this->readiness( $c );

        foreach( [ 4, 6 ] as $p ) {
            $check = $this->checkOf( $r, "route_server.configured:vlan_interface={$vli->id}:ipv{$p}" );
            $this->assertSame( 'skip', $check[ 'status' ] );
            $this->assertSame( [ 'vlan' => 1, 'routers' => null, 'included' => null ], $check[ 'data' ] );
        }

        $deployed = $this->checkOf( $r, 'route_server.deployed' );
        $this->assertSame( 'skip', $deployed[ 'status' ] );
        $this->assertSame( [ 'type' => 'member', 'id' => $c->id ], $deployed[ 'subject' ] );
        $this->assertNull( $deployed[ 'router' ] );
    }

    public function test_a_route_server_client_in_the_configuration_of_route_servers_which_updated(): void
    {
        $c   = $this->readyMember( 'readyrs' );
        $vli = $this->onlyVlanInterface( $this->onlyConnection( $c ) );

        DB::table( 'vlaninterface' )->where( 'id', $vli->id )->update( [ 'rsclient' => true, 'irrdbfilter' => false ] );
        $this->routeServersUpdated();

        $r = $this->readiness( $c );

        $this->assertContract( $r );
        $r->assertJsonPath( 'readiness.verdict', 'ready_with_warnings' );   // not IRRDB filtered

        // the route servers of VLAN 1 - neither its route collector nor its AS112 servers
        foreach( [ 4 => [ 5, 29 ], 6 => [ 6, 30 ] ] as $p => $routers ) {
            $configured = $this->checkOf( $r, "route_server.configured:vlan_interface={$vli->id}:ipv{$p}" );

            $this->assertSame( 'pass', $configured[ 'status' ] );
            $this->assertSame( [ 'vlan' => 1, 'routers' => $routers, 'included' => true ], $configured[ 'data' ] );
            $this->assertSame( [ 'type' => 'vlan_interface', 'id' => $vli->id ], $configured[ 'subject' ] );
            $this->assertSame( $p, $configured[ 'protocol' ] );

            foreach( $routers as $id ) {
                $deployed = $this->checkOf( $r, "route_server.deployed:vlan_interface={$vli->id}:ipv{$p}:router={$id}" );

                $this->assertSame( 'pass', $deployed[ 'status' ] );
                $this->assertSame( $id, $deployed[ 'router' ] );
                $this->assertSame( Router::findOrFail( $id )->handle, $deployed[ 'data' ][ 'handle' ] );
                $this->assertFalse( $deployed[ 'data' ][ 'paused' ] );
                $this->assertFalse( $deployed[ 'data' ][ 'updating' ] );
                $this->assertNotNull( $deployed[ 'data' ][ 'changed_at' ] );
            }
        }

        // no secret of the session is in the answer
        DB::table( 'vlaninterface' )->where( 'id', $vli->id )->update( [ 'ipv4bgpmd5secret' => 'readiness-md5-secret' ] );
        $this->assertStringNotContainsString( 'readiness-md5-secret', $this->readiness( $c )->getContent() );
    }

    public function test_a_route_server_which_has_not_updated_since_the_change(): void
    {
        $c   = $this->readyMember( 'readyrsold' );
        $vli = $this->onlyVlanInterface( $this->onlyConnection( $c ) );
        $key = "route_server.deployed:vlan_interface={$vli->id}:ipv4:router=5";

        DB::table( 'vlaninterface' )->where( 'id', $vli->id )->update( [ 'rsclient' => true, 'irrdbfilter' => false, 'updated_at' => now()->subMinutes( 10 ) ] );
        DB::table( 'physicalinterface' )->where( 'virtualinterfaceid', $vli->virtualinterfaceid )->update( [ 'updated_at' => now()->subMinutes( 10 ) ] );
        DB::table( 'cust' )->where( 'id', $c->id )->update( [ 'created_at' => now()->subMinutes( 10 ), 'updated_at' => now()->subMinutes( 10 ) ] );

        // never reported an update
        $check = $this->checkOf( $this->readiness( $c ), $key );
        $this->assertSame( 'unknown', $check[ 'status' ] );
        $this->assertNull( $check[ 'data' ][ 'last_updated' ] );
        $this->assertNull( $check[ 'data' ][ 'updating' ] );

        // updated before the VLAN interface changed
        $this->routeServersUpdated( now()->subHour() );
        $r = $this->readiness( $c );
        $this->assertSame( 'pending', $this->checkOf( $r, $key )[ 'status' ] );
        $r->assertJsonPath( 'readiness.verdict', 'pending' );

        // ... and updating now
        $this->routeServersUpdated( now()->subHour(), [ 'last_update_started' => now()->subMinute() ] );
        $check = $this->checkOf( $this->readiness( $c ), $key );
        $this->assertSame( 'pending', $check[ 'status' ] );
        $this->assertTrue( $check[ 'data' ][ 'updating' ] );

        // ... and paused
        $this->routeServersUpdated( now()->subHour(), [ 'pause_updates' => true ] );
        $check = $this->checkOf( $this->readiness( $c ), $key );
        $this->assertSame( 'pending', $check[ 'status' ] );
        $this->assertTrue( $check[ 'data' ][ 'paused' ] );

        // paused after an update which took the change in
        $this->routeServersUpdated( now()->subMinutes( 5 ), [ 'pause_updates' => true ] );
        $this->assertSame( 'pass', $this->checkOf( $this->readiness( $c ), $key )[ 'status' ] );

        // a save of the member is no change of the configuration - as ixp-manager:update-in-peeringdb
        // and update-in-manrs save every member they find listed, every day
        $this->routeServersUpdated( now()->subMinutes( 5 ) );

        $member = Customer::findOrFail( $c->id );
        $member->in_peeringdb = true;
        $member->save();

        $this->assertGreaterThan( now()->subMinute(), Customer::findOrFail( $c->id )->updated_at );

        $r     = $this->readiness( $c );
        $check = $this->checkOf( $r, $key );
        $this->assertSame( 'pass', $check[ 'status' ] );
        $this->assertEqualsWithDelta( now()->subMinutes( 10 )->getTimestamp(), strtotime( $check[ 'data' ][ 'changed_at' ] ), 5 );
        $this->assertSame( 'pass', $this->checkOf( $r, "route_server.deployed:vlan_interface={$vli->id}:ipv6:router=6" )[ 'status' ] );

        // a later change of a port is
        DB::table( 'physicalinterface' )->where( 'virtualinterfaceid', $vli->virtualinterfaceid )->update( [ 'updated_at' => now() ] );

        $check = $this->checkOf( $this->readiness( $c ), $key );
        $this->assertSame( 'pending', $check[ 'status' ] );
        $this->assertEqualsWithDelta( now()->getTimestamp(), strtotime( $check[ 'data' ][ 'changed_at' ] ), 5 );

        // a member which joins today, set up before, is in the configuration from today on
        DB::table( 'cust' )->where( 'id', $c->id )->update( [ 'datejoin' => now()->format( 'Y-m-d' ), 'created_at' => now()->subDays( 2 ), 'updated_at' => now()->subDays( 2 ) ] );
        DB::table( 'vlaninterface' )->where( 'id', $vli->id )->update( [ 'updated_at' => now()->subDays( 2 ) ] );
        DB::table( 'physicalinterface' )->where( 'virtualinterfaceid', $vli->virtualinterfaceid )->update( [ 'updated_at' => now()->subDays( 2 ) ] );
        $this->routeServersUpdated( now()->subDay() );

        $check = $this->checkOf( $this->readiness( $c ), $key );
        $this->assertSame( 'pending', $check[ 'status' ] );
        $this->assertSame( now()->startOfDay()->toIso8601String(), $check[ 'data' ][ 'changed_at' ] );

        $this->routeServersUpdated( now()->startOfDay()->addSecond() );
        $this->assertSame( 'pass', $this->checkOf( $this->readiness( $c ), $key )[ 'status' ] );
    }

    /**
     * A join date begins when the database's today reaches it: the route server configuration and
     * the scheduled IRRDB update take a member in by CURRENT_DATE(), in the database session's
     * time zone, which need not be app.timezone. A route server update between the two
     * midnights is no update with the member.
     */
    public function test_a_join_date_begins_at_the_database_s_midnight(): void
    {
        // before any test data, so that its TIMESTAMP columns read back what was written: the
        // local times at +13:00 and -12:00 are 25 hours apart, so one of them is on another day
        $offset = now()->setTimezone( '+13:00' )->format( 'Y-m-d' ) !== now()->format( 'Y-m-d' ) ? '+13:00' : '-12:00';
        DB::statement( "SET time_zone = '{$offset}'" );

        $today  = (string)DB::scalar( 'SELECT CURRENT_DATE()' );
        $joined = Carbon::parse( "{$today} 00:00:00", $offset )->setTimezone( date_default_timezone_get() );

        $this->assertNotSame( now()->format( 'Y-m-d' ), $today );

        $c   = $this->readyMember( 'readydbday' );
        $vli = $this->onlyVlanInterface( $this->onlyConnection( $c ) );
        $key = "route_server.deployed:vlan_interface={$vli->id}:ipv4:router=5";

        $this->filterByIrrdb( $c, null, false, $joined->copy()->subDays( 2 ) );
        DB::table( 'physicalinterface' )->where( 'virtualinterfaceid', $vli->virtualinterfaceid )->update( [ 'updated_at' => $joined->copy()->subDays( 2 ) ] );
        DB::table( 'cust' )->where( 'id', $c->id )->update( [ 'datejoin' => $today ] );

        $this->routeServersUpdated( $joined->copy()->subMinute() );

        $r = $this->readiness( $c );

        $current = $this->checkOf( $r, 'member.current' );
        $this->assertSame( 'pass', $current[ 'status' ] );
        $this->assertTrue( $current[ 'data' ][ 'is_current' ] );

        $this->assertSame( 'pass', $this->checkOf( $r, "route_server.configured:vlan_interface={$vli->id}:ipv4" )[ 'status' ] );

        $check = $this->checkOf( $r, $key );
        $this->assertSame( 'pending', $check[ 'status' ] );
        $this->assertSame( $joined->toIso8601String(), $check[ 'data' ][ 'changed_at' ] );

        $check = $this->checkOf( $r, 'irrdb.prefixes:ipv4' );
        $this->assertSame( 'pending', $check[ 'status' ] );
        $this->assertSame( $joined->toIso8601String(), $check[ 'data' ][ 'eligible_since' ] );

        $this->routeServersUpdated( $joined->copy()->addSecond() );
        $this->assertSame( 'pass', $this->checkOf( $this->readiness( $c ), $key )[ 'status' ] );
    }

    public function test_a_route_server_client_the_configuration_does_not_take_yet(): void
    {
        $c   = $this->readyMember( 'readyrsxc' );
        $vi  = $this->onlyConnection( $c );
        $vli = $this->onlyVlanInterface( $vi );

        DB::table( 'vlaninterface' )->where( 'id', $vli->id )->update( [ 'rsclient' => true, 'irrdbfilter' => false ] );
        $this->routeServersUpdated();

        $configured = fn() => $this->checkOf( $this->readiness( $c ), "route_server.configured:vlan_interface={$vli->id}:ipv4" );

        // awaiting the cross-connect: the port is not connected
        DB::table( 'physicalinterface' )->where( 'virtualinterfaceid', $vi->id )->update( [ 'status' => PhysicalInterface::STATUS_XCONNECT ] );

        $r     = $this->readiness( $c );
        $check = $this->checkOf( $r, "route_server.configured:vlan_interface={$vli->id}:ipv4" );

        $this->assertSame( 'pending', $check[ 'status' ] );
        $this->assertSame( [ 'vlan' => 1, 'routers' => [ 5, 29 ], 'included' => false ], $check[ 'data' ] );
        $this->assertSame( 'skip', $this->checkOf( $r, "route_server.deployed:vlan_interface={$vli->id}:ipv4:router=5" )[ 'status' ] );
        $this->assertSame( 'pending', $this->checkOf( $r, 'port.status:physical_interface=' . $this->onlyPhysicalInterface( $vi )->id )[ 'status' ] );

        DB::table( 'physicalinterface' )->where( 'virtualinterfaceid', $vi->id )->update( [ 'status' => PhysicalInterface::STATUS_CONNECTED ] );
        $this->assertSame( 'pass', $configured()[ 'status' ] );

        // joins tomorrow
        DB::table( 'cust' )->where( 'id', $c->id )->update( [ 'datejoin' => now()->addDay()->format( 'Y-m-d' ) ] );
        $this->assertSame( 'pending', $configured()[ 'status' ] );
        DB::table( 'cust' )->where( 'id', $c->id )->update( [ 'datejoin' => now()->subYear()->format( 'Y-m-d' ) ] );

        // suspended
        DB::table( 'cust' )->where( 'id', $c->id )->update( [ 'status' => Customer::STATUS_SUSPENDED ] );
        $this->assertSame( 'pending', $configured()[ 'status' ] );
        DB::table( 'cust' )->where( 'id', $c->id )->update( [ 'status' => Customer::STATUS_NORMAL ] );

        // IPv6 not enabled
        DB::table( 'vlaninterface' )->where( 'id', $vli->id )->update( [ 'ipv6enabled' => false ] );

        $r = $this->readiness( $c );

        $this->assertSame( 'pass', $this->checkOf( $r, "route_server.configured:vlan_interface={$vli->id}:ipv4" )[ 'status' ] );
        $this->assertSame( 'skip', $this->checkOf( $r, "route_server.configured:vlan_interface={$vli->id}:ipv6" )[ 'status' ] );
        $this->assertNotContains( "route_server.deployed:vlan_interface={$vli->id}:ipv6:router=6", array_column( $r->json( 'readiness.checks' ), 'key' ) );
    }

    public function test_quarantine_route_servers_are_not_considered(): void
    {
        $c   = $this->readyMember( 'readyrsq' );
        $vli = $this->onlyVlanInterface( $this->onlyConnection( $c ) );

        DB::table( 'vlaninterface' )->where( 'id', $vli->id )->update( [ 'rsclient' => true ] );
        DB::table( 'routers' )->where( 'vlan_id', 1 )->update( [ 'quarantine' => true ] );

        $r = $this->readiness( $c );

        $this->assertContract( $r );

        $check = $this->checkOf( $r, "route_server.configured:vlan_interface={$vli->id}:ipv4" );
        $this->assertSame( 'skip', $check[ 'status' ] );
        $this->assertSame( [], $check[ 'data' ][ 'routers' ] );
        $this->assertSame( 'skip', $this->checkOf( $r, 'route_server.deployed' )[ 'status' ] );
    }

    // ------------------------------------------------------------------------------ verdict

    public function test_the_verdict_is_decided_by_the_heaviest_status(): void
    {
        $report = fn( Status ...$statuses ) => tap( new Report( 1, now() ), function( Report $r ) use( $statuses ) {
            foreach( $statuses as $i => $s ) {
                $r->add( new Check( 'member.current', $s, '', [], 'member', $i ) );
            }
        } );

        $this->assertSame( 'ready', $report()->verdict() );
        $this->assertSame( 'ready', $report( Status::Skip )->verdict() );
        $this->assertSame( 'ready', $report( Status::Pass, Status::Skip )->verdict() );
        $this->assertSame( 'ready_with_warnings', $report( Status::Pass, Status::Warn, Status::Skip )->verdict() );
        $this->assertSame( 'unknown', $report( Status::Warn, Status::Unknown, Status::Pass )->verdict() );
        $this->assertSame( 'pending', $report( Status::Unknown, Status::Pending, Status::Warn )->verdict() );
        $this->assertSame( 'not_ready', $report( Status::Pending, Status::Fail, Status::Unknown, Status::Warn )->verdict() );

        $this->assertTrue( $report( Status::Warn )->ready() );
        $this->assertFalse( $report( Status::Unknown )->ready() );

        $this->assertSame( [ 'pass' => 1, 'warn' => 2, 'pending' => 0, 'fail' => 0, 'unknown' => 0, 'skip' => 1 ],
            $report( Status::Warn, Status::Pass, Status::Skip, Status::Warn )->counts() );
    }

    public function test_the_results_of_the_diagnostics(): void
    {
        foreach( [
            DiagnosticResult::TYPE_FATAL    => Status::Fail,
            DiagnosticResult::TYPE_ERROR    => Status::Fail,
            DiagnosticResult::TYPE_WARN     => Status::Warn,
            DiagnosticResult::TYPE_GOOD     => Status::Pass,
            DiagnosticResult::TYPE_INFO     => Status::Pass,
            DiagnosticResult::TYPE_UNKNOWN  => Status::Unknown,
            DiagnosticResult::TYPE_DEBUG    => Status::Pass,
            DiagnosticResult::TYPE_TRACE    => Status::Pass,
        ] as $result => $status ) {
            $this->assertSame( $status, Status::fromDiagnostic( $result ), DiagnosticResult::$RESULT_TYPES_TEXT[ $result ] );
        }
    }

    public function test_a_key_names_the_subject_the_protocol_and_the_router(): void
    {
        $this->assertSame( 'member.current', ( new Check( 'member.current', Status::Pass, '', [], 'member', 5 ) )->key() );
        $this->assertSame( 'addresses.ip:vlan_interface=77:ipv6', ( new Check( 'addresses.ip', Status::Pass, '', [], 'vlan_interface', 77, 6 ) )->key() );
        $this->assertSame( 'route_server.deployed:vlan_interface=77:ipv4:router=6',
            ( new Check( 'route_server.deployed', Status::Pass, '', [], 'vlan_interface', 77, 4, 6 ) )->key() );
        $this->assertSame( 'route_server', ( new Check( 'route_server.deployed', Status::Pass, '', [], 'member', 1 ) )->group() );
    }
}
