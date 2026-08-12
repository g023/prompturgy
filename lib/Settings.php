<?php
/**
 * Prompturgy — settings store with typed defaults.
 *
 * @author  g023 (github.com/g023)
 * @license MIT
 */

declare(strict_types=1);

final class Settings
{
    /** @var array<string,mixed>|null */
    private static ?array $cache = null;

    /** @return array<string,mixed> */
    public static function defaults(): array
    {
        return [
            // --- provider selection -------------------------------------
            'provider'            => 'ollama',        // ollama | deepseek
            'fallback_provider'   => '',              // '' | ollama | deepseek

            // --- ollama --------------------------------------------------
            // Sampling is deliberately *not* shared with DeepSeek: a 2B local
            // model and a hosted frontier model want completely different
            // temperatures, and one slider for both meant tuning one broke the
            // other. Every knob below is scoped to its provider.
            'ollama_url'          => 'http://127.0.0.1:11434',
            'ollama_model'        => 'qwen3.5:2b',
            'ollama_keep_alive'   => '5m',
            'ollama_timeout'      => 180,
            'ollama_temperature'  => 0.85,
            'ollama_top_p'        => 0.92,
            'ollama_top_k'        => 40,
            'ollama_repeat_penalty' => 1.08,
            'ollama_num_ctx'      => 8192,
            'ollama_max_tokens'   => 1400,
            'ollama_seed'         => '',              // '' = random each call

            // --- deepseek ------------------------------------------------
            'deepseek_url'        => 'https://api.deepseek.com',
            'deepseek_model'      => 'deepseek-v4-flash',
            'deepseek_web_search' => false,
            'deepseek_effort'     => 'medium',        // low | medium | high
            'deepseek_timeout'    => 300,
            'deepseek_temperature' => 0.7,
            'deepseek_top_p'      => 0.95,
            'deepseek_max_tokens' => 2400,
            // V4 Flash bills a prefix-cache hit at a fraction of fresh input,
            // and a hit requires the opening bytes of the request to be
            // identical to a previous one. With this on, every operation is
            // assembled stable-part-first so consecutive calls of the same kind
            // share as long a prefix as possible. Off restores the older
            // ordering, which reads more naturally but caches badly.
            'deepseek_cache_optimize' => true,

            // --- reasoning -----------------------------------------------
            // Stream the call so the model's thinking can be watched as it
            // happens. Costs nothing extra; the reply is reassembled either way.
            'live_reasoning'      => true,
            // Show the thinking alongside finished answers, not just live.
            'show_reasoning'      => true,

            // --- behaviour -----------------------------------------------
            'default_target'      => 'krea2',
            'auto_rate'           => true,            // LLM rates when user hasn't
            'auto_tag'            => true,
            'auto_title'          => true,
            'self_critique'       => true,            // model grades its own output
            'auto_rate_delay'     => 0,
            'style_persona'       => 'cinematic photographer',
            'system_extra'        => '',

            // --- the system prompt ---------------------------------------
            // Empty means "use the generated default". Anything else is the
            // operator's own template, expanded through Conjurer::expandSystem.
            'system_template'     => '',

            // --- interface -----------------------------------------------
            'theme'               => 'auto',          // auto | dark | light
            'accent'              => '#4f7cf0',
            'reduce_motion'       => false,
            'page_size'           => 40,
            'glass_intensity'     => 2,
        ];
    }

    /** @return array<string,mixed> */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $out = self::defaults();
        foreach (DB::all('SELECT key, value FROM settings') as $r) {
            $k = (string) $r['key'];
            if (!array_key_exists($k, $out)) {
                continue; // ignore stale keys
            }
            $v = json_decode((string) $r['value'], true);
            $out[$k] = self::coerce($out[$k], $v);
        }
        self::$cache = $out;
        return $out;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $all = self::all();
        return array_key_exists($key, $all) ? $all[$key] : $default;
    }

    public static function str(string $key): string
    {
        $v = self::get($key, '');
        return is_scalar($v) ? (string) $v : '';
    }

    public static function num(string $key): float
    {
        $v = self::get($key, 0);
        return is_numeric($v) ? (float) $v : 0.0;
    }

    public static function int(string $key): int
    {
        return (int) round(self::num($key));
    }

    public static function bool(string $key): bool
    {
        return (bool) self::get($key, false);
    }

    // -----------------------------------------------------------------------
    // Provider-scoped sampling
    //
    // Callers that are provider-agnostic (the Conjurer, mostly) ask for a bare
    // knob name — 'temperature' — and get whichever provider is actually going
    // to serve the request. Knobs a provider does not have simply do not exist
    // in defaults(), and the accessor falls back to the other provider's value
    // so nothing ever reads 0.
    // -----------------------------------------------------------------------

    /** Resolve a bare sampling key to the scoped key for a provider. */
    public static function samplingKey(string $key, ?string $provider = null): string
    {
        $provider = $provider !== null && $provider !== '' ? $provider : self::str('provider');
        $defaults = self::defaults();
        foreach ([$provider === 'deepseek' ? 'deepseek_' : 'ollama_', 'ollama_', 'deepseek_'] as $prefix) {
            if (array_key_exists($prefix . $key, $defaults)) {
                return $prefix . $key;
            }
        }
        return $key;
    }

    public static function sNum(string $key, ?string $provider = null): float
    {
        return self::num(self::samplingKey($key, $provider));
    }

    public static function sInt(string $key, ?string $provider = null): int
    {
        return self::int(self::samplingKey($key, $provider));
    }

    public static function sStr(string $key, ?string $provider = null): string
    {
        return self::str(self::samplingKey($key, $provider));
    }

    /** @param array<string,mixed> $values */
    public static function setMany(array $values): void
    {
        $defaults = self::defaults();
        DB::tx(static function () use ($values, $defaults): void {
            foreach ($values as $k => $v) {
                if (!array_key_exists($k, $defaults)) {
                    continue;
                }
                $v = self::coerce($defaults[$k], $v);
                DB::run(
                    "INSERT INTO settings(key,value,updated_at) VALUES(:k,:v,datetime('now'))
                     ON CONFLICT(key) DO UPDATE SET value=:v, updated_at=datetime('now')",
                    [
                        ':k' => $k,
                        ':v' => (string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    ]
                );
            }
        });
        self::$cache = null;
    }

    public static function reset(): void
    {
        DB::run('DELETE FROM settings');
        self::$cache = null;
    }

    /** Keep the stored value the same PHP type as the default. */
    private static function coerce(mixed $default, mixed $value): mixed
    {
        if ($value === null) {
            return $default;
        }
        if (is_bool($default)) {
            if (is_string($value)) {
                return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
            }
            return (bool) $value;
        }
        if (is_int($default)) {
            return is_numeric($value) ? (int) round((float) $value) : $default;
        }
        if (is_float($default)) {
            return is_numeric($value) ? (float) $value : $default;
        }
        if (is_string($default)) {
            return is_scalar($value) ? (string) $value : $default;
        }
        return $value;
    }

    /**
     * Why deepseekKey() came back empty, phrased for whoever has to fix it.
     * Returns '' when the key is fine. The unreadable case is the common one:
     * K.dat is typically mode 0600 owned by the shell user while PHP runs as
     * the web server user, so the file is right there and still unopenable.
     */
    public static function deepseekKeyError(): string
    {
        if (!file_exists(PC_KEYFILE)) {
            return 'K.dat not found at ' . PC_KEYFILE . '.';
        }
        if (!is_readable(PC_KEYFILE)) {
            $who  = function_exists('posix_geteuid')
                ? (posix_getpwuid(posix_geteuid())['name'] ?? 'the web server user')
                : 'the web server user';
            $mode = ($p = @fileperms(PC_KEYFILE)) !== false ? substr(sprintf('%o', $p), -4) : '????';
            $owner = function_exists('posix_getpwuid') && ($u = @fileowner(PC_KEYFILE)) !== false
                ? (posix_getpwuid($u)['name'] ?? (string) $u)
                : 'another user';
            return 'K.dat exists but PHP (running as ' . $who . ') cannot read it: '
                . 'mode ' . $mode . ', owned by ' . $owner . '. '
                . 'Fix with: sudo chgrp ' . $who . ' ' . PC_KEYFILE . ' && sudo chmod 640 ' . PC_KEYFILE;
        }
        if (self::deepseekKey() === '') {
            return 'K.dat is readable but holds no API key.';
        }
        return '';
    }

    /** The DeepSeek API key lives in K.dat, never in the database or the DOM. */
    public static function deepseekKey(): string
    {
        if (!is_readable(PC_KEYFILE)) {
            return '';
        }
        $k = trim((string) file_get_contents(PC_KEYFILE));
        // Tolerate `KEY=value`, quoted, or bare formats.
        if (preg_match('/(sk-[A-Za-z0-9_\-]{8,})/', $k, $m)) {
            return $m[1];
        }
        return $k;
    }
}
