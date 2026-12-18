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

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

use IXP\Models\{
    Customer,
    PhysicalInterface,
    VirtualInterface
};

use Tests\Api\Provisioning\Concerns\ProvisionsConnections;
use Tests\TestCase;

/**
 * What the connection and physical interface writes report without refusing - `warnings`.
 *
 * The inherited web helpers report through AlertContainer, into the session of a page view an
 * API caller never has: an IRRDB filter which will make the route servers block every prefix, a
 * channel group assigned, a LAG left without a bundle name. And a removal can unlink another
 * member's reseller fanout port. Without `warnings` the caller would learn of none of them.
 *
 * CI data: switch 1's vendor has no bundle name; members 2 to 5 have an IRRDB source.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class ConnectionWarningsTest extends TestCase
{
    use ProvisionsConnections;

    /**
     * The start of the web's IRRDB warning (Interfaces\Common::warnIfIrrdbFilteringButNoIrrdbSourceSet()).
     */
    private const string IRRDB = "You have enabled IRRDB filtering for this VLAN interface's route server sessions.";

    /**
     * CI data: a plain single port on switch 1, and a two-port LAG there with a name.
     */
    private const int PLAIN = 3;
    private const int LAG   = 1;

    /**
     * The warnings of a response which contain every fragment.
     *
     * @param  TestResponse  $response
     * @param  string        ...$fragments
     *
     * @return array<int,string>
     */
    private static function warningsWith( TestResponse $response, string ...$fragments ): array
    {
        return array_values( array_filter( (array)$response->json( 'warnings' ),
            fn( string $w ) => count( array_filter( $fragments, fn( string $f ) => str_contains( $w, $f ) ) ) === count( $fragments )
        ) );
    }

    /**
     * A connection payload on a free port of switch 1 in VLAN 1.
     *
     * @param  array  $overrides
     *
     * @return array<string,mixed>
     */
    private function connection( array $overrides = [] ): array
    {
        $sp = $this->freePort( 1 );

        return array_merge( [
            'vlanid'        => 1,
            'switch'        => $sp->switchid,
            'switchportid'  => $sp->id,
            'speed'         => 10000,
            'ipv4enabled'   => true,
            'ipv4address'   => 'auto',
            'ipv4hostname'  => 'warnings-test.example.com',
            'ipv6enabled'   => false,
        ], $overrides );
    }

    // ---- IRRDB -----------------------------------------------------------------------------

    /**
     * A route server client whose member has no IRRDB source, with IRRDB filtering - the column
     * default when the request leaves it out. The route servers will block every prefix of the
     * member, which the caller would not learn without the warning.
     */
    public function testARouteServerClientOfAMemberWithoutIrrdbSourceIsWarnedAbout(): void
    {
        Customer::whereKey( 5 )->update( [ 'irrdb' => null ] );

        $response = $this->provisioning( 'POST', 'member/5/connection', $this->connection( [ 'rsclient' => true ] ) )
            ->assertStatus( 201 );

        $this->assertCount( 1, self::warningsWith( $response, self::IRRDB ) );

        $vi = VirtualInterface::findOrFail( $response->json( 'connection.id' ) );
        $this->assertSame( 1, (int)$vi->vlanInterfaces()->firstOrFail()->irrdbfilter );
    }

    /**
     * Nothing to say: `warnings` is there, and empty.
     */
    public function testAnUnremarkableConnectionHasNoWarnings(): void
    {
        $this->provisioning( 'POST', 'member/5/connection', $this->connection( [ 'rsclient' => true ] ) )
            ->assertStatus( 201 )
            ->assertJsonPath( 'warnings', [] );
    }

    /**
     * The same in an onboarding, whose member has no IRRDB source unless the order names one.
     */
    public function testAnOnboardedRouteServerClientWithoutIrrdbSourceIsWarnedAbout(): void
    {
        $response = $this->provisioning( 'POST', 'onboarding', [
            'member'     => [
                'name'              => 'Warnings Test',
                'shortname'         => 'warntestonb',
                'abbreviatedName'   => 'warntestonb',
                'type'              => Customer::TYPE_FULL,
                'status'            => Customer::STATUS_NORMAL,
                'datejoin'          => '2026-01-01',
                'autsys'            => 65554,
            ],
            'connection' => $this->connection( [ 'rsclient' => true ] ),
        ] )->assertStatus( 201 );

        $this->assertCount( 1, self::warningsWith( $response, self::IRRDB ) );
    }

    // ---- LAG bookkeeping ---------------------------------------------------------------------

    /**
     * A new LAG: the channel group it was given, and - the switch's vendor having no bundle
     * name - that it has none, which the web does not say at all.
     */
    public function testANewLagIsToldItsChannelGroupAndThatItHasNoBundleName(): void
    {
        $response = $this->provisioning( 'POST', 'member/5/connection', $this->connection( [ 'lag_framing' => true ] ) )
            ->assertStatus( 201 );

        $vi = VirtualInterface::findOrFail( $response->json( 'connection.id' ) );

        $this->assertCount( 1, self::warningsWith( $response, "Channel group: {$vi->channelgroup} automatically assigned for LAG." ) );
        $this->assertCount( 1, self::warningsWith( $response, "Connection {$vi->id} is LAG framed but has no bundle name" ) );
    }

    /**
     * A switch without a vendor: the web's own warning, passed on in `warnings` - and only that
     * one, not a second which suggests setting the bundle name of a vendor the switch does not
     * have.
     */
    public function testALagOnASwitchWithoutVendorIsWarnedAbout(): void
    {
        DB::table( 'switch' )->where( 'id', 1 )->update( [ 'vendorid' => null ] );

        $response = $this->provisioning( 'POST', 'member/5/connection', $this->connection( [ 'lag_framing' => true ] ) )
            ->assertStatus( 201 );

        $this->assertCount( 1, self::warningsWith( $response, 'Missing bundle name not assigned as no bundle name set for this switch vendor' ) );
        $this->assertCount( 1, self::warningsWith( $response, 'bundle name' ) );
    }

    /**
     * A LAG with a name of its own needs no bundle name from the vendor.
     */
    public function testANamedLagHasNoBundleNameWarning(): void
    {
        $response = $this->provisioning( 'POST', 'member/5/connection', $this->connection( [ 'lag_framing' => true, 'name' => 'ae' ] ) )
            ->assertStatus( 201 );

        $this->assertCount( 0, self::warningsWith( $response, 'no bundle name' ) );
    }

    /**
     * Switching LAG framing on with PATCH: the channel group assigned is in `changed`, and the
     * web's word about it in `warnings`.
     */
    public function testSwitchingLagFramingOnReportsTheChannelGroup(): void
    {
        $response = $this->provisioning( 'PATCH', 'connection/' . self::PLAIN, [ 'lag_framing' => true ] )->assertOk();

        $group = VirtualInterface::findOrFail( self::PLAIN )->channelgroup;

        $this->assertNotNull( $group );
        $this->assertCount( 1, self::warningsWith( $response, "Channel group: {$group} automatically assigned for LAG." ) );
    }

    /**
     * A further member of a named LAG which has its channel group: nothing to say.
     */
    public function testAddingAPortToACompleteLagHasNoWarnings(): void
    {
        $this->provisioning( 'POST', 'connection/' . self::LAG . '/physical-interface', [
            'switch'        => 1,
            'switchportid'  => $this->freePort( 1 )->id,
            'speed'         => 1000,
        ] )->assertStatus( 201 )->assertJsonPath( 'warnings', [] );
    }

    // ---- reseller fanout links ------------------------------------------------------------------

    /**
     * DELETE connection/{vi} unlinks a reseller's fanout port and makes it a peering port - a
     * port of another member - and says so in `warnings`.
     */
    public function testRemovingAConnectionWithAFanoutLinkSaysWhatHappenedToIt(): void
    {
        $vi     = $this->createConnection( 5, $this->freePort( 1 ) );
        $pi     = $this->onlyPhysicalInterface( $vi );
        $fanout = $this->linkFanout( $pi );

        $response = $this->provisioning( 'DELETE', "connection/{$vi->id}" )
            ->assertOk()
            ->assertJsonPath( 'deleted', true );

        $this->assertCount( 1, self::warningsWith( $response, "Physical interface {$pi->id} of connection {$vi->id}",
            "physical interface {$fanout->id} of connection {$fanout->virtualinterfaceid}", 'now a peering port' ) );
    }

    /**
     * DELETE physical-interface/{pi} does the same to the link of the one interface.
     */
    public function testRemovingAPortWithAFanoutLinkSaysWhatHappenedToIt(): void
    {
        $fanout = $this->linkFanout( PhysicalInterface::findOrFail( 1 ) );

        $response = $this->provisioning( 'DELETE', 'physical-interface/1' )
            ->assertOk()
            ->assertJsonPath( 'deleted', true );

        $this->assertCount( 1, self::warningsWith( $response, 'Physical interface 1 of connection ' . self::LAG,
            "physical interface {$fanout->id}", 'now a peering port' ) );
    }

    /**
     * Without a fanout link there is nothing to say.
     */
    public function testRemovalsWithoutFanoutLinksHaveNoWarnings(): void
    {
        $this->provisioning( 'DELETE', 'physical-interface/2' )->assertOk()->assertJsonPath( 'warnings', [] );

        $vi = $this->createConnection( 5, $this->freePort( 1 ) );

        $this->provisioning( 'DELETE', "connection/{$vi->id}" )->assertOk()->assertJsonPath( 'warnings', [] );
    }
}
