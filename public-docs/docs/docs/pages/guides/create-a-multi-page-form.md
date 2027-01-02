---
# docs-prior-knowledge: Has built a single-page reusable form in Gutenberg.
# docs-task: Split a long form into multiple steps with navigation buttons, conditional page visibility, and resumable drafts.
# docs-goal: Build and verify a multi-page form using Form Page and Form Button blocks, show or hide pages conditionally, and understand draft retention.
# docs-scope: Adding root-level Form Page blocks, document structure rules when pages exist, Next/Previous/Reset/Submit buttons, Visibility rules on pages, progress indicator, editing earlier pages, and 7-day draft retention.
# docs-out-of-scope: Complete formula function catalog, REST /responses payload details, or full block attribute tables.
# docs-screenshot: ./images/multi-page-editor.png - WordPress 7.2, English UI, light theme, 1280px width; Event registration form in Gutenberg showing two top-level Form Page blocks ("Step 1: Attendee details" with Full name, Email, and Next step button; "Step 2: Session preferences" below) and the Form Page Block settings sidebar with Heading and expanded Visibility (Show when) panels.
title: Create a multi-page form
order: 30
seo:
  description: Build multi-step WordPress forms with Form Page blocks, navigation buttons, conditional page visibility, and automatic draft continuation.
---

Multi-page forms split long intake or registration flows into separate steps using top-level **Form Page** blocks. PressWOW Forms validates each step as visitors move forward, skips pages hidden by conditional rules, and stores in-progress answers as temporary drafts until the visitor submits the final step.

## Prerequisites

Before you build a multi-page form, make sure your site meets these requirements:

- PressWOW Forms is active on your WordPress site.
- You have created a reusable form under **Forms**, or your user account has permission to create and publish forms. If you have not built a reusable form yet, start with [Build a reusable form](./build-a-reusable-form.md).

## Split a form into pages

Every step in a multi-page form is inside its own **Form Page** block. PressWOW Forms enforces two document structure rules whenever a form contains **Form Page** blocks:

- Every **Form Page** block must be at the root level of the form. Do not nest a **Form Page** inside a **Group**, **Columns**, or other container block.
- Every field block and **Form Buttons** block must be inside a top-level **Form Page** block. WordPress blocks saving if a field or button is outside a **Form Page**, or if you nest a **Form Page** inside another block.

Follow these steps to add pages to a form:

1. In WordPress Admin, open an existing form under **Forms**, or select **Forms** > **Add New Form**.
2. Select the first **Form Page** block and arrange the fields you want on the first step.
3. Optional: In the **Block** settings sidebar under **Heading**, select or clear the **Heading** checkbox to show or hide the page’s heading, and in **Text**, enter the step title (for example, `Step 1: Attendee details`).
4. Place your cursor at the root level of the form after the first **Form Page** block, open the block inserter, and select **Form Page**. Gutenberg inserts a new **Form Page** with a **Heading** placeholder, a **Paragraph** placeholder, and a **Form Buttons** block containing **Previous** and **Next** buttons.
5. Repeat step 4 for each additional step, and insert your fields inside each **Form Page** block.

![Event registration form in Gutenberg with two top-level Form Page blocks, showing Step 1: Attendee details selected with Full name, Email, and a Next step button, Step 2: Session preferences underneath, and the Form Page Block settings sidebar displaying the Heading and expanded Visibility panels with an empty Show when field.](./images/multi-page-editor.png)

For details about allowed child blocks and structural limits, see [Form Page](../reference/blocks/form-page.md).

## Configure navigation and action buttons

Each **Form Page** uses a **Form Buttons** block that contains **Form Button** blocks for four actions: **Previous**, **Next**, **Submit**, and **Reset**.

Configure the buttons for each step:

1. Inside the first **Form Page**, select the **Form Buttons** block.
2. In the **Block** settings sidebar under **Buttons**, select the **Next button** checkbox and enter the **Label** you want (for example, `Next step`). Clear **Previous button** and **Submit button** on the first step.
3. Inside each middle **Form Page**, select its **Form Buttons** block and keep both **Previous button** and **Next button** selected.
4. Inside the final **Form Page**, select its **Form Buttons** block, select **Previous button** and **Submit button**, and clear **Next button**.
5. Optional: To let visitors clear all answers and start over, in the **Buttons** panel, select **Reset button**. On the frontend, selecting **Reset** asks for confirmation, permanently deletes any saved server draft, clears all fields, and returns the visitor to the first visible page.
6. Optional: To change an individual button’s action directly, select the **Form Button** block, and in the **Block** settings sidebar under **Action**, select **Submit**, **Reset**, **Next**, or **Previous**.

If you place a **Next** button on a page with no later **Form Page**, or a **Previous** button on a page with no earlier **Form Page**, the **Action** panel displays a warning in Gutenberg. On the frontend, PressWOW Forms disables **Previous** when no earlier visited page exists and disables **Next** when no later page is visible.

For details about button styling and accessibility, see [Form Button](../reference/blocks/form-button.md).

## Show or hide pages conditionally

You can branch a multi-page form by adding a **Visibility** rule to any **Form Page** block after the first step. When a page’s condition evaluates to false, PressWOW Forms skips that page during navigation, omits it from the step count, and excludes its fields from validation and the final submission.

Add a conditional rule to a page:

1. Select a **Form Page** block that should appear only for certain answers.
2. In the **Block** settings sidebar, expand **Visibility**.
3. In **Show when**, enter a condition starting with `=` that evaluates to true or false (for example, `=%Attendance% == "In person"`). Select the `[/]` button inside **Show when** to insert a placeholder for an earlier field.
4. Combine multiple checks with `&&`, `||`, `!`, and parentheses as needed. Leave **Show when** empty to always show the page.

:::note
Visibility conditions can reference only earlier fields in document order. If a condition hides every step after the current page, **Next** remains active until the visitor selects it to save the current step; PressWOW Forms then disables **Next** and displays the final step’s **Submit** button on the current page automatically so visitors can finish submitting.
:::

You can also apply **Visibility** rules to individual fields and content blocks inside a **Form Page**. For details about formula syntax and validation rules, see [Formulas, validation, and visibility](../reference/formulas-and-validation.md).

## Publish and embed the form

Publish the form so you can place it on a page or post:

1. In the top toolbar of Gutenberg, select **Publish** (or **Update** for an existing form).
2. Open the page or post where you want the form to appear, insert the **Form** block, and select your published multi-page form.
3. Save or publish the page or post.

For details about customizing label position, actions, or confirmation settings for one placement without changing the base form, see [Embed a form with page-specific overrides](./embed-a-form-with-overrides.md).

## Understand progress captions, earlier edits, and draft retention

Multi-page forms handle progress display, backtracking, and temporary drafts automatically on the frontend and server.

- **Progress caption:** When two or more pages are visible, PressWOW Forms displays a progress caption at the top of the form (for example, `Step 1 of 3`). The count updates as visitors move between steps or as conditional visibility adds or removes pages. If conditional rules reduce the active path to one page, PressWOW Forms hides the progress caption.
- **Editing earlier pages:** If a visitor selects **Previous**, changes an answer on an earlier page, and selects **Next**, PressWOW Forms invalidates the saved page history after that step and recalculates dependent formulas and visibility rules. The visitor then steps through any remaining visible pages again before submitting so the final submission excludes hidden or outdated answers.
- **Automatic 7-day draft retention:** When a visitor completes the first step and selects **Next**, PressWOW Forms saves a draft response on the server that remains valid for 7 days. Each draft stores a fixed snapshot of the form’s fields, pages, and effective settings from when the visitor started, so editing and republishing the form later does not break in-progress drafts. An hourly background cleanup job permanently deletes expired drafts after 7 days. If a visitor returns after a draft expires, PressWOW Forms prompts them to start again.

For details about submission storage and draft retention settings, see [Plugin and form settings](../reference/settings.md).

## Confirm the multi-page flow

Test the published page on the frontend to verify navigation, branching, and submission recording:

1. Open the page containing your embedded form and confirm that only the first **Form Page** appears, with the progress caption (such as `Step 1 of 2`) at the top of the form.
2. Fill in the required fields on step 1 and select **Next**. Confirm that step 2 opens, the progress caption updates, and the **Previous** button becomes active.
3. If you added a conditional **Visibility** rule to a page, select **Previous**, change the controlling field so the condition becomes false, and select **Next**. Confirm that PressWOW Forms skips the hidden page and updates the total step count.
4. Complete the final visible step and select **Submit**. Confirm that the form displays your confirmation message or redirects to your configured **Redirect URL**.
5. In WordPress Admin, open **Forms** > **Submissions** and confirm that the completed entry appears with the submitted values from all visible steps.
