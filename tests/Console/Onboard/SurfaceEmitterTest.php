<?php

namespace Streams\Sdk\Tests\Console\Onboard;

use PhpParser\Error;
use PhpParser\ParserFactory;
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
        $this->assertStringContainsString(
            'if ($class === \App\Domains\Admin\Panel\Pages\Login::class) {',
            (string) file_get_contents($this->root.'/app/Providers/StreamsServiceProvider.php'),
        );
    }

    public function test_panel_without_auth_emits_valid_php(): void
    {
        $result = (new SurfaceEmitter)->emit($this->root, false, true, true, 'none', ['todos']);

        $this->assertContains($this->root.'/app/Providers/StreamsServiceProvider.php', $result['files']);
        $this->assertEmittedPhpParses($result['files']);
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
