<?php
/**
 * Prompturgy — the Conjurer.
 *
 * Every "magic" operation lives here: enhance, conjure, rate, tag, critique,
 * variations, blend, retarget, and negative-prompt authoring. Each one is
 * target-aware — the system prompt is assembled from the Targets profile, so
 * the model is told what Krea 2 actually wants before it rewrites anything.
 *
 * All operations use JSON-schema structured output, which is what makes small
 * local models (2B-class) reliable enough to be useful here.
 *
 * @author  g023 (github.com/g023)
 * @license MIT
 */

declare(strict_types=1);

final class Conjurer
{
    // -----------------------------------------------------------------------
    // System prompt assembly
    // -----------------------------------------------------------------------

    /**
     * The system prompt actually sent to the model.
     *
     * Three layers, most specific first:
     *   1. `$override` — a system prompt stored on the prompt being worked on.
     *   2. `system_template` — the operator's system-wide replacement.
     *   3. the generated default below.
     *
     * Layers 1 and 2 are templates, not literals: they may embed {{default}}
     * and the other tokens listed in `systemTokens()`, so an operator can add a
     * paragraph to the shipped prompt without having to maintain a copy of it.
     */
    public static function systemFor(string $target, string $role = 'author', ?string $override = null): string
    {
        $tpl = trim((string) ($override ?? ''));
        if ($tpl === '') {
            $tpl = trim(Settings::str('system_template'));
        }
        if ($tpl === '') {
            return self::defaultSystem($target, $role);
        }
        return self::expandSystem($tpl, $target, $role);
    }

    /**
     * Substitute {{tokens}} in a system-prompt template.
     *
     * Unknown tokens are left alone rather than blanked — an operator writing
     * about {{braces}} in their instructions should see them come out intact.
     */
    public static function expandSystem(string $tpl, string $target, string $role = 'author'): string
    {
        $vals = self::systemTokenValues($target, $role);
        $out = preg_replace_callback(
            '/\{\{\s*([a-z_]+)\s*\}\}/i',
            static fn(array $m): string => array_key_exists(strtolower($m[1]), $vals)
                ? $vals[strtolower($m[1])]
                : $m[0],
            $tpl
        );
        return trim((string) ($out ?? $tpl));
    }

    /**
     * The tokens a template may use, with a one-line description each. The UI
     * renders this list, so adding a token here is enough to document it.
     *
     * @return array<string,string>
     */
    public static function systemTokens(): array
    {
        return [
            'default'      => 'The entire generated default system prompt.',
            'target'       => 'The target key, e.g. krea2.',
            'target_label' => 'The target\'s display name, e.g. Krea 2.',
            'target_blurb' => 'The one-paragraph description of how the target wants prompts.',
            'target_order' => 'The numbered ordering the target expects.',
            'target_rules' => 'The target\'s hard rules, one per line.',
            'persona'      => 'The default sensibility from Settings.',
            'extra'        => 'The operator instructions from Settings.',
            'role'         => 'author or critic, depending on the operation.',
        ];
    }

    /** @return array<string,string> */
    private static function systemTokenValues(string $target, string $role): array
    {
        $p = Targets::get($target);
        $order = [];
        foreach ($p['order'] as $i => $step) {
            $order[] = '  ' . ($i + 1) . '. ' . $step;
        }
        $rules = [];
        foreach ($p['rules'] as $r) {
            $rules[] = '  - ' . $r;
        }

        return [
            'default'      => self::defaultSystem($target, $role),
            'target'       => (string) $p['key'],
            'target_label' => (string) $p['label'],
            'target_blurb' => (string) $p['blurb'],
            'target_order' => implode("\n", $order),
            'target_rules' => implode("\n", $rules),
            'persona'      => Settings::str('style_persona'),
            'extra'        => trim(Settings::str('system_extra')),
            'role'         => $role,
        ];
    }

    /** The shipped system prompt, assembled from the target profile. */
    public static function defaultSystem(string $target, string $role = 'author'): string
    {
        $p = Targets::get($target);
        $persona = Settings::str('style_persona');
        $extra = trim(Settings::str('system_extra'));

        $lines = [];
        $lines[] = 'You are the Prompturgy Conjurer, an expert prompt engineer for AI image generators.';
        if ($persona !== '' && $role === 'author') {
            $lines[] = 'Your default sensibility is that of a ' . $persona . '.';
        }
        $lines[] = '';
        $lines[] = 'TARGET MODEL: ' . $p['label'] . ($p['vendor'] !== '' ? ' (' . $p['vendor'] . ')' : '');
        $lines[] = $p['blurb'];
        $lines[] = '';
        $lines[] = 'How this model wants a prompt ordered:';
        foreach ($p['order'] as $i => $step) {
            $lines[] = '  ' . ($i + 1) . '. ' . $step;
        }
        $lines[] = '';
        $lines[] = 'Hard rules for this model:';
        foreach ($p['rules'] as $r) {
            $lines[] = '  - ' . $r;
        }
        $lines[] = '  - Prompt style: ' . match ($p['style']) {
            'prose'  => 'flowing natural language, complete descriptive clauses',
            'tags'   => 'comma-separated keyword tags, most important first',
            default  => 'short comma-separated descriptive clauses',
        } . '.';
        $lines[] = '  - Aim for roughly ' . $p['ideal_words'][0] . '-' . $p['ideal_words'][1]
            . ' words; never exceed ~' . $p['token_budget'] . ' tokens.';
        $lines[] = '  - Attention weights: ' . match ($p['weights']) {
            'a1111'           => 'use (concept:1.2) sparingly, 1.15-1.35 only',
            'inline-negative' => 'you may suppress with (concept:-1.0); no positive weights',
            'double-colon'    => 'use concept::2 form',
            default           => 'never use any weight syntax',
        } . '.';
        $lines[] = '  - Negative prompt: ' . match ($p['negative']) {
            'field'  => 'this model has a real, powerful negative branch — write a good one',
            'inline' => 'no negative field exists; suppression is folded into the prompt',
            'param'  => 'exclusions are expressed as a --no parameter',
            default  => 'this model has no effective negative branch; state everything positively',
        } . '.';
        $lines[] = '';
        $lines[] = 'Universal craft rules:';
        $lines[] = '  - Bind every adjective to the noun it modifies.';
        $lines[] = '  - Prefer concrete, drawable specifics over evaluative words like "beautiful" or "stunning".';
        $lines[] = '  - Never invent camera gear or artist names that do not exist.';
        $lines[] = '  - Preserve the user\'s subject and intent absolutely. Enrich; do not replace.';
        $lines[] = '  - Preserve any {dynamic|syntax}, __wildcards__ and {{slots}} exactly as written.';
        if ($extra !== '') {
            $lines[] = '';
            $lines[] = 'Operator instructions: ' . $extra;
        }
        $lines[] = '';
        $lines[] = 'Reply with JSON only. No prose, no markdown fences, no commentary.';

        return implode("\n", $lines);
    }

    // -----------------------------------------------------------------------
    // Cache framing
    // -----------------------------------------------------------------------

    /**
     * Assemble a user message stable-part-first.
     *
     * DeepSeek V4 Flash caches by *prefix*: a request whose opening bytes match
     * an earlier one is billed at a fraction of the price for the shared span,
     * and the match is byte-exact and stops at the first difference. So the
     * ordering of a prompt is not only a matter of readability — anything
     * invariant that sits behind something variable is a cache hit thrown away.
     *
     * Each operation therefore hands over two lists. `$stable` is everything
     * that is the same on every call of this kind for this target: the task
     * statement, the rubric, the rules, the instruction about what to return.
     * `$volatile` is what the operator actually typed and anything derived from
     * it. Written this way, ten rewrites in a row share their whole opening.
     *
     * The system prompt is a prefix of the same span and is already stable per
     * target, which is why it is assembled from the target profile rather than
     * carrying anything per-request.
     *
     * @param array<int,string> $stable
     * @param array<int,string> $volatile
     */
    public static function cacheFrame(array $stable, array $volatile): string
    {
        $clean = static fn(array $parts): array => array_values(array_filter(
            array_map(static fn(string $s): string => trim($s), $parts),
            static fn(string $s): bool => $s !== ''
        ));

        $stable = $clean($stable);
        $volatile = $clean($volatile);

        if (!Settings::bool('deepseek_cache_optimize')) {
            // The old ordering: whatever the operation listed, in the order it
            // listed it. Kept so the change is reversible from Settings.
            return implode("\n\n", array_merge($stable, $volatile));
        }

        // The divider is a constant, so it is part of the cacheable prefix and
        // it tells the model plainly where the standing instructions stop.
        return implode("\n\n", $stable)
            . "\n\n----- INPUT -----\n\n"
            . implode("\n\n", $volatile);
    }

    // -----------------------------------------------------------------------
    // Schemas
    // -----------------------------------------------------------------------

    /** @param array<string,array<string,mixed>> $props @param array<int,string> $req */
    private static function schema(array $props, array $req): array
    {
        return [
            'type' => 'object',
            'properties' => $props,
            'required' => $req,
            'additionalProperties' => false,
        ];
    }

    private static function strArray(string $desc, int $max = 12): array
    {
        return ['type' => 'array', 'description' => $desc, 'items' => ['type' => 'string'], 'maxItems' => $max];
    }

    public static function ratingDims(): array
    {
        return [
            'adherence'           => 'How unambiguously the prompt specifies what to draw.',
            'aesthetic'           => 'Likely compositional and colour appeal of the result.',
            'specificity'         => 'Concrete drawable detail versus vague evaluative filler.',
            'coherence'           => 'Internal consistency — no fighting concepts.',
            'style_fidelity'      => 'How clearly a single visual style is pinned down.',
            'novelty'             => 'Freshness versus generic stock imagery.',
            'negative_robustness' => 'How well failure modes are pre-empted for this model.',
        ];
    }

    // -----------------------------------------------------------------------
    // Operations
    // -----------------------------------------------------------------------

    /**
     * Rewrite with AI: turn a prompt into something better for the target.
     *
     * @param array<string,mixed> $o  target, intensity(1-3), preserve(bool), web_search, provider
     * @return array<string,mixed>
     */
    public static function enhance(string $positive, string $negative, array $o = []): array
    {
        $target = (string) ($o['target'] ?? Settings::str('default_target'));
        $p = Targets::get($target);
        $intensity = (int) ($o['intensity'] ?? 2);
        $direction = trim((string) ($o['direction'] ?? ''));

        $level = match (true) {
            $intensity <= 1 => 'POLISH: keep the wording almost intact. Fix only clarity, ordering and obvious gaps.',
            $intensity >= 3 => 'REIMAGINE: keep the subject and intent, but rebuild the prompt ambitiously with a strong point of view on lighting, composition and style.',
            default         => 'ENRICH: keep the subject and voice, add the missing craft — camera, lighting, composition, palette, medium.',
        };

        $doctor = Doctor::analyse($positive, $negative, $target);
        $problems = [];
        foreach ($doctor['issues'] as $i) {
            if ($i['severity'] !== 'info') {
                $problems[] = '- ' . $i['message'];
            }
        }
        $missing = array_keys(array_filter($doctor['coverage'], static fn(bool $v): bool => !$v));

        // Stable: the task, the mode (one of three fixed sentences) and the
        // closing instruction. Volatile: the prompt and everything read off it.
        $user = self::cacheFrame([
            "TASK: rewrite an image prompt for {$p['label']}.",
            "MODE: {$level}",
            'Rewrite the prompt given below, then grade your own rewrite honestly from 0-10 '
                . 'and say in one sentence what you would still improve.',
        ], [
            "CURRENT POSITIVE PROMPT:\n" . ($positive !== '' ? $positive : '(empty — invent something worthy)'),
            $negative !== '' ? "CURRENT NEGATIVE PROMPT:\n{$negative}" : '',
            $direction !== '' ? "USER DIRECTION (obey this above all else): {$direction}" : '',
            $problems ? "STATIC ANALYSIS FOUND:\n" . implode("\n", array_slice($problems, 0, 8)) : '',
            $missing ? 'THE PROMPT SAYS NOTHING ABOUT: ' . implode(', ', $missing) : '',
        ]);

        $schema = self::schema([
            'positive'   => ['type' => 'string', 'description' => 'The rewritten positive prompt.'],
            'negative'   => ['type' => 'string', 'description' => 'The negative prompt, or "" if this model has no negative branch.'],
            'title'      => ['type' => 'string', 'description' => 'A short evocative title, 2-6 words.'],
            'changes'    => self::strArray('Bullet list of what you changed and why.', 8),
            'self_score' => ['type' => 'number', 'description' => 'Your honest 0-10 grade of your own rewrite.'],
            'self_note'  => ['type' => 'string', 'description' => 'One sentence: what would still improve it.'],
        ], ['positive', 'negative', 'title', 'changes', 'self_score', 'self_note']);

        $res = LLM::run($user, [
            'op' => 'enhance',
            'trace' => $o['trace'] ?? '',
            'system' => self::systemFor($target, 'author', $o['system'] ?? null),
            'schema' => $schema,
            'schema_name' => 'enhanced_prompt',
            'web_search' => (bool) ($o['web_search'] ?? false),
            'provider' => $o['provider'] ?? null,
            'prompt_id' => $o['prompt_id'] ?? null,
            'temperature' => $intensity >= 3 ? 1.0 : Settings::sNum('temperature', $o['provider'] ?? null),
        ]);

        return self::shape($res, [
            'positive' => $positive,
            'negative' => $negative,
            'title' => '',
            'changes' => [],
            'self_score' => 0,
            'self_note' => '',
        ], $target);
    }

    /**
     * Conjure a brand new prompt from nothing (or from a one-line brief).
     *
     * @param array<string,mixed> $o
     * @return array<string,mixed>
     */
    public static function conjure(array $o = []): array
    {
        $target = (string) ($o['target'] ?? Settings::str('default_target'));
        $p = Targets::get($target);
        $brief = trim((string) ($o['brief'] ?? ''));
        $category = trim((string) ($o['category'] ?? ''));
        $wildness = (int) ($o['wildness'] ?? 2);

        // Seed the model with real vocabulary so it does not fall into its
        // favourite three clichés. This is the offline conjurer's spark deck.
        $spark = self::sparkDeck($o['seed'] ?? null);

        $cards = '';
        foreach ($spark as $k => $v) {
            $cards .= '  ' . str_pad($k . ':', 14) . $v . "\n";
        }

        // The spark deck is re-rolled every call, so it is the most volatile
        // thing in the program and belongs at the very end.
        $user = self::cacheFrame([
            'TASK: invent one original, production-ready image prompt.',
            'AMBITION: ' . match (true) {
                $wildness <= 1 => 'grounded and commercially useful; something a client would actually buy.',
                $wildness >= 3 => 'genuinely strange and specific; take a real creative risk, no stock-photo energy.',
                default        => 'distinctive but coherent; a memorable image with one strong idea.',
            },
            "Write it for {$p['label']}, then grade your own work 0-10.",
        ], [
            $brief !== '' ? "BRIEF (this is the subject; honour it): {$brief}" : '',
            $category !== '' ? "CATEGORY: {$category}" : '',
            "INSPIRATION CARDS (use as loose provocation, not a checklist — you may ignore any of them):\n" . $cards,
        ]);

        $schema = self::schema([
            'title'      => ['type' => 'string'],
            'positive'   => ['type' => 'string'],
            'negative'   => ['type' => 'string'],
            'category'   => ['type' => 'string', 'description' => 'One of: portrait, landscape, product, architecture, character, concept-art, still-life, abstract, editorial, sci-fi, fantasy, macro, street, interior, food, wildlife, typography.'],
            'tags'       => self::strArray('4-8 lowercase tags.', 8),
            'idea'       => ['type' => 'string', 'description' => 'One sentence describing the single strong idea.'],
            'self_score' => ['type' => 'number'],
            'self_note'  => ['type' => 'string'],
        ], ['title', 'positive', 'negative', 'category', 'tags', 'idea', 'self_score', 'self_note']);

        $res = LLM::run($user, [
            'op' => 'conjure',
            'trace' => $o['trace'] ?? '',
            'system' => self::systemFor($target, 'author', $o['system'] ?? null),
            'schema' => $schema,
            'schema_name' => 'conjured_prompt',
            'web_search' => (bool) ($o['web_search'] ?? false),
            'provider' => $o['provider'] ?? null,
            'temperature' => min(1.4, Settings::sNum('temperature', $o['provider'] ?? null) + 0.15 * $wildness),
        ]);

        return self::shape($res, [
            'title' => '', 'positive' => '', 'negative' => '', 'category' => '',
            'tags' => [], 'idea' => '', 'self_score' => 0, 'self_note' => '',
        ], $target);
    }

    /**
     * Dimensional rating. Objective dims come from the Doctor; the LLM supplies
     * only the subjective half, then checks its own scoring for bias.
     *
     * @param array<string,mixed> $o
     * @return array<string,mixed>
     */
    public static function rate(string $positive, string $negative, array $o = []): array
    {
        $target = (string) ($o['target'] ?? Settings::str('default_target'));
        $p = Targets::get($target);
        $doctor = Doctor::analyse($positive, $negative, $target);

        $dimDesc = '';
        foreach (self::ratingDims() as $k => $d) {
            $dimDesc .= "  {$k}: {$d}\n";
        }

        // The rubric is identical on every rating call ever made against this
        // target, and it is the bulk of the message — exactly the thing worth
        // getting in front of the prompt being graded.
        $user = self::cacheFrame([
            "TASK: grade an image prompt for {$p['label']}. Be a harsh, fair critic: "
                . '5 is competent, 8 is excellent, 10 is almost unreachable.',
            "Score each dimension 0-10:\n{$dimDesc}",
            'Static analysis has already scored structure and target fit — those numbers are given '
                . 'below and you do not need to re-score them.',
            'Then re-read your own scores and state whether you were too generous, too harsh, or fair.',
        ], [
            "POSITIVE:\n{$positive}",
            'NEGATIVE:' . "\n" . ($negative !== '' ? $negative : '(none)'),
            "STATIC ANALYSIS: structure {$doctor['dims']['structure']}/10, target fit {$doctor['dims']['target_fit']}/10.",
        ]);

        $props = [];
        foreach (array_keys(self::ratingDims()) as $k) {
            $props[$k] = ['type' => 'number', 'description' => '0-10'];
        }
        $props['rationale']  = ['type' => 'string', 'description' => 'Two sentences maximum.'];
        $props['strengths']  = self::strArray('What genuinely works.', 4);
        $props['weaknesses'] = self::strArray('What would most improve it.', 4);
        $props['confidence'] = ['type' => 'number', 'description' => '0-1 confidence in this grading.'];
        $props['self_check'] = ['type' => 'string', 'description' => 'too generous | too harsh | fair — plus a half-sentence why.'];

        $req = array_merge(array_keys(self::ratingDims()), ['rationale', 'strengths', 'weaknesses', 'confidence', 'self_check']);

        $res = LLM::run($user, [
            'op' => 'rate',
            'trace' => $o['trace'] ?? '',
            'system' => self::systemFor($target, 'critic', $o['system'] ?? null),
            'schema' => self::schema($props, $req),
            'schema_name' => 'prompt_rating',
            'provider' => $o['provider'] ?? null,
            'prompt_id' => $o['prompt_id'] ?? null,
            'temperature' => 0.25,
        ]);

        $out = self::shape($res, array_merge(
            array_fill_keys(array_keys(self::ratingDims()), 0),
            ['rationale' => '', 'strengths' => [], 'weaknesses' => [], 'confidence' => 0, 'self_check' => '']
        ), $target);

        if ($out['ok']) {
            $d = $out['data'];
            $dims = [];
            foreach (array_keys(self::ratingDims()) as $k) {
                $dims[$k] = round(Util::clamp((float) ($d[$k] ?? 0), 0, 10), 2);
            }
            // Objective dims from the Doctor round out the rubric.
            $dims['structure']     = $doctor['dims']['structure'];
            $dims['target_fit']    = $doctor['dims']['target_fit'];
            $dims['token_economy'] = $doctor['dims']['token_economy'];
            $dims['portability']   = $doctor['dims']['portability'];

            $out['dims'] = $dims;
            $out['overall'] = round(self::blendDims($dims), 2);
            $out['doctor'] = $doctor;
        }
        return $out;
    }

    /** Weighted blend of the full rubric into one 0-10 number. */
    public static function blendDims(array $d): float
    {
        $w = [
            'adherence' => 0.16, 'aesthetic' => 0.13, 'specificity' => 0.13,
            'coherence' => 0.10, 'style_fidelity' => 0.09, 'novelty' => 0.08,
            'negative_robustness' => 0.05, 'structure' => 0.10, 'target_fit' => 0.10,
            'token_economy' => 0.04, 'portability' => 0.02,
        ];
        $sum = 0.0;
        $tot = 0.0;
        foreach ($w as $k => $weight) {
            if (isset($d[$k]) && is_numeric($d[$k])) {
                $sum += (float) $d[$k] * $weight;
                $tot += $weight;
            }
        }
        return $tot > 0 ? Util::clamp($sum / $tot, 0, 10) : 0.0;
    }

    /**
     * Auto-classify: title, category, tags.
     *
     * @param array<string,mixed> $o
     * @return array<string,mixed>
     */
    public static function classify(string $positive, string $negative, array $o = []): array
    {
        $target = (string) ($o['target'] ?? Settings::str('default_target'));
        $cats = DB::all('SELECT slug, name FROM categories ORDER BY sort, name');
        $catList = implode(', ', array_map(static fn(array $c): string => (string) $c['slug'], $cats));
        $existing = DB::all('SELECT name FROM tags ORDER BY usage_count DESC LIMIT 60');
        $tagList = implode(', ', array_map(static fn(array $t): string => (string) $t['name'], $existing));

        // The category and tag vocabularies change only when the library gains
        // a new tag, so they are stable across a batch of classify calls — and
        // they are long, which is what makes putting them first worthwhile.
        $user = self::cacheFrame([
            'TASK: classify an image prompt.',
            "Choose exactly one category slug from: {$catList}",
            $tagList !== '' ? "Reuse existing tags where they fit: {$tagList}" : '',
            'Tags must be lowercase, 1-3 words, describing subject / style / medium / mood. '
                . 'No duplicates of the category.',
        ], [
            "POSITIVE:\n{$positive}",
            $negative !== '' ? "NEGATIVE:\n{$negative}" : '',
        ]);

        $schema = self::schema([
            'title'    => ['type' => 'string', 'description' => 'Short evocative title, 2-6 words, no quotes.'],
            'category' => ['type' => 'string'],
            'tags'     => self::strArray('4-8 lowercase tags.', 8),
            'summary'  => ['type' => 'string', 'description' => 'One line describing the image in plain language.'],
        ], ['title', 'category', 'tags', 'summary']);

        $res = LLM::run($user, [
            'op' => 'classify',
            'trace' => $o['trace'] ?? '',
            'system' => self::systemFor($target, 'critic', $o['system'] ?? null),
            'schema' => $schema,
            'schema_name' => 'classification',
            'provider' => $o['provider'] ?? null,
            'prompt_id' => $o['prompt_id'] ?? null,
            'temperature' => 0.2,
        ]);

        return self::shape($res, ['title' => '', 'category' => '', 'tags' => [], 'summary' => ''], $target);
    }

    /**
     * N variations on a theme.
     *
     * @param array<string,mixed> $o
     * @return array<string,mixed>
     */
    public static function variations(string $positive, string $negative, array $o = []): array
    {
        $target = (string) ($o['target'] ?? Settings::str('default_target'));
        $n = (int) Util::clamp((float) ($o['count'] ?? 4), 2, 8);
        $axis = (string) ($o['axis'] ?? 'mixed');

        $axisText = match ($axis) {
            'lighting'    => 'Vary ONLY the lighting and time of day. Keep subject, framing and style identical.',
            'composition' => 'Vary ONLY the camera, framing and composition. Keep subject, lighting and style identical.',
            'style'       => 'Vary ONLY the medium and visual style. Keep the scene identical.',
            'mood'        => 'Vary ONLY the emotional register and palette. Keep everything else identical.',
            'subject'     => 'Keep the style and treatment identical; swap the subject for a sibling idea.',
            default       => 'Each variation should differ on a different axis: one on lighting, one on composition, one on style, one on mood.',
        };

        $user = self::cacheFrame([
            "TASK: produce exactly {$n} variations of an image prompt.",
            $axisText,
            'Each variation must be a complete, standalone prompt — never a diff or a description of a change.',
        ], [
            "SOURCE POSITIVE:\n{$positive}",
            $negative !== '' ? "SOURCE NEGATIVE:\n{$negative}" : '',
        ]);

        $schema = self::schema([
            'variations' => [
                'type' => 'array',
                'maxItems' => 8,
                'items' => self::schema([
                    'label'    => ['type' => 'string', 'description' => 'Two or three words naming the twist.'],
                    'positive' => ['type' => 'string'],
                ], ['label', 'positive']),
            ],
        ], ['variations']);

        $res = LLM::run($user, [
            'op' => 'variations',
            'trace' => $o['trace'] ?? '',
            'system' => self::systemFor($target, 'author', $o['system'] ?? null),
            'schema' => $schema,
            'schema_name' => 'variations',
            'provider' => $o['provider'] ?? null,
            'prompt_id' => $o['prompt_id'] ?? null,
            'temperature' => min(1.3, Settings::sNum('temperature', $o['provider'] ?? null) + 0.2),
            'max_tokens' => max(1600, Settings::sInt('max_tokens', $o['provider'] ?? null)),
        ]);

        return self::shape($res, ['variations' => []], $target);
    }

    /**
     * Fuse two prompts into one coherent image.
     *
     * @param array<string,mixed> $o
     * @return array<string,mixed>
     */
    public static function blend(string $a, string $b, array $o = []): array
    {
        $target = (string) ($o['target'] ?? Settings::str('default_target'));
        $bias = (int) ($o['bias'] ?? 50); // 0 = all A, 100 = all B

        $user = self::cacheFrame([
            'TASK: fuse two image prompts into ONE coherent image that could not have come from either alone.',
            'Resolve every contradiction deliberately — never list both sides.',
        ], [
            "PROMPT A:\n{$a}",
            "PROMPT B:\n{$b}",
            "Weighting: {$bias}% toward B, " . (100 - $bias) . '% toward A.',
        ]);

        $schema = self::schema([
            'positive' => ['type' => 'string'],
            'negative' => ['type' => 'string'],
            'title'    => ['type' => 'string'],
            'rationale' => ['type' => 'string', 'description' => 'One sentence on how you resolved the conflict.'],
        ], ['positive', 'negative', 'title', 'rationale']);

        $res = LLM::run($user, [
            'op' => 'blend',
            'trace' => $o['trace'] ?? '',
            'system' => self::systemFor($target, 'author', $o['system'] ?? null),
            'schema' => $schema,
            'schema_name' => 'blended_prompt',
            'provider' => $o['provider'] ?? null,
            'temperature' => 0.9,
        ]);

        return self::shape($res, ['positive' => '', 'negative' => '', 'title' => '', 'rationale' => ''], $target);
    }

    /**
     * LLM-assisted retargeting — goes beyond the mechanical transpiler by
     * actually rewriting the language for the destination model.
     *
     * @param array<string,mixed> $o
     * @return array<string,mixed>
     */
    public static function retarget(string $positive, string $negative, string $from, string $to, array $o = []): array
    {
        $src = Targets::get($from);
        $dst = Targets::get($to);
        $mech = Targets::compile($positive, $negative, $to);

        $user = self::cacheFrame([
            "TASK: translate an image prompt from {$src['label']} to {$dst['label']}.",
            "A mechanical transpile is given below. Improve on it: rewrite the *language*, not just the "
                . "syntax, so it reads the way {$dst['label']} was trained. The rendered image must stay "
                . 'recognisably the same. List what you had to change.',
        ], [
            "ORIGINAL POSITIVE ({$src['label']} conventions):\n{$positive}",
            $negative !== '' ? "ORIGINAL NEGATIVE:\n{$negative}" : '',
            "MECHANICAL TRANSPILE:\n{$mech['positive']}",
        ]);

        $schema = self::schema([
            'positive' => ['type' => 'string'],
            'negative' => ['type' => 'string'],
            'changes'  => self::strArray('What had to change for the new target and why.', 6),
            'fidelity' => ['type' => 'number', 'description' => '0-10: how faithfully the image survives the translation.'],
        ], ['positive', 'negative', 'changes', 'fidelity']);

        $res = LLM::run($user, [
            'op' => 'retarget',
            'trace' => $o['trace'] ?? '',
            'system' => self::systemFor($to, 'author', $o['system'] ?? null),
            'schema' => $schema,
            'schema_name' => 'retargeted_prompt',
            'provider' => $o['provider'] ?? null,
            'temperature' => 0.5,
        ]);

        $out = self::shape($res, ['positive' => $mech['positive'], 'negative' => $mech['negative'], 'changes' => [], 'fidelity' => 0], $to);
        $out['mechanical'] = $mech;
        return $out;
    }

    /**
     * Author a negative prompt tuned to the positive prompt's failure modes.
     *
     * @param array<string,mixed> $o
     * @return array<string,mixed>
     */
    public static function negatives(string $positive, array $o = []): array
    {
        $target = (string) ($o['target'] ?? Settings::str('default_target'));
        $p = Targets::get($target);

        $stable = in_array($p['negative'], ['prose', 'none'], true)
            ? [
                "TASK: {$p['label']} has no effective negative branch. Rewrite the risks as POSITIVE description instead.",
                'Identify the three most likely failure modes for the specific image below, then give me an '
                    . 'amended positive prompt that pre-empts them by describing the desired outcome '
                    . '(e.g. "matte, powdery skin texture with visible pores" rather than "no plastic skin").',
            ]
            : [
                'TASK: write a negative prompt for the image below, targeted at ITS specific failure modes '
                    . '— not a generic boilerplate list.',
                'Think about what this particular scene will get wrong (hands? reflections? text? '
                    . 'perspective? anatomy? material sheen?) and target that.',
            ];

        $user = self::cacheFrame($stable, ["POSITIVE PROMPT:\n{$positive}"]);

        $schema = self::schema([
            'negative'      => ['type' => 'string', 'description' => 'The negative prompt, or "" if this model has none.'],
            'positive_fix'  => ['type' => 'string', 'description' => 'Amended positive prompt if exclusions had to be folded in, else "".'],
            'failure_modes' => self::strArray('The specific risks you targeted.', 6),
        ], ['negative', 'positive_fix', 'failure_modes']);

        $res = LLM::run($user, [
            'op' => 'negatives',
            'trace' => $o['trace'] ?? '',
            'system' => self::systemFor($target, 'author', $o['system'] ?? null),
            'schema' => $schema,
            'schema_name' => 'negative_prompt',
            'provider' => $o['provider'] ?? null,
            'temperature' => 0.4,
        ]);

        return self::shape($res, ['negative' => '', 'positive_fix' => '', 'failure_modes' => []], $target);
    }

    /**
     * Free-form coaching on a prompt — the "why", not just the "what".
     *
     * @param array<string,mixed> $o
     * @return array<string,mixed>
     */
    public static function critique(string $positive, string $negative, array $o = []): array
    {
        $target = (string) ($o['target'] ?? Settings::str('default_target'));
        $doctor = Doctor::analyse($positive, $negative, $target);

        $user = self::cacheFrame([
            'TASK: coach me on the image prompt below. Be specific and opinionated; assume I am experienced.',
            'Give me: the one thing most worth fixing, two concrete rewrite options for that one thing, '
                . 'and one thing I should NOT change because it is already working.',
        ], [
            "POSITIVE:\n{$positive}",
            'NEGATIVE:' . "\n" . ($negative ?: '(none)'),
            "Static analysis score: {$doctor['score']}/10.",
        ]);

        $schema = self::schema([
            'biggest_win' => ['type' => 'string'],
            'options'     => self::strArray('Two concrete rewrite options, verbatim text I can paste.', 3),
            'keep'        => ['type' => 'string', 'description' => 'What is already working and must not be touched.'],
            'verdict'     => ['type' => 'string', 'description' => 'One blunt sentence.'],
        ], ['biggest_win', 'options', 'keep', 'verdict']);

        $res = LLM::run($user, [
            'op' => 'critique',
            'trace' => $o['trace'] ?? '',
            'system' => self::systemFor($target, 'critic', $o['system'] ?? null),
            'schema' => $schema,
            'schema_name' => 'critique',
            'web_search' => (bool) ($o['web_search'] ?? false),
            'provider' => $o['provider'] ?? null,
            'temperature' => 0.5,
        ]);

        $out = self::shape($res, ['biggest_win' => '', 'options' => [], 'keep' => '', 'verdict' => ''], $target);
        $out['doctor'] = $doctor;
        return $out;
    }

    /**
     * Ask the web what currently works for a given model, then persist it as a
     * research note the operator can read. DeepSeek-only (needs web_search).
     *
     * @param array<string,mixed> $o  trace
     * @return array<string,mixed>
     */
    public static function scout(string $target, string $question = '', array $o = []): array
    {
        $p = Targets::get($target);
        $q = $question !== ''
            ? $question
            : "What prompting techniques are currently working best for {$p['label']}"
                . ($p['vendor'] !== '' ? " by {$p['vendor']}" : '')
                . '? Look for recent community findings, official prompt guides, and known failure modes.';

        $schema = self::schema([
            'findings'  => self::strArray('Concrete, actionable findings.', 10),
            'do'        => self::strArray('Things to do in prompts for this model.', 8),
            'avoid'     => self::strArray('Things to avoid.', 8),
            'example'   => ['type' => 'string', 'description' => 'One exemplary prompt for this model.'],
            'summary'   => ['type' => 'string'],
        ], ['findings', 'do', 'avoid', 'example', 'summary']);

        $res = LLM::run($q, [
            'op' => 'scout',
            'trace' => (string) ($o['trace'] ?? ''),
            'system' => self::SCOUT_SYSTEM,
            'schema' => $schema,
            'schema_name' => 'scout_report',
            'provider' => 'deepseek',
            'web_search' => true,
            'temperature' => 0.3,
        ]);

        $res = self::intoSchema($res, $schema, 'scout_report', 'scout.shape');

        return self::shape($res, ['findings' => [], 'do' => [], 'avoid' => [], 'example' => '', 'summary' => ''], $target);
    }

    /** The standing instructions for both halves of a scouting conversation. */
    private const SCOUT_SYSTEM = 'You are a research analyst for an image-prompt tool. '
        . 'Search the web, then answer strictly as JSON. Prefer primary sources (model cards, official docs, '
        . 'practitioner posts) over marketing pages.';

    /**
     * Continue a scouting report as a conversation.
     *
     * The report is the first turn of a thread, not a dead end: the operator
     * reads it, notices the thing it did not cover, and asks. The whole prior
     * exchange is replayed to the model so a follow-up can say "that second
     * finding" and be understood, and the web tool stays on so an answer can
     * still go and look rather than guessing from the report alone.
     *
     * The standing instructions and the report itself lead — they are identical
     * on every turn of a thread and so ride DeepSeek's prefix cache — while the
     * conversation and the new question, which change every turn, come last.
     *
     * @param array<string,mixed>            $report  a row from Scout::get()
     * @param array<int,array<string,mixed>> $history prior turns, oldest first
     * @param array<string,mixed>            $o       trace, web
     * @return array<string,mixed>
     */
    public static function scoutAsk(array $report, array $history, string $question, array $o = []): array
    {
        $target = (string) ($report['target'] ?? 'generic');
        $p = Targets::get($target);
        $bullets = static fn(array $xs): string => $xs
            ? '- ' . implode("\n- ", array_map(static fn($x): string => (string) $x, $xs))
            : '(none)';

        $stable = [
            'TASK: answer a follow-up question about the scouting report below, on prompting for '
                . $p['label'] . ($p['vendor'] !== '' ? ' by ' . $p['vendor'] : '') . '.',
            'Answer the question that was actually asked. Search the web when the report does not already '
                . 'settle it, and say plainly when the evidence is thin or contested rather than inventing '
                . 'a confident answer. Stay concrete: prompt wording the operator can use beats theory.',
            "THE REPORT\n\n"
                . 'Summary: ' . (string) ($report['summary'] ?? '') . "\n\n"
                . "Findings:\n" . $bullets((array) ($report['findings'] ?? [])) . "\n\n"
                . "Do:\n" . $bullets((array) ($report['do'] ?? [])) . "\n\n"
                . "Avoid:\n" . $bullets((array) ($report['avoid'] ?? [])) . "\n\n"
                . "Example prompt:\n" . ((string) ($report['example'] ?? '') ?: '(none)'),
        ];

        $turns = [];
        foreach ($history as $m) {
            $role = ($m['role'] ?? '') === 'assistant' ? 'ANALYST' : 'OPERATOR';
            $text = trim((string) ($m['content'] ?? ''));
            if ($text !== '') {
                $turns[] = $role . ': ' . $text;
            }
        }

        $volatile = [];
        if ($turns) {
            $volatile[] = "THE CONVERSATION SO FAR\n\n" . implode("\n\n", $turns);
        }
        $volatile[] = 'OPERATOR ASKS: ' . $question;

        $schema = self::schema([
            'answer'    => ['type' => 'string', 'description' => 'The answer in prose. Plain paragraphs; use "- " for lists.'],
            'takeaways' => self::strArray('Up to four one-line takeaways worth remembering.', 4),
            'example'   => ['type' => 'string', 'description' => 'A prompt or prompt fragment that demonstrates the answer. Empty string if none applies.'],
        ], ['answer', 'takeaways', 'example']);

        $res = LLM::run(self::cacheFrame($stable, $volatile), [
            'op' => 'scout.ask',
            'trace' => (string) ($o['trace'] ?? ''),
            'system' => self::SCOUT_SYSTEM,
            'schema' => $schema,
            'schema_name' => 'scout_answer',
            'provider' => 'deepseek',
            'web_search' => (bool) ($o['web'] ?? true),
            'temperature' => 0.4,
        ]);

        $res = self::intoSchema($res, $schema, 'scout_answer', 'scout.ask.shape');

        return self::shape($res, ['answer' => '', 'takeaways' => [], 'example' => ''], $target);
    }

    // -----------------------------------------------------------------------
    // Offline conjuring — the app stays useful with no LLM at all.
    // -----------------------------------------------------------------------

    /** @return array<string,string> */
    public static function sparkDeck(?string $seed = null): array
    {
        $rng = Util::seedFrom($seed);
        mt_srand($rng);
        $banks = Lexicon::banks();
        $pick = static function (string $b) use ($banks): string {
            $v = $banks[$b] ?? [];
            return $v ? (string) $v[mt_rand(0, count($v) - 1)] : '';
        };
        return [
            'subject'     => $pick('subject'),
            'setting'     => $pick('setting'),
            'lighting'    => $pick('lighting'),
            'camera'      => $pick('camera'),
            'lens'        => $pick('lens'),
            'composition' => $pick('composition'),
            'palette'     => $pick('palette'),
            'mood'        => $pick('mood'),
            'medium'      => $pick('medium'),
            'style'       => $pick('style'),
            'detail'      => $pick('detail'),
            'weather'     => $pick('weather'),
        ];
    }

    /**
     * Build a decent prompt with pure combinatorics — no model required.
     *
     * @return array{positive:string,negative:string,title:string,spark:array<string,string>}
     */
    public static function offlineConjure(string $target = 'generic', ?string $seed = null): array
    {
        $p = Targets::get($target);
        $s = self::sparkDeck($seed);

        if ($p['style'] === 'tags') {
            $pos = implode(', ', array_filter([
                $s['medium'], $s['subject'], $s['detail'], $s['setting'],
                $s['weather'], $s['lighting'], $s['camera'], $s['lens'],
                $s['composition'], $s['palette'], $s['style'], $s['mood'] . ' mood',
            ]));
        } else {
            $pos = ucfirst(trim($s['subject'])) . ' ' . $s['setting'] . ', ' . $s['detail']
                . '. ' . ucfirst($s['weather']) . ' and ' . $s['lighting'] . '. '
                . ucfirst($s['camera']) . ', ' . $s['lens'] . ', ' . $s['composition'] . '. '
                . ucfirst($s['palette']) . ', ' . $s['mood'] . ' atmosphere. '
                . ucfirst($s['medium']) . ' in a ' . $s['style'] . ' idiom.';
        }

        $neg = '';
        if ($p['negative'] === 'field') {
            $staples = Lexicon::negativeStaples();
            $neg = implode(', ', array_merge(
                array_slice($staples['quality'], 0, 4),
                array_slice($staples['artefact'], 0, 4),
                array_slice($staples['anatomy'], 0, 3)
            ));
        }

        $title = ucwords(trim(preg_replace('/^(a|an|the)\s+/i', '', $s['subject']) ?? $s['subject']))
            . ' — ' . ucwords($s['mood']);

        return [
            'positive' => Targets::tidy($pos),
            'negative' => $neg,
            'title'    => $title,
            'spark'    => $s,
        ];
    }

    // -----------------------------------------------------------------------
    // Result shaping
    // -----------------------------------------------------------------------

    /** The instructions for the transcription pass below. */
    private const TRANSCRIBE_SYSTEM = 'You convert an analyst\'s written answer into JSON matching the '
        . 'given schema. Copy what the answer says — do not add findings, do not drop any, do not research '
        . 'anything. If a field has no counterpart in the answer, use an empty string or an empty list.';

    /**
     * Web search and strict JSON do not co-operate on DeepSeek: once the
     * built-in `web_search` tool runs, `text.format` is ignored and the answer
     * comes back as prose — usually in exactly the shape that was asked for,
     * with `takeaways:` and `example:` spelled out as headings, but not as
     * JSON. A slow paid search is far too expensive to throw away over that,
     * so a second call — no tools, no temperature, cheap and fast — transcribes
     * the prose into the schema.
     *
     * Everything else about the run is kept: the citations, the reasoning and
     * the trace all belong to the search, not to the transcription.
     *
     * @param array<string,mixed> $res
     * @param array<string,mixed> $schema
     * @return array<string,mixed>
     */
    private static function intoSchema(array $res, array $schema, string $name, string $op): array
    {
        if (empty($res['ok']) || is_array($res['json'] ?? null)) {
            return $res;
        }
        $text = trim((string) ($res['text'] ?? ''));
        if ($text === '') {
            return $res;
        }

        $second = LLM::run($text, [
            'op'          => $op,
            'system'      => self::TRANSCRIBE_SYSTEM,
            'schema'      => $schema,
            'schema_name' => $name,
            'provider'    => (string) ($res['provider'] ?? 'deepseek'),
            'web_search'  => false,
            'temperature' => 0.0,
            'max_tokens'  => 4000,
        ]);

        if (empty($second['ok']) || !is_array($second['json'] ?? null)) {
            return $res;   // shape() will report the unusable JSON as it always did
        }

        $res['json']        = $second['json'];
        $res['latency_ms']  = (int) ($res['latency_ms'] ?? 0) + (int) ($second['latency_ms'] ?? 0);
        $res['tokens_in']   = (int) ($res['tokens_in'] ?? 0) + (int) ($second['tokens_in'] ?? 0);
        $res['tokens_out']  = (int) ($res['tokens_out'] ?? 0) + (int) ($second['tokens_out'] ?? 0);
        $res['transcribed'] = true;
        return $res;
    }

    /**
     * Normalise an LLM result into a stable envelope, filling any field the
     * model omitted from the supplied defaults.
     *
     * @param array<string,mixed> $res
     * @param array<string,mixed> $defaults
     * @return array<string,mixed>
     */
    private static function shape(array $res, array $defaults, string $target): array
    {
        $data = $defaults;
        $ok = (bool) ($res['ok'] ?? false);

        $json = $res['json'] ?? null;
        if ($ok && is_array($json)) {
            $matched = 0;
            foreach ($defaults as $k => $d) {
                if (!array_key_exists($k, $json)) {
                    continue;
                }
                $matched++;
                $v = $json[$k];
                if (is_array($d)) {
                    $data[$k] = is_array($v) ? array_values(array_filter(array_map(
                        static fn($x) => is_scalar($x) ? trim((string) $x) : (is_array($x) ? $x : ''),
                        $v
                    ), static fn($x) => $x !== '' && $x !== [])) : $d;
                } elseif (is_float($d) || is_int($d)) {
                    $data[$k] = is_numeric($v) ? (float) $v : $d;
                } else {
                    $data[$k] = is_scalar($v) ? Util::cleanProse((string) $v) : $d;
                }
            }

            // Valid JSON that happens to share no keys with the schema is not a
            // success — it is the model answering a question nobody asked. Saying
            // so is the difference between "the model is too small for this" and
            // a silent no-op the operator has to diagnose themselves.
            if ($matched === 0) {
                $ok = false;
                $res['error'] = 'The model replied with JSON that ignored the schema — it returned '
                    . implode(', ', array_slice(array_map('strval', array_keys($json)), 0, 6))
                    . ' instead. Try a larger model.';
            }
        } elseif ($ok) {
            $ok = false;
            $res['error'] = ($res['error'] ?? '') !== ''
                ? (string) $res['error']
                : 'The model did not return usable JSON.';
        }

        $in = (int) ($res['tokens_in'] ?? 0);
        $cached = (int) ($res['tokens_cached'] ?? 0);

        return [
            'ok'         => $ok,
            'data'       => $data,
            'error'      => (string) ($res['error'] ?? ''),
            'provider'   => (string) ($res['provider'] ?? ''),
            'model'      => (string) ($res['model'] ?? ''),
            'latency_ms' => (int) ($res['latency_ms'] ?? 0),
            'tokens_in'  => $in,
            'tokens_out' => (int) ($res['tokens_out'] ?? 0),
            // Reasoning travels with the answer rather than having to be fetched
            // from the run log afterwards: by the time you have decided the
            // answer is odd, you want to see the thinking without leaving.
            'reasoning'  => mb_substr((string) ($res['reasoning'] ?? ''), 0, 32000),
            'trace'      => array_slice((array) ($res['trace'] ?? []), 0, 60),
            'tokens_cached' => $cached,
            'cache_hit'  => $in > 0 ? (int) round($cached / $in * 100) : 0,
            'citations'  => $res['citations'] ?? [],
            'raw'        => mb_substr((string) ($res['text'] ?? ''), 0, 4000),
            'target'     => $target,
            'run_id'     => (int) ($res['run_id'] ?? 0),
        ];
    }
}
