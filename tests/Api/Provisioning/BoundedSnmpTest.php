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

namespace Tests\Api\Provisioning;

use PHPUnit\Framework\TestCase;

use OSS_SNMP\Exception as SnmpException;
use OSS_SNMP\MIBS\{
    Iface,
    LAG,
    System
};

use IXP\Support\Provisioning\BoundedSnmp;

use Tests\Api\Provisioning\Concerns\ScriptedSnmp;

/**
 * BoundedSnmp: an SNMP host which stops at the first request a switch does not answer, and
 * after its deadline - every later read fails, also one OSS_SNMP's cache could serve.
 *
 * Against ScriptedSnmp, which answers in place of the network.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class BoundedSnmpTest extends TestCase
{
    private const array SCRIPT = [
        Iface::OID_IF_INDEX         => [ 1 => 1, 2 => 2 ],
        Iface::OID_IF_DESCRIPTION   => [ 1 => 'Ethernet1', 2 => 'Ethernet2' ],
        System::OID_SYSTEM_UPTIME   => 360000,
    ];

    /**
     * The timeout and retries a host is made with are those of its requests.
     */
    public function testTimeoutAndRetries(): void
    {
        $host = new BoundedSnmp( 'phpunit.test.example.com', 'mXPOSpC52cSFg1qN', 250, 2, 0 );

        $this->assertSame( 250000, $host->getTimeout() );
        $this->assertSame( 2, $host->getRetry() );
        $this->assertNull( $host->aborted() );
    }

    /**
     * What the switch answers comes back as OSS_SNMP parses it, and is read from the cache
     * after that.
     */
    public function testAnswersAreReadAndCached(): void
    {
        $host = new ScriptedSnmp( self::SCRIPT );

        $this->assertSame( [ 1 => 1, 2 => 2 ], $host->useIface()->indexes() );
        $this->assertSame( [ 1 => 'Ethernet1', 2 => 'Ethernet2' ], $host->useIface()->descriptions() );
        $this->assertSame( 360000, $host->useSystem()->uptime() );

        $host->useIface()->indexes();
        $host->useSystem()->uptime();

        $this->assertSame( [ 'walk ' . Iface::OID_IF_INDEX, 'walk ' . Iface::OID_IF_DESCRIPTION, 'get ' . System::OID_SYSTEM_UPTIME ], $host->sent );
        $this->assertNull( $host->aborted() );
    }

    /**
     * A request the switch does not answer stops the host: nothing more is sent, a walk or a get
     * fails at once - what is in the cache as well, so that a poll which goes on without a MIB
     * cannot go on from the cache.
     */
    public function testTheFirstUnansweredRequestStopsTheHost(): void
    {
        $host = new ScriptedSnmp( [ LAG::OID_LAG_AGGREGATE_OR_INDIVIDUAL => ScriptedSnmp::TIMEOUT ] + self::SCRIPT );

        $host->useIface()->indexes();

        try {
            $host->useLAG()->isAggregatePorts();
            $this->fail( 'the walk which got no answer should have failed' );
        } catch( SnmpException ) {
        }

        $this->assertSame( BoundedSnmp::NO_RESPONSE, $host->aborted() );

        // the last one is in the cache
        foreach( [ fn() => $host->useIface()->descriptions(), fn() => $host->useSystem()->uptime(), fn() => $host->useLAG()->isAggregatePorts(),
                fn() => $host->useIface()->indexes() ] as $request ) {
            try {
                $request();
                $this->fail( 'a request after the switch stopped answering should fail' );
            } catch( SnmpException $e ) {
                $this->assertStringNotContainsString( 'mXPOSpC52cSFg1qN', $e->getMessage() );
            }
        }

        $this->assertSame( [ 'walk ' . Iface::OID_IF_INDEX, 'walk ' . LAG::OID_LAG_AGGREGATE_OR_INDIVIDUAL ], $host->sent );
    }

    /**
     * A get the switch does not answer stops the host the same.
     */
    public function testAnUnansweredGetStopsTheHost(): void
    {
        $host = new ScriptedSnmp( [ System::OID_SYSTEM_UPTIME => ScriptedSnmp::TIMEOUT ] + self::SCRIPT );

        try {
            $host->useSystem()->uptime();
            $this->fail( 'the get which got no answer should have failed' );
        } catch( SnmpException ) {
        }

        $this->assertSame( BoundedSnmp::NO_RESPONSE, $host->aborted() );

        $this->expectException( SnmpException::class );
        $host->useIface()->indexes();
    }

    /**
     * A switch which answers with an error - a MIB it does not support - has answered: the host
     * goes on, and asks again when asked again, as OSS_SNMP does.
     */
    public function testAnErrorIsAnAnswer(): void
    {
        $host = new ScriptedSnmp( self::SCRIPT );

        for( $i = 0; $i < 2; $i++ ) {
            try {
                $host->useLAG()->isAggregatePorts();
                $this->fail( 'the walk answered with an error should have failed' );
            } catch( SnmpException ) {
            }
        }

        $this->assertNull( $host->aborted() );
        $this->assertSame( [ 1 => 1, 2 => 2 ], $host->useIface()->indexes() );
        $this->assertCount( 3, $host->sent );
    }

    /**
     * Once the deadline has passed nothing more is sent, nor read from the cache; until then
     * everything is.
     */
    public function testTheDeadlineStopsTheHost(): void
    {
        $host = new ScriptedSnmp( self::SCRIPT, 30 );

        $host->useIface()->indexes();
        $this->assertNull( $host->aborted() );

        $host->elapsed = 30 * 1_000_000_000;

        try {
            $host->useIface()->descriptions();
            $this->fail( 'a request after the deadline should fail' );
        } catch( SnmpException ) {
        }

        try {
            $host->useIface()->indexes();
            $this->fail( 'what is in the cache should not be read after the deadline' );
        } catch( SnmpException ) {
        }

        $this->assertSame( BoundedSnmp::DEADLINE, $host->aborted() );
        $this->assertSame( [ 'walk ' . Iface::OID_IF_INDEX ], $host->sent );
    }

    /**
     * A deadline of 0 is none.
     */
    public function testNoDeadline(): void
    {
        $host = new ScriptedSnmp( self::SCRIPT, 0 );

        $host->elapsed = 86400 * 1_000_000_000;

        $this->assertSame( [ 1 => 1, 2 => 2 ], $host->useIface()->indexes() );
        $this->assertNull( $host->aborted() );
    }

    /**
     * Only the warnings of the SNMP extension are taken; any other goes to the error handler
     * there was before, which is back in place afterwards.
     */
    public function testOtherWarningsReachThePreviousErrorHandler(): void
    {
        $host         = new ScriptedSnmp( self::SCRIPT );
        $host->before = fn() => trigger_error( 'something else went wrong', E_USER_WARNING );

        $seen = [];
        set_error_handler( function( int $no, string $message ) use ( &$seen ): bool {
            $seen[] = $message;
            return true;
        } );

        try {
            $host->useIface()->indexes();
            trigger_error( 'after the request', E_USER_WARNING );

            try {
                $host->useLAG()->isAggregatePorts();
            } catch( SnmpException ) {
            }
        } finally {
            restore_error_handler();
        }

        $this->assertSame( [ 'something else went wrong', 'after the request', 'something else went wrong' ], $seen );
    }
}
