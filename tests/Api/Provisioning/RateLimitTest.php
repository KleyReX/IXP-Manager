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

use Illuminate\Cache\{
    ArrayStore,
    RateLimiter,
    Repository
};
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\{
    DB,
    Hash
};
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

use IXP\Http\Middleware\ApiAuthenticate;
use IXP\Http\Middleware\Provisioning\{
    RestrictKeySourceAddress,
    ThrottleByKeyOwner
};
use IXP\Models\User;

use Tests\TestCase;

/**
 * The rate limit counts the requests of each user - the owner of the key - once the request has
 * authenticated, whatever address it comes from.
 *
 * Laravel's `throttle` middleware would be sorted ahead of the authentication by the kernel's
 * middleware priority, where no user is known, and so count per source address: callers
 * behind one address would share the limit, and requests with an invalid key would use it up.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class RateLimitTest extends TestCase
{
    private const string URL = '/admin/api/v4/provisioning/ping';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // a counter of its own for every test, whichever cache store is configured
        $this->app->instance( RateLimiter::class, new RateLimiter( new Repository( new ArrayStore() ) ) );

        config( [ 'ixp_api.provisioning.rate_limit' => 2 ] );
    }

    private function ping( string $key ): TestResponse
    {
        return $this->getJson( self::URL, [ 'X-IXP-Manager-API-Key' => $key ] );
    }

    /**
     * A second, legacy key for a user.
     */
    private function legacyKeyFor( int $userId ): string
    {
        $key = 'rate-limit-test-legacy-key-' . $userId;

        DB::table( 'api_keys' )->insert( [
            'user_id'     => $userId,
            'api_key'     => $key,
            'expires'     => now()->addYear(),
            'allowed_ips' => '',
            'description' => 'RateLimitTest',
            'created_at'  => now(),
        ] );

        return $key;
    }

    /**
     * Another superuser, on the same member as the seeded one.
     */
    private function anotherSuperUser(): int
    {
        $id = DB::table( 'user' )->insertGetId( [
            'custid'     => 1,
            'username'   => 'ratelimitsecond',
            'password'   => Hash::make( Str::random( 16 ) ),
            'email'      => 'ratelimitsecond@example.com',
            'disabled'   => 0,
            'created_at' => now(),
        ] );

        DB::table( 'customer_to_users' )->insert( [
            'customer_id' => 1,
            'user_id'     => $id,
            'privs'       => User::AUTH_SUPERUSER,
            'created_at'  => now(),
        ] );

        return $id;
    }

    public function test_the_limit_is_shared_by_the_keys_of_a_user(): void
    {
        $legacy = $this->legacyKeyFor( $this->getSuperUser()->id );

        $this->ping( self::API_KEY_SUPERUSER )->assertOk()
            ->assertHeader( 'X-RateLimit-Limit', 2 )
            ->assertHeader( 'X-RateLimit-Remaining', 1 );

        $this->ping( $legacy )->assertOk()
            ->assertHeader( 'X-RateLimit-Remaining', 0 );

        $this->ping( self::API_KEY_SUPERUSER )->assertStatus( 429 )
            ->assertHeader( 'Retry-After' )
            ->assertHeader( 'X-RateLimit-Limit', 2 )
            ->assertHeader( 'X-RateLimit-Remaining', 0 )
            ->assertJsonPath( 'message', 'Too Many Attempts.' );
    }

    /**
     * Another user calling from the same address has a limit of its own.
     */
    public function test_users_behind_one_address_do_not_share_the_limit(): void
    {
        $other = $this->legacyKeyFor( $this->anotherSuperUser() );

        $this->ping( self::API_KEY_SUPERUSER )->assertOk();
        $this->ping( self::API_KEY_SUPERUSER )->assertOk();
        $this->ping( self::API_KEY_SUPERUSER )->assertStatus( 429 );

        $this->ping( $other )->assertOk();
    }

    /**
     * Requests which do not authenticate, or are refused before they reach the endpoint, do not
     * count: they cannot use up the limit of the key's owner. Their answers carry no
     * `X-RateLimit-*` headers either - they never got as far as the limit.
     */
    public function test_refused_requests_do_not_count(): void
    {
        $key = [ 'X-IXP-Manager-API-Key' => self::API_KEY_SUPERUSER ];

        foreach( range( 1, 5 ) as $i ) {
            $this->ping( 'ixpm_not_a_real_key' )->assertUnauthorized()->assertHeaderMissing( 'X-RateLimit-Limit' );
            $this->ping( self::API_KEY_CUSTUSER )->assertForbidden()->assertHeaderMissing( 'X-RateLimit-Limit' );

            $this->getJson( '/admin/api/v4/provisioning/member/999999999', $key )
                ->assertNotFound()->assertHeaderMissing( 'X-RateLimit-Limit' );

            $this->getJson( self::URL, $key + [ 'X-Correlation-Id' => 'not valid' ] )
                ->assertUnprocessable()->assertHeaderMissing( 'X-RateLimit-Limit' );
        }

        $this->ping( self::API_KEY_SUPERUSER )->assertOk()->assertHeader( 'X-RateLimit-Remaining', 1 );
    }

    /**
     * A request which counted carries the headers whatever the endpoint answers - here a `422`
     * from the endpoint's own validation.
     */
    public function test_a_request_which_counted_carries_the_headers_on_an_error_too(): void
    {
        $this->getJson( '/admin/api/v4/provisioning/port/free?limit=0', [ 'X-IXP-Manager-API-Key' => self::API_KEY_SUPERUSER ] )
            ->assertUnprocessable()
            ->assertHeader( 'X-RateLimit-Limit', 2 )
            ->assertHeader( 'X-RateLimit-Remaining', 1 );
    }

    /**
     * The setting is read on every request; zero switches the limit off.
     */
    public function test_zero_switches_the_limit_off(): void
    {
        config( [ 'ixp_api.provisioning.rate_limit' => 0 ] );

        foreach( range( 1, 4 ) as $i ) {
            $this->ping( self::API_KEY_SUPERUSER )->assertOk()->assertHeaderMissing( 'X-RateLimit-Limit' );
        }
    }

    /**
     * The limit is applied after the authentication and the allow-lists, and Laravel's own
     * throttle - which the middleware priority would sort ahead of them - is not in the stack.
     */
    public function test_the_limit_is_applied_last(): void
    {
        $this->app->make( \Illuminate\Contracts\Http\Kernel::class );

        $stack = array_map(
            fn( $m ) => is_string( $m ) ? explode( ':', $m )[ 0 ] : get_debug_type( $m ),
            app( 'router' )->gatherRouteMiddleware( \Route::getRoutes()->getByName( 'api-v4-provisioning@ping' ) )
        );

        $this->assertNotContains( ThrottleRequests::class, $stack );
        $this->assertSame( ThrottleByKeyOwner::class, end( $stack ) );
        $this->assertGreaterThan( array_search( ApiAuthenticate::class, $stack, true ), array_search( ThrottleByKeyOwner::class, $stack, true ) );
        $this->assertGreaterThan( array_search( RestrictKeySourceAddress::class, $stack, true ), array_search( ThrottleByKeyOwner::class, $stack, true ) );
    }
}
