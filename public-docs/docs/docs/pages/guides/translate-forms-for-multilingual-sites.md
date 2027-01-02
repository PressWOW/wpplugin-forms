---
# docs-prior-knowledge: Runs PressWOW Multi-Language alongside PressWOW Forms, or maintains a multilingual WordPress site.
# docs-task: Translate reusable forms and deliver notification emails in the visitor's active language.
# docs-goal: Choose and operate linked mode, integrated mode, or off mode for forms, understand picker fallback and synchronized settings, and confirm localized email delivery.
# docs-scope: Linked mode (linked translations, synchronized redirect/label position/actions, picker fallback), integrated mode (single form with projected content), off mode, why submissions remain untranslated, and locale-aware notification emails.
# docs-out-of-scope: Installing or configuring PressWOW Multi-Language itself or internal provider PHP interfaces.
title: Translate forms for multilingual sites
order: 70
seo:
  description: Translate forms with PressWOW Multi-Language in linked, integrated, or off mode and send notification emails in the visitor's active locale.
---

PressWOW Forms integrates with PressWOW Multi-Language so you can translate reusable forms and display the matching language on each page. Even without PressWOW Multi-Language, PressWOW Forms captures the active WordPress locale of the rendered page so notification emails use the visitor’s language and date format.

## Prerequisites

Before you translate forms, make sure your site meets these requirements:

- PressWOW Forms is active and you have at least one published form under **Forms**.
- If you want to manage forms in linked mode, integrated mode, or off mode, PressWOW Multi-Language is installed and active. If you use another multilingual plugin that sets the active WordPress locale on the frontend, skip directly to [Locale-aware notification emails](#locale-aware-notification-emails).

## Choose a translation mode for forms

PressWOW Forms registers its forms post type with PressWOW Multi-Language so you can choose linked mode, integrated mode, or off mode in PressWOW Multi-Language settings. Each mode changes how WordPress stores form records, how form settings behave, and what editors see in the **Form** block picker.

The following table compares the three modes for **Forms**.

| Mode | Form storage | Settings behavior | **Form** block picker |
| --- | --- | --- | --- |
| **Linked mode** | One form record for each language, linked in a translation group | **Redirect URL**, **Label position**, and **Actions** copy and stay synchronized across linked translations | Shows one entry for each translation group in the page’s language, with fallback if no published translation exists |
| **Integrated mode** | One shared form record containing language-tagged content | One set of form settings applies to all languages | Shows the single form record with no sibling translations |
| **Off mode** | Untranslated form records with raw content preserved | One set of form settings for each form | Shows all published forms normally |

## Translate forms in linked mode

In linked mode, each language has its own reusable form record linked to the other translations in a group. Use linked mode when separate editors manage each language’s form fields, or when translated forms need different field structures or wording alongside the same submission workflow.

### How linked form settings synchronize

When you create a linked translation of a form in PressWOW Multi-Language, PressWOW Forms copies three form-level settings to the new translation and keeps them synchronized across the translation group whenever you save changes:

- **Label position** in **Form settings** > **General**
- **Actions** in **Form settings** > **Actions**
- **Redirect URL** in **Form settings** > **Confirmation**

If one translated page needs a different redirect URL, label position, or action list than the rest of the group, customize that placement in Gutenberg by opening **Override form settings** on the **Form** block. For details about placement overrides and form settings, see [Plugin and form settings](../reference/settings.md).

### Create and embed a linked form

To translate a form in linked mode and embed it on translated pages, complete these steps:

1. In PressWOW Multi-Language settings, set the mode for **Forms** to linked mode.
2. In WordPress Admin, open **Forms** and create a linked translation of your published form in the language you want.
3. In Gutenberg, translate the form title and visible form text, then select **Publish**.
4. Open a page or post in that language and insert a **Form** block.
5. In the **Selected form** dropdown, select your form, then save or publish the page.

:::note
Publish every translated form you want visitors to see. Draft translations do not render on the frontend, so visitors see the fallback form instead.
:::

### How the Form block resolves translations and fallbacks

When a page with a **Form** block renders on the frontend or in the Gutenberg editor preview, PressWOW Forms resolves which linked translation to display in this order:

1. The published translation that matches the host page’s language.
2. The published translation that matches the current active language, when the form renders outside a post with an assigned language.
3. The originally saved form, if no published translation exists for that language.

The **Selected form** dropdown in Gutenberg follows the same group-aware rules. It lists published forms matching the host page’s language (or the current active language) and collapses linked translations into one choice so editors do not see duplicate entries. If a **Form** block already points to a published form that has no published translation in the page’s language, PressWOW Forms keeps that saved form in the dropdown as a fallback so the existing selection stays intact. Selecting **Edit form** in the block toolbar opens the resolved translation for the current page.

## Translate forms in integrated mode

In integrated mode, you maintain one form record for all languages instead of creating separate translation posts. Use integrated mode when every language shares the same form layout and fields, and you prefer to edit all language variants in one place.

To configure and embed a form in integrated mode, complete these steps:

1. In PressWOW Multi-Language settings, set the mode for **Forms** to integrated mode.
2. In WordPress Admin, open **Forms** and edit your form in Gutenberg.
3. Add PressWOW Multi-Language language tags (for example, `[en]Message[/en][de]Nachricht[/de]`) to the form’s field labels, headings, and text content, then select **Save** or **Publish**.
4. Embed the **Form** block on your pages as usual.

When a visitor loads a page, PressWOW Forms projects the form content for the active language. Visitors see only the labels, messages, and buttons for their language, and field validation uses those projected labels. Because only one form record exists, PressWOW Forms creates no sibling translations and the **Form** block picker lists the form once.

## Use forms in off mode

In off mode, PressWOW Multi-Language leaves **Forms** untranslated. If your forms stay in one shared language across the site, or if you prefer to create and embed separate unlinked forms manually for each language, use off mode.

PressWOW Forms keeps the raw form content as saved without stripping or projecting language tags. The **Selected form** dropdown in the **Form** block lists all published forms normally without language filtering or translation groups.

## Why submissions stay untranslated

Records under **Forms** > **Submissions** are private, immutable audit records and remain untranslated in all translation modes. PressWOW Forms does not register submissions as a translatable post type.

PressWOW Forms stores each submission once in the **Submissions** list table with the submitted values, the field labels rendered to the visitor, the source page details, and the recorded action results. Keeping submissions untranslated prevents duplicate records and preserves an exact record of what the visitor submitted. For more about how PressWOW Forms stores and retains submissions, see [Plugin and form settings](../reference/settings.md).

## Locale-aware notification emails

PressWOW Forms captures the active WordPress locale of the page where the visitor views the form so notification emails match the visitor’s language and date format.

When an **Email** action runs, PressWOW Forms switches to the captured locale before resolving placeholders and building the email body, then restores the previous locale immediately after sending. As a result, notification emails apply the visitor’s active locale to these elements:

- Translated email structure strings, including the **Details** and **Fields** headings, the introductory line, the default subject prefix, and the HTML `lang` attribute.
- WordPress date and time formatting in the **Submission Date** row and in `%Submission Date%` and `%Submission Time%` placeholders.

This locale handling works both with PressWOW Multi-Language and with other multilingual WordPress plugins that set the active frontend locale. For all **Email** action options and placeholders, see [Submission actions](../reference/actions.md).

## Confirm multilingual forms and emails

After configuring your translation mode and embedding the form, verify both frontend rendering and email localization:

1. Open a translated page containing your **Form** block on the frontend in a private or logged-out browser window.
2. Confirm that the form heading, field labels, and submit button appear in the page’s language. In linked mode, if the source language appears instead, open **Forms** and verify that you published the translated form rather than leaving it as a draft.
3. Fill out the form and select the submit button.
4. Open the notification email sent by the **Email** action and confirm that the headings, submitted field labels, and submission date format match the page’s language.
5. In WordPress Admin, open **Forms** > **Submissions** and confirm that one untranslated submission record appears with the submitted values and delivery status in the **Results** column.
