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

use IXP\Models\{
    IPv4Address,
    IPv6Address,
    NetworkInfo,
    Vlan
};

/**
 * A VLAN of a test's own, with the network information and the address pool it needs.
 *
 * The CI data's network information (192.0.2.0/25, 2001:db8::/64) does not cover its pools
 * (10.1.0.x, 2001:db8:1::), so a test of what the networks of a VLAN mean for its pool sets up
 * a VLAN of its own. RefreshDatabase rolls it back with the rest of the test.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning\Concerns
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
trait PoolVlan
{
    /**
     * A new, empty VLAN on infrastructure 1 with the given networks as its network information.
     *
     * @param  string  ...$networks  `address/length`, IPv4 or IPv6, written as it is to be stored
     *
     * @return Vlan
     */
    protected function poolVlan( string ...$networks ): Vlan
    {
        $vlan = Vlan::create( [
            'name'             => 'Pool test LAN',
            'number'           => 3999,
            'infrastructureid' => 1,
            'private'          => false,
        ] );

        foreach( $networks as $network ) {
            [ $address, $length ] = explode( '/', $network );

            NetworkInfo::create( [
                'vlanid'   => $vlan->id,
                'protocol' => str_contains( $address, ':' ) ? 6 : 4,
                'network'  => $address,
                'masklen'  => (int)$length,
            ] );
        }

        return $vlan;
    }

    /**
     * Add a network to a VLAN's pool the way an operator does, through the web UI's form.
     *
     * @param  Vlan    $vlan
     * @param  string  $network
     *
     * @return void
     */
    protected function addInTheWebUi( Vlan $vlan, string $network ): void
    {
        $this->actingAs( $this->getSuperUser() )
            ->post( route( 'ip-address@store' ), [ 'vlan' => $vlan->id, 'network' => $network ] )
            ->assertSessionHasNoErrors()
            ->assertRedirect();
    }

    /**
     * Store addresses in a VLAN's pool as they are written - whatever their notation.
     *
     * @param  Vlan    $vlan
     * @param  bool    $ipv6
     * @param  string  ...$addresses
     *
     * @return array<int,int>  the ids, in the order given
     */
    protected function storeInPool( Vlan $vlan, bool $ipv6, string ...$addresses ): array
    {
        /** @var class-string<IPv4Address|IPv6Address> $model */
        $model = $ipv6 ? IPv6Address::class : IPv4Address::class;
        $ids   = [];

        foreach( $addresses as $address ) {
            $ip          = new $model;
            $ip->vlanid  = $vlan->id;
            $ip->address = $address;
            $ip->save();

            $ids[] = $ip->id;
        }

        return $ids;
    }
}
