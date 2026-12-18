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

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

use IXP\Models\{
    Customer,
    IPv4Address,
    PhysicalInterface,
    SwitchPort,
    VirtualInterface,
    VlanInterface
};

use Tests\Api\Provisioning\Concerns\{
    ProvisionsConnections,
    RecordsTransactionQueries,
    SecondVlan
};

use Tests\TestCase;

/**
 * The locks the connection writes take, and what they protect.
 *
 * Two requests cannot run at the same time in one test, so the races themselves are not
 * reproduced. What is checked is what closes them: the order of the statements in a request's
 * transaction - the locks before the first plain read, whose snapshot every later plain read
 * sees - and what a request does when the state it finds under its locks is not the state it
 * checked before taking them.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class ConnectionLockingTest extends TestCase
{
    use ProvisionsConnections;
    use RecordsTransactionQueries;
    use SecondVlan;

    /**
     * The lock on the rows of switches, as LagBookkeeping takes it.
     */
    private const string SWITCH_LOCK = '/^select .* from `switch` where `id` in \(.*\) order by `id` asc for update$/';

    /**
     * CI data: switch 1 carries virtual interface 1, a LAG with channel group 1.
     */
    private const int SWITCH = 1;

    /**
     * CI data: virtual interface 1 is a LAG with physical interfaces 1 and 2 on switch 1, and
     * virtual interface 2 a LAG with physical interface 3 alone, on switch 2.
     */
    private const int LAG_TWO_PORTS = 1;
    private const int LAG_ONE_PORT  = 2;
    private const int LAG_ONE_PORT_PI = 3;

    /**
     * The switches of a connection, as LagBookkeeping::switchIdsOf() reads them - and as
     * lagSwitchRejection() does for a port which is not moving.
     */
    private const string SWITCHES_OF = '/^select distinct `switchid` from `switchport` where `id` in \(select `switchportid` '
        . 'from `physicalinterface` where `virtualinterfaceid` = \?\)$/';

    /**
     * The lock on a connection's row, as LagBookkeeping::lockConnection() takes it.
     */
    private const string CONNECTION_LOCK = '/^select .* from `virtualinterface` where `virtualinterface`.`id` = \? limit 1 for update$/';

    /**
     * The lock on a VLAN's row.
     */
    private const string VLAN_LOCK = '/^select .* from `vlan` where `vlan`.`id` = \? limit 1 for update$/';

    /**
     * The lock on a VLAN interface's row.
     */
    private const string VLAN_INTERFACE_LOCK = '/^select .* from `vlaninterface` where `vlaninterface`.`id` = \? limit 1 for update$/';

    /**
     * The switch ports of a connection, as ConnectionController::vlanInfrastructureRejection()
     * reads them.
     */
    private const string PORTS_OF = '/^select \* from `switchport` where `id` in \(select `switchportid` from '
        . '`physicalinterface` where `virtualinterfaceid` = \?\) order by `id` asc$/';

    /**
     * The VLANs of a connection, as ConnectionController::connectionInfrastructureRejection()
     * reads them.
     */
    private const string VLANS_OF = '/^select \* from `vlan` where `id` in \(select `vlanid` from `vlaninterface` '
        . 'where `virtualinterfaceid` = \?\)$/';

    /**
     * lagSwitchRejection() for a port which is moving: the other ports' switches.
     */
    private const string SWITCHES_OF_OTHERS = '/^select distinct `switchid` from `switchport` where `id` in \(select '
        . '`switchportid` from `physicalinterface` where `virtualinterfaceid` = \? and `id` != \?\)$/';

    /**
     * What a new connection is told when no channel group is left on the switch of its port. It
     * names the switch: the connection's id is that of a row the rollback removes.
     */
    private const string NO_CHANNEL_GROUP = 'No channel group could be assigned to the LAG of the new connection on switch '
        . 'switch1: Could not assign a free channel group number. Nothing was created.';

    /**
     * A connection payload with LAG framing, on a free port of switch 1 in VLAN 1.
     *
     * @param  array  $overrides
     *
     * @return array<string,mixed>
     */
    private function lagConnection( array $overrides = [] ): array
    {
        $sp = $this->freePort( self::SWITCH );

        return array_merge( [
            'vlanid'        => 1,
            'switch'        => $sp->switchid,
            'switchportid'  => $sp->id,
            'speed'         => 10000,
            'lag_framing'   => true,
            'ipv4enabled'   => true,
            'ipv4address'   => 'auto',
            'ipv4hostname'  => 'locking-test.example.com',
            'ipv6enabled'   => false,
        ], $overrides );
    }

    /**
     * An onboarding order for a new member with the given connection.
     *
     * @param  string  $shortname
     * @param  array   $connection
     * @param  array   $member  overrides of the member section
     *
     * @return array<string,mixed>
     */
    private function order( string $shortname, array $connection, array $member = [] ): array
    {
        return [
            'member'     => array_merge( [
                'name'              => "Locking Test {$shortname}",
                'shortname'         => $shortname,
                'abbreviatedName'   => $shortname,
                'type'              => Customer::TYPE_FULL,
                'status'            => Customer::STATUS_NORMAL,
                'datejoin'          => '2026-01-01',
                'autsys'            => 65553,
            ], $member ),
            'connection' => $connection,
        ];
    }

    // ---- channel groups ------------------------------------------------------------------------

    /**
     * A new LAG's channel group is picked with plain reads. Unless the switch is locked before
     * the first of them, a request which waited for another order on the same switch picks
     * from a snapshot which does not have that order's channel group - and takes it too.
     */
    public function testCreatingAConnectionLocksItsSwitchBeforeAnythingElse(): void
    {
        $transactions = $this->transactionQueries(
            fn() => $this->provisioning( 'POST', 'member/5/connection', $this->lagConnection() )->assertStatus( 201 )
        );

        $statements = $this->transactionWith( $transactions, '/^insert into `virtualinterface`/' );

        $this->assertMatchesRegularExpression( self::SWITCH_LOCK, $statements[ 0 ],
            "the first statement of the transaction is not the lock on the switch:\n" . implode( "\n", $statements ) );
    }

    /**
     * The same for a connection created by an onboarding: the switch before the member, whose
     * creation already reads and writes.
     */
    public function testAnOnboardingLocksTheSwitchOfItsConnectionBeforeAnythingElse(): void
    {
        $transactions = $this->transactionQueries(
            fn() => $this->provisioning( 'POST', 'onboarding', $this->order( 'locktestonb', $this->lagConnection() ) )
                ->assertStatus( 201 )
        );

        $statements = $this->transactionWith( $transactions, '/^insert into `virtualinterface`/' );

        $this->assertMatchesRegularExpression( self::SWITCH_LOCK, $statements[ 0 ],
            "the first statement of the transaction is not the lock on the switch:\n" . implode( "\n", $statements ) );
    }

    /**
     * The channel group is still assigned, and unique on the switch.
     */
    public function testANewLagGetsAChannelGroupNoOtherConnectionOnTheSwitchUses(): void
    {
        $id = $this->provisioning( 'POST', 'member/5/connection', $this->lagConnection() )
            ->assertStatus( 201 )->json( 'connection.id' );

        $group = VirtualInterface::findOrFail( $id )->channelgroup;

        $this->assertNotNull( $group );
        $this->assertNotSame( 1, (int)$group, 'channel group 1 is virtual interface 1\'s on this switch' );
    }

    /**
     * No channel group left in the configured range: Interfaces\Common::assignChannelGroup()
     * throws, which would be a 500. It is a conflict with the connections which hold them, and
     * nothing is created.
     */
    public function testNoChannelGroupLeftIsAConflict(): void
    {
        config( [ 'ixp_fe.interfaces.channelgroup_start' => 1, 'ixp_fe.interfaces.channelgroup_end' => 2 ] );

        $payload = $this->lagConnection();
        $count   = VirtualInterface::count();

        $this->provisioning( 'POST', 'member/5/connection', $payload )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', self::NO_CHANNEL_GROUP );

        $this->assertSame( $count, VirtualInterface::count() );
        $this->assertNull( SwitchPort::findOrFail( $payload[ 'switchportid' ] )->physicalInterface );
    }

    /**
     * The same in an onboarding: 409, and neither the member nor the connection exists.
     */
    public function testNoChannelGroupLeftIsAConflictInAnOnboarding(): void
    {
        config( [ 'ixp_fe.interfaces.channelgroup_start' => 1, 'ixp_fe.interfaces.channelgroup_end' => 2 ] );

        $count = VirtualInterface::count();

        $this->provisioning( 'POST', 'onboarding', $this->order( 'locktestnogroup', $this->lagConnection() ) )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', self::NO_CHANNEL_GROUP );

        $this->assertSame( $count, VirtualInterface::count() );
        $this->assertNull( Customer::where( 'shortname', 'locktestnogroup' )->first() );
        $this->assertSame( 0, IPv4Address::whereHas( 'vlanInterface.virtualInterface.customer',
            fn( $q ) => $q->where( 'shortname', 'locktestnogroup' ) )->count() );
    }

    // ---- the switches of a connection, under its lock ------------------------------------------

    /**
     * Move a physical interface to another switch - what the request this one waits for did.
     *
     * @param  int  $piId
     * @param  int  $switchId
     *
     * @return void
     */
    private function moveToSwitch( int $piId, int $switchId ): void
    {
        DB::table( 'physicalinterface' )->where( 'id', $piId )->update( [ 'switchportid' => $this->freePort( $switchId )->id ] );
    }

    /**
     * A port for a LAG whose only port is on the same switch - fine when checked. The request
     * this one waited for moved that port to another switch: checked again under the lock, the
     * new port would make the LAG span switches.
     */
    public function testAPortAddedToALagMovedMeanwhileToAnotherSwitchIsAConflict(): void
    {
        $this->interveneBeforeTransaction( self::SWITCHES_OF, 1,
            fn() => $this->moveToSwitch( self::LAG_ONE_PORT_PI, 1 ), $ran );

        $this->provisioning( 'POST', 'connection/' . self::LAG_ONE_PORT . '/physical-interface', [
            'switch' => 2, 'switchportid' => $this->freePort( 2 )->id, 'speed' => 1000,
        ] )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', fn( $m ) => str_contains( $m, 'A LAG cannot span switches. Nothing was created.' ) );

        $this->assertTrue( $ran, 'the simulated competing request never ran' );
        $this->assertSame( 1, PhysicalInterface::where( 'virtualinterfaceid', self::LAG_ONE_PORT )->count() );
    }

    /**
     * The same, the move committed after the switches to lock were read: the switch the LAG
     * is on now is not locked. A conflict too - its channel groups would be checked without
     * the lock.
     */
    public function testAConnectionWhosePortsMovedToASwitchNotLockedIsAConflict(): void
    {
        $this->interveneBeforeTransaction( self::SWITCHES_OF, 2,
            fn() => $this->moveToSwitch( self::LAG_ONE_PORT_PI, 1 ), $ran );

        $this->provisioning( 'POST', 'connection/' . self::LAG_ONE_PORT . '/physical-interface', [
            'switch' => 2, 'switchportid' => $this->freePort( 2 )->id, 'speed' => 1000,
        ] )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', 'The physical interfaces of connection ' . self::LAG_ONE_PORT . ' were moved to '
                . 'another switch while this request was waiting for it. Nothing was changed - retry the request.' );

        $this->assertTrue( $ran, 'the simulated competing request never ran' );
        $this->assertSame( 1, PhysicalInterface::where( 'virtualinterfaceid', self::LAG_ONE_PORT )->count() );
    }

    /**
     * A move within the switch of a LAG, while its other port was moved to another switch.
     */
    public function testAMoveWithinALagWhoseOtherPortMovedMeanwhileIsAConflict(): void
    {
        $this->interveneBeforeTransaction( self::SWITCHES_OF_OTHERS, 1, fn() => $this->moveToSwitch( 2, 2 ), $ran );

        $was = (int)PhysicalInterface::findOrFail( 1 )->switchportid;

        $this->provisioning( 'POST', 'physical-interface/1/move', [ 'switch' => 1, 'switchportid' => $this->freePort( 1 )->id ] )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', fn( $m ) => str_contains( $m, 'A LAG cannot span switches. Nothing was moved.' ) );

        $this->assertTrue( $ran, 'the simulated competing request never ran' );
        $this->assertSame( $was, (int)PhysicalInterface::findOrFail( 1 )->switchportid );
    }

    /**
     * PATCH connection/{vi} locks the switches it read before its transaction; one of the ports
     * has meanwhile moved to another.
     */
    public function testAChangeToAConnectionWhosePortsMovedMeanwhileIsAConflict(): void
    {
        $this->interveneBeforeTransaction( self::SWITCHES_OF, 1, fn() => $this->moveToSwitch( 2, 2 ), $ran );

        $this->provisioning( 'PATCH', 'connection/' . self::LAG_TWO_PORTS, [ 'channelgroup' => 7 ] )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', fn( $m ) => str_contains( $m, 'were moved to another switch while this request was waiting' ) );

        $this->assertTrue( $ran, 'the simulated competing request never ran' );
        $this->assertSame( 1, (int)VirtualInterface::findOrFail( self::LAG_TWO_PORTS )->channelgroup );
    }

    // ---- DELETE connection/{vi} ----------------------------------------------------------------

    /**
     * Removing a connection locks its switches and its row before it reads what to remove.
     */
    public function testRemovingAConnectionLocksItBeforeReadingIt(): void
    {
        $vi = $this->createConnection( 5, $this->freePort( self::SWITCH ) );

        $transactions = $this->transactionQueries(
            fn() => $this->provisioning( 'DELETE', "connection/{$vi->id}" )->assertOk()
        );

        $this->assertLockedBeforeFirstPlainRead(
            $this->transactionWith( $transactions, '/^delete from `virtualinterface`/' ),
            [ self::SWITCH_LOCK, self::CONNECTION_LOCK ]
        );
    }

    /**
     * A port added to the connection by a request this one waited for is removed as the others
     * are - by deletePi(), which here unlinks its reseller fanout port and says so - and not by
     * the foreign key's cascade, after that request had answered 201, without a word.
     */
    public function testAPortAddedWhileTheRemovalWaitedIsRemovedAsTheOthers(): void
    {
        $vi    = $this->createConnection( 5, $this->freePort( self::SWITCH ) );
        $added = null;

        // after the connection's ports were first read - whether it belongs to a core bundle
        $this->interveneBeforeTransaction( '/ from `coreinterfaces` where /', 1, function() use ( $vi, &$added ) {
            $added = PhysicalInterface::create( [
                'switchportid'          => $this->freePort( self::SWITCH )->id,
                'virtualinterfaceid'    => $vi->id,
                'status'                => PhysicalInterface::STATUS_CONNECTED,
                'speed'                 => 10000,
                'duplex'                => 'full',
            ] );

            $added->switchPort->update( [ 'type' => SwitchPort::TYPE_PEERING ] );
            $this->linkFanout( $added );
        }, $ran );

        $response = $this->provisioning( 'DELETE', "connection/{$vi->id}" )->assertOk();

        $this->assertTrue( $ran, 'the simulated competing request never ran' );
        $this->assertNull( PhysicalInterface::find( $added->id ) );
        $this->assertCount( 1, array_filter( $response->json( 'warnings' ),
            fn( $w ) => str_starts_with( $w, "Physical interface {$added->id} of connection {$vi->id} was linked to reseller fanout port" ) ) );
    }

    /**
     * The removal locks the connection's VLAN interfaces before it deletes their MACs: the order
     * of the VLAN interface and MAC writes, which lock an interface and then add or remove its
     * MACs. The other way round, a MAC being added to an interface of the connection at the same
     * moment would hold the interface and wait for the removal's lock on the MACs, while the
     * removal waits for the interface - a deadlock.
     */
    public function testRemovingAConnectionLocksItsVlanInterfacesBeforeTheirMacs(): void
    {
        $vi  = $this->createConnection( 5, $this->freePort( self::SWITCH ) );
        $vli = $vi->vlanInterfaces()->firstOrFail();

        $this->provisioning( 'POST', "vlan-interface/{$vli->id}/mac", [ 'mac' => '02:00:5e:0f:f0:ab' ] )->assertStatus( 201 );

        $statements = $this->transactionWith( $this->transactionQueries(
            fn() => $this->provisioning( 'DELETE', "connection/{$vi->id}" )->assertOk()
        ), '/^delete from `virtualinterface`/' );

        $lock = array_key_first( preg_grep( '/^select .* from `vlaninterface` where .*`virtualinterfaceid` = \?.* for update$/', $statements ) );
        $macs = array_key_first( preg_grep( '/^delete from `l2address` /', $statements ) );

        $this->assertNotNull( $macs, "the MACs were not deleted:\n" . implode( "\n", $statements ) );
        $this->assertNotNull( $lock, "the VLAN interfaces were not locked:\n" . implode( "\n", $statements ) );
        $this->assertLessThan( $macs, $lock, "the MACs were deleted before their VLAN interfaces were locked:\n" . implode( "\n", $statements ) );
    }

    /**
     * A port removed by another request after this one read the connection's ports, and before
     * it locked them - in the web UI, which takes no lock - is not torn down from that read. The
     * other end of its fanout link is another member's port: this request leaves it as it is,
     * rather than making it a peering port on the strength of a link which no longer exists.
     */
    public function testAPortRemovedMeanwhileLeavesTheOtherEndOfItsFanoutLinkAlone(): void
    {
        $vi     = $this->createConnection( 5, $this->freePort( self::SWITCH ) );
        $pi     = $this->onlyPhysicalInterface( $vi );
        $fanout = $this->linkFanout( $pi );
        $port   = $this->row( 'switchport', (int)$fanout->switchportid );
        $base   = DB::transactionLevel();
        $ran    = false;

        // once the removal has read the connection's ports inside its transaction:
        DB::listen( function( QueryExecuted $q ) use ( $pi, $base, &$ran ) {
            if( !$ran && $q->connection->transactionLevel() > $base
                    && preg_match( '/^select \* from `physicalinterface` where `physicalinterface`.`virtualinterfaceid` = \?/', $q->sql ) ) {
                $ran = true;
                DB::table( 'physicalinterface' )->where( 'id', $pi->id )->delete();
            }
        } );

        $response = $this->provisioning( 'DELETE', "connection/{$vi->id}" )->assertOk();

        $this->assertTrue( $ran, 'the simulated competing request never ran' );
        $this->assertNull( VirtualInterface::find( $vi->id ) );
        $this->assertSame( [], $response->json( 'warnings' ) );
        $this->assertEquals( $port, $this->row( 'switchport', (int)$fanout->switchportid ), 'the fanout port was written' );
        $this->assertNotNull( PhysicalInterface::find( $fanout->id ) );
    }

    // ---- the VLAN, before the first plain read ---------------------------------------------------

    /**
     * Creating a connection locks the VLAN after the switch and before the first plain read: a
     * second order in the VLAN then picks its address from a snapshot which has the first one's,
     * instead of picking the same address and failing on the unique index.
     */
    public function testCreatingAConnectionLocksItsVlanBeforeAnyPlainRead(): void
    {
        $transactions = $this->transactionQueries(
            fn() => $this->provisioning( 'POST', 'member/5/connection', $this->lagConnection() )->assertStatus( 201 )
        );

        $statements = $this->transactionWith( $transactions, '/^insert into `virtualinterface`/' );

        $this->assertLockedBeforeFirstPlainRead( $statements, [ self::SWITCH_LOCK, self::VLAN_LOCK ] );
        $this->assertLessThan( array_key_first( preg_grep( self::VLAN_LOCK, $statements ) ),
            array_key_first( preg_grep( self::SWITCH_LOCK, $statements ) ), 'the VLAN was locked before the switch' );
    }

    /**
     * The same for the connection of an onboarding.
     */
    public function testAnOnboardingLocksTheVlanOfItsConnectionBeforeAnyPlainRead(): void
    {
        $transactions = $this->transactionQueries(
            fn() => $this->provisioning( 'POST', 'onboarding', $this->order( 'locktestvlan', $this->lagConnection() ) )
                ->assertStatus( 201 )
        );

        $this->assertLockedBeforeFirstPlainRead(
            $this->transactionWith( $transactions, '/^insert into `virtualinterface`/' ),
            [ self::SWITCH_LOCK, self::VLAN_LOCK ]
        );
    }

    /**
     * Adding a VLAN interface locks the connection and the VLAN before the first plain read -
     * the check for another interface in the VLAN is one, and would otherwise run before the
     * VLAN's lock.
     */
    public function testAddingAVlanInterfaceLocksTheVlanBeforeAnyPlainRead(): void
    {
        $vi = $this->createConnection( 5, $this->freePort( self::SWITCH ) );

        $this->moveVlan2BesideVlan1();

        $transactions = $this->transactionQueries(
            fn() => $this->provisioning( 'POST', "connection/{$vi->id}/vlan-interface", [
                'vlanid'        => 2,
                'ipv4enabled'   => true,
                'ipv4address'   => 'auto',
                'ipv4hostname'  => 'locking-test.example.com',
                'ipv6enabled'   => false,
            ] )->assertStatus( 201 )
        );

        $this->assertLockedBeforeFirstPlainRead(
            $this->transactionWith( $transactions, '/^insert into `vlaninterface`/' ),
            [ self::CONNECTION_LOCK, self::VLAN_LOCK ]
        );
    }

    /**
     * Changing a VLAN interface - in its VLAN, and moving it to another - locks the connection,
     * the interface and the VLAN before the first plain read. Were the VLAN read plainly before
     * a move locks it, the check for a MAC already in the target VLAN could miss one committed
     * while the move waits.
     */
    public function testChangingAVlanInterfaceLocksTheVlanBeforeAnyPlainRead(): void
    {
        $vi  = $this->createConnection( 5, $this->freePort( self::SWITCH ) );
        $vli = $vi->vlanInterfaces()->firstOrFail();

        $this->moveVlan2BesideVlan1();

        foreach( [ [ 'ipv4hostname' => 'renamed.example.com' ], [ 'vlanid' => 2, 'ipv4address' => 'auto' ] ] as $change ) {
            $transactions = $this->transactionQueries(
                fn() => $this->provisioning( 'PATCH', "vlan-interface/{$vli->id}", $change )->assertOk()
            );

            $this->assertLockedBeforeFirstPlainRead(
                $this->transactionWith( $transactions, '/^update `vlaninterface`/' ),
                [ self::CONNECTION_LOCK, self::VLAN_INTERFACE_LOCK, self::VLAN_LOCK ]
            );
        }

        $this->assertSame( 2, (int)$vli->fresh()->vlanid );
    }

    // ---- the infrastructure of a VLAN interface, under the connection's lock --------------------

    /**
     * A connection without a port - the web can leave one so - in VLAN 1, on infrastructure 1.
     *
     * @return VirtualInterface
     */
    private function connectionWithoutPort(): VirtualInterface
    {
        $vi = $this->createConnection( 5, $this->freePort( self::SWITCH ) );

        DB::table( 'physicalinterface' )->where( 'virtualinterfaceid', $vi->id )->delete();

        return $vi;
    }

    /**
     * Give a connection a port on switch 1, infrastructure 1 - what the request this one waits
     * for did.
     *
     * @param  VirtualInterface  $vi
     *
     * @return void
     */
    private function addPortOnSwitch1( VirtualInterface $vi ): void
    {
        PhysicalInterface::create( [
            'switchportid'          => $this->freePort( self::SWITCH )->id,
            'virtualinterfaceid'    => $vi->id,
            'status'                => PhysicalInterface::STATUS_CONNECTED,
            'speed'                 => 10000,
            'duplex'                => 'full',
        ] );
    }

    /**
     * A VLAN interface in VLAN 2, infrastructure 2, for a connection without a port: nothing to
     * refuse when checked. The request this one waited for gave the connection a port on
     * infrastructure 1 - checked again under the lock, the VLAN does not fit it.
     */
    public function testAVlanInterfaceForAConnectionGivenAPortMeanwhileIsAConflict(): void
    {
        $vi = $this->connectionWithoutPort();

        $this->interveneBeforeTransaction( self::PORTS_OF, 1, fn() => $this->addPortOnSwitch1( $vi ), $ran );

        $this->provisioning( 'POST', "connection/{$vi->id}/vlan-interface", [
            'vlanid'        => 2,
            'ipv4enabled'   => true,
            'ipv4address'   => 'auto',
            'ipv4hostname'  => 'locking-test.example.com',
            'ipv6enabled'   => false,
        ] )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', fn( $m ) => str_starts_with( $m, "Another request changed the physical interfaces of "
                . "connection {$vi->id} while this one was being processed. VLAN Peering LAN 2 belongs to infrastructure 2" ) );

        $this->assertTrue( $ran, 'the simulated competing request never ran' );
        $this->assertSame( [ 1 ], $vi->vlanInterfaces()->pluck( 'vlanid' )->map( fn( $id ) => (int)$id )->all() );
    }

    /**
     * The same for a VLAN interface moved to VLAN 2.
     */
    public function testAMoveToAVlanWhichNoLongerFitsTheConnectionsPortsIsAConflict(): void
    {
        $vi  = $this->connectionWithoutPort();
        $vli = $vi->vlanInterfaces()->firstOrFail();

        $this->interveneBeforeTransaction( self::PORTS_OF, 1, fn() => $this->addPortOnSwitch1( $vi ), $ran );

        $this->provisioning( 'PATCH', "vlan-interface/{$vli->id}", [ 'vlanid' => 2, 'ipv4address' => 'auto' ] )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', fn( $m ) => str_contains( $m, 'VLAN Peering LAN 2 belongs to infrastructure 2' ) );

        $this->assertTrue( $ran, 'the simulated competing request never ran' );
        $this->assertSame( 1, (int)$vli->fresh()->vlanid );
    }

    /**
     * Give a connection a VLAN interface - what the request this one waits for did.
     *
     * @param  VirtualInterface  $vi
     * @param  int               $vlanId
     *
     * @return void
     */
    private function addVlanInterfaceIn( VirtualInterface $vi, int $vlanId ): void
    {
        VlanInterface::create( [ 'virtualinterfaceid' => $vi->id, 'vlanid' => $vlanId ] );
    }

    /**
     * The other way round: a port on switch 1 for a connection without a port and without a
     * VLAN interface - nothing to refuse when checked. The request this one waited for gave the
     * connection a VLAN interface in VLAN 2, infrastructure 2.
     */
    public function testAPortForAConnectionGivenAVlanMeanwhileIsAConflict(): void
    {
        $vi = $this->connectionWithoutPort();

        DB::table( 'vlaninterface' )->where( 'virtualinterfaceid', $vi->id )->delete();

        $this->interveneBeforeTransaction( self::VLANS_OF, 1, fn() => $this->addVlanInterfaceIn( $vi, 2 ), $ran );

        $this->provisioning( 'POST', "connection/{$vi->id}/physical-interface", [
            'switch' => self::SWITCH, 'switchportid' => $this->freePort( self::SWITCH )->id, 'speed' => 10000,
        ] )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', fn( $m ) => str_starts_with( $m, 'VLAN Peering LAN 2 belongs to infrastructure 2' )
                && str_ends_with( $m, 'Nothing was created.' ) );

        $this->assertTrue( $ran, 'the simulated competing request never ran' );
        $this->assertSame( 0, PhysicalInterface::where( 'virtualinterfaceid', $vi->id )->count() );
    }

    /**
     * A move of a connection's port to switch 2, infrastructure 2, while the connection had no
     * VLAN interface. The request this one waited for gave it one in VLAN 1, infrastructure 1 -
     * which fitted the port where it was.
     */
    public function testAMoveOfAPortWhoseConnectionWasGivenAVlanMeanwhileIsAConflict(): void
    {
        $vi = $this->createConnection( 5, $this->freePort( self::SWITCH ) );
        $pi = $this->onlyPhysicalInterface( $vi );

        DB::table( 'vlaninterface' )->where( 'virtualinterfaceid', $vi->id )->delete();

        $this->interveneBeforeTransaction( self::VLANS_OF, 1, fn() => $this->addVlanInterfaceIn( $vi, 1 ), $ran );

        $this->provisioning( 'POST', "physical-interface/{$pi->id}/move", [ 'switch' => 2, 'switchportid' => $this->freePort( 2 )->id ] )
            ->assertStatus( 409 )
            ->assertJsonPath( 'message', fn( $m ) => str_starts_with( $m, 'VLAN Peering LAN 1 belongs to infrastructure 1' )
                && str_ends_with( $m, 'Nothing was moved.' ) );

        $this->assertTrue( $ran, 'the simulated competing request never ran' );
        $this->assertSame( (int)$pi->switchportid, (int)$pi->fresh()->switchportid );
    }
}
