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

use IXP\Http\Requests\Api\V4\Provisioning\Concerns\{
    RefusesUnstorableText,
    ShieldsRouteParameters
};
use IXP\Http\Requests\User\Update;

/**
 * Provisioning API - UpdateUser request
 *
 * A change to a portal user is validated the way the web edit form validates it
 * (UserController@update with User\Update - the superuser branch, since the provisioning key
 * is always a superuser's): every field the request sends goes through the web rule for that
 * field. UserRulesParityTest holds the rules to the web rules plus the declared delta.
 *
 * The delta adds `enabled`, exactly as StoreUser does for creation: the web form posts a
 * field named `disabled` whose value the controller inverts (UserController@update), and the
 * API does not reproduce that.
 *
 * Two deliberate differences:
 *
 *   - Only the fields the request sends are validated and written. A field which is not sent
 *     loses its rules. The web form posts every field and so validates the stored values too,
 *     which a PATCH must not: stored values may predate the current rules - an
 *     `authorisedMobile` such as `069/1234567` was valid before IsPhone, a username with upper
 *     case before the username rule, and legacy users often have no `name`, which the rule
 *     requires. Validating them would refuse an unrelated change - disabling a user who has
 *     left - over a value nobody asked to change, and leave the caller only the choice of
 *     overwriting it. None of the web rules depends on another field, so a sent field is
 *     validated exactly as in the full form. A value that is sent - `null` included - is
 *     validated in full.
 *   - A sent `email` is lowercased before validation, as user creation (web and API) stores
 *     it. The web edit stores it as typed (UserController@update), which leaves the same
 *     person's address differently cased depending on which form last touched it. An address
 *     which is not sent is left as it is.
 *
 * @see \IXP\Http\Controllers\User\UserController::update()  the web equivalent
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Http\Requests\Api\V4\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class UpdateUser extends Update
{
    use RefusesUnstorableText;
    use ShieldsRouteParameters;

    /**
     * The fields a PATCH may change: those of the web edit form, with `enabled` for its
     * inverted `disabled`.
     *
     * Everything else in the request is ignored: only validated fields reach the model, and
     * only sent fields are validated.
     */
    public const array FIELDS = [ 'name', 'username', 'email', 'authorisedMobile', 'enabled' ];

    /**
     * The text fields go where StoreUser's go (RefusesUnstorableText).
     *
     * @return array<string,array<int,string>>
     */
    #[\Override]
    public static function storedIn(): array
    {
        return StoreUser::storedIn();
    }

    /**
     * Rules added on top of the inherited web form rules.
     *
     * @return array<string,string>
     */
    public static function delta(): array
    {
        return [
            'enabled' => 'boolean',
        ];
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * The web rules plus the delta, less the rules of fields which are not sent - see the class
     * docblock. For a request which carries every field, this is exactly the web rules plus the
     * delta.
     *
     * @return array<string,mixed>
     *
     * @psalm-suppress LessSpecificImplementedReturnType
     *      The parent's return type is an inferred array shape. Merging the delta widens it
     *      by construction, so a narrower annotation here is not possible.
     */
    #[\Override]
    public function rules(): array
    {
        $rules = array_merge( parent::rules(), self::delta() );

        foreach( self::FIELDS as $field ) {
            if( !$this->exists( $field ) ) {
                unset( $rules[ $field ] );
            }
        }

        return $rules;
    }

    /**
     * Shield the route's user, and lowercase a sent address, before the request is validated.
     *
     * @return void
     */
    #[\Override]
    protected function prepareForValidation(): void
    {
        // the inherited username rule reads $this->u, which a body key `u` would replace:
        $this->shieldRouteParameters();

        if( is_string( $email = $this->input( 'email' ) ) ) {
            $this->merge( [ 'email' => strtolower( $email ) ] );
        }
    }
}
