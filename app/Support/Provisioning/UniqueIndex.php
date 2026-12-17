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

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Schema;

/**
 * Which unique index a unique constraint violation came from.
 *
 * MySQL and MariaDB name the index in the message - `for key 'cust.UNIQ_997B25A64082763'` from
 * MySQL 8, without the table from MariaDB - but not its columns. The index is looked up by table
 * and columns in the schema rather than by a name spelt out here, so that the answer is right
 * whatever an installation's schema calls it.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class UniqueIndex
{
    /**
     * Whether the violation was raised by the unique index over exactly these columns of this
     * table.
     *
     * @param  UniqueConstraintViolationException  $e
     * @param  string                              $table
     * @param  array<int,string>                   $columns  in the order of the index
     *
     * @return bool
     */
    public static function violated( UniqueConstraintViolationException $e, string $table, array $columns ): bool
    {
        // the driver's own message where there is one: the exception's adds the SQL and its values
        $message = is_string( $e->errorInfo[ 2 ] ?? null ) ? $e->errorInfo[ 2 ] : $e->getMessage();

        // the last "for key": the duplicate value comes first, and can be any text a caller sent
        if( !preg_match( "/^.* for key '(?:([^'.]+)\\.)?([^'.]+)'/s", $message, $m ) ) {
            return false;
        }

        if( $m[ 1 ] !== '' && strcasecmp( $m[ 1 ], $table ) !== 0 ) {
            return false;
        }

        foreach( Schema::getIndexes( $table ) as $index ) {
            if( $index[ 'unique' ] && strcasecmp( $index[ 'name' ], $m[ 2 ] ) === 0 ) {
                return $index[ 'columns' ] === $columns;
            }
        }

        return false;
    }
}
