<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Integration;

use Multiapi\Arco\Binary\BinaryProvider;
use Multiapi\Arco\Binary\RuntimeManifest;
use Multiapi\Arco\Laravel\LaravelPreset;
use Multiapi\Arco\Package\ConsolePackager;
use Multiapi\Arco\Package\PackageReader;
use Multiapi\Arco\Tests\Support\RuntimeApiEmulator;
use Multiapi\Arco\Tests\Support\SiblingContainers;
use Multiapi\Arco\Tests\Support\TempPaths;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use ZipArchive;

/**
 * An HTTP function of the packaged Laravel app (the console zip with ARCO_HTTP_FUNCTION), run in
 * the provided.al2023 image the way Lambda runs it, fed Function URL events by the Runtime API emulator.
 */
#[Group('integration')]
final class HttpRuntimeTest extends TestCase
{
    private const EXAMPLE = __DIR__ . '/../../examples/laravel';
    private const IMAGE = 'public.ecr.aws/lambda/provided:al2023';
    private ?string $container = null;
    private ?RuntimeApiEmulator $api = null;

    protected function setUp(): void
    {
        $docker = new Process(['docker', 'info']);
        $docker->run();
        if (! $docker->isSuccessful()) {
            self::markTestSkipped('Docker is not available.');
        }
    }

    protected function tearDown(): void
    {
        if ($this->container !== null) {
            (new Process(['docker', 'rm', '-f', $this->container]))->run();
        }
        $this->api?->stop();
    }

    public function test_a_function_url_event_gets_an_http_response(): void
    {
        $this->start($this->task());

        $up = $this->invoke(self::event('/up'));
        self::assertSame(200, $up['statusCode'], $this->logs());

        $mode = $this->invoke(self::event('/arco-mode'));
        self::assertSame(200, $mode['statusCode'], $this->logs());
        $body = json_decode($mode['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($body['console'], 'the app boots in web mode: runningInConsole() is false');
        self::assertSame('cli', $body['sapi'], 'the same CLI PHP serves the loop');

        $unlisted = $this->invoke(self::event('/arco-check'));
        self::assertSame(404, $unlisted['statusCode']);
        self::assertSame('not-served', $unlisted['headers']['x-arco-http']);

        $check = $this->invoke(self::event('/.arco-http-check'));
        self::assertSame(404, $check['statusCode']);
        self::assertSame('not-served', $check['headers']['x-arco-http'], 'the deploy check depends on this header');
        self::assertNull($this->api?->initError());
    }

    public function test_event_mode_serves_any_path_and_warm(): void
    {
        $this->start($this->task(), ['ARCO_WEB_MODE' => 'event', 'ARCO_HTTP_FUNCTION' => null, 'ARCO_HTTP_ROUTES' => null]);

        $warm = $this->invoke(['arco' => 'warm']);
        self::assertSame(['arco' => 'warm'], $warm, $this->logs());

        $mode = $this->invoke(self::event('/arco-mode'));
        self::assertSame(200, $mode['statusCode'], $this->logs());
        $body = json_decode($mode['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($body['console']);
        self::assertNull($this->api?->initError());
    }

    public function test_event_mode_without_arco_laravel_0_30_is_init_error(): void
    {
        $task = $this->task();
        unlink("$task/app/vendor/multiapi/arco-laravel/src/Http/LoopOptions.php");
        $this->start($task, ['ARCO_WEB_MODE' => 'event', 'ARCO_HTTP_FUNCTION' => null, 'ARCO_HTTP_ROUTES' => null]);

        $api = $this->api ?? throw new \LogicException('No emulator.');
        $error = null;
        for ($i = 0; $i < 90 && $error === null; $i++) {
            $error = $api->initError();
            if ($error === null) {
                sleep(1);
            }
        }
        self::assertNotNull($error, $this->logs());
        self::assertStringContainsString('Arco.HttpInit', json_encode($error, JSON_THROW_ON_ERROR));
        self::assertStringContainsString('^0.30', json_encode($error, JSON_THROW_ON_ERROR));
    }

    public function test_behind_cloudfront_the_viewer_host_and_address_reach_the_app(): void
    {
        $this->start($this->task(), ['ARCO_HTTP_BEHIND_CLOUDFRONT' => '1']);
        $event = self::event('/arco-mode');
        $event['headers']['x-forwarded-host'] = 'shop.example.com';
        $event['headers']['cloudfront-viewer-address'] = '2001:db8::1:443';
        $body = json_decode($this->invoke($event)['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('shop.example.com', $body['host'], $this->logs());
        self::assertSame('2001:db8::1', $body['ip']);
    }

    public function test_without_the_flag_the_viewer_headers_are_ignored(): void
    {
        $this->start($this->task());
        $event = self::event('/arco-mode');
        $event['headers']['x-forwarded-host'] = 'shop.example.com';
        $event['headers']['cloudfront-viewer-address'] = '198.51.100.1:443';
        $body = json_decode($this->invoke($event)['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('abc.lambda-url.us-east-1.on.aws', $body['host']);
        self::assertSame('203.0.113.9', $body['ip']);
    }

    /** @return array<string, mixed> */
    private function invoke(array $event): array
    {
        $api = $this->api ?? throw new \LogicException('No emulator.');
        $reply = $api->await($api->enqueue($event), 90);
        self::assertSame('response', $reply['type'], $reply['body'] . $this->logs());
        /** @var array<string, mixed> */
        return json_decode($reply['body'], true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> A Function URL event (payload format 2.0). */
    private static function event(string $path): array
    {
        return [
            'version' => '2.0', 'routeKey' => '$default', 'rawPath' => $path, 'rawQueryString' => '', 'headers' => ['host' => 'abc.lambda-url.us-east-1.on.aws'],
            'requestContext' => [
                'accountId' => 'anonymous', 'domainName' => 'abc.lambda-url.us-east-1.on.aws', 'requestId' => 'it-http-1', 'time' => '01/Dec/2026:10:00:00 +0000', 'timeEpoch' => 1796119200000,
                'http' => ['method' => 'GET', 'path' => $path, 'protocol' => 'HTTP/1.1', 'sourceIp' => '203.0.113.9', 'userAgent' => 'it'],
            ],
            'isBase64Encoded' => false,
        ];
    }

    /** The console zip of the example app (the real CLI packages it), unzipped like Lambda, with this checkout's arco-laravel. */
    private function task(): string
    {
        $build = RuntimeManifest::load()->resolve(null, null);
        $phpCli = BinaryProvider::default()->phpCli($build);
        self::assertNotNull($phpCli, "The default build {$build->id} has no PHP CLI.");
        // A shared temp directory: the Lambda container bind-mounts the task unzipped there.
        $work = TempPaths::shared('arco-http-it-');
        mkdir($work, 0777, true);
        $package = new Process([PHP_BINARY, __DIR__ . '/../../packages/arco/bin/arco', 'package', '--env=ci', "--output=$work/package.zip", '--no-interaction'], (string) realpath(self::EXAMPLE), null, null, 900);
        $package->run();
        self::assertTrue($package->isSuccessful(), $package->getOutput() . $package->getErrorOutput());
        $console = ConsolePackager::fromWeb(PackageReader::open("$work/package.zip"), "$work/console", $phpCli);

        $task = "$work/task";
        $zip = new ZipArchive();
        self::assertTrue($zip->open($console->package->path));
        $zip->extractTo($task);
        $stat = $zip->statName('bin/php');
        self::assertNotFalse($stat);
        // ZipArchive drops the mode; Lambda keeps the zip's Unix mode.
        self::assertTrue($zip->getExternalAttributesIndex($stat['index'], $os, $attributes));
        chmod("$task/bin/php", ($attributes >> 16) & 0777);
        $zip->close();
        self::assertFileExists("$task/runtime/http.php");
        self::assertFileExists("$task/runtime/http-loop.php");
        (new Filesystem())->mirror(__DIR__ . '/../../packages/arco-laravel/src', "$task/app/vendor/multiapi/arco-laravel/src", null, ['override' => true]);
        return $task;
    }

    /** @param array<string, string|null> $override environment changes; null removes a variable */
    private function start(string $task, array $override = []): void
    {
        $this->api = new RuntimeApiEmulator(SiblingContainers::BIND);
        $this->container = 'arco-http-it-' . bin2hex(random_bytes(3));
        // As a deploy does (DeployPipeline::variables): the preset's defaults first, LARAVEL_STORAGE_PATH among them.
        $env = [
            ...(new LaravelPreset())->defaultVariables(),
            'AWS_LAMBDA_RUNTIME_API' => SiblingContainers::testHost() . ":{$this->api->port}", 'LAMBDA_TASK_ROOT' => '/var/task', 'AWS_REGION' => 'us-east-1',
            'AWS_DEFAULT_REGION' => 'us-east-1', 'AWS_ACCESS_KEY_ID' => 'AKIDTEST', 'AWS_SECRET_ACCESS_KEY' => 'secret', 'AWS_SESSION_TOKEN' => 'token',
            'ARCO' => '1', 'ARCO_HTTP_FUNCTION' => 'reports', 'ARCO_HTTP_ROUTES' => json_encode(['/up', '/arco-mode'], JSON_UNESCAPED_SLASHES),
            'APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'APP_KEY' => 'base64:' . base64_encode(str_repeat('a', 32)),
            ...$extraEnv,
        ];
        foreach ($override as $name => $value) {
            if ($value === null) {
                unset($env[$name]);
            } else {
                $env[$name] = $value;
            }
        }
        $command = ['docker', 'run', '-d', '--name', $this->container, '--platform', 'linux/arm64',
            '--read-only', '--tmpfs', '/tmp:size=1024m,exec', '--cpus', '2', '--memory', '2g',
            ...SiblingContainers::runOptions(),
            '-v', "$task:/var/task:ro", '-w', '/var/task'];
        foreach ($env as $name => $value) {
            array_push($command, '-e', "$name=$value");
        }
        array_push($command, '--entrypoint', 'sh', self::IMAGE, '/var/task/bootstrap');
        $run = new Process($command);
        $run->run();
        self::assertTrue($run->isSuccessful(), $run->getErrorOutput());
    }

    private function logs(): string
    {
        $logs = new Process(['docker', 'logs', (string) $this->container]);
        $logs->run();
        return $logs->getOutput() . $logs->getErrorOutput();
    }
}
