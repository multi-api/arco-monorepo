# Changelog

Changes to `multiapi/arco-laravel`. The notes of each Arco release, which this package follows with the same minor
version, are in the [Arco changelog](https://github.com/multi-api/arco/blob/main/CHANGELOG.md).

## 0.37.1

Released 2026-12-17 with Arco 0.37.1.

- **Fixed:** a request with a JSON body (`Content-Type: application/json` or `+json`) now has its fields in
  `$request->request`, as `Request::capture()` gives under PHP-FPM, so a `_method` field overrides POST. Inertia forms
  that POST `{"_method": "PUT", ...}` reached the app as POST and got 405 in `http()` functions and event web mode
  (Octane's Worker); the classic web function was not affected. `input()`, `all()` and `json()` are unchanged.

## 0.35.0

Released 2026-12-14 with Arco 0.35.0.

- **Added:** `LambdaHttpLoop` also serves API Gateway REST API events (Lambda proxy integration, payload format 1.0),
  which event web mode uses in regions without HTTP APIs (`sa-west-1`), and answers them in 1.0 shape
  (`multiValueHeaders`, one entry per `Set-Cookie`), early answers (origin check, public files, errors) included. The
  request follows the same rules as a 2.0 event (`RestApiEvent`, `RestApiResponse`). Reached on the execute-api URL
  (`https://<id>.execute-api.<region>.amazonaws.com/live/...`), the request has the stage as its base path, so
  `url()`, redirects and assets keep `/live`; not behind CloudFront (trusted `X-Forwarded-Host`) or on a custom domain.

## 0.34.0

- **Changed:** `LambdaHttpLoop` (event web mode and `http()` functions) runs every request through Octane's
  `Laravel\Octane\Worker`, as Bref's Octane handler does and as a web function does, instead of its own partial reset
  (`resetState()`). Each request gets a sandbox (a clone) of the booted app and its config; Octane's listeners reset
  the state (Inertia's shared props, Vite, `once()`, the `array` cache, `Str`, the translator, the paginator, the URL
  generator, among others); and `RequestReceived`, `RequestHandled` and `RequestTerminated` reach the app, so Sentry
  keeps each request's user and breadcrumbs in their own scope. Kept from the loop: the answer goes out before
  terminate callbacks and `defer()`, open transactions are rolled back (now on `RequestTerminated`, or
  `WorkerErrorOccurred` when the request threw), `releaseDatabaseConnections()`, warm-ups, the origin header,
  `/.arco-http-check`, public files, binary and gzip answers, `arco.request_context`, the large-headers warning,
  `requestsPerProcess` and the clean-up of uploaded files. The request and trace ids are set in the log context after
  Octane's `FlushLogContext`. The sandbox costs about 0.5 ms per request and about 40 ms once at start-up (deferred
  providers and Octane's warmed services).
- **Changed:** `laravel/octane` (`^2.0`) is now a requirement of this package; Arco's Laravel preset already required it.

## 0.33.0

- **Added:** `temporaryUrl()` on the `s3` disks of a `storage(..., cdn: ...)` bucket returns CloudFront signed URLs
  (options `ResponseContentDisposition` and `ResponseContentType`, at most 7 days).

## 0.32.0

- **Added:** the `SES_REGION` variable sets `services.ses.region` on Lambda. Laravel's stock config takes the SES region
  from `AWS_DEFAULT_REGION`, which Lambda sets to the function's region; in a region without SES (`sa-west-1`) set
  `SES_REGION` (for example to `us-east-1`) to send through another region's SES.

## 0.31.2

- **Fixed:** `FunctionUrlResponse` keeps every chunk of a streamed response that flushes as it writes
  (`response()->stream()` with `flush()`, `eventStream()`): the chunks used to escape the buffer to stdout and the
  answer was empty.
- **Changed:** `LambdaHttpLoop::serve()` sends the answer before it runs terminate callbacks and `defer()`, the
  uploaded-file clean-up and the state reset; the request's time limit holds until they are done. `handle()` still
  returns once the request is finished.

## 0.31.1

- **Fixed:** `LambdaHttpLoop` in event web mode disarms PHP's time limit after every request (`set_time_limit(0)` in a
  `finally`, early answers included). Left armed, it ran on FrankenPHP's wall clock while the process waited for the
  next invocation, and a request to an instance idle for longer than the timeout died at once with "Maximum execution
  time exceeded".

## 0.31.0

- **Added:** with `ARCO_RELEASE_DB_CONNECTIONS=1` (what `releaseDatabaseConnections()` sets) the app's database
  connections close after every request of the web function (a listener on Octane's `RequestTerminated`), after every
  request of `LambdaHttpLoop` and after every SQS batch of `LambdaWorker`, so a warm function no longer keeps an idle
  Aurora Serverless v2 awake. `DatabaseConnections::release()` closes only the connections the app opened; Laravel
  reopens them on the next query.

## 0.30.0

- **Added: the request loop of event web mode.** `LoopOptions` (http mode with a route list, or event mode, read from
  `ARCO_WEB_MODE`, `ARCO_ORIGIN_SECRET`, `ARCO_REQUESTS_PER_PROCESS` and `ARCO_TIMEOUT`) and `ResponseWriter` /
  `BufferedResponseWriter` for `LambdaHttpLoop`; `multiapi/arco` asks for `^0.30` for `web('event')`. In event mode
  the loop answers `{"arco":"warm"}` warm-ups without touching the app, answers `403` with `x-arco-web: origin-denied`
  to a request without the origin secret (when one is set), serves the files of `public/` itself (`StaticFiles`: no
  dotted path, no PHP, nothing outside `public/`, at most about 4.5 MB), gzips text bodies over 1 KB, warns in the log
  when response headers pass 9.5 KB, and sets the request attribute `arco.request_context`. Viewer headers
  (`X-Forwarded-Host`, `CloudFront-Viewer-Address`) are trusted only once the origin secret matched, and
  `x-arco-origin` itself is never passed on to the app. `LambdaHttpLoop`'s fifth argument is still `$trustedProxy`; the
  writer is the sixth.
- **Fixed:** an `http()` answer over Lambda's 6 MB limit is a `500` with `x-arco-error: response-too-large` and a
  `response_too_large` log line.

## 0.29.0

- **Added: trusted proxy mode for HTTP functions behind CloudFront.** `LambdaHttpLoop(..., trustedProxy)` (turned on by
  Arco with `ARCO_HTTP_BEHIND_CLOUDFRONT=1` for `http(via: 'domain')`) takes the request host from `X-Forwarded-Host`
  and the client IP from `CloudFront-Viewer-Address`; other forwarded headers are still dropped. Without it (a public
  Function URL) every `cloudfront-*` header a caller sends is dropped. `multiapi/arco` asks for `^0.29` for
  `via: 'domain'`.

## 0.27.0

- **Added: HTTP functions runtime.** `LambdaHttpLoop` runs the application in web mode inside an HTTP function
  (`->http()` in `arco.php`) and `RouteMatcher` serves only the routes listed there; everything else answers 404 with
  `x-arco-http: not-served`. The application boots once per instance and stays warm: auth guards, session, queued
  cookies and redirects are reset per request, as are the locale (back to the boot-time one) and any open database
  transaction (rolled back on every resolved connection); `View::share()`, `URL::defaults()` and `config()->set()` are
  not, so middleware must set them on every request. The request host is `requestContext.domainName` (the caller's
  `Host` header only when that is absent), and the route gate and the request use the same path (`rawPath`, else
  `requestContext.http.path`). A broken provider or configuration fails
  at initialisation (`Arco.HttpInit`). Needs `multiapi/arco` `^0.27`.
