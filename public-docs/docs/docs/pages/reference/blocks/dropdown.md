---
# docs-prior-knowledge: Knows how to edit a form under Forms.
# docs-task: Look up option management, placeholder behavior, default modes, frontend output, and limits for the Dropdown block (pwforms/dropdown).
# docs-goal: Configure select dropdown fields cleanly, including placeholder controls and option uniqueness rules.
# docs-scope: Six-section Gutenberg block reference for pwforms/dropdown including options editor, Show placeholder, Placeholder text, option vs formula default mode, validation, visibility, select markup, and limits.
# docs-out-of-scope: Radio button groups (link to Radio Buttons).
# docs-screenshot: ./images/dropdown-editor.png — WordPress 7.2 English UI, light theme, 1440px viewport, Forms editor with "Form blocks showcase" form, Dropdown block "Country or region" selected showing "Select a region" placeholder, block toolbar, and Block settings sidebar (Settings tab with Label, Placeholder, Show placeholder option toggled on, Default value set to Placeholder, and Options panel header).
# docs-screenshot: ./images/dropdown-frontend.png — WordPress 7.2 English UI, light theme, cropped frontend render of the "Country or region" Dropdown field showing the "Select a region" placeholder option and trailing select chevron.
title: Dropdown
order: 80
seo:
  description: Gutenberg block reference for the PressWOW Forms Dropdown block (pwforms/dropdown), including placeholder options, defaults, markup, and limits.
---

## What it does

The **Dropdown** block (`pwforms/dropdown`) renders a compact single-choice select menu so visitors can pick one option from a list. You can insert it only inside a [Form Page](./form-page.md) (`pwforms/page`) block when editing a reusable form under **Forms**.

Use **Dropdown** when you want to save vertical space or offer a long list of single-choice options. When visitors need to compare every option at a glance, use [Radio Buttons](./radio-buttons.md). When visitors need to select more than one option, use [Multiple Checkboxes](./multiple-checkboxes.md).

## Example

The following Gutenberg editor view shows a selected **Dropdown** block labeled **Country or region** with **Select a region** as its placeholder, the block toolbar at the top of the block, and the **Block** settings sidebar on the right.

![Gutenberg form editor showing the selected Dropdown block labeled Country or region with Select a region inside the select control, the block toolbar, and the Block settings sidebar showing Label, Placeholder, Show placeholder option toggled on, Default value set to Placeholder, and the Options panel header](./images/dropdown-editor.png)

On the frontend, PressWOW Forms renders the same block as a semantic `<label>` and `<select>` control displaying the placeholder prompt and a trailing chevron.

![Rendered frontend Dropdown field labeled Country or region with a single-line select menu showing Select a region and a right-aligned chevron](./images/dropdown-frontend.png)

## In Gutenberg

Follow these steps to add and configure a **Dropdown** block inside a reusable form.

1. Under **Forms**, open a form, place the cursor inside a **Form Page** block, open the block inserter, and select **Dropdown**. Gutenberg inserts a select field labeled **Choose one** with two starter options (`Option 1` and `Option 2`) and **Show placeholder option** turned on.
2. On the canvas, select the label text to rename the field, or in the **Block** settings sidebar under **Settings** > **Label**, enter the label.
3. Under **Settings**, enter your prompt text in **Placeholder** (or, if no default option is selected, select the placeholder text inside the select box on the canvas). If you want the menu to start directly with your authored options, clear **Show placeholder option**.
4. In the **Block** settings sidebar under **Options**, select **Manage options** to open the **Dropdown options** modal. Edit each option’s visible **Label** and submitted **Value**, select **Add option** to append rows, reorder rows with the up and down arrow buttons, or delete rows with the trash button, then select **Apply**.
5. Under **Settings**, open **Default value** and select **Placeholder** (or **No default** when **Show placeholder option** is off), an authored option, or **Custom**. If you select **Custom**, enter a submitted option value, a `%Field%` placeholder, or an `=expression` formula in **Custom default value**.
6. Optional: Open **Validation** to select **Required** or **Manage validation rules**, or open **Visibility** to enter a **Show when** condition.
7. Select **Save** to save your form.

To switch to another choice control without retyping your options, in the block toolbar, select the **Dropdown** icon and transform the block to **Radio Buttons** or **Multiple Checkboxes**.

## Block settings

The following table lists every setting and block support available for **Dropdown** in the **Block** settings sidebar.

| Setting | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **Label** (`label`) | `Choose one` | Plain text string; editable inline on the canvas or under **Settings** > **Label**. | Renders inside `<span class="pwforms-field__label">` and labels the field in submissions. If left blank, PressWOW Forms adds an `aria-label` derived from the field key. |
| **Placeholder** (`placeholder`) | Empty | Plain text string; editable under **Settings** > **Placeholder** or inline on the canvas when **Show placeholder option** is on and no default option is selected. | Sets the text of the leading empty `<option value="">` when **Show placeholder option** is on. If left blank, PressWOW Forms displays `Choose an option`. |
| **Show placeholder option** (`showPlaceholder`) | On (`true`) | Boolean toggle under **Settings**. | Adds a leading `<option value="">` prompt separate from your authored options. Turning this toggle off removes the prompt option and changes the empty **Default value** choice from **Placeholder** to **No default**. |
| **Default value** (`defaultMode`, `defaultValue`) | **Placeholder** (`defaultMode: "option"`, `defaultValue: ""`) | Select **Placeholder** (or **No default** when **Show placeholder option** is off), any authored option by visible label (`defaultMode: "option"`), or **Custom** (`defaultMode: "custom"`). In `option` mode, editing the default option’s submitted value in the **Dropdown options** modal keeps that option selected as default, and removing that option clears the default. | Pre-selects the matching `<option>` when the form loads. |
| **Custom default value** (`defaultValue` when `defaultMode` is `custom`) | Empty | Appears only when you set **Default value** to **Custom**. Accepts a submitted option value, a `%Field%` placeholder, or an `=expression` formula referencing earlier fields. | Pre-selects the option whose normalized submitted value (trimmed, with repeated whitespace collapsed to one space) matches the resolved result, falling back to an exact visible label match if no value matches. |
| **Options** (`options`) | Two rows: `Option 1` (`option-1`) and `Option 2` (`option-2`) | Displays the option count and a **Manage options** button that opens the **Dropdown options** modal. In the modal, you can edit each row’s visible **Label**, unique submitted **Value**, and row **Order**, or remove rows (minimum two rows). Every row requires a non-empty label and a unique normalized submitted value without `<`, `>`, control characters, or percent-encoded codes such as `%20`. | Renders one `<option value="...">` element for each row in the configured order and submits the chosen row’s **Value**. Selecting **Apply** validates every row and trims repeated whitespace before updating the block. |
| **Validation** (`validationRules`) | None (`[]`) | Quick **Required** toggle plus **Manage validation rules** modal supporting up to 20 rules for each field: **Required** (`required`), **Equals another field** (`equals_field`), and **Custom formula** (`custom_formula`). | Checks the submitted value before advancing pages or submitting the form. Selecting **Required** adds `aria-required="true"` to the `<select>` and appends an asterisk (`*`) to the label. |
| **Visibility** (`visibilityCondition`) | Empty | Boolean `=expression` condition in **Show when** referencing earlier fields. | Shows the dropdown only when the condition evaluates to `true`. PressWOW Forms skips validation for hidden fields and omits them from submissions. |
| **Margin** (**Styles** > **Dimensions**) | Theme default | Top and bottom margin only (`top`, `bottom`). | Adds top and bottom margin to the `<label>` field wrapper. |
| **Font size** (**Styles** > **Typography**) | Theme default | Theme font-size presets or a custom CSS size, enabled from the **Typography** panel menu. | Sets the font size on the dropdown wrapper and its `<select>` control. |
| **Additional CSS class(es)** (`className`, **Advanced** panel) | Empty | Optional space-separated CSS class names. | Adds custom CSS classes to the rendered `<label>` field wrapper. |

For formula syntax, placeholder rules, and validation parameters, see [Formulas, validation, and visibility](../formulas-and-validation.md).

## Frontend output and styling

PressWOW Forms renders **Dropdown** as a semantic `<label>` wrapping the label text, a native `<select>` element with `.pwforms-field__control`, and a hidden error container. The following HTML shows the rendered markup for the **Country or region** example with **Show placeholder option** on:

```html
<label class="pwforms-field pwforms-field--dropdown wp-block-pwforms-dropdown">
	<span class="pwforms-field__label">Country or region</span>
	<select class="pwforms-field__control" name="country-or-region" aria-invalid="false" aria-describedby="pwforms-42-1-error-country-or-region">
		<option value="">Select a region</option>
		<option value="ch">Switzerland</option>
		<option value="de">Germany</option>
	</select>
	<div class="pwforms-field__error" id="pwforms-42-1-error-country-or-region" data-pwforms-error-for="country-or-region" hidden></div>
</label>
```

When **Show placeholder option** is on, PressWOW Forms prepends `<option value="">` using your **Placeholder** text (or `Choose an option` if **Placeholder** is empty). Submitting that empty placeholder option counts as an empty value for **Required** validation. When **Show placeholder option** is off and no default is set, the browser selects the first `<option>` by default. If **Show placeholder option** is off and an authored default value matches no option, PressWOW Forms renders a hidden disabled `<option value="" hidden disabled selected data-pwforms-empty-selection></option>` so the browser does not automatically select the first option, and the frontend script clears the selection until the visitor chooses an option.

When **Required** is active, the `<select>` receives `aria-required="true"` and the label includes `<span class="pwforms-field__required" aria-hidden="true">*</span>`. Even when the form uses the **In field** label position, **Dropdown** keeps its visible `<span class="pwforms-field__label">` so the field label remains readable alongside the select menu. When the form uses the **Left** label position, the label and `<select>` appear side by side and stack into one column below `782px`.

PressWOW Forms wraps baseline styles for `.pwforms-field__control` and `select.pwforms-field__control` in `:where()` selectors so theme stylesheets override them at zero specificity without `!important`. The select control uses `appearance: none` with a trailing chevron icon (`background-position` flips to the inline-start side in right-to-left layouts) and reads shared control tokens on `.pwforms-form`, including `--pwforms-control-bg`, `--pwforms-control-color`, `--pwforms-control-border`, `--pwforms-control-radius`, `--pwforms-control-padding`, `--pwforms-control-min-height`, `--pwforms-focus-ring`, and `--pwforms-select-chevron-color`.

For the full list of stable CSS classes and all 40 CSS custom properties, see [Constants, identifiers, and CSS tokens](../developer/constants-identifiers-and-styling.md).

## Limits

The **Dropdown** block enforces these constraints in Gutenberg and on the server:

- **Form Page ancestor:** You can insert **Dropdown** only inside a **Form Page** block (`pwforms/page`).
- **Single selection only:** The rendered `<select>` element does not support the HTML `multiple` attribute. When visitors need to select more than one option, use [Multiple Checkboxes](./multiple-checkboxes.md).
- **Minimum options:** A **Dropdown** block requires at least two options. The **Dropdown options** modal disables the remove button when two options remain and rejects applying fewer than two rows.
- **Option labels and unique values:** Every option requires a non-empty visible label and a unique normalized submitted value (outer whitespace trimmed and internal whitespace collapsed to one space). Incomplete or duplicate options block **Apply** in the modal and block form saves and autosaves with HTTP `400`.
- **Disallowed characters:** Option labels and submitted values cannot contain angle brackets (`<` or `>`), ASCII control characters, or percent-encoded sequences such as `%20`.
- **Default matching:** Custom default formulas can reference only fields that appear earlier in the form. Matching checks normalized submitted option values first and falls back to exact visible labels; use submitted values in custom defaults so selections stay valid if labels change. If the resolved value matches no option, PressWOW Forms selects no option (or leaves the placeholder prompt active when **Show placeholder option** is on).
- **Transforms:** Transforming **Dropdown** to **Radio Buttons** or **Multiple Checkboxes** carries over the field key, label, options, validation rules, and compatible defaults, but does not transfer **Show placeholder option**, **Placeholder**, or a **Show when** visibility condition. Formula defaults do not carry over to **Multiple Checkboxes**.
- **Editor restrictions:** PressWOW Forms disables synced pattern conversion (`reusable`) and raw HTML editing (`html`) on this block.
