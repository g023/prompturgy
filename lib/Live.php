<?php
/**
 * Prompturgy — the live trace board.
 *
 * A model call is a single blocking HTTP request on the PHP side, so there is
 * no way to push anything back down the same connection: Http::send() writes
 * one JSON blob and exits. But the *provider* connection is a stream, and PHP
 * sees every chunk as it arrives. So the reasoning is written sideways — into a
 * small JSON file keyed by a nonce the browser generated before it asked — and
 * the browser polls that file on a second, cheap connection while the first one
 * is still waiting.
 *
 * Deliberately not SQLite: this is written several times a second per call and
 * read just as often, and none of it is worth a WAL commit. The durable copy is
 * the llm_runs row written once at the end. These files are scratch, swept an
 * hour after they go cold.
 *
 * @author  g023 (github.com/g023)
 * @license MIT
 */

declare(strict_types=1);

final class Live
{
    /** Nothing is written unless a trace is open, so the whole thing is opt-in. */
    private static string $trace = '';

    /** @var array<string,mixed> */
    private static array $state = [];

    private static float $lastFlush = 0.0;

    /** How often the scratch file is rewritten while deltas pour in. */
    private const FLUSH_EVERY = 0.20;

    /** Scratch files older than this are swept on the next begin(). */
    private const TTL = 3600;

    /** A trace id is a browser-generated nonce; never trust it as a path. */
    public static function safe(string $trace): string
    {
        $t = preg_replace('/[^A-Za-z0-9_-]/', '', $trace) ?? '';
        return substr($t, 0, 64);
    }

    private static function dir(): string
    {
        $d = PC_DATA . '/live';
        if (!is_dir($d)) {
            // Two users reach this directory in a normal install: the web server
            // during a call, and whoever runs the CLI tools. Whichever gets here
            // first must not lock the other out, so the mode is copied from the
            // data directory rather than chosen — if the operator opened data/
            // up enough for PHP to write the database, this is writable too.
            // Keeping the files unreachable is data/.htaccess's job, not this
            // mode's. mkdir's mode is masked by the umask, hence the chmod.
            $mode = ($p = @fileperms(PC_DATA)) !== false ? ($p & 0777) : 0770;
            @mkdir($d, $mode, true);
            @chmod($d, $mode);
        }
        return $d;
    }

    private static function path(string $trace): string
    {
        return self::dir() . '/' . $trace . '.json';
    }

    public static function open(): bool
    {
        return self::$trace !== '';
    }

    /**
     * Start a trace. Everything the browser needs to render a useful "working…"
     * panel is known here, before a single token has come back.
     *
     * @param array<string,mixed> $info
     */
    public static function begin(string $trace, array $info = []): void
    {
        $trace = self::safe($trace);
        if ($trace === '') {
            return;
        }
        self::sweep();
        self::$trace = $trace;
        self::$state = [
            'trace'      => $trace,
            'op'         => (string) ($info['op'] ?? ''),
            'provider'   => (string) ($info['provider'] ?? ''),
            'model'      => (string) ($info['model'] ?? ''),
            'streaming'  => (bool) ($info['streaming'] ?? false),
            'started_at' => microtime(true),
            'updated_at' => microtime(true),
            'phase'      => 'waiting',
            'done'       => false,
            'ok'         => null,
            'reasoning'  => '',
            'answer'     => '',
            'steps'      => [],
            'error'      => '',
            'run_id'     => 0,
            'seq'        => 0,
        ];
        self::flush(true);
    }

    /**
     * Where the call has got to. The browser shows this verbatim, so the words
     * are for a person: "reading your prompt", not "state=2".
     */
    public static function phase(string $phase): void
    {
        if (!self::open() || self::$state['phase'] === $phase) {
            return;
        }
        self::$state['phase'] = $phase;
        self::flush(true);
    }

    /** Append streamed text to one of the two running transcripts. */
    public static function delta(string $field, string $text): void
    {
        if (!self::open() || $text === '' || !in_array($field, ['reasoning', 'answer'], true)) {
            return;
        }
        // A runaway reasoning trace must not fill the disk or the poll response.
        if (mb_strlen((string) self::$state[$field]) < 60000) {
            self::$state[$field] .= $text;
        }
        // Thinking supersedes only the two phases that mean "nothing yet"; a
        // call that has started writing and then thinks again stays on 'writing'
        // rather than flickering between the two.
        if ($field === 'reasoning' && in_array(self::$state['phase'], ['waiting', 'sending'], true)) {
            self::$state['phase'] = 'thinking';
        }
        if ($field === 'answer' && self::$state['phase'] !== 'writing') {
            self::$state['phase'] = 'writing';
        }
        self::flush(false);
    }

    /**
     * A discrete thing that happened — a web search, a tool call, a retry.
     * These read as a timeline beside the prose.
     */
    public static function step(string $kind, string $text, string $url = ''): void
    {
        if (!self::open() || count(self::$state['steps']) >= 60) {
            return;
        }
        self::$state['steps'][] = [
            'kind' => $kind,
            'text' => mb_substr($text, 0, 300),
            'url'  => $url,
            'at'   => round(microtime(true) - (float) self::$state['started_at'], 2),
        ];
        self::flush(true);
    }

    /** @param array<string,mixed> $res */
    public static function end(array $res): void
    {
        if (!self::open()) {
            return;
        }
        self::$state['done']   = true;
        self::$state['ok']     = (bool) ($res['ok'] ?? false);
        self::$state['error']  = (string) ($res['error'] ?? '');
        self::$state['phase']  = !empty($res['ok']) ? 'done' : 'failed';
        self::$state['run_id'] = (int) ($res['run_id'] ?? 0);
        self::$state['latency_ms']    = (int) ($res['latency_ms'] ?? 0);
        self::$state['tokens_in']     = (int) ($res['tokens_in'] ?? 0);
        self::$state['tokens_out']    = (int) ($res['tokens_out'] ?? 0);
        self::$state['tokens_cached'] = (int) ($res['tokens_cached'] ?? 0);
        // A non-streaming provider produces the whole reasoning at once; the
        // browser's last poll should still see it rather than an empty panel.
        if (self::$state['reasoning'] === '' && ($res['reasoning'] ?? '') !== '') {
            self::$state['reasoning'] = mb_substr((string) $res['reasoning'], 0, 60000);
        }
        if (self::$state['answer'] === '' && ($res['text'] ?? '') !== '') {
            self::$state['answer'] = mb_substr((string) $res['text'], 0, 20000);
        }
        self::flush(true);
        self::$trace = '';
    }

    /** Close a trace that died on an exception, so the browser stops waiting. */
    public static function abort(string $error): void
    {
        if (!self::open()) {
            return;
        }
        self::end(['ok' => false, 'error' => $error]);
    }

    /** @return array<string,mixed>|null */
    public static function read(string $trace): ?array
    {
        $trace = self::safe($trace);
        if ($trace === '') {
            return null;
        }
        $f = self::path($trace);
        if (!is_file($f)) {
            return null;
        }
        $raw = @file_get_contents($f);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $j = json_decode($raw, true);
        return is_array($j) ? $j : null;
    }

    /**
     * Written whole and renamed into place: a poll that lands mid-write must
     * never see half a JSON document.
     */
    private static function flush(bool $force): void
    {
        $now = microtime(true);
        if (!$force && ($now - self::$lastFlush) < self::FLUSH_EVERY) {
            return;
        }
        self::$lastFlush = $now;
        self::$state['updated_at'] = $now;
        self::$state['seq'] = (int) self::$state['seq'] + 1;

        $f = self::path((string) self::$state['trace']);
        $tmp = $f . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, Util::json(self::$state)) !== false) {
            @rename($tmp, $f);
        }
    }

    /** Delete cold scratch files. Cheap enough to run at the head of every call. */
    public static function sweep(): void
    {
        $cut = time() - self::TTL;
        foreach (glob(self::dir() . '/*.json*') ?: [] as $f) {
            if (@filemtime($f) < $cut) {
                @unlink($f);
            }
        }
    }
}
