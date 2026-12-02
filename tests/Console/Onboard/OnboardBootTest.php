<?php

namespace Streams\Sdk\Tests\Console\Onboard;

use Composer\Autoload\ClassLoader;
use Streams\Core\Support\Facades\Streams;
use Streams\Sdk\Console\Onboard\DomainScaffold;
use Streams\Sdk\Console\Onboard\ManageUiEmitter;
use Streams\Sdk\Console\Onboard\SurfaceEmitter;
use Streams\Sdk\Tests\SdkTestCase;

/**
 * The emitted application has to boot and answer HTTP, not just parse.
 *
 * Every other onboard test reads the emitted files back as text, which is how
 * the first shipped app passed the suite and then failed in the browser: the
 * panel had no route (404), the login page was never registered as a Livewire
 * component (404 on /livewire/update), and the layout carried
 * `@livewireScriptConfig` next to `@livewireScripts` so Livewire booted twice.
 * None of those are visible from a string assertion; all four are visible from
 * one request.
 */
class OnboardBootTest extends SdkTestCase
{
    protected string $root = '';

    /**
     * PSR-4 prefixes this class re-points at the scratch app, so tearDown can
     * put the process autoloader back.
     *
     * @var array<string, list<string>>
     */
    protected array $replacedPrefixes = [];

    /**
     * Builds the emitted application before the container registers providers:
     * the emitted `App\Providers\StreamsServiceProvider` is what registers the
     * panel and the login component, so it has to be in this list, and the
     * `App\` classes it names have to be autoloadable when it boots.
     *
     * @return list<class-string>
     */
    protected function getPackageProviders($app)
    {
        $this->root = $this->scratchRoot();
        $this->emitApplication($this->root);
        $this->autoloadAppNamespace($this->root);

        $providers = parent::getPackageProviders($app);

        $providers[] = \Livewire\LivewireServiceProvider::class;
        $providers[] = \Streams\Ui\UiServiceProvider::class;
        $providers[] = \Streams\Api\ApiServiceProvider::class;
        // Last, so it boots after streams/ui: this mirrors a real app, where
        // the package providers discovered by Composer boot ahead of the
        // providers bootstrap/providers.php lists.
        $providers[] = \App\Providers\StreamsServiceProvider::class;

        return $providers;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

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

        $this->deleteTree($this->root);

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

        $this->assertStringContainsString('livewire', $html);
        $this->assertMatchesRegularExpression('/<script[^>]+livewire/i', $html);
        $this->assertStringNotContainsString('livewireScriptConfig', $html);

        // 4. The login page is reachable as a Livewire component over the
        // update endpoint. An unregistered component is a 404 and a missing
        // session is a 419; the provider registers it, so it is a 200.
        [$name, $id, $snapshot] = $this->snapshotFrom($html);

        $update = $this->withSession(['_token' => $token = 'onboard-boot-token'])
            ->post('/livewire/update', [
                'components' => [[
                    'snapshot' => $snapshot,
                    'data' => $snapshot['data'] ?? [],
                    'name' => $name,
                    'id' => $id,
                    'path' => 'admin/login',
                    'params' => [],
                ]],
            ], [
                'X-Livewire' => 'true',
                'X-CSRF-TOKEN' => $token,
            ]);

        $update->assertStatus(200);

        // 5. A signed-in operator reaches the generated form page. 500 is the
        // failure this guards (a form body built from the wrong component API),
        // 404 is the one the resource routing fixed.
        $manage = $this->withSession(['env_admin' => true])->get('/admin/todos');

        $this->assertLessThan(500, $manage->getStatusCode(), $this->failureOutput($manage));
        $this->assertNotSame(404, $manage->getStatusCode(), $this->failureOutput($manage));
    }

    /**
     * The Livewire snapshot the rendered page carries: [name, id, snapshot].
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>}
     */
    protected function snapshotFrom(string $html): array
    {
        $this->assertMatchesRegularExpression('/wire:snapshot="/', $html, 'the login page renders no Livewire snapshot');

        $attribute = explode('wire:snapshot="', $html, 2)[1];
        $encoded = explode('"', $attribute, 2)[0];
        $snapshot = json_decode(html_entity_decode($encoded, ENT_QUOTES), true);

        $this->assertIsArray($snapshot, 'the login snapshot is not decodable JSON');

        return [
            $snapshot['memo']['name'] ?? '',
            (string) ($snapshot['memo']['id'] ?? ''),
            $snapshot,
        ];
    }

    /**
     * The emitted body of a failure, for the assertion message: a 500 with no
     * output is undebuggable in CI.
     */
    protected function failureOutput(mixed $response): string
    {
        $content = strip_tags((string) $response->getContent());

        return 'HTTP '.$response->getStatusCode().' '.substr(trim(preg_replace('/\s+/', ' ', $content) ?: ''), 0, 400);
    }

    protected function scratchRoot(): string
    {
        $root = sys_get_temp_dir().'/streams-sdk-boot-'.uniqid('', true);
        mkdir($root.'/routes', 0777, true);

        // The emitter appends the login route to an existing routes/web.php and
        // skips the wiring when the file is missing, so the scratch app starts
        // with the file a `laravel new` app has.
        file_put_contents(
            $root.'/routes/web.php',
            "<?php\n\nuse Illuminate\\Support\\Facades\\Route;\n\n"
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
            $existing = $loader->getPrefixDir
            ();
        }

        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $previous = $loader->getPrefixDirsPsr4() ?? [];
            $this->replacedPrefixes['App\\'] = $previous['App\\'] ?? [];

            $loader->setPsr4('App\\', [$root.'/app']);
        }
    }

    protected function deleteTree(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        exec('rm -rf '.escapeshellarg($path));
    }
}
