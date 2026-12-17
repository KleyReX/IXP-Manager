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

use IPTools\Network;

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
     * Parse a network: `address/length`, or a bare address for that one address.
     *
     * The value is checked by hand before IPTools - the library the web UI's address pool pages
     * use for the same job - sees it: IPTools also accepts hexadecimal and integer notations, and
     * throws on anything it cannot read, neither of which belongs in a validation answer.
     *
     * The network has to start at its first address, as the web UI's delete-by-network insists
     * (IpAddress\DeleteByNetwork): `10.0.0.5/24` is far more likely a typo than a request for
     * 10.0.0.0/24. The answer says which network was probably meant.
     *
     * @param  mixed  $value
     *
     * @return array{protocol:int,first:string,last:string,length:int}|string  the network, or why it is not one
     */
    public static function parse( mixed $value ): array|string
    {
        if( !is_string( $value ) ) {
            return 'The network must be an IPv4 or IPv6 address, optionally followed by /length.';
        }

        $pieces = explode( '/', trim( $value ) );

        if( count( $pieces ) > 2 || filter_var( $pieces[ 0 ], FILTER_VALIDATE_IP ) === false ) {
            return 'The network must be an IPv4 or IPv6 address, optionally followed by /length.';
        }

        $protocol = filter_var( $pieces[ 0 ], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) !== false ? 4 : 6;
        $max      = $protocol === 4 ? 32 : 128;
        $length   = $pieces[ 1 ] ?? (string)$max;

        if( !preg_match( '/^\d{1,3}$/', $length ) || (int)$length > $max ) {
            return "The prefix length of an IPv{$protocol} network must be an integer between 0 and {$max}.";
        }

        $network = Network::parse( $pieces[ 0 ] . '/' . (int)$length );
        $first   = (string)$network->getFirstIP();

        if( inet_pton( $first ) !== inet_pton( $pieces[ 0 ] ) ) {
            return "The network does not start at its first address. Did you mean {$network->getCIDR()}?";
        }

        return [
            'protocol'  => $protocol,
            'first'     => $first,
            'last'      => (string)$network->getLastIP(),
            'length'    => (int)$length,
        ];
    }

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
     * Whether an address lies between two others of its family, both included.
     *
     * Compared on the packed form, which orders as the numeric form does. An address of the
     * other family, or none at all, lies nowhere.
     *
     * @param  string  $address
     * @param  string  $first
     * @param  string  $last
     *
     * @return bool
     */
    public static function between( string $address, string $first, string $last ): bool
    {
        $packed = @inet_pton( $address );
        $lower  = @inet_pton( $first );
        $upper  = @inet_pton( $last );

        if( $packed === false || $lower === false || $upper === false ) {
            return false;
        }

        return strlen( $lower ) === strlen( $packed ) && strlen( $upper ) === strlen( $packed )
            && strcmp( $lower, $packed ) <= 0 && strcmp( $packed, $upper ) <= 0;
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
     * The SQL expression which turns a stored address of the family into its packed form, in
     * upper case hex - what strtoupper( bin2hex( inet_pton() ) ) makes of the same address in
     * PHP (packedHex()). Comparing MySQL's INET6_NTOA() with PHP's inet_ntop() instead would
     * compare two notations again.
     *
     * @param  bool  $ipv6
     *
     * @return string
     */
    public static function packedHexSql( bool $ipv6 ): string
    {
        return $ipv6 ? 'HEX(INET6_ATON(address))' : "LPAD(HEX(INET_ATON(address)), 8, '0')";
    }

    /**
     * An address in the form packedHexSql() gives, or null if it is not an address.
     *
     * @param  string  $address
     *
     * @return string|null
     */
    public static function packedHex( string $address ): ?string
    {
        return ( $packed = @inet_pton( $address ) ) === false ? null : strtoupper( bin2hex( $packed ) );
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
