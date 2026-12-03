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
 * wrong one and then one from an address the app has never heard of — and read
 * the panel behind the login with nothing but the session cookie that response
 * handed back.
 *
 * The application is built by `OnboardApplier` — the same object `streams:onboard
 * --apply` runs — rather than by calling the emitters by hand, so what boots here
 * is what the command writes: domain scaffold, Composer requires, manage UI and
 * surfaces in one pass. Composer itself is faked: a boot test that installed
 * packages would be slow, non-deterministic and would spend the network.
 */
class OnboardBootTest extends SdkTestCase
{
    /**
     * The credentials `seedEnvState` writes into the emitted `.env.state`: this
     * email in plain text, and a bcrypt hash of this password. They are the only
     * thing the login form's `attempt()` compares a submitted pair against, so a
     * change to the emitter shows up here as a failing sign-in.
     */
    private const ADMIN_EMAIL = 'admin@todos.test';

    private const ADMIN_PASSWORD = 'Password123123';

    /**
     * The state path the emitted login form's inputs are rendered under.
     *
     * A form object is stored as one Livewire property, so every input on the
     * page, and every error the field template can draw, sits below the form's
     * own name rather than at the top of the component's state.
     */
    private const FORM_PATH = 'data.login-form';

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

        // The sign-in has to outlive the request that performed it: `attempt()`
        // writes the admin flag with `session()` and the panel request that
        // follows is a separate request. Testbench's own driver is `array`, a
        // store that exists only for the request that made it, so the emitted
        // application gets the file driver a real install ships, saving inside
        // the scratch root. Neither driver proves much on its own here, because
        // one test process hands every request the same store instance: the
        // assertions below read the record the driver wrote under that root,
        // which is what a browser's next request actually carries.
        $app['config']->set('session.driver', 'file');
        $app['config']->set('session.files', $this->root.'/storage/framework/sessions');
    }

    protected function setUp(): void
    {
        $this->root = $this->scratchRoot();

        parent::setUp();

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
    public function test_the_applied_app_boots_and_serves_the_panel_over_http(OnboardRecipe $recipe, string $password): void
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

        // The emitted tree is the application under test, but the container the
        // harness booted still answers `base_path()` with the Testbench
        // skeleton. The emitted `LoginForm::envState()` reads the operator
        // credentials from `base_path('.env.state')`, and the panel keeps its
        // state in the application's own storage, so the running application
        // has to answer from the scratch root the way the emitted app does.
        $this->app->setBasePath($this->root);

        // The panel renders its builder assets inline through Streams' asset
        // manager, which reads them from `vendor/streams/...` under the base
        // path — the way they sit in a real application. Testbench's skeleton has
        // no vendor directory, so put a symlink to the installed packages under
        // the scratch root, and after the base path moves so it lands where the
        // panel asks for it instead of where the harness started.
        $this->linkVendor();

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

        // The page names itself before the form a person came to fill: the
        // heading and description the reference login had, and the link back to
        // the public todos page. The field's own id is the form's markup, and
        // the page component's root div carries `wire:snapshot` ahead of all of
        // it, so the order of these three says the shell draws the copy in the
        // column the form sits in, ahead of it, rather than as a second block.
        $this->assertPageContains('Admin</h1>', $html, 'the login page renders no heading');
        $this->assertPageContains(
            'Sign in to the Streams admin panel.',
            $html,
            'the login page renders no description under its heading'
        );

        // The way back to the todos page is the frontend's own: only the recipe
        // that emitted the public page has somewhere that anchor should point,
        // and for the panel-only recipe `/` is the framework's welcome page.
        if ($recipe->frontend) {
            $this->assertPageContains(
                'Back to todos',
                $html,
                'the signed-out page offers no way back to the todos page'
            );
        } else {
            $this->assertStringNotContainsString(
                'Back to todos',
                $html,
                'a recipe with no frontend links to a todos page it never emitted'
            );
        }

        $column = strpos($html, 'm-auto flex w-full flex-col items-center');
        $heading = strpos($html, 'Admin</h1>');
        $field = strpos($html, 'id="'.self::FORM_PATH.'.email"');

        $this->assertGreaterThan($column, $heading, 'the heading is not drawn inside the centered column');
        $this->assertLessThan($field, $heading, 'the heading is not drawn above the login form');

        if ($recipe->frontend) {
            $link = strpos($html, 'Back to todos');

            $this->assertGreaterThan($field, $link, 'the link back to the todos page is not drawn under the form');
        }

        // The entry the panel reads has to be on disk before the first signed-in
        // request: `withTableEntry` appends, and the manage page asserts a table
        // of exactly one.
        $this->withTableEntry('todos', ['title' => 'Ship the boot test']);

        // 4. The sign-in, over the endpoint the browser posts to. `attempt()` is
        // the only place the admin session is written, so this request is what
        // proves the panel is reachable: an update that calls nothing, or a
        // session the test seeds itself, would prove nothing at all. One recipe
        // submits the credentials the emit wrote to `.env.state`, the other gets
        // the password wrong and then an address nobody has, so every way the
        // credentials check answers is shown from the page a person looks at.
        [$name, $id, $snapshot, $raw] = $this->snapshotFrom($html);

        // Livewire v3's endpoint contract: the snapshot goes back verbatim (its
        // checksum is an HMAC over that exact text) next to the pending updates
        // and calls. Anything else is answered with a 404, not a 422.
        //
        // The two inputs are written to the state paths the page renders them
        // under — the form's own prefix, `data.login-form`, then the field — and
        // the call is the handler the emitted form's `wire:submit.prevent` binds.
        $payload = [
            'components' => [[
                'snapshot' => $raw,
                'updates' => [
                    self::FORM_PATH.'.email' => self::ADMIN_EMAIL,
                    self::FORM_PATH.'.password' => $password,
                ],
                'calls' => [[
                    'class' => '',
                    'method' => 'handleForm',
                    'params' => ['login-form', 'attempt'],
                ]],
            ]],
            'path' => $snapshot['memo']['path'] ?? 'admin/login',
            'method' => $snapshot['memo']['method'] ?? 'GET',
        ];

        $update = $this->withSession(['_token' => $token = 'onboard-boot-token'])
            ->post('/livewire/update', $payload, [
                'X-Livewire' => 'true',
                'X-CSRF-TOKEN' => $token,
            ]);

        $this->assertSame(
            200,
            $update->getStatusCode(),
            $this->failureOutput($update)."\nsnapshot: ".json_encode([$name, $id, $snapshot['memo'] ?? null])
        );

        $signedIn = $password === self::ADMIN_PASSWORD;

        if ($signedIn) {
            // Accepted credentials hand the browser to the panel. A Livewire
            // request cannot answer with a 302, so `$livewire->redirect('/admin')`
            // in `attempt()` comes back as the redirect effect the script follows.
            $this->assertSame(
                '/admin',
                $update->json('components.0.effects.redirect'),
                'the sign-in did not redirect to the panel: '.$this->failureOutput($update)
            );

            // and the flag the panel's gate reads came out of the credentials
            // check. It has to be in the record the driver wrote under the
            // application root, not only in the store instance that served the
            // sign-in: in one test process every request is handed that same
            // instance, so only the bytes on disk belong to the next request.
            $this->assertTrue(
                (bool) $this->app['session']->get('env_admin'),
                'the accepted sign-in wrote no panel flag to the session'
            );

            $persisted = $this->persistedSession();

            $this->assertContains(
                true,
                array_column($persisted, 'env_admin'),
                'the accepted sign-in left no panel flag in a session record under the '
                .'application root: '.json_encode([
                    'driver' => $this->app['config']->get('session.driver'),
                    'path' => $this->app['config']->get('session.files'),
                    'records' => $persisted,
                ], JSON_UNESCAPED_SLASHES)
            );
        } else {
            // Turned away, and told so on the field the page renders. A Livewire
            // answer for a form object carries the field's re-rendered markup
            // rather than an errors map, and the field template only draws
            // `<p data-validation-error>` when the component holds an error at
            // that input's own state path. So the proof is the section of HTML
            // between the two inputs: an error filed under a bare `email`, or
            // shown as a notification, leaves that section empty, and a substring
            // search over the whole body cannot tell the two apart.
            $field = $this->sectionBetween(
                (string) $update->json('components.0.effects.html'),
                'id="'.self::FORM_PATH.'.email"',
                'id="'.self::FORM_PATH.'.password"',
            );

            $this->assertMatchesRegularExpression(
                '/data-validation-error[^>]*>\s*Those credentials do not match\./',
                $field,
                'the login form did not show the credentials error on the email field: '
                .json_encode(['email_field' => $field], JSON_UNESCAPED_SLASHES)
            );

            // And that error has to be the answer to the credentials this payload
            // sent, not to a form that was never filled in. The endpoint returns
            // the component's new state, and the two values have to be inside the
            // object the page addresses as `login-form` — Livewire pairs each value
            // with its own metadata, hence the optional bracket, and the negated
            // classes keep the match inside that object. An update written to
            // `data.email` lands next to the form instead of in it, and is turned
            // away here as well as by the redirect above.
            $state = $update->json('components.0.snapshot');
            $state = is_string($state) ? $state : (string) json_encode($state);

            $this->assertMatchesRegularExpression(
                '/"login-form":\[?\{[^{}]*"email":"'.preg_quote(self::ADMIN_EMAIL, '/').
                '"[^{}]*"password":"'.preg_quote($password, '/').'"[^{}]*\}/',
                $state,
                'the credentials never reached the sign-in form: '.substr($state, 0, 600)
            );

            // The same answer for an address the state file never heard of. One
            // recipe's password is wrong, so on its own this case says nothing
            // about the unknown-email side of the same check, and that is the side
            // where an enumeration leak would be: the page has to render the same
            // sentence on the same field. The state this failed attempt came back
            // with goes straight back to the endpoint, as the browser would.
            $unknown = $this->withSession(['_token' => $token])
                ->post('/livewire/update', [
                    'components' => [[
                        'snapshot' => $state,
                        'updates' => [
                            self::FORM_PATH.'.email' => 'nobody@todos.test',
                            self::FORM_PATH.'.password' => self::ADMIN_PASSWORD,
                        ],
                        'calls' => [[
                            'class' => '',
                            'method' => 'handleForm',
                            'params' => ['login-form', 'attempt'],
                        ]],
                    ]],
                    'path' => $snapshot['memo']['path'] ?? 'admin/login',
                    'method' => $snapshot['memo']['method'] ?? 'GET',
                ], [
                    'X-Livewire' => 'true',
                    'X-CSRF-TOKEN' => $token,
                ]);

            $this->assertSame(200, $unknown->getStatusCode(), $this->failureOutput($unknown));

            $unknownField = $this->sectionBetween(
                (string) $unknown->json('components.0.effects.html'),
                'id="'.self::FORM_PATH.'.email"',
                'id="'.self::FORM_PATH.'.password"',
            );

            $this->assertMatchesRegularExpression(
                '/data-validation-error[^>]*>\s*Those credentials do not match\./',
                $unknownField,
                'an address the state file does not know was not answered with the same '
                .'error on the email field: '.json_encode(['email_field' => $unknownField], JSON_UNESCAPED_SLASHES)
            );

            // Nothing was signed in: the gate still turns this browser around,
            // and that turnaround is the gate's own answer, not a session this
            // test seeded. The flag `attempt()` writes on success is absent from
            // every record the driver saved under the application root, which is
            // what this browser would carry into its next request.
            $guest = $this->get('/admin/todos');

            $this->assertSame(302, $guest->getStatusCode(), $this->failureOutput($guest));
            $this->assertSame('http://localhost/admin/login', $guest->headers->get('Location'));

            $this->assertNotContains(
                true,
                array_column($this->persistedSession(), 'env_admin'),
                'the failed sign-in still handed out the panel flag: '
                .json_encode($this->persistedSession())
            );
        }

        // 5. The add action's form the emit wrote has one field. A recipe rewrites
        // that node with the stream's boolean field and the build stage renders
        // the form class from it. This runs before the manage page is requested:
        // rendering that page loads the class into this PHP process, and a rebuilt
        // file is never read a second time.
        $this->regenerateAddForm();

        // 6. The manage page the recipe emitted renders in full: the PanelPage
        // shell, the table and the add action all have to resolve through the
        // emitted resource. It used to be a 404 (pages were registered by glob)
        // and then a 500, and `assertNotSame(404, ...)` was green for both. This
        // is also the proof the sign-in worked: the session `attempt()` wrote is
        // what the panel's gate reads here, and the guest answer is the 302
        // asserted above. The case that was turned away leaves no session behind,
        // so it opens the gate by hand to reach the page at all; the signed-in one
        // must not, or the test would pass whether or not the login worked.
        $manage = $signedIn
            ? $this->get('/admin/todos')
            : $this->withSession(['env_admin' => true])->get('/admin/todos');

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
     * The two recipes an onboard run answers with today — what each one applies is
     * in the name — each with the password that case's browser types into the
     * login form. One of them is the hash in `.env.state` answers, the other is
     * not, so the suite sees both halves of the credentials check.
     *
     * @return array<string, array{0: OnboardRecipe, 1: string}>
     */
    public static function recipes(): array
    {
        return [
            'laravel surface, one panel, no api, no frontend' => [
                OnboardRecipe::fromArray([
                    'surface' => 'laravel',
                    'panels' => 1,
                    'api' => false,
                    'sample_domain' => 'Todos',
                ]),
                self::ADMIN_PASSWORD,
            ],
            // Multi-tenancy is in here like the rest of it: the recipe answers
            // with a pending generator step for tenant resolvers, and that has to
            // survive the apply and the boot too.
            'laravel surface, one panel, api, frontend, multi-tenancy' => [
                OnboardRecipe::fromArray([
                    'surface' => 'laravel',
                    'panels' => 1,
                    'api' => true,
                    'frontend' => true,
                    'multi_tenancy' => true,
                    'sample_domain' => 'Todos',
                ]),
                'NotThePassword123',
            ],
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
     * The slice of rendered markup between two markers, as the browser sees it.
     *
     * Lets a test ask about one field's own markup. A message anywhere in the
     * response is not the same thing as a message the field template drew for
     * that input's state path, and only the second one is what a person operating
     * the panel reads.
     */
    protected function sectionBetween(string $haystack, string $from, string $to): string
    {
        $start = strpos($haystack, $from);
        $end = $start === false ? false : strpos($haystack, $to, $start);

        if ($start === false || $end === false) {
            return '';
        }

        return trim(substr($haystack, $start, $end - $start));
    }

    /**
     * The session records the file driver has saved under the application root.
     *
     * This is what a browser carries into its next request, and so the only
     * session state that proves a sign-in worked: the container hands every
     * request in one test process the same store instance, which would keep a
     * flag whatever the driver and whatever the disk holds. The file store
     * writes each session with `serialize()` of its own array, so what comes
     * back is the driver's own record rather than anything parsed here.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function persistedSession(): array
    {
        $records = [];

        foreach ((array) glob($this->app['config']->get('session.files').'/*') as $file) {
            $decoded = is_file($file) ? @unserialize((string) file_get_contents($file)) : false;

            if (is_array($decoded)) {
                $records[] = $decoded;
            }
        }

        return $records;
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
        $root = $this->testTemp().'/streams-sdk-boot-'.uniqid('', true);
        mkdir($root.'/routes', 0777, true);
        mkdir($root.'/storage/framework/views', 0777, true);
        mkdir($root.'/storage/framework/sessions', 0777, true);
        // The base path moves to this root below, so the app's own log file has
        // somewhere to go when a request writes one.
        mkdir($root.'/storage/logs', 0777, true);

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
        // and the Process fake would never be exercised. The autoload block is
        // the one a `laravel new` application ships with: Laravel reads the
        // `App\` prefix back out of it to detect the application namespace when
        // the app below boots from this root.
        file_put_contents(
            $root.'/composer.json',
            "{\n    \"name\": \"acme/boot-scratch\",\n    \"require\": {\n        \"php\": \"^8.3\"\n    },\n"
           ."    \"autoload\": {\n        \"psr-4\": {\n"
           ."            \"App\\\\\": \"app/\",\n"
           ."            \"Database\\\\Factories\\\\\": \"database/factories/\",\n"
           ."            \"Database\\\\Seeders\\\\\": \"database/seeders/\"\n"
           ."        }\n    }\n}\n"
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
