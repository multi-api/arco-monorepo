<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Deploy;

use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Config\ConfigResolver;
use Multiapi\Arco\Config\Runtime;
use Multiapi\Arco\Deploy\ManagedRuntime;
use PHPUnit\Framework\TestCase;

final class ManagedRuntimeTest extends TestCase
{
    private string|false $endpoint;

    protected function setUp(): void
    {
        $this->endpoint = getenv('AWS_ENDPOINT_URL');
        putenv('AWS_ENDPOINT_URL');
    }

    protected function tearDown(): void
    {
        putenv($this->endpoint === false ? 'AWS_ENDPOINT_URL' : "AWS_ENDPOINT_URL={$this->endpoint}");
    }

    private static function config(bool $managed = true, ?callable $runtime = null): AppConfig
    {
        $app = App::make('shop')->region('eu-west-1')->managed($managed);
        if ($runtime !== null) {
            $app->runtime(\Closure::fromCallable($runtime));
        }
        return ConfigResolver::resolve($app->environment('production')->toArray(), 'production');
    }

    public function test_the_runtime_name_and_arn(): void
    {
        self::assertSame('arco-php-85', ManagedRuntime::name('8.5'));
        self::assertSame('arn:aws:lambda:eu-west-1:742779410713:runtime/arco-php-85', ManagedRuntime::arn('eu-west-1', '8.5'));
    }

    public function test_the_minor_comes_from_php_then_the_build_id_then_the_default(): void
    {
        self::assertSame('8.5', ManagedRuntime::minor(self::config()));
        self::assertSame('8.4', ManagedRuntime::minor(self::config(runtime: fn (Runtime $r) => $r->php('8.4'))));
        self::assertSame('8.4', ManagedRuntime::minor(self::config(runtime: fn (Runtime $r) => $r->build('php8.4.14-fp1.13.0-r1'))));
        self::assertSame('8.5', ManagedRuntime::minor(self::config(runtime: fn (Runtime $r) => $r->build('1.13.0-r2'))), 'an old id names no PHP');
    }

    public function test_it_applies_to_managed_php_apps_on_aws_only(): void
    {
        self::assertTrue(ManagedRuntime::applies(self::config()));
        self::assertFalse(ManagedRuntime::applies(self::config(false)));

        $raw = App::make('shop')->region('eu-west-1')->managed()->environment('production')->toArray();
        $raw['process'] = ['language' => 'go'];
        self::assertFalse(ManagedRuntime::applies(ConfigResolver::resolve($raw, 'production')), 'process apps');

        putenv('AWS_ENDPOINT_URL=http://localhost:4566');
        self::assertFalse(ManagedRuntime::servesCustomRuntimes());
        self::assertFalse(ManagedRuntime::applies(self::config()));
        self::assertSame([], ManagedRuntime::settings(self::config()));
    }

    public function test_the_function_settings(): void
    {
        self::assertSame([
            'Runtime' => 'custom',
            'RuntimeConfig' => ['RuntimeArn' => 'arn:aws:lambda:eu-west-1:742779410713:runtime/arco-php-85', 'RuntimeAlias' => 'c1'],
        ], ManagedRuntime::settings(self::config()));
        self::assertSame([], ManagedRuntime::settings(self::config(false)));
    }
}
