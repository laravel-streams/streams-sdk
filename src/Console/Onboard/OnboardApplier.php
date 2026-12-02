<?php

namespace Streams\Sdk\Console\Onboard;

use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Runs generator steps implied by an OnboardRecipe.
 *
 * Implemented: Composer require streams/ui|api; domain scaffold; manage UI
 * tree + Panel PHP when panels > 0. Alpine and tenancy remain pending.
 */
final class OnboardApplier
{
    /**
     * The Composer package each require-credential step installs, keyed by step
     * id. The constraint is the dev line this SDK is itself required on, so an
     * onboarded app stays on the same train as streams/core + streams/sdk.
     *
     * @var array<string, array{package: string, constraint: string}>
     */
    public const REQUIRE_STEPS = [
        'require-streams-ui' => ['package' => 'streams/ui', 'constraint' => 'streams/ui:1.0.x-dev'],
        'require-streams-api' => ['package' => 'streams/api', 'constraint' => 'streams/api:1.0.x-dev'],
    ];

    /**
     * Composer resolves a dependency graph and may download, so the 60 second
     * process default is too tight for a cold vendor directory.
     */
    public const REQUIRE_TIMEOUT = 600;

    public function __construct(
        protected DomainScaffold $domains = new DomainScaffold,
        protected ManageUiEmitter $manageUi = new ManageUiEmitter,
    ) {}

    /**
     * @param  bool  $dryRun  report and print what each step would do without running or writing anything
     * @return list<array{id: string, status: string, note: string, detail?: array<string, mixed>}>
     */
    public function apply(OnboardRecipe $recipe, string $basePath, bool $force = false, bool $dryRun = false): array
    {
        $results = [];
        $domainApplied = null;

        foreach ($recipe->plannedSteps() as $step) {
            $id = $step['id'];

            if ($id === 'require-streams-api' && $step['status'] === 'pending-generator') {
                $results[] = $this->requireStep($id, $recipe, $basePath, $dryRun);

                continue;
            }

            if (str_starts_with($id, 'domain-') && $step['status'] === 'pending-generator') {
                $domain = substr($id, strlen('domain-'));

                if ($dryRun) {
                    $results[] = [
                        'id' => $id,
                        'status' => 'dry-run',
                        'note' => 'Would write domain plumbing for '.$domain.' and validate its stream source',
                    ];

                    continue;
                }

                $emit = $this->domains->emit($domain, $basePath, $force);

                $valid = $emit['validation']['valid'] ?? false;
                $domainApplied = $valid ? $domain : null;
                if ($valid) {
                    OnboardLock::record($basePath, $emit['files'] ?? []);
                }

                $results[] = [
                    'id' => $id,
                    'status' => $valid ? 'applied' : 'failed',
                    'note' => $valid
                        ? 'Domain plumbing written; stream source validates'
                        : 'Domain files written but stream source validation failed',
                    'detail' => $emit,
                ];

                continue;
            }

            if ($id === 'require-streams-ui' && $step['status'] === 'pending-generator') {
                // One row per planned step, so the report keeps the ids the plan
                // printed: the Composer requirement plus the manage UI scaffold
                // that package provides.
                $results[] = $this->mergeSteps(
                    $this->requireStep($id, $recipe, $basePath, $dryRun),
                    $this->manageUiStep($recipe, $basePath, $domainApplied, $dryRun),
                );

                continue;
            }

            if ($step['status'] === 'pending-generator') {
                $results[] = [
                    'id' => $id,
                    'status' => 'skipped',
                    'note' => 'Generator not implemented yet: '.$step['note'],
                ];

                continue;
            }

            $results[] = [
                'id' => $id,
                'status' => $step['status'],
                'note' => $step['note'],
            ];
        }

        // A dry run writes nothing, which also covers the extra sample streams
        // the surface step depends on below.
        if ($dryRun) {
            $results[] = [
                'id' => 'surfaces',
                'status' => 'dry-run',
                'note' => 'Would write the API provider, public page, panel base, and env-admin login for the options that are on',
            ];

            return $results;
        }

        $streams = [];
        if ($recipe->sampleDomain) {
            $streams[] = \Illuminate\Support\Str::snake($recipe->sampleDomain);
            foreach (['Categories', 'Tags'] as $extra) {
                if ($recipe->sampleDomain === 'Todos') {
                    $emit = $this->domains->emit($extra, $basePath, $force);
                    if ($emit['validation']['valid'] ?? false) {
                        OnboardLock::record($basePath, $emit['files'] ?? []);
                        $streams[] = \Illuminate\Support\Str::snake($extra);
                    }
                }
            }
        }

        $surfaces = (new SurfaceEmitter)->emit(
            $basePath,
            $recipe->frontend,
            $recipe->api || $recipe->discoverStreamsApi,
            $recipe->panels > 0,
            'env-admin',
            $streams,
            $force,
        );
        OnboardLock::record($basePath, $surfaces['files'] ?? []);
        $results[] = [
            'id' => 'surfaces',
            'status' => 'applied',
            'note' => 'API provider, public page, panel base, and env-admin login when those options are on',
            'detail' => $surfaces,
        ];

        return $results;
    }

    /**
     * Runs one `composer require` step, or says why it will not.
     *
     * A package is only missing until Composer is told about it, so an app that
     * already requires it is skipped rather than re-resolved: a second
     * `composer require` rewrites the constraint and can move a version the
     * app pinned on purpose.
     *
     * @return array{id: string, status: string, note: string, detail: array<string, mixed>}
     */
    protected function requireStep(string $id, OnboardRecipe $recipe, string $basePath, bool $dryRun): array
    {
        $package = self::REQUIRE_STEPS[$id]['package'];
        $command = 'composer require '.self::REQUIRE_STEPS[$id]['constraint'].' --no-interaction';
        $detail = ['command' => $command, 'executed' => false];

        // A recipe that only points at a Streams API that already runs elsewhere
        // needs no package in this app; wiring the client is the surface step.
        if ($id === 'require-streams-api' && ! $recipe->api) {
            return [
                'id' => $id,
                'status' => 'skipped',
                'note' => 'Discovering an existing Streams API — no package to require here',
                'detail' => $detail,
            ];
        }

        // Nothing for Composer to add a requirement to (a temp tree under
        // --check, a JS surface with no PHP app), and guessing would write one.
        if (! is_file(rtrim($basePath, '/').'/composer.json')) {
            return [
                'id' => $id,
                'status' => 'skipped',
                'note' => "No composer.json at the app root to require {$package} into",
                'detail' => $detail,
            ];
        }

        if ($this->packageRequired($package, $basePath)) {
            return [
                'id' => $id,
                'status' => 'skipped',
                'note' => $package.' is already required — no composer require needed',
                'detail' => $detail,
            ];
        }

        if ($dryRun) {
            return [
                'id' => $id,
                'status' => 'dry-run',
                'note' => 'Would run: '.$command,
                'detail' => $detail,
            ];
        }

        try {
            $result = Process::path($basePath)
                ->timeout(self::REQUIRE_TIMEOUT)
                ->run(['composer', 'require', self::REQUIRE_STEPS[$id]['constraint'], '--no-interaction']);
        } catch (Throwable $e) {
            return [
                'id' => $id,
                'status' => 'failed',
                'note' => $command.' could not run: '.$e->getMessage(),
                'detail' => $detail,
            ];
        }

        $detail['executed'] = true;
        $detail['output'] = trim($result->output());

        if ($result->successful()) {
            return [
                'id' => $id,
                'status' => 'applied',
                'note' => 'Ran '.$command,
                'detail' => $detail,
            ];
        }

        return [
            'id' => $id,
            'status' => 'failed',
            'note' => $command.' exited with '.var_export($result->exitCode(), true).': '
                .(trim($result->errorOutput()) !== '' ? trim($result->errorOutput()) : trim($result->output())),
            'detail' => $detail,
        ];
    }

    /**
     * The manage UI scaffold needs the streams/ui package, so it shares that
     * step's row rather than inventing an id the plan never printed.
     *
     * @return array{id: string, status: string, note: string, detail?: array<string, mixed>}
     */
    protected function manageUiStep(OnboardRecipe $recipe, string $basePath, ?string $domainApplied, bool $dryRun): array
    {
        $id = 'require-streams-ui';
        $domain = $domainApplied ?? $recipe->sampleDomain;

        if ($domain === null || $recipe->panels < 1) {
            return [
                'id' => $id,
                'status' => 'skipped',
                'note' => 'No sample domain / panels to scaffold manage UI for',
            ];
        }

        if ($dryRun) {
            return [
                'id' => $id,
                'status' => 'dry-run',
                'note' => 'Would emit the manage UI tree + Panel PHP for '.$domain,
            ];
        }

        try {
            $emit = $this->manageUi->emit($domain, $basePath);
            OnboardLock::record($basePath, array_merge($emit['tree_files'] ?? [], $emit['php_files'] ?? []));

            return [
                'id' => $id,
                'status' => 'applied',
                'note' => 'Manage UI tree + Panel PHP emitted',
                'detail' => $emit,
            ];
        } catch (Throwable $e) {
            return [
                'id' => $id,
                'status' => 'failed',
                'note' => $e->getMessage(),
            ];
        }
    }

    /**
     * Whether the app already asks Composer for a package: required in
     * composer.json, or resolved into vendor/composer/installed.json.
     */
    protected function packageRequired(string $package, string $basePath): bool
    {
        foreach (['composer.json', 'vendor/composer/installed.json'] as $relative) {
            $path = rtrim($basePath, '/').'/'.$relative;

            if (! is_file($path)) {
                continue;
            }

            $document = json_decode((string) file_get_contents($path), true);

            if (! is_array($document)) {
                continue;
            }

            foreach (['require', 'require-dev'] as $section) {
                if (isset($document[$section]) && is_array($document[$section])
                    && array_key_exists($package, $document[$section])) {
                    return true;
                }
            }

            // installed.json lists what is on disk as { name, version } entries.
            $packages = is_array($document['packages'] ?? null) ? $document['packages'] : $document;

            foreach ($packages as $entry) {
                if (is_array($entry) && ($entry['name'] ?? null) === $package) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Combines the two halves of one planned step into one report row, keeping
     * the worse status so a half-failed step still fails the run, and printing
     * both notes so the table says what happened.
     *
     * @param  array{id: string, status: string, note: string, detail?: array<string, mixed>}  $primary
     * @param  array{id: string, status: string, note: string, detail?: array<string, mixed>}  $secondary
     * @return array{id: string, status: string, note: string, detail?: array<string, mixed>}
     */
    protected function mergeSteps(array $primary, array $secondary): array
    {
        $rank = ['failed' => 0, 'applied' => 1, 'dry-run' => 2, 'skipped' => 3];
        $status = ($rank[$secondary['status']] ?? 4) < ($rank[$primary['status']] ?? 4)
            ? $secondary['status']
            : $primary['status'];

        $result = [
            'id' => $primary['id'],
            'status' => $status,
            'note' => $primary['note'].'; '.$secondary['note'],
        ];

        $detail = array_merge($primary['detail'] ?? [], $secondary['detail'] ?? []);

        if ($detail !== []) {
            $result['detail'] = $detail;
        }

        return $result;
    }
}
