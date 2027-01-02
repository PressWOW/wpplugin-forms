---
# docs-prior-knowledge: Knows how to open Forms in WordPress Admin and edit forms in Gutenberg.
# docs-task: Look up every global plugin setting, form-level setting, per-embed override, Form Columns setting, and submission retention or privacy rule.
# docs-goal: Know the exact UI label, default value, valid values, and effect of every non-block setting in PressWOW Forms.
# docs-scope: Complete 4-column tables for Forms > Settings (Spam Protection, MailerLite), Form settings modal (General, Confirmation), Override form settings modal, Form Columns styles panel, Submissions list behavior, draft retention, and WordPress Privacy tools.
# docs-out-of-scope: Action-specific settings (link to Submission actions), block attributes (link to Blocks), or PHP filters (link to Developer reference).
# docs-screenshot: ../guides/images/forms-settings-screen.png | WordPress Admin > Forms > Settings (wp-admin/edit.php?post_type=pwforms_form&page=pwforms-settings) | WordPress 7.2 en_US light theme, 1280px, cropped to Forms Settings content area showing Enable Akismet spam protection checked and sample MailerLite Groups and Subscriber fields rows.
title: Plugin and form settings
order: 10
seo:
  description: Reference for PressWOW Forms global settings, form settings, per-embed overrides, Form Columns options, submission retention, and privacy controls.
---

PressWOW Forms organizes its non-block settings across four places: the global **Forms Settings** screen in WordPress Admin, the **Form settings** modal inside the form editor, the per-embed **Form settings** modal opened from **Override form settings** on each embedded **Form** block, and the **Form styles** panel on **Form Columns** blocks.

See [Submission actions](./actions.md) for individual action settings, [Blocks](./blocks/index.md) for block attributes and toolbar controls, and [PHP hooks and extensibility](./developer/hooks-and-extensibility.md) for PHP filters that adjust defaults such as draft retention.

## Plugin settings

In WordPress Admin, select **Forms** > **Settings** to configure site-wide options. The **Forms Settings** screen requires Administrator permissions (`manage_options`). Select **Save Settings** to apply changes.

![Forms Settings screen in WordPress Admin showing Enable Akismet spam protection checked, an empty MailerLite API key field, two configured Groups rows, two Subscriber fields rows, and the Save Settings button.](../guides/images/forms-settings-screen.png)

### Spam Protection

The **Spam Protection** section controls Akismet integration for all forms on the site.

| Setting | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **Enable Akismet spam protection** (`akismet_enabled`) | Off (`false`) | Checkbox (`true` or `false`). If the Akismet plugin is already active when you activate PressWOW Forms, PressWOW Forms turns this setting on once on the next admin load. Requires Akismet to be active with an API key, a logged-out visitor, and at least one submitted field containing a valid email address. | Sends contact fields (email, plus name, phone, company, and message extracted from submitted values and labels) and non-credential request metadata to Akismet on submission. Logged-in WordPress users bypass Akismet. PressWOW Forms rejects flagged submissions silently without saving them or running actions. |

### MailerLite

The **MailerLite** section configures the site-wide MailerLite API connection and defines which groups and subscriber fields appear in the **MailerLite Subscribe** action editor.

| Setting | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **API key** (`apiKey`) | Empty | Password input (`type="password"`). Trimmed and sanitized on save. Leaving the field blank keeps the saved key. When a key is saved, a **Remove the configured value** checkbox appears to clear it. | Authenticates requests sent by **MailerLite Subscribe** actions to `https://connect.mailerlite.com/api/subscribers`. Without a saved key, **MailerLite Subscribe** actions fail at runtime. |
| **Groups** (`groups`) | Empty | Repeater table with **Name** and **Group ID** columns, an **Add Groups** button, and a **Remove** button on each row (removing the only remaining row clears its inputs). Accepts up to 1,000 rows. Rows with an empty **Name** or **Group ID** are dropped on save; if **Group ID** values are duplicated, PressWOW Forms keeps the first row. | Populates the **Group** dropdown in **MailerLite Subscribe** actions so form editors can select only approved groups. |
| **Subscriber fields** (`fields`) | Empty | Repeater table with **Name** and **Field key** columns, an **Add Subscriber fields** button, and a **Remove** button on each row. Accepts up to 1,000 rows. **Field key** values are normalized with WordPress `sanitize_key` (lowercase letters, digits, underscores, and hyphens). The reserved `email` key is ignored, rows with an empty **Name** or **Field key** are dropped on save, and if **Field key** values are duplicated, PressWOW Forms keeps the first row. | Populates the **Subscriber fields** mapping control in **MailerLite Subscribe** actions. |

## Form settings

In the right sidebar of the form editor under the **Form** inspector tab, select **Form settings** to open the **Form settings** modal. The modal has three tabs: **General**, **Actions**, and **Confirmation**.

### General

The **General** tab sets the default field layout for the form.

| Setting | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **Label position** (`_pwforms_label_position`) | **Left** (`left`) | Select **Left** (`left`), **Top** (`top`), or **In field** (`inside`). Any invalid stored value falls back to `left`. | Controls where field labels appear relative to inputs. **Left** renders a two-column grid on viewports `782px` and wider and stacks labels above inputs below `782px`. **Top** places labels above inputs at all widths. **In field** visually hides labels for screen readers and shows placeholder text inside compatible inputs. |

### Actions

The **Actions** tab manages the ordered list of submission actions stored in `_pwforms_actions` (up to 20 actions for each form). When you create a new form, PressWOW Forms adds one **Email** action with **Recipient email** set to the WordPress site administration email (`admin_email`) and **Subject** set to `New submission`. If you delete all actions, the list stays empty on later saves, updates, imports, revisions, and autosaves.

For complete settings tables covering **Email**, **Webhook**, **MailerLite Subscribe**, and **Register User**, see [Submission actions](./actions.md).

### Confirmation

The **Confirmation** tab controls what happens in the visitor’s browser after a successful submission.

| Setting | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **Redirect URL** (`_pwforms_redirect_url`) | Empty | Relative or absolute HTTP(S) URL. Supports WordPress content search suggestions while typing and is sanitized with `esc_url_raw`. | When empty, PressWOW Forms resets the form and shows an inline confirmation message on the current page. When set, PressWOW Forms redirects the visitor to the configured URL after submission succeeds. |

## Per-embed placement overrides

Each **Form** block (`pwforms/form`) placed on a page or post has an **Override form settings** button in the **Form** inspector panel. Selecting it opens the **Form settings** modal with the same **General**, **Actions**, and **Confirmation** tabs, each preceded by an **Override form default** toggle. Placement overrides follow these rules:

- **Inherited state:** While **Override form default** is off for a section, the controls in that section stay disabled and display the base form’s current values.
- **Unique placement identity:** Each embedded **Form** block tracks its own placement independently so per-embed overrides apply only to that placement.
- **Switching forms:** Changing **Selected form** in the **Form** block inspector clears all placement overrides at once (`overrideLabelPosition`, `labelPosition`, `overrideRedirect`, `redirectUrl`, `overrideActions`, and `actions` reset to defaults).

Each override control in the modal maps to a **Form** block attribute:

| Setting | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **General** > **Override form default** (`overrideLabelPosition`) | Off (`false`) | Toggle. Turning it on copies the base form’s current **Label position** into the block’s `labelPosition` attribute. Turning it off reverts the placement to the base form’s setting. | Enables or disables the placement-specific **Label position** override. |
| **General** > **Label position** (`labelPosition`) | Base form’s value (`left` when unset) | **Left** (`left`), **Top** (`top`), or **In field** (`inside`). Editable only when **Override form default** is on. | Replaces the base form’s label position for this placement only, including in the editor preview. |
| **Actions** > **Override form default** (`overrideActions`) | Off (`false`) | Toggle. Turning it on copies the base form’s current actions into the block’s `actions` attribute as a starting point, then replaces them for this placement. Turning it off reverts to the base form’s actions. | Enables or disables the placement-specific action list. |
| **Actions** list (`actions`) | Copy of base form’s actions when enabled | Ordered list of up to 20 submission actions. Editable only when **Override form default** is on. Field references are validated against the base form before saving. | Replaces the base form’s actions for submissions sent from this placement. For each action’s settings, see [Submission actions](./actions.md). |
| **Confirmation** > **Override form default** (`overrideRedirect`) | Off (`false`) | Toggle. Turning it on copies the base form’s current **Redirect URL** into the block’s `redirectUrl` attribute. Turning it off reverts to the base form’s setting. | Enables or disables the placement-specific **Redirect URL** override. |
| **Confirmation** > **Redirect URL** (`redirectUrl`) | Base form’s value (empty when unset) | Relative or absolute HTTP(S) URL. Editable only when **Override form default** is on. | Replaces the base form’s post-submission redirect for this placement only. |

For other **Form** block controls and limits, see [Form block](./blocks/form.md).

## Form Columns layout settings

**Form Columns** (`pwforms/form-columns`) is a block variation on the Core **Columns** block (`core/columns`) that adds a **Form styles** panel under the **Styles** tab in the **Block** settings sidebar. Use it to change label placement for a group of fields without changing the rest of the form.

| Setting | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **Label position** (`pwformsLabelPosition`) | **Inherit from form** (`inherit`) | Radio group: **Inherit from form** (`inherit`), **Left** (`left`), **Top** (`top`), or **In field** (`inside`). Selecting any option also preserves the `pwforms-form-columns` CSS class on the block. | Overrides label placement only for fields inside that **Form Columns** block. **Inherit from form** uses the form’s or embed placement’s label position. **Left** stacks labels above inputs below `782px`. |

## Submissions, draft retention, spam protection, and privacy

PressWOW Forms applies fixed storage, retention, abuse-prevention, and privacy behaviors across all forms.

### Submissions list table

PressWOW Forms stores completed submissions (and in-progress multi-page drafts in `draft` status until completed or expired) under **Forms** > **Submissions** (`pwforms_submission`) as immutable records with these behaviors:

- **Permissions:** Reading or deleting submissions requires the `manage_options` capability. Creating, editing, and publishing submissions manually are disabled.
- **Results column:** The list table inserts a **Results** column after **Title**. It displays a plain-text preview of the submission summary truncated to 600 characters (with a trailing ellipsis `…`), or an em dash when no results are recorded.
- **Editing controls:** PressWOW Forms removes **Bulk Edit** from the bulk actions menu and disables post revisions for submissions.

### Multi-page draft retention

Multi-page forms save in-progress answers as draft submission records until the visitor finishes or the draft expires.

| Behavior | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **Draft expiry** | 7 days | Assigned when a visitor starts a multi-page form. | Expired drafts cannot continue; PressWOW Forms prompts the visitor to start again. |
| **Automatic draft cleanup** | Hourly, 50 drafts per run | Runs automatically in the background. | Permanently deletes expired drafts while leaving active drafts and completed submissions untouched. |

### Built-in abuse protection

The following built-in protections apply to public form submissions without extra configuration.

| Protection | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **Anonymous rate limit** | 10 completed submissions per rolling hour | Applies to logged-out visitors without storing raw IP addresses. Logged-in WordPress users are exempt. | Once an anonymous visitor reaches 10 completed submissions in the rolling hour, PressWOW Forms rejects further submissions silently. |
| **Silent spam and rate-limit rejection** | Always on | Applies whenever Akismet flags a submission as spam or the anonymous rate limit is reached. | Does not store the submission or run actions, deletes any active multi-page draft, and returns the normal confirmation response (including any configured redirect URL) so automated senders cannot detect rejection. |
| **Stale form check** | Always on | Verifies that a submission matches the current form and placement settings. | If you edit a form or its placement overrides after a visitor opens the page, PressWOW Forms asks the visitor to reload the page before submitting. |

For cron hook names, retention filters, and submission token contracts, see [PHP hooks and extensibility](./developer/hooks-and-extensibility.md) and [Abilities API and REST API](./developer/abilities-and-rest-api.md).

### WordPress Privacy integration

PressWOW Forms registers both a personal data exporter and a personal data eraser under **Tools** > **Export Personal Data** and **Tools** > **Erase Personal Data** using the label **PressWOW Forms submissions** (`presswow-forms`).

| Operation | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **Personal data export** | 20 submissions per batch | Scans `draft`, `publish`, `private`, and `trash` submission records for an exact, case-insensitive email address match with boundary checks inside stored field payloads. | Exports each matched submission’s plain-text **Submission report** in the WordPress personal data archive. |
| **Personal data erasure** | 20 submissions per batch | Matches the same `draft`, `publish`, `private`, and `trash` submission records by exact email address. | Replaces the matched email address with `xxxxx@deleted` inside stored submission payloads and the submission summary, and keeps the submission record and action audit entries intact. |
