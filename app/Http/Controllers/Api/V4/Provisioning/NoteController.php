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
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

use IXP\Events\Customer\Note\{
    Changed     as CustomerNoteChangedEvent,
    Created     as CustomerNoteCreatedEvent,
    Deleted     as CustomerNoteDeletedEvent,
    Edited      as CustomerNoteUpdatedEvent
};

use IXP\Http\Controllers\Api\V4\Controller;

use IXP\Http\Requests\Api\V4\Provisioning\{
    ListNotes,
    StoreNote,
    UpdateNote
};

use IXP\Models\{
    Customer,
    CustomerNote,
    User
};

use IXP\Support\Provisioning\Presenters\NotePresenter;
use IXP\Support\Provisioning\SideEffect;

/**
 * Provisioning API - Note Controller
 *
 * Lists, creates, reads, changes and deletes the notes staff keep on a member (cust_notes) -
 * the notes tab of the web member overview. `private` notes are shown to superusers only, the
 * others to the member's own users as well; a superuser's key sees both, as a superuser does in
 * the web UI.
 *
 * The web reads one note at a time, through Api\V4\Customer\Note\CustomerNotesController::get(),
 * which adds the rendered HTML; the member overview lists them. Here a note is the explicit field
 * list of NotePresenter - the representation the webhooks send - with the text as the Markdown
 * stored, and nothing rendered: displaying it safely is the caller's part.
 *
 * The writes mirror CustomerNotesController's create(), update() and delete() rather than calling
 * them. The model, its scopes, the Created / Edited / Deleted events with their email listener
 * (EmailOnChange) and NotePresenter are IXP Manager's own and used as they are; what the web
 * controller writes is reproduced, and NoteParityTest compares the rows and events both entry
 * points produce. Where the web path is unsafe for a machine caller, this one differs on purpose:
 *
 *   - Title and text are validated (StoreNote); the web checks them only in the browser.
 *   - Title and text the columns cannot store - an emoji, for a cust_notes in the v5 schema's
 *     utf8mb3 - are refused with 422 before anything is written (RefusesUnstorableText). The
 *     web's dialog fails on them with MySQL and stores `?` for them with MariaDB.
 *   - A PATCH changes only the fields it sends. The web update always writes title, text and
 *     visibility, and turns a missing `public` into a private note.
 *   - The visibility is `private`, as the column and the representation name it, not the web
 *     form's `public`. Left out at creation, a note is private, as in the web UI.
 *   - The key owner's read marker (prefs.notes.last_read) is left alone. The web sets it on
 *     every create and update, because the user has just seen the member's notes tab; a
 *     machine caller has not, and setting it would hide other people's new notes from that
 *     user.
 *   - A change and a delete run in one transaction under a row lock on the note, so that two
 *     requests through this API queue: the second of two deletes, or a change after a delete,
 *     is a 404.
 *   - The events fire once the change has been committed, through SideEffect. Their listener
 *     mails superusers synchronously; a mail which fails is logged and reported in `warnings`,
 *     and the 2xx for the change stands - a 500 would have the caller retry a POST which then
 *     creates the note twice.
 *
 * As in the web UI, Edited fires only when the title or the text changed: a change of the
 * visibility alone sends no email - the webhooks report it all the same. Who made a change is
 * recorded as in the web UI: the events name the key's owner, and so does the entry the model's
 * Observable trait writes into the `log` table.
 *
 * @see \IXP\Http\Controllers\Api\V4\Customer\Note\CustomerNotesController  the web equivalent
 * @see \IXP\Listeners\Customer\Note\EmailOnChange                         the listener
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

    /**
     * Create a note for a member.
     *
     * Mirrors CustomerNotesController::create(): the columns, private unless asked otherwise,
     * and Created with the key's owner as the author. The single save runs in a transaction so
     * that the note, its entry in the `log` table and the webhook it is recorded for are written
     * together or not at all.
     *
     * The answer is read back from the database, so that it shows what was stored.
     *
     * @param  StoreNote  $r
     * @param  Customer   $cust
     *
     * @return JsonResponse
     */
    public function store( StoreNote $r, Customer $cust ): JsonResponse
    {
        $cn = DB::transaction( function() use ( $r, $cust ): CustomerNote {
            $cn = new CustomerNote;
            $cn->forceFill( array_merge( [ 'private' => 1 ], $r->noteAttributes() ) );
            $cn->customer_id = $cust->id;
            $cn->save();

            return $cn;
        } );

        $cn->refresh();

        Log::notice( "Provisioning API: created note {$cn->id} for " . config( 'ixp_fe.lang.customer.one' )
            . " {$cust->name} (id {$cust->id}) as " . self::actor()->username );

        $warnings = self::announce( new CustomerNoteCreatedEvent( null, $cn, self::actor() ), 'created' );

        return response()->json( [
            'note'      => NotePresenter::toArray( $cn ),
            'warnings'  => $warnings,
        ], 201 );
    }

    /**
     * Change a note's title, text or visibility.
     *
     * Mirrors CustomerNotesController::update() for the fields sent. Edited fires, as there,
     * when the title or the text changed. A PATCH which matches what is stored writes nothing,
     * notifies nobody and answers an empty `changed`.
     *
     * @param  UpdateNote    $r
     * @param  CustomerNote  $cn
     *
     * @return JsonResponse
     */
    public function update( UpdateNote $r, CustomerNote $cn ): JsonResponse
    {
        [ $old, $cn, $changed ] = DB::transaction( function() use ( $r, $cn ): array {
            // a fresh read under the lock: the bound model was read before the transaction
            $cn  = CustomerNote::whereKey( $cn->id )->lockForUpdate()->firstOrFail();
            $old = clone $cn;

            $cn->forceFill( $r->noteAttributes() )->save();

            return [ $old, $cn, array_values( array_diff( array_keys( $cn->getChanges() ), [ 'updated_at' ] ) ) ];
        } );

        $cn->refresh();
        $warnings = [];

        if( $changed ) {
            Log::notice( "Provisioning API: changed note {$cn->id} of " . config( 'ixp_fe.lang.customer.one' )
                . " id {$cn->customer_id}: " . implode( ', ', $changed ) . ' as ' . self::actor()->username );
        }

        if( array_intersect( $changed, [ 'title', 'note' ] ) ) {
            $warnings = self::announce( new CustomerNoteUpdatedEvent( $old, $cn, self::actor() ), 'changed' );
        }

        return response()->json( [
            'note'      => NotePresenter::toArray( $cn ),
            'changed'   => $changed,
            'warnings'  => $warnings,
        ] );
    }

    /**
     * Delete a note.
     *
     * Mirrors CustomerNotesController::delete(), Deleted with the note as it was. The note's
     * text stays in the `log` table, as after a deletion in the web UI.
     *
     * @param  CustomerNote  $cn
     *
     * @return JsonResponse
     */
    public function destroy( CustomerNote $cn ): JsonResponse
    {
        $cn = DB::transaction( function() use ( $cn ): CustomerNote {
            $cn = CustomerNote::whereKey( $cn->id )->lockForUpdate()->firstOrFail();
            $cn->delete();

            return $cn;
        } );

        Log::notice( "Provisioning API: deleted note {$cn->id} of " . config( 'ixp_fe.lang.customer.one' )
            . " id {$cn->customer_id} as " . self::actor()->username );

        $warnings = self::announce( new CustomerNoteDeletedEvent( null, $cn, self::actor() ), 'deleted' );

        return response()->json( [ 'deleted' => true, 'warnings' => $warnings ] );
    }

    /**
     * Fire a note event once the change it reports has been committed.
     *
     * @param  CustomerNoteChangedEvent  $event
     * @param  string                    $done   what happened to the note, for the warning
     *
     * @return array<int,string>  the warnings for the answer: one if the notification failed
     */
    private static function announce( CustomerNoteChangedEvent $event, string $done ): array
    {
        $cn = $event->eitherNote();

        if( SideEffect::event( 'notifying that note ' . $cn->id . ' of ' . config( 'ixp_fe.lang.customer.one' )
                . " id {$cn->customer_id} was {$done}", $event ) ) {
            return [];
        }

        return [ "The note was {$done}, but the notification email failed - see the IXP Manager log. Whoever is to be "
            . 'notified has not been.' ];
    }

    /**
     * The key's owner, whom the events name as the author of the change.
     *
     * @return User
     */
    private static function actor(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}
