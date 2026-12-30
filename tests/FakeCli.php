<?php
declare(strict_types=1);

namespace ImpactGraph\Tests;

use ImpactGraph\Cli;

final class FakeCli extends Cli
{
    protected const PROJECT = FakeShop::class;
    protected const OPTIONS = ['coverage' => null];
}
