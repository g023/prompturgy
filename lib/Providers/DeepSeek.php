<?php
/**
 * Prompturgy — DeepSeek V4 Flash provider (Responses API).
 *
 * Uses POST /v1/responses, which is where DeepSeek exposes the built-in
 * `web_search` tool and JSON-schema structured output. The response `output`
 * array interleaves reasoning items, commentary messages, web_search_call items
 * and the final answer message (`phase: "final_answer"`). The parser keeps all
 * of it: the final answer is what the caller wanted, and the reasoning around
 * it is what explains the answer, so it is collected rather than skipped.
 *
 * When someone is watching (Live has a trace open) the call is streamed and the
 * same material is narrated to the live board as it arrives. A stream that
 * turns out not to be one — an older endpoint ignoring the flag — is parsed as
 * an ordinary whole-body response, so streaming can never cost correctness.
 *
 * Cache: V4 Flash bills prefix-cache hits at a fraction of fresh input, and a
 * hit needs the *first* bytes to be identical to a previous call. So the stable
 * material (instructions, schema, tool list) goes in fixed positions and the
 * request never carries a timestamp, a nonce or a random ordering. See
 * Conjurer::cacheFrame() for the calling half of that bargain.
 *
 * The API key is read from K.dat at request time and never leaves the server.
 *
 * @author  g023 (github.com/g023)
 * @license MIT
 */

declare(strict_types=1);

final class DeepSeekProvider implements LlmProvider
{
    public function name(): string
    {
        return 'deepseek';
    }

    public function base(): string
    {
        $u = Settings::str('deepseek_url');
        return rtrim($u !== '' ? $u : 'https://api.deepseek.com', '/');
    }

    /** @return array<int,string> */
    public function models(): array
    {
        // Only V4 Flash currently serves the Responses API; V4 Pro is chat-only.
        return ['deepseek-v4-flash'];
    }

    /** @return array<string,mixed> */
    public function available(): array
    {
        $key = Settings::deepseekKey();
        if ($key === '') {
            return ['ok' => false, 'error' => Settings::deepseekKeyError(), 'endpoint' => $this->base(), 'models' => []];
        }

        $t0 = microtime(true);
        $r = LLM::http(
            $this->base() . '/v1/responses',
            Util::json([
                'model' => Settings::str('deepseek_model') ?: 'deepseek-v4-flash',
                'input' => 'ping',
                'max_output_tokens' => 16,
                'reasoning' => ['effort' => 'low'],
            ]),
            ['Content-Type: application/json', 'Authorization: Bearer ' . $key],
            25
        );
        $ms = (int) round((microtime(true) - $t0) * 1000);

        if ($r['status'] === 200) {
            return [
                'ok' => true,
                'latency_ms' => $ms,
                'endpoint' => $this->base(),
                'models' => array_map(static fn(string $m): array => ['name' => $m], $this->models()),
                'key_hint' => substr($key, 0, 6) . '…' . substr($key, -4),
                'error' => '',
            ];
        }

        $j = json_decode($r['body'], true);
        $msg = $j['error']['message'] ?? ($r['error'] !== '' ? $r['error'] : 'HTTP ' . $r['status']);
        return ['ok' => false, 'latency_ms' => $ms, 'endpoint' => $this->base(), 'models' => [], 'error' => (string) $msg];
    }

    /**
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    public function complete(string $prompt, array $opts = []): array
    {
        $key = Settings::deepseekKey();
        $model = (string) ($opts['model'] ?? Settings::str('deepseek_model'));
        if ($model === '') {
            $model = 'deepseek-v4-flash';
        }
        if ($key === '') {
            return ['ok' => false, 'text' => '', 'error' => Settings::deepseekKeyError(), 'model' => $model];
        }

        $payload = [
            'model'             => $model,
            'input'             => $prompt,
            'max_output_tokens' => (int) ($opts['max_tokens'] ?? Settings::int('deepseek_max_tokens')),
            'temperature'       => Util::clamp((float) ($opts['temperature'] ?? Settings::num('deepseek_temperature')), 0.0, 2.0),
            'top_p'             => Util::clamp((float) ($opts['top_p'] ?? Settings::num('deepseek_top_p')), 0.01, 1.0),
            'reasoning'         => ['effort' => (string) ($opts['effort'] ?? Settings::str('deepseek_effort') ?: 'medium')],
        ];

        $system = trim((string) ($opts['system'] ?? ''));
        if ($system !== '') {
            $payload['instructions'] = $system;
        }

        // Structured output: the Responses API takes the schema under text.format.
        if (!empty($opts['schema']) && is_array($opts['schema'])) {
            $payload['text'] = [
                'format' => [
                    'type'   => 'json_schema',
                    'name'   => (string) ($opts['schema_name'] ?? 'result'),
                    'strict' => true,
                    'schema' => $opts['schema'],
                ],
            ];
        } elseif (!empty($opts['json'])) {
            $payload['text'] = ['format' => ['type' => 'json_object']];
        }

        // Built-in web search — lets the model check what actually works on a
        // model released after its training cutoff.
        $wantSearch = array_key_exists('web_search', $opts)
            ? (bool) $opts['web_search']
            : Settings::bool('deepseek_web_search');

        if ($wantSearch) {
            $payload['tools'] = [['type' => 'web_search']];
            $payload['tool_choice'] = 'auto';
            // Searching burns output tokens on reasoning + tool calls; without
            // headroom the model never reaches its final answer.
            $payload['max_output_tokens'] = max(6000, (int) $payload['max_output_tokens'] * 4);
        }

        $stream = LLM::wantsStream('deepseek', $opts);
        $done = null;          // the `response.completed` payload, if it arrives
        $sse = '';             // SSE reassembly buffer
        $liveReasoning = '';
        $liveAnswer = '';
        $onChunk = null;

        if ($stream) {
            $payload['stream'] = true;
            $onChunk = function (string $chunk) use (&$sse, &$done, &$liveReasoning, &$liveAnswer): void {
                $sse .= $chunk;
                // Frames are separated by a blank line; anything after the last
                // one is a partial frame and stays in the buffer.
                while (($cut = strpos($sse, "\n\n")) !== false) {
                    $frame = substr($sse, 0, $cut);
                    $sse = substr($sse, $cut + 2);
                    $ev = $this->sseEvent($frame);
                    if ($ev === null) {
                        continue;
                    }
                    [$type, $data] = $ev;
                    $this->narrate($type, $data, $liveReasoning, $liveAnswer, $done);
                }
            };
        }

        $r = LLM::http(
            $this->base() . '/v1/responses',
            Util::json($payload),
            ['Content-Type: application/json', 'Authorization: Bearer ' . $key],
            (int) ($opts['timeout'] ?? Settings::int('deepseek_timeout')),
            $onChunk
        );

        if ($r['status'] !== 200) {
            $j = json_decode($r['body'], true);
            $msg = $j['error']['message'] ?? ($r['error'] !== '' ? $r['error'] : 'HTTP ' . $r['status']);
            return ['ok' => false, 'text' => '', 'error' => 'DeepSeek: ' . (string) $msg, 'model' => $model];
        }

        if ($stream) {
            // Best case: the terminal event carried the whole assembled
            // response, and it parses exactly like a non-streamed one.
            if (is_array($done)) {
                $out = $this->parseObject($done, $model);
                $out['streamed'] = true;
                return $out;
            }
            // The endpoint ignored `stream` and sent one JSON document.
            $whole = json_decode($r['body'], true);
            if (is_array($whole) && (isset($whole['output']) || isset($whole['output_text']))) {
                return $this->parseObject($whole, $model);
            }
            // Neither — but we watched every delta go past, so the deltas are
            // the answer. Losing the token counts beats losing the reply.
            if ($liveAnswer !== '') {
                return [
                    'ok' => true, 'text' => $liveAnswer, 'error' => '', 'model' => $model,
                    'tokens_in' => 0, 'tokens_out' => 0, 'tokens_cached' => 0,
                    'citations' => [], 'searches' => 0, 'streamed' => true,
                    'reasoning' => $liveReasoning, 'trace' => [],
                ];
            }
        }

        return $this->parse($r['body'], $model);
    }

    /**
     * Split one SSE frame into [event, decoded data]. Returns null for frames
     * that carry no JSON — comments, keepalives and the `[DONE]` sentinel.
     *
     * @return array{0:string,1:array<string,mixed>}|null
     */
    private function sseEvent(string $frame): ?array
    {
        $event = '';
        $data = '';
        foreach (explode("\n", $frame) as $line) {
            $line = rtrim($line, "\r");
            if (str_starts_with($line, 'event:')) {
                $event = trim(substr($line, 6));
            } elseif (str_starts_with($line, 'data:')) {
                $data .= trim(substr($line, 5));
            }
        }
        if ($data === '' || $data === '[DONE]') {
            return null;
        }
        $j = json_decode($data, true);
        if (!is_array($j)) {
            return null;
        }
        // Some builds omit the `event:` line and put the name in the payload.
        if ($event === '') {
            $event = (string) ($j['type'] ?? '');
        }
        return [$event, $j];
    }

    /**
     * One streamed event, turned into something a person can watch.
     *
     * @param array<string,mixed> $data
     * @param array<string,mixed>|null $done
     */
    private function narrate(string $type, array $data, string &$reasoning, string &$answer, ?array &$done): void
    {
        $delta = (string) ($data['delta'] ?? '');

        if (str_contains($type, 'reasoning') && str_ends_with($type, '.delta')) {
            $reasoning .= $delta;
            Live::delta('reasoning', $delta);
            return;
        }
        if ($type === 'response.output_text.delta') {
            $answer .= $delta;
            Live::delta('answer', $delta);
            return;
        }
        if ($type === 'response.output_item.added') {
            $item = (array) ($data['item'] ?? []);
            if (($item['type'] ?? '') === 'web_search_call') {
                Live::phase('searching');
                Live::step('search', 'Searching the web…');
            }
            return;
        }
        if ($type === 'response.output_item.done') {
            $item = (array) ($data['item'] ?? []);
            if (($item['type'] ?? '') === 'web_search_call') {
                $action = (array) ($item['action'] ?? []);
                foreach ((array) ($action['queries'] ?? []) as $q) {
                    if (!str_starts_with((string) $q, 'ws_call_id=')) {
                        Live::step('query', (string) $q);
                    }
                }
                if (($action['type'] ?? '') === 'open_page' && !empty($action['url'])) {
                    $u = preg_replace('/#ws_call_id=.*$/', '', (string) $action['url']) ?? '';
                    Live::step('page', $u, $u);
                }
            }
            return;
        }
        if ($type === 'response.completed' || $type === 'response.incomplete') {
            $done = (array) ($data['response'] ?? $data);
            return;
        }
        if ($type === 'response.failed' || $type === 'error') {
            $msg = (string) ($data['response']['error']['message'] ?? $data['error']['message'] ?? 'stream failed');
            Live::step('error', $msg);
        }
    }

    /** @return array<string,mixed> */
    private function parse(string $body, string $model): array
    {
        $j = json_decode($body, true);
        if (!is_array($j)) {
            return ['ok' => false, 'text' => '', 'error' => 'Unparseable DeepSeek response.', 'model' => $model];
        }
        return $this->parseObject($j, $model);
    }

    /**
     * Walk the assembled `output` array.
     *
     * Three kinds of thing come back and all three are kept: the final answer
     * (what the caller asked for), the reasoning and interim commentary (why
     * the answer is what it is) and the search calls (where it looked).
     *
     * @param array<string,mixed> $j
     * @return array<string,mixed>
     */
    private function parseObject(array $j, string $model): array
    {
        if (isset($j['error']) && $j['error']) {
            return ['ok' => false, 'text' => '', 'error' => (string) ($j['error']['message'] ?? 'error'), 'model' => $model];
        }

        $final = '';
        $anyText = '';
        $citations = [];
        $searches = 0;
        $reasoning = [];
        $trace = [];

        foreach ($j['output'] ?? [] as $item) {
            $type = (string) ($item['type'] ?? '');

            if ($type === 'reasoning') {
                $think = '';
                // Depending on the effort setting the trace arrives either as a
                // summary or as the reasoning text itself; take whichever exists.
                foreach (array_merge((array) ($item['summary'] ?? []), (array) ($item['content'] ?? [])) as $c) {
                    $think .= (string) ($c['text'] ?? '');
                }
                $think = trim($think);
                if ($think !== '') {
                    $reasoning[] = $think;
                    $trace[] = ['kind' => 'reasoning', 'text' => $think];
                }
                continue;
            }

            if ($type === 'web_search_call') {
                $searches++;
                $action = $item['action'] ?? [];
                if (($action['type'] ?? '') === 'open_page' && !empty($action['url'])) {
                    $url = preg_replace('/#ws_call_id=.*$/', '', (string) $action['url']) ?? '';
                    $citations[] = ['type' => 'page', 'url' => $url];
                    $trace[] = ['kind' => 'page', 'text' => $url, 'url' => $url];
                } elseif (!empty($action['queries'])) {
                    foreach ((array) $action['queries'] as $q) {
                        $q = (string) $q;
                        if (!str_starts_with($q, 'ws_call_id=')) {
                            $citations[] = ['type' => 'query', 'url' => '', 'query' => $q];
                            $trace[] = ['kind' => 'query', 'text' => $q];
                        }
                    }
                }
                continue;
            }

            if ($type !== 'message') {
                continue;
            }

            $chunk = '';
            foreach ($item['content'] ?? [] as $c) {
                if (($c['type'] ?? '') === 'output_text') {
                    $chunk .= (string) ($c['text'] ?? '');
                }
                foreach ($c['annotations'] ?? [] as $a) {
                    if (!empty($a['url'])) {
                        $citations[] = [
                            'type'  => 'citation',
                            'url'   => (string) $a['url'],
                            'title' => (string) ($a['title'] ?? ''),
                        ];
                    }
                }
            }

            $anyText = $chunk !== '' ? $chunk : $anyText;
            if (($item['phase'] ?? '') === 'final_answer') {
                $final .= $chunk;
            } elseif (trim($chunk) !== '') {
                // A message that is not the final answer is the model thinking
                // out loud. It used to be dropped; it is often the most
                // readable part of the trace.
                $reasoning[] = trim($chunk);
                $trace[] = ['kind' => 'commentary', 'text' => trim($chunk)];
            }
        }

        if ($final === '') {
            $final = (string) ($j['output_text'] ?? $anyText);
        }

        $incomplete = (string) ($j['incomplete_details']['reason'] ?? '');
        $err = '';
        if ($final === '') {
            $err = $incomplete !== ''
                ? 'DeepSeek returned no final answer (' . $incomplete . '). Try raising Max tokens.'
                : 'DeepSeek returned no final answer.';
        }

        // de-duplicate citations by url/query
        $seen = [];
        $cites = [];
        foreach ($citations as $c) {
            $k = ($c['url'] ?? '') . '|' . ($c['query'] ?? '');
            if ($k !== '|' && !isset($seen[$k])) {
                $seen[$k] = true;
                $cites[] = $c;
            }
        }

        $usage = (array) ($j['usage'] ?? []);

        return [
            'ok'         => $final !== '',
            'text'       => $final,
            'error'      => $err,
            'model'      => (string) ($j['model'] ?? $model),
            'tokens_in'  => (int) ($usage['input_tokens'] ?? 0),
            'tokens_out' => (int) ($usage['output_tokens'] ?? 0),
            // The number to tune prompt ordering against. DeepSeek reports it
            // under two names depending on which API surface answered.
            'tokens_cached' => (int) ($usage['input_tokens_details']['cached_tokens']
                ?? $usage['prompt_cache_hit_tokens'] ?? 0),
            'citations'  => array_slice($cites, 0, 24),
            'searches'   => $searches,
            'reasoning'  => trim(implode("\n\n", $reasoning)),
            'trace'      => $trace,
        ];
    }
}
