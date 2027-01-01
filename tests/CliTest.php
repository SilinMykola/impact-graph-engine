<?php
declare(strict_types=1);

namespace ImpactGraph\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CliTest extends TestCase
{
    /** @param list<string> $arguments */
    #[DataProvider('mistakes')]
    public function testTheHelpEndsWithWhatIsWrong(array $arguments, string $reason): void
    {
        $code = '$autoload = require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';'
            . '$autoload->addPsr4("ImpactGraph\\\\Tests\\\\", ' . var_export(__DIR__, true) . ');'
            . 'exit((new ImpactGraph\Tests\FakeCli())->run($argv));';
        exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, '-r', $code, '--', ...$arguments])) . ' 2>&1', $output, $status);
        self::assertSame([2, $reason], [$status, implode("\n", array_filter($output))]);
    }

    /** @return array<string, array{list<string>, string}> */
    public static function mistakes(): array
    {
        return [
            'nothing' => [[], ''],
            'typo in an option' => [['diff', '--fromat=html'], 'Unknown option, or a value is missing: --fromat=html'],
            'no value' => [['diff', '--path', '/shop'], 'Unknown option, or a value is missing: --path'],
            'format' => [['diff', '--format=pdf'], 'Wrong value: --format=pdf'],
            'editor' => [['diff', '--editor=vim'], 'Wrong value: --editor=vim'],
            'depth is not a number' => [['diff', '--depth=abc'], 'Wrong value: --depth=abc'],
            'unknown command' => [['dif', 'main'], 'Unknown or incomplete command: dif main'],
            'incomplete command' => [['symbol', '--depth=1'], 'Unknown or incomplete command: symbol --depth=1'],
        ];
    }
}
