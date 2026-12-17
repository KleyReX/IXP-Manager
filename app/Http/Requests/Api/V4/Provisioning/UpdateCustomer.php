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

use Illuminate\Validation\Validator;

use IXP\Http\Requests\Api\V4\Provisioning\Concerns\CompletesPatch;

use IXP\Models\Customer;

use IXP\Support\Provisioning\Presenters\MemberPresenter;

/**
 * Provisioning API - UpdateCustomer request
 *
 * A change to a member is validated the way the web edit form validates it. The request is
 * completed with the member's current value for every field it does not mention, and the
 * result runs through the rules StoreCustomer uses - the web rules plus the declared delta.
 * PATCH therefore behaves like opening the edit form, changing the given fields and saving,
 * and RulesParityTest holds this class to the web rules exactly as it holds StoreCustomer.
 *
 * The rules and the delta are StoreCustomer's, inherited rather than restated. The web uses
 * one form request for creating and editing, and since `peeringdb_oauth` - the one field the
 * edit form offered that creation did not validate - joined the create delta, there is
 * nothing left for this class to add.
 *
 * A stored value the caller does not send is never a reason to refuse the change. Members
 * created before a rule was tightened, or outside the web UI, hold values the rules refuse
 * today - a shortname from before #1205, a NOC phone number with a slash, an empty `nocemail` -
 * and a change to an unrelated field, typically the leave date, must not fail on data the caller
 * never touched. What the rules find wrong with a field which was not sent is therefore dropped
 * (see checkFields()); a field which is empty today and not sent stays absent rather than being
 * filled in as null. The checks across fields - the reseller checks of Customer\Store - run on
 * the completed request as on the web. A value that is sent is validated in full.
 *
 * Only the fields sent are written (memberAttributes()). The completed values exist to satisfy
 * the rules; written back, they would undo a change another request made in the meantime. In
 * particular the reseller stays as it is unless `isResold` or `reseller` is sent - where the
 * web edit form, without reseller mode, clears it on every save.
 *
 * `duplicate_asn`, inherited with the delta, is not among FIELDS: it is never written and never
 * reported as changed. MemberController reads it from validated() for AsnGuard::update().
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Http\Requests\Api\V4\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class UpdateCustomer extends StoreCustomer
{
    use CompletesPatch;

    /**
     * The fields a PATCH may change, under the names the web edit form and the database use.
     *
     * Everything else in the request is ignored: only validated fields reach the model.
     */
    public const array FIELDS = [
        'name', 'type', 'shortname', 'abbreviatedName', 'corpwww', 'datejoin', 'dateleave',
        'status', 'MD5Support', 'autsys', 'maxprefixes', 'maxprefixesv6', 'peeringemail',
        'peeringmacro', 'peeringmacrov6', 'peeringpolicy', 'irrdb', 'activepeeringmatrix',
        'nocphone', 'noc24hphone', 'nocemail', 'nochours', 'nocwww', 'isReseller', 'isResold',
        'reseller', 'peeringdb_oauth',
    ];

    /**
     * The boolean columns among FIELDS, stored as 0/1 - or NULL in a member created without one.
     */
    private const array FLAGS = [ 'isReseller', 'activepeeringmatrix', 'peeringdb_oauth' ];

    /**
     * Where the text fields go (RefusesUnstorableText): StoreCustomer's columns of `cust`. A
     * change of the name leaves the registered name alone.
     *
     * @return array<string,array<int,string>>
     */
    #[\Override]
    public static function storedIn(): array
    {
        return array_merge( parent::storedIn(), [ 'name' => [ 'cust.name' ] ] );
    }

    /**
     * Complete the request with the member's current values before it is validated.
     *
     * The parent strips `cust` and `id` first: the route member, not the body, is the member
     * being changed - and the completion below must not be fed a value which is about to go.
     *
     * A join or leave date stored as no calendar date - 0000-00-00 - is shown as null, so null
     * sent for it is the stored value sent back: it counts as not sent, and is neither
     * validated, written nor reported as changed. Otherwise a member read with GET and sent
     * back would lose such a leave date and silently become current again. Only a real date
     * replaces the value.
     *
     * @return void
     */
    #[\Override]
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $cust = $this->route( 'cust' );

        if( !$cust instanceof Customer ) {
            return;
        }

        foreach( [ 'datejoin', 'dateleave' ] as $field ) {
            $stored = $cust->getRawOriginal( $field );

            if( $this->exists( $field ) && $this->input( $field ) === null
                    && !blank( $stored ) && MemberPresenter::date( $stored ) === null ) {
                $this->forget( [ $field ] );
            }
        }

        $this->complete( self::FIELDS, fn( string $field ) => $this->currentValue( $cust, $field ) );
    }

    /**
     * Drop what the rules found wrong with a field the caller did not send.
     *
     * Runs after the rules and before the checks across fields, which therefore still see - and
     * refuse - an inconsistent combination of a sent and a stored value.
     *
     * @param  Validator  $validator
     *
     * @return void
     */
    #[\Override]
    protected function checkFields( Validator $validator ): void
    {
        parent::checkFields( $validator );

        foreach( array_diff( self::FIELDS, $this->sent() ) as $field ) {
            $validator->errors()->forget( $field );
        }
    }

    /**
     * Whether the caller sent a field, rather than this request completing it.
     *
     * @param  string  $field
     *
     * @return bool
     */
    #[\Override]
    protected function wasSent( string $field ): bool
    {
        return in_array( $field, $this->sent(), true );
    }

    /**
     * Whether a field's value differs from the stored one. Empty and null count as the same,
     * and a value as its string form - the database hands back 65551 for "65551".
     *
     * @param  string  $field
     *
     * @return bool
     */
    #[\Override]
    protected function wouldChange( string $field ): bool
    {
        $value  = $this->input( $field );
        $stored = ( $cust = $this->route( 'cust' ) ) instanceof Customer ? $cust->getAttribute( $field ) : null;

        if( blank( $value ) || blank( $stored ) ) {
            return blank( $value ) !== blank( $stored );
        }

        return !( is_scalar( $value ) && is_scalar( $stored ) && (string)$value === (string)$stored );
    }

    /**
     * The validated fields the caller sent, keyed by column.
     *
     * `isResold` is no column: sent, or with `reseller`, it decides whether the reseller is
     * written or cleared, as on the web. Neither sent, the reseller is not written at all.
     *
     * The boolean columns are normalised to 0/1: the `boolean` rule also passes true, false and
     * their string forms, and Eloquent would count `true` against a stored 1 as a change. False
     * is not written to a flag stored as NULL: that reads as false - GET shows it so - and a
     * caller sending back what it read would otherwise change the member.
     *
     * @return array<string,mixed>
     */
    public function memberAttributes(): array
    {
        $sent       = $this->sent();
        $attributes = array_intersect_key( $this->validated(), array_flip( array_diff( $sent, [ 'isResold', 'reseller' ] ) ) );
        $cust       = $this->route( 'cust' );

        foreach( self::FLAGS as $flag ) {
            if( !isset( $attributes[ $flag ] ) ) {
                continue;
            }

            $attributes[ $flag ] = (int)(bool)$attributes[ $flag ];

            if( $attributes[ $flag ] === 0 && $cust instanceof Customer && $cust->getRawOriginal( $flag ) === null ) {
                unset( $attributes[ $flag ] );
            }
        }

        if( in_array( 'isResold', $sent, true ) || in_array( 'reseller', $sent, true ) ) {
            $attributes[ 'reseller' ] = $this->boolean( 'isResold' ) ? $this->input( 'reseller' ) : null;
        }

        return $attributes;
    }

    /**
     * A field's current value, in the form the web edit form would submit it.
     *
     * @param  Customer  $cust
     * @param  string    $field
     *
     * @return mixed
     */
    private function currentValue( Customer $cust, string $field ): mixed
    {
        $value = $cust->getAttribute( $field );

        // a boolean column may hold NULL - a member created without the field has it so. It
        // must stay NULL: turning it into 0 here would make the PATCH change a field the
        // caller never mentioned.
        //
        // `isResold` follows the stored reseller whether reseller mode is on or not: the web
        // edit form, which has no reseller fields without it, posts it as unset - but a PATCH
        // which does not mention the reseller must neither clear it nor be refused by the
        // reseller checks for a change it did not ask for.
        return match( $field ) {
            'datejoin', 'dateleave'                             => MemberPresenter::date( $value ),
            'isResold'                                          => $cust->reseller ? 1 : 0,
            'isReseller', 'activepeeringmatrix', 'peeringdb_oauth' => $value === null ? null : (int)(bool)$value,
            default                                             => $value,
        };
    }
}
