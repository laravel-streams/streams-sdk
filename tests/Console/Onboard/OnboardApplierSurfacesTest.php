<?php

namespace Streams\Sdk\Tests\Console\Onboard;

use Illuminate\Support\Facades\Config;
use Streams\Sdk\Console\Onboard\OnboardApplier;
use Streams\Sdk\Console\Onboard\OnboardRecipe;
use Streams\Sdk\Console\Onboard\SurfaceEmitter;
use Streams\Sdk\Tests\Concerns\AssertsGeneratedPhpParses;
use Streams\Sdk\Tests\SdkTestCase;

/**
 * Parses the onboarding output the way `streams:onboard` actually writes it.
 *
 * SurfaceEmitterTest calls SurfaceEmitter::emit() directly. The production path
 * is OnboardApplier::apply() - the domain scaffold, the manage UI tree, and the
 * surfaces all run and their files land in one tree - and nothing parsed what
 * that path wrote: the applier cases in DomainScaffoldTest ask only about step
 * status and file presence, and both pass api:false, so the provider was never
 * even written there. A reverted escape in the provider template therefore went
 * red in two unit tests and green everywhere else.
 */
class OnboardApplierSurfacesTest extends SdkTestCase
{
    use AssertsGeneratedPhpParses;

    protected string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/streams-sdk-applier-surfaces-'.uniqid();
        mkdir($this->root, 0777, true);

        Config::set('streams.core.default_source', 'filebase');
        Config::set('streams.core.sources.filebase.formats', [
            'json' => \Filebase\Format\Json::class,
        ]);
    }

    protected function tearDown(): void
    {
        $this->deleteTree($this->root);

        parent::tearDown();
    }

    public function test_applying_a_panel_recipe_writes_php_that_parses(): void
    {
        $results = $this->apply(['frontend' => true, 'panels' => 1, 'api' => true]);

        $provider = $this->root.'/app/Providers/StreamsServiceProvider.php';

        $this->assertFileExists($provider);
        $this->assertEmittedPhpParses($this->writtenFiles($results));

        // The reference the escaped-nowdoc regression broke: a real class
        // constant, not the literal string "\\App\\Domains\\...".
        $this->assertStringContainsString(
            'if ($class === \App\Domains\Admin\Panel\Pages\Login::class) {',
            (string) file_get_contents($provider),
        );
        // The applier's panel gets the env-admin guard it claims in its note.
        $this->assertStringContainsString(
            "->middleware(['web', \App\Http\Middleware\EnsureEnvAdmin::class])",
            (string) file_get_contents($provider),
        );
    }

    public function test_applying_an_api_recipe_without_panels_writes_a_provider_that_parses(): void
    {
        $results = $this->apply(['frontend' => false, 'panels' => 0, 'api' => true]);

        $provider = $this->root.'/app/Providers/StreamsServiceProvider.php';

        $this->assertFileExists($provider);
        $this->assertEmittedPhpParses($this->writtenFiles($results));

        $this->assertStringNotContainsString('UI::panel(', (string) file_get_contents($provider));
    }

    /**
     * The auth argument OnboardApplier::apply() hands SurfaceEmitter is the
     * literal 'env-admin' (OnboardApplier.php:120), so 'none' is not reachable
     * through the applier and a recipe cannot ask for it. This is the closest a
     * test gets: emit the 'none' branch over the tree the applier really wrote,
     * so the unauthenticated template is parsed against an onboarded app rather
     * than an empty temp directory.
     */
    public function test_panel_without_auth_writes_a_provider_that_parses_over_the_applied_tree(): void
    {
        $this->apply(['frontend' => true, 'panels' => 1, 'api' => true]);

        $emitted = (new SurfaceEmitter)->emit($this->root, true, true, true, 'none', ['todos'], true);

        $this->assertEmittedPhpParses($emitted['files']);

        $provider = $this->root.'/app/Providers/StreamsServiceProvider.php';
        $this->assertContains($provider, $emitted['files']);
        $this->assertStringContainsString("->middleware(['web'])", (string) file_get_contents($provider));
    }

    public function test_a_forced_reapply_over_an_onboarded_tree_still_writes_php_that_parses(): void
    {
        $recipe = $this->recipe(['frontend' => true, 'panels' => 1, 'api' => true]);

        (new OnboardApplier)->apply($recipe, $this->root, true);
        $results = (new OnboardApplier)->apply($recipe, $this->root, true);

        $this->assertFileExists($this->root.'/app/Providers/StreamsServiceProvider.php');
        $this->assertEmittedPhpParses($this->writtenFiles($results));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function recipe(array $overrides): OnboardRecipe
    {
        return OnboardRecipe::fromArray(array_merge([
            'surface' => 'laravel',
            'frontend' => false,
            'panels' => 0,
            'multi_tenancy' => false,
            'api' => false,
            'discover_streams_api' => false,
            'streams_api_base_url' => null,
            'sample_domain' => 'Todos',
            'created_at' => '2026-01-01T00:00:00+00:00',
        ], $overrides));
    }

    /**
     * Apply the recipe to the tree, then return the results.
     *
     * The tree starts as a Laravel app would: bootstrap/providers.php, .env.example
     * and routes/web.php already exist, so the in-place edits SurfaceEmitter makes
     * to them (listing the provider, pointing the home route) run and get parsed
     * too, instead of bailing on a missing file.
     *
     * @param  array<string, mixed>  $overrides
     * @return list<array<string, mixed>>
     */
    protected function apply(array $overrides): array
    {
        $this->seedAppFiles();

        $results = (new OnboardApplier)->apply($this->recipe($overrides), $this->root, true);

        $surfaces = collect($results)->firstWhere('id', 'surfaces');

        $this->assertNotNull($surfaces, 'surfaces step missing from '.json_encode(array_column($results, 'id')));
        $this->assertSame('applied', $surfaces['status'], $surfaces['note'] ?? '');

        return $results;
    }

    protected function seedAppFiles(): void
    {
        $files = [
            'bootstrap/providers.php' => "<?php\n\nreturn [\n    App\Providers\AppServiceProvider::class,\n];\n",
            'routes/web.php' => "<?php\n\nRoute::get('/', function () {\n    return view('welcome');\n});\n",
            '.env.example' => "APP_NAME=Laravel\n",
            'vite.config.js' => "export default {\n    build: {\n        input: ['resources/css/app.css', 'resources/js/app.js'],\n    },\n}\n",
        ];

        foreach ($files as $path => $contents) {
            if (! is_dir(dirname($this->root.'/'.$path))) {
                mkdir(dirname($this->root.'/'.$path), 0777, true);
            }

            file_put_contents($this->root.'/'.$path, $contents);
        }
    }

    /**
     * Every file path the run reported, across domain, manage UI and surface steps.
     *
     * Steps report paths inconsistently: DomainScaffold and SurfaceEmitter return
     * absolute paths, BuildStage's plan (the manage UI php_files) returns paths
     * relative to the app root. Both resolve under $root, so normalize before
     * parsing - silently skipping the relative half would drop the manage chain
     * (pages, tables, actions) from the check.
     *
     * @param  list<array<string, mixed>>  $results
     * @return list<string>
     */
    protected function writtenFiles(array $results): array
    {
        $files = [];

        foreach ($results as $result) {
            $detail = (array) ($result['detail'] ?? []);

            foreach (['files', 'tree_files', 'php_files'] as $key) {
                foreach ((array) ($detail[$key] ?? []) as $file) {
                    if (is_string($file)) {
                        $files[] = str_starts_with($file, '/') ? $file : $this->root.'/'.$file;
                    }
                }
            }
        }

        $this->assertNotEmpty($files, 'no file reported by '.json_encode(array_column($results, 'id')));

        return array_values(array_unique($files));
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
