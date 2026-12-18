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

use DateTime;

use Illuminate\Validation\Validator;

use IXP\Http\Requests\Api\V4\Provisioning\Concerns\{
    RefusesUnstorableText,
    StripsInputKeys
};
use IXP\Http\Requests\Customer\Store;
use IXP\Models\Customer;

use IXP\Support\Provisioning\DuplicateAsn;

/**
 * Provisioning API - StoreCustomer request
 *
 * Extends the web form request so that the API and the web UI validate against the same
 * rules. Anything this class adds lives in DELTA, which RulesParityTest uses to assert that
 * nothing else has diverged: if a web rule the API inherits changes, that test fails and the
 * difference is dealt with deliberately rather than discovered in production.
 *
 * The delta itself covers fillable attributes the web request does not validate. Three of
 * them are worth naming, because they are easy to mistake for typos here rather than there:
 * the columns are `dateleave`, `MD5Support` and `isReseller`. The web rules refer to
 * `dateleft` and `md5support`, which match nothing, and have no rule for `isReseller` at all,
 * so on the web all three values reach Customer::create() unvalidated. The web rules are left
 * as they are, but the API validates the names the database actually uses.
 *
 * `peeringdb_oauth` belongs to the delta for the same reason: the web create and edit forms
 * both post it and the column is fillable, but no web rule names it. Without a rule here
 * validated() would drop it and a member could only ever be created with the database default.
 *
 * The join and leave dates are taken as `Y-m-d` only. Laravel's `date` rule also passes
 * "24.11.2026" or "11/24/2026"; the value reaches the database as sent, and MySQL - which IXP
 * Manager runs without strict mode - stores a date it cannot read as 0000-00-00 instead of
 * refusing it. `dateleave` has its rule in the delta. `datejoin` is the web's rule, which the
 * delta must not shadow, so it is checked after the rules have run (see fieldErrors()).
 *
 * The reseller is checked more closely than on the web, where the form offers resellers only
 * (see crossFieldErrors()): it must be a member with `isReseller` set, other than the member
 * itself, and it is set together with `isResold` only. Customer\Store's own reseller checks
 * skip an associate member; here they run for every type, so that a change of type cannot
 * sidestep them and a reseller sent for an associate member is checked at all.
 *
 * For an associate member the web rules cover the common fields only, so validated() would
 * drop the AS number, the peering and the NOC fields of one without a word. A value for one of
 * them is refused instead (see notForAssociates()).
 *
 * `duplicate_asn` is no column either: like `isResold` it is validated, not fillable, and never
 * written. It says how to treat an AS number another member holds (see DuplicateAsn); the
 * check itself is AsnGuard's, under a lock, not a rule's - a rule could not see a member which
 * another request is creating at the same moment.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Http\Requests\Api\V4\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class StoreCustomer extends Store
{
    use RefusesUnstorableText;
    use StripsInputKeys;

    /**
     * The text fields of a member, each written to the column of `cust` of its name.
     */
    public const array TEXT_FIELDS = [
        'name', 'shortname', 'abbreviatedName', 'corpwww', 'MD5Support', 'peeringemail', 'peeringmacro',
        'peeringmacrov6', 'peeringpolicy', 'nocphone', 'noc24hphone', 'nocemail', 'nochours', 'nocwww',
    ];

    /**
     * Where the text fields go (RefusesUnstorableText): their columns of `cust` - the web rule's
     * `md5support` as well, MD5Support under another case - and the name also to
     * company_registration_detail.registeredName, which a new member's registration details
     * start with. That column is latin1 in the v5 schema: a name such as "Łódź IX" does not fit.
     *
     * @return array<string,array<int,string>>
     */
    #[\Override]
    public static function storedIn(): array
    {
        $stored = array_combine( self::TEXT_FIELDS, array_map( fn( string $field ): array => [ "cust.{$field}" ], self::TEXT_FIELDS ) );

        $stored[ 'md5support' ] = [ 'cust.MD5Support' ];
        $stored[ 'name' ][]     = 'company_registration_detail.registeredName';

        return $stored;
    }

    /**
     * Rules added on top of the inherited web form rules.
     *
     * Kept as a separate, machine-readable constant so that the parity test can subtract it.
     *
     * @return array<string,string>
     */
    public static function delta(): array
    {
        return [
            'dateleave'             => 'nullable|date_format:Y-m-d',
            'MD5Support'            => 'nullable|string|in:' . implode( ',', array_keys( Customer::$MD5_SUPPORT ) ),
            'isReseller'            => 'boolean',
            'isResold'              => 'boolean',
            'activepeeringmatrix'   => 'boolean',
            'peeringdb_oauth'       => 'boolean',
            'duplicate_asn'         => DuplicateAsn::rule(),
        ];
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string,mixed>
     *
     * @psalm-suppress LessSpecificImplementedReturnType
     *      The parent's return type is an inferred array shape. Merging the delta widens it
     *      by construction, so a narrower annotation here is not possible.
     */
    #[\Override]
    public function rules(): array
    {
        return array_merge( parent::rules(), self::delta() );
    }

    /**
     * Configure the validator instance.
     *
     * The inherited hook - Customer\Store::checkReseller() for every type but associates -
     * stays. The checks of single fields this class adds run before it, those across fields
     * after it.
     *
     * @param  Validator  $validator
     *
     * @return void
     */
    #[\Override]
    public function withValidator( Validator $validator ): void
    {
        $validator->after( fn( Validator $validator ) => $this->checkFields( $validator ) );

        parent::withValidator( $validator );

        $validator->after( fn( Validator $validator ) => $this->checkAcrossFields( $validator ) );
    }

    /**
     * The checks of single fields which the rules leave open, as field => message.
     *
     * Public, because the member section of an onboarding order needs them too: StoreOnboarding
     * copies this class's rules, and a hook of this class does not run there.
     *
     * @return array<string,string>
     */
    public function fieldErrors(): array
    {
        $errors = [];

        if( $this->exists( 'datejoin' ) && ( $value = $this->input( 'datejoin' ) ) !== null && !self::isDate( $value ) ) {
            $errors[ 'datejoin' ] = 'The datejoin does not match the format Y-m-d.';
        }

        return $errors;
    }

    /**
     * The checks across fields which the inherited ones leave open, as field => message.
     *
     * A `reseller` which is sent must be a member with `isReseller` set, other than the member
     * itself, and needs `isResold`. The inherited rule for it - `exists` - applies to all but
     * associate members and accepts any member; the web form offers resellers only. For an
     * associate member no inherited rule checks it, and an unknown id would end on the foreign key.
     *
     * A field which does not apply to an associate member is refused for one when it is sent
     * with a value which would not be stored - see wouldChange().
     *
     * Public for the same reason as fieldErrors().
     *
     * @return array<string,string>
     */
    public function crossFieldErrors(): array
    {
        $errors = [];

        if( ( $message = $this->resellerError() ) !== null ) {
            $errors[ 'reseller' ] = $message;
        }

        if( $this->input( 'type' ) == Customer::TYPE_ASSOCIATE ) {
            foreach( self::notForAssociates() as $field ) {
                if( $this->wasSent( $field ) && $this->wouldChange( $field ) ) {
                    $errors[ $field ] = "The {$field} does not apply to an associate member and would not be stored.";
                }
            }
        }

        return $errors;
    }

    /**
     * The fields the inherited rules validate for a full member but not for an associate one -
     * the AS number, the peering and the NOC fields. Not `reseller`, which this class checks for
     * every type.
     *
     * @return array<int,string>
     */
    public static function notForAssociates(): array
    {
        $fields = fn( int $type ): array => array_keys( Store::create( '/', 'POST', [ 'type' => $type ] )->rules() );

        return array_values( array_diff( $fields( Customer::TYPE_FULL ), $fields( Customer::TYPE_ASSOCIATE ), [ 'reseller' ] ) );
    }

    /**
     * What is wrong with a `reseller` the caller sent, if anything.
     *
     * @return string|null
     */
    private function resellerError(): ?string
    {
        if( !$this->wasSent( 'reseller' ) || blank( $reseller = $this->input( 'reseller' ) ) ) {
            return null;
        }

        if( !$this->boolean( 'isResold' ) ) {
            return 'A reseller is set for a resold member only: send isResold as true with it.';
        }

        $target = is_int( $reseller ) || ( is_string( $reseller ) && ctype_digit( $reseller ) )
            ? Customer::find( (int)$reseller ) : null;

        if( !$target ) {
            return 'The selected reseller is invalid.';
        }

        if( ( $cust = $this->route( 'cust' ) ) instanceof Customer && (int)$target->id === (int)$cust->id ) {
            return 'A member cannot be its own reseller.';
        }

        if( !$target->isReseller ) {
            return 'The selected reseller is not a reseller: isReseller is not set for it.';
        }

        return null;
    }

    /**
     * Whether the caller sent a field. On creation, whatever the request holds was sent.
     *
     * @param  string  $field
     *
     * @return bool
     */
    protected function wasSent( string $field ): bool
    {
        return $this->exists( $field );
    }

    /**
     * Whether a field's value, if it were stored, would change the member. On creation any
     * value but null or an empty string would.
     *
     * @param  string  $field
     *
     * @return bool
     */
    protected function wouldChange( string $field ): bool
    {
        return filled( $this->input( $field ) );
    }

    /**
     * Whether a value is a calendar date written exactly as `Y-m-d` - the date_format rule's test.
     *
     * @param  mixed  $value
     *
     * @return bool
     */
    public static function isDate( mixed $value ): bool
    {
        return is_string( $value )
            && ( $date = DateTime::createFromFormat( '!Y-m-d', $value ) ) !== false
            && $date->format( 'Y-m-d' ) === $value;
    }

    /**
     * Add the errors of fieldErrors() for fields the rules have not refused already.
     *
     * @param  Validator  $validator
     *
     * @return void
     */
    protected function checkFields( Validator $validator ): void
    {
        foreach( $this->fieldErrors() as $field => $message ) {
            if( !$validator->errors()->has( $field ) ) {
                $validator->errors()->add( $field, $message );
            }
        }
    }

    /**
     * Run Customer\Store's reseller checks for an associate member too, and add the errors of
     * crossFieldErrors() for fields nothing has refused already.
     *
     * @param  Validator  $validator
     *
     * @return void
     */
    protected function checkAcrossFields( Validator $validator ): void
    {
        if( $this->input( 'type' ) == Customer::TYPE_ASSOCIATE ) {
            $this->checkReseller( $validator );
        }

        foreach( $this->crossFieldErrors() as $field => $message ) {
            if( !$validator->errors()->has( $field ) ) {
                $validator->errors()->add( $field, $message );
            }
        }
    }

    /**
     * Customer\Store's reseller checks, run for a reseller which is a single id only.
     *
     * They look the reseller up with Customer::find(), which answers a list - or an object,
     * which JSON decodes to an array - with a collection. For a resold member the comparison
     * with its current reseller then ends in a 500 rather than a validation error. Such a
     * value is refused here before they run, for every member type.
     *
     * @param  Validator  $validator
     *
     * @return bool If false, the request is not valid
     */
    #[\Override]
    protected function checkReseller( Validator $validator ): bool
    {
        if( ( $reseller = $this->input( 'reseller' ) ) !== null && !is_scalar( $reseller ) ) {
            if( !$validator->errors()->has( 'reseller' ) ) {
                $validator->errors()->add( 'reseller', 'The selected reseller is invalid.' );
            }

            return false;
        }

        return parent::checkReseller( $validator );
    }

    /**
     * Remove input which would stand in for the route model inside the inherited rules.
     *
     * Customer\Store reads `$this->cust` - for the unique-shortname exemption and throughout
     * checkReseller() - meaning the member being edited. A body key `cust` takes its place
     * (see StripsInputKeys), and the request ends in a 500 instead of a validation result.
     * `id` is no column a caller may set either; it goes too, so that nothing downstream can
     * mistake it for the member's.
     *
     * @return void
     */
    #[\Override]
    protected function prepareForValidation(): void
    {
        $this->stripInputKeys( 'cust', 'id' );
    }
}
