<?php

namespace Xepress\Tests;

use Xepress\Support\Files;

/** Files::Glob/Real: the same answers as glob()/realpath() on disk, and working ones inside a phar (packed desktop apps). */
final class FilesTest extends \PHPUnit\Framework\TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        if (!class_exists(\Phar::class))
            $this->markTestSkipped('No phar extension.');
        $this->folder = sys_get_temp_dir() . '/xepress-files-' . bin2hex(random_bytes(4));
        foreach (['themes/a/components/x.html', 'themes/a/components/y.html', 'themes/a/theme.json', 'themes/b/theme.json',
            'themes/.hidden/theme.json', 'content/pack/content.json', 'notes.txt'] as $name)
        {
            @mkdir(dirname("$this->folder/src/$name"), 0700, true);
            file_put_contents("$this->folder/src/$name", 'x');
        }
        $code = sprintf('$p = new Phar(%s); $p->buildFromDirectory(%s); $p->setStub("<?php __HALT_COMPILER();");',
            var_export("$this->folder/app.phar", true), var_export("$this->folder/src", true));
        exec(escapeshellarg(PHP_BINARY) . ' -d phar.readonly=0 -r ' . escapeshellarg($code) . ' 2>&1', $out, $status);
        $this->assertSame(0, $status, implode("\n", $out));
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->folder, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST) as $file)
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        rmdir($this->folder);
    }

    public function testGlobFindsTheSameInsideAPharAsOnDisk(): void
    {
        $disk = "$this->folder/src";
        $phar = "phar://$this->folder/app.phar";
        $patterns = [['/themes/*', GLOB_ONLYDIR], ['/themes/*/theme.json', 0], ['/themes/a/components/*.html', 0],
            ['/content/*/content.json', 0], ['/*.txt', 0], ['/themes/a', 0], ['/nothing/*', 0]];
        foreach ($patterns as [$pattern, $flags])
        {
            $expected = array_map(fn(string $p) => substr($p, strlen($disk)), Files::Glob($disk . $pattern, $flags));
            $this->assertSame($expected, array_map(fn(string $p) => substr($p, strlen($phar)), Files::Glob($phar . $pattern, $flags)), $pattern);
        }
        $this->assertSame(['/themes/a', '/themes/b'], array_map(fn(string $p) => substr($p, strlen($phar)), Files::Glob("$phar/themes/*", GLOB_ONLYDIR)),
            'hidden folders are left out, as glob() does');
    }

    public function testRealWorksOutDotsInsideAPhar(): void
    {
        $phar = "phar://$this->folder/app.phar";
        $this->assertSame("$phar/themes/a/theme.json", Files::Real("$phar/themes/b/../a/./theme.json"));
        $this->assertFalse(Files::Real("$phar/themes/a/missing.json"));
        $this->assertSame(realpath("$this->folder/src/notes.txt"), Files::Real("$this->folder/src/themes/../notes.txt"));
        $this->assertTrue(str_starts_with((string)Files::Real("$phar/themes/a/components/x.html"), Files::Real("$phar/themes/a") . '/'));
    }
}
