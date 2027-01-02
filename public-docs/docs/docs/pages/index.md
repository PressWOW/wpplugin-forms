---
# docs-prior-knowledge: Familiar with WordPress Admin and Gutenberg; new to PressWOW Forms.
# docs-task: Understand what PressWOW Forms does and find the right section to build, configure, or extend forms.
# docs-goal: Grasp the reusable-form workflow and navigate directly to Guides, Reference, or Help.
# docs-scope: Plain summary of PressWOW Forms, high-level workflow overview, and routing cards to Guides, Reference, and Help.
# docs-out-of-scope: Installation instructions (reserved for draft Getting started), detailed tutorials, full settings tables, or links to draft pages.
title: PressWOW Forms
seo:
  description: Build reusable Gutenberg-native forms in WordPress with multi-page flows, validation, spam checks, email notifications, and submission actions.
---

PressWOW Forms lets you build reusable Gutenberg-native forms in WordPress, embed them across pages and posts, and process submissions with built-in spam checks and ordered actions.

## How PressWOW Forms works

A form moves through three stages in WordPress Admin and Gutenberg:

1. **Build a form:** In WordPress Admin, select **Forms** to add fields, pages, validation and formula logic, conditional visibility, and default settings in Gutenberg.
2. **Embed the form:** On any page or post, insert the **Form** block, select a published form, and optionally override its label position, confirmation redirect, or actions for that placement without changing the base form.
3. **Process submissions:** When a visitor submits a form, PressWOW Forms runs Akismet spam checks, anonymous rate limiting, and ordered actions (**Email**, **Webhook**, **MailerLite Subscribe**, and **Register User**). Select **Forms** > **Submissions** to review accepted entries, and manage personal data with WordPress privacy tools.

## Documentation sections

::::cards
:::card {"title": "Guides", "href": "./guides/index.md"}
Follow step-by-step tasks to build, embed, validate, translate, and style forms.
:::
:::card {"title": "Reference", "href": "./reference/index.md"}
Look up plugin and form settings, submission actions, formulas and validation, Gutenberg blocks, and developer APIs.
:::
:::card {"title": "Help", "href": "./help/index.md"}
Troubleshoot common form and delivery issues, or review the MIT License.
:::
::::
