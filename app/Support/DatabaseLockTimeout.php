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

namespace IXP\Support;

use Illuminate\Contracts\Cache\LockTimeoutException;

/**
 * A named database lock which another connection held for longer than the caller would wait
 * (DatabaseLock::hold()).
 *
 * A LockTimeoutException, as Laravel's cache locks throw, so that code which waits for a lock
 * handles a busy one alike whichever kind it is.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class DatabaseLockTimeout extends LockTimeoutException
{
}
