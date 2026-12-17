<?php

declare(strict_types=1);

namespace IXP\Http\Requests\Api\V4\Provisioning\Concerns;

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

use Illuminate\Http\Exceptions\HttpResponseException;

use IXP\Support\Provisioning\{
    ColumnCharsets,
    UnsupportedCharacters
};

/**
 * Refuse text a database column cannot store before the request is validated: `422` with
 * `reason: unsupported_characters` (UnsupportedCharacters).
 *
 * A request using this declares in storedIn() which column each of its text fields is written
 * to, or compared with. The check runs once the request has been prepared and authorised, and
 * before the validator is built - so before any rule asks the database: a `unique` or `exists`
 * of a field, or a lookup in a hook, would compare the text with a column which cannot hold it,
 * and MySQL 8 may refuse that comparison as it refuses the write. Nothing has been looked up,
 * locked or written by then; the other rules have not run either, and a caller hears of them
 * once the text is fixed.
 *
 * A PATCH completed with the stored values (CompletesPatch) is checked with them. They came out
 * of the same columns, so the check refuses only what was sent.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Http\Requests\Api\V4\Provisioning\Concerns
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
trait RefusesUnstorableText
{
    /**
     * Where the request's text fields go: field => the `table.column`s it is written to or
     * compared with. A field which goes to several columns is refused if one of them cannot
     * store it. Every text field of rules() is here - UnstorableTextParityTest holds a request
     * to it.
     *
     * @return array<string,array<int,string>>
     */
    abstract public static function storedIn(): array;

    /**
     * Refuse text a column cannot store, then build the validator as usual.
     *
     * @return \Illuminate\Contracts\Validation\Validator
     */
    #[\Override]
    protected function getValidatorInstance()
    {
        if( !$this->validator ) {
            $this->refuseUnstorableText();
        }

        return parent::getValidatorInstance();
    }

    /**
     * What a refused request did not do, for the message.
     *
     * @return string
     */
    protected function unchanged(): string
    {
        return $this->isMethod( 'POST' ) ? 'Nothing was created.' : 'Nothing was changed.';
    }

    /**
     * Throw the 422 if a text field holds characters a column it goes to cannot store.
     *
     * @return void
     *
     * @throws HttpResponseException
     */
    private function refuseUnstorableText(): void
    {
        $errors = UnsupportedCharacters::inErrors( $this->all(), static::storedIn(), app( ColumnCharsets::class ) );

        if( $errors ) {
            throw new HttpResponseException( UnsupportedCharacters::response( $errors, $this->unchanged() ) );
        }
    }
}
