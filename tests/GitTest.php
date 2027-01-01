<?php
declare(strict_types=1);

namespace ImpactGraph\Tests;

use ImpactGraph\Analyzer;
use ImpactGraph\Git;
use ImpactGraph\Project;
use PHPUnit\Framework\TestCase;

final class GitTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/impact-graph-' . bin2hex(random_bytes(6));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testTheReasonIsNamedWhenThereIsNothingToCompare(): void
    {
        self::assertSame("Not a git repository: $this->root", $this->reason('HEAD'));
        $this->git('init', '-q');
        self::assertSame("The git repository has no commit yet: $this->root", $this->reason('HEAD'));
        $this->git('commit', '-qm', 'One', '--allow-empty');
        self::assertSame('Git does not know the branch or commit mian', $this->reason('mian'));
        $this->git('branch', 'base');
        $this->git('checkout', '-q', '--orphan', 'other');
        $this->git('commit', '-qm', 'Two', '--allow-empty');
        self::assertStringStartsWith('Git finds no common commit of base and HEAD.', $this->reason('base'));
    }

    public function testARepositoryOfAnotherUser(): void
    {
        $this->git('init', '-q');
        $this->git('commit', '-qm', 'One', '--allow-empty');
        putenv('GIT_TEST_ASSUME_DIFFERENT_OWNER=1');
        try {
            self::assertStringStartsWith("Git does not open the repository of $this->root. Run \"git status\" there", $this->reason('HEAD'));
        } finally {
            putenv('GIT_TEST_ASSUME_DIFFERENT_OWNER');
        }
    }

    public function testAChangedFileWithASpaceInItsName(): void
    {
        $this->git('init', '-q');
        file_put_contents("$this->root/a b.phtml", "1\n");
        file_put_contents("$this->root/old file.php", "1\n");
        $this->git('add', '.');
        $this->git('commit', '-qm', 'One');
        file_put_contents("$this->root/a b.phtml", "2\n");
        unlink("$this->root/old file.php");
        self::assertSame([
            'a b.phtml' => ['old' => 'a b.phtml', 'hunks' => [[1, 1, 1, 1]]],
            'old file.php' => ['old' => 'old file.php', 'hunks' => [[1, 1, 0, 0]]],
        ], (new Git($this->root))->changes('HEAD'));
    }

    public function testAMachineWithoutGit(): void
    {
        $this->git('init', '-q');
        $path = getenv('PATH');
        putenv("PATH=$this->root");
        try {
            self::assertSame('The program "git" was not found', $this->reason('HEAD'));
            self::assertNull((new Git($this->root))->lastChange('HEAD', 'a.php'));
        } finally {
            putenv("PATH=$path");
        }
    }

    public function testNewFilesThatGitDoesNotKnowAreNamed(): void
    {
        $this->git('init', '-q');
        file_put_contents("$this->root/.gitignore", "ignored.php\n");
        $this->git('add', '.');
        $this->git('commit', '-qm', 'One');
        foreach (['ignored.php', 'notes.txt', 'wiring.xml', 'Größe.php', 'view.phtml'] as $file) {
            touch("$this->root/$file");
        }
        self::assertSame(['New files that git does not know yet are not in this report: Größe.php, view.phtml, wiring.xml.'
            . ' Run "git add" to include them.'], $this->newFiles());
        foreach (range(1, 4) as $i) {
            touch("$this->root/A$i.php");
        }
        self::assertStringContainsString(' A1.php, A2.php, A3.php, A4.php, Größe.php and 2 more. ', $this->newFiles()[0]);
        $this->git('add', '.');
        self::assertSame([], $this->newFiles());
    }

    /** @return list<string> */
    private function newFiles(): array
    {
        $graph = (new Analyzer($this->project()))->diff('HEAD');
        return array_values(array_filter($graph->warnings, static fn(string $warning) => str_starts_with($warning, 'New files')));
    }

    private function reason(string $base): string
    {
        try {
            return (new Git($this->root))->mergeBase($base);
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
    }

    private function git(string ...$arguments): void
    {
        exec(implode(' ', array_map('escapeshellarg', ['git', '-C', $this->root, '-c', 'user.name=Test', '-c', 'user.email=test@example.com',
            '-c', 'commit.gpgsign=false', '-c', 'core.precomposeUnicode=true', ...$arguments])) . ' 2>&1', $output, $code);
        self::assertSame(0, $code, implode("\n", $output));
    }

    private function project(): Project
    {
        return new FakeShop($this->root, false);
    }
}
