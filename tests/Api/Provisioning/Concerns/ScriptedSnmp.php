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

use Closure;

use OSS_SNMP\Exception as SnmpException;

use IXP\Support\Provisioning\BoundedSnmp;

/**
 * A BoundedSnmp whose switch answers from a script, without any network.
 *
 * It replaces request() only - where BoundedSnmp reaches the network - so that the deadline,
 * the stop at the first unanswered request and OSS_SNMP's cache and parsing all run as they do
 * against a switch. It is made in OSS_SNMP's test mode (its phpunit host and community), which
 * reports a fixed platform instead of querying one.
 *
 * The script maps an OID to its answer: for a walk the values by index, for a get the value;
 * TIMEOUT for a request the switch does not answer, ERROR for one it answers with an error, and
 * UNRESOLVED for one which fails as for a hostname which cannot be resolved. An OID which is not
 * in the script is answered with an error, as by a switch without the MIB. Each raises the
 * warning the PHP SNMP extension raises.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning\Concerns
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class ScriptedSnmp extends BoundedSnmp
{
    public const string TIMEOUT    = 'timeout';
    public const string ERROR      = 'error';
    public const string UNRESOLVED = 'unresolved';

    /**
     * The requests which reached the switch, as "<get|walk> <oid>".
     *
     * @var array<int,string>
     */
    public array $sent = [];

    /**
     * Called with the kind and the OID before each request is answered.
     */
    public ?Closure $before = null;

    /**
     * Nanoseconds added to the clock the deadline is measured by - time passing without a wait.
     */
    public int $elapsed = 0;

    /**
     * @param  array<string,mixed>  $script
     * @param  int                  $deadline
     */
    public function __construct( public array $script = [], int $deadline = 0 )
    {
        parent::__construct( 'phpunit.test.example.com', 'mXPOSpC52cSFg1qN', 1000, 5, $deadline );
    }

    #[\Override]
    protected function clock(): int
    {
        return parent::clock() + $this->elapsed;
    }

    #[\Override]
    protected function request( string $kind, string $oid ): mixed
    {
        $this->sent[] = "{$kind} {$oid}";

        if( $this->before ) {
            ( $this->before )( $kind, $oid );
        }

        $answer   = $this->script[ $oid ] ?? self::ERROR;
        $function = $kind === 'get' ? 'snmp2_get' : 'snmp2_real_walk';

        if( in_array( $answer, [ self::TIMEOUT, self::ERROR, self::UNRESOLVED ], true ) ) {
            trigger_error( match( $answer ) {
                self::TIMEOUT       => "{$function}(): No response from 192.0.2.1",
                self::UNRESOLVED    => "{$function}(): php_network_getaddresses: getaddrinfo for switch.invalid failed: Name or service not known",
                default             => "{$function}(): Error in packet at '{$oid}': (noSuchName) There is no such variable name in this MIB.",
            }, E_USER_WARNING );

            if( $kind === 'get' ) {
                throw new SnmpException( 'Could not perform walk for OID ' . $oid );
            }

            return false;
        }

        if( $kind === 'get' ) {
            return $this->getCache()->save( $oid, $answer );
        }

        $raw = [];

        foreach( (array)$answer as $index => $value ) {
            $raw[ "{$oid}.{$index}" ] = is_int( $value ) ? "INTEGER: {$value}" : 'STRING: "' . $value . '"';
        }

        return $raw;
    }
}
