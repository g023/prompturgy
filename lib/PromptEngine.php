<?php
/**
 * Prompturgy — the dynamic prompt grammar.
 *
 * Implements the de-facto community template language (sd-dynamic-prompts /
 * A1111 wildcards) as a proper recursive-descent parser rather than a pile of
 * regexes, so nesting, weighted variants and combinatorial sweeps all work:
 *
 *   {a|b|c}                  pick one
 *   {0.5::a|2::b|c}          weighted pick (omitted weight = 1.0)
 *   {2$$a|b|c}               pick 2 without replacement, ", " separated
 *   {2$$ and $$a|b|c}        pick 2 with a custom separator
 *   {1-3$$a|b|c}             pick between 1 and 3
 *   __season__               wildcard injection (DB-backed)
 *   __colours*__             glob across matching wildcards
 *   {2$$__flavours__}        pick 2 distinct entries from a wildcard
 *   ${name=!__season__}      immediate assignment (draw once, reuse)
 *   ${name=__season__}       lazy assignment (re-draw on every use)
 *   ${name}  ${name:default} variable reference
 *   {{slot}}                 template slot supplied by the caller
 *   # comment                stripped to end of line
 *
 * Expansion is deterministic for a given seed, and every expansion records the
 * wildcard revisions it consumed so a result stays reproducible even after the
 * wildcard files change.
 *
 * @author  g023 (github.com/g023)
 * @license MIT
 */

declare(strict_types=1);

final class PromptEngine
{
    private const MAX_DEPTH = 12;
    private const MAX_COMBOS = 2000;

    /** @var array<string,array{body:string,revision:int,name:string}>|null */
    private static ?array $wildcardCache = null;

    /** @var array<string,int> revisions actually consumed during the last expand() */
    private array $deps = [];

    /** @var array<string,string> resolved immediate variables */
    private array $vars = [];

    /** @var array<string,string> lazy variable source text */
    private array $lazyVars = [];

    /** @var array<string,string> */
    private array $slots = [];

    private int $rngState = 1;

    // -----------------------------------------------------------------------
    // Public API
    // -----------------------------------------------------------------------

    /**
     * @param array<string,string> $slots values for {{slot}} placeholders
     * @return array{text:string,deps:array<string,int>,seed:string,warnings:array<int,string>}
     */
    public function expand(string $template, ?string $seed = null, array $slots = []): array
    {
        $seedInt = Util::seedFrom($seed);
        $this->rngState = $seedInt > 0 ? $seedInt : 1;
        $this->deps = [];
        $this->vars = [];
        $this->lazyVars = [];
        $this->slots = $slots;

        $warnings = [];
        $src = self::stripComments($template);

        try {
            $nodes = $this->parse($src);
            $text = $this->render($nodes, 0);
        } catch (Throwable $e) {
            $warnings[] = 'Expansion problem: ' . $e->getMessage();
            $text = $src;
        }

        $text = Targets::tidy($text);

        return [
            'text'     => $text,
            'deps'     => $this->deps,
            'seed'     => (string) $seedInt,
            'warnings' => $warnings,
        ];
    }

    /**
     * Enumerate every combination a template can produce (grid sweeps).
     *
     * @return array{items:array<int,string>,total:int,truncated:bool}
     */
    public function combinatorial(string $template, int $limit = 200, array $slots = []): array
    {
        $this->deps = [];
        $this->vars = [];
        $this->lazyVars = [];
        $this->slots = $slots;
        $this->rngState = 12345;

        $nodes = $this->parse(self::stripComments($template));
        $sets = $this->enumerate($nodes, 0);

        $total = count($sets);
        $truncated = false;
        if ($total > $limit) {
            $sets = array_slice($sets, 0, $limit);
            $truncated = true;
        }

        $items = [];
        foreach ($sets as $s) {
            $items[] = Targets::tidy($s);
        }
        return ['items' => array_values(array_unique($items)), 'total' => $total, 'truncated' => $truncated];
    }

    /** Does this text use any dynamic syntax at all? */
    public static function isDynamic(string $s): bool
    {
        return (bool) preg_match('/\{[^}]*\||\{\d+(-\d+)?\$\$|__[A-Za-z0-9_\-\/*]+__|\$\{|\{\{/u', $s);
    }

    /** @return array<int,string> slot names used in a template */
    public static function slotNames(string $s): array
    {
        preg_match_all('/\{\{\s*([A-Za-z0-9_\- ]+?)\s*\}\}/u', $s, $m);
        $out = [];
        foreach ($m[1] as $n) {
            $n = trim($n);
            if ($n !== '' && !in_array($n, $out, true)) {
                $out[] = $n;
            }
        }
        return $out;
    }

    /** @return array<int,string> wildcard names referenced (may include globs) */
    public static function wildcardRefs(string $s): array
    {
        preg_match_all('/__([A-Za-z0-9_\-\/*.]+)__/u', $s, $m);
        return array_values(array_unique($m[1]));
    }

    public static function flushWildcardCache(): void
    {
        self::$wildcardCache = null;
    }

    // -----------------------------------------------------------------------
    // Lexer / parser
    // -----------------------------------------------------------------------

    public static function stripComments(string $s): string
    {
        $lines = preg_split('/\R/u', $s) ?: [];
        $out = [];
        foreach ($lines as $l) {
            $t = preg_replace('/(?<!\\\\)#.*$/u', '', $l) ?? $l;
            $out[] = str_replace('\\#', '#', $t);
        }
        return trim(implode("\n", $out));
    }

    /**
     * @return array<int,array<string,mixed>> node list
     */
    private function parse(string $s): array
    {
        $pos = 0;
        return $this->parseUntil($s, $pos, null);
    }

    /**
     * @param string $s
     * @param int    $pos
     * @param string|null $stopAt characters that terminate this run ('|}' inside a variant)
     * @return array<int,array<string,mixed>>
     */
    private function parseUntil(string $s, int &$pos, ?string $stopAt): array
    {
        $nodes = [];
        $buf = '';
        $len = strlen($s);

        $flush = static function () use (&$buf, &$nodes): void {
            if ($buf !== '') {
                $nodes[] = ['t' => 'lit', 'v' => $buf];
                $buf = '';
            }
        };

        while ($pos < $len) {
            $c = $s[$pos];

            if ($stopAt !== null && str_contains($stopAt, $c)) {
                break;
            }

            // escape
            if ($c === '\\' && $pos + 1 < $len) {
                $buf .= $s[$pos + 1];
                $pos += 2;
                continue;
            }

            // ${var...}
            if ($c === '$' && $pos + 1 < $len && $s[$pos + 1] === '{') {
                $end = self::matchBrace($s, $pos + 1);
                if ($end !== null) {
                    $inner = substr($s, $pos + 2, $end - $pos - 2);
                    $flush();
                    $nodes[] = $this->parseVarNode($inner);
                    $pos = $end + 1;
                    continue;
                }
            }

            // {{slot}}
            if ($c === '{' && $pos + 1 < $len && $s[$pos + 1] === '{') {
                $close = strpos($s, '}}', $pos + 2);
                if ($close !== false) {
                    $name = trim(substr($s, $pos + 2, $close - $pos - 2));
                    if ($name !== '' && preg_match('/^[A-Za-z0-9_\- ]+$/u', $name)) {
                        $flush();
                        $nodes[] = ['t' => 'slot', 'name' => $name];
                        $pos = $close + 2;
                        continue;
                    }
                }
            }

            // {variant}
            if ($c === '{') {
                $end = self::matchBrace($s, $pos);
                if ($end !== null) {
                    $inner = substr($s, $pos + 1, $end - $pos - 1);
                    if (str_contains($inner, '|') || preg_match('/^\s*\d*\s*-?\s*\d*\s*\$\$/u', $inner) || str_contains($inner, '__')) {
                        $flush();
                        $nodes[] = $this->parseVariant($inner);
                        $pos = $end + 1;
                        continue;
                    }
                }
            }

            // __wildcard__
            if ($c === '_' && $pos + 1 < $len && $s[$pos + 1] === '_') {
                if (preg_match('/\G__([A-Za-z0-9_\-\/*.]+)__/u', $s, $m, 0, $pos)) {
                    $flush();
                    $nodes[] = ['t' => 'wild', 'name' => $m[1]];
                    $pos += strlen($m[0]);
                    continue;
                }
            }

            $buf .= $c;
            $pos++;
        }

        $flush();
        return $nodes;
    }

    /** Find the index of the '}' matching the '{' at $open, honouring nesting/escapes. */
    private static function matchBrace(string $s, int $open): ?int
    {
        $depth = 0;
        $len = strlen($s);
        for ($i = $open; $i < $len; $i++) {
            $c = $s[$i];
            if ($c === '\\') {
                $i++;
                continue;
            }
            if ($c === '{') {
                $depth++;
            } elseif ($c === '}') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }
        return null;
    }

    /** @return array<string,mixed> */
    private function parseVarNode(string $inner): array
    {
        // ${name=!expr}  ${name=expr}  ${name:default}  ${name}
        if (preg_match('/^\s*([A-Za-z0-9_\-]+)\s*=\s*(!?)(.*)$/su', $inner, $m)) {
            return [
                't'    => 'assign',
                'name' => $m[1],
                'imm'  => $m[2] === '!',
                'expr' => $m[3],
            ];
        }
        if (preg_match('/^\s*([A-Za-z0-9_\-]+)\s*:(.*)$/su', $inner, $m)) {
            return ['t' => 'var', 'name' => $m[1], 'default' => $m[2]];
        }
        return ['t' => 'var', 'name' => trim($inner), 'default' => ''];
    }

    /** @return array<string,mixed> */
    private function parseVariant(string $inner): array
    {
        $lo = 1;
        $hi = 1;
        $sep = ', ';

        // count spec: N$$ | N-M$$ | -M$$ | N-$$ , optionally followed by sep$$
        if (preg_match('/^\s*(\d*)\s*(-)?\s*(\d*)\s*\$\$(.*)$/su', $inner, $m) && ($m[1] !== '' || $m[2] !== '' || $m[3] !== '')) {
            $rest = $m[4];
            if ($m[2] === '-') {
                $lo = $m[1] === '' ? 1 : (int) $m[1];
                $hi = $m[3] === '' ? 0 : (int) $m[3]; // 0 = "all"
            } else {
                $lo = $hi = $m[1] !== '' ? (int) $m[1] : ($m[3] !== '' ? (int) $m[3] : 1);
            }
            // custom separator: "N$$ and $$a|b"
            if (preg_match('/^(.*?)\$\$(.*)$/su', $rest, $m2) && !str_contains($m2[1], '|')) {
                $sep = $m2[1];
                $rest = $m2[2];
            }
            $inner = $rest;
        }

        // split alternatives on top-level '|'
        $alts = [];
        $pos = 0;
        $len = strlen($inner);
        while ($pos <= $len) {
            $nodes = $this->parseUntil($inner, $pos, '|');
            $alts[] = $nodes;
            if ($pos < $len && $inner[$pos] === '|') {
                $pos++;
                if ($pos === $len) {
                    $alts[] = [];
                    break;
                }
                continue;
            }
            break;
        }

        // weights: "2::text"
        $weights = [];
        foreach ($alts as $i => $nodes) {
            $w = 1.0;
            if ($nodes && $nodes[0]['t'] === 'lit' && preg_match('/^\s*(\d*\.?\d+)\s*::(.*)$/su', (string) $nodes[0]['v'], $m)) {
                $w = (float) $m[1];
                $nodes[0]['v'] = $m[2];
                $alts[$i] = $nodes;
            }
            $weights[$i] = max(0.0, $w);
        }

        return ['t' => 'variant', 'alts' => $alts, 'w' => $weights, 'lo' => $lo, 'hi' => $hi, 'sep' => $sep];
    }

    // -----------------------------------------------------------------------
    // Render
    // -----------------------------------------------------------------------

    /** @param array<int,array<string,mixed>> $nodes */
    private function render(array $nodes, int $depth): string
    {
        if ($depth > self::MAX_DEPTH) {
            return '';
        }
        $out = '';
        foreach ($nodes as $n) {
            switch ($n['t']) {
                case 'lit':
                    $out .= (string) $n['v'];
                    break;

                case 'slot':
                    $out .= $this->slots[(string) $n['name']] ?? '';
                    break;

                case 'wild':
                    $out .= $this->renderWildcard((string) $n['name'], $depth);
                    break;

                case 'assign':
                    $name = (string) $n['name'];
                    if ($n['imm']) {
                        $this->vars[$name] = $this->renderText((string) $n['expr'], $depth + 1);
                    } else {
                        $this->lazyVars[$name] = (string) $n['expr'];
                    }
                    break;

                case 'var':
                    $name = (string) $n['name'];
                    if (isset($this->vars[$name])) {
                        $out .= $this->vars[$name];
                    } elseif (isset($this->lazyVars[$name])) {
                        $out .= $this->renderText($this->lazyVars[$name], $depth + 1);
                    } else {
                        $out .= $this->renderText((string) ($n['default'] ?? ''), $depth + 1);
                    }
                    break;

                case 'variant':
                    $out .= $this->renderVariant($n, $depth);
                    break;
            }
        }
        return $out;
    }

    private function renderText(string $s, int $depth): string
    {
        if ($depth > self::MAX_DEPTH || $s === '') {
            return $s;
        }
        return $this->render($this->parse($s), $depth);
    }

    /** @param array<string,mixed> $n */
    private function renderVariant(array $n, int $depth): string
    {
        /** @var array<int,array<int,array<string,mixed>>> $alts */
        $alts = $n['alts'];

        // {2$$__wildcard__} — draw N distinct entries from the wildcard itself.
        if (count($alts) === 1 && count($alts[0]) === 1 && $alts[0][0]['t'] === 'wild') {
            $pool = $this->wildcardValues((string) $alts[0][0]['name']);
            if ($pool) {
                $k = $this->pickCount((int) $n['lo'], (int) $n['hi'], count($pool));
                $picked = $this->sampleDistinct($pool, $k);
                $rendered = array_map(fn(string $v): string => $this->renderText($v, $depth + 1), $picked);
                return implode((string) $n['sep'], $rendered);
            }
        }

        $count = count($alts);
        if ($count === 0) {
            return '';
        }
        $k = $this->pickCount((int) $n['lo'], (int) $n['hi'], $count);
        if ($k <= 0) {
            return '';
        }

        /** @var array<int,float> $weights */
        $weights = $n['w'];
        $idx = $this->weightedSampleDistinct($weights, $k);

        $parts = [];
        foreach ($idx as $i) {
            $parts[] = $this->render($alts[$i], $depth + 1);
        }
        return implode((string) $n['sep'], $parts);
    }

    private function pickCount(int $lo, int $hi, int $max): int
    {
        if ($hi === 0) {
            $hi = $max;
        }
        $lo = max(0, min($lo, $max));
        $hi = max($lo, min($hi, $max));
        return $lo === $hi ? $lo : $lo + $this->rand($hi - $lo + 1);
    }

    /**
     * @param array<int,float> $weights
     * @return array<int,int>
     */
    private function weightedSampleDistinct(array $weights, int $k): array
    {
        $pool = $weights;
        $out = [];
        for ($i = 0; $i < $k && $pool; $i++) {
            $total = array_sum($pool);
            if ($total <= 0) {
                $keys = array_keys($pool);
                $pick = $keys[$this->rand(count($keys))];
            } else {
                $r = $this->randFloat() * $total;
                $pick = array_key_first($pool);
                foreach ($pool as $idx => $w) {
                    $r -= $w;
                    if ($r <= 0) {
                        $pick = $idx;
                        break;
                    }
                }
            }
            $out[] = (int) $pick;
            unset($pool[$pick]);
        }
        return $out;
    }

    /**
     * @param array<int,string> $pool
     * @return array<int,string>
     */
    private function sampleDistinct(array $pool, int $k): array
    {
        $pool = array_values($pool);
        $out = [];
        for ($i = 0; $i < $k && $pool; $i++) {
            $j = $this->rand(count($pool));
            $out[] = $pool[$j];
            array_splice($pool, $j, 1);
        }
        return $out;
    }

    private function renderWildcard(string $name, int $depth): string
    {
        $vals = $this->wildcardValues($name);
        if (!$vals) {
            return '__' . $name . '__';
        }
        $v = $vals[$this->rand(count($vals))];
        return $this->renderText($v, $depth + 1);
    }

    /** @return array<int,string> */
    private function wildcardValues(string $name): array
    {
        $all = self::wildcards();
        $key = strtolower($name);
        $matched = [];

        if (str_contains($key, '*')) {
            $re = '/^' . str_replace('\*', '.*', preg_quote($key, '/')) . '$/u';
            foreach ($all as $k => $w) {
                if (preg_match($re, $k)) {
                    $matched[] = $w;
                }
            }
        } elseif (isset($all[$key])) {
            $matched[] = $all[$key];
        }

        $vals = [];
        foreach ($matched as $w) {
            $this->deps[$w['name']] = $w['revision'];
            foreach (preg_split('/\R/u', (string) $w['body']) ?: [] as $line) {
                $line = trim($line);
                if ($line !== '' && !str_starts_with($line, '#')) {
                    $vals[] = $line;
                }
            }
        }
        return $vals;
    }

    /** @return array<string,array{body:string,revision:int,name:string}> */
    private static function wildcards(): array
    {
        if (self::$wildcardCache !== null) {
            return self::$wildcardCache;
        }
        $out = [];
        foreach (DB::all('SELECT name, body, revision FROM wildcards') as $r) {
            $out[strtolower((string) $r['name'])] = [
                'name'     => (string) $r['name'],
                'body'     => (string) $r['body'],
                'revision' => (int) $r['revision'],
            ];
        }
        self::$wildcardCache = $out;
        return $out;
    }

    // -----------------------------------------------------------------------
    // Combinatorial enumeration
    // -----------------------------------------------------------------------

    /**
     * @param array<int,array<string,mixed>> $nodes
     * @return array<int,string>
     */
    private function enumerate(array $nodes, int $depth): array
    {
        $acc = [''];
        foreach ($nodes as $n) {
            $pieces = match ($n['t']) {
                'lit'   => [(string) $n['v']],
                'slot'  => [$this->slots[(string) $n['name']] ?? ''],
                'wild'  => $this->wildcardValues((string) $n['name']) ?: ['__' . $n['name'] . '__'],
                'var'   => [isset($this->vars[(string) $n['name']]) ? $this->vars[(string) $n['name']] : (string) ($n['default'] ?? '')],
                'assign' => [''],
                'variant' => $this->enumerateVariant($n, $depth),
                default => [''],
            };

            $next = [];
            foreach ($acc as $a) {
                foreach ($pieces as $p) {
                    $next[] = $a . $p;
                    if (count($next) > self::MAX_COMBOS) {
                        break 2;
                    }
                }
            }
            $acc = $next;
        }
        return $acc;
    }

    /**
     * @param array<string,mixed> $n
     * @return array<int,string>
     */
    private function enumerateVariant(array $n, int $depth): array
    {
        if ($depth > self::MAX_DEPTH) {
            return [''];
        }
        /** @var array<int,array<int,array<string,mixed>>> $alts */
        $alts = $n['alts'];

        if (count($alts) === 1 && count($alts[0]) === 1 && $alts[0][0]['t'] === 'wild') {
            return $this->wildcardValues((string) $alts[0][0]['name']) ?: [''];
        }

        $out = [];
        foreach ($alts as $a) {
            foreach ($this->enumerate($a, $depth + 1) as $s) {
                $out[] = $s;
                if (count($out) > self::MAX_COMBOS) {
                    return $out;
                }
            }
        }
        return $out ?: [''];
    }

    // -----------------------------------------------------------------------
    // Deterministic RNG (xorshift32 — same seed always gives the same prompt)
    // -----------------------------------------------------------------------

    private function nextRand(): int
    {
        $x = $this->rngState & 0xFFFFFFFF;
        $x ^= ($x << 13) & 0xFFFFFFFF;
        $x ^= ($x >> 17);
        $x ^= ($x << 5) & 0xFFFFFFFF;
        if ($x === 0) {
            $x = 0x9E3779B9;
        }
        $this->rngState = $x & 0xFFFFFFFF;
        return $this->rngState;
    }

    private function rand(int $n): int
    {
        return $n <= 1 ? 0 : $this->nextRand() % $n;
    }

    private function randFloat(): float
    {
        return $this->nextRand() / 4294967296.0;
    }
}
