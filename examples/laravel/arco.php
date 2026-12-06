<?php

use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\Environment;

// The real-AWS end-to-end run (composer test:e2e-aws) deploys under its own app name per run.
$app = getenv('ARCO_E2E_APP') ?: 'arco-example';
$e2eAccount = getenv('ARCO_E2E_ACCOUNT') ?: null;
// Set only by the run's event web mode check (AwsE2eTest::test_event_web_mode_with_domain), for its own app name.
$e2eWeb = getenv('ARCO_E2E_WEB') ?: null;
$e2eDomain = getenv('ARCO_E2E_DOMAIN') ?: null;

return App::make($app)
    ->region('us-east-1')
    // Local simulation in Docker: no AWS calls, so no secret references. The simulation reads the access log back.
    ->environment('ci', fn (Environment $env) => $env
        ->accessLog()
        ->variables([
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'APP_KEY' => 'base64:' . base64_encode(str_repeat('a', 32)),
        ]))
    // Local end-to-end run against the Floci emulator (bin/test-docker e2e).
    // Both run environments set an AWS-managed boundary (no IAM setup needed); the checks read it back with iam:GetRole.
    ->environment('floci', fn (Environment $env) => $env
        ->permissionsBoundary('arn:aws:iam::aws:policy/PowerUserAccess')
        ->console()
        ->scheduler(1)
        ->queue('default')
        ->storage('files')
        ->cache()
        ->table('state', ttl: 'expires_at')
        ->domain(['app.arco-e2e.test'])
        // An HTTP function serving one route of the app (the end-to-end suite calls it, and an unlisted one).
        ->http('reports', routes: ['/arco-mode'], timeout: 30, memory: 512)
        ->variables([
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'APP_KEY' => 'base64:' . base64_encode(str_repeat('a', 32)),
        ]))
    // Local end-to-end run of event web mode: a classic Lambda function behind an API Gateway HTTP API, with a
    // warm-up rule. No domain(): the Floci check covers the function, its API and remove (bin/test-docker e2e).
    ->environment('floci-event', fn (Environment $env) => $env
        ->web('event', warm: 5)
        ->variables([
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'APP_KEY' => 'base64:' . base64_encode(str_repeat('a', 32)),
        ]))
    // Real AWS, Lambda URL only: the manual real-AWS end-to-end run (composer test:e2e-aws,
    // docs/maintainers/e2e.md), which creates the APP_KEY parameter itself. With ARCO_E2E_ACCOUNT set,
    // every arco command also refuses credentials of any other account.
    ->environment('e2e', function (Environment $env) use ($app, $e2eAccount, $e2eWeb, $e2eDomain) {
        $env->permissionsBoundary('arn:aws:iam::aws:policy/PowerUserAccess')
            ->console()
            ->scheduler(1)
            ->queue('default')
            ->storage('files')
            ->cache()
            ->table('state', ttl: 'expires_at')
            // A public HTTP function serving one route (the run calls it, and an unlisted one).
            ->http('reports', routes: ['/arco-mode'], timeout: 30, memory: 512)
            ->maxInstances(2)
            // The real-AWS run also checks bundleVariables(): the app, the console and the worker start with their
            // variables (the arco-ssm: APP_KEY included) loaded from the code bucket, not the Lambda environment.
            ->bundleVariables()
            ->variables([
                'APP_ENV' => 'production',
                'APP_DEBUG' => 'false',
                'APP_KEY' => "arco-ssm:/$app/e2e/app-key",
            ]);
        if ($e2eAccount !== null) {
            $env->account($e2eAccount);
        }
        if ($e2eWeb === 'event') {
            $env->web('event');
        }
        if ($e2eDomain !== null) {
            $env->domain([$e2eDomain]);
        }
        return $env;
    });
