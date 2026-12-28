<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Config;

use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\ConfigException;
use Multiapi\Arco\Config\ConfigResolver;
use Multiapi\Arco\Config\Environment;
use Multiapi\Arco\Config\Runtime;
use Multiapi\Arco\Config\VpcConfig;
use PHPUnit\Framework\TestCase;

final class ConfigResolverTest extends TestCase
{
    /** @return array<string, mixed> */
    private function raw(): array
    {
        return App::make('shop')
            ->region('us-east-1')
            ->concurrency(48)
            ->variables(['APP_ENV' => 'production', 'LOG_LEVEL' => 'info'])
            ->runtime(fn (Runtime $r) => $r->workers(4)->maxThreads(32)->phpIni(['memory_limit' => '256M']))
            ->exclude(['tests/**'])
            ->environment('staging', fn (Environment $e) => $e->variables(['APP_ENV' => 'staging']))
            ->environment('production', fn (Environment $e) => $e
                ->concurrency(64)
                ->account('222222222222')
                ->runtime(fn (Runtime $r) => $r->workers(8)->maxThreads(64)->phpIni(['opcache.jit' => 'tracing'])))
            ->toArray();
    }

    public function test_queue_max_instances_and_its_deprecated_name_resolve_alike(): void
    {
        $resolve = fn (App $app) => ConfigResolver::resolve($app->region('us-east-1')->environment('production')->toArray(), 'production')->queues[0];

        $new = $resolve(App::make('shop')->queue('a', maxInstances: 5));
        $old = $resolve(App::make('shop')->queue('a', concurrency: 5));

        self::assertSame([5, false], [$new->maxInstances, $new->deprecatedConcurrency]);
        self::assertSame([5, true], [$old->maxInstances, $old->deprecatedConcurrency]);
    }

    public function test_workers_and_max_threads_resolve_like_the_deprecated_min_max(): void
    {
        $resolve = fn (callable $runtime) => ConfigResolver::resolve(App::make('shop')->region('us-east-1')->runtime($runtime)->environment('production')->toArray(), 'production')->runtime;

        $new = $resolve(fn (Runtime $r) => $r->workers(6)->maxThreads(48));
        $old = $resolve(fn (Runtime $r) => $r->workers(min: 6, max: 48));

        self::assertSame([6, 48, false], [$new->workers, $new->maxThreads, $new->deprecatedWorkers]);
        self::assertSame([6, 48, true], [$old->workers, $old->maxThreads, $old->deprecatedWorkers]);
        $defaults = $resolve(fn (Runtime $r) => $r->threads(8));
        self::assertSame([4, 64], [$defaults->workers, $defaults->maxThreads]);
    }

    public function test_an_environment_overriding_workers_ends_the_deprecation(): void
    {
        $raw = App::make('shop')->region('us-east-1')
            ->runtime(fn (Runtime $r) => $r->workers(min: 4, max: 64))
            ->environment('staging')
            ->environment('production', fn (Environment $e) => $e->runtime(fn (Runtime $r) => $r->workers(8)->maxThreads(32)))
            ->toArray();

        self::assertTrue(ConfigResolver::resolve($raw, 'staging')->runtime->deprecatedWorkers);
        self::assertFalse(ConfigResolver::resolve($raw, 'production')->runtime->deprecatedWorkers);
    }

    public function test_lists_environments(): void
    {
        self::assertSame(['staging', 'production'], ConfigResolver::environments($this->raw()));
    }

    public function test_environment_overrides_app_which_overrides_defaults(): void
    {
        $config = ConfigResolver::resolve($this->raw(), 'production');

        self::assertSame('shop-production', $config->functionName());
        self::assertSame(64, $config->concurrency);
        self::assertSame('environment', $config->sources['concurrency']);
        self::assertSame(30, $config->timeout);
        self::assertSame('default', $config->sources['timeout']);
        self::assertSame('222222222222', $config->account);
        self::assertSame(8, $config->runtime->workers);
        self::assertSame(64, $config->runtime->maxThreads);
        self::assertSame('environment', $config->sources['runtime.workers']);
        self::assertSame(8, $config->runtime->threads);
        self::assertNull($config->runtime->build);
        self::assertNull($config->runtime->frankenphp);
        self::assertSame('default', $config->sources['runtime.build']);
        self::assertSame(['memory_limit' => '256M', 'opcache.jit' => 'tracing'], $config->runtime->phpIni);
        self::assertSame('direct', $config->runtime->mode);
        self::assertSame('public', $config->auth);
        self::assertSame(['tests/**'], $config->exclude);
    }

    public function test_variables_merge_by_key(): void
    {
        $config = ConfigResolver::resolve($this->raw(), 'staging');

        self::assertSame(['APP_ENV' => 'staging', 'LOG_LEVEL' => 'info'], $config->variables);
        self::assertSame(48, $config->concurrency);
        self::assertSame('app', $config->sources['concurrency']);
        self::assertNull($config->account);
    }

    public function test_unknown_environment(): void
    {
        $this->expectException(ConfigException::class);
        ConfigResolver::resolve($this->raw(), 'qa');
    }

    public function test_build_and_frankenphp_resolve_with_inheritance(): void
    {
        $raw = App::make('shop')->region('us-east-1')
            ->runtime(fn (Runtime $r) => $r->build('1.13.0-r1'))
            ->environment('staging')
            ->environment('production', fn (Environment $e) => $e->runtime(fn (Runtime $r) => $r->frankenphp('1.13.0')))
            ->toArray();

        $staging = ConfigResolver::resolve($raw, 'staging');
        self::assertSame('1.13.0-r1', $staging->runtime->build);
        self::assertSame('app', $staging->sources['runtime.build']);

        // The environment's frankenphp() replaces the app's build(): selectors resolve per level.
        $production = ConfigResolver::resolve($raw, 'production');
        self::assertNull($production->runtime->build);
        self::assertSame('default', $production->sources['runtime.build']);
        self::assertSame('1.13.0', $production->runtime->frankenphp);
        self::assertSame('environment', $production->sources['runtime.frankenphp']);
    }

    public function test_runtime_selectors_resolve_per_level(): void
    {
        $resolve = fn (callable $app, callable $env) => ConfigResolver::resolve(App::make('shop')->region('us-east-1')
            ->runtime($app)
            ->environment('production', fn (Environment $e) => $e->runtime($env))
            ->toArray(), 'production')->runtime;

        // An environment build() drops the app's php()/frankenphp().
        $pinned = $resolve(fn (Runtime $r) => $r->php('8.5')->frankenphp('1.13'), fn (Runtime $r) => $r->build('php8.5.11-fp1.13.0-r2'));
        self::assertSame(['php8.5.11-fp1.13.0-r2', null, null], [$pinned->build, $pinned->php, $pinned->frankenphp]);
        // An environment php() or frankenphp() drops the app's build(); the app's other selector of that group stays.
        $chosen = $resolve(fn (Runtime $r) => $r->build('1.13.0-r2'), fn (Runtime $r) => $r->php('8.5'));
        self::assertSame([null, '8.5', null], [$chosen->build, $chosen->php, $chosen->frankenphp]);
        $combined = $resolve(fn (Runtime $r) => $r->php('8.5'), fn (Runtime $r) => $r->frankenphp('1.13'));
        self::assertSame([null, '8.5', '1.13'], [$combined->build, $combined->php, $combined->frankenphp]);
        // Same level: both kept, so validation rejects them.
        $same = $resolve(fn (Runtime $r) => $r->threads(4), fn (Runtime $r) => $r->php('8.5')->build('1.13.0-r2'));
        self::assertSame(['1.13.0-r2', '8.5'], [$same->build, $same->php]);
        // An environment binary() drops the app's selectors (they would be ignored), not the other way round.
        $custom = $resolve(fn (Runtime $r) => $r->php('8.5'), fn (Runtime $r) => $r->binary('bin/frankenphp'));
        self::assertSame(['bin/frankenphp', null], [$custom->binary, $custom->php]);
        $kept = $resolve(fn (Runtime $r) => $r->binary('bin/frankenphp'), fn (Runtime $r) => $r->php('8.5'));
        self::assertSame(['bin/frankenphp', '8.5'], [$kept->binary, $kept->php]);
    }

    public function test_php_and_binary_with_a_php_cli_resolve_with_inheritance(): void
    {
        $raw = App::make('shop')->region('us-east-1')
            ->runtime(fn (Runtime $r) => $r->php('8.5')->binary('bin/frankenphp', 'bin/php'))
            ->environment('staging')
            ->environment('production', fn (Environment $e) => $e->runtime(fn (Runtime $r) => $r->binary(frankenphp: 'bin/other')))
            ->toArray();

        $staging = ConfigResolver::resolve($raw, 'staging');
        self::assertSame('8.5', $staging->runtime->php);
        self::assertSame('app', $staging->sources['runtime.php']);
        self::assertSame(['bin/frankenphp', 'bin/php'], [$staging->runtime->binary, $staging->runtime->phpBinary]);

        // binary() sets both files: an environment's binary() without php: has no PHP CLI.
        $production = ConfigResolver::resolve($raw, 'production');
        self::assertSame(['bin/other', null], [$production->runtime->binary, $production->runtime->phpBinary]);
        self::assertSame('environment', $production->sources['runtime.phpBinary']);

        $default = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->environment('production')->toArray(), 'production');
        self::assertNull($default->runtime->php);
        self::assertSame('default', $default->sources['runtime.php']);
    }

    public function test_domains_default_to_none_and_deploy_account_dns(): void
    {
        $config = ConfigResolver::resolve($this->raw(), 'production');

        self::assertSame([], $config->domains);
        self::assertNull($config->dnsProfile);
        self::assertFalse($config->dnsManual);
        self::assertNull($config->certificate);
        self::assertSame('default', $config->sources['domains']);
    }

    public function test_environment_domains_replace_app_domains_as_a_whole(): void
    {
        $raw = App::make('shop')->region('us-east-1')
            ->domain(['shop.example.com', 'www.example.com'])
            ->dns('common')
            ->environment('staging', fn (Environment $e) => $e->domain('staging.example.com')->dns(false))
            ->environment('production', fn (Environment $e) => $e->certificate('arn:aws:acm:us-east-1:111111111111:certificate/x'))
            ->toArray();

        $staging = ConfigResolver::resolve($raw, 'staging');
        self::assertSame(['staging.example.com'], $staging->domains);
        self::assertSame('environment', $staging->sources['domains']);
        self::assertTrue($staging->dnsManual);
        self::assertNull($staging->dnsProfile);
        self::assertSame('environment', $staging->sources['dns']);

        $production = ConfigResolver::resolve($raw, 'production');
        self::assertSame(['shop.example.com', 'www.example.com'], $production->domains);
        self::assertSame('app', $production->sources['domains']);
        self::assertSame('common', $production->dnsProfile);
        self::assertFalse($production->dnsManual);
        self::assertSame('arn:aws:acm:us-east-1:111111111111:certificate/x', $production->certificate);
        self::assertSame('environment', $production->sources['certificate']);
        self::assertSame('app', $production->sources['dns']);
    }

    public function test_max_instances_resolves_per_level(): void
    {
        $raw = App::make('shop')->region('us-east-1')
            ->maxInstances(10)
            ->environment('staging', fn (Environment $e) => $e->maxInstances(2))
            ->environment('production')
            ->toArray();

        self::assertSame(['maxInstances' => 10], $raw['settings']);
        $staging = ConfigResolver::resolve($raw, 'staging');
        self::assertSame(2, $staging->maxInstances);
        self::assertSame('environment', $staging->sources['maxInstances']);
        $production = ConfigResolver::resolve($raw, 'production');
        self::assertSame(10, $production->maxInstances);
        self::assertSame('app', $production->sources['maxInstances']);
    }

    public function test_concurrency_is_left_to_aws_by_default(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->environment('production')->toArray(), 'production');

        self::assertNull($config->concurrency);
        self::assertSame('default', $config->sources['concurrency']);
    }

    public function test_console_settings_and_deploy_commands(): void
    {
        $raw = App::make('shop')->region('us-east-1')
            ->deployCommands(['migrate --force'])
            ->console(timeout: 600, memory: 4096)
            ->environment('staging', fn (Environment $e) => $e->deployCommands([]))
            ->environment('production', fn (Environment $e) => $e->deployCommands(['migrate --force', 'config:cache']))
            ->environment('qa')
            ->toArray();

        $production = ConfigResolver::resolve($raw, 'production');
        self::assertSame(['migrate --force', 'config:cache'], $production->deployCommands);
        self::assertSame('environment', $production->sources['deployCommands']);
        self::assertSame(600, $production->consoleTimeout);
        self::assertSame(4096, $production->consoleMemory);
        self::assertTrue($production->consoleEnabled());
        self::assertSame('app', $production->sources['consoleTimeout']);
        self::assertSame('shop-production-console', $production->consoleFunctionName());

        $staging = ConfigResolver::resolve($raw, 'staging');
        self::assertSame([], $staging->deployCommands, 'an environment list replaces the app list, even when empty');

        $qa = ConfigResolver::resolve($raw, 'qa');
        self::assertSame(['migrate --force'], $qa->deployCommands);
        self::assertSame('app', $qa->sources['deployCommands']);

        $defaults = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->environment('qa')->toArray(), 'qa');
        self::assertSame([900, 2048], [$defaults->consoleTimeout, $defaults->consoleMemory]);
        self::assertSame([], $defaults->deployCommands);
        self::assertSame('default', $defaults->sources['deployCommands']);
    }

    public function test_layers_from_the_environment_replace_the_apps(): void
    {
        $datadog = 'arn:aws:lambda:us-east-1:464622532012:layer:Datadog-Extension-ARM:65';
        $sentry = 'arn:aws:lambda:us-east-1:943013980633:layer:SentryNodeServerlessSDK:1';
        $raw = App::make('shop')->region('us-east-1')
            ->layers([$datadog])
            ->environment('staging', fn (Environment $e) => $e->layers([]))
            ->environment('production', fn (Environment $e) => $e->layers(['unused'])->layers([$sentry, $datadog]))
            ->environment('qa')
            ->toArray();

        $production = ConfigResolver::resolve($raw, 'production');
        self::assertSame([$sentry, $datadog], $production->layers, 'a later call replaces the list; order is kept');
        self::assertSame('environment', $production->sources['layers']);

        $staging = ConfigResolver::resolve($raw, 'staging');
        self::assertSame([], $staging->layers, 'an environment list replaces the app list, even when empty');

        $qa = ConfigResolver::resolve($raw, 'qa');
        self::assertSame([$datadog], $qa->layers);
        self::assertSame('app', $qa->sources['layers']);
        self::assertSame([$datadog], $qa->withAccount('111111111111')->layers, 'copies keep the layers');

        $plain = App::make('shop')->region('us-east-1')->environment('qa')->toArray();
        self::assertArrayNotHasKey('layers', $plain, 'configurations without layers() keep their shape');
        self::assertArrayNotHasKey('layers', $plain['environments']['qa']);
        $defaults = ConfigResolver::resolve($plain, 'qa');
        self::assertSame([], $defaults->layers);
        self::assertSame('default', $defaults->sources['layers']);
    }

    public function test_production_is_protected_unless_switched_off(): void
    {
        $raw = App::make('shop')->region('us-east-1')
            ->environment('production')
            ->environment('staging')
            ->environment('critical', fn (Environment $e) => $e->protected())
            ->toArray();

        self::assertTrue(ConfigResolver::resolve($raw, 'production')->isProtected());
        self::assertFalse(ConfigResolver::resolve($raw, 'staging')->isProtected());
        self::assertTrue(ConfigResolver::resolve($raw, 'critical')->isProtected());
        self::assertSame('environment', ConfigResolver::resolve($raw, 'critical')->sources['protected']);

        $off = App::make('shop')->region('us-east-1')->environment('production', fn (Environment $e) => $e->protected(false))->toArray();
        self::assertFalse(ConfigResolver::resolve($off, 'production')->isProtected());
    }

    public function test_bundle_variables_is_off_unless_switched_on(): void
    {
        $raw = App::make('shop')->region('us-east-1')
            ->environment('production')
            ->environment('staging', fn (Environment $e) => $e->bundleVariables())
            ->toArray();

        self::assertFalse(ConfigResolver::resolve($raw, 'production')->bundleVariables);
        self::assertSame('default', ConfigResolver::resolve($raw, 'production')->sources['bundleVariables']);
        self::assertTrue(ConfigResolver::resolve($raw, 'staging')->bundleVariables);
        self::assertSame('environment', ConfigResolver::resolve($raw, 'staging')->sources['bundleVariables']);

        $app = App::make('shop')->region('us-east-1')->bundleVariables()
            ->environment('production', fn (Environment $e) => $e->bundleVariables(false))
            ->environment('staging')
            ->toArray();
        self::assertFalse(ConfigResolver::resolve($app, 'production')->bundleVariables);
        self::assertTrue(ConfigResolver::resolve($app, 'staging')->bundleVariables);
    }

    public function test_telemetry_is_on_unless_switched_off(): void
    {
        $this->withTelemetryEnv(null, function (): void {
            $raw = App::make('shop')->region('us-east-1')
                ->environment('production')
                ->environment('staging', fn (Environment $e) => $e->telemetry(false))
                ->toArray();

            self::assertTrue(ConfigResolver::resolve($raw, 'production')->telemetry);
            self::assertSame('default', ConfigResolver::resolve($raw, 'production')->sources['telemetry']);
            self::assertFalse(ConfigResolver::resolve($raw, 'staging')->telemetry);
            self::assertSame('environment', ConfigResolver::resolve($raw, 'staging')->sources['telemetry']);

            $app = App::make('shop')->region('us-east-1')->telemetry(false)
                ->environment('production', fn (Environment $e) => $e->telemetry())
                ->environment('staging')
                ->toArray();
            self::assertTrue(ConfigResolver::resolve($app, 'production')->telemetry);
            self::assertFalse(ConfigResolver::resolve($app, 'staging')->telemetry);

            $plain = App::make('shop')->region('us-east-1')->environment('production')->toArray();
            $layer = new \Multiapi\Arco\Config\ConfigLayer('layer.json', 'shop', 'us-east-1', 'production', ['settings' => ['telemetry' => false]]);
            $resolved = ConfigResolver::resolve($plain, 'production', $layer);
            self::assertFalse($resolved->telemetry);
            self::assertSame('cloud', $resolved->sources['telemetry']);
        });
    }

    public function test_the_deploy_shell_can_switch_telemetry_off(): void
    {
        $raw = App::make('shop')->region('us-east-1')->environment('production')->toArray();

        $this->withTelemetryEnv('1', function () use ($raw): void {
            self::assertFalse(ConfigResolver::resolve($raw, 'production')->telemetry);
        });
        $this->withTelemetryEnv('0', function () use ($raw): void {
            self::assertTrue(ConfigResolver::resolve($raw, 'production')->telemetry, 'only "1" disables');
        });
    }

    public function test_a_literal_disable_variable_switches_telemetry_off(): void
    {
        $this->withTelemetryEnv(null, function (): void {
            $raw = App::make('shop')->region('us-east-1')->variables(['ARCO_TELEMETRY_DISABLE' => '1'])
                ->environment('production')
                ->environment('staging', fn (Environment $e) => $e->variables(['ARCO_TELEMETRY_DISABLE' => '0']))
                ->environment('preview', fn (Environment $e) => $e->telemetry(false))
                ->toArray();

            $production = ConfigResolver::resolve($raw, 'production');
            self::assertFalse($production->telemetry);
            self::assertSame('app', $production->sources['telemetry'], 'where the variable is set');
            self::assertSame('1', $production->variables['ARCO_TELEMETRY_DISABLE'], 'the variable still reaches the function');
            self::assertTrue(ConfigResolver::resolve($raw, 'staging')->telemetry, 'only "1" disables');
            self::assertSame('environment', ConfigResolver::resolve($raw, 'preview')->sources['telemetry'], 'the setting already said off');

            // A reference is resolved only in the function: the runtime decides.
            $reference = App::make('shop')->region('us-east-1')
                ->environment('production', fn (Environment $e) => $e->variables(['ARCO_TELEMETRY_DISABLE' => 'arco-ssm:/shop/telemetry']))
                ->toArray();
            self::assertTrue(ConfigResolver::resolve($reference, 'production')->telemetry);
        });
    }

    private function withTelemetryEnv(?string $value, callable $run): void
    {
        $original = getenv('ARCO_TELEMETRY_DISABLE');
        putenv($value === null ? 'ARCO_TELEMETRY_DISABLE' : "ARCO_TELEMETRY_DISABLE=$value");
        try {
            $run();
        } finally {
            putenv($original === false ? 'ARCO_TELEMETRY_DISABLE' : "ARCO_TELEMETRY_DISABLE=$original");
        }
    }

    public function test_access_log_is_off_unless_switched_on(): void
    {
        $raw = App::make('shop')->region('us-east-1')
            ->environment('production')
            ->environment('staging', fn (Environment $e) => $e->accessLog())
            ->toArray();

        self::assertFalse(ConfigResolver::resolve($raw, 'production')->accessLog);
        self::assertSame('default', ConfigResolver::resolve($raw, 'production')->sources['accessLog']);
        self::assertTrue(ConfigResolver::resolve($raw, 'staging')->accessLog);
        self::assertSame('environment', ConfigResolver::resolve($raw, 'staging')->sources['accessLog']);

        $app = App::make('shop')->region('us-east-1')->accessLog()
            ->environment('production', fn (Environment $e) => $e->accessLog(false))
            ->environment('staging')
            ->toArray();
        self::assertFalse(ConfigResolver::resolve($app, 'production')->accessLog);
        self::assertTrue(ConfigResolver::resolve($app, 'staging')->accessLog);
    }

    public function test_release_database_connections_is_off_unless_switched_on(): void
    {
        $raw = App::make('shop')->region('us-east-1')
            ->environment('production')
            ->environment('staging', fn (Environment $e) => $e->releaseDatabaseConnections())
            ->toArray();

        self::assertFalse(ConfigResolver::resolve($raw, 'production')->releaseDatabaseConnections);
        self::assertSame('default', ConfigResolver::resolve($raw, 'production')->sources['releaseDatabaseConnections']);
        self::assertTrue(ConfigResolver::resolve($raw, 'staging')->releaseDatabaseConnections);
        self::assertSame('environment', ConfigResolver::resolve($raw, 'staging')->sources['releaseDatabaseConnections']);

        $app = App::make('shop')->region('us-east-1')->releaseDatabaseConnections()
            ->environment('production', fn (Environment $e) => $e->releaseDatabaseConnections(false))
            ->environment('staging')
            ->toArray();
        self::assertFalse(ConfigResolver::resolve($app, 'production')->releaseDatabaseConnections);
        self::assertTrue(ConfigResolver::resolve($app, 'staging')->releaseDatabaseConnections);
    }

    public function test_console_defaults_unset(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->environment('production')->toArray(), 'production');

        self::assertNull($config->console);
        self::assertNull($config->scheduler);
        self::assertNull($config->logRetention);
        self::assertFalse($config->consoleEnabled());
    }

    public function test_scheduler_implies_console(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->scheduler(1)->environment('production')->toArray(), 'production');

        self::assertTrue($config->consoleEnabled());
        self::assertNull($config->console);
        self::assertSame(1, $config->scheduler);
    }

    public function test_environment_turns_off_app_scheduler(): void
    {
        $raw = App::make('shop')->region('us-east-1')->scheduler(5)
            ->environment('production', fn (Environment $e) => $e->scheduler(false)->logRetention(false))
            ->toArray();
        $config = ConfigResolver::resolve($raw, 'production');

        self::assertNull($config->scheduler);
        self::assertSame('environment', $config->sources['scheduler']);
        self::assertFalse($config->logRetention);
        self::assertFalse($config->consoleEnabled());
    }

    public function test_environment_queue_merges_over_app_queue(): void
    {
        $raw = App::make('shop')->region('us-east-1')
            ->queue('jobs')->queue('emails', timeout: 120)
            ->environment('production', fn (Environment $e) => $e->queue('emails', memory: 2048)->queue('reports'))
            ->toArray();

        $config = ConfigResolver::resolve($raw, 'production');

        self::assertSame(['jobs', 'emails', 'reports'], array_map(fn ($q) => $q->name, $config->queues));
        self::assertSame(60, $config->queues[0]->timeout);
        self::assertSame(120, $config->queues[1]->timeout);
        self::assertSame(2048, $config->queues[1]->memory);
        self::assertSame(1024, $config->queues[0]->memory);
        self::assertSame('environment', $config->sources['queues']);
    }

    public function test_environment_false_drops_a_queue(): void
    {
        $raw = App::make('shop')->region('us-east-1')->queue('jobs')->queue('emails')
            ->environment('production', fn (Environment $e) => $e->queue('emails', false))
            ->environment('staging')
            ->toArray();

        self::assertSame(['jobs'], array_map(fn ($q) => $q->name, ConfigResolver::resolve($raw, 'production')->queues));
        $staging = ConfigResolver::resolve($raw, 'staging');
        self::assertSame(['jobs', 'emails'], array_map(fn ($q) => $q->name, $staging->queues));
        self::assertSame('app', $staging->sources['queues']);
    }

    public function test_no_queues_is_default_source(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->environment('production')->toArray(), 'production');

        self::assertSame([], $config->queues);
        self::assertSame('default', $config->sources['queues']);
        self::assertNull($config->defaultQueue());
    }

    public function test_default_queue_is_first_unless_marked(): void
    {
        $first = ConfigResolver::resolve(App::make('shop')->queue('jobs')->queue('emails')->environment('production')->toArray(), 'production');
        self::assertSame('jobs', $first->defaultQueue()?->name);

        $marked = ConfigResolver::resolve(App::make('shop')->queue('jobs')->queue('emails', default: true)->environment('production')->toArray(), 'production');
        self::assertSame('emails', $marked->defaultQueue()?->name);
        self::assertFalse($marked->queues[0]->default);
    }

    public function test_existing_queue_defaults_to_no_dlq(): void
    {
        $raw = App::make('shop')->queue('legacy', existing: 'old-queue')->queue('own')->queue('own2', dlq: false)->environment('production')->toArray();
        $queues = ConfigResolver::resolve($raw, 'production')->queues;

        self::assertFalse($queues[0]->dlq);
        self::assertTrue($queues[1]->dlq);
        self::assertFalse($queues[2]->dlq);
    }

    public function test_worker_function_name(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->environment('production')->toArray(), 'production');

        self::assertSame('shop-production-queue-emails', $config->workerFunctionName('emails'));
    }

    public function test_environment_storage_merges_over_app_storage(): void
    {
        $raw = App::make('shop')->region('us-east-1')
            ->storage('files', expire: ['tmp/' => 1])->storage('backups')
            ->environment('production', fn (Environment $e) => $e->storage('files', public: ['public/'])->storage('backups', false)->storage('media'))
            ->environment('staging')
            ->toArray();
        $config = ConfigResolver::resolve($raw, 'production');

        self::assertSame(['files', 'media'], array_map(fn ($s) => $s->name, $config->storage));
        self::assertSame(['public/'], $config->storage[0]->public);
        self::assertSame(['tmp/' => 1], $config->storage[0]->expire);
        self::assertSame([], $config->storage[1]->public);
        self::assertSame('environment', $config->sources['storage']);
        $staging = ConfigResolver::resolve($raw, 'staging');
        self::assertSame(['files', 'backups'], array_map(fn ($s) => $s->name, $staging->storage));
        self::assertSame('app', $staging->sources['storage']);
        self::assertSame('default', ConfigResolver::resolve(App::make('shop')->environment('production')->toArray(), 'production')->sources['storage']);
    }

    public function test_default_storage_is_first_unless_marked(): void
    {
        $first = ConfigResolver::resolve(App::make('shop')->storage('files')->storage('media')->environment('production')->toArray(), 'production');
        self::assertSame('files', $first->defaultStorage()?->name);
        self::assertTrue($first->storage[0]->default);
        self::assertFalse($first->storage[1]->default);

        $marked = ConfigResolver::resolve(App::make('shop')->storage('files')->storage('media', default: true)->environment('production')->toArray(), 'production');
        self::assertSame('media', $marked->defaultStorage()?->name);
        self::assertFalse($marked->storage[0]->default);

        self::assertNull(ConfigResolver::resolve(App::make('shop')->environment('production')->toArray(), 'production')->defaultStorage());
    }

    public function test_no_default_storage_when_every_entry_opts_out(): void
    {
        $resolve = fn (App $app) => ConfigResolver::resolve($app->environment('production')->toArray(), 'production');

        $none = $resolve(App::make('shop')->storage('files', default: false)->storage('media', default: false));
        self::assertNull($none->defaultStorage());
        self::assertCount(2, $none->storage);

        // One entry that says nothing keeps the usual rule: the first is the default.
        $mixed = $resolve(App::make('shop')->storage('files', default: false)->storage('media'));
        self::assertSame('files', $mixed->defaultStorage()?->name);
        $single = $resolve(App::make('shop')->storage('files'));
        self::assertSame('files', $single->defaultStorage()?->name);
    }

    public function test_storage_existing_and_cors(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->storage('files', existing: 'legacy-bucket', cors: ['*'])->environment('production')->toArray(), 'production');

        self::assertSame('legacy-bucket', $config->storage[0]->existing);
        self::assertSame(['*'], $config->storage[0]->cors);
    }

    public function test_cache_and_failed_jobs_tables_resolve_environment_over_app(): void
    {
        $raw = App::make('shop')->region('us-east-1')->cache()->failedJobsTable(existing: 'jobs')
            ->environment('production', fn (Environment $e) => $e->cache(false))
            ->environment('staging', fn (Environment $e) => $e->cache(existing: 'legacy-cache'))
            ->environment('qa')
            ->toArray();

        $production = ConfigResolver::resolve($raw, 'production');
        self::assertNull($production->cacheTable);
        self::assertSame('environment', $production->sources['cache']);
        self::assertSame('failed-jobs', $production->failedJobsTable?->kind);
        self::assertSame('jobs', $production->failedJobsTable->existing);
        self::assertSame('app', $production->sources['failedJobsTable']);

        $staging = ConfigResolver::resolve($raw, 'staging');
        self::assertSame('cache', $staging->cacheTable?->kind);
        self::assertSame('legacy-cache', $staging->cacheTable->existing);

        $qa = ConfigResolver::resolve($raw, 'qa');
        self::assertSame('cache', $qa->cacheTable?->kind);
        self::assertNull($qa->cacheTable->existing);
        self::assertSame('app', $qa->sources['cache']);

        $none = ConfigResolver::resolve(App::make('shop')->environment('production')->toArray(), 'production');
        self::assertNull($none->cacheTable);
        self::assertNull($none->failedJobsTable);
        self::assertSame('default', $none->sources['cache']);
        self::assertSame('default', $none->sources['failedJobsTable']);
    }

    public function test_dns_cloudflare_is_cloudflare_and_not_a_profile(): void
    {
        $raw = App::make('shop')->region('us-east-1')
            ->domain('shop.example.com')
            ->dns('cloudflare')
            ->environment('staging', fn (Environment $e) => $e->dns('acme-dns'))
            ->environment('production')
            ->toArray();

        $production = ConfigResolver::resolve($raw, 'production');
        self::assertTrue($production->dnsCloudflare);
        self::assertNull($production->dnsProfile);
        self::assertFalse($production->dnsManual);
        self::assertSame('app', $production->sources['dns']);
        self::assertTrue($production->withAccount('111111111111')->dnsCloudflare);

        $staging = ConfigResolver::resolve($raw, 'staging');
        self::assertFalse($staging->dnsCloudflare);
        self::assertSame('acme-dns', $staging->dnsProfile);
    }

    public function test_vpc_endpoints_are_normalised(): void
    {
        $raw = App::make('shop')
            ->region('us-east-1')
            ->vpc(['subnet-a1'], ['sg-b2'], endpoints: ['s3', 'dynamodb' => 'vpce-0abc'])
            ->environment('staging')
            ->environment('production', fn (Environment $e) => $e->vpc(['subnet-c3'], ['sg-e5']))
            ->toArray();

        $vpc = ConfigResolver::resolve($raw, 'staging')->vpc;
        self::assertInstanceOf(VpcConfig::class, $vpc);
        self::assertSame([['service' => 's3', 'id' => null], ['service' => 'dynamodb', 'id' => 'vpce-0abc']], $vpc->endpoints);
        self::assertSame(['s3' => null, 'dynamodb' => 'vpce-0abc'], $vpc->endpointIds());
        self::assertSame([], ConfigResolver::resolve($raw, 'production')->vpc?->endpoints);
    }

    public function test_vpc_endpoint_entries_that_are_not_strings_are_kept_for_the_validator(): void
    {
        $raw = App::make('shop')->region('us-east-1')->vpc(['subnet-a1'], ['sg-b2'], endpoints: ['s3' => null, 'dynamodb' => ['x'], 7])->environment('production')->toArray();

        $vpc = ConfigResolver::resolve($raw, 'production')->vpc;

        self::assertInstanceOf(VpcConfig::class, $vpc);
        self::assertSame([['service' => 's3', 'id' => 'null'], ['service' => 'dynamodb', 'id' => '["x"]'], ['service' => '7', 'id' => null]], $vpc->endpoints);
    }

    public function test_vpc_resolves_from_the_app_and_an_environment_replaces_or_clears_it(): void
    {
        $raw = App::make('shop')
            ->region('us-east-1')
            ->vpc(subnets: ['subnet-a1'], securityGroups: ['sg-b2'])
            ->environment('staging')
            ->environment('production', fn (Environment $e) => $e->vpc(subnets: ['subnet-c3', 'subnet-d4'], securityGroups: ['sg-e5']))
            ->environment('local', fn (Environment $e) => $e->vpc(false))
            ->toArray();

        $staging = ConfigResolver::resolve($raw, 'staging')->vpc;
        self::assertInstanceOf(VpcConfig::class, $staging);
        self::assertSame([['subnet-a1'], ['sg-b2']], [$staging->subnets, $staging->securityGroups]);
        self::assertSame('app', ConfigResolver::resolve($raw, 'staging')->sources['vpc']);

        $production = ConfigResolver::resolve($raw, 'production')->vpc;
        self::assertSame([['subnet-c3', 'subnet-d4'], ['sg-e5']], [$production?->subnets, $production?->securityGroups]);

        self::assertNull(ConfigResolver::resolve($raw, 'local')->vpc);
        self::assertNull(ConfigResolver::resolve(App::make('shop')->region('us-east-1')->environment('production')->toArray(), 'production')->vpc);
    }

    public function test_web_event_from_environment_overrides_app(): void
    {
        $raw = App::make('shop')->region('us-east-1')->web('function')
            ->environment('production', fn (Environment $e) => $e->web('event', memory: 512))
            ->toArray();

        $c = ConfigResolver::resolve($raw, 'production');

        self::assertSame('event', $c->web->mode);
        self::assertSame(512, $c->web->memory);
        self::assertSame(5, $c->web->warm);
        self::assertSame('environment', $c->sources['web']);
        self::assertSame('shop-production-web', $c->webFunctionName());
    }

    public function test_event_mode_defaults_timeout_to_28(): void
    {
        $event = fn (?int $timeout) => ConfigResolver::resolve(
            App::make('shop')->region('us-east-1')->environment('production', function (Environment $e) use ($timeout) {
                $e->web('event');
                return $timeout === null ? $e : $e->timeout($timeout);
            })->toArray(),
            'production',
        );

        self::assertSame(28, $event(null)->timeout);
        self::assertSame('default', $event(null)->sources['timeout']);
        self::assertSame(20, $event(20)->timeout);
        self::assertSame(30, ConfigResolver::resolve(App::make('shop')->region('us-east-1')->environment('production')->toArray(), 'production')->timeout);
    }

    public function test_declared_environments(): void
    {
        $raw = App::make('shop')->region('us-east-1')->environment('a')->environment('b-web')->toArray();

        self::assertSame(['a', 'b-web'], ConfigResolver::resolve($raw, 'a')->declaredEnvironments);
    }

    public function test_storage_cdn_normalizes_and_merges(): void
    {
        $storage = fn (callable $app, ?callable $env = null) => ConfigResolver::resolve(
            $app(App::make('shop')->region('us-east-1'))->environment('production', $env)->toArray(),
            'production',
        )->storage[0]->cdn;

        self::assertSame('/files', $storage(fn (App $a) => $a->storage('files', cdn: true)));
        self::assertSame('/downloads', $storage(fn (App $a) => $a->storage('files', cdn: '/downloads')));
        self::assertNull($storage(fn (App $a) => $a->storage('files')));
        self::assertNull($storage(fn (App $a) => $a->storage('files', cdn: false)));
        self::assertNull($storage(fn (App $a) => $a->storage('files', cdn: true), fn ($e) => $e->storage('files', cdn: false)));
        self::assertSame('/x', $storage(fn (App $a) => $a->storage('files', cdn: true), fn ($e) => $e->storage('files', cdn: '/x')));
        self::assertSame('/files', $storage(fn (App $a) => $a->storage('files', cdn: true), fn ($e) => $e->storage('files', expire: ['tmp/' => 1])));
    }

    public function test_the_managed_runtime_is_off_unless_switched_on(): void
    {
        $raw = App::make('shop')->region('us-east-1')
            ->environment('production')
            ->environment('staging', fn (Environment $e) => $e->managed())
            ->toArray();

        self::assertFalse(ConfigResolver::resolve($raw, 'production')->managed);
        self::assertSame('default', ConfigResolver::resolve($raw, 'production')->sources['managed']);
        self::assertTrue(ConfigResolver::resolve($raw, 'staging')->managed);
        self::assertSame('environment', ConfigResolver::resolve($raw, 'staging')->sources['managed']);

        $app = App::make('shop')->region('us-east-1')->managed()
            ->environment('production', fn (Environment $e) => $e->managed(false))
            ->environment('staging')
            ->toArray();
        self::assertFalse(ConfigResolver::resolve($app, 'production')->managed);
        self::assertTrue(ConfigResolver::resolve($app, 'staging')->managed);
        self::assertSame('app', ConfigResolver::resolve($app, 'staging')->sources['managed']);
        self::assertTrue(ConfigResolver::resolve($app, 'staging')->withRegion('us-west-2')->managed, 'copies keep it');
    }
}
