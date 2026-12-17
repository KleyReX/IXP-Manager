<?php

declare(strict_types=1);

namespace Tests\Api\Provisioning;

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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use IXP\Support\Provisioning\StorableText;

/**
 * Which characters a column of a character set can store - without a database. What the
 * database itself does is tested in UnstorableTextTest.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class StorableTextTest extends TestCase
{
    /**
     * The characters of Windows-1252's 0x80 to 0x9F, and the five C1 controls MySQL's latin1 maps to
     * the bytes Windows-1252 leaves undefined.
     */
    public const string LATIN1_BEYOND_ISO_8859_1 = "€‚ƒ„…†‡ˆ‰Š‹ŒŽ‘’“”•–—˜™š›œžŸ\u{81}\u{8D}\u{8F}\u{90}\u{9D}";

    /**
     * @return array<string,array{0: string, 1: string, 2: array<int,int>|null}>
     */
    public static function texts(): array
    {
        $iso = implode( '', array_map( fn( int $cp ): string => mb_chr( $cp, 'UTF-8' ), range( 0xA0, 0xFF ) ) );

        return [
            'utf8mb4 stores an emoji'                       => [ "Launched 🚀", 'utf8mb4', [] ],
            'utf8mb3 stores the Basic Multilingual Plane'   => [ "Łódź Москва 東京 \u{FFFD}\u{FFFF}", 'utf8mb3', [] ],
            'utf8mb3 refuses an emoji, each once'           => [ "🚀 and 🛰 and 🚀", 'utf8mb3', [ 0x1F680, 0x1F6F0 ] ],
            'utf8mb3 refuses an ideograph of extension B'   => [ "\u{20BB7}野家", 'utf8mb3', [ 0x20BB7 ] ],
            'utf8mb3 refuses a mathematical digit'          => [ "+49 \u{1D7CF}23", 'utf8mb3', [ 0x1D7CF ] ],
            'utf8 is utf8mb3'                               => [ "🚀", 'utf8', [ 0x1F680 ] ],
            'the name of a character set is not cased'      => [ "🚀", 'UTF8MB3', [ 0x1F680 ] ],
            'latin1 stores ISO 8859-1'                      => [ "Müller {$iso}", 'latin1', [] ],
            'latin1 stores the rest of Windows-1252'        => [ self::LATIN1_BEYOND_ISO_8859_1, 'latin1', [] ],
            'latin1 refuses other C1 controls'              => [ "\u{80}\u{99}\u{9F}", 'latin1', [ 0x80, 0x99, 0x9F ] ],
            'latin1 refuses what is outside Windows-1252'   => [ "Łódź Москва", 'latin1', [ 0x141, 0x17A, 0x41C, 0x43E, 0x441, 0x43A, 0x432, 0x430 ] ],
            'latin1 refuses an emoji'                       => [ "🚀", 'latin1', [ 0x1F680 ] ],
            'ascii stores US-ASCII only'                    => [ "a-z 0-9 ~ é", 'ascii', [ 0xE9 ] ],
            'utf8mb4 refuses what is not UTF-8'             => [ "M\xFCller", 'utf8mb4', [ StorableText::INVALID_UTF8 ] ],
            'latin1 refuses what is not UTF-8 as well'      => [ "M\xFCller", 'latin1', [ StorableText::INVALID_UTF8 ] ],
            'an unknown character set is not checked'       => [ "🚀", 'koi8r', null ],
            'nor is one which is unknown, for invalid text' => [ "M\xFCller", 'big5', null ],
        ];
    }

    /**
     * @param  string               $text
     * @param  string               $charset
     * @param  array<int,int>|null  $refused
     */
    #[DataProvider( 'texts' )]
    public function testWhatAColumnCannotStore( string $text, string $charset, ?array $refused ): void
    {
        $this->assertSame( $refused, StorableText::refused( $text, $charset ) );
    }

    public function testTheLabels(): void
    {
        $this->assertSame( 'U+1F680', StorableText::label( 0x1F680 ) );
        $this->assertSame( 'U+0141', StorableText::label( 0x141 ) );
        $this->assertSame( 'U+0081', StorableText::label( 0x81 ) );
        $this->assertSame( 'invalid UTF-8', StorableText::label( StorableText::INVALID_UTF8 ) );
    }

    public function testTheThreeByteSets(): void
    {
        $this->assertTrue( StorableText::isThreeByteUtf8( 'utf8mb3' ) );
        $this->assertTrue( StorableText::isThreeByteUtf8( 'utf8' ) );
        $this->assertFalse( StorableText::isThreeByteUtf8( 'utf8mb4' ) );
        $this->assertFalse( StorableText::isThreeByteUtf8( 'latin1' ) );
    }
}
