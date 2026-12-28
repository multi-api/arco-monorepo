<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Commands;

use Multiapi\Arco\Commands\InfoCommand;
use PHPUnit\Framework\TestCase;

final class InfoCommandTest extends TestCase
{
    private string|false $boundaryEnv = false;

    protected function setUp(): void
    {
        $this->boundaryEnv = getenv('ARCO_PERMISSIONS_BOUNDARY');
    }

    /** Restored even when an assertion fails mid-test, so the env var never leaks into the next test. */
    protected function tearDown(): void
    {
        putenv($this->boundaryEnv === false ? 'ARCO_PERMISSIONS_BOUNDARY' : 'ARCO_PERMISSIONS_BOUNDARY=' . $this->boundaryEnv);
    }

    public function test_shows_resolved_settings_with_sources_and_masks_plain_secrets(): void
    {
        $project = new ProjectFixture(ProjectFixture::standardConfig());
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();
        self::assertMatchesRegularExpression('/concurrency\s+48\s+app/', $display);
        self::assertMatchesRegularExpression('/timeout\s+60\s+environment/', $display);
        self::assertMatchesRegularExpression('/auth\s+public\s+default/', $display);
        self::assertMatchesRegularExpression('/maxInstances\s+-\s+default/', $display);
        self::assertStringNotContainsString('maxEnvironments', $display);
        self::assertMatchesRegularExpression('/runtime\.build\s+php8\.5\.13-fp1\.13\.6-r1 \(FrankenPHP 1\.13\.6, PHP 8\.5\.13\)\s+default/', $display);
        self::assertStringContainsString('arco-ssm:/shop/production/app-key', $display);
        self::assertStringNotContainsString('plain-token', $display);
        $project->restore();
    }

    public function test_json_output(): void
    {
        $project = new ProjectFixture(ProjectFixture::standardConfig());
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);

        $json = json_decode($tester->getDisplay(), true);
        self::assertSame('shop-production', $json['function']);
        self::assertNull($json['url']);
        self::assertSame(60, $json['settings']['timeout']);
        self::assertArrayHasKey('maxInstances', $json['settings']);
        self::assertTrue($json['settings']['telemetry'], 'on by default');
        self::assertArrayNotHasKey('maxEnvironments', $json['settings']);
        self::assertSame('php8.5.13-fp1.13.6-r1 (FrankenPHP 1.13.6, PHP 8.5.13)', $json['settings']['runtime.build']);
        self::assertSame(4, $json['settings']['runtime.workers'], 'an integer since 0.9 (it was "4-64")');
        self::assertSame(64, $json['settings']['runtime.maxThreads']);
        $project->restore();
    }

    public function test_a_deprecated_queue_spelling_is_warned_once_with_several_environments(): void
    {
        $config = str_replace('->concurrency(48)', "->concurrency(48)->queue('emails', concurrency: 5)->queue('jobs', concurrency: 3)", ProjectFixture::standardConfig());
        $project = new ProjectFixture($config);
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);

        self::assertSame(1, substr_count($tester->getDisplay(), 'is deprecated'));
        $project->restore();
    }

    public function test_shows_domains_and_dns_mode(): void
    {
        $config = str_replace("->timeout(60)", "->timeout(60)->domain(['arco.acmeapp.io', 'api-arco.acmeapp.io'])->dns('acme-dns')", ProjectFixture::standardConfig());
        $project = new ProjectFixture($config);
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        $display = $tester->getDisplay();
        self::assertMatchesRegularExpression('/domains\s+arco\.acmeapp\.io, api-arco\.acmeapp\.io\s+environment/', $display);
        self::assertMatchesRegularExpression('/dns\s+acme-dns\s+environment/', $display);

        $tester->execute(['--env' => 'staging'], ['interactive' => false]);
        self::assertMatchesRegularExpression('/domains\s+-\s+default/', $tester->getDisplay());

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true);
        self::assertSame(['arco.acmeapp.io', 'api-arco.acmeapp.io'], $json['domains']);
        self::assertNull($json['distribution']);
        $project->restore();
    }

    public function test_shows_console_settings_deploy_commands_and_the_live_version(): void
    {
        $config = str_replace("->timeout(60)", "->timeout(60)->console(timeout: 300)->deployCommands(['migrate --force'])", ProjectFixture::consoleConfig());
        $project = new ProjectFixture($config);
        putenv('AWS_PROFILE=p');
        $status = new \Multiapi\Arco\Deploy\AppStatus('shop-production', 'Active', 'abc.on.aws', 'rev-1', null, null, 'shop-production-console', '7');
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => new FakeDeployer(status: $status)));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        $display = $tester->getDisplay();
        self::assertMatchesRegularExpression('/consoleTimeout\s+300\s+environment/', $display);
        self::assertMatchesRegularExpression('/deployCommands\s+migrate --force\s+environment/', $display);
        self::assertMatchesRegularExpression('/protected\s+yes\s+default/', $display, 'yes/no come from the translator (en here)');
        self::assertStringContainsString('shop-production-console (version 7)', $display);

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true);
        self::assertSame(['function' => 'shop-production-console', 'version' => '7', 'enabled' => true], $json['console']);
        self::assertSame(['migrate --force'], $json['deployCommands']);
        self::assertTrue($json['settings']['protected']);
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_shows_a_paused_scheduler(): void
    {
        $config = str_replace("->timeout(60)", "->timeout(60)->scheduler(5)", ProjectFixture::consoleConfig());
        $project = new ProjectFixture($config);
        putenv('AWS_PROFILE=p');
        $status = fn (?bool $paused) => new \Multiapi\Arco\Deploy\AppStatus('shop-production', 'Active', 'abc.on.aws', 'rev-1', null, null, 'shop-production-console', '7', schedulerPaused: $paused);
        $deployer = new FakeDeployer(status: $status(true));
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => $deployer));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        self::assertMatchesRegularExpression('/scheduler\s+every 5 min \(paused\)\s+environment/', $tester->getDisplay());
        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true);
        self::assertSame(5, $json['settings']['scheduler']);
        self::assertTrue($json['settings']['schedulerPaused']);

        $deployer->status = $status(false);
        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        self::assertStringNotContainsString('(paused)', $tester->getDisplay());
        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        self::assertFalse(json_decode($tester->getDisplay(), true)['settings']['schedulerPaused']);

        $deployer->status = $status(null);
        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true);
        self::assertArrayHasKey('schedulerPaused', $json['settings']);
        self::assertNull($json['settings']['schedulerPaused']);
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_a_paused_scheduler_reads_as_spanish(): void
    {
        $project = new ProjectFixture(str_replace("->timeout(60)", "->timeout(60)->scheduler(5)", ProjectFixture::consoleConfig()));
        putenv('AWS_PROFILE=p');
        $status = new \Multiapi\Arco\Deploy\AppStatus('shop-production', 'Active', 'abc.on.aws', 'rev-1', null, null, 'shop-production-console', '7', schedulerPaused: true);
        $app = \Multiapi\Arco\Cli\Application::create();
        $app->addCommands([new InfoCommand(deployerFactory: fn () => new FakeDeployer(status: $status))]);
        $app->setAutoExit(false);
        $tester = new \Symfony\Component\Console\Tester\ApplicationTester($app);
        $tester->run(['command' => 'info', '--env' => 'production', '--lang' => 'es'], ['interactive' => false]);
        self::assertMatchesRegularExpression('/scheduler\s+cada 5 min \(en pausa\)\s+environment/', $tester->getDisplay());
        putenv('AWS_PROFILE');
        $project->restore();
    }

    private static function managedStatus(): \Multiapi\Arco\Deploy\AppStatus
    {
        $arn = 'arn:aws:lambda:us-east-1:742779410713:runtime/arco-php-85';
        return new \Multiapi\Arco\Deploy\AppStatus('shop-production', 'Active', 'abc.on.aws', 'rev-1', null, null, 'shop-production-console', '7', runtimes: [
            'shop-production-console' => ['runtime' => 'custom', 'managed' => true, 'runtimeArn' => $arn, 'alias' => 'c1', 'version' => 'arn:aws:lambda:us-east-1::runtime:abc123'],
            'shop-production-queue-emails' => ['runtime' => 'provided.al2023', 'managed' => false, 'runtimeArn' => null, 'alias' => null, 'version' => null],
        ]);
    }

    public function test_shows_the_managed_runtime_of_each_function(): void
    {
        $project = new ProjectFixture(str_replace("->console()", "->console()->managed()", ProjectFixture::consoleConfig()));
        putenv('AWS_PROFILE=p');
        $deployer = new FakeDeployer(status: self::managedStatus());
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => $deployer));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertMatchesRegularExpression('/managed yes app/', $display);
        self::assertStringContainsString('Runtime of shop-production-console managed PHP runtime arco-php-85, alias c1, version abc123', $display);
        self::assertStringContainsString('Runtime of shop-production-queue-emails provided.al2023', $display);

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($json['settings']['managed']);
        self::assertSame('managed', array_key_last($json['settings']), 'appended to settings');
        self::assertSame(['enabled', 'runtime', 'alias', 'functions'], array_keys($json['managedRuntime']));
        self::assertTrue($json['managedRuntime']['enabled']);
        self::assertSame('arn:aws:lambda:us-east-1:742779410713:runtime/arco-php-85', $json['managedRuntime']['runtime']);
        self::assertSame('c1', $json['managedRuntime']['alias']);
        self::assertSame(self::managedStatus()->runtimes, $json['managedRuntime']['functions']);
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_without_managed_the_runtimes_show_only_while_a_function_is_still_on_it(): void
    {
        $project = new ProjectFixture(ProjectFixture::consoleConfig());
        putenv('AWS_PROFILE=p');
        $deployer = new FakeDeployer(status: self::managedStatus());
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => $deployer));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        self::assertStringContainsString('Runtime of shop-production-console', $tester->getDisplay());
        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($json['settings']['managed']);
        self::assertFalse($json['managedRuntime']['enabled']);
        self::assertNull($json['managedRuntime']['runtime']);
        self::assertNull($json['managedRuntime']['alias']);

        $deployer->status = new \Multiapi\Arco\Deploy\AppStatus('shop-production', 'Active', 'abc.on.aws', 'rev-1', runtimes: [
            'shop-production-console' => ['runtime' => 'provided.al2023', 'managed' => false, 'runtimeArn' => null, 'alias' => null, 'version' => null],
        ]);
        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        self::assertStringNotContainsString('Runtime of', $tester->getDisplay());

        $deployer->status = null;
        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        self::assertStringContainsString('"functions": {}', $tester->getDisplay());
        putenv('AWS_PROFILE');
        $project->restore();
    }

    private static function tenantConfig(): string
    {
        return str_replace("->timeout(60)", "->timeout(60)->domain('shop.example.com')->tenantDomains('routing.example.com')", ProjectFixture::standardConfig());
    }

    /** @return array{distribution: string, connectionGroup: string, target: string, endpoint: string, tenants: int|null, error: \Throwable|null} */
    private static function tenantStatus(?int $tenants, ?\Throwable $error = null): array
    {
        return ['distribution' => 'ETENANT', 'connectionGroup' => 'cg_1', 'target' => 'routing.example.com', 'endpoint' => 'd222.cloudfront.net', 'tenants' => $tenants, 'error' => $error];
    }

    public function test_shows_the_tenant_domains_with_their_count(): void
    {
        $project = new ProjectFixture(self::tenantConfig());
        putenv('AWS_PROFILE=p');
        $deployer = new FakeDeployer(status: new \Multiapi\Arco\Deploy\AppStatus('shop-production', 'Active', 'abc.on.aws', 'rev-1'));
        $deployer->tenantStatus = self::tenantStatus(42);
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => $deployer));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('Tenant distribution ETENANT (connection group cg_1)', $display);
        self::assertStringContainsString('Tenant target routing.example.com (CNAME d222.cloudfront.net)', $display);
        self::assertStringContainsString('Customer domains 42', $display);

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['distribution' => 'ETENANT', 'connectionGroup' => 'cg_1', 'target' => 'routing.example.com', 'endpoint' => 'd222.cloudfront.net', 'tenants' => 42], $json['tenantDomains']);
        self::assertSame(['tenantDomains', 'http', 'web', 'managedRuntime'], array_slice(array_keys($json), -4), 'appended after the existing keys, http (0.27) after it, then web and managedRuntime');
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_resources_json_has_the_tenant_domains_and_their_config_item(): void
    {
        $project = new ProjectFixture(self::tenantConfig());
        putenv('AWS_PROFILE=p');
        $deployer = new FakeDeployer();
        $deployer->tagged = self::tagged();
        $deployer->tenantStatus = self::tenantStatus(42);
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => $deployer));

        $tester->execute(['--env' => 'production', '--resources' => true, '--json' => true], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['schema', 'app', 'environment', 'group', 'resources', 'variables', 'config', 'schedules', 'scheduler', 'tenantDomains', 'http', 'web'], array_keys($json), 'tenantDomains appended, then http (0.28), then web');
        self::assertSame(['distribution' => 'ETENANT', 'connectionGroup' => 'cg_1', 'target' => 'routing.example.com', 'endpoint' => 'd222.cloudfront.net', 'tenants' => 42], $json['tenantDomains']);
        $item = array_values(array_filter($json['config'], fn (array $item) => $item['kind'] === 'tenantDomains'));
        self::assertSame([['kind' => 'tenantDomains', 'name' => 'tenantDomains', 'source' => 'arco.php', 'options' => ['target' => 'routing.example.com']]], $item);

        $deployer->tenantStatus = self::tenantStatus(null, \Multiapi\Arco\Deploy\DeployException::make('info.tenant_unverified', ['tenant' => 'dt_9', 'error' => 'denied']));
        $tester->execute(['--env' => 'production', '--resources' => true, '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertNull($json['tenantDomains']['tenants']);

        $deployer->tenantStatus = null;
        $tester->execute(['--env' => 'production', '--resources' => true, '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('tenantDomains', $json, 'without a tenant stack');
        self::assertContains('tenantDomains', array_column($json['config'], 'kind'), 'the config item needs no stack');
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_an_unknown_tenant_count_is_null_in_json_and_says_why_in_text(): void
    {
        $project = new ProjectFixture(self::tenantConfig());
        putenv('AWS_PROFILE=p');
        $deployer = new FakeDeployer(status: new \Multiapi\Arco\Deploy\AppStatus('shop-production', 'Active', 'abc.on.aws', 'rev-1'));
        $deployer->tenantStatus = self::tenantStatus(null, \Multiapi\Arco\Deploy\DeployException::make('info.tenant_unverified', ['tenant' => 'dt_9', 'error' => 'GetDistributionTenant: AccessDenied: no']));
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => $deployer));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('unknown (tenant dt_9 could not be checked: GetDistributionTenant: AccessDenied: no)', preg_replace('/\s+/', ' ', $tester->getDisplay()));

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        $tester->assertCommandIsSuccessful();
        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('tenants', $json['tenantDomains']);
        self::assertNull($json['tenantDomains']['tenants']);
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_without_a_tenant_stack_there_is_no_tenant_domains_key_and_info_keeps_its_keys(): void
    {
        $project = new ProjectFixture(self::tenantConfig());
        putenv('AWS_PROFILE=p');
        $deployer = new FakeDeployer(status: new \Multiapi\Arco\Deploy\AppStatus('shop-production', 'Active', 'abc.on.aws', 'rev-1'));
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => $deployer));

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        unset($json['schema']);
        self::assertSame(
            ['function', 'url', 'revision', 'domains', 'distribution', 'console', 'queues', 'storage', 'cache', 'failedJobsTable', 'deployCommands', 'settings', 'dns', 'tables', 'permissions_boundary', 'endpoint_auth', 'vpc', 'runtime', 'schedules', 'http', 'web', 'managedRuntime'],
            array_keys($json),
        );
        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        self::assertStringNotContainsString('Customer domains', $tester->getDisplay());
        self::assertContains('tenantDomainsStatus', $deployer->calls);
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_an_environment_without_domain_or_tenant_domains_looks_for_no_tenant_stack(): void
    {
        $project = new ProjectFixture(ProjectFixture::standardConfig());
        putenv('AWS_PROFILE=p');
        $deployer = new FakeDeployer(status: new \Multiapi\Arco\Deploy\AppStatus('shop-production', 'Active', 'abc.on.aws', 'rev-1'));
        $deployer->tenantStatus = self::tenantStatus(1);
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => $deployer));

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);

        self::assertNotContains('tenantDomainsStatus', $deployer->calls);
        self::assertArrayNotHasKey('tenantDomains', json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_the_tenant_domains_read_as_spanish(): void
    {
        $project = new ProjectFixture(self::tenantConfig());
        putenv('AWS_PROFILE=p');
        $deployer = new FakeDeployer(status: new \Multiapi\Arco\Deploy\AppStatus('shop-production', 'Active', 'abc.on.aws', 'rev-1'));
        $deployer->tenantStatus = self::tenantStatus(null, new \RuntimeException('boom'));
        $app = \Multiapi\Arco\Cli\Application::create();
        $app->addCommands([new InfoCommand(deployerFactory: fn () => $deployer)]);
        $app->setAutoExit(false);
        $tester = new \Symfony\Component\Console\Tester\ApplicationTester($app);
        $tester->run(['command' => 'info', '--env' => 'production', '--lang' => 'es'], ['interactive' => false]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('Distribución de tenants ETENANT (grupo de conexión cg_1)', $display);
        self::assertStringContainsString('Dominios de clientes desconocido (boom)', $display);
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_shows_the_telemetry_row(): void
    {
        $project = new ProjectFixture(str_replace("->timeout(60)", "->timeout(60)->telemetry(false)", ProjectFixture::standardConfig()));
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        self::assertMatchesRegularExpression('/\btelemetry\s+no\s+environment/', $tester->getDisplay());
        $project->restore();
    }

    public function test_a_literal_disable_variable_shows_telemetry_off(): void
    {
        $project = new ProjectFixture(str_replace("'API_TOKEN' => 'plain-token'", "'API_TOKEN' => 'plain-token', 'ARCO_TELEMETRY_DISABLE' => '1'", ProjectFixture::standardConfig()));
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        self::assertMatchesRegularExpression('/\btelemetry\s+no\s+environment/', $tester->getDisplay());
        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        self::assertFalse(json_decode($tester->getDisplay(), true)['settings']['telemetry']);
        $project->restore();
    }

    public function test_shows_console_scheduler_and_log_retention_rows(): void
    {
        $config = str_replace("->timeout(60)", "->timeout(60)->console()->scheduler(5)->logRetention(30)", ProjectFixture::standardConfig());
        $project = new ProjectFixture($config);
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        $display = $tester->getDisplay();
        self::assertMatchesRegularExpression('/\bconsole\s+on\s+environment/', $display);
        self::assertMatchesRegularExpression('/scheduler\s+every 5 min\s+environment/', $display);
        self::assertMatchesRegularExpression('/logRetention\s+30 days\s+environment/', $display);

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true);
        // --json carries machine values, as arco.php writes them.
        self::assertTrue($json['settings']['console']);
        self::assertSame(5, $json['settings']['scheduler']);
        self::assertSame(30, $json['settings']['logRetention']);

        $tester->execute(['--env' => 'staging'], ['interactive' => false]);
        $display = $tester->getDisplay();
        self::assertMatchesRegularExpression('/\bconsole\s+not set\s+default/', $display);
        self::assertMatchesRegularExpression('/scheduler\s+off\s+default/', $display);
        self::assertMatchesRegularExpression('/logRetention\s+30 days \(default\)\s+default/', $display);

        $tester->execute(['--env' => 'staging', '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true);
        self::assertArrayHasKey('console', $json['settings']);
        self::assertNull($json['settings']['console']);
        self::assertNull($json['settings']['scheduler']);
        self::assertNull($json['settings']['logRetention']);
        $project->restore();
    }

    public function test_log_retention_never_and_console_off(): void
    {
        $config = str_replace("->timeout(60)", "->timeout(60)->console(false)->logRetention(false)", ProjectFixture::standardConfig());
        $project = new ProjectFixture($config);
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));
        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true);
        self::assertFalse($json['settings']['console']);
        self::assertFalse($json['settings']['logRetention']);

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        self::assertMatchesRegularExpression('/\bconsole\s+off\s+environment/', $tester->getDisplay());
        self::assertMatchesRegularExpression('/logRetention\s+never expire\s+environment/', $tester->getDisplay());
        $project->restore();
    }

    public function test_one_day_retention_is_singular(): void
    {
        $project = new ProjectFixture(str_replace("->timeout(60)", "->timeout(60)->logRetention(1)", ProjectFixture::standardConfig()));
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));
        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        self::assertMatchesRegularExpression('/logRetention\s+1 day\s+environment/', $tester->getDisplay());
        $project->restore();
    }

    public function test_setting_values_read_as_spanish(): void
    {
        $on = str_replace("->timeout(60)", "->timeout(60)->console()->scheduler(5)->logRetention(30)", ProjectFixture::standardConfig());
        $off = str_replace("->timeout(60)", "->timeout(60)->console(false)->logRetention(false)", ProjectFixture::standardConfig());
        $run = function (string $config, string $env): string {
            $project = new ProjectFixture($config);
            $app = \Multiapi\Arco\Cli\Application::create();
            $app->addCommands([new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected'))]);
            $app->setAutoExit(false);
            $tester = new \Symfony\Component\Console\Tester\ApplicationTester($app);
            $tester->run(['command' => 'info', '--env' => $env, '--lang' => 'es'], ['interactive' => false]);
            $project->restore();
            return $tester->getDisplay();
        };

        $display = $run($on, 'production');
        self::assertMatchesRegularExpression('/\bconsole\s+activada\s+environment/', $display);
        self::assertMatchesRegularExpression('/scheduler\s+cada 5 min\s+environment/', $display);
        self::assertMatchesRegularExpression('/logRetention\s+30 días\s+environment/', $display);

        $display = $run($on, 'staging');
        self::assertMatchesRegularExpression('/\bconsole\s+sin definir\s+default/', $display);
        self::assertMatchesRegularExpression('/scheduler\s+desactivado\s+default/', $display);
        self::assertMatchesRegularExpression('/logRetention\s+30 días \(por defecto\)\s+default/', $display);

        $display = $run($off, 'production');
        self::assertMatchesRegularExpression('/\bconsole\s+desactivada\s+environment/', $display);
        self::assertMatchesRegularExpression('/logRetention\s+no expiran\s+environment/', $display);
    }

    public function test_a_console_that_is_off_is_not_looked_up(): void
    {
        $project = new ProjectFixture(ProjectFixture::standardConfig());
        putenv('AWS_PROFILE=p');
        $status = new \Multiapi\Arco\Deploy\AppStatus('shop-production', 'Active', 'abc.on.aws', 'rev-1');
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => new FakeDeployer(status: $status)));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        self::assertStringContainsString('off (not deployed)', $tester->getDisplay());
        self::assertStringNotContainsString('not deployed yet', $tester->getDisplay());

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        self::assertSame(['enabled' => false, 'function' => 'shop-production-console'], json_decode($tester->getDisplay(), true)['console']);
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_a_console_version_that_cannot_be_read_is_unknown_not_missing(): void
    {
        $project = new ProjectFixture(ProjectFixture::consoleConfig());
        putenv('AWS_PROFILE=p');
        $denied = new \Multiapi\Arco\Deploy\AppStatus('shop-production', 'Active', 'abc.on.aws', 'rev-1', null, null, 'shop-production-console', null, 'AccessDeniedException');
        $throttled = new \Multiapi\Arco\Deploy\AppStatus('shop-production', 'Active', 'abc.on.aws', 'rev-1', null, null, 'shop-production-console', null, 'TooManyRequestsException');

        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => new FakeDeployer(status: $denied)));
        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        self::assertStringContainsString('unknown (permission denied: lambda:GetAlias)', $tester->getDisplay());
        self::assertStringNotContainsString('not deployed yet', $tester->getDisplay());
        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        self::assertSame(['function' => 'shop-production-console', 'version' => null, 'error' => 'AccessDeniedException', 'enabled' => true], json_decode($tester->getDisplay(), true)['console']);

        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => new FakeDeployer(status: $throttled)));
        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        self::assertStringContainsString('unknown (TooManyRequestsException)', $tester->getDisplay());
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_expired_credentials_are_reported_instead_of_not_deployed(): void
    {
        $project = new ProjectFixture(ProjectFixture::standardConfig());
        file_put_contents((string) getenv('AWS_CONFIG_FILE'), "[profile acme-sso]\nsso_session = acme\nsso_account_id = 111111111111\n");
        $deployer = new FakeDeployer();
        $deployer->describeError = new \Aws\Exception\CredentialsException('Error retrieving credentials');
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => $deployer));

        putenv('AWS_PROFILE=acme-sso');
        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringNotContainsString('Not deployed yet', $display);
        self::assertStringContainsString('The AWS credentials for profile "acme-sso" are missing or expired', $display);
        self::assertStringContainsString('aws sso login --profile acme-sso', $display);
        self::assertSame(1, $tester->getStatusCode());

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        self::assertStringContainsString('missing or expired', json_decode($tester->getDisplay(), true)['error']);

        putenv('AWS_PROFILE=p');
        $deployer->describeError = new \Aws\Exception\AwsException('expired', new \Aws\Command('GetWebFunction'), ['code' => 'ExpiredTokenException']);
        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        $display = preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('The AWS credentials for profile "p" are missing or expired', $display);
        self::assertStringNotContainsString('sso login', $display);
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_shows_the_queues_with_their_urls_and_worker_versions(): void
    {
        $config = str_replace('->concurrency(48)', "->concurrency(48)->queue('emails')->queue('legacy', existing: 'legacy-jobs', dlq: false)", ProjectFixture::standardConfig());
        $project = new ProjectFixture($config);
        putenv('AWS_PROFILE=p');
        $status = new \Multiapi\Arco\Deploy\AppStatus('shop-production', 'Active', 'abc.on.aws', 'rev-1', queues: [
            'emails' => ['url' => 'https://sqs.us-east-1.amazonaws.com/111111111111/shop-production-emails', 'version' => '4', 'error' => null],
            'legacy' => ['url' => 'https://sqs.us-east-1.amazonaws.com/111111111111/legacy-jobs', 'version' => null, 'error' => null],
        ]);
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => new FakeDeployer(status: $status)));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('Queue emails https://sqs.us-east-1.amazonaws.com/111111111111/shop-production-emails · worker shop-production-queue-emails (version 4)', $display);
        self::assertStringContainsString('Queue legacy https://sqs.us-east-1.amazonaws.com/111111111111/legacy-jobs · worker not deployed yet (run arco deploy)', $display);

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        self::assertSame([
            ['name' => 'emails', 'url' => 'https://sqs.us-east-1.amazonaws.com/111111111111/shop-production-emails', 'existing' => false, 'dlq' => 'shop-production-emails-dlq', 'worker' => ['function' => 'shop-production-queue-emails', 'version' => '4'], 'route' => null],
            ['name' => 'legacy', 'url' => 'https://sqs.us-east-1.amazonaws.com/111111111111/legacy-jobs', 'existing' => true, 'dlq' => null, 'worker' => ['function' => 'shop-production-queue-legacy', 'version' => null], 'route' => null],
        ], json_decode($tester->getDisplay(), true)['queues']);
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_shows_the_http_functions_with_their_urls(): void
    {
        $config = str_replace('->concurrency(48)', "->concurrency(48)->http('reports', routes: ['/api/usage', '/hooks/*'], timeout: 60, memory: 512, maxInstances: 5)->http('late', routes: ['/late'])", ProjectFixture::standardConfig());
        $project = new ProjectFixture($config);
        putenv('AWS_PROFILE=p');
        $status = new \Multiapi\Arco\Deploy\AppStatus('shop-production', 'Active', 'abc.on.aws', 'rev-1', http: [
            'reports' => ['url' => 'https://abc.lambda-url.us-east-1.on.aws/', 'error' => null],
            'late' => ['url' => null, 'error' => null],
        ]);
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => new FakeDeployer(status: $status)));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('HTTP reports https://abc.lambda-url.us-east-1.on.aws/ · /api/usage, /hooks/*', $display);
        self::assertStringContainsString('HTTP late not deployed yet', $display);

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true);
        self::assertSame([
            'reports' => ['function' => 'shop-production-http-reports', 'url' => 'https://abc.lambda-url.us-east-1.on.aws/', 'routes' => ['/api/usage', '/hooks/*'], 'memory' => 512, 'timeout' => 60, 'maxInstances' => 5, 'via' => 'url', 'served' => []],
            'late' => ['function' => 'shop-production-http-late', 'url' => null, 'routes' => ['/late'], 'memory' => 1024, 'timeout' => 30, 'maxInstances' => null, 'via' => 'url', 'served' => []],
        ], $json['http']);
        putenv('AWS_PROFILE');
        $project->restore();

        $project = new ProjectFixture(ProjectFixture::standardConfig());
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));
        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        self::assertStringContainsString('"http": {}', $tester->getDisplay());
        $project->restore();
    }

    public function test_a_via_domain_http_function_shows_where_it_is_served_and_its_function_url_as_iam_only(): void
    {
        $config = str_replace('->concurrency(48)', "->concurrency(48)->domain('shop.example.com')->http('status', routes: ['/_status', '/p/*'], via: 'domain')", ProjectFixture::standardConfig());
        $project = new ProjectFixture($config);
        putenv('AWS_PROFILE=p');
        $status = new \Multiapi\Arco\Deploy\AppStatus('shop-production', 'Active', 'abc.on.aws', 'rev-1', http: [
            'status' => ['url' => 'https://abc.lambda-url.us-east-1.on.aws/', 'error' => null],
        ]);
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => new FakeDeployer(status: $status)));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('HTTP status https://shop.example.com/_status, https://shop.example.com/p/* (via domain; Function URL https://abc.lambda-url.us-east-1.on.aws/ is IAM-only) · /_status, /p/*', $display);

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true);
        self::assertSame('domain', $json['http']['status']['via']);
        self::assertSame(['https://shop.example.com/_status', 'https://shop.example.com/p/*'], $json['http']['status']['served']);
        self::assertSame('https://abc.lambda-url.us-east-1.on.aws/', $json['http']['status']['url']);
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_a_via_domain_http_function_shows_where_it_is_served_even_when_its_function_url_cannot_be_read(): void
    {
        $config = str_replace('->concurrency(48)', "->concurrency(48)->domain('shop.example.com')->http('status', routes: ['/_status'], via: 'domain')->http('other', routes: ['/o'], via: 'domain')", ProjectFixture::standardConfig());
        $project = new ProjectFixture($config);
        putenv('AWS_PROFILE=p');
        $status = new \Multiapi\Arco\Deploy\AppStatus('shop-production', 'Active', 'abc.on.aws', 'rev-1', http: [
            'status' => ['url' => null, 'error' => 'AccessDeniedException'],
            'other' => ['url' => null, 'error' => 'TooManyRequestsException'],
        ]);
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => new FakeDeployer(status: $status)));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('HTTP status https://shop.example.com/_status (via domain; Function URL unknown: permission denied, lambda:GetFunctionUrlConfig) · /_status', $display);
        self::assertStringContainsString('HTTP other https://shop.example.com/o (via domain; Function URL unknown: TooManyRequestsException) · /o', $display);
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_an_unreadable_http_url_is_unknown_with_a_permission_hint_and_an_error_key(): void
    {
        $config = str_replace('->concurrency(48)', "->concurrency(48)->http('reports', routes: ['/a'])->http('odd', routes: ['/b'])", ProjectFixture::standardConfig());
        $project = new ProjectFixture($config);
        putenv('AWS_PROFILE=p');
        $status = new \Multiapi\Arco\Deploy\AppStatus('shop-production', 'Active', 'abc.on.aws', 'rev-1', http: [
            'reports' => ['url' => null, 'error' => 'AccessDeniedException'],
            'odd' => ['url' => null, 'error' => 'TooManyRequestsException'],
        ]);
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => new FakeDeployer(status: $status)));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('HTTP reports unknown (permission denied: lambda:GetFunctionUrlConfig) · /a', $display);
        self::assertStringContainsString('HTTP odd unknown (TooManyRequestsException) · /b', $display);

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true);
        self::assertNull($json['http']['reports']['url']);
        self::assertSame('AccessDeniedException', $json['http']['reports']['error']);
        self::assertSame('TooManyRequestsException', $json['http']['odd']['error']);
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_resources_json_has_the_http_functions_of_info_json_without_reading_the_whole_status(): void
    {
        $config = str_replace('->concurrency(48)', "->concurrency(48)->http('reports', routes: ['/api/usage', '/hooks/*'], timeout: 60, memory: 512, maxInstances: 5)->http('late', routes: ['/late'])->http('locked', routes: ['/k'])", ProjectFixture::standardConfig());
        $project = new ProjectFixture($config);
        putenv('AWS_PROFILE=p');
        $deployer = new FakeDeployer();
        $deployer->tagged = self::tagged();
        $deployer->httpStatus = [
            'reports' => ['url' => 'https://abc.lambda-url.us-east-1.on.aws/', 'error' => null],
            'late' => ['url' => null, 'error' => null],
            'locked' => ['url' => null, 'error' => 'AccessDeniedException'],
        ];
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => $deployer));

        $tester->execute(['--env' => 'production', '--resources' => true, '--json' => true], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([
            'reports' => ['function' => 'shop-production-http-reports', 'url' => 'https://abc.lambda-url.us-east-1.on.aws/', 'routes' => ['/api/usage', '/hooks/*'], 'memory' => 512, 'timeout' => 60, 'maxInstances' => 5, 'via' => 'url', 'served' => []],
            'late' => ['function' => 'shop-production-http-late', 'url' => null, 'routes' => ['/late'], 'memory' => 1024, 'timeout' => 30, 'maxInstances' => null, 'via' => 'url', 'served' => []],
            'locked' => ['function' => 'shop-production-http-locked', 'url' => null, 'routes' => ['/k'], 'memory' => 1024, 'timeout' => 30, 'maxInstances' => null, 'via' => 'url', 'served' => [], 'error' => 'AccessDeniedException'],
        ], $json['http']);
        self::assertNotContains('describe', $deployer->calls);
        self::assertSame(['http reports', 'http late', 'http locked'], array_map(fn (array $i) => "{$i['kind']} {$i['name']}", array_values(array_filter($json['config'], fn (array $i) => $i['kind'] === 'http'))));

        // An unreadable lookup keeps the entries, with a null url.
        $deployer->httpStatusError = new \RuntimeException('boom');
        $tester->execute(['--env' => 'production', '--resources' => true, '--json' => true], ['interactive' => false]);
        $tester->assertCommandIsSuccessful();
        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([null, null, null], array_column($json['http'], 'url'));
        putenv('AWS_PROFILE');
        $project->restore();

        // Without any, an empty object, and no lookup.
        $project = new ProjectFixture(ProjectFixture::standardConfig());
        putenv('AWS_PROFILE=p');
        $deployer = new FakeDeployer();
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => $deployer));
        $tester->execute(['--env' => 'production', '--resources' => true, '--json' => true], ['interactive' => false]);
        self::assertStringContainsString('"http": {}', $tester->getDisplay());
        self::assertNotContains('httpStatus', $deployer->calls);
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_resources_lists_the_http_functions(): void
    {
        $project = new ProjectFixture(ProjectFixture::standardConfig());
        putenv('AWS_PROFILE=p');
        $deployer = new FakeDeployer();
        $http = ['type' => 'lambda:function', 'name' => 'shop-production-http-reports', 'arn' => 'arn:aws:lambda:us-east-1:111111111111:function:shop-production-http-reports', 'retained' => false, 'relations' => [], 'source' => null, 'options' => null];
        $deployer->tagged = [...self::tagged(), $http];
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => $deployer));

        $tester->execute(['--env' => 'production', '--resources' => true], ['interactive' => false]);
        self::assertMatchesRegularExpression('/lambda:function\s+shop-production-http-reports\s+deleted/', $tester->getDisplay());

        $tester->execute(['--env' => 'production', '--resources' => true, '--json' => true], ['interactive' => false]);
        self::assertContains($http, json_decode($tester->getDisplay(), true)['resources']);
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_queues_without_remote_status_have_no_url_or_version(): void
    {
        $project = new ProjectFixture(str_replace('->concurrency(48)', "->concurrency(48)->queue('emails')", ProjectFixture::standardConfig()));
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        self::assertSame(
            [['name' => 'emails', 'url' => null, 'existing' => false, 'dlq' => 'shop-production-emails-dlq', 'worker' => ['function' => 'shop-production-queue-emails', 'version' => null], 'route' => null]],
            json_decode($tester->getDisplay(), true)['queues'],
        );

        $project->restore();
        $project = new ProjectFixture(ProjectFixture::standardConfig());
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));
        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        self::assertSame([], json_decode($tester->getDisplay(), true)['queues']);
        $project->restore();
    }

    public function test_shows_storage_cache_and_failed_jobs_table(): void
    {
        $config = str_replace('->concurrency(48)', "->concurrency(48)->storage('uploads', public: ['public/'])->storage('legacy', existing: 'old-bucket')->cache()->failedJobsTable(existing: 'shared-failed')", ProjectFixture::standardConfig());
        $project = new ProjectFixture($config);
        putenv('AWS_PROFILE=p');
        $status = new \Multiapi\Arco\Deploy\AppStatus('shop-production', 'Active', 'abc.on.aws', 'rev-1', account: '111111111111');
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => new FakeDeployer(status: $status)));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('Storage uploads shop-production-uploads-111111111111 · default disk · public: public/', $display);
        self::assertStringContainsString('Storage legacy old-bucket (existing, not managed by Arco)', $display);
        self::assertStringContainsString('Cache table shop-production-cache', $display);
        self::assertStringContainsString('Failed jobs table shared-failed (existing, not managed by Arco)', $display);

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true);
        self::assertSame([
            ['name' => 'uploads', 'bucket' => 'shop-production-uploads-111111111111', 'url' => 'https://shop-production-uploads-111111111111.s3.us-east-1.amazonaws.com', 'existing' => false, 'default' => true, 'defaultOverridden' => false, 'public' => ['public/'], 'cdn' => null],
            ['name' => 'legacy', 'bucket' => 'old-bucket', 'url' => 'https://old-bucket.s3.us-east-1.amazonaws.com', 'existing' => true, 'default' => false, 'defaultOverridden' => false, 'public' => [], 'cdn' => null],
        ], $json['storage']);
        self::assertSame(['table' => 'shop-production-cache', 'existing' => false], $json['cache']);
        self::assertSame(['table' => 'shared-failed', 'existing' => true], $json['failedJobsTable']);
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_storage_cdn_shows_in_text_and_json(): void
    {
        $config = str_replace('->concurrency(48)', "->concurrency(48)->domain('a.example')->storage('files', cdn: '/files')->storage('plain')", ProjectFixture::standardConfig());
        $project = new ProjectFixture($config);
        putenv('AWS_PROFILE=p');
        $status = new \Multiapi\Arco\Deploy\AppStatus('shop-production', 'Active', 'abc.on.aws', 'rev-1', account: '111111111111');
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => new FakeDeployer(status: $status)));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        self::assertStringContainsString('cdn: https://a.example/files (signed URLs)', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        $raw = $tester->getDisplay();
        $json = json_decode($raw, true);
        self::assertSame(['path' => '/files', 'url' => 'https://a.example/files'], $json['storage'][0]['cdn']);
        self::assertArrayHasKey('cdn', $json['storage'][1]);
        self::assertNull($json['storage'][1]['cdn']);
        self::assertStringNotContainsString('cdn-key', $raw);
        self::assertStringNotContainsString('PRIVATE KEY', $raw);
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_storage_default_overridden_by_variables(): void
    {
        $config = str_replace('->concurrency(48)', "->concurrency(48)->storage('uploads')->variables(['AWS_BUCKET' => 'other'])", ProjectFixture::standardConfig());
        $project = new ProjectFixture($config);
        putenv('AWS_PROFILE=p');
        $status = new \Multiapi\Arco\Deploy\AppStatus('shop-production', 'Active', 'abc.on.aws', 'rev-1', account: '111111111111');
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => new FakeDeployer(status: $status)));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        self::assertStringContainsString('default disk (overridden by variables(): AWS_BUCKET)', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true);
        self::assertTrue($json['storage'][0]['default']);
        self::assertTrue($json['storage'][0]['defaultOverridden']);
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_storage_without_remote_status_has_no_generated_bucket_and_no_tables_are_null(): void
    {
        $project = new ProjectFixture(str_replace('->concurrency(48)', "->concurrency(48)->storage('uploads')", ProjectFixture::standardConfig()));
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true);
        self::assertSame([['name' => 'uploads', 'bucket' => null, 'url' => null, 'existing' => false, 'default' => true, 'defaultOverridden' => false, 'public' => [], 'cdn' => null]], $json['storage']);
        self::assertNull($json['cache']);
        self::assertNull($json['failedJobsTable']);
        $project->restore();
    }

    /** @return list<array{type: string, name: string, arn: string, retained: bool, relations: list<array{type: string, target: string}>, source: ?string, options: ?array<string, mixed>}> */
    private static function tagged(): array
    {
        return [
            ['type' => 'lambda:function', 'name' => 'shop-production-console', 'arn' => 'arn:aws:lambda:us-east-1:111111111111:function:shop-production-console', 'retained' => false, 'relations' => [], 'source' => null, 'options' => null],
            ['type' => 'sqs', 'name' => 'shop-production-emails', 'arn' => 'arn:aws:sqs:us-east-1:111111111111:shop-production-emails', 'retained' => true, 'relations' => [], 'source' => null, 'options' => null],
        ];
    }

    public function test_resources_lists_the_tagged_resources_of_the_environment(): void
    {
        $project = new ProjectFixture(ProjectFixture::standardConfig());
        putenv('AWS_PROFILE=p');
        $deployer = new FakeDeployer();
        $deployer->tagged = self::tagged();
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => $deployer));

        $tester->execute(['--env' => 'production', '--resources' => true], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();
        self::assertMatchesRegularExpression('/lambda:function\s+shop-production-console\s+deleted/', $display);
        self::assertMatchesRegularExpression('/sqs\s+shop-production-emails\s+kept/', $display);
        self::assertStringContainsString('arco-shop-production', $display, 'names the Resource Group');
        self::assertStringNotContainsString('concurrency', $display, 'only the resources');
        self::assertNotContains('describe', $deployer->calls);

        $tester->execute(['--env' => 'production', '--resources' => true, '--json' => true], ['interactive' => false]);
        $tester->assertCommandIsSuccessful();
        self::assertSame([
            'schema' => 1,
            'app' => 'shop',
            'environment' => 'production',
            'group' => 'arco-shop-production',
            'resources' => self::tagged(),
            'variables' => self::variables(),
            'config' => self::configItems(),
            'schedules' => [],
            'scheduler' => null,
            'http' => [],
            'web' => ['mode' => 'function', 'function' => 'shop-production', 'url' => null, 'memory' => null, 'timeout' => 60, 'warm' => null, 'requestsPerProcess' => null],
        ], json_decode($tester->getDisplay(), true));
        putenv('AWS_PROFILE');
        $project->restore();
    }

    /** @return list<array{name: string, source: string}> the standard config's variables, names only */
    private static function variables(): array
    {
        return [['name' => 'API_TOKEN', 'source' => 'arco.php'], ['name' => 'APP_ENV', 'source' => 'arco.php'], ['name' => 'APP_KEY', 'source' => 'arco.php']];
    }

    /** @return list<array<string, mixed>> the standard config declares no queue, storage, table, domain, ... */
    private static function configItems(): array
    {
        return [];
    }

    public function test_resources_json_has_variables_and_config(): void
    {
        $project = new ProjectFixture(ProjectFixture::standardConfig());
        putenv('AWS_PROFILE=p');
        $deployer = new FakeDeployer();
        $deployer->tagged = self::tagged();
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => $deployer));

        $tester->execute(['--env' => 'production', '--resources' => true, '--json' => true], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        $json = json_decode($tester->getDisplay(), true);
        self::assertIsArray($json);
        self::assertSame(['schema', 'app', 'environment', 'group', 'resources', 'variables', 'config', 'schedules', 'scheduler', 'http', 'web'], array_keys($json), 'schedules appended (0.20.3), then scheduler (0.20.5), then http (0.28), then web');
        self::assertIsArray($json['variables']);
        self::assertNotSame([], $json['variables'], 'the standard config declares variables');
        foreach ($json['variables'] as $variable) {
            self::assertIsArray($variable);
            self::assertSame(['name', 'source'], array_keys($variable));
        }
        foreach (['plain-token', 'arco-ssm:', 'app-key'] as $value) {
            self::assertStringNotContainsString($value, $tester->getDisplay(), 'never a value');
        }
        self::assertSame([], $json['config']);

        $deployer->taggedError = new \Aws\Exception\AwsException('denied', new \Aws\Command('GetResources'), ['code' => 'AccessDeniedException', 'message' => 'denied']);
        $tester->execute(['--env' => 'production', '--resources' => true, '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true);
        self::assertIsArray($json);
        self::assertSame(['schema', 'app', 'environment', 'group', 'resources', 'variables', 'config', 'schedules', 'scheduler', 'http', 'web', 'error'], array_keys($json), 'error stays last');
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_resources_that_cannot_be_listed_fail_with_the_reason(): void
    {
        $project = new ProjectFixture(ProjectFixture::standardConfig());
        putenv('AWS_PROFILE=p');
        $deployer = new FakeDeployer();
        $deployer->taggedError = new \Aws\Exception\AwsException('denied', new \Aws\Command('GetResources'), ['code' => 'AccessDeniedException', 'message' => 'not authorized to perform: tag:GetResources']);
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => $deployer));

        $tester->execute(['--env' => 'production', '--resources' => true], ['interactive' => false]);
        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('tag:GetResources', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));

        $tester->execute(['--env' => 'production', '--resources' => true, '--json' => true], ['interactive' => false]);
        self::assertSame(1, $tester->getStatusCode());
        $json = json_decode($tester->getDisplay(), true);
        self::assertSame(1, $json['schema']);
        self::assertSame([], $json['resources']);
        self::assertStringContainsString('tag:GetResources', $json['error']);
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_resources_without_a_profile_say_how_to_choose_one(): void
    {
        $project = new ProjectFixture(ProjectFixture::standardConfig());
        putenv('AWS_PROFILE');
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));

        $tester->execute(['--env' => 'production', '--resources' => true], ['interactive' => false]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('AWS_PROFILE', $tester->getDisplay());
        $project->restore();
    }

    public function test_json_gains_schema_1_and_keeps_every_existing_key(): void
    {
        $project = new ProjectFixture(ProjectFixture::standardConfig());
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);

        $json = json_decode($tester->getDisplay(), true);
        self::assertSame(1, $json['schema']);
        self::assertSame('schema', array_key_first($json), 'first key, as in info --resources');
        unset($json['schema']);
        self::assertSame(
            ['function', 'url', 'revision', 'domains', 'distribution', 'console', 'queues', 'storage', 'cache', 'failedJobsTable', 'deployCommands', 'settings', 'dns', 'tables', 'permissions_boundary', 'endpoint_auth', 'vpc', 'runtime', 'schedules', 'http', 'web', 'managedRuntime'],
            array_keys($json),
        );
        $project->restore();
    }

    public function test_profile_flag_is_used_and_runs_the_account_guard(): void
    {
        $config = str_replace("->timeout(60)", "->timeout(60)->account('999999999999')", ProjectFixture::standardConfig());
        $project = new ProjectFixture($config);
        $profiles = [];
        $mocks = new \Multiapi\Arco\Tests\Unit\Deploy\AwsMocks();
        $mocks->handler->append(new \Aws\Result(['Account' => '111111111111']));
        $deployer = new FakeDeployer();
        $tester = $project->tester(new InfoCommand(
            awsFactory: function (?string $profile, string $region) use ($mocks, &$profiles) {
                $profiles[] = $profile;
                return $mocks->clients($region);
            },
            deployerFactory: fn () => $deployer,
        ));

        $tester->execute(['--env' => 'production', '--profile' => 'acme-prod'], ['interactive' => false]);

        self::assertSame(['acme-prod'], $profiles);
        self::assertSame(['GetCallerIdentity'], $mocks->calls);
        self::assertNotContains('describe', $deployer->calls, 'the wrong account is never read');
        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('locked to account 999999999999', preg_replace('/\s+/', ' ', $tester->getDisplay()));

        $mocks->handler->append(new \Aws\Result(['Account' => '111111111111']));
        $tester->execute(['--env' => 'production', '-p' => 'acme-prod', '--json' => true], ['interactive' => false]);
        self::assertSame(1, json_decode($tester->getDisplay(), true)['schema']);
        self::assertStringContainsString('locked to account', json_decode($tester->getDisplay(), true)['error']);
        $project->restore();
    }

    public function test_profile_flag_on_the_right_account_describes_the_environment(): void
    {
        $config = str_replace("->timeout(60)", "->timeout(60)->account('111111111111')", ProjectFixture::standardConfig());
        $project = new ProjectFixture($config);
        $mocks = new \Multiapi\Arco\Tests\Unit\Deploy\AwsMocks();
        $mocks->handler->append(new \Aws\Result(['Account' => '111111111111']));
        $deployer = new FakeDeployer();
        $tester = $project->tester(new InfoCommand(awsFactory: fn (?string $p, string $r) => $mocks->clients($r), deployerFactory: fn () => $deployer));

        $tester->execute(['--env' => 'production', '--profile' => 'p'], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        self::assertContains('describe', $deployer->calls);
        $project->restore();
    }

    public function test_json_config_errors_print_schema_and_error_with_exit_1(): void
    {
        foreach ([[], ['--resources' => true]] as $extra) {
            // An environment arco.php does not define: a config error, before any AWS call.
            $project = new ProjectFixture(ProjectFixture::standardConfig());
            $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));

            $tester->execute(['--env' => 'nowhere', '--json' => true, ...$extra], ['interactive' => false]);

            self::assertSame(1, $tester->getStatusCode());
            $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['schema', 'error'], array_keys($json));
            self::assertSame(1, $json['schema']);
            self::assertStringContainsString('nowhere', $json['error']);
            $project->restore();
        }
    }

    public function test_with_a_domain_the_effective_endpoint_auth_is_shown(): void
    {
        $project = new ProjectFixture(str_replace("->timeout(60)", "->timeout(60)->domain('arco.acmeapp.io')->dns(false)", ProjectFixture::standardConfig()));
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        $tester->assertCommandIsSuccessful();
        self::assertMatchesRegularExpression('/auth\s+public \(endpoint IamAuth: only CloudFront may invoke it\)/', $tester->getDisplay());

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true);
        self::assertSame('IamAuth', $json['endpoint_auth']);
        self::assertSame('public', $json['settings']['auth'], 'the auth setting keeps its value');

        $tester->execute(['--env' => 'staging', '--json' => true], ['interactive' => false]);
        self::assertSame('ApplicationManaged', json_decode($tester->getDisplay(), true)['endpoint_auth']);
        $tester->execute(['--env' => 'staging'], ['interactive' => false]);
        self::assertStringNotContainsString('only CloudFront', $tester->getDisplay());
        $project->restore();
    }

    public function test_shows_the_permissions_boundary_with_its_source(): void
    {
        $app = 'arn:aws:iam::123456789012:policy/app-boundary';
        $config = str_replace(
            ["->concurrency(48)", "->timeout(60)"],
            ["->concurrency(48)->permissionsBoundary('$app')", "->timeout(60)->permissionsBoundary('arn:aws:iam::aws:policy/PowerUserAccess')"],
            ProjectFixture::standardConfig(),
        );
        $project = new ProjectFixture($config);
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));

        $tester->execute(['--env' => 'staging'], ['interactive' => false]);
        $tester->assertCommandIsSuccessful();
        self::assertMatchesRegularExpression('/permissionsBoundary\s+arn:aws:iam::123456789012:policy\/app-boundary\s+app *\n/', $tester->getDisplay());

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        self::assertMatchesRegularExpression('/permissionsBoundary\s+arn:aws:iam::aws:policy\/PowerUserAccess\s+environment *\n/', $tester->getDisplay());

        putenv('ARCO_PERMISSIONS_BOUNDARY=arn:aws:iam::123456789012:policy/ci');
        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        self::assertMatchesRegularExpression('/permissionsBoundary\s+arn:aws:iam::123456789012:policy\/ci\s+ARCO_PERMISSIONS_BOUNDARY *\n/', $tester->getDisplay());

        $tester->execute(['--env' => 'production', '--permissions-boundary' => 'arn:aws:iam::123456789012:policy/flag'], ['interactive' => false]);
        self::assertMatchesRegularExpression('/permissionsBoundary\s+arn:aws:iam::123456789012:policy\/flag\s+--permissions-boundary *\n/', $tester->getDisplay());

        $tester->execute(['--env' => 'production', '--json' => true, '--permissions-boundary' => 'arn:aws:iam::123456789012:policy/flag'], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('arn:aws:iam::123456789012:policy/flag', $json['permissions_boundary']);
        self::assertSame(['permissions_boundary', 'endpoint_auth', 'vpc', 'runtime', 'schedules', 'http', 'web', 'managedRuntime'], array_slice(array_keys($json), -8), 'appended after tables, then endpoint_auth (0.11.4), vpc (0.12), runtime and schedules (process runtime)');
        self::assertArrayNotHasKey('permissionsBoundary', $json['settings'], 'the top-level key carries it; settings keep their keys');
        $project->restore();
    }

    public function test_shows_the_vpc_in_text_and_json(): void
    {
        $config = str_replace("->concurrency(48)", "->concurrency(48)->vpc(subnets: ['subnet-a1', 'subnet-b2'], securityGroups: ['sg-c3'])", ProjectFixture::standardConfig());
        $project = new ProjectFixture($config);
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));

        $tester->execute(['--env' => 'staging'], ['interactive' => false]);
        $tester->assertCommandIsSuccessful();
        self::assertMatchesRegularExpression('/VPC\s+subnets subnet-a1, subnet-b2; security groups sg-c3\s+app *\n/', $tester->getDisplay());

        $tester->execute(['--env' => 'staging', '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['subnets' => ['subnet-a1', 'subnet-b2'], 'security_groups' => ['sg-c3'], 'endpoints' => []], $json['vpc']);
        self::assertArrayNotHasKey('vpc', $json['settings']);
        $project->restore();
    }

    public function test_shows_the_deployed_network_connector(): void
    {
        $config = str_replace("->concurrency(48)", "->concurrency(48)->vpc(subnets: ['subnet-a1'], securityGroups: ['sg-c3'])", ProjectFixture::standardConfig());
        $project = new ProjectFixture($config);
        putenv('AWS_PROFILE=p');
        $status = new \Multiapi\Arco\Deploy\AppStatus('shop-staging', 'Active', 'abc.on.aws', 'rev-1', vpc: ['connector' => 'nc-0abc', 'version' => 3, 'state' => 'ACTIVE']);
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => new FakeDeployer(status: $status)));

        $tester->execute(['--env' => 'staging'], ['interactive' => false]);
        self::assertMatchesRegularExpression('/VPC\s+subnets subnet-a1; security groups sg-c3; connector nc-0abc v3 ACTIVE\s+app *\n/', $tester->getDisplay());

        $tester->execute(['--env' => 'staging', '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['subnets' => ['subnet-a1'], 'security_groups' => ['sg-c3'], 'connector' => 'nc-0abc', 'version' => 3, 'state' => 'ACTIVE', 'endpoints' => []], $json['vpc']);
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_shows_the_gateway_endpoints(): void
    {
        $config = str_replace("->concurrency(48)", "->concurrency(48)->vpc(subnets: ['subnet-a1'], securityGroups: ['sg-c3'], endpoints: ['s3' => 'vpce-0a1b2c3d', 'dynamodb'])", ProjectFixture::standardConfig());
        $project = new ProjectFixture($config);
        putenv('AWS_PROFILE=p');
        $endpoints = [
            ['service' => 's3', 'id' => 'vpce-0a1b2c3d', 'arco' => false, 'environments' => null, 'route_tables' => ['rtb-a', 'rtb-b'], 'missing_route_tables' => ['rtb-b']],
            ['service' => 'dynamodb', 'id' => 'vpce-a1', 'arco' => true, 'environments' => 2, 'route_tables' => ['rtb-a'], 'missing_route_tables' => []],
        ];
        $status = new \Multiapi\Arco\Deploy\AppStatus('shop-staging', 'Active', 'abc.on.aws', 'rev-1', vpc: ['connector' => 'nc-0abc', 'version' => 3, 'state' => 'ACTIVE'], endpoints: $endpoints);
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => new FakeDeployer(status: $status)));

        $tester->execute(['--env' => 'staging'], ['interactive' => false]);
        self::assertMatchesRegularExpression('/VPC endpoints\s+s3 vpce-0a1b2c3d \(yours\) missing rtb-b · dynamodb vpce-a1 \(Arco, 2 environments\)\s+app *\n/', $tester->getDisplay());

        $tester->execute(['--env' => 'staging', '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($endpoints, $json['vpc']['endpoints']);
        self::assertSame('endpoints', array_key_last($json['vpc']), 'appended after the connector keys');

        $unreadable = new \Multiapi\Arco\Deploy\AppStatus('shop-staging', 'Active', 'abc.on.aws', 'rev-1', vpc: ['connector' => 'nc-0abc', 'version' => 3, 'state' => 'ACTIVE']);
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => new FakeDeployer(status: $unreadable)));
        $tester->execute(['--env' => 'staging', '--json' => true], ['interactive' => false]);
        self::assertNull(json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['vpc']['endpoints']);
        $tester->execute(['--env' => 'staging'], ['interactive' => false]);
        $tester->assertCommandIsSuccessful();
        self::assertStringNotContainsString('VPC endpoints', $tester->getDisplay());
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_the_gateway_endpoints_are_empty_without_any_in_vpc(): void
    {
        $config = str_replace("->concurrency(48)", "->concurrency(48)->vpc(subnets: ['subnet-a1'], securityGroups: ['sg-c3'])", ProjectFixture::standardConfig());
        $project = new ProjectFixture($config);
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));
        $tester->execute(['--env' => 'staging', '--json' => true], ['interactive' => false]);
        self::assertSame([], json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['vpc']['endpoints']);
        $project->restore();
    }

    public function test_without_vpc_the_json_key_is_null_and_the_row_is_a_dash(): void
    {
        $project = new ProjectFixture(ProjectFixture::standardConfig());
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        self::assertMatchesRegularExpression('/VPC\s+-\s+default *\n/', $tester->getDisplay());
        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('vpc', $json);
        self::assertNull($json['vpc']);
        $project->restore();
    }

    public function test_without_a_boundary_the_row_is_default_and_the_json_key_is_null(): void
    {
        $project = new ProjectFixture(ProjectFixture::standardConfig());
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        self::assertMatchesRegularExpression('/permissionsBoundary\s+-\s+default *\n/', $tester->getDisplay());

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('permissions_boundary', $json);
        self::assertNull($json['permissions_boundary']);
        $project->restore();
    }

    public function test_the_json_error_key_stays_after_the_permissions_boundary(): void
    {
        $config = str_replace("->timeout(60)", "->timeout(60)->account('999999999999')", ProjectFixture::standardConfig());
        $project = new ProjectFixture($config);
        $mocks = new \Multiapi\Arco\Tests\Unit\Deploy\AwsMocks();
        $mocks->handler->append(new \Aws\Result(['Account' => '111111111111']));
        $tester = $project->tester(new InfoCommand(awsFactory: fn (?string $p, string $r) => $mocks->clients($r), deployerFactory: fn () => new FakeDeployer()));

        $tester->execute(['--env' => 'production', '--profile' => 'p', '--json' => true], ['interactive' => false]);

        $keys = array_keys(json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(['tables', 'permissions_boundary', 'endpoint_auth', 'vpc', 'runtime', 'schedules', 'http', 'web', 'managedRuntime', 'error'], array_slice($keys, -10));
        $project->restore();
    }

    public function test_an_invalid_or_conflicting_boundary_fails_info_like_deploy(): void
    {
        $config = str_replace("->timeout(60)", "->timeout(60)->role('arn:aws:iam::123456789012:role/mine')", ProjectFixture::standardConfig());
        $project = new ProjectFixture($config);
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));

        $tester->execute(['--env' => 'staging', '--permissions-boundary' => 'arn:aws:iam::123456789012:role/x'], ['interactive' => false]);
        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('--permissions-boundary', $tester->getDisplay());

        putenv('ARCO_PERMISSIONS_BOUNDARY=arn:aws:iam::123456789012:policy/ci');
        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('role()', $tester->getDisplay());
        $project->restore();
    }

    public function test_json_of_a_php_app_keeps_its_keys_and_appends_runtime_and_schedules(): void
    {
        $project = new ProjectFixture(str_replace('->concurrency(48)', "->concurrency(48)->queue('emails')", ProjectFixture::standardConfig()));
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);

        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([
            'schema', 'function', 'url', 'revision', 'domains', 'distribution', 'console', 'queues', 'storage', 'cache',
            'failedJobsTable', 'deployCommands', 'settings', 'dns', 'tables', 'permissions_boundary', 'endpoint_auth', 'vpc',
            'runtime', 'schedules', 'http', 'web', 'managedRuntime',
        ], array_keys($json));
        self::assertSame(['name', 'url', 'existing', 'dlq', 'worker', 'route'], array_keys($json['queues'][0]));
        self::assertNull($json['queues'][0]['route']);
        self::assertSame(['kind' => 'php'], $json['runtime']);
        self::assertSame([], $json['schedules']);
        $project->restore();
    }

    /** A process project (arco.json): a queue and an hourly schedule, deployed with that schedule paused. */
    private static function processProject(): ProjectFixture
    {
        $project = new ProjectFixture();
        file_put_contents($project->dir . '/arco.json', (string) json_encode([
            'name' => 'shop',
            'region' => 'us-east-1',
            'runtime' => ['kind' => 'process', 'language' => 'go'],
            'queues' => ['emails' => new \stdClass()],
            'schedules' => ['cleanup' => ['every' => '1h'], 'report' => ['every' => '30 2 * * 1-5', 'route' => '/jobs/report', 'timeout' => 300]],
        ]));
        return $project;
    }

    public function test_json_of_a_process_app_shows_the_runtime_schedules_and_queue_routes(): void
    {
        $project = self::processProject();
        putenv('AWS_PROFILE=p');
        $status = new \Multiapi\Arco\Deploy\AppStatus('shop-production', 'Active', 'abc.on.aws', 'rev-1', schedules: ['cleanup' => true]);
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => new FakeDeployer(status: $status)));

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);

        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['kind' => 'process', 'language' => 'go', 'command' => ['bin/app'], 'healthPath' => '/'], $json['runtime']);
        self::assertSame('/_arco/queues/emails', $json['queues'][0]['route']);
        self::assertSame([
            [
                'name' => 'cleanup',
                'every' => '1h',
                'expression' => 'cron(0 * * * ? *)',
                'route' => '/_arco/schedule/cleanup',
                'timeout' => 60,
                'rule' => 'arco-shop-production-cleanup-41a1d7d9-scheduler',
                'paused' => true,
            ],
            [
                'name' => 'report',
                'every' => '30 2 * * 1-5',
                'expression' => 'cron(30 2 ? * 2-6 *)',
                'route' => '/jobs/report',
                'timeout' => 300,
                'rule' => 'arco-shop-production-report-21336c15-scheduler',
                'paused' => null,
            ],
        ], $json['schedules']);
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_resources_json_of_a_process_app_has_the_schedules_with_their_paused_state(): void
    {
        $project = self::processProject();
        putenv('AWS_PROFILE=p');
        $deployer = new FakeDeployer();
        $deployer->schedulePauses = ['cleanup' => true, 'report' => false];
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => $deployer));

        $tester->execute(['--env' => 'production', '--resources' => true, '--json' => true], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['cleanup' => true, 'report' => false], array_column($json['schedules'], 'paused', 'name'));
        self::assertSame('/jobs/report', $json['schedules'][1]['route']);
        self::assertNotContains('describe', $deployer->calls, 'only the schedule rules, not the whole status');

        // Unreadable rules: the resources still show, paused is unknown.
        $deployer->schedulePausesError = new \RuntimeException('AccessDenied');
        $tester->execute(['--env' => 'production', '--resources' => true, '--json' => true], ['interactive' => false]);
        $tester->assertCommandIsSuccessful();
        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['cleanup' => null, 'report' => null], array_column($json['schedules'], 'paused', 'name'));
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_resources_json_of_a_php_app_does_not_read_schedule_rules(): void
    {
        $project = new ProjectFixture(ProjectFixture::standardConfig());
        putenv('AWS_PROFILE=p');
        $deployer = new FakeDeployer();
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => $deployer));

        $tester->execute(['--env' => 'production', '--resources' => true, '--json' => true], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        self::assertSame([], json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['schedules']);
        self::assertNotContains('schedulePauses', $deployer->calls);
        putenv('AWS_PROFILE');
        $project->restore();
    }

    /** @return array<string, mixed> `info --resources --json` of the standard config with scheduler(5) */
    private static function resourcesJsonWithScheduler(FakeDeployer $deployer): array
    {
        $project = new ProjectFixture(str_replace("->timeout(60)", "->timeout(60)->scheduler(5)", ProjectFixture::standardConfig()));
        putenv('AWS_PROFILE=p');
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => $deployer));
        $tester->execute(['--env' => 'production', '--resources' => true, '--json' => true], ['interactive' => false]);
        putenv('AWS_PROFILE');
        $project->restore();
        $tester->assertCommandIsSuccessful();
        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        return $json;
    }

    public function test_resources_json_has_the_scheduler_enabled(): void
    {
        $deployer = new FakeDeployer();
        $deployer->schedulerPaused = false;

        $json = self::resourcesJsonWithScheduler($deployer);

        self::assertSame(['every' => 5, 'paused' => false], $json['scheduler']);
        self::assertSame(['scheduler', 'http', 'web'], array_slice(array_keys($json), -3), 'appended (0.20.5), then http (0.28), then web');
        self::assertNotContains('describe', $deployer->calls, 'only the scheduler rule, not the whole status');
    }

    public function test_resources_json_has_the_scheduler_paused(): void
    {
        $deployer = new FakeDeployer();
        $deployer->schedulerPaused = true;

        self::assertSame(['every' => 5, 'paused' => true], self::resourcesJsonWithScheduler($deployer)['scheduler']);
    }

    public function test_resources_json_has_an_unknown_scheduler_state_when_the_rule_is_missing_or_unreadable(): void
    {
        $missing = new FakeDeployer();
        self::assertSame(['every' => 5, 'paused' => null], self::resourcesJsonWithScheduler($missing)['scheduler'], 'no rule yet');

        $denied = new FakeDeployer();
        $denied->tagged = self::tagged();
        $denied->schedulerPausedError = new \Aws\Exception\AwsException('denied', new \Aws\Command('DescribeRule'), ['code' => 'AccessDeniedException', 'message' => 'denied']);
        $json = self::resourcesJsonWithScheduler($denied);
        self::assertSame(['every' => 5, 'paused' => null], $json['scheduler']);
        self::assertSame(self::tagged(), $json['resources'], 'the resources still show');
        self::assertArrayNotHasKey('error', $json);
    }

    public function test_resources_json_without_a_profile_has_an_unknown_scheduler_state(): void
    {
        $project = new ProjectFixture(str_replace("->timeout(60)", "->timeout(60)->scheduler(5)", ProjectFixture::standardConfig()));
        putenv('AWS_PROFILE');
        $deployer = new FakeDeployer();
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => $deployer));

        $tester->execute(['--env' => 'production', '--resources' => true, '--json' => true], ['interactive' => false]);

        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['every' => 5, 'paused' => null], $json['scheduler']);
        self::assertSame(['scheduler', 'http', 'web', 'error'], array_slice(array_keys($json), -4));
        $project->restore();
    }

    public function test_resources_json_without_a_scheduler_has_scheduler_null_and_reads_no_rule(): void
    {
        $project = new ProjectFixture(ProjectFixture::standardConfig());
        putenv('AWS_PROFILE=p');
        $deployer = new FakeDeployer();
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => $deployer));

        $tester->execute(['--env' => 'production', '--resources' => true, '--json' => true], ['interactive' => false]);

        self::assertNull(json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['scheduler']);
        self::assertNotContains('schedulerPaused', $deployer->calls);

        // A process app has its schedules instead.
        $process = self::processProject();
        $tester = $process->tester(new InfoCommand(deployerFactory: fn () => $deployer));
        $tester->execute(['--env' => 'production', '--resources' => true, '--json' => true], ['interactive' => false]);
        self::assertNull(json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['scheduler']);
        self::assertNotContains('schedulerPaused', $deployer->calls);
        putenv('AWS_PROFILE');
        $process->restore();
        $project->restore();
    }

    public function test_the_table_of_a_process_app_shows_the_runtime_schedules_and_queue_routes(): void
    {
        $project = self::processProject();
        putenv('AWS_PROFILE=p');
        $status = new \Multiapi\Arco\Deploy\AppStatus('shop-production', 'Active', 'abc.on.aws', 'rev-1', schedules: ['cleanup' => true, 'report' => false]);
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => new FakeDeployer(status: $status)));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();
        self::assertStringContainsString('Runtime: process (go, bin/app)', $display);
        self::assertStringContainsString('Schedules', $display);
        self::assertMatchesRegularExpression('#cleanup\s+1h\s+cron\(0 \* \* \* \? \*\)\s+/_arco/schedule/cleanup\s+60\s+paused#', $display);
        self::assertMatchesRegularExpression('#report\s+30 2 \* \* 1-5\s+cron\(30 2 \? \* 2-6 \*\)\s+/jobs/report\s+300\s+active#', $display);
        self::assertMatchesRegularExpression('#emails\s+/_arco/queues/emails#', $display);
        foreach (['runtime.build', 'runtime.binary', 'runtime.workers', 'runtime.maxThreads', 'runtime.threads', 'runtime.mode', 'scheduler', 'consoleTimeout', 'deployCommands'] as $phpOnly) {
            self::assertDoesNotMatchRegularExpression('/^\s*' . preg_quote($phpOnly, '/') . '\s/m', $display, "$phpOnly is PHP only");
        }
        self::assertMatchesRegularExpression('/^\s*concurrency\s/m', $display, 'the shared settings stay');

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        $settings = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR)['settings'];
        foreach (['runtime.build', 'runtime.binary', 'runtime.workers', 'runtime.maxThreads', 'runtime.threads', 'runtime.mode', 'scheduler', 'schedulerPaused', 'consoleTimeout', 'deployCommands'] as $key) {
            self::assertArrayHasKey($key, $settings, "--json settings keep $key");
        }
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_the_table_of_a_php_app_names_the_php_runtime_and_has_no_schedules_block(): void
    {
        $project = new ProjectFixture(ProjectFixture::standardConfig());
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));

        $tester->execute(['--env' => 'production'], ['interactive' => false]);

        self::assertStringContainsString('Runtime: php', $tester->getDisplay());
        self::assertStringNotContainsString('Schedules', $tester->getDisplay());
        $project->restore();
    }

    private static function eventConfig(): string
    {
        return str_replace(['->concurrency(48)', '->timeout(60)'], ["->concurrency(48)->console()->web('event', memory: 2048, warm: 10, requestsPerProcess: 50)", '->timeout(20)'], ProjectFixture::standardConfig());
    }

    public function test_json_web_event(): void
    {
        $project = new ProjectFixture(self::eventConfig());
        putenv('AWS_PROFILE=p');
        $status = new \Multiapi\Arco\Deploy\AppStatus('shop-production-web', 'Active', 'a1b2c3.execute-api.us-east-1.amazonaws.com', '7');
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => new FakeDeployer(status: $status)));

        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([
            'mode' => 'event', 'function' => 'shop-production-web', 'url' => 'https://a1b2c3.execute-api.us-east-1.amazonaws.com',
            'memory' => 2048, 'timeout' => 20, 'warm' => 10, 'requestsPerProcess' => 50,
        ], $json['web']);
        self::assertSame('NONE', $json['endpoint_auth'], 'API Gateway invokes the function; no Function URL auth');
        self::assertSame('shop-production', $json['function'], 'existing keys keep their meaning');
        self::assertSame('https://a1b2c3.execute-api.us-east-1.amazonaws.com', $json['url']);
        self::assertSame('7', $json['revision']);
        $keys = array_keys($json);
        self::assertSame(['http', 'web', 'managedRuntime'], array_slice($keys, -3), 'web follows http');

        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('shop-production-web behind the HTTP API https://a1b2c3.execute-api.us-east-1.amazonaws.com, warm-up every 10 min', $display);
        putenv('AWS_PROFILE');
        $project->restore();

        // warm(false) reads as off, false in JSON.
        $project = new ProjectFixture(str_replace('warm: 10', 'warm: false', self::eventConfig()));
        putenv('AWS_PROFILE=p');
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => new FakeDeployer(status: $status)));
        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        self::assertFalse(json_decode($tester->getDisplay(), true)['web']['warm']);
        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        self::assertStringContainsString('warm-up off', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_json_web_function_mode(): void
    {
        $project = new ProjectFixture(ProjectFixture::standardConfig());
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => throw new \LogicException('no AWS expected')));
        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        $json = json_decode($tester->getDisplay(), true);
        self::assertSame(['mode' => 'function', 'function' => 'shop-production', 'url' => null, 'memory' => null, 'timeout' => 60, 'warm' => null, 'requestsPerProcess' => null], $json['web']);
        self::assertSame('ApplicationManaged', $json['endpoint_auth']);
        $project->restore();

        $project = new ProjectFixture(ProjectFixture::standardConfig());
        putenv('AWS_PROFILE=p');
        $status = new \Multiapi\Arco\Deploy\AppStatus('shop-production', 'Active', 'abc.on.aws', 'rev-1');
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => new FakeDeployer(status: $status)));
        $tester->execute(['--env' => 'production', '--json' => true], ['interactive' => false]);
        self::assertSame('https://abc.on.aws', json_decode($tester->getDisplay(), true)['web']['url']);
        $tester->execute(['--env' => 'production'], ['interactive' => false]);
        self::assertStringNotContainsString('warm-up', $tester->getDisplay(), 'function mode: no event row');
        putenv('AWS_PROFILE');
        $project->restore();
    }

    public function test_resources_json_web(): void
    {
        $project = new ProjectFixture(self::eventConfig());
        putenv('AWS_PROFILE=p');
        $deployer = new FakeDeployer();
        $deployer->webUrl = 'https://a1b2c3.execute-api.us-east-1.amazonaws.com';
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => $deployer));

        $tester->execute(['--env' => 'production', '--resources' => true, '--json' => true], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        $json = json_decode($tester->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([
            'mode' => 'event', 'function' => 'shop-production-web', 'url' => 'https://a1b2c3.execute-api.us-east-1.amazonaws.com',
            'memory' => 2048, 'timeout' => 20, 'warm' => 10, 'requestsPerProcess' => 50,
        ], $json['web']);
        self::assertSame(['http', 'web'], array_slice(array_keys($json), -2));
        self::assertNotContains('describe', $deployer->calls);
        self::assertContains('webUrl', $deployer->calls);

        // Unreadable: the entry stays, with a null url.
        $deployer->webUrlError = new \RuntimeException('boom');
        $tester->execute(['--env' => 'production', '--resources' => true, '--json' => true], ['interactive' => false]);
        $tester->assertCommandIsSuccessful();
        self::assertNull(json_decode($tester->getDisplay(), true)['web']['url']);
        putenv('AWS_PROFILE');
        $project->restore();

        // Function mode: the Web Function and its endpoint URL.
        $project = new ProjectFixture(ProjectFixture::standardConfig());
        putenv('AWS_PROFILE=p');
        $deployer = new FakeDeployer();
        $deployer->webUrl = 'https://abc.lambda-web.us-east-1.on.aws';
        $tester = $project->tester(new InfoCommand(deployerFactory: fn () => $deployer));
        $tester->execute(['--env' => 'production', '--resources' => true, '--json' => true], ['interactive' => false]);
        self::assertSame(['mode' => 'function', 'function' => 'shop-production', 'url' => 'https://abc.lambda-web.us-east-1.on.aws', 'memory' => null, 'timeout' => 60, 'warm' => null, 'requestsPerProcess' => null], json_decode($tester->getDisplay(), true)['web']);
        putenv('AWS_PROFILE');
        $project->restore();
    }
}
