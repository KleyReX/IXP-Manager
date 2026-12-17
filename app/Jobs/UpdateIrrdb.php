<?php

/*
 * Copyright (C) 2009 - 2026 Internet Neutral Exchange Association Company Limited By Guarantee.
 * All Rights Reserved.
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

namespace IXP\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\{
    Cache,
    Log
};

use IXP\Contracts\IrrQuerier;
use IXP\Exceptions\ConfigurationException;
use Illuminate\Queue\{
    SerializesModels,
    InteractsWithQueue
};

use IXP\Exceptions\GeneralException;

use IXP\Models\{
    Customer as CustomerModel
};

use IXP\Tasks\Irrdb\{
    UpdateAsnDb,
    UpdateDb,
    UpdatePrefixDb
};

/**
 * UpdateIrrdb
 *
 * @author     Yann Robin <yann@islandbridgenetworks.ie>
 * @author     Barry O'Donovan <barry@islandbridgenetworks.ie>
 * @author     Thomas Kerin <thomas@islandbridgenetworks.ie>
 * @category   Jobs
 * @copyright  Copyright (C) 2009 - 2026 Internet Neutral Exchange Association Company Limited By Guarantee
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class UpdateIrrdb extends Job implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Create a new job instance.
     *
     * @param CustomerModel     $customer
     * @param string            $type
     * @param int               $protocol
     *
     * @return void
     */
    public function __construct( public readonly CustomerModel $customer, public readonly string $type, public readonly int $protocol )
    {}

    /**
     * Execute the job.
     *
     * @return void
     *
     * @throws GeneralException
     * @throws ConfigurationException
     */
    public function handle(IrrQuerier $irrdb): void
    {
        if( !app_env_is('testing') && !$this->havePersistentCache() ) {
            throw new GeneralException('A persistent cache is required to fetch filtered prefixes' );
        }

        $lock = UpdateDb::lockFor( $this->customer, $this->type );

        if( $lock !== null && !$lock->get() ) {
            // another update of this customer's data (e.g. the scheduled irrdb:update-* command) is running
            Log::info( "IRRDB {$this->type} update for {$this->customer->name}/AS{$this->customer->autsys} skipped as another update of it is running" );
            Cache::put( 'updating-irrdb-' . $this->type . '-' . $this->protocol . '-' . $this->customer->id, false, 3600 );
            return;
        }

        Cache::put( 'updating-irrdb-' . $this->type . '-' . $this->protocol . '-' . $this->customer->id, true, 3600 );

        try {
            $updater = $this->type === "asn" ? new UpdateAsnDb( $irrdb, $this->customer ) : new UpdatePrefixDb( $irrdb, $this->customer );

            $result = $updater->update();
            $result[ "found_at" ] = now();

            Cache::put( 'updated-irrdb-'  . $this->type . '-' . $this->protocol . '-' . $this->customer->id, $result , 900 );
        } finally {
            Cache::put( 'updating-irrdb-' . $this->type . '-' . $this->protocol . '-' . $this->customer->id, false, 3600 );
            $lock?->release();
        }
    }
}