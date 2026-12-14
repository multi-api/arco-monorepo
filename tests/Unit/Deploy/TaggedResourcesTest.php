<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Deploy;

use Aws\ResourceGroupsTaggingAPI\Exception\ResourceGroupsTaggingAPIException;
use Aws\Iam\Exception\IamException;
use Aws\Result;
use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Config\ConfigLayer;
use Multiapi\Arco\Config\ConfigResolver;
use Multiapi\Arco\Deploy\OwnershipGuard;
use Multiapi\Arco\Deploy\TaggedResources;
use PHPUnit\Framework\TestCase;

final class TaggedResourcesTest extends TestCase
{
    private function config(): AppConfig
    {
        return ConfigResolver::resolve(App::make('shop')->region('us-east-1')->environment('production')->toArray(), 'production');
    }

    /** Called after the test queued its answers: the network connector's operator role, read last, does not exist. */
    private static function subject(AwsMocks $mocks): TaggedResources
    {
        $mocks->handler->append(AwsMocks::error(IamException::class, 'GetRole', 'NoSuchEntity', 404));
        $clients = $mocks->clients();
        return new TaggedResources($clients->taggingApi(), new OwnershipGuard($clients));
    }

    /** @param array<string, string> $tags */
    private static function role(array $tags): Result
    {
        $list = [];
        foreach ($tags as $key => $value) {
            $list[] = ['Key' => $key, 'Value' => $value];
        }
        return new Result(['Role' => ['RoleName' => 'arco-shop-production', 'Arn' => 'arn:aws:iam::111111111111:role/arco-shop-production', 'Tags' => $list]]);
    }

    /**
     * @param array<string, string> $extra
     * @return array{ResourceARN: string, Tags: list<array{Key: string, Value: string}>}
     */
    private static function mapping(string $arn, string $app = 'shop', string $environment = 'production', array $extra = []): array
    {
        $tags = [['Key' => 'arco:app', 'Value' => $app], ['Key' => 'arco:environment', 'Value' => $environment]];
        foreach ($extra as $key => $value) {
            $tags[] = ['Key' => $key, 'Value' => $value];
        }
        return ['ResourceARN' => $arn, 'Tags' => $tags];
    }

    public function test_an_app_outside_us_east_1_also_lists_its_cloudfront_and_certificates_from_us_east_1(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            new Result(['ResourceTagMappingList' => [
                self::mapping('arn:aws:lambda:sa-west-1:111111111111:function:shop-production-web'),
            ]]),
            // us-east-1: only CloudFront and certificates are kept; anything else there is another region's business.
            new Result(['ResourceTagMappingList' => [
                self::mapping('arn:aws:cloudfront::111111111111:distribution/E123ABC'),
                self::mapping('arn:aws:cloudfront::111111111111:function/arco-shop-production-host'),
                self::mapping('arn:aws:acm:us-east-1:111111111111:certificate/abc-123'),
                self::mapping('arn:aws:lambda:us-east-1:111111111111:function:shop-production-web'),
                self::mapping('arn:aws:cloudfront::111111111111:distribution/EOTHER', 'other'),
            ]]),
        );
        $mocks->handler->append(AwsMocks::error(IamException::class, 'GetRole', 'NoSuchEntity', 404));
        $mocks->handler->append(AwsMocks::error(IamException::class, 'GetRole', 'NoSuchEntity', 404));
        $clients = $mocks->clients();
        $config = ConfigResolver::resolve(App::make('shop')->region('sa-west-1')->environment('production')->toArray(), 'production');

        $resources = (new TaggedResources($clients->taggingApi(), new OwnershipGuard($clients), $clients->globalTaggingApi()))->list($config);

        $this->assertSame([
            'acm:certificate abc-123',
            'cloudfront:distribution E123ABC',
            'cloudfront:function arco-shop-production-host',
            'lambda:function shop-production-web',
        ], array_map(fn (array $r) => $r['type'] . ' ' . $r['name'], $resources));
    }

    public function test_an_app_in_us_east_1_reads_the_tagging_api_once(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(new Result(['ResourceTagMappingList' => [self::mapping('arn:aws:cloudfront::111111111111:distribution/E123ABC')]]));
        $mocks->handler->append(AwsMocks::error(IamException::class, 'GetRole', 'NoSuchEntity', 404));
        $mocks->handler->append(AwsMocks::error(IamException::class, 'GetRole', 'NoSuchEntity', 404));
        $clients = $mocks->clients();

        $resources = (new TaggedResources($clients->taggingApi(), new OwnershipGuard($clients), $clients->globalTaggingApi()))->list($this->config());

        $this->assertSame(['cloudfront:distribution E123ABC'], array_map(fn (array $r) => $r['type'] . ' ' . $r['name'], $resources));
        $this->assertSame(0, count($mocks->handler));
    }

    public function test_lists_every_resource_tagged_for_the_environment_with_whether_remove_keeps_it(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            new Result(['ResourceTagMappingList' => [
                self::mapping('arn:aws:lambda:us-east-1:111111111111:function:shop-production-console'),
                self::mapping('arn:aws:lambda:us-east-1:111111111111:function:shop-production-queue-emails'),
                self::mapping('arn:aws:sqs:us-east-1:111111111111:shop-production-emails', extra: ['aws:cloudformation:stack-name' => 'arco-shop-production-resources']),
                self::mapping('arn:aws:s3:::shop-production-uploads-111111111111'),
                self::mapping('arn:aws:dynamodb:us-east-1:111111111111:table/shop-production-cache'),
                self::mapping('arn:aws:ssm:us-east-1:111111111111:parameter/shop/production/app-key'),
                self::mapping('arn:aws:logs:us-east-1:111111111111:log-group:/aws/lambda/web/shop-production'),
                self::mapping('arn:aws:events:us-east-1:111111111111:rule/arco-shop-production-scheduler'),
                self::mapping('arn:aws:events:us-east-1:111111111111:rule/arco-shop-production-cleanup-1a2b3c4d-scheduler', extra: ['arco:schedule' => 'cleanup']),
                self::mapping('arn:aws:events:us-east-1:111111111111:rule/someone-elses-rule'),
                self::mapping('arn:aws:cloudformation:us-east-1:111111111111:stack/arco-shop-production-resources/0a1b2c'),
            ], 'PaginationToken' => 'next']),
            new Result(['ResourceTagMappingList' => [
                self::mapping('arn:aws:cloudfront::111111111111:distribution/E1ABC', extra: ['aws:cloudformation:stack-name' => 'arco-shop-production']),
                self::mapping('arn:aws:acm:us-east-1:111111111111:certificate/abc', extra: ['arco:managed' => 'true']),
                self::mapping('arn:aws:resource-groups:us-east-1:111111111111:group/arco-shop-production'),
                self::mapping('arn:aws:lambda:us-east-1:111111111111:function:shop-production'),
                self::mapping('arn:aws:lambda:us-east-1:111111111111:network-connector:nc-1a2b'),
                self::mapping('arn:aws:cloudfront::111111111111:function/arco-shop-production-host'),
                self::mapping('arn:aws:cloudfront::111111111111:function/someone-elses-function'),
                self::mapping('arn:aws:acm:us-east-1:111111111111:certificate/reused'),
                // Storage cdn: the domain stack's storage function and the signing key's parameter, both deleted by remove.
                self::mapping('arn:aws:cloudfront::111111111111:function/arco-shop-production-files'),
                self::mapping('arn:aws:ssm:us-east-1:111111111111:parameter/arco/shop/production/cdn-key'),
            ]]),
            self::role(['arco:app' => 'shop', 'arco:environment' => 'production']),
        );

        $resources = (self::subject($mocks))->list($this->config());

        self::assertSame(['GetResources', 'GetResources', 'GetRole', 'GetRole'], $mocks->calls, 'the execution role, then the operator role');
        self::assertSame('arco-shop-production', $mocks->params[2]['RoleName']);
        self::assertSame([['Key' => 'arco:app', 'Values' => ['shop']], ['Key' => 'arco:environment', 'Values' => ['production']]], $mocks->params[0]['TagFilters']);
        self::assertSame('next', $mocks->params[1]['PaginationToken']);
        $byName = [];
        foreach ($resources as $resource) {
            $byName[$resource['type'] . ' ' . $resource['name']] = $resource['retained'];
        }
        $expected = [
            'lambda:function shop-production-console' => false,
            'lambda:function shop-production-queue-emails' => false,
            'sqs shop-production-emails' => true,
            's3 shop-production-uploads-111111111111' => true,
            'dynamodb:table shop-production-cache' => true,
            'ssm:parameter /shop/production/app-key' => true,
            'logs:log-group /aws/lambda/web/shop-production' => true,
            'events:rule arco-shop-production-scheduler' => false,
            'events:rule arco-shop-production-cleanup-1a2b3c4d-scheduler' => true, // a PHP app's remove never deletes a schedule rule
            'events:rule someone-elses-rule' => true,
            'cloudformation:stack arco-shop-production-resources' => false,
            'cloudfront:distribution E1ABC' => false,
            'acm:certificate abc' => false,
            'resource-groups:group arco-shop-production' => false,
            'lambda:function shop-production' => false,
            'lambda:network-connector nc-1a2b' => false,
            'cloudfront:function arco-shop-production-host' => false,
            'cloudfront:function someone-elses-function' => true,
            'acm:certificate reused' => true,
            'cloudfront:function arco-shop-production-files' => false,
            'ssm:parameter /arco/shop/production/cdn-key' => false,
            'iam:role arco-shop-production' => false,
        ];
        ksort($expected);
        ksort($byName);
        self::assertSame($expected, $byName);
        self::assertSame('arn:aws:sqs:us-east-1:111111111111:shop-production-emails', $resources[array_search('shop-production-emails', array_column($resources, 'name'), true)]['arn']);
        $sorted = $resources;
        usort($sorted, fn (array $a, array $b) => [$a['type'], $a['name']] <=> [$b['type'], $b['name']]);
        self::assertSame($sorted, $resources, 'sorted by type, then name');
    }

    /** @return array<string, list<array{type: string, target: string}>> relations by "type name" */
    private static function relations(AppConfig $config, array $mappings): array
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(new Result(['ResourceTagMappingList' => $mappings]), AwsMocks::error(IamException::class, 'GetRole', 'NoSuchEntity', 404));
        $out = [];
        foreach (self::subject($mocks)->list($config) as $resource) {
            $out[$resource['type'] . ' ' . $resource['name']] = $resource['relations'];
        }
        return $out;
    }

    public function test_lists_each_resources_outgoing_relations(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->environment('production', fn ($e) => $e
            ->domain(['shop.example.com', 'www.example.com'])
            ->queue('emails')
            ->queue('legacy', existing: 'arn:aws:sqs:us-east-1:222222222222:legacy-jobs'))->toArray(), 'production');
        $queue = 'arn:aws:sqs:us-east-1:111111111111:shop-production-emails';
        $console = 'arn:aws:lambda:us-east-1:111111111111:function:shop-production-console';

        $relations = self::relations($config, [
            self::mapping($console),
            self::mapping('arn:aws:lambda:us-east-1:111111111111:function:shop-production'),
            self::mapping('arn:aws:lambda:us-east-1:111111111111:function:shop-production-queue-emails'),
            self::mapping('arn:aws:lambda:us-east-1:111111111111:function:shop-production-queue-legacy'),
            self::mapping($queue),
            self::mapping('arn:aws:sqs:us-east-1:111111111111:shop-production-emails-dlq'),
            self::mapping('arn:aws:events:us-east-1:111111111111:rule/arco-shop-production-scheduler'),
            self::mapping('arn:aws:cloudfront::111111111111:distribution/E1ABC'),
            self::mapping('arn:aws:acm:us-east-1:111111111111:certificate/abc'),
            self::mapping('arn:aws:s3:::shop-production-uploads-111111111111'),
        ]);

        self::assertSame([['type' => 'worker_of', 'target' => $queue]], $relations['lambda:function shop-production-queue-emails']);
        self::assertSame([['type' => 'worker_of', 'target' => 'arn:aws:sqs:us-east-1:222222222222:legacy-jobs']], $relations['lambda:function shop-production-queue-legacy']);
        self::assertSame([['type' => 'dlq_of', 'target' => $queue]], $relations['sqs shop-production-emails-dlq']);
        self::assertSame([['type' => 'invokes', 'target' => $console]], $relations['events:rule arco-shop-production-scheduler']);
        $domains = [['type' => 'serves', 'target' => 'shop.example.com'], ['type' => 'serves', 'target' => 'www.example.com']];
        self::assertSame($domains, $relations['cloudfront:distribution E1ABC']);
        self::assertSame(array_map(static fn (array $r): array => ['type' => 'validates'] + $r, array_map(static fn (array $r): array => ['target' => $r['target']], $domains)), $relations['acm:certificate abc']);
        foreach (['lambda:function shop-production-console', 'lambda:function shop-production', 'sqs shop-production-emails', 's3 shop-production-uploads-111111111111'] as $other) {
            self::assertSame([], $relations[$other], $other);
        }
    }

    public function test_the_execution_role_grants_each_queue_bucket_and_table_its_policy_names(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->environment('production', fn ($e) => $e
            ->queue('emails')
            ->queue('legacy', existing: 'arn:aws:sqs:us-east-1:222222222222:legacy-jobs')
            ->storage('uploads')
            ->storage('archive', existing: 'someone-elses-archive')
            ->table('events')
            ->table('ghost')
            ->cache())->toArray(), 'production');
        $queue = 'arn:aws:sqs:us-east-1:111111111111:shop-production-emails';
        $bucket = 'arn:aws:s3:::shop-production-uploads-111111111111';
        $events = 'arn:aws:dynamodb:us-east-1:111111111111:table/shop-production-events';
        $cache = 'arn:aws:dynamodb:us-east-1:111111111111:table/shop-production-cache';

        $mocks = new AwsMocks();
        $mocks->handler->append(new Result(['ResourceTagMappingList' => [
            self::mapping($queue),
            self::mapping('arn:aws:sqs:us-east-1:111111111111:shop-production-emails-dlq'),
            self::mapping($bucket),
            self::mapping($events),
            self::mapping($cache),
        ]]), self::role(['arco:app' => 'shop', 'arco:environment' => 'production']));
        $relations = [];
        foreach (self::subject($mocks)->list($config) as $resource) {
            $relations[$resource['type'] . ' ' . $resource['name']] = $resource['relations'];
        }

        // The DLQ is not in the policy; the `ghost` table is not listed; arco.php names no account (the role's is used).
        self::assertSame(array_map(static fn (string $target): array => ['type' => 'grants', 'target' => $target], [
            $queue,
            'arn:aws:sqs:us-east-1:222222222222:legacy-jobs',
            $bucket,
            'arn:aws:s3:::someone-elses-archive',
            $cache,
            $events,
        ]), $relations['iam:role arco-shop-production']);
        self::assertSame([], $relations['s3 shop-production-uploads-111111111111']);
    }

    public function test_unresolvable_relations_are_left_out(): void
    {
        // No console function listed, no domains configured, the worker's queue is not configured.
        $relations = self::relations($this->config(), [
            self::mapping('arn:aws:events:us-east-1:111111111111:rule/arco-shop-production-scheduler'),
            self::mapping('arn:aws:lambda:us-east-1:111111111111:function:shop-production-queue-ghost'),
            self::mapping('arn:aws:cloudfront::111111111111:distribution/E1ABC'),
            self::mapping('arn:aws:acm:us-east-1:111111111111:certificate/abc'),
        ]);

        self::assertSame(['acm:certificate abc' => [], 'cloudfront:distribution E1ABC' => [], 'events:rule arco-shop-production-scheduler' => [], 'lambda:function shop-production-queue-ghost' => []], $relations);
    }

    public function test_validates_needs_a_certificate_that_can_be_identified(): void
    {
        $domains = fn (?string $arn) => ConfigResolver::resolve(App::make('shop')->region('us-east-1')->environment('production', function ($e) use ($arn) {
            $e->domain('shop.example.com');
            if ($arn !== null) {
                $e->certificate($arn);
            }
        })->toArray(), 'production');
        $one = 'arn:aws:acm:us-east-1:111111111111:certificate/one';
        $two = 'arn:aws:acm:us-east-1:111111111111:certificate/two';
        $both = [self::mapping($one), self::mapping($two)];
        $validates = [['type' => 'validates', 'target' => 'shop.example.com']];

        // Two certificates and none configured: which one covers the domain is unknown.
        self::assertSame(['acm:certificate one' => [], 'acm:certificate two' => []], self::relations($domains(null), $both));
        // A configured certificate ARN: only that one.
        self::assertSame(['acm:certificate one' => [], 'acm:certificate two' => $validates], self::relations($domains($two), $both));
        // A configured ARN that is not listed: none.
        self::assertSame(['acm:certificate one' => [], 'acm:certificate two' => []], self::relations($domains('arn:aws:acm:us-east-1:111111111111:certificate/other'), $both));
        // Exactly one listed and none configured: it is the environment's.
        self::assertSame(['acm:certificate one' => $validates], self::relations($domains(null), [self::mapping($one)]));
    }

    public function test_a_managed_queue_missing_from_the_listing_gets_no_worker_or_dlq_target(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->environment('production', fn ($e) => $e->queue('emails'))->toArray(), 'production')->withAccount('111111111111');

        $relations = self::relations($config, [
            self::mapping('arn:aws:lambda:us-east-1:111111111111:function:shop-production-queue-emails'),
            self::mapping('arn:aws:sqs:us-east-1:111111111111:shop-production-emails-dlq'),
        ]);

        self::assertSame(['lambda:function shop-production-queue-emails' => [], 'sqs shop-production-emails-dlq' => []], $relations);
    }

    public function test_never_lists_a_resource_whose_tags_differ(): void
    {
        // AWS filters by tag; a mapping with other values (or one tag missing) is still never listed.
        $mocks = new AwsMocks();
        $mocks->handler->append(new Result(['ResourceTagMappingList' => [
            self::mapping('arn:aws:lambda:us-east-1:111111111111:function:shop-production'),
            self::mapping('arn:aws:lambda:us-east-1:111111111111:function:shop-production-console', 'shop', 'staging'),
            self::mapping('arn:aws:sqs:us-east-1:111111111111:shop-eu-production-jobs', 'shop-eu'),
            ['ResourceARN' => 'arn:aws:s3:::half-tagged', 'Tags' => [['Key' => 'arco:app', 'Value' => 'shop']]],
        ]]), self::role(['arco:app' => 'shop', 'arco:environment' => 'staging']));

        $resources = (self::subject($mocks))->list($this->config());

        self::assertSame(['shop-production'], array_column($resources, 'name'));
    }

    public function test_tenant_resources_are_listed_as_deleted_and_the_mediator_role_appears_with_tenant_domains(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->environment('production', fn ($e) => $e->domain('shop.example.com')->tenantDomains('routing.example.com'))->toArray(), 'production');
        $mocks = new AwsMocks();
        $mocks->handler->append(
            new Result(['ResourceTagMappingList' => [
                self::mapping('arn:aws:cloudformation:us-east-1:111111111111:stack/arco-shop-production-tenants/0a1b2c'),
                self::mapping('arn:aws:lambda:us-east-1:111111111111:function:shop-production-tenants'),
                self::mapping('arn:aws:cloudfront::111111111111:connection-group/cg_1'),
                self::mapping('arn:aws:cloudfront::111111111111:distribution-tenant/dt_1'),
                self::mapping('arn:aws:cloudfront::111111111111:function/arco-shop-production-tenant-host'),
                self::mapping('arn:aws:cloudfront::111111111111:distribution/ETENANT'),
            ]]),
            // GetRole: the execution role, the operator role, the mediator's role (read by name, in this order)
            self::role(['arco:app' => 'shop', 'arco:environment' => 'production']),
            AwsMocks::error(IamException::class, 'GetRole', 'NoSuchEntity', 404),
            new Result(['Role' => ['RoleName' => 'arco-shop-production-tenants', 'Arn' => 'arn:aws:iam::111111111111:role/arco-shop-production-tenants', 'Tags' => [['Key' => 'arco:app', 'Value' => 'shop'], ['Key' => 'arco:environment', 'Value' => 'production']]]]),
        );
        $clients = $mocks->clients();

        $resources = (new TaggedResources($clients->taggingApi(), new OwnershipGuard($clients)))->list($config);

        $byName = [];
        foreach ($resources as $resource) {
            $byName[$resource['type'] . ' ' . $resource['name']] = $resource['retained'];
        }
        self::assertSame([
            'cloudformation:stack arco-shop-production-tenants' => false,
            'cloudfront:connection-group cg_1' => false,
            'cloudfront:distribution ETENANT' => false,
            'cloudfront:distribution-tenant dt_1' => false,
            'cloudfront:function arco-shop-production-tenant-host' => false,
            'iam:role arco-shop-production' => false,
            'iam:role arco-shop-production-tenants' => false,
            'lambda:function shop-production-tenants' => false,
        ], $byName);
        self::assertSame(['arco-shop-production-tenants'], [$mocks->params[3]['RoleName']]);
    }

    public function test_an_environment_without_tenant_domains_reads_no_mediator_role(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(new Result(['ResourceTagMappingList' => []]), self::role(['arco:app' => 'shop', 'arco:environment' => 'production']));

        self::subject($mocks)->list($this->config());

        self::assertSame(['GetResources', 'GetRole', 'GetRole'], $mocks->calls);
    }

    public function test_lists_the_execution_role_read_by_name_with_its_real_arn(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(new Result(['ResourceTagMappingList' => []]), self::role(['arco:app' => 'shop', 'arco:environment' => 'production']));

        $resources = self::subject($mocks)->list($this->config());

        self::assertSame([['type' => 'iam:role', 'name' => 'arco-shop-production', 'arn' => 'arn:aws:iam::111111111111:role/arco-shop-production', 'retained' => false, 'relations' => [], 'source' => 'default', 'options' => null]], $resources);
    }

    public function test_a_missing_or_denied_role_is_not_listed_and_does_not_fail(): void
    {
        foreach (['NoSuchEntity' => 404, 'AccessDenied' => 403] as $code => $status) {
            $mocks = new AwsMocks();
            $mocks->handler->append(
                new Result(['ResourceTagMappingList' => [self::mapping('arn:aws:lambda:us-east-1:111111111111:function:shop-production')]]),
                AwsMocks::error(IamException::class, 'GetRole', $code, $status),
            );

            self::assertSame(['shop-production'], array_column(self::subject($mocks)->list($this->config()), 'name'), $code);
        }
    }

    public function test_a_role_without_this_environments_tags_is_not_listed_and_a_custom_role_is_not_read(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(new Result(['ResourceTagMappingList' => []]), self::role(['arco:app' => 'shop']));
        self::assertSame([], self::subject($mocks)->list($this->config()));

        $custom = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->environment('production', fn ($e) => $e->role('arn:aws:iam::111111111111:role/mine'))->toArray(), 'production');
        $mocks = new AwsMocks();
        $mocks->handler->append(new Result(['ResourceTagMappingList' => []]));
        self::assertSame([], self::subject($mocks)->list($custom));
        self::assertSame(['GetResources', 'GetRole'], $mocks->calls, 'only the operator role, which role() does not replace');
    }

    public function test_a_refused_listing_propagates(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(AwsMocks::error(ResourceGroupsTaggingAPIException::class, 'GetResources', 'AccessDeniedException', 400));

        $this->expectException(ResourceGroupsTaggingAPIException::class);
        (self::subject($mocks))->list($this->config());
    }

    public function test_a_generic_table_is_listed_as_a_retained_dynamodb_table_without_relations(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->table('state', ttl: 'expires_at')->environment('production')->toArray(), 'production');
        $mocks = new AwsMocks();
        $mocks->handler->append(
            new Result(['ResourceTagMappingList' => [self::mapping('arn:aws:dynamodb:us-east-1:111111111111:table/shop-production-state', extra: ['arco:resource' => 'table:state'])]]),
            AwsMocks::error(IamException::class, 'GetRole', 'NoSuchEntity', 404),
        );

        self::assertSame([[
            'type' => 'dynamodb:table',
            'name' => 'shop-production-state',
            'arn' => 'arn:aws:dynamodb:us-east-1:111111111111:table/shop-production-state',
            'retained' => true,
            'relations' => [],
            'source' => 'arco.php',
            'options' => ['ttl' => 'expires_at', 'existing' => null],
        ]], self::subject($mocks)->list($config));
    }

    public function test_resources_carry_source_and_options(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->environment('production', fn ($e) => $e
            ->queue('emails', timeout: 120)
            ->domain('shop.example.com'))->toArray(), 'production');
        $mocks = new AwsMocks();
        $mocks->handler->append(
            new Result(['ResourceTagMappingList' => [
                self::mapping('arn:aws:sqs:us-east-1:111111111111:shop-production-emails', extra: ['arco:resource' => 'queue:emails']),
                self::mapping('arn:aws:sqs:us-east-1:111111111111:shop-production-emails-dlq', extra: ['arco:resource' => 'queue:emails:dlq']),
                self::mapping('arn:aws:lambda:us-east-1:111111111111:function:shop-production-queue-emails'),
                self::mapping('arn:aws:lambda:us-east-1:111111111111:function:shop-production'),
                self::mapping('arn:aws:sqs:us-east-1:111111111111:shop-production-old', extra: ['arco:resource' => 'queue:old']),
                self::mapping('arn:aws:cloudfront::111111111111:distribution/E1ABC'),
            ]]),
            AwsMocks::error(IamException::class, 'GetRole', 'NoSuchEntity', 404),
        );

        $byName = [];
        foreach (self::subject($mocks)->list($config) as $resource) {
            $byName[$resource['type'] . ' ' . $resource['name']] = ['source' => $resource['source'], 'options' => $resource['options']];
        }

        $queue = ['source' => 'arco.php', 'options' => ['timeout' => 120, 'memory' => 1024, 'maxInstances' => null, 'batchSize' => 1, 'tries' => 3, 'dlq' => true, 'fifo' => false, 'existing' => null, 'default' => true, 'route' => null, 'recursiveLoop' => null, 'maintenance' => null]];
        self::assertSame($queue, $byName['sqs shop-production-emails']);
        self::assertSame($queue, $byName['sqs shop-production-emails-dlq']);
        self::assertSame($queue, $byName['lambda:function shop-production-queue-emails']);
        self::assertSame(['source' => 'default', 'options' => null], $byName['lambda:function shop-production']);
        self::assertSame(['source' => null, 'options' => null], $byName['sqs shop-production-old'], 'retained, no longer in the config');
        self::assertSame(['source' => 'arco.php', 'options' => ['domains' => ['shop.example.com'], 'dns' => null, 'certificate' => null]], $byName['cloudfront:distribution E1ABC']);
    }

    public function test_the_distribution_is_cloud_when_no_domain_comes_from_arco_php(): void
    {
        $raw = App::make('shop')->region('us-east-1')->environment('production')->toArray();
        $layer = static fn (array $entry): ConfigLayer => new ConfigLayer('layer.json', 'shop', 'us-east-1', 'production', $entry);
        $distribution = static function (AppConfig $config): array {
            $mocks = new AwsMocks();
            $mocks->handler->append(
                new Result(['ResourceTagMappingList' => [self::mapping('arn:aws:cloudfront::111111111111:distribution/E1ABC')]]),
                AwsMocks::error(IamException::class, 'GetRole', 'NoSuchEntity', 404),
            );
            $resource = self::subject($mocks)->list($config)[0];
            return [$resource['source'], $resource['options']];
        };

        self::assertSame(['cloud', ['domains' => ['b.com'], 'dns' => null, 'certificate' => null]], $distribution(ConfigResolver::resolve($raw, 'production', $layer(['domains' => ['b.com']]))));
        $both = App::make('shop')->region('us-east-1')->environment('production', fn ($e) => $e->domain('a.com'))->toArray();
        self::assertSame('arco.php', $distribution(ConfigResolver::resolve($both, 'production', $layer(['domains' => ['b.com']])))[0]);
        self::assertSame([null, null], $distribution(ConfigResolver::resolve($raw, 'production')), 'no domains configured any more');
    }

    public function test_resources_matched_by_name_carry_source_and_options(): void
    {
        $raw = App::make('shop')->region('us-east-1')->environment('production', fn ($e) => $e->console())->toArray();
        $config = ConfigResolver::resolve($raw, 'production', new ConfigLayer('layer.json', 'shop', 'us-east-1', 'production', [
            'settings' => ['scheduler' => 5, 'vpc' => ['subnets' => ['subnet-1'], 'securityGroups' => ['sg-1']]],
            'domains' => ['b.com'],
        ]));
        $mocks = new AwsMocks();
        $mocks->handler->append(
            new Result(['ResourceTagMappingList' => [
                self::mapping('arn:aws:lambda:us-east-1:111111111111:function:shop-production-console'),
                self::mapping('arn:aws:events:us-east-1:111111111111:rule/arco-shop-production-scheduler'),
                self::mapping('arn:aws:events:us-east-1:111111111111:rule/someone-elses-rule'),
                self::mapping('arn:aws:lambda:us-east-1:111111111111:network-connector:nc-1a2b'),
                self::mapping('arn:aws:cloudfront::111111111111:function/arco-shop-production-host'),
                self::mapping('arn:aws:cloudfront::111111111111:function/someone-elses-function'),
            ]]),
            AwsMocks::error(IamException::class, 'GetRole', 'NoSuchEntity', 404),
        );

        $byName = [];
        foreach (self::subject($mocks)->list($config) as $resource) {
            $byName[$resource['type'] . ' ' . $resource['name']] = ['source' => $resource['source'], 'options' => $resource['options']];
        }

        self::assertSame(['source' => 'arco.php', 'options' => ['console' => true, 'consoleTimeout' => 900, 'consoleMemory' => 2048]], $byName['lambda:function shop-production-console']);
        self::assertSame(['source' => 'cloud', 'options' => ['scheduler' => 5]], $byName['events:rule arco-shop-production-scheduler']);
        self::assertSame(['source' => null, 'options' => null], $byName['events:rule someone-elses-rule']);
        self::assertSame(['source' => 'cloud', 'options' => ['subnets' => ['subnet-1'], 'securityGroups' => ['sg-1'], 'endpoints' => []]], $byName['lambda:network-connector nc-1a2b']);
        self::assertSame(['source' => 'cloud', 'options' => ['domains' => ['b.com'], 'dns' => null, 'certificate' => null]], $byName['cloudfront:function arco-shop-production-host']);
        self::assertSame(['source' => null, 'options' => null], $byName['cloudfront:function someone-elses-function']);
    }

    public function test_a_process_schedule_rule_invokes_the_console_and_carries_its_schedule_options(): void
    {
        $raw = App::make('shop')->region('us-east-1')->environment('production')->toArray();
        $raw['process'] = ['language' => 'go'];
        $raw['schedules'] = ['cleanup' => ['every' => '1h', 'timeout' => 120]];
        $config = ConfigResolver::resolve($raw, 'production');
        $console = 'arn:aws:lambda:us-east-1:111111111111:function:shop-production-console';
        $mocks = new AwsMocks();
        $mocks->handler->append(new Result(['ResourceTagMappingList' => [
            self::mapping($console),
            self::mapping('arn:aws:events:us-east-1:111111111111:rule/arco-shop-production-cleanup-1a2b3c4d-scheduler', extra: ['arco:schedule' => 'cleanup']),
            self::mapping('arn:aws:events:us-east-1:111111111111:rule/arco-shop-production-gone-5e6f7a8b-scheduler', extra: ['arco:schedule' => 'gone']),
        ]]), AwsMocks::error(IamException::class, 'GetRole', 'NoSuchEntity', 404));

        $resources = [];
        foreach (self::subject($mocks)->list($config) as $resource) {
            $resources[$resource['type'] . ' ' . $resource['name']] = $resource;
        }

        $cleanup = $resources['events:rule arco-shop-production-cleanup-1a2b3c4d-scheduler'];
        self::assertSame([['type' => 'invokes', 'target' => $console]], $cleanup['relations']);
        self::assertSame('arco.php', $cleanup['source']);
        self::assertSame(['every' => '1h', 'route' => '/_arco/schedule/cleanup', 'timeout' => 120], $cleanup['options']);
        $gone = $resources['events:rule arco-shop-production-gone-5e6f7a8b-scheduler'];
        self::assertSame([['type' => 'invokes', 'target' => $console]], $gone['relations'], 'a stale rule still targets the console until a deploy deletes it');
        self::assertNull($gone['source']);
        self::assertNull($gone['options']);
        self::assertFalse($cleanup['retained'], 'a process app\'s remove deletes its schedule rules');
        self::assertFalse($gone['retained']);
    }

    /** The connector's operator role outlives a connector deleted without it: listed (remove deletes it) when it is this environment's. */
    public function test_lists_the_network_connectors_operator_role(): void
    {
        $operator = new Result(['Role' => ['RoleName' => 'arco-shop-production-network', 'Arn' => 'arn:aws:iam::111111111111:role/arco-shop-production-network',
            'Tags' => [['Key' => 'arco:app', 'Value' => 'shop'], ['Key' => 'arco:environment', 'Value' => 'production']]]]);
        $mocks = new AwsMocks();
        $mocks->handler->append(new Result(['ResourceTagMappingList' => []]), AwsMocks::error(IamException::class, 'GetRole', 'NoSuchEntity', 404), $operator);
        $clients = $mocks->clients();

        $resources = (new TaggedResources($clients->taggingApi(), new OwnershipGuard($clients)))->list($this->config());

        self::assertSame([['iam:role', 'arco-shop-production-network', false]], array_map(fn (array $r) => [$r['type'], $r['name'], $r['retained']], $resources));
        self::assertSame('arco-shop-production-network', $mocks->params[2]['RoleName']);
    }

    public function test_api_rule_and_assets_bucket_listed_and_marked_deleted(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->web('event')->environment('production')->toArray(), 'production');
        $mocks = new AwsMocks();
        $mocks->handler->append(
            new Result(['ResourceTagMappingList' => [
                self::mapping('arn:aws:apigateway:us-east-1::/apis/a1b2c3'),
                self::mapping('arn:aws:events:us-east-1:111111111111:rule/arco-shop-production-web-warm'),
                self::mapping('arn:aws:s3:::arco-web-assets-shop-production-111111111111', extra: ['arco:managed' => 'web-assets']),
                self::mapping('arn:aws:lambda:us-east-1:111111111111:function:shop-production-web'),
                self::mapping('arn:aws:logs:us-east-1:111111111111:log-group:/aws/lambda/shop-production-web'),
                self::mapping('arn:aws:s3:::shop-production-uploads-111111111111'),
            ]]),
            AwsMocks::error(IamException::class, 'GetRole', 'NoSuchEntity', 404),
        );

        $byName = [];
        foreach (self::subject($mocks)->list($config) as $resource) {
            $byName[$resource['type'] . ' ' . $resource['name']] = [$resource['retained'], $resource['source']];
        }

        self::assertSame([
            'apigateway:apis a1b2c3' => [false, 'default'],
            'events:rule arco-shop-production-web-warm' => [false, 'default'],
            'lambda:function shop-production-web' => [false, 'arco.php'], // web('event') is in arco.php
            'logs:log-group /aws/lambda/shop-production-web' => [true, 'default'],
            's3 arco-web-assets-shop-production-111111111111' => [false, 'default'],
            's3 shop-production-uploads-111111111111' => [true, null],
        ], $byName);
    }
}
