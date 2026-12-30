<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Automation\Actions;
use PHPUnit\Framework\TestCase;

final class ActionsUnknownTest extends TestCase
{
    public function testAnUnknownStepIsNamed(): void
    {
        self::assertSame('unknown step "legacy_tv"', Actions::say(['do' => 'legacy_tv']));
    }
}
