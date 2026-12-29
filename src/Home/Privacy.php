<?php

declare(strict_types=1);

namespace Dashboard\Home;

/**
 * The Privacy button on Home takes the kinds of information a person picked off the page.
 *
 * What to take off is saved with the account. Whether it is off right now belongs to
 * one browser, so showing it on a phone does not show it on the screen left on at a desk.
 * Nothing is left in its place, since a gap or a label says there was something.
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
        return match (strtok($href, '#?')) {
            '/money' => 'money',
            '/todos' => 'todos',
            '/calls' => 'calls',
            '/trips', '/flights' => 'trips',
            '/homelab' => 'homelab',
            '/health', '/fitness' => 'health',
            '/shopping', '/pantry' => 'shopping',
            '/brain' => 'notes',
            default => '',
        };
    }

    /**
     * The rules for each kind. privacy.js puts the hidden kinds in html[data-hide] and
     * closes the gaps. A widget added later is hidden too, because the rules go by its type.
     */
    public static function css(): string
    {
        $areas = [];
        $leaving = [];
        foreach (array_keys(self::ITEMS) as $key) {
            $marks = ['[data-private="' . $key . '"]'];
            foreach (self::WIDGETS[$key] as $type) {
                $marks[] = '[data-widget-type="' . $type . '"]';
            }
            foreach ($marks as $mark) {
                $areas[] = 'html[data-hide~="' . $key . '"] ' . $mark;
                $leaving[] = 'html[data-leaving~="' . $key . '"] ' . $mark;
            }
        }

        return implode(',', $leaving) . '{opacity:0;transition:opacity .16s ease-out}'
            . implode(',', $areas) . '{display:none !important}';
    }
}
