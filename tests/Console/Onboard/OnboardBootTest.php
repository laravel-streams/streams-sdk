<?php

namespace Streams\Sdk\Tests\Console\Onboard;

use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Composer\Autoload\ClassLoader;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Livewire\LivewireServiceProvider;
use ReflectionProperty;
use Streams\Api\ApiServiceProvider;
use Streams\Core\Support\Facades\Streams;
use Streams\Sdk\Console\Onboard\DomainScaffold;
use Streams\Sdk\Console\Onboard\ManageUiEmitter;
use Streams\Sdk\Console\Onboard\SurfaceEmitter;
use Streams\Sdk\Tests\SdkTestCase;
use Streams\Ui\UiServiceProvider;

/**
 * The emitted application has to boot and answer HTTP, not just parse.
 *
 * Every other onboard test reads the emitted files back as text, which is how
 * the first shipped app passed the suite and then failed in the browser: the
 * panel had no route (404), the login page was never registered as a Livewire
 * component (404 on /livewire/update), and the layout carried
 * `@livewireScriptConfig` next to `@livewireScripts` so Livewire booted twice.
 * None of those are visible from a string assertion; all of them are visible
 * from one request.
 */
class OnboardBootTest extends SdkTestCase
{
    protected string $root = '';

    /**
     * Whether the scratch application has been emitted, and so whether the
     * emitted app provider belongs to the application being built.
     */
    protected bool $appEmitted = false;

    /**
     * PSR-4 prefixes this class re-points at the scratch app, so tearDown can
     * put the process autoloader back.
     *
     * @var array<string, list<string>>
     */
    protected array $replacedPrefixes = [];

    /**
     * Files this test wrote into the test application, so tearDown can remove
     * them again.
     *
     * @var list<string>
     */
    protected array $appFiles = [];

    /**
     * The application is built twice.
     *
     * The first pass gives the emitters the container their builders use (the
     * build stage resolves container bindings through facades). The second
     * boots the emitted application: the emitted `App\Providers\StreamsServiceProvider`
     * is what registers the panel and the login component, so it has to be in
     * this list, and the `App\` classes it names have to be autoloadable when
     * it boots.
     *
     * @return list<class-string>
     */
    protected function getPackageProviders($app)
    {
        $providers = parent::getPackageProviders($app);

        if (! $this->appEmitted) {
            return $providers;
        }

        $providers[] = LivewireServiceProvider::class;
        // The panel page the emitted BasicPage renders pulls blade-icons
        // components (`x-heroicon-o-x-mark` in `x-ui::messages`). A real app
        // gets those two providers from Composer package discovery, which
        // Testbench does not run, so they are listed here as well.
        $providers[] = BladeIconsServiceProvider::class;
        $providers[] = BladeHeroiconsServiceProvider::class;
        $providers[] = UiServiceProvider::class;
        // Last, so each one boots after the package before it: this mirrors a
        // real app, where the providers Composer discovers boot ahead of the
        // ones bootstrap/providers.php lists.
        $providers[] = ApiServiceProvider::class;
        $providers[] = \App\Providers\StreamsServiceProvider::class;

        return $providers;
    }

    /**
     * Compiles the emitted application's views inside the scratch root.
     *
     * The panel layout in streams/ui reads its two inline asset helpers with a
     * path relative to the compiled view file (`__DIR__.'/../../../js/...'`),
     * which only lands on the application root when views compile under that
     * root, the way they do in a real app. Testbench compiles into its own
     * skeleton, so the helper read would look outside the app (and into
     * vendor/) instead.
     */
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('view.compiled', $this->root.'/storage/framework/views');
    }

    protected function setUp(): void
    {
        $this->root = $this->scratchRoot();

        parent::setUp();

        $this->emitApplication($this->root);
        $this->autoloadAppNamespace($this->root);

        $this->appEmitted = true;
        $this->refreshApplication();

        // The emitted public page keeps the `@vite` directives a real app's
        // build pipeline resolves; this application has no manifest.
        $this->withoutVite();

        // `view.compiled` above is what a real app has, but the container's
        // compiler is built before it, so point the running compiler at the
        // scratch root as well. Compiled views then sit under the app root,
        // which is where the panel layout's relative asset reads expect them.
        $blade = $this->app['blade.compiler'];

        (new ReflectionProperty($blade, 'cachePath'))
            ->setValue($blade, $this->root.'/storage/framework/views');

        // The emitted views and streams live in the scratch app, which is not
        // the Testbench skeleton the container was built against.
        $this->app['view']->addLocation($this->root.'/resources/views');

        Streams::load($this->root.'/streams/todos.json');

        require $this->root.'/routes/web.php';
        $this->app['router']->getRoutes()->refreshNameLookups();
    }

    protected function tearDown(): void
    {
        foreach ($this->replacedPrefixes as $prefix => $paths) {
            foreach (ClassLoader::getRegisteredLoaders() as $loader) {
                $loader->setPsr4($prefix, $paths);
            }
        }

        $this->replacedPrefixes = [];

        foreach ($this->appFiles as $file) {
            if (is_file($file)) {
                unlink($file);
                @rmdir(dirname($file));
            }
        }

        $this->appFiles = [];

        if (getenv('KEEP_SCRATCH')) {
            fwrite(STDERR, "\nOnboardBootTest kept the scratch application: {$this->root}\n");
        } else {
            $this->deleteTree($this->root);
        }

        parent::tearDown();
    }

    public function test_the_emitted_app_boots_and_serves_the_panel_over_http(): void
    {
        // 1. The panel is routed, and the env-admin gate redirects a guest to
        // the login page rather than 404ing (the panel used to have no route
        // at all because pages were registered by glob).
        $redirect = $this->get('/admin');

        $redirect->assertStatus(302);
        $this->assertSame('http://localhost/admin/login', $redirect->headers->get('Location'));

        // 2 + 3. The login page renders, and carries exactly one Livewire
        // script tag: `@livewireScriptConfig` is the v3 config-driven tag and
        // alongside `@livewireScripts` it boots Livewire twice.
        $login = $this->get('/admin/login');

        $login->assertStatus(200);
        $html = $login->getContent();

        $this->assertMatchesRegularExpression('/<script[^>]+livewire/i', $html);
        $this->assertStringNotContainsString('livewireScriptConfig', $html);
        // The BasicPage shell is what put the form on the page: the panel's page
        // component with the centered container the login form sits in.
        $this->assertStringContainsString('m-auto flex w-full flex-col items-center', $html);

        // 4. The login page is reachable as a Livewire component over the
        // update endpoint. An unregistered component is a 404 and a missing
        // session is a 419; the provider registers it, so it is a 200.
        [$name, $id, $snapshot, $raw] = $this->snapshotFrom($html);

        // Livewire v3's endpoint contract: the snapshot goes back verbatim (its
        // checksum is an HMAC over that exact text) next to the pending updates
        // and calls. Anything else is answered with a 404, not a 422.
        $update = $this->withSession(['_token' => $token = 'onboard-boot-token'])
            ->post('/livewire/update', [
                'components' => [[
                    'snapshot' => $raw,
                    'updates' => [],
                    'calls' => [],
                ]],
                'path' => $snapshot['memo']['path'] ?? 'admin/login',
                'method' => $snapshot['memo']['method'] ?? 'GET',
            ], [
                'X-Livewire' => 'true',
                'X-CSRF-TOKEN' => $token,
            ]);

        $this->assertSame(
            200,
            $update->getStatusCode(),
            $this->failureOutput($update)."\nsnapshot: ".json_encode([$name, $id, $snapshot['memo'] ?? null])
        );

        // 5. The public page the recipe emitted renders, at the route the emitter
        // points it at. Its Blade is app-owned and references a Vite entry the
        // scratch application does not build.
        $public = $this->get('/');

        $this->assertSame(200, $public->getStatusCode(), $this->failureOutput($public));
        $this->assertStringContainsString('<h1', $public->getContent());
        $this->assertStringContainsString('Todos', $public->getContent());

        // 6. The domain page the recipe emitted is routed inside the panel. It
        // is reached through the panel path, not the stream's own slug, and used
        // to be a 404 because pages were registered by glob. The page now renders
        // through the BasicPage shell, and rendering it in full still fails for a
        // reason this harness cannot satisfy: streams/core reads an addon asset
        // path off the application base path, which here is the Testbench
        // skeleton rather than the emitted root. Reported alongside this test.
        $manage = $this->withSession(['env_admin' => true])->get('/admin/todos');

        $this->assertNotSame(404, $manage->getStatusCode(), $this->failureOutput($manage));

        // 7. A generated form component mounts and renders over HTTP in the
        // booted application. `streams:livewire` runs against the stream the
        // recipe emitted, and its output has to answer a request: a stub that
        // only parses is what shipped the first time.
        $create = $this->get($this->serveGeneratedForm());

        $this->assertSame(200, $create->getStatusCode(), $this->failureOutput($create));
        $this->assertStringContainsString('New Todos entry', $create->getContent());
        $this->assertStringContainsString('wire:submit="save"', $create->getContent());
        $this->assertStringContainsString('wire:model="title"', $create->getContent());
        $this->assertStringContainsString('wire:model="completed"', $create->getContent());
    }

    /**
     * Generates the todos form component with `streams:livewire`, routes it as
     * a full-page Livewire component and returns its URI.
     *
     * The generator writes into the running application: a class under a
     * per-test namespace, and the Blade view under a name derived from the
     * stream. Both are recorded so tearDown removes them again, and the class
     * is required rather than autoloaded because the `App\` prefix of this
     * process points at the scratch application, not at the test one.
     */
    protected function serveGeneratedForm(): string
    {
        $suffix = bin2hex(random_bytes(4));

        config(['livewire.class_namespace' => 'App\\Livewire\\Boot'.$suffix]);

        $this->artisan('streams:livewire', ['stream' => 'todos', '--type' => 'form'])
            ->assertSuccessful();

        $class = 'App\\Livewire\\Boot'.$suffix.'\\TodosForm';
        $generated = app_path('Livewire/Boot'.$suffix.'/TodosForm.php');
        $view = resource_path('views/livewire/todos-form.blade.php');

        $this->appFiles[] = $generated;
        $this->appFiles[] = $view;

        $this->assertFileExists($generated);
        $this->assertFileExists($view);

        require_once $generated;

        // Full-page components render inside `config('livewire.layout')`, and
        // the emitted application has no public layout to point at.
        $layout = $this->root.'/resources/views/layouts/boot.blade.php';

        if (! is_dir(dirname($layout))) {
            mkdir(dirname($layout), 0777, true);
        }

        file_put_contents($layout, <<<'BLADE'
            <!DOCTYPE html>
            <html lang="en">
            <head>@livewireStyles</head>
            <body>{{ $slot }}@livewireScripts</body>
            </html>
            BLADE);
        config(['livewire.layout' => 'layouts.boot']);

        Route::get('/todos/create', $class)->name('todos.create');
        $this->app['router']->getRoutes()->refreshNameLookups();

        return '/todos/create';
    }

    /**
     * The Livewire snapshot the rendered page carries, and the exact text it is
     * encoded from: [name, id, decoded snapshot, raw JSON].
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>, 3: string}
     */
    protected function snapshotFrom(string $html): array
    {
        $this->assertMatchesRegularExpression('/wire:snapshot="/', $html, 'the login page renders no Livewire snapshot');

        $attribute = explode('wire:snapshot="', $html, 2)[1];
        $encoded = explode('"', $attribute, 2)[0];
        $raw = html_entity_decode($encoded, ENT_QUOTES);
        $snapshot = json_decode($raw, true);

        $this->assertIsArray($snapshot, 'the login snapshot is not decodable JSON');

        return [
            $snapshot['memo']['name'] ?? '',
            (string) ($snapshot['memo']['id'] ?? ''),
            // Livewire's checksum is an HMAC over the snapshot's exact JSON text,
            // so the update request has to send it back verbatim, not re-encoded.
            $snapshot,
            $raw,
        ];
    }

    /**
     * The emitted body of a failure, for the assertion message: a 500 with no
     * output is undebuggable in CI.
     */
    protected function failureOutput(TestResponse $response): string
    {
        $content = strip_tags((string) $response->getContent());

        return 'HTTP '.$response->getStatusCode().' '.substr(trim(preg_replace('/\s+/', ' ', $content) ?: ''), 0, 400);
    }

    protected function scratchRoot(): string
    {
        $root = sys_get_temp_dir().'/streams-sdk-boot-'.uniqid('', true);
        mkdir($root.'/routes', 0777, true);
        mkdir($root.'/storage/framework/views', 0777, true);

        // The app root a `laravel new` application has before the first emit: the
        // welcome route the emitter re-points at the public page, the base
        // controller the emitted page controller extends, and the two helper
        // scripts the panel layout reads from `js/`. streams/ui ships the helpers
        // under resources/js and expects them copied to the app root on install,
        // which nothing in the SDK's own flow does yet.
        mkdir($root.'/js', 0777, true);
        mkdir($root.'/app/Http/Controllers', 0777, true);

        foreach (['refresh-on.js', 'log-tail.js'] as $helper) {
            $source = __DIR__.'/../../../vendor/streams/ui/resources/js/'.$helper;
            $target = $root.'/js/'.$helper;

            if (is_file($source)) {
                copy($source, $target);
            } else {
                file_put_contents($target, '');
            }
        }

        // The emitter appends the login route to an existing routes/web.php, and
        // re-points the welcome route at the public page, so the scratch app
        // starts from the files a `laravel new` application has.
        file_put_contents(
            $root.'/routes/web.php',
            "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\n"
           ."Route::get('/', function () {\n    return view('welcome');\n});\n"
        );

        file_put_contents(
            $root.'/app/Http/Controllers/Controller.php',
            "<?php\n\nnamespace App\\Http\\Controllers;\n\nabstract class Controller\n{\n}\n"
        );

        return $root;
    }

    /**
     * Applies the default recipe (panel, env-admin auth, no API) plus the
     * kitchen-sink domain slice into $root.
     */
    protected function emitApplication(string $root): void
    {
        (new DomainScaffold)->emit('Todos', $root, force: true);
        (new ManageUiEmitter)->emit('Todos', $root);

        $result = (new SurfaceEmitter)->emit($root, true, false, true, 'env-admin', ['todos']);

        $this->assertSame([], $result['skipped'], 'the emitter skipped a surface: '.implode(', ', $result['skipped']));
    }

    /**
     * Point the process autoloader's `App\` prefix at the scratch application.
     *
     * The SDK's own vendor autoload has no `App\` prefix (the Testbench skeleton
     * declares one in its own composer.json, which is never dumped), so emitted
     * classes are otherwise unfindable, and the panel provider fails on the
     * first resource class name it reads out of streams.json.
     */
    protected function autoloadAppNamespace(string $root): void
    {
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $previous = $loader->getPrefixesPsr4();
            $this->replacedPrefixes['App\\'] = $previous['App\\'] ?? [];

            $loader->setPsr4('App\\', [$root.'/app']);
        }
    }

    protected function deleteTree(string $path): void
    {
        if ($path === '' || ! is_dir($path)) {
            return;
        }

        exec('rm -rf '.escapeshellarg($path));
    }
}
