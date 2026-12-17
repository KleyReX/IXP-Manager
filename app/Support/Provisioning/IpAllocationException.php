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

use Exception;

/**
 * Raised when an address cannot be allocated: the pool is exhausted, the address is not in
 * this VLAN's pool, or it is already assigned.
 *
 * Every case is the caller's problem to fix, so controllers translate this into a 422 rather
 * than letting it become a 500 - with status() and body(), which a subclass for a problem of
 * the installation rather than of the request answers differently
 * (AutoAddressConfigurationException).
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class IpAllocationException extends Exception
{
    /**
     * The HTTP status a controller answers this with.
     *
     * @return int
     */
    public function status(): int
    {
        return 422;
    }

    /**
     * The body of that answer.
     *
     * @return array<string,mixed>
     */
    public function body(): array
    {
        return [ 'message' => $this->getMessage() ];
    }
}
