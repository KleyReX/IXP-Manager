<?php

namespace Tests\Api\Provisioning;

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


use Illuminate\Support\Facades\{
    DB,
    Log
};
use Illuminate\Testing\TestResponse;

use IXP\Http\Controllers\IpAddressController;
use IXP\Http\Requests\Api\V4\Provisioning\StoreIpAddresses;
use IXP\Http\Requests\IpAddress\Store as WebStore;

use IXP\Models\{
    IPv4Address,
    IPv6Address,
    Vlan,
    VlanInterface
};

use IXP\Support\Provisioning\IpAllocator;

use Tests\Api\Provisioning\Concerns\{
    PoolVlan,
    ProvisionsConnections,
    RecordsTransactionQueries
};
use Tests\TestCase;

/**
 * POST vlan/{vlan}/address: adding addresses to a VLAN's pool, as the web UI's form does.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class IpPoolTest extends TestCase
{
    use PoolVlan;
    use ProvisionsConnections;
    use RecordsTransactionQueries;

    private function fill( Vlan $vlan, array $body ): TestResponse
    {
        return $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->postJson( "/admin/api/v4/provisioning/vlan/{$vlan->id}/address", $body );
    }

    /**
     * The addresses of a VLAN's pool, as stored, in numeric order.
     *
     * @return list<string>
     */
    private function pool( Vlan $vlan, bool $ipv6 = false ): array
    {
        $model = $ipv6 ? IPv6Address::class : IPv4Address::class;

        return $model::where( 'vlanid', $vlan->id )->orderByRaw( ( $ipv6 ? 'INET6_ATON' : 'INET_ATON' ) . '(address)' )
            ->pluck( 'address' )->all();
    }

    /**
     * The fields the web form refuses for a network, sorted.
     *
     * @return list<string>
     */
    private function webErrors( Vlan $vlan, string $network ): array
    {
        $this->flushSession();

        $this->actingAs( $this->getSuperUser() )
            ->post( route( 'ip-address@store' ), [ 'vlan' => $vlan->id, 'network' => $network ] )
            ->assertStatus( 302 );

        return session( 'errors' )?->getBag( 'default' )->keys() ?? [];
    }

    // ----------------------------------------------------------------------------- adding

    public function testANetworkIsAddedInNumericOrder(): void
    {
        $vlan = $this->poolVlan( '198.51.100.0/24' );

        Log::spy();

        $response = $this->fill( $vlan, [ 'network' => '198.51.100.0/28' ] )
            ->assertStatus( 201 )
            ->assertJsonPath( 'vlan.id', $vlan->id )
            ->assertJsonPath( 'protocol', 4 )
            ->assertJsonPath( 'dry_run', false )
            ->assertJsonPath( 'preexisting', [] );

        $added = $response->json( 'added' );

        $this->assertCount( 16, $added );
        $this->assertSame( '198.51.100.0', $added[ 0 ][ 'address' ] );
        $this->assertSame( '198.51.100.15', $added[ 15 ][ 'address' ] );
        $this->assertTrue( $added[ 0 ][ 'free' ] );
        $this->assertSame( (int)IPv4Address::where( 'vlanid', $vlan->id )->where( 'address', '198.51.100.0' )->value( 'id' ), $added[ 0 ][ 'id' ] );
        $this->assertSame( array_column( $added, 'address' ), $this->pool( $vlan ) );

        Log::shouldHaveReceived( 'notice' )->withArgs( fn( $m ) => str_contains( $m, 'added 16 IPv4 address(es) (198.51.100.0 to 198.51.100.15) to the pool of VLAN' ) )->once();
    }

    /**
     * Any notation of the network is read; what is added is canonical, as from the web form.
     */
    public function testAnIpv6NetworkInAnyNotationAddsCanonicalAddresses(): void
    {
        $vlan = $this->poolVlan( '2001:db8:99::/64' );

        $this->fill( $vlan, [ 'network' => ' 2001:0DB8:0099:0000::/126 ' ] )
            ->assertStatus( 201 )
            ->assertJsonPath( 'protocol', 6 );

        $this->assertSame( [ '2001:db8:99::', '2001:db8:99::1', '2001:db8:99::2', '2001:db8:99::3' ], $this->pool( $vlan, true ) );
    }

    /**
     * The use case: the caller works out an address of its own - from the member's ASN, say -,
     * adds it to the pool and names it explicitly.
     */
    public function testABareAddressIsAddedAndCanThenBeClaimed(): void
    {
        $vlan = $this->poolVlan( '2001:db8:99::/64' );

        $this->fill( $vlan, [ 'network' => '2001:db8:99::6:5551:1' ] )
            ->assertStatus( 201 )
            ->assertJsonCount( 1, 'added' )
            ->assertJsonPath( 'added.0.address', '2001:db8:99::6:5551:1' )
            ->assertJsonPath( 'warnings', [] );

        DB::transaction( function() use ( $vlan ) {
            $this->assertSame( '2001:db8:99::6:5551:1', ( new IpAllocator() )->claim( $vlan, '2001:db8:99::6:5551:1', true )->address );
        } );
    }

    /**
     * The same over HTTP: a connection which names the address added gets the row added, and
     * the pool keeps its size.
     */
    public function testAConnectionNamingAnAddressAddedGetsItsRow(): void
    {
        $vlan  = $this->poolVlan( '2001:db8:99::/64' );
        $added = $this->fill( $vlan, [ 'network' => '2001:db8:99::6:5551:1', 'skip' => true ] )
            ->assertStatus( 201 )
            ->json( 'added.0.id' );

        $sp = $this->freePort( 1 );

        $this->provisioning( 'POST', 'member/5/connection', [
            'vlanid'        => $vlan->id,
            'switch'        => $sp->switchid,
            'switchportid'  => $sp->id,
            'speed'         => 10000,
            'ipv4enabled'   => false,
            'ipv6enabled'   => true,
            'ipv6address'   => '2001:db8:99::6:5551:1',
            'ipv6hostname'  => 'pooltest.example.com',
        ] )->assertStatus( 201 );

        $this->assertSame( $added, (int)VlanInterface::where( 'vlanid', $vlan->id )->sole()->ipv6addressid );
        $this->assertSame( [ '2001:db8:99::6:5551:1' ], $this->pool( $vlan, true ) );
    }

    /**
     * The web form's decimal mode, by the web form's code: the same addresses, with and without
     * overflow.
     */
    public function testDecimalModeAddsWhatTheWebFormAdds(): void
    {
        $api = $this->poolVlan( '2001:db8:99::/64' );

        $this->fill( $api, [ 'network' => '2001:db8:99::/120', 'decimal' => true ] )->assertStatus( 201 );

        $web = Vlan::create( [ 'name' => 'Web pool', 'number' => 3998, 'infrastructureid' => 1, 'private' => false ] );

        $this->actingAs( $this->getSuperUser() )
            ->post( route( 'ip-address@store' ), [ 'vlan' => $web->id, 'network' => '2001:db8:99::/120', 'decimal' => 1 ] )
            ->assertSessionHasNoErrors();

        $this->assertSame( $this->pool( $web, true ), $this->pool( $api, true ) );
        $this->assertCount( 100, $this->pool( $api, true ) );
        $this->assertNotContains( '2001:db8:99::a', $this->pool( $api, true ) );

        // with overflow as many addresses as the network has, past its end: a /124 has sixteen,
        // ::0 to ::9 and ::10 to ::15
        $this->fill( $api, [ 'network' => '2001:db8:99:1::/124', 'decimal' => true, 'overflow' => true ] )
            ->assertStatus( 201 )
            ->assertJsonCount( 16, 'added' )
            ->assertJsonPath( 'added.15.address', '2001:db8:99:1::15' );

        $this->actingAs( $this->getSuperUser() )
            ->post( route( 'ip-address@store' ), [ 'vlan' => $web->id, 'network' => '2001:db8:99:1::/124', 'decimal' => 1, 'overflow' => 1 ] )
            ->assertSessionHasNoErrors();

        $this->assertSame( $this->pool( $web, true ), $this->pool( $api, true ) );

        // decimal is for IPv6; for IPv4 it is ignored, as in the web form
        $this->fill( $api, [ 'network' => '198.51.100.0/30', 'decimal' => true ] )->assertStatus( 201 )->assertJsonCount( 4, 'added' );
    }

    /**
     * Without overflow the web form's decimal mode never considers the last address of the
     * network. Where that leaves nothing at all - a single address - the request is refused
     * instead of answered as if the address were in place; where it leaves out a decimal last
     * address, a warning names it. The list itself stays the web form's.
     */
    public function testDecimalModeSaysWhatItLeavesOut(): void
    {
        $vlan = $this->poolVlan( '2001:db8:99::/64' );

        foreach( [ '2001:db8:99::6:5551:1', '2001:db8:99::6:5551:1/128', '2001:db8:99::a0/124' ] as $network ) {
            $this->fill( $vlan, [ 'network' => $network, 'decimal' => true, 'skip' => true ] )
                ->assertStatus( 422 )
                ->assertJsonValidationErrors( [ 'decimal' ] );
        }

        $this->assertSame( [], $this->pool( $vlan, true ) );

        $this->fill( $vlan, [ 'network' => '2001:db8:99::7:0/127', 'decimal' => true ] )
            ->assertStatus( 201 )
            ->assertJsonPath( 'added.*.address', [ '2001:db8:99::7:0' ] )
            ->assertJsonPath( 'warnings', fn( array $w ) => count( preg_grep( '/^In decimal mode without overflow .* 2001:db8:99::7:1 /', $w ) ) === 1 );

        // a last address which is not decimal is left out as it would be anyway, without a word
        $this->fill( $vlan, [ 'network' => '2001:db8:99::/120', 'decimal' => true, 'skip' => true ] )
            ->assertStatus( 201 )
            ->assertJsonPath( 'warnings', fn( array $w ) => !preg_grep( '/decimal/', $w ) );

        // and with overflow, or without decimal, a single address is added
        $this->fill( $vlan, [ 'network' => '2001:db8:99::6:5551:1', 'decimal' => true, 'overflow' => true ] )
            ->assertStatus( 201 )
            ->assertJsonPath( 'added.*.address', [ '2001:db8:99::6:5551:1' ] );

        $this->fill( $vlan, [ 'network' => '2001:db8:99::6:5551:2' ] )
            ->assertStatus( 201 )
            ->assertJsonPath( 'added.*.address', [ '2001:db8:99::6:5551:2' ] );
    }

    // ------------------------------------------------------------------- what the pool holds

    /**
     * By default, as in the web form, an overlap adds nothing.
     */
    public function testAnOverlapAddsNothingWithoutSkip(): void
    {
        $vlan = $this->poolVlan( '198.51.100.0/24' );
        $this->storeInPool( $vlan, false, '198.51.100.2' );

        $this->fill( $vlan, [ 'network' => '198.51.100.0/30' ] )
            ->assertStatus( 409 )
            ->assertJsonPath( 'reason', 'addresses_exist' )
            ->assertJsonPath( 'preexisting.0.address', '198.51.100.2' )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, '198.51.100.2' ) && str_contains( $m, 'skip=true' ) );

        $this->assertSame( [ '198.51.100.2' ], $this->pool( $vlan ) );
    }

    /**
     * With skip only what is missing is added, so the request can be repeated.
     */
    public function testSkipAddsWhatIsMissingAndCanBeRepeated(): void
    {
        $vlan = $this->poolVlan( '198.51.100.0/24' );
        $this->storeInPool( $vlan, false, '198.51.100.2' );

        $this->fill( $vlan, [ 'network' => '198.51.100.0/30', 'skip' => true ] )
            ->assertStatus( 201 )
            ->assertJsonPath( 'preexisting.0.address', '198.51.100.2' )
            ->assertJsonCount( 3, 'added' );

        Log::spy();

        $this->fill( $vlan, [ 'network' => '198.51.100.0/30', 'skip' => 'true' ] )
            ->assertStatus( 200 )
            ->assertJsonPath( 'added', [] )
            ->assertJsonCount( 4, 'preexisting' );

        Log::shouldNotHaveReceived( 'notice' );

        $this->assertSame( [ '198.51.100.0', '198.51.100.1', '198.51.100.2', '198.51.100.3' ], $this->pool( $vlan ) );
    }

    /**
     * An address the pool holds in another notation is held: no second row for it, which the
     * web form would add.
     */
    public function testAnAddressHeldInAnotherNotationIsHeld(): void
    {
        $vlan = $this->poolVlan( '2001:db8:99::/64' );
        [ $id ] = $this->storeInPool( $vlan, true, '2001:0db8:0099::0001' );

        $this->fill( $vlan, [ 'network' => '2001:db8:99::/127' ] )
            ->assertStatus( 409 )
            ->assertJsonPath( 'preexisting.0.id', $id )
            ->assertJsonPath( 'preexisting.0.address', '2001:0db8:0099::0001' );

        $this->fill( $vlan, [ 'network' => '2001:db8:99::/127', 'skip' => true ] )
            ->assertStatus( 201 )
            ->assertJsonPath( 'added.0.address', '2001:db8:99::' )
            ->assertJsonCount( 1, 'added' );

        $this->assertSame( [ '2001:db8:99::', '2001:0db8:0099::0001' ], $this->pool( $vlan, true ) );
    }

    /**
     * What the pool holds is what the database reads as an address, and nothing else decides
     * it. The database reads an IPv4 address with leading zeros, which PHP's inet_pton() reads
     * or not depending on the C library - glibc refuses it. Regression test: where PHP refused
     * it, the row was reported as preexisting and its address was added a second time.
     */
    public function testARowTheDatabaseReadsIsHeldWhateverPhpMakesOfIt(): void
    {
        $vlan = $this->poolVlan( '198.51.100.0/24' );
        [ $id ] = $this->storeInPool( $vlan, false, '198.51.100.002' );

        $this->fill( $vlan, [ 'network' => '198.51.100.0/30', 'skip' => true ] )
            ->assertStatus( 201 )
            ->assertJsonPath( 'preexisting.*.id', [ $id ] )
            ->assertJsonPath( 'added.*.address', [ '198.51.100.0', '198.51.100.1', '198.51.100.3' ] );

        $this->assertSame( [ '198.51.100.0', '198.51.100.1', '198.51.100.002', '198.51.100.3' ], $this->pool( $vlan ) );
    }

    /**
     * An address held by a VLAN interface is reported with its holder.
     */
    public function testPreexistingAddressesNameTheirHolder(): void
    {
        $ip = IPv4Address::whereHas( 'vlanInterface' )->firstOrFail();

        $this->fill( $ip->vlan, [ 'network' => $ip->address, 'skip' => true ] )
            ->assertStatus( 200 )
            ->assertJsonPath( 'preexisting.0.id', $ip->id )
            ->assertJsonPath( 'preexisting.0.free', false )
            ->assertJsonPath( 'preexisting.0.assigned_to.vlan_interface', $ip->vlanInterface->id );
    }

    /**
     * An address another request adds between the look-up and the insert - the web form, which
     * takes no lock - is a 409 too, and nothing is added. The other request is simulated by a
     * row inserted just before the first of ours.
     */
    public function testAnAddressAddedConcurrentlyIs409(): void
    {
        $vlan = $this->poolVlan( '198.51.100.0/24' );

        IPv4Address::creating( function( IPv4Address $ip ) {
            if( $ip->address === '198.51.100.1' ) {
                DB::table( 'ipv4address' )->insert( [ 'vlanid' => $ip->vlanid, 'address' => $ip->address ] );
            }
        } );

        $this->fill( $vlan, [ 'network' => '198.51.100.0/30', 'skip' => true ] )
            ->assertStatus( 409 )
            ->assertJsonPath( 'reason', 'concurrent_insert' )
            ->assertJsonStructure( [ 'message', 'reason', 'preexisting' ] );

        $this->assertSame( [], $this->pool( $vlan ) );
    }

    /**
     * The VLAN row is locked before the pool is read, as every request allocating "auto" in
     * the VLAN locks it first.
     */
    public function testTheVlanIsLockedBeforeThePoolIsRead(): void
    {
        $vlan = $this->poolVlan( '198.51.100.0/24' );

        $transactions = $this->transactionQueries(
            fn() => $this->fill( $vlan, [ 'network' => '198.51.100.0/30' ] )->assertStatus( 201 )
        );

        $statements = $this->transactionWith( $transactions, '/^insert into `ipv4address`/' );

        $this->assertMatchesRegularExpression( '/^select .* from `vlan` where `vlan`.`id` = \? limit 1 for update$/', $statements[ 0 ],
            "the first statement of the transaction is not the lock on the VLAN:\n" . implode( "\n", $statements ) );
    }

    // ------------------------------------------------------------------------------ dry run

    public function testADryRunAddsNothing(): void
    {
        $vlan = $this->poolVlan( '198.51.100.0/24' );
        $this->storeInPool( $vlan, false, '198.51.100.3' );

        Log::spy();

        $this->fill( $vlan, [ 'network' => '198.51.100.0/30', 'skip' => true, 'dry_run' => 'true' ] )
            ->assertStatus( 200 )
            ->assertJsonPath( 'dry_run', true )
            ->assertJsonPath( 'added.*.address', [ '198.51.100.0', '198.51.100.1', '198.51.100.2' ] )
            ->assertJsonPath( 'added.*.id', [ null, null, null ] )
            ->assertJsonPath( 'preexisting.0.address', '198.51.100.3' )
            ->assertJsonCount( 1, 'warnings' );

        Log::shouldNotHaveReceived( 'notice' );

        $this->assertSame( [ '198.51.100.3' ], $this->pool( $vlan ) );

        // and refuses what the request refuses
        $this->fill( $vlan, [ 'network' => '198.51.100.0/30', 'dry_run' => true ] )
            ->assertStatus( 409 )
            ->assertJsonPath( 'reason', 'addresses_exist' );
    }

    // ----------------------------------------------------------------------------- warnings

    /**
     * Addresses outside every network of the VLAN, and those "auto" never hands out.
     */
    public function testWarningsNameAddressesOutsideTheNetworksAndThoseAutoSkips(): void
    {
        $vlan = $this->poolVlan( '198.51.100.0/24' );

        config( [ 'ixp_api.provisioning.auto_ip.exclude' => '198.51.100.0/28' ] );

        $warnings = $this->fill( $vlan, [ 'network' => '198.51.100.0/24' ] )->assertStatus( 201 )->json( 'warnings' );

        $this->assertCount( 1, $warnings );
        $this->assertStringStartsWith( '17 of the addresses added are never handed out by "auto": 198.51.100.0 (network address of '
            . '198.51.100.0/24), 198.51.100.1 (excluded by IXP_API_PROVISIONING_AUTO_IP_EXCLUDE (198.51.100.0/28)), ', $warnings[ 0 ] );
        $this->assertStringContainsString( ' and 12 more.', $warnings[ 0 ] );

        $warnings = $this->fill( $vlan, [ 'network' => '203.0.113.0/31' ] )->assertStatus( 201 )->json( 'warnings' );

        $this->assertSame( [ "2 of the addresses added lie outside every IPv4 network of VLAN Pool test LAN (id {$vlan->id}) - "
            . '198.51.100.0/24: 203.0.113.0, 203.0.113.1.' ], $warnings );

        $warnings = $this->fill( $vlan, [ 'network' => '2001:db8:99::1' ] )->assertStatus( 201 )->json( 'warnings' );

        $this->assertSame( [ "1 of the addresses added lie outside every IPv6 network of VLAN Pool test LAN (id {$vlan->id}) - "
            . 'it has no IPv6 network information: 2001:db8:99::1.' ], $warnings );
    }

    /**
     * A broken exclusion list does not stop a pool being filled: it is a warning.
     */
    public function testABrokenExclusionListIsAWarning(): void
    {
        $vlan = $this->poolVlan( '198.51.100.0/24' );

        config( [ 'ixp_api.provisioning.auto_ip.exclude' => 'nonsense' ] );

        $this->fill( $vlan, [ 'network' => '198.51.100.8/31' ] )
            ->assertStatus( 201 )
            ->assertJsonPath( 'warnings.0', fn( string $w ) => str_contains( $w, "IXP_API_PROVISIONING_AUTO_IP_EXCLUDE: 'nonsense'" ) );
    }

    // --------------------------------------------------------------------------- validation

    /**
     * The web form's rules, less `vlan` which is the route's, plus the delta - and `network`
     * checked as the web form's after-hook checks it.
     */
    public function testTheRulesAreTheWebFormsPlusTheDelta(): void
    {
        $web = WebStore::create( '/', 'POST' )->rules();
        $api = StoreIpAddresses::create( '/', 'POST' )->rules();

        unset( $web[ 'vlan' ], $web[ 'network' ] );

        $this->assertEquals( $web, array_diff_key( $api, StoreIpAddresses::delta(), [ 'network' => true ] ) );
        $this->assertSame( [], array_intersect_key( StoreIpAddresses::delta(), WebStore::create( '/', 'POST' )->rules() ) );
        $this->assertContains( 'required', $api[ 'network' ] );
        $this->assertContains( 'max:255', $api[ 'network' ] );
    }

    /**
     * What the web form refuses the API refuses, and what it accepts the API accepts - where
     * the web form answers at all.
     */
    public function testNetworksAreJudgedAsTheWebFormJudgesThem(): void
    {
        $vlan = $this->poolVlan( '198.51.100.0/24' );

        foreach( [ '198.51.100.0/23', '2001:db8:99::/119', '198.51.100.5/24', 'abc' ] as $network ) {
            $this->assertSame( [ 'network' ], $this->webErrors( $vlan, $network ), "the web form accepts {$network}" );

            $this->fill( $vlan, [ 'network' => $network ] )->assertStatus( 422 )->assertJsonValidationErrors( [ 'network' ] );
        }

        foreach( [ '198.51.100.0/24', '198.51.100.7', '2001:db8:99::/120', '2001:db8:99::1/128' ] as $network ) {
            $this->assertSame( [], $this->webErrors( $vlan, $network ), "the web form refuses {$network}" );

            $this->fill( $vlan, [ 'network' => $network, 'skip' => true ] )->assertSuccessful();
        }

        $this->fill( $vlan, [ 'network' => '198.51.100.5/24' ] )
            ->assertJsonPath( 'errors.network.0', 'The network does not start at its first address. Did you mean 198.51.100.0/24?' );
    }

    /**
     * Where the web form's after-hook throws, the API answers a validation error.
     */
    public function testAPrefixLengthTheWebFormCannotReadIs422(): void
    {
        $vlan = $this->poolVlan();

        foreach( [ '198.51.100.0/33', '198.51.100.0/x', '198.51.100.0/', '198.51.100.0/24/1', '2001:db8::/129', [ '198.51.100.0/24' ], 24 ] as $network ) {
            $this->fill( $vlan, [ 'network' => $network ] )->assertStatus( 422 )->assertJsonValidationErrors( [ 'network' ] );
        }

        $this->assertSame( [], $this->pool( $vlan ) );
    }

    public function testUnknownKeysAndNonBooleanFlagsAre422(): void
    {
        $vlan = $this->poolVlan();

        foreach( [ 'dryrun' => true, 'vlan' => $vlan->id, 'dry-run' => true ] as $key => $value ) {
            $this->fill( $vlan, [ 'network' => '198.51.100.0/30', $key => $value ] )
                ->assertStatus( 422 )
                ->assertJsonValidationErrors( [ $key ] );
        }

        foreach( [ 'skip', 'decimal', 'overflow', 'dry_run' ] as $flag ) {
            $this->fill( $vlan, [ 'network' => '198.51.100.0/30', $flag => 'perhaps' ] )
                ->assertStatus( 422 )
                ->assertJsonValidationErrors( [ $flag ] );

            $this->fill( $vlan, [ 'network' => '198.51.100.0/30', $flag => '' ] )
                ->assertStatus( 422 )
                ->assertJsonValidationErrors( [ $flag ] );
        }

        $this->fill( $vlan, [] )->assertStatus( 422 )->assertJsonValidationErrors( [ 'network' ] );

        $this->assertSame( [], $this->pool( $vlan ) );
    }

    public function testAnUnknownVlanIs404(): void
    {
        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->postJson( '/admin/api/v4/provisioning/vlan/999999/address', [ 'network' => '198.51.100.0/30' ] )
            ->assertStatus( 404 );
    }

    public function testFillingRequiresSuperuser(): void
    {
        $vlan = $this->poolVlan();

        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_CUSTADMIN )
            ->postJson( "/admin/api/v4/provisioning/vlan/{$vlan->id}/address", [ 'network' => '198.51.100.0/30' ] )
            ->assertStatus( 403 );

        $this->assertSame( [], $this->pool( $vlan ) );
    }
}
