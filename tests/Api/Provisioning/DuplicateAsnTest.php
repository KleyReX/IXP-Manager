<?php

namespace Tests\Api\Provisioning;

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

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;

use IXP\Events\User\UserCreated as UserCreatedEvent;
use IXP\Models\Customer;
use IXP\Models\IPv4Address;
use IXP\Models\ProvisioningReference;
use IXP\Models\SwitchPort;
use IXP\Models\User;
use IXP\Models\VirtualInterface;
use IXP\Models\Vlan;

use IXP\Support\Provisioning\AsnGuard;

use Tests\TestCase;

/**
 * The rule for duplicate AS numbers - `duplicate_asn` and ixp_api.provisioning.duplicate_asn -
 * at POST member, in the member section of POST onboarding and at PATCH member.
 *
 * The members holding an AS number are written straight into the table, with the dates and the
 * status each case needs; what the API creates is rolled back with the test.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class DuplicateAsnTest extends TestCase
{
    private const string PREFIX = 'provasn';

    /**
     * An AS number for documentation (RFC 5398), which no member of the test data has.
     */
    private const int ASN = 64500;

    private function key(): static
    {
        return $this->withHeader( 'X-IXP-Manager-API-Key', self::API_KEY_SUPERUSER );
    }

    /**
     * The body of POST member for a full member with the AS number.
     */
    private function member( string $suffix, array $extra = [], int $asn = self::ASN ): array
    {
        return array_merge( [
            'name'              => "Duplicate ASN Test {$suffix}",
            'shortname'         => self::PREFIX . $suffix,
            'abbreviatedName'   => self::PREFIX . $suffix,
            'type'              => Customer::TYPE_FULL,
            'status'            => Customer::STATUS_NORMAL,
            'datejoin'          => '2026-01-01',
            'autsys'            => $asn,
        ], $extra );
    }

    private function create( array $body ): TestResponse
    {
        return $this->key()->postJson( '/admin/api/v4/provisioning/member', $body );
    }

    private function change( Customer $member, array $body ): TestResponse
    {
        return $this->key()->patchJson( "/admin/api/v4/provisioning/member/{$member->id}", $body );
    }

    /**
     * A member which holds the AS number already: full, normal, joined in 2020, not left -
     * unless the attributes say otherwise.
     */
    private function holder( string $suffix, array $attributes = [] ): Customer
    {
        return Customer::findOrFail( DB::table( 'cust' )->insertGetId( array_merge( [
            'name'       => "Holder {$suffix}",
            'shortname'  => self::PREFIX . $suffix,
            'type'       => Customer::TYPE_FULL,
            'status'     => Customer::STATUS_NORMAL,
            'autsys'     => self::ASN,
            'datejoin'   => '2020-01-01',
            'dateleave'  => null,
            'created_at' => now(),
        ], $attributes ) ) );
    }

    private static function day( int $offset ): string
    {
        return now()->addDays( $offset )->format( 'Y-m-d' );
    }

    /**
     * The rows a member's creation writes, counted.
     *
     * @return array<string,int>
     */
    private static function rows(): array
    {
        return [
            'cust'                        => DB::table( 'cust' )->count(),
            'company_billing_detail'      => DB::table( 'company_billing_detail' )->count(),
            'company_registration_detail' => DB::table( 'company_registration_detail' )->count(),
            'user'                        => DB::table( 'user' )->count(),
            'virtualinterface'            => DB::table( 'virtualinterface' )->count(),
            'provisioning_references'     => DB::table( 'provisioning_references' )->count(),
        ];
    }

    /**
     * Count the statements which take or ask about the AS number's lock.
     */
    private static function lockStatements( ?int &$count ): void
    {
        $count = 0;

        DB::listen( function( QueryExecuted $q ) use ( &$count ) {
            $count += (int)str_contains( $q->sql, 'GET_LOCK' );
        } );
    }

    /**
     * The default is what IXP Manager has always done: a second member with an AS number in use
     * is created, and nothing is checked or locked.
     */
    public function testByDefaultAnAsNumberInUseIsAccepted(): void
    {
        $this->assertSame( 'allow', config( 'ixp_api.provisioning.duplicate_asn' ) );

        $this->holder( 'held' );
        self::lockStatements( $locks );

        $this->create( $this->member( 'second' ) )->assertStatus( 201 );

        $this->assertSame( 2, Customer::where( 'autsys', self::ASN )->count() );
        $this->assertSame( 0, $locks, 'allow took the lock' );
    }

    /**
     * `refuse` refuses an AS number which a current member holds, with what a caller needs to
     * decide what to do instead - and writes nothing.
     */
    public function testRefuseRefusesAnAsNumberInUse(): void
    {
        $held   = $this->holder( 'held' );
        $before = self::rows();

        $response = $this->create( $this->member( 'second', [ 'duplicate_asn' => 'refuse' ] ) )->assertStatus( 409 );

        $this->assertSame( [
            'reason'        => 'asn_in_use',
            'autsys'        => self::ASN,
            'duplicate_asn' => 'refuse',
            'members'       => [ [
                'id'        => $held->id,
                'name'      => 'Holder held',
                'shortname' => self::PREFIX . 'held',
                'type'      => Customer::TYPE_FULL,
                'status'    => Customer::STATUS_NORMAL,
                'autsys'    => self::ASN,
                'datejoin'  => '2020-01-01',
                'dateleave' => null,
                'left'      => false,
            ] ],
        ], array_diff_key( $response->json(), [ 'message' => true ] ) );

        $message = $response->json( 'message' );
        $this->assertStringContainsString( 'AS' . self::ASN . " is used by Holder held (id {$held->id}) already", $message );
        $this->assertStringContainsString( 'Nothing was created', $message );
        $this->assertStringContainsString( 'send duplicate_asn: allow', $message );

        $this->assertSame( $before, self::rows(), 'a refused member left rows behind' );
    }

    /**
     * `refuse` counts a member which has left as well, and says when it left.
     */
    public function testRefuseCountsAMemberWhichHasLeft(): void
    {
        $held = $this->holder( 'left', [ 'dateleave' => self::day( -1 ) ] );

        $this->create( $this->member( 'second', [ 'duplicate_asn' => 'refuse' ] ) )
            ->assertStatus( 409 )
            ->assertJsonPath( 'members.0.id', $held->id )
            ->assertJsonPath( 'members.0.dateleave', self::day( -1 ) )
            ->assertJsonPath( 'members.0.left', true )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, "(id {$held->id}, left on " . self::day( -1 ) . ')' ) );

        $this->assertNull( Customer::where( 'shortname', self::PREFIX . 'second' )->first() );
    }

    /**
     * A date MySQL stored as 0000-00-00 is listed as null, as the member representation shows
     * it. IXP Manager counts such a leave date as passed: the member has left, on no date.
     */
    public function testADateStoredAsZeroIsListedAsNull(): void
    {
        $held = $this->holder( 'zero', [ 'datejoin' => '0000-00-00', 'dateleave' => '0000-00-00' ] );

        $this->create( $this->member( 'second', [ 'duplicate_asn' => 'refuse' ] ) )
            ->assertStatus( 409 )
            ->assertJsonPath( 'members.0.id', $held->id )
            ->assertJsonPath( 'members.0.datejoin', null )
            ->assertJsonPath( 'members.0.dateleave', null )
            ->assertJsonPath( 'members.0.left', true )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, "Holder zero (id {$held->id}, left) already" ) );
    }

    /**
     * `allow_if_left` lets an AS number be used again once its member has left - on its leave
     * day already, as for the login.
     */
    public function testAllowIfLeftAcceptsTheAsNumberOfAMemberWhichHasLeft(): void
    {
        foreach( [ 'yesterday' => -1, 'today' => 0 ] as $case => $offset ) {
            $asn = self::ASN + 1 + $offset;

            $this->holder( "held{$case}", [ 'autsys' => $asn, 'dateleave' => self::day( $offset ) ] );

            $this->create( $this->member( $case, [ 'duplicate_asn' => 'allow_if_left' ], $asn ) )
                ->assertStatus( 201 );
        }
    }

    /**
     * `allow_if_left` refuses the AS number of a member which has not left: a leave date in the
     * future, a suspended member and one not connected yet - neither status is "left" - and one
     * which has not even joined yet.
     */
    public function testAllowIfLeftRefusesTheAsNumberOfAMemberWhichHasNotLeft(): void
    {
        $cases = [
            'leaving'      => [ 'dateleave' => self::day( 1 ) ],
            'suspended'    => [ 'status' => Customer::STATUS_SUSPENDED ],
            'notconnected' => [ 'status' => Customer::STATUS_NOTCONNECTED ],
            'joining'      => [ 'datejoin' => self::day( 30 ) ],
        ];

        foreach( array_keys( $cases ) as $i => $case ) {
            $asn  = self::ASN + 10 + $i;
            $held = $this->holder( "held{$case}", array_merge( [ 'autsys' => $asn ], $cases[ $case ] ) );

            $this->create( $this->member( $case, [ 'duplicate_asn' => 'allow_if_left' ], $asn ) )
                ->assertStatus( 409 )
                ->assertJsonPath( 'reason', 'asn_in_use' )
                ->assertJsonPath( 'duplicate_asn', 'allow_if_left' )
                ->assertJsonPath( 'members.0.id', $held->id )
                ->assertJsonPath( 'members.0.left', false );
        }
    }

    /**
     * The members listed are the ones the rule counts, in id order: under `allow_if_left` the
     * one which has not left, under `refuse` both.
     */
    public function testTheMembersListedAreTheOnesTheRuleCounts(): void
    {
        $left    = $this->holder( 'left', [ 'dateleave' => '2024-03-31' ] );
        $current = $this->holder( 'current' );

        $this->create( $this->member( 'second', [ 'duplicate_asn' => 'allow_if_left' ] ) )
            ->assertStatus( 409 )
            ->assertJsonPath( 'members.*.id', [ $current->id ] );

        $this->create( $this->member( 'second', [ 'duplicate_asn' => 'refuse' ] ) )
            ->assertStatus( 409 )
            ->assertJsonPath( 'members.*.id', [ $left->id, $current->id ] )
            ->assertJsonPath( 'members.*.left', [ true, false ] )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m,
                "Holder left (id {$left->id}, left on 2024-03-31) and Holder current (id {$current->id})" ) );
    }

    /**
     * The setting applies when the request does not say; the request wins in both directions.
     */
    public function testTheRequestWinsOverTheSetting(): void
    {
        $this->holder( 'held' );

        config()->set( 'ixp_api.provisioning.duplicate_asn', 'refuse' );

        $this->create( $this->member( 'second' ) )
            ->assertStatus( 409 )
            ->assertJsonPath( 'duplicate_asn', 'refuse' );

        $this->create( $this->member( 'second', [ 'duplicate_asn' => 'allow' ] ) )->assertStatus( 201 );

        config()->set( 'ixp_api.provisioning.duplicate_asn', 'allow' );

        $this->create( $this->member( 'third', [ 'duplicate_asn' => 'refuse' ] ) )
            ->assertStatus( 409 )
            ->assertJsonPath( 'members.*.shortname', [ self::PREFIX . 'held', self::PREFIX . 'second' ] );

        // null is no value: the setting applies
        $this->create( $this->member( 'third', [ 'duplicate_asn' => null ] ) )->assertStatus( 201 );
    }

    /**
     * Case and surrounding whitespace in the setting do not matter; empty is the default.
     */
    public function testTheSettingIsReadLeniently(): void
    {
        $this->holder( 'held', [ 'dateleave' => self::day( 1 ) ] );

        config()->set( 'ixp_api.provisioning.duplicate_asn', ' Allow_If_Left ' );

        $this->create( $this->member( 'second' ) )
            ->assertStatus( 409 )
            ->assertJsonPath( 'duplicate_asn', 'allow_if_left' );

        config()->set( 'ixp_api.provisioning.duplicate_asn', '' );

        $this->create( $this->member( 'second' ) )->assertStatus( 201 );
    }

    /**
     * A setting which is none of the three is read as `refuse` - a typo must not let the
     * duplicates in it was meant to keep out - and logged as an error. An order with an AS
     * number nobody holds goes through.
     */
    public function testAnUnknownSettingIsReadAsRefuse(): void
    {
        $this->holder( 'left', [ 'dateleave' => '2024-03-31' ] );

        config()->set( 'ixp_api.provisioning.duplicate_asn', 'allow-if-left' );
        Log::spy();

        $this->create( $this->member( 'second' ) )
            ->assertStatus( 409 )
            ->assertJsonPath( 'duplicate_asn', 'refuse' );

        $this->create( $this->member( 'other', [], self::ASN + 1 ) )->assertStatus( 201 );

        Log::shouldHaveReceived( 'error' )->twice()->withArgs( fn( string $m ) => str_contains( $m, 'ixp_api.provisioning.duplicate_asn' )
            && str_contains( $m, '"allow-if-left"' ) && str_contains( $m, 'read as refuse' ) );
    }

    /**
     * `duplicate_asn` takes the three values or null, nothing else.
     */
    public function testDuplicateAsnIsValidated(): void
    {
        foreach( [ 'never', 'Refuse', 1, [ 'refuse' ] ] as $value ) {
            $this->create( $this->member( 'second', [ 'duplicate_asn' => $value ] ) )
                ->assertStatus( 422 )
                ->assertJsonValidationErrors( [ 'duplicate_asn' ] );

            $order = [ 'member' => $this->member( 'order', [ 'duplicate_asn' => $value ] ) ];

            $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
                ->assertStatus( 422 )
                ->assertJsonValidationErrors( [ 'member.duplicate_asn' ] );
        }
    }

    /**
     * A member without an AS number - an associate member has none - is not checked at all. A
     * member which holds an AS number counts whatever its type: the PeeringDB login and the
     * search for an AS number look at the column alone.
     */
    public function testOnlyAnAsNumberIsChecked(): void
    {
        self::lockStatements( $locks );

        $this->create( [
            'name' => 'Duplicate ASN Associate', 'shortname' => self::PREFIX . 'assoc', 'abbreviatedName' => 'assoc',
            'type' => Customer::TYPE_ASSOCIATE, 'status' => Customer::STATUS_NORMAL, 'datejoin' => '2026-01-01',
            'duplicate_asn' => 'refuse',
        ] )->assertStatus( 201 );

        $this->assertSame( 0, $locks );

        $associate = $this->holder( 'heldassoc', [ 'type' => Customer::TYPE_ASSOCIATE ] );

        $this->create( $this->member( 'second', [ 'duplicate_asn' => 'refuse' ] ) )
            ->assertStatus( 409 )
            ->assertJsonPath( 'members.0.id', $associate->id )
            ->assertJsonPath( 'members.0.type', Customer::TYPE_ASSOCIATE );
    }

    /**
     * The check runs once the AS number's lock is held, not before: a member which a request
     * holding the lock committed just before is seen. That request is simulated by writing its
     * member right after the lock was taken.
     */
    public function testTheCheckRunsUnderTheLock(): void
    {
        $written = false;

        DB::listen( function( QueryExecuted $q ) use ( &$written ) {
            if( !$written && str_contains( $q->sql, 'GET_LOCK' ) ) {
                $written = true;
                $this->holder( 'raced' );
            }
        } );

        $this->create( $this->member( 'second', [ 'duplicate_asn' => 'refuse' ] ) )
            ->assertStatus( 409 )
            ->assertJsonPath( 'members.0.shortname', self::PREFIX . 'raced' );

        $this->assertTrue( $written, 'no lock was taken' );
    }

    /**
     * A free switch port and the VLAN of a free address, for an order with a connection.
     *
     * @return array<string,mixed>
     */
    private function connection(): array
    {
        $sp = SwitchPort::whereIn( 'type', [ SwitchPort::TYPE_UNSET, SwitchPort::TYPE_PEERING ] )
            ->whereDoesntHave( 'physicalInterface' )
            ->whereHas( 'switcher', fn( $q ) => $q->where( 'active', true ) )
            ->firstOrFail();

        return [
            'vlanid'        => Vlan::findOrFail( IPv4Address::whereDoesntHave( 'vlanInterface' )->value( 'vlanid' ) )->id,
            'switch'        => $sp->switchid,
            'switchportid'  => $sp->id,
            'speed'         => 10000,
            'ipv4enabled'   => true,
            'ipv4address'   => 'auto',
            'ipv4hostname'  => 'provasn.example.com',
            'ipv6enabled'   => false,
        ];
    }

    /**
     * An onboarding order with a member, a user and a connection.
     *
     * @return array<string,mixed>
     */
    private function order( string $suffix, array $member = [] ): array
    {
        return [
            'reference'  => self::PREFIX . '-' . $suffix,
            'member'     => $this->member( $suffix, $member ),
            'user'       => [
                'name'      => 'Duplicate ASN Test User',
                'username'  => self::PREFIX . $suffix . 'user',
                'email'     => self::PREFIX . $suffix . '@example.com',
                'privs'     => User::AUTH_CUSTUSER,
            ],
            'connection' => $this->connection(),
        ];
    }

    /**
     * An onboarding order is refused as a whole: no member, user, connection or reference, and
     * no welcome email.
     */
    public function testOnboardingRefusesAnAsNumberInUse(): void
    {
        Event::fake( [ UserCreatedEvent::class ] );

        $held   = $this->holder( 'held' );
        $before = self::rows();

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $this->order( 'order', [ 'duplicate_asn' => 'refuse' ] ) )
            ->assertStatus( 409 )
            ->assertJsonPath( 'reason', 'asn_in_use' )
            ->assertJsonPath( 'duplicate_asn', 'refuse' )
            ->assertJsonPath( 'members.*.id', [ $held->id ] )
            ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'send member.duplicate_asn: allow' ) );

        $this->assertSame( $before, self::rows(), 'a refused order left rows behind' );
        Event::assertNotDispatched( UserCreatedEvent::class );
    }

    /**
     * A repeat of an order is answered with its result whatever `duplicate_asn` it carries: it
     * says what to do about an AS number in use, not what was ordered.
     *
     * Regression test: the value was part of the order's fingerprint, so a repeat which said
     * `refuse` where the first call had said `allow` was refused as "a different order".
     */
    public function testARepeatIsAnsweredWhateverDuplicateAsnItCarries(): void
    {
        Event::fake( [ UserCreatedEvent::class ] );

        $this->holder( 'held' );

        $order = $this->order( 'order', [ 'duplicate_asn' => 'allow' ] );

        $member = $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 201 )
            ->json( 'member.id' );

        foreach( [ 'refuse', 'allow_if_left', null ] as $rule ) {
            $order[ 'member' ][ 'duplicate_asn' ] = $rule;

            $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
                ->assertStatus( 200 )
                ->assertJsonPath( 'created', false )
                ->assertJsonPath( 'member.id', $member );
        }

        unset( $order[ 'member' ][ 'duplicate_asn' ] );

        $this->assertSame( ProvisioningReference::fingerprint( $order ),
            ProvisioningReference::fingerprint( array_replace_recursive( $order, [ 'member' => [ 'duplicate_asn' => 'refuse' ] ] ) ) );
    }

    /**
     * Two simultaneous repeats of one order: the second waits for the first's lock on the AS
     * number, then finds the member the first created. That is its own order's member, and the
     * first call's result is the answer - not a conflict. Without a reference there is nothing
     * to tell the two apart, and the answer is the conflict.
     *
     * The first call is simulated by recording its member and its reference right after the
     * second has taken the lock.
     */
    public function testARepeatWhichWaitedForTheFirstCallIsAnsweredWithItsResult(): void
    {
        Event::fake( [ UserCreatedEvent::class ] );

        $order = $this->order( 'race', [ 'duplicate_asn' => 'refuse' ] );
        unset( $order[ 'user' ], $order[ 'connection' ] );

        $owner = (int)DB::table( 'api_keys' )->where( 'token_identifier', explode( '_', self::API_KEY_SUPERUSER )[ 1 ] )->value( 'user_id' );
        $first = null;

        DB::listen( function( QueryExecuted $q ) use ( &$first, $order, $owner ) {
            if( $first !== null || !str_contains( $q->sql, 'GET_LOCK' ) ) {
                return;
            }

            $first = $this->holder( 'race' );

            DB::table( 'provisioning_references' )->insert( [
                'reference'    => $order[ 'reference' ],
                'model_type'   => Customer::class,
                'model_id'     => $first->id,
                'request_hash' => ProvisioningReference::fingerprint( $order ),
                'created_by'   => $owner,
                'created_at'   => now(),
            ] );
        } );

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 200 )
            ->assertJsonPath( 'created', false )
            ->assertJsonPath( 'member.id', fn( int $id ) => $id === $first?->id );

        $this->assertSame( 1, Customer::where( 'autsys', self::ASN )->count() );
    }

    /**
     * The same race without a reference: the member found is somebody else's, as far as anybody
     * can tell.
     */
    public function testAnOrderWithoutReferenceWhichWaitedIsRefused(): void
    {
        $order = $this->order( 'race', [ 'duplicate_asn' => 'refuse' ] );
        unset( $order[ 'reference' ], $order[ 'user' ], $order[ 'connection' ] );

        $first = null;

        DB::listen( function( QueryExecuted $q ) use ( &$first ) {
            if( $first === null && str_contains( $q->sql, 'GET_LOCK' ) ) {
                $first = $this->holder( 'racefirst' );
            }
        } );

        $this->key()->postJson( '/admin/api/v4/provisioning/onboarding', $order )
            ->assertStatus( 409 )
            ->assertJsonPath( 'reason', 'asn_in_use' )
            ->assertJsonPath( 'members.*.id', fn( array $ids ) => $ids === [ $first?->id ] );

        $this->assertNull( Customer::where( 'shortname', self::PREFIX . 'race' )->first() );
    }

    /**
     * PATCH member: another AS number is checked as a new member's would be. The refusal says
     * that nothing was changed, and nothing was.
     */
    public function testAChangeToAnAsNumberInUseIsRefused(): void
    {
        config()->set( 'ixp_api.provisioning.duplicate_asn', 'refuse' );

        $held   = $this->holder( 'held', [ 'dateleave' => '2024-03-31' ] );
        $member = $this->holder( 'mine', [ 'autsys' => self::ASN + 1 ] );
        $before = $member->fresh()->getAttributes();

        $this->change( $member, [ 'autsys' => self::ASN, 'maxprefixes' => 100 ] )
            ->assertStatus( 409 )
            ->assertJsonPath( 'reason', 'asn_in_use' )
            ->assertJsonPath( 'duplicate_asn', 'refuse' )
            ->assertJsonPath( 'members.*.id', [ $held->id ] )
            ->assertJsonPath( 'message', 'AS' . self::ASN . " is used by Holder held (id {$held->id}, left on 2024-03-31) already. "
                . 'Nothing was changed. To make the change all the same, send duplicate_asn: allow.' );

        $this->assertEquals( $before, $member->fresh()->getAttributes(), 'a refused PATCH changed the member' );

        // under allow_if_left a member which has left does not count
        $this->change( $member, [ 'autsys' => self::ASN, 'duplicate_asn' => 'allow_if_left' ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [ 'autsys' ] );

        // and a member which holds it and has not left does
        $other = $this->holder( 'other', [ 'autsys' => self::ASN + 2 ] );

        $this->change( $other, [ 'autsys' => self::ASN, 'duplicate_asn' => 'allow_if_left' ] )
            ->assertStatus( 409 )
            ->assertJsonPath( 'members.*.id', [ $member->id ] );

        $this->change( $other, [ 'autsys' => self::ASN, 'duplicate_asn' => 'allow' ] )->assertOk();
    }

    /**
     * A change which makes the member no new holder of an AS number is not checked: not even
     * where the member shares its AS number already, and not even where the setting is invalid
     * - nothing is locked, nothing is read, nothing is logged.
     */
    public function testAChangeWhichAddsNoHolderIsNotChecked(): void
    {
        config()->set( 'ixp_api.provisioning.duplicate_asn', 'refuze' );
        Log::spy();

        $this->holder( 'held' );
        $member = $this->holder( 'mine', [ 'dateleave' => self::day( 30 ) ] );
        self::lockStatements( $locks );

        $this->change( $member, [ 'autsys' => (string)self::ASN, 'maxprefixes' => 100 ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [ 'maxprefixes' ] );
        $this->change( $member, [ 'status' => Customer::STATUS_SUSPENDED ] )->assertOk();
        $this->change( $member, [ 'dateleave' => null ] )->assertOk()->assertJsonPath( 'changed', [ 'dateleave' ] );
        $this->change( $member, [ 'dateleave' => self::day( 0 ) ] )->assertOk()->assertJsonPath( 'changed', [ 'dateleave' ] );
        $this->change( $member, [ 'dateleave' => self::day( -1 ) ] )->assertOk()->assertJsonPath( 'changed', [ 'dateleave' ] );

        $this->assertSame( 0, $locks, 'a change which adds no holder took the lock' );
        Log::shouldNotHaveReceived( 'error' );
    }

    /**
     * A member coming back - a leave date which has been reached replaced by none, or by one in
     * the future - is checked. Keeping the AS number it had, it is no new holder of it: members
     * which have left held it alongside it before, and count under neither rule; one which has
     * not left does.
     */
    public function testAMemberComingBackIsChecked(): void
    {
        config()->set( 'ixp_api.provisioning.duplicate_asn', 'refuse' );

        $member  = $this->holder( 'mine', [ 'dateleave' => '2024-03-31', 'status' => Customer::STATUS_NOTCONNECTED ] );
        $current = $this->holder( 'current', [ 'datejoin' => '2024-05-01' ] );
        $this->holder( 'earlier', [ 'datejoin' => '2010-01-01', 'dateleave' => '2015-12-31' ] );
        $before  = $member->fresh()->getAttributes();

        foreach( [ [ 'dateleave' => null, 'status' => Customer::STATUS_NORMAL ], [ 'dateleave' => self::day( 30 ) ] ] as $change ) {
            foreach( [ 'refuse', 'allow_if_left' ] as $rule ) {
                $this->change( $member, $change + [ 'duplicate_asn' => $rule ] )
                    ->assertStatus( 409 )
                    ->assertJsonPath( 'duplicate_asn', $rule )
                    ->assertJsonPath( 'members.*.id', [ $current->id ] )
                    ->assertJsonPath( 'message', fn( string $m ) => str_contains( $m, 'Nothing was changed.' ) );
            }
        }

        $this->assertEquals( $before, $member->fresh()->getAttributes(), 'a refused PATCH changed the member' );

        // once the other one has left, the member can come back - under refuse as well
        DB::table( 'cust' )->where( 'id', $current->id )->update( [ 'dateleave' => self::day( -1 ) ] );

        $this->change( $member, [ 'dateleave' => null, 'status' => Customer::STATUS_NORMAL ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [ 'dateleave', 'status' ] );
    }

    /**
     * A member whose leave date is today has left, and a later leave date brings it back; one
     * whose leave date is tomorrow has not, and dropping it brings nothing back.
     */
    public function testComingBackIsDecidedByTheLeaveDate(): void
    {
        config()->set( 'ixp_api.provisioning.duplicate_asn', 'allow_if_left' );

        $this->holder( 'current' );
        $today    = $this->holder( 'today', [ 'dateleave' => self::day( 0 ) ] );
        $tomorrow = $this->holder( 'tomorrow', [ 'dateleave' => self::day( 1 ) ] );

        $this->change( $today, [ 'dateleave' => self::day( 1 ) ] )->assertStatus( 409 );
        $this->change( $tomorrow, [ 'dateleave' => null ] )->assertOk();
    }

    /**
     * A member coming back with another AS number is a new holder of that one: under refuse a
     * member which has left counts again.
     */
    public function testComingBackWithAnotherAsNumberIsANewHolder(): void
    {
        config()->set( 'ixp_api.provisioning.duplicate_asn', 'refuse' );

        $held   = $this->holder( 'held', [ 'dateleave' => '2024-03-31' ] );
        $member = $this->holder( 'mine', [ 'autsys' => self::ASN + 1, 'dateleave' => '2024-03-31' ] );

        $this->change( $member, [ 'autsys' => self::ASN, 'dateleave' => null ] )
            ->assertStatus( 409 )
            ->assertJsonPath( 'members.*.id', [ $held->id ] );

        $this->change( $member, [ 'autsys' => self::ASN, 'dateleave' => null, 'duplicate_asn' => 'allow_if_left' ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [ 'autsys', 'dateleave' ] );
    }

    /**
     * `duplicate_asn` is validated at PATCH as at POST, and is no field of the member: it is
     * never written, and never reported as changed.
     */
    public function testDuplicateAsnIsNoFieldOfTheMember(): void
    {
        $member = $this->holder( 'mine' );

        $this->change( $member, [ 'duplicate_asn' => 'never' ] )
            ->assertStatus( 422 )
            ->assertJsonValidationErrors( [ 'duplicate_asn' ] );

        $this->change( $member, [ 'duplicate_asn' => 'refuse' ] )->assertOk()->assertJsonPath( 'changed', [] );
        $this->change( $member, [ 'duplicate_asn' => 'refuse', 'maxprefixes' => 100 ] )
            ->assertOk()
            ->assertJsonPath( 'changed', [ 'maxprefixes' ] )
            ->assertJsonMissingPath( 'member.duplicate_asn' );
    }

    /**
     * The check of a change runs under the AS number's lock too - and the refusal which keeps
     * the API key's own member active is answered as before, without a `reason`.
     */
    public function testAChangeIsCheckedUnderTheLock(): void
    {
        config()->set( 'ixp_api.provisioning.duplicate_asn', 'refuse' );

        $member  = $this->holder( 'mine', [ 'autsys' => self::ASN + 1 ] );
        $written = false;

        DB::listen( function( QueryExecuted $q ) use ( &$written ) {
            if( !$written && str_contains( $q->sql, 'GET_LOCK' ) ) {
                $written = true;
                $this->holder( 'raced' );
            }
        } );

        $this->change( $member, [ 'autsys' => self::ASN ] )
            ->assertStatus( 409 )
            ->assertJsonPath( 'members.0.shortname', self::PREFIX . 'raced' );

        $this->assertTrue( $written, 'no lock was taken' );

        $own = Customer::findOrFail( User::where( 'username', 'travis' )->firstOrFail()->custid );

        $this->change( $own, [ 'dateleave' => '2020-01-01' ] )
            ->assertStatus( 409 )
            ->assertJsonMissingPath( 'reason' )
            ->assertJsonMissingPath( 'members' );
    }

    /**
     * "Left" is Customer::scopeNotDeleted()'s definition, which decides who may log in. AsnGuard
     * applies it to a date in PHP - for the `left` of a listed member, and for a leave date which
     * is not stored yet - and must agree with the scope.
     */
    public function testHasLeftAgreesWithScopeNotDeleted(): void
    {
        foreach( [ 'none' => null, 'past' => '2024-03-31', 'yesterday' => self::day( -1 ), 'today' => self::day( 0 ),
                     'tomorrow' => self::day( 1 ), 'zero' => '0000-00-00' ] as $case => $date ) {
            $member = $this->holder( "date{$case}", [ 'dateleave' => $date ] );

            $this->assertSame( !Customer::whereKey( $member->id )->notDeleted()->exists(), AsnGuard::hasLeft( $member->dateleave ), $case );
            $this->assertSame( !Customer::whereKey( $member->id )->notDeleted()->exists(), AsnGuard::hasLeft( $date ), $case );
        }
    }

    /**
     * An AS number is read as the validation rule reads it.
     */
    public function testAnAsNumberIsReadAsValidated(): void
    {
        foreach( [ [ 64500, 64500 ], [ '64500', 64500 ], [ ' 64500 ', 64500 ], [ '+64500', 64500 ], [ null, null ],
                     [ '', null ], [ 0, null ], [ -1, null ], [ 'AS64500', null ] ] as [ $value, $asn ] ) {
            $this->assertSame( $asn, AsnGuard::asn( $value ), var_export( $value, true ) );
        }
    }
}
