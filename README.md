# TBT Hub

Central admin menu and index page for all TBT plugins, and the canonical source
of the shared TBT design system.

Other plugins add themselves to the Overview page through the `tbt_hub_items`
filter, so the index always reflects what is actually installed and active.

---

## AI Keys (1.7.0, images 1.8.0, Gemini images 1.9.0, Paraphrase slots 1.10.0)

TBT → **AI Keys** (administrators only) holds one OpenAI key and model per tool, the image provider, model and quality for tools that make pictures, one Google (Gemini) key for images, one Anthropic backup key, and the ElevenLabs keys. The **Spend** tab shows calls, failures, backup use, tokens and estimated cost per tool per month, from the `{prefix}tbt_ai_log` table (counts only, no prompts; pruned after 13 months).

Text slots: `swipe`, `drill`, `dictionary`, `matching_game`, `flashcards`, `notes_ask_ai`, `notes_cards`, `speaking_cards`, `paraphrase` (1.10.0). Image slots (1.8.0): `speaking_cards`. Audio slots: `flashcards`, `fill`, `drill`, `dictionary`, `notes`, `paraphrase` (1.10.0).

Public API for tools (always guard with `class_exists( 'TBT_AI' )` and keep the old path as fallback):

```php
TBT_AI::has_key( $slot );                 // Hub has a key for this text slot
TBT_AI::model( $slot );                   // '' if unset
TBT_AI::text( $slot, array(
	'user'          => $prompt,            // required
	'system'        => $system,            // optional
	'max_tokens'    => 4096,
	'json'          => true,               // or 'json_schema' => ['name' => 'x', 'schema' => [...]]
	'timeout'       => 120,
	'reasoning'     => 'low',              // '' for none
	'default_model' => 'gpt-5.6-luna',     // used when the slot has no model
) ); // → ['text','provider','model','input_tokens','output_tokens'] or WP_Error
TBT_AI::audio_key( $slot );               // ElevenLabs key or ''
TBT_AI::log_audio( $slot, $chars, $ok, $http_code, $error );

// Images (1.8.0; Gemini 1.9.0) — OpenAI or Gemini per slot, no backup.
TBT_AI::image_slots();                    // ['speaking_cards' => 'Speaking Cards']
TBT_AI::image_provider( $slot );          // 'openai' (default) | 'gemini'
TBT_AI::has_image_key( $slot );           // OpenAI: the text key of the same slug; Gemini: the Google key
TBT_AI::image_model( $slot );             // '' if unset
TBT_AI::image_quality( $slot );           // 'low' | 'medium' | 'high', '' if unset
TBT_AI::image( $slot, array(
	'prompt'        => $prompt,            // required
	'size'          => '1024x1024',
	'quality'       => 'medium',           // overrides the slot's quality (OpenAI only)
	'default_model' => 'gpt-image-2.5-flare', // OpenAI only: used when the slot has no model
	'timeout'       => 150,
) ); // → ['b64','mime','provider' => 'openai'|'gemini','model','input_tokens','output_tokens'] or WP_Error
```

`text()` calls OpenAI Chat Completions with the slot's key. If that fails for any reason and a backup key is saved, it tries Anthropic once (`output_config.format` for a schema). Every attempt is logged.

`image()` calls OpenAI `/v1/images/generations` with the text key of the same slug, asking for WebP (`mime` = `image/webp`); if the model rejects the WebP options it retries once as PNG (`image/png`). Hub never stores or logs the image data: saving the picture is the calling tool's job. Each attempt is logged as `image:<slot>` (tokens only) and shows on Spend as "<Tool> (images)". The image **Test** on the Keys tab only looks the model up (`GET /v1/models/<model>`), so it generates nothing and costs nothing.

**Gemini images (1.9.0).** Each image slot has a **Provider**: OpenAI (the default; settings saved before 1.9.0 read as OpenAI) or Google Gemini. A Gemini slot uses the one Google key from the **Google (Gemini) — images** section, created in Google AI Studio (aistudio.google.com → Get API key). Image generation needs billing switched on for that Google project: image models have no free tier on the API. `image()` then calls `POST https://generativelanguage.googleapis.com/v1/models/<model>:generateContent`, with the key in the `x-goog-api-key` header (never in the URL). It asks for `responseModalities: ['IMAGE']`, an `aspectRatio` from the size (1024×1024 → 1:1) and `imageSize: '1K'`. If the model rejects the modalities, it retries once with `['TEXT', 'IMAGE']`. The model is the slot's model, else `gemini-3.1-flash-image`. The caller's `default_model` and `quality` are ignored. The picture comes back as PNG or JPEG (`mime` from the reply). There is no fallback between providers: a Gemini failure is a `WP_Error`, as an OpenAI failure is. Calls are logged with provider `gemini`, and the cost on Spend comes from the Prices table (enter Google's output price per 1M tokens). The image **Test** for a Gemini slot only looks the model up (`GET …/v1/models/<model>`), so it also costs nothing.

## The shared design system

TBT Hub owns four stylesheet handles:

| Handle | File | Depends on |
|---|---|---|
| `tbt-tokens` | `assets/css/tbt-tokens.css` | — |
| `tbt-components` | `assets/css/tbt-components.css` | `tbt-tokens` |
| `tbt-tree` | `assets/css/tbt-tree.css` | `tbt-tokens` |
| `tbt-rail` | `assets/css/tbt-rail.css` | — *(deliberate — see below)* |

`tbt-tree` is deliberately not folded into `tbt-components`: a page that wants
the mark rarely wants the whole component library. It reads `--tbt-blue` for
the leaf stroke, which is why it depends on the tokens.

`tbt-rail` follows the same precedent for the same reason, and goes one step
further: it declares **no** dependency, because every custom property in it
carries a literal fallback and it is meant to render in a plugin that does not
load `tbt-tokens`. See [The navigation rail](#the-navigation-rail).

All four are **registered, never enqueued**, on `wp_enqueue_scripts` at
**priority 5**. A registered handle costs nothing on a page that does not ask
for it, so the design system reaches exactly the pages a tool renders on.
Priority 5 is what lets consumers on the default priority of 10 find the
handles already present.

### Who consumes them

Keep this table current. It is what makes the blast radius of an edit to
`tbt-tokens.css` visible from the Hub itself.

| Plugin | Handles used | Vendored fallback | Container |
|---|---|---|---|
| TBT Notes | `tbt-components` (and `tbt-tokens` through it) | `assets/vendor/tbt/` — both files | `.tbt-tool` |
| TBT Matching Games | `tbt-tokens` | `assets/vendor/tbt/` — tokens only | `.tbt-tool` |
| TBT Swipe | none — private vocabulary, private handle | n/a | `.tbt` |

TBT Swipe is deliberately outside this system. It is isolated behind its own
handle and cannot be affected by a change here. Migrating it is a separate
piece of work with open design questions.

---

## The tree mark

The animated TBT tree is inlined by the `[tbt_tree]` shortcode, so the Divi
header row and any plugin hero render one mark from one source instead of a
pasted copy per surface.

```
[tbt_tree]                             190px, blooms on load
[tbt_tree width="240px"]               wider
[tbt_tree animate="no"]                settled tree, no bloom
[tbt_tree class="tbtmg-hero__mark"]    extra host class
```

The shortcode enqueues `tbt-tree` itself and emits
`<span class="tbt-tree-host …"><svg class="tbt-tree" …>`. The SVG carries no
ids, so two marks on one page stay valid markup. The bloom is pure CSS: each
leaf carries a baked `--tbt-tree-wave` index, six waves centre outward, so
there is no script to load and no flash of an unstyled mark.

**Maintenance.** `assets/img/tbt-tree.svg` is a transformed export, not a raw
one. If the tree is re-exported from Illustrator, two steps must be re-applied
or the mark renders unstyled and unanimated:

1. Rename the export's `.cls-N` classes to the semantic ones
   `tbt-tree__leaf` (`--89` / `--81` for the two translucent variants),
   `tbt-tree__figure--le` / `--gi` / `--pd`, plus `tbt-tree__eo` on the
   `fill-rule: evenodd` paths — and strip the `<defs><style>` block, whose
   rules are document-scoped when inlined and now live in `tbt-tree.css`.
2. Re-bake `style="--tbt-tree-wave:N"` onto each leaf from its bounding-box
   distance to the canopy centre (250.2, 156.9), bucketed into six waves.

Every `id` and `data-name` is stripped as well; nothing in the file references
them.

---

## The navigation rail

`tbt-rail` is the shared left navigation column — the pattern TBT Notes already
renders in page mode, lifted out so Swipe, Matching Games and later tools do not
each reimplement it. Hub owns the stylesheet and nothing else: there is no rail
markup, shortcode, renderer or REST route here.

**Consumers enqueue it themselves.** Hub registers the handle at priority 5 and
stops there; a plugin calls `wp_enqueue_style( 'tbt-rail' )` from its own
shortcode callback, so a page that renders no rail never loads the file.

| Class | Role |
|---|---|
| `.tbt-rail` | the column itself — width, padding, border, scroll |
| `.tbt-rail__head` | header row above the list |
| `.tbt-rail__title` | header label; Roboto, uppercase, muted |
| `.tbt-rail__group` | a subheading between sections of the list |
| `.tbt-rail__list` | the `<ul>`; no bullets, `--tbt-s2` gap |
| `.tbt-rail__item` | row shell; owns the border and the hover state |
| `.tbt-rail__link` | the `<a>` or `<button>` in the row; add `.is-active` for the current destination |
| `.tbt-rail__label` | the row's text, truncated with an ellipsis |
| `.tbt-rail__count` | trailing pill count |
| `.tbt-rail__trail` | reserved slot for a consumer's trailing control |

`.tbt-rail__trail` is position and spacing only. The appearance of whatever goes
in it — a delete button, a menu — belongs to the plugin that adds it.

**Width is a component variable, not a fixed value.** `.tbt-rail` defaults
`--tbt-rail-width` to `240px`, which suits a rail of short destination labels; a
list of lesson titles wants more. The consumer sets it:

```css
.my-plugin__rail { --tbt-rail-width: 360px; }
```

**Every `var()` in `tbt-rail.css` carries a literal fallback, and they must stay
there:** that is what lets TBT Swipe use the rail without loading `tbt-tokens`
and without migrating its private vocabulary. Removing them silently breaks
Swipe. It is also why the handle declares no dependency — naming `tbt-tokens`
there would force the token file onto Swipe pages, which is exactly what the
fallbacks exist to avoid. A consumer that *does* use the shared vocabulary
enqueues `tbt-tokens` itself, as it already does today.

Below 782px the rail becomes a horizontal strip rather than disappearing, so its
destinations stay reachable; the active row's blue rule moves to the bottom edge.

---

## The rules

**1. TBT Hub owns `tbt-tokens` and `tbt-components`.** No other plugin may
define what those handles point at when Hub is active.

**2. A plugin may vendor a fallback copy, but only behind a `wp_style_is()`
check.** Register under the *same* handle, only when it is not already
registered:

```php
if ( ! wp_style_is( 'tbt-tokens', 'registered' ) ) {
    wp_register_style( 'tbt-tokens', $plugin_url . 'assets/vendor/tbt/tbt-tokens.css', array(), $ver );
}
```

Registering under a *different* handle would put two copies of the vocabulary
on one page. Registering unconditionally would beat Hub to its own handle.

**3. A vendored copy must stay byte-identical to the Hub original.** That is
the whole point: `diff` against this repository is then the drift check, and
it either passes or it does not. Anything plugin-specific belongs in a
`README.txt` beside the copy, not in the CSS.

**4. Never enqueue a shared handle for a file whose contents you do not
control.** If a plugin needs a token the Hub does not define, the token goes
into the Hub — or the plugin uses a private, plugin-prefixed handle for a
private file. Those are the only two options.

**5. Adding a token is for a recurring need,** not to solve one screen. Style
Book §13.

---

## Why these rules exist

TBT Swipe went down in production because `frontend.css` was served a token
file it was never written against — a different plugin had registered the
`tbt-tokens` handle first, pointing it at a vocabulary Swipe did not share.
Swipe 1.4.1 fixed the direct cause by taking its own private handle.

For the record, the plugin that had registered the handle ahead of Swipe was
**TBT Notes' fallback path**, not TBT Hub. That fallback was firing on every
request precisely because Hub — which was supposed to own the handle — shipped
no stylesheet and registered nothing at all. The ownership rule was real in the
code comments and absent from the code. Hub 1.1.0 closed that gap; rule 4 is
what stops the same shape of failure recurring.
