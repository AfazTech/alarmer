<?php

namespace Tests\Feature;

use App\Modules\Identity\Application\ApiKeys;
use Illuminate\Http\Request;
use Tests\TestCase;

final class DeveloperContractTest extends TestCase
{
    public function test_documented_operations_have_routes_and_valid_scopes(): void
    {
        $document = json_decode(file_get_contents(base_path('docs/openapi.json')), true, flags: JSON_THROW_ON_ERROR);
        $routes = app('router')->getRoutes();
        foreach ($document['paths'] as $path => $operations) {
            foreach ($operations as $method => $operation) {
                $uri = preg_replace_callback('/\{(\w+)\}/', fn ($match) => match ($match[1]) {
                    'channel' => 'telegram',
                    'dataset' => 'alerts',
                    default => '01J00000000000000000000000',
                }, $path);
                $route = $routes->match(Request::create('/api/v1'.$uri, strtoupper($method)));
                $this->assertContains(strtoupper($method), $route->methods());
                $this->assertNotEmpty($operation['security']);
                foreach ($operation['security'] as $requirement) {
                    foreach (array_keys($requirement) as $scheme) {
                        $this->assertArrayHasKey($scheme, $document['components']['securitySchemes']);
                    }
                }
                if (isset($operation['x-required-scope'])) {
                    $this->assertContains($operation['x-required-scope'], ApiKeys::SCOPES);
                }
            }
        }
    }
}
