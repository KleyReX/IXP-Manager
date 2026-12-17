<?php

namespace IXP\Support\Provisioning;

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

use IXP\Events\User\UserCreated as UserCreatedEvent;

use IXP\Models\User;

/**
 * The welcome email to a user this API created, and what became of it - the `welcome_email` of
 * the answer.
 *
 * The mail is sent as the web sends it, by firing UserCreated, whose listener mails the user
 * synchronously. It is fired through SideEffect, so that a mail which fails once the user has
 * been committed is reported as `failed` in a 201 rather than as a 500 for a user who exists.
 *
 *   - `sent`    the mail was handed to the mailer without an error - not a confirmation of
 *               delivery. With MAIL_MAILER=log or array nobody receives it, and it is `sent`;
 *   - `failed`  sending it failed, and the failure was logged.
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
     * Send the welcome email to a user who has just been created. Call it once the user has
     * been committed.
     *
     * @param  User  $user
     *
     * @return string  one of the constants of this class
     */
    public static function toNewUser( User $user ): string
    {
        return SideEffect::event( "sending the welcome email to user {$user->username} (id {$user->id})",
            new UserCreatedEvent( $user ) ) ? self::SENT : self::FAILED;
    }
}
