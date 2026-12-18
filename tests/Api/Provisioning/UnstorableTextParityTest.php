<?php

declare(strict_types=1);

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

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Routing\Route;

use IXP\Http\Requests\Api\V4\Provisioning\{
    MovePhysicalInterface,
    StoreConnection,
    StoreContact,
    StoreCustomer,
    StoreIrrdbSource,
    StoreNote,
    StoreOnboarding,
    StorePhysicalInterface,
    StoreUser,
    StoreVlanInterface,
    UpdateBillingRegistration,
    UpdateConnection,
    UpdateContact,
    UpdateCustomer,
    UpdateNote,
    UpdatePhysicalInterface,
    UpdateUser,
    UpdateVlanInterface
};

use IXP\Http\Requests\Api\V4\Provisioning\Concerns\RefusesUnstorableText;

use IXP\Models\{
    Customer,
    PhysicalInterface,
    User,
    VirtualInterface,
    VlanInterface
};

use IXP\Rules\{
    IdnValidate,
    IsPhone
};

use IXP\Support\Provisioning\ColumnCharsets;

use Tests\TestCase;

/**
 * Every text field of a write request of the API is declared with the columns it goes to, and
 * every write request with text uses RefusesUnstorableText - so that a field added to a web
 * rule the API inherits, or a new endpoint, cannot reach a utf8mb3 or latin1 column unchecked.
 *
 * A text field is one whose rules take a string: `string`, `email`, `url`, IsPhone or
 * IdnValidate.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class UnstorableTextParityTest extends TestCase
{
    /**
     * Text fields which are stored nowhere: options of the request, compared in PHP.
     */
    private const array NOT_STORED = [ 'duplicate_asn', 'member.duplicate_asn', 'existing_email', 'user.existing_email' ];

    /**
     * The request classes of the API which take no text the database stores or compares, and
     * why. Every other one uses RefusesUnstorableText.
     */
    private const array WITHOUT_TEXT = [
        'DeleteUser'            => 'a flag',
        'ListCustomers'         => 'a read: the filters are an open point of the documentation',
        'ListNotes'             => 'a read, with a flag',
        'ListPatchPanelPorts'   => 'a read',
        'ListPatchPanels'       => 'a read',
        'OffboardMember'        => 'the reason goes to the log file only, the shortname is compared in PHP',
        'PollSwitchPorts'       => 'a flag',
        'RefreshIrrdb'          => 'values of a fixed list',
        'ShowReadiness'         => 'a read',
        'StoreCustomerToUser'   => 'a privilege and a flag',
        'StoreIpAddresses'      => 'an address or network, refused before anything else (bail) unless it is one',
        'StoreMacAddress'       => 'reduced to hexadecimal digits before it is validated',
        'UpdateCustomerToUser'  => 'a privilege',
        'UpdateMemberTags'      => 'ids',
    ];

    /**
     * Each request with text, made as it is at its endpoint, with every field sent.
     *
     * @return array<class-string<FormRequest>,FormRequest>
     */
    private function requests(): array
    {
        $this->actingAs( $this->getSuperUser() );

        $user = $this->getCustUser();
        $pi   = PhysicalInterface::firstOrFail();
        $vli  = VlanInterface::firstOrFail();

        $member     = [ 'type' => Customer::TYPE_FULL ];
        $connection = [ 'ipv4enabled' => true, 'ipv6enabled' => true ];

        return [
            StoreNote::class                 => StoreNote::create( '/', 'POST' ),
            UpdateNote::class                => UpdateNote::create( '/', 'PATCH' ),
            StoreContact::class              => StoreContact::create( '/', 'POST' ),
            UpdateContact::class             => UpdateContact::create( '/', 'PATCH', array_fill_keys( UpdateContact::FIELDS, 'x' ) ),
            StoreUser::class                 => StoreUser::create( '/', 'POST' ),
            UpdateUser::class                => $this->routed( UpdateUser::create( '/', 'PATCH', array_fill_keys( UpdateUser::FIELDS, 'x' ) ), [ 'u' => $user ] ),
            StoreCustomer::class             => StoreCustomer::create( '/', 'POST', $member ),
            UpdateCustomer::class            => $this->routed( UpdateCustomer::create( '/', 'PATCH', $member ), [ 'cust' => Customer::findOrFail( 2 ) ] ),
            UpdateBillingRegistration::class => UpdateBillingRegistration::create( '/', 'PATCH' ),
            StoreConnection::class           => StoreConnection::create( '/', 'POST', $connection ),
            UpdateConnection::class          => $this->routed( UpdateConnection::create( '/', 'PATCH' ), [ 'vi' => VirtualInterface::findOrFail( $pi->virtualinterfaceid ) ] ),
            StorePhysicalInterface::class    => StorePhysicalInterface::create( '/', 'POST' ),
            UpdatePhysicalInterface::class   => $this->routed( UpdatePhysicalInterface::create( '/', 'PATCH' ), [ 'pi' => $pi ] ),
            MovePhysicalInterface::class     => $this->routed( MovePhysicalInterface::create( '/', 'POST' ), [ 'pi' => $pi ] ),
            StoreVlanInterface::class        => StoreVlanInterface::create( '/', 'POST', $connection ),
            UpdateVlanInterface::class       => $this->routed( UpdateVlanInterface::create( '/', 'PATCH', $connection ), [ 'vli' => $vli ] ),
            StoreIrrdbSource::class          => StoreIrrdbSource::create( '/', 'POST' ),
            StoreOnboarding::class           => StoreOnboarding::create( '/', 'POST', [ 'member' => $member,
                'user' => [ 'username' => 'x' ], 'connection' => $connection ] ),
        ];
    }

    /**
     * Give a request the route parameters it has at its endpoint.
     *
     * @param  FormRequest           $request
     * @param  array<string,mixed>   $parameters
     *
     * @return FormRequest
     */
    private function routed( FormRequest $request, array $parameters ): FormRequest
    {
        $route = new Route( [ $request->getMethod() ], '/', [] );
        $route->bind( $request );

        foreach( $parameters as $name => $value ) {
            $route->setParameter( $name, $value );
        }

        $request->setRouteResolver( fn() => $route );

        return $request;
    }

    /**
     * The fields of rules which take text.
     *
     * @param  array<string,mixed>  $rules
     *
     * @return array<int,string>
     */
    private static function textFields( array $rules ): array
    {
        $text = [];

        foreach( $rules as $field => $rule ) {
            if( str_contains( $field, '*' ) ) {
                continue;
            }

            foreach( is_string( $rule ) ? explode( '|', $rule ) : (array)$rule as $part ) {
                if( $part instanceof IsPhone || $part instanceof IdnValidate
                        || ( is_string( $part ) && in_array( explode( ':', $part )[ 0 ], [ 'string', 'email', 'url' ], true ) ) ) {
                    $text[] = $field;
                    break;
                }
            }
        }

        return $text;
    }

    /**
     * Every text field is declared, and every declared field is one of the request's.
     */
    public function testEveryTextFieldIsDeclared(): void
    {
        foreach( $this->requests() as $class => $request ) {
            $this->assertContains( RefusesUnstorableText::class, class_uses_recursive( $class ), $class );

            /** @var class-string<StoreNote> $class */
            $stored = $class::storedIn();
            $rules  = $request->rules();

            $this->assertSame( [], array_values( array_diff( self::textFields( $rules ), array_keys( $stored ), self::NOT_STORED ) ),
                "{$class}: text fields without the columns they go to" );

            $this->assertSame( [], array_values( array_diff( array_keys( $stored ), array_keys( $rules ) ) ),
                "{$class}: declared fields the request does not take" );
        }
    }

    /**
     * Every declared column exists, with a character set.
     */
    public function testEveryDeclaredColumnHasACharacterSet(): void
    {
        $charsets = new ColumnCharsets;

        foreach( array_keys( $this->requests() ) as $class ) {
            /** @var class-string<StoreNote> $class */
            foreach( $class::storedIn() as $field => $columns ) {
                foreach( $columns as $column ) {
                    $this->assertNotNull( $charsets->of( $column ), "{$class}: {$field} goes to {$column}, which has no character set" );
                }
            }
        }
    }

    /**
     * Every request class of the API takes text through RefusesUnstorableText, or is listed
     * with the reason it needs not.
     */
    public function testEveryWriteRequestWithTextUsesTheCheck(): void
    {
        $checked = array_map( fn( string $class ): string => class_basename( $class ), array_keys( $this->requests() ) );

        foreach( glob( app_path( 'Http/Requests/Api/V4/Provisioning/*.php' ) ) ?: [] as $file ) {
            $class = basename( $file, '.php' );

            $this->assertTrue( in_array( $class, $checked, true ) || array_key_exists( $class, self::WITHOUT_TEXT ),
                "{$class} is neither checked nor listed as taking no text" );
        }
    }
}
