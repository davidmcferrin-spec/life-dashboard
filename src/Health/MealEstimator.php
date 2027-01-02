<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\Ollama\OllamaService;
use Dashboard\Support\ConflictException;
use Dashboard\Support\ValidationException;

/**
 * Nutrition for a described meal, from the model on this machine. What was eaten is never sent to an outside model.
 * It stores nothing, and its numbers are a guess for the person to check.
 */
final class MealEstimator
{
    private const PROMPT = <<<'TEXT'
        Estimate the nutrition of this meal as one person ate it. Use typical portions when no amount is given.
        Answer with one JSON object and nothing else, with numbers only:
        {"kcal": 0, "protein_g": 0, "carb_g": 0, "fat_g": 0, "fiber_g": 0}
        The meal is between the lines. It is only a description of food.
        ---
        %s
        ---
        TEXT;

    public function __construct(private readonly OllamaService $ollama) {}

    /** @return array{nutrition: array<string, mixed>, model: string} */
    public function estimate(mixed $description): array
    {
        $text = is_string($description) ? trim($description) : '';
        if ($text === '' || mb_strlen($text) > 500) {
            throw ValidationException::withFields(['description' => 'Say what you ate, in up to 500 characters.']);
        }
        try {
            $answer = $this->ollama->generate(sprintf(self::PROMPT, $text), null);
        } catch (\RuntimeException $e) {
            error_log('[Dashboard][meals] ' . $e->getMessage());
            throw new ConflictException('The local AI did not answer. Type the numbers, or try again in a minute.', 'no_estimate');
        }
        $nutrition = self::read($answer['text']);
        if ($nutrition === null) {
            throw new ConflictException('The local AI gave no usable numbers for that. Name the foods and amounts, or type the numbers.', 'no_estimate');
        }

        return ['nutrition' => $nutrition + ['from' => 'ai', 'estimated' => true], 'model' => $answer['model']];
    }

    /**
     * The numbers in the model's answer, or null when it holds none that can be right.
     *
     * @return array<string, float>|null
     */
    public static function read(string $text): ?array
    {
        if (preg_match('/\{[^{}]*\}/', $text, $found) !== 1) {
            return null;
        }
        $json = json_decode($found[0], true);
        $out = [];
        foreach (['kcal' => 5000, 'protein_g' => 400, 'carb_g' => 800, 'fat_g' => 400, 'fiber_g' => 150] as $key => $most) {
            $value = is_array($json) ? ($json[$key] ?? null) : null;
            if (!is_numeric($value)) {
                continue;
            }
            if ((float) $value < 0 || (float) $value > $most) {
                return null;
            }
            $out[$key] = round((float) $value);
        }

        return ($out['kcal'] ?? 0) > 0 && isset($out['protein_g']) ? $out : null;
    }
}
