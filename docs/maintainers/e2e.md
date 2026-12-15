# End-to-end suite against Floci

`composer test:e2e` (`bin/test-docker e2e`) deploys `examples/laravel` (environment `floci`) to a throwaway local [Floci](https://github.com/floci-io/floci), an AWS emulator that runs Lambda Web Functions, and checks every feature through the real `arco` CLI. It needs Docker and nothing from AWS: no account, no profile, no network access to AWS.

## Running it

```sh
composer test:e2e                      # the whole suite (about 2-3 minutes once images are cached)
composer test:e2e -- --filter test_up  # extra PHPUnit arguments pass through
```

Run one E2E at a time. What the runner does:

1. Starts its own Floci, `arco-e2e-floci-<pid>`, from the pinned `FLOCI_IMAGE` with a fresh Docker volume `arco-e2e-floci-data-<pid>`, the host's Docker socket (Floci runs Lambda functions as sibling containers) and:
   - `FLOCI_BASE_URL=http://localhost:4566` (Floci puts this host and port in the domains it hands out),
   - `FLOCI_STORAGE_MODE=persistent`, `FLOCI_STORAGE_PERSISTENT_PATH=/app/data`,
   - `FLOCI_SERVICES_CLOUDFRONT_ALLOWED_PRIVATE_ORIGIN_HOSTS=localhost,*.localhost` (CloudFront may proxy to the local function endpoint),
   - `FLOCI_DOCKER_RESOURCE_NAMESPACE=arco-e2e-floci-<pid>`: Floci labels every container and volume it creates (and any network) `floci_namespace=<namespace>`, which is how the cleanup finds them.
   No port is published: nothing on the host has to be free.
   Meanwhile it pulls `LAMBDA_IMAGE` (`public.ecr.aws/lambda/provided:al2023`, the image Floci runs the example's functions on), which Floci would otherwise pull at the first invoke, inside the first deploy; a failed pull only leaves that to Floci.
2. Waits up to 120 s for `http://localhost:4566/_localstack/health` (and for that pull).
3. Runs `vendor/bin/phpunit --testsuite e2e` in the test image, inside Floci's network namespace (`--network container:arco-e2e-floci-<pid>`), so `localhost:4566` and `*.localhost:4566` are Floci. The environment is `AWS_ENDPOINT_URL=http://localhost:4566`, keys `test`/`test`, `AWS_REGION=us-east-1`, `AWS_CONFIG_FILE=/dev/null`, `AWS_SHARED_CREDENTIALS_FILE=/dev/null`. The suite refuses to start with anything else (and with `AWS_PROFILE`, `AWS_SESSION_TOKEN` or other credential sources set), so it cannot reach a real AWS account. The Docker socket and `ARCO_E2E_FLOCI_CONTAINER` let a check quote Floci's own log in its failure or skip message.
4. On any exit (success, failure, Ctrl-C) a `trap` removes the PHPUnit container, the Floci container, every container, volume and network labelled `floci_namespace=arco-e2e-floci-<pid>` (Floci names its containers `floci-aws-…` and `floci-lambda-web-…`), and the data volume. The cleanup ignores further Ctrl-C. Other Floci instances on the host (and their function containers) are never touched.

Manual check after changing the runner (interrupt mid-deploy, then nothing named `arco-e2e` may remain):

```sh
perl -e 'setpgrp(0,0); exec @ARGV' bin/test-docker e2e > /tmp/e2e.log 2>&1 &
pid=$!; sleep 90; kill -INT -- -$pid; wait $pid    # exit 130
docker ps -a --format '{{.Names}}' | grep arco-e2e; docker volume ls -q | grep arco-e2e; docker network ls | grep arco-e2e   # all empty
```

An interrupted run skips PHPUnit's end-of-run cleanup, so its app copy stays in `build/tmp/integration/e2e-app-*` (git-ignored); delete it by hand.

The example app is copied without `vendor/` to `build/tmp/integration/e2e-app-<random>` (TempPaths, removed when the run ends) with its path repository pointed at the monorepo's `packages/`; `arco deploy` writes `.arco/` there, not into `examples/laravel`.

## Checks

`setUpBeforeClass` creates the Route 53 zone `arco-e2e.test` in Floci, runs `arco deploy --env=floci --yes --no-interaction` and reads the URL and CloudFront domain from `arco info --env=floci --json`. `tearDownAfterClass` runs `arco remove --env=floci --force` (retained resources go with the container). Each check prints `[e2e] <check> <result> <seconds>` to stderr.

| Check | What it proves |
|---|---|
| deploy | build, code bucket and upload, role, Web Function revision, endpoint, traffic, `/up` verification, resources stack (SQS + DLQ, S3, DynamoDB), console, worker and scheduler functions, ACM certificate, CloudFront distribution, Route 53 records |
| `test_up` | `/up` answers 200 through the function endpoint (first request may pull the runtime image: up to 180 s) |
| `test_custom_domain_through_cloudfront` | `arco info --json` shows a distribution, and Floci's CloudFront answers `/up` for `Host: app.arco-e2e.test` (Floci serves every distribution on its own port and picks it by Host, as the alias record would; `*.cloudfront.net` does not lead to Floci) |
| `test_deploy_json` | a second deploy with `--json`: stdout is pure NDJSON (every line a `"schema": 1` object of type `step`, `progress` or `result`), the last line is the only result, `deployed` with no error and the live environment, domains, revision and URL; every step has a known status and an `at` time, `elapsed_ms` only when done; the `deploy.step_role` params carry the boundary; `build.zip` progress reaches 100 |
| `test_http_function` | `->http('reports', routes: ['/arco-mode'])`: the `--json` deploy result has `http.reports` with function `arco-example-floci-http-reports` and a Function URL (Floci hands out `http://<id>.lambda-url.us-east-1.localhost:4566/`, reachable inside Floci's network namespace); `GET /arco-mode` through it answers 200 from the app in web mode (`console: false`), `GET /arco-check` (not listed) answers 404 from the function, and `arco info --json` shows the same function and URL. Floci (`nightly-11082026`) serves Lambda Function URLs, so there is no gap here; the real-AWS run does not include this check |
| `test_table_resource` | `->table('state', ttl: 'expires_at')`: `arco info --json` lists it as `arco-example-floci-state`; DynamoDB has PK/SK string keys, on-demand billing (read from the resources stack template where Floci's `DescribeTable` omits it), TTL on `expires_at` and the `arco:app`, `arco:environment` and `arco:resource` (`table:state`) tags |
| `test_cache` | `/e2e/cache`: the DynamoDB cache store reads back what it wrote |
| `test_storage` | `/e2e/storage`: the S3 disk writes and reads a file |
| `test_queue_job` | `/e2e/dispatch` then `/e2e/job/{id}` every 5 s for up to 120 s: SQS → worker function ran the job |
| `test_scheduler` | `/e2e/schedule` for up to 150 s: the EventBridge rule ran `schedule:run` on the console function |
| `test_arco_command` | `arco command --env=floci 'about --only=environment'` exits 0 and shows `production` |
| `test_logs` | `arco logs --env=floci --since=10m` exits 0 and prints events |
| `test_permissions_boundary` | the environment's `permissionsBoundary('arn:aws:iam::aws:policy/PowerUserAccess')` is on the execution role (`iam:GetRole`) and in `arco info --json` (`permissions_boundary`); `test_deploy_json` also checks it in the `deploy.step_role` params. The real-AWS run sets the same AWS-managed boundary and runs the same check |
| `test_deploy_with_layer_and_no_arco_php` | (its deploy, like `test_event_web_mode`'s, starts in `setUpBeforeClass` next to `arco deploy --json`, once the first deploy made the code bucket; the check awaits it, and `tearDownAfterClass` awaits and removes one whose check did not run. These three deploys run with `ARCO_DEFER_COLD_START=1`, as Arco Cloud runs them: level 1 zips, no cold start wait; the first deploy keeps the plain CLI path. Each `--json` deploy prints `[e2e] <deploy> steps: …`, where its time went) a copy of the example without `arco.php` deploys from a config layer alone (`--config-layer`, no `--env`: app `arco-e2e-layer`, one queue `emails`, variables); `arco info --resources --json` gives the queue and its worker function source `cloud` with the layer's options, lists the marker variable by name with source `cloud`, and has the queue in `config`; `arco remove` with the layer cleans up; the marker's value is in none of the deploy, info and remove outputs (stdout and stderr) |
| `test_event_web_mode` | environment `floci-event` (`->web('event', warm: 5)`, no domain, its own copy of the example) deployed with `--json`: the steps show the web function deployed, its pre-check passed (the deploy reaches `deploy.step_traffic`) and the HTTP API made (`deploy.step_web_gateway {url}`); the published version, invoked directly with API Gateway 2.0 events, answers `/.arco-http-check` with 404 + `x-arco-http: not-served` and `/up` with 200, and `{"arco":"warm"}` with `{"arco":"warm"}`; when the deploy passes, `GET <api url>/up` is 200, the result and `arco info --json` have `web.mode` `event`; `arco remove` leaves no `arco-example-floci-event-web` function, no API `arco-example-floci-event` and no rule `arco-arco-example-floci-event-web-warm`. Skipped today as a known Floci gap (below) once all of that but the API URL is checked |

## Known Floci gaps

A check that cannot pass because Floci lacks or breaks a whole feature is skipped with `Known Floci gap: …` and the observed error. Arco never gets a Floci-only code path; if a check fails because Arco is wrong (it would be wrong on AWS too), fix Arco.

Two gaps have a skipped or missing check. The first is **API Gateway v2** (`test_event_web_mode`). Floci (`nightly-11082026`) serves the HTTP API's control plane (`CreateApi`, integrations, routes, `$default` stage, tags) and execute-api requests it routes by `Host: <id>.execute-api.<region>.amazonaws.com` (or under `/_aws/execute-api/<id>/`), but hands out `ApiEndpoint` `https://<id>.execute-api.us-east-1.amazonaws.com`, which does not resolve inside the run. The deploy's verification of `<api url>/up` therefore fails (`deploy.verify_failed`, `Could not resolve host`), and as a first deploy it deletes its API and the live alias. The check asserts everything up to that point (above), that this is the only failure (`deploy.verify_failed` with `Could not resolve host: <the API host>`), and that `arco remove` cleans up, then skips with `Known Floci gap: API Gateway v2: …`. When a Floci image hands out an endpoint under its base URL, the deploy passes and the check runs in full. The custom domain path of event mode (CloudFront with the API and S3 origins, assets, the origin header) is checked only on real AWS (`test_event_web_mode_with_domain`).

The second has no skipped check, because the scenario is not in the suite: **HTTP functions with `via: 'domain'`**. Probed with `floci/floci:nightly-11082026` by adding `->http('via', routes: ['/arco-via'], via: 'domain')` to the `floci` environment: the deploy succeeds (the Function URL is created, the CloudFront statements are added and the stack routes `/arco-via`), but a `GET /arco-via` with `Host: app.arco-e2e.test` through Floci's CloudFront answers `502` for the whole 180 s the check retries, and Floci's log shows `CloudFront custom origin fetch failed for host <id>.lambda-url.us-east-1.localhost: UnknownHostException` (its CloudFront cannot resolve a Function URL origin, although `localhost,*.localhost` is in `FLOCI_SERVICES_CLOUDFRONT_ALLOWED_PRIVATE_ORIGIN_HOSTS`). Floci's CloudFront also does not sign requests (the deploy prints that the emulator keeps the configured auth), so origin access control for a Function URL is not emulated either. A check that passed would prove only that CloudFormation accepts the origin, so none is added; the unit tests (fake AWS clients) cover the routes, statements and deploy order. Add the scenario when a newer image resolves and signs Function URL origins. The real-AWS `e2e` environment has no `domain()` (Lambda URL only), so it has no `via: 'domain'` function either; run that scenario by hand on a domain-enabled environment before releasing a change to it.

The two former gaps, S3 rejecting the canned ACL `private` that Laravel's S3 disk sends and CloudFront not reaching a Web Function endpoint origin, were fixed upstream (floci-io/floci#5979, #5980) as of `floci/floci:nightly-10192026`, so `test_storage` and `test_custom_domain_through_cloudfront` are mandatory.

## Tenant domains

`tenantDomains()` has no Floci end-to-end scenario, on purpose. What the emulator (`floci/floci:nightly-11082026`) does with the feature's resources, probed with the AWS SDK against a throwaway Floci started by `bin/test-docker e2e`:

| Call | Result |
|---|---|
| CloudFormation `CreateStack` with `AWS::CloudFront::ConnectionGroup` | accepted, `CREATE_COMPLETE`, but as a stub: the resource gets a made-up physical id (`CG-06b0b959`) and `Fn::GetAtt` returns the text `<Logical>.<Attribute>`, for example `ConnectionGroup.Id` and `ConnectionGroup.RoutingEndpoint`, not an id and a routing endpoint |
| CloudFront `CreateConnectionGroup` | `404 <html><body><h1>Resource not found</h1></body></html>` (`POST /2020-05-31/connection-group`) |
| CloudFront `ListConnectionGroups` | the same 404 |
| CloudFront `ListDistributionTenants` (with and without `AssociationFilter`) | the same 404 (`/2020-05-31/distribution-tenants`); `CreateDistributionTenant` and the other tenant calls live under the same unrouted paths |
| Lambda `CreateFunction` `nodejs24.x` with an inline zip (`InlineZip`) | works; the function is `Active` and `Invoke` runs the handler |
| Lambda `PutFunctionConcurrency` 0, `GetFunctionConcurrency`, `DeleteFunctionConcurrency` | work; `Invoke` while the concurrency is 0 answers `429 {"__type":"TooManyRequestsException","message":"Rate Exceeded."}`; after the delete the reserved concurrency reads as absent |

So a deploy of an environment with `tenantDomains()` gets through the emulator (the stack and the mediator are created), but the stack's outputs are not a connection group and no tenant call exists: `arco info --json` shows `tenantDomains` with the literal ids and `"tenants": null`, and `arco remove` could not list tenants (`remove.tenant_listing_incomplete`). A scenario that deployed and "passed" would prove only that CloudFormation accepts a stub, so none is added: no check pretends. Floci is not asked for a feature it does not have; when a newer image routes these calls, add the scenario then.

What is covered without real AWS:

- the mediator's JSON contract with the real packaged suffix list and a fake CloudFront and DNS: `packages/arco/runtime/test/tenant-contract.test.js` (`bin/test-docker runtime`; the integration suite runs PHP in Lambda containers and has no place for a Node handler);
- the packaged zip (`tenant-domains.js`, every `lib/tenants/*.js`, `public_suffix_list.dat`, and a `require('./...')` graph that stays inside it): `tests/Unit/Deploy/TenantMediatorPackageTest.php`;
- everything else against fakes in the unit suite.

Only real AWS can show, so these scenarios run only through [tenant-domains-acceptance.md](tenant-domains-acceptance.md): the stack with a real connection group and multi-tenant distribution, managed certificate issuance, origin access control and `Host` through the multi-tenant distribution, `CreateDistributionTenant` and its errors (duplicate, domain on another distribution, quota), the tenant delete timing after disable, the answer of `ListDistributionTenants` for an empty distribution, `arco info` and `arco remove` with and without customer domains, and the drain margin of `remove`.

### What the emulator and the fakes hid

The first real-AWS run (2026-11-17/18, [tenant-domains-acceptance.md](tenant-domains-acceptance.md#findings-of-the-first-run)) found five bugs that the unit tests (fake AWS clients) and Floci could not show. Each is fixed and pinned by a test:

| Bug (what real AWS did) | Fix | Test that pins it |
|---|---|---|
| The tenant distribution had no `ViewerCertificate`: CloudFormation failed with "configured for SNI and the minimum SSL protocol version is specified as SSLv3", leaving the stack in `ROLLBACK_COMPLETE` | 72388e2: default certificate, `sni-only`, `TLSv1.2_2021` | `tests/Unit/Deploy/Domains/TenantDomainStackTest.php`, `test_template_builds_a_shared_distribution_and_connection_group_without_tenants` |
| The mediator role had no ACM permission: `CreateDistributionTenant` was denied ("CloudFront cannot access the specified Amazon ACM certificate for the operation: RequestCertificate") | 406372f: statement `ArcoTenantCertificates` | `tests/Unit/Deploy/TenantMediatorTest.php`, `test_the_policy_is_exactly_the_mediators` |
| `GetDistributionTenantByDomain` finds only active domains, and CloudFront never activates a domain by itself: `status` answered `not_found` and the domain stayed `inactive` | 2796959: lookup by the deterministic tenant name as a fallback; `status` and a repeated `add` apply the issued certificate | `packages/arco/runtime/test/tenant-domains.test.js`: "after add, status finds the tenant by name while its domain is still inactive", "issued certificate and inactive domain: status applies it once and answers pending/activating", "a failed update does not fail the operation, reports the error name and is retried by the next status", "list never updates, and foreign or unverifiable tenants are never activated" |
| Tenant reads (`GetDistributionTenant`, the by-domain lookup, the listing) return no tags, so every tenant looked unverifiable to the mediator and foreign to `arco remove` and `arco info` | 22fec4b: ownership is read with `ListTagsForResource` on the tenant's own ARN (never a built one), failing closed; role gains `cloudfront:ListTagsForResource` | `runtime/test/tenant-domains.test.js` ("the fake models reality: tenant reads carry no tags", "status of an owned tenant whose tags come from tags() works...", "tags() throwing is ownership_unverified..."); `tests/Unit/Deploy/TenantRemovalTest.php` (`test_ownership_is_read_with_list_tags_for_resource_on_the_tenants_arn_since_cloudfront_returns_no_tags`, `test_tags_that_cannot_be_read_delete_nothing_even_with_force`); the fakes in `runtime/test/tenants-fakes.js` and `tests/Unit/Deploy/AwsDeployerTest.php` now answer without tags |
| The tenant viewer-request function called `cf.updateRequestOrigin({hostHeader})`, which CloudFront refused: the app answered 502 "The CloudFront function returned an invalid value for origin rewrite" | c6666fe: the same function and managed origin request policy as `domain()`; assets keyed by `x-forwarded-host` | `TenantDomainStackTest.php`, `test_requests_reach_the_origin_as_with_domain_and_assets_are_cached_per_customer_host` |

What the emulator cannot show, and no fake can either: the defaults CloudFront applies to a distribution without a `ViewerCertificate`, which function results CloudFront accepts for an origin, what a tenant read returns (the API reference promised tags, the service sent none), which ACM actions CloudFront uses on the caller's behalf, when a domain becomes active and what finds it meanwhile. Floci answers none of the tenant calls (table above), so the only check for these is a real run. A fake that mirrors an API reference mirrors its mistakes: when a real run shows a difference, change the fake to answer like the real service and add the test first.

## Trying an unreleased CLI in an app

`arco deploy` builds the app from the staged `composer.json` and `composer.lock`, not from the shell's environment alone: to deploy an app with Arco code that is not released, the three packages (`multiapi/arco`, `multiapi/arco-laravel`, `multiapi/arco-secrets`) must be in the composer files the build reads. The test app `arco-smoke` does this with two scripts (`scripts/use-local-arco.sh` and `scripts/arco-local.sh`, with a README section), which are the worked example:

- `scripts/use-local-arco.sh <path to the monorepo checkout>` writes `composer.local.json` and `composer.local.lock` (git-ignored; the real `composer.json` and `composer.lock` are untouched). They declare three `path` repositories to `packages/arco`, `packages/arco-laravel` and `packages/arco-secrets` with `symlink: false` (copies, so the build never follows a link out of the project) under the fixed version `0.99.0` (`ARCO_LOCAL_VERSION` changes it), then `composer update "multiapi/*"` installs them from the lock copied from the committed one. Every run removes `vendor/multiapi` and `vendor/bin/arco` first, because a copy under a fixed version would otherwise be kept; run it again after every change in the checkout. It prints the checkout's commit and whether it has uncommitted changes.
- `COMPOSER=composer.local.json` must be set in every shell that runs composer, tests or `arco`. `scripts/arco-local.sh <arco args>` sets it and runs `vendor/bin/arco`, so no shell can forget: a deploy without it ships the released packages (for tenant domains the app's routes then fail with a missing `TenantDomains` facade class).
- Back to the released packages: `unset COMPOSER; rm composer.local.json composer.local.lock; composer install`.

Keep the copies out of the app's git history, and do not use a version above the released one in a real app: `0.99.0` exists only locally.

## Bumping `FLOCI_IMAGE`

The image is pinned in one place, `FLOCI_IMAGE` in `bin/test-docker`. Lambda Web Functions exist only in Floci's `nightly-*` images for now (release 2.3.0 does not have them).

1. Pick a tag from Docker Hub (`floci/floci`, `nightly-MMDDYYYY`) and `docker pull` it.
2. Set `FLOCI_IMAGE` to it and run `composer test:e2e`.
3. If a Floci gap was skipped and now passes, remove it from this page. If a new check fails, decide whether Floci or Arco is wrong before skipping anything.
4. Commit the bump with the run's summary.

## Upstream issues

Both former gaps were filed and fixed: [floci-io/floci#5979](https://github.com/floci-io/floci/issues/5979) (S3 ACL) and [floci-io/floci#5980](https://github.com/floci-io/floci/issues/5980) (CloudFront origin).

# Real-AWS end-to-end run

`composer test:e2e-aws` (`bin/test-docker e2e-aws`, PHPUnit suite `e2e-aws`, `tests/E2e/AwsE2eTest.php`) deploys `examples/laravel` (environment `e2e`: console, scheduler every minute, queue `default`, storage `files`, cache, a public `http('reports')` HTTP function with its own Function URL, Lambda URL only, no custom domain) to the dedicated Arco E2E account and runs the same checks as the Floci suite minus the custom domain. `test_storage` must pass on AWS. It is the release gate (see [releasing.md](releasing.md)); it is manual and is not run in CI.

It is a **dry run unless `ARCO_E2E_DRY_RUN=0`**. Until the dedicated account exists, only the dry run is meaningful, and only once that account's profile is set up.

The HTTP function is public: the E2E profile needs the [HTTP function permissions](../../packages/arco/docs/getting-started.md#permissions-for-http-functions) (Function URL, `lambda:AddPermission`, `lambda:InvokeFunction` and the concurrency actions on `*-http-*` functions). It is reachable from the internet while the run lasts.

## Inputs

| Variable | |
|---|---|
| `AWS_PROFILE` | required: a profile in your `~/.aws` for the E2E account. For SSO, run `aws sso login --profile <it>` first (the container mounts `~/.aws` read-only and cannot refresh the token). |
| `ARCO_E2E_ACCOUNT` | required: the 12-digit id of the dedicated E2E account. |
| `ARCO_E2E_DRY_RUN` | `1` (default) or `0` for a real run. |
| `ARCO_E2E_DOMAIN` | optional: a name under a Route 53 hosted zone of the E2E account (for example `event.e2e.example.com`). Without it `test_event_web_mode_with_domain` is skipped. The suite takes it (and `ARCO_E2E_WEB`) out of its own environment at start and unsets both for every other `arco` process, so only that check's deploys get `domain()` or event mode. |

```sh
AWS_PROFILE=arco-e2e ARCO_E2E_ACCOUNT=123456789012 composer test:e2e-aws                       # dry run
AWS_PROFILE=arco-e2e ARCO_E2E_ACCOUNT=123456789012 ARCO_E2E_DRY_RUN=0 composer test:e2e-aws    # real run
```

The container gets a network, the repository at its host path, the `arco-test-cache` volume, a throwaway `HOME` (tmpfs) with your `~/.aws` mounted read-only at `HOME/.aws`, and from your shell exactly `AWS_PROFILE`, `ARCO_E2E_ACCOUNT` and `ARCO_E2E_DRY_RUN`. It never gets `AWS_ENDPOINT_URL` or access keys from your shell.

## Safety

- **Guard first.** Before any other AWS call, `AwsE2eCleanup::connect()` refuses when any `AWS_ENDPOINT_URL*` variable is set, when `ARCO_E2E_ACCOUNT` is not 12 digits, and when `sts:GetCallerIdentity` for the profile returns any other account (for example a production profile left active). `examples/laravel/arco.php` also locks the `e2e` environment to `ARCO_E2E_ACCOUNT` (`->account()`), so every `arco` command of the run refuses another account too.
- **One app name per run.** `arco-e2e-<8 hex>`, passed to `arco.php` as `ARCO_E2E_APP`; the APP_KEY reference follows it (`arco-ssm:/<app>/e2e/app-key`). The cleanup refuses any other app name, so it can never be pointed at `arco-example` or a real app.
- **Tag-scoped cleanup.** `arco remove` keeps queues, buckets and tables by design. `AwsE2eCleanup` finds candidates by name prefix `<app>-e2e-` (`s3:ListBuckets`, `dynamodb:ListTables`, `sqs:ListQueues`) and by tag (`tag:GetResources` with `arco:app=<app>` and `arco:environment=e2e`), and deletes one only when its name has that prefix **and** its own service reports both tags. A resource with the right name but without the tags, or tagged but named otherwise, is reported (`[cleanup] leaves alone …`) and left alone. Name and tags are checked again right before each delete. Buckets are emptied first (every version and delete marker).
- **Log groups.** A real run leaves the run's CloudWatch log groups behind (`arco remove` keeps logs). The cleanup lists `/aws/lambda/<app>-e2e*` and `/aws/lambda/web/<app>-e2e*` (`logs:DescribeLogGroups`) and deletes a group only when its name is exactly one the run's functions write to (`<app>` holds 8 random hex digits, so no other run's or real app's group can match) **and** its tags (`logs:ListTagsForResource`) do not contradict the run: both `arco:app=<app>` and `arco:environment=e2e`, or neither. Neither is accepted because Lambda creates a group untagged on its first invoke and Arco tags it afterwards only when the profile may (`logs:TagResource`); a group tagged for another app or environment is reported and left alone. Name and tags are checked again right before each delete, and each delete is reported. The dry run lists them.
- **Event web mode.** `arco remove` deletes the HTTP API, the warm-up rule and the assets bucket of `->web('event')`. If it failed, the cleanup also plans the API named exactly `<app>-e2e` (`apigateway:GetApis`, by its id, name and tags read again with `GetApi`) and the rule named exactly `arco-<app>-e2e-web-warm` (`events:DescribeRule`, `events:ListTagsForResource`), each only with both run tags; the rule's targets go first (`events:ListTargetsByRule`, `events:RemoveTargets`). The assets bucket `arco-web-assets-<app>-e2e-<account>` follows the bucket rule above, under that prefix.
- **The APP_KEY parameter** `/<app>/e2e/app-key` is the one exception: the run creates it (tagged `arco:app`, `arco:environment`) and the cleanup deletes it by that exact name.

## What a run does

Dry run (`ARCO_E2E_DRY_RUN=1`): guard, `arco package --env=e2e`, then prints the resources a real run would create (from the resolved config) and what the cleanup finds for the new app name (normally nothing). Only read calls reach AWS (`sts:GetCallerIdentity`, `List*`, `Get*`, `Describe*`, `tag:GetResources`). The checks are reported as skipped.

Real run (`ARCO_E2E_DRY_RUN=0`):

1. Guard; create the SecureString parameter `/<app>/e2e/app-key`.
2. `arco deploy --env=e2e --yes`, `arco info --env=e2e --json` for the URL.
3. Checks: `test_up`, `test_cache`, `test_storage`, `test_queue_job`, `test_scheduler`, `test_arco_command`, `test_logs`, `test_permissions_boundary` (as in the Floci table above), and with `ARCO_E2E_DOMAIN` set `test_event_web_mode_with_domain`: under a second app name of its own (`arco-e2e-<8 hex>`, its own APP_KEY parameter) the `e2e` environment is deployed with `->web('event')` and `->domain(ARCO_E2E_DOMAIN)` (`ARCO_E2E_WEB=event` and `ARCO_E2E_DOMAIN` reach `arco.php`); `https://<domain>/up` answers 200 through CloudFront (up to 15 min for the distribution and DNS), a `public/build/assets/e2e-*.css` written into the copy comes from the assets bucket with `Cache-Control: public, max-age=31536000, immutable`, the HTTP API's own URL answers 403 with `x-arco-web: origin-denied` without the origin header; then a deploy in function mode and one back in event mode, each serving `/up` on the domain; then `arco remove` and the cleanup of that app name.
4. `arco remove --env=e2e --yes`, then the cleanup prints its plan, what it leaves alone and each delete. A failed remove or a failed delete fails the run and names what is left.

Step 4 also runs when the deploy fails. If the run is killed (Ctrl-C), nothing cleans up: the app name is printed at the start (`[e2e-aws] … app arco-e2e-…`); run `AWS_PROFILE=<profile> ARCO_E2E_APP=<it> ARCO_E2E_ACCOUNT=<id> vendor/bin/arco remove --env=e2e --yes` from a copy of `examples/laravel`, then delete the retained `<app>-e2e-*` queues, bucket and table and the parameter by hand.

## Permissions of the E2E profile

Besides what `arco deploy` and `arco remove` need ([getting started: minimal IAM permissions](../../packages/arco/docs/getting-started.md#minimal-iam-permissions), with SSM scoped to `parameter/arco-e2e-*`, and the boundary's `iam:PutRolePermissionsBoundary` on `role/arco-*`, since the `e2e` environment sets `arn:aws:iam::aws:policy/PowerUserAccess`): `ssm:PutParameter`, `ssm:AddTagsToResource`, `ssm:DescribeParameters`, `ssm:DeleteParameter`; `s3:ListAllMyBuckets`, `s3:GetBucketTagging`, `s3:ListBucketVersions`, `s3:DeleteObjectVersion`, `s3:DeleteBucket`; `dynamodb:ListTables`, `dynamodb:DescribeTable`, `dynamodb:ListTagsOfResource`, `dynamodb:DeleteTable`; `sqs:ListQueues`, `sqs:GetQueueUrl`, `sqs:ListQueueTags`, `sqs:DeleteQueue`; `logs:DescribeLogGroups`, `logs:ListTagsForResource`, `logs:DeleteLogGroup`; `apigateway:GET`, `apigateway:DELETE` on `/apis` and `/apis/*`; `events:DescribeRule`, `events:ListTagsForResource`, `events:ListTargetsByRule`, `events:RemoveTargets`, `events:DeleteRule` on `rule/arco-arco-e2e-*`; `tag:GetResources`. With `ARCO_E2E_DOMAIN`, also what [event web mode](../../packages/arco/docs/getting-started.md) and `domain()` need (ACM, CloudFront, Route 53 on the zone, the assets bucket).

The cleanup itself is covered by `tests/Unit/E2e/AwsE2eCleanupTest.php` against an in-memory account (`FakeAwsAccount`): no network, no profile.
