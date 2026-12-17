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

/**
 * A known onboarding reference which another order or another user recorded - answered with 409.
 *
 * Replaying it would hand the caller somebody else's result, as if it were its own. The message is
 * shown to the caller as it stands, so it says what to do instead. toArray() is the answer's
 * body, {message, reason}.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class ReferenceConflict extends RuntimeException
{
    /**
     * `reason`: the reference was recorded by another order or another user's key.
     */
    public const string REASON = 'reference_conflict';

    /**
     * The body of the 409.
     *
     * @return array{message: string, reason: string}
     */
    public function toArray(): array
    {
        return [ 'message' => $this->getMessage(), 'reason' => self::REASON ];
    }
}
