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

use Illuminate\Database\Events\{
    QueryExecuted,
    TransactionBeginning,
    TransactionCommitted,
    TransactionRolledBack
};

use Illuminate\Support\Facades\{
    DB,
    Event
};

/**
 * The statements a request runs inside its transactions, for tests of lock order.
 *
 * Under REPEATABLE READ a transaction's plain reads see a snapshot taken at the first of them,
 * so a lock taken after a plain read protects nothing that read saw. Two requests cannot race
 * in one PHP process, but the order of the statements can be checked: the locks come before
 * the first plain read.
 *
 * RefreshDatabase wraps every test in a transaction, so the request's transaction is a savepoint
 * here. Laravel announces it with TransactionBeginning all the same, which is what marks where it
 * starts. Transactions opened inside it are counted, not reported separately.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning\Concerns
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
trait RecordsTransactionQueries
{
    /**
     * Run the callback and return the statements of each transaction it opened.
     *
     * @param  callable  $callback
     *
     * @return array<int,array<int,string>>  per transaction, in the order they began: the SQL, lower case, with placeholders
     */
    protected function transactionQueries( callable $callback ): array
    {
        $transactions = [];
        $depth        = 0;

        Event::listen( TransactionBeginning::class, function() use ( &$transactions, &$depth ) {
            if( $depth++ === 0 ) {
                $transactions[] = [];
            }
        } );

        foreach( [ TransactionCommitted::class, TransactionRolledBack::class ] as $end ) {
            Event::listen( $end, function() use ( &$depth ) {
                $depth = max( 0, $depth - 1 );
            } );
        }

        DB::listen( function( QueryExecuted $q ) use ( &$transactions, &$depth ) {
            if( $depth > 0 ) {
                $transactions[ count( $transactions ) - 1 ][] = strtolower( $q->sql );
            }
        } );

        $callback();

        return $transactions;
    }

    /**
     * Run a callback once, right after the nth statement matching the pattern which runs before
     * any transaction - standing in for a concurrent request which commits between the checks a
     * request makes and the locks it then takes.
     *
     * @param  string    $pattern  a regular expression, matched against the SQL in lower case
     * @param  int       $nth
     * @param  callable  $then
     * @param  bool      $ran      set once the callback has run
     *
     * @return void
     */
    protected function interveneBeforeTransaction( string $pattern, int $nth, callable $then, ?bool &$ran ): void
    {
        $ran  = false;
        $base = DB::transactionLevel();
        $seen = 0;

        DB::listen( function( QueryExecuted $q ) use ( $pattern, $nth, $then, &$ran, $base, &$seen ) {
            if( $ran || $q->connection->transactionLevel() !== $base || !preg_match( $pattern, strtolower( $q->sql ) ) ) {
                return;
            }

            if( ++$seen === $nth ) {
                $ran = true;
                $then();
            }
        } );
    }

    /**
     * The statements of the first transaction which ran a statement matching the pattern.
     *
     * @param  array<int,array<int,string>>  $transactions
     * @param  string                        $pattern  a regular expression
     *
     * @return array<int,string>
     */
    protected function transactionWith( array $transactions, string $pattern ): array
    {
        foreach( $transactions as $statements ) {
            if( preg_grep( $pattern, $statements ) ) {
                return $statements;
            }
        }

        $this->fail( "no transaction ran a statement matching {$pattern}" );
    }

    /**
     * Whether a statement is a plain read: a select without a locking clause.
     *
     * @param  string  $sql
     *
     * @return bool
     */
    protected static function isPlainRead( string $sql ): bool
    {
        return str_starts_with( ltrim( $sql ), 'select' )
            && !str_contains( $sql, ' for update' )
            && !str_contains( $sql, ' lock in share mode' );
    }

    /**
     * Assert that every statement matching one of the patterns runs before the first plain read
     * of the transaction - and that each of them runs at all.
     *
     * @param  array<int,string>  $statements
     * @param  array<int,string>  $locks  regular expressions, one per lock expected
     *
     * @return void
     */
    protected function assertLockedBeforeFirstPlainRead( array $statements, array $locks ): void
    {
        $firstRead = null;

        foreach( $statements as $i => $sql ) {
            if( self::isPlainRead( $sql ) ) {
                $firstRead = $i;
                break;
            }
        }

        foreach( $locks as $pattern ) {
            $at = array_key_first( preg_grep( $pattern, $statements ) );

            $this->assertNotNull( $at, "the transaction never ran {$pattern}:\n" . implode( "\n", $statements ) );

            $this->assertTrue( $firstRead === null || $at < $firstRead,
                "{$pattern} ran after the first plain read of the transaction:\n" . implode( "\n", $statements ) );
        }
    }
}
