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

namespace IXP\Support\Provisioning\Presenters;

use IXP\Models\{
    Customer,
    CustomerTag
};

/**
 * Provisioning API - representation of a member tag (cust_tag)
 *
 * An explicit field list rather than the model's toArray(): the response shape is a contract
 * with the caller and must not change because a column was added.
 *
 * `internal_only` is always reported and never filtered on: only superusers reach this API, and
 * the web UI shows them internal tags as well.
 *
 * @author     KleyReX
 * @category   APIv4
 * @package    IXP\Support\Provisioning\Presenters
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class MemberTagPresenter
{
    /**
     * A tag as GET member-tag lists it.
     *
     * @param  CustomerTag  $tag
     *
     * @return array<string,mixed>
     */
    public static function toArray( CustomerTag $tag ): array
    {
        return [
            'id'            => (int)$tag->id,
            'tag'           => $tag->tag,
            'display_as'    => $tag->display_as,
            'description'   => $tag->description,
            'internal_only' => (bool)$tag->internal_only,
            'created_at'    => $tag->created_at?->toIso8601String(),
            'updated_at'    => $tag->updated_at?->toIso8601String(),
        ];
    }

    /**
     * A tag as a member's `tags` list shows it.
     *
     * Enough to tell the tags apart and to send the ids back; the rest is one GET member-tag away.
     *
     * @param  CustomerTag  $tag
     *
     * @return array<string,mixed>
     */
    public static function summary( CustomerTag $tag ): array
    {
        return [
            'id'            => (int)$tag->id,
            'tag'           => $tag->tag,
            'display_as'    => $tag->display_as,
            'internal_only' => (bool)$tag->internal_only,
        ];
    }

    /**
     * The tags of a member, ordered by id.
     *
     * Reads the `tags` relation: eager load it when presenting a list of members.
     *
     * @param  Customer  $cust
     *
     * @return array<int,array<string,mixed>>
     */
    public static function ofMember( Customer $cust ): array
    {
        return $cust->tags->sortBy( 'id' )
            ->map( fn( CustomerTag $tag ) => self::summary( $tag ) )
            ->values()->all();
    }
}
