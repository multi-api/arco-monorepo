<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Laravel;

use Multiapi\Arco\ConsoleRuntime\Telemetry;
use Multiapi\Arco\Laravel\Http\BufferedResponseWriter;
use Multiapi\Arco\Laravel\Http\LambdaHttpLoop;
use Multiapi\Arco\Laravel\Http\LoopOptions;
use Multiapi\Arco\Laravel\Queue\RuntimeApiClient;
use Multiapi\Arco\Tests\Support\RuntimeApiEmulator;
use Multiapi\Arco\Tests\Support\TempPaths;
use Multiapi\Arco\Tests\Unit\Laravel\Fixtures\HttpTestApp;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class LambdaHttpLoopTest extends TestCase
{
    private HttpTestApp $test;
    private LambdaHttpLoop $loop;
    private ?RuntimeApiEmulator $api = null;
    private ?Process $process = null;

    protected function setUp(): void
    {
        $this->test = new HttpTestApp(TempPaths::path('arco-http-app-'));
        $this->loop = new LambdaHttpLoop($this->test->app, new RuntimeApiClient('127.0.0.1:1'), ['/usage', '/boom', '/pdf', '/cookies', '/stream', '/stream-flushed', '/file', '/state', '/locale', '/transaction', '/flash', '/read-flash', '/hooks/*']);
    }

    protected function tearDown(): void
    {
        $this->api?->stop();
        $this->process?->stop(1);
        $this->test->tearDown();
        unset($_SERVER['ARCO_RELEASE_DB_CONNECTIONS']);
    }

    /**
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private static function event(string $method, string $path, string $query = '', array $override = []): array
    {
        return array_replace_recursive([
            'version' => '2.0',
            'rawPath' => $path,
            'rawQueryString' => $query,
            'headers' => ['host' => 'abc.lambda-url.us-east-1.on.aws'],
            'requestContext' => [
                'domainName' => 'abc.lambda-url.us-east-1.on.aws',
                'http' => ['method' => $method, 'path' => $path, 'sourceIp' => '5.6.7.8'],
            ],
            'isBase64Encoded' => false,
        ], $override);
    }

    /**
     * @param array<string, mixed> $event
     * @return array<string, mixed>
     */
    private function handle(array $event): array
    {
        return $this->loop->handle($event, 'req-1', null);
    }

    /**
     * @param array<string, mixed> $event
     * @return array<string, mixed>
     */
    private function handleBehindCloudFront(array $event): array
    {
        $loop = new LambdaHttpLoop($this->test->app, new RuntimeApiClient('127.0.0.1:1'), ['/usage'], null, true);
        return $loop->handle($event, 'req-1', null);
    }

    /** @param array<string, mixed> $response @return array<string, mixed> */
    private static function json(array $response): array
    {
        $body = $response['body'];
        self::assertIsString($body);
        $decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        return $decoded;
    }

    /**
     * The connection the requests used. Octane warms `db` into the booted app and hands the manager each request's
     * sandbox, so between requests the manager reads no config: the open connection is taken as it is.
     */
    private function connection(): \Illuminate\Database\Connection
    {
        $connection = $this->test->app->make('db')->getConnections()['testing'] ?? null;
        self::assertInstanceOf(\Illuminate\Database\Connection::class, $connection);
        return $connection;
    }

    public function test_a_listed_route_runs_through_the_app(): void
    {
        $response = $this->handle(self::event('POST', '/usage', 'x=1', [
            'headers' => ['content-type' => 'application/json'],
            'body' => '{"n":1}',
        ]));

        self::assertSame(200, $response['statusCode']);
        $json = self::json($response);
        self::assertSame(['x' => '1'], $json['query']);
        self::assertSame(['n' => 1], $json['body']);
        self::assertTrue($json['secure']);
        self::assertFalse($json['console']);
    }

    public function test_an_unlisted_path_is_not_served(): void
    {
        $response = $this->handle(self::event('GET', '/other'));

        self::assertSame(404, $response['statusCode']);
        self::assertSame('', $response['body']);
        self::assertSame('not-served', $response['headers']['x-arco-http']);
        self::assertSame([], $this->test->hits);
    }

    public function test_behind_cloudfront_an_unlisted_path_reaches_the_app(): void
    {
        // The routes only shape the CloudFront behaviors; the function serves whatever arrives through the domain.
        $response = $this->handleBehindCloudFront(self::event('GET', '/other'));

        self::assertSame(200, $response['statusCode']);
        self::assertArrayNotHasKey('x-arco-http', $response['headers']);
        self::assertSame(['/other'], $this->test->hits);
    }

    public function test_behind_cloudfront_the_check_path_is_still_not_served(): void
    {
        $response = $this->handleBehindCloudFront(self::event('GET', '/.arco-http-check'));

        self::assertSame(404, $response['statusCode']);
        self::assertSame('not-served', $response['headers']['x-arco-http']);
        self::assertSame([], $this->test->hits);
    }

    public function test_the_check_path_is_not_served(): void
    {
        $loop = new LambdaHttpLoop($this->test->app, new RuntimeApiClient('127.0.0.1:1'), ['/*']);
        foreach (['/.arco-http-check', '/.arco-http-check/'] as $path) {
            $response = $loop->handle(self::event('GET', $path), 'req-1', null);
            self::assertSame(404, $response['statusCode']);
            self::assertSame('', $response['body']);
            self::assertSame('not-served', $response['headers']['x-arco-http']);
        }
        self::assertSame([], $this->test->hits);
    }

    public function test_the_path_is_matched_decoded(): void
    {
        // %2E%2Earco... decodes to the check path; an encoded listed path is served.
        $response = $this->handle(self::event('GET', '/%75sage'));
        self::assertSame(200, $response['statusCode']);
        $loop = new LambdaHttpLoop($this->test->app, new RuntimeApiClient('127.0.0.1:1'), ['/*']);
        $check = $loop->handle(self::event('GET', '/%2Earco-http-check'), 'req-1', null);
        self::assertSame(404, $check['statusCode']);
    }

    public function test_forwarded_headers_from_the_caller_are_replaced(): void
    {
        $response = $this->handle(self::event('GET', '/usage', '', ['headers' => [
            'x-forwarded-for' => '1.2.3.4',
            'x-forwarded-host' => 'evil.test',
            'x-forwarded-proto' => 'http',
            'x-forwarded-port' => '80',
            'forwarded' => 'for=9.9.9.9',
        ]]));

        $json = self::json($response);
        self::assertSame('5.6.7.8', $json['ip']);
        self::assertSame('abc.lambda-url.us-east-1.on.aws', $json['host']);
        self::assertTrue($json['secure']);
        self::assertNull($json['forwarded']);
    }

    public function test_trusted_proxy_reads_the_host_and_the_client_ip_from_cloudfront(): void
    {
        $json = self::json($this->handleBehindCloudFront(self::event('GET', '/usage', '', ['headers' => [
            'x-forwarded-host' => 'example.com',
            'cloudfront-viewer-address' => '203.0.113.7:443',
        ]])));

        self::assertSame('example.com', $json['host']);
        self::assertSame('203.0.113.7', $json['ip']);
        self::assertTrue($json['secure']);
    }

    public function test_ipv6_viewer_address(): void
    {
        foreach (['2001:db8::1:443', '[2001:db8::1]:443'] as $address) {
            $json = self::json($this->handleBehindCloudFront(self::event('GET', '/usage', '', ['headers' => [
                'x-forwarded-host' => 'example.com',
                'cloudfront-viewer-address' => $address,
            ]])));
            self::assertSame('2001:db8::1', $json['ip'], $address);
        }
    }

    public function test_trusted_proxy_still_drops_the_callers_forwarded_for_and_forwarded(): void
    {
        $json = self::json($this->handleBehindCloudFront(self::event('GET', '/usage', '', ['headers' => [
            'x-forwarded-for' => '1.2.3.4',
            'x-forwarded-proto' => 'http',
            'x-forwarded-port' => '80',
            'forwarded' => 'for=9.9.9.9',
            'x-forwarded-host' => 'example.com',
        ]])));

        self::assertSame('5.6.7.8', $json['ip']);
        self::assertSame('example.com', $json['host']);
        self::assertTrue($json['secure']);
        self::assertNull($json['forwarded']);
    }

    public function test_trusted_proxy_falls_back_to_the_event_without_or_with_invalid_headers(): void
    {
        $json = self::json($this->handleBehindCloudFront(self::event('GET', '/usage')));
        self::assertSame('5.6.7.8', $json['ip']);
        self::assertSame('abc.lambda-url.us-east-1.on.aws', $json['host']);

        foreach (['garbage', '999.1.1.1:443', ':443', '203.0.113.7'] as $address) {
            $json = self::json($this->handleBehindCloudFront(self::event('GET', '/usage', '', ['headers' => ['cloudfront-viewer-address' => $address]])));
            self::assertSame('5.6.7.8', $json['ip'], $address);
        }
    }

    public function test_public_mode_never_trusts_cloudfront_headers(): void
    {
        $json = self::json($this->handle(self::event('GET', '/usage', '', ['headers' => [
            'x-forwarded-host' => 'evil.test',
            'x-forwarded-for' => '1.2.3.4',
            'cloudfront-viewer-address' => '203.0.113.7:443',
        ]])));

        self::assertSame('5.6.7.8', $json['ip']);
        self::assertSame('abc.lambda-url.us-east-1.on.aws', $json['host']);
    }

    public function test_a_forged_cloudfront_header_does_not_reach_the_app_in_public_mode(): void
    {
        $headers = ['cloudfront-viewer-address' => '1.2.3.4:443', 'cloudfront-forwarded-proto' => 'http', 'x-other' => 'kept'];
        $public = self::json($this->handle(self::event('GET', '/usage', '', ['headers' => $headers])));
        self::assertIsArray($public['headers']);
        self::assertContains('x-other', $public['headers']);
        self::assertNotContains('cloudfront-viewer-address', $public['headers']);
        self::assertNotContains('cloudfront-forwarded-proto', $public['headers']);

        $trusted = self::json($this->handleBehindCloudFront(self::event('GET', '/usage', '', ['headers' => $headers])));
        self::assertIsArray($trusted['headers']);
        self::assertContains('cloudfront-viewer-address', $trusted['headers']);
        self::assertContains('cloudfront-forwarded-proto', $trusted['headers']);
    }

    public function test_trusted_proxy_rejects_a_malformed_forwarded_host(): void
    {
        foreach (['example.com@evil.test', 'evil.test/x', 'a.test, b.test', 'a.test:abc', "a.test\n"] as $host) {
            $json = self::json($this->handleBehindCloudFront(self::event('GET', '/usage', '', ['headers' => ['x-forwarded-host' => $host]])));
            self::assertSame('abc.lambda-url.us-east-1.on.aws', $json['host'], $host);
        }
    }

    public function test_the_host_is_the_domain_lambda_received_not_the_callers_header(): void
    {
        $json = self::json($this->handle(self::event('GET', '/usage', '', ['headers' => ['host' => 'evil.test']])));
        self::assertSame('abc.lambda-url.us-east-1.on.aws', $json['host']);

        $event = self::event('GET', '/usage', '', ['headers' => ['host' => 'fallback.test']]);
        unset($event['requestContext']['domainName']);
        self::assertSame('fallback.test', self::json($this->handle($event))['host']);
    }

    public function test_an_event_without_rawpath_uses_the_context_path_for_the_gate_and_the_request(): void
    {
        $event = self::event('GET', '/usage');
        unset($event['rawPath']);
        self::assertSame(200, $this->handle($event)['statusCode']);

        $other = self::event('GET', '/other');
        unset($other['rawPath']);
        self::assertSame(404, $this->handle($other)['statusCode']);
        self::assertSame([], $this->test->hits);
    }

    public function test_base64_request_bodies_are_decoded(): void
    {
        $response = $this->handle(self::event('POST', '/usage', '', [
            'headers' => ['content-type' => 'application/json'],
            'isBase64Encoded' => true,
            'body' => base64_encode('{"n":2}'),
        ]));

        self::assertSame(['n' => 2], self::json($response)['body']);
    }

    public function test_binary_bodies_are_base64_encoded(): void
    {
        $response = $this->handle(self::event('GET', '/pdf'));

        self::assertTrue($response['isBase64Encoded']);
        self::assertSame("%PDF\xff\x00", base64_decode((string) $response['body'], true));
    }

    public function test_text_bodies_are_not_encoded(): void
    {
        $response = $this->handle(self::event('GET', '/usage'));

        self::assertFalse($response['isBase64Encoded']);
        self::assertSame('application/json', $response['headers']['content-type']);
    }

    public function test_each_set_cookie_goes_to_cookies(): void
    {
        $response = $this->handle(self::event('GET', '/cookies'));

        $cookies = $response['cookies'];
        self::assertIsArray($cookies);
        self::assertCount(2, $cookies);
        self::assertStringStartsWith('a=1', (string) $cookies[0]);
        self::assertStringStartsWith('b=2', (string) $cookies[1]);
        $headers = $response['headers'];
        self::assertIsArray($headers);
        self::assertArrayNotHasKey('set-cookie', $headers);
    }

    public function test_request_cookies_reach_the_app(): void
    {
        $response = $this->handle(self::event('GET', '/usage', '', ['cookies' => ['k=v']]));

        self::assertSame('v', self::json($response)['cookie']);
    }

    public function test_an_exception_answers_500(): void
    {
        $response = $this->handle(self::event('GET', '/boom'));

        self::assertSame(500, $response['statusCode']);
        self::assertNotSame([], $this->test->exceptions->reported);
        self::assertSame('boom', $this->test->exceptions->reported[0]->getMessage());
    }

    public function test_a_streamed_response_that_flushes_is_buffered_whole(): void
    {
        $level = ob_get_level();
        ob_start();
        $stream = $this->handle(self::event('GET', '/stream-flushed'));
        $leaked = (string) ob_get_clean();

        // ob_flush() inside the stream used to push each chunk out of the capture, to stdout (the function's logs).
        self::assertSame('one,two,three', $stream['body']);
        self::assertSame('', $leaked);
        self::assertSame($level, ob_get_level());
    }

    public function test_streamed_and_file_responses_are_buffered(): void
    {
        $stream = $this->handle(self::event('GET', '/stream'));
        self::assertSame('one,two', $stream['body']);
        self::assertFalse($stream['isBase64Encoded']);

        $file = $this->handle(self::event('GET', '/file'));
        self::assertSame((string) file_get_contents(__DIR__ . '/Fixtures/HttpTestApp.php'), $file['body']);
    }

    public function test_run_serves_events_from_the_runtime_api_and_counts_each_as_web(): void
    {
        $this->api = new RuntimeApiEmulator();
        $packets = TempPaths::path('arco-http-packets-', '.txt');
        $this->process = new Process([PHP_BINARY, __DIR__ . '/Fixtures/http-app.php'], null, [
            'AWS_LAMBDA_RUNTIME_API' => "127.0.0.1:{$this->api->port}",
            'ARCO_TEST_PACKETS' => $packets,
            'ARCO_TEST_BASE' => TempPaths::path('arco-http-base-'),
        ]);
        $this->process->setTimeout(60);
        $this->process->start();

        $served = $this->api->await($this->api->enqueue(self::event('GET', '/usage', 'a=b')));
        $notServed = $this->api->await($this->api->enqueue(self::event('GET', '/nope')));
        $broken = $this->api->await($this->api->enqueueRaw('not json'));

        self::assertSame('response', $served['type']);
        $payload = json_decode($served['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame(200, $payload['statusCode']);
        self::assertSame('response', $notServed['type']);
        self::assertSame(404, json_decode($notServed['body'], true, flags: JSON_THROW_ON_ERROR)['statusCode']);
        self::assertSame('error', $broken['type']);

        $deadline = microtime(true) + 10;
        $kinds = '';
        while (microtime(true) < $deadline && substr_count($kinds = (string) @file_get_contents($packets), 'web') < 1) {
            usleep(50_000);
        }
        self::assertStringContainsString(' k=web ', $kinds . ' ');
        self::assertTrue($this->process->isRunning());
    }

    public function test_nothing_one_request_did_reaches_the_next(): void
    {
        $first = $this->handle(self::event('GET', '/state', '', ['headers' => ['x-token' => 'user-a', 'x-write' => '1']]));
        self::assertSame('user-a', self::json($first)['user']);
        $cookies = $first['cookies'] ?? [];
        self::assertIsArray($cookies);
        self::assertContains('remember', array_map(static fn ($c) => explode('=', (string) $c)[0], $cookies));

        $second = $this->handle(self::event('GET', '/state'));

        $json = self::json($second);
        self::assertNull($json['user']);
        self::assertSame([], $json['session']);
        foreach ((array) ($second['cookies'] ?? []) as $cookie) {
            self::assertStringStartsNotWith('remember=', (string) $cookie);
        }
    }

    public function test_the_boot_locale_is_restored_after_each_request(): void
    {
        $loop = new LambdaHttpLoop($this->test->app, new RuntimeApiClient('127.0.0.1:1'), ['/locale']);
        $first = self::json($loop->handle(self::event('GET', '/locale', 'set=fr'), 'r1', null));
        self::assertSame(['before' => 'en', 'after' => 'fr'], $first);

        self::assertSame(['before' => 'en', 'after' => 'en'], self::json($loop->handle(self::event('GET', '/locale'), 'r2', null)));
        self::assertSame('en', $this->test->app->getLocale());
    }

    public function test_an_open_transaction_is_rolled_back_after_the_request(): void
    {
        $first = self::json($this->handle(self::event('GET', '/transaction', 'open=1')));
        self::assertSame(['before' => 0, 'after' => 2], $first);
        self::assertSame(0, $this->connection()->transactionLevel());

        self::assertSame(['before' => 0, 'after' => 0], self::json($this->handle(self::event('GET', '/transaction'))));
    }

    public function test_the_database_connection_stays_open_between_requests_by_default(): void
    {
        $this->handle(self::event('GET', '/transaction'));

        self::assertNotNull($this->connection()->getRawPdo());
    }

    public function test_with_release_database_connections_the_connection_is_closed_after_each_request_and_reopened_by_the_next(): void
    {
        $_SERVER['ARCO_RELEASE_DB_CONNECTIONS'] = '1';
        $loop = new LambdaHttpLoop($this->test->app, new RuntimeApiClient('127.0.0.1:1'), ['/transaction']);

        self::assertSame(['before' => 0, 'after' => 2], self::json($loop->handle(self::event('GET', '/transaction', 'open=1'), 'r1', null)));
        $connection = $this->connection();
        self::assertNull($connection->getRawPdo());
        self::assertSame(0, $connection->transactionLevel());

        self::assertSame(['before' => 0, 'after' => 2], self::json($loop->handle(self::event('GET', '/transaction', 'open=1'), 'r2', null)));
    }

    public function test_a_form_body_reaches_the_app(): void
    {
        $response = $this->handle(self::event('POST', '/usage', '', [
            'headers' => ['content-type' => 'application/x-www-form-urlencoded'],
            'body' => 'a=1&b%5Bc%5D=two+words',
        ]));

        self::assertSame(['a' => '1', 'b' => ['c' => 'two words']], self::json($response)['input']);
    }

    public function test_a_multipart_body_reaches_the_app_with_its_files(): void
    {
        $body = "--XX\r\nContent-Disposition: form-data; name=\"title\"\r\n\r\nHello\r\n"
            . "--XX\r\nContent-Disposition: form-data; name=\"doc\"; filename=\"a.txt\"\r\nContent-Type: text/plain\r\n\r\nfile\r\nbody\r\n"
            . "--XX--\r\n";
        $response = $this->handle(self::event('POST', '/usage', '', [
            'headers' => ['content-type' => 'multipart/form-data; boundary=XX'],
            'body' => $body,
        ]));

        $json = self::json($response);
        self::assertSame(['title' => 'Hello'], $json['input']);
        self::assertSame(['doc' => ['a.txt', "file\r\nbody"]], $json['files']);
    }

    public function test_no_headers_are_invented_and_the_query_arrives_as_sent(): void
    {
        $response = $this->handle(self::event('GET', '/usage', 'a=1&amp;b=2'));

        $json = self::json($response);
        self::assertSame([], array_intersect(['user-agent', 'accept', 'accept-language', 'accept-charset'], (array) $json['headers']));
        self::assertContains('host', (array) $json['headers']);
        self::assertSame(['a' => '1', 'amp;b' => '2'], $json['query']);
    }

    /** @param array<string, mixed> $response */
    private static function sessionCookie(array $response): string
    {
        foreach ((array) $response['cookies'] as $cookie) {
            if (str_starts_with((string) $cookie, 'arco_session=')) {
                return explode(';', (string) $cookie)[0];
            }
        }
        self::fail('No session cookie in the response.');
    }

    public function test_redirect_flashes_land_in_the_requests_own_session(): void
    {
        $first = $this->handle(self::event('GET', '/flash', 'v=one'));
        $cookie = self::sessionCookie($first);
        // Builds the redirector's session again: it must follow the new request's store.
        $second = $this->handle(self::event('GET', '/flash', 'v=two', ['cookies' => [$cookie]]));
        self::assertSame(302, $second['statusCode']);

        $read = $this->handle(self::event('GET', '/read-flash', '', ['cookies' => [$cookie]]));
        self::assertSame('two', self::json($read)['flash']);

        $anonymous = $this->handle(self::event('GET', '/read-flash'));
        self::assertNull(self::json($anonymous)['flash']);
    }

    /** The app with Sentry and Inertia installed, in place of setUp()'s. */
    private function withPackages(): LambdaHttpLoop
    {
        $this->test->tearDown();
        $this->test = new HttpTestApp(TempPaths::path('arco-http-app-'), packages: true);
        return $this->eventLoop(secret: null);
    }

    public function test_a_config_value_set_by_a_request_does_not_reach_the_next(): void
    {
        $loop = $this->eventLoop(secret: null);

        self::assertSame(['before' => null], self::json($loop->handle(self::event('GET', '/config', 'set=user-a'), 'r1', null)));
        self::assertSame(['before' => null], self::json($loop->handle(self::event('GET', '/config'), 'r2', null)));
        self::assertNull($this->test->app->make('config')->get('arco.secret'));
    }

    public function test_an_inertia_prop_shared_by_a_request_does_not_reach_the_next(): void
    {
        $loop = $this->withPackages();

        self::assertSame(['before' => null], self::json($loop->handle(self::event('GET', '/inertia', 'share=user-a'), 'r1', null)));
        self::assertSame(['before' => null], self::json($loop->handle(self::event('GET', '/inertia'), 'r2', null)));
    }

    public function test_the_sentry_scope_of_a_request_does_not_reach_the_next(): void
    {
        // Sentry pushes a scope on Octane's RequestReceived and pops it on RequestTerminated.
        $loop = $this->withPackages();

        self::assertSame(['user' => null, 'breadcrumbs' => []], self::json($loop->handle(self::event('GET', '/sentry', 'user=user-a'), 'r1', null)));
        self::assertSame(['user' => null, 'breadcrumbs' => []], self::json($loop->handle(self::event('GET', '/sentry'), 'r2', null)));
    }

    public function test_octane_request_events_reach_the_app(): void
    {
        $events = [];
        $dispatcher = $this->test->app->make('events');
        foreach ([\Laravel\Octane\Events\RequestReceived::class, \Laravel\Octane\Events\RequestHandled::class, \Laravel\Octane\Events\RequestTerminated::class] as $class) {
            $dispatcher->listen($class, static function (object $event) use (&$events): void {
                $events[] = (new \ReflectionClass($event))->getShortName();
            });
        }

        $this->handle(self::event('GET', '/usage'));

        self::assertSame(['RequestReceived', 'RequestHandled', 'RequestTerminated'], $events);
    }

    public function test_the_request_ids_are_in_the_log_context_after_octane_flushed_it(): void
    {
        $log = $this->test->app->make('log');
        self::assertInstanceOf(\Illuminate\Log\LogManager::class, $log);
        $seen = null;
        $this->test->app->make('events')->listen(\Laravel\Octane\Events\RequestHandled::class, static function () use ($log, &$seen): void {
            $seen = $log->sharedContext();
        });

        $this->loop->handle(self::event('GET', '/usage'), 'req-42', '1-5759e988-bd862e3fe1be46a994272793');

        self::assertSame(['requestId' => 'req-42', 'traceId' => '1-5759e988-bd862e3fe1be46a994272793'], $seen);
    }

    public function test_an_empty_file_input_is_no_upload(): void
    {
        $body = "--XX\r\nContent-Disposition: form-data; name=\"doc\"; filename=\"\"\r\nContent-Type: application/octet-stream\r\n\r\n\r\n--XX--\r\n";
        $response = $this->handle(self::event('POST', '/usage', '', [
            'headers' => ['content-type' => 'multipart/form-data; boundary=XX'],
            'body' => $body,
        ]));

        self::assertSame([], self::json($response)['files']);
    }

    public function test_a_boundary_inside_a_line_of_a_part_is_content(): void
    {
        $content = "line one --XXxyz still content\r\nline two";
        $body = "--XX\r\nContent-Disposition: form-data; name=\"doc\"; filename=\"a.txt\"\r\n\r\n$content\r\n--XX--\r\n";
        $response = $this->handle(self::event('POST', '/usage', '', [
            'headers' => ['content-type' => 'multipart/form-data; boundary=XX'],
            'body' => $body,
        ]));

        self::assertSame(['doc' => ['a.txt', $content]], self::json($response)['files']);
    }

    private function eventLoop(?string $secret = 's3cr3t', ?string $publicDir = null, ?int $requests = null, ?BufferedResponseWriter $writer = null, ?RuntimeApiClient $client = null, ?Telemetry $telemetry = null): LambdaHttpLoop
    {
        return new LambdaHttpLoop(
            $this->test->app,
            $client ?? new RuntimeApiClient('127.0.0.1:1'),
            new LoopOptions(mode: LoopOptions::EVENT, originSecret: $secret, requestsPerProcess: $requests, publicDir: $publicDir),
            $telemetry,
            writer: $writer,
        );
    }

    /** @return array<string, string> */
    private static function origin(string $secret = 's3cr3t'): array
    {
        return ['x-arco-origin' => $secret];
    }

    private function publicDir(): string
    {
        $dir = TempPaths::path('arco-http-public-');
        mkdir($dir . '/public', 0777, true);
        file_put_contents($dir . '/public/robots.txt', 'User-agent: *');
        file_put_contents($dir . '/public/.env', 'KEY=1');
        file_put_contents($dir . '/public/index.php', '<?php');
        return $dir . '/public';
    }

    public function test_warm_event_answers_without_laravel(): void
    {
        $loop = $this->eventLoop();

        self::assertSame(['arco' => 'warm'], $loop->handle(['arco' => 'warm'], 'req-1', null));
        self::assertSame([], $this->test->hits);
        self::assertFalse($this->test->app->resolved(\Illuminate\Contracts\Http\Kernel::class));
    }

    public function test_origin_secret_required(): void
    {
        $loop = $this->eventLoop();

        foreach ([[], ['x-arco-origin' => 'wrong']] as $headers) {
            $response = $loop->handle(self::event('GET', '/usage', '', ['headers' => $headers]), 'req-1', null);
            self::assertSame(403, $response['statusCode']);
            self::assertSame('origin-denied', $response['headers']['x-arco-web']);
        }
        $check = $loop->handle(self::event('GET', '/.arco-http-check'), 'req-1', null);
        self::assertSame(403, $check['statusCode']);
        self::assertSame([], $this->test->hits);

        $ok = $loop->handle(self::event('GET', '/usage', '', ['headers' => self::origin()]), 'req-1', null);
        self::assertSame(200, $ok['statusCode']);
    }

    public function test_check_path_with_secret_is_not_served(): void
    {
        $loop = $this->eventLoop();
        $response = $loop->handle(self::event('GET', '/.arco-http-check', '', ['headers' => self::origin()]), 'req-1', null);

        self::assertSame(404, $response['statusCode']);
        self::assertSame('not-served', $response['headers']['x-arco-http']);
        self::assertSame([], $this->test->hits);
    }

    public function test_event_mode_serves_every_path(): void
    {
        $response = $this->eventLoop()->handle(self::event('GET', '/any/path', '', ['headers' => self::origin()]), 'req-1', null);

        self::assertSame(200, $response['statusCode']);
        self::assertSame('/any/path', self::json($response)['path']);
    }

    public function test_event_mode_without_secret_serves_without_trusting_proxies(): void
    {
        $loop = $this->eventLoop(null);
        $json = self::json($loop->handle(self::event('GET', '/usage', '', ['headers' => ['cloudfront-viewer-address' => '9.9.9.9:1', 'x-forwarded-host' => 'evil.test']]), 'req-1', null));

        self::assertSame('5.6.7.8', $json['ip']);
        self::assertSame('abc.lambda-url.us-east-1.on.aws', $json['host']);
    }

    public function test_event_mode_without_proof_ignores_the_trusted_proxy_flag(): void
    {
        $loop = new LambdaHttpLoop($this->test->app, new RuntimeApiClient('127.0.0.1:1'), new LoopOptions(mode: LoopOptions::EVENT), null, true);
        $json = self::json($loop->handle(self::event('GET', '/usage', '', ['headers' => ['cloudfront-viewer-address' => '9.9.9.9:1', 'x-forwarded-host' => 'evil.test']]), 'req-1', null));

        self::assertSame('5.6.7.8', $json['ip']);
        self::assertSame('abc.lambda-url.us-east-1.on.aws', $json['host']);
    }

    public function test_static_file_before_app(): void
    {
        $public = $this->publicDir();
        $loop = $this->eventLoop('s3cr3t', $public);
        $headers = self::origin();

        $robots = $loop->handle(self::event('GET', '/robots.txt', '', ['headers' => $headers]), 'req-1', null);
        self::assertSame(200, $robots['statusCode']);
        self::assertSame('User-agent: *', $robots['body']);
        self::assertSame([], $this->test->hits);

        $head = $loop->handle(self::event('HEAD', '/robots.txt', '', ['headers' => $headers]), 'req-1', null);
        self::assertSame(200, $head['statusCode']);
        self::assertSame('', $head['body']);

        foreach (['/index.php', '/.env'] as $path) {
            $response = $loop->handle(self::event('GET', $path, '', ['headers' => $headers]), 'req-1', null);
            self::assertSame(200, $response['statusCode']);
            self::assertSame($path, self::json($response)['path']);
        }
        self::assertSame(['fallback:/index.php', 'fallback:/.env'], $this->test->hits);

        // Only GET and HEAD read files: a POST goes to the app.
        $post = $loop->handle(self::event('POST', '/robots.txt', '', ['headers' => $headers]), 'req-1', null);
        self::assertSame('/robots.txt', self::json($post)['path']);
    }

    public function test_static_file_still_needs_the_origin_secret(): void
    {
        $loop = $this->eventLoop('s3cr3t', $this->publicDir());
        $response = $loop->handle(self::event('GET', '/robots.txt'), 'req-1', null);

        self::assertSame(403, $response['statusCode']);
    }

    public function test_trusted_proxy_only_with_valid_secret(): void
    {
        $loop = $this->eventLoop();
        $json = self::json($loop->handle(self::event('GET', '/usage', '', ['headers' => self::origin() + [
            'cloudfront-viewer-address' => '9.9.9.9:4433',
            'x-forwarded-host' => 'shop.example.test',
        ]]), 'req-1', null));

        self::assertSame('9.9.9.9', $json['ip']);
        self::assertSame('shop.example.test', $json['host']);

        $denied = $loop->handle(self::event('GET', '/usage', '', ['headers' => ['x-arco-origin' => 'nope', 'cloudfront-viewer-address' => '9.9.9.9:4433']]), 'req-1', null);
        self::assertSame(403, $denied['statusCode']);
    }

    public function test_gzip_follows_accept_encoding(): void
    {
        $loop = $this->eventLoop();
        $plain = $loop->handle(self::event('GET', '/big', '', ['headers' => self::origin()]), 'req-1', null);
        self::assertArrayNotHasKey('content-encoding', $plain['headers']);

        $gzip = $loop->handle(self::event('GET', '/big', '', ['headers' => self::origin() + ['accept-encoding' => 'gzip, br']]), 'req-1', null);
        self::assertSame('gzip', $gzip['headers']['content-encoding']);
        self::assertTrue($gzip['isBase64Encoded']);
        self::assertSame(str_repeat('abcdefgh', 400), gzdecode((string) base64_decode((string) $gzip['body'], true)));
    }

    public function test_http_mode_does_not_gzip(): void
    {
        $response = $this->handle(self::event('GET', '/usage', '', ['headers' => ['accept-encoding' => 'gzip']]));

        self::assertArrayNotHasKey('content-encoding', $response['headers']);
    }

    public function test_http_mode_unchanged(): void
    {
        $loop = new LambdaHttpLoop($this->test->app, new RuntimeApiClient('127.0.0.1:1'), ['/usage']);

        $other = $loop->handle(self::event('GET', '/other'), 'req-1', null);
        self::assertSame(404, $other['statusCode']);
        self::assertSame('not-served', $other['headers']['x-arco-http']);
        // No warm-up in http mode: such an event is just an unlisted path.
        self::assertSame(404, $loop->handle(['arco' => 'warm'], 'req-1', null)['statusCode']);
    }

    public function test_response_too_large_is_500(): void
    {
        $this->api = new RuntimeApiEmulator();
        $client = new RuntimeApiClient("127.0.0.1:{$this->api->port}");
        $logs = [];
        $writer = new BufferedResponseWriter($client->respond(...), 500, static function (string $line) use (&$logs): void {
            $logs[] = $line;
        });
        $id = $this->api->enqueue(self::event('GET', '/big', '', ['headers' => self::origin()]));

        self::assertSame(1, $this->eventLoop(requests: 1, writer: $writer, client: $client)->serve());

        $answer = json_decode($this->api->await($id)['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        self::assertSame(500, $answer['statusCode']);
        self::assertStringContainsString('response_too_large', $logs[0]);
    }

    public function test_warm_events_are_answered_and_not_counted(): void
    {
        $this->api = new RuntimeApiEmulator();
        $client = new RuntimeApiClient("127.0.0.1:{$this->api->port}");
        $packets = [];
        $telemetry = Telemetry::fromRuntime(['AWS_REGION' => 'us-east-1'], ['arcoVersion' => '1.0.0'], 'laravel', 1.0, static function (string $packet) use (&$packets): void {
            $packets[] = $packet;
        });
        $warm = $this->api->enqueue(['arco' => 'warm']);
        $web = $this->api->enqueue(self::event('GET', '/usage', '', ['headers' => self::origin()]));

        self::assertSame(1, $this->eventLoop(requests: 1, client: $client, telemetry: $telemetry)->serve());

        self::assertSame('{"arco":"warm"}', $this->api->await($warm)['body']);
        self::assertSame('response', $this->api->await($web)['type']);
        self::assertCount(1, $packets);
        self::assertStringContainsString(' i=1 ', $packets[0] . ' ');
    }

    public function test_requests_per_process_ends_serve(): void
    {
        $this->api = new RuntimeApiEmulator();
        $this->process = new Process([PHP_BINARY, __DIR__ . '/Fixtures/http-app.php'], null, [
            'AWS_LAMBDA_RUNTIME_API' => "127.0.0.1:{$this->api->port}",
            'ARCO_TEST_PACKETS' => TempPaths::path('arco-http-packets-', '.txt'),
            'ARCO_TEST_BASE' => TempPaths::path('arco-http-base-'),
            'ARCO_WEB_MODE' => 'event',
            'ARCO_REQUESTS_PER_PROCESS' => '2',
        ]);
        $this->process->setTimeout(60);
        $first = $this->api->enqueue(self::event('GET', '/usage'));
        $second = $this->api->enqueue(self::event('GET', '/usage'));
        $third = $this->api->enqueue(self::event('GET', '/usage'));
        $this->process->start();

        self::assertSame('response', $this->api->await($first)['type']);
        self::assertSame('response', $this->api->await($second)['type']);
        $this->process->wait();
        self::assertSame(0, $this->process->getExitCode());
        try {
            $this->api->await($third, 1);
            self::fail('The third event must stay queued.');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_a_timeout_limits_each_request_and_not_the_wait_between_them(): void
    {
        $loop = new LambdaHttpLoop($this->test->app, new RuntimeApiClient('127.0.0.1:1'), new LoopOptions(mode: LoopOptions::EVENT, timeout: 7));
        $response = $loop->handle(self::event('GET', '/time-limit'), 'req-1', null);

        // The limit holds while the request runs.
        self::assertSame(['limit' => '7'], json_decode($response['body'], true));
        // Under FrankenPHP (ZTS) the limit runs on the wall clock: left armed, the wait for the next invocation (or a
        // frozen sandbox) used it up, and the next request died at once with "Maximum execution time exceeded".
        self::assertSame('0', ini_get('max_execution_time'));
    }

    public function test_an_early_answer_also_disarms_the_timeout(): void
    {
        $loop = new LambdaHttpLoop($this->test->app, new RuntimeApiClient('127.0.0.1:1'), new LoopOptions(mode: LoopOptions::EVENT, timeout: 7, originSecret: 'secret'));
        $response = $loop->handle(self::event('GET', '/time-limit'), 'req-1', null);

        self::assertSame(403, $response['statusCode']);
        self::assertSame('0', ini_get('max_execution_time'));
    }

    public function test_work_after_the_response_runs_once_the_answer_is_sent(): void
    {
        $this->api = new RuntimeApiEmulator();
        $client = new RuntimeApiClient("127.0.0.1:{$this->api->port}");
        $GLOBALS['arco_test_order'] = [];
        $writer = new BufferedResponseWriter(static function (string $id, string $json) use ($client): void {
            $GLOBALS['arco_test_order'][] = 'response:' . ini_get('max_execution_time');
            $client->respond($id, $json);
        });
        $id = $this->api->enqueue(self::event('GET', '/after'));
        $loop = new LambdaHttpLoop($this->test->app, $client, new LoopOptions(mode: LoopOptions::EVENT, timeout: 7, requestsPerProcess: 1), writer: $writer);

        self::assertSame(1, $loop->serve());

        self::assertSame('response', $this->api->await($id)['type']);
        // As with fastcgi_finish_request(): the client has the answer before terminate callbacks and defer() run, and
        // the request's time limit still holds while they do; it is disarmed once they are done.
        self::assertSame(['response:7', 'terminate:7'], $GLOBALS['arco_test_order']);
        self::assertSame('0', ini_get('max_execution_time'));
        unset($GLOBALS['arco_test_order']);
    }

    /**
     * A REST API (payload 1.0) event, as API Gateway sends it on the execute-api URL with stage `live`.
     *
     * @param array<string, list<string>> $headers multiValueHeaders
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private static function restEvent(string $method, string $path, array $headers = [], array $override = []): array
    {
        $single = [];
        foreach ($headers as $name => $values) {
            $single[$name] = $values[count($values) - 1];
        }
        return array_replace([
            'resource' => '/{proxy+}',
            'path' => $path,
            'httpMethod' => $method,
            'headers' => $single,
            'multiValueHeaders' => $headers,
            'queryStringParameters' => null,
            'multiValueQueryStringParameters' => null,
            'requestContext' => [
                'httpMethod' => $method,
                'path' => "/live$path",
                'stage' => 'live',
                'domainName' => 'abc123.execute-api.sa-west-1.amazonaws.com',
                'identity' => ['sourceIp' => '5.6.7.8'],
            ],
            'body' => null,
            'isBase64Encoded' => false,
        ], $override);
    }

    /** @return array<string, list<string>> */
    private static function restOrigin(): array
    {
        return ['X-Arco-Origin' => ['s3cr3t']];
    }

    public function test_a_rest_api_event_is_answered_in_1_0_shape(): void
    {
        $loop = $this->eventLoop();
        $response = $loop->handle(self::restEvent('GET', '/cookies', self::restOrigin()), 'req-1', null);

        self::assertSame(200, $response['statusCode']);
        self::assertArrayNotHasKey('cookies', $response);
        $multi = $response['multiValueHeaders'] ?? null;
        self::assertIsArray($multi);
        self::assertCount(2, $multi['set-cookie']);
        self::assertStringStartsWith('a=1', $multi['set-cookie'][0]);
        self::assertStringStartsWith('b=2', $multi['set-cookie'][1]);
        self::assertArrayNotHasKey('set-cookie', $response['headers']);
        self::assertSame('ok', $response['body']);
    }

    public function test_a_rest_api_post_body_and_query_reach_the_app(): void
    {
        $json = self::json($this->eventLoop()->handle(self::restEvent('POST', '/usage', self::restOrigin() + ['Content-Type' => ['application/json']], [
            'multiValueQueryStringParameters' => ['x' => ['1'], 'a[]' => ['2', '3']],
            'body' => base64_encode('{"n":1}'),
            'isBase64Encoded' => true,
        ]), 'req-1', null));

        self::assertSame(['n' => 1], $json['body']);
        self::assertSame(['x' => '1', 'a' => ['2', '3']], $json['query']);
        self::assertSame('5.6.7.8', $json['ip']);
        self::assertSame('abc123.execute-api.sa-west-1.amazonaws.com', $json['host']);
    }

    public function test_a_rest_api_request_has_the_stage_as_base_url(): void
    {
        $loop = $this->eventLoop();
        $json = self::json($loop->handle(self::restEvent('GET', '/any/path', self::restOrigin()), 'req-1', null));
        self::assertSame('/any/path', $json['path']);

        $redirect = $loop->handle(self::restEvent('GET', '/flash', self::restOrigin()), 'req-1', null);
        self::assertSame(302, $redirect['statusCode']);
        self::assertSame('https://abc123.execute-api.sa-west-1.amazonaws.com/live/x', $redirect['headers']['location']);
        self::assertSame(['https://abc123.execute-api.sa-west-1.amazonaws.com/live/x'], $redirect['multiValueHeaders']['location']);
        self::assertNotEmpty($redirect['multiValueHeaders']['set-cookie']);
    }

    public function test_early_rest_api_answers_are_1_0_too(): void
    {
        $public = $this->publicDir();
        $loop = $this->eventLoop('s3cr3t', $public);

        $denied = $loop->handle(self::restEvent('GET', '/usage', ['X-Arco-Origin' => ['wrong']]), 'req-1', null);
        self::assertSame(403, $denied['statusCode']);
        self::assertSame(['origin-denied'], $denied['multiValueHeaders']['x-arco-web']);
        self::assertArrayNotHasKey('cookies', $denied);

        $check = $loop->handle(self::restEvent('GET', '/.arco-http-check', self::restOrigin()), 'req-1', null);
        self::assertSame(404, $check['statusCode']);
        self::assertSame(['not-served'], $check['multiValueHeaders']['x-arco-http']);

        $robots = $loop->handle(self::restEvent('GET', '/robots.txt', self::restOrigin()), 'req-1', null);
        self::assertSame('User-agent: *', $robots['body']);
        self::assertArrayHasKey('multiValueHeaders', $robots);
        self::assertArrayNotHasKey('cookies', $robots);

        $head = $loop->handle(self::restEvent('HEAD', '/robots.txt', self::restOrigin()), 'req-1', null);
        self::assertSame('', $head['body']);

        $error = $loop->handle(self::restEvent('GET', '/boom', self::restOrigin()), 'req-1', null);
        self::assertSame(500, $error['statusCode']);
        self::assertArrayHasKey('multiValueHeaders', $error);
        self::assertSame([], $this->test->hits);
    }

    public function test_rest_api_gzip_follows_accept_encoding(): void
    {
        $gzip = $this->eventLoop()->handle(self::restEvent('GET', '/big', self::restOrigin() + ['Accept-Encoding' => ['gzip, br']]), 'req-1', null);

        self::assertSame(['gzip'], $gzip['multiValueHeaders']['content-encoding']);
        self::assertTrue($gzip['isBase64Encoded']);
    }

    public function test_a_2_0_event_still_answers_2_0(): void
    {
        $response = $this->eventLoop()->handle(self::event('GET', '/cookies', '', ['headers' => self::origin()]), 'req-1', null);

        self::assertArrayNotHasKey('multiValueHeaders', $response);
        self::assertCount(2, $response['cookies']);
    }

    public function test_serve_writes_a_rest_api_answer_without_a_cookies_list(): void
    {
        $this->api = new RuntimeApiEmulator();
        $client = new RuntimeApiClient("127.0.0.1:{$this->api->port}");
        $id = $this->api->enqueue(self::restEvent('GET', '/cookies', self::restOrigin()));

        self::assertSame(1, $this->eventLoop(requests: 1, client: $client)->serve());

        $answer = json_decode($this->api->await($id)['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        self::assertArrayNotHasKey('cookies', $answer);
        self::assertCount(2, $answer['multiValueHeaders']['set-cookie']);
    }

    public function test_a_rest_api_answer_too_large_is_a_1_0_500(): void
    {
        $this->api = new RuntimeApiEmulator();
        $client = new RuntimeApiClient("127.0.0.1:{$this->api->port}");
        $writer = new BufferedResponseWriter($client->respond(...), 500, static function (string $line): void {
        });
        $id = $this->api->enqueue(self::restEvent('GET', '/big', self::restOrigin()));

        self::assertSame(1, $this->eventLoop(requests: 1, writer: $writer, client: $client)->serve());

        $answer = json_decode($this->api->await($id)['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        self::assertSame(500, $answer['statusCode']);
        self::assertArrayNotHasKey('cookies', $answer);
        self::assertSame(['response-too-large'], $answer['multiValueHeaders']['x-arco-error']);
    }

    public function test_options_from_the_environment(): void
    {
        $event = LoopOptions::fromEnvironment(['ARCO_WEB_MODE' => 'event', 'ARCO_ORIGIN_SECRET' => 'x', 'ARCO_REQUESTS_PER_PROCESS' => '50', 'ARCO_TIMEOUT' => '28'], '/var/task');
        self::assertSame(LoopOptions::EVENT, $event->mode);
        self::assertSame('x', $event->originSecret);
        self::assertSame(50, $event->requestsPerProcess);
        self::assertSame(28, $event->timeout);
        self::assertSame('/var/task/app/public', $event->publicDir);

        $http = LoopOptions::fromEnvironment(['ARCO_HTTP_ROUTES' => '["/a","/b/*"]'], '/var/task');
        self::assertSame(LoopOptions::HTTP, $http->mode);
        self::assertSame(['/a', '/b/*'], $http->routes);
        self::assertNull($http->originSecret);

        $this->expectException(\InvalidArgumentException::class);
        LoopOptions::fromEnvironment(['ARCO_HTTP_ROUTES' => '[]'], '/var/task');
    }
}
