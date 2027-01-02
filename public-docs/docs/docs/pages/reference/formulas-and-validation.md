---
# docs-prior-knowledge: Understands form fields, default values, validation rules, and conditional visibility.
# docs-task: Look up exact placeholder names, formula grammar, built-in functions, validation rules, and visibility conditions.
# docs-goal: Write valid placeholders, formulas, validation rules, and Show when conditions within documented limits.
# docs-scope: Placeholder precedence and reserved details, formula syntax (=expression and (=expression)), operators, all built-in functions and caps, complete 4-column table of all 14 optional and 8 mandatory validation rules, and Visibility (Show when) supported blocks and rules.
# docs-out-of-scope: Step-by-step tutorial (link to Use calculated fields and validation) or registering custom PHP validation rules (link to PHP hooks and extensibility).
title: Formulas, validation, and visibility
order: 30
seo:
  description: Reference for PressWOW Forms placeholders, formula syntax and functions, all built-in validation rules, and conditional block visibility.
---

PressWOW Forms evaluates placeholders, formulas, validation rules, and conditional visibility on the server and mirrors them live in the browser where safe. For a walkthrough of setting up calculated defaults, validation, and conditional blocks in Gutenberg, see [Use calculated fields and validation](../guides/use-calculated-fields-and-validation.md).

## Placeholders

Wrap a field key, field label, or reserved submission detail in percent signs (`%Identifier%`) to insert its value. PressWOW Forms trims leading and trailing spaces inside `%...%` and matches names without case sensitivity using full Unicode case folding.

When an identifier matches more than one source, PressWOW Forms resolves it in this order:

1. Submitted field key, or an accepted output name from an earlier submission action.
2. Reserved submission detail key.
3. Submitted field label.
4. Reserved submission detail label.

In plain text templates, an unknown placeholder resolves to an empty string. Percent-encoded URL octets such as `%20` stay literal when they do not match a known identifier. Inside a formula expression, an unknown identifier, a self-reference, or a forward reference to a later field causes a formula error. If two fields share the same label, reference them by their field keys inside formulas so the lookup is unambiguous.

### Reserved submission details

Action templates can insert five server-owned submission details alongside submitted field values.

| Placeholder | Value |
| --- | --- |
| `%Page Title%` | Title of the page or post where the form is embedded. |
| `%Page URL%` | Canonical permalink of the page or post where the form is embedded. |
| `%Source URL%` | Same canonical permalink as `%Page URL%`. |
| `%Submission Date%` | Submission date formatted with the WordPress **Date Format** setting. |
| `%Submission Time%` | Submission time formatted with the WordPress **Time Format** setting. |

### Where placeholders and formulas work

Different form controls accept different placeholder scopes and syntax forms.

| Location | Supported syntax | Available identifiers |
| --- | --- | --- |
| **Default value** on **Textfield** (except **Password**), **Textarea**, **Radio Buttons** (**Custom** > **Custom default value**), and **Dropdown** (**Custom** > **Custom default value**) | `%Field%`, `=expression`, `(=expression)` | Earlier fields in document order. |
| **Visibility** > **Show when** | `=expression` (Boolean) | Earlier fields in document order. |
| **Validation rules** (**Custom formula**, **Minimum date**, **Maximum date**, **Minimum time**, **Maximum time** in **Formula** mode) | `=expression` | `%value%` and earlier fields in document order. **Custom formula** can also reference earlier **Password** fields. |
| **Form settings** > **Actions** (**Requirement** condition) | `=expression` (Boolean) | All visible submitted fields and accepted outputs from earlier actions (reserved submission details are not available in **Requirement**). |
| **Form settings** > **Actions** (template-enabled action settings) | `%Field%`, `(=expression)` | All visible submitted fields, accepted outputs from earlier actions, and reserved submission details. A bare leading `=` is treated as literal text. |

## Formula syntax

PressWOW Forms supports two formula forms:

- **Whole-value formula (`=expression`):** Starts with `=` and evaluates the entire value as one expression, such as `=%quantity% * %unit-price%`. Use this form for **Show when**, **Requirement**, **Custom formula**, date and time **Formula** bounds, or a calculated **Default value**.
- **Embedded formula segment (`(=expression)`):** Evaluates an expression inside surrounding text, such as `Total: (=%quantity% * %unit-price%) USD`. You can combine literal text, `%Field%` placeholders, and multiple `(=expression)` segments in **Default value** fields and template-enabled action settings.

### Data types and literals

Expressions operate on four value types:

- **Strings:** Wrap literal text in single quotes (`'text'`) or double quotes (`"text"`). Escape a matching quote (`\'` or `\"`) or a backslash (`\\`).
- **Numbers:** Write integers or decimals with a dot separator (`42`, `3.14`, `.5`). Exact integers must stay within `-9,007,199,254,740,991` to `9,007,199,254,740,991`.
- **Booleans:** Write `true` or `false` (case-insensitive).
- **Lists:** **Multiple Checkboxes** fields supply list values. Lists work with `length()`, `contains()`, `notContains()`, `isEmpty()`, `isNotEmpty()`, and `equals()`. You cannot use a list directly with arithmetic or comparison operators, or return a list as the final result of a formula.

Type conversion follows fixed rules:

- `+` adds when both sides are numeric and neither side is a quoted string literal. Otherwise, `+` concatenates both sides as text.
- `-`, `*`, and `/` require numeric values. An empty string coerces to `0`, and dividing by `0` fails.
- Comparisons (`==`, `!=`, `<`, `<=`, `>`, `>=`) compare numerically when both sides are numbers or numeric strings, using exact decimal comparison without binary floating-point rounding. Non-numeric strings compare case-sensitively by UTF-16 code units.
- Logical operators (`!`, `&&`, `||`) and `if()` treat `false`, `0`, `""`, and numeric zero strings such as `"0.00"` as false. All other scalar values are true.

### Operators and precedence

Operators evaluate from highest precedence to lowest. Use parentheses `(...)` to override precedence.

| Precedence | Operators | Description |
| --- | --- | --- |
| 1 (highest) | `(...)` | Grouping parentheses. |
| 2 | `+`, `-`, `!` | Unary plus, unary minus, and logical NOT. |
| 3 | `*`, `/` | Multiplication and division (left-to-right). |
| 4 | `+`, `-` | Numeric addition or text concatenation, and subtraction (left-to-right). |
| 5 | `==`, `!=`, `<`, `<=`, `>`, `>=` | Equality and ordering comparisons (left-to-right). |
| 6 | `&&` | Logical AND. Short-circuits when the left side is false. |
| 7 (lowest) | `||` | Logical OR. Short-circuits when the left side is true. |

## Built-in functions

Function names are case-insensitive (`toLower` and `tolower` work identically).

### Math functions

All math functions coerce numeric strings and treat empty strings as `0`.

| Function | Arguments | Return value |
| --- | --- | --- |
| `sum(a, ...)` | 1 to 50 | Sum of all arguments. |
| `avg(a, ...)` | 1 to 50 | Arithmetic mean of all arguments. |
| `min(a, ...)` | 1 to 50 | Smallest argument. |
| `max(a, ...)` | 1 to 50 | Largest argument. |
| `round(n [, precision])` | 1 or 2 | `n` rounded half away from zero. `precision` is an integer from `-12` to `12` and defaults to `0`. |
| `floor(n)` | 1 | Largest integer less than or equal to `n`. |
| `ceil(n)` | 1 | Smallest integer greater than or equal to `n`. |
| `abs(n)` | 1 | Absolute value of `n`. |

### Text and list functions

String matching in `contains()`, `startsWith()`, and `endsWith()` is case-sensitive.

| Function | Arguments | Return value |
| --- | --- | --- |
| `toLower(value)` | 1 | Text converted to lowercase (Unicode-aware). |
| `toUpper(value)` | 1 | Text converted to uppercase (Unicode-aware). |
| `length(value)` | 1 | Unicode code-point count for strings, or item count for lists. Rejects numbers. |
| `contains(haystack, needle)` | 2 | `true` if string `haystack` contains substring `needle`, or if list `haystack` contains an item matching `needle`. |
| `notContains(haystack, needle)` | 2 | Logical negation of `contains()`. |
| `startsWith(text, prefix)` | 2 | `true` if string `text` begins with string `prefix`. |
| `endsWith(text, suffix)` | 2 | `true` if string `text` ends with string `suffix`. |
| `isEmpty(value)` | 1 | `true` for `""` or an empty list `[]`. Returns `false` for `0`, `false`, and whitespace-only strings. |
| `isNotEmpty(value)` | 1 | Logical negation of `isEmpty()`. |

### Logic and comparison functions

These functions branch lazily or compare values without implicit type coercion.

| Function | Arguments | Return value |
| --- | --- | --- |
| `if(condition, whenTrue, whenFalse)` | 3 | Evaluates and returns `whenTrue` when `condition` is true, or `whenFalse` otherwise. The unused branch is not evaluated. |
| `equals(a, b, caseInsensitive)` | 3 | When `caseInsensitive` is `false`, returns `true` for exact equality (preserving leading zeros, whitespace, and list order, although it compares numeric fields canonically). When `caseInsensitive` is `true`, compares two strings with full Unicode case folding and rejects non-strings. |

### Format check functions

Format checks return `false` for non-string values instead of throwing a type error.

| Function | Arguments | Return value |
| --- | --- | --- |
| `isEmail(value)` | 1 | `true` if `value` is an email address with no whitespace and at least one dot in the domain. |
| `isPhone(value)` | 1 | `true` if `value` contains at least 5 ASCII digits. |
| `isUrl(value)` | 1 | `true` if `value` is an `http://` or `https://` URL, or a protocol-free ASCII domain or IPv4 host with an optional port (`1` to `65535`). Rejects spaces, `localhost`, IPv6, and non-ASCII hosts. |
| `isInteger(value)` | 1 | `true` if `value` is a canonical integer (`0` or optional `-` followed by `1` to `9` and digits, up to 15 significant digits). Rejects `+1`, `-0`, `01`, and decimals. |
| `isDecimal(value)` | 1 | `true` if `value` is a canonical decimal (up to 15 significant digits and up to 15 fractional digits, no trailing zeros after the decimal point, no `-0`, and no exponent notation). |
| `isDate(value)` | 1 | `true` if `value` is a valid Gregorian date in `YYYY-MM-DD` format (`0001-01-01` to `9999-12-31`). |
| `isTime(value)` | 1 | `true` if `value` is a valid 24-hour time in `HH:MM` format (`00:00` to `23:59`). |
| `isWordPressUsername(value)` | 1 | `true` if `value` is at most 60 characters and uses only ASCII letters, digits, `_`, `.`, `@`, `-`, and single spaces between segments. |

### Date and time functions

Date functions expect and return `YYYY-MM-DD` strings (`0001-01-01` to `9999-12-31`). Time functions expect and return 24-hour `HH:MM` strings (`00:00` to `23:59`). Delta arguments must be integers (negative values subtract).

| Function | Arguments | Return value |
| --- | --- | --- |
| `compareDates(a, b)` | 2 | `-1` if `a` is earlier than `b`, `0` if equal, `1` if later. |
| `compareTimes(a, b)` | 2 | `-1` if `a` is earlier than `b`, `0` if equal, `1` if later. |
| `addDays(date, days)` | 2 | Date shifted by `days`. |
| `addWeeks(date, weeks)` | 2 | Date shifted by `weeks` (7 days each). |
| `addMonths(date, months)` | 2 | Date shifted by `months`, clamping end-of-month days (for example, `addMonths('2024-01-31', 1)` returns `'2024-02-29'`). |
| `addYears(date, years)` | 2 | Date shifted by `years`, clamping leap days. |
| `addMinutes(time, minutes)` | 2 | Time shifted by `minutes`, wrapping across midnight modulo 24 hours. |
| `addHours(time, hours)` | 2 | Time shifted by `hours`, wrapping across midnight modulo 24 hours. |
| `today()` | 0 | Current server date (`YYYY-MM-DD`) in the WordPress site timezone. Available in validation rules only. |
| `now()` | 0 | Current server time (`HH:MM`) in the WordPress site timezone. Available in validation rules only. |

### Server-only WordPress availability checks

`isWordPressUsernameAvailable(value)` and `isWordPressEmailAvailable(value)` exist solely for the built-in **Available WordPress username** and **Available WordPress email** validation rules. Authored formulas in **Custom formula**, **Default value**, **Visibility**, and **Actions** cannot call them directly.

## Formula limits

PressWOW Forms checks every formula and template against fixed caps before and during evaluation.

| Limit | Maximum |
| --- | --- |
| Single expression length | `4,096` characters |
| Template length (including literal text and `(=...)` segments) | `20,000` characters |
| Tokens per expression | `512` |
| Nesting depth (parentheses, function calls, unary operators) | `32` |
| Arguments per function call | `50` |
| Segments per template (alternating literal and formula segments) | `100` |
| Evaluated output length | `100,000` characters |
| `round()` precision | `-12` to `12` |
| Safe integer range | `-9,007,199,254,740,991` to `9,007,199,254,740,991` |

Formulas and templates reject NUL, DEL, and other C0 and C1 control characters (tab, line feed, and carriage return are allowed).

## Validation rules

Select any field block. In the **Block** settings sidebar, open **Validation** to toggle **Required** or select **Manage validation rules**. PressWOW Forms enforces up to 20 rules per field, including mandatory format rules (mandatory rules reserve their slots first). Validation rules follow these behaviors:

- **Custom messages:** Each rule accepts a plain-text **Validation message** up to 500 Unicode code points. PressWOW Forms strips HTML tags. Leave the message empty or select **Reset to default** to use the translated plugin default.
- **Empty optional fields:** When a field is empty, only **Required** runs. All other rules are skipped.
- **Short-circuiting on parse failure:** When a non-empty value fails a field's mandatory format check, validation stops for that field and returns only the format error so visitors do not see conflicting follow-up errors.
- **Evaluation order:** When mandatory checks pass, all remaining rules run in the order shown in the **Validation rules** modal and display every failing message in that order.
- **Overnight time bounds:** When both **Minimum time** and **Maximum time** are set on a **Time** field and the minimum time is later than the maximum time (for example, `22:00` to `06:00`), the allowed range wraps across midnight so times at or after the minimum or at or before the maximum pass.
- **Server-only checks:** **Available WordPress username** and **Available WordPress email** run only on the server when a visitor submits the form or advances a page, not live in the browser.

For registering custom server-side validation rules in PHP, see [PHP hooks and extensibility](./developer/hooks-and-extensibility.md).

### Optional validation rules

You can add all optional rules except **Custom formula** at most once per field. You can add multiple **Custom formula** rules to the same field within the 20-rule limit.

| Setting | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **Required** (`required`) | Off | Supported on all field types. No extra parameters. Default message: `This field is required.` | Rejects empty values before advancing a page or submitting. |
| **Minimum length** (`minimum_length`) | Off | Supported on **Textfield** (**Text**, **Password**) and **Textarea**. **Character count**: integer from `0` to `100,000` (Unicode code points). Default message: `This value is too short.` | Rejects non-empty values shorter than the configured character count. |
| **Maximum length** (`maximum_length`) | Off | Supported on **Textfield** (**Text**, **Password**) and **Textarea**. **Character count**: integer from `0` to `100,000` (Unicode code points). Default message: `This value is too long.` | Rejects values longer than the configured character count. |
| **Minimum value** (`minimum_value`) | Off | Supported on **Textfield** (**Integer**, **Decimal**, **Currency Amount**). **Inclusive value**: canonical decimal using `.` as the decimal separator (up to 15 significant and 15 fractional digits). Default message: `This value is below the minimum.` | Rejects values below the configured minimum using exact decimal comparison. |
| **Maximum value** (`maximum_value`) | Off | Supported on **Textfield** (**Integer**, **Decimal**, **Currency Amount**). **Inclusive value**: canonical decimal using `.` as the decimal separator (up to 15 significant and 15 fractional digits). Default message: `This value is above the maximum.` | Rejects values above the configured maximum using exact decimal comparison. |
| **Minimum date** (`minimum_date`) | Off | Supported on **Textfield** (**Date**). **Bound source**: **Fixed** (`YYYY-MM-DD` date) or **Formula** (expression returning `YYYY-MM-DD`; supports `today()` and date arithmetic). Default message: `Choose a later date.` | Rejects dates earlier than the inclusive bound, or fails if paired with a **Maximum date** earlier than the minimum. |
| **Maximum date** (`maximum_date`) | Off | Supported on **Textfield** (**Date**). **Bound source**: **Fixed** (`YYYY-MM-DD` date) or **Formula** (expression returning `YYYY-MM-DD`; supports `today()` and date arithmetic). Default message: `Choose an earlier date.` | Rejects dates later than the inclusive bound, or fails if paired with a **Minimum date** later than the maximum. |
| **Minimum time** (`minimum_time`) | Off | Supported on **Textfield** (**Time**). **Bound source**: **Fixed** (`HH:MM` 24-hour time) or **Formula** (expression returning `HH:MM`; supports `now()` and time arithmetic). Default message: `Choose a later time.` | Rejects times earlier than the inclusive bound, or wraps across midnight when paired with a **Maximum time** earlier than the minimum. |
| **Maximum time** (`maximum_time`) | Off | Supported on **Textfield** (**Time**). **Bound source**: **Fixed** (`HH:MM` 24-hour time) or **Formula** (expression returning `HH:MM`; supports `now()` and time arithmetic). Default message: `Choose an earlier time.` | Rejects times later than the inclusive bound, or wraps across midnight when paired with a **Minimum time** later than the maximum. |
| **Equals another field** (`equals_field`) | Off | Supported on all field types. **Field to compare**: any other field on the same page or an earlier page (later pages excluded). **Ignore uppercase and lowercase differences**: `Off` by default (applies to string fields). Default message: `This value does not match.` | Rejects values that do not match the selected target field. |
| **WordPress username format** (`wordpress_username_format`) | Off | Supported on **Textfield** (**Text**, **Email**). No extra parameters. Default message: `Enter a valid WordPress username.` | Rejects usernames longer than 60 characters or containing characters outside ASCII letters, digits, `_`, `.`, `@`, `-`, and single spaces. |
| **Available WordPress username** (`wordpress_username_available`) | Off | Supported on **Textfield** (**Text**, **Email**). Server-only; no extra parameters. Default message: `This username is already registered.` | Rejects submissions when a WordPress account already uses the entered username. |
| **Available WordPress email** (`wordpress_email_available`) | Off | Supported on **Textfield** (**Email**). Server-only; no extra parameters. Default message: `This email address is already registered.` | Rejects submissions when a WordPress account already uses the entered email address. |
| **Custom formula** (`custom_formula`) | Off | Supported on all field types (repeatable). **Validation formula**: Boolean `=expression` up to `4,096` characters; supports `%value%`, earlier fields (including earlier **Password** fields), `today()`, and `now()`. Default message: `This value is invalid.` | Rejects values whenever the formula returns `false` or fails to evaluate to a Boolean. |

### Mandatory format rules

Each specialized **Textfield** input type includes one mandatory format rule that cannot be removed. You can customize its **Validation message** in the **Validation rules** modal.

| Setting | Default | Values and behavior | Effect |
| --- | --- | --- | --- |
| **Email format** (`email_format`) | On for **Textfield** (**Email**) | Mandatory singleton. Requires no whitespace and at least one dot in the domain. Default message: `Enter a valid email address.` | Rejects malformed email addresses and short-circuits secondary rules. |
| **Phone format** (`phone_format`) | On for **Textfield** (**Phone**) | Mandatory singleton. Requires at least 5 ASCII digits (formatting characters allowed). Default message: `Enter a valid phone number.` | Rejects values with fewer than 5 digits and short-circuits secondary rules. |
| **Web address format** (`url_format`) | On for **Textfield** (**URL**) | Mandatory singleton. Accepts `http://` or `https://` URLs and protocol-free ASCII domains or IPv4 hosts with optional port (`1` to `65535`); rejects `localhost`, IPv6, spaces, and non-ASCII hosts. Default message: `Enter a valid web address.` | Rejects invalid web addresses and short-circuits secondary rules. |
| **Integer format** (`integer_format`) | On for **Textfield** (**Integer**) | Mandatory singleton. Accepts optional `-` and ASCII digits up to 15 significant digits. Default message: `Enter a valid integer.` | Rejects non-integer input and short-circuits secondary rules. |
| **Date format** (`date_format`) | On for **Textfield** (**Date**) | Mandatory singleton. Accepts valid Gregorian dates (`0001` to `9999`) matching the field's **Format** > **Pattern** (`DD.MM.YYYY`, `DD/MM/YYYY`, `MM/DD/YYYY`, or `YYYY-MM-DD`) or canonical `YYYY-MM-DD`. Default message: `Enter a valid date.` | Rejects impossible or unparseable dates and short-circuits secondary rules. |
| **Time format** (`time_format`) | On for **Textfield** (**Time**) | Mandatory singleton. Accepts valid 24-hour times (`00:00` to `23:59`) or the field's configured `HH.MM` or 12-hour `HH:MM AM/PM` format. Default message: `Enter a valid time.` | Rejects unparseable or out-of-range times and short-circuits secondary rules. |
| **Decimal format** (`decimal_format`) | On for **Textfield** (**Decimal**) | Mandatory singleton. Accepts numbers within the field's configured decimal places (up to 15 significant digits and up to 15 fractional digits) using configured or unambiguous decimal and grouping separators. Default message: `Enter a valid decimal value.` | Rejects unparseable or over-precision decimals and short-circuits secondary rules. |
| **Currency amount format** (`currency_format`) | On for **Textfield** (**Currency Amount**) | Mandatory singleton. Same numeric limits as **Decimal format**, plus optional single leading or trailing match for the configured currency symbol. Default message: `Enter a valid currency amount.` | Rejects invalid currency amounts and short-circuits secondary rules. |

## Conditional visibility

Inside the **Forms** editor, supported blocks display a **Visibility** panel in the **Block** settings sidebar with a **Show when** field. Leave **Show when** empty to always display the block.

### Supported blocks

PressWOW Forms supports **Visibility** on three categories of blocks inside a form:

- **Form Page** (`pwforms/page`)
- All six field blocks: **Textfield** (`pwforms/textfield`), **Textarea** (`pwforms/textarea`), **Single Checkbox** (`pwforms/single-checkbox`), **Multiple Checkboxes** (`pwforms/multiple-checkboxes`), **Radio Buttons** (`pwforms/radio-buttons`), and **Dropdown** (`pwforms/dropdown`)
- Eleven core content and layout blocks: **Paragraph** (`core/paragraph`), **Heading** (`core/heading`), **Image** (`core/image`), **List** (`core/list`), **List Item** (`core/list-item`), **Quote** (`core/quote`), **Separator** (`core/separator`), **Spacer** (`core/spacer`), **Columns** (`core/columns`, including **Form Columns**), **Column** (`core/column`), and **Group** (`core/group`)

### Condition rules and submit behavior

Visibility conditions follow strict evaluation and submission rules:

- **Boolean formula required:** A **Show when** condition must start with `=` and return `true` or `false` (for example, `=%country% == 'CH'`). Conditions that return a non-Boolean value or trigger an error evaluate as hidden.
- **Earlier fields only:** A condition can reference only fields that appear earlier in document order. Referencing the same field or any later field produces an editor diagnostic and blocks visibility evaluation.
- **Container inheritance:** Any block nested inside a hidden **Form Page**, **Columns**, **Column**, or **Group** stays hidden even if its own **Show when** condition evaluates to `true`.
- **Hidden fields on submit:** During server evaluation, hidden fields reset to empty (`""`, or `[]` for **Multiple Checkboxes**) so later formulas and conditions cannot read hidden values. Hidden fields skip all validation rules (including **Required**) and are omitted from stored submissions and action contexts.
- **Hidden pages on submit:** In multi-page forms, hidden **Form Page** blocks are skipped during navigation and excluded from the required completion route.
