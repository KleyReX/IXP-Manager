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

use Illuminate\Support\Facades\DB;

/**
 * A second VLAN with address pools beside VLAN 1, for a connection in two VLANs.
 *
 * A connection's VLANs must belong to the infrastructure of its switch ports. The CI data has
 * one VLAN with IPv4 and IPv6 pools per infrastructure - VLAN 1 ("Peering LAN 1") on
 * infrastructure 1, VLAN 2 ("Peering LAN 2") on infrastructure 2 - so a test which adds a
 * second VLAN to a connection, or moves a VLAN interface between the two, puts VLAN 2 on
 * infrastructure 1 first. The connections the CI data has in VLAN 2 are then on ports of
 * another infrastructure than their VLAN; the tests read them, but do not change them.
 * RefreshDatabase rolls the move back with the rest of the test.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning\Concerns
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
trait SecondVlan
{
    /**
     * Put VLAN 2 on infrastructure 1, beside VLAN 1.
     *
     * @return void
     */
    protected function moveVlan2BesideVlan1(): void
    {
        DB::table( 'vlan' )->where( 'id', 2 )->update( [ 'infrastructureid' => 1 ] );
    }
}
