<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Laravel\Fixtures;

use Illuminate\Auth\AuthServiceProvider;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Config\Repository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Cookie\CookieServiceProvider;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as KernelContract;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Session\SessionServiceProvider;
use Illuminate\View\ViewServiceProvider;
use Laravel\Octane\OctaneServiceProvider;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie as CookieFacade;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * An in-process Laravel app with the HTTP kernel (no bootstrappers) and routes for LambdaHttpLoop's tests. Like an
 * Arco app it trusts every proxy, so the tests prove the loop, not the app, decides what X-Forwarded-* says.
 */
final class HttpTestApp
{
    public readonly Application $app;
    public readonly HttpTestExceptionHandler $exceptions;
    /** @var list<string> */
    public array $hits = [];

    /** @param bool $packages also Sentry (with a DSN that is never reached) and Inertia, as an app would install them */
    public function __construct(string $basePath, bool $packages = false)
    {
        // The CLI SAPI would say console; runtime/http-loop.php sets this before it loads the app.
        putenv('APP_RUNNING_IN_CONSOLE=false');
        $this->app = new Application($basePath);
        $this->app->instance('env', 'production');
        Facade::setFacadeApplication($this->app);
        $this->app->instance(ExceptionHandler::class, $this->exceptions = new HttpTestExceptionHandler());
        $this->app->singleton(KernelContract::class, static fn (Application $app): KernelContract => new class ($app, $app->make(Router::class)) extends Kernel {
            protected $bootstrappers = [];
            protected $middleware = [AddQueuedCookiesToResponse::class];
        });
        Request::setTrustedProxies(['*'], Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO);

        $this->app->instance('config', new Repository([
            'app' => ['locale' => 'en', 'fallback_locale' => 'en'],
            'database' => ['default' => 'testing', 'connections' => ['testing' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]],
            'auth' => ['defaults' => ['guard' => 'api'], 'guards' => ['api' => ['driver' => 'token']]],
            'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
            'sentry' => ['dsn' => 'https://public@sentry.invalid/1'],
            'view' => ['paths' => [], 'compiled' => $basePath . '/views'],
            'session' => ['driver' => 'file', 'lifetime' => 120, 'cookie' => 'arco_session', 'path' => '/', 'domain' => null, 'secure' => false, 'same_site' => 'lax', 'files' => $basePath . '/sessions', 'lottery' => [0, 100], 'expire_on_close' => false, 'http_only' => true, 'partitioned' => false],
        ]));
        mkdir($basePath . '/sessions', 0777, true);
        $this->app->singleton('files', static fn (): Filesystem => new Filesystem());
        $this->app->singleton('db', static fn (Application $app): DatabaseManager => new DatabaseManager($app, new ConnectionFactory($app)));
        $this->app->register(\Illuminate\Translation\TranslationServiceProvider::class);
        $this->app->register(CookieServiceProvider::class);
        $this->app->register(SessionServiceProvider::class);
        $this->app->register(AuthServiceProvider::class);
        $this->app->register(ViewServiceProvider::class);
        $this->app->register(\Illuminate\Cache\CacheServiceProvider::class);
        // Discovered in a real app; LambdaHttpLoop runs every request through Octane's Worker.
        $this->app->register(OctaneServiceProvider::class);
        if ($packages) {
            $this->app->register(\Sentry\Laravel\ServiceProvider::class);
            $this->app->register(\Inertia\ServiceProvider::class);
        }
        Auth::viaRequest('token', static fn (Request $request) => $request->header('x-token') === null ? null : new \Illuminate\Auth\GenericUser(['id' => $request->header('x-token')]));

        $router = $this->app->make(Router::class);
        // Everything a caller could leave behind: a user, session data and a cookie for the response.
        $router->get('/state', function (Request $request) {
            $session = $request->session();
            $user = Auth::guard('api')->user();
            $before = $session->all();
            unset($before['_token']);
            if ($request->header('x-write') !== null) {
                $session->put('secret', 'A');
                CookieFacade::queue('remember', 'A');
            }
            return new JsonResponse(['user' => $user?->getAuthIdentifier(), 'session' => $before]);
        })->middleware(StartSession::class);
        // A request that changes the locale, or leaves a transaction open, for the next one to inherit.
        $router->get('/locale', function (Request $request) {
            $before = app()->getLocale();
            if ($request->query('set') !== null) {
                app()->setLocale((string) $request->query('set'));
            }
            return new JsonResponse(['before' => $before, 'after' => app()->getLocale()]);
        });
        $router->get('/transaction', function (Request $request) {
            $connection = app('db')->connection();
            $before = $connection->transactionLevel();
            if ($request->query('open') !== null) {
                $connection->beginTransaction();
                $connection->beginTransaction();
            }
            return new JsonResponse(['before' => $before, 'after' => $connection->transactionLevel()]);
        });
        $router->get('/flash', static fn (Request $request) => redirect('/x')->with('flash', $request->query('v', 'hi')))->middleware(StartSession::class);
        $router->get('/read-flash', static fn (Request $request) => new JsonResponse(['flash' => $request->session()->get('flash')]))->middleware(StartSession::class);
        $router->match(['GET', 'POST'], '/usage', fn (Request $request) => new JsonResponse([
            'ip' => $request->ip(),
            'host' => $request->getHost(),
            'secure' => $request->secure(),
            'console' => app()->runningInConsole(),
            'query' => $request->query(),
            'body' => $request->json()->all(),
            'cookie' => $request->cookie('k'),
            'forwarded' => $request->header('forwarded'),
            'input' => $request->input(),
            'headers' => array_keys($request->headers->all()),
            'files' => array_map(static fn ($file) => $file instanceof \Illuminate\Http\UploadedFile ? [$file->getClientOriginalName(), (string) file_get_contents($file->getPathname())] : null, $request->allFiles()),
        ]));
        // What one request may leave for the next in the booted app: a runtime config value, an Inertia prop shared
        // from a controller and a Sentry user and breadcrumb.
        $router->get('/config', static function (Request $request) {
            $before = config('arco.secret');
            if ($request->query('set') !== null) {
                config(['arco.secret' => $request->query('set')]);
            }
            return new JsonResponse(['before' => $before]);
        });
        $router->get('/inertia', static function (Request $request) {
            $before = \Inertia\Inertia::getShared('secret');
            if ($request->query('share') !== null) {
                \Inertia\Inertia::share('secret', $request->query('share'));
            }
            return new JsonResponse(['before' => $before]);
        });
        $router->get('/sentry', static function (Request $request) {
            $before = ['user' => null, 'breadcrumbs' => []];
            \Sentry\SentrySdk::getCurrentHub()->configureScope(static function (\Sentry\State\Scope $scope) use (&$before): void {
                $before['user'] = $scope->getUser()?->getId();
                foreach ($scope->getBreadcrumbs() as $breadcrumb) {
                    if ($breadcrumb->getCategory() === 'arco.test') {
                        $before['breadcrumbs'][] = $breadcrumb->getMessage();
                    }
                }
            });
            if ($request->query('user') !== null) {
                \Sentry\configureScope(static function (\Sentry\State\Scope $scope) use ($request): void {
                    $scope->setUser(['id' => (string) $request->query('user')]);
                });
                \Sentry\addBreadcrumb(new \Sentry\Breadcrumb(\Sentry\Breadcrumb::LEVEL_INFO, \Sentry\Breadcrumb::TYPE_DEFAULT, 'arco.test', 'visited by ' . $request->query('user')));
            }
            return new JsonResponse($before);
        });
        $router->get('/time-limit', static fn () => new JsonResponse(['limit' => ini_get('max_execution_time')]));
        // Work after the response: records when it runs and the time limit it runs under.
        $router->get('/after', function () {
            app()->terminating(static function (): void {
                $GLOBALS['arco_test_order'][] = 'terminate:' . ini_get('max_execution_time');
            });
            return 'answered';
        });
        $router->get('/other', function () {
            $this->hits[] = '/other';
            return 'other';
        });
        $router->get('/.arco-http-check', function () {
            $this->hits[] = '/.arco-http-check';
            return 'check';
        });
        $router->get('/boom', static function (): never {
            throw new \RuntimeException('boom');
        });
        $router->get('/pdf', static fn () => new Response("%PDF\xff\x00", 200, ['Content-Type' => 'application/pdf']));
        $router->get('/cookies', static function (): Response {
            $response = new Response('ok');
            $response->headers->setCookie(Cookie::create('a', '1'));
            $response->headers->setCookie(Cookie::create('b', '2'));
            return $response;
        });
        // What response()->stream() and eventStream() do: flush every chunk out of the output buffers.
        $router->get('/stream-flushed', static fn () => new StreamedResponse(static function (): void {
            foreach (['one,', 'two,', 'three'] as $chunk) {
                echo $chunk;
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            }
        }, 200, ['Content-Type' => 'text/plain']));
        $router->get('/stream', static fn () => new StreamedResponse(static function (): void {
            echo 'one,';
            echo 'two';
        }, 200, ['Content-Type' => 'text/plain']));
        $router->get('/file', static fn () => new BinaryFileResponse(__FILE__, 200, ['Content-Type' => 'text/plain']));
        $router->get('/big', static fn () => new Response(str_repeat('abcdefgh', 400), 200, ['Content-Type' => 'text/plain']));
        // Event mode serves every path: whatever no route above took ends here.
        $router->any('{any}', function (Request $request) {
            $this->hits[] = 'fallback:' . $request->getPathInfo();
            return new JsonResponse(['ip' => $request->ip(), 'host' => $request->getHost(), 'path' => $request->getPathInfo()]);
        })->where('any', '.*');
        // As the runtime's kernel bootstrap does: Octane's provider binds its listeners when the app boots.
        $this->app->boot();
        if ($packages) {
            // As when an app shares props from a provider: the factory lives in the booted app, not in one request.
            $this->app->make(\Inertia\ResponseFactory::class);
        }
    }

    public function tearDown(): void
    {
        putenv('APP_RUNNING_IN_CONSOLE');
        Request::setTrustedProxies([], 0);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
    }
}

/** Records what is reported; render() rethrows, so the loop's own safety net answers the 500. */
final class HttpTestExceptionHandler implements ExceptionHandler
{
    /** @var list<\Throwable> */
    public array $reported = [];

    public function report(\Throwable $e): void
    {
        $this->reported[] = $e;
    }

    public function shouldReport(\Throwable $e): bool
    {
        return true;
    }

    public function render($request, \Throwable $e): never
    {
        throw $e;
    }

    public function renderForConsole($output, \Throwable $e): void
    {
    }
}
