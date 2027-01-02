---
# docs-prior-knowledge: Knows how to edit posts in Gutenberg and navigate WordPress Admin.
# docs-task: Create a reusable form from scratch, configure its layout and submission actions, publish it, and inspect received submissions.
# docs-goal: Publish a reusable form under Forms, configure Form settings, and view stored entries under Forms > Submissions.
# docs-scope: Creating a form, editing default fields and Form Columns, configuring General/Actions/Confirmation in Form settings, publishing, and viewing Submissions.
# docs-out-of-scope: Per-embed overrides (link to Embed a form with page-specific overrides), multi-page branching, and complete settings tables (link to Reference).
# docs-screenshot: ./images/form-editor-overview.png — WordPress 7.2, English UI, light theme, 1280px width; Gutenberg editor for a sample "Contact inquiry" form showing Form Columns, Work email, Topic, Message, and the Form settings button in the right Form sidebar.
# docs-screenshot: ./images/form-settings-modal.png — WordPress 7.2, English UI, light theme, 1280px width; Form settings modal open to General with Label position set to Top alongside Actions and Confirmation tabs.
# docs-screenshot: ./images/submissions-list.png — WordPress 7.2, English UI, light theme, 1280px width; Forms > Submissions list table cropped to show sample Contact inquiry and Event registration rows with their Results column.
title: Build a reusable form
order: 10
seo:
  description: Create a reusable form in Gutenberg, configure layout and submission actions in Form settings, publish it, and review stored submissions.
---

Reusable forms appear under **Forms** in WordPress Admin, separate from your pages and posts. You build a form once in Gutenberg, configure its default layout and submission actions in **Form settings**, and embed it wherever you need it.

## Prerequisites

Before you build a form, make sure your site meets these requirements:

- PressWOW Forms is active on your WordPress site.
- Your WordPress user account has permission to create and publish posts (such as an Administrator or Editor role) to build forms, and an Administrator role to inspect stored entries under **Forms** > **Submissions**.

## Create a form from the starter template

When you create a new form, Gutenberg opens a pre-populated **Form Page** block with these starter blocks:

- A **Heading** block with the placeholder `Form Page Title`.
- Four **Textfield** blocks: **Name**, **Company**, **Email**, and **Phone**.
- A **Textarea** block labeled **Message**.
- A **Paragraph** placeholder for adding extra fields or instructions.
- A **Form Buttons** block containing a **Submit** button.

Follow these steps to create a form from the starter template:

1. In WordPress Admin, select **Forms** > **Add New Form**.
2. In the form title field at the top of Gutenberg, enter a descriptive title (for example, `Contact inquiry`). Editors see this title when picking a form to embed.
3. Review the starter blocks inside the **Form Page** block before you edit or remove fields.

## Edit fields and arrange columns

You can rename, reorder, or remove any starter field and insert other field blocks inside the **Form Page** block. Keep every field block and **Form Buttons** block inside the top-level **Form Page** block, because WordPress does not save a form that contains field or button blocks outside a **Form Page** when pages are present.

Customize fields or place two fields side by side with these steps:

1. Select any starter field block (such as **Company**) to edit its label directly on the canvas or adjust its options in the **Block** settings sidebar. If you do not need a field, delete it.
2. To add another input inside the **Form Page** block, open the block inserter and select any PressWOW Forms field block, such as **Single Checkbox**, **Multiple Checkboxes**, **Radio Buttons**, or **Dropdown**.
3. To place fields side by side, open the block inserter inside the **Form Page** block and insert **Form Columns** (a PressWOW Forms variation of the core **Columns** block).
4. Drag existing fields into the **Form Columns** columns or insert new field blocks inside each column.
5. Optional: Select the **Form Columns** block. In the **Block** settings sidebar, open the **Styles** tab, expand **Form styles**, and select a **Label position** for that row only (**Inherit from form**, **Left**, **Top**, or **In field**).

![Gutenberg form editor for Contact inquiry displaying two side-by-side First name and Last name fields above Work email, Topic, and Message fields, with the Form sidebar showing Published status and the Form settings button.](./images/form-editor-overview.png)

For details about every form block and its sidebar options, see [Blocks](../reference/blocks/index.md). If you want to split a longer form across multiple steps, see [Create a multi-page form](./create-a-multi-page-form.md).

## Configure Form settings

**Form settings** controls the form’s default label layout, what runs after a visitor submits, and where the visitor goes next.

Update the form defaults in the modal:

1. In the Gutenberg **Form** settings sidebar, select **Form settings**. The **Form settings** modal opens with three sections: **General**, **Actions**, and **Confirmation**.
2. In **General**, select a **Label position** (**Left**, **Top**, or **In field**). New forms default to **Left**.
3. Select **Actions** to inspect the actions that run in order on submission. Every new form starts with one **Email** action addressed to your WordPress site administration email with the subject `New submission`.
4. Update the **Email** action fields as needed (such as **Recipient email**, **Subject**, **From name**, **Reply-to field**, or **Additional content**), or select **Add action** to append another action.
5. Optional: If you want to send visitors to a thank-you page after submission, select **Confirmation** and enter a **Redirect URL**. Start typing to search pages on your site, or paste a full URL. Leave **Redirect URL** empty to stay on the current page and show the inline confirmation message.
6. Close the **Form settings** modal. Gutenberg keeps your changes in the editor until you save or publish the form.

![Form settings modal open to General with Label position set to Top alongside Actions and Confirmation in the left navigation.](./images/form-settings-modal.png)

For every form-level and global option, see [Plugin and form settings](../reference/settings.md). For complete action settings and examples, see [Submission actions](../reference/actions.md) and [Configure submission actions](./configure-submission-actions.md).

## Publish the form

Reusable forms do not have their own public URL, so publishing makes the form available in the **Form** block picker without exposing a standalone page on your site.

Publish the form from Gutenberg:

1. In the top toolbar of Gutenberg, select **Publish**. If WordPress shows pre-publish checks, select **Publish** again.
2. Confirm that WordPress displays the **Form published.** notice.

To display the published form on a page or post, insert the **Form** block as described in [Embed a form with page-specific overrides](./embed-a-form-with-overrides.md).

## Confirm received submissions

WordPress stores every completed submission as a read-only record in WordPress Admin alongside its action results. After you embed the published form on a page and submit a test entry from the frontend, verify that WordPress recorded it.

Verify that WordPress recorded your test entry:

1. In WordPress Admin, select **Forms** > **Submissions**.
2. In the **Submissions** list table, locate your test submission row.
3. Inspect the **Results** column for that row. WordPress displays the submission **Details**, every submitted field label and value under **Submission**, and each configured action’s outcome under **Action Results** (for example, `Succeeded`, `Skipped`, or `Failed` with the email recipient and subject).

![Submissions list table in WordPress Admin showing sample Contact inquiry and Event registration entries with their submitted field values in the Results column.](./images/submissions-list.png)

:::note
WordPress Admin keeps stored submissions read-only so the original visitor input and action audit log stay intact. If you have the Administrator role, you can delete individual or selected submissions from the **Submissions** list table when you no longer need them.
:::
