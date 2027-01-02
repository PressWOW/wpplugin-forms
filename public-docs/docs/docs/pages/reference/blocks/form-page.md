---
# docs-prior-knowledge: Knows how to edit a form under Forms.
# docs-task: Look up every setting, allowed child block, frontend output detail, and limit for the Form Page block (pwforms/page).
# docs-goal: Structure single-page and multi-page forms accurately with pwforms/page.
# docs-scope: Six-section Gutenberg block reference for pwforms/page including root placement, allowed inner blocks, Visibility (Show when), progress indicator markup, and structural limits.
# docs-out-of-scope: Multi-page workflow tutorial (link to Create a multi-page form).
# docs-screenshot: ./images/form-page-editor.png | WordPress Admin > Forms > Event registration (Gutenberg block editor) | WordPress 7.2 en_US light theme, 1280px, cropped to the first selected Form Page block showing the block toolbar, Step 1: Attendee details heading, Full name and Email fields, Next step button, and the Block settings sidebar with Heading and Visibility (Show when) panels.
# docs-screenshot: ./images/form-page-frontend.png | Frontend view of the Event registration multi-page form | WordPress 7.2 en_US light theme, cropped to the rendered first page showing the STEP 1 OF 2 progress caption, Step 1: Attendee details heading, Full name and Email fields, and Next step button.
title: Form Page
order: 20
seo:
  description: Gutenberg block reference for the PressWOW Forms Form Page block (pwforms/page), including allowed child blocks, visibility rules, markup, and limits.
---

## What it does

The **Form Page** block (`pwforms/page`) groups fields, content blocks, and navigation buttons into one step of a form. Every new reusable form starts with one **Form Page** block, and adding more **Form Page** blocks turns the form into a multi-page flow.

You can insert `pwforms/page` only at the root level of a reusable form under **Forms** in WordPress Admin. You can also transform a root-level **Group** block (`core/group`) into a **Form Page** inside the **Forms** editor. For a multi-page walkthrough, read about [Create a multi-page form](../../guides/create-a-multi-page-form.md).

## Example

The following Gutenberg editor view shows a **Form Page** block selected in the **Event registration** form. The canvas displays the **Step 1: Attendee details** heading, **Full name** and **Email** fields, and a **Next step** button inside the page outline, and the **Block** settings sidebar displays the **Heading** and **Visibility** panels.

![Gutenberg editor on the Event registration form with the first Form Page block selected, showing the block toolbar, Step 1: Attendee details heading, Full name and Email fields, Next step button, and the Block settings sidebar displaying Heading checked with Text set to Step 1: Attendee details and an empty Visibility Show when field.](./images/form-page-editor.png)

On the frontend, the active **Form Page** renders under the uppercase step progress indicator (`STEP 1 OF 2`) with its heading, fields, and navigation button styled by the active theme.

![Frontend view of the Event registration multi-page form displaying the STEP 1 OF 2 progress caption above the Step 1: Attendee details heading, Full name and Email fields with required asterisks, and the Next step button.](./images/form-page-frontend.png)

## In Gutenberg

Follow these steps to add and configure a **Form Page** in a reusable form.

1. In WordPress Admin, open **Forms** and edit an existing form, or select **Add New Form**.
2. At the root level of the editor canvas, open the block inserter and select **Form Page** from the **Forms** category. Gutenberg inserts a new page containing a level-2 **Heading** block, a **Paragraph** block, and a **Form Buttons** container with **Previous** and **Next** buttons.
3. Inside the **Form Page**, select the inner block inserter (`+`) to add field blocks, content blocks, or **Form Buttons** (`pwforms/buttons`). For button configuration details, read about [Form Buttons](./form-buttons.md) and [Form Button](./form-button.md).
4. Optional: With the **Form Page** selected, in the settings sidebar, open **Block** > **Heading**. Select or clear **Heading** to add or remove the leading level-2 heading, or in **Text**, enter the heading text.
5. Optional: On page 2 or later, open **Block** > **Visibility**, and in **Show when**, enter a condition beginning with `=` to display the page only when earlier answers match.
6. Optional: To change step order, select a **Form Page**. In the block toolbar, select the move up or move down arrow, or in **List View**, drag the block. Gutenberg updates each page index automatically.
7. Select **Save** or **Publish** to save the form.

## Block settings

The following table lists the sidebar controls, managed attributes, and allowed inner blocks for `pwforms/page`.

| Setting | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **Heading** (**Block** > **Heading**) | Checked on new pages | Checkbox synchronized with the first child block inside the **Form Page** when that block is a level-2 `core/heading`. Selecting it inserts a level-2 heading at the top of the page; clearing it removes that leading heading. | Adds or removes the managed page heading and controls whether the rendered page uses `aria-labelledby` or a fallback step label. |
| **Text** (**Block** > **Heading**) | Empty (`Form Page Title` placeholder) | Plain text control bound to the leading level-2 `core/heading`. Disabled when **Heading** is cleared. If you leave the field empty, PressWOW Forms omits the blank heading on the frontend. | Sets the visible step title and accessible group label for the page. |
| **Show when** (`visibilityCondition`, **Block** > **Visibility**) | `""` (Empty) | Optional formula expression beginning with `=` that evaluates to `true` or `false` (for example, `=%Attendee Type% == "Speaker"`). Leave empty to always show the page. Can reference only fields from earlier pages; Gutenberg flags forward references and syntax errors inline. | Shows or skips the page during multi-page navigation based on earlier field values. For formula syntax and functions, see [Formulas, validation, and visibility](../formulas-and-validation.md). |
| **Additional CSS class(es)** (`className`, **Block** > **Advanced**) | `""` (Empty) | Space-separated CSS class names. | Applies custom CSS classes in the Gutenberg editor only; the frontend `.pwforms-page` wrapper does not output `className`. |
| **Allowed inner blocks** (`allowedBlocks`) | 18 block types | Allows all 7 PressWOW Forms child blocks (`pwforms/textfield`, `pwforms/textarea`, `pwforms/single-checkbox`, `pwforms/multiple-checkboxes`, `pwforms/radio-buttons`, `pwforms/dropdown`, `pwforms/buttons`) and 11 WordPress Core content and layout blocks (`core/paragraph`, `core/heading`, `core/image`, `core/list`, `core/list-item`, `core/quote`, `core/separator`, `core/spacer`, `core/columns` including the **Form Columns** variation, `core/column`, `core/group`). | Restricts the inner block inserter inside a **Form Page** to supported form controls and layout blocks. |

## Frontend output and styling

Inside a rendered **Form** block, each **Form Page** outputs a semantic group container around its inner blocks:

```html
<div
  class="pwforms-page"
  data-page-index="0"
  data-page-key="page-0"
  role="group"
  tabindex="-1"
  aria-labelledby="pwforms-42-1page-0-heading-label"
  data-pwforms-page-label-source="heading"
>
  <div class="pwforms-page__content">
    <h2 id="pwforms-42-1page-0-heading" data-pwforms-generated-heading-id="">
      <span data-pwforms-page-heading-label="" id="pwforms-42-1page-0-heading-label">
        Step 1: Attendee details
      </span>
    </h2>
    <!-- Rendered fields, content blocks, and Form Buttons -->
  </div>
</div>
```

The rendered block applies the following frontend behavior and styling rules:

- **Accessible page label:** When the first child block is a non-empty level-2 heading, PressWOW Forms wraps its text in `<span data-pwforms-page-heading-label>` and connects it to `.pwforms-page` with `aria-labelledby` (`data-pwforms-page-label-source="heading"`). When no non-empty leading level-2 heading is present, `.pwforms-page` falls back to `aria-label="Step 1 of N"` (`data-pwforms-page-label-source="step"`).
- **Active and hidden pages:** In multi-page forms, the frontend script displays only the active step (`data-pwforms-nav-active="true"`, `aria-hidden="false"`) and hides inactive or conditionally excluded pages with `data-pwforms-nav-active="false"`, the `hidden` attribute, `aria-hidden="true"`, and `display: none`. Moving forward with **Next** replaces the target `.pwforms-page` content with server-rendered HTML and moves focus to the first invalid field, otherwise the first enabled visible control, otherwise the first heading, or finally `.pwforms-page`. Moving backward with **Previous** re-activates the existing page without replacing its markup and moves focus to the first heading or first focusable element.
- **Conditional visibility markers:** A **Form Page** with a **Show when** condition receives the `.pwforms-condition` class and a `data-pwforms-condition-id` attribute so the frontend script can evaluate whether to show or skip the step.
- **Progress indicator and editor badge:** When a multi-page form has two or more visible steps, the frontend script inserts `<p class="pwforms-form__progress" data-pwforms-progress aria-live="polite">Step 1 of N</p>` immediately before `.pwforms-form__content` and hides it if conditional logic reduces the form to one visible step. In Gutenberg previews of embedded multi-page forms, the server renders `<p class="pwforms-form__page-badge">Page 1 of N</p>` in the same position. Both elements use `--pwforms-progress-color` (`#6b7280`), `--pwforms-progress-size` (`0.8125rem`), `--pwforms-progress-weight` (`600`), and bottom spacing `--pwforms-label-gap` (`0.4375rem`), rendered in uppercase with `0.02em` letter spacing.
- **Page spacing:** `.pwforms-page__content` renders as a CSS grid with `gap: var(--pwforms-field-gap)` (`1.5rem`).

For the full list of CSS custom properties and stable CSS classes, read about [Constants, identifiers, and CSS tokens](../developer/constants-identifiers-and-styling.md). For theme customization examples, read about [Style forms in your theme](../../guides/style-forms-in-your-theme.md).

## Limits

Keep the following constraints in mind when structuring forms with **Form Page** blocks:

- **Forms editor only:** Gutenberg hides `pwforms/page` outside the **Forms** editor. You cannot insert it directly into posts, pages, custom post types, or templates.
- **Root-level placement only:** Every **Form Page** must be a top-level block in the form document. Nesting a **Form Page** inside **Columns**, **Group**, or another **Form Page** triggers an editor diagnostic and fails server-side save validation with HTTP `400` (`pwforms_invalid_form_structure`).
- **Paged form containment:** When a form contains at least one root-level **Form Page**, every field block, **Form Buttons** container, and **Form Button** block must be inside a root-level **Form Page**. Placing form controls outside a page fails save validation.
- **Form size and count caps:** Saved multi-page response snapshots allow at most 100 pages, 500 fields, 2,000 blocks, and 524,288 bytes (512 KiB) of serialized snapshot data. Forms that exceed any of these limits cannot start a saved response.
- **Synced pattern (`core/block`) constraints:** Synced patterns used inside a form must reference published, non-password-protected `wp_block` posts with no `content` or `overrides` attributes and no circular reference chain. Pattern expansion fails if nesting reaches 100 levels, reference visits exceed 2,000, resolved blocks exceed 2,000, or combined raw content exceeds 524,288 bytes (512 KiB).
- **Earlier-page visibility references:** The **Show when** condition on a **Form Page** can reference only fields located on earlier pages in document order.
- **Disabled block supports:** The block disables **HTML anchor** (`anchor`), **Alignment** (`align`), **Edit as HTML** (`html`), **Create pattern / Reusable** (`reusable`), and **Lock** (`lock`).
