<?php

namespace App\Domain\Projects\Android;

/**
 * Saída do Gradle é longa e o que importa fica no meio (erros do
 * compilador) e no fim ("What went wrong"). Resume pra caber numa
 * resposta de ferramenta sem perder a causa.
 */
final class GradleOutput
{
    private const LIMIT = 6000;

    public static function summarize(string $output, bool $ok): string
    {
        $output = preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', $output);
        $lines = preg_split('/\R/', trim($output)) ?: [];

        if ($ok) {
            return implode("\n", array_slice($lines, -8));
        }

        // Erros do compilador (Kotlin `e: `, javac `error:`), AAPT/manifest
        // e o bloco "What went wrong" com o que vem depois.
        $errors = array_values(array_filter($lines, fn ($l) => preg_match('/^e: |error:|ERROR:|AAPT|Manifest merger failed/', $l)));
        $wrong = [];
        foreach ($lines as $i => $line) {
            if (str_contains($line, 'What went wrong')) {
                $wrong = array_slice($lines, $i, 15);
                break;
            }
        }

        $summary = implode("\n", array_unique([...$errors, ...($wrong ?: array_slice($lines, -20))]));

        return mb_strlen($summary) > self::LIMIT ? mb_substr($summary, 0, self::LIMIT).'…' : $summary;
    }
}
