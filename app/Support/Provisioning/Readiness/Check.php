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

namespace IXP\Support\Provisioning\Readiness;

/**
 * One readiness check of one subject: the member, one of its connections, physical interfaces
 * or VLAN interfaces - for one protocol and one route server, where that matters.
 *
 * `id` names the check and is one of ReadinessInspector::CHECKS; `data` has exactly the keys
 * listed there for it. `key` tells the checks of one answer apart.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning\Readiness
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final readonly class Check
{
    /**
     * Where every check comes from in this version: the database of IXP Manager. Nothing is
     * asked of a switch, a route server or any other system.
     */
    public const string SOURCE_DATABASE = 'database';

    /**
     * The kinds of subject a check can be about.
     */
    public const array SUBJECT_TYPES = [ 'member', 'connection', 'physical_interface', 'vlan_interface' ];

    /**
     * @param  string               $id           e.g. `port.status`
     * @param  Status               $status
     * @param  string               $message      what was found, in English - not a stable identifier
     * @param  array<string,mixed>  $data         the fixed keys of the check
     * @param  string               $subjectType  one of SUBJECT_TYPES
     * @param  int                  $subjectId    the id of the member, connection or interface
     * @param  int|null             $protocol     4 or 6 for a check of one protocol
     * @param  int|null             $routerId     the route server, for a check of one
     * @param  string               $source       where the check got its answer from
     */
    public function __construct(
        public string $id,
        public Status $status,
        public string $message,
        public array $data,
        public string $subjectType,
        public int $subjectId,
        public ?int $protocol = null,
        public ?int $routerId = null,
        public string $source = self::SOURCE_DATABASE,
    ) {}

    /**
     * The group of the check: the part of its id before the dot.
     *
     * @return string
     */
    public function group(): string
    {
        return explode( '.', $this->id, 2 )[ 0 ];
    }

    /**
     * What tells this check apart from the others of one answer: the id, then - except for the
     * member itself - the subject, the protocol and the route server, e.g.
     * `route_server.deployed:vlan_interface=77:ipv4:router=6`.
     *
     * @return string
     */
    public function key(): string
    {
        $key = $this->id;

        if( $this->subjectType !== 'member' ) {
            $key .= ":{$this->subjectType}={$this->subjectId}";
        }

        if( $this->protocol !== null ) {
            $key .= ":ipv{$this->protocol}";
        }

        if( $this->routerId !== null ) {
            $key .= ":router={$this->routerId}";
        }

        return $key;
    }
}
