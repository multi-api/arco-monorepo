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
}
