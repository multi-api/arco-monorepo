<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Deploy;

use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Config\ConfigResolver;
use Multiapi\Arco\Deploy\AwsDeployer;
use Multiapi\Arco\Deploy\DeployException;
use Multiapi\Arco\Deploy\DeployResult;
use Multiapi\Arco\Deploy\EventWebFunction;
use Multiapi\Arco\Deploy\PreparedDeploy;
use Multiapi\Arco\Deploy\WarmRule;
use Multiapi\Arco\Package\ConsoleArtifacts;
use Multiapi\Arco\Package\ConsoleDownload;
use Multiapi\Arco\Package\Package;
use Multiapi\Arco\Tests\Support\TempPaths;
use PHPUnit\Framework\TestCase;

/** AwsDeployer in event web mode: a classic <app>-<env>-web function behind an API Gateway HTTP API. */
final class AwsDeployerEventWebTest extends TestCase
{
    private const WEB = 'shop-production-web';

    /** @var list<array{0: string, 1: array<string, string|int>}> */
    private array $steps = [];

    private function config(bool $domain = false, int|false $warm = 5, ?int $maxInstances = null): AppConfig
    {
        $app = App::make('shop')->console()->region('us-east-1')->web('event', warm: $warm);
        if ($domain) {
            $app->domain(['shop.example.com']);
        }
        if ($maxInstances !== null) {
            $app->maxInstances($maxInstances);
        }
        return ConfigResolver::resolve($app->environment('production')->toArray(), 'production');
    }

    private function package(): Package
    {
        $file = (string) TempPaths::file('pkg');
        file_put_contents($file, 'zip');
        return new Package($file, str_repeat('a', 64), 5 * 1048576);
    }

    private function console(): ConsoleArtifacts
    {
        $zip = (string) TempPaths::file('console');
        file_put_contents($zip, 'console-zip');
        $binary = (string) TempPaths::file('bin');
        file_put_contents($binary, 'ELF');
        return new ConsoleArtifacts(new Package($zip, str_repeat('c', 64), 7 * 1048576), new ConsoleDownload($binary, (string) hash_file('sha256', $binary), 3, 'runtime/1.13.0-r1/frankenphp'));
    }

    private function step(): \Closure
    {
        return function (string $key, array $params = []): void {
            $this->steps[] = [$key, $params];
        };
    }

    /** checkOwnership() then prepare(), as the pipeline runs them. */
    private function prepare(AwsDeployer $deployer, AppConfig $config): PreparedDeploy
    {
        $deployer->checkOwnership($config, $this->step());
        return $deployer->prepare($config, $this->package(), $this->console(), ['APP_ENV' => 'production'], $this->step());
    }

    /** An existing web function of shop/production whose live alias serves version $live. */
    private static function existingWeb(FakeEventAws $aws, int $live = 3, array $environment = []): void
    {
        $aws->functions[self::WEB] = ['tags' => ['arco:app' => 'shop', 'arco:environment' => 'production'], 'description' => 'Arco web function (Arco 1.0.0)', 'versions' => $live, 'alias' => (string) $live, 'environment' => $environment, 'concurrency' => null];
        $aws->apis['shop-production'] = ['id' => 'api9', 'tags' => ['arco:app' => 'shop', 'arco:environment' => 'production']];
    }

    /** Asserts $expected appear in $calls in this order (other calls may come between). */
    private static function assertInOrder(array $expected, array $calls): void
    {
        $at = -1;
        foreach ($expected as $call) {
            $found = null;
            foreach ($calls as $i => $candidate) {
                if ($i > $at && $candidate === $call) {
                    $found = $i;
                    break;
                }
            }
            self::assertNotNull($found, "$call after position $at in " . implode(', ', $calls));
            $at = $found;
        }
    }

    /** @return list<string> the operations made on the web function, in order */
    private static function webCalls(FakeEventAws $aws): array
    {
        $out = [];
        foreach ($aws->calls as $i => $call) {
            if (($aws->params[$i]['FunctionName'] ?? null) === self::WEB) {
                $out[] = $call;
            }
        }
        return $out;
    }

    public function test_event_first_deploy_creates_function_gateway_and_rule(): void
    {
        $aws = new FakeEventAws();
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config(maxInstances: 20);

        $prepared = $this->prepare($deployer, $config);
        self::assertNull($aws->functions[self::WEB]['alias'], 'prepare never moves live');
        self::assertNotContains('CreateApi', $aws->calls);
        $result = $deployer->release($config, $prepared, $this->step());
        $deployer->warm($config, $result, $this->step());

        self::assertSame([], array_values(array_intersect($aws->calls, ['CreateWebFunction', 'CreateWebFunctionRevision', 'UpdateWebFunctionEndpoint'])), 'no Web Function');
        self::assertInOrder(['CreateFunction', 'PublishVersion', 'Invoke', 'CreateAlias', 'AddPermission', 'PutFunctionConcurrency'], self::webCalls($aws));
        self::assertInOrder(['Invoke', 'CreateAlias', 'CreateApi', 'CreateIntegration', 'CreateRoute', 'CreateStage', 'PutFunctionConcurrency', 'PutRule', 'PutTargets'], $aws->calls);

        $create = $aws->paramsOf('CreateFunction');
        $web = array_values(array_filter($create, fn (array $p) => $p['FunctionName'] === self::WEB))[0];
        self::assertSame(EventWebFunction::HANDLER, $web['Handler']);
        self::assertSame('event', $web['Environment']['Variables']['ARCO_WEB_MODE']);
        self::assertArrayNotHasKey('ARCO_ORIGIN_SECRET', $web['Environment']['Variables'], 'no domain, no secret');
        self::assertSame('runtime/1.13.0-r1/frankenphp', $web['Environment']['Variables']['ARCO_BINARY_KEY']);
        self::assertSame('shop/production/console-' . str_repeat('c', 64) . '.zip', $web['Code']['S3Key']);
        foreach ($create as $params) {
            if ($params['FunctionName'] !== self::WEB) {
                self::assertArrayNotHasKey('ARCO_WEB_MODE', $params['Environment']['Variables'], "{$params['FunctionName']} is not the web function");
            }
        }

        $invoke = $aws->paramsOf('Invoke')[0];
        self::assertSame(self::WEB, $invoke['FunctionName']);
        self::assertSame('1', $invoke['Qualifier']);
        self::assertArrayNotHasKey('x-arco-origin', json_decode($invoke['Payload'], true)['headers']);

        self::assertSame('1', $aws->functions[self::WEB]['alias']);
        self::assertSame(20, $aws->functions[self::WEB]['concurrency']);
        $integration = $aws->paramsOf('CreateIntegration')[0];
        self::assertSame('arn:aws:lambda:us-east-1:111111111111:function:shop-production-web:live', $integration['IntegrationUri']);
        self::assertSame(['arco:app' => 'shop', 'arco:environment' => 'production'], $aws->paramsOf('CreateApi')[0]['Tags']);
        self::assertSame('rate(5 minutes)', $aws->paramsOf('PutRule')[0]['ScheduleExpression']);
        self::assertSame('arn:aws:lambda:us-east-1:111111111111:function:shop-production-web:live', $aws->paramsOf('PutTargets')[0]['Targets'][0]['Arn']);

        $policy = json_decode((string) $aws->paramsOf('PutRolePolicy')[0]['PolicyDocument'], true);
        self::assertContains('arn:aws:logs:us-east-1:111111111111:log-group:/aws/lambda/shop-production-web:*', $policy['Statement'][0]['Resource']);

        self::assertSame('api1.execute-api.us-east-1.amazonaws.com', $result->domainName);
        self::assertSame('1', $result->revisionId);
        self::assertNull($result->previousRevisionId);
        self::assertSame(['mode' => 'event', 'function' => self::WEB, 'url' => 'https://api1.execute-api.us-east-1.amazonaws.com'], $result->web);
        self::assertNull($result->originSecret);
        $keys = array_column($this->steps, 0);
        self::assertContains('deploy.step_web_function', $keys);
        self::assertContains(['deploy.step_web_gateway', ['url' => 'https://api1.execute-api.us-east-1.amazonaws.com']], $this->steps);
        self::assertContains(['deploy.step_web_warm', ['minutes' => 5]], $this->steps);
        self::assertNotContains('deploy.step_function', $keys, 'no Web Function step');
    }

    public function test_event_next_deploy_keeps_the_api_and_reports_the_previous_version(): void
    {
        $aws = new FakeEventAws();
        self::existingWeb($aws, live: 3);
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config();

        $prepared = $this->prepare($deployer, $config);
        $result = $deployer->release($config, $prepared, $this->step());

        self::assertSame('4', $result->revisionId);
        self::assertSame('3', $result->previousRevisionId);
        self::assertSame('4', $aws->functions[self::WEB]['alias']);
        self::assertNotContains('CreateApi', $aws->calls);
        self::assertSame('api9.execute-api.us-east-1.amazonaws.com', $result->domainName);
    }

    public function test_event_precheck_failure_moves_nothing(): void
    {
        $aws = new FakeEventAws();
        self::existingWeb($aws, live: 3);
        $aws->invokeError = 'Class "Foo" not found';
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        try {
            $this->prepare($deployer, $this->config());
            self::fail('the precheck must stop the deploy');
        } catch (DeployException $e) {
            self::assertSame('deploy.web_check_failed', $e->key);
            self::assertSame(['function' => self::WEB, 'version' => '4', 'error' => 'Unhandled: Class "Foo" not found'], $e->params);
        }
        self::assertSame('3', $aws->functions[self::WEB]['alias']);
        self::assertSame([], array_values(array_intersect($aws->calls, ['UpdateAlias', 'CreateAlias', 'CreateApi', 'CreateIntegration', 'UpdateIntegration', 'CreateRoute', 'CreateStage', 'UpdateStage', 'AddPermission', 'PutRule'])));
    }

    public function test_event_precheck_answering_the_app_is_a_failure(): void
    {
        $aws = new FakeEventAws();
        $aws->invokePayload = ['statusCode' => 500, 'headers' => [], 'body' => ''];
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        try {
            $this->prepare($deployer, $this->config());
            self::fail('the precheck must stop the deploy');
        } catch (DeployException $e) {
            self::assertSame('deploy.web_check_failed_first', $e->key, 'nothing served before');
            self::assertSame(['function' => self::WEB, 'version' => '1', 'error' => 'HTTP 500'], $e->params);
        }
        self::assertNull($aws->functions[self::WEB]['alias']);
    }

    public function test_event_with_a_domain_the_secret_goes_to_the_function_and_the_precheck_only(): void
    {
        $aws = new FakeEventAws();
        self::existingWeb($aws, live: 3, environment: ['ARCO_ORIGIN_SECRET' => 'kept-secret']);
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config(domain: true);

        $prepared = $this->prepare($deployer, $config);
        $result = $deployer->release($config, $prepared, $this->step());

        self::assertSame('kept-secret', $aws->functions[self::WEB]['environment']['ARCO_ORIGIN_SECRET'] ?? null);
        self::assertSame('kept-secret', json_decode($aws->paramsOf('Invoke')[0]['Payload'], true)['headers']['x-arco-origin']);
        self::assertSame('kept-secret', $result->originSecret);
        self::assertSame('kept-secret', $result->withDomains(['shop.example.com'])->originSecret);
        self::assertSame($result->web, $result->withHttp([])->web);
        foreach ($aws->functions as $name => $function) {
            if ($name !== self::WEB) {
                self::assertArrayNotHasKey('ARCO_ORIGIN_SECRET', $function['environment'], $name);
            }
        }
        self::assertStringNotContainsString('kept-secret', json_encode($this->steps, JSON_THROW_ON_ERROR), 'never in a step');
    }

    public function test_event_verify_failure_rolls_back_live(): void
    {
        $aws = new FakeEventAws();
        self::existingWeb($aws, live: 3);
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config();
        $result = $deployer->release($config, $this->prepare($deployer, $config), $this->step());
        self::assertSame('4', $aws->functions[self::WEB]['alias']);

        $deployer->rollback($config, $result->previousRevisionId);

        self::assertSame('3', $aws->functions[self::WEB]['alias']);
        self::assertNotContains('DeleteApi', $aws->calls);
        self::assertArrayHasKey('shop-production', $aws->apis);
    }

    public function test_event_first_deploy_verify_failure_deletes_api(): void
    {
        $aws = new FakeEventAws();
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config();
        $result = $deployer->release($config, $this->prepare($deployer, $config), $this->step());
        self::assertNull($result->previousRevisionId);

        $deployer->rollback($config, null);

        self::assertContains('DeleteApi', $aws->calls);
        self::assertSame([], $aws->apis);
        self::assertArrayHasKey(self::WEB, $aws->functions, 'the function stays');
        self::assertNotContains('DeleteFunction', $aws->calls);
        self::assertNull($aws->functions[self::WEB]['alias'], 'no live alias on the unverified version');

        $next = $this->prepare(new AwsDeployer($aws->clients(), AwsMocks::noSleep()), $config);
        self::assertNull($next->previousRevisionId, 'the next deploy is a first deploy again');
    }

    public function test_event_rollback_without_previous_keeps_an_api_this_deploy_did_not_create(): void
    {
        $aws = new FakeEventAws();
        $aws->apis['shop-production'] = ['id' => 'api9', 'tags' => ['arco:app' => 'shop', 'arco:environment' => 'production']];
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config();
        $deployer->release($config, $this->prepare($deployer, $config), $this->step());

        $deployer->rollback($config, null);

        self::assertNotContains('DeleteApi', $aws->calls);
    }

    public function test_event_refuses_foreign_web_function(): void
    {
        // Environment "production-web" of the same app: its Web Function is shop-production-web.
        $aws = new FakeEventAws();
        $aws->webFunctions[self::WEB] = ['tags' => ['arco:app' => 'shop', 'arco:environment' => 'production-web']];
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        try {
            $this->prepare($deployer, $this->config());
            self::fail('expected a refusal');
        } catch (DeployException $e) {
            self::assertSame('deploy.not_owned', $e->key);
            self::assertSame(['resource' => self::WEB, 'app' => 'shop', 'environment' => 'production-web'], $e->params);
        }
        self::assertSame([], $aws->writes(), 'nothing changed');
    }

    public function test_event_refuses_a_foreign_classic_function_with_the_web_name(): void
    {
        // App "shop-production", environment "web": its console-less classic function could carry the name.
        $aws = new FakeEventAws();
        $aws->functions[self::WEB] = ['tags' => ['arco:app' => 'shop-production', 'arco:environment' => 'web'], 'description' => 'Arco HTTP function', 'versions' => 1, 'alias' => '1', 'environment' => [], 'concurrency' => null];
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        try {
            $this->prepare($deployer, $this->config());
            self::fail('expected a refusal');
        } catch (DeployException $e) {
            self::assertSame('deploy.not_owned', $e->key);
            self::assertSame(self::WEB, $e->params['resource']);
        }
        self::assertSame([], $aws->writes());
    }

    public function test_event_refuses_foreign_api_and_rule(): void
    {
        $aws = new FakeEventAws();
        $aws->apis['shop-production'] = ['id' => 'api9', 'tags' => ['arco:app' => 'shop', 'arco:environment' => 'staging']];
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        try {
            $this->prepare($deployer, $this->config());
            self::fail('expected a refusal of the API');
        } catch (DeployException $e) {
            self::assertSame('deploy.not_owned', $e->key);
            self::assertSame(['resource' => 'shop-production (HTTP API)', 'app' => 'shop', 'environment' => 'staging'], $e->params);
        }
        self::assertSame([], $aws->writes());

        $aws = new FakeEventAws();
        $aws->apis['shop-production'] = ['id' => 'api9', 'tags' => []];
        try {
            $this->prepare(new AwsDeployer($aws->clients(), AwsMocks::noSleep()), $this->config());
            self::fail('expected a refusal of the untagged API');
        } catch (DeployException $e) {
            self::assertSame('deploy.untagged_resource', $e->key);
        }
        self::assertSame([], $aws->writes());

        $aws = new FakeEventAws();
        $rule = WarmRule::name($this->config());
        $aws->rules[$rule] = ['description' => WarmRule::MARKER, 'tags' => ['arco:app' => 'shop', 'arco:environment' => 'staging']];
        try {
            $this->prepare(new AwsDeployer($aws->clients(), AwsMocks::noSleep()), $this->config());
            self::fail('expected a refusal of the rule');
        } catch (DeployException $e) {
            self::assertSame('deploy.not_owned', $e->key);
            self::assertSame($rule, $e->params['resource']);
        }
        self::assertSame([], $aws->writes());
    }

    public function test_event_warm_false_deletes_the_rule_and_an_untagged_arco_rule_is_claimed(): void
    {
        $aws = new FakeEventAws();
        $rule = WarmRule::name($this->config());
        $aws->rules[$rule] = ['description' => WarmRule::MARKER, 'tags' => []];
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config(warm: false);
        $result = $deployer->release($config, $this->prepare($deployer, $config), $this->step());

        $deployer->warm($config, $result, $this->step());

        self::assertContains('TagResource', $aws->calls, 'the untagged rule Arco made gets its tags');
        self::assertInOrder(['RemoveTargets', 'DeleteRule'], $aws->calls);
        self::assertSame([], $aws->rules);
        self::assertNotContains('PutRule', $aws->calls);
    }

    public function test_function_mode_warm_does_nothing(): void
    {
        $aws = new FakeEventAws();
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->environment('production')->toArray(), 'production');

        $deployer->warm($config, new DeployResult('abc.on.aws', 'rev-2', 'rev-1', 'bucket', 'key'), $this->step());

        self::assertSame([], $aws->calls);
    }

    public function test_event_a_failed_api_update_puts_live_back(): void
    {
        $aws = new FakeEventAws();
        self::existingWeb($aws, live: 3);
        $aws->failures['CreateStage'] = AwsMocks::error(\Aws\ApiGatewayV2\Exception\ApiGatewayV2Exception::class, 'CreateStage', 'AccessDeniedException', 403);
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config();
        $prepared = $this->prepare($deployer, $config);

        try {
            $deployer->release($config, $prepared, $this->step());
            self::fail('the API failure must stop the deploy');
        } catch (\Aws\ApiGatewayV2\Exception\ApiGatewayV2Exception) {
        }

        self::assertSame('3', $aws->functions[self::WEB]['alias'], 'live is back on the version that served');
    }

    public function test_event_first_deploy_release_failure_deletes_the_api(): void
    {
        $aws = new FakeEventAws();
        $aws->failures['PutFunctionConcurrency'] = AwsMocks::error(\Aws\Lambda\Exception\LambdaException::class, 'PutFunctionConcurrency', 'InvalidParameterValueException', 400, 'below the unreserved minimum');
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config(maxInstances: 20);
        $prepared = $this->prepare($deployer, $config);

        try {
            $deployer->release($config, $prepared, $this->step());
            self::fail('the concurrency failure must stop the deploy');
        } catch (\Aws\Lambda\Exception\LambdaException $e) {
            self::assertSame('below the unreserved minimum', $e->getAwsErrorMessage());
        }

        self::assertContains('DeleteApi', $aws->calls);
        self::assertSame([], $aws->apis, 'no public API serves the unverified version');
        self::assertNull($aws->functions[self::WEB]['alias'], 'and no live alias points at it');
        self::assertContains(['deploy.web_api_removed', ['function' => self::WEB]], $this->steps);
    }

    public function test_event_later_release_failure_puts_live_back(): void
    {
        $aws = new FakeEventAws();
        self::existingWeb($aws, live: 3);
        $aws->failures['PutFunctionConcurrency'] = AwsMocks::error(\Aws\Lambda\Exception\LambdaException::class, 'PutFunctionConcurrency', 'InvalidParameterValueException', 400);
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config(maxInstances: 20);
        $prepared = $this->prepare($deployer, $config);

        try {
            $deployer->release($config, $prepared, $this->step());
            self::fail('the concurrency failure must stop the deploy');
        } catch (\Aws\Lambda\Exception\LambdaException) {
        }

        self::assertSame('3', $aws->functions[self::WEB]['alias']);
        self::assertNotContains('DeleteApi', $aws->calls, 'the API serves the previous version again');
    }

    /** @return iterable<string, array{\Closure(FakeEventAws): void, string}> */
    public static function foreignWebNames(): iterable
    {
        yield 'Web Function of environment production-web' => [fn (FakeEventAws $aws) => $aws->webFunctions[self::WEB] = ['tags' => ['arco:app' => 'shop', 'arco:environment' => 'production-web']], self::WEB];
        yield 'classic function of app shop-production' => [fn (FakeEventAws $aws) => $aws->functions[self::WEB] = ['tags' => ['arco:app' => 'shop-production', 'arco:environment' => 'web'], 'description' => 'Arco web function', 'versions' => 1, 'alias' => '1', 'environment' => [], 'concurrency' => null], self::WEB];
        yield 'HTTP API of staging' => [fn (FakeEventAws $aws) => $aws->apis['shop-production'] = ['id' => 'api9', 'tags' => ['arco:app' => 'shop', 'arco:environment' => 'staging']], 'shop-production (HTTP API)'];
        yield 'warm rule of another app' => [fn (FakeEventAws $aws) => $aws->rules['arco-shop-production-web-warm'] = ['description' => WarmRule::MARKER, 'tags' => ['arco:app' => 'shop-production', 'arco:environment' => 'web']], 'arco-shop-production-web-warm'];
    }

    /** @param \Closure(FakeEventAws): void $setUp */
    #[\PHPUnit\Framework\Attributes\DataProvider('foreignWebNames')]
    public function test_event_force_still_refuses_foreign_web_names(\Closure $setUp, string $resource): void
    {
        $aws = new FakeEventAws();
        $setUp($aws);
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep(), force: true);

        try {
            $this->prepare($deployer, $this->config());
            self::fail('expected a refusal even with --force');
        } catch (DeployException $e) {
            self::assertSame('deploy.not_owned', $e->key);
            self::assertSame($resource, $e->params['resource']);
        }
        self::assertSame([], $aws->writes(), 'nothing tagged or changed');
    }

    public function test_event_force_takes_over_an_untagged_api(): void
    {
        $aws = new FakeEventAws();
        $aws->apis['shop-production'] = ['id' => 'api9', 'tags' => []];
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep(), force: true);

        $deployer->checkOwnership($this->config(), $this->step());

        self::assertSame('arn:aws:apigateway:us-east-1::/apis/api9', $aws->paramsOf('TagResource')[0]['ResourceArn']);
        self::assertContains(['deploy.ownership_forced', ['resource' => 'shop-production (HTTP API)', 'app' => 'shop', 'environment' => 'production']], $this->steps);
    }

    public function test_event_an_unreadable_warm_rule_is_refused(): void
    {
        $aws = new FakeEventAws();
        $aws->failures['DescribeRule'] = AwsMocks::error(\Aws\EventBridge\Exception\EventBridgeException::class, 'DescribeRule', 'AccessDeniedException', 403);
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        try {
            $this->prepare($deployer, $this->config());
            self::fail('expected a refusal');
        } catch (DeployException $e) {
            self::assertSame('deploy.tags_unreadable', $e->key);
            self::assertSame('arco-shop-production-web-warm', $e->params['resource']);
        }
        self::assertSame([], $aws->writes());
    }

    public function test_event_prepare_without_check_ownership_still_refuses_a_foreign_web_function(): void
    {
        $aws = new FakeEventAws();
        $aws->webFunctions[self::WEB] = ['tags' => ['arco:app' => 'shop', 'arco:environment' => 'production-web']];
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        try {
            $deployer->prepare($this->config(), $this->package(), $this->console(), ['APP_ENV' => 'production'], $this->step());
            self::fail('expected a refusal');
        } catch (DeployException $e) {
            self::assertSame('deploy.not_owned', $e->key);
        }
        self::assertSame([], $aws->writes());
    }

    public function test_event_the_secret_is_redacted_from_a_failed_update(): void
    {
        $aws = new FakeEventAws();
        self::existingWeb($aws, live: 3, environment: ['ARCO_ORIGIN_SECRET' => 'kept-secret']);
        $message = 'Lambda was unable to configure your environment variables because the environment variables you have provided exceeded the 4KB limit. String measured: {"ARCO_ORIGIN_SECRET":"kept-secret"}';
        $aws->failures['UpdateFunctionConfiguration'] = AwsMocks::error(\Aws\Lambda\Exception\LambdaException::class, 'UpdateFunctionConfiguration', 'InvalidParameterValueException', 400, $message);
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        try {
            $this->prepare($deployer, $this->config(domain: true));
            self::fail('the update failure must stop the deploy');
        } catch (DeployException $e) {
            self::assertSame('deploy.web_update_failed', $e->key);
            self::assertSame(self::WEB, $e->params['function']);
            self::assertStringContainsString('exceeded the 4KB limit', (string) $e->params['reason']);
            self::assertStringNotContainsString('kept-secret', $e->getMessage() . json_encode($e->params));
            self::assertNull($e->getPrevious(), 'the AWS error with the secret is not chained');
        }
    }

    public function test_event_the_secret_is_hidden_from_dumps_and_the_web_zip_is_not_uploaded(): void
    {
        $aws = new FakeEventAws();
        self::existingWeb($aws, live: 3, environment: ['ARCO_ORIGIN_SECRET' => 'kept-secret']);
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config(domain: true);
        $prepared = $this->prepare($deployer, $config);
        $result = $deployer->release($config, $prepared, $this->step());

        self::assertStringNotContainsString('kept-secret', print_r($prepared, true) . print_r($result, true));
        $webZip = 'shop/production/' . str_repeat('a', 64) . '.zip';
        foreach (['HeadObject', 'PutObject'] as $operation) {
            self::assertNotContains($webZip, array_column($aws->paramsOf($operation), 'Key'), 'the web function runs the console zip');
        }
        self::assertNotContains('deploy.step_upload', array_column($this->steps, 0));
    }

    public function test_event_a_failed_undo_is_a_warning_and_the_release_error_wins(): void
    {
        $aws = new FakeEventAws();
        $aws->failures['PutFunctionConcurrency'] = AwsMocks::error(\Aws\Lambda\Exception\LambdaException::class, 'PutFunctionConcurrency', 'InvalidParameterValueException', 400, 'concurrency');
        $aws->failures['DeleteApi'] = AwsMocks::error(\Aws\ApiGatewayV2\Exception\ApiGatewayV2Exception::class, 'DeleteApi', 'AccessDeniedException', 403, 'no delete');
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config(maxInstances: 20);
        $prepared = $this->prepare($deployer, $config);

        try {
            $deployer->release($config, $prepared, $this->step());
            self::fail('the release must fail');
        } catch (\Aws\Lambda\Exception\LambdaException $e) {
            self::assertSame('concurrency', $e->getAwsErrorMessage());
        }
        self::assertContains(['deploy.web_undo_failed', ['function' => self::WEB, 'error' => 'no delete']], $this->steps);
    }

    public function test_event_an_untagged_web_function_with_the_web_name_is_refused_even_with_force(): void
    {
        $aws = new FakeEventAws();
        $aws->webFunctions[self::WEB] = ['tags' => []];
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep(), force: true);

        try {
            $this->prepare($deployer, $this->config());
            self::fail('expected a refusal');
        } catch (DeployException $e) {
            self::assertSame('deploy.web_name_taken', $e->key);
            self::assertSame(['function' => self::WEB], $e->params);
        }
        self::assertSame([], $aws->writes());
    }
}
