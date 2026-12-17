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

use PDOException;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

use IXP\Support\Provisioning\UniqueIndex;

use Tests\TestCase;

/**
 * Test telling unique index violations apart by the index they hit.
 *
 * The local database produces one form of the message; the other forms are constructed, with the
 * index names the schema actually has.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class UniqueIndexTest extends TestCase
{
    /**
     * The name the schema gives the unique index over these columns.
     *
     * @param  string             $table
     * @param  array<int,string>  $columns
     *
     * @return string
     */
    private function indexName( string $table, array $columns ): string
    {
        foreach( Schema::getIndexes( $table ) as $index ) {
            if( $index[ 'unique' ] && $index[ 'columns' ] === $columns ) {
                return $index[ 'name' ];
            }
        }

        $this->fail( "no unique index over {$table}(" . implode( ',', $columns ) . ')' );
    }

    /**
     * A violation as the driver reports it, with the driver's own message.
     *
     * @param  string  $driverMessage
     *
     * @return UniqueConstraintViolationException
     */
    private function violation( string $driverMessage ): UniqueConstraintViolationException
    {
        $pdo = new PDOException( "SQLSTATE[23000]: Integrity constraint violation: 1062 {$driverMessage}" );
        $pdo->errorInfo = [ '23000', 1062, $driverMessage ];

        return new UniqueConstraintViolationException( 'mysql', 'insert into `cust` (`shortname`) values (?)', [ 'x' ], $pdo );
    }

    /**
     * A violation raised by the database in use, whichever form its message takes.
     */
    public function testAViolationOfTheDatabaseInUseIsRecognised(): void
    {
        $shortname = DB::table( 'cust' )->value( 'shortname' );

        try {
            DB::table( 'cust' )->insert( [ 'shortname' => $shortname, 'name' => 'Duplicate', 'created_at' => now() ] );
            $this->fail( 'the duplicate shortname was accepted' );
        } catch( UniqueConstraintViolationException $e ) {
            $this->assertTrue( UniqueIndex::violated( $e, 'cust', [ 'shortname' ] ) );
            $this->assertFalse( UniqueIndex::violated( $e, 'user', [ 'username' ] ) );
            $this->assertFalse( UniqueIndex::violated( $e, 'cust', [ 'company_billing_details_id' ] ) );
        }
    }

    /**
     * MariaDB names the index alone, MySQL 8 qualifies it with the table.
     */
    public function testTheIndexIsRecognisedWithAndWithoutTheTable(): void
    {
        $name = $this->indexName( 'physicalinterface', [ 'switchportid' ] );

        foreach( [ $name, "physicalinterface.{$name}" ] as $key ) {
            $e = $this->violation( "Duplicate entry '17' for key '{$key}'" );

            $this->assertTrue( UniqueIndex::violated( $e, 'physicalinterface', [ 'switchportid' ] ), $key );
            $this->assertFalse( UniqueIndex::violated( $e, 'vlaninterface', [ 'ipv4addressid' ] ), $key );
        }

        // an index of that name on another table is not this one:
        $this->assertFalse( UniqueIndex::violated(
            $this->violation( "Duplicate entry '17' for key 'vlaninterface.{$name}'" ), 'physicalinterface', [ 'switchportid' ]
        ) );
    }

    /**
     * The two address indexes of a VLAN interface are told apart.
     */
    public function testTheAddressFamiliesAreToldApart(): void
    {
        $v6 = $this->violation( "Duplicate entry '4' for key 'vlaninterface." . $this->indexName( 'vlaninterface', [ 'ipv6addressid' ] ) . "'" );

        $this->assertTrue( UniqueIndex::violated( $v6, 'vlaninterface', [ 'ipv6addressid' ] ) );
        $this->assertFalse( UniqueIndex::violated( $v6, 'vlaninterface', [ 'ipv4addressid' ] ) );
    }

    /**
     * The duplicate value comes first and can be any text a caller sent - the index is the one
     * named last.
     */
    public function testTheDuplicateValueCannotNameAnotherIndex(): void
    {
        $shortname = $this->indexName( 'cust', [ 'shortname' ] );
        $reference = $this->indexName( 'provisioning_references', [ 'reference', 'model_type' ] );

        $e = $this->violation( "Duplicate entry 'x' for key 'cust.{$shortname}-IXP\\Models\\Customer' for key '{$reference}'" );

        $this->assertTrue( UniqueIndex::violated( $e, 'provisioning_references', [ 'reference', 'model_type' ] ) );
        $this->assertFalse( UniqueIndex::violated( $e, 'cust', [ 'shortname' ] ) );
    }

    /**
     * An index which is not in the schema, or a message without one, is no match.
     */
    public function testAnUnknownIndexIsNoMatch(): void
    {
        $this->assertFalse( UniqueIndex::violated( $this->violation( "Duplicate entry 'x' for key 'no_such_index'" ), 'cust', [ 'shortname' ] ) );
        $this->assertFalse( UniqueIndex::violated( $this->violation( 'Something else entirely' ), 'cust', [ 'shortname' ] ) );
    }
}
