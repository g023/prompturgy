<?php
/**
 * Prompturgy — small shared helpers.
 *
 * @author  g023 (github.com/g023)
 * @license MIT
 */

declare(strict_types=1);

final class Util
{
    /** Short, sortable, URL-safe public identifier. */
    public static function uid(string $prefix = 'p'): string
    {
        return $prefix . '_' . base_convert((string) time(), 10, 36) . bin2hex(random_bytes(4));
    }

    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    public static function slug(string $s, int $max = 64): string
    {
        $s = mb_strtolower(trim($s));
        $s = preg_replace('/[^\p{L}\p{N}]+/u', '-', $s) ?? '';
        $s = trim($s, '-');
        if ($s === '') {
            $s = 'item';
        }
        return mb_substr($s, 0, $max);
    }

    /**
     * Rough token estimate for CLIP/T5-ish encoders. Good enough to warn a user
     * that they are past a model's comfortable window.
     */
    public static function estimateTokens(string $text): int
    {
        $text = trim($text);
        if ($text === '') {
            return 0;
        }
        $words = preg_split('/\s+/u', $text) ?: [];
        $punct = preg_match_all('/[,.:;()\[\]{}|\/\\\\<>"\']/u', $text);
        return (int) round(count($words) * 1.32 + $punct * 0.5);
    }

    /** @return array<int,string> */
    public static function splitTokens(string $prompt): array
    {
        $parts = preg_split('/\s*,\s*|\s*\bBREAK\b\s*/u', $prompt) ?: [];
        $out = [];
        foreach ($parts as $p) {
            $p = trim($p);
            if ($p !== '') {
                $out[] = $p;
            }
        }
        return $out;
    }

    /** Strip A1111 weighting/emphasis so a token can be compared semantically. */
    public static function bareToken(string $t): string
    {
        $t = preg_replace('/^[\(\[\{]+|[\)\]\}]+$/u', '', trim($t)) ?? $t;
        $t = preg_replace('/:\s*-?\d+(\.\d+)?$/u', '', $t) ?? $t;
        return mb_strtolower(trim($t));
    }

    public static function clamp(float $v, float $lo, float $hi): float
    {
        return max($lo, min($hi, $v));
    }

    /**
     * Extract the first balanced JSON object/array from a model response that may
     * be wrapped in prose, ```json fences, or <think> blocks.
     */
    public static function extractJson(string $raw): ?array
    {
        $raw = preg_replace('/<think>.*?<\/think>/su', '', $raw) ?? $raw;
        $raw = trim($raw);

        if (preg_match('/```(?:json)?\s*(.+?)```/su', $raw, $m)) {
            $raw = trim($m[1]);
        }

        $direct = json_decode($raw, true);
        if (is_array($direct)) {
            return $direct;
        }

        $len = strlen($raw);
        for ($i = 0; $i < $len; $i++) {
            $ch = $raw[$i];
            if ($ch !== '{' && $ch !== '[') {
                continue;
            }
            $close = $ch === '{' ? '}' : ']';
            $depth = 0;
            $inStr = false;
            $esc = false;
            for ($j = $i; $j < $len; $j++) {
                $c = $raw[$j];
                if ($inStr) {
                    if ($esc) {
                        $esc = false;
                    } elseif ($c === '\\') {
                        $esc = true;
                    } elseif ($c === '"') {
                        $inStr = false;
                    }
                    continue;
                }
                if ($c === '"') {
                    $inStr = true;
                } elseif ($c === $ch) {
                    $depth++;
                } elseif ($c === $close) {
                    $depth--;
                    if ($depth === 0) {
                        $cand = substr($raw, $i, $j - $i + 1);
                        $dec = json_decode($cand, true);
                        if (is_array($dec)) {
                            return $dec;
                        }
                        break;
                    }
                }
            }
        }
        return null;
    }

    /** Remove reasoning scaffolding and chat filler from a model's prose reply. */
    public static function cleanProse(string $raw): string
    {
        $raw = preg_replace('/<think>.*?<\/think>/su', '', $raw) ?? $raw;
        $raw = preg_replace('/^\s*```[a-z]*\s*|\s*```\s*$/su', '', trim($raw)) ?? $raw;
        $raw = preg_replace(
            '/^(sure|certainly|here(\'s| is)|of course|absolutely)[^\n:]*:\s*/i',
            '',
            trim($raw)
        ) ?? $raw;
        return trim($raw, " \t\n\r\0\x0B\"");
    }

    /** @param array<mixed> $a */
    public static function json(array $a, bool $pretty = false): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }
        return json_encode($a, $flags) ?: '{}';
    }

    /** Deterministic RNG stream so a "seed" reproduces an expansion exactly. */
    public static function seedFrom(?string $seed): int
    {
        if ($seed === null || $seed === '') {
            return random_int(1, PHP_INT_MAX - 1);
        }
        if (ctype_digit($seed)) {
            return (int) $seed;
        }
        return (int) sprintf('%u', crc32($seed));
    }
}
