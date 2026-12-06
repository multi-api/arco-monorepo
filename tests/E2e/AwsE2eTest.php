<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\E2e;

use Aws\Iam\IamClient;
use Multiapi\Arco\Aws\AwsClients;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Config\ConfigLoader;
use Multiapi\Arco\Config\ConfigResolver;
use Multiapi\Arco\Deploy\ResourcesStack;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Deploys examples/laravel (environment `e2e`, Lambda URL only) to the dedicated Arco E2E account and
 * runs the Floci suite's checks there, storage included. Run only by `bin/test-docker e2e-aws`
 * (composer test:e2e-aws); see docs/maintainers/e2e.md.
 *
 * Inputs: AWS_PROFILE (required), ARCO_E2E_ACCOUNT (required, the 12-digit account id the profile
 * must resolve to), ARCO_E2E_DRY_RUN (default 1), ARCO_E2E_DOMAIN (optional: the event web mode check). Every run gets its own app name arco-e2e-<8 hex>,
 * passed to arco.php as ARCO_E2E_APP.
 *
 * Before anything else AwsE2eCleanup::connect() refuses an AWS_ENDPOINT_URL* override and any account
 * but ARCO_E2E_ACCOUNT. A dry run then only packages the app and prints what a real run would create
 * and what the cleanup finds for the app name, calling no mutating API. A real run creates the APP_KEY
 * parameter, deploys, checks, runs `arco remove`, then deletes what remove retains (AwsE2eCleanup).
 */
#[Group('e2e-aws')]
final class AwsE2eTest extends TestCase
{
    use E2eChecks;

    private const ENV = AwsE2eCleanup::ENVIRONMENT;
    private const REGION = 'us-east-1';

    private static ?string $runApp = null;
    private static bool $dryRun = true;
    private static ?AwsE2eCleanup $cleanup = null;
    /** The guarded clients of the E2E account (set once connect() accepted them). */
    private static ?AwsClients $aws = null;
    /** From the first call that may create something on: tearDownAfterClass removes and cleans up. */
    private static bool $mayHaveCreated = false;
    /** @var array<string, mixed> arco info --json after the deploy */
    private static array $info = [];
    /** ARCO_E2E_DOMAIN as the run started; taken out of this process's environment so no other deploy gets domain(). */
    private static ?string $eventDomain = null;
    /** @var array<string, string|false> while set, the environment of every arco process instead of the run's app (false unsets) */
    private static array $envOverride = [];

    protected static function environment(): string
    {
        return self::ENV;
    }

    protected static function iam(): IamClient
    {
        \assert(self::$aws !== null);
        return self::$aws->iam();
    }

    /** @return array<string, string|false> */
    protected static function processEnv(): array
    {
        if (self::$envOverride !== []) {
            return self::$envOverride;
        }
        \assert(self::$runApp !== null);
        return ['ARCO_E2E_APP' => self::$runApp, ...self::WITHOUT_EVENT_KNOBS];
    }

    public static function setUpBeforeClass(): void
    {
        $profile = self::input('AWS_PROFILE');
        $account = self::input('ARCO_E2E_ACCOUNT');
        $dryRun = getenv('ARCO_E2E_DRY_RUN');
        self::$dryRun = $dryRun === false || $dryRun === '' || $dryRun !== '0';

        // The guard: no call to AWS before it, and only sts:GetCallerIdentity inside it.
        $aws = new AwsClients($profile, self::REGION);
        self::$cleanup = AwsE2eCleanup::connect($aws, $account, null, static function (string $line): void {
            fwrite(STDERR, "$line\n");
        });
        self::$aws = $aws;

        self::$runApp = AwsE2eCleanup::newAppName();
        // The config loader of this process (dry-run listing) reads arco.php the way the CLI does.
        self::setEnv('ARCO_E2E_APP', self::$runApp);
        // The event web mode check's knobs reach arco.php only through its own processes, never the main deploy's
        // (nor the dry run's in-process config load).
        $domain = getenv('ARCO_E2E_DOMAIN');
        self::$eventDomain = is_string($domain) && $domain !== '' ? $domain : null;
        self::setEnv('ARCO_E2E_DOMAIN', null);
        self::setEnv('ARCO_E2E_WEB', null);
        self::$app = self::copyExample();
        fwrite(STDERR, sprintf("\n[e2e-aws] account %s, profile %s, app %s, %s\n", $account, $profile, self::$runApp, self::$dryRun ? 'DRY RUN' : 'REAL RUN'));

        if (self::$dryRun) {
            self::dryRun($account);
            return;
        }

        self::$mayHaveCreated = true;
        try {
            self::putAppKey($aws, self::$runApp);
            $deploy = self::deploy();
            if (! $deploy->isSuccessful()) {
                self::fail("[deploy] arco deploy failed:\n" . $deploy->getOutput() . $deploy->getErrorOutput());
            }
            fwrite(STDERR, "\n" . self::tail($deploy->getOutput(), 40) . "\n");
            self::$info = self::readInfo();
            fwrite(STDERR, sprintf("[deploy] url %s\n", self::$url));
        } catch (\Throwable $e) {
            // PHPUnit skips tearDownAfterClass when setUpBeforeClass fails: remove and clean up here.
            try {
                self::tearDownAfterClass();
            } catch (\Throwable $cleanup) {
                fwrite(STDERR, '[cleanup] FAILED: ' . $cleanup->getMessage() . "\n");
            }
            throw $e;
        }
    }

    public static function tearDownAfterClass(): void
    {
        $cleanup = self::$cleanup;
        $app = self::$runApp;
        if (! self::$mayHaveCreated || $cleanup === null || $app === null) {
            return;
        }
        // Once only (also called from a failed setUpBeforeClass).
        self::$mayHaveCreated = false;
        $began = microtime(true);
        $remove = self::arco(['remove', '--env=' . self::ENV, '--yes', '--no-interaction'], 900);
        self::report('remove', $began, $remove->isSuccessful() ? 'ok' : 'FAILED');
        if (! $remove->isSuccessful()) {
            fwrite(STDERR, "[remove] arco remove failed:\n" . self::tail($remove->getOutput() . $remove->getErrorOutput(), 40) . "\n");
        }

        $began = microtime(true);
        $plan = $cleanup->plan($app);
        self::printPlan($plan);
        $cleanup->apply($plan);
        self::report('cleanup', $began, 'ok');
        if (! $remove->isSuccessful()) {
            throw new \RuntimeException("arco remove failed (output above): functions, roles or stacks of $app may be left in the account.");
        }
    }

    protected function setUp(): void
    {
        if (self::$dryRun) {
            self::markTestSkipped('Dry run (ARCO_E2E_DRY_RUN=0 deploys for real).');
        }
        $this->http = new E2eHttp();
        self::$started = microtime(true);
    }

    /** The http('reports') function: its URL from arco info --json serves the listed route in web mode and refuses the rest. */
    #[Depends('test_up')]
    public function test_http_function(): void
    {
        $reports = self::$info['http']['reports'] ?? null;
        self::assertIsArray($reports, '[http] arco info --json has no "reports" entry: ' . json_encode(self::$info['http'] ?? null));
        $url = $reports['url'] ?? null;
        self::assertIsString($url, '[http] arco info --json has no Function URL for "reports": ' . json_encode($reports));
        $url = rtrim($url, '/');

        $listed = $this->http->get('http', $url . '/arco-mode', deadlineSeconds: 180);
        self::assertSame(200, $listed['status'], "[http] GET $url/arco-mode answered {$listed['status']}: " . E2eHttp::excerpt($listed['body']));
        $data = json_decode($listed['body'], true);
        self::assertTrue(is_array($data) && ($data['console'] ?? null) === false, '[http] the listed route did not run the app in web mode: ' . E2eHttp::excerpt($listed['body']));

        $unlisted = $this->http->get('http', $url . '/arco-check', retryServerErrors: false);
        self::assertSame(404, $unlisted['status'], "[http] GET $url/arco-check (not listed) answered {$unlisted['status']}: " . E2eHttp::excerpt($unlisted['body']));
        self::assertSame('not-served', $unlisted['headers']['x-arco-http'] ?? null, '[http] the 404 of an unlisted route does not come from the function');
    }

    /**
     * ->web('event') with domain(ARCO_E2E_DOMAIN), under a second run app name of its own (the main deploy is not
     * touched): the site answers through CloudFront, a /build/ file comes from the assets bucket with the immutable
     * Cache-Control, the API refuses a request without the origin header (403), and the environment switches to
     * function mode and back. Then arco remove and the cleanup of that app name. Skipped without ARCO_E2E_DOMAIN.
     */
    public function test_event_web_mode_with_domain(): void
    {
        $domain = self::$eventDomain;
        if ($domain === null) {
            self::markTestSkipped('Needs ARCO_E2E_DOMAIN, a name under a Route 53 hosted zone of the E2E account (docs/maintainers/e2e.md).');
        }
        \assert(self::$aws !== null && self::$cleanup !== null);
        $app = AwsE2eCleanup::newAppName();
        fwrite(STDERR, "[event] app $app, domain $domain\n");
        $dir = self::copyExample();
        // A built file under public/build/ (Vite's output is not in the repository).
        $asset = 'build/assets/e2e-' . bin2hex(random_bytes(4)) . '.css';
        $css = "body{color:#123456}\n";
        mkdir(dirname("$dir/public/$asset"), 0777, true);
        file_put_contents("$dir/public/$asset", $css);
        $site = "https://$domain";
        $event = ['ARCO_E2E_APP' => $app, 'ARCO_E2E_WEB' => 'event', 'ARCO_E2E_DOMAIN' => $domain];
        $function = ['ARCO_E2E_APP' => $app, 'ARCO_E2E_WEB' => false, 'ARCO_E2E_DOMAIN' => $domain];

        self::putAppKey(self::$aws, $app);
        $remove = null;
        try {
            $result = $this->deployMode($dir, $event, 'event');
            $web = is_array($result['web'] ?? null) ? $result['web'] : [];
            $api = rtrim(is_string($web['url'] ?? null) ? $web['url'] : '', '/');
            self::assertStringContainsString('.execute-api.', $api, '[event] web url is not the HTTP API');
            // A new distribution and its DNS records can take minutes.
            $up = $this->http->get('event', "$site/up", deadlineSeconds: 900);
            self::assertSame(200, $up['status'], "[event] GET $site/up answered {$up['status']}: " . E2eHttp::excerpt($up['body']));
            $this->assertAsset($site, $asset, $css);

            $denied = $this->http->get('event', "$api/up", retryServerErrors: false);
            self::assertSame(403, $denied['status'], "[event] GET $api/up without x-arco-origin answered {$denied['status']}: " . E2eHttp::excerpt($denied['body']));
            self::assertSame('origin-denied', $denied['headers']['x-arco-web'] ?? null, '[event] the 403 does not come from the web function');

            // Switch to function mode, then back.
            $this->deployMode($dir, $function, 'function');
            $up = $this->http->get('event', "$site/up", deadlineSeconds: 900);
            self::assertSame(200, $up['status'], "[event] function mode: GET $site/up answered {$up['status']}: " . E2eHttp::excerpt($up['body']));

            $this->deployMode($dir, $event, 'event');
            $up = $this->http->get('event', "$site/up", deadlineSeconds: 900);
            self::assertSame(200, $up['status'], "[event] back to event mode: GET $site/up answered {$up['status']}: " . E2eHttp::excerpt($up['body']));
            $this->assertAsset($site, $asset, $css);
        } finally {
            self::$envOverride = $event;
            try {
                $began = microtime(true);
                $remove = self::arco(['remove', '--env=' . self::ENV, '--yes', '--no-interaction'], 1800, $dir);
                self::report('event remove', $began, $remove->isSuccessful() ? 'ok' : 'FAILED');
            } finally {
                self::$envOverride = [];
            }
            $plan = self::$cleanup->plan($app);
            $lines = array_map(static fn (array $item): string => "{$item['type']} {$item['name']}", $plan);
            fwrite(STDERR, "[event cleanup] $app: " . ($plan === [] ? 'nothing to delete' : implode(', ', $lines)) . "\n");
            self::$cleanup->apply($plan);
        }
        self::assertTrue($remove->isSuccessful(), "[event] arco remove failed: functions, roles, stacks or the distribution of $app may be left:\n"
            . self::tail($remove->getOutput() . $remove->getErrorOutput(), 40));
    }

    /**
     * Deploys the copy in $dir with $env as the whole arco environment and checks the result's web mode.
     *
     * @param array<string, string|false> $env
     * @return array<string, mixed> the result line of deploy --json
     */
    private function deployMode(string $dir, array $env, string $mode): array
    {
        self::$envOverride = $env;
        try {
            $began = microtime(true);
            $deploy = self::arco(['deploy', '--env=' . self::ENV, '--yes', '--no-interaction', '--json'], 1800, $dir);
            self::report("deploy $mode", $began, $deploy->isSuccessful() ? 'ok' : 'FAILED');
        } finally {
            self::$envOverride = [];
        }
        $lines = explode("\n", trim($deploy->getOutput()));
        $result = json_decode((string) end($lines), true);
        self::assertTrue($deploy->isSuccessful() && is_array($result), "[event] deploy ($mode) failed:\n" . self::tail($deploy->getOutput(), 30) . "\n" . self::tail($deploy->getErrorOutput(), 20));
        \assert(is_array($result));
        self::assertSame('deployed', $result['outcome'] ?? null);
        self::assertIsArray($result['web'] ?? null, '[event] the result has no web: ' . E2eHttp::excerpt((string) end($lines)));
        self::assertSame($mode, $result['web']['mode'] ?? null, '[event] the result web: ' . json_encode($result['web']));
        /** @var array<string, mixed> $result */
        return $result;
    }

    /** A public/build/ file comes from the assets bucket through CloudFront, cached for a year. */
    private function assertAsset(string $site, string $asset, string $body): void
    {
        $answer = $this->http->get('event', "$site/$asset", retryServerErrors: false);
        self::assertSame(200, $answer['status'], "[event] GET $site/$asset answered {$answer['status']}: " . E2eHttp::excerpt($answer['body']));
        self::assertSame($body, $answer['body'], "[event] $asset");
        self::assertSame('public, max-age=31536000, immutable', $answer['headers']['cache-control'] ?? null, "[event] Cache-Control of $asset");
    }

    #[Depends('test_up')]
    public function test_storage(): void
    {
        $data = $this->http->json('storage', self::url('/e2e/storage'));
        self::assertTrue(($data['ok'] ?? null) === true, '[storage] S3 did not return the file just written: ' . json_encode($data));
    }

    /** For this process and its children: Symfony Process passes on only variables $_SERVER or $_ENV also has. */
    public static function setEnv(string $name, ?string $value): void
    {
        if ($value === null) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
            return;
        }
        putenv("$name=$value");
        $_ENV[$name] = $_SERVER[$name] = $value;
    }

    private static function input(string $name): string
    {
        $value = getenv($name);
        if (! is_string($value) || $value === '') {
            self::fail("Refusing the real-AWS end-to-end run: $name is not set. Run it with composer test:e2e-aws (docs/maintainers/e2e.md).");
        }
        return $value;
    }

    /** Packages the app and prints what a real run would create and what the cleanup finds now. */
    private static function dryRun(string $account): void
    {
        $began = microtime(true);
        $package = self::arco(['package', '--env=' . self::ENV, '--no-interaction'], 1800);
        self::report('package', $began, $package->isSuccessful() ? 'ok' : 'FAILED');
        if (! $package->isSuccessful()) {
            self::fail("[package] arco package failed:\n" . $package->getOutput() . $package->getErrorOutput());
        }

        \assert(self::$app !== null && self::$runApp !== null && self::$cleanup !== null);
        $config = ConfigResolver::resolve((new ConfigLoader())->load(self::$app . '/arco.php'), self::ENV)->withAccount($account);
        $create = self::resourcesToCreate($config);
        fwrite(STDERR, "[dry run] a real run would create (besides the role, log groups and scheduler rule):\n  " . implode("\n  ", $create) . "\n");

        $plan = self::$cleanup->plan(self::$runApp);
        self::printPlan($plan);
    }

    /**
     * The named resources a real run creates for $config (besides the role, log groups and scheduler rule).
     *
     * @return list<string> "<type> <name>"
     */
    public static function resourcesToCreate(AppConfig $config): array
    {
        $create = ["ssm-parameter /{$config->app}/" . self::ENV . '/app-key (created by the run)', "web-function {$config->functionName()}"];
        if ($config->consoleEnabled()) {
            $create[] = "lambda-function {$config->consoleFunctionName()}";
        }
        foreach ($config->http as $http) {
            $create[] = "lambda-function {$config->httpFunctionName($http->name)} (public Function URL)";
        }
        $create[] = 'cloudformation-stack ' . ResourcesStack::name($config);
        foreach (ResourcesStack::createdQueues($config) as $queue) {
            $create[] = "lambda-function {$config->workerFunctionName($queue->name)}";
            $create[] = "sqs-queue {$queue->physicalName($config)}";
            $dlq = $queue->dlqName($config);
            if ($dlq !== null) {
                $create[] = "sqs-queue $dlq";
            }
        }
        foreach (ResourcesStack::createdStorage($config) as $storage) {
            $create[] = "s3-bucket {$storage->bucketName($config)}";
        }
        foreach ([$config->cacheTable, $config->failedJobsTable] as $table) {
            if ($table !== null && $table->existing === null) {
                $create[] = "dynamodb-table {$table->tableName($config)}";
            }
        }
        foreach (ResourcesStack::createdGenericTables($config) as $table) {
            $create[] = "dynamodb-table {$table->tableName($config)}";
        }
        return $create;
    }

    /** @param list<array{type: string, name: string}> $plan */
    private static function printPlan(array $plan): void
    {
        \assert(self::$cleanup !== null);
        $lines = array_map(static fn (array $item): string => "{$item['type']} {$item['name']}", $plan);
        fwrite(STDERR, '[cleanup] ' . ($plan === [] ? 'finds nothing to delete for ' . self::$runApp : "would delete:\n  " . implode("\n  ", $lines)) . "\n");
        foreach (self::$cleanup->skipped() as $skip) {
            fwrite(STDERR, "[cleanup] leaves alone {$skip['type']} {$skip['name']}: {$skip['reason']}\n");
        }
    }

    /** The APP_KEY arco.php references (arco-ssm:/<app>/e2e/app-key), tagged with the run's app. */
    private static function putAppKey(AwsClients $aws, string $app): void
    {
        $aws->ssm()->putParameter([
            'Name' => '/' . $app . '/' . self::ENV . '/app-key',
            'Type' => 'SecureString',
            'Value' => 'base64:' . base64_encode(random_bytes(32)),
            'Tags' => [
                ['Key' => 'arco:app', 'Value' => $app],
                ['Key' => 'arco:environment', 'Value' => self::ENV],
            ],
        ]);
    }
}
