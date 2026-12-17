<?php

namespace Tests\Api\Provisioning\Concerns;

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
    Mail
};
use Illuminate\Testing\TestResponse;

use IXP\Models\{
    Customer,
    PhysicalInterface,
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
