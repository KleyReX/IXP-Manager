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

use IXP\Models\PatchPanel;
use IXP\Models\User;

/**
 * Provisioning API - ListPatchPanels request
 *
 * The filters of GET patch-panel. They are the filters of the web UI's patch panel port list
 * (PatchPanel\Port\PortController::advancedIndex(): facility, rack, cable type), plus the
 * connector type and whether the panel is in use, all combined with AND.
 *
 * A parameter this endpoint does not know is a 422, as for GET member: a misspelt filter
 * would otherwise return every panel, and the first entry would look like a match.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Http\Requests\Api\V4\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class ListPatchPanels extends FormRequest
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
     * `active` is 1 (the default), 0 or `all`, as on GET switch.
     *
     * @return array<string,string>
     */
    public function rules(): array
    {
        return [
            'facility'          => 'nullable|integer|exists:location,id',
            'rack'              => 'nullable|integer|exists:cabinet,id',
            'cable_type'        => 'nullable|integer|in:' . implode( ',', array_keys( PatchPanel::$CABLE_TYPES ) ),
            'connector_type'    => 'nullable|integer|in:' . implode( ',', array_keys( PatchPanel::$CONNECTOR_TYPES ) ),
            'active'            => 'nullable|string|in:all,0,1',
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
}
