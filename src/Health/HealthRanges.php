<?php

declare(strict_types=1);

namespace Dashboard\Health;

/**
 * Cited clinical ranges for the Health page, reminders, and MCP.
 * Glucose is labelled as a range because fasting status is not stored.
 */
final class HealthRanges
{
    public const STALE_DAYS = 7;

    /**
     * @return array{status: string, label: string, tone: string, source: string, note: string}
     */
    public static function bloodPressure(?float $systolic, ?float $diastolic): array
    {
        if ($systolic === null || $diastolic === null) {
            return self::none('AHA/ACC');
        }
        $sys = $systolic;
        $dia = $diastolic;
        if ($sys > 180 || $dia > 120) {
            return self::hit('crisis', 'Crisis range', 'bad', 'AHA/ACC', 'AHA/ACC crisis range');
        }
        if ($sys >= 140 || $dia >= 90) {
            return self::hit('stage2', 'Stage 2', 'bad', 'AHA/ACC', 'Systolic, AHA/ACC scale');
        }
        if ($sys >= 130 || $dia >= 80) {
            return self::hit('stage1', 'Stage 1', 'warn', 'AHA/ACC', 'Systolic, AHA/ACC scale');
        }
        if ($sys >= 120 && $dia < 80) {
            return self::hit('elevated', 'Elevated', 'warn', 'AHA/ACC', 'Systolic, AHA/ACC scale');
        }

        return self::hit('normal', 'Normal', 'ok', 'AHA/ACC', 'Systolic, AHA/ACC scale');
    }

    /**
     * @return array{status: string, label: string, tone: string, source: string, note: string}
     */
    public static function glucose(?float $mgDl): array
    {
        if ($mgDl === null) {
            return self::none('ADA fasting');
        }
        if ($mgDl < 70) {
            return self::hit('low', 'Low range', 'bad', 'ADA', 'ADA: under 70 mg/dL is low');
        }
        if ($mgDl < 100) {
            return self::hit('normal', 'Normal range', 'ok', 'ADA fasting', 'ADA fasting scale; fasting unknown');
        }
        if ($mgDl < 126) {
            return self::hit('prediabetes', 'Prediabetes range', 'warn', 'ADA fasting', 'ADA fasting scale; fasting unknown');
        }

        return self::hit('diabetes', 'Diabetes range', 'bad', 'ADA fasting', 'ADA fasting scale; fasting unknown');
    }

    /**
     * @return array{status: string, label: string, tone: string, source: string, note: string}
     */
    public static function restingHr(?float $bpm): array
    {
        if ($bpm === null) {
            return self::none('AHA');
        }
        if ($bpm < 60) {
            return self::hit('low', 'Below 60', 'warn', 'AHA', 'AHA typical range 60 to 100 bpm');
        }
        if ($bpm <= 100) {
            return self::hit('in_range', 'In range', 'ok', 'AHA', 'AHA typical range 60 to 100 bpm');
        }

        return self::hit('high', 'Above 100', 'warn', 'AHA', 'AHA typical range 60 to 100 bpm');
    }

    /**
     * @return array{status: string, label: string, tone: string, source: string, note: string}
     */
    public static function sleep(?float $minutes): array
    {
        if ($minutes === null) {
            return self::none('CDC/AASM');
        }
        $hours = $minutes / 60;
        if ($hours < 7) {
            return self::hit('short', 'Below 7 h', 'warn', 'CDC/AASM', 'CDC/AASM 7 to 9 h');
        }
        if ($hours <= 9) {
            return self::hit('in_range', 'In range', 'ok', 'CDC/AASM', 'CDC/AASM 7 to 9 h');
        }

        return self::hit('long', 'Above 9 h', 'warn', 'CDC/AASM', 'CDC/AASM 7 to 9 h');
    }

    /**
     * @return array{status: string, label: string, tone: string, source: string, note: string}
     */
    public static function steps(?float $count): array
    {
        if ($count === null) {
            return self::none('Tudor-Locke');
        }
        if ($count < 5000) {
            return self::hit('low', 'Low', 'warn', 'Tudor-Locke', 'Tudor-Locke step index');
        }
        if ($count < 7500) {
            return self::hit('low_active', 'Low active', 'warn', 'Tudor-Locke', 'Tudor-Locke step index');
        }
        if ($count < 10000) {
            return self::hit('somewhat_active', 'Somewhat active', 'ok', 'Tudor-Locke', 'Tudor-Locke step index');
        }

        return self::hit('active', 'Active', 'ok', 'Tudor-Locke', 'Tudor-Locke step index');
    }

    /**
     * ACE categories for men. Other metrics stay trend only.
     *
     * @return array{status: string, label: string, tone: string, source: string, note: string}
     */
    public static function bodyFat(?float $percent): array
    {
        if ($percent === null) {
            return self::none('ACE men');
        }
        if ($percent < 6) {
            return self::hit('essential', 'Essential range', 'neutral', 'ACE men', 'ACE categories, men');
        }
        if ($percent < 14) {
            return self::hit('athletes', 'Athletes range', 'ok', 'ACE men', 'ACE categories, men');
        }
        if ($percent < 18) {
            return self::hit('fitness', 'Fitness range', 'ok', 'ACE men', 'ACE categories, men');
        }
        if ($percent < 25) {
            return self::hit('average', 'Average range', 'warn', 'ACE men', 'ACE categories, men');
        }

        return self::hit('obese', 'Obese range', 'bad', 'ACE men', 'ACE categories, men');
    }

    /**
     * @return array{status: string, label: string, tone: string, source: string, note: string}
     */
    public static function trendOnly(): array
    {
        return self::hit('trend', 'Trend only', 'neutral', 'none', 'No standard range is applied');
    }

    /**
     * @return array{status: string, label: string, tone: string, source: string, note: string}
     */
    public static function forMetric(string $metric, ?float $value, ?float $paired = null, string $rangesSource = 'cited'): array
    {
        if ($rangesSource === 'trend') {
            return self::trendOnly();
        }

        return match ($metric) {
            'bp', 'bp_sys' => self::bloodPressure($value, $paired),
            'glucose' => self::glucose($value),
            'resting_hr' => self::restingHr($value),
            'sleep' => self::sleep($value),
            'steps' => self::steps($value),
            'body_fat' => self::bodyFat($value),
            default => self::trendOnly(),
        };
    }

    public static function isStale(?string $asOf, string $today, int $days = self::STALE_DAYS): bool
    {
        if ($asOf === null || $asOf === '') {
            return false;
        }
        $from = \DateTimeImmutable::createFromFormat('Y-m-d', $asOf);
        $to = \DateTimeImmutable::createFromFormat('Y-m-d', $today);
        if ($from === false || $to === false) {
            return false;
        }

        return $from < $to->modify('-' . $days . ' days');
    }

    public static function sourceNote(): string
    {
        return 'Blood pressure: AHA/ACC (normal <120/<80, elevated 120-129/<80, stage 1 130-139 or 80-89, stage 2 140+ or 90+). '
            . 'Glucose: ADA (under 70 low; fasting <100 normal, 100-125 prediabetes range, 126+ diabetes range); shown as a range, not a diagnosis, because fasting status is not stored. '
            . 'Resting heart rate: AHA 60-100 bpm. Sleep: CDC/AASM 7-9 h. Steps: Tudor-Locke step index (<5,000 low, 5,000 to 7,499 low active). '
            . 'Body fat: ACE, men (25%+ obese range). Weight, BMR, exercise, distance, calories, speed and hydration have no standard range and show trend only. '
            . 'Step, sleep, and water goals are the values saved in Health settings.';
    }

    /**
     * @return array{status: string, label: string, tone: string, source: string, note: string}
     */
    private static function hit(string $status, string $label, string $tone, string $source, string $note): array
    {
        return [
            'status' => $status,
            'label' => $label,
            'tone' => $tone,
            'source' => $source,
            'note' => $note,
        ];
    }

    /**
     * @return array{status: string, label: string, tone: string, source: string, note: string}
     */
    private static function none(string $source): array
    {
        return [
            'status' => 'none',
            'label' => 'No reading',
            'tone' => 'neutral',
            'source' => $source,
            'note' => '',
        ];
    }
}
