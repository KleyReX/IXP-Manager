<?php
/*
 * Copyright (C) 2009 - 2026 Internet Neutral Exchange Association Company Limited By Guarantee.
 * All Rights Reserved.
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

namespace IXP\Listeners\Layer2Address;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

use IXP\Events\Layer2Address\{
    Added   as Layer2AddressAddedEvent,
    Deleted as Layer2AddressDeletedEvent
};

use IXP\Mail\Layer2Address\ChangedMail as Layer2AddressChangedMail;

use IXP\Models\User;

/**
 * Changed Listener
 * @author     Barry O'Donovan <barry@islandbridgenetworks.ie>
 * @author     Yann Robin <yann@islandbridgenetworks.ie>
 * @category   Layer2Address\Listeners
 * @copyright  Copyright (C) 2009 - 2021 Internet Neutral Exchange Association Company Limited By Guarantee
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class Changed
{
    /**
     * Handle the event.
     *
     * @param  Layer2AddressAddedEvent|Layer2AddressDeletedEvent  $e
     *
     * @return void
     */
    public function handle(Layer2AddressAddedEvent|Layer2AddressDeletedEvent $e ): void
    {
        if ( ! self::isNotifyRequired( $e->user ) ) {
            return;
        }

        Mail::to( config( 'ixp_fe.layer2-addresses.email_on_change_dest' ) )->send( new Layer2AddressChangedMail( $e ) );
        Log::notice("Sending Layer2 Address change email regarding customer [" . $e->user->customer->id . "|" . $e->user->customer->name . "] ");
    }

    /**
     * Is a layer2 address change by this user to be notified by email?
     *
     * @param  User  $user
     *
     * @return bool
     */
    public static function isNotifyRequired( User $user ): bool
    {
        /** @var mixed $required - from the environment, so not necessarily a bool */
        $required = $user->isSuperUser()
            ? config( 'ixp_fe.layer2-addresses.email_on_superuser_change' )
            : config( 'ixp_fe.layer2-addresses.email_on_customer_change' );

        return (bool) $required;
    }

    /**
     * Why a layer2 address change by this user cannot be notified as required - the destination
     * is not a valid email address - or null if it can, or need not be.
     *
     * For callers to check before changing anything, as the notification is sent only once the
     * change has been made.
     *
     * @param  User  $user
     *
     * @return string|null
     */
    public static function destinationProblem( User $user ): ?string
    {
        /** @var ?string $destination */
        $destination = config( 'ixp_fe.layer2-addresses.email_on_change_dest' );

        if( self::isNotifyRequired( $user ) && ! filter_var( $destination, FILTER_VALIDATE_EMAIL ) ) {
            return 'Mandatory email on layer2 address change in place, however email is invalid.';
        }

        return null;
    }
}
