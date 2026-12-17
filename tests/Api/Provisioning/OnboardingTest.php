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

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

use IXP\Events\User\UserCreated as UserCreatedEvent;
use IXP\Http\Middleware\Provisioning\ShortCircuitKnownReference;
use IXP\Http\Requests\Api\V4\Provisioning\StoreOnboarding;
use IXP\Mail\User\UserAddedToCustomer as UserAddedToCustomerMailable;
use IXP\Mail\User\UserCreated as UserCreatedMailable;
use IXP\Models\CustomerToUser;
use IXP\Models\Customer;
use IXP\Models\IPv4Address;
use IXP\Models\PhysicalInterface;
use IXP\Models\ProvisioningReference;
use IXP\Models\SwitchPort;
use IXP\Models\User;
use IXP\Models\VirtualInterface;
use IXP\Models\Vlan;
use IXP\Models\VlanInterface;

use PHPUnit\Framework\Attributes\DataProvider;

use Tests\Api\Provisioning\Concerns\BreaksTheMailServer;
use Tests\TestCase;

/**
 * Test the composite onboarding endpoint.
 *
 * The assertions that matter here are about atomicity and repeat calls: a partial failure must
 * leave nothing behind, and a retry must not create a second member.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class OnboardingTest extends TestCase
{
    use BreaksTheMailServer;

    private const string PREFIX = 'onbtest';

    /**
     * Whether recordBeforeTheTransaction() has recorded its reference.
     */
    private bool $recorded = false;

    /**
     * The inserts into `cust` since recordBeforeTheTransaction().
     */
    private int $custInserts = 0;

    public function setUp(): void
    {
        parent::setUp();
        $this->purge();
    }

    public function tearDown(): void
    {
        $this->purge();
        parent::tearDown();
    }

    private function purge(): void
    {
        // password reset rows are created by the welcome email and are keyed by address,
        // not by any id this test holds - without this they accumulate on every run:
        DB::table( 'password_resets' )->where( 'email', 'like', self::PREFIX . '%' )->delete();

        DB::table( 'provisioning_references' )->where( 'reference', 'like', self::PREFIX . '%' )->delete();
        DB::table( 'provisioning_references' )->where( 'reference', '0' )->delete();

        $custIds = DB::table( 'cust' )->where( 'shortname', 'like', self::PREFIX . '%' )->pluck( 'id' );
        $userIds = DB::table( 'user' )->where( 'username', 'like', self::PREFIX . '%' )->pluck( 'id' );

        if( $userIds->isNotEmpty() ) {
            DB::table( 'customer_to_users' )->whereIn( 'user_id', $userIds )->delete();
            DB::table( 'user' )->whereIn( 'id', $userIds )->delete();
        }

        if( $custIds->isEmpty() ) {
            return;
        }

        $viIds = DB::table( 'virtualinterface' )->whereIn( 'custid', $custIds )->pluck( 'id' );

        if( $viIds->isNotEmpty() ) {
            $vliIds = DB::table( 'vlaninterface' )->whereIn( 'virtualinterfaceid', $viIds )->pluck( 'id' );

            if( $vliIds->isNotEmpty() ) {
                DB::table( 'l2address' )->whereIn( 'vlan_interface_id', $vliIds )->delete();
            }

            $spIds = DB::table( 'physicalinterface' )->whereIn( 'virtualinterfaceid', $viIds )
                ->whereNotNull( 'switchportid' )->pluck( 'switchportid' );

            DB::table( 'vlaninterface' )->whereIn( 'virtualinterfaceid', $viIds )->delete();
            DB::table( 'physicalinterface' )->whereIn( 'virtualinterfaceid', $viIds )->delete();
            DB::table( 'macaddress' )->whereIn( 'virtualinterfaceid', $viIds )->delete();
            DB::table( 'virtualinterface' )->whereIn( 'id', $viIds )->delete();

            if( $spIds->isNotEmpty() ) {
                DB::table( 'switchport' )->whereIn( 'id', $spIds )->update( [ 'type' => SwitchPort::TYPE_UNSET ] );
            }
        }

        $details = DB::table( 'cust' )->whereIn( 'id', $custIds )
            ->get( [ 'company_registered_detail_id', 'company_billing_details_id' ] );

        DB::table( 'customer_to_users' )->whereIn( 'customer_id', $custIds )->delete();
        DB::table( 'cust' )->whereIn( 'id', $custIds )->delete();

        if( ( $ids = $details->pluck( 'company_registered_detail_id' )->filter() )->isNotEmpty() ) {
            DB::table( 'company_registration_detail' )->whereIn( 'id', $ids )->delete();
        }

        if( ( $ids = $details->pluck( 'company_billing_details_id' )->filter() )->isNotEmpty() ) {
            DB::table( 'company_billing_detail' )->whereIn( 'id', $ids )->delete();
        }
    }

    private function key(): static
    {
        return $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER );
    }

    private function vlan(): Vlan
    {
        return Vlan::findOrFail( IPv4Address::whereDoesntHave( 'vlanInterface' )->value( 'vlanid' ) );
    }

    private function freePort(): SwitchPort
    {
        return SwitchPort::whereIn( 'type', [ SwitchPort::TYPE_UNSET, SwitchPort::TYPE_PEERING ] )
            ->whereDoesntHave( 'physicalInterface' )
            ->whereHas( 'switcher', fn( $q ) => $q->where( 'active', true ) )
            ->firstOrFail();
    }

    private function order( string $suffix, array $overrides = [] ): array
    {
        $vlan = $this->vlan();
        $sp   = $this->freePort();

        return array_replace_recursive( [
            'reference'  => self::PREFIX . '-' . $suffix,
            'member'     => [
                'name'              => "Onboarding Test {$suffix}",
                'shortname'         => self::PREFIX . $suffix,
                'abbreviatedName'   => self::PREFIX . $suffix,
                'type'              => Customer::TYPE_FULL,
                'status'            => Customer::STATUS_NORMAL,
                'datejoin'          => '2026-01-01',
                'autsys'            => 65552,
            ],
            'user'       => [
                'name'      => 'Onboarding Test User',
                'username'  => self::PREFIX . $suffix . 'user',
                'email'     => self::PREFIX . $suffix . '@example.com',
                'privs'     => User::AUTH_CUSTUSER,
            ],
            'connection' => [
                'vlanid'        => $vlan->id,
                'switch'        => $sp->switchid,
                'switchportid'  => $sp->id,
                'speed'         => 10000,
                'ipv4enabled'   => true,
                'ipv4address'   => 'auto',
                'ipv4hostname'  => 'onbtest.example.com',
                'ipv6enabled'   => false,
                'rsclient'      => true,
                'irrdbfilter'   => true,
            ],
        ], $overrides );
    }

    public function testFullOrderCreatesEverything(): void
    {
        Event::fake( [ UserCreatedEvent::class ] );

        $response = $this->key()->post( '/admin/api/v4/provisioning/onboarding', $this->order( 'a' ) );

        $response->assertStatus( 201 );
        $response->assertJsonPath( 'created', true );

        $cust = Customer::where( 'shortname', self::PREFIX . 'a' )->first();
        $this->assertNotNull( $cust );

        $this->assertNotNull( User::where( 'username', self::PREFIX . 'auser' )->first() );
        $this->assertNotNull( VirtualInterface::where( 'custid', $cust->id )->first() );

        Event::assertDispatched( UserCreatedEvent::class );
    }

    /**
     * The user's placeholder password is made as UserController@store and POST
     * member/{cust}/user make it, with Str::password(32).
     *
     * Regression test: it was made with Str::random(16).
     */
    public function testTheUsersPlaceholderPasswordIsMadeAsTheWebMakesIt(): void
    {
        Event::fake( [ UserCreatedEvent::class ] );

        $order = $this->order( 'pwd' );
        unset( $order[ 'connection' ] );

        Str::createRandomStringsUsing( fn( int $length ) => str_repeat( 'a', $length ) );

        try {
            $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order )->assertStatus( 201 );
        } finally {
            Str::createRandomStringsNormally();
        }

        $hash = User::where( 'username', self::PREFIX . 'pwduser' )->value( 'password' );

        $this->assertNotSame( 'unknown', Hash::info( $hash )[ 'algoName' ] );
        $this->assertFalse( Hash::check( str_repeat( 'a', 16 ), $hash ) );
        $this->assertFalse( Hash::check( '', $hash ) );
    }

    /**
     * Member only: user and connection are optional.
     */
    public function testMemberOnlyOrder(): void
    {
        $order = $this->order( 'b' );
        unset( $order[ 'user' ], $order[ 'connection' ] );

        $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order )->assertStatus( 201 );

        $cust = Customer::where( 'shortname', self::PREFIX . 'b' )->first();

        $this->assertNotNull( $cust );
        $this->assertSame( 0, VirtualInterface::where( 'custid', $cust->id )->count() );
    }

    /**
     * A section sent as null is a section left out, as the specification allows - a generated
     * client may serialise an unset optional field that way.
     *
     * Regression test: a null section was validated with the rules of the section, as if it
     * were an empty one, and the order was refused with a 422.
     */
    public function testNullSectionsAreLeftOut(): void
    {
        $order = $this->order( 'null', [ 'user' => null, 'connection' => null ] );

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 201 )
            ->assertJsonPath( 'user', null )
            ->assertJsonPath( 'connection', null );

        $cust = Customer::where( 'shortname', self::PREFIX . 'null' )->first();

        $this->assertNotNull( $cust );
        $this->assertNull( User::where( 'username', self::PREFIX . 'nulluser' )->first() );
        $this->assertSame( 0, VirtualInterface::where( 'custid', $cust->id )->count() );

        // and the null sections are the same order as the sections left out:
        unset( $order[ 'user' ], $order[ 'connection' ] );

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 200 )
            ->assertJsonPath( 'member.id', $cust->id );
    }

    /**
     * The same reference twice must return the first result, not create a second member.
     */
    public function testRepeatedReferenceIsIdempotent(): void
    {
        $order = $this->order( 'c' );

        $first = $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order );
        $first->assertStatus( 201 )->assertJsonPath( 'created', true );

        $id = $first->json( 'member.id' );

        $second = $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order );
        $second->assertStatus( 200 )
            ->assertJsonPath( 'created', false )
            ->assertJsonPath( 'member.id', $id );

        $this->assertSame( 1, Customer::where( 'shortname', self::PREFIX . 'c' )->count() );
    }

    /**
     * A repeat is recognised whatever the caller's serialiser varies: the order of the keys,
     * numbers as strings, booleans as 1 and 0, a null value for a key left out.
     */
    public function testARepeatIsRecognisedWhateverTheSerialisation(): void
    {
        $order = $this->order( 'n' );

        $first = $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order );
        $first->assertStatus( 201 );

        $repeat = $this->reshape( $order );
        $repeat[ 'member' ][ 'peeringmacro' ] = null;

        $this->assertNotSame( json_encode( $order ), json_encode( $repeat ) );

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $repeat )
            ->assertStatus( 200 )
            ->assertJsonPath( 'created', false )
            ->assertJsonPath( 'member.id', $first->json( 'member.id' ) )
            ->assertJsonPath( 'user.id', $first->json( 'user.id' ) )
            ->assertJsonPath( 'connection.id', $first->json( 'connection.id' ) );
    }

    /**
     * An order is sent as JSON or as a form; its fingerprint is taken from the body either way.
     *
     * @return array<string,array{string}>
     */
    public static function encodings(): array
    {
        return [
            'json' => [ 'postJson' ],
            'form' => [ 'post' ],
        ];
    }

    /**
     * The body is the order. A query parameter which a client or a proxy adds to each attempt -
     * a cache buster, a trace id - does not make a repeat another order: not for the middleware,
     * and not for the controller's check, which answers a repeat that raced its first call.
     */
    #[DataProvider( 'encodings' )]
    public function testTheQueryStringIsNoPartOfTheOrder( string $post ): void
    {
        $order = $this->order( 'query' );
        unset( $order[ 'user' ], $order[ 'connection' ] );

        $first = $this->key()->{$post}( '/admin/api/v4/provisioning/onboarding?attempt=1', $order )->assertStatus( 201 );

        $this->key()->{$post}( '/admin/api/v4/provisioning/onboarding?attempt=2&trace=4f1c', $order )
            ->assertStatus( 200 )
            ->assertJsonPath( 'created', false )
            ->assertJsonPath( 'member.id', $first->json( 'member.id' ) );

        $raced = $this->order( 'queryraced' );
        unset( $raced[ 'user' ], $raced[ 'connection' ] );

        $this->recordBeforeTheTransaction( $raced[ 'reference' ], $first->json( 'member.id' ), $raced );

        $this->key()->{$post}( '/admin/api/v4/provisioning/onboarding?attempt=2', $raced )
            ->assertStatus( 200 )
            ->assertJsonPath( 'created', false )
            ->assertJsonPath( 'member.id', $first->json( 'member.id' ) );

        $this->assertRaced( 'queryraced' );
    }

    /**
     * A known reference sent with a different order is refused, not answered with the member of
     * the order which recorded it.
     *
     * Regression test: the payload of a repeat was not compared, so an ordering system which
     * reused an order number - after a counter reset, from a test system - was told another
     * order's member was its own, and nothing was created. Refused by the middleware and, for
     * the window between two simultaneous requests, by the controller.
     */
    #[DataProvider( 'encodings' )]
    public function testAKnownReferenceWithADifferentOrderIsRefused( string $post ): void
    {
        $order = $this->order( 'o' );
        unset( $order[ 'user' ], $order[ 'connection' ] );

        $this->key()->{$post}( '/admin/api/v4/provisioning/onboarding', $order )->assertStatus( 201 );

        $other = $this->order( 'otwo', [ 'reference' => $order[ 'reference' ] ] );
        unset( $other[ 'user' ], $other[ 'connection' ] );

        $this->key()->{$post}( '/admin/api/v4/provisioning/onboarding', $other )
            ->assertStatus( 409 )
            ->assertJsonPath( 'reason', 'reference_conflict' )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'different order' ) );

        $this->withoutMiddleware( ShortCircuitKnownReference::class );

        $this->key()->{$post}( '/admin/api/v4/provisioning/onboarding', $other )
            ->assertStatus( 409 )
            ->assertJsonPath( 'reason', 'reference_conflict' )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'different order' ) );

        $this->assertNull( Customer::where( 'shortname', self::PREFIX . 'otwo' )->first() );
    }

    /**
     * A section of the order which the body leaves out is read from the query string, and is
     * then as much a part of the order as one in the body. The same body under a known
     * reference with a connection in the query string is another order - not a repeat, to be
     * told that the first call's member, which has no connection, is its result. Refused by
     * the middleware, and from the controller's catch for a reference recorded meanwhile.
     */
    public function testASectionInTheQueryStringIsPartOfTheOrder(): void
    {
        $order      = $this->order( 'qsection' );
        $connection = '?' . http_build_query( [ 'connection' => $order[ 'connection' ] ] );
        unset( $order[ 'user' ], $order[ 'connection' ] );

        $id = $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )->assertStatus( 201 )->json( 'member.id' );

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding' . $connection, $order )
            ->assertStatus( 409 )
            ->assertJsonPath( 'reason', 'reference_conflict' )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'different order' ) );

        $this->assertSame( 0, VirtualInterface::where( 'custid', $id )->count() );

        $raced = $this->order( 'qsectionraced' );
        unset( $raced[ 'user' ], $raced[ 'connection' ] );

        $this->recordBeforeTheTransaction( $raced[ 'reference' ], $id, $raced );

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding' . $connection, $raced )
            ->assertStatus( 409 )
            ->assertJsonPath( 'reason', 'reference_conflict' )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'different order' ) );

        $this->assertRaced( 'qsectionraced' );
        $this->assertSame( 0, VirtualInterface::where( 'custid', $id )->count() );
    }

    /**
     * A known reference is answered only for the user whose key recorded it.
     */
    public function testAKnownReferenceOfAnotherUserIsRefused(): void
    {
        $order = $this->order( 'p' );
        unset( $order[ 'user' ], $order[ 'connection' ] );

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )->assertStatus( 201 );

        DB::table( 'provisioning_references' )->where( 'reference', $order[ 'reference' ] )
            ->update( [ 'created_by' => $this->getCustAdminUser()->id ] );

        $before = [ DB::table( 'cust' )->count(), DB::table( 'provisioning_references' )->count() ];

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 409 )
            ->assertJsonPath( 'reason', 'reference_conflict' )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'another user' ) );

        $this->assertSame( $before, [ DB::table( 'cust' )->count(), DB::table( 'provisioning_references' )->count() ] );
    }

    /**
     * A reference recorded before fingerprints were kept is still answered - compared by user
     * only, as there is nothing to compare the order with.
     */
    public function testAReferenceWithoutFingerprintIsStillReplayed(): void
    {
        $order = $this->order( 'q' );
        unset( $order[ 'user' ], $order[ 'connection' ] );

        $first = $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order );
        $first->assertStatus( 201 );

        $this->assertNotNull( DB::table( 'provisioning_references' )->where( 'reference', $order[ 'reference' ] )->value( 'request_hash' ) );

        DB::table( 'provisioning_references' )->where( 'reference', $order[ 'reference' ] )
            ->update( [ 'request_hash' => null ] );

        $order[ 'member' ][ 'name' ] = 'Onboarding Test q, renamed';

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 200 )
            ->assertJsonPath( 'created', false )
            ->assertJsonPath( 'member.id', $first->json( 'member.id' ) );
    }

    /**
     * The same order as another serialiser might send it: keys in reverse order, integers as
     * strings, booleans as 1 and 0.
     *
     * @param  array  $data
     *
     * @return array
     */
    private function reshape( array $data ): array
    {
        $out = [];

        foreach( array_reverse( $data, true ) as $key => $value ) {
            $out[ $key ] = match( true ) {
                is_array( $value ) => $this->reshape( $value ),
                is_bool( $value )  => $value ? 1 : 0,
                is_int( $value )   => (string)$value,
                default            => $value,
            };
        }

        return $out;
    }

    /**
     * "0" is a reference like any other: it is recorded, and a repeat is answered from it.
     *
     * Regression test: the controller tested the reference for truthiness, and "0" is false in
     * PHP - nothing was recorded, the 201 still echoed the reference, and the retry ended on a
     * 422 for the shortname the first call had taken.
     */
    public function testReferenceZeroIsAReference(): void
    {
        $order = $this->order( 'zero', [ 'reference' => '0' ] );
        unset( $order[ 'user' ], $order[ 'connection' ] );

        $first = $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order );
        $first->assertStatus( 201 )->assertJsonPath( 'reference', '0' );

        $this->assertSame( 1, DB::table( 'provisioning_references' )->where( 'reference', '0' )->count() );

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 200 )
            ->assertJsonPath( 'created', false )
            ->assertJsonPath( 'reference', '0' )
            ->assertJsonPath( 'member.id', $first->json( 'member.id' ) );
    }

    /**
     * References are compared exactly: two which differ only in case or in accents are two
     * orders.
     *
     * Regression test: the column had the connection's case- and accent-insensitive collation,
     * so the second of these orders was answered with the member of the first, and nothing was
     * created for it.
     */
    public function testReferencesDifferingInCaseOrAccentsAreDifferentOrders(): void
    {
        $ids = [];

        foreach( [ 'lower' => 'onbtest-case-a', 'upper' => 'onbtest-CASE-A', 'accent' => 'onbtest-cäse-a' ] as $suffix => $reference ) {
            $order = $this->order( $suffix, [ 'reference' => $reference ] );
            unset( $order[ 'user' ], $order[ 'connection' ] );

            $ids[] = $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
                ->assertStatus( 201 )
                ->assertJsonPath( 'reference', $reference )
                ->json( 'member.id' );
        }

        $this->assertCount( 3, array_unique( $ids ) );
    }

    /**
     * A replay reports the user and the connection the first call created, not only the member.
     *
     * The case references exist for is a caller which timed out and never saw the first
     * response. The replay is the quickest way to the user it created: GET member/{cust}/user
     * lists all of a member's users, but not which of them the order created. What the first
     * call reported about its mail and warned about is not kept, and a replay does not pretend
     * otherwise: it carries neither.
     */
    public function testRepeatedReferenceReplaysUserAndConnection(): void
    {
        Event::fake( [ UserCreatedEvent::class ] );

        $order = $this->order( 'r' );

        $first = $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order );
        $first->assertStatus( 201 );

        $this->assertNotNull( $first->json( 'user.id' ) );
        $this->assertNotNull( $first->json( 'connection.id' ) );

        $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 200 )
            ->assertJsonPath( 'created', false )
            ->assertJsonPath( 'member.id', $first->json( 'member.id' ) )
            ->assertJsonPath( 'user.id', $first->json( 'user.id' ) )
            ->assertJsonPath( 'user.username', $first->json( 'user.username' ) )
            ->assertJsonPath( 'connection.id', $first->json( 'connection.id' ) )
            ->assertJsonMissingPath( 'welcome_email' )
            ->assertJsonMissingPath( 'warnings' );

        // and the welcome email went out once, for the call which created the user:
        Event::assertDispatchedTimes( UserCreatedEvent::class, 1 );
    }

    /**
     * A member-only order replays the member only - nothing is invented for the absent parts.
     */
    public function testReplayOfAMemberOnlyOrderCarriesNoUserOrConnection(): void
    {
        $order = $this->order( 's' );
        unset( $order[ 'user' ], $order[ 'connection' ] );

        $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order )->assertStatus( 201 );

        $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 200 )
            ->assertJsonPath( 'created', false )
            ->assertJsonMissingPath( 'user' )
            ->assertJsonMissingPath( 'connection' );
    }

    /**
     * A failure in the connection section must roll back the member and the user with it.
     *
     * This is the whole reason the endpoint exists: calling the three endpoints in sequence
     * would leave the member and user behind when the third call failed.
     */
    public function testConnectionFailureRollsBackTheWholeOrder(): void
    {
        Event::fake( [ UserCreatedEvent::class ] );

        $order = $this->order( 'd', [ 'connection' => [ 'ipv4address' => '203.0.113.249' ] ] );

        $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order )->assertStatus( 422 );

        $this->assertNull( Customer::where( 'shortname', self::PREFIX . 'd' )->first(), 'the member was not rolled back' );
        $this->assertNull( User::where( 'username', self::PREFIX . 'duser' )->first(), 'the user was not rolled back' );

        // and no welcome email may have gone out for a user which no longer exists:
        Event::assertNotDispatched( UserCreatedEvent::class );

        $this->assertSame(
            0,
            DB::table( 'provisioning_references' )->where( 'reference', self::PREFIX . '-d' )->count(),
            'a reference was recorded for an order which failed'
        );
    }

    /**
     * A taken switch port must fail the order rather than half-create it.
     */
    public function testTakenSwitchPortRollsBackTheOrder(): void
    {
        $taken = DB::table( 'physicalinterface' )->whereNotNull( 'switchportid' )->value( 'switchportid' );

        $order = $this->order( 'e', [ 'connection' => [ 'switchportid' => $taken ] ] );

        $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order )->assertStatus( 422 );

        $this->assertNull( Customer::where( 'shortname', self::PREFIX . 'e' )->first() );
    }

    /**
     * An order which loses a race for a resource is told which resource it was.
     *
     * The checks before the writes cannot see what another request has not committed yet, so
     * two orders can pass them together and a unique index refuses the second. The other
     * request's row is written here just before the order's own, in the same transaction, so it
     * is rolled back with the order.
     *
     * Regression test: every such case was answered "most likely the switch port ... choose a
     * different port", and a caller which followed the advice gave up a free port.
     */
    public function testARaceLostForTheShortnameNamesTheShortname(): void
    {
        Customer::creating( fn( Customer $c ) => DB::table( 'cust' )->insert( [
            'shortname' => $c->shortname, 'name' => 'Another order', 'created_at' => now(),
        ] ) );

        $this->assertRaceLost( 'raceshort', 'Choose a different shortname' );
    }

    public function testARaceLostForTheUsernameNamesTheUsername(): void
    {
        User::creating( fn( User $u ) => DB::table( 'user' )->insert( [
            'username' => $u->username, 'created_at' => now(),
        ] ) );

        $this->assertRaceLost( 'raceuser', 'Choose a different username' );
    }

    public function testARaceLostForThePortNamesThePort(): void
    {
        PhysicalInterface::creating( fn( PhysicalInterface $pi ) => DB::table( 'physicalinterface' )->insert( [
            'switchportid' => $pi->switchportid,
        ] ) );

        $this->assertRaceLost( 'raceport', 'Choose a different port' );
    }

    public function testARaceLostForAnAddressNamesTheAddress(): void
    {
        VlanInterface::creating( fn( VlanInterface $vli ) => DB::table( 'vlaninterface' )->insert( [
            'ipv4addressid' => $vli->ipv4addressid,
        ] ) );

        $this->assertRaceLost( 'raceaddr', 'took an address' );
    }

    /**
     * A reference whose member has been deleted cannot be answered and cannot be recorded again:
     * 409, and nothing is created.
     */
    public function testAReferenceWhoseMemberWasDeletedIsRefused(): void
    {
        $order = $this->order( 'gone' );
        unset( $order[ 'user' ], $order[ 'connection' ] );

        $first = $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order );
        $first->assertStatus( 201 );

        DB::table( 'cust' )->where( 'id', $first->json( 'member.id' ) )->delete();

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'no longer exists' ) );

        $this->assertNull( Customer::where( 'shortname', self::PREFIX . 'gone' )->first() );
    }

    /**
     * A repeat which raced its first call is answered with that call's result.
     *
     * Two simultaneous requests of one order both pass the middleware and the controller's own
     * check before either has committed. The second one's reference is then refused by the
     * unique index, and by that time the first one has recorded it. The first call is simulated
     * by recording the reference just before the second one's transaction starts - for a member
     * of an earlier order, as the first call's own would have the shortname this one validated.
     */
    public function testARepeatWhichRacedTheFirstCallIsAnsweredWithItsResult(): void
    {
        $member = $this->earlierMember( 'racefirst' );

        $order = $this->order( 'racerepeat' );
        unset( $order[ 'user' ], $order[ 'connection' ] );

        $this->recordBeforeTheTransaction( $order[ 'reference' ], $member, $order );

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 200 )
            ->assertJsonPath( 'created', false )
            ->assertJsonPath( 'member.id', $member );

        $this->assertRaced( 'racerepeat' );
    }

    /**
     * A reference which another order recorded while this one was being written is refused
     * from the controller's catch, as by its check before: 409, and nothing of the order stays.
     */
    public function testAReferenceRecordedMeanwhileForAnotherOrderIsRefused(): void
    {
        $member = $this->earlierMember( 'raceother' );

        $order = $this->order( 'raceorder' );
        unset( $order[ 'user' ], $order[ 'connection' ] );

        $this->recordBeforeTheTransaction( $order[ 'reference' ], $member, $this->order( 'raceelse' ) );

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 409 )
            ->assertJsonPath( 'reason', 'reference_conflict' )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'different order' ) );

        $this->assertRaced( 'raceorder' );
        $this->assertSame( 1, DB::table( 'provisioning_references' )->where( 'reference', $order[ 'reference' ] )->count() );
    }

    /**
     * Likewise a reference which another user's key recorded meanwhile.
     */
    public function testAReferenceRecordedMeanwhileByAnotherUserIsRefused(): void
    {
        $member = $this->earlierMember( 'raceuser' );

        $order = $this->order( 'raceowner' );
        unset( $order[ 'user' ], $order[ 'connection' ] );

        $this->recordBeforeTheTransaction( $order[ 'reference' ], $member, $order, [ 'created_by' => $this->getCustAdminUser()->id ] );

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 409 )
            ->assertJsonPath( 'reason', 'reference_conflict' )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'another user' ) );

        $this->assertRaced( 'raceowner' );
        $this->assertSame( 1, DB::table( 'provisioning_references' )->where( 'reference', $order[ 'reference' ] )->count() );
    }

    /**
     * Create the member of an earlier order, member only, and return its id.
     *
     * @param  string  $suffix
     *
     * @return int
     */
    private function earlierMember( string $suffix ): int
    {
        $earlier = $this->order( $suffix );
        unset( $earlier[ 'user' ], $earlier[ 'connection' ] );

        return $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $earlier )
            ->assertStatus( 201 )
            ->json( 'member.id' );
    }

    /**
     * Record a reference the moment the next transaction starts, as the first of two
     * simultaneous calls with it would have, and count the inserts into `cust` from then on.
     *
     * Two requests cannot be raced from one PHP process. The row is inserted when the request's
     * transaction starts - after the middleware and the controller's own check found nothing -
     * which is the state the other call's commit would have left.
     *
     * @param  string  $reference
     * @param  int     $member     the member the row names
     * @param  array   $order      the order whose fingerprint the row records
     * @param  array   $row        other columns of the row
     *
     * @return void
     */
    private function recordBeforeTheTransaction( string $reference, int $member, array $order, array $row = [] ): void
    {
        $owner = DB::table( 'api_keys' )->where( 'token_identifier', explode( '_', self::API_KEY_SUPERUSER )[ 1 ] )->value( 'user_id' );

        DB::connection()->beforeStartingTransaction( function( Connection $db ) use ( $reference, $member, $order, $row, $owner ) {
            if( $this->recorded ) {
                return;
            }

            $this->recorded = true;

            $db->table( 'provisioning_references' )->insert( array_merge( [
                'reference'    => $reference,
                'model_type'   => Customer::class,
                'model_id'     => $member,
                'request_hash' => ProvisioningReference::fingerprint( $order ),
                'created_by'   => $owner,
                'created_at'   => now(),
            ], $row ) );
        } );

        DB::listen( function( QueryExecuted $q ) {
            $this->custInserts += (int)str_starts_with( $q->sql, 'insert into `cust`' );
        } );
    }

    /**
     * Assert that the race of recordBeforeTheTransaction() was run: the order got as far as its
     * writes, and so was answered from the controller's catch - and that nothing of it is left.
     *
     * @param  string  $suffix  the order's
     *
     * @return void
     */
    private function assertRaced( string $suffix ): void
    {
        $this->assertTrue( $this->recorded, 'the other call was not simulated' );
        $this->assertSame( 1, $this->custInserts, 'the order was answered before its writes - the race was not exercised' );
        $this->assertNull( Customer::where( 'shortname', self::PREFIX . $suffix )->first() );
    }

    /**
     * Send a full order which loses a race and assert the answer: 409 with the advice expected,
     * and nothing created.
     *
     * @param  string  $suffix
     * @param  string  $advice  a part of the message which only the expected resource's has
     *
     * @return void
     */
    private function assertRaceLost( string $suffix, string $advice ): void
    {
        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $this->order( $suffix ) )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, $advice ) && str_contains( $m, 'Nothing was created' ) );

        $this->assertNull( Customer::where( 'shortname', self::PREFIX . $suffix )->first() );
        $this->assertSame( 0, DB::table( 'provisioning_references' )->where( 'reference', self::PREFIX . '-' . $suffix )->count() );
    }

    public function testInvalidMemberSectionReturnsNestedErrors(): void
    {
        $response = $this->key()->post( '/admin/api/v4/provisioning/onboarding', [
            'member' => [ 'name' => 'incomplete' ],
        ] );

        $response->assertStatus( 422 );
        $response->assertJsonValidationErrors( [ 'member.shortname', 'member.type', 'member.status' ] );
    }

    public function testMissingMemberSectionIsRejected(): void
    {
        $this->key()->post( '/admin/api/v4/provisioning/onboarding', [] )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'member' ] );
    }

    /**
     * An order without a reference still works - idempotency is opt-in.
     */
    public function testOrderWithoutReference(): void
    {
        $order = $this->order( 'f' );
        unset( $order[ 'reference' ], $order[ 'connection' ] );

        $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 201 )
            ->assertJsonPath( 'reference', null );

        $this->assertNotNull( Customer::where( 'shortname', self::PREFIX . 'f' )->first() );
    }

    /**
     * Without a reference, a retry does not create a second member: the shortname the first
     * call took is unique, so a retry after that call has committed is a 422 for it - as the
     * documentation says.
     */
    public function testARetryWithoutReferenceIsRefusedForItsShortname(): void
    {
        $order = $this->order( 'retry' );
        unset( $order[ 'reference' ], $order[ 'connection' ] );

        $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order )->assertStatus( 201 );

        $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'member.shortname' ] );

        $this->assertSame( 1, Customer::where( 'shortname', self::PREFIX . 'retry' )->count() );
    }

    /**
     * Nor does a retry without a reference which passes validation while the first call is
     * still being processed: the shortname's unique index refuses it with a 409 once that call
     * has committed. The first call's member is written here just before the retry's own, in
     * the same transaction, so it is rolled back with the retry.
     *
     * Without a reference the other request may have been an earlier attempt of the same order,
     * so the 409 sends the caller to look for the member. Regression test: it advised a
     * different shortname, with which the retry would have created a second member.
     */
    public function testARetryWithoutReferenceWhileTheFirstCallRunsIsAConflict(): void
    {
        $order = $this->order( 'retryrace' );
        unset( $order[ 'reference' ], $order[ 'connection' ] );

        Customer::creating( fn( Customer $c ) => DB::table( 'cust' )->insert( [
            'shortname' => $c->shortname, 'name' => $c->name, 'autsys' => $c->autsys, 'created_at' => now(),
        ] ) );

        $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'shortname' ) && str_contains( $m, 'Nothing was created' )
                && str_contains( $m, 'GET /member?shortname=' ) && !str_contains( $m, 'retry with the same reference' ) );

        $this->assertNull( Customer::where( 'shortname', self::PREFIX . 'retryrace' )->first() );
    }

    public function testOnboardingRequiresSuperuser(): void
    {
        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_CUSTADMIN )
            ->post( '/admin/api/v4/provisioning/onboarding', [] )
            ->assertStatus( 403 );
    }

    /**
     * Onboarding must not grant IXP Manager superuser rights that the dedicated endpoint
     * refuses.
     *
     * Regression test. Collecting rules() from the sub-requests does not carry their
     * withValidator() hooks across, and User\Store's hook is the only thing preventing
     * AUTH_SUPERUSER on a non-internal customer. Without it an order could create a full
     * administrator on an arbitrary member company - and the welcome email would deliver the
     * password-reset link to whoever ordered it.
     */
    public function testOnboardingRefusesSuperuserPrivilegesOnANormalMember(): void
    {
        $order = $this->order( 'g', [ 'user' => [ 'privs' => User::AUTH_SUPERUSER ] ] );
        unset( $order[ 'connection' ] );

        $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'user.privs' ] );

        $this->assertNull( Customer::where( 'shortname', self::PREFIX . 'g' )->first() );
        $this->assertNull( User::where( 'username', self::PREFIX . 'guser' )->first() );
    }

    /**
     * The same guard as the dedicated endpoint applies: where this API manages superusers, a
     * superuser is acceptable on an internal customer. Asserting this keeps the guard from
     * being over-tightened into "never".
     */
    public function testOnboardingAllowsSuperuserOnAnInternalMemberWhereSuperusersAreManaged(): void
    {
        config( [ 'ixp_api.provisioning.manage_superusers' => true ] );

        $order = $this->order( 'h', [
            'member' => [ 'type' => Customer::TYPE_INTERNAL ],
            'user'   => [ 'privs' => User::AUTH_SUPERUSER ],
        ] );
        unset( $order[ 'connection' ] );

        $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order )->assertStatus( 201 );

        $this->assertNotNull( User::where( 'username', self::PREFIX . 'huser' )->first() );
    }

    /**
     * By default the API does not create superusers, so an order cannot either - not even with
     * an internal member of its own making.
     */
    public function testOnboardingRefusesSuperuserPrivilegesByDefault(): void
    {
        $order = $this->order( 'su', [
            'member' => [ 'type' => Customer::TYPE_INTERNAL ],
            'user'   => [ 'privs' => User::AUTH_SUPERUSER ],
        ] );
        unset( $order[ 'connection' ] );

        $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'user.privs' ] );

        $this->assertNull( Customer::where( 'shortname', self::PREFIX . 'su' )->first() );
        $this->assertNull( User::where( 'username', self::PREFIX . 'suuser' )->first() );
    }

    /**
     * As at POST member/{cust}/user, the order may ask the server to refuse an address which
     * has an account already - and then nothing of the order is created. A retry of an order
     * which created the user is replayed, not refused for that user.
     */
    public function testOnboardingCanRefuseAKnownAddress(): void
    {
        $existing = $this->getCustUser();

        $order = $this->order( 'dup', [ 'user' => [ 'email' => strtoupper( $existing->email ), 'existing_email' => 'refuse' ] ] );
        unset( $order[ 'connection' ] );

        $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 409 )
            ->assertJsonPath( 'user_ids', [ $existing->id ] )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'user.existing_email=allow' ) );

        $this->assertNull( Customer::where( 'shortname', self::PREFIX . 'dup' )->first() );
        $this->assertNull( User::where( 'username', self::PREFIX . 'dupuser' )->first() );

        $order = $this->order( 'dup2', [ 'user' => [ 'existing_email' => 'refuse' ] ] );
        unset( $order[ 'connection' ] );

        $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order )->assertStatus( 201 );
        $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order )->assertStatus( 200 )->assertJsonPath( 'created', false );

        // That retry was answered by ShortCircuitKnownReference. One which raced the first
        // request got past it - and past validation - before the first committed, and reaches
        // the controller, which must replay it before it looks at the address. Here the other
        // request "commits" between this one's validation and its controller: the reference is
        // recorded for this very order, and the address has an account by then.
        $member = Customer::where( 'shortname', self::PREFIX . 'dup2' )->value( 'id' );
        $raced  = $this->order( 'dup3', [ 'user' => [ 'email' => $existing->email, 'existing_email' => 'refuse' ] ] );
        unset( $raced[ 'connection' ] );

        $owner    = DB::table( 'api_keys' )->where( 'token_identifier', explode( '_', self::API_KEY_SUPERUSER )[ 1 ] )->value( 'user_id' );
        $recorded = false;

        $this->app->afterResolving( StoreOnboarding::class, function( StoreOnboarding $r ) use ( &$recorded, $member, $owner ) {
            $recorded = true;

            DB::table( 'provisioning_references' )->insert( [
                'reference'    => $r->input( 'reference' ),
                'model_type'   => Customer::class,
                'model_id'     => $member,
                'request_hash' => $r->orderFingerprint(),
                'created_by'   => $owner,
                'created_at'   => now(),
            ] );
        } );

        $this->key()->post( '/admin/api/v4/provisioning/onboarding', $raced )
            ->assertStatus( 200 )
            ->assertJsonPath( 'created', false )
            ->assertJsonPath( 'member.shortname', self::PREFIX . 'dup2' );

        $this->assertTrue( $recorded, 'the order was not validated - the race was not exercised' );
        $this->assertNull( Customer::where( 'shortname', self::PREFIX . 'dup3' )->first() );
    }

    /**
     * A resold member with no reseller named must be refused, as at the dedicated endpoint -
     * rather than being silently created without the reseller link.
     */
    public function testOnboardingRefusesResoldMemberWithoutReseller(): void
    {
        $order = $this->order( 'i', [ 'member' => [ 'isResold' => true ] ] );
        unset( $order[ 'user' ], $order[ 'connection' ] );

        $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'member.reseller' ] );

        $this->assertNull( Customer::where( 'shortname', self::PREFIX . 'i' )->first() );
    }

    /**
     * The member section takes the join and leave dates as Y-m-d only, as POST member does.
     */
    public function testOnboardingDatesMustBeYmd(): void
    {
        foreach( [ 'datejoin' => 'mj', 'dateleave' => 'ml' ] as $field => $suffix ) {
            $order = $this->order( $suffix, [ 'member' => [ $field => '24.11.2026' ] ] );
            unset( $order[ 'user' ], $order[ 'connection' ] );

            $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
                ->assertStatus( 422 )
                ->assertJsonValidationErrors( [ "member.{$field}" ] );

            $this->assertNull( Customer::where( 'shortname', self::PREFIX . $suffix )->first() );
        }
    }

    /**
     * The member section gets the reseller checks of POST member - an associate member included,
     * whose reseller is stored as at POST member rather than dropped.
     */
    public function testOnboardingChecksTheReseller(): void
    {
        $reseller = Customer::where( 'shortname', 'heanet' )->firstOrFail();
        DB::table( 'cust' )->where( 'id', $reseller->id )->update( [ 'isReseller' => 1 ] );

        $notReseller = Customer::where( 'shortname', 'imagine' )->firstOrFail();

        $refused = [
            'ra' => [ 'isResold' => true, 'reseller' => $notReseller->id ],
            'rb' => [ 'reseller' => $reseller->id ],
            'rc' => [ 'type' => Customer::TYPE_ASSOCIATE, 'autsys' => null, 'isResold' => true, 'reseller' => 'abc' ],
            'rd' => [ 'type' => Customer::TYPE_ASSOCIATE, 'autsys' => null, 'isResold' => true, 'reseller' => 99999999 ],
        ];

        foreach( $refused as $suffix => $fields ) {
            $order = $this->order( $suffix, [ 'member' => $fields ] );
            unset( $order[ 'user' ], $order[ 'connection' ] );

            $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
                ->assertStatus( 422 )
                ->assertJsonValidationErrors( [ 'member.reseller' ] );

            $this->assertNull( Customer::where( 'shortname', self::PREFIX . $suffix )->first() );
        }

        $order = $this->order( 're', [ 'member' => [ 'type' => Customer::TYPE_ASSOCIATE, 'autsys' => null, 'isResold' => true, 'reseller' => $reseller->id ] ] );
        unset( $order[ 'user' ], $order[ 'connection' ] );

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )->assertStatus( 201 );

        $this->assertSame( $reseller->id, (int)Customer::where( 'shortname', self::PREFIX . 're' )->firstOrFail()->reseller );
    }

    /**
     * The member section refuses fields which do not apply to an associate member, as POST
     * member does - the order's AS number among them.
     */
    public function testOnboardingRefusesFieldsWhichDoNotApplyToAnAssociate(): void
    {
        $order = $this->order( 'as', [ 'member' => [ 'type' => Customer::TYPE_ASSOCIATE ] ] );
        unset( $order[ 'user' ], $order[ 'connection' ] );

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'member.autsys' ] );

        $this->assertNull( Customer::where( 'shortname', self::PREFIX . 'as' )->first() );

        $order[ 'member' ][ 'autsys' ] = null;

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )->assertStatus( 201 );
    }

    /**
     * Unvalidated fields must not reach the models.
     *
     * Regression test: the onboarding path used the raw request array, so any fillable column
     * without a rule - lastupdatedby, channelgroup, notes - was writable by the caller.
     */
    public function testOnboardingIgnoresUnvalidatedFields(): void
    {
        $order = $this->order( 'j', [
            'member'     => [ 'lastupdatedby' => 99999 ],
            'connection' => [ 'channelgroup' => 777, 'notes' => 'injected' ],
        ] );
        unset( $order[ 'user' ] );

        $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order )->assertStatus( 201 );

        $cust = Customer::where( 'shortname', self::PREFIX . 'j' )->first();
        $this->assertNotNull( $cust );
        $this->assertNotSame( 99999, (int)$cust->lastupdatedby, 'an unvalidated field reached the customer' );

        $vi = VirtualInterface::where( 'custid', $cust->id )->first();
        $this->assertNotSame( 777, (int)$vi->channelgroup, 'an unvalidated field reached the virtual interface' );
    }

    /**
     * A connection with an enabled address family but no address must be refused.
     *
     * Regression test for the same defect as in ConnectionTest: such a row breaks the whole
     * route server configuration for the VLAN.
     */
    public function testOnboardingRefusesEnabledFamilyWithoutAddress(): void
    {
        $order = $this->order( 'k' );
        unset( $order[ 'user' ], $order[ 'connection' ][ 'ipv4address' ] );

        $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'connection.ipv4address' ] );

        $this->assertNull( Customer::where( 'shortname', self::PREFIX . 'k' )->first() );
    }

    /**
     * A switch port belonging to a different switch must be refused here too - the dedicated
     * endpoint checks it, so onboarding must not be the softer way in.
     */
    public function testOnboardingRejectsMismatchedSwitchAndPort(): void
    {
        $sp    = $this->freePort();
        $other = DB::table( 'switch' )->where( 'id', '!=', $sp->switchid )->value( 'id' );

        if( !$other ) {
            $this->markTestSkipped( 'the CI dataset has only one switch' );
        }

        $order = $this->order( 'l', [ 'connection' => [ 'switch' => $other ] ] );
        unset( $order[ 'user' ] );

        $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order )->assertStatus( 422 );

        $this->assertNull( Customer::where( 'shortname', self::PREFIX . 'l' )->first() );
    }

    /**
     * An array where a string belongs must be a 422, not a 500 from a string cast.
     */
    public function testOnboardingArrayAddressIsRejectedCleanly(): void
    {
        $order = $this->order( 'm', [ 'connection' => [ 'ipv4address' => [ 'not', 'a', 'string' ] ] ] );
        unset( $order[ 'user' ] );

        $this->key()->post( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'connection.ipv4address' ] );
    }

    /**
     * Keys which would shadow a route model inside the inherited web rules are ignored in
     * every section. 'member.cust' ended in a 500; 'user.id' exempted an existing username
     * from the unique rule and ended on the database constraint.
     */
    public function testShadowingKeysInTheSectionsAreIgnored(): void
    {
        $existing = User::firstOrFail();

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $this->order( 'shadow', [
            'member' => [ 'cust' => 1, 'id' => 1 ],
            'user'   => [ 'id' => $existing->id, 'username' => $existing->username ],
        ] ) )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'user.username' ] );

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $this->order( 'shadow2', [
            'member' => [ 'cust' => 1, 'id' => 1 ],
        ] ) )
            ->assertStatus( 201 );
    }

    // ------------------------------------------------------- linking an existing user

    /**
     * An order whose user section links an existing user - `user: {id, privs}` - rather than
     * creating one.
     */
    private function linkOrder( string $suffix, array $user ): array
    {
        $order = $this->order( $suffix );
        unset( $order[ 'connection' ] );

        $order[ 'user' ] = $user;

        return $order;
    }

    private function keyOwner(): int
    {
        return (int)DB::table( 'api_keys' )->where( 'token_identifier', explode( '_', self::API_KEY_SUPERUSER )[ 1 ] )->value( 'user_id' );
    }

    /**
     * The order links the user to the member it creates, as POST member/{cust}/user/{u} does:
     * one link more, no user more, the user's default member left alone, the key owner as the
     * link's creator - and the mail that link sends, not a welcome email. A replay reports the
     * user and mails nobody.
     */
    public function testAnOrderCanLinkAnExistingUser(): void
    {
        Mail::fake();

        $existing = $this->getCustUser();
        $users    = User::count();
        $links    = CustomerToUser::where( 'user_id', $existing->id )->count();
        $order    = $this->linkOrder( 'link', [ 'id' => $existing->id, 'privs' => User::AUTH_CUSTADMIN ] );

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 201 )
            ->assertJsonPath( 'user', [ 'id' => $existing->id, 'username' => $existing->username ] )
            ->assertJsonPath( 'welcome_email', 'sent' );

        $cust = Customer::where( 'shortname', self::PREFIX . 'link' )->firstOrFail();
        $c2u  = CustomerToUser::where( 'customer_id', $cust->id )->where( 'user_id', $existing->id )->firstOrFail();

        $this->assertSame( User::AUTH_CUSTADMIN, (int)$c2u->privs );
        $this->assertSame( [ 'type' => 'api', 'user_id' => $this->keyOwner() ], $c2u->extra_attributes[ 'created_by' ] );
        $this->assertSame( $users, User::count() );
        $this->assertSame( $links + 1, CustomerToUser::where( 'user_id', $existing->id )->count() );
        $this->assertSame( $existing->custid, $existing->fresh()->custid );

        Mail::assertSent( UserAddedToCustomerMailable::class, fn( UserAddedToCustomerMailable $m ) => $m->hasTo( $existing->email ) );
        Mail::assertNotSent( UserCreatedMailable::class );

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertOk()
            ->assertJsonPath( 'created', false )
            ->assertJsonPath( 'user', [ 'id' => $existing->id, 'username' => $existing->username ] )
            ->assertJsonMissingPath( 'welcome_email' );

        Mail::assertSent( UserAddedToCustomerMailable::class, 1 );
        $this->assertSame( $links + 1, CustomerToUser::where( 'user_id', $existing->id )->count() );
    }

    /**
     * `send_welcome_email: false` leaves the mail of the link out, as at POST
     * member/{cust}/user/{u}.
     */
    public function testALinkingOrderCanLeaveTheMailOut(): void
    {
        Mail::fake();

        $existing = $this->getCustUser();

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $this->linkOrder( 'linkquiet', [
            'id' => $existing->id, 'privs' => User::AUTH_CUSTUSER, 'send_welcome_email' => false,
        ] ) )
            ->assertStatus( 201 )
            ->assertJsonPath( 'welcome_email', 'skipped' );

        Mail::assertNothingSent();
    }

    /**
     * A mail of the link which fails leaves the order in place - the member and the link - and is
     * reported as `failed` in the 201, as for a user the order creates. Its repeat is the replay:
     * the user linked, no further mail, and no `welcome_email`, since what became of the mail is
     * not kept.
     */
    public function testAFailedMailOfTheLinkLeavesTheOrderInPlace(): void
    {
        $existing = $this->getCustUser();
        $order    = $this->linkOrder( 'linkfail', [ 'id' => $existing->id, 'privs' => User::AUTH_CUSTUSER ] );

        $this->breakTheMailServer();
        Log::spy();

        $first = $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 201 )
            ->assertJsonPath( 'created', true )
            ->assertJsonPath( 'user', [ 'id' => $existing->id, 'username' => $existing->username ] )
            ->assertJsonPath( 'welcome_email', 'failed' );

        $cust = Customer::findOrFail( $first->json( 'member.id' ) );

        $this->assertTrue( CustomerToUser::where( 'customer_id', $cust->id )->where( 'user_id', $existing->id )->exists() );

        Log::shouldHaveReceived( 'error' )->once()->withArgs( fn( string $message, array $context = [] ) =>
            str_contains( $message, "telling user {$existing->username} (id {$existing->id}) of the link to {$cust->name}" )
            && str_contains( $message, 'Connection refused' )
            && ( $context[ 'exception' ] ?? null ) instanceof \Throwable );

        Mail::fake();

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertOk()
            ->assertJsonPath( 'created', false )
            ->assertJsonPath( 'user', [ 'id' => $existing->id, 'username' => $existing->username ] )
            ->assertJsonMissingPath( 'welcome_email' );

        Mail::assertNothingSent();
    }

    /**
     * The documented flow: an order which may not create a second account for a known address
     * is refused, and told how to link instead; the lookup finds the user, and the order links
     * them.
     */
    public function testARefusedAddressIsLinkedInstead(): void
    {
        Mail::fake();

        $existing = $this->getCustUser();
        $order    = $this->order( 'flow', [ 'user' => [ 'email' => $existing->email, 'existing_email' => 'refuse' ] ] );
        unset( $order[ 'connection' ] );

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 409 )
            ->assertJsonPath( 'user_ids', [ $existing->id ] )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'user: {id, privs}' ) );

        $id = $this->key()->getJson( '/admin/api/v4/provisioning/user?email=' . urlencode( $existing->email ) )
            ->assertOk()
            ->json( 'users.0.id' );

        $order[ 'user' ] = [ 'id' => $id, 'privs' => User::AUTH_CUSTUSER ];

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 201 )
            ->assertJsonPath( 'user.id', $existing->id );
    }

    /**
     * A linking section takes the rules of the link: an existing user, a privilege of 1 to 3,
     * a boolean `send_welcome_email` - and nothing only a new user has. Nothing of a refused
     * order is created.
     */
    public function testALinkingOrderTakesTheRulesOfTheLink(): void
    {
        $existing = $this->getCustUser();

        $cases = [
            [ [ 'id' => $existing->id ], [ 'user.privs' ] ],
            [ [ 'id' => $existing->id, 'privs' => 0 ], [ 'user.privs' ] ],
            [ [ 'id' => $existing->id, 'privs' => User::AUTH_SUPERUSER ], [ 'user.privs' ] ],
            [ [ 'id' => 999999, 'privs' => User::AUTH_CUSTUSER ], [ 'user.id' ] ],
            [ [ 'id' => 'abc', 'privs' => User::AUTH_CUSTUSER ], [ 'user.id' ] ],
            [ [ 'id' => $existing->id, 'privs' => User::AUTH_CUSTUSER, 'send_welcome_email' => 'abc' ], [ 'user.send_welcome_email' ] ],
            [ [ 'id' => $existing->id, 'privs' => User::AUTH_CUSTUSER, 'name' => 'New Name', 'email' => 'new@example.com',
                'authorisedMobile' => '+49 1', 'enabled' => false, 'existing_email' => 'refuse' ],
                [ 'user.name', 'user.email', 'user.authorisedMobile', 'user.enabled', 'user.existing_email' ] ],
        ];

        foreach( $cases as $i => [ $user, $errors ] ) {
            $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $this->linkOrder( "linkrule{$i}", $user ) )
                ->assertStatus( 422 )
                ->assertJsonValidationErrors( $errors );

            $this->assertNull( Customer::where( 'shortname', self::PREFIX . "linkrule{$i}" )->first() );
        }

        $this->assertSame( $existing->name, $existing->fresh()->name );
    }

    /**
     * A section with a username creates a user, its `id` ignored as it always was.
     */
    public function testASectionWithAUsernameCreatesAUser(): void
    {
        $existing = $this->getCustUser();

        $order = $this->order( 'idnew', [ 'user' => [ 'id' => $existing->id ] ] );
        unset( $order[ 'connection' ] );

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 201 )
            ->assertJsonPath( 'user.username', self::PREFIX . 'idnewuser' );

        $this->assertNotSame( $existing->id, User::where( 'username', self::PREFIX . 'idnewuser' )->value( 'id' ) );
    }

    /**
     * A user who holds superuser privileges is not linked unless the API manages superusers -
     * as POST member/{cust}/user/{u} refuses them - and nothing of the order is created.
     */
    public function testALinkingOrderRefusesASuperuser(): void
    {
        $owner = $this->keyOwner();

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $this->linkOrder( 'linksu', [
            'id' => $owner, 'privs' => User::AUTH_CUSTUSER,
        ] ) )
            ->assertStatus( 409 )
            ->assertJsonPath( 'reason', 'superuser' );

        $this->assertNull( Customer::where( 'shortname', self::PREFIX . 'linksu' )->first() );

        config( [ 'ixp_api.provisioning.manage_superusers' => true ] );

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $this->linkOrder( 'linksu', [
            'id' => $owner, 'privs' => User::AUTH_CUSTUSER, 'send_welcome_email' => false,
        ] ) )
            ->assertStatus( 201 )
            ->assertJsonPath( 'user.id', $owner );
    }

    /**
     * The user is read again under a lock inside the transaction: one deleted after the
     * validation is a 422, and the member the order had created by then is rolled back.
     */
    public function testAUserDeletedMeanwhileIsNotLinked(): void
    {
        $user = new User;
        $user->name     = 'Onboarding Test Link';
        $user->username = self::PREFIX . 'gone';
        $user->email    = self::PREFIX . 'gone@example.com';
        $user->password = Hash::make( Str::password( 32 ) );
        $user->custid   = $this->getCustUser()->custid;
        $user->save();

        $this->app->afterResolving( StoreOnboarding::class, fn() => DB::table( 'user' )->where( 'id', $user->id )->delete() );

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $this->linkOrder( 'linkgone', [
            'id' => $user->id, 'privs' => User::AUTH_CUSTUSER,
        ] ) )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'user.id' => 'deleted while the order was being processed' ] );

        $this->assertNull( Customer::where( 'shortname', self::PREFIX . 'linkgone' )->first() );
    }
}
