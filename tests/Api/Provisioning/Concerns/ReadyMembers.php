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

namespace Tests\Api\Provisioning\Concerns;

use Carbon\CarbonInterface;

use Illuminate\Support\Facades\{
    DB,
    Mail
};
use Illuminate\Testing\TestResponse;

use IXP\Models\{
    Customer,
    PhysicalInterface,
    Router,
    User,
    VirtualInterface,
    VlanInterface
};

use OSS_SNMP\MIBS\Iface;

/**
 * A member which GET member/{cust}/readiness finds ready, made through the API as an ordering
 * system would make it - and the means to take it apart one check at a time.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning\Concerns
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
trait ReadyMembers
{
    use ProvisionsConnections;

    /**
     * A member with a peering and a NOC address, a user who administers it, one connection on
     * switch 1 with a VLAN interface in VLAN 1 with an IPv4 and an IPv6 address and a MAC
     * address, and a switch port which the SNMP poll found up a minute ago at the configured
     * speed.
     *
     * @param  string               $shortname
     * @param  array<string,mixed>  $member      over the defaults of POST member
     *
     * @return Customer
     */
    protected function readyMember( string $shortname, array $member = [] ): Customer
    {
        Mail::fake();

        $id = $this->provisioning( 'POST', 'member', array_merge( [
            'name'              => "Readiness Test {$shortname}",
            'shortname'         => $shortname,
            'abbreviatedName'   => $shortname,
            'type'              => Customer::TYPE_FULL,
            'status'            => Customer::STATUS_NORMAL,
            'datejoin'          => now()->subYear()->format( 'Y-m-d' ),
            'autsys'            => 65553,
            'peeringemail'      => 'peering@example.com',
            'nocemail'          => 'noc@example.com',
        ], $member ) )->assertStatus( 201 )->json( 'member.id' );

        $this->provisioning( 'POST', "member/{$id}/user", [
            'name'                  => 'Readiness Test User',
            'username'              => "{$shortname}-noc",
            'email'                 => "{$shortname}-noc@example.com",
            'privs'                 => User::AUTH_CUSTADMIN,
            'send_welcome_email'    => false,
        ] )->assertStatus( 201 );

        $vi  = $this->createConnection( $id, $this->freePort( 1 ), [
            'vlanid' => 1, 'ipv6enabled' => true, 'ipv6address' => 'auto', 'ipv6hostname' => 'provisioning-test.example.com',
        ] );
        $vli = $this->onlyVlanInterface( $vi );

        $this->provisioning( 'POST', "vlan-interface/{$vli->id}/mac", [ 'mac' => '02:00:5e:0f:f0:' . sprintf( '%02x', $id % 256 ) ] )
            ->assertStatus( 201 );

        $this->snmpState( $this->onlyPhysicalInterface( $vi ) );

        return Customer::findOrFail( $id );
    }

    /**
     * Make all the member's VLAN interfaces route server clients with IRRDB filtering, give it
     * the RIPE IRRDB source, and store its IRRDB data as the IRRDB tasks store it.
     *
     * @param  Customer                 $c
     * @param  CarbonInterface|null     $updated  when the data was last updated, for every kind and protocol; null for never
     * @param  bool                     $stored   whether a prefix and an ASN are stored per protocol
     * @param  CarbonInterface|null     $changed  when the member was created, and it and its VLAN interfaces were last changed - now by default
     *
     * @return void
     */
    protected function filterByIrrdb( Customer $c, ?CarbonInterface $updated = null, bool $stored = true, ?CarbonInterface $changed = null ): void
    {
        $changed ??= now();

        DB::table( 'cust' )->where( 'id', $c->id )->update( [
            'irrdb' => DB::table( 'irrdbconfig' )->where( 'source', 'RIPE' )->value( 'id' ), 'created_at' => $changed, 'updated_at' => $changed,
        ] );

        DB::table( 'vlaninterface' )
            ->whereIn( 'virtualinterfaceid', VirtualInterface::where( 'custid', $c->id )->pluck( 'id' ) )
            ->update( [ 'rsclient' => true, 'irrdbfilter' => true, 'updated_at' => $changed ] );

        if( $updated ) {
            DB::table( 'irrdb_update_logs' )->updateOrInsert( [ 'cust_id' => $c->id ], [
                'prefix_v4' => $updated, 'prefix_v6' => $updated, 'asn_v4' => $updated, 'asn_v6' => $updated,
                'created_at' => $updated, 'updated_at' => $updated,
            ] );
        }

        if( $stored ) {
            foreach( [ 4 => '192.0.2.0/24', 6 => '2001:db8::/32' ] as $p => $prefix ) {
                DB::table( 'irrdb_prefix' )->insert( [ 'customer_id' => $c->id, 'prefix' => $prefix, 'protocol' => $p,
                    'first_seen' => now(), 'last_seen' => now() ] );
                DB::table( 'irrdb_asn' )->insert( [ 'customer_id' => $c->id, 'asn' => $c->autsys, 'protocol' => $p,
                    'first_seen' => now(), 'last_seen' => now() ] );
            }
        }
    }

    /**
     * Record an update of the configuration of every route server, as their update scripts
     * report it through the API.
     *
     * @param  CarbonInterface|null  $at          when it finished; now by default
     * @param  array<string,mixed>   $attributes  over: started a minute before, not paused
     *
     * @return void
     */
    protected function routeServersUpdated( ?CarbonInterface $at = null, array $attributes = [] ): void
    {
        $at ??= now();

        DB::table( 'routers' )->where( 'type', Router::TYPE_ROUTE_SERVER )->update( array_merge( [
            'last_updated'          => $at,
            'last_update_started'   => $at->copy()->subMinute(),
            'pause_updates'         => false,
        ], $attributes ) );
    }

    /**
     * Store the state of a physical interface's switch port as the SNMP poll stores it.
     *
     * @param  PhysicalInterface  $pi
     * @param  array<string,mixed>  $state  over: up, at the interface's speed, polled a minute ago
     *
     * @return void
     */
    protected function snmpState( PhysicalInterface $pi, array $state = [] ): void
    {
        DB::table( 'switchport' )->where( 'id', $pi->switchportid )->update( array_merge( [
            'ifAdminStatus' => Iface::IF_ADMIN_STATUS_UP,
            'ifOperStatus'  => Iface::IF_OPER_STATUS_UP,
            'ifHighSpeed'   => $pi->speed,
            'lastSnmpPoll'  => now()->subMinute()->format( 'Y-m-d H:i:s' ),
        ], $state ) );
    }

    /**
     * The member's only connection.
     *
     * @param  Customer  $c
     *
     * @return VirtualInterface
     */
    protected function onlyConnection( Customer $c ): VirtualInterface
    {
        $vis = VirtualInterface::where( 'custid', $c->id )->get();

        $this->assertCount( 1, $vis );

        return $vis->first();
    }

    /**
     * The connection's only VLAN interface.
     *
     * @param  VirtualInterface  $vi
     *
     * @return VlanInterface
     */
    protected function onlyVlanInterface( VirtualInterface $vi ): VlanInterface
    {
        $vlis = VlanInterface::where( 'virtualinterfaceid', $vi->id )->get();

        $this->assertCount( 1, $vlis );

        return $vlis->first();
    }

    /**
     * GET member/{cust}/readiness.
     *
     * @param  Customer|int  $c
     * @param  string        $key
     *
     * @return TestResponse
     */
    protected function readiness( Customer|int $c, string $key = self::API_KEY_SUPERUSER ): TestResponse
    {
        $id = $c instanceof Customer ? $c->id : $c;

        return $this->provisioning( 'GET', "member/{$id}/readiness", [], $key );
    }

    /**
     * One check of an answer, by its key.
     *
     * @param  TestResponse  $r
     * @param  string        $key
     *
     * @return array<string,mixed>
     */
    protected function checkOf( TestResponse $r, string $key ): array
    {
        $checks = array_values( array_filter( $r->json( 'readiness.checks' ), fn( array $c ) => $c[ 'key' ] === $key ) );

        $this->assertCount( 1, $checks, "the answer has no check {$key}: " . implode( ', ', array_column( $r->json( 'readiness.checks' ), 'key' ) ) );

        return $checks[ 0 ];
    }

    /**
     * The status of every check of an answer, by key.
     *
     * @param  TestResponse  $r
     *
     * @return array<string,string>
     */
    protected function statuses( TestResponse $r ): array
    {
        return array_column( $r->json( 'readiness.checks' ), 'status', 'key' );
    }
}
