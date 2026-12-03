<?php

namespace Streams\Sdk\Tests\Console\Commands;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Streams\Sdk\Console\Onboard\OnboardApplier;
use Streams\Sdk\Console\Onboard\OnboardRecipe;
use Streams\Sdk\Tests\SdkTestCase;

/**
 * streams:onboard --apply has to install the packages the recipe asks for.
 * Until now the require-streams-ui / require-streams-api steps were reported as
 * "Generator not implemented yet", so a fresh app got panel and API files that
 * referenced packages nobody had installed, and the validate hint was printed
 * on top of that.
 *
 * The install itself is faked: a test that ran composer would reach the network
 * and rewrite the host app's vendor directory.
 */
class StreamsOnboardRequireStepsTest extends SdkTestCase
{
    protected string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/streams-sdk-onboard-require-'.uniqid();
        File::ensureDirectoryExists($this->root.'/resources/js');
        $this->composerManifest([]);

        // The applier installs into base_path(); point it at a scratch app so no
        // test touches the testbench skeleton.
        $this->app->setBasePath($this->root);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    public function test_apply_requires_streams_ui_and_streams_api(): void
    {
        Process::fake([
            'composer require streams/ui:1.0.x-dev' => Process::result(output: 'streams/ui installed'),
            'composer require streams/api:1.0.x-dev' => Process::result(output: 'streams/api installed'),
        ]);

        $code = Artisan::call('streams:onboard', [
            '--recipe' => $this->recipeFile(['panels' => 1, 'api' => true, 'frontend' => false]),
            '--apply' => true,
        ]);

        $output = Artisan::output();

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsStreamsUiRequire($output);
        $this->assertStringContainsStreamsApiRequire($output);

        // Criterion 5: the hint comes after the installs, in the same run.
        $this->assertStringContainsString('to re-check stream sources', $output);
        $this->assertLessThan(
            strpos($output, 'to re-check stream sources'),
            strpos($output, 'composer require streams/ui:1.0.x-dev'),
            'the validate hint must be printed after the require steps',
        );

        $results = (new OnboardApplier)->apply($this->recipe(['panels' => 1, 'api' => true]), $this->root, true);
        $this->assertSame('applied', $this->statusOf($results, 'require-streams-ui'));
        $this->assertSame('applied', $this->statusOf($results, 'require-streams-api'));
    }

    public function test_require_steps_are_skipped_when_the_app_already_requires_the_packages(): void
    {
        $this->composerManifest(['streams/ui' => '1.0.x-dev', 'streams/api' => '^1.0']);

        Process::fake();

        $code = Artisan::call('streams:onboard', [
            '--recipe' => $this->recipeFile(['panels' => 1, 'api' => true, 'frontend' => false]),
            '--apply' => true,
        ]);

        $output = Artisan::output();

        $this->assertSame(0, $code, $output);
        Process::assertNothingRan();
        $this->assertStringContainsString('to re-check stream sources', $output);

        $results = (new OnboardApplier)->apply($this->recipe(['panels' => 1, 'api' => true]), $this->root, true);

        $ui = collect($results)->firstWhere('id', 'require-streams-ui');
        $api = collect($results)->firstWhere('id', 'require-streams-api');

        $this->assertNotNull($ui);
        $this->assertNotNull($api);
        $this->assertSame('skipped', $ui['status']);
        $this->assertSame('skipped', $api['status']);
        $this->assertStringContainsString('streams/ui is already required', $ui['note']);
        $this->assertStringContainsString('streams/api is already required', $api['note']);
    }

    public function test_dry_run_prints_the_require_commands_without_running_them(): void
    {
        Process::fake();

        $code = Artisan::call('streams:onboard', [
            '--recipe' => $this->recipeFile(['panels' => 1, 'api' => true, 'frontend' => false]),
            '--apply' => true,
            '--dry-run' => true,
        ]);

        $output = Artisan::output();

        $this->assertSame(0, $code, $output);
        Process::assertNothingRan();
        $this->assertStringContainsStreamsUiRequire($output);
        $this->assertStringContainsStreamsApiRequire($output);
        $this->assertStringContainsString('Re-run without', $output);
        $this->assertStringNotContainsString('to re-check stream sources', $output);
        $this->assertStringNotContainsString('Generator not implemented yet', $output);

        $results = (new OnboardApplier)->apply($this->recipe(['panels' => 1, 'api' => true]), $this->root, true, true);

        $this->assertSame('dry-run', $this->statusOf($results, 'require-streams-ui'));
        $this->assertSame('dry-run', $this->statusOf($results, 'require-streams-api'));
        $this->assertStringContainsString(
            'Would run: composer require streams/ui:1.0.x-dev',
            $this->noteOf($results, 'require-streams-ui'),
        );
        $this->assertStringNotContainsString('Generator not implemented yet', $this->noteOf($results, 'require-streams-api'));
    }

    public function test_a_failing_require_step_fails_the_apply_and_holds_the_validate_hint(): void
    {
        Process::fake([
            'composer require streams/ui:1.0.x-dev' => Process::result(exitCode: 1, errorOutput: 'could not find package streams/ui'),
            'composer require streams/api:1.0.x-dev' => Process::result(),
        ]);

        $code = Artisan::call('streams:onboard', [
            '--recipe' => $this->recipeFile(['panels' => 1, 'api' => true, 'frontend' => false]),
            '--apply' => true,
        ]);

        $output = Artisan::output();

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('Apply finished with failures', $output);
        $this->assertStringNotContainsString('to re-check stream sources', $output);

        Process::fake([
            'composer require streams/ui:1.0.x-dev' => Process::result(),
            'composer require streams/api:1.0.x-dev' => Process::result(exitCode: 1, errorOutput: 'could not find package streams/api'),
        ]);

        $results = (new OnboardApplier)->apply($this->recipe(['panels' => 1, 'api' => true]), $this->root, true);

        $this->assertSame('applied', $this->statusOf($results, 'require-streams-ui'));
        $this->assertSame('failed', $this->statusOf($results, 'require-streams-api'));
        $this->assertStringContainsString('could not find package streams/api', $this->noteOf($results, 'require-streams-api'));
    }

    protected function assertStringContainsStreamsUiRequire(string $output): void
    {
        $this->assertStringContainsString('$ composer require streams/ui:1.0.x-dev', $output);
    }

    protected function assertStringContainsStreamsApiRequire(string $output): void
    {
        $this->assertStringContainsString('$ composer require streams/api:1.0.x-dev', $output);
    }

    /**
     * @param  array<string, string>  $require
     */
    protected function composerManifest(array $require): void
    {
        file_put_contents($this->root.'/composer.json', json_encode([
            'name' => 'acme/app',
            'require' => $require,
        ], JSON_PRETTY_PRINT));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function recipe(array $overrides): OnboardRecipe
    {
        return OnboardRecipe::fromArray(array_merge([
            'version' => OnboardRecipe::VERSION,
            'surface' => 'laravel',
            'frontend' => false,
            'panels' => 0,
            'multi_tenancy' => false,
            'api' => false,
            'discover_streams_api' => false,
            'streams_api_base_url' => null,
            'sample_domain' => null,
            'created_at' => '2026-01-01T00:00:00+00:00',
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function recipeFile(array $overrides): string
    {
        $path = $this->root.'/recipe.json';

        file_put_contents($path, json_encode($this->recipe($overrides)->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $path;
    }

    /**
     * @param  list<array<string, mixed>>  $results
     */
    protected function statusOf(array $results, string $id, ?string $fallback = null): ?string
    {
        $step = collect($results)->firstWhere('id', $id);

        return $step === null ? $fallback : (string) $step['status'];
    }

    /**
     * @param  list<array<string, mixed>>  $results
     */
    protected function noteOf(array $results, string $id): string
    {
        $step = collect($results)->firstWhere('id', $id);

        return $step === null ? '' : (string) $step['note'];
    }
}
