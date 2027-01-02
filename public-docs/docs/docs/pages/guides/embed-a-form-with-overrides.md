---
# docs-prior-knowledge: Has published at least one reusable form under Forms.
# docs-task: Place a reusable form on a page or post and customize its label position, confirmation redirect, or actions for that placement only.
# docs-goal: Embed a Form block, configure per-section Override form default toggles without changing the base form, and confirm the live placement.
# docs-scope: Inserting the Form block, selecting a form, Preview first page only, opening Override form settings, toggling per-section overrides, form-switch clearing behavior, and verifying on the live page.
# docs-out-of-scope: Building forms from scratch, template-part PHP integration, or complete action option tables.
# docs-screenshot: ../reference/blocks/images/form-editor.png — WordPress 7.2, English UI, light theme, 1280px width; page editor with the Form block selected, showing the Contact inquiry preview, Edit form toolbar button, and the Block settings sidebar with Selected form, Refresh forms, and Override form settings.
# docs-screenshot: ./images/embed-overrides-modal.png — WordPress 7.2, English UI, light theme, 1280px width; Form settings modal opened from Override form settings showing General, Actions, and Confirmation tabs with Override form default turned on and Label position set to Top.
title: Embed a form with page-specific overrides
order: 20
seo:
  description: Embed a PressWOW form on any WordPress page or post and override label position, actions, or redirect URLs for that placement.
---

You can place the same reusable form on multiple pages or posts and customize its layout, submission actions, or confirmation redirect for each placement. Each embedded **Form** block stores its own overrides, so your changes apply only to that placement and never alter the base form under **Forms**.

## Prerequisites

Before you embed a form, make sure your site meets these requirements:

- PressWOW Forms is active on your WordPress site.
- At least one reusable form is published under **Forms**. If you have not created one yet, follow [Build a reusable form](./build-a-reusable-form.md).

## Insert the Form block and choose a form

Add the **Form** block to any page or post and pick the published form you want to display.

1. Open the page or post in Gutenberg.
2. Open the block inserter, search for **Form**, and insert the **Form** block. Gutenberg displays a placeholder with a **Select a form** dropdown.
3. In the placeholder dropdown or in the **Block** settings sidebar under **Form** > **Selected form**, select your published form. Gutenberg renders a preview of the form on the canvas. For multi-page forms, the editor preview shows the first page only.
4. If you published a form in another browser tab and do not see it in the list, select **Refresh forms** to reload the available forms.
5. Optional: To edit the base form itself, in the **Form** block toolbar, select the **Edit form** pencil icon.

![Gutenberg page editor with a selected Form block previewing the Contact inquiry form, the Edit form pencil icon in the block toolbar, and the Block settings sidebar showing Selected form set to Contact inquiry, Refresh forms, and Override form settings.](../reference/blocks/images/form-editor.png)

For every block setting, markup detail, and limit of the **Form** block, see [Form block](../reference/blocks/form.md).

## Override settings for this placement

By default, an embedded **Form** block inherits **General**, **Actions**, and **Confirmation** settings from the base form. You can override any combination of these three sections for the current placement.

1. Select the **Form** block on the canvas.
2. In the **Block** settings sidebar under **Form**, select **Override form settings**. The **Form settings** modal opens with three sections: **General**, **Actions**, and **Confirmation**. While **Override form default** is off in a section, its controls stay disabled and show the base form’s current values.
3. To change where field labels appear on this page, open **General**, turn on **Override form default**, and under **Label position**, select **Left**, **Top**, or **In field**. The editor preview updates to show the selected layout.
4. To replace the submission actions for this placement, open **Actions** and turn on **Override form default**. Turning this toggle on copies the base form’s current actions as a starting point and replaces them for this placement. Edit, reorder, add, or remove actions as needed.
5. To send visitors to a different page after they submit from this placement, open **Confirmation**, turn on **Override form default**, and enter a **Redirect URL**. Start typing to search pages on your site, or paste a full URL. Leave **Redirect URL** empty to stay on the current page and show the inline confirmation message.
6. Close the **Form settings** modal. Gutenberg keeps your placement overrides in the editor until you save or publish the page or post.

![Form settings modal opened from Override form settings showing General, Actions, and Confirmation in the left navigation, with Override form default turned on in General and Label position set to Top.](./images/embed-overrides-modal.png)

To revert a section to the base form’s settings later, open **Override form settings**, select that section, and turn off **Override form default**.

If someone later removes or changes a field in the base form so an overridden action references a missing or incompatible field, Gutenberg blocks saving the page or post and shows an error notice in **Override form settings** > **Actions** until you update the highlighted action.

For complete details about every form setting and override option, see [Plugin and form settings](../reference/settings.md). For full action options, see [Submission actions](../reference/actions.md).

## Switch the selected form

:::caution
Changing **Selected form** in the **Form** block clears all placement overrides immediately. **General**, **Actions**, and **Confirmation** reset to inherit from the newly selected form so settings from the previous form do not carry over.
:::

If you need to keep the same placement overrides after choosing a different form, note your overridden **Label position**, **Actions**, and **Redirect URL** values before changing **Selected form**, then reapply them in **Override form settings**.

## Publish and verify on the live page

WordPress resolves placement overrides from the saved page or post, so you must save or publish your changes before testing on the live page or post.

1. In the top toolbar of Gutenberg, select **Save** or **Publish**.
2. Open the live page or post in your browser.
3. If you overrode **General**, confirm that the form uses your overridden **Label position**.
4. Fill out the form and submit a test entry.
5. If you overrode **Confirmation**, confirm that your browser opens the overridden **Redirect URL** (or stays on the current page if you cleared it).
6. If you overrode **Actions**, in WordPress Admin, open **Forms** > **Submissions** and inspect the **Results** column for your test submission to confirm that the overridden actions ran.
7. Optional: Under **Forms**, open the base form and select **Form settings** to confirm that its default settings remain unchanged.
