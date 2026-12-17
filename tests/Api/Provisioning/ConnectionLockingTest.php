<?php

namespace Tests\Api\Provisioning;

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
    IPv4Address,
    SwitchPort,
    VirtualInterface
};

use Tests\Api\Provisioning\Concerns\{
    ProvisionsConnections,
    RecordsTransactionQueries
};

use Tests\TestCase;

/**
 * The locks the connection writes take, and what they protect.
 *
 * Two requests cannot run at the same time in one test, so the races themselves are not
 * reproduced. What is checked is what closes them: the order of the statements in a request's
 * transaction - the locks before the first plain read, whose snapshot every later plain read
 * sees - and what a request does when the state it finds under its locks is not the state it
 * checked before taking them.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class ConnectionLockingTest extends TestCase
{
    use ProvisionsConnections;
    use RecordsTransactionQueries;

    /**
     * The lock on the rows of switches, as LagBookkeeping takes it.
     */
    private const string SWITCH_LOCK = '/^select .* from `switch` where `id` in \(.*\) order by `id` asc for update$/';

    /**
     * CI data: switch 1 carries virtual interface 1, a LAG with channel group 1.
     */
    private const int SWITCH = 1;

    /**
     * A connection payload with LAG framing, on a free port of switch 1 in VLAN 1.
     *
     * @param  array  $overrides
     *
     * @return array<string,mixed>
     */
    private function lagConnection( array $overrides = [] ): array
    {
        $sp = $this->freePort( self::SWITCH );

        return array_merge( [
            'vlanid'        => 1,
            'switch'        => $sp->switchid,
            'switchportid'  => $sp->id,
            'speed'         => 10000,
            'lag_framing'   => true,
            'ipv4enabled'   => true,
            'ipv4address'   => 'auto',
            'ipv4hostname'  => 'locking-test.example.com',
            'ipv6enabled'   => false,
        ], $overrides );
    }

    /**
     * An onboarding order for a new member with the given connection.
     *
     * @param  string  $shortname
     * @param  array   $connection
     * @param  array   $member  overrides of the member section
     *
     * @return array<string,mixed>
     */
    private function order( string $shortname, array $connection, array $member = [] ): array
    {
        return [
            'member'     => array_merge( [
                'name'              => "Locking Test {$shortname}",
                'shortname'         => $shortname,
                'abbreviatedName'   => $shortname,
                'type'              => Customer::TYPE_FULL,
                'status'            => Customer::STATUS_NORMAL,
                'datejoin'          => '2026-01-01',
                'autsys'            => 65553,
            ], $member ),
            'connection' => $connection,
        ];
    }

    // ---- channel groups ------------------------------------------------------------------------

    /**
     * A new LAG's channel group is picked with plain reads. Unless the switch is locked before
     * the first of them, a request which waited for another order on the same switch picks
     * from a snapshot which does not have that order's channel group - and takes it too.
     */
    public function testCreatingAConnectionLocksItsSwitchBeforeAnythingElse(): void
    {
        $transactions = $this->transactionQueries(
            fn() => $this->provisioning( 'POST', 'member/5/connection', $this->lagConnection() )->assertStatus( 201 )
        );

        $statements = $this->transactionWith( $transactions, '/^insert into `virtualinterface`/' );

        $this->assertMatchesRegularExpression( self::SWITCH_LOCK, $statements[ 0 ],
            "the first statement of the transaction is not the lock on the switch:\n" . implode( "\n", $statements ) );
    }

    /**
     * The same for a connection created by an onboarding: the switch before the member, whose
     * creation already reads and writes.
     */
    public function testAnOnboardingLocksTheSwitchOfItsConnectionBeforeAnythingElse(): void
    {
        $transactions = $this->transactionQueries(
            fn() => $this->provisioning( 'POST', 'onboarding', $this->order( 'locktestonb', $this->lagConnection() ) )
                ->assertStatus( 201 )
        );

        $statements = $this->transactionWith( $transactions, '/^insert into `virtualinterface`/' );

        $this->assertMatchesRegularExpression( self::SWITCH_LOCK, $statements[ 0 ],
            "the first statement of the transaction is not the lock on the switch:\n" . implode( "\n", $statements ) );
    }

    /**
     * The channel group is still assigned, and unique on the switch.
     */
    public function testANewLagGetsAChannelGroupNoOtherConnectionOnTheSwitchUses(): void
    {
        $id = $this->provisioning( 'POST', 'member/5/connection', $this->lagConnection() )
            ->assertStatus( 201 )->json( 'connection.id' );

        $group = VirtualInterface::findOrFail( $id )->channelgroup;

        $this->assertNotNull( $group );
        $this->assertNotSame( 1, (int)$group, 'channel group 1 is virtual interface 1\'s on this switch' );
    }

    /**
     * No channel group left in the configured range: upstream's assignChannelGroup() throws,
     * which was a 500. It is a conflict with the connections which hold them, and nothing is
     * created.
     */
    public function testNoChannelGroupLeftIsAConflict(): void
    {
        config( [ 'ixp_fe.interfaces.channelgroup_start' => 1, 'ixp_fe.interfaces.channelgroup_end' => 2 ] );

        $payload = $this->lagConnection();
        $count   = VirtualInterface::count();

        $message = $this->provisioning( 'POST', 'member/5/connection', $payload )
            ->assertStatus( 409 )
            ->json( 'message' );

        $this->assertMatchesRegularExpression( '/^No channel group could be assigned to the LAG of connection \d+: '
            . 'Could not assign a free channel group number\. Nothing was changed\.$/', $message );

        $this->assertSame( $count, VirtualInterface::count() );
        $this->assertNull( SwitchPort::findOrFail( $payload[ 'switchportid' ] )->physicalInterface );
    }

    /**
     * The same in an onboarding: 409, and neither the member nor the connection exists.
     */
    public function testNoChannelGroupLeftIsAConflictInAnOnboarding(): void
    {
        config( [ 'ixp_fe.interfaces.channelgroup_start' => 1, 'ixp_fe.interfaces.channelgroup_end' => 2 ] );

        $count = VirtualInterface::count();

        $this->provisioning( 'POST', 'onboarding', $this->order( 'locktestnogroup', $this->lagConnection() ) )
            ->assertStatus( 409 );

        $this->assertSame( $count, VirtualInterface::count() );
        $this->assertNull( Customer::where( 'shortname', 'locktestnogroup' )->first() );
        $this->assertSame( 0, IPv4Address::whereHas( 'vlanInterface.virtualInterface.customer',
            fn( $q ) => $q->where( 'shortname', 'locktestnogroup' ) )->count() );
    }
}
