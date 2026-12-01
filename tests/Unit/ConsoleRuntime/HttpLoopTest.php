<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\ConsoleRuntime;

use Multiapi\Arco\Tests\Support\RuntimeApiEmulator;
use Multiapi\Arco\Tests\Support\TempPaths;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** Runs runtime/http-loop.php with the local PHP against an app that cannot serve HTTP functions. */
final class HttpLoopTest extends TestCase
{
    private RuntimeApiEmulator $api;
    private string $root;

    protected function setUp(): void
    {
        $this->root = TempPaths::path('arco-http-loop-');
        $fs = new Filesystem();
        $fs->mirror(__DIR__ . '/../../../packages/arco/runtime/console', "$this->root/runtime/console");
        $fs->copy(__DIR__ . '/../../../packages/arco/runtime/http-loop.php', "$this->root/runtime/http-loop.php");
        $fs->dumpFile("$this->root/app/vendor/autoload.php", '<?php');
        $fs->dumpFile("$this->root/app/bootstrap/app.php", '<?php');
        $this->api = new RuntimeApiEmulator();
    }

    protected function tearDown(): void
    {
        $this->api->stop();
    }

    public function test_an_app_without_the_http_loop_reports_an_init_error_naming_the_version(): void
    {
        $process = new Process([PHP_BINARY, "$this->root/runtime/http-loop.php"], "$this->root/app", [
            'AWS_LAMBDA_RUNTIME_API' => "127.0.0.1:{$this->api->port}",
            'LAMBDA_TASK_ROOT' => $this->root,
            'ARCO_HTTP_ROUTES' => '["/up"]',
        ]);
        $process->setTimeout(30);
        $process->run();

        self::assertSame(1, $process->getExitCode());
        $error = $this->api->initError();
        self::assertNotNull($error);
        self::assertStringContainsString('update multiapi/arco-laravel to ^0.12', $error['body']);
    }

    public function test_a_missing_autoloader_or_app_bootstrap_reports_an_init_error(): void
    {
        unlink("$this->root/app/bootstrap/app.php");
        $process = new Process([PHP_BINARY, "$this->root/runtime/http-loop.php"], "$this->root/app", [
            'AWS_LAMBDA_RUNTIME_API' => "127.0.0.1:{$this->api->port}",
            'LAMBDA_TASK_ROOT' => $this->root,
            'ARCO_HTTP_ROUTES' => '["/up"]',
        ]);
        $process->setTimeout(30);
        $process->run();

        self::assertSame(1, $process->getExitCode());
        $error = $this->api->initError();
        self::assertNotNull($error);
        self::assertSame('Arco.HttpInit', $error['type']);
        self::assertStringContainsString('bootstrap/app.php does not exist', $error['body']);
    }

    public function test_a_provider_that_throws_while_booting_reports_an_init_error_naming_the_exception(): void
    {
        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        file_put_contents("$this->root/app/vendor/autoload.php", "<?php require '$autoload';");
        mkdir("$this->root/app/bootstrap/cache", 0777, true);
        file_put_contents("$this->root/app/bootstrap/app.php", <<<'PHP'
            <?php
            class ThrowingProvider extends Illuminate\Support\ServiceProvider
            {
                public function boot(): void
                {
                    throw new RuntimeException('provider exploded');
                }
            }
            return Illuminate\Foundation\Application::configure(basePath: dirname(__DIR__))
                ->withProviders([ThrowingProvider::class])
                ->withKernels()
                ->create();
            PHP);
        $process = new Process([PHP_BINARY, "$this->root/runtime/http-loop.php"], "$this->root/app", [
            'AWS_LAMBDA_RUNTIME_API' => "127.0.0.1:{$this->api->port}",
            'LAMBDA_TASK_ROOT' => $this->root,
            'ARCO_HTTP_ROUTES' => '["/up"]',
            'APP_KEY' => 'base64:' . base64_encode(str_repeat('a', 32)),
        ]);
        $process->setTimeout(30);
        $process->run();

        self::assertSame(1, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $error = $this->api->initError();
        self::assertNotNull($error);
        self::assertSame('Arco.HttpInit', $error['type']);
        self::assertStringContainsString('RuntimeException: provider exploded', $error['body']);
    }

    public function test_a_provider_using_the_url_generator_while_booting_works_and_urls_follow_the_real_request(): void
    {
        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';
        file_put_contents("$this->root/app/vendor/autoload.php", "<?php require '$autoload';");
        mkdir("$this->root/app/bootstrap/cache", 0777, true);
        file_put_contents("$this->root/app/bootstrap/app.php", <<<'PHP'
            <?php
            class SchemeProvider extends Illuminate\Support\ServiceProvider
            {
                public function boot(): void
                {
                    Illuminate\Support\Facades\URL::forceScheme('https');
                }
            }
            return Illuminate\Foundation\Application::configure(basePath: dirname(__DIR__))
                ->withProviders([SchemeProvider::class])
                ->withRouting(using: function (): void {
                    Illuminate\Support\Facades\Route::get('/where', fn () => url('/x'));
                })
                ->withKernels()
                ->create();
            PHP);
        $process = new Process([PHP_BINARY, "$this->root/runtime/http-loop.php"], "$this->root/app", [
            'AWS_LAMBDA_RUNTIME_API' => "127.0.0.1:{$this->api->port}",
            'LAMBDA_TASK_ROOT' => $this->root,
            'ARCO_HTTP_ROUTES' => '["/where"]',
            'APP_KEY' => 'base64:' . base64_encode(str_repeat('a', 32)),
        ]);
        $process->setTimeout(60);
        $process->start();
        try {
            $reply = $this->api->await($this->api->enqueue([
                'version' => '2.0', 'rawPath' => '/where', 'rawQueryString' => '', 'headers' => ['host' => 'abc.lambda-url.us-east-1.on.aws'],
                'requestContext' => ['domainName' => 'abc.lambda-url.us-east-1.on.aws', 'http' => ['method' => 'GET', 'path' => '/where', 'sourceIp' => '5.6.7.8']],
                'isBase64Encoded' => false,
            ]), 30);
        } finally {
            $process->stop(1);
        }

        self::assertNull($this->api->initError(), $process->getOutput() . $process->getErrorOutput());
        self::assertSame('response', $reply['type'], $reply['body']);
        $response = json_decode($reply['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(200, $response['statusCode'], $reply['body']);
        self::assertSame('https://abc.lambda-url.us-east-1.on.aws/x', $response['body']);
    }
}
