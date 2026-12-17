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

namespace Tests\Api\Provisioning\Concerns;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * A second database connection, as another process has one - for named locks, which belong to
 * a connection.
 *
 * RefreshDatabase does not wrap it in a transaction: what it writes is committed, and has to be
 * removed again by the test.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning\Concerns
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
trait UsesSecondConnection
{
    /**
     * @return Connection
     */
    protected function otherConnection(): Connection
    {
        config()->set( 'database.connections.provisioning_other', config( 'database.connections.' . config( 'database.default' ) ) );

        return DB::connection( 'provisioning_other' );
    }

    /**
     * Close the second connection, as a process ending would, and wait until the server has let
     * go of the named locks it held.
     *
     * @param  string  ...$locks  the names of the locks on the server
     *
     * @return void
     */
    protected function closeOtherConnection( string ...$locks ): void
    {
        DB::purge( 'provisioning_other' );

        foreach( $locks as $lock ) {
            for( $i = 0; $i < 40 && DB::selectOne( 'SELECT IS_USED_LOCK(?) AS l', [ $lock ] )->l !== null; $i++ ) {
                usleep( 25000 );
            }

            $this->assertNull( DB::selectOne( 'SELECT IS_USED_LOCK(?) AS l', [ $lock ] )->l, "{$lock} is still held" );
        }
    }

    /**
     * Whether no connection holds a named lock, asked from the second connection.
     *
     * @param  string  $lock  the name of the lock on the server
     *
     * @return bool
     */
    protected function lockIsFree( string $lock ): bool
    {
        return (int)$this->otherConnection()->selectOne( 'SELECT IS_FREE_LOCK(?) AS f', [ $lock ] )->f === 1;
    }
}
