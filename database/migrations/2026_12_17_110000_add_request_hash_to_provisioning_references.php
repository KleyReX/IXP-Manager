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

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records which order a reference of the provisioning API was given for.
 *
 * Without it a repeated reference would be answered with whatever its first call created,
 * whatever the repeat asked for - an ordering system which reused an order number for another
 * order would be told the other order's member was its own. `request_hash` is the fingerprint of
 * the request which recorded the reference (ProvisioningReference::fingerprint()), so that a
 * repeat can be told apart from a different order under the same reference.
 *
 * Nullable: a row without a fingerprint - one recorded before this migration - is compared by
 * user only (ProvisioningReference::replay()).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table( 'provisioning_references', function( Blueprint $table ) {
            $table->char( 'request_hash', 64 )->nullable()->after( 'model_id' );
        } );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table( 'provisioning_references', function( Blueprint $table ) {
            $table->dropColumn( 'request_hash' );
        } );
    }
};
