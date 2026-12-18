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

namespace IXP\Console\Commands\Webhooks;

use Throwable;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Log;

use IXP\Console\Commands\Command;

use IXP\Services\Webhooks\{
    Deliverer,
    Recorder
};

/**
 * Deliver due webhook events, and record the events of units of work which never finished.
 *
 * Scheduled every minute by WebhookServiceProvider. Where ixp_api.webhooks.deliver_after_response
 * lets it, the end of a unit of work which recorded events - a request, a command - attempts what
 * is due as well; every attempt it does not make happens here. The default budget keeps a run
 * inside its minute.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Console\Commands\Webhooks
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class Deliver extends Command
{
    /**
     * @var string
     */
    protected $signature = 'webhooks:deliver
                                {--endpoint= : deliver to this endpoint only}
                                {--limit=1000 : attempts per endpoint at most}
                                {--time=50 : stop starting attempts after this many seconds}';

    /**
     * @var string
     */
    protected $description = 'Deliver due outgoing webhook events (scheduled every minute)';

    /**
     * @param  Recorder   $recorder
     * @param  Deliverer  $deliverer
     *
     * @return int
     */
    public function handle( Recorder $recorder, Deliverer $deliverer ): int
    {
        if( !Recorder::enabled() ) {
            $this->info( 'Webhooks are disabled (IXP_WEBHOOKS_ENABLED).' );
            return self::SUCCESS;
        }

        try {
            $swept = $recorder->sweep();
        } catch( LockTimeoutException $e ) {
            // another process is recording events: no error, the next run sweeps again
            $swept = 0;

            Log::warning( 'Webhooks: the flush lock is busy, the events left behind by unfinished units of work '
                . 'are recorded by the next run: ' . $e->getMessage() );
        } catch( Throwable $e ) {
            // the events already recorded are delivered all the same; the next run sweeps again
            $swept = 0;

            Log::error( 'Webhooks: could not record the events left behind by unfinished units of work; '
                . 'the next run tries again: ' . Recorder::describe( $e ) );
        }

        if( $swept && $this->isVerbosityNormal() ) {
            $this->line( "Recorded {$swept} event(s) left behind by unfinished units of work." );
        }

        $stats = $deliverer->run(
            $this->option( 'endpoint' ) ?: null,
            max( 1, (int)$this->option( 'limit' ) ),
            max( 1, (int)$this->option( 'time' ) )
        );

        foreach( $stats as $endpoint => $s ) {
            if( $this->isVerbosityVerbose() || $s[ 'delivered' ] || $s[ 'retrying' ] || $s[ 'failed' ] ) {
                $this->line( sprintf( '%s: %d delivered, %d to retry, %d given up%s', $endpoint,
                    $s[ 'delivered' ], $s[ 'retrying' ], $s[ 'failed' ], $s[ 'stopped' ] ? " ({$s['stopped']})" : '' ) );
            }
        }

        return self::SUCCESS;
    }
}
