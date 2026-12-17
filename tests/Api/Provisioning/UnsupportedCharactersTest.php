<?php

declare(strict_types=1);

namespace Tests\Api\Provisioning;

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

use Exception, PDOException, ReflectionProperty, RuntimeException;

use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Log;

use PHPUnit\Framework\Attributes\DataProvider;

use IXP\Support\Provisioning\{
    ColumnCharsets,
    UnsupportedCharacters
};

use Tests\TestCase;

/**
 * UnsupportedCharacters without a request through the API: which database errors it takes for
 * text a column cannot store, the messages of the check before validation, and the safety net's
 * answer and log line for a refusal the check let through.
 *
 * The errors are built as PDO reports them: MySQL 8 refuses a parameter with 3988 and SQLSTATE
 * HY000, whatever the sql_mode; 1366 comes from a value converted when it is stored, in strict
 * mode - SQLSTATE HY000 on MySQL, 22007 on MariaDB.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class UnsupportedCharactersTest extends TestCase
{
    /**
     * A QueryException as Laravel raises it for a statement the driver refused.
     *
     * @param  string  $sqlState
     * @param  int     $code
     * @param  string  $message
     *
     * @return QueryException
     */
    public static function refusal( string $sqlState = 'HY000', int $code = 3988,
        string $message = 'Conversion from collation utf8mb4_unicode_ci into utf8mb3_unicode_ci impossible for parameter' ): QueryException
    {
        $pdo = new PDOException( "SQLSTATE[{$sqlState}]: General error: {$code} {$message}" );
        $pdo->errorInfo = [ $sqlState, $code, $message ];

        ( new ReflectionProperty( Exception::class, 'code' ) )->setValue( $pdo, $sqlState );

        return new QueryException( 'mysql', 'insert into `vlaninterface` (`ipv4hostname`, `ipv4bgpmd5secret`) values (?, ?)',
            [ "🚀.example.net", 'md5-secret-of-the-session' ], $pdo );
    }

    /**
     * A request to a route of the given name.
     *
     * @param  string                $name
     * @param  array<string,mixed>   $input
     *
     * @return Request
     */
    private static function request( string $name, array $input ): Request
    {
        $r     = Request::create( '/admin/api/v4/provisioning/connection/1/vlan-interface', 'POST', $input );
        $route = ( new Route( [ 'POST' ], 'admin/api/v4/provisioning/connection/{vi}/vlan-interface', [] ) )->name( $name );

        $route->bind( $r );
        $r->setRouteResolver( fn() => $route );

        return $r;
    }

    // ---------------------------------------------------------------------- which errors

    /**
     * @return array<string,array{0: \Throwable, 1: bool}>
     */
    public static function errors(): array
    {
        return [
            '3988 of MySQL 8'                       => [ self::refusal(), true ],
            '3988 into latin1'                      => [ self::refusal( 'HY000', 3988, 'Conversion from collation utf8mb4_unicode_ci into latin1_swedish_ci impossible for parameter' ), true ],
            '1366 of MySQL in strict mode'          => [ self::refusal( 'HY000', 1366, "Incorrect string value: '\\xF0\\x9F\\x9A\\x80' for column 'title' at row 1" ), true ],
            '1366 of MariaDB in strict mode'        => [ self::refusal( '22007', 1366, "Incorrect string value: '\\xF0\\x9F\\x9A\\x80' for column `ixp`.`cust_notes`.`title` at row 1" ), true ],
            '1300, bytes which are not UTF-8'       => [ self::refusal( 'HY000', 1300, "Invalid utf8mb4 character string: 'FC6C6C'" ), true ],
            '3854, a conversion in an expression'   => [ self::refusal( 'HY000', 3854, "Cannot convert string '\\xF0\\x9F...' from utf8mb4 to utf8mb3" ), true ],
            '1366 for a number is not one'          => [ self::refusal( 'HY000', 1366, "Incorrect integer value: 'x' for column 'autsys' at row 1" ), false ],
            'a duplicate key is not one'            => [ self::refusal( '23000', 1062, "Duplicate entry 'x' for key 'shortname'" ), false ],
            'a foreign key is not one'              => [ self::refusal( '23000', 1452, 'Cannot add or update a child row' ), false ],
            'a QueryException without errorInfo'    => [ new QueryException( 'mysql', 'select 1', [], new RuntimeException( 'gone' ) ), false ],
            'another exception'                     => [ new RuntimeException( 'Conversion from collation impossible', 3988 ), false ],
        ];
    }

    #[DataProvider( 'errors' )]
    public function testWhichErrorsAreTextTheColumnCannotStore( \Throwable $e, bool $matches ): void
    {
        $this->assertSame( $matches, UnsupportedCharacters::matches( $e ) );
    }

    // --------------------------------------------------------- the check before validation

    public function testTheMessagesNameTheColumnsAndTheCharacters(): void
    {
        $charsets = new ColumnCharsets( [
            'cust.name'                                     => 'utf8mb3',
            'company_registration_detail.registeredName'    => 'latin1',
            'cust_notes.note'                               => 'utf8mb3',
            'cust_notes.title'                              => 'utf8mb4',
        ] );

        $stored = [
            'member.name'   => [ 'cust.name', 'company_registration_detail.registeredName' ],
            'note'          => [ 'cust_notes.note' ],
            'title'         => [ 'cust_notes.title' ],
            'other'         => [ 'not_a_table.column' ],
            'number'        => [ 'cust.name' ],
            'list'          => [ 'cust.name' ],
        ];

        $many = implode( '', array_map( fn( int $cp ): string => mb_chr( $cp, 'UTF-8' ), range( 0x1F600, 0x1F60B ) ) );

        $errors = UnsupportedCharacters::inErrors( [
            'member'    => [ 'name' => "Łódź IX 🚀" ],
            'note'      => "Smiles {$many}",
            'title'     => "utf8mb4 stores 🚀",
            'other'     => "🚀 to a column the database does not report",
            'number'    => 65500,
            'list'      => [ "🚀" ],
        ], $stored, $charsets );

        $this->assertSame( [
            'member.name' => 'The member.name contains characters the database cannot store in cust.name (utf8mb3): U+1F680; '
                . 'in company_registration_detail.registeredName (latin1): U+0141, U+017A, U+1F680. Characters outside the Basic '
                . 'Multilingual Plane, such as emoji, are not supported by this installation. A latin1 column holds the '
                . 'characters of Windows-1252 only.',
            'note'        => 'The note contains characters the database cannot store in cust_notes.note (utf8mb3): U+1F600, '
                . 'U+1F601, U+1F602, U+1F603, U+1F604, U+1F605, U+1F606, U+1F607, U+1F608, U+1F609 and 2 more. Characters '
                . 'outside the Basic Multilingual Plane, such as emoji, are not supported by this installation.',
        ], $errors );

        $this->assertSame( [ 'note' => 'The note is not valid UTF-8.' ],
            UnsupportedCharacters::inErrors( [ 'note' => "M\xFCller" ], $stored, $charsets ) );

        $this->assertSame( [], UnsupportedCharacters::inErrors( [ 'note' => 'Łódź Москва 東京' ], $stored, $charsets ) );
    }

    public function testTheRefusal(): void
    {
        $response = UnsupportedCharacters::response( [ 'title' => 'The title ...', 'note' => 'The note ...' ], 'Nothing was created.' );

        $this->assertSame( 422, $response->getStatusCode() );
        $this->assertSame( [
            'message' => 'The database of this installation cannot store characters sent in title, note. Nothing was created.',
            'reason'  => 'unsupported_characters',
            'errors'  => [ 'title' => [ 'The title ...' ], 'note' => [ 'The note ...' ] ],
        ], $response->getData( true ) );
    }

    // ------------------------------------------------------------------- the safety net

    /**
     * The safety net names the fields with characters outside the Basic Multilingual Plane -
     * the database does not say which column refused.
     */
    public function testTheSafetyNetNamesTheFieldsWithCharactersOutsideTheBmp(): void
    {
        $r = self::request( 'api-v4-provisioning@vlan-interface-store', [
            'ipv4hostname' => "🚀.example.net", 'ipv4bgpmd5secret' => 'secret', 'description' => 'Łódź',
            'nested' => [ 'name' => "𠮷野家" ], "bad\nkey" => "🚀",
        ] );

        $response = UnsupportedCharacters::render( self::refusal(), $r );

        $this->assertNotNull( $response );
        $this->assertSame( 422, $response->getStatusCode() );
        $this->assertSame( [
            'message' => 'The database of this installation cannot store characters sent in ipv4hostname, nested.name. Nothing was changed.',
            'reason'  => 'unsupported_characters',
            'errors'  => [
                'ipv4hostname' => [ 'The ipv4hostname contains characters the database could not store.' ],
                'nested.name'  => [ 'The nested.name contains characters the database could not store.' ],
            ],
        ], $response->getData( true ) );
    }

    /**
     * Without such characters, it names those outside latin1: a latin1 column refuses "Ł".
     */
    public function testTheSafetyNetFallsBackToLatin1(): void
    {
        $response = UnsupportedCharacters::render( self::refusal(), self::request( 'api-v4-provisioning@member-store',
            [ 'name' => 'Łódź IX', 'shortname' => 'lodz', 'nocphone' => '+48 42 123' ] ) );

        $this->assertNotNull( $response );
        $this->assertSame( [ 'name' ], array_keys( $response->getData( true )[ 'errors' ] ) );
    }

    /**
     * Not on another route, not for another error, and not where no field explains it.
     */
    public function testTheSafetyNetLeavesAnythingElseAlone(): void
    {
        $emoji = [ 'description' => "🚀" ];

        $this->assertNull( UnsupportedCharacters::render( self::refusal(), self::request( 'customer@store', $emoji ) ) );
        $this->assertNull( UnsupportedCharacters::render( self::refusal( '23000', 1062, 'Duplicate entry' ),
            self::request( 'api-v4-provisioning@vlan-interface-store', $emoji ) ) );
        $this->assertNull( UnsupportedCharacters::render( self::refusal(),
            self::request( 'api-v4-provisioning@vlan-interface-store', [ 'description' => 'plain', 'mtu' => 1500 ] ) ) );
    }

    /**
     * The report is a line without the statement and its values - a BGP MD5 secret here - and
     * stops the handler's own report, which would log them all.
     */
    public function testTheSafetyNetLogsNeitherTheStatementNorItsValues(): void
    {
        Log::spy();

        $this->app->instance( 'request', self::request( 'api-v4-provisioning@vlan-interface-store',
            [ 'ipv4hostname' => "🚀.example.net", 'ipv4bgpmd5secret' => 'md5-secret-of-the-session' ] ) );

        $this->assertFalse( UnsupportedCharacters::report( self::refusal() ) );

        Log::shouldHaveReceived( 'error' )->once()->withArgs( fn( string $message ): bool =>
            $message === 'Provisioning API: api-v4-provisioning@vlan-interface-store - the database refused characters it '
                . 'cannot store, which the check before validation let through (Illuminate\Database\QueryException, SQLSTATE '
                . 'HY000, error 3988). Fields with such characters: ipv4hostname. The statement and its values are not logged.' );

        $this->app->instance( 'request', self::request( 'customer@store', [] ) );
        $this->assertNull( UnsupportedCharacters::report( self::refusal() ), 'another route is left to the handler' );

        $this->app->instance( 'request', self::request( 'api-v4-provisioning@vlan-interface-store', [] ) );
        $this->assertNull( UnsupportedCharacters::report( self::refusal( '23000', 1062, 'Duplicate entry' ) ), 'another error as well' );
    }
}
