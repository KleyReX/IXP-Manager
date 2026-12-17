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

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

use IXP\Models\{
    Contact,
    WebhookDelivery,
    WebhookEvent
};

use IXP\Services\Webhooks\{
    Deliverer,
    Recorder
};

use Tests\Api\Provisioning\Webhooks\Concerns\UsesWebhooks;
use Tests\TestCase;

/**
 * The artisan commands: webhooks:deliver, webhooks:status, webhooks:retry, webhooks:give-up,
 * webhooks:ping and webhooks:prune, and their place in the scheduler.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning\Webhooks
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class CommandsTest extends TestCase
{
    use UsesWebhooks;

    private function enable( array $endpoint = [], array $settings = [], bool $fake = true ): void
    {
        $this->enableWebhooks( $endpoint, array_merge( [ 'deliver_after_response' => false ], $settings ), $fake );
    }

    private function recordEvent( string $position = 'Peering Coordinator' ): WebhookEvent
    {
        Contact::findOrFail( 2 )->update( [ 'position' => $position ] );
        $this->flushWebhooks();

        return WebhookEvent::latest( 'id' )->firstOrFail();
    }

    public function testDeliverDoesNothingWhileDisabled(): void
    {
        $this->artisan( 'webhooks:deliver' )
            ->expectsOutputToContain( 'disabled' )
            ->assertSuccessful();
    }

    /**
     * A process which dies after committing leaves its pending rows behind; webhooks:deliver
     * turns them into events once they are five minutes old - not before, while their unit of
     * work may still be running - and delivers them.
     */
    public function testDeliverPicksUpWhatADeadProcessLeftBehind(): void
    {
        $this->enable();

        Contact::findOrFail( 2 )->update( [ 'position' => 'Left behind' ] );

        // the process "dies": its recorder, and with it the unit of work, is gone - and so is its
        // database connection, which releases the unit's lock
        DB::selectOne( 'SELECT RELEASE_LOCK(?) AS l', [ Recorder::unitLock( (string)DB::table( Recorder::TABLE )->value( 'unit_id' ) ) ] );
        $this->app->instance( Recorder::class, new Recorder );

        $this->assertSame( 1, DB::table( Recorder::TABLE )->count() );

        $this->artisan( 'webhooks:deliver' )->assertSuccessful();

        $this->assertSame( [], $this->eventTypes(), 'too young to be an orphan' );

        $this->travel( 6 )->minutes();

        $this->artisan( 'webhooks:deliver' )->assertSuccessful();

        $this->assertSame( 'Left behind', $this->onlyEnvelope( 'contact.updated' )[ 'data' ][ 'position' ] );
        $this->assertSame( 0, DB::table( Recorder::TABLE )->count() );
        $this->assertSame( WebhookDelivery::STATUS_DELIVERED, WebhookDelivery::firstOrFail()->status );
        Http::assertSentCount( 1 );
    }

    /**
     * A sweep that cannot get the flush lock - another process holds it - does not stop
     * webhooks:deliver from delivering what has been recorded already. The next run sweeps
     * again, so it is logged as a warning, not as an error.
     */
    public function testDeliverGoesOnWhenTheSweepCannotRun(): void
    {
        $this->enable();

        $this->recordEvent( 'Recorded' );

        $this->assertSame( 1, (int)$this->otherConnection()->selectOne( 'SELECT GET_LOCK(?, 0) AS l', [ Recorder::flushLock() ] )->l );

        Log::spy();

        $this->artisan( 'webhooks:deliver' )->assertSuccessful();

        Http::assertSentCount( 1 );
        $this->assertSame( WebhookDelivery::STATUS_DELIVERED, WebhookDelivery::firstOrFail()->status );

        Log::shouldHaveReceived( 'warning' )->once()->withArgs( fn( string $message ) => str_contains( $message, 'the flush lock is busy' ) );
        Log::shouldNotHaveReceived( 'error' );

        $this->closeOtherConnection( Recorder::flushLock() );
    }

    public function testStatus(): void
    {
        $this->enable( [ 'skip_api_keys' => '7' ] );

        $this->recordEvent();

        $this->artisan( 'webhooks:status' )
            ->expectsOutputToContain( 'Webhooks: enabled' )
            ->expectsOutputToContain( 'Endpoint default: orders.example.test' )
            ->expectsOutputToContain( 'deliveries: pending 1, delivering 0, retrying 0, delivered 0, failed 0, skipped 0' )
            ->expectsOutputToContain( 'oldest undelivered: delivery ' . WebhookDelivery::firstOrFail()->id . ', event #' )
            ->expectsOutputToContain( 'not sent back to API keys: 7' )
            ->assertSuccessful();

        $this->artisan( 'webhooks:status --check' )->assertSuccessful();

        WebhookDelivery::query()->update( [ 'status' => WebhookDelivery::STATUS_FAILED, 'last_error' => 'HTTP 500' ] );

        $this->artisan( 'webhooks:status --check' )
            ->expectsOutputToContain( 'given up on' )
            ->assertFailed();
    }

    public function testStatusReportsAMisconfiguration(): void
    {
        $this->enable( [ 'secret' => '' ] );

        $this->artisan( 'webhooks:status --check' )
            ->expectsOutputToContain( 'no secret is configured' )
            ->assertFailed();
    }

    /**
     * Dead letters go back into the queue, afresh; a delivery can also be sent again by id.
     */
    public function testRetry(): void
    {
        $this->enable();

        $this->recordEvent();

        WebhookDelivery::query()->update( [
            'status' => WebhookDelivery::STATUS_FAILED, 'attempts' => 11, 'last_error' => 'HTTP 500',
            'queued_at' => now()->subDays( 4 ), 'next_attempt_at' => null,
        ] );

        $this->artisan( 'webhooks:retry' )->assertExitCode( 2 );

        $this->artisan( 'webhooks:retry --failed' )
            ->expectsOutputToContain( '1 delivery(ies) put back' )
            ->assertSuccessful();

        $delivery = WebhookDelivery::firstOrFail();

        $this->assertSame( WebhookDelivery::STATUS_PENDING, $delivery->status );
        $this->assertSame( 0, $delivery->attempts );
        $this->assertNull( $delivery->last_error );
        $this->assertTrue( $delivery->queued_at->isToday(), 'a fresh age window' );

        $this->artisan( 'webhooks:deliver' )->assertSuccessful();

        $this->assertSame( WebhookDelivery::STATUS_DELIVERED, $delivery->fresh()->status );

        $this->artisan( "webhooks:retry {$delivery->id}" )->assertSuccessful();
        $this->artisan( 'webhooks:deliver' )->assertSuccessful();

        Http::assertSentCount( 2 );
    }

    /**
     * After a receiver's outage the head of the queue waits for its next attempt - up to a day
     * later - and everything behind it waits too. --now makes it due at once, keeping its
     * attempts and its age, and the queue goes out in order.
     */
    public function testRetryNowResumesTheQueueAfterAnOutage(): void
    {
        $this->enable();

        $this->recordEvent( 'First' );
        $this->recordEvent( 'Second' );
        $this->recordEvent( 'Third' );

        $head     = $this->deliveries()->first();
        $queuedAt = now()->subDay()->startOfSecond();

        // the receiver was down for a day: the ninth attempt failed, the tenth is due tomorrow
        $head->update( [
            'status' => WebhookDelivery::STATUS_RETRYING, 'attempts' => 9, 'last_http_status' => 503,
            'last_error' => 'HTTP 503', 'queued_at' => $queuedAt, 'next_attempt_at' => now()->addDay(),
        ] );

        $this->artisan( 'webhooks:deliver' )->assertSuccessful();
        Http::assertNothingSent();

        $this->artisan( 'webhooks:status' )
            ->expectsOutputToContain( "oldest undelivered: delivery {$head->id}, event #{$head->webhook_event_id}" )
            ->assertSuccessful();

        $this->artisan( 'webhooks:retry --now --failed' )->assertExitCode( 2 );

        $this->artisan( 'webhooks:retry --now --endpoint=other' )
            ->expectsOutputToContain( '0 delivery(ies) due now' )
            ->assertSuccessful();

        $this->artisan( 'webhooks:retry --now' )
            ->expectsOutputToContain( '1 delivery(ies) due now' )
            ->assertSuccessful();

        $head->refresh();

        $this->assertSame( WebhookDelivery::STATUS_RETRYING, $head->status );
        $this->assertSame( 9, $head->attempts, 'the attempts are kept' );
        $this->assertEquals( $queuedAt, $head->queued_at, 'and so is the age' );
        $this->assertFalse( $head->next_attempt_at->isFuture() );

        $this->artisan( 'webhooks:deliver' )->assertSuccessful();

        $this->assertSame( [ WebhookDelivery::STATUS_DELIVERED ], $this->deliveries()->pluck( 'status' )->unique()->values()->all() );
        $this->assertSame( 10, $head->fresh()->attempts );

        $positions = array_map( fn( $pair ) => json_decode( $pair[ 0 ]->body(), true )[ 'data' ][ 'position' ], Http::recorded()->all() );

        $this->assertSame( [ 'First', 'Second', 'Third' ], $positions );
    }

    /**
     * An event the receiver fails on every time holds the queue until the maximum age.
     * webhooks:give-up shows it, changes nothing on a dry run or without confirmation, and then
     * gives it up - a dead letter like any other - so that the events behind it go out, in order.
     */
    public function testGiveUpLetsTheQueueGoOn(): void
    {
        $this->enable();

        $this->recordEvent( 'Poison' );
        $this->recordEvent( 'Second' );
        $this->recordEvent( 'Third' );

        $head = $this->deliveries()->first();

        $head->update( [
            'status' => WebhookDelivery::STATUS_RETRYING, 'attempts' => 5, 'last_http_status' => 500,
            'last_error' => 'HTTP 500: undefined index', 'next_attempt_at' => now()->addHours( 2 ),
        ] );

        Log::spy();

        $this->artisan( 'webhooks:give-up --dry-run' )
            ->expectsOutputToContain( "Endpoint default is waiting for delivery {$head->id}: event #{$head->webhook_event_id} contact.updated" )
            ->expectsOutputToContain( 'retrying, 5 attempt(s), next ' )
            ->expectsOutputToContain( 'last error: HTTP 500: undefined index' )
            ->expectsOutputToContain( '2 younger delivery(ies) waiting behind it' )
            ->expectsOutputToContain( 'Dry run: nothing given up.' )
            ->assertSuccessful();

        $this->artisan( 'webhooks:give-up' )
            ->expectsConfirmation( 'Give it up? It is not sent again unless webhooks:retry puts it back.', 'no' )
            ->expectsOutputToContain( 'Nothing given up.' )
            ->assertFailed();

        $this->assertSame( WebhookDelivery::STATUS_RETRYING, $head->fresh()->status );
        Log::shouldNotHaveReceived( 'notice' );

        $this->artisan( 'webhooks:give-up default' )
            ->expectsConfirmation( 'Give it up? It is not sent again unless webhooks:retry puts it back.', 'yes' )
            ->expectsOutputToContain( "Delivery {$head->id} given up." )
            ->assertSuccessful();

        $head->refresh();

        $this->assertSame( WebhookDelivery::STATUS_FAILED, $head->status );
        $this->assertSame( 5, $head->attempts, 'the attempts are kept' );
        $this->assertNull( $head->next_attempt_at );
        $this->assertNull( $head->last_http_status );
        $this->assertSame( 'given up by an operator (webhooks:give-up); last error: HTTP 500: undefined index', $head->last_error );

        Log::shouldHaveReceived( 'notice' )->once()->withArgs( fn( string $message ) => str_contains( $message,
            "Webhooks: gave up delivering event {$head->event->uuid} (contact.updated, delivery {$head->id}) to endpoint default after 5 attempt(s), by webhooks:give-up" ) );

        $this->artisan( 'webhooks:deliver' )->assertSuccessful();

        $positions = array_map( fn( $pair ) => json_decode( $pair[ 0 ]->body(), true )[ 'data' ][ 'position' ], Http::recorded()->all() );

        $this->assertSame( [ 'Second', 'Third' ], $positions );

        // a dead letter like any other
        $this->artisan( 'webhooks:status --check' )->expectsOutputToContain( '1 event(s) given up on' )->assertFailed();
        $this->artisan( "webhooks:retry {$head->id}" )->assertSuccessful();
        $this->assertSame( WebhookDelivery::STATUS_PENDING, $head->fresh()->status );
    }

    /**
     * A queue held because the receiver rejected the events before: giving the held event up ends
     * that series, so the next event the receiver rejects is given up at once rather than held
     * again - the queue does not need giving up one event at a time.
     */
    public function testGiveUpEndsARejectionStreak(): void
    {
        $this->enable( [], [], false );

        $sequence = Http::fakeSequence( self::URL );

        for( $i = 0; $i <= Deliverer::REJECTION_STREAK; $i++ ) {
            $sequence->push( '{"error":"unknown switch"}', 422 );
        }

        $sequence->push( '{"error":"unknown switch"}', 422 )->push( '', 200 );

        for( $i = 1; $i <= Deliverer::REJECTION_STREAK + 3; $i++ ) {
            $this->recordEvent( "Port {$i}" );
        }

        $this->artisan( 'webhooks:deliver' )->assertSuccessful();

        $held = $this->deliveries()[ Deliverer::REJECTION_STREAK ];

        $this->assertSame( WebhookDelivery::STATUS_RETRYING, $held->status );
        $this->assertSame( 422, $held->last_http_status );

        $this->artisan( "webhooks:give-up --delivery={$held->id} --force" )->assertSuccessful();

        $this->assertSame( WebhookDelivery::STATUS_FAILED, $held->fresh()->status );
        $this->assertStringStartsWith( 'given up by an operator (webhooks:give-up); last error: HTTP 422', $held->fresh()->last_error );

        $this->artisan( 'webhooks:deliver' )->assertSuccessful();

        $statuses = $this->deliveries()->pluck( 'status' )->all();

        $this->assertSame( WebhookDelivery::STATUS_FAILED, $statuses[ Deliverer::REJECTION_STREAK + 1 ], 'rejected and given up at once, not held' );
        $this->assertSame( WebhookDelivery::STATUS_DELIVERED, $statuses[ Deliverer::REJECTION_STREAK + 2 ] );
        Http::assertSentCount( Deliverer::REJECTION_STREAK + 3 );
    }

    /**
     * Nothing is given up which is not the head of the queue as shown, which is being sent right
     * now, or which a deliverer attempted between showing and giving it up.
     */
    public function testGiveUpLeavesOtherDeliveriesAlone(): void
    {
        $this->enable();

        $this->artisan( 'webhooks:give-up' )
            ->expectsOutputToContain( 'Endpoint default has no delivery waiting.' )
            ->assertSuccessful();

        $this->artisan( 'webhooks:give-up nosuchendpoint' )
            ->expectsOutputToContain( 'No endpoint of that name is configured.' )
            ->assertSuccessful();

        $this->recordEvent( 'First' );
        $this->recordEvent( 'Second' );

        [ $head, $next ] = $this->deliveries()->all();

        $this->artisan( "webhooks:give-up --delivery={$next->id} --force" )
            ->expectsOutputToContain( "Delivery {$next->id} is not the one endpoint default is waiting for: that is delivery {$head->id}." )
            ->assertFailed();

        $head->update( [ 'status' => WebhookDelivery::STATUS_DELIVERING, 'attempts' => 1, 'locked_until' => now()->addSeconds( 30 ) ] );

        $this->artisan( 'webhooks:give-up --force' )
            ->expectsOutputToContain( 'It is being sent right now.' )
            ->assertFailed();

        $this->assertSame( [ WebhookDelivery::STATUS_DELIVERING, WebhookDelivery::STATUS_PENDING ], $this->deliveries()->pluck( 'status' )->all() );

        // the claim has expired: its deliverer died; but another one claims it just before
        $this->travel( 1 )->minutes();

        $raced = false;

        DB::connection()->beforeExecuting( function( string $sql ) use ( &$raced, $head ) {
            if( !$raced && str_starts_with( $sql, 'update `webhook_deliveries`' ) ) {
                $raced = true;
                DB::table( 'webhook_deliveries' )->where( 'id', $head->id )->increment( 'attempts' );
            }
        } );

        $this->artisan( 'webhooks:give-up --force' )
            ->expectsOutputToContain( "Delivery {$head->id} was attempted or changed in the meantime. Nothing given up" )
            ->assertFailed();

        $this->assertTrue( $raced );
        $this->assertSame( [ WebhookDelivery::STATUS_DELIVERING, WebhookDelivery::STATUS_PENDING ], $this->deliveries()->pluck( 'status' )->all() );

        // and without that, a delivery whose claim expired can be given up
        $this->artisan( "webhooks:give-up --delivery={$head->id} --force" )->assertSuccessful();

        $this->assertSame( [ WebhookDelivery::STATUS_FAILED, WebhookDelivery::STATUS_PENDING ], $this->deliveries()->pluck( 'status' )->all() );
        $this->assertSame( 'given up by an operator (webhooks:give-up)', $head->fresh()->last_error );
    }

    /**
     * A signed ping, sent now, recorded nowhere - and it works while webhooks are disabled.
     */
    public function testPing(): void
    {
        $this->enable();
        config()->set( 'ixp_api.webhooks.enabled', false );

        $this->artisan( 'webhooks:ping' )
            ->expectsOutputToContain( 'HTTP 200' )
            ->expectsOutputToContain( 'accepted the ping' )
            ->assertSuccessful();

        Http::assertSent( function( Request $r ) {
            $envelope = json_decode( $r->body(), true );

            return $r->header( 'X-IXP-Manager-Event' )[ 0 ] === 'webhook.ping'
                && $envelope[ 'type' ] === 'webhook.ping'
                && $envelope[ 'sequence' ] === null
                && $envelope[ 'resource' ] === null
                && $envelope[ 'origin' ][ 'command' ] === 'webhooks:ping'
                && $envelope[ 'id' ] === $r->header( 'webhook-id' )[ 0 ]
                && $this->signedWith( $r );
        } );

        $this->assertSame( 0, WebhookEvent::count() );
        $this->assertSame( 0, WebhookDelivery::count() );

        $this->artisan( 'webhooks:ping nosuchendpoint' )->assertFailed();
    }

    public function testPingReportsARefusal(): void
    {
        $this->enable( [], [], false );

        Http::fake( [ self::URL => Http::response( 'bad signature', 401 ) ] );

        $this->artisan( 'webhooks:ping default' )
            ->expectsOutputToContain( 'HTTP 401' )
            ->assertFailed();
    }

    /**
     * The error of a failed ping names the host, not the full URL with its token.
     */
    public function testPingShowsTheHostOnly(): void
    {
        $this->enable( [ 'url' => self::URL . '?token=s3cr3t' ], [], false );

        Http::fake( [ self::URL . '*' => Http::failedConnection() ] );

        $this->artisan( 'webhooks:ping' )
            ->expectsOutputToContain( 'No response: ConnectionException: cURL error 6: Could not resolve host: orders.example.test' )
            ->doesntExpectOutputToContain( 's3cr3t' )
            ->assertFailed();
    }

    /**
     * Old events go once nothing is left to deliver; an event still waiting is kept.
     */
    public function testPrune(): void
    {
        $this->enable();

        $old       = $this->recordEvent( 'Old and delivered' );
        $waiting   = $this->recordEvent( 'Old and waiting' );
        $recent    = $this->recordEvent( 'Recent' );

        WebhookDelivery::where( 'webhook_event_id', '!=', $waiting->id )->update( [ 'status' => WebhookDelivery::STATUS_DELIVERED ] );
        WebhookEvent::whereIn( 'id', [ $old->id, $waiting->id ] )->update( [ 'created_at' => now()->subDays( 31 ) ] );

        $this->artisan( 'webhooks:prune' )
            ->expectsOutputToContain( 'Deleted 1 webhook event(s) older than 30 day(s)' )
            ->assertSuccessful();

        $this->assertEqualsCanonicalizing( [ $waiting->id, $recent->id ], WebhookEvent::pluck( 'id' )->all() );
        $this->assertSame( 0, WebhookDelivery::where( 'webhook_event_id', $old->id )->count(), 'deliveries go with their event' );

        $this->artisan( 'webhooks:prune --days=1' )->assertSuccessful();

        $this->assertSame( 2, WebhookEvent::count() );
    }

    /**
     * Switched off, webhooks deliver nothing and record nothing - so prune finishes what is left
     * once it is older than the maximum age: deliveries are given up on, and then pruned with the
     * rest; changes never turned into events are deleted. Younger ones are kept for when webhooks
     * are switched on again.
     */
    public function testPruneCleansUpAfterWebhooksAreSwitchedOff(): void
    {
        $this->enable();

        $old = $this->recordEvent( 'Never delivered' );

        // a unit of work which died before its changes became events
        Contact::findOrFail( 3 )->update( [ 'position' => 'Never recorded' ] );
        DB::selectOne( 'SELECT RELEASE_LOCK(?) AS l', [ Recorder::unitLock( (string)DB::table( Recorder::TABLE )->value( 'unit_id' ) ) ] );
        $this->app->instance( Recorder::class, new Recorder );

        $this->travel( 73 )->hours();

        $young = $this->recordEvent( 'Recent' );

        DB::table( Recorder::TABLE )->insert( [
            'unit_id' => '00000000-0000-7000-8000-000000000002', 'resource_type' => 'contact', 'resource_id' => 2,
            'before' => null, 'context' => '{}', 'created_at' => now()->subHour(),
        ] );

        config()->set( 'ixp_api.webhooks.enabled', false );

        $this->artisan( 'webhooks:prune' )
            ->expectsOutputToContain( 'Gave up on 1 delivery(ies) older than 72 hours' )
            ->expectsOutputToContain( 'Deleted 1 change(s) older than 72 hours' )
            ->assertSuccessful();

        $delivery = WebhookDelivery::where( 'webhook_event_id', $old->id )->firstOrFail();

        $this->assertSame( WebhookDelivery::STATUS_FAILED, $delivery->status );
        $this->assertSame( 'expired: webhooks are disabled', $delivery->last_error );
        $this->assertNull( $delivery->next_attempt_at );
        $this->assertSame( WebhookDelivery::STATUS_PENDING, WebhookDelivery::where( 'webhook_event_id', $young->id )->value( 'status' ) );
        $this->assertSame( [ '00000000-0000-7000-8000-000000000002' ], DB::table( Recorder::TABLE )->pluck( 'unit_id' )->all() );

        $this->travel( 30 )->days();
        $this->artisan( 'webhooks:prune' )->assertSuccessful();

        $this->assertNull( WebhookEvent::find( $old->id ), 'pruned once past the retention period' );
        $this->assertNotNull( WebhookEvent::find( $young->id ), 'still waiting' );
    }

    /**
     * Deliveries to an endpoint removed from the configuration are given up on once older than
     * the maximum age; those to a configured endpoint are left to the deliverer, and the old
     * changes of a unit of work still running to it.
     */
    public function testPruneGivesUpOnARemovedEndpoint(): void
    {
        $this->enable();

        config()->set( 'ixp_api.webhooks.endpoints.removed', config( 'ixp_api.webhooks.endpoints.default' ) );

        $event = $this->recordEvent( 'Two endpoints' );

        $this->assertSame( 2, WebhookDelivery::where( 'webhook_event_id', $event->id )->count() );

        config()->set( 'ixp_api.webhooks.endpoints', [ 'default' => config( 'ixp_api.webhooks.endpoints.default' ) ] );

        $this->travel( 73 )->hours();

        // a unit of work still running for days
        Contact::findOrFail( 3 )->update( [ 'position' => 'Still running' ] );
        DB::table( Recorder::TABLE )->update( [ 'created_at' => now()->subHours( 100 ) ] );

        $this->artisan( 'webhooks:prune' )->assertSuccessful();

        $this->assertSame( WebhookDelivery::STATUS_FAILED, WebhookDelivery::where( 'endpoint', 'removed' )->value( 'status' ) );
        $this->assertSame( 'expired: the endpoint is no longer configured', WebhookDelivery::where( 'endpoint', 'removed' )->value( 'last_error' ) );
        $this->assertSame( WebhookDelivery::STATUS_PENDING, WebhookDelivery::where( 'endpoint', 'default' )->value( 'status' ) );
        $this->assertSame( 1, DB::table( Recorder::TABLE )->count(), 'the running unit keeps its changes' );
    }

    /**
     * An endpoint which cannot be used - no secret yet, a malformed one, plain http - has its
     * events queued, but none is sent. Once older than the maximum age they are given up on, as
     * while webhooks are disabled: otherwise they would be kept, personal data and all, until the
     * configuration is fixed, and then be sent however old.
     */
    public function testPruneGivesUpOnAnEndpointWhichCannotBeUsed(): void
    {
        $this->enable( [ 'secret' => '' ] );

        $old = $this->recordEvent( 'Queued before the secret was set' );

        $this->artisan( 'webhooks:deliver' )->assertSuccessful();
        Http::assertNothingSent();

        $this->travel( 73 )->hours();

        $young = $this->recordEvent( 'Recent' );

        $this->artisan( 'webhooks:prune' )
            ->expectsOutputToContain( 'Gave up on 1 delivery(ies) older than 72 hours' )
            ->assertSuccessful();

        $delivery = WebhookDelivery::where( 'webhook_event_id', $old->id )->firstOrFail();

        $this->assertSame( WebhookDelivery::STATUS_FAILED, $delivery->status );
        $this->assertSame( 'expired: the endpoint cannot be used: no secret is configured (IXP_WEBHOOKS_SECRET)', $delivery->last_error );
        $this->assertNull( $delivery->next_attempt_at );
        $this->assertSame( WebhookDelivery::STATUS_PENDING, WebhookDelivery::where( 'webhook_event_id', $young->id )->value( 'status' ) );

        // once the secret is set, only what is younger goes out
        config()->set( 'ixp_api.webhooks.endpoints.default.secret', self::SECRET );

        $this->artisan( 'webhooks:deliver' )->assertSuccessful();

        Http::assertSentCount( 1 );
        $this->assertSame( 'Recent', json_decode( Http::recorded()[ 0 ][ 0 ]->body(), true )[ 'data' ][ 'position' ] );
    }

    /**
     * Which old changes belong to units of work no longer running is asked first; the changes are
     * then deleted by id. A DELETE asking for the units' locks itself would be unsafe for
     * statement-based replication: on a replica, where no lock is held, it would delete the
     * changes of the running unit as well.
     */
    public function testPruneDeletesOrphanedChangesById(): void
    {
        $this->enable();

        // a unit of work still running for days, and one whose process died
        Contact::findOrFail( 3 )->update( [ 'position' => 'Still running' ] );

        DB::table( Recorder::TABLE )->insert( [
            'unit_id' => '00000000-0000-7000-8000-000000000003', 'resource_type' => 'contact', 'resource_id' => 2,
            'before' => null, 'context' => '{}', 'created_at' => now(),
        ] );

        DB::table( Recorder::TABLE )->update( [ 'created_at' => now()->subHours( 100 ) ] );

        $deletes = [];

        DB::listen( function( $query ) use ( &$deletes ) {
            if( str_starts_with( $query->sql, 'delete from `' . Recorder::TABLE . '`' ) ) {
                $deletes[] = $query->sql;
            }
        } );

        $this->artisan( 'webhooks:prune' )
            ->expectsOutputToContain( 'Deleted 1 change(s) older than 72 hours' )
            ->assertSuccessful();

        $this->assertSame( [ 'contact' => 3 ], DB::table( Recorder::TABLE )->pluck( 'resource_id', 'resource_type' )->map( fn( $id ) => (int)$id )->all(),
            'the running unit keeps its changes' );
        $this->assertNotSame( [], $deletes );

        foreach( $deletes as $sql ) {
            $this->assertStringNotContainsString( '_LOCK(', strtoupper( $sql ), 'the delete decides by the lock functions' );
        }
    }

    /**
     * Registered from the service provider, not app/Console/Kernel.php.
     */
    public function testTheSchedule(): void
    {
        $events = collect( app( Schedule::class )->events() );

        $deliver = $events->first( fn( $e ) => str_contains( (string)$e->command, 'webhooks:deliver' ) );
        $prune   = $events->first( fn( $e ) => str_contains( (string)$e->command, 'webhooks:prune' ) );

        $this->assertNotNull( $deliver, 'webhooks:deliver is scheduled' );
        $this->assertSame( '* * * * *', $deliver->expression );
        $this->assertTrue( $deliver->withoutOverlapping );
        $this->assertTrue( $deliver->runInBackground );

        $this->assertNotNull( $prune, 'webhooks:prune is scheduled' );
        $this->assertSame( '21 4 * * *', $prune->expression );
    }
}
