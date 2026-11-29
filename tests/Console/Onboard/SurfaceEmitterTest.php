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
    protected string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/streams-sdk-surface-'.uniqid();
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

    public function test_a_panel_with_no_resource_node_registers_nothing(): void
    {
        $result = (new SurfaceEmitter)->emit($this->root, false, true, true, 'env-admin', ['todos']);

        $this->assertEmittedPhpParses($result['files']);

        $php = (string) file_get_contents($this->root.'/app/Providers/StreamsServiceProvider.php');

        $this->assertStringNotContainsString('glob(', $php);
        $this->assertStringContainsString('->resources([])', $php);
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
