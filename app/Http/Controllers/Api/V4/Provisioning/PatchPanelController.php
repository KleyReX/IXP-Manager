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

use IXP\Http\Requests\Api\V4\Provisioning\ListPatchPanels;

use IXP\Models\PatchPanel;

use IXP\Support\Provisioning\Presenters\PatchPanelPresenter;

/**
 * Provisioning API - Patch Panel Controller
 *
 * Lists and shows the patch panels, so that an ordering system can see where cross-connects
 * can be made - and, with GET patch-panel-port, which ports are free, which are prewired to a
 * switch port and which are allocated to whom.
 *
 * Read-only. Allocating a port, changing its state and the LoA stay in the web UI, as does
 * choosing a port: this only shows what is there. The web equivalents are
 * PatchPanel\PatchPanelController@index and @view.
 *
 * @author     KleyReX
 * @category   APIv4
 * @package    IXP\Http\Controllers\Api\V4\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class PatchPanelController extends Controller
{
    /**
     * List the patch panels, by name as the web list orders them - the active ones unless
     * `active` says otherwise (ListPatchPanels).
     *
     * @param  ListPatchPanels  $r
     *
     * @return JsonResponse
     */
    public function index( ListPatchPanels $r ): JsonResponse
    {
        $panels = self::filter( PatchPanel::query(), $r->validated() )
            ->with( PatchPanelPresenter::RELATIONS )
            ->withCount( PatchPanelPresenter::portCounts() )
            ->orderBy( 'name' )
            ->orderBy( 'id' )
            ->get()
            ->map( fn( PatchPanel $pp ) => PatchPanelPresenter::toArray( $pp ) )
            ->values()->all();

        return response()->json( [ 'patch_panels' => $panels ] );
    }

    /**
     * Show one patch panel, an inactive one too.
     *
     * @param  PatchPanel  $pp
     *
     * @return JsonResponse
     */
    public function show( PatchPanel $pp ): JsonResponse
    {
        $pp->load( PatchPanelPresenter::RELATIONS )->loadCount( PatchPanelPresenter::portCounts() );

        return response()->json( [ 'patch_panel' => PatchPanelPresenter::toArray( $pp ) ] );
    }

    /**
     * Restrict a patch panel query by the filters of GET patch-panel, which GET
     * patch-panel-port applies to the ports' panels.
     *
     * Without `active` only the active panels: an ordering system would otherwise be shown the
     * ports of a panel taken out of service as available.
     *
     * @param  Builder<PatchPanel>   $q
     * @param  array<string,mixed>   $filters  validated by ListPatchPanels
     *
     * @return Builder<PatchPanel>
     */
    public static function filter( Builder $q, array $filters ): Builder
    {
        $active = $filters[ 'active' ] ?? '1';

        return $q->when( $active !== 'all', fn( Builder $q ) => $q->where( 'patch_panel.active', $active === '1' ) )
            ->when( isset( $filters[ 'rack' ] ), fn( Builder $q ) => $q->where( 'patch_panel.cabinet_id', $filters[ 'rack' ] ) )
            ->when( isset( $filters[ 'facility' ] ), fn( Builder $q ) => $q->whereHas( 'cabinet',
                fn( Builder $c ) => $c->where( 'locationid', $filters[ 'facility' ] )
            ) )
            ->when( isset( $filters[ 'cable_type' ] ), fn( Builder $q ) => $q->where( 'patch_panel.cable_type', $filters[ 'cable_type' ] ) )
            ->when( isset( $filters[ 'connector_type' ] ), fn( Builder $q ) => $q->where( 'patch_panel.connector_type', $filters[ 'connector_type' ] ) );
    }
}
