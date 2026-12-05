# Changelog

Changes to `multiapi/arco-laravel`. The notes of each Arco release, which this package follows with the same minor
version, are in the [Arco changelog](https://github.com/multi-api/arco/blob/main/CHANGELOG.md).

## Unreleased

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
