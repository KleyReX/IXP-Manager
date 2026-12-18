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

namespace Tests\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;

use IXP\Models\{
    AppPassword,
    Log,
    User
};

use Tests\TestCase;

/**
 * The change log (Observable) records what a model hides from serialisation - a password hash -
 * as hidden, not by value.
 *
 * Observable does not register its listeners in a console process, which a test is; the tests
 * register the same calls on the same events.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Models
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class ChangeLogHiddenAttributesTest extends TestCase
{
    /**
     * Log a model's changes as Observable::bootObservable() does outside the console.
     *
     * @param  class-string<Model>  $class
     */
    private function logChangesOf( string $class ): void
    {
        $class::saved( function( Model $model ) use ( $class ) {
            $class::logChange( $model, $model->wasRecentlyCreated ? Log::ACTION_CREATED : Log::ACTION_UPDATED );
        } );
    }

    private function lastLog(): Log
    {
        return Log::orderByDesc( 'id' )->firstOrFail();
    }

    public function test_a_password_change_is_logged_without_the_hash(): void
    {
        $this->logChangesOf( User::class );

        $user = $this->getCustUser();
        $old  = $user->password;

        $user->password = Hash::make( 'a new password for the change log test' );
        $user->name     = 'Change Log Test';
        $user->save();

        $models = $this->lastLog()->models;

        foreach( [ 'new', 'old', 'changed' ] as $part ) {
            $this->assertArrayHasKey( 'password', $models[ $part ], "{$part}: the change itself is recorded" );
            $this->assertSame( Log::HIDDEN, $models[ $part ][ 'password' ], $part );
        }

        $this->assertSame( 'Change Log Test', $models[ 'new' ][ 'name' ] );
        $this->assertStringNotContainsString( $old, json_encode( $models ) );
        $this->assertStringNotContainsString( $user->password, json_encode( $models ) );
        $this->assertStringNotContainsString( '$2y$', json_encode( $models ) );
    }

    public function test_a_new_user_is_logged_without_the_hash(): void
    {
        $this->logChangesOf( User::class );

        $user = new User();
        $user->custid   = 1;
        $user->username = 'changelogtest';
        $user->name     = 'Change Log Test';
        $user->email    = 'changelogtest@example.com';
        $user->password = Hash::make( 'another password for the change log test' );
        $user->disabled = 0;
        $user->save();

        $log = $this->lastLog();

        $this->assertSame( Log::ACTION_CREATED, $log->action );
        $this->assertSame( Log::HIDDEN, $log->models[ 'new' ][ 'password' ] );
        $this->assertStringNotContainsString( '$2y$', json_encode( $log->models ) );
        $this->assertStringNotContainsString( '$2y$', $log->message );
    }

    public function test_a_new_app_password_is_logged_without_the_hash_and_the_salt(): void
    {
        $this->logChangesOf( AppPassword::class );

        // as AppPasswordController::doStore() creates a sha256 app password
        $ap = new AppPassword();
        $ap->user_id     = $this->getCustUser()->id;
        $ap->salt        = bin2hex( random_bytes( 32 ) );
        $ap->password    = hash( 'sha256', 'an app password for the change log test' . $ap->salt );
        $ap->expires     = now()->addMonth();
        $ap->description = 'Change log test';
        $ap->save();

        $log    = $this->lastLog();
        $models = $log->models;

        foreach( [ 'password', 'salt' ] as $attribute ) {
            $this->assertSame( Log::HIDDEN, $models[ 'new' ][ $attribute ], $attribute );
            $this->assertStringNotContainsString( $ap->$attribute, json_encode( $models ), $attribute );
            $this->assertStringNotContainsString( $ap->$attribute, (string) $log->message, $attribute );
            $this->assertArrayNotHasKey( $attribute, $ap->toArray(), $attribute );
        }

        $this->assertSame( 'Change log test', $models[ 'new' ][ 'description' ] );
    }
}
