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

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\{
    DB,
    Event
};

use IXP\Events\Customer\Note\{
    Created as NoteCreated,
    Deleted as NoteDeleted,
    Edited  as NoteEdited
};

use Tests\TestCase;

/**
 * Assert that the provisioning API writes member notes as the web UI does.
 *
 * NoteController mirrors Api\V4\Customer\Note\CustomerNotesController rather than calling it, so
 * a change to the web controller would not reach the API by itself. This test creates, changes and deletes
 * notes both ways and compares the rows left behind and the events fired - the events are what
 * sends the emails.
 *
 * Deliberate differences are not compared here but tested in NoteTest: the API validates title
 * and text, changes only the fields a PATCH sends, names the visibility `private` rather than
 * `public`, and leaves the key owner's read marker alone.
 *
 * If this test fails, the web has changed how notes are written. Decide deliberately whether
 * to follow, then update NoteController.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class NoteParityTest extends TestCase
{
    private const string BASE = '/admin/api/v4/provisioning';

    /**
     * Columns which differ between two separately created notes.
     */
    private const array IGNORED = [ 'id', 'created_at', 'updated_at' ];

    /**
     * Title and text with what HTML escaping would change - which neither entry point does.
     */
    private const array FORM = [ 'title' => 'AT&T <b>"peering"</b>', 'note' => "Moved to <new switch> & \"rack 4\"\n\n**Done.**" ];

    /**
     * Requests as the member overview's notes dialog sends them: the superuser's session.
     */
    private function web(): static
    {
        $this->flushHeaders();

        return $this->actingAs( $this->getSuperUser() );
    }

    /**
     * Requests with the superuser's API key, and no session.
     */
    private function api(): static
    {
        $this->app[ 'auth' ]->forgetGuards();

        return $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER );
    }

    private function webCreate( int $custid, array $form ): int
    {
        return (int)$this->web()->postJson( route( 'customer-notes@create', [ 'cust' => $custid ] ), $form )
            ->assertOk()->json( 'noteid' );
    }

    private function apiCreate( int $custid, array $data ): int
    {
        return (int)$this->api()->postJson( self::BASE . "/member/{$custid}/note", $data )
            ->assertCreated()->json( 'note.id' );
    }

    /**
     * A note's row, without what differs between two notes.
     */
    private function row( int $id ): array
    {
        return Arr::except( (array)DB::table( 'cust_notes' )->where( 'id', $id )->first(), self::IGNORED );
    }

    /**
     * Created: the same row from the same form - private when the dialog's "public" box is left
     * unchecked, as when `private` is left out - and the same event.
     */
    public function testCreatingWritesWhatTheWebWrites(): void
    {
        Event::fake( [ NoteCreated::class ] );

        $cases = [
            'private by default'    => [ [],                [] ],
            'public'                => [ [ 'public' => 1 ], [ 'private' => false ] ],
        ];

        $ids = [];

        foreach( $cases as $case => [ $web, $api ] ) {
            $webId = $this->webCreate( 2, self::FORM + $web );
            $apiId = $this->apiCreate( 2, self::FORM + $api );

            $this->assertSame( $this->row( $webId ), $this->row( $apiId ), $case );

            $ids = array_merge( $ids, [ $webId, $apiId ] );
        }

        $this->assertSame( 1, $this->row( $ids[ 0 ] )[ 'private' ] );
        $this->assertSame( 0, $this->row( $ids[ 2 ] )[ 'private' ] );

        Event::assertDispatchedTimes( NoteCreated::class, 4 );

        foreach( $ids as $id ) {
            Event::assertDispatched( NoteCreated::class, fn( NoteCreated $e ) => $e->note()->id === $id
                && $e->oldNote() === null && $e->customer()->id === 2 && $e->user()->isSuperUser() );
        }
    }

    /**
     * Edited: the same row after the same change, and Edited - with the note before and after -
     * only when the title or the text changed. A change of the visibility alone fires nothing in
     * either.
     */
    public function testChangingWritesWhatTheWebWrites(): void
    {
        Event::fake( [ NoteCreated::class, NoteEdited::class ] );

        $webId = $this->webCreate( 3, self::FORM );
        $apiId = $this->apiCreate( 3, self::FORM );

        // the visibility alone
        $this->web()->putJson( route( 'customer-notes@update', [ 'cn' => $webId ] ), self::FORM + [ 'public' => 1 ] )->assertOk();
        $this->api()->patchJson( self::BASE . "/note/{$apiId}", [ 'private' => false ] )->assertOk();

        $this->assertSame( $this->row( $webId ), $this->row( $apiId ) );
        Event::assertNotDispatched( NoteEdited::class );

        // the title - the web form sends everything, the API what changes
        $this->web()->putJson( route( 'customer-notes@update', [ 'cn' => $webId ] ),
            [ 'title' => 'Changed & <new>', 'note' => self::FORM[ 'note' ], 'public' => 1 ] )->assertOk();
        $this->api()->patchJson( self::BASE . "/note/{$apiId}", [ 'title' => 'Changed & <new>' ] )->assertOk();

        $this->assertSame( $this->row( $webId ), $this->row( $apiId ) );
        $this->assertSame( 'Changed & <new>', $this->row( $apiId )[ 'title' ] );

        Event::assertDispatchedTimes( NoteEdited::class, 2 );

        foreach( [ $webId, $apiId ] as $id ) {
            Event::assertDispatched( NoteEdited::class, fn( NoteEdited $e ) => $e->note()->id === $id
                && $e->oldNote()?->id === $id && $e->oldNote()->title === self::FORM[ 'title' ]
                && $e->note()->title === 'Changed & <new>' && $e->customer()->id === 3 && $e->user()->isSuperUser() );
        }
    }

    /**
     * Deleted: the row gone, and Deleted with the note as it was and no "old" note.
     */
    public function testDeletingFiresWhatTheWebFires(): void
    {
        Event::fake( [ NoteCreated::class, NoteDeleted::class ] );

        $webId = $this->webCreate( 2, self::FORM );
        $apiId = $this->apiCreate( 2, self::FORM );

        $this->web()->deleteJson( route( 'customer-notes@delete', [ 'cn' => $webId ] ) )->assertOk();
        $this->api()->deleteJson( self::BASE . "/note/{$apiId}" )->assertOk();

        $this->assertSame( 0, DB::table( 'cust_notes' )->whereIn( 'id', [ $webId, $apiId ] )->count() );

        Event::assertDispatchedTimes( NoteDeleted::class, 2 );

        foreach( [ $webId, $apiId ] as $id ) {
            Event::assertDispatched( NoteDeleted::class, fn( NoteDeleted $e ) => $e->note()->id === $id
                && $e->oldNote() === null && $e->note()->title === self::FORM[ 'title' ]
                && $e->customer()->id === 2 && $e->user()->isSuperUser() );
        }
    }
}
