<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Opening an automation's address must not set it off: a link preview or a prefetch opens it too. */
final class HookPageTest extends TestCase
{
    public function testOnlyAPostRunsAnAutomation(): void
    {
        $source = (string) file_get_contents(ROOT_DIR . '/public/index.php');
        self::assertSame(1, preg_match("#router->get\('/hooks/\{token\}'.*?\n\}\);#s", $source, $get));
        self::assertStringNotContainsString('->hook(', $get[0]);
        self::assertSame(1, preg_match("#router->post\('/hooks/\{token\}'.*?\n\}\);#s", $source, $post));
        self::assertStringContainsString('->hook(', $post[0]);
        self::assertStringContainsString('method="POST"', (string) file_get_contents(VIEWS_DIR . '/hook.php'));
    }
}
