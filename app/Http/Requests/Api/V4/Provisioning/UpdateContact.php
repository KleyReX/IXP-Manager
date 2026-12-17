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

use IXP\Models\Contact;

/**
 * Provisioning API - UpdateContact request
 *
 * A change to a contact is validated the way the web edit form validates it: every field the
 * request sends runs through StoreContact's rule for that field - checkForm()'s rules plus the
 * delta. ContactParityTest holds those rules to the web's.
 *
 * Unlike the web form, which posts every field, only the fields sent are validated and
 * written; a field which is not sent loses its rules. Stored values may predate the current
 * rules - a phone number such as `069/1234567` was valid before IsPhone, `notes` of more than
 * 255 characters before that limit, and a legacy contact may have no `name` - and validating
 * them would refuse an unrelated change, a new role or address, over a value nobody asked to
 * change. None of the rules depends on another field, so a sent field is validated exactly as
 * in the full form; a value that is sent - `null` included - is validated in full. Writing
 * only sent fields also cannot undo a change somebody else made to another field meanwhile.
 *
 * `custid` is the member the contact belongs to, required by the web rules for a superuser.
 * Left out it keeps its value; sent, it moves the contact to that member, as the web edit form
 * does. `roles` is only touched when it is sent - the web edit form, which always posts the
 * complete form, detaches every active group missing from `roles[]`, so a PATCH of a phone
 * number would otherwise strip the contact of its roles.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Http\Requests\Api\V4\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class UpdateContact extends StoreContact
{
    /**
     * The fields a PATCH may change, each validated only when sent.
     */
    public const array FIELDS = [ 'name', 'position', 'email', 'phone', 'mobile', 'notes', 'custid' ];

    /**
     * Get the validation rules that apply to the request: StoreContact's, less those of the
     * fields which are not sent. For a request which carries every field, exactly StoreContact's.
     *
     * @return array<string,string|array>
     */
    #[\Override]
    public function rules(): array
    {
        $rules = parent::rules();

        foreach( self::FIELDS as $field ) {
            if( !$this->exists( $field ) ) {
                unset( $rules[ $field ] );
            }
        }

        return $rules;
    }

    /**
     * The member the contact belongs to after this request.
     *
     * Read from the contact passed in rather than from the completion, so that the controller
     * can hand in the row it has locked.
     *
     * @param  Contact  $contact
     *
     * @return int
     */
    public function memberId( Contact $contact ): int
    {
        $validated = $this->validated();

        return array_key_exists( 'custid', $validated ) ? (int)$validated[ 'custid' ] : (int)$contact->custid;
    }

    /**
     * Keep body keys named like a route parameter from shadowing it.
     *
     * Unlike StoreContact, the member is not taken from the route: this route names the
     * contact, and `custid` is a field of the change.
     *
     * @return void
     */
    #[\Override]
    protected function prepareForValidation(): void
    {
        $this->forgetRouteParameterKeys();
    }
}
