# Structured output, model size, and the flag that breaks it

This note is about running Prompturgy against a local model server: which
operations need what size of model, and one provider flag that will silently
break every structured call if you set it yourself.

## Never send `think: false` alongside `format`

Prompturgy asks the model server for structured output by passing a JSON schema
in the `format` field. In current builds, sending `think: false` in the *same*
payload silently disables grammar enforcement — the schema is dropped and the
model answers in free prose. There is no error and no warning; the call returns
successfully and the result is unusable.

`think: false` exists only to stop reasoning models emitting a thinking block
ahead of the answer, and a JSON grammar already makes that impossible — the
first token *must* be `{`. The two settings solve the same problem, so
Prompturgy drops the flag whenever a schema is set:

```php
if (!empty($opts['schema']) && is_array($opts['schema'])) {
    $payload['format'] = $opts['schema'];
} elseif (!empty($opts['json'])) {
    $payload['format'] = 'json';
}

if (!isset($payload['format'])) {
    $payload['think'] = false;
}
```

When there is no grammar (free-text generation) the flag is sent, and there is a
retry path that strips it if an older server build rejects the key outright.

If you override the system prompts or sampling payload in Settings, keep this
rule: schema and `think: false` must never travel together.

## Valid JSON is not a correct answer

A small model handed a seven-field rating schema will happily return *valid JSON
with entirely different keys*. Decoding succeeds; the shape walk finds nothing.

Prompturgy counts field matches and refuses to call zero overlap a success:

```php
if ($matched === 0) {
    $ok = false;
    $res['error'] = 'The model replied with JSON that ignored the schema — it returned '
        . implode(', ', array_slice(array_map('strval', array_keys($json)), 0, 6))
        . ' instead. Try a larger model.';
}
```

So if you see that message in the run log, it is not a bug in the app — it is
the model telling you it is too small for that operation.

## What actually fits in 2–4B

| task | ~2B model | ~3B model |
| --- | --- | --- |
| `classify` (title, category, tags) | works | works |
| `rate` (7 numeric axes) | works | works |
| `enhance` (long creative rewrite) | **pads whitespace to the token cap** | clean rewrite |

The pattern is legible: **small models are good at judging and terrible at
composing.** Constrained decoding turns a 2B model into a reliable classifier
because the grammar does the structural work and the model only supplies
choices. Ask the same model for 200 tokens of original creative prose and the
grammar cannot help — nothing constrains *quality* — and it stalls out.

## How to configure it

* **Classify, rate, tag, title** — anything you can run locally will do.
* **Enhance, conjure, blend, critique** — 3B minimum, 7B if you want a schema
  held reliably across every operation.
* If you have both a local server and a hosted provider configured, that split
  is the point: composition is where a large model earns its keep, and rating is
  where a local model saves you money. Set the provider and fallback in Settings
  accordingly.

## Rules that generalise

1. **Test provider flags against the provider, not through the app.** Three
   layers of code between you and the API is three places to blame before you
   find the real one.
2. **A silent capability downgrade is worse than an error.** If a flag can
   disable a guarantee, assert the guarantee downstream.
3. **Structural validity is not semantic validity.** Parsing successfully proves
   the model emitted JSON, not that it answered you.
4. **Grammar substitutes for scale on classification, never on creation.**
