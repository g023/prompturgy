<?php
/**
 * Prompturgy — Ollama provider.
 *
 * Talks to /api/chat with `format` set to a JSON schema when structured output
 * is requested (Ollama enforces the grammar server-side, which is what makes
 * small 2B-class models usable for tagging and rating).
 *
 * The server address is configurable so the operator can point at a beefier box
 * on the LAN instead of localhost.
 *
 * @author  g023 (github.com/g023)
 * @license MIT
 */

declare(strict_types=1);

final class OllamaProvider implements LlmProvider
{
    public function name(): string
    {
        return 'ollama';
    }

    public function base(): string
    {
        $u = Settings::str('ollama_url');
        return LLM::normaliseBase($u !== '' ? $u : 'http://127.0.0.1:11434', 11434);
    }

    /** @return array<int,string> */
    public function models(): array
    {
        $r = LLM::http($this->base() . '/api/tags', null, ['Accept: application/json'], 15);
        if ($r['status'] !== 200) {
            return [];
        }
        $j = json_decode($r['body'], true);
        $out = [];
        foreach ($j['models'] ?? [] as $m) {
            if (isset($m['name'])) {
                $out[] = (string) $m['name'];
            }
        }
        sort($out);
        return $out;
    }

    /** @return array<string,mixed> */
    public function available(): array
    {
        $t0 = microtime(true);
        $r = LLM::http($this->base() . '/api/tags', null, ['Accept: application/json'], 8);
        $ms = (int) round((microtime(true) - $t0) * 1000);

        if ($r['status'] === 200) {
            $j = json_decode($r['body'], true);
            $models = [];
            foreach ($j['models'] ?? [] as $m) {
                $models[] = [
                    'name'   => (string) ($m['name'] ?? ''),
                    'size'   => (int) ($m['size'] ?? 0),
                    'params' => (string) ($m['details']['parameter_size'] ?? ''),
                    'quant'  => (string) ($m['details']['quantization_level'] ?? ''),
                ];
            }
            return ['ok' => true, 'latency_ms' => $ms, 'endpoint' => $this->base(), 'models' => $models, 'error' => ''];
        }

        return [
            'ok' => false,
            'latency_ms' => $ms,
            'endpoint' => $this->base(),
            'models' => [],
            'error' => $r['error'] !== '' ? $r['error'] : ('HTTP ' . $r['status']),
        ];
    }

    /**
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    public function complete(string $prompt, array $opts = []): array
    {
        $model = (string) ($opts['model'] ?? Settings::str('ollama_model'));
        if ($model === '') {
            return ['ok' => false, 'text' => '', 'error' => 'No Ollama model selected.', 'model' => ''];
        }

        $messages = [];
        $system = trim((string) ($opts['system'] ?? ''));
        if ($system !== '') {
            $messages[] = ['role' => 'system', 'content' => $system];
        }
        foreach ((array) ($opts['history'] ?? []) as $h) {
            if (isset($h['role'], $h['content'])) {
                $messages[] = ['role' => (string) $h['role'], 'content' => (string) $h['content']];
            }
        }
        $messages[] = ['role' => 'user', 'content' => $prompt];

        $options = [
            'temperature'    => (float) ($opts['temperature'] ?? Settings::num('ollama_temperature')),
            'top_p'          => (float) ($opts['top_p'] ?? Settings::num('ollama_top_p')),
            'top_k'          => (int) ($opts['top_k'] ?? Settings::int('ollama_top_k')),
            'repeat_penalty' => (float) ($opts['repeat_penalty'] ?? Settings::num('ollama_repeat_penalty')),
            'num_ctx'        => (int) ($opts['num_ctx'] ?? Settings::int('ollama_num_ctx')),
            'num_predict'    => (int) ($opts['max_tokens'] ?? Settings::int('ollama_max_tokens')),
        ];
        $seed = (string) ($opts['seed'] ?? Settings::str('ollama_seed'));
        if ($seed !== '' && ctype_digit($seed)) {
            $options['seed'] = (int) $seed;
        }

        $payload = [
            'model'      => $model,
            'messages'   => $messages,
            'stream'     => false,
            'keep_alive' => Settings::str('ollama_keep_alive') ?: '5m',
            'options'    => $options,
        ];

        if (!empty($opts['schema']) && is_array($opts['schema'])) {
            $payload['format'] = $opts['schema'];
        } elseif (!empty($opts['json'])) {
            $payload['format'] = 'json';
        }

        // `think: false` and `format` are mutually exclusive in practice: sending
        // both makes Ollama drop the grammar and answer in free prose, which turns
        // every structured call in this program into a parse failure. Verified
        // against qwen3.5:2b — with `think` omitted the schema is enforced, with
        // `think: false` alongside it the reply is not even JSON. The flag only
        // exists to stop reasoning models emitting a <think> block, and a grammar
        // already makes that impossible, so it is simply dropped when one is set.
        //
        // The one exception is a streamed, schema-free call with someone
        // watching: there the reasoning is the point, so it is left switched on
        // and lifted out of the reply afterwards.
        $stream = LLM::wantsStream('ollama', $opts);
        if (!isset($payload['format']) && !$stream) {
            $payload['think'] = false;
        }

        $onChunk = null;
        $acc = ['content' => '', 'thinking' => '', 'last' => null, 'buf' => ''];

        if ($stream) {
            $payload['stream'] = true;
            $onChunk = function (string $chunk) use (&$acc): void {
                // NDJSON: one JSON object per line, the last line carrying the
                // counts. A chunk can split a line anywhere, so only whole
                // lines are decoded and the remainder is carried forward.
                $acc['buf'] .= $chunk;
                while (($cut = strpos($acc['buf'], "\n")) !== false) {
                    $line = trim(substr($acc['buf'], 0, $cut));
                    $acc['buf'] = substr($acc['buf'], $cut + 1);
                    if ($line === '') {
                        continue;
                    }
                    $j = json_decode($line, true);
                    if (!is_array($j)) {
                        continue;
                    }
                    $acc['last'] = $j;
                    $think = (string) ($j['message']['thinking'] ?? '');
                    $text  = (string) ($j['message']['content'] ?? '');
                    if ($think !== '') {
                        $acc['thinking'] .= $think;
                        Live::delta('reasoning', $think);
                    }
                    if ($text !== '') {
                        $acc['content'] .= $text;
                        Live::delta('answer', $text);
                    }
                }
            };
        }

        $r = LLM::http(
            $this->base() . '/api/chat',
            Util::json($payload),
            ['Content-Type: application/json', 'Accept: application/json'],
            (int) ($opts['timeout'] ?? Settings::int('ollama_timeout')),
            $onChunk
        );

        if ($r['status'] === 200 && $stream) {
            $out = $this->fromStream($acc, $r['body'], $model);
            if ($out !== null) {
                return $out;
            }
        }

        if ($r['status'] !== 200) {
            $msg = $r['error'] !== '' ? $r['error'] : 'HTTP ' . $r['status'];
            $j = json_decode($r['body'], true);
            if (is_array($j) && isset($j['error'])) {
                $msg .= ': ' . (string) $j['error'];
            }
            // `think` is only understood by newer Ollama builds — retry without
            // it, and without the stream, so the retry takes the plain path.
            if (str_contains(strtolower($msg), 'think')) {
                unset($payload['think'], $payload['stream']);
                $r = LLM::http(
                    $this->base() . '/api/chat',
                    Util::json($payload),
                    ['Content-Type: application/json', 'Accept: application/json'],
                    (int) ($opts['timeout'] ?? Settings::int('ollama_timeout'))
                );
                if ($r['status'] === 200) {
                    return $this->parse($r['body'], $model);
                }
            }
            return ['ok' => false, 'text' => '', 'error' => $msg, 'model' => $model];
        }

        return $this->parse($r['body'], $model);
    }

    /**
     * Assemble a streamed reply. Returns null when the body turned out not to
     * be a stream at all, so the caller can parse it the ordinary way.
     *
     * @param array<string,mixed> $acc
     * @return array<string,mixed>|null
     */
    private function fromStream(array $acc, string $body, string $model): ?array
    {
        // A server that ignored `stream` sends one object with no trailing
        // newline, so it is still sitting in the buffer.
        $tail = trim((string) $acc['buf']);
        if ($tail !== '' && ($j = json_decode($tail, true)) && is_array($j)) {
            $acc['last'] = $j;
            $acc['content'] .= (string) ($j['message']['content'] ?? '');
            $acc['thinking'] .= (string) ($j['message']['thinking'] ?? '');
        }
        if ($acc['content'] === '' && $acc['thinking'] === '') {
            return null;
        }
        $last = is_array($acc['last']) ? $acc['last'] : [];
        return $this->shape(
            (string) $acc['content'],
            (string) $acc['thinking'],
            $last,
            $model
        ) + ['streamed' => true];
    }

    /** @return array<string,mixed> */
    private function parse(string $body, string $model): array
    {
        $j = json_decode($body, true);
        if (!is_array($j)) {
            return ['ok' => false, 'text' => '', 'error' => 'Unparseable Ollama response.', 'model' => $model];
        }
        $text = (string) ($j['message']['content'] ?? '');
        if ($text === '' && isset($j['response'])) {
            $text = (string) $j['response'];
        }
        return $this->shape($text, (string) ($j['message']['thinking'] ?? ''), $j, $model);
    }

    /**
     * One envelope, however the text arrived.
     *
     * Reasoning reaches us two ways: newer builds put it in `message.thinking`,
     * and older ones leave a <think> block at the head of the content. Both are
     * lifted out — the block has to come out of the content regardless, because
     * a schema-shaped caller downstream would choke on it.
     *
     * @param array<string,mixed> $meta
     * @return array<string,mixed>
     */
    private function shape(string $text, string $thinking, array $meta, string $model): array
    {
        if (preg_match('#^\s*<think>(.*?)</think>#s', $text, $m) === 1) {
            $thinking = trim($m[1] . "\n" . $thinking);
            $text = trim((string) preg_replace('#^\s*<think>.*?</think>#s', '', $text));
        }
        $thinking = trim($thinking);

        return [
            'ok'         => $text !== '',
            'text'       => $text,
            'error'      => $text === '' ? 'Empty response from model.' : '',
            'model'      => (string) ($meta['model'] ?? $model),
            'tokens_in'  => (int) ($meta['prompt_eval_count'] ?? 0),
            'tokens_out' => (int) ($meta['eval_count'] ?? 0),
            // Ollama has no prefix cache to report; the column stays 0 and the
            // UI knows to say "not applicable" rather than "0% hit".
            'tokens_cached' => 0,
            'citations'  => [],
            'reasoning'  => $thinking,
            'trace'      => $thinking !== '' ? [['kind' => 'reasoning', 'text' => $thinking]] : [],
        ];
    }
}
