<?php
declare(strict_types=1);

namespace ImpactGraph\Tests;

use ImpactGraph\Analyzer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TemplateTest extends TestCase
{
    private string $shop;

    protected function setUp(): void
    {
        $this->shop = realpath(sys_get_temp_dir()) . '/impact-graph-' . bin2hex(random_bytes(6));
        mkdir("$this->shop/src", 0777, true);
        touch("$this->shop/root");
        file_put_contents("$this->shop/composer.json", '{"autoload": {"psr-4": {"Shop\\\\": "src/"}}}');
        file_put_contents("$this->shop/src/Price.php", '<?php namespace Shop; class Price { public function show() { return 1; } }');
        file_put_contents("$this->shop/src/Other.php", '<?php namespace Shop; class Other { public function show() { return 2; } }');
    }

    protected function tearDown(): void
    {
        array_map('unlink', [...(glob("$this->shop/src/*") ?: []), "$this->shop/root", "$this->shop/composer.json"]);
        rmdir("$this->shop/src");
        rmdir($this->shop);
    }

    #[DataProvider('comments')]
    public function testATemplateCallsTheClassOfItsComment(string $comment, int $certain, int $uncertain): void
    {
        file_put_contents("$this->shop/src/price.phtml", "<?php\n$comment\n?>\n<b><?= \$block->show() ?></b>\n");
        $graph = (new Analyzer(new FakeShop($this->shop, false)))->symbol('Shop\Price::show');

        self::assertCount($certain, array_filter(array_keys($graph->nodes), static fn($id) => str_contains((string)$id, 'price.phtml')));
        self::assertCount($uncertain, array_merge([], ...array_values($graph->unresolved)));
    }

    /** @return array<string, array{string, int, int}> */
    public static function comments(): array
    {
        return [
            'class first' => ['/** @var \Shop\Price $block */', 1, 0],
            'variable first' => ['/** @var $block \Shop\Price */', 1, 0],
            'imported class' => ["use Shop\\Price;\n/** @var Price \$block */", 1, 0],
            'imported with another name' => ["use Shop\\Price as Tag;\n/** @var \$block Tag */", 1, 0],
            'imported in a group' => ["use Shop\\{Other, Price};\n/** @var Price \$block */", 1, 0],
            'imported in a list' => ["use Shop\\Other, Shop\\Price;\n/** @var Price \$block */", 1, 0],
            'imported in the middle of a line' => ['/* Price */ use Shop\Price; /** @var Price $block */', 1, 0],
            'imported namespace' => ["use Shop as Catalog;\n/** @var Catalog\\Price \$block */", 1, 0],
            'global class with the name of an import' => ["use Shop\\Price as Tag;\n/** @var \\Tag \$block */", 0, 0],
            'template with an error' => ['/** @var \Shop\Price $block */ if (', 1, 0],
            'template with an error, the import is not known' => ['use Shop\Price; /** @var Price $block */ if (', 0, 1],
            'error that php-parser cannot recover from' => ['/** @var \Shop\Price $block */ foreach ($a as new $b) {}', 1, 0],
            'several types' => ['/** @var $block null|\Shop\Price */', 0, 1],
            'comment without a type' => ["// @var \$block\necho 1;", 0, 1],
            'another class' => ['/** @var $block \Shop\Other */', 0, 0],
            'no comment' => ['', 0, 1],
        ];
    }
}
