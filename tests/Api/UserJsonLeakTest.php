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

namespace Tests\Api;

use Illuminate\Support\Facades\Schema;

use IXP\Models\{
    Customer,
    CustomerToUser,
    User
};

use Tests\TestCase;

/**
 * What the user endpoints of API v4 return: `user/json` the users without their password hash,
 * `user/formatted` the hash its templates exist to hand to console servers and RADIUS.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class UserJsonLeakTest extends TestCase
{
    /**
     * The columns user/json returns, as UserController::json() names them.
     */
    private const array JSON_FIELDS = [
        'id', 'custid', 'username', 'email', 'name', 'authorisedMobile', 'uid', 'disabled',
        'peeringdb_id', 'created_at', 'updated_at',
    ];

    /**
     * The columns of the user table user/json leaves out.
     */
    private const array JSON_OMITTED = [
        'password', 'lastupdatedby', 'creator', 'extra_attributes', 'prefs', 'password_fail_count',
        'no_login_until', 'password_last_fail_at', 'logins_throttled_notified_at',
    ];

    public function test_the_user_endpoint_does_not_return_password_hashes(): void
    {
        $response = $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->get( '/admin/api/v4/user/json' );

        $response->assertStatus( 200 );

        $users = $response->json();

        $this->assertNotEmpty( $users, 'without users this test proves nothing' );

        foreach( $users as $user ) {
            $this->assertArrayNotHasKey( 'password', $user );
        }

        // and not anywhere in the raw body either - a differently named key would still leak
        $this->assertStringNotContainsString( '$2y$', $response->getContent(), 'bcrypt hash in the response body' );
    }

    /**
     * user/json returns the columns it names, and only those: not the password hash, nor
     * lastupdatedby, creator, extra_attributes, prefs or the login lockout state. And every user
     * once - one linked to two members included, whom the join with customer_to_users finds
     * twice.
     */
    public function test_the_user_endpoint_returns_the_documented_fields(): void
    {
        $user = $this->getCustUser();

        $c2u              = new CustomerToUser();
        $c2u->customer_id = Customer::whereNotIn( 'id', $user->customers()->pluck( 'cust.id' ) )->orderBy( 'id' )->firstOrFail()->id;
        $c2u->user_id     = $user->id;
        $c2u->privs       = User::AUTH_CUSTUSER;
        $c2u->save();

        $this->assertSame( 2, $user->customers()->count() );

        $users = $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->get( '/admin/api/v4/user/json' )
            ->assertStatus( 200 )
            ->json();

        $this->assertNotEmpty( $users, 'without users this test proves nothing' );

        foreach( $users as $user ) {
            $this->assertEqualsCanonicalizing( self::JSON_FIELDS, array_keys( $user ) );
        }

        $this->assertSame( User::count(), count( $users ) );
        $this->assertEqualsCanonicalizing( User::pluck( 'id' )->all(), array_column( $users, 'id' ) );

        $this->assertEqualsCanonicalizing( array_merge( self::JSON_FIELDS, self::JSON_OMITTED ), Schema::getColumnListing( 'user' ),
            'the user table has changed: decide whether user/json returns the new column, and say so in UserController::json()' );
    }

    /**
     * The guard belongs on the model, so that anything serialising a user is covered - not
     * only this one endpoint.
     */
    public function test_serialising_a_user_never_includes_the_password(): void
    {
        $user = User::firstOrFail();

        $this->assertNotEmpty( $user->password, 'the test user has no password' );

        $this->assertArrayNotHasKey( 'password', $user->toArray() );
        $this->assertStringNotContainsString( '$2y$', $user->toJson() );
        $this->assertStringNotContainsString( '$2y$', json_encode( [ 'user' => $user ] ) );
    }

    /**
     * Direct access must keep working: authentication reads it through getAuthPassword(), and
     * the console server and RADIUS templates under resources/views/api/v4/user/formatted/
     * emit it deliberately. $hidden affects serialisation only - this asserts that boundary.
     */
    public function test_direct_access_to_the_password_still_works(): void
    {
        $user = User::firstOrFail();

        $this->assertNotEmpty( $user->password );
        $this->assertSame( $user->password, $user->getAuthPassword() );
    }

    /**
     * The formatted endpoint exists to hand password hashes to console servers. It must not
     * have been broken by hiding the attribute: each user's entry carries that user's hash.
     */
    public function test_the_formatted_endpoint_still_emits_what_it_is_for(): void
    {
        $user = $this->getSuperUser();

        $this->assertStringStartsWith( '$2y$', $user->password, 'the test user has no bcrypt hash' );

        $body = $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->get( '/admin/api/v4/user/formatted?users=' . $user->username )
            ->assertStatus( 200 )
            ->getContent();

        $this->assertStringContainsString( "user={$user->username} {", $body );
        $this->assertStringContainsString( 'login = des "' . $user->password . '"', $body );
        $this->assertStringContainsString( 'pap = des "' . $user->password . '"', $body );
        $this->assertStringNotContainsString( 'des "$2y"', $body, 'an entry without its hash' );
    }
}
