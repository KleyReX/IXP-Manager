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
use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * Middleware: ThrottleByKeyOwner
 *
 * Limits the provisioning requests of each user - the owner of the API key, so that several keys
 * of one user share the limit - to `ixp_api.provisioning.rate_limit` a minute. Zero switches it
 * off. The setting is read on every request.
 *
 * The counting is Laravel's ThrottleRequests, which this hands the request to: `429` with
 * `Retry-After` and the `X-RateLimit-*` headers when the limit is reached, and those headers on
 * every other answer which comes back through here. A request refused further up the stack never
 * gets here: it does not count and gets none of the headers. It counts per user once a user is
 * authenticated.
 *
 * Why not the `throttle` middleware itself: the kernel's $middlewarePriority sorts
 * ThrottleRequests - and any class which extends it - ahead of SubstituteBindings, which comes with
 * `api/v4` and so ahead of ApiAuthenticate. There no user is known yet, and ThrottleRequests
 * counts per source address instead: every caller behind one address shares the limit, and
 * requests with an invalid key use it up. This class is not in the priority list and so runs
 * where the provider puts it - last, after authentication and both allow-lists, so that only a
 * request which got that far counts.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Http\Middleware\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class ThrottleByKeyOwner
{
    /**
     * The prefix of the limiter's keys, apart from any other use of ThrottleRequests.
     */
    private const string PREFIX = 'provisioning-api:';

    /**
     * @param  ThrottleRequests  $throttle
     */
    public function __construct( private readonly ThrottleRequests $throttle )
    {
    }

    /**
     * @param  Request  $r
     * @param  Closure  $next
     *
     * @return mixed
     */
    public function handle( Request $r, Closure $next )
    {
        $limit = config( 'ixp_api.provisioning.rate_limit', 60 );

        if( $limit <= 0 ) {
            return $next( $r );
        }

        return $this->throttle->handle( $r, $next, $limit, 1, self::PREFIX );
    }
}
