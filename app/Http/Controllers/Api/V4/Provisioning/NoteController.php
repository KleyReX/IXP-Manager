<?php

namespace IXP\Http\Controllers\Api\V4\Provisioning;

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

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

use IXP\Http\Controllers\Api\V4\Controller;

use IXP\Http\Requests\Api\V4\Provisioning\ListNotes;

use IXP\Models\{
    Customer,
    CustomerNote
};

use IXP\Support\Provisioning\Presenters\NotePresenter;

/**
 * Provisioning API - Note Controller
 *
 * Lists and reads the notes staff keep on a member (cust_notes) - the notes tab of the web
 * member overview. `private` notes are shown to superusers only, the others to the member's own
 * users as well; a superuser's key sees both, as a superuser does in the web UI.
 *
 * The web reads one note at a time, through Api\V4\Customer\Note\CustomerNotesController::get(),
 * which adds the rendered HTML; the member overview lists them. Here a note is the explicit field
 * list of NotePresenter - the representation the webhooks send - with the text as the Markdown
 * stored, and nothing rendered: displaying it safely is the caller's part.
 *
 * @see \IXP\Http\Controllers\Api\V4\Customer\Note\CustomerNotesController  the web equivalent
 *
 * @author     KleyReX
 * @category   APIv4
 * @package    IXP\Http\Controllers\Api\V4\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class NoteController extends Controller
{
    /**
     * List a member's notes, newest first, as the web notes tab orders them.
     *
     * `?private=1` lists the private notes only, `?private=0` the others only (ListNotes).
     *
     * @param  ListNotes  $r
     * @param  Customer   $cust
     *
     * @return JsonResponse
     */
    public function index( ListNotes $r, Customer $cust ): JsonResponse
    {
        $private = $r->privateFilter();

        $notes = $cust->customerNotes()
            ->when( $private !== null, fn( Builder $q ) => $private ? $q->privateOnly() : $q->publicOnly() )
            ->orderByDesc( 'created_at' )->orderByDesc( 'id' )
            ->get()
            ->map( fn( CustomerNote $cn ) => NotePresenter::toArray( $cn ) )
            ->values()->all();

        return response()->json( [ 'notes' => $notes ] );
    }

    /**
     * Read a note.
     *
     * @param  CustomerNote  $cn
     *
     * @return JsonResponse
     */
    public function show( CustomerNote $cn ): JsonResponse
    {
        return response()->json( [ 'note' => NotePresenter::toArray( $cn ) ] );
    }
}
