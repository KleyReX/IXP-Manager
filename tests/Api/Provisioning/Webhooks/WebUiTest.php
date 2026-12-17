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

namespace Tests\Api\Provisioning\Webhooks;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

use IXP\Models\{
    Customer,
    CustomerNote,
    User,
    WebhookDelivery
};

use Tests\Api\Provisioning\Webhooks\Concerns\UsesWebhooks;
use Tests\TestCase;

/**
 * Changes made in the web UI - by staff, and by a member's own users - reach the receiver like
 * any other, and a receiver's trouble never reaches the user.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning\Webhooks
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class WebUiTest extends TestCase
{
    use UsesWebhooks;

    /**
     * A member created through the provisioning API, and the full form the web edit posts.
     */
    private function payload( string $shortname ): array
    {
        return [
            'name'              => "Webhook Web {$shortname}",
            'shortname'         => $shortname,
            'abbreviatedName'   => $shortname,
            'type'              => Customer::TYPE_FULL,
            'status'            => Customer::STATUS_NORMAL,
            'datejoin'          => '2026-01-01',
            'autsys'            => 65553,
            'maxprefixes'       => 100,
            'maxprefixesv6'     => 100,
            'peeringemail'      => 'peering@example.com',
            'nocemail'          => 'noc@example.com',
        ];
    }

    private function createMember( string $shortname ): Customer
    {
        $this->provisioning( 'POST', 'member', $this->payload( $shortname ) )->assertStatus( 201 );

        // headers persist across the requests of a test: the browser that follows has no key
        $this->flushHeaders();

        return Customer::where( 'shortname', $shortname )->firstOrFail();
    }

    private function provisioning( string $method, string $uri, array $data = [] )
    {
        return $this->provisioningWith( $method, $uri, $data );
    }

    /**
     * A superuser edits a member in the web UI: one member.updated, from the web, by that user,
     * delivered after the response.
     */
    public function testAStaffEditInTheWebUi(): void
    {
        $this->enableWebhooks();

        $cust = $this->createMember( 'whwebstaff' );

        $this->actingAs( $su = $this->getSuperUser() );

        $this->put( route( 'customer@update', [ 'cust' => $cust->id ] ), array_merge( $this->payload( 'whwebstaff' ), [
            'dateleave'     => '2026-12-31',
            'status'        => Customer::STATUS_NOTCONNECTED,
        ] ) )->assertStatus( 302 )->assertSessionHasNoErrors();

        $event = $this->onlyEnvelope( 'member.updated' );

        $this->assertSame( 'web', $event[ 'origin' ][ 'channel' ] );
        $this->assertSame( 'customer@update', $event[ 'origin' ][ 'route' ] );
        $this->assertNull( $event[ 'origin' ][ 'api_key_id' ] );
        $this->assertSame( $su->id, $event[ 'actor' ][ 'user_id' ] );
        $this->assertSame( User::AUTH_SUPERUSER, $event[ 'actor' ][ 'privs' ] );

        $this->assertEqualsCanonicalizing( [ '/status', '/dateleave', '/has_left' ], $this->changedPaths( $event ) );
        $this->assertSame( '2026-12-31', $event[ 'data' ][ 'dateleave' ] );

        Http::assertSent( fn( Request $r ) => $r->url() === self::URL
            && $r->header( 'X-IXP-Manager-Event' )[ 0 ] === 'member.updated'
            && $this->signedWith( $r ) );

        $this->assertSame( WebhookDelivery::STATUS_DELIVERED, WebhookDelivery::latest( 'id' )->firstOrFail()->status );
    }

    /**
     * A member's own administrator changes the NOC details on the dashboard: the event says so,
     * with the member's privilege.
     */
    public function testAMemberChangesItsOwnDetails(): void
    {
        $this->enableWebhooks();

        $admin = $this->getCustAdminUser();

        $this->actingAs( $admin );

        $this->post( route( 'dashboard@store-noc-details' ), [
            'nocphone'  => '+353 1 555 0100',
            'nocemail'  => 'noc-changed@example.com',
            'nochours'  => Customer::NOC_HOURS_24x7,
        ] )->assertStatus( 302 )->assertSessionHasNoErrors();

        $event = $this->onlyEnvelope( 'member.updated' );

        $this->assertSame( $admin->custid, $event[ 'resource' ][ 'id' ] );
        $this->assertSame( 'web', $event[ 'origin' ][ 'channel' ] );
        $this->assertSame( 'dashboard@store-noc-details', $event[ 'origin' ][ 'route' ] );
        $this->assertSame( $admin->id, $event[ 'actor' ][ 'user_id' ] );
        $this->assertSame( User::AUTH_CUSTADMIN, $event[ 'actor' ][ 'privs' ] );
        $this->assertContains( '/nocemail', $this->changedPaths( $event ) );
        $this->assertNotContains( '/lastupdatedby', $this->changedPaths( $event ), 'bookkeeping is not a change' );
    }

    /**
     * Tags set in the web UI: one member.updated naming the tag taken away and the tag set -
     * and none for the other member which carries the same tag. CustomerTagController::link()
     * deletes a tag link with the query builder, naming the tag before the member.
     */
    public function testTagsSetInTheWebUi(): void
    {
        $three = (int)\DB::table( 'cust_tag' )->insertGetId( [ 'tag' => 'test-tag3', 'display_as' => 'Test Tag3', 'internal_only' => 0 ] );

        $this->enableWebhooks();

        $this->actingAs( $this->getSuperUser() );

        $lookups = 0;

        \DB::listen( function( \Illuminate\Database\Events\QueryExecuted $q ) use ( &$lookups ) {
            $lookups += str_starts_with( $q->sql, 'select `customer_id` from `cust_to_cust_tag`' ) ? 1 : 0;
        } );

        // member 4 has tags 1 and 2, member 5 has tag 1 as well
        $this->post( route( 'customer-tag@link', [ 'cust' => 4 ] ), [ 'tags' => [ 2, $three ] ] )
            ->assertStatus( 302 )->assertSessionHasNoErrors();

        $this->assertSame( 0, $lookups, 'the delete names its member: the other members of the tag are not looked up' );

        $event = $this->onlyEnvelope( 'member.updated' );

        $this->assertSame( 4, $event[ 'resource' ][ 'id' ] );
        $this->assertSame( 'web', $event[ 'origin' ][ 'channel' ] );
        $this->assertSame( 'customer-tag@link', $event[ 'origin' ][ 'route' ] );
        $this->assertEqualsCanonicalizing( [ '/tags/1', "/tags/{$three}" ], $this->changedPaths( $event ) );
        $this->assertSame( [ 2, $three ], array_column( $event[ 'data' ][ 'tags' ], 'id' ) );
    }

    /**
     * Deleting a tag in the web UI takes it from every member which carried it: a member.updated
     * for each of them.
     */
    public function testATagDeletedInTheWebUi(): void
    {
        $this->enableWebhooks();

        $this->actingAs( $this->getSuperUser() );

        $this->delete( route( 'customer-tag@delete', [ 'id' => 1 ] ) )->assertStatus( 302 );

        $this->assertSame( 0, \DB::table( 'cust_tag' )->where( 'id', 1 )->count() );

        $events = $this->envelopes( 'member.updated' );

        $this->assertEqualsCanonicalizing( [ 4, 5 ], array_map( fn( array $e ) => $e[ 'resource' ][ 'id' ], $events ) );
        $this->assertSame( [ 'member.updated', 'member.updated' ], $this->eventTypes() );

        foreach( $events as $event ) {
            $this->assertSame( [ '/tags/1' ], $this->changedPaths( $event ) );
            $this->assertSame( 'test-tag1', $event[ 'changes' ][ 0 ][ 'old' ][ 'tag' ] );
        }
    }

    /**
     * The web UI writes some things through its own AJAX calls to admin/api/v4 - member notes,
     * for one. With the session that is a web change; the same call made with an API key is an
     * api change, and names the key.
     */
    public function testNotesFromTheWebUiAndFromAnApiKey(): void
    {
        $this->enableWebhooks();

        $this->actingAs( $su = $this->getSuperUser() );

        $this->postJson( '/admin/api/v4/customer-note/create/customer/2', [ 'title' => 'From the UI', 'note' => 'Hello', 'public' => 1 ] )
            ->assertOk();

        $event = $this->onlyEnvelope( 'note.created' );

        $this->assertSame( 'web', $event[ 'origin' ][ 'channel' ] );
        $this->assertSame( 'customer-notes@create', $event[ 'origin' ][ 'route' ] );
        $this->assertNull( $event[ 'origin' ][ 'api_key_id' ] );
        $this->assertSame( [ 'type' => 'note', 'id' => $event[ 'data' ][ 'id' ], 'member_id' => 2 ], $event[ 'resource' ] );
        $this->assertSame( 'From the UI', $event[ 'data' ][ 'title' ] );
        $this->assertFalse( $event[ 'data' ][ 'private' ] );

        $this->assertSame( [ 'note.created' ], $this->eventTypes(), 'the user preferences the call also saves are not an event' );

        // a script, not the browser: no logged-in user, only the key
        $this->app[ 'auth' ]->forgetGuards();

        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->postJson( '/admin/api/v4/customer-note/create/customer/2', [ 'title' => 'From a script', 'note' => 'Hi', 'public' => 1 ] )
            ->assertOk();

        $event = $this->envelopes( 'note.created' )[ 1 ];

        $this->assertSame( 'api', $event[ 'origin' ][ 'channel' ] );
        $this->assertSame( $this->apiKeyId(), $event[ 'origin' ][ 'api_key_id' ] );
        $this->assertSame( 'From a script', $event[ 'data' ][ 'title' ] );
    }

    /**
     * Notes marked private are shown to superusers only, and are not sent unless asked for
     * (IXP_WEBHOOKS_INCLUDE_PRIVATE_NOTES): to the receiver a private note does not exist - made
     * public, it is created; made private again, it is deleted.
     */
    public function testPrivateNotesAreLeftOutUnlessAskedFor(): void
    {
        $this->enableWebhooks( [], [ 'deliver_after_response' => false ] );

        $this->actingAs( $this->getSuperUser() );

        $this->postJson( '/admin/api/v4/customer-note/create/customer/2', [ 'title' => 'Internal', 'note' => 'Payment reminder sent', 'public' => 0 ] )
            ->assertOk();

        $this->assertSame( [], $this->eventTypes(), 'a private note is not announced' );

        $note = CustomerNote::latest( 'id' )->firstOrFail();

        $note->private = 0;
        $note->save();
        $this->flushWebhooks();

        $note->private = 1;
        $note->save();
        $this->flushWebhooks();

        $note->note = 'Edited while private';
        $note->save();
        $this->flushWebhooks();

        $note->delete();
        $this->flushWebhooks();

        $this->assertSame( [ 'note.created', 'note.deleted' ], $this->eventTypes() );
        $this->assertFalse( $this->onlyEnvelope( 'note.created' )[ 'data' ][ 'private' ] );
        $this->assertSame( 'Payment reminder sent', $this->onlyEnvelope( 'note.deleted' )[ 'data' ][ 'note' ] );
        $this->assertSame( $note->id, $this->onlyEnvelope( 'note.deleted' )[ 'resource' ][ 'id' ] );

        config()->set( 'ixp_api.webhooks.include_private_notes', true );

        $this->postJson( '/admin/api/v4/customer-note/create/customer/2', [ 'title' => 'Asked for', 'note' => 'Internal', 'public' => 0 ] )
            ->assertOk();

        $event = $this->envelopes( 'note.created' )[ 1 ];

        $this->assertSame( 'Asked for', $event[ 'data' ][ 'title' ] );
        $this->assertTrue( $event[ 'data' ][ 'private' ] );
    }

    /**
     * A browser session cannot pass its changes off as another key's by naming that key in the
     * header: only a key the request could have authenticated with - in full, and belonging to
     * the session's user - is the origin. Otherwise it is a web change, and a key skipped for
     * the endpoint does not withhold it.
     *
     * Regression test. The key used to be found by its token identifier alone, which is no
     * secret: a session plus `ixpm_<identifier>` recorded that key as the origin, and the change
     * was withheld from an endpoint which skips the key.
     */
    public function testASessionCannotNameAKeyAsTheOrigin(): void
    {
        $this->enableWebhooks( [ 'skip_api_keys' => (string)$this->apiKeyId() ] );

        $this->actingAs( $this->getSuperUser() );

        $named = [
            'the identifier of a key'              => 'ixpm_' . explode( '_', self::API_KEY_SUPERUSER )[ 1 ] . '_x',
            'the valid key of another user'        => self::API_KEY_CUSTUSER,
        ];

        foreach( array_values( $named ) as $i => $header ) {
            $this->withHeader( 'X-IXP-Manager-API-Key', $header )
                ->postJson( '/admin/api/v4/customer-note/create/customer/2', [ 'title' => "Named {$i}", 'note' => 'Hi', 'public' => 1 ] )
                ->assertOk();
        }

        foreach( array_keys( $named ) as $i => $case ) {
            $event = $this->envelopes( 'note.created' )[ $i ];

            $this->assertSame( 'web', $event[ 'origin' ][ 'channel' ], $case );
            $this->assertNull( $event[ 'origin' ][ 'api_key_id' ], $case );
            $this->assertNotSame( WebhookDelivery::STATUS_SKIPPED,
                WebhookDelivery::where( 'webhook_event_id', $event[ 'sequence' ] )->firstOrFail()->status, $case );
        }
    }

    /**
     * A key in the deprecated `apikey` parameter, where that is still allowed, is found where
     * ApiAuthenticate finds it.
     */
    public function testAKeyInTheDeprecatedParameterIsTheOrigin(): void
    {
        config( [ 'ixp_api.allow_apikeys_get_parameter' => true ] );

        $this->enableWebhooks();

        $this->postJson( '/admin/api/v4/customer-note/create/customer/2?apikey=' . self::API_KEY_SUPERUSER, [ 'title' => 'By parameter', 'note' => 'Hi', 'public' => 1 ] )
            ->assertOk();

        $event = $this->onlyEnvelope( 'note.created' );

        $this->assertSame( 'api', $event[ 'origin' ][ 'channel' ] );
        $this->assertSame( $this->apiKeyId(), $event[ 'origin' ][ 'api_key_id' ] );
    }

    /**
     * A browser request which happens to carry an API key header is still a web change: the
     * route takes no keys.
     */
    public function testAKeyHeaderOnAWebRouteIsStillWeb(): void
    {
        $this->enableWebhooks();

        $cust = $this->createMember( 'whwebkey' );

        $this->actingAs( $this->getSuperUser() );

        $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER )
            ->put( route( 'customer@update', [ 'cust' => $cust->id ] ), array_merge( $this->payload( 'whwebkey' ), [ 'maxprefixes' => 250 ] ) )
            ->assertStatus( 302 );

        $this->assertSame( 'web', $this->onlyEnvelope( 'member.updated' )[ 'origin' ][ 'channel' ] );
    }

    /**
     * IXP_WEBHOOKS_DELIVER_AFTER_RESPONSE=false: the request records its event and leaves the
     * delivery to the scheduler.
     */
    public function testDeliveryCanBeLeftToTheScheduler(): void
    {
        $this->enableWebhooks( [], [ 'deliver_after_response' => false ] );

        $cust = $this->createMember( 'whwebsched' );

        Http::assertNothingSent();
        $this->assertSame( WebhookDelivery::STATUS_PENDING, WebhookDelivery::where( 'webhook_event_id',
            $this->onlyEnvelope( 'member.created' )[ 'sequence' ] )->value( 'status' ) );

        $this->artisan( 'webhooks:deliver' )->assertSuccessful();

        Http::assertSentCount( 1 );
        $this->assertSame( $cust->id, json_decode( Http::recorded()[ 0 ][ 0 ]->body(), true )[ 'resource' ][ 'id' ] );
    }

    /**
     * With the default `sync` queue nothing runs on a worker: the attempt is made after the
     * response. A receiver that cannot be reached neither fails nor undoes the user's change; the
     * delivery waits for its retry.
     */
    public function testAnUnreachableReceiverNeverBreaksTheWebRequest(): void
    {
        $this->enableWebhooks( [], [], false );

        Http::fake( [ self::URL => Http::failedConnection( 'Connection refused' ) ] );

        $cust = Customer::findOrFail( 2 );

        $this->actingAs( $this->getSuperUser() );

        $this->put( route( 'customer@update', [ 'cust' => $cust->id ] ), array_merge( $this->payload( $cust->shortname ), [
            'name'          => $cust->name,
            'autsys'        => $cust->autsys,
            'datejoin'      => '2005-01-01',
            'nocemail'      => 'noc-after-outage@example.com',
        ] ) )->assertStatus( 302 )->assertSessionHasNoErrors();

        $this->assertSame( 'noc-after-outage@example.com', $cust->fresh()->nocemail, 'the change stands' );

        $delivery = WebhookDelivery::latest( 'id' )->firstOrFail();

        $this->assertSame( WebhookDelivery::STATUS_RETRYING, $delivery->status );
        $this->assertSame( 1, $delivery->attempts );
        $this->assertStringContainsString( 'Connection refused', $delivery->last_error );
    }
}
