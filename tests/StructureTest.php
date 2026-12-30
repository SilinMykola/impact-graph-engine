<?php
declare(strict_types=1);

namespace ImpactGraph\Tests;

use PHPUnit\Framework\TestCase;

final class StructureTest extends TestCase
{
    public function testTheEngineNamesNoPlatform(): void
    {
        $files = glob(dirname(__DIR__) . '/src/*.php') ?: [];
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            self::assertDoesNotMatchRegularExpression('/\b(Magento|Shopware)\\\\/', (string)file_get_contents($file), basename($file));
        }
    }

    public function testTheEngineRequiresNoPlatform(): void
    {
        $package = json_decode((string)file_get_contents(dirname(__DIR__) . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach (array_keys($package['require'] + $package['require-dev']) as $name) {
            self::assertDoesNotMatchRegularExpression('/magento|mage-os|shopware/i', $name);
        }
    }
}
