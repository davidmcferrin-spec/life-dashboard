<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Home\Privacy;
use Dashboard\Widgets\WidgetTypeRegistry;
use PHPUnit\Framework\TestCase;

final class PrivacyTest extends TestCase
{
    public function testEveryWidgetCanBeCoveredOrIsNamedAsOpen(): void
    {
        $known = array_merge(Privacy::OPEN, ...array_values(Privacy::WIDGETS));
        self::assertSame($known, array_unique($known));
        self::assertEqualsCanonicalizing(array_keys(WidgetTypeRegistry::types()), $known);
        self::assertSame(array_keys(Privacy::ITEMS), array_keys(Privacy::WIDGETS));
    }

    public function testMoneyWidgetsAreCoveredFromTheStart(): void
    {
        self::assertContains('money', Privacy::DEFAULTS);
        foreach (WidgetTypeRegistry::types() as $type => $about) {
            if ($about['category'] === 'money') {
                self::assertContains($type, Privacy::WIDGETS['money']);
            }
        }
    }

    public function testRowsAndRules(): void
    {
        self::assertSame(['money', 'money', 'homelab', ''], [Privacy::forRow('/money'), Privacy::forRow('/money?payday=1'), Privacy::forRow('/homelab#plex'), Privacy::forRow('/weather')]);
        self::assertStringContainsString('html[data-hide~="money"] [data-widget-type="networth"]', Privacy::css());
        self::assertStringEndsWith('{display:none !important}', Privacy::css());
        self::assertStringNotContainsString('content:', Privacy::css());
    }

    public function testEachMarkOnHomeIsAKnownKind(): void
    {
        $html = (string) file_get_contents(VIEWS_DIR . '/partials/home-briefing.php');
        preg_match_all('/data-private="([a-z]+)"/', $html, $marks);
        self::assertContains('money', $marks[1]);
        self::assertSame([], array_diff($marks[1], array_keys(Privacy::ITEMS)));
    }
}
