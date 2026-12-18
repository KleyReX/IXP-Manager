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

use IXP\Models\IPv4Address;
use IXP\Models\IPv6Address;
use IXP\Models\Vlan;
use IXP\Models\VlanInterface;

/**
 * Allocates the next free address from a VLAN's peering pool.
 *
 * IXP Manager has no server-side equivalent of this: the web wizard requires an explicit
 * address, and the "which ones are free" question is answered in the browser from
 * VlanAggregator::ipAddresses(). That is fine for an operator choosing from a list and no use
 * at all for unattended provisioning, so this is genuinely new code rather than a rearranged
 * copy of existing code.
 *
 * Free means: the address row exists in the pool for this VLAN and no VlanInterface points at
 * it. Addresses are added to a pool ahead of time, by an operator in the web UI's IP address
 * pages (IpAddressController::store(), which adds a whole network at once) or with POST
 * vlan/{vlan}/address (AddressPool, which adds what the web form adds) - so allocation never
 * mints a new address: it only claims an existing, unclaimed one.
 *
 * "auto" takes the numerically lowest free address it may hand out (eligible()): a row which
 * does not hold a readable address of the family, the network's own addresses the web adds along
 * with the others, an address the pool holds in several notations and what the installation
 * excludes (AutoAddressPolicy) are never handed out. An explicit address is not restricted by
 * any of them, as in the web UI.
 *
 * Changing an existing VLAN interface adds one exception: the addresses that interface holds
 * itself are not taken from its point of view. claim() accepts the interface as `$except` for
 * that, because a PATCH which repeats an interface's current address - or a retried one - is
 * not a request for an address somebody else has.
 *
 * Concurrency: two orders being provisioned at the same moment must not receive the same
 * address. Selecting with a row lock inside the caller's transaction is what prevents that;
 * the unique indexes on vlaninterface.ipv4addressid / ipv6addressid are the backstop if it
 * ever does happen. Callers must therefore run inside a transaction - claim() says so.
 *
 * The row lock is not enough on its own: whether an address is held is a plain read (the
 * `whereDoesntHave` of nextFree(), the holder in claim()), which under REPEATABLE READ sees the
 * snapshot taken at the transaction's first plain read. Every caller therefore locks the VLAN
 * before its first plain read, so that two allocations in one VLAN queue and the second sees
 * what the first committed - rather than picking the same address and failing on the index.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class IpAllocator
{
    /**
     * Find the next free address of the given protocol in a VLAN, locking the row.
     *
     * MUST be called inside a transaction: the lock is released at commit, and until then
     * nothing else can claim the same row. Called outside one, the lock is pointless and two
     * concurrent callers can be handed the same address.
     *
     * @param  Vlan  $vlan
     * @param  bool  $ipv6
     *
     * @return IPv4Address|IPv6Address|null  null when no address may be handed out
     *
     * @throws AutoAddressConfigurationException
     */
    public function nextFree( Vlan $vlan, bool $ipv6 = false ): IPv4Address|IPv6Address|null
    {
        return $this->eligible( $vlan, $ipv6 )
            ->lockForUpdate()
            ->first();
    }

    /**
     * The free addresses of the given protocol which "auto" may hand out, in the order it takes
     * them. Not locked: nextFree() locks what it takes.
     *
     * Ordering is numeric rather than lexical - INET_ATON / INET6_ATON, matching
     * VlanAggregator::ipAddresses() - so that .10 does not come before .9, and by id among
     * equal numbers, so that the order is stable.
     *
     * A row which does not hold a readable address of the family is never handed out. The
     * numeric form of such a row is NULL, which an ascending sort puts first, and a short form
     * such as `10.1` is a different address to INET_ATON() than to anybody reading it - either
     * way "auto" would take it before any other.
     *
     * @param  Vlan  $vlan
     * @param  bool  $ipv6
     *
     * @return Builder<IPv4Address>|Builder<IPv6Address>
     *
     * @throws AutoAddressConfigurationException  the installation's exclusion list is broken
     */
    public function eligible( Vlan $vlan, bool $ipv6 = false ): Builder
    {
        /** @var class-string<IPv4Address|IPv6Address> $model */
        $model = $ipv6 ? IPv6Address::class : IPv4Address::class;
        $fn    = AddressNetwork::numericFunction( $ipv6 );

        $query = $model::where( 'vlanid', $vlan->id )
            ->whereDoesntHave( 'vlanInterface' )
            ->whereRaw( AddressNetwork::readableSql( $ipv6 ) )
            ->orderByRaw( "{$fn}(address) ASC" )
            ->orderBy( 'id' );

        return AutoAddressPolicy::for( $vlan, $ipv6 )->apply( $query );
    }

    /**
     * Resolve an address request to a concrete address.
     *
     * Accepts either an explicit address - which must exist in this VLAN's pool and be free -
     * or the literal string "auto", which takes the next free one. Anything else, including
     * an address belonging to a different VLAN, is a caller error.
     *
     * `$except` is the VLAN interface the address is being claimed for, when that interface
     * exists already. Its own addresses then count as free for it:
     *
     *   - an explicit request for the address it holds is accepted rather than refused as
     *     "already assigned", so that a PATCH can name the current address, and
     *   - "auto" returns the address it already holds in this VLAN instead of allocating a
     *     second one. "auto" asks for an address, not for a different one; renumbering is done
     *     by naming the new address. This also keeps a retried PATCH from walking through the
     *     pool, one address per attempt.
     *
     * An address the interface holds in another VLAN is no help to it - that is the case of an
     * interface moving to a new VLAN - and is neither accepted nor returned.
     *
     * @param  Vlan                $vlan
     * @param  string|null         $requested  an address, "auto", or null for no address at all
     * @param  bool                $ipv6
     * @param  VlanInterface|null  $except     the existing interface the address is for, if any
     *
     * @return IPv4Address|IPv6Address|null
     *
     * @throws IpAllocationException  AutoAddressConfigurationException for "auto" while the
     *                                installation's exclusion list is broken
     */
    public function claim( Vlan $vlan, ?string $requested, bool $ipv6 = false, ?VlanInterface $except = null ): IPv4Address|IPv6Address|null
    {
        $requested = $requested === null ? null : trim( $requested );

        if( $requested === null || $requested === '' ) {
            return null;
        }

        $proto = $ipv6 ? 'IPv6' : 'IPv4';

        if( strtolower( $requested ) === 'auto' ) {
            if( $except && ( $held = $this->heldIn( $vlan, $except, $ipv6 ) ) ) {
                return $held;
            }

            if( !( $ip = $this->nextFree( $vlan, $ipv6 ) ) ) {
                throw new IpAllocationException( $this->exhausted( $vlan, $ipv6, $proto ) );
            }

            return $ip;
        }

        return $this->claimExplicit( $vlan, $requested, $ipv6, $proto, $except );
    }

    /**
     * Why "auto" found nothing: the pool has no free address left, or it has some, but none
     * which "auto" may hand out.
     *
     * @param  Vlan    $vlan
     * @param  bool    $ipv6
     * @param  string  $proto
     *
     * @return string
     */
    private function exhausted( Vlan $vlan, bool $ipv6, string $proto ): string
    {
        /** @var class-string<IPv4Address|IPv6Address> $model */
        $model = $ipv6 ? IPv6Address::class : IPv4Address::class;

        $free = $model::where( 'vlanid', $vlan->id )->whereDoesntHave( 'vlanInterface' )->count();

        if( $free === 0 ) {
            return "No free {$proto} address left in VLAN {$vlan->name} (id {$vlan->id}).";
        }

        return "No {$proto} address in VLAN {$vlan->name} (id {$vlan->id}) can be allocated automatically: "
            . ( $free === 1 ? 'the one free address is' : "each of the {$free} free addresses is" )
            . ' the network, broadcast or subnet-router anycast address of a network of the VLAN, an address the pool '
            . 'holds more than once in different notations, excluded by ' . AutoAddressPolicy::EXCLUDE_ENV
            . ", or not a readable {$proto} address. Name an address explicitly, or add addresses to the pool.";
    }

    /**
     * The address of the given protocol which a VLAN interface holds in this VLAN, locked.
     *
     * @param  Vlan           $vlan
     * @param  VlanInterface  $vli
     * @param  bool           $ipv6
     *
     * @return IPv4Address|IPv6Address|null
     */
    private function heldIn( Vlan $vlan, VlanInterface $vli, bool $ipv6 ): IPv4Address|IPv6Address|null
    {
        /** @var class-string<IPv4Address|IPv6Address> $model */
        $model = $ipv6 ? IPv6Address::class : IPv4Address::class;

        if( !( $id = $ipv6 ? $vli->ipv6addressid : $vli->ipv4addressid ) ) {
            return null;
        }

        return $model::whereKey( $id )
            ->where( 'vlanid', $vlan->id )
            ->lockForUpdate()
            ->first();
    }

    /**
     * Claim a specific address from the VLAN's pool.
     *
     * The pool stores an address as it was entered, so the row may be in another notation than
     * the one asked for - `2001:0db8::1` for `2001:db8::1` - and one address may have rows in
     * several: the web's setIp() adds a row for the notation an operator typed when no row has
     * that text. Rows are therefore found by their numeric value, and the address is free only
     * if no row of it is held by another interface. Of several rows, the one `$except` holds is
     * returned, else the one in canonical notation, else the oldest.
     *
     * The row is returned as stored. Callers hand its `address` to setIp(), which looks the row
     * up by its text: the canonical form would not find a row stored in another notation, and
     * setIp() would add a second one.
     *
     * @param  Vlan                $vlan
     * @param  string              $address
     * @param  bool                $ipv6
     * @param  string              $proto
     * @param  VlanInterface|null  $except  an interface whose own address counts as free
     *
     * @return IPv4Address|IPv6Address
     *
     * @throws IpAllocationException
     */
    private function claimExplicit( Vlan $vlan, string $address, bool $ipv6, string $proto, ?VlanInterface $except = null ): IPv4Address|IPv6Address
    {
        /** @var class-string<IPv4Address|IPv6Address> $model */
        $model = $ipv6 ? IPv6Address::class : IPv4Address::class;
        $fn    = AddressNetwork::numericFunction( $ipv6 );

        $normalised = AddressNetwork::canonical( $address, $ipv6 );

        if( $normalised === null ) {
            throw new IpAllocationException( "{$address} is not a valid {$proto} address." );
        }

        // The numeric comparison has no index to lock by - it would lock every row of the pool -
        // so the rows are found first and then locked by id.
        $ids = $model::where( 'vlanid', $vlan->id )
            ->whereRaw( AddressNetwork::readableSql( $ipv6 ) )
            ->whereRaw( "{$fn}(address) = {$fn}(?)", [ $normalised ] )
            ->pluck( 'id' );

        $rows = $ids->isEmpty() ? collect() : $model::whereKey( $ids )->orderBy( 'id' )->lockForUpdate()->get();

        if( $rows->isEmpty() ) {
            throw new IpAllocationException(
                "{$proto} address {$address} is not in the address pool of VLAN {$vlan->name} (id {$vlan->id})."
            );
        }

        $heldByExcept = null;

        foreach( $rows as $row ) {
            if( !( $holder = $row->vlanInterface ) ) {
                continue;
            }

            if( !$except || (int)$holder->id !== (int)$except->id ) {
                throw new IpAllocationException( "{$proto} address {$address} is already assigned to another VLAN interface"
                    . ( $rows->count() > 1 ? " (stored as {$row->address})." : '.' ) );
            }

            $heldByExcept = $row;
        }

        return $heldByExcept
            ?? $rows->first( fn( IPv4Address|IPv6Address $row ): bool => $row->address === $normalised )
            ?? $rows->firstOrFail();
    }
}
