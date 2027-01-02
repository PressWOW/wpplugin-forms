---
# docs-prior-knowledge: Knows how to insert blocks on pages or posts and has a published form.
# docs-task: Look up every setting, frontend output detail, and limit for the Form block (pwforms/form).
# docs-goal: Embed, configure, style, and troubleshoot the Form block accurately.
# docs-scope: Six-section Gutenberg block reference for pwforms/form including form selection, Override form settings, supports, markup, and limits.
# docs-out-of-scope: Step-by-step override tutorial (link to Embed a form with page-specific overrides) or full action settings tables (link to Submission actions).
# docs-screenshot: ./images/form-editor.png | WordPress Admin > Pages > Contact us (Gutenberg block editor) | WordPress 7.2 en_US light theme, 1280px, cropped to the selected Form block with toolbar (alignment, Edit form), rendered preview of the Contact inquiry form, and Block settings sidebar showing Selected form, Refresh forms, and Override form settings.
# docs-screenshot: ./images/form-frontend.png | Frontend view of the Contact us page | WordPress 7.2 en_US light theme, cropped to the rendered Contact inquiry form with heading, First name, Last name, Work email, Topic dropdown, Message textarea, and Send inquiry button.
title: Form
order: 10
seo:
  description: Gutenberg block reference for the PressWOW Forms Form block (pwforms/form), including settings, placement-specific overrides, frontend output, and limits.
---

## What it does

The **Form** block (`pwforms/form`) embeds a published reusable form on your site. You can insert it in Gutenberg on posts, pages, custom post types, block templates, and template parts anywhere outside the **Forms** editor.

Each **Form** block inherits label placement, submission actions, and confirmation redirect behavior from the selected form. You can override any of those three sections for a single placement without modifying the underlying form. For a step-by-step override walkthrough, read about [Embed a form with page-specific overrides](../../guides/embed-a-form-with-overrides.md). For complete action option tables, read about [Submission actions](../actions.md).

## Example

The following Gutenberg editor view shows the **Form** block selected on a **Contact us** page. The block toolbar has alignment and **Edit form** controls, the canvas shows a non-interactive preview of the **Contact inquiry** form, and the **Block** settings sidebar shows **Selected form**, **Refresh forms**, and **Override form settings**.

![Gutenberg editor on the Contact us page with the Form block selected, showing alignment and Edit form buttons in the block toolbar, a non-interactive preview of the Contact inquiry form, and the Block settings sidebar displaying Selected form set to Contact inquiry, Refresh forms, and Override form settings.](./images/form-editor.png)

On the frontend, the same block renders the interactive **Contact inquiry** form with its heading, fields, and submit button using your active theme’s typography and spacing.

![Frontend view of the rendered Contact inquiry form displaying the Send us a message heading, First name and Last name textfields, Work email field, Topic dropdown, Message textarea, and Send inquiry button.](./images/form-frontend.png)

## In Gutenberg

Follow these steps to embed a published form and configure its placement in Gutenberg.

1. Open the post, page, template, or template part where you want the form to appear.
2. In the block inserter, select the **Form** block from the **Forms** category. Gutenberg shows the **Form** placeholder with a form selector, or an empty-state message if no published forms exist.
3. In the placeholder dropdown or under **Block** > **Form** > **Selected form** in the settings sidebar, select a published form. Gutenberg renders a non-interactive preview of the form (or page 1 with a `Page 1 of N` badge for multi-page forms).
4. Optional: If you published a new form in another tab, select **Refresh forms** (shown in the canvas placeholder before a form is chosen, or in the **Block** > **Form** sidebar after a form is selected) to reload the list.
5. Optional: To edit the reusable form itself, in the block toolbar, select **Edit form** (pencil icon). WordPress opens the **Forms** editor for that form.
6. Optional: To customize this placement without editing the base form, in the **Form** panel, select **Override form settings**. In the modal, enable **Override form default** in **General**, **Actions**, or **Confirmation**, edit the settings, and close the modal.
7. Optional: In the block toolbar, select **Wide width** or **Full width** alignment, or in the **Block** settings sidebar, open the **Styles** tab and set top and bottom **Margin**.
8. Select **Save** or **Publish** to save the host post or template.

## Block settings

The following table lists the settings, block supports, and attributes for `pwforms/form`.

| Setting | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **Edit form** (Block toolbar) | Available when a form is selected | Toolbar button with pencil icon. Opens the WordPress editor (`post.php?post=<id>&action=edit`) for the effective form ID (resolving linked translations in multilingual setups). | Opens the reusable form post so you can edit its fields and base settings. |
| **Alignment** (`align`, Block toolbar) | None (content width) | Block support allowing `wide` (**Wide width**) or `full` (**Full width**). | Applies WordPress wide or full alignment classes to the embedded block wrapper. |
| **Selected form** (`formId`, **Block** > **Form**) | `0` (none selected) | Integer form post ID chosen from the dropdown of published forms. Focusing the control refreshes the form list. Changing the selection resets all placement-specific overrides (`overrideLabelPosition`, `labelPosition`, `overrideRedirect`, `redirectUrl`, `overrideActions`, and `actions`) at once. | Selects which published form the block previews in Gutenberg and renders on the frontend. |
| **Refresh forms** (Canvas placeholder before selection; **Block** > **Form** after selection) | Enabled when idle | Action button that reloads available forms from WordPress. If loading fails, changes to **Retry** with an error notice and keeps existing choices intact. | Updates the **Selected form** dropdown without reloading the editor. |
| **Override form settings** (**Block** > **Form**) | Available when a form is selected | Button that opens the **Form settings** modal with **General**, **Actions**, and **Confirmation** sections. Each section contains an **Override form default** toggle; sections with the toggle off show inherited base values in a disabled state. | Lets you customize label position, actions, or redirect behavior for this placement only. |
| **General** > **Override form default** (`overrideLabelPosition`) | Off (`false`) | Boolean toggle inside the **Override form settings** modal. Turning it on copies the base form’s current label position as a starting value. | Enables the placement-specific **Label position** override. |
| **General** > **Label position** (`labelPosition`) | `left` (**Left**) | String: `left` (**Left**), `top` (**Top**), or `inside` (**In field**). Editable only when `overrideLabelPosition` is `true`. Invalid values fall back to `left`. | Overrides where field labels appear relative to inputs for this placement. |
| **Actions** > **Override form default** (`overrideActions`) | Off (`false`) | Boolean toggle inside the **Override form settings** modal. Turning it on deep-copies the base form’s current actions as a starting point, then replaces them completely for this placement. | Replaces the base form’s submission actions with the placement-specific action list. |
| **Actions** list (`actions`) | `[]` (Empty) | Ordered array of up to 20 action objects editable when `overrideActions` is `true`. If an overridden action references a field that no longer exists on the base form, Gutenberg shows an error notice and locks post saving until you fix the highlighted action. | Defines the exact sequence of actions that run when visitors submit this placement. For individual action fields, see [Submission actions](../actions.md). |
| **Confirmation** > **Override form default** (`overrideRedirect`) | Off (`false`) | Boolean toggle inside the **Override form settings** modal. Turning it on copies the base form’s current redirect URL as a starting value. | Enables the placement-specific **Redirect URL** override. |
| **Confirmation** > **Redirect URL** (`redirectUrl`) | `""` (Empty) | URL string sanitized with `esc_url_raw()`, editable when `overrideRedirect` is `true`. Supports site content search or pasting any URL. Leave empty to stay on the current page after submission. | Overrides where visitors go after a successful submission from this placement. |
| **Margin** (`style.spacing.margin`, **Styles** tab) | Theme default | Top and bottom margin block support (`margin: ["top", "bottom"]`). The block does not support left and right margins. | Adds top and bottom outer spacing to the embedded block wrapper. |
| **HTML anchor** (`anchor`, **Advanced** panel) | Empty | Optional HTML `id` string. | Adds an `id` attribute to the block wrapper for anchor links or CSS targeting. |
| **Additional CSS class(es)** (`className`, **Advanced** panel) | Empty | Optional space-separated CSS class names. | Adds custom CSS classes to the rendered `<form>` wrapper. |

## Frontend output and styling

When a published form is selected, `pwforms/form` renders a semantic `<form>` element wrapped with the active label-position modifier class and runtime data attributes:

```html
<form
  class="pwforms-form pwforms-form--label-left"
  aria-label="Contact inquiry"
  data-pwforms-form
  data-form-id="42"
  data-pwforms-instance="pwforms-42-1"
  data-pwforms-generation-token="…"
  data-pwforms-source-id="15"
  data-pwforms-embed-id="550e8400-e29b-41d4-a716-446655440000"
  novalidate
>
  <div class="pwforms-form__message" data-pwforms-message data-pwforms-status-message role="status" aria-live="polite"></div>
  <div class="pwforms-form__content">
    <!-- Rendered form pages, fields, and buttons -->
  </div>
  <!-- Inline JSON schema, formula context, and visibility descriptors -->
</form>
```

The rendered block applies the following output and asset-loading behavior:

- **Accessible form name:** The `aria-label` attribute contains the plain-text title of the effective form post, resolving the active language translation when PressWOW Multi-Language is active.
- **Label position classes:** The `<form>` element receives `.pwforms-form` and one of `.pwforms-form--label-left`, `.pwforms-form--label-top`, or `.pwforms-form--label-inside` based on the effective label position (the placement-specific override when enabled, otherwise the form’s own setting).
- **Content and status containers:** Submission feedback renders inside `.pwforms-form__message` (`role="status"`, `aria-live="polite"`). Form steps, fields, and buttons render inside `.pwforms-form__content`.
- **Conditional script and stylesheet loading:** Rendering a published form enqueues the `pwforms-frontend` WordPress script module (along with its localized REST API configuration and interface strings) and the `pwforms-frontend` stylesheet (with right-to-left language support). Pages without a rendered **Form** block do not load these frontend assets.
- **Unavailable or unpublished forms:** If no form is selected, or the selected form is unpublished or deleted, the block outputs empty HTML on the frontend. If PressWOW Forms cannot verify a form’s render generation at render time, the block outputs a `.pwforms-form__unavailable` alert container (`role="alert"`) prompting the visitor to reload the page.

For the full list of 40 `--pwforms-*` CSS custom properties, stable CSS classes, and `pwforms-frontend` script module details, read about [Constants, identifiers, and CSS tokens](../developer/constants-identifiers-and-styling.md). For practical theme customization examples, read about [Style forms in your theme](../../guides/style-forms-in-your-theme.md).

## Limits

Keep the following constraints in mind when placing and configuring the **Form** block:

- **Published form required:** The form selector lists published forms only. You cannot select draft, pending, private, or trashed forms, and they produce no frontend output.
- **No nested forms:** Gutenberg excludes `pwforms/form` inside the **Forms** editor, so you cannot nest one form inside another.
- **Form switches:** Selecting a different form in **Selected form** resets `overrideLabelPosition`, `labelPosition`, `overrideRedirect`, `redirectUrl`, `overrideActions`, and `actions` back to defaults in one step.
- **Unique embed ID:** At submission time, PressWOW Forms reads overrides only from a saved, publicly viewable, non-password-protected host post (or a synced pattern it references) where the block’s UUID v4 `embedId` appears once and resolves to the submitted form. Duplicate, missing, or malformed `embedId` values fall back to the base form’s default settings.
- **Template-part embeds:** A **Form** block rendered from a block template, template part, or theme markup without placement-specific overrides uses the viewed public post or page as its host post and runs with the base form’s default settings. PressWOW Forms does not apply placement-specific overrides saved outside the host post’s content (or a synced pattern it references) on submission.
- **No HTML editing:** The block disables the **Edit as HTML** mode in Gutenberg (`supports.html` is `false`).
- **Action save checks:** When you enable **Actions** > **Override form default**, Gutenberg blocks saving the host post if an overridden action references a deleted or missing field on the base form, and the server rejects saves that modify restricted action types without the required capability.
