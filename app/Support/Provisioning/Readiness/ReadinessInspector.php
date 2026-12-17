<?php

namespace IXP\Support\Provisioning\Readiness;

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

use Closure, LogicException, Log, Throwable;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

use IXP\Models\{
    Customer,
    CustomerToUser,
    PhysicalInterface,
    User,
    VirtualInterface,
    VlanInterface
};

use IXP\Services\Diagnostics\DiagnosticResult;
use IXP\Services\Diagnostics\Suites\VirtualInterfaceDiagnosticSuite;

use IXP\Support\Provisioning\AsnGuard;
use IXP\Support\Provisioning\Presenters\MemberPresenter;

use OSS_SNMP\MIBS\Iface;

/**
 * Whether a member is ready - set up completely in IXP Manager - and if not, what is missing.
 *
 * Reads the database only, and writes nothing: no switch, route server or other system is
 * asked, and nothing is locked. The checks call what IXP Manager decides these things with
 * rather than restating it - the member predicates of Customer, MemberPresenter's `is_current`,
 * the checks of VirtualInterfaceDiagnosticSuite.
 *
 * Every check has an id from CHECKS and exactly the data keys listed there. A check which
 * applies to connections, interfaces or VLAN interfaces is reported once per subject; where a
 * member has none, once for the member, skipped - so that every id is in every answer. A check
 * which fails with an exception is reported as unknown, and the exception is logged.
 *
 * Everything the checks read is loaded up front, so that the number of queries does not grow
 * with the number of connections.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    IXP\Support\Provisioning\Readiness
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
final class ReadinessInspector
{
    /**
     * The checks, in the order they are reported, with the keys of their data.
     */
    public const array CHECKS = [
        'member.current'        => [ 'is_current', 'has_left', 'left', 'datejoin', 'dateleave' ],
        'member.status'         => [ 'status' ],
        'member.type'           => [ 'type', 'connections_expected' ],
        'member.asn'            => [ 'autsys' ],
        'member.contact'        => [ 'missing' ],
        'users.enabled'         => [ 'users', 'peeringdb_oauth' ],
        'users.admin'           => [ 'admins' ],
        'connection.present'    => [ 'connections', 'with_physical_interface', 'with_vlan_interface' ],
        'connection.config'     => [ 'findings' ],
        'port.status'           => [ 'status', 'speed', 'switch', 'switch_name', 'switchport', 'switchport_name', 'fanout_physical_interface' ],
        'port.link'             => [ 'ifAdminStatus', 'ifOperStatus', 'ifHighSpeed', 'speed', 'lastSnmpPoll' ],
        'addresses.ip'          => [ 'vlan', 'vlan_name', 'enabled', 'address', 'hostname' ],
        'addresses.mac'         => [ 'vlan', 'mac_count' ],
    ];

    /**
     * What a check which threw an exception says. The exception is in the log.
     */
    public const string UNEVALUATED = 'This check could not be evaluated - the IXP Manager log says why.';

    /**
     * The member's readiness.
     *
     * @param  Customer  $cust
     *
     * @return Report
     */
    public function inspect( Customer $cust ): Report
    {
        $c = $this->load( $cust );

        $report = new Report( $c->id, now() );

        $report->add( ...$this->member( $c ) );
        $report->add( ...$this->users( $c ) );

        if( $c->typeAssociate() ) {
            foreach( array_keys( self::CHECKS ) as $id ) {
                if( !in_array( explode( '.', $id )[ 0 ], [ 'member', 'users' ], true ) ) {
                    $report->add( $this->skip( $id, $c, 'Associate members have no connections.' ) );
                }
            }

            return $report;
        }

        $vis  = $c->virtualInterfaces->sortBy( 'id' )->values();
        $pis  = $vis->flatMap( fn( VirtualInterface $vi ) => $vi->physicalInterfaces->sortBy( 'id' )->values() );
        $vlis = $vis->flatMap( fn( VirtualInterface $vi ) => $vi->vlanInterfaces->sortBy( 'id' )->values() );

        $report->add( ...$this->connections( $c, $vis ) );
        $report->add( ...$this->ports( $c, $pis ) );
        $report->add( ...$this->addresses( $c, $vlis ) );

        return $report;
    }

    /**
     * The member afresh, with `is_current` evaluated by the database (MemberPresenter) and
     * everything the checks read.
     *
     * @param  Customer  $cust
     *
     * @return Customer
     */
    private function load( Customer $cust ): Customer
    {
        return MemberPresenter::withIsCurrent( Customer::query() )
            ->with( [
                'customerToUser.user',
                'virtualInterfaces.physicalInterfaces.switchPort.switcher.infrastructureModel',
                'virtualInterfaces.vlanInterfaces' => fn( $q ) => $q->withCount( 'layer2addresses' ),
                'virtualInterfaces.vlanInterfaces.vlan',
                'virtualInterfaces.vlanInterfaces.ipv4address',
                'virtualInterfaces.vlanInterfaces.ipv6address',
            ] )
            ->findOrFail( $cust->id );
    }

    // ---- member ---------------------------------------------------------------------------

    /**
     * @param  Customer  $c
     *
     * @return list<Check>
     */
    private function member( Customer $c ): array
    {
        return [
            $this->check( 'member.current', $c, function() use( $c ) {
                $data = [
                    'is_current'    => MemberPresenter::isCurrent( $c ),
                    'has_left'      => $c->hasLeft(),
                    'left'          => AsnGuard::hasLeft( $c->dateleave ),
                    'datejoin'      => MemberPresenter::date( $c->datejoin ),
                    'dateleave'     => MemberPresenter::date( $c->dateleave ),
                ];

                return match( true ) {
                    $data[ 'datejoin' ] === null    => [ Status::Fail, 'The member has no join date, so it is not current.', $data ],
                    $data[ 'left' ]                 => [ Status::Fail, "The member has left: its leave date is {$data['dateleave']}.", $data ],
                    !$data[ 'is_current' ]          => [ Status::Pending, "The member is not current yet: it joins on {$data['datejoin']}.", $data ],
                    $data[ 'has_left' ]             => [ Status::Warn, "The member is current, but leaves on {$data['dateleave']}.", $data ],
                    default                         => [ Status::Pass, 'The member is current.', $data ],
                };
            } ),

            $this->check( 'member.status', $c, function() use( $c ) {
                $data = [ 'status' => $c->status ];

                return match( true ) {
                    $c->statusNormal()          => [ Status::Pass, 'The status of the member is normal.', $data ],
                    $c->statusNotConnected()    => [ Status::Pending, 'The status of the member is "not connected" - it is set to normal once the member is connected.', $data ],
                    $c->statusSuspended()       => [ Status::Fail, 'The member is suspended.', $data ],
                    default                     => [ Status::Unknown, 'The status of the member is unknown to IXP Manager.', $data ],
                };
            } ),

            $this->check( 'member.type', $c, function() use( $c ) {
                $data = [ 'type' => $c->type, 'connections_expected' => !$c->typeAssociate() ];

                return match( true ) {
                    $c->typeFull(), $c->typeProBono()   => [ Status::Pass, "The member is a {$c->type()} member.", $data ],
                    $c->typeAssociate()                 => [ Status::Pass, 'The member is an associate member, which has no connections.', $data ],
                    $c->typeInternal()                  => [ Status::Warn, 'The member is an internal member, used for infrastructure of the exchange.', $data ],
                    default                             => [ Status::Unknown, 'The type of the member is unknown to IXP Manager.', $data ],
                };
            } ),

            $this->check( 'member.asn', $c, function() use( $c ) {
                $data = [ 'autsys' => $c->autsys === null ? null : (int)$c->autsys ];

                return match( true ) {
                    $c->typeAssociate()     => [ Status::Skip, 'Associate members need no AS number.', $data ],
                    $c->autsys > 0          => [ Status::Pass, "The member has an AS number: AS{$c->autsys}.", $data ],
                    default                 => [ Status::Fail, 'The member has no AS number.', $data ],
                };
            } ),

            $this->check( 'member.contact', $c, function() use( $c ) {
                $missing = array_values( array_filter( [ 'peeringemail', 'nocemail' ], fn( string $f ) => trim( (string)$c->$f ) === '' ) );
                $data    = [ 'missing' => $missing ];

                return match( true ) {
                    $c->typeAssociate() => [ Status::Skip, 'Associate members do not peer.', $data ],
                    $missing === []     => [ Status::Pass, 'The member has a peering and a NOC email address.', $data ],
                    default             => [ Status::Warn, 'The member has no ' . implode( ' and no ', $missing ) . '.', $data ],
                };
            } ),
        ];
    }

    // ---- users ----------------------------------------------------------------------------

    /**
     * Users are those linked to the member (customer_to_users) - not those whose default member
     * it is.
     *
     * @param  Customer  $c
     *
     * @return list<Check>
     */
    private function users( Customer $c ): array
    {
        $links = $c->customerToUser->sortBy( 'user_id' )->values();

        $enabled = $this->check( 'users.enabled', $c, function() use( $c, $links ) {
            $users = $links->map( fn( CustomerToUser $l ) => [
                'user_id'           => (int)$l->user_id,
                'privs'             => (int)$l->privs,
                'enabled'           => $l->user !== null && !$l->user->disabled,
                'last_login_date'   => $l->last_login_date?->toIso8601String(),
            ] )->all();

            $data = [
                'users'             => $users,
                'peeringdb_oauth'   => config( 'auth.peeringdb.enabled' ) && $c->peeringdb_oauth,
            ];

            $n = count( array_filter( $users, fn( array $u ) => $u[ 'enabled' ] ) );

            return match( true ) {
                $n > 0                      => [ Status::Pass, "{$n} enabled user(s) can log in for the member.", $data ],
                $data[ 'peeringdb_oauth' ]  => [ Status::Warn, 'No enabled user is linked to the member, but its users can log in with PeeringDB.', $data ],
                default                     => [ Status::Fail, 'No enabled user is linked to the member.', $data ],
            };
        } );

        $admin = $this->check( 'users.admin', $c, function() use( $links, $enabled ) {
            $n    = $links->filter( fn( CustomerToUser $l ) => $l->user !== null && !$l->user->disabled && $l->privs >= User::AUTH_CUSTADMIN )->count();
            $data = [ 'admins' => $n ];

            return match( true ) {
                $enabled->status !== Status::Pass   => [ Status::Skip, 'The member has no enabled user.', $data ],
                $n > 0                              => [ Status::Pass, "{$n} enabled user(s) can administer the member's users.", $data ],
                default                             => [ Status::Warn, 'No enabled user can administer the member\'s users.', $data ],
            };
        } );

        return [ $enabled, $admin ];
    }

    // ---- connections ----------------------------------------------------------------------

    /**
     * @param  Customer                                 $c
     * @param  Collection<int,VirtualInterface>         $vis
     *
     * @return list<Check>
     */
    private function connections( Customer $c, Collection $vis ): array
    {
        $checks = [
            $this->check( 'connection.present', $c, function() use( $vis ) {
                $data = [
                    'connections'               => $vis->count(),
                    'with_physical_interface'   => $vis->filter( fn( VirtualInterface $vi ) => $vi->physicalInterfaces->isNotEmpty() )->count(),
                    'with_vlan_interface'       => $vis->filter( fn( VirtualInterface $vi ) => $vi->vlanInterfaces->isNotEmpty() )->count(),
                ];

                $complete = $vis->filter( fn( VirtualInterface $vi ) => $vi->physicalInterfaces->isNotEmpty() && $vi->vlanInterfaces->isNotEmpty() )->count();

                return $complete > 0
                    ? [ Status::Pass, "{$complete} connection(s) with a port and a VLAN interface.", $data ]
                    : [ Status::Fail, 'The member has no connection with a port and a VLAN interface.', $data ];
            } ),
        ];

        if( $vis->isEmpty() ) {
            return array_merge( $checks, [ $this->skip( 'connection.config', $c, 'The member has no connection.' ) ] );
        }

        foreach( $vis as $vi ) {
            $checks[] = $this->check( 'connection.config', $c, fn() => $this->connectionConfig( $vi ), 'connection', $vi->id );
        }

        return $checks;
    }

    /**
     * The checks of VirtualInterfaceDiagnosticSuite which read nothing but the connection and its
     * interfaces: port types, LAG, LAG speeds, trunk and MTU - the worst decides. Its other two
     * (sameSwitch(), lagName()) query the database for every connection, and what they look for
     * is refused when a connection is written.
     *
     * @param  VirtualInterface  $vi
     *
     * @return array{0: Status, 1: string, 2: array<string,mixed>}
     */
    private function connectionConfig( VirtualInterface $vi ): array
    {
        $suite = new VirtualInterfaceDiagnosticSuite( $vi );

        $results = [
            $suite->portType( $vi ),
            $suite->lag( $vi ),
            $suite->lagSpeeds( $vi ),
            $suite->trunk( $vi ),
            $suite->mtu( $vi ),
        ];

        $status   = Status::Pass;
        $findings = [];

        foreach( $results as $r ) {
            /** @var DiagnosticResult $r */
            $s = Status::fromDiagnostic( $r->result );

            if( $s !== Status::Pass ) {
                $findings[] = [ 'status' => $s->value, 'name' => trim( preg_replace( '/\s+/', ' ', $r->name ) ?? $r->name ) ];
            }

            if( $s->weight() > $status->weight() ) {
                $status = $s;
            }
        }

        return [
            $status,
            $findings === [] ? 'The configuration of the connection is consistent.' : 'The configuration of the connection needs attention: ' . implode( '; ', array_column( $findings, 'name' ) ) . '.',
            [ 'findings' => $findings ],
        ];
    }

    // ---- ports ----------------------------------------------------------------------------

    /**
     * @param  Customer                             $c
     * @param  Collection<int,PhysicalInterface>    $pis
     *
     * @return list<Check>
     */
    private function ports( Customer $c, Collection $pis ): array
    {
        if( $pis->isEmpty() ) {
            return [
                $this->skip( 'port.status', $c, 'The member has no physical interface.' ),
                $this->skip( 'port.link', $c, 'The member has no physical interface.' ),
            ];
        }

        $checks = [];

        foreach( $pis as $pi ) {
            $checks[] = $this->check( 'port.status', $c, fn() => $this->portStatus( $pi ), 'physical_interface', $pi->id );
        }

        foreach( $pis as $pi ) {
            $checks[] = $this->check( 'port.link', $c, fn() => $this->portLink( $pi ), 'physical_interface', $pi->id );
        }

        return $checks;
    }

    /**
     * The status of the physical interface in IXP Manager.
     *
     * @param  PhysicalInterface  $pi
     *
     * @return array{0: Status, 1: string, 2: array<string,mixed>}
     */
    private function portStatus( PhysicalInterface $pi ): array
    {
        $sp = $pi->switchPort;

        $data = [
            'status'                    => $pi->status,
            'speed'                     => $pi->speed,
            'switch'                    => $sp?->switchid,
            'switch_name'               => $sp?->switcher?->name,
            'switchport'                => $pi->switchportid,
            'switchport_name'           => $sp?->name,
            'fanout_physical_interface' => $pi->fanout_physical_interface_id,
        ];

        $state = PhysicalInterface::$STATES[ $pi->status ] ?? null;

        return match( true ) {
            $sp === null                                    => [ Status::Fail, 'The physical interface is on no switch port.', $data ],
            $pi->statusConnected()                          => [ Status::Pass, 'The physical interface is connected.', $data ],
            in_array( (int)$pi->status, [ PhysicalInterface::STATUS_QUARANTINE, PhysicalInterface::STATUS_XCONNECT,
                PhysicalInterface::STATUS_NOTCONNECTED ], true )
                                                            => [ Status::Pending, "The physical interface is not connected yet: {$state}.", $data ],
            $pi->statusDisabled()                           => [ Status::Fail, 'The physical interface is disabled.', $data ],
            default                                         => [ Status::Unknown, 'The status of the physical interface is unknown to IXP Manager.', $data ],
        };
    }

    /**
     * The state of the switch port as the scheduled SNMP poll last stored it - the switch is not
     * asked. A switch which is not polled (inactive, polling off or no SNMP community - the
     * selection of switches:snmp-poll) cannot tell; neither can a poll older than
     * ixp_api.provisioning.readiness.snmp_max_age_minutes.
     *
     * @param  PhysicalInterface  $pi
     *
     * @return array{0: Status, 1: string, 2: array<string,mixed>}
     */
    private function portLink( PhysicalInterface $pi ): array
    {
        $sp = $pi->switchPort;
        $s  = $sp?->switcher;

        $polled = $sp?->lastSnmpPoll ? Carbon::parse( $sp->lastSnmpPoll ) : null;
        $maxAge = config( 'ixp_api.provisioning.readiness.snmp_max_age_minutes', 60 );

        $data = [
            'ifAdminStatus'     => $sp?->ifAdminStatus,
            'ifOperStatus'      => $sp?->ifOperStatus,
            'ifHighSpeed'       => $sp?->ifHighSpeed,
            'speed'             => $pi->speed,
            'lastSnmpPoll'      => $polled?->toIso8601String(),
        ];

        $admin = (int)$sp?->ifAdminStatus;
        $oper  = (int)$sp?->ifOperStatus;
        $up    = $admin === Iface::IF_ADMIN_STATUS_UP && $oper === Iface::IF_OPER_STATUS_UP;

        $state = 'administratively ' . ( Iface::$IF_ADMIN_STATES[ $admin ] ?? 'unknown' )
            . ', operationally ' . ( Iface::$IF_OPER_STATES[ $oper ] ?? 'unknown' );

        return match( true ) {
            $sp === null || $s === null     => [ Status::Skip, 'The physical interface is on no switch port.', $data ],
            $pi->statusDisabled()           => [ Status::Skip, 'The physical interface is disabled.', $data ],
            !$s->active || !$s->poll || trim( (string)$s->snmppasswd ) === ''
                                            => [ Status::Skip, 'The switch is not polled by SNMP.', $data ],
            $polled === null                => [ Status::Unknown, 'The switch port has never been polled by SNMP.', $data ],
            $polled->lt( now()->subMinutes( $maxAge ) )
                                            => [ Status::Unknown, "The switch port was last polled by SNMP more than {$maxAge} minutes ago.", $data ],
            !$up && $pi->statusConnected()  => [ Status::Fail, "The physical interface is connected, but the switch port is {$state}.", $data ],
            !$up                            => [ Status::Pending, "The switch port is {$state}.", $data ],
            $sp->ifHighSpeed !== null && $pi->speed !== null && (int)$sp->ifHighSpeed !== (int)$pi->speed
                                            => [ Status::Warn, "The switch port is up at {$sp->ifHighSpeed} Mbit/s, but the physical interface is configured for {$pi->speed} Mbit/s.", $data ],
            default                         => [ Status::Pass, 'The switch port is up.', $data ],
        };
    }

    // ---- addresses ------------------------------------------------------------------------

    /**
     * @param  Customer                         $c
     * @param  Collection<int,VlanInterface>    $vlis
     *
     * @return list<Check>
     */
    private function addresses( Customer $c, Collection $vlis ): array
    {
        if( $vlis->isEmpty() ) {
            return [
                $this->skip( 'addresses.ip', $c, 'The member has no VLAN interface.' ),
                $this->skip( 'addresses.mac', $c, 'The member has no VLAN interface.' ),
            ];
        }

        $checks = [];

        foreach( $vlis as $vli ) {
            if( !$vli->ipvxEnabled( 4 ) && !$vli->ipvxEnabled( 6 ) ) {
                $checks[] = $this->check( 'addresses.ip', $c, fn() => $this->address( $vli, null ), 'vlan_interface', $vli->id );
                continue;
            }

            foreach( [ 4, 6 ] as $p ) {
                $checks[] = $this->check( 'addresses.ip', $c, fn() => $this->address( $vli, $p ), 'vlan_interface', $vli->id, $p );
            }
        }

        foreach( $vlis as $vli ) {
            $checks[] = $this->check( 'addresses.mac', $c, function() use( $vli ) {
                $n    = (int)$vli->layer2addresses_count;
                $data = [ 'vlan' => $vli->vlanid, 'mac_count' => $n ];

                return $n > 0
                    ? [ Status::Pass, "{$n} MAC address(es) configured.", $data ]
                    : [ Status::Warn, 'No MAC address is configured for the VLAN interface.', $data ];
            }, 'vlan_interface', $vli->id );
        }

        return $checks;
    }

    /**
     * The address of a VLAN interface for one protocol - or, with null, for a VLAN interface
     * with neither protocol enabled, which needs none in a private VLAN only.
     *
     * @param  VlanInterface  $vli
     * @param  int|null       $p
     *
     * @return array{0: Status, 1: string, 2: array<string,mixed>}
     */
    private function address( VlanInterface $vli, ?int $p ): array
    {
        $data = [
            'vlan'      => $vli->vlanid,
            'vlan_name' => $vli->vlan?->name,
            'enabled'   => $p !== null && $vli->ipvxEnabled( $p ),
            'address'   => $p === null ? null : $vli->getIPAddress( $p )?->address,
            'hostname'  => $p === null ? null : $vli->{"ipv{$p}hostname"},
        ];

        return match( true ) {
            $p === null && $vli->vlan?->private => [ Status::Skip, 'Neither IPv4 nor IPv6 is enabled, which a private VLAN does not need.', $data ],
            $p === null                         => [ Status::Fail, 'Neither IPv4 nor IPv6 is enabled on the VLAN interface.', $data ],
            !$data[ 'enabled' ]                 => [ Status::Skip, "IPv{$p} is not enabled on the VLAN interface.", $data ],
            $data[ 'address' ] === null         => [ Status::Fail, "IPv{$p} is enabled on the VLAN interface, but it has no IPv{$p} address.", $data ],
            default                             => [ Status::Pass, "The VLAN interface has an IPv{$p} address.", $data ],
        };
    }

    // ---- helpers --------------------------------------------------------------------------

    /**
     * Run one check. An exception makes it unknown, with every data key null, and is logged.
     *
     * @param  string                                                     $id
     * @param  Customer                                                   $c
     * @param  Closure(): array{0: Status, 1: string, 2: array<string,mixed>}  $evaluate
     * @param  string                                                     $subjectType
     * @param  int|null                                                   $subjectId  null for the member
     * @param  int|null                                                   $protocol
     * @param  int|null                                                   $routerId
     *
     * @return Check
     */
    private function check( string $id, Customer $c, Closure $evaluate, string $subjectType = 'member', ?int $subjectId = null,
                            ?int $protocol = null, ?int $routerId = null ): Check
    {
        try {
            [ $status, $message, $data ] = $evaluate();

            if( array_keys( $data ) !== self::CHECKS[ $id ] ) {
                throw new LogicException( "The data of {$id} has the keys " . implode( ', ', array_keys( $data ) )
                    . ' instead of ' . implode( ', ', self::CHECKS[ $id ] ) . '.' );
            }
        } catch( Throwable $e ) {
            Log::warning( "Provisioning API: readiness check {$id} ({$subjectType} " . ( $subjectId ?? $c->id ) . ') of '
                . config( 'ixp_fe.lang.customer.one' ) . " {$c->id} could not be evaluated: " . get_class( $e ) . ': ' . $e->getMessage() );

            [ $status, $message, $data ] = [ Status::Unknown, self::UNEVALUATED, array_fill_keys( self::CHECKS[ $id ], null ) ];
        }

        return new Check( $id, $status, $message, $data, $subjectType, $subjectId ?? $c->id, $protocol, $routerId );
    }

    /**
     * A check which does not apply, reported once for the member, with every data key null.
     *
     * @param  string    $id
     * @param  Customer  $c
     * @param  string    $message
     *
     * @return Check
     */
    private function skip( string $id, Customer $c, string $message ): Check
    {
        return new Check( $id, Status::Skip, $message, array_fill_keys( self::CHECKS[ $id ], null ), 'member', $c->id );
    }
}
