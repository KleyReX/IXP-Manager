<?php

declare(strict_types=1);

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

/**
 * Which characters a text column can store, by the column's character set.
 *
 * The database connection speaks utf8mb4, and the server converts what is written into the
 * character set of the column. Most tables of IXP Manager date from the v5 schema, which
 * creates them in `utf8`: utf8mb3 on MySQL, and on MariaDB where `UTF8_IS_UTF8MB3` is in
 * `old_mode` (its default from 10.6 to 11.x). Two of them, company_billing_detail and
 * company_registration_detail, are latin1. A character such a column cannot hold is refused by
 * MySQL 8 - error 3988 - and replaced with `?` by MariaDB outside strict mode, with a warning
 * nobody reads.
 *
 *   - utf8mb4: every character.
 *   - utf8mb3, which MySQL before 8.0.30 and MariaDB before 10.6 call `utf8`: the Basic
 *     Multilingual Plane, U+0000 to U+FFFF - no emoji, no CJK ideographs of extension B, no
 *     mathematical alphanumerics.
 *   - latin1: MySQL's latin1, which is Windows-1252 with the five bytes it leaves undefined
 *     (0x81, 0x8D, 0x8F, 0x90 and 0x9D) mapped to the C1 controls of the same number. Not
 *     ISO 8859-1: the euro sign is in it, most C1 controls are not.
 *   - ascii: U+0000 to U+007F.
 *
 * Text which is not valid UTF-8 is refused for each of them. Any other character set is not
 * known here, and its text not checked.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class StorableText
{
    /**
     * Stands, among the code points refused(), for text which is not valid UTF-8.
     */
    public const int INVALID_UTF8 = -1;

    /**
     * What MySQL's latin1 holds besides U+0000 to U+007F and U+00A0 to U+00FF, for a character
     * class: the Windows-1252 characters of the bytes 0x80 to 0x9F, and the five C1 controls
     * it maps to themselves.
     */
    private const string LATIN1_BEYOND_ISO_8859_1 =
          '\x{20AC}\x{201A}\x{0192}\x{201E}\x{2026}\x{2020}\x{2021}\x{02C6}\x{2030}\x{0160}\x{2039}\x{0152}\x{017D}'
        . '\x{2018}\x{2019}\x{201C}\x{201D}\x{2022}\x{2013}\x{2014}\x{02DC}\x{2122}\x{0161}\x{203A}\x{0153}\x{017E}'
        . '\x{0178}\x{0081}\x{008D}\x{008F}\x{0090}\x{009D}';

    /**
     * A pattern which matches each character a character set cannot hold - null for one which
     * holds every character.
     */
    private const array UNSTORABLE = [
        'utf8mb4' => null,
        'utf8mb3' => '/[\x{10000}-\x{10FFFF}]/u',
        'utf8'    => '/[\x{10000}-\x{10FFFF}]/u',
        'latin1'  => '/[^\x{00}-\x{7F}\x{A0}-\x{FF}' . self::LATIN1_BEYOND_ISO_8859_1 . ']/u',
        'ascii'   => '/[^\x{00}-\x{7F}]/u',
    ];

    /**
     * Whether this class knows which characters a character set holds.
     *
     * @param  string  $charset  as information_schema names it - `utf8mb3`, `latin1`, ...
     *
     * @return bool
     */
    public static function knows( string $charset ): bool
    {
        return array_key_exists( strtolower( $charset ), self::UNSTORABLE );
    }

    /**
     * The characters of a text which a column of the given character set cannot store, as code
     * points in the order they first occur, each once.
     *
     * @param  string  $value
     * @param  string  $charset  as information_schema names it
     *
     * @return array<int,int>|null  empty if the column stores the text as it is; [INVALID_UTF8]
     *                              for text which is not valid UTF-8; null for a character set
     *                              this class does not know
     */
    public static function refused( string $value, string $charset ): ?array
    {
        if( !self::knows( $charset ) ) {
            return null;
        }

        if( !mb_check_encoding( $value, 'UTF-8' ) ) {
            return [ self::INVALID_UTF8 ];
        }

        $pattern = self::UNSTORABLE[ strtolower( $charset ) ];

        if( $pattern === null || !preg_match_all( $pattern, $value, $matches ) ) {
            return [];
        }

        return array_values( array_unique( array_map( fn( string $char ): int => (int)mb_ord( $char, 'UTF-8' ), $matches[ 0 ] ) ) );
    }

    /**
     * A code point refused() returned, as a caller reads it: `U+1F680`, or `invalid UTF-8`.
     *
     * @param  int  $codePoint
     *
     * @return string
     */
    public static function label( int $codePoint ): string
    {
        return $codePoint === self::INVALID_UTF8 ? 'invalid UTF-8' : sprintf( 'U+%04X', $codePoint );
    }

    /**
     * Whether a column of the given character set holds no character outside the Basic
     * Multilingual Plane - one of the three-byte `utf8` sets.
     *
     * @param  string  $charset
     *
     * @return bool
     */
    public static function isThreeByteUtf8( string $charset ): bool
    {
        return in_array( strtolower( $charset ), [ 'utf8mb3', 'utf8' ], true );
    }
}
