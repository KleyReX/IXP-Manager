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

namespace IXP\Http\Controllers\Api\V4\Provisioning;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

use IXP\Http\Controllers\Api\V4\Controller;

use IXP\Http\Requests\Api\V4\Provisioning\ListPatchPanelPorts;

use IXP\Models\PatchPanelPort;

use IXP\Support\Provisioning\Presenters\PatchPanelPortPresenter;

/**
 * Provisioning API - Patch Panel Port Controller
 *
 * Lists the patch panel ports across panels, a page at a time, filtered by where they are,
 * what they take, their state, the switch port they are cabled to and the member they are
 * allocated to (ListPatchPanelPorts).
 *
 * Only master and simplex ports are listed, as in the web UI's list
 * (PatchPanelPortAggregator::list() without `advanced`): the state of a duplex slave is not
 * maintained, so a slave of a pair in use would be listed as available. The slaves are named
 * in their master's `duplex_slaves`.
 *
 * The aggregator itself is not called: it has no paging, no filter for most of what an
 * ordering system asks, and reads every column - private notes and the LoA code included.
 * A test (PatchPanelTest::testTheListMatchesTheWebList) holds the two to the same answer for
 * the filters they share.
 *
 * Read-only. Ports of inactive panels are listed only with `active=0` or `active=all`.
 *
 * @author     KleyReX
 * @category   APIv4
 * @package    IXP\Http\Controllers\Api\V4\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class PatchPanelPortController extends Controller
{
    /**
     * List patch panel ports, ordered by id so that pages are stable while nothing is created.
     *
     * @param  ListPatchPanelPorts  $r
     *
     * @return JsonResponse
     */
    public function index( ListPatchPanelPorts $r ): JsonResponse
    {
        /**
         * Query-string values arrive as strings, whatever the `integer` rule says. The shape is
         * spelled out because the rules are built by concatenation, which static analysis
         * cannot read.
         *
         * @var array{patch_panel?:int|string|null,state?:int|string|null,available?:bool|int|string|null,switchport?:int|string|null,switch?:int|string|null,member?:int|string|null} $filters
         */
        $filters = $r->validated();
        $limit   = $r->pageLimit();
        $offset  = $r->pageOffset();

        $query = PatchPanelPort::query()
            ->masterPort()
            ->whereHas( 'patchPanel', fn( Builder $q ) => PatchPanelController::filter( $q, $filters )
                ->when( isset( $filters[ 'patch_panel' ] ), fn( Builder $q ) => $q->whereKey( $filters[ 'patch_panel' ] ) )
            )
            ->when( isset( $filters[ 'state' ] ), fn( Builder $q ) => $q->where( 'state', $filters[ 'state' ] ) )
            ->when( isset( $filters[ 'available' ] ), fn( Builder $q ) => $r->boolean( 'available' )
                ? $q->whereIn( 'state', PatchPanelPort::$AVAILABLE_STATES )
                : $q->whereNotIn( 'state', PatchPanelPort::$AVAILABLE_STATES )
            )
            ->when( isset( $filters[ 'switchport' ] ), fn( Builder $q ) => $q->where( 'switch_port_id', $filters[ 'switchport' ] ) )
            ->when( isset( $filters[ 'switch' ] ), fn( Builder $q ) => $q->whereHas( 'switchPort',
                fn( Builder $s ) => $s->where( 'switchid', $filters[ 'switch' ] )
            ) )
            ->when( isset( $filters[ 'member' ] ), fn( Builder $q ) => $q->where( 'customer_id', $filters[ 'member' ] ) );

        $total = ( clone $query )->count();

        $ports = $query->with( PatchPanelPortPresenter::RELATIONS )
            ->orderBy( 'id' )
            ->offset( $offset )
            ->limit( $limit )
            ->get()
            ->map( fn( PatchPanelPort $ppp ) => PatchPanelPortPresenter::toArray( $ppp ) )
            ->values()->all();

        return response()->json( [
            'patch_panel_ports' => $ports,
            'count'             => count( $ports ),
            'total'             => $total,
            'limit'             => $limit,
            'offset'            => $offset,
        ] );
    }
}
