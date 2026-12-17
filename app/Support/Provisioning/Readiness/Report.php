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

use Carbon\CarbonInterface;

/**
 * The readiness of one member: its checks, and the verdict they add up to.
 *
 * The verdict follows the heaviest status among the checks (Status::weight()):
 *
 *   not_ready             a check failed
 *   pending               none failed, one is pending
 *   unknown               none failed or is pending, one could not be told
 *   ready_with_warnings   only passes, skips and warnings
 *   ready                 only passes and skips
 *
 * `ready` is true for the last two.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning\Readiness
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class Report
{
    /**
     * The verdicts, from the best to the worst.
     */
    public const array VERDICTS = [ 'ready', 'ready_with_warnings', 'unknown', 'pending', 'not_ready' ];

    /**
     * @var list<Check>
     */
    private array $checks = [];

    /**
     * @param  int              $custid
     * @param  CarbonInterface  $generatedAt
     */
    public function __construct(
        public readonly int $custid,
        public readonly CarbonInterface $generatedAt,
    ) {}

    /**
     * Add checks, in the order they are to be reported.
     *
     * @param  Check  ...$checks
     *
     * @return void
     */
    public function add( Check ...$checks ): void
    {
        foreach( $checks as $check ) {
            $this->checks[] = $check;
        }
    }

    /**
     * @return list<Check>
     */
    public function checks(): array
    {
        return $this->checks;
    }

    /**
     * How many checks have each status - every status, with 0 for none.
     *
     * @return array<string,int>
     */
    public function counts(): array
    {
        $counts = array_fill_keys( array_column( Status::cases(), 'value' ), 0 );

        foreach( $this->checks as $check ) {
            $counts[ $check->status->value ]++;
        }

        return $counts;
    }

    /**
     * The verdict: what the heaviest status among the checks makes of the member.
     *
     * @return string one of VERDICTS
     */
    public function verdict(): string
    {
        $heaviest = Status::Skip;

        foreach( $this->checks as $check ) {
            if( $check->status->weight() > $heaviest->weight() ) {
                $heaviest = $check->status;
            }
        }

        return match( $heaviest ) {
            Status::Fail    => 'not_ready',
            Status::Pending => 'pending',
            Status::Unknown => 'unknown',
            Status::Warn    => 'ready_with_warnings',
            default         => 'ready',
        };
    }

    /**
     * Whether the member is ready: `ready` or `ready_with_warnings`.
     *
     * @return bool
     */
    public function ready(): bool
    {
        return in_array( $this->verdict(), [ 'ready', 'ready_with_warnings' ], true );
    }
}
