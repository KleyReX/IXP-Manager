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

use Illuminate\Database\Eloquent\Builder;

use IXP\Models\{
    PatchPanel,
    PatchPanelPort
};

/**
 * Provisioning API - representation of a patch panel
 *
 * The fields of the web view of a patch panel, with its rack and the rack's facility as ids for
 * GET rack and GET facility, and how many of its ports there are and how many of them are
 * available for use. Codes are numbers, as everywhere in this API: `cable_type`
 * (PatchPanel::$CABLE_TYPES), `connector_type` ($CONNECTOR_TYPES), `colo_pp_type`
 * ($COLO_PP_TYPES), `mounted_at` ($MOUNTED_AT) and `chargeable` (PatchPanelPort::$CHARGEABLES,
 * stored as is: the column's default 0 is none of them).
 *
 * `ports` counts a duplex pair once - in the unit of GET patch-panel-port, which lists only
 * master and simplex ports (PatchPanelPort::scopeMasterPort()) - so its numbers can differ from
 * those of the web list, which counts every port and halves both counts for a panel with
 * duplex ports. PatchPanel::availableForUsePortCount() is not used: it takes two queries per
 * panel and counts a pair twice.
 *
 * Deliberately absent: `location_notes`, free text which is not needed to choose a port.
 *
 * Relations read: cabinet. The counts are read from portCounts(), loaded with withCount() or
 * loadCount().
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning\Presenters
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class PatchPanelPresenter
{
    /**
     * The relations toArray() reads, for eager loading.
     *
     * @var array<int,string>
     */
    public const array RELATIONS = [ 'cabinet' ];

    /**
     * The attributes the port counts are loaded as.
     */
    private const string PORTS           = 'provisioning_ports';
    private const string PORTS_AVAILABLE = 'provisioning_ports_available';

    /**
     * The port counts toArray() reads, for withCount() and loadCount(): the master and simplex
     * ports, and those of them available for use.
     *
     * @return array<string,\Closure>
     */
    public static function portCounts(): array
    {
        return [
            'patchPanelPorts AS ' . self::PORTS           => fn( Builder $q ) => $q->masterPort(),
            'patchPanelPorts AS ' . self::PORTS_AVAILABLE => fn( Builder $q ) => $q->masterPort()
                ->whereIn( 'state', PatchPanelPort::$AVAILABLE_STATES ),
        ];
    }

    /**
     * The patch panel as the provisioning API reports it.
     *
     * @param  PatchPanel  $pp
     *
     * @return array<string,mixed>
     */
    public static function toArray( PatchPanel $pp ): array
    {
        return [
            'id'                => (int)$pp->id,
            'name'              => $pp->name,
            'active'            => (bool)$pp->active,
            'rack'              => self::intOrNull( $pp->cabinet_id ),
            'facility'          => self::intOrNull( $pp->cabinet?->locationid ),
            'colo_reference'    => $pp->colo_reference,
            'cable_type'        => (int)$pp->cable_type,
            'connector_type'    => (int)$pp->connector_type,
            'colo_pp_type'      => (int)$pp->colo_pp_type,
            'port_prefix'       => $pp->port_prefix,
            'chargeable'        => (int)$pp->chargeable,
            'installation_date' => self::date( $pp->installation_date ),
            'u_position'        => self::intOrNull( $pp->u_position ),
            'mounted_at'        => self::intOrNull( $pp->mounted_at ),
            'ports'             => [
                'total'             => (int)$pp->getAttribute( self::PORTS ),
                'available_for_use' => (int)$pp->getAttribute( self::PORTS_AVAILABLE ),
            ],
            'created_at'        => $pp->created_at?->toIso8601String(),
            'updated_at'        => $pp->updated_at?->toIso8601String(),
        ];
    }

    /**
     * A date column as Y-m-d, or null.
     *
     * MySQL without strict mode - IXP Manager's setting - stores a date it cannot parse as
     * 0000-00-00 instead of refusing it; that is no date either.
     *
     * @param  mixed  $value
     *
     * @return string|null
     */
    public static function date( mixed $value ): ?string
    {
        if( is_string( $value ) && str_starts_with( $value, '0000-00-00' ) ) {
            return null;
        }

        return MemberPresenter::date( $value );
    }

    /**
     * @param  mixed  $value
     *
     * @return int|null
     */
    public static function intOrNull( mixed $value ): ?int
    {
        return $value === null ? null : (int)$value;
    }
}
