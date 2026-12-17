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

/**
 * Provisioning API - ListNotes request
 *
 * The filter of GET member/{cust}/note: `private`, 1 for the notes shown to superusers only, 0
 * for those the member's own users see as well. Without it, every note is listed.
 *
 * The filter fails closed. An empty value (`?private=`) is a 422 rather than no filter, and so
 * is a parameter this endpoint does not know (`?privat=0`): a caller building the list for a
 * member portal would otherwise be handed the private notes along with the others.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Http\Requests\Api\V4\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class ListNotes extends FormRequest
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
            'private'   => 'filled|boolean',
        ];
    }

    /**
     * Refuse parameters this endpoint does not know.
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
                    . implode( ', ', array_keys( $this->rules() ) ) . '.' );
            }
        } );
    }

    /**
     * Which notes to list: true for the private ones only, false for the others only, null
     * for all of them.
     *
     * @return bool|null
     */
    public function privateFilter(): ?bool
    {
        return array_key_exists( 'private', $this->validated() ) ? $this->boolean( 'private' ) : null;
    }
}
