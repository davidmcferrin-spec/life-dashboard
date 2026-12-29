<?php

declare(strict_types=1);

namespace Dashboard\Home;

/**
 * The Privacy button on Home covers the kinds of information a person picked.
 *
 * What to cover is saved with the account. Whether it is covered right now belongs to
 * one browser, so showing it on a phone does not uncover the screen left on at a desk.
 * This hides what is on screen. It is not an access control.
 */
final class Privacy
{
    /** @var array<string, string> */
    public const ITEMS = [
        'money' => 'Money, bills, and investments',
        'assistant' => 'Assistant and briefs, which can mention money',
        'health' => 'Health, mood, and fitness',
        'trackers' => 'Habits, trackers, charts, and custom widgets',
        'todos' => 'Todos, agenda, and handoffs',
        'calls' => 'Calls',
        'trips' => 'Trips, flights, and packages',
        'shopping' => 'Shopping and pantry',
        'notes' => 'Notes, clipboard, and bookmarks',
        'homelab' => 'Servers and homelab',
        'media' => 'Music, videos, and news',
    ];

    public const DEFAULTS = ['money', 'assistant'];

    /** Widget types that show nothing personal. */
    public const OPEN = ['clock', 'features', 'legacy.weather'];

    /** @var array<string, list<string>> */
    public const WIDGETS = [
        'money' => ['spending', 'networth', 'baby_step', 'debt_snowball', 'food_week', 'money_summary', 'budget_actual', 'sinking_funds', 'bills_due', 'retirement', 'credit', 'portfolio', 'legacy.stocks'],
        'assistant' => ['assistant', 'briefs', 'quick_actions'],
        'health' => ['health', 'fitness', 'life', 'vitals', 'mood'],
        'trackers' => ['habits', 'stat', 'chart', 'goal', 'gauge', 'table', 'streak', 'custom'],
        'todos' => ['legacy.todos', 'agenda', 'handoffs'],
        'calls' => ['calls'],
        'trips' => ['trips', 'legacy.flights', 'legacy.packages'],
        'shopping' => ['shopping', 'pantry'],
        'notes' => ['pages', 'legacy.clipboards', 'legacy.bookmarks'],
        'homelab' => ['legacy.pings', 'legacy.wakehub', 'legacy.homelab'],
        'media' => ['youtube', 'reddit', 'reddit_feed', 'spotify', 'spotify_player', 'x', 'digest', 'legacy.news'],
    ];

    /** The kind of information a row on Home shows, from the page it links to. */
    public static function forRow(string $href): string
    {
        return match (explode('#', $href)[0]) {
            '/money' => 'money',
            '/todos' => 'todos',
            '/calls' => 'calls',
            '/trips', '/flights' => 'trips',
            '/homelab' => 'homelab',
            default => '',
        };
    }

    /**
     * The rules for each kind. privacy.js puts the covered kinds in html[data-hide].
     * A widget added later is covered too, because the rules go by its type.
     */
    public static function css(): string
    {
        $areas = [];
        foreach (array_keys(self::ITEMS) as $key) {
            $on = 'html[data-hide~="' . $key . '"] ';
            $areas[] = $on . '[data-private="' . $key . '"]:not(.g-panel)';
            $areas[] = $on . '.g-panel[data-private="' . $key . '"] > :not(.g-panel-head)';
            foreach (self::WIDGETS[$key] as $type) {
                $areas[] = $on . '[data-widget-type="' . $type . '"] .ld-w-body';
                $areas[] = $on . '[data-widget-type="' . $type . '"] .ld-w-scroll';
            }
        }
        $each = static fn (string $end): string => implode(',', array_map(static fn (string $area): string => $area . $end, $areas));

        return $each('') . '{visibility:hidden;position:relative}'
            . $each(' *') . '{visibility:hidden !important}'
            . $each('::after') . '{content:"Hidden";visibility:visible;position:absolute;inset:0;display:grid;place-items:center;font-size:12px;color:var(--text-3)}';
    }
}
