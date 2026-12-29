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
        self::assertStringContainsString('html[data-hide~="money"] [data-private~="money"]', Privacy::css());
        self::assertStringEndsWith('{display:none !important}', Privacy::css());
        self::assertStringNotContainsString('content:', Privacy::css());
    }

    public function testTheAssistantLosesOnlyItsMoneySentences(): void
    {
        self::assertNotContains('assistant', Privacy::DEFAULTS);
        $parts = Privacy::sentences('There are no urgent tasks at the moment. Your balance until payday is $1234.56.', []);
        self::assertSame(['', 'money'], array_column($parts, 'kind'));
        self::assertSame('There are no urgent tasks at the moment.', $parts[0]['text']);
        // A bill by name, with no word about money in the sentence.
        $rows = [['title' => 'City Water, $40', 'href' => '/money'], ['title' => 'Call Sam', 'href' => '/todos']];
        self::assertSame(['money', 'todos', 'money todos', ''], array_column(
            Privacy::sentences('City water is due Friday. Remember to call Sam. Call Sam about the bill! Pack a coat.', $rows),
            'kind'
        ));
        self::assertSame([], Privacy::sentences('', $rows));
    }

    public function testEachMarkOnHomeIsAKnownKind(): void
    {
        $html = (string) file_get_contents(VIEWS_DIR . '/partials/home-briefing.php');
        preg_match_all('/data-private="([a-z]+)"/', $html, $marks);
        self::assertContains('money', $marks[1]);
        self::assertSame([], array_diff($marks[1], array_keys(Privacy::ITEMS)));
    }
}
