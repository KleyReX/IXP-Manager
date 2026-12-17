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
 * Provisioning API - UpdateMemberTags request
 *
 * The body of PATCH member/{cust}/tag: either `tags`, the complete list of the member's tags, or
 * `add` and/or `remove`, the tags to set and to take away. Each is a list of cust_tag ids, as
 * GET member-tag lists them.
 *
 * There is no web request to extend: the web form (CustomerTagController::link()) posts the
 * checked boxes as `tags[]` and validates nothing - an unknown id ends in a foreign key error,
 * a duplicate one is skipped. Here both are a 422, and so is a key this endpoint does not know:
 * a misspelt `tags` would otherwise be a successful request which changed nothing.
 *
 * Only the tags are validated, not the member: a member holding a value the member rules refuse
 * today can still be tagged.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Http\Requests\Api\V4\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class UpdateMemberTags extends FormRequest
{
    /**
     * The keys this endpoint takes, each a list of tag ids.
     */
    public const array LISTS = [ 'tags', 'add', 'remove' ];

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
     * Each list may be null, which - for `tags` - removes every tag.
     *
     * @return array<string,string>
     */
    public function rules(): array
    {
        $rules = [];

        foreach( self::LISTS as $list ) {
            $rules[ $list ]         = 'nullable|array';
            $rules[ "{$list}.*" ]   = 'bail|integer|distinct|exists:cust_tag,id';
        }

        return $rules;
    }

    /**
     * Refuse keys this endpoint does not know, and the combinations it does not take.
     *
     * The rule `prohibits` is not used for `tags` with `add` or `remove`: it lets an empty list
     * through, and `{"tags": [], "add": [1]}` must not be read as either of the two.
     *
     * @param  Validator  $validator
     *
     * @return void
     */
    public function withValidator( Validator $validator ): void
    {
        $validator->after( function( Validator $validator ) {
            foreach( array_diff( array_keys( $this->all() ), self::LISTS ) as $unknown ) {
                $validator->errors()->add( (string)$unknown, "Unknown parameter '{$unknown}'. This endpoint accepts: "
                    . implode( ', ', self::LISTS ) . '. Nothing was changed.' );
            }

            if( !$this->exists( 'tags' ) && !$this->exists( 'add' ) && !$this->exists( 'remove' ) ) {
                $validator->errors()->add( 'tags', 'Send `tags` (the complete list), or `add` and/or `remove`.' );
                return;
            }

            if( $this->exists( 'tags' ) && ( $this->exists( 'add' ) || $this->exists( 'remove' ) ) ) {
                $validator->errors()->add( 'tags', 'Send either `tags` (the complete list) or `add` and/or `remove`, not both.' );
            }

            if( $both = array_intersect( $this->scalarIds( 'add' ), $this->scalarIds( 'remove' ) ) ) {
                $validator->errors()->add( 'remove', 'Tag ' . implode( ', ', array_unique( $both ) ) . ' is both in `add` and in `remove`.' );
            }
        } );
    }

    /**
     * The tag ids of one of the lists, as validated. An empty list for one which was not sent
     * or sent as null.
     *
     * @param  string  $list  one of LISTS
     *
     * @return array<int,int>
     */
    public function ids( string $list ): array
    {
        return array_values( array_map( 'intval', (array)( $this->validated()[ $list ] ?? [] ) ) );
    }

    /**
     * The ids of a list as sent, for comparing two lists before they are validated: only the
     * elements which are whole numbers. Anything else fails the element rules, and a nested
     * array must not reach array_intersect().
     *
     * @param  string  $list
     *
     * @return array<int,int>
     */
    private function scalarIds( string $list ): array
    {
        $value = $this->input( $list );

        if( !is_array( $value ) ) {
            return [];
        }

        $ids = [];

        foreach( $value as $id ) {
            if( ( is_int( $id ) || is_string( $id ) ) && filter_var( $id, FILTER_VALIDATE_INT ) !== false ) {
                $ids[] = (int)$id;
            }
        }

        return $ids;
    }
}
