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

use Closure;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{
    DB,
    Log,
    Schema
};

use IXP\Console\Commands\Command;

use IXP\Models\{
    WebhookDelivery,
    WebhookEvent
};

use IXP\Services\Webhooks\{
    Endpoints,
    Recorder
};

/**
 * Delete old webhook events.
 *
 * Scheduled daily by WebhookServiceProvider - also while webhooks are disabled, so that switching
 * them off does not leave the history behind for good. An event goes once it is older than the
 * retention period and none of its deliveries is still to happen; its deliveries go with it. An
 * event still waiting for an endpoint which is down is kept until it is delivered, given up on or
 * re-queued.
 *
 * What nothing else would ever finish is finished here, once older than the maximum age
 * (IXP_WEBHOOKS_MAX_AGE_HOURS) - the age at which webhooks:deliver gives a delivery up:
 *
 *   - deliveries which cannot be made, because webhooks are disabled or their endpoint is no
 *     longer configured or cannot be used (no secret, a malformed one, plain http), are given
 *     up on (status failed), and pruned with the rest later;
 *   - changes never turned into events - left behind while webhooks were disabled, or by a unit
 *     of work whose events could not be recorded - are deleted: an event made of them now would
 *     report a state long gone, long after the fact. A unit of work still running keeps them.
 *
 * Events and pending changes carry personal data (contacts, users, billing details), which is why
 * they are not kept forever.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Console\Commands\Webhooks
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class Prune extends Command
{
    /**
     * @var string
     */
    protected $signature = 'webhooks:prune
                                {--days= : keep this many days (default IXP_WEBHOOKS_RETENTION_DAYS)}';

    /**
     * @var string
     */
    protected $description = 'Delete outgoing webhook events past their retention period (scheduled daily)';

    /**
     * @return int
     */
    public function handle(): int
    {
        if( !Schema::hasTable( 'webhook_events' ) ) {
            return self::SUCCESS;
        }

        $hours   = max( 1, config( 'ixp_api.webhooks.max_age_hours', 72 ) );
        $expired = $this->expire( now()->subHours( $hours ) );
        $dropped = $this->dropOrphans( now()->subHours( $hours ) );

        if( $expired ) {
            Log::warning( "Webhooks: gave up on {$expired} delivery(ies) older than {$hours} hours which could not be made "
                . '(webhooks disabled, or the endpoint no longer configured or not usable)' );
            $this->line( "Gave up on {$expired} delivery(ies) older than {$hours} hours which could not be made." );
        }

        if( $dropped ) {
            Log::warning( "Webhooks: deleted {$dropped} change(s) older than {$hours} hours which were never turned into events" );
            $this->line( "Deleted {$dropped} change(s) older than {$hours} hours which were never turned into events." );
        }

        $days   = max( 1, (int)( $this->option( 'days' ) ?: config( 'ixp_api.webhooks.retention_days', 30 ) ) );
        $before = now()->subDays( $days );
        $total  = 0;

        do {
            $ids = WebhookEvent::where( 'created_at', '<', $before )
                ->whereDoesntHave( 'deliveries', fn( $q ) => $q->whereIn( 'status', WebhookDelivery::UNFINISHED ) )
                ->orderBy( 'id' )
                ->limit( 1000 )
                ->pluck( 'id' );

            if( $ids->isNotEmpty() ) {
                // deliveries go by ON DELETE CASCADE
                $total += WebhookEvent::whereIn( 'id', $ids )->delete();
            }
        } while( $ids->count() === 1000 );

        if( $this->isVerbosityNormal() ) {
            $this->line( "Deleted {$total} webhook event(s) older than {$days} day(s)." );
        }

        return self::SUCCESS;
    }

    /**
     * Delete the changes recorded before a time by units of work which are no longer running.
     *
     * The rows are picked by a query and deleted by id. A DELETE which itself asks for the units'
     * locks is unsafe for statement-based replication: a replica, where no lock is held, would
     * delete the changes of units still running as well. The rows are picked on the writing
     * connection, the one the running units hold their locks on.
     *
     * @param  Carbon  $before
     *
     * @return int  the number of changes deleted
     */
    private function dropOrphans( Carbon $before ): int
    {
        $total = 0;

        do {
            $ids = Recorder::orphaned( DB::table( Recorder::TABLE )->useWritePdo()->where( 'created_at', '<', $before ) )
                ->orderBy( 'id' )
                ->limit( 1000 )
                ->pluck( 'id' );

            if( $ids->isNotEmpty() ) {
                $total += DB::table( Recorder::TABLE )->whereIn( 'id', $ids->all() )->delete();
            }
        } while( $ids->count() === 1000 );

        return $total;
    }

    /**
     * Give up on the deliveries queued before a time which cannot be made: all of them while
     * webhooks are disabled, otherwise those to an endpoint no longer configured or configured
     * with a problem - no secret, a malformed one, plain http - which nothing is sent to.
     * Deliveries to a usable endpoint are the deliverer's, which gives them up after their next
     * attempt.
     *
     * @param  Carbon  $queuedBefore
     *
     * @return int
     */
    private function expire( Carbon $queuedBefore ): int
    {
        if( !Recorder::enabled() ) {
            return $this->expireWhere( $queuedBefore, fn( $q ) => $q, 'expired: webhooks are disabled' );
        }

        $endpoints = Endpoints::all();

        $expired = $this->expireWhere( $queuedBefore, fn( $q ) => $q->whereNotIn( 'endpoint', array_keys( $endpoints ) ),
            'expired: the endpoint is no longer configured' );

        foreach( $endpoints as $endpoint ) {
            if( $endpoint->problem !== null ) {
                $expired += $this->expireWhere( $queuedBefore, fn( $q ) => $q->where( 'endpoint', $endpoint->name ),
                    "expired: the endpoint cannot be used: {$endpoint->problem}" );
            }
        }

        return $expired;
    }

    /**
     * Give up on the unfinished deliveries queued before a time which a callback narrows to.
     *
     * @param  Carbon   $queuedBefore
     * @param  Closure  $narrow  takes and returns the query
     * @param  string   $error   the reason, kept as the last error
     *
     * @return int
     */
    private function expireWhere( Carbon $queuedBefore, Closure $narrow, string $error ): int
    {
        return $narrow( WebhookDelivery::whereIn( 'status', WebhookDelivery::UNFINISHED ) )
            ->where( fn( $q ) => $q->where( 'queued_at', '<', $queuedBefore )
                ->orWhere( fn( $q ) => $q->whereNull( 'queued_at' )->where( 'created_at', '<', $queuedBefore ) ) )
            // a delivery being sent right now is left alone
            ->where( fn( $q ) => $q->where( 'status', '!=', WebhookDelivery::STATUS_DELIVERING )
                ->orWhere( 'locked_until', '<', now() ) )
            ->update( [
                'status'            => WebhookDelivery::STATUS_FAILED,
                'next_attempt_at'   => null,
                'locked_until'      => null,
                'last_error'        => $error,
            ] );
    }
}
