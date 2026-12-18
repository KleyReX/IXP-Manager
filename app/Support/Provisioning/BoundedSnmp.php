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

namespace IXP\Support\Provisioning;

use SensitiveParameter;

use OSS_SNMP\Cache\Basic as BasicCache;
use OSS_SNMP\Exception as SnmpException;
use OSS_SNMP\SNMP;

/**
 * An OSS_SNMP host which stops talking to a switch that has stopped answering, or for which a
 * request has taken long enough.
 *
 * The SNMP poll of a switch (Switcher::snmpPoll(), Switcher::snmpPollSwitchPorts() and
 * SwitchPort::snmpUpdate()) catches the exceptions of the MIBs a switch may not support - MAU,
 * LAG, the SNMP engine - and goes on. A switch which does not answer at all makes each of those
 * requests wait for its timeout, every retry included, port after port: the scheduled poll
 * takes as long as it takes, which a request cannot.
 *
 * So this host stops at the first request the switch did not answer: every later request fails
 * at once, with an exception, without being sent - and aborted() says `no_response`. That
 * includes what the cache of OSS_SNMP holds, which is not read once the host has stopped:
 * the poll would otherwise go on through the remaining ports from the cache, without the MIBs it
 * goes on without - emptying their columns of every port, and adding the new ones. As it is, the
 * next read of the IF-MIB ends the poll; the port being read when the host stopped is saved with
 * the MAU columns of the requests which failed left empty, as the scheduled poll leaves those of
 * a MAU request which fails.
 *
 * A switch which answers with an error - no such object, a MIB it does not support - has
 * answered: that is not a reason to stop, and the poll handles it as the scheduled poll does. A
 * deadline, optional, stops the host the same way once that many seconds have passed since it
 * was made (`deadline`), at the next request which would be sent; a request sent before it can
 * take its full timeout beyond it.
 *
 * What did not answer is told from the warning the PHP SNMP extension raises, which OSS_SNMP
 * suppresses: "No response from <host>". It names the host, never the community.
 *
 * The community is held by OSS_SNMP, as for any host: never log this object, nor hand it to a
 * log context or an exception.
 *
 * Not final: request() is where the network is reached, and clock() what the deadline is
 * measured by; the tests replace them.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class BoundedSnmp extends SNMP
{
    /**
     * Why the host stopped: the switch did not answer a request.
     */
    public const string NO_RESPONSE = 'no_response';

    /**
     * Why the host stopped: the deadline passed.
     */
    public const string DEADLINE = 'deadline';

    /**
     * Set by OSS_SNMP's setHost() without being declared there - declared here, so that making a
     * host is not the creation of a dynamic property, which PHP deprecates.
     *
     * @var array<mixed>
     */
    protected $_resultCache = [];

    /**
     * Why the host has stopped sending requests, or null while it has not.
     */
    private ?string $aborted = null;

    /**
     * When the deadline passes, as clock() counts, or null for none.
     */
    private ?int $deadlineAt;

    /**
     * While a request is sent: the warning of the PHP SNMP extension, if it raised one.
     */
    private ?string $warning = null;

    /**
     * While a request is sent: the error handler there was before.
     *
     * @var callable|null
     */
    private $previousHandler = null;

    /**
     * @param  string  $host       the switch's hostname
     * @param  string  $community  the SNMP v2c community
     * @param  int     $timeoutMs  the timeout of one attempt of a request, in milliseconds
     * @param  int     $retries    how often a request is repeated which got no answer
     * @param  int     $deadline   seconds from now after which no request is sent any more;
     *                             0 for no deadline
     */
    public function __construct( string $host, #[SensitiveParameter] string $community, int $timeoutMs, int $retries, int $deadline )
    {
        parent::__construct( $host, $community );

        // as setTimeout() and setRetry() set them - whose docblocks name a class which does not exist
        $this->_timeout = $timeoutMs * 1000;
        $this->_retry   = $retries;

        $this->deadlineAt = $deadline > 0 ? $this->clock() + $deadline * 1_000_000_000 : null;
    }

    /**
     * Why the host has stopped sending requests - `no_response` or `deadline` - or null while it
     * has not.
     *
     * @return string|null
     */
    public function aborted(): ?string
    {
        return $this->aborted;
    }

    /**
     * Get a single SNMP value - from the cache, or from the switch - unless the host has stopped.
     *
     * @param  string  $oid
     *
     * @return mixed
     *
     * @throws SnmpException  when the request failed or was not sent
     */
    #[\Override]
    public function get( $oid ): mixed
    {
        if( ( $value = $this->cached( (string)$oid ) ) !== null ) {
            return $value;
        }

        $this->mustSend( (string)$oid );

        return $this->send( 'get', (string)$oid );
    }

    /**
     * Walk an OID on the switch unless the host has stopped.
     *
     * OSS_SNMP's walks look in the cache themselves, and come here only for what is not in it -
     * or for everything once the host has stopped, which disables the cache.
     *
     * @param  string  $oid
     *
     * @return array  the walk as the PHP SNMP extension returns it - false where it failed
     *
     * @throws SnmpException  when the request was not sent
     */
    #[\Override]
    public function realWalk( $oid )
    {
        $this->mustSend( (string)$oid );

        return $this->send( 'walk', (string)$oid );
    }

    /**
     * Send one request to the switch, as OSS_SNMP sends it: `get` or `walk`.
     *
     * @param  string  $kind
     * @param  string  $oid
     *
     * @return mixed  for a get the value, for a walk the raw result or false
     *
     * @throws SnmpException  when a get failed
     */
    protected function request( string $kind, string $oid ): mixed
    {
        return $kind === 'get' ? parent::get( $oid ) : parent::realWalk( $oid );
    }

    /**
     * The time the deadline is measured in: nanoseconds of a monotonic clock.
     *
     * @return int
     */
    protected function clock(): int
    {
        return (int)hrtime( true );
    }

    /**
     * What OSS_SNMP's cache holds for an OID, or null.
     *
     * Its own Cache\Basic, the only cache this host has: the abstract cache declares load()
     * protected.
     *
     * @param  string  $oid
     *
     * @return mixed
     */
    private function cached( string $oid ): mixed
    {
        $cache = $this->getCache();

        return $this->cache() && $cache instanceof BasicCache ? $cache->load( $oid ) : null;
    }

    /**
     * Refuse to send a request once the host has stopped - or the deadline has passed, which
     * stops it.
     *
     * @param  string  $oid
     *
     * @return void
     *
     * @throws SnmpException
     */
    private function mustSend( string $oid ): void
    {
        if( $this->aborted === null && $this->deadlineAt !== null && $this->clock() >= $this->deadlineAt ) {
            $this->stop( self::DEADLINE );
        }

        if( $this->aborted !== null ) {
            throw new SnmpException( "SNMP request for OID {$oid} not sent: the poll has stopped ({$this->aborted})" );
        }
    }

    /**
     * Send a request, and stop the host if the switch did not answer it.
     *
     * The warnings of the PHP SNMP extension - "snmp2_get(): ..." - are taken here, whether or not
     * they were suppressed with @; anything else goes to the error handler there was before.
     *
     * @param  string  $kind
     * @param  string  $oid
     *
     * @return mixed
     *
     * @throws SnmpException
     */
    private function send( string $kind, string $oid ): mixed
    {
        $this->warning         = null;
        $this->previousHandler = set_error_handler( $this->handleError( ... ) );

        try {
            $result = $this->request( $kind, $oid );
        } catch( SnmpException $e ) {
            $this->failed( $this->warning );
            throw $e;
        } finally {
            restore_error_handler();
            $this->previousHandler = null;
        }

        if( $result === false ) {
            $this->failed( $this->warning );
        }

        return $result;
    }

    /**
     * The error handler while a request is sent: takes the warnings of the PHP SNMP extension,
     * and hands anything else to the handler there was before - as PHP would, which goes on with
     * its own handling where a handler returns false, and only then.
     *
     * @param  int     $no
     * @param  string  $message
     * @param  string  $file
     * @param  int     $line
     *
     * @return bool
     */
    private function handleError( int $no, string $message, string $file = '', int $line = 0 ): bool
    {
        if( str_starts_with( $message, 'snmp' ) ) {
            $this->warning = $message;
            return true;
        }

        return $this->previousHandler !== null && ( $this->previousHandler )( $no, $message, $file, $line ) !== false;
    }

    /**
     * Stop the host if a request failed because the switch did not answer it.
     *
     * @param  string|null  $warning  what the PHP SNMP extension said
     *
     * @return void
     */
    private function failed( ?string $warning ): void
    {
        if( $warning !== null && str_contains( $warning, 'No response from' ) ) {
            $this->stop( self::NO_RESPONSE );
        }
    }

    /**
     * Stop sending requests - and reading the cache, so that every later read fails, not only
     * one the cache cannot serve (see the class comment).
     *
     * @param  string  $why  `no_response` or `deadline`
     *
     * @return void
     */
    private function stop( string $why ): void
    {
        $this->aborted ??= $why;
        $this->disableCache();
    }
}
