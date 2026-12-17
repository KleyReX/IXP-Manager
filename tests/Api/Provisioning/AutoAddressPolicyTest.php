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

use Illuminate\Support\Facades\{
    DB,
    Log
};

use IXP\Models\{
    IPv4Address,
    IPv6Address,
    Vlan,
    VlanInterface
};

use IXP\Support\Provisioning\{
    AutoAddressConfigurationException,
    IpAllocationException,
    IpAllocator
};

use Tests\Api\Provisioning\Concerns\PoolVlan;
use Tests\TestCase;

/**
 * Which free addresses "auto" never hands out - AutoAddressPolicy.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class AutoAddressPolicyTest extends TestCase
{
    use PoolVlan;

    /**
     * What "auto" may hand out, in the order it would.
     *
     * @return array<int,string>
     */
    private function eligible( Vlan $vlan, bool $ipv6 = false ): array
    {
        return ( new IpAllocator() )->eligible( $vlan, $ipv6 )->pluck( 'address' )->all();
    }

    private function auto( Vlan $vlan, bool $ipv6 = false ): ?string
    {
        return DB::transaction( fn() => ( new IpAllocator() )->claim( $vlan, 'auto', $ipv6 )?->address );
    }

    /**
     * A pool the web UI built from a /24 holds its network and its broadcast address; "auto"
     * hands out neither. Regression test: it handed out the network address first.
     */
    public function testTheNetworkAndBroadcastAddressOfAWebPoolAreNeverHandedOut(): void
    {
        $vlan = $this->poolVlan( '198.51.100.0/24' );
        $this->addInTheWebUi( $vlan, '198.51.100.0/24' );

        $stored = IPv4Address::where( 'vlanid', $vlan->id )->pluck( 'address' )->all();

        $this->assertCount( 256, $stored );
        $this->assertContains( '198.51.100.0', $stored, 'the web pool no longer holds the network address' );
        $this->assertContains( '198.51.100.255', $stored, 'the web pool no longer holds the broadcast address' );

        $this->assertSame( '198.51.100.1', $this->auto( $vlan ) );

        $eligible = $this->eligible( $vlan );

        $this->assertCount( 254, $eligible );
        $this->assertSame( '198.51.100.1', $eligible[ 0 ] );
        $this->assertSame( '198.51.100.254', $eligible[ 253 ] );

        // with nothing else left, there is nothing "auto" may take - and it says why:
        IPv4Address::where( 'vlanid', $vlan->id )->whereNotIn( 'address', [ '198.51.100.0', '198.51.100.255' ] )->delete();

        try {
            $this->auto( $vlan );
            $this->fail( '"auto" handed out the network or the broadcast address' );
        } catch( IpAllocationException $e ) {
            $this->assertStringContainsString( 'can be allocated automatically', $e->getMessage() );
            $this->assertStringContainsString( 'each of the 2 free addresses', $e->getMessage() );
        }
    }

    /**
     * An IPv6 pool from the web UI starts at the subnet-router anycast address. Regression
     * test: "auto" handed it out first.
     */
    public function testTheSubnetRouterAnycastAddressIsNeverHandedOut(): void
    {
        $vlan = $this->poolVlan( '2001:db8:99::/64' );
        $this->addInTheWebUi( $vlan, '2001:db8:99::/120' );

        $this->assertTrue( IPv6Address::where( 'vlanid', $vlan->id )->where( 'address', '2001:db8:99::' )->exists() );

        $this->assertSame( '2001:db8:99::1', $this->auto( $vlan, true ) );
        $this->assertNotContains( '2001:db8:99::', $this->eligible( $vlan, true ) );

        // an IPv6 network has no broadcast address: the last one is a member's like any other
        $this->assertContains( '2001:db8:99::ff', $this->eligible( $vlan, true ) );
    }

    /**
     * A /31 has no network and no broadcast address (RFC 3021), a /32 is one host, and a /127
     * has no subnet-router anycast address (RFC 6164).
     */
    public function testPointToPointAndHostNetworksExcludeNothing(): void
    {
        $vlan = $this->poolVlan( '198.51.100.0/31', '198.51.100.8/32', '2001:db8:99::/127' );

        $this->storeInPool( $vlan, false, '198.51.100.0', '198.51.100.1', '198.51.100.8' );
        $this->storeInPool( $vlan, true, '2001:db8:99::', '2001:db8:99::1' );

        $this->assertSame( [ '198.51.100.0', '198.51.100.1', '198.51.100.8' ], $this->eligible( $vlan ) );
        $this->assertSame( [ '2001:db8:99::', '2001:db8:99::1' ], $this->eligible( $vlan, true ) );

        // a /30 has both
        $vlan = $this->poolVlan( '198.51.100.4/30' );
        $this->storeInPool( $vlan, false, '198.51.100.4', '198.51.100.5', '198.51.100.6', '198.51.100.7' );

        $this->assertSame( [ '198.51.100.5', '198.51.100.6' ], $this->eligible( $vlan ) );
    }

    /**
     * The network of a VLAN is what its network information says, not what its pool was built
     * from: of a /23 added to the pool as two /24, only the first and the last address of the
     * /23 are the network's own.
     */
    public function testTheNetworkIsTheVlansNotTheOneAPoolWasBuiltFrom(): void
    {
        $vlan = $this->poolVlan( '198.51.100.0/23' );
        $this->addInTheWebUi( $vlan, '198.51.100.0/24' );
        $this->addInTheWebUi( $vlan, '198.51.101.0/24' );

        $eligible = $this->eligible( $vlan );

        $this->assertCount( 510, $eligible );
        $this->assertNotContains( '198.51.100.0', $eligible );
        $this->assertNotContains( '198.51.101.255', $eligible );
        $this->assertContains( '198.51.100.255', $eligible );
        $this->assertContains( '198.51.101.0', $eligible );
    }

    /**
     * Every network information row of the family counts - the schema permits several - and
     * one stored in another notation, or with a host address, means its network.
     */
    public function testEveryNetworkOfTheVlanCountsWhateverItsNotation(): void
    {
        $vlan = $this->poolVlan( '198.51.100.77/24', '203.0.113.0/24', '2001:0DB8:0099:0000::/64' );

        $this->storeInPool( $vlan, false, '198.51.100.0', '198.51.100.1', '203.0.113.0', '203.0.113.255' );
        $this->storeInPool( $vlan, true, '2001:db8:99::', '2001:0db8:99::0', '2001:db8:99::1' );

        $this->assertSame( [ '198.51.100.1' ], $this->eligible( $vlan ) );
        $this->assertSame( [ '2001:db8:99::1' ], $this->eligible( $vlan, true ) );
    }

    /**
     * Without network information nothing is the network's own; a row which is not a network
     * excludes nothing either, and is logged.
     */
    public function testWithoutUsableNetworkInformationNothingIsExcluded(): void
    {
        $vlan = $this->poolVlan();
        $this->storeInPool( $vlan, false, '198.51.100.0', '198.51.100.255' );

        $this->assertSame( [ '198.51.100.0', '198.51.100.255' ], $this->eligible( $vlan ) );

        Log::spy();

        $vlan = $this->poolVlan( 'not-an-address/24', '198.51.100.0/33' );
        $this->storeInPool( $vlan, false, '198.51.100.0', '198.51.100.255' );

        $this->assertSame( [ '198.51.100.0', '198.51.100.255' ], $this->eligible( $vlan ) );

        Log::shouldHaveReceived( 'warning' )->twice()->withArgs( fn( $message ) => str_contains( $message, 'is not an IPv4 network' ) );
    }

    /**
     * An address stored twice, in different notations, is handed out in neither. Regression
     * test: one of the two was handed out.
     */
    public function testAnAddressStoredTwiceIsNeverHandedOut(): void
    {
        $vlan = $this->poolVlan();
        $this->storeInPool( $vlan, true, '2001:db8:99::1', '2001:0db8:0099::0001', '2001:db8:99::2' );

        $this->assertSame( '2001:db8:99::2', $this->auto( $vlan, true ) );
        $this->assertSame( [ '2001:db8:99::2' ], $this->eligible( $vlan, true ) );
    }

    /**
     * The case that matters: the web assigned one notation of an address - setIp() adds a row
     * for the notation an operator types - and the other one looks free. Regression test: it
     * was handed out, giving the address to a second member.
     */
    public function testTheFreeTwinOfAnAddressInUseIsNeverHandedOut(): void
    {
        $vli      = VlanInterface::whereNotNull( 'ipv6addressid' )->firstOrFail();
        $expanded = implode( ':', str_split( bin2hex( inet_pton( $vli->ipv6address->address ) ), 4 ) );

        [ $twin ] = $this->storeInPool( $vli->vlan, true, $expanded );

        $this->assertNotContains( $twin, ( new IpAllocator() )->eligible( $vli->vlan, true )->pluck( 'id' )->all() );

        // and the only free address of a pool is no address at all when it is such a twin:
        $vlan = $this->poolVlan();
        $this->storeInPool( $vlan, true, '2001:db8:99::1', '2001:db8:99:0::1' );

        $this->expectException( IpAllocationException::class );
        $this->expectExceptionMessageMatches( '/more than once in different notations/' );

        $this->auto( $vlan, true );
    }

    // ------------------------------------------------------------- the installation's exclusion list

    private function exclude( string $list ): void
    {
        config( [ 'ixp_api.provisioning.auto_ip.exclude' => $list ] );
    }

    /**
     * The case the list is for: the low addresses of a pool are set aside for infrastructure
     * which no VLAN interface holds - here everything below .20, as two networks.
     */
    public function testExcludedAddressesAndNetworksAreNeverHandedOut(): void
    {
        $vlan = $this->poolVlan( '198.51.100.0/24', '2001:db8:99::/64' );
        $this->addInTheWebUi( $vlan, '198.51.100.0/27' );
        $this->addInTheWebUi( $vlan, '2001:db8:99::/124' );

        $this->exclude( '198.51.100.0/28, 198.51.100.16/30,2001:db8:99::/125,2001:db8:99::9' );

        $this->assertSame( '198.51.100.20', $this->auto( $vlan ) );
        $this->assertSame( '2001:db8:99::8', $this->auto( $vlan, true ) );
        $this->assertNotContains( '2001:db8:99::9', $this->eligible( $vlan, true ) );
        $this->assertCount( 12, $this->eligible( $vlan ) );
    }

    /**
     * Each entry applies to the pools of its family; a list of IPv4 entries leaves IPv6 alone.
     */
    public function testAnEntryAppliesToItsFamilyOnly(): void
    {
        $vlan = $this->poolVlan();
        $this->storeInPool( $vlan, false, '198.51.100.1', '198.51.100.2' );
        $this->storeInPool( $vlan, true, '2001:db8:99::1', '2001:db8:99::2' );

        $this->exclude( '198.51.100.1' );

        $this->assertSame( [ '198.51.100.2' ], $this->eligible( $vlan ) );
        $this->assertSame( [ '2001:db8:99::1', '2001:db8:99::2' ], $this->eligible( $vlan, true ) );
    }

    /**
     * A broken entry is never skipped: "auto" is unavailable - in either family - until it is
     * corrected, with a 503 and a reason, and the entry is logged. Explicit addresses still
     * work.
     */
    public function testABrokenEntryMakesAutoUnavailable(): void
    {
        $vlan = $this->poolVlan();
        $this->storeInPool( $vlan, false, '198.51.100.1', '198.51.100.2' );
        $this->storeInPool( $vlan, true, '2001:db8:99::1' );

        Log::spy();

        foreach( [ '10.0.0.5/24', '10.0.0.9-10.0.0.1', 'foo', '10.0.0.*', '0x0a000001', '167772161', '10.0.0.0/33',
                     '10.0.0.0/x', '10.0.0.0/', '0', '2001:db8::/129', 'fe80::1%eth0' ] as $entry ) {
            $this->exclude( "198.51.100.2,{$entry}" );

            foreach( [ false, true ] as $ipv6 ) {
                try {
                    $this->auto( $vlan, $ipv6 );
                    $this->fail( "'{$entry}' did not make \"auto\" unavailable" );
                } catch( AutoAddressConfigurationException $e ) {
                    $this->assertSame( 503, $e->status() );
                    $this->assertSame( 'auto_ip_exclude_invalid', $e->body()[ 'reason' ] );
                    $this->assertStringContainsString( "'{$entry}'", $e->body()[ 'message' ] );
                }
            }

            Log::shouldHaveReceived( 'error' )->withArgs( fn( $message ) => str_contains( $message, "'{$entry}'" ) )->twice();

            DB::transaction( function() use ( $vlan ) {
                $this->assertSame( '198.51.100.2', ( new IpAllocator() )->claim( $vlan, '198.51.100.2' )->address );
            } );
        }
    }

    /**
     * Separators alone leave nothing to exclude: such a list is empty, not broken.
     */
    public function testBlankEntriesAreIgnored(): void
    {
        $vlan = $this->poolVlan();
        $this->storeInPool( $vlan, false, '198.51.100.1' );

        $this->exclude( ',, ,' );

        $this->assertSame( '198.51.100.1', $this->auto( $vlan ) );
    }

    /**
     * When the list leaves "auto" nothing to take, the answer names it.
     */
    public function testAPoolTheListExcludesEntirelyIsReportedAsSuch(): void
    {
        $vlan = $this->poolVlan();
        $this->storeInPool( $vlan, false, '198.51.100.1', '198.51.100.2' );

        $this->exclude( '198.51.100.0/30' );

        $this->expectException( IpAllocationException::class );
        $this->expectExceptionMessageMatches( '/each of the 2 free addresses .* IXP_API_PROVISIONING_AUTO_IP_EXCLUDE/' );

        $this->auto( $vlan );
    }

    /**
     * The default is an empty list.
     */
    public function testTheListIsEmptyByDefault(): void
    {
        $previous = getenv( 'IXP_API_PROVISIONING_AUTO_IP_EXCLUDE' );

        $this->assertFalse( $previous, 'the test environment sets IXP_API_PROVISIONING_AUTO_IP_EXCLUDE' );

        $config = require base_path( 'config/ixp_api.php' );

        $this->assertSame( '', $config[ 'provisioning' ][ 'auto_ip' ][ 'exclude' ] );
    }

    /**
     * The policy restricts "auto" only. The web lets an operator assign any address of a pool,
     * and an explicit address here is not refused for being the network's own either.
     */
    public function testAnExplicitAddressIsNotRestricted(): void
    {
        $vlan = $this->poolVlan( '198.51.100.0/24' );
        $this->storeInPool( $vlan, false, '198.51.100.0', '198.51.100.255' );

        $this->exclude( '198.51.100.255' );

        DB::transaction( function() use ( $vlan ) {
            $this->assertSame( '198.51.100.0', ( new IpAllocator() )->claim( $vlan, '198.51.100.0' )->address );
            $this->assertSame( '198.51.100.255', ( new IpAllocator() )->claim( $vlan, '198.51.100.255' )->address );
        } );
    }

    /**
     * An empty pool is still reported as one, rather than as a pool whose addresses are all
     * excluded.
     */
    public function testAnEmptyPoolIsReportedAsSuch(): void
    {
        $vlan = $this->poolVlan( '198.51.100.0/24' );

        $this->expectException( IpAllocationException::class );
        $this->expectExceptionMessageMatches( '/^No free IPv4 address left in VLAN/' );

        $this->auto( $vlan );
    }
}
