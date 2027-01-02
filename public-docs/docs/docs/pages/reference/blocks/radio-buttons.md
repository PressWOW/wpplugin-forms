---
# docs-prior-knowledge: Knows how to edit a form under Forms.
# docs-task: Look up option management, default selection modes, frontend output, and limits for the Radio Buttons block (pwforms/radio-buttons).
# docs-goal: Configure single-choice radio button groups with static or formula-driven defaults accurately.
# docs-scope: Six-section Gutenberg block reference for pwforms/radio-buttons including options, option vs formula default mode, uniqueness rules, validation, visibility, fieldset markup, and limits.
# docs-out-of-scope: Compact select menus (link to Dropdown).
# docs-screenshot: ./images/radio-buttons-editor.png — WordPress 7.2 English UI, light theme, 1440px viewport, Forms editor with "Form blocks showcase" form, Radio Buttons block "Preferred plan" selected showing "Starter", "Standard" (default), and "Enterprise" options, block toolbar, and Block settings sidebar (Settings tab with Label, Default value, Options, Validation, Visibility, and Advanced panels).
# docs-screenshot: ./images/radio-buttons-frontend.png — WordPress 7.2 English UI, light theme, cropped frontend render of the "Preferred plan" Radio Buttons fieldset with "Starter", "Standard" (selected), and "Enterprise" radio choices.
title: Radio Buttons
order: 70
seo:
  description: Gutenberg block reference for the PressWOW Forms Radio Buttons block (pwforms/radio-buttons), including options, defaults, markup, and limits.
---

## What it does

The **Radio Buttons** block (`pwforms/radio-buttons`) displays a vertical list of visible options where visitors can select one choice. You can insert it only inside a **Form Page** block (`pwforms/page`) when editing a reusable form under **Forms**.

When visitors need to compare all choices at a glance, use **Radio Buttons**. For a compact select menu, see [Dropdown](./dropdown.md). When visitors need to select more than one option, see [Multiple Checkboxes](./multiple-checkboxes.md).

## Example

The following Gutenberg editor view shows a selected **Radio Buttons** block labeled **Preferred plan** with three options (**Starter**, **Standard** pre-selected, and **Enterprise**), the block toolbar at the top of the block, and the **Block** settings sidebar on the right.

![Gutenberg form editor showing the selected Radio Buttons block labeled Preferred plan with Starter, Standard selected, and Enterprise options, the block toolbar, and the Block settings sidebar showing Label, Default value set to Standard, and collapsed Options, Validation, Visibility, and Advanced panels](./images/radio-buttons-editor.png)

On the frontend, PressWOW Forms renders the same block as a bordered `<fieldset>` with **Preferred plan** as the `<legend>` and the three stacked radio controls underneath.

![Rendered frontend Radio Buttons fieldset with Preferred plan as the legend and three vertically stacked radio choices, with Standard selected](./images/radio-buttons-frontend.png)

## In Gutenberg

Follow these steps to add and configure a **Radio Buttons** block inside a reusable form.

1. Under **Forms**, open a form and place the cursor inside a **Form Page** block.
2. Open the block inserter and select **Radio Buttons**. Gutenberg adds a group labeled **Choose one** with two starter options (`Option 1` and `Option 2`).
3. On the canvas, select the legend text to rename the group label, or in the **Block** settings sidebar under **Settings** > **Label**, enter the label.
4. On the canvas, select each option label to change the text visitors see.
5. In the **Block** settings sidebar, open **Options** to edit each option’s submitted **Value**, reorder choices with **Move up** and **Move down**, delete a choice with **Remove option**, or select **Add option** to append a new row.
6. Under **Settings**, open **Default value** and select **No default**, one of the listed options, or **Custom** to enter a submitted option value, a `%Field%` placeholder, or an `=expression` formula in **Custom default value**.
7. Optional: Open **Validation** to select **Required** or **Manage validation rules**, or open **Visibility** to enter a **Show when** condition.
8. Optional: To switch to another choice control without retyping your options, in the block toolbar, select the **Radio Buttons** icon and transform the block to **Dropdown** or **Multiple Checkboxes**.
9. Select **Save** to save your form.

## Block settings

The following table lists every setting and block support available for **Radio Buttons** in the **Block** settings sidebar.

| Setting | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **Label** (`label`) | `Choose one` | Plain text string; editable inline on the canvas or in the **Settings** panel. | Renders as the `<legend>` text for the radio group and labels the field in submissions. If left blank, PressWOW Forms adds an `aria-label` derived from the field key. |
| **Default value** (`defaultMode`, `defaultValue`) | **No default** (`defaultMode: "option"`, `defaultValue: ""`) | Select **No default**, any authored option by visible label (`defaultMode: "option"`), or **Custom** (`defaultMode: "custom"`). In `option` mode, editing the selected option’s submitted value keeps the default linked unless the new value collides with another option, and removing that option resets the default to **No default**. | Pre-selects the matching radio option when the form loads. Leaving the default empty pre-selects no option. |
| **Custom default value** (`defaultValue` when `defaultMode` is `custom`) | Empty | Appears only when you set **Default value** to **Custom**. Accepts a submitted option value, a `%Field%` placeholder, or an `=expression` formula referencing earlier fields. | Pre-selects the option whose normalized submitted value (trimmed, with repeated whitespace collapsed to one space) matches the resolved result, falling back to an exact visible label match if no value matches. If nothing matches, PressWOW Forms pre-selects no option. |
| **Options** (`options`) | Two rows: `Option 1` (`option-1`) and `Option 2` (`option-2`) | Ordered list of rows with a visible **Label** (edited on the canvas) and a submitted **Value** (edited in **Options**). Minimum two rows. Every row requires a non-empty label and a unique normalized submitted value without `<`, `>`, control characters, or percent-encoded codes such as `%20`. Supports **Add option**, **Move up**, **Move down**, and **Remove option**. | Renders one `<input type="radio">` for each row in the configured order and submits the chosen row’s **Value**. When a block has invalid or duplicated rows, Gutenberg opens **Options** automatically on selection, shows inline errors, and blocks saving. |
| **Validation** (`validationRules`) | None (`[]`) | Quick **Required** toggle plus **Manage validation rules** modal supporting up to 20 rules for each field: **Required** (`required`), **Equals another field** (`equals_field`), and **Custom formula** (`custom_formula`). | Checks the submitted value before advancing pages or submitting the form. Selecting **Required** adds `aria-required="true"` and an asterisk (`*`) to the legend. |
| **Visibility** (`visibilityCondition`) | Empty | Boolean `=expression` condition in **Show when** referencing earlier fields. | Shows the radio group only when the condition evaluates to `true`. PressWOW Forms skips validation for hidden groups and omits them from submissions. |
| **Margin** (**Styles** > **Dimensions**) | Theme default | Top and bottom margin only (`top`, `bottom`). | Adds top and bottom margin to the `<fieldset>` wrapper. |
| **Font size** (**Styles** > **Typography**) | Theme default | Theme font-size presets or a custom CSS size, enabled from the **Typography** panel menu. | Sets the font size on the radio group wrapper. |
| **Additional CSS class(es)** (`className`, **Advanced** panel) | Empty | Optional space-separated CSS class names. | Adds custom CSS classes to the rendered `<fieldset>` wrapper. |

For formula syntax, placeholder rules, and validation parameters, see [Formulas, validation, and visibility](../formulas-and-validation.md).

## Frontend output and styling

PressWOW Forms renders **Radio Buttons** as a semantic `<fieldset>` so screen readers announce the group label alongside each choice:

```html
<fieldset class="pwforms-field pwforms-field--radio-buttons wp-block-pwforms-radio-buttons" aria-invalid="false" aria-describedby="pwforms-42-1-error-preferred-plan">
	<legend class="pwforms-field__label">Preferred plan</legend>
	<div class="pwforms-field__choices">
		<label class="pwforms-field__choice"><input type="radio" name="preferred-plan" value="starter" /><span>Starter</span></label>
		<label class="pwforms-field__choice"><input type="radio" name="preferred-plan" value="standard" checked="checked" /><span>Standard</span></label>
		<label class="pwforms-field__choice"><input type="radio" name="preferred-plan" value="enterprise" /><span>Enterprise</span></label>
	</div>
	<div class="pwforms-field__error" id="pwforms-42-1-error-preferred-plan" data-pwforms-error-for="preferred-plan" hidden></div>
</fieldset>
```

When **Required** is active, the `<fieldset>` receives `aria-required="true"` and the `<legend>` includes `<span class="pwforms-field__required" aria-hidden="true">*</span>`. When validation fails, the `<fieldset>` switches to `aria-invalid="true"` and its border uses `--pwforms-error-color`.

PressWOW Forms wraps baseline styles for `.pwforms-field--radio-buttons` and its `<input type="radio">` controls in `:where()` selectors so theme stylesheets override them at zero specificity without `!important`. You can adjust spacing, container framing, and radio accent color with these CSS custom properties on `.pwforms-form`:

- **Group container:** `--pwforms-group-gap`, `--pwforms-group-border`, `--pwforms-group-radius`, `--pwforms-group-padding`, and `--pwforms-group-bg`
- **Individual choices:** `--pwforms-choice-gap`, `--pwforms-choice-control-size`, and `--pwforms-accent`

When the form or a surrounding **Form Columns** section uses the **Left** label position, PressWOW Forms removes the fieldset border and background, places the `<legend>` in the label column, and places `.pwforms-field__choices` in the control column. At viewport widths under `782px`, the layout stacks into one column.

For the full list of stable CSS classes and all 40 CSS custom properties, see [Constants, identifiers, and CSS tokens](../developer/constants-identifiers-and-styling.md).

## Limits

The **Radio Buttons** block enforces these constraints in Gutenberg and on the server:

- **Form Page ancestor:** You can insert **Radio Buttons** only inside a **Form Page** block (`pwforms/page`).
- **Minimum options:** A **Radio Buttons** block must have at least two options. Gutenberg disables **Remove option** when two options remain.
- **Single selection:** Visitors can select one option at a time. Once a visitor selects a radio button, the browser does not let them deselect it without resetting the form. When visitors need multiple choices or the ability to clear a selection, use [Multiple Checkboxes](./multiple-checkboxes.md).
- **Option labels and values:** Every option requires a non-empty visible label and a unique normalized submitted value. PressWOW Forms rejects angle brackets (`<`, `>`), control characters, and percent-encoded codes such as `%20`. Incomplete or duplicate rows block form saves and autosaves with HTTP `400`.
- **Default matching:** Custom default formulas can reference only fields that appear earlier in the form. Matching checks normalized submitted option values first and falls back to exact visible labels; use submitted values in custom defaults so default selections still match if labels change. If the resolved value matches no option, PressWOW Forms pre-selects no option.
- **Transforms:** Transforming **Radio Buttons** to **Dropdown** or **Multiple Checkboxes** carries over the field key, label, options, validation rules, and compatible defaults, but does not transfer a **Show when** visibility condition. Formula defaults do not carry over to **Multiple Checkboxes**.
- **Editor restrictions:** PressWOW Forms disables synced pattern conversion (`reusable`) and raw HTML editing (`html`) on this block.
