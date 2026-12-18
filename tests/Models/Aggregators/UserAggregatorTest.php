<?php
/*
 * Copyright (C) 2009 - 2026 Internet Neutral Exchange Association Company Limited By Guarantee.
 * All Rights Reserved.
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

namespace Tests\Models\Aggregators;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

use IXP\Events\User\UserAddedToCustomer;
use IXP\Events\User\UserCreated;
use IXP\Models\Aggregators\UserAggregator;
use IXP\Models\Customer;
use IXP\Models\CustomerToUser;
use IXP\Models\User;

use PHPUnit\Framework\Attributes\DataProvider;

use Tests\TestCase;

class UserAggregatorTest extends TestCase
{
    // documentation ASN (RFC 5398), not used in the CI test data
    private const int ASN = 64496;

    /**
     * Customer::hasLeft() decides whether a customer is linked and treats any
     * leave date as having left, including today and a date in the future.
     *
     * @return array<string, array{int}>
     */
    public static function leaveDateProvider(): array
    {
        return [
            'left in the past'     => [ -365 ],
            'leaves today'         => [ 0 ],
            'leaves in the future' => [ 30 ],
        ];
    }

    /**
     * The same ASN can be on more than one customer record, e.g. a member that
     * left and later rejoined as a new customer. Neither the order in which the
     * records were created nor the leave date of the old record must matter.
     *
     * @return array<string, array{bool, int}>
     */
    public static function leftAndCurrentCustomerProvider(): array
    {
        $cases = [];

        foreach( self::leaveDateProvider() as $name => [ $leavesInDays ] ) {
            $cases[ $name . ', created first' ] = [ true, $leavesInDays ];
            $cases[ $name . ', created last' ]  = [ false, $leavesInDays ];
        }

        return $cases;
    }

    #[DataProvider( 'leftAndCurrentCustomerProvider' )]
    public function testPeeringDbLoginPrefersCurrentCustomerOverOneThatHasLeft( bool $leftFirst, int $leavesInDays ): void
    {
        Event::fake( [ UserCreated::class, UserAddedToCustomer::class ] );
        Log::spy();

        $dateleave = now()->addDays( $leavesInDays )->toDateString();

        if( $leftFirst ) {
            $this->createCustomer( 'pdbtestleft', '2020-01-01', $dateleave );
            $current = $this->createCustomer( 'pdbtestcurrent', '2024-06-01', null );
        } else {
            $current = $this->createCustomer( 'pdbtestcurrent', '2024-06-01', null );
            $this->createCustomer( 'pdbtestleft', '2020-01-01', $dateleave );
        }

        $result = UserAggregator::findOrCreateFromPeeringDb( $this->pdbUser() );

        $this->assertInstanceOf( User::class, $result[ 'user' ] );
        $this->assertSame( [ $current->id ], $result[ 'user' ]->customers()->pluck( 'cust.id' )->all() );
        $this->assertSame( $current->id, $result[ 'user' ]->custid );
        $this->assertSame( [ $current->id ], array_map( fn( Customer $c ) => $c->id, $result[ 'added_to' ] ) );

        Event::assertDispatched( UserCreated::class );

        // only one of the two customers is current, so there is nothing to warn about
        Log::shouldNotHaveReceived( 'warning' );
    }

    public function testPeeringDbLoginPicksLowestIdOfSeveralCurrentCustomers(): void
    {
        Event::fake( [ UserCreated::class, UserAddedToCustomer::class ] );
        Log::spy();

        $first  = $this->createCustomer( 'pdbtestcurrent1', '2024-06-01', null );
        $second = $this->createCustomer( 'pdbtestcurrent2', '2024-06-01', null );

        $result = UserAggregator::findOrCreateFromPeeringDb( $this->pdbUser() );

        $this->assertInstanceOf( User::class, $result[ 'user' ] );
        $this->assertSame( [ $first->id ], $result[ 'user' ]->customers()->pluck( 'cust.id' )->all() );

        Log::shouldHaveReceived( 'warning' )->once()->with(
            'PeeringDB OAuth: AS' . self::ASN . ' is used by more than one current customer (ids: '
                . $first->id . ', ' . $second->id . '), using the one with the lowest id'
        );
    }

    #[DataProvider( 'leaveDateProvider' )]
    public function testPeeringDbLoginSkipsCustomerThatHasLeft( int $leavesInDays ): void
    {
        Event::fake( [ UserCreated::class, UserAddedToCustomer::class ] );

        $this->createCustomer( 'pdbtestleft', '2020-01-01', now()->addDays( $leavesInDays )->toDateString() );

        $result = UserAggregator::findOrCreateFromPeeringDb( $this->pdbUser() );

        $this->assertNull( $result[ 'user' ] );
        $this->assertSame( [], $result[ 'added_to' ] );
        $this->assertDatabaseMissing( 'user', [ 'peeringdb_id' => 4242 ] );

        Event::assertNotDispatched( UserCreated::class );
    }

    /**
     * A PeeringDB user can already be linked to the record of a member from before
     * it left and rejoined, by an earlier PeeringDB login or by hand.
     *
     * @return array<string, array{bool}>
     */
    public static function existingLinkProvider(): array
    {
        return [
            'linked by PeeringDB' => [ true ],
            'linked by hand'      => [ false ],
        ];
    }

    #[DataProvider( 'existingLinkProvider' )]
    public function testPeeringDbLoginLinksCurrentCustomerWhenLinkedToOneThatHasLeft( bool $linkedByPeeringDb ): void
    {
        Event::fake( [ UserCreated::class, UserAddedToCustomer::class ] );

        $left    = $this->createCustomer( 'pdbtestleft', '2020-01-01', '2023-12-31' );
        $current = $this->createCustomer( 'pdbtestcurrent', '2024-06-01', null );
        $user    = $this->createPdbUserLinkedTo( $left, $linkedByPeeringDb );

        $result = UserAggregator::findOrCreateFromPeeringDb( $this->pdbUser() );

        $this->assertInstanceOf( User::class, $result[ 'user' ] );
        $this->assertSame( $user->id, $result[ 'user' ]->id );
        $this->assertSame( [ $left->id, $current->id ], $result[ 'user' ]->customers()->pluck( 'cust.id' )->all() );
        $this->assertSame( [ $current->id ], array_map( fn( Customer $c ) => $c->id, $result[ 'added_to' ] ) );
        $this->assertSame( [], $result[ 'removed_from' ] );

        Event::assertNotDispatched( UserCreated::class );
        Event::assertDispatched( UserAddedToCustomer::class, fn( UserAddedToCustomer $e ) => $e->c2u->customer_id === $current->id );

        // the next login finds both links and changes nothing
        $result = UserAggregator::findOrCreateFromPeeringDb( $this->pdbUser() );

        $this->assertInstanceOf( User::class, $result[ 'user' ] );
        $this->assertSame( [ $left->id, $current->id ], $result[ 'user' ]->customers()->pluck( 'cust.id' )->all() );
        $this->assertSame( [], $result[ 'added_to' ] );
        $this->assertSame( [], $result[ 'removed_from' ] );
    }

    public function testPeeringDbLoginKeepsLinkToCustomerThatHasLeftWhenThereIsNoCurrentOne(): void
    {
        Event::fake( [ UserCreated::class, UserAddedToCustomer::class ] );

        $left = $this->createCustomer( 'pdbtestleft', '2020-01-01', '2023-12-31' );
        $user = $this->createPdbUserLinkedTo( $left, true );

        $result = UserAggregator::findOrCreateFromPeeringDb( $this->pdbUser() );

        $this->assertInstanceOf( User::class, $result[ 'user' ] );
        $this->assertSame( $user->id, $result[ 'user' ]->id );
        $this->assertSame( [ $left->id ], $result[ 'user' ]->customers()->pluck( 'cust.id' )->all() );
        $this->assertSame( [], $result[ 'added_to' ] );
        $this->assertSame( [], $result[ 'removed_from' ] );

        Event::assertNotDispatched( UserAddedToCustomer::class );
    }

    private function createCustomer( string $shortname, string $datejoin, ?string $dateleave ): Customer
    {
        return Customer::create( [
            'name'            => 'PeeringDB Test ' . $shortname,
            'shortname'       => $shortname,
            'type'            => Customer::TYPE_FULL,
            'status'          => Customer::STATUS_NORMAL,
            'autsys'          => self::ASN,
            'datejoin'        => $datejoin,
            'dateleave'       => $dateleave,
            'peeringdb_oauth' => true,
        ] );
    }

    /**
     * The user of the PeeringDB account from pdbUser() as an earlier login left it.
     */
    private function createPdbUserLinkedTo( Customer $cust, bool $linkedByPeeringDb ): User
    {
        $user = new User();
        $user->peeringdb_id = 4242;
        $user->username     = 'joe.bloggs';
        $user->creator      = 'OAuth-PeeringDB';
        $user->custid       = $cust->id;
        $user->save();

        $c2u = new CustomerToUser();
        $c2u->customer_id      = $cust->id;
        $c2u->user_id          = $user->id;
        $c2u->privs            = User::AUTH_CUSTUSER;
        $c2u->extra_attributes = $linkedByPeeringDb ? [ 'created_by' => [ 'type' => 'PeeringDB' ] ] : null;
        $c2u->save();

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function pdbUser(): array
    {
        return [
            'id'             => 4242,
            'name'           => 'Joe Bloggs',
            'given_name'     => 'Joe',
            'family_name'    => 'Bloggs',
            'email'          => 'joe.bloggs@example.com',
            'verified_user'  => true,
            'verified_email' => true,
            'networks'       => [
                [ 'perms' => 1, 'id' => 1234, 'name' => 'Example Network', 'asn' => self::ASN ],
            ],
        ];
    }
}
