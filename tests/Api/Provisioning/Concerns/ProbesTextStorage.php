<?php

declare(strict_types=1);

namespace Tests\Api\Provisioning\Concerns;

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

use LogicException;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

use IXP\Support\Provisioning\{
    ColumnCharsets,
    UnsupportedCharacters
};

/**
 * What the database does with text a column may not be able to store - for tests which hold
 * on MySQL 8 (the CI) and MariaDB (a developer's machine) alike.
 *
 * The two differ, and so do their schemas: MySQL reads the v5 schema's `utf8` as utf8mb3,
 * MariaDB with an empty `old_mode` as utf8mb4; latin1 is latin1 on both. probeText() asks the
 * database rather than guessing, and convertColumns() gives a column the character set a test
 * needs.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning\Concerns
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
trait ProbesTextStorage
{
    /**
     * The column stored the text as it was written.
     */
    protected const string STORED = 'stored';

    /**
     * The column stored something else - MariaDB outside strict mode, with `?` for what it
     * cannot store.
     */
    protected const string REPLACED = 'replaced';

    /**
     * The database refused the statement - MySQL 8, error 3988.
     */
    protected const string REFUSED = 'refused';

    /**
     * What the database does with a text written to a column of a row: it is written in a
     * savepoint, read back and rolled back.
     *
     * A refusal must be one UnsupportedCharacters recognises.
     *
     * @param  string  $table
     * @param  string  $column
     * @param  int     $id      the row's `id`
     * @param  string  $text
     *
     * @return string  STORED, REPLACED or REFUSED
     */
    protected function probeText( string $table, string $column, int $id, string $text ): string
    {
        $outcome = null;

        try {
            DB::transaction( function() use ( $table, $column, $id, $text, &$outcome ) {
                DB::table( $table )->where( 'id', $id )->update( [ $column => $text ] );

                $outcome = DB::table( $table )->where( 'id', $id )->value( $column ) === $text ? self::STORED : self::REPLACED;

                throw new LogicException( 'rolls the probe back' );
            } );
        } catch( QueryException $e ) {
            $this->assertTrue( UnsupportedCharacters::matches( $e ), "{$table}.{$column}: refused otherwise - " . $e->getMessage() );

            return self::REFUSED;
        } catch( LogicException ) {
        }

        $this->assertNotNull( $outcome, "{$table}.{$column}: row {$id} exists" );

        return (string)$outcome;
    }

    /**
     * Give columns another character set, with the collation `<charset>_unicode_ci`, for the
     * rest of the test; they get their own back afterwards.
     *
     * ALTER TABLE commits the transaction RefreshDatabase runs the test in, so this has to come
     * first in a test, before it writes anything: what it wrote before would be committed. A new
     * transaction is begun right after, which RefreshDatabase then rolls back as usual. The
     * columns must have no default; their type, nullability and collation are restored.
     *
     * @param  string             $table
     * @param  array<int,string>  $columns
     * @param  string             $charset  `utf8mb3` or `utf8mb4`
     *
     * @return void
     */
    protected function convertColumns( string $table, array $columns, string $charset ): void
    {
        $original = DB::table( 'information_schema.COLUMNS' )
            ->selectRaw( 'COLUMN_NAME AS name, COLUMN_TYPE AS type, IS_NULLABLE AS nullable, COLUMN_DEFAULT AS dflt, '
                . 'CHARACTER_SET_NAME AS charset, COLLATION_NAME AS collation' )
            ->whereRaw( 'TABLE_SCHEMA = DATABASE()' )
            ->where( 'TABLE_NAME', $table )
            ->whereIn( 'COLUMN_NAME', $columns )
            ->get();

        $this->assertCount( count( $columns ), $original, "{$table}: the columns exist" );

        foreach( $original as $column ) {
            $this->assertTrue( $column->dflt === null || strtoupper( (string)$column->dflt ) === 'NULL', "{$table}.{$column->name} has no default" );
        }

        $alter = function( callable $charsetOf ) use ( $table, $original ): void {
            DB::statement( "ALTER TABLE `{$table}` " . implode( ', ', array_map( function( object $column ) use ( $charsetOf ): string {
                [ $charset, $collation ] = $charsetOf( $column );

                return "MODIFY `{$column->name}` {$column->type} CHARACTER SET {$charset} COLLATE {$collation} "
                    . ( $column->nullable === 'YES' ? 'NULL' : 'NOT NULL' );
            }, $original->all() ) ) );
        };

        $alter( fn(): array => [ $charset, "{$charset}_unicode_ci" ] );

        // the ALTER committed the test's transaction: begin the one RefreshDatabase rolls back
        DB::getPdo()->beginTransaction();

        app( ColumnCharsets::class )->forget();

        // after RefreshDatabase's rollback, which was registered first
        $this->beforeApplicationDestroyed( fn() => $alter( fn( object $column ): array => [ $column->charset, $column->collation ] ) );
    }
}
