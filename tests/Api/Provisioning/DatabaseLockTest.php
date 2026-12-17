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

use RuntimeException;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\DB;

use IXP\Support\DatabaseLock;
use IXP\Support\DatabaseLockTimeout;

use Tests\Api\Provisioning\Concerns\UsesSecondConnection;
use Tests\TestCase;

/**
 * The named database lock: its name on the server, and that it is held exactly while the
 * callback runs.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class DatabaseLockTest extends TestCase
{
    use UsesSecondConnection;

    private const string NAME = 'ixpm_test_lock';

    public function setUp(): void
    {
        parent::setUp();

        if( !DatabaseLock::available() ) {
            $this->markTestSkipped( 'named locks need MySQL or MariaDB' );
        }
    }

    /**
     * Lock names are server-wide: the database's own name, hashed, keeps installations which
     * share a server apart.
     */
    public function testTheNameEndsInAHashOfTheDatabase(): void
    {
        $this->assertSame( self::NAME . '_' . substr( sha1( (string)DB::connection()->getDatabaseName() ), 0, 16 ),
            DatabaseLock::name( self::NAME ) );
    }

    /**
     * MySQL refuses a lock name of more than 64 characters. A longer name is cut to that, and
     * two names which differ only beyond the cut still name two locks.
     */
    public function testALongNameIsCutAndStaysDistinct(): void
    {
        $base  = 'ixpm_test_' . str_repeat( 'x', 60 );
        $one   = DatabaseLock::name( $base . '_1' );
        $two   = DatabaseLock::name( $base . '_2' );

        $this->assertSame( DatabaseLock::MAX_LENGTH, strlen( $one ) );
        $this->assertSame( DatabaseLock::MAX_LENGTH, strlen( $two ) );
        $this->assertNotSame( $one, $two );
        $this->assertStringStartsWith( 'ixpm_test_xxx', $one );

        // the server takes it
        $this->assertSame( 1, (int)DB::selectOne( 'SELECT GET_LOCK(?, 0) AS l', [ $one ] )->l );
        $this->assertSame( 1, (int)DB::selectOne( 'SELECT RELEASE_LOCK(?) AS l', [ $one ] )->l );
    }

    /**
     * Another connection cannot take the lock while the callback runs, and can once it has
     * returned. The callback's value is returned.
     */
    public function testTheLockIsHeldWhileTheCallbackRuns(): void
    {
        $lock = DatabaseLock::name( self::NAME );
        $free = null;

        $this->assertSame( 'done', DatabaseLock::hold( self::NAME, 1, function() use ( $lock, &$free ) {
            $free = $this->lockIsFree( $lock );

            return 'done';
        } ) );

        $this->assertFalse( $free, 'the lock was not held while the callback ran' );
        $this->assertTrue( $this->lockIsFree( $lock ), 'the lock was kept after the callback' );

        $this->closeOtherConnection();
    }

    /**
     * An exception in the callback releases the lock as well, and reaches the caller.
     */
    public function testTheLockIsReleasedWhenTheCallbackThrows(): void
    {
        try {
            DatabaseLock::hold( self::NAME, 1, fn() => throw new RuntimeException( 'failed' ) );
            $this->fail( 'the exception was swallowed' );
        } catch( RuntimeException $e ) {
            $this->assertSame( 'failed', $e->getMessage() );
        }

        $this->assertTrue( $this->lockIsFree( DatabaseLock::name( self::NAME ) ) );

        $this->closeOtherConnection();
    }

    /**
     * A lock another connection holds is waited for, for the time given, and then given up
     * with a LockTimeoutException - the callback never runs.
     */
    public function testALockHeldElsewhereTimesOut(): void
    {
        $lock = DatabaseLock::name( self::NAME );

        $this->assertSame( 1, (int)$this->otherConnection()->selectOne( 'SELECT GET_LOCK(?, 0) AS l', [ $lock ] )->l );

        $ran     = false;
        $started = microtime( true );

        try {
            DatabaseLock::hold( self::NAME, 1, function() use ( &$ran ) {
                $ran = true;
            } );

            $this->fail( 'the lock was taken although another connection held it' );
        } catch( DatabaseLockTimeout $e ) {
            $this->assertInstanceOf( LockTimeoutException::class, $e );
            $this->assertStringContainsString( self::NAME, $e->getMessage() );
        }

        $this->assertFalse( $ran );
        $this->assertGreaterThanOrEqual( 0.9, microtime( true ) - $started, 'the lock was not waited for' );

        $this->closeOtherConnection( $lock );
    }
}
