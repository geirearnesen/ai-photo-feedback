# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

A WordPress plugin (no build step) that lets logged-in users upload a photo via the `[ai_photo_feedback]` shortcode and get feedback from Claude, either as free-text feedback (`mode="feedback"`, default) or as a scored scorecard (`mode="scorecard"`, modelled on `doc/scorecard.pdf`). In feedback mode the user picks "Gentle tips" or "Thorough critique" (`tone="choose"`, default; `tone="gentle"`/`"thorough"` fixes one and hides the choice). Other attributes: `print="no"` hides the print / save-as-PDF button; `title` / `description` set the card header. The front-end design follows `doc/new-user-ui.png` (card, drag-and-drop zone, prompt pre-filled with the admin default prompt, full-width button). Admins configure it under **Settings → AI Photo Feedback**. Requires PHP 8.1+ and WordPress 6.0+.

## Commands

```bash
./build.sh                     # release zip in dist/ (clean copy, composer --no-dev, .mo, checks, smoke test); vendor/ is not in git
composer install --no-dev      # vendor/ must exist; the plugin shows an admin notice and does nothing without it
php tests/smoke.php            # offline test of the Claude call (stubs WP, mocks HTTP); exits non-zero on failure
php -l includes/*.php          # syntax check
node --check assets/aipf.js    # JS syntax check

# After adding/changing any translatable string: regenerate the template, update the nb_NO .po, recompile
xgettext --language=PHP --from-code=UTF-8 --keyword=__ --keyword=esc_html__ --keyword=esc_html_e --keyword=esc_attr__ --keyword=_e \
  --add-comments=translators: --package-name="AI Photo Feedback" -o languages/ai-photo-feedback.pot ai-photo-feedback.php includes/*.php
msgmerge --update languages/ai-photo-feedback-nb_NO.po languages/ai-photo-feedback.pot
msgfmt --check -o languages/ai-photo-feedback-nb_NO.mo languages/ai-photo-feedback-nb_NO.po
```

There is no WordPress install in this repo; anything beyond `tests/smoke.php` must be tested by copying/symlinking the folder into `wp-content/plugins/` of a WP site. `composer.json` pins `config.platform.php` to 8.1.0 so resolved dependencies stay compatible with the plugin's `Requires PHP` header; keep that in sync if the minimum changes. `vendor/` must ship in the plugin zip.

## Architecture

Request flow: shortcode renders form → `assets/aipf.js` (drop zone or file picker; scales the photo down in the browser to Claude's max useful size, 2576 px long edge / ~3.5 MP, as JPEG, when it is larger than that or than the server's upload limit) POSTs `multipart/form-data` (`image`, `prompt`) to `POST /wp-json/aipf/v1/feedback` with an `X-WP-Nonce` (`wp_rest`) header → REST controller validates → feedback service calls Claude → JSON `{feedback, truncated, remaining}` → JS renders markdown.

- `includes/class-aipf-settings.php` — single source of config. All settings live in one option array `aipf_settings` (`AIPF_Settings::get()` merges with `defaults()`). Also owns role-based access (`user_allowed()`: empty `allowed_roles` = all logged-in users), the allowed MIME list, the 5 MB API image cap, and the admin "Test connection" AJAX action (`models->retrieve`, a free call).
- `includes/class-aipf-feedback-service.php` — the only place that talks to Claude. `create_message()` is the single API call; `get_feedback()` returns markdown, `get_scorecard()` adds `output_config.format` (a JSON schema built from the admin's category list, keys `cat_1..cat_N`) and `build_scorecard()` clamps scores to 1–10 in 0.5 steps and computes the overall score and label itself, so the total always matches the table. Scorecard mode uses the separate `scorecard_prompt` setting as system prompt (it holds the scoring rubric) instead of `system_prompt`. Calls go through the official `anthropic-ai/sdk` (not `wp_remote_post`), using `$client->beta->messages->create(...)` because the request sends `fallbacks: 'default'` with the `server-side-fallback-2026-07-01` beta. Throws `AIPF_Exception` whose message is always safe to show end users; `admin_error_message()` gives the detailed version (logged via `error_log`, shown in Test connection).
- `includes/class-aipf-rest-controller.php` — auth (`permission_callback`; cookie auth without a valid nonce is treated as logged out, which is the CSRF protection), upload validation (type sniffed from file contents with `wp_get_image_mime`, never trusted from the browser), per-user daily limit in user meta `aipf_usage` (only successful calls count), and a per-user transient lock to stop concurrent/double submissions.
- `includes/class-aipf-shortcode.php` — renders the form, or a login/no-access/not-configured notice; passes config to JS via `wp_localize_script('aipf', 'aipfConfig', ...)`.
- `includes/class-aipf-usage-log.php` — optional usage log (admin setting `log_usage`, off by default). The REST controller calls `record()` after each Claude call; one tab-separated line (time, user ID, username, mode, ok/error) goes to a monthly file in `uploads/aipf-logs/`, or the `AIPF_LOG_DIR` constant. Uploads is public, so the folder gets `.htaccess`/`index.php` and file names include a `wp_hash` suffix (nginx ignores `.htaccess`). Logging failures go to `error_log` and never break a request. Requests rejected before the call (limit, bad file) are not logged. Retention: `purge()` deletes monthly files older than `log_retention_months` (default 12, 0 = forever) via a daily WP-Cron event `aipf_purge_logs` and on every settings save; it only matches files with this site's hash suffix. The event is cleared on deactivation and uninstall.
- `includes/class-aipf-users-column.php` — "Photo reviews" column in Users → All Users (admin only): running total from user meta `aipf_usage_total` (incremented with the daily counter in `count_usage()`, successful reviews only, counted from version 1.5.0 on, no backfill) plus today's count; sortable via a named `meta_query` clause with an OR `NOT EXISTS` branch so users without the meta are not dropped.
- `uninstall.php` — deletes `aipf_settings`, all `aipf_usage` and `aipf_usage_total` user meta, and `uploads/aipf-logs/` (not a custom `AIPF_LOG_DIR`).

## Conventions and gotchas

- **Prompts:** in feedback mode the system prompt depends on the tone: `system_prompt` (admin "Instructions: Gentle tips"; key kept from before tones existed) or `critique_prompt` ("Instructions: Thorough critique"), mapped in `AIPF_Feedback_Service::TONES`; scorecard mode uses `scorecard_prompt` and ignores the tone. The usage log records the mode as `feedback-gentle`, `feedback-thorough` or `scorecard`; the admin "Default prompt" is used as the user text only when the user leaves theirs empty (and is the textarea placeholder).
- **SDK parameter names:** the PHP SDK takes camelCase named args (`maxTokens`, `outputConfig`) and camelCase nested keys (`'mediaType'` in image sources), serialized to snake_case on the wire. Check `vendor/anthropic-ai/sdk/src` for exact shapes rather than guessing. The SDK sends the key as `Authorization: Bearer`.
- **API key:** the `AIPF_ANTHROPIC_API_KEY` constant in `wp-config.php` overrides the DB-stored key. The key is always passed explicitly to `new Client(apiKey: ...)` so the SDK never falls back to server env vars or CLI profiles. Never echo the saved key into the settings page (it shows only the last 4 chars).
- **`AIPF_Settings::sanitize()` must stay idempotent:** WordPress runs it twice when the option is first created (second pass gets its own output). A blank key field means "keep the saved key".
- **Models:** the admin dropdown offers `claude-opus-5-5` (default), `claude-sonnet-5-5`, `claude-haiku-5-5`; effort is set explicitly via `outputConfig` (Opus 5.5's default is `medium`). Thinking is left at the model default (adaptive). Don't add `thinking: disabled` or `budget_tokens`; current models reject them.
- **Two size limits:** users may *pick* files up to `AIPF_Settings::MAX_SELECT_MB` (20 MB, shown in the UI); what is *uploaded* must fit `max_upload_mb` (≤ 5 MB, the API limit) and PHP's `wp_max_upload_size()`, passed to JS as `uploadBytes`. The browser resize bridges the two. Allowed types are JPEG, PNG, WebP (`ALLOWED_MIME_TYPES`, shared by PHP and JS).
- **Translations:** all source strings are English; Norwegian (`nb_NO`) lives in `languages/`. JS strings are translated in PHP and passed through `aipfConfig.i18n`, so there are no JS translation files. Defaults in `AIPF_Settings::defaults()` are translated at read time, but once an admin saves settings the stored text no longer follows the site language.
- **Printing:** `printReport()` in `assets/aipf.js` copies the report into a hidden iframe with `aipf.css` and calls `print()` there, so the PDF has no theme chrome. Styles for that document hang off `body.aipf-print-doc`; elements with `.aipf-print-only` (the feedback-mode header) are hidden on screen and shown there. The report is built with DOM methods and `textContent` (scorecard) or the escaping markdown renderer (feedback).
- **Bump `AIPF_VERSION`** when changing CSS/JS: it is the cache-busting `ver` on the asset URLs.
- **Front-end rendering:** `renderMarkdown()` in `assets/aipf.js` escapes all of Claude's text first and only then adds its own tags. Keep that order; never insert model output as raw HTML.
- Images are not saved anywhere; bytes go from the PHP upload tmp file straight to the API.
- Filter `aipf_guzzle_options` adjusts the Guzzle client (timeout, proxy); `tests/smoke.php` uses it to inject a mock handler.
- Strings are translatable with text domain `ai-photo-feedback`; code follows WordPress PHP style (tabs, `array()`, spaces inside parentheses).
