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

use Illuminate\Support\Facades\Queue;

use IXP\Support\Provisioning\MemberIrrdb;

use IXP\Utils\View\Alert\Alert;

use PHPUnit\Framework\Attributes\DataProvider;

use Tests\Api\Provisioning\Concerns\IrrdbMembers;
use Tests\TestCase;

/**
 * POST member/{cust}/irrdb/refresh refuses the members the web UI's update button refuses.
 *
 * The web checks a member in IXP\Http\Requests\Irrdb::withValidator() - a route server client
 * over the protocol, IRRDB filtered - and throws IrrdbManage, which redirects back with an
 * alert. That check is inline and cannot be called from elsewhere, so MemberIrrdb::refusal()
 * repeats it and this test holds the two to the same verdict, and the same message, for every
 * combination of the VLAN interface flags it reads. If the web rule changes, this test fails.
 *
 * One deliberate difference is not covered: the API also refuses a member without an IRRDB
 * source, which the web does not check (see IrrdbRefreshTest).
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class IrrdbRefreshParityTest extends TestCase
{
    use IrrdbMembers;

    /**
     * Every combination of the flags of the member's VLAN interface.
     *
     * @return array<string,array{0: array<string,bool>}>
     */
    public static function variants(): array
    {
        $variants = [];

        foreach( [ true, false ] as $rsclient ) {
            foreach( [ true, false ] as $irrdbfilter ) {
                foreach( [ true, false ] as $v4 ) {
                    foreach( [ true, false ] as $v6 ) {
                        $flags = [ 'rsclient' => $rsclient, 'irrdbfilter' => $irrdbfilter, 'ipv4enabled' => $v4, 'ipv6enabled' => $v6 ];

                        $variants[ implode( ' ', array_map( fn( $k, $v ) => ( $v ? '+' : '-' ) . $k, array_keys( $flags ), $flags ) ) ] = [ $flags ];
                    }
                }
            }
        }

        return $variants;
    }

    #[DataProvider( 'variants' )]
    public function test_the_api_refuses_whom_the_web_refuses( array $flags ): void
    {
        Queue::fake();
        $this->mockQuerier();

        foreach( MemberIrrdb::PROTOCOLS as $p ) {
            // a member per protocol: an accepted refresh holds the member's locks until it has run
            $c = $this->irrdbMember( $flags );

            $this->flushSession();

            $web = $this->actingAs( $this->getSuperUser() )->get( "irrdb/update/{$c->id}/prefix/{$p}" );

            $webAccepts = $web->isRedirect( route( 'irrdb@list', [ 'cust' => $c->id, 'type' => 'prefix', 'protocol' => $p ] ) );
            $alerts     = session( 'ixp.utils.view.alerts' ) ?? [];

            $api = $this->irrdbApi( 'POST', "member/{$c->id}/irrdb/refresh", [ 'type' => 'prefix', 'protocol' => $p ] );

            $this->assertContains( $api->status(), [ 202, 409 ], "IPv{$p}" );
            $this->assertSame( $webAccepts, $api->status() === 202, "IPv{$p}: the web " . ( $webAccepts ? 'accepts' : 'refuses' ) );

            if( !$webAccepts ) {
                $this->assertCount( 1, $alerts );
                $this->assertSame( Alert::DANGER, $alerts[ 0 ]->class() );
                $this->assertSame( MemberIrrdb::WEB_REFUSAL, $alerts[ 0 ]->message(), 'the web UI changed its message' );

                $api->assertJsonPath( 'reason', 'not_rs_filtered' );
                $this->assertStringStartsWith( $alerts[ 0 ]->message(), $api->json( 'message' ) );
            }
        }
    }
}
