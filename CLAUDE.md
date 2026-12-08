# TBT Hub — Claude Code guidance

Keep this file concise. It is loaded at the start of every Claude Code session.

## Start here

- This is a small repository: inspect `git status`, then read only the file(s) relevant to the task.
- Do not load `README.md` automatically unless the task concerns shared-design-system rules or consumer behavior.
- Avoid changing unrelated menu, capability, registry, or design-system behavior while solving a local task.

## Project role

- TBT Hub is the central WordPress admin menu/index for TBT plugins.
- It is also the canonical owner of the shared TBT design system.
- Main PHP file: `tbt-hub.php`.
- Canonical shared styles: `assets/css/tbt-tokens.css` and `assets/css/tbt-components.css`.
- There is no build step or application framework.

## Shared design-system invariants

- Hub owns the WordPress style handles `tbt-tokens` and `tbt-components`.
- Register those handles; do not globally enqueue them from Hub.
- Registration happens early (`wp_enqueue_scripts` priority 5) so consumers can find the canonical handles before deciding whether to use a fallback.
- `tbt-components` depends on `tbt-tokens`.
- Hub also owns the standalone handles `tbt-tree` and `tbt-rail`. These are registered separately from `tbt-components` and are enqueued by consumers on demand. `tbt-rail.css` carries literal fallbacks for every custom property so it renders in plugins that do not load `tbt-tokens`; do not remove them.
- Consumer plugins may vendor fallback copies, but those copies must remain byte-identical to the Hub originals and register under the same handle only when Hub has not already registered it.
- Never create a second shared handle pointing at a divergent token vocabulary.
- Add a shared token/component only for a recurring suite-wide need, not to solve one isolated screen.
- A change here can affect multiple TBT plugins. Treat token/component edits as cross-plugin changes and call out the blast radius.

## Cross-repository boundary

- TBT Notes and TBT Matching Games consume Hub's shared design system and carry fallbacks.
- TBT Swipe deliberately uses its own private style vocabulary/handle; do not migrate it into Hub incidentally.
- When changing canonical shared CSS, verify consumer fallback copies are synchronized when those repositories are available; otherwise explicitly flag the required sync.

## PHP invariants

- Preserve menu priorities that let the Hub parent exist before consumer plugins register submenus.
- Keep the plugin registry filter-based (`tbt_hub_items`) so the Overview reflects active consumers rather than a hard-coded list.
- The owner-capability block is intentionally mirrored with TBT Register and guarded so either plugin can provide it. Do not edit that block in only one repository unless the task explicitly accepts divergence.
- Follow existing WordPress escaping/capability practices on admin output.
- AI keys and calls (1.7.0): tools use `TBT_AI` (`includes/class-tbt-ai.php`) when Hub has a key for their slot; never print, log or commit a key. Slot slugs and the `tbt_hub_ai_keys` option shape are data contracts — additive only. Run `php tests/test-ai-client.php` after changing the client. Images (1.8.0, Gemini 1.9.0): `TBT_AI::image()` goes through OpenAI or Gemini, chosen per image slot (`image[slot][provider]`, default `openai`). OpenAI uses the text key of the same slug; Gemini uses one Google key (`gemini[key]`), sent in the `x-goog-api-key` header, never in the URL. No fallback between providers. Never log or store the image data.

## Validation

For PHP changes:

```bash
php -l tbt-hub.php
```

For shared CSS changes, inspect the diff carefully and check downstream fallback parity where possible. If browser/WordPress behavior cannot be exercised locally, state what needs a live check.

## Git and deployment

- Do not commit directly to `main`; use a focused feature branch unless explicitly instructed otherwise.
- Inspect the final diff before finishing.
- Every push to `main` triggers the Hub FTPS deployment workflow.
- Markdown files are excluded from the FTP upload, but the workflow itself still starts for a Markdown-only push because the trigger has no Markdown `paths-ignore` rule.
- Never change FTP credentials, secrets, or server paths unless the task is specifically about deployment.

## Context discipline

- Prefer a narrow read of `tbt-hub.php` or the relevant CSS file over broad repository exploration.
- Do not paste full stylesheets, long logs, or large README sections into the conversation when a summary is enough.
- At completion, report the changed surface, validation, downstream sync needs, and any manual verification briefly.
- Use a fresh Claude Code session for an unrelated new task.
