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

/**
 * Provisioning API - UpdateNote request
 *
 * The body of PATCH note/{cn}: any subset of StoreNote's fields, each validated with the rule
 * POST uses for it. A field left out keeps its value and is not validated; null is refused for
 * every field, since none of the columns can be cleared. No rule depends on another field, so
 * the request is not completed with the stored values: a note which does not meet these rules -
 * an empty title written to the database by other means - can still be made private.
 *
 * The web edit dialog always posts title, text and `public` together, and a missing `public`
 * makes the note private. Here `private` changes only when it is sent.
 *
 * A note stays with its member: `custid` and other fields these rules do not name are ignored.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Http\Requests\Api\V4\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class UpdateNote extends StoreNote
{
    /**
     * StoreNote's rules, each applied only to a field which is sent.
     *
     * @return array<string,string>
     */
    #[\Override]
    public function rules(): array
    {
        return array_map( fn( string $rule ): string => 'sometimes|' . $rule, parent::rules() );
    }
}
