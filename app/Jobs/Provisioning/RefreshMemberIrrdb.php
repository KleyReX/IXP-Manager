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

namespace IXP\Jobs\Provisioning;

use Throwable;

use Illuminate\Cache\Lock as CacheLock;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Queue\{
    InteractsWithQueue,
    MaxAttemptsExceededException,
    TimeoutExceededException
};
use Illuminate\Support\Facades\{
    DB,
    Log
};

use IXP\Contracts\IrrQuerier;

use IXP\Exceptions\{
    ConfigurationException,
    GeneralException,
    ProcessException
};

use IXP\Jobs\Job;

use IXP\Models\Customer;

use IXP\Support\Provisioning\{
    IrrdbRefreshRuns,
    MemberIrrdb
};

use IXP\Support\Provisioning\Presenters\IrrdbPresenter;

use IXP\Tasks\Irrdb\{
    UpdateAsnDb,
    UpdateDb,
    UpdatePrefixDb
};

/**
 * Refresh a member's IRRDB data - for POST member/{cust}/irrdb/refresh.
 *
 * Runs the tasks the scheduled irrdb:update-prefix-db / irrdb:update-asn-db commands and the
 * web UI's UpdateIrrdb job run (UpdatePrefixDb, UpdateAsnDb), unchanged: the bgpq3 / bgpq4
 * query, the comparison with what is stored, one transaction per protocol, the guard against an
 * empty IRRDB answer, the route server cache and irrdb_update_logs. UpdateIrrdb itself does one
 * kind of data only and keeps its result, with every new and removed entry, for the web UI's
 * pages; this job does both kinds and records counts only (IrrdbRefreshRuns).
 *
 * The request takes the member's refresh lock (IrrdbRefreshRuns::lock()) and its update locks
 * (UpdateDb::lockFor()) with the refresh's id as their owner before it queues the job, and this
 * job releases them once the refresh has ended, however it ended - so that from the request to
 * the end of the refresh the scheduled update, the web UI and another refresh leave the member
 * alone. The job renews them when it starts, for their full lifetime: a job which waited in the
 * queue for most of it still holds them for as long as the worker lets it run. A job which
 * starts when they have expired - queued for longer than they last - does nothing, as somebody
 * else may be updating the member by then.
 *
 * It runs where the installation runs its jobs: in the request with QUEUE_CONNECTION=sync (the
 * default), in a queue worker otherwise. For a worker:
 *
 *   - `tries` is 1: a failed refresh is reported, not repeated against the IRRDB;
 *   - `timeout` is UpdateDb::LOCK_SECONDS, the lifetime of the locks, rather than the worker's
 *     default of 60 seconds which a large member exceeds;
 *   - a queue delivers a job again when it has not finished within its connection's
 *     `retry_after` (90 seconds in config/queue.php). The worker refuses that second delivery,
 *     as the job has used its one try, and failed() leaves the running refresh alone; should
 *     one reach handle() all the same, it does nothing (IrrdbRefreshRuns::firstDelivery()).
 *
 * A failure is recorded and logged, not thrown: the failed_jobs table is left to a refresh
 * which ended without reaching that point - a timeout, a dead worker.
 *
 * @author     KleyReX
 * @category   Jobs
 * @package    IXP\Jobs\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class RefreshMemberIrrdb extends Job implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue;

    /**
     * Run once, never retried.
     *
     * @var int
     */
    public int $tries = 1;

    /**
     * A worker stops the job after the lifetime of the locks it holds, which it renews when it
     * starts.
     *
     * @var int
     */
    public int $timeout = UpdateDb::LOCK_SECONDS;

    /**
     * A job the worker stops is failed, not released back onto the queue.
     *
     * @var bool
     */
    public bool $failOnTimeout = true;

    /**
     * Whether handle() has come to an end - for the shutdown function.
     *
     * @var bool
     */
    private bool $finished = false;

    /**
     * The result so far, per type.
     *
     * @var array<string,array|null>
     */
    private array $result = [];

    /**
     * @param  int                $customerId  The member - by id, so that the job reads it when it runs
     * @param  string             $runId       The refresh's id, the owner of its locks
     * @param  array<int,string>  $types       'prefix' and / or 'asn', in this order
     * @param  int|null           $protocol    4, 6, or null for both
     */
    public function __construct( public readonly int $customerId, public readonly string $runId,
                                 public readonly array $types, public readonly ?int $protocol )
    {}

    /**
     * Why this installation cannot run a refresh, or null when it can.
     *
     * @return array{reason: string, message: string}|null
     */
    public function unavailable(): ?array
    {
        if( !app_env_is( 'testing' ) && !$this->havePersistentCache() ) {
            return [
                'reason'  => 'cache_unsuitable',
                'message' => 'IRRDB refreshes need a persistent cache, and the cache of this installation (CACHE_DRIVER) '
                    . 'is not one. Nothing was started.',
            ];
        }

        if( !UpdateDb::locksSupported() ) {
            return [
                'reason'  => 'cache_unsuitable',
                'message' => 'The cache of this installation (CACHE_DRIVER) cannot provide locks, which IRRDB refreshes '
                    . 'need to keep out of the way of the scheduled update and the web UI. Nothing was started.',
            ];
        }

        try {
            app( IrrQuerier::class );
        } catch( ConfigurationException $e ) {
            return [
                'reason'  => 'querier_unavailable',
                'message' => 'IRRDB queries are not available on this installation: ' . rtrim( $e->getMessage(), '.' )
                    . '. Nothing was started.',
            ];
        }

        return null;
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle(): void
    {
        if( !IrrdbRefreshRuns::firstDelivery( $this->customerId, $this->runId ) ) {
            Log::warning( "Provisioning API: IRRDB refresh {$this->runId} was delivered again - ignored" );
            return;
        }

        // a fatal error - the memory limit, the execution time limit - skips catch and finally:
        register_shutdown_function( $this->shutdown( ... ) );

        $level        = DB::transactionLevel();
        $this->result = array_fill_keys( MemberIrrdb::TYPES, null );

        try {
            if( !$this->renewLocks() ) {
                IrrdbRefreshRuns::failed( $this->customerId, $this->runId, 'internal', 'The refresh no longer held its locks '
                    . 'when it started - it was queued for longer than they last (' . UpdateDb::LOCK_SECONDS . ' seconds), or the '
                    . 'cache lost them - so nothing was done.' );

                Log::warning( "Provisioning API: IRRDB refresh {$this->runId} of member id {$this->customerId} no longer held "
                    . 'its locks when it started, so nothing was done' );
                return;
            }

            $irrdb = app( IrrQuerier::class );

            if( !( $c = Customer::find( $this->customerId ) ) ) {
                IrrdbRefreshRuns::failed( $this->customerId, $this->runId, 'internal', 'The member no longer exists.' );
                return;
            }

            IrrdbRefreshRuns::running( $this->customerId, $this->runId );

            $protocols = $this->protocol !== null ? [ $this->protocol ] : null;

            foreach( $this->types as $type ) {
                $task = $type === 'asn' ? new UpdateAsnDb( $irrdb, $c, $protocols ) : new UpdatePrefixDb( $irrdb, $c, $protocols );

                $this->result[ $type ] = IrrdbPresenter::taskResult( $task->update(), $protocols ?? MemberIrrdb::PROTOCOLS );
            }

            IrrdbRefreshRuns::completed( $this->customerId, $this->runId, $this->result );

            Log::notice( "Provisioning API: IRRDB refresh {$this->runId} of " . config( 'ixp_fe.lang.customer.one' )
                . " {$c->name} (id {$c->id}) completed - " . $this->outcomes() . ' - as '
                . ( IrrdbRefreshRuns::latest( $c->id )[ 'requested_by' ] ?? 'unknown' ) );
        } catch( Throwable $e ) {
            // the tasks roll back on an Exception only:
            if( DB::transactionLevel() > $level ) {
                DB::rollBack( $level );
            }

            $kind = self::kind( $e );

            IrrdbRefreshRuns::failed( $this->customerId, $this->runId, $kind,
                $kind === 'internal' ? 'Internal error - see the application log.' : $e->getMessage(), $this->result );

            Log::error( "Provisioning API: IRRDB refresh {$this->runId} of member id {$this->customerId} failed: "
                . get_class( $e ) . ': ' . $e->getMessage() );
        } finally {
            $this->finished = true;
            $this->releaseLocks();
        }
    }

    /**
     * The job failed outside handle() - the worker stopped it, or refused a second delivery.
     *
     * @param  Throwable|null  $e
     *
     * @return void
     */
    public function failed( ?Throwable $e ): void
    {
        $run    = IrrdbRefreshRuns::latest( $this->customerId );
        $active = ( $run[ 'id' ] ?? null ) === $this->runId && in_array( $run[ 'state' ] ?? null, [ 'queued', 'running' ], true );

        // A second delivery, refused by the worker: the first is running or has ended. Unless
        // the first never got as far as starting the refresh, there is nothing to do. (A
        // TimeoutExceededException is a MaxAttemptsExceededException too, but means that this
        // refresh was stopped.)
        if( $e instanceof MaxAttemptsExceededException && !$e instanceof TimeoutExceededException
                && !( $active && $run[ 'state' ] === 'queued' ) ) {
            Log::warning( "Provisioning API: IRRDB refresh {$this->runId} was delivered again - ignored" );
            return;
        }

        if( $active ) {
            IrrdbRefreshRuns::failed( $this->customerId, $this->runId, 'internal', $e instanceof TimeoutExceededException
                ? 'The refresh took longer than ' . UpdateDb::LOCK_SECONDS . ' seconds and was stopped.'
                : 'Internal error - see the application log.' );
        }

        Log::error( "Provisioning API: IRRDB refresh {$this->runId} of member id {$this->customerId} failed: "
            . ( $e ? get_class( $e ) . ': ' . $e->getMessage() : 'unknown error' ) );

        $this->releaseLocks();
    }

    /**
     * Release the refresh's locks, held under its id - the member's refresh lock last, so that a
     * refresh which finds it free finds the update locks free as well. Releasing a lock which is
     * not held, or no longer held under this id, does nothing.
     *
     * @return void
     */
    public function releaseLocks(): void
    {
        foreach( $this->types as $type ) {
            UpdateDb::lockFor( $this->customerId, $type, $this->runId )?->release();
        }

        IrrdbRefreshRuns::lock( $this->customerId, $this->runId )?->release();
    }

    /**
     * Renew the refresh's locks for their full lifetime from now - as long as the worker lets the
     * job run. False if the refresh does not hold all of them any more: they expired while it was
     * queued, or the cache lost them.
     *
     * Every lock of Laravel's cache stores can be renewed, by its owner only; one which cannot
     * throws, and the refresh fails.
     *
     * @return bool
     */
    private function renewLocks(): bool
    {
        $locks   = array_map( fn( string $type ) => UpdateDb::lockFor( $this->customerId, $type, $this->runId ), $this->types );
        $locks[] = IrrdbRefreshRuns::lock( $this->customerId, $this->runId );

        foreach( $locks as $lock ) {
            if( !$lock instanceof CacheLock || !$lock->refresh() ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Registered as a shutdown function by handle(): record a refresh which the end of the PHP
     * process interrupted, and release its locks.
     *
     * @return void
     */
    private function shutdown(): void
    {
        if( $this->finished ) {
            return;
        }

        $error = error_get_last();

        IrrdbRefreshRuns::failed( $this->customerId, $this->runId, 'internal',
            'The PHP process ended during the refresh - see the application log.', $this->result );

        Log::error( "Provisioning API: IRRDB refresh {$this->runId} of member id {$this->customerId} ended with the PHP process: "
            . ( $error[ 'message' ] ?? 'unknown' ) );

        $this->releaseLocks();
    }

    /**
     * What kind of failure an exception is.
     *
     * @param  Throwable  $e
     *
     * @return string
     */
    private static function kind( Throwable $e ): string
    {
        return match( true ) {
            $e instanceof ProcessException,
            $e instanceof ProcessTimedOutException,
            $e instanceof GeneralException          => 'irr_query',
            $e instanceof ConfigurationException    => 'configuration',
            default                                 => 'internal',
        };
    }

    /**
     * The outcomes of the refresh in a few words, for the log.
     *
     * @return string
     */
    private function outcomes(): string
    {
        $parts = [];

        foreach( $this->result as $type => $result ) {
            if( $result === null ) {
                continue;
            }

            foreach( MemberIrrdb::PROTOCOLS as $p ) {
                if( $o = $result[ "ipv{$p}" ] ) {
                    $parts[] = "{$type} IPv{$p} {$o['outcome']}" . ( $o[ 'outcome' ] === 'updated'
                        ? " ({$o['total']}, +{$o['added']} -{$o['removed']})" : '' );
                }
            }
        }

        return implode( ', ', $parts );
    }
}
