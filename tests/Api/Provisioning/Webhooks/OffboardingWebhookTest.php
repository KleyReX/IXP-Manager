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

namespace Tests\Api\Provisioning\Webhooks;

use Illuminate\Support\Facades\{
    DB,
    Mail
};

use Illuminate\Testing\TestResponse;

use IXP\Models\{
    Customer,
    PatchPanelPort,
    PhysicalInterface,
    SwitchPort,
    User,
    VirtualInterface
};

use Tests\Api\Provisioning\Concerns\ProvisionsConnections;
use Tests\Api\Provisioning\Webhooks\Concerns\UsesWebhooks;
use Tests\TestCase;

/**
 * What a receiver hears of POST member/{cust}/offboard: the member closed, every connection
 * deleted with its state before, every switch port released - each once, from the provisioning
 * API. A dry run and a refused request say nothing at all, since they roll everything back.
 *
 * CI dataset: INEX (1) is internal and owns the two ends of a core bundle.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning\Webhooks
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class OffboardingWebhookTest extends TestCase
{
    use ProvisionsConnections;
    use UsesWebhooks;

    public function setUp(): void
    {
        parent::setUp();

        // creating users sends mail
        Mail::fake();
    }

    /**
     * A member with two connections - one with a configured MAC - created through the API,
     * and nothing recorded yet.
     *
     * @return array{0: Customer, 1: VirtualInterface, 2: VirtualInterface}
     */
    private function memberWithConnections( string $shortname ): array
    {
        $this->provisioning( 'POST', 'member', [
            'name' => "Webhook Offboarding {$shortname}", 'shortname' => $shortname, 'abbreviatedName' => $shortname,
            'type' => Customer::TYPE_FULL, 'status' => Customer::STATUS_NORMAL, 'datejoin' => '2026-01-01', 'autsys' => 65553,
        ] )->assertStatus( 201 );

        $cust  = Customer::where( 'shortname', $shortname )->firstOrFail();
        $first = $this->createConnection( $cust->id, $this->freePort( 1 ) );
        $other = $this->createConnection( $cust->id, $this->freePort( 2 ) );

        $vli = $first->vlanInterfaces()->firstOrFail();
        $this->provisioning( 'POST', "vlan-interface/{$vli->id}/mac", [ 'mac' => '02:00:5e:0f:f0:aa' ] )->assertStatus( 201 );

        DB::table( 'webhook_events' )->delete();

        return [ $cust, $first, $other ];
    }

    private function offboard( int $custId, array $body = [] ): TestResponse
    {
        return $this->provisioning( 'POST', "member/{$custId}/offboard", $body );
    }

    /**
     * One member.updated naming the leave date and the status, one connection.deleted per
     * connection with the state before - ports, VLAN interfaces and MACs - and one
     * switch_port.updated per released port. All from the offboarding route.
     */
    public function testAnOffboardingAnnouncesTheMemberTheConnectionsAndThePorts(): void
    {
        $this->enableWebhooks();

        [ $cust, $first, $other ] = $this->memberWithConnections( 'whoffb' );

        $ports = [
            $first->id => (int)$this->onlyPhysicalInterface( $first )->switchportid,
            $other->id => (int)$this->onlyPhysicalInterface( $other )->switchportid,
        ];

        $before = $this->provisioning( 'GET', "connection/{$first->id}" )->assertOk()->json( 'connection' );

        $this->offboard( $cust->id )->assertOk()->assertJsonPath( 'changed', [ 'dateleave', 'status' ] );

        $this->assertEqualsCanonicalizing(
            [ 'member.updated', 'connection.deleted', 'connection.deleted', 'switch_port.updated', 'switch_port.updated' ],
            $this->eventTypes()
        );

        $member = $this->onlyEnvelope( 'member.updated' );

        $this->assertSame( $cust->id, $member[ 'resource' ][ 'id' ] );
        $this->assertContains( '/dateleave', $this->changedPaths( $member ) );
        $this->assertContains( '/status', $this->changedPaths( $member ) );
        $this->assertSame( Customer::STATUS_NOTCONNECTED, $member[ 'data' ][ 'status' ] );
        $this->assertSame( now()->format( 'Y-m-d' ), $member[ 'data' ][ 'dateleave' ] );

        $deleted = [];

        foreach( $this->envelopes( 'connection.deleted' ) as $event ) {
            $deleted[ $event[ 'resource' ][ 'id' ] ] = $event;
        }

        $this->assertEqualsCanonicalizing( [ $first->id, $other->id ], array_keys( $deleted ) );

        foreach( $deleted as $id => $event ) {
            $this->assertSame( $cust->id, $event[ 'resource' ][ 'member_id' ] );
            $this->assertSame( [], $event[ 'changes' ] );
            $this->assertSame( $ports[ $id ], $event[ 'data' ][ 'physical_interfaces' ][ 0 ][ 'switchport' ] );
        }

        // the state before, as GET connection/{vi} showed it - the MAC included
        $this->assertSame( $before[ 'vlan_interfaces' ][ 0 ][ 'id' ], $deleted[ $first->id ][ 'data' ][ 'vlan_interfaces' ][ 0 ][ 'id' ] );
        $this->assertSame( '02005e0ff0aa', $deleted[ $first->id ][ 'data' ][ 'vlan_interfaces' ][ 0 ][ 'mac_addresses' ][ 0 ][ 'mac' ] );

        $released = [];

        foreach( $this->envelopes( 'switch_port.updated' ) as $event ) {
            $released[] = $event[ 'resource' ][ 'id' ];
            $this->assertTrue( $event[ 'data' ][ 'free' ] );
            $this->assertContains( '/free', $this->changedPaths( $event ) );
        }

        $this->assertEqualsCanonicalizing( array_values( $ports ), $released );

        foreach( $this->envelopes() as $event ) {
            $this->assertSame( 'api-v4-provisioning@member-offboard', $event[ 'origin' ][ 'route' ], "{$event['type']} came from elsewhere" );
        }

        // a retry with nothing left to do announces nothing
        DB::table( 'webhook_events' )->delete();

        $this->offboard( $cust->id )->assertOk()->assertJsonPath( 'changed', [] );
        $this->assertNoWebhooks();
    }

    /**
     * A released port cabled to a cross-connect the member still holds is not `free`: the
     * receiver learns that the port was released, not that it can be sold.
     */
    public function testAPortCabledToTheMembersCrossConnectIsReleasedButNotFree(): void
    {
        $this->enableWebhooks();

        [ $cust, $first, $other ] = $this->memberWithConnections( 'whoffbppp' );

        $cabled = (int)$this->onlyPhysicalInterface( $first )->switchportid;
        $plain  = (int)$this->onlyPhysicalInterface( $other )->switchportid;

        $panel = DB::table( 'patch_panel' )->insertGetId( [
            'name' => 'PP-WHOFFB-1', 'colo_reference' => 'COLO-WHOFFB-1', 'cable_type' => 2, 'connector_type' => 3,
            'port_prefix' => 'F', 'active' => 1, 'colo_pp_type' => 1, 'chargeable' => 0, 'location_notes' => '',
            'created_at' => now(), 'updated_at' => now(),
        ] );

        DB::table( 'patch_panel_port' )->insert( [
            'patch_panel_id' => $panel, 'number' => 1, 'state' => PatchPanelPort::STATE_CONNECTED,
            'customer_id' => $cust->id, 'switch_port_id' => $cabled, 'chargeable' => 2, 'internal_use' => 0,
            'owned_by' => 0, 'created_at' => now(), 'updated_at' => now(),
        ] );

        $this->offboard( $cust->id )->assertOk();

        $free = [];

        foreach( $this->envelopes( 'switch_port.updated' ) as $event ) {
            $free[ $event[ 'resource' ][ 'id' ] ] = $event[ 'data' ][ 'free' ];
        }

        ksort( $free );
        $expected = [ $cabled => false, $plain => true ];
        ksort( $expected );

        $this->assertSame( $expected, $free );
    }

    /**
     * A dry run does everything and rolls it back: nothing is recorded, and nothing is left
     * waiting to be.
     */
    public function testADryRunAnnouncesNothing(): void
    {
        $this->enableWebhooks();

        [ $cust ] = $this->memberWithConnections( 'whoffbdry' );

        $this->offboard( $cust->id, [ 'dry_run' => true ] )->assertOk()->assertJsonPath( 'removed.physical_interfaces', 2 );

        $this->assertNoWebhooks();
        $this->assertSame( 0, $this->flushWebhooks() );
        $this->assertSame( 2, VirtualInterface::where( 'custid', $cust->id )->count() );
    }

    /**
     * A refused offboarding announces nothing either - one refused before anything is written,
     * and one refused after the member change, which is rolled back.
     */
    public function testARefusedOffboardingAnnouncesNothing(): void
    {
        $this->enableWebhooks();

        // refused before any write: an internal member, and one with a core bundle
        $this->offboard( 1 )->assertStatus( 409 );
        $this->assertNoWebhooks();

        DB::table( 'cust' )->where( 'id', 1 )->update( [ 'type' => Customer::TYPE_FULL ] );

        $this->offboard( 1 )->assertStatus( 409 );
        $this->assertNoWebhooks();

        // refused after the member change: the default member of the key's own user
        [ $cust ] = $this->memberWithConnections( 'whoffbself' );

        $travis = DB::table( 'user' )->where( 'username', 'travis' )->value( 'id' );
        DB::table( 'customer_to_users' )->insert( [ 'customer_id' => $cust->id, 'user_id' => $travis, 'privs' => User::AUTH_SUPERUSER, 'created_at' => now() ] );
        DB::table( 'user' )->where( 'id', $travis )->update( [ 'custid' => $cust->id ] );
        DB::table( 'webhook_events' )->delete();

        $this->offboard( $cust->id )->assertStatus( 409 );
        $this->assertNoWebhooks();
        $this->assertSame( 2, VirtualInterface::where( 'custid', $cust->id )->count() );
    }

    /**
     * The teardown writes the reseller's side of a fanout link: its fanout port becomes a peering
     * port. A receiver hears of that port too, with the change of type - but not of the reseller's
     * connection, whose copy of the port's type is now out of date: a blind spot the webhook
     * documentation names.
     */
    public function testTheResellersFanoutPortIsAnnounced(): void
    {
        $this->enableWebhooks();

        [ $cust, $first, $other ] = $this->memberWithConnections( 'whoffbfan' );

        $fanout = $this->linkFanout( $this->onlyPhysicalInterface( $first ) );
        $port   = (int)$fanout->switchportid;

        // the fixture's own writes are a unit of work of their own
        $this->flushWebhooks();
        DB::table( 'webhook_events' )->delete();

        $this->offboard( $cust->id )->assertOk();

        $events = array_values( array_filter( $this->envelopes( 'switch_port.updated' ), fn( array $e ) => $e[ 'resource' ][ 'id' ] === $port ) );

        $this->assertCount( 1, $events, 'the fanout port was not announced once' );
        $this->assertSame( SwitchPort::TYPE_PEERING, $events[ 0 ][ 'data' ][ 'type' ] );
        $this->assertContains( '/type', $this->changedPaths( $events[ 0 ] ) );
        $this->assertSame( (int)$fanout->virtualinterfaceid, $events[ 0 ][ 'data' ][ 'connection' ] );
        $this->assertNotNull( PhysicalInterface::find( $fanout->id ) );

        $this->assertSame( [], array_filter( $this->envelopes(), fn( array $e ) =>
            $e[ 'resource' ][ 'type' ] === 'connection' && $e[ 'resource' ][ 'id' ] === (int)$fanout->virtualinterfaceid ) );
    }
}
