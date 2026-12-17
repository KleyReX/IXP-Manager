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

namespace Tests\Api\Provisioning\Concerns;

use Illuminate\Testing\TestResponse;

use IXP\Contracts\IrrQuerier;

use IXP\Models\{
    Customer,
    IrrdbAsn,
    IrrdbConfig,
    IrrdbPrefix,
    VirtualInterface,
    VlanInterface
};

use Mockery;
use Mockery\MockInterface;

/**
 * Members with IRRDB data, and an IRRDB query utility which runs nothing.
 *
 * bgpq3 / bgpq4 are not needed: every test which reaches a query binds a Mockery mock of
 * IrrQuerier in the container, which is where the IRRDB tasks, the refresh job and the web UI's
 * job get it from.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning\Concerns
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
trait IrrdbMembers
{
    /**
     * A member with the RIPE IRRDB source and one connection with one VLAN interface.
     *
     * @param  array<string,mixed>  $vli    rsclient, irrdbfilter, ipv4enabled, ipv6enabled
     * @param  array<string,mixed>  $cust   member attributes over the defaults
     *
     * @return Customer
     */
    protected function irrdbMember( array $vli = [], array $cust = [] ): Customer
    {
        $n = Customer::max( 'id' ) + 1;

        $c = Customer::create( array_merge( [
            'name'      => "IRRDB Test Member {$n}",
            'shortname' => "irrdbtest{$n}",
            'irrdb'     => IrrdbConfig::where( 'source', 'RIPE' )->firstOrFail()->id,
            'autsys'    => 64511,
            'status'    => Customer::STATUS_NORMAL,
        ], $cust ) );

        $vi = VirtualInterface::create( [ 'custid' => $c->id ] );

        $i = VlanInterface::create( [
            'virtualinterfaceid' => $vi->id,
            'rsclient'           => $vli[ 'rsclient' ] ?? true,
            'irrdbfilter'        => $vli[ 'irrdbfilter' ] ?? true,
        ] );
        $i->ipv4enabled = $vli[ 'ipv4enabled' ] ?? true;
        $i->ipv6enabled = $vli[ 'ipv6enabled' ] ?? true;
        $i->save();

        return $c;
    }

    /**
     * Store prefixes for a member as the tasks store them.
     *
     * @param  Customer       $c
     * @param  int            $protocol
     * @param  array<string>  $prefixes
     *
     * @return void
     */
    protected function storePrefixes( Customer $c, int $protocol, array $prefixes ): void
    {
        foreach( $prefixes as $p ) {
            IrrdbPrefix::create( [ 'customer_id' => $c->id, 'prefix' => $p, 'protocol' => $protocol,
                'first_seen' => now(), 'last_seen' => now() ] );
        }
    }

    /**
     * Store ASNs for a member as the tasks store them.
     *
     * @param  Customer    $c
     * @param  int         $protocol
     * @param  array<int>  $asns
     *
     * @return void
     */
    protected function storeAsns( Customer $c, int $protocol, array $asns ): void
    {
        foreach( $asns as $a ) {
            IrrdbAsn::create( [ 'customer_id' => $c->id, 'asn' => $a, 'protocol' => $protocol,
                'first_seen' => now(), 'last_seen' => now() ] );
        }
    }

    /**
     * The stored prefixes of a member for a protocol, sorted.
     *
     * @return array<string>
     */
    protected function prefixesOf( Customer $c, int $protocol ): array
    {
        return IrrdbPrefix::where( 'customer_id', $c->id )->where( 'protocol', $protocol )->orderBy( 'prefix' )->pluck( 'prefix' )->all();
    }

    /**
     * The stored ASNs of a member for a protocol, sorted.
     *
     * @return array<int>
     */
    protected function asnsOf( Customer $c, int $protocol ): array
    {
        return IrrdbAsn::where( 'customer_id', $c->id )->where( 'protocol', $protocol )->orderBy( 'asn' )->pluck( 'asn' )->all();
    }

    /**
     * Bind a mock of the IRRDB query utility which accepts the whois host and sources.
     *
     * @return MockInterface
     */
    protected function mockQuerier(): MockInterface
    {
        $q = Mockery::mock( IrrQuerier::class );
        $q->shouldReceive( 'setWhois' )->andReturnSelf();
        $q->shouldReceive( 'setSources' )->andReturnSelf();

        $this->app->instance( IrrQuerier::class, $q );

        return $q;
    }

    /**
     * Make the IRRDB query utility unusable, as IXP_IRRDB_UTILITY=none does.
     *
     * @return void
     */
    protected function noQuerier(): void
    {
        $this->app->forgetInstance( IrrQuerier::class );
        config( [ 'ixp.irrdb.utility' => 'none' ] );
    }

    /**
     * A request with the superuser key.
     */
    protected function irrdbApi( string $method, string $uri, array $data = [], string $key = self::API_KEY_SUPERUSER ): TestResponse
    {
        return $this->json( $method, '/admin/api/v4/provisioning/' . $uri, $data, [ 'X-IXP-Manager-API-Key' => $key ] );
    }
}
