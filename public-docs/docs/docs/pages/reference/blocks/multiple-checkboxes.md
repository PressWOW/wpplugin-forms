---
# docs-prior-knowledge: Knows how to edit a form under Forms.
# docs-task: Look up option management, uniqueness rules, frontend output, and limits for the Multiple Checkboxes block (pwforms/multiple-checkboxes).
# docs-goal: Configure multi-select checkbox lists without persistence errors.
# docs-scope: Six-section Gutenberg block reference for pwforms/multiple-checkboxes including option labels, unique submitted values, defaultChecked, validation, visibility, fieldset markup, and limits.
# docs-out-of-scope: Single-choice controls (link to Radio Buttons or Dropdown).
# docs-screenshot: ./images/multiple-checkboxes-editor.png — WordPress 7.2 English UI, light theme, 1280px desktop width, editing the "Form blocks showcase" form with the "Topics of interest" Multiple Checkboxes block selected, showing the block toolbar, Settings panel (Label and Default checkboxes), and collapsed Options, Validation, Visibility, and Advanced panels.
# docs-screenshot: ./images/multiple-checkboxes-frontend.png — WordPress 7.2 default light theme frontend capture, tightly cropped to the rendered "Topics of interest" fieldset with "Editorial design" pre-checked and "WordPress engineering" and "Accessibility" unchecked.
title: Multiple Checkboxes
order: 60
seo:
  description: Gutenberg block reference for the PressWOW Forms Multiple Checkboxes block (pwforms/multiple-checkboxes), including option rules, markup, and limits.
---

## What it does

The **Multiple Checkboxes** block (`pwforms/multiple-checkboxes`) adds a multi-select group of checkboxes to a form so visitors can choose zero, one, or several options at once. Each option pairs a visible label with a submitted value that PressWOW Forms stores as an array when a visitor submits the form.

You can insert `pwforms/multiple-checkboxes` only inside a [Form Page](./form-page.md) (`pwforms/page`) block while editing a reusable form under **Forms**. For single-choice inputs where visitors pick only one option, use [Radio Buttons](./radio-buttons.md) or [Dropdown](./dropdown.md).

## Example

The following screenshots show the same **Topics of interest** field in Gutenberg and on the frontend. In this example, **Editorial design** is checked by default, whereas **WordPress engineering** and **Accessibility** start unchecked.

![Gutenberg editor showing the Form blocks showcase form with the Multiple Checkboxes block selected at the bottom of the canvas, its block toolbar visible, and the Block settings sidebar open to Settings with Label set to Topics of interest, Default: Editorial design checked, Default: WordPress engineering and Default: Accessibility unchecked, and collapsed Options, Validation, Visibility, and Advanced panels](./images/multiple-checkboxes-editor.png)

Gutenberg canvas and **Block** settings sidebar for a **Multiple Checkboxes** block with one option checked by default.

![Rendered frontend fieldset titled Topics of interest displaying three stacked checkboxes: Editorial design checked, WordPress engineering unchecked, and Accessibility unchecked](./images/multiple-checkboxes-frontend.png)

Frontend output rendered as a semantic `<fieldset>` with its legend and stacked checkbox choices.

## In Gutenberg

Open a form under **Forms** in WordPress Admin, then follow these steps to add and configure a **Multiple Checkboxes** block.

1. Inside a **Form Page** block, open the block inserter and select **Multiple Checkboxes**. WordPress inserts the block with the default group label **Options** and one starter row (**Option 1**, value `option-1`).
2. On the canvas, select the group label and enter your field label, or in the **Block** settings sidebar, go to **Settings** > **Label** and enter it there.
3. On the canvas, select each option label and enter the text visitors see next to the checkbox.
4. In the **Block** settings sidebar, expand **Options** and select **Add option** for each additional choice. PressWOW Forms generates a unique starter label and value (such as `Option 2` and `option-2`) for each new row.
5. In the **Options** table, enter a unique submitted **Value** for each row. To reorder or delete choices, select **Move up**, **Move down**, or **Remove option**.
6. In the **Settings** panel, select or clear each **Default: \<option label\>** checkbox to choose which options start checked when the form loads.
7. Optional: Expand **Validation** to require at least one selection or open **Manage validation rules**, or expand **Visibility** to enter a **Show when** condition.

To switch this field to a single-choice control, in the block toolbar, select the **Multiple Checkboxes** icon and select **Radio Buttons** or **Dropdown**. PressWOW Forms keeps the field key, label, validation rules, and option labels and values, and carries the first checked default option over as the single default value.

## Block settings

The following table lists every control in the **Block** settings sidebar for `pwforms/multiple-checkboxes`.

| Setting | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **Label** (`label`) | `Options` | Plain text string editable inline on the canvas or in **Settings** > **Label**. If left empty, PressWOW Forms builds a fallback accessible name from the field key (or `Field`). | Renders inside `<legend class="pwforms-field__label">` and labels the field in submissions and notification emails. |
| **Default: \<option label\>** (`options[].defaultChecked`) | `Off` for each option | Boolean checkbox in **Settings** for every configured option. You can select any number of default options at the same time. | Adds the `checked` attribute to matching `<input type="checkbox">` elements on initial render and populates the field's initial default list. |
| **Options** (`options`) | One option: label `Option 1`, value `option-1`, `defaultChecked` off | Ordered list of at least one option. Edit visible labels on the canvas; edit submitted **Value** fields, reorder rows with **Move up** and **Move down**, remove rows with **Remove option**, or append rows with **Add option** in the **Options** panel. Every row requires a non-empty label and a non-empty unique normalized value. | Defines the rendered checkboxes, their display order, and the exact string values accepted and stored on submission. |
| **Validation** (`validationRules`) | `[]` (no rules) | Toggle **Required** or select **Manage validation rules** to configure up to 20 rules. Supports three built-in rule types: **Required** (`required`), **Equals another field** (`equals_field`), and **Custom formula** (`custom_formula`). | Validates the selected value list in the browser and on the server. When **Required** is active, adds `aria-required="true"` to the `<fieldset>` and appends a visual `*` marker (`.pwforms-field__required`) to the `<legend>`. |
| **Visibility** (`visibilityCondition`) | `Empty` (always visible) | Condition expression entered in **Show when** under **Visibility**, referencing earlier fields in the form. | Shows or hides the entire checkbox group dynamically based on earlier answers. PressWOW Forms excludes hidden fields from validation and submission. |
| **Margin** (top and bottom) | Theme default | Top and bottom spacing controls on the **Styles** tab (`spacing.margin` for top and bottom only). | Applies top and bottom outer margin to the rendered `<fieldset>` wrapper. |
| **Font size** | Inherited from theme | Typography **Font size** control on the **Styles** tab (available from the **Typography** options menu). | Sets the font size on the `<fieldset>` wrapper, inherited by the legend and checkbox labels. |
| **Additional CSS class(es)** (`className`, **Advanced** panel) | Empty | Optional space-separated CSS class names. | Adds custom CSS classes to the rendered `<fieldset>` wrapper. |

For complete validation rule parameters, formula functions, and **Show when** condition syntax, see [Formulas, validation, and visibility](../formulas-and-validation.md).

## Frontend output and styling

On the frontend, `pwforms/multiple-checkboxes` renders a semantic `<fieldset>` element containing a `<legend>`, a choices grid, and a hidden error container. The following HTML shows the rendered markup for the **Topics of interest** example with one option shown (additional options repeat the `<label class="pwforms-field__choice">` element):

```html
<fieldset class="pwforms-field pwforms-field--multiple-checkboxes wp-block-pwforms-multiple-checkboxes" aria-invalid="false" aria-describedby="pwforms-42-1-error-topics-of-interest">
	<legend class="pwforms-field__label">Topics of interest</legend>
	<div class="pwforms-field__choices">
		<label class="pwforms-field__choice">
			<input type="checkbox" name="topics-of-interest[]" value="editorial-design" checked="checked" />
			<span>Editorial design</span>
		</label>
	</div>
	<div class="pwforms-field__error" id="pwforms-42-1-error-topics-of-interest" data-pwforms-error-for="topics-of-interest" hidden></div>
</fieldset>
```

Each checkbox uses the array field name `<fieldKey>[]`. When a visitor submits the form, PressWOW Forms stores the checked options as an ordered list of submitted string values, or an empty list `[]` if the visitor checks no options. Server-side validation rejects unlisted, empty, or duplicate values for the field.

PressWOW Forms wraps baseline visual rules for `<fieldset>` containers and browser checkbox inputs in `:where()` selectors so theme stylesheets override them at zero specificity without `!important`. Customize appearance through these CSS custom properties:

- **Group container tokens:** `--pwforms-group-gap` (`0.625rem`), `--pwforms-group-border` (`1px solid var(--pwforms-control-border-color)`), `--pwforms-group-radius` (`var(--pwforms-control-radius)`), `--pwforms-group-padding` (`0.875rem 1rem`), and `--pwforms-group-bg` (`transparent`).
- **Choice row and input tokens:** `--pwforms-choice-gap` (`0.625rem`), `--pwforms-choice-control-size` (`1rem`), and `--pwforms-accent` (controls checkbox `accent-color` and keyboard focus outlines).

When the form or a wrapping **Form Columns** block uses the **Left** label position, the `<fieldset>` has no border or padding, `<legend class="pwforms-field__label">` renders in the left column, and `.pwforms-field__choices` renders in the right column. Below `782px`, the legend stacks above the choices.

For the full list of 40 CSS custom properties and stable class names, see [Constants, identifiers, and CSS tokens](../developer/constants-identifiers-and-styling.md).

## Limits

The **Multiple Checkboxes** block has the following constraints:

- **Parent block:** You can insert `pwforms/multiple-checkboxes` only inside a **Form Page** (`pwforms/page`) block.
- **Minimum options:** Every **Multiple Checkboxes** block requires at least one option. The **Remove option** button stays disabled when only one option remains.
- **Labels and unique values:** Every option must have a non-empty visible label and a non-empty submitted value. PressWOW Forms trims outer whitespace and collapses internal whitespace runs into a single space before checking uniqueness. If any row has an empty label, an empty value, or a duplicate normalized value, Gutenberg locks form saving and shows an error notice, and the REST API rejects the save with HTTP `400`.
- **Disallowed characters:** Option labels and submitted values cannot contain angle brackets (`<` or `>`), ASCII control characters, or percent-encoded sequences such as `%20`.
- **Default values:** Unlike [Radio Buttons](./radio-buttons.md) and [Dropdown](./dropdown.md), **Multiple Checkboxes** uses a checkbox for each option (`defaultChecked`) for defaults and does not have a custom formula default field.
- **Reuse and HTML editing:** You cannot convert the block into a synced pattern, and Gutenberg's **Edit as HTML** mode is disabled.
- **Validation rules:** Each field supports up to 20 validation rules using `required`, `equals_field`, and `custom_formula`. Text length, numeric range, and date or time rules do not apply to checkbox groups.
