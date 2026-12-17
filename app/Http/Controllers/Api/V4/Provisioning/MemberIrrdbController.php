<?php

namespace IXP\Http\Controllers\Api\V4\Provisioning;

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

use Illuminate\Http\JsonResponse;

use IXP\Http\Controllers\Api\V4\Controller;

use IXP\Models\Customer;

use IXP\Support\Provisioning\Presenters\IrrdbPresenter;

/**
 * Provisioning API - a member's IRRDB data
 *
 * The prefixes and ASNs IXP Manager fetches from a member's IRRDB source with bgpq3 / bgpq4,
 * which the route server filters are built from. The web equivalent is IrrdbController
 * (app/Http/Controllers/Irrdb/IrrdbController.php), whose pages list the entries themselves.
 *
 * @author     KleyReX
 * @category   APIv4
 * @package    IXP\Http\Controllers\Api\V4\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class MemberIrrdbController extends Controller
{
    /**
     * A member's IRRDB data: source, query, and how much is stored since when.
     *
     * Reads only.
     *
     * @param  Customer  $cust
     *
     * @return JsonResponse
     */
    public function show( Customer $cust ): JsonResponse
    {
        return response()->json( [ 'irrdb' => IrrdbPresenter::summary( $cust ) ] );
    }
}
