<?php

namespace IXP\Http\Controllers\Api\V4\Provisioning\Concerns;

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

use Illuminate\Http\Request;

use IXP\Models\{
    PhysicalInterface,
    SwitchPort,
    VirtualInterface,
    VlanInterface
};

/**
 * Removing a connection: its physical interfaces, VLAN interfaces, MAC addresses and the
 * virtual interface itself.
 *
 * DELETE connection/{vi} and POST member/{cust}/offboard both take connections away, and a
 * member who is offboarded must lose them exactly as if each had been deleted on its own - the
 * same switch ports, addresses and MACs freed, the same reseller fanout handling. So the
 * teardown exists once, here, for the controllers that extend Interfaces\Common: the physical
 * interfaces go through the inherited, fanout-aware deletePi(), as on the web.
 *
 * deletePi() is not idempotent - it dereferences $pi->switchPort after having set switchportid
 * to null - so a physical interface already detached from its port is deleted directly rather
 * than passed to it.
 *
 * What was removed is returned rather than reported, so that DELETE connection/{vi} keeps its
 * answer and the offboarding can account for every row it took away. Collecting it only reads:
 * the writes, and their order, are the ones DELETE connection/{vi} has always made. The fanout
 * relations in particular are inspected under the very conditions deletePi() tests, just before
 * it acts on them, so it works on the same models it would have loaded itself.
 *
 * Those relations are the other end of a reseller fanout link - rows of another member, which
 * deletePi() writes. They are locked and read under the lock before it runs (lockFanoutLink()),
 * so that it does not overwrite a change another request made to them in the meantime - here,
 * and in DELETE physical-interface/{pi}, which removes one interface with deletePi().
 *
 * @author     KleyReX
 * @category   APIv4
 * @package    IXP\Http\Controllers\Api\V4\Provisioning\Concerns
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
trait TearsDownConnections
{
    /**
     * Provided by Interfaces\Common.
     *
     * @param  Request            $r
     * @param  PhysicalInterface  $pi
     * @param  bool               $setBunleDetails
     *
     * @return void
     */
    abstract protected function deletePi( Request $r, PhysicalInterface $pi, bool $setBunleDetails = false ): void;

    /**
     * Remove a connection and everything hanging off it.
     *
     * Call it inside a transaction. Uses the connection's loaded physicalInterfaces and
     * vlanInterfaces relations if they are loaded, and loads them otherwise - so a caller which
     * presents the connection first and then tears it down removes exactly what it presented.
     *
     * The physical interfaces go through deletePi() without its `related` flag, as the web does
     * unless the operator ticks the box: a reseller's fanout interface linked to one of them is
     * unlinked and its switch port becomes a peering port, but the fanout interface stays on the
     * reseller's connection. The configured MACs (l2address) and the discovered ones
     * (macaddress) are bulk deleted, as on the web; sflow receivers go by the foreign key's ON
     * DELETE CASCADE with the virtual interface. The addresses return to their VLAN's pool - the
     * address records themselves are never deleted.
     *
     * @param  VirtualInterface  $vi
     *
     * @return array{physical_interfaces: int, vlan_interfaces: int, mac_addresses: int, discovered_mac_addresses: int, sflow_receivers: int, ip_addresses: array<int,array{id: int, vlan: int, protocol: int, address: string}>, warnings: array<int,string>}
     */
    protected function tearDownConnection( VirtualInterface $vi ): array
    {
        $request = Request::create( '/', 'POST' );

        $removed = [
            'physical_interfaces'       => 0,
            'vlan_interfaces'           => 0,
            'mac_addresses'             => 0,
            'discovered_mac_addresses'  => 0,
            'sflow_receivers'           => 0,
            'ip_addresses'              => [],
            'warnings'                  => [],
        ];

        foreach( $vi->physicalInterfaces as $pi ) {
            $removed[ 'physical_interfaces' ]++;

            if( $pi->switchportid === null ) {
                // already detached: deletePi() would fail on a null switch port
                $pi->delete();
                continue;
            }

            // gone since the interfaces were read - removed in the web UI, which takes no lock:
            // nothing is left to remove, and the other end of its fanout link is not this
            // request's to write
            if( !( $pi = self::lockFanoutLink( $pi ) ) ) {
                continue;
            }

            if( $warning = self::fanoutConsequence( $vi, $pi ) ) {
                $removed[ 'warnings' ][] = $warning;
            }

            $this->deletePi( $request, $pi, false );
        }

        // the VLAN interfaces before their MACs, as adding a MAC and removing a VLAN interface
        // take them (MacAddressController::store(), VlanInterfaceController::destroy()): in the
        // other order a MAC added to one of them meanwhile would deadlock with the delete of the
        // MACs. The offboarding has locked those of all the member's connections already.
        VlanInterface::where( 'virtualinterfaceid', $vi->id )->orderBy( 'id' )->lockForUpdate()->pluck( 'id' );

        foreach( $vi->vlanInterfaces as $vli ) {
            $removed[ 'vlan_interfaces' ]++;

            foreach( [ 4 => $vli->ipv4address, 6 => $vli->ipv6address ] as $protocol => $ip ) {
                if( $ip ) {
                    $removed[ 'ip_addresses' ][] = [
                        'id'        => (int)$ip->id,
                        'vlan'      => (int)$ip->vlanid,
                        'protocol'  => $protocol,
                        'address'   => (string)$ip->address,
                    ];
                }
            }

            $removed[ 'mac_addresses' ] += $vli->layer2addresses()->delete();
            $vli->delete();
        }

        $removed[ 'discovered_mac_addresses' ] = $vi->macAddresses()->delete();

        // not deleted here: the foreign key takes them with the virtual interface
        $removed[ 'sflow_receivers' ] = $vi->sflowReceivers()->count();

        $vi->delete();

        return $removed;
    }

    /**
     * The physical interface to hand to deletePi(), read afresh under a lock, with the other end
     * of a reseller fanout link locked and read under that lock, and set as the relations
     * deletePi() reads - or null if the interface no longer exists.
     *
     * The other end belongs to another member, and deletePi() writes it: it clears the link of
     * the resold member's peering interface when the reseller's fanout interface goes, and makes
     * the reseller's fanout port a peering port when the resold member's interface goes. Loaded
     * lazily, as deletePi() would load them, those rows are read without a lock - and inside a
     * transaction under REPEATABLE READ, from the snapshot it took at its first read. A change
     * another request committed since - the resold member's interface linked to another fanout
     * port, the fanout interface moved to another port - would not be seen, and the write would
     * undo it or land on the wrong row. Under the lock such a change is either seen, or waits
     * until this transaction is done.
     *
     * The interface itself is read under the lock as well, and with no row there is nothing to
     * hand on: it was removed after the caller read it - in the web UI, which takes no lock, and
     * whose own deletePi() has dealt with the other end. The interface as the caller read it is
     * never handed on instead; its relations would be read from the snapshot, and the other end
     * written from there.
     *
     * Both ends lock in the same order - the resold member's peering interface, then the
     * reseller's fanout interface, then its switch port - so that two requests taking down the
     * two ends at once queue rather than deadlock. On a peering port this interface is the first
     * of them, and its link is taken from the read under its lock; on a fanout port it is the
     * second, and is locked after the peering interface which points to it. Every caller holds
     * the connection's lock already (LagBookkeeping::lockConnection(), or the offboarding's lock
     * on the member's connections), which every write of the connection's physical interfaces
     * takes first.
     *
     * The interface's own switch port is kept as loaded: it decides which of deletePi()'s
     * branches runs, and the locks taken here are those of that branch.
     *
     * @param  PhysicalInterface  $pi  an interface on a switch port, of a connection being torn down - or removed
     *                               on its own by DELETE physical-interface/{pi}
     *
     * @return PhysicalInterface|null  a fresh instance, or null if the interface is gone
     */
    private static function lockFanoutLink( PhysicalInterface $pi ): ?PhysicalInterface
    {
        $port = $pi->switchPort;

        $peering = $port->typeFanout()
            ? PhysicalInterface::where( 'fanout_physical_interface_id', $pi->id )->lockForUpdate()->first() : null;

        if( !( $current = PhysicalInterface::whereKey( $pi->id )->lockForUpdate()->first() ) ) {
            return null;
        }

        $current->setRelation( 'switchPort', $port );

        if( $port->typeFanout() ) {
            $current->setRelation( 'peeringPhysicalInterface', $peering );
        } elseif( $port->typePeering() ) {
            $fanout = $current->fanout_physical_interface_id === null
                ? null : PhysicalInterface::whereKey( $current->fanout_physical_interface_id )->lockForUpdate()->first();

            $fanout?->setRelation( 'switchPort', $fanout->switchportid === null
                ? null : SwitchPort::whereKey( $fanout->switchportid )->lockForUpdate()->first() );

            $current->setRelation( 'fanoutPhysicalInterface', $fanout );
        }

        return $current;
    }

    /**
     * What deletePi() is about to do to a reseller fanout link, in words - or null.
     *
     * The conditions are deletePi()'s own (Interfaces\Common::deletePi()), evaluated on the same
     * model just before it runs, so the relations they load are the ones it then uses. Also for
     * DELETE physical-interface/{pi}, which removes one interface with deletePi().
     *
     * @param  VirtualInterface   $vi
     * @param  PhysicalInterface  $pi
     *
     * @return string|null
     */
    protected static function fanoutConsequence( VirtualInterface $vi, PhysicalInterface $pi ): ?string
    {
        if( $pi->switchPort->typePeering() && ( $fanout = $pi->fanoutPhysicalInterface ) ) {
            return "Physical interface {$pi->id} of connection {$vi->id} was linked to reseller fanout port "
                . ( $fanout->switchPort?->name ?? 'unknown' ) . ' on ' . ( $fanout->switchPort?->switcher?->name ?? 'unknown' )
                . " (physical interface {$fanout->id} of connection " . ( $fanout->virtualinterfaceid ?? 'none' )
                . '). The fanout interface stays on that connection, and its switch port is now a peering port.';
        }

        if( $pi->switchPort->typeFanout() && ( $peering = $pi->peeringPhysicalInterface ) ) {
            return "Fanout port {$pi->switchPort->name} (physical interface {$pi->id} of connection {$vi->id}) carried "
                . "physical interface {$peering->id} of connection " . ( $peering->virtualinterfaceid ?? 'none' )
                . ' of a resold member. That link is gone with the fanout port; the resold member\'s interface stays.';
        }

        return null;
    }
}
