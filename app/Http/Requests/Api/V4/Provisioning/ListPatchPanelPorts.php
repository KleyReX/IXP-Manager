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

namespace IXP\Http\Requests\Api\V4\Provisioning;

use IXP\Models\PatchPanelPort;

/**
 * Provisioning API - ListPatchPanelPorts request
 *
 * The filters of GET patch-panel-port: those of GET patch-panel, which apply to the port's
 * panel, and the port's own - the panel, its state, whether it is available for use, the
 * switch port and switch it is cabled to, and the member it is allocated to - plus `limit` and
 * `offset`. All combined with AND; a parameter this endpoint does not know is a 422.
 *
 * `available` is the web UI's "available for use" (PatchPanelPort::$AVAILABLE_STATES), and 0
 * its complement.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Http\Requests\Api\V4\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class ListPatchPanelPorts extends ListPatchPanels
{
    /**
     * Page size when the caller does not ask for one.
     */
    public const int DEFAULT_LIMIT = 100;

    /**
     * Largest page a caller may ask for.
     */
    public const int MAX_LIMIT = 1000;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string,string>
     */
    #[\Override]
    public function rules(): array
    {
        return array_merge( parent::rules(), [
            'patch_panel'   => 'nullable|integer|exists:patch_panel,id',
            'state'         => 'nullable|integer|in:' . implode( ',', array_keys( PatchPanelPort::$STATES ) ),
            'available'     => 'nullable|boolean',
            'switchport'    => 'nullable|integer|exists:switchport,id',
            'switch'        => 'nullable|integer|exists:switch,id',
            'member'        => 'nullable|integer|exists:cust,id',
            'limit'         => 'nullable|integer|min:1|max:' . self::MAX_LIMIT,
            'offset'        => 'nullable|integer|min:0',
        ] );
    }

    /**
     * The page size asked for, or the default.
     *
     * @return int
     */
    public function pageLimit(): int
    {
        return $this->filled( 'limit' ) ? $this->integer( 'limit' ) : self::DEFAULT_LIMIT;
    }

    /**
     * The offset asked for, or 0.
     *
     * @return int
     */
    public function pageOffset(): int
    {
        return $this->integer( 'offset' );
    }
}
