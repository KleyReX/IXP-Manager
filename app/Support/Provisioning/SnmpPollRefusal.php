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

use RuntimeException;

/**
 * An SNMP poll of a switch through the provisioning API which was refused (409) or could not be
 * completed (503) - answered with `message` and `reason`.
 *
 * The message is shown to the caller as it stands, so it says what to do, and whether anything
 * was written. It never holds the SNMP community.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class SnmpPollRefusal extends RuntimeException
{
    /**
     * @param  int     $status   the HTTP status, 409 or 503
     * @param  string  $reason   the `reason` of the answer
     * @param  string  $message
     */
    public function __construct( public readonly int $status, public readonly string $reason, string $message )
    {
        parent::__construct( $message );
    }
}
