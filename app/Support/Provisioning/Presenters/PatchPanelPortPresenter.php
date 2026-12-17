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

namespace IXP\Support\Provisioning\Presenters;

use IXP\Models\PatchPanelPort;

/**
 * Provisioning API - representation of a patch panel port
 *
 * Two shapes. summary() names the port - its circuit reference (PPP-00012, as on the LoA and in
 * the web UI), its name as the LoA gives it, its panel, its state and the member it is
 * allocated to - and is what GET port/free attaches to a switch port cabled to one. toArray()
 * adds what an ordering system matches a cross-connect by: whether it is available for use,
 * where its panel stands and what it takes, the switch port it is cabled to, its duplex
 * partners, the references of the colocation provider and the ticket, and its dates.
 *
 * Codes are numbers, as everywhere in this API: `state` (PatchPanelPort::$STATES), `chargeable`
 * (PatchPanelPort::isChargeable(), which reads an unknown value as no), `owned_by`
 * ($OWNED_BY, 0 when never set), and the panel's `cable_type` and `connector_type`.
 *
 * A duplex pair is represented by its master: the slave's own state is not maintained - the
 * web UI changes only the master's, so a slave of a pair in use is usually still "available".
 * `duplex_slaves` lists the slaves' ids, and `name` names both fibres.
 *
 * The web UI resets a port by writing '' into its text columns (PatchPanelPort::reset()); an
 * empty reference is reported as null.
 *
 * Deliberately absent: `notes` and `private_notes` - free text, which nothing can choose a
 * port by - `loa_code`, which is what the public LoA verification URL checks, and the port's
 * files. Not even whether they exist is reported.
 *
 * Relations read: SUMMARY_RELATIONS by summary(), RELATIONS by toArray(). Eager load them for
 * lists.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning\Presenters
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class PatchPanelPortPresenter
{
    /**
     * The relations summary() reads. name() names the duplex slave by calling itself on it.
     *
     * @var array<int,string>
     */
    public const array SUMMARY_RELATIONS = [
        'patchPanel',
        'duplexSlavePorts.patchPanel',
        'duplexSlavePorts.duplexSlavePorts',
    ];

    /**
     * The relations toArray() reads.
     *
     * @var array<int,string>
     */
    public const array RELATIONS = [
        'patchPanel.cabinet',
        'duplexSlavePorts.patchPanel',
        'duplexSlavePorts.duplexSlavePorts',
        'switchPort.switcher',
    ];

    /**
     * The patch panel port in short.
     *
     * A port without a panel - patch_panel_id is nullable - is named by its number alone (see
     * nameable()), and its `patch_panel` and `patch_panel_name` are null.
     *
     * @param  PatchPanelPort  $ppp
     *
     * @return array<string,mixed>
     */
    public static function summary( PatchPanelPort $ppp ): array
    {
        return [
            'id'                => (int)$ppp->id,
            'circuit_reference' => $ppp->circuitReference(),
            'name'              => self::nameable( $ppp ) ? $ppp->name() : (string)$ppp->number,
            'number'            => (int)$ppp->number,
            'patch_panel'       => PatchPanelPresenter::intOrNull( $ppp->patch_panel_id ),
            'patch_panel_name'  => $ppp->patchPanel?->name,
            'state'             => (int)$ppp->state,
            'custid'            => PatchPanelPresenter::intOrNull( $ppp->customer_id ),
        ];
    }

    /**
     * The patch panel port as the provisioning API reports it.
     *
     * @param  PatchPanelPort  $ppp
     *
     * @return array<string,mixed>
     */
    public static function toArray( PatchPanelPort $ppp ): array
    {
        $pp = $ppp->patchPanel;
        $sp = $ppp->switchPort;

        return array_merge( self::summary( $ppp ), [
            'available_for_use'     => $ppp->availableForUse(),
            'patch_panel_active'    => $pp ? (bool)$pp->active : null,
            'rack'                  => PatchPanelPresenter::intOrNull( $pp?->cabinet_id ),
            'facility'              => PatchPanelPresenter::intOrNull( $pp?->cabinet?->locationid ),
            'cable_type'            => PatchPanelPresenter::intOrNull( $pp?->cable_type ),
            'connector_type'        => PatchPanelPresenter::intOrNull( $pp?->connector_type ),
            'switchport'            => PatchPanelPresenter::intOrNull( $ppp->switch_port_id ),
            'switchport_name'       => $sp?->name,
            'switch'                => PatchPanelPresenter::intOrNull( $sp?->switchid ),
            'switch_name'           => $sp?->switcher?->name,
            'duplex_slaves'         => $ppp->duplexSlavePorts->map( fn( PatchPanelPort $s ) => (int)$s->id )->values()->all(),
            'internal_use'          => (bool)$ppp->internal_use,
            'chargeable'            => $ppp->isChargeable(),
            'owned_by'              => (int)$ppp->owned_by,
            'description'           => self::text( $ppp->description ),
            'colo_circuit_ref'      => self::text( $ppp->colo_circuit_ref ),
            'colo_billing_ref'      => self::text( $ppp->colo_billing_ref ),
            'ticket_ref'            => self::text( $ppp->ticket_ref ),
            'assigned_at'           => PatchPanelPresenter::date( $ppp->assigned_at ),
            'connected_at'          => PatchPanelPresenter::date( $ppp->connected_at ),
            'cease_requested_at'    => PatchPanelPresenter::date( $ppp->cease_requested_at ),
            'ceased_at'             => PatchPanelPresenter::date( $ppp->ceased_at ),
            'last_state_change'     => PatchPanelPresenter::date( $ppp->last_state_change ),
            'created_at'            => $ppp->created_at?->toIso8601String(),
            'updated_at'            => $ppp->updated_at?->toIso8601String(),
        ] );
    }

    /**
     * Whether PatchPanelPort::name() can name the port.
     *
     * name() reads the port prefix of the port's panel, and names a duplex slave by calling
     * itself on it - so it fails on a port, or a slave, without a panel. Nothing in the schema
     * prevents one, and port/free names the patch panel port of every port it lists: one such
     * row would turn the whole list into a 500.
     *
     * @param  PatchPanelPort  $ppp
     *
     * @return bool
     */
    private static function nameable( PatchPanelPort $ppp ): bool
    {
        return $ppp->patchPanel !== null
            && $ppp->duplexSlavePorts->every( fn( PatchPanelPort $slave ): bool => self::nameable( $slave ) );
    }

    /**
     * A text column, '' as null.
     *
     * @param  string|null  $value
     *
     * @return string|null
     */
    private static function text( ?string $value ): ?string
    {
        return $value === null || $value === '' ? null : $value;
    }
}
