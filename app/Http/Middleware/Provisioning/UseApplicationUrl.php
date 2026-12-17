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

namespace IXP\Http\Middleware\Provisioning;

use Closure;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware: UseApplicationUrl
 *
 * Links generated while a provisioning request runs - above all the link to set a password in
 * the welcome email it sends - start with APP_URL, not with the scheme and host the request
 * came in on.
 *
 * Laravel builds a URL from the current request. A web page is requested by the person who will
 * follow its links, under a name they can reach. A provisioning request is made by a machine,
 * quite possibly under an internal name or an address in TRUSTED_HOSTS, or over plain HTTP
 * behind the proxy - and the mails it sends go to people who can reach none of those. Mails sent
 * from the console, by cron or a queue worker, already link to APP_URL, which is the only root
 * that has no request.
 *
 * The root and the scheme are put back once the request has been handled. An APP_URL without an
 * http or https scheme and a host is left alone.
 *
 * @author     KleyReX
 */
class UseApplicationUrl
{
    /**
     * @param  Request  $r
     * @param  Closure  $next
     *
     * @return Response
     */
    public function handle( Request $r, Closure $next ): Response
    {
        // null when .env says APP_URL=null, which parse_url() does not take
        /** @var mixed $configured */
        $configured = config( 'app.url' );
        $url        = (string)$configured;
        $scheme     = strtolower( (string)parse_url( $url, PHP_URL_SCHEME ) );

        if( !in_array( $scheme, [ 'http', 'https' ], true ) || !parse_url( $url, PHP_URL_HOST ) ) {
            return $next( $r );
        }

        URL::useOrigin( $url );
        URL::forceScheme( $scheme );

        try {
            return $next( $r );
        } finally {
            URL::useOrigin( null );
            URL::forceScheme( null );
        }
    }
}
