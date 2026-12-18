<?php

declare(strict_types=1);

namespace IXP\Support\Provisioning;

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

use Throwable;

use Illuminate\Support\Facades\{
    Cache,
    DB,
    Log
};

/**
 * The character set of every text column of the database, as the database reports it.
 *
 * Read from information_schema.COLUMNS rather than assumed: which tables are utf8mb3, utf8mb4
 * or latin1 depends on the server (`utf8` is utf8mb4 to a MariaDB with an empty `old_mode`),
 * on the schema the installation started from and on what its operators converted since. Read
 * this way, a table converted to utf8mb4 takes emoji without a change of code.
 *
 * One query for the whole schema - a few hundred rows - kept in the cache for TTL seconds and
 * in this object, which the container holds for the request: a request with text to check
 * reads the cache once, and the database only when the cache has nothing. The cache is
 * cleared after `php artisan migrate`; after converting a table by hand, clear it with
 * `php artisan cache:clear`, or the check goes by the old character set until TTL is over.
 *
 * Should the query fail, no column has a known character set and nothing is checked; the
 * database refuses, or replaces, what it cannot store, as it does without the check - see
 * UnsupportedCharacters for what a refusal is answered with then.
 *
 * @see StorableText           which characters a character set holds
 * @see UnsupportedCharacters  the refusal of text a column cannot store
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class ColumnCharsets
{
    /**
     * How long the cache holds the character sets, in seconds.
     */
    public const int TTL = 600;

    /**
     * `table.column` in lower case => the column's character set, once read.
     *
     * @var array<string,string>|null
     */
    private ?array $charsets;

    /**
     * Whether the character sets were given rather than read.
     *
     * @var bool
     */
    private bool $given;

    /**
     * @param  array<string,string>|null  $charsets  `table.column` => character set, to use
     *                                               instead of the database's - for tests
     */
    public function __construct( ?array $charsets = null )
    {
        $this->given    = $charsets !== null;
        $this->charsets = $charsets === null ? null : array_change_key_case( $charsets, CASE_LOWER );
    }

    /**
     * The character set of a column, or null for a column without one - a number, a date, a
     * binary string - or which the database does not report.
     *
     * @param  string  $column  `table.column`
     *
     * @return string|null
     */
    public function of( string $column ): ?string
    {
        return $this->all()[ strtolower( $column ) ] ?? null;
    }

    /**
     * Every column with a character set: `table.column` in lower case => character set.
     *
     * @return array<string,string>
     */
    public function all(): array
    {
        return $this->charsets ??= $this->read();
    }

    /**
     * Forget what was read, here and in the cache - after a migration, or a test which
     * converted a table.
     *
     * @return void
     */
    public function forget(): void
    {
        if( !$this->given ) {
            $this->charsets = null;
        }

        try {
            Cache::forget( self::cacheKey() );
        } catch( Throwable $e ) {
            // after `php artisan migrate`, say: the migration is not to fail for the cache
            Log::warning( 'Provisioning API: the cached character sets of the database columns could not be forgotten ('
                . get_class( $e ) . '). They are read again within ' . self::TTL . ' seconds.' );
        }
    }

    /**
     * The character sets from the cache, or from the database.
     *
     * A failure is not cached, so that the next request tries again.
     *
     * @return array<string,string>
     */
    private function read(): array
    {
        try {
            /** @var array<string,string> */
            return Cache::remember( self::cacheKey(), self::TTL, fn(): array => self::query() );
        } catch( Throwable $e ) {
            Log::warning( 'Provisioning API: the character sets of the database columns could not be read ('
                . get_class( $e ) . '). Text is written without checking that its columns can store it.' );

            return [];
        }
    }

    /**
     * The character sets of the columns of the connection's database.
     *
     * @return array<string,string>
     */
    private static function query(): array
    {
        $charsets = [];

        $rows = DB::table( 'information_schema.COLUMNS' )
            ->selectRaw( 'TABLE_NAME AS t, COLUMN_NAME AS c, CHARACTER_SET_NAME AS s' )
            ->whereRaw( 'TABLE_SCHEMA = DATABASE()' )
            ->whereNotNull( 'CHARACTER_SET_NAME' )
            ->get();

        foreach( $rows as $row ) {
            $charsets[ strtolower( $row->t . '.' . $row->c ) ] = strtolower( (string)$row->s );
        }

        return $charsets;
    }

    /**
     * The cache key, by connection and database - an installation's test database must not
     * be read for its live one.
     *
     * @return string
     */
    private static function cacheKey(): string
    {
        $connection = DB::connection();

        return 'ixp:provisioning:column-charsets:' . $connection->getName() . ':' . $connection->getDatabaseName();
    }
}
