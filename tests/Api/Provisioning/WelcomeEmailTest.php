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

use RuntimeException;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;

use IXP\Events\User\UserCreated as UserCreatedEvent;
use IXP\Mail\User\UserCreated as UserCreatedMailable;
use IXP\Models\{
    Customer,
    CustomerToUser,
    IPv4Address,
    User,
    VirtualInterface
};

use Tests\Api\Provisioning\Concerns\{
    BreaksTheMailServer,
    ProvisionsConnections
};
use Tests\TestCase;

/**
 * The welcome email of a user created by POST member/{cust}/user and POST onboarding: sent once
 * the user has been committed, and `welcome_email` in the answer saying what became of it - a
 * mail which fails is reported, never a 500 for a user who exists.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class WelcomeEmailTest extends TestCase
{
    use BreaksTheMailServer;
    use ProvisionsConnections;

    private const string PREFIX = 'welctest';

    private function member( string $suffix ): Customer
    {
        $id = $this->provisioning( 'POST', 'member', [
            'name'              => "Welcome Email Test {$suffix}",
            'shortname'         => self::PREFIX . $suffix,
            'abbreviatedName'   => self::PREFIX . $suffix,
            'type'              => Customer::TYPE_FULL,
            'status'            => Customer::STATUS_NORMAL,
            'datejoin'          => '2026-01-01',
            'autsys'            => 65552,
        ] )->assertStatus( 201 )->json( 'member.id' );

        return Customer::findOrFail( $id );
    }

    private function createUser( Customer $cust, string $suffix, array $overrides = [] ): TestResponse
    {
        return $this->provisioning( 'POST', "member/{$cust->id}/user", array_merge( [
            'name'      => 'Welcome Email Test User',
            'username'  => self::PREFIX . $suffix,
            'email'     => self::PREFIX . "{$suffix}@example.com",
            'privs'     => User::AUTH_CUSTUSER,
        ], $overrides ) );
    }

    /**
     * An onboarding order with a user and a connection.
     */
    private function order( string $suffix, array $overrides = [] ): array
    {
        $sp   = $this->freePort( 1 );
        $vlan = IPv4Address::whereDoesntHave( 'vlanInterface' )
            ->whereHas( 'vlan', fn( $q ) => $q->where( 'infrastructureid', $sp->switcher?->infrastructure ) )
            ->value( 'vlanid' );

        return array_replace_recursive( [
            'reference'  => self::PREFIX . "-{$suffix}",
            'member'     => [
                'name'              => "Welcome Email Test {$suffix}",
                'shortname'         => self::PREFIX . $suffix,
                'abbreviatedName'   => self::PREFIX . $suffix,
                'type'              => Customer::TYPE_FULL,
                'status'            => Customer::STATUS_NORMAL,
                'datejoin'          => '2026-01-01',
                'autsys'            => 65552,
            ],
            'user'       => [
                'name'      => 'Welcome Email Test User',
                'username'  => self::PREFIX . "{$suffix}user",
                'email'     => self::PREFIX . "{$suffix}@example.com",
                'privs'     => User::AUTH_CUSTUSER,
            ],
            'connection' => [
                'vlanid'        => $vlan,
                'switch'        => $sp->switchid,
                'switchportid'  => $sp->id,
                'speed'         => 10000,
                'ipv4enabled'   => true,
                'ipv4address'   => 'auto',
                'ipv4hostname'  => 'welctest.example.com',
                'ipv6enabled'   => false,
            ],
        ], $overrides );
    }

    private function onboard( array $order ): TestResponse
    {
        return $this->provisioning( 'POST', 'onboarding', $order );
    }

    // ------------------------------------------------------------- POST member/{cust}/user

    public function testANewUserIsSentTheWelcomeEmail(): void
    {
        Mail::fake();

        $cust = $this->member( 'sent' );

        $this->createUser( $cust, 'sent' )
            ->assertStatus( 201 )
            ->assertJsonPath( 'user.username', self::PREFIX . 'sent' )
            ->assertJsonPath( 'welcome_email', 'sent' );

        Mail::assertSent( UserCreatedMailable::class, fn( UserCreatedMailable $m ) =>
            $m->hasTo( self::PREFIX . 'sent@example.com' ) && !$m->resend );
    }

    /**
     * A mail server which refuses the mail leaves the user created: the answer is the 201 for
     * that user, with the failure in `welcome_email` and in the log.
     *
     * Regression test: the mail was sent unguarded after the commit, and the answer was a 500 -
     * whose retry then found the username taken.
     */
    public function testAMailServerFailureLeavesTheUserCreated(): void
    {
        $cust = $this->member( 'fail' );

        $this->breakTheMailServer();
        Log::spy();

        $id = $this->createUser( $cust, 'fail' )
            ->assertStatus( 201 )
            ->assertJsonPath( 'user.username', self::PREFIX . 'fail' )
            ->assertJsonPath( 'welcome_email', 'failed' )
            ->json( 'user.id' );

        $this->assertNotNull( User::find( $id ) );
        $this->assertTrue( CustomerToUser::where( 'customer_id', $cust->id )->where( 'user_id', $id )->exists() );

        Log::shouldHaveReceived( 'error' )->once()->withArgs( fn( string $message, array $context = [] ) =>
            str_contains( $message, 'sending the welcome email to user ' . self::PREFIX . 'fail' )
            && str_contains( $message, 'Connection refused' )
            && ( $context[ 'exception' ] ?? null ) instanceof \Throwable );
    }

    /**
     * Any failure after the commit is caught, not only the mailer's: a listener which throws
     * something else leaves the user created as well.
     */
    public function testAnyFailureOfTheMailIsCaught(): void
    {
        $cust = $this->member( 'throw' );

        Event::listen( UserCreatedEvent::class, fn() => throw new RuntimeException( 'listener failed' ) );

        $this->createUser( $cust, 'throw' )
            ->assertStatus( 201 )
            ->assertJsonPath( 'welcome_email', 'failed' );

        $this->assertNotNull( User::where( 'username', self::PREFIX . 'throw' )->first() );
    }

    // ------------------------------------------------------------- POST onboarding

    public function testAnOnboardedUserIsSentTheWelcomeEmail(): void
    {
        Mail::fake();

        $this->onboard( $this->order( 'onb' ) )
            ->assertStatus( 201 )
            ->assertJsonPath( 'welcome_email', 'sent' );

        Mail::assertSent( UserCreatedMailable::class, fn( UserCreatedMailable $m ) =>
            $m->hasTo( self::PREFIX . 'onb@example.com' ) && !$m->resend );
    }

    /**
     * An order without a user sends nothing, and says so with null.
     */
    public function testAnOrderWithoutAUserHasNoWelcomeEmail(): void
    {
        Mail::fake();

        $order = $this->order( 'nouser' );
        unset( $order[ 'user' ], $order[ 'connection' ] );

        $this->onboard( $order )
            ->assertStatus( 201 )
            ->assertJsonPath( 'user', null )
            ->assertJsonPath( 'welcome_email', null );

        Mail::assertNothingSent();
    }

    /**
     * A mail server which refuses the mail leaves the whole order in place. Its repeat is the
     * replay: no further mail, and no `welcome_email`, since what became of the mail is not
     * kept.
     *
     * Regression test: the answer was a 500, and the repeat answered with the replay, which said
     * nothing about the mail that never went out.
     */
    public function testAMailServerFailureLeavesTheOrderInPlace(): void
    {
        $order = $this->order( 'onbfail' );

        $this->breakTheMailServer();

        $first = $this->onboard( $order )
            ->assertStatus( 201 )
            ->assertJsonPath( 'created', true )
            ->assertJsonPath( 'welcome_email', 'failed' );

        $cust = Customer::findOrFail( $first->json( 'member.id' ) );

        $this->assertNotNull( User::find( $first->json( 'user.id' ) ) );
        $this->assertNotNull( VirtualInterface::where( 'custid', $cust->id )->first() );

        Mail::fake();

        $this->onboard( $order )
            ->assertStatus( 200 )
            ->assertJsonPath( 'created', false )
            ->assertJsonPath( 'user.id', $first->json( 'user.id' ) )
            ->assertJsonMissingPath( 'welcome_email' );

        Mail::assertNothingSent();
    }

    /**
     * The welcome email issues a password reset token as it is built, so the mail - and not
     * only the event - went out.
     */
    public function testTheWelcomeEmailIssuesAPasswordResetToken(): void
    {
        $cust = $this->member( 'token' );

        $this->createUser( $cust, 'token' )->assertStatus( 201 )->assertJsonPath( 'welcome_email', 'sent' );

        $this->assertSame( 1, DB::table( 'password_resets' )->where( 'email', self::PREFIX . 'token@example.com' )->count() );
    }
}
