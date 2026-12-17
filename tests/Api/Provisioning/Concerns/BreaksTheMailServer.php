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

namespace Tests\Api\Provisioning\Concerns;

use Illuminate\Support\Facades\Mail;

use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/**
 * A mail server which refuses every mail, as one which is down does.
 *
 * The failure comes from the transport, once the mail has been built - so a welcome email has
 * issued its password reset token by then, as it would have in production. Faking the mailer
 * would not get that far.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning\Concerns
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
trait BreaksTheMailServer
{
    /**
     * Make the default mailer one whose transport throws on every mail.
     *
     * @return void
     */
    protected function breakTheMailServer(): void
    {
        Mail::extend( 'provtest-failing', fn() => new class extends AbstractTransport {
            protected function doSend( SentMessage $message ): void
            {
                throw new TransportException( 'Connection refused' );
            }

            public function __toString(): string
            {
                return 'provtest-failing';
            }
        } );

        config( [
            'mail.mailers.provtest-failing' => [ 'transport' => 'provtest-failing' ],
            'mail.default'                  => 'provtest-failing',
        ] );
    }
}
