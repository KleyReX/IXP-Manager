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
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

use IXP\Events\User\UserCreated as UserCreatedEvent;
use IXP\Http\Requests\Api\V4\Provisioning\StoreUser;
use IXP\Models\Customer;
use IXP\Models\CustomerToUser;
use IXP\Models\User;

use Tests\TestCase;

/**
 * Assert that creating a member or a user through the provisioning API produces the same
 * database state as doing it through the web UI.
 *
 * The API controllers mirror the web controllers rather than calling them, because the web
 * ones return redirects and push flash messages. Mirroring is only safe if something checks
 * it stays true - that is this test. It posts the same payload to both entry points and
 * compares the resulting rows attribute by attribute.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class MemberContractTest extends TestCase
{
    /**
     * Attributes which are expected to differ between two separately created customers.
     *
     * @var array
     */
    private const array CUSTOMER_IGNORED = [
        'id', 'shortname', 'name', 'abbreviatedName',
        'company_registered_detail_id', 'company_billing_details_id',
        'created_at', 'updated_at',
    ];

    /**
     * Prefix used by every row this test creates, so that leftovers can be identified.
     */
    private const string PREFIX = 'provtest';

    /**
     * Remove leftovers from an earlier, aborted run.
     *
     * Without this the suite is not repeatable: a test which fails after the insert but
     * before tearDown leaves a row behind, and the next run then fails on `unique:shortname`
     * instead of on whatever actually broke - which hides the real fault.
     */
    public function setUp(): void
    {
        parent::setUp();

        $this->purgeLeftovers();
    }

    public function tearDown(): void
    {
        $this->purgeLeftovers();

        parent::tearDown();
    }

    /**
     * Remove every row this test class can create, in an order the foreign keys allow:
     * links first, then users and customers, and only then the detail records the customer
     * row points at.
     */
    private function purgeLeftovers(): void
    {
        // password reset rows are created by the welcome email and are keyed by address,
        // not by any id this test holds - without this they accumulate on every run:
        DB::table( 'password_resets' )->where( 'email', 'like', self::PREFIX . '%' )->delete();

        $custs = DB::table( 'cust' )
            ->where( 'shortname', 'like', self::PREFIX . '%' )
            ->get( [ 'id', 'company_registered_detail_id', 'company_billing_details_id' ] );

        $userIds = DB::table( 'user' )->where( 'username', 'like', self::PREFIX . '%' )->pluck( 'id' );

        if( $userIds->isNotEmpty() ) {
            DB::table( 'customer_to_users' )->whereIn( 'user_id', $userIds )->delete();
            DB::table( 'user' )->whereIn( 'id', $userIds )->delete();
        }

        if( $custs->isEmpty() ) {
            return;
        }

        DB::table( 'customer_to_users' )->whereIn( 'customer_id', $custs->pluck( 'id' ) )->delete();

        // cust.reseller refers to cust.id, and MySQL checks it row by row: a reseller deleted
        // before the member it resells fails the whole statement.
        DB::table( 'cust' )->whereIn( 'id', $custs->pluck( 'id' ) )->update( [ 'reseller' => null ] );
        DB::table( 'cust' )->whereIn( 'id', $custs->pluck( 'id' ) )->delete();

        if( ( $ids = $custs->pluck( 'company_registered_detail_id' )->filter() )->isNotEmpty() ) {
            DB::table( 'company_registration_detail' )->whereIn( 'id', $ids )->delete();
        }

        if( ( $ids = $custs->pluck( 'company_billing_details_id' )->filter() )->isNotEmpty() ) {
            DB::table( 'company_billing_detail' )->whereIn( 'id', $ids )->delete();
        }
    }

    /**
     * Base payload for creating a customer. Shortname must be unique per call. An associate
     * member gets the common fields only - the others do not apply to it.
     */
    private function customerPayload( string $shortname, int $type = Customer::TYPE_FULL ): array
    {
        $common = [
            'name'              => "Provisioning Test {$shortname}",
            'shortname'         => $shortname,
            'abbreviatedName'   => $shortname,
            'type'              => $type,
            'status'            => Customer::STATUS_NORMAL,
            'datejoin'          => '2026-01-01',
        ];

        return $type === Customer::TYPE_ASSOCIATE ? $common : array_merge( $common, [
            'autsys'            => 65550,
            'maxprefixes'       => 100,
            'maxprefixesv6'     => 100,
            'peeringemail'      => 'peering@example.com',
            'nocemail'          => 'noc@example.com',
        ] );
    }

    private function fetchCustomer( string $shortname ): ?Customer
    {
        return Customer::where( 'shortname', $shortname )->first();
    }

    /**
     * The web UI and the API must produce equivalent customer rows.
     */
    public function testCustomerCreationMatchesWebUi(): void
    {
        $this->actingAs( $this->getSuperUser() );
        $this->post( route( 'customer@store' ), $this->customerPayload( 'provtestweb' ) )
            ->assertStatus( 302 );

        $viaWeb = $this->fetchCustomer( 'provtestweb' );
        $this->assertNotNull( $viaWeb, 'the web UI did not create the customer' );

        $response = $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->post( '/admin/api/v4/provisioning/member', $this->customerPayload( 'provtestapi' ) );

        $response->assertStatus( 201 );
        $response->assertJsonPath( 'member.shortname', 'provtestapi' );
        $response->assertJsonPath( 'member.autsys', 65550 );

        $viaApi = $this->fetchCustomer( 'provtestapi' );
        $this->assertNotNull( $viaApi, 'the API did not create the customer' );

        $this->assertEquals(
            array_diff_key( $viaWeb->getAttributes(), array_flip( self::CUSTOMER_IGNORED ) ),
            array_diff_key( $viaApi->getAttributes(), array_flip( self::CUSTOMER_IGNORED ) ),
            'a member created through the API differs from one created through the web UI'
        );
    }

    /**
     * Both paths must create the two detail records the customer depends on.
     */
    public function testCustomerCreationCreatesDetailRecords(): void
    {
        $response = $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->post( '/admin/api/v4/provisioning/member', $this->customerPayload( 'provtestdet' ) );

        $response->assertStatus( 201 );

        $cust = $this->fetchCustomer( 'provtestdet' );
        $this->assertNotNull( $cust );

        $this->assertNotNull( $cust->company_registered_detail_id );
        $this->assertNotNull( $cust->company_billing_details_id );
        $this->assertNotNull( $cust->companyRegisteredDetail );
        $this->assertNotNull( $cust->companyBillingDetail );
        $this->assertSame( $cust->name, $cust->companyRegisteredDetail->registeredName );

    }

    /**
     * An invalid payload must come back as 422 JSON.
     *
     * This is what the ForceJsonResponse middleware buys us: without it a ValidationException
     * on a route outside the `web` group renders as a 302 redirect, which a machine caller
     * would read as anything but a validation failure.
     */
    public function testInvalidPayloadReturnsJsonValidationError(): void
    {
        $response = $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->post( '/admin/api/v4/provisioning/member', [ 'name' => 'missing everything else' ] );

        $response->assertStatus( 422 );
        $response->assertJsonStructure( [ 'message', 'errors' ] );
        $response->assertJsonValidationErrors( [ 'shortname', 'type', 'status', 'datejoin', 'abbreviatedName' ] );
    }

    /**
     * The join and leave dates are taken as Y-m-d only. Laravel's `date` rule also passes
     * "24.11.2026" or "11/24/2026", and MySQL - which IXP Manager runs without strict mode -
     * stores a date it cannot read as 0000-00-00 instead of refusing it.
     */
    public function testDatesMustBeYmd(): void
    {
        foreach( [ '24.11.2026', '11/24/2026', '1 November 2026', '2026-11-24T23:30:00-05:00', '2026-11-24 00:00:00', '2026-02-30', 20261124 ] as $i => $date ) {
            foreach( [ 'datejoin' => 'j', 'dateleave' => 'l' ] as $field => $suffix ) {
                $shortname = "provtestdate{$i}{$suffix}";

                $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
                    ->postJson( '/admin/api/v4/provisioning/member', array_merge( $this->customerPayload( $shortname ), [ $field => $date ] ) )
                    ->assertStatus( 422 )
                    ->assertJsonValidationErrors( [ $field ] );

                $this->assertNull( $this->fetchCustomer( $shortname ), "{$field} {$date} created a member" );
            }
        }

        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->postJson( '/admin/api/v4/provisioning/member', array_merge( $this->customerPayload( 'provtestdateok' ),
                [ 'datejoin' => '2026-11-24', 'dateleave' => '2027-01-31' ] ) )
            ->assertStatus( 201 );

        $row = DB::table( 'cust' )->where( 'shortname', 'provtestdateok' )->first();

        $this->assertSame( '2026-11-24', $row->datejoin );
        $this->assertSame( '2027-01-31', $row->dateleave );
    }

    /**
     * The reseller must be a member with isReseller set, and is set only together with
     * isResold - for every type of member. An associate member has no rule for `reseller` in
     * the web rules, and an unknown id there ended on the foreign key with a 500.
     */
    public function testTheResellerIsChecked(): void
    {
        $key = fn() => $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER );

        $key()->post( '/admin/api/v4/provisioning/member', array_merge( $this->customerPayload( 'provtestrslr' ), [ 'isReseller' => 1 ] ) )
            ->assertStatus( 201 );
        $key()->post( '/admin/api/v4/provisioning/member', $this->customerPayload( 'provtestnorslr' ) )
            ->assertStatus( 201 );

        $reseller    = $this->fetchCustomer( 'provtestrslr' );
        $notReseller = $this->fetchCustomer( 'provtestnorslr' );
        $details     = DB::table( 'company_billing_detail' )->count();

        $refused = [
            'a member which is no reseller'     => [ 'isResold' => true, 'reseller' => $notReseller->id ],
            'no isResold'                       => [ 'reseller' => $reseller->id ],
            'isResold false'                    => [ 'isResold' => false, 'reseller' => $reseller->id ],
            'associate, unknown id'             => [ 'type' => Customer::TYPE_ASSOCIATE, 'isResold' => true, 'reseller' => 99999999 ],
            'associate, not a number'           => [ 'type' => Customer::TYPE_ASSOCIATE, 'isResold' => true, 'reseller' => 'abc' ],
            'associate, a number and more'      => [ 'type' => Customer::TYPE_ASSOCIATE, 'isResold' => true, 'reseller' => "{$reseller->id}abc" ],
            'associate, no reseller'            => [ 'type' => Customer::TYPE_ASSOCIATE, 'isResold' => true ],
            'associate, no isResold'            => [ 'type' => Customer::TYPE_ASSOCIATE, 'reseller' => $reseller->id ],
        ];

        foreach( $refused as $case => $fields ) {
            $key()->postJson( '/admin/api/v4/provisioning/member', array_merge( $this->customerPayload( 'provtestrsld', $fields[ 'type' ] ?? Customer::TYPE_FULL ), $fields ) )
                ->assertStatus( 422 )
                ->assertJsonValidationErrors( [ 'reseller' ] );

            $this->assertNull( $this->fetchCustomer( 'provtestrsld' ), "created with {$case}" );
        }

        $this->assertSame( $details, DB::table( 'company_billing_detail' )->count(), 'a refused member left a detail record behind' );

        foreach( [ Customer::TYPE_FULL => 'provtestrsldf', Customer::TYPE_ASSOCIATE => 'provtestrslda' ] as $type => $shortname ) {
            $key()->postJson( '/admin/api/v4/provisioning/member', array_merge( $this->customerPayload( $shortname, $type ),
                [ 'type' => $type, 'isResold' => true, 'reseller' => $reseller->id ] ) )
                ->assertStatus( 201 )
                ->assertJsonPath( 'member.reseller', $reseller->id );
        }
    }

    /**
     * The web rules for an associate member cover the common fields only, and validated()
     * dropped the AS number, the peering and the NOC fields of one without a word. Sent with a
     * value, they are refused now; null or empty is no value and is accepted.
     */
    public function testFieldsWhichDoNotApplyToAnAssociateAreRefused(): void
    {
        $key = fn() => $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER );

        foreach( [ 'autsys' => 65550, 'nocemail' => 'noc@example.com', 'peeringpolicy' => 'open', 'nochours' => '24x7', 'maxprefixes' => 0 ] as $field => $value ) {
            $key()->postJson( '/admin/api/v4/provisioning/member', array_merge(
                $this->customerPayload( 'provtestassoc', Customer::TYPE_ASSOCIATE ), [ $field => $value ] ) )
                ->assertStatus( 422 )
                ->assertJsonValidationErrors( [ $field ] )
                ->assertJsonPath( "errors.{$field}.0", fn( string $m ) => str_contains( $m, 'does not apply to an associate member' ) );

            $this->assertNull( $this->fetchCustomer( 'provtestassoc' ) );
        }

        $key()->postJson( '/admin/api/v4/provisioning/member', array_merge(
            $this->customerPayload( 'provtestassoc', Customer::TYPE_ASSOCIATE ), [ 'autsys' => null, 'nocemail' => '', 'corpwww' => 'https://www.example.com' ] ) )
            ->assertStatus( 201 )
            ->assertJsonPath( 'member.autsys', null )
            ->assertJsonPath( 'member.corpwww', 'https://www.example.com' );
    }

    /**
     * A duplicate shortname must be rejected, not silently create a second member.
     */
    public function testDuplicateShortnameIsRejected(): void
    {
        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->post( '/admin/api/v4/provisioning/member', $this->customerPayload( 'provtestdup' ) )
            ->assertStatus( 201 );

        $cust = $this->fetchCustomer( 'provtestdup' );

        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->post( '/admin/api/v4/provisioning/member', $this->customerPayload( 'provtestdup' ) )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'shortname' ] );

        $this->assertEquals( 1, Customer::where( 'shortname', 'provtestdup' )->count() );
    }

    /**
     * Two requests for the same new shortname both pass the uniqueness rule, which cannot see a
     * member the other has not committed yet, and the unique index refuses whichever writes
     * second. That is a race lost to another request - a 409 - and nothing is created, the
     * detail records included. The other request's member is written here just before this
     * one's, in the same transaction, so it is rolled back with it.
     *
     * The other request may have been an earlier attempt of this one, so the answer sends the
     * caller to look for the member before choosing another shortname.
     *
     * Regression test: the index's exception reached the exception handler, and the answer was a
     * 500.
     */
    public function testAShortnameTakenWhileTheMemberIsBeingCreatedIs409(): void
    {
        $details = fn() => [ DB::table( 'company_billing_detail' )->count(), DB::table( 'company_registration_detail' )->count() ];
        $before  = $details();

        Customer::creating( fn( Customer $c ) => DB::table( 'cust' )->insert( [
            'shortname' => $c->shortname, 'name' => 'Provisioning Test Other Request', 'created_at' => now(),
        ] ) );

        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->postJson( '/admin/api/v4/provisioning/member', $this->customerPayload( 'provtestshortrace' ) )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'Another request created a member with this shortname' )
                && str_contains( $m, 'Nothing was created' ) && str_contains( $m, 'GET /member?shortname=' ) );

        $this->assertNull( $this->fetchCustomer( 'provtestshortrace' ) );
        $this->assertSame( $before, $details() );
    }

    /**
     * Creating a user must persist the user, the customer link and fire the event which
     * sends the welcome email, unless the caller asked for none (see WelcomeEmailTest).
     */
    public function testUserCreationPersistsAndSendsWelcome(): void
    {
        Event::fake( [ UserCreatedEvent::class ] );

        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->post( '/admin/api/v4/provisioning/member', $this->customerPayload( 'provtestusr' ) )
            ->assertStatus( 201 );

        $cust = $this->fetchCustomer( 'provtestusr' );

        $response = $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->post( "/admin/api/v4/provisioning/member/{$cust->id}/user", [
                'name'      => 'Provisioning Test User',
                'username'  => 'provtestuser',
                'email'     => 'provtestuser@example.com',
                'privs'     => User::AUTH_CUSTUSER,
            ] );

        $response->assertStatus( 201 );
        $response->assertJsonPath( 'user.username', 'provtestuser' );
        $response->assertJsonPath( 'user.custid', $cust->id );
        $response->assertJsonPath( 'user.enabled', true );

        $user = User::where( 'username', 'provtestuser' )->first();
        $this->assertNotNull( $user );

        $this->assertSame( $cust->id, $user->custid );
        $this->assertSame( 0, (int)$user->disabled );

        $c2u = CustomerToUser::where( 'user_id', $user->id )->first();
        $this->assertNotNull( $c2u, 'the customer-to-user link was not created' );
        $this->assertSame( User::AUTH_CUSTUSER, (int)$c2u->privs );

        Event::assertDispatched( UserCreatedEvent::class );
    }

    /**
     * The password a user is created with is a placeholder nobody knows, made as the web makes
     * it: UserController@store takes Str::password(32).
     *
     * Regression test: the API made it with Str::random(16), which the web no longer uses - so a
     * predictable Str::random() made a predictable password here, and only here.
     */
    public function testThePlaceholderPasswordIsMadeAsTheWebMakesIt(): void
    {
        Event::fake( [ UserCreatedEvent::class ] );

        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->post( '/admin/api/v4/provisioning/member', $this->customerPayload( 'provtestpwd' ) )
            ->assertStatus( 201 );

        $cust = $this->fetchCustomer( 'provtestpwd' );

        Str::createRandomStringsUsing( fn( int $length ) => str_repeat( 'a', $length ) );

        try {
            $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
                ->post( "/admin/api/v4/provisioning/member/{$cust->id}/user", [
                    'name'      => 'Provisioning Test User',
                    'username'  => 'provtestpwd',
                    'email'     => 'provtestpwd@example.com',
                    'privs'     => User::AUTH_CUSTUSER,
                ] )
                ->assertStatus( 201 );
        } finally {
            Str::createRandomStringsNormally();
        }

        $hash = User::where( 'username', 'provtestpwd' )->value( 'password' );

        $this->assertNotSame( 'unknown', Hash::info( $hash )[ 'algoName' ] );
        $this->assertFalse( Hash::check( str_repeat( 'a', 16 ), $hash ) );
        $this->assertFalse( Hash::check( '', $hash ) );
    }

    /**
     * The customer is taken from the route, so a body which disagrees must not win.
     */
    public function testUserCreationIgnoresCustidInBody(): void
    {
        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->post( '/admin/api/v4/provisioning/member', $this->customerPayload( 'provtestrte' ) )
            ->assertStatus( 201 );

        $cust = $this->fetchCustomer( 'provtestrte' );

        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->post( "/admin/api/v4/provisioning/member/{$cust->id}/user", [
                'name'      => 'Route Wins',
                'username'  => 'provtestroute',
                'email'     => 'provtestroute@example.com',
                'privs'     => User::AUTH_CUSTUSER,
                'custid'    => 99999,
            ] )
            ->assertStatus( 201 );

        $user = User::where( 'username', 'provtestroute' )->first();
        $this->assertNotNull( $user );

        $this->assertSame( $cust->id, $user->custid, 'the body overrode the customer from the route' );

        $c2u = CustomerToUser::where( 'user_id', $user->id )->first();

        $this->assertNotNull( $c2u, 'the customer-to-user link was not created' );
        $this->assertSame( $cust->id, (int)$c2u->customer_id, 'the body overrode the customer on the c2u link' );
    }

    /**
     * An `id` in the body must not be able to steer the username uniqueness rule.
     *
     * The inherited rule exempts `$this->id` from the unique check so an edit can keep its own
     * username. This endpoint only creates, so an id here could only exempt somebody else's -
     * turning a 422 into a database-level failure.
     */
    public function testUserCreationIgnoresIdInBody(): void
    {
        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->post( '/admin/api/v4/provisioning/member', $this->customerPayload( 'provtestuid' ) )
            ->assertStatus( 201 );

        $cust     = $this->fetchCustomer( 'provtestuid' );
        $existing = User::firstOrFail();

        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->post( "/admin/api/v4/provisioning/member/{$cust->id}/user", [
                'name'      => 'Duplicate Attempt',
                'username'  => $existing->username,
                'email'     => 'provtestuid@example.com',
                'privs'     => User::AUTH_CUSTUSER,
                'id'        => $existing->id,
            ] )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'username' ] );
    }

    /**
     * Two requests for the same new username both pass the uniqueness rule, which cannot see a
     * user the other has not committed yet, and the unique index refuses whichever writes
     * second. That is a race lost to another request - a 409 - and nothing is created: no user,
     * no link, no mail. Here the other request's user is written between validation and write.
     *
     * Regression test: the index's exception reached the exception handler, and the answer was a
     * 500.
     */
    public function testAUsernameTakenWhileTheUserIsBeingCreatedIs409(): void
    {
        Mail::fake();

        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->post( '/admin/api/v4/provisioning/member', $this->customerPayload( 'provtestrace' ) )
            ->assertStatus( 201 );

        $cust = $this->fetchCustomer( 'provtestrace' );

        $this->app->afterResolving( StoreUser::class, function() {
            $other = new User;
            $other->name     = 'Provisioning Test Other Request';
            $other->username = 'provtestrace';
            $other->email    = 'provtestrace-other@example.com';
            $other->password = Hash::make( Str::password( 32 ) );
            $other->save();
        } );

        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->postJson( "/admin/api/v4/provisioning/member/{$cust->id}/user", [
                'name'      => 'Provisioning Test User',
                'username'  => 'provtestrace',
                'email'     => 'provtestrace@example.com',
                'privs'     => User::AUTH_CUSTUSER,
            ] )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'Another request took this username' )
                && str_contains( $m, 'Nothing was created' ) )
            ->assertJsonMissingPath( 'user_ids' );

        $this->assertSame( [ 'provtestrace-other@example.com' ],
            User::where( 'username', 'provtestrace' )->pluck( 'email' )->all() );
        $this->assertFalse( CustomerToUser::where( 'customer_id', $cust->id )->exists() );

        Mail::assertNothingSent();
    }

    /**
     * Reading a member back must work and must not leak unrelated columns.
     *
     * `creator` used to serve as the example of an unlisted column; it is part of the
     * representation now (see MemberPresenterTest), so the internal foreign keys and the
     * unmanaged legacy fax column stand in for it.
     */
    public function testShowMember(): void
    {
        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->post( '/admin/api/v4/provisioning/member', $this->customerPayload( 'provtestshw' ) )
            ->assertStatus( 201 );

        $cust = $this->fetchCustomer( 'provtestshw' );

        $response = $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->get( "/admin/api/v4/provisioning/member/{$cust->id}" );

        $response->assertStatus( 200 );
        $response->assertJsonPath( 'member.id', $cust->id );
        $response->assertJsonPath( 'member.shortname', 'provtestshw' );
        $response->assertJsonMissingPath( 'member.company_billing_details_id' );
        $response->assertJsonMissingPath( 'member.company_registered_detail_id' );
        $response->assertJsonMissingPath( 'member.nocfax' );
    }

    /**
     * An unknown member must be a clean 404, not a crash.
     */
    public function testShowUnknownMemberIs404(): void
    {
        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->get( '/admin/api/v4/provisioning/member/99999999' )
            ->assertStatus( 404 );
    }

    /**
     * The same as a JSON body. StoreUser removed the id from $this->request only, which a JSON
     * body never reaches - so a JSON request kept it, exempted the existing username from the
     * unique rule and ended on the database constraint with a 500.
     */
    public function testUserCreationIgnoresIdInAJsonBody(): void
    {
        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->post( '/admin/api/v4/provisioning/member', $this->customerPayload( 'provtestjid' ) )
            ->assertStatus( 201 );

        $cust     = $this->fetchCustomer( 'provtestjid' );
        $existing = User::firstOrFail();

        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->postJson( "/admin/api/v4/provisioning/member/{$cust->id}/user", [
                'name'      => 'Duplicate Attempt',
                'username'  => $existing->username,
                'email'     => 'provtestjid@example.com',
                'privs'     => User::AUTH_CUSTUSER,
                'id'        => $existing->id,
            ] )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'username' ] );
    }
}
