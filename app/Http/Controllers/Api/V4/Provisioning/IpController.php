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

namespace IXP\Http\Controllers\Api\V4\Provisioning;

use Closure;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

use IXP\Http\Controllers\Api\V4\Controller;

use IXP\Http\Requests\Api\V4\Provisioning\StoreIpAddresses;

use IXP\Models\IPv4Address;
use IXP\Models\IPv6Address;
use IXP\Models\Vlan;

use IXP\Support\Provisioning\AddressNetwork;
use IXP\Support\Provisioning\AddressPool;
use IXP\Support\Provisioning\AutoAddressConfigurationException;
use IXP\Support\Provisioning\DryRunRollback;
use IXP\Support\Provisioning\IpAllocator;
use IXP\Support\Provisioning\Presenters\IpAddressPresenter;
use IXP\Support\Provisioning\Presenters\VlanPresenter;

/**
 * Provisioning API - IP Controller
 *
 * Reports which addresses in a VLAN's pool are free, and who holds the ones which are not,
 * and adds addresses to a pool.
 *
 * Note there is deliberately no "reserve an address" endpoint. An address held by nothing but
 * a promise is a leak waiting to happen: if the caller then fails, the address stays out of
 * circulation with no record of why. Allocation happens as part of creating a connection,
 * inside the same transaction, where it either sticks or is rolled back with everything else.
 * A caller that simply wants the next free address asks for `"auto"` there.
 *
 * @author     KleyReX
 * @category   APIv4
 * @package    IXP\Http\Controllers\Api\V4\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class IpController extends Controller
{
    /**
     * List the addresses of a VLAN, marking each as free or in use.
     *
     * Query parameters:
     *   protocol  4, 6 or both (default both)
     *   free      1 to list only unassigned addresses
     *   limit     cap per protocol (default 200, max 2000)
     *   network   only the addresses inside this network, `address/length` or a bare address
     *   auto      1 to list only the addresses `"auto"` would hand out, in the order it would
     *
     * `network` was added later, and is additive: without it the listing is what it always was.
     * A network belongs to one address family, so it implies the protocol - the other family is
     * left out of the response just as `protocol` leaves it out - and a `protocol` which
     * contradicts it is a validation error rather than an empty list. The network has to start
     * at its first address, as the web UI's delete-by-network insists (IpAddress\DeleteByNetwork);
     * `10.0.0.5/24` is far more likely a typo than a request for 10.0.0.0/24. A bare address
     * names that one address, which answers "who holds 192.0.2.10?" in a single call. Unlike
     * the web form there is no lower bound on the prefix length: a filter enumerates nothing,
     * it compares numerically, so a /16 costs no more than a /28.
     *
     * Every address in use carries `assigned_to` - see IpAddressPresenter.
     *
     * `auto` is additive as well. Free is not the same as "auto" may take it (IpAllocator,
     * AutoAddressPolicy), and a caller deciding between "auto" and an explicit address needs to
     * see the difference. It lists IpAllocator::eligible() - the very query "auto" takes the
     * first row of, without the lock - so the preview cannot disagree with the allocation, short
     * of another request allocating in between. It implies `free`; `free=0` contradicts it and
     * is refused. While the installation's exclusion list for "auto" is broken, it is the 503
     * "auto" itself answers.
     *
     * @param  Request  $r
     * @param  Vlan     $vlan
     *
     * @return JsonResponse
     *
     * @throws ValidationException
     */
    public function addresses( Request $r, Vlan $vlan ): JsonResponse
    {
        $validated = $r->validate( [
            'protocol' => 'nullable|integer|in:4,6',
            'free'     => 'nullable|boolean',
            'limit'    => 'nullable|integer|min:1|max:2000',
            'auto'     => 'nullable|boolean',
            'network'  => [ 'nullable', 'string', 'max:255', function( string $attribute, mixed $value, Closure $fail ) {
                if( is_string( $error = AddressNetwork::parse( $value ) ) ) {
                    $fail( $error );
                }
            } ],
        ] );

        $limit    = (int)( $validated[ 'limit' ] ?? 200 );
        $freeOnly = (bool)( $validated[ 'free' ] ?? false );
        $auto     = (bool)( $validated[ 'auto' ] ?? false );
        $protocol = isset( $validated[ 'protocol' ] ) ? (int)$validated[ 'protocol' ] : null;
        $network  = isset( $validated[ 'network' ] ) ? AddressNetwork::parse( $validated[ 'network' ] ) : null;

        if( is_array( $network ) ) {
            if( $protocol !== null && $protocol !== $network[ 'protocol' ] ) {
                throw ValidationException::withMessages( [
                    'network' => "The network is an IPv{$network['protocol']} network, but protocol {$protocol} was requested.",
                ] );
            }

            $protocol = $network[ 'protocol' ];
        }

        if( $auto && isset( $validated[ 'free' ] ) && !$freeOnly ) {
            throw ValidationException::withMessages( [
                'free' => 'auto=1 lists the free addresses "auto" would hand out; free=0 contradicts it.',
            ] );
        }

        $out = [
            'vlan' => VlanPresenter::toArray( $vlan ),
        ];

        try {
            if( $protocol !== 6 ) {
                $out[ 'ipv4' ] = $this->listFor( IPv4Address::class, 'INET_ATON', $vlan, $freeOnly, $limit, $network, $auto );
            }

            if( $protocol !== 4 ) {
                $out[ 'ipv6' ] = $this->listFor( IPv6Address::class, 'INET6_ATON', $vlan, $freeOnly, $limit, $network, $auto );
            }
        } catch( AutoAddressConfigurationException $e ) {
            return response()->json( $e->body(), $e->status() );
        }

        return response()->json( $out );
    }

    /**
     * Add the addresses of a network to a VLAN's pool - the web UI's "Add IP addresses" form.
     *
     * The addresses are the web UI's for the same form (AddressPool::generate()). By default,
     * as in the web form, nothing is added if the pool holds any of them already: 409 with
     * `reason: addresses_exist`, naming them. With `skip` only those missing are added, so the
     * request can be repeated; when none is missing the answer is 200 with nothing added. Unlike
     * the web form an address held in another notation counts as held (AddressPool).
     *
     * The VLAN row is locked first, as every request which allocates "auto" in it locks it: a
     * pool fill and an allocation in the same VLAN do not interleave. The web form takes no lock,
     * so an address it adds at the same instant reaches the unique key first - 409 with
     * `reason: concurrent_insert`, nothing added, and the addresses the pool now holds.
     *
     * `dry_run` performs the request and rolls it back (DryRunRollback): the same answer,
     * refusals included, with null ids for the addresses which would be added, and no log.
     *
     * The web form's decimal mode without overflow never reaches the last address of the network
     * (AddressPool::leftOutByDecimal()). Where it generates nothing at all - a single address -
     * that is a 422 rather than a 200 which looks as if the address were in place; a decimal last
     * address it leaves out is a warning.
     *
     * @param  StoreIpAddresses  $r
     * @param  Vlan              $vlan
     *
     * @return JsonResponse
     *
     * @throws \IPTools\Exception\IpException
     */
    public function store( StoreIpAddresses $r, Vlan $vlan ): JsonResponse
    {
        $network   = $r->network();
        $ipv6      = $network[ 'protocol' ] === 6;
        $skip      = $r->boolean( 'skip' );
        $dryRun    = $r->boolean( 'dry_run' );
        $addresses = AddressPool::generate( $network, $r->boolean( 'decimal' ), $r->boolean( 'overflow' ) );
        $proto     = $ipv6 ? 'IPv6' : 'IPv4';
        $notes     = [];

        if( !$addresses ) {
            throw ValidationException::withMessages( [
                'decimal' => "In decimal mode the web form generates no address of {$network['first']}/{$network['length']}: it takes only "
                    . 'addresses whose last group is decimal, and without overflow not the last address of the network. Send it without decimal.',
            ] );
        }

        if( ( $leftOut = AddressPool::leftOutByDecimal( $network, $r->boolean( 'decimal' ), $r->boolean( 'overflow' ), $addresses ) ) !== null ) {
            $notes[] = "In decimal mode without overflow the web form does not consider the last address of the network, {$leftOut} "
                . '- it was not added although its last group is decimal. Add it on its own without decimal if it is wanted.';
        }

        try {
            $outcome = DB::transaction( function() use ( $vlan, $ipv6, $skip, $dryRun, $addresses, $notes ) {
                Vlan::whereKey( $vlan->id )->lockForUpdate()->value( 'id' );

                $preexisting = AddressPool::holding( $vlan, $ipv6, $addresses );

                if( !$skip && $preexisting->isNotEmpty() ) {
                    return [ 'conflict' => true, 'preexisting' => self::present( $preexisting ) ];
                }

                $added = AddressPool::add( $vlan, $ipv6, $addresses );

                $outcome = [
                    'conflict'      => false,
                    'added'         => self::present( $added, !$dryRun ),
                    'preexisting'   => self::present( $preexisting ),
                    'warnings'      => array_merge( $notes, AddressPool::warnings( $vlan, $ipv6, array_values( array_map(
                        fn( IPv4Address|IPv6Address $ip ): string => (string)$ip->address, $added->all()
                    ) ) ) ),
                ];

                if( $dryRun ) {
                    throw new DryRunRollback( $outcome );
                }

                return $outcome;
            }, attempts: 3 );
        } catch( DryRunRollback $preview ) {
            $outcome = $preview->outcome;
        } catch( UniqueConstraintViolationException ) {
            return response()->json( [
                'message'       => "Another request added some of these {$proto} addresses to the pool of VLAN {$vlan->name} "
                    . "(id {$vlan->id}) at the same time. Nothing was added. Repeat with skip=true to add those still missing.",
                'reason'        => 'concurrent_insert',
                'preexisting'   => self::present( AddressPool::holding( $vlan, $ipv6, $addresses ) ),
            ], 409 );
        }

        if( $outcome[ 'conflict' ] ) {
            $held = array_column( $outcome[ 'preexisting' ], 'address' );

            return response()->json( [
                'message'       => count( $held ) . ' of the ' . count( $addresses ) . " {$proto} addresses are in the pool of VLAN "
                    . "{$vlan->name} (id {$vlan->id}) already: " . implode( ', ', array_slice( $held, 0, AddressPool::EXAMPLES ) )
                    . ( count( $held ) > AddressPool::EXAMPLES ? ' and ' . ( count( $held ) - AddressPool::EXAMPLES ) . ' more' : '' )
                    . '. Nothing was added. Send skip=true to add only those missing.',
                'reason'        => 'addresses_exist',
                'preexisting'   => $outcome[ 'preexisting' ],
            ], 409 );
        }

        $added = $outcome[ 'added' ];

        if( !$dryRun && $added ) {
            Log::notice( 'Provisioning API: added ' . count( $added ) . " {$proto} address(es) ({$added[0]['address']}"
                . ( count( $added ) > 1 ? ' to ' . $added[ count( $added ) - 1 ][ 'address' ] : '' ) . ") to the pool of VLAN "
                . "{$vlan->name} (id {$vlan->id}) as " . Auth::user()->username );
        }

        return response()->json( [
            'vlan'          => VlanPresenter::toArray( $vlan ),
            'protocol'      => $network[ 'protocol' ],
            'dry_run'       => $dryRun,
            'added'         => $added,
            'preexisting'   => $outcome[ 'preexisting' ],
            'warnings'      => $outcome[ 'warnings' ],
        ], !$dryRun && $added ? 201 : 200 );
    }

    /**
     * Rows of a pool as the API reports them; without their ids for those a dry run added.
     *
     * @param  Collection<int,IPv4Address>|Collection<int,IPv6Address>  $rows
     * @param  bool                                                     $withIds
     *
     * @return list<array<string,mixed>>
     */
    private static function present( Collection $rows, bool $withIds = true ): array
    {
        $out = [];

        foreach( $rows as $ip ) {
            $out[] = array_merge( IpAddressPresenter::toArray( $ip ), $withIds ? [] : [ 'id' => null ] );
        }

        return $out;
    }

    /**
     * Build the address list for one protocol.
     *
     * The network filter compares the numeric forms (INET_ATON / INET6_ATON) against the first
     * and last address of the network, the same functions the listing is ordered by. Comparing
     * the stored strings would miss addresses stored in another notation - `2001:DB8::1` is
     * `2001:db8::1` - and could not express a range at all.
     *
     * @param  class-string<IPv4Address|IPv6Address>        $model
     * @param  string                                       $orderFn
     * @param  Vlan                                         $vlan
     * @param  bool                                         $freeOnly
     * @param  int                                          $limit
     * @param  array{protocol:int,first:string,last:string,length:int}|null  $network
     * @param  bool                                         $auto      only what "auto" would hand out, in its order
     *
     * @return array
     *
     * @throws AutoAddressConfigurationException
     */
    private function listFor( string $model, string $orderFn, Vlan $vlan, bool $freeOnly, int $limit, ?array $network, bool $auto ): array
    {
        $query = $auto
            ? ( new IpAllocator() )->eligible( $vlan, $model === IPv6Address::class )
            : $model::where( 'vlanid', $vlan->id )
                ->when( $freeOnly, fn( $q ) => $q->whereDoesntHave( 'vlanInterface' ) )
                ->orderByRaw( "{$orderFn}(address) ASC" );

        $query->when( $network, fn( $q ) => $q->whereRaw(
                "{$orderFn}(address) BETWEEN {$orderFn}(?) AND {$orderFn}(?)", [ $network[ 'first' ], $network[ 'last' ] ]
            ) )
            ->with( IpAddressPresenter::HOLDER_RELATIONS );

        $total = ( clone $query )->count();

        $addresses = $query->limit( $limit )->get()
            ->map( fn( IPv4Address|IPv6Address $ip ) => IpAddressPresenter::toArray( $ip ) )
            ->values()->all();

        return [
            'addresses' => $addresses,
            'total'     => $total,
            'truncated' => $total > count( $addresses ),
        ];
    }
}
