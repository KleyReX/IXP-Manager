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

use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

use IXP\Http\Middleware\ApiAuthenticate;
use IXP\Http\Middleware\Provisioning\{
    RecordWebhookOrigin,
    RequireApiKey,
    RestrictKeySourceAddress,
    RestrictSourceAddress
};
use IXP\Support\Provisioning\SourceAddressAllowList;

use Tests\TestCase;

/**
 * The guards around the provisioning endpoints.
 *
 * These are the only endpoints in IXP Manager which let an external caller create business
 * objects, so what keeps them shut matters as much as what they do.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class AccessControlTest extends TestCase
{
    private const string URL = '/admin/api/v4/provisioning/ping';

    /**
     * The address matcher on its own, without the HTTP stack: the logic is worth testing
     * directly, over more cases than requests would cover.
     */
    private function permits( string $source, string $list ): bool
    {
        return SourceAddressAllowList::permits( $source, $list );
    }

    /**
     * The token identifier of the superuser's test key - the column it is found by.
     */
    private function superuserKeyIdentifier(): string
    {
        return explode( '_', self::API_KEY_SUPERUSER )[ 1 ];
    }

    // ------------------------------------------------------------- the key requirement

    /**
     * A logged-in superuser's browser must not reach these endpoints on its session cookie.
     *
     * This is the point of RequireApiKey. `apibase` starts a session and ApiAuthenticate only
     * looks for a key when Auth::check() is false - so without this guard, any page able to
     * make an administrator's browser issue a request could create a member. There is no CSRF
     * token in the way either, because the group deliberately omits `web`.
     */
    public function test_a_browser_session_is_not_accepted_instead_of_a_key(): void
    {
        $this->actingAs( $this->getSuperUser() );

        $response = $this->get( self::URL );

        $response->assertStatus( 401 );
        $response->assertJsonPath( 'message', fn( $m ) => str_contains( $m, 'API key' ) );
    }

    public function test_a_key_is_still_accepted(): void
    {
        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->get( self::URL )
            ->assertStatus( 200 );
    }

    /**
     * The guard can be switched off for an installation which accepts a browser session in
     * place of a key, as the rest of API v4 does.
     */
    public function test_the_key_requirement_can_be_disabled(): void
    {
        config( [ 'ixp_api.provisioning.require_api_key' => false ] );

        $this->actingAs( $this->getSuperUser() );

        // Now the session is enough - ApiAuthenticate accepts an already-authenticated user.
        $this->get( self::URL )->assertStatus( 200 );
    }

    /**
     * A session must not vouch for a key which is worthless.
     *
     * ApiAuthenticate never validates the key while Auth::check() is true, so a session plus
     * any value in the header would get through unless RequireApiKey discards the session - the
     * key never checked, and its allow-list never applied.
     */
    public function test_a_browser_session_does_not_vouch_for_a_bogus_key(): void
    {
        $this->actingAs( $this->getSuperUser() );

        $this->withHeader( 'X-IXP-Manager-API-Key', 'ixpm_not_a_real_key' )
            ->get( self::URL )
            ->assertStatus( 401 );
    }

    /**
     * A browser's cookies must not vouch for a bogus key either.
     *
     * actingAs() above puts a user on the guard without any cookie, so it shows that the user
     * already resolved is forgotten - not that the cookies are discarded. A real browser sends
     * its remember-me cookie, from which the guard would log it in again once the session has
     * started; ApiAuthenticate would then skip the key, and its allow-list with it.
     */
    public function test_a_remember_me_cookie_does_not_vouch_for_a_bogus_key(): void
    {
        $response = $this->post( '/login', [ 'username' => 'travis', 'password' => 'travisci', 'remember' => 'on' ] );
        $this->assertAuthenticated();
        $cookie = $response->getCookie( Auth::getRecallerName() )->getValue();

        // the cookie on its own logs a browser in: with the key requirement off, that is enough
        // (get(), not getJson(): the test client sends no cookies with a JSON request)
        $this->startNewBrowserSession();
        config( [ 'ixp_api.provisioning.require_api_key' => false ] );

        $this->withCookie( Auth::getRecallerName(), $cookie )->get( self::URL )->assertOk();
        $this->assertTrue( Auth::viaRemember(), 'the cookie did not log the browser in - this test proves nothing' );

        // with the key requirement on, the cookie is discarded and the key alone decides
        $this->startNewBrowserSession();
        config( [ 'ixp_api.provisioning.require_api_key' => true ] );

        $this->withCookie( Auth::getRecallerName(), $cookie )
            ->get( self::URL, [ 'X-IXP-Manager-API-Key' => 'ixpm_not_a_real_key' ] )
            ->assertUnauthorized();
    }

    /**
     * RequireApiKey leaves no cookie on a request which carries a key.
     */
    public function test_require_api_key_discards_every_cookie(): void
    {
        $r = Request::create( self::URL, 'GET', [], [ 'laravel_session' => 'a', Auth::getRecallerName() => 'b', 'other' => 'c' ], [], [ 'HTTP_X_IXP_MANAGER_API_KEY' => 'ixpm_x' ] );

        ( new RequireApiKey() )->handle( $r, fn() => response( '' ) );

        $this->assertSame( 0, $r->cookies->count() );
    }

    /**
     * Drop the session and the guard's user, as if the browser came back later with only its
     * cookies.
     */
    private function startNewBrowserSession(): void
    {
        $this->flushSession();
        $this->app[ 'auth' ]->forgetGuards();
    }

    /**
     * With a session and a valid key, the key decides - not the user of the session.
     */
    public function test_the_key_not_the_session_decides_the_privilege(): void
    {
        $this->actingAs( $this->getSuperUser() );

        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_CUSTUSER )
            ->get( self::URL )
            ->assertStatus( 403 );
    }

    // ------------------------------------------------------------- source addresses

    public function test_an_empty_allow_list_permits_everything(): void
    {
        $this->assertTrue( $this->permits( '192.0.2.10', '' ) );
        $this->assertTrue( $this->permits( '2001:db8::1', '   ' ) );
    }

    public function test_a_single_address_matches_exactly(): void
    {
        $this->assertTrue(  $this->permits( '192.0.2.10', '192.0.2.10' ) );
        $this->assertFalse( $this->permits( '192.0.2.11', '192.0.2.10' ) );
    }

    public function test_several_entries_are_alternatives(): void
    {
        $list = '192.0.2.10, 198.51.100.5 ,203.0.113.7';

        $this->assertTrue(  $this->permits( '198.51.100.5', $list ) );
        $this->assertFalse( $this->permits( '198.51.100.6', $list ) );
    }

    public function test_ipv4_cidr_ranges(): void
    {
        $this->assertTrue(  $this->permits( '198.51.100.1',   '198.51.100.0/24' ) );
        $this->assertTrue(  $this->permits( '198.51.100.255', '198.51.100.0/24' ) );
        $this->assertFalse( $this->permits( '198.51.101.1',   '198.51.100.0/24' ) );

        // a boundary which needs the partial-byte mask to be right
        $this->assertTrue(  $this->permits( '192.0.2.127', '192.0.2.0/25' ) );
        $this->assertFalse( $this->permits( '192.0.2.128', '192.0.2.0/25' ) );
    }

    public function test_ipv6_cidr_ranges(): void
    {
        $this->assertTrue(  $this->permits( '2001:db8:0:1::5', '2001:db8::/32' ) );
        $this->assertFalse( $this->permits( '2001:db9::5',     '2001:db8::/32' ) );

        // notation must not matter
        $this->assertTrue( $this->permits( '2001:0db8:0000:0001:0000:0000:0000:0005', '2001:db8::/32' ) );
    }

    /**
     * An IPv4 address must never match an IPv6 range or the reverse - the packed forms differ
     * in length, and a naive comparison would produce a false positive.
     */
    public function test_address_families_do_not_cross(): void
    {
        $this->assertFalse( $this->permits( '192.0.2.1',  '2001:db8::/32' ) );
        $this->assertFalse( $this->permits( '2001:db8::1', '192.0.2.0/24' ) );
    }

    public function test_a_malformed_entry_does_not_match(): void
    {
        $this->assertFalse( $this->permits( '192.0.2.1', 'not-an-address' ) );
        $this->assertFalse( $this->permits( '192.0.2.1', '192.0.2.0/99' ) );
        $this->assertFalse( $this->permits( '192.0.2.1', '192.0.2.0/-1' ) );
        $this->assertFalse( $this->permits( '192.0.2.1', '192.0.2.0 / 24' ) );
        $this->assertFalse( $this->permits( '192.0.2.1', '/24' ) );
        $this->assertFalse( $this->permits( '192.0.2.1', '192.0.2.0/24/8' ) );
    }

    /**
     * A prefix length which is not a plain number must not be read as `/0` - that would admit
     * every address of the family. Cast to an integer, the prefix length of '192.0.2.10/' or
     * '10.0.0.0/x' would be 0 and let every IPv4 address through.
     */
    public function test_a_malformed_prefix_length_does_not_admit_the_whole_family(): void
    {
        foreach( [ '192.0.2.0/', '192.0.2.0/abc', '192.0.2.0/0x18', '192.0.2.0/2a', '192.0.2.0/24x', '192.0.2.0/ 24', '192.0.2.0/+24' ] as $entry ) {
            $this->assertFalse( $this->permits( '203.0.113.1', $entry ), $entry );
        }

        $this->assertFalse( $this->permits( '2001:db9::1', '2001:db8::/' ) );
        $this->assertFalse( $this->permits( '2001:db9::1', '2001:db8::/x' ) );
    }

    /**
     * A list of nothing but malformed entries is not an empty list: it admits nobody.
     */
    public function test_a_list_of_malformed_entries_admits_nobody(): void
    {
        $this->assertFalse( $this->permits( '192.0.2.1', '192.0.2.0/, nonsense' ) );
        $this->assertFalse( $this->permits( '2001:db8::1', '2001:db8::/' ) );
    }

    /**
     * `0` is a malformed entry like any other, not a blank one. Dropping blank entries by
     * truthiness would drop `0` as well, and a list of `0` would be taken for an empty list and
     * admit everybody, without anything being logged.
     */
    public function test_a_zero_entry_is_malformed_not_blank(): void
    {
        Log::spy();

        $this->assertFalse( $this->permits( '203.0.113.1', '0' ) );
        $this->assertFalse( $this->permits( '2001:db8::1', '0, 0' ) );
        $this->assertFalse( $this->permits( '203.0.113.1', ' 0 ,' ) );

        Log::shouldHaveReceived( 'error' )->times( 4 )->withArgs( fn( $message ) => str_contains( $message, "'0'" ) );
    }

    /**
     * Separators alone leave nothing to check: such a list is empty, not malformed.
     */
    public function test_a_list_of_separators_only_is_empty(): void
    {
        $this->assertTrue( $this->permits( '203.0.113.1', ',' ) );
        $this->assertTrue( $this->permits( '203.0.113.1', ' , ,' ) );
    }

    /**
     * Whoever wrote a malformed entry is told: it is logged as an error.
     */
    public function test_a_malformed_entry_is_logged(): void
    {
        Log::spy();

        $this->assertFalse( $this->permits( '203.0.113.1', '192.0.2.0/24, 10.0.0.0/x' ) );

        Log::shouldHaveReceived( 'error' )->once()->withArgs( fn( $message ) => str_contains( $message, "'10.0.0.0/x'" ) );
    }

    /**
     * `/0` written as such is a deliberate "everything of this family", and honoured.
     */
    public function test_a_deliberate_zero_prefix_admits_its_family(): void
    {
        $this->assertTrue(  $this->permits( '203.0.113.1', '0.0.0.0/0' ) );
        $this->assertTrue(  $this->permits( '2001:db9::1', '::/0' ) );
        $this->assertFalse( $this->permits( '2001:db9::1', '0.0.0.0/0' ) );
    }

    /**
     * A malformed entry must not open the door for everything else either.
     */
    public function test_a_malformed_entry_alongside_a_valid_one(): void
    {
        $this->assertTrue(  $this->permits( '192.0.2.1', 'nonsense, 192.0.2.0/24' ) );
        $this->assertFalse( $this->permits( '203.0.113.1', 'nonsense, 192.0.2.0/24' ) );
    }

    /**
     * The global allow-list refuses a source address before anything else is looked at.
     *
     * Run after `api/v4`, it would let a caller from an address it excludes tell an unknown id
     * (404) from an existing one (401) and a valid key from an invalid one, and a valid key used
     * from there would have its last_seen_at and last_seen_from overwritten before the 403.
     */
    public function test_the_global_allow_list_is_applied_before_the_key_and_the_ids(): void
    {
        // the test client connects from 127.0.0.1, which this list does not allow:
        config( [ 'ixp_api.provisioning.allowed_ips' => '192.0.2.1' ] );

        DB::table( 'api_keys' )->where( 'token_identifier', $this->superuserKeyIdentifier() )
            ->update( [ 'last_seen_at' => '2020-01-01 00:00:00', 'last_seen_from' => '198.51.100.1' ] );

        $this->getJson( self::URL )->assertForbidden();

        foreach( [ 'member/999999', 'member/2' ] as $path ) {
            $this->getJson( "/admin/api/v4/provisioning/{$path}", [ 'X-IXP-Manager-API-Key' => 'ixpm_x' ] )
                ->assertForbidden()
                ->assertJsonPath( 'message', 'This source address is not permitted to use the provisioning API.' );
        }

        $this->getJson( self::URL, [ 'X-IXP-Manager-API-Key' => self::API_KEY_SUPERUSER ] )->assertForbidden();

        $key = DB::table( 'api_keys' )->where( 'token_identifier', $this->superuserKeyIdentifier() )->first();

        $this->assertSame( '2020-01-01 00:00:00', (string)$key->last_seen_at, 'a refused request must not touch the key' );
        $this->assertSame( '198.51.100.1', $key->last_seen_from );

        config( [ 'ixp_api.provisioning.allowed_ips' => '192.0.2.1, 127.0.0.1' ] );

        $this->getJson( self::URL, [ 'X-IXP-Manager-API-Key' => self::API_KEY_SUPERUSER ] )->assertOk();
    }

    /**
     * The allow-list of the key presented is enforced, once the key is known.
     */
    public function test_the_allow_list_of_a_key_is_enforced(): void
    {
        DB::table( 'api_keys' )->where( 'token_identifier', $this->superuserKeyIdentifier() )
            ->update( [ 'allowed_ips' => '192.0.2.1' ] );

        $this->getJson( self::URL, [ 'X-IXP-Manager-API-Key' => self::API_KEY_SUPERUSER ] )->assertForbidden();

        DB::table( 'api_keys' )->where( 'token_identifier', $this->superuserKeyIdentifier() )
            ->update( [ 'allowed_ips' => '192.0.2.1, 127.0.0.0/8' ] );

        $this->getJson( self::URL, [ 'X-IXP-Manager-API-Key' => self::API_KEY_SUPERUSER ] )->assertOk();
    }

    /**
     * A request which authenticated otherwise does not take on the allow-list of a key it only
     * names. With the key requirement switched off a browser session authenticates, and the
     * header is not checked; naming a key there - by its identifier, which is no secret - must
     * not make it the key of the request.
     */
    public function test_a_session_does_not_take_on_a_key_it_only_names(): void
    {
        config( [ 'ixp_api.provisioning.require_api_key' => false ] );

        DB::table( 'api_keys' )->where( 'token_identifier', $this->superuserKeyIdentifier() )
            ->update( [ 'allowed_ips' => '192.0.2.1' ] );

        $this->actingAs( $this->getSuperUser() );

        $this->getJson( self::URL, [ 'X-IXP-Manager-API-Key' => 'ixpm_' . $this->superuserKeyIdentifier() . '_x' ] )
            ->assertOk();

        // the key itself, in full, is the key of the request - and its allow-list applies
        $this->getJson( self::URL, [ 'X-IXP-Manager-API-Key' => self::API_KEY_SUPERUSER ] )
            ->assertForbidden();
    }

    /**
     * Nor does it take on a key which has expired: ApiAuthenticate refuses such a key, so it
     * cannot be the key the request authenticated with, in full as it is named.
     */
    public function test_a_session_does_not_take_on_an_expired_key(): void
    {
        config( [ 'ixp_api.provisioning.require_api_key' => false ] );

        DB::table( 'api_keys' )->where( 'token_identifier', $this->superuserKeyIdentifier() )
            ->update( [ 'allowed_ips' => '192.0.2.1', 'expires' => now()->subMinute() ] );

        $this->actingAs( $this->getSuperUser() );

        $this->getJson( self::URL, [ 'X-IXP-Manager-API-Key' => self::API_KEY_SUPERUSER ] )
            ->assertOk();

        // until it expires, the same key is the key of the request:
        DB::table( 'api_keys' )->where( 'token_identifier', $this->superuserKeyIdentifier() )
            ->update( [ 'expires' => now()->addDay() ] );

        $this->getJson( self::URL, [ 'X-IXP-Manager-API-Key' => self::API_KEY_SUPERUSER ] )
            ->assertForbidden();
    }

    /**
     * The guards run in the order the provider gives them. None of them may be moved by the
     * kernel's middleware priority: the global allow-list ahead of the key and the route model
     * binding, the key's own allow-list behind the authentication.
     */
    public function test_the_guards_run_in_order(): void
    {
        $order = $this->middlewareOrder( 'api-v4-provisioning@ping' );

        $this->assertTrue( $order( RestrictSourceAddress::class )    < $order( RequireApiKey::class ) );
        $this->assertTrue( $order( RestrictSourceAddress::class )    < $order( SubstituteBindings::class ) );
        $this->assertTrue( $order( RequireApiKey::class )            < $order( ApiAuthenticate::class ) );
        $this->assertTrue( $order( ApiAuthenticate::class )          < $order( RestrictKeySourceAddress::class ) );
        $this->assertTrue( $order( RestrictKeySourceAddress::class ) < $order( RecordWebhookOrigin::class ) );
    }

    /**
     * The position of each middleware of a route in the order it runs - the route's own and its
     * groups' alike, sorted by the kernel's middleware priority, as the router runs them.
     *
     * @return \Closure(string):int
     */
    private function middlewareOrder( string $route ): \Closure
    {
        // the HTTP kernel hands its groups, aliases and priority to the router when it is made
        $this->app->make( \Illuminate\Contracts\Http\Kernel::class );

        $stack = array_map(
            fn( $m ) => is_string( $m ) ? explode( ':', $m )[ 0 ] : get_debug_type( $m ),
            app( 'router' )->gatherRouteMiddleware( \Route::getRoutes()->getByName( $route ) )
        );

        return function( string $class ) use ( $stack ): int {
            $this->assertContains( $class, $stack );

            return (int)array_search( $class, $stack, true );
        };
    }

    /**
     * The allow-list of a legacy key is enforced as well: were only keys with the `ixpm_`
     * prefix looked up, a legacy key - the oldest and least rotated kind - would authenticate
     * with its allow-list ignored.
     */
    public function test_the_allow_list_of_a_legacy_key_is_enforced(): void
    {
        $key = 'provisioning-access-control-test-legacy-key';

        DB::table( 'api_keys' )->insert( [
            'user_id'     => $this->getSuperUser()->id,
            'api_key'     => $key,
            'expires'     => now()->addYear(),
            'allowed_ips' => '192.0.2.1',
            'description' => 'AccessControlTest legacy key',
            'created_at'  => now(),
        ] );

        // the test client connects from 127.0.0.1, which this key does not allow:
        $this->withHeader( 'X-IXP-Manager-API-Key', $key )->get( self::URL )->assertStatus( 403 );

        DB::table( 'api_keys' )->where( 'api_key', $key )->update( [ 'allowed_ips' => '127.0.0.1' ] );

        $this->withHeader( 'X-IXP-Manager-API-Key', $key )->get( self::URL )->assertStatus( 200 );
    }

    // ------------------------------------------------------------- the feature flag

    /**
     * The routes exist only because the test configuration switches the feature on.
     *
     * There is no way to assert the "off" case from inside the suite - routes are registered
     * once at boot - so this asserts the inverse: that the flag is what put them there, and
     * that an installation leaving it alone has nothing to secure.
     */
    public function test_the_feature_flag_is_what_registers_the_routes(): void
    {
        $this->assertTrue(
            (bool)config( 'ixp_api.provisioning.enabled' ),
            'the test environment has to switch the provisioning API on, or this suite checks nothing'
        );

        $this->assertTrue( \Route::has( 'api-v4-provisioning@ping' ) );
    }

    /**
     * Without the environment variable the feature must stay off.
     *
     * Read straight from the config file with the variable removed, because the test
     * environment sets it - and an installation which never heard of this feature must not
     * end up with endpoints that create members.
     */
    public function test_the_default_is_off(): void
    {
        $previous = getenv( 'IXP_API_PROVISIONING_ENABLED' );

        putenv( 'IXP_API_PROVISIONING_ENABLED' );
        unset( $_ENV[ 'IXP_API_PROVISIONING_ENABLED' ], $_SERVER[ 'IXP_API_PROVISIONING_ENABLED' ] );

        try {
            $config = require base_path( 'config/ixp_api.php' );

            $this->assertFalse(
                $config[ 'provisioning' ][ 'enabled' ],
                'the provisioning API must be off unless it is switched on explicitly'
            );
        } finally {
            if( $previous !== false ) {
                putenv( "IXP_API_PROVISIONING_ENABLED={$previous}" );
                $_ENV[ 'IXP_API_PROVISIONING_ENABLED' ] = $previous;
            }
        }
    }

    /**
     * Every route parameter of the provisioning API is a database id and must be constrained
     * to digits - otherwise MySQL casts '1abc' to 1 and the request reaches record 1. Checked
     * over the registered routes, so that a route added later cannot forget it.
     */
    public function test_every_route_parameter_is_constrained_to_digits(): void
    {
        $checked = 0;

        foreach( \Route::getRoutes() as $route ) {
            if( !str_starts_with( $route->uri(), 'admin/api/v4/provisioning/' ) ) {
                continue;
            }

            foreach( $route->parameterNames() as $parameter ) {
                $this->assertSame( '[0-9]+', $route->wheres[ $parameter ] ?? null,
                    "{$route->uri()}: {{$parameter}} is not constrained to digits" );
                $checked++;
            }
        }

        $this->assertGreaterThan( 0, $checked, 'no provisioning route parameters found' );

        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->getJson( '/admin/api/v4/provisioning/vlan/1abc' )
            ->assertNotFound();
    }
}
