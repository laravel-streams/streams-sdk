<?php

namespace Streams\Sdk\Tests\Concerns;

use PhpParser\Error;
use PhpParser\ParserFactory;

/**
 * Shared guard for tests that assert generated application code is valid PHP.
 *
 * Templates that build PHP by interpolating strings fail in the user's app, not
 * in this package, so the only thing that catches an uncompilable emit here is
 * parsing what actually landed on disk.
 *
 * @mixin \PHPUnit\Framework\TestCase
 */
trait AssertsGeneratedPhpParses
{
    /**
     * Parse every .php path the generator reported writing.
     *
     * A reported file that is missing fails too: an empty string is valid PHP,
     * so reading a non-existent path would turn this guard off silently.
     *
     * @param  list<string>  $files
     */
    protected function assertEmittedPhpParses(array $files): void
    {
        $parser = (new ParserFactory)->createForHostVersion();
        $php = array_values(array_filter($files, fn (string $file): bool => str_ends_with($file, '.php')));

        $this->assertNotEmpty($php);

        foreach ($php as $file) {
            $this->assertFileExists($file);

            try {
                $parser->parse((string) file_get_contents($file));
            } catch (Error $error) {
                $this->fail(basename($file).' is not valid PHP: '.$error->getMessage());
            }
        }
    }
}
