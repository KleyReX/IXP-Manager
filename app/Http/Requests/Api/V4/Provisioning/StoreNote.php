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

use IXP\Http\Requests\Api\V4\Provisioning\Concerns\RefusesUnstorableText;
use IXP\Models\User;

/**
 * Provisioning API - StoreNote request
 *
 * The body of POST member/{cust}/note. There is no web form request to extend: the web notes
 * dialog checks only in the browser that title and text are not empty
 * (resources/views/customer/js/overview/notes.foil.php, coNotesSubmitDialog()), and
 * Api\V4\Customer\Note\CustomerNotesController validates nothing - an empty title reaches the
 * NOT NULL column and fails there. These rules state what the dialog and the table require:
 *
 *   - `title`, required, at most 255 characters - the column is varchar(255), and the database
 *     connection runs with strict mode off, so a longer title would be cut silently;
 *   - `note`, required: Markdown, stored as sent and rendered only where it is shown;
 *   - `private`, a boolean, true when left out - the web dialog's "make public" box starts
 *     unchecked. The field is named after the column, which the representation and the
 *     webhooks report, rather than after the web form's `public`, so that what GET returns can
 *     be sent back. A `public` in the body is an unknown field, ignored like any other: the note
 *     stays private.
 *
 * Title and text which are nothing but white space are trimmed to nothing and refused, as the
 * global TrimStrings and ConvertEmptyStringsToNull middleware turn them into null.
 *
 * The member comes from the route. `custid`, `cust`, `id` and anything else in the body which
 * these rules do not name is ignored.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Http\Requests\Api\V4\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class StoreNote extends FormRequest
{
    use RefusesUnstorableText;

    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        /** @var User $us */
        $us = Auth::getUser();

        // the route group admits superusers only; restated as the web form requests do:
        return $us->isSuperUser();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * `private` has no `required` or `sometimes`: left out it is not validated, sent as null it
     * is refused by `boolean`.
     *
     * @return array<string,string>
     */
    public function rules(): array
    {
        return [
            'title'     => 'required|string|max:255',
            'note'      => 'required|string',
            'private'   => 'boolean',
        ];
    }

    /**
     * Title and text go to their columns of cust_notes - utf8mb3 in the v5 schema, so that an
     * emoji is refused (RefusesUnstorableText).
     *
     * @return array<string,array<int,string>>
     */
    #[\Override]
    public static function storedIn(): array
    {
        return [
            'title' => [ 'cust_notes.title' ],
            'note'  => [ 'cust_notes.note' ],
        ];
    }

    /**
     * The validated columns of the note, `private` as the 0 or 1 the column holds. Only the
     * fields sent.
     *
     * @return array<string,string|int>
     */
    public function noteAttributes(): array
    {
        /** @var array<string,string|int|bool> $validated */
        $validated  = $this->validated();
        $attributes = [];

        foreach( [ 'title', 'note' ] as $field ) {
            if( array_key_exists( $field, $validated ) ) {
                $attributes[ $field ] = (string)$validated[ $field ];
            }
        }

        if( array_key_exists( 'private', $validated ) ) {
            $attributes[ 'private' ] = $this->boolean( 'private' ) ? 1 : 0;
        }

        return $attributes;
    }
}
