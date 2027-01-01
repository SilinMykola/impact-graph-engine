<?php
declare(strict_types=1);

namespace ImpactGraph\Tests;

use ImpactGraph\Graph;
use ImpactGraph\MarkdownRenderer;
use PHPUnit\Framework\TestCase;

final class MarkdownRendererTest extends TestCase
{
    public function testALongListIsFoldedAndAShortOneIsNot(): void
    {
        self::assertSame(<<<'MD'
        ## What to check

        **Ways into the affected code:**

        - route: `GET /a (A::a)`

        <details>
        <summary><b>Tests that reach it, to run from the root of the project (6)</b></summary>

        - unit: `phpunit 1.php`
        - unit: `phpunit 2.php`
        - unit: `phpunit 3.php`
        - unit: `phpunit 4.php`
        - unit: `phpunit 5.php`
        - unit: `phpunit 6.php`

        </details>

        **No test was found that reaches:**

        - `A::b`

        MD, $this->render(6));
        self::assertStringNotContainsString('<details>', $this->render(5));
        self::assertStringContainsString("\n\n**Tests that reach it, to run from the root of the project:**\n\n- unit: `phpunit 1.php`", $this->render(5));
    }

    public function testAVeryLongListSaysHowManyAreNotShown(): void
    {
        $markdown = $this->render(23);
        self::assertStringContainsString('project (23)</b>', $markdown);
        self::assertStringContainsString("- unit: `phpunit 20.php`\n- and 3 more\n\n</details>\n", $markdown);
        self::assertStringNotContainsString('21.php', $markdown);
    }

    private function render(int $tests): string
    {
        $graph = new Graph();
        $graph->check = [
            'entryPoints' => [['label' => 'route: GET /a', 'node' => 'A::a']],
            'commands' => array_map(static fn(int $i) => ['kind' => 'unit', 'command' => "phpunit $i.php", 'file' => "$i.php"], range(1, $tests)),
            'untested' => ['A::b'],
        ];
        return (new MarkdownRenderer())->render($graph);
    }
}
