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

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

use IXP\Models\Customer;

use IXP\Models\User;

use Tests\TestCase;

/**
 * PATCH member/{cust}: change a member.
 *
 * The API completes the request with the member's current values and validates the result
 * with the web edit form's rules. A PATCH must therefore leave a member exactly as the web
 * edit form would have - testPatchMatchesWebEdit compares the rows attribute by attribute -
 * and must not touch any field it does not mention.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class MemberUpdateTest extends TestCase
{
    /**
     * Attributes which differ between two separately created members, or depend on who
     * made the change rather than on what was changed.
     */
    private const array IGNORED = [
        'id', 'shortname', 'name', 'abbreviatedName',
        'company_registered_detail_id', 'company_billing_details_id',
        'created_at', 'updated_at', 'lastupdatedby',
    ];

    /**
     * Base payload for creating a member, and the full form the web edit posts.
     */
    private function payload( string $shortname ): array
    {
        return [
            'name'              => "Provisioning Update Test {$shortname}",
            'shortname'         => $shortname,
            'abbreviatedName'   => $shortname,
            'type'              => Customer::TYPE_FULL,
            'status'            => Customer::STATUS_NORMAL,
            'datejoin'          => '2026-01-01',
            'autsys'            => 65551,
            'maxprefixes'       => 100,
            'maxprefixesv6'     => 100,
            'peeringemail'      => 'peering@example.com',
            'nocemail'          => 'noc@example.com',
        ];
    }

    private function createMember( string $shortname ): Customer
    {
        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->post( '/admin/api/v4/provisioning/member', $this->payload( $shortname ) )
            ->assertStatus( 201 );

        return Customer::where( 'shortname', $shortname )->firstOrFail();
    }

    private function patchMember( int $id, array $data, string $key = self::API_KEY_SUPERUSER ): TestResponse
    {
        return $this->withHeader( 'X-IXP-Manager-API-Key', $key )
            ->patchJson( "/admin/api/v4/provisioning/member/{$id}", $data );
    }

    private function withoutKeys( array $attributes, array $keys ): array
    {
        return array_diff_key( $attributes, array_flip( $keys ) );
    }

    /**
     * The case this endpoint exists for: set the leave date, change nothing else.
     */
    public function testChangingTheLeaveDateLeavesEverythingElseAlone(): void
    {
        $cust   = $this->createMember( 'provupdleave' );
        $before = $cust->fresh()->getAttributes();

        $this->patchMember( $cust->id, [ 'dateleave' => '2026-11-01' ] )
            ->assertOk()
            ->assertJsonPath( 'member.id', $cust->id )
            ->assertJsonPath( 'member.dateleave', '2026-11-01' )
            ->assertJsonPath( 'member.nocemail', 'noc@example.com' )
            ->assertJsonPath( 'changed', [ 'dateleave' ] );

        $after = $cust->fresh();

        $this->assertSame( '2026-11-01', substr( (string)$after->dateleave, 0, 10 ) );
        $this->assertNotNull( $after->lastupdatedby, 'the change must be attributed to the key owner' );

        $this->assertEquals(
            $this->withoutKeys( $before, [ 'dateleave', 'updated_at', 'lastupdatedby' ] ),
            $this->withoutKeys( $after->getAttributes(), [ 'dateleave', 'updated_at', 'lastupdatedby' ] ),
            'a PATCH of the leave date changed other fields as well'
        );
    }

    /**
     * Sending a field as null clears it; leaving it out keeps it.
     */
    public function testAnExplicitNullClearsAField(): void
    {
        $cust = $this->createMember( 'provupdnull' );

        $this->patchMember( $cust->id, [ 'dateleave' => '2026-11-01' ] )->assertOk();

        $this->patchMember( $cust->id, [ 'maxprefixes' => 200 ] )
            ->assertOk()
            ->assertJsonPath( 'member.dateleave', '2026-11-01' )
            ->assertJsonPath( 'changed', [ 'maxprefixes' ] );

        $this->patchMember( $cust->id, [ 'dateleave' => null ] )
            ->assertOk()
            ->assertJsonPath( 'member.dateleave', null )
            ->assertJsonPath( 'changed', [ 'dateleave' ] );
    }

    /**
     * A partial PATCH must leave the member exactly as the web edit form leaves it when the
     * same changes are made there - the form always posts every field.
     */
    public function testPatchMatchesWebEdit(): void
    {
        $viaWeb = $this->createMember( 'provupdweb' );
        $viaApi = $this->createMember( 'provupdapi' );

        $changes = [
            'dateleave'             => '2026-11-01',
            'status'                => Customer::STATUS_NOTCONNECTED,
            'maxprefixes'           => 250,
            'peeringmacro'          => 'AS-PROVTEST',
            'corpwww'               => 'https://www.example.com',
            'nocphone'              => '+49 69 1234567',
            'nochours'              => Customer::NOC_HOURS_24x7,
            'MD5Support'            => Customer::MD5_SUPPORT_YES,
            'activepeeringmatrix'   => 1,
        ];

        $this->actingAs( $this->getSuperUser() );
        $this->put( route( 'customer@update', [ 'cust' => $viaWeb->id ] ),
            array_merge( $this->payload( 'provupdweb' ), $changes )
        )->assertStatus( 302 )->assertSessionHasNoErrors();

        $this->patchMember( $viaApi->id, $changes )->assertOk();

        $this->assertEquals(
            $this->withoutKeys( $viaWeb->fresh()->getAttributes(), self::IGNORED ),
            $this->withoutKeys( $viaApi->fresh()->getAttributes(), self::IGNORED ),
            'a member changed through the API differs from one changed through the web edit form'
        );
    }

    /**
     * A value the web form would refuse is refused here, and nothing is written.
     */
    public function testAnInvalidValueIsRejected(): void
    {
        $cust = $this->createMember( 'provupdbad' );

        $this->patchMember( $cust->id, [ 'nocemail' => 'not-an-email', 'dateleave' => '2026-11-01' ] )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'nocemail' ] );

        $this->assertNull( $cust->fresh()->dateleave, 'a rejected PATCH must not write anything' );
    }

    /**
     * Shortnames stay unique - but a member may keep its own.
     */
    public function testShortnameUniqueness(): void
    {
        $this->createMember( 'provupdtaken' );
        $cust = $this->createMember( 'provupdmine' );

        $this->patchMember( $cust->id, [ 'shortname' => 'provupdtaken' ] )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'shortname' ] );

        $this->patchMember( $cust->id, [ 'shortname' => 'provupdmine', 'maxprefixes' => 300 ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [ 'maxprefixes' ] );
    }

    /**
     * A new shortname another request gives a member after validation - which cannot see what
     * that request has not committed yet - is refused by the unique index: a 409, and nothing
     * is changed. The other request's member is written here just before the change, in the
     * same transaction, so it is rolled back with it.
     *
     * Left to the exception handler, the index's exception would be a 500.
     */
    public function testAShortnameTakenWhileTheMemberIsBeingChangedIs409(): void
    {
        $cust   = $this->createMember( 'provupdrace' );
        $before = (array)DB::table( 'cust' )->where( 'id', $cust->id )->first();

        Customer::updating( function( Customer $c ) {
            if( $c->isDirty( 'shortname' ) ) {
                DB::table( 'cust' )->insert( [ 'shortname' => $c->shortname, 'name' => 'Another request', 'created_at' => now() ] );
            }
        } );

        $this->patchMember( $cust->id, [ 'shortname' => 'provupdraced', 'maxprefixes' => 300 ] )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'Another request gave another member this shortname' )
                && str_contains( $m, 'Nothing was changed' ) );

        $this->assertEquals( $before, (array)DB::table( 'cust' )->where( 'id', $cust->id )->first() );
        $this->assertSame( 0, DB::table( 'cust' )->where( 'shortname', 'provupdraced' )->count() );
    }

    /**
     * Only fields of the edit form are written; anything else in the body is ignored.
     */
    public function testFieldsOutsideTheFormAreIgnored(): void
    {
        $cust   = $this->createMember( 'provupdextra' );
        $before = $cust->fresh();

        $this->patchMember( $cust->id, [
            'id'                         => $cust->id + 1000,
            'creator'                    => 999999,
            'company_billing_details_id' => 1,
            'dateleave'                  => '2026-11-01',
        ] )->assertOk()->assertJsonPath( 'changed', [ 'dateleave' ] );

        $after = $cust->fresh();

        $this->assertSame( $before->creator, $after->creator );
        $this->assertSame( $before->company_billing_details_id, $after->company_billing_details_id );
    }

    /**
     * A field which is empty today and not sent must not block a change to another field,
     * even where the web rules would refuse it empty - see UpdateCustomer.
     */
    public function testAnEmptyLegacyFieldDoesNotBlockAnUnrelatedChange(): void
    {
        $cust = $this->createMember( 'provupdlegacy' );

        DB::table( 'cust' )->where( 'id', $cust->id )->update( [ 'nocemail' => null, 'peeringpolicy' => null ] );

        $this->patchMember( $cust->id, [ 'dateleave' => '2026-11-01' ] )
            ->assertOk()
            ->assertJsonPath( 'member.nocemail', null )
            ->assertJsonPath( 'changed', [ 'dateleave' ] );
    }

    /**
     * The join and leave dates are taken as Y-m-d only. Laravel's `date` rule passes
     * "30.11.2026", and MySQL without strict mode would store it as 0000-00-00: the member would
     * have left as far as every export is concerned, with a 200 for an answer.
     */
    public function testDatesMustBeYmd(): void
    {
        $cust   = $this->createMember( 'provupddate' );
        $before = (array)DB::table( 'cust' )->where( 'id', $cust->id )->first();

        foreach( [ '30.11.2026', '11/30/2026', '1 December 2026', '2026-11-30T23:30:00-05:00', '2026-11-30 00:00:00', '2026-02-30', 20261130 ] as $date ) {
            foreach( [ 'datejoin', 'dateleave' ] as $field ) {
                $this->patchMember( $cust->id, [ $field => $date ] )
                    ->assertStatus( 422 )
                    ->assertJsonValidationErrors( [ $field ] );
            }
        }

        $this->assertEquals( $before, (array)DB::table( 'cust' )->where( 'id', $cust->id )->first(), 'a refused PATCH must not write anything' );

        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->getJson( "/admin/api/v4/provisioning/member/{$cust->id}" )
            ->assertJsonPath( 'member.is_current', true )
            ->assertJsonPath( 'member.dateleave', null );
    }

    /**
     * Dates MySQL stored as 0000-00-00 read as null, and do not block a change to another
     * field. `null` sent for one is what GET shows, and changes nothing - as `false` against
     * a flag stored as NULL; only a real date replaces it.
     */
    public function testDatesStoredAsZeroDoNotBlockAChange(): void
    {
        $cust = $this->createMember( 'provupdzero' );

        DB::table( 'cust' )->where( 'id', $cust->id )->update( [ 'datejoin' => '0000-00-00', 'dateleave' => '0000-00-00' ] );

        $this->patchMember( $cust->id, [ 'name' => 'Zero Dates Renamed' ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [ 'name' ] )
            ->assertJsonPath( 'member.datejoin', null )
            ->assertJsonPath( 'member.dateleave', null )
            ->assertJsonPath( 'member.has_left', true );

        $this->patchMember( $cust->id, [ 'datejoin' => null, 'dateleave' => null, 'name' => 'Zero Dates Again' ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [ 'name' ] )
            ->assertJsonPath( 'member.has_left', true )
            ->assertJsonPath( 'member.is_current', false );

        $this->patchMember( $cust->id, [ 'datejoin' => null, 'dateleave' => null ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [] );

        $row = DB::table( 'cust' )->where( 'id', $cust->id )->first();

        $this->assertSame( [ '0000-00-00', '0000-00-00' ], [ $row->datejoin, $row->dateleave ] );

        $this->patchMember( $cust->id, [ 'datejoin' => '2020-01-01', 'dateleave' => '2020-02-01' ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [ 'datejoin', 'dateleave' ] )
            ->assertJsonPath( 'member.datejoin', '2020-01-01' )
            ->assertJsonPath( 'member.dateleave', '2020-02-01' )
            ->assertJsonPath( 'member.has_left', true );

        $this->patchMember( $cust->id, [ 'dateleave' => null ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [ 'dateleave' ] )
            ->assertJsonPath( 'member.has_left', false )
            ->assertJsonPath( 'member.is_current', true );
    }

    /**
     * A member whose leave date is stored as 0000-00-00 has left, and GET shows the date as
     * null. Sent back as a whole with another name, it must stay a member which has left.
     */
    public function testAMemberReadAndSentBackKeepsALeaveDateStoredAsZero(): void
    {
        $cust = $this->createMember( 'provupdzerort' );

        DB::table( 'cust' )->where( 'id', $cust->id )->update( [ 'peeringpolicy' => 'open', 'dateleave' => '0000-00-00' ] );

        $member = $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->getJson( "/admin/api/v4/provisioning/member/{$cust->id}" )
            ->assertJsonPath( 'member.dateleave', null )
            ->assertJsonPath( 'member.is_current', false )
            ->json( 'member' );

        $this->patchMember( $cust->id, array_merge( $member, [ 'name' => 'Zero Leave Date Sent Back' ] ) )
            ->assertOk()
            ->assertJsonPath( 'changed', [ 'name' ] )
            ->assertJsonPath( 'member.has_left', true )
            ->assertJsonPath( 'member.is_current', false );

        $this->assertSame( '0000-00-00', DB::table( 'cust' )->where( 'id', $cust->id )->value( 'dateleave' ) );
    }

    /**
     * Stored values which the rules refuse today - written before the rules were tightened, or
     * outside the web form - must not block a change to another field. The shortname format
     * (^[a-z0-9]+$ since #1205), IsPhone and max:25 for the NOC phones, a required field left
     * empty: none of it is the caller's to fix when it changes the leave date.
     */
    public function testStoredValuesTheRulesRefuseDoNotBlockAnUnrelatedChange(): void
    {
        $cust   = $this->createMember( 'provupdstale' );
        $legacy = [
            'shortname'         => 'Legacy-Net.1',
            'abbreviatedName'   => '',
            'nocphone'          => '069/123456-0',
            'noc24hphone'       => '+49 69 1234567 (24h, ask for the NOC)',
            'peeringmacro'      => 'not a macro',
            'peeringemail'      => 'not-an-address',
            'datejoin'          => null,
        ];

        DB::table( 'cust' )->where( 'id', $cust->id )->update( $legacy );

        $this->patchMember( $cust->id, [ 'dateleave' => '2026-12-31' ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [ 'dateleave' ] );

        $this->patchMember( $cust->id, [ 'maxprefixes' => 300, 'status' => Customer::STATUS_NOTCONNECTED ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [ 'maxprefixes', 'status' ] );

        $row = array_intersect_key( (array)DB::table( 'cust' )->where( 'id', $cust->id )->first(), $legacy );

        ksort( $legacy );
        ksort( $row );

        $this->assertSame( $legacy, $row, 'a stored value the PATCH did not send was changed' );
    }

    /**
     * What is sent is validated in full - a stored value sent back unchanged included. The
     * shortname is the exception the web rule itself makes: its format is checked only when it
     * changes.
     */
    public function testSentValuesAreValidatedInFull(): void
    {
        $cust = $this->createMember( 'provupdsent' );

        DB::table( 'cust' )->where( 'id', $cust->id )->update( [ 'shortname' => 'Legacy-Net.2', 'nocphone' => '069/123456-0' ] );

        $this->patchMember( $cust->id, [ 'nocphone' => '069/123456-0' ] )
            ->assertStatus( 422 )->assertJsonValidationErrors( [ 'nocphone' ] );

        $this->patchMember( $cust->id, [ 'nocphone' => '069/7654321' ] )
            ->assertStatus( 422 )->assertJsonValidationErrors( [ 'nocphone' ] );

        $this->patchMember( $cust->id, [ 'shortname' => 'Legacy-Net.3' ] )
            ->assertStatus( 422 )->assertJsonValidationErrors( [ 'shortname' ] );

        $this->patchMember( $cust->id, [ 'shortname' => 'Legacy-Net.2', 'maxprefixes' => 300 ] )
            ->assertOk()->assertJsonPath( 'changed', [ 'maxprefixes' ] );

        $this->patchMember( $cust->id, [ 'shortname' => 'legacynet2', 'nocphone' => '+49 69 7654321' ] )
            ->assertOk()->assertJsonPath( 'changed', [ 'shortname', 'nocphone' ] );
    }

    /**
     * A PATCH writes what it was sent and nothing else. The reseller in particular: with
     * reseller mode off the web edit form has no reseller fields and clears the reseller on
     * every save; a PATCH which sends neither `isResold` nor `reseller` leaves it alone.
     */
    public function testTheResellerIsLeftAloneUnlessItIsSent(): void
    {
        config( [ 'ixp.reseller.enabled' => false ] );

        $reseller = $this->createMember( 'provupdrslr' );
        DB::table( 'cust' )->where( 'id', $reseller->id )->update( [ 'isReseller' => 1 ] );

        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->post( '/admin/api/v4/provisioning/member', array_merge( $this->payload( 'provupdrsld' ),
                [ 'isResold' => 1, 'reseller' => $reseller->id ] ) )
            ->assertStatus( 201 );

        $cust = Customer::where( 'shortname', 'provupdrsld' )->firstOrFail();

        $this->patchMember( $cust->id, [ 'dateleave' => '2026-12-31' ] )
            ->assertOk()->assertJsonPath( 'changed', [ 'dateleave' ] );

        $this->assertSame( $reseller->id, (int)$cust->fresh()->reseller );

        $this->patchMember( $cust->id, [ 'isResold' => false ] )
            ->assertOk()->assertJsonPath( 'changed', [ 'reseller' ] );

        $this->assertNull( $cust->fresh()->reseller );
    }

    /**
     * The reseller checks hold for a change as for a creation: the reseller must be a member
     * with isReseller set, other than the member itself, and is set only for a resold member.
     */
    public function testTheResellerIsChecked(): void
    {
        $reseller    = $this->createMember( 'provupdrschk' );
        $notReseller = $this->createMember( 'provupdrsnot' );
        $cust        = $this->createMember( 'provupdrsme' );
        $associate   = $this->createMember( 'provupdrsasc' );

        DB::table( 'cust' )->where( 'id', $reseller->id )->update( [ 'isReseller' => 1 ] );
        DB::table( 'cust' )->where( 'id', $cust->id )->update( [ 'isReseller' => 1 ] );
        DB::table( 'cust' )->where( 'id', $associate->id )->update( [ 'type' => Customer::TYPE_ASSOCIATE ] );

        $refused = [
            [ $cust, [ 'isResold' => true, 'reseller' => $cust->id ] ],
            [ $cust, [ 'isResold' => true, 'reseller' => $notReseller->id ] ],
            [ $cust, [ 'reseller' => $reseller->id ] ],
            [ $cust, [ 'isResold' => false, 'reseller' => $reseller->id ] ],
            [ $associate, [ 'isResold' => true, 'reseller' => 99999999 ] ],
            [ $associate, [ 'isResold' => true, 'reseller' => 'abc' ] ],
            [ $associate, [ 'reseller' => $reseller->id ] ],
        ];

        foreach( $refused as [ $member, $fields ] ) {
            $before = (array)DB::table( 'cust' )->where( 'id', $member->id )->first();

            $this->patchMember( $member->id, $fields )
                ->assertStatus( 422 )
                ->assertJsonValidationErrors( [ 'reseller' ] );

            $this->assertEquals( $before, (array)DB::table( 'cust' )->where( 'id', $member->id )->first() );
        }

        // a resold member may move to another reseller by sending just the reseller:
        DB::table( 'cust' )->where( 'id', $cust->id )->update( [ 'isReseller' => 0 ] );

        $this->patchMember( $cust->id, [ 'isResold' => true, 'reseller' => $reseller->id ] )
            ->assertOk()->assertJsonPath( 'changed', [ 'reseller' ] );

        DB::table( 'cust' )->where( 'id', $notReseller->id )->update( [ 'isReseller' => 1 ] );

        $this->patchMember( $cust->id, [ 'reseller' => $notReseller->id ] )
            ->assertOk()->assertJsonPath( 'changed', [ 'reseller' ] );

        $this->patchMember( $associate->id, [ 'isResold' => true, 'reseller' => $reseller->id ] )
            ->assertOk()->assertJsonPath( 'member.reseller', $reseller->id );
    }

    /**
     * A reseller which is no single id - a list or an object - is refused for a resold member
     * of any type. Customer\Store's checks look it up with Customer::find(), which answers such
     * a value with a collection, and would compare that with the current reseller - a 500
     * rather than a validation error.
     */
    public function testAResellerWhichIsNoSingleIdIsRefused(): void
    {
        $reseller  = $this->createMember( 'provupdrsnsr' );
        $full      = $this->createMember( 'provupdrsnsf' );
        $associate = $this->createMember( 'provupdrsnsa' );

        DB::table( 'cust' )->where( 'id', $reseller->id )->update( [ 'isReseller' => 1 ] );
        DB::table( 'cust' )->whereIn( 'id', [ $full->id, $associate->id ] )->update( [ 'reseller' => $reseller->id ] );
        DB::table( 'cust' )->where( 'id', $associate->id )->update( [ 'type' => Customer::TYPE_ASSOCIATE ] );

        foreach( [ $full, $associate ] as $member ) {
            foreach( [ [ $reseller->id ], [ 'id' => $reseller->id ] ] as $value ) {
                $before = (array)DB::table( 'cust' )->where( 'id', $member->id )->first();

                $this->patchMember( $member->id, [ 'isResold' => true, 'reseller' => $value ] )
                    ->assertStatus( 422 )
                    ->assertJsonValidationErrors( [ 'reseller' ] );

                $this->assertEquals( $before, (array)DB::table( 'cust' )->where( 'id', $member->id )->first() );
            }
        }
    }

    /**
     * Customer\Store skips its reseller checks for an associate member. A change of type must
     * not sidestep them: a reseller with resold members would lose the flag.
     */
    public function testAChangeOfTypeDoesNotSidestepTheResellerChecks(): void
    {
        $reseller = $this->createMember( 'provupdrstype' );

        DB::table( 'cust' )->where( 'id', $reseller->id )->update( [ 'isReseller' => 1 ] );

        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->post( '/admin/api/v4/provisioning/member', array_merge( $this->payload( 'provupdrstypr' ),
                [ 'isResold' => 1, 'reseller' => $reseller->id ] ) )
            ->assertStatus( 201 );

        $this->patchMember( $reseller->id, [ 'type' => Customer::TYPE_ASSOCIATE, 'isReseller' => false ] )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'isReseller' ] );

        $this->assertSame( 1, (int)$reseller->fresh()->isReseller );
        $this->assertSame( Customer::TYPE_FULL, (int)$reseller->fresh()->type );
    }

    /**
     * A field which does not apply to an associate member is refused when the PATCH would
     * change it - it would not be stored. Clearing a stored value is such a change. Sent back as
     * stored, as a caller which read the member and changed something else would, it is no
     * change and is accepted; so is null where nothing is stored.
     */
    public function testFieldsWhichDoNotApplyToAnAssociateAreRefused(): void
    {
        $cust = $this->createMember( 'provupdassoc' );

        DB::table( 'cust' )->where( 'id', $cust->id )->update( [ 'type' => Customer::TYPE_ASSOCIATE ] );

        $before = (array)DB::table( 'cust' )->where( 'id', $cust->id )->first();

        foreach( [ [ 'nocemail' => 'new-noc@example.com' ], [ 'autsys' => 65599 ], [ 'autsys' => null ], [ 'nocemail' => '' ], [ 'nocphone' => '+49 69 1234567' ] ] as $change ) {
            $this->patchMember( $cust->id, $change )
                ->assertStatus( 422 )
                ->assertJsonValidationErrors( array_keys( $change ) );
        }

        $this->assertEquals( $before, (array)DB::table( 'cust' )->where( 'id', $cust->id )->first() );

        $this->patchMember( $cust->id, [ 'name' => 'Renamed Associate', 'autsys' => 65551, 'nocemail' => 'noc@example.com', 'nocphone' => null ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [ 'name' ] );

        // and to a full member, the fields apply again:
        $this->patchMember( $cust->id, [ 'type' => Customer::TYPE_FULL, 'autsys' => 65599 ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [ 'type', 'autsys' ] );
    }

    /**
     * A PATCH which matches what is stored changes nothing and writes nothing: not
     * `lastupdatedby`, not `updated_at` - or the member would show up in `updated_since` for no
     * reason. JSON true against a stored 1, and false against 0, is no change.
     */
    public function testAPatchWhichChangesNothingWritesNothing(): void
    {
        $cust  = $this->createMember( 'provupdnoop' );
        $other = User::where( 'username', 'imcustadmin' )->firstOrFail();

        DB::table( 'cust' )->where( 'id', $cust->id )->update( [
            'activepeeringmatrix' => 1, 'peeringdb_oauth' => 1, 'isReseller' => 0,
            'lastupdatedby' => $other->id, 'updated_at' => '2026-01-02 03:04:05',
        ] );

        $before = (array)DB::table( 'cust' )->where( 'id', $cust->id )->first();

        $this->patchMember( $cust->id, [
            'activepeeringmatrix' => true, 'peeringdb_oauth' => true, 'isReseller' => false,
            'maxprefixes' => 100, 'dateleave' => null, 'shortname' => 'provupdnoop',
        ] )->assertOk()->assertJsonPath( 'changed', [] );

        $this->patchMember( $cust->id, [ 'activepeeringmatrix' => '1', 'isReseller' => 0 ] )
            ->assertOk()->assertJsonPath( 'changed', [] );

        $this->assertEquals( $before, (array)DB::table( 'cust' )->where( 'id', $cust->id )->first() );

        $this->patchMember( $cust->id, [ 'activepeeringmatrix' => false ] )
            ->assertOk()->assertJsonPath( 'changed', [ 'activepeeringmatrix' ] );

        $after = DB::table( 'cust' )->where( 'id', $cust->id )->first();

        $this->assertSame( 0, (int)$after->activepeeringmatrix );
        $this->assertNotSame( $other->id, (int)$after->lastupdatedby, 'a change is attributed to the key owner' );
        $this->assertNotSame( '2026-01-02 03:04:05', $after->updated_at );
    }

    /**
     * `activepeeringmatrix` may be NULL - a member created without it has it so - and GET shows
     * that as false. Sent back as false, as a caller which read the member would, it is no
     * change either.
     */
    public function testFalseMatchesAFlagStoredAsNull(): void
    {
        $cust = $this->createMember( 'provupdnull' );

        DB::table( 'cust' )->where( 'id', $cust->id )->update( [
            'activepeeringmatrix' => null, 'updated_at' => '2026-01-02 03:04:05',
        ] );

        $before = (array)DB::table( 'cust' )->where( 'id', $cust->id )->first();

        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->getJson( "/admin/api/v4/provisioning/member/{$cust->id}" )
            ->assertJsonPath( 'member.activepeeringmatrix', false );

        $this->patchMember( $cust->id, [ 'activepeeringmatrix' => false ] )
            ->assertOk()->assertJsonPath( 'changed', [] );

        $this->assertEquals( $before, (array)DB::table( 'cust' )->where( 'id', $cust->id )->first() );

        $this->patchMember( $cust->id, [ 'activepeeringmatrix' => true ] )
            ->assertOk()->assertJsonPath( 'changed', [ 'activepeeringmatrix' ] );

        $this->assertSame( 1, (int)$cust->fresh()->activepeeringmatrix );
    }

    public function testUnknownMemberIs404(): void
    {
        $this->patchMember( 99999999, [ 'dateleave' => '2026-11-01' ] )->assertNotFound();
    }

    public function testANonSuperuserKeyIsRefused(): void
    {
        $cust = $this->createMember( 'provupdpriv' );

        $this->patchMember( $cust->id, [ 'dateleave' => '2026-11-01' ], self::API_KEY_CUSTUSER )
            ->assertForbidden();

        $this->assertNull( $cust->fresh()->dateleave );
    }

    /**
     * A PATCH which would deactivate the API key owner's own member is refused: ApiAuthenticate
     * would refuse the key afterwards, and nothing could undo it through the API.
     */
    public function testDeactivatingTheKeyOwnersOwnMemberIsRefused(): void
    {
        $own    = Customer::findOrFail( User::where( 'username', 'travis' )->firstOrFail()->custid );
        $before = $own->fresh()->getAttributes();

        foreach( [ [ 'status' => Customer::STATUS_SUSPENDED ], [ 'dateleave' => '2020-01-01' ] ] as $change ) {
            $this->patchMember( $own->id, $change )
                ->assertStatus( 409 )
                ->assertJsonPath( 'message', fn( $m ) => str_contains( $m, 'refuses the key' ) );
        }

        $this->assertEquals( $before, $own->fresh()->getAttributes(), 'a refused PATCH must change nothing' );

        // the key still works, and a harmless change to the same member goes through
        $this->patchMember( $own->id, [ 'maxprefixes' => ( (int)$own->maxprefixes ) + 1 ] )->assertOk();
    }

    /**
     * A non-numeric id is a 404, not a number cast by MySQL, which would make
     * PATCH member/{id}abc change member {id}.
     */
    public function testANonNumericIdIsNotCastToANumber(): void
    {
        $cust   = $this->createMember( 'provupdcast' );
        $before = $cust->fresh()->getAttributes();

        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->patchJson( "/admin/api/v4/provisioning/member/{$cust->id}abc", [ 'dateleave' => '2026-11-01' ] )
            ->assertNotFound();

        $this->assertEquals( $before, $cust->fresh()->getAttributes() );
    }
}
