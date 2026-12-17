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

use Illuminate\Support\Facades\Mail;

use IXP\Http\Requests\Request;
use IXP\Models\Contact;
use IXP\Models\User;

use Tests\TestCase;
use Tests\Trait\SetsTrustedProxy;

/**
 * The provisioning API behind a reverse proxy, and under another host name: what the
 * documentation says about TRUSTED_PROXIES, TRUSTED_HEADERS and TRUSTED_HOSTS.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class ProxyAndHostTest extends TestCase
{
    use SetsTrustedProxy;

    private const string URL = '/admin/api/v4/provisioning/ping';

    #[\Override]
    public function tearDown(): void
    {
        // trusted proxies and hosts are static on the request class
        Request::setTrustedProxies( [], 0 );
        Request::setTrustedHosts( [] );

        parent::tearDown();
    }

    private function pingFrom( string $remoteAddr, string $forwardedFor )
    {
        return $this->withServerVariables( [ 'REMOTE_ADDR' => $remoteAddr ] )
            ->getJson( self::URL, [ 'X-IXP-Manager-API-Key' => self::API_KEY_SUPERUSER, 'X-Forwarded-For' => $forwardedFor ] );
    }

    /**
     * Without TRUSTED_PROXIES the allow-list sees the address which connected: a forwarded
     * address is ignored, whoever sends it - even with `for` in TRUSTED_HEADERS.
     */
    public function test_without_trusted_proxies_the_connecting_address_is_checked(): void
    {
        // set here, not taken from the environment the tests run in
        $this->defineTrustedProxies( null )->defineTrustedHeaders( 'for' );

        config( [ 'ixp_api.provisioning.allowed_ips' => '192.0.2.10' ] );

        $this->pingFrom( '203.0.113.5', '192.0.2.10' )->assertForbidden();
        $this->pingFrom( '192.0.2.10', '203.0.113.5' )->assertOk();
    }

    /**
     * With the proxy listed in TRUSTED_PROXIES, the allow-list sees the client address the
     * proxy forwards - and the proxy's own address no longer passes for it.
     */
    public function test_behind_a_trusted_proxy_the_client_address_is_checked(): void
    {
        $this->defineTrustedProxies( '203.0.113.5' )->defineTrustedHeaders( 'for' );

        config( [ 'ixp_api.provisioning.allowed_ips' => '192.0.2.10' ] );

        $this->pingFrom( '203.0.113.5', '192.0.2.10' )->assertOk();
        $this->pingFrom( '203.0.113.5', '198.51.100.7' )->assertForbidden();

        // a caller which reaches IXP Manager without the proxy cannot forward an address
        $this->pingFrom( '198.51.100.7', '192.0.2.10' )->assertForbidden();

        config( [ 'ixp_api.provisioning.allowed_ips' => '203.0.113.5' ] );

        $this->pingFrom( '203.0.113.5', '198.51.100.7' )->assertForbidden();
    }

    /**
     * TRUSTED_PROXIES=* trusts whichever host connects. Where IXP Manager can be reached
     * without the proxy, anybody can claim an allowed address - which the documentation warns of.
     */
    public function test_trusting_every_proxy_lets_a_direct_caller_claim_an_address(): void
    {
        $this->defineTrustedProxies( '*' )->defineTrustedHeaders( 'for' );

        config( [ 'ixp_api.provisioning.allowed_ips' => '192.0.2.10' ] );

        $this->pingFrom( '198.51.100.7', '192.0.2.10' )->assertOk();
    }

    /**
     * Outside local development, a request for a host name which is neither APP_URL's nor in
     * TRUSTED_HOSTS is refused with 400, and changes nothing.
     */
    public function test_a_host_name_must_be_trusted(): void
    {
        $this->app[ 'env' ] = 'production';

        config( [ 'app.url' => 'https://ixp.example.com', 'trusthosts.hosts' => 'ixp-internal.example.com' ] );

        $key = [ 'X-IXP-Manager-API-Key' => self::API_KEY_SUPERUSER ];

        $this->getJson( 'https://ixp.example.com' . self::URL, $key )->assertOk();
        $this->getJson( 'https://ixp-internal.example.com' . self::URL, $key )->assertOk();
        $this->getJson( 'https://other.example.com' . self::URL, $key )->assertStatus( 400 );

        $this->patchJson( 'https://other.example.com/admin/api/v4/provisioning/contact/2', [ 'position' => 'Untrusted host' ], $key )
            ->assertStatus( 400 );

        $this->assertNotSame( 'Untrusted host', Contact::findOrFail( 2 )->position );
    }

    /**
     * The link to set a password in the welcome email starts with APP_URL - scheme included -
     * whatever host and scheme the calling system used: the person it is mailed to cannot reach
     * an internal name.
     *
     * Regression test: the link was built from the request, and pointed to the internal name.
     */
    public function test_links_in_mails_start_with_app_url(): void
    {
        $this->app[ 'env' ] = 'production';

        config( [
            'app.url'          => 'https://ixp.example.com',
            'trusthosts.hosts' => 'ixp-internal.example.com',
            'mail.default'     => 'array',
        ] );

        $this->postJson( 'http://ixp-internal.example.com/admin/api/v4/provisioning/member/2/user', [
            'name'      => 'Host Test User',
            'username'  => 'provhosttest',
            'email'     => 'provhosttest@example.com',
            'privs'     => User::AUTH_CUSTUSER,
        ], [ 'X-IXP-Manager-API-Key' => self::API_KEY_SUPERUSER ] )
            ->assertStatus( 201 )
            ->assertJsonPath( 'welcome_email', 'sent' );

        $messages = Mail::mailer( 'array' )->getSymfonyTransport()->messages();

        $this->assertCount( 1, $messages );

        $html = (string)$messages->first()->getOriginalMessage()->getHtmlBody();

        $this->assertStringContainsString( 'https://ixp.example.com/password/reset/', $html );
        $this->assertStringNotContainsString( 'ixp-internal.example.com', $html );
    }
}
