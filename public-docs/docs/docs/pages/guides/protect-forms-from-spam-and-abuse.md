---
# docs-prior-knowledge: Has a published form embedded on a site and access to Forms > Settings.
# docs-task: Reduce spam submissions, understand built-in abuse limits, and handle visitor personal data export and erasure requests.
# docs-goal: Enable Akismet checking, assign Input purpose on contact fields, understand anonymous rate limiting and silent rejections, and use WordPress Privacy tools for submissions.
# docs-scope: Enabling Akismet in Forms > Settings, setting Input purpose on Textfield and Textarea blocks, built-in anonymous rate limiting (10 submissions per hour; logged-in users exempt), silent success responses, and WordPress Export/Erase Personal Data masking.
# docs-out-of-scope: Akismet account setup outside WordPress or PHP hooks such as pwforms_akismet_data (link to Developer reference).
# docs-screenshot: ./images/forms-settings-screen.png — WordPress 7.2, en_US light Admin theme, Forms > Settings (/wp-admin/edit.php?post_type=pwforms_form&page=pwforms-settings), 1280px viewport, cropped to the Forms Settings form with Enable Akismet spam protection selected, sample MailerLite rows, and the Save Settings button.
title: Protect forms from spam and abuse
order: 60
seo:
  description: Enable Akismet spam protection, assign semantic field purposes, understand anonymous rate limits, and handle personal data requests in PressWOW Forms.
---

PressWOW Forms protects public forms with built-in anonymous rate limiting, silent rejection, and WordPress Privacy integration. You can also connect Akismet to check anonymous submissions for spam before storing them or running actions.

## Prerequisites

Before you configure spam protection or handle privacy requests, make sure your site meets these requirements:

- PressWOW Forms is active, and you have at least one published form embedded on a page or post.
- Your WordPress account has Administrator permissions to open **Forms** > **Settings** and **Tools** in WordPress Admin.
- If you want to filter spam with Akismet, the Akismet plugin is installed, active, and configured with a valid API key.

## Enable Akismet spam protection

If Akismet is already active when you activate PressWOW Forms, PressWOW Forms turns Akismet checking on automatically on your next WordPress Admin load. If you install or activate Akismet later, turn the setting on manually:

1. In WordPress Admin, open **Forms** > **Settings**.
2. Under **Spam Protection**, select the **Enable Akismet spam protection** checkbox.
3. Select **Save Settings**. The screen reloads with the checkbox selected.

![WordPress Admin Forms Settings screen showing the Spam Protection section with Enable Akismet spam protection selected, MailerLite settings below, and the Save Settings button](./images/forms-settings-screen.png)

Akismet checking runs only for logged-out visitors when the Akismet plugin is active with a configured API key. PressWOW Forms sends request metadata (such as IP address, user agent, referrer, and page URL) along with contact fields from the submission. For more information about global settings, see [Plugin and form settings](../reference/settings.md).

## Configure contact fields and Input purpose in Gutenberg

Akismet checks run only when a submission includes at least one field containing a valid email address. PressWOW Forms extracts contact details for Akismet from that email value, from fields whose labels contain `name`, `phone`, or `company` (case-insensitive), and from the first remaining text field as the message.

In addition, **Textfield** (except Password) and **Textarea** blocks include an **Input purpose** setting in Gutenberg. **Input purpose** defines each field’s semantic role independently of its visible label, outputs standard HTML `autocomplete` attributes for browsers, and exposes structured field metadata for integrations. New forms created from the default template already assign **Input purpose** values on the **Name**, **Company**, **Email**, **Phone**, and **Message** fields.

To review or assign contact field labels and **Input purpose** in Gutenberg, complete these steps:

1. In WordPress Admin, open **Forms** and edit your form in Gutenberg.
2. Select a **Textfield** or **Textarea** block that collects contact details.
3. In the **Block** settings sidebar, open the **Settings** panel.
4. Confirm that **Label** describes the field clearly (for example, `Name`, `Company`, `Email`, `Phone`, or `Message`).
5. In the **Input purpose** dropdown, keep **Use field default** or select the explicit purpose that matches the field: **No semantic purpose**, **Full name**, **Email address**, **Organization**, **Telephone number**, **Web address**, or **Message**. (**Textarea** offers **Use field default**, **No semantic purpose**, and **Message**; numeric, date, and time **Textfield** types offer **Use field default** and **No semantic purpose**.)
6. Select **Save** or **Publish** to update the form.

:::note
When you leave **Input purpose** on **Use field default**, `email`, `tel`, `url`, and **Textarea** fields inherit their matching purpose, and plain text fields inherit **No semantic purpose**. Password fields hide **Input purpose** and show an **Autocomplete** dropdown instead.
:::

## Built-in rate limiting and silent rejection

PressWOW Forms applies two automatic protections to public submissions without extra configuration:

- **Anonymous rate limiting:** Each anonymous visitor can complete up to 10 submissions in a rolling 1-hour window across forms on your site. PressWOW Forms tracks this limit privately without storing raw IP addresses. Logged-in WordPress users are exempt from both rate limiting and Akismet checks.
- **Silent rejection:** When Akismet flags a submission as spam or an anonymous visitor exceeds 10 completed submissions in the rolling hour, PressWOW Forms does not save a record under **Forms** > **Submissions**, does not run any submission actions, and deletes any active multi-page draft. The visitor still receives the normal confirmation message (or redirects to your configured **Redirect URL**) so automated senders cannot detect the rejection.

If you edit and republish a form after a visitor has already opened the page, PressWOW Forms asks the visitor to reload the page before submitting so submissions always match the current form.

For details about customizing Akismet request data (`pwforms_akismet_data`) or logging detected spam (`pwforms_spam_detected`) in PHP, see [PHP hooks and extensibility](../reference/developer/hooks-and-extensibility.md).

## Handle personal data export and erasure requests

PressWOW Forms registers both a personal data exporter and a personal data eraser with WordPress core under the label **PressWOW Forms submissions**. Both tools scan draft, published, private, and trashed submissions in batches of 20 and match the requested email address with an exact, case-insensitive check.

To export submissions for a visitor’s email address, complete these steps:

1. In WordPress Admin, open **Tools** > **Export Personal Data**.
2. Enter the visitor’s email address.
3. Complete the export request. The exported archive includes a **PressWOW Forms submissions** section with the plain-text **Submission report** for each matched submission.

To erase a visitor’s email address from stored submissions, complete these steps:

1. In WordPress Admin, open **Tools** > **Erase Personal Data**.
2. Enter the visitor’s email address.
3. Run the erasure request.

Erasure replaces every exact match of the requested email address with `xxxxx@deleted` inside the stored submission payloads and the submission summary text. PressWOW Forms keeps the submission record and its action audit entries intact rather than deleting the submission post.

## Confirm spam protection and privacy handling

To verify that spam protection and personal data handling work on your site, complete these steps:

1. In WordPress Admin, open **Forms** > **Settings** and confirm the **Enable Akismet spam protection** checkbox stays selected.
2. In a logged-out or private browser window, open your embedded form and submit a test entry using a valid email address (for example, `visitor@example.com`). Test while logged out because logged-in WordPress users bypass both Akismet checks and anonymous rate limiting.
3. In WordPress Admin, open **Forms** > **Submissions** and confirm your test submission appears in the list.
4. Optional: In WordPress Admin, open **Tools** > **Erase Personal Data**.
5. Optional: Run an erasure request for `visitor@example.com`.
6. Optional: Under **Forms** > **Submissions**, locate the test submission row and confirm in the **Results** column that the email address displays as `xxxxx@deleted` while the action results remain intact.
