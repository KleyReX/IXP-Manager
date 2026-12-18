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

use Illuminate\Support\Facades\{
    DB,
    Event,
    Log,
    Mail
};

use Illuminate\Testing\TestResponse;

use IXP\Events\Customer\Note\{
    Created as NoteCreated,
    Deleted as NoteDeleted,
    Edited  as NoteEdited
};

use IXP\Mail\Customer\Note\Changed as NoteChangedMail;

use IXP\Models\{
    CustomerNote,
    User
};

use Tests\Api\Provisioning\Concerns\{
    BreaksTheMailServer,
    ProbesTextStorage,
    RecordsTransactionQueries
};
use Tests\TestCase;

/**
 * Member notes: listing, reading, creating, changing and deleting them, and the emails the
 * changes send.
 *
 * The CI data has no notes, so every test writes its own - into members 2 (HEAnet) and 3
 * (PCH DNS).
 *
 * Not tested here: the entry a change writes into the `log` table, because the Observable trait
 * does nothing while the application runs in the console - as it does under PHPUnit.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class NoteTest extends TestCase
{
    use BreaksTheMailServer;
    use ProbesTextStorage;
    use RecordsTransactionQueries;

    private const string BASE = '/admin/api/v4/provisioning';

    /**
     * The address every note email goes to while ixp_fe.customer.notes.only_send_to is set.
     */
    private const string NOTIFY = 'notes@example.net';

    /**
     * The fields of a note, in the order the representation has them.
     */
    private const array FIELDS = [ 'id', 'custid', 'title', 'note', 'private', 'created_at', 'updated_at' ];

    private function api( string $key = self::API_KEY_SUPERUSER ): static
    {
        return $this->withHeader( 'X-IXP-Manager-API-Key', $key );
    }

    private function postNote( int $custid, array $data ): TestResponse
    {
        return $this->api()->postJson( self::BASE . "/member/{$custid}/note", $data );
    }

    private function patchNote( int $id, array $data ): TestResponse
    {
        return $this->api()->patchJson( self::BASE . "/note/{$id}", $data );
    }

    /**
     * Every row of cust_notes, for asserting that a refused request wrote nothing.
     */
    private function allNotes(): array
    {
        return DB::table( 'cust_notes' )->orderBy( 'id' )->get()->map( fn( $row ) => (array)$row )->all();
    }

    private function keyOwner(): User
    {
        return User::findOrFail( DB::table( 'api_keys' )
            ->where( 'token_identifier', explode( '_', self::API_KEY_SUPERUSER )[ 1 ] )->value( 'user_id' ) );
    }

    /**
     * Send every note email to one address, so that how many are sent does not depend on the
     * superusers of the CI data and their preferences.
     */
    private function notifyOneAddress(): void
    {
        config( [ 'ixp_fe.customer.notes.only_send_to' => self::NOTIFY ] );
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

    // ------------------------------------------------------------------- creating

    public function testCreatingANote(): void
    {
        Mail::fake();

        $response = $this->postNote( 2, [ 'title' => 'Cross-connect ordered', 'note' => "Patch panel **A**, port 4.\n\nLoA sent." ] )
            ->assertCreated()
            ->assertJsonPath( 'warnings', [] );

        $this->assertSame( [ 'note', 'warnings' ], array_keys( $response->json() ) );
        $this->assertSame( self::FIELDS, array_keys( $response->json( 'note' ) ) );

        $cn = CustomerNote::findOrFail( $response->json( 'note.id' ) );

        $this->assertSame( 2, (int)$cn->customer_id );
        $this->assertSame( 'Cross-connect ordered', $cn->title );
        $this->assertSame( "Patch panel **A**, port 4.\n\nLoA sent.", $cn->note );
        $this->assertSame( 1, (int)$cn->private, 'private unless asked otherwise, as in the web UI' );
        $this->assertNotNull( $cn->created_at );

        // the answer is what GET returns
        $this->assertSame( $response->json( 'note' ), $this->api()->getJson( self::BASE . "/note/{$cn->id}" )->json( 'note' ) );
        $this->assertTrue( $response->json( 'note.private' ) );
    }

    public function testCreatingANoteTheMembersUsersSee(): void
    {
        Mail::fake();

        $id = $this->postNote( 3, [ 'title' => 'Maintenance', 'note' => 'Planned for Monday.', 'private' => false ] )
            ->assertCreated()
            ->assertJsonPath( 'note.private', false )
            ->json( 'note.id' );

        $this->assertSame( 0, (int)CustomerNote::findOrFail( $id )->private );

        $this->postNote( 3, [ 'title' => 'Explicitly private', 'note' => 'Internal.', 'private' => true ] )
            ->assertCreated()
            ->assertJsonPath( 'note.private', true );
    }

    /**
     * The member is the route's. `public`, the web form's name for the opposite of `private`, is
     * an unknown field like any other: ignored, and the note stays private - the safe side.
     */
    public function testTheBodyNamesNeitherTheMemberNorTheId(): void
    {
        Mail::fake();

        $id = $this->postNote( 2, [
            'title' => 'Routed', 'note' => 'Text', 'custid' => 3, 'cust' => 3, 'customer_id' => 3, 'id' => 4711, 'public' => 1,
        ] )->assertCreated()->json( 'note.id' );

        $cn = CustomerNote::findOrFail( $id );

        $this->assertSame( 2, (int)$cn->customer_id );
        $this->assertNotSame( 4711, $cn->id );
        $this->assertSame( 1, (int)$cn->private );
    }

    /**
     * @return array<string,array{0:array,1:string}>
     */
    private function invalidNotes(): array
    {
        return [
            'no title'          => [ [ 'note' => 'Text' ],                                          'title'   ],
            'empty title'       => [ [ 'title' => '', 'note' => 'Text' ],                           'title'   ],
            'blank title'       => [ [ 'title' => "  \t ", 'note' => 'Text' ],                      'title'   ],
            'title too long'    => [ [ 'title' => str_repeat( 'x', 256 ), 'note' => 'Text' ],       'title'   ],
            'title an array'    => [ [ 'title' => [ 'x' ], 'note' => 'Text' ],                      'title'   ],
            'no note'           => [ [ 'title' => 'Title' ],                                        'note'    ],
            'empty note'        => [ [ 'title' => 'Title', 'note' => '' ],                          'note'    ],
            'blank note'        => [ [ 'title' => 'Title', 'note' => "\n  \n" ],                    'note'    ],
            'note a number'     => [ [ 'title' => 'Title', 'note' => 42 ],                          'note'    ],
            'private null'      => [ [ 'title' => 'Title', 'note' => 'Text', 'private' => null ],   'private' ],
            'private a word'    => [ [ 'title' => 'Title', 'note' => 'Text', 'private' => 'x' ],    'private' ],
            'private "true"'    => [ [ 'title' => 'Title', 'note' => 'Text', 'private' => 'true' ], 'private' ],
        ];
    }

    public function testAnInvalidNoteIsRefusedAndNothingWritten(): void
    {
        Mail::fake();
        $this->addNote( 2, 'Existing' );
        $before = $this->allNotes();

        foreach( $this->invalidNotes() as $case => [ $data, $field ] ) {
            $response = $this->postNote( 2, $data )->assertStatus( 422 );

            $this->assertSame( [ $field ], array_keys( $response->json( 'errors' ) ), $case );
        }

        $this->assertSame( $before, $this->allNotes() );
        Mail::assertNothingSent();
    }

    public function testATitleOf255CharactersIsAccepted(): void
    {
        Mail::fake();

        $this->postNote( 2, [ 'title' => str_repeat( 'x', 255 ), 'note' => 'Text' ] )
            ->assertCreated()
            ->assertJsonPath( 'note.title', str_repeat( 'x', 255 ) );
    }

    public function testCreatingForAnUnknownMemberIsA404(): void
    {
        Mail::fake();

        $this->postNote( 999999, [ 'title' => 'Nobody', 'note' => 'Text' ] )->assertNotFound();
        $this->assertSame( [], $this->allNotes() );
        Mail::assertNothingSent();
    }

    /**
     * Markdown, HTML and entities are stored and returned as sent - by POST, PATCH and GET -
     * never escaped on the way in, as the web UI stores them too.
     */
    public function testTitleAndTextAreStoredAsSent(): void
    {
        Mail::fake();

        $title = 'AT&T <b>"peering"</b> &amp; Müller';
        $text  = "# Moved\n\nTo <new switch> & \"rack 4\" > 3\n\n<script>alert(1)</script> äöüß";

        $id = $this->postNote( 2, [ 'title' => $title, 'note' => $text ] )
            ->assertCreated()
            ->assertJsonPath( 'note.title', $title )
            ->assertJsonPath( 'note.note', $text )
            ->json( 'note.id' );

        $this->assertSame( $title, CustomerNote::findOrFail( $id )->title );
        $this->assertSame( $text, CustomerNote::findOrFail( $id )->note );

        // changed and read back, twice - nothing is encoded a second time
        foreach( [ 1, 2 ] as $round ) {
            $this->patchNote( $id, [ 'title' => "{$title} {$round}", 'note' => "{$text} {$round}" ] )
                ->assertOk()
                ->assertJsonPath( 'note.title', "{$title} {$round}" )
                ->assertJsonPath( 'note.note', "{$text} {$round}" );

            $this->api()->getJson( self::BASE . "/note/{$id}" )
                ->assertJsonPath( 'note.title', "{$title} {$round}" )
                ->assertJsonPath( 'note.note', "{$text} {$round}" );
        }
    }

    /**
     * Assert that the note of an answer has the title and text of its row, and those which were
     * sent.
     */
    private function assertTheAnswerIsWhatWasStored( array $answer, array $sent ): void
    {
        $row = (array)DB::table( 'cust_notes' )->where( 'id', $answer[ 'id' ] )->first();

        foreach( [ 'title', 'note' ] as $column ) {
            $this->assertSame( $row[ $column ], $answer[ $column ], "{$column}: the answer is what was stored" );
            $this->assertSame( $sent[ $column ], $answer[ $column ], "{$column}: what was stored is what was sent" );
        }
    }

    /**
     * The answers of POST and PATCH are read back from the database, and what they show is what
     * was sent: text the columns cannot store is refused before anything is written.
     *
     * Which that is depends on the database. The v5 schema creates cust_notes in `utf8`: MySQL -
     * the CI's MySQL 8 as much as an installation which dates from that schema - reads it as the
     * three-byte utf8mb3, which holds no emoji; MariaDB with an empty old_mode reads it as
     * utf8mb4. So the database is asked first. Where it stores an emoji as sent, POST and PATCH
     * do; where it does not - MySQL refuses the statement, MariaDB with utf8mb3 stores `?` - both
     * are a 422 with `reason: unsupported_characters`, and nothing is written or notified.
     *
     * UnstorableTextTest converts the columns to either character set, for both cases on both
     * databases.
     */
    public function testTheAnswerIsWhatWasStored(): void
    {
        Mail::fake();

        $id     = $this->addNote( 2, 'Before' );
        $stores = $this->probeText( 'cust_notes', 'title', $id, 'Emoji 🚀' ) === self::STORED
            && $this->probeText( 'cust_notes', 'note', $id, "Landed\n\n🛰 at night" ) === self::STORED;

        $sent = [ 'title' => 'Emoji 🚀', 'note' => "Launched\n\n🚀 at noon" ];

        if( !$stores ) {
            $before = $this->allNotes();

            $this->postNote( 2, $sent )
                ->assertStatus( 422 )
                ->assertJsonPath( 'reason', 'unsupported_characters' )
                ->assertJsonPath( 'message', 'The database of this installation cannot store characters sent in title, note. Nothing was created.' )
                ->assertJsonStructure( [ 'errors' => [ 'title', 'note' ] ] );

            $this->patchNote( $id, [ 'title' => 'Emoji 🛰 again' ] )
                ->assertStatus( 422 )
                ->assertJsonPath( 'reason', 'unsupported_characters' )
                ->assertJsonPath( 'message', 'The database of this installation cannot store characters sent in title. Nothing was changed.' );

            $this->assertSame( $before, $this->allNotes() );
            Mail::assertNothingSent();

            return;
        }

        $created = $this->postNote( 2, $sent )->assertCreated()->json( 'note' );

        $this->assertTheAnswerIsWhatWasStored( $created, $sent );

        $sent    = [ 'title' => 'Emoji 🛰 again', 'note' => "Landed\n\n🛰 at night" ];
        $changed = $this->patchNote( $created[ 'id' ], $sent )->assertOk()->json( 'note' );

        $this->assertTheAnswerIsWhatWasStored( $changed, $sent );
        $this->assertSame( $changed, $this->api()->getJson( self::BASE . "/note/{$created[ 'id' ]}" )->json( 'note' ) );
    }

    /**
     * TrimStrings trims title and text as a whole - JSON bodies as much as forms, as in the web
     * UI: the white space at either end goes, the white space between the lines stays.
     */
    public function testTitleAndTextAreTrimmedAsAWhole(): void
    {
        Mail::fake();

        $this->postNote( 2, [ 'title' => "  Spaced\t", 'note' => "  Indented\n\näöü launched  " ] )
            ->assertCreated()
            ->assertJsonPath( 'note.title', 'Spaced' )
            ->assertJsonPath( 'note.note', "Indented\n\näöü launched" );
    }

    /**
     * POST is not idempotent: a retry creates the note again.
     */
    public function testARepeatedPostCreatesASecondNote(): void
    {
        Mail::fake();

        $this->postNote( 2, [ 'title' => 'Twice', 'note' => 'Text' ] )->assertCreated();
        $this->postNote( 2, [ 'title' => 'Twice', 'note' => 'Text' ] )->assertCreated();

        $this->assertSame( 2, CustomerNote::where( 'customer_id', 2 )->where( 'title', 'Twice' )->count() );
    }

    // ------------------------------------------------------------------- changing

    public function testChangingTheTitleOnly(): void
    {
        Mail::fake();
        $id = $this->addNote( 2, 'Before', true, '2026-11-01 10:00:00', 'Untouched text' );

        $this->travelTo( '2026-12-01 12:00:00' );

        $response = $this->patchNote( $id, [ 'title' => 'After' ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [ 'title' ] )
            ->assertJsonPath( 'warnings', [] );

        $this->assertSame( [ 'note', 'changed', 'warnings' ], array_keys( $response->json() ) );
        $this->assertSame( [
            'id' => $id, 'custid' => 2, 'title' => 'After', 'note' => 'Untouched text', 'private' => true,
        ], array_diff_key( $response->json( 'note' ), [ 'created_at' => 0, 'updated_at' => 0 ] ) );

        $row = (array)DB::table( 'cust_notes' )->where( 'id', $id )->first();

        $this->assertSame( 'Untouched text', $row[ 'note' ] );
        $this->assertSame( 1, (int)$row[ 'private' ] );
        $this->assertSame( '2026-11-01 10:00:00', $row[ 'created_at' ] );
        $this->assertSame( '2026-12-01 12:00:00', $row[ 'updated_at' ] );
    }

    public function testChangedNamesWhatChanged(): void
    {
        Mail::fake();
        $id = $this->addNote( 2, 'Title', true, '2026-11-01 10:00:00', 'Text' );

        // in table order; a field sent with its stored value is no change
        $this->patchNote( $id, [ 'note' => 'New text', 'title' => 'Title', 'private' => false ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [ 'private', 'note' ] )
            ->assertJsonPath( 'note.private', false );

        $this->patchNote( $id, [ 'private' => '1' ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [ 'private' ] )
            ->assertJsonPath( 'note.private', true );
    }

    /**
     * A PATCH which matches what is stored - or sends nothing - writes nothing: `updated_at` stays,
     * and nobody is told.
     */
    public function testAPatchWhichChangesNothingWritesNothing(): void
    {
        Mail::fake();
        Event::fake( [ NoteEdited::class ] );
        $id = $this->addNote( 2, 'Title', false, '2026-11-01 10:00:00', 'Text' );

        $this->travelTo( '2026-12-01 12:00:00' );

        foreach( [ [ 'title' => 'Title', 'note' => 'Text', 'private' => false ], [], [ 'custid' => 3 ] ] as $data ) {
            $this->patchNote( $id, $data )
                ->assertOk()
                ->assertJsonPath( 'changed', [] )
                ->assertJsonPath( 'warnings', [] );
        }

        $row = (array)DB::table( 'cust_notes' )->where( 'id', $id )->first();

        $this->assertSame( '2026-11-01 10:00:00', $row[ 'updated_at' ] );
        $this->assertSame( 2, (int)$row[ 'customer_id' ], 'a note stays with its member' );
        Event::assertNotDispatched( NoteEdited::class );
        Mail::assertNothingSent();
    }

    /**
     * Each field sent is validated with POST's rule for it; none can be cleared.
     */
    public function testAnInvalidChangeIsRefusedAndNothingWritten(): void
    {
        Mail::fake();
        $id     = $this->addNote( 2, 'Title' );
        $before = $this->allNotes();

        $cases = [
            [ [ 'title' => null ],                      'title'   ],
            [ [ 'title' => '' ],                        'title'   ],
            [ [ 'title' => str_repeat( 'x', 256 ) ],    'title'   ],
            [ [ 'note' => null ],                       'note'    ],
            [ [ 'note' => '   ' ],                      'note'    ],
            [ [ 'private' => null ],                    'private' ],
            [ [ 'private' => 'no' ],                    'private' ],
        ];

        foreach( $cases as [ $data, $field ] ) {
            $response = $this->patchNote( $id, array_merge( [ 'title' => 'Would change' ], $data ) )->assertStatus( 422 );

            $this->assertSame( [ $field ], array_keys( $response->json( 'errors' ) ), json_encode( $data ) );
        }

        $this->assertSame( $before, $this->allNotes() );
        Mail::assertNothingSent();
    }

    /**
     * Only the fields sent are validated: a note stored with an empty title - the web UI's
     * endpoint validates neither title nor text - can still be made private.
     */
    public function testAStoredValueWhichIsNotSentIsNotValidated(): void
    {
        Mail::fake();
        $id = $this->addNote( 2, '', false );

        $this->patchNote( $id, [ 'private' => true ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [ 'private' ] )
            ->assertJsonPath( 'note.title', '' );
    }

    public function testChangingAnUnknownNoteIsA404(): void
    {
        $this->patchNote( 999999, [ 'title' => 'Nothing' ] )->assertNotFound();
        $this->api()->deleteJson( self::BASE . '/note/999999' )->assertNotFound();

        $id = $this->addNote( 2, 'Two' );
        $this->api()->patchJson( self::BASE . "/note/{$id}abc", [ 'title' => 'Nothing' ] )->assertNotFound();
        $this->api()->deleteJson( self::BASE . "/note/{$id}abc" )->assertNotFound();

        $this->assertSame( 'Two', CustomerNote::findOrFail( $id )->title );
    }

    /**
     * A change reads the note again under a row lock, before anything else - so that a delete
     * which committed after the route found the note makes the change a 404, rather than a
     * write to a row which is gone.
     */
    public function testAChangeLocksTheNoteAndFindsItDeleted(): void
    {
        Mail::fake();
        $id = $this->addNote( 2, 'Locked' );

        $transactions = $this->transactionQueries( fn() => $this->patchNote( $id, [ 'title' => 'Changed' ] )->assertOk() );
        $this->assertMatchesRegularExpression( '/^select \* from `cust_notes` where `cust_notes`.`id` = \? limit 1 for update$/',
            $transactions[ 0 ][ 0 ] );

        $this->interveneBeforeTransaction( '/from `cust_notes` where `id` = \?/', 1,
            fn() => DB::table( 'cust_notes' )->where( 'id', $id )->delete(), $ran );

        $this->patchNote( $id, [ 'title' => 'Too late' ] )->assertNotFound();

        $this->assertTrue( $ran, 'the note was deleted between the route binding and the lock' );
        $this->assertSame( [], $this->allNotes() );
        Mail::assertSent( NoteChangedMail::class, 1 );     // the first change's
    }

    // ------------------------------------------------------------------- deleting

    public function testDeletingANote(): void
    {
        Mail::fake();
        $keep = $this->addNote( 2, 'Keep' );
        $id   = $this->addNote( 2, 'Delete me' );

        $this->api()->deleteJson( self::BASE . "/note/{$id}" )
            ->assertOk()
            ->assertExactJson( [ 'deleted' => true, 'warnings' => [] ] );

        $this->assertNull( CustomerNote::find( $id ) );
        $this->assertNotNull( CustomerNote::find( $keep ) );

        $this->api()->deleteJson( self::BASE . "/note/{$id}" )->assertNotFound();
        $this->api()->getJson( self::BASE . "/note/{$id}" )->assertNotFound();
        $this->patchNote( $id, [ 'title' => 'Gone' ] )->assertNotFound();
    }

    /**
     * A delete reads the note again under a row lock, before anything else - so that of two
     * deletes, the one which finds the note gone is a 404 rather than a delete of nothing, and
     * the event and its email are only those of the delete which did delete it.
     */
    public function testADeleteLocksTheNoteAndFindsItDeleted(): void
    {
        $this->notifyOneAddress();
        Mail::fake();
        $first  = $this->addNote( 2, 'Locked' );
        $second = $this->addNote( 2, 'Deleted meanwhile' );

        $transactions = $this->transactionQueries( fn() => $this->api()->deleteJson( self::BASE . "/note/{$first}" )->assertOk() );
        $this->assertMatchesRegularExpression( '/^select \* from `cust_notes` where `cust_notes`.`id` = \? limit 1 for update$/',
            $transactions[ 0 ][ 0 ] );

        $this->interveneBeforeTransaction( '/from `cust_notes` where `id` = \?/', 1,
            fn() => DB::table( 'cust_notes' )->where( 'id', $second )->delete(), $ran );

        $this->api()->deleteJson( self::BASE . "/note/{$second}" )->assertNotFound();

        $this->assertTrue( $ran, 'the note was deleted between the route binding and the lock' );
        $this->assertSame( [], $this->allNotes() );
        Mail::assertSent( NoteChangedMail::class, 1 );     // the first delete's
        Mail::assertSent( NoteChangedMail::class, fn( NoteChangedMail $m ) => $m->event->note()->id === $first );
    }

    // ------------------------------------------------------------------- emails and events

    /**
     * The web UI's events, with their email to the superusers: one each for a created, an edited
     * and a deleted note. A change of the visibility alone, a PATCH which changes nothing and a
     * refused request send none - as in the web UI, which mails a change of title or text only.
     */
    public function testChangesAreMailedAsInTheWebUi(): void
    {
        $this->notifyOneAddress();
        Mail::fake();

        $id = $this->postNote( 2, [ 'title' => 'Mailed', 'note' => 'Text' ] )->assertCreated()->json( 'note.id' );
        Mail::assertSent( NoteChangedMail::class, 1 );
        Mail::assertSent( NoteChangedMail::class, fn( NoteChangedMail $m ) => $m->hasTo( self::NOTIFY )
            && $m->event instanceof NoteCreated && $m->event->note()->id === $id );

        $this->patchNote( $id, [ 'private' => false ] )->assertOk()->assertJsonPath( 'changed', [ 'private' ] );
        $this->patchNote( $id, [ 'title' => 'Mailed' ] )->assertOk()->assertJsonPath( 'changed', [] );
        $this->patchNote( $id, [ 'title' => '' ] )->assertStatus( 422 );
        $this->postNote( 2, [ 'title' => 'Refused' ] )->assertStatus( 422 );
        Mail::assertSent( NoteChangedMail::class, 1 );

        $this->patchNote( $id, [ 'note' => 'Edited' ] )->assertOk();
        Mail::assertSent( NoteChangedMail::class, 2 );
        Mail::assertSent( NoteChangedMail::class, fn( NoteChangedMail $m ) => $m->event instanceof NoteEdited
            && $m->event->oldNote()?->note === 'Text' && $m->event->note()->note === 'Edited' );

        $this->api()->deleteJson( self::BASE . "/note/{$id}" )->assertOk();
        Mail::assertSent( NoteChangedMail::class, 3 );
        Mail::assertSent( NoteChangedMail::class, fn( NoteChangedMail $m ) => $m->event instanceof NoteDeleted
            && $m->event->oldNote() === null && $m->event->note()->id === $id && $m->event->note()->title === 'Mailed' );
    }

    /**
     * The mail is rendered for real, with the array mailer, so that the template's lookups
     * through the event - the member, the author - are exercised too.
     */
    public function testTheMailNamesTheKeysOwnerAsTheAuthor(): void
    {
        $this->notifyOneAddress();
        config( [ 'mail.default' => 'array' ] );

        $this->postNote( 3, [ 'title' => 'Rendered', 'note' => 'Text' ] )
            ->assertCreated()
            ->assertJsonPath( 'warnings', [] );

        $sent = app( 'mailer' )->getSymfonyTransport()->messages();

        $this->assertCount( 1, $sent );
        $this->assertSame( self::NOTIFY, $sent->first()->getEnvelope()->getRecipients()[ 0 ]->getAddress() );
        $this->assertStringContainsString( $this->keyOwner()->username, $sent->first()->toString() );
    }

    /**
     * The events fire once the change has been committed, and name the key's owner.
     */
    public function testTheEventsNameTheKeysOwner(): void
    {
        Event::fake( [ NoteCreated::class, NoteEdited::class, NoteDeleted::class ] );
        $owner = $this->keyOwner();

        $id = $this->postNote( 2, [ 'title' => 'Evented', 'note' => 'Text' ] )->assertCreated()->json( 'note.id' );
        $this->patchNote( $id, [ 'title' => 'Evented again' ] )->assertOk();
        $this->api()->deleteJson( self::BASE . "/note/{$id}" )->assertOk();

        Event::assertDispatched( NoteCreated::class, fn( NoteCreated $e ) => $e->user()->id === $owner->id
            && $e->oldNote() === null && $e->note()->id === $id && $e->customer()->id === 2 );
        Event::assertDispatched( NoteEdited::class, fn( NoteEdited $e ) => $e->user()->id === $owner->id
            && $e->oldNote()?->title === 'Evented' && $e->note()->title === 'Evented again' );
        Event::assertDispatched( NoteDeleted::class, fn( NoteDeleted $e ) => $e->user()->id === $owner->id
            && $e->note()->title === 'Evented again' && $e->customer()->id === 2 );
    }

    /**
     * A mail server which is down does not undo a change which has been made: the answer is
     * the 2xx for it, with a warning, and the failure is logged with its exception. A 500 would
     * have the caller retry - and a retried POST creates the note twice.
     */
    public function testAFailedMailLeavesTheChangeMade(): void
    {
        $this->notifyOneAddress();
        $this->breakTheMailServer();
        Log::spy();

        $id = $this->postNote( 2, [ 'title' => 'Unmailed', 'note' => 'Text' ] )
            ->assertCreated()
            ->assertJsonCount( 1, 'warnings' )
            ->assertJsonPath( 'warnings.0', fn( string $w ) => str_contains( $w, 'notification email failed' ) )
            ->json( 'note.id' );

        $this->assertSame( 1, CustomerNote::where( 'customer_id', 2 )->count() );

        Log::shouldHaveReceived( 'error' )->once()->withArgs( fn( string $message, array $context = [] ) =>
            str_contains( $message, "notifying that note {$id} of" ) && str_contains( $message, 'was created failed' )
            && ( $context[ 'exception' ] ?? null ) instanceof \Throwable );

        $this->patchNote( $id, [ 'note' => 'Edited' ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [ 'note' ] )
            ->assertJsonCount( 1, 'warnings' );
        $this->assertSame( 'Edited', CustomerNote::findOrFail( $id )->note );

        // nothing mailed, nothing failed:
        $this->patchNote( $id, [ 'private' => false ] )->assertOk()->assertJsonPath( 'warnings', [] );

        $this->api()->deleteJson( self::BASE . "/note/{$id}" )
            ->assertOk()
            ->assertJsonPath( 'deleted', true )
            ->assertJsonCount( 1, 'warnings' );
        $this->assertNull( CustomerNote::find( $id ) );
    }

    /**
     * The log says what happened to which note, never what it says.
     */
    public function testTheLogNamesNoContent(): void
    {
        Mail::fake();
        Log::spy();

        $id = $this->postNote( 2, [ 'title' => 'Secret title', 'note' => 'Secret text' ] )->assertCreated()->json( 'note.id' );
        $this->patchNote( $id, [ 'title' => 'Other secret', 'note' => 'Other text' ] )->assertOk();
        $this->api()->deleteJson( self::BASE . "/note/{$id}" )->assertOk();

        foreach( [ "created note {$id} for", "changed note {$id} of", "deleted note {$id} of" ] as $what ) {
            Log::shouldHaveReceived( 'notice' )->withArgs( fn( string $message ) => str_contains( $message, $what ) )->once();
        }

        Log::shouldNotHaveReceived( 'notice', fn( string $message ) => str_contains( $message, 'ecret' ) || str_contains( $message, 'Other' ) );
    }

    /**
     * The key's owner has not seen the member's notes: unlike the web UI, which marks them read
     * for whoever saves a note, the API leaves the owner's preferences alone - other people's new
     * notes stay unread.
     */
    public function testTheKeysOwnerKeepsItsReadMarker(): void
    {
        Mail::fake();
        $owner = $this->keyOwner();
        $owner->prefs = [ 'notes' => [ 'last_read' => [ 2 => '2026-01-01 00:00:00' ] ] ];
        $owner->save();
        $before = DB::table( 'user' )->where( 'id', $owner->id )->value( 'prefs' );

        $id = $this->postNote( 2, [ 'title' => 'Unread', 'note' => 'Text' ] )->assertCreated()->json( 'note.id' );
        $this->patchNote( $id, [ 'note' => 'Still unread' ] )->assertOk();

        $this->assertSame( $before, DB::table( 'user' )->where( 'id', $owner->id )->value( 'prefs' ) );
    }

    // ------------------------------------------------------------------- access

    public function testOnlyASuperusersKeyWritesNotes(): void
    {
        Mail::fake();
        $id     = $this->addNote( 5, 'Staff only' );
        $before = $this->allNotes();

        foreach( [ self::API_KEY_CUSTUSER, self::API_KEY_CUSTADMIN ] as $key ) {
            $this->api( $key )->postJson( self::BASE . '/member/5/note', [ 'title' => 'Mine', 'note' => 'Text' ] )->assertForbidden();
            $this->api( $key )->patchJson( self::BASE . "/note/{$id}", [ 'private' => false ] )->assertForbidden();
            $this->api( $key )->deleteJson( self::BASE . "/note/{$id}" )->assertForbidden();
        }

        $this->assertSame( $before, $this->allNotes() );
        Mail::assertNothingSent();
    }
}
