# TBT Hub 1.8.0 — AI Keys: Speaking Cards slot and OpenAI images

**Repo:** `aparatofan/TBT-Hub`, from `main` at **1.7.0**. **Version:** `TBT_HUB_VERSION = '1.8.0'` (plugin header too). **`TBT_HUB_DB_VERSION` stays `'1.0'`:** no schema change.

Never push or merge to `main`: open a PR and stop.

**Files touched:**
- `includes/class-tbt-ai.php`
- `includes/class-tbt-ai-admin.php`
- `tests/test-ai-client.php`
- `tbt-hub.php` (version only)
- `README.md` (AI Keys section)
- `CLAUDE.md` (the AI keys line)
- this spec as `docs/SPEC-1.8.0.md`

## Why

Mariusz's decisions (8 Dec 2026):
- The new tool **TBT Speaking Cards** gets its own OpenAI key, like every other tool, so its spend shows on its own line.
- Speaking Cards needs **pictures**: one small square illustration per card. The provider is **OpenAI** (already paid for), not Gemini.
- Text (AI writes a card's situation) and pictures both use that one key.

Today `TBT_AI` can only send text. This release adds:
- a `speaking_cards` text slot;
- one image slot with its own model and quality;
- `TBT_AI::image()`;
- logging of image calls in Spend.

Nothing changes for the other tools.

## Locked decisions

1. **One key per tool.** The image slot `speaking_cards` uses the key saved in the **text** row `speaking_cards`. There is no second key field.
2. **OpenAI only for images.** The Anthropic backup has no image model, so `image()` never falls back.
3. **Model and quality** are set in AI Keys:
   - model placeholder: `gpt-image-2.5-flare`, OpenAI's fast everyday image model;
   - quality: `low` / `medium` / `high`, default `medium`.
4. Images come back as base64 and Hub never stores them. Saving the picture is the calling tool's job.

---

## Phase 0 — read-only (stop and report)

1. Confirm `main` is **1.7.0** with nothing in flight. **Hard stop** if not.
2. Read `includes/class-tbt-ai.php`: `text_slots()`, `settings()`, `openai_call()`, `post()`, `log_attempt()`, `test()`.
3. Read `includes/class-tbt-ai-admin.php`: `save()`, `render_keys()`, `price_models()`, `render_spend()` (the `%:test` exclusion and the `$labels` map).
4. Report:
   - a. how `save()` reads the posted text rows (field names), so the image rows can follow the same pattern;
   - b. whether `post()` can be reused for the images endpoint as it is (JSON body, Bearer header);
   - c. that adding a slot to `text_slots()` makes it appear in the Keys table and in Spend with no other change (expected: yes).
5. **Stop.**

---

## Tasks

### T1 — Slots and settings (`class-tbt-ai.php`)

1. **Text slot.** Append `'speaking_cards' => 'Speaking Cards'` at the **end** of `text_slots()`. Never reorder the existing slugs.
2. **Image slots**, a new method in display order:
   ```php
   public static function image_slots() {
       return array( 'speaking_cards' => 'Speaking Cards' );
   }
   ```
3. **Settings.** Add an `image` branch to the defaults in `settings()` and merge it like `audio`:
   ```
   'image' => [ '<slot>' => [ 'model' => '', 'quality' => '' ], … ]
   ```
   The option shape stays additive. Old saved options without `image` load as empty rows.
4. **Getters:**
   ```php
   TBT_AI::has_image_key( $slot ): bool   // the text key of the same slug is set
   TBT_AI::image_model( $slot ): string   // '' when unset
   TBT_AI::image_quality( $slot ): string // 'low'|'medium'|'high'; '' when unset
   ```
5. A constant `DEFAULT_IMAGE_MODEL = 'gpt-image-2.5-flare'`. It is used **only** as the admin field's placeholder and in `test()`, never silently in `image()`.

### T2 — `TBT_AI::image()`

```php
/**
 * @param string $slot Image slot.
 * @param array  $args {
 *     @type string $prompt        Required.
 *     @type string $size          Default '1024x1024'.
 *     @type string $quality       Overrides the slot's quality.
 *     @type string $default_model Used when the slot has no model.
 *     @type int    $timeout       Seconds, default 150.
 * }
 * @return array|WP_Error [ 'b64', 'mime', 'provider' => 'openai', 'model',
 *                          'input_tokens', 'output_tokens' ]
 */
public static function image( $slot, array $args )
```

Behaviour:
1. **Guards** (same messages style as `text()`):
   - no key → `WP_Error( 'tbt_ai_no_key', … )`;
   - no model (slot or `default_model`) → `tbt_ai_no_model`;
   - empty prompt → `tbt_ai_no_prompt`.
2. **Quality:** `$args['quality']`, then the slot's quality, then `'medium'`. Anything not in `low|medium|high` becomes `medium`.
3. **Request:** `POST https://api.openai.com/v1/images/generations` (new constant `OPENAI_IMAGES_ENDPOINT`), through `post()`. The body comes from a new pure builder `build_openai_image_body( $model, $prompt, $size, $quality, $format = true )`:
   ```json
   { "model": "…", "prompt": "…", "n": 1, "size": "1024x1024", "quality": "medium",
     "output_format": "webp", "output_compression": 82 }
   ```
   With `$format = false`, the last two keys are left out (PNG).
4. **One retry:** on HTTP 400 whose error message mentions `output_format` or `output_compression`, call again once with `$format = false`.
5. **Parse** with a new pure `parse_openai_image( $code, array $data, $model, $mime )`:
   - The success return array:
     - `b64` = `data[0].b64_json`;
     - `mime` = `image/webp`, or `image/png` after the retry;
     - tokens from `usage.input_tokens` / `usage.output_tokens` (0 when missing).
   - Errors: an empty `b64_json` → `WP_Error` "OpenAI returned no image."; a non-200 → the same `"OpenAI HTTP <code>: <detail>"` form as `parse_openai()`. A content-policy refusal arrives as a 400 with a message, which passes through unchanged.
6. **Logging:** every attempt writes one row through `log_attempt()`:
   - `tool = 'image:<slot>'`, `provider = 'openai'`, the model, tokens;
   - the base64 is **never** logged or kept.
7. **No backup**, and never a fatal. The method returns a `WP_Error` instead.

### T3 — Admin, Keys tab (`class-tbt-ai-admin.php`)

1. The **Text tools** table gets the new row "Speaking Cards" on its own, through `text_slots()`.
2. A new table **Images (OpenAI)** goes under Text tools and above Audio:
   - Columns: Tool · Key · Model · Quality · Test.
   - **Key**: plain text, `Uses the Speaking Cards key above` (and `•••• last4` when set, `not set` when not). No input here.
   - **Model**: a text input, `placeholder="gpt-image-2.5-flare"`.
   - **Quality**: a `<select>` with Low, Medium (default), High.
   - Help under the table: *Pictures use the tool's text key. Medium is enough for the small card pictures; High costs about three times more.*
3. `save()` stores `image[<slot>][model]` (sanitize_text_field) and `image[<slot>][quality]` (whitelist), same nonce and capability as today.
4. **Test** (`kind = 'image'`) must not generate a picture, because a picture costs money:
   - It sends `GET https://api.openai.com/v1/models/<model>` with the key; the model is the saved one or else `DEFAULT_IMAGE_MODEL`.
   - 200 → `✓ Works (<model>, 0.4 s)`; otherwise `✗ HTTP <code>: <message>`.
   - It logs as `image:<slot>:test`, so the existing `%:test` filter keeps it out of Spend.
5. **Prices:** `price_models()` also lists every image model in use or in the log. Mariusz fills in the per-1M input and output prices from OpenAI's price page. With no price, the row shows tokens only, as today.

### T4 — Spend tab

- The labels map gets `'image:<slot>' => '<Label> (images)'`, e.g. "Speaking Cards (images)".
- Text rows ("Speaking Cards") and image rows stay separate.
- Nothing else changes.

### T5 — Tests (`tests/test-ai-client.php`, no WordPress)

Add assertions for:
- `build_openai_image_body()` with and without format: keys present / absent, `n = 1`, quality whitelist;
- `parse_openai_image()`:
  - success with usage;
  - success without usage (tokens 0);
  - empty `data`;
  - a 400 with `error.message`;
- `image_slots()` slugs are a subset of `text_slots()` slugs.

### T6 — Housekeeping

- Bump `TBT_HUB_VERSION` and the header to `1.8.0`.
- README, AI Keys section: add `image_slots()`, `has_image_key()`, `image_model()`, `image_quality()` and `image()` with the return shape.
- CLAUDE.md, the AI keys line: append *"Images (1.8.0): `TBT_AI::image()`, OpenAI only, slot key = the text key of the same slug; never log or store the image data."*
- Do **not** touch `tbt-tokens.css` / `tbt-components.css`.

## Validation

```bash
for f in tbt-hub.php includes/*.php; do php -l "$f"; done
php tests/test-ai-client.php
```

## Out of scope

- Speaking Cards itself (its own spec, 0.1.0).
- Gemini or any other image provider.
- Image editing or variations.

## Manual steps for Mariusz after deploy

1. In the OpenAI dashboard, project **TBT Notes**: create the key **TBT Speaking Cards**.
2. **TBT → AI Keys**: paste it in the **Speaking Cards** text row and set the text model (the same one Swipe uses). Then **Save**.
3. In **Images (OpenAI)**, leave Model empty (or type `gpt-image-2.5-flare`), set Quality to **Medium**, then **Save** and **Test**.
4. If Test says the organisation must be verified for image models, do that in OpenAI → Settings → Organization, then test again.
5. Add prices for the image model in **Prices**.

## Acceptance checklist (live)

- [ ] **AI Keys → Keys:**
  - [ ] a **Speaking Cards** row in Text tools;
  - [ ] a new **Images (OpenAI)** table with one Speaking Cards row that shows the same `•••• last4` as the text row.
- [ ] Image **Test** → `✓ Works (gpt-image-2.5-flare, …)`. A model name with a typo → `✗ HTTP 404 …`. No new row in Spend.
- [ ] Text **Test** on Speaking Cards → `✓ Works`.
- [ ] Save, reload: model and quality are kept. View source: no key in the HTML.
- [ ] Every other tool's row and its Test work as before. Swipe still generates.
- [ ] No PHP notices. `tbt_hub_db_version` is still `1.0`.
- [ ] (After Speaking Cards 0.1.0) Spend shows **Speaking Cards** and **Speaking Cards (images)** as separate rows.
