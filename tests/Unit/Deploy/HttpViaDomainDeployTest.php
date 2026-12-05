<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Deploy;

use Aws\CloudFormation\Exception\CloudFormationException;
use Aws\CommandInterface;
use Aws\Credentials\Credentials;
use Aws\Lambda\Exception\LambdaException;
use Aws\Result;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler as HttpMock;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Multiapi\Arco\Aws\AwsClients;
use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Config\ConfigResolver;
use Multiapi\Arco\Config\Environment;
use Multiapi\Arco\Deploy\AwsDeployer;
use Multiapi\Arco\Deploy\DeployResult;
use Multiapi\Arco\Deploy\Domains\DomainStack;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * The deploy order of HTTP functions served through the domain (via: 'domain'): a stateful fake of Lambda,
 * CloudFormation and ACM records what happens in which order. Runs behind an emulator endpoint, so the Web
 * Function's own protection (not under test here) is skipped.
 */
final class HttpViaDomainDeployTest extends TestCase
{
    private const CERT = 'arn:aws:acm:us-east-1:111111111111:certificate/0a1b2c3d-1111-2222-3333-444455556666';
    private const STACK = 'arco-shop-production';
    private const TENANT_STACK = 'arco-shop-production-tenants';
    private const ARN = 'arn:aws:cloudfront::111111111111:distribution/E123';
    private const STATUS = 'shop-production-http-status';

    /** @var list<string> what happened, in order */
    private array $log = [];
    /** @var array<string, array{auth: string, sids: list<string>}> the HTTP functions that exist, by function name */
    private array $functions = [];
    /** @var array<string, array{tenant: bool}|null> */
    private array $stacks = [];
    /** @var array<string, string> the template of each stack, as last written */
    private array $templates = [];
    /** @var list<string> function names the tag lookup returns */
    private array $tagged = [];
    private bool $checkPasses = true;
    /** @var list<string> the steps reported, by key */
    private array $steps = [];
    private bool $failUrlRead = false;
    private int $failDescribe = 0;
    private bool $failUpdateStack = false;
    private bool $failAddPermission = false;

    protected function setUp(): void
    {
        $this->steps = [];
        $this->failUrlRead = false;
        $this->failDescribe = 0;
        $this->failUpdateStack = false;
        $this->failAddPermission = false;
        $this->log = [];
        $this->functions = [];
        $this->stacks = [self::STACK => null, self::TENANT_STACK => null];
        $this->templates = [];
        $this->tagged = [];
        $this->checkPasses = true;
    }

    public function test_a_new_environment_links_the_function_after_the_stack_exists(): void
    {
        $config = $this->config([['status', ['/_status'], 'domain']]);

        $this->deploy($config, ['status' => '1']);

        self::assertSame(['url:create:AWS_IAM', 'stack:CreateStack', 'add:ArcoHttpCloudFrontUrl-E123', 'add:ArcoHttpCloudFrontInvoke-E123'], $this->only('url:', 'stack:', 'add:'), 'no distribution yet: the statements follow the stack, before DNS');
        self::assertNotContains('add:ArcoHttpUrl', $this->log, 'a public statement never exists for it');
        self::assertSame(['AWS_IAM', [self::SID_URL, self::SID_INVOKE]], [$this->functions[self::STATUS]['auth'], $this->functions[self::STATUS]['sids']]);
        $template = $this->template(self::STACK);
        self::assertSame('http-status', $template['Resources']['Distribution']['Properties']['DistributionConfig']['Origins'][1]['Id']);
        self::assertSame(['/_status', '/_status/', '/build/*'], array_column($template['Resources']['Distribution']['Properties']['DistributionConfig']['CacheBehaviors'], 'PathPattern'));
    }

    private const SID_URL = 'ArcoHttpCloudFrontUrl-E123';
    private const SID_INVOKE = 'ArcoHttpCloudFrontInvoke-E123';

    public function test_switching_to_domain_updates_the_stack_after_the_function(): void
    {
        $this->stacks[self::STACK] = ['tenant' => false];
        $this->functions[self::STATUS] = ['auth' => 'NONE', 'sids' => ['ArcoHttpUrl', 'ArcoHttpInvoke']];
        $config = $this->config([['status', ['/_status'], 'domain']]);

        $this->deploy($config, ['status' => '2']);

        self::assertSame(['url:update:AWS_IAM', 'add:ArcoHttpCloudFrontUrl-E123', 'add:ArcoHttpCloudFrontInvoke-E123', 'remove:ArcoHttpUrl', 'remove:ArcoHttpInvoke', 'stack:UpdateStack'], $this->only('url:', 'add:', 'remove:', 'stack:'));
        self::assertSame([self::SID_URL, self::SID_INVOKE], $this->functions[self::STATUS]['sids']);
        self::assertStringContainsString('"http-status"', $this->templates[self::STACK]);
    }

    public function test_switching_back_to_url_keeps_the_routes_served(): void
    {
        $this->stacks[self::STACK] = ['tenant' => false];
        $this->functions[self::STATUS] = ['auth' => 'AWS_IAM', 'sids' => [self::SID_URL, self::SID_INVOKE]];
        $this->templates[self::STACK] = 'with routes';
        $config = $this->config([['status', ['/_status'], 'url']]);

        $this->deploy($config, ['status' => '3']);

        self::assertSame(['url:update:NONE', 'add:ArcoHttpUrl', 'add:ArcoHttpInvoke', 'stack:UpdateStack', 'remove:ArcoHttpCloudFrontUrl-E123', 'remove:ArcoHttpCloudFrontInvoke-E123'], $this->only('url:', 'add:', 'remove:', 'stack:'), 'public again, then the behaviors go, then the CloudFront statements');
        self::assertStringNotContainsString('http-status', $this->templates[self::STACK]);
        self::assertSame(['NONE', ['ArcoHttpUrl', 'ArcoHttpInvoke']], [$this->functions[self::STATUS]['auth'], $this->functions[self::STATUS]['sids']]);
        self::assertContains('deploy.http_unlinked', $this->steps);
    }

    public function test_a_removed_via_domain_function_is_deleted_after_the_stack(): void
    {
        $this->stacks[self::STACK] = ['tenant' => false];
        $this->functions[self::STATUS] = ['auth' => 'AWS_IAM', 'sids' => [self::SID_URL, self::SID_INVOKE]];
        $this->tagged = [self::STATUS];
        $config = $this->config([]);

        $this->deploy($config, []);

        self::assertSame(['stack:UpdateStack', 'delete:' . self::STATUS], $this->only('stack:', 'delete:'));
        self::assertStringNotContainsString('http-status', $this->templates[self::STACK], 'the routes come from the config only');
        self::assertArrayNotHasKey(self::STATUS, $this->functions);
    }

    public function test_a_removed_public_function_is_still_deleted_when_there_is_no_domain(): void
    {
        $this->functions[self::STATUS] = ['auth' => 'NONE', 'sids' => ['ArcoHttpUrl', 'ArcoHttpInvoke']];
        $this->tagged = [self::STATUS];
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->environment('production')->toArray(), 'production');

        $this->deploy($config, []);

        self::assertSame(['delete:' . self::STATUS], $this->only('stack:', 'delete:'), 'without domain() nothing waits for a stack');
    }

    public function test_a_new_function_that_fails_its_check_stays_out_of_the_stack(): void
    {
        $this->stacks[self::STACK] = ['tenant' => false];
        $this->checkPasses = false;
        $config = $this->config([['status', ['/_status'], 'domain']]);

        $this->deploy($config, ['status' => '1']);

        self::assertStringNotContainsString('http-status', $this->templates[self::STACK]);
        self::assertArrayNotHasKey(self::STATUS, $this->functions, 'the URL it made was removed again');
    }

    public function test_a_via_domain_function_that_fails_its_check_keeps_the_routes_it_had(): void
    {
        $this->stacks[self::STACK] = ['tenant' => false];
        $this->functions[self::STATUS] = ['auth' => 'AWS_IAM', 'sids' => [self::SID_URL, self::SID_INVOKE]];
        $this->checkPasses = false;
        $config = $this->config([['status', ['/_status'], 'domain']]);

        $this->deploy($config, ['status' => '4']);

        self::assertStringContainsString('"http-status"', $this->templates[self::STACK], 'its earlier URL still works, so its routes stay');
        self::assertSame('AWS_IAM', $this->functions[self::STATUS]['auth']);
    }

    public function test_a_public_function_that_fails_its_switch_is_not_routed(): void
    {
        $this->stacks[self::STACK] = ['tenant' => false];
        $this->functions[self::STATUS] = ['auth' => 'NONE', 'sids' => ['ArcoHttpUrl', 'ArcoHttpInvoke']];
        $this->checkPasses = false;
        $config = $this->config([['status', ['/_status'], 'domain']]);

        $this->deploy($config, ['status' => '4']);

        self::assertStringNotContainsString('http-status', $this->templates[self::STACK], 'it was never behind the domain');
        self::assertSame('NONE', $this->functions[self::STATUS]['auth']);
    }

    public function test_the_tenant_distribution_may_invoke_it_too(): void
    {
        $this->stacks = [self::STACK => ['tenant' => false], self::TENANT_STACK => ['tenant' => true]];
        $config = $this->config([['status', ['/_status'], 'domain']], tenants: true);

        $this->syncHttp($config, ['status' => '1']);

        self::assertSame(['add:ArcoHttpCloudFrontUrl-E123', 'add:ArcoHttpCloudFrontInvoke-E123', 'add:ArcoHttpCloudFrontUrl-ETENANT', 'add:ArcoHttpCloudFrontInvoke-ETENANT'], $this->only('add:'));
    }

    public function test_templates_of_environments_without_via_domain_functions_are_unchanged(): void
    {
        $this->stacks[self::STACK] = ['tenant' => false];
        $config = $this->config([['pub', ['/pub'], 'url']]);

        $this->deploy($config, ['pub' => '1']);

        $expected = DomainStack::body(DomainStack::template($config, 'abc.lambda-web.us-east-1.on.aws', self::CERT, ['/build/*'], false));
        self::assertSame($expected, $this->templates[self::STACK]);
        self::assertSame([], $this->only('remove:'), 'no statement is touched either');
    }

    public function test_a_stale_distribution_is_dropped_by_the_reconcile_after_a_stack_replace(): void
    {
        $this->stacks[self::STACK] = ['tenant' => false];
        $this->functions[self::STATUS] = ['auth' => 'AWS_IAM', 'sids' => ['ArcoHttpCloudFrontUrl-EOLD', 'ArcoHttpCloudFrontInvoke-EOLD', self::SID_URL, self::SID_INVOKE]];
        $config = $this->config([['status', ['/_status'], 'domain']]);

        $this->deploy($config, ['status' => '5']);

        self::assertSame([self::SID_URL, self::SID_INVOKE], $this->functions[self::STATUS]['sids']);
        self::assertContains('remove:ArcoHttpCloudFrontUrl-EOLD', $this->log);
        self::assertLessThan(array_search('remove:ArcoHttpCloudFrontUrl-EOLD', $this->log, true), array_search('stack:UpdateStack', $this->log, true), 'after the stack');
    }

    public function test_a_function_switched_back_to_url_whose_check_fails_keeps_its_routes(): void
    {
        $this->stacks[self::STACK] = ['tenant' => false];
        $this->functions[self::STATUS] = ['auth' => 'AWS_IAM', 'sids' => [self::SID_URL, self::SID_INVOKE]];
        $this->checkPasses = false;
        $config = $this->config([['status', ['/_status'], 'url']]);

        $this->deploy($config, ['status' => '6']);

        self::assertStringContainsString('"http-status"', $this->templates[self::STACK], 'still IAM and still reachable only through CloudFront');
        self::assertSame(['AWS_IAM', [self::SID_URL, self::SID_INVOKE]], [$this->functions[self::STATUS]['auth'], $this->functions[self::STATUS]['sids']]);
        self::assertSame([], $this->only('remove:ArcoHttpCloudFront'), 'no CloudFront statement is removed');
    }

    public function test_an_early_failure_in_sync_http_keeps_the_routes_of_functions_already_behind_the_domain(): void
    {
        $this->stacks[self::STACK] = ['tenant' => false];
        $this->functions[self::STATUS] = ['auth' => 'AWS_IAM', 'sids' => [self::SID_URL, self::SID_INVOKE]];
        $config = $this->config([['status', ['/_status'], 'domain']]);
        $this->failDescribe = 1; // the distribution lookup of syncHttp()
        $saved = getenv('AWS_ENDPOINT_URL');
        putenv('AWS_ENDPOINT_URL=http://localhost:4566');
        try {
            $deployer = $this->deployer();
            try {
                $deployer->syncHttp($config, self::httpVersions(['status' => '7']), $this->step(...));
                self::fail('expected the lookup to fail');
            } catch (CloudFormationException) {
            }
            $deployer->attachDomains($config, new DeployResult('abc.lambda-web.us-east-1.on.aws', 'rev-2', 'rev-1', 'b', 'k'), [], $this->step(...));
        } finally {
            putenv($saved === false ? 'AWS_ENDPOINT_URL' : "AWS_ENDPOINT_URL=$saved");
        }

        self::assertStringContainsString('"http-status"', $this->templates[self::STACK]);
    }

    public function test_a_removed_public_function_goes_at_once_and_a_removed_iam_one_waits_for_the_stack(): void
    {
        $this->stacks[self::STACK] = ['tenant' => false];
        $this->functions['shop-production-http-old'] = ['auth' => 'NONE', 'sids' => ['ArcoHttpUrl', 'ArcoHttpInvoke']];
        $this->functions[self::STATUS] = ['auth' => 'AWS_IAM', 'sids' => [self::SID_URL, self::SID_INVOKE]];
        $this->tagged = ['shop-production-http-old', self::STATUS];
        $config = $this->config([]);

        $this->syncHttp($config, []);

        self::assertSame(['delete:shop-production-http-old'], $this->only('delete:'), 'the IAM one may still be routed to');
        $this->attach($config, $this->deployer()); // a deployer that never saw syncHttp(): nothing replays
        self::assertSame(['delete:shop-production-http-old'], $this->only('delete:'));
    }

    public function test_the_deferred_deletes_follow_the_stack_in_the_same_deployer(): void
    {
        $this->stacks[self::STACK] = ['tenant' => false];
        $this->functions[self::STATUS] = ['auth' => 'AWS_IAM', 'sids' => [self::SID_URL, self::SID_INVOKE]];
        $this->tagged = [self::STATUS];
        $config = $this->config([]);

        $this->deploy($config, []);

        self::assertSame(['stack:UpdateStack', 'delete:' . self::STATUS], $this->only('stack:', 'delete:'));
    }

    public function test_a_public_only_environment_survives_an_unreadable_url(): void
    {
        $this->stacks[self::STACK] = ['tenant' => false];
        $this->failUrlRead = true;
        $config = $this->config([['pub', ['/pub'], 'url']]);

        $this->attach($config);

        self::assertContains('deploy.http_url_unreadable', $this->steps);
        self::assertContains('stack:UpdateStack', $this->log, 'the domain step still ran');
        self::assertStringNotContainsString('http-pub', $this->templates[self::STACK]);
    }

    public function test_an_unreadable_via_domain_function_is_not_routed(): void
    {
        $this->stacks[self::STACK] = ['tenant' => false];
        $this->functions[self::STATUS] = ['auth' => 'AWS_IAM', 'sids' => [self::SID_URL, self::SID_INVOKE]];
        $this->failUrlRead = true;

        $this->attach($this->config([['status', ['/_status'], 'domain']]));

        self::assertStringNotContainsString('http-status', $this->templates[self::STACK], 'never seen behind the domain by this deploy');
    }

    public function test_a_failed_deploy_leaves_no_state_for_the_next_attach(): void
    {
        $this->stacks[self::STACK] = ['tenant' => false];
        $this->functions[self::STATUS] = ['auth' => 'AWS_IAM', 'sids' => [self::SID_URL, self::SID_INVOKE]];
        $this->tagged = [self::STATUS];
        $config = $this->config([]);
        $saved = getenv('AWS_ENDPOINT_URL');
        putenv('AWS_ENDPOINT_URL=http://localhost:4566');
        try {
            $deployer = $this->deployer();
            $deployer->syncHttp($config, [], $this->step(...));
            $this->failUpdateStack = true;
            try {
                $deployer->attachDomains($config, new DeployResult('abc.lambda-web.us-east-1.on.aws', 'rev-2', 'rev-1', 'b', 'k'), [], $this->step(...));
                self::fail('expected the stack update to fail');
            } catch (\Throwable) {
            }
            self::assertSame([], $this->only('delete:'), 'the stack still routes to it');
            $this->failUpdateStack = false;
            $deployer->attachDomains($config, new DeployResult('abc.lambda-web.us-east-1.on.aws', 'rev-2', 'rev-1', 'b', 'k'), [], $this->step(...));
        } finally {
            putenv($saved === false ? 'AWS_ENDPOINT_URL' : "AWS_ENDPOINT_URL=$saved");
        }

        self::assertSame([], $this->only('delete:'), 'the list of the failed deploy is not replayed');
    }

    public function test_without_domain_a_function_back_on_url_loses_its_cloudfront_statements_at_once(): void
    {
        $this->functions[self::STATUS] = ['auth' => 'AWS_IAM', 'sids' => [self::SID_URL, self::SID_INVOKE]];
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->console(false)->http('status', routes: ['/_status'])->environment('production', fn (Environment $e) => $e->account('111111111111'))->toArray(), 'production');

        $this->syncHttp($config, ['status' => '8']);

        self::assertSame(['NONE', ['ArcoHttpUrl', 'ArcoHttpInvoke']], [$this->functions[self::STATUS]['auth'], $this->functions[self::STATUS]['sids']]);
        self::assertSame(['deploy.http_unlinked'], array_values(array_intersect($this->steps, ['deploy.http_unlinked'])), 'reported once, with the statements gone');
    }

    public function test_linking_inside_the_distribution_callback_and_the_reconcile_are_reported(): void
    {
        $config = $this->config([['status', ['/_status'], 'domain']]);
        $this->deploy($config, ['status' => '1']);
        self::assertSame(1, count(array_keys($this->steps, 'deploy.http_linked', true)), 'the new environment links once, inside the callback');

        $this->steps = [];
        $this->functions[self::STATUS]['sids'] = [];
        $this->functions[self::STATUS]['auth'] = 'AWS_IAM';
        $this->attach($config);
        self::assertContains('deploy.http_linked', $this->steps, 'the callback re-adds what is missing');
    }

    public function test_a_link_failure_in_the_distribution_callback_is_a_warning_and_the_deploy_goes_on(): void
    {
        $this->failAddPermission = true;
        $config = $this->config([['status', ['/_status'], 'domain']]);

        $this->deploy($config, ['status' => '1']);

        self::assertContains('deploy.http_link_failed', $this->steps);
        self::assertContains('stack:CreateStack', $this->log);
    }

    // --- harness -------------------------------------------------------------------------------------------

    /**
     * @param list<array{string, list<string>, string}> $http name, routes, via
     */
    private function config(array $http, bool $tenants = false): AppConfig
    {
        $app = App::make('shop')->region('us-east-1')->console(false);
        foreach ($http as [$name, $routes, $via]) {
            $app->http($name, routes: $routes, via: $via);
        }
        return ConfigResolver::resolve($app->environment('production', function (Environment $e) use ($tenants): void {
            $e->account('111111111111')->domain('arco.acmeapp.io')->dns(false)->certificate(self::CERT);
            if ($tenants) {
                $e->tenantDomains('routing.acmeapp.io');
            }
        })->toArray(), 'production');
    }

    /** @param array<string, string> $versions */
    private function deploy(AppConfig $config, array $versions): void
    {
        $saved = getenv('AWS_ENDPOINT_URL');
        putenv('AWS_ENDPOINT_URL=http://localhost:4566');
        try {
            $deployer = $this->deployer();
            $http = $deployer->syncHttp($config, self::httpVersions($versions), $this->step(...));
            $deployer->attachDomains($config, (new DeployResult('abc.lambda-web.us-east-1.on.aws', 'rev-2', 'rev-1', 'b', 'k'))->withHttp($http), ['/build/*'], $this->step(...));
        } finally {
            putenv($saved === false ? 'AWS_ENDPOINT_URL' : "AWS_ENDPOINT_URL=$saved");
        }
    }

    /** attachDomains() alone, behind the emulator endpoint; returns the deployer. */
    private function attach(AppConfig $config, ?AwsDeployer $deployer = null): AwsDeployer
    {
        $saved = getenv('AWS_ENDPOINT_URL');
        putenv('AWS_ENDPOINT_URL=http://localhost:4566');
        try {
            $deployer ??= $this->deployer();
            $deployer->attachDomains($config, new DeployResult('abc.lambda-web.us-east-1.on.aws', 'rev-2', 'rev-1', 'b', 'k'), ['/build/*'], $this->step(...));
        } finally {
            putenv($saved === false ? 'AWS_ENDPOINT_URL' : "AWS_ENDPOINT_URL=$saved");
        }
        return $deployer;
    }

    /** @param array<string, mixed> $params */
    private function step(string $key, array $params = []): void
    {
        $this->steps[] = $key;
    }

    /** @param array<string, string> $versions */
    private function syncHttp(AppConfig $config, array $versions): void
    {
        $this->deployer()->syncHttp($config, self::httpVersions($versions), $this->step(...));
    }

    /**
     * @param array<string, string> $versions
     * @return array<string, array{version: string, previous: ?string}>
     */
    private static function httpVersions(array $versions): array
    {
        return array_map(static fn (string $version): array => ['version' => $version, 'previous' => null], $versions);
    }

    private function deployer(): AwsDeployer
    {
        $http = new HttpMock(array_fill(0, 40, new Response(404, ['x-arco-http' => 'not-served'])));
        $failing = new HttpMock(array_fill(0, 40, new Response(500)));
        $clients = new AwsClients(null, 'us-east-1', [
            'handler' => fn (CommandInterface $command, RequestInterface $request) => $this->answer($command),
            'credentials' => new Credentials('AKIDEXAMPLE', 'secret'),
            'validate' => false,
            'retries' => 0,
        ]);
        return new AwsDeployer($clients, AwsMocks::noSleep(), http: new Client(['handler' => HandlerStack::create($this->checkPasses ? $http : $failing)]));
    }

    /** @return list<string> the log entries starting with one of the prefixes */
    private function only(string ...$prefixes): array
    {
        return array_values(array_filter($this->log, static function (string $entry) use ($prefixes): bool {
            foreach ($prefixes as $prefix) {
                if (str_starts_with($entry, $prefix)) {
                    return true;
                }
            }
            return false;
        }));
    }

    /** @return array<string, mixed> */
    private function template(string $stack): array
    {
        return json_decode($this->templates[$stack], true, flags: JSON_THROW_ON_ERROR);
    }

    private function answer(CommandInterface $command): mixed
    {
        try {
            return Create::promiseFor($this->handle($command));
        } catch (\Throwable $e) {
            return Create::rejectionFor($e);
        }
    }

    private function missing(string $operation): LambdaException
    {
        return AwsMocks::error(LambdaException::class, $operation, 'ResourceNotFoundException', 404);
    }

    private function handle(CommandInterface $command): Result
    {
        $name = $command->getName();
        $function = is_string($command['FunctionName'] ?? null) ? $command['FunctionName'] : '';
        switch ($name) {
            case 'DescribeStacks':
                if ($this->failDescribe > 0 && --$this->failDescribe === 0) {
                    throw AwsMocks::error(CloudFormationException::class, 'DescribeStacks', 'Throttling', 400, 'Rate exceeded');
                }
                $stack = (string) $command['StackName'];
                if (($this->stacks[$stack] ?? null) === null) {
                    throw AwsMocks::error(CloudFormationException::class, 'DescribeStacks', 'ValidationError', 400, "Stack with id $stack does not exist");
                }
                $tenant = $this->stacks[$stack]['tenant'];
                return new Result(['Stacks' => [[
                    'StackName' => $stack, 'StackStatus' => 'UPDATE_COMPLETE',
                    'Tags' => [['Key' => 'arco:app', 'Value' => 'shop'], ['Key' => 'arco:environment', 'Value' => 'production']],
                    'Outputs' => $tenant
                        ? [['OutputKey' => 'DistributionId', 'OutputValue' => 'ETENANT'], ['OutputKey' => 'ConnectionGroupId', 'OutputValue' => 'cg_1'], ['OutputKey' => 'RoutingEndpoint', 'OutputValue' => 'd222.cloudfront.net'], ['OutputKey' => 'Target', 'OutputValue' => 'routing.acmeapp.io']]
                        : [['OutputKey' => 'DistributionId', 'OutputValue' => 'E123'], ['OutputKey' => 'DistributionDomain', 'OutputValue' => 'd111.cloudfront.net'], ['OutputKey' => 'Aliases', 'OutputValue' => 'arco.acmeapp.io']],
                ]]]);
            case 'CreateStack':
            case 'UpdateStack':
                $stack = (string) $command['StackName'];
                if ($this->failUpdateStack) {
                    throw AwsMocks::error(CloudFormationException::class, $name, 'AccessDenied', 403, 'denied');
                }
                $this->log[] = "stack:$name";
                $this->templates[$stack] = (string) $command['TemplateBody'];
                $this->stacks[$stack] = ['tenant' => $stack === self::TENANT_STACK];
                return new Result([]);
            case 'DescribeCertificate':
                return new Result(['Certificate' => ['CertificateArn' => self::CERT, 'DomainName' => 'arco.acmeapp.io', 'SubjectAlternativeNames' => ['arco.acmeapp.io'], 'Status' => 'ISSUED', 'Type' => 'AMAZON_ISSUED', 'KeyAlgorithm' => 'RSA-2048']]);
            case 'Invoke':
                return new Result(['StatusCode' => 200, 'Payload' => '{"statusCode":404,"headers":{"x-arco-http":"not-served"},"body":""}']);
            case 'UpdateAlias':
            case 'GetFunctionConcurrency':
                return new Result([]);
            case 'GetFunctionUrlConfig':
                if ($this->failUrlRead) {
                    throw AwsMocks::error(LambdaException::class, $name, 'AccessDeniedException', 403, 'denied');
                }
                if (! isset($this->functions[$function])) {
                    throw $this->missing($name);
                }
                return new Result(['FunctionUrl' => "https://$function.lambda-url.us-east-1.on.aws/", 'AuthType' => $this->functions[$function]['auth']]);
            case 'CreateFunctionUrlConfig':
                $this->log[] = 'url:create:' . $command['AuthType'];
                $this->functions[$function] = ['auth' => (string) $command['AuthType'], 'sids' => []];
                return new Result(['FunctionUrl' => "https://$function.lambda-url.us-east-1.on.aws/"]);
            case 'UpdateFunctionUrlConfig':
                $this->log[] = 'url:update:' . $command['AuthType'];
                $this->functions[$function]['auth'] = (string) $command['AuthType'];
                return new Result(['FunctionUrl' => "https://$function.lambda-url.us-east-1.on.aws/"]);
            case 'DeleteFunctionUrlConfig':
                unset($this->functions[$function]);
                return new Result([]);
            case 'DeleteFunction':
                $this->log[] = "delete:$function";
                unset($this->functions[$function]);
                return new Result([]);
            case 'GetPolicy':
                if (($this->functions[$function]['sids'] ?? []) === []) {
                    throw $this->missing($name);
                }
                return new Result(['Policy' => json_encode(['Statement' => array_map(static fn (string $sid): array => ['Sid' => $sid], $this->functions[$function]['sids'])])]);
            case 'AddPermission':
                if ($this->failAddPermission) {
                    throw AwsMocks::error(LambdaException::class, $name, 'AccessDeniedException', 403, 'denied');
                }
                $this->log[] = 'add:' . $command['StatementId'];
                if (isset($this->functions[$function])) {
                    $this->functions[$function]['sids'][] = (string) $command['StatementId'];
                }
                return new Result([]);
            case 'RemovePermission':
                $this->log[] = 'remove:' . $command['StatementId'];
                if (isset($this->functions[$function])) {
                    $this->functions[$function]['sids'] = array_values(array_diff($this->functions[$function]['sids'], [(string) $command['StatementId']]));
                }
                return new Result([]);
            case 'GetResources':
                return new Result(['ResourceTagMappingList' => array_map(static fn (string $name): array => ['ResourceARN' => "arn:aws:lambda:us-east-1:111111111111:function:$name"], $this->tagged)]);
        }
        throw new \LogicException("Unexpected AWS call $name");
    }
}
