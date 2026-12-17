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

use Throwable;

use Illuminate\Support\Facades\Log;

/**
 * The side effects of a change which has been committed - an event fired, a mail sent - run so
 * that their failure cannot turn the answer into a 500.
 *
 * The events IXP Manager fires after a change have synchronous listeners which send mail (the
 * welcome email, the billing notification), so a mail server which is down, an address it
 * refuses or a view which does not render throws out of event() - after the change was written.
 * Left to the exception handler that is a 500: the caller takes the change for failed, and its
 * retry finds the user created, the link made, the change done, and is refused or does nothing.
 *
 * Every such failure is caught here, logged with the exception, and reported to the caller as
 * the outcome of the side effect - a status or a warning in the 2xx answer, which the caller
 * decides. Throwable rather than the mailer's transport exceptions: once the change has been
 * committed nothing can be rolled back, and a missing recipient, a malformed address, a view
 * error or the insert of a password reset token fail just as surely, with other exceptions.
 * The price is that a programming error in a listener is reported as a failed side effect, not
 * as a 500 - with its exception in the log all the same.
 *
 * A request whose very purpose is the mail - sending the welcome email again - runs it here as
 * well, and answers a failure with an error status of its own.
 *
 * Call it only once the transaction has committed: inside one, a failure here would leave the
 * change to be committed while the side effect is reported as failed, and a later rollback would
 * leave the side effect done for a change which never happened.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class SideEffect
{
    /**
     * Run a side effect of a committed change.
     *
     * @param  string    $what    what it does, for the log - "sending the welcome email to user
     *                            noc (id 314)"
     * @param  callable  $effect
     *
     * @return bool  whether it completed; false when it failed, which has been logged
     */
    public static function run( string $what, callable $effect ): bool
    {
        try {
            $effect();
        } catch( Throwable $e ) {
            Log::error( "Provisioning API: {$what} failed: " . get_class( $e ) . ': ' . $e->getMessage(),
                [ 'exception' => $e ] );

            return false;
        }

        return true;
    }

    /**
     * Fire an event of a committed change - with its listeners, which may send mail.
     *
     * @param  string  $what   what the event does, for the log
     * @param  object  $event
     *
     * @return bool  whether it completed; false when it failed, which has been logged
     */
    public static function event( string $what, object $event ): bool
    {
        return self::run( $what, fn() => event( $event ) );
    }
}
