<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Deploy;

use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Config\ConfigResolver;
use Multiapi\Arco\Deploy\AwsDeployer;
use Multiapi\Arco\Deploy\DeployException;
use Multiapi\Arco\Deploy\Domains\CloudFrontAccess;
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
    private const CERTIFICATE = 'arn:aws:acm:us-east-1:111111111111:certificate/0a1b2c3d-1111-2222-3333-444455556666';
    private const BUCKET = 'arco-web-assets-shop-production-111111111111';
    private const OURS = ['arco:app' => 'shop', 'arco:environment' => 'production'];
    private const WEB_FUNCTION_ARN = 'arn:aws:lambda:us-east-1:111111111111:web-function:shop-production';

    /** @var list<array{0: string, 1: array<string, string|int>}> */
    private array $steps = [];

    private function config(bool $domain = false, int|false $warm = 5, ?int $maxInstances = null, string $region = 'us-east-1', string $api = 'http', bool $tenants = false): AppConfig
    {
        $app = App::make('shop')->console()->region($region)->web('event', warm: $warm, api: $api);
        if ($domain) {
            $app->domain(['shop.example.com'])->dns(false)->certificate(self::CERTIFICATE);
        }
        if ($tenants) {
            $app->tenantDomains('stores.example.com');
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

    /** A console zip with public/ files, as the deploy builds it. */
    private function consoleWithPublic(): ConsoleArtifacts
    {
        $zip = TempPaths::path('console-', '.zip');
        $archive = new \ZipArchive();
        $archive->open($zip, \ZipArchive::CREATE);
        foreach (['app/public/build/app.js' => 'js', 'app/public/build/app.css' => 'css', 'app/public/favicon.ico' => 'ico', 'app/public/robots.txt' => 'txt', 'app/public/index.php' => '<?php', 'app/artisan' => '<?php'] as $name => $contents) {
            $archive->addFromString($name, $contents);
        }
        $archive->close();
        $binary = (string) TempPaths::file('bin');
        file_put_contents($binary, 'ELF');
        return new ConsoleArtifacts(new Package($zip, str_repeat('c', 64), 7 * 1048576), new ConsoleDownload($binary, (string) hash_file('sha256', $binary), 3, 'runtime/1.13.0-r1/frankenphp'));
    }

    /** The function mode config of shop/production, with or without a domain. */
    private static function functionConfig(bool $domain): AppConfig
    {
        $app = App::make('shop')->console()->region('us-east-1');
        if ($domain) {
            $app->domain(['shop.example.com'])->dns(false)->certificate(self::CERTIFICATE);
        }
        return ConfigResolver::resolve($app->environment('production')->toArray(), 'production');
    }

    /** The Web Function shop/production served in function mode, locked to its distribution. */
    private static function existingWebFunction(FakeEventAws $aws): void
    {
        $aws->webFunctions['shop-production'] = ['tags' => self::OURS, 'policy' => [
            CloudFrontAccess::statement(self::WEB_FUNCTION_ARN . '/endpoint/default', 'arn:aws:cloudfront::111111111111:distribution/E123'),
            ['Sid' => 'PartnerReads', 'Effect' => 'Allow', 'Principal' => ['AWS' => '222222222222'], 'Action' => 'lambda:GetWebFunction', 'Resource' => self::WEB_FUNCTION_ARN],
        ]];
    }

    private static function domainStack(FakeEventAws $aws): void
    {
        $aws->stacks['arco-shop-production'] = ['status' => 'UPDATE_COMPLETE', 'tags' => self::OURS, 'template' => null];
    }

    /** checkOwnership, prepare, assets, release, as the pipeline runs them (with public/ files). */
    private function deployEvent(AwsDeployer $deployer, AppConfig $config): array
    {
        $console = $this->consoleWithPublic();
        $deployer->checkOwnership($config, $this->step());
        $prepared = $deployer->prepare($config, $this->package(), $console, ['APP_ENV' => 'production'], $this->step());
        $deployer->uploadAssets($config, $console, $this->step());
        return [$prepared, $deployer->release($config, $prepared, $this->step())];
    }

    /** The position of the first call of $operation (on $bucket when given), after $after. */
    private static function at(FakeEventAws $aws, string $operation, ?string $bucket = null, int $after = -1): int
    {
        foreach ($aws->calls as $i => $call) {
            if ($i > $after && $call === $operation && ($bucket === null || ($aws->params[$i]['Bucket'] ?? null) === $bucket)) {
                return $i;
            }
        }
        self::fail("no $operation" . ($bucket === null ? '' : " on $bucket") . " after $after in " . implode(', ', $aws->calls));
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

    /** sa-west-1 has no lambda-web API: the deploy's Web Function reads find none there, and no request goes out for them. */
    public function test_event_deploy_in_a_region_without_web_functions_sends_no_lambda_web_call(): void
    {
        $aws = new FakeEventAws();
        $aws->region = 'sa-west-1';
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config(region: 'sa-west-1');

        $prepared = $this->prepare($deployer, $config);
        $result = $deployer->release($config, $prepared, $this->step());
        $deployer->warm($config, $result, $this->step());

        $lambdaWeb = array_values(array_filter($aws->params, fn (array $p) => array_key_exists('functionName', $p) || array_key_exists('resource', $p)));
        self::assertSame([], $lambdaWeb, 'no lambda-web request');
        self::assertInOrder(['CreateFunction', 'PublishVersion', 'Invoke', 'CreateAlias', 'CreateApi', 'CreateIntegration', 'CreateRoute', 'CreateStage'], $aws->calls);
        self::assertSame('1', $aws->functions[self::WEB]['alias']);
        self::assertSame('arn:aws:lambda:sa-west-1:111111111111:function:shop-production-web:live', $aws->paramsOf('CreateIntegration')[0]['IntegrationUri']);
        self::assertSame(['mode' => 'event', 'function' => self::WEB, 'url' => 'https://api1.execute-api.sa-west-1.amazonaws.com'], $result->web);
    }

    /** An emulator's ApiEndpoint has a port (http://<id>.execute-api.<region>.localhost.floci.io:4566): the result, which verification calls, keeps it. */
    public function test_event_deploy_keeps_the_port_of_the_api_endpoint(): void
    {
        $aws = new FakeEventAws();
        $aws->apiEndpointFormat = 'http://%s.execute-api.%s.localhost.floci.io:4566';
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config();

        $prepared = $this->prepare($deployer, $config);
        $result = $deployer->release($config, $prepared, $this->step());

        self::assertSame('api1.execute-api.us-east-1.localhost.floci.io:4566', $result->domainName);
        self::assertSame(['mode' => 'event', 'function' => self::WEB, 'url' => 'http://api1.execute-api.us-east-1.localhost.floci.io:4566'], $result->web);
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

    public function test_event_without_vpc_takes_a_web_function_that_is_in_one_out_of_it(): void
    {
        $aws = new FakeEventAws();
        self::existingWeb($aws, live: 3);
        $aws->functions[self::WEB]['subnets'] = ['subnet-1'];
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config();

        $deployer->release($config, $this->prepare($deployer, $config), $this->step());

        self::assertSame([], $aws->functions[self::WEB]['subnets'], 'the update sent an empty VpcConfig');
    }

    public function test_event_first_deploy_undo_deletes_the_alias_even_when_the_api_cannot_be_deleted(): void
    {
        $aws = new FakeEventAws();
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config();
        $deployer->release($config, $this->prepare($deployer, $config), $this->step());
        $aws->failures['DeleteApi'] = AwsMocks::error(\Aws\ApiGatewayV2\Exception\ApiGatewayV2Exception::class, 'DeleteApi', 'AccessDeniedException', 403, 'no delete');

        try {
            $deployer->rollback($config, null);
            self::fail('the API error is reported');
        } catch (\Aws\ApiGatewayV2\Exception\ApiGatewayV2Exception $e) {
            self::assertSame('no delete', $e->getAwsErrorMessage());
        }

        self::assertNull($aws->functions[self::WEB]['alias'], 'no live alias on the unverified version');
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

    public function test_event_with_domain_uploads_assets_then_stack_then_bucket_policy(): void
    {
        $aws = new FakeEventAws();
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config(domain: true);

        [$prepared, $result] = $this->deployEvent($deployer, $config);
        self::assertNotContains('CreateStack', $aws->calls, 'no CloudFront before the deploy is verified');
        // The Laravel preset's /build/* is ignored: the S3 route serves it.
        $result = $deployer->attachDomains($config, $result, ['/build/*'], $this->step(), '/up');
        $deployer->prune($config, $prepared, $this->step());

        $lastUpload = self::at($aws, 'PutObject', self::BUCKET);
        foreach (array_keys($aws->calls) as $i) {
            if ($aws->calls[$i] === 'PutObject' && ($aws->params[$i]['Bucket'] ?? null) === self::BUCKET && ! str_starts_with((string) $aws->params[$i]['Key'], '.arco/')) {
                $lastUpload = $i;
            }
        }
        self::assertLessThan($lastUpload, self::at($aws, 'CreateBucket', self::BUCKET));
        self::assertLessThan(self::at($aws, 'CreateAlias'), $lastUpload, 'the files are there before live moves');
        self::assertLessThan(self::at($aws, 'PutBucketPolicy', self::BUCKET), self::at($aws, 'CreateStack'), 'the bucket policy names the distribution the stack made');
        self::assertSame(['build/app.js', 'build/app.css', 'favicon.ico', 'robots.txt', '.arco/manifest.json'], array_keys($aws->buckets[self::BUCKET]['objects']), 'no index.php, no artisan');
        self::assertSame(['build/app.js', 'build/app.css', 'favicon.ico', 'robots.txt'], json_decode($aws->buckets[self::BUCKET]['objects']['.arco/manifest.json'], true)['current']);
        self::assertSame(['arco:app' => 'shop', 'arco:environment' => 'production', 'arco:managed' => 'web-assets'], $aws->buckets[self::BUCKET]['tags']);
        self::assertContains(['deploy.step_web_assets', ['count' => 4]], $this->steps);

        $policy = json_decode((string) $aws->buckets[self::BUCKET]['policy'], true);
        self::assertSame(['StringEquals' => ['AWS:SourceArn' => 'arn:aws:cloudfront::111111111111:distribution/E123']], $policy['Statement'][1]['Condition']);

        $secret = (string) $result->originSecret;
        self::assertSame(64, strlen($secret));
        $template = json_decode((string) $aws->stacks['arco-shop-production']['template'], true);
        $distribution = $template['Resources']['Distribution']['Properties']['DistributionConfig'];
        [$api, $assets] = $distribution['Origins'];
        self::assertSame('arco-web', $api['Id']);
        self::assertSame('api1.execute-api.us-east-1.amazonaws.com', $api['DomainName']);
        self::assertSame([['HeaderName' => 'x-arco-origin', 'HeaderValue' => $secret]], $api['OriginCustomHeaders']);
        self::assertArrayNotHasKey('OriginAccessControlId', $api, 'API Gateway takes no origin access control');
        self::assertSame(30, $api['CustomOriginConfig']['OriginReadTimeout'], 'timeout 28 + 2');
        self::assertSame(self::BUCKET . '.s3.us-east-1.amazonaws.com', $assets['DomainName']);
        self::assertSame(['Fn::GetAtt' => ['OriginAccessS3', 'Id']], $assets['OriginAccessControlId']);
        self::assertArrayNotHasKey('OriginAccess', $template['Resources'], 'no Web Function access control');
        self::assertSame('arco-web', $distribution['DefaultCacheBehavior']['TargetOriginId']);
        $patterns = array_column($distribution['CacheBehaviors'], 'PathPattern');
        self::assertSame(['/build/*', '/favicon.ico', '/robots.txt'], $patterns);
        self::assertSame($patterns, array_values(array_unique($patterns)), 'CloudFront refuses two behaviors with one path pattern');
        self::assertSame(['arco-assets'], array_values(array_unique(array_column($distribution['CacheBehaviors'], 'TargetOriginId'))));
        self::assertSame(['shop.example.com'], $result->domains);

        self::assertStringNotContainsString($secret, json_encode($this->steps, JSON_THROW_ON_ERROR), 'the secret is never a step parameter');
        self::assertNotContains('GetDistribution', $aws->calls, 'no switch, no wait');
        self::assertSame([], array_values(array_intersect($aws->calls, ['DeleteWebFunction', 'DeleteBucket', 'DeleteApi'])));
    }

    /** @param list<array<string, mixed>> $answers */
    private static function dnsAnswer(string $name, int $type, array $answers = [], int $status = 0): \GuzzleHttp\Psr7\Response
    {
        return new \GuzzleHttp\Psr7\Response(200, [], json_encode(['Status' => $status, 'TC' => false, 'Question' => [['name' => "$name.", 'type' => $type]]] + ($answers === [] ? [] : ['Answer' => $answers]), JSON_THROW_ON_ERROR));
    }

    /**
     * Public DNS for a tenant target made by hand, answering by query: example.com is the zone, and the target
     * stores.example.com is free for the preflight and the deploy's own check, then published (the CNAME read after the stack, or
     * from the start with $published).
     */
    private static function tenantDns(bool $published = false): \GuzzleHttp\Client
    {
        $cnameReads = 0;
        $handler = function (\Psr\Http\Message\RequestInterface $request) use (&$cnameReads, $published): \GuzzleHttp\Promise\PromiseInterface {
            parse_str($request->getUri()->getQuery(), $query);
            $name = (string) $query['name'];
            $type = ['SOA' => 6, 'CNAME' => 5, 'A' => 1, 'AAAA' => 28][(string) $query['type']];
            $answers = [];
            if ($name === 'example.com' && $type === 6) {
                $answers = [['name' => 'example.com.', 'type' => 6, 'TTL' => 3600, 'data' => 'ns.example.com. hostmaster.example.com. 1 3600 600 86400 300']];
            } elseif ($name === 'stores.example.com' && $type === 5 && ($published || $cnameReads++ >= 2)) {
                $answers = [['name' => 'stores.example.com.', 'type' => 5, 'TTL' => 300, 'data' => 'd222.cloudfront.net.']];
            }
            return \GuzzleHttp\Promise\Create::promiseFor(self::dnsAnswer($name, $type, $answers, $answers === [] && $name !== 'example.com' ? 3 : 0));
        };
        return new \GuzzleHttp\Client(['handler' => \GuzzleHttp\HandlerStack::create($handler)]);
    }

    private static function mediatorRuntime(): string
    {
        $dir = TempPaths::path('mediator-runtime-');
        mkdir($dir . '/lib/tenants', 0777, true);
        file_put_contents($dir . '/tenant-domains.js', 'exports.handler = async () => ({});');
        file_put_contents($dir . '/lib/tenants/public_suffix_list.dat', "com\n");
        return $dir;
    }

    public function test_event_with_tenant_domains_puts_the_tenant_distribution_on_the_rest_api_with_the_origin_secret(): void
    {
        $aws = new FakeEventAws();
        $aws->region = 'sa-west-1';
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep(), http: self::tenantDns(), tenantRuntimeDir: self::mediatorRuntime());
        $config = $this->config(domain: true, region: 'sa-west-1', api: 'rest', tenants: true);

        [$prepared, $result] = $this->deployEvent($deployer, $config);
        $result = $deployer->attachDomains($config, $result, ['/build/*'], $this->step(), '/up');
        $deployer->prune($config, $prepared, $this->step());

        $secret = (string) $result->originSecret;
        $template = json_decode((string) $aws->stacks['arco-shop-production-tenants']['template'], true);
        $distribution = $template['Resources']['Distribution']['Properties']['DistributionConfig'];
        self::assertSame('tenant-only', $distribution['ConnectionMode']);
        [$api, $assets] = $distribution['Origins'];
        self::assertSame('rest1.execute-api.sa-west-1.amazonaws.com', $api['DomainName']);
        self::assertSame('/live', $api['OriginPath']);
        self::assertSame([['HeaderName' => 'x-arco-origin', 'HeaderValue' => $secret]], $api['OriginCustomHeaders'], 'the same secret as the domain() distribution');
        self::assertArrayNotHasKey('OriginAccessControlId', $api);
        self::assertSame(self::BUCKET . '.s3.sa-west-1.amazonaws.com', $assets['DomainName']);
        self::assertSame(['/build/*', '/favicon.ico', '/robots.txt'], array_column($distribution['CacheBehaviors'], 'PathPattern'));
        self::assertSame('stores.example.com', $template['Outputs']['Target']['Value']);
        self::assertStringNotContainsString('storage-', (string) $aws->stacks['arco-shop-production-tenants']['template']);

        $policy = json_decode((string) $aws->buckets[self::BUCKET]['policy'], true);
        self::assertSame(['StringEquals' => ['AWS:SourceArn' => ['arn:aws:cloudfront::111111111111:distribution/E123', 'arn:aws:cloudfront::111111111111:distribution/ETENANT']]], $policy['Statement'][1]['Condition'], 'both distributions read the files');
        self::assertLessThan(self::at($aws, 'CreateFunction', after: self::at($aws, 'CreateStack', after: self::at($aws, 'CreateStack'))), self::at($aws, 'PutBucketPolicy', self::BUCKET, self::at($aws, 'CreateStack', after: self::at($aws, 'CreateStack'))), 'the bucket allows the tenant distribution before the mediator can add a tenant');

        $mediator = $aws->functions['shop-production-tenants'] ?? self::fail('the mediator was not deployed');
        self::assertSame('ETENANT', $mediator['environment']['ARCO_TENANT_DISTRIBUTION_ID']);
        self::assertNotContains('PutResourcePolicy', $aws->calls, 'no Web Function to open to the tenant distribution');
        self::assertContains(['domains.step_tenant_distribution', ['stack' => 'arco-shop-production-tenants']], $this->steps);
        self::assertContains(['deploy.step_tenant_mediator', ['function' => 'shop-production-tenants', 'role' => 'arco-shop-production-tenants']], $this->steps);
        self::assertStringNotContainsString($secret, json_encode($this->steps, JSON_THROW_ON_ERROR), 'the secret is never a step parameter');
    }

    public function test_event_with_tenant_domains_allows_an_existing_tenant_distribution_before_the_stacks_change(): void
    {
        $aws = new FakeEventAws();
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep(), http: self::tenantDns(published: true), tenantRuntimeDir: self::mediatorRuntime());
        $config = $this->config(domain: true, tenants: true);
        self::domainStack($aws);
        $aws->stacks['arco-shop-production-tenants'] = ['status' => 'UPDATE_COMPLETE', 'tags' => self::OURS, 'template' => json_encode(['Outputs' => ['Target' => ['Value' => 'stores.example.com']]])];

        [, $result] = $this->deployEvent($deployer, $config);
        $deployer->attachDomains($config, $result, [], $this->step(), '/up');

        $policies = array_values(array_filter($aws->paramsOf('PutBucketPolicy'), static fn (array $call): bool => $call['Bucket'] === self::BUCKET));
        $policy = json_decode((string) $policies[0]['Policy'], true);
        self::assertSame(['arn:aws:cloudfront::111111111111:distribution/E123', 'arn:aws:cloudfront::111111111111:distribution/ETENANT'], $policy['Statement'][1]['Condition']['StringEquals']['AWS:SourceArn'], 'an update must not cut the tenants off the files');
        self::assertLessThan(self::at($aws, 'UpdateStack'), self::at($aws, 'PutBucketPolicy', self::BUCKET));
        self::assertLessThan(self::at($aws, 'CreateChangeSet'), self::at($aws, 'PutBucketPolicy', self::BUCKET));
        self::assertNotContains('CreateStack', $aws->calls);
    }

    public function test_event_with_a_rest_api_and_a_domain_puts_the_stage_in_the_origin_path(): void
    {
        $aws = new FakeEventAws();
        $aws->region = 'sa-west-1';
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config(domain: true, region: 'sa-west-1', api: 'rest');

        [$prepared, $result] = $this->deployEvent($deployer, $config);
        self::assertSame('https://rest1.execute-api.sa-west-1.amazonaws.com/live', $result->url(), 'the /up check goes through the stage');
        $result = $deployer->attachDomains($config, $result, ['/build/*'], $this->step(), '/up');
        $deployer->prune($config, $prepared, $this->step());

        $template = json_decode((string) $aws->stacks['arco-shop-production']['template'], true);
        $api = $template['Resources']['Distribution']['Properties']['DistributionConfig']['Origins'][0];
        self::assertSame('arco-web', $api['Id']);
        self::assertSame('rest1.execute-api.sa-west-1.amazonaws.com', $api['DomainName'], 'the host only: CloudFront refuses a path in DomainName');
        self::assertSame('/live', $api['OriginPath'], 'the viewer\'s /foo reaches the REST API as /live/foo');
        self::assertSame([['HeaderName' => 'x-arco-origin', 'HeaderValue' => (string) $result->originSecret]], $api['OriginCustomHeaders']);
        self::assertSame(['shop.example.com'], $result->domains);
        self::assertNotContains('CreateApi', $aws->calls, 'no HTTP API in a REST API environment');
    }

    public function test_event_with_an_http_api_and_a_domain_has_no_origin_path(): void
    {
        $aws = new FakeEventAws();
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config(domain: true);

        [, $result] = $this->deployEvent($deployer, $config);
        $deployer->attachDomains($config, $result, [], $this->step(), '/up');
        $template = json_decode((string) $aws->stacks['arco-shop-production']['template'], true);
        self::assertArrayNotHasKey('OriginPath', $template['Resources']['Distribution']['Properties']['DistributionConfig']['Origins'][0]);
    }

    /** A CloudFront origin domain carries no port: an emulator's endpoint keeps it in the result, not in the origin. */
    public function test_event_with_a_domain_gives_cloudfront_the_api_host_without_its_port(): void
    {
        $aws = new FakeEventAws();
        $aws->apiEndpointFormat = 'http://%s.execute-api.%s.localhost.floci.io:4566';
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config(domain: true);

        [, $result] = $this->deployEvent($deployer, $config);
        self::assertSame('api1.execute-api.us-east-1.localhost.floci.io:4566', $result->domainName);
        $deployer->attachDomains($config, $result, [], $this->step(), '/up');
        $template = json_decode((string) $aws->stacks['arco-shop-production']['template'], true);
        $api = $template['Resources']['Distribution']['Properties']['DistributionConfig']['Origins'][0];
        self::assertSame('api1.execute-api.us-east-1.localhost.floci.io', $api['DomainName']);
        self::assertArrayNotHasKey('OriginPath', $api);
    }

    public function test_event_without_domain_has_no_bucket(): void
    {
        $aws = new FakeEventAws();
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config();

        [$prepared, $result] = $this->deployEvent($deployer, $config);
        $deployer->switchWeb($config, $result, $this->step());
        $deployer->prune($config, $prepared, $this->step());

        foreach ($aws->params as $params) {
            self::assertStringNotContainsString('-assets-', (string) ($params['Bucket'] ?? ''), 'no assets bucket: the loop serves public/');
        }
        self::assertSame([], $aws->buckets);
        self::assertNotContains('deploy.step_web_assets', array_column($this->steps, 0));
        self::assertNotContains('deploy.step_web_switch', array_column($this->steps, 0));
    }

    public function test_event_a_foreign_assets_bucket_is_refused_before_any_change(): void
    {
        $aws = new FakeEventAws();
        $aws->buckets[self::BUCKET] = ['tags' => ['arco:app' => 'shop', 'arco:environment' => 'staging', 'arco:managed' => 'web-assets'], 'objects' => [], 'policy' => null];
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep(), force: true);

        try {
            $deployer->checkOwnership($this->config(domain: true), $this->step());
            self::fail('expected a refusal');
        } catch (DeployException $e) {
            self::assertSame('deploy.web_assets_not_owned', $e->key);
            self::assertSame(['bucket' => self::BUCKET], $e->params);
        }
        self::assertSame([], $aws->writes());
    }

    public function test_switch_function_to_event_with_domain_revokes_after_deployed(): void
    {
        $aws = new FakeEventAws();
        self::existingWebFunction($aws);
        self::domainStack($aws);
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config(domain: true);

        [, $result] = $this->deployEvent($deployer, $config);
        $result = $deployer->attachDomains($config, $result, [], $this->step(), '/up');
        self::assertNotContains('DeleteWebFunction', $aws->calls, 'the Web Function serves until the switch is safe');
        $deployer->switchWeb($config, $result, $this->step());

        $update = self::at($aws, 'UpdateStack');
        self::assertLessThan($update, self::at($aws, 'PutBucketPolicy', self::BUCKET), 'the edges that take the new routes can read the bucket at once');
        $deployed = self::at($aws, 'GetDistribution', after: $update);
        $revoked = self::at($aws, 'PutResourcePolicy', after: $deployed);
        self::at($aws, 'DeleteWebFunction', after: $revoked);
        self::assertSame('PartnerReads', json_decode((string) $aws->paramsOf('PutResourcePolicy')[0]['policy'], true)['Statement'][0]['Sid'], 'only Arco\'s statement goes');
        self::assertArrayNotHasKey('shop-production', $aws->webFunctions);
        self::assertContains(['deploy.step_web_switch', ['from' => 'function', 'to' => 'event']], $this->steps);
        self::assertNotContains('deploy.web_url_changed', array_column($this->steps, 0), 'the domain keeps its address');
    }

    public function test_switch_waits_for_the_distribution_and_deletes_nothing_while_it_deploys(): void
    {
        $aws = new FakeEventAws();
        self::existingWebFunction($aws);
        self::domainStack($aws);
        $aws->distributionStatus = 'InProgress';
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config(domain: true);

        [, $result] = $this->deployEvent($deployer, $config);
        $result = $deployer->attachDomains($config, $result, [], $this->step(), '/up');
        try {
            $deployer->switchWeb($config, $result, $this->step());
            self::fail('a distribution that never deploys must stop the switch');
        } catch (DeployException $e) {
            self::assertSame('deploy.timeout', $e->key);
        }

        self::assertArrayHasKey('shop-production', $aws->webFunctions);
        self::assertSame([], array_values(array_intersect($aws->calls, ['PutResourcePolicy', 'DeleteResourcePolicy', 'DeleteWebFunction'])));
    }

    public function test_switch_failure_before_origin_switch_deletes_nothing(): void
    {
        $aws = new FakeEventAws();
        self::existingWebFunction($aws);
        self::domainStack($aws);
        $aws->failures['UpdateStack'] = AwsMocks::error(\Aws\CloudFormation\Exception\CloudFormationException::class, 'UpdateStack', 'AccessDenied', 403, 'not authorized');
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config(domain: true);

        [, $result] = $this->deployEvent($deployer, $config);
        try {
            $deployer->attachDomains($config, $result, [], $this->step(), '/up');
            self::fail('the stack failure must stop the deploy');
        } catch (\Aws\CloudFormation\Exception\CloudFormationException) {
        }

        self::assertArrayHasKey('shop-production', $aws->webFunctions);
        self::assertCount(2, $aws->webFunctions['shop-production']['policy'] ?? [], 'CloudFront keeps its access to the Web Function');
        self::assertSame([], array_values(array_intersect($aws->calls, ['PutResourcePolicy', 'DeleteResourcePolicy', 'DeleteWebFunction'])));
        // Written before the update (harmless: the old routes never ask the bucket), never more than the existing distribution.
        self::assertStringContainsString('distribution/E123', (string) $aws->buckets[self::BUCKET]['policy']);
    }

    public function test_switch_without_domain_warns_url_changed(): void
    {
        $aws = new FakeEventAws();
        $aws->webFunctions['shop-production'] = ['tags' => self::OURS];
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config();

        [, $result] = $this->deployEvent($deployer, $config);
        self::assertNotContains('DeleteWebFunction', $aws->calls);
        $deployer->switchWeb($config, $result, $this->step());

        self::assertArrayNotHasKey('shop-production', $aws->webFunctions);
        self::assertNotContains('GetDistribution', $aws->calls);
        self::assertContains(['deploy.step_web_switch', ['from' => 'function', 'to' => 'event']], $this->steps);
        self::assertContains(['deploy.web_url_changed', ['from' => 'https://abc.lambda-web.us-east-1.on.aws', 'to' => 'https://api1.execute-api.us-east-1.amazonaws.com']], $this->steps);
        self::assertContains('deploy.web_url_changed', \Multiapi\Arco\Cli\StepPrinter::WARNINGS);
    }

    public function test_switch_function_to_event_is_refused_when_domain_left_with_its_stack(): void
    {
        $aws = new FakeEventAws();
        self::existingWebFunction($aws);
        self::domainStack($aws);
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        try {
            $deployer->checkOwnership($this->config(), $this->step());
            self::fail('expected a refusal');
        } catch (DeployException $e) {
            self::assertSame('deploy.web_switch_domain_left', $e->key);
            self::assertSame(['stack' => 'arco-shop-production', 'from' => 'function', 'to' => 'event'], $e->params);
        }
        self::assertSame([], $aws->writes());
    }

    public function test_switch_never_takes_over_a_foreign_web_function_even_with_force(): void
    {
        $aws = new FakeEventAws();
        $aws->webFunctions['shop-production'] = ['tags' => ['arco:app' => 'shop', 'arco:environment' => 'staging']];
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep(), force: true);

        try {
            $deployer->checkOwnership($this->config(), $this->step());
            self::fail('expected a refusal');
        } catch (DeployException $e) {
            self::assertSame('deploy.not_owned', $e->key);
            self::assertSame('shop-production', $e->params['resource']);
        }
        self::assertSame([], $aws->writes());
    }

    /** What event mode left in shop/production: the web function, the API, the warm-up rule and the assets bucket. */
    private static function eventLeftovers(FakeEventAws $aws, array $tags = self::OURS): void
    {
        $aws->functions[self::WEB] = ['tags' => $tags, 'description' => 'Arco web function (Arco 1.0.0)', 'versions' => 3, 'alias' => '3', 'environment' => [], 'concurrency' => null];
        $aws->apis['shop-production'] = ['id' => 'api9', 'tags' => $tags];
        $aws->rules['arco-shop-production-web-warm'] = ['description' => WarmRule::MARKER, 'tags' => $tags];
        $aws->buckets[self::BUCKET] = ['tags' => $tags + ['arco:managed' => 'web-assets'], 'objects' => ['build/app.js' => 'js'], 'policy' => null];
    }

    public function test_switch_event_to_function_cleans_up_after_verify(): void
    {
        $aws = new FakeEventAws();
        self::eventLeftovers($aws);
        self::domainStack($aws);
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        $deployer->switchWeb(self::functionConfig(domain: true), new DeployResult('abc.lambda-web.us-east-1.on.aws', 'rev-2', null, 'b', 'k', ['shop.example.com']), $this->step());

        $deployed = self::at($aws, 'GetDistribution');
        $rule = self::at($aws, 'DeleteRule', after: $deployed);
        $api = self::at($aws, 'DeleteApi', after: $rule);
        $bucket = self::at($aws, 'DeleteBucket', self::BUCKET, after: $api);
        self::at($aws, 'DeleteFunction', after: $bucket);
        self::assertSame([], [...$aws->functions, ...$aws->apis, ...$aws->rules, ...$aws->buckets]);
        self::assertContains(['deploy.step_web_switch', ['from' => 'event', 'to' => 'function']], $this->steps);
        self::assertNotContains('deploy.web_url_changed', array_column($this->steps, 0));
    }

    public function test_switch_event_to_function_without_domain_warns_url_changed(): void
    {
        $aws = new FakeEventAws();
        self::eventLeftovers($aws);
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        $deployer->switchWeb(self::functionConfig(domain: false), new DeployResult('abc.lambda-web.us-east-1.on.aws', 'rev-2', null, 'b', 'k'), $this->step());

        self::assertSame([], [...$aws->functions, ...$aws->apis, ...$aws->rules, ...$aws->buckets]);
        self::assertNotContains('GetDistribution', $aws->calls);
        self::assertContains(['deploy.web_url_changed', ['from' => 'https://api9.execute-api.us-east-1.amazonaws.com', 'to' => 'https://abc.lambda-web.us-east-1.on.aws']], $this->steps);
    }

    public function test_switch_event_to_function_leaves_what_is_not_this_environments(): void
    {
        $aws = new FakeEventAws();
        self::eventLeftovers($aws, ['arco:app' => 'shop', 'arco:environment' => 'staging']);
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        $deployer->switchWeb(self::functionConfig(domain: false), new DeployResult('abc.lambda-web.us-east-1.on.aws', 'rev-2', null, 'b', 'k'), $this->step());

        self::assertSame([], $aws->writes(), 'not ours: nothing is deleted');
        self::assertSame([], $this->steps);
    }

    public function test_switch_event_to_function_keeps_the_event_resources_while_a_left_domain_stack_serves_them(): void
    {
        $aws = new FakeEventAws();
        self::eventLeftovers($aws);
        self::domainStack($aws);
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        $deployer->switchWeb(self::functionConfig(domain: false), new DeployResult('abc.lambda-web.us-east-1.on.aws', 'rev-2', null, 'b', 'k'), $this->step());

        self::assertSame([], $aws->writes());
        self::assertContains(['deploy.web_switch_kept', ['from' => 'event', 'to' => 'function', 'stack' => 'arco-shop-production']], $this->steps);
        self::assertContains('deploy.web_switch_kept', \Multiapi\Arco\Cli\StepPrinter::WARNINGS);
    }

    public function test_switch_skips_a_web_function_that_is_not_tagged_and_says_so(): void
    {
        $aws = new FakeEventAws();
        $aws->webFunctions['shop-production'] = ['tags' => []];
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        $deployer->switchWeb($this->config(), new DeployResult('api1.execute-api.us-east-1.amazonaws.com', '1', null, 'b', 'k', web: ['mode' => 'event', 'function' => self::WEB, 'url' => 'https://api1.execute-api.us-east-1.amazonaws.com']), $this->step());

        self::assertArrayHasKey('shop-production', $aws->webFunctions);
        self::assertContains(['deploy.web_switch_skipped', ['function' => 'shop-production']], $this->steps);
        self::assertContains('deploy.web_switch_skipped', \Multiapi\Arco\Cli\StepPrinter::WARNINGS);
    }

    public function test_function_mode_a_failed_lookup_of_the_event_function_is_its_own_warning(): void
    {
        $aws = new FakeEventAws();
        $aws->failures['GetFunctionConfiguration'] = AwsMocks::error(\Aws\Lambda\Exception\LambdaException::class, 'GetFunctionConfiguration', 'ThrottlingException', 429, 'Rate exceeded');
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        $deployer->switchWeb(self::functionConfig(domain: false), new DeployResult('abc.lambda-web.us-east-1.on.aws', 'rev-2', null, 'b', 'k'), $this->step());

        self::assertSame([['deploy.web_switch_unchecked', ['function' => self::WEB, 'error' => 'Rate exceeded']]], $this->steps);
        self::assertContains('deploy.web_switch_unchecked', \Multiapi\Arco\Cli\StepPrinter::WARNINGS);
        self::assertSame([], $aws->writes());
    }

    public function test_switch_an_unreadable_domain_stack_keeps_the_web_function(): void
    {
        $aws = new FakeEventAws();
        $aws->webFunctions['shop-production'] = ['tags' => self::OURS];
        $aws->failures['DescribeStacks'] = AwsMocks::error(\Aws\CloudFormation\Exception\CloudFormationException::class, 'DescribeStacks', 'AccessDenied', 403, 'not authorized');
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config();

        [, $result] = $this->deployEvent($deployer, $config);
        $deployer->switchWeb($config, $result, $this->step());

        self::assertArrayHasKey('shop-production', $aws->webFunctions, 'a left distribution may still serve it');
        self::assertContains(['deploy.web_switch_stack_unreadable', ['stack' => 'arco-shop-production', 'function' => 'shop-production', 'error' => 'not authorized']], $this->steps);
        self::assertContains('deploy.web_switch_stack_unreadable', \Multiapi\Arco\Cli\StepPrinter::WARNINGS);
    }

    public function test_an_unfinished_switch_keeps_the_connector_the_web_function_pins(): void
    {
        $aws = new FakeEventAws();
        $aws->webFunctions['shop-production'] = ['tags' => self::OURS];
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = $this->config();
        $deployer->checkOwnership($config, $this->step());

        // switchWeb() did not delete the Web Function (it failed or did not run): its revision still pins the connector.
        $deployer->prune($config, new PreparedDeploy('4', '3', 'b', 'k', null, null, leftoverConnector: true), $this->step());

        self::assertSame([], array_values(array_filter($aws->calls, fn (string $call) => str_contains($call, 'NetworkConnector'))));
    }

    public function test_remove_event_order(): void
    {
        $aws = new FakeEventAws();
        self::eventLeftovers($aws);
        $aws->functions['shop-production-console'] = ['tags' => self::OURS, 'description' => 'Arco console function (Arco 1.0.0)', 'versions' => 1, 'alias' => '1', 'environment' => [], 'concurrency' => null];
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        $deployer->remove($this->config(), $this->step());

        $rule = self::at($aws, 'DeleteRule');
        $api = self::at($aws, 'DeleteApi', after: $rule);
        $web = self::at($aws, 'DeleteFunction', after: $api);
        self::assertSame(self::WEB, $aws->params[$web]['FunctionName']);
        $bucket = self::at($aws, 'DeleteBucket', self::BUCKET, after: $web);
        $console = self::at($aws, 'DeleteFunction', after: $bucket);
        self::assertSame('shop-production-console', $aws->params[$console]['FunctionName']);
        self::assertSame([], [...$aws->functions, ...$aws->apis, ...$aws->rules, ...$aws->buckets], 'everything of event mode is gone');
        self::assertSame([
            ['remove.step_web', ['name' => 'arco-shop-production-web-warm']],
            ['remove.step_web', ['name' => 'shop-production (HTTP API)']],
            ['remove.step_web', ['name' => self::WEB]],
            ['remove.step_web', ['name' => self::BUCKET]],
        ], array_values(array_filter($this->steps, fn (array $step) => $step[0] === 'remove.step_web')));
        self::assertNotContains('DeleteWebFunction', $aws->calls, 'no Web Function to delete in event mode');
        self::assertNotContains('remove.step_function', array_column($this->steps, 0));
        self::assertSame([], array_values(array_filter(array_column($this->steps, 0), fn (string $key) => str_contains($key, 'failed') || str_contains($key, 'unchecked'))), 'a clean remove');
    }

    public function test_remove_event_with_nothing_of_event_mode_left_deletes_none_of_it(): void
    {
        $aws = new FakeEventAws();
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        $deployer->remove($this->config(), $this->step());

        self::assertSame([], array_values(array_intersect($aws->calls, ['DeleteRule', 'DeleteApi', 'DeleteBucket'])));
        self::assertNotContains('remove.step_web', array_column($this->steps, 0));
    }

    /** @return iterable<string, array{0: \Closure(FakeEventAws): void, 1: string, 2: string}> */
    public static function foreignEventResources(): iterable
    {
        $staging = ['arco:app' => 'shop', 'arco:environment' => 'staging'];
        yield 'api' => [fn (FakeEventAws $aws) => $aws->apis['shop-production']['tags'] = $staging, 'remove.not_owned', 'shop-production (HTTP API)'];
        yield 'untagged api' => [fn (FakeEventAws $aws) => $aws->apis['shop-production']['tags'] = [], 'remove.untagged_resource', 'shop-production (HTTP API)'];
        yield 'rule' => [fn (FakeEventAws $aws) => $aws->rules['arco-shop-production-web-warm']['tags'] = $staging, 'remove.not_owned', 'arco-shop-production-web-warm'];
        yield 'function' => [fn (FakeEventAws $aws) => $aws->functions[self::WEB]['tags'] = $staging, 'remove.not_owned', self::WEB];
        yield 'bucket' => [fn (FakeEventAws $aws) => $aws->buckets[self::BUCKET]['tags'] = $staging + ['arco:managed' => 'web-assets'], 'remove.not_owned', self::BUCKET];
        yield 'web function at -web' => [fn (FakeEventAws $aws) => $aws->webFunctions[self::WEB] = ['tags' => ['arco:app' => 'shop', 'arco:environment' => 'production-web']], 'remove.not_owned', self::WEB];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('foreignEventResources')]
    public function test_remove_event_refuses_a_foreign_resource_before_any_change(\Closure $foreign, string $key, string $resource): void
    {
        $aws = new FakeEventAws();
        self::eventLeftovers($aws);
        $foreign($aws);
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        try {
            $deployer->remove($this->config(), $this->step());
            self::fail('expected a refusal');
        } catch (DeployException $e) {
            self::assertSame($key, $e->key);
            self::assertSame($resource, $e->params['resource']);
        }
        self::assertSame([], $aws->writes(), 'nothing deleted');
    }

    public function test_describe_event_reads_the_web_function_and_its_api(): void
    {
        $aws = new FakeEventAws();
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        self::assertNull($deployer->describe($this->config()), 'nothing deployed');

        self::existingWeb($aws, live: 3);
        $status = $deployer->describe($this->config());

        self::assertNotNull($status);
        self::assertSame(self::WEB, $status->functionName);
        self::assertSame('Active', $status->state);
        self::assertSame('api9.execute-api.us-east-1.amazonaws.com', $status->domainName);
        self::assertSame('3', $status->activeRevisionId);
        self::assertSame([], $aws->writes());
        self::assertSame('https://api9.execute-api.us-east-1.amazonaws.com', $deployer->webUrl($this->config()));
    }

    public function test_web_url_in_function_mode_is_the_web_functions_endpoint(): void
    {
        $aws = new FakeEventAws();
        $aws->webFunctions['shop-production'] = ['tags' => self::OURS];
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        self::assertSame('https://abc.lambda-web.us-east-1.on.aws', $deployer->webUrl(self::functionConfig(false)));
        unset($aws->webFunctions['shop-production']);
        self::assertNull($deployer->webUrl(self::functionConfig(false)));
    }

    public function test_function_mode_remove_cleans_up_event_leftovers(): void
    {
        $aws = new FakeEventAws();
        self::eventLeftovers($aws);
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        $deployer->remove(self::functionConfig(false), $this->step());

        $rule = self::at($aws, 'DeleteRule');
        $api = self::at($aws, 'DeleteApi', after: $rule);
        $web = self::at($aws, 'DeleteFunction', after: $api);
        self::assertSame(self::WEB, $aws->params[$web]['FunctionName']);
        $bucket = self::at($aws, 'DeleteBucket', self::BUCKET, after: $web);
        self::at($aws, 'DeleteRole', after: $bucket);
        self::assertSame([], [...$aws->functions, ...$aws->apis, ...$aws->rules, ...$aws->buckets]);
        self::assertContains(['remove.step_function', ['function' => 'shop-production']], $this->steps, 'function mode as today');
    }

    public function test_function_mode_remove_without_event_leftovers_makes_no_event_call(): void
    {
        $aws = new FakeEventAws();
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        $deployer->remove(self::functionConfig(false), $this->step());

        self::assertSame([], array_values(array_intersect($aws->calls, ['GetApis', 'HeadBucket', 'GetBucketTagging'])));
        self::assertNotContains('arco-shop-production-web-warm', array_map(fn (array $p) => $p['Name'] ?? null, $aws->params));
    }

    public function test_function_mode_remove_refuses_a_foreign_event_leftover_before_any_change(): void
    {
        $aws = new FakeEventAws();
        self::eventLeftovers($aws);
        $aws->apis['shop-production']['tags'] = ['arco:app' => 'shop', 'arco:environment' => 'staging'];
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        try {
            $deployer->remove(self::functionConfig(false), $this->step());
            self::fail('expected a refusal');
        } catch (DeployException $e) {
            self::assertSame('remove.not_owned', $e->key);
            self::assertSame('shop-production (HTTP API)', $e->params['resource']);
        }
        self::assertSame([], $aws->writes());
    }

    public function test_event_mode_remove_deletes_a_web_function_left_by_function_mode(): void
    {
        $aws = new FakeEventAws();
        self::eventLeftovers($aws);
        $aws->webFunctions['shop-production'] = ['tags' => self::OURS];
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        $deployer->remove($this->config(), $this->step());

        self::assertArrayNotHasKey('shop-production', $aws->webFunctions);
        self::assertContains(['remove.step_function', ['function' => 'shop-production']], $this->steps);
        self::assertSame([], [...$aws->functions, ...$aws->apis, ...$aws->rules, ...$aws->buckets]);

        // Another environment's Web Function by that name is refused before any change.
        $aws = new FakeEventAws();
        self::eventLeftovers($aws);
        $aws->webFunctions['shop-production'] = ['tags' => ['arco:app' => 'shop', 'arco:environment' => 'staging']];
        try {
            (new AwsDeployer($aws->clients(), AwsMocks::noSleep()))->remove($this->config(), $this->step());
            self::fail('expected a refusal');
        } catch (DeployException $e) {
            self::assertSame('remove.not_owned', $e->key);
        }
        self::assertSame([], $aws->writes());
    }

    public function test_remove_event_unreadable_api_is_a_remove_key(): void
    {
        $aws = new FakeEventAws();
        self::eventLeftovers($aws);
        $aws->failures['GetApis'] = AwsMocks::error(\Aws\ApiGatewayV2\Exception\ApiGatewayV2Exception::class, 'GetApis', 'AccessDeniedException', 403, 'not authorized');
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        try {
            $deployer->remove($this->config(), $this->step());
            self::fail('expected a refusal');
        } catch (DeployException $e) {
            self::assertSame('remove.tags_unreadable', $e->key);
            self::assertSame(['resource' => 'shop-production (HTTP API)', 'action' => 'apigateway:GET', 'error' => 'not authorized'], $e->params);
        }
        self::assertSame([], $aws->writes());
    }

    public function test_remove_event_a_stuck_bucket_is_a_remove_key(): void
    {
        $aws = new FakeEventAws();
        self::eventLeftovers($aws);
        // DeleteObjects that deletes nothing (an object lock): the listing never changes.
        $aws->stuckObjects = true;
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        try {
            $deployer->remove($this->config(), $this->step());
            self::fail('expected a failure');
        } catch (DeployException $e) {
            self::assertSame('remove.web_assets_remove_stuck', $e->key);
            self::assertSame(['bucket' => self::BUCKET], $e->params);
        }
    }

    public function test_rerun_after_a_partial_event_remove_finishes_the_job(): void
    {
        $aws = new FakeEventAws();
        // A first remove stopped after the web function: only the assets bucket is left.
        $aws->buckets[self::BUCKET] = ['tags' => self::OURS + ['arco:managed' => 'web-assets'], 'objects' => ['build/app.js' => 'js'], 'policy' => null];
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        self::assertNull($deployer->describe($this->config()), 'the web function is gone');
        $deployer->remove($this->config(), $this->step());

        self::assertSame([], $aws->buckets);
        self::assertContains(['remove.step_web', ['name' => self::BUCKET]], $this->steps);
    }

    public function test_function_mode_rerun_with_the_leftovers_seen_finishes_the_job_without_the_web_function(): void
    {
        $aws = new FakeEventAws();
        $aws->buckets[self::BUCKET] = ['tags' => self::OURS + ['arco:managed' => 'web-assets'], 'objects' => ['build/app.js' => 'js'], 'policy' => null];
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        $deployer->remove(self::functionConfig(false), $this->step());
        self::assertNotSame([], $aws->buckets, 'unseen, nothing of event mode is read');

        $deployer->remove(self::functionConfig(false), $this->step(), eventWebSeen: true);
        self::assertSame([], $aws->buckets);
        self::assertContains(['remove.step_web', ['name' => self::BUCKET]], $this->steps);
    }

    private const LEGACY_BUCKET = 'shop-production-assets-111111111111';

    public function test_remove_also_deletes_the_bucket_0_30_0_named_when_it_is_arcos(): void
    {
        $aws = new FakeEventAws();
        self::eventLeftovers($aws);
        $aws->buckets[self::LEGACY_BUCKET] = ['tags' => self::OURS + ['arco:managed' => 'web-assets'], 'objects' => ['build/app.js' => 'js'], 'policy' => null];
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        $deployer->remove($this->config(), $this->step());

        self::assertSame([], $aws->buckets);
        self::assertContains(['remove.step_web', ['name' => self::LEGACY_BUCKET]], $this->steps);
    }

    public function test_remove_leaves_a_bucket_with_the_old_name_that_is_not_arcos(): void
    {
        $aws = new FakeEventAws();
        self::eventLeftovers($aws);
        // storage('assets') makes <app>-<env>-assets-<account>: a bucket of the app's data, never Arco's.
        $aws->buckets[self::LEGACY_BUCKET] = ['tags' => self::OURS, 'objects' => ['logo.png' => 'png'], 'policy' => null];
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());

        $deployer->remove($this->config(), $this->step());

        self::assertSame(['logo.png' => 'png'], $aws->buckets[self::LEGACY_BUCKET]['objects']);
        self::assertNotContains(['remove.step_web', ['name' => self::LEGACY_BUCKET]], $this->steps);
        self::assertArrayNotHasKey(self::BUCKET, $aws->buckets);
    }
}
