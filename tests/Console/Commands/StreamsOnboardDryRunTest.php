<?php

namespace Streams\Sdk\Tests\Console\Commands;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Streams\Sdk\Tests\SdkTestCase;

/**
 * `streams:onboard --dry-run` used to imply the apply path on its own and only
 * silence the composer steps, so a caller that trusted the flag name still got
 * files written into the app (streams.onboard.json first of all). The flag is
 * now accepted only next to --apply, and that pair reports the plan without
 * writing or installing anything.
 */
class StreamsOnboardDryRunTest extends SdkTestCase
{
    protected string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/streams-sdk-onboard-dry-run-'.uniqid();
        File::ensureDirectoryExists($this->root.'/resources/js');
        file_put_contents($this->root.'/composer.json', json_encode([
            'name' => 'acme/app',
            'require' => [],
        ], JSON_PRETTY_PRINT));

        // streams:onboard works on base_path(); keep the run off the
        // testbench skeleton so nothing leaks into later tests.
        $this->app->setBasePath($this->root);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    public function test_dry_run_without_apply_is_rejected_before_any_output_or_write(): void
    {
        Process::fake();

        $code = Artisan::call('streams:onboard', [
            '--dry-run' => true,
            '--defaults' => true,
        ]);

        $output = Artisan::output();

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('--dry-run must be combined with --apply', $output);
        $this->assertStringNotContainsString('Recipe options', $output);
        $this->assertStringNotContainsString('Applying recipe', $output);

        // The guard is the first thing in handle(), so the rejected run writes
        // nothing: not the recipe file, and no generator step.
        $this->assertFileDoesNotExist($this->root.'/streams.onboard.json');
        $this->assertSame(['composer.json'], array_keys($this->snapshot()));
        Process::assertNothingRan();
    }

    public function test_dry_run_with_apply_reports_the_same_plan_as_apply_and_writes_nothing(): void
    {
        Process::fake();

        $before = $this->snapshot();

        $dryRunCode = Artisan::call('streams:onboard', [
            '--dry-run' => true,
            '--apply' => true,
            '--defaults' => true,
        ]);
        $dryRunOutput = Artisan::output();

        $this->assertSame(0, $dryRunCode, $dryRunOutput);
        $this->assertStringContainsString('Applying recipe', $dryRunOutput);
        $this->assertStringNotContainsString('--dry-run must be combined with --apply', $dryRunOutput);
        $this->assertStringNotContainsString('Wrote ', $dryRunOutput);
        Process::assertNothingRan();

        // Nothing of the app is written. The one file the preview leaves behind
        // is the empty streams.lock the applier's own bookkeeping writes for
        // every pass (OnboardApplier::apply records the "onboard" section
        // whatever the mode), so it is dropped before the comparison. No recipe
        // file and no emitted app file.
        $after = $this->snapshot();
        unset($after['streams.lock']);

        $this->assertSame($before, $after, '--dry-run --apply wrote files into the app');
        $this->assertFileDoesNotExist($this->root.'/streams.onboard.json');

        // Same report as the real apply, byte for byte from the apply header on:
        // a preview that differs from the plan it previews is not a preview.
        $applyCode = Artisan::call('streams:onboard', [
            '--apply' => true,
            '--defaults' => true,
            '--no-write' => true,
        ]);
        $applyOutput = Artisan::output();

        $this->assertSame(0, $applyCode, $applyOutput);
        $this->assertNotSame('', $this->report($dryRunOutput));
        $this->assertSame($this->report($applyOutput), $this->report($dryRunOutput));
    }

    /**
     * Everything the apply pass prints, from its header on.
     */
    protected function report(string $output): string
    {
        $position = strpos($output, 'Applying recipe');

        return $position === false ? '' : substr($output, $position);
    }

    /**
     * @return array<string, string>
     */
    protected function snapshot(): array
    {
        $files = [];

        foreach (File::allFiles($this->root) as $file) {
            $files[$file->getRelativePathname()] = hash_file('sha256', $file->getPathname());
        }

        ksort($files);

        return $files;
    }
}
