<?php

declare(strict_types=1);

namespace Dashboard\Assist;

/**
 * Which parts of the dashboard a question is about.
 *
 * direct() is for a plain lookup such as "what's my net worth". The stored numbers
 * answer it and no model runs. about() is looser. It picks the facts a model is given.
 */
final class FactTopics
{
    /** Topic to the noun phrases that name it in a plain lookup. */
    private const DIRECT = [
        'net_worth' => 'net ?worth',
        'cash'      => 'cash(?: on hand| balance)?|(?:bank|account|checking) balances?|money in the bank',
        'debts'     => '(?:total |current )?debts?|(?:do )?i owe(?: in total)?|debt do i have',
        'bills'     => '(?:upcoming |next )?bills?(?: are)?(?: due| coming up| do i have)?',
        'food'      => '(?:weekly )?(?:food|grocery|groceries|eating out)(?: week)? (?:budget|spending|limit|total)|food week',
        'envelopes' => '(?:sinking funds?|envelopes?)(?: list| balances?)?',
        'trip'      => '(?:next|upcoming) trips?',
        'packing'   => 'packing list|(?:left|need|do i need|do i have left|have i got left) to pack',
        'health'    => 'steps?(?: count)?|step count|steps did i take|(?:do )?i weigh|weight|resting heart rate|blood pressure|(?:did )?i sleep|sleep',
        'habits'    => 'habits?(?: left)?',
        'shopping'  => '(?:shopping|grocery) list',
    ];

    /** Topic to the words that make its facts worth giving to a model. */
    private const ABOUT = [
        'net_worth' => 'net ?worth|worth|assets?|finances?|financially|money|savings?|retire\w*|401k?',
        'cash'      => 'cash|bank|checking|afford|balances?|money|paycheck|payday',
        'debts'     => 'debts?|owe|loans?|credit cards?|cards?|mortgage|pay ?off|snowball|afford|apr|interest',
        'bills'     => 'bills?|autopay|due|afford|utilities|paycheck|payday',
        'food'      => 'food|grocer(?:y|ies)|eating out|restaurants?|budget',
        'envelopes' => 'sinking|envelopes?|saving for|savings?|cushion|budget',
        'trip'      => 'trips?|travel\w*|flights?|fly|flying|vacation|hotel',
        'packing'   => 'pack|packing|packed',
        'health'    => 'health\w*|steps?|weigh|weight|sleep|slept|heart|blood pressure|workouts?|exercise|fitness',
        'habits'    => 'habits?|streaks?',
        'shopping'  => 'shopping|grocery list|store|buy',
        'todos'     => 'todos?|to-dos?|tasks?|overdue|my day|today|this week|focus|priorit\w+',
    ];

    private const LEAD = '(?:(?:can|could) you )?(?:please )?(?:tell me |show me |show |give me |list |read me )?'
        . '(?:what(?:\'?s| is| are)? ?|how(?:\'?s| is| are)? ?(?:much |many |well |long )?|when(?:\'?s| is| are)? ?|where(?:\'?s| is| are)? ?|which )?'
        . '(?:(?:is|are|on) )?(?:(?:my|the|our|any|current|today\'?s|this week\'?s) ){0,3}';

    private const TAIL = '(?: (?:on|for|in) (?:the |my )?(?:dashboard|today|this week|now)| today| tonight| last night| this week| right now| now| currently| so far| look(?:ing)?(?: like)?| at| please| do i have){0,3}';

    /** The one topic a plain lookup names, or null when it needs more than the stored numbers. */
    public static function direct(string $question): ?string
    {
        // "What's my net worth? It's in the dashboard" is still the first question.
        $parts = preg_split('/[?!.;]+(?:\s+|$)/u', self::normalize($question), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($parts === []) {
            return null;
        }
        foreach (array_slice($parts, 1) as $rest) {
            if (preg_match('/^(?:it\'?s|it is|that\'?s|that is|look|check|see)\b.*\bdashboard$|^(?:please|thanks|thank you)$/u', trim($rest)) !== 1) {
                return null;
            }
        }
        $first = trim($parts[0], " ,\t");
        foreach (self::DIRECT as $topic => $nouns) {
            if (preg_match('/^' . self::LEAD . '(?:' . $nouns . ')' . self::TAIL . '$/u', $first) === 1) {
                return $topic;
            }
        }

        return null;
    }

    /**
     * @return list<string> at most five, so the prompt stays short for a model on the CPU
     */
    public static function about(string $question): array
    {
        $text = self::normalize($question);
        $out = [];
        foreach (self::ABOUT as $topic => $words) {
            if (preg_match('/\b(?:' . $words . ')\b/u', $text) === 1) {
                $out[] = $topic;
            }
        }

        return array_slice($out, 0, 5);
    }

    private static function normalize(string $text): string
    {
        $text = mb_strtolower(str_replace(["\u{2019}", "\u{2018}"], "'", trim($text)));

        return preg_replace('/\s+/u', ' ', $text) ?? $text;
    }
}
