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

use Carbon\Carbon;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

use IXP\Models\Customer;

use IXP\Support\Provisioning\Presenters\MemberPresenter;

use Tests\TestCase;

/**
 * The member representation (MemberPresenter), as every member endpoint returns it.
 *
 * The field list is a contract with its callers: testTheFieldListIsTheContract pins it, so that a
 * field cannot appear or vanish without this test - and the documentation - being updated.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class MemberPresenterTest extends TestCase
{
    /**
     * Every field of the representation. The first block is the member's record, under the
     * names of its columns; the second is what IXP Manager keeps or computes about the member -
     * the flags of the scheduled jobs, is_current and has_left, who created and last changed it
     * and when it was created; the third is its tags, set with PATCH member/{cust}/tag.
     */
    private const array FIELDS = [
        'id', 'name', 'shortname', 'abbreviatedName', 'type', 'status', 'autsys', 'maxprefixes',
        'maxprefixesv6', 'peeringemail', 'peeringmacro', 'peeringmacrov6', 'peeringpolicy', 'irrdb',
        'datejoin', 'dateleave', 'reseller', 'isReseller', 'corpwww', 'nocphone', 'noc24hphone',
        'nocemail', 'nochours', 'nocwww', 'MD5Support', 'activepeeringmatrix', 'peeringdb_oauth',
        'updated_at',

        'in_manrs', 'in_peeringdb', 'is_current', 'has_left', 'creator', 'lastupdatedby', 'created_at',

        'tags',
    ];

    private function key(): static
    {
        return $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER );
    }

    private function create( string $shortname, array $overrides = [] ): TestResponse
    {
        return $this->key()->post( '/admin/api/v4/provisioning/member', array_merge( [
            'name'              => "Provisioning Presenter Test {$shortname}",
            'shortname'         => $shortname,
            'abbreviatedName'   => $shortname,
            'type'              => Customer::TYPE_FULL,
            'status'            => Customer::STATUS_NORMAL,
            'datejoin'          => '2026-01-01',
            'autsys'            => 65554,
            'peeringemail'      => 'peering@example.com',
            'nocemail'          => 'noc@example.com',
        ], $overrides ) )->assertStatus( 201 );
    }

    private function show( int $id ): TestResponse
    {
        return $this->key()->getJson( "/admin/api/v4/provisioning/member/{$id}" )->assertOk();
    }

    /**
     * Today as MySQL sees it - the clock SQL_CUST_CURRENT, and therefore is_current, uses.
     */
    private function today(): Carbon
    {
        return Carbon::parse( DB::selectOne( 'SELECT CURRENT_DATE() AS d' )->d );
    }

    public function testTheFieldListIsTheContract(): void
    {
        $member = $this->show( Customer::where( 'shortname', 'heanet' )->value( 'id' ) )->json( 'member' );

        $this->assertEqualsCanonicalizing( self::FIELDS, array_keys( $member ) );
    }

    /**
     * The response to POST member is the row as stored, not the model the insert returned,
     * which holds only what was sent - peeringdb_oauth, left to its database default of 1, would
     * come back as false.
     */
    public function testTheCreateResponseIsTheStoredMember(): void
    {
        $created = $this->create( 'provprescreate' )->json( 'member' );

        $this->assertTrue( $created[ 'peeringdb_oauth' ], 'the database default is 1' );
        $this->assertSame( $this->show( $created[ 'id' ] )->json( 'member' ), $created );
    }

    public function testTheAddedFields(): void
    {
        $id     = $this->create( 'provpresnew' )->json( 'member.id' );
        $member = $this->show( $id )->json( 'member' );

        $this->assertFalse( $member[ 'in_manrs' ] );
        $this->assertFalse( $member[ 'in_peeringdb' ] );

        // the API writes the key owner's id, like the web; the column is a string either way:
        $this->assertSame( (string)$this->getSuperUser()->id, $member[ 'creator' ] );
        $this->assertNull( $member[ 'lastupdatedby' ] );
        $this->assertNotNull( Carbon::parse( $member[ 'created_at' ] ) );
        $this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/', $member[ 'created_at' ] );

        DB::table( 'cust' )->where( 'id', $id )->update( [ 'in_manrs' => 1, 'in_peeringdb' => 1 ] );

        $this->key()->patchJson( "/admin/api/v4/provisioning/member/{$id}", [ 'maxprefixes' => 123 ] )->assertOk();

        $member = $this->show( $id )->json( 'member' );

        $this->assertTrue( $member[ 'in_manrs' ] );
        $this->assertTrue( $member[ 'in_peeringdb' ] );
        $this->assertSame( $this->getSuperUser()->id, $member[ 'lastupdatedby' ] );

        // a legacy row holds a username in creator:
        $this->assertSame( 'travis', $this->show( Customer::where( 'shortname', 'heanet' )->value( 'id' ) )->json( 'member.creator' ) );
    }

    /**
     * is_current is SQL_CUST_CURRENT, has_left is Customer::hasLeft() - and they disagree for a
     * leave date which is today or in the future.
     */
    public function testIsCurrentAndHasLeft(): void
    {
        $today = $this->today();

        $cases = [
            'provpresnone'   => [ [], true, false ],
            'provpresgone'   => [ [ 'dateleave' => $today->copy()->subDay()->format( 'Y-m-d' ) ], false, true ],
            'provprestoday'  => [ [ 'dateleave' => $today->format( 'Y-m-d' ) ], true, true ],
            'provpreslater'  => [ [ 'dateleave' => $today->copy()->addYear()->format( 'Y-m-d' ) ], true, true ],
            'provpresfuture' => [ [ 'datejoin' => $today->copy()->addDay()->format( 'Y-m-d' ) ], false, false ],
        ];

        foreach( $cases as $shortname => [ $overrides, $isCurrent, $hasLeft ] ) {
            $created = $this->create( $shortname, $overrides )->json( 'member' );

            $this->assertSame( $isCurrent, $created[ 'is_current' ], "{$shortname}: is_current" );
            $this->assertSame( $hasLeft, $created[ 'has_left' ], "{$shortname}: has_left" );

            $this->assertSame( $isCurrent, Customer::whereKey( $created[ 'id' ] )->current()->exists(),
                "{$shortname}: is_current must agree with Customer::current()" );
        }
    }

    /**
     * MySQL without strict mode - IXP Manager's setting - stores a date it cannot read as
     * 0000-00-00. That is no date, and is reported as null rather than as the -0001-11-30 Carbon
     * makes of it. IXP Manager counts such a leave date as set, and as passed.
     */
    public function testADateWhichIsNoCalendarDateIsNull(): void
    {
        $id = $this->create( 'provpreszero' )->json( 'member.id' );

        DB::table( 'cust' )->where( 'id', $id )->update( [ 'datejoin' => '0000-00-00', 'dateleave' => '0000-00-00' ] );

        $member = $this->show( $id )->json( 'member' );

        $this->assertNull( $member[ 'datejoin' ] );
        $this->assertNull( $member[ 'dateleave' ] );
        $this->assertTrue( $member[ 'has_left' ] );
        $this->assertFalse( $member[ 'is_current' ] );

        $this->assertSame( [ null, null ], array_values( array_intersect_key( $this->key()
            ->getJson( '/admin/api/v4/provisioning/member?shortname=provpreszero' )->assertOk()
            ->json( 'members.0' ), array_flip( [ 'datejoin', 'dateleave' ] ) ) ) );

        foreach( [ '0000-00-00', '0000-00-00 00:00:00', '2026-00-15', '2026-11-00', '0000-11-30', null, '' ] as $value ) {
            $this->assertNull( MemberPresenter::date( $value ), var_export( $value, true ) );
        }

        foreach( [ '2026-11-30', '2026-11-30 13:45:00', Carbon::parse( '2026-11-30 13:45:00' ) ] as $value ) {
            $this->assertSame( '2026-11-30', MemberPresenter::date( $value ) );
        }
    }

    /**
     * `tags` lists the member's tags as GET member/{cust}/tag does - ordered by id, internal ones
     * included and flagged - and is an empty list for a member without any.
     */
    public function testTheTags(): void
    {
        DB::table( 'cust_to_cust_tag' )->where( 'customer_id', 4 )->delete();
        DB::table( 'cust_to_cust_tag' )->insert( [ [ 'customer_tag_id' => 2, 'customer_id' => 4 ], [ 'customer_tag_id' => 1, 'customer_id' => 4 ] ] );

        $this->assertSame( [
            [ 'id' => 1, 'tag' => 'test-tag1', 'display_as' => 'Test Tag1', 'internal_only' => false ],
            [ 'id' => 2, 'tag' => 'test-tag2', 'display_as' => 'Test Tag2', 'internal_only' => true ],
        ], $this->show( 4 )->json( 'member.tags' ) );

        $this->assertSame( [], $this->show( Customer::where( 'shortname', 'heanet' )->value( 'id' ) )->json( 'member.tags' ) );
        $this->assertSame( [], $this->create( 'provprestags' )->json( 'member.tags' ) );
    }

    public function testInternalColumnsAreNotExposed(): void
    {
        $member = $this->show( Customer::where( 'shortname', 'heanet' )->value( 'id' ) )->json( 'member' );

        foreach( [ 'company_registered_detail_id', 'company_billing_details_id', 'nocfax', MemberPresenter::IS_CURRENT_ATTRIBUTE ] as $column ) {
            $this->assertArrayNotHasKey( $column, $member );
        }
    }
}

