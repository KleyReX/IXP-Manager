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

namespace IXP\Support\Provisioning;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

use IXP\Models\Aggregators\ApiKeyAggregator;
use IXP\Models\ApiKey;

/**
 * The API key a request authenticated with.
 *
 * ApiAuthenticate resolves the key but keeps it to itself: it logs the key's user in with
 * Auth::onceUsingId() and the key object is gone. Two provisioning middlewares need it again -
 * RestrictKeySourceAddress for the key's own allow-list, RecordWebhookOrigin to tell the ordering system which key
 * made a change - and so does the webhook recorder for other API requests. They must agree on
 * which key that is, so the lookup exists once.
 *
 * The key must be one the request could have authenticated with, not merely one it names. It is
 * read from where ApiAuthenticate reads it - the header, else the deprecated `apikey` parameter
 * where that is allowed - and checked as ApiAuthenticate checks it: a modern key in full by
 * ApiKeyAggregator::authenticate(), secret and checksum included, a legacy key by its stored
 * value. And it must belong to the user the request is authenticated as. A request which
 * authenticated with a session therefore cannot name another user's key - by its identifier, say,
 * which is no secret - and have that key's allow-list applied or its id recorded as the origin
 * of its changes. The result is remembered on the request, so the middlewares share one lookup.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class ApiKeyResolver
{
    /**
     * Request attribute the resolved key is remembered under. False means "looked up, none".
     */
    private const string ATTRIBUTE = 'provisioning.api_key';

    /**
     * The API key behind this request, if the request was authenticated with one.
     *
     * @param  Request  $r
     *
     * @return ApiKey|null
     */
    public static function fromRequest( Request $r ): ?ApiKey
    {
        if( !Auth::check() || ( $token = self::token( $r ) ) === null ) {
            return null;
        }

        if( $r->attributes->has( self::ATTRIBUTE ) ) {
            return $r->attributes->get( self::ATTRIBUTE ) ?: null;
        }

        $key = self::lookup( $token );

        if( $key !== null && (int)$key->user_id !== (int)Auth::id() ) {
            $key = null;
        }

        $r->attributes->set( self::ATTRIBUTE, $key ?? false );

        return $key;
    }

    /**
     * The key a request presents, read where ApiAuthenticate reads it.
     *
     * @param  Request  $r
     *
     * @return string|null
     */
    private static function token( Request $r ): ?string
    {
        if( $header = $r->header( 'X-IXP-Manager-API-Key' ) ) {
            return $header;
        }

        if( config( 'ixp_api.allow_apikeys_get_parameter' ) && is_string( $parameter = $r->input( 'apikey' ) ) && $parameter !== '' ) {
            return $parameter;
        }

        return null;
    }

    /**
     * Find the key a token authenticates as - in full, as ApiAuthenticate checks it, its expiry
     * included.
     *
     * @param  string  $token
     *
     * @return ApiKey|null
     */
    private static function lookup( string $token ): ?ApiKey
    {
        if( str_starts_with( $token, ApiKey::PREFIX ) ) {
            $key = ApiKeyAggregator::authenticate( $token );
            $key = $key instanceof ApiKey ? $key : null;
        } else {
            // Legacy keys: ApiAuthenticate matches these on the stored value itself.
            $key = ApiKey::where( 'api_key', $token )->first();
        }

        // an expired key authenticates nothing - ApiAuthenticate answers it with 401:
        return $key !== null && $key->expires->isPast() ? null : $key;
    }
}
