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

namespace IXP\Http\Controllers\Api\V4\Provisioning;

use ErrorException;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

use IXP\Http\Controllers\Api\V4\Controller;
use IXP\Http\Requests\Api\V4\Provisioning\PollSwitchPorts;

use IXP\Models\Switcher;

use IXP\Support\{
    DatabaseLock,
    DatabaseLockTimeout
};

use IXP\Support\Provisioning\{
    BoundedSnmp,
    SnmpHostFactory,
    SnmpPollOutcome,
    SnmpPollRefusal,
    UnsupportedCharacters
};

use IXP\Support\Provisioning\Presenters\SnmpPollPresenter;

use OSS_SNMP\Exception as SnmpException;

/**
 * Provisioning API - the SNMP poll of a switch's ports
 *
 * Reads a switch and its ports by SNMP as the scheduled switch:snmp-poll and the web UI's poll
 * do - by calling the same code, unchanged: Switcher::snmpPoll(), Switcher::snmpPollSwitchPorts()
 * and SwitchPort::snmpUpdate(). An interface found for the first time becomes an active port of
 * type unset, which can be ordered at once unless the installation's orderable types leave out
 * unset ports (OrderablePorts); a port the switch does not report is left as it is.
 *
 * For a reseller, say: an interface added on the switch - a subinterface - is polled in here,
 * and the new port then given to a member with POST member/{cust}/connection.
 *
 * @author     KleyReX
 * @category   APIv4
 * @package    IXP\Http\Controllers\Api\V4\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class SnmpPollController extends Controller
{
    /**
     * Why a poll stopped: the switch's tables did not fit together.
     */
    private const string INCONSISTENT_DATA = 'inconsistent_data';

    /**
     * Poll a switch and its ports.
     *
     * Refused before anything is sent to the switch (409): a switch which is not active, or not
     * to be polled, as the scheduled poll leaves them out, or which has no hostname or community;
     * and while another request through this API polls the same switch - they hold a named lock
     * per switch. Without the PHP SNMP extension the answer is 503.
     *
     * The poll then goes as the scheduled one goes, but stops at the first request the switch
     * did not answer, and after the deadline (BoundedSnmp) - 503 - and goes no further than the
     * port it was reading, which may be left with empty MAU columns. The switch's own details are
     * read first and saved, then each port is read and saved in turn. That is not one transaction
     * - the switch is not to be waited for under a row lock - so a poll which stops half-way
     * keeps what it had written; repeating it completes it, as the next scheduled poll would.
     *
     * A dry run reads the same, with the poll's own `nosave`, and writes nothing.
     *
     * Text the switch reports which the database cannot store - an interface description with
     * an emoji, for a switchport table in utf8mb3 - stops the poll at that port as well (503,
     * `unsupported_characters`); it is the switch's, so a caller has nothing to correct.
     *
     * @param  PollSwitchPorts  $r
     * @param  Switcher         $switch
     * @param  SnmpHostFactory  $hosts
     *
     * @return JsonResponse
     */
    public function poll( PollSwitchPorts $r, Switcher $switch, SnmpHostFactory $hosts ): JsonResponse
    {
        try {
            self::checkPreconditions( $switch );

            $host = $hosts->forSwitch( $switch );

            return DatabaseLock::hold( 'ixpm_snmp_poll_' . $switch->id, 0,
                fn() => $this->run( $switch, $host, $r->dryRun() ) );
        } catch( DatabaseLockTimeout ) {
            return response()->json( [
                'message' => "Switch {$switch->name} is being polled through this API right now. Nothing was changed; "
                    . 'try again once that poll has ended.',
                'reason'  => 'poll_in_progress',
            ], 409 );
        } catch( SnmpPollRefusal $e ) {
            return response()->json( [ 'message' => $e->getMessage(), 'reason' => $e->reason ], $e->status );
        }
    }

    /**
     * Refuse to poll a switch which the scheduled poll leaves out, or which cannot be polled.
     *
     * @param  Switcher  $switch
     *
     * @return void
     *
     * @throws SnmpPollRefusal
     */
    private static function checkPreconditions( Switcher $switch ): void
    {
        if( !$switch->active ) {
            throw new SnmpPollRefusal( 409, 'switch_inactive', "Switch {$switch->name} is not active. Only active "
                . 'switches are polled, as by the scheduled switch:snmp-poll. Nothing was changed.' );
        }

        if( !$switch->poll ) {
            throw new SnmpPollRefusal( 409, 'polling_disabled', "Polling is switched off for switch {$switch->name}, "
                . 'so the scheduled switch:snmp-poll leaves it out as well. Nothing was changed.' );
        }

        if( trim( (string)$switch->hostname ) === '' ) {
            throw new SnmpPollRefusal( 409, 'no_hostname', "Switch {$switch->name} has no hostname to poll. "
                . 'Nothing was changed.' );
        }

        if( trim( (string)$switch->snmppasswd ) === '' ) {
            throw new SnmpPollRefusal( 409, 'no_community', "Switch {$switch->name} has no SNMP community, so the "
                . 'scheduled switch:snmp-poll skips it as well. Nothing was changed.' );
        }
    }

    /**
     * Poll the switch, holding its lock.
     *
     * @param  Switcher     $switch
     * @param  BoundedSnmp  $host
     * @param  bool         $dryRun
     *
     * @return JsonResponse
     *
     * @throws SnmpPollRefusal  503 when the poll stopped - also where the switch's tables do not
     *                          fit together: an index one walk reported and another did not
     *                          makes the poll's code raise a warning, which Laravel throws as
     *                          an ErrorException
     */
    private function run( Switcher $switch, BoundedSnmp $host, bool $dryRun ): JsonResponse
    {
        $result  = [];
        $written = false;

        try {
            $switch->snmpPoll( $host, false, true );

            if( $host->aborted() === null && !$dryRun ) {
                // Quietly: in a request, Observable logs the whole row of a change, SNMP
                // community included, to the table `log`. The scheduled poll, a console
                // process, is not logged either.
                $switch->saveQuietly();
                $written = true;
            }

            if( $host->aborted() === null ) {
                $switch->snmpPollSwitchPorts( $host, false, $result, $dryRun );
            }
        } catch( SnmpException $e ) {
            throw $this->stopped( $switch, $host->aborted() ?? 'snmp_error', $written, $e->getMessage() );
        } catch( ErrorException ) {
            throw $this->stopped( $switch, $host->aborted() ?? self::INCONSISTENT_DATA, $written );
        } catch( QueryException $e ) {
            if( !UnsupportedCharacters::matches( $e ) ) {
                throw $e;
            }

            throw $this->stopped( $switch, UnsupportedCharacters::REASON, $written );
        }

        if( ( $aborted = $host->aborted() ) !== null ) {
            throw $this->stopped( $switch, $aborted, $written );
        }

        $outcome = SnmpPollOutcome::fromResult( $result, !$dryRun );

        if( !$dryRun ) {
            Log::notice( "Provisioning API: SNMP poll of switch {$switch->name} (id {$switch->id}): " . count( $outcome->new )
                . ' new, ' . count( $outcome->changed ) . ' changed, ' . count( $outcome->missing ) . ' missing ports as '
                . Auth::user()->username );
        }

        return response()->json( SnmpPollPresenter::toArray( $switch, $outcome, $dryRun ) );
    }

    /**
     * The 503 of a poll which stopped - and, if it had written anything by then, a line in the log.
     *
     * @param  Switcher     $switch
     * @param  string       $reason   `no_response`, `deadline`, `snmp_error`, `inconsistent_data` or
     *                                `unsupported_characters`
     * @param  bool         $written  whether the poll had written anything
     * @param  string|null  $error    what OSS_SNMP reported - it names the OID, never the community
     *
     * @return SnmpPollRefusal
     */
    private function stopped( Switcher $switch, string $reason, bool $written, ?string $error = null ): SnmpPollRefusal
    {
        $message = match( $reason ) {
            BoundedSnmp::NO_RESPONSE => "Switch {$switch->name} ({$switch->hostname}) did not answer an SNMP request within "
                . SnmpHostFactory::timeoutMs() . ' ms and ' . SnmpHostFactory::retries() . ' retries: it cannot be reached, '
                . 'does not accept the community, or a filter drops the requests. The poll stopped there.',
            BoundedSnmp::DEADLINE    => "The SNMP poll of switch {$switch->name} stopped after "
                . SnmpHostFactory::deadline() . ' seconds (IXP_API_PROVISIONING_SNMP_POLL_DEADLINE).',
            self::INCONSISTENT_DATA  => "Switch {$switch->name} answered the SNMP requests of the poll with tables which "
                . 'do not fit together - an interface added or removed while they were read, say. The poll stopped there.',
            UnsupportedCharacters::REASON => "Switch {$switch->name} reported text - the name or description of an interface, "
                . 'say - with characters the database cannot store: characters outside the Basic Multilingual Plane, '
                . 'such as emoji, or bytes which are not UTF-8. The poll stopped there.',
            // OSS_SNMP reports every failed request alike: one the switch answered with an
            // error, and one which was never sent - for a hostname which cannot be resolved, say
            default                  => "An SNMP request to switch {$switch->name} ({$switch->hostname}) failed"
                . ( $error === null ? '.' : ': ' . rtrim( $error, '.' ) . '.' )
                . ' The switch may have answered it with an error, or its hostname cannot be resolved.',
        };

        if( $written ) {
            Log::warning( "Provisioning API: SNMP poll of switch {$switch->name} (id {$switch->id}) stopped ({$reason}) "
                . 'after it had begun to write, as ' . Auth::user()->username );

            $message .= $reason === UnsupportedCharacters::REASON
                ? ' What the poll had written by then stays. A repeat stops at the same place until the text is changed on '
                    . "the switch, or the database's tables are converted to utf8mb4."
                : ' What the poll had written by then stays: repeat it once the switch answers'
                    . ( $reason === self::INCONSISTENT_DATA ? ' consistently' : '' ) . ', which completes it.';
        } else {
            $message .= ' Nothing was changed.';
        }

        return new SnmpPollRefusal( 503, $reason, $message );
    }
}
