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

use Illuminate\Http\Request;

use IXP\Support\Provisioning\{
    ApiKeyResolver,
    SourceAddressAllowList
};

/**
 * Middleware: RestrictKeySourceAddress
 *
 * Limits a request to the source addresses in the `allowed_ips` column of the API key it
 * authenticated with. Empty means no restriction.
 *
 * That column exists on every API key, but IXP Manager itself neither sets nor reads it: the
 * key management UI does not show it, so it is set in the database. These endpoints honour it,
 * for modern and legacy keys alike - skipping legacy keys would leave exactly the oldest, least
 * rotated credentials unrestricted.
 *
 * Runs after `api/v4`, because the key has to be known before its allow-list can be read. The
 * global allow-list has been applied by then - see RestrictSourceAddress.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Http\Middleware\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class RestrictKeySourceAddress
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

        if( ( $key = ApiKeyResolver::fromRequest( $r ) ) && !SourceAddressAllowList::permits( $source, $key->allowed_ips ?? '' ) ) {
            return RestrictSourceAddress::refuse( $r, $source, 'the allow-list of the API key used' );
        }

        return $next( $r );
    }
}
