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

use IXP\Contracts\IrrQuerier;
use IXP\Exceptions\ConfigurationException;
use IXP\Models\Customer;

/**
 * A member's IRRDB data without counting it: whether it can be refreshed, what is queried for
 * it and when it was last updated.
 *
 * The same predicates the IRRDB tasks (UpdatePrefixDb / UpdateAsnDb) and the web UI apply, so
 * that what is reported here is what the scheduled irrdb:update-* commands, the web UI's update
 * button and POST member/{cust}/irrdb/refresh do. Everything here is cheap - a few indexed
 * queries, no counting of the stored prefixes and ASNs, nothing written - so that a check of a
 * member's state can call it for every member it looks at. Only GET member/{cust}/irrdb counts
 * the stored entries (IrrdbPresenter::summary()).
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class MemberIrrdb
{
    /**
     * The kinds of IRRDB data, in the order a refresh updates them.
     */
    public const array TYPES = [ 'prefix', 'asn' ];

    /**
     * The protocols, in the order a refresh updates them.
     */
    public const array PROTOCOLS = [ 4, 6 ];

    /**
     * The refusal of the web UI for a member which is not a route server client with IRRDB
     * filtering (IXP\Http\Requests\Irrdb::withValidator()), word for word.
     */
    public const string WEB_REFUSAL = 'IRRDB only applies to customers who are route server clients which are configured for IRRDB filtering.';

    /**
     * Why the member's IRRDB data cannot be refreshed - for one protocol or, with null, for
     * either - or null when it can. The message says what is wrong, not what a caller did about
     * it.
     *
     *   - `no_irrdb_source`: the member has no IRRDB source, or one which no longer exists.
     *     There is nothing to query, and the tasks would delete what is stored instead. The
     *     web UI does not check this.
     *   - `not_rs_filtered`: the web UI's rule - a route server client over the protocol, and
     *     IRRDB filtered on any VLAN interface - with its message.
     *
     * @param  Customer  $c
     * @param  int|null  $protocol  4, 6, or null for either
     *
     * @return array{reason: string, message: string}|null
     */
    public static function refusal( Customer $c, ?int $protocol = null ): ?array
    {
        if( !$c->irrdbConfig ) {
            return [
                'reason'  => 'no_irrdb_source',
                'message' => 'This member has no IRRDB source, so there is nothing to query - an update would delete its '
                    . 'stored prefixes and ASNs instead. Set `irrdb` with PATCH member/{cust} first (GET irrdb-source '
                    . 'lists the sources).',
            ];
        }

        if( !( $c->routeServerClient( $protocol ) && $c->irrdbFiltered() ) ) {
            return [
                'reason'  => 'not_rs_filtered',
                'message' => self::WEB_REFUSAL . ( $protocol !== null ? " This member is not one over IPv{$protocol}." : '' ),
            ];
        }

        return null;
    }

    /**
     * Per protocol, whether the member's IRRDB data is kept: a route server client over the
     * protocol and IRRDB filtered - the condition under which the tasks query the IRRDB rather
     * than delete what is stored.
     *
     * @param  Customer  $c
     *
     * @return array{ipv4: bool, ipv6: bool}
     */
    public static function filtered( Customer $c ): array
    {
        $filtered = $c->irrdbFiltered();

        return [
            'ipv4' => $filtered && $c->routeServerClient( 4 ),
            'ipv6' => $filtered && $c->routeServerClient( 6 ),
        ];
    }

    /**
     * Per protocol, what bgpq3 / bgpq4 is asked for: the member's AS macro for the protocol, or
     * its AS number as `as<n>` - Customer::asMacro() as the tasks call it.
     *
     * @param  Customer  $c
     *
     * @return array{ipv4: string, ipv6: string}
     */
    public static function query( Customer $c ): array
    {
        return [
            'ipv4' => (string)$c->asMacro( 4, 'as' ),
            'ipv6' => (string)$c->asMacro( 6, 'as' ),
        ];
    }

    /**
     * When each kind of the member's IRRDB data was last updated successfully, per protocol, as
     * the tasks record it in irrdb_update_logs - ISO 8601, or null for never.
     *
     * An update which found the IRRDB answer empty, or which deleted the data of a protocol the
     * member is not filtered for, does not count.
     *
     * @param  Customer  $c
     *
     * @return array{prefix: array{ipv4: ?string, ipv6: ?string}, asn: array{ipv4: ?string, ipv6: ?string}}
     */
    public static function updatedAt( Customer $c ): array
    {
        $log = $c->irrdbUpdateLog;

        return [
            'prefix' => [
                'ipv4' => $log?->prefix_v4?->toIso8601String(),
                'ipv6' => $log?->prefix_v6?->toIso8601String(),
            ],
            'asn' => [
                'ipv4' => $log?->asn_v4?->toIso8601String(),
                'ipv6' => $log?->asn_v6?->toIso8601String(),
            ],
        ];
    }

    /**
     * The IRRDB query utility of this installation - `bgpq3` or `bgpq4` - or null when it is
     * switched off (IXP_IRRDB_UTILITY=none), unknown, or its executable cannot be found.
     *
     * Resolves the utility as the tasks do, which checks the configured path; nothing is run.
     *
     * @return string|null
     */
    public static function querier(): ?string
    {
        try {
            app( IrrQuerier::class );
        } catch( ConfigurationException ) {
            return null;
        }

        return config( 'ixp.irrdb.utility' );
    }
}
