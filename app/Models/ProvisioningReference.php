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

namespace IXP\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

use IXP\Support\Provisioning\ReferenceConflict;

/**
 * Links an external system's reference to what it created here - or, for a user, linked.
 *
 * @property int         $id
 * @property string      $reference
 * @property string      $model_type
 * @property int         $model_id
 * @property string|null $request_hash
 * @property int|null    $created_by
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Models
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class ProvisioningReference extends Model
{
    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'provisioning_references';

    /**
     * The sections of an onboarding order.
     *
     * @var array<int,string>
     */
    private const array SECTIONS = [ 'member', 'user', 'connection' ];

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'reference',
        'model_type',
        'model_id',
        'request_hash',
        'created_by',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string,string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'model_id'   => 'integer',
            'created_by' => 'integer',
        ];
    }

    /**
     * The thing this reference produced.
     *
     * @return MorphTo
     */
    public function model(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * The fingerprint of an onboarding request: fingerprint() of its order.
     *
     * The order belongs in the body. A parameter which a client or a proxy adds to the query
     * string of each attempt - a cache buster, a trace id - must not make a repeat a different
     * order, so the query string does not count - except for a section of the order missing
     * from the body: input(), which the request is validated and written from, takes that from
     * the query string, and it is ordered as much as one in the body. ShortCircuitKnownReference
     * and StoreOnboarding both take the fingerprint from here, so that they compare the same
     * thing.
     *
     * @param  Request  $r
     *
     * @return string
     */
    public static function fingerprintOf( Request $r ): string
    {
        $body = $r->isJson() ? $r->json()->all() : $r->request->all();

        return self::fingerprint( $body + Arr::only( $r->query->all(), self::SECTIONS ) );
    }

    /**
     * The fingerprint of an onboarding order: a hash of it without the reference.
     *
     * The reference says that a request is a repeat; the fingerprint says whether it repeats the
     * same order. It is taken from the order as the caller sent it, before validation changes
     * anything, and normalised so that what a client's serialiser may vary does not count: the
     * order of the keys of an object, a number sent as a string or the other way round, a boolean
     * sent as 1 or 0, and a key sent as null or left out. Any other difference is a different
     * order.
     *
     * The member section's `duplicate_asn` does not count either: it says what to do about an
     * AS number in use, not what is ordered. A repeat sent with another value - after the
     * first call's answer was lost, by a caller which then decided to allow a duplicate - is
     * the same order, and learns what the first call created.
     *
     * @param  array  $input
     *
     * @return string
     */
    public static function fingerprint( array $input ): string
    {
        unset( $input[ 'reference' ] );

        if( is_array( $input[ 'member' ] ?? null ) ) {
            unset( $input[ 'member' ][ 'duplicate_asn' ] );
        }

        return hash( 'sha256', serialize( self::normalise( $input ) ) );
    }

    /**
     * @param  mixed  $value
     *
     * @return mixed
     */
    private static function normalise( mixed $value ): mixed
    {
        if( is_array( $value ) ) {
            $out = [];

            foreach( $value as $key => $item ) {
                if( ( $item = self::normalise( $item ) ) !== null ) {
                    $out[ $key ] = $item;
                }
            }

            if( array_is_list( $value ) ) {
                return array_values( $out );
            }

            ksort( $out, SORT_STRING );

            return $out;
        }

        return match( true ) {
            is_bool( $value )                      => $value ? '1' : '0',
            is_int( $value ) || is_float( $value ) => (string)$value,
            default                                => $value,
        };
    }

    /**
     * The answer to a repeated onboarding request: what the first call with this reference
     * created or linked, as far as it still exists.
     *
     * A repeat is answered only if it is one: the same order, from the same user. A reference
     * which another order or another user recorded is refused rather than replayed - the caller
     * would take that order's member for its own. A reference recorded without a fingerprint
     * (`request_hash` is null) is compared by user only.
     *
     * The member is always there - without it there is nothing to replay and null is returned.
     * `user` and `connection` are present when the first call created them (or linked the user)
     * and they still exist. A caller retrying after a timeout never saw the first response, so the
     * replay is the quickest way to the user and the connection the order created: GET
     * member/{cust}/user lists all of a member's users, but not which of them the order created.
     *
     * @param  string    $reference
     * @param  int|null  $owner        the id of the user whose key makes the request
     * @param  string    $fingerprint  the request's fingerprintOf()
     *
     * @return array|null
     *
     * @throws ReferenceConflict
     */
    public static function replay( string $reference, ?int $owner, string $fingerprint ): ?array
    {
        $ref = self::where( 'reference', $reference )
            ->where( 'model_type', Customer::class )
            ->first();

        if( !$ref ) {
            return null;
        }

        if( $ref->created_by !== null && $ref->created_by !== $owner ) {
            throw new ReferenceConflict( 'This reference was recorded by another user\'s API key. Nothing was created. '
                . 'Use a new reference.' );
        }

        if( $ref->request_hash !== null && !hash_equals( $ref->request_hash, $fingerprint ) ) {
            throw new ReferenceConflict( 'This reference was recorded for a different order. Nothing was created. '
                . 'Repeat the original order unchanged to learn its result, or use a new reference for a new order.' );
        }

        if( !( $cust = Customer::find( $ref->model_id ) ) ) {
            return null;
        }

        $out = [
            'created'   => false,
            'reference' => $reference,
            'member'    => [ 'id' => $cust->id, 'shortname' => $cust->shortname ],
        ];

        $ids = self::where( 'reference', $reference )
            ->whereIn( 'model_type', [ User::class, VirtualInterface::class ] )
            ->pluck( 'model_id', 'model_type' );

        if( isset( $ids[ User::class ] ) && ( $user = User::find( $ids[ User::class ] ) ) ) {
            $out[ 'user' ] = [ 'id' => $user->id, 'username' => $user->username ];
        }

        if( isset( $ids[ VirtualInterface::class ] ) && ( $vi = VirtualInterface::find( $ids[ VirtualInterface::class ] ) ) ) {
            $out[ 'connection' ] = [ 'id' => $vi->id ];
        }

        return $out;
    }
}
