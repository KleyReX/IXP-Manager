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

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

use IXP\Http\Controllers\Api\V4\Controller;

use IXP\Http\Requests\Api\V4\Provisioning\UpdateMemberTags;

use IXP\Models\{
    Customer,
    CustomerTag,
    CustomerToCustomerTag
};

use IXP\Support\Provisioning\Presenters\MemberTagPresenter;

/**
 * Provisioning API - Member Tag Controller
 *
 * Lists the member tags (cust_tag), and reads and sets the tags of a member. The tags
 * themselves are reference data and stay in the web UI: nothing here creates, renames or
 * deletes one, and an id which names no tag is refused rather than turned into a new tag.
 *
 * Setting tags mirrors CustomerTagController::link() rather than calling it: that controller
 * answers with a redirect and a flash message. What it writes is reproduced - a removed tag is
 * deleted with the query builder, an added one is created through the CustomerToCustomerTag
 * model, which sets the timestamps and writes the same entry into the `log` table - and
 * MemberTagTest compares the rows both entry points leave behind. Where the web path is unsafe
 * for a machine caller, this one differs on purpose:
 *
 *   - Unknown and duplicate tag ids are a 422. The web validates nothing: an unknown id ends in
 *     a foreign key error, and a duplicate one is skipped.
 *   - Everything happens in one transaction, which first takes a row lock on the member, so two
 *     requests through this API for the same member queue rather than undo each other's work.
 *   - Besides the complete list (`tags`), which is what the web form posts, `add` and `remove`
 *     change single tags without touching the others.
 *   - A change is a change of the member: it moves `updated_at` and sets `lastupdatedby`, so that
 *     GET member?updated_since finds it. The web leaves the member row alone.
 *
 * Internal tags (internal_only) are listed, shown and set like any other, as the web UI does for
 * superusers - the only users this API admits.
 *
 * @see \IXP\Http\Controllers\Customer\CustomerTagController  the web equivalent
 *
 * @author     KleyReX
 * @category   APIv4
 * @package    IXP\Http\Controllers\Api\V4\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class MemberTagController extends Controller
{
    /**
     * List the member tags, so that a caller can map tag names to the ids the other endpoints
     * take. Ordered by `tag`, as the web list orders them.
     *
     * @return JsonResponse
     */
    public function index(): JsonResponse
    {
        $tags = CustomerTag::orderBy( 'tag' )
            ->orderBy( 'id' )
            ->get()
            ->map( fn( CustomerTag $tag ) => MemberTagPresenter::toArray( $tag ) )
            ->values()->all();

        return response()->json( [ 'member_tags' => $tags ] );
    }

    /**
     * Read a member's tags.
     *
     * @param  Customer  $cust
     *
     * @return JsonResponse
     */
    public function show( Customer $cust ): JsonResponse
    {
        return response()->json( [ 'tags' => MemberTagPresenter::ofMember( $cust ) ] );
    }

    /**
     * Set a member's tags: the complete list (`tags`), or single tags to add and to remove.
     *
     * A tag in `add` which the member has already, or one in `remove` which it does not have,
     * changes nothing. A request which changes nothing writes nothing - neither the tags nor the
     * member's `updated_at` - and answers with an empty `changed`.
     *
     * @param  UpdateMemberTags  $r
     * @param  Customer          $cust
     *
     * @return JsonResponse
     */
    public function update( UpdateMemberTags $r, Customer $cust ): JsonResponse
    {
        try {
            [ $cust, $added, $removed ] = DB::transaction( function() use ( $r, $cust ) {
                // the member's row first, before the transaction's first plain read, which fixes
                // the snapshot every later plain read sees - see ContactController::lockMember():
                $cust    = Customer::whereKey( $cust->id )->lockForUpdate()->firstOrFail();
                $current = CustomerToCustomerTag::where( 'customer_id', $cust->id )
                    ->pluck( 'customer_tag_id' )->map( fn( $id ) => (int)$id )->all();

                if( $r->exists( 'tags' ) ) {
                    $field   = 'tags';
                    $added   = array_diff( $r->ids( 'tags' ), $current );
                    $removed = array_diff( $current, $r->ids( 'tags' ) );
                } else {
                    $field   = 'add';
                    $added   = array_diff( $r->ids( 'add' ), $current );
                    $removed = array_intersect( $current, $r->ids( 'remove' ) );
                }

                sort( $added );
                sort( $removed );

                $this->assertTagsExist( $added, $field );

                if( $removed ) {
                    // as link() does, with the query builder; the member first, so that the
                    // webhooks' MassDeleteWatcher knows whose tags these are
                    CustomerToCustomerTag::where( 'customer_id', $cust->id )
                        ->whereIn( 'customer_tag_id', $removed )->delete();
                }

                foreach( $added as $id ) {
                    CustomerToCustomerTag::create( [ 'customer_tag_id' => $id, 'customer_id' => $cust->id ] );
                }

                if( $added || $removed ) {
                    $cust->lastupdatedby = Auth::id();
                    $cust->touch();
                }

                return [ $cust, $added, $removed ];
            }, attempts: 3 );
        } catch( UniqueConstraintViolationException ) {
            // The API serialises its own changes of a member's tags on the row lock above, but
            // the web UI takes no lock: a tag it sets between our read of the member's tags and
            // our insert collides with the primary key of cust_to_cust_tag. The transaction has
            // been rolled back, so nothing of this request was written.
            return response()->json( [
                'message'   => 'Another request changed the tags of this member at the same time. Nothing was changed. '
                    . 'Read them again and retry.',
                'reason'    => 'concurrent_change',
            ], 409 );
        }

        if( $added || $removed ) {
            Log::notice( 'Provisioning API: changed the tags of ' . config( 'ixp_fe.lang.customer.one' )
                . " {$cust->name} (id {$cust->id}): added " . ( implode( ', ', $added ) ?: 'none' )
                . '; removed ' . ( implode( ', ', $removed ) ?: 'none' ) . ' as ' . Auth::user()->username );
        }

        return response()->json( [
            'tags'      => MemberTagPresenter::ofMember( $cust->load( 'tags' ) ),
            'changed'   => $added || $removed ? [ 'tags' ] : [],
        ] );
    }

    /**
     * Refuse tags which no longer exist.
     *
     * Validation found them, but a tag deleted in the web UI since would make the insert fail on
     * the foreign key - a 500. Read with a shared lock, which also keeps the tags from being
     * deleted until this transaction ends.
     *
     * @param  array<int,int>  $ids
     * @param  string          $field  the field to report a missing tag under
     *
     * @return void
     *
     * @throws ValidationException
     */
    private function assertTagsExist( array $ids, string $field ): void
    {
        if( $ids === [] ) {
            return;
        }

        $found   = CustomerTag::whereIn( 'id', $ids )->sharedLock()->pluck( 'id' )->map( fn( $id ) => (int)$id )->all();
        $missing = array_values( array_diff( $ids, $found ) );

        if( $missing ) {
            throw ValidationException::withMessages( [
                $field => 'Tag ' . implode( ', ', $missing ) . ' no longer exists. Nothing was changed.',
            ] );
        }
    }
}
