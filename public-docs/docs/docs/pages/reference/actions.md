---
# docs-prior-knowledge: Understands where Form settings > Actions lives.
# docs-task: Look up every setting, default, constraint, and runtime behavior for all built-in submission actions.
# docs-goal: Configure Email, Webhook, MailerLite Subscribe, and Register User actions accurately, including requirements, outputs, blocking failures, and security rules.
# docs-scope: Action pipeline rules (max 20 actions, order, 15s deadline, Requirement condition, outputs, blocking failures, sensitive Password opt-in) and complete 4-column settings tables for Email, Webhook, MailerLite Subscribe, and Register User.
# docs-out-of-scope: Walkthrough tutorial (link to Configure submission actions) or custom PHP Action_Type handlers (link to PHP hooks and extensibility).
title: Submission actions
order: 20
seo:
  description: Complete settings and runtime reference for PressWOW Forms Email, Webhook, MailerLite Subscribe, and Register User submission actions.
---

Submission actions run after a visitor submits a valid form. Configure them in **Form settings** > **Actions**, or replace them for one placement in **Override form settings** > **Actions** by turning on **Override form default**.

For a step-by-step walkthrough, see [Configure submission actions](../guides/configure-submission-actions.md). To build custom action types in PHP, see [PHP hooks and extensibility](./developer/hooks-and-extensibility.md).

## Action pipeline

PressWOW Forms evaluates and runs submission actions under fixed execution, timing, and security rules.

- **Default action:** Creating a new form adds one **Email** action with **Recipient email** set to the WordPress administration email address and **Subject** set to `New submission`. If you delete all actions, the list stays empty on later saves, updates, imports, revisions, and autosaves.
- **Action limit:** Each form or embed override supports up to 20 actions. When 20 actions exist, **Add action** is disabled.
- **Execution order:** Actions run in the order shown in **Form settings** > **Actions**, grouped into three priority tiers while respecting output dependencies: blocking actions (**Register User**) run first, non-blocking sensitive actions (**Email**, **Webhook**) and any prerequisites of blocking or sensitive actions run next, and other non-blocking actions (**MailerLite Subscribe**) run last. Any action that produces an output runs before later actions that reference that output.
- **Execution deadline:** All actions in one submission share a 15-second total deadline by default. If the deadline expires before an action starts, PressWOW Forms skips that action. If a blocking action is skipped because the deadline expired, the submission fails with an error instead of confirming. Developers can adjust the deadline between 1 and 60 seconds; see [PHP hooks and extensibility](./developer/hooks-and-extensibility.md).
- **Unavailable custom actions:** If a form references an action type from a deactivated or removed plugin, the editor displays **Action type unavailable** with its saved JSON settings and skips it at runtime.

### Requirement condition

Every action card starts with a **Requirement** field. Leave it empty to run the action on every accepted submission.

Enter a formula condition starting with `=` (up to 4,096 characters) to run the action only when the condition evaluates to `true`. **Requirement** accepts form fields and outputs from earlier actions, but it does not accept submission detail variables such as `%Page Title%`. For formula syntax and functions, see [Formulas, validation, and visibility](./formulas-and-validation.md).

If the condition evaluates to `false`, PressWOW Forms skips the action. If the condition cannot be evaluated at runtime, PressWOW Forms skips the action and, for a blocking action, blocks the submission.

### Chaining action outputs

Actions can expose typed output values to later actions in the list. For example, **Register User** exposes **User ID** (an integer of `1` or greater).

- Configure the output name in the producing action (up to 200 characters). Leave the output name empty to disable that output.
- Later actions can use the output in **Requirement**, placeholders (such as `%User ID%`), formulas, and compatible field pickers.
- An action output never overwrites a submitted form field that uses the same key or label.

### Blocking and non-blocking failures

Built-in actions handle runtime errors in two ways depending on whether the action is blocking.

- **Non-blocking actions (**Email**, **Webhook**, **MailerLite Subscribe**):** If an action fails or is skipped, remaining actions continue, the visitor sees the normal confirmation or redirect, and the error is recorded under **Forms** > **Submissions**.
- **Blocking actions (**Register User**):** If the action fails, subsequent actions stop immediately. The visitor sees an inline field error or a form-level error instead of the confirmation or redirect, although the submission record and action audit remain stored.

Before running actions, PressWOW Forms validates saved field references against the current form fields. Optional field pickers pointing to deleted or incompatible fields are cleared automatically. Broken references skip non-blocking, non-sensitive actions, and block the submission before any action runs when they affect a blocking or sensitive action.

### Sensitive Password handling

Values entered in **Textfield** blocks with **Input type** set to **Password** are never stored in submissions, never included in automatic email field tables or JSON webhook payloads, and never passed to actions by default.

Only three explicitly opted-in controls can receive Password values:

- **Email** > **Additional content** (labeled **Sensitive** in the editor) when you insert a Password placeholder.
- **Webhook** > **Raw body** (labeled **Sensitive** when **Body** is **Raw body**) when you insert a Password placeholder.
- **Register User** > **Password field** when mapped to a Password field.

Password values support up to 1,024 characters (4,096 bytes) without ASCII control characters and are cleared from memory when the request finishes.

## Email

The **Email** action sends one HTML notification email through WordPress (`wp_mail()`) using the active WordPress locale captured when the form rendered, then restores the previous locale. You can add multiple **Email** actions to one form. **Email** is non-blocking.

Every notification automatically includes a **Details** section with submission metadata and a **Fields** section listing submitted non-password fields and earlier action outputs in order. For placeholder and formula syntax, see [Formulas, validation, and visibility](./formulas-and-validation.md).

The following table lists every setting for the **Email** action.

| Setting | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **Recipient email** | Site administration email on a new form’s seeded action; empty on added actions | Comma-separated email addresses. Supports placeholders and formulas. Duplicates are deduplicated case-insensitively; invalid entries and control characters are ignored. | Sets the email `To` recipients. Fails without sending if no valid recipient resolves. |
| **Subject** | `New submission` on a new form’s seeded action; empty on added actions | Plain text. Supports placeholders and formulas. Line breaks and header-injection characters are stripped. | Sets the email `Subject` header. Falls back to `New submission: <Form Title>` when empty. |
| **From name** | Empty | Plain text. Supports placeholders (no formulas). Line breaks and header-injection characters are stripped. | Sets the display name in the `From` header paired with the WordPress administration email address. Falls back to the site title when empty. |
| **Reply-to field** | Empty (`None`) | Optional dropdown of form fields with **Input type** set to **Email**. | Adds a `Reply-To` header with the submitted email address when valid. |
| **Additional content** | Empty | Multi-line plain text up to 20,000 characters. Supports placeholders, including **Sensitive** Password placeholders (no formulas). HTML is escaped and line breaks convert to `<br>`. | Appends a paragraph after the automatic details and field list. Password values are sent only when explicitly inserted here. |

## Webhook

The **Webhook** action sends an HTTP request to an external endpoint. You can add multiple **Webhook** actions to one form. **Webhook** is non-blocking.

The following table lists every setting for the **Webhook** action.

| Setting | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **Method** | `GET` | Select `GET`, `POST`, `PUT`, `PATCH`, or `DELETE`. | Sets the HTTP request method. When set to `GET`, **Body** settings are ignored and no request body is sent. |
| **URL** | Empty | Valid `http://` or `https://` URL. Supports placeholders and formulas only in the path, query string, or fragment. Embedded credentials (`user:pass@`) are rejected. | Sets the request destination. Fails if the resolved URL is invalid or violates destination security rules. |
| **Headers** | Empty | Reorderable key-value rows (up to 100 rows). Header names accept static text; header values support placeholders and formulas. Control characters and line breaks are rejected. | Adds custom HTTP headers to the request. Adds `Content-Type: application/json` automatically for **JSON fields** when no `Content-Type` header is set. |
| **Body** | **None** | Select **None**, **JSON fields**, or **Raw body**. Ignored when **Method** is `GET`. | Chooses the payload format. **JSON fields** encodes submitted non-password fields and earlier action outputs as a JSON object; **Raw body** reveals the **Raw body** field. |
| **Raw body** | Empty | Shown only when **Body** is **Raw body**. Multi-line text up to 20,000 characters. Supports placeholders, formulas, and **Sensitive** Password placeholders. | Sends the resolved text directly as the HTTP request body. Password values are sent only when explicitly inserted here. |

### Webhook security and runtime limits

PressWOW Forms enforces the following limits on every **Webhook** request:

- **Public destinations only:** Hostnames resolve through DNS (`A` and `AAAA` records) before sending. Requests to `localhost`, `.localhost`, private networks, loopback, link-local, carrier-grade NAT, documentation, multicast, or other reserved IPv4 and IPv6 ranges are blocked.
- **No dynamic host authority:** Placeholders and formulas cannot appear in the URL scheme, hostname, or port. They are permitted only in the path, query string, or fragment.
- **No redirects:** HTTP redirects are disabled (`0` redirects followed).
- **Timeout:** Each request times out after 5 seconds or the remaining action deadline, whichever is shorter.
- **Success status codes:** HTTP `200` through `399` count as success. HTTP `400` and higher, or transport errors, mark the action as failed.

Developers can further restrict approved destinations with a filter hook; see [PHP hooks and extensibility](./developer/hooks-and-extensibility.md).

## MailerLite Subscribe

The **MailerLite Subscribe** action adds or updates a subscriber in MailerLite (`POST https://connect.mailerlite.com/api/subscribers`). You can add multiple **MailerLite Subscribe** actions to one form. **MailerLite Subscribe** is non-blocking and does not accept Password fields.

:::note[Global API key required]
You must configure a MailerLite **API key** under **Forms** > **Settings** before this action can run. For global MailerLite settings, see [Plugin and form settings](./settings.md).
:::

Administrators define the allowed **Groups** and **Subscriber fields** under **Forms** > **Settings** (up to 1,000 rows each; the `email` key is reserved and excluded from custom subscriber fields). Form editors can select only groups and field keys present in that allowlist.

The following table lists every setting for the **MailerLite Subscribe** action.

| Setting | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **Email field** | Empty (`None`) | Required dropdown of form fields with **Input type** set to **Email**. | Sets the subscriber email address sent to MailerLite. Fails if missing or invalid at runtime. |
| **Group** | Empty (`No group`) | Dropdown of groups configured under **Forms** > **Settings** > **MailerLite** > **Groups**. | Assigns the subscriber to the chosen group. Fails at runtime if the selected group was later removed from plugin settings. |
| **Subscriber fields** | One empty row for each globally configured subscriber field (hidden when none are configured) | Reorderable key-value rows (up to 100 rows). Keys are restricted to the global **Subscriber fields** allowlist; duplicate keys keep the first entry. Values support literal text, placeholders, and formulas. | Populates the MailerLite `fields` payload. Empty values and values that resolve to empty strings are omitted. |

### MailerLite runtime limits

PressWOW Forms enforces the following limits on every **MailerLite Subscribe** request:

- **Timeout:** Requests time out after 15 seconds or the remaining action deadline (minimum 1 second).
- **Success status codes:** HTTP `200` and `201` count as success. Other status codes fail and record up to 500 characters of the MailerLite error message (read from the first 20,000 bytes of the response).

## Register User

The **Register User** action creates an active WordPress user account from mapped form fields.

:::note[Single-site only]
**Register User** is available only on single-site WordPress installations. It is disabled on WordPress Multisite.
:::

**Register User** is a singleton blocking action:

- **One for each form:** You can add at most one **Register User** action for each form or embed override. After adding it, **Register User** no longer appears in **Add action**.
- **Blocking errors:** Invalid email addresses, existing email addresses, invalid or existing usernames, missing passwords, edge-whitespace passwords, or unavailable roles stop subsequent actions and display an inline or form-level error instead of confirming the submission.
- **Role capability protection:** In **Role**, any WordPress role that grants capabilities you do not hold appears disabled and cannot be selected. When saving a form or embed override, the server rejects unauthorized role changes, although it allows unrelated edits if the existing role stays unchanged.
- **Edge-whitespace password rejection:** Passwords that begin or end with whitespace are rejected with an inline error on the mapped **Password field** rather than trimmed.

### Managed validation rules

When **Register User** has an empty **Requirement** condition and you are editing the reusable form directly under **Forms**, Gutenberg automatically maintains validation rules on its mapped fields (managed reconciliation does not modify the base form when configuring **Register User** inside a per-embed **Override form settings** modal):

- **Email field:** Adds **Required**, **Email format**, and **Available WordPress email**. When **Username field** is empty, Gutenberg also adds **WordPress username format** and **Available WordPress username** to **Email field**.
- **Username field:** Adds **Required**, **WordPress username format**, and **Available WordPress username** when mapped.
- **Password field:** Adds **Required**.

Removing the action, unmapping a field, or adding a **Requirement** condition removes those managed rules automatically.

### Register User settings

The following table lists every setting for the **Register User** action.

| Setting | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **Email field** | Empty (`None`) | Required dropdown of form fields with **Input type** set to **Email**. | Sets the new account email address (`user_email`). Also used as the username when **Username field** is empty. |
| **Username field** | Empty (`None`) | Optional dropdown of form fields with **Input type** set to **Text** or **Email**. | Sets the WordPress login name (`user_login`). Falls back to **Email field** when empty. |
| **Password field** | Empty (`None`) | Required dropdown of form fields with **Input type** set to **Password**. | Sets the account password directly from the request without storing it in the submission. Rejects empty values and leading or trailing whitespace. |
| **First name field** | Empty (`None`) | Optional dropdown of **Text**, **Email**, **Phone**, or **URL** fields. | Sets the new user’s WordPress **First Name** when non-empty. |
| **Last name field** | Empty (`None`) | Optional dropdown of **Text**, **Email**, **Phone**, or **URL** fields. | Sets the new user’s WordPress **Last Name** when non-empty. |
| **Display name field** | Empty (`None`) | Optional dropdown of **Text**, **Email**, **Phone**, or **URL** fields. | Sets the new user’s WordPress **Display Name** when non-empty. |
| **Website field** | Empty (`None`) | Optional dropdown of **URL** or **Text** fields. | Sets the new user’s WordPress **Website** URL when non-empty. |
| **Role** | Site default role (usually **Subscriber**) | Dropdown of single-site WordPress roles. Roles with capabilities you do not hold are disabled. | Assigns the selected WordPress role to the new account. Fails if the role no longer exists at runtime. |
| **Notify user** | `On` | Toggle (`On` or `Off`). | Sends the WordPress new-user notification email to the new user. Mail delivery errors do not fail registration. |
| **Notify administrator** | `Off` | Toggle (`On` or `Off`). | Sends the WordPress new-user notification email to the site administrator. Mail delivery errors do not fail registration. |
| **User ID output** | `User ID` | Text field up to 200 characters. Leave empty to disable the output. | Exposes the created WordPress user ID (an integer of `1` or greater) to later actions under this name. |
