<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Laravel;

use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Log\LogManager;
use Multiapi\Arco\Laravel\ArcoServiceProvider;
use Multiapi\Arco\Laravel\Http\ShareRequestId;
use Multiapi\Arco\Laravel\Storage\CloudFrontUrls;
use Multiapi\Arco\Tests\Unit\Laravel\Fixtures\CdnTestKey;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ArcoServiceProviderTest extends TestCase
{
    protected function tearDown(): void
    {
        TrustProxies::flushState();
        CloudFrontUrls::flushState();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        ArcoServiceProvider::$log = null;
        unset(
            $_SERVER['ARCO_CDN_KEY'],
            $_SERVER['ARCO'], $_SERVER['AWS_ACCESS_KEY_ID'], $_SERVER['AWS_SECRET_ACCESS_KEY'], $_SERVER['AWS_SESSION_TOKEN'],
            $_SERVER['AWS_REGION'], $_SERVER['AWS_DEFAULT_REGION'], $_SERVER['ARCO_STORAGE'], $_SERVER['ARCO_CACHE_TABLE'],
            $_SERVER['ARCO_FAILED_JOBS_TABLE'], $_SERVER['AWS_USE_PATH_STYLE_ENDPOINT'], $_SERVER['SES_REGION'],
            $_SERVER['ARCO_REQUEST_ID'], $_SERVER['_X_AMZN_TRACE_ID'], $_SERVER['ARCO_RELEASE_DB_CONNECTIONS'],
        );
    }

    private static function lambdaCredentials(): void
    {
        $_SERVER['ARCO'] = '1';
        $_SERVER['AWS_ACCESS_KEY_ID'] = 'ASIA1';
        $_SERVER['AWS_SECRET_ACCESS_KEY'] = 'secret';
        $_SERVER['AWS_SESSION_TOKEN'] = 'session';
        $_SERVER['AWS_REGION'] = 'sa-east-1';
    }

    /** @param array<string, mixed> $config */
    private static function registered(array $config): Repository
    {
        $app = new Application(sys_get_temp_dir());
        $app->instance('config', new Repository($config));
        (new ArcoServiceProvider($app))->register();
        $repository = $app->make('config');
        self::assertInstanceOf(Repository::class, $repository);
        return $repository;
    }

    public function test_every_storage_becomes_a_named_s3_disk_carrying_the_session_token(): void
    {
        self::lambdaCredentials();
        $_SERVER['ARCO_STORAGE'] = '{"uploads":{"bucket":"shop-prod-uploads","url":"https://shop-prod-uploads.s3.sa-east-1.amazonaws.com"},'
            . '"media":{"bucket":"shop-prod-media","url":"https://shop-prod-media.s3.sa-east-1.amazonaws.com"}}';

        $config = self::registered(['filesystems' => ['disks' => ['local' => ['driver' => 'local']]]]);

        self::assertSame([
            'driver' => 's3',
            'bucket' => 'shop-prod-uploads',
            'region' => 'sa-east-1',
            'url' => 'https://shop-prod-uploads.s3.sa-east-1.amazonaws.com',
            'key' => 'ASIA1',
            'secret' => 'secret',
            'token' => 'session',
        ], $config->get('filesystems.disks.uploads'));
        self::assertSame('shop-prod-media', $config->get('filesystems.disks.media.bucket'));
        self::assertSame('session', $config->get('filesystems.disks.media.token'));
        self::assertSame(['driver' => 'local'], $config->get('filesystems.disks.local'));
    }

    public function test_named_disks_use_path_style_when_arco_says_so(): void
    {
        self::lambdaCredentials();
        $_SERVER['ARCO_STORAGE'] = '{"uploads":{"bucket":"b","url":"http://localhost:4566/b"}}';
        self::assertNull(self::registered([])->get('filesystems.disks.uploads.use_path_style_endpoint'));

        $_SERVER['AWS_USE_PATH_STYLE_ENDPOINT'] = 'true';
        self::assertTrue(self::registered([])->get('filesystems.disks.uploads.use_path_style_endpoint'));
    }

    public function test_the_region_falls_back_to_aws_default_region(): void
    {
        self::lambdaCredentials();
        unset($_SERVER['AWS_REGION']);
        $_SERVER['AWS_DEFAULT_REGION'] = 'us-east-2';
        $_SERVER['ARCO_STORAGE'] = '{"uploads":{"bucket":"b","url":"https://b"}}';

        self::assertSame('us-east-2', self::registered([])->get('filesystems.disks.uploads.region'));
    }

    public function test_an_app_disk_with_the_same_name_is_left_untouched_and_logged(): void
    {
        self::lambdaCredentials();
        $lines = [];
        ArcoServiceProvider::$log = static function (array $line) use (&$lines): void { $lines[] = $line; };
        $_SERVER['ARCO_STORAGE'] = '{"uploads":{"bucket":"shop-prod-uploads","url":"https://u"},"media":{"bucket":"shop-prod-media","url":"https://m"}}';
        $mine = ['driver' => 'local', 'root' => '/tmp/uploads'];

        $config = self::registered(['filesystems' => ['disks' => ['uploads' => $mine]]]);

        self::assertSame($mine, $config->get('filesystems.disks.uploads'));
        self::assertSame('shop-prod-media', $config->get('filesystems.disks.media.bucket'));
        self::assertSame([['arco' => 'disk_skipped', 'disk' => 'uploads', 'bucket' => 'shop-prod-uploads', 'reason' => 'the app defines this disk']], $lines);
    }

    public function test_an_arco_cache_table_gets_its_key_value_and_expires_at_attributes(): void
    {
        self::lambdaCredentials();
        $_SERVER['ARCO_CACHE_TABLE'] = 'shop-prod-cache';

        $config = self::registered(['cache' => ['stores' => ['dynamodb' => [
            'driver' => 'dynamodb', 'key' => 'ASIA1', 'secret' => 'secret', 'region' => 'sa-east-1',
            'table' => 'cache', 'attributes' => ['key' => 'id', 'value' => 'value', 'expiration' => 'ttl'],
        ]]]]);

        self::assertSame('shop-prod-cache', $config->get('cache.stores.dynamodb.table'));
        self::assertSame(['key' => 'key', 'value' => 'value', 'expiration' => 'expires_at'], $config->get('cache.stores.dynamodb.attributes'));
        self::assertSame('session', $config->get('cache.stores.dynamodb.token'));
        self::assertSame('dynamodb', $config->get('cache.stores.dynamodb.driver'));
    }

    public function test_an_arco_cache_table_gets_a_store_when_the_app_has_none(): void
    {
        self::lambdaCredentials();
        $_SERVER['ARCO_CACHE_TABLE'] = 'shop-prod-cache';

        self::assertSame([
            'driver' => 'dynamodb', 'region' => 'sa-east-1', 'key' => 'ASIA1', 'secret' => 'secret', 'token' => 'session',
            'table' => 'shop-prod-cache', 'attributes' => ['key' => 'key', 'value' => 'value', 'expiration' => 'expires_at'],
        ], self::registered(['cache' => ['default' => 'file']])->get('cache.stores.dynamodb'));
    }

    public function test_a_cache_table_arco_did_not_create_keeps_the_apps_attributes(): void
    {
        self::lambdaCredentials();
        $store = ['driver' => 'dynamodb', 'table' => 'their-cache', 'attributes' => ['key' => 'id', 'value' => 'value', 'expiration' => 'ttl']];

        self::assertSame($store, self::registered(['cache' => ['stores' => ['dynamodb' => $store]]])->get('cache.stores.dynamodb'));
    }

    public function test_the_failed_jobs_table_wires_the_dynamodb_failed_job_provider(): void
    {
        self::lambdaCredentials();
        $_SERVER['ARCO_FAILED_JOBS_TABLE'] = 'shop-prod-failed-jobs';

        $config = self::registered(['queue' => ['failed' => ['driver' => 'database-uuids', 'database' => 'sqlite', 'table' => 'failed_jobs']]]);

        self::assertSame([
            'driver' => 'dynamodb',
            'database' => 'sqlite',
            'table' => 'shop-prod-failed-jobs',
            'region' => 'sa-east-1',
            'key' => 'ASIA1',
            'secret' => 'secret',
            'token' => 'session',
        ], $config->get('queue.failed'));
    }

    public function test_nothing_changes_without_the_variables_or_outside_arco(): void
    {
        $app = [
            'filesystems' => ['disks' => ['local' => ['driver' => 'local']]],
            'cache' => ['stores' => ['dynamodb' => ['driver' => 'dynamodb', 'table' => 'cache', 'attributes' => ['key' => 'id']]]],
            'queue' => ['failed' => ['driver' => 'database-uuids', 'table' => 'failed_jobs']],
        ];
        self::lambdaCredentials();
        self::assertSame($app, self::registered($app)->all());

        unset($_SERVER['ARCO']);
        $_SERVER['ARCO_STORAGE'] = '{"uploads":{"bucket":"b","url":"https://b"}}';
        $_SERVER['ARCO_CACHE_TABLE'] = 'shop-prod-cache';
        $_SERVER['ARCO_FAILED_JOBS_TABLE'] = 'shop-prod-failed-jobs';
        self::assertSame($app, self::registered($app)->all());
    }

    public function test_malformed_storage_json_is_ignored(): void
    {
        self::lambdaCredentials();
        $_SERVER['ARCO_STORAGE'] = '{not json';

        self::assertNull(self::registered([])->get('filesystems.disks'));
    }

    private static function trusted(): mixed
    {
        return (new ReflectionClass(TrustProxies::class))->getStaticPropertyValue('alwaysTrustProxies');
    }

    public function test_trusts_proxies_only_on_arco(): void
    {
        (new ArcoServiceProvider(new Application(sys_get_temp_dir())))->register();
        self::assertNull(self::trusted());

        $_SERVER['ARCO'] = '1';
        (new ArcoServiceProvider(new Application(sys_get_temp_dir())))->register();
        self::assertSame('*', self::trusted());
    }

    public function test_adds_the_session_token_to_aws_clients_configured_with_the_function_key(): void
    {
        $app = new Application(sys_get_temp_dir());
        $app->instance('config', new Repository([
            'cache' => ['stores' => ['dynamodb' => ['driver' => 'dynamodb', 'key' => 'AKIA1', 'secret' => 's'], 'file' => ['driver' => 'file']]],
            'queue' => ['connections' => ['sqs' => ['driver' => 'sqs', 'key' => 'AKIA1', 'secret' => 's']]],
            'filesystems' => ['disks' => [
                's3' => ['driver' => 's3', 'key' => 'AKIA1', 'secret' => 's'],
                'other' => ['driver' => 's3', 'key' => 'AKIA-OTHER', 'secret' => 'x'],
                'pinned' => ['driver' => 's3', 'key' => 'AKIA1', 'secret' => 's', 'token' => 'mine'],
            ]],
            'services' => ['ses' => ['key' => 'AKIA1', 'secret' => 's'], 'textract' => ['key' => 'AKIA1', 'secret' => 's', 'region' => 'us-east-1']],
            'queue_failed_like' => ['failed' => ['driver' => 'dynamodb', 'key' => 'AKIA1', 'secret' => 's']],
        ]));
        $_SERVER['ARCO'] = '1';
        $_SERVER['AWS_ACCESS_KEY_ID'] = 'AKIA1';
        $_SERVER['AWS_SESSION_TOKEN'] = 'session';

        (new ArcoServiceProvider($app))->register();

        $config = $app->make('config');
        self::assertSame('session', $config->get('cache.stores.dynamodb.token'));
        self::assertSame('session', $config->get('queue.connections.sqs.token'));
        self::assertSame('session', $config->get('filesystems.disks.s3.token'));
        self::assertSame('session', $config->get('services.ses.token'));
        self::assertSame('session', $config->get('services.textract.token'));
        self::assertSame('session', $config->get('queue_failed_like.failed.token'));
        self::assertNull($config->get('filesystems.disks.other.token'));
        self::assertSame('mine', $config->get('filesystems.disks.pinned.token'));
        self::assertNull($config->get('cache.stores.file.token'));
    }

    /**
     * Laravel's stock services.ses region is AWS_DEFAULT_REGION, which Lambda sets to the function's region: in one
     * without SES (sa-west-1) the mailer would fail. SES_REGION points it elsewhere (us-east-1, say).
     */
    public function test_ses_region_overrides_the_ses_region(): void
    {
        $app = new Application(sys_get_temp_dir());
        $app->instance('config', new Repository(['services' => ['ses' => ['key' => 'AKIA1', 'secret' => 's', 'region' => 'sa-west-1']]]));
        $_SERVER['ARCO'] = '1';
        $_SERVER['SES_REGION'] = 'us-east-1';

        (new ArcoServiceProvider($app))->register();

        self::assertSame('us-east-1', $app->make('config')->get('services.ses.region'));
    }

    public function test_without_ses_region_the_ses_region_is_left_alone(): void
    {
        $app = new Application(sys_get_temp_dir());
        $app->instance('config', new Repository(['services' => ['ses' => ['key' => 'AKIA1', 'secret' => 's', 'region' => 'eu-west-1']]]));
        $_SERVER['ARCO'] = '1';

        (new ArcoServiceProvider($app))->register();

        self::assertSame('eu-west-1', $app->make('config')->get('services.ses.region'));
    }

    public function test_leaves_config_alone_outside_arco(): void
    {
        $app = new Application(sys_get_temp_dir());
        $app->instance('config', new Repository(['cache' => ['stores' => ['dynamodb' => ['driver' => 'dynamodb', 'key' => 'AKIA1']]]]));
        $_SERVER['AWS_ACCESS_KEY_ID'] = 'AKIA1';
        $_SERVER['AWS_SESSION_TOKEN'] = 'session';

        (new ArcoServiceProvider($app))->register();

        self::assertNull($app->make('config')->get('cache.stores.dynamodb.token'));
    }

    public function test_on_arco_logs_go_to_stderr_as_json_and_sessions_leave_files(): void
    {
        $app = new Application(sys_get_temp_dir());
        $app->instance('config', new Repository([
            'session' => ['driver' => 'file'],
            'logging' => ['default' => 'stack', 'channels' => [
                'stderr' => ['driver' => 'monolog', 'formatter' => null],
                'emergency' => ['path' => '/var/task/storage/logs/laravel.log'],
            ]],
        ]));
        $_SERVER['ARCO'] = '1';

        (new ArcoServiceProvider($app))->register();

        $config = $app->make('config');
        self::assertSame('cookie', $config->get('session.driver'));
        self::assertSame('stderr', $config->get('logging.default'));
        self::assertSame('Monolog\\Formatter\\JsonFormatter', $config->get('logging.channels.stderr.formatter'));
        self::assertSame(['includeStacktraces' => true], $config->get('logging.channels.stderr.formatter_with'));
        self::assertSame('monolog', $config->get('logging.channels.emergency.driver'));
    }

    public function test_keeps_logging_and_session_choices_the_app_made(): void
    {
        $app = new Application(sys_get_temp_dir());
        $app->instance('config', new Repository([
            'session' => ['driver' => 'database'],
            'logging' => ['default' => 'lambda', 'channels' => ['stderr' => ['driver' => 'monolog', 'formatter' => 'App\\MyFormatter']]],
        ]));
        $_SERVER['ARCO'] = '1';

        (new ArcoServiceProvider($app))->register();

        $config = $app->make('config');
        self::assertSame('database', $config->get('session.driver'));
        self::assertSame('lambda', $config->get('logging.default'));
        self::assertSame('App\\MyFormatter', $config->get('logging.channels.stderr.formatter'));
    }

    public function test_request_id_prefers_the_callers_header_then_aws_ids(): void
    {
        $request = Request::create('/');
        self::assertNull(ShareRequestId::requestId($request));

        $request->headers->set('X-Amzn-Trace-Id', 'Root=1-abc');
        self::assertSame('Root=1-abc', ShareRequestId::requestId($request));

        $request->headers->set('X-Request-ID', 'mine');
        self::assertSame('mine', ShareRequestId::requestId($request));
    }

    public function test_request_id_is_shared_with_the_log_context(): void
    {
        $logger = new class extends \Psr\Log\AbstractLogger {
            /** @var array<string, mixed> */
            public array $context = [];
            public function shareContext(array $context): void { $this->context = $context; }
            public function log($level, \Stringable|string $message, array $context = []): void {}
        };
        $request = Request::create('/');
        $request->headers->set('X-Amzn-RequestId', 'req-1');

        (new ShareRequestId($logger))->handle($request, fn () => 'ok');

        self::assertSame(['requestId' => 'req-1'], $logger->context);
    }

    public function test_the_trace_id_of_the_front_end_is_shared_with_the_request_id(): void
    {
        $logger = new class extends \Psr\Log\AbstractLogger {
            /** @var array<string, mixed> */
            public array $context = [];
            public function shareContext(array $context): void { $this->context = $context; }
            public function log($level, \Stringable|string $message, array $context = []): void {}
        };
        $request = Request::create('/');
        $request->headers->set('X-Amzn-RequestId', 'req-1');
        $request->headers->set('X-Amzn-Trace-Id', 'Root=1-6543210f-0123456789abcdef01234567;Sampled=0');

        (new ShareRequestId($logger))->handle($request, fn () => 'ok');

        self::assertSame(['requestId' => 'req-1', 'traceId' => '1-6543210f-0123456789abcdef01234567'], $logger->context);
    }

    public function test_a_console_command_logs_with_its_invocation_id_and_trace(): void
    {
        $_SERVER['ARCO'] = '1';
        $_SERVER['ARCO_REQUEST_ID'] = 'inv-1';
        $_SERVER['_X_AMZN_TRACE_ID'] = 'Root=1-6543210f-0123456789abcdef01234567;Parent=0123456789abcdef;Sampled=1';
        $app = new Application(sys_get_temp_dir());
        $app->instance('config', new Repository([]));

        (new ArcoServiceProvider($app))->boot();

        $log = $app->make('log');
        self::assertInstanceOf(LogManager::class, $log);
        self::assertSame(['requestId' => 'inv-1', 'traceId' => '1-6543210f-0123456789abcdef01234567'], $log->sharedContext());
    }

    public function test_outside_the_console_function_nothing_is_shared(): void
    {
        $_SERVER['ARCO'] = '1';
        $app = new Application(sys_get_temp_dir());
        $app->instance('config', new Repository([]));

        (new ArcoServiceProvider($app))->boot();

        $log = $app->make('log');
        self::assertInstanceOf(LogManager::class, $log);
        self::assertSame([], $log->sharedContext());
    }

    /** @return object{disconnects: int} the one connection of a database manager bound in $app */
    private static function fakeDatabase(Application $app): object
    {
        $connection = new class () {
            public int $disconnects = 0;
            public function disconnect(): void { $this->disconnects++; }
        };
        $app->instance('db', new class ($connection) {
            public function __construct(public readonly object $connection) {}
            /** @return array<string, object> */
            public function getConnections(): array { return ['mysql' => $this->connection]; }
        });
        return $connection;
    }

    public function test_with_release_database_connections_octane_closes_the_connections_after_each_request(): void
    {
        $_SERVER['ARCO'] = '1';
        $_SERVER['ARCO_RELEASE_DB_CONNECTIONS'] = '1';
        $app = new Application(sys_get_temp_dir());
        $app->instance('config', new Repository([]));
        $connection = self::fakeDatabase($app);

        (new ArcoServiceProvider($app))->boot();
        $app->make('events')->dispatch('Laravel\\Octane\\Events\\RequestTerminated');

        self::assertSame(1, $connection->disconnects);
    }

    public function test_without_release_database_connections_octane_keeps_the_connections(): void
    {
        $_SERVER['ARCO'] = '1';
        $app = new Application(sys_get_temp_dir());
        $app->instance('config', new Repository([]));
        $connection = self::fakeDatabase($app);

        (new ArcoServiceProvider($app))->boot();
        $app->make('events')->dispatch('Laravel\\Octane\\Events\\RequestTerminated');

        self::assertSame(0, $connection->disconnects);
    }

    private const CDN_STORAGE = '{"files":{"bucket":"shop-prod-files","url":"https://shop.example.com/files","cdn":{"url":"https://shop.example.com/files"}},'
        . '"exports":{"bucket":"shop-prod-exports","url":"https://shop-prod-exports.s3.sa-east-1.amazonaws.com"}}';

    /** An app whose default disk is Laravel's stock s3 disk pointed at the cdn storage's bucket (FILESYSTEM_DISK=s3, AWS_BUCKET). */
    private static function cdnApp(): FilesystemManager
    {
        self::lambdaCredentials();
        $_SERVER['ARCO_STORAGE'] = self::CDN_STORAGE;
        $app = new Application(sys_get_temp_dir());
        $app->instance('config', new Repository(['filesystems' => [
            'default' => 's3',
            'disks' => [
                'local' => ['driver' => 'local', 'root' => sys_get_temp_dir()],
                'payroll' => [
                    'driver' => 's3', 'key' => 'ASIA1', 'secret' => 'secret', 'region' => 'sa-east-1',
                    'bucket' => 'shop-prod-files', 'root' => 'payroll',
                ],
                's3' => [
                    'driver' => 's3', 'key' => 'ASIA1', 'secret' => 'secret', 'region' => 'sa-east-1',
                    'bucket' => 'shop-prod-files', 'url' => 'https://shop.example.com/files',
                ],
            ],
        ]]));
        (new ArcoServiceProvider($app))->register();
        $app->register(FilesystemServiceProvider::class);
        Facade::setFacadeApplication($app);
        $manager = $app->make('filesystem');
        self::assertInstanceOf(FilesystemManager::class, $manager);
        return $manager;
    }

    public function test_a_cdn_storage_disk_signs_temporary_urls_through_cloudfront(): void
    {
        $_SERVER['ARCO_CDN_KEY'] = CdnTestKey::json();
        $expires = time() + 300;

        $url = self::cdnApp()->disk('files')->temporaryUrl('payroll/a b.pdf', new \DateTimeImmutable("@$expires"), [
            'ResponseContentDisposition' => 'attachment; filename="a b.pdf"',
        ]);

        self::assertStringStartsWith('https://shop.example.com/files/payroll/a%20b.pdf?response-content-disposition=attachment%3B%20filename%3D%22a%20b.pdf%22&Expires=', $url);
        CdnTestKey::assertSigned($url, $expires);
    }

    public function test_the_default_stock_s3_disk_on_a_cdn_bucket_signs_through_cloudfront(): void
    {
        $_SERVER['ARCO_CDN_KEY'] = CdnTestKey::json();
        $expires = time() + 300;
        self::cdnApp();

        $url = Storage::temporaryUrl('a.pdf', new \DateTimeImmutable("@$expires"));

        self::assertStringStartsWith('https://shop.example.com/files/a.pdf?Expires=', $url);
        CdnTestKey::assertSigned($url, $expires);
        self::assertSame('https://shop.example.com/files/a.pdf', Storage::url('a.pdf'));
    }

    public function test_an_app_disk_with_a_root_on_a_cdn_bucket_signs_the_full_key(): void
    {
        $_SERVER['ARCO_CDN_KEY'] = CdnTestKey::json();
        $expires = time() + 300;

        $url = self::cdnApp()->disk('payroll')->temporaryUrl('a.pdf', new \DateTimeImmutable("@$expires"));

        self::assertStringStartsWith('https://shop.example.com/files/payroll/a.pdf?Expires=', $url);
        CdnTestKey::assertSigned($url, $expires);
    }

    public function test_a_disk_on_another_bucket_keeps_s3_presigning(): void
    {
        $_SERVER['ARCO_CDN_KEY'] = CdnTestKey::json();

        $url = self::cdnApp()->disk('exports')->temporaryUrl('a.pdf', new \DateTimeImmutable('+5 minutes'));

        self::assertStringContainsString('shop-prod-exports', $url);
        self::assertStringNotContainsString('shop.example.com', $url);
        self::assertStringContainsString('X-Amz-Signature=', $url);
    }

    public function test_temporary_upload_urls_of_a_cdn_disk_stay_s3_presigned(): void
    {
        $_SERVER['ARCO_CDN_KEY'] = CdnTestKey::json();

        $upload = self::cdnApp()->disk('files')->temporaryUploadUrl('a.pdf', new \DateTimeImmutable('+5 minutes'));

        self::assertIsArray($upload);
        self::assertIsString($upload['url']);
        self::assertStringContainsString('shop-prod-files', $upload['url']);
        self::assertStringContainsString('X-Amz-Signature=', $upload['url']);
    }

    public function test_an_invalid_cdn_key_keeps_s3_presigning_and_logs_once(): void
    {
        $lines = [];
        ArcoServiceProvider::$log = static function (array $line) use (&$lines): void { $lines[] = $line; };
        $_SERVER['ARCO_CDN_KEY'] = '{"keyPairId":"K1","privateKey":"not a key"}';

        $manager = self::cdnApp();
        $first = $manager->disk('files')->temporaryUrl('a.pdf', new \DateTimeImmutable('+5 minutes'));
        $second = self::cdnApp()->temporaryUrl('a.pdf', new \DateTimeImmutable('+5 minutes'));

        self::assertStringContainsString('X-Amz-Signature=', $first);
        self::assertStringContainsString('X-Amz-Signature=', $second);
        self::assertSame([['arco' => 'cdn_key_invalid']], $lines);
    }

    public function test_storage_without_cdn_never_reads_the_cdn_key(): void
    {
        $lines = [];
        ArcoServiceProvider::$log = static function (array $line) use (&$lines): void { $lines[] = $line; };
        self::lambdaCredentials();
        $_SERVER['ARCO_STORAGE'] = '{"exports":{"bucket":"shop-prod-exports","url":"https://e"}}';
        $_SERVER['ARCO_CDN_KEY'] = 'not json';
        $app = new Application(sys_get_temp_dir());
        $app->instance('config', new Repository(['filesystems' => ['disks' => []]]));
        (new ArcoServiceProvider($app))->register();
        $app->register(FilesystemServiceProvider::class);

        $url = $app->make('filesystem')->disk('exports')->temporaryUrl('a.pdf', new \DateTimeImmutable('+5 minutes'));

        self::assertStringContainsString('X-Amz-Signature=', $url);
        self::assertSame([], $lines);
    }
}
