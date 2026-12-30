<?php
declare(strict_types=1);

namespace ImpactGraph\Tests;

use ImpactGraph\Analyzer;
use ImpactGraph\ClassRepository;
use ImpactGraph\Git;
use ImpactGraph\Graph;
use ImpactGraph\Project;
use ImpactGraph\Rules;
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
        return new class($this->root, false) extends Project {
            public static function isRoot(string $directory): bool
            {
                return true;
            }

            public function files(): array
            {
                return [];
            }

            public function rules(ClassRepository $classes, Graph $graph, array $changes): Rules
            {
                return new class($this, $classes, $graph) extends Rules {
                    public function attached(string $id, string $class, string $method): void
                    {
                    }

                    public function spreadsTo(string $id, string $class, string $method, int $level): array
                    {
                        return [];
                    }

                    public function declaration(array $change): array
                    {
                        return [];
                    }

                    public function isCertain(?string $caller, string $receiver, string $target, string $method): bool
                    {
                        return true;
                    }

                    protected function entryPoints(string $class, string $method): array
                    {
                        return [];
                    }

                    protected function kind(string $class, string $method): string
                    {
                        return '';
                    }

                    public function errors(): array
                    {
                        return [];
                    }
                };
            }

            public function hasDeclarations(string $path): bool
            {
                return str_ends_with($path, '.xml');
            }

            public function declarations(string $path, string $content): array
            {
                return [];
            }

            public function testCommand(string $file): array
            {
                return ['', null];
            }
        };
    }
}
