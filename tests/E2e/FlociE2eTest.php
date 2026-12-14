<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\E2e;

use Aws\ApiGatewayV2\ApiGatewayV2Client;
use Aws\CloudFormation\CloudFormationClient;
use Aws\DynamoDb\DynamoDbClient;
use Aws\EventBridge\EventBridgeClient;
use Aws\EventBridge\Exception\EventBridgeException;
use Aws\Iam\IamClient;
use Aws\Lambda\Exception\LambdaException;
use Aws\Lambda\LambdaClient;
use Aws\Route53\Route53Client;
use Multiapi\Arco\Deploy\LambdaChecks;
use Multiapi\Arco\Deploy\WarmRule;
use Multiapi\Arco\Tests\Support\TempPaths;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Deploys examples/laravel (environment `floci`) to a throwaway local Floci and checks every feature
 * through the real CLI. Run only by `bin/test-docker e2e` (composer test:e2e), which starts Floci, runs
 * this suite in Floci's network namespace and removes everything on exit. See docs/maintainers/e2e.md.
 *
 * A check that cannot pass because Floci lacks or breaks a whole feature is skipped with
 * "Known Floci gap: …" and the observed error; Arco gets no Floci-only code path. One now: API Gateway v2
 * (test_event_web_mode), see docs/maintainers/e2e.md.
 */
#[Group('e2e')]
final class FlociE2eTest extends TestCase
{
    use E2eChecks;

    /** The exact environment bin/test-docker e2e sets: anything else could reach a real AWS account. */
    private const REQUIRED_ENV = [
        'AWS_ENDPOINT_URL' => 'http://localhost:4566',
        'AWS_ACCESS_KEY_ID' => 'test',
        'AWS_SECRET_ACCESS_KEY' => 'test',
        'AWS_REGION' => 'us-east-1',
        'AWS_CONFIG_FILE' => '/dev/null',
        'AWS_SHARED_CREDENTIALS_FILE' => '/dev/null',
    ];
    /** Set in the environment would override the keys above in the SDK's credential chain. */
    private const FORBIDDEN_ENV = ['AWS_PROFILE', 'AWS_SESSION_TOKEN', 'AWS_ROLE_ARN', 'AWS_WEB_IDENTITY_TOKEN_FILE', 'AWS_CONTAINER_CREDENTIALS_FULL_URI', 'AWS_CONTAINER_CREDENTIALS_RELATIVE_URI'];

    private const ENV = 'floci';
    private const ZONE = 'arco-e2e.test';
    private const DOMAIN = 'app.arco-e2e.test';
    private const LAYER_APP = 'arco-e2e-layer';
    private const EVENT_ENV = 'floci-event';
    /**
     * The redeploy, layer and event deploys run as Arco Cloud runs them: zips deflated at level 1 and no wait for the
     * cold start (about 10-15 s less each on the 4 vCPU runner). The first deploy keeps the plain CLI path.
     */
    private const AS_CLOUD = ['ARCO_DEFER_COLD_START' => '1'];

    /**
     * @param list<string> $args what selects the app and environment (`arco remove` and `info` take them too)
     * @param list<string> $extra deploy-only arguments
     */
    private static function start(string $name, array $args, array $extra, string $dir): void
    {
        $env = [...static::processEnv(), ...self::AS_CLOUD];
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/packages/arco/bin/arco', 'deploy', '--yes', ...$args, ...$extra], $dir, $env === [] ? null : $env, null, 1800);
        $process->start();
        self::$parallel[$name] = ['process' => $process, 'began' => microtime(true), 'dir' => $dir, 'args' => $args];
    }

    /**
     * Waits for a parallel deploy and hands it to its check, which removes it; the time reported runs from its start.
     *
     * @return array{process: Process, began: float, dir: string, args: list<string>}
     */
    private static function await(string $name): array
    {
        $run = self::$parallel[$name] ?? null;
        self::assertNotNull($run, "[$name] the deploy was not started (setUpBeforeClass failed before it)");
        unset(self::$parallel[$name]);
        $run['process']->wait();
        self::report("$name deploy", $run['began'], $run['process']->isSuccessful() ? 'ok' : 'FAILED');
        return $run;
    }

    private static ?string $distribution = null;
    private static bool $deployed = false;
    /** The second deploy, `arco deploy --json` (a redeploy of the same app): its exit code, stdout and stderr. */
    private static ?Process $jsonDeploy = null;
    /** @var array<string, mixed> `arco info --json` after the deploys */
    private static array $info = [];
    /**
     * The layer and event deploys: their own apps and environments, started next to `arco deploy --json` (once the
     * first deploy has made the shared code bucket) and awaited by their checks. Each: the running process, when it
     * began, its app copy, and its arguments.
     *
     * @var array<string, array{process: Process, began: float, dir: string, args: list<string>}>
     */
    private static array $parallel = [];
    private static ?string $layerMarker = null;

    protected static function environment(): string
    {
        return self::ENV;
    }

    protected static function iam(): IamClient
    {
        return new IamClient([
            'region' => self::REQUIRED_ENV['AWS_REGION'],
            'endpoint' => self::REQUIRED_ENV['AWS_ENDPOINT_URL'],
            'credentials' => ['key' => 'test', 'secret' => 'test'],
        ]);
    }

    public static function setUpBeforeClass(): void
    {
        self::refuseUnlessFloci();

        self::createHostedZone();
        self::$app = self::copyExample();

        $deploy = self::deploy();
        // Set before checking, so tearDownAfterClass removes whatever a failed deploy left behind.
        self::$deployed = true;
        if (! $deploy->isSuccessful()) {
            self::fail("[deploy] arco deploy failed:\n" . $deploy->getOutput() . $deploy->getErrorOutput());
        }
        fwrite(STDERR, "\n" . self::tail($deploy->getOutput(), 40) . "\n");

        // The layer and event deploys run while the main app redeploys: three apps, no shared resource but the code
        // bucket, which the first deploy made. About 1.5 minutes less than one after another.
        self::startLayerDeploy();
        self::startEventDeploy();

        // A redeploy streaming NDJSON: test_deploy_json checks the stream; every later check runs on it.
        self::$jsonDeploy = self::deploy(json: true, env: self::AS_CLOUD);
        if (! self::$jsonDeploy->isSuccessful()) {
            self::fail("[deploy --json] arco deploy --json failed (exit " . self::$jsonDeploy->getExitCode() . "):\n"
                . self::tail(self::$jsonDeploy->getOutput(), 40) . "\n" . self::tail(self::$jsonDeploy->getErrorOutput(), 40));
        }
        self::reportSteps('deploy --json', self::$jsonDeploy);

        $data = self::$info = self::readInfo();
        $distribution = $data['distribution'] ?? null;
        self::$distribution = is_array($distribution) && is_string($distribution['domain'] ?? null) ? $distribution['domain'] : null;
        fwrite(STDERR, sprintf("[deploy] url %s, distribution %s\n", self::$url, self::$distribution ?? '-'));
    }

    public static function tearDownAfterClass(): void
    {
        // A parallel deploy whose check did not run (a filter, a failed setUp) is awaited and removed here.
        foreach (self::$parallel as $name => $run) {
            $run['process']->wait();
            $remove = self::arco(['remove', '--yes', ...$run['args']], 900, $run['dir']);
            self::report("$name remove", null, $remove->isSuccessful() ? 'ok' : 'FAILED');
        }
        self::$parallel = [];
        if (! self::$deployed) {
            return;
        }
        $began = microtime(true);
        $remove = self::arco(['remove', '--env=' . self::ENV, '--yes', '--no-interaction'], 900);
        self::report('remove', $began, $remove->isSuccessful() ? 'ok' : 'FAILED');
        if (! $remove->isSuccessful()) {
            // Not a failure of the run: bin/test-docker discards the whole Floci anyway.
            fwrite(STDERR, "[remove] arco remove failed:\n" . self::tail($remove->getOutput() . $remove->getErrorOutput(), 40) . "\n");
        }
    }

    #[Depends('test_up')]
    public function test_custom_domain_through_cloudfront(): void
    {
        if (self::$distribution === null) {
            self::fail('[custom domain] arco info --json shows no CloudFront distribution for ' . self::DOMAIN);
        }
        // The distribution's domain is *.cloudfront.net, which does not lead to Floci. Floci serves
        // CloudFront on its own port and picks the distribution by Host, as the alias DNS record would.
        $url = self::REQUIRED_ENV['AWS_ENDPOINT_URL'] . '/up';
        $answer = $this->http->get('custom domain', $url, ['Host' => self::DOMAIN], 30);
        self::assertSame(200, $answer['status'], "[custom domain] $url with Host " . self::DOMAIN . ' (distribution ' . self::$distribution . ') answered '
            . $answer['status'] . ': ' . E2eHttp::excerpt($answer['body']) . "\nFloci's CloudFront log:\n" . self::flociLog('CloudFront'));
    }

    /** Every stdout line of `arco deploy --json` is a schema-1 JSON object, and the last is the deployed result. */
    #[Depends('test_up')]
    public function test_deploy_json(): void
    {
        \assert(self::$jsonDeploy !== null);
        $stdout = self::$jsonDeploy->getOutput();
        // Pure NDJSON: nothing but JSON lines, each ended by a newline, no blank or human line in between.
        self::assertStringEndsWith("\n", $stdout, '[deploy --json] stdout does not end with a newline');
        $lines = explode("\n", substr($stdout, 0, -1));
        self::assertNotSame([''], $lines, '[deploy --json] stdout is empty');

        $events = [];
        foreach ($lines as $number => $line) {
            $event = json_decode($line, true);
            self::assertIsArray($event, sprintf('[deploy --json] stdout line %d is not a JSON object: %s', $number + 1, E2eHttp::excerpt($line)));
            self::assertSame(1, $event['schema'] ?? null, sprintf('[deploy --json] stdout line %d has no "schema": 1: %s', $number + 1, E2eHttp::excerpt($line)));
            self::assertContains($event['type'] ?? null, ['step', 'progress', 'result'], sprintf('[deploy --json] stdout line %d has an unknown type: %s', $number + 1, E2eHttp::excerpt($line)));
            $events[] = $event;
        }

        $results = array_values(array_filter($events, static fn (array $event): bool => $event['type'] === 'result'));
        self::assertCount(1, $results, '[deploy --json] expected exactly one result line');
        $result = $events[array_key_last($events)];
        self::assertSame('result', $result['type'], '[deploy --json] the last line is not the result: ' . E2eHttp::excerpt((string) end($lines)));
        self::assertSame('deployed', $result['outcome'] ?? null, '[deploy --json] outcome: ' . E2eHttp::excerpt((string) end($lines)));
        self::assertArrayHasKey('error', $result, '[deploy --json] the result has no error key');
        self::assertNull($result['error'], '[deploy --json] the deployed result carries an error');
        self::assertSame('floci', $result['environment'] ?? null);
        self::assertSame([self::DOMAIN], $result['domains'] ?? null, '[deploy --json] result domains');
        self::assertSame(self::$info['revision'] ?? null, $result['revision'] ?? null, '[deploy --json] result revision is not the live one');
        self::assertSame(self::$url, is_string($result['url'] ?? null) ? rtrim($result['url'], '/') : null, '[deploy --json] result url differs from arco info --json');

        $steps = array_filter($events, static fn (array $event): bool => $event['type'] === 'step');
        self::assertNotSame([], $steps, '[deploy --json] no step events');
        foreach ($steps as $step) {
            self::assertIsString($step['key'] ?? null);
            self::assertContains($step['status'] ?? null, ['started', 'done', 'warning', 'note'], '[deploy --json] step status: ' . json_encode($step));
            self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) ($step['at'] ?? ''), '[deploy --json] step time');
            if ($step['status'] === 'done') {
                self::assertIsInt($step['elapsed_ms'] ?? null, '[deploy --json] a done step without elapsed_ms: ' . json_encode($step));
                self::assertGreaterThanOrEqual(0, $step['elapsed_ms']);
            } else {
                self::assertArrayNotHasKey('elapsed_ms', $step, '[deploy --json] elapsed_ms on a step that is not done: ' . json_encode($step));
            }
        }
        $done = array_filter($steps, static fn (array $step): bool => $step['status'] === 'done');
        self::assertNotSame([], $done, '[deploy --json] no step reached done');
        // The boundary of arco.php is in the role step's params, unredacted (0.11).
        $role = array_values(array_filter($steps, static fn (array $step): bool => $step['key'] === 'deploy.step_role' && $step['status'] === 'started'));
        self::assertSame(['role' => 'arco-arco-example-floci', 'boundary' => 'arn:aws:iam::aws:policy/PowerUserAccess'], $role[0]['params'] ?? null, '[deploy --json] deploy.step_role params');
        $zip = array_filter($events, static fn (array $event): bool => $event['type'] === 'progress' && ($event['key'] ?? null) === 'build.zip' && ($event['percent'] ?? null) === 100);
        self::assertNotSame([], $zip, '[deploy --json] no build.zip progress reaching 100');
    }

    /**
     * ->http('reports', routes: ['/arco-mode']): the deploy result carries the function and its Function URL;
     * the listed route reaches the app in web mode, an unlisted one is answered 404 by the function itself.
     */
    #[Depends('test_deploy_json')]
    public function test_http_function(): void
    {
        \assert(self::$jsonDeploy !== null);
        $lines = explode("\n", trim(self::$jsonDeploy->getOutput()));
        $result = json_decode((string) end($lines), true);
        self::assertIsArray($result);
        $http = $result['http'] ?? null;
        self::assertIsArray($http, '[http] the deploy result has no "http" object');
        $entry = $http['reports'] ?? null;
        self::assertIsArray($entry, '[http] the deploy result has no entry for "reports": ' . json_encode($http));
        self::assertSame('arco-example-floci-http-reports', $entry['function'] ?? null, '[http] function name');
        $url = $entry['url'] ?? null;
        self::assertIsString($url, '[http] the deploy result has no Function URL for "reports"');
        $url = rtrim($url, '/');

        $listed = $this->http->get('http', $url . '/arco-mode', deadlineSeconds: 180);
        self::assertSame(200, $listed['status'], "[http] GET $url/arco-mode answered {$listed['status']}: " . E2eHttp::excerpt($listed['body']));
        $data = json_decode($listed['body'], true);
        self::assertTrue(is_array($data) && ($data['console'] ?? null) === false, '[http] the listed route did not run the app in web mode: ' . E2eHttp::excerpt($listed['body']));

        $unlisted = $this->http->get('http', $url . '/arco-check', retryServerErrors: false);
        self::assertSame(404, $unlisted['status'], "[http] GET $url/arco-check (not listed) answered {$unlisted['status']}: " . E2eHttp::excerpt($unlisted['body']));
        self::assertSame('not-served', $unlisted['headers']['x-arco-http'] ?? null, '[http] the 404 of an unlisted route does not come from the function');

        // arco info --json reports the same function and URL.
        $reports = self::$info['http']['reports'] ?? null;
        self::assertIsArray($reports, '[http] arco info --json has no "reports" entry');
        self::assertSame($entry['function'], $reports['function'] ?? null, '[http] info function');
        self::assertSame($entry['url'], $reports['url'] ?? null, '[http] info url');
    }

    /** The table ->table('state', ttl: 'expires_at') creates: PK/SK strings, on demand, TTL on expires_at, in info --json. */
    #[Depends('test_up')]
    public function test_table_resource(): void
    {
        $tables = self::$info['tables'] ?? null;
        self::assertIsArray($tables, '[table] arco info --json has no tables key');
        self::assertSame('state', $tables[0]['name'] ?? null, '[table] arco info --json tables: ' . json_encode($tables));
        $name = $tables[0]['table'] ?? null;
        self::assertSame('arco-example-floci-state', $name, '[table] arco info --json tables: ' . json_encode($tables));

        $dynamo = new DynamoDbClient([
            'region' => self::REQUIRED_ENV['AWS_REGION'],
            'endpoint' => self::REQUIRED_ENV['AWS_ENDPOINT_URL'],
            'credentials' => ['key' => 'test', 'secret' => 'test'],
        ]);
        $table = $dynamo->describeTable(['TableName' => $name])['Table'];
        self::assertSame([['AttributeName' => 'PK', 'KeyType' => 'HASH'], ['AttributeName' => 'SK', 'KeyType' => 'RANGE']], $table['KeySchema'], '[table] key schema');
        self::assertEqualsCanonicalizing([['AttributeName' => 'PK', 'AttributeType' => 'S'], ['AttributeName' => 'SK', 'AttributeType' => 'S']], $table['AttributeDefinitions'], '[table] key types');
        if (isset($table['BillingModeSummary'])) {
            self::assertSame('PAY_PER_REQUEST', $table['BillingModeSummary']['BillingMode'] ?? null, '[table] billing mode; DescribeTable: ' . json_encode($table));
        } else {
            // Known Floci gap: DescribeTable of a table CloudFormation created with BillingMode PAY_PER_REQUEST has no
            // BillingModeSummary and reports ProvisionedThroughput 5/5. The billing mode is checked in the template instead.
            fwrite(STDERR, "[table] Known Floci gap: DescribeTable has no BillingModeSummary (ProvisionedThroughput "
                . json_encode($table['ProvisionedThroughput'] ?? null) . "); checking BillingMode in the resources stack template\n");
            $template = (new CloudFormationClient([
                'region' => self::REQUIRED_ENV['AWS_REGION'],
                'endpoint' => self::REQUIRED_ENV['AWS_ENDPOINT_URL'],
                'credentials' => ['key' => 'test', 'secret' => 'test'],
            ]))->getTemplate(['StackName' => 'arco-arco-example-floci-resources'])['TemplateBody'] ?? null;
            $body = is_string($template) ? json_decode($template, true) : $template;
            self::assertSame('PAY_PER_REQUEST', $body['Resources']['AppTableState']['Properties']['BillingMode'] ?? null, '[table] billing mode in the template: ' . E2eHttp::excerpt((string) json_encode($body['Resources']['AppTableState'] ?? $template)));
        }

        $ttl = $dynamo->describeTimeToLive(['TableName' => $name])['TimeToLiveDescription'] ?? [];
        self::assertSame('expires_at', $ttl['AttributeName'] ?? null, '[table] TTL attribute: ' . json_encode($ttl));
        self::assertContains($ttl['TimeToLiveStatus'] ?? null, ['ENABLED', 'ENABLING'], '[table] TTL status: ' . json_encode($ttl));

        $tags = [];
        foreach ($dynamo->listTagsOfResource(['ResourceArn' => $table['TableArn']])['Tags'] ?? [] as $tag) {
            $tags[$tag['Key']] = $tag['Value'];
        }
        $ours = array_intersect_key($tags, array_flip(['arco:app', 'arco:environment', 'arco:resource']));
        ksort($ours);
        self::assertSame(['arco:app' => 'arco-example', 'arco:environment' => 'floci', 'arco:resource' => 'table:state'], $ours, '[table] tags');
    }

    #[Depends('test_up')]
    public function test_storage(): void
    {
        $answer = $this->http->get('storage', self::url('/e2e/storage'), retryServerErrors: false);
        if ($answer['status'] === 200) {
            $data = json_decode($answer['body'], true);
            self::assertTrue(is_array($data) && ($data['ok'] ?? null) === true, '[storage] S3 did not return the file just written: ' . E2eHttp::excerpt($answer['body']));
            return;
        }
        // The route answers S3's error in its body; the function's log is only the fallback when it has none.
        $data = json_decode($answer['body'], true);
        $error = is_array($data) && is_string($data['error'] ?? null) && $data['error'] !== '' ? $data['error'] : null;
        $logs = $error === null ? self::arco(['logs', '--env=' . self::ENV, '--since=10m'], 120)->getOutput() : '';
        self::fail("[storage] /e2e/storage answered {$answer['status']}: " . E2eHttp::excerpt($answer['body'])
            . ($error === null ? "\nLogs:\n" . self::tail($logs, 30) : ''));
    }

    /**
     * A copy of examples/laravel without arco.php, deployed from a config layer alone (one queue, one
     * plain variable, plus what the app needs to boot): the inventory names the queue's resources with
     * source cloud and lists the variable by name, never its value. Its own app name, so it does not
     * touch the main deploy.
     */
    private static function startLayerDeploy(): void
    {
        $app = self::LAYER_APP;
        $marker = self::$layerMarker = 'layer-value-' . bin2hex(random_bytes(8));
        $dir = self::copyExample();
        unlink("$dir/arco.php");
        $layer = TempPaths::path('arco-e2e-layer-', '.json');
        file_put_contents($layer, (string) json_encode([
            'schema' => 1,
            'name' => $app,
            'region' => self::REQUIRED_ENV['AWS_REGION'],
            'environments' => [self::ENV => [
                'variables' => [
                    'APP_ENV' => 'production',
                    'APP_DEBUG' => 'false',
                    'APP_KEY' => 'base64:' . base64_encode(str_repeat('b', 32)),
                    'E2E_LAYER_MARKER' => $marker,
                ],
                'queues' => ['emails' => ['timeout' => 60, 'tries' => 3]],
            ]],
        ], JSON_PRETTY_PRINT));
        // No --env: the layer's environment is used.
        self::start('layer', ['--config-layer=' . $layer, '--no-interaction'], [], $dir);
    }

    public function test_deploy_with_layer_and_no_arco_php(): void
    {
        $app = self::LAYER_APP;
        ['process' => $deploy, 'dir' => $dir, 'args' => $withLayer] = self::await('layer');
        $marker = (string) self::$layerMarker;
        try {
            self::assertTrue($deploy->isSuccessful(), "[layer] arco deploy --config-layer without arco.php failed (exit {$deploy->getExitCode()}):\n"
                . self::tail($deploy->getOutput() . $deploy->getErrorOutput(), 60));
            self::assertStringNotContainsString($marker, $deploy->getOutput() . $deploy->getErrorOutput(), '[layer] arco deploy printed a variable value');

            $info = self::arco(['info', '--resources', '--json', ...$withLayer], 120, $dir);
            $stdout = $info->getOutput();
            self::assertTrue($info->isSuccessful(), "[layer] arco info --resources --json (exit {$info->getExitCode()}):\n" . self::tail($stdout . $info->getErrorOutput(), 40));
            self::assertStringNotContainsString($marker, $stdout . $info->getErrorOutput(), '[layer] arco info --resources --json printed a variable value');
            $data = json_decode($stdout, true);
            self::assertIsArray($data, '[layer] arco info --resources --json is not JSON: ' . E2eHttp::excerpt($stdout));
            self::assertSame(1, $data['schema'] ?? null);
            self::assertSame($app, $data['app'] ?? null);
            self::assertSame(self::ENV, $data['environment'] ?? null);

            $resources = is_array($data['resources'] ?? null) ? $data['resources'] : [];
            $queue = "$app-" . self::ENV . '-emails';
            $byName = [];
            foreach ($resources as $resource) {
                if (is_array($resource) && is_string($resource['type'] ?? null) && is_string($resource['name'] ?? null)) {
                    $byName[$resource['type'] . ' ' . $resource['name']] = $resource;
                }
            }
            $listed = '[layer] resources: ' . E2eHttp::excerpt(implode(', ', array_keys($byName)));
            foreach (['sqs ' . $queue, 'lambda:function ' . "$app-" . self::ENV . '-queue-emails'] as $key) {
                self::assertArrayHasKey($key, $byName, $listed);
                self::assertSame('cloud', $byName[$key]['source'] ?? null, "[layer] source of $key: " . json_encode($byName[$key]));
                self::assertIsArray($byName[$key]['options'] ?? null, "[layer] options of $key: " . json_encode($byName[$key]));
                self::assertSame(60, $byName[$key]['options']['timeout'] ?? null, "[layer] options of $key: " . json_encode($byName[$key]));
                self::assertSame(3, $byName[$key]['options']['tries'] ?? null, "[layer] options of $key: " . json_encode($byName[$key]));
            }

            $variables = $data['variables'] ?? null;
            self::assertIsArray($variables, '[layer] arco info --resources --json has no variables');
            self::assertContains(['name' => 'E2E_LAYER_MARKER', 'source' => 'cloud'], $variables, '[layer] variables: ' . json_encode($variables));
            foreach ($variables as $variable) {
                self::assertIsArray($variable);
                self::assertSame(['name', 'source'], array_keys($variable), '[layer] a variable entry carries more than its name and source: ' . json_encode($variable));
            }

            $config = is_array($data['config'] ?? null) ? $data['config'] : [];
            $queues = array_values(array_filter($config, static fn (mixed $item): bool => is_array($item) && ($item['kind'] ?? null) === 'queue'));
            self::assertCount(1, $queues, '[layer] config queues: ' . json_encode($queues));
            self::assertSame(['emails', 'cloud'], [$queues[0]['name'] ?? null, $queues[0]['source'] ?? null], '[layer] config queues: ' . json_encode($queues));
        } finally {
            $began = microtime(true);
            $remove = self::arco(['remove', '--yes', ...$withLayer], 900, $dir);
            self::report('layer remove', $began, $remove->isSuccessful() ? 'ok' : 'FAILED');
            if (! $remove->isSuccessful()) {
                fwrite(STDERR, "[layer remove] arco remove failed:\n" . self::tail($remove->getOutput() . $remove->getErrorOutput(), 40) . "\n");
            }
        }
        // Checked once the rest passed, so a failure above is not hidden by this one.
        self::assertStringNotContainsString($marker, $remove->getOutput() . $remove->getErrorOutput(), '[layer] arco remove printed a variable value');
    }

    /**
     * ->web('event') in environment floci-event (its own copy of the example, apart from the main deploy): the
     * classic function <app>-<env>-web, its HTTP API, the warm-up rule; info --json and remove.
     *
     * Floci serves API Gateway v2 (control plane, and execute-api requests routed by Host), but hands out
     * ApiEndpoint https://<id>.execute-api.<region>.amazonaws.com, which does not lead to Floci, so the deploy's
     * verification of <api url>/up cannot reach it and a first deploy fails there (and removes its API). The
     * function, its pre-check, the API's creation, the warm-up answer and remove are checked anyway, then the
     * check is skipped as a known Floci gap. Once a Floci image hands out a reachable URL the deploy passes and
     * the whole check runs.
     */
    private static function startEventDeploy(): void
    {
        self::start('event', ['--env=' . self::EVENT_ENV, '--no-interaction'], ['--json'], self::copyExample());
    }

    public function test_event_web_mode(): void
    {
        $env = self::EVENT_ENV;
        $function = 'arco-example-floci-event-web';
        ['process' => $deploy, 'dir' => $dir] = self::await('event');
        $lambda = new LambdaClient(self::client());
        $gap = null;
        try {
            $events = self::ndjson($deploy->getOutput());
            self::reportSteps('event deploy', $deploy);
            $result = $events === [] ? [] : $events[array_key_last($events)];
            $context = "\n" . self::tail($deploy->getOutput(), 30) . "\n" . self::tail($deploy->getErrorOutput(), 20);
            $started = static fn (string $key): array => array_values(array_filter($events, static fn (array $e): bool => $e['type'] === 'step' && ($e['key'] ?? null) === $key));

            // The function was made and published, and its pre-check passed: prepare() moves on to traffic only then.
            self::assertNotSame([], $started('deploy.step_web_function'), '[event] no deploy.step_web_function step' . $context);
            foreach (['deploy.web_check_failed', 'deploy.web_check_failed_first'] as $refused) {
                self::assertNotSame($refused, $result['error']['key'] ?? null, '[event] the pre-check failed' . $context);
            }
            self::assertNotSame([], $started('deploy.step_traffic'), '[event] the deploy did not get past the pre-check' . $context);
            $gateway = $started('deploy.step_web_gateway');
            self::assertNotSame([], $gateway, '[event] no HTTP API step' . $context);
            $apiUrl = $gateway[0]['params']['url'] ?? null;
            self::assertIsString($apiUrl, '[event] the HTTP API step carries no url' . $context);

            // The function itself, invoked directly: its pre-check, /up and the warm-up.
            $version = self::latestVersion($lambda, $function);
            $check = self::invokeHttp($lambda, $function, $version, LambdaChecks::CHECK_PATH);
            self::assertSame(404, $check['statusCode'] ?? null, '[event] /.arco-http-check: ' . json_encode($check));
            self::assertSame('not-served', $check['headers']['x-arco-http'] ?? null, '[event] /.arco-http-check: ' . json_encode($check));
            $up = self::invokeHttp($lambda, $function, $version, '/up');
            self::assertSame(200, $up['statusCode'] ?? null, '[event] /up through the function: ' . E2eHttp::excerpt((string) json_encode($up)));
            $warm = $lambda->invoke(['FunctionName' => $function, 'Qualifier' => $version, 'Payload' => WarmRule::INPUT]);
            self::assertArrayNotHasKey('FunctionError', $warm->toArray(), '[event] the warm-up failed: ' . $warm['Payload']);
            self::assertSame(['arco' => 'warm'], json_decode((string) $warm['Payload'], true), '[event] the warm-up answer');

            if ($deploy->isSuccessful()) {
                self::assertSame('deployed', $result['outcome'] ?? null);
                self::assertSame(['mode' => 'event', 'function' => $function, 'url' => $apiUrl], $result['web'] ?? null, '[event] the result web' . $context);
                $answer = $this->http->get('event', rtrim($apiUrl, '/') . '/up', deadlineSeconds: 180);
                self::assertSame(200, $answer['status'], "[event] GET $apiUrl/up answered {$answer['status']}: " . E2eHttp::excerpt($answer['body']));
                self::assertNotSame([], $started('deploy.step_web_warm'), '[event] no warm-up step' . $context);

                $info = self::arco(['info', '--env=' . $env, '--json', '--no-interaction'], 120, $dir);
                $data = json_decode($info->getOutput(), true);
                self::assertIsArray($data, '[event] arco info --json: ' . E2eHttp::excerpt($info->getOutput() . $info->getErrorOutput()));
                self::assertSame('event', $data['web']['mode'] ?? null, '[event] info --json web: ' . json_encode($data['web'] ?? null));
                self::assertSame($function, $data['web']['function'] ?? null, '[event] info --json web: ' . json_encode($data['web'] ?? null));
            } else {
                // Only the documented gap may fail this deploy: verification of the API's AWS hostname.
                $host = (string) parse_url($apiUrl, PHP_URL_HOST);
                self::assertMatchesRegularExpression('/^[a-z0-9]+\.execute-api\.us-east-1\.amazonaws\.com$/', $host, '[event] the deploy failed, and not on the API URL Floci hands out' . $context);
                self::assertNotSame([], $started('deploy.verifying'), '[event] the deploy failed before verification' . $context);
                self::assertSame('failed', $result['outcome'] ?? null, '[event] outcome' . $context);
                $error = is_array($result['error'] ?? null) ? $result['error'] : [];
                self::assertSame('deploy.verify_failed', $error['key'] ?? null, '[event] the deploy failed, and not on verification' . $context);
                self::assertStringContainsString('Could not resolve host: ' . $host, (string) json_encode($error, JSON_UNESCAPED_SLASHES), '[event] verification failed, and not on the unresolvable API URL' . $context);
                self::assertNotSame([], $started('deploy.web_api_removed'), '[event] the failed first deploy did not remove its HTTP API' . $context);
                $gap = "Known Floci gap: API Gateway v2: Floci hands out the API URL $apiUrl, which does not lead to Floci, so the deploy's "
                    . 'verification of /up cannot reach it (' . E2eHttp::excerpt((string) json_encode($result['error'] ?? null), 300) . '). '
                    . 'Checked: the function deployed, its pre-check, /up and the warm-up through Lambda, the API created, and remove.';
            }
        } finally {
            $began = microtime(true);
            $remove = self::arco(['remove', '--env=' . $env, '--yes', '--no-interaction'], 900, $dir);
            self::report('event remove', $began, $remove->isSuccessful() ? 'ok' : 'FAILED');
        }
        self::assertTrue($remove->isSuccessful(), "[event] arco remove failed:\n" . self::tail($remove->getOutput() . $remove->getErrorOutput(), 40));

        // Nothing of event mode is left: the function, the API (named <app>-<env>) and the warm-up rule.
        try {
            $lambda->getFunction(['FunctionName' => $function]);
            self::fail("[event] $function is still there after arco remove");
        } catch (LambdaException $e) {
            self::assertSame('ResourceNotFoundException', $e->getAwsErrorCode(), "[event] getFunction $function: " . $e->getMessage());
        }
        $apis = (new ApiGatewayV2Client(self::client()))->getApis()['Items'] ?? [];
        $names = array_map(static fn (array $api): mixed => $api['Name'] ?? null, is_array($apis) ? $apis : []);
        self::assertNotContains('arco-example-' . $env, $names, '[event] the HTTP API is still there after arco remove');
        try {
            (new EventBridgeClient(self::client()))->describeRule(['Name' => 'arco-arco-example-' . $env . '-web-warm']);
            self::fail('[event] the warm-up rule is still there after arco remove');
        } catch (EventBridgeException $e) {
            self::assertSame('ResourceNotFoundException', $e->getAwsErrorCode(), '[event] describeRule: ' . $e->getMessage());
        }

        if ($gap !== null) {
            self::markTestSkipped($gap);
        }
    }

    /** @return array{region: string, endpoint: string, credentials: array{key: string, secret: string}} */
    private static function client(): array
    {
        return [
            'region' => self::REQUIRED_ENV['AWS_REGION'],
            'endpoint' => self::REQUIRED_ENV['AWS_ENDPOINT_URL'],
            'credentials' => ['key' => 'test', 'secret' => 'test'],
        ];
    }

    /** @return list<array<string, mixed>> the JSON lines of an NDJSON stdout (other lines are left out) */
    /**
     * Where a `--json` deploy spent its time, for finding what to speed up: the wait before its first step, then in
     * order each step that took half a second or more (a step's elapsed_ms runs until the next step starts, so it
     * covers the work done after its message), and the time after its last step.
     */
    private static function reportSteps(string $label, Process $deploy): void
    {
        $steps = array_values(array_filter(self::ndjson($deploy->getOutput()), static fn (array $e): bool => $e['type'] === 'step'));
        $start = $deploy->getStartTime();
        $end = $deploy->getLastOutputTime() ?? microtime(true);
        $times = array_filter(array_map(static fn (array $e): int|false => strtotime((string) ($e['at'] ?? '')), $steps));
        if ($times === []) {
            return;
        }
        $done = array_filter($steps, static fn (array $e): bool => ($e['status'] ?? null) === 'done' && is_int($e['elapsed_ms'] ?? null) && $e['elapsed_ms'] >= 500);
        $parts = [sprintf('before the first step %.0f s', min($times) - $start)];
        foreach ($done as $step) {
            $parts[] = sprintf('%s %.1f s', $step['key'], $step['elapsed_ms'] / 1000);
        }
        $parts[] = sprintf('after the last step %.0f s', $end - max($times));
        fwrite(STDERR, "[e2e] $label steps: " . implode(', ', $parts) . "\n");
    }

    private static function ndjson(string $stdout): array
    {
        $events = [];
        foreach (explode("\n", $stdout) as $line) {
            $event = json_decode($line, true);
            if (is_array($event) && is_string($event['type'] ?? null)) {
                /** @var array<string, mixed> $event */
                $events[] = $event;
            }
        }
        return $events;
    }

    /** The highest published version of $function (what the deploy just made). */
    private static function latestVersion(LambdaClient $lambda, string $function): string
    {
        $versions = [];
        $marker = null;
        do {
            $page = $lambda->listVersionsByFunction(['FunctionName' => $function, ...($marker === null ? [] : ['Marker' => $marker])]);
            foreach ($page['Versions'] ?? [] as $version) {
                if (is_array($version) && is_string($version['Version'] ?? null) && ctype_digit($version['Version'])) {
                    $versions[] = (int) $version['Version'];
                }
            }
            $marker = is_string($page['NextMarker'] ?? null) && $page['NextMarker'] !== '' ? $page['NextMarker'] : null;
        } while ($marker !== null);
        self::assertNotSame([], $versions, "[event] $function has no published version");
        return (string) max($versions);
    }

    /**
     * Invokes $function:$version with an API Gateway 2.0 event for GET $path, as the HTTP API would.
     *
     * @return array<string, mixed> the function's answer (statusCode, headers, body)
     */
    private static function invokeHttp(LambdaClient $lambda, string $function, string $version, string $path): array
    {
        $event = (string) json_encode([
            'version' => '2.0',
            'routeKey' => '$default',
            'rawPath' => $path,
            'rawQueryString' => '',
            'headers' => ['host' => 'event.arco-e2e.test', 'accept' => 'application/json'],
            'requestContext' => [
                'domainName' => 'event.arco-e2e.test',
                'http' => ['method' => 'GET', 'path' => $path, 'protocol' => 'HTTP/1.1', 'sourceIp' => '127.0.0.1'],
                'stage' => '$default',
            ],
            'isBase64Encoded' => false,
        ]);
        $answer = $lambda->invoke(['FunctionName' => $function, 'Qualifier' => $version, 'Payload' => $event]);
        $payload = json_decode((string) $answer['Payload'], true);
        self::assertArrayNotHasKey('FunctionError', $answer->toArray(), "[event] $path through the function failed: " . E2eHttp::excerpt((string) $answer['Payload']));
        self::assertIsArray($payload, "[event] $path through the function: " . E2eHttp::excerpt((string) $answer['Payload']));
        /** @var array<string, mixed> $payload */
        return $payload;
    }

    private static function refuseUnlessFloci(): void
    {
        $problems = [];
        foreach (self::REQUIRED_ENV as $name => $expected) {
            $value = getenv($name);
            if ($value !== $expected) {
                $problems[] = sprintf('%s must be %s (is %s)', $name, $expected, $value === false ? 'unset' : "'$value'");
            }
        }
        foreach (self::FORBIDDEN_ENV as $name) {
            if (getenv($name) !== false && getenv($name) !== '') {
                $problems[] = "$name must be unset";
            }
        }
        if ($problems !== []) {
            self::fail("Refusing to run the Floci end-to-end suite, it could reach a real AWS account. Run it with composer test:e2e.\n- "
                . implode("\n- ", $problems));
        }
    }

    /** The Route 53 zone of the custom domain: Arco adds the certificate validation and alias records to it. */
    private static function createHostedZone(): void
    {
        $route53 = new Route53Client([
            'region' => self::REQUIRED_ENV['AWS_REGION'],
            'endpoint' => self::REQUIRED_ENV['AWS_ENDPOINT_URL'],
            'credentials' => ['key' => 'test', 'secret' => 'test'],
        ]);
        $route53->createHostedZone(['Name' => self::ZONE, 'CallerReference' => 'arco-e2e-' . bin2hex(random_bytes(6))]);
    }

    /** The last lines of the Floci container's log that mention $needle (bin/test-docker names the container). */
    private static function flociLog(string $needle): string
    {
        $container = getenv('ARCO_E2E_FLOCI_CONTAINER');
        if (! is_string($container) || $container === '') {
            return '(ARCO_E2E_FLOCI_CONTAINER is not set)';
        }
        $logs = new Process(['docker', 'logs', '--tail', '2000', $container]);
        $logs->run();
        $lines = array_filter(explode("\n", $logs->getOutput() . $logs->getErrorOutput()), static fn (string $line): bool => str_contains($line, $needle));
        return implode("\n", array_slice($lines, -10)) ?: '(nothing)';
    }
}
