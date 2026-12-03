<?php

namespace Streams\Sdk\Tests\Console\Onboard;

use PhpParser\Error;
use PhpParser\ParserFactory;
use Streams\Sdk\Console\Onboard\DomainScaffold;
use Streams\Sdk\Console\Onboard\ManageUiEmitter;
use Streams\Sdk\Console\Onboard\SurfaceEmitter;
use Streams\Sdk\Tests\SdkTestCase;

class SurfaceEmitterTest extends SdkTestCase
{
    /**
     * Export names of the PUBLISHED @laravel-streams/api-client, read from the
     * `export { … }` statement of dist/module.js of the installed 3.0.0 tarball
     * on 2026-11-29 (`npm view @laravel-streams/api-client version` => 3.0.0),
     * plus `CsrfMiddleware`: the name the 3.1 line adds, which the emitted
     * entry imports and the DEPENDENCIES spec in SurfaceEmitter now requires.
     *
     * The published release — not the api-client checkout next to this repo — is
     * what a fresh app installs, so it is what the emitted entry compiles
     * against. Importing a name the installed bundle does not export made Vite
     * abort with `"X" is not exported by
     * node_modules/@laravel-streams/api-client/dist/module.js`; the build wrote
     * no public/build/manifest.json, and the panel layout's @vite() then threw
     * ViteManifestNotFound on every panel page.
     */
    private const PUBLISHED_API_CLIENT_EXPORTS = [
        'AuthorizationMiddleware',
        'Client',
        'Criteria',
        'CriteriaMiddleware',
        'CsrfMiddleware',
        'Entries',
        'ETagMiddleware',
        'FetchError',
        'FetchHeaders',
        'FetchRequest',
        'Middleware',
        'QueryMiddleware',
        'RequestDataMiddleware',
        'Resource',
        'ResponseDataMiddleware',
        'Streams',
    ];

    protected string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = $this->testTemp().'/streams-sdk-surface-'.uniqid();
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->deleteTree($this->root);

        parent::tearDown();
    }

    public function test_env_admin_panel_emits_valid_php(): void
    {
        $result = (new SurfaceEmitter)->emit($this->root, true, true, true, 'env-admin', ['todos']);

        $this->assertContains($this->root.'/app/Providers/StreamsServiceProvider.php', $result['files']);
        $this->assertEmittedPhpParses($result['files']);

        $php = (string) file_get_contents($this->root.'/app/Providers/StreamsServiceProvider.php');

        // The env-admin gate is middleware on the panel; the login page is a
        // plain web route, not a registered panel page (it never was routable
        // through the old glob, which skipped it by class name).
        $this->assertStringContainsString(
            '\\App\Http\Middleware\EnsureEnvAdmin::class',
            $php,
        );
        $this->assertContains($this->root.'/app/Domains/Admin/Panel/Pages/Login.php', $result['files']);
    }

    public function test_panel_without_auth_emits_valid_php(): void
    {
        $result = (new SurfaceEmitter)->emit($this->root, false, true, true, 'none', ['todos']);

        $this->assertContains($this->root.'/app/Providers/StreamsServiceProvider.php', $result['files']);
        $this->assertEmittedPhpParses($result['files']);
    }

    /**
     * ADR 0019 rule 5 (a resource routes its own pages) plus P6 (no glob).
     * Registering pages by globbing the Panel/Pages directory is what left
     * every onboarded panel page without a route: a page is reachable only
     * through the resource that declares it in getPages().
     */
    public function test_the_provider_registers_panel_resources_rather_than_globbing_pages(): void
    {
        (new DomainScaffold)->emit('Todos', $this->root, force: true);
        (new ManageUiEmitter)->emit('Todos', $this->root);

        $result = (new SurfaceEmitter)->emit($this->root, false, true, true, 'env-admin', ['todos']);

        $this->assertEmittedPhpParses($result['files']);

        $php = (string) file_get_contents($this->root.'/app/Providers/StreamsServiceProvider.php');

        $this->assertStringNotContainsString('glob(', $php);
        $this->assertStringContainsString('->path(\'admin\')', $php);
        $this->assertStringContainsString('->resources([', $php);
        $this->assertStringContainsString(
            '\App\Domains\Todos\Panel\Resources\TodosPanelResource::class,',
            $php,
        );
        // Pages belong to the resource, not to the panel registration.
        $this->assertStringNotContainsString('TodosPagesManage::route(', $php);
    }

    /**
     * The env-admin login is a standalone Livewire page: no panel resource
     * declares it in getPages() (ADR 0019 rule 5), so nothing routes or registers
     * it. The provider owns that half — a $components list boot() hands to
     * Livewire::component() — while the page keeps its plain web route.
     */
    public function test_the_env_admin_provider_registers_the_standalone_livewire_pages(): void
    {
        $result = (new SurfaceEmitter)->emit($this->root, false, true, true, 'env-admin', ['todos']);

        $this->assertEmittedPhpParses($result['files']);

        $php = (string) file_get_contents($this->root.'/app/Providers/StreamsServiceProvider.php');

        $this->assertStringContainsString('use Livewire\Livewire;', $php);
        $this->assertStringContainsString('protected array $components = [', $php);
        $this->assertStringContainsString('\App\Domains\Admin\Panel\Pages\Login::class,', $php);
        $this->assertStringContainsString('foreach ($this->components as $component) {', $php);
        $this->assertStringContainsString('Livewire::component($component);', $php);

        // Registration sits in boot(), not in a second method.
        $boot = substr($php, (int) strpos($php, 'public function boot(): void'));
        $this->assertStringContainsString('Livewire::component($component);', $boot);
    }

    /**
     * The login renders through the BasicPage shell (it inherits the view from
     * its base), so the standalone layout and Livewire view the earlier recipe
     * seeded were dead code: an onboarded app got two files nothing rendered,
     * and the layout's own card made the login look like nothing else in the
     * app.
     */
    public function test_the_env_admin_recipe_emits_no_standalone_login_layout(): void
    {
        $result = (new SurfaceEmitter)->emit($this->root, false, true, true, 'env-admin', ['todos']);

        $dead = [
            $this->root.'/resources/views/layouts/admin-login.blade.php',
            $this->root.'/resources/views/livewire/admin/login.blade.php',
        ];

        foreach ($dead as $path) {
            $this->assertFileDoesNotExist($path);
            $this->assertNotContains($path, $result['files']);
            $this->assertNotContains($path, $result['skipped']);
        }
    }

    /**
     * The emitted shell has no @error line of its own: a streams/ui input
     * renders its own error only for the Livewire error-bag key equal to that
     * input's full state path, which the form prefixes with its own state path
     * ('data.login-form.email' for this form). Recorded under the bare 'email'
     * key the failure existed but rendered nothing — a wrong password reloaded
     * the page with no message. Both calls have to use the path the form
     * derives, and resetErrorBag has to use the same one or the first failure
     * outlives a later correct attempt.
     */
    public function test_the_emitted_login_form_records_the_failure_under_the_email_state_path(): void
    {
        $result = (new SurfaceEmitter)->emit($this->root, false, true, true, 'env-admin', ['todos']);

        $form = $this->root.'/app/Domains/Admin/Panel/Forms/LoginForm.php';

        // file_get_contents() on a missing file warns and returns '', which
        // would leave the absence checks below vacuously true.
        $this->assertContains($form, $result['files']);
        $this->assertFileExists($form);

        $php = (string) file_get_contents($form);
        $attempt = substr($php, (int) strpos($php, 'public function attempt('));

        // Derived from the form, so a form under another name still lines up.
        $this->assertStringContainsString("\$fieldPath = \$this->getStatePath().'.email';", $attempt);
        $this->assertStringContainsString('$livewire->addError($fieldPath, ', $attempt);
        $this->assertStringContainsString('$livewire->resetErrorBag($fieldPath);', $attempt);

        foreach (["addError('email'", "resetErrorBag('email'", "'data.login-form'"] as $notAllowed) {
            $this->assertStringNotContainsString($notAllowed, $attempt);
        }

        // The success path is unchanged.
        $this->assertStringContainsString("session(['env_admin' => true]);", $attempt);
        $this->assertStringContainsString("\$livewire->redirect('/admin');", $attempt);
    }

    /**
     * The non-panel base an onboarded app gets has to match the reference: the
     * streams/ui Page base owns render() and the page shell, and HasComponents
     * owns the component list, so the app class only declares its view and its
     * components. A bare `Livewire\Component` with a hand-rolled render() gets
     * neither the page shell nor the builder component wiring.
     */
    public function test_the_basic_page_extends_the_streams_page_base_and_uses_has_components(): void
    {
        $result = (new SurfaceEmitter)->emit($this->root, false, true, true, 'env-admin', ['todos']);

        $this->assertEmittedPhpParses($result['files']);

        $page = $this->root.'/app/Livewire/BasicPage.php';

        // file_get_contents() on a missing file warns and returns '', which
        // would leave the absence checks below vacuously true.
        $this->assertFileExists($page);
        $this->assertContains($page, $result['files']);

        $php = (string) file_get_contents($page);

        $this->assertStringContainsString('use Streams\Ui\Livewire\Pages\Page;', $php);
        $this->assertStringContainsString('use Streams\Ui\Builders\Concerns as Common;', $php);
        $this->assertStringContainsString('use Common\HasComponents;', $php);
        $this->assertStringContainsString('abstract class BasicPage extends Page', $php);
        $this->assertStringContainsString('public ?array $data = [];', $php);
        $this->assertStringContainsString("protected static string \$view = 'livewire.app.basic-page';", $php);
        $this->assertStringContainsString('public function getComponents(): array', $php);
        $this->assertStringContainsString('return [];', $php);

        // The heading is optional: a page that says nothing about it gets
        // nothing, which is how the other standalone pages keep rendering the
        // way they did, and the shell reads it through the accessor.
        $this->assertStringContainsString('protected ?string $heading = null;', $php);
        $this->assertStringContainsString('public function getHeading(): ?string', $php);
        $this->assertStringContainsString('return $this->heading;', $php);

        $this->assertStringNotContainsString('extends Component', $php);
        $this->assertStringNotContainsString('Livewire\Component', $php);
        // The Page base owns the layout and the render, so the app class does not.
        $this->assertStringNotContainsString('protected static string $layout', $php);
        $this->assertStringNotContainsString('public function render(', $php);

        // The login page still hangs off it and supplies its own components.
        $login = (string) file_get_contents($this->root.'/app/Domains/Admin/Panel/Pages/Login.php');
        $this->assertStringContainsString('class Login extends BasicPage', $login);
        $this->assertStringContainsString('public function getComponents(): array', $login);
        // The shell draws this heading, with the login copy below it, above the
        // form: the page names itself instead of opening as two bare inputs.
        $this->assertStringContainsString("protected ?string \$heading = 'Admin';", $login);
        // The description is the one the Page base already carries, so the page
        // restates it in that trait's own type rather than adding a second
        // property the base class would reject.
        $this->assertStringContainsString('protected string|\Closure|null $description', $login);
        $this->assertStringContainsString("= 'Sign in to the Streams admin panel.';", $login);
        // It renders the base page's shell rather than a view of its own.
        $this->assertStringNotContainsString('$view', $login);
        $this->assertStringNotContainsString('livewire.admin.login', $login);
    }

    /**
     * The shell the Page base renders for a BasicPage: the panel's page
     * component with the page's own components centered in it. A component is
     * either a Livewire class name (registered by the provider) or a built
     * component, so the shell renders each half its own way.
     */
    public function test_the_env_admin_recipe_emits_the_basic_page_shell(): void
    {
        $result = (new SurfaceEmitter)->emit($this->root, false, true, true, 'env-admin', ['todos']);

        $view = $this->root.'/resources/views/livewire/app/basic-page.blade.php';

        $this->assertContains($view, $result['files']);
        $this->assertFileExists($view);

        $html = (string) file_get_contents($view);

        $this->assertStringContainsString('<x-ui::page @class([', $html);
        $this->assertStringContainsString('relative flex min-h-screen w-full', $html);
        $this->assertStringContainsString('m-auto flex w-full flex-col items-center', $html);
        $this->assertStringContainsString('@foreach ($this->getComponents() as $component)', $html);
        $this->assertStringContainsString('@if (is_string($component))', $html);
        $this->assertStringContainsString('@livewire($component)', $html);
        $this->assertStringContainsString('{!! $component->render() !!}', $html);
        $this->assertStringContainsString('</x-ui::page>', $html);

        // A page that sets a heading gets it, with its description, above the
        // components: the heading block opens inside the centered column and
        // closes before the loop, so the login reads as a page and not as a
        // bare form.
        $this->assertStringContainsString('@if ($this->getHeading())', $html);
        $this->assertStringContainsString('<h1', $html);
        $this->assertStringContainsString('{{ $this->getHeading() }}', $html);
        $this->assertStringContainsString('{{ $this->getDescription() }}', $html);
        $this->assertLessThan(
            strpos($html, '@foreach ($this->getComponents() as $component)'),
            strpos($html, '<h1'),
            'The heading block is drawn above the component loop.'
        );

        // The link back to the todos page is the Login page's own now: the
        // shared shell only asks the page for one, so it carries no anchor text
        // whatever the recipe.
        $this->assertStringNotContainsString('Back to todos', $html);
        $this->assertStringNotContainsString('todos', $html);
        $this->assertStringContainsString('@if ($link = $this->getBackLink())', $html);
        $this->assertLessThan(
            strpos($html, '@if ($link = $this->getBackLink())'),
            strpos($html, '@endforeach'),
            'the back link is not drawn after the component loop.'
        );

        // The base the shell asks is the one that declares the property.
        $page = (string) file_get_contents($this->root.'/app/Livewire/BasicPage.php');

        $this->assertStringContainsString('protected ?array $backLink = null;', $page);
        $this->assertStringContainsString('public function getBackLink(): ?array', $page);
        $this->assertStringNotContainsString('Back to todos', $page);

        // The reference shell is the page itself: no narrow card of its own,
        // and no second layout around the page component.
        $this->assertStringNotContainsString('max-w-lg', $html);
        $this->assertStringNotContainsString('rounded-xl', $html);
        $this->assertStringNotContainsString('<x-ui::card', $html);
    }

    /**
     * The other half: the recipe that did emit the public todos page puts the
     * link on the Login page that reaches it, and not in the shell every recipe
     * shares. The frontend flag is the only difference from the panel-only case
     * below.
     */
    public function test_the_login_page_carries_the_back_link_for_a_recipe_with_a_frontend(): void
    {
        $result = (new SurfaceEmitter)->emit($this->root, true, true, true, 'env-admin', ['todos']);

        $view = $this->root.'/resources/views/livewire/app/basic-page.blade.php';
        $login = $this->root.'/app/Domains/Admin/Panel/Pages/Login.php';

        $this->assertEmittedPhpParses($result['files']);

        $this->assertContains($login, $result['files']);
        $this->assertFileExists($login);

        $page = (string) file_get_contents($login);

        $this->assertStringContainsString('Back to todos', $page);
        $this->assertStringContainsString(
            "protected ?array \$backLink = ['href' => '/', 'label' => 'Back to todos'];",
            $page
        );

        // The shared shell is the same file either way: it asks the page for a
        // link and so names no page of its own.
        $html = (string) file_get_contents($view);

        $this->assertStringNotContainsString('todos', $html);
        $this->assertStringContainsString('@if ($link = $this->getBackLink())', $html);
    }

    /**
     * A panel-only recipe emitted no public todos page, so its login points
     * nowhere: the class carries no backLink and inherits the null the base
     * declares, which leaves the shared shell drawing no anchor.
     */
    public function test_the_login_page_carries_no_back_link_for_a_panel_only_recipe(): void
    {
        $result = (new SurfaceEmitter)->emit($this->root, false, true, true, 'env-admin', ['todos']);

        $login = $this->root.'/app/Domains/Admin/Panel/Pages/Login.php';

        $this->assertEmittedPhpParses($result['files']);
        $this->assertContains($login, $result['files']);
        $this->assertFileExists($login);

        $page = (string) file_get_contents($login);

        $this->assertStringNotContainsString('Back to todos', $page);
        $this->assertStringNotContainsString('$backLink', $page);

        $html = (string) file_get_contents($this->root.'/resources/views/livewire/app/basic-page.blade.php');

        $this->assertStringNotContainsString('todos', $html);
    }

    /**
     * Both files belong to the env-admin login surface: a panel without the
     * login emits neither.
     */
    public function test_a_panel_without_env_admin_emits_no_basic_page(): void
    {
        $result = (new SurfaceEmitter)->emit($this->root, false, true, true, 'none', ['todos']);

        $this->assertEmittedPhpParses($result['files']);

        $this->assertFileDoesNotExist($this->root.'/app/Livewire/BasicPage.php');
        $this->assertFileDoesNotExist($this->root.'/resources/views/livewire/app/basic-page.blade.php');
        $this->assertStringNotContainsString('BasicPage', (string) file_get_contents($this->root.'/app/Providers/StreamsServiceProvider.php'));
    }

    /**
     * Generated manage pages extend Streams\Ui\Livewire\Pages\PanelPage directly
     * (see ComponentRenderer), so the seeded App\Livewire\PanelPage base was a
     * class nothing in an onboarded app extended or imported.
     */
    public function test_a_panel_recipe_emits_no_app_owned_panel_page_base(): void
    {
        $result = (new SurfaceEmitter)->emit($this->root, true, true, true, 'env-admin', ['todos']);

        $this->assertEmittedPhpParses($result['files']);
        $this->assertNoPanelPageBaseEmitted($this->root, $result);

        // A nested root keeps the second recipe's files out of the first one's
        // list, and tearDown() deletes the whole tree.
        $panelOnly = $this->root.'/panel-only';
        mkdir($panelOnly, 0777, true);

        $result = (new SurfaceEmitter)->emit($panelOnly, false, false, true, 'none', ['todos']);

        $this->assertEmittedPhpParses($result['files']);
        $this->assertNoPanelPageBaseEmitted($panelOnly, $result);
    }

    /**
     * @param  array{files: list<string>, skipped: list<string>}  $result
     */
    protected function assertNoPanelPageBaseEmitted(string $root, array $result): void
    {
        $path = $root.'/app/Livewire/PanelPage.php';

        $this->assertFileDoesNotExist($path);
        $this->assertNotContains($path, $result['files']);
        $this->assertNotContains($path, $result['skipped']);

        // Nothing emitted may point at the class that is no longer seeded.
        foreach ($result['files'] as $file) {
            if (! str_ends_with($file, '.php')) {
                continue;
            }

            $this->assertStringNotContainsString('App\Livewire\PanelPage', (string) file_get_contents($file), $file.' references App\Livewire\PanelPage');
        }
    }

    public function test_a_panel_with_no_resource_node_registers_nothing(): void
    {
        $result = (new SurfaceEmitter)->emit($this->root, false, true, true, 'env-admin', ['todos']);

        $this->assertEmittedPhpParses($result['files']);

        $php = (string) file_get_contents($this->root.'/app/Providers/StreamsServiceProvider.php');

        $this->assertStringNotContainsString('glob(', $php);
        $this->assertStringContainsString('->resources([])', $php);
    }

    /**
     * The panel registration lives in the same provider as the API route
     * entries, so a panel-only recipe (api: false) has to get the file written
     * as well — and written without the API half, because a panel-only app has
     * no streams/api install for `Streams\Api\Support\Facades\API` to resolve.
     * API keys stay with the API surface.
     */
    public function test_a_panel_only_recipe_emits_a_provider_without_the_api_facade(): void
    {
        (new DomainScaffold)->emit('Todos', $this->root, force: true);
        (new ManageUiEmitter)->emit('Todos', $this->root);
        $this->scaffoldLaravelAppFiles();

        $result = (new SurfaceEmitter)->emit($this->root, false, false, true, 'none', ['todos']);

        $provider = $this->root.'/app/Providers/StreamsServiceProvider.php';

        $this->assertContains($provider, $result['files']);
        $this->assertEmittedPhpParses($result['files']);

        $php = (string) file_get_contents($provider);

        $this->assertStringContainsString('\\Streams\\Ui\\Support\\Facades\\UI::panel(', $php);
        $this->assertStringContainsString("->path('admin')", $php);
        $this->assertStringContainsString(
            '\App\Domains\Todos\Panel\Resources\TodosPanelResource::class,',
            $php,
        );
        $this->assertStringNotContainsString('use Streams\Api\Support\Facades\API;', $php);
        $this->assertStringNotContainsString('API::routeEntries()', $php);
        // No env-admin surface, so no standalone Livewire page to register.
        $this->assertStringNotContainsString('use Livewire\Livewire;', $php);
        $this->assertStringNotContainsString('$components', $php);
        $this->assertStringNotContainsString('Livewire::component(', $php);

        $this->assertStringContainsString(
            'App\Providers\StreamsServiceProvider::class,',
            (string) file_get_contents($this->root.'/bootstrap/providers.php'),
        );

        $this->assertStringNotContainsString('STREAMS_API_ENABLED', (string) file_get_contents($this->root.'/.env.example'));
        $this->assertNotContains($this->root.'/.env.example', $result['files']);
    }

    public function test_an_api_only_recipe_emits_the_api_entries_without_the_panel(): void
    {
        $result = (new SurfaceEmitter)->emit($this->root, false, true, false, 'none', ['todos']);

        $this->assertEmittedPhpParses($result['files']);

        $php = (string) file_get_contents($this->root.'/app/Providers/StreamsServiceProvider.php');

        $this->assertStringContainsString('use Streams\Api\Support\Facades\API;', $php);
        $this->assertStringContainsString('API::routeEntries()', $php);
        $this->assertStringNotContainsString('Streams\Ui\Support\Facades\UI', $php);
        $this->assertStringNotContainsString('UI::panel(', $php);
    }

    public function test_a_panel_and_api_recipe_emits_both_blocks_and_the_api_env_keys(): void
    {
        $this->scaffoldLaravelAppFiles();

        $result = (new SurfaceEmitter)->emit($this->root, false, true, true, 'none', ['todos']);

        $this->assertEmittedPhpParses($result['files']);

        $php = (string) file_get_contents($this->root.'/app/Providers/StreamsServiceProvider.php');

        $this->assertStringContainsString('use Streams\Api\Support\Facades\API;', $php);
        $this->assertStringContainsString('API::routeEntries()', $php);
        $this->assertStringContainsString('\\Streams\\Ui\\Support\\Facades\\UI::panel(', $php);

        $this->assertStringContainsString('STREAMS_API_ENABLED', (string) file_get_contents($this->root.'/.env.example'));
        $this->assertContains($this->root.'/.env.example', $result['files']);
    }

    /**
     * The two files ensureProviderListed() and ensureEnv() edit have to exist
     * for that wiring to run, so a recipe that only has the panel still needs
     * them present to prove the env keys were left alone.
     */
    protected function scaffoldLaravelAppFiles(): void
    {
        mkdir($this->root.'/bootstrap', 0777, true);
        file_put_contents($this->root.'/bootstrap/providers.php', <<<'PHP'
<?php

return [
    App\Providers\AppServiceProvider::class,
];
PHP);

        file_put_contents($this->root.'/.env.example', "APP_NAME=Todos\n");
    }

    /**
     * The symptom this guards is a 500 on every panel page, which reads as a
     * backend bug: an import of a name the installed bundle does not export
     * fails the frontend build, and the panel layout @vite()s that build.
     */
    public function test_the_emitted_entry_imports_only_published_exports(): void
    {
        (new SurfaceEmitter)->emit($this->root, true, false, false, 'none', ['todos']);

        $entry = $this->root.'/resources/js/todos.js';

        // file_get_contents() on a missing file warns and returns '', which
        // would leave the import checks below vacuously true.
        $this->assertFileExists($entry);

        $js = (string) file_get_contents($entry);
        $imported = $this->importedNames($js, '@laravel-streams/api-client');

        $this->assertContains('Client', $imported, 'the emitted entry should talk to the API through api-client');
        $this->assertContains('CsrfMiddleware', $imported, 'the emitted entry should get its CSRF token from the client');

        // The middleware owns the token, so the entry reads no meta tag and
        // sets no header of its own.
        $this->assertStringNotContainsString('meta[name="csrf-token"]', $js);
        $this->assertStringNotContainsString('X-CSRF-TOKEN', $js);

        $undeclared = array_values(array_diff($imported, self::PUBLISHED_API_CLIENT_EXPORTS));
        $this->assertSame(
            [],
            $undeclared,
            'resources/js/todos.js imports '.implode(', ', $undeclared)
                .', which the published @laravel-streams/api-client does not export — '
                .'npm install && npm run build aborts and every panel page 500s on a missing Vite manifest.',
        );
    }

    public function test_the_emitted_package_json_pulls_the_client_from_the_npm_registry(): void
    {
        $this->scaffoldNpmApp();

        $result = (new SurfaceEmitter)->emit($this->root, true, false, false, 'none', ['todos']);

        $package = json_decode((string) file_get_contents($this->root.'/package.json'), true);
        $this->assertIsArray($package);

        // `file:../_packages/api-client` is a path inside the Streams monorepo
        // checkout. In an app it installs nothing (npm exits 0 and links a
        // directory that is not there), so the spec has to be a registry range
        // over the published line — and it has to be 3.1 or newer, the line
        // that exports the CsrfMiddleware the emitted entry imports.
        $this->assertSame('^3.1.0', $package['dependencies']['@laravel-streams/api-client'] ?? null);
        $this->assertStringNotContainsString('file:', (string) ($package['dependencies']['@laravel-streams/api-client'] ?? null));
        $this->assertSame('^3.14.0', $package['dependencies']['alpinejs'] ?? null);
        $this->assertStringContainsString(
            "'resources/js/todos.js'",
            (string) file_get_contents($this->root.'/vite.config.js'),
        );
        $this->assertContains($this->root.'/vite.config.js', $result['files']);

        // Nothing the SDK emits may point at the monorepo layout.
        foreach (array_merge($result['files'], [$this->root.'/resources/js/todos.js']) as $path) {
            $emitted = (string) file_get_contents($path);
            $this->assertStringNotContainsString('_packages', $emitted, $path.' points at the Streams monorepo');
            $this->assertStringNotContainsString('file:../', $emitted, $path.' points at the Streams monorepo');
        }
    }

    /**
     * Re-onboarding an app that already lists the entry used to short-circuit
     * before package.json was written, leaving `npm run build` with no
     * api-client to resolve.
     */
    public function test_dependencies_are_declared_even_when_vite_already_lists_the_entry(): void
    {
        $this->scaffoldNpmApp();
        (new SurfaceEmitter)->emit($this->root, true, false, false, 'none', ['todos']);

        // The app owns package.json; simulate one that lost (or never had) the
        // front-end dependencies while vite.config.js kept the entry.
        file_put_contents($this->root.'/package.json', json_encode([
            'private' => true,
            'type' => 'module',
            'devDependencies' => ['vite' => '^6.0.0'],
        ]));

        (new SurfaceEmitter)->emit($this->root, true, false, false, 'none', ['todos']);

        $package = json_decode((string) file_get_contents($this->root.'/package.json'), true);
        $this->assertSame('^3.1.0', $package['dependencies']['@laravel-streams/api-client'] ?? null);
        $this->assertSame('^3.14.0', $package['dependencies']['alpinejs'] ?? null);
    }

    /**
     * package.json is app-owned: re-onboarding declares what is absent and
     * leaves a pin the app chose alone — a monorepo dev linking the client
     * locally would otherwise lose the link on every onboard run.
     */
    public function test_the_app_own_client_pin_survives_a_re_onboard(): void
    {
        $this->scaffoldNpmApp();
        file_put_contents($this->root.'/package.json', json_encode([
            'private' => true,
            'type' => 'module',
            'dependencies' => ['@laravel-streams/api-client' => 'file:../api-client'],
        ]));

        (new SurfaceEmitter)->emit($this->root, true, false, false, 'none', ['todos']);

        $package = json_decode((string) file_get_contents($this->root.'/package.json'), true);
        $this->assertSame('file:../api-client', $package['dependencies']['@laravel-streams/api-client']);
    }

    /**
     * The same rule covers a version pin, including the spec an earlier SDK
     * emitted: only the current constraint is recognised as this class's own,
     * so upgrading an existing app's client is the app's call (and its seeded
     * resources/js/todos.js was never rewritten either).
     */
    public function test_an_existing_client_spec_is_not_rewritten_on_a_re_onboard(): void
    {
        $this->scaffoldNpmApp();
        file_put_contents($this->root.'/package.json', json_encode([
            'private' => true,
            'type' => 'module',
            'dependencies' => ['@laravel-streams/api-client' => '^3.0.0'],
        ]));

        (new SurfaceEmitter)->emit($this->root, true, false, false, 'none', ['todos']);

        $package = json_decode((string) file_get_contents($this->root.'/package.json'), true);
        $this->assertSame('^3.0.0', $package['dependencies']['@laravel-streams/api-client']);
    }

    /**
     * A laravel/laravel-shaped app: ensureVite() only edits files that already
     * exist, so these two have to be present for the frontend wiring to run.
     */
    protected function scaffoldNpmApp(): void
    {
        file_put_contents($this->root.'/vite.config.js', <<<'JS'
import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
        }),
    ],
});
JS);

        file_put_contents($this->root.'/package.json', json_encode([
            'private' => true,
            'type' => 'module',
            'scripts' => ['build' => 'vite build'],
            'devDependencies' => ['vite' => '^6.0.0'],
        ]));

        mkdir($this->root.'/resources/js', 0777, true);
    }

    /**
     * Binding names a JS module's named imports bring in, alias-aware.
     *
     * @return list<string>
     */
    protected function importedNames(string $js, string $module): array
    {
        $pattern = '/import\s+(?:\{\s*(?P<braced>[^}]*)\}|(?P<default>[A-Za-z_$][\w$]*))\s+from\s+["\']'
            .preg_quote($module, '/').'["\']/';

        if (preg_match_all($pattern, $js, $matches) === false) {
            return [];
        }

        $names = [];

        foreach ($matches['braced'] as $braced) {
            foreach (explode(',', $braced) as $binding) {
                $binding = trim((string) preg_replace('/\s+as\s+.*$/s', '', trim($binding)));
                if ($binding !== '' && $binding !== 'default') {
                    $names[] = $binding;
                }
            }
        }

        foreach ($matches['default'] as $binding) {
            if ($binding !== '') {
                $names[] = $binding;
            }
        }

        return $names;
    }

    /**
     * @param  list<string>  $files
     */
    protected function assertEmittedPhpParses(array $files): void
    {
        $parser = (new ParserFactory)->createForHostVersion();
        $php = array_values(array_filter($files, fn (string $file): bool => str_ends_with($file, '.php')));

        $this->assertNotEmpty($php);

        foreach ($php as $file) {
            try {
                $parser->parse((string) file_get_contents($file));
            } catch (Error $error) {
                $this->fail(basename($file).' is not valid PHP: '.$error->getMessage());
            }
        }
    }

    protected function deleteTree(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $path.'/'.$item;
            is_dir($full) ? $this->deleteTree($full) : unlink($full);
        }

        rmdir($path);
    }
}
