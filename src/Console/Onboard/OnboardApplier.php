<?php

namespace Streams\Sdk\Console\Onboard;

use Illuminate\Support\Facades\Process;

/**
 * Runs generator steps implied by an OnboardRecipe.
 *
 * Implemented: domain scaffold; composer require streams/ui|api; manage UI
 * tree + Panel PHP when panels > 0. Alpine and tenancy remain pending.
 */
final class OnboardApplier
{
    /**
     * Version the require steps install. The SDK itself is pinned the same way
     * (README: composer require streams/sdk:1.0.x-dev).
     */
    public const REQUIRE_VERSION = '1.0.x-dev';

    /**
     * Recipe step id => the Composer package that step installs.
     *
     * @var array<string, string>
     */
    public const REQUIRE_PACKAGES = [
        'require-streams-ui' => 'streams/ui',
        'require-streams-api' => 'streams/api',
    ];

    public function __construct(
        protected DomainScaffold $domains = new DomainScaffold,
        protected ManageUiEmitter $manageUi = new ManageUiEmitter,
    ) {}

    /**
     * @return list<array{id: string, status: string, note: string, detail?: array<string, mixed>}>
     */
    public function apply(OnboardRecipe $recipe, string $basePath, bool $force = false, bool $dryRun = false): array
    {
        $results = [];
        $domainApplied = null;

        foreach ($recipe->plannedSteps() as $step) {
            $id = $step['id'];

            if (str_starts_with($id, 'domain-') && $step['status'] === 'pending-generator') {
                $domain = substr($id, strlen('domain-'));
                $emit = $this->domains->emit($domain, $basePath, $force, $dryRun);

                $valid = $emit['validation']['valid'] ?? false;
                $domainApplied = $valid ? $domain : null;
                if ($valid && ! $dryRun) {
                    OnboardLock::record($basePath, $emit['files'] ?? []);
                }

                $results[] = [
                    'id' => $id,
                    'status' => $valid ? ($dryRun ? 'dry-run' : 'applied') : 'failed',
                    'note' => $valid
                        ? ($dryRun
                            ? 'Nothing written; these files would be written, and the stream source validates'
                            : 'Domain plumbing written; stream source validates')
                        : 'Domain files written but stream source validation failed',
                    'detail' => $emit,
                ];

                continue;
            }

            if ($id === 'require-streams-ui' && $step['status'] === 'pending-generator') {
                $results[] = $this->requirePackage($id, $basePath, $dryRun);

                $domain = $domainApplied ?? $recipe->sampleDomain;
                if ($domain === null || $recipe->panels < 1) {
                    $results[] = [
                        'id' => 'manage-ui',
                        'status' => 'skipped',
                        'note' => 'No sample domain / panels to scaffold manage UI for',
                    ];

                    continue;
                }

                try {
                    $emit = $this->manageUi->emit($domain, $basePath, $dryRun);
                    if (! $dryRun) {
                        OnboardLock::record($basePath, array_merge($emit['tree_files'] ?? [], $emit['php_files'] ?? []));
                    }

                    $results[] = [
                        'id' => 'manage-ui-'.$domain,
                        'status' => $dryRun ? 'dry-run' : 'applied',
                        'note' => $emit['note'] ?? 'Manage UI tree + Panel PHP emitted',
                        'detail' => $emit,
                    ];
                } catch (\Throwable $e) {
                    $results[] = [
                        'id' => 'manage-ui-'.$domain,
                        'status' => 'failed',
                        'note' => $e->getMessage(),
                    ];
                }

                continue;
            }

            if (isset(self::REQUIRE_PACKAGES[$id]) && $step['status'] === 'pending-generator') {
                $results[] = $this->requirePackage($id, $basePath, $dryRun);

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

        $streams = [];
        if ($recipe->sampleDomain) {
            $streams[] = \Illuminate\Support\Str::snake($recipe->sampleDomain);
            foreach (['Categories', 'Tags'] as $extra) {
                if ($recipe->sampleDomain === 'Todos') {
                    $emit = $this->domains->emit($extra, $basePath, $force, $dryRun);
                    if ($emit['validation']['valid'] ?? false) {
                        if (! $dryRun) {
                            OnboardLock::record($basePath, $emit['files'] ?? []);
                        }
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
            $dryRun,
        );
        if (! $dryRun) {
            OnboardLock::record($basePath, $surfaces['files'] ?? []);
        }
        $results[] = [
            'id' => 'surfaces',
            'status' => $dryRun ? 'dry-run' : 'applied',
            'note' => 'API provider, public page, panel base, and env-admin login when those options are on',
            'detail' => $surfaces,
        ];

        return $results;
    }

    /**
     * Installs one Composer package the recipe asks for.
     *
     * Already-present packages are skipped rather than re-resolved, because
     * `composer require` on a pinned line rewrites the constraint and can pull
     * a different build than the app was tested with. Under --dry-run the
     * command is reported instead of run, which is how an agent reads the plan
     * before spending install time.
     *
     * @return array{id: string, status: string, note: string, detail?: array<string, mixed>}
     */
    protected function requirePackage(string $id, string $basePath, bool $dryRun): array
    {
        $package = self::REQUIRE_PACKAGES[$id];
        $command = 'composer require '.$package.':'.self::REQUIRE_VERSION;
        $detail = ['command' => $command, 'package' => $package];

        if ($this->packagePresent($package, $basePath)) {
            return [
                'id' => $id,
                'status' => 'skipped',
                'note' => $package.' is already required — '.$command.' not run',
                'detail' => $detail,
            ];
        }

        if (! is_file(rtrim($basePath, '/').'/composer.json')) {
            return [
                'id' => $id,
                'status' => 'skipped',
                'note' => 'No composer.json at '.$basePath.' — run '.$command.' in the app root',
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

        $process = Process::path($basePath)->timeout(900)->run($command);

        if ($process->successful()) {
            return [
                'id' => $id,
                'status' => 'applied',
                'note' => 'Installed '.$package,
                'detail' => $detail,
            ];
        }

        return [
            'id' => $id,
            'status' => 'failed',
            'note' => $command.' failed: '.(trim($process->errorOutput()."\n".$process->output()) ?: 'exit '.$process->exitCode()),
            'detail' => $detail,
        ];
    }

    /**
     * Whether the app already requires the package, or has it installed.
     */
    protected function packagePresent(string $package, string $basePath): bool
    {
        $root = rtrim($basePath, '/');

        $manifest = $root.'/composer.json';
        if (is_file($manifest)) {
            $decoded = json_decode((string) file_get_contents($manifest), true);
            if (is_array($decoded)) {
                foreach (['require', 'require-dev'] as $section) {
                    if (is_array($decoded[$section] ?? null) && array_key_exists($package, $decoded[$section])) {
                        return true;
                    }
                }
            }
        }

        $installed = $root.'/vendor/composer/installed.json';
        if (is_file($installed)) {
            $decoded = json_decode((string) file_get_contents($installed), true);
            foreach (is_array($decoded) ? ($decoded['packages'] ?? $decoded) : [] as $entry) {
                if (is_array($entry) && ($entry['name'] ?? null) === $package) {
                    return true;
                }
            }
        }

        return false;
    }
}
