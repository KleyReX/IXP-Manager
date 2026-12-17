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

use Illuminate\Database\Events\{
    QueryExecuted,
    TransactionBeginning,
    TransactionCommitted
};

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;

use IXP\Models\Customer;
use IXP\Models\IPv4Address;
use IXP\Models\SwitchPort;

use IXP\Support\DatabaseLock;
use IXP\Support\Provisioning\AsnGuard;

use Tests\Api\Provisioning\Concerns\UsesSecondConnection;
use Tests\TestCase;

/**
 * The lock on an AS number: two requests for one AS number run one after the other, and the
 * second sees what the first committed.
 *
 * This test's connection reads with READ COMMITTED (beginDatabaseTransaction()). A request
 * outside a test takes the lock before its transaction and checks outside it, so it sees every
 * commit before the lock was granted. Inside RefreshDatabase's transaction, under MySQL's
 * REPEATABLE READ, it would see the snapshot of its first read instead - from before another
 * connection committed anything.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class DuplicateAsnConcurrencyTest extends TestCase
{
    use UsesSecondConnection;

    private const string PREFIX = 'provasnc';

    private const int ASN = 64510;

    #[\Override]
    public function beginDatabaseTransaction()
    {
        DB::statement( 'SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED' );

        parent::beginDatabaseTransaction();
    }

    public function setUp(): void
    {
        parent::setUp();

        if( !DatabaseLock::available() ) {
            $this->markTestSkipped( 'named locks need MySQL or MariaDB' );
        }

        $this->purge();
    }

    public function tearDown(): void
    {
        $this->purge();
        $this->closeOtherConnection();

        parent::tearDown();
    }

    /**
     * Remove the member another process committed: it is outside the test's transaction. By its
     * shortname exactly - a range would wait for the rows this test's transaction holds.
     */
    private function purge(): void
    {
        $this->otherConnection()->table( 'cust' )->where( 'shortname', self::PREFIX . 'first' )->delete();
    }

    private static function lock(): string
    {
        return DatabaseLock::name( AsnGuard::LOCK . self::ASN );
    }

    private function create( string $suffix, array $extra = [] ): TestResponse
    {
        return $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->postJson( '/admin/api/v4/provisioning/member', array_merge( [
                'name'              => "Duplicate ASN Concurrency {$suffix}",
                'shortname'         => self::PREFIX . $suffix,
                'abbreviatedName'   => self::PREFIX . $suffix,
                'type'              => Customer::TYPE_FULL,
                'status'            => Customer::STATUS_NORMAL,
                'datejoin'          => '2026-01-01',
                'autsys'            => self::ASN,
                'duplicate_asn'     => 'refuse',
            ], $extra ) );
    }

    /**
     * Two requests for one AS number at the same moment: the second waits for the lock the
     * first holds, and then sees the member the first created.
     *
     * Two requests cannot run at the same time in one PHP process, so the first one is another
     * process. It takes the lock, waits until this process's request waits for it too, creates
     * its member, commits and releases the lock.
     */
    public function testTwoRequestsForOneAsNumberRunOneAfterTheOther(): void
    {
        $c   = config( 'database.connections.' . config( 'database.default' ) );
        $dsn = !empty( $c[ 'unix_socket' ] )
            ? "mysql:unix_socket={$c['unix_socket']};dbname={$c['database']}"
            : "mysql:host={$c['host']};port={$c['port']};dbname={$c['database']}";

        // the settings go to the other process through a pipe, not on its command line
        $script = '<?php $p = ' . var_export( [
            'dsn' => $dsn, 'username' => $c[ 'username' ], 'password' => $c[ 'password' ],
            'lock' => self::lock(), 'shortname' => self::PREFIX . 'first', 'asn' => self::ASN,
        ], true ) . ";\n" . <<<'PHP'
            $db   = new PDO( $p['dsn'], $p['username'], $p['password'], [ PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ] );
            $lock = $db->quote( $p['lock'] );

            if( (int)$db->query( "SELECT GET_LOCK({$lock}, 0)" )->fetchColumn() !== 1 ) {
                echo "busy\n";
                exit( 1 );
            }

            echo "locked\n";

            // until a connection to this database waits for a named lock - this test's request
            $waiting = $db->prepare( "SELECT COUNT(*) FROM information_schema.PROCESSLIST
                WHERE ID <> CONNECTION_ID() AND DB = DATABASE() AND STATE = 'User lock'" );

            for( $until = microtime( true ) + 10, $waited = false; !$waited && microtime( true ) < $until; ) {
                $waiting->execute();

                if( !( $waited = (int)$waiting->fetchColumn() > 0 ) ) {
                    usleep( 10000 );
                }
            }

            $db->prepare( 'INSERT INTO cust ( name, shortname, type, status, autsys, datejoin, created_at )
                VALUES ( ?, ?, 1, 1, ?, CURDATE(), NOW() )' )->execute( [ 'First request', $p['shortname'], $p['asn'] ] );

            $id = (int)$db->lastInsertId();
            $db->query( "SELECT RELEASE_LOCK({$lock})" );

            echo json_encode( [ 'id' => $id, 'waited' => $waited ] ), "\n";
            PHP;

        $process = proc_open( [ PHP_BINARY ], [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
        $this->assertIsResource( $process );

        fwrite( $pipes[ 0 ], $script );
        fclose( $pipes[ 0 ] );
        stream_set_timeout( $pipes[ 1 ], 15 );

        try {
            if( ( $line = fgets( $pipes[ 1 ] ) ) !== "locked\n" ) {
                $this->fail( 'the other process did not take the lock: ' . $line . stream_get_contents( $pipes[ 2 ] ) );
            }

            $response = $this->create( 'second' );
            $first    = json_decode( (string)fgets( $pipes[ 1 ] ), true );
        } finally {
            fclose( $pipes[ 1 ] );
            fclose( $pipes[ 2 ] );
            proc_close( $process );
        }

        $this->assertIsArray( $first );
        $this->assertTrue( $first[ 'waited' ], 'the request did not wait for the lock' );

        $response->assertStatus( 409 )
            ->assertJsonPath( 'reason', 'asn_in_use' )
            ->assertJsonPath( 'members.*.id', [ $first[ 'id' ] ] );

        $this->assertNull( Customer::where( 'shortname', self::PREFIX . 'second' )->first() );
    }

    /**
     * A request which does not get the lock in time is refused with `asn_locked` - having checked
     * and written nothing - and goes through once the lock is free.
     */
    public function testARequestWhichDoesNotGetTheLockIsRefused(): void
    {
        $this->assertSame( 1, (int)$this->otherConnection()->selectOne( 'SELECT GET_LOCK(?, 0) AS l', [ self::lock() ] )->l );

        $checked = 0;
        DB::listen( function( QueryExecuted $q ) use ( &$checked ) {
            $checked += (int)str_contains( $q->sql, '`autsys` = ?' );
        } );

        $started  = microtime( true );
        $response = $this->create( 'waiting' )->assertStatus( 409 );

        $this->assertSame( [ 'message', 'reason' ], array_keys( $response->json() ) );
        $response->assertJsonPath( 'reason', 'asn_locked' )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'AS' . self::ASN ) && str_contains( $m, 'Nothing was created' )
                && str_contains( $m, 'Retry' ) );

        $this->assertGreaterThanOrEqual( AsnGuard::LOCK_SECONDS - 0.5, microtime( true ) - $started, 'the lock was not waited for' );
        $this->assertSame( 0, $checked, 'the AS number was checked without the lock' );
        $this->assertNull( Customer::where( 'shortname', self::PREFIX . 'waiting' )->first() );

        $this->closeOtherConnection( self::lock() );

        $this->create( 'waiting' )->assertStatus( 201 );
    }

    /**
     * A change to the AS number which does not get the lock in time is refused the same way,
     * and changes nothing.
     */
    public function testAChangeWhichDoesNotGetTheLockIsRefused(): void
    {
        $id     = $this->create( 'changing', [ 'autsys' => self::ASN + 1 ] )->assertStatus( 201 )->json( 'member.id' );
        $member = Customer::findOrFail( $id );
        $before = $member->getAttributes();

        $this->assertSame( 1, (int)$this->otherConnection()->selectOne( 'SELECT GET_LOCK(?, 0) AS l', [ self::lock() ] )->l );

        $change = fn() => $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->patchJson( "/admin/api/v4/provisioning/member/{$id}", [ 'autsys' => self::ASN, 'duplicate_asn' => 'refuse' ] );

        $change()->assertStatus( 409 )
            ->assertExactJson( [
                'message' => 'Another request for AS' . self::ASN . ' is being processed. Nothing was changed. Retry the request.',
                'reason'  => 'asn_locked',
            ] );

        $this->assertEquals( $before, $member->fresh()->getAttributes(), 'a refused PATCH changed the member' );

        $this->closeOtherConnection( self::lock() );

        $change()->assertOk()->assertJsonPath( 'changed', [ 'autsys' ] );
        $this->assertTrue( $this->lockIsFree( self::lock() ), 'the lock was not released' );
    }

    /**
     * The lock is taken before the transaction begins, held through its commit and released
     * after it - so that the next request's check sees what this one committed.
     */
    public function testTheLockSpansTheTransaction(): void
    {
        $default = config( 'database.default' );
        $events  = [];

        DB::listen( function( QueryExecuted $q ) use ( &$events, $default ) {
            if( $q->connectionName !== $default ) {
                return;
            }

            foreach( [ 'GET_LOCK' => 'lock', 'RELEASE_LOCK' => 'release', 'insert into `cust`' => 'insert' ] as $sql => $event ) {
                if( str_contains( $q->sql, $sql ) ) {
                    $events[] = $event;
                }
            }
        } );

        Event::listen( TransactionBeginning::class, function() use ( &$events ) {
            $events[] = 'begin';
        } );

        Event::listen( TransactionCommitted::class, function() use ( &$events ) {
            $events[] = 'commit';
            $events[] = $this->lockIsFree( self::lock() ) ? 'free at commit' : 'held at commit';
        } );

        $this->create( 'spans' )->assertStatus( 201 );

        $this->assertSame( [ 'lock', 'begin', 'insert', 'commit', 'held at commit', 'release' ], $events );
        $this->assertTrue( $this->lockIsFree( self::lock() ) );
    }

    /**
     * A refusal, and a failure inside the transaction, release the lock as well.
     */
    public function testTheLockIsReleasedAfterARefusalAndAFailure(): void
    {
        $this->create( 'held', [ 'duplicate_asn' => 'allow' ] )->assertStatus( 201 );

        $this->create( 'refused' )->assertStatus( 409 )->assertJsonPath( 'reason', 'asn_in_use' );
        $this->assertTrue( $this->lockIsFree( self::lock() ), 'a refusal kept the lock' );

        // an order whose connection fails once its member has been written: an address outside the pool
        $sp = SwitchPort::whereIn( 'type', [ SwitchPort::TYPE_UNSET, SwitchPort::TYPE_PEERING ] )
            ->whereDoesntHave( 'physicalInterface' )
            ->whereHas( 'switcher', fn( $q ) => $q->where( 'active', true ) )
            ->firstOrFail();

        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->postJson( '/admin/api/v4/provisioning/onboarding', [
                'member'     => [
                    'name' => 'Duplicate ASN Concurrency failed', 'shortname' => self::PREFIX . 'failed',
                    'abbreviatedName' => 'failed', 'type' => Customer::TYPE_FULL, 'status' => Customer::STATUS_NORMAL,
                    'datejoin' => '2026-01-01', 'autsys' => self::ASN + 1, 'duplicate_asn' => 'refuse',
                ],
                'connection' => [
                    'vlanid' => IPv4Address::whereDoesntHave( 'vlanInterface' )->value( 'vlanid' ),
                    'switch' => $sp->switchid, 'switchportid' => $sp->id, 'speed' => 10000,
                    'ipv4enabled' => true, 'ipv4address' => '203.0.113.249', 'ipv4hostname' => 'provasnc.example.com',
                    'ipv6enabled' => false,
                ],
            ] )
            ->assertStatus( 422 );

        $this->assertNull( Customer::where( 'shortname', self::PREFIX . 'failed' )->first(), 'the member was not rolled back' );
        $this->assertTrue( $this->lockIsFree( DatabaseLock::name( AsnGuard::LOCK . ( self::ASN + 1 ) ) ), 'a failure kept the lock' );
    }
}
