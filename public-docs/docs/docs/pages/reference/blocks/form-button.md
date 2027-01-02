---
# docs-prior-knowledge: Knows how to place a Form Buttons container inside a Form Page.
# docs-task: Look up all four button actions, visual styling controls, accessibility behavior, and limits for the Form Button block (pwforms/button).
# docs-goal: Configure Submit, Reset, Next, and Previous buttons and understand how they inherit Core button styles and runtime states.
# docs-scope: Six-section Gutenberg block reference for pwforms/button including text, action types, Fill/Outline styles, color/padding/border supports, runtime data attributes, accessibility, and parent limits.
# docs-out-of-scope: Multi-page workflow tutorial (link to Create a multi-page form).
# docs-screenshot: ./images/form-button-editor.png — WordPress 7.2 reusable form editor, English UI, light theme, 1280px desktop width, cropped to the Form Button block selection with the Block settings sidebar open to Settings > Action (Submit selected; Reset, Next, Previous visible) and Advanced below.
# docs-screenshot: ./images/form-button-frontend.png — WordPress 7.2 frontend rendered form, English UI, light theme, tightly cropped to a rendered Fill-style Submit Form Button inheriting Core theme pill button styles.
title: Form Button
order: 100
seo:
  description: Gutenberg block reference for the PressWOW Forms Form Button block (pwforms/button), including Submit, Reset, Next, and Previous actions and styling.
---

## What it does

The **Form Button** block (`pwforms/button`) renders a single action button inside a form. You can insert it only directly inside a [Form Buttons](./form-buttons.md) (`pwforms/buttons`) container.

Each **Form Button** performs one of four actions:

- **Submit** (`submit`): Validates the form and sends the submission.
- **Reset** (`reset`): Prompts for confirmation, abandons any saved multi-page draft, clears visitor input, and restores default field values.
- **Next** (`next`): Validates the active page and advances to the next visible [Form Page](./form-page.md) in a multi-page form.
- **Previous** (`previous`): Returns to the earlier visible **Form Page** in the visitor’s route history.

For a walkthrough of multi-page button flows, see [Create a multi-page form](../../guides/create-a-multi-page-form.md).

## Example

In Gutenberg, selecting a **Form Button** opens the **Action** toggle group in the **Block** settings sidebar where you select **Submit**, **Reset**, **Next**, or **Previous**.

![Gutenberg form editor with a Form Button block selected and the Block settings sidebar open to the Action panel showing Submit selected alongside Reset, Next, and Previous](./images/form-button-editor.png)

On the frontend, the button inherits the active theme’s WordPress Core button appearance.

![Rendered Submit button on the frontend styled as a dark rounded pill button with white text from the active theme](./images/form-button-frontend.png)

## In Gutenberg

To add and configure a **Form Button** inside a form:

1. Inside a **Form Buttons** block, select the block inserter (**+**) and select **Form Button**.
2. On the editor canvas, select the button text and enter the label you want visitors to see.
3. Open the **Block** settings sidebar and select the **Settings** tab.
4. In the **Action** panel, select **Submit**, **Reset**, **Next**, or **Previous**. If you select **Next** with no later **Form Page** or **Previous** with no earlier **Form Page**, the panel displays a warning notice.
5. In the **Block** settings sidebar, select the **Styles** tab to switch between **Fill** and **Outline** or adjust **Color**, **Padding**, and **Border** settings.
6. Optional: On the **Settings** tab, expand **Advanced**, and in **Additional CSS class(es)**, enter one or more space-separated class names.
7. To update the form, select **Save**.

## Block settings

**Form Button** exposes one inline text control, one action selector, and Core button style controls in the **Block** settings sidebar:

| Setting | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **Button text** (`text`) | `Submit` | Plain text edited inline on the button. Rich-text formatting is disabled. If you leave the text blank, PressWOW Forms assigns a unique `aria-label` based on the action (`Submit`, `Reset`, `Next`, or `Previous`) and appends a number (`Submit 1`, `Submit 2`) when multiple blank or matching buttons share one **Form Buttons** container. | Displays the visible label inside `<button>`, or keeps the visible label blank and provides a unique accessible name for assistive technology. |
| **Action** (`action`) | **Submit** (`submit`) | **Submit** (`submit`), **Reset** (`reset`), **Next** (`next`), or **Previous** (`previous`). Any unrecognized stored value falls back to `submit`. | Sets `data-pwforms-action`, sets HTML `type` to `submit` for **Submit** or `button` for the other three actions, and controls runtime click behavior. |
| **Styles** (`className`) | **Fill** | **Fill** (default) or **Outline** (adds `is-style-outline` to the button wrapper). | Switches between your theme’s filled and outlined Core button styles. |
| **Color** | Theme default | Text color, background color, or background gradient in the **Styles** tab. | Overrides the button’s text and background colors on the Core button element. |
| **Padding** | Theme default | Horizontal and vertical spacing controls in the **Styles** tab. | Adjusts inner horizontal and vertical button padding. |
| **Border** | Theme default | Border color, width, and radius controls in the **Styles** tab. | Sets the button’s border color, thickness, and corner radius. |
| **Additional CSS class(es)** (`className`) | Empty | Space-separated CSS class names in the **Advanced** panel. PressWOW Forms sanitizes each class name on render. | Appends custom CSS classes to the outer `.wp-block-button` wrapper `<div>`. |

## Frontend output and styling

**Form Button** outputs standard WordPress Core button markup so your theme’s button styles apply directly without overrides. The following HTML shows a rendered **Submit** button:

```html
<div class="wp-block-button">
	<button
		class="wp-block-button__link wp-element-button pwforms-submit__button"
		type="submit"
		data-pwforms-action="submit"
	>Submit</button>
</div>
```

PressWOW Forms enqueues the WordPress Core `wp-block-button` stylesheet and adds zero visual CSS for button colors, typography, padding, or borders. The plugin stylesheet styles only interactive state cues on `.pwforms-submit__button`: reduced opacity (`0.7`) and `cursor: wait` while `.is-busy` is present during a submission or page request, and `cursor: not-allowed` when `:disabled`.

At runtime, PressWOW Forms updates these attributes and CSS classes on rendered buttons:

- `data-pwforms-action`: Identifies the button action (`submit`, `reset`, `next`, or `previous`).
- `.is-busy` and `disabled`: Mark action buttons as busy while a form submission or page transition is pending, and clear when the request finishes.
- `disabled`, `aria-disabled="true"`, and `data-pwforms-action-unavailable`: Mark **Next** and **Previous** buttons as unavailable whenever navigation cannot run.

When PressWOW Forms marks a navigation button unavailable, `data-pwforms-action-unavailable` records one of three reasons:

- `no-next-page`: No later visible **Form Page** exists after the active page.
- `no-previous-page`: No earlier visible **Form Page** exists in the visitor’s route history, or the button is on the first page.
- `inactive-page`: The button is inside an inactive **Form Page**.

When a conditional multi-page route ends on a page that includes a **Next** button but no **Submit** button, PressWOW Forms disables that **Next** button (`no-next-page`) and inserts a temporary **Submit** button cloned from a later page so visitors can still finish the form.

For stable CSS classes and `--pwforms-*` custom properties across all form blocks, see [Constants, identifiers, and CSS tokens](../developer/constants-identifiers-and-styling.md).

## Limits

**Form Button** has five placement and behavior constraints:

- **Parent block required:** You can place **Form Button** only directly inside a [Form Buttons](./form-buttons.md) (`pwforms/buttons`) block.
- **Reusable patterns and custom HTML:** You cannot convert **Form Button** into a reusable synced pattern (`reusable: false`), and the **Edit as HTML** mode in Gutenberg is disabled (`html: false`).
- **No conditional visibility:** **Form Button** does not support the **Visibility** (`Show when`) panel. To show or hide controls conditionally, apply **Visibility** to a supported container or **Form Page** block instead.
- **Plain-text labels only:** Inline formatting such as bold, italic, or links is disabled in **Button text**.
- **Automatic pagination disabling:** PressWOW Forms disables **Next** and **Previous** buttons automatically when no next or previous visible page exists or when their **Form Page** is inactive.
