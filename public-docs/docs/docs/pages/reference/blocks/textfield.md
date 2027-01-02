---
# docs-prior-knowledge: Knows how to edit a form under Forms.
# docs-task: Look up all input types, formatting controls, semantic purposes, validation rules, and frontend output for the Textfield block (pwforms/textfield).
# docs-goal: Configure any of the ten Textfield input types accurately.
# docs-scope: Six-section Gutenberg block reference for pwforms/textfield covering all ten inputType modes, Label, Placeholder, Default value, Semantic purpose, Autocomplete, Format pattern, decimal and currency formatting, Validation rules, Visibility, markup, and limits.
# docs-out-of-scope: Full formula function catalog (link to Formulas, validation, and visibility).
# docs-screenshot: ./images/textfield-editor.png | WordPress Admin > Forms > Form blocks showcase (Gutenberg form editor) | WordPress 7.2 en_US light theme, 1440px, cropped to the selected Work email Textfield block showing the block toolbar with Change field type control, the form canvas, and the Block settings sidebar displaying Label, Input purpose (Email address), Placeholder, Default value, and Validation with Required enabled.
# docs-screenshot: ./images/textfield-frontend.png | Frontend view of Form blocks showcase | WordPress 7.2 en_US light theme, cropped to the rendered Work email Textfield block with top label, required asterisk, and alex@example.com placeholder.
title: Textfield
order: 30
seo:
  description: Gutenberg block reference for the PressWOW Forms Textfield block (pwforms/textfield), covering all ten input types, formatting, validation, and limits.
---

## What it does

The **Textfield** block (`pwforms/textfield`) collects a single-line text, contact, numeric, date, time, currency, or password value inside a reusable form. You must insert it inside a [Form Page](./form-page.md) block (`pwforms/page`) in the **Forms** editor.

**Textfield** includes 10 input-type block variations in the Gutenberg block inserter. Each variation sets `inputType` along with default attributes and, for structured or formatted types, a mandatory validation rule.

The following table lists all 10 **Textfield** variations with their defaults and mandatory validation rules.

| Variation (`inputType`) | Default label | Default placeholder | Default format | Mandatory validation rule |
| --- | --- | --- | --- | --- |
| **Text** (`text`, default) | `Text` | Empty | None | None |
| **Email** (`email`) | `Email` | `you@example.com` | None | **Email format** (`email_format`) |
| **Phone** (`tel`) | `Phone` | Empty | None | **Phone format** (`phone_format`) |
| **URL** (`url`) | `Website` | `https://example.com` | None | **Web address format** (`url_format`) |
| **Integer** (`number`) | `Integer` | Empty | None | **Integer format** (`integer_format`) |
| **Password** (`password`) | `Password` | Empty | None (**Autocomplete**: **Off**) | None |
| **Date** (`date`) | `Date` | Empty | `DD.MM.YYYY` | **Date format** (`date_format`) |
| **Time** (`time`) | `Time` | Empty | `HH:MM` | **Time format** (`time_format`) |
| **Decimal** (`decimal`) | `Decimal` | Empty | Up to `2` fractional digits, `.` decimal separator, no thousands separator | **Decimal format** (`decimal_format`) |
| **Currency Amount** (`currency`) | `Currency Amount` | Empty | `2` fractional digits, `.` decimal separator, no thousands separator, empty symbol on **Left** | **Currency amount format** (`currency_format`) |

You can also transform a **Textfield** block into a [Textarea](./textarea.md) block (`pwforms/textarea`) from the block toolbar while keeping shared attributes and compatible validation rules.

## Example

The following Gutenberg editor view shows a **Textfield** block configured with the **Email** variation inside a form. The block toolbar shows the **Change field type** menu, the canvas displays the **Work email** label with its required marker and placeholder, and the **Block** settings sidebar displays **Label**, **Input purpose**, **Placeholder**, **Default value**, and the **Validation** panel.

![Gutenberg form editor showing the selected Work email Textfield block with the Change field type dropdown in the block toolbar, the Work email label with a red required asterisk and alex@example.com placeholder on the canvas, and the Block settings sidebar showing Label set to Work email, Input purpose set to Email address, Placeholder set to alex@example.com, Default value empty, and Validation with Required enabled.](./images/textfield-editor.png)

On the frontend, the same block renders a single-line text input paired with its visible label, required marker, and placeholder text using your theme’s typography and form tokens.

![Frontend view of the rendered Work email Textfield block showing the Work email label with a red required asterisk above a single-line text input containing the alex@example.com placeholder.](./images/textfield-frontend.png)

## In Gutenberg

Follow these steps to insert and configure a **Textfield** block in a form.

1. In WordPress Admin under **Forms**, open a form and select a **Form Page** block.
2. Open the block inserter and select any of the 10 **Textfield** variations under the **Forms** category (such as **Text**, **Email**, **Date**, or **Currency Amount**).
3. On the form canvas or under **Block** > **Settings** > **Label**, enter the field label.
4. Optional: To switch to another input type after inserting the block, in the block toolbar, open the **Change field type** menu and select the variation you want.
5. Optional: In the **Block** settings sidebar, configure **Settings** (**Input purpose**, **Placeholder**, and **Default value**, or **Autocomplete** on **Password** fields). For **Date**, **Time**, **Decimal**, or **Currency Amount** fields, expand **Format** to set patterns, separators, fractional digits, and currency options.
6. Optional: In the **Block** settings sidebar, expand **Validation** to select **Required** or open **Manage validation rules**. If this field should appear only when earlier answers match a rule, expand **Visibility** and enter a **Show when** condition.
7. Select **Save** or **Publish** to save the form.

## Block settings

The following table lists every toolbar control, **Block** settings sidebar option, block support, and managed attribute for `pwforms/textfield`.

| Setting | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **Change field type: &lt;Current Type&gt;** (`inputType`, Block toolbar) | `text` (**Text**) | Toolbar dropdown listing the other 9 **Textfield** variations (`text`, `email`, `tel`, `url`, `number`, `password`, `date`, `time`, `decimal`, `currency`). Switching types replaces **Label** and **Placeholder** with the new variation’s defaults (including custom labels and placeholders you already typed), reconciles validation rules and **Input purpose**, and clears incompatible format or password attributes. | Changes the variation, input formatting, mandatory validation rule, and available sidebar panels for this field. |
| **Label** (`label`, **Block** > **Settings**) | Variation title (or `Website` for **URL**) | Plain text string (rich formatting is disabled). You can also edit it directly on the canvas. | Sets the visible field label (or placeholder when the form’s label position is **In field**) and provides a fallback accessible name. |
| **Input purpose** (`semanticPurpose`, **Block** > **Settings**) | `""` / `inherit` (**Use field default**) | Dropdown hidden on **Password** fields. On **Text**, **Email**, **Phone**, and **URL**, choices are **Use field default** (`inherit`), **No semantic purpose** (`none`), **Full name** (`name`), **Email address** (`email`), **Organization** (`organization`), **Telephone number** (`tel`), **Web address** (`url`), and **Message** (`message`). On **Integer**, **Date**, **Time**, **Decimal**, and **Currency Amount**, choices are **Use field default** (`inherit`) and **No semantic purpose** (`none`). **Use field default** resolves to `email` on **Email**, `tel` on **Phone**, `url` on **URL**, and `none` on all other **Textfield** types. | Declares personal-data semantics independently from the field label. Controls browser `autocomplete` hints and schema semantic policy metadata. |
| **Placeholder** (`placeholder`, **Block** > **Settings**) | Empty (or `you@example.com` for **Email** and `https://example.com` for **URL**) | Plain text string. Editable in the sidebar or directly on the canvas when no default value is set and label position is not **In field**. | Displays hint text inside the empty input when label position is **Left** or **Top**. |
| **Default value** (`defaultValue`, **Block** > **Settings**) | Empty | Plain text, `%Field%` placeholders, or formula expressions such as `=expression` and `(=expression)`. Hidden and cleared to empty on **Password** fields. | Pre-fills the input on initial load and updates dynamically when referenced earlier fields change. For formula syntax and functions, see [Formulas, validation, and visibility](../formulas-and-validation.md). |
| **Autocomplete** (`autocomplete`, **Block** > **Settings**, **Password** only) | `off` (**Off**) | Dropdown shown only when `inputType` is `password`. Choices: **Off** (`off`), **Current password** (`current-password`), and **New password** (`new-password`). | Sets the `autocomplete` attribute on the rendered password input so password managers treat it as a sign-in or new-password field. |
| **Pattern** (`formatPattern`, **Block** > **Format**, **Date** and **Time** only) | `DD.MM.YYYY` (**Date**) or `HH:MM` (**Time**) | Dropdown shown in the **Format** panel. **Date** choices: `DD.MM.YYYY`, `DD/MM/YYYY`, `MM/DD/YYYY`, `YYYY-MM-DD`. **Time** choices: `HH.MM`, `HH:MM`, `HH:MM AM/PM`. | Controls the displayed format, input mask, screen-reader format hint, and expected visitor input pattern. |
| **Maximum fractional digits** / **Fractional digits** (`decimalPlaces`, **Block** > **Format**, **Decimal** and **Currency Amount** only) | `2` | Integer from `0` to `15`. Labeled **Maximum fractional digits** on **Decimal** and **Fractional digits** on **Currency Amount**. | Limits accepted fractional digits on submission. **Decimal** trims trailing zeros on display; **Currency Amount** pads trailing zeros to match this count. |
| **Decimal separator** (`decimalSeparator`, **Block** > **Format**, **Decimal** and **Currency Amount** only) | `.` | Dropdown with `.` and `,`. If you select the same character that is set as **Thousands separator**, **Thousands separator** resets to **None**. | Sets the decimal mark used when formatting and validating the displayed number. |
| **Thousands separator** (`groupingSeparator`, **Block** > **Format**, **Decimal** and **Currency Amount** only) | Empty (**None**) | Dropdown with **None** (`""`), `,`, `.`, **Space** (`" "`), and **Apostrophe** (`"'"`). The character matching **Decimal separator** is disabled. | Inserts grouping separators every three integer digits when displaying formatted numbers. |
| **Currency symbol** (`currencySymbol`, **Block** > **Format**, **Currency Amount** only) | Empty | Plain text string up to 20 characters, such as `$`, `€`, or `CHF`. | Renders the currency symbol next to the input and allows visitors to include or omit that symbol when typing an amount. |
| **Currency position** (`currencyPosition`, **Block** > **Format**, **Currency Amount** only) | `left` (**Left**) | Dropdown with **Left** (`left`) and **Right** (`right`). | Places the rendered currency symbol before or after the `<input>` element. |
| **Required** (`validationRules`, **Block** > **Validation**) | Off (`false`) | Boolean toggle that adds or removes the `required` validation rule. Disabled when the field already has 20 rules (including mandatory rules). | Marks the field with `aria-required="true"` and a visual `*` indicator, and blocks submission when the value is empty. |
| **Manage validation rules** (`validationRules`, **Block** > **Validation**) | Mandatory rule only (if applicable) | Button that opens the validation rules modal. Supports up to 20 rules on one field (including mandatory rules) and custom plain-text error messages up to 500 characters. | Adds built-in checks (such as length, numeric range, date or time bounds, **Equals another field**, WordPress username or email checks) or **Custom formula** rules. See [Formulas, validation, and visibility](../formulas-and-validation.md). |
| **Show when** (`visibilityCondition`, **Block** > **Visibility**) | Empty (always visible) | Formula condition referencing earlier fields in the form. Leave empty to always show the block. | Shows or hides the field dynamically on the frontend and skips validation and submission storage while hidden. |
| **Margin** (`style.spacing.margin`, **Styles** tab) | Theme default | Top and bottom margin block support (`margin: ["top", "bottom"]`). Left and right margins are not supported. | Adds outer top and bottom spacing to the field wrapper. |
| **Font size** (`style.typography.fontSize`, **Styles** tab) | Theme default | WordPress typography font-size control (hidden by default under **Typography** options). | Overrides the inherited font size for the field wrapper and its input control. |
| **Additional CSS class(es)** (`className`, **Advanced** panel) | Empty | Optional space-separated CSS class names. | Adds custom CSS classes to the rendered field wrapper. |
| **Field key** (`fieldKey`, managed automatically) | Derived from **Label** | Stable lowercase identifier assigned and kept unique within the form. | Used as the HTML `name` attribute, submission storage key, and `%Field%` placeholder reference. |

## Frontend output and styling

On the frontend, `pwforms/textfield` renders a `<label>` wrapper containing the label span, the `<input>` control, an optional screen-reader format hint for structured types, and a hidden error container:

```html
<label class="pwforms-field pwforms-field--textfield wp-block-pwforms-textfield">
  <span class="pwforms-field__label">Work email <span class="pwforms-field__required" aria-hidden="true">*</span></span>
  <input
    class="pwforms-field__control"
    type="text"
    inputmode="email"
    autocomplete="email"
    name="work-email"
    placeholder="alex@example.com"
    value=""
    aria-invalid="false"
    aria-describedby="pwforms-42-1-error-work-email"
    aria-required="true"
  />
  <div class="pwforms-field__error" id="pwforms-42-1-error-work-email" data-pwforms-error-for="work-email" hidden></div>
</label>
```

For **Currency Amount** fields, PressWOW Forms wraps the symbol and `<input>` inside `<span class="pwforms-field__currency-control">`, placing `<span class="pwforms-field__currency-symbol" aria-hidden="true">` before or after the `<input>` according to **Currency position**.

The rendered block applies the following markup, transport, and styling rules:

- **HTML `type` and `inputmode`:** **Phone** renders `type="tel"` and **Password** renders `type="password"`. All other variations render `type="text"` paired with a mobile keyboard hint where appropriate: `inputmode="email"` (**Email**), `inputmode="url"` (**URL**), `inputmode="numeric"` (**Integer**, **Date**, and 24-hour **Time** patterns), and `inputmode="decimal"` (**Decimal** and **Currency Amount**).
- **Formatted display versus canonical transport:** **Integer** fields emit `data-pwforms-type="number"`. **Date**, **Time**, **Decimal**, and **Currency Amount** fields emit `data-pwforms-*` attributes and a `.screen-reader-text` format description linked through `aria-describedby`. Visitors see and enter localized formats, and PressWOW Forms validates and submits canonical strings without floating-point rounding: `YYYY-MM-DD` for dates, 24-hour `HH:MM` for times, and signed `.`-separated decimal strings without thousands separators or currency symbols for **Decimal** and **Currency Amount**.
- **Blank-label accessible naming:** If you leave **Label** empty, PressWOW Forms adds an `aria-label` attribute to `<input>` built from the field key (replacing hyphens and underscores with spaces), or `Field` if no key text is available.
- **Autocomplete from Input purpose:** When the effective **Input purpose** is `name`, `email`, `organization`, `tel`, or `url`, the `<input>` receives a matching `autocomplete` attribute (`name`, `email`, `organization`, `tel`, or `url`). Effective purposes `none` and `message` omit `autocomplete`. **Password** fields always emit `autocomplete` from the **Autocomplete** setting (`off`, `current-password`, or `new-password`).
- **Label position:** When the form or parent **Form Columns** block uses **In field** labels, `.pwforms-field__label` receives `.pwforms-field__label--screen-reader` and the input’s `placeholder` receives the field label text.
- **Zero-specificity baseline styles:** Control defaults on `.pwforms-field__control` (borders, padding, background, `::placeholder`, `:hover`, and `:focus` states) are wrapped in `:where()` selectors and driven by `--pwforms-*` CSS custom properties so theme selectors override them without specificity conflicts.

For the full list of CSS custom properties and stable CSS classes, read about [Constants, identifiers, and CSS tokens](../developer/constants-identifiers-and-styling.md). For practical styling examples, read about [Style forms in your theme](../../guides/style-forms-in-your-theme.md).

## Limits

Keep the following constraints in mind when configuring the **Textfield** block:

- **Parent block required:** `pwforms/textfield` must be inside a [Form Page](./form-page.md) block (`pwforms/page`) within a reusable form. You cannot insert it directly on ordinary posts or pages.
- **Password isolation:** **Password** fields cannot store a **Default value** or **Input purpose**. Their submitted values are capped at 1,024 Unicode code points and 4,096 bytes, cannot contain ASCII control characters, and PressWOW Forms never stores them in saved submissions, multi-page drafts, schema snapshots, or logs, or passes them to ordinary PHP action hooks. Only submission actions that explicitly opt in to sensitive values (such as **Register User**) can read a password field. See [Submission actions](../actions.md).
- **Switching field types:** Changing `inputType` from the **Change field type** menu replaces the mandatory format rule, drops validation rules or **Input purpose** values that the new type does not support, and clears incompatible format or password attributes.
- **Numeric precision limits:** **Integer**, **Decimal**, and **Currency Amount** fields accept at most 15 significant digits, and **Decimal** and **Currency Amount** fields accept at most 15 fractional digits (`decimalPlaces` range `0` to `15`).
- **Separator collision:** **Thousands separator** cannot match **Decimal separator**. Changing **Decimal separator** to match the active **Thousands separator** resets **Thousands separator** to **None**.
- **Syncing and HTML editing:** Gutenberg disables converting **Textfield** into a synced pattern (`supports.reusable` is `false`) and disables **Edit as HTML** (`supports.html` is `false`).
