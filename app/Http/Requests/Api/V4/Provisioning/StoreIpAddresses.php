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

namespace IXP\Http\Requests\Api\V4\Provisioning;


use Auth;
use Closure;

use Illuminate\Validation\Validator;

use IXP\Http\Requests\IpAddress\Store;

use IXP\Models\User;

use IXP\Support\Provisioning\AddressNetwork;

/**
 * Provisioning API - StoreIpAddresses request
 *
 * The body of POST vlan/{vlan}/address: `network`, `decimal`, `overflow`, `skip` and `dry_run`.
 *
 * Extends the web form's request (IpAddress\Store) and inherits its rules, less `vlan`, which
 * comes from the route here. Its after-hook is not run but replaced by a rule on `network`
 * which checks the same - an address or `address/length`, IPv4 /24 to /32, IPv6 /120 to /128,
 * starting at the first address of the network - without three faults which only show to a
 * caller that is not a browser:
 *
 *   - a prefix length the hook cannot read (`10.0.0.0/33`, `10.0.0.0/x`) reaches IPTools, which
 *     throws: a 500 instead of a validation error;
 *   - it compares the first address of the network with the text as typed, so it refuses
 *     `2001:DB8::/120` and `2001:0db8::/120` - valid notations of a network which does start
 *     at its first address;
 *   - its messages carry HTML.
 *
 * The bounds are the web form's, as constants: a pool holds every address of a network as a
 * row of its own, and a larger network is added in parts there too.
 *
 * `dry_run` is the one field the web form does not have (delta()). A key this endpoint does
 * not know is refused rather than ignored, as on POST member/{cust}/offboard: a misspelt
 * `dry_run` would otherwise turn the preview the caller asked for into the real request, and
 * `vlan` in the body would look as if it chose the VLAN.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Http\Requests\Api\V4\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class StoreIpAddresses extends Store
{
    /**
     * The shortest IPv4 prefix length the web form accepts.
     */
    public const int IPV4_MIN_LENGTH = 24;

    /**
     * The shortest IPv6 prefix length the web form accepts.
     */
    public const int IPV6_MIN_LENGTH = 120;

    /**
     * The flags which accept "true" and "false" as strings (prepareForValidation()).
     */
    private const array FLAGS = [ 'decimal', 'skip', 'overflow', 'dry_run' ];

    /**
     * The route group already insists on a superuser key; this is the second lock, null-safe
     * where the web form's is not.
     *
     * @return bool
     */
    #[\Override]
    public function authorize(): bool
    {
        /** @var User|null $us */
        $us = Auth::user();

        return $us !== null && $us->isSuperUser();
    }

    /**
     * Rules added on top of the web form's.
     *
     * @return array<string,string>
     */
    public static function delta(): array
    {
        return [
            'dry_run'   => 'boolean',
        ];
    }

    /**
     * The web form's rules less `vlan`, `network` with the check of its after-hook, and the
     * delta.
     *
     * @return array<string,mixed>
     *
     * @psalm-suppress LessSpecificImplementedReturnType
     *      The parent's return type is an inferred array shape. Dropping `vlan` and merging
     *      the delta changes it by construction, so a narrower annotation here is not possible.
     */
    #[\Override]
    public function rules(): array
    {
        $rules = parent::rules();

        unset( $rules[ 'vlan' ] );

        $rules[ 'network' ] = [ 'bail', ...explode( '|', $rules[ 'network' ] ), self::networkRule() ];

        return array_merge( $rules, self::delta() );
    }

    /**
     * What the web form's after-hook checks of `network`, answered as a validation error
     * whatever the value.
     *
     * @return Closure(string, mixed, Closure): void
     */
    public static function networkRule(): Closure
    {
        return function( string $attribute, mixed $value, Closure $fail ): void {
            $network = AddressNetwork::parse( $value );

            if( is_string( $network ) ) {
                $fail( $network );
                return;
            }

            [ $min, $max ] = $network[ 'protocol' ] === 4 ? [ self::IPV4_MIN_LENGTH, 32 ] : [ self::IPV6_MIN_LENGTH, 128 ];

            if( $network[ 'length' ] < $min ) {
                $fail( "An IPv{$network['protocol']} network added to a pool must be /{$min} to /{$max}, as in the web UI: "
                    . 'the pool holds each of its addresses as a row. Add a larger network in parts.' );
            }
        };
    }

    /**
     * Refuse keys this endpoint does not know. The web form's after-hook is replaced, not run:
     * see the class docblock.
     *
     * @param  Validator  $validator
     *
     * @return void
     */
    #[\Override]
    public function withValidator( Validator $validator ): void
    {
        $validator->after( function( Validator $validator ) {
            $known = array_keys( $this->rules() );

            foreach( array_diff( array_keys( $this->all() ), $known ) as $unknown ) {
                $validator->errors()->add( (string)$unknown, "Unknown parameter '{$unknown}'. This endpoint accepts: "
                    . implode( ', ', $known ) . '. Nothing was changed.' );
            }
        } );
    }

    /**
     * Accept `true` and `false` as strings for the flags, as OffboardMember does for `dry_run`.
     *
     * Laravel's `boolean` rule takes true/false and 1/0 but not the strings "true" and "false",
     * which a form-encoded body can only carry as strings. Anything else that is not a boolean
     * stays as it is and fails validation - it is never read as false. That includes an empty
     * string: it becomes null, which the rules refuse.
     *
     * @return void
     */
    #[\Override]
    protected function prepareForValidation(): void
    {
        foreach( self::FLAGS as $flag ) {
            $value = $this->input( $flag );

            if( !is_string( $value ) ) {
                continue;
            }

            if( trim( $value ) === '' ) {
                $this->merge( [ $flag => null ] );
            } else if( ( $bool = filter_var( $value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ) ) !== null ) {
                $this->merge( [ $flag => $bool ] );
            }
        }
    }

    /**
     * The network, validated.
     *
     * @return array{protocol:int,first:string,last:string,length:int}
     */
    public function network(): array
    {
        $network = AddressNetwork::parse( $this->input( 'network' ) );

        assert( is_array( $network ) );

        return $network;
    }
}
