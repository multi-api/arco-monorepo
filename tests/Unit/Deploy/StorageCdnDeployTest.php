<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Deploy;

use Multiapi\Arco\Build\PlainPhpPreset;
use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Config\ConfigResolver;
use Multiapi\Arco\Config\Environment;
use Multiapi\Arco\Deploy\AwsDeployer;
use Multiapi\Arco\Deploy\DeployPipeline;
use Multiapi\Arco\Deploy\DeployResult;
use Multiapi\Arco\Deploy\Domains\CloudFrontAccess;
use Multiapi\Arco\Deploy\PreparedDeploy;
use Multiapi\Arco\Deploy\StorageBucketPolicy;
use Multiapi\Arco\Package\ConsoleArtifacts;
use Multiapi\Arco\Package\ConsoleDownload;
use Multiapi\Arco\Package\Package;
use Multiapi\Arco\Tests\Support\TempPaths;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * Storage served through the domain (cdn) across the deploy: the signing keys before the role and the functions,
 * the bucket policy once the distribution exists and before DNS, the storage behaviors on the main distribution only,
 * and the keys deleted only once nothing uses them (prune, remove). A stateful fake of AWS, protected endpoint.
 */
final class StorageCdnDeployTest extends TestCase
{
    private const CERTIFICATE = 'arn:aws:acm:us-east-1:111111111111:certificate/0a1b2c3d-1111-2222-3333-444455556666';
    private const BUCKET = 'shop-production-files-111111111111';
    private const OTHER = 'shop-production-media-111111111111';
    private const GROUP = 'arco-shop-production-cdn';
    private const PARAMETER = '/arco/shop/production/cdn-key';
    private const DISTRIBUTION = 'arn:aws:cloudfront::111111111111:distribution/E123';
    private const OURS = ['arco:app' => 'shop', 'arco:environment' => 'production'];
    private const WEB_FUNCTION_ARN = 'arn:aws:lambda:us-east-1:111111111111:web-function/shop-production';

    /** @var list<array{0: string, 1: array<string, string|int>}> */
    private array $steps = [];

    // --- deploy ---------------------------------------------------------------------------------------------

    public function test_prepare_ensures_keys_before_role(): void
    {
        $aws = self::aws();
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = self::eventConfig();
        $variables = DeployPipeline::variables($config, new PlainPhpPreset());

        $deployer->checkOwnership($config, $this->step());
        $deployer->prepare($config, $this->package(), $this->console(), $variables, $this->step());

        $group = self::at($aws, 'CreateKeyGroup');
        self::assertLessThan(self::at($aws, 'PutParameter'), $group);
        self::assertLessThan(self::at($aws, 'PutRolePolicy'), self::at($aws, 'PutParameter'), 'the parameter exists before the role and any function references it');
        self::assertLessThan(self::at($aws, 'CreateFunction'), self::at($aws, 'PutParameter'));
        self::assertSame(self::GROUP, $aws->keyGroups['G1']['name']);
        self::assertArrayHasKey(self::PARAMETER, $aws->parameters);

        $policy = json_decode((string) $aws->paramsOf('PutRolePolicy')[0]['PolicyDocument'], true);
        $parameters = array_values(array_filter($policy['Statement'], static fn (array $s): bool => ($s['Sid'] ?? null) === 'ArcoParameters'));
        self::assertSame(['arn:aws:ssm:us-east-1:111111111111:parameter' . self::PARAMETER], $parameters[0]['Resource'], 'through the ARCO_CDN_KEY reference, nothing else');
        self::assertSame('arco-ssm:' . self::PARAMETER, $aws->functions['shop-production-web']['environment']['ARCO_CDN_KEY']);
        self::assertContains('deploy.cdn_key_created', array_column($this->steps, 0));
    }

    public function test_a_foreign_key_group_is_refused_before_any_change(): void
    {
        $aws = self::aws();
        $aws->keyGroups['G9'] = ['name' => self::GROUP, 'items' => ['K9'], 'comment' => 'Arco other/app'];

        try {
            (new AwsDeployer($aws->clients(), AwsMocks::noSleep()))->checkOwnership(self::eventConfig(), $this->step());
            self::fail('expected deploy.cdn_key_group_foreign');
        } catch (\Multiapi\Arco\Deploy\DeployException $e) {
            self::assertSame('deploy.cdn_key_group_foreign', $e->key);
        }
        self::assertSame([], $aws->writes());
    }

    public function test_resources_stack_gets_distribution_arn_when_known(): void
    {
        $aws = self::aws();
        $aws->storage[self::BUCKET]['exists'] = false;
        $config = self::functionConfig();

        (new AwsDeployer($aws->clients(), AwsMocks::noSleep()))->deployResources($config, $this->step());
        self::assertNull(self::cdnStatement($aws), 'no distribution yet: the deploy that creates it writes the statement');

        $aws = self::aws();
        $aws->storage[self::BUCKET]['exists'] = false;
        self::domainStack($aws);
        (new AwsDeployer($aws->clients(), AwsMocks::noSleep()))->deployResources($config, $this->step());
        self::assertSame(['StringEquals' => ['AWS:SourceArn' => self::DISTRIBUTION]], self::cdnStatement($aws)['Condition'] ?? null);
    }

    public function test_first_deploy_puts_policy_after_distribution(): void
    {
        // Function mode: the stack is created, then the bucket policy, then DNS.
        $aws = self::aws();
        self::keys($aws);
        self::existingWebFunction($aws);
        $config = self::functionConfig();

        (new AwsDeployer($aws->clients(), AwsMocks::noSleep()))->attachDomains($config, new DeployResult('abc.lambda-web.us-east-1.on.aws', 'rev-2', 'rev-1', 'b', 'k'), ['/build/*'], $this->step(), '/up');

        self::assertLessThan(self::at($aws, 'PutBucketPolicy', self::BUCKET), self::at($aws, 'CreateStack'));
        self::assertStepBefore('deploy.cdn_policy', 'domains.step_dns');
        self::assertContains(['deploy.cdn_policy', ['bucket' => self::BUCKET]], $this->steps);
        self::assertSame(['StringEquals' => ['AWS:SourceArn' => self::DISTRIBUTION]], self::policyStatement($aws, self::BUCKET)['Condition']);
        $distribution = json_decode((string) $aws->stacks['arco-shop-production']['template'], true)['Resources']['Distribution']['Properties']['DistributionConfig'];
        self::assertContains('storage-files', array_column($distribution['Origins'], 'Id'));
        $behaviors = array_column($distribution['CacheBehaviors'], null, 'PathPattern');
        self::assertSame(['/files/pub/*', '/files/*', '/build/*'], array_keys($behaviors), 'the public prefix before the signed path');
        self::assertSame(['G1'], $behaviors['/files/*']['TrustedKeyGroups']);

        // Event mode: the same, in the distribution callback with the assets bucket's.
        $this->steps = [];
        $aws = self::aws();
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $config = self::eventConfig();
        $result = $this->deployEvent($deployer, $config);

        $deployer->attachDomains($config, $result, ['/build/*'], $this->step(), '/up');

        self::assertLessThan(self::at($aws, 'PutBucketPolicy', self::BUCKET), self::at($aws, 'CreateStack'));
        self::assertStepBefore('deploy.cdn_policy', 'domains.step_dns');
        self::assertSame(['StringEquals' => ['AWS:SourceArn' => self::DISTRIBUTION]], self::policyStatement($aws, self::BUCKET)['Condition']);
        $distribution = json_decode((string) $aws->stacks['arco-shop-production']['template'], true)['Resources']['Distribution']['Properties']['DistributionConfig'];
        self::assertSame(['arco-web', 'arco-assets', 'storage-files'], array_column($distribution['Origins'], 'Id'));
        self::assertSame(['G1'], array_column($distribution['CacheBehaviors'], null, 'PathPattern')['/files/*']['TrustedKeyGroups']);
    }

    public function test_a_redeploy_with_the_policy_in_place_writes_nothing(): void
    {
        $aws = self::aws();
        self::keys($aws);
        self::existingWebFunction($aws);
        self::domainStack($aws);
        $config = self::functionConfig();
        $aws->storage[self::BUCKET]['policy'] = json_encode(['Version' => '2012-10-17', 'Statement' => StorageBucketPolicy::statements($config, $config->storage[0], self::DISTRIBUTION, false)]);

        (new AwsDeployer($aws->clients(), AwsMocks::noSleep()))->attachDomains($config, new DeployResult('abc.lambda-web.us-east-1.on.aws', 'rev-2', 'rev-1', 'b', 'k'), ['/build/*'], $this->step(), '/up');

        self::assertSame([], $aws->paramsOf('PutBucketPolicy'));
        self::assertNotContains('deploy.cdn_policy', array_column($this->steps, 0));
    }

    public function test_storage_routes_not_on_tenant_stack(): void
    {
        $aws = self::aws();
        self::keys($aws);
        self::existingWebFunction($aws);
        $config = self::functionConfig(tenants: true);

        // Public DNS: the target's zone, and the target without records.
        $dns = static fn (string $name, int $type, array $answers = [], int $status = 0): Response => new Response(200, [], json_encode(['Status' => $status, 'TC' => false, 'Question' => [['name' => "$name.", 'type' => $type]]] + ($answers === [] ? [] : ['Answer' => $answers]), JSON_THROW_ON_ERROR));
        $http = new Client(['handler' => HandlerStack::create(new MockHandler([
            $dns('routing.example.com', 6, status: 3),
            $dns('example.com', 6, [['name' => 'example.com.', 'type' => 6, 'TTL' => 3600, 'data' => 'ns.example.com. hostmaster.example.com. 1 3600 600 86400 300']]),
            $dns('routing.example.com', 5, status: 3), $dns('routing.example.com', 1, status: 3), $dns('routing.example.com', 28, status: 3),
            // After the tenant stack: the record made by hand is not public yet.
            $dns('routing.example.com', 5, status: 3),
        ]))]);

        try {
            (new AwsDeployer($aws->clients(), AwsMocks::noSleep(), http: $http))->attachDomains($config, new DeployResult('abc.lambda-web.us-east-1.on.aws', 'rev-2', 'rev-1', 'b', 'k'), ['/build/*'], $this->step(), '/up');
            self::fail('expected domains.tenant_manual_cname_missing');
        } catch (\Multiapi\Arco\Deploy\DeployException $e) {
            // The record made by hand is not published: the deploy stops right after the tenant stack.
            self::assertSame('domains.tenant_manual_cname_missing', $e->key);
        }

        self::assertStringContainsString('"storage-files"', (string) $aws->stacks['arco-shop-production']['template']);
        $tenant = (string) ($aws->stacks['arco-shop-production-tenants']['template'] ?? self::fail('the tenant stack was not deployed'));
        self::assertStringNotContainsString('storage-files', $tenant);
        self::assertStringNotContainsString('StorageRequest', $tenant);
        self::assertStringNotContainsString('TrustedKeyGroups', $tenant);
        self::assertStringContainsString('/build/*', $tenant, 'the tenant stack still gets what it always had');
    }

    public function test_a_missing_key_group_at_attach_is_refused(): void
    {
        $aws = self::aws();
        self::existingWebFunction($aws);

        try {
            (new AwsDeployer($aws->clients(), AwsMocks::noSleep()))->attachDomains(self::functionConfig(), new DeployResult('abc.lambda-web.us-east-1.on.aws', 'rev-2', 'rev-1', 'b', 'k'), ['/build/*'], $this->step(), '/up');
            self::fail('expected deploy.cdn_key_group_missing');
        } catch (\Multiapi\Arco\Deploy\DeployException $e) {
            self::assertSame('deploy.cdn_key_group_missing', $e->key);
            self::assertSame(['group' => self::GROUP], $e->params);
        }
        self::assertNotContains('CreateStack', $aws->calls, 'never a distribution without the signed routes the functions already use');
    }

    public function test_behind_an_emulator_routes_and_policy_still_follow(): void
    {
        $log = [];
        $templates = [];
        $policy = null;
        $stackExists = false;
        $handler = function (\Aws\CommandInterface $command) use (&$log, &$templates, &$policy, &$stackExists): \GuzzleHttp\Promise\PromiseInterface {
            $name = $command->getName();
            $log[] = $name;
            $answer = match ($name) {
                'ListKeyGroups' => new \Aws\Result(['KeyGroupList' => ['Quantity' => 1, 'Items' => [['KeyGroup' => ['Id' => 'G1', 'KeyGroupConfig' => ['Name' => self::GROUP, 'Items' => ['K1'], 'Comment' => 'Arco shop/production']]]]]]),
                'DescribeStacks' => $stackExists
                    ? new \Aws\Result(['Stacks' => [['StackName' => 'arco-shop-production', 'StackStatus' => 'CREATE_COMPLETE', 'Tags' => [['Key' => 'arco:app', 'Value' => 'shop'], ['Key' => 'arco:environment', 'Value' => 'production']],
                        'Outputs' => [['OutputKey' => 'DistributionId', 'OutputValue' => 'E123'], ['OutputKey' => 'DistributionDomain', 'OutputValue' => 'd111.cloudfront.net']]]]])
                    : AwsMocks::error(\Aws\CloudFormation\Exception\CloudFormationException::class, $name, 'ValidationError', 400, 'Stack with id arco-shop-production does not exist'),
                'DescribeCertificate' => new \Aws\Result(['Certificate' => ['CertificateArn' => self::CERTIFICATE, 'DomainName' => 'shop.example.com', 'SubjectAlternativeNames' => ['shop.example.com'], 'Status' => 'ISSUED', 'Type' => 'AMAZON_ISSUED', 'KeyAlgorithm' => 'RSA-2048']]),
                'CreateStack' => (function () use ($command, &$templates, &$stackExists): \Aws\Result {
                    $templates[] = (string) $command['TemplateBody'];
                    $stackExists = true;
                    return new \Aws\Result([]);
                })(),
                'GetBucketPolicy' => AwsMocks::error(\Aws\S3\Exception\S3Exception::class, $name, 'NoSuchBucketPolicy', 404),
                'PutBucketPolicy' => (function () use ($command, &$policy): \Aws\Result {
                    $policy = (string) $command['Policy'];
                    return new \Aws\Result([]);
                })(),
                default => throw new \LogicException("unexpected $name"),
            };
            return $answer instanceof \Throwable ? \GuzzleHttp\Promise\Create::rejectionFor($answer) : \GuzzleHttp\Promise\Create::promiseFor($answer);
        };
        $saved = getenv('AWS_ENDPOINT_URL');
        putenv('AWS_ENDPOINT_URL=http://localhost:4566');
        try {
            $clients = new \Multiapi\Arco\Aws\AwsClients(null, 'us-east-1', ['handler' => $handler, 'credentials' => false, 'validate' => false, 'retries' => 0]);
            (new AwsDeployer($clients, AwsMocks::noSleep()))->attachDomains(self::functionConfig(), new DeployResult('abc.lambda-web.us-east-1.on.aws', 'rev-2', 'rev-1', 'b', 'k'), ['/build/*'], $this->step(), '/up');
        } finally {
            putenv($saved === false ? 'AWS_ENDPOINT_URL' : "AWS_ENDPOINT_URL=$saved");
        }

        self::assertContains('deploy.endpoint_unprotected_emulator', array_column($this->steps, 0));
        $distribution = json_decode($templates[0], true)['Resources']['Distribution']['Properties']['DistributionConfig'];
        self::assertSame(['/files/pub/*', '/files/*', '/build/*'], array_column($distribution['CacheBehaviors'], 'PathPattern'));
        self::assertSame(['G1'], $distribution['CacheBehaviors'][1]['TrustedKeyGroups']);
        self::assertLessThan(array_search('PutBucketPolicy', $log, true), array_search('CreateStack', $log, true));
        self::assertStepBefore('deploy.cdn_policy', 'domains.step_dns');
        self::assertStringContainsString(self::DISTRIBUTION, (string) $policy);
    }

    // --- turning off, remove --------------------------------------------------------------------------------

    public function test_turn_off_keeps_the_role_grant_while_the_parameter_exists(): void
    {
        $aws = self::aws();
        self::keys($aws);
        $config = self::functionConfig(cdn: false, web: 'event');
        $variables = DeployPipeline::variables($config, new PlainPhpPreset());
        self::assertArrayNotHasKey('ARCO_CDN_KEY', $variables);

        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $deployer->checkOwnership($config, $this->step());
        $prepared = $deployer->prepare($config, $this->package(), $this->console(), $variables, $this->step());

        self::assertSame(['arn:aws:ssm:us-east-1:111111111111:parameter' . self::PARAMETER], self::parameterGrant($aws), 'a rollback to the cdn version can still read its key');
        self::assertTrue($prepared->cdnKeyLeft);
        // The verification fails: prune never runs, the rollback target keeps its key and its grant.
        self::assertArrayHasKey(self::PARAMETER, $aws->parameters);

        // Once the parameter is gone, the grant goes too.
        $aws = self::aws();
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $deployer->checkOwnership($config, $this->step());
        $prepared = $deployer->prepare($config, $this->package(), $this->console(), $variables, $this->step());
        self::assertNull(self::parameterGrant($aws));
        self::assertFalse($prepared->cdnKeyLeft);
    }

    public function test_removing_every_storage_keeps_the_grant_until_prune_deletes_the_keys(): void
    {
        $aws = self::aws();
        self::keys($aws);
        $config = self::functionConfig(storage: false, web: 'event');
        self::assertSame([], $config->storage);
        $variables = DeployPipeline::variables($config, new PlainPhpPreset());

        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $deployer->checkOwnership($config, $this->step());
        $prepared = $deployer->prepare($config, $this->package(), $this->console(), $variables, $this->step());

        self::assertSame(['arn:aws:ssm:us-east-1:111111111111:parameter' . self::PARAMETER], self::parameterGrant($aws), 'the previous version still cold-starts and a rollback lands on one that can');
        self::assertTrue($prepared->cdnKeyLeft);

        // Every alias moved: the keys go.
        $deployer->prune($config, $prepared, $this->step());
        self::assertSame([], $aws->keyGroups);
        self::assertSame([], $aws->parameters);
        self::assertContains(['deploy.cdn_keys_removed', ['group' => self::GROUP, 'parameter' => self::PARAMETER]], $this->steps);
    }

    public function test_removing_every_storage_without_a_domain_still_prunes_the_keys(): void
    {
        $aws = self::aws();
        self::keys($aws);
        $config = self::functionConfig(storage: false, domain: false, web: 'event');

        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $deployer->checkOwnership($config, $this->step());
        $prepared = $deployer->prepare($config, $this->package(), $this->console(), DeployPipeline::variables($config, new PlainPhpPreset()), $this->step());
        self::assertTrue($prepared->cdnKeyLeft);

        $deployer->prune($config, $prepared, $this->step());
        self::assertSame([], $aws->keyGroups);
        self::assertSame([], $aws->parameters);
    }

    public function test_a_failed_cdn_key_lookup_keeps_the_grant_and_lets_the_deploy_go_on(): void
    {
        // Throttling after the retries, an SSM 5xx: an app that never used cdn still deploys.
        $aws = self::aws();
        $aws->failures['DescribeParameters'] = AwsMocks::error(\Aws\Ssm\Exception\SsmException::class, 'DescribeParameters', 'ThrottlingException', 400);
        $config = self::functionConfig(cdn: false, web: 'event');

        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        $deployer->checkOwnership($config, $this->step());
        $prepared = $deployer->prepare($config, $this->package(), $this->console(), DeployPipeline::variables($config, new PlainPhpPreset()), $this->step());

        self::assertSame(['arn:aws:ssm:us-east-1:111111111111:parameter' . self::PARAMETER], self::parameterGrant($aws), 'unknown: the grant stays, a grant on a missing parameter exposes nothing');
        self::assertFalse($prepared->cdnKeyLeft, 'prune waits for a deploy that knows');
        self::assertSame([], array_values(array_filter($this->steps, fn (array $step): bool => str_starts_with($step[0], 'deploy.cdn_'))));

        $calls = count($aws->calls);
        $deployer->prune(self::functionConfig(cdn: false, domain: false, web: 'event'), $prepared, $this->step());
        self::assertSame([], array_values(array_intersect(['ListKeyGroups', 'DescribeParameters', 'DeleteKeyGroup', 'DeleteParameter'], array_slice($aws->calls, $calls))));
    }

    public function test_turn_off_keeps_keys_while_an_alias_is_behind(): void
    {
        $aws = self::aws();
        self::keys($aws);
        $config = self::functionConfig(cdn: false);

        (new AwsDeployer($aws->clients(), AwsMocks::noSleep()))->prune($config, new PreparedDeploy('rev-2', 'rev-1', 'b', 'k', null, null, cdnKeyLeft: true, aliasesBehind: true), $this->step());

        self::assertArrayHasKey('G1', $aws->keyGroups);
        self::assertArrayHasKey(self::PARAMETER, $aws->parameters);
        self::assertContains(['deploy.cdn_keys_kept', ['group' => self::GROUP, 'parameter' => self::PARAMETER]], $this->steps);
        self::assertContains('deploy.cdn_keys_kept', \Multiapi\Arco\Cli\StepPrinter::WARNINGS);
    }

    public function test_turn_off_with_domain_left_deletes_the_keys_once_the_stack_is_gone(): void
    {
        // domain() left with its stack: the distribution still routes /files with the key group, so it stays.
        $aws = self::aws();
        self::keys($aws);
        self::domainStack($aws);
        $config = self::functionConfig(cdn: false, domain: false);
        (new AwsDeployer($aws->clients(), AwsMocks::noSleep()))->prune($config, new PreparedDeploy('rev-2', 'rev-1', 'b', 'k', null, null, cdnKeyLeft: true), $this->step());
        self::assertArrayHasKey('G1', $aws->keyGroups);
        self::assertContains(['deploy.cdn_keys_kept', ['group' => self::GROUP, 'parameter' => self::PARAMETER]], $this->steps);

        // The stack gone: nothing uses them any more.
        $this->steps = [];
        unset($aws->stacks['arco-shop-production']);
        (new AwsDeployer($aws->clients(), AwsMocks::noSleep()))->prune($config, new PreparedDeploy('rev-2', 'rev-1', 'b', 'k', null, null, cdnKeyLeft: true), $this->step());
        self::assertSame([], $aws->keyGroups);
        self::assertSame([], $aws->parameters);
        self::assertContains(['deploy.cdn_keys_removed', ['group' => self::GROUP, 'parameter' => self::PARAMETER]], $this->steps);
    }

    public function test_without_domain_and_without_a_parameter_prune_makes_no_cdn_call(): void
    {
        $aws = self::aws();
        (new AwsDeployer($aws->clients(), AwsMocks::noSleep()))->prune(self::functionConfig(cdn: false, domain: false), new PreparedDeploy('rev-2', 'rev-1', 'b', 'k', null, null), $this->step());
        self::assertNotContains('ListKeyGroups', $aws->calls);
    }

    public function test_turn_off_deletes_keys_after_release(): void
    {
        $aws = self::aws();
        self::keys($aws);
        $on = self::functionConfig();
        $config = self::functionConfig(cdn: false);
        $foreign = ['Sid' => 'PartnerReads', 'Effect' => 'Allow', 'Principal' => ['AWS' => 'arn:aws:iam::222222222222:root'], 'Action' => 's3:GetObject', 'Resource' => 'arn:aws:s3:::' . self::BUCKET . '/shared/*'];
        // Written directly on the deploy that created the distribution; the resources stack never carried it.
        $aws->storage[self::BUCKET]['policy'] = json_encode(['Version' => '2012-10-17', 'Statement' => [$foreign, ...StorageBucketPolicy::statements($on, $on->storage[0], self::DISTRIBUTION, false)]]);

        self::assertArrayNotHasKey('ARCO_CDN_KEY', DeployPipeline::variables($config, new PlainPhpPreset()), 'released without the key first');
        (new AwsDeployer($aws->clients(), AwsMocks::noSleep()))->prune($config, new PreparedDeploy('rev-2', 'rev-1', 'b', 'k', null, null), $this->step());

        self::assertSame([], $aws->keyGroups);
        self::assertSame([], $aws->publicKeys);
        self::assertSame([], $aws->parameters);
        $policy = json_decode((string) $aws->storage[self::BUCKET]['policy'], true);
        self::assertSame([$foreign, ...StorageBucketPolicy::statements($config, $config->storage[0], null, false)], $policy['Statement'], 'the public prefix and the foreign statement stay');
        self::assertContains(['deploy.cdn_policy_removed', ['bucket' => self::BUCKET]], $this->steps);
        self::assertContains(['deploy.cdn_keys_removed', ['group' => self::GROUP, 'parameter' => self::PARAMETER]], $this->steps);
        self::assertLessThan(self::at($aws, 'DeleteKeyGroup'), self::at($aws, 'PutBucketPolicy', self::BUCKET));
        self::assertLessThan(self::at($aws, 'DeleteParameter'), self::at($aws, 'DeleteKeyGroup'));
    }

    public function test_a_storage_turned_off_loses_its_statement_while_another_keeps_the_keys(): void
    {
        $aws = self::aws();
        self::keys($aws);
        $aws->storage[self::OTHER] = ['exists' => true, 'policy' => json_encode(['Version' => '2012-10-17', 'Statement' => [
            ['Sid' => StorageBucketPolicy::CDN_SID, 'Effect' => 'Allow', 'Principal' => ['Service' => 'cloudfront.amazonaws.com'], 'Action' => 's3:GetObject', 'Resource' => 'arn:aws:s3:::' . self::OTHER . '/*', 'Condition' => ['StringEquals' => ['AWS:SourceArn' => self::DISTRIBUTION]]],
        ]])];
        $config = self::functionConfig(media: true);

        (new AwsDeployer($aws->clients(), AwsMocks::noSleep()))->prune($config, new PreparedDeploy('rev-2', 'rev-1', 'b', 'k', null, null), $this->step());

        self::assertNull($aws->storage[self::OTHER]['policy'], 'nothing else was in it');
        self::assertArrayHasKey('G1', $aws->keyGroups, 'files still signs with them');
        self::assertArrayHasKey(self::PARAMETER, $aws->parameters);
        self::assertNotContains('ListKeyGroups', $aws->calls, 'with cdn on, the group is known to exist');
        self::assertSame([], array_values(array_filter($aws->paramsOf('GetBucketPolicy'), static fn (array $p): bool => $p['Bucket'] === self::BUCKET)), 'a cdn bucket is reconciled in the distribution callback, not here');
    }

    public function test_prune_without_a_key_group_touches_no_bucket(): void
    {
        $aws = self::aws();
        $config = self::functionConfig(cdn: false);

        (new AwsDeployer($aws->clients(), AwsMocks::noSleep()))->prune($config, new PreparedDeploy('rev-2', 'rev-1', 'b', 'k', null, null), $this->step());

        self::assertContains('ListKeyGroups', $aws->calls);
        self::assertSame([], $aws->paramsOf('GetBucketPolicy'), 'an environment that never had cdn');
        self::assertSame([], $aws->paramsOf('DeleteParameter'));
        self::assertSame([], array_values(array_filter(array_column($this->steps, 0), static fn (string $key): bool => str_contains($key, 'cdn'))));
    }

    public function test_prune_without_cloudfront_key_permissions_is_silent(): void
    {
        $aws = self::aws();
        $aws->failures['ListKeyGroups'] = AwsMocks::error(\Aws\CloudFront\Exception\CloudFrontException::class, 'ListKeyGroups', 'AccessDenied', 403);

        (new AwsDeployer($aws->clients(), AwsMocks::noSleep()))->prune(self::functionConfig(cdn: false), new PreparedDeploy('rev-2', 'rev-1', 'b', 'k', null, null), $this->step());

        self::assertSame([], array_values(array_filter(array_column($this->steps, 0), static fn (string $key): bool => str_contains($key, 'cdn'))));
    }

    public function test_remove_deletes_keys_after_functions(): void
    {
        $aws = self::aws();
        self::keys($aws);
        self::existingWebFunction($aws);
        self::domainStack($aws);

        (new AwsDeployer($aws->clients(), AwsMocks::noSleep()))->remove(self::functionConfig(), $this->step());

        $web = self::at($aws, 'DeleteWebFunction');
        self::assertLessThan($web, self::at($aws, 'DeleteStack'));
        self::assertLessThan(self::at($aws, 'DeleteKeyGroup'), $web, 'after the distribution and the functions that sign with it');
        self::assertSame([], $aws->keyGroups);
        self::assertSame([], $aws->publicKeys);
        self::assertSame([], $aws->parameters);
        self::assertContains(['remove.cdn_keys', ['group' => self::GROUP, 'parameter' => self::PARAMETER]], $this->steps);
        self::assertArrayHasKey(self::BUCKET, $aws->storage, 'the bucket stays (user data)');
    }

    public function test_remove_clears_a_leftover_cdn_key_without_domain_or_stack(): void
    {
        // An earlier clean-up failed after the stack went: only the parameter is left, and nothing in arco.php says cdn.
        $aws = self::aws();
        $aws->parameters[self::PARAMETER] = '2026-12-01T12:00:01Z';
        self::existingWebFunction($aws);

        (new AwsDeployer($aws->clients(), AwsMocks::noSleep()))->remove(self::functionConfig(cdn: false, domain: false), $this->step());

        self::assertSame([], $aws->parameters, 'a second remove is never stuck on Arco\'s own leftover');
        self::assertLessThan(self::at($aws, 'DeleteParameter'), self::at($aws, 'DeleteWebFunction'), 'after every function');
    }

    public function test_without_cdn_a_failed_key_cleanup_warns_and_remove_goes_on(): void
    {
        $aws = self::aws();
        self::existingWebFunction($aws);
        $aws->failures['ListKeyGroups'] = AwsMocks::error(\Aws\CloudFront\Exception\CloudFrontException::class, 'ListKeyGroups', 'Throttling', 400);

        (new AwsDeployer($aws->clients(), AwsMocks::noSleep()))->remove(self::functionConfig(cdn: false, domain: false), $this->step());

        $failed = array_values(array_filter($this->steps, static fn (array $step): bool => $step[0] === 'remove.cdn_keys_failed'));
        self::assertCount(1, $failed);
        self::assertArrayHasKey('error', $failed[0][1]);
        self::assertContains('remove.cdn_keys_failed', \Multiapi\Arco\Cli\StepPrinter::WARNINGS);
    }

    public function test_with_cdn_a_failed_key_cleanup_stops_remove(): void
    {
        $aws = self::aws();
        self::keys($aws);
        self::existingWebFunction($aws);
        self::domainStack($aws);
        $deployer = new AwsDeployer($aws->clients(), AwsMocks::noSleep());
        // The pre-check reads the group fine; the cleanup after the functions is throttled.
        $aws->failures['DeleteParameter'] = AwsMocks::error(\Aws\Ssm\Exception\SsmException::class, 'DeleteParameter', 'ThrottlingException', 400);

        try {
            $deployer->remove(self::functionConfig(), $this->step());
            self::fail('expected the cleanup error');
        } catch (\Aws\Ssm\Exception\SsmException $e) {
            self::assertSame('ThrottlingException', $e->getAwsErrorCode());
        }
        self::assertNotContains('remove.cdn_keys_failed', array_column($this->steps, 0));
    }

    // --- harness --------------------------------------------------------------------------------------------

    private static function aws(): FakeEventAws
    {
        $aws = new FakeEventAws();
        $aws->storage[self::BUCKET] = ['exists' => true, 'policy' => null];
        return $aws;
    }

    /** The environment's key group G1 (key K1) and its parameter, as an earlier deploy made them. */
    private static function keys(FakeEventAws $aws): void
    {
        $aws->keyGroups['G1'] = ['name' => self::GROUP, 'items' => ['K1'], 'comment' => 'Arco shop/production'];
        $aws->publicKeys['K1'] = '2026-12-01T12:00:00Z';
        $aws->parameters[self::PARAMETER] = '2026-12-01T12:00:01Z';
    }

    private static function functionConfig(bool $cdn = true, bool $tenants = false, bool $media = false, bool $domain = true, string $web = 'function', bool $storage = true): AppConfig
    {
        $app = App::make('shop')->console()->region('us-east-1')->web($web);
        if ($storage) {
            $app->storage('files', public: ['pub/'], cdn: $cdn ? true : null);
        }
        if ($media) {
            $app->storage('media', default: false);
        }
        return ConfigResolver::resolve($app->environment('production', function (Environment $e) use ($tenants, $domain): void {
            $e->account('111111111111');
            if ($domain) {
                $e->domain(['shop.example.com'])->dns(false)->certificate(self::CERTIFICATE);
            }
            if ($tenants) {
                $e->tenantDomains('routing.example.com');
            }
        })->toArray(), 'production');
    }

    private static function eventConfig(): AppConfig
    {
        return ConfigResolver::resolve(App::make('shop')->console()->region('us-east-1')->web('event')
            ->storage('files', public: ['pub/'], cdn: true)
            ->environment('production', fn (Environment $e) => $e->account('111111111111')->domain(['shop.example.com'])->dns(false)->certificate(self::CERTIFICATE))
            ->toArray(), 'production');
    }

    private static function domainStack(FakeEventAws $aws): void
    {
        $aws->stacks['arco-shop-production'] = ['status' => 'UPDATE_COMPLETE', 'tags' => self::OURS, 'template' => null];
    }

    /** The Web Function shop/production served in function mode, locked to its distribution. */
    private static function existingWebFunction(FakeEventAws $aws): void
    {
        $aws->slashWebArns = true;
        $aws->webFunctions['shop-production'] = ['tags' => self::OURS, 'policy' => [
            CloudFrontAccess::statement(self::WEB_FUNCTION_ARN . '/endpoint/default', self::DISTRIBUTION),
        ]];
    }

    /** checkOwnership, prepare, assets, release, as the pipeline runs them, with public/ files. */
    private function deployEvent(AwsDeployer $deployer, AppConfig $config): DeployResult
    {
        $zip = TempPaths::path('console-', '.zip');
        $archive = new \ZipArchive();
        $archive->open($zip, \ZipArchive::CREATE);
        foreach (['app/public/build/app.js' => 'js', 'app/public/favicon.ico' => 'ico', 'app/public/index.php' => '<?php', 'app/artisan' => '<?php'] as $name => $contents) {
            $archive->addFromString($name, $contents);
        }
        $archive->close();
        $binary = (string) TempPaths::file('bin');
        file_put_contents($binary, 'ELF');
        $console = new ConsoleArtifacts(new Package($zip, str_repeat('c', 64), 7 * 1048576), new ConsoleDownload($binary, (string) hash_file('sha256', $binary), 3, 'runtime/1.13.0-r1/frankenphp'));

        $deployer->checkOwnership($config, $this->step());
        $prepared = $deployer->prepare($config, $this->package(), $console, DeployPipeline::variables($config, new PlainPhpPreset()), $this->step());
        $deployer->uploadAssets($config, $console, $this->step());
        return $deployer->release($config, $prepared, $this->step());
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

    private function assertStepBefore(string $first, string $then): void
    {
        $keys = array_column($this->steps, 0);
        $at = array_search($first, $keys, true);
        self::assertIsInt($at, "no $first in " . implode(', ', $keys));
        self::assertLessThan(array_search($then, $keys, true), $at, "$first before $then");
    }

    /** The position of the first call of $operation (on $bucket when given). */
    private static function at(FakeEventAws $aws, string $operation, ?string $bucket = null): int
    {
        foreach ($aws->calls as $i => $call) {
            if ($call === $operation && ($bucket === null || ($aws->params[$i]['Bucket'] ?? null) === $bucket)) {
                return $i;
            }
        }
        self::fail("no $operation" . ($bucket === null ? '' : " on $bucket") . ' in ' . implode(', ', $aws->calls));
    }

    /** @return list<string>|null the ArcoParameters resources of the role policy prepare() wrote */
    private static function parameterGrant(FakeEventAws $aws): ?array
    {
        $policy = json_decode((string) $aws->paramsOf('PutRolePolicy')[0]['PolicyDocument'], true);
        foreach ($policy['Statement'] as $statement) {
            if (($statement['Sid'] ?? null) === 'ArcoParameters') {
                return $statement['Resource'];
            }
        }
        return null;
    }

    /** @return array<string, mixed> the ArcoCdnRead statement of the live bucket policy */
    private static function policyStatement(FakeEventAws $aws, string $bucket): array
    {
        $policy = json_decode((string) $aws->storage[$bucket]['policy'], true);
        foreach ($policy['Statement'] as $statement) {
            if (($statement['Sid'] ?? null) === StorageBucketPolicy::CDN_SID) {
                return $statement;
            }
        }
        self::fail("no ArcoCdnRead statement on $bucket");
    }

    /** @return array<string, mixed>|null the ArcoCdnRead statement of the resources stack's bucket policy */
    private static function cdnStatement(FakeEventAws $aws): ?array
    {
        $template = json_decode((string) $aws->stacks['arco-shop-production-resources']['template'], true);
        foreach ($template['Resources'] as $resource) {
            if ($resource['Type'] === 'AWS::S3::BucketPolicy') {
                foreach ($resource['Properties']['PolicyDocument']['Statement'] as $statement) {
                    if (($statement['Sid'] ?? null) === StorageBucketPolicy::CDN_SID) {
                        return $statement;
                    }
                }
            }
        }
        return null;
    }
}
