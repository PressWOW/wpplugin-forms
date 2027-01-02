---
# docs-prior-knowledge: Has installed and configured PressWOW Forms on WordPress 7.2+.
# docs-task: Diagnose and fix a concrete problem in Gutenberg, WordPress Admin, or on the frontend.
# docs-goal: Identify the cause of a symptom, apply exact fix steps, and verify the problem is resolved.
# docs-scope: Symptom headings with Cause, Fix, and Confirm for form save blocks, email delivery, webhooks, MailerLite, Register User, multi-page drafts and 409 conflicts, Akismet and rate limits, and multilingual fallbacks.
# docs-out-of-scope: General WordPress SMTP server administration or PHP debugging tutorials.
title: Troubleshooting
order: 10
seo:
  description: Fix common PressWOW Forms issues covering form saving, email notifications, webhooks, MailerLite, user registration, multi-page drafts, and spam checks.
---

Use this page to diagnose common errors in Gutenberg, WordPress Admin, and on the frontend. Each section explains the cause, gives the fix steps, and shows how to confirm the result.

## Form cannot be saved because of page structure or synced patterns

Gutenberg disables the **Save** and **Publish** buttons and shows a form-structure error notice at the top of the editor.

### Cause

PressWOW Forms prevents saving invalid page structures and rejects invalid synced patterns:

- **Client-side save lock (with **Fix form structure**):** Gutenberg locks **Save** and **Publish** when a **Form Page** block is nested inside another block instead of being at the top level of the form, or when a form contains at least one **Form Page** block and a field block, **Form Buttons** block, or **Form Button** block sits outside a **Form Page**.
- **Server-side save rejection (HTTP `400`):** WordPress rejects the save request when a synced pattern inside the form uses content overrides, is unpublished or password-protected, references itself in a loop, or expands past the 2,000-block or 512 KB validation limit.

### Fix

Resolve the reported structure or synced-pattern issue to re-enable saving:

1. If Gutenberg shows the **Fix form structure** button in the top error notice, select it to open **List View** and focus the offending block.
2. If a **Form Page** block is nested inside another container, drag it to the top level of **List View**.
3. If a field or button block is outside a **Form Page** block, drag it inside an existing **Form Page** block, or remove all **Form Page** blocks to use a single-page layout.
4. If saving fails with a synced-pattern error, detach the pattern or remove its overrides, publish the pattern without a password, or simplify nested patterns.
5. Select **Save** or **Publish**.

For complete page structure limits, read about the [Form Page block](../reference/blocks/form-page.md).

### Confirm

The **Save** or **Publish** button unlocks, the error notice disappears, and WordPress saves the form without returning an error.

## Form cannot be saved because of choice field options

Gutenberg disables saving and shows an option-value error notice naming a **Dropdown**, **Multiple Checkboxes**, or **Radio Buttons** field.

### Cause

**Dropdown**, **Multiple Checkboxes**, and **Radio Buttons** blocks require every option row to have both a visible label and a unique submitted value. Gutenberg locks saving when any option has an empty label, an empty value, a duplicate submitted value across two rows, or disallowed characters (angle brackets `<` or `>`, control characters, or percent-encoded sequences such as `%20`).

### Fix

Update the flagged choice field so every option row is complete and unique:

1. In the Gutenberg error notice, select **Fix option values**. Gutenberg selects the affected block and focuses the first invalid option field. For a **Dropdown** block, Gutenberg opens the options modal automatically.
2. Enter a non-empty visible label and a non-empty submitted value for every option row, or delete incomplete rows.
3. Change any duplicate submitted value so every option in the field uses a distinct value.
4. Remove angle brackets, control characters, and percent-encoded sequences such as `%20` from option labels and values.
5. Select **Save** or **Publish**.

### Confirm

The option-value error notice clears, the **Save** button unlocks, and the form saves cleanly.

## Form cannot be saved because of formulas, validation rules, or action references

Gutenberg locks saving or returns an HTTP `400` error when you try to save a form with broken dynamic expressions or field mappings.

### Cause

PressWOW Forms blocks saving when any dynamic expression or field reference cannot be stored or resolved safely:

- A field default, validation rule, visibility rule, or action template contains malformed or unsafe formula syntax.
- A field validation rule has invalid or incomplete parameters.
- An action in **Form settings** > **Actions** references a field that you deleted, renamed ambiguously (two fields share the same label), or changed to an incompatible type (such as mapping a **Textfield** set to **Text** where an **Email** field is required).

### Fix

Repair any broken action references, validation rules, or formulas:

1. If the notice reads “This form has an invalid action reference”, select **Fix action settings**. Gutenberg opens **Form settings** > **Actions**.
2. In each flagged action, select a valid compatible field from the field picker, or update placeholders and **Requirement** formulas to match existing unique field keys or labels.
3. If no action notice appears, open **Validation rules** on recently edited fields and correct any rule marked invalid.
4. Inspect formula defaults (`=expression`) and **Visibility** (`Show when`) conditions for unmatched parentheses, unknown field names, or syntax errors.
5. Select **Save** or **Publish**.

For exact formula syntax and rule parameters, read about [Formulas, validation, and visibility](../reference/formulas-and-validation.md).

### Confirm

The blocking notice disappears, the **Save** button becomes active, and saving succeeds.

## Notification emails are not delivered

A visitor submits the form successfully, but the expected notification email does not arrive in your inbox.

### Cause

An **Email** action fails for one of two reasons:

- Missing or invalid recipient (“No valid recipient email is configured for this form.”): The **Recipient email** field is empty, resolves to an invalid address from a placeholder or formula, or contains control characters.
- Mail transport failure (“WordPress could not send the notification email.”): WordPress `wp_mail()` returned `false` because the server mail transport or SMTP plugin did not accept the message.

### Fix

Inspect the recorded action error and correct the recipient or mail transport:

1. Open **Forms** > **Submissions**, locate a recent test submission, and inspect the **Results** column to see the recorded error message for the **Email** action.
2. Open the form in Gutenberg and select **Form settings** > **Actions** (or, if overrides are active, open **Override form settings** > **Actions** on the embedded **Form** block).
3. In the **Email** action, in **Recipient email**, enter one or more valid comma-separated addresses, or verify that any placeholder or formula resolves to a valid email address.
4. Select **Save** to update the form or page.
5. If **Results** reports “WordPress could not send the notification email.”, verify that WordPress can send mail through your site's mail transport or SMTP configuration.

For all **Email** action fields and defaults, read about [Submission actions](../reference/actions.md).

### Confirm

Submit a test entry on the live page, then open **Forms** > **Submissions**. The **Results** column shows the **Email** action succeeded, and the message arrives in the recipient inbox.

## Password values are missing from notification emails

The notification email lists all other submitted fields, but omits the value entered in a **Password** field.

### Cause

PressWOW Forms strips **Password** field values from the standard **Fields** list in notification emails, stored submissions, and webhook JSON bodies to prevent accidental credential exposure.

### Fix

Insert the **Password** placeholder explicitly in the **Email** action:

1. Open the form in Gutenberg and select **Form settings** > **Actions**.
2. Open the **Email** action.
3. In **Additional content**, insert the exact placeholder for your **Password** field (for example, `%Password%`).
4. Select **Save**.

### Confirm

Submit a test form with a sample password. The value appears in the **Additional content** section of the delivered email and remains excluded from **Forms** > **Submissions**.

## Notification emails arrive in the wrong language

Notification email headings, labels, or dates arrive in a different language than you expected.

### Cause

PressWOW Forms captures the WordPress locale active when the page containing the form renders and switches to that locale while composing the notification email. If the page rendered under a different site language, or if a multilingual plugin did not set the expected locale for that page, the email uses the captured locale instead of the administrator's WordPress Admin language.

### Fix

Verify the rendered page language and clear stale cached HTML:

1. Open the page that embeds the form on the frontend and confirm the page renders in the expected language.
2. If you run PressWOW Multi-Language, verify that the host page is assigned to the correct language and that the matching form translation is published.
3. Clear any full-page cache serving HTML generated under another locale so visitors receive a fresh page with the correct locale token.

For multilingual details, read about [translating forms for multilingual sites](../guides/translate-forms-for-multilingual-sites.md).

### Confirm

Reload the frontend page in the language you want, submit a test entry, and confirm the email headings and date formatting match that page's language.

## Webhook actions fail or are skipped

A form submission saves under **Forms** > **Submissions**, but the **Results** column shows a failed or skipped **Webhook** action.

### Cause

PressWOW Forms enforces strict destination, redirect, and timing rules on **Webhook** actions:

- Public destination check: URLs pointing to `localhost`, `.localhost`, private IPv4/IPv6 ranges, link-local or reserved networks, URLs with embedded credentials (`user:pass@`), or hosts that fail DNS resolution fail with “The resolved webhook URL does not use a public destination.”
- Dynamic authority check: Placeholders and formulas cannot appear in the scheme, hostname, or port. They are allowed only in the path, query string, or fragment; otherwise the action fails with “Dynamic values may only be used in the webhook path, query, or fragment.”
- Disabled redirects: PressWOW Forms disables HTTP redirects and does not follow `301` or `302` responses.
- Timeouts and action deadline: Each webhook request times out after 5 seconds or the remaining submission action budget (15 seconds total across all actions by default). If earlier actions exhaust the deadline before the webhook starts, PressWOW Forms skips it with “The action was skipped because the total action deadline was exhausted.” (If the deadline runs out while resolving the webhook destination, it logs “The webhook was skipped because the action deadline was exhausted.”)
- HTTP status errors: Any response status less than `200`, or `400` and greater, fails with a “Webhook responded with HTTP `<status>`.” error.

### Fix

Check the recorded webhook error and update the endpoint configuration:

1. Open **Forms** > **Submissions** and inspect the **Results** column on a failed submission for the exact error message and HTTP status code.
2. Open **Form settings** > **Actions** (or, if overrides are active, open **Override form settings** > **Actions** on the embedded **Form** block) and select the **Webhook** action.
3. In **URL**, enter a direct `https://` public endpoint that does not redirect and does not use placeholders or formulas in the protocol, domain, or port.
4. If the endpoint returned an HTTP `4xx` or `5xx` error, verify the **Method**, **Headers**, and **Body** mode (**None**, **JSON fields**, or **Raw body**) expected by the receiving service.
5. If the webhook timed out or was skipped after the deadline, reduce the receiving endpoint's response time to under 5 seconds, or move the webhook earlier in the action order.
6. Select **Save**.

For all **Webhook** controls and security limits, read about [Submission actions](../reference/actions.md).

### Confirm

Submit a test entry and open **Forms** > **Submissions**. The **Results** column shows the **Webhook** action completed with a `2xx` status code.

## MailerLite Subscribe action fails

A form submission completes, but the subscriber is not added to MailerLite and **Forms** > **Submissions** records an error on **MailerLite Subscribe**.

### Cause

The **MailerLite Subscribe** action fails when global or form-level MailerLite configuration is missing or out of sync:

- Missing API key (“MailerLite is not configured.”): The **API key** under **Forms** > **Settings** is empty.
- Invalid email field (“The configured MailerLite email field is missing or invalid.”): The mapped **Email field** was removed, left empty, or contains an invalid email address.
- Removed group (“The configured MailerLite group is no longer available.”): The selected **Group** was deleted from the **Groups** table under **Forms** > **Settings**.
- API rejection: MailerLite returned an HTTP status other than `200` or `201` (such as `401` for a revoked API key or `422` for an invalid field value).

### Fix

Update the MailerLite connection settings and form action mapping:

1. Open **Forms** > **Submissions** and read the **MailerLite Subscribe** error message in the **Results** column.
2. Open **Forms** > **Settings** and scroll to **MailerLite**.
3. If the API key is missing or expired, in **API key**, enter a valid key from MailerLite (**Integrations** > **API**).
4. Confirm that every group ID used by your forms is listed in **Groups** and every mapped subscriber field key is listed in **Subscriber fields**, then select **Save Settings**.
5. Open the form in Gutenberg and select **Form settings** > **Actions** > **MailerLite Subscribe**.
6. Verify that **Email field** points to a required **Email** field and **Group** points to an active group.
7. Select **Save**.

For complete MailerLite configuration details, read about [Plugin and form settings](../reference/settings.md) and [configuring submission actions](../guides/configure-submission-actions.md).

### Confirm

Submit a test email address through the form. **Forms** > **Submissions** shows the **MailerLite Subscribe** action succeeded with HTTP `200` or `201`, and the subscriber appears in MailerLite.

## Register User action is unavailable or rejects submissions

You cannot pick a role for **Register User** in Gutenberg, or visitors receive a blocking HTTP `400` error when submitting a registration form.

### Cause

The **Register User** action enforces single-site, capability, and account validation rules:

- Multisite unsupported: On WordPress Multisite installations, **Register User** is unavailable and does not appear under **Add action**. If a form migrated from a single-site installation already contains a **Register User** action, Gutenberg shows **Action type unavailable** and the runtime skips it with `Action type unavailable: register_user`.
- Disabled role in the editor: WordPress disables any role in the **Role** dropdown that grants a capability your account does not have.
- Blocking submission failures: When **Register User** has no **Requirement**, Gutenberg attaches managed validation rules that reject taken accounts before actions run (“This email address is already registered.” and “This username is already registered.”). When a **Requirement** is set or an account is created concurrently, **Register User** blocks submission completion with HTTP `400` and a field error (“A user with this email address already exists.”, “This WordPress username is already in use.”, or “The password cannot begin or end with whitespace.”).

### Fix

Adjust the site configuration, editor account permissions, or submitted account values:

1. If your site runs WordPress Multisite, remove the **Register User** action from the form; user registration through this action works only on single-site WordPress installations.
2. If the role you want to assign is disabled in **Form settings** > **Actions** > **Register User**, sign in as an administrator whose account has all capabilities of that role, select the role, and select **Save**.
3. If visitors report errors for existing accounts, test with an unused email address and username, or add helper text explaining that each account requires a unique email and username.
4. If visitors report the password whitespace error, enter a password with no leading or trailing spaces.

For all **Register User** settings and managed validation rules, read about [Submission actions](../reference/actions.md).

### Confirm

Submit the form with a new email address, unused username, and trimmed password. WordPress creates the account under **Users** > **All Users** with the configured role, and the submission records the new `User ID` output.

## Multi-page form returns an expired draft or `409` conflict error

A visitor advancing or submitting a multi-page form sees an error asking them to reload the page or start again.

### Cause

Multi-page forms save draft progress tied to a saved snapshot of the form's fields and settings:

- Expired draft (`403`): Unfinished drafts expire after 7 days by default (“This saved form response has expired. Start again to continue.”), and hourly cleanup deletes them permanently.
- Stale page or changed form (`409`): If an editor publishes changes to the form or its embed overrides after a visitor loaded the page, or if a page cache serves an old generation token, the server rejects the request with “This form changed since this page loaded. Your answers are still here; reload the page and try again.”
- Schema or settings mismatch (`409`): If a saved draft's stored fields or settings no longer match its saved snapshot, PressWOW Forms rejects the request and prompts the visitor to restart.
- Attempt payload conflict (`409`): Retrying a request with the same `attempt_id` UUID and different form values returns “This submission attempt was already used with different form data.”

### Fix

Refresh the page state and purge stale caches:

1. For visitors seeing an expired draft or `409` conflict message, reload the page in the browser and start the form from page 1.
2. If `409` stale-generation errors happen immediately for all visitors after you edit a form or page, purge your site's page cache and CDN cache so browsers receive the updated form markup and generation token.
3. If a custom client calls the REST API directly, generate a fresh UUID v4 `attempt_id` whenever the submitted values change instead of reusing a previous `attempt_id`.

For REST error codes and token behavior, read about the [Abilities API and REST API](../reference/developer/abilities-and-rest-api.md).

### Confirm

Reload the live form in a private browser window, advance through every page, and submit. Starting the draft on step 1 returns HTTP `201`, subsequent page saves and completion return HTTP `200`, and the final step displays the confirmation or redirects cleanly.

## Next or Previous button is disabled in a multi-page form

Visitors cannot select **Next** or **Previous** on a multi-page form page.

### Cause

PressWOW Forms disables navigation buttons automatically when no valid destination page exists on the current visible route:

- **Previous** stays disabled on the first visible page.
- **Next** stays disabled on the last visible page, including when conditional **Visibility** (`Show when`) rules hide every subsequent **Form Page** based on the visitor's current answers. When the current page becomes the last visible page and has no **Submit** button of its own, PressWOW Forms automatically renders a submit button beside the disabled **Next** button.
- Both buttons stay disabled while a page request is in progress.

### Fix

Review page visibility rules and button actions in Gutenberg:

1. Open the form in Gutenberg and inspect each **Form Page** block's **Visibility** (`Show when`) condition in the **Block** settings sidebar.
2. Verify that at least one later **Form Page** evaluates to visible for the answers that should enable **Next**.
3. Confirm that the final reachable **Form Page** includes a **Form Button** block with **Action** set to **Submit** (or that an earlier page's **Next** button can fall back to a later **Submit** button).
4. Select **Save**.

For multi-page layout and branching steps, read about [creating a multi-page form](../guides/create-a-multi-page-form.md) and the [Form Button block](../reference/blocks/form-button.md).

### Confirm

Open the live form, enter values that satisfy the next page's **Visibility** condition, and confirm **Next** unlocks and advances to the following page and **Previous** unlocks on page 2.

## Submissions show success on screen but never appear in WordPress Admin

A visitor submits a form and sees the normal confirmation or redirect, but no entry appears under **Forms** > **Submissions** and no email or action runs.

### Cause

PressWOW Forms returns a normal HTTP `200` confirmation (and follows any configured redirect) without storing a submission or running actions when anti-abuse checks silently block the request:

- Anonymous rate limit: Logged-out visitors are limited to 10 completed submissions per rolling hour for each client IP hash. Logged-in WordPress users are exempt.
- Akismet spam check: When **Enable Akismet spam protection** is on under **Forms** > **Settings**, Akismet has a valid API key, and the visitor is logged out, PressWOW Forms silently discards submissions flagged as spam by Akismet.

### Fix

Test outside the anonymous rate limit and verify Akismet field mapping:

1. If you hit the rate limit while testing from the same network, sign in to WordPress Admin in your test browser (logged-in accounts bypass both the rate limit and Akismet) or wait until the rolling one-hour window clears.
2. If Akismet flags legitimate visitor submissions, open **Forms** > **Settings** and verify **Enable Akismet spam protection**.
3. Open the form in Gutenberg and verify that it includes a valid email field and clear labels containing `name`, `phone`, or `company` where appropriate so Akismet receives accurate contact fields. (To customize Akismet payload mapping in PHP, use the `pwforms_akismet_data` filter in [PHP hooks and extensibility](../reference/developer/hooks-and-extensibility.md).)
4. Test again with realistic sample values rather than known Akismet spam trigger strings (such as `akismet-guaranteed-spam@example.com`).

For complete spam and rate-limit behavior, read about [protecting forms from spam and abuse](../guides/protect-forms-from-spam-and-abuse.md).

### Confirm

Submit a realistic test entry from a logged-out browser window (within the 10-per-hour limit) and open **Forms** > **Submissions**. The new entry appears in the list and its configured actions run.

## Embedded Form block shows a form from another language

A translated page displays or selects the original-language form instead of a translation.

### Cause

When PressWOW Multi-Language is active, form selection depends on the translation mode configured for **Forms**:

- In **linked mode**, the **Form** block picker lists published forms for the current page's language. If the page already embeds a form without a published translation in that language, the picker keeps that original form selected as a fallback entry, and the frontend renders the original form until a published translation is linked.
- In **integrated mode**, one form record stores the content for all languages, so switching languages changes the rendered labels inside the same form rather than switching form IDs.
- In **off mode**, PressWOW Multi-Language does not filter or switch forms by language.

### Fix

Match your form translations to the active PressWOW Multi-Language mode:

1. Open **Settings** > **Multi-Language** and verify whether **Forms** uses **linked mode**, **integrated mode**, or **off mode**.
2. In **linked mode**, open **Forms**, create or publish a linked translation of the embedded form in the page's language, and link it to the original form.
3. Open the host page in Gutenberg and select the **Form** block.
4. In the **Block** settings sidebar, select **Refresh forms**. The picker resolves the linked translation automatically for that page's language.
5. In **integrated mode**, open the single form under **Forms**, add the missing language content inside its blocks, and select **Save**.

For full configuration instructions, read about [translating forms for multilingual sites](../guides/translate-forms-for-multilingual-sites.md) and the [Form block](../reference/blocks/form.md).

### Confirm

View the host page on the frontend in each language. The form displays labels and buttons in the page's active language, and the **Form** block picker in Gutenberg lists the matching translated form.
