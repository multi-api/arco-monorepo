# Changelog

Changes to `multiapi/arco-laravel`. The notes of each Arco release, which this package follows with the same minor
version, are in the [Arco changelog](https://github.com/multi-api/arco/blob/main/CHANGELOG.md).

## Unreleased

- **Added: HTTP functions runtime.** `LambdaHttpLoop` runs the application in web mode inside an HTTP function
  (`->http()` in `arco.php`) and `RouteMatcher` serves only the routes listed there; everything else answers 404 with
  `x-arco-http: not-served`. The application boots once per instance and stays warm: auth guards, session, queued
  cookies and redirects are reset per request, but `View::share()`, `URL::defaults()`, `config()->set()` and
  `App::setLocale()` are not, so middleware must set them on every request. A broken provider or configuration fails
  at initialisation (`Arco.HttpInit`). Needs `multiapi/arco` `^0.27`.
