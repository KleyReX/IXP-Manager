<?php

declare(strict_types=1);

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

use Illuminate\Support\Facades\{
    DB,
    Log,
    Mail
};

use Illuminate\Testing\TestResponse;

use IXP\Models\{
    Customer,
    CustomerNote
};

use IXP\Support\Provisioning\ColumnCharsets;

use Tests\Api\Provisioning\Concerns\ProbesTextStorage;
use Tests\TestCase;

/**
 * Text a database column cannot store is refused with 422 and `reason: unsupported_characters`
 * before anything is written - on MySQL 8 and on MariaDB alike, and whichever character sets
 * the tables have.
 *
 * Unchecked, MySQL 8 refuses such text itself (error 3988), which would be a 500, and MariaDB
 * stores `?` for it, which would be a 201. Which columns are affected depends on the database:
 * the v5 schema's `utf8` is utf8mb3 on MySQL - the CI - and utf8mb4 on a MariaDB with an empty
 * `old_mode`, a developer's machine; company_billing_detail and company_registration_detail are
 * latin1 on both. So the tests come in three kinds:
 *
 *   - with the character sets given to the check (ColumnCharsets), for what the check answers;
 *   - with the latin1 tables and columns converted for the test (ProbesTextStorage), for what
 *     the database and the check do together - the same on both;
 *   - with what the database is found to do (probeText()), for the safety net, which MariaDB
 *     never needs.
 *
 * @see UnsupportedCharactersTest  the messages and the safety net without the API
 * @see StorableTextTest           which characters a character set holds
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class UnstorableTextTest extends TestCase
{
    use ProbesTextStorage;

    private const string BASE = '/admin/api/v4/provisioning';

    private function api(): static
    {
        return $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER );
    }

    /**
     * Have the check go by these character sets rather than the database's.
     *
     * @param  array<string,string>  $charsets  `table.column` => character set
     */
    private function charsets( array $charsets ): void
    {
        $this->app->instance( ColumnCharsets::class, new ColumnCharsets( $charsets ) );
    }

    /**
     * What a refused request must have left as it was: the notes, how many rows the tables of
     * the other endpoints have, the `log` table and the webhook events.
     *
     * @return array<string,mixed>
     */
    private function state(): array
    {
        $state = [ 'cust_notes' => DB::table( 'cust_notes' )->orderBy( 'id' )->get()->map( fn( $row ) => (array)$row )->all() ];

        foreach( [ 'cust', 'company_billing_detail', 'company_registration_detail', 'user', 'customer_to_users', 'contact',
                     'virtualinterface', 'physicalinterface', 'vlaninterface', 'provisioning_references', 'log',
                     'webhook_events' ] as $table ) {
            $state[ $table ] = DB::table( $table )->count();
        }

        return $state;
    }

    private function postNote( array $data ): TestResponse
    {
        return $this->api()->postJson( self::BASE . '/member/2/note', $data );
    }

    private function createMember( string $shortname ): Customer
    {
        $this->api()->postJson( self::BASE . '/member', [
            'name' => "Unstorable Text {$shortname}", 'shortname' => $shortname, 'abbreviatedName' => $shortname,
            'type' => Customer::TYPE_FULL, 'status' => Customer::STATUS_NORMAL, 'datejoin' => '2026-01-01',
            'autsys' => 65557, 'peeringemail' => 'peering@example.com', 'nocemail' => 'noc@example.com',
        ] )->assertCreated();

        return Customer::where( 'shortname', $shortname )->firstOrFail();
    }

    /**
     * The two detail rows of a member.
     *
     * @return array<int,array<string,mixed>>
     */
    private function details( Customer $cust ): array
    {
        return [
            (array)DB::table( 'company_registration_detail' )->where( 'id', $cust->company_registered_detail_id )->first(),
            (array)DB::table( 'company_billing_detail' )->where( 'id', $cust->company_billing_details_id )->first(),
        ];
    }

    // ----------------------------------------------------------- the check before validation

    /**
     * A note with an emoji, for a cust_notes in utf8mb3 - the CI's MySQL 8 and every installation
     * from the v5 schema: refused, every field named, nothing written and nobody notified.
     */
    public function testANoteItsColumnsCannotStoreIsRefusedBeforeAnythingIsWritten(): void
    {
        Mail::fake();
        $this->charsets( [ 'cust_notes.title' => 'utf8mb3', 'cust_notes.note' => 'utf8mb3' ] );

        $id     = (int)DB::table( 'cust_notes' )->insertGetId( [ 'customer_id' => 2, 'private' => 1, 'title' => 'Before',
            'note' => 'Text', 'created_at' => now(), 'updated_at' => now() ] );
        $before = $this->state();

        $this->postNote( [ 'title' => 'Emoji 🚀', 'note' => "Launched\n\n🚀 at noon, 🛰 at night", 'private' => false ] )
            ->assertStatus( 422 )
            ->assertExactJson( [
                'message' => 'The database of this installation cannot store characters sent in title, note. Nothing was created.',
                'reason'  => 'unsupported_characters',
                'errors'  => [
                    'title' => [ 'The title contains characters the database cannot store in cust_notes.title (utf8mb3): U+1F680. '
                        . 'Characters outside the Basic Multilingual Plane, such as emoji, are not supported by this installation.' ],
                    'note'  => [ 'The note contains characters the database cannot store in cust_notes.note (utf8mb3): U+1F680, '
                        . 'U+1F6F0. Characters outside the Basic Multilingual Plane, such as emoji, are not supported by this installation.' ],
                ],
            ] );

        $this->api()->patchJson( self::BASE . "/note/{$id}", [ 'note' => "Changed 🚀" ] )
            ->assertStatus( 422 )
            ->assertJsonPath( 'message', 'The database of this installation cannot store characters sent in note. Nothing was changed.' )
            ->assertJsonPath( 'reason', 'unsupported_characters' )
            ->assertJsonStructure( [ 'errors' => [ 'note' ] ] );

        $this->assertEquals( $before, $this->state() );
        Mail::assertNothingSent();

        // the Basic Multilingual Plane is what utf8mb3 holds
        $this->postNote( [ 'title' => 'Łódź Москва 東京', 'note' => "€ ‚ “quoted” – ok" ] )
            ->assertCreated()
            ->assertJsonPath( 'note.title', 'Łódź Москва 東京' );
    }

    /**
     * The check runs before the rules - before a `unique` or `exists` compares the text with a
     * column which cannot hold it. What else is wrong with the request is reported once the
     * text has been fixed.
     */
    public function testTheTextIsCheckedBeforeTheRules(): void
    {
        $this->charsets( [ 'cust.name' => 'utf8mb3', 'cust.shortname' => 'utf8mb3',
            'company_registration_detail.registeredName' => 'latin1' ] );

        $before = $this->state();

        $this->api()->postJson( self::BASE . '/member', [ 'name' => 'Łódź IX 🚀', 'shortname' => 'inex🚀', 'type' => 'none' ] )
            ->assertStatus( 422 )
            ->assertExactJson( [
                'message' => 'The database of this installation cannot store characters sent in name, shortname. Nothing was created.',
                'reason'  => 'unsupported_characters',
                'errors'  => [
                    'name'      => [ 'The name contains characters the database cannot store in cust.name (utf8mb3): U+1F680; '
                        . 'in company_registration_detail.registeredName (latin1): U+0141, U+017A, U+1F680. Characters outside '
                        . 'the Basic Multilingual Plane, such as emoji, are not supported by this installation. A latin1 column '
                        . 'holds the characters of Windows-1252 only.' ],
                    'shortname' => [ 'The shortname contains characters the database cannot store in cust.shortname (utf8mb3): '
                        . 'U+1F680. Characters outside the Basic Multilingual Plane, such as emoji, are not supported by this installation.' ],
                ],
            ] );

        $this->assertEquals( $before, $this->state() );
    }

    /**
     * An onboarding order names the fields of its sections, and records no reference: the
     * caller can send the order again, corrected, with the same reference.
     */
    public function testAnOnboardingOrderNamesTheFieldsOfItsSections(): void
    {
        $this->charsets( [ 'cust.name' => 'utf8mb3', 'user.name' => 'utf8mb3', 'virtualinterface.description' => 'utf8mb3',
            'provisioning_references.reference' => 'utf8mb4' ] );

        $before = $this->state();

        $this->api()->postJson( self::BASE . '/onboarding', [
            'reference'  => 'order-🚀-1',
            'member'     => [ 'name' => 'Rocket 🚀 Networks' ],
            'user'       => [ 'name' => 'Ann 🚀' ],
            'connection' => [ 'description' => 'Port 🚀' ],
        ] )
            ->assertStatus( 422 )
            ->assertJsonPath( 'reason', 'unsupported_characters' )
            ->assertJsonPath( 'message', 'The database of this installation cannot store characters sent in member.name, user.name, '
                . 'connection.description. Nothing was created.' );

        $this->assertEquals( $before, $this->state() );
    }

    /**
     * A move is a change, and says so.
     */
    public function testAMoveSaysNothingWasChanged(): void
    {
        $this->charsets( [ 'physicalinterface.notes' => 'utf8mb3' ] );

        $pi = (int)DB::table( 'physicalinterface' )->value( 'id' );

        $this->api()->postJson( self::BASE . "/physical-interface/{$pi}/move", [ 'notes' => 'Moved 🚀' ] )
            ->assertStatus( 422 )
            ->assertJsonPath( 'message', 'The database of this installation cannot store characters sent in notes. Nothing was changed.' );
    }

    // --------------------------------------------------------- with the database's own

    /**
     * company_billing_detail and company_registration_detail are latin1 on MySQL and MariaDB:
     * besides emoji, they cannot store "Ł", "ź" or Cyrillic. Refused, with what latin1 holds
     * left alone - "ó" and "€" are in it.
     */
    public function testBillingDetailsLatin1CannotHoldAreRefused(): void
    {
        $cust   = $this->createMember( 'unstorlatin' );
        $before = $this->details( $cust );

        foreach( [ 'Ł', "\u{80}", '🚀' ] as $char ) {
            $this->assertNotSame( self::STORED, $this->probeText( 'company_billing_detail', 'notes', $cust->company_billing_details_id, $char ),
                sprintf( 'latin1 cannot store U+%04X', mb_ord( $char ) ) );
        }

        $this->api()->patchJson( self::BASE . "/member/{$cust->id}/billing-registration", [
            'registeredName'  => 'Łódź Internet Exchange',
            'billingTownCity' => 'Kraków',
            'billingNotes'    => 'Paid 🚀, 100 €',
        ] )
            ->assertStatus( 422 )
            ->assertExactJson( [
                'message' => 'The database of this installation cannot store characters sent in registeredName, billingNotes. '
                    . 'Nothing was changed.',
                'reason'  => 'unsupported_characters',
                'errors'  => [
                    'registeredName' => [ 'The registeredName contains characters the database cannot store in '
                        . 'company_registration_detail.registeredName (latin1): U+0141, U+017A. A latin1 column holds the characters '
                        . 'of Windows-1252 only.' ],
                    'billingNotes'   => [ 'The billingNotes contains characters the database cannot store in '
                        . 'company_billing_detail.notes (latin1): U+1F680. A latin1 column holds the characters of Windows-1252 only.' ],
                ],
            ] );

        $this->assertEquals( $before, $this->details( $cust ) );
    }

    /**
     * What latin1 holds - Windows-1252, and the five C1 controls MySQL maps to the bytes
     * Windows-1252 leaves undefined - is written and read back as sent: the check is not
     * stricter than the database.
     */
    public function testWhatLatin1HoldsIsStoredAsSent(): void
    {
        $cust  = $this->createMember( 'unstorlatinok' );
        $iso   = implode( '', array_map( fn( int $cp ): string => mb_chr( $cp, 'UTF-8' ), range( 0xA0, 0xFF ) ) );
        $notes = "Müller {$iso} " . StorableTextTest::LATIN1_BEYOND_ISO_8859_1;

        $this->assertSame( self::STORED, $this->probeText( 'company_billing_detail', 'notes', $cust->company_billing_details_id, $notes ) );

        $this->api()->patchJson( self::BASE . "/member/{$cust->id}/billing-registration", [
            'registeredName' => 'Café Ñandú', 'billingNotes' => $notes,
        ] )->assertOk();

        [ $registration, $billing ] = $this->details( $cust );

        $this->assertSame( 'Café Ñandú', $registration[ 'registeredName' ] );
        $this->assertSame( $notes, $billing[ 'notes' ] );
    }

    /**
     * A new member's name is copied to its registered name, which is latin1: a name such as
     * "Łódź IX" is refused when the member is created - a change of the name later is not
     * copied, and accepted.
     */
    public function testANewMembersNameHasToFitItsRegisteredName(): void
    {
        $before = $this->state();

        $this->api()->postJson( self::BASE . '/member', [
            'name' => 'Łódź IX', 'shortname' => 'lodzix', 'abbreviatedName' => 'lodzix', 'type' => Customer::TYPE_FULL,
            'status' => Customer::STATUS_NORMAL, 'datejoin' => '2026-01-01', 'autsys' => 65558,
            'peeringemail' => 'peering@example.com', 'nocemail' => 'noc@example.com',
        ] )
            ->assertStatus( 422 )
            ->assertJsonPath( 'reason', 'unsupported_characters' )
            ->assertJsonPath( 'errors.name.0', 'The name contains characters the database cannot store in '
                . 'company_registration_detail.registeredName (latin1): U+0141, U+017A. A latin1 column holds the characters of '
                . 'Windows-1252 only.' );

        $this->assertEquals( $before, $this->state() );

        $cust = $this->createMember( 'lodzix' );

        $this->api()->patchJson( self::BASE . "/member/{$cust->id}", [ 'name' => 'Łódź IX' ] )
            ->assertOk()
            ->assertJsonPath( 'member.name', 'Łódź IX' );
    }

    /**
     * A cust_notes in utf8mb3 - converted for the test, as MySQL has it and a MariaDB with
     * UTF8_IS_UTF8MB3: the database does not store an emoji as sent - MySQL refuses it, MariaDB
     * stores `?` - and the check, reading the character set from the database, refuses it first.
     */
    public function testANoteInUtf8mb3(): void
    {
        $this->convertColumns( 'cust_notes', [ 'title', 'note' ], 'utf8mb3' );

        Mail::fake();

        $this->assertSame( 'utf8mb3', app( ColumnCharsets::class )->of( 'cust_notes.title' ) );

        $id = (int)DB::table( 'cust_notes' )->insertGetId( [ 'customer_id' => 2, 'private' => 1, 'title' => 'Before',
            'note' => 'Text', 'created_at' => now(), 'updated_at' => now() ] );

        $this->assertContains( $this->probeText( 'cust_notes', 'title', $id, 'Emoji 🚀' ), [ self::REFUSED, self::REPLACED ] );

        $before = $this->state();

        $this->postNote( [ 'title' => 'Emoji 🚀', 'note' => 'Text' ] )
            ->assertStatus( 422 )
            ->assertJsonPath( 'reason', 'unsupported_characters' )
            ->assertJsonPath( 'errors.title.0', 'The title contains characters the database cannot store in cust_notes.title '
                . '(utf8mb3): U+1F680. Characters outside the Basic Multilingual Plane, such as emoji, are not supported by this installation.' );

        $this->assertEquals( $before, $this->state() );
        Mail::assertNothingSent();

        $this->postNote( [ 'title' => 'Łódź', 'note' => 'Москва 東京' ] )->assertCreated()->assertJsonPath( 'note.note', 'Москва 東京' );
    }

    /**
     * A cust_notes in utf8mb4 - converted for the test, as a MariaDB with an empty old_mode
     * has it: an emoji is stored, and answered, as sent.
     */
    public function testANoteInUtf8mb4(): void
    {
        $this->convertColumns( 'cust_notes', [ 'title', 'note' ], 'utf8mb4' );

        Mail::fake();

        $this->assertSame( 'utf8mb4', app( ColumnCharsets::class )->of( 'cust_notes.note' ) );

        $sent = [ 'title' => 'Emoji 🚀', 'note' => "Launched\n\n🚀 at noon" ];
        $id   = $this->postNote( $sent )->assertCreated()->assertJsonPath( 'note.title', $sent[ 'title' ] )->json( 'note.id' );

        $this->assertSame( $sent[ 'note' ], CustomerNote::findOrFail( $id )->note );

        $this->api()->patchJson( self::BASE . "/note/{$id}", [ 'note' => '🛰 landed' ] )->assertOk()->assertJsonPath( 'note.note', '🛰 landed' );
    }

    // ------------------------------------------------------------------- the safety net

    /**
     * Text the check lets through - the character set is not known to it, or the field not
     * declared - and the database refuses, as MySQL 8 does: 422 by the safety net, naming the
     * fields with such characters, and nothing written. MariaDB refuses nothing and stores `?`,
     * which only the check prevents.
     */
    public function testTheSafetyNetAnswersWhatTheDatabaseRefuses(): void
    {
        $cust = $this->createMember( 'unstornet' );

        // the check sees a column which can store anything
        $this->charsets( [ 'company_billing_detail.notes' => 'utf8mb4' ] );

        $probe  = $this->probeText( 'company_billing_detail', 'notes', $cust->company_billing_details_id, 'Paid 🚀' );
        $before = $this->details( $cust );

        $response = $this->api()->patchJson( self::BASE . "/member/{$cust->id}/billing-registration", [ 'billingNotes' => 'Paid 🚀' ] );

        if( $probe === self::REFUSED ) {
            $response->assertStatus( 422 )->assertExactJson( [
                'message' => 'The database of this installation cannot store characters sent in billingNotes. Nothing was changed.',
                'reason'  => 'unsupported_characters',
                'errors'  => [ 'billingNotes' => [ 'The billingNotes contains characters the database could not store.' ] ],
            ] );

            $this->assertEquals( $before, $this->details( $cust ) );
        } else {
            $this->assertSame( self::REPLACED, $probe );

            $response->assertOk();
            $this->assertSame( 'Paid ?', $this->details( $cust )[ 1 ][ 'notes' ] );
        }
    }

    /**
     * The same, end to end on either database: the statement is refused as MySQL 8 refuses it.
     * The transaction is rolled back, nobody is notified, and the log has a line without the
     * statement and its values.
     *
     * The check sees columns which can store anything: cust_notes is utf8mb3 on MySQL, and the
     * check would refuse the note there before the safety net is reached.
     */
    public function testTheSafetyNetRollsBackAndLogsNoValues(): void
    {
        Mail::fake();
        Log::spy();

        $this->charsets( [ 'cust_notes.title' => 'utf8mb4', 'cust_notes.note' => 'utf8mb4' ] );

        CustomerNote::creating( fn() => throw UnsupportedCharactersTest::refusal() );

        $before = $this->state();

        $this->postNote( [ 'title' => 'Emoji 🚀', 'note' => 'secret text of the note' ] )
            ->assertStatus( 422 )
            ->assertExactJson( [
                'message' => 'The database of this installation cannot store characters sent in title. Nothing was changed.',
                'reason'  => 'unsupported_characters',
                'errors'  => [ 'title' => [ 'The title contains characters the database could not store.' ] ],
            ] );

        // where no field of the request explains it, it stays a 500 - logged the same way
        $this->postNote( [ 'title' => 'Plain', 'note' => 'secret text of the note' ] )->assertStatus( 500 );

        $this->assertEquals( $before, $this->state() );
        Mail::assertNothingSent();

        // two lines, and not the handler's own report besides, which would have the statement and its values
        Log::shouldHaveReceived( 'error' )->twice();
        Log::shouldHaveReceived( 'error' )->twice()->withArgs( fn( string $message ): bool =>
            str_starts_with( $message, 'Provisioning API: api-v4-provisioning@note-store - the database refused characters' )
            && !str_contains( $message, 'secret' ) && !str_contains( $message, 'insert' ) );
    }
}
