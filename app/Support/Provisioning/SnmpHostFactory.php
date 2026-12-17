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

use IXP\Models\Switcher;

/**
 * The SNMP host through which the provisioning API polls a switch - as the scheduled
 * switch:snmp-poll does, SNMP v2c with the switch's hostname and community, but bounded
 * (BoundedSnmp) by `ixp_api.provisioning.snmp_poll`:
 *
 *   timeout_ms  the timeout of one attempt of a request - default 1000, OSS_SNMP's, which the
 *               scheduled poll uses
 *   retries     how often a request which got no answer is repeated - default 5, likewise
 *   deadline    seconds after which no further request is sent - default 0, none, as for the
 *               scheduled poll
 *
 * A value which is not a number, or out of range, is read as the default.
 *
 * Resolved from the container, so that the tests can answer for the switch.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class SnmpHostFactory
{
    public const int TIMEOUT_MS = 1000;
    public const int RETRIES    = 5;
    public const int DEADLINE   = 0;

    /**
     * The host to poll a switch through.
     *
     * @param  Switcher  $switch
     *
     * @return BoundedSnmp
     *
     * @throws SnmpPollRefusal  503 `snmp_unavailable` without the PHP SNMP extension - OSS_SNMP
     *                          would end the process with die()
     */
    public function forSwitch( Switcher $switch ): BoundedSnmp
    {
        if( !$this->extensionLoaded() ) {
            throw new SnmpPollRefusal( 503, 'snmp_unavailable', 'The PHP SNMP extension is not installed on this '
                . 'IXP Manager server, so no switch can be polled. Nothing was changed.' );
        }

        return new BoundedSnmp( (string)$switch->hostname, (string)$switch->snmppasswd,
            self::timeoutMs(), self::retries(), self::deadline() );
    }

    /**
     * The timeout of one attempt of a request, in milliseconds.
     *
     * @return int
     */
    public static function timeoutMs(): int
    {
        return self::setting( 'timeout_ms', self::TIMEOUT_MS, 1 );
    }

    /**
     * How often a request which got no answer is repeated.
     *
     * @return int
     */
    public static function retries(): int
    {
        return self::setting( 'retries', self::RETRIES, 0 );
    }

    /**
     * Seconds after which no further request is sent; 0 for no deadline.
     *
     * @return int
     */
    public static function deadline(): int
    {
        return self::setting( 'deadline', self::DEADLINE, 0 );
    }

    /**
     * Whether the PHP SNMP extension is there.
     *
     * @return bool
     */
    protected function extensionLoaded(): bool
    {
        return function_exists( 'snmp2_get' );
    }

    /**
     * A whole number of `ixp_api.provisioning.snmp_poll`, or its default.
     *
     * @param  string  $key
     * @param  int     $default
     * @param  int     $min
     *
     * @return int
     */
    private static function setting( string $key, int $default, int $min ): int
    {
        $value = filter_var( config( "ixp_api.provisioning.snmp_poll.{$key}" ), FILTER_VALIDATE_INT );

        return is_int( $value ) && $value >= $min ? $value : $default;
    }
}
