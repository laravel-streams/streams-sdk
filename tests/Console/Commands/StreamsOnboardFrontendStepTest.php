<?php

namespace Streams\Sdk\Tests\Console\Commands;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Streams\Sdk\Console\Onboard\OnboardRecipe;
use Streams\Sdk\Tests\SdkTestCase;

/**
 * Onboard emits a Vite entry it cannot build, and an app that never runs the
 * build serves HTTP 500 on every panel page (the layout @vite()s it, so a
 * missing public/build/manifest.json throws ViteManifestNotFound). That is
 * recorded as a 2026-11-29 triage mistake — a missing frontend build read as a
 * backend bug — so the apply summary has to name the step out loud.
 */
class StreamsOnboardFrontendStepTest extends SdkTestCase
{
    protected string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/streams-sdk-onboard-'.uniqid();
        File::ensureDirectoryExists($this->root.'/resources/js');

        // streams:onboard applies to base_path(); point it at a scratch app so
        // the run exercises the real command without writing into the
        // testbench skeleton (which would leak into later tests).
        $this->app->setBasePath($this->root);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    public function test_apply_says_the_front_end_build_is_required(): void
    {
        $code = Artisan::call('streams:onboard', [
            '--recipe' => $this->recipeFile(['frontend' => true]),
            '--apply' => true,
        ]);

        $output = Artisan::output();

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('npm install && npm run build', $output);
        $this->assertStringContainsString('public/build/manifest.json', $output);
        $this->assertStringContainsString('500', $output);
    }

    public function test_apply_does_not_ask_for_a_build_the_app_has_no_entry_for(): void
    {
        $code = Artisan::call('streams:onboard', [
            '--recipe' => $this->recipeFile(['frontend' => false]),
            '--apply' => true,
        ]);

        $output = Artisan::output();

        $this->assertSame(0, $code, $output);
        $this->assertStringNotContainsString('npm run build', $output);
    }

    /**
     * A document on disk has to carry every recipe key (RecipeValidator).
     *
     * @param  array<string, mixed>  $overrides
     */
    protected function recipeFile(array $overrides): string
    {
        $path = $this->root.'/recipe.json';

        file_put_contents($path, json_encode(array_merge([
            'version' => OnboardRecipe::VERSION,
            'surface' => 'laravel',
            'frontend' => true,
            'panels' => 0,
            'multi_tenancy' => false,
            'api' => false,
            'discover_streams_api' => false,
            'streams_api_base_url' => null,
            'sample_domain' => null,
            'created_at' => '2026-01-01T00:00:00+00:00',
        ], $overrides), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $path;
    }
}
