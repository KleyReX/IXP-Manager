<?php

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

use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;

use IXP\Mail\User\UserAddedToCustomer as UserAddedToCustomerMailable;
use IXP\Models\Customer;
use IXP\Models\CustomerToUser;
use IXP\Models\User;

use Tests\Api\Provisioning\Concerns\BreaksTheMailServer;
use Tests\TestCase;

/**
 * A member's users and their links: GET member/{cust}/user, and GET/POST/PATCH/DELETE
 * member/{cust}/user/{u}.
 *
 * The CI data: member 1 (INEX) is internal and the key owner `travis` is its superuser;
 * member 5 (Imagine) has imcustadmin and imcustuser; member 2 (HEAnet) has hecustuser and
 * hecustadmin. Every user there has exactly one link.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class MemberUserLinkTest extends TestCase
{
    use BreaksTheMailServer;

    private const string BASE = '/admin/api/v4/provisioning';

    private const int INTERNAL = 1;     // INEX
    private const int HEANET   = 2;
    private const int IMAGINE  = 5;

    private function api( string $key = self::API_KEY_SUPERUSER ): static
    {
        return $this->withHeader( 'X-IXP-Manager-API-Key', $key );
    }

    private function url( int $cust, ?int $u = null ): string
    {
        return self::BASE . "/member/{$cust}/user" . ( $u === null ? '' : "/{$u}" );
    }

    private function link( int $cust, int $u, array $data = [ 'privs' => User::AUTH_CUSTUSER ], string $key = self::API_KEY_SUPERUSER ): TestResponse
    {
        return $this->api( $key )->postJson( $this->url( $cust, $u ), $data );
    }

    /**
     * Let this API grant and change superusers - off by default.
     */
    private function manageSuperusers( bool $managed = true ): void
    {
        config( [ 'ixp_api.provisioning.manage_superusers' => $managed ] );
    }

    private function c2u( int $cust, int $u ): ?CustomerToUser
    {
        return CustomerToUser::where( 'customer_id', $cust )->where( 'user_id', $u )->first();
    }

    /**
     * The tables a request locks with SELECT ... FOR UPDATE, of the user and their links, in
     * the order of their first lock.
     *
     * @return string[]
     */
    private function lockedTables( callable $request ): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $request();
        } finally {
            DB::disableQueryLog();
        }

        $tables = [];

        foreach( DB::getQueryLog() as $q ) {
            if( str_ends_with( $q[ 'query' ], 'for update' ) && preg_match( '/ from `(\w+)`/', $q[ 'query' ], $m ) ) {
                $tables[] = $m[ 1 ];
            }
        }

        return array_values( array_intersect( array_unique( $tables ), [ 'user', 'customer_to_users' ] ) );
    }

    /**
     * Run $competitor once, as the next transaction begins: the state a request which
     * committed while that one waited for its locks would have left. Two requests cannot be
     * raced from inside one PHP process.
     */
    private function meanwhile( callable $competitor ): void
    {
        $done = false;

        Event::listen( TransactionBeginning::class, function() use ( $competitor, &$done ) {
            if( !$done ) {
                $done = true;
                $competitor();
            }
        } );
    }

    // ------------------------------------------------------------- GET member/{cust}/user

    public function testListingAMembersUsers(): void
    {
        $response = $this->api()->getJson( $this->url( self::IMAGINE ) )
            ->assertOk()
            ->assertJsonCount( 2, 'users' )
            // ordered by username:
            ->assertJsonPath( 'users.0.username', 'imcustadmin' )
            ->assertJsonPath( 'users.0.privs', User::AUTH_CUSTADMIN )
            ->assertJsonPath( 'users.0.link.custid', self::IMAGINE )
            ->assertJsonPath( 'users.0.link.privs', User::AUTH_CUSTADMIN )
            ->assertJsonPath( 'users.0.link.created_by.type', 'migration-script' )
            ->assertJsonPath( 'users.0.link.last_login_from', '127.0.0.1' )
            ->assertJsonPath( 'users.1.username', 'imcustuser' )
            ->assertJsonPath( 'users.1.privs', User::AUTH_CUSTUSER );

        $this->assertNotNull( $response->json( 'users.0.link.last_login_date' ) );

        // the member's view of a user, not the whole person - other members stay out of it:
        $this->assertArrayNotHasKey( 'links', $response->json( 'users.0' ) );

        // a superset of what POST member/{cust}/user has always answered:
        foreach( [ 'id', 'name', 'username', 'email', 'custid', 'privs', 'enabled' ] as $field ) {
            $this->assertArrayHasKey( $field, $response->json( 'users.0' ) );
        }
    }

    public function testAMemberWithoutUsersHasAnEmptyList(): void
    {
        $this->api()->getJson( $this->url( 3 ) )->assertOk()->assertExactJson( [ 'users' => [] ] );
    }

    public function testShowingOneOfAMembersUsers(): void
    {
        $user = $this->getCustUser();

        $this->api()->getJson( $this->url( self::IMAGINE, $user->id ) )
            ->assertOk()
            ->assertJsonPath( 'user.id', $user->id )
            ->assertJsonPath( 'user.privs', User::AUTH_CUSTUSER )
            ->assertJsonPath( 'user.link.custid', self::IMAGINE );

        // linked to another member, but not to this one:
        $this->api()->getJson( $this->url( self::HEANET, $user->id ) )
            ->assertNotFound()
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'not linked' ) );
    }

    // ------------------------------------------------------------- POST member/{cust}/user/{u}

    /**
     * Give an existing user access to a second member. The user is told by email, as from the
     * web, and the link records who made it.
     */
    public function testLinkingAnExistingUser(): void
    {
        Mail::fake();

        $user = $this->getCustUser();

        $this->link( self::HEANET, $user->id, [ 'privs' => User::AUTH_CUSTADMIN ] )
            ->assertStatus( 201 )
            ->assertJsonPath( 'user.id', $user->id )
            ->assertJsonPath( 'user.privs', User::AUTH_CUSTADMIN )
            ->assertJsonPath( 'user.link.custid', self::HEANET )
            ->assertJsonPath( 'user.link.created_by', [ 'type' => 'api', 'user_id' => $this->getSuperUser()->id ] )
            // the default member stays what it was:
            ->assertJsonPath( 'user.custid', self::IMAGINE )
            ->assertJsonPath( 'welcome_email', 'sent' );

        $c2u = $this->c2u( self::HEANET, $user->id );

        $this->assertNotNull( $c2u, 'the link was not created' );
        $this->assertSame( User::AUTH_CUSTADMIN, (int)$c2u->privs );
        $this->assertSame( self::IMAGINE, (int)$user->fresh()->custid );

        Mail::assertSent( UserAddedToCustomerMailable::class, fn( UserAddedToCustomerMailable $m ) =>
            $m->hasTo( $user->email ) && (int)$m->c2u->customer_id === self::HEANET );

        $this->api()->getJson( self::BASE . "/user/{$user->id}" )
            ->assertOk()
            ->assertJsonCount( 2, 'user.links' );
    }

    /**
     * `send_welcome_email: false` leaves the mail out, as when a user is created. Anything but a
     * boolean is refused, and nothing is linked.
     */
    public function testTheMailCanBeLeftOut(): void
    {
        Mail::fake();

        $user = $this->getCustUser();

        foreach( [ null, 'false', 'abc' ] as $value ) {
            $this->link( self::HEANET, $user->id, [ 'privs' => User::AUTH_CUSTUSER, 'send_welcome_email' => $value ] )
                ->assertStatus( 422 )
                ->assertJsonValidationErrors( [ 'send_welcome_email' ] );
        }

        $this->assertNull( $this->c2u( self::HEANET, $user->id ) );

        $this->link( self::HEANET, $user->id, [ 'privs' => User::AUTH_CUSTUSER, 'send_welcome_email' => false ] )
            ->assertStatus( 201 )
            ->assertJsonPath( 'welcome_email', 'skipped' );

        $this->assertNotNull( $this->c2u( self::HEANET, $user->id ) );

        // a link which exists is refused before any mail, whatever was asked for:
        $this->link( self::HEANET, $user->id, [ 'privs' => User::AUTH_CUSTUSER, 'send_welcome_email' => true ] )
            ->assertStatus( 409 );

        Mail::assertNothingSent();
    }

    /**
     * A mail server which refuses the mail leaves the link made: the answer is the 201 for it,
     * with the failure in `welcome_email` and in the log.
     *
     * Regression test: the mail was sent unguarded after the link was saved, and the answer was
     * a 500 - whose retry was then refused with 409, the link existing.
     */
    public function testAMailServerFailureLeavesTheLinkMade(): void
    {
        $user = $this->getCustUser();

        $this->breakTheMailServer();
        Log::spy();

        $this->link( self::HEANET, $user->id )
            ->assertStatus( 201 )
            ->assertJsonPath( 'user.link.custid', self::HEANET )
            ->assertJsonPath( 'welcome_email', 'failed' );

        $this->assertNotNull( $this->c2u( self::HEANET, $user->id ) );

        Log::shouldHaveReceived( 'error' )->once()->withArgs( fn( string $message, array $context = [] ) =>
            str_contains( $message, "telling user {$user->username} (id {$user->id}) of the link to " )
            && ( $context[ 'exception' ] ?? null ) instanceof \Throwable );
    }

    /**
     * A legacy user without an email address - the column allows NULL - cannot be mailed: the
     * mailer refuses a message without a recipient, which is no transport failure. Caught all
     * the same, and the link stays.
     *
     * Regression test: that was a 500 after the link had been saved.
     */
    public function testAUserWithoutAnAddressIsLinkedAllTheSame(): void
    {
        $user = $this->getCustUser();

        DB::table( 'user' )->where( 'id', $user->id )->update( [ 'email' => null ] );

        $this->link( self::HEANET, $user->id )
            ->assertStatus( 201 )
            ->assertJsonPath( 'welcome_email', 'failed' );

        $this->assertNotNull( $this->c2u( self::HEANET, $user->id ) );
    }

    public function testLinkingTwiceIsAConflict(): void
    {
        Mail::fake();

        $user = $this->getCustUser();

        $this->link( self::IMAGINE, $user->id, [ 'privs' => User::AUTH_CUSTADMIN ] )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'already linked' ) );

        $this->assertSame( User::AUTH_CUSTUSER, (int)$this->c2u( self::IMAGINE, $user->id )->privs,
            'a refused link must not change the existing one' );

        Mail::assertNothingSent();
    }

    public function testALinkIsValidated(): void
    {
        Mail::fake();

        $user = $this->getCustUser();

        $this->link( self::HEANET, $user->id, [] )
            ->assertStatus( 422 )->assertJsonValidationErrors( [ 'privs' ] );

        // the web accepts 0 (PUBLIC) here; the API does not:
        $this->link( self::HEANET, $user->id, [ 'privs' => User::AUTH_PUBLIC ] )
            ->assertStatus( 422 )->assertJsonValidationErrors( [ 'privs' ] );

        $this->link( self::HEANET, $user->id, [ 'privs' => 4 ] )
            ->assertStatus( 422 )->assertJsonValidationErrors( [ 'privs' ] );

        // superuser privileges only on an internal member:
        $this->link( self::HEANET, $user->id, [ 'privs' => User::AUTH_SUPERUSER ] )
            ->assertStatus( 422 )->assertJsonValidationErrors( [ 'privs' ] );

        $this->assertNull( $this->c2u( self::HEANET, $user->id ) );

        // ... and only where this API manages superusers:
        $this->link( self::INTERNAL, $user->id, [ 'privs' => User::AUTH_SUPERUSER ] )
            ->assertStatus( 422 )->assertJsonValidationErrors( [ 'privs' ] );

        $this->assertNull( $this->c2u( self::INTERNAL, $user->id ) );
        Mail::assertNothingSent();

        $this->manageSuperusers();

        $this->link( self::INTERNAL, $user->id, [ 'privs' => User::AUTH_SUPERUSER ] )
            ->assertStatus( 201 )
            ->assertJsonPath( 'user.privs', User::AUTH_SUPERUSER );
    }

    /**
     * The member and the user come from the route; ids in the body - under the web's names or
     * the route's - change nothing.
     */
    public function testTheRouteDecidesWhoIsLinkedToWhat(): void
    {
        Mail::fake();

        $user  = $this->getCustUser();
        $other = User::where( 'username', 'hecustadmin' )->firstOrFail();

        $this->link( self::HEANET, $user->id, [
            'privs'         => User::AUTH_CUSTUSER,
            'customer_id'   => self::INTERNAL,
            'user_id'       => $other->id,
            'cust'          => self::INTERNAL,
            'u'             => $other->id,
        ] )->assertStatus( 201 );

        $this->assertNotNull( $this->c2u( self::HEANET, $user->id ) );
        $this->assertNull( $this->c2u( self::INTERNAL, $user->id ) );
        $this->assertNull( $this->c2u( self::INTERNAL, $other->id ) );
    }

    public function testLinkingAnUnknownUserOrMemberIs404(): void
    {
        $this->link( self::HEANET, 99999999 )->assertNotFound();
        $this->link( 99999999, $this->getCustUser()->id )->assertNotFound();
    }

    // ------------------------------------------------------------- PATCH member/{cust}/user/{u}

    public function testChangingAPrivilege(): void
    {
        $user = $this->getCustUser();

        $this->api()->patchJson( $this->url( self::IMAGINE, $user->id ), [ 'privs' => User::AUTH_CUSTADMIN ] )
            ->assertOk()
            ->assertJsonPath( 'user.privs', User::AUTH_CUSTADMIN )
            ->assertJsonPath( 'user.link.privs', User::AUTH_CUSTADMIN )
            ->assertJsonPath( 'changed', [ 'privs' ] );

        $this->assertSame( User::AUTH_CUSTADMIN, (int)$this->c2u( self::IMAGINE, $user->id )->privs );

        // the same again changes nothing:
        $this->api()->patchJson( $this->url( self::IMAGINE, $user->id ), [ 'privs' => User::AUTH_CUSTADMIN ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [] );
    }

    /**
     * As a PATCH, a body without `privs` keeps it - and the other fields of the link stay as
     * they were whatever is sent.
     */
    public function testAnEmptyPatchIsANoOp(): void
    {
        $user   = $this->getCustUser();
        $before = $this->c2u( self::IMAGINE, $user->id )->getAttributes();

        $this->api()->patchJson( $this->url( self::IMAGINE, $user->id ), [] )
            ->assertOk()
            ->assertJsonPath( 'user.privs', User::AUTH_CUSTUSER )
            ->assertJsonPath( 'changed', [] );

        $this->api()->patchJson( $this->url( self::IMAGINE, $user->id ), [
            'extra_attributes' => [ 'created_by' => [ 'type' => 'forged' ] ],
            'last_login_from'  => '192.0.2.1',
            'customer_id'      => self::HEANET,
        ] )->assertOk()->assertJsonPath( 'changed', [] );

        $this->assertEquals( $before, $this->c2u( self::IMAGINE, $user->id )->getAttributes() );
    }

    public function testAPrivilegeChangeIsValidated(): void
    {
        $user = $this->getCustUser();

        foreach( [ 0, 4, 'abc', null ] as $privs ) {
            $this->api()->patchJson( $this->url( self::IMAGINE, $user->id ), [ 'privs' => $privs ] )
                ->assertStatus( 422 )
                ->assertJsonValidationErrors( [ 'privs' ] );
        }

        // superuser privileges only on an internal member:
        $this->api()->patchJson( $this->url( self::IMAGINE, $user->id ), [ 'privs' => User::AUTH_SUPERUSER ] )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'privs' ] );

        $this->assertSame( User::AUTH_CUSTUSER, (int)$this->c2u( self::IMAGINE, $user->id )->privs );
    }

    /**
     * Promoting a user to superuser is refused unless this API manages superusers - on the
     * internal member too, where the web would allow it.
     */
    public function testAPromotionToSuperuserIsRefusedByDefault(): void
    {
        Mail::fake();

        $user = $this->getCustUser();

        $this->link( self::INTERNAL, $user->id )->assertStatus( 201 );

        $this->api()->patchJson( $this->url( self::INTERNAL, $user->id ), [ 'privs' => User::AUTH_SUPERUSER ] )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'privs' ] );

        $this->assertSame( User::AUTH_CUSTUSER, (int)$this->c2u( self::INTERNAL, $user->id )->privs );

        $this->manageSuperusers();

        $this->api()->patchJson( $this->url( self::INTERNAL, $user->id ), [ 'privs' => User::AUTH_SUPERUSER ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [ 'privs' ] );
    }

    /**
     * Unless this API manages superusers, the links of a user who holds superuser privileges
     * stay as they are: no new member, no demotion - which would lock an administrator out -
     * and no unlinking. An empty PATCH is refused as a change to the superuser, not as a
     * request for privilege 3: it sends none.
     */
    public function testASuperusersLinksAreLeftAloneByDefault(): void
    {
        Mail::fake();

        $this->manageSuperusers();

        $this->api()->post( $this->url( self::INTERNAL ), [
            'name' => 'Linked Superuser', 'username' => 'linktest-su', 'email' => 'linktest-su@example.com',
            'privs' => User::AUTH_SUPERUSER,
        ] )->assertStatus( 201 );

        $su = User::where( 'username', 'linktest-su' )->firstOrFail();

        $this->link( self::IMAGINE, $su->id )->assertStatus( 201 );

        $this->manageSuperusers( false );

        $this->link( self::HEANET, $su->id )->assertStatus( 409 );
        $this->assertNull( $this->c2u( self::HEANET, $su->id ) );

        foreach( [ [ 'privs' => User::AUTH_CUSTADMIN ], [] ] as $body ) {
            $this->api()->patchJson( $this->url( self::INTERNAL, $su->id ), $body )
                ->assertStatus( 409 )
                ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'superuser' ) );
        }

        // the user is a superuser, whichever link the request is about:
        $this->api()->patchJson( $this->url( self::IMAGINE, $su->id ), [ 'privs' => User::AUTH_CUSTADMIN ] )->assertStatus( 409 );
        $this->api()->deleteJson( $this->url( self::IMAGINE, $su->id ) )->assertStatus( 409 );

        $this->assertSame( User::AUTH_SUPERUSER, (int)$this->c2u( self::INTERNAL, $su->id )->privs );
        $this->assertSame( User::AUTH_CUSTUSER, (int)$this->c2u( self::IMAGINE, $su->id )->privs );

        $this->api()->getJson( $this->url( self::INTERNAL, $su->id ) )->assertOk();
    }

    /**
     * A link which does not exist is a 404 - not a 422 about the body of the request.
     */
    public function testChangingALinkWhichDoesNotExistIs404(): void
    {
        $user = $this->getCustUser();

        $this->api()->patchJson( $this->url( self::HEANET, $user->id ), [] )->assertNotFound();
        $this->api()->patchJson( $this->url( self::HEANET, $user->id ), [ 'privs' => 'abc' ] )->assertNotFound();
        $this->api()->patchJson( $this->url( 99999999, $user->id ), [ 'privs' => 1 ] )->assertNotFound();
        $this->api()->patchJson( $this->url( self::HEANET, 99999999 ), [ 'privs' => 1 ] )->assertNotFound();
    }

    /**
     * IXP Manager reads the key owner's privilege from its link to its default member. Lowering
     * it would turn every further request into a 403.
     */
    public function testTheKeyOwnerCannotBeDemotedOnItsDefaultMember(): void
    {
        Mail::fake();

        // the owner is a superuser, so this only comes into play where superusers are managed:
        $this->manageSuperusers();

        $owner = $this->getSuperUser();

        // a second active superuser on the internal member, so that the web's "last user with
        // this privilege" guard does not apply and the owner guard has to hold on its own:
        $this->api()->post( self::BASE . '/member/' . self::INTERNAL . '/user', [
            'name' => 'Second Superuser', 'username' => 'linktest-super', 'email' => 'linktest-super@example.com',
            'privs' => User::AUTH_SUPERUSER,
        ] )->assertStatus( 201 );

        $this->api()->patchJson( $this->url( self::INTERNAL, $owner->id ), [ 'privs' => User::AUTH_CUSTADMIN ] )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'default' ) );

        $this->assertSame( User::AUTH_SUPERUSER, (int)$this->c2u( self::INTERNAL, $owner->id )->privs );

        // keeping it is fine:
        $this->api()->patchJson( $this->url( self::INTERNAL, $owner->id ), [ 'privs' => User::AUTH_SUPERUSER ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [] );

        $this->api()->getJson( self::BASE . '/ping' )->assertOk();
    }

    /**
     * On another member of the key owner, the web's own guard applies: users may not demote
     * themselves while they are the last active user with their privilege there.
     */
    public function testTheKeyOwnerCannotDemoteItselfAsTheLastWithItsPrivilege(): void
    {
        Mail::fake();

        // the owner is a superuser, so this only comes into play where superusers are managed:
        $this->manageSuperusers();

        $owner = $this->getSuperUser();

        $this->link( self::IMAGINE, $owner->id, [ 'privs' => User::AUTH_CUSTADMIN ] )->assertStatus( 201 );

        // imcustadmin is a custadmin of Imagine too - so the owner is not the last one yet:
        $this->api()->patchJson( $this->url( self::IMAGINE, $owner->id ), [ 'privs' => User::AUTH_CUSTUSER ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [ 'privs' ] );

        // make the owner the only custadmin of Imagine:
        DB::table( 'customer_to_users' )->where( 'customer_id', self::IMAGINE )->where( 'user_id', $owner->id )
            ->update( [ 'privs' => User::AUTH_CUSTADMIN ] );
        DB::table( 'customer_to_users' )->where( 'customer_id', self::IMAGINE )->where( 'user_id', $this->getCustAdminUser()->id )
            ->update( [ 'privs' => User::AUTH_CUSTUSER ] );

        $this->api()->patchJson( $this->url( self::IMAGINE, $owner->id ), [ 'privs' => User::AUTH_CUSTUSER ] )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'only active user' ) );

        // the guard is about the key owner demoting itself - anyone else may be demoted:
        $this->api()->patchJson( $this->url( self::IMAGINE, $this->getCustUser()->id ), [ 'privs' => User::AUTH_CUSTADMIN ] )->assertOk();
        $this->api()->patchJson( $this->url( self::IMAGINE, $this->getCustUser()->id ), [ 'privs' => User::AUTH_CUSTUSER ] )->assertOk();
    }

    // ------------------------------------------------------------- DELETE member/{cust}/user/{u}

    /**
     * Removing a user's default member moves the default to the oldest remaining link, as the
     * web does; the link's login history goes with it.
     */
    public function testUnlinkingTheDefaultMember(): void
    {
        Mail::fake();

        $user = $this->getCustUser();

        $this->link( self::HEANET, $user->id )->assertStatus( 201 );
        $this->link( self::INTERNAL, $user->id )->assertStatus( 201 );

        $c2u = $this->c2u( self::IMAGINE, $user->id );

        DB::table( 'user_logins' )->insert( [ 'user_id' => $user->id, 'ip' => '127.0.0.1', 'at' => now(), 'customer_to_user_id' => $c2u->id ] );

        $this->api()->deleteJson( $this->url( self::IMAGINE, $user->id ) )
            ->assertOk()
            ->assertExactJson( [ 'deleted' => true ] );

        $this->assertNull( $this->c2u( self::IMAGINE, $user->id ) );
        $this->assertSame( 0, DB::table( 'user_logins' )->where( 'customer_to_user_id', $c2u->id )->count() );
        $this->assertSame( self::HEANET, (int)$user->fresh()->custid, 'the default member did not move to the oldest remaining link' );

        // a link which is not the default leaves the default alone:
        $this->api()->deleteJson( $this->url( self::INTERNAL, $user->id ) )->assertOk();
        $this->assertSame( self::HEANET, (int)$user->fresh()->custid );
    }

    /**
     * The new default member is one IXP Manager accepts as a default - active and not left -
     * even when an older link leads to a member which has left: ApiAuthenticate refuses every
     * key of a user whose default member is not active. Only when no such member remains does
     * the oldest remaining link win.
     */
    public function testUnlinkingTheDefaultMemberPrefersAnActiveMember(): void
    {
        Mail::fake();

        $user = $this->getCustUser();

        $this->link( self::HEANET, $user->id )->assertStatus( 201 );
        $this->link( self::INTERNAL, $user->id )->assertStatus( 201 );

        // HEAnet, the older link, has left:
        DB::table( 'cust' )->where( 'id', self::HEANET )->update( [ 'dateleave' => now()->subMonth()->format( 'Y-m-d' ) ] );

        $this->api()->deleteJson( $this->url( self::IMAGINE, $user->id ) )->assertOk();
        $this->assertSame( self::INTERNAL, (int)$user->fresh()->custid, 'the default moved to a member which has left' );

        // with nothing but HEAnet left, the oldest link it is:
        $admin = $this->getCustAdminUser();

        $this->link( self::HEANET, $admin->id )->assertStatus( 201 );

        $this->api()->deleteJson( $this->url( self::IMAGINE, $admin->id ) )->assertOk();
        $this->assertSame( self::HEANET, (int)$admin->fresh()->custid );
    }

    /**
     * A user without a member cannot log in, and the web crashes on this. The API refuses, and
     * points at deleting the user instead.
     */
    public function testTheLastLinkIsNotRemoved(): void
    {
        $user = User::where( 'username', 'hecustuser' )->firstOrFail();

        $this->api()->deleteJson( $this->url( self::HEANET, $user->id ) )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, "DELETE user/{$user->id}" )
                && str_contains( $m, '(id ' . self::HEANET . ')' ) );

        $this->assertNotNull( $this->c2u( self::HEANET, $user->id ) );
        $this->assertSame( self::HEANET, (int)$user->fresh()->custid );
    }

    /**
     * Removing a link locks what deleting the user locks, in the same order: the user's row,
     * then their links. Removing the default member writes the user's row; with the links
     * locked first, a concurrent DELETE user/{u} - holding the user's row, waiting for the
     * links - would deadlock with it. Two requests cannot be raced from inside one PHP process,
     * so this reads the order off the statements.
     */
    public function testUnlinkingLocksTheUserBeforeTheLinksAsDeletingTheUserDoes(): void
    {
        Mail::fake();

        $user = $this->getCustUser();

        $this->link( self::HEANET, $user->id )->assertStatus( 201 );

        $this->assertSame( [ 'user', 'customer_to_users' ], $this->lockedTables(
            fn() => $this->api()->deleteJson( $this->url( self::IMAGINE, $user->id ) )->assertOk()
        ), 'the order in which removing the default member locks the user and the links' );

        $this->assertSame( [ 'user', 'customer_to_users' ], $this->lockedTables(
            fn() => $this->api()->deleteJson( self::BASE . "/user/{$user->id}" )->assertOk()
        ), 'the order in which deleting the user locks the user and the links' );
    }

    /**
     * What a request finds once it holds the locks counts, not what it found on arrival. A user
     * deleted meanwhile, or a link removed meanwhile, is a 404 - as the same request made
     * afterwards would be - rather than a 409 calling the member the user's only one.
     */
    public function testUnlinkingWhatWentAwayMeanwhileIs404(): void
    {
        Mail::fake();

        $user = $this->getCustUser();

        $this->link( self::HEANET, $user->id )->assertStatus( 201 );

        // DELETE user/{u} commits while this request waits for the user's row:
        $this->meanwhile( function() use ( $user ) {
            $links = CustomerToUser::where( 'user_id', $user->id )->pluck( 'id' );

            DB::table( 'user_logins' )->whereIn( 'customer_to_user_id', $links )->delete();
            DB::table( 'customer_to_users' )->whereIn( 'id', $links )->delete();
            DB::table( 'log' )->where( 'user_id', $user->id )->delete();
            DB::table( 'user' )->where( 'id', $user->id )->delete();
        } );

        $this->api()->deleteJson( $this->url( self::HEANET, $user->id ) )
            ->assertNotFound()
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'deleted' ) );

        // the same DELETE member/{cust}/user/{u} commits first:
        $this->meanwhile( fn() => DB::table( 'customer_to_users' )
            ->where( 'customer_id', self::HEANET )->where( 'user_id', $user->id )->delete() );

        $this->api()->deleteJson( $this->url( self::HEANET, $user->id ) )
            ->assertNotFound()
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'not linked' ) );

        $this->assertNotNull( $this->c2u( self::HEANET, $user->id ), 'a refused request changed something' );
        $this->assertNotNull( $this->c2u( self::IMAGINE, $user->id ) );
    }

    /**
     * Whether the user holds superuser privileges is asked under the locks as well. Here
     * another request - a superuser's web session, say - makes the user a superuser on another
     * member while this one waits; asked on arrival, the link would be removed all the same.
     */
    public function testUnlinkingAUserMadeASuperuserMeanwhileIsRefused(): void
    {
        Mail::fake();

        $user = $this->getCustUser();

        $this->link( self::HEANET, $user->id )->assertStatus( 201 );

        $this->meanwhile( fn() => DB::table( 'customer_to_users' )
            ->where( 'customer_id', self::IMAGINE )->where( 'user_id', $user->id )
            ->update( [ 'privs' => User::AUTH_SUPERUSER ] ) );

        $this->api()->deleteJson( $this->url( self::HEANET, $user->id ) )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'superuser' ) );

        $this->assertNotNull( $this->c2u( self::HEANET, $user->id ), 'the link of a superuser was removed' );
    }

    /**
     * Whether the link removed is the default, and so whether the default moves, is read from
     * the user's row under its lock. Here another request has just removed the default member
     * and moved the default onto the very member this request removes; judged by the user as
     * it was loaded, the default would be left on a member the user no longer belongs to.
     */
    public function testUnlinkingFollowsADefaultMovedMeanwhile(): void
    {
        Mail::fake();

        $user = $this->getCustUser();

        $this->link( self::HEANET, $user->id )->assertStatus( 201 );
        $this->link( self::INTERNAL, $user->id )->assertStatus( 201 );

        // DELETE member/IMAGINE/user/{u} commits while this request waits:
        $this->meanwhile( function() use ( $user ) {
            $link = $this->c2u( self::IMAGINE, $user->id );

            DB::table( 'user_logins' )->where( 'customer_to_user_id', $link->id )->delete();
            DB::table( 'customer_to_users' )->where( 'id', $link->id )->delete();
            DB::table( 'user' )->where( 'id', $user->id )->update( [ 'custid' => self::HEANET ] );
        } );

        $this->api()->deleteJson( $this->url( self::HEANET, $user->id ) )->assertOk();

        $this->assertSame( self::INTERNAL, (int)$user->fresh()->custid, 'the default member was left on a removed link' );
    }

    public function testTheKeyOwnerKeepsItsDefaultMember(): void
    {
        Mail::fake();

        // the owner is a superuser, so this only comes into play where superusers are managed:
        $this->manageSuperusers();

        $owner = $this->getSuperUser();

        $this->link( self::HEANET, $owner->id )->assertStatus( 201 );

        $this->api()->deleteJson( $this->url( self::INTERNAL, $owner->id ) )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'API key' ) );

        $this->assertNotNull( $this->c2u( self::INTERNAL, $owner->id ) );

        // any other link of the owner may go:
        $this->api()->deleteJson( $this->url( self::HEANET, $owner->id ) )->assertOk();

        $this->api()->getJson( self::BASE . '/ping' )->assertOk();
    }

    /**
     * Which member is the key owner's default is read from the owner's row under its lock, too.
     * Here the owner switches its default member in the web UI while this request waits; judged
     * by the owner as the request found it on arrival, the link it now reads its privilege from
     * would be removed.
     */
    public function testUnlinkingTheKeyOwnersDefaultMadeMeanwhileIsRefused(): void
    {
        Mail::fake();

        // the owner is a superuser, so this only comes into play where superusers are managed:
        $this->manageSuperusers();

        $owner = $this->getSuperUser();

        $this->link( self::HEANET, $owner->id )->assertStatus( 201 );

        $this->meanwhile( fn() => DB::table( 'user' )->where( 'id', $owner->id )->update( [ 'custid' => self::HEANET ] ) );

        $this->api()->deleteJson( $this->url( self::HEANET, $owner->id ) )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'API key' ) );

        $this->assertNotNull( $this->c2u( self::HEANET, $owner->id ), "the link to the key owner's default member was removed" );
        $this->assertSame( self::HEANET, (int)$owner->fresh()->custid );
    }

    public function testUnlinkingALinkWhichDoesNotExistIs404(): void
    {
        $this->api()->deleteJson( $this->url( self::HEANET, $this->getCustUser()->id ) )->assertNotFound();
        $this->api()->deleteJson( $this->url( 99999999, $this->getCustUser()->id ) )->assertNotFound();
    }

    // ------------------------------------------------------------- access

    public function testANonSuperuserKeyIsRefused(): void
    {
        $user = $this->getCustUser();

        $this->link( self::HEANET, $user->id, [ 'privs' => User::AUTH_CUSTUSER ], self::API_KEY_CUSTUSER )->assertForbidden();
        $this->api( self::API_KEY_CUSTUSER )->patchJson( $this->url( self::IMAGINE, $user->id ), [ 'privs' => 2 ] )->assertForbidden();
        $this->api( self::API_KEY_CUSTUSER )->deleteJson( $this->url( self::IMAGINE, $user->id ) )->assertForbidden();

        $this->assertNull( $this->c2u( self::HEANET, $user->id ) );
        $this->assertSame( User::AUTH_CUSTUSER, (int)$this->c2u( self::IMAGINE, $user->id )->privs );
    }
}
