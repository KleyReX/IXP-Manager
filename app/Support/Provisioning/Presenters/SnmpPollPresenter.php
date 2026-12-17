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

namespace IXP\Support\Provisioning\Presenters;

use Carbon\Carbon;

use Illuminate\Database\Eloquent\Collection;

use IXP\Models\{
    Switcher,
    SwitchPort
};

use IXP\Support\Provisioning\SnmpPollOutcome;

/**
 * Provisioning API - the answer to an SNMP poll of a switch's ports
 *
 * The switch as GET switch shows it - never its SNMP community - when it was polled, how many
 * ports of which kind the poll found, the new, changed and missing ports, and the warnings (see
 * SnmpPollOutcome).
 *
 * A port is what SwitchPortPresenter shows - the representation of the switch_port webhooks -
 * plus `if_index` and `if_name`, by which the switch knows it. The other columns the poll
 * maintains are left out, as there: they change at every poll, and ifAlias is free text. A
 * port of a dry run which the poll would add has no id yet.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning\Presenters
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class SnmpPollPresenter
{
    /**
     * The answer to a poll.
     *
     * @param  Switcher         $switch
     * @param  SnmpPollOutcome  $outcome
     * @param  bool             $dryRun
     *
     * @return array<string,mixed>
     */
    public static function toArray( Switcher $switch, SnmpPollOutcome $outcome, bool $dryRun ): array
    {
        $changed = array_map( fn( array $c ) => $c[ 'port' ], $outcome->changed );

        // the ports of a dry run which the poll would add are not in the database: nothing to load
        ( new Collection( array_filter( array_merge( $outcome->new, $changed, $outcome->missing ),
            fn( SwitchPort $sp ) => $sp->exists ) ) )->loadMissing( SwitchPortPresenter::RELATIONS );

        return [
            'switch'    => SwitchPresenter::toArray( $switch ),
            'dry_run'   => $dryRun,
            'polled_at' => $switch->lastPolled === null ? null : Carbon::parse( $switch->lastPolled )->toIso8601String(),
            'counts'    => [
                'seen'          => $outcome->seen,
                'new'           => count( $outcome->new ),
                'changed'       => count( $outcome->changed ),
                'missing'       => count( $outcome->missing ),
                'duplicates'    => count( $outcome->duplicates ),
                'manual'        => count( $outcome->manual ),
            ],
            'new'       => array_map( fn( SwitchPort $sp ) => self::port( $sp ), $outcome->new ),
            'changed'   => array_map( fn( array $c ) => self::port( $c[ 'port' ] ) + [ 'previous' => $c[ 'previous' ] ], $outcome->changed ),
            'missing'   => array_map( fn( SwitchPort $sp ) => self::port( $sp ), $outcome->missing ),
            'warnings'  => $outcome->warnings( $dryRun ),
        ];
    }

    /**
     * A port as the answer shows it.
     *
     * @param  SwitchPort  $sp
     *
     * @return array<string,mixed>
     */
    public static function port( SwitchPort $sp ): array
    {
        return SwitchPortPresenter::toArray( $sp ) + [
            'if_index'  => $sp->ifIndex === null ? null : (int)$sp->ifIndex,
            'if_name'   => $sp->ifName,
        ];
    }
}
