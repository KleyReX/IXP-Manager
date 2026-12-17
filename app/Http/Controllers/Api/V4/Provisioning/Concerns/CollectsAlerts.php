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

namespace IXP\Http\Controllers\Api\V4\Provisioning\Concerns;

use IXP\Utils\View\Alert\Container as AlertContainer;

/**
 * Returning what the inherited web helpers report, as `warnings`.
 *
 * setBundleDetails() and warnIfIrrdbFilteringButNoIrrdbSourceSet() of Interfaces\Common tell the
 * operator what they did or what is wrong - a channel group assigned, a LAG left without a
 * bundle name, route servers which will block every prefix - through AlertContainer, which keeps
 * the messages in the session for the next page view. An API caller has no next page view, so
 * the messages are collected and returned in the response instead.
 *
 * Empty the container before the work - inside the transaction, so that a deadlock retry does
 * not report its failed attempt twice - and collect it afterwards, so that only what this
 * request raised is reported.
 *
 * @author     KleyReX
 * @category   APIv4
 * @package    IXP\Http\Controllers\Api\V4\Provisioning\Concerns
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
trait CollectsAlerts
{
    /**
     * Throw away whatever the container holds.
     *
     * @return void
     */
    protected static function discardAlerts(): void
    {
        while( AlertContainer::pop() ) {
            // not raised by this request
        }
    }

    /**
     * The messages pushed since the container was last emptied, oldest first. Empties it.
     *
     * @return array<int,string>
     */
    protected static function collectAlerts(): array
    {
        $messages = [];

        while( $alert = AlertContainer::pop() ) {
            array_unshift( $messages, $alert->message() );
        }

        return $messages;
    }
}
