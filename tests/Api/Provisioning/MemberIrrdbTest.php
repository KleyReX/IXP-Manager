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

namespace Tests\Api\Provisioning;

use Illuminate\Support\Carbon;

use IXP\Models\{
    IrrdbConfig,
    IrrdbUpdateLog
};

use IXP\Support\Provisioning\MemberIrrdb;
use IXP\Support\Provisioning\Presenters\IrrdbSourcePresenter;

use Tests\Api\Provisioning\Concerns\IrrdbMembers;
use Tests\TestCase;

/**
 * GET member/{cust}/irrdb, and the predicates of MemberIrrdb behind it.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class MemberIrrdbTest extends TestCase
{
    use IrrdbMembers;

    public function test_show_reports_source_querier_filtering_query_counts_and_updates(): void
    {
        $c = $this->irrdbMember( [ 'ipv6enabled' => false ], [ 'peeringmacro' => 'AS-EXAMPLE' ] );

        $this->storePrefixes( $c, 4, [ '192.0.2.0/24', '198.51.100.0/24', '203.0.113.0/24' ] );
        $this->storePrefixes( $c, 6, [ '2001:db8::/32' ] );
        $this->storeAsns( $c, 4, [ 64511, 64512 ] );

        IrrdbUpdateLog::create( [ 'cust_id' => $c->id, 'prefix_v4' => '2026-12-01 10:00:00', 'asn_v4' => '2026-12-02 11:00:00' ] );

        $this->mockQuerier();

        $this->irrdbApi( 'GET', "member/{$c->id}/irrdb" )
            ->assertOk()
            ->assertExactJson( [ 'irrdb' => [
                'custid'   => $c->id,
                'source'   => IrrdbSourcePresenter::toArray( IrrdbConfig::findOrFail( $c->irrdb ) ),
                'querier'  => 'bgpq3',
                'filtered' => [ 'ipv4' => true, 'ipv6' => false ],
                'query'    => [ 'ipv4' => 'AS-EXAMPLE', 'ipv6' => 'AS-EXAMPLE' ],
                'prefix'   => [
                    'ipv4' => [ 'count' => 3, 'updated_at' => Carbon::parse( '2026-12-01 10:00:00' )->toIso8601String() ],
                    'ipv6' => [ 'count' => 1, 'updated_at' => null ],
                ],
                'asn'      => [
                    'ipv4' => [ 'count' => 2, 'updated_at' => Carbon::parse( '2026-12-02 11:00:00' )->toIso8601String() ],
                    'ipv6' => [ 'count' => 0, 'updated_at' => null ],
                ],
                'refresh'  => null,
            ] ] );
    }

    public function test_the_query_is_what_bgpq_gets(): void
    {
        $c = $this->irrdbMember( [], [ 'autsys' => 64500 ] );
        $this->assertSame( [ 'ipv4' => 'as64500', 'ipv6' => 'as64500' ], MemberIrrdb::query( $c ) );

        $c->update( [ 'peeringmacro' => 'AS-EXAMPLE', 'peeringmacrov6' => 'AS-EXAMPLE-V6' ] );
        $this->assertSame( [ 'ipv4' => 'AS-EXAMPLE', 'ipv6' => 'AS-EXAMPLE-V6' ], MemberIrrdb::query( $c ) );
    }

    public function test_filtered_follows_the_rule_of_the_tasks(): void
    {
        $this->assertSame( [ 'ipv4' => true, 'ipv6' => true ], MemberIrrdb::filtered( $this->irrdbMember() ) );
        $this->assertSame( [ 'ipv4' => false, 'ipv6' => true ], MemberIrrdb::filtered( $this->irrdbMember( [ 'ipv4enabled' => false ] ) ) );
        $this->assertSame( [ 'ipv4' => false, 'ipv6' => false ], MemberIrrdb::filtered( $this->irrdbMember( [ 'irrdbfilter' => false ] ) ) );
        $this->assertSame( [ 'ipv4' => false, 'ipv6' => false ], MemberIrrdb::filtered( $this->irrdbMember( [ 'rsclient' => false ] ) ) );
    }

    public function test_a_member_without_source_or_filtering(): void
    {
        $c = $this->irrdbMember( [ 'irrdbfilter' => false ], [ 'irrdb' => null ] );

        $this->mockQuerier();

        $this->irrdbApi( 'GET', "member/{$c->id}/irrdb" )
            ->assertOk()
            ->assertJsonPath( 'irrdb.source', null )
            ->assertJsonPath( 'irrdb.filtered', [ 'ipv4' => false, 'ipv6' => false ] )
            ->assertJsonPath( 'irrdb.prefix.ipv4', [ 'count' => 0, 'updated_at' => null ] );
    }

    public function test_the_querier_is_null_when_the_utility_cannot_be_used(): void
    {
        $c = $this->irrdbMember();

        $this->noQuerier();
        $this->irrdbApi( 'GET', "member/{$c->id}/irrdb" )->assertOk()->assertJsonPath( 'irrdb.querier', null );

        config( [ 'ixp.irrdb.utility' => 'bgpq4', 'ixp.irrdb.bgpq4.path' => '/nonexistent/bgpq4' ] );
        $this->irrdbApi( 'GET', "member/{$c->id}/irrdb" )->assertOk()->assertJsonPath( 'irrdb.querier', null );
    }

    public function test_refusal_names_a_missing_source_before_the_web_rule(): void
    {
        $this->assertNull( MemberIrrdb::refusal( $this->irrdbMember() ) );
        $this->assertNull( MemberIrrdb::refusal( $this->irrdbMember(), 6 ) );

        $refusal = MemberIrrdb::refusal( $this->irrdbMember( [ 'irrdbfilter' => false ], [ 'irrdb' => null ] ) );
        $this->assertSame( 'no_irrdb_source', $refusal[ 'reason' ] );
        $this->assertStringNotContainsString( 'started', $refusal[ 'message' ] );

        $refusal = MemberIrrdb::refusal( $this->irrdbMember( [ 'ipv6enabled' => false ] ), 6 );
        $this->assertSame( 'not_rs_filtered', $refusal[ 'reason' ] );
        $this->assertSame( MemberIrrdb::WEB_REFUSAL . ' This member is not one over IPv6.', $refusal[ 'message' ] );

        $this->assertNull( MemberIrrdb::refusal( $this->irrdbMember( [ 'ipv6enabled' => false ] ) ) );
    }

    public function test_show_unknown_member_is_404(): void
    {
        $this->irrdbApi( 'GET', 'member/99999999/irrdb' )->assertNotFound();
    }

    public function test_show_needs_a_superuser_key(): void
    {
        $c = $this->irrdbMember();

        $this->irrdbApi( 'GET', "member/{$c->id}/irrdb", [], self::API_KEY_CUSTADMIN )->assertForbidden();
    }
}
