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

use Illuminate\Support\Facades\{
    DB,
    Log
};

use Illuminate\Testing\TestResponse;

use IXP\Models\{
    Customer,
    CustomerToCustomerTag
};

use Tests\Api\Provisioning\Concerns\RecordsTransactionQueries;
use Tests\TestCase;

/**
 * Member tags: the tag list, and reading and setting the tags of a member.
 *
 * The CI data has two tags - 1 `test-tag1`, 2 `test-tag2`, which is internal only - on
 * members 4 (both), 5 (tag 1) and 1 (tag 2). Members 2 and 3 have none.
 *
 * Not tested here: the entry an added tag writes into the `log` table, because the Observable
 * trait does nothing while the application runs in the console - as it does under PHPUnit.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class MemberTagTest extends TestCase
{
    use RecordsTransactionQueries;

    private const string BASE = '/admin/api/v4/provisioning';

    private function api( string $key = self::API_KEY_SUPERUSER ): static
    {
        return $this->withHeader( 'X-IXP-Manager-API-Key', $key );
    }

    private function patchTags( int $custid, array $data ): TestResponse
    {
        return $this->api()->patchJson( self::BASE . "/member/{$custid}/tag", $data );
    }

    /**
     * The tag ids of a member, as stored.
     */
    private function tagsOf( int $custid ): array
    {
        return DB::table( 'cust_to_cust_tag' )->where( 'customer_id', $custid )
            ->orderBy( 'customer_tag_id' )->pluck( 'customer_tag_id' )->map( fn( $id ) => (int)$id )->all();
    }

    /**
     * Every row of cust_to_cust_tag, for asserting that a refused request wrote nothing.
     */
    private function allLinks(): array
    {
        return DB::table( 'cust_to_cust_tag' )->orderBy( 'customer_id' )->orderBy( 'customer_tag_id' )
            ->get()->map( fn( $row ) => (array)$row )->all();
    }

    private function addTag( string $tag, bool $internal = false ): int
    {
        return (int)DB::table( 'cust_tag' )->insertGetId( [
            'tag' => $tag, 'display_as' => ucfirst( $tag ), 'description' => null, 'internal_only' => $internal ? 1 : 0,
            'created_at' => '2026-11-01 10:00:00', 'updated_at' => '2026-11-01 10:00:00',
        ] );
    }

    // ----------------------------------------------------------------- the tag list

    public function testTheTagList(): void
    {
        $first = $this->addTag( 'a-first' );

        $response = $this->api()->getJson( self::BASE . '/member-tag' )
            ->assertOk()
            ->assertJsonCount( 3, 'member_tags' );

        // ordered by `tag`, as the web list, not by id:
        $this->assertSame( [ $first, 1, 2 ], array_column( $response->json( 'member_tags' ), 'id' ) );

        $this->assertSame( [
            'id' => 1, 'tag' => 'test-tag1', 'display_as' => 'Test Tag1', 'description' => 'Yeah!', 'internal_only' => false,
        ], array_diff_key( $response->json( 'member_tags.1' ), [ 'created_at' => 0, 'updated_at' => 0 ] ) );

        $this->assertTrue( $response->json( 'member_tags.2.internal_only' ), 'internal tags are listed, and flagged' );
        $this->assertNull( $response->json( 'member_tags.0.description' ) );

        $this->assertSame(
            [ 'id', 'tag', 'display_as', 'description', 'internal_only', 'created_at', 'updated_at' ],
            array_keys( $response->json( 'member_tags.0' ) )
        );
        $this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/', $response->json( 'member_tags.0.created_at' ) );
    }

    public function testTheTagListMayBeEmpty(): void
    {
        DB::table( 'cust_to_cust_tag' )->delete();
        DB::table( 'cust_tag' )->delete();

        $this->api()->getJson( self::BASE . '/member-tag' )
            ->assertOk()
            ->assertExactJson( [ 'member_tags' => [] ] );
    }

    // ------------------------------------------------------------ a member's tags

    public function testAMembersTags(): void
    {
        $this->api()->getJson( self::BASE . '/member/4/tag' )
            ->assertOk()
            ->assertExactJson( [ 'tags' => [
                [ 'id' => 1, 'tag' => 'test-tag1', 'display_as' => 'Test Tag1', 'internal_only' => false ],
                [ 'id' => 2, 'tag' => 'test-tag2', 'display_as' => 'Test Tag2', 'internal_only' => true ],
            ] ] );

        $this->api()->getJson( self::BASE . '/member/2/tag' )
            ->assertOk()
            ->assertExactJson( [ 'tags' => [] ] );

        $this->api()->getJson( self::BASE . '/member/999999/tag' )->assertNotFound();
        $this->patchTags( 999999, [ 'tags' => [ 1 ] ] )->assertNotFound();
    }

    /**
     * The member representation carries the same list.
     */
    public function testTheMemberRepresentationCarriesTheTags(): void
    {
        $this->assertSame(
            $this->api()->getJson( self::BASE . '/member/4/tag' )->json( 'tags' ),
            $this->api()->getJson( self::BASE . '/member/4' )->assertOk()->json( 'member.tags' )
        );
    }

    public function testANonSuperuserKeyIsRefused(): void
    {
        foreach( [ self::API_KEY_CUSTUSER, self::API_KEY_CUSTADMIN ] as $key ) {
            $this->api( $key )->getJson( self::BASE . '/member-tag' )->assertForbidden();
            $this->api( $key )->getJson( self::BASE . '/member/4/tag' )->assertForbidden();
            $this->api( $key )->patchJson( self::BASE . '/member/4/tag', [ 'tags' => [] ] )->assertForbidden();
        }

        $this->assertSame( [ 1, 2 ], $this->tagsOf( 4 ) );
    }

    // ------------------------------------------------------------ setting the tags

    /**
     * `tags` is the complete list: what is missing from it is removed, `[]` and `null` remove
     * every tag.
     */
    public function testTagsIsTheCompleteList(): void
    {
        $three = $this->addTag( 'test-tag3' );

        $this->patchTags( 4, [ 'tags' => [ $three, 1 ] ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [ 'tags' ] )
            ->assertJsonPath( 'tags.*.id', [ 1, $three ] );

        $this->assertSame( [ 1, $three ], $this->tagsOf( 4 ) );

        $this->patchTags( 4, [ 'tags' => [] ] )
            ->assertOk()
            ->assertExactJson( [ 'tags' => [], 'changed' => [ 'tags' ] ] );

        $this->assertSame( [], $this->tagsOf( 4 ) );

        $this->patchTags( 5, [ 'tags' => null ] )
            ->assertOk()
            ->assertExactJson( [ 'tags' => [], 'changed' => [ 'tags' ] ] );

        $this->assertSame( [], $this->tagsOf( 5 ) );

        // ids as strings are ids:
        $this->patchTags( 2, [ 'tags' => [ '2' ] ] )->assertOk()->assertJsonPath( 'tags.*.id', [ 2 ] );
        $this->assertSame( [ 2 ], $this->tagsOf( 2 ) );

        // other members are left alone:
        $this->assertSame( [ 2 ], $this->tagsOf( 1 ) );
    }

    /**
     * `add` and `remove` change single tags and leave the others alone; a tag in `add` which the
     * member has, or in `remove` which it does not have, is no change.
     */
    public function testAddAndRemove(): void
    {
        $three = $this->addTag( 'test-tag3' );

        $this->patchTags( 5, [ 'add' => [ $three ] ] )
            ->assertOk()->assertJsonPath( 'changed', [ 'tags' ] );
        $this->assertSame( [ 1, $three ], $this->tagsOf( 5 ) );

        $this->patchTags( 5, [ 'remove' => [ 1 ] ] )
            ->assertOk()->assertJsonPath( 'changed', [ 'tags' ] );
        $this->assertSame( [ $three ], $this->tagsOf( 5 ) );

        $this->patchTags( 5, [ 'add' => [ 2, $three ], 'remove' => [ $three ] ] )->assertStatus( 422 );

        $this->patchTags( 5, [ 'add' => [ 2 ], 'remove' => [ $three, 1 ] ] )
            ->assertOk()
            ->assertExactJson( [ 'tags' => [
                [ 'id' => 2, 'tag' => 'test-tag2', 'display_as' => 'Test Tag2', 'internal_only' => true ],
            ], 'changed' => [ 'tags' ] ] );
        $this->assertSame( [ 2 ], $this->tagsOf( 5 ) );

        // already there, and not there: nothing to do
        $this->patchTags( 5, [ 'add' => [ 2 ], 'remove' => [ 1 ] ] )
            ->assertOk()->assertJsonPath( 'changed', [] )->assertJsonPath( 'tags.*.id', [ 2 ] );

        $this->patchTags( 5, [ 'add' => [] ] )->assertOk()->assertJsonPath( 'changed', [] );
        $this->patchTags( 5, [ 'remove' => null ] )->assertOk()->assertJsonPath( 'changed', [] );

        $this->assertSame( [ 2 ], $this->tagsOf( 5 ) );
    }

    /**
     * Malformed requests are refused, and nothing is written.
     */
    public function testInvalidRequestsAreRefused(): void
    {
        $three  = $this->addTag( 'test-tag3' );
        $before = $this->allLinks();

        $cases = [
            'an unknown tag'                => [ [ 'tags' => [ 1, 999999 ] ],             'tags.1' ],
            'an unknown tag to add'         => [ [ 'add' => [ 999999 ] ],                  'add.0' ],
            'an unknown tag to remove'      => [ [ 'remove' => [ 999999 ] ],               'remove.0' ],
            'a duplicate'                   => [ [ 'tags' => [ 1, 1 ] ],                   'tags.0' ],
            'a duplicate as a string'       => [ [ 'add' => [ $three, (string)$three ] ],  'add.0' ],
            'not an integer'                => [ [ 'tags' => [ 'test-tag1' ] ],            'tags.0' ],
            'a fraction'                    => [ [ 'add' => [ 1.5 ] ],                     'add.0' ],
            'a nested list'                 => [ [ 'tags' => [ [ 1 ] ] ],                  'tags.0' ],
            'nested lists in both'          => [ [ 'add' => [ [ 1 ] ], 'remove' => [ [ 1 ] ] ], 'add.0' ],
            'not a list'                    => [ [ 'tags' => 1 ],                          'tags' ],
            'an empty body'                 => [ [],                                       'tags' ],
            'a misspelt key'                => [ [ 'tag' => [ 1 ] ],                       'tag' ],
            'an unknown key besides'        => [ [ 'add' => [ $three ], 'cust' => 5 ],    'cust' ],
            'tags with add'                 => [ [ 'tags' => [ 1 ], 'add' => [ $three ] ], 'tags' ],
            'an empty tags with remove'     => [ [ 'tags' => [], 'remove' => [ 1 ] ],      'tags' ],
            'the same tag added and removed' => [ [ 'add' => [ $three, 2 ], 'remove' => [ '2' ] ], 'remove' ],
        ];

        foreach( $cases as $case => [ $body, $field ] ) {
            $response = $this->patchTags( 5, $body );

            $this->assertSame( 422, $response->status(), "{$case}: " . $response->getContent() );
            $this->assertArrayHasKey( $field, $response->json( 'errors' ), "{$case}: " . $response->getContent() );

            $this->assertSame( $before, $this->allLinks(), "{$case}: something was written" );
        }

        $this->assertStringContainsString( 'Unknown parameter',
            $this->patchTags( 5, [ 'tag' => [ 1 ] ] )->json( 'errors.tag.0' ) );
    }

    /**
     * A change is a change of the member: `updated_at` moves and `lastupdatedby` names the key's
     * owner, so that `updated_since` finds the member. A request which changes nothing writes
     * nothing, and logs nothing.
     */
    public function testAChangeIsAttributedAndANoOpWritesNothing(): void
    {
        $other = $this->getCustAdminUser();

        DB::table( 'cust' )->where( 'id', 5 )->update( [ 'lastupdatedby' => $other->id, 'updated_at' => '2026-01-02 03:04:05' ] );

        $before = (array)DB::table( 'cust' )->where( 'id', 5 )->first();
        $links  = $this->allLinks();

        Log::spy();

        $this->patchTags( 5, [ 'tags' => [ 1 ] ] )->assertOk()->assertJsonPath( 'changed', [] );
        $this->patchTags( 5, [ 'add' => [ 1 ], 'remove' => [ 2 ] ] )->assertOk()->assertJsonPath( 'changed', [] );

        $this->assertEquals( $before, (array)DB::table( 'cust' )->where( 'id', 5 )->first() );
        $this->assertSame( $links, $this->allLinks(), 'an unchanged tag is not written again' );

        Log::shouldNotHaveReceived( 'notice' );

        $this->patchTags( 5, [ 'add' => [ 2 ] ] )->assertOk()->assertJsonPath( 'changed', [ 'tags' ] );

        $after = DB::table( 'cust' )->where( 'id', 5 )->first();

        $this->assertSame( $this->getSuperUser()->id, (int)$after->lastupdatedby );
        $this->assertNotSame( '2026-01-02 03:04:05', $after->updated_at );

        Log::shouldHaveReceived( 'notice' )->once()->withArgs( fn( string $message ) =>
            str_contains( $message, 'changed the tags of' ) && str_contains( $message, '(id 5): added 2; removed none as travis' ) );
    }

    /**
     * The rows are those the web form writes: CustomerTagController::link() for one member, the
     * API for another, with the same tags.
     */
    public function testTheRowsAreThoseTheWebWrites(): void
    {
        $this->actingAs( $this->getSuperUser() );

        $this->post( route( 'customer-tag@link', [ 'cust' => 2 ] ), [ 'tags' => [ 1, 2 ] ] )
            ->assertStatus( 302 )->assertSessionHasNoErrors();

        $this->patchTags( 3, [ 'tags' => [ 1, 2 ] ] )->assertOk();

        $rows = fn( int $custid ) => DB::table( 'cust_to_cust_tag' )->where( 'customer_id', $custid )
            ->orderBy( 'customer_tag_id' )->get()
            ->map( fn( $row ) => [
                'customer_tag_id'   => (int)$row->customer_tag_id,
                'created_at'        => $row->created_at !== null,
                'updated_at'        => $row->updated_at !== null,
            ] )->all();

        $this->assertSame( [
            [ 'customer_tag_id' => 1, 'created_at' => true, 'updated_at' => true ],
            [ 'customer_tag_id' => 2, 'created_at' => true, 'updated_at' => true ],
        ], $rows( 2 ) );

        $this->assertSame( $rows( 2 ), $rows( 3 ) );

        // and removing leaves the same behind as well:
        $this->post( route( 'customer-tag@link', [ 'cust' => 2 ] ), [ 'tags' => [ 2 ] ] )->assertStatus( 302 );
        $this->patchTags( 3, [ 'remove' => [ 1 ] ] )->assertOk();

        $this->assertSame( $rows( 2 ), $rows( 3 ) );
    }

    /**
     * Only the tags are validated: a member holding values the member rules refuse today, or
     * one which has left and is suspended, can be tagged - as in the web UI.
     */
    public function testOnlyTheTagsAreValidated(): void
    {
        DB::table( 'cust' )->where( 'id', 3 )->update( [
            'shortname' => 'Legacy-Net.2', 'nocphone' => '069/123456-0', 'nocemail' => '',
            'dateleave' => '2020-01-01', 'status' => Customer::STATUS_SUSPENDED,
        ] );

        $this->patchTags( 3, [ 'add' => [ 2 ] ] )->assertOk()->assertJsonPath( 'changed', [ 'tags' ] );

        $this->assertSame( [ 2 ], $this->tagsOf( 3 ) );
        $this->assertSame( 'Legacy-Net.2', DB::table( 'cust' )->where( 'id', 3 )->value( 'shortname' ) );
    }

    /**
     * `tags` in the body of PATCH member/{cust} is not a member field and is ignored there, also
     * when a caller sends back the member as GET returned it.
     */
    public function testPatchMemberIgnoresTags(): void
    {
        $this->api()->patchJson( self::BASE . '/member/4', [ 'tags' => [] ] )
            ->assertOk()->assertJsonPath( 'changed', [] );

        // as a caller sending back what GET returned would send them:
        $this->api()->patchJson( self::BASE . '/member/4', [ 'maxprefixes' => 30, 'tags' => [ [ 'id' => 1 ] ] ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [ 'maxprefixes' ] )
            ->assertJsonPath( 'member.tags.*.id', [ 1, 2 ] );

        $this->assertSame( [ 1, 2 ], $this->tagsOf( 4 ) );
    }

    /**
     * Tags are not taken by POST member or by the member section of POST onboarding - a new
     * member's tags are set afterwards with PATCH member/{cust}/tag. Sent all the same, they are
     * ignored like any field those requests do not take, and the new member has none.
     */
    public function testCreatingAMemberIgnoresTags(): void
    {
        $before = $this->allLinks();

        $member = fn( string $shortname ): array => [
            'name' => "Member Tag Test {$shortname}", 'shortname' => $shortname, 'abbreviatedName' => $shortname,
            'type' => Customer::TYPE_FULL, 'status' => Customer::STATUS_NORMAL, 'datejoin' => '2026-01-01',
            'autsys' => 65554, 'peeringemail' => 'peering@example.com', 'nocemail' => 'noc@example.com',
            'tags' => [ 1, 2 ],
        ];

        $created = $this->api()->postJson( self::BASE . '/member', $member( 'tagtestpost' ) )
            ->assertStatus( 201 )
            ->assertJsonPath( 'member.tags', [] )
            ->json( 'member.id' );

        $onboarded = $this->api()->postJson( self::BASE . '/onboarding', [ 'member' => $member( 'tagtestonb' ), 'tags' => [ 1 ] ] )
            ->assertStatus( 201 )
            ->json( 'member.id' );

        $this->api()->getJson( self::BASE . "/member/{$onboarded}" )->assertOk()->assertJsonPath( 'member.tags', [] );

        $this->assertSame( [], $this->tagsOf( $created ) );
        $this->assertSame( [], $this->tagsOf( $onboarded ) );
        $this->assertSame( $before, $this->allLinks() );
    }

    // ------------------------------------------------------------------- races

    /**
     * The member's row is locked before the transaction's first plain read, so that two
     * requests for one member queue and the second sees what the first committed.
     */
    public function testTheMemberIsLockedBeforeTheFirstPlainRead(): void
    {
        $transactions = $this->transactionQueries( fn() => $this->patchTags( 5, [ 'add' => [ 2 ] ] )->assertOk() );

        $this->assertLockedBeforeFirstPlainRead(
            $this->transactionWith( $transactions, '/^insert into `cust_to_cust_tag`/' ),
            [ '/^select \* from `cust` where `cust`\.`id` = \? limit 1 for update$/' ]
        );
    }

    /**
     * A tag deleted in the web UI after validation found it is a 422, not a foreign key error.
     */
    public function testATagDeletedSinceValidationIsRefused(): void
    {
        $three  = $this->addTag( 'test-tag3' );
        $before = $this->allLinks();

        $this->interveneBeforeTransaction( '/^select count\(\*\) as `aggregate` from `cust_tag`/', 1,
            fn() => DB::table( 'cust_tag' )->where( 'id', $three )->delete(), $ran );

        $this->patchTags( 5, [ 'add' => [ $three ], 'remove' => [ 1 ] ] )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'add' ] )
            ->assertJsonPath( 'errors.add.0', "Tag {$three} no longer exists. Nothing was changed." );

        $this->assertTrue( $ran, 'the deletion was not simulated' );
        $this->assertSame( $before, $this->allLinks() );
    }

    /**
     * Likewise for a tag of the complete list, reported under `tags`.
     */
    public function testATagOfTheCompleteListDeletedSinceValidationIsRefused(): void
    {
        $three  = $this->addTag( 'test-tag3' );
        $before = $this->allLinks();

        // the second check of `exists` is the new tag's - the first is tag 1's:
        $this->interveneBeforeTransaction( '/^select count\(\*\) as `aggregate` from `cust_tag`/', 2,
            fn() => DB::table( 'cust_tag' )->where( 'id', $three )->delete(), $ran );

        $this->patchTags( 5, [ 'tags' => [ 1, $three ] ] )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'tags' ] )
            ->assertJsonPath( 'errors.tags.0', "Tag {$three} no longer exists. Nothing was changed." );

        $this->assertTrue( $ran, 'the deletion was not simulated' );
        $this->assertSame( $before, $this->allLinks() );
    }

    /**
     * The web UI takes no lock: a tag it sets between this request's read of the member's tags
     * and its insert collides with the primary key. Two requests cannot be raced from one PHP
     * process; the moment this request creates the link, the same link is inserted behind its
     * back - the state a concurrent commit would have left.
     */
    public function testLosingARaceForATagIsAConflict(): void
    {
        $raced  = false;
        $before = $this->allLinks();

        CustomerToCustomerTag::creating( function( CustomerToCustomerTag $link ) use ( &$raced ) {
            if( !$raced ) {
                $raced = true;
                DB::table( 'cust_to_cust_tag' )->insert( [ 'customer_tag_id' => $link->customer_tag_id, 'customer_id' => $link->customer_id ] );
            }
        } );

        $this->patchTags( 5, [ 'tags' => [ 2 ] ] )
            ->assertStatus( 409 )
            ->assertJsonPath( 'reason', 'concurrent_change' )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'Nothing was changed' ) );

        $this->assertTrue( $raced, 'the race was not simulated' );
        $this->assertSame( $before, $this->allLinks(), 'the transaction was not rolled back' );
    }
}
