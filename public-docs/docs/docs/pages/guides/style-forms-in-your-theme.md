---
# docs-prior-knowledge: Familiar with Gutenberg block styles and CSS custom properties in a WordPress theme.
# docs-task: Match form layouts, fields, and buttons to your site's design without fighting plugin CSS.
# docs-goal: Configure label positions and Form Columns, style Form Button blocks with Gutenberg controls, and override --pwforms-* CSS custom properties cleanly.
# docs-scope: Left, Top, and In field label positions (including responsive stacking below 782px), Form Columns label overrides, Form Button Fill/Outline and color/padding/border controls, overriding --pwforms-* tokens, and automatic RTL stylesheet support.
# docs-out-of-scope: Complete 40-token table and stable CSS class reference (link to Constants, identifiers, and CSS tokens).
# docs-screenshot: ./images/form-columns-styling.png — WordPress 7.2, English UI, light theme, 1280px width; Gutenberg form editor on a sample "Contact inquiry" form with a two-column Form Columns block (First name and Last name) selected and the Block settings sidebar Styles tab open showing Block spacing and expanded Form styles (Label position).
# docs-screenshot: ./images/form-styled-frontend.png — WordPress 7.2, English UI, light theme, 1280px width; Frontend rendered "Contact inquiry" form under a "Send us a message" heading showing two-column First name and Last name fields, Work email, Topic dropdown, Message textarea, and a styled Send inquiry submit button.
title: Style forms in your theme
order: 80
seo:
  description: Customize PressWOW Forms layouts, label positions, Form Columns, Gutenberg button styles, and CSS custom properties in your WordPress theme.
---

PressWOW Forms wraps its baseline control styles in zero-specificity `:where()` selectors and inherits button styling directly from WordPress and your active theme. You can adjust label layouts and button styles in Gutenberg, and customize colors, spacing, and borders with CSS custom properties instead of writing `!important` overrides.

## Prerequisites

Before you style a form, make sure your site meets these requirements:

- PressWOW Forms is active and you have at least one published form embedded on a page or post. If you have not created one yet, see [Build a reusable form](./build-a-reusable-form.md).
- Your WordPress user account can edit forms in Gutenberg, and you have access to your theme stylesheet or **Additional CSS** to add custom CSS tokens.

## Choose a form-level label position

Every reusable form has a default **Label position** that controls where field labels appear for inputs, textareas, selects, and choice groups:

- **Left** (default): Places labels in a left column beside each control. On viewports narrower than `782px`, **Left** stacks labels above their controls automatically so forms remain readable on mobile screens.
- **Top**: Places labels above each control at every viewport width.
- **In field**: On **Textfield** and **Textarea** blocks, visually hides the label (keeping it accessible to screen readers) and places the field’s **Label** text inside the control as its placeholder instead of any separate **Placeholder** text. **Dropdown**, **Single Checkbox**, **Multiple Checkboxes**, and **Radio Buttons** keep their labels visible.

Change the default label position for a form:

1. In WordPress Admin, select **Forms** and open the form you want to style.
2. In the Gutenberg **Form** settings sidebar, select **Form settings**.
3. In the **General** section, under **Label position**, select **Left**, **Top**, or **In field**.
4. Close the **Form settings** modal.
5. In the top toolbar, select **Save**.

If you want a different label position on one page without changing the reusable form, override **Label position** on the embedded **Form** block instead. For details about placement overrides, see [Embed a form with page-specific overrides](./embed-a-form-with-overrides.md).

## Arrange multi-column fields with Form Columns

Use **Form Columns** when you want fields side by side, such as **First name** and **Last name** on the same row. **Form Columns** is a PressWOW Forms variation of the core **Columns** block that adds a section-level **Label position** override.

Add multi-column fields and override their label layout:

1. Inside a **Form Page** block in Gutenberg, open the block inserter and select **Form Columns**. Gutenberg inserts a two-column layout.
2. Drag existing field blocks into the columns, or insert new field blocks inside each column.
3. Select the parent **Form Columns** block.
4. In the **Block** settings sidebar, open the **Styles** tab and expand **Form styles**.
5. Under **Label position**, select **Inherit from form**, **Left**, **Top**, or **In field**. For example, if your form uses **Left** labels for full-width rows, select **Top** on **Form Columns** so side-by-side inputs stay compact.
6. In the top toolbar, select **Save**.

![Gutenberg form editor for Contact inquiry showing a two-column Form Columns block containing First name and Last name fields above Work email, Topic, and Message fields, with the Block settings sidebar Styles tab open for Form Columns](./images/form-columns-styling.png)

## Style Form Button blocks in Gutenberg

**Form Button** blocks render WordPress Core button markup (`.wp-block-button__link` and `.wp-element-button`) with no plugin-defined colors, fonts, padding, or borders. Every button inherits your theme’s default button styling automatically, and you can customize individual buttons in Gutenberg.

Adjust button spacing and appearance:

1. Inside your **Form Page** block, select the **Form Buttons** container.
2. Optional: In the **Block** settings sidebar, adjust button alignment, justification, horizontal or vertical block spacing, and top or bottom margins.
3. Inside **Form Buttons**, select an individual **Form Button** block.
4. In the **Block** settings sidebar, open the **Styles** tab.
5. Under **Styles**, select **Fill** (default) or **Outline**.
6. Optional: Adjust **Color** (text, background, or gradient), **Dimensions** (horizontal and vertical padding), and **Border** (color, width, and corner radius) to match your site design.
7. In the top toolbar, select **Save**.

For all **Form Button** and **Form Buttons** attributes, see [Form Button](../reference/blocks/form-button.md) and [Form Buttons](../reference/blocks/form-buttons.md).

## Override CSS custom properties in your theme

PressWOW Forms defines 40 `--pwforms-*` CSS custom properties on `.pwforms-form` for the frontend and on `.pwforms-field-editor` for the Gutenberg canvas. Because baseline styles for inputs, textareas, selects, and choice-group fieldsets use `:where()` selectors, any single-class rule in your theme overrides plugin defaults without `!important`.

The following CSS overrides vertical field spacing, label spacing, the focus and checkbox accent color, and control corner radius on every frontend form. Replace the color and size values with your theme’s design tokens.

```css
.pwforms-form {
	--pwforms-accent: #0f766e;
	--pwforms-field-gap: 1.25rem;
	--pwforms-label-gap: 0.375rem;
	--pwforms-control-radius: 10px;
}
```

Apply custom property overrides in your theme:

1. Open your theme stylesheet (such as `style.css` in a child theme) or open **Additional CSS** in WordPress Admin (**Appearance** > **Editor** > **Styles** > **Additional CSS** in block themes, or **Appearance** > **Customize** > **Additional CSS** in classic themes).
2. Add your `.pwforms-form` custom property declarations.
3. Optional: If you want the Gutenberg editor canvas to mirror your frontend tokens, apply the same declarations to `.pwforms-form, .pwforms-field-editor` in your editor stylesheet.
4. Save your stylesheet or publish your **Additional CSS** changes.

For all 40 `--pwforms-*` tokens, default values, and stable CSS classes, see [Constants, identifiers, and CSS tokens](../reference/developer/constants-identifiers-and-styling.md).

## Automatic RTL support

PressWOW Forms ships right-to-left (RTL) stylesheets for both the frontend and Gutenberg editor and registers them for automatic WordPress RTL replacement. When your site uses an RTL language, WordPress loads the RTL stylesheets automatically, flips logical spacing and alignment, and moves the `<select>` dropdown chevron to the left side of the field without extra theme CSS.

## Confirm your styled form on the frontend

After saving your Gutenberg layout changes and theme CSS, inspect the embedded form on the live site:

1. Open a published page or post that contains your embedded form.
2. Confirm that full-width fields follow the form-level **Label position**, multi-column rows follow any **Form Columns** override, and **Form Button** blocks match your theme or Gutenberg style choices.
3. Select or tab into a field and confirm that focus rings, checked boxes, spacing, and corner radius reflect your `--pwforms-*` token overrides.
4. If your form uses **Left** labels, resize the browser window below `782px` and confirm that labels stack above their controls.

![Rendered frontend Contact inquiry form under a Send us a message heading showing First name and Last name side by side above Work email, Topic dropdown, Message textarea, and a pill-shaped dark Send inquiry button](./images/form-styled-frontend.png)
