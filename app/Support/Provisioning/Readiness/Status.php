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

use IXP\Services\Diagnostics\DiagnosticResult;

/**
 * The outcome of one readiness check.
 *
 *   pass     as it should be
 *   warn     works, but somebody should look at it
 *   pending  not done yet, and will be without a change in IXP Manager: the scheduler, a reload
 *            of the route servers, a cross-connect, the join date or the member's side
 *   fail     not done, and will not be until something in IXP Manager is changed
 *   unknown  could not be told from what IXP Manager knows
 *   skip     does not apply to this member
 *
 * The verdict is decided by the heaviest status of all checks: fail, then pending, then
 * unknown, then warn. A skipped check does not count.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning\Readiness
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
enum Status: string
{
    case Pass    = 'pass';
    case Warn    = 'warn';
    case Pending = 'pending';
    case Fail    = 'fail';
    case Unknown = 'unknown';
    case Skip    = 'skip';

    /**
     * The status of a result of one of IXP Manager's diagnostic suites: an error or worse fails,
     * a warning warns, an unknown result is unknown - good, info, debug and trace pass.
     *
     * @param  int  $result  DiagnosticResult::TYPE_*
     *
     * @return self
     */
    public static function fromDiagnostic( int $result ): self
    {
        return match( true ) {
            $result >= DiagnosticResult::TYPE_ERROR     => self::Fail,
            $result >= DiagnosticResult::TYPE_WARN      => self::Warn,
            $result === DiagnosticResult::TYPE_UNKNOWN  => self::Unknown,
            default                                     => self::Pass,
        };
    }

    /**
     * How much the status weighs in the verdict: the heaviest status of all checks decides it.
     *
     * @return int
     */
    public function weight(): int
    {
        return match( $this ) {
            self::Fail      => 5,
            self::Pending   => 4,
            self::Unknown   => 3,
            self::Warn      => 2,
            self::Pass      => 1,
            self::Skip      => 0,
        };
    }
}
