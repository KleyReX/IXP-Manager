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

use IXP\Events\User\{
    UserAddedToCustomer as UserAddedToCustomerEvent,
    UserCreated as UserCreatedEvent
};

use IXP\Models\{
    CustomerToUser,
    User
};

/**
 * The welcome email to a user this API created, or the mail to a user it linked to another
 * member, and what became of it - the `welcome_email` of the answer.
 *
 * The mail is sent as the web sends it, by firing UserCreated, whose listener mails the user
 * synchronously. It is fired through SideEffect, so that a mail which fails once the user has
 * been committed is reported as `failed` in a 201 rather than as a 500 for a user who exists.
 *
 * The caller may do without it, with `send_welcome_email: false`. The event is then not fired at
 * all, which is how IXP Manager's own `user:create` leaves the mail out unless asked for it
 * (`--send-welcome-email`). The account is not lost without the mail: its password reset link is
 * only a shortcut to "Forgot password" on the login page, which takes the username.
 *
 * A user created disabled is not sent it either, whatever the caller asked for. Its link would
 * lead to an account which cannot log in, and would usually have expired by the time the user is
 * enabled. The web sends it all the same. POST user/{u}/welcome-email, which sends it once the
 * user has been enabled, refuses a disabled user with 409 for the same reason.
 *
 *   - `sent`     the mail was handed to the mailer without an error - not a confirmation of
 *                delivery. With MAIL_MAILER=log or array nobody receives it, and it is `sent`;
 *   - `failed`   sending it failed, and the failure was logged;
 *   - `skipped`  the caller asked for no welcome email;
 *   - `skipped_disabled`  the user was created disabled.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class WelcomeEmail
{
    /**
     * The mail was handed to the mailer without an error.
     */
    public const string SENT = 'sent';

    /**
     * Sending the mail failed; the failure was logged.
     */
    public const string FAILED = 'failed';

    /**
     * The caller asked for no welcome email.
     */
    public const string SKIPPED = 'skipped';

    /**
     * The user was created disabled, so no welcome email was sent.
     */
    public const string SKIPPED_DISABLED = 'skipped_disabled';

    /**
     * The rule of `send_welcome_email`, which defaults to true. A boolean, as `enabled`: null,
     * an empty string or the word "false" are refused rather than read as false.
     */
    public const string RULE = 'boolean';

    /**
     * Send the welcome email to a user who has just been created, unless the caller asked for
     * none or the user is disabled. Call it once the user has been committed.
     *
     * @param  User  $user
     * @param  bool  $wanted  the request's `send_welcome_email`
     *
     * @return string  one of the constants of this class
     */
    public static function toNewUser( User $user, bool $wanted ): string
    {
        if( !$wanted ) {
            return self::SKIPPED;
        }

        if( $user->disabled ) {
            return self::SKIPPED_DISABLED;
        }

        return SideEffect::event( "sending the welcome email to user {$user->username} (id {$user->id})",
            new UserCreatedEvent( $user ) ) ? self::SENT : self::FAILED;
    }

    /**
     * Tell a user who has just been linked to a member that they can now act for it, as the web
     * does by firing UserAddedToCustomer ("Updated Access Details" - no password link), unless
     * the caller asked for no mail. Call it once the link has been committed.
     *
     * @param  CustomerToUser  $c2u
     * @param  bool            $wanted  the request's `send_welcome_email`
     *
     * @return string  one of the constants of this class
     */
    public static function toLinkedUser( CustomerToUser $c2u, bool $wanted ): string
    {
        if( !$wanted ) {
            return self::SKIPPED;
        }

        return SideEffect::event( "telling user {$c2u->user->username} (id {$c2u->user_id}) of the link to "
            . "{$c2u->customer->name} (id {$c2u->customer_id})", new UserAddedToCustomerEvent( $c2u ) ) ? self::SENT : self::FAILED;
    }
}
