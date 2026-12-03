<?php

namespace Streams\Sdk\Tests\Console\Onboard;

use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use Composer\Autoload\ClassLoader;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Livewire\LivewireServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Streams\Api\ApiServiceProvider;
use Streams\Core\Support\Facades\Streams;
use Streams\Sdk\Console\Onboard\OnboardApplier;
use Streams\Sdk\Console\Onboard\OnboardRecipe;
use Streams\Sdk\Tests\SdkTestCase;
use Streams\Ui\UiServiceProvider;

/**
 * The application a recipe applies has to boot and answer HTTP, not just parse.
 *
 * Every other onboard test reads the emitted files back as text, which is how
 * the first shipped app passed the suite and then failed in the browser: the
 * panel had no route (404), the login page was never registered as a Livewire
 * component (404 on /livewire/update), and the layout carried
 * `@livewireScriptConfig` next to `@livewireScripts` so Livewire booted twice.
 * None of those are visible from a string assertion; all of them are visible
 * from one request. Nor is a sign-in: the panel page only renders once the
 * form's `attempt()` has run over `/livewire/update` and the guard it calls
 * there has accepted the credentials, so the two recipes here submit the form
 * the way a browser does — one request with the seeded password, one with the
 * wrong one — and read the panel behind the login with nothing but the session
 * cookie that response handed back.
 *
 * The application is built by `OnboardApplier` — the same object `streams:onboard
 * --apply` runs — rather than by calling the emitters by hand, so what boots here
 * is what the command writes: domain scaffold, Composer requires, manage UI and
 * surfaces in one pass. Composer itself is faked: a boot test that installed
 * packages would be slow, non-deterministic and would spend the network.
 */
class OnboardBootTest extends SdkTestCase
{
    protected string $root = '';

    protected OnboardApplier $applier;

    /**
     * The recipe under test, set by the test method before the emitted
     * application is booted, so `getPackageProviders` can add the providers the
     * recipe asked for.
     */
    protected ?OnboardRecipe $recipe = null;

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
     * The `vendor/streams` symlink this test puts in the Testbench application
     * skeleton, so tearDown can remove it again.
     */
    protected string $vendorLink = '';

    /**
     * Files this test wrote into the test application, so tearDown can remove
     * them again.
     *
     * @var list<string>
     */
    protected array $appFiles = [];

    /**
     * Entries this test saved, by the directory their stream keeps them in,
     * holding whatever was already there.
     *
     * @var array<string, list<string>>
     */
    protected array $entryFiles = [];

    /**
     * Directories that did not exist before an entry was saved into them.
     *
     * @var list<string>
     */
    protected array $entryDirs = [];

    /**
     * The application is built twice.
     *
     * The first pass gives the applier the container its builders use (the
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
        // The API surface the kitchen-sink recipe asked for: a real app gets it
        // from the `composer require streams/api` the applier ran, which is
        // faked here, so it is registered by hand.
        if ($this->recipe?->api) {
            $providers[] = ApiServiceProvider::class;
        }
        // Last, so each one boots after the package before it: this mirrors a
        // real app, where the providers Composer discovers boot ahead of the
        // ones bootstrap/providers.php lists.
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

        // The panel renders its builder assets inline through Streams' asset
        // manager, which reads them from `vendor/streams/...` under the base
        // path — the way they sit in a real application. Testbench's skeleton has
        // no vendor directory, so point it at the installed packages instead of
        // letting the panel layout fatal on a missing file.
        $this->linkVendor();

        // Built after the application exists: the emitter the applier defaults to
        // reads the build config through the container in its constructor.
        $this->applier = new OnboardApplier;

        // Composer is never real here: the applier's `composer require streams/ui`
        // and `composer require streams/api` steps answer successfully out of this
        // fake, so the boot test spends its time on the HTTP layer. Anything else
        // that reaches for a process is reported as a failure by the arm below it.
        Process::fake([
            'composer require streams/ui:*' => new FakeProcessResult(
                command: 'composer require streams/ui:'.OnboardApplier::REQUIRE_VERSION,
                output: "./composer.json has been updated\n",
            ),
            'composer require streams/api:*' => new FakeProcessResult(
                command: 'composer require streams/api:'.OnboardApplier::REQUIRE_VERSION,
                output: "./composer.json has been updated\n",
            ),
            '*' => new FakeProcessResult(exitCode: 1, errorOutput: 'unexpected process call in OnboardBootTest'),
        ]);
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
        $this->removeEntries();
        $this->recipe = null;

        if ($this->vendorLink !== '') {
            if (is_link($this->vendorLink)) {
                unlink($this->vendorLink);
            }

            @rmdir(dirname($this->vendorLink));
        }

        $this->vendorLink = '';

        if (getenv('KEEP_SCRATCH')) {
            fwrite(STDERR, "\nOnboardBootTest kept the scratch application: {$this->root}\n");
        } else {
            $this->deleteTree($this->root);
        }

        parent::tearDown();
    }

    #[DataProvider('recipes')]
    public function test_the_applied_app_boots_and_serves_the_panel_over_http(OnboardRecipe $recipe): void
    {
        $this->recipe = $recipe;

        // One pass, the same one `streams:onboard --apply` takes. It is asserted
        // here because a step that failed quietly still leaves a tree on disk,
        // and the requests below would then be testing half an application.
        $steps = $this->applier->apply($recipe, $this->root, true, false);

        $failed = array_values(array_filter($steps, fn (array $step) => ($step['status'] ?? '') === 'failed'));
        $this->assertSame([], $failed, json_encode($failed, JSON_UNESCAPED_SLASHES));

        // The require steps ran through the fake, and no other process did.
        Process::assertRan('composer require streams/ui:'.OnboardApplier::REQUIRE_VERSION);

        $apiRequire = 'composer require streams/api:'.OnboardApplier::REQUIRE_VERSION;

        if ($recipe->api) {
            Process::assertRan($apiRequire);
        } else {
            Process::assertNotRan($apiRequire);
        }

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

        // 5. The add action's form the emit wrote has one field. A recipe rewrites
        // that node with the stream's boolean field and the build stage renders
        // the form class from it. This runs before the manage page is requested:
        // rendering that page loads the class into this PHP process, and a rebuilt
        // file is never read a second time.
        $this->regenerateAddForm();

        // 6. The manage page the recipe emitted renders in full for a signed-in
        // admin: the PanelPage shell, the table and the add action all have to
        // resolve through the emitted resource. It used to be a 404 (pages were
        // registered by glob) and then a 500, and `assertNotSame(404, ...)` was
        // green for both.
        $this->withTableEntry('todos', ['title' => 'Ship the boot test']);

        $manage = $this->withSession(['env_admin' => true])->get('/admin/todos');

        // The body comes first: a 500 with no output is undebuggable in CI.
        $this->assertSame(200, $manage->getStatusCode(), $this->failureOutput($manage));

        $manage->assertStatus(200);

        $panel = $manage->getContent();

        // A rendered Livewire tree, the emitted table with its column and the
        // saved entry, and the add action's modal trigger.
        $this->assertPageContains('wire:snapshot="', $panel, 'the manage page is not a Livewire page');
        $this->assertPageContains('todos-table', $panel, 'the emitted table did not render');
        $this->assertPageContains('Manage Todos', $panel, 'the page heading did not render');
        $this->assertPageContains('Add Todo', $panel, 'the add action did not render');
        $this->assertPageContains('Ship the boot test', $panel, 'the saved entry did not render');
        $this->assertPageMatches('/data-matching-total="\s*1"/', $panel, 'the table does not hold one entry');

        // 7. The add action opens the form that build rendered, and its boolean
        // field is a toggle.
        $this->assertPageContains(
            'aria-checked',
            $this->serveComponentRendererForm($panel),
            'the boolean `completed` field did not render as a ToggleInput'
        );
    }

    /**
     * Rewrites the emitted `todos.actions.add` node with a recipe and builds the
     * form class from it, the same two calls `streams:make` documents: a recipe
     * edits the tree and does not write PHP, the path on its own builds it. This
     * is the `ComponentRenderer` path — `streams:livewire` is the old generator and
     * builds nothing here.
     *
     * The emit's own form has only `title`, so the boolean field this adds is
     * what the build stage has to map to a builder class.
     */
    protected function regenerateAddForm(): void
    {
        $recipe = $this->root.'/add-todo.recipe.json';

        file_put_contents($recipe, json_encode([
            'path' => 'todos.actions.add',
            'input' => [
                'handle' => 'add',
                'label' => 'Add Todo',
                'type' => 'modal',
                'form' => [
                    'handle' => 'form',
                    'name' => 'Add Todo',
                    'sections' => [
                        'basics' => [
                            'handle' => 'basics',
                            'name' => 'Basics',
                            'fields' => [
                                ['handle' => 'title', 'type' => 'string', 'required' => true],
                                ['handle' => 'completed', 'type' => 'boolean'],
                            ],
                        ],
                    ],
                    'buttons' => [
                        ['handle' => 'save', 'label' => 'Save'],
                        ['handle' => 'cancel', 'label' => 'Cancel'],
                    ],
                ],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $tree = ['--tree' => $this->root.'/streams.json', '--output' => $this->root];

        $edited = Artisan::call('streams:make', $tree + [
            '--json' => $recipe,
            '--no-interaction' => true,
        ]);
        $editedOutput = Artisan::output();
        $edit = json_decode($editedOutput, true);

        $this->assertSame(0, $edited, $editedOutput);
        $this->assertIsArray($edit, 'the recipe did not answer with JSON: '.$editedOutput);
        $this->assertTrue($edit['written'] ?? false, $editedOutput);

        $built = Artisan::call('streams:make', $tree + [
            'path' => 'todos.actions.add',
            '--json' => true,
            '--no-interaction' => true,
        ]);
        $output = Artisan::output();
        $build = json_decode($output, true);

        $this->assertSame(0, $built, $output);
        $this->assertIsArray($build, 'the build did not answer with JSON: '.substr($output, 0, 400));

        foreach (['failed', 'unapplied', 'conflicts'] as $key) {
            $this->assertSame([], $build['report'][$key] ?? [], $output);
        }

        // The recipe edit landed in the stream file the app tree points at, which
        // is the only reason the build has a boolean field to render.
        $definition = json_decode((string) file_get_contents($this->root.'/streams/todos.json'), true);
        $fields = $definition['ui']['actions']['add']['form']['sections']['basics']['fields'] ?? [];

        $this->assertSame(['title', 'completed'], array_column($fields, 'handle'));

        // The build rendered the field from that node. A mapping that names a
        // builder class the UI package does not have is caught here as well as in
        // the mount below.
        $form = (string) file_get_contents($this->root.'/app/Domains/Todos/Panel/Forms/TodosActionsAddForm.php');

        $this->assertStringContainsString('ToggleInput::make(\'completed\')', $form, $form);
        $this->assertStringNotContainsString('TextInput::make(\'completed\')', $form, $form);
    }

    /**
     * Serves the form class `streams:make` just rendered, over the route the
     * emitted application gives it.
     *
     * This is the path a real app takes: the page renders the action button, the
     * browser posts the call to the Livewire endpoint with the snapshot it was
     * given, and the answer carries the rendered form. The emitted action resolves
     * `App\Domains\Todos\Panel\Forms\TodosActionsAddForm`, the class the build
     * stage wrote from the `ComponentRenderer` map, so a field type mapped to a
     * builder class that does not exist is a fatal error inside that answer —
     * which is exactly what a string assertion on the generated file cannot see.
     * The body carries the rendered form inside Livewire's JSON envelope.
     */
    protected function serveComponentRendererForm(string $html): string
    {
        $this->assertPageMatches(
            "/mountAction\('([^']+)'\)/",
            $html,
            'the manage page renders no mountable action'
        );

        preg_match("/mountAction\('([^']+)'\)/", $html, $mountedAction);
        $action = $mountedAction[1];

        [, , $snapshot, $raw] = $this->snapshotFrom($html);

        $mounted = $this->withSession(['_token' => $token = 'onboard-boot-mount'])
            ->post('/livewire/update', [
                'components' => [[
                    'snapshot' => $raw,
                    'updates' => [],
                    'calls' => [[
                        'class' => '',
                        'method' => 'mountAction',
                        'params' => [$action],
                    ]],
                ]],
                'path' => $snapshot['memo']['path'] ?? 'admin/todos',
                'method' => $snapshot['memo']['method'] ?? 'GET',
            ], [
                'X-Livewire' => 'true',
                'X-CSRF-TOKEN' => $token,
            ]);

        $this->assertSame(200, $mounted->getStatusCode(), $this->failureOutput($mounted));

        $body = json_encode(json_decode($mounted->getContent(), true), JSON_UNESCAPED_SLASHES);
        $this->assertPageContains(
            'completed',
            (string) $body,
            'the mounted form does not render the boolean field'
        );

        // The `boolean` field has to render through `Streams\Ui\Builders\Inputs\ToggleInput`
        // (a switch button that entangles its state), not the default text input:
        // the mapping in ComponentRenderer::INPUTS is what selects it, and the
        // first shipped app mapped it to a class that does not exist.
        $this->assertMatchesRegularExpression("/entangle\('[^']*completed'\)/", $body, 'completed did not render as a toggle');
        $this->assertDoesNotMatchRegularExpression('/<input[^>]+completed/', $body, 'completed rendered as a text input');

        return $body;
    }

    /**
     * The two recipes an onboard run answers with today: the defaults a `laravel
     * new` application takes, and everything on. Both have to boot.
     *
     * @return array<string, array{0: OnboardRecipe}>
     */
    public static function recipes(): array
    {
        return [
            'default recipe' => [OnboardRecipe::fromArray([
                'surface' => 'laravel',
                'panels' => 1,
                'api' => false,
                'sample_domain' => 'Todos',
            ])],
            'kitchen sink' => [OnboardRecipe::fromArray([
                'surface' => 'laravel',
                'panels' => 1,
                'api' => true,
                'frontend' => true,
                'sample_domain' => 'Todos',
            ])],
        ];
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

    /**
     * Content assertion for a rendered page. PHPUnit's own version prints the
     * whole document on failure, which runs to tens of kilobytes and buries the
     * reason for the failure, so this prints a short plain-text window instead.
     */
    protected function assertPageContains(string $needle, string $html, string $why): void
    {
        if (str_contains($html, $needle)) {
            $this->assertTrue(true);

            return;
        }

        $this->fail($why."\n\nexpected to find [".$needle.'] in '.$this->excerpt($html));
    }

    protected function assertPageMatches(string $pattern, string $html, string $why): void
    {
        if (preg_match($pattern, $html) === 1) {
            $this->assertTrue(true);

            return;
        }

        $this->fail($why."\n\nexpected to match [".$pattern.'] in '.$this->excerpt($html));
    }

    /**
     * The document as flat text, trimmed to something a failure message carries.
     */
    protected function excerpt(string $html): string
    {
        $text = trim(preg_replace('/\s+/', ' ', strip_tags($html)) ?: '');

        return '('.strlen($html).' bytes) '.substr($text, 0, 600);
    }

    protected function scratchRoot(): string
    {
        $root = sys_get_temp_dir().'/streams-sdk-boot-'.uniqid('', true);
        mkdir($root.'/routes', 0777, true);
        mkdir($root.'/storage/framework/views', 0777, true);

        // The app root a `laravel new` application has before the first emit: the
        // welcome route the emitter re-points at the public page, the base
        // controller the emitted page controller extends, the manifest the
        // applier's require steps edit, and the two helper scripts the panel
        // layout reads from `js/`. streams/ui ships the helpers under
        // resources/js and expects them copied to the app root on install, which
        // nothing in the SDK's own flow does yet.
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

        // Without a manifest the require steps are skipped as "no composer.json",
        // and the Process fake would never be exercised.
        file_put_contents(
            $root.'/composer.json',
            "{\n    \"name\": \"acme/boot-scratch\",\n    \"require\": {\n        \"php\": \"^8.3\"\n    }\n}\n"
        );

        return $root;
    }

    /**
     * The panel layout and the table builder read their JavaScript out of
     * `vendor/streams/...` under the base path, the way those files sit in a
     * real application. Testbench's skeleton has no `vendor` directory, so put
     * a symlink to the installed packages where the asset manager looks.
     */
    protected function linkVendor(): void
    {
        $target = realpath(__DIR__.'/../../../vendor/streams');
        $link = base_path('vendor/streams');

        if (! $target || is_file($link)) {
            return;
        }

        if (! is_dir(dirname($link))) {
            mkdir(dirname($link), 0777, true);
            $this->appFiles[] = dirname($link);
        }

        if (! is_link($link)) {
            symlink($target, $link);
        }

        $this->vendorLink = $link;
    }

    /**
     * Saves one entry so the emitted table has a row to render.
     *
     * The emitted stream's filebase source reads and writes the running
     * application's own `streams/data/<handle>` directory, which for this test
     * is inside the Testbench skeleton, so what was already there is remembered
     * and the new files are removed again in tearDown.
     */
    protected function withTableEntry(string $handle, array $attributes): void
    {
        $dir = base_path('streams/data/'.$handle);

        if (! isset($this->entryFiles[$dir])) {
            if (! is_dir($dir)) {
                mkdir($dir, 0777, true);
                $this->entryDirs[] = $dir;
            }

            $this->entryFiles[$dir] = glob($dir.'/*') ?: [];
        }

        entries($handle)->create($attributes);
    }

    protected function removeEntries(): void
    {
        foreach ($this->entryFiles as $dir => $existing) {
            foreach (glob($dir.'/*') ?: [] as $file) {
                if (! in_array($file, $existing, true)) {
                    @unlink($file);
                }
            }
        }

        foreach (array_reverse($this->entryDirs) as $dir) {
            @rmdir($dir);
            @rmdir(dirname($dir));
            @rmdir(dirname($dir, 2));
        }

        $this->entryFiles = [];
        $this->entryDirs = [];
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
