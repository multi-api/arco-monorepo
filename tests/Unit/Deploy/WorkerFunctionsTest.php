<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Deploy;

use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\ConfigResolver;
use Multiapi\Arco\Config\QueueConfig;
use Multiapi\Arco\Deploy\DeployException;
use Multiapi\Arco\Deploy\LambdaFunction;
use Multiapi\Arco\Deploy\WorkerFunctions;
use PHPUnit\Framework\TestCase;

final class WorkerFunctionsTest extends TestCase
{
    public function test_the_environment_carries_the_queue_and_the_guards_that_depend_on_it(): void
    {
        $arco = new QueueConfig('emails', tries: 4);
        $existing = new QueueConfig('legacy', tries: 2, dlq: false, existing: 'legacy');
        $noDlq = new QueueConfig('plain', dlq: false);

        self::assertSame(['APP_ENV' => 'x', 'ARCO_WORKER_QUEUE' => 'emails', 'ARCO_QUEUE_TRIES' => '4', 'ARCO_QUEUE_MAX_RECEIVES' => '6'], WorkerFunctions::environment($arco, ['APP_ENV' => 'x']));
        self::assertSame(['ARCO_WORKER_QUEUE' => 'legacy', 'ARCO_QUEUE_TRIES' => '2'], WorkerFunctions::environment($existing, []));
        self::assertArrayNotHasKey('ARCO_QUEUE_MAX_RECEIVES', WorkerFunctions::environment($noDlq, []));
    }

    public function test_the_environment_flags_a_queue_that_runs_in_maintenance(): void
    {
        self::assertSame('run', WorkerFunctions::environment(new QueueConfig('a', maintenance: 'run'), [])['ARCO_QUEUE_MAINTENANCE']);
        self::assertArrayNotHasKey('ARCO_QUEUE_MAINTENANCE', WorkerFunctions::environment(new QueueConfig('b', maintenance: 'wait'), []));
        self::assertArrayNotHasKey('ARCO_QUEUE_MAINTENANCE', WorkerFunctions::environment(new QueueConfig('c'), []));
        self::assertArrayNotHasKey('ARCO_QUEUE_MAINTENANCE', WorkerFunctions::processEnvironment(new QueueConfig('d', maintenance: 'run'), []));
    }

    public function test_settings_come_from_the_queue_and_empty_variables_are_dropped(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->kmsKey('arn:kms')->environment('production')->toArray(), 'production');
        $settings = WorkerFunctions::settings($config, new QueueConfig('emails', timeout: 90, memory: 768), 'arn:role', ['A' => '1', 'EMPTY' => '']);

        self::assertSame(90, $settings['Timeout']);
        self::assertSame(768, $settings['MemorySize']);
        self::assertSame(['Size' => 1024], $settings['EphemeralStorage']);
        self::assertSame(['Variables' => ['A' => '1']], $settings['Environment']);
        self::assertSame('arn:kms', $settings['KMSKeyArn']);
        self::assertSame('arn:role', $settings['Role']);
        self::assertArrayNotHasKey('Layers', $settings);

        $layered = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->layers(['arn:aws:lambda:us-east-1:464622532012:layer:Datadog-Extension-ARM:65'])->environment('production')->toArray(), 'production');
        self::assertSame(['arn:aws:lambda:us-east-1:464622532012:layer:Datadog-Extension-ARM:65'], WorkerFunctions::settings($layered, new QueueConfig('emails'), 'arn:role', [])['Layers']);
    }

    public function test_a_worker_that_disappears_is_reported_as_a_worker_not_as_the_console(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(AwsMocks::error(\Aws\Lambda\Exception\LambdaException::class, 'GetFunctionConfiguration', 'ResourceNotFoundException', 404));
        $function = (new WorkerFunctions($mocks->clients()->lambda(), AwsMocks::noSleep(), new \Multiapi\Arco\Deploy\Queues($mocks->clients()->sqs(), $mocks->clients()->lambda()), $mocks->clients()->taggingApi()))->function();

        try {
            $function->wait('shop-production-queue-emails');
            self::fail('expected deploy.worker_missing');
        } catch (DeployException $e) {
            self::assertSame('deploy.worker_missing', $e->key);
        }
        self::assertInstanceOf(LambdaFunction::class, $function);
    }

    private static function config(string ...$queues): \Multiapi\Arco\Config\AppConfig
    {
        $app = App::make('shop')->region('us-east-1');
        foreach ($queues as $definition) {
            $app = match ($definition) {
                'big' => $app->queue('big', batchSize: 11),
                'ten' => $app->queue('ten', batchSize: 10),
                'loops' => $app->queue('loops', recursiveLoop: 'allow'),
                'strict' => $app->queue('strict', recursiveLoop: 'terminate'),
                'orders' => $app->queue('orders', batchSize: 10, fifo: true),
                'a' => $app->queue('legacy', existing: 'arn:aws:sqs:us-east-1:222222222222:queue-a', dlq: false),
                'b' => $app->queue('legacy', existing: 'arn:aws:sqs:us-east-1:222222222222:queue-b', dlq: false),
                default => throw new \LogicException($definition),
            };
        }
        return ConfigResolver::resolve($app->environment('production', fn (\Multiapi\Arco\Config\Environment $e) => $e->account('111111111111'))->toArray(), 'production');
    }

    private const ALIAS = 'arn:aws:lambda:us-east-1:111111111111:function:shop-production-queue-%s:live';

    /**
     * @param list<array<string, mixed>> $mappings the alias's mappings
     * @return array{AwsMocks, list<array{string, array<string, mixed>}>}
     */
    private static function activate(\Multiapi\Arco\Config\AppConfig $config, string $queue, array $mappings, \Aws\Result|\Throwable ...$more): array
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            new \Aws\Result([]),                                                    // UpdateAlias
            new \Aws\Result(['AliasArn' => sprintf(self::ALIAS, $queue)]),          // GetAlias
            new \Aws\Result(['EventSourceMappings' => $mappings]),                  // ListEventSourceMappings (the alias)
            ...$more,
        );
        $clients = $mocks->clients();
        $workers = new WorkerFunctions($clients->lambda(), AwsMocks::noSleep(), new \Multiapi\Arco\Deploy\Queues($clients->sqs(), $clients->lambda()), $clients->taggingApi());
        $steps = [];
        $queueConfig = array_values(array_filter($config->queues, fn (QueueConfig $q) => $q->name === $queue))[0];
        $workers->activate($config, $queueConfig, '7', function (string $key, array $params) use (&$steps): void { $steps[] = [$key, $params]; });
        self::assertCount(0, $mocks->handler, 'every mocked call was used');
        return [$mocks, $steps];
    }

    /** @return array<string, mixed> */
    private static function call(AwsMocks $mocks, string $operation): array
    {
        $index = array_search($operation, $mocks->calls, true);
        self::assertIsInt($index, "$operation was called");
        $params = $mocks->params[$index];
        unset($params['@context'], $params['@http']);
        return $params;
    }

    public function test_a_standard_queue_above_ten_messages_a_batch_gets_a_one_second_batching_window(): void
    {
        [$mocks] = self::activate(self::config('big'), 'big', [], new \Aws\Result(['UUID' => 'u1']));
        self::assertSame(11, self::call($mocks, 'CreateEventSourceMapping')['BatchSize']);
        self::assertSame(1, self::call($mocks, 'CreateEventSourceMapping')['MaximumBatchingWindowInSeconds']);

        $arn = 'arn:aws:sqs:us-east-1:111111111111:shop-production-big';
        [$mocks] = self::activate(self::config('big'), 'big', [['UUID' => 'u1', 'EventSourceArn' => $arn]], new \Aws\Result([]));
        self::assertSame(1, self::call($mocks, 'UpdateEventSourceMapping')['MaximumBatchingWindowInSeconds']);
    }

    public function test_a_queue_with_recursive_loop_allow_sets_the_worker_recursion_config_when_it_differs(): void
    {
        [$mocks, $steps] = self::activate(
            self::config('loops'),
            'loops',
            [],
            new \Aws\Result(['UUID' => 'u1']),                                   // CreateEventSourceMapping
            new \Aws\Result(['RecursiveLoop' => 'Terminate']),                   // GetFunctionRecursionConfig
            new \Aws\Result(['RecursiveLoop' => 'Allow']),                       // PutFunctionRecursionConfig
        );
        self::assertSame(['FunctionName' => 'shop-production-queue-loops'], self::call($mocks, 'GetFunctionRecursionConfig'));
        self::assertSame(['FunctionName' => 'shop-production-queue-loops', 'RecursiveLoop' => 'Allow'], self::call($mocks, 'PutFunctionRecursionConfig'));
        self::assertContains(['deploy.worker_recursive_loop', ['queue' => 'loops', 'function' => 'shop-production-queue-loops', 'value' => 'Allow']], $steps);

        // Already Allow: read, not written, no step.
        [$mocks, $steps] = self::activate(self::config('loops'), 'loops', [], new \Aws\Result(['UUID' => 'u1']), new \Aws\Result(['RecursiveLoop' => 'Allow']));
        self::assertNotContains('PutFunctionRecursionConfig', $mocks->calls);
        self::assertSame([], array_filter($steps, fn (array $step) => $step[0] === 'deploy.worker_recursive_loop'));
    }

    public function test_recursive_loop_terminate_restores_the_aws_default_and_an_unset_option_never_touches_it(): void
    {
        [$mocks, $steps] = self::activate(
            self::config('strict'),
            'strict',
            [],
            new \Aws\Result(['UUID' => 'u1']),
            new \Aws\Result(['RecursiveLoop' => 'Allow']),
            new \Aws\Result(['RecursiveLoop' => 'Terminate']),
        );
        self::assertSame(['FunctionName' => 'shop-production-queue-strict', 'RecursiveLoop' => 'Terminate'], self::call($mocks, 'PutFunctionRecursionConfig'));
        self::assertContains(['deploy.worker_recursive_loop', ['queue' => 'strict', 'function' => 'shop-production-queue-strict', 'value' => 'Terminate']], $steps);

        [$mocks] = self::activate(self::config('ten'), 'ten', [], new \Aws\Result(['UUID' => 'u1']));
        self::assertNotContains('GetFunctionRecursionConfig', $mocks->calls);
        self::assertNotContains('PutFunctionRecursionConfig', $mocks->calls);
    }

    public function test_a_standard_queue_of_up_to_ten_clears_the_window_and_a_fifo_queue_never_sends_it(): void
    {
        [$mocks] = self::activate(self::config('ten'), 'ten', [], new \Aws\Result(['UUID' => 'u1']));
        self::assertSame(0, self::call($mocks, 'CreateEventSourceMapping')['MaximumBatchingWindowInSeconds']);

        $arn = 'arn:aws:sqs:us-east-1:111111111111:shop-production-ten';
        [$mocks] = self::activate(self::config('ten'), 'ten', [['UUID' => 'u1', 'EventSourceArn' => $arn]], new \Aws\Result([]));
        self::assertSame(0, self::call($mocks, 'UpdateEventSourceMapping')['MaximumBatchingWindowInSeconds'], 'a batch size lowered to 10 clears a window set before');

        [$mocks] = self::activate(self::config('orders'), 'orders', [], new \Aws\Result(['UUID' => 'u1']));
        self::assertArrayNotHasKey('MaximumBatchingWindowInSeconds', self::call($mocks, 'CreateEventSourceMapping'));
        $arn = 'arn:aws:sqs:us-east-1:111111111111:shop-production-orders.fifo';
        [$mocks] = self::activate(self::config('orders'), 'orders', [['UUID' => 'u1', 'EventSourceArn' => $arn]], new \Aws\Result([]));
        self::assertArrayNotHasKey('MaximumBatchingWindowInSeconds', self::call($mocks, 'UpdateEventSourceMapping'));
    }

    public function test_the_mappings_are_looked_up_by_alias_so_a_switched_queue_loses_its_old_mapping(): void
    {
        // legacy was `existing: queue-a`, now `existing: queue-b`
        [$mocks, $steps] = self::activate(
            self::config('b'),
            'legacy',
            [['UUID' => 'u-a', 'EventSourceArn' => 'arn:aws:sqs:us-east-1:222222222222:queue-a']],
            new \Aws\Result(['EventSourceMappings' => []]),                       // other consumers of queue-b
            new \Aws\Result(['UUID' => 'u-b']),                                   // CreateEventSourceMapping
            new \Aws\Result([]),                                                  // DeleteEventSourceMapping
        );

        self::assertSame(['UpdateAlias', 'GetAlias', 'ListEventSourceMappings', 'ListEventSourceMappings', 'CreateEventSourceMapping', 'DeleteEventSourceMapping'], $mocks->calls);
        self::assertSame(sprintf(self::ALIAS, 'legacy'), $mocks->params[2]['FunctionName']);
        self::assertArrayNotHasKey('EventSourceArn', $mocks->params[2], 'every mapping of the alias, whatever its queue');
        self::assertSame('arn:aws:sqs:us-east-1:222222222222:queue-b', self::call($mocks, 'CreateEventSourceMapping')['EventSourceArn']);
        self::assertSame('u-a', self::call($mocks, 'DeleteEventSourceMapping')['UUID']);
        self::assertContains(['deploy.worker_mapping_removed', ['queue' => 'legacy', 'arn' => 'arn:aws:sqs:us-east-1:222222222222:queue-a']], $steps);
    }

    public function test_the_current_mapping_is_updated_and_stale_ones_of_the_alias_are_deleted(): void
    {
        [$mocks, $steps] = self::activate(
            self::config('b'),
            'legacy',
            [
                ['UUID' => 'u-a', 'EventSourceArn' => 'arn:aws:sqs:us-east-1:222222222222:queue-a'],
                ['UUID' => 'u-b', 'EventSourceArn' => 'arn:aws:sqs:us-east-1:222222222222:queue-b'],
            ],
            new \Aws\Result([]),                                                  // UpdateEventSourceMapping
            AwsMocks::error(\Aws\Lambda\Exception\LambdaException::class, 'DeleteEventSourceMapping', 'ResourceNotFoundException', 404),
        );

        self::assertSame(['UpdateAlias', 'GetAlias', 'ListEventSourceMappings', 'UpdateEventSourceMapping', 'DeleteEventSourceMapping'], $mocks->calls);
        self::assertSame('u-b', self::call($mocks, 'UpdateEventSourceMapping')['UUID']);
        self::assertSame('u-a', self::call($mocks, 'DeleteEventSourceMapping')['UUID']);
        self::assertContains('deploy.worker_mapping_removed', array_column($steps, 0), 'a mapping already gone is still reported as removed');
        self::assertNotContains('deploy.worker_mapping_removed', \Multiapi\Arco\Cli\StepPrinter::WARNINGS, 'a step, not a warning');
    }

    public function test_settings_carry_the_vpc_config_detach_empties_it_and_none_leaves_it_out(): void
    {
        $vpc = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->environment('production', fn ($e) => $e->vpc(subnets: ['subnet-a'], securityGroups: ['sg-1', 'sg-2']))->toArray(), 'production');
        $plain = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->environment('production')->toArray(), 'production');
        $queue = new QueueConfig('emails');

        self::assertSame(['SubnetIds' => ['subnet-a'], 'SecurityGroupIds' => ['sg-1', 'sg-2'], 'Ipv6AllowedForDualStack' => false], WorkerFunctions::settings($vpc, $queue, 'arn:role', [])['VpcConfig']);
        self::assertSame(['SubnetIds' => [], 'SecurityGroupIds' => []], WorkerFunctions::settings($plain, $queue, 'arn:role', [], true)['VpcConfig']);
        self::assertArrayNotHasKey('VpcConfig', WorkerFunctions::settings($plain, $queue, 'arn:role', []));
    }

    /** @param array<string, array<string, mixed>> $queues */
    private static function processConfig(array $queues): \Multiapi\Arco\Config\AppConfig
    {
        $raw = App::make('shop')->region('us-east-1')->environment('production', fn (\Multiapi\Arco\Config\Environment $e) => $e->account('111111111111'))->toArray();
        $raw['process'] = ['language' => 'go'];
        $raw['queues'] = $queues;
        return ConfigResolver::resolve($raw, 'production');
    }

    public function test_a_process_worker_runs_node_with_the_worker_handler_and_the_queue_route(): void
    {
        $config = self::processConfig(['emails' => ['tries' => 4], 'orders' => ['fifo' => true, 'route' => '/jobs/orders']]);
        $mocks = new AwsMocks();
        $workers = new WorkerFunctions($mocks->clients()->lambda(), AwsMocks::noSleep(), new \Multiapi\Arco\Deploy\Queues($mocks->clients()->sqs(), $mocks->clients()->lambda()), $mocks->clients()->taggingApi());

        $emails = $workers->request($config, $config->queues[0], 'bucket', 'shop/production/console-h.zip', 'v1', 'arn:role', ['ARCO' => '1'], []);
        $orders = $workers->request($config, $config->queues[1], 'bucket', 'shop/production/console-h.zip', null, 'arn:role', ['ARCO' => '1'], []);

        self::assertSame('nodejs24.x', $emails->runtime);
        self::assertSame('worker.handler', $emails->handler);
        self::assertSame(['ARCO' => '1', 'ARCO_WORKER_QUEUE' => 'emails', 'ARCO_QUEUE_ROUTE' => '/_arco/queues/emails'], $emails->settings['Environment']['Variables']);
        self::assertSame(['ARCO' => '1', 'ARCO_WORKER_QUEUE' => 'orders', 'ARCO_QUEUE_ROUTE' => '/jobs/orders', 'ARCO_QUEUE_FIFO' => '1'], $orders->settings['Environment']['Variables']);
        self::assertSame(['S3Bucket' => 'bucket', 'S3Key' => 'shop/production/console-h.zip', 'S3ObjectVersion' => 'v1'], $emails->code);
        self::assertSame([], $mocks->calls, 'a request is only built');
    }

    public function test_a_php_worker_keeps_the_provided_runtime_and_its_handler(): void
    {
        $config = self::config('ten');
        $mocks = new AwsMocks();
        $workers = new WorkerFunctions($mocks->clients()->lambda(), AwsMocks::noSleep(), new \Multiapi\Arco\Deploy\Queues($mocks->clients()->sqs(), $mocks->clients()->lambda()), $mocks->clients()->taggingApi());

        $request = $workers->request($config, $config->queues[0], 'bucket', 'key.zip', null, 'arn:role', ['A' => '1'], []);

        self::assertSame('provided.al2023', $request->runtime);
        self::assertSame('arco.worker', $request->handler);
        self::assertSame(['A' => '1', 'ARCO_WORKER_QUEUE' => 'ten', 'ARCO_QUEUE_TRIES' => '3', 'ARCO_QUEUE_MAX_RECEIVES' => '5'], $request->settings['Environment']['Variables']);
    }

    public function test_the_managed_runtime_is_in_the_settings_only_when_switched_on(): void
    {
        $managed = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->managed()->environment('production')->toArray(), 'production');
        $plain = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->environment('production')->toArray(), 'production');

        $settings = WorkerFunctions::settings($managed, new QueueConfig('emails'), 'arn:role', []);

        self::assertSame('custom', $settings['Runtime']);
        self::assertSame(['RuntimeArn' => 'arn:aws:lambda:us-east-1:742779410713:runtime/arco-php-85', 'RuntimeAlias' => 'c1'], $settings['RuntimeConfig']);
        $settings = WorkerFunctions::settings($plain, new QueueConfig('emails'), 'arn:role', []);
        self::assertArrayNotHasKey('Runtime', $settings);
        self::assertArrayNotHasKey('RuntimeConfig', $settings);
    }
}
