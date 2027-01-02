---
# docs-prior-knowledge: Knows how to edit a form under Forms.
# docs-task: Look up layout, spacing, allowed child blocks, frontend output, and limits for the Form Buttons block (pwforms/buttons).
# docs-goal: Group and align form action buttons inside a Form Page accurately.
# docs-scope: Six-section Gutenberg block reference for pwforms/buttons including flex layout, blockGap, margin, anchor supports, pwforms/button-only child rule, markup, and limits.
# docs-out-of-scope: Individual button actions and visual styling (link to Form Button).
# docs-screenshot: ./images/form-buttons-editor.png | WordPress Admin > Forms > Form blocks showcase (Gutenberg block editor) | WordPress 7.2 en_US light theme, 1280px, cropped to the editor canvas and Block settings sidebar with Form Buttons selected, showing the Submit and Reset buttons on the canvas and the Buttons panel with Previous, Next, and Submit controls.
# docs-screenshot: ./images/form-buttons-frontend.png | Frontend view of the Form blocks showcase form | WordPress 7.2 en_US light theme, cropped to the rendered Form Buttons container displaying Submit and Reset buttons side by side.
title: Form Buttons
order: 90
seo:
  description: Gutenberg block reference for the PressWOW Forms Form Buttons container block (pwforms/buttons), including layout, spacing, markup, and limits.
---

## What it does

The **Form Buttons** block (`pwforms/buttons`) groups form action buttons inside a **Form Page** (`pwforms/page`). It contains one or more **Form Button** (`pwforms/button`) child blocks for submitting a form, resetting fields, or moving between pages in a multi-page flow.

You can insert `pwforms/buttons` only inside a **Form Page** in the **Forms** editor in WordPress Admin, either directly or nested inside a layout block such as **Group** (`core/group`) or **Columns** (`core/columns`). The container accepts only **Form Button** (`pwforms/button`) child blocks, and inserting a new **Form Buttons** block adds one **Submit** button automatically. For individual button actions and visual styling, read about [Form Button](./form-button.md).

## Example

The following Gutenberg editor view shows a **Form Buttons** block selected inside the **Form blocks showcase** form. The **Block** settings sidebar displays the **Buttons** panel with checkboxes and label fields for **Previous**, **Next**, and **Submit** actions.

![Gutenberg editor on the Form blocks showcase form with Form Buttons selected, showing form fields and the Submit and Reset buttons on the canvas and the Block settings sidebar open to the Buttons panel with Previous button and Next button unchecked, their label fields disabled, and Submit button checked.](./images/form-buttons-editor.png)

On the frontend, **Form Buttons** renders its child **Submit** and **Reset** buttons side by side inside a standard WordPress Core buttons container styled by the active theme.

![Frontend view of the rendered Form Buttons container showing dark pill-shaped Submit and Reset buttons placed side by side.](./images/form-buttons-frontend.png)

## In Gutenberg

Follow these steps to insert and configure a **Form Buttons** container in a reusable form.

1. In WordPress Admin, open **Forms** and edit an existing form, or select **Add New Form**.
2. Inside a **Form Page** block, open the block inserter and select **Form Buttons** from the **Forms** category. Gutenberg inserts the container with one **Submit** button.
3. To add or remove buttons, select **Form Buttons**, open **Block** > **Settings** > **Buttons**, and select or clear **Previous button**, **Next button**, **Submit button**, or **Reset button**.
4. Optional: For each selected button, enter custom text in its **Label** field.
5. Optional: To add another **Form Button**, inside **Form Buttons**, select the inner block inserter (**+**). To reorder child blocks, use the **Form Button** toolbar arrows or **List View**.
6. Optional: In the settings sidebar, open **Block** > **Settings** > **Layout** to adjust justification, orientation, and line wrapping, or open **Block** > **Styles** > **Dimensions** to adjust **Block spacing** and **Margin**.
7. Select **Save** or **Publish** to save the form.

## Block settings

The following table lists every sidebar control, layout and spacing support, and inner block rule for `pwforms/buttons`.

| Setting | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **Previous button** and **Label** (**Block** > **Settings** > **Buttons**) | Unchecked on a new **Form Buttons** block and on a brand-new form’s starter **Form Page** (checked on a newly inserted **Form Page**); label `Previous` | Checkbox and plain-text field bound to child `pwforms/button` blocks with `action: "previous"`. Selecting adds a button at the end of the container; clearing removes it. The **Label** field is disabled while unchecked. Multiple **Previous** buttons appear as numbered rows (**Previous button 1** / **Label 1**, **Previous button 2** / **Label 2**). | Adds, removes, or renames **Previous** navigation buttons inside the container. |
| **Next button** and **Label** (**Block** > **Settings** > **Buttons**) | Unchecked on a new **Form Buttons** block and on a brand-new form’s starter **Form Page** (checked on a newly inserted **Form Page**); label `Next` | Checkbox and plain-text field bound to child `pwforms/button` blocks with `action: "next"`. Selecting adds a button at the end of the container; clearing removes it. The **Label** field is disabled while unchecked. Multiple **Next** buttons appear as numbered rows (**Next button 1** / **Label 1**, **Next button 2** / **Label 2**). | Adds, removes, or renames **Next** navigation buttons inside the container. |
| **Submit button** and **Label** (**Block** > **Settings** > **Buttons**) | Checked on a new **Form Buttons** block; label `Submit` | Checkbox and plain-text field bound to child `pwforms/button` blocks with `action: "submit"`. Selecting adds a button at the end of the container; clearing removes it. The **Label** field is disabled while unchecked. Multiple **Submit** buttons appear as numbered rows (**Submit button 1** / **Label 1**, **Submit button 2** / **Label 2**). | Adds, removes, or renames **Submit** buttons inside the container. |
| **Reset button** and **Label** (**Block** > **Settings** > **Buttons**) | Unchecked; label `Reset` | Checkbox and plain-text field bound to child `pwforms/button` blocks with `action: "reset"`. Selecting adds a button at the end of the container; clearing removes it. The **Label** field is disabled while unchecked. Multiple **Reset** buttons appear as numbered rows (**Reset button 1** / **Label 1**, **Reset button 2** / **Label 2**). | Adds, removes, or renames **Reset** buttons inside the container. |
| **Layout** (`layout`, **Block** > **Settings** > **Layout**) | Flex (`type: "flex"`) | WordPress flex layout controls for **Justification**, **Orientation**, and **Allow to wrap to multiple lines**. Layout switching (`allowSwitching: false`) and theme layout inheritance (`allowInheriting: false`) are disabled. | Controls flex alignment, direction, and wrapping of child buttons in Gutenberg and on the rendered `.wp-block-buttons` frontend wrapper. |
| **Block spacing** (`style.spacing.blockGap`, **Block** > **Styles** > **Dimensions**) | Theme default | Horizontal and vertical gap values (`blockGap: ["horizontal", "vertical"]`), shown by default in the **Dimensions** panel. | Sets horizontal and vertical spacing between child buttons in Gutenberg and on the frontend. |
| **Margin** (`style.spacing.margin`, **Block** > **Styles** > **Dimensions**) | Theme default | Top and bottom margin values only (`margin: ["top", "bottom"]`). Left and right margin controls are disabled. | Sets vertical outer spacing around the `.wp-block-buttons` container in Gutenberg and on the frontend. |
| **HTML anchor** (`anchor`, **Block** > **Settings** > **Advanced**) | `""` (Empty) | Optional HTML `id` string without spaces. | Adds an `id` attribute to the rendered `.wp-block-buttons` wrapper for anchor links or CSS targeting. |
| **Additional CSS class(es)** (`className`, **Block** > **Settings** > **Advanced**) | `""` (Empty) | Space-separated CSS class names. | Applies custom CSS classes to the `.wp-block-buttons` container in Gutenberg and on the frontend. |
| **Allowed inner blocks** (`allowedBlocks`) | `pwforms/button` only | Accepts only **Form Button** (`pwforms/button`) blocks. | Restricts the inner block inserter inside **Form Buttons** to form action buttons. |

## Frontend output and styling

On the frontend, **Form Buttons** outputs a validation summary container followed by a WordPress Core `.wp-block-buttons` wrapper containing each child **Form Button**:

```html
<div
  class="pwforms-form__validation-message"
  data-pwforms-validation-message
  role="alert"
  aria-live="assertive"
></div>
<div class="wp-block-buttons">
  <div class="wp-block-button">
    <button
      class="wp-block-button__link wp-element-button pwforms-submit__button"
      type="submit"
      data-pwforms-action="submit"
    >
      Submit
    </button>
  </div>
  <div class="wp-block-button">
    <button
      class="wp-block-button__link wp-element-button pwforms-submit__button"
      type="button"
      data-pwforms-action="reset"
    >
      Reset
    </button>
  </div>
</div>
```

The rendered block applies the following styling and accessibility rules:

- **WordPress Core button styles:** The block registers WordPress Core `wp-block-buttons` and `wp-block-button` stylesheets (falling back to `wp-block-library` when WordPress does not register separate block stylesheets). PressWOW Forms adds zero visual overrides for `.wp-block-buttons` or button colors, typography, borders, and padding, so your active theme and `theme.json` styles control button appearance. The plugin stylesheet adjusts only busy and disabled button states (`opacity: 0.7`, `cursor: wait`, and `cursor: not-allowed`) on `.pwforms-submit__button`.
- **Validation summary container:** PressWOW Forms outputs `<div class="pwforms-form__validation-message" data-pwforms-validation-message role="alert" aria-live="assertive"></div>` directly before `.wp-block-buttons`. The element stays hidden while empty and displays an error summary card when a visitor submits invalid fields.
- **Accessible fallback names:** If a child **Form Button** has an empty visible label, PressWOW Forms assigns a collision-free fallback `aria-label` across the group (for example, `Submit`, or `Submit 1` and `Submit 2` when multiple unlabeled buttons share an action or match another button label).

For the full list of CSS custom properties and stable CSS classes, read about [Constants, identifiers, and CSS tokens](../developer/constants-identifiers-and-styling.md). For theme styling examples, read about [Style forms in your theme](../../guides/style-forms-in-your-theme.md).

## Limits

Keep the following constraints in mind when using **Form Buttons**:

- **Forms editor only:** Gutenberg hides `pwforms/buttons` outside the **Forms** editor. You cannot insert it directly into posts, pages, or templates.
- **Form Page ancestor required:** `pwforms/buttons` must be placed inside a **Form Page** (`pwforms/page`), either directly or inside a layout container such as **Group** or **Columns**. Placing `pwforms/buttons` outside a top-level **Form Page** in a paged form fails save validation with HTTP `400` (`pwforms_invalid_form_structure`).
- **Form Button children only:** The container accepts only `pwforms/button` child blocks. You cannot insert fields, content blocks, or WordPress Core **Button** (`core/button`) blocks inside it.
- **No direct conditional visibility:** `pwforms/buttons` does not support the **Visibility** (**Show when**) panel. To show or hide a button group conditionally, place **Form Buttons** inside a **Group** block (`core/group`) or a **Form Page** (`pwforms/page`) and set **Show when** on that outer block.
- **Flex layout only:** Layout switching and layout inheritance are disabled, so you cannot change the container out of flex layout.
- **Custom HTML editing disabled:** **Edit as HTML** (`html`) is disabled for `pwforms/buttons`.
