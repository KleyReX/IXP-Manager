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

use Closure;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

use Mockery\MockInterface;

use OSS_SNMP\MIBS\{
    Iface,
    System
};

use IXP\Models\{
    Switcher,
    SwitchPort
};

use IXP\Support\Provisioning\SnmpHostFactory;

use Tests\TestCase;

/**
 * A switch of a test's own, and SNMP polls of it answered from a script (ScriptedSnmp) - no
 * request ever leaves the test.
 *
 * The switch is made with the query builder, so that a test can give it what the model would
 * not store as it stands (an `active` of NULL). Its ports are the test's own as well; the
 * database is rolled back after every test (RefreshDatabase).
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning\Concerns
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
trait FakesSnmp
{
    /**
     * The test switch's SNMP community, which no answer, log line or log row may show.
     */
    protected const string COMMUNITY = 'c0mmun1ty-Never-Shown-4f2a';

    /**
     * The hosts the factory handed out, oldest first.
     *
     * @var array<int,ScriptedSnmp>
     */
    protected array $snmpHosts = [];

    /**
     * What the hosts answer.
     *
     * @var array<string,mixed>
     */
    protected array $snmpScript = [];

    /**
     * A switch to poll: active, to be polled, with hostname and community.
     *
     * @param  array<string,mixed>  $columns  overrides
     *
     * @return Switcher
     */
    protected function snmpSwitch( array $columns = [] ): Switcher
    {
        $template = Switcher::orderBy( 'id' )->firstOrFail();

        $id = DB::table( 'switch' )->insertGetId( array_merge( [
            'name'              => 'snmp-test-sw',
            'hostname'          => 'snmp-test-sw.example.net',
            'snmppasswd'        => self::COMMUNITY,
            'cabinetid'         => $template->cabinetid,
            'vendorid'          => $template->vendorid,
            'infrastructure'    => $template->infrastructure,
            'active'            => 1,
            'poll'              => 1,
        ], $columns ) );

        return Switcher::findOrFail( $id );
    }

    /**
     * A port of a switch, as an earlier poll would have stored it - or, without an ifIndex, as
     * somebody added it by hand.
     *
     * @param  Switcher             $switch
     * @param  int|null             $ifIndex
     * @param  string               $name
     * @param  array<string,mixed>  $columns  overrides
     *
     * @return SwitchPort
     */
    protected function snmpPort( Switcher $switch, ?int $ifIndex, string $name, array $columns = [] ): SwitchPort
    {
        $id = DB::table( 'switchport' )->insertGetId( array_merge( [
            'switchid'      => $switch->id,
            'ifIndex'       => $ifIndex,
            'name'          => $name,
            'ifName'        => $name,
            'type'          => SwitchPort::TYPE_PEERING,
            'active'        => 1,
            'created_at'    => '2026-01-02 03:04:05',
            'updated_at'    => '2026-01-02 03:04:05',
        ], $columns ) );

        return SwitchPort::findOrFail( $id );
    }

    /**
     * What a switch with these interfaces answers for the IF-MIB and its uptime - everything the
     * poll needs. Other MIBs (MAU, LAG, the SNMP engine) are answered with an error, as by a
     * switch without them.
     *
     * @param  array<int,array<string,mixed>>  $interfaces  by ifIndex: `descr` (ifDescr, the
     *                                                      port's name - null for none), `name`
     *                                                      (ifName, `descr` if left out), `type`
     *                                                      (ifType, ethernetCsmacd if left out)
     *
     * @return array<string,mixed>
     */
    protected static function ifMib( array $interfaces ): array
    {
        $script = array_fill_keys( [
            Iface::OID_IF_INDEX, Iface::OID_IF_TYPE, Iface::OID_IF_DESCRIPTION, Iface::OID_IF_NAME,
            Iface::OID_IF_ALIAS, Iface::OID_IF_HIGH_SPEED, Iface::OID_IF_MTU, Iface::OID_IF_PHYS_ADDRESS,
            Iface::OID_IF_ADMIN_STATUS, Iface::OID_IF_OPER_STATUS, Iface::OID_IF_LAST_CHANGE,
        ], [] );

        foreach( $interfaces as $index => $i ) {
            $script[ Iface::OID_IF_INDEX ][ $index ]        = $index;
            $script[ Iface::OID_IF_TYPE ][ $index ]         = $i[ 'type' ] ?? Iface::IF_TYPE_ETHERNETCSMACD;
            $script[ Iface::OID_IF_HIGH_SPEED ][ $index ]   = 10000;
            $script[ Iface::OID_IF_MTU ][ $index ]          = 9000;
            $script[ Iface::OID_IF_PHYS_ADDRESS ][ $index ] = sprintf( '00:11:22:33:44:%02x', $index % 256 );
            $script[ Iface::OID_IF_ADMIN_STATUS ][ $index ] = Iface::IF_ADMIN_STATUS_UP;
            $script[ Iface::OID_IF_OPER_STATUS ][ $index ]  = Iface::IF_OPER_STATUS_UP;
            $script[ Iface::OID_IF_LAST_CHANGE ][ $index ]  = 0;

            if( ( $i[ 'descr' ] ?? null ) !== null ) {
                $script[ Iface::OID_IF_DESCRIPTION ][ $index ] = $i[ 'descr' ];
            }

            if( ( $name = array_key_exists( 'name', $i ) ? $i[ 'name' ] : ( $i[ 'descr' ] ?? null ) ) !== null ) {
                $script[ Iface::OID_IF_NAME ][ $index ] = $name;
            }
        }

        $script[ System::OID_SYSTEM_UPTIME ] = 360000;

        return $script;
    }

    /**
     * Answer the polls of this test from a script: the factory hands out a new ScriptedSnmp for
     * every poll, with the installation's deadline.
     *
     * @param  array<string,mixed>  $script
     * @param  Closure|null         $prepare  called with each host before it is handed out
     *
     * @return void
     */
    protected function fakeSnmp( array $script, ?Closure $prepare = null ): void
    {
        $this->snmpScript = $script;

        $this->mock( SnmpHostFactory::class, function( MockInterface $m ) use ( $prepare ) {
            $m->allows( 'forSwitch' )->andReturnUsing( function() use ( $prepare ) {
                $host = new ScriptedSnmp( $this->snmpScript, SnmpHostFactory::deadline() );

                if( $prepare ) {
                    $prepare( $host );
                }

                return $this->snmpHosts[] = $host;
            } );
        } );
    }

    /**
     * Fail the test if a host is asked for at all.
     *
     * @return void
     */
    protected function snmpMustNotBeReached(): void
    {
        $this->mock( SnmpHostFactory::class, fn( MockInterface $m ) => $m->shouldNotReceive( 'forSwitch' ) );
    }

    /**
     * POST switch/{switch}/snmp-poll.
     *
     * @param  Switcher             $switch
     * @param  array<string,mixed>  $body
     * @param  string               $key
     *
     * @return TestResponse
     */
    protected function poll( Switcher $switch, array $body = [], string $key = TestCase::API_KEY_SUPERUSER ): TestResponse
    {
        return $this->withHeader( 'X-IXP-Manager-API-Key', $key )
            ->postJson( "/admin/api/v4/provisioning/switch/{$switch->id}/snmp-poll", $body );
    }

    /**
     * A row as it is stored, for comparing before and after.
     *
     * @param  string  $table
     * @param  int     $id
     *
     * @return array<string,mixed>
     */
    protected function storedRow( string $table, int $id ): array
    {
        return (array)DB::table( $table )->where( 'id', $id )->first();
    }
}
