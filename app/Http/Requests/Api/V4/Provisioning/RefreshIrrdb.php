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

namespace IXP\Http\Requests\Api\V4\Provisioning;

use Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

use IXP\Models\User;

use IXP\Support\Provisioning\MemberIrrdb;

/**
 * Provisioning API - RefreshIrrdb request
 *
 * The body of POST member/{cust}/irrdb/refresh: `type` (`prefix` or `asn`) and `protocol` (4 or
 * 6), both optional. Left out or null, each means both - prefixes and ASNs, IPv4 and IPv6 - as
 * the scheduled irrdb:update-* commands update them.
 *
 * A key this endpoint does not know is refused rather than ignored, as on POST
 * member/{cust}/offboard: a misspelt `protocol` - `protocols`, `proto` - would otherwise widen
 * the refresh to both protocols, and refreshing both deletes the data of a protocol for which
 * the member is not filtered.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Http\Requests\Api\V4\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class RefreshIrrdb extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        /** @var User $us */
        $us = Auth::getUser();

        // the route middleware already asserts superuser, so this can only agree with it:
        return $us->isSuperUser();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string,string>
     */
    public function rules(): array
    {
        return [
            'type'      => 'nullable|string|in:' . implode( ',', MemberIrrdb::TYPES ),
            'protocol'  => 'nullable|integer|in:' . implode( ',', MemberIrrdb::PROTOCOLS ),
        ];
    }

    /**
     * Refuse keys this endpoint does not know.
     *
     * @param  Validator  $validator
     *
     * @return void
     */
    public function withValidator( Validator $validator ): void
    {
        $validator->after( function( Validator $validator ) {
            foreach( array_diff( array_keys( $this->all() ), array_keys( $this->rules() ) ) as $unknown ) {
                $validator->errors()->add( (string)$unknown, "Unknown parameter '{$unknown}'. This endpoint accepts: "
                    . implode( ', ', array_keys( $this->rules() ) ) . '. Nothing was started.' );
            }
        } );
    }

    /**
     * The kinds of IRRDB data to refresh, in the order they are refreshed.
     *
     * @return array<int,string>
     */
    public function types(): array
    {
        $type = $this->input( 'type' );

        return is_string( $type ) ? [ $type ] : MemberIrrdb::TYPES;
    }

    /**
     * The protocol to refresh, or null for both.
     *
     * @return int|null
     */
    public function protocol(): ?int
    {
        $protocol = $this->input( 'protocol' );

        return $protocol === null ? null : (int)$protocol;
    }

    /**
     * The protocols to refresh, in the order they are refreshed.
     *
     * @return array<int,int>
     */
    public function protocols(): array
    {
        $protocol = $this->protocol();

        return $protocol === null ? MemberIrrdb::PROTOCOLS : [ $protocol ];
    }
}
