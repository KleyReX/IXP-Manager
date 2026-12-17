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

namespace IXP\Support\Provisioning;

use Illuminate\Contracts\Cache\{
    Lock,
    LockProvider
};
use Illuminate\Support\Facades\Cache;

use IXP\Models\Customer;

use IXP\Tasks\Irrdb\UpdateDb;

/**
 * The latest IRRDB refresh of a member through POST member/{cust}/irrdb/refresh, as GET
 * member/{cust}/irrdb reports it - kept in the cache, one entry per member, for TTL seconds.
 *
 * There is no history: a member's next refresh replaces the record of the previous one. What
 * a refresh changed lasts in irrdb_prefix, irrdb_asn and irrdb_update_logs; the record only
 * tells the caller which queued it how it went. It holds counts and outcomes, never the
 * prefixes and ASNs themselves, which would not fit into a cache entry for a large member.
 *
 * Only the holder of the member's refresh lock (lock()) and of its IRRDB update locks for the
 * refresh (UpdateDb::lockFor()), both with the refresh's id as owner, writes the record: the
 * request records `queued` once it holds them, the job the rest before it releases them. The
 * update locks are per kind of data, as the scheduled update takes them, and the record is per
 * member; the refresh lock makes a member's refreshes take turns whatever they refresh. A state
 * is written only into the record of the same refresh, so a late write cannot overwrite a newer
 * refresh's record.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class IrrdbRefreshRuns
{
    /**
     * How long the record of a member's latest refresh is kept, in seconds: a week.
     */
    public const int TTL = 604800;

    /**
     * The record of the member's latest refresh, or null if there is none (any more).
     *
     * @param  int  $custId
     *
     * @return array<string,mixed>|null
     */
    public static function latest( int $custId ): ?array
    {
        $run = Cache::get( self::key( $custId ) );

        return is_array( $run ) ? $run : null;
    }

    /**
     * Record a refresh which has been requested and not yet started.
     *
     * @param  Customer          $c
     * @param  string            $id           The refresh's id
     * @param  array<int,string> $types        'prefix' and / or 'asn'
     * @param  array<int,int>    $protocols    4 and / or 6
     * @param  string            $requestedBy  The username of the key's owner, for the log
     *
     * @return void
     */
    public static function queued( Customer $c, string $id, array $types, array $protocols, string $requestedBy ): void
    {
        Cache::put( self::key( $c->id ), [
            'id'            => $id,
            'custid'        => $c->id,
            'types'         => $types,
            'protocols'     => $protocols,
            'requested_by'  => $requestedBy,
            'state'         => 'queued',
            'queued_at'     => now()->toIso8601String(),
            'started_at'    => null,
            'finished_at'   => null,
            'result'        => array_fill_keys( MemberIrrdb::TYPES, null ),
            'error'         => null,
        ], self::TTL );
    }

    /**
     * Record that the refresh has started.
     *
     * @param  int     $custId
     * @param  string  $id
     *
     * @return void
     */
    public static function running( int $custId, string $id ): void
    {
        self::update( $custId, $id, [ 'state' => 'running', 'started_at' => now()->toIso8601String() ] );
    }

    /**
     * Record that the refresh has completed, with its result per type.
     *
     * @param  int                       $custId
     * @param  string                    $id
     * @param  array<string,array|null>  $result
     *
     * @return void
     */
    public static function completed( int $custId, string $id, array $result ): void
    {
        self::update( $custId, $id, [ 'state' => 'completed', 'finished_at' => now()->toIso8601String(), 'result' => $result ] );
    }

    /**
     * Record that the refresh has failed - with the result of what it completed before, if given.
     *
     * @param  int                            $custId
     * @param  string                         $id
     * @param  string                         $kind     irr_query, configuration or internal
     * @param  string                         $message  What the caller may be told
     * @param  array<string,array|null>|null  $result   Null to keep the recorded result
     *
     * @return void
     */
    public static function failed( int $custId, string $id, string $kind, string $message, ?array $result = null ): void
    {
        $changes = [
            'state'         => 'failed',
            'finished_at'   => now()->toIso8601String(),
            'error'         => [ 'kind' => $kind, 'message' => $message ],
        ];

        if( $result !== null ) {
            $changes[ 'result' ] = $result;
        }

        self::update( $custId, $id, $changes );
    }

    /**
     * Whether this is the first time the queue delivers the refresh's job - true exactly once
     * per refresh, for as long as its locks can last.
     *
     * A queue delivers a job again when it has not finished within the connection's
     * `retry_after`, which a long refresh exceeds.
     *
     * @param  int     $custId
     * @param  string  $id
     *
     * @return bool
     */
    public static function firstDelivery( int $custId, string $id ): bool
    {
        return Cache::add( self::key( $custId ) . ":{$id}:started", true, UpdateDb::LOCK_SECONDS );
    }

    /**
     * The lock a refresh of the member holds from the request to its end, beside its update locks
     * - or null if the cache store cannot provide locks.
     *
     * Taken with the refresh's id as owner, and released by whoever gets it again with that id,
     * as the update locks (UpdateDb::lockFor()); it lasts as long as they do.
     *
     * @param  int          $custId
     * @param  string|null  $owner   The refresh's id; null for a random owner
     *
     * @return Lock|null
     */
    public static function lock( int $custId, ?string $owner = null ): ?Lock
    {
        $store = Cache::getStore();

        if( !$store instanceof LockProvider || !UpdateDb::locksSupported() ) {
            return null;
        }

        return $store->lock( self::key( $custId ) . ':lock', UpdateDb::LOCK_SECONDS, $owner );
    }

    /**
     * Change the record of the given refresh, if it is still the member's latest.
     *
     * @param  int                  $custId
     * @param  string               $id
     * @param  array<string,mixed>  $changes
     *
     * @return void
     */
    private static function update( int $custId, string $id, array $changes ): void
    {
        $run = self::latest( $custId );

        if( $run === null || ( $run[ 'id' ] ?? null ) !== $id ) {
            return;
        }

        Cache::put( self::key( $custId ), array_merge( $run, $changes ), self::TTL );
    }

    /**
     * The cache key of the member's record.
     *
     * @param  int  $custId
     *
     * @return string
     */
    private static function key( int $custId ): string
    {
        return "provisioning-api:irrdb-refresh:{$custId}";
    }
}
