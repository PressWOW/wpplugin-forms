---
# docs-prior-knowledge: Knows how to edit a form under Forms.
# docs-task: Look up every setting, frontend output detail, and limit for the Textarea block (pwforms/textarea).
# docs-goal: Configure multi-line text inputs with labels, defaults, semantic purpose, validation, and visibility accurately.
# docs-scope: Six-section Gutenberg block reference for pwforms/textarea.
# docs-out-of-scope: Complete validation rule catalog (link to Formulas, validation, and visibility).
# docs-screenshot: ./images/textarea-editor.png | WordPress Admin > Forms > Form blocks showcase (Gutenberg block editor) | WordPress 7.2 en_US light theme, 1440px, cropped to the selected Textarea block (Project notes) with its block toolbar and Block settings sidebar showing Label, Input purpose (Message), Placeholder, and Default value.
# docs-screenshot: ./images/textarea-frontend.png | Frontend view of the Form blocks showcase form | WordPress 7.2 en_US light theme, cropped to the rendered Project notes Textarea field displaying its label, placeholder text, and vertical resize handle.
title: Textarea
order: 40
seo:
  description: Gutenberg block reference for the PressWOW Forms Textarea block (pwforms/textarea), including settings, semantic purpose, frontend markup, and limits.
---

## What it does

The **Textarea** block (`pwforms/textarea`) collects multi-line plain text such as messages, comments, or project notes. You can insert it inside a **Form Page** (`pwforms/page`) block in the **Forms** editor.

## Example

The following Gutenberg editor view shows a selected **Textarea** block labeled **Project notes** inside a form. The block toolbar includes the block transform switcher and reordering controls, and the **Block** settings sidebar displays **Label**, **Input purpose** set to **Message**, **Placeholder**, and **Default value**.

![Gutenberg editor on the Form blocks showcase form with the Textarea block selected, showing the Project notes label and placeholder text on the canvas, the block toolbar, and the Block settings sidebar with Label set to Project notes, Input purpose set to Message, Placeholder set to Share your timeline and goals., and Default value.](./images/textarea-editor.png)

On the frontend, the block renders a labeled multi-line `<textarea>` control with placeholder text and a vertical resize handle styled by your active theme.

![Frontend view of the rendered Project notes Textarea field displaying the Project notes label, a multi-line input area containing the Share your timeline and goals. placeholder, and a bottom-right vertical resize handle.](./images/textarea-frontend.png)

## In Gutenberg

Follow these steps to add and configure a **Textarea** block in Gutenberg.

1. Open a form under **Forms**, place the cursor inside a **Form Page** block, and select **Textarea** from the **Forms** category in the block inserter. Gutenberg inserts a multi-line field with the default label **Message**.
2. Select the label on the canvas, or under **Block** > **Settings**, enter a **Label**.
3. Optional: Under **Settings**, enter hint text in **Placeholder**, or in **Default value**, enter a static value or formula to pre-fill the field. When **Default value** is not empty, the editor canvas displays the default value instead of the placeholder, and you can edit it directly on the canvas.
4. Optional: Under **Settings**, select an **Input purpose** (**Use field default**, **Message**, or **No semantic purpose**) to declare whether the field carries message content or neutral text in schema metadata.
5. Optional: Under **Validation**, select **Required** or select **Manage validation rules** to add length checks, field comparisons, or custom formulas.
6. Optional: Under **Visibility**, enter a **Show when** condition to display the block only when earlier fields match your rule.
7. Select **Save** or **Publish** to update the form.

To convert a **Textarea** block to a single-line **Textfield** (or a **Textfield** to a **Textarea**), select the block icon on the left side of the block toolbar and select the target block. PressWOW Forms keeps your label, placeholder, default value, and visibility rule, and reconciles validation rules and **Input purpose** for the new block type.

## Block settings

The following table lists every sidebar control, block support, and stored attribute for `pwforms/textarea`.

| Setting | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **Label** (`label`, **Settings**) | `Message` | Plain-text string (rich text formatting is disabled). Editable on the canvas or in the sidebar. | Sets the visible field label. When the active label position is **In field**, moves the label to screen-reader text and displays it as the HTML `placeholder` attribute instead. |
| **Input purpose** (`semanticPurpose`, **Settings**) | `""` (shown as **Use field default**, effective purpose `message`) | String: `inherit` (**Use field default**), `none` (**No semantic purpose**), or `message` (**Message**). Both `""` and `inherit` resolve to `message`. Labels do not change the effective purpose. | Marks the field as message content (`message`) or neutral text (`none`) in schema semantic policy metadata. Does not add an HTML `autocomplete` attribute. |
| **Placeholder** (`placeholder`, **Settings**) | `""` (Empty) | Plain-text string. Ignored on the frontend when the form or **Form Columns** sets label position to **In field**. | Displays hint text inside the empty `<textarea>` control when the label position is **Left** or **Top**. |
| **Default value** (`defaultValue`, **Settings**) | `""` (Empty) | Static string, field placeholder, or formula expression (`=expression`). Uses the formula picker (`[/]`) to reference earlier fields. | Pre-fills the `<textarea>` on render. When set, the Gutenberg canvas shows the default value instead of the placeholder, and you can edit it directly on the canvas. |
| **Required** (`validationRules`, **Validation**) | Off (`false`) | Boolean toggle that adds or removes the `required` validation rule. Disabled when the field already has 20 rules and `required` is not one of them. | Requires a non-empty value before the visitor can advance or submit, adds `aria-required="true"`, and displays a `*` marker next to the label. |
| **Manage validation rules** (`validationRules`, **Validation**) | `[]` (Empty; no mandatory rules) | Opens the **Validation rules** modal. Supports `required` (**Required**), `minimum_length` (**Minimum length**, 0 to 100,000 characters), `maximum_length` (**Maximum length**, 0 to 100,000 characters), `equals_field` (**Equals another field**), and repeatable `custom_formula` (**Custom formula**), up to 20 rules for each field. | Validates submitted input on the frontend and server and displays custom plain-text error messages (up to 500 characters each). For complete rule and formula syntax, read about [Formulas, validation, and visibility](../formulas-and-validation.md). |
| **Show when** (`visibilityCondition`, **Visibility**) | `""` (Empty; always shown) | Conditional formula expression referencing fields that appear earlier in the form. | Shows the **Textarea** block only when the condition evaluates to true; PressWOW Forms skips hidden fields during validation and submission. |
| **Margin** (`style.spacing.margin`, **Styles** tab) | Theme default | Top and bottom margin block support (`margin: ["top", "bottom"]`). This block does not support left and right margins. | Adds top and bottom outer spacing to the field wrapper. |
| **Font size** (`style.typography.fontSize` / `fontSize`, **Styles** tab) | Theme default | Typography font-size support (hidden in the **Styles** tab until added from the Typography options menu). | Sets the font size on the field wrapper, which the `<textarea>` inherits through `font: inherit`. |
| **Additional CSS class(es)** (`className`, **Advanced** panel) | `""` (Empty) | Optional space-separated CSS class names. | Adds custom CSS classes to the rendered field wrapper. |
| **Field key** (`fieldKey`, managed automatically) | `""` (derived from **Label** when empty) | Sanitized key string managed automatically by PressWOW Forms. | Sets the HTML `name` attribute, submission storage key, and `%fieldKey%` placeholder identifier. |

## Frontend output and styling

On the frontend, `pwforms/textarea` renders a semantic `<textarea>` inside a `<label>` wrapper:

```html
<label class="pwforms-field pwforms-field--textarea wp-block-pwforms-textarea">
  <span class="pwforms-field__label">Project notes</span>
  <textarea
    class="pwforms-field__control"
    name="project-notes"
    placeholder="Share your timeline and goals."
    aria-invalid="false"
    aria-describedby="pwforms-42-1-error-project-notes"
  ></textarea>
  <div
    class="pwforms-field__error"
    id="pwforms-42-1-error-project-notes"
    data-pwforms-error-for="project-notes"
    hidden
  ></div>
</label>
```

The rendered markup includes these styling and accessibility details:

- **Wrapper and control classes:** The outer `<label>` has `.pwforms-field` and `.pwforms-field--textarea`, and the input element has `.pwforms-field__control`. Plugin defaults use `:where(.pwforms-field__control)` and `:where(textarea.pwforms-field__control)` so theme CSS overrides them at zero specificity.
- **Minimum height and resizing:** `textarea.pwforms-field__control` sets `min-height: var(--pwforms-textarea-min-height)` (default `7rem`) and `resize: vertical`. The control inherits theme typography through `font: inherit` and uses the shared `--pwforms-control-*` tokens for background, color, border, radius, and padding.
- **In-field label position:** When the form or parent **Form Columns** uses the **In field** label position, `.pwforms-field__label` also receives `.pwforms-field__label--screen-reader` and the label text replaces the `placeholder` attribute on `<textarea>`.
- **Blank-label accessible naming:** If you leave **Label** empty, PressWOW Forms adds an `aria-label` attribute to `<textarea>` built from the field key (replacing hyphens and underscores with spaces), or `Field` if no key text is available.
- **Required and error states:** When the `required` rule is active, `<textarea>` receives `aria-required="true"` and the label displays `<span class="pwforms-field__required" aria-hidden="true">*</span>`. Validation messages render inside `.pwforms-field__error`, linked to the control through `aria-describedby`.

For the complete list of CSS custom properties and stable classes, read about [Constants, identifiers, and CSS tokens](../developer/constants-identifiers-and-styling.md). For theme customization examples, read about [Style forms in your theme](../../guides/style-forms-in-your-theme.md).

## Limits

The **Textarea** block has the following constraints:

- **Form Page ancestor required:** `pwforms/textarea` must be inside a **Form Page** (`pwforms/page`) block in the **Forms** editor. You cannot insert it directly on a post, page, or template.
- **Limited Input purpose choices:** **Input purpose** (`semanticPurpose`) accepts only `inherit` (**Use field default**), `none` (**No semantic purpose**), or `message` (**Message**). It never emits an HTML `autocomplete` attribute on `<textarea>`.
- **Plain-text submissions only:** PressWOW Forms sanitizes submitted values as plain text (`sanitize_textarea_field()`), preserving line breaks and stripping HTML tags. Visitors cannot submit formatted rich text.
- **Not reusable:** `supports.reusable` is `false`, so you cannot convert a single **Textarea** block into a synced pattern.
- **No HTML editing:** `supports.html` is `false`, so Gutenberg disables **Edit as HTML** for this block.
- **Validation rule cap:** Each **Textarea** block supports up to 20 validation rules (`required`, `minimum_length`, `maximum_length`, `equals_field`, and `custom_formula`).
