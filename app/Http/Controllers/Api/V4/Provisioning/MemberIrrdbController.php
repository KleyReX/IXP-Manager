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

namespace IXP\Http\Controllers\Api\V4\Provisioning;

use Throwable;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\{
    Auth,
    Bus,
    Cache,
    Log,
    RateLimiter
};
use Illuminate\Support\Str;

use IXP\Http\Controllers\Api\V4\Controller;
use IXP\Http\Requests\Api\V4\Provisioning\RefreshIrrdb;

use IXP\Jobs\Provisioning\RefreshMemberIrrdb;

use IXP\Models\Customer;

use IXP\Support\Provisioning\{
    IrrdbRefreshRuns,
    MemberIrrdb
};

use IXP\Support\Provisioning\Presenters\IrrdbPresenter;

use IXP\Tasks\Irrdb\UpdateDb;

/**
 * Provisioning API - a member's IRRDB data
 *
 * The prefixes and ASNs IXP Manager fetches from a member's IRRDB source with bgpq3 / bgpq4,
 * which the route server filters are built from. The web equivalent is IrrdbController
 * (app/Http/Controllers/Irrdb/IrrdbController.php), whose pages list the entries themselves and
 * whose update button queues the UpdateIrrdb job - through a GET, which this API does not do.
 *
 * @author     KleyReX
 * @category   APIv4
 * @package    IXP\Http\Controllers\Api\V4\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class MemberIrrdbController extends Controller
{
    /**
     * How many refreshes may be started for one member within REFRESH_WINDOW. Each one queries
     * the IRRDB, which is somebody else's service.
     */
    public const int REFRESH_LIMIT = 10;

    /**
     * The window REFRESH_LIMIT applies to, in seconds.
     */
    public const int REFRESH_WINDOW = 3600;

    /**
     * A member's IRRDB data: source, query, and how much is stored since when.
     *
     * Reads only.
     *
     * @param  Customer  $cust
     *
     * @return JsonResponse
     */
    public function show( Customer $cust ): JsonResponse
    {
        return response()->json( [ 'irrdb' => IrrdbPresenter::summary( $cust ) ] );
    }

    /**
     * Refresh a member's IRRDB data, as the scheduled irrdb:update-* commands do.
     *
     * Checked in this order, and refused before anything is started: the member's IRRDB source
     * and the web UI's rule (409), the installation (503), the limit per member (429), the
     * member's refresh lock - another refresh through this API, of whatever type - and its
     * update locks - the scheduled update, the web UI (409). The locks are then held for the
     * refresh, from here until it ends (RefreshMemberIrrdb). Only a refresh which was started
     * counts against the limit: it is counted under the locks, before it is handed to the queue -
     * with QUEUE_CONNECTION=sync it runs and gives the locks back inside the dispatch, so a count
     * after it would let a request which finds the locks free miss it - and should the queue
     * refuse it, the count is taken back under the locks as well (uncount()).
     *
     * Then the refresh is handed to the queue - deliberately not inside a transaction: with
     * QUEUE_CONNECTION=sync it runs right there, and its transactions would become savepoints of
     * one long transaction of the request. Whether it ran is in its record afterwards, as
     * FilteredPrefixesController finds out whether its job ran: completed is 200, failed 503 or
     * 500; still queued, it runs in a worker - 202, with Location for GET member/{cust}/irrdb.
     *
     * @param  RefreshIrrdb  $r
     * @param  Customer      $cust
     *
     * @return JsonResponse
     */
    public function refresh( RefreshIrrdb $r, Customer $cust ): JsonResponse
    {
        if( $refusal = MemberIrrdb::refusal( $cust, $r->protocol() ) ) {
            return response()->json( [ 'message' => $refusal[ 'message' ] . ' Nothing was started.', 'reason' => $refusal[ 'reason' ] ], 409 );
        }

        $runId = (string)Str::uuid();
        $job   = new RefreshMemberIrrdb( $cust->id, $runId, $r->types(), $r->protocol() );

        if( $unavailable = $job->unavailable() ) {
            return response()->json( [ 'message' => $unavailable[ 'message' ], 'reason' => $unavailable[ 'reason' ] ], 503 );
        }

        $key = 'provisioning-api:irrdb-refresh-limit:' . $cust->id;

        if( RateLimiter::tooManyAttempts( $key, self::REFRESH_LIMIT ) ) {
            $retryAfter = RateLimiter::availableIn( $key );

            return response()->json( [
                'message' => 'The IRRDB data of this member has been refreshed ' . self::REFRESH_LIMIT
                    . " times within the last hour already. Try again in {$retryAfter} seconds. Nothing was started.",
            ], 429 )->header( 'Retry-After', (string)$retryAfter );
        }

        // none of the locks is null: unavailable() has made sure that the cache can lock
        $member = IrrdbRefreshRuns::lock( $cust->id, $runId );

        if( $member !== null && !$member->get() ) {
            return $this->refreshRunning( $cust );
        }

        $locks = [];

        foreach( $r->types() as $type ) {
            $lock = UpdateDb::lockFor( $cust, $type, $runId );

            if( $lock !== null && !$lock->get() ) {
                foreach( $locks as $l ) {
                    $l?->release();
                }

                $member?->release();

                return $this->updateInProgress( $type );
            }

            $locks[] = $lock;
        }

        RateLimiter::hit( $key, self::REFRESH_WINDOW );

        IrrdbRefreshRuns::queued( $cust, $runId, $r->types(), $r->protocols(), Auth::user()->username );

        Log::notice( "Provisioning API: IRRDB refresh {$runId} (" . implode( '+', $r->types() ) . ', IPv'
            . implode( '+', $r->protocols() ) . ') of ' . config( 'ixp_fe.lang.customer.one' )
            . " {$cust->name} (id {$cust->id}) requested as " . Auth::user()->username );

        try {
            Bus::dispatch( $job );
        } catch( Throwable $e ) {
            Log::error( "Provisioning API: IRRDB refresh {$runId} could not be handed to the queue: "
                . get_class( $e ) . ': ' . $e->getMessage() );

            IrrdbRefreshRuns::failed( $cust->id, $runId, 'internal', 'The refresh could not be handed to the queue - see the application log.' );
            $this->uncount( $key );
            $job->releaseLocks();

            return response()->json( [
                'message' => 'The IRRDB refresh could not be handed to the queue, so it did not start. The application log says why.',
            ], 500 );
        }

        $run = IrrdbRefreshRuns::latest( $cust->id );

        if( ( $run[ 'id' ] ?? null ) === $runId && $run[ 'state' ] === 'completed' ) {
            return response()->json( [ 'irrdb' => IrrdbPresenter::summary( $cust ) ] );
        }

        if( ( $run[ 'id' ] ?? null ) === $runId && $run[ 'state' ] === 'failed' ) {
            return $this->failure( $cust, $run[ 'error' ] );
        }

        return response()->json( [ 'irrdb' => IrrdbPresenter::summary( $cust ) ], 202 )
            ->header( 'Location', route( 'api-v4-provisioning@member-irrdb-show', [ 'cust' => $cust->id ] ) )
            ->header( 'Retry-After', '10' );
    }

    /**
     * Take back the count of a refresh which did not start.
     *
     * Through the limiter's cache store rather than RateLimiter::decrement(), which increments by
     * -1 - an amount the memcached store refuses. A count of none left is cleared together with
     * its window, so that a refresh which did not start leaves nothing behind.
     *
     * @param  string  $key
     *
     * @return void
     */
    private function uncount( string $key ): void
    {
        $hits = Cache::store( config( 'cache.limiter' ) )->decrement( $key );

        if( !is_int( $hits ) || $hits < 1 ) {
            RateLimiter::clear( $key );
        }
    }

    /**
     * The 409 for a member with a refresh through this API queued or running - the holder of the
     * member's refresh lock, whose record names it.
     *
     * @param  Customer  $cust
     *
     * @return JsonResponse
     */
    private function refreshRunning( Customer $cust ): JsonResponse
    {
        $run = IrrdbPresenter::refresh( IrrdbRefreshRuns::latest( $cust->id ) );

        $which = $run !== null && in_array( $run[ 'state' ], [ 'queued', 'running' ], true )
            ? "IRRDB refresh {$run['id']} of this member is {$run['state']} since " . ( $run[ 'started_at' ] ?? $run[ 'queued_at' ] ) . '.'
            : 'Another IRRDB refresh of this member is queued or running.';

        return response()->json( [
            'message' => $which . " GET member/{$cust->id}/irrdb tells when it has ended. Nothing was started.",
            'reason'  => 'refresh_running',
        ], 409 );
    }

    /**
     * The 409 for a member whose IRRDB data of the given type is being updated by another process
     * than this API - the holder of its update lock.
     *
     * @param  string  $type
     *
     * @return JsonResponse
     */
    private function updateInProgress( string $type ): JsonResponse
    {
        return response()->json( [
            'message' => "Another process - the scheduled irrdb:update-{$type}-db, the web UI or a manual run - is "
                . "updating this member's IRRDB {$type} data right now. Nothing was started; try again in a few minutes.",
            'reason'  => 'update_in_progress',
        ], 409 );
    }

    /**
     * The answer for a refresh which ran in the request and failed.
     *
     * What it updated before it failed stays updated: every protocol of every type is a
     * transaction of its own.
     *
     * @param  Customer                                    $cust
     * @param  array{kind: string, message: string}|null   $error
     *
     * @return JsonResponse
     */
    private function failure( Customer $cust, ?array $error ): JsonResponse
    {
        $message = 'The IRRDB refresh failed: ' . rtrim( $error[ 'message' ] ?? 'unknown error', '.' )
            . ". GET member/{$cust->id}/irrdb shows what it had updated before.";

        return match( $error[ 'kind' ] ?? 'internal' ) {
            'irr_query'     => response()->json( [ 'message' => $message, 'reason' => 'irr_query_failed' ], 503 ),
            'configuration' => response()->json( [ 'message' => $message, 'reason' => 'querier_unavailable' ], 503 ),
            default         => response()->json( [ 'message' => $message ], 500 ),
        };
    }
}
