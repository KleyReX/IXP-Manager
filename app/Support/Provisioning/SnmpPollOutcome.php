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

use IXP\Models\SwitchPort;

/**
 * What an SNMP poll of a switch's ports found, sorted out of the result of
 * Switcher::snmpPollSwitchPorts() - which marks each port new, found, or in the database only:
 *
 *   new         interfaces the poll added as ports - unsaved models on a dry run
 *   changed     ports whose name (ifDescr) or ifName the poll changed, with what they were
 *   missing     ports with an ifIndex the switch did not report - left as they are; the poll
 *               never deletes nor deactivates a port
 *   duplicates  ports with the ifIndex of another port of the switch, which the poll updated in
 *               their stead (see issue #840)
 *   manual      ports without an ifIndex - added by hand, never polled
 *
 * and what is worth a look, as warnings: missing ports, duplicates, a new port with the name of
 * a missing one - the switch may have renumbered its interfaces - and a new port with the name
 * of one added by hand. None of it stops the poll, which goes on as the scheduled one does.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class SnmpPollOutcome
{
    /**
     * The columns whose change is reported, by the field which shows them.
     */
    public const array NAMES = [
        'name'      => 'name',
        'if_name'   => 'ifName',
    ];

    /**
     * @param  int                                                           $seen        interfaces of the types polled
     * @param  array<int,SwitchPort>                                         $new
     * @param  array<int,array{port: SwitchPort, previous: array<string,mixed>}>  $changed
     * @param  array<int,SwitchPort>                                         $missing
     * @param  array<int,array{port: SwitchPort, kept: SwitchPort}>          $duplicates
     * @param  array<int,SwitchPort>                                         $manual
     */
    private function __construct(
        public readonly int $seen,
        public readonly array $new,
        public readonly array $changed,
        public readonly array $missing,
        public readonly array $duplicates,
        public readonly array $manual,
    ) {
    }

    /**
     * Sort out the result of Switcher::snmpPollSwitchPorts().
     *
     * @param  array<int|string,mixed>  $result  the result, indexed by ifIndex - negative for
     *                                           the ports in the database only
     * @param  bool                     $saved   whether the poll saved what it found; if not, a
     *                                           change is still pending on the model
     *
     * @return self
     */
    public static function fromResult( array $result, bool $saved ): self
    {
        $seen = $new = $changed = $db = [];

        foreach( $result as $index => $entry ) {
            if( !is_array( $entry ) || !( ( $sp = $entry[ 'port' ] ?? null ) instanceof SwitchPort ) ) {
                continue;
            }

            switch( $entry[ 'bullet' ] ?? null ) {
                case 'new':
                    $seen[ $index ] = $sp;
                    $new[]          = $sp;
                    break;

                case 'db':
                    $db[] = $sp;
                    break;

                default:
                    $seen[ $index ] = $sp;

                    if( $previous = self::previous( $sp, $saved ) ) {
                        $changed[] = [ 'port' => $sp, 'previous' => $previous ];
                    }
            }
        }

        $missing = $duplicates = $manual = [];

        foreach( $db as $sp ) {
            if( $sp->ifIndex === null ) {
                $manual[] = $sp;
            } else if( isset( $seen[ $sp->ifIndex ] ) ) {
                $duplicates[] = [ 'port' => $sp, 'kept' => $seen[ $sp->ifIndex ] ];
            } else {
                $missing[] = $sp;
            }
        }

        return new self( count( $seen ), $new, $changed, $missing, $duplicates, $manual );
    }

    /**
     * What the poll found worth a look, one line each - see the class comment.
     *
     * @param  bool  $dryRun
     *
     * @return array<int,string>
     */
    public function warnings( bool $dryRun ): array
    {
        $warnings = [];

        if( $this->seen === 0 ) {
            $warnings[] = 'The switch reported no interface of the types polled (IXP_SNMP_ALLOWED_INTERFACE_TYPES). '
                . 'Its SNMP view may be restricted.';
        }

        if( $this->missing ) {
            $assigned   = count( array_filter( $this->missing, fn( SwitchPort $sp ) => $sp->physicalInterface !== null ) );
            $warnings[] = 'Not reported by the switch, and left as they are (see missing): ' . count( $this->missing )
                . ( count( $this->missing ) === 1 ? ' port' : ' ports' )
                . ( $assigned ? ", {$assigned} of them assigned to a connection." : '.' );
        }

        foreach( $this->duplicates as [ 'port' => $sp, 'kept' => $kept ] ) {
            $warnings[] = "Port {$sp->name} (id {$sp->id}) has ifIndex {$sp->ifIndex}, as port {$kept->name} (id {$kept->id}) "
                . 'has, which the poll ' . ( $dryRun ? 'would update' : 'updated' ) . ' in its stead. It was left as it is.';
        }

        foreach( $this->new as $sp ) {
            foreach( $this->missing as $old ) {
                if( !self::sameName( $sp, $old ) ) {
                    continue;
                }

                $warning = "Interface {$sp->name} is reported under ifIndex {$sp->ifIndex} now, while port {$old->id} with "
                    . "its name and ifIndex {$old->ifIndex} is no longer reported: the switch may have renumbered its "
                    . 'interfaces. ' . ( $dryRun ? "The poll would add it as a new port and leave port {$old->id} as it is."
                        : "The poll added it as port {$sp->id} and left port {$old->id} as it is." );

                if( $pi = $old->physicalInterface ) {
                    $warning .= " Port {$old->id} is assigned to connection {$pi->virtualinterfaceid}: move its physical "
                        . "interface to the new port (POST physical-interface/{$pi->id}/move).";
                }

                $warnings[] = $warning;
            }

            foreach( $this->manual as $placeholder ) {
                if( self::sameName( $sp, $placeholder ) ) {
                    $warnings[] = "New port {$sp->name} (ifIndex {$sp->ifIndex}) has the name of port {$placeholder->id}, "
                        . 'which has no ifIndex - a port added by hand. Both are kept.';
                }
            }
        }

        return $warnings;
    }

    /**
     * The values a port's names had before the poll changed them, by field - empty if it did
     * not change them.
     *
     * @param  SwitchPort  $sp
     * @param  bool        $saved
     *
     * @return array<string,mixed>
     */
    private static function previous( SwitchPort $sp, bool $saved ): array
    {
        $previous = [];

        foreach( self::NAMES as $field => $column ) {
            if( $saved && $sp->wasChanged( $column ) ) {
                $previous[ $field ] = $sp->getPrevious()[ $column ] ?? null;
            } else if( !$saved && $sp->isDirty( $column ) ) {
                $previous[ $field ] = $sp->getOriginal( $column );
            }
        }

        return $previous;
    }

    /**
     * Whether two ports share a name or an ifName which is not empty.
     *
     * @param  SwitchPort  $a
     * @param  SwitchPort  $b
     *
     * @return bool
     */
    private static function sameName( SwitchPort $a, SwitchPort $b ): bool
    {
        foreach( self::NAMES as $column ) {
            if( trim( (string)$a->$column ) !== '' && (string)$a->$column === (string)$b->$column ) {
                return true;
            }
        }

        return false;
    }
}
