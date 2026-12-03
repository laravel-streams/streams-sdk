<?php

namespace Streams\Sdk\Tests\Console\Commands;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Streams\Sdk\Console\Onboard\OnboardRecipe;
use Streams\Sdk\Tests\SdkTestCase;

/**
 * `--dry-run` on its own used to run the apply pass with the composer steps
 * silenced, so a caller that trusted the flag name still got files in the app:
 * `streams.onboard.json` first, and every file the domain, manage-UI and
 * surface generators emit. The flag is now refused without `--apply`, and the
 * pair reports the plan without writing anything at all — not an emitted file,
 * not the recipe file, not `streams.lock`.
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

    #[DataProvider('recipes')]
    public function test_dry_run_with_apply_reports_the_plan_and_writes_no_file(
        array $options,
        OnboardRecipe $recipe,
        array $dryRunSteps,
        array $plannedFiles,
        array $notes,
    ): void {
        Process::fake();

        $before = $this->snapshot();

        $code = Artisan::call('streams:onboard', $options + [
            '--apply' => true,
            '--dry-run' => true,
        ]);
        $dryRun = Artisan::output();

        $this->assertSame(0, $code, $dryRun);
        $this->assertStringContainsString('Applying recipe', $dryRun);
        $this->assertStringNotContainsString('--dry-run must be combined with --apply', $dryRun);
        $this->assertStringNotContainsString('Wrote ', $dryRun);
        Process::assertNothingRan();

        // Every generator the recipe asks for reports itself as a dry run: the
        // report loop prints a step's `+ path` lines only for 'applied' and
        // 'dry-run', so that status is what makes the plan printable at all.
        $steps = $this->steps($dryRun);

        foreach ($dryRunSteps as $id) {
            $this->assertArrayHasKey($id, $steps, "step [{$id}] is missing from the report\n".$dryRun);
            $this->assertSame('dry-run', $steps[$id]['status'], "step [{$id}] does not report a dry run");
        }

        $this->assertNotContains(
            'applied',
            array_column($steps, 'status'),
            "a step wrote during --dry-run\n".$dryRun
        );

        // The plan it prints covers the files that recipe emits, and says so
        // when a step cannot list them all: manage-UI edits the app tree the
        // scaffold step writes, and that tree does not exist while nothing is
        // written, so its note names the tree instead of going quiet.
        $plan = $this->plan($dryRun);

        foreach ($plannedFiles as $file) {
            $this->assertContains($file, $plan, "the dry-run plan does not list [{$file}]");
        }

        foreach ($notes as $id => $fragment) {
            $this->assertArrayHasKey($id, $steps, "step [{$id}] is missing from the report\n".$dryRun);
            $this->assertStringContainsString($fragment, $steps[$id]['note']);
        }

        // Nothing was written. Not an emitted file, not the recipe file the
        // apply pass saves before it starts, and not `streams.lock` either —
        // the apply pass recorded its `onboard` section in every mode.
        $this->assertSame($before, $this->snapshot(), "--dry-run --apply wrote files for the {$recipe->surface} recipe");
        $this->assertFileDoesNotExist($this->root.'/streams.onboard.json');
        $this->assertFileDoesNotExist($this->root.'/streams.lock');

        // The same recipe without the preview does write, so the identical
        // snapshot above is the flag holding those writes back.
        $this->assertNotSame($before, $this->apply($options), "the {$recipe->surface} recipe writes no file either way");
    }

    /**
     * The apply report's step table as `id => {status, note}`.
     *
     * @return array<string, array{status: string, note: string}>
     */
    protected function steps(string $output): array
    {
        $apply = substr($output, (int) strpos($output, 'Applying recipe'));

        $steps = [];

        foreach (preg_split('/\r\n|\r|\n/', $apply) as $line) {
            if (preg_match('/^\|\s*([A-Za-z0-9_-]+)\s+\|\s*([a-z-]+)\s+\|\s*(.*?)\s*\|$/', $line, $matches) === 1) {
                $steps[$matches[1]] = ['status' => $matches[2], 'note' => $matches[3]];
            }
        }

        return $steps;
    }

    /**
     * The `+ path` lines the report prints, in the order it prints them.
     *
     * @return list<string>
     */
    protected function plan(string $output): array
    {
        $plan = [];

        foreach (preg_split('/\r\n|\r|\n/', $output) as $line) {
            if (preg_match('/^\s+\+\s+(\S+)$/', $line, $matches) === 1) {
                $plan[] = $matches[1];
            }
        }

        return $plan;
    }

    /**
     * A real apply of the same recipe, with the composer steps still faked, so
     * the only files it leaves are the ones the command and its generators
     * write. Returns the app afterwards.
     *
     * @param  array<string, bool>  $options
     * @return array<string, string>
     */
    protected function apply(array $options): array
    {
        Artisan::call('streams:onboard', $options + ['--apply' => true]);

        return $this->snapshot();
    }

    /**
     * The two recipes the command builds without prompts, with the steps that
     * must report a dry run, the files a preview of that recipe must list, and
     * the note a step owes the reader when it cannot list them all.
     *
     * @return array<string, array{0: array<string, bool>, 1: OnboardRecipe, 2: list<string>, 3: list<string>, 4: array<string, string>}>
     */
    public static function recipes(): array
    {
        return [
            '--defaults' => [
                ['--defaults' => true],
                OnboardRecipe::fromArray([
                    'surface' => 'laravel',
                    'frontend' => false,
                    'panels' => 0,
                    'multi_tenancy' => false,
                    'api' => false,
                    'sample_domain' => null,
                ]),
                ['surfaces'],
                [],
                [],
            ],
            '--kitchen-sink' => [
                ['--kitchen-sink' => true],
                OnboardRecipe::fromArray([
                    'surface' => 'laravel',
                    'frontend' => true,
                    'panels' => 1,
                    'multi_tenancy' => true,
                    'api' => true,
                    'sample_domain' => 'Todos',
                ]),
                ['domain-Todos', 'require-streams-ui', 'manage-ui-Todos', 'require-streams-api', 'surfaces'],
                [
                    'app/Domains/Todos/Models/Todo.php',
                    'app/Domains/Todos/Repositories/Todos.php',
                    'streams/todos.json',
                    'streams.json',
                    'app/Providers/StreamsServiceProvider.php',
                    'app/Http/Middleware/EnsureEnvAdmin.php',
                    'app/Domains/Admin/Panel/Pages/Login.php',
                ],
                ['manage-ui-Todos' => 'needs the app tree the domain scaffold step writes'],
            ],
        ];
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
