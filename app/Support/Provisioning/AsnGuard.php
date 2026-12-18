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

use Closure, DateTimeInterface;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

use IXP\Models\Customer;

use IXP\Support\DatabaseLock;
use IXP\Support\DatabaseLockTimeout;

/**
 * The rule for duplicate AS numbers (DuplicateAsn), applied where a member is created, and where
 * a change gives a member an AS number or brings it back while it holds one.
 *
 * The check and the write it allows run under a named database lock per AS number, taken before
 * the write's transaction begins and released after its commit (DatabaseLock). Of two requests
 * for one AS number the second waits, and its check sees the member the first one created. A
 * row lock cannot do this: there is no row yet for a member about to be created, and
 * `cust.autsys` has no index, so a locking read would lock every member - and wait for every
 * transaction which holds one, the IRRDB updates among them.
 *
 * Under `allow`, and for a member without an AS number - an associate member, which has none -
 * there is no check, no lock and no reading of the configuration. The web UI neither checks nor
 * takes the lock: a member it creates is seen once it has been committed, not before.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class AsnGuard
{
    /**
     * The name of the lock of an AS number, without the number (see DatabaseLock).
     */
    public const string LOCK = 'ixpm_provisioning_asn_';

    /**
     * Seconds to wait for another request for the same AS number. Creating a member takes a
     * fraction of that; a request which waits longer is told to retry.
     */
    public const int LOCK_SECONDS = 5;

    /**
     * Create a member under the rule in force.
     *
     * @param  array    $member  the validated member: its `autsys` and `duplicate_asn` are read
     * @param  Closure  $write   creates the member, in a transaction of its own
     * @param  string   $field   the name of `duplicate_asn` in the request, for the advice
     *
     * @return mixed  what the write returns
     *
     * @throws AsnConflict  when the rule refuses the AS number, or another request held it too long
     */
    public static function create( array $member, Closure $write, string $field = 'duplicate_asn' ): mixed
    {
        $asn = self::asn( $member[ 'autsys' ] ?? null );

        if( $asn === null || ( $rule = DuplicateAsn::resolve( $member[ 'duplicate_asn' ] ?? null ) ) === DuplicateAsn::Allow ) {
            return $write();
        }

        return self::guarded( $asn, $rule, $rule === DuplicateAsn::AllowIfLeft, null, $field, $write );
    }

    /**
     * Change a member under the rule in force.
     *
     * Checked are the changes which make the member one more holder of an AS number: another AS
     * number, and coming back - a leave date which has been reached replaced by none, or by one
     * in the future. They are checked as creating the member would be, with one difference: a
     * member coming back with the AS number it has kept since it left is no new holder of it.
     * Members which have left held it alongside it before, and do not count under `refuse`
     * either; only those which have not left do.
     *
     * Any other change - the leave date of a member which is still here, the status, a field
     * unrelated to the AS number - is no new duplicate: it is written as any other change, without
     * a check, a lock or a reading of the configuration, also where the member is one of several
     * with its AS number already.
     *
     * @param  Customer             $cust          the member, as stored
     * @param  array<string,mixed>  $attributes    the validated fields to write
     * @param  mixed                $duplicateAsn  the request's `duplicate_asn`
     * @param  Closure              $write         writes them, in a transaction of its own
     *
     * @return mixed  what the write returns
     *
     * @throws AsnConflict  when the rule refuses the change, or another request held the AS number too long
     */
    public static function update( Customer $cust, array $attributes, mixed $duplicateAsn, Closure $write ): mixed
    {
        $held    = self::asn( $cust->autsys );
        $asn     = array_key_exists( 'autsys', $attributes ) ? self::asn( $attributes[ 'autsys' ] ) : $held;
        $returns = self::hasLeft( $cust->dateleave )
            && !self::hasLeft( array_key_exists( 'dateleave', $attributes ) ? $attributes[ 'dateleave' ] : $cust->dateleave );

        if( $asn === null || ( $asn === $held && !$returns )
            || ( $rule = DuplicateAsn::resolve( $duplicateAsn ) ) === DuplicateAsn::Allow ) {
            return $write();
        }

        return self::guarded( $asn, $rule, $asn === $held || $rule === DuplicateAsn::AllowIfLeft, $cust, 'duplicate_asn', $write );
    }

    /**
     * The check and the write, under the AS number's lock.
     *
     * @param  int            $asn
     * @param  DuplicateAsn   $rule
     * @param  bool           $notLeft  whether only members which have not left count
     * @param  Customer|null  $member   the member being changed, which does not count; null for a new one
     * @param  string         $field
     * @param  Closure        $write
     *
     * @return mixed
     *
     * @throws AsnConflict
     */
    private static function guarded( int $asn, DuplicateAsn $rule, bool $notLeft, ?Customer $member, string $field, Closure $write ): mixed
    {
        $locked = false;

        try {
            return DatabaseLock::hold( self::LOCK . $asn, self::LOCK_SECONDS, function() use ( $asn, $rule, $notLeft, $member, $field, $write, &$locked ) {
                $locked  = true;
                $holders = self::holders( $asn, $notLeft, $member );

                if( $holders->isNotEmpty() ) {
                    throw AsnConflict::inUse( $asn, $rule, $holders, $field, $member !== null );
                }

                return $write();
            } );
        } catch( DatabaseLockTimeout $e ) {
            // a lock the write itself waited for is not this one
            if( $locked ) {
                throw $e;
            }

            throw AsnConflict::locked( $asn, $member !== null );
        }
    }

    /**
     * The members with the AS number, in id order - only those which have not left, if asked,
     * and never the member being changed.
     *
     * Read from the writing connection: a member another request has just committed may not
     * have reached a read replica yet.
     *
     * @param  int            $asn
     * @param  bool           $notLeft
     * @param  Customer|null  $except
     *
     * @return Collection<int,Customer>
     */
    private static function holders( int $asn, bool $notLeft, ?Customer $except ): Collection
    {
        return Customer::query()->useWritePdo()
            ->where( 'cust.autsys', $asn )
            ->when( $except, fn( Builder $q, Customer $c ) => $q->whereKeyNot( $c->getKey() ) )
            ->when( $notLeft, fn( Builder $q ) => $q->notDeleted() )
            ->orderBy( 'cust.id' )
            ->get();
    }

    /**
     * An AS number as validated, or null for none. Read the way the `int` rule read it, so that
     * "64500", " 64500" and "+64500" are the AS number MySQL stores for them.
     *
     * @param  mixed  $value
     *
     * @return int|null
     */
    public static function asn( mixed $value ): ?int
    {
        $asn = filter_var( $value, FILTER_VALIDATE_INT );

        return is_int( $asn ) && $asn > 0 ? $asn : null;
    }

    /**
     * Whether a leave date means that the member has left: Customer::scopeNotDeleted()'s
     * definition - a leave date of today or earlier, in app.timezone - for a value which need
     * not be stored yet.
     *
     * @param  mixed  $dateleave
     *
     * @return bool
     */
    public static function hasLeft( mixed $dateleave ): bool
    {
        return ( $date = self::date( $dateleave ) ) !== null && $date <= now()->format( 'Y-m-d' );
    }

    /**
     * A date column's value as `Y-m-d`, or null.
     *
     * @param  mixed  $value
     *
     * @return string|null
     */
    public static function date( mixed $value ): ?string
    {
        if( $value instanceof DateTimeInterface ) {
            return $value->format( 'Y-m-d' );
        }

        return is_string( $value ) && $value !== '' ? substr( $value, 0, 10 ) : null;
    }
}
