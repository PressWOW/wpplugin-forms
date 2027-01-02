---
# docs-prior-knowledge: Has built a form and opened Form settings > Actions.
# docs-task: Configure what happens after a visitor submits a form using Email, Webhook, MailerLite Subscribe, and Register User actions.
# docs-goal: Set up ordered actions with placeholders, Requirement conditions, chained outputs, MailerLite global settings, and safe Password handling, then verify results.
# docs-scope: Default Email action, adding and reordering actions, placeholders and formulas in action settings, Webhook setup, MailerLite global settings and Subscribe action, Register User single-site setup and User ID output chaining, and inspecting results in Submissions.
# docs-out-of-scope: Complete 4-column tables for every action control (link to Submission actions) or custom PHP Action_Type development.
# docs-screenshot: ./images/actions-editor.png | WordPress 7.2, en_US, light theme, 1280px | Form settings modal open to Actions tab showing Add action button and the first Email action card (1 of 2) with Requirement, Recipient email, and Subject fields populated.
# docs-screenshot: ./images/forms-settings-screen.png | WordPress 7.2, en_US, light theme, 1280px | Forms > Settings (Forms Settings) showing Spam Protection and MailerLite API key, Groups, and Subscriber fields repeaters.
# docs-screenshot: ./images/submissions-list.png | WordPress 7.2, en_US, light theme, 1280px | Forms > Submissions list table showing sample submission rows and the Results column.
title: Configure submission actions
order: 50
seo:
  description: Configure ordered Email, Webhook, MailerLite Subscribe, and Register User submission actions with conditions and outputs in PressWOW Forms.
---

Submission actions define what PressWOW Forms runs after a visitor submits a valid form. You can send notification emails, call external webhooks, subscribe visitors to MailerLite, and register single-site WordPress users in a controlled order.

For complete option tables covering every action control and limit, see [Submission actions](../reference/actions.md). To override actions for one specific page placement instead of changing the base form, see [Embed a form with page-specific overrides](./embed-a-form-with-overrides.md).

## Prerequisites

Before you configure submission actions, make sure your site meets these requirements:

- You have created a reusable form under **Forms** in WordPress Admin. If you have not built one yet, see [Build a reusable form](./build-a-reusable-form.md).
- Your WordPress account has permission to edit forms (Administrator or Editor). Configuring global MailerLite settings under **Forms** > **Settings** and inspecting entries under **Forms** > **Submissions** require the Administrator role.
- For **Register User**, your site runs a single-site WordPress installation. **Register User** is unavailable on WordPress Multisite.

## Manage action order and Requirement conditions

Every new form starts with one **Email** action addressed to your WordPress site administration email with the subject `New submission`. You can edit or delete that action, add up to 20 actions in **Form settings** > **Actions**, reorder them, and restrict any action with a **Requirement** condition.

![Form settings modal open to the Actions tab showing the Add action button and the first Email action card with Requirement, Recipient email set to editor@example.com, and Subject using first_name and last_name placeholders.](./images/actions-editor.png)

Manage your action list and conditions in the form editor:

1. In the Gutenberg editor for your form, open the right sidebar and select **Form settings**.
2. In the **Form settings** modal, select **Actions**.
3. To append another action, select the **Add action** (`+`) button, then select **Email**, **Webhook**, **MailerLite Subscribe**, or **Register User**.
4. Optional: To change when an action runs relative to other actions, in the top-right corner of the action card, select the move-up or move-down arrow button.
5. Optional: To remove an action, in the top-right corner of the action card, select the trash icon button.
6. Optional: To run an action only when a condition is true, in **Requirement**, enter a formula starting with `=` (for example, `=%newsletter_opt_in% == "yes"`). Select the `[/]` picker button inside the field to insert available form fields or outputs from earlier actions.
7. Close the **Form settings** modal and select **Save** or **Publish** in Gutenberg to store the updated action list.

:::note
**Requirement** accepts form fields and outputs from earlier actions, but not submission detail variables such as `%Page Title%`. Leave **Requirement** empty to run the action on every accepted submission.
:::

For formula operators and functions, see [Formulas, validation, and visibility](../reference/formulas-and-validation.md).

## Configure Email notifications

An **Email** action sends one HTML notification through WordPress containing the submission details and all submitted non-password fields. You can add multiple **Email** actions to notify different recipients or send a separate confirmation to the visitor.

:::warning
PressWOW Forms excludes **Password** fields from automatic email summaries and stored submissions, and labels **Additional content** as **Sensitive** because it lets you insert a **Password** placeholder explicitly. Insert a **Password** placeholder only when you trust the email destination.
:::

Set up an **Email** action in the **Actions** tab:

1. In **Form settings** > **Actions**, open the existing **Email** card or add a new **Email** action.
2. In **Recipient email**, enter one or more comma-separated email addresses, field placeholders (such as `%work_email%`), or inline formulas such as `(=...)`.
3. In **Subject**, enter a subject line using plain text, placeholders, or inline formulas (for example, `New inquiry from %first_name% %last_name%`).
4. Optional: In **From name**, enter the sender display name or a field placeholder.
5. Optional: In **Reply-to field**, select an **Email** field from your form so replies go directly to the visitor’s address.
6. Optional: In **Additional content**, enter plain text and field placeholders to append after the automatic field summary.

## Send data to a Webhook

A **Webhook** action sends an HTTP request to a public endpoint after submission. You can add multiple **Webhook** actions to one form.

Add a **Webhook** action from the **Actions** tab:

1. In **Form settings** > **Actions**, select **Add action** > **Webhook**.
2. In **Method**, select `GET`, `POST`, `PUT`, `PATCH`, or `DELETE`.
3. In **URL**, enter a public `http://` or `https://` endpoint. You can use placeholders or formulas in the path, query string, or fragment, but not in the scheme, hostname, or port.
4. Optional: Under **Headers**, select **Add Headers** to add custom header rows. In the key field, enter a static header name; in the value field, enter a static value, placeholder, or formula.
5. If **Method** is not `GET`, in **Body**, select **None**, **JSON fields**, or **Raw body**. Select **JSON fields** to send a JSON object of submitted non-password fields and earlier action outputs (PressWOW Forms adds `Content-Type: application/json` automatically unless you define a `Content-Type` header). Select **Raw body** to reveal the **Raw body** textarea, where you can enter custom text with placeholders, formulas, and opt-in **Sensitive** Password placeholders.

PressWOW Forms blocks requests to `localhost`, private networks, and reserved IP ranges, and it does not follow HTTP redirects. For timeout and status code rules, see [Submission actions](../reference/actions.md).

## Connect MailerLite and add a MailerLite Subscribe action

**MailerLite Subscribe** adds or updates a subscriber in MailerLite using credentials and allowlists managed by a site administrator. If no API key is saved yet, the **MailerLite Subscribe** card displays a warning with a **Configure settings** link.

![Forms Settings screen in WordPress Admin showing Spam Protection and the MailerLite section with an empty API key field, two Groups rows, two Subscriber fields rows, and the Save Settings button.](./images/forms-settings-screen.png)

### Set up global MailerLite settings

Configure the MailerLite connection once for the entire site:

1. In WordPress Admin, select **Forms** > **Settings**.
2. Under **MailerLite**, in **API key**, enter your MailerLite API key. On later edits, to keep the saved key, leave this field blank; to clear it, select **Remove the configured value**.
3. Optional: Under **Groups**, enter a **Name** and **Group ID** for each MailerLite group that form editors can assign, selecting **Add Groups** for additional rows.
4. Optional: Under **Subscriber fields**, enter a **Name** and **Field key** for each custom MailerLite field that form editors can populate (the reserved `email` key is handled separately). Select **Add Subscriber fields** for additional rows.
5. Select **Save Settings**. WordPress saves the API key and updates the options available in the form editor.

For full rules about these global settings, see [Plugin and form settings](../reference/settings.md).

### Add a MailerLite Subscribe action to a form

After global settings are saved, connect a form to MailerLite:

1. In your form’s **Form settings** > **Actions** tab, select **Add action** > **MailerLite Subscribe**.
2. In **Email field**, select the form’s **Email** field.
3. Optional: In **Group**, select one of the groups defined under **Forms** > **Settings**.
4. Optional: Under **Subscriber fields**, map any configured MailerLite field to literal text, a field placeholder, or a formula. Empty values are omitted from the request.

## Register WordPress users and chain User ID output

The **Register User** action creates an active single-site WordPress user account from mapped form fields and can pass the created `User ID` to later actions. You can add at most one **Register User** action to a form.

Unlike **Email**, **Webhook**, and **MailerLite Subscribe**, **Register User** is a blocking action. If account creation fails (for example, because the email address or username already exists, or because the password starts or ends with whitespace), later actions stop and the visitor sees an inline field error or a form-level error instead of the confirmation message.

Set up **Register User** and pass its output to a later action:

1. In **Form settings** > **Actions**, select **Add action** > **Register User**.
2. Map **Email field** to an **Email** field and **Password field** to a **Password** field.
3. Optional: Map **Username field** to a **Text** or **Email** field. If you leave **Username field** empty, PressWOW Forms uses the submitted email address as the WordPress username.
4. Optional: Map **First name field**, **Last name field**, **Display name field**, and **Website field** to matching fields on your form.
5. In **Role**, select the WordPress role for new accounts. Roles that grant capabilities your WordPress account does not have appear disabled and cannot be selected.
6. Set **Notify user** and **Notify administrator** to control whether WordPress sends its standard new-user emails.
7. Keep **User ID output** set to `User ID` (or enter another name) so later actions can reference the new user’s ID. If you do not need the output, leave it empty.
8. Add an **Email** or **Webhook** action after **Register User** in the action list, then insert `%User ID%` (or your custom output name) using the `[/]` picker in fields such as **Subject**, **Additional content**, webhook **URL** path or query parameters, **Headers**, or **Raw body**.

:::note
When **Register User** has an empty **Requirement** condition, Gutenberg automatically maintains required, format, and availability validation rules on the mapped email, username, and password fields. Adding a **Requirement** condition or unmapping a field removes those managed rules.
:::

## Confirm action results in Submissions

After you save or publish the form, submit a test entry from a page where you embedded the form, then verify each action’s recorded status in WordPress Admin.

![Submissions list table in WordPress Admin showing sample Contact inquiry and Event registration rows with their submitted values in the Results column.](./images/submissions-list.png)

Verify the stored action outcomes in WordPress Admin:

1. In WordPress Admin, select **Forms** > **Submissions**.
2. Locate your test submission row in the **Submissions** list table.
3. Read the **Results** column for that row. WordPress lists the submission **Details**, submitted fields under **Submission**, and each action’s outcome under **Action Results**.
4. Confirm that every expected action shows `Succeeded` along with its audit details (such as email recipients and subject, webhook HTTP method, URL, and status code, or the `User ID` output from **Register User**). Actions whose **Requirement** returned false appear as `Skipped`, and failed actions show `Failed` with the error message.
