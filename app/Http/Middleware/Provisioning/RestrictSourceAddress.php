<?php

namespace IXP\Http\Middleware\Provisioning;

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

use Closure;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

use IXP\Support\Provisioning\SourceAddressAllowList;

/**
 * Middleware: RestrictSourceAddress
 *
 * Limits the provisioning endpoints to the source addresses in
 * `ixp_api.provisioning.allowed_ips`. An empty list means no restriction.
 *
 * Runs first of the guards, before RequireApiKey and the `api/v4` group: the decision needs
 * nothing but the source address, so a caller from elsewhere learns nothing else. Before
 * SubstituteBindings, it cannot tell an existing id (`401`) from an unknown one (`404`); before
 * ApiAuthenticate, it cannot tell a valid key from an invalid one, and a valid key used from
 * the wrong address does not have its `last_seen_at` and `last_seen_from` overwritten.
 *
 * The allow-list of the key presented is a second layer, applied once the key is known - see
 * RestrictKeySourceAddress.
 *
 * The address checked is $r->ip(), which honours TRUSTED_PROXIES and TRUSTED_HEADERS.
 *
 * A note on where this belongs: the primary place to restrict these endpoints is the web
 * server, which is what the `/admin` prefix introduced in v7.1.0 is for. This is a second
 * lock on the same door.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Http\Middleware\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class RestrictSourceAddress
{
    /**
     * @param  Request  $r
     * @param  Closure  $next
     *
     * @return mixed
     */
    public function handle( Request $r, Closure $next )
    {
        $source = (string)$r->ip();

        if( !SourceAddressAllowList::permits( $source, config( 'ixp_api.provisioning.allowed_ips', '' ) ) ) {
            return self::refuse( $r, $source, 'the configured allow-list' );
        }

        return $next( $r );
    }

    /**
     * The answer to a source address an allow-list does not cover.
     *
     * @param  Request  $r
     * @param  string   $source
     * @param  string   $which
     *
     * @return JsonResponse
     */
    public static function refuse( Request $r, string $source, string $which ): JsonResponse
    {
        Log::warning( "Provisioning API: refused {$source} - not covered by {$which} ({$r->path()})" );

        return response()->json( [
            'message' => 'This source address is not permitted to use the provisioning API.',
        ], 403 );
    }
}
