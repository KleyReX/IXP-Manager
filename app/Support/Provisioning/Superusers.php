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

use IXP\Models\{
    CustomerToUser,
    User
};

/**
 * Whether the provisioning API may grant and change superuser accounts - and the refusals
 * when it may not.
 *
 * A superuser can do everything in IXP Manager, in the web UI as much as here: settings, API
 * keys, every member and every user. The provisioning key is itself a superuser's. Without a
 * limit, whoever holds the key - the calling system, or anybody who has taken it over - could
 * create a superuser of their own, or take over an existing one by changing its address and
 * sending it a welcome email, and keep that access after the key has been revoked.
 *
 * So unless `ixp_api.provisioning.manage_superusers` is true:
 *
 *   - superuser privileges (User::AUTH_SUPERUSER) are not granted. Creating a user, linking
 *     one, changing a link's privilege and the user section of an onboarding order refuse
 *     them with 422 on `privs`;
 *   - a user who holds them is left alone. Changing or deleting the user, sending the welcome
 *     email, and linking, unlinking or changing the privilege on any member are refused with
 *     409. Reading such a user is not refused.
 *
 * A user holds superuser privileges when any of their links carries them, not only the link
 * to their default member which User::privs() reads: the default member is switched at login,
 * and by the user, so privilege 3 on any member is one switch away.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class Superusers
{
    /**
     * May this API grant and change superuser accounts?
     *
     * @return bool
     */
    public static function managed(): bool
    {
        return config( 'ixp_api.provisioning.manage_superusers', false ) === true;
    }

    /**
     * Does this user hold superuser privileges on any member?
     *
     * @param  User  $u
     *
     * @return bool
     */
    public static function holds( User $u ): bool
    {
        return CustomerToUser::where( 'user_id', $u->id )->where( 'privs', User::AUTH_SUPERUSER )->exists();
    }

    /**
     * Why a privilege may not be granted through this API, or null when it may.
     *
     * For the `privs` of a request: a 422 on that field.
     *
     * @param  mixed  $privs
     *
     * @return string|null
     */
    public static function privilegeRefusal( mixed $privs ): ?string
    {
        if( self::managed() || !is_numeric( $privs ) || (int)$privs !== User::AUTH_SUPERUSER ) {
            return null;
        }

        return 'Superuser privileges are not granted through the provisioning API. Grant them in the web UI '
            . '(or allow this API to with ixp_api.provisioning.manage_superusers).';
    }

    /**
     * Why this user may not be changed through this API, or null when they may.
     *
     * For any change to the user, their links or their welcome email: a 409.
     *
     * @param  User  $u
     *
     * @return string|null
     */
    public static function userRefusal( User $u ): ?string
    {
        if( self::managed() || !self::holds( $u ) ) {
            return null;
        }

        return 'This user holds superuser privileges, and superusers are not changed through the provisioning API. '
            . 'Make this change in the web UI (or allow this API to with ixp_api.provisioning.manage_superusers).';
    }
}
