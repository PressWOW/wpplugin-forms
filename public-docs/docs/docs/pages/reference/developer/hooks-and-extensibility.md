---
# docs-prior-knowledge: Familiar with WordPress PHP hooks, object-oriented PHP 8.5, and WP-Cron.
# docs-task: Extend PressWOW Forms with PHP actions, filters, custom action types, or custom validation rule definitions.
# docs-goal: Implement safe hook callbacks, Action_Type or Sensitive_Action_Type handlers, and validation rule definitions matching plugin contracts.
# docs-scope: All 22 public PHP action and filter hooks with signatures and examples; extending Action_Type and Sensitive_Action_Type; extending pwforms_validation_rule_definitions; WP-Cron hooks; and Privacy exporter/eraser integration.
# docs-out-of-scope: REST endpoint payloads (link to Abilities API and REST API) or CSS custom properties (link to Constants, identifiers, and CSS tokens).
title: PHP hooks and extensibility
order: 20
seo:
  description: Complete PHP hook reference for PressWOW Forms, including filters, actions, custom Action_Type and Sensitive_Action_Type handlers, and validation rules.
---

PressWOW Forms exposes 22 PHP hooks (12 filters and 10 actions), an object-oriented submission action API, a validation rule registry, two WP-Cron events, and WordPress Privacy handlers. For REST endpoints and WordPress Abilities, see [Abilities API and REST API](./abilities-and-rest-api.md). For constants, post types, meta keys, and CSS custom properties, see [Constants, identifiers, and CSS tokens](./constants-identifiers-and-styling.md).

## Registration and editor hooks

Use these hooks to register custom action types, register validation rules, adjust the block editor form picker, authorize non-public embed hosts, or observe rejected revision restores.

The following table lists all registration and editor hooks.

| Hook | Type | Parameters | Return value and behavior |
| --- | --- | --- | --- |
| `pwforms_action_types` | Filter | `array<string, Action_Type> $types` | Returns the action handler map keyed by canonical slug. Fires once on `init` at priority `5`; register callbacks earlier than `init` priority `5`. PressWOW Forms drops invalid entries or mismatched slugs. |
| `pwforms_validation_rule_definitions` | Filter | `array<string, array<string, mixed>> $definitions` | Returns the validation rule definition map keyed by rule `type`. Fires once on `init` at priority `5`; register callbacks earlier than `init` priority `5`. PressWOW Forms drops invalid definitions. |
| `pwforms_form_picker_forms` | Filter | `list<array{id: int, title: string, translationIds: list<int>, isFallback: bool}> $forms` | Returns the list of published forms shown in the **Form** block picker, `GET /wp-json/pwforms/v1/forms`, and the `presswow-forms/list-forms` ability. |
| `pwforms_embed_source_is_public` | Filter | `bool $is_public`, `\WP_Post $host` | Returns `bool`. Allows an integration to authorize a published, non-public post type without a password (such as a dialog or reusable fragment) as a valid embed host for per-embed settings. Non-published or password-protected posts never reach this filter. |
| `pwforms_form_revision_restore_rejected` | Action | `\WP_Error $error`, `int $post_id`, `int $revision_id`, `array $postarr` | Fires when PressWOW Forms rejects a `pwforms_form` revision restore because the revision content failed validation or changed mid-restore. |

The following code authorizes a custom `site_dialog` post type as a public embed host. Replace `site_dialog` with your post type slug.

```php
<?php
add_filter(
	'pwforms_embed_source_is_public',
	static function ( bool $is_public, \WP_Post $host ): bool {
		if ( $is_public ) {
			return true;
		}
		return 'site_dialog' === $host->post_type;
	},
	10,
	2
);
```

## Submission, spam, and response hooks

These hooks run during spam checks, submission storage, and final response generation for both direct submissions and completed multi-page responses.

:::warning
Treat the submission post and its meta as read-only inside `pwforms_submission_stored` and `pwforms_submission_success_response` callbacks. PressWOW Forms verifies the stored submission projection after these hooks run and rejects the completion with a persistence error if a callback mutates the stored record.
:::

The following table lists all submission, spam, and response hooks.

| Hook | Type | Parameters | Return value and behavior |
| --- | --- | --- | --- |
| `pwforms_akismet_data` | Filter | `array<string, mixed> $data`, `array<string, string> $contact_data`, `array<string, string> $context` | Returns the Akismet payload array sent for spam checking. `$contact_data` holds extracted contact values (`email` matched via `is_email()`, `name`/`phone`/`company` matched by label substring, and the first remaining non-empty string as `message`); `$context` holds request metadata such as `ip_address`, `user_agent`, `referrer`, and `permalink`. |
| `pwforms_spam_detected` | Action | `int $form_id`, `array<string, mixed> $values`, `array<string, string> $context` | Fires when Akismet marks a submission as spam. The visitor still receives a silent HTTP `200` confirmation. Exceptions thrown by callbacks are caught and reported to `pwforms_submission_observer_failed`. |
| `pwforms_submission_stored` | Action | `int $submission_id`, `int $form_id`, `array<string, mixed> $payload` | Fires immediately after an accepted submission is stored as `publish` and before submission actions run. Does not fire for spam or rate-limited requests. Exceptions are caught and reported to `pwforms_submission_observer_failed`. |
| `pwforms_submission_observer_failed` | Action | `int $submission_id`, `string $failure_reason` | Fires when a callback on `pwforms_submission_stored` or `pwforms_spam_detected` throws a `Throwable`. `$submission_id` is `0` for spam hooks. `$failure_reason` is `stored_hook_exception` or `spam_hook_exception`. |
| `pwforms_submission_success_response` | Filter | `array<string, mixed> $response`, `int $submission_id`, `int $form_id` | Returns the public JSON response array (`success`, `confirmation.redirect_url`, and optional `attempt_id`) for accepted completions. Returning a non-array triggers a persistence error. |
| `pwforms_submission_attempt_diagnostic` | Action | `array{reason: string, attempt_prefix: string, submission_ids: array<int, int>} $diagnostic` | Fires when a submission attempt hits a bounded idempotency conflict or inconsistent lifecycle state. Contains only sanitized diagnostic metadata and no submitted field values. |

The following code adds a custom reference code to the confirmation response for form ID `42`. Replace `42` and the `reference` key with your own form ID and field name.

```php
<?php
add_filter(
	'pwforms_submission_success_response',
	static function ( array $response, int $submission_id, int $form_id ): array {
		if ( 42 === $form_id ) {
			$response['reference'] = 'REQ-' . $submission_id;
		}
		return $response;
	},
	10,
	3
);
```

## Action pipeline, email, and webhook hooks

Use these hooks to adjust the action execution deadline, inspect action outcomes, customize outgoing notification emails, or restrict outbound webhook destinations.

The following table lists all action pipeline, email, and webhook hooks.

| Hook | Type | Parameters | Return value and behavior |
| --- | --- | --- | --- |
| `pwforms_action_deadline_seconds` | Filter | `float $seconds` (default `15.0`) | Returns the total wall-clock budget in seconds for running all actions on one submission. Clamped to `1.0` through `60.0`; non-numeric or non-finite values fall back to `15.0`. |
| `pwforms_action_run` | Action | `string $type`, `array<string, mixed> $config`, `Action_Result $result`, `Action_Context $context` | Fires after each action executes or is skipped. `$config` is the sanitized flat action configuration; `$context` holds the pre-action field snapshot and remaining deadline. Exceptions are caught and ignored. |
| `pwforms_actions_completed` | Action | `int $submission_id`, `int $form_id`, `array<string, mixed> $payload`, `array<string, mixed> $final_payload`, `Action_Results $results` | Fires after all actions finish and their results and outputs are persisted. `$payload` is the immutable submitted payload; `$final_payload` includes accepted action outputs. |
| `pwforms_email_notification` | Filter | `array{to: array<int, string>, subject: string, body: string, text: string, headers: array<int, string>} $email`, `int $form_id`, `int $submission_id`, `array<string, mixed> $payload` | Returns the filtered email data array before `wp_mail()` runs. PressWOW Forms re-parses `$email['to']` and normalizes `$email['subject']` after filtering; an empty recipient list fails the action. |
| `pwforms_email_sent` | Action | `int $form_id`, `int $submission_id`, `array{to: array<int, string>, subject: string, body: string, text: string, headers: array<int, string>} $email` | Fires after `wp_mail()` returns `true` for a notification email. `$email` reflects the filtered recipients and subject. |
| `pwforms_webhook_destination_allowed` | Filter | `bool $allowed` (default `true`), `string $normalized_host`, `string $url`, `array<int, string> $addresses` | Returns `bool`. Runs only after the destination host passes built-in DNS resolution and public-IP validation. Return `false` to block an otherwise public destination; this filter cannot allow private, loopback, or unresolvable addresses. Exceptions fail closed (`false`). |

The following code restricts outbound webhooks to an explicit allowlist of domains. Replace `hooks.example.com` and `api.example.com` with your approved hosts.

```php
<?php
add_filter(
	'pwforms_webhook_destination_allowed',
	static function ( bool $allowed, string $normalized_host, string $url, array $addresses ): bool {
		if ( ! $allowed ) {
			return false;
		}
		$allowlist = array( 'hooks.example.com', 'api.example.com' );
		return in_array( $normalized_host, $allowlist, true );
	},
	10,
	4
);
```

## Draft retention and abandonment hooks

These hooks control how long multi-page form drafts remain resumable, how many expired drafts each cleanup batch removes, and whether PressWOW Forms stores abandoned draft replay receipts.

The following table lists all draft retention and abandonment hooks.

| Hook | Type | Parameters | Return value and behavior |
| --- | --- | --- | --- |
| `pwforms_draft_retention_ttl` | Filter | `int $ttl_seconds` (default `604800`, 7 days) | Returns the lifetime in seconds for newly created multi-page drafts. Clamped to a minimum of `1` second. |
| `pwforms_draft_retention_batch_size` | Filter | `int $batch_size` (default `50`) | Returns the maximum number of expired drafts deleted in one hourly cleanup run. Clamped to `1` through `500`. |
| `pwforms_draft_retention_cleanup_enabled` | Filter | `bool $enabled` (default `true`) | Returns `bool`. Return `false` to pause scheduled deletion and unschedule the hourly cron event. Draft expiry enforcement on resume and completion stays active even when you pause cleanup. |
| `pwforms_draft_retention_completed` | Action | `array{status: string, deleted: int, retained: int, skipped: int, inventory: array<string, mixed>, finished_at: int} $report` | Fires after a retention run finishes and writes the counts-only report to option `pwforms_draft_retention_last_report`. `$report['status']` is `completed`, `disabled`, or `locked`. |
| `pwforms_store_abandonment_receipt` | Filter | `bool $store` (default `true`), `int $response_id` | Returns `bool`. Controls whether PressWOW Forms writes a 5-minute replay receipt transient after permanent draft deletion through `DELETE /wp-json/pwforms/v1/responses/{id}`. Returning `false` disables only the replay receipt and does not prevent deletion. |

The following code shortens multi-page draft lifetime to 48 hours.

```php
<?php
add_filter(
	'pwforms_draft_retention_ttl',
	static fn(): int => 2 * DAY_IN_SECONDS
);
```

## Custom submission action types

To add a custom submission action, create a subclass of `PressWOW\Forms\Services\Actions\Action_Type` and register an instance on the `pwforms_action_types` filter before `init` priority `5`. `Action_Type_Registry` freezes the final map at `init` priority `5` and validates that each array key matches `/^[a-z0-9][a-z0-9_-]*$/`, maps to an `Action_Type` instance, and equals `$handler->type()`.

### Action_Type contract

Every subclass must implement three abstract methods and can override eight optional methods.

The following table describes every method on `PressWOW\Forms\Services\Actions\Action_Type`.

| Method | Required | Return type | Purpose |
| --- | --- | --- | --- |
| `type()` | Yes | `string` | Returns the canonical lowercase action slug matching the key registered on `pwforms_action_types`. |
| `sanitize( array $config )` | Yes | `array<string, mixed>` | Validates and returns a flat configuration array containing only permitted keys for this action. |
| `run( array $config, Action_Context $context )` | Yes | `Action_Result` | Executes the action against the immutable submission snapshot and returns an `Action_Result`. |
| `definition()` | No | `?array<string, mixed>` | Returns a JSON-safe editor definition so editors can configure this action in **Form settings** > **Actions**, or `null` (default) to hide it from the editor. |
| `settings_definition()` | No | `?array<string, mixed>` | Returns a declarative global settings section rendered under **Forms** > **Settings**, or `null` (default) when no global settings exist. |
| `sanitize_settings( array $settings, array $existing )` | No | `array<string, mixed>` | Sanitizes submitted global settings for `pwforms_settings['actions'][ $type ]`. Defaults to returning `$existing`. |
| `settings_configured()` | No | `bool` | Reports whether required global settings are present so the editor can warn when configuration is incomplete. Defaults to `true`. |
| `is_singleton()` | No | `bool` | Returns `true` to allow at most one instance of this action per form action plan. Defaults to `false`. |
| `is_blocking()` | No | `bool` | Returns `true` to halt remaining actions and block visitor confirmation when the action returns a failed `Action_Result`. Defaults to `false`. |
| `blocking_error( Action_Result $result )` | No | `\WP_Error` | Projects a failed blocking `Action_Result` into a visitor-facing HTTP `400` `WP_Error` (default code `pwforms_validation_failed`). |
| `authorize_persistence( array $config, ?array $previous_config )` | No | `bool` | Checks whether the current user can save the sanitized action configuration when saving a form or embed override. Defaults to `true`. |

### Editor definitions and global settings

`Action_Definition_Validator` validates the array returned by `definition()` and drops definitions that fail schema or UTF-8 JSON safety checks (maximum nesting depth `20`, no objects, closures, or resources).

- Top-level keys allowed in `definition()`: `label` (required non-empty string), `description` (string), `icon` (lowercase Dashicon slug without the `dashicons-` prefix; falls back to `admin-generic`), `defaults` (array), `controls` (ordered list of unique-key control definitions), and `outputs` (map of slot name to output declaration).
- Supported `controls` types: `text`, `textarea`, `number` (`min`, `max`, `step`), `toggle`, `select` (`options`), `field` (`required`, `inputTypes`), `output_name`, and `key_value` (`keyPlaceholders`, `valuePlaceholders`, `formulas`, `reorderable`, `keyOptions`). Text and textarea controls accept boolean flags `placeholders`, `formulas`, and `sensitivePlaceholders`. Any control can declare `visibleWhen` (`key`, `operator` of `=` or `!=`, scalar or `null` `value`).
- Supported `outputs` types: `string` (`maxLength`), `number` (`min`, `max`), `boolean`, `list<string>` (`maxItems`, `itemMaxLength`), `list<number>` (`maxItems`, `itemMin`, `itemMax`), and `list<boolean>` (`maxItems`). Each output slot requires `nameSetting` referencing an `output_name` control. Output names truncate to `200` characters, string outputs cap at `100,000` characters, and list outputs cap at `100` items.
- Top-level keys allowed in `settings_definition()`: `label` (required non-empty string), `description` (string), and `controls` (list of `secret` or `repeater` controls, where `repeater` defines `columns` of `text` entries).

### Runtime context, results, and Field_Bag

During execution, PressWOW Forms passes immutable value objects to your handler and completion hooks.

- `Action_Context`: Exposes `$form_id`, `$submission_id`, `$payload`, `$labels`, `$source_url`, and readonly `Submission_Details $details` (`$source_url`, `$submitted_at`, `$page_title`, `$reported_url`, `$locale`). Call `$context->resolve_placeholders( $template, $url_encode )` for plain `%Field%` templates, `$context->resolve_template( $template )` for formula-capable templates, and `$context->remaining_time()` to respect the submission action deadline.
- `Action_Result`: Create results with `Action_Result::ok( $meta, $outputs )`, `Action_Result::fail( $code, $message, $meta )`, or `Action_Result::skip( $code, $message, $meta )`. `Action_Definition_Validator` validates raw `$outputs` keyed by declared slot names and merges accepted values into `Field_Bag` for downstream actions.
- `Action_Results`: Passed to `pwforms_actions_completed`. Call `$results->all()` for ordered `{ type, label, id, result }` entries, `$results->final_fields()` for the accumulated `Field_Bag`, and `$results->blocking_error()` for the first blocking `WP_Error`, if any.
- `Field_Bag`: Keeps submitted fields and accepted action outputs in display order. Action outputs cannot overwrite submitted field keys or labels.

### Handling Password fields with Sensitive_Action_Type

PressWOW Forms excludes Password values from `Action_Context`, stored submission meta, logs, and hooks. If a custom action must read a Password field, implement `PressWOW\Forms\Services\Actions\Sensitive_Action_Type` in addition to extending `Action_Type`.

- `sensitive_field_references( array $config ): array` returns the list of explicit Password field keys or placeholder references the action needs.
- `run_sensitive( array $config, Action_Context $safe_context, Sensitive_Action_Context $scoped_context ): Action_Result` receives a least-privilege `Sensitive_Action_Context` containing only the granted Password fields. Read values with `$scoped_context->get( $key )`, resolve placeholders with `$scoped_context->resolve_placeholders()`, or resolve safe formulas before inserting Password bytes with `$scoped_context->resolve_opaque_template()`.
- `Action_Runner` automatically calls `$scoped_context->redact_result()` on the returned `Action_Result` before firing `pwforms_action_run` or storing audit metadata, scrubbing any accidental echo of a granted Password value.

### Example custom action type

The following code registers a `crm_lead` action that resolves a template, checks the remaining deadline, and returns an accepted `lead_id` output for downstream actions. Replace `https://crm.example.com/api/leads` with your endpoint URL.

```php
<?php
declare( strict_types=1 );

namespace Example\Forms;

use PressWOW\Forms\Services\Actions\Action_Context;
use PressWOW\Forms\Services\Actions\Action_Result;
use PressWOW\Forms\Services\Actions\Action_Type;

final class CRM_Lead_Action extends Action_Type {

	public function type(): string {
		return 'crm_lead';
	}

	public function definition(): array {
		return array(
			'label'       => __( 'Create CRM Lead', 'example-forms' ),
			'description' => __( 'Send submitted contact details to the CRM.', 'example-forms' ),
			'icon'        => 'businessman',
			'defaults'    => array(
				'emailTemplate' => '%Email%',
				'outputName'    => 'CRM Lead ID',
			),
			'controls'    => array(
				array(
					'key'          => 'emailTemplate',
					'type'         => 'text',
					'label'        => __( 'Email address', 'example-forms' ),
					'placeholders' => true,
				),
				array(
					'key'   => 'outputName',
					'type'  => 'output_name',
					'label' => __( 'Lead ID output name', 'example-forms' ),
				),
			),
			'outputs'     => array(
				'lead_id' => array(
					'nameSetting' => 'outputName',
					'type'        => 'string',
					'maxLength'   => 64,
				),
			),
		);
	}

	public function sanitize( array $config ): array {
		return array(
			'emailTemplate' => sanitize_text_field( (string) ( $config['emailTemplate'] ?? '' ) ),
			'outputName'    => sanitize_text_field( (string) ( $config['outputName'] ?? 'CRM Lead ID' ) ),
		);
	}

	public function run( array $config, Action_Context $context ): Action_Result {
		$email = sanitize_email( $context->resolve_placeholders( $config['emailTemplate'] ) );
		if ( ! is_email( $email ) ) {
			return Action_Result::fail( 'invalid_email', __( 'No valid email address was resolved.', 'example-forms' ) );
		}

		$timeout  = min( 5.0, max( 1.0, $context->remaining_time() ) );
		$response = wp_safe_remote_post(
			'https://crm.example.com/api/leads',
			array(
				'timeout' => $timeout,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( array( 'email' => $email ) ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return Action_Result::fail( 'crm_request_failed', $response->get_error_message() );
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return Action_Result::fail( 'crm_http_error', sprintf( 'HTTP %d', $code ) );
		}

		$body    = json_decode( wp_remote_retrieve_body( $response ), true );
		$lead_id = is_array( $body ) && is_string( $body['id'] ?? null ) ? $body['id'] : '';

		return Action_Result::ok(
			array( 'http_status' => $code ),
			'' !== $lead_id ? array( 'lead_id' => $lead_id ) : array()
		);
	}
}

add_filter(
	'pwforms_action_types',
	static function ( array $types ): array {
		$types['crm_lead'] = new CRM_Lead_Action();
		return $types;
	},
	10
);
```

## Custom validation rule definitions

To add a custom validation rule definition, filter `pwforms_validation_rule_definitions` before `init` priority `5`. `Validation_Rule_Registry` freezes the rule map at `init` priority `5` and drops any definition that omits a required key, includes unknown keys, or fails schema validation.

### Required definition keys

Every entry in `pwforms_validation_rule_definitions` must contain all ten keys listed in the following table, with no extra keys.

| Key | Type | Requirements |
| --- | --- | --- |
| `type` | `string` | Canonical rule slug matching `/^[a-z0-9][a-z0-9_-]*$/` and identical to the array key. |
| `label` | `string` | Non-empty display label shown in the editor **Validation rules** modal. |
| `description` | `string` | Plain-text description shown in the editor. |
| `supportedFields` | `list<string>` | Non-empty list of unique field type slugs (such as `text`, `textarea`, `password`, `email`, `tel`, `url`, `number`, `date`, `time`, `decimal`, `currency`, `single-checkbox`, `multiple-checkboxes`, `radio-buttons`, `dropdown`). |
| `singleton` | `bool` | Whether a field can include this rule at most once. Must be `true` if `mandatory` returns `true` for any supported field type. |
| `mandatory` | `callable(array): bool` | Callback receiving a field descriptor (`inputType`, `type`) and returning `bool`. |
| `parameterSchema` | `array<string, mixed>` | JSON-safe parameter schema validated by `Validation_Parameter_Schema`. |
| `compiler` | `string` | Compiler slug matching `/^[a-z0-9][a-z0-9_-]*$/`. Must name a built-in compiler supported by `Validation_Rule_Compiler`. |
| `defaultMessage` | `callable(): string` | Callback returning the default plain-text error message (sanitized and capped at `500` Unicode code points). |
| `editor` | `array<string, mixed>` | JSON-safe UI metadata (maximum depth `20`), such as `group` (`standard`, `custom`, or `mandatory`) and `parameters`. |

### Parameter schemas and compiler constraints

`Validation_Parameter_Schema` requires every `parameterSchema` to declare `properties`, `required`, and `additionalProperties` set to `false` (plus an optional `discriminator` with `property` and `mapping`). Each property uses one of three types:

- `boolean`: supports `default` and optional `coerce: 'php_boolean'`.
- `integer`: requires `minimum` and `maximum` (within JavaScript safe integer bounds), supports `default` and optional `coerce: 'digit_string'`.
- `string`: supports `default`, `trim`, `scrubInvalidUtf8`, `enum`, `minCodePoints`, `maxCodePoints`, and `format` (`canonical_decimal`, `date`, `key`, or `time`).

When editors duplicate blocks in Gutenberg, PressWOW Forms remaps field references inside `validationRules` using parameter metadata declared in `editor['parameters']`. Mark field-reference parameters with `'type' => 'field'` and formula parameters with `'type' => 'formula'` so copied blocks update their references cleanly.

PressWOW Forms compiles all validation rules on the server into restricted formula predicates in `Validation_Rule_Compiler`. PressWOW Forms does not support arbitrary JavaScript validation callbacks, and any rule referencing an unknown `compiler` slug fails closed to `=false` with a generic validation error message. Reuse an existing compiler slug such as `custom_formula`, `minimum_length`, `maximum_length`, `minimum_value`, `maximum_value`, `minimum_date`, `maximum_date`, `minimum_time`, `maximum_time`, or `equals_field`.

The following code registers a reusable `company_email_formula` rule that uses the `custom_formula` compiler on `email` fields.

```php
<?php
add_filter(
	'pwforms_validation_rule_definitions',
	static function ( array $definitions ): array {
		$definitions['company_email_formula'] = array(
			'type'            => 'company_email_formula',
			'label'           => __( 'Company email check', 'example-forms' ),
			'description'     => __( 'Require an email address matching a restricted Boolean formula.', 'example-forms' ),
			'supportedFields' => array( 'email' ),
			'singleton'       => true,
			'mandatory'       => static fn( array $field ): bool => false,
			'parameterSchema' => array(
				'properties'           => array(
					'formula' => array(
						'type'             => 'string',
						'trim'             => true,
						'scrubInvalidUtf8' => true,
						'minCodePoints'    => 1,
						'maxCodePoints'    => 4096,
					),
				),
				'required'             => array( 'formula' ),
				'additionalProperties' => false,
			),
			'compiler'        => 'custom_formula',
			'defaultMessage'  => static fn(): string => __( 'Enter a work email address.', 'example-forms' ),
			'editor'          => array(
				'group'      => 'standard',
				'parameters' => array(
					array(
						'key'  => 'formula',
						'type' => 'formula',
					),
				),
			),
		);
		return $definitions;
	}
);
```

## WP-Cron events

PressWOW Forms registers two recurring WP-Cron events on plugin activation and repairs missing schedules on `admin_init`. Deactivating the plugin clears both scheduled hooks without deleting stored forms or submissions.

The following table lists both WP-Cron events.

| Event hook | Recurrence | Behavior |
| --- | --- | --- |
| `pwforms_cleanup_expired_drafts` | `hourly` | Permanently deletes expired `pwforms_submission` drafts (and drafts missing a valid `_pwforms_expires_at` timestamp) in batches of `50` by default. Uses a database `GET_LOCK` guard to prevent overlapping runs and stores a counts-only summary in option `pwforms_draft_retention_last_report`. |
| `pwforms_cleanup_submission_client_ids` | `daily` | Deletes `_pwforms_client_id` post meta from submissions whose `post_modified_gmt` is older than the 1-hour anonymous rate-limit window, processing `500` posts per batch. |

## WordPress Privacy integration

PressWOW Forms registers a personal data exporter and eraser under key `presswow-forms` on `wp_privacy_personal_data_exporters` and `wp_privacy_personal_data_erasers`, processing `20` submissions per batch.

- **Scope:** Scans `pwforms_submission` posts in `draft`, `publish`, `private`, and `trash` statuses in ascending ID order.
- **Matching:** Searches `_pwforms_payload` and `_pwforms_final_payload` recursively for case-insensitive exact email address matches bounded by non-email characters.
- **Export:** Emits one item per matching submission under group `presswow-forms-submissions` (`item_id`: `pwforms-submission-{ID}`) containing the plain-text submission summary extracted from `post_content`.
- **Erasure:** Replaces matching email addresses with `xxxxx@deleted` inside `_pwforms_payload`, `_pwforms_final_payload`, and `post_content`. Submission posts and `_pwforms_action_results` audit records stay intact.
