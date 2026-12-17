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


use Illuminate\Database\Eloquent\Collection;

use IPTools\Network;

use IXP\Http\Controllers\IpAddressController;

use IXP\Models\Aggregators\IpAddressAggregator;
use IXP\Models\IPv4Address;
use IXP\Models\IPv6Address;
use IXP\Models\Vlan;

use IXP\Support\Provisioning\Presenters\IpAddressPresenter;

/**
 * Adding addresses to a VLAN's pool, as the web UI does (IpAddressController::store()).
 *
 * The addresses are those the web UI generates for the same form, by its own code
 * (IpAddressController::generateSequentialAddresses()), and they are added by its own code
 * (IpAddressAggregator::bulkAdd()). What differs is the comparison with what the pool holds
 * already: the web compares the text, so `2001:0db8::1` in the pool does not stop it adding
 * `2001:db8::1` - two rows for one address, which "auto" then never hands out. Here an address
 * the pool holds in any notation is held.
 *
 * Static; the caller holds the transaction and the lock on the VLAN.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class AddressPool
{
    /**
     * How many addresses a warning names before it counts the rest.
     */
    public const int EXAMPLES = 5;

    /**
     * The addresses the web UI adds for the same form, in its order and canonical form.
     *
     * `decimal` applies to IPv6 only and is ignored for IPv4, as in the web UI; `overflow`
     * matters with `decimal` only.
     *
     * @param  array{protocol:int,first:string,last:string,length:int}  $network
     * @param  bool                                                     $decimal
     * @param  bool                                                     $overflow
     *
     * @return list<string>
     *
     * @throws \IPTools\Exception\IpException
     */
    public static function generate( array $network, bool $decimal, bool $overflow ): array
    {
        $ipv6 = $network[ 'protocol' ] === 6;

        $addresses = IpAddressController::generateSequentialAddresses(
            Network::parse( "{$network['first']}/{$network['length']}" ), $ipv6 && $decimal, $overflow
        );

        return array_values( array_unique( $addresses ) );
    }

    /**
     * The last address of the network, when the web UI's decimal mode leaves it out although
     * its last group is decimal; otherwise null.
     *
     * Without `overflow` generateSequentialAddresses() stops before it reaches the last address
     * of the network: a /128 yields nothing, a /127 its first address only. The list stays the
     * web form's; the caller is told what it lacks.
     *
     * @param  array{protocol:int,first:string,last:string,length:int}  $network
     * @param  bool                                                     $decimal
     * @param  bool                                                     $overflow
     * @param  list<string>                                             $addresses  what generate() made of it
     *
     * @return string|null
     */
    public static function leftOutByDecimal( array $network, bool $decimal, bool $overflow, array $addresses ): ?string
    {
        $last = $network[ 'last' ];

        if( $network[ 'protocol' ] !== 6 || !$decimal || $overflow || in_array( $last, $addresses, true ) ) {
            return null;
        }

        return preg_match( '/^[0-9]*$/', substr( $last, (int)strrpos( $last, ':' ) + 1 ) ) ? $last : null;
    }

    /**
     * The rows of the pool which hold one of the addresses, in whatever notation, in numeric
     * order and with what IpAddressPresenter needs to name their holders.
     *
     * Each row carries `packed`, its address as packedHexSql() reads it: whether a row holds an
     * address is the database's reading of the stored text, here and in add(). PHP's
     * inet_pton() reads some notations differently, depending on the C library.
     *
     * @param  Vlan          $vlan
     * @param  bool          $ipv6
     * @param  list<string>  $addresses
     *
     * @return Collection<int,IPv4Address>|Collection<int,IPv6Address>
     */
    public static function holding( Vlan $vlan, bool $ipv6, array $addresses ): Collection
    {
        /** @var class-string<IPv4Address|IPv6Address> $model */
        $model  = $ipv6 ? IPv6Address::class : IPv4Address::class;
        $packed = array_values( array_filter( array_map( AddressNetwork::packedHex( ... ), $addresses ) ) );

        if( !$packed ) {
            return $model::whereRaw( '0 = 1' )->get();
        }

        return $model::where( 'vlanid', $vlan->id )
            ->select( ( new $model )->getTable() . '.*' )
            ->selectRaw( AddressNetwork::packedHexSql( $ipv6 ) . ' AS packed' )
            ->whereRaw( AddressNetwork::readableSql( $ipv6 ) )
            ->whereRaw( AddressNetwork::packedHexSql( $ipv6 ) . ' IN (' . implode( ', ', array_fill( 0, count( $packed ), '?' ) ) . ')', $packed )
            ->with( IpAddressPresenter::HOLDER_RELATIONS )
            ->orderByRaw( AddressNetwork::numericFunction( $ipv6 ) . '(address) ASC' )
            ->orderBy( 'id' )
            ->get();
    }

    /**
     * Add the addresses the pool does not hold yet, and return the rows added, in numeric order.
     *
     * @param  Vlan          $vlan
     * @param  bool          $ipv6
     * @param  list<string>  $addresses
     *
     * @return Collection<int,IPv4Address>|Collection<int,IPv6Address>
     *
     * @throws \Illuminate\Database\UniqueConstraintViolationException  another request added one of them meanwhile
     */
    public static function add( Vlan $vlan, bool $ipv6, array $addresses ): Collection
    {
        /** @var class-string<IPv4Address|IPv6Address> $model */
        $model = $ipv6 ? IPv6Address::class : IPv4Address::class;

        $held = [];

        foreach( self::holding( $vlan, $ipv6, $addresses ) as $row ) {
            $held[ (string)$row->getAttribute( 'packed' ) ] = true;
        }

        $new = array_values( array_filter( $addresses, fn( string $a ): bool => !isset( $held[ (string)AddressNetwork::packedHex( $a ) ] ) ) );

        if( !$new ) {
            return $model::whereRaw( '0 = 1' )->get();
        }

        IpAddressAggregator::bulkAdd( $new, $vlan, $model, true );

        return $model::where( 'vlanid', $vlan->id )
            ->whereIn( 'address', $new )
            ->with( IpAddressPresenter::HOLDER_RELATIONS )
            ->orderByRaw( AddressNetwork::numericFunction( $ipv6 ) . '(address) ASC' )
            ->get();
    }

    /**
     * What the caller should know about the addresses added: those outside every network the
     * VLAN's network information names - a typo in the network, or information missing - and
     * those `"auto"` never hands out, with the reason. A broken exclusion list for `"auto"` is
     * a warning here, not an error: it does not stop the addresses being added.
     *
     * @param  Vlan          $vlan
     * @param  bool          $ipv6
     * @param  list<string>  $added
     *
     * @return list<string>
     */
    public static function warnings( Vlan $vlan, bool $ipv6, array $added ): array
    {
        if( !$added ) {
            return [];
        }

        $proto    = $ipv6 ? 'IPv6' : 'IPv4';
        $warnings = [];
        $networks = AutoAddressPolicy::networks( $vlan, $ipv6 );

        $outside = array_values( array_filter( $added, function( string $a ) use ( $networks ): bool {
            foreach( $networks as $network ) {
                if( AddressNetwork::between( $a, $network[ 'first' ], $network[ 'last' ] ) ) {
                    return false;
                }
            }

            return true;
        } ) );

        if( $outside ) {
            $warnings[] = count( $outside ) . " of the addresses added lie outside every {$proto} network of VLAN {$vlan->name} "
                . "(id {$vlan->id}) - " . ( $networks ? implode( ', ', array_column( $networks, 'cidr' ) ) : "it has no {$proto} network information" )
                . ': ' . self::examples( $outside ) . '.';
        }

        try {
            $policy = AutoAddressPolicy::for( $vlan, $ipv6 );
            $never  = [];

            foreach( $added as $address ) {
                if( ( $reason = $policy->reasonFor( $address ) ) !== null ) {
                    $never[] = "{$address} ({$reason})";
                }
            }

            if( $never ) {
                $warnings[] = count( $never ) . ' of the addresses added are never handed out by "auto": ' . self::examples( $never )
                    . '. An explicit address may still name them.';
            }
        } catch( AutoAddressConfigurationException $e ) {
            $warnings[] = $e->getMessage();
        }

        return $warnings;
    }

    /**
     * The first few of a list, and how many more there are.
     *
     * @param  list<string>  $items
     *
     * @return string
     */
    private static function examples( array $items ): string
    {
        $more = count( $items ) - self::EXAMPLES;

        return implode( ', ', array_slice( $items, 0, self::EXAMPLES ) ) . ( $more > 0 ? " and {$more} more" : '' );
    }
}
