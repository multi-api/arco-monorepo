<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\E2e;

use Aws\Iam\IamClient;
use Multiapi\Arco\Tests\Support\TempPaths;
use PHPUnit\Framework\Attributes\Depends;
use Symfony\Component\Process\Process;

/**
 * The checks and helpers the Floci and the real-AWS end-to-end suites share: each deploys a copy of
 * examples/laravel through the real CLI, then checks the same features. The using class names the
 * arco.php environment (environment()) and may add variables for every arco process (processEnv()).
 */
trait E2eChecks
{
    /** arco.php's event web mode knobs, unset for every arco process but the event web mode check's. */
    private const WITHOUT_EVENT_KNOBS = ['ARCO_E2E_WEB' => false, 'ARCO_E2E_DOMAIN' => false];

    /** The copy of examples/laravel the CLI runs in. */
    private static ?string $app = null;
    /** The function URL from arco info --json, without a trailing slash. */
    private static ?string $url = null;
    /** The web function's name from arco info --json (the execution role is arco-<function>). */
    private static ?string $function = null;
    /** When the running check began; null when none is running (a skipped check never starts one). */
    private static ?float $started = null;

    private E2eHttp $http;

    abstract protected static function environment(): string;

    /** The IAM client of the account the suite deploys to. */
    abstract protected static function iam(): IamClient;

    /**
     * Extra environment for every arco process (false unsets a variable). The event web mode knobs of arco.php
     * (ARCO_E2E_WEB, ARCO_E2E_DOMAIN) are always unset here: only the check that owns them passes them on.
     *
     * @return array<string, string|false>
     */
    protected static function processEnv(): array
    {
        return self::WITHOUT_EVENT_KNOBS;
    }

    protected function setUp(): void
    {
        $this->http = new E2eHttp();
        self::$started = microtime(true);
    }

    protected function tearDown(): void
    {
        $began = self::$started;
        self::$started = null;
        self::report($this->name(), $began, $this->status()->asString());
    }

    public function test_up(): void
    {
        // The first request after a deploy may pull the runtime image and cold-start (20-30 s on Floci).
        $answer = $this->http->get('up', self::url('/up'), deadlineSeconds: 180);
        self::assertSame(200, $answer['status'], '[up] /up answered ' . $answer['status'] . ': ' . E2eHttp::excerpt($answer['body']));
    }

    #[Depends('test_up')]
    public function test_cache(): void
    {
        $data = $this->http->json('cache', self::url('/e2e/cache'));
        self::assertTrue($data['ok'] ?? null, '[cache] the DynamoDB cache did not return the value just stored: ' . json_encode($data));
    }

    #[Depends('test_up')]
    public function test_table(): void
    {
        $answer = $this->http->get('table', self::url('/e2e/table'), retryServerErrors: false);
        $data = json_decode($answer['body'], true);
        self::assertSame(200, $answer['status'], "[table] /e2e/table answered {$answer['status']}: " . E2eHttp::excerpt($answer['body']));
        self::assertTrue(is_array($data) && ($data['ok'] ?? null) === true, '[table] DynamoDB did not return the item just written: ' . E2eHttp::excerpt($answer['body']));
        // ARCO_TABLES maps the logical name to the table Arco created: <app>-<env>-state.
        self::assertIsString($data['table'] ?? null, '[table] /e2e/table named no table: ' . E2eHttp::excerpt($answer['body']));
        self::assertStringEndsWith('-' . static::environment() . '-state', $data['table'], '[table] ARCO_TABLES maps "state" to an unexpected table');
    }

    #[Depends('test_up')]
    public function test_queue_job(): void
    {
        $dispatched = $this->http->json('queue', self::url('/e2e/dispatch'));
        $id = $dispatched['id'] ?? null;
        self::assertIsString($id, '[queue] /e2e/dispatch returned no job id: ' . json_encode($dispatched));

        $status = null;
        $deadline = time() + 120;
        while (time() < $deadline) {
            // The request's own retries stay within what is left of the 120 s.
            $status = $this->http->json('queue', self::url("/e2e/job/$id"), deadlineSeconds: max(1, $deadline - time()))['status'] ?? null;
            if ($status === 'done') {
                break;
            }
            sleep(5);
        }
        self::assertSame('done', $status, "[queue] job $id was not processed by the queue worker within 120 s");
    }

    #[Depends('test_up')]
    public function test_scheduler(): void
    {
        $last = null;
        $deadline = time() + 150;
        while (time() < $deadline) {
            $last = $this->http->json('scheduler', self::url('/e2e/schedule'), deadlineSeconds: max(1, $deadline - time()))['last'] ?? null;
            // Any non-empty marker counts: DynamoDB may hand a numeric-looking string back as a number.
            if (is_scalar($last) && (string) $last !== '') {
                break;
            }
            sleep(5);
        }
        self::assertTrue(is_scalar($last) && (string) $last !== '', '[scheduler] the scheduled task did not run within 150 s (no e2e-schedule in the cache)');
    }

    #[Depends('test_up')]
    public function test_arco_command(): void
    {
        $command = self::arco(['command', '--env=' . static::environment(), 'about --only=environment', '--no-interaction'], 300);
        $output = $command->getOutput() . $command->getErrorOutput();
        self::assertTrue($command->isSuccessful(), "[arco command] exit {$command->getExitCode()}:\n" . self::tail($output, 40));
        self::assertStringContainsString('production', $output, "[arco command] output does not show the production environment:\n" . self::tail($output, 40));
    }

    #[Depends('test_up')]
    public function test_logs(): void
    {
        $logs = self::arco(['logs', '--env=' . static::environment(), '--since=10m', '--no-interaction'], 120);
        self::assertTrue($logs->isSuccessful(), "[logs] exit {$logs->getExitCode()}:\n" . self::tail($logs->getOutput() . $logs->getErrorOutput(), 40));
        self::assertNotSame('', trim($logs->getOutput()), '[logs] arco logs printed nothing for the last 10 minutes');
    }

    /** arco.php's permissionsBoundary() reaches the execution role (iam:GetRole) and arco info --json. */
    #[Depends('test_up')]
    public function test_permissions_boundary(): void
    {
        \assert(self::$function !== null);
        $expected = 'arn:aws:iam::aws:policy/PowerUserAccess';
        $role = substr('arco-' . self::$function, 0, 64);
        $data = static::iam()->getRole(['RoleName' => $role])['Role'] ?? [];
        $boundary = is_array($data) && is_array($data['PermissionsBoundary'] ?? null) ? ($data['PermissionsBoundary']['PermissionsBoundaryArn'] ?? null) : null;
        self::assertSame($expected, $boundary, "[permissions boundary] iam:GetRole $role: " . json_encode($data['PermissionsBoundary'] ?? null));
        self::assertSame($expected, self::readInfo()['permissions_boundary'] ?? null, '[permissions boundary] arco info --json permissions_boundary');
    }

    /** Runs arco deploy (with --json: NDJSON on stdout) for the copy; the caller fails the run when it did not succeed. */
    /** @param array<string, string> $env extra environment for this deploy only */
    private static function deploy(bool $json = false, array $env = []): Process
    {
        $began = microtime(true);
        $deploy = self::arco(['deploy', '--env=' . static::environment(), '--yes', '--no-interaction', ...($json ? ['--json'] : [])], 1800, env: $env);
        self::report($json ? 'deploy --json' : 'deploy', $began, $deploy->isSuccessful() ? 'ok' : 'FAILED');
        return $deploy;
    }

    /**
     * The `arco info --json` data of the deployed environment; sets the URL the checks use.
     *
     * @return array<string, mixed>
     */
    private static function readInfo(): array
    {
        $info = self::arco(['info', '--env=' . static::environment(), '--json'], 120);
        $data = json_decode($info->getOutput(), true);
        if (! is_array($data) || ! is_string($data['url'] ?? null)) {
            self::fail("[deploy] arco info --json gave no URL:\n" . $info->getOutput() . $info->getErrorOutput());
        }
        self::$url = rtrim($data['url'], '/');
        self::$function = is_string($data['function'] ?? null) ? $data['function'] : null;
        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * Copies examples/laravel without its dependencies to a run-long shared temp path (deploy writes
     * .arco/ into the project) and points its path repository at the monorepo's packages, since the
     * relative ../../packages no longer resolves from the copy.
     */
    private static function copyExample(): string
    {
        $repo = dirname(__DIR__, 2);
        $source = "$repo/examples/laravel";
        $target = TempPaths::shared('e2e-app-', untilRunEnds: true);
        mkdir($target, 0777, true);

        $skip = ['vendor', 'node_modules', '.arco', '.git'];
        $items = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
                static fn (\SplFileInfo $file, string $path, \RecursiveDirectoryIterator $iterator): bool => ! ($iterator->getSubPath() === '' && in_array($file->getFilename(), $skip, true)),
            ),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($items as $item) {
            \assert($item instanceof \SplFileInfo);
            $destination = $target . substr($item->getPathname(), strlen($source));
            if ($item->isDir() && ! $item->isLink()) {
                mkdir($destination, 0777, true);
            } elseif (! copy($item->getPathname(), $destination)) {
                throw new \RuntimeException("Cannot copy {$item->getPathname()}.");
            }
        }

        foreach (['composer.json', 'composer.lock'] as $file) {
            $contents = (string) file_get_contents("$target/$file");
            file_put_contents("$target/$file", str_replace('"../../packages/', '"' . "$repo/packages/", $contents));
        }

        return $target;
    }

    /**
     * Runs arco with processEnv(), in the deployed copy of the example or in $dir (another copy).
     *
     * @param list<string> $arguments
     * @param array<string, string> $env extra environment for this process only
     */
    private static function arco(array $arguments, int $timeout, ?string $dir = null, array $env = []): Process
    {
        $dir ??= self::$app;
        \assert($dir !== null);
        $env = [...static::processEnv(), ...$env];
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/packages/arco/bin/arco', ...$arguments], $dir, $env === [] ? null : $env, null, $timeout);
        $process->run();
        return $process;
    }

    private static function url(string $path): string
    {
        \assert(self::$url !== null);
        return self::$url . $path;
    }

    private static function report(string $check, ?float $began, string $result): void
    {
        fwrite(STDERR, E2eReport::line($check, $began === null ? null : microtime(true) - $began, $result));
    }

    private static function tail(string $text, int $lines): string
    {
        return implode("\n", array_slice(explode("\n", rtrim($text)), -$lines));
    }
}
