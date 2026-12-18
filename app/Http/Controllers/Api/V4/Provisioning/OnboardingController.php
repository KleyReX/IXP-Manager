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

namespace IXP\Http\Controllers\Api\V4\Provisioning;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

use IXP\Http\Controllers\Api\V4\Provisioning\Concerns\{
    CollectsAlerts,
    LagBookkeeping
};
use IXP\Http\Controllers\Interfaces\Common;

use IXP\Http\Requests\Api\V4\Provisioning\StoreOnboarding;

use IXP\Models\{
    CompanyBillingDetail,
    CompanyRegisteredDetail,
    Customer,
    CustomerToUser,
    PhysicalInterface,
    ProvisioningReference,
    SwitchPort,
    User,
    VirtualInterface,
    Vlan,
    VlanInterface
};

use IXP\Support\Provisioning\AsnConflict;
use IXP\Support\Provisioning\AsnGuard;
use IXP\Support\Provisioning\ConnectionConflict;
use IXP\Support\Provisioning\IpAllocationException;
use IXP\Support\Provisioning\IpAllocator;
use IXP\Support\Provisioning\ReferenceConflict;
use IXP\Support\Provisioning\Superusers;
use IXP\Support\Provisioning\UniqueIndex;
use IXP\Support\Provisioning\UsersByEmail;
use IXP\Support\Provisioning\WelcomeEmail;

/**
 * Provisioning API - Onboarding Controller
 *
 * Creates a member, an optional portal user and an optional connection in one transaction.
 * Instead of creating the user, an order can link an existing one to the member - `user: {id,
 * privs}` - as POST member/{cust}/user/{u} links one (PortalUserController::storeLink()).
 *
 * The individual endpoints exist and can be called in sequence; this one exists because that
 * sequence is not atomic. Customer creation and user creation are separate writes, so a caller
 * whose second request fails is left with a half-provisioned member and no clean way back. Here
 * either the whole order lands or none of it does.
 *
 * It does not orchestrate anything beyond the database. Switch configuration, route server
 * config and reverse DNS are the caller's business - this endpoint only makes the IXP Manager
 * side of an order indivisible.
 *
 * Idempotency: a caller which passes `reference` and then retries after a timeout gets the
 * original result back rather than a duplicate member - provided it repeats the same order
 * with a key of the same user. Another order or another user under a known reference is a 409.
 *
 * What POST member/{cust}/connection returns as `warnings` - the IRRDB warning for a route
 * server client whose member has no IRRDB source, what the LAG bookkeeping reported - is
 * returned here too, and what POST member/{cust}/user returns as `welcome_email`: what became
 * of the welcome email to the user created, null for an order without one. For a user linked
 * it is the mail POST member/{cust}/user/{u} sends (UserAddedToCustomer). A replay sends no
 * mail and has no `welcome_email`.
 *
 * @author     KleyReX
 * @category   APIv4
 * @package    IXP\Http\Controllers\Api\V4\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class OnboardingController extends Common
{
    use CollectsAlerts;
    use LagBookkeeping;

    /**
     * The answer to an address another request took first - one message for both families.
     *
     * @var string
     */
    private const string ADDRESS_CONFLICT = 'Another request took an address of the connection while the order was being '
        . 'processed. Nothing was created. Retry with the same reference - "auto" allocates the next free address, an '
        . 'address given explicitly has to be changed.';

    /**
     * What another request can take from an order while it is being written, by the unique
     * index which then refuses it, and what to tell the caller.
     *
     * The checks before the writes - validation of the shortname and the username, the switch
     * port gate - cannot see what another request has not committed yet, so two orders can pass
     * them together, and the index refuses whichever writes second. An address is claimed under
     * the VLAN's lock, so only a write which takes no such lock - the web UI's - can take one
     * first. The advice differs with the resource: telling a caller whose username was taken to
     * choose a different port would have it give up a free port and fail again.
     *
     * @var array<int,array{0:string,1:array<int,string>,2:string}>
     */
    private const array CONFLICTS = [
        // the reference index, when answerRepeat() found no member for it - deleted after the fact:
        [ 'provisioning_references', [ 'reference', 'model_type' ],
            'This reference has been used before and the member it created no longer exists. Use a new reference.' ],
        [ 'cust', [ 'shortname' ],
            'Another request created a member with this shortname while the order was being processed. Nothing was '
            . 'created. Choose a different shortname and retry with the same reference.' ],
        [ 'user', [ 'username' ],
            'Another request took this username while the order was being processed. Nothing was created. Choose a '
            . 'different username and retry with the same reference.' ],
        [ 'physicalinterface', [ 'switchportid' ],
            'Another request took the switch port while the order was being processed. Nothing was created. Choose '
            . 'a different port and retry with the same reference.' ],
        [ 'vlaninterface', [ 'ipv4addressid' ], self::ADDRESS_CONFLICT ],
        [ 'vlaninterface', [ 'ipv6addressid' ], self::ADDRESS_CONFLICT ],
    ];

    /**
     * The answer to a shortname another request took first, for an order without a reference.
     *
     * That request may have been an earlier attempt of this very order - a retry after a timeout,
     * while the first call was still being processed - which nothing tells apart from another
     * order without a reference. The advice for the shortname in CONFLICTS would then create a
     * second member.
     *
     * @var string
     */
    private const string SHORTNAME_CONFLICT_WITHOUT_REFERENCE = 'Another request created a member with this shortname '
        . 'while the order was being processed. Nothing was created. The order has no reference, so that request may '
        . 'have been an earlier attempt of this order: look for the member with GET /member?shortname= first, and choose '
        . 'a different shortname only if it is another member.';

    /**
     * Provision a member, and optionally a user and a connection.
     *
     * With `user.existing_email: refuse`, an address which has an account already is a 409 with
     * the ids of its users, and nothing is created - as at POST member/{cust}/user.
     *
     * An existing user who holds superuser privileges is not linked unless this API manages
     * superusers - a 409 with `reason: superuser`, and nothing is created - as POST
     * member/{cust}/user/{u} refuses them.
     *
     * An AS number another member holds is a 409 where `member.duplicate_asn`, or the
     * installation's default, says so - as at POST member. The check and the transaction run
     * under the AS number's lock (AsnGuard); a replay is answered before either.
     *
     * @param  StoreOnboarding  $r
     *
     * @return JsonResponse
     */
    public function store( StoreOnboarding $r ): JsonResponse
    {
        // Any non-empty string is a reference - "0" included, which PHP would read as false:
        $reference = is_string( $input = $r->input( 'reference' ) ) && $input !== '' ? $input : null;

        if( $repeat = $this->answerRepeat( $r, $reference ) ) {
            return $repeat;
        }

        // after the replay, so that a retry of an order which created the user is not refused
        // for that very user:
        if( $r->has( 'user' ) && !$r->linksUser() && ( $refusal = UsersByEmail::refusal( $r->input( 'user.existing_email' ),
                (string)$r->input( 'user.email' ), 'user.existing_email', 'send user: {id, privs} in this order' ) ) ) {
            return response()->json( $refusal, 409 );
        }

        // as POST member/{cust}/user/{u} refuses it, and after the replay for the same reason:
        if( $r->has( 'user' ) && $r->linksUser() && ( $linked = User::find( $r->input( 'user.id' ) ) )
                && ( $refusal = Superusers::userRefusal( $linked ) ) ) {
            return response()->json( [ 'message' => $refusal . ' Nothing was created.', 'reason' => 'superuser' ], 409 );
        }

        try {
            $result = AsnGuard::create( (array)$r->validated()[ 'member' ],
                fn() => DB::transaction( fn() => $this->provision( $r, $reference ), attempts: 3 ), 'member.duplicate_asn' );
        } catch( AsnConflict $e ) {
            // A repeat of this order which raced the first call waited for that call's lock on
            // the AS number, and then found the member it created. That call's result is the
            // answer, not a conflict with the caller's own member.
            if( $repeat = $this->answerRepeat( $r, $reference ) ) {
                return $repeat;
            }

            return response()->json( $e->toArray(), 409 );
        } catch( IpAllocationException $e ) {
            return response()->json( $e->body(), $e->status() );
        } catch( ConnectionConflict $e ) {
            return response()->json( [ 'message' => $e->getMessage() ], 409 );
        } catch( ValidationException $e ) {
            return response()->json( [ 'message' => $e->getMessage(), 'errors' => $e->errors() ], 422 );
        } catch( UniqueConstraintViolationException $e ) {
            // Which unique index was hit matters. When a repeat of this order raced itself, the
            // other request has recorded the reference by now, and its result is the answer.
            // Otherwise a different order took a resource first, and the answer names it (see
            // CONFLICTS) - telling every such case "use a new reference" or "choose a different
            // port" would have the caller give up what it did not need to.
            if( $repeat = $this->answerRepeat( $r, $reference ) ) {
                return $repeat;
            }

            return response()->json( [ 'message' => self::conflictMessage( $e, $reference ) ], 409 );
        }

        Cache::forget( 'admin_home_customers' );

        // logged before the mail, so that the order is on record even when the process ends
        // while the mail server keeps it waiting:
        Log::notice( "Provisioning API: onboarded {$result['customer']->name} (id {$result['customer']->id})"
            . ( $result[ 'link' ] ? " with existing user {$result['user']->username} (id {$result['user']->id}) linked" : '' )
            . ( $reference !== null ? " for reference {$reference}" : '' ) . ' as ' . Auth::user()->username );

        // Events after the commit, never inside it: an onboarding which is rolled back must
        // not have sent the member a welcome email telling them to set a password. A mail
        // which fails is reported in the 201, not as a 500 for an order which has landed - and
        // whose retry would only be answered with the replay.
        $wanted  = $r->boolean( 'user.send_welcome_email', true );
        $welcome = match( true ) {
            $result[ 'link' ] instanceof CustomerToUser => WelcomeEmail::toLinkedUser( $result[ 'link' ], $wanted ),
            $result[ 'user' ] instanceof User           => WelcomeEmail::toNewUser( $result[ 'user' ], $wanted ),
            default                                     => null,
        };

        if( $result[ 'vi' ] ) {
            $this->warnIfIrrdbFilteringButNoIrrdbSourceSet( $result[ 'vi' ]->vlanInterfaces()->firstOrFail() );
        }

        return response()->json( [
            'created'       => true,
            'reference'     => $reference,
            'member'        => [ 'id' => $result[ 'customer' ]->id, 'shortname' => $result[ 'customer' ]->shortname ],
            'user'          => $result[ 'user' ] ? [ 'id' => $result[ 'user' ]->id, 'username' => $result[ 'user' ]->username ] : null,
            'connection'    => $result[ 'vi' ] ? [ 'id' => $result[ 'vi' ]->id ] : null,
            'welcome_email' => $welcome,
            'warnings'      => self::collectAlerts(),
        ], 201 );
    }

    /**
     * The answer to a repeat of an earlier order, if this request is one.
     *
     * Its result when it repeats the same order with a key of the same user; a 409 when its
     * reference was recorded by another order or another user; null when the reference is
     * unknown, or its member no longer exists.
     *
     * @param  StoreOnboarding  $r
     * @param  string|null      $reference
     *
     * @return JsonResponse|null
     */
    private function answerRepeat( StoreOnboarding $r, ?string $reference ): ?JsonResponse
    {
        if( $reference === null ) {
            return null;
        }

        try {
            $replay = ProvisioningReference::replay( $reference, (int)Auth::id(), $r->orderFingerprint() );
        } catch( ReferenceConflict $e ) {
            return response()->json( $e->toArray(), 409 );
        }

        return $replay ? response()->json( $replay ) : null;
    }

    /**
     * What to tell the caller about a unique index which refused its order.
     *
     * @param  UniqueConstraintViolationException  $e
     * @param  string|null                         $reference  the order's
     *
     * @return string
     */
    private static function conflictMessage( UniqueConstraintViolationException $e, ?string $reference ): string
    {
        if( $reference === null && UniqueIndex::violated( $e, 'cust', [ 'shortname' ] ) ) {
            return self::SHORTNAME_CONFLICT_WITHOUT_REFERENCE;
        }

        foreach( self::CONFLICTS as [ $table, $columns, $message ] ) {
            if( UniqueIndex::violated( $e, $table, $columns ) ) {
                return $message;
            }
        }

        return 'Another request took one of the resources of this order while it was being processed. Nothing was '
            . 'created. Check the order and retry with the same reference.';
    }

    /**
     * Do the work. Runs inside the caller's transaction.
     *
     * @param  StoreOnboarding  $r
     * @param  string|null      $reference
     *
     * @return array{customer: Customer, user: User|null, link: CustomerToUser|null, vi: VirtualInterface|null}
     *
     * @throws IpAllocationException
     * @throws ConnectionConflict
     * @throws ValidationException
     */
    private function provision( StoreOnboarding $r, ?string $reference ): array
    {
        // Only ever the validated payload: $r->all() would carry through anything the caller
        // chose to send, and Customer, VirtualInterface and PhysicalInterface all have fillable
        // columns with no rule attached - lastupdatedby, channelgroup, notes among them.
        $validated = $r->validated();

        self::discardAlerts();

        // The connection's switch and VLAN first, before anything else is read or written - see
        // ConnectionController::store(), whose creation of a connection this repeats. Not in
        // createConnection(): by then the member has been created, and a write may read.
        if( isset( $validated[ 'connection' ] ) ) {
            $this->lockSwitches( [ $validated[ 'connection' ][ 'switch' ] ?? null ] );
            Vlan::whereKey( $validated[ 'connection' ][ 'vlanid' ] ?? null )->lockForUpdate()->value( 'id' );
        }

        // `reseller` has no rule for an associate member, so validated() lacks it there;
        // StoreOnboarding has checked it all the same, as POST member does:
        $cust = $this->createCustomer( $validated[ 'member' ], $r->input( 'member.reseller' ) );
        $link = isset( $validated[ 'user' ] ) && $r->linksUser() ? $this->linkUser( $validated[ 'user' ], $cust ) : null;
        $user = isset( $validated[ 'user' ] ) ? ( $link?->user ?? $this->createUser( $validated[ 'user' ], $cust ) ) : null;
        $vi   = isset( $validated[ 'connection' ] ) ? $this->createConnection( $validated[ 'connection' ], $cust ) : null;

        if( $reference !== null ) {
            // One row per kind of thing created - the unique index is (reference, model_type) for
            // exactly this. The member row is what makes a repeat a repeat; the user and
            // connection rows let the replay report them, which matters most in the case
            // references exist for: a caller that timed out and never saw this response. A user
            // linked rather than created is recorded all the same, and reported as one created.
            foreach( [ Customer::class => $cust, User::class => $user, VirtualInterface::class => $vi ] as $type => $model ) {
                if( $model ) {
                    ProvisioningReference::create( [
                        'reference'    => $reference,
                        'model_type'   => $type,
                        'model_id'     => $model->id,
                        'request_hash' => $r->orderFingerprint(),
                        'created_by'   => Auth::id(),
                    ] );
                }
            }
        }

        return [ 'customer' => $cust, 'user' => $user, 'link' => $link, 'vi' => $vi ];
    }

    /**
     * @param  array  $member    the validated member section
     * @param  mixed  $reseller  the member section's reseller, checked
     *
     * @return Customer
     */
    private function createCustomer( array $member, mixed $reseller ): Customer
    {
        $bdetail = CompanyBillingDetail::create( [ 'purchaseOrderRequired' => 0 ] );
        $rdetail = CompanyRegisteredDetail::create( [ 'registeredName' => $member[ 'name' ] ] );

        return Customer::create( array_merge( $member, [
            'reseller'                     => !empty( $member[ 'isResold' ] ) ? $reseller : null,
            'company_registered_detail_id' => $rdetail->id,
            'company_billing_details_id'   => $bdetail->id,
            'creator'                      => Auth::id(),
        ] ) );
    }

    /**
     * @param  array     $input  the validated user section
     * @param  Customer  $cust
     *
     * @return User
     */
    private function createUser( array $input, Customer $cust ): User
    {
        $user = new User;
        $user->creator          = Auth::user()->username;
        // as UserController@store and POST member/{cust}/user make it:
        $user->password         = Hash::make( Str::password( 32 ) );
        $user->name             = $input[ 'name' ];
        $user->authorisedMobile = $input[ 'authorisedMobile' ] ?? null;
        $user->username         = strtolower( (string)$input[ 'username' ] );
        $user->email            = strtolower( (string)$input[ 'email' ] );
        $user->disabled         = ( $input[ 'enabled' ] ?? true ) ? 0 : 1;
        $user->lastupdatedby    = Auth::id();
        $user->custid           = $cust->id;
        $user->save();

        self::link( $user, $cust, (int)$input[ 'privs' ] );

        return $user;
    }

    /**
     * Link an existing user to the member just created, as POST member/{cust}/user/{u} does
     * (PortalUserController::storeLink()): the key owner recorded as the link's creator, the
     * user's default member left as it is. No link to this member can exist yet.
     *
     * The user's row is locked first: a user deleted since the validation is a 422, and one
     * being deleted is waited for rather than linked as the deletion commits.
     *
     * @param  array     $input  the validated user section
     * @param  Customer  $cust
     *
     * @return CustomerToUser
     *
     * @throws ValidationException
     */
    private function linkUser( array $input, Customer $cust ): CustomerToUser
    {
        if( !( $user = User::whereKey( $input[ 'id' ] )->lockForUpdate()->first() ) ) {
            throw ValidationException::withMessages( [ 'user.id' => 'The user was deleted while the order was being '
                . 'processed. Nothing was created.' ] );
        }

        return self::link( $user, $cust, (int)$input[ 'privs' ] )->setRelation( 'user', $user );
    }

    /**
     * The link of a user to the member, created as this API creates links: with the key owner
     * as its creator.
     *
     * @param  User      $user
     * @param  Customer  $cust
     * @param  int       $privs
     *
     * @return CustomerToUser
     */
    private static function link( User $user, Customer $cust, int $privs ): CustomerToUser
    {
        $c2u = new CustomerToUser;
        $c2u->customer_id       = $cust->id;
        $c2u->user_id           = $user->id;
        $c2u->privs             = $privs;
        $c2u->extra_attributes  = [ 'created_by' => [ 'type' => 'api', 'user_id' => Auth::id() ] ];
        $c2u->save();

        return $c2u;
    }

    /**
     * @param  array     $input  the validated connection section
     * @param  Customer  $cust
     *
     * @return VirtualInterface
     *
     * @throws IpAllocationException
     * @throws ConnectionConflict
     */
    private function createConnection( array $input, Customer $cust ): VirtualInterface
    {
        // the member just created, as POST member/{cust}/connection would find it
        if( empty( $input[ 'ignore_member_state' ] ) && ( $error = ConnectionController::memberStateRejection( $cust ) ) ) {
            throw new ConnectionConflict( $error );
        }

        $vlan = Vlan::findOrFail( $input[ 'vlanid' ] );

        // Same gate as ConnectionController, so both entry points accept exactly the same
        // ports - including the check that the port belongs to the switch named:
        if( $error = ConnectionController::switchPortRejection( $input[ 'switch' ] ?? null, $input[ 'switchportid' ] ?? null, $cust->id ) ) {
            throw new IpAllocationException( $error );
        }

        $sp = SwitchPort::findOrFail( $input[ 'switchportid' ] );

        if( $error = ConnectionController::infrastructureRejection( $vlan, $sp ) ) {
            throw new IpAllocationException( $error );
        }

        $vi = VirtualInterface::create( array_merge( $input, [ 'custid' => $cust->id ] ) );

        PhysicalInterface::create( array_merge( $input, [
            'virtualinterfaceid' => $vi->id,
            'status'             => $input[ 'status' ] ?? PhysicalInterface::STATUS_CONNECTED,
            'duplex'             => $input[ 'duplex' ] ?? 'full',
        ] ) );

        $sp->update( [ 'type' => SwitchPort::TYPE_PEERING ] );

        $allocator = new IpAllocator();
        $resolved  = $input;

        foreach( [ false, true ] as $ipv6 ) {
            $field = ( $ipv6 ? 'ipv6' : 'ipv4' ) . 'address';

            $ip = $allocator->claim( $vlan, $input[ $field ] ?? null, $ipv6 );

            $resolved[ $field ] = $ip?->address;
        }

        $vli = new VlanInterface( array_merge( $input, [
            'virtualinterfaceid' => $vi->id,
            'busyhost'           => (bool)( $input[ 'busyhost' ] ?? false ),
        ] ) );

        $ipRequest = Request::create( '/', 'POST', $resolved );

        if( !$this->setIp( $ipRequest, $vlan, $vli, false ) || !$this->setIp( $ipRequest, $vlan, $vli, true ) ) {
            throw new IpAllocationException(
                'An address became unavailable while the connection was being created. Please retry.'
            );
        }

        $vli->save();

        $vi->refresh();
        $this->settleLag( $vi, created: true );

        return $vi;
    }
}
