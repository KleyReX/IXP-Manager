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

namespace IXP\Support\Provisioning;

use Illuminate\Database\Eloquent\Builder;

use IXP\Models\PatchPanelPort;
use IXP\Models\SwitchPort;

/**
 * Which switch ports an ordering system may give a member.
 *
 * One predicate for GET port/free, the switch port gate of every write which takes a port
 * (ConnectionController::switchPortRejection()) and the `free` of a switch port's
 * representation, so that a port which is offered can be ordered and the other way round. The
 * gate knows the member the port is for, and accepts a port whose patch panel port is allocated
 * to that member as well; GET port/free and `free` know no member, and do not count it free:
 *
 *   - no physical interface;
 *   - on an active switch;
 *   - the port itself active. The SNMP poll leaves a port which disappeared from the device in
 *     the database, and the operator takes such a port out of service by deactivating it -
 *     IXP Manager's own diagnostics call a physical interface on an inactive port an error;
 *   - of an orderable type: unset or peering, or only peering where the installation says so
 *     (ixp_api.provisioning.orderable_port_types). Core, monitor, management, fanout and
 *     reseller ports are never orderable;
 *   - not cabled to somebody else's cross-connect. A port with a patch panel port
 *     (patch_panel_port.switch_port_id) is orderable only while that patch panel port is
 *     allocated to no member and available for use in the web UI's sense
 *     (PatchPanelPort::$AVAILABLE_STATES: available, prewired, awaiting cease, ceased) - or by
 *     the member it is allocated to, whatever its state. An offboarding releases a member's
 *     ports and leaves its cross-connects allocated until somebody ceases them; without this,
 *     the next order would get a port whose cable still leads to the old member's router. A
 *     port without a patch panel port is not affected.
 *
 * The SNMP poll creates every new interface it finds as an active port of type unset - VLAN
 * interfaces and the switch's own uplinks and management ports included, depending on
 * ixp.snmp.allowed_interface_types. An installation which classifies its member ports as
 * peering can therefore restrict ordering to those, and nothing the poll adds is offered
 * before someone has looked at it. The default keeps unset ports orderable, as the web UI does.
 *
 * Not considered: the port's operational or administrative state as the poll last saw it. A
 * free port is commonly shut down until it is handed out, so it says nothing about whether the
 * port can be sold.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class OrderablePorts
{
    /**
     * The types a member port can have, and the default.
     *
     * @var array<int,int>
     */
    public const array MEMBER_TYPES = [ SwitchPort::TYPE_UNSET, SwitchPort::TYPE_PEERING ];

    /**
     * The orderable types as configured: a comma separated list of switch port type numbers,
     * of which only those of a member port count.
     *
     * Nothing configured means the default. A value with nothing usable in it - "peering" for
     * "1", say - means peering only: the setting exists to restrict ordering, so a mistake in
     * it restricts rather than silently falls back to the wider default.
     *
     * @return array<int,int>
     */
    public static function types(): array
    {
        $configured = trim( config( 'ixp_api.provisioning.orderable_port_types' ) );

        if( $configured === '' ) {
            return self::MEMBER_TYPES;
        }

        $types = [];

        foreach( explode( ',', $configured ) as $type ) {
            $type = trim( $type );

            if( ctype_digit( $type ) && in_array( (int)$type, self::MEMBER_TYPES, true ) ) {
                $types[] = (int)$type;
            }
        }

        $types = array_unique( $types );
        sort( $types );

        return $types === [] ? [ SwitchPort::TYPE_PEERING ] : $types;
    }

    /**
     * Restrict a switch port query to the orderable ports.
     *
     * @param  Builder<SwitchPort>  $q
     *
     * @return Builder<SwitchPort>
     */
    public static function restrict( Builder $q ): Builder
    {
        return $q->whereIn( 'switchport.type', self::types() )
            ->where( 'switchport.active', true )
            ->whereDoesntHave( 'physicalInterface' )
            ->whereHas( 'switcher', fn( Builder $s ) => $s->where( 'active', true ) )
            ->whereDoesntHave( 'patchPanelPort', fn( Builder $p ) => $p->where( fn( Builder $p ) => $p
                ->whereNotNull( 'customer_id' )
                ->orWhereNotIn( 'state', PatchPanelPort::$AVAILABLE_STATES )
            ) );
    }

    /**
     * Why a switch port cannot be ordered, or null when it can.
     *
     * A NULL type is not orderable, nor is a NULL `active` - as for the query.
     *
     * @param  SwitchPort  $sp
     * @param  int|null    $custId  the member the port is for, whose own patch panel port does not
     *                              stand in the way; null for no member in particular, as for
     *                              the query
     *
     * @return string|null
     */
    public static function rejection( SwitchPort $sp, ?int $custId = null ): ?string
    {
        if( $sp->physicalInterface ) {
            return "Switch port {$sp->name} is already assigned to another connection.";
        }

        // A switch taken out of service between listing free ports and ordering: the
        // connection would be created but appear in neither the switch configuration nor the
        // grapher, with nothing raising an alarm.
        if( !$sp->switcher || !$sp->switcher->active ) {
            return "Switch port {$sp->name} is on a switch which is not active.";
        }

        if( !$sp->active ) {
            return "Switch port {$sp->name} is not active: it has been taken out of service, or no longer exists "
                . 'on the switch.';
        }

        if( $sp->type === null || !in_array( (int)$sp->type, self::MEMBER_TYPES, true ) ) {
            return "Switch port {$sp->name} is not a member port (type {$sp->type}).";
        }

        if( !in_array( (int)$sp->type, $types = self::types(), true ) ) {
            return "Switch port {$sp->name} has type {$sp->type}, which this installation does not offer for ordering "
                . '(orderable types: ' . implode( ', ', $types ) . ').';
        }

        return self::patchPanelPortRejection( $sp, $custId );
    }

    /**
     * Why the patch panel port a switch port is cabled to stands in the way, or null when it
     * does not - see the class comment.
     *
     * @param  SwitchPort  $sp
     * @param  int|null    $custId
     *
     * @return string|null
     */
    private static function patchPanelPortRejection( SwitchPort $sp, ?int $custId ): ?string
    {
        if( !( $ppp = $sp->patchPanelPort ) ) {
            return null;
        }

        $cabled = "Switch port {$sp->name} is cabled to patch panel port {$ppp->circuitReference()}";

        if( $ppp->customer_id !== null ) {
            return (int)$ppp->customer_id === $custId ? null
                : "{$cabled}, which is allocated to " . ( $custId === null ? 'a member' : 'another member' )
                    . " (state {$ppp->states()}).";
        }

        return $ppp->availableForUse() ? null
            : "{$cabled}, which is not available for use (state {$ppp->states()}).";
    }
}
