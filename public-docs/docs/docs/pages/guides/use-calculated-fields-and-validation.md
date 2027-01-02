---
# docs-prior-knowledge: Knows how to add field blocks to a form in Gutenberg.
# docs-task: Pre-fill dynamic field values with formulas, enforce input rules with clear error messages, and show or hide form blocks based on earlier answers.
# docs-goal: Configure formula defaults, standard and custom validation rules, and conditional Visibility rules, then verify live frontend behavior.
# docs-scope: Formula defaults (=expression), opening Validation rules on fields, built-in checks, Equals another field, Custom formula rules, custom error messages, Visibility (Show when) on fields and content blocks, and frontend verification.
# docs-out-of-scope: Exhaustive function and validation rule catalogs (link to Reference) or custom PHP validation rules.
# docs-screenshot: ./images/validation-rules-modal.png - WordPress 7.2, English UI, light theme, 1280px width; Validation rules modal open on an Email Textfield showing the mandatory Email format rule, an expanded Required rule with a custom Validation message ("Enter your work email address to continue."), character counter, Reset to default, and Cancel/Apply footer.
# docs-screenshot: ./images/visibility-sidebar.png - WordPress 7.2, English UI, light theme, 1280px width; Gutenberg form editor on a sample "Form blocks showcase" form with the Company Textfield selected, showing the Conditional visibility badge on the canvas and the Block settings sidebar with Default value (and its field picker), Validation, and the expanded Visibility panel with Show when.
title: Use calculated fields and validation
order: 40
seo:
  description: Pre-fill calculated field defaults, configure built-in and custom formula validation rules, and control block visibility in PressWOW Forms.
---

You can make a form react to visitor input by calculating default values from earlier fields, enforcing custom validation rules with plain-text error messages, and showing or hiding blocks based on earlier answers. PressWOW Forms evaluates these rules live in the browser and enforces them again on the server when a visitor submits the form.

## Prerequisites

Before you configure calculated fields, validation rules, or conditional visibility, make sure you have:

- A reusable form open in Gutenberg under **Forms**. To create one, see [Build a reusable form](./build-a-reusable-form.md).
- The field blocks you want to reference placed earlier in document order than the fields or blocks that depend on them.
- A page or post where you can embed the form to test live frontend behavior. See [Embed a form with page-specific overrides](./embed-a-form-with-overrides.md).

## Add a calculated default value

Formula defaults let you pre-fill a **Textfield** (except **Password**), **Textarea**, **Radio Buttons**, or **Dropdown** block using values from earlier non-password fields. PressWOW Forms updates the calculated field live as visitors change those earlier fields, unless the visitor edits the calculated field manually.

Follow these steps to pre-fill a field with a formula:

1. In the Gutenberg form editor, select the field block that should receive the calculated value (for example, a **Textfield** labeled **Order total** or **Display name** placed after the source fields).
2. If you selected a **Radio Buttons** or **Dropdown** block, open the **Block** settings sidebar and set **Default value** to **Custom** so the **Custom default value** input appears.
3. In the **Block** settings sidebar, select the **Default value** input (or **Custom default value** on **Radio Buttons** and **Dropdown**).
4. Enter a whole-value formula that starts with `=` (for example, `=%quantity% * %unit-price%`), or combine literal text with `%Field%` placeholders and embedded `(=expression)` segments (for example, `Order for %company% (=%quantity% * %unit-price%)`).
5. To insert an earlier field without typing its key, select the `[/]` field-picker button (**Insert field into Default value**, or **Insert field into Custom default value** on choice fields) at the right edge of the input and choose the field from the menu.
6. Check for any inline diagnostic message beneath the input. If Gutenberg reports an unknown or forward reference, move the referenced field earlier in the form or select it from the field picker.
7. Select **Save** (or **Update**) in Gutenberg to store the formula.

:::note
If a visitor edits a calculated field on the frontend, PressWOW Forms keeps their manual entry and stops overwriting it when earlier fields change. Clearing the field and pressing `Backspace` or `Delete` again restores live recalculation.
:::

For all supported operators, built-in functions, and formula limits, see [Formulas, validation, and visibility](../reference/formulas-and-validation.md).

## Configure validation rules and custom messages

Every field block has a **Validation** panel in the **Block** settings sidebar. You can toggle **Required** directly in the sidebar, or open the **Validation rules** modal to add built-in or custom formula checks and customize each error message.

![Validation rules modal showing a mandatory Email format rule and an expanded Required rule with a custom plain-text validation message, character counter, Reset to default link, and Apply button](./images/validation-rules-modal.png)

Configure rules and error messages on a field with these steps:

1. In the Gutenberg form editor, select the field block you want to validate, then expand **Validation** in the **Block** settings sidebar.
2. Optional: If visitors must fill in this field before advancing or submitting, select the **Required** toggle.
3. Select **Manage validation rules** to open the **Validation rules** modal. Specialized **Textfield** types (such as **Email**, **Integer**, or **Date**) already include one **Mandatory** format rule that you cannot remove.
4. Select **Add rule**, then choose the rule you need from the menu.
   - To enforce text length or numeric bounds, select a **Standard** rule such as **Minimum length**, **Maximum length**, **Minimum value**, or **Maximum value**, then enter **Character count** or **Inclusive value**.
   - To confirm that two entries match (such as a repeated email address or password), select **Equals another field**, choose **Field to compare** (from the current page or an earlier page), and optionally select **Ignore uppercase and lowercase differences**.
   - To write a custom check, select **Custom** > **Custom formula**, then enter a Boolean **Validation formula** starting with `=`. Use `%value%` for the current field and insert earlier fields (including earlier **Password** fields) from the `[/]` picker, for example `=endsWith(toLower(%value%), "@example.com")`.
5. Under **Validation message**, enter a plain-text message up to 500 characters (PressWOW Forms strips HTML tags). To restore the translated plugin default, clear the box or select **Reset to default**.
6. Optional: On each rule card, select the up and down arrow buttons to set the display order. All rules must pass, and error messages appear in this order unless a mandatory format check fails first.
7. Select **Apply** to save the rules to the block, then select **Save** (or **Update**) in Gutenberg. If the modal shows an error notice at the top, select **Review first error** to jump to the invalid setting and fix it before selecting **Apply**.

You can attach up to 20 validation rules to a single field, including mandatory format rules. For details about every built-in rule and parameter, see [Formulas, validation, and visibility](../reference/formulas-and-validation.md).

## Set conditional visibility on blocks

The **Visibility** panel lets you show a field, **Form Page**, or supported content block (such as a **Paragraph**, **Heading**, **Group**, or **Form Columns** block) only when an earlier condition evaluates to `true`.

![Gutenberg form editor with the Company Textfield selected, showing the Conditional visibility badge on the canvas and the Block settings sidebar with Default value, Validation, and the expanded Visibility panel showing Show when](./images/visibility-sidebar.png)

Add a visibility condition with these steps:

1. In the Gutenberg form editor, select the field block, **Form Page**, or content block you want to show conditionally.
2. In the **Block** settings sidebar, expand **Visibility**.
3. In **Show when**, enter a Boolean formula that starts with `=` and references only earlier non-password fields, for example `=%work-email% != ""` or `=%country% == "CH"`.
4. To avoid typos, select the `[/]` picker button (**Insert field into Show when**) and choose an earlier field from the menu.
5. Confirm that no diagnostic message appears under **Show when** and that Gutenberg displays the **Conditional visibility** badge on the block in the editor canvas.
6. Select **Save** (or **Update**) in Gutenberg.

Leave **Show when** empty whenever a block should stay visible. Any block nested inside a hidden container (**Form Page**, **Columns**, **Column**, or **Group**) remains hidden even if its own condition returns `true`. For the full list of supported blocks and server evaluation rules, see [Formulas, validation, and visibility](../reference/formulas-and-validation.md).

## Verify live behavior on the frontend

After you save the form, open a page where it is embedded and confirm that calculated defaults, validation messages, and visibility transitions behave as configured.

Verify each behavior on the live page:

1. Enter sample values into the source fields and confirm that each calculated field updates immediately without reloading the page.
2. Enter a custom value directly into a calculated field, then change one of its source fields. Confirm that your manual entry stays intact.
3. Trigger your validation rules by submitting empty or invalid values. Confirm that PressWOW Forms displays an error summary with links to each failing field and shows your custom plain-text messages in the order you configured.
4. Correct the invalid entries and confirm that each error clears as you update the field.
5. Change the field that controls a **Show when** rule and confirm that the dependent block hides and reappears immediately.
6. Submit the form while a conditional **Required** field is hidden. Confirm that the form submits without requiring the hidden field and that **Forms** > **Submissions** omits the hidden field from the stored entry.
