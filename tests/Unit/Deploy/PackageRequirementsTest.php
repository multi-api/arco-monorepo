<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Deploy;

use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\ConfigResolver;
use Multiapi\Arco\Config\Environment;
use Multiapi\Arco\Deploy\PackageRequirements;
use PHPUnit\Framework\TestCase;

final class PackageRequirementsTest extends TestCase
{
    /** @return array<string, list<string>> feature => requirements */
    private static function requirements(App $app): array
    {
        $config = ConfigResolver::resolve($app->region('us-east-1')->environment('production', fn (Environment $e) => $e)->toArray(), 'production');
        return array_map(static fn (array $list): array => array_column($list, 0), PackageRequirements::forConfig($config));
    }

    public function test_features(): void
    {
        self::assertSame(['queue()' => ['multiapi/arco-laravel:^0.34', 'aws/aws-sdk-php']], self::requirements(App::make('shop')->queue('jobs')));
        self::assertSame(
            ['storage()' => ['league/flysystem-aws-s3-v3:^3.0', 'aws/aws-sdk-php', 'multiapi/arco-laravel:^0.34']],
            self::requirements(App::make('shop')->storage('files')),
        );
        self::assertSame(['cache()' => ['aws/aws-sdk-php']], self::requirements(App::make('shop')->cache()));
        self::assertSame(
            ['failedJobsTable()' => ['aws/aws-sdk-php', 'multiapi/arco-laravel:^0.34']],
            self::requirements(App::make('shop')->failedJobsTable()),
        );
        self::assertSame([], self::requirements(App::make('shop')));
    }

    public function test_http_needs_the_loop_class(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->http('usage', routes: ['/api/usage'])->environment('production', fn (Environment $e) => $e)->toArray(), 'production');
        self::assertSame(
            ['http()' => [['multiapi/arco-laravel:^0.34', 'vendor/multiapi/arco-laravel/src/Http/LambdaHttpLoop.php', null]]],
            PackageRequirements::forConfig($config),
        );
    }

    public function test_event_mode_requires_loop_options(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->web('event')->environment('production', fn (Environment $e) => $e)->toArray(), 'production');
        self::assertSame(
            ["web('event')" => [['multiapi/arco-laravel:^0.34', 'vendor/multiapi/arco-laravel/src/Http/LoopOptions.php', null]]],
            PackageRequirements::forConfig($config),
        );
    }

    public function test_via_domain_needs_a_loop_that_knows_trusted_proxy(): void
    {
        $app = App::make('shop')->region('us-east-1')->domain('shop.example.com')->http('status', routes: ['/s'], via: 'domain');
        $config = ConfigResolver::resolve($app->environment('production', fn (Environment $e) => $e)->toArray(), 'production');
        $features = PackageRequirements::forConfig($config);
        self::assertSame(
            ['multiapi/arco-laravel:^0.34', 'vendor/multiapi/arco-laravel/src/Http/LambdaHttpLoop.php', 'trustedProxy'],
            $features["http(via: 'domain')"][0],
        );
        self::assertArrayHasKey('http()', $features);

        $url = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->http('status', routes: ['/s'])->environment('production', fn (Environment $e) => $e)->toArray(), 'production');
        self::assertArrayNotHasKey("http(via: 'domain')", PackageRequirements::forConfig($url));
    }

    public function test_a_cdn_storage_needs_the_bridge_that_signs_cloudfront_urls(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->domain('shop.example.com')->storage('files', cdn: true)->environment('production', fn (Environment $e) => $e)->toArray(), 'production');
        $features = PackageRequirements::forConfig($config);
        self::assertSame([['multiapi/arco-laravel:^0.34', 'vendor/multiapi/arco-laravel/src/Storage/CloudFrontS3Adapter.php', null]], $features['storage(cdn)']);
        self::assertFileExists(dirname(__DIR__, 3) . '/packages/arco-laravel/' . substr($features['storage(cdn)'][0][1], strlen('vendor/multiapi/arco-laravel/')));

        $plain = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->storage('files')->environment('production', fn (Environment $e) => $e)->toArray(), 'production');
        self::assertArrayNotHasKey('storage(cdn)', PackageRequirements::forConfig($plain));
    }

    public function test_the_via_domain_marker_is_in_the_real_loop_file(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->domain('shop.example.com')->http('status', routes: ['/s'], via: 'domain')->environment('production', fn (Environment $e) => $e)->toArray(), 'production');
        [, , $marker] = PackageRequirements::forConfig($config)["http(via: 'domain')"][0];
        self::assertNotNull($marker);
        $file = dirname(__DIR__, 3) . '/packages/arco-laravel/src/Http/LambdaHttpLoop.php';
        self::assertFileExists($file);
        self::assertStringContainsString($marker, (string) file_get_contents($file));
    }

    public function test_paths_are_relative_to_the_app_root(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->queue('jobs')->environment('production', fn (Environment $e) => $e)->toArray(), 'production');
        foreach (PackageRequirements::forConfig($config) as $requirements) {
            foreach ($requirements as [, $path]) {
                self::assertStringStartsWith('vendor/', $path);
            }
        }
    }
}
