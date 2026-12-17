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

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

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
     * The guard can be switched off for an installation which wants the old behaviour.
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
     * Regression test. ApiAuthenticate never validates the key while Auth::check() is true, so
     * RequireApiKey used to let a session plus any value in the header through - the key never
     * checked, and its allow-list never applied.
     */
    public function test_a_browser_session_does_not_vouch_for_a_bogus_key(): void
    {
        $this->actingAs( $this->getSuperUser() );

        $this->withHeader( 'X-IXP-Manager-API-Key', 'ixpm_not_a_real_key' )
            ->get( self::URL )
            ->assertStatus( 401 );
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
     * every address of the family. Regression test: the prefix length used to be cast to an
     * integer, so '192.0.2.10/' or '10.0.0.0/x' let every IPv4 address through.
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
     * The allow-list of a legacy key is enforced as well.
     *
     * Regression test. Only keys with the `ixpm_` prefix used to be looked up, so a legacy
     * key - the oldest and least rotated kind - authenticated with its allow-list ignored.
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
