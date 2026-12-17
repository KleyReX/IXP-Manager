<?php

namespace IXP\Support\Provisioning\Presenters;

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

use IXP\Models\{
    Customer,
    IrrdbAsn,
    IrrdbPrefix
};

use IXP\Support\Provisioning\MemberIrrdb;

/**
 * Provisioning API - a member's IRRDB data
 *
 * What GET member/{cust}/irrdb reports: the member's IRRDB source, the query utility of the
 * installation, per protocol whether the member is IRRDB filtered and what is queried for it,
 * and per kind and protocol how many prefixes and ASNs are stored and when they were last
 * updated. The stored entries themselves are not listed - a member can have hundreds of
 * thousands; the web UI lists them.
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
        ];
    }
}
