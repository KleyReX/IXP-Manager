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

namespace Tests\Api\Provisioning;

use Illuminate\Support\Facades\DB;

use IXP\Models\IPv4Address;
use IXP\Models\IPv6Address;
use IXP\Models\Vlan;
use IXP\Models\VlanInterface;
use IXP\Support\Provisioning\IpAllocationException;
use IXP\Support\Provisioning\IpAllocator;

use Tests\Api\Provisioning\Concerns\PoolVlan;
use Tests\TestCase;

/**
 * Test address allocation.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class IpAllocatorTest extends TestCase
{
    use PoolVlan;

    private function allocator(): IpAllocator
    {
        return new IpAllocator();
    }

    private function vlanWithAddresses(): Vlan
    {
        $vlan = Vlan::whereHas( 'ipv4Addresses' )->first()
            ?? Vlan::has( 'ipv4Addresses' )->first();

        if( !$vlan ) {
            $id   = IPv4Address::query()->value( 'vlanid' );
            $vlan = Vlan::find( $id );
        }

        $this->assertNotNull( $vlan, 'the CI dataset has no VLAN with an address pool' );

        return $vlan;
    }

    public function testNextFreeReturnsAnUnassignedAddress(): void
    {
        $vlan = $this->vlanWithAddresses();

        DB::transaction( function() use ( $vlan ) {
            $ip = $this->allocator()->nextFree( $vlan );

            $this->assertNotNull( $ip );
            $this->assertSame( $vlan->id, (int)$ip->vlanid );
            $this->assertNull( $ip->vlanInterface, 'an address already in use was handed out as free' );
        } );
    }

    /**
     * Ordering must be numeric, not lexical: string ordering puts .10 before .9.
     */
    public function testNextFreeOrdersNumerically(): void
    {
        $vlan = $this->vlanWithAddresses();

        // Comparing against the single lowest address proves little: in most pools the lowest
        // is the same either way. The difference between numeric and lexical ordering only
        // shows up across a digit boundary - lexically ".10" sorts before ".9" - so compare a
        // whole run of addresses against a numerically sorted expectation.
        $expected = IPv4Address::where( 'vlanid', $vlan->id )
            ->whereDoesntHave( 'vlanInterface' )
            ->get()
            ->sort( fn( IPv4Address $a, IPv4Address $b ) =>
                ( ip2long( $a->address ) <=> ip2long( $b->address ) ) )
            ->pluck( 'address' )
            ->take( 15 )
            ->values()
            ->all();

        $lexical = IPv4Address::where( 'vlanid', $vlan->id )
            ->whereDoesntHave( 'vlanInterface' )
            ->orderBy( 'address' )
            ->limit( 15 )
            ->pluck( 'address' )
            ->all();

        $this->assertNotSame(
            $lexical,
            $expected,
            'this pool cannot distinguish numeric from lexical ordering - the test proves nothing'
        );

        $actual = IPv4Address::where( 'vlanid', $vlan->id )
            ->whereDoesntHave( 'vlanInterface' )
            ->orderByRaw( 'INET_ATON(address) ASC' )
            ->limit( 15 )
            ->pluck( 'address' )
            ->all();

        $this->assertSame( $expected, $actual, 'addresses are not ordered numerically' );

        DB::transaction( function() use ( $vlan, $expected ) {
            $this->assertSame( $expected[ 0 ], $this->allocator()->nextFree( $vlan )->address );
        } );
    }

    public function testAutoClaimsTheNextFreeAddress(): void
    {
        $vlan = $this->vlanWithAddresses();

        DB::transaction( function() use ( $vlan ) {
            $auto = $this->allocator()->claim( $vlan, 'auto' );
            $next = $this->allocator()->nextFree( $vlan );

            $this->assertNotNull( $auto );
            $this->assertSame( $next->id, $auto->id );
        } );
    }

    /**
     * A row which does not hold a readable address of its family is never handed out.
     * INET_ATON() reads such a row as NULL, which sorts first, or - `10.1` - as an address it
     * does not hold, so ordered by that alone "auto" would hand it out before any other.
     */
    public function testUnreadableStoredAddressIsNeverHandedOut(): void
    {
        $vlan = $this->poolVlan();

        $this->storeInPool( $vlan, false, 'garbage', '10.1', ' 10.0.0.2', '198.51.100.7' );
        $this->storeInPool( $vlan, true, 'garbage', '10.0.0.1', 'fe80::1%eth0', '2001:db8:99::7' );

        DB::transaction( function() use ( $vlan ) {
            $this->assertSame( '198.51.100.7', $this->allocator()->nextFree( $vlan )->address );
            $this->assertSame( '2001:db8:99::7', $this->allocator()->nextFree( $vlan, true )->address );
        } );

        $this->assertSame( [ '198.51.100.7' ], $this->allocator()->eligible( $vlan )->pluck( 'address' )->all() );
        $this->assertSame( [ '2001:db8:99::7' ], $this->allocator()->eligible( $vlan, true )->pluck( 'address' )->all() );
    }

    /**
     * eligible() is the order nextFree() takes addresses in.
     */
    public function testEligibleOrderMatchesNextFree(): void
    {
        $vlan = $this->vlanWithAddresses();

        DB::transaction( function() use ( $vlan ) {
            foreach( [ false, true ] as $ipv6 ) {
                $this->assertSame(
                    $this->allocator()->eligible( $vlan, $ipv6 )->value( 'id' ),
                    $this->allocator()->nextFree( $vlan, $ipv6 )->id
                );
            }
        } );
    }

    public function testNullOrEmptyRequestYieldsNoAddress(): void
    {
        $vlan = $this->vlanWithAddresses();

        $this->assertNull( $this->allocator()->claim( $vlan, null ) );
        $this->assertNull( $this->allocator()->claim( $vlan, '' ) );
        $this->assertNull( $this->allocator()->claim( $vlan, '   ' ) );
    }

    public function testExplicitFreeAddressIsClaimed(): void
    {
        $vlan = $this->vlanWithAddresses();

        DB::transaction( function() use ( $vlan ) {
            $free = IPv4Address::where( 'vlanid', $vlan->id )->whereDoesntHave( 'vlanInterface' )->first();

            $claimed = $this->allocator()->claim( $vlan, $free->address );

            $this->assertSame( $free->id, $claimed->id );
        } );
    }

    public function testAddressAlreadyInUseIsRejected(): void
    {
        $used = IPv4Address::whereHas( 'vlanInterface' )->first();

        if( !$used ) {
            $this->markTestSkipped( 'the CI dataset has no assigned IPv4 address' );
        }

        $vlan = Vlan::find( $used->vlanid );

        $this->expectException( IpAllocationException::class );
        $this->expectExceptionMessageMatches( '/already assigned/' );

        $this->allocator()->claim( $vlan, $used->address );
    }

    public function testAddressOutsideThePoolIsRejected(): void
    {
        $vlan = $this->vlanWithAddresses();

        $this->expectException( IpAllocationException::class );
        $this->expectExceptionMessageMatches( '/not in the address pool/' );

        $this->allocator()->claim( $vlan, '203.0.113.253' );
    }

    public function testMalformedAddressIsRejected(): void
    {
        $vlan = $this->vlanWithAddresses();

        $this->expectException( IpAllocationException::class );
        $this->expectExceptionMessageMatches( '/not a valid/' );

        $this->allocator()->claim( $vlan, 'not-an-address' );
    }

    /**
     * An IPv6 address written in a different but equivalent form must still match the pool
     * entry, although the web UI's own comparisons - setIp() included - compare the raw strings.
     */
    public function testIpv6IsMatchedRegardlessOfNotation(): void
    {
        $free = IPv6Address::whereDoesntHave( 'vlanInterface' )->first();

        if( !$free ) {
            $this->markTestSkipped( 'the CI dataset has no free IPv6 address' );
        }

        $vlan = Vlan::find( $free->vlanid );

        // expand the stored form into its fully written, equivalent notation
        // (2001:db8::1 -> 2001:0db8:0000:0000:0000:0000:0000:0001):
        $expanded = implode( ':', str_split( bin2hex( inet_pton( $free->address ) ), 4 ) );

        $this->assertNotSame( $free->address, $expanded, 'the stored address is already fully written out' );

        DB::transaction( function() use ( $vlan, $expanded, $free ) {
            $claimed = $this->allocator()->claim( $vlan, $expanded, true );

            $this->assertSame( $free->id, $claimed->id );
        } );
    }

    /**
     * The converse: a pool row stored in another notation than the canonical one is found by
     * the canonical form, and returned as stored - setIp() looks it up by its text - rather
     * than reported "not in the address pool".
     */
    public function testExplicitClaimFindsANonCanonicalStoredRow(): void
    {
        $vlan = $this->poolVlan();
        [ $id ] = $this->storeInPool( $vlan, true, '2001:0db8:0099:0000::0077' );

        DB::transaction( function() use ( $vlan, $id ) {
            $claimed = $this->allocator()->claim( $vlan, '2001:db8:99::77', true );

            $this->assertSame( $id, $claimed->id );
            $this->assertSame( '2001:0db8:0099:0000::0077', $claimed->address );
        } );
    }

    /**
     * An address stored twice, in two notations, is taken when either row is held: asking for
     * it in the notation of the free row must not hand out the address a second time by
     * claiming the free row.
     */
    public function testExplicitClaimRefusesATwinHeldBySomeoneElse(): void
    {
        $held     = IPv6Address::whereHas( 'vlanInterface' )->firstOrFail();
        $vlan     = Vlan::findOrFail( $held->vlanid );
        $expanded = implode( ':', str_split( bin2hex( inet_pton( $held->address ) ), 4 ) );

        $this->storeInPool( $vlan, true, $expanded );

        try {
            DB::transaction( fn() => $this->allocator()->claim( $vlan, $expanded, true ) );
            $this->fail( 'the free twin of an address in use was handed out' );
        } catch( IpAllocationException $e ) {
            $this->assertStringContainsString( 'already assigned', $e->getMessage() );
            $this->assertStringContainsString( "stored as {$held->address}", $e->getMessage() );
        }
    }

    /**
     * Of two rows of one address, the one the interface holds is the one it keeps - naming the
     * address, in either notation, is not a request to move to the other row. Here it holds the
     * row in the other notation, which the preference for the canonical one would pass over.
     */
    public function testExplicitClaimPrefersTheTwinTheInterfaceHolds(): void
    {
        $vli       = $this->dualStackInterface();
        $canonical = inet_ntop( inet_pton( $vli->ipv6address->address ) );

        [ $twin ] = $this->storeInPool( $vli->vlan, true, implode( ':', str_split( bin2hex( inet_pton( $canonical ) ), 4 ) ) );

        $vli->ipv6addressid = $twin;
        $vli->save();

        DB::transaction( function() use ( $vli, $canonical, $twin ) {
            $this->assertSame( $twin, $this->allocator()->claim( $vli->vlan, $canonical, true, $vli )->id );
        } );
    }

    /**
     * Of two free rows of one address, the canonical one is taken.
     */
    public function testExplicitClaimPrefersTheCanonicalOfTwoFreeTwins(): void
    {
        $vlan = $this->poolVlan();
        [ , $canonical ] = $this->storeInPool( $vlan, true, '2001:db8:99:0::5', '2001:db8:99::5' );

        DB::transaction( function() use ( $vlan, $canonical ) {
            $this->assertSame( $canonical, $this->allocator()->claim( $vlan, '2001:0db8:99::0005', true )->id );
        } );
    }

    // ------------------------------------------------------------- claiming for an existing interface

    /**
     * A VLAN interface holding an address of each family.
     */
    private function dualStackInterface(): VlanInterface
    {
        $vli = VlanInterface::whereNotNull( 'ipv4addressid' )->whereNotNull( 'ipv6addressid' )->first();

        if( !$vli ) {
            $this->markTestSkipped( 'the CI dataset has no dual stack VLAN interface' );
        }

        return $vli;
    }

    /**
     * A PATCH naming the interface's current address is not a request for somebody else's.
     */
    public function testAnInterfacesOwnAddressIsFreeForIt(): void
    {
        $vli = $this->dualStackInterface();

        DB::transaction( function() use ( $vli ) {
            $claimed = $this->allocator()->claim( $vli->vlan, $vli->ipv4address->address, false, $vli );

            $this->assertSame( (int)$vli->ipv4addressid, $claimed->id );
        } );
    }

    public function testAnInterfacesAddressIsStillTakenForAnotherInterface(): void
    {
        $vli   = $this->dualStackInterface();
        $other = VlanInterface::where( 'id', '!=', $vli->id )->firstOrFail();

        $this->expectException( IpAllocationException::class );
        $this->expectExceptionMessageMatches( '/already assigned/' );

        $this->allocator()->claim( $vli->vlan, $vli->ipv4address->address, false, $other );
    }

    /**
     * "auto" asks for an address, not a different one: an interface which holds one in the VLAN
     * keeps it, so that a retried PATCH does not walk through the pool.
     */
    public function testAutoKeepsTheAddressAnInterfaceHolds(): void
    {
        $vli = $this->dualStackInterface();

        DB::transaction( function() use ( $vli ) {
            $this->assertSame( (int)$vli->ipv4addressid, $this->allocator()->claim( $vli->vlan, 'auto', false, $vli )->id );
            $this->assertSame( (int)$vli->ipv6addressid, $this->allocator()->claim( $vli->vlan, 'auto', true, $vli )->id );
        } );
    }

    /**
     * An address the installation excludes after an interface was given it stays the
     * interface's: "auto" for that family returns it rather than renumbering.
     */
    public function testAutoKeepsTheHeldAddressEvenIfNowExcluded(): void
    {
        $vli = $this->dualStackInterface();

        config( [ 'ixp_api.provisioning.auto_ip.exclude' => $vli->ipv4address->address . ',' . $vli->ipv6address->address ] );

        DB::transaction( function() use ( $vli ) {
            $this->assertSame( (int)$vli->ipv4addressid, $this->allocator()->claim( $vli->vlan, 'auto', false, $vli )->id );
            $this->assertSame( (int)$vli->ipv6addressid, $this->allocator()->claim( $vli->vlan, 'auto', true, $vli )->id );
        } );
    }

    /**
     * An address held in another VLAN is no help to an interface moving to this one: "auto"
     * allocates a free address of this VLAN, and the old address is not accepted here.
     */
    public function testAnAddressHeldInAnotherVlanDoesNotCount(): void
    {
        $vli   = $this->dualStackInterface();
        $other = Vlan::whereKeyNot( $vli->vlanid )->whereHas( 'ipv4Addresses' )->firstOrFail();

        DB::transaction( function() use ( $vli, $other ) {
            $auto = $this->allocator()->claim( $other, 'auto', false, $vli );
            $next = $this->allocator()->nextFree( $other );

            $this->assertSame( $other->id, (int)$auto->vlanid );
            $this->assertSame( $next->id, $auto->id );
        } );

        $this->expectException( IpAllocationException::class );
        $this->expectExceptionMessageMatches( '/not in the address pool/' );

        $this->allocator()->claim( $other, $vli->ipv4address->address, false, $vli );
    }
}
