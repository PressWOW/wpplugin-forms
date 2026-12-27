# Integration

Integrations consume PressWOW Forms through documented constants, content types, blocks, REST routes, Abilities, hooks, filters, action/validation interfaces, and frontend CSS contracts rather than resolving internal services from `PressWOW\Forms\Plugin`. All features are self-contained (`PressWOW Multi-Language`, `Polylang`, and `Akismet` are optional runtime integrations).

## Constants and Native Updates

Bootstrap defines `PWFORMS_VERSION`, `PWFORMS_FILE`, `PWFORMS_PATH`, `PWFORMS_URL`, and `PWFORMS_BASENAME`. Update URI is `https://console.presswow.com/plugins/presswow-forms`; sites supply `PW_CONSOLE_USER` and `PW_CONSOLE_LICENSE` in `wp-config.php` for HTTPS Basic update checks (`update_plugins_console.presswow.com`, `plugins_api`, `upgrader_pre_download`) with redirect blocking and SHA-256 digest verification.

## Content Types and Post Meta

- `pwforms_form`: private reusable form block post type (`wp/v2/pwforms_form`), translatable (`pll_get_post_types`, `pwmlang_supported_post_types`), no shortcodes. Meta (`show_in_rest: true`, `edit_post`): `_pwforms_redirect_url`, `_pwforms_recipient_email`, `_pwforms_email_subject`, `_pwforms_label_position` (`left|top|inside`), `_pwforms_from_name`, `_pwforms_reply_to_field`, `_pwforms_actions` (max 20 envelopes `{ id, type, requirement?, settings }`), plus integration-managed `_pwforms_pwmlang_language_map`.
- `pwforms_submission`: private draft/submission post type (never translatable, no revisions). Administrative REST endpoint `wp/v2/pwforms_submission` grants list/read/delete only to `manage_options` and rejects all creates/updates with `403 rest_submission_immutable`. Standard meta writes are denied (`auth_callback => __return_false`).
  - REST-readable `_pwforms_*` meta: `_pwforms_form_id`, `_pwforms_source_id`, `_pwforms_embed_key` (stores immutable embed UUID), `_pwforms_page_url` (canonical permalink; empty for fragments without public URLs), `_pwforms_source_url` (browser-reported, explicitly untrusted), `_pwforms_page_title`, `_pwforms_payload`, `_pwforms_labels`, `_pwforms_email_sent`, `_pwforms_email_error`, `_pwforms_submitted_at`, `_pwforms_action_results`, `_pwforms_started_at`, `_pwforms_current_page`.
  - Server-only protected meta (`show_in_rest: false`): `_pwforms_final_payload`, `_pwforms_final_labels`, `_pwforms_client_id`, `_pwforms_locale`, `_pwforms_effective_settings`, `_pwforms_effective_settings_version`, `_pwforms_response_schema_snapshot`, `_pwforms_token`, `_pwforms_expires_at`, `_pwforms_retention_state`, `_pwforms_user_agent`, `_pwforms_ip_hash`, `_pwforms_attempt_id`, `_pwforms_payload_hash`, `_pwforms_lifecycle_state`, `_pwforms_public_response`, `_pwforms_page_history`, `_pwforms_touched_fields`.
- Option `pwforms_settings` (`show_in_rest: false`) stores `akismet_enabled` and registered global action settings namespaces (`Action_Type::settings_definition()`); use registered contracts rather than reading options directly. `Settings_Repository::sanitize()` preserves previously stored unknown namespaces while ignoring unknown keys supplied in raw input.

## Blocks and Structural Persistence Contract

Registered block names (all `apiVersion: 3`, zero shortcodes):

- `pwforms/form`, `pwforms/page`, `pwforms/textfield` (`text`, `email`, `tel`, `url`, `number`, `password`, `date`, `time`, `decimal`, `currency`), `pwforms/textarea`, `pwforms/single-checkbox`, `pwforms/multiple-checkboxes`, `pwforms/radio-buttons`, `pwforms/dropdown`, `pwforms/buttons`, `pwforms/button` (`submit|reset|next|previous`), and legacy `pwforms/submit-button` (compatibility only, hidden from inserter).
- Core variation `pwforms/form-columns` on `core/columns` adds `pwformsRole` and `pwformsLabelPosition` (`inherit|left|top|inside`). Core content/layout blocks allowed inside `pwforms/page` support `visibilityCondition`.

Persistence and structural rules for external authors/REST writers:

- Explicit `pwforms/page` blocks must live at document root; in paged documents, all fields and button containers must reside inside a root Page (`pwforms_invalid_form_structure` HTTP `400`).
- Synced `core/block` references must point to published, passwordless `wp_block` posts without overrides or cycles and within cumulative expansion budgets. Consume compiled schemas, `Form_Schema_Parser::parse_form_blocks()`, or `Visibility_Evaluator::evaluate_form()` (which expands synced patterns before evaluating conditions) instead of passing raw form markup through standalone `core/block` rendering. Because WordPress offers no pre-restore filter, programmatic revision restores must call `Form_Revision_Restore_Guard::restore_revision()` rather than `wp_restore_post_revision()`.
- Choice blocks (`multiple-checkboxes`, `radio-buttons`, `dropdown`) require non-empty visible labels and unique normalized submitted values (`pwforms_incomplete_choice_option`, `pwforms_duplicate_choice_value`). New defaults must store submitted values (`""` = no default). Single Checkbox normalizes blank/missing `value` to `yes`.
- `semanticPurpose` stores `""|inherit|none|name|email|organization|tel|url|message`; descriptors expose `semanticPurpose`, `semanticPurposeSource`, and `semanticPolicy`.
- Copied blocks in Gutenberg are reconciled in one atomic transaction remapping internal `fieldKey`s, formulas, visibility conditions, and `validationRules` parameters (`field` / `formula` semantic types). Integrations extending `pwforms_validation_rule_definitions` must declare parameter semantic types accurately.
- Rendered pagination buttons expose runtime `data-pwforms-action` and unavailability state (`disabled`, `aria-disabled="true"`, `data-pwforms-action-unavailable`: `no-next-page`, `no-previous-page`, `inactive-page`).
- `pwforms/form` requires unique `embedId` UUID per placement for per-embed overrides (`embed_key` request arg is ignored); legacy embeds without `embedId` and non-overriding template-part or theme-injected embeds still resolve canonical host title and permalink provenance at form defaults. Changing `formId` must atomically clear `overrideLabelPosition`, `labelPosition`, `overrideRedirect`, `redirectUrl`, `overrideActions`, and `actions`. Rendered `<form>` always sets `aria-label` to the effective translated title.

## REST API

All plugin routes live under `pwforms/v1`. Admin routes require capability + WordPress REST auth; public submission routes require the signed `generation_token` emitted on that rendered instance (returning `409 pwforms_render_generation_conflict` on mismatch/stale state before rate checks or writes).

| Route | Access | Request / Behavior |
| --- | --- | --- |
| `GET /forms` | `edit_posts` | Published picker records (`id`, `title`, `translationIds`, `isFallback`); supports `context_post_id` and `selected_form_id`. |
| `GET /forms/{id}` | `edit_post` on `id` | Current form `actions`, `labelPosition`, `redirectUrl`, and `fields` descriptors (`key`, `name`, `label`, `inputType`). |
| `POST /forms/field-descriptors` | `edit_posts` | Assigns server keys to up to `100` unsaved descriptors (`fields[]`). |
| `POST /submissions` | Public | Direct submission (`form_id`, `generation_token`, `values`, optional `attempt_id`, `sensitive_values`, `touched_fields`, `source_id`, `embed_id`, `source_url`). |
| `POST /responses` | Public | Creates multi-page draft (`201`: `{ response_id, token, attempt_id?, page_count, visible_page_indexes }`) or fast-path single-page completion (`complete: true` at `page_index: 0`). |
| `PATCH /responses/{id}` | `X-PWForms-Token` | Saves visible page (`page_index`, `values`, `sensitive_values`, `touched_fields`), truncating forward history/touched state on back-edit. `401` missing, `403` (`pwforms_expired_response` if expired). |
| `DELETE /responses/{id}` | `X-PWForms-Token` | Permanently abandons draft (`204`); may store a 5-min replay receipt (`pwforms_store_abandonment_receipt`). |
| `POST /responses/{id}/complete` | `X-PWForms-Token` | Revalidates full visited route (`409 pwforms_incomplete_response` / `pwforms_invalid_page_route`), checks schema snapshot (`409 pwforms_response_schema_unavailable` / `pwforms_response_schema_mismatch`), spam-checks, publishes, and runs actions. |

Response and safety contracts:

- **Terminal receipt**: Accepted, spam-rejected, and anonymous rate-limited (`>10` published submissions per `_pwforms_client_id` within 1h; `CF-Connecting-IP` > `X-Forwarded-For` > `X-Real-IP` > `REMOTE_ADDR`) terminal completions all return HTTP `200` with `{ success: true, confirmation: { redirect_url }, attempt_id? }` (plus top-level `redirect_url` on `/submissions`), omitting `submission_id` and any rejection marker.
- **Validation & Blocking Errors**: Return HTTP `400` (`pwforms_validation_failed` or `invalid_fields`) with `data.field_errors: { [fieldKey]: string[] }`. Decimal/Currency controls keep formatted display separate from canonical string transport. Failed blocking actions (such as `register_user`, where `Action_Type::is_blocking()` is true) project into this same `400` format without confirmation/redirect while retaining the stored record/audit.
- **Attempt Idempotency**: Optional per-instance UUID v4 `attempt_id` retries identically (`409 pwforms_attempt_payload_conflict` or `pwforms_attempt_inconsistent` on mismatch/Trash).

## WordPress Abilities API

Registered under category `presswow-forms` (`wp_abilities_api_categories_init` / `wp_abilities_api_init`), all `readonly: true`, `destructive: false`, `idempotent: true`, `meta.public: true`, `meta.show_in_rest: true` (`additionalProperties: false`):

| Ability | Required Caps / Permission | Input | Output / Error Codes |
| --- | --- | --- | --- |
| `presswow-forms/list-forms` | `edit_posts`; `read_post` if `context_post_id > 0` | `{ context_post_id?, selected_form_id? }` | `{ forms: [{ id, title, translation_ids, is_fallback }] }`; `404 presswow_forms_context_not_found`. |
| `presswow-forms/get-form-schema` | `edit_posts`; `edit_post` on `form_id` | `{ form_id (>= 1) }` | `{ form_id, title, status, fields: [{ key, block_name, label, input_type, required }] }` (no password defaults); `404 presswow_forms_form_not_found`, `422 presswow_forms_invalid_structure`. |
| `presswow-forms/list-submissions` | `manage_options` | `{ form_id?, status? (any\|publish\|draft\|pending), limit? (1..100) }` | `{ submissions: [{ id, form_id, status, title, submitted_at, page_title, page_url, email_sent }] }` (no tokens/hashes/payloads); `404 presswow_forms_form_not_found`. |

## Validation Rules and Schema

`validationRules` is an ordered array of `{ id, type, parameters, messageMode, message }` (legacy `required`, `minLength`, `maxLength`, `minimumValue`, `maximumValue`, `pattern` block attributes are ignored).

- Max `20` rules per field (mandatory slots reserved first with deterministic IDs; malformed entries become fail-closed sentinels). Custom messages are plain text up to `500` Unicode code points.
- Built-in optional rules: `required`, `minimum_length`, `maximum_length`, `minimum_value`, `maximum_value`, `minimum_date`, `maximum_date`, `minimum_time` (supports overnight bounds when `min > max`), `maximum_time`, `equals_field`, `custom_formula`, `wordpress_username_format`, `wordpress_username_available` (`serverOnly`), `wordpress_email_available` (`serverOnly`).
- Mandatory unremovable format rules: Email, Phone (`>= 5` ASCII digits), URL (`http(s)` ASCII domain or IPv4; rejects `localhost`/IPv6), Integer (optional `-` + ASCII digits, max 15 sig digits), Date (`0001`..`9999`), Time (`24h`/`12h`), Decimal (max 15 sig / 15 frac digits, canonical comparison), and Currency Amount. Non-empty parse failures short-circuit secondary rules; optional empty values skip secondary rules.
- Extending via `pwforms_validation_rule_definitions` (before `init` priority `5`) registers metadata (`type`, `label`, `description`, `supportedFields`, `singleton`, `mandatory`, `parameterSchema`, `compiler`, `defaultMessage`, `editor`); executable checks require compiler support in `Validation_Rule_Compiler` (arbitrary JS callbacks are disallowed; unknown compilers fail closed).

## Hooks, Filters, Draft Retention, and Privacy

| Hook | Type | Arguments / Purpose |
| --- | --- | --- |
| `pwforms_action_types` | Filter | Action handler map keyed by type slug (`init` @ `5`). |
| `pwforms_validation_rule_definitions` | Filter | Validation rule map keyed by rule `type` (`init` @ `5`). |
| `pwforms_action_deadline_seconds` | Filter | Action runner deadline in seconds (default `15.0`, clamped `1.0..60.0`). |
| `pwforms_embed_source_is_public` | Filter | `$is_public, \WP_Post $host` (published passwordless non-public fragments, e.g., popups). |
| `pwforms_form_picker_forms` | Filter | `$forms` picker records. |
| `pwforms_submission_stored` | Action | `$submission_id, $form_id, $payload` (accepted submissions only). |
| `pwforms_submission_success_response` | Filter | `$response, $submission_id, $form_id` for direct `/submissions`. |
| `pwforms_spam_detected` | Action | `$form_id, $values, $context`. |
| `pwforms_submission_observer_failed` | Action | `$submission_id, $category` (`stored_hook_exception` or `spam_hook_exception`). |
| `pwforms_akismet_data` | Filter | `$data, $contact_data, $context`. |
| `pwforms_email_notification` | Filter | `$email, $form_id, $submission_id, $payload` before `wp_mail()`. |
| `pwforms_email_sent` | Action | `$form_id, $submission_id, $email`. |
| `pwforms_action_run` | Action | `$type, $sanitized_config, Action_Result $result, Action_Context $context`. |
| `pwforms_actions_completed` | Action | `$submission_id, $form_id, $submitted_payload, $final_payload, Action_Results $results`. |
| `pwforms_webhook_destination_allowed` | Filter | `$allowed, $normalized_host, $url, $addresses` (may reject, cannot override private-IP block). |
| `pwforms_submission_attempt_diagnostic` | Action | `$diagnostic` on bounded attempt failure/conflict. |
| `pwforms_form_revision_restore_rejected` | Action | `\WP_Error $error, $post_id, $revision_id, $postarr`. |
| `pwforms_draft_retention_ttl` | Filter | New draft TTL in seconds (default `604800` / 7 days, min `1`). |
| `pwforms_draft_retention_legacy_grace` | Filter | One-time legacy grace in seconds (default `604800`, min `0`). |
| `pwforms_draft_retention_batch_size` | Filter | Hourly migration/deletion batch size (default `50`, clamped `1..500`). |
| `pwforms_draft_retention_cleanup_enabled` | Filter | Boolean pause switch for cleanup (expiry enforcement stays active). |
| `pwforms_draft_retention_completed` | Action | Counts-only `$report` (stored in option `pwforms_draft_retention_last_report`). |
| `pwforms_draft_retention_quarantined` | Action | `$response_id, $reason` for uncertain legacy dates. |
| `pwforms_store_abandonment_receipt` | Filter | `$store, $response_id` after permanent deletion (`false` disables replay receipt only). |

WP-Cron events: `pwforms_cleanup_expired_drafts` (hourly) and `pwforms_cleanup_submission_client_ids` (daily). Privacy (`wp_privacy_personal_data_exporters` / `erasers`, key `presswow-forms`, batch size `20`) scans primary posts (`draft`, `pending`, `publish`, `private`, `trash`), matches exact emails recursively in payload projections, exports `post_content`, and replaces matches with `xxxxx@deleted` in both payloads and `post_content` while keeping posts and action audits intact.

## Custom Action Types

Extend abstract class `PressWOW\Forms\Services\Actions\Action_Type` (implementing `type()`, `sanitize()`, `run()`) and attach via `pwforms_action_types` before `init` priority `5`. Optional capability methods on `Action_Type` default to safe no-op/false values:

- Editor configuration (`definition()`): declares `label`, `description`, `icon`, `defaults`, `controls` (`text`, `textarea`, `number`, `toggle`, `select`, `field`, `output_name`, `key_value`), and `outputs` (max 200-char name, 100k scalar / 100 list items). `Action_Resolver` and `Action_Output_Validator` accept any JSON-safe scalar/list strings including strings matching PHP callable names, while rejecting closures, objects, and resources.
- Global settings (`settings_definition()`, `sanitize_settings()`, `settings_configured()`): stores global secrets under `pwforms_settings['actions'][$type]`.
- `Sensitive_Action_Type` interface: explicitly declares Password field references (`sensitive_field_references()`) and runs via `run_sensitive($config, $safe_context, $scoped_sensitive_context)` without leaking Passwords into logs/hooks/meta.
- Blocking failures (`is_blocking()`, `blocking_error()`): halts subsequent actions on failure and emits bounded field/summary validation errors (`400`, no redirect).
- Persistence authorization and cardinality (`authorize_persistence()`, `is_singleton()`): capability/singleton checks at form/embed persistence. Built-in `register_user` (`single-site only`) enforces capability-subset roles, edge-whitespace Password rejection, and `managedBy: register_user` rule reconciliation on unconditional form actions.

## Placeholders and Formula Templates

Placeholder precedence: exact trimmed case-insensitive field key > reserved details (`%Page Title%`, `%Page URL%`, `%Source URL%`, `%Submission Date%`, `%Submission Time%`) > case-folded field label. Call `Action_Context::resolve_placeholders()` or `resolve_template()` so parsing caches, escaping, and limits are shared.

Syntax supports `=expression`, multi-segment `(=expression)`, and plain `%Field%`. Built-in functions (case-insensitive): `max`, `min`, `round` (precision `-12..12`), `floor`, `ceil`, `avg`, `sum`, `abs`, `toLower`, `toUpper`, `length`, `equals`, `if` (lazy), `contains`, `notContains`, `startsWith`, `endsWith`, `isEmpty`, `isNotEmpty`, `isDate`, `isTime`, `isEmail`, `isPhone`, `isUrl`, `isInteger`, `isDecimal`, `compareDates`, `today`, `addDays`, `addWeeks`, `addMonths`, `addYears`, `now`, `addMinutes`, `addHours`. Caps (`tests/fixtures/formulas.json`): `4,096` expression chars, `20,000` template chars, `512` tokens, depth `32`, `50` args/call, `100` segments, `100,000` output chars. Invalid persistence source fails with `formula_invalid_source`.

## Frontend CSS and Theming

Stylesheet handle `pwforms-frontend` adapts its CSS dependencies to WordPress asset mode (`wp-block-buttons`/`wp-block-button` or `wp-block-library`). Labels/legends inherit theme typography, controls receive `:where()` zero-specificity fallbacks, and Core Button markup (`.wp-block-buttons`, `.wp-block-button__link`, `.wp-element-button`) carries zero plugin visual button styles.

Stable classes: `.pwforms-form`, `.pwforms-form__content`, `.pwforms-form__message`, `.pwforms-form__validation-message`, `.pwforms-field`, `.pwforms-field__label`, `.pwforms-field__label--screen-reader`, `.pwforms-field__control`, `.pwforms-field__choices`, `.pwforms-field__choice`, `.pwforms-field__error`, `.pwforms-field__required`, `.pwforms-submit__button` (`.is-busy`), `.pwforms-form__progress`, `.pwforms-form__page-badge`, `.pwforms-form-columns`. Form label position adds `.pwforms-form--label-{left,top,inside}` (`left` collapses below `782px`); Form Columns overrides via `.pwforms-form-columns--label-{left,top,inside}`.

41 custom properties declared on `.pwforms-form, .pwforms-field-editor`:

| Token | Default | Purpose |
| --- | --- | --- |
| `--pwforms-accent` | `var(--wp--preset--color--primary, #2563eb)` | Accent and focus ring base |
| `--pwforms-field-gap` | `1.5rem` | Gap between field rows |
| `--pwforms-label-gap` | `0.4375rem` | Gap between label and control |
| `--pwforms-label-col` | `11rem` | Label column width in `left` mode |
| `--pwforms-label-col-gap` | `1.5rem` | Gap between label and control columns |
| `--pwforms-control-bg` | `#fff` | Control background fallback |
| `--pwforms-control-color` | `#000` | Control text fallback |
| `--pwforms-control-border-color` | `#cbd2d9` | Border color fallback |
| `--pwforms-control-border` | `1px solid var(--pwforms-control-border-color)` | Control border fallback |
| `--pwforms-control-radius` | `6px` | Control and card corner radius |
| `--pwforms-control-padding` | `0.5625rem 0.75rem` | Control padding |
| `--pwforms-control-min-height` | `2.75rem` | Input and select min height |
| `--pwforms-textarea-min-height` | `7rem` | Textarea min height |
| `--pwforms-placeholder-color` | `#6b7280` | Placeholder color |
| `--pwforms-control-focus` | `var(--pwforms-accent)` | Legacy focus color alias |
| `--pwforms-focus-color` | `var(--pwforms-control-focus)` | Focus border and outline color |
| `--pwforms-focus-width` | `2px` | Focus outline width |
| `--pwforms-focus-offset` | `2px` | Focus outline offset |
| `--pwforms-focus-ring` | `0 0 0 3px color-mix(in srgb, var(--pwforms-accent) 28%, transparent)` | Focus ring shadow |
| `--pwforms-select-chevron-color` | `var(--pwforms-control-color)` | Fallback select chevron color |
| `--pwforms-group-gap` | `0.625rem` | Legend-to-choices gap |
| `--pwforms-choice-gap` | `0.625rem` | Choice row and caption gap |
| `--pwforms-group-border` | `1px solid var(--pwforms-control-border-color)` | Fieldset border fallback |
| `--pwforms-group-radius` | `var(--pwforms-control-radius)` | Fieldset radius fallback |
| `--pwforms-group-padding` | `0.875rem 1rem` | Fieldset padding fallback |
| `--pwforms-group-bg` | `transparent` | Fieldset background fallback |
| `--pwforms-choice-control-size` | `1rem` | Native checkbox/radio size |
| `--pwforms-error-color`, `--pwforms-error-bg` | `#d63638`, `#fcf0f1` | Error foreground and surface |
| `--pwforms-required-color` | `var(--pwforms-error-color)` | Required asterisk color |
| `--pwforms-success-color`, `--pwforms-success-bg` | `#008a20`, `#edf7ed` | Success foreground and surface |
| `--pwforms-field-error-gap`, `--pwforms-field-error-size`, `--pwforms-field-error-weight` | `0.375rem`, `0.875rem`, `500` | Per-field error treatment |
| `--pwforms-message-padding`, `--pwforms-message-radius`, `--pwforms-message-gap` | `0.875rem 1.125rem`, `var(--pwforms-control-radius)`, `1.25rem` | Notice card spacing |
| `--pwforms-progress-color`, `--pwforms-progress-size`, `--pwforms-progress-weight` | `#6b7280`, `0.8125rem`, `600` | Multi-page progress caption |

## Optional Multilingual Providers

Forms selects one provider at `plugins_loaded` `PHP_INT_MAX`: PressWOW Multi-Language, then Polylang, then neutral fallback. Linked forms resolve the published translation matching host language, then current provider language, else fall back to the saved ID. Picker queries return `translationIds` (`[]` when integrated or off) and fallback items with `isFallback: true`. Integrated Multi-Language renders one localized form via `pwmlang_get_projected_post_content()` under scoped authorization (`pwmlang_can_read_projected_post_content`); off mode leaves raw content and picker visibility untouched. Polylang copies form settings once at translation creation and allows later divergence; submissions are never translatable.

For notification emails across REST submissions, public form renders capture WordPress's active `get_locale()` in the signed `generation_token` (stored privately on `_pwforms_locale`). `Email_Action` and `Email_Service` compose and send notifications under that captured locale via `switch_to_locale()` (or scoped locale filters plus domain reload when no core language pack is installed) regardless of which multilingual provider set the frontend page locale, so localized textdomains and date formats apply consistently while always restoring the ambient locale afterward.
