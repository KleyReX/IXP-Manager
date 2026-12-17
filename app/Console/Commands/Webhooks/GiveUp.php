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

namespace IXP\Console\Commands\Webhooks;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

use Symfony\Component\Console\Formatter\OutputFormatter;

use IXP\Console\Commands\Command;

use IXP\Models\WebhookDelivery;

use IXP\Services\Webhooks\{
    Deliverer,
    Endpoint,
    Endpoints
};

/**
 * Give up the delivery an endpoint's queue is waiting for, so that the events behind it go out.
 *
 * Deliveries go out strictly in order per endpoint: while the oldest unfinished one - the head -
 * waits for its next attempt, nothing younger is sent (Deliverer). An event the receiver will
 * never take - one it fails on with a 5xx every time, or one it rejects after rejecting the
 * events before, which holds the queue - keeps everything behind it waiting until it is given up
 * on at IXP_WEBHOOKS_MAX_AGE_HOURS. This gives it up now: status failed, a dead letter like any
 * other, which webhooks:retry can put back.
 *
 * The receiver's last answer is kept in the last error, not as the delivery's HTTP status: a
 * delivery given up by an operator is no rejection by the receiver, and so ends a series of
 * rejections which holds the queue. Otherwise the next event the receiver rejects would be held
 * at once again.
 *
 * Shows the delivery and asks before giving it up, unless --force. Only the head is given up,
 * and only while nobody else changes it: a delivery being sent right now, or attempted between
 * showing and giving it up, is left alone.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Console\Commands\Webhooks
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class GiveUp extends Command
{
    /**
     * @var string
     */
    protected $signature = 'webhooks:give-up
                                {endpoint=default : the endpoint whose queue is held up}
                                {--delivery= : give up this delivery (its id as webhooks:status shows it) only if the queue is waiting for it}
                                {--dry-run : show the delivery which would be given up, and change nothing}
                                {--force : give it up without asking}';

    /**
     * @var string
     */
    protected $description = 'Give up the outgoing webhook delivery an endpoint\'s queue is waiting for';

    /**
     * @param  Deliverer  $deliverer
     *
     * @return int
     */
    public function handle( Deliverer $deliverer ): int
    {
        $endpoint = $this->argument( 'endpoint' );

        if( !( $head = $deliverer->head( $endpoint ) ) ) {
            $this->info( "Endpoint {$endpoint} has no delivery waiting."
                . ( Endpoints::find( $endpoint ) ? '' : ' No endpoint of that name is configured.' ) );

            return self::SUCCESS;
        }

        $expected = $this->option( 'delivery' );

        if( $expected !== null && (string)$head->id !== trim( $expected ) ) {
            $this->error( 'Delivery ' . OutputFormatter::escape( $expected ) . " is not the one endpoint {$endpoint} is waiting for: "
                . "that is delivery {$head->id}. Nothing given up." );

            return self::FAILURE;
        }

        $this->show( $head );

        if( $head->status === WebhookDelivery::STATUS_DELIVERING && $head->locked_until?->isFuture() ) {
            $this->error( 'It is being sent right now. Nothing given up; see webhooks:status once the attempt is over.' );
            return self::FAILURE;
        }

        if( $this->option( 'dry-run' ) ) {
            $this->info( 'Dry run: nothing given up.' );
            return self::SUCCESS;
        }

        if( !$this->option( 'force' ) && !$this->confirm( 'Give it up? It is not sent again unless webhooks:retry puts it back.' ) ) {
            $this->warn( 'Nothing given up.' );
            return self::FAILURE;
        }

        if( !$this->giveUp( $head ) ) {
            $this->error( "Delivery {$head->id} was attempted or changed in the meantime. Nothing given up; see webhooks:status." );
            return self::FAILURE;
        }

        Log::notice( "Webhooks: gave up delivering event {$head->event->uuid} ({$head->event->type}, delivery {$head->id}) "
            . "to endpoint {$endpoint} after {$head->attempts} attempt(s), by webhooks:give-up" );

        $this->info( "Delivery {$head->id} given up. webhooks:deliver sends what is behind it within a minute." );

        return self::SUCCESS;
    }

    /**
     * Show the delivery the queue is waiting for.
     *
     * @param  WebhookDelivery  $head
     *
     * @return void
     */
    private function show( WebhookDelivery $head ): void
    {
        $behind = WebhookDelivery::where( 'endpoint', $head->endpoint )
            ->whereIn( 'status', WebhookDelivery::UNFINISHED )
            ->whereKeyNot( $head->id )
            ->count();

        $this->line( "Endpoint {$head->endpoint} is waiting for delivery {$head->id}: event #{$head->webhook_event_id} "
            . "{$head->event->type} ({$head->event->uuid}), recorded {$head->event->created_at?->toDateTimeString()}" );
        $this->line( "  {$head->status}, {$head->attempts} attempt(s)"
            . ( $head->next_attempt_at ? ', next ' . $head->next_attempt_at->toDateTimeString() : '' ) );

        if( $head->last_error !== null ) {
            $this->line( '  last error: ' . OutputFormatter::escape( Endpoint::redact( $head->last_error ) ) );
        }

        $this->line( "  {$behind} younger delivery(ies) waiting behind it" );
    }

    /**
     * Give up a delivery, unless it was claimed or attempted since it was read.
     *
     * @param  WebhookDelivery  $head  as it was shown
     *
     * @return bool  whether it was given up
     */
    private function giveUp( WebhookDelivery $head ): bool
    {
        $now = now();

        return WebhookDelivery::whereKey( $head->id )
            // a claim counts the attempt: unchanged, nobody has tried it since
            ->where( 'attempts', $head->attempts )
            ->where( fn( $q ) => $q->whereIn( 'status', [ WebhookDelivery::STATUS_PENDING, WebhookDelivery::STATUS_RETRYING ] )
                ->orWhere( fn( $q ) => $q->where( 'status', WebhookDelivery::STATUS_DELIVERING )
                    ->where( fn( $q ) => $q->whereNull( 'locked_until' )->orWhere( 'locked_until', '<', $now ) ) ) )
            ->update( [
                'status'            => WebhookDelivery::STATUS_FAILED,
                'next_attempt_at'   => null,
                'locked_until'      => null,
                // not a rejection by the receiver: see the class comment
                'last_http_status'  => null,
                'last_error'        => Str::limit( 'given up by an operator (webhooks:give-up)'
                    . ( $head->last_error !== null ? '; last error: ' . $head->last_error : '' ), 990 ),
            ] ) === 1;
    }
}
