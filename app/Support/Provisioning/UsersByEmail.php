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

use Illuminate\Database\Eloquent\Builder;

use IXP\Models\User;

/**
 * Users by email address: the lookup before creating a user, and the optional refusal to
 * create a second account for an address which has one.
 *
 * IXP Manager does not require a unique address (User\Store), and neither does this API by
 * default. The web's create wizard asks first - its "check email" step offers to link the
 * existing user instead (UserController::createCheckEmail()) - so a caller is expected to do
 * the same with GET user?email=. A caller which wants the server to hold it to that sends
 * `existing_email: refuse` when creating a user, and gets a 409 with the ids of the users who
 * have the address rather than a second account.
 *
 * The check is not atomic: nothing in the schema keeps two requests from creating a user for
 * the same address at the same moment. It catches a forgotten lookup and a retry, not a race.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class UsersByEmail
{
    /**
     * `existing_email`: create the user whether or not the address has an account - the default.
     */
    public const string ALLOW = 'allow';

    /**
     * `existing_email`: refuse to create a user for an address which has an account.
     */
    public const string REFUSE = 'refuse';

    /**
     * The rule for `existing_email`.
     */
    public const string RULE = 'nullable|string|in:' . self::ALLOW . ',' . self::REFUSE;

    /**
     * Restrict a user query to an address, whatever its case.
     *
     * LOWER() rather than relying on the column's collation: the web edit stores an address as
     * typed, so the same person's address may be cased either way.
     *
     * @param  Builder<User>  $q
     * @param  string         $email
     *
     * @return Builder<User>
     */
    public static function constrain( Builder $q, string $email ): Builder
    {
        return $q->whereRaw( 'LOWER(email) = ?', [ strtolower( $email ) ] );
    }

    /**
     * The ids of the users with this address, in ascending order.
     *
     * @param  string  $email
     *
     * @return array<int,int>
     */
    public static function ids( string $email ): array
    {
        return self::constrain( User::query(), $email )->orderBy( 'id' )->pluck( 'id' )
            ->map( fn( mixed $id ): int => (int)$id )->values()->all();
    }

    /**
     * The 409 body for creating a user with this address, or null when the user may be created:
     * when `existing_email` is not `refuse`, or nobody has the address.
     *
     * @param  mixed   $mode   the request's `existing_email`
     * @param  string  $email
     * @param  string  $field  the name of `existing_email` in the request
     * @param  string  $how    how the request links an existing user instead
     *
     * @return array{message:string,user_ids:array<int,int>}|null
     */
    public static function refusal( mixed $mode, string $email, string $field = 'existing_email',
        string $how = 'POST member/{cust}/user/{u}' ): ?array
    {
        if( $mode !== self::REFUSE || !( $ids = self::ids( $email ) ) ) {
            return null;
        }

        return [
            'message'  => 'A user with this email address exists already (' . ( count( $ids ) === 1 ? 'id ' : 'ids ' )
                . implode( ', ', $ids ) . '). Nothing was created. To give that person access, link the existing '
                . 'user to the ' . config( 'ixp_fe.lang.customer.one' ) . " ({$how}) rather than creating a second "
                . "account - or send {$field}=" . self::ALLOW . ' to create one all the same.',
            'user_ids' => $ids,
        ];
    }
}
