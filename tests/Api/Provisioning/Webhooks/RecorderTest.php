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

use PDOException, RuntimeException;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\{
    DB,
    Log,
    Mail
};

use IXP\Models\{
    Contact,
    Customer,
    CustomerToCustomerTag,
    CustomerToUser,
    Layer2Address,
    SwitchPort,
    User,
    VirtualInterface,
    VlanInterface
};

use IXP\Services\Webhooks\Recorder;

use Tests\Api\Provisioning\Concerns\ProvisionsConnections;
use Tests\Api\Provisioning\Webhooks\Concerns\UsesWebhooks;
use Tests\TestCase;

/**
 * Recording changes: one event per changed resource and unit of work, nothing for what was
 * rolled back or changed nothing a receiver could see, and the state before for what was deleted.
 *
 * CI dataset: HEAnet is member 2 and PCH DNS member 3; contacts 2 and 3 exist; contact groups 1
 * and 2 exist; virtual interface 3 is PCH DNS's single-port connection.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning\Webhooks
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class RecorderTest extends TestCase
{
    use ProvisionsConnections;
    use UsesWebhooks;

    /**
     * A contact of a member; `custid` is not mass assignable.
     */
    private function newContact( int $custid, string $name ): Contact
    {
        $contact = new Contact( [ 'name' => $name, 'email' => 'contact@example.com' ] );
        $contact->custid = $custid;
        $contact->save();

        return $contact;
    }

    /**
     * Off by default: nothing is recorded at all.
     */
    public function testNothingIsRecordedWhileDisabled(): void
    {
        Customer::findOrFail( 2 )->update( [ 'name' => 'HEAnet renamed' ] );

        $this->assertSame( 0, $this->flushWebhooks() );
        $this->assertNoWebhooks();
    }

    /**
     * Several writes to one resource in one unit of work - the member row, its billing record,
     * the member row again - are one event, which names every change.
     */
    public function testSeveralWritesOfOneResourceAreOneEvent(): void
    {
        $this->enableWebhooks();

        $cust = Customer::findOrFail( 2 );
        $name = $cust->name;

        $cust->update( [ 'name' => 'HEAnet (interim)' ] );
        $cust->companyBillingDetail->update( [ 'billingEmail' => 'billing-changed@example.com' ] );
        $cust->update( [ 'name' => 'HEAnet (final)' ] );

        $this->assertSame( 1, $this->flushWebhooks() );

        $event = $this->onlyEnvelope( 'member.updated' );

        $this->assertSame( [ 'type' => 'member', 'id' => 2, 'member_id' => 2 ], $event[ 'resource' ] );
        $this->assertSame( 'HEAnet (final)', $event[ 'data' ][ 'name' ] );
        $this->assertSame( 'billing-changed@example.com', $event[ 'data' ][ 'billing_registration' ][ 'billing' ][ 'billingEmail' ] );

        $changes = array_column( $event[ 'changes' ], null, 'path' );

        $this->assertSame( [ '/name', '/billing_registration/billing/billingEmail' ], array_keys( $changes ) );
        $this->assertSame( $name, $changes[ '/name' ][ 'old' ], 'old is the state before the unit of work, not an intermediate one' );
        $this->assertSame( 'HEAnet (final)', $changes[ '/name' ][ 'new' ] );

        $this->assertSame( 0, DB::table( Recorder::TABLE )->count(), 'the pending rows are consumed' );
    }

    /**
     * A date MySQL stored as 0000-00-00 is null in the snapshot, as in the API's member. Cleared,
     * it is no change of the date the receiver could see, but the member is no longer one which
     * has left.
     */
    public function testADateStoredAsZeroIsNull(): void
    {
        DB::table( 'cust' )->where( 'id', 2 )->update( [ 'datejoin' => '0000-00-00', 'dateleave' => '0000-00-00' ] );

        $this->enableWebhooks();

        Customer::findOrFail( 2 )->update( [ 'name' => 'HEAnet renamed' ] );
        $this->flushWebhooks();

        $event = $this->onlyEnvelope( 'member.updated' );

        $this->assertSame( [ '/name' ], $this->changedPaths( $event ) );
        $this->assertNull( $event[ 'data' ][ 'datejoin' ] );
        $this->assertNull( $event[ 'data' ][ 'dateleave' ] );
        $this->assertTrue( $event[ 'data' ][ 'has_left' ] );

        Customer::findOrFail( 2 )->update( [ 'dateleave' => null ] );
        $this->flushWebhooks();

        $event = $this->envelopes( 'member.updated' )[ 1 ];

        $this->assertNotContains( '/dateleave', $this->changedPaths( $event ) );
        $this->assertContains( '/has_left', $this->changedPaths( $event ) );
        $this->assertFalse( $event[ 'data' ][ 'has_left' ] );
    }

    /**
     * The envelope's fixed fields.
     */
    public function testTheEnvelope(): void
    {
        $this->enableWebhooks();

        Contact::findOrFail( 2 )->update( [ 'position' => 'Head of Peering' ] );
        $this->flushWebhooks();

        $event = $this->onlyEnvelope( 'contact.updated' );

        $this->assertSame( [ 'schema', 'id', 'sequence', 'type', 'occurred_at', 'source', 'origin', 'actor', 'resource', 'data', 'changes' ],
            array_keys( $event ) );
        $this->assertSame( 'ixpm.webhook.v1', $event[ 'schema' ] );
        $this->assertMatchesRegularExpression( '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $event[ 'id' ], 'a UUIDv7' );
        $this->assertIsInt( $event[ 'sequence' ] );
        $this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z$/', $event[ 'occurred_at' ] );
        $this->assertSame( 'ixp-manager', $event[ 'source' ][ 'app' ] );
        $this->assertSame( 'artisan', $event[ 'origin' ][ 'channel' ], 'a change outside any request' );
        $this->assertSame( 'system', $event[ 'actor' ][ 'type' ] );
        $this->assertSame( 2, $event[ 'resource' ][ 'id' ] );
        $this->assertSame( 'Head of Peering', $event[ 'data' ][ 'position' ] );
        $this->assertSame( [ '/position' ], $this->changedPaths( $event ) );
    }

    /**
     * Nothing at all for a change which was rolled back - and a resource changed again after a
     * rollback is recorded afresh, with the state from before both.
     */
    public function testARolledBackChangeProducesNothing(): void
    {
        $this->enableWebhooks();

        $cust = Customer::findOrFail( 3 );
        $name = $cust->name;

        try {
            DB::transaction( function() use ( $cust ) {
                $cust->update( [ 'name' => 'Rolled back' ] );
                Contact::findOrFail( 3 )->update( [ 'name' => 'Rolled back too' ] );
                throw new RuntimeException( 'roll back' );
            } );
        } catch( RuntimeException ) {}

        $this->assertSame( 0, DB::table( Recorder::TABLE )->count(), 'the rollback took the pending rows along' );
        $this->assertSame( 0, $this->flushWebhooks() );
        $this->assertNoWebhooks();

        Customer::findOrFail( 3 )->update( [ 'name' => 'Committed' ] );
        $this->flushWebhooks();

        $event = $this->onlyEnvelope( 'member.updated' );

        $this->assertSame( [ [ 'path' => '/name', 'old' => $name, 'new' => 'Committed' ] ], $event[ 'changes' ] );
        $this->assertSame( [ 'member.updated' ], $this->eventTypes() );
    }

    /**
     * A unit of work which ends inside a transaction has not committed anything: nothing is
     * announced then. Committed after all, the change is picked up by webhooks:deliver.
     */
    public function testNothingIsAnnouncedWhileATransactionIsOpen(): void
    {
        $this->enableWebhooks( [], [ 'deliver_after_response' => false ] );

        DB::transaction( function() {
            Contact::findOrFail( 2 )->update( [ 'name' => 'Not yet committed' ] );
            app( Recorder::class )->finish();

            $this->assertSame( [], $this->eventTypes() );
        } );

        $this->assertSame( 1, DB::table( Recorder::TABLE )->count(), 'kept for webhooks:deliver' );

        $this->travel( 6 )->minutes();

        $this->assertSame( 1, app( Recorder::class )->sweep() );
        $this->assertSame( 'Not yet committed', $this->onlyEnvelope( 'contact.updated' )[ 'data' ][ 'name' ] );
    }

    /**
     * A unit of work running longer than five minutes - a long command, an upgrade script - is
     * not taken for dead: the sweep leaves its rows alone while the unit holds its lock. Taken
     * from under it, the unit's later change of the same resource could be lost. The unit reports
     * the resource once, with its final state.
     */
    public function testTheSweepLeavesARunningUnitAlone(): void
    {
        $this->enableWebhooks( [], [ 'deliver_after_response' => false ] );

        Contact::findOrFail( 2 )->update( [ 'position' => 'First write' ] );

        $this->travel( 6 )->minutes();

        $this->assertSame( 0, ( new Recorder )->sweep(), 'another process sweeping' );
        $this->assertSame( 1, DB::table( Recorder::TABLE )->count() );

        Contact::findOrFail( 2 )->update( [ 'position' => 'Second write' ] );

        $this->assertSame( 1, $this->flushWebhooks() );
        $this->assertSame( 'Second write', $this->onlyEnvelope( 'contact.updated' )[ 'data' ][ 'position' ] );
        $this->assertSame( 0, DB::table( Recorder::TABLE )->count() );
    }

    /**
     * Whichever process holds a unit's lock, the sweep leaves the unit's rows alone - until the
     * connection holding it ends, as it does when the process dies.
     */
    public function testAUnitIsSweptOnceItsConnectionIsGone(): void
    {
        $this->enableWebhooks( [], [ 'deliver_after_response' => false ] );

        Contact::findOrFail( 2 )->update( [ 'position' => 'Left behind' ] );

        $unit = (string)DB::table( Recorder::TABLE )->value( 'unit_id' );

        // the unit's process is another one, with a connection of its own ...
        DB::selectOne( 'SELECT RELEASE_LOCK(?) AS l', [ Recorder::unitLock( $unit ) ] );
        $this->assertSame( 1, (int)$this->otherConnection()->selectOne( 'SELECT GET_LOCK(?, 0) AS l', [ Recorder::unitLock( $unit ) ] )->l );

        // ... and this one only sweeps
        $this->app->instance( Recorder::class, new Recorder );

        $this->travel( 6 )->minutes();

        $this->assertSame( 0, app( Recorder::class )->sweep(), 'the unit is still running' );

        $this->closeOtherConnection( Recorder::unitLock( $unit ) );

        $this->assertSame( 1, app( Recorder::class )->sweep(), 'the process died' );
        $this->assertSame( 'Left behind', $this->onlyEnvelope( 'contact.updated' )[ 'data' ][ 'position' ] );
    }

    /**
     * The end of a unit of work does not wait long for a flush lock another process holds - a
     * request would keep its client waiting - but leaves its changes to the sweep. That is a
     * delay, not an error: it is logged as a warning.
     */
    public function testAUnitDoesNotWaitLongForABusyFlushLock(): void
    {
        $this->enableWebhooks( [], [ 'deliver_after_response' => false ] );

        $this->assertSame( 1, (int)$this->otherConnection()->selectOne( 'SELECT GET_LOCK(?, 0) AS l', [ Recorder::flushLock() ] )->l );

        Contact::findOrFail( 2 )->update( [ 'position' => 'Flushed later' ] );

        Log::spy();

        $started = microtime( true );
        app( Recorder::class )->finish();

        $this->assertLessThan( 5, microtime( true ) - $started, 'finish() waited too long for the flush lock' );
        $this->assertSame( [], $this->eventTypes() );
        $this->assertSame( 1, DB::table( Recorder::TABLE )->count(), 'left to the sweep' );

        Log::shouldHaveReceived( 'warning' )->once()->withArgs( fn( string $message ) => str_contains( $message, 'the flush lock is busy' ) );
        Log::shouldNotHaveReceived( 'error' );

        $this->closeOtherConnection( Recorder::flushLock() );
        $this->travel( 6 )->minutes();

        $this->assertSame( 1, app( Recorder::class )->sweep() );
        $this->assertSame( 'Flushed later', $this->onlyEnvelope( 'contact.updated' )[ 'data' ][ 'position' ] );
    }

    /**
     * A backlog is turned into events a chunk at a time, and the flush lock is taken for each
     * chunk rather than for the whole backlog, so that nobody waits for all of it: whenever a
     * chunk takes the lock, another process could have had it just before.
     */
    public function testTheFlushLockIsTakenPerChunk(): void
    {
        $this->enableWebhooks( [], [ 'deliver_after_response' => false ] );

        // left behind by a dead process: 250 resources created and removed again
        DB::table( Recorder::TABLE )->insert( array_map( fn( int $i ) => [
            'unit_id' => '00000000-0000-7000-8000-000000000001', 'resource_type' => 'contact', 'resource_id' => 900000 + $i,
            'before' => null, 'context' => '{}', 'created_at' => now()->subHour(),
        ], range( 1, 250 ) ) );

        $other = $this->otherConnection();
        $free  = [];

        // named locks nest within a connection: taking the lock again without releasing it in
        // between would succeed, and the lock would stay held for the whole backlog
        DB::connection()->beforeExecuting( function( string $sql, array $bindings ) use ( $other, &$free ) {
            if( str_contains( $sql, 'GET_LOCK' ) && in_array( Recorder::flushLock(), $bindings, true ) ) {
                $free[] = (int)$other->selectOne( 'SELECT IS_FREE_LOCK(?) AS f', [ Recorder::flushLock() ] )->f;
            }
        } );

        app( Recorder::class )->sweep();

        $this->closeOtherConnection();

        $this->assertSame( 0, DB::table( Recorder::TABLE )->count() );
        $this->assertGreaterThan( 1, count( $free ), 'the flush lock was taken once for the whole backlog' );
        $this->assertSame( array_fill( 0, count( $free ), 1 ), $free, 'the flush lock was still held when the next chunk took it' );
    }

    /**
     * A database error's message is the statement with its values filled in - here the event's
     * payload, personal data included. The log line names the error, not the values.
     */
    public function testALoggedDatabaseErrorCarriesNoValues(): void
    {
        $this->enableWebhooks( [], [ 'deliver_after_response' => false ] );

        Contact::findOrFail( 2 )->update( [ 'email' => 'erika.private@example.net' ] );

        DB::connection()->beforeExecuting( function( string $sql, array $bindings ) {
            if( str_starts_with( $sql, 'update `webhook_events` set `payload`' ) ) {
                $pdo = new PDOException( 'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away' );
                $pdo->errorInfo = [ 'HY000', 2006, 'MySQL server has gone away' ];

                throw new QueryException( 'mysql', $sql, $bindings, $pdo );
            }
        } );

        Log::spy();

        $this->assertSame( 0, $this->flushWebhooks() );

        Log::shouldHaveReceived( 'error' )->once()->withArgs( fn( string $message ) =>
            str_contains( $message, 'dropped the change of contact 2' )
            && str_contains( $message, 'QueryException: SQLSTATE[HY000] error 2006' )
            && !str_contains( $message, 'erika.private' )
            && !str_contains( $message, 'webhook_events' )
        );
    }

    /**
     * A rolled-back part of a unit of work drops only that part.
     */
    public function testAPartialRollbackKeepsTheRest(): void
    {
        $this->enableWebhooks();

        Contact::findOrFail( 2 )->update( [ 'name' => 'Kept' ] );

        try {
            DB::transaction( function() {
                Contact::findOrFail( 3 )->update( [ 'name' => 'Dropped' ] );
                throw new RuntimeException( 'roll back' );
            } );
        } catch( RuntimeException ) {}

        $this->flushWebhooks();

        $this->assertSame( 2, $this->onlyEnvelope( 'contact.updated' )[ 'resource' ][ 'id' ] );
    }

    /**
     * Writes which change nothing a receiver could see are not even recorded: logins, user
     * preferences, switching member, the daily MANRS and PeeringDB flags, the SNMP poll.
     */
    public function testBookkeepingWritesProduceNothing(): void
    {
        $this->enableWebhooks();

        CustomerToUser::firstOrFail()->updateLastLoginInfo( '192.0.2.1', 'login' );

        $user = User::whereUsername( 'imcustadmin' )->firstOrFail();
        $user->prefs = [ 'notes' => [ 'last_read' => [ 2 => now()->timestamp ] ] ];
        $user->save();

        Customer::findOrFail( 2 )->update( [ 'in_manrs' => true, 'in_peeringdb' => true, 'lastupdatedby' => 1 ] );

        $sp = SwitchPort::firstOrFail();
        $sp->ifOperStatus = 2;
        $sp->ifHighSpeed  = 100000;
        $sp->lastSnmpPoll = now();
        $sp->ifAlias      = 'changed by the switch';
        $sp->save();

        Contact::findOrFail( 2 )->save();      // a save without a change
        VirtualInterface::findOrFail( 3 )->touch();

        $this->assertSame( 0, $this->flushWebhooks() );
        $this->assertNoWebhooks();
    }

    /**
     * A resource created and removed again within one unit of work never existed as far as a
     * receiver is concerned.
     */
    public function testCreatedAndDeletedInOneUnitProducesNothing(): void
    {
        $this->enableWebhooks();

        $contact = $this->newContact( 2, 'Short-lived' );
        $contact->delete();

        $this->assertSame( 0, $this->flushWebhooks() );
        $this->assertNoWebhooks();
    }

    /**
     * Contact roles live in a pivot table without model events; a change of roles alone is still
     * an update of the contact.
     */
    public function testContactRolesAreTracked(): void
    {
        $this->enableWebhooks();

        $contact = Contact::findOrFail( 2 );
        $contact->touch();
        $contact->contactGroupsAll()->attach( [ 1 ] );

        $this->flushWebhooks();

        $event = $this->onlyEnvelope( 'contact.updated' );

        $this->assertSame( [ '/roles/1' ], $this->changedPaths( $event ) );
        $this->assertSame( 1, $event[ 'data' ][ 'roles' ][ 0 ][ 'id' ] );
    }

    /**
     * A contact deleted the way both the web UI and the API do it - roles detached first, with a
     * query-builder delete - is announced with the roles it had.
     */
    public function testADeletedContactCarriesItsRoles(): void
    {
        DB::table( 'contact_to_group' )->insert( [ [ 'contact_id' => 2, 'contact_group_id' => 1 ], [ 'contact_id' => 2, 'contact_group_id' => 2 ] ] );

        $this->enableWebhooks();

        $contact = Contact::findOrFail( 2 );
        $contact->contactGroupsAll()->detach();
        $contact->delete();

        $this->flushWebhooks();

        $event = $this->onlyEnvelope( 'contact.deleted' );

        $this->assertSame( [], $event[ 'changes' ] );
        $this->assertSame( 2, $event[ 'data' ][ 'id' ] );
        $this->assertEqualsCanonicalizing( [ 1, 2 ], array_column( $event[ 'data' ][ 'roles' ], 'id' ) );
    }

    /**
     * Creating a connection through the provisioning API writes the virtual, physical and VLAN
     * interfaces, the switch port, an address and the virtual interface again: one
     * connection.created, and one switch_port.updated for the port it took.
     */
    public function testCreatingAConnectionIsOneEvent(): void
    {
        $this->enableWebhooks();

        $sp = $this->freePort( 1 );
        $vi = $this->createConnection( 3, $sp );

        $this->assertEqualsCanonicalizing( [ 'connection.created', 'switch_port.updated' ], $this->eventTypes() );

        $created = $this->onlyEnvelope( 'connection.created' );

        $this->assertSame( [ 'type' => 'connection', 'id' => $vi->id, 'member_id' => 3 ], $created[ 'resource' ] );
        $this->assertSame( [], $created[ 'changes' ] );
        $this->assertSame( $sp->id, $created[ 'data' ][ 'physical_interfaces' ][ 0 ][ 'switchport' ] );
        $this->assertCount( 1, $created[ 'data' ][ 'vlan_interfaces' ] );
        $this->assertNotNull( $created[ 'data' ][ 'vlan_interfaces' ][ 0 ][ 'ipv4address' ], 'the allocated address is reported' );
        $this->assertArrayHasKey( 'mac_addresses', $created[ 'data' ][ 'vlan_interfaces' ][ 0 ] );
        $this->assertArrayNotHasKey( 'ipv4bgpmd5secret', $created[ 'data' ][ 'vlan_interfaces' ][ 0 ], 'never a secret' );

        $port = $this->onlyEnvelope( 'switch_port.updated' );

        $this->assertSame( $sp->id, $port[ 'resource' ][ 'id' ] );
        $this->assertSame( 3, $port[ 'resource' ][ 'member_id' ] );
        $this->assertFalse( $port[ 'data' ][ 'free' ] );
        $this->assertSame( $vi->id, $port[ 'data' ][ 'connection' ] );
        $this->assertContains( '/free', $this->changedPaths( $port ) );
        $this->assertContains( '/connection', $this->changedPaths( $port ) );
    }

    /**
     * Deleting a connection through the provisioning API: ConnectionController::destroy() removes
     * the physical interface, mass-deletes the MACs, deletes the VLAN interface and the virtual
     * interface. Exactly one connection.deleted, carrying the connection as it was - MACs
     * included - and the port is announced free again.
     */
    public function testDeletingAConnectionIsOneEventWithTheStateBefore(): void
    {
        $this->enableWebhooks();

        $sp  = $this->freePort( 1 );
        $vi  = $this->createConnection( 3, $sp );
        $vli = $vi->vlanInterfaces()->firstOrFail();

        $this->provisioning( 'POST', "vlan-interface/{$vli->id}/mac", [ 'mac' => '00:11:22:33:44:55' ] )->assertStatus( 201 );

        DB::table( 'webhook_events' )->delete();

        $this->provisioning( 'DELETE', "connection/{$vi->id}" )->assertOk();

        $this->assertNull( VirtualInterface::find( $vi->id ) );
        $this->assertEqualsCanonicalizing( [ 'connection.deleted', 'switch_port.updated' ], $this->eventTypes() );

        $deleted = $this->onlyEnvelope( 'connection.deleted' );

        $this->assertSame( $vi->id, $deleted[ 'data' ][ 'id' ] );
        $this->assertSame( [], $deleted[ 'changes' ] );
        $this->assertSame( $sp->id, $deleted[ 'data' ][ 'physical_interfaces' ][ 0 ][ 'switchport' ] );
        $this->assertSame( $vli->id, $deleted[ 'data' ][ 'vlan_interfaces' ][ 0 ][ 'id' ] );
        $this->assertSame( '001122334455', $deleted[ 'data' ][ 'vlan_interfaces' ][ 0 ][ 'mac_addresses' ][ 0 ][ 'mac' ] );

        $this->assertTrue( $this->onlyEnvelope( 'switch_port.updated' )[ 'data' ][ 'free' ] );
    }

    /**
     * A connection without physical interfaces: the first observed write is the VLAN interface's
     * delete, after its MACs have already gone with a query-builder delete. The mass delete is
     * caught before it runs, so the state before still has the MACs.
     */
    public function testAConnectionWithoutPortsIsStillDeletedWithItsMacs(): void
    {
        $vi  = VirtualInterface::create( [ 'custid' => 3 ] );
        $vli = VlanInterface::create( [ 'virtualinterfaceid' => $vi->id, 'vlanid' => 1, 'ipv4enabled' => 0, 'ipv6enabled' => 0 ] );
        Layer2Address::create( [ 'vlan_interface_id' => $vli->id, 'mac' => 'aabbccddeeff' ] );

        $this->enableWebhooks();

        // the order of ConnectionController::destroy() and VirtualInterfaceController::delete():
        foreach( $vi->vlanInterfaces as $v ) {
            $v->layer2addresses()->delete();
            $v->delete();
        }

        $vi->macAddresses()->delete();
        $vi->delete();

        $this->flushWebhooks();

        $deleted = $this->onlyEnvelope( 'connection.deleted' );

        $this->assertSame( 'aabbccddeeff', $deleted[ 'data' ][ 'vlan_interfaces' ][ 0 ][ 'mac_addresses' ][ 0 ][ 'mac' ] );
    }

    /**
     * Deleting a member takes connections, contacts and users with it, much of it through ON
     * DELETE CASCADE or query-builder deletes. Each is announced, with its state before.
     */
    public function testDeletingAMemberAnnouncesWhatGoesWithIt(): void
    {
        $this->enableWebhooks( [], [ 'deliver_after_response' => false ] );

        $this->provisioning( 'POST', 'member', [
            'name' => 'Webhook Cascade', 'shortname' => 'whcascade', 'abbreviatedName' => 'whcascade',
            'type' => Customer::TYPE_FULL, 'status' => Customer::STATUS_NORMAL, 'datejoin' => '2026-01-01', 'autsys' => 65551,
        ] )->assertStatus( 201 );

        $cust = Customer::where( 'shortname', 'whcascade' )->firstOrFail();

        $vi = $this->createConnection( $cust->id, $sp = $this->freePort( 2 ) );

        $contact = $this->newContact( $cust->id, 'Cascade Contact' );
        DB::table( 'contact_to_group' )->insert( [ 'contact_id' => $contact->id, 'contact_group_id' => 1 ] );

        $this->provisioning( 'POST', "member/{$cust->id}/user", [
            'name' => 'Cascade User', 'username' => 'whcascadeuser', 'email' => 'cascade-user@example.com', 'privs' => User::AUTH_CUSTADMIN,
        ] )->assertStatus( 201 );

        $userId = User::whereUsername( 'whcascadeuser' )->value( 'id' );

        $this->flushWebhooks();
        DB::table( 'webhook_events' )->delete();

        \IXP\Models\Aggregators\CustomerAggregator::deleteObject( $cust->fresh() );

        $this->flushWebhooks();

        $this->assertEqualsCanonicalizing(
            [ 'member.deleted', 'connection.deleted', 'contact.deleted', 'user.deleted', 'switch_port.updated' ],
            $this->eventTypes()
        );

        $this->assertSame( 'whcascade', $this->onlyEnvelope( 'member.deleted' )[ 'data' ][ 'shortname' ] );
        $this->assertNotNull( $this->onlyEnvelope( 'member.deleted' )[ 'data' ][ 'billing_registration' ][ 'billing' ] );
        $this->assertSame( $vi->id, $this->onlyEnvelope( 'connection.deleted' )[ 'resource' ][ 'id' ] );
        $this->assertSame( [ 1 ], array_column( $this->onlyEnvelope( 'contact.deleted' )[ 'data' ][ 'roles' ], 'id' ) );
        $this->assertSame( $userId, $this->onlyEnvelope( 'user.deleted' )[ 'resource' ][ 'id' ] );
        $this->assertTrue( $this->onlyEnvelope( 'switch_port.updated' )[ 'data' ][ 'free' ] );
        $this->assertSame( $sp->id, $this->onlyEnvelope( 'switch_port.updated' )[ 'resource' ][ 'id' ] );
    }

    /**
     * A member's tags are part of the member: a tag link created through its model - as the web
     * form and the API create them - is a member.updated, keyed by the tag's id.
     */
    public function testMemberTagsAreTracked(): void
    {
        $this->enableWebhooks();

        CustomerToCustomerTag::create( [ 'customer_tag_id' => 2, 'customer_id' => 5 ] );

        $this->flushWebhooks();

        $event = $this->onlyEnvelope( 'member.updated' );

        $this->assertSame( 5, $event[ 'resource' ][ 'id' ] );
        $this->assertSame( [ '/tags/2' ], $this->changedPaths( $event ) );
        $this->assertNull( $event[ 'changes' ][ 0 ][ 'old' ] );
        $this->assertSame( [ 'id' => 2, 'tag' => 'test-tag2', 'display_as' => 'Test Tag2', 'internal_only' => true ],
            $event[ 'changes' ][ 0 ][ 'new' ] );
        $this->assertSame( [ 1, 2 ], array_column( $event[ 'data' ][ 'tags' ], 'id' ) );
    }

    /**
     * PATCH member/{cust}/tag: one member.updated naming every tag set and taken away - none for
     * a request which changed nothing.
     */
    public function testTagsSetThroughTheApiAreOneEvent(): void
    {
        $this->enableWebhooks();

        $this->provisioning( 'PATCH', 'member/4/tag', [ 'tags' => [ 2 ] ] )->assertOk()->assertJsonPath( 'changed', [ 'tags' ] );
        $this->provisioning( 'PATCH', 'member/5/tag', [ 'add' => [ 1 ] ] )->assertOk()->assertJsonPath( 'changed', [] );

        $event = $this->onlyEnvelope( 'member.updated' );

        $this->assertSame( 4, $event[ 'resource' ][ 'id' ] );
        $this->assertSame( 'provisioning_api', $event[ 'origin' ][ 'channel' ] );
        $this->assertSame( [ '/tags/1' ], $this->changedPaths( $event ), 'lastupdatedby and updated_at are no change of their own' );
        $this->assertNull( $event[ 'changes' ][ 0 ][ 'new' ] );
        $this->assertSame( [ 2 ], array_column( $event[ 'data' ][ 'tags' ], 'id' ) );
    }

    /**
     * CustomerAggregator::deleteObject() detaches a member's tags with the query builder before
     * it deletes the member: member.deleted still carries the tags the member had.
     */
    public function testADeletedMemberCarriesItsTags(): void
    {
        $this->provisioning( 'POST', 'member', [
            'name' => 'Webhook Tagged', 'shortname' => 'whtagged', 'abbreviatedName' => 'whtagged',
            'type' => Customer::TYPE_FULL, 'status' => Customer::STATUS_NORMAL, 'datejoin' => '2026-01-01', 'autsys' => 65551,
        ] )->assertStatus( 201 );

        $cust = Customer::where( 'shortname', 'whtagged' )->firstOrFail();

        $this->provisioning( 'PATCH', "member/{$cust->id}/tag", [ 'tags' => [ 1, 2 ] ] )->assertOk();

        $this->enableWebhooks();

        \IXP\Models\Aggregators\CustomerAggregator::deleteObject( $cust->fresh() );

        $this->flushWebhooks();

        $event = $this->onlyEnvelope( 'member.deleted' );

        $this->assertSame( $cust->id, $event[ 'resource' ][ 'id' ] );
        $this->assertSame( [ 1, 2 ], array_column( $event[ 'data' ][ 'tags' ], 'id' ) );
    }

    /**
     * The provisioning API's own contact delete detaches the roles first; the contact is still
     * announced with them.
     */
    public function testAContactDeletedThroughTheApiCarriesItsRoles(): void
    {
        DB::table( 'contact_to_group' )->insert( [ 'contact_id' => 3, 'contact_group_id' => 2 ] );

        $this->enableWebhooks();

        $this->provisioning( 'DELETE', 'contact/3' )->assertOk();

        $event = $this->onlyEnvelope( 'contact.deleted' );

        $this->assertSame( 'provisioning_api', $event[ 'origin' ][ 'channel' ] );
        $this->assertSame( [ 2 ], array_column( $event[ 'data' ][ 'roles' ], 'id' ) );
    }

    /**
     * The note endpoints: one event per change, from the provisioning API with the caller's key
     * and correlation id, and as data what GET note/{cn} returns. A change of `private` alone,
     * which sends no email, is an event all the same; a PATCH which changes nothing is none.
     */
    public function testNotesWrittenThroughTheApi(): void
    {
        Mail::fake();
        $this->enableWebhooks( [], [ 'include_private_notes' => true ] );

        $id = $this->provisioningWith( 'POST', 'member/2/note', [ 'title' => 'Order 4711', 'note' => 'Cross-connect *ordered*' ],
            [ 'X-Correlation-Id' => 'order-4711' ] )->assertCreated()->json( 'note.id' );

        $created = $this->onlyEnvelope( 'note.created' );

        $this->assertSame( [ 'type' => 'note', 'id' => $id, 'member_id' => 2 ], $created[ 'resource' ] );
        $this->assertSame( 'provisioning_api', $created[ 'origin' ][ 'channel' ] );
        $this->assertSame( 'api-v4-provisioning@note-store', $created[ 'origin' ][ 'route' ] );
        $this->assertSame( $this->apiKeyId(), $created[ 'origin' ][ 'api_key_id' ] );
        $this->assertSame( 'order-4711', $created[ 'origin' ][ 'correlation_id' ] );
        $this->assertSame( $this->provisioning( 'GET', "note/{$id}" )->json( 'note' ), $created[ 'data' ] );
        $this->assertTrue( $created[ 'data' ][ 'private' ] );

        $this->provisioningWith( 'PATCH', "note/{$id}", [ 'private' => false ], [ 'X-Correlation-Id' => 'order-4711-publish' ] )
            ->assertOk()->assertJsonPath( 'changed', [ 'private' ] );
        $this->provisioning( 'PATCH', "note/{$id}", [ 'private' => false, 'title' => 'Order 4711' ] )
            ->assertOk()->assertJsonPath( 'changed', [] );

        $updated = $this->onlyEnvelope( 'note.updated' );

        $this->assertSame( 'api-v4-provisioning@note-update', $updated[ 'origin' ][ 'route' ] );
        $this->assertSame( 'order-4711-publish', $updated[ 'origin' ][ 'correlation_id' ] );
        $this->assertSame( [ '/private' ], $this->changedPaths( $updated ) );
        $this->assertSame( $this->provisioning( 'GET', "note/{$id}" )->json( 'note' ), $updated[ 'data' ] );

        $this->provisioning( 'DELETE', "note/{$id}" )->assertOk();

        $deleted = $this->onlyEnvelope( 'note.deleted' );

        $this->assertSame( 'api-v4-provisioning@note-destroy', $deleted[ 'origin' ][ 'route' ] );
        $this->assertSame( 'Order 4711', $deleted[ 'data' ][ 'title' ] );
        $this->assertFalse( $deleted[ 'data' ][ 'private' ] );

        $this->assertSame( [ 'note.created', 'note.updated', 'note.deleted' ], $this->eventTypes(),
            'nothing else - the key owner\'s preferences are not touched' );
    }

    /**
     * A note created through the API is private unless asked otherwise, and a private note is
     * left out unless IXP_WEBHOOKS_INCLUDE_PRIVATE_NOTES is set: made public, it is created as
     * far as the receiver is concerned.
     */
    public function testAPrivateNoteWrittenThroughTheApiIsLeftOut(): void
    {
        Mail::fake();
        $this->enableWebhooks();

        $id = $this->provisioning( 'POST', 'member/3/note', [ 'title' => 'Internal', 'note' => 'Payment reminder sent' ] )
            ->assertCreated()->json( 'note.id' );

        $this->assertSame( [], $this->eventTypes(), 'a private note is not announced' );

        $this->provisioning( 'PATCH', "note/{$id}", [ 'private' => false ] )->assertOk();

        $event = $this->onlyEnvelope( 'note.created' );

        $this->assertSame( 'api-v4-provisioning@note-update', $event[ 'origin' ][ 'route' ] );
        $this->assertSame( 'Payment reminder sent', $event[ 'data' ][ 'note' ] );
    }

    /**
     * IXP_WEBHOOKS_INCLUDE_CONSOLE=false leaves out what artisan, the scheduler and queue workers
     * change.
     */
    public function testConsoleChangesCanBeLeftOut(): void
    {
        $this->enableWebhooks( [], [ 'include_console' => false ] );

        Contact::findOrFail( 2 )->update( [ 'name' => 'Changed by a command' ] );

        $this->assertSame( 0, $this->flushWebhooks() );
        $this->assertNoWebhooks();
    }

    /**
     * A user's member links belong to the user: adding one is a user.updated.
     */
    public function testAMemberLinkIsPartOfTheUser(): void
    {
        $this->enableWebhooks();

        $user = User::whereUsername( 'imcustuser' )->firstOrFail();

        $c2u = new CustomerToUser;
        $c2u->customer_id      = 3;
        $c2u->user_id          = $user->id;
        $c2u->privs            = User::AUTH_CUSTUSER;
        $c2u->extra_attributes = [ 'created_by' => [ 'type' => 'test' ] ];
        $c2u->save();

        $this->flushWebhooks();

        $event = $this->onlyEnvelope( 'user.updated' );

        $this->assertNull( $event[ 'resource' ][ 'member_id' ] );
        $this->assertCount( 1, $event[ 'changes' ] );
        $this->assertMatchesRegularExpression( '#^/links/\d+$#', $event[ 'changes' ][ 0 ][ 'path' ] );
        $this->assertNull( $event[ 'changes' ][ 0 ][ 'old' ] );
        $this->assertSame( 3, $event[ 'changes' ][ 0 ][ 'new' ][ 'custid' ] );
        $this->assertArrayNotHasKey( 'password', $event[ 'data' ] );
    }

    /**
     * The address of a user's last login is not sent unless asked for
     * (IXP_WEBHOOKS_INCLUDE_LOGIN_IP); the rest of the login details are.
     */
    public function testTheLoginAddressIsLeftOutUnlessAskedFor(): void
    {
        $this->enableWebhooks();

        $user = User::whereUsername( 'imcustuser' )->firstOrFail();

        CustomerToUser::where( 'user_id', $user->id )->update( [ 'last_login_from' => '192.0.2.44', 'last_login_date' => now() ] );

        $user->name = 'Renamed once';
        $user->save();
        $this->flushWebhooks();

        config()->set( 'ixp_api.webhooks.include_login_ip', true );

        $user->name = 'Renamed twice';
        $user->save();
        $this->flushWebhooks();

        [ $without, $with ] = $this->envelopes( 'user.updated' );

        foreach( $without[ 'data' ][ 'links' ] as $link ) {
            $this->assertArrayNotHasKey( 'last_login_from', $link );
            $this->assertNotNull( $link[ 'last_login_date' ] );
        }

        $this->assertStringNotContainsString( '192.0.2.44', json_encode( $without ) );
        $this->assertSame( [ '192.0.2.44' ], array_values( array_unique( array_column( $with[ 'data' ][ 'links' ], 'last_login_from' ) ) ) );
        $this->assertSame( [ '/name' ], $this->changedPaths( $with ), 'switching the setting is no change of the user' );
    }

    /**
     * The webhooks do not hang on the welcome email: a user created without it is announced
     * all the same.
     */
    public function testAUserCreatedWithoutTheWelcomeEmailIsAnnounced(): void
    {
        $this->enableWebhooks();
        Mail::fake();

        $id = $this->provisioning( 'POST', 'member/2/user', [
            'name'                  => 'Webhook Quiet User',
            'username'              => 'whquietuser',
            'email'                 => 'whquiet@example.com',
            'privs'                 => User::AUTH_CUSTUSER,
            'send_welcome_email'    => false,
        ] )
            ->assertStatus( 201 )
            ->assertJsonPath( 'welcome_email', 'skipped' )
            ->json( 'user.id' );

        Mail::assertNothingSent();

        $event = $this->onlyEnvelope( 'user.created' );

        $this->assertSame( $id, $event[ 'resource' ][ 'id' ] );
        $this->assertSame( 'whquietuser', $event[ 'data' ][ 'username' ] );
    }
}
