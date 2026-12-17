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

use RuntimeException;

use IXP\Models\Customer;

use IXP\Support\Provisioning\Presenters\MemberPresenter;

/**
 * A member refused by the rule for duplicate AS numbers (DuplicateAsn), or one whose AS number
 * another request is working on - answered with 409.
 *
 * Thrown before anything is written. toArray() is the answer's body:
 *
 *   asn_in_use  {message, reason, autsys, duplicate_asn, members}: the AS number is held by
 *               the members listed, which the rule in force (`duplicate_asn`) counts
 *   asn_locked  {message, reason}: another request for the AS number did not finish in time
 *
 * The members are listed with the fields a caller needs to decide between bringing one back
 * and creating a second member; GET member/{cust} has the rest. `left` is DuplicateAsn's "has
 * left": a leave date of today or earlier. The dates are the member representation's - null for
 * one MySQL stored as 0000-00-00, which counts as a leave date passed.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class AsnConflict extends RuntimeException
{
    /**
     * `reason`: other members hold the AS number.
     */
    public const string IN_USE = 'asn_in_use';

    /**
     * `reason`: another request for the AS number held its lock for too long.
     */
    public const string LOCKED = 'asn_locked';

    /**
     * @param  array<string,mixed>  $body
     */
    private function __construct( private readonly array $body )
    {
        parent::__construct( (string)$body[ 'message' ] );
    }

    /**
     * Other members hold the AS number.
     *
     * @param  int                   $asn
     * @param  DuplicateAsn          $rule     the rule in force
     * @param  iterable<Customer>    $holders  the members the rule counts, in id order
     * @param  string                $field    the name of `duplicate_asn` in the request
     * @param  bool                  $change   a member was to be changed, not created
     *
     * @return self
     */
    public static function inUse( int $asn, DuplicateAsn $rule, iterable $holders, string $field, bool $change = false ): self
    {
        $members = [];

        foreach( $holders as $c ) {
            $members[] = [
                'id'        => (int)$c->id,
                'name'      => $c->name,
                'shortname' => $c->shortname,
                'type'      => $c->type === null ? null : (int)$c->type,
                'status'    => $c->status === null ? null : (int)$c->status,
                'autsys'    => (int)$c->autsys,
                'datejoin'  => MemberPresenter::date( $c->datejoin ),
                'dateleave' => MemberPresenter::date( $c->dateleave ),
                'left'      => AsnGuard::hasLeft( $c->dateleave ),
            ];
        }

        $names = array_map( fn( array $m ): string => "{$m['name']} (id {$m['id']}"
            . ( $m[ 'left' ] ? ', left' . ( $m[ 'dateleave' ] !== null ? " on {$m['dateleave']}" : '' ) : '' ) . ')', $members );

        $advice = $change
            ? 'Nothing was changed. To make the change all the same'
            : 'Nothing was created. To create the member with this AS number all the same';

        return new self( [
            'message'       => "AS{$asn} is used by " . self::enumerate( $names ) . " already. {$advice}, send {$field}: "
                . DuplicateAsn::Allow->value . '.',
            'reason'        => self::IN_USE,
            'autsys'        => $asn,
            'duplicate_asn' => $rule->value,
            'members'       => $members,
        ] );
    }

    /**
     * Another request for the AS number did not finish in time. Nothing is known about the AS
     * number yet: the check is the other request's until it has finished.
     *
     * @param  int   $asn
     * @param  bool  $change  a member was to be changed, not created
     *
     * @return self
     */
    public static function locked( int $asn, bool $change = false ): self
    {
        return new self( [
            'message' => "Another request for AS{$asn} is being processed. Nothing was " . ( $change ? 'changed' : 'created' )
                . '. Retry the request.',
            'reason'  => self::LOCKED,
        ] );
    }

    /**
     * The 409 body.
     *
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        return $this->body;
    }

    /**
     * "a", "a and b", "a, b and c".
     *
     * @param  array<int,string>  $items
     *
     * @return string
     */
    private static function enumerate( array $items ): string
    {
        $last = array_pop( $items );

        return $items ? implode( ', ', $items ) . ' and ' . $last : (string)$last;
    }
}
