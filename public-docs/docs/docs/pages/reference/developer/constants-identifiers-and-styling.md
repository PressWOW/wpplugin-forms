---
# docs-prior-knowledge: Familiar with wp-config.php, WordPress post types and meta, Script Modules, and CSS custom properties.
# docs-task: Look up plugin constants, PressWOW Console update constants, public post types and meta keys, revision restore helpers, script modules, and CSS tokens.
# docs-goal: Configure optional updates, read public identifiers safely, and theme forms cleanly with all 40 CSS custom properties.
# docs-scope: PWFORMS_* constants, optional PW_CONSOLE_USER and PW_CONSOLE_LICENSE constants, pwforms_form and pwforms_submission post types and REST-readable meta keys, Form_Revision_Restore_Guard, pwforms-frontend script module, stable CSS classes, and all 40 --pwforms-* CSS custom properties.
# docs-out-of-scope: REST endpoint payloads or custom PHP action subclasses.
title: Constants, identifiers, and CSS tokens
order: 30
seo:
  description: Reference for PressWOW Forms PHP constants, PressWOW Console update constants, public post types and meta keys, script module, and 40 CSS custom properties.
---

Use this reference to look up PHP constants, optional PressWOW Console update configuration, public post types and meta keys, programmatic revision restore rules, frontend asset handles, stable CSS classes, and all 40 `--pwforms-*` CSS custom properties in PressWOW Forms. For REST routes and WordPress Abilities API schemas, see [Abilities API and REST API](./abilities-and-rest-api.md). For PHP actions, filters, and custom action classes, see [PHP hooks and extensibility](./hooks-and-extensibility.md).

## Plugin constants

PressWOW Forms defines five PHP constants when WordPress loads `presswow-forms.php`. The following table lists each constant and its value.

| Constant | Value | Purpose |
| --- | --- | --- |
| `PWFORMS_VERSION` | String (for example, `'2.2.0'`) | Installed plugin version used for asset versioning. |
| `PWFORMS_FILE` | Absolute path to `presswow-forms.php` | Main plugin file path. |
| `PWFORMS_PATH` | `plugin_dir_path( PWFORMS_FILE )` | Plugin directory path with a trailing slash. |
| `PWFORMS_URL` | `plugin_dir_url( PWFORMS_FILE )` | Plugin directory URL with a trailing slash. |
| `PWFORMS_BASENAME` | `plugin_basename( PWFORMS_FILE )` | Plugin basename relative to the plugins directory (`presswow-forms/presswow-forms.php`). |

## PressWOW Console update constants

PressWOW Forms declares `Update URI: https://console.presswow.com/plugins/presswow-forms` so WordPress can check PressWOW Console for plugin updates.

> **Note:** `PW_CONSOLE_USER` and `PW_CONSOLE_LICENSE` are optional; define them in `wp-config.php` only if you want automated updates from `https://console.presswow.com`. Without them, PressWOW Forms runs normally and skips authenticated update requests.

The following table lists the two update constants that PressWOW Forms reads at request time without storing them in the database.

| Constant | Type | Purpose |
| --- | --- | --- |
| `PW_CONSOLE_USER` | Non-empty string | Account username for HTTPS Basic authentication against PressWOW Console. |
| `PW_CONSOLE_LICENSE` | Non-empty string | License key for HTTPS Basic authentication against PressWOW Console. |

The following `wp-config.php` snippet enables automated PressWOW Console updates. Replace `example-user` and `example-license-key` with your PressWOW Console credentials.

```php
define( 'PW_CONSOLE_USER', 'example-user' );
define( 'PW_CONSOLE_LICENSE', 'example-license-key' );
```

During update checks and package downloads, PressWOW Forms accepts packages only from `https://console.presswow.com`, blocks HTTP redirects, and verifies the downloaded archive against the cached SHA-256 digest before WordPress installs it.

## Post types, meta keys, and options

PressWOW Forms stores reusable forms and received submissions in two private custom post types and stores global plugin settings in one WordPress option.

### Reusable form post type (`pwforms_form`)

The `pwforms_form` post type stores reusable Gutenberg forms. It is private (`public` is `false`), revision-enabled, and exposed at `/wp-json/wp/v2/pwforms_form`. It supports `title`, `editor`, `revisions`, and `custom-fields`.

When WordPress saves a new `pwforms_form` post that has no `_pwforms_actions` metadata yet, PressWOW Forms seeds one default Email action addressed to the site `admin_email` option. PressWOW Forms skips seeding on imports, revisions, autosaves, and updates, and an explicitly empty action list stays empty.

Users with the `edit_post` capability on a form can read and update the three registered meta keys in the following table.

| Meta key | Type | Default | Values and behavior |
| --- | --- | --- | --- |
| `_pwforms_redirect_url` | `string` | `""` | Sanitized with `esc_url_raw()`. Optional URL that visitors go to after submitting the form. |
| `_pwforms_label_position` | `string` | `'left'` | Accepts `'left'`, `'top'`, or `'inside'`. Any other value falls back to `'left'`. |
| `_pwforms_actions` | `array` | `[]` | Ordered list of up to 20 action objects. Each object requires `id` (`string`), `type` (`string`), and `settings` (`object`), and accepts an optional `requirement` (`string`, default `""`). |

### Submission post type (`pwforms_submission`)

The `pwforms_submission` post type stores completed submissions and active multi-page drafts. It is private (`public` is `false`), does not support revisions, and is exposed at `/wp-json/wp/v2/pwforms_submission`.

Reading or deleting `pwforms_submission` records requires the `manage_options` capability. Create and update requests to `/wp-json/wp/v2/pwforms_submission` fail with HTTP `403` (`rest_submission_immutable`), and PressWOW Forms denies direct post meta writes through the REST API.

The following table lists the 12 REST-readable `_pwforms_*` meta keys registered on `pwforms_submission`.

| Meta key | Type | Default | Contents |
| --- | --- | --- | --- |
| `_pwforms_form_id` | `integer` | `0` | Post ID of the `pwforms_form` post that was submitted. |
| `_pwforms_source_id` | `integer` | `0` | Post ID of the host post or page that embedded the form. |
| `_pwforms_embed_key` | `string` | `""` | Embed UUID from the host `pwforms/form` block, when present. |
| `_pwforms_page_url` | `string` | `""` | Canonical permalink of the host post. Empty when the host has no public URL. |
| `_pwforms_source_url` | `string` | `""` | Browser-reported URL at submission time. Treat this value as untrusted input. |
| `_pwforms_page_title` | `string` | `""` | Title of the host page where the form rendered. |
| `_pwforms_payload` | `object` | `{}` | Sanitized field values keyed by field key. |
| `_pwforms_labels` | `object` | `{}` | Field labels keyed by field key. |
| `_pwforms_submitted_at` | `string` | `""` | Timestamp recorded when the submission completed. |
| `_pwforms_action_results` | `array` | `[]` | Recorded execution results for each submission action. |
| `_pwforms_started_at` | `string` | `""` | Timestamp recorded when a multi-page response draft started. |
| `_pwforms_current_page` | `integer` | `0` | Zero-based index of the active page on a multi-page response. |

PressWOW Forms stores additional server-only metadata on `pwforms_submission` posts (such as draft access tokens, IP hashes, schema snapshots, and lifecycle state) with `show_in_rest` set to `false`. Those keys are internal and are not part of the public REST or writable API.

### Plugin settings option (`pwforms_settings`)

PressWOW Forms stores global plugin settings in the `pwforms_settings` WordPress option with `show_in_rest` set to `false`. The option stores `akismet_enabled` (`boolean`, default `false`) and global settings namespaces for each action under `actions`.

Configure global settings under **Forms** > **Settings** in WordPress Admin, or declare global settings for a custom action through `Action_Type::settings_definition()` instead of writing raw values to `pwforms_settings`.

## Programmatic form authoring and revision restore

When external code or REST clients write `pwforms_form` content or restore form revisions, PressWOW Forms enforces document structure rules so the frontend route model stays valid.

### Document structure and synced pattern rules

PressWOW Forms validates `pwforms_form` block markup on REST saves and autosaves and rejects invalid trees with HTTP `400` (`pwforms_invalid_form_structure`):

- **Root `pwforms/page` placement:** Any explicit `pwforms/page` block must be at the document root. Nesting `pwforms/page` inside another block fails validation.
- **Paged form containment:** When a form contains at least one root `pwforms/page` block, every form field block, `pwforms/buttons` container, and `pwforms/button` block must be inside a root `pwforms/page`.
- **Synced `core/block` constraints:** Every `core/block` reference must point to a published `wp_block` post that has no password, no `content` or `overrides` attributes, and no circular reference chain.
- **Synced pattern expansion limits:** Pattern resolution stops with an error if nesting reaches 100 levels, reference visits exceed 2,000, resolved blocks exceed 2,000, or combined content exceeds 524,288 bytes (512 KiB).

### Safe form revision restore

WordPress does not provide a pre-restore validation filter inside `wp_restore_post_revision()`. If your PHP code restores a `pwforms_form` revision programmatically, call `PressWOW\Forms\Services\Form_Revision_Restore_Guard::restore_revision()` instead of `wp_restore_post_revision()`.

`restore_revision()` opens a request-scoped validation boundary around the restore, blocks invalid revision content before WordPress writes it to the live form, and fires the `pwforms_form_revision_restore_rejected` action if validation fails.

The following example restores a form revision safely. Replace `$revision_id` with the ID of the revision you want to restore.

```php
use PressWOW\Forms\Services\Form_Revision_Restore_Guard;

$guard  = new Form_Revision_Restore_Guard();
$result = $guard->restore_revision( $revision_id );

if ( is_wp_error( $result ) || ! $result ) {
	// Handle a missing revision, failed update, or blocked invalid structure.
}
```

`restore_revision()` accepts a revision ID (`int`) or `WP_Post` object and an optional array of field names (`string[]|null`). It returns the restored post ID (`int`) on success, `false` if WordPress fails to update the post or the guard blocks invalid revision content, `null` if the parent post does not exist or does not support revisions, or a `WP_Error` object (`pwforms_invalid_revision`) if the revision does not exist. To check whether a revision is valid without restoring it, call `$guard->validate_revision( $revision_id, $require_capability )` (with optional `bool $require_capability = false`), which returns `null` when valid (or when the ID is not a `pwforms_form` revision) or a `WP_Error` object when invalid.

## Frontend Script Module and stylesheets

PressWOW Forms registers its frontend behavior as a WordPress Script Module and keeps its CSS specificity low so themes control visual styling.

### Frontend Script Module (`pwforms-frontend`)

WordPress registers and enqueues the frontend script with `wp_register_script_module()` and `wp_enqueue_script_module()` under the module ID `pwforms-frontend` (`build/frontend/index.js`). The module has zero `@wordpress/*` runtime dependencies.

PressWOW Forms passes runtime configuration and translated strings to the module through the `script_module_data_pwforms-frontend` filter. The following table lists the top-level keys provided in that data array.

| Key | Type | Value |
| --- | --- | --- |
| `restUrl` | `string` | Base URL for `pwforms/v1/` endpoints (`rest_url( 'pwforms/v1/' )`). |
| `nonce` | `string` | WordPress REST nonce (`wp_create_nonce( 'wp_rest' )`). |
| `tokenHeader` | `string` | HTTP header name for multi-page response tokens (`X-PWForms-Token`). |
| `i18n` | `array` | Frontend strings keyed by `stepOf`, `submitSuccess`, `validationSummary`, `submitError`, `confirmReset`, `abandonDraftError`, and `invalidRule`. |

The following filter callback overrides the default submission success message on the frontend. Replace `'We received your message.'` with your own message text and `'my-theme'` with your theme or plugin text domain.

```php
add_filter(
	'script_module_data_pwforms-frontend',
	static function ( array $data ): array {
		$data['i18n']['submitSuccess'] = __( 'We received your message.', 'my-theme' );
		return $data;
	},
	20
);
```

### Stylesheets, RTL support, and specificity

PressWOW Forms registers two stylesheets and marks both for automatic right-to-left (RTL) replacement with `wp_style_add_data( $handle, 'rtl', 'replace' )`:

- **`pwforms-frontend`** (`build/frontend/style-index.css`, RTL `build/frontend/style-index-rtl.css`): Frontend form styles. Its stylesheet dependencies adapt to the active WordPress asset mode: `wp-block-buttons` and `wp-block-button` when both handles are registered, or `wp-block-library` otherwise.
- **`pwforms-editor`** (`build/editor/index.css`, RTL `build/editor/index-rtl.css`): Gutenberg editor canvas styles, depending on `wp-edit-blocks` and `wp-theme`.

PressWOW Forms wraps baseline visual rules for `<input>`, `<textarea>`, `<select>`, and choice-group `<fieldset>` controls in `:where()` selectors. Because `:where()` has zero CSS specificity, any single-class theme rule overrides plugin control defaults without `!important`.

Form buttons render WordPress Core button markup (`.wp-block-buttons`, `.wp-block-button__link`, `.wp-element-button`) and have no plugin-defined colors, fonts, padding, or borders. Buttons inherit their appearance directly from WordPress and the active theme. For practical theming examples, see [Style forms in your theme](../../guides/style-forms-in-your-theme.md).

## Stable CSS classes

Use the classes in the following table when writing theme CSS for PressWOW Forms.

| Class | Element and purpose |
| --- | --- |
| `.pwforms-form` | Root `<form>` element and token scope on the frontend. |
| `.pwforms-form--label-left`, `.pwforms-form--label-top`, `.pwforms-form--label-inside` | Form-level label position modifiers on `.pwforms-form`. At viewport widths under `782px`, `.pwforms-form--label-left` stacks labels above controls. |
| `.pwforms-form-columns` | **Form Columns** container (`core/columns` variation). |
| `.pwforms-form-columns--label-left`, `.pwforms-form-columns--label-top`, `.pwforms-form-columns--label-inside` | Section-level label position overrides on `.pwforms-form-columns`. |
| `.pwforms-form__content` | Inner grid container inside `.pwforms-form`. |
| `.pwforms-page` | Individual **Form Page** wrapper (`role="group"`). |
| `.pwforms-page__content` | Inner grid container inside `.pwforms-page`. |
| `.pwforms-form__progress` | Multi-page step indicator caption (for example, `Step 1 of 3`). |
| `.pwforms-form__page-badge` | Page badge shown in editor previews. |
| `.pwforms-form__message` | Form-level notice card. Receives `.is-success` or `.is-error`. |
| `.pwforms-form__validation-message` | Form-level validation summary card. Receives `.is-error` when errors are present. |
| `.pwforms-field` | Wrapper around a single form field. Also receives block-specific modifiers such as `.pwforms-field--single-checkbox`, `.pwforms-field--multiple-checkboxes`, and `.pwforms-field--radio-buttons`. |
| `.pwforms-field__label` | Visible `<label>`, `<span>`, or `<legend>` for a field. |
| `.pwforms-field__label--screen-reader` | Visually hidden label applied when the label position is `inside`. |
| `.pwforms-field__control` | `<input>`, `<textarea>`, or `<select>` control. Receives `aria-invalid="true"` when invalid. |
| `.pwforms-field__currency-control` | Flex wrapper grouping a currency input and its symbol. |
| `.pwforms-field__currency-symbol` | Currency symbol element adjacent to a currency input. |
| `.pwforms-field__choices` | Grid container for checkbox or radio choices inside a `<fieldset>`. |
| `.pwforms-field__choice` | Individual checkbox or radio choice `<label>`. |
| `.pwforms-field__error` | Field error container below a field control. |
| `.pwforms-field__errors` | List element rendered inside `.pwforms-field__error` when multiple messages apply. |
| `.pwforms-field__required` | Required field asterisk (`*`) inside a field label. |
| `.pwforms-submit__button` | Action `<button>` element alongside `.wp-block-button__link` and `.wp-element-button`. Receives `.is-busy` while a request is running and `:disabled` when unavailable. |

## CSS custom properties

PressWOW Forms defines 40 `--pwforms-*` CSS custom properties on `.pwforms-form` (frontend) and `.pwforms-field-editor` (Gutenberg editor canvas). Override tokens on `.pwforms-form` in your theme stylesheet to style frontend forms, or apply your overrides to both `.pwforms-form` and `.pwforms-field-editor` so the Gutenberg canvas matches the frontend.

The following table lists all 40 CSS custom properties and their default values.

| Token | Default | Purpose |
| --- | --- | --- |
| `--pwforms-accent` | `var(--wp--preset--color--primary, #2563eb)` | Base accent color for focus rings and native checkbox or radio `accent-color`. |
| `--pwforms-field-gap` | `1.5rem` | Vertical gap between field rows and form sections. |
| `--pwforms-label-gap` | `0.4375rem` | Gap between a label and its control in `top` mode, and below legends and progress captions. |
| `--pwforms-label-col` | `11rem` | Width of the label column in `left` mode. |
| `--pwforms-label-col-gap` | `1.5rem` | Horizontal gap between the label column and control column in `left` mode. |
| `--pwforms-control-bg` | `#fff` | Fallback background color for inputs, textareas, and selects. |
| `--pwforms-control-color` | `#000` | Fallback text color for inputs, textareas, and selects. |
| `--pwforms-control-border-color` | `#cbd2d9` | Base border color for controls and choice-group fieldsets. |
| `--pwforms-control-border` | `1px solid var(--pwforms-control-border-color)` | Fallback border shorthand for inputs, textareas, and selects. |
| `--pwforms-control-radius` | `6px` | Corner radius for controls, choice-group fieldsets, and notice cards. |
| `--pwforms-control-padding` | `0.5625rem 0.75rem` | Padding inside inputs, textareas, and selects. |
| `--pwforms-control-min-height` | `2.75rem` | Minimum height of single-line inputs and selects. |
| `--pwforms-textarea-min-height` | `7rem` | Minimum height of `<textarea>` controls. |
| `--pwforms-placeholder-color` | `#6b7280` | Text color of input and textarea placeholders. |
| `--pwforms-focus-color` | `var(--pwforms-accent)` | Border and outline color when a control receives focus. |
| `--pwforms-focus-width` | `2px` | Outline width for keyboard focus on checkboxes and radios. |
| `--pwforms-focus-offset` | `2px` | Outline offset for focused controls. |
| `--pwforms-focus-ring` | `0 0 0 3px color-mix(in srgb, var(--pwforms-accent) 28%, transparent)` | Soft focus halo `box-shadow` on inputs, textareas, and selects. |
| `--pwforms-select-chevron-color` | `var(--pwforms-control-color)` | Fallback chevron color token for `<select>` styling. |
| `--pwforms-group-gap` | `0.625rem` | Row gap inside checkbox and radio `<fieldset>` containers. |
| `--pwforms-choice-gap` | `0.625rem` | Row gap between individual choices and inline gap between a checkbox or radio and its text. |
| `--pwforms-group-border` | `1px solid var(--pwforms-control-border-color)` | Fallback border for checkbox and radio `<fieldset>` containers. |
| `--pwforms-group-radius` | `var(--pwforms-control-radius)` | Fallback corner radius for checkbox and radio `<fieldset>` containers. |
| `--pwforms-group-padding` | `0.875rem 1rem` | Fallback padding for checkbox and radio `<fieldset>` containers. |
| `--pwforms-group-bg` | `transparent` | Fallback background for checkbox and radio `<fieldset>` containers. |
| `--pwforms-choice-control-size` | `1rem` | Width and height of native checkbox and radio controls. |
| `--pwforms-error-color` | `#d63638` | Foreground and border color for invalid controls, field errors, and error cards. |
| `--pwforms-error-bg` | `#fcf0f1` | Background color for error notice cards. |
| `--pwforms-required-color` | `var(--pwforms-error-color)` | Color of the required-field asterisk (`.pwforms-field__required`). |
| `--pwforms-success-color` | `#008a20` | Foreground and border color for success notice cards. |
| `--pwforms-success-bg` | `#edf7ed` | Background color for success notice cards. |
| `--pwforms-field-error-gap` | `0.375rem` | Top margin above field error text. |
| `--pwforms-field-error-size` | `0.875rem` | Font size of field error text. |
| `--pwforms-field-error-weight` | `500` | Font weight of field error text. |
| `--pwforms-message-padding` | `0.875rem 1.125rem` | Padding inside form-level success and error notice cards. |
| `--pwforms-message-radius` | `var(--pwforms-control-radius)` | Corner radius of form-level notice cards. |
| `--pwforms-message-gap` | `1.25rem` | Bottom margin below form-level notice cards. |
| `--pwforms-progress-color` | `#6b7280` | Text color of the multi-page step indicator and page badge. |
| `--pwforms-progress-size` | `0.8125rem` | Font size of the multi-page step indicator and page badge. |
| `--pwforms-progress-weight` | `600` | Font weight of the multi-page step indicator and page badge. |
