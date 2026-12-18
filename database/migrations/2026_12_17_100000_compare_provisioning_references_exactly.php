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
 * Compares the references of the provisioning API byte for byte.
 *
 * The table's migration gives the column the collation of the connection, utf8mb4_unicode_ci,
 * under which `ORD-a17` and `ORD-A17`, or `order-ä1` and `order-a1`, are the same value - for the
 * lookup and for the unique index alike - and an ordering system whose identifiers tell them
 * apart would have its second order answered with the member of the first. A reference is the
 * caller's opaque identifier, so it is compared exactly.
 *
 * References which are distinct under the old collation are distinct under the new one, so up()
 * cannot fail on existing rows. down() can: it fails on the unique index once two references
 * differ only in case or accents.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table( 'provisioning_references', function( Blueprint $table ) {
            $table->string( 'reference', 191 )->charset( 'utf8mb4' )->collation( 'utf8mb4_bin' )->change();
        } );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table( 'provisioning_references', function( Blueprint $table ) {
            $table->string( 'reference', 191 )->charset( 'utf8mb4' )->collation( 'utf8mb4_unicode_ci' )->change();
        } );
    }
};
