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

use Closure, Error;

use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\ProcessResult;
use Illuminate\Queue\{
    MaxAttemptsExceededException,
    TimeoutExceededException
};
use Illuminate\Support\Facades\{
    DB,
    Log,
    Queue,
    RateLimiter
};

use IXP\Exceptions\{
    ConfigurationException,
    GeneralException,
    ProcessException
};

use IXP\Http\Controllers\Api\V4\Provisioning\MemberIrrdbController;

use IXP\Jobs\Provisioning\RefreshMemberIrrdb;

use IXP\Models\{
    Customer,
    IrrdbPrefix,
    IrrdbUpdateLog
};

use IXP\Support\Provisioning\{
    IrrdbRefreshRuns,
    MemberIrrdb
};

use IXP\Tasks\Irrdb\UpdateDb;

use Mockery;

use PHPUnit\Framework\Attributes\DataProvider;

use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyProcessTimedOutException;
use Symfony\Component\Process\Process;

use Tests\Api\Provisioning\Concerns\IrrdbMembers;
use Tests\TestCase;

/**
 * POST member/{cust}/irrdb/refresh, the RefreshMemberIrrdb job behind it, and the refresh in
 * GET member/{cust}/irrdb.
 *
 * The suite runs with QUEUE_CONNECTION=sync, so a refresh runs in the request as on an
 * installation without a queue worker; Queue::fake() stands for one with a worker. bgpq3 /
 * bgpq4 are replaced by a mock of IrrQuerier.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class IrrdbRefreshTest extends TestCase
{
    use IrrdbMembers;

    /**
     * A query utility is needed before anything is started; tests which reach a query bind
     * their own with the calls they expect.
     */
    #[\Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->mockQuerier();
    }

    /**
     * @return array<int,mixed>
     */
    private static function fixture( string $name ): array
    {
        return json_decode( (string)file_get_contents( base_path( "data/ci/known-good/bgpq3/heanet-{$name}.json" ) ), true )[ 'pl' ];
    }

    private function refresh( Customer $c, array $body = [] ): \Illuminate\Testing\TestResponse
    {
        return $this->irrdbApi( 'POST', "member/{$c->id}/irrdb/refresh", $body );
    }

    /**
     * Whether the member's update lock of a type is free - taken and given back again.
     */
    private function lockFree( Customer $c, string $type ): bool
    {
        $lock = UpdateDb::lockFor( $c, $type );

        if( !$lock->get() ) {
            return false;
        }

        $lock->release();
        return true;
    }

    /**
     * Whether the member's refresh lock - the API's own - is free.
     */
    private function refreshLockFree( Customer $c ): bool
    {
        $lock = IrrdbRefreshRuns::lock( $c->id );

        if( !$lock->get() ) {
            return false;
        }

        $lock->release();
        return true;
    }

    private function limitKey( Customer $c ): string
    {
        return 'provisioning-api:irrdb-refresh-limit:' . $c->id;
    }

    /**
     * A query utility which counts the queries - rather than one which refuses them, as the job
     * catches what a mock throws.
     */
    private function countQueries(): \stdClass
    {
        $queries = new \stdClass();
        $queries->n = 0;

        $q = $this->mockQuerier();
        $q->shouldReceive( 'getPrefixList', 'getAsnList' )->andReturnUsing( function() use ( $queries ) {
            $queries->n++;
            return [];
        } );

        return $queries;
    }

    /**
     * The job Queue::fake() caught.
     */
    private function pushedJob(): RefreshMemberIrrdb
    {
        $jobs = Queue::pushed( RefreshMemberIrrdb::class );
        $this->assertCount( 1, $jobs );

        return $jobs->first();
    }

    // ------------------------------------------------------------- running in the request

    public function test_sync_run_returns_200_with_result(): void
    {
        $c = $this->irrdbMember();

        $v4   = array_column( self::fixture( 'prefixes-v4' ), 'prefix' );
        $v6   = array_column( self::fixture( 'prefixes-v6' ), 'prefix' );
        $asns = self::fixture( 'asns' );

        $q = $this->mockQuerier();
        $q->expects( 'getPrefixList' )->with( 'as64511', 4 )->andReturn( $v4 );
        $q->expects( 'getPrefixList' )->with( 'as64511', 6 )->andReturn( $v6 );
        $q->expects( 'getAsnList' )->with( 'as64511', 4 )->andReturn( $asns );
        $q->expects( 'getAsnList' )->with( 'as64511', 6 )->andReturn( $asns );

        $response = $this->refresh( $c )
            ->assertOk()
            ->assertJsonPath( 'irrdb.custid', $c->id )
            ->assertJsonPath( 'irrdb.refresh.state', 'completed' )
            ->assertJsonPath( 'irrdb.refresh.types', [ 'prefix', 'asn' ] )
            ->assertJsonPath( 'irrdb.refresh.protocols', [ 4, 6 ] )
            ->assertJsonPath( 'irrdb.refresh.error', null )
            ->assertJsonPath( 'irrdb.refresh.result.prefix.ipv4', [ 'outcome' => 'updated', 'total' => count( $v4 ), 'added' => count( $v4 ), 'removed' => 0 ] )
            ->assertJsonPath( 'irrdb.refresh.result.prefix.ipv6', [ 'outcome' => 'updated', 'total' => count( $v6 ), 'added' => count( $v6 ), 'removed' => 0 ] )
            ->assertJsonPath( 'irrdb.refresh.result.asn.ipv4.outcome', 'updated' )
            ->assertJsonPath( 'irrdb.refresh.result.asn.ipv6.total', count( $asns ) )
            ->assertJsonPath( 'irrdb.prefix.ipv4.count', count( $v4 ) )
            ->assertJsonPath( 'irrdb.prefix.ipv6.count', count( $v6 ) )
            ->assertJsonPath( 'irrdb.asn.ipv4.count', count( $asns ) );

        $this->assertNotNull( $response->json( 'irrdb.prefix.ipv4.updated_at' ) );
        $this->assertNotNull( $response->json( 'irrdb.refresh.started_at' ) );
        $this->assertNotNull( $response->json( 'irrdb.refresh.finished_at' ) );
        $this->assertSame( [ 'network', 'database', 'processing' ], array_keys( $response->json( 'irrdb.refresh.result.prefix.seconds' ) ) );

        $this->assertCount( count( $v4 ), $this->prefixesOf( $c, 4 ) );
        $this->assertNotNull( IrrdbUpdateLog::where( 'cust_id', $c->id )->value( 'asn_v6' ) );

        $this->assertTrue( $this->lockFree( $c, 'prefix' ) );
        $this->assertTrue( $this->lockFree( $c, 'asn' ) );
        $this->assertTrue( $this->refreshLockFree( $c ) );

        // and GET reports the same refresh:
        $this->irrdbApi( 'GET', "member/{$c->id}/irrdb" )
            ->assertOk()
            ->assertJsonPath( 'irrdb.refresh', $response->json( 'irrdb.refresh' ) );
    }

    public function test_a_second_refresh_reports_added_and_removed_entries(): void
    {
        $c = $this->irrdbMember( [ 'ipv6enabled' => false ] );
        $this->storePrefixes( $c, 4, [ '192.0.2.0/24', '198.51.100.0/24' ] );

        $q = $this->mockQuerier();
        $q->expects( 'getPrefixList' )->with( 'as64511', 4 )->andReturn( [ '198.51.100.0/24', '203.0.113.0/24', '203.0.113.0/25' ] );

        $this->refresh( $c, [ 'type' => 'prefix', 'protocol' => 4 ] )
            ->assertOk()
            ->assertJsonPath( 'irrdb.refresh.result.prefix.ipv4', [ 'outcome' => 'updated', 'total' => 3, 'added' => 2, 'removed' => 1 ] )
            ->assertJsonPath( 'irrdb.refresh.result.prefix.ipv6', null )
            ->assertJsonPath( 'irrdb.refresh.result.asn', null );

        $this->assertSame( [ '198.51.100.0/24', '203.0.113.0/24', '203.0.113.0/25' ], $this->prefixesOf( $c, 4 ) );
    }

    public function test_protocol_6_only_queries_ipv6(): void
    {
        $c = $this->irrdbMember();
        $this->storePrefixes( $c, 4, [ '192.0.2.0/24' ] );
        $this->storeAsns( $c, 4, [ 64496 ] );

        $q = $this->mockQuerier();
        $q->expects( 'getPrefixList' )->with( 'as64511', 6 )->andReturn( [ '2001:db8::/32' ] );
        $q->expects( 'getAsnList' )->with( 'as64511', 6 )->andReturn( [ 64511 ] );

        $this->refresh( $c, [ 'protocol' => 6 ] )
            ->assertOk()
            ->assertJsonPath( 'irrdb.refresh.protocols', [ 6 ] )
            ->assertJsonPath( 'irrdb.refresh.result.prefix.ipv4', null )
            ->assertJsonPath( 'irrdb.refresh.result.prefix.ipv6.outcome', 'updated' )
            ->assertJsonPath( 'irrdb.refresh.result.asn.ipv6.outcome', 'updated' );

        $this->assertSame( [ '192.0.2.0/24' ], $this->prefixesOf( $c, 4 ) );
        $this->assertSame( [ 64496 ], $this->asnsOf( $c, 4 ) );
        $this->assertSame( [ '2001:db8::/32' ], $this->prefixesOf( $c, 6 ) );
    }

    public function test_type_asn_only(): void
    {
        $c = $this->irrdbMember( [ 'ipv6enabled' => false ] );

        $q = $this->mockQuerier();
        $q->shouldNotReceive( 'getPrefixList' );
        $q->expects( 'getAsnList' )->with( 'as64511', 4 )->andReturn( [ 64511 ] );

        $this->refresh( $c, [ 'type' => 'asn', 'protocol' => 4 ] )
            ->assertOk()
            ->assertJsonPath( 'irrdb.refresh.types', [ 'asn' ] )
            ->assertJsonPath( 'irrdb.refresh.result.prefix', null )
            ->assertJsonPath( 'irrdb.refresh.result.asn.ipv4.outcome', 'updated' );

        // only the lock of the type refreshed was taken, and it was given back:
        $this->assertTrue( $this->lockFree( $c, 'asn' ) );
    }

    public function test_empty_irr_answer_keeps_data(): void
    {
        $c = $this->irrdbMember( [ 'ipv6enabled' => false ] );
        $this->storePrefixes( $c, 4, [ '192.0.2.0/24' ] );

        $q = $this->mockQuerier();
        $q->expects( 'getPrefixList' )->with( 'as64511', 4 )->andReturn( [] );

        $response = $this->refresh( $c, [ 'type' => 'prefix', 'protocol' => 4 ] )
            ->assertOk()
            ->assertJsonPath( 'irrdb.refresh.result.prefix.ipv4', [ 'outcome' => 'irr_empty', 'total' => 0, 'added' => 0, 'removed' => 0 ] )
            ->assertJsonPath( 'irrdb.prefix.ipv4.updated_at', null );

        $this->assertStringContainsString( 'returned none', $response->json( 'irrdb.refresh.result.prefix.message' ) );
        $this->assertSame( [ '192.0.2.0/24' ], $this->prefixesOf( $c, 4 ) );
    }

    public function test_both_protocols_clear_the_one_which_is_not_filtered(): void
    {
        // as the scheduled update does: an IPv4-only route server client loses its IPv6 data
        $c = $this->irrdbMember( [ 'ipv6enabled' => false ] );
        $this->storePrefixes( $c, 6, [ '2001:db8::/32' ] );

        $q = $this->mockQuerier();
        $q->expects( 'getPrefixList' )->with( 'as64511', 4 )->andReturn( [ '192.0.2.0/24' ] );
        $q->shouldNotReceive( 'getAsnList' );

        $this->refresh( $c, [ 'type' => 'prefix' ] )
            ->assertOk()
            ->assertJsonPath( 'irrdb.refresh.result.prefix.ipv4.outcome', 'updated' )
            ->assertJsonPath( 'irrdb.refresh.result.prefix.ipv6', [ 'outcome' => 'cleared', 'total' => 0, 'added' => 0, 'removed' => null ] );

        $this->assertSame( [], $this->prefixesOf( $c, 6 ) );
        $this->assertSame( [ '192.0.2.0/24' ], $this->prefixesOf( $c, 4 ) );
    }

    // ------------------------------------------------------------- queued for a worker

    public function test_queued_run_returns_202_with_location(): void
    {
        Queue::fake();

        $c = $this->irrdbMember();

        $response = $this->refresh( $c, [ 'type' => 'prefix', 'protocol' => 4 ] )
            ->assertStatus( 202 )
            ->assertHeader( 'Location', route( 'api-v4-provisioning@member-irrdb-show', [ 'cust' => $c->id ] ) )
            ->assertHeader( 'Retry-After', '10' )
            ->assertJsonPath( 'irrdb.refresh.state', 'queued' )
            ->assertJsonPath( 'irrdb.refresh.started_at', null )
            ->assertJsonPath( 'irrdb.refresh.result', [ 'prefix' => null, 'asn' => null ] );

        $job = $this->pushedJob();

        $this->assertSame( $c->id, $job->customerId );
        $this->assertSame( $response->json( 'irrdb.refresh.id' ), $job->runId );
        $this->assertSame( [ 'prefix' ], $job->types );
        $this->assertSame( 4, $job->protocol );
        $this->assertSame( 1, $job->tries );
        $this->assertSame( UpdateDb::LOCK_SECONDS, $job->timeout );

        // the lock is held from the request until the job has run - the scheduler leaves the member alone:
        $this->assertFalse( $this->lockFree( $c, 'prefix' ) );
        $this->assertTrue( $this->lockFree( $c, 'asn' ) );
        $this->assertFalse( $this->refreshLockFree( $c ) );

        $this->mockQuerier()->expects( 'getPrefixList' )->with( 'as64511', 4 )->andReturn( [ '192.0.2.0/24' ] );

        $job->handle();

        $this->irrdbApi( 'GET', "member/{$c->id}/irrdb" )
            ->assertOk()
            ->assertJsonPath( 'irrdb.refresh.id', $job->runId )
            ->assertJsonPath( 'irrdb.refresh.state', 'completed' )
            ->assertJsonPath( 'irrdb.refresh.result.prefix.ipv4.outcome', 'updated' )
            ->assertJsonPath( 'irrdb.prefix.ipv4.count', 1 );

        $this->assertTrue( $this->lockFree( $c, 'prefix' ) );
        $this->assertTrue( $this->refreshLockFree( $c ) );
    }

    public function test_second_post_while_queued_is_409_naming_the_run(): void
    {
        Queue::fake();

        $c  = $this->irrdbMember();
        $id = $this->refresh( $c )->assertStatus( 202 )->json( 'irrdb.refresh.id' );

        $response = $this->refresh( $c )
            ->assertStatus( 409 )
            ->assertJsonPath( 'reason', 'refresh_running' );

        $this->assertStringContainsString( $id, $response->json( 'message' ) );
        $this->assertStringContainsString( 'queued', $response->json( 'message' ) );

        Queue::assertPushed( RefreshMemberIrrdb::class, 1 );
        $this->assertSame( 1, RateLimiter::attempts( $this->limitKey( $c ) ) );

        $this->irrdbApi( 'GET', "member/{$c->id}/irrdb" )->assertJsonPath( 'irrdb.refresh.id', $id );
    }

    public function test_a_refresh_of_the_other_type_while_one_is_queued_is_409(): void
    {
        Queue::fake();

        $c = $this->irrdbMember( [ 'ipv6enabled' => false ] );

        $id     = $this->refresh( $c, [ 'type' => 'prefix', 'protocol' => 4 ] )->assertStatus( 202 )->json( 'irrdb.refresh.id' );
        $job    = $this->pushedJob();
        $record = IrrdbRefreshRuns::latest( $c->id );

        // the update locks are per type, but the record is per member - so the refreshes of a
        // member through the API take turns:
        $response = $this->refresh( $c, [ 'type' => 'asn', 'protocol' => 4 ] )
            ->assertStatus( 409 )
            ->assertJsonPath( 'reason', 'refresh_running' );

        $this->assertStringContainsString( $id, $response->json( 'message' ) );

        Queue::assertPushed( RefreshMemberIrrdb::class, 1 );
        $this->assertSame( $record, IrrdbRefreshRuns::latest( $c->id ) );
        $this->assertSame( 1, RateLimiter::attempts( $this->limitKey( $c ) ) );
        $this->assertTrue( $this->lockFree( $c, 'asn' ) );

        // the first one's result is not lost:
        $this->mockQuerier()->expects( 'getPrefixList' )->with( 'as64511', 4 )->andThrow( new ProcessException( 'Error executing command' ) );
        $job->handle();

        $this->irrdbApi( 'GET', "member/{$c->id}/irrdb" )
            ->assertJsonPath( 'irrdb.refresh.id', $id )
            ->assertJsonPath( 'irrdb.refresh.state', 'failed' )
            ->assertJsonPath( 'irrdb.refresh.error.kind', 'irr_query' );

        // and once it has ended, the other type can be refreshed:
        $this->refresh( $c, [ 'type' => 'asn', 'protocol' => 4 ] )->assertStatus( 202 );
    }

    public function test_a_refresh_during_a_refresh_in_the_request_is_409_and_the_first_answers_with_its_own_result(): void
    {
        $c = $this->irrdbMember( [ 'ipv6enabled' => false ] );

        $during = null;

        $this->mockQuerier()->expects( 'getPrefixList' )->with( 'as64511', 4 )->andReturnUsing( function() use ( $c, &$during ) {
            // a refresh of the ASNs is requested while the prefixes are being refreshed:
            $during = $this->refresh( $c, [ 'type' => 'asn', 'protocol' => 4 ] );

            return [ '192.0.2.0/24' ];
        } );

        $response = $this->refresh( $c, [ 'type' => 'prefix', 'protocol' => 4 ] )
            ->assertOk()
            ->assertJsonPath( 'irrdb.refresh.state', 'completed' )
            ->assertJsonPath( 'irrdb.refresh.types', [ 'prefix' ] )
            ->assertHeaderMissing( 'Location' );

        $during->assertStatus( 409 )->assertJsonPath( 'reason', 'refresh_running' );
        $this->assertStringContainsString( $response->json( 'irrdb.refresh.id' ), $during->json( 'message' ) );

        $this->assertSame( 1, RateLimiter::attempts( $this->limitKey( $c ) ) );
        $this->assertTrue( $this->lockFree( $c, 'prefix' ) );
        $this->assertTrue( $this->lockFree( $c, 'asn' ) );
    }

    public function test_the_refresh_lock_decides_refresh_running_not_the_record(): void
    {
        Queue::fake();

        $c = $this->irrdbMember();

        // the refresh which holds the lock has no record (any more) - the cache dropped it:
        $held = IrrdbRefreshRuns::lock( $c->id, 'another-refresh' );
        $this->assertTrue( $held->get() );

        $this->refresh( $c )
            ->assertStatus( 409 )
            ->assertJsonPath( 'reason', 'refresh_running' )
            ->assertJsonPath( 'message', "Another IRRDB refresh of this member is queued or running. GET member/{$c->id}/irrdb "
                . 'tells when it has ended. Nothing was started.' );

        $this->assertTrue( $this->lockFree( $c, 'prefix' ) );
        $this->assertTrue( $this->lockFree( $c, 'asn' ) );
        $held->release();

        // a record which says queued without the lock held is no refresh in the way - the
        // scheduled update is, which holds the update lock:
        IrrdbRefreshRuns::queued( $c, 'without-its-lock', [ 'prefix', 'asn' ], [ 4, 6 ], 'someone' );
        $scheduler = UpdateDb::lockFor( $c, 'prefix' );
        $this->assertTrue( $scheduler->get() );

        $this->refresh( $c )
            ->assertStatus( 409 )
            ->assertJsonPath( 'reason', 'update_in_progress' );

        $scheduler->release();
        $this->assertSame( 'without-its-lock', IrrdbRefreshRuns::latest( $c->id )[ 'id' ] );
        Queue::assertNothingPushed();
    }

    public function test_lock_held_by_the_scheduler_is_409(): void
    {
        Queue::fake();

        $c = $this->irrdbMember();

        // the scheduled irrdb:update-asn-db is updating this member right now:
        $scheduler = UpdateDb::lockFor( $c, 'asn' );
        $this->assertTrue( $scheduler->get() );

        $this->refresh( $c )
            ->assertStatus( 409 )
            ->assertJsonPath( 'reason', 'update_in_progress' )
            ->assertJsonFragment( [ 'message' => "Another process - the scheduled irrdb:update-asn-db, the web UI or a manual run - is "
                . "updating this member's IRRDB asn data right now. Nothing was started; try again in a few minutes." ] );

        // the locks it took first were given back, and nothing was started or counted:
        $this->assertTrue( $this->lockFree( $c, 'prefix' ) );
        $this->assertTrue( $this->refreshLockFree( $c ) );
        Queue::assertNothingPushed();
        $this->assertSame( 0, RateLimiter::attempts( $this->limitKey( $c ) ) );
        $this->assertNull( IrrdbRefreshRuns::latest( $c->id ) );

        // a refresh of the other type is not in its way:
        $this->refresh( $c, [ 'type' => 'prefix' ] )->assertStatus( 202 );

        $scheduler->release();
    }

    public function test_the_lock_keeps_the_scheduled_update_off_the_member(): void
    {
        Queue::fake();

        $c = $this->irrdbMember();
        $this->refresh( $c, [ 'type' => 'prefix' ] )->assertStatus( 202 );

        $this->mockQuerier()->shouldNotReceive( 'getPrefixList' );

        $this->artisan( 'irrdb:update-prefix-db', [ '--id' => $c->id ] )
            ->expectsOutputToContain( 'skipped' )
            ->assertExitCode( 0 );
    }

    // ------------------------------------------------------------- refusals

    public function test_member_without_rs_filtering_is_409_with_the_web_message(): void
    {
        Queue::fake();

        $c = $this->irrdbMember( [ 'irrdbfilter' => false ] );

        $response = $this->refresh( $c )
            ->assertStatus( 409 )
            ->assertJsonPath( 'reason', 'not_rs_filtered' );

        $this->assertSame( MemberIrrdb::WEB_REFUSAL . ' Nothing was started.', $response->json( 'message' ) );

        Queue::assertNothingPushed();
        $this->assertTrue( $this->lockFree( $c, 'prefix' ) );
        $this->assertNull( IrrdbRefreshRuns::latest( $c->id ) );
    }

    public function test_a_protocol_the_member_is_not_filtered_for_is_409(): void
    {
        Queue::fake();

        $c = $this->irrdbMember( [ 'ipv6enabled' => false ] );

        $response = $this->refresh( $c, [ 'protocol' => 6 ] )
            ->assertStatus( 409 )
            ->assertJsonPath( 'reason', 'not_rs_filtered' );

        $this->assertStringContainsString( 'IPv6', $response->json( 'message' ) );

        $this->refresh( $c, [ 'protocol' => 4 ] )->assertStatus( 202 );
    }

    public function test_member_without_irrdb_source_is_409_and_keeps_data(): void
    {
        Queue::fake();

        $c = $this->irrdbMember( [], [ 'irrdb' => null ] );
        $this->storePrefixes( $c, 4, [ '192.0.2.0/24' ] );

        $response = $this->refresh( $c )
            ->assertStatus( 409 )
            ->assertJsonPath( 'reason', 'no_irrdb_source' );

        $this->assertStringEndsWith( 'lists the sources). Nothing was started.', $response->json( 'message' ) );

        Queue::assertNothingPushed();
        $this->assertSame( [ '192.0.2.0/24' ], $this->prefixesOf( $c, 4 ) );
    }

    public function test_unusable_querier_is_503(): void
    {
        Queue::fake();

        $c = $this->irrdbMember();

        $this->noQuerier();
        $this->refresh( $c )->assertStatus( 503 )->assertJsonPath( 'reason', 'querier_unavailable' );

        config( [ 'ixp.irrdb.utility' => 'bgpq4', 'ixp.irrdb.bgpq4.path' => '/nonexistent/bgpq4' ] );
        $response = $this->refresh( $c )->assertStatus( 503 )->assertJsonPath( 'reason', 'querier_unavailable' );
        $this->assertStringContainsString( 'IXP_IRRDB_BGPQ4_PATH', $response->json( 'message' ) );

        Queue::assertNothingPushed();
        $this->assertTrue( $this->lockFree( $c, 'prefix' ) );
        $this->assertSame( 0, RateLimiter::attempts( $this->limitKey( $c ) ) );
    }

    public function test_a_cache_without_locks_is_503(): void
    {
        Queue::fake();

        $c = $this->irrdbMember();
        $this->mockQuerier();

        config( [ 'cache.stores.irrdb-refresh-test' => [ 'driver' => 'null' ], 'cache.default' => 'irrdb-refresh-test' ] );

        $this->refresh( $c )->assertStatus( 503 )->assertJsonPath( 'reason', 'cache_unsuitable' );

        Queue::assertNothingPushed();
    }

    public function test_unknown_body_key_is_422(): void
    {
        Queue::fake();

        $c = $this->irrdbMember();

        $this->refresh( $c, [ 'protocols' => 6 ] )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'protocols' ] );

        Queue::assertNothingPushed();
    }

    public static function invalidBodies(): array
    {
        return [
            'unknown type'          => [ [ 'type' => 'route' ], 'type' ],
            'type not a string'     => [ [ 'type' => [ 'prefix' ] ], 'type' ],
            'unknown protocol'      => [ [ 'protocol' => 5 ], 'protocol' ],
            'protocol as a word'    => [ [ 'protocol' => 'ipv6' ], 'protocol' ],
            'protocol as a boolean' => [ [ 'protocol' => true ], 'protocol' ],
        ];
    }

    #[DataProvider( 'invalidBodies' )]
    public function test_invalid_type_or_protocol_is_422( array $body, string $field ): void
    {
        Queue::fake();

        $this->refresh( $this->irrdbMember(), $body )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ $field ] );

        Queue::assertNothingPushed();
    }

    public function test_the_protocol_may_be_a_string(): void
    {
        Queue::fake();

        $this->refresh( $this->irrdbMember(), [ 'type' => 'asn', 'protocol' => '6' ] )->assertStatus( 202 );

        $this->assertSame( 6, $this->pushedJob()->protocol );
    }

    public function test_eleventh_refresh_within_an_hour_is_429_with_retry_after(): void
    {
        $c = $this->irrdbMember( [ 'ipv6enabled' => false ] );

        $this->mockQuerier()->shouldReceive( 'getPrefixList' )->andReturn( [ '192.0.2.0/24' ] );

        for( $i = 1; $i < MemberIrrdbController::REFRESH_LIMIT; $i++ ) {
            $this->refresh( $c, [ 'type' => 'prefix', 'protocol' => 4 ] )->assertOk();
        }

        // a refusal does not count:
        $scheduler = UpdateDb::lockFor( $c, 'prefix' );
        $scheduler->get();
        $this->refresh( $c, [ 'type' => 'prefix', 'protocol' => 4 ] )->assertStatus( 409 );
        $scheduler->release();

        $this->refresh( $c, [ 'type' => 'prefix', 'protocol' => 4 ] )->assertOk();

        $response = $this->refresh( $c, [ 'type' => 'prefix', 'protocol' => 4 ] )
            ->assertStatus( 429 )
            ->assertHeader( 'Retry-After' );

        $this->assertGreaterThan( 0, (int)$response->headers->get( 'Retry-After' ) );
        $this->assertLessThanOrEqual( MemberIrrdbController::REFRESH_WINDOW, (int)$response->headers->get( 'Retry-After' ) );

        // the limit is per member:
        $this->refresh( $this->irrdbMember( [ 'ipv6enabled' => false ] ), [ 'type' => 'prefix', 'protocol' => 4 ] )->assertOk();
    }

    public function test_needs_a_superuser_key(): void
    {
        Queue::fake();

        $c = $this->irrdbMember();

        $this->irrdbApi( 'POST', "member/{$c->id}/irrdb/refresh", [], self::API_KEY_CUSTADMIN )->assertForbidden();

        Queue::assertNothingPushed();
    }

    public function test_unknown_member_is_404(): void
    {
        $this->irrdbApi( 'POST', 'member/99999999/irrdb/refresh' )->assertNotFound();
    }

    // ------------------------------------------------------------- failures

    public static function irrQueryFailures(): array
    {
        return [
            'bgpq exits non-zero'   => [ fn() => new ProcessException( 'Error executing command with: bgpq3 -l pl -j as64511' ) ],
            'bgpq answers garbage'  => [ fn() => new GeneralException( 'Could not decode JSON response from BGPQ3' ) ],
            'bgpq times out'        => [ function() {
                $process = new Process( [ 'bgpq3' ] );
                return new ProcessTimedOutException( new SymfonyProcessTimedOutException( $process, SymfonyProcessTimedOutException::TYPE_GENERAL ),
                    new ProcessResult( $process ) );
            } ],
        ];
    }

    #[DataProvider( 'irrQueryFailures' )]
    public function test_bgpq_failure_is_503_and_releases_locks( Closure $exception ): void
    {
        $c = $this->irrdbMember();
        $this->storePrefixes( $c, 4, [ '192.0.2.0/24' ] );

        $this->mockQuerier()->expects( 'getPrefixList' )->with( 'as64511', 4 )->andThrow( $exception() );

        $response = $this->refresh( $c )
            ->assertStatus( 503 )
            ->assertJsonPath( 'reason', 'irr_query_failed' );

        $this->assertStringStartsWith( 'The IRRDB refresh failed: ', $response->json( 'message' ) );

        $this->irrdbApi( 'GET', "member/{$c->id}/irrdb" )
            ->assertJsonPath( 'irrdb.refresh.state', 'failed' )
            ->assertJsonPath( 'irrdb.refresh.error.kind', 'irr_query' )
            ->assertJsonPath( 'irrdb.refresh.result', [ 'prefix' => null, 'asn' => null ] );

        $this->assertSame( [ '192.0.2.0/24' ], $this->prefixesOf( $c, 4 ) );
        $this->assertTrue( $this->lockFree( $c, 'prefix' ) );
        $this->assertTrue( $this->lockFree( $c, 'asn' ) );
        $this->assertTrue( $this->refreshLockFree( $c ) );
    }

    public function test_a_query_utility_which_has_become_unusable_is_503(): void
    {
        $c = $this->irrdbMember();
        $this->storePrefixes( $c, 4, [ '192.0.2.0/24' ] );

        // usable when the request checked it, not when the refresh ran - say, a bgpq4 which was removed:
        $this->mockQuerier()->expects( 'getPrefixList' )->with( 'as64511', 4 )
            ->andThrow( new ConfigurationException( 'Cannot find or execute bgpq4 - check IXP_IRRDB_BGPQ4_PATH.' ) );

        $response = $this->refresh( $c )
            ->assertStatus( 503 )
            ->assertJsonPath( 'reason', 'querier_unavailable' );

        $this->assertStringStartsWith( 'The IRRDB refresh failed: Cannot find or execute bgpq4', $response->json( 'message' ) );

        $this->irrdbApi( 'GET', "member/{$c->id}/irrdb" )
            ->assertJsonPath( 'irrdb.refresh.state', 'failed' )
            ->assertJsonPath( 'irrdb.refresh.error.kind', 'configuration' );

        $this->assertSame( [ '192.0.2.0/24' ], $this->prefixesOf( $c, 4 ) );
        $this->assertTrue( $this->lockFree( $c, 'prefix' ) );
        $this->assertTrue( $this->lockFree( $c, 'asn' ) );
        $this->assertTrue( $this->refreshLockFree( $c ) );
    }

    public function test_a_failure_after_the_prefixes_keeps_their_result(): void
    {
        $c = $this->irrdbMember( [ 'ipv6enabled' => false ] );

        $q = $this->mockQuerier();
        $q->expects( 'getPrefixList' )->with( 'as64511', 4 )->andReturn( [ '192.0.2.0/24' ] );
        $q->expects( 'getAsnList' )->with( 'as64511', 4 )->andThrow( new ProcessException( 'Error executing command' ) );

        $this->refresh( $c, [ 'protocol' => 4 ] )->assertStatus( 503 );

        $this->irrdbApi( 'GET', "member/{$c->id}/irrdb" )
            ->assertJsonPath( 'irrdb.refresh.state', 'failed' )
            ->assertJsonPath( 'irrdb.refresh.result.prefix.ipv4.outcome', 'updated' )
            ->assertJsonPath( 'irrdb.refresh.result.asn', null )
            ->assertJsonPath( 'irrdb.prefix.ipv4.count', 1 );
    }

    public function test_internal_failure_is_500_without_sql_in_body(): void
    {
        $c = $this->irrdbMember();

        Log::spy();

        $this->mockQuerier()->expects( 'getPrefixList' )->andReturnUsing( fn() => DB::select( 'SELECT * FROM irrdb_no_such_table' ) );

        $response = $this->refresh( $c )->assertStatus( 500 )->assertJsonMissingPath( 'reason' );

        $this->assertStringNotContainsString( 'irrdb_no_such_table', $response->getContent() );
        $this->assertStringNotContainsString( 'SQLSTATE', $response->getContent() );

        Log::shouldHaveReceived( 'error' )->with( Mockery::pattern( '/irrdb_no_such_table/' ) )->once();

        $this->irrdbApi( 'GET', "member/{$c->id}/irrdb" )->assertJsonPath( 'irrdb.refresh.error.kind', 'internal' );
        $this->assertTrue( $this->lockFree( $c, 'prefix' ) );
    }

    public function test_an_error_inside_the_tasks_transaction_is_rolled_back(): void
    {
        $c = $this->irrdbMember( [ 'ipv6enabled' => false ] );

        // UpdateDb rolls back on an Exception only; an Error would leave its transaction open
        // unless the refresh rolled it back:
        IrrdbPrefix::creating( fn() => throw new Error( 'interrupted' ) );

        $this->mockQuerier()->expects( 'getPrefixList' )->with( 'as64511', 4 )->andReturn( [ '192.0.2.0/24' ] );

        $level = DB::transactionLevel();

        $this->refresh( $c, [ 'type' => 'prefix' ] )->assertStatus( 500 );

        $this->assertSame( $level, DB::transactionLevel() );
        $this->assertSame( [], $this->prefixesOf( $c, 4 ) );
    }

    public function test_a_queue_which_refuses_the_job_is_500_and_releases_the_locks(): void
    {
        // QUEUE_CONNECTION=database without the jobs table, which IXP Manager does not create:
        config( [ 'queue.default' => 'database', 'queue.connections.database.table' => 'irrdb_no_such_jobs_table' ] );

        $c = $this->irrdbMember();
        $this->mockQuerier();

        $this->refresh( $c )
            ->assertStatus( 500 )
            ->assertJsonMissingPath( 'reason' );

        $this->assertTrue( $this->lockFree( $c, 'prefix' ) );
        $this->assertTrue( $this->lockFree( $c, 'asn' ) );
        $this->assertTrue( $this->refreshLockFree( $c ) );

        $this->irrdbApi( 'GET', "member/{$c->id}/irrdb" )
            ->assertJsonPath( 'irrdb.refresh.state', 'failed' )
            ->assertJsonPath( 'irrdb.refresh.error.kind', 'internal' );

        // it did not start, so it does not count - and leaves no window behind:
        $this->assertSame( 0, RateLimiter::attempts( $this->limitKey( $c ) ) );
        $this->assertSame( 0, RateLimiter::availableIn( $this->limitKey( $c ) ) );
    }

    /**
     * A refresh the queue refuses is taken back from the count - also with refreshes counted
     * before it, which keep counting.
     */
    public function test_a_refresh_the_queue_refuses_does_not_count(): void
    {
        $c = $this->irrdbMember( [ 'ipv6enabled' => false ] );

        $this->mockQuerier()->shouldReceive( 'getPrefixList' )->andReturn( [ '192.0.2.0/24' ] );

        for( $i = 1; $i < MemberIrrdbController::REFRESH_LIMIT; $i++ ) {
            $this->refresh( $c, [ 'type' => 'prefix', 'protocol' => 4 ] )->assertOk();
        }

        $queue = config( 'queue.default' );

        // QUEUE_CONNECTION=database without the jobs table, which IXP Manager does not create:
        config( [ 'queue.default' => 'database', 'queue.connections.database.table' => 'irrdb_no_such_jobs_table' ] );

        $this->refresh( $c, [ 'type' => 'prefix', 'protocol' => 4 ] )->assertStatus( 500 );

        $this->assertSame( MemberIrrdbController::REFRESH_LIMIT - 1, RateLimiter::attempts( $this->limitKey( $c ) ) );
        $this->assertGreaterThan( 0, RateLimiter::availableIn( $this->limitKey( $c ) ) );

        config( [ 'queue.default' => $queue ] );

        // the last refresh within the limit is still to be had, and then no more:
        $this->refresh( $c, [ 'type' => 'prefix', 'protocol' => 4 ] )->assertOk();
        $this->refresh( $c, [ 'type' => 'prefix', 'protocol' => 4 ] )->assertStatus( 429 );
    }

    // ------------------------------------------------------------- the job in a worker

    public function test_job_second_delivery_does_nothing(): void
    {
        Queue::fake();

        $c = $this->irrdbMember( [ 'ipv6enabled' => false ] );
        $this->refresh( $c, [ 'type' => 'prefix', 'protocol' => 4 ] )->assertStatus( 202 );

        $job = $this->pushedJob();

        $this->mockQuerier()->expects( 'getPrefixList' )->once()->andReturn( [ '192.0.2.0/24' ] );

        $job->handle();
        $finished = IrrdbRefreshRuns::latest( $c->id );

        ( clone $job )->handle();

        $this->assertSame( $finished, IrrdbRefreshRuns::latest( $c->id ) );
    }

    public function test_failed_with_max_attempts_while_running_keeps_state_and_locks(): void
    {
        Queue::fake();

        $c = $this->irrdbMember();
        $this->refresh( $c )->assertStatus( 202 );

        $job = $this->pushedJob();
        IrrdbRefreshRuns::running( $c->id, $job->runId );

        // the queue delivered the job again after retry_after while the first delivery runs:
        $job->failed( new MaxAttemptsExceededException( 'has been attempted too many times.' ) );

        $this->assertSame( 'running', IrrdbRefreshRuns::latest( $c->id )[ 'state' ] );
        $this->assertFalse( $this->lockFree( $c, 'prefix' ) );
        $this->assertFalse( $this->lockFree( $c, 'asn' ) );
        $this->assertFalse( $this->refreshLockFree( $c ) );

        // ... or after it has ended:
        IrrdbRefreshRuns::completed( $c->id, $job->runId, [ 'prefix' => null, 'asn' => null ] );
        $job->failed( new MaxAttemptsExceededException( 'has been attempted too many times.' ) );

        $this->assertSame( 'completed', IrrdbRefreshRuns::latest( $c->id )[ 'state' ] );
    }

    public function test_failed_with_max_attempts_before_the_refresh_started_marks_failed(): void
    {
        Queue::fake();

        $c = $this->irrdbMember();
        $this->refresh( $c )->assertStatus( 202 );

        // the worker of the first delivery died before it got to handle():
        $this->pushedJob()->failed( new MaxAttemptsExceededException( 'has been attempted too many times.' ) );

        $this->assertSame( 'failed', IrrdbRefreshRuns::latest( $c->id )[ 'state' ] );
        $this->assertTrue( $this->lockFree( $c, 'prefix' ) );
        $this->assertTrue( $this->lockFree( $c, 'asn' ) );
        $this->assertTrue( $this->refreshLockFree( $c ) );
    }

    public function test_failed_with_timeout_marks_failed_and_releases_locks(): void
    {
        Queue::fake();

        $c = $this->irrdbMember();
        $this->refresh( $c )->assertStatus( 202 );

        $job = $this->pushedJob();
        IrrdbRefreshRuns::running( $c->id, $job->runId );

        $job->failed( new TimeoutExceededException( 'has timed out.' ) );

        $this->irrdbApi( 'GET', "member/{$c->id}/irrdb" )
            ->assertJsonPath( 'irrdb.refresh.state', 'failed' )
            ->assertJsonPath( 'irrdb.refresh.error', [ 'kind' => 'internal',
                'message' => 'The refresh took longer than ' . UpdateDb::LOCK_SECONDS . ' seconds and was stopped.' ] );

        $this->assertTrue( $this->lockFree( $c, 'prefix' ) );
        $this->assertTrue( $this->lockFree( $c, 'asn' ) );
        $this->assertTrue( $this->refreshLockFree( $c ) );
    }

    public function test_the_end_of_the_process_during_a_refresh_is_recorded(): void
    {
        Queue::fake();

        $c = $this->irrdbMember();
        $this->refresh( $c )->assertStatus( 202 );

        $job = $this->pushedJob();
        IrrdbRefreshRuns::running( $c->id, $job->runId );

        // as the shutdown function handle() registers runs after a fatal error:
        ( fn() => $this->shutdown() )->call( $job );

        $this->assertSame( 'failed', IrrdbRefreshRuns::latest( $c->id )[ 'state' ] );
        $this->assertTrue( $this->lockFree( $c, 'prefix' ) );
        $this->assertTrue( $this->refreshLockFree( $c ) );

        // and does nothing once handle() has finished:
        $this->refresh( $c, [ 'type' => 'prefix' ] )->assertStatus( 202 );
        $done = Queue::pushed( RefreshMemberIrrdb::class )->last();
        $this->mockQuerier()->expects( 'getPrefixList' )->twice()->andReturn( [ '192.0.2.0/24' ] );
        $done->handle();

        ( fn() => $this->shutdown() )->call( $done );

        $this->assertSame( 'completed', IrrdbRefreshRuns::latest( $c->id )[ 'state' ] );
    }

    public function test_a_member_deleted_before_the_job_runs(): void
    {
        Queue::fake();

        $c = $this->irrdbMember();
        $this->refresh( $c )->assertStatus( 202 );

        $job = $this->pushedJob();

        DB::table( 'vlaninterface' )->whereIn( 'virtualinterfaceid', DB::table( 'virtualinterface' )->where( 'custid', $c->id )->pluck( 'id' ) )->delete();
        DB::table( 'virtualinterface' )->where( 'custid', $c->id )->delete();
        DB::table( 'cust' )->where( 'id', $c->id )->delete();

        $this->mockQuerier()->shouldNotReceive( 'getPrefixList', 'getAsnList' );

        $job->handle();

        $this->assertSame( [ 'kind' => 'internal', 'message' => 'The member no longer exists.' ], IrrdbRefreshRuns::latest( $c->id )[ 'error' ] );
        $this->assertTrue( UpdateDb::lockFor( $c->id, 'prefix' )->get() );
    }

    public function test_a_refresh_nobody_ran_is_lost_once_its_locks_have_expired(): void
    {
        Queue::fake();

        $c = $this->irrdbMember();
        $this->refresh( $c )->assertStatus( 202 );

        $this->travel( UpdateDb::LOCK_SECONDS + 1 )->seconds();

        $this->irrdbApi( 'GET', "member/{$c->id}/irrdb" )->assertJsonPath( 'irrdb.refresh.state', 'lost' );

        $this->travelBack();
    }

    public function test_a_job_whose_locks_have_expired_leaves_a_newer_refresh_alone(): void
    {
        Queue::fake();

        $c = $this->irrdbMember( [ 'ipv6enabled' => false ] );
        $this->refresh( $c, [ 'type' => 'prefix', 'protocol' => 4 ] )->assertStatus( 202 );
        $old = $this->pushedJob();

        // no worker for more than an hour - the refresh is lost, and the caller starts another one:
        $this->travel( UpdateDb::LOCK_SECONDS + 1 )->seconds();
        $this->irrdbApi( 'GET', "member/{$c->id}/irrdb" )->assertJsonPath( 'irrdb.refresh.state', 'lost' );

        $this->refresh( $c, [ 'type' => 'prefix', 'protocol' => 4 ] )->assertStatus( 202 );
        $record = IrrdbRefreshRuns::latest( $c->id );

        // then the worker comes back, and gets to the old job first:
        $queries = $this->countQueries();
        Log::spy();

        $old->handle();

        $this->assertSame( 0, $queries->n );
        $this->assertSame( $record, IrrdbRefreshRuns::latest( $c->id ) );
        $this->assertFalse( $this->lockFree( $c, 'prefix' ) );
        $this->assertFalse( $this->refreshLockFree( $c ) );
        Log::shouldHaveReceived( 'warning' )->with( Mockery::pattern( "/{$old->runId}.*nothing was done/" ) )->once();

        $this->travelBack();
    }

    public function test_a_job_whose_locks_have_expired_is_recorded_as_failed(): void
    {
        Queue::fake();

        $c = $this->irrdbMember( [ 'ipv6enabled' => false ] );
        $this->refresh( $c, [ 'type' => 'prefix', 'protocol' => 4 ] )->assertStatus( 202 );
        $job = $this->pushedJob();

        $this->travel( UpdateDb::LOCK_SECONDS + 1 )->seconds();

        // the scheduled update has been at the member in the meantime:
        $scheduler = UpdateDb::lockFor( $c, 'prefix' );
        $this->assertTrue( $scheduler->get() );

        $queries = $this->countQueries();

        $job->handle();

        $this->assertSame( 0, $queries->n );

        $this->irrdbApi( 'GET', "member/{$c->id}/irrdb" )
            ->assertJsonPath( 'irrdb.refresh.id', $job->runId )
            ->assertJsonPath( 'irrdb.refresh.state', 'failed' )
            ->assertJsonPath( 'irrdb.refresh.error.kind', 'internal' )
            ->assertJsonPath( 'irrdb.refresh.result', [ 'prefix' => null, 'asn' => null ] );

        $this->assertStringContainsString( 'nothing was done', IrrdbRefreshRuns::latest( $c->id )[ 'error' ][ 'message' ] );

        // the lock somebody else holds now stays theirs:
        $this->assertFalse( $this->lockFree( $c, 'prefix' ) );
        $scheduler->release();

        $this->travelBack();
    }

    public function test_a_job_which_starts_late_holds_its_locks_for_their_lifetime_from_its_start(): void
    {
        Queue::fake();

        $c = $this->irrdbMember( [ 'ipv6enabled' => false ] );
        $this->refresh( $c, [ 'type' => 'prefix', 'protocol' => 4 ] )->assertStatus( 202 );
        $job = $this->pushedJob();

        // the worker gets to the job 50 minutes after the request ...
        $this->travel( UpdateDb::LOCK_SECONDS - 600 )->seconds();

        $during = [];

        $this->mockQuerier()->expects( 'getPrefixList' )->with( 'as64511', 4 )->andReturnUsing( function() use ( $c, &$during ) {
            // ... and the refresh takes 20 minutes, past the hour after the request:
            $this->travel( 1200 )->seconds();

            $during = [
                'prefix'  => $this->lockFree( $c, 'prefix' ),
                'refresh' => $this->refreshLockFree( $c ),
                'state'   => $this->irrdbApi( 'GET', "member/{$c->id}/irrdb" )->json( 'irrdb.refresh.state' ),
            ];

            return [ '192.0.2.0/24' ];
        } );

        $job->handle();

        $this->assertSame( [ 'prefix' => false, 'refresh' => false, 'state' => 'running' ], $during );
        $this->assertSame( 'completed', IrrdbRefreshRuns::latest( $c->id )[ 'state' ] );
        $this->assertTrue( $this->lockFree( $c, 'prefix' ) );
        $this->assertTrue( $this->refreshLockFree( $c ) );

        // a refresh still running an hour after it started is lost:
        IrrdbRefreshRuns::queued( $c, 'stuck', [ 'prefix' ], [ 4 ], 'someone' );
        IrrdbRefreshRuns::running( $c->id, 'stuck' );
        $this->travel( UpdateDb::LOCK_SECONDS - 1 )->seconds();
        $this->irrdbApi( 'GET', "member/{$c->id}/irrdb" )->assertJsonPath( 'irrdb.refresh.state', 'running' );
        $this->travel( 2 )->seconds();
        $this->irrdbApi( 'GET', "member/{$c->id}/irrdb" )->assertJsonPath( 'irrdb.refresh.state', 'lost' );

        $this->travelBack();
    }
}
