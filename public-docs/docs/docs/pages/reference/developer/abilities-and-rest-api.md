---
# docs-prior-knowledge: Familiar with WordPress REST API and WordPress 7.2 Abilities API.
# docs-task: Query forms, schemas, and submissions through Abilities or REST, or integrate with public submission and multi-page response endpoints.
# docs-goal: Call every registered ability and REST endpoint with exact capabilities, headers, request payloads, response structures, and error codes.
# docs-scope: presswow-forms Abilities category and all 3 abilities; all 8 pwforms/v1 REST endpoints; generation_token, X-PWForms-Token, attempt_id idempotency, 400 validation/blocking errors, silent 200 receipts, and wp/v2 CPT endpoints.
# docs-out-of-scope: PHP hooks and custom action classes (link to PHP hooks and extensibility).
title: Abilities API and REST API
order: 10
seo:
  description: Complete WordPress Abilities API and REST API reference for PressWOW Forms, including schemas, authentication, headers, and error codes.
---

PressWOW Forms exposes three read-only entries in the WordPress Abilities API, eight REST API routes under the `pwforms/v1` namespace, and two core WordPress REST post-type endpoints under `wp/v2`. For server-side hooks, custom action handlers, and validation rule extensions, see [PHP hooks and extensibility](./hooks-and-extensibility.md). For plugin constants, post meta definitions, and frontend CSS tokens, see [Constants, identifiers, and CSS tokens](./constants-identifiers-and-styling.md).

## WordPress Abilities API

PressWOW Forms registers the `presswow-forms` ability category (label: “PressWOW Forms”) and three read-only abilities. Every input and output object schema sets `additionalProperties` to `false`, and all three abilities share the following metadata values:

- `meta.annotations.readonly`: `true`
- `meta.annotations.destructive`: `false`
- `meta.annotations.idempotent`: `true`
- `meta.public`: `true`
- `meta.show_in_rest`: `true`

The following table summarizes all three registered abilities.

| Ability | Required capabilities | Purpose |
| --- | --- | --- |
| `presswow-forms/list-forms` | `edit_posts`, plus `read_post` on `context_post_id` when set | Lists published forms available for the current context. |
| `presswow-forms/get-form-schema` | `edit_posts`, plus `edit_post` on `form_id` | Returns normalized field descriptors and required flags for a form. |
| `presswow-forms/list-submissions` | `manage_options` | Returns submission summaries without tokens, IP hashes, or raw payloads. |

### `presswow-forms/list-forms`

Returns published forms available for the current editor or multilingual context, ordered by title ascending (up to 100 forms).

The caller must have `edit_posts`. When `context_post_id` is greater than `0` and references an existing post, the caller must also have `read_post` on that post.

The input schema is an object (default `{}`) with two optional properties:

- `context_post_id` (`integer`, minimum `0`, default `0`): Readable host post ID for language-aware form filtering.
- `selected_form_id` (`integer`, minimum `0`, default `0`): Selected form post ID to retain as a fallback item when the filtered list omits it.

The output schema is an object containing a required `forms` array. Each item contains four properties:

- `id` (`integer`): Form post ID.
- `title` (`string`): Form title, or `(no title)` when blank.
- `translation_ids` (`integer[]`): Linked translation post IDs when PressWOW Multi-Language runs in linked mode, or an empty array.
- `is_fallback` (`boolean`): `true` when the ability includes the item only because it matched `selected_form_id`.

The ability returns the following error code:

- `presswow_forms_context_not_found` (`404`): `context_post_id` is greater than `0` and does not match an existing post.

### `presswow-forms/get-form-schema`

Returns the normalized field descriptors (`key`, `block_name`, `label`, `input_type`, and `required`) for a single form without field default values.

The caller must have `edit_posts`, plus `edit_post` on the requested `form_id`.

The input schema is an object with one required property:

- `form_id` (`integer`, minimum `1`, required): Form post ID.

The output schema is an object with required properties `form_id` (`integer`), `title` (`string`), `status` (`string`), and `fields` (`array`). Each item in `fields` contains five properties:

- `key` (`string`): Stable field key.
- `block_name` (`string`): Registered Gutenberg block name (for example, `pwforms/textfield`).
- `label` (`string`): Field label.
- `input_type` (`string`): Normalized Textfield input type, or `""` for non-Textfield blocks.
- `required` (`boolean`): `true` when the field has a `required` validation rule.

The ability returns the following error codes:

- `presswow_forms_form_not_found` (`404`): `form_id` does not match a `pwforms_form` post.
- `presswow_forms_invalid_structure` (`422`): The saved form blocks fail structural validation or fail to parse.

### `presswow-forms/list-submissions`

Returns recent submission summaries ordered by date descending. The response excludes tokens, IP hashes, and raw field payloads.

The caller must have `manage_options`.

The input schema is an object (default `{}`) with three optional properties:

- `form_id` (`integer`, minimum `0`, default `0`): Filter results to one form post ID.
- `status` (`string`, enum `any`, `publish`, `draft`, default `publish`): Submission post status filter. Passing `any` returns both `publish` and `draft` posts.
- `limit` (`integer`, minimum `1`, maximum `100`, default `20`): Maximum number of records to return.

The output schema is an object containing a required `submissions` array. Each item contains eight properties:

- `id` (`integer`): Submission post ID.
- `form_id` (`integer`): Parent form post ID.
- `status` (`string`): Post status (`publish` or `draft`).
- `title` (`string`): Submission post title.
- `submitted_at` (`string`): MySQL timestamp stored when the submission completed, or `""` for drafts.
- `page_title` (`string`): Canonical title of the host page where the form rendered.
- `page_url` (`string`): Canonical permalink of the host page.
- `email_sent` (`boolean`): `true` when at least one `email` entry in `_pwforms_action_results` succeeded.

The ability returns the following error code:

- `presswow_forms_form_not_found` (`404`): `form_id` is greater than `0` and does not match a `pwforms_form` post.

## REST API overview

All plugin-specific REST routes live under `/wp-json/pwforms/v1/`. Editor routes require WordPress REST authentication (cookie authentication with `X-WP-Nonce` or Application Passwords) and the listed WordPress capability. Public submission routes accept unauthenticated requests validated by a signed `generation_token` or a draft bearer token in the `X-PWForms-Token` header.

The following table lists all eight routes in `pwforms/v1`.

| Method and route | Access | Purpose |
| --- | --- | --- |
| `GET /wp-json/pwforms/v1/forms` | `edit_posts` | Lists published forms for editor pickers. |
| `GET /wp-json/pwforms/v1/forms/{id}` | `edit_post` on `id` | Returns form settings, actions, and field descriptors. |
| `POST /wp-json/pwforms/v1/forms/field-descriptors` | `edit_posts` | Assigns server field keys to up to 100 unsaved descriptors. |
| `POST /wp-json/pwforms/v1/submissions` | Public (`generation_token`) | Submits a single-page form directly. |
| `POST /wp-json/pwforms/v1/responses` | Public (`generation_token`) | Creates a multi-page draft or completes a single-page form. |
| `PATCH /wp-json/pwforms/v1/responses/{id}` | `X-PWForms-Token` header | Validates and saves one page of a draft response. |
| `DELETE /wp-json/pwforms/v1/responses/{id}` | `X-PWForms-Token` header | Permanently deletes an unsubmitted draft response. |
| `POST /wp-json/pwforms/v1/responses/{id}/complete` | `X-PWForms-Token` header | Completes, validates, publishes, and runs actions for a draft. |

## Editor endpoints

Use the editor endpoints to list available forms, inspect saved form settings and field descriptors, or compute canonical field keys for unsaved editor blocks.

### `GET /wp-json/pwforms/v1/forms`

Returns up to 100 published forms sorted by title ascending. Requires an authenticated WordPress user with `edit_posts`.

The endpoint accepts two optional query parameters:

- `context_post_id` (`integer`, minimum `0`): Host post ID for multilingual filtering.
- `selected_form_id` (`integer`, minimum `0`): Form post ID to keep as a fallback entry if the filtered query excludes it.

A `200` response returns a JSON array of picker objects: `[{ "id": 12, "title": "Contact", "translationIds": [], "isFallback": false }]`. Property names use camelCase (`translationIds`, `isFallback`), unlike the snake_case output of `presswow-forms/list-forms`.

Unauthorized requests return `401` or `403`. Unexpected server failures return `500 pwforms_server_error`.

### `GET /wp-json/pwforms/v1/forms/{id}`

Returns the current form settings, resolved actions, and field descriptors for one form. Requires an authenticated WordPress user with `edit_post` on `id` (required integer path parameter).

A `200` response returns a JSON object with `id` (`integer`), `title` (`string`), `actions` (`array`), `labelPosition` (`"left"`, `"top"`, or `"inside"`), `redirectUrl` (`string`), and `fields` (`array` of `{ "key", "name", "label", "inputType" }` objects).

Unauthorized requests (including requests for non-existent post IDs, which fail the `edit_post` permission check first) return `401` or `403`. Existing non-`pwforms_form` post IDs that the caller can edit return `404 pwforms_invalid_form`, and unexpected failures return `500 pwforms_server_error`.

### `POST /wp-json/pwforms/v1/forms/field-descriptors`

Assigns canonical server field keys to a list of unsaved block descriptors without persisting changes. Requires an authenticated WordPress user with `edit_posts`.

The JSON request body requires a `fields` array of up to 100 objects. Each item forbids extra keys (`additionalProperties: false`) and requires four properties:

- `name` (`string`): One of `pwforms/textfield`, `pwforms/textarea`, `pwforms/single-checkbox`, `pwforms/multiple-checkboxes`, `pwforms/radio-buttons`, or `pwforms/dropdown`.
- `label` (`string`): Field label text.
- `inputType` (`string`): One of `""`, `text`, `email`, `tel`, `url`, `number`, `password`, `date`, `time`, `decimal`, or `currency`.
- `fieldKey` (`string`): Existing field key, or `""` to generate one.

A `200` response returns `{ "fields": [{ "key": "email", "name": "pwforms/textfield", "label": "Email", "inputType": "email" }] }`.

The endpoint returns the following error codes:

- `400 pwforms_invalid_field_descriptors`: The `fields` parameter is not an array or exceeds 100 items.
- `400 pwforms_invalid_field_descriptor`: An item contains an invalid block name or input type.
- `400 rest_invalid_param`: The request fails REST schema validation.
- `401` or `403`: The caller is unauthenticated or lacks `edit_posts`.

## Public submission and response endpoints

Single-page forms submit directly through `POST /wp-json/pwforms/v1/submissions` or through `POST /wp-json/pwforms/v1/responses` with `complete: true`. Multi-page forms create a draft with `POST /wp-json/pwforms/v1/responses`, save each visible page with `PATCH /wp-json/pwforms/v1/responses/{id}`, and complete with `POST /wp-json/pwforms/v1/responses/{id}/complete`.

### `POST /wp-json/pwforms/v1/submissions`

Validates, spam-checks, stores, and runs actions for a single-page form submission.

The following table describes the JSON request body parameters.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `form_id` | `integer` | Yes | Published form post ID (minimum `1`). |
| `values` | `object` | Yes | Ordinary field values keyed by field key. The server strips Password keys from this object. |
| `generation_token` | `string` | Yes | Signed token rendered on the form placement. Required at runtime by token verification. |
| `attempt_id` | `string` | No | Client-generated UUID v4 for idempotent retries. |
| `sensitive_values` | `object` | No | Password field values keyed by field key. Never persisted to post meta. |
| `touched_fields` | `string[]` | No | Keys of calculated fields edited manually by the visitor. |
| `source_id` | `integer` | No | Host post ID where the form rendered (minimum `0`). |
| `embed_id` | `string` | No | Embed block UUID v4 for placement-specific overrides. |
| `source_url` | `string` | No | Browser-reported page URL (stored as untrusted metadata). |

The following request submits a single-page contact form. Replace `12`, the `generation_token` value, and `attempt_id` with values from your rendered form instance.

```http
POST /wp-json/pwforms/v1/submissions HTTP/1.1
Host: example.com
Content-Type: application/json

{
  "form_id": 12,
  "generation_token": "<generation-token>",
  "attempt_id": "550e8400-e29b-41d4-a716-446655440000",
  "source_id": 42,
  "source_url": "https://example.com/contact/",
  "values": {
    "name": "Alex Rivera",
    "email": "alex@example.com",
    "message": "Interested in a quote."
  }
}
```

A `200` response returns a confirmation receipt: `{ "success": true, "confirmation": { "redirect_url": "" }, "attempt_id": "..." }`. The server includes `attempt_id` only when the request supplied one.

The endpoint returns the following error status codes and codes:

- `400`: `pwforms_invalid_values`, `pwforms_invalid_sensitive_values`, `pwforms_invalid_attempt_id`, `pwforms_unknown_fields`, `pwforms_validation_failed`.
- `404`: `pwforms_invalid_form` (when a form disappears after token verification).
- `409`: `pwforms_render_generation_conflict` (`data.restart_required: true`, including for missing or unpublished forms during token verification), `pwforms_direct_submission_requires_single_page`, `pwforms_attempt_payload_conflict`, `pwforms_attempt_inconsistent`.
- `500`: `pwforms_submission_persistence_failed`, `pwforms_server_error`.

### `POST /wp-json/pwforms/v1/responses`

Starts a multi-page draft response with a locked schema snapshot and effective settings, or completes a single-page form when `complete` is `true`.

The request body accepts all parameters from `POST /wp-json/pwforms/v1/submissions` (`values` is optional when creating a draft and required when `complete` is `true`), plus two optional parameters:

- `complete` (`boolean`): When `true`, runs the direct single-page submission path.
- `page_index` (`integer`, minimum `0`, default `0`): Must be `0` when `complete` is `true` on a single-page form.

When you omit `complete` or set it to `false`, a `201` response creates the draft and returns its bearer token and initial page list.

```json
{
  "response_id": 108,
  "token": "<response-token>",
  "attempt_id": "550e8400-e29b-41d4-a716-446655440000",
  "page_count": 3,
  "visible_page_indexes": [0, 1, 2]
}
```

If you replay an `attempt_id` that has already completed, this endpoint returns `200` with the stored confirmation receipt instead of `201`. When `complete` is `true` on a single-page form at `page_index: 0`, the endpoint returns `200` with the same confirmation receipt as `POST /wp-json/pwforms/v1/submissions`.

The endpoint returns the following error status codes and codes:

- `400`: `pwforms_invalid_completion` (`complete: true` used on a multi-page form or with a non-zero `page_index`), `pwforms_invalid_values`, `pwforms_invalid_sensitive_values`, `pwforms_invalid_attempt_id`, `pwforms_unknown_fields`, `pwforms_validation_failed`.
- `404`: `pwforms_invalid_form`.
- `409`: `pwforms_render_generation_conflict`, `pwforms_attempt_payload_conflict`, `pwforms_attempt_inconsistent`, `pwforms_response_schema_unavailable`.
- `500`: `pwforms_submission_persistence_failed`, `pwforms_server_error`.

### `PATCH /wp-json/pwforms/v1/responses/{id}`

Validates and saves one visible page of an active draft response, then returns the next visible page markup and updated route state. Send the draft `token` from `POST /wp-json/pwforms/v1/responses` in the `X-PWForms-Token` header, and pass the draft `response_id` as the integer `id` path parameter.

The JSON request body accepts four parameters:

- `page_index` (`integer`, required, minimum `0`): Zero-based page index to save.
- `values` (`object`, required): Field values belonging to `page_index`.
- `sensitive_values` (`object`, optional): Password values for visible fields on the current or prior visited route.
- `touched_fields` (`string[]`, optional): Calculated field keys edited on this page.

Saving a `page_index` already in `page_history` truncates all subsequent pages from `page_history` and `touched_fields`, recalculates dependent calculated fields, and re-evaluates page and field visibility.

A `200` response returns the next visible page and updated route metadata.

```json
{
  "success": true,
  "page_index": 0,
  "next_page_index": 1,
  "next_page_html": "<div class=\"pwforms-page\" ...>...</div>",
  "is_last_page": false,
  "page_count": 3,
  "visible_page_indexes": [0, 1, 2],
  "visible_page_count": 3,
  "page_history": [0]
}
```

On the final visible page, `next_page_index` is `null`, `next_page_html` is `""`, and `is_last_page` is `true`.

The endpoint returns the following error status codes and codes:

- `401`: `pwforms_missing_token`.
- `403`: `pwforms_invalid_token`, `pwforms_expired_response`.
- `404`: `pwforms_response_not_found`.
- `400`: `pwforms_response_not_editable`, `pwforms_invalid_page`, `pwforms_unknown_fields`, `pwforms_invalid_values`, `pwforms_invalid_sensitive_values`, `pwforms_validation_failed`.
- `409`: `pwforms_invalid_page_route`, `pwforms_response_schema_unavailable`, `pwforms_response_schema_mismatch`, `pwforms_response_settings_unavailable` (`data.restart_required: true`).
- `500`: `pwforms_submission_persistence_failed`, `pwforms_server_error`.

### `DELETE /wp-json/pwforms/v1/responses/{id}`

Permanently deletes an unsubmitted draft response. Send the draft `token` in the `X-PWForms-Token` header and pass the draft `response_id` as the integer `id` path parameter.

A `204` response returns an empty body. PressWOW Forms stores a 5-minute replay receipt transient by default so retried `DELETE` requests with the same `id` and `X-PWForms-Token` also return `204`.

The endpoint returns the following error status codes and codes:

- `401`: `pwforms_missing_token`.
- `403`: `pwforms_invalid_token`, `pwforms_expired_response`.
- `409`: `pwforms_response_not_editable` (response is missing or already published).
- `500`: `pwforms_abandonment_failed`, `pwforms_server_error`.

### `POST /wp-json/pwforms/v1/responses/{id}/complete`

Revalidates the full visited route, checks spam and rate limits, publishes the submission, and executes configured actions. Send the draft `token` in the `X-PWForms-Token` header and pass the draft `response_id` as the integer `id` path parameter.

The JSON request body accepts an optional `sensitive_values` object carrying Password field values for visible fields on the visited route.

A `200` response returns a confirmation receipt: `{ "success": true, "confirmation": { "redirect_url": "" }, "attempt_id": "..." }`. When the draft was created with an `attempt_id`, replaying a completed request with the original `X-PWForms-Token` and matching `sensitive_values` returns the stored terminal result. Without an `attempt_id`, the draft bearer token is deleted on publish and retries return `403 pwforms_invalid_token`.

The endpoint returns the following error status codes and codes:

- `401`: `pwforms_missing_token`.
- `403`: `pwforms_invalid_token`, `pwforms_expired_response`.
- `404`: `pwforms_response_not_found`, `pwforms_invalid_form`.
- `400`: `pwforms_response_not_editable`, `pwforms_invalid_sensitive_values`, `pwforms_validation_failed`.
- `409`: `pwforms_incomplete_response` (`page_history` does not match `visible_page_indexes`), `pwforms_response_schema_unavailable`, `pwforms_response_schema_mismatch`, `pwforms_response_settings_unavailable`, `pwforms_attempt_payload_conflict`, `pwforms_attempt_inconsistent`.
- `500`: `pwforms_submission_persistence_failed`, `pwforms_server_error`.

## Submission contracts and error handling

Public endpoints share five runtime contracts that govern authentication, retries, error reporting, and abuse handling.

### Signed generation tokens

Every rendered form emits an HMAC-SHA256 signed `generation_token` bound to the form ID, host `source_id`, `embed_id`, compiled schema digest, effective settings hash, and active WordPress locale. Both `POST /wp-json/pwforms/v1/submissions` and `POST /wp-json/pwforms/v1/responses` verify this token before running rate checks or writing to the database.

If the form or its embed settings changed after the page rendered, or if the token is missing or tampered with, the server returns HTTP `409` with error code `pwforms_render_generation_conflict` and `data.restart_required: true`. Reload the form to obtain a current token.

### Draft bearer tokens and expiry

`POST /wp-json/pwforms/v1/responses` returns a bearer `token` and stores only its hash on the draft post. Clients must send that token in the `X-PWForms-Token` header on `PATCH`, `DELETE`, and `/complete` calls.

The server rejects invalid or expired bearer tokens with three error codes:

- `401 pwforms_missing_token`: The `X-PWForms-Token` header is missing or empty.
- `403 pwforms_invalid_token`: The header value does not match the stored token hash.
- `403 pwforms_expired_response`: The draft exceeded its lifetime (default 7 days) or lacks a valid unexpired timestamp.

### Attempt idempotency

Supplying an optional UUID v4 `attempt_id` on `POST /wp-json/pwforms/v1/submissions` or `POST /wp-json/pwforms/v1/responses` makes retries safe across network timeouts.

The server enforces the following idempotency rules:

- An invalid UUID v4 returns `400 pwforms_invalid_attempt_id`.
- Retrying with the same `attempt_id`, placement (`form_id`, `source_id`, `embed_id`), and normalized payload returns the original draft (`201`) or stored terminal result (`200` or stored `400` error) without duplicating submissions or re-running actions.
- Reusing an `attempt_id` with different values or a different placement returns `409 pwforms_attempt_payload_conflict`.
- Attempting to resume a trashed or inconsistent attempt returns `409 pwforms_attempt_inconsistent`.

### Validation and blocking action errors

Field validation failures return HTTP `400` with code `pwforms_validation_failed` and a `data.field_errors` object mapping each failing field key to an array of plain-text error messages.

The following example shows a `400` validation error response.

```json
{
  "code": "pwforms_validation_failed",
  "message": "Please correct the highlighted fields.",
  "data": {
    "status": 400,
    "field_errors": {
      "email": ["Enter a valid email address."],
      "password": ["The password cannot begin or end with whitespace."]
    }
  }
}
```

Password values sent in `sensitive_values` must be strings of at most 1,024 UTF-8 code points and 4,096 bytes with no ASCII control characters (`0x00` through `0x1F` or `0x7F`); invalid entries return `400 pwforms_invalid_sensitive_values`.

Blocking submission actions (such as `register_user`, or any custom action whose `is_blocking()` returns `true`) halt subsequent actions on failure and return this same `400 pwforms_validation_failed` format without sending a confirmation receipt or redirect URL. The plugin keeps the submission post and recorded action results for auditing.

### Silent confirmation receipts

Accepted submissions, Akismet spam rejections, and anonymous rate-limited submissions all return HTTP `200` with the same confirmation receipt structure.

```json
{
  "success": true,
  "confirmation": {
    "redirect_url": "https://example.com/thank-you/"
  },
  "attempt_id": "550e8400-e29b-41d4-a716-446655440000"
}
```

Always read the post-submission redirect destination from `confirmation.redirect_url` (an empty string when the form sets no redirect). The receipt omits submission IDs and spam or rate-limit indicators so automated callers cannot probe rejection rules.

## Core WordPress REST post-type endpoints

PressWOW Forms exposes its two custom post types through the standard `wp/v2` namespace with strict write guards.

### Forms (`wp/v2/pwforms_form`)

`pwforms_form` is a private, revision-enabled post type served at `/wp-json/wp/v2/pwforms_form` using standard WordPress post capabilities (`edit_post` for updates).

Users with `edit_post` on a form can read and write three registered post meta keys:

- `_pwforms_redirect_url` (`string`, default `""`): Confirmation redirect URL, sanitized with `esc_url_raw`.
- `_pwforms_label_position` (`string`, default `"left"`): Form label layout (`left`, `top`, or `inside`).
- `_pwforms_actions` (`array`, default `[]`): Up to 20 ordered action envelopes (`{ id, type, requirement?, settings }`). PressWOW Forms seeds newly created forms without `_pwforms_actions` with one default Email action; explicitly saving an empty array keeps it empty.

REST writes to `wp/v2/pwforms_form` run structural, formula, choice-option, and action-authorization validators before saving:

- `400 pwforms_invalid_form_structure`: Invalid **Form Page** nesting or root structure.
- `400 formula_invalid_source` or `400 formula_source_too_long`: Invalid or oversized formula or template source.
- `400 pwforms_incomplete_choice_option` or `400 pwforms_duplicate_choice_value`: Empty choice label or empty submitted value (`pwforms_incomplete_choice_option`), or duplicate submitted choice value (`pwforms_duplicate_choice_value`).
- `400 pwforms_action_references_invalid`: Action configuration references a field that does not exist in the form.
- `403 pwforms_action_settings_forbidden`: The caller lacks permission to save one or more action settings (for example, assigning a WordPress role with capabilities the caller does not hold in `register_user`).

### Submissions (`wp/v2/pwforms_submission`)

`pwforms_submission` is a private post type without revisions served at `/wp-json/wp/v2/pwforms_submission` by a read-and-delete-only controller.

The endpoint enforces three access rules:

- Read (`GET`) and delete (`DELETE`) requests require `manage_options`. Callers without `manage_options` receive `401` or `403` with code `rest_cannot_inspect_submissions`.
- Create (`POST`) and update (`PUT`, `PATCH`) requests always fail with HTTP `403` and code `rest_submission_immutable`.
- Direct meta writes fail on all registered submission meta keys.

The `meta` object returned by `GET /wp-json/wp/v2/pwforms_submission` includes only these 12 administrator-readable keys: `_pwforms_form_id`, `_pwforms_source_id`, `_pwforms_embed_key`, `_pwforms_page_url`, `_pwforms_source_url`, `_pwforms_page_title`, `_pwforms_payload`, `_pwforms_labels`, `_pwforms_submitted_at`, `_pwforms_action_results`, `_pwforms_started_at`, and `_pwforms_current_page`. The controller omits server-only meta keys such as bearer token hashes, IP hashes, schema snapshots, and attempt state from REST responses. For detailed descriptions of each meta key, see [Constants, identifiers, and CSS tokens](./constants-identifiers-and-styling.md).
