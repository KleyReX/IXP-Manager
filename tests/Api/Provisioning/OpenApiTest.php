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

namespace Tests\Api\Provisioning;

use Symfony\Component\Yaml\Yaml;

use IXP\Http\Requests\Customer\Store as StoreCustomer;
use IXP\Models\Customer;

use Tests\TestCase;

/**
 * The OpenAPI description against the routes and rules it describes - for what a client
 * generated from it would get wrong.
 *
 * @author     KleyReX
 * @category   IXP
 * @package    Tests\Api\Provisioning
 * @copyright  Copyright (C) 2026 KleyReX
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU GPL V2.0
 */
class OpenApiTest extends TestCase
{
    private const string PREFIX = 'admin/api/v4/provisioning';

    /**
     * @return array<string,mixed>
     */
    private function spec(): array
    {
        if( !class_exists( Yaml::class ) ) {
            $this->markTestSkipped( 'symfony/yaml is not installed' );
        }

        return Yaml::parseFile( base_path( 'docs/provisioning-api.openapi.yaml' ) );
    }

    /**
     * Every route is described, and so is every answer the guards in front of every route can
     * give: 401 and 403 from the key and the allow-lists, 422 for an invalid X-Correlation-Id,
     * 429 from the rate limit - and the X-Correlation-Id header itself.
     *
     * Regression test: the 422 for an invalid X-Correlation-Id, which RecordWebhookOrigin gives
     * on every route, was missing from 28 operations.
     */
    public function test_every_route_and_the_answers_of_its_guards_are_described(): void
    {
        $paths   = $this->spec()[ 'paths' ];
        $checked = 0;

        foreach( \Route::getRoutes() as $route ) {
            if( !str_starts_with( $route->uri(), self::PREFIX . '/' ) ) {
                continue;
            }

            $path = substr( $route->uri(), strlen( self::PREFIX ) );

            foreach( array_diff( $route->methods(), [ 'HEAD' ] ) as $method ) {
                $operation = $paths[ $path ][ strtolower( $method ) ] ?? null;

                $this->assertIsArray( $operation, "{$method} {$path} is not described" );

                foreach( [ '401', '403', '422', '429' ] as $status ) {
                    $this->assertArrayHasKey( $status, $operation[ 'responses' ], "{$method} {$path}: no {$status}" );
                }

                $parameters = array_column( array_merge( $paths[ $path ][ 'parameters' ] ?? [], $operation[ 'parameters' ] ?? [] ), '$ref' );

                $this->assertContains( '#/components/parameters/CorrelationId', $parameters, "{$method} {$path}: no X-Correlation-Id" );

                $checked++;
            }
        }

        $this->assertGreaterThan( 50, $checked );
    }

    /**
     * Where an operation describes a 422 of its own, that description names the invalid
     * X-Correlation-Id as well - OpenAPI has one answer per status code.
     */
    public function test_a_422_of_its_own_mentions_the_correlation_id(): void
    {
        foreach( $this->spec()[ 'paths' ] as $path => $operations ) {
            foreach( $operations as $method => $operation ) {
                $answer = $operation[ 'responses' ][ '422' ] ?? null;

                if( !is_array( $answer ) || isset( $answer[ '$ref' ] ) ) {
                    continue;
                }

                $this->assertStringContainsString( 'X-Correlation-Id', $answer[ 'description' ], "{$method} {$path}" );
            }
        }
    }

    /**
     * Every component is referenced: one which nothing references describes nothing a client
     * generated from the file would see.
     */
    public function test_every_component_is_referenced(): void
    {
        $spec = $this->spec();
        $refs = [];

        array_walk_recursive( $spec, function( mixed $value, int|string $key ) use ( &$refs ): void {
            if( $key === '$ref' && is_string( $value ) ) {
                $refs[ $value ] = true;
            }
        } );

        foreach( $spec[ 'components' ] as $kind => $components ) {
            // referenced by `security`, not by `$ref`
            if( $kind === 'securitySchemes' ) {
                continue;
            }

            foreach( array_keys( $components ) as $name ) {
                $this->assertArrayHasKey( "#/components/{$kind}/{$name}", $refs, "{$kind}/{$name} is referenced nowhere" );
            }
        }
    }

    /**
     * The pattern of the peering macros accepts what the web rule accepts. That rule is
     * case-insensitive; a JSON schema pattern has no flags, so the pattern spells both cases out.
     */
    public function test_the_peering_macro_pattern_is_the_web_rule(): void
    {
        $rules = ( new StoreCustomer() )->merge( [ 'type' => Customer::TYPE_FULL ] )->rules();

        foreach( [ 'peeringmacro', 'peeringmacrov6' ] as $field ) {
            $web  = substr( (string)collect( $rules[ $field ] )->first( fn( $r ) => is_string( $r ) && str_starts_with( $r, 'regex:' ) ), 6 );
            $spec = '~' . $this->spec()[ 'components' ][ 'schemas' ][ 'MemberInput' ][ 'properties' ][ $field ][ 'pattern' ] . '~u';

            foreach( [ 'AS-EXAMPLE', 'as-example', 'As-Ex-1', 'AS64500:AS-CUSTOMERS', 'as64500:as-customers', 'AS64500',
                         'AS0', 'AS-', 'AS64500:', 'example', 'AS-EX AMPLE', 'AS-EXAMPLE-' ] as $value ) {
                $this->assertSame( preg_match( $web, $value ), preg_match( $spec, $value ), "{$field}: {$value}" );
            }
        }
    }
}
