<?php

namespace Streams\Sdk\Tests\Console\Onboard;

use Streams\Sdk\Console\Onboard\DomainScaffold;
use Streams\Sdk\Console\Onboard\ManageUiEmitter;
use Streams\Sdk\Support\AppTree;
use Streams\Sdk\Tests\SdkTestCase;

/**
 * ADR 0019 rule 5: a page is routed only through its resource's getPages().
 * The manage slice therefore has to produce the panel resource that owns the
 * page, or the page has no route and no navigation entry at all.
 */
class ManageUiEmitterTest extends SdkTestCase
{
    protected string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/streams-manage-'.uniqid('', true);
        mkdir($this->root, 0777, true);

        (new DomainScaffold)->emit('Todos', $this->root, force: true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));

        parent::tearDown();
    }

    public function test_it_emits_the_panel_resource_that_routes_the_page(): void
    {
        (new ManageUiEmitter)->emit('Todos', $this->root);

        $resource = $this->root.'/app/Domains/Todos/Panel/Resources/TodosPanelResource.php';

        $this->assertFileExists($resource);

        $php = file_get_contents($resource);
        $page = file_get_contents($this->root.'/app/Domains/Todos/Panel/Pages/TodosPagesManage.php');

        // Every emitted file must parse: the generic stub left an unlabeled
        // 'table:' / 'actions:' block that fatals on load.
        exec('php -l '.escapeshellarg($resource).' 2>&1', $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));

        $this->assertStringContainsString('namespace App\Domains\Todos\Panel\Resources;', $php);
        $this->assertStringContainsString('use Streams\Ui\Resources\Resource;', $php);
        $this->assertStringContainsString('class TodosPanelResource extends Resource', $php);
        $this->assertStringContainsString('protected static ?string $stream = \'todos\';', $php);
        $this->assertStringContainsString('protected static ?string $slug = \'todos\';', $php);
        $this->assertStringContainsString('public static function getPages(): array', $php);
        $this->assertStringContainsString("'index' => TodosPagesManage::route('/')", $php);

        // The page belongs to the resource, so the panel can resolve it.
        $this->assertStringContainsString('use App\Domains\Todos\Panel\Resources\TodosPanelResource;', $page);
        $this->assertStringContainsString(
            'protected static string $resource = TodosPanelResource::class;',
            $page,
        );
    }

    public function test_the_panel_node_is_written_to_the_app_tree(): void
    {
        (new ManageUiEmitter)->emit('Todos', $this->root);

        $tree = AppTree::load($this->root.'/streams.json');

        $this->assertSame('panel', $tree->type('todos.panel'));

        $node = $tree->node('todos.panel');

        $this->assertSame('panel', $node['handle']);
        $this->assertSame(['manage'], $node['pages']);
    }
}
