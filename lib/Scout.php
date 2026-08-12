<?php
/**
 * Prompturgy — scouting reports and the conversations that grow out of them.
 *
 * A scouting run is the most expensive thing the app does: a slow web search
 * against a paid provider. Printing that once into a panel and throwing it away
 * was a waste of the money and of the reading. So a report is a row, its
 * follow-up questions are rows beside it, and the whole thread is what the
 * Insights tab reads.
 *
 * The markdown file under insights/ is still written — it is how a report
 * leaves the app and reaches a repository — but it is now a *rendering* of the
 * row rather than the only copy. Asking a follow-up rewrites it.
 *
 * @author  g023 (github.com/g023)
 * @license MIT
 */

declare(strict_types=1);

final class Scout
{
    private const DIR = '/insights/targets';

    // -----------------------------------------------------------------------
    // Writing
    // -----------------------------------------------------------------------

    /**
     * Store the result of a scouting run and return the saved report.
     *
     * @param array<string,mixed> $res  a Conjurer::scout() result
     * @return array<string,mixed>
     */
    public static function save(string $target, string $question, array $res): array
    {
        $d = (array) ($res['data'] ?? []);

        $id = DB::insert('scout_reports', [
            'target'         => $target,
            'question'       => $question,
            'title'          => self::titleFor($target, $question),
            'summary'        => (string) ($d['summary'] ?? ''),
            'findings_json'  => Util::json(array_values((array) ($d['findings'] ?? []))),
            'do_json'        => Util::json(array_values((array) ($d['do'] ?? []))),
            'avoid_json'     => Util::json(array_values((array) ($d['avoid'] ?? []))),
            'example'        => (string) ($d['example'] ?? ''),
            'citations_json' => Util::json(array_values((array) ($res['citations'] ?? []))),
            'provider'       => (string) ($res['provider'] ?? ''),
            'model'          => (string) ($res['model'] ?? ''),
            'run_id'         => (int) ($res['run_id'] ?? 0) ?: null,
            'created_at'     => Util::now(),
            'updated_at'     => Util::now(),
        ]);

        $report = self::get($id);
        if ($report === null) {
            throw new RuntimeException('The report was written but could not be read back.');
        }
        return self::writeMarkdown($report);
    }

    /**
     * Ask a follow-up question of an existing report.
     *
     * Both turns are recorded — the question as well as the answer — because a
     * thread you can only half-read is not a thread.
     *
     * @param array<string,mixed> $o  trace, web
     * @return array<string,mixed>    {report, message, ok, error, …}
     */
    public static function ask(int $id, string $question, array $o = []): array
    {
        $report = self::get($id);
        if ($report === null) {
            throw new RuntimeException('That report no longer exists.');
        }
        $question = trim($question);
        if ($question === '') {
            throw new RuntimeException('Ask something first.');
        }

        $res = Conjurer::scoutAsk($report, (array) $report['messages'], $question, $o);
        $d = (array) ($res['data'] ?? []);

        if (!$res['ok'] || trim((string) ($d['answer'] ?? '')) === '') {
            // The question is deliberately not recorded when nothing answered
            // it: a thread of unanswered questions would be replayed to the
            // model on every later turn as though it were context.
            return $res + ['report' => $report, 'message' => null];
        }

        DB::insert('scout_messages', [
            'report_id'  => $id,
            'role'       => 'user',
            'content'    => $question,
            'created_at' => Util::now(),
        ]);

        $msgId = DB::insert('scout_messages', [
            'report_id'      => $id,
            'role'           => 'assistant',
            'content'        => (string) $d['answer'],
            'takeaways_json' => Util::json(array_values((array) ($d['takeaways'] ?? []))),
            'example'        => (string) ($d['example'] ?? ''),
            'citations_json' => Util::json(array_values((array) ($res['citations'] ?? []))),
            'provider'       => (string) ($res['provider'] ?? ''),
            'model'          => (string) ($res['model'] ?? ''),
            'run_id'         => (int) ($res['run_id'] ?? 0) ?: null,
            'latency_ms'     => (int) ($res['latency_ms'] ?? 0),
            'created_at'     => Util::now(),
        ]);

        DB::update('scout_reports', ['updated_at' => Util::now()], 'id = :id', [':id' => $id]);

        $fresh = self::get($id);
        if ($fresh !== null) {
            $fresh = self::writeMarkdown($fresh);
        }

        $msg = DB::one('SELECT * FROM scout_messages WHERE id = ?', [$msgId]);

        return $res + [
            'report'  => $fresh,
            'message' => $msg === null ? null : self::hydrateMessage($msg),
        ];
    }

    public static function pin(int $id, bool $on): void
    {
        DB::update('scout_reports', ['is_pinned' => $on ? 1 : 0, 'updated_at' => Util::now()],
            'id = :id', [':id' => $id]);
    }

    public static function delete(int $id): void
    {
        $row = DB::one('SELECT saved_to FROM scout_reports WHERE id = ?', [$id]);
        DB::run('DELETE FROM scout_messages WHERE report_id = ?', [$id]);
        DB::run('DELETE FROM scout_reports WHERE id = ?', [$id]);

        // Only ever unlink inside the directory this class writes to.
        $rel = (string) ($row['saved_to'] ?? '');
        if ($rel !== '' && str_starts_with($rel, ltrim(self::DIR, '/') . '/')) {
            @unlink(PC_ROOT . '/' . $rel);
        }
    }

    // -----------------------------------------------------------------------
    // Reading
    // -----------------------------------------------------------------------

    /**
     * Reports newest first, with enough of each to render a list row.
     *
     * @param array<string,mixed> $f  target, q
     * @return array<int,array<string,mixed>>
     */
    public static function listReports(array $f = []): array
    {
        $where = [];
        $args = [];

        $target = trim((string) ($f['target'] ?? ''));
        if ($target !== '') {
            $where[] = 'r.target = ?';
            $args[] = $target;
        }

        $q = trim((string) ($f['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(r.title LIKE ? OR r.question LIKE ? OR r.summary LIKE ? OR r.findings_json LIKE ?'
                . ' OR r.do_json LIKE ? OR r.avoid_json LIKE ?'
                . ' OR EXISTS (SELECT 1 FROM scout_messages m WHERE m.report_id = r.id AND m.content LIKE ?))';
            $like = '%' . $q . '%';
            array_push($args, $like, $like, $like, $like, $like, $like, $like);
        }

        $rows = DB::all(
            'SELECT r.*, (SELECT COUNT(*) FROM scout_messages m WHERE m.report_id = r.id AND m.role = \'user\')
                    AS follow_ups
               FROM scout_reports r'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . ' ORDER BY r.is_pinned DESC, r.updated_at DESC, r.id DESC LIMIT 300',
            $args
        );

        return array_map(static fn(array $r): array => self::hydrate($r, false), $rows);
    }

    /** @return array<string,mixed>|null */
    public static function get(int $id): ?array
    {
        $row = DB::one('SELECT * FROM scout_reports WHERE id = ?', [$id]);
        if ($row === null) {
            return null;
        }
        $row['follow_ups'] = (int) DB::val(
            "SELECT COUNT(*) FROM scout_messages WHERE report_id = ? AND role = 'user'",
            [$id],
            0
        );
        return self::hydrate($row, true);
    }

    /**
     * What the library knows, and what it does not.
     *
     * The second half is the useful one: a renderer with prompts but no report
     * is a gap in the research, and it is invisible until someone lists it.
     *
     * @return array<string,mixed>
     */
    public static function overview(): array
    {
        $by = DB::all(
            'SELECT target, COUNT(*) AS n, MAX(updated_at) AS last_at FROM scout_reports GROUP BY target'
        );
        $counts = [];
        foreach ($by as $r) {
            $counts[(string) $r['target']] = ['n' => (int) $r['n'], 'last_at' => (string) $r['last_at']];
        }

        $prompts = [];
        foreach (DB::all('SELECT target, COUNT(*) AS n FROM prompts WHERE is_archived = 0 GROUP BY target') as $r) {
            $prompts[(string) $r['target']] = (int) $r['n'];
        }

        $targets = [];
        foreach (Targets::all() as $key => $t) {
            $targets[] = [
                'target'  => $key,
                'label'   => (string) $t['label'],
                'reports' => $counts[$key]['n'] ?? 0,
                'last_at' => $counts[$key]['last_at'] ?? '',
                'prompts' => $prompts[$key] ?? 0,
            ];
        }
        usort($targets, static fn(array $a, array $b): int => $b['reports'] <=> $a['reports']
            ?: $b['prompts'] <=> $a['prompts']);

        return [
            'reports'    => (int) DB::val('SELECT COUNT(*) FROM scout_reports', [], 0),
            'follow_ups' => (int) DB::val("SELECT COUNT(*) FROM scout_messages WHERE role = 'user'", [], 0),
            'covered'    => count($counts),
            'last_at'    => (string) (DB::val('SELECT MAX(updated_at) FROM scout_reports', [], '') ?? ''),
            'targets'    => $targets,
        ];
    }

    // -----------------------------------------------------------------------
    // Shaping
    // -----------------------------------------------------------------------

    /**
     * @param array<string,mixed> $r
     * @return array<string,mixed>
     */
    private static function hydrate(array $r, bool $withMessages): array
    {
        $out = [
            'id'         => (int) $r['id'],
            'target'     => (string) $r['target'],
            'label'      => (string) Targets::get((string) $r['target'])['label'],
            'question'   => (string) $r['question'],
            'title'      => (string) $r['title'],
            'summary'    => (string) $r['summary'],
            'findings'   => self::jsonList((string) $r['findings_json']),
            'do'         => self::jsonList((string) $r['do_json']),
            'avoid'      => self::jsonList((string) $r['avoid_json']),
            'example'    => (string) $r['example'],
            'citations'  => self::jsonList((string) $r['citations_json']),
            'provider'   => (string) $r['provider'],
            'model'      => (string) $r['model'],
            'run_id'     => (int) ($r['run_id'] ?? 0),
            'saved_to'   => (string) $r['saved_to'],
            'is_pinned'  => (int) $r['is_pinned'],
            'follow_ups' => (int) ($r['follow_ups'] ?? 0),
            'created_at' => (string) $r['created_at'],
            'updated_at' => (string) $r['updated_at'],
        ];

        if ($withMessages) {
            $out['messages'] = array_map(
                static fn(array $m): array => self::hydrateMessage($m),
                DB::all('SELECT * FROM scout_messages WHERE report_id = ? ORDER BY id', [(int) $r['id']])
            );
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $m
     * @return array<string,mixed>
     */
    private static function hydrateMessage(array $m): array
    {
        return [
            'id'         => (int) $m['id'],
            'report_id'  => (int) $m['report_id'],
            'role'       => (string) $m['role'],
            'content'    => (string) $m['content'],
            'takeaways'  => self::jsonList((string) $m['takeaways_json']),
            'example'    => (string) $m['example'],
            'citations'  => self::jsonList((string) $m['citations_json']),
            'provider'   => (string) $m['provider'],
            'model'      => (string) $m['model'],
            'run_id'     => (int) ($m['run_id'] ?? 0),
            'latency_ms' => (int) $m['latency_ms'],
            'created_at' => (string) $m['created_at'],
        ];
    }

    /** @return array<int,mixed> */
    private static function jsonList(string $json): array
    {
        $v = json_decode($json === '' ? '[]' : $json, true);
        return is_array($v) ? array_values($v) : [];
    }

    private static function titleFor(string $target, string $question): string
    {
        $label = (string) Targets::get($target)['label'];
        if ($question === '') {
            return $label . ' — what works right now';
        }
        $q = Util::cleanProse($question);
        return $label . ' — ' . (mb_strlen($q) > 80 ? mb_substr($q, 0, 79) . '…' : $q);
    }

    // -----------------------------------------------------------------------
    // The file on disk
    // -----------------------------------------------------------------------

    /**
     * Render a report — thread and all — to insights/targets/.
     *
     * @param array<string,mixed> $report
     * @return array<string,mixed>  the report, with saved_to filled in
     */
    private static function writeMarkdown(array $report): array
    {
        $dir = PC_ROOT . self::DIR;
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $rel = ltrim(self::DIR, '/') . '/' . Util::slug((string) $report['target'])
            . '-' . (int) $report['id'] . '.md';

        if (@file_put_contents(PC_ROOT . '/' . $rel, self::markdown($report)) === false) {
            return $report;                       // read-only checkout; the row is still the record
        }

        DB::update('scout_reports', ['saved_to' => $rel], 'id = :id', [':id' => (int) $report['id']]);
        $report['saved_to'] = $rel;
        return $report;
    }

    /** @param array<string,mixed> $r */
    public static function markdown(array $r): string
    {
        $list = static function (array $xs): string {
            $xs = array_values(array_filter(array_map(static fn($x): string => trim((string) $x), $xs)));
            return $xs ? '- ' . implode("\n- ", $xs) : '_Nothing recorded._';
        };

        $md = '# ' . $r['title'] . "\n\n"
            . '_Scouted ' . $r['created_at'] . ' via ' . ($r['provider'] ?: 'a model')
            . ($r['model'] !== '' ? ' (' . $r['model'] . ')' : '') . "._\n\n";

        if ((string) $r['question'] !== '') {
            $md .= '**Question asked:** ' . $r['question'] . "\n\n";
        }

        $md .= "## Summary\n\n" . ($r['summary'] ?: '_None._') . "\n\n"
            . "## Findings\n\n" . $list((array) $r['findings']) . "\n\n"
            . "## Do\n\n" . $list((array) $r['do']) . "\n\n"
            . "## Avoid\n\n" . $list((array) $r['avoid']) . "\n\n";

        if ((string) $r['example'] !== '') {
            $md .= "## Example prompt\n\n```\n" . $r['example'] . "\n```\n\n";
        }

        $md .= "## Sources\n\n" . $list(array_map(
            static fn($c): string => is_array($c)
                ? (string) ($c['url'] ?? '') ?: (string) ($c['query'] ?? '')
                : (string) $c,
            (array) $r['citations']
        )) . "\n";

        $messages = (array) ($r['messages'] ?? []);
        if ($messages) {
            $md .= "\n## Conversation\n";
            foreach ($messages as $m) {
                $who = ($m['role'] ?? '') === 'assistant' ? 'Analyst' : 'Operator';
                $md .= "\n### " . $who . ' · ' . ($m['created_at'] ?? '') . "\n\n"
                    . trim((string) ($m['content'] ?? '')) . "\n";
                if ($m['takeaways'] ?? []) {
                    $md .= "\n" . $list((array) $m['takeaways']) . "\n";
                }
                if (trim((string) ($m['example'] ?? '')) !== '') {
                    $md .= "\n```\n" . trim((string) $m['example']) . "\n```\n";
                }
            }
        }

        return $md;
    }
}
