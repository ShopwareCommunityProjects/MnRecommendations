<?php declare(strict_types=1);

namespace Mn\Recommendations\Tests\Integration\StoreApi;

use Mn\Recommendations\StoreApi\StoreApiConventions;
use Mn\Recommendations\Tests\Integration\IntegrationTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * FEAT-0008 R16: every route of StoreApiConventions is in Shopware's
 * generated Store API reference (`/store-api/_info/openapi3.json`) with a
 * description, the tag *Recommendations* and its response schema, and is
 * listed in docs/compatibility.md.
 *
 * The schema fragment keeps its paths even when no route exists, so the
 * test also checks the router: each route exists with its path and methods,
 * and every router path under `/store-api/mn-recommendations` is one of them.
 */
class OpenApiSchemaTest extends IntegrationTestCase
{
    use StoreApiTestTrait;

    protected function tearDown(): void
    {
        try {
            $this->tearDownStoreApi();
        } finally {
            parent::tearDown();
        }
    }

    public function testEveryRouteIsInTheGeneratedStoreApiReferenceAndTheRouter(): void
    {
        $channel = $this->createHeadlessChannel();
        $schema = static::json($this->storeApi($channel, 'GET', '/store-api/_info/openapi3.json'));
        static::assertIsArray($schema['paths'] ?? null);
        $paths = $schema['paths'];
        $components = \is_array($schema['components'] ?? null) && \is_array($schema['components']['schemas'] ?? null) ? $schema['components']['schemas'] : [];
        $router = static::container()->get('router');
        static::assertInstanceOf(RouterInterface::class, $router);
        $routes = $router->getRouteCollection();
        $compatibility = file_get_contents(\dirname(__DIR__, 3) . '/docs/compatibility.md');
        static::assertIsString($compatibility);

        // the other way round: no route of the plugin is missing from the conventions (and so from this check)
        foreach ($routes->all() as $name => $route) {
            if (str_starts_with($route->getPath(), StoreApiConventions::PATH_PREFIX . '/mn-recommendations')) {
                static::assertArrayHasKey($name, StoreApiConventions::ROUTES, $name . ' (' . $route->getPath() . ') is in StoreApiConventions::ROUTES');
            }
        }

        foreach (StoreApiConventions::ROUTES as $name => [$path, $methods]) {
            $route = $routes->get($name);
            static::assertNotNull($route, $name . ': the route exists');
            static::assertSame($path, $route->getPath(), $name . ': path');
            $routeMethods = $route->getMethods();
            sort($routeMethods);
            $expectedMethods = $methods;
            sort($expectedMethods);
            static::assertSame($expectedMethods, $routeMethods, $name . ': methods');

            static::assertStringContainsString('`' . $name . '`', $compatibility, $name . ': listed in docs/compatibility.md');
            static::assertStringContainsString('`' . $path . '`', $compatibility, $name . ': its path is listed in docs/compatibility.md');

            $openApiPath = StoreApiConventions::openApiPath($path);
            static::assertIsArray($paths[$openApiPath] ?? null, $name . ': ' . $openApiPath . ' is in the reference');
            foreach ($methods as $method) {
                $label = $name . ' ' . $method . ' ' . $openApiPath;
                $operation = $paths[$openApiPath][strtolower($method)] ?? null;
                static::assertIsArray($operation, $label . ': in the reference');
                static::assertIsString($operation['description'] ?? null, $label . ': description');
                static::assertNotSame('', trim($operation['description']), $label . ': description');
                static::assertContains('Recommendations', \is_array($operation['tags'] ?? null) ? $operation['tags'] : [], $label . ': tag');
                $this->assertSuccessResponse($label, $operation, $components);
            }
        }
    }

    /**
     * The success response has a description and, unless it is a 204, a
     * JSON schema whose referenced component is in the reference.
     *
     * @param array<array-key, mixed> $operation
     * @param array<array-key, mixed> $components
     */
    private function assertSuccessResponse(string $label, array $operation, array $components): void
    {
        $responses = \is_array($operation['responses'] ?? null) ? $operation['responses'] : [];
        $success = array_values(array_filter(array_keys($responses), static fn (int|string $status): bool => (int) $status >= 200 && (int) $status < 300));
        static::assertCount(1, $success, $label . ': one success response');
        $status = (int) $success[0];
        $response = $responses[$success[0]];
        static::assertIsArray($response, $label);
        static::assertIsString($response['description'] ?? null, $label . ': response description');
        if ($status === 204) {
            return;
        }

        $schema = $response['content']['application/json']['schema'] ?? null;
        static::assertIsArray($schema, $label . ': response schema');
        $ref = $schema['$ref'] ?? null;
        static::assertIsString($ref, $label . ': response schema is a component');
        $component = substr($ref, \strlen('#/components/schemas/'));
        static::assertIsArray($components[$component] ?? null, $label . ': component ' . $component . ' is in the reference');
    }
}
