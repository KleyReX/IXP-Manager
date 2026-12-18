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

namespace IXP\Providers;

use Throwable;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Queue\Events\{
    JobExceptionOccurred,
    JobFailed,
    JobProcessed,
    JobProcessing
};
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

use IXP\Services\Webhooks\{
    Deliverer,
    MassDeleteWatcher,
    Recorder,
    ResourceMap,
    WebhookObserver
};

/**
 * WebhookServiceProvider
 *
 * Wires up the outgoing webhooks, so that the models, the console kernel and the rest of IXP
 * Manager's own code need no change for them - besides their settings in config/ixp_api.php,
 * only the registration of this provider in config/app.php is added:
 *
 *   - WebhookObserver on every model in ResourceMap, and MassDeleteWatcher on the default
 *     database connection, to record changes - whatever makes them;
 *   - listeners which tell the Recorder what the current unit of work is: an HTTP request
 *     (RouteMatched), an artisan command (CommandStarting), a job on a real queue
 *     (JobProcessing ... JobProcessed). Jobs on the `sync` queue run inside the request or
 *     command which dispatched them and belong to it;
 *   - the end of the unit of work - a terminating callback, after the response has been sent -
 *     which turns the recorded changes into events and, where
 *     ixp_api.webhooks.deliver_after_response lets it, attempts what is due;
 *   - webhooks:deliver every minute, which makes every attempt the end of a unit of work does
 *     not, and webhooks:prune daily, added to the scheduler from here rather than in
 *     app/Console/Kernel.php.
 *
 * Everything is registered whether webhooks are on or not, and checks the switch when it fires:
 * that costs a config lookup per model event, and lets tests switch webhooks on per test.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Providers
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class WebhookServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     *
     * @return void
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton( Recorder::class );
        $this->app->singleton( Deliverer::class );
        $this->app->singleton( MassDeleteWatcher::class );
    }

    /**
     * Bootstrap services.
     *
     * @return void
     */
    public function boot(): void
    {
        foreach( ResourceMap::models() as $model ) {
            $model::observe( WebhookObserver::class );
        }

        try {
            $this->app[ 'db' ]->connection()->beforeExecuting(
                fn( string $query, array $bindings ) => $this->app->make( MassDeleteWatcher::class )->inspect( $query, $bindings )
            );
        } catch( Throwable $e ) {
            Log::error( 'Webhooks: could not watch the database connection for mass deletes: ' . $e->getMessage() );
        }

        $this->listen();

        // after the response has been sent, or after the command has run:
        $this->app->terminating( fn() => $this->app->make( Recorder::class )->finish() );

        $this->callAfterResolving( Schedule::class, function( Schedule $schedule ) {
            $schedule->command( 'webhooks:deliver' )
                ->everyMinute()
                ->withoutOverlapping( 10 )
                ->runInBackground()
                ->when( fn() => Recorder::enabled() );

            $schedule->command( 'webhooks:prune' )
                ->dailyAt( '04:21' )
                ->withoutOverlapping();
        } );
    }

    /**
     * Tell the recorder where units of work begin and end.
     *
     * @return void
     */
    private function listen(): void
    {
        $events = $this->app[ 'events' ];

        $events->listen( RouteMatched::class, function( RouteMatched $e ) {
            $this->app->make( Recorder::class )->beginRequest( $e->request, $e->route );
        } );

        $events->listen( CommandStarting::class, function( CommandStarting $e ) {
            $this->app->make( Recorder::class )->beginCommand( $e->command );
        } );

        $events->listen( JobProcessing::class, function( JobProcessing $e ) {
            if( $e->connectionName !== 'sync' ) {
                $this->app->make( Recorder::class )->beginJob( $e->job->resolveName() );
            }
        } );

        $events->listen( [ JobProcessed::class, JobExceptionOccurred::class, JobFailed::class ], function( $e ) {
            if( $e->connectionName !== 'sync' ) {
                $this->app->make( Recorder::class )->finish();
            }
        } );
    }
}
