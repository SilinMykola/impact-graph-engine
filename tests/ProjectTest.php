<?php
declare(strict_types=1);

namespace ImpactGraph\Tests;

use ImpactGraph\Project;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProjectTest extends TestCase
{
    private string $directory;
    private string $start;
    private string|false $named;

    protected function setUp(): void
    {
        $this->start = (string)getcwd();
        $this->named = getenv('PWD');
        $this->directory = realpath(sys_get_temp_dir()) . '/impact-graph-' . bin2hex(random_bytes(6));
        mkdir("$this->directory/shop/code", 0777, true);
        mkdir("$this->directory/module/Model", 0777, true);
        touch("$this->directory/shop/root");
        symlink("$this->directory/module", "$this->directory/shop/code/Linked");
    }

    protected function tearDown(): void
    {
        chdir($this->start);
        putenv($this->named === false ? 'PWD' : "PWD=$this->named");
        unlink("$this->directory/shop/code/Linked");
        unlink("$this->directory/shop/root");
        foreach (['shop/code', 'shop', 'module/Model', 'module', ''] as $directory) {
            rmdir("$this->directory/$directory");
        }
    }

    #[DataProvider('paths')]
    public function testTheProjectIsFoundFromALinkedModule(?string $path): void
    {
        // The shell keeps the name of the link in PWD, getcwd() returns the folder outside the project.
        chdir("$this->directory/shop/code/Linked/Model");
        putenv("PWD=$this->directory/shop/code/Linked/Model");
        self::assertSame("$this->directory/shop", FakeProject::find($path ?? Project::currentDirectory()));
    }

    /** @return array<string, array{?string}> */
    public static function paths(): array
    {
        return ['no path' => [null], 'this folder' => ['.'], 'the folder above' => ['..']];
    }

    #[DataProvider('names')]
    public function testANameThatIsNotTheCurrentDirectoryIsIgnored(string $name): void
    {
        // Another program can start the tool in a folder and leave PWD as it was.
        chdir("$this->directory/shop/code");
        putenv(str_replace('{directory}', $this->directory, $name));
        self::assertSame("$this->directory/shop/code", Project::currentDirectory());
    }

    /** @return array<string, array{string}> */
    public static function names(): array
    {
        return ['old' => ['PWD={directory}/module'], 'gone' => ['PWD={directory}/gone'], 'relative' => ['PWD=.'], 'empty' => ['PWD='], 'none' => ['PWD']];
    }
}

abstract class FakeProject extends Project
{
    public static function isRoot(string $directory): bool
    {
        return is_file("$directory/root");
    }
}
