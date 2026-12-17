<?php

namespace Tests\Api\Provisioning;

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

use Illuminate\Support\Facades\DB;

use Tests\TestCase;

/**
 * Member notes: listing a member's notes and reading one.
 *
 * The CI data has no notes, so every test writes its own - into members 2 (HEAnet) and 3
 * (PCH DNS).
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class NoteTest extends TestCase
{
    private const string BASE = '/admin/api/v4/provisioning';

    /**
     * The fields of a note, in the order the representation has them.
     */
    private const array FIELDS = [ 'id', 'custid', 'title', 'note', 'private', 'created_at', 'updated_at' ];

    private function api( string $key = self::API_KEY_SUPERUSER ): static
    {
        return $this->withHeader( 'X-IXP-Manager-API-Key', $key );
    }

    /**
     * A note written straight into the table, with the time it was created.
     */
    private function addNote( int $custid, string $title, bool $private = true, string $created = '2026-11-01 10:00:00',
        string $note = 'Some text' ): int
    {
        return (int)DB::table( 'cust_notes' )->insertGetId( [
            'customer_id' => $custid, 'private' => $private ? 1 : 0, 'title' => $title, 'note' => $note,
            'created_at' => $created, 'updated_at' => $created,
        ] );
    }

    // ------------------------------------------------------------------- listing

    public function testAMembersNotesNewestFirst(): void
    {
        $old     = $this->addNote( 2, 'Old', true, '2026-10-01 09:00:00' );
        $new     = $this->addNote( 2, 'New', false, '2026-11-20 09:00:00' );
        $twinA   = $this->addNote( 2, 'Twin A', true, '2026-11-10 09:00:00' );
        $twinB   = $this->addNote( 2, 'Twin B', true, '2026-11-10 09:00:00' );
        $this->addNote( 3, 'Another member\'s', false );

        $response = $this->api()->getJson( self::BASE . '/member/2/note' )
            ->assertOk()
            ->assertJsonCount( 4, 'notes' );

        // as the web notes tab orders them - created_at descending - and then by id, descending:
        $this->assertSame( [ $new, $twinB, $twinA, $old ], array_column( $response->json( 'notes' ), 'id' ) );

        $this->assertSame( self::FIELDS, array_keys( $response->json( 'notes.0' ) ) );
        $this->assertSame( [
            'id' => $new, 'custid' => 2, 'title' => 'New', 'note' => 'Some text', 'private' => false,
        ], array_diff_key( $response->json( 'notes.0' ), [ 'created_at' => 0, 'updated_at' => 0 ] ) );
        $this->assertTrue( $response->json( 'notes.1.private' ) );
        $this->assertMatchesRegularExpression( '/^2026-11-20T09:00:00[+-]\d\d:\d\d$/', $response->json( 'notes.0.created_at' ) );
    }

    public function testAMemberWithoutNotes(): void
    {
        $this->addNote( 3, 'Not HEAnet\'s' );

        $this->api()->getJson( self::BASE . '/member/2/note' )
            ->assertOk()
            ->assertExactJson( [ 'notes' => [] ] );
    }

    public function testTheVisibilityFilter(): void
    {
        $private = $this->addNote( 2, 'Private', true );
        $public  = $this->addNote( 2, 'Public', false );

        $this->assertSame( [ $public ], array_column( $this->api()->getJson( self::BASE . '/member/2/note?private=0' )
            ->assertOk()->json( 'notes' ), 'id' ) );

        $this->assertSame( [ $private ], array_column( $this->api()->getJson( self::BASE . '/member/2/note?private=1' )
            ->assertOk()->json( 'notes' ), 'id' ) );
    }

    /**
     * The filter fails closed: what is not a valid filter is refused, never read as no filter -
     * which would hand a caller asking for the notes its members may see the private ones too.
     */
    public function testAFilterWhichIsNoneIsRefused(): void
    {
        $this->addNote( 2, 'Private', true );

        foreach( [ 'private=', 'private=foo', 'private=true', 'private[]=0', 'privat=0', 'public=1' ] as $query ) {
            $this->api()->getJson( self::BASE . "/member/2/note?{$query}" )
                ->assertStatus( 422 )
                ->assertJsonPath( 'errors', fn( array $errors ) => count( $errors ) === 1 );
        }

        $this->api()->getJson( self::BASE . '/member/2/note?privat=0' )
            ->assertJsonValidationErrors( [ 'privat' => "Unknown parameter 'privat'. This endpoint accepts: private." ] );
    }

    public function testAnUnknownMemberIsA404(): void
    {
        $this->api()->getJson( self::BASE . '/member/999999/note' )->assertNotFound();
        $this->api()->getJson( self::BASE . '/member/2abc/note' )->assertNotFound();
    }

    // ------------------------------------------------------------------- one note

    public function testANote(): void
    {
        $id = $this->addNote( 3, 'Cross-connect', false, '2026-11-24 14:08:00', "## Ordered\n\nPatch panel *A*, port 4" );

        $response = $this->api()->getJson( self::BASE . "/note/{$id}" )->assertOk();

        $this->assertSame( [ 'note' ], array_keys( $response->json() ) );
        $this->assertSame( self::FIELDS, array_keys( $response->json( 'note' ) ) );
        $this->assertSame( [
            'id' => $id, 'custid' => 3, 'title' => 'Cross-connect', 'note' => "## Ordered\n\nPatch panel *A*, port 4", 'private' => false,
        ], array_diff_key( $response->json( 'note' ), [ 'created_at' => 0, 'updated_at' => 0 ] ) );

        // the same representation as in the list:
        $this->assertSame( $response->json( 'note' ), $this->api()->getJson( self::BASE . '/member/3/note' )->json( 'notes.0' ) );
    }

    /**
     * Title and text are returned as stored - Markdown, HTML and entities alike - and never
     * rendered or escaped: displaying them safely is the caller's part.
     */
    public function testANoteIsReturnedAsStored(): void
    {
        $title = 'AT&T <b>"peering"</b> &amp; more';
        $text  = "Moved to <new switch> & \"rack 4\"\n\n<script>alert(1)</script> äöü";

        $id = $this->addNote( 2, $title, true, '2026-11-01 10:00:00', $text );

        $this->api()->getJson( self::BASE . "/note/{$id}" )
            ->assertOk()
            ->assertJsonPath( 'note.title', $title )
            ->assertJsonPath( 'note.note', $text );
    }

    public function testAnUnknownNoteIsA404(): void
    {
        $id = $this->addNote( 2, 'Two' );

        $this->api()->getJson( self::BASE . '/note/999999' )->assertNotFound();

        // digits only: note/{id}abc is not note {id}
        $this->api()->getJson( self::BASE . "/note/{$id}abc" )->assertNotFound();
    }

    // ------------------------------------------------------------------- access

    /**
     * Only a superuser's key: the notes include those its members must not see.
     */
    public function testOnlyASuperusersKeyReadsNotes(): void
    {
        $id = $this->addNote( 5, 'Private to staff', true );

        foreach( [ self::API_KEY_CUSTUSER, self::API_KEY_CUSTADMIN ] as $key ) {
            $this->api( $key )->getJson( self::BASE . '/member/5/note' )->assertForbidden();
            $this->api( $key )->getJson( self::BASE . "/note/{$id}" )->assertForbidden();
        }

        $this->flushHeaders();
        $this->getJson( self::BASE . "/note/{$id}" )->assertUnauthorized();
    }
}
