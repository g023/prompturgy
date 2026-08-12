# One prompt, seven targets: why Prompturgy models the *renderer*, not the string

## The problem nobody names out loud

Every prompt library on the internet stores a prompt as a string. That works
right up until you try to use the same idea on a second model, at which point
the string is worthless — because the models do not merely have different
tastes, they have **incompatible grammars**.

The short version:

| Target | Prompt form | Negative prompt | Quality boosters | Weighting |
| --- | --- | --- | --- | --- |
| **Krea 2** | flowing natural-language paragraph, subject first, medium/camera last | *no field* — use inline negative weights `(blurry:-1.0)` or positive framing | actively harmful | inline signed weights |
| **Z-Image Turbo** | natural language, terse, bilingual-capable | supported but short-is-better | harmful | none |
| **FLUX.1** | natural language, long tolerated | none (guidance-distilled) | harmful | none |
| **SDXL / SD 1.5** | comma-separated tags | essential, and long lists work | genuinely helps SD 1.5 | `(token:1.2)` |
| **Midjourney v7** | short phrase + `--` flags | `--no token` | harmful | `::weight` |
| **Nano Banana / Gemini** | conversational instruction | none | harmful | none |

"masterpiece, best quality, 8k" is *load-bearing* on SD 1.5 and a **dead token
that measurably degrades output** on Krea 2 and FLUX. A negative prompt is
mandatory for SDXL and does not exist as a concept on Krea 2. A prompt that is
excellent for one is malformed for the other. There is no universal string.

## What Prompturgy does instead

`lib/Targets.php` is a declarative table of renderer *capabilities*: does this
target take a negative
prompt, does it use tag syntax or prose, what weighting operator does it
understand, what is its useful token budget, what vocabulary does it reward,
what does it punish.

Everything else falls out of that table:

* The **Forge** shows a target selector, and the editor changes shape when you
  change it. Pick Krea 2 and the negative box dims with an explanation of *why*
  it is not used. Pick SD 1.5 and it becomes the most important field on screen.
* **Retargeting** is a real operation, not a copy-paste. Converting a prompt
  from SDXL to Krea 2 means dissolving tags into prose, deleting the booster
  tokens, and folding the negative list into positive phrasing — because that is
  what the target's grammar demands.
* The **Doctor** (`lib/Doctor.php`) lints a prompt *against its target*. Booster
  tokens are an error on Krea 2 and fine on SD 1.5. A 200-word paragraph is
  healthy on FLUX and wrong on Midjourney. Same text, different verdict, and the
  verdict is derived from the capability table rather than hand-written per
  model.
* The **LLM prompts themselves are target-conditioned.** `Conjurer::enhance()`
  does not ask "make this better" — it injects the target's grammar, ordering
  rule, and prohibitions into the system prompt. A rewrite for Krea 2 is
  instructed to produce one cohesive paragraph ordered subject → appearance →
  props → composition → environment → lighting → medium, because that is the
  order Krea 2 was captioned in.

## The ordering insight, which is the single most useful thing here

The prose-captioned targets were trained on natural-language captions that move
through the image in a fixed logical order. Follow that order and adherence
jumps; ignore it and the model reinterprets.

**Subject first, camera and medium last.** This is the exact opposite of the
tag-soup habit ("masterpiece, cinematic, 8k, a woman…") that a decade of
tag-conditioned models taught everyone. The style token belongs mid-to-late in
the sentence, not at the front.

The corollary is **attribute binding**: `a woman in a red coat` beats
`red, woman, coat`. Loose keyword piles are actively penalised by prose-captioned
models, because the caption distribution they learned from never contained
them. Every visual attribute must be attached to the noun it modifies.

## Why "no negative prompt" does not mean "no negatives"

Krea 2 has no negative field, and the naive conclusion is that the negative
half of the app is irrelevant there. It isn't — it just moves:

1. **Inline negative weights**: `a portrait photo, (blurry:-1.0)`. A negative
   number suppresses a concept from *inside* the positive prompt.
2. **Positive reframing**, which is the better answer most of the time. Instead
   of "no blur, not plastic skin", write "matte, powdery skin texture, no
   retouching". You are telling the model what to draw rather than what to
   avoid, and models are far better at the former.

So Prompturgy keeps negative presets as first-class reusable objects, and the
retarget operation knows how to *dissolve* a negative list into positive
phrasing when the destination cannot take one. The knowledge survives the
translation even though the syntax doesn't.

## The design principle underneath

> Store the intent, derive the string.

A prompt in this database is not text. It is a positive body, an optional
negative body, a target, a category, tags, quality signals, and a lineage
pointer to whatever it was forked from. The string you paste into a generator
is an *export* of that record for a particular renderer — and because the
renderer is a parameter, the same idea can be exported seven different ways
without ever being retyped.

That is the whole thesis of the program. Everything else is interface.
