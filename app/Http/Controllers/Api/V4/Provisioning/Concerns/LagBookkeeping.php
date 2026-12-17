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

namespace IXP\Http\Controllers\Api\V4\Provisioning\Concerns;

use IXP\Exceptions\GeneralException;

use IXP\Models\Aggregators\VirtualInterfaceAggregator;

use IXP\Models\{
    PhysicalInterface,
    Switcher,
    SwitchPort,
    VirtualInterface
};

use IXP\Support\Provisioning\ConnectionConflict;

use IXP\Utils\View\Alert\{
    Alert,
    Container as AlertContainer
};

/**
 * Keeping a connection's LAG settings consistent while its physical interfaces change.
 *
 * For the provisioning controllers that extend Interfaces\Common: the work is done by the
 * inherited setBundleDetails() and by VirtualInterfaceAggregator::validateChannelGroup(), as
 * on the web. What this adds is the order and the locking the web lacks:
 *
 *   - The web runs setBundleDetails() before a new physical interface exists (it clears the
 *     LAG settings of an empty connection, and picks a channel group from the old set of
 *     switches), never saves after deletePi() has called it, and validates the channel group
 *     only in the virtual interface edit. settleLag() runs after the change, saves, and
 *     validates.
 *   - A channel group must be unique per switch, and nothing in the schema enforces that.
 *     Two requests for different connections on one switch would pick or check the same
 *     number with plain reads, neither seeing the other's uncommitted write. lockConnection()
 *     serialises them on the switch rows, and requests for the same connection on its row;
 *     the creation of a connection, which has no row yet, takes its switch's (lockSwitches()).
 *
 * @author     KleyReX
 * @category   APIv4
 * @package    IXP\Http\Controllers\Api\V4\Provisioning\Concerns
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
trait LagBookkeeping
{
    /**
     * Provided by Interfaces\Common.
     *
     * @param  VirtualInterface  $vi
     *
     * @return void
     */
    abstract public function setBundleDetails( VirtualInterface $vi ): void;

    /**
     * Lock the switches a change involves, then the connection.
     *
     * Call it first thing in the transaction. Under REPEATABLE READ a transaction's plain
     * reads see a snapshot taken at its first plain read; that snapshot has to postdate the
     * lock, or a channel group committed by the request this one waited for stays invisible.
     * The switches are locked in id order, and always before the connection, so that two
     * requests cannot each hold what the other waits for.
     *
     * Which switches to lock is read before the transaction, and the request this one waited
     * for may have moved a physical interface of the connection to another switch in the
     * meantime. So the switches are read again once the connection is locked - nothing which
     * locks it can change them any more - and a switch not locked is a ConnectionConflict: its
     * channel groups would be checked unprotected, and a check made before the transaction,
     * such as lagSwitchRejection(), decided on what is no longer there. Locking it now, after
     * the connection, would break the order; the caller retries instead.
     *
     * @param  VirtualInterface  $vi
     * @param  array<int,mixed>  $switchIds  read before the transaction - see switchIdsOf()
     *
     * @return void
     *
     * @throws ConnectionConflict
     */
    protected function lockConnection( VirtualInterface $vi, array $switchIds ): void
    {
        $locked = $this->lockSwitches( $switchIds );

        VirtualInterface::whereKey( $vi->id )->lockForUpdate()->value( 'id' );

        if( array_diff( self::switchIdsOf( $vi ), $locked ) ) {
            throw new ConnectionConflict( 'The physical interfaces of connection ' . $vi->id . ' were moved to another '
                . 'switch while this request was waiting for it. Nothing was changed - retry the request.' );
        }
    }

    /**
     * Lock switch rows, in id order.
     *
     * lockConnection() for a connection which exists. A connection being created has no row
     * anybody else could lock yet, so its creation locks only the switch of its port - first
     * thing in the transaction, for the reason lockConnection() gives: the channel group it is
     * assigned is picked with plain reads, which must see what the request it waited for
     * committed.
     *
     * @param  array<int,mixed>  $switchIds
     *
     * @return array<int,int>  the ids locked
     */
    protected function lockSwitches( array $switchIds ): array
    {
        $switchIds = array_values( array_unique( array_map( 'intval', array_filter( $switchIds ) ) ) );

        if( !$switchIds ) {
            return [];
        }

        return Switcher::whereIn( 'id', $switchIds )->orderBy( 'id' )->lockForUpdate()->pluck( 'id' )
            ->map( fn( $id ) => (int)$id )->all();
    }

    /**
     * The switches a connection's physical interfaces are on.
     *
     * @param  VirtualInterface  $vi
     *
     * @return array<int,int>
     */
    protected static function switchIdsOf( VirtualInterface $vi ): array
    {
        return SwitchPort::whereIn( 'id', PhysicalInterface::where( 'virtualinterfaceid', $vi->id )->select( 'switchportid' ) )
            ->distinct()->pluck( 'switchid' )->map( fn( $id ) => (int)$id )->all();
    }

    /**
     * Refuse a port which would make the connection span switches.
     *
     * The web only warns about this (VirtualInterface::sameSwitchForEachPI() in
     * resources/views/interfaces/virtual/add/pi.foil.php). IXP Manager assumes no multi-chassis
     * LAGs - see Common::setBundleDetails() - and the switch configuration export renders all
     * of a LAG's members on every switch which carries one of them, so a LAG across two
     * switches produces configuration naming ports the switch does not have.
     *
     * @param  VirtualInterface        $vi
     * @param  SwitchPort              $target  the port asked for
     * @param  PhysicalInterface|null  $moving  the interface being moved, which does not count
     *
     * @return string|null  an error message, or null when the port keeps the LAG on one switch
     */
    protected static function lagSwitchRejection( VirtualInterface $vi, SwitchPort $target, ?PhysicalInterface $moving = null ): ?string
    {
        $others = SwitchPort::whereIn( 'id', PhysicalInterface::where( 'virtualinterfaceid', $vi->id )
                ->when( $moving, fn( $q ) => $q->where( 'id', '!=', $moving->id ) )
                ->select( 'switchportid' )
            )->distinct()->pluck( 'switchid' );

        if( $others->isEmpty() || ( $others->count() === 1 && (int)$others->first() === (int)$target->switchid ) ) {
            return null;
        }

        return "Switch port {$target->name} is on another switch than the other physical interfaces of this "
            . 'connection. A LAG cannot span switches.';
    }

    /**
     * Bring the connection's LAG settings in line with its physical interfaces, save it, and
     * check its channel group is still unique on its switch.
     *
     * Call it after the physical interfaces have changed, inside the transaction:
     * setBundleDetails() assigns a missing channel group from the switches the interfaces are
     * on now, and a ConnectionConflict rolls everything back.
     *
     * A null channel group is not checked - validateChannelGroup() throws on one, which is how
     * the web edit form fails with a 500 on a legacy connection with several ports, no LAG
     * framing and no channel group. A null cannot clash with anything.
     *
     * A LAG which needs a channel group when none is left in the configured range
     * (ixp_fe.interfaces.channelgroup_start / _end) on its switch is a conflict too:
     * assignChannelGroup() throws a GeneralException for it, which would otherwise be a 500.
     *
     * For a connection being created, the conflict names the switch rather than the connection,
     * whose id belongs to a row the rollback removes, and says that nothing was created.
     *
     * What setBundleDetails() reports goes to AlertContainer, as on the web, together with a
     * warning about a LAG left without a bundle name (bundleNameWarning()); the controllers
     * return it as `warnings` (CollectsAlerts).
     *
     * @param  VirtualInterface  $vi
     * @param  bool              $created  whether the connection is being created
     *
     * @return void
     *
     * @throws ConnectionConflict
     */
    protected function settleLag( VirtualInterface $vi, bool $created = false ): void
    {
        $nothing = $created ? 'Nothing was created.' : 'Nothing was changed.';

        try {
            $this->setBundleDetails( $vi );
        } catch( GeneralException $e ) {
            $switch = $vi->physicalInterfaces()->first()?->switchPort?->switcher?->name ?? 'none';
            $lag    = $created ? "the LAG of the new connection on switch {$switch}" : "the LAG of connection {$vi->id}";

            throw new ConnectionConflict( "No channel group could be assigned to {$lag}: {$e->getMessage()}. {$nothing}" );
        }

        $vi->save();

        if( $vi->channelgroup !== null && $vi->physicalInterfaces()->count() > 0
                && !VirtualInterfaceAggregator::validateChannelGroup( $vi ) ) {
            throw new ConnectionConflict( "Channel group {$vi->channelgroup} is already used by another connection on "
                . "the same switch. {$nothing}" );
        }

        if( $warning = self::bundleNameWarning( $vi ) ) {
            AlertContainer::push( $warning, Alert::WARNING );
        }
    }

    /**
     * What to say about a LAG without a bundle name, if it has none.
     *
     * The switch configuration export names a LAG VirtualInterface::bundleName() - its name and
     * channel group - which is empty when either is. setBundleDetails() fills in the switch
     * vendor's bundle name for a LAG without a name, but warns only when the switch has no
     * vendor at all: a vendor with an empty bundle name leaves the LAG nameless without a word.
     * That case is the one said here; for a switch without a vendor, setBundleDetails() has
     * said it already.
     *
     * @param  VirtualInterface  $vi
     *
     * @return string|null
     */
    protected static function bundleNameWarning( VirtualInterface $vi ): ?string
    {
        if( !$vi->lag_framing || $vi->bundleName() !== '' ) {
            return null;
        }

        // the switch setBundleDetails() takes the vendor from - see there
        $first = $vi->physicalInterfaces()->first();

        if( !$first?->switchPort?->switcher?->vendor ) {
            return null;
        }

        return "Connection {$vi->id} is LAG framed but has no bundle name, so the switch configuration gives its LAG an "
            . "empty name. Set a name with PATCH connection/{$vi->id}, or a bundle name for the vendor of its switch.";
    }
}
