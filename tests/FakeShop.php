<?php
declare(strict_types=1);

namespace ImpactGraph\Tests;

use ImpactGraph\ClassRepository;
use ImpactGraph\Graph;
use ImpactGraph\Project;
use ImpactGraph\Rules;

/** A platform without rules of its own: code in "src", extensions in "code" and "vendor", declarations in .xml files. */
final class FakeShop extends Project
{
    public const NAME = 'Fake';
    protected const LINKS = 'code/*,vendor/*/*';

    public static function isRoot(string $directory): bool
    {
        return is_file("$directory/root");
    }

    public function files(): array
    {
        return $this->filesIn(array_filter(["$this->root/src", "$this->root/code", ...array_keys($this->links())], 'is_dir'), ['php', 'phtml'], ['.git']);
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
                $this->graph->node("{$change['change']} {$change['declaration']['file']}", 0, 'xml');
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
                return 'class';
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

    /** The whole file is one declaration. */
    public function declarations(string $path, string $content): array
    {
        return $content === '' ? [] : ['content' => ['class' => $content]];
    }

    public function testCommand(string $file): array
    {
        return ['', null];
    }
}
