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

use IXP\Support\Provisioning\Readiness\{
    Check,
    Report
};

/**
 * Provisioning API - the readiness of a member
 *
 * What GET member/{cust}/readiness reports: the verdict, how many checks have which status, and
 * every check. The data of a check is built with its fixed keys by ReadinessInspector - never
 * from a model's toArray() - and holds no secret.
 *
 * @author     KleyReX
 * @category   APIv4
 * @package    IXP\Support\Provisioning\Presenters
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class ReadinessPresenter
{
    /**
     * @param  Report  $r
     *
     * @return array<string,mixed>
     */
    public static function toArray( Report $r ): array
    {
        return [
            'custid'        => $r->custid,
            'verdict'       => $r->verdict(),
            'ready'         => $r->ready(),
            'generated_at'  => $r->generatedAt->toIso8601String(),
            'counts'        => $r->counts(),
            'checks'        => array_map( fn( Check $c ) => self::check( $c ), $r->checks() ),
        ];
    }

    /**
     * @param  Check  $c
     *
     * @return array<string,mixed>
     */
    public static function check( Check $c ): array
    {
        return [
            'key'       => $c->key(),
            'id'        => $c->id,
            'group'     => $c->group(),
            'status'    => $c->status->value,
            'source'    => $c->source,
            'subject'   => [ 'type' => $c->subjectType, 'id' => $c->subjectId ],
            'protocol'  => $c->protocol,
            'router'    => $c->routerId,
            'message'   => $c->message,
            'data'      => $c->data,
        ];
    }
}
