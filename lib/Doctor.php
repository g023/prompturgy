<?php
/**
 * Prompturgy — the Prompt Doctor.
 *
 * A deterministic, zero-LLM static analyser for image prompts. Prompt quality is
 * usually recorded as a single vote rather than as dimensions; Prompturgy scores
 * it as a structured rubric instead. The Doctor covers the objectively checkable
 * half of that rubric (token economy, portability, structural coverage, hygiene, target fit)
 * and leaves the subjective half (aesthetic, novelty, adherence) to the LLM
 * rater. Together they produce a blended quality score.
 *
 * It runs instantly, offline, and on every keystroke.
 *
 * @author  g023 (github.com/g023)
 * @license MIT
 */

declare(strict_types=1);

final class Doctor
{
    /**
     * @return array{
     *   score:float, dims:array<string,float>, issues:array<int,array<string,string>>,
     *   coverage:array<string,bool>, stats:array<string,mixed>
     * }
     */
    public static function analyse(string $positive, string $negative = '', string $target = 'generic'): array
    {
        $p = Targets::get($target);
        $issues = [];

        $posRaw = trim($positive);
        // Analyse the *literal* text with dynamic syntax neutralised, so a
        // template is judged on its skeleton rather than its braces.
        $pos = self::flatten($posRaw);
        $neg = self::flatten(trim($negative));

        $tokens = Util::splitTokens($pos);
        $bare = array_map([Util::class, 'bareToken'], $tokens);
        $words = preg_split('/\s+/u', $pos, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $wordCount = count($words);
        $tokenEst = Util::estimateTokens($pos);
        $lower = mb_strtolower($pos);

        // ------------------------------------------------------------------
        // 1. Emptiness
        // ------------------------------------------------------------------
        if ($pos === '') {
            return [
                'score' => 0.0,
                'dims' => ['token_economy' => 0, 'portability' => 0, 'structure' => 0, 'hygiene' => 0, 'target_fit' => 0],
                'issues' => [['severity' => 'error', 'code' => 'empty', 'message' => 'The prompt is empty.', 'fix' => '']],
                'coverage' => array_map(static fn() => false, Lexicon::coverageProbes()),
                'stats' => ['words' => 0, 'tokens' => 0, 'clauses' => 0],
            ];
        }

        // ------------------------------------------------------------------
        // 2. Length / token economy
        // ------------------------------------------------------------------
        [$idealLo, $idealHi] = $p['ideal_words'];
        $budget = (int) $p['token_budget'];
        $economy = 10.0;

        if ($tokenEst > $budget) {
            $over = $tokenEst - $budget;
            $economy -= min(6.0, $over / max(1, $budget) * 12);
            $issues[] = self::issue('warn', 'over_budget',
                "~{$tokenEst} tokens exceeds {$p['label']}'s comfortable budget of {$budget}.",
                'Cut filler clauses, or split the concept across two prompts.');
        }
        if ($wordCount < $idealLo) {
            $economy -= min(4.0, ($idealLo - $wordCount) / max(1, $idealLo) * 6);
            $issues[] = self::issue('info', 'too_short',
                "{$wordCount} words is below {$p['label']}'s control range of {$idealLo}–{$idealHi}.",
                'Short prompts explore; add subject detail, lighting and camera to control the result.');
        } elseif ($wordCount > $idealHi * 1.6) {
            $economy -= 2.0;
            $issues[] = self::issue('info', 'very_long',
                "{$wordCount} words is well past {$p['label']}'s sweet spot ({$idealLo}–{$idealHi}).",
                'Every clause should bind an attribute to a noun; drop anything that does not.');
        }

        // ------------------------------------------------------------------
        // 3. Hygiene: duplicates, conflicts, filler, negation-in-positive
        // ------------------------------------------------------------------
        $hygiene = 10.0;

        $seen = [];
        $dupes = [];
        foreach ($bare as $t) {
            if ($t === '') {
                continue;
            }
            if (isset($seen[$t])) {
                $dupes[$t] = true;
            }
            $seen[$t] = true;
        }
        if ($dupes) {
            $hygiene -= min(3.0, count($dupes) * 0.8);
            $issues[] = self::issue('warn', 'duplicate_tokens',
                'Repeated clause(s): ' . implode(', ', array_slice(array_keys($dupes), 0, 6)) . '.',
                'Duplicates waste tokens and can over-weight a concept unintentionally.');
        }

        foreach (Lexicon::conflicts() as [$aList, $bList, $label]) {
            $a = self::firstHit($lower, $aList);
            $b = self::firstHit($lower, $bList);
            if ($a !== null && $b !== null) {
                $hygiene -= 1.6;
                $issues[] = self::issue('warn', 'conflict',
                    "Conflicting {$label}: \"{$a}\" versus \"{$b}\".",
                    'The renderer will silently pick one. Keep the one you actually want.');
            }
        }

        $vagueHits = [];
        foreach (Lexicon::vagueWords() as $v) {
            if (preg_match('/\b' . preg_quote($v, '/') . '\b/u', $lower)) {
                $vagueHits[] = $v;
            }
        }
        if ($vagueHits) {
            $hygiene -= min(3.0, count($vagueHits) * 0.6);
            $issues[] = self::issue('info', 'vague',
                'Low-information words: ' . implode(', ', array_slice($vagueHits, 0, 8)) . '.',
                'Replace with something the model can draw — "amber rim light" beats "beautiful lighting".');
        }

        // How much of the prompt is filler? A handful of boosters is noise; a
        // prompt that is *mostly* boosters describes no image at all, and that
        // is a structural failure, not a stylistic one.
        $fillerWords = 0;
        foreach ($vagueHits as $v) {
            $fillerWords += count(preg_split('/\s+/u', $v) ?: []) * (int) preg_match_all('/\b' . preg_quote($v, '/') . '\b/u', $lower);
        }
        $fillerRatio = $wordCount > 0 ? min(1.0, $fillerWords / $wordCount) : 0.0;
        if ($fillerRatio >= 0.30) {
            $hygiene -= 4.0;
            $issues[] = self::issue('error', 'filler_prompt',
                round($fillerRatio * 100) . '% of this prompt is quality boilerplate rather than description.',
                'Delete every booster and write one clause each for subject, light, camera and mood. The image lives in those four.');
        } elseif ($fillerRatio >= 0.15) {
            $hygiene -= 2.0;
            $issues[] = self::issue('warn', 'filler_heavy',
                round($fillerRatio * 100) . '% of the words are boilerplate that no modern model conditions on.',
                'Trade them for concrete nouns — the token budget is better spent on the image.');
        }

        if (preg_match_all('/\b(no|not|without|avoid|never|don\'t|excluding)\s+\w+/iu', $pos, $m)) {
            $hygiene -= min(2.0, count($m[0]) * 0.7);
            $issues[] = self::issue('warn', 'negation_in_positive',
                'Negation inside the positive prompt: "' . implode('", "', array_slice($m[0], 0, 4)) . '".',
                'Diffusion models do not reliably parse negation. State the positive alternative, or move it to the negative prompt.');
        }

        // ------------------------------------------------------------------
        // 4. Structure / coverage
        // ------------------------------------------------------------------
        $coverage = [];
        foreach (Lexicon::coverageProbes() as $bucket => $probes) {
            $coverage[$bucket] = self::firstHit($lower, $probes) !== null;
        }
        // Buckets are weighted: subject and light carry the image, colour and
        // mood only tint it. See Lexicon::coverageWeights().
        $weights = Lexicon::coverageWeights();
        $earned = 0.0;
        $possible = 0.0;
        foreach ($coverage as $bucket => $hit) {
            $w = (float) ($weights[$bucket] ?? 1.0 / max(1, count($coverage)));
            $possible += $w;
            if ($hit) {
                $earned += $w;
            }
        }
        $structure = 10.0 * ($possible > 0 ? $earned / $possible : 0.0);
        // Coverage probes can be satisfied by a booster that merely name-drops
        // an axis ("golden hour", "cinematic"). Discount structure by how much
        // of the prompt turned out to be filler, so name-dropping earns little.
        if ($fillerRatio > 0.15) {
            $structure *= max(0.25, 1.0 - $fillerRatio * 1.4);
        }

        $missing = array_keys(array_filter($coverage, static fn(bool $v): bool => !$v));
        // Very short exploratory prompts are allowed to be sparse.
        if ($missing && $wordCount >= $idealLo) {
            $issues[] = self::issue('info', 'coverage',
                'Nothing said about: ' . implode(', ', $missing) . '.',
                'Adding one clause per missing axis is the single highest-yield edit for control.');
        }

        // ------------------------------------------------------------------
        // 5. Target fit / portability
        // ------------------------------------------------------------------
        $fit = 10.0;
        $portability = 10.0;

        $hasWeights = (bool) preg_match('/\([^()]*:\s*-?\d*\.?\d+\s*\)/u', $posRaw);
        $hasBreak = (bool) preg_match('/\bBREAK\b/u', $posRaw);
        $hasMjFlags = (bool) preg_match('/\s--(ar|no|stylize|chaos|v|q|seed)\b/u', $posRaw);

        if ($hasWeights && $p['weights'] === 'none') {
            $fit -= 2.5;
            $issues[] = self::issue('warn', 'weights_unsupported',
                "{$p['label']} does not parse (token:weight) syntax — those parentheses become literal text.",
                'Compile to this target to strip them automatically.');
        }
        if ($hasBreak && !$p['supports_break']) {
            $fit -= 1.5;
            $issues[] = self::issue('warn', 'break_unsupported',
                "BREAK has no meaning on {$p['label']}.",
                'Only CLIP-chunked renderers (SD 1.5 / SDXL) use it.');
        }
        if ($hasMjFlags && $target !== 'midjourney') {
            $fit -= 2.0;
            $portability -= 2.0;
            $issues[] = self::issue('warn', 'mj_flags',
                'Midjourney parameters (--ar, --no…) will be read as literal text here.',
                'Move them into the render parameters panel.');
        }

        // heavy weights
        if (preg_match_all('/\([^()]*:\s*(\d*\.?\d+)\s*\)/u', $posRaw, $m)) {
            foreach ($m[1] as $w) {
                if ((float) $w > 1.5) {
                    $fit -= 1.0;
                    $issues[] = self::issue('info', 'weight_too_high',
                        "Weight {$w} is aggressive; above ~1.5 concepts tend to burn and bleed.",
                        'Try 1.15–1.35 first.');
                    break;
                }
            }
        }

        // prose vs tags mismatch
        $commaDensity = $wordCount > 0 ? count($tokens) / max(1, $wordCount) : 0;
        $avgClauseWords = count($tokens) > 0 ? $wordCount / count($tokens) : $wordCount;
        if ($p['style'] === 'prose' && $avgClauseWords < 2.6 && count($tokens) >= 6) {
            $fit -= 2.5;
            $issues[] = self::issue('warn', 'tag_soup',
                "{$p['label']} was captioned on natural language, but this reads as tag soup.",
                'Bind attributes to nouns: "a woman in a red coat", not "red, woman, coat".');
        }
        if ($p['style'] === 'tags' && $commaDensity < 0.08 && $wordCount > 25) {
            $fit -= 1.5;
            $issues[] = self::issue('info', 'prose_on_tag_model',
                "{$p['label']} responds better to comma-separated, front-loaded tags than to long prose.",
                'Compile to this target, or split the sentence into weighted clauses.');
        }

        if (!$p['quality_boosters'] && preg_match('/\b(masterpiece|best quality|8k|4k uhd|absurdres|highres)\b/iu', $lower)) {
            $fit -= 1.0;
            $issues[] = self::issue('info', 'dead_boosters',
                'Quality-booster tags are dead tokens on this model and slightly dilute adherence.',
                'Remove them; describe the medium instead ("editorial photograph on medium format film").');
        }

        // ------------------------------------------------------------------
        // 6. Negative prompt handling
        // ------------------------------------------------------------------
        if ($p['negative'] === 'field' && $neg === '') {
            $fit -= 1.0;
            $issues[] = self::issue('info', 'no_negative',
                "{$p['label']} has a genuinely powerful negative branch and it is empty.",
                'Apply a negative preset from the library — it is half the quality equation.');
        }
        if (in_array($p['negative'], ['prose', 'none'], true) && $neg !== '') {
            $issues[] = self::issue('info', 'negative_inert',
                "{$p['label']} runs with no effective negative branch, so this negative prompt will be ignored.",
                'Use "Fold negatives into positives" to restate them as positive description.');
        }
        if ($p['negative'] === 'inline' && $neg !== '') {
            $issues[] = self::issue('info', 'negative_inline',
                "{$p['label']} has no negative field; compiling folds these into the prompt as (concept:-1.0) weights.",
                '');
        }

        // ------------------------------------------------------------------
        // 7. Syntax integrity
        // ------------------------------------------------------------------
        if (substr_count($posRaw, '{') !== substr_count($posRaw, '}')) {
            $issues[] = self::issue('error', 'unbalanced_braces',
                'Unbalanced { } in the template — dynamic expansion will misbehave.', '');
            $hygiene -= 2.0;
        }
        $openParen = substr_count($posRaw, '(') - substr_count($posRaw, '\\(');
        $closeParen = substr_count($posRaw, ')') - substr_count($posRaw, '\\)');
        if ($openParen !== $closeParen) {
            $issues[] = self::issue('error', 'unbalanced_parens',
                'Unbalanced parentheses — weighting will not parse.', '');
            $hygiene -= 2.0;
        }

        // Unknown wildcards
        $refs = PromptEngine::wildcardRefs($posRaw . ' ' . $negative);
        if ($refs) {
            $known = [];
            foreach (DB::all('SELECT name FROM wildcards') as $r) {
                $known[strtolower((string) $r['name'])] = true;
            }
            $missingWc = [];
            foreach ($refs as $r) {
                if (str_contains($r, '*')) {
                    continue;
                }
                if (!isset($known[strtolower($r)])) {
                    $missingWc[] = $r;
                }
            }
            if ($missingWc) {
                $issues[] = self::issue('error', 'unknown_wildcard',
                    'Undefined wildcard(s): __' . implode('__, __', $missingWc) . '__.',
                    'Create them under Wildcards, or the literal text will end up in your prompt.');
                $hygiene -= 1.5;
            }
        }

        // Rendered-text hint
        if (preg_match('/\b(text|sign|label|logo|title|caption|word|lettering)\b/iu', $lower)
            && !preg_match('/["“”\']/u', $pos)) {
            $issues[] = self::issue('info', 'unquoted_text',
                'Asking for rendered text without quoting it.',
                'Put the exact string in quotes — "OPEN LATE" — for far better glyph fidelity.');
        }

        // ------------------------------------------------------------------
        // Scoring
        // ------------------------------------------------------------------
        $dims = [
            'token_economy' => Util::clamp($economy, 0, 10),
            'portability'   => Util::clamp($portability - ($hasWeights ? 1.0 : 0) - ($hasBreak ? 1.0 : 0), 0, 10),
            'structure'     => Util::clamp($structure, 0, 10),
            'hygiene'       => Util::clamp($hygiene, 0, 10),
            'target_fit'    => Util::clamp($fit, 0, 10),
        ];

        $score = $dims['structure'] * 0.30
               + $dims['target_fit'] * 0.28
               + $dims['hygiene'] * 0.24
               + $dims['token_economy'] * 0.12
               + $dims['portability'] * 0.06;

        usort($issues, static function (array $a, array $b): int {
            $rank = ['error' => 0, 'warn' => 1, 'info' => 2];
            return ($rank[$a['severity']] ?? 3) <=> ($rank[$b['severity']] ?? 3);
        });

        return [
            'score'    => round(Util::clamp($score, 0, 10), 2),
            'dims'     => array_map(static fn(float $v): float => round($v, 2), $dims),
            'issues'   => $issues,
            'coverage' => $coverage,
            'stats'    => [
                'words'      => $wordCount,
                'tokens'     => $tokenEst,
                'clauses'    => count($tokens),
                'chars'      => mb_strlen($pos),
                'budget'     => $budget,
                'ideal'      => [$idealLo, $idealHi],
                'neg_tokens' => Util::estimateTokens($neg),
                'dynamic'    => PromptEngine::isDynamic($posRaw),
            ],
        ];
    }

    /** Replace dynamic syntax with representative literal text for analysis. */
    private static function flatten(string $s): string
    {
        $s = PromptEngine::stripComments($s);
        $s = (string) preg_replace('/\$\{[^}]*\}/u', '', $s);
        $s = (string) preg_replace('/\{\{\s*([^}]+?)\s*\}\}/u', '$1', $s);
        // {2$$ and $$a|b} -> a
        $prev = null;
        $guard = 0;
        while ($prev !== $s && $guard++ < 8) {
            $prev = $s;
            $s = (string) preg_replace_callback('/\{([^{}]*)\}/u', static function (array $m): string {
                $inner = $m[1];
                $inner = (string) preg_replace('/^\s*\d*\s*-?\s*\d*\s*\$\$(.*?\$\$)?/u', '', $inner);
                $alts = explode('|', $inner);
                $first = (string) preg_replace('/^\s*\d*\.?\d*\s*::/u', '', $alts[0]);
                return trim($first);
            }, $s);
        }
        $s = (string) preg_replace('/__([A-Za-z0-9_\-\/*.]+)__/u', '$1', $s);
        return Targets::tidy(str_replace('_', ' ', $s));
    }

    private static function firstHit(string $haystack, array $needles): ?string
    {
        foreach ($needles as $n) {
            if (str_contains($haystack, $n)) {
                return trim($n);
            }
        }
        return null;
    }

    /** @return array<string,string> */
    private static function issue(string $sev, string $code, string $msg, string $fix): array
    {
        return ['severity' => $sev, 'code' => $code, 'message' => $msg, 'fix' => $fix];
    }
}
