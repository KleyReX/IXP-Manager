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

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

use IPTools\Network;

use IXP\Models\IPv4Address;
use IXP\Models\IPv6Address;
use IXP\Models\NetworkInfo;
use IXP\Models\Vlan;

/**
 * The free addresses of a VLAN's pool which `"auto"` never hands out.
 *
 * The web UI fills a pool a network at a time (IpAddressController::store()) and adds every
 * address of it: 192.0.2.0/24 becomes 192.0.2.0 to 192.0.2.255, and an IPv6 network includes
 * its first address. An operator picking from the web's list leaves the network's own
 * addresses alone; `"auto"`, which takes the numerically lowest free address, would hand the
 * first of them out before any other. None of them is a member's address:
 *
 *   - the network and the broadcast address of an IPv4 network of /30 or shorter. A /31 has
 *     neither (RFC 3021), a /32 is one host.
 *   - the subnet-router anycast address of an IPv6 network of /126 or shorter, its first
 *     address (RFC 4291 2.6.1). A /127 has none (RFC 6164), a /128 is one host.
 *
 * The networks are the VLAN's network information (`networkinfo`, which GET vlan/{vlan}
 * reports): every row of the family, as the schema permits several. A row which is not a
 * network - an address that cannot be read, a prefix length out of range - excludes nothing and
 * is logged. A VLAN without network information excludes nothing on this account. A host
 * address in the row is masked to its network, as the web's IPTools does.
 *
 * Nor does `"auto"` hand out an address the pool holds more than once, in different notations
 * (`2001:db8::5` and `2001:0db8:0:0::5`). The web's setIp() adds such a row when an operator
 * types an address in another notation than the stored one, and assigns that row: the other
 * one looks free, and handing it out would give the address to a second member.
 *
 * On top of that, the installation can set addresses and networks aside in every VLAN:
 * `ixp_api.provisioning.auto_ip.exclude` (IXP_API_PROVISIONING_AUTO_IP_EXCLUDE), for the
 * addresses of route servers, collectors, monitoring or future infrastructure which no VLAN
 * interface holds. It is read strictly, as AddressNetwork::parse() reads a network: an entry
 * which is not an address or a network starting at its first address makes `"auto"`
 * unavailable altogether (AutoAddressConfigurationException, a 503) and is logged as an error,
 * rather than being skipped - a list which silently excludes less than it says hands out the
 * addresses it was written to protect.
 *
 * Explicit addresses are not subject to any of this: the web lets an operator assign any
 * address, and the API follows it there.
 *
 * Everything is compared numerically - INET_ATON / INET6_ATON, as the allocation is ordered -
 * so the notation an address is stored in does not matter, and a range costs no more than a
 * single address.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class AutoAddressPolicy
{
    /**
     * @param  bool                                                  $ipv6
     * @param  list<array{first:string,last:string,reason:string}>  $exclude  canonical, first <= last
     */
    private function __construct(
        public readonly bool $ipv6,
        public readonly array $exclude,
    ) {}

    /**
     * The name of the setting, as an operator sets it.
     */
    public const string EXCLUDE_ENV = 'IXP_API_PROVISIONING_AUTO_IP_EXCLUDE';

    /**
     * The policy for one address family of a VLAN.
     *
     * @param  Vlan  $vlan
     * @param  bool  $ipv6
     *
     * @return self
     *
     * @throws AutoAddressConfigurationException  an entry of the exclusion list is not an address or a network
     */
    public static function for( Vlan $vlan, bool $ipv6 ): self
    {
        // read first, so that a broken entry costs no query; listed last, so that reasonFor()
        // names what an address is before what the installation says of it
        $configured = self::configured( $ipv6 );

        return new self( $ipv6, array_merge(
            self::networkAddresses( $vlan, $ipv6 ),
            self::storedMoreThanOnce( $vlan, $ipv6 ),
            $configured,
        ) );
    }

    /**
     * The addresses and networks of the family the installation excludes.
     *
     * Every entry is read, of either family, so that a broken entry stops `"auto"` for both
     * rather than for the family it was meant for only. Only blank entries are skipped - not by
     * truthiness, which would skip `0` as well.
     *
     * @param  bool  $ipv6
     *
     * @return list<array{first:string,last:string,reason:string}>
     *
     * @throws AutoAddressConfigurationException
     */
    private static function configured( bool $ipv6 ): array
    {
        $exclude = [];

        foreach( explode( ',', config( 'ixp_api.provisioning.auto_ip.exclude', '' ) ) as $entry ) {
            if( ( $entry = trim( $entry ) ) === '' ) {
                continue;
            }

            $network = AddressNetwork::parse( $entry );

            if( is_string( $network ) ) {
                Log::error( 'Provisioning API: ' . self::EXCLUDE_ENV . " entry '{$entry}' is not an address or a network "
                    . "starting at its first address: \"auto\" is unavailable until it is corrected ({$network})" );

                throw new AutoAddressConfigurationException( self::EXCLUDE_ENV . ": '{$entry}' is not an address or a "
                    . 'network starting at its first address. "auto" is unavailable until the configuration is '
                    . 'corrected; explicit addresses still work.' );
            }

            if( ( $network[ 'protocol' ] === 6 ) === $ipv6 ) {
                $exclude[] = [
                    'first'  => $network[ 'first' ],
                    'last'   => $network[ 'last' ],
                    'reason' => 'excluded by ' . self::EXCLUDE_ENV . " ({$entry})",
                ];
            }
        }

        return $exclude;
    }

    /**
     * Restrict a query of the family's address table to what `"auto"` may hand out.
     *
     * The query must already be restricted to readable addresses (AddressNetwork::readableSql()):
     * the numeric form of anything else is NULL, and NULL is neither inside nor outside a range.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $q
     *
     * @return Builder<TModel>
     */
    public function apply( Builder $q ): Builder
    {
        $fn = AddressNetwork::numericFunction( $this->ipv6 );

        foreach( $this->exclude as $range ) {
            $q->whereRaw( "NOT ({$fn}(address) BETWEEN {$fn}(?) AND {$fn}(?))", [ $range[ 'first' ], $range[ 'last' ] ] );
        }

        return $q;
    }

    /**
     * Why `"auto"` never hands out a readable address of the family, or null if it may.
     *
     * The same test as apply(), in PHP: for an address which is not in the pool yet.
     *
     * @param  string  $address
     *
     * @return string|null
     */
    public function reasonFor( string $address ): ?string
    {
        foreach( $this->exclude as $range ) {
            if( AddressNetwork::between( $address, $range[ 'first' ], $range[ 'last' ] ) ) {
                return $range[ 'reason' ];
            }
        }

        return null;
    }

    /**
     * The networks of the family the VLAN's network information names, each with its first and
     * last address.
     *
     * A row which is not a network - an address that cannot be read, a prefix length out of
     * range - is left out and logged. A host address in a row is masked to its network.
     *
     * @param  Vlan  $vlan
     * @param  bool  $ipv6
     *
     * @return list<array{cidr:string,first:string,last:string,length:int}>
     */
    public static function networks( Vlan $vlan, bool $ipv6 ): array
    {
        $max      = $ipv6 ? 128 : 32;
        $networks = [];

        $rows = NetworkInfo::where( 'vlanid', $vlan->id )
            ->where( 'protocol', $ipv6 ? 6 : 4 )
            ->orderBy( 'id' )
            ->get();

        foreach( $rows as $row ) {
            $network = AddressNetwork::canonical( (string)$row->network, $ipv6 );
            $length  = filter_var( $row->masklen, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 0, 'max_range' => $max ] ] );

            if( $network === null || $length === false ) {
                Log::warning( "Provisioning API: network information {$row->id} of VLAN {$vlan->id} is not an IPv"
                    . ( $ipv6 ? '6' : '4' ) . ' network; "auto" excludes no address on its account' );
                continue;
            }

            $parsed = Network::parse( "{$network}/{$length}" );

            $networks[] = [
                'cidr'   => $parsed->getCIDR(),
                'first'  => (string)$parsed->getNetwork(),
                'last'   => (string)$parsed->getBroadcast(),
                'length' => $length,
            ];
        }

        return $networks;
    }

    /**
     * The network, broadcast and subnet-router anycast addresses of the VLAN's networks.
     *
     * @param  Vlan  $vlan
     * @param  bool  $ipv6
     *
     * @return list<array{first:string,last:string,reason:string}>
     */
    private static function networkAddresses( Vlan $vlan, bool $ipv6 ): array
    {
        $exclude = [];

        foreach( self::networks( $vlan, $ipv6 ) as $network ) {
            [ 'cidr' => $cidr, 'first' => $first, 'last' => $last, 'length' => $length ] = $network;

            if( !$ipv6 && $length <= 30 ) {
                $exclude[] = [ 'first' => $first, 'last' => $first, 'reason' => "network address of {$cidr}" ];
                $exclude[] = [ 'first' => $last, 'last' => $last, 'reason' => "broadcast address of {$cidr}" ];
            } else if( $ipv6 && $length <= 126 ) {
                $exclude[] = [ 'first' => $first, 'last' => $first, 'reason' => "subnet-router anycast address of {$cidr}" ];
            }
        }

        return $exclude;
    }

    /**
     * The addresses which the VLAN's pool holds more than once, in different notations.
     *
     * Grouped by the numeric value, as the packed address in hex (AddressNetwork::packedHexSql()).
     *
     * @param  Vlan  $vlan
     * @param  bool  $ipv6
     *
     * @return list<array{first:string,last:string,reason:string}>
     */
    private static function storedMoreThanOnce( Vlan $vlan, bool $ipv6 ): array
    {
        /** @var class-string<IPv4Address|IPv6Address> $model */
        $model   = $ipv6 ? IPv6Address::class : IPv4Address::class;
        $exclude = [];

        $values = $model::where( 'vlanid', $vlan->id )
            ->whereRaw( AddressNetwork::readableSql( $ipv6 ) )
            ->selectRaw( AddressNetwork::packedHexSql( $ipv6 ) . ' AS numeric_address' )
            ->groupBy( 'numeric_address' )
            ->havingRaw( 'COUNT(*) > 1' )
            ->pluck( 'numeric_address' );

        foreach( $values as $value ) {
            if( ( $packed = @hex2bin( (string)$value ) ) === false || ( $address = @inet_ntop( $packed ) ) === false ) {
                continue;
            }

            $exclude[] = [ 'first' => $address, 'last' => $address, 'reason' => 'stored more than once, in different notations' ];
        }

        return $exclude;
    }
}
