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

namespace IXP\Providers;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

use IXP\Http\Middleware\Provisioning\ForceJsonResponse;
use IXP\Http\Middleware\Provisioning\RecordWebhookOrigin;
use IXP\Http\Middleware\Provisioning\RequireApiKey;
use IXP\Http\Middleware\Provisioning\RestrictKeySourceAddress;
use IXP\Http\Middleware\Provisioning\RestrictSourceAddress;
use IXP\Http\Middleware\Provisioning\ThrottleByKeyOwner;
use IXP\Http\Middleware\Provisioning\UseApplicationUrl;
use IXP\Models\User;
use IXP\Support\Provisioning\{
    ColumnCharsets,
    UnsupportedCharacters
};

/**
 * ProvisioningRouteServiceProvider
 *
 * Registers the provisioning API routes - stateless, machine-to-machine endpoints for
 * creating members, users and connections from an external system such as an ordering or
 * billing platform.
 *
 * These deliberately mirror RouteServiceProvider::mapApiExternalAuthSuperuserRoutes()
 * rather than mapApiAuthSuperuserRoutes():
 *
 *   - No `web` middleware, so no CSRF token is required. The existing POST endpoints under
 *     `admin/api/v4` are built for the browser: they sit in `web`, whose PreventRequestForgery
 *     wants the session's CSRF token (or a same-origin `Sec-Fetch-Site` header) and excepts
 *     `login` and nothing else.
 *   - Authentication is by API key (`api/v4` => apibase + apiauth), restricted to superusers
 *     via `assert.privilege`.
 *
 * Four things guard them, all configurable under `ixp_api.provisioning`:
 *
 *   1. **Off by default.** Without `IXP_API_PROVISIONING_ENABLED=true` the routes are never
 *      registered. An installation which has not asked for these endpoints does not have
 *      them - an upgrade cannot quietly expose an IXP to something it did not choose.
 *   2. **An API key is required.** `apibase` starts a session and ApiAuthenticate only looks
 *      for a key when `Auth::check()` is false, so without RequireApiKey a browser already
 *      logged in as a superuser would reach these endpoints on its cookie - and, `web` being
 *      absent, without a CSRF token. Tolerable for the read-only export endpoints this group
 *      is modelled on; not for endpoints which create members.
 *   3. **Source addresses can be restricted**, both globally and per key. The latter honours
 *      `api_keys.allowed_ips`, a column which exists on every key but which nothing in IXP
 *      Manager sets or reads - it is set in the database.
 *   4. **Rate limited** per user - the owner of the key, so several keys of one user share
 *      the limit - defaulting to 60 requests a minute. Only requests which authenticated and
 *      passed the allow-lists count.
 *
 * None of that replaces restricting `/admin` at the web server, which is what the prefix
 * introduced in v7.1.0 is for. It is a second lock on the same door.
 *
 * The `unsecured_api_access` fallback of RouteServiceProvider is deliberately NOT
 * reproduced: these endpoints write, so they must never be reachable without a key.
 *
 * This is kept as a separate provider - rather than another map*() method on
 * RouteServiceProvider - so that the feature stays additive: registering this class in
 * config/app.php, its settings in config/ixp_api.php and switching it on for the test suite
 * in phpunit.xml are the only changes it needs in pre-existing files.
 *
 * It also registers what the API needs outside its routes: the character sets of the columns
 * (ColumnCharsets), held for a request and forgotten after a migration, and the safety net for
 * text the database refuses (UnsupportedCharacters) - a render and a report callback of the
 * exception handler which act on provisioning routes only, so that App\Exceptions\Handler stays
 * as it is.
 *
 * Note that $namespace is deliberately left null: it would otherwise be applied globally
 * by setRootControllerNamespace(). The controller namespace is scoped to the route group
 * instead.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Providers
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class ProvisioningRouteServiceProvider extends ServiceProvider
{
    /**
     * The controller namespace for the provisioning API route group.
     *
     * @var string
     */
    protected string $apiNamespace = 'IXP\Http\Controllers\Api\V4\Provisioning';

    /**
     * Route parameters which are database ids, and so must be digits.
     *
     * Without the constraint, route model binding hands the value to MySQL, which casts a
     * string to a number by its leading digits: GET vlan/1abc answered with VLAN 1, and a
     * PATCH or DELETE of member/2abc would have changed member 2. With it, such a path is a
     * 404. Applied to the whole group, so a route added later cannot forget it.
     *
     * @var array<string,string>
     */
    public const array NUMERIC_PARAMETERS = [
        'cust'        => '[0-9]+',
        'contact'     => '[0-9]+',
        'u'           => '[0-9]+',
        'vi'          => '[0-9]+',
        'pi'          => '[0-9]+',
        'vli'         => '[0-9]+',
        'l2a'         => '[0-9]+',
        'vlan'        => '[0-9]+',
        'irrdbconfig' => '[0-9]+',
        'location'    => '[0-9]+',
        'cabinet'     => '[0-9]+',
        'pp'          => '[0-9]+',
        'cn'          => '[0-9]+',
        'switch'      => '[0-9]+',
    ];

    /**
     * Register the routes, the character sets of the columns and the safety net for text the
     * database refuses.
     *
     * @return void
     */
    #[\Override]
    public function register(): void
    {
        parent::register();

        $this->app->scoped( ColumnCharsets::class );

        $this->app->make( 'events' )->listen( MigrationsEnded::class, fn() => $this->app->make( ColumnCharsets::class )->forget() );

        $this->callAfterResolving( ExceptionHandler::class, function( ExceptionHandler $handler ): void {
            if( !$handler instanceof Handler ) {
                return;
            }

            $handler->renderable( fn( QueryException $e, Request $r ) => UnsupportedCharacters::render( $e, $r ) );
            $handler->reportable( fn( QueryException $e ) => UnsupportedCharacters::report( $e ) );
        } );
    }

    /**
     * Define the routes for the provisioning API.
     *
     * Called by the framework via loadRoutes().
     *
     * @return void
     */
    public function map(): void
    {
        // Off unless the operator has switched it on. An installation which has not asked for
        // these endpoints does not have them - the routes are never registered, so there is
        // nothing to reach and nothing to secure.
        if( !config( 'ixp_api.provisioning.enabled', false ) ) {
            return;
        }

        Route::group( [
            'middleware' => $this->middleware(),
            'namespace'  => $this->apiNamespace,
            'prefix'     => 'admin/api/v4/provisioning',
            'where'      => self::NUMERIC_PARAMETERS,
        ], function() {
            require base_path( 'routes/apiv4-provisioning.php' );
        } );
    }

    /**
     * The middleware stack, in the order it has to run.
     *
     * RestrictSourceAddress comes first: the global allow-list needs nothing but the source
     * address, so a caller from elsewhere is refused before its key is looked at or an id of
     * the path is looked up. RequireApiKey comes before `api/v4` so that a browser session is
     * rejected before ApiAuthenticate has a chance to accept it. RestrictKeySourceAddress comes
     * after, because it needs the resolved key to read that key's own allow-list.
     * RecordWebhookOrigin comes after that, so that only an authenticated, permitted request
     * stamps its origin on the outgoing webhooks - and after `api/v4`'s SubstituteBindings, so
     * that the models of the route are resolved when it touches them. ThrottleByKeyOwner comes
     * last, so that it counts per user and only what got that far. UseApplicationUrl, which
     * makes the links in the mails a request sends start with APP_URL, guards nothing; it runs
     * ahead of the guards, next to ForceJsonResponse.
     *
     * None of the provisioning middleware is in the kernel's $middlewarePriority, so the order
     * given here is the order they run in.
     *
     * @return array<int,string>
     */
    private function middleware(): array
    {
        return [
            ForceJsonResponse::class,
            UseApplicationUrl::class,
            RestrictSourceAddress::class,
            RequireApiKey::class,
            'api/v4',
            'assert.privilege:' . User::AUTH_SUPERUSER,
            RestrictKeySourceAddress::class,
            RecordWebhookOrigin::class,
            ThrottleByKeyOwner::class,
        ];
    }
}
