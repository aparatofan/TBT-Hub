# TBT Hub 1.9.0 — AI Keys: Gemini as an image provider

*Revised 8 Dec 2026 after Phase 0: `v1` endpoint, `imageSize: '1K'`, the wider aspect list, the Spend footnote, and `normalise_image_provider()` for T5.*

**Repo:** `aparatofan/TBT-Hub`, from `main` at **1.8.0**. **Version:** `TBT_HUB_VERSION = '1.9.0'` (plugin header too). **`TBT_HUB_DB_VERSION` stays `'1.0'`:** no schema change.

Never push or merge to `main`: open a PR and stop.

**Files touched:**
- `includes/class-tbt-ai.php`
- `includes/class-tbt-ai-admin.php`
- `tests/test-ai-client.php`
- `tbt-hub.php` (version only)
- `README.md` (AI Keys section)
- `CLAUDE.md` (the AI keys line)
- this spec as `docs/SPEC-1.9.0.md`

## Why

Mariusz's decision (8 Dec 2026): Speaking Cards pictures look much better from **Google Gemini** than from OpenAI with the same prompt (tested side by side). So Hub gets Gemini as a second **image** provider, chosen per image slot in AI Keys.

Nothing changes for text, audio or the Anthropic backup. Speaking Cards needs no code change for the switch: it keeps calling `TBT_AI::image( 'speaking_cards', … )`. (Speaking Cards 0.1.3 already saves JPEG as well as PNG/WebP.)

## Locked decisions

1. **Provider per image slot:** `openai` (default, today's behaviour) or `gemini`. Stored as `image[slot][provider]`. Old settings without it read as `openai`.
2. **One Google key** for all Gemini image calls: `gemini[key]`, encrypted like every other key. Hub's Spend tab already splits spend per tool, so one key is enough.
3. **Model** stays a free-text field per image slot. Placeholder and fallback for Gemini: `DEFAULT_GEMINI_IMAGE_MODEL = 'gemini-3.1-flash-image'`. The caller's `default_model` (an OpenAI name) is used **only** when the provider is OpenAI.
4. **Quality** (low / medium / high) is OpenAI only. Gemini ignores it.
5. **No fallback between providers.** A Gemini failure returns a `WP_Error`, as an OpenAI failure does today. The tool shows its own message.
6. The key goes in the `x-goog-api-key` **header**, never in the URL. Keys and base64 image data are never logged.

---

## Phase 0 — read-only (stop and report)

1. Confirm `main` is **1.8.0** with nothing in flight. **Hard stop** if not.
2. Read in `includes/class-tbt-ai.php`: `settings()`, `has_image_key()`, `image_model()`, `image()`, `post()`, `build_openai_image_body()`, `parse_openai_image()`, `test_image()`, `log_attempt()`.
3. Read in `includes/class-tbt-ai-admin.php`: `save()`, `render_keys()` (the Images table and the Backup section), `price_models()`, `render_spend()`.
4. If you can reach the web, check Google's current Gemini API image-generation docs and confirm:
   - the endpoint `POST https://generativelanguage.googleapis.com/v1/models/{model}:generateContent` (Google's current REST examples use `v1`);
   - `generationConfig.responseModalities` and `generationConfig.imageConfig.aspectRatio`;
   - that the image comes back as `candidates[0].content.parts[].inlineData { mimeType, data }`;
   - `usageMetadata.promptTokenCount` / `candidatesTokenCount`;
   - the current image model IDs.
   Report anything that differs from T2 below. **Hard stop** if the request or response shape is different.
5. **Stop.**

---

## Tasks

### T1 — Settings (`class-tbt-ai.php`)

1. Constants:
   ```php
   const GEMINI_ENDPOINT            = 'https://generativelanguage.googleapis.com/v1/models/';
   const DEFAULT_GEMINI_IMAGE_MODEL = 'gemini-3.1-flash-image';
   ```
2. `image_providers()` returns `array( 'openai' => 'OpenAI', 'gemini' => 'Google Gemini' )`.
3. `settings()`:
   - add `'gemini' => array( 'key' => '' )`, merged from storage like `backup`;
   - each image row defaults to `array( 'provider' => 'openai', 'model' => '', 'quality' => '' )`. An unknown stored provider reads as `openai`.
4. New helpers:
   - `gemini_key()`: the decrypted Google key, or `''`;
   - `image_provider( $slot )`: `openai` | `gemini`.
5. `has_image_key( $slot )`: the slot exists **and**, for `gemini`, `gemini_key()` is not empty; for `openai`, `has_key( $slot )` as today.
6. Update the docblock on `image_slots()`: an OpenAI image slot uses the text key of the same slug; a Gemini one uses the Google key.

### T2 — `TBT_AI::image()` with Gemini

Keep the OpenAI path **exactly** as it is. At the top, branch:

```php
if ( 'gemini' === self::image_provider( $slot ) ) {
    return self::gemini_image( $slot, $args );
}
```

**`gemini_image( $slot, $args )` (private):**
- key = `gemini_key()`, else `WP_Error( 'tbt_ai_no_key', 'No Google (Gemini) key in TBT → AI Keys.' )`.
- model = `image_model( $slot )`, else `DEFAULT_GEMINI_IMAGE_MODEL`. Ignore `$args['default_model']` and `$args['quality']`.
- prompt: required, as today.
- timeout: as today (`DEFAULT_IMAGE_TIMEOUT`).
- `POST GEMINI_ENDPOINT . rawurlencode( $model ) . ':generateContent'` through `post()`, with headers `x-goog-api-key: {key}`. The body comes from `build_gemini_image_body( $prompt, $size, array( 'IMAGE' ) )`.
- **One retry:** if the answer is HTTP 400 and the error message mentions `modalit` (case-insensitive), send it once more with `array( 'TEXT', 'IMAGE' )`. Some models need both.
- Parse with `parse_gemini_image( $code, $data, $model )`.
- Log with `log_attempt( 'image:' . $slot, 'gemini', $model, $call )`, counts only, as the OpenAI path does.
- Return the same shape as OpenAI: `[ 'b64', 'mime', 'provider' => 'gemini', 'model', 'input_tokens', 'output_tokens' ]`.

**Pure helpers (public static, tested):**

`gemini_aspect( $size )`: `'1024x1024'` → `'1:1'`. For any `WxH`, reduce the ratio; return it if it is one of `1:1, 1:4, 1:8, 2:3, 3:2, 3:4, 4:1, 4:3, 4:5, 5:4, 8:1, 9:16, 16:9, 21:9`, else `'1:1'`. Empty or garbage → `'1:1'`.

`build_gemini_image_body( $prompt, $size, array $modalities )`:
```php
array(
    'contents'         => array( array( 'parts' => array( array( 'text' => (string) $prompt ) ) ) ),
    'generationConfig' => array(
        'responseModalities' => array_values( $modalities ),
        'imageConfig'        => array(
            'aspectRatio' => self::gemini_aspect( $size ),
            'imageSize'   => '1K',   // uppercase K; the cheapest standard size
        ),
    ),
)
```

`parse_gemini_image( $code, array $data, $model )`:
- Not 200 → `WP_Error( 'tbt_ai_api', sprintf( 'Gemini HTTP %d: %s', $code, short( $data['error']['message'] ?? 'unknown error' ) ), [ 'http' => $code ] )`.
- `promptFeedback.blockReason` set → `WP_Error( 'tbt_ai_blocked', 'Gemini blocked the prompt: ' . $reason )`.
- Walk `candidates[0].content.parts`. Take the **first** part with `inlineData.data` (also accept the snake-case `inline_data` / `mime_type`). `mime` = its `mimeType`, else `image/png`.
- No image part → `WP_Error( 'tbt_ai_empty', 'Gemini returned no image' . ( finishReason ? " ($finishReason)" : '' ) . '.' )`.
- Tokens: `usageMetadata.promptTokenCount` → input, `usageMetadata.candidatesTokenCount` → output (0 when missing).

### T3 — Test button (`test_image()`)

For a Gemini slot:
- no Google key → `'No Google (Gemini) key saved yet.'`;
- `GET GEMINI_ENDPOINT . rawurlencode( $model )` with `x-goog-api-key`, timeout 20. This only looks the model up, so it generates nothing and costs nothing;
- 200 → OK; otherwise `HTTP %d: {error.message}`;
- log as `image:{slot}:test`, provider `gemini` (Spend already leaves `:test` out).

The OpenAI branch is unchanged.

### T4 — AI Keys page (`class-tbt-ai-admin.php`)

**Images table** (heading becomes **"Images"**, no longer "Images (OpenAI)"). Columns: Tool · **Provider** · Key · Model · Quality · Test.
- **Provider:** `<select name="image[slot][provider]">` with OpenAI / Google Gemini.
- **Key** cell: for OpenAI, "Uses the {Tool} key above (…mask…)", as today; for Gemini, "Uses the Google key below (…mask…)". It follows the saved provider; no live switching is needed.
- **Model** placeholder: `DEFAULT_IMAGE_MODEL` for OpenAI, `DEFAULT_GEMINI_IMAGE_MODEL` for Gemini (saved provider).
- **Quality:** unchanged, with "(OpenAI only)" after the select.
- Description under the table: *"Choose the provider per tool. OpenAI pictures use the tool's text key; Gemini pictures use the Google key below. Quality applies to OpenAI only."*

**New section** after Images, before Backup: **"Google (Gemini) — images"**.
- One row: Key (mask) · New key (password field, placeholder `AIza… (leave blank to keep)`) · Remove checkbox.
- Description: *"Create the key in Google AI Studio (aistudio.google.com → Get API key). Image generation needs billing switched on for that Google project."*

**`save()`:**
- Gemini key: new / remove, exactly like the backup key, stored in `$s['gemini']['key']`.
- Image rows: also `provider`, via `sanitize_key`, kept only if it is in `image_providers()`, else `openai`.

**`price_models()`:** for an image row with no model, add the default **of its provider**.

**Spend:** no change expected. Rows carry provider `gemini`, and cost comes from the Prices table per 1M tokens as for every other model. Confirm in Phase 0 that nothing in `render_spend()` assumes `openai` / `anthropic` / `elevenlabs` only. If it does, report it.

**Spend footnote:** add Google to the list of dashboards ("Your OpenAI, Anthropic, Google and ElevenLabs dashboards show…").

**Prices description:** add one sentence: *"For Gemini image models, enter the output price per 1M tokens from Google's price page."*

### T5 — Tests (`tests/test-ai-client.php`)

Add:
- `gemini_aspect`: `1024x1024` → `1:1`; `1536x1024` → `3:2`; `1024x1536` → `2:3`; `1000x300` → `1:1`; `''` → `1:1`; `abc` → `1:1`.
- `build_gemini_image_body`: the prompt is in `contents[0].parts[0].text`; modalities pass through; aspect is `1:1`; `imageSize` is `1K`.
- `parse_gemini_image`:
  - success with `inlineData` PNG and usage;
  - success with snake-case `inline_data` and `image/jpeg`;
  - a text part before the image part → picks the image;
  - 200 with no image + `finishReason: SAFETY` → `Gemini returned no image (SAFETY).`;
  - `promptFeedback.blockReason` → the blocked error;
  - 400 → `Gemini HTTP 400: …`.
- The settings default: an image row without `provider` reads as `openai` through a pure helper `normalise_image_provider( $value )`, used by `settings()` and `image_provider()` (the test file has no `get_option` stub).

All existing tests keep passing.

### T6 — Docs

- `README.md` (AI Keys): the provider choice, the Google key, the billing note, the test button for Gemini.
- `CLAUDE.md`: the AI keys line now says images go through OpenAI **or** Gemini per slot, with one Google key; the key goes in a header; no cross-provider fallback.

## Validation

```bash
for f in tbt-hub.php includes/*.php; do php -l "$f"; done
php tests/test-ai-client.php
```

## Out of scope

- Gemini for text tools.
- Sending a style reference image with the prompt (possible later if the style drifts).
- Batch generation, image editing.

## Manual steps for Mariusz

**Before merging (Google side):**
1. Go to **aistudio.google.com** and sign in with the Google account for TBT.
2. **Get API key → Create API key → in a new project** named **TBT**. Copy the key (starts with `AIza…`) and keep it for step 6.
3. **Switch on billing** for that project. AI Studio shows a *Set up billing* link. Image models have no free tier on the API, so this is required. You add the card yourself.
4. Optional but wise: Google Cloud console → **Billing → Budgets & alerts → Create budget** for the TBT project, for example $10 a month with email alerts.
5. In AI Studio, try the prompt with the image models offered (for example **gemini-3.1-flash-image** and the cheaper **Nano Banana** one). Note the model ID whose pictures look like your Gemini test.

**After merging (TBT side):**

6. **TBT → AI Keys:**
   - **Google (Gemini) — images:** paste the key;
   - **Images → Speaking Cards:** Provider **Google Gemini**, Model = the ID from step 5.
   - **Save**, then **Test** on the Speaking Cards image row → ✓.
7. **Prices:** add the model with its output price per 1M tokens from Google's price page (for the Spend estimate).

## Acceptance checklist (live)

- [ ] AI Keys shows the Provider column, the "(OpenAI only)" note on Quality, and the new Google section.
- [ ] Saving with no changes keeps everything as it was, and Speaking Cards still makes OpenAI pictures while its provider is OpenAI.
- [ ] Gemini key saved → masked; **Remove** clears it.
- [ ] Provider **Google Gemini** + model → **Test** gives ✓. A wrong model ID gives ✗ with Google's message.
- [ ] In Speaking Cards, **Make picture (AI)** → a watercolour picture, saved in the Media Library (PNG or JPG), shown square on the card.
- [ ] Spend: **Speaking Cards (images)** counts the Gemini calls, with tokens; with a price entered, it shows a cost.
- [ ] With the Google key removed, the Speaking Cards picture button disappears, and situations still work.
- [ ] PHP error log: nothing new, and no key or base64 anywhere in it.
