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

namespace IXP\Http\Requests\Api\V4\Provisioning\Rules;

use Closure;

use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A BGP MD5 secret the route server configuration can carry.
 *
 * The web rule for `ipv4bgpmd5secret` / `ipv6bgpmd5secret` is a string of up to 255
 * characters. The route server, route collector and AS112 templates write the secret into a
 * double-quoted string - `password "..."` - without escaping it, so a double quote, a
 * backslash or a line break in it ends the string early: the configuration of the whole VLAN
 * fails to parse, or carries whatever followed. And the kernel takes a TCP MD5 key of at most
 * 80 bytes (TCP_MD5SIG_MAXKEYLEN), so a longer secret is a session which never comes up.
 *
 * Accepted: 1 to 80 printable ASCII characters other than space, `"` and `\`. Added to the web
 * rule, never in place of it, wherever this API takes a secret (StoreVlanInterface,
 * StoreConnection). A value which is not a string is left to the web rule's `string`.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Http\Requests\Api\V4\Provisioning\Rules
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class BgpMd5Secret implements ValidationRule
{
    /**
     * What a secret may consist of.
     */
    public const string PATTERN = '/\A[\x21\x23-\x5b\x5d-\x7e]{1,80}\z/';

    /**
     * The web rule with this one added, as an array of rules.
     *
     * @param  string|array  $web
     *
     * @return array<int,mixed>
     */
    public static function appendTo( string|array $web ): array
    {
        return array_merge( is_array( $web ) ? $web : explode( '|', $web ), [ new self ] );
    }

    /**
     * Run the validation rule.
     *
     * @param  string   $attribute
     * @param  mixed    $value
     * @param  Closure  $fail
     *
     * @return void
     */
    #[\Override]
    public function validate( string $attribute, mixed $value, Closure $fail ): void
    {
        if( is_string( $value ) && !preg_match( self::PATTERN, $value ) ) {
            $fail( 'The :attribute must be 1 to 80 printable ASCII characters without spaces, double quotes or '
                . 'backslashes: the route server configuration quotes it, and a TCP MD5 key has at most 80 bytes.' );
        }
    }
}
