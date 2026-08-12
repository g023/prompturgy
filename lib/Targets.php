<?php
/**
 * Prompturgy — model target profiles + the cross-renderer transpiler.
 *
 * There is no cross-ecosystem prompt standard: a weighted, BREAK-chunked prompt
 * silently degrades on the prose-captioned renderers, and a flowing
 * natural-language paragraph under-performs on the tag-conditioned ones.
 * Prompturgy therefore stores prompts in a *canonical* form and compiles them
 * per target, which is what `compile()` below does.
 *
 * @author  g023 (github.com/g023)
 * @license MIT
 */

declare(strict_types=1);

final class Targets
{
    /**
     * Profile fields
     *   style        : 'prose'  — flowing natural language sentences
     *                  'tags'   — comma-separated keyword tokens
     *                  'hybrid' — short sentences, comma separated
     *   weights      : 'a1111' | 'inline-negative' | 'double-colon' | 'none'
     *   negative     : 'field'  — a real negative conditioning input
     *                  'inline' — expressed as negative weights in the positive
     *                  'prose'  — must be reworded into positive statements
     *                  'none'
     *   token_budget : soft comfortable ceiling (tokens)
     *   supports_break: BREAK chunking is meaningful
     *
     * @return array<string,array<string,mixed>>
     */
    public static function all(): array
    {
        if (self::$merged !== null) {
            return self::$merged;
        }
        $base = self::base();
        foreach (self::overrides() as $key => $fields) {
            if (!isset($base[$key])) {
                continue;
            }
            foreach ($fields as $k => $v) {
                if (array_key_exists($k, $base[$key]) && $k !== 'key') {
                    $base[$key][$k] = $v;
                }
            }
        }
        self::$merged = $base;
        return $base;
    }

    /** @var array<string,array<string,mixed>>|null */
    private static ?array $merged = null;

    /** @var array<string,array<string,mixed>>|null */
    private static ?array $overrides = null;

    /**
     * The operator's per-target edits, keyed by target.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function overrides(): array
    {
        if (self::$overrides !== null) {
            return self::$overrides;
        }
        $out = [];
        try {
            foreach (DB::all('SELECT key, overrides_json FROM target_profiles') as $r) {
                $j = json_decode((string) $r['overrides_json'], true);
                if (is_array($j) && $j !== []) {
                    $out[(string) $r['key']] = $j;
                }
            }
        } catch (Throwable) {
            // Pre-migration database — the shipped profiles are the whole truth.
        }
        self::$overrides = $out;
        return $out;
    }

    /** Fields an operator is allowed to override, with their coercion. */
    public const EDITABLE = [
        'label'            => 'string',
        'vendor'           => 'string',
        'style'            => 'string',
        'weights'          => 'string',
        'negative'         => 'string',
        'artist_names'     => 'string',
        'token_budget'     => 'int',
        'ideal_words'      => 'pair',
        'supports_break'   => 'bool',
        'quality_boosters' => 'bool',
        'blurb'            => 'string',
        'order'            => 'lines',
        'rules'            => 'lines',
    ];

    /**
     * Store (or clear) one target's overrides. Fields equal to the shipped
     * profile are dropped, so "reset" is just "edit it back".
     *
     * @param array<string,mixed> $fields
     */
    public static function saveOverrides(string $key, array $fields): void
    {
        $base = self::base();
        if (!isset($base[$key])) {
            throw new RuntimeException('Unknown target: ' . $key);
        }
        $clean = [];
        foreach (self::EDITABLE as $f => $type) {
            if (!array_key_exists($f, $fields)) {
                continue;
            }
            $v = match ($type) {
                'int'   => max(1, (int) $fields[$f]),
                'bool'  => (bool) $fields[$f],
                'lines' => array_values(array_filter(array_map(
                    static fn($x): string => trim((string) $x),
                    is_array($fields[$f]) ? $fields[$f] : (preg_split('/\R/', (string) $fields[$f]) ?: [])
                ), static fn(string $x): bool => $x !== '')),
                'pair'  => (static function ($raw): array {
                    $a = is_array($raw) ? array_values($raw) : [];
                    $lo = max(1, (int) ($a[0] ?? 20));
                    $hi = max($lo + 1, (int) ($a[1] ?? 80));
                    return [$lo, $hi];
                })($fields[$f]),
                default => trim((string) $fields[$f]),
            };
            if ($v !== $base[$key][$f]) {
                $clean[$f] = $v;
            }
        }

        if ($clean === []) {
            DB::run('DELETE FROM target_profiles WHERE key = :k', [':k' => $key]);
        } else {
            DB::run(
                "INSERT INTO target_profiles(key,overrides_json,updated_at)
                 VALUES(:k,:j,datetime('now'))
                 ON CONFLICT(key) DO UPDATE SET overrides_json=:j, updated_at=datetime('now')",
                [':k' => $key, ':j' => Util::json($clean)]
            );
        }
        self::$overrides = null;
        self::$merged = null;
    }

    public static function resetOverrides(string $key): void
    {
        DB::run('DELETE FROM target_profiles WHERE key = :k', [':k' => $key]);
        self::$overrides = null;
        self::$merged = null;
    }

    /**
     * The profiles exactly as shipped, before any operator edit.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function base(): array
    {
        return [
            'krea2' => [
                'key'   => 'krea2',
                'label' => 'Krea 2',
                'vendor' => 'Krea AI',
                'style' => 'prose',
                'weights' => 'inline-negative',
                'negative' => 'inline',
                'token_budget' => 320,
                'ideal_words' => [30, 90],
                'supports_break' => false,
                'quality_boosters' => false,
                'artist_names' => 'weak',
                'blurb' => 'Qwen-style natural-language captions. One or two cohesive paragraphs, subject first, camera and medium last. No separate negative field: suppress concepts with inline negative weights such as (blurry:-1.0).',
                'order' => [
                    'Main subject + pose/action',
                    'Appearance, clothing, details',
                    'Props & materials',
                    'Composition, framing, perspective',
                    'Environment & background',
                    'Lighting, palette, mood',
                    'Overall aesthetic & medium',
                ],
                'rules' => [
                    'Bind every attribute to its noun ("a woman in a red coat", never "red, woman, coat").',
                    'Drop quality-booster tags — "masterpiece, best quality, 8k" are dead tokens here.',
                    'Prefer positive framing over negation; say "matte, powdery skin" not "not shiny".',
                    'Short prompts explore; dense scene-graph prompts control.',
                ],
            ],
            'zimage' => [
                'key'   => 'zimage',
                'label' => 'Z-Image Turbo',
                'vendor' => 'Tongyi-MAI',
                'style' => 'prose',
                'weights' => 'none',
                'negative' => 'prose',
                'token_budget' => 220,
                'ideal_words' => [20, 70],
                'supports_break' => false,
                'quality_boosters' => false,
                'artist_names' => 'weak',
                'blurb' => 'Distilled few-step model running at very low CFG, so the negative branch is effectively inert. Everything you want must be stated positively in clean natural language. Bilingual (EN/CN) and unusually strong at legible text rendering.',
                'order' => [
                    'Subject & action',
                    'Key visual attributes',
                    'Setting',
                    'Lighting & mood',
                    'Style / medium',
                    'Any rendered text in quotes',
                ],
                'rules' => [
                    'Low-CFG distillation means negative prompts do almost nothing — rewrite them as positives.',
                    'Put text-to-render inside quotation marks for the best glyph fidelity.',
                    'Avoid weight syntax entirely; it is not parsed.',
                    'Keep it concise — long tag piles dilute adherence.',
                ],
            ],
            'flux' => [
                'key'   => 'flux',
                'label' => 'FLUX.1',
                'vendor' => 'Black Forest Labs',
                'style' => 'prose',
                'weights' => 'none',
                'negative' => 'prose',
                'token_budget' => 512,
                'ideal_words' => [25, 110],
                'supports_break' => false,
                'quality_boosters' => false,
                'artist_names' => 'weak',
                'blurb' => 'T5 text encoder, no 77-token wall, guidance-distilled so there is no true negative branch. Write descriptive sentences; it rewards grammar, not tags.',
                'order' => [
                    'Scene sentence (subject + action + place)',
                    'Detail sentences',
                    'Camera & optics',
                    'Lighting',
                    'Style statement',
                ],
                'rules' => [
                    'Write in complete sentences — FLUX parses grammar.',
                    'Spatial words ("to the left of", "behind") are honoured reliably.',
                    'No negative prompt: express exclusions as positive alternatives.',
                ],
            ],
            'sdxl' => [
                'key'   => 'sdxl',
                'label' => 'SDXL / SD 1.5',
                'vendor' => 'Stability AI',
                'style' => 'tags',
                'weights' => 'a1111',
                'negative' => 'field',
                'token_budget' => 225,
                'ideal_words' => [15, 75],
                'supports_break' => true,
                'quality_boosters' => true,
                'artist_names' => 'strong',
                'blurb' => 'CLIP encoders in 77-token chunks. Comma-separated tags, front-loaded by importance, (attention:1.2) weighting, BREAK to split chunks, and a genuinely powerful negative prompt.',
                'order' => [
                    'Quality / medium tags',
                    'Subject',
                    'Subject detail',
                    'Environment',
                    'Lighting',
                    'Camera & lens',
                    'Style & artist',
                ],
                'rules' => [
                    'Front-load: the first tokens carry the most weight.',
                    'Use (token:1.1)–(token:1.4) for emphasis; above 1.5 tends to burn.',
                    'Use BREAK to keep a concept inside one 75-token chunk.',
                    'A strong negative prompt is not optional here.',
                ],
            ],
            'midjourney' => [
                'key'   => 'midjourney',
                'label' => 'Midjourney v7',
                'vendor' => 'Midjourney',
                'style' => 'hybrid',
                'weights' => 'double-colon',
                'negative' => 'param',
                'token_budget' => 200,
                'ideal_words' => [10, 60],
                'supports_break' => false,
                'quality_boosters' => false,
                'artist_names' => 'medium',
                'blurb' => 'Short evocative phrasing plus trailing parameters. Emphasis uses token::2 multipliers; exclusions go through --no. Aspect ratio, stylize and chaos live as flags at the end.',
                'order' => [
                    'Subject phrase',
                    'Descriptors',
                    'Style / medium',
                    'Lighting & mood',
                    '--parameters',
                ],
                'rules' => [
                    'Be evocative and compact; MJ fills in the rest.',
                    'Exclusions become "--no item, item".',
                    'Emphasis is "concept::2", de-emphasis "concept::0.5".',
                    'Append --ar, --stylize, --chaos rather than describing them in prose.',
                ],
            ],
            'nanobanana' => [
                'key'   => 'nanobanana',
                'label' => 'Nano Banana / Gemini Image',
                'vendor' => 'Google',
                'style' => 'prose',
                'weights' => 'none',
                'negative' => 'prose',
                'token_budget' => 480,
                'ideal_words' => [25, 120],
                'supports_break' => false,
                'quality_boosters' => false,
                'artist_names' => 'weak',
                'blurb' => 'Conversational, instruction-following model. Describe the scene the way you would brief a photographer, including what should NOT change during an edit. Excellent at text and at multi-turn editing.',
                'order' => [
                    'What the image is (one sentence)',
                    'Subject & wardrobe',
                    'Setting & props',
                    'Camera & lighting brief',
                    'Style & mood',
                    'Explicit constraints',
                ],
                'rules' => [
                    'Address the model like a brief: "Create a photorealistic image of…".',
                    'State constraints positively and explicitly.',
                    'For edits, name exactly what must stay identical.',
                ],
            ],
            'generic' => [
                'key'   => 'generic',
                'label' => 'Generic / Portable',
                'vendor' => '',
                'style' => 'hybrid',
                'weights' => 'a1111',
                'negative' => 'field',
                'token_budget' => 260,
                'ideal_words' => [20, 80],
                'supports_break' => false,
                'quality_boosters' => false,
                'artist_names' => 'medium',
                'blurb' => 'A portable middle ground: short comma-separated clauses that read as language. Survives translation to any renderer.',
                'order' => [
                    'Subject', 'Detail', 'Environment', 'Lighting', 'Camera', 'Style',
                ],
                'rules' => [
                    'Stay renderer-neutral: no vendor-specific flags.',
                    'Keep clauses short enough to reorder without breaking sense.',
                ],
            ],
        ];
    }

    /** @return array<string,mixed> */
    public static function get(string $key): array
    {
        $all = self::all();
        return $all[$key] ?? $all['generic'];
    }

    public static function exists(string $key): bool
    {
        return isset(self::all()[$key]);
    }

    /**
     * Compile a canonical prompt for a specific renderer.
     *
     * @param array<string,mixed> $params optional render params (ar, stylize, chaos…)
     * @return array{positive:string,negative:string,notes:array<int,string>,target:string}
     */
    public static function compile(string $positive, string $negative, string $target, array $params = []): array
    {
        $p = self::get($target);
        $notes = [];
        $pos = trim($positive);
        $neg = trim($negative);

        // --- weighting syntax ------------------------------------------------
        if ($p['weights'] === 'none') {
            $stripped = self::stripWeights($pos);
            if ($stripped !== $pos) {
                $notes[] = 'Removed attention weights — ' . $p['label'] . ' does not parse them.';
                $pos = $stripped;
            }
        } elseif ($p['weights'] === 'double-colon') {
            $conv = self::weightsToMidjourney($pos);
            if ($conv !== $pos) {
                $notes[] = 'Converted (token:1.2) weights to Midjourney token::1.2 form.';
                $pos = $conv;
            }
        }

        // --- BREAK -----------------------------------------------------------
        if (!$p['supports_break'] && stripos($pos, 'BREAK') !== false) {
            $pos = (string) preg_replace('/\s*\bBREAK\b\s*/u', ', ', $pos);
            $notes[] = 'BREAK removed — only CLIP-chunked renderers use it.';
        }

        // --- negative handling ----------------------------------------------
        switch ($p['negative']) {
            case 'field':
                break; // keep as-is

            case 'inline':
                if ($neg !== '') {
                    $inline = self::negativeToInlineWeights($neg);
                    $pos = $pos . ($pos !== '' ? ', ' : '') . $inline;
                    $notes[] = 'Krea 2 has no negative field: folded exclusions into the prompt as negative weights.';
                    $neg = '';
                }
                break;

            case 'param':
                if ($neg !== '') {
                    $items = array_map([Util::class, 'bareToken'], Util::splitTokens($neg));
                    $items = array_values(array_unique(array_filter($items)));
                    $params['no'] = implode(', ', array_slice($items, 0, 12));
                    $notes[] = 'Negative prompt converted to a --no parameter.';
                    $neg = '';
                }
                break;

            case 'prose':
            case 'none':
            default:
                if ($neg !== '') {
                    $notes[] = 'This model runs without an effective negative branch — '
                        . 'the negative prompt is kept for reference but will not be sent. '
                        . 'Use "Rewrite negatives as positives" to fold it in.';
                }
                break;
        }

        // --- parameter tail (Midjourney) -------------------------------------
        if ($target === 'midjourney') {
            $tail = [];
            if (!empty($params['no'])) {
                $tail[] = '--no ' . $params['no'];
            }
            if (!empty($params['ar'])) {
                $tail[] = '--ar ' . $params['ar'];
            }
            if (isset($params['stylize']) && $params['stylize'] !== '') {
                $tail[] = '--stylize ' . $params['stylize'];
            }
            if (isset($params['chaos']) && $params['chaos'] !== '') {
                $tail[] = '--chaos ' . $params['chaos'];
            }
            if ($tail) {
                $pos = rtrim($pos, " ,\t\n") . ' ' . implode(' ', $tail);
            }
        }

        // --- quality boosters -------------------------------------------------
        if (!$p['quality_boosters']) {
            $cleaned = self::stripBoosters($pos);
            if ($cleaned !== $pos) {
                $notes[] = 'Stripped dead quality-booster tags (masterpiece / best quality / 8k).';
                $pos = $cleaned;
            }
        }

        $pos = self::tidy($pos);
        $neg = self::tidy($neg);

        $budget = (int) $p['token_budget'];
        $est = Util::estimateTokens($pos);
        if ($est > $budget) {
            $notes[] = "Prompt is ~{$est} tokens, over {$p['label']}'s comfortable budget of {$budget}.";
        }

        return ['positive' => $pos, 'negative' => $neg, 'notes' => $notes, 'target' => $p['key']];
    }

    public static function stripWeights(string $s): string
    {
        // (token:1.3) -> token   |  ((token)) -> token  |  [token] -> token
        $prev = null;
        while ($prev !== $s) {
            $prev = $s;
            $s = (string) preg_replace('/\(([^()]*?):\s*-?\d*\.?\d+\s*\)/u', '$1', $s);
            $s = (string) preg_replace('/\(([^()]*)\)/u', '$1', $s);
            $s = (string) preg_replace('/\[([^\[\]]*)\]/u', '$1', $s);
        }
        return $s;
    }

    public static function weightsToMidjourney(string $s): string
    {
        return (string) preg_replace_callback(
            '/\(([^()]*?):\s*(-?\d*\.?\d+)\s*\)/u',
            static fn(array $m): string => trim($m[1]) . '::' . rtrim(rtrim($m[2], '0'), '.'),
            $s
        );
    }

    /** Turn "blurry, extra fingers" into "(blurry:-1.0), (extra fingers:-1.0)". */
    public static function negativeToInlineWeights(string $neg, float $w = -1.0): string
    {
        $out = [];
        foreach (Util::splitTokens($neg) as $t) {
            $bare = Util::bareToken($t);
            if ($bare === '') {
                continue;
            }
            $out[] = '(' . $bare . ':' . number_format($w, 1) . ')';
        }
        return implode(', ', array_slice($out, 0, 24));
    }

    public static function stripBoosters(string $s): string
    {
        $dead = [
            'masterpiece', 'best quality', 'high quality', 'highest quality', 'ultra quality',
            '8k', '8k uhd', '4k', 'uhd', 'hd', 'absurdres', 'highres', 'ultra detailed',
            'extremely detailed', 'award winning', 'trending on artstation', 'very detailed',
            'super detailed', 'ultra realistic', 'hyper detailed', 'intricate details',
        ];
        $tokens = Util::splitTokens($s);
        if (count($tokens) < 2) {
            return $s;
        }
        $keep = [];
        foreach ($tokens as $t) {
            if (!in_array(Util::bareToken($t), $dead, true)) {
                $keep[] = $t;
            }
        }
        return $keep ? implode(', ', $keep) : $s;
    }

    public static function tidy(string $s): string
    {
        $s = (string) preg_replace('/[ \t]+/u', ' ', $s);
        $s = (string) preg_replace('/\s*,\s*/u', ', ', $s);
        $s = (string) preg_replace('/(,\s*){2,}/u', ', ', $s);
        $s = (string) preg_replace('/\s+([.!?])/u', '$1', $s);
        $s = (string) preg_replace('/\n{3,}/u', "\n\n", $s);
        return trim($s, " ,\t\n\r");
    }

    /**
     * Split a tag prompt into <=75-token chunks joined by BREAK (SDXL/SD1.5).
     */
    public static function autoBreak(string $s, int $chunk = 72): string
    {
        $tokens = Util::splitTokens(str_ireplace('BREAK', ',', $s));
        $out = [];
        $cur = [];
        $count = 0;
        foreach ($tokens as $t) {
            $c = Util::estimateTokens($t) + 1;
            if ($count + $c > $chunk && $cur) {
                $out[] = implode(', ', $cur);
                $cur = [];
                $count = 0;
            }
            $cur[] = $t;
            $count += $c;
        }
        if ($cur) {
            $out[] = implode(', ', $cur);
        }
        return implode("\nBREAK\n", $out);
    }
}
