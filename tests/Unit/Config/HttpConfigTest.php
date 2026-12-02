<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Config;

use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\ConfigLayer;
use Multiapi\Arco\Config\ConfigResolver;
use Multiapi\Arco\Config\Environment;
use Multiapi\Arco\Config\HttpConfig;
use Multiapi\Arco\Config\Validator;
use Multiapi\Arco\Tests\Support\TempPaths;
use PHPUnit\Framework\TestCase;

final class HttpConfigTest extends TestCase
{
    private static function app(): App
    {
        return App::make('shop')->region('us-east-1')->http('reports', routes: ['/r']);
    }

    public function test_an_environment_merges_over_the_app(): void
    {
        $app = self::app()->environment('production', fn (Environment $e) => $e->http('reports', memory: 512));
        $config = ConfigResolver::resolve($app->toArray(), 'production');
        self::assertEquals([new HttpConfig('reports', ['/r'], 30, 512, null)], $config->http);
    }

    public function test_an_environment_can_drop_an_entry(): void
    {
        $app = self::app()->environment('production')->environment('staging', fn (Environment $e) => $e->http('reports', false));
        self::assertSame([], ConfigResolver::resolve($app->toArray(), 'staging')->http);
        self::assertCount(1, ConfigResolver::resolve($app->toArray(), 'production')->http);
    }

    public function test_options_and_declaration_order(): void
    {
        $app = self::app()->http('a', routes: ['/a/*'], timeout: 5, memory: 128, maxInstances: 3)->environment('production');
        $http = ConfigResolver::resolve($app->toArray(), 'production')->http;
        self::assertSame(['reports', 'a'], array_map(fn (HttpConfig $h): string => $h->name, $http));
        self::assertEquals(new HttpConfig('a', ['/a/*'], 5, 128, 3), $http[1]);
    }

    public function test_repeated_calls_accumulate(): void
    {
        $app = self::app()->http('reports', timeout: 60)->environment('production');
        self::assertEquals([new HttpConfig('reports', ['/r'], 60)], ConfigResolver::resolve($app->toArray(), 'production')->http);
    }

    public function test_no_http_keeps_the_shape(): void
    {
        self::assertArrayNotHasKey('http', App::make('shop')->environment('production')->toArray());
        self::assertSame([], ConfigResolver::resolve(App::make('shop')->environment('production')->toArray(), 'production')->http);
    }

    public function test_function_names(): void
    {
        $config = ConfigResolver::resolve(self::app()->environment('production')->toArray(), 'production');
        self::assertSame('shop-production-http-reports', $config->httpFunctionName('reports'));
        self::assertSame('shop-production-http-', $config->httpFunctionPrefix());
    }

    // Validator

    private static function projectDir(): string
    {
        $dir = TempPaths::path('arco-http-config-');
        mkdir($dir, 0777, true);
        return $dir;
    }

    /** @return list<array{key: string, params: array<string, string|int>}> */
    private static function errors(App $app, bool $process = false): array
    {
        $raw = $app->toArray();
        if ($process) {
            $raw['process'] = ['language' => 'go'];
        }
        return (new Validator())->validate(ConfigResolver::resolve($raw, 'production'), self::projectDir())->errors;
    }

    /** @return list<string> */
    private static function keys(App $app, bool $process = false): array
    {
        return array_map(fn (array $e): string => $e['key'], self::errors($app, $process));
    }

    private static function base(): App
    {
        return App::make('shop')->region('us-east-1')->environment('production');
    }

    public function test_a_valid_entry_has_no_http_errors(): void
    {
        $keys = self::keys(self::base()->http('reports', routes: ['/r', '/h/*'], timeout: 900, memory: 10240, maxInstances: 1));
        self::assertSame([], array_values(array_filter($keys, fn (string $k): bool => str_starts_with($k, 'config.http'))));
    }

    public function test_routes_are_required(): void
    {
        self::assertContains(['key' => 'config.http_routes_missing', 'params' => ['name' => 'reports']], self::errors(self::base()->http('reports')));
        self::assertContains('config.http_routes_missing', self::keys(self::base()->http('reports', routes: [])));
    }

    public function test_an_invalid_route(): void
    {
        self::assertContains(['key' => 'config.http_route_invalid', 'params' => ['name' => 'reports', 'route' => '/{id}']], self::errors(self::base()->http('reports', routes: ['/ok', '/{id}'])));
    }

    public function test_a_route_with_a_percent_is_invalid(): void
    {
        self::assertContains(['key' => 'config.http_route_invalid', 'params' => ['name' => 'reports', 'route' => '/a%20b']], self::errors(self::base()->http('reports', routes: ['/a%20b'])));
    }

    public function test_a_route_that_is_not_a_string_is_invalid_not_missing(): void
    {
        $errors = self::errors(self::base()->http('reports', routes: ['/ok', 5, ['/x'], null]));
        self::assertNotContains('config.http_routes_missing', array_column($errors, 'key'));
        self::assertSame(
            [['key' => 'config.http_route_invalid', 'params' => ['name' => 'reports', 'route' => '(int)']], ['key' => 'config.http_route_invalid', 'params' => ['name' => 'reports', 'route' => '(array)']], ['key' => 'config.http_route_invalid', 'params' => ['name' => 'reports', 'route' => '(null)']]],
            array_values(array_filter($errors, fn (array $e): bool => $e['key'] === 'config.http_route_invalid')),
        );
        self::assertSame(['/ok'], ConfigResolver::resolve(self::base()->http('reports', routes: ['/ok', 5])->toArray(), 'production')->http[0]->routes, 'only strings are routes');
    }

    public function test_the_name(): void
    {
        self::assertContains(['key' => 'config.http_name_invalid', 'params' => ['name' => 'Bad_Name']], self::errors(self::base()->http('Bad_Name', routes: ['/r'])));
    }

    public function test_the_name_must_fit_the_function_name(): void
    {
        $name = str_repeat('a', 50);
        self::assertContains(
            ['key' => 'config.http_name_too_long', 'params' => ['name' => $name, 'function' => "shop-production-http-$name"]],
            self::errors(self::base()->http($name, routes: ['/r'])),
        );
        self::assertNotContains('config.http_name_too_long', self::keys(self::base()->http(str_repeat('a', 64 - strlen('shop-production-http-')), routes: ['/r'])));
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function limits(): iterable
    {
        yield 'timeout 0' => ['config.http_timeout_invalid', 'timeout', 0];
        yield 'timeout 901' => ['config.http_timeout_invalid', 'timeout', 901];
        yield 'memory 64' => ['config.http_memory_invalid', 'memory', 64];
        yield 'memory 10241' => ['config.http_memory_invalid', 'memory', 10241];
        yield 'maxInstances 0' => ['config.http_max_instances_invalid', 'maxInstances', 0];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('limits')]
    public function test_limits(string $key, string $option, int $value): void
    {
        $app = self::base();
        match ($option) {
            'timeout' => $app->http('reports', routes: ['/r'], timeout: $value),
            'memory' => $app->http('reports', routes: ['/r'], memory: $value),
            default => $app->http('reports', routes: ['/r'], maxInstances: $value),
        };
        $errors = self::errors($app);
        self::assertContains(['key' => $key, 'params' => ['name' => 'reports', 'value' => $value]], $errors);
    }

    public function test_a_process_app_cannot_use_http(): void
    {
        self::assertContains(['key' => 'config.http_requires_laravel', 'params' => ['name' => 'reports']], self::errors(self::base()->http('reports', routes: ['/r']), true));
    }

    /**
     * @param array<string, array<string, mixed>> $http
     * @return list<string> the config.http_* error keys of a layer-only app with these http entries
     */
    private static function layerKeys(array $http): array
    {
        $layer = new ConfigLayer('layer.json', 'shop', 'us-east-1', 'production', ['http' => $http]);
        $config = ConfigResolver::resolve(ConfigResolver::layerOnly($layer), 'production', $layer);
        $keys = array_map(fn (array $e): string => $e['key'], (new Validator())->validate($config, self::projectDir())->errors);
        return array_values(array_filter($keys, fn (string $k): bool => str_starts_with($k, 'config.http')));
    }

    public function test_layer_entries_get_the_same_validation_as_http(): void
    {
        self::assertSame([], self::layerKeys(['reports' => ['routes' => ['/r', '/h/*'], 'timeout' => 900]]));
        self::assertSame(['config.http_routes_missing'], self::layerKeys(['reports' => []]));
        self::assertSame(['config.http_route_invalid'], self::layerKeys(['reports' => ['routes' => ['/{id}']]]));
        self::assertSame(['config.http_name_invalid'], self::layerKeys(['Bad_Name' => ['routes' => ['/r']]]));
        self::assertSame(['config.http_timeout_invalid'], self::layerKeys(['reports' => ['routes' => ['/r'], 'timeout' => 901]]));
    }

    public function test_a_layer_http_entry_on_a_process_app_needs_laravel(): void
    {
        $layer = new ConfigLayer('layer.json', 'shop', 'us-east-1', 'production', ['http' => ['reports' => ['routes' => ['/r']]]]);
        $raw = ConfigResolver::layerOnly($layer);
        $raw['process'] = ['language' => 'go'];
        $config = ConfigResolver::resolve($raw, 'production', $layer);

        $keys = array_map(fn (array $e): string => $e['key'], (new Validator())->validate($config, self::projectDir())->errors);

        self::assertContains('config.http_requires_laravel', $keys);
    }
}
