<?php declare(strict_types=1);

namespace Multiapi\Arco\Laravel\Http;

use Illuminate\Foundation\Application;
use Laravel\Octane\ApplicationFactory;

/**
 * Hands Octane's Worker the app Arco's runtime already booted (runtime/http-loop.php, like public/index.php), instead
 * of a second one from bootstrap/app.php. The rest is what Octane's own factory does once the app is booted: the
 * deferred providers are loaded and the `octane.warm` services resolved in the base app, so every request's sandbox
 * (a clone of it) starts with them.
 *
 * @internal
 */
final class BootedApplicationFactory extends ApplicationFactory
{
    public function __construct(private readonly Application $app)
    {
        parent::__construct($app->basePath());
    }

    /** @param array<array-key, mixed> $initialInstances */
    public function createApplication(array $initialInstances = []): Application
    {
        foreach ($initialInstances as $key => $value) {
            $this->app->instance((string) $key, $value);
        }
        $this->app->loadDeferredProviders();

        return $this->warm($this->app);
    }
}
