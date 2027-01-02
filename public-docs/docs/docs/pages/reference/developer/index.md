---
# docs-prior-knowledge: WordPress developer or agent integrating with PressWOW Forms programmatically.
# docs-task: Find the exact programmatic reference for Abilities, REST API, PHP hooks, custom actions, validation rules, constants, or CSS tokens.
# docs-goal: Open the exact developer contract page needed for integration.
# docs-scope: Routing cards to Abilities API and REST API, PHP hooks and extensibility, and Constants, identifiers, and CSS tokens.
# docs-out-of-scope: User interface tutorials or user settings tables.
title: Developer reference
order: 50
seo:
  description: Programmatic reference for PressWOW Forms covering WordPress Abilities API, REST API endpoints, PHP hooks, custom actions, constants, and CSS tokens.
---

WordPress developers and agents can use these pages to integrate with PressWOW Forms through the WordPress Abilities API, REST endpoints, PHP hooks, or theme stylesheets.

::::cards
:::card {"title": "Abilities API and REST API", "href": "./abilities-and-rest-api.md"}
Inspect all three WordPress Abilities API entries, all eight `pwforms/v1` endpoints, and the `wp/v2` post-type endpoints, including authentication, signed tokens, idempotency, and error codes.
:::
:::card {"title": "PHP hooks and extensibility", "href": "./hooks-and-extensibility.md"}
Look up all 22 PHP actions and filters, build custom `Action_Type` and `Sensitive_Action_Type` handlers, register validation rules, and check WP-Cron and WordPress Privacy hooks.
:::
:::card {"title": "Constants, identifiers, and CSS tokens", "href": "./constants-identifiers-and-styling.md"}
Find plugin and PressWOW Console update constants, public post types and meta keys, safe revision restore, the `pwforms-frontend` script module, stable CSS classes, and all 40 `--pwforms-*` CSS custom properties.
:::
::::
