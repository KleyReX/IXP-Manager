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

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

use IXP\Models\Customer;
use IXP\Models\IPv4Address;
use IXP\Models\IPv6Address;
use IXP\Models\PhysicalInterface;
use IXP\Models\SwitchPort;
use IXP\Models\VirtualInterface;
use IXP\Models\Vlan;
use IXP\Models\VlanInterface;

use Tests\TestCase;

/**
 * Test creating and removing a member connection.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class ConnectionTest extends TestCase
{
    private const string PREFIX = 'conntest';

    public function setUp(): void
    {
        parent::setUp();
        $this->purge();
    }

    public function tearDown(): void
    {
        $this->purge();
        parent::tearDown();
    }

    /**
     * Remove everything this class creates, honouring the foreign keys.
     */
    private function purge(): void
    {
        $custIds = DB::table( 'cust' )->where( 'shortname', 'like', self::PREFIX . '%' )->pluck( 'id' );

        if( $custIds->isEmpty() ) {
            return;
        }

        $viIds = DB::table( 'virtualinterface' )->whereIn( 'custid', $custIds )->pluck( 'id' );

        if( $viIds->isNotEmpty() ) {
            $vliIds = DB::table( 'vlaninterface' )->whereIn( 'virtualinterfaceid', $viIds )->pluck( 'id' );

            if( $vliIds->isNotEmpty() ) {
                DB::table( 'l2address' )->whereIn( 'vlan_interface_id', $vliIds )->delete();
            }

            // release the switch ports before the physical interfaces disappear
            $spIds = DB::table( 'physicalinterface' )->whereIn( 'virtualinterfaceid', $viIds )
                ->whereNotNull( 'switchportid' )->pluck( 'switchportid' );

            DB::table( 'vlaninterface' )->whereIn( 'virtualinterfaceid', $viIds )->delete();
            DB::table( 'physicalinterface' )->whereIn( 'virtualinterfaceid', $viIds )->delete();
            DB::table( 'macaddress' )->whereIn( 'virtualinterfaceid', $viIds )->delete();
            DB::table( 'virtualinterface' )->whereIn( 'id', $viIds )->delete();

            if( $spIds->isNotEmpty() ) {
                DB::table( 'switchport' )->whereIn( 'id', $spIds )->update( [ 'type' => SwitchPort::TYPE_UNSET ] );
            }
        }

        $details = DB::table( 'cust' )->whereIn( 'id', $custIds )
            ->get( [ 'company_registered_detail_id', 'company_billing_details_id' ] );

        DB::table( 'customer_to_users' )->whereIn( 'customer_id', $custIds )->delete();
        DB::table( 'cust' )->whereIn( 'id', $custIds )->delete();

        if( ( $ids = $details->pluck( 'company_registered_detail_id' )->filter() )->isNotEmpty() ) {
            DB::table( 'company_registration_detail' )->whereIn( 'id', $ids )->delete();
        }

        if( ( $ids = $details->pluck( 'company_billing_details_id' )->filter() )->isNotEmpty() ) {
            DB::table( 'company_billing_detail' )->whereIn( 'id', $ids )->delete();
        }
    }

    private function key(): static
    {
        return $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER );
    }

    /**
     * Today as MySQL sees it - the clock SQL_CUST_CURRENT, and therefore the refusal of a member
     * which has left, uses.
     */
    private function today(): Carbon
    {
        return Carbon::parse( DB::selectOne( 'SELECT CURRENT_DATE() AS d' )->d );
    }

    private function createMember( string $shortname ): Customer
    {
        $this->key()->post( '/admin/api/v4/provisioning/member', [
            'name'              => "Connection Test {$shortname}",
            'shortname'         => $shortname,
            'abbreviatedName'   => $shortname,
            'type'              => Customer::TYPE_FULL,
            'status'            => Customer::STATUS_NORMAL,
            'datejoin'          => '2026-01-01',
            'autsys'            => 65551,
        ] )->assertStatus( 201 );

        return Customer::where( 'shortname', $shortname )->firstOrFail();
    }

    /**
     * A VLAN which has both a free IPv4 and a free IPv6 address, plus a free member port.
     */
    private function vlanWithFreeAddresses(): Vlan
    {
        $vlanId = IPv4Address::whereDoesntHave( 'vlanInterface' )->value( 'vlanid' );
        $vlan   = Vlan::find( $vlanId );

        $this->assertNotNull( $vlan, 'the CI dataset has no VLAN with free addresses' );

        return $vlan;
    }

    private function freeSwitchPort(): SwitchPort
    {
        $sp = SwitchPort::whereIn( 'type', [ SwitchPort::TYPE_UNSET, SwitchPort::TYPE_PEERING ] )
            ->whereDoesntHave( 'physicalInterface' )
            ->whereHas( 'switcher', fn( $q ) => $q->where( 'active', true ) )
            ->first();

        $this->assertNotNull( $sp, 'the CI dataset has no free switch port' );

        return $sp;
    }

    private function payload( Vlan $vlan, SwitchPort $sp, array $overrides = [] ): array
    {
        return array_merge( [
            'vlanid'            => $vlan->id,
            'switch'            => $sp->switchid,
            'switchportid'      => $sp->id,
            'speed'             => 10000,
            'ipv4enabled'       => true,
            'ipv4address'       => 'auto',
            'ipv4hostname'      => 'conntest.example.com',
            'ipv6enabled'       => false,
            'rsclient'          => true,
            'irrdbfilter'       => true,
        ], $overrides );
    }

    public function testCreateConnectionWithAutoAddress(): void
    {
        $cust = $this->createMember( self::PREFIX . 'a' );
        $vlan = $this->vlanWithFreeAddresses();
        $sp   = $this->freeSwitchPort();

        $expected = ( new \IXP\Support\Provisioning\IpAllocator() )->nextFree( $vlan );

        $response = $this->key()->post(
            "/admin/api/v4/provisioning/member/{$cust->id}/connection",
            $this->payload( $vlan, $sp )
        );

        $response->assertStatus( 201 );
        $response->assertJsonPath( 'connection.custid', $cust->id );

        $vi = VirtualInterface::where( 'custid', $cust->id )->first();
        $this->assertNotNull( $vi, 'no virtual interface was created' );

        $pi = PhysicalInterface::where( 'virtualinterfaceid', $vi->id )->first();
        $this->assertNotNull( $pi, 'no physical interface was created' );
        $this->assertSame( $sp->id, (int)$pi->switchportid );
        $this->assertSame( PhysicalInterface::STATUS_CONNECTED, (int)$pi->status );

        $vli = $vi->vlanInterfaces()->first();
        $this->assertNotNull( $vli, 'no vlan interface was created' );
        $this->assertSame( $vlan->id, (int)$vli->vlanid );
        $this->assertSame( $expected->address, $vli->ipv4address->address, '"auto" did not take the next free address' );

        // the switch port must now be marked as a peering port:
        $this->assertSame( SwitchPort::TYPE_PEERING, (int)SwitchPort::find( $sp->id )->type );
    }

    public function testCreateConnectionWithExplicitAddress(): void
    {
        $cust = $this->createMember( self::PREFIX . 'b' );
        $vlan = $this->vlanWithFreeAddresses();
        $sp   = $this->freeSwitchPort();

        $wanted = IPv4Address::where( 'vlanid', $vlan->id )->whereDoesntHave( 'vlanInterface' )
            ->orderByRaw( 'INET_ATON(address) DESC' )->first();

        $this->key()->post(
            "/admin/api/v4/provisioning/member/{$cust->id}/connection",
            $this->payload( $vlan, $sp, [ 'ipv4address' => $wanted->address ] )
        )->assertStatus( 201 );

        $vli = VirtualInterface::where( 'custid', $cust->id )->first()->vlanInterfaces()->first();

        $this->assertSame( $wanted->address, $vli->ipv4address->address );
    }

    /**
     * An explicit address is found in the pool in whatever notation the pool stores it, and is
     * assigned as stored: setIp(), which looks the row up by its text, gets the stored form and
     * adds no second row of the address, rather than calling it "not in the address pool".
     */
    public function testAnExplicitAddressStoredInAnotherNotationIsAssignedAsStored(): void
    {
        $cust = $this->createMember( self::PREFIX . 'nota' );
        $vlan = $this->vlanWithFreeAddresses();
        $sp   = $this->freeSwitchPort();

        $row          = new IPv6Address;
        $row->vlanid  = $vlan->id;
        $row->address = '2001:0db8:0001:0000::0f0f';
        $row->save();

        $before = IPv6Address::where( 'vlanid', $vlan->id )->count();

        $this->key()->post( "/admin/api/v4/provisioning/member/{$cust->id}/connection", $this->payload( $vlan, $sp, [
            'ipv6enabled'   => true,
            'ipv6address'   => '2001:db8:1::f0f',
            'ipv6hostname'  => 'conntest-nota.example.com',
        ] ) )->assertStatus( 201 );

        $vli = VirtualInterface::where( 'custid', $cust->id )->first()->vlanInterfaces()->first();

        $this->assertSame( $row->id, (int)$vli->ipv6addressid );
        $this->assertSame( $before, IPv6Address::where( 'vlanid', $vlan->id )->count(), 'a second row of the address was created' );
    }

    /**
     * An address outside the VLAN's pool must be refused rather than silently created - the
     * inherited setIp() would create it.
     */
    public function testAddressOutsidePoolIsRejected(): void
    {
        $cust = $this->createMember( self::PREFIX . 'c' );
        $vlan = $this->vlanWithFreeAddresses();
        $sp   = $this->freeSwitchPort();

        $this->key()->post(
            "/admin/api/v4/provisioning/member/{$cust->id}/connection",
            $this->payload( $vlan, $sp, [ 'ipv4address' => '203.0.113.251' ] )
        )->assertStatus( 422 );

        $this->assertNull( VirtualInterface::where( 'custid', $cust->id )->first(), 'a rollback did not happen' );
        $this->assertSame( 0, IPv4Address::where( 'address', '203.0.113.251' )->count(), 'a stray address was created' );
    }

    /**
     * A switch port already carrying a connection must not be handed out twice.
     */
    public function testTakenSwitchPortIsRejected(): void
    {
        $cust = $this->createMember( self::PREFIX . 'd' );
        $vlan = $this->vlanWithFreeAddresses();

        $taken = PhysicalInterface::whereNotNull( 'switchportid' )->first();
        $this->assertNotNull( $taken );

        $sp = SwitchPort::find( $taken->switchportid );

        $this->key()->post(
            "/admin/api/v4/provisioning/member/{$cust->id}/connection",
            $this->payload( $vlan, $sp )
        )->assertStatus( 422 );

        $this->assertNull( VirtualInterface::where( 'custid', $cust->id )->first() );
    }

    /**
     * The switch id and the switch port must agree, or a caller could attach a port to a
     * switch it does not belong to.
     */
    public function testMismatchedSwitchAndPortIsRejected(): void
    {
        $cust = $this->createMember( self::PREFIX . 'e' );
        $vlan = $this->vlanWithFreeAddresses();
        $sp   = $this->freeSwitchPort();

        $otherSwitch = DB::table( 'switch' )->where( 'id', '!=', $sp->switchid )->value( 'id' );

        if( !$otherSwitch ) {
            $this->markTestSkipped( 'the CI dataset has only one switch' );
        }

        $this->key()->post(
            "/admin/api/v4/provisioning/member/{$cust->id}/connection",
            $this->payload( $vlan, $sp, [ 'switch' => $otherSwitch ] )
        )->assertStatus( 422 );
    }

    public function testMalformedAddressIsRejectedByValidation(): void
    {
        $cust = $this->createMember( self::PREFIX . 'f' );
        $vlan = $this->vlanWithFreeAddresses();
        $sp   = $this->freeSwitchPort();

        $this->key()->post(
            "/admin/api/v4/provisioning/member/{$cust->id}/connection",
            $this->payload( $vlan, $sp, [ 'ipv4address' => 'nonsense' ] )
        )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'ipv4address' ] );
    }

    /**
     * An enabled address family with no address must be refused.
     *
     * Such a row (ipv4enabled=1, ipv4addressid=NULL) survives into the route server neighbour
     * list and renders as `neighbor  as 65551;` - a parse error which invalidates the generated
     * configuration for the whole VLAN, not merely that peer.
     */
    public function testEnabledFamilyWithoutAddressIsRejected(): void
    {
        $cust = $this->createMember( self::PREFIX . 'i' );
        $vlan = $this->vlanWithFreeAddresses();
        $sp   = $this->freeSwitchPort();

        $payload = $this->payload( $vlan, $sp );
        unset( $payload[ 'ipv4address' ] );

        $this->key()->post( "/admin/api/v4/provisioning/member/{$cust->id}/connection", $payload )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'ipv4address' ] );

        $this->assertNull( VirtualInterface::where( 'custid', $cust->id )->first() );
    }

    /**
     * An IPv6-only connection must work: a member need not take both families.
     */
    public function testIpv6OnlyConnection(): void
    {
        $cust = $this->createMember( self::PREFIX . 'j' );
        $vlan = $this->vlanWithFreeAddresses();
        $sp   = $this->freeSwitchPort();

        if( !\IXP\Models\IPv6Address::where( 'vlanid', $vlan->id )->whereDoesntHave( 'vlanInterface' )->exists() ) {
            $this->markTestSkipped( 'the CI dataset has no free IPv6 address in this VLAN' );
        }

        $this->key()->post( "/admin/api/v4/provisioning/member/{$cust->id}/connection", [
            'vlanid'        => $vlan->id,
            'switch'        => $sp->switchid,
            'switchportid'  => $sp->id,
            'speed'         => 10000,
            'ipv4enabled'   => false,
            'ipv6enabled'   => true,
            'ipv6address'   => 'auto',
            'ipv6hostname'  => 'conntest6.example.com',
            'rsclient'      => true,
        ] )->assertStatus( 201 );

        $vli = VirtualInterface::where( 'custid', $cust->id )->first()->vlanInterfaces()->first();

        $this->assertNotNull( $vli->ipv6address, 'no IPv6 address was allocated' );
        $this->assertNull( $vli->ipv4address, 'an IPv4 address was allocated although the family was disabled' );
    }

    /**
     * Dual stack: both families allocated in one request.
     */
    public function testDualStackConnection(): void
    {
        $cust = $this->createMember( self::PREFIX . 'k' );
        $vlan = $this->vlanWithFreeAddresses();
        $sp   = $this->freeSwitchPort();

        if( !\IXP\Models\IPv6Address::where( 'vlanid', $vlan->id )->whereDoesntHave( 'vlanInterface' )->exists() ) {
            $this->markTestSkipped( 'the CI dataset has no free IPv6 address in this VLAN' );
        }

        $this->key()->post(
            "/admin/api/v4/provisioning/member/{$cust->id}/connection",
            $this->payload( $vlan, $sp, [
                'ipv6enabled'  => true,
                'ipv6address'  => 'auto',
                'ipv6hostname' => 'conntest-ds.example.com',
            ] )
        )->assertStatus( 201 );

        $vli = VirtualInterface::where( 'custid', $cust->id )->first()->vlanInterfaces()->first();

        $this->assertNotNull( $vli->ipv4address );
        $this->assertNotNull( $vli->ipv6address );
        $this->assertSame( $vlan->id, (int)$vli->ipv4address->vlanid );
        $this->assertSame( $vlan->id, (int)$vli->ipv6address->vlanid );
    }

    /**
     * rate_limit, autoneg, the LAG fields and the MTU must actually reach the database. The
     * first two come with the inherited wizard rules, the others with StoreConnection::delta().
     */
    public function testRateLimitAndLagFieldsArePersisted(): void
    {
        $cust = $this->createMember( self::PREFIX . 'l' );
        $vlan = $this->vlanWithFreeAddresses();
        $sp   = $this->freeSwitchPort();

        $this->key()->post(
            "/admin/api/v4/provisioning/member/{$cust->id}/connection",
            $this->payload( $vlan, $sp, [
                'rate_limit'  => 1000,
                'autoneg'     => false,
                'lag_framing' => true,
                'fastlacp'    => true,
                'mtu'         => 9000,
            ] )
        )->assertStatus( 201 );

        $vi = VirtualInterface::where( 'custid', $cust->id )->first();
        $pi = PhysicalInterface::where( 'virtualinterfaceid', $vi->id )->first();

        $this->assertSame( 1000, (int)$pi->rate_limit );
        $this->assertSame( 0, (int)$pi->autoneg );
        $this->assertTrue( (bool)$vi->lag_framing );
        $this->assertSame( 9000, (int)$vi->mtu );

        // setBundleDetails() must have assigned a channel group for a LAG port:
        $this->assertNotNull( $vi->channelgroup, 'no channel group was assigned to a LAG interface' );
    }

    public function testListAndDeleteConnection(): void
    {
        $cust = $this->createMember( self::PREFIX . 'g' );
        $vlan = $this->vlanWithFreeAddresses();
        $sp   = $this->freeSwitchPort();

        $this->key()->post(
            "/admin/api/v4/provisioning/member/{$cust->id}/connection",
            $this->payload( $vlan, $sp )
        )->assertStatus( 201 );

        $this->key()->get( "/admin/api/v4/provisioning/member/{$cust->id}/connection" )
            ->assertStatus( 200 )
            ->assertJsonCount( 1, 'connections' );

        $vi    = VirtualInterface::where( 'custid', $cust->id )->first();
        $ipId  = $vi->vlanInterfaces()->first()->ipv4addressid;

        $this->assertNotNull( $ipId, 'the connection was created without an address' );

        $this->key()->delete( "/admin/api/v4/provisioning/connection/{$vi->id}" )
            ->assertStatus( 200 )
            ->assertJsonPath( 'deleted', true );

        $this->assertNull( VirtualInterface::find( $vi->id ) );
        $this->assertSame( 0, PhysicalInterface::where( 'virtualinterfaceid', $vi->id )->count() );
        $this->assertSame( 0, DB::table( 'vlaninterface' )->where( 'virtualinterfaceid', $vi->id )->count() );

        // The address itself must survive and become free again - it belongs to the VLAN's
        // pool, not to the member, so deleting it would shrink the pool with every offboarding:
        $ip = IPv4Address::find( $ipId );

        $this->assertNotNull( $ip, 'the address record was deleted along with the connection' );
        $this->assertNull( $ip->fresh()->vlanInterface, 'the address did not return to the pool' );
    }

    /**
     * Deleting twice must not blow up: an ordering system retrying an offboarding is the
     * normal case, and the inherited deletePi() is not itself idempotent.
     */
    public function testDeletingAConnectionTwice(): void
    {
        $cust = $this->createMember( self::PREFIX . 'm' );
        $vlan = $this->vlanWithFreeAddresses();
        $sp   = $this->freeSwitchPort();

        $this->key()->post(
            "/admin/api/v4/provisioning/member/{$cust->id}/connection",
            $this->payload( $vlan, $sp )
        )->assertStatus( 201 );

        $vi = VirtualInterface::where( 'custid', $cust->id )->first();

        $this->key()->delete( "/admin/api/v4/provisioning/connection/{$vi->id}" )->assertStatus( 200 );

        // the second attempt addresses something which no longer exists:
        $this->key()->delete( "/admin/api/v4/provisioning/connection/{$vi->id}" )->assertStatus( 404 );
    }

    /**
     * A non-superuser key must be refused.
     *
     * Note this test makes no superuser call first, deliberately: ApiAuthenticate skips the
     * key check entirely when Auth::check() is already true, and that state survives between
     * requests within one test. RequireApiKey forgets any such user before the key is
     * checked, but the test does not lean on that - a superuser call first would make the
     * assertion depend on the very guard it is not here to test.
     */
    public function testConnectionEndpointsRequireSuperuser(): void
    {
        $cust = Customer::firstOrFail();

        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_CUSTADMIN )
            ->post( "/admin/api/v4/provisioning/member/{$cust->id}/connection", [] )
            ->assertStatus( 403 );
    }

    /**
     * Losing a race for the switch port is a conflict, not a server error.
     *
     * switchPortRejection() runs before the transaction, so two orders for the same free port
     * can both pass it, and the unique index on physicalinterface.switchportid refuses the
     * second insert. Two requests cannot be raced from inside one PHP process, so the other
     * order is simulated: the moment this request inserts its physical interface, an existing
     * one is moved onto the same port - the state a concurrent commit would have left.
     */
    public function testLosingTheRaceForASwitchPortIsAConflict(): void
    {
        $cust  = $this->createMember( self::PREFIX . 'n' );
        $vlan  = $this->vlanWithFreeAddresses();
        $sp    = $this->freeSwitchPort();
        $other = PhysicalInterface::whereNotNull( 'switchportid' )->firstOrFail();
        $was   = (int)$other->switchportid;
        $raced = false;

        PhysicalInterface::creating( function( PhysicalInterface $pi ) use ( $other, &$raced ) {
            if( !$raced ) {
                $raced = true;
                DB::table( 'physicalinterface' )->where( 'id', $other->id )
                    ->update( [ 'switchportid' => $pi->switchportid ] );
            }
        } );

        $this->key()->post(
            "/admin/api/v4/provisioning/member/{$cust->id}/connection",
            $this->payload( $vlan, $sp )
        )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', fn( $m ) => str_contains( $m, 'Nothing was created' ) );

        $this->assertTrue( $raced, 'the simulated competing order never ran' );
        $this->assertNull( VirtualInterface::where( 'custid', $cust->id )->first(), 'a rollback did not happen' );
        $this->assertSame(
            $was,
            (int)DB::table( 'physicalinterface' )->where( 'id', $other->id )->value( 'switchportid' ),
            'the transaction was not rolled back as a whole'
        );
    }

    /**
     * Losing a race for an address is a conflict too.
     *
     * The same simulation as above, one step later: just before this request writes its VLAN
     * interface, another one takes the address it was given. The unique index on
     * vlaninterface.ipv4addressid refuses the insert.
     */
    public function testLosingTheRaceForAnAddressIsAConflict(): void
    {
        $cust  = $this->createMember( self::PREFIX . 'o' );
        $vlan  = $this->vlanWithFreeAddresses();
        $sp    = $this->freeSwitchPort();
        $other = VlanInterface::whereNotNull( 'ipv4addressid' )->firstOrFail();
        $was   = (int)$other->ipv4addressid;
        $raced = false;

        VlanInterface::creating( function( VlanInterface $vli ) use ( $other, &$raced ) {
            if( !$raced && $vli->ipv4addressid ) {
                $raced = true;
                DB::table( 'vlaninterface' )->where( 'id', $other->id )
                    ->update( [ 'ipv4addressid' => $vli->ipv4addressid ] );
            }
        } );

        $this->key()->post(
            "/admin/api/v4/provisioning/member/{$cust->id}/connection",
            $this->payload( $vlan, $sp )
        )->assertStatus( 409 );

        $this->assertTrue( $raced, 'the simulated competing order never ran' );
        $this->assertNull( VirtualInterface::where( 'custid', $cust->id )->first(), 'a rollback did not happen' );
        $this->assertSame(
            $was,
            (int)DB::table( 'vlaninterface' )->where( 'id', $other->id )->value( 'ipv4addressid' ),
            'the transaction was not rolled back as a whole'
        );
    }

    /**
     * A hostname which is not a string is a validation error. The inherited wizard rule runs
     * IdnValidate on it, which passes the value to idn_to_ascii() - a TypeError, and a 500 -
     * unless `bail` lets the `string` rule refuse it first.
     */
    public function testANonStringHostnameIsAValidationError(): void
    {
        $cust = $this->createMember( self::PREFIX . 'host' );

        $this->key()->postJson( "/admin/api/v4/provisioning/member/{$cust->id}/connection",
            $this->payload( $this->vlanWithFreeAddresses(), $this->freeSwitchPort(), [ 'ipv4hostname' => [ 'x' ] ] )
        )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'ipv4hostname' ] );
    }

    /**
     * The MTU is validated as on the web's virtual interface form and by PATCH connection/{vi}:
     * 1 to 64000. A connection created with 0 or more could not be changed by any later PATCH,
     * which validates the whole record.
     */
    public function testAnMtuOutsideTheWebRangeIsRejected(): void
    {
        $cust = $this->createMember( self::PREFIX . 'mtu' );

        foreach( [ 0, 64001 ] as $mtu ) {
            $this->key()->postJson( "/admin/api/v4/provisioning/member/{$cust->id}/connection",
                $this->payload( $this->vlanWithFreeAddresses(), $this->freeSwitchPort(), [ 'mtu' => $mtu ] )
            )
                ->assertStatus( 422 )
                ->assertJsonValidationErrors( [ 'mtu' ] );
        }

        $this->assertSame( 0, VirtualInterface::where( 'custid', $cust->id )->count() );

        $id = $this->key()->postJson( "/admin/api/v4/provisioning/member/{$cust->id}/connection",
            $this->payload( $this->vlanWithFreeAddresses(), $this->freeSwitchPort(), [ 'mtu' => 9000 ] )
        )->assertStatus( 201 )->json( 'connection.id' );

        $this->key()->patchJson( "/admin/api/v4/provisioning/connection/{$id}", [ 'description' => 'changed' ] )->assertOk();
    }

    /**
     * The same rule for the connection of an onboarding.
     */
    public function testAnOnboardedConnectionWithAnMtuOutsideTheWebRangeIsRejected(): void
    {
        foreach( [ 0, 64001 ] as $mtu ) {
            $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', [
                'member'     => [
                    'name'              => 'Connection Test mtu',
                    'shortname'         => self::PREFIX . 'onbmtu',
                    'abbreviatedName'   => self::PREFIX . 'onbmtu',
                    'type'              => Customer::TYPE_FULL,
                    'status'            => Customer::STATUS_NORMAL,
                    'datejoin'          => '2026-01-01',
                    'autsys'            => 65551,
                ],
                'connection' => $this->payload( $this->vlanWithFreeAddresses(), $this->freeSwitchPort(), [ 'mtu' => $mtu ] ),
            ] )
                ->assertStatus( 422 )
                ->assertJsonValidationErrors( [ 'connection.mtu' ] );
        }

        $this->assertNull( Customer::where( 'shortname', self::PREFIX . 'onbmtu' )->first() );
    }

    /**
     * A free port on a switch of the other infrastructure than VLAN 1's (CI data: switch 2,
     * infrastructure 2).
     */
    private function portOfTheOtherInfrastructure(): SwitchPort
    {
        $sp = SwitchPort::whereIn( 'type', [ SwitchPort::TYPE_UNSET, SwitchPort::TYPE_PEERING ] )
            ->whereDoesntHave( 'physicalInterface' )
            ->whereHas( 'switcher', fn( $q ) => $q->where( 'active', true )->where( 'infrastructure', '!=', Vlan::findOrFail( 1 )->infrastructureid ) )
            ->firstOrFail();

        return $sp;
    }

    /**
     * A VLAN and a switch port of different infrastructures: a port of one fabric cannot carry
     * a VLAN of another. Both peering LANs often have the same tag, so mixed up ids would give
     * a connection the switch puts into its own VLAN, with an address of the other's.
     */
    public function testAVlanAndAPortOfDifferentInfrastructuresAreRejected(): void
    {
        $cust = $this->createMember( self::PREFIX . 'infra' );
        $sp   = $this->portOfTheOtherInfrastructure();

        $this->key()->postJson( "/admin/api/v4/provisioning/member/{$cust->id}/connection",
            $this->payload( Vlan::findOrFail( 1 ), $sp )
        )
            ->assertStatus( 422 )
            ->assertJsonPath( 'message', "VLAN Peering LAN 1 belongs to infrastructure 1, switch port {$sp->name} to "
                . "infrastructure {$sp->switcher->infrastructure} (switch {$sp->switcher->name}). A connection's VLANs and "
                . 'ports must be on the same infrastructure.' );

        $this->assertSame( 0, VirtualInterface::where( 'custid', $cust->id )->count() );
        $this->assertNull( PhysicalInterface::where( 'switchportid', $sp->id )->first() );
    }

    /**
     * The same for the connection of an onboarding: nothing of the order is created.
     */
    public function testAnOnboardedVlanAndPortOfDifferentInfrastructuresAreRejected(): void
    {
        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', [
            'member'     => [
                'name'              => 'Connection Test infra',
                'shortname'         => self::PREFIX . 'onbinfra',
                'abbreviatedName'   => self::PREFIX . 'onbinfra',
                'type'              => Customer::TYPE_FULL,
                'status'            => Customer::STATUS_NORMAL,
                'datejoin'          => '2026-01-01',
                'autsys'            => 65551,
            ],
            'connection' => $this->payload( Vlan::findOrFail( 1 ), $this->portOfTheOtherInfrastructure() ),
        ] )
            ->assertStatus( 422 )
            ->assertJsonPath( 'message', fn( $m ) => str_contains( $m, 'must be on the same infrastructure' ) );

        $this->assertNull( Customer::where( 'shortname', self::PREFIX . 'onbinfra' )->first() );
    }

    /**
     * An associate, a member which has left and a suspended member get no connection unless the
     * caller says so: the port would be configured on the switch, while the route server
     * configuration leaves such a member out.
     */
    public function testAMemberWhichCannotPeerGetsNoConnectionUnlessAskedFor(): void
    {
        $states = [
            'associate' => [ [ 'type' => Customer::TYPE_ASSOCIATE ], 'is an associate member' ],
            'left'      => [ [ 'dateleave' => $this->today()->subDay()->toDateString() ], 'left on ' . $this->today()->subDay()->toDateString() ],
            'suspended' => [ [ 'status' => Customer::STATUS_SUSPENDED ], 'is suspended' ],
        ];

        foreach( $states as $suffix => [ $state, $why ] ) {
            $cust = $this->createMember( self::PREFIX . $suffix );
            DB::table( 'cust' )->where( 'id', $cust->id )->update( $state );

            $this->key()->postJson( "/admin/api/v4/provisioning/member/{$cust->id}/connection",
                $this->payload( Vlan::findOrFail( 1 ), $this->freeSwitchPort() )
            )
                ->assertStatus( 409 )
                ->assertJsonPath( 'message', "Member {$cust->name} {$why}. Its port would be configured on the switch, but "
                    . 'the route server configuration leaves out associates and members which have left or are suspended. '
                    . 'Nothing was created. Send "ignore_member_state": true to create the connection all the same.' );

            $this->assertSame( 0, VirtualInterface::where( 'custid', $cust->id )->count(), $suffix );

            $this->key()->postJson( "/admin/api/v4/provisioning/member/{$cust->id}/connection",
                $this->payload( Vlan::findOrFail( 1 ), $this->freeSwitchPort(), [ 'ignore_member_state' => true ] )
            )->assertStatus( 201 );
        }
    }

    /**
     * Not refused: a member leaving today, which is still current, and one which joins later -
     * connecting a member before it joins is ordinary.
     */
    public function testAMemberLeavingTodayOrJoiningLaterGetsAConnection(): void
    {
        foreach( [ 'today' => [ 'dateleave' => $this->today()->toDateString() ], 'later' => [ 'datejoin' => $this->today()->addMonth()->toDateString() ] ] as $suffix => $state ) {
            $cust = $this->createMember( self::PREFIX . $suffix );
            DB::table( 'cust' )->where( 'id', $cust->id )->update( $state );

            $this->key()->postJson( "/admin/api/v4/provisioning/member/{$cust->id}/connection",
                $this->payload( Vlan::findOrFail( 1 ), $this->freeSwitchPort() )
            )->assertStatus( 201 );
        }
    }

    /**
     * Left is counted by the database's today, as the exports count it, not by app.timezone's -
     * the two differ for the hours between their midnights where the time zones differ.
     */
    public function testALeaveDateCountsByTheDatabasesToday(): void
    {
        // before any test data, so that its TIMESTAMP columns read back what was written: the
        // local times at +13:00 and -12:00 are 25 hours apart, so one of them is on another day
        $offset = now()->setTimezone( '+13:00' )->format( 'Y-m-d' ) !== now()->format( 'Y-m-d' ) ? '+13:00' : '-12:00';
        DB::statement( "SET time_zone = '{$offset}'" );

        $today = $this->today();

        $this->assertNotSame( now()->toDateString(), $today->toDateString() );

        foreach( [ 'dbtoday' => [ $today, 201 ], 'dbgone' => [ $today->copy()->subDay(), 409 ] ] as $suffix => [ $leave, $status ] ) {
            $cust = $this->createMember( self::PREFIX . $suffix );
            DB::table( 'cust' )->where( 'id', $cust->id )->update( [ 'dateleave' => $leave->toDateString() ] );

            $this->key()->postJson( "/admin/api/v4/provisioning/member/{$cust->id}/connection",
                $this->payload( Vlan::findOrFail( 1 ), $this->freeSwitchPort() )
            )->assertStatus( $status );
        }
    }

    /**
     * An onboarding with a connection for an associate: 409, and nothing of the order exists.
     * Without a connection, or with `ignore_member_state`, the associate is onboarded.
     */
    public function testAnOnboardedAssociateGetsNoConnectionUnlessAskedFor(): void
    {
        $order = fn( string $shortname, ?array $connection ) => array_filter( [
            'member'     => [
                'name'              => "Connection Test {$shortname}",
                'shortname'         => $shortname,
                'abbreviatedName'   => $shortname,
                'type'              => Customer::TYPE_ASSOCIATE,
                'status'            => Customer::STATUS_NORMAL,
                'datejoin'          => '2026-01-01',
            ],
            'connection' => $connection,
        ] );

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding',
            $order( self::PREFIX . 'onbassoc', $this->payload( Vlan::findOrFail( 1 ), $this->freeSwitchPort() ) )
        )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', fn( $m ) => str_contains( $m, 'is an associate member' ) );

        $this->assertNull( Customer::where( 'shortname', self::PREFIX . 'onbassoc' )->first() );

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order( self::PREFIX . 'onbassoc', null ) )
            ->assertStatus( 201 );

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding',
            $order( self::PREFIX . 'onbassoc2', $this->payload( Vlan::findOrFail( 1 ), $this->freeSwitchPort(), [ 'ignore_member_state' => true ] ) )
        )->assertStatus( 201 );
    }

    /**
     * A BGP MD5 secret the route server configuration cannot carry - it writes the secret into
     * a quoted string as it is - or longer than a TCP MD5 key can be, is refused for a new
     * connection and the connection of an onboarding, as for a VLAN interface.
     */
    public function testAnMd5SecretTheRouteServerCannotCarryIsRefused(): void
    {
        $cust = $this->createMember( self::PREFIX . 'md5' );

        foreach( [ 'ab"c', "a\nb", 'a\\b', str_repeat( 'x', 81 ) ] as $secret ) {
            $this->key()->postJson( "/admin/api/v4/provisioning/member/{$cust->id}/connection",
                $this->payload( Vlan::findOrFail( 1 ), $this->freeSwitchPort(), [ 'ipv4bgpmd5secret' => $secret ] )
            )
                ->assertStatus( 422 )
                ->assertJsonValidationErrors( [ 'ipv4bgpmd5secret' ] );

            $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', [
                'member'     => [
                    'name'              => 'Connection Test md5',
                    'shortname'         => self::PREFIX . 'onbmd5',
                    'abbreviatedName'   => self::PREFIX . 'onbmd5',
                    'type'              => Customer::TYPE_FULL,
                    'status'            => Customer::STATUS_NORMAL,
                    'datejoin'          => '2026-01-01',
                    'autsys'            => 65551,
                ],
                'connection' => $this->payload( Vlan::findOrFail( 1 ), $this->freeSwitchPort(), [ 'ipv6bgpmd5secret' => $secret ] ),
            ] )
                ->assertStatus( 422 )
                ->assertJsonValidationErrors( [ 'connection.ipv6bgpmd5secret' ] );
        }

        $this->assertSame( 0, VirtualInterface::where( 'custid', $cust->id )->count() );

        $this->key()->postJson( "/admin/api/v4/provisioning/member/{$cust->id}/connection",
            $this->payload( Vlan::findOrFail( 1 ), $this->freeSwitchPort(), [ 'ipv4bgpmd5secret' => str_repeat( 'S3cr3t!', 4 ) ] )
        )->assertStatus( 201 );
    }
}
