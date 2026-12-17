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

/**
 * Raised when `"auto"` cannot allocate because the installation's configuration of it is
 * broken: an entry of `ixp_api.provisioning.auto_ip.exclude` which is not an address or a
 * network.
 *
 * Not the caller's mistake, and nothing a changed request would fix, so the answer is a 503
 * with a `reason` rather than the 422 of an IpAllocationException. Every controller which
 * catches IpAllocationException answers with status() and body(), and so answers this one
 * correctly too.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class AutoAddressConfigurationException extends IpAllocationException
{
    /**
     * The `reason` of the answer.
     */
    public const string REASON = 'auto_ip_exclude_invalid';

    /**
     * @return int
     */
    #[\Override]
    public function status(): int
    {
        return 503;
    }

    /**
     * @return array<string,mixed>
     */
    #[\Override]
    public function body(): array
    {
        return [ 'message' => $this->getMessage(), 'reason' => self::REASON ];
    }
}
