---
# docs-prior-knowledge: Knows how to insert blocks in Gutenberg.
# docs-task: Compare all ten PressWOW Forms blocks and open the reference page for a specific block.
# docs-goal: Identify the registered block name, insertion context, and purpose of every PressWOW Forms block.
# docs-scope: Compact summary table linking to all 10 block reference pages plus a brief note routing to the Form Columns variation.
# docs-out-of-scope: Full block attribute tables or step-by-step form-building tutorials.
title: Blocks
order: 40
seo:
  description: Overview of all ten Gutenberg blocks registered by PressWOW Forms, with links to detailed settings, markup, and limits for each block.
---

PressWOW Forms registers 10 Gutenberg blocks (Block API version 3) under the **Forms** block category and provides no shortcodes. Use the **Form** block to embed published forms on posts, pages, and templates, and use the remaining nine blocks inside the **Forms** editor in WordPress Admin to build form steps, fields, and action buttons.

The following table lists every PressWOW Forms block, its registered block name, where you can insert it, and what it does. Select a block name to open its settings, frontend markup, and limits.

| Block | Registered name | Where to insert | Purpose |
| --- | --- | --- | --- |
| [Form](./form.md) | `pwforms/form` | Posts, pages, or templates outside the **Forms** editor | Embeds a published form with optional per-embed overrides. |
| [Form Page](./form-page.md) | `pwforms/page` | Root level of the **Forms** editor | Holds the fields, content blocks, and buttons for one step of a form. |
| [Textfield](./textfield.md) | `pwforms/textfield` | Inside a **Form Page** block | Collects single-line input such as text, email, phone, URL, numbers, dates, times, or passwords. |
| [Textarea](./textarea.md) | `pwforms/textarea` | Inside a **Form Page** block | Collects multi-line text such as messages or comments. |
| [Single Checkbox](./single-checkbox.md) | `pwforms/single-checkbox` | Inside a **Form Page** block | Collects a single yes-or-no confirmation such as terms acceptance. |
| [Multiple Checkboxes](./multiple-checkboxes.md) | `pwforms/multiple-checkboxes` | Inside a **Form Page** block | Lets visitors select one or more options from a checkbox list. |
| [Radio Buttons](./radio-buttons.md) | `pwforms/radio-buttons` | Inside a **Form Page** block | Lets visitors select one option from a list of radio buttons. |
| [Dropdown](./dropdown.md) | `pwforms/dropdown` | Inside a **Form Page** block | Lets visitors select one option from a select menu. |
| [Form Buttons](./form-buttons.md) | `pwforms/buttons` | Inside a **Form Page** block | Groups one or more **Form Button** blocks in a flex row. |
| [Form Button](./form-button.md) | `pwforms/button` | Inside a **Form Buttons** block | Triggers a submit, reset, next-page, or previous-page action. |

## Form Columns block variation

PressWOW Forms also registers **Form Columns** (`pwforms/form-columns`) as a block variation of the WordPress Core **Columns** block (`core/columns`). It starts with two columns and adds a **Label position** control under **Form styles** on the **Styles** tab of the **Block** settings sidebar so you can override the form’s label placement for fields inside those columns.

For the full **Form Columns** setting options, read about [Plugin and form settings](../settings.md). For layout examples and theme styling, read about [Style forms in your theme](../../guides/style-forms-in-your-theme.md).
