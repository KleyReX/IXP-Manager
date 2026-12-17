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

use Illuminate\Http\JsonResponse;

use IXP\Http\Controllers\Api\V4\Controller;

use IXP\Http\Requests\Api\V4\Provisioning\ShowReadiness;

use IXP\Models\Customer;

use IXP\Support\Provisioning\Presenters\ReadinessPresenter;
use IXP\Support\Provisioning\Readiness\ReadinessInspector;

/**
 * Provisioning API - the readiness of a member
 *
 * Answers "is this member done?" for an ordering system: a verdict, and the checks it rests on
 * (ReadinessInspector). The web UI's nearest equivalent is the member diagnostics
 * (DiagnosticsController), which runs some of the same checks for a person to read - and
 * polls switches and route servers, which this does not.
 *
 * Reads the database only, and writes nothing.
 *
 * @author     KleyReX
 * @category   APIv4
 * @package    IXP\Http\Controllers\Api\V4\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class ReadinessController extends Controller
{
    /**
     * The readiness of a member - 200 whatever the verdict: a member which is not ready is a
     * state, not an error.
     *
     * @param  ShowReadiness       $r          refuses any parameter
     * @param  Customer            $cust
     * @param  ReadinessInspector  $inspector
     *
     * @return JsonResponse
     */
    public function show( ShowReadiness $r, Customer $cust, ReadinessInspector $inspector ): JsonResponse
    {
        return response()->json( [ 'readiness' => ReadinessPresenter::toArray( $inspector->inspect( $cust ) ) ] );
    }
}
