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

use Illuminate\Support\Facades\Log;

use IXP\Utils\CidrParser;

/**
 * A comma separated list of addresses and CIDR ranges, IPv4 and IPv6, which a source address
 * is checked against - `ixp_api.provisioning.allowed_ips` and `api_keys.allowed_ips`.
 *
 * An empty list - nothing but blanks and commas - means no restriction, not "deny everything".
 *
 * An entry which is not an address or a CIDR range matches nothing and is logged as an error.
 * In particular a prefix length which is not a plain number - `192.0.2.10/`, `10.0.0.0/x`,
 * `192.0.2.0/0x18` - is refused rather than read as `/0`, which would admit every address of
 * the family. The split into network and prefix length is IXP Manager's CidrParser, as for
 * TRUSTED_PROXIES and the CIDR validation rules. A list made of nothing but malformed entries
 * therefore admits nobody. A deliberate `0.0.0.0/0` or `::/0` is honoured.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class SourceAddressAllowList
{
    /**
     * Whether a source address is covered by an allow-list.
     *
     * @param  string  $source
     * @param  string  $list    comma separated addresses and CIDR ranges
     *
     * @return bool
     */
    public static function permits( string $source, string $list ): bool
    {
        // only blank entries are dropped - not by truthiness, which would drop `0` as well and
        // turn a list of nothing but `0` into an empty list, admitting everybody
        $entries = array_filter(
            array_map( 'trim', explode( ',', $list ) ),
            fn( string $entry ): bool => $entry !== ''
        );

        if( $entries === [] ) {
            return true;
        }

        $packedSource = @inet_pton( $source );

        foreach( $entries as $entry ) {
            if( self::matches( $packedSource, $entry ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an address falls within a single allow-list entry.
     *
     * Comparison is on packed form, so notation differences do not matter, and an address of
     * one family never matches an entry of the other.
     *
     * @param  string|false  $packedSource
     * @param  string        $entry
     *
     * @return bool
     */
    private static function matches( string|false $packedSource, string $entry ): bool
    {
        $network = $entry;
        $bits    = null;

        if( str_contains( $entry, '/' ) ) {
            if( ( $cidr = app( CidrParser::class )->parse( $entry ) ) === null ) {
                return self::malformed( $entry );
            }

            $network = (string)$cidr[ 0 ];
            $bits    = (int)$cidr[ 1 ];
        }

        $packedNetwork = @inet_pton( $network );

        if( $packedNetwork === false || ( $bits !== null && $bits > strlen( $packedNetwork ) * 8 ) ) {
            return self::malformed( $entry );
        }

        if( $packedSource === false || strlen( $packedNetwork ) !== strlen( $packedSource ) ) {
            return false;
        }

        if( $bits === null ) {
            return $packedNetwork === $packedSource;
        }

        $wholeBytes = intdiv( $bits, 8 );
        $oddBits    = $bits % 8;

        if( $wholeBytes > 0 && strncmp( $packedSource, $packedNetwork, $wholeBytes ) !== 0 ) {
            return false;
        }

        if( $oddBits === 0 ) {
            return true;
        }

        $mask = ~( ( 1 << ( 8 - $oddBits ) ) - 1 ) & 0xff;

        return ( ord( $packedSource[ $wholeBytes ] ) & $mask )
            === ( ord( $packedNetwork[ $wholeBytes ] ) & $mask );
    }

    /**
     * An entry which is not an address or a CIDR range: it matches nothing, and the operator is
     * told, because the list does not do what whoever wrote it meant.
     *
     * @param  string  $entry
     *
     * @return false
     */
    private static function malformed( string $entry ): bool
    {
        Log::error( "Provisioning API: the allow-list entry '{$entry}' is neither an address nor a CIDR range and matches nothing" );

        return false;
    }
}
