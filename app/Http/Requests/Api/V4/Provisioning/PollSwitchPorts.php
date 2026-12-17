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
 * Provisioning API - PollSwitchPorts request
 *
 * The body of POST switch/{switch}/snmp-poll: `dry_run`, optional.
 *
 * A key this endpoint does not know is refused rather than ignored, as on POST
 * member/{cust}/offboard: a misspelt `dry_run` - `dryrun`, `dry-run` - would otherwise turn the
 * preview the caller asked for into the real poll, which writes.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Http\Requests\Api\V4\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class PollSwitchPorts extends FormRequest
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
     * `dry_run` is not nullable: present, it must hold a value. An empty one, which the global
     * middleware turns into null, is a caller whose variable was empty - not one asking for the
     * real poll.
     *
     * @return array<string,string>
     */
    public function rules(): array
    {
        return [
            'dry_run' => 'boolean',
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
                    . implode( ', ', array_keys( $this->rules() ) ) . '. Nothing was changed.' );
            }
        } );
    }

    /**
     * Accept `true` and `false` as strings for `dry_run`, as POST member/{cust}/offboard does.
     *
     * Laravel's `boolean` rule takes true/false and 1/0 but not the strings "true" and "false",
     * which a form-encoded body or a query string can only carry as strings. Anything else that
     * is not a boolean stays as it is and fails validation - it is never read as false; an empty
     * string becomes null, which the rule refuses.
     *
     * @return void
     */
    #[\Override]
    protected function prepareForValidation(): void
    {
        $dryRun = $this->input( 'dry_run' );

        if( !is_string( $dryRun ) ) {
            return;
        }

        if( trim( $dryRun ) === '' ) {
            $this->merge( [ 'dry_run' => null ] );
        } else if( ( $bool = filter_var( $dryRun, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ) ) !== null ) {
            $this->merge( [ 'dry_run' => $bool ] );
        }
    }

    /**
     * Whether the caller asked for a preview only.
     *
     * @return bool
     */
    public function dryRun(): bool
    {
        return $this->boolean( 'dry_run' );
    }
}
