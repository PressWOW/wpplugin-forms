# Architecture

## Boot and lifecycle

`presswow-forms.php` defines the five plugin constants and calls the generated `Plugin_Kernel::register_hooks()`. The kernel checks requirements and loads Composer on `plugins_loaded`. A separate `init` callback registers Console updates for admin, cron and WP-CLI even if application startup failed. Regenerate the kernel from the workspace with `scripts/sync-plugin-kernel`.

`Plugin_Kernel::register_lifecycle_hooks()` forwards network activation and deactivation to Forms. Activation registers both post types and flags active Akismet for one-time setup on `admin_init`. The callbacks schedule or clear site-specific draft and client-ID cleanup events and flush rewrites. Uninstall clears those events and client IDs on every site while preserving forms and submissions.

`Plugin` builds services lazily. Admin requests load settings and editor assets. REST controllers register on `rest_api_init` at priority 5. The Abilities API uses its category and ability initialization hooks. See [Integration](integration.md) for the public contracts.

## Form documents and rendering

Forms stores reusable documents in the private, revision-enabled `pwforms_form` post type. The three editable meta keys store redirect URL, label position and actions. On creation, `Form_Post_Type::seed_default_actions()` inserts a UUID-backed Email action addressed to the site administrator when action metadata is absent. Imports, revisions, autosaves and updates skip seeding. Removing all actions leaves the list empty.

Ten `blocks/*/block.json` manifests feed `generated/block-registry.php` and `generated/block-metadata/blocks.php` through the workspace generator `scripts/generate-metadata-registries`. Use `pwforms/button` inside `pwforms/buttons` for submit, reset, next and previous actions.

- `Form_Document_Structure_Validator` expands published, passwordless synced patterns under cycle and size limits. Pages belong at the document root. When pages exist, fields and buttons must be inside them. The editor, REST persistence and revision restore guard enforce the same structure.
- `Field_Key_Persistence` preserves field identities. Editor duplication remaps copied keys, formulas, visibility references and UUIDs together. PHP and JavaScript share fixture coverage for structured values, validation and formulas.
- `Form_Schema_Parser` compiles fields and pages. `Form_Renderer` combines the schema, embed settings and page visibility. `Field_Markup` shares control markup across render paths. Blank labels and buttons retain accessible names.
- `Multilingual_Facade` selects PressWOW Multi-Language or a neutral provider at the end of `plugins_loaded`. Linked mode resolves translations, integrated mode projects content with scoped authorization, and off mode preserves raw content. Submissions stay private and untranslated.

## Assets

Webpack builds a classic editor script and a native WordPress 7.2 frontend ES module from `src/js/frontend/index.js`. The frontend separates DOM serialization, formula state, messages, navigation and multi-page requests. It has no `@wordpress/*` runtime dependencies.

`Asset_Loader` registers `pwforms-frontend` with `wp_register_script_module()` and loads it on render with `wp_enqueue_script_module()`. The `script_module_data_pwforms-frontend` filter supplies the REST URL, nonce, token header and translated strings. The editor and frontend builds use separate plugin instances. `RtlCssPlugin` generates RTL stylesheets. Scoped tokens and low-specificity defaults leave button appearance to Core and the theme.

## Submission lifecycle

`Submission_Service` handles direct submissions, response creation, page saves, completion, replay and abandonment. `Submission_Validator` checks submitted fields against the applicable schema and visibility. A signed generation token binds the rendered form, source, placement, settings, digest and locale. A stale or altered generation fails before writes. Client-supplied source URLs are untrusted.

Drafts and accepted submissions share the private `pwforms_submission` post type. WordPress stores normalized values, labels, action results and replay state in post meta. The post body is a sanitized presentation summary. Administrative REST access is read/delete only. Revisions are disabled.

1. A draft pins effective settings and a verified v2 schema snapshot without password defaults. Limits are 500 fields, 100 pages, 2,000 blocks and 524,288 serialized bytes. Missing or invalid snapshots fail closed.
2. Page saves require a response token. Editing an earlier page invalidates later history. Completion validates the visited route before publishing. A repeated attempt with the same payload can replay its stored receipt. Conflicting retries fail with HTTP 409.
3. Akismet and the anonymous rate limit use the ordinary success receipt for rejected submissions. The limiter checks for ten published records in the previous hour using a bounded query on the private client ID. Authenticated users are exempt.
4. Accepted submissions run the configured actions. `Action_Definition_Validator` checks definitions and outputs. `Action_Planner` resolves field references and dependency order. `Action_Runner` enforces the action deadline and stops on blocking failure. Only opted-in sensitive actions receive scoped credentials. Email uses the captured render locale and restores the caller's locale afterward.

## Retention and privacy

`Draft_Retention` assigns a seven-day expiry by default. Missing, invalid or expired timestamps deny continuation. Hourly cleanup runs in bounded batches under a database- and site-scoped lock. Daily cleanup removes expired client IDs without scanning the options table. Admin requests repair missing schedules.

`Submission_Privacy` primes caches by batch across draft, published, private and trashed records. It matches complete email addresses in payloads and masks matches in stored payloads and summaries while retaining action audits.
