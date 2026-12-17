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

use Illuminate\Support\Facades\Log;

/**
 * How a new member treats an AS number which another member holds already.
 *
 * IXP Manager does not require an AS number to be unique - neither the schema nor the web form
 * does - and there are legitimate duplicates: a member which left and came back as a new record,
 * or one network connected both directly and through a reseller. Every duplicate costs something
 * all the same: the route server configuration builds one import filter per AS number, the
 * peering matrix is keyed by it, and the PeeringDB login has to pick one member for it. So the
 * caller, or the installation, chooses:
 *
 *   allow          no check - what IXP Manager has always done, and the default
 *   allow_if_left  refused while another member with the AS number has not left
 *   refuse         refused while any other member has the AS number, one which has left included
 *
 * "Left" is Customer::scopeNotDeleted()'s definition, the one which decides who may log in: a
 * leave date of today or earlier. Neither the status nor a leave date in the future counts.
 *
 * The request's `duplicate_asn` wins over ixp_api.provisioning.duplicate_asn, in both directions:
 * after a refusal somebody has to be able to decide that the second member is wanted.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
enum DuplicateAsn: string
{
    case Allow       = 'allow';
    case AllowIfLeft = 'allow_if_left';
    case Refuse      = 'refuse';

    /**
     * The validation rule for `duplicate_asn`.
     *
     * @return string
     */
    public static function rule(): string
    {
        return 'nullable|string|in:' . implode( ',', array_column( self::cases(), 'value' ) );
    }

    /**
     * The rule in force: the request's `duplicate_asn`, or else the configured one.
     *
     * @param  mixed  $requested  the validated `duplicate_asn`, null when it was not sent
     *
     * @return self
     */
    public static function resolve( mixed $requested ): self
    {
        return ( is_string( $requested ) ? self::tryFrom( $requested ) : null ) ?? self::configured();
    }

    /**
     * ixp_api.provisioning.duplicate_asn, read only when a rule is needed.
     *
     * Not set, or empty, it is `allow`. Case and surrounding whitespace do not matter. A value
     * which is none of the three - a typo such as "refuze", or "allow-if-left" - is read as
     * `refuse` and logged as an error each time: the setting exists to keep duplicates out, so
     * a mistake in it must not let them in, and refusing only what a duplicate would be keeps
     * every other order working. A caller can still send `duplicate_asn` itself.
     *
     * @return self
     */
    public static function configured(): self
    {
        return self::fromSetting( config( 'ixp_api.provisioning.duplicate_asn' ) );
    }

    /**
     * The rule a value of the setting stands for - whatever was put there: env() turns "null"
     * into null and "false" into false.
     *
     * @param  mixed  $value
     *
     * @return self
     */
    private static function fromSetting( mixed $value ): self
    {
        if( $value === null || ( is_string( $value ) && trim( $value ) === '' ) ) {
            return self::Allow;
        }

        if( is_string( $value ) && ( $rule = self::tryFrom( strtolower( trim( $value ) ) ) ) ) {
            return $rule;
        }

        Log::error( 'Provisioning API: ixp_api.provisioning.duplicate_asn (IXP_API_PROVISIONING_DUPLICATE_ASN) is '
            . json_encode( $value ) . ', which is none of ' . implode( ', ', array_column( self::cases(), 'value' ) )
            . '. It is read as ' . self::Refuse->value . ' until it is corrected.' );

        return self::Refuse;
    }
}
