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

namespace IXP\Support\Provisioning\Presenters;

use Illuminate\Support\Carbon;

use IXP\Models\{
    Customer,
    IrrdbAsn,
    IrrdbPrefix
};

use IXP\Support\Provisioning\{
    IrrdbRefreshRuns,
    MemberIrrdb
};

use IXP\Tasks\Irrdb\UpdateDb;

/**
 * Provisioning API - a member's IRRDB data
 *
 * What GET member/{cust}/irrdb reports: the member's IRRDB source, the query utility of the
 * installation, per protocol whether the member is IRRDB filtered and what is queried for it,
 * and per kind and protocol how many prefixes and ASNs are stored and when they were last
 * updated. The stored entries themselves are not listed - a member can have hundreds of
 * thousands; the web UI lists them.
 *
 * And the member's latest refresh through POST member/{cust}/irrdb/refresh, from the record
 * IrrdbRefreshRuns keeps: its state and, per kind and protocol, its outcome.
 *
 * @author     KleyReX
 * @category   APIv4
 * @package    IXP\Support\Provisioning\Presenters
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class IrrdbPresenter
{
    /**
     * The member's IRRDB data as GET member/{cust}/irrdb reports it.
     *
     * @param  Customer  $c
     *
     * @return array<string,mixed>
     */
    public static function summary( Customer $c ): array
    {
        $updatedAt = MemberIrrdb::updatedAt( $c );

        $counts = [
            'prefix' => IrrdbPrefix::where( 'customer_id', $c->id )
                ->selectRaw( 'protocol, COUNT(*) AS n' )->groupBy( 'protocol' )->pluck( 'n', 'protocol' )->all(),
            'asn'    => IrrdbAsn::where( 'customer_id', $c->id )
                ->selectRaw( 'protocol, COUNT(*) AS n' )->groupBy( 'protocol' )->pluck( 'n', 'protocol' )->all(),
        ];

        $stored = [];

        foreach( MemberIrrdb::TYPES as $type ) {
            foreach( MemberIrrdb::PROTOCOLS as $p ) {
                $stored[ $type ][ "ipv{$p}" ] = [
                    'count'      => (int)( $counts[ $type ][ $p ] ?? 0 ),
                    'updated_at' => $updatedAt[ $type ][ "ipv{$p}" ],
                ];
            }
        }

        return [
            'custid'    => $c->id,
            'source'    => $c->irrdbConfig ? IrrdbSourcePresenter::toArray( $c->irrdbConfig ) : null,
            'querier'   => MemberIrrdb::querier(),
            'filtered'  => MemberIrrdb::filtered( $c ),
            'query'     => MemberIrrdb::query( $c ),
            'prefix'    => $stored[ 'prefix' ],
            'asn'       => $stored[ 'asn' ],
            'refresh'   => self::refresh( IrrdbRefreshRuns::latest( $c->id ) ),
        ];
    }

    /**
     * A refresh as IrrdbRefreshRuns records it, or null for none.
     *
     * A refresh which is still queued or running when its locks have expired is `lost`: the
     * process which was to run it never reported back - a queue worker which died, or none
     * running at all. They last UpdateDb::LOCK_SECONDS from when it was queued, and as long
     * again from when it started, when the job renews them.
     *
     * @param  array<string,mixed>|null  $run
     *
     * @return array<string,mixed>|null
     */
    public static function refresh( ?array $run ): ?array
    {
        if( $run === null ) {
            return null;
        }

        $state = $run[ 'state' ];

        if( in_array( $state, [ 'queued', 'running' ], true )
            && Carbon::parse( $run[ 'started_at' ] ?? $run[ 'queued_at' ] )->addSeconds( UpdateDb::LOCK_SECONDS )->isPast() ) {
            $state = 'lost';
        }

        return [
            'id'            => $run[ 'id' ],
            'state'         => $state,
            'types'         => $run[ 'types' ],
            'protocols'     => $run[ 'protocols' ],
            'queued_at'     => $run[ 'queued_at' ],
            'started_at'    => $run[ 'started_at' ],
            'finished_at'   => $run[ 'finished_at' ],
            'result'        => $run[ 'result' ],
            'error'         => $run[ 'error' ],
        ];
    }

    /**
     * The outcome of one IRRDB task (UpdatePrefixDb / UpdateAsnDb) from its result array, per
     * protocol - null for a protocol which was not refreshed:
     *
     *   - `updated`: the IRRDB answered and the stored data now matches the answer. `total` is
     *     the number of entries in the answer, `added` and `removed` how many were new and how
     *     many were no longer in it;
     *   - `irr_empty`: the IRRDB answered with nothing. Nothing was changed - the task does not
     *     delete a member's data on an empty answer, but alerts (see `message`);
     *   - `cleared`: the member is not filtered for the protocol, so its data for the protocol
     *     was deleted, as the scheduled update deletes it. How many entries that removed, the
     *     task does not report.
     *
     * The task's lists of new and removed entries are not taken over: a large member has
     * hundreds of thousands.
     *
     * @param  array<string,mixed>  $r          The task's result
     * @param  array<int,int>       $protocols  The protocols refreshed
     *
     * @return array<string,mixed>
     */
    public static function taskResult( array $r, array $protocols ): array
    {
        $out = [];

        foreach( MemberIrrdb::PROTOCOLS as $p ) {
            $v = $r[ "v{$p}" ];

            $out[ "ipv{$p}" ] = match( true ) {
                !in_array( $p, $protocols, true )   => null,
                !$v[ 'dbUpdated' ]                  => [ 'outcome' => 'irr_empty', 'total' => 0, 'added' => 0, 'removed' => 0 ],
                $v[ 'count' ] > 0                   => [ 'outcome' => 'updated', 'total' => $v[ 'count' ],
                                                         'added' => count( $v[ 'new' ] ), 'removed' => count( $v[ 'stale' ] ) ],
                default                             => [ 'outcome' => 'cleared', 'total' => 0, 'added' => 0, 'removed' => null ],
            };
        }

        $out[ 'message' ] = is_string( $r[ 'msg' ] ) && trim( $r[ 'msg' ] ) !== '' ? trim( $r[ 'msg' ] ) : null;

        $out[ 'seconds' ] = [
            'network'    => round( (float)$r[ 'netTime' ], 3 ),
            'database'   => round( (float)$r[ 'dbTime' ], 3 ),
            'processing' => round( (float)$r[ 'procTime' ], 3 ),
        ];

        return $out;
    }
}
