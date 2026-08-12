<?php
/**
 * Prompturgy — schema definition and forward-only migrations.
 *
 * The schema is deliberately explicit: prompts are versioned, lineage-aware,
 * dimensionally rated, and full-text searchable. Every LLM call is logged so a
 * prompt's provenance can always be reconstructed.
 *
 * @author  g023 (github.com/g023)
 * @license MIT
 */

declare(strict_types=1);

final class Schema
{
    public const VERSION = 4;

    public static function migrate(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS meta (key TEXT PRIMARY KEY, value TEXT)');
        $cur = 0;
        $row = $pdo->query("SELECT value FROM meta WHERE key='schema_version'")->fetch(PDO::FETCH_NUM);
        if (is_array($row)) {
            $cur = (int) $row[0];
        }

        if ($cur < 1) {
            foreach (self::v1() as $sql) {
                $pdo->exec($sql);
            }
            self::buildFts($pdo);
            $cur = 1;
        }

        if ($cur < 2) {
            foreach (self::v2() as $sql) {
                try {
                    $pdo->exec($sql);
                } catch (Throwable) {
                    // ALTER TABLE ADD COLUMN is not idempotent in SQLite; a
                    // half-applied v2 must not wedge the whole migration.
                }
            }
            $cur = 2;
        }

        if ($cur < 3) {
            foreach (self::v3() as $sql) {
                try {
                    $pdo->exec($sql);
                } catch (Throwable) {
                    // Same as v2: ADD COLUMN is not idempotent in SQLite.
                }
            }
            $cur = 3;
        }

        if ($cur < 4) {
            foreach (self::v4() as $sql) {
                try {
                    $pdo->exec($sql);
                } catch (Throwable) {
                    // CREATE TABLE IF NOT EXISTS is idempotent, but a partially
                    // applied v4 must not wedge the rest of the migration.
                }
            }
            $cur = 4;
        }

        // Future migrations append here as `if ($cur < 5) { ... $cur = 5; }`.

        $st = $pdo->prepare("INSERT INTO meta(key,value) VALUES('schema_version',:v)
                             ON CONFLICT(key) DO UPDATE SET value=:v");
        $st->execute([':v' => (string) $cur]);
    }

    /** @return array<int,string> */
    private static function v1(): array
    {
        return [

            // ---------------------------------------------------------------
            // Settings — flat key/value, JSON-encoded values.
            // ---------------------------------------------------------------
            "CREATE TABLE IF NOT EXISTS settings (
                key         TEXT PRIMARY KEY,
                value       TEXT NOT NULL,
                updated_at  TEXT NOT NULL DEFAULT (datetime('now'))
            )",

            // ---------------------------------------------------------------
            // Taxonomy
            // ---------------------------------------------------------------
            "CREATE TABLE IF NOT EXISTS categories (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                slug        TEXT NOT NULL UNIQUE,
                name        TEXT NOT NULL,
                description TEXT NOT NULL DEFAULT '',
                color       TEXT NOT NULL DEFAULT '#7aa2f7',
                icon        TEXT NOT NULL DEFAULT '',
                sort        INTEGER NOT NULL DEFAULT 100,
                created_at  TEXT NOT NULL DEFAULT (datetime('now'))
            )",

            "CREATE TABLE IF NOT EXISTS tags (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                slug        TEXT NOT NULL UNIQUE,
                name        TEXT NOT NULL,
                kind        TEXT NOT NULL DEFAULT 'topic',
                color       TEXT NOT NULL DEFAULT '',
                usage_count INTEGER NOT NULL DEFAULT 0,
                created_at  TEXT NOT NULL DEFAULT (datetime('now'))
            )",
            "CREATE INDEX IF NOT EXISTS idx_tags_kind ON tags(kind)",

            "CREATE TABLE IF NOT EXISTS prompt_tags (
                prompt_id   INTEGER NOT NULL REFERENCES prompts(id) ON DELETE CASCADE,
                tag_id      INTEGER NOT NULL REFERENCES tags(id) ON DELETE CASCADE,
                source      TEXT NOT NULL DEFAULT 'user',
                confidence  REAL NOT NULL DEFAULT 1.0,
                PRIMARY KEY (prompt_id, tag_id)
            )",
            "CREATE INDEX IF NOT EXISTS idx_ptags_tag ON prompt_tags(tag_id)",

            // ---------------------------------------------------------------
            // Prompts — the heart of the library.
            //   kind: prompt | template | snippet | style
            //   lineage: parent_id -> immediate ancestor, root_id -> family head
            // ---------------------------------------------------------------
            "CREATE TABLE IF NOT EXISTS prompts (
                id            INTEGER PRIMARY KEY AUTOINCREMENT,
                uid           TEXT NOT NULL UNIQUE,
                title         TEXT NOT NULL DEFAULT '',
                positive      TEXT NOT NULL DEFAULT '',
                negative      TEXT NOT NULL DEFAULT '',
                notes         TEXT NOT NULL DEFAULT '',
                kind          TEXT NOT NULL DEFAULT 'prompt',
                target        TEXT NOT NULL DEFAULT 'generic',
                category_id   INTEGER REFERENCES categories(id) ON DELETE SET NULL,
                origin        TEXT NOT NULL DEFAULT 'user',
                parent_id     INTEGER REFERENCES prompts(id) ON DELETE SET NULL,
                root_id       INTEGER,
                version       INTEGER NOT NULL DEFAULT 1,
                is_favorite   INTEGER NOT NULL DEFAULT 0,
                is_archived   INTEGER NOT NULL DEFAULT 0,
                is_template   INTEGER NOT NULL DEFAULT 0,
                user_rating   REAL,
                llm_rating    REAL,
                doctor_score  REAL,
                quality       REAL,
                rating_count  INTEGER NOT NULL DEFAULT 0,
                use_count     INTEGER NOT NULL DEFAULT 0,
                token_est     INTEGER NOT NULL DEFAULT 0,
                content_hash  TEXT NOT NULL DEFAULT '',
                params_json   TEXT NOT NULL DEFAULT '{}',
                meta_json     TEXT NOT NULL DEFAULT '{}',
                created_at    TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at    TEXT NOT NULL DEFAULT (datetime('now'))
            )",
            "CREATE INDEX IF NOT EXISTS idx_prompts_cat     ON prompts(category_id)",
            "CREATE INDEX IF NOT EXISTS idx_prompts_target  ON prompts(target)",
            "CREATE INDEX IF NOT EXISTS idx_prompts_kind    ON prompts(kind)",
            "CREATE INDEX IF NOT EXISTS idx_prompts_quality ON prompts(quality DESC)",
            "CREATE INDEX IF NOT EXISTS idx_prompts_updated ON prompts(updated_at DESC)",
            "CREATE INDEX IF NOT EXISTS idx_prompts_root    ON prompts(root_id)",
            "CREATE INDEX IF NOT EXISTS idx_prompts_parent  ON prompts(parent_id)",
            "CREATE INDEX IF NOT EXISTS idx_prompts_hash    ON prompts(content_hash)",
            "CREATE INDEX IF NOT EXISTS idx_prompts_flags   ON prompts(is_archived, is_favorite)",

            // Immutable history: every save snapshots the previous body.
            "CREATE TABLE IF NOT EXISTS prompt_versions (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                prompt_id   INTEGER NOT NULL REFERENCES prompts(id) ON DELETE CASCADE,
                version     INTEGER NOT NULL,
                title       TEXT NOT NULL DEFAULT '',
                positive    TEXT NOT NULL DEFAULT '',
                negative    TEXT NOT NULL DEFAULT '',
                note        TEXT NOT NULL DEFAULT '',
                author      TEXT NOT NULL DEFAULT 'user',
                created_at  TEXT NOT NULL DEFAULT (datetime('now'))
            )",
            "CREATE INDEX IF NOT EXISTS idx_versions_prompt ON prompt_versions(prompt_id, version DESC)",

            // ---------------------------------------------------------------
            // Dimensional ratings — quality as axes, not one vote.
            // source: user | llm | doctor
            // ---------------------------------------------------------------
            "CREATE TABLE IF NOT EXISTS ratings (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                prompt_id   INTEGER NOT NULL REFERENCES prompts(id) ON DELETE CASCADE,
                source      TEXT NOT NULL DEFAULT 'user',
                provider    TEXT NOT NULL DEFAULT '',
                model       TEXT NOT NULL DEFAULT '',
                overall     REAL NOT NULL DEFAULT 0,
                dims_json   TEXT NOT NULL DEFAULT '{}',
                rationale   TEXT NOT NULL DEFAULT '',
                confidence  REAL NOT NULL DEFAULT 0,
                self_check  TEXT NOT NULL DEFAULT '',
                created_at  TEXT NOT NULL DEFAULT (datetime('now'))
            )",
            "CREATE INDEX IF NOT EXISTS idx_ratings_prompt ON ratings(prompt_id, created_at DESC)",

            // ---------------------------------------------------------------
            // Collections (boards)
            // ---------------------------------------------------------------
            "CREATE TABLE IF NOT EXISTS collections (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                slug        TEXT NOT NULL UNIQUE,
                name        TEXT NOT NULL,
                description TEXT NOT NULL DEFAULT '',
                color       TEXT NOT NULL DEFAULT '#8b7cf6',
                created_at  TEXT NOT NULL DEFAULT (datetime('now'))
            )",
            "CREATE TABLE IF NOT EXISTS collection_items (
                collection_id INTEGER NOT NULL REFERENCES collections(id) ON DELETE CASCADE,
                prompt_id     INTEGER NOT NULL REFERENCES prompts(id) ON DELETE CASCADE,
                position      INTEGER NOT NULL DEFAULT 0,
                added_at      TEXT NOT NULL DEFAULT (datetime('now')),
                PRIMARY KEY (collection_id, prompt_id)
            )",

            // ---------------------------------------------------------------
            // Wildcards — __name__ lookup tables, values one per line.
            // ---------------------------------------------------------------
            "CREATE TABLE IF NOT EXISTS wildcards (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                name        TEXT NOT NULL UNIQUE,
                description TEXT NOT NULL DEFAULT '',
                category    TEXT NOT NULL DEFAULT 'general',
                body        TEXT NOT NULL DEFAULT '',
                item_count  INTEGER NOT NULL DEFAULT 0,
                revision    INTEGER NOT NULL DEFAULT 1,
                created_at  TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at  TEXT NOT NULL DEFAULT (datetime('now'))
            )",
            "CREATE INDEX IF NOT EXISTS idx_wildcards_cat ON wildcards(category)",

            // Template variable slots (for kind='template').
            "CREATE TABLE IF NOT EXISTS template_slots (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                prompt_id    INTEGER NOT NULL REFERENCES prompts(id) ON DELETE CASCADE,
                name         TEXT NOT NULL,
                label        TEXT NOT NULL DEFAULT '',
                description  TEXT NOT NULL DEFAULT '',
                default_value TEXT NOT NULL DEFAULT '',
                options_json TEXT NOT NULL DEFAULT '[]',
                sort         INTEGER NOT NULL DEFAULT 0
            )",
            "CREATE INDEX IF NOT EXISTS idx_slots_prompt ON template_slots(prompt_id, sort)",

            // Reusable negative-prompt presets — negatives are half the quality
            // equation and get first-class storage here.
            "CREATE TABLE IF NOT EXISTS negatives (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                slug        TEXT NOT NULL UNIQUE,
                name        TEXT NOT NULL,
                body        TEXT NOT NULL DEFAULT '',
                target      TEXT NOT NULL DEFAULT 'generic',
                description TEXT NOT NULL DEFAULT '',
                strength    TEXT NOT NULL DEFAULT 'balanced',
                created_at  TEXT NOT NULL DEFAULT (datetime('now'))
            )",

            // ---------------------------------------------------------------
            // Reproducibility: every expansion of a dynamic prompt is logged
            // with its seed and the wildcard revisions it consumed.
            // ---------------------------------------------------------------
            "CREATE TABLE IF NOT EXISTS expansions (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                prompt_id    INTEGER REFERENCES prompts(id) ON DELETE CASCADE,
                seed         TEXT NOT NULL DEFAULT '',
                template     TEXT NOT NULL DEFAULT '',
                expanded     TEXT NOT NULL DEFAULT '',
                negative     TEXT NOT NULL DEFAULT '',
                target       TEXT NOT NULL DEFAULT 'generic',
                deps_json    TEXT NOT NULL DEFAULT '{}',
                created_at   TEXT NOT NULL DEFAULT (datetime('now'))
            )",
            "CREATE INDEX IF NOT EXISTS idx_expansions_prompt ON expansions(prompt_id, created_at DESC)",

            // ---------------------------------------------------------------
            // Observability: one row per LLM request.
            // ---------------------------------------------------------------
            "CREATE TABLE IF NOT EXISTS llm_runs (
                id            INTEGER PRIMARY KEY AUTOINCREMENT,
                op            TEXT NOT NULL DEFAULT '',
                provider      TEXT NOT NULL DEFAULT '',
                model         TEXT NOT NULL DEFAULT '',
                prompt_id     INTEGER,
                ok            INTEGER NOT NULL DEFAULT 1,
                error         TEXT NOT NULL DEFAULT '',
                latency_ms    INTEGER NOT NULL DEFAULT 0,
                tokens_in     INTEGER NOT NULL DEFAULT 0,
                tokens_out    INTEGER NOT NULL DEFAULT 0,
                web_search    INTEGER NOT NULL DEFAULT 0,
                request_text  TEXT NOT NULL DEFAULT '',
                response_text TEXT NOT NULL DEFAULT '',
                options_json  TEXT NOT NULL DEFAULT '{}',
                reasoning     TEXT NOT NULL DEFAULT '',
                trace_json    TEXT NOT NULL DEFAULT '[]',
                tokens_cached INTEGER NOT NULL DEFAULT 0,
                created_at    TEXT NOT NULL DEFAULT (datetime('now'))
            )",
            "CREATE INDEX IF NOT EXISTS idx_runs_created ON llm_runs(created_at DESC)",
            "CREATE INDEX IF NOT EXISTS idx_runs_op ON llm_runs(op)",

            "CREATE TABLE IF NOT EXISTS saved_searches (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                name        TEXT NOT NULL,
                query_json  TEXT NOT NULL DEFAULT '{}',
                created_at  TEXT NOT NULL DEFAULT (datetime('now'))
            )",

            "CREATE TABLE IF NOT EXISTS activity (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                kind        TEXT NOT NULL,
                prompt_id   INTEGER,
                summary     TEXT NOT NULL DEFAULT '',
                data_json   TEXT NOT NULL DEFAULT '{}',
                created_at  TEXT NOT NULL DEFAULT (datetime('now'))
            )",
            "CREATE INDEX IF NOT EXISTS idx_activity_created ON activity(created_at DESC)",
        ];
    }

    /**
     * v2 — three things the first cut got wrong.
     *
     *  1. A prompt can now carry its own system prompt, so a prompt that only
     *     works under particular instructions travels with them.
     *  2. Image-model profiles were hard-coded in PHP; they are now overridable
     *     per target and the overrides live here.
     *  3. Sampling settings used to be shared between Ollama and DeepSeek. The
     *     old shared rows are copied onto the Ollama-scoped keys so an existing
     *     install keeps the temperature it was tuned to.
     *
     * @return array<int,string>
     */
    private static function v2(): array
    {
        $copy = static fn(string $from, string $to): string =>
            "INSERT INTO settings(key,value,updated_at)
             SELECT '{$to}', value, datetime('now') FROM settings WHERE key='{$from}'
             ON CONFLICT(key) DO NOTHING";

        return [
            "ALTER TABLE prompts ADD COLUMN system_prompt TEXT NOT NULL DEFAULT ''",

            "CREATE TABLE IF NOT EXISTS target_profiles (
                key            TEXT PRIMARY KEY,
                overrides_json TEXT NOT NULL DEFAULT '{}',
                updated_at     TEXT NOT NULL DEFAULT (datetime('now'))
            )",

            $copy('temperature',    'ollama_temperature'),
            $copy('top_p',          'ollama_top_p'),
            $copy('top_k',          'ollama_top_k'),
            $copy('repeat_penalty', 'ollama_repeat_penalty'),
            $copy('num_ctx',        'ollama_num_ctx'),
            $copy('max_tokens',     'ollama_max_tokens'),
            $copy('llm_seed',       'ollama_seed'),
            $copy('temperature',    'deepseek_temperature'),
            $copy('top_p',          'deepseek_top_p'),
            $copy('max_tokens',     'deepseek_max_tokens'),

            "DELETE FROM settings WHERE key IN
                ('temperature','top_p','top_k','repeat_penalty','num_ctx','max_tokens','llm_seed')",
        ];
    }

    /**
     * v3 — the model's own thinking is worth keeping.
     *
     * Until now a run recorded what was asked and what came back, and threw
     * away the part in between: the reasoning trace, the interim commentary,
     * the searches it ran on the way. That is the half that explains *why* an
     * answer is what it is, so it now lives beside the answer.
     *
     *  - `reasoning`     the thinking transcript, as prose.
     *  - `trace_json`    the timeline: reasoning segments, commentary, searches.
     *  - `tokens_cached` prompt tokens DeepSeek served from its prefix cache.
     *    Zero on a provider that has no such thing; the run log reads it as a
     *    percentage of tokens_in, which is the number worth tuning against.
     *
     * @return array<int,string>
     */
    private static function v3(): array
    {
        return [
            "ALTER TABLE llm_runs ADD COLUMN reasoning TEXT NOT NULL DEFAULT ''",
            "ALTER TABLE llm_runs ADD COLUMN trace_json TEXT NOT NULL DEFAULT '[]'",
            "ALTER TABLE llm_runs ADD COLUMN tokens_cached INTEGER NOT NULL DEFAULT 0",
        ];
    }

    /**
     * v4 — scouting reports stop being write-only.
     *
     * Scouting used to spend a slow, expensive web search, print the answer
     * once, and file a markdown copy nobody in the app could read again. The
     * report now has a row of its own, and — the part that makes it worth
     * keeping — a conversation attached to it, so a report can be *asked
     * things* rather than only read.
     *
     *  - `scout_reports`  one row per search; the list fields stay JSON because
     *    nothing queries inside them and the shape is the model's, not ours.
     *  - `scout_messages` the thread hanging off a report, user and assistant
     *    turns alike, each with the citations that turn earned.
     *
     * @return array<int,string>
     */
    private static function v4(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS scout_reports (
                id             INTEGER PRIMARY KEY AUTOINCREMENT,
                target         TEXT NOT NULL DEFAULT 'generic',
                question       TEXT NOT NULL DEFAULT '',
                title          TEXT NOT NULL DEFAULT '',
                summary        TEXT NOT NULL DEFAULT '',
                findings_json  TEXT NOT NULL DEFAULT '[]',
                do_json        TEXT NOT NULL DEFAULT '[]',
                avoid_json     TEXT NOT NULL DEFAULT '[]',
                example        TEXT NOT NULL DEFAULT '',
                citations_json TEXT NOT NULL DEFAULT '[]',
                provider       TEXT NOT NULL DEFAULT '',
                model          TEXT NOT NULL DEFAULT '',
                run_id         INTEGER,
                saved_to       TEXT NOT NULL DEFAULT '',
                is_pinned      INTEGER NOT NULL DEFAULT 0,
                created_at     TEXT NOT NULL DEFAULT (datetime('now')),
                updated_at     TEXT NOT NULL DEFAULT (datetime('now'))
            )",
            "CREATE INDEX IF NOT EXISTS idx_scout_target  ON scout_reports(target, created_at DESC)",
            "CREATE INDEX IF NOT EXISTS idx_scout_created ON scout_reports(created_at DESC)",

            "CREATE TABLE IF NOT EXISTS scout_messages (
                id             INTEGER PRIMARY KEY AUTOINCREMENT,
                report_id      INTEGER NOT NULL REFERENCES scout_reports(id) ON DELETE CASCADE,
                role           TEXT NOT NULL DEFAULT 'user',
                content        TEXT NOT NULL DEFAULT '',
                takeaways_json TEXT NOT NULL DEFAULT '[]',
                example        TEXT NOT NULL DEFAULT '',
                citations_json TEXT NOT NULL DEFAULT '[]',
                provider       TEXT NOT NULL DEFAULT '',
                model          TEXT NOT NULL DEFAULT '',
                run_id         INTEGER,
                latency_ms     INTEGER NOT NULL DEFAULT 0,
                created_at     TEXT NOT NULL DEFAULT (datetime('now'))
            )",
            "CREATE INDEX IF NOT EXISTS idx_scout_msgs ON scout_messages(report_id, id)",
        ];
    }

    /** FTS5 index over prompts, kept in sync by triggers. */
    private static function buildFts(PDO $pdo): void
    {
        try {
            $pdo->exec("CREATE VIRTUAL TABLE IF NOT EXISTS prompts_fts USING fts5(
                title, positive, negative, notes,
                content='prompts', content_rowid='id',
                tokenize='unicode61 remove_diacritics 2'
            )");
            $pdo->exec("CREATE TRIGGER IF NOT EXISTS prompts_ai AFTER INSERT ON prompts BEGIN
                INSERT INTO prompts_fts(rowid,title,positive,negative,notes)
                VALUES (new.id,new.title,new.positive,new.negative,new.notes);
            END");
            $pdo->exec("CREATE TRIGGER IF NOT EXISTS prompts_ad AFTER DELETE ON prompts BEGIN
                INSERT INTO prompts_fts(prompts_fts,rowid,title,positive,negative,notes)
                VALUES ('delete',old.id,old.title,old.positive,old.negative,old.notes);
            END");
            $pdo->exec("CREATE TRIGGER IF NOT EXISTS prompts_au AFTER UPDATE ON prompts BEGIN
                INSERT INTO prompts_fts(prompts_fts,rowid,title,positive,negative,notes)
                VALUES ('delete',old.id,old.title,old.positive,old.negative,old.notes);
                INSERT INTO prompts_fts(rowid,title,positive,negative,notes)
                VALUES (new.id,new.title,new.positive,new.negative,new.notes);
            END");
        } catch (Throwable) {
            // FTS5 unavailable — Repo falls back to LIKE search.
        }
    }
}
