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

/**
 * Addresses and networks as the provisioning API reads them.
 *
 * Static and side-effect free. IXP Manager stores pool addresses as text, exactly as they were
 * entered, so one IPv6 address can be stored in several notations (`2001:db8::1`,
 * `2001:0db8:0:0::1`). Whatever compares addresses here compares their canonical or their
 * numeric form, never the stored text.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class AddressNetwork
{
    /**
     * An address in its canonical form, or null if it is not a valid address of the family.
     *
     * The canonical form is PHP's inet_ntop(): lower case, leading zeros dropped, the longest
     * run of zero groups compressed. IPTools, which generates the addresses of a pool in the web
     * UI, writes the same form.
     *
     * @param  string  $address
     * @param  bool    $ipv6
     *
     * @return string|null
     */
    public static function canonical( string $address, bool $ipv6 ): ?string
    {
        $flag = $ipv6 ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4;

        if( filter_var( $address, FILTER_VALIDATE_IP, $flag ) === false ) {
            return null;
        }

        if( ( $packed = @inet_pton( $address ) ) === false ) {
            return null;
        }

        $canonical = @inet_ntop( $packed );

        return $canonical === false ? null : $canonical;
    }

    /**
     * The SQL condition which a stored address of the family must meet to be read as one.
     *
     * MySQL's INET_ATON() reads far more than an address: `10.1` is 10.0.0.1 to it, and text it
     * cannot read at all is NULL, which an ascending sort puts first. IS_IPV4() / IS_IPV6() are
     * strict - an IPv4 address in the IPv6 table is not an IPv6 address either.
     *
     * @param  bool  $ipv6
     *
     * @return string
     */
    public static function readableSql( bool $ipv6 ): string
    {
        return $ipv6 ? 'IS_IPV6(address)' : 'IS_IPV4(address)';
    }

    /**
     * The SQL function which turns a stored address of the family into its numeric form.
     *
     * @param  bool  $ipv6
     *
     * @return string
     */
    public static function numericFunction( bool $ipv6 ): string
    {
        return $ipv6 ? 'INET6_ATON' : 'INET_ATON';
    }
}
