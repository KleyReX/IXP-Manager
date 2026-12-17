<?php
/*
 * Copyright (C) 2009 - 2026 Internet Neutral Exchange Association Company Limited By Guarantee.
 * All Rights Reserved.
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

namespace Tests\Http\Controllers\Api\V4\Customer\Note;

use Illuminate\Support\Facades\Mail;
use IXP\Models\CustomerNote;
use Tests\TestCase;

class CustomerNotesControllerTest extends TestCase
{
    private const string TITLE = 'AT&T <b>"peering"</b>';
    private const string NOTE  = "Moved to <new switch> & \"rack 4\"\n\n<script>alert(1)</script>";

    public function testCreateStoresTitleAndNoteAsSent(): void
    {
        Mail::fake();
        $cust = $this->getCustUser()->customer;

        $id = $this->actingAs( $this->getSuperUser() )
            ->post( route( 'customer-notes@create', [ 'cust' => $cust->id ] ), [ 'title' => self::TITLE, 'note' => self::NOTE ] )
            ->assertOk()
            ->json( 'noteid' );

        $cn = CustomerNote::findOrFail( $id );
        $this->assertSame( self::TITLE, $cn->title );
        $this->assertSame( self::NOTE,  $cn->note  );
    }

    public function testUpdateStoresTitleAndNoteAsSent(): void
    {
        Mail::fake();
        $cust = $this->getCustUser()->customer;
        $this->actingAs( $this->getSuperUser() );

        $id = $this->post( route( 'customer-notes@create', [ 'cust' => $cust->id ] ), [ 'title' => 'Original', 'note' => 'Original note' ] )
            ->assertOk()
            ->json( 'noteid' );

        $this->put( route( 'customer-notes@update', [ 'cn' => $id ] ), [ 'title' => self::TITLE, 'note' => self::NOTE ] )
            ->assertOk();

        $cn = CustomerNote::findOrFail( $id );
        $this->assertSame( self::TITLE, $cn->title );
        $this->assertSame( self::NOTE,  $cn->note  );

        // the edit dialog is filled from the get endpoint - saving it again unchanged must not alter the note
        $note = $this->get( route( 'customer-notes@get', [ 'cn' => $id ] ) )
            ->assertOk()
            ->json( 'note' );

        $this->put( route( 'customer-notes@update', [ 'cn' => $id ] ), [ 'title' => $note[ 'title' ], 'note' => $note[ 'note' ] ] )
            ->assertOk();

        $cn->refresh();
        $this->assertSame( self::TITLE, $cn->title );
        $this->assertSame( self::NOTE,  $cn->note  );
    }

    public function testTitleAndNoteAreEscapedOnOutput(): void
    {
        $cust = $this->getCustUser()->customer;

        $cn = new CustomerNote;
        $cn->title       = self::TITLE;
        $cn->note        = self::NOTE;
        $cn->private     = 1;
        $cn->customer_id = $cust->id;
        $cn->save();

        $this->actingAs( $this->getSuperUser() );

        $this->get( route( 'customer@overview', [ 'cust' => $cust->id, 'tab' => 'notes' ] ) )
            ->assertOk()
            ->assertSee( self::TITLE )
            ->assertDontSee( self::TITLE, false );

        $note = $this->get( route( 'customer-notes@get', [ 'cn' => $cn->id ] ) )
            ->assertOk()
            ->json( 'note' );

        $this->assertStringNotContainsString( '<script>',     $note[ 'note_parsedown' ] );
        $this->assertStringNotContainsString( '<new switch>', $note[ 'note_parsedown' ] );
    }
}
