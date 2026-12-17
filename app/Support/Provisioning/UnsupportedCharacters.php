<?php

namespace IXP\Support\Provisioning;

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

use Throwable;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;

/**
 * The refusal of text which the database cannot store: `422` with `reason:
 * unsupported_characters`.
 *
 * Most text columns of IXP Manager's schema are utf8mb3 or latin1 (see StorableText). Sent an
 * emoji for one, MySQL 8 refuses the statement - error 3988, whatever the sql_mode, because
 * the native prepared statements convert the parameter to the column's character set - and
 * the API answered `500`; a caller retrying on 5xx sent it again, and again. MariaDB outside
 * strict mode stores `?` instead, silently: the API answered `201` for something it had not
 * stored.
 *
 Each text field of a write request is checked before validation (inErrors(), called by
 * RefusesUnstorableText) against the character sets of the columns it is written to
 * (ColumnCharsets). Every such field is named, with the characters and the columns, nothing has
 * been looked up, locked or written, and MySQL and MariaDB answer alike. matches() tells a
 * refusal of the database for such text from other errors.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class UnsupportedCharacters
{
    /**
     * `reason` of the refusal.
     */
    public const string REASON = 'unsupported_characters';

    /**
     * The driver's error codes of a string the column cannot store:
     *
     *   - 3988 `Conversion from collation ... into ... impossible for parameter` (MySQL 8.0.22
     *     and later, SQLSTATE HY000): a parameter of a prepared statement;
     *   - 1366 `Incorrect string value` (SQLSTATE HY000 on MySQL, 22007 on MariaDB): a value
     *     converted when it is stored, in strict mode;
     *   - 1300 `Invalid utf8mb4 character string`: bytes which are not UTF-8;
     *   - 3854 `Cannot convert string ... from ... to ...`: a conversion within an expression.
     *
     * Compared by the driver's code: the SQLSTATE of each differs between MySQL and MariaDB.
     */
    private const array ERRORS = [ 3988, 1366, 1300, 3854 ];

    /**
     * How many characters a message lists for a field.
     */
    private const int LISTED = 10;

    /**
     * The fields of a request whose text a column it is written to cannot store, each with
     * its message: field => message.
     *
     * Only text is checked: a field which is not a string - a number, a boolean, a list - is
     * not. Neither is a column whose character set is not known (ColumnCharsets,
     * StorableText::knows()).
     *
     * @param  array<array-key,mixed>             $input     the request's input, sections
     *                                                       nested as sent
     * @param  array<string,array<int,string>>    $storedIn  field, in dot notation for a
     *                                                       section => `table.column` it is
     *                                                       written to or compared with
     * @param  ColumnCharsets                     $charsets
     *
     * @return array<string,string>
     */
    public static function inErrors( array $input, array $storedIn, ColumnCharsets $charsets ): array
    {
        $errors = [];

        foreach( $storedIn as $field => $columns ) {
            $value = Arr::get( $input, $field );

            if( !is_string( $value ) || $value === '' ) {
                continue;
            }

            $refused = [];

            foreach( $columns as $column ) {
                $charset = $charsets->of( $column );
                $chars   = $charset === null ? null : StorableText::refused( $value, $charset );

                if( $chars ) {
                    $refused[ $column ] = [ 'charset' => (string)$charset, 'chars' => $chars ];
                }
            }

            if( $refused ) {
                $errors[ $field ] = self::message( $field, $refused );
            }
        }

        return $errors;
    }

    /**
     * The refusal: Laravel's 422 body with the `reason`, and a message which names the fields.
     *
     * @param  array<string,string>  $errors     field => message
     * @param  string                $unchanged  what the request did not do - "Nothing was
     *                                           created.", "Nothing was changed."
     *
     * @return JsonResponse
     */
    public static function response( array $errors, string $unchanged ): JsonResponse
    {
        return response()->json( [
            'message' => "The database of this installation cannot store characters sent in "
                . implode( ', ', array_keys( $errors ) ) . ". {$unchanged}",
            'reason'  => self::REASON,
            'errors'  => array_map( fn( string $message ): array => [ $message ], $errors ),
        ], 422 );
    }

    /**
     * Whether the database refused a statement for a string one of its columns cannot store.
     *
     * 1366 is also the code of an integer, decimal or date value the column cannot take; only
     * its `Incorrect string value` counts.
     *
     * @param  Throwable  $e
     *
     * @return bool
     */
    public static function matches( Throwable $e ): bool
    {
        if( !$e instanceof QueryException || !is_array( $e->errorInfo ) ) {
            return false;
        }

        $code = (int)( $e->errorInfo[ 1 ] ?? 0 );

        if( !in_array( $code, self::ERRORS, true ) ) {
            return false;
        }

        return $code !== 1366 || str_contains( (string)( $e->errorInfo[ 2 ] ?? $e->getMessage() ), 'Incorrect string value' );
    }

    /**
     * The message for a field: per column which cannot store it, the characters - code points,
     * not the text, which may be anything.
     *
     * @param  string                                                     $field
     * @param  array<string,array{charset: string, chars: array<int,int>}>  $refused  by `table.column`,
     *                                                                              see StorableText::refused()
     *
     * @return string
     */
    private static function message( string $field, array $refused ): string
    {
        $chars = array_merge( ...array_column( $refused, 'chars' ) );

        if( !array_diff( $chars, [ StorableText::INVALID_UTF8 ] ) ) {
            return "The {$field} is not valid UTF-8.";
        }

        $where = [];

        foreach( $refused as $column => $refusal ) {
            $listed = array_map( [ StorableText::class, 'label' ], array_slice( $refusal[ 'chars' ], 0, self::LISTED ) );
            $more   = count( $refusal[ 'chars' ] ) - self::LISTED;

            $where[] = "in {$column} ({$refusal[ 'charset' ]}): " . implode( ', ', $listed ) . ( $more > 0 ? " and {$more} more" : '' );
        }

        $message  = "The {$field} contains characters the database cannot store " . implode( '; ', $where ) . '.';
        $charsets = array_column( $refused, 'charset' );

        if( array_filter( $charsets, [ StorableText::class, 'isThreeByteUtf8' ] ) ) {
            $message .= ' Characters outside the Basic Multilingual Plane, such as emoji, are not supported by this installation.';
        }

        if( in_array( 'latin1', $charsets, true ) ) {
            $message .= ' A latin1 column holds the characters of Windows-1252 only.';
        }

        return $message;
    }
}
