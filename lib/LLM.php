<?php
/**
 * Prompturgy — provider-agnostic LLM facade.
 *
 * Every call goes through here so that (a) the operator can swap between a
 * local Ollama model and DeepSeek V4 Flash without any calling code changing,
 * (b) every request is logged to llm_runs for provenance, and (c) a failed
 * provider can transparently fall back to the other one.
 *
 * @author  g023 (github.com/g023)
 * @license MIT
 */

declare(strict_types=1);

/**
 * @phpstan-type LlmResult array{
 *   ok:bool, text:string, json:array<mixed>|null, provider:string, model:string,
 *   latency_ms:int, tokens_in:int, tokens_out:int, error:string,
 *   citations:array<int,array<string,string>>, run_id:int
 * }
 */
interface LlmProvider
{
    public function name(): string;

    /** @return array<int,string> */
    public function models(): array;

    public function available(): array;

    /**
     * @param array<string,mixed> $opts  system, schema, temperature, max_tokens, json, web_search…
     * @return array<string,mixed>
     */
    public function complete(string $prompt, array $opts = []): array;
}

final class LLM
{
    public static function provider(?string $name = null): LlmProvider
    {
        $name = $name ?: Settings::str('provider');
        return match ($name) {
            'deepseek' => new DeepSeekProvider(),
            default    => new OllamaProvider(),
        };
    }

    /** @return array<int,string> */
    public static function providerNames(): array
    {
        return ['ollama', 'deepseek'];
    }

    /**
     * Run a completion with logging and optional fallback.
     *
     * @param array<string,mixed> $opts
     *        op          string  label for the run log
     *        system      string  system prompt
     *        schema      array   JSON schema — forces structured output
     *        temperature float
     *        max_tokens  int
     *        web_search  bool    (DeepSeek only)
     *        provider    string  override
     *        prompt_id   int     associate the run with a prompt row
     * @return array<string,mixed>
     */
    public static function run(string $input, array $opts = []): array
    {
        $providerName = (string) ($opts['provider'] ?? Settings::str('provider'));
        $res = self::attempt($providerName, $input, $opts);

        if (!$res['ok']) {
            $fb = Settings::str('fallback_provider');
            if ($fb !== '' && $fb !== $providerName) {
                $res['error'] .= ' — retried on ' . $fb;
                $second = self::attempt($fb, $input, $opts);
                if ($second['ok']) {
                    $second['fell_back_from'] = $providerName;
                    return $second;
                }
            }
        }
        return $res;
    }

    /** @param array<string,mixed> $opts @return array<string,mixed> */
    private static function attempt(string $providerName, string $input, array $opts): array
    {
        $op = (string) ($opts['op'] ?? 'complete');
        $t0 = microtime(true);

        // The browser hands us a nonce before it asks. Everything the model
        // says on the way to its answer is written against that nonce so the
        // page can watch this call happen instead of staring at a spinner.
        $trace = (string) ($opts['trace'] ?? '');
        if ($trace !== '') {
            Live::begin($trace, [
                'op'        => $op,
                'provider'  => $providerName,
                'model'     => (string) ($opts['model'] ?? Settings::str($providerName . '_model')),
                'streaming' => self::wantsStream($providerName, $opts),
            ]);
            Live::phase('sending');
        }

        try {
            $provider = self::provider($providerName);
            $res = $provider->complete($input, $opts);
        } catch (Throwable $e) {
            $res = [
                'ok' => false,
                'text' => '',
                'error' => $e->getMessage(),
                'model' => '',
                'tokens_in' => 0,
                'tokens_out' => 0,
                'citations' => [],
            ];
        }

        $res['provider']   = $providerName;
        $res['latency_ms'] = (int) round((microtime(true) - $t0) * 1000);
        $res['json']       = $res['json'] ?? (isset($res['text']) ? Util::extractJson((string) $res['text']) : null);
        $res['citations']  = $res['citations'] ?? [];
        $res['error']      = (string) ($res['error'] ?? '');
        $res['reasoning']  = (string) ($res['reasoning'] ?? '');
        $res['trace']      = is_array($res['trace'] ?? null) ? $res['trace'] : [];
        $res['tokens_cached'] = (int) ($res['tokens_cached'] ?? 0);

        $res['run_id'] = self::log($op, $providerName, $input, $res, $opts);
        Live::end($res);
        return $res;
    }

    /**
     * Streaming is what makes the live panel live, but it is not free: a
     * streamed reply has to be reassembled, and a provider that silently
     * ignores the flag would break every structured call. Both providers below
     * fall back to whole-body parsing if the stream turns out not to be one, so
     * the only real question is whether anyone is watching.
     *
     * @param array<string,mixed> $opts
     */
    public static function wantsStream(string $providerName, array $opts): bool
    {
        if (($opts['trace'] ?? '') === '') {
            return false;   // nobody is watching; take the simple path
        }
        return Settings::bool('live_reasoning');
    }

    /** @param array<string,mixed> $res @param array<string,mixed> $opts */
    private static function log(string $op, string $provider, string $input, array $res, array $opts): int
    {
        try {
            return DB::insert('llm_runs', [
                'op'            => $op,
                'provider'      => $provider,
                'model'         => (string) ($res['model'] ?? ''),
                'prompt_id'     => isset($opts['prompt_id']) ? (int) $opts['prompt_id'] : null,
                'ok'            => !empty($res['ok']) ? 1 : 0,
                'error'         => mb_substr((string) ($res['error'] ?? ''), 0, 2000),
                'latency_ms'    => (int) ($res['latency_ms'] ?? 0),
                'tokens_in'     => (int) ($res['tokens_in'] ?? 0),
                'tokens_out'    => (int) ($res['tokens_out'] ?? 0),
                'web_search'    => !empty($opts['web_search']) ? 1 : 0,
                'request_text'  => mb_substr($input, 0, 8000),
                'response_text' => mb_substr((string) ($res['text'] ?? ''), 0, 16000),
                // Kept whole rather than summarised: a reasoning trace is only
                // useful when you can read the step the model actually took.
                'reasoning'     => mb_substr((string) ($res['reasoning'] ?? ''), 0, 32000),
                'trace_json'    => Util::json(array_slice((array) ($res['trace'] ?? []), 0, 60)),
                'tokens_cached' => (int) ($res['tokens_cached'] ?? 0),
                'options_json'  => Util::json([
                    'system'      => mb_substr((string) ($opts['system'] ?? ''), 0, 4000),
                    'temperature' => $opts['temperature'] ?? null,
                    'max_tokens'  => $opts['max_tokens'] ?? null,
                    'schema'      => isset($opts['schema']) ? 'yes' : 'no',
                    'streamed'    => !empty($res['streamed']),
                ]),
            ]);
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Shared cURL transport.
     *
     * With `$onChunk` supplied the body is delivered to the callback as it
     * arrives *and* accumulated, so a streaming caller can narrate the call in
     * real time and still parse the whole thing at the end. The callback is
     * handed raw bytes on no particular boundary — reassembling lines or SSE
     * frames is the caller's job.
     *
     * @param array<int,string> $headers
     * @param null|callable(string):void $onChunk
     * @return array{status:int,body:string,error:string}
     */
    public static function http(string $url, ?string $body, array $headers, int $timeout, ?callable $onChunk = null): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'body' => '', 'error' => 'curl_init failed'];
        }
        $acc = '';
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 12,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_ENCODING       => '',
        ];
        if ($body !== null) {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        if ($onChunk !== null) {
            // RETURNTRANSFER and WRITEFUNCTION are mutually exclusive; with a
            // write callback set, curl_exec returns true and the body is
            // whatever we accumulated ourselves.
            $opts[CURLOPT_RETURNTRANSFER] = false;
            $opts[CURLOPT_WRITEFUNCTION] = static function ($_ch, string $chunk) use (&$acc, $onChunk): int {
                $acc .= $chunk;
                try {
                    $onChunk($chunk);
                } catch (Throwable) {
                    // A failure to narrate must never abort the actual call.
                }
                return strlen($chunk);
            };
            // Compressed streams arrive in useless bursts; ask for plain text.
            $opts[CURLOPT_ENCODING] = 'identity';
        }
        curl_setopt_array($ch, $opts);
        $out = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return [
            'status' => $status,
            'body'   => $onChunk !== null ? $acc : (is_string($out) ? $out : ''),
            'error'  => $err,
        ];
    }

    /** Normalise a base URL the user may have typed loosely (host only, trailing slash…). */
    public static function normaliseBase(string $url, int $defaultPort = 0): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'http://' . $url;
        }
        $url = rtrim($url, '/');
        if ($defaultPort > 0 && !preg_match('#:\d+$#', parse_url($url, PHP_URL_HOST) . ':' . (parse_url($url, PHP_URL_PORT) ?? ''))) {
            if (parse_url($url, PHP_URL_PORT) === null) {
                $url .= ':' . $defaultPort;
            }
        }
        return $url;
    }
}
