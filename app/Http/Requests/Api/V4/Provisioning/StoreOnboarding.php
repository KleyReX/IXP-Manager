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

use Illuminate\Foundation\Http\FormRequest;

use IXP\Http\Requests\Api\V4\Provisioning\Concerns\RefusesUnstorableText;
use IXP\Models\Customer;
use IXP\Models\PhysicalInterface;
use IXP\Models\ProvisioningReference;
use IXP\Models\User;

use IXP\Support\Provisioning\Superusers;

/**
 * Provisioning API - StoreOnboarding request
 *
 * Validates a composite order: a member, optionally a user, optionally a connection.
 *
 * The three sections are nested rather than flattened, so that field names cannot collide -
 * `name` means something different for a member, a user and a virtual interface. Each section
 * is validated with the same rules as its dedicated endpoint, re-keyed under its prefix, so
 * there is still exactly one definition of what a valid member is.
 *
 * The user section either creates a user, as POST member/{cust}/user does, or links an existing
 * one to the member, as POST member/{cust}/user/{u} does: `user: {id, privs}`. It links when it
 * has an `id` and no `username` - a section with a username creates a user and its `id` is
 * ignored - and is then validated with the rules of the link (StoreCustomerToUser), a field
 * only a new user has being refused rather than ignored (see linkRules()).
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Http\Requests\Api\V4\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class StoreOnboarding extends FormRequest
{
    use RefusesUnstorableText;

    /**
     * The fingerprint of the order as the caller sent it - see ProvisioningReference::fingerprintOf().
     *
     * @var string|null
     */
    private ?string $orderFingerprint = null;

    /**
     * Whether the user section links an existing user - see linksUser().
     *
     * @var bool|null
     */
    private ?bool $linking = null;

    /**
     * The fingerprint of the order as the caller sent it.
     *
     * Taken before prepareForValidation() changes the input, so that it is the fingerprint
     * ShortCircuitKnownReference took of the same request, and the one a repeat will have.
     *
     * @return string
     */
    public function orderFingerprint(): string
    {
        return $this->orderFingerprint ??= ProvisioningReference::fingerprintOf( $this );
    }

    /**
     * Whether the user section links an existing user rather than creating one: it has an `id`
     * and no `username`.
     *
     * Decided on the input as the caller sent it, and once - prepareForValidation() keeps the
     * `id` of such a section and drops that of any other. A section with both is a new user: its
     * `id` is ignored.
     *
     * @return bool
     */
    public function linksUser(): bool
    {
        return $this->linking ??= is_array( $user = $this->input( 'user' ) )
            && array_key_exists( 'id', $user ) && !array_key_exists( 'username', $user );
    }

    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        /** @var User $us */
        $us = Auth::getUser();

        // the route middleware already asserts superuser, so this can only agree with it:
        return $us->isSuperUser();
    }

    /**
     * Where the text fields go (RefusesUnstorableText): each section's where those of its own
     * endpoint go, and the reference to `provisioning_references`.
     *
     * @return array<string,array<int,string>>
     */
    #[\Override]
    public static function storedIn(): array
    {
        $stored = [ 'reference' => [ 'provisioning_references.reference' ] ];

        foreach( [ 'member' => StoreCustomer::storedIn(), 'user' => StoreUser::storedIn(), 'connection' => StoreConnection::storedIn() ] as $section => $fields ) {
            foreach( $fields as $field => $columns ) {
                $stored[ "{$section}.{$field}" ] = $columns;
            }
        }

        return $stored;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * Each section reuses the rules of its own endpoint, prefixed. Doing it this way means a
     * rule added there reaches this endpoint too, without anybody remembering to copy it.
     *
     * @return array<string,mixed>
     */
    public function rules(): array
    {
        $rules = [
            'reference'  => 'nullable|string|max:191',
            'member'     => 'required|array',
            'user'       => 'nullable|array',
            'connection' => 'nullable|array',
        ];

        foreach( $this->sectionRules() as $section => $sectionRules ) {
            foreach( $sectionRules as $field => $rule ) {
                $rules[ "{$section}.{$field}" ] = $rule;
            }
        }

        return $rules;
    }

    /**
     * The rules of each section, taken from the dedicated request classes.
     *
     * The sub-requests are constructed with this request's section payload so that rules which
     * depend on the input - the customer type, whether an address family is enabled - resolve
     * the same way they would at the dedicated endpoint.
     *
     * @return array<string,array<string,mixed>>
     */
    private function sectionRules(): array
    {
        $sections = [
            'member' => StoreCustomer::create( '/', 'POST', (array)$this->input( 'member', [] ) ),
        ];

        if( $this->has( 'user' ) && !$this->linksUser() ) {
            $sections[ 'user' ] = StoreUser::create( '/', 'POST', (array)$this->input( 'user', [] ) );
        }

        if( $this->has( 'connection' ) ) {
            $sections[ 'connection' ] = StoreConnection::create( '/', 'POST', (array)$this->input( 'connection', [] ) );
        }

        $out = [];

        foreach( $sections as $name => $request ) {
            $out[ $name ] = $request->rules();
        }

        if( $this->has( 'user' ) && $this->linksUser() ) {
            $out[ 'user' ] = $this->linkRules();
        }

        // custid is supplied by the member we are about to create, so it cannot be required
        // of the caller here:
        unset( $out[ 'user' ][ 'custid' ], $out[ 'connection' ][ 'custid' ] );

        return $out;
    }

    /**
     * The rules of a user section which links an existing user: those of POST
     * member/{cust}/user/{u} (StoreCustomerToUser - the web's link request with its declared
     * override and delta), with the route's `user_id` as `id`, and without `customer_id`: the
     * member is the one this order creates.
     *
     * Every other field of a new user is prohibited, so that a caller who meant to create a user
     * and left out the username is told so, rather than answered with somebody else's account.
     *
     * @return array<string,mixed>
     */
    private function linkRules(): array
    {
        $link  = StoreCustomerToUser::create( '/', 'POST', (array)$this->input( 'user', [] ) )->rules();
        $rules = [ 'id' => $link[ 'user_id' ] ] + array_diff_key( $link, array_flip( [ 'user_id', 'customer_id' ] ) );

        foreach( array_keys( StoreUser::create( '/', 'POST', [] )->rules() ) as $field ) {
            $rules[ $field ] ??= 'prohibited';
        }

        return $rules;
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string,string>
     */
    #[\Override]
    public function messages(): array
    {
        return [
            'user.*.prohibited' => 'The :attribute field is for a new user. A user section with an id and no username '
                . 'links that existing user, and takes privs and send_welcome_email only.',
        ];
    }

    /**
     * Remove optional sections sent as null, strip keys which would shadow a route model, and
     * apply the defaults the connection section would get at its own endpoint - after taking the
     * fingerprint of the order as the caller sent it.
     *
     * The section rules come from StoreCustomer, StoreUser and StoreConnection instances built
     * by create(), whose own prepareForValidation() never runs - so the key stripping those
     * requests do at their dedicated endpoints has to happen here. The inherited web rules read
     * $this->cust (Customer\Store: the unique shortname exemption and checkReseller) and
     * $this->id (User\Store: the unique username exemption), and a body value of that name wins
     * over a route parameter: 'member.cust' would end in a 500, 'user.id' would exempt another
     * user's username and end on the database constraint. The `id` of a user section which links an
     * existing user is kept: that section is validated with the rules of the link, which have
     * no such exemption.
     *
     * @return void
     */
    #[\Override]
    protected function prepareForValidation(): void
    {
        $this->orderFingerprint();

        // An optional section sent as null is a section left out. Present, it would be validated
        // with the rules of its section as if it were an empty one:
        foreach( [ 'user', 'connection' ] as $section ) {
            if( $this->has( $section ) && $this->input( $section ) === null ) {
                $this->getInputSource()->remove( $section );
                $this->query->remove( $section );
            }
        }

        $this->linksUser();

        foreach( [ 'member', 'user', 'connection' ] as $section ) {
            $shadowing = $section === 'user' && $this->linksUser() ? [ 'cust' ] : [ 'cust', 'id' ];

            if( is_array( $data = $this->input( $section ) ) && array_intersect_key( $data, array_flip( $shadowing ) ) ) {
                $this->merge( [ $section => array_diff_key( $data, array_flip( $shadowing ) ) ] );
            }
        }

        if( !$this->has( 'connection' ) ) {
            return;
        }

        $connection = (array)$this->input( 'connection' );

        $connection[ 'status' ] ??= PhysicalInterface::STATUS_CONNECTED;
        $connection[ 'duplex' ] ??= 'full';

        $this->merge( [ 'connection' => $connection ] );
    }

    /**
     * Apply the checks the dedicated endpoints perform outside their rule sets.
     *
     * Copying rules() out of the sub-requests is not enough. Laravel invokes withValidator()
     * on the request it is actually validating, and that is this one - so the sub-requests'
     * own hooks never run, and every check which lives in a hook rather than a rule silently
     * does not apply here.
     *
     * That is not cosmetic. Two of those checks are the only thing standing between a caller
     * and a privilege escalation:
     *
     *   - User\Store::withValidator() refuses AUTH_SUPERUSER unless the target customer is an
     *     internal one. Without it, an order could create a full IXP Manager administrator
     *     attached to an arbitrary member - and the welcome email would hand over the
     *     password-reset link.
     *   - Customer\Store::checkReseller() refuses a resold customer with no reseller named.
     *     Without it the flag is silently dropped and the member is created un-resold.
     *
     * The checks are restated here rather than delegated, because the web requests' hooks read
     * state which does not exist yet at this point: User\Store looks up Customer::find($custid)
     * for a customer this very request is about to create, and would dereference null.
     *
     * @param  \Illuminate\Contracts\Validation\Validator  $validator
     *
     * @return void
     */
    public function withValidator( $validator ): void
    {
        $validator->after( function( $validator ) {
            $this->checkSuperuserPrivilege( $validator );
            $this->checkReseller( $validator );
            $this->checkMember( $validator );
            $this->checkConnectionAddresses( $validator );
        } );
    }

    /**
     * The checks StoreCustomer runs after its rules, for the member section: the join date's
     * format and the reseller (see StoreCustomer::fieldErrors() and crossFieldErrors()).
     *
     * @param  \Illuminate\Contracts\Validation\Validator  $validator
     *
     * @return void
     */
    private function checkMember( $validator ): void
    {
        $member = StoreCustomer::create( '/', 'POST', (array)$this->input( 'member', [] ) );

        foreach( array_merge( $member->fieldErrors(), $member->crossFieldErrors() ) as $field => $message ) {
            if( !$validator->errors()->has( "member.{$field}" ) ) {
                $validator->errors()->add( "member.{$field}", $message );
            }
        }
    }

    /**
     * Superuser privileges may only be granted on an internal customer - and only when this API
     * manages superusers at all.
     *
     * Mirrors IXP\Http\Requests\User\Store::withValidator(), evaluated against the customer
     * this request is creating rather than one already in the database, and StoreUser's
     * refusal of superuser privileges (Superusers).
     *
     * @param  \Illuminate\Contracts\Validation\Validator  $validator
     *
     * @return void
     */
    private function checkSuperuserPrivilege( $validator ): void
    {
        if( !$this->has( 'user' ) ) {
            return;
        }

        if( (int)$this->input( 'user.privs' ) !== User::AUTH_SUPERUSER ) {
            return;
        }

        if( (int)$this->input( 'member.type' ) !== Customer::TYPE_INTERNAL ) {
            $validator->errors()->add(
                'user.privs',
                'You are not allowed to set this user as a super user: the member being created is not an internal customer.'
            );

            return;
        }

        if( $message = Superusers::privilegeRefusal( $this->input( 'user.privs' ) ) ) {
            $validator->errors()->add( 'user.privs', $message );
        }
    }

    /**
     * A resold member must name its reseller.
     *
     * Mirrors the relevant branch of IXP\Http\Requests\Customer\Store::checkReseller(). The
     * remaining branches concern moving an existing customer between resellers, which cannot
     * apply to one being created.
     *
     * @param  \Illuminate\Contracts\Validation\Validator  $validator
     *
     * @return void
     */
    private function checkReseller( $validator ): void
    {
        if( !$this->boolean( 'member.isResold' ) ) {
            return;
        }

        $reseller = $this->input( 'member.reseller' );

        if( !$reseller || !Customer::find( $reseller ) ) {
            $validator->errors()->add( 'member.reseller', 'Please choose a reseller.' );
        }
    }

    /**
     * Address syntax in the connection section, using the same check as StoreConnection.
     *
     * @param  \Illuminate\Contracts\Validation\Validator  $validator
     *
     * @return void
     */
    private function checkConnectionAddresses( $validator ): void
    {
        if( !$this->has( 'connection' ) ) {
            return;
        }

        foreach( StoreConnection::addressSyntaxErrors( (array)$this->input( 'connection', [] ) ) as $field => $message ) {
            $validator->errors()->add( "connection.{$field}", $message );
        }
    }
}
