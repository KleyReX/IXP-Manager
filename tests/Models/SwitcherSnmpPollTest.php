<?php
/*
 * Copyright (C) 2009 - 2026 Internet Neutral Exchange Association Company Limited By Guarantee.
 * All Rights Reserved.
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

namespace Tests\Models;

use Illuminate\Support\Facades\Log;

use IXP\Models\Switcher;
use IXP\Models\SwitchPort;

use Mockery;
use OSS_SNMP\MIBS\Iface;
use OSS_SNMP\MIBS\LAG;
use OSS_SNMP\SNMP;

use Tests\TestCase;

/**
 * Test Switcher::snmpPollSwitchPorts() against an SNMP double
 */
class SwitcherSnmpPollTest extends TestCase
{
    private const int NEW_IFINDEX = 9999;

    private Switcher $switch;
    private SwitchPort $existingPort;

    public function setUp(): void
    {
        parent::setUp();

        $this->switch       = Switcher::where( 'name', 'switch1' )->firstOrFail();
        $this->existingPort = $this->switch->switchPorts()->whereNotNull( 'ifIndex' )->orderBy( 'ifIndex' )->firstOrFail();

        $this->assertFalse( $this->switch->switchPorts()->where( 'ifIndex', self::NEW_IFINDEX )->exists() );
    }

    /**
     * Build an SNMP double reporting the existing port and one new port
     */
    private function snmpHost(): SNMP
    {
        $existing = $this->existingPort->ifIndex;
        $new      = self::NEW_IFINDEX;

        $iface = Mockery::mock( Iface::class );
        $iface->allows( [
            'indexes'         => [ $existing, $new ],
            'types'           => [ $existing => Iface::IF_TYPE_ETHERNETCSMACD, $new => Iface::IF_TYPE_ETHERNETCSMACD ],
            'descriptions'    => [ $existing => 'Ethernet1', $new => 'Ethernet99' ],
            'names'           => [ $existing => 'Et1', $new => 'Et99' ],
            'aliases'         => [ $existing => 'Peer A', $new => 'Peer B' ],
            'highSpeeds'      => [ $existing => 10000, $new => 100000 ],
            'mtus'            => [ $existing => 9000, $new => 9000 ],
            'physAddresses'   => [ $existing => '00:11:22:33:44:01', $new => '00:11:22:33:44:63' ],
            'adminStates'     => [ $existing => Iface::IF_ADMIN_STATUS_UP, $new => Iface::IF_ADMIN_STATUS_UP ],
            'operationStates' => [ $existing => Iface::IF_OPER_STATUS_UP, $new => Iface::IF_OPER_STATUS_UP ],
            'lastChanges'     => [ $existing => 1700000000, $new => 1700000000 ],
        ] );

        $lag = Mockery::mock( LAG::class );
        $lag->allows( 'isAggregatePorts' )->andReturn( [] );

        $host = Mockery::mock( SNMP::class );
        $host->allows( 'useIface' )->andReturn( $iface );
        $host->allows( 'useLAG' )->andReturn( $lag );

        return $host;
    }

    /**
     * With nosave, a newly discovered port must be reported but nothing may be written
     */
    public function testPollSwitchPortsWithNoSaveReportsNewPortWithoutWriting(): void
    {
        Log::spy();

        $portCount = SwitchPort::count();
        $before    = $this->existingPort->fresh()->getAttributes();

        $result = [];
        $this->switch->snmpPollSwitchPorts( $this->snmpHost(), true, $result, true );

        $this->assertSame( $portCount, SwitchPort::count() );
        $this->assertSame( $before, $this->existingPort->fresh()->getAttributes() );

        $this->assertSame( 'new', $result[ self::NEW_IFINDEX ][ 'bullet' ] );
        $new = $result[ self::NEW_IFINDEX ][ 'port' ];
        $this->assertInstanceOf( SwitchPort::class, $new );
        $this->assertFalse( $new->exists );
        $this->assertSame( $this->switch->id, $new->switchid );
        $this->assertSame( self::NEW_IFINDEX, $new->ifIndex );
        $this->assertSame( SwitchPort::TYPE_UNSET, $new->type );
        $this->assertSame( 'Ethernet99', $new->name );
        $this->assertSame( 100000, $new->ifHighSpeed );

        $this->assertFalse( $result[ $this->existingPort->ifIndex ][ 'bullet' ] );
        $this->assertSame( 'Ethernet1', $result[ $this->existingPort->ifIndex ][ 'port' ]->name );

        Log::shouldHaveReceived( 'info' )->with( 'Found new port for switch1 with index ' . self::NEW_IFINDEX )->once();
    }

    /**
     * Without nosave, a newly discovered port is created and existing ports are updated
     */
    public function testPollSwitchPortsCreatesNewPort(): void
    {
        $portCount = SwitchPort::count();

        $result = [];
        $this->switch->snmpPollSwitchPorts( $this->snmpHost(), false, $result, false );

        $this->assertSame( $portCount + 1, SwitchPort::count() );

        $new = SwitchPort::where( 'switchid', $this->switch->id )->where( 'ifIndex', self::NEW_IFINDEX )->firstOrFail();
        $this->assertSame( SwitchPort::TYPE_UNSET, $new->type );
        $this->assertTrue( (bool)$new->active );
        $this->assertSame( 'Ethernet99', $new->name );
        $this->assertSame( 100000, $new->ifHighSpeed );

        $this->assertSame( 'new', $result[ self::NEW_IFINDEX ][ 'bullet' ] );
        $this->assertSame( $new->id, $result[ self::NEW_IFINDEX ][ 'port' ]->id );

        $this->assertSame( 'Ethernet1', $this->existingPort->fresh()->name );
    }
}
