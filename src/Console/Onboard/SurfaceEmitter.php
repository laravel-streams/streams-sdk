<?php

namespace Streams\Sdk\Console\Onboard;

use Illuminate\Support\Str;
use Streams\Sdk\Console\Make\ComponentRenderer;
use Streams\Sdk\Console\Make\Paths;
use Streams\Sdk\Support\AppTree;

/**
 * Emits the app provider (API route entries and panel registration), the
 * public Blade/Alpine page, and optional env-admin login. Seeded files are
 * skipped unless $force.
 */
final class SurfaceEmitter
{
    /**
     * npm dependencies the emitted front-end entry imports, and the spec this
     * SDK emits for each of them. Anything already in package.json is the
     * app's own choice and survives a re-onboard.
     */
    private const DEPENDENCIES = [
        '@laravel-streams/api-client' => '^3.1.0',
        'alpinejs' => '^3.14.0',
    ];

    /**
     * Set by emit() from --dry-run. Every write in this class goes through
     * put(), so one flag keeps the emit read-only: paths are still listed in
     * `files`, but nothing is created or edited on disk.
     */
    protected bool $dryRun = false;

    /**
     * @param  list<string>  $streams
     * @return array{files: list<string>, skipped: list<string>}
     */
    public function emit(string $base, bool $frontend, bool $api, bool $panel, string $auth, array $streams, bool $force = false, bool $dryRun = false): array
    {
        $base = rtrim($base, '/');
        $files = [];
        $skipped = [];
        $this->dryRun = $dryRun;

        // The login page is a standalone Livewire component: no panel resource
        // declares it in getPages(), so the provider registers it itself.
        $standalonePages = $panel && $auth === 'env-admin'
            ? ['\App\Domains\Admin\Panel\Pages\Login::class']
            : [];

        // The provider registers the panel as well as the API routes, so a
        // panel-only recipe needs it too; only the API keys belong to $api.
        if ($panel || $api) {
            $this->write($base.'/app/Providers/StreamsServiceProvider.php', $this->provider($base, $panel, $api, $auth, $standalonePages), $force, $files, $skipped);
            $this->ensureProviderListed($base, $force, $files, $skipped);
        }

        if ($api) {
            $allow = $streams === [] ? 'todos,categories,tags' : implode(',', $streams);
            $this->ensureEnv($base, $allow, $auth, $files, $skipped);
        }

        if ($frontend) {
            $this->write($base.'/app/Http/Controllers/TodosPageController.php', $this->controller(), $force, $files, $skipped);
            // App-owned after first emit: never overwrite these, even with --force.
            $this->writeOnce($base.'/resources/views/todos.blade.php', $this->blade(), $files, $skipped);
            $this->writeOnce($base.'/resources/js/todos.js', $this->alpine(), $files, $skipped);
            $this->pointHomeRoute($base, $files, $skipped);
            $this->ensureVite($base, $files, $skipped);
        }

        // No app-side panel page base is seeded: generated pages extend
        // Streams\Ui\Livewire\Pages\PanelPage directly, so an App\Livewire\PanelPage
        // stub was dead code in every onboarded app.

        if ($panel && $auth === 'env-admin') {
            $this->write($base.'/app/Livewire/BasicPage.php', $this->basicPage(), $force, $files, $skipped);
            $this->write($base.'/resources/views/livewire/app/basic-page.blade.php', $this->basicPageView(), $force, $files, $skipped);
            $this->write($base.'/app/Domains/Admin/Panel/Forms/LoginForm.php', $this->loginForm(), $force, $files, $skipped);
            $this->write($base.'/app/Domains/Admin/Panel/Pages/Login.php', $this->loginPage($frontend), $force, $files, $skipped);
            $this->write($base.'/app/Http/Middleware/EnsureEnvAdmin.php', $this->middleware(), $force, $files, $skipped);
            $this->ensureAdminRoutes($base, $files, $skipped);
            $this->seedEnvState($base, $files, $skipped);
        }

        return ['files' => $files, 'skipped' => $skipped];
    }

    /**
     * @param  list<string>  $files
     * @param  list<string>  $skipped
     */
    protected function write(string $path, string $contents, bool $force, array &$files, array &$skipped): void
    {
        if (is_file($path) && ! $force) {
            $skipped[] = $path;

            return;
        }

        $this->put($path, $contents, $files);
    }

    /**
     * Seed a file only when it does not exist yet (ignores --force).
     *
     * @param  list<string>  $files
     * @param  list<string>  $skipped
     */
    protected function writeOnce(string $path, string $contents, array &$files, array &$skipped): void
    {
        if (is_file($path)) {
            $skipped[] = $path;

            return;
        }

        $this->put($path, $contents, $files);
    }

    /**
     * The one place this class touches the filesystem: creates the parent
     * directory, writes the file, and lists the path. Under --dry-run it only
     * lists the path, which is what makes the plan readable without an install.
     *
     * @param  list<string>  $files
     */
    protected function put(string $path, string $contents, array &$files): void
    {
        if ($this->dryRun) {
            $files[] = $path;

            return;
        }

        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        file_put_contents($path, $contents);
        $files[] = $path;
    }

    protected function panelMiddleware(string $auth): string
    {
        if ($auth === 'env-admin') {
            return "'web', \\App\\Http\\Middleware\\EnsureEnvAdmin::class";
        }

        return "'web'";
    }

    /**
     * @param  list<string>  $standalonePages  Leading-backslash qualified standalone
     *                                         Livewire page classes to register as
     *                                         components (the env-admin login).
     */
    protected function provider(string $base, bool $panel, bool $api, string $auth, array $standalonePages = []): string
    {
        // ADR 0019 rule 5: a page is routed only through its resource's
        // getPages(), so the panel registers resources. Sweeping the Pages
        // directory with glob() registered classes the router never routes,
        // which is why onboarded panel pages 404 (and P6 forbids glob).
        $resources = $this->panelResources($base);
        $resources = $resources === [] ? '[]' : "[\n".implode('', array_map(
            fn (string $class): string => "                    {$class}::class,\n",
            $resources,
        ))."                ]";

        $panelCode = $panel ? <<<PHP
        if (class_exists(\\Streams\\Ui\\Support\\Facades\\UI::class)) {
            \\Streams\\Ui\\Support\\Facades\\UI::panel(
                \\Streams\\Ui\\Builders\\Panels\\Panel::make('admin')->default()->path('admin')->middleware([{$this->panelMiddleware($auth)}])->resources({$resources})
            );
        }
PHP
        : '';

        // The facade only exists once streams/api is installed, so an API import
        // in a panel-only provider is a class the app cannot resolve.
        $apiCode = $api ? <<<'PHP'
        if (config('streams.api.enabled')) {
            API::routeEntries();
        }
PHP
        : '';

        $apiImport = $api ? "use Streams\\Api\\Support\\Facades\\API;\n" : '';

        // A standalone page (the env-admin login) has no resource to route it, so
        // the provider registers it as a Livewire component. Nothing else emits a
        // standalone page, so a panel-only provider keeps neither the import nor
        // the $components array.
        $livewire = $panel && $auth === 'env-admin' && $standalonePages !== [];
        $livewireImport = $livewire ? "use Livewire\\Livewire;\n" : '';
        $componentsProperty = '';
        $componentsLoop = '';

        if ($livewire) {
            $entries = implode('', array_map(
                fn (string $class): string => "        {$class},\n",
                $standalonePages,
            ));

            $componentsProperty = "    // Standalone Livewire pages: no panel resource routes them, so\n"
                ."    // this provider registers them as components.\n"
                ."    protected array \$components = [\n{$entries}    ];\n\n";

            $componentsLoop = "        foreach (\$this->components as \$component) {\n"
                ."            Livewire::component(\$component);\n"
                .'        }';
        }

        $authNote = $auth === 'env-admin' ? '        // Panel login is the env-admin middleware on /admin.' : '';

        $boot = implode("\n", array_values(array_filter(
            [$apiCode, $panelCode, $authNote, $componentsLoop],
            fn (string $code): bool => $code !== '',
        )));

        return <<<PHP
<?php

namespace App\\Providers;

use Illuminate\\Support\\ServiceProvider;
{$livewireImport}{$apiImport}
class StreamsServiceProvider extends ServiceProvider
{
{$componentsProperty}    public function boot(): void
    {
{$boot}
    }
}

PHP;
    }

    /**
     * Panel resource classes declared in the app tree, leading-backslash
     * qualified and sorted, for Panel::resources().
     *
     * @return list<string>
     */
    protected function panelResources(string $base): array
    {
        $root = $base.'/streams.json';

        if (! is_file($root)) {
            return [];
        }

        $tree = AppTree::load($root);
        $renderer = new ComponentRenderer(Paths::fromConfig());
        $resources = [];

        foreach ($tree->types() as $path => $type) {
            if ($type === 'panel' && $path !== '') {
                $resources[] = '\\'.$renderer->qualified($tree, $path, 'panel');
            }
        }

        sort($resources);

        return array_values(array_unique($resources));
    }

    /**
     * @param  list<string>  $files
     * @param  list<string>  $skipped
     */
    protected function ensureProviderListed(string $base, bool $force, array &$files, array &$skipped): void
    {
        $path = $base.'/bootstrap/providers.php';
        if (! is_file($path)) {
            return;
        }

        $contents = (string) file_get_contents($path);
        if (str_contains($contents, 'StreamsServiceProvider')) {
            $skipped[] = $path;

            return;
        }

        if (str_contains($contents, 'AppServiceProvider::class,')) {
            $contents = str_replace(
                'AppServiceProvider::class,',
                "AppServiceProvider::class,\n    App\\Providers\\StreamsServiceProvider::class,",
                $contents
            );
        } else {
            $contents = str_replace(
                "return [\n",
                "return [\n    App\\Providers\\StreamsServiceProvider::class,\n",
                $contents
            );
        }
        $this->put($path, $contents, $files);
    }

    /**
     * @param  list<string>  $files
     * @param  list<string>  $skipped
     */
    protected function ensureEnv(string $base, string $allow, string $auth, array &$files, array &$skipped): void
    {
        $path = $base.'/.env.example';
        if (! is_file($path)) {
            return;
        }

        $contents = (string) file_get_contents($path);
        $extra = "\nSTREAMS_API_ENABLED=true\nSTREAMS_API_MIDDLEWARE=web\nSTREAMS_API_STREAMS={$allow}\n";
        if ($auth === 'env-admin') {
            $extra .= "ADMIN_EMAIL=admin@todos.test\nADMIN_PASSWORD=\n";
        }

        if (! str_contains($contents, 'STREAMS_API_ENABLED')) {
            $this->put($path, rtrim($contents).$extra, $files);
        } else {
            $skipped[] = $path;
        }

        $env = $base.'/.env';
        if (is_file($env) && ! str_contains((string) file_get_contents($env), 'STREAMS_API_ENABLED')) {
            $this->put($env, rtrim((string) file_get_contents($env)).$extra, $files);
        }
    }

    protected function controller(): string
    {
        return <<<'PHP'
<?php

namespace App\Http\Controllers;

class TodosPageController extends Controller
{
    public function __invoke()
    {
        return view('todos');
    }
}

PHP;
    }

    protected function blade(): string
    {
        return <<<'HTML'
{{-- Public todos page is app-owned after first onboard emit. Customize this file in your application. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Todos</title>
    @vite(['resources/css/app.css', 'resources/js/todos.js'])
</head>
<body class="min-h-screen bg-slate-50 font-sans text-slate-900 antialiased">
    <div class="mx-auto max-w-lg px-4 py-14" x-data="todosPage" x-init="load()">
        <h1 class="text-2xl font-semibold text-slate-900">Todos</h1>
        <p class="mt-2 text-sm text-slate-600">Replace resources/views/todos.blade.php with your public UI.</p>
    </div>
</body>
</html>
HTML;
    }

    /**
     * The public Alpine entry. The api-client's `CsrfMiddleware` carries the
     * CSRF token, so the entry sets no header of its own.
     */
    protected function alpine(): string
    {
        return <<<'JS'
// Public todos Alpine entry is app-owned after first onboard emit. Customize resources/js/todos.js.
import Alpine from 'alpinejs';
import { Client, CsrfMiddleware } from '@laravel-streams/api-client';

const client = new Client({
    baseURL: '/api/',
    middleware: [new CsrfMiddleware()],
});

Alpine.data('todosPage', () => ({
    todos: [],
    async load() {
        const response = await client.entries.get('todos');
        const payload = response?.data ?? response;
        this.todos = Array.isArray(payload?.data) ? payload.data : [];
    },
}));

window.Alpine = Alpine;
Alpine.start();

JS;
    }

    /**
     * Register the emitted entry with Vite and declare the front-end packages
     * it imports.
     *
     * The two writes are independent on purpose. The dependency block used to
     * sit behind the "vite.config.js already lists the entry" early return, so
     * any app that had been onboarded once never got its package.json
     * populated and `npm run build` failed to resolve the client at all.
     *
     * @param  list<string>  $files
     * @param  list<string>  $skipped
     */
    protected function ensureVite(string $base, array &$files, array &$skipped): void
    {
        $this->ensureViteInput($base, $files, $skipped);
        $this->ensureFrontendDependencies($base, $files, $skipped);
    }

    /**
     * @param  list<string>  $files
     * @param  list<string>  $skipped
     */
    protected function ensureViteInput(string $base, array &$files, array &$skipped): void
    {
        $path = $base.'/vite.config.js';
        if (! is_file($path)) {
            return;
        }

        $contents = (string) file_get_contents($path);
        if (str_contains($contents, 'resources/js/todos.js')) {
            $skipped[] = $path;

            return;
        }

        $contents = str_replace(
            "input: ['resources/css/app.css', 'resources/js/app.js'],",
            "input: ['resources/css/app.css', 'resources/js/app.js', 'resources/js/todos.js'],",
            $contents
        );
        $this->put($path, $contents, $files);
    }

    /**
     * Registry specs only: the client is a published package and a `file:` path
     * is resolved against the *app*, so a path inside the Streams monorepo
     * checkout silently installs nothing in a normal app (npm exits 0, links a
     * directory that does not exist) and the build cannot resolve the client.
     * ^3.1.0 is the line the emitted entry imports from — `CsrfMiddleware` is
     * exported there, so the spec has to reach it.
     *
     * package.json is written only where the dependency is absent. Any spec the
     * app already has is its own decision (a local `link:` while working on the
     * client, a held-back version) and survives untouched, so re-onboarding
     * does not police package.json.
     *
     * @param  list<string>  $files
     * @param  list<string>  $skipped
     */
    protected function ensureFrontendDependencies(string $base, array &$files, array &$skipped): void
    {
        $package = $base.'/package.json';
        if (! is_file($package)) {
            return;
        }

        $json = json_decode((string) file_get_contents($package), true);
        if (! is_array($json)) {
            return;
        }

        $changed = false;
        foreach (self::DEPENDENCIES as $name => $constraint) {
            $current = $json['dependencies'][$name] ?? null;

            // Absent (a fresh app) or the spec this class emits; the app's own
            // pin is left alone.
            $writable = $current === null || $current === $constraint;

            if (! $writable) {
                continue;
            }

            if ($current !== $constraint) {
                $json['dependencies'][$name] = $constraint;
                $changed = true;
            }
        }

        if (! $changed) {
            $skipped[] = $package;

            return;
        }

        $this->put($package, json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n", $files);
    }

    protected function pointHomeRoute(string $base, array &$files, array &$skipped): void
    {
        $path = $base.'/routes/web.php';
        if (! is_file($path)) {
            return;
        }

        $contents = (string) file_get_contents($path);
        if (str_contains($contents, 'TodosPageController')) {
            $skipped[] = $path;

            return;
        }

        $contents = str_replace(
            "Route::get('/', function () {\n    return view('welcome');\n});",
            "Route::get('/', \\App\\Http\\Controllers\\TodosPageController::class);",
            $contents
        );
        $this->put($path, $contents, $files);
    }

    /**
     * The app-side base for non-panel pages, matching the reference layout: the
     * streams/ui Page base owns the render and the layout, and HasComponents
     * owns the component list a page renders.
     */
    protected function basicPage(): string
    {
        return <<<'PHP'
<?php

namespace App\Livewire;

use Streams\Ui\Builders\Concerns as Common;
use Streams\Ui\Livewire\Pages\Page;

/**
 * Lightweight Livewire host for non-panel pages (e.g. login) without table/action chrome.
 */
abstract class BasicPage extends Page
{
    use Common\HasComponents;

    public ?array $data = [];

    protected static string $view = 'livewire.app.basic-page';

    /**
     * Heading drawn above the page's components inside the centered column.
     * Every page but the login leaves it null, and the shell then renders the
     * way it did before. The description below it is the one the Page base
     * already carries.
     */
    protected ?string $heading = null;

    /**
     * Optional link drawn under the page's components. A page sets it when it
     * has somewhere back to: the login points at the public todos page the
     * frontend half of the recipe emitted. Pages that leave it null render no
     * anchor, so the shared shell stays the same file for every recipe.
     */
    protected ?array $backLink = null;

    /**
     * Pages override this to render their forms, tables and actions.
     */
    public function getComponents(): array
    {
        return [];
    }

    public function getHeading(): ?string
    {
        return $this->heading;
    }

    public function getBackLink(): ?array
    {
        return $this->backLink;
    }
}

PHP;
    }

    /**
     * The Blade the Page base renders for a BasicPage: the panel's own page
     * shell with the components centered in it, and no background mesh (that is
     * the app's own decoration in the reference app, not part of the shell).
     * A page's components are either Livewire class names or built components,
     * so the shell renders each half its own way.
     *
     * The same file is emitted for every recipe. A page that has a way back
     * sets the `backLink` the base class exposes, and the shell draws it under
     * the components only when the page did; the login does that for the todos
     * page the frontend half of the recipe emitted, and a panel-only recipe has
     * no page that sets one.
     */
    protected function basicPageView(): string
    {
        return <<<'HTML'
<x-ui::page @class(['relative flex min-h-screen w-full overflow-hidden'])>
    <div class="relative z-10 flex min-h-screen w-full flex-col p-8">
        <div class="m-auto flex w-full flex-col items-center">
            @if ($this->getHeading())
                <h1 class="text-2xl font-semibold text-slate-900 dark:text-white">{{ $this->getHeading() }}</h1>
                @if ($this->getDescription())
                    <p class="mt-2 text-sm text-slate-600 dark:text-slate-400">{{ $this->getDescription() }}</p>
                @endif
            @endif
            @foreach ($this->getComponents() as $component)
                @if (is_string($component))
                    @livewire($component)
                @else
                    {!! $component->render() !!}
                @endif
            @endforeach
            @if ($link = $this->getBackLink())
                <a href="{{ $link['href'] }}" class="mt-6 text-sm text-slate-600 underline dark:text-slate-400">{{ $link['label'] }}</a>
            @endif
        </div>
    </div>
</x-ui::page>
HTML;
    }

    protected function loginForm(): string
    {
        return <<<'PHP'
<?php

namespace App\Domains\Admin\Panel\Forms;

use Streams\Ui\Builders\Forms\Form;
use Illuminate\Support\Facades\Hash;
use Streams\Ui\Builders\Actions\Action;
use Streams\Ui\Builders\Inputs\TextInput;

class LoginForm extends Form
{
    protected function setUp(): void
    {
        $name = $this->getName();

        $this
            ->components([
                TextInput::make('email')
                    ->label('Email')
                    ->email()
                    ->required()
                    ->autofocus(),
                TextInput::make('password')
                    ->label('Password')
                    ->password()
                    ->required(),
                Action::make('submit')
                    ->label('Sign in')
                    ->tag('button')
                    ->loadingIndicator()
                    ->mergeHtmlAttributes([
                        'type' => 'submit',
                        'class' => 'w-full rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white shadow-sm transition hover:bg-slate-800 focus:outline-none focus:ring-2 focus:ring-slate-400 focus:ring-offset-2 sm:w-auto',
                    ]),
            ])
            ->mergeHtmlAttributes([
                'class' => 'mt-6 flex flex-col gap-4',
                'wire:submit.prevent' => "handleForm('{$name}', 'attempt')",
            ]);
    }

    /**
     * @return array{email: string, password: string}
     */
    public static function defaultState(): array
    {
        return [
            'email' => '',
            'password' => '',
        ];
    }

    /**
     * Authenticate the operator. Subclasses override this method to swap guards
     * without redefining email/password fields or submit wiring.
     */
    public function attempt(array $payload = []): mixed
    {
        $livewire = $this->getLivewire();
        $validData = $this->getRawState();

        // A streams/ui input renders its own error only for the Livewire
        // error-bag key equal to the input's full state path, and the form
        // prefixes each component's path with its own. A bare 'email' key
        // therefore renders nothing on the emitted page.
        $fieldPath = $this->getStatePath().'.email';

        $livewire->resetErrorBag($fieldPath);

        $state = static::envState();
        $email = $state['ADMIN_EMAIL'] ?? '';
        $password = $state['ADMIN_PASSWORD'] ?? '';

        if (
            $email === ''
            || $password === ''
            || ! hash_equals($email, (string) ($validData['email'] ?? ''))
            || ! Hash::check((string) ($validData['password'] ?? ''), $password)
        ) {
            $livewire->addError($fieldPath, 'Those credentials do not match.');

            return null;
        }

        session(['env_admin' => true]);

        $livewire->redirect('/admin');

        return null;
    }

    /**
     * @return array<string, string>
     */
    protected static function envState(): array
    {
        $path = base_path('.env.state');
        if (! is_file($path)) {
            return [];
        }

        $values = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if ($line === '' || str_starts_with(trim($line), '#') || ! str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $values[trim($key)] = trim($value);
        }

        return $values;
    }
}

PHP;
    }

    /**
     * The login is the page that has a way back, and only when the recipe
     * emitted the public todos page for the frontend half: with a panel-only
     * recipe `/` is the framework's welcome page, so the class carries no
     * backLink at all and inherits the null the shared base declares.
     */
    protected function loginPage(bool $frontend): string
    {
        $backLink = $frontend
            ? "    protected ?array \$backLink = ['href' => '/', 'label' => 'Back to todos'];\n\n"
            : '';

        return <<<'PHP'
<?php

namespace App\Domains\Admin\Panel\Pages;

use App\Livewire\BasicPage;
use App\Domains\Admin\Panel\Forms\LoginForm;

class Login extends BasicPage
{
    protected ?string $heading = 'Admin';

    protected string|\Closure|null $description = 'Sign in to the Streams admin panel.';

PHP
            .$backLink
            . <<<'PHP'
    public function boot(): void
    {
        LoginForm::register($this);
    }

    public function mount(): void
    {
        $this->getForm('login-form')->fill(LoginForm::defaultState());
    }

    public function getComponents(): array
    {
        return [
            $this->getForm('login-form'),
        ];
    }
}

PHP;
    }

    protected function middleware(): string
    {
        return <<<'PHP'
<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class EnsureEnvAdmin
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->is('admin/login') || $request->is('admin/login/*')) {
            return $next($request);
        }

        if (! $request->session()->get('env_admin')) {
            return redirect('/admin/login');
        }

        return $next($request);
    }
}

PHP;
    }

    /**
     * @param  list<string>  $files
     * @param  list<string>  $skipped
     */
    protected function ensureAdminRoutes(string $base, array &$files, array &$skipped): void
    {
        $path = $base.'/routes/web.php';

        // pointHomeRoute() guards this file and this one did not, so an app
        // without routes/web.php - a Laravel 11+ slim skeleton, a package test
        // app, or an API-only install - fataled the whole apply step instead of
        // reporting the route wiring as skipped.
        if (! is_file($path)) {
            $skipped[] = $path;

            return;
        }

        $contents = (string) file_get_contents($path);
        if (str_contains($contents, 'Domains\\Admin\\Panel\\Pages\\Login')) {
            $skipped[] = $path;

            return;
        }

        $contents .= <<<'PHP'

Route::get('/admin/login', \App\Domains\Admin\Panel\Pages\Login::class);

PHP;
        $this->put($path, $contents, $files);
    }

    /**
     * @param  list<string>  $files
     * @param  list<string>  $skipped
     */
    protected function seedEnvState(string $base, array &$files, array &$skipped): void
    {
        $path = $base.'/.env.state';
        if (is_file($path)) {
            $skipped[] = $path;

            return;
        }

        $hash = password_hash('Password123123', PASSWORD_BCRYPT);
        $this->put($path, "ADMIN_EMAIL=admin@todos.test\nADMIN_PASSWORD={$hash}\n", $files);
    }
}
