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

namespace IXP\Support;

use Closure;

use Illuminate\Support\Facades\DB;

/**
 * A named lock of the database server, held while a callback runs.
 *
 * For serialising work which no row lock covers: a check across rows without an index to lock,
 * or for a row which does not exist yet. It is MySQL's and MariaDB's GET_LOCK(), held by the
 * connection - the writing one, never a read replica - and released by RELEASE_LOCK() or when
 * the connection ends, so a process which dies cannot leave it behind.
 *
 * A named lock is not transactional. To serialise a check and the write it allows, hold it
 * around the transaction, never inside it: taken before the transaction begins and released
 * after the commit - and after a rollback or an exception just the same - so that the next
 * holder's check sees what the write committed.
 *
 * Callers name their locks `ixpm_<feature>_<key>`. Lock names are server-wide, so the name is
 * suffixed with a hash of the database name: installations sharing a database server do not
 * wait for each other. MySQL refuses a name of more than 64 characters; a longer one keeps its
 * beginning and ends in a hash of the whole name instead.
 *
 * With any other database driver there is nothing to lock, and the callback simply runs. On a
 * cluster with several writing nodes (Galera, group replication) the lock holds on one node.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class DatabaseLock
{
    /**
     * The longest lock name MySQL accepts.
     */
    public const int MAX_LENGTH = 64;

    /**
     * Run a callback holding the named lock, waiting for it for at most the given time.
     *
     * @param  string   $name     `ixpm_<feature>_<key>`; the database hash is added here
     * @param  int      $seconds  how long to wait for another holder
     * @param  Closure  $callback
     *
     * @return mixed  what the callback returns
     *
     * @throws DatabaseLockTimeout  when another connection holds the lock for longer; the callback has not run
     */
    public static function hold( string $name, int $seconds, Closure $callback ): mixed
    {
        if( !self::available() ) {
            return $callback();
        }

        $db   = DB::connection();
        $lock = self::name( $name );

        // NULL - an error, such as the waiting thread being killed - is no lock either
        if( (int)( $db->selectOne( 'SELECT GET_LOCK(?, ?) AS l', [ $lock, $seconds ], false )->l ?? 0 ) !== 1 ) {
            throw new DatabaseLockTimeout( "the lock {$name} could not be acquired within {$seconds} seconds" );
        }

        try {
            return $callback();
        } finally {
            $db->selectOne( 'SELECT RELEASE_LOCK(?) AS l', [ $lock ], false );
        }
    }

    /**
     * The name of the lock on the database server: the given name and a hash of the database's.
     *
     * @param  string  $name
     *
     * @return string  at most MAX_LENGTH characters
     */
    public static function name( string $name ): string
    {
        $full = $name . '_' . substr( sha1( (string)DB::connection()->getDatabaseName() ), 0, 16 );

        if( strlen( $full ) <= self::MAX_LENGTH ) {
            return $full;
        }

        return mb_strcut( $full, 0, self::MAX_LENGTH - 17, 'UTF-8' ) . '_' . substr( sha1( $full ), 0, 16 );
    }

    /**
     * Whether the database has named locks (MySQL and MariaDB).
     *
     * @return bool
     */
    public static function available(): bool
    {
        return in_array( DB::connection()->getDriverName(), [ 'mysql', 'mariadb' ], true );
    }
}
