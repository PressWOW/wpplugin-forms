---
# docs-prior-knowledge: Knows how to edit a form under Forms.
# docs-task: Look up every setting, submitted value behavior, frontend output detail, and limit for the Single Checkbox block (pwforms/single-checkbox).
# docs-goal: Configure single yes/no or consent checkboxes accurately.
# docs-scope: Six-section Gutenberg block reference for pwforms/single-checkbox including label, value normalization to yes, defaultChecked, validation, visibility, markup, and limits.
# docs-out-of-scope: Multi-option checkbox groups (link to Multiple Checkboxes).
# docs-screenshot: ./images/single-checkbox-editor.png | WordPress Admin > Forms > Form blocks showcase (Gutenberg block editor) | WordPress 7.2 en_US light theme, 1440px, cropped to the selected Single Checkbox block (Send me quarterly product updates) with its block toolbar and Block settings sidebar showing Settings (Label, Checked by default off), Checkbox (Value set to yes), Validation, and Visibility.
# docs-screenshot: ./images/single-checkbox-frontend.png | Frontend view of the Form blocks showcase form | WordPress 7.2 en_US light theme, cropped to the rendered Single Checkbox field showing an unchecked box beside the Send me quarterly product updates label.
title: Single Checkbox
order: 50
seo:
  description: Gutenberg block reference for the PressWOW Forms Single Checkbox block (pwforms/single-checkbox), including submitted values, settings, markup, and limits.
---

## What it does

The **Single Checkbox** block (`pwforms/single-checkbox`) collects a single yes/no choice or consent confirmation, such as agreeing to terms or opting in to product updates. You can insert it inside a **Form Page** (`pwforms/page`) block in the **Forms** editor.

## Example

The following Gutenberg editor view shows a selected **Single Checkbox** block labeled **Send me quarterly product updates** inside a form. The **Block** settings sidebar displays **Label** and **Checked by default** under **Settings**, **Value** set to `yes` under **Checkbox**, and collapsed **Validation** and **Visibility** panels.

![Gutenberg editor on the Form blocks showcase form with the Single Checkbox block selected, showing the Send me quarterly product updates checkbox on the canvas, the block toolbar, and the Block settings sidebar with Label set to Send me quarterly product updates, Checked by default turned off, Value set to yes, and collapsed Validation and Visibility panels.](./images/single-checkbox-editor.png)

On the frontend, the block renders a native `<input type="checkbox">` aligned beside its label text.

![Frontend view of the rendered Single Checkbox field showing an unselected checkbox aligned to the left of the Send me quarterly product updates label.](./images/single-checkbox-frontend.png)

## In Gutenberg

Follow these steps to add and configure a **Single Checkbox** block in Gutenberg.

1. Under **Forms**, open a form and place the cursor inside a **Form Page** block.
2. In the block inserter, under **Forms**, select **Single Checkbox**. Gutenberg inserts an unselected checkbox with the default label **I agree**.
3. On the canvas, select the label text and enter a label, or under **Block** > **Settings**, enter a **Label**.
4. Optional: Under **Settings**, select **Checked by default** to pre-select the checkbox when the form loads. The checkbox preview on the editor canvas is read-only, so change its initial state with this toggle.
5. Optional: Under **Checkbox**, enter a custom **Value** to store when visitors select the checkbox. If you leave **Value** blank or enter only spaces, PressWOW Forms resets it to `yes`.
6. Optional: Under **Validation**, select **Required** to require consent before continuing, or select **Manage validation rules** to add a field comparison or custom formula.
7. Optional: Under **Visibility**, enter a **Show when** condition to display the checkbox only when earlier fields match your rule.
8. Select **Save** or **Publish** to update the form.

## Block settings

The following table lists every sidebar control, block support, and stored attribute for `pwforms/single-checkbox`.

| Setting | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **Label** (`label`, **Settings**) | `I agree` | Plain-text string (rich text formatting is disabled). Editable on the canvas or in the sidebar. | Sets the visible label beside the checkbox. Form label-position settings (**Left**, **Top**, or **In field**) do not move or hide this label. |
| **Checked by default** (`defaultChecked`, **Settings**) | Off (`false`) | Boolean toggle. | Renders the checkbox as selected when the form loads and sets its initial formula and visibility value to **Value** instead of an empty string. |
| **Value** (`value`, **Checkbox**) | `yes` | Plain-text string. Blank or whitespace-only input normalizes back to `yes` in the editor and on the server. | Sets the HTML `value` attribute and the exact string stored in submissions, placeholders, and actions when a visitor selects the checkbox. |
| **Required** (`validationRules`, **Validation**) | Off (`false`) | Boolean toggle that adds or removes the `required` validation rule. Disabled when the field already has 20 rules and `required` is not one of them. | Requires the visitor to select the checkbox before advancing or submitting, adds `aria-required="true"`, and displays a `*` marker next to the label. |
| **Manage validation rules** (`validationRules`, **Validation**) | `[]` (Empty; no mandatory rules) | Opens the **Validation rules** modal. Supports `required` (**Required**), `equals_field` (**Equals another field**), and repeatable `custom_formula` (**Custom formula**), up to 20 rules for each field. | Validates the submitted value on the frontend and server and displays custom plain-text error messages (up to 500 characters each). For complete rule and formula syntax, read about [Formulas, validation, and visibility](../formulas-and-validation.md). |
| **Show when** (`visibilityCondition`, **Visibility**) | `""` (Empty; always shown) | Conditional formula expression referencing fields that appear earlier in the form. | Shows the **Single Checkbox** block only when the condition evaluates to true. PressWOW Forms skips hidden fields during validation and submission. |
| **Margin** (`style.spacing.margin`, **Styles** tab) | Theme default | Top and bottom margin block support (`margin: ["top", "bottom"]`). This block does not support left and right margins. | Adds top and bottom outer spacing to the field wrapper. |
| **Font size** (`style.typography.fontSize` / `fontSize`, **Styles** tab) | Theme default | Typography font-size support (hidden in the **Styles** tab until added from the Typography options menu). | Sets the font size on the field wrapper and its label text. |
| **Additional CSS class(es)** (`className`, **Advanced** panel) | `""` (Empty) | Optional space-separated CSS class names. | Adds custom CSS classes to the rendered field wrapper. |
| **Field key** (`fieldKey`, managed automatically) | `""` (derived from **Label** when empty) | Sanitized key string managed automatically by PressWOW Forms. | Sets the HTML `name` attribute, submission storage key, and `%fieldKey%` placeholder identifier. |

## Frontend output and styling

On the frontend, `pwforms/single-checkbox` renders a native `<input type="checkbox">` and label text inside a `<label>` wrapper:

```html
<label class="pwforms-field pwforms-field--single-checkbox wp-block-pwforms-single-checkbox">
  <input
    type="checkbox"
    name="send-me-quarterly-product-updates"
    value="yes"
    aria-invalid="false"
    aria-describedby="pwforms-42-1-error-send-me-quarterly-product-updates"
  />
  <span class="pwforms-field__label">Send me quarterly product updates</span>
  <div
    class="pwforms-field__error"
    id="pwforms-42-1-error-send-me-quarterly-product-updates"
    data-pwforms-error-for="send-me-quarterly-product-updates"
    hidden
  ></div>
</label>
```

The rendered markup and submission handling follow these rules:

- **Wrapper and grid layout:** The outer `<label>` has the `.pwforms-field` and `.pwforms-field--single-checkbox` classes. It uses a two-column grid (`auto minmax(0, 1fr)`) with `gap: var(--pwforms-choice-gap)` (default `0.625rem`) so the checkbox stays aligned beside its label regardless of the form’s **Left**, **Top**, or **In field** label position.
- **Checkbox sizing and colors:** The `<input type="checkbox">` uses `--pwforms-choice-control-size` (default `1rem`) for width and height and `accent-color: var(--pwforms-accent)` inside a zero-specificity `:where(...)` rule so theme styles override it cleanly. Keyboard focus uses `--pwforms-focus-width`, `--pwforms-focus-color`, and `--pwforms-focus-offset`.
- **Blank-label accessible naming:** If you leave **Label** empty, PressWOW Forms adds an `aria-label` attribute to `<input type="checkbox">` built from the field key (replacing hyphens and underscores with spaces), or `Field` if no key text is available.
- **Submitted values:** When a visitor selects the checkbox, PressWOW Forms stores the configured **Value** (default `yes`). When a visitor leaves the checkbox cleared, PressWOW Forms stores an empty string (`""`). Server validation rejects any non-empty submitted value that does not match the configured **Value**.
- **Required and error states:** When the `required` rule is active, `<input type="checkbox">` receives `aria-required="true"` and `<span class="pwforms-field__label">` displays `<span class="pwforms-field__required" aria-hidden="true">*</span>`. Validation messages render in `.pwforms-field__error` spanning both grid columns under the label and linked through `aria-describedby`.

For the complete list of CSS custom properties and stable classes, read about [Constants, identifiers, and CSS tokens](../developer/constants-identifiers-and-styling.md). For theme customization examples, read about [Style forms in your theme](../../guides/style-forms-in-your-theme.md).

## Limits

The **Single Checkbox** block has the following constraints:

- **Form Page ancestor required:** `pwforms/single-checkbox` must be inside a **Form Page** (`pwforms/page`) block in the **Forms** editor. You cannot insert it directly on a post, page, or template.
- **Single option only:** This block collects one boolean or consent choice and does not transform into other choice blocks. For multi-option checkbox lists, use [Multiple Checkboxes](./multiple-checkboxes.md).
- **Non-empty value normalization:** Leaving **Value** blank or entering only spaces always resets the stored value to `yes` in the editor and on the server.
- **Not reusable:** `supports.reusable` is `false`, so you cannot convert a **Single Checkbox** block into a synced pattern.
- **No HTML editing:** `supports.html` is `false`, so Gutenberg disables **Edit as HTML** for this block.
- **Validation rule cap:** Each **Single Checkbox** block supports up to 20 validation rules (`required`, `equals_field`, and `custom_formula`).
