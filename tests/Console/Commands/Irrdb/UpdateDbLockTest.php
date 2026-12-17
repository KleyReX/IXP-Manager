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

namespace Tests\Console\Commands\Irrdb;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use IXP\Contracts\IrrQuerier;
use IXP\Exceptions\GeneralException;
use IXP\Mail\Alert;
use IXP\Models\Customer;
use IXP\Models\IrrdbAsn;
use IXP\Models\IrrdbConfig;
use IXP\Models\IrrdbPrefix;
use IXP\Models\VirtualInterface;
use IXP\Models\VlanInterface;
use IXP\Tasks\Irrdb\UpdateDb;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Tests that irrdb:update-prefix-db / irrdb:update-asn-db share the per customer
 * IRRDB update lock with the web UI's UpdateIrrdb job.
 */
class UpdateDbLockTest extends TestCase
{
    private Customer $customer;

    public function setUp(): void
    {
        parent::setUp();

        $this->customer = Customer::create( [
            'name'   => 'Test Customer',
            'irrdb'  => IrrdbConfig::where( 'source', 'RIPE' )->firstOrFail()->id,
            'autsys' => 1213,
            'status' => Customer::STATUS_NORMAL,
        ] );

        $vi = VirtualInterface::create( [ 'custid' => $this->customer->id ] );

        $vli = VlanInterface::create( [
            'virtualinterfaceid' => $vi->id,
            'rsclient'           => true,
            'irrdbfilter'        => true,
        ] );
        $vli->ipv4enabled = true;
        $vli->save();

        config( [ 'mail.alerts_recipient.address' => 'alerts@example.com' ] );
        Mail::fake();
    }

    private function mockIrrQuerier(): MockInterface
    {
        $bgp = Mockery::mock( IrrQuerier::class );
        $this->app->instance( IrrQuerier::class, $bgp );
        return $bgp;
    }

    private function mockIrrQuerierReturning( array $prefixes, array $asns ): void
    {
        $bgp = $this->mockIrrQuerier();
        $bgp->shouldReceive( 'setWhois' )->andReturnSelf();
        $bgp->shouldReceive( 'setSources' )->andReturnSelf();
        $bgp->shouldReceive( 'getPrefixList' )->with( 'as1213', 4 )->andReturn( $prefixes );
        $bgp->shouldReceive( 'getAsnList' )->with( 'as1213', 4 )->andReturn( $asns );
    }

    private function prefixes(): array
    {
        return IrrdbPrefix::where( 'customer_id', $this->customer->id )->pluck( 'prefix' )->toArray();
    }

    private function asns(): array
    {
        return IrrdbAsn::where( 'customer_id', $this->customer->id )->pluck( 'asn' )->toArray();
    }

    public function testLockIsPerCustomerAndType(): void
    {
        $this->assertTrue( UpdateDb::lockFor( $this->customer, 'prefix' )->get() );

        $this->assertFalse( UpdateDb::lockFor( $this->customer, 'prefix' )->get() );
        $this->assertTrue( UpdateDb::lockFor( $this->customer, 'asn' )->get() );
        $this->assertTrue( UpdateDb::lockFor( Customer::whereKeyNot( $this->customer->id )->firstOrFail(), 'prefix' )->get() );
    }

    public function testLockCanBeReleasedElsewhereByItsOwnerOnly(): void
    {
        // e.g. taken by a web request which queues the update ...
        $this->assertTrue( UpdateDb::lockFor( $this->customer, 'prefix', 'run-1' )->get() );

        // ... and released by the queue worker which ran it, which knows the customer's id only:
        $this->assertFalse( UpdateDb::lockFor( $this->customer->id, 'prefix', 'run-2' )->release() );
        $this->assertFalse( UpdateDb::lockFor( $this->customer->id, 'prefix' )->get() );

        $this->assertTrue( UpdateDb::lockFor( $this->customer->id, 'prefix', 'run-1' )->release() );
        $this->assertTrue( UpdateDb::lockFor( $this->customer, 'prefix' )->get() );
    }

    public function testLocksSupportedReportsWhetherLockForCanLock(): void
    {
        $this->assertTrue( UpdateDb::locksSupported() );

        config( [ 'cache.stores.irrdb-lock-test' => [ 'driver' => 'null' ], 'cache.default' => 'irrdb-lock-test' ] );

        $this->assertFalse( UpdateDb::locksSupported() );
    }

    public function testPrefixUpdateSkipsCustomerWhileAnotherUpdateIsRunning(): void
    {
        // e.g. the web UI's UpdateIrrdb job is updating this customer's prefixes right now
        $this->assertTrue( UpdateDb::lockFor( $this->customer, 'prefix' )->get() );

        $this->mockIrrQuerier()->shouldNotReceive( 'setWhois', 'setSources', 'getPrefixList', 'getAsnList' );

        $this->artisan( 'irrdb:update-prefix-db', [ '--id' => $this->customer->id, '--alert-email' => true ] )
            ->expectsOutputToContain( 'IRRDB prefix update skipped for Test Customer/AS1213' )
            ->doesntExpectOutputToContain( 'update failed' )
            ->assertExitCode( 0 );

        Mail::assertNothingSent();
        $this->assertEquals( [], $this->prefixes() );
    }

    public function testAsnUpdateSkipsCustomerWhileAnotherUpdateIsRunning(): void
    {
        $this->assertTrue( UpdateDb::lockFor( $this->customer, 'asn' )->get() );

        $this->mockIrrQuerier()->shouldNotReceive( 'setWhois', 'setSources', 'getPrefixList', 'getAsnList' );

        $this->artisan( 'irrdb:update-asn-db', [ '--id' => $this->customer->id, '--alert-email' => true ] )
            ->expectsOutputToContain( 'IRRDB asn update skipped for Test Customer/AS1213' )
            ->doesntExpectOutputToContain( 'update failed' )
            ->assertExitCode( 0 );

        Mail::assertNothingSent();
        $this->assertEquals( [], $this->asns() );
    }

    public function testUpdatesReleaseTheLock(): void
    {
        $this->mockIrrQuerierReturning( [ '192.0.2.0/24' ], [ 1213 ] );

        $this->artisan( 'irrdb:update-prefix-db', [ '--id' => $this->customer->id ] )->assertExitCode( 0 );
        $this->artisan( 'irrdb:update-asn-db', [ '--id' => $this->customer->id ] )->assertExitCode( 0 );

        $this->assertEquals( [ '192.0.2.0/24' ], $this->prefixes() );
        $this->assertEquals( [ 1213 ], $this->asns() );

        $this->assertTrue( UpdateDb::lockFor( $this->customer, 'prefix' )->get() );
        $this->assertTrue( UpdateDb::lockFor( $this->customer, 'asn' )->get() );
    }

    public function testFailedUpdateStillAlertsAndReleasesTheLock(): void
    {
        $bgp = $this->mockIrrQuerier();
        $bgp->shouldReceive( 'setWhois' )->andReturnSelf();
        $bgp->shouldReceive( 'setSources' )->andReturnSelf();
        $bgp->expects( 'getPrefixList' )->andThrow( new GeneralException( 'bgpq3 failed' ) );

        $this->artisan( 'irrdb:update-prefix-db', [ '--id' => $this->customer->id, '--alert-email' => true ] )
            ->expectsOutputToContain( 'IRRDB prefix update failed for Test Customer/AS1213' )
            ->assertExitCode( 0 );

        Mail::assertSentCount( 1 );
        Mail::assertSent( Alert::class, fn( Alert $m ) => $m->alert === 'IRRDB prefix update failed for Test Customer/AS1213' );
        $this->assertTrue( UpdateDb::lockFor( $this->customer, 'prefix' )->get() );
    }

    public static function cacheStoresWithoutLocks(): array
    {
        return [
            'store without lock support' => [ [ 'driver' => 'storage', 'disk' => 'irrdb-lock-test' ] ],
            'null store'                 => [ [ 'driver' => 'null' ] ],
        ];
    }

    #[DataProvider( 'cacheStoresWithoutLocks' )]
    public function testUpdatesWithoutLockAndWarnsIfTheCacheStoreCannotLock( array $store ): void
    {
        Storage::fake( 'irrdb-lock-test' );
        config( [ 'cache.stores.irrdb-lock-test' => $store, 'cache.default' => 'irrdb-lock-test' ] );
        Log::spy();

        $this->assertNull( UpdateDb::lockFor( $this->customer, 'prefix' ) );

        $this->mockIrrQuerierReturning( [ '192.0.2.0/24' ], [] );

        $this->artisan( 'irrdb:update-prefix-db', [ '--id' => $this->customer->id ] )->assertExitCode( 0 );

        $this->assertEquals( [ '192.0.2.0/24' ], $this->prefixes() );
        Log::shouldHaveReceived( 'warning' )->with( Mockery::pattern( '/does not support locks/' ) )->atLeast()->once();
    }
}
