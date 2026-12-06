<?php declare(strict_types=1);

// Base path (sessions): the directory in ARCO_TEST_BASE, a TempPaths path made by the test.
// Runs LambdaHttpLoop::run() in a hand-built Laravel app (HttpTestApp), as an HTTP function would, against the
// Runtime API in AWS_LAMBDA_RUNTIME_API. Every telemetry packet is appended to the file in ARCO_TEST_PACKETS.
use Multiapi\Arco\ConsoleRuntime\Telemetry;
use Multiapi\Arco\Laravel\Http\LambdaHttpLoop;
use Multiapi\Arco\Laravel\Http\LoopOptions;
use Multiapi\Arco\Laravel\Queue\RuntimeApiClient;
use Multiapi\Arco\Tests\Unit\Laravel\Fixtures\HttpTestApp;

require __DIR__ . '/../../../../vendor/autoload.php';

$test = new HttpTestApp((string) getenv('ARCO_TEST_BASE'));
$packets = (string) getenv('ARCO_TEST_PACKETS');
$telemetry = Telemetry::fromRuntime(
    ['AWS_REGION' => 'us-east-1'],
    ['arcoVersion' => '1.0.0'],
    'laravel',
    10.0,
    static function (string $packet) use ($packets): void {
        file_put_contents($packets, "$packet\n", FILE_APPEND);
    },
);
// ARCO_WEB_MODE / ARCO_REQUESTS_PER_PROCESS... drive the options as in a deployed function; none set is the 0.28 http loop.
$options = getenv('ARCO_WEB_MODE') !== false || getenv('ARCO_REQUESTS_PER_PROCESS') !== false
    ? LoopOptions::fromEnvironment(['ARCO_HTTP_ROUTES' => '["/usage"]', ...getenv()], (string) getenv('ARCO_TEST_BASE'))
    : ['/usage'];
(new LambdaHttpLoop($test->app, new RuntimeApiClient((string) getenv('AWS_LAMBDA_RUNTIME_API')), $options, $telemetry))->run();
