# Testing

## Suites and Tooling Notes

PressWOW Forms runs workspace PHP, Node, and browser suites across `qa/phpunittests` (`composer test:unit`), `tests/phpunit` (`composer test:integration`), `composer test`, Jest (`tests/js`), and Playwright (`tests/e2e`). Wrap every Docker-backed check sequentially with `~/projects/presswow/plugins/scripts/with-wp-env-lock`.

Plugin-specific gates, helpers, and intentional differences:

- `composer qa` includes `@registry:check`, which verifies all 11 `blocks/*/block.json` manifests match `generated/block-registry.php` and `generated/block-metadata/blocks.php` in exact descriptor order (`Generated_Registry_Test`).
- `phpcs.xml.dist` excludes `WordPress.Files.FileName` for PSR-4 filenames and checks `uninstall.php` plus `WordPress.WP.I18n` (`presswow-forms`).
- `phpstan.neon.dist` runs level 6 with `treatPhpDocTypesAsCertain: false` across plugin source, `uninstall.php`, and blocks using `qa/phpstan-stubs/plugin-constants.stub` and `qa/phpstan-stubs/akismet.stub`.
- `jest.config.js` excludes `<rootDir>/.wp-env-home/` from Jest discovery, and `npm run lint:js` enforces `--max-warnings=0`.
- `qa/phpunittests` contains 21 pure PHP test files (`beStrictAboutOutputDuringTests="true"`) covering kernel/bootstrap (`Plugin_Structure_Test`), strict-types boundaries and `uninstall.php` (`Hook_Boundary_Hardening_Test`), Console updates, generated block metadata, registry lifecycle, rules, and compiler contracts.
- `tests/phpunit` contains 66 WordPress integration test files (`tests/wp-config.php` with `WORDPRESS_TABLE_PREFIX=wptests_` so PHPUnit tables never collide with live E2E tables in `testsEnvironment: false` mode) plus `tests/fixtures/formulas.json`, `tests/phpunit/fixtures/AkismetTestStub.php`, and `SlashingRoundTripIntegrationTest`. Integration tests extend `WP_UnitTestCase` (runtime tolerates ambient test transactions). `composer test:retention:multisite` runs multisite activation/deactivation/uninstall schedule tests against `.wp-env.retention-multisite.json` (`WP_MULTISITE=1`).
- `tests/compatibility` contains 3 real-provider suites (`MultilingualProviderBehaviorTest`, `MultiLanguageLifecycleCompatibilityTest`, `MultiLanguageIntegratedCompatibilityTest`) executed via `phpunit-polylang.xml.dist` and `phpunit-multilanguage.xml.dist`.
- `tests/js` contains 58 Jest/jsdom test files (including block-icon SVG assertions in `editor-blocks.test.js`).
- `tests/e2e` contains 70 Playwright specs (shared `tests/e2e/helpers/generation-authority.js` and `validation-fixtures.js`), a required local test theme (`tests/e2e/theme/` with fluid typography `theme.json`, activated by `bin/run-wp-env-e2e.sh` after installing `ar`), and 9 test-only mu-plugins under `tests/e2e/mu-plugins/` (`pwforms-test/v1` endpoints, mail interception, DNS/HTTP interception for `example.com`, test action types `pwforms-test-{producer,ordinary,chain,blocker}`, rate-limit reset, registration policy mock, retention triggers, and raw content/revision fixtures). Integration tests intercept MailerLite and webhooks through WordPress HTTP filters; external endpoints are never called.
- `scripts/audit-admin-colors` excludes `presswow-forms`.
- Known test limits: Akismet and Reply-To email headers are verified in PHP integration rather than Playwright (and Register User multisite unavailability is verified in PHP integration rather than filtering `is_multisite()` in Playwright); `tests/e2e/register-user-edge-regressions.spec.js` retains three documented `test.fail()` cases (email-validator parity with WP, duplicate-registration anonymous quota interaction, `registration_errors` policy boundary); `bin/build.php` enforces a complete, non-stale `npm run test:e2e` run, `webpack` output (`build/editor`, `build/frontend` including CSS and RTL CSS), and regenerated translation POT before packaging.

## wp-env Ports

- Development (`.wp-env.json`): port `8908`
- Integration and Playwright E2E (`.wp-env.test.json`, includes Polylang): port `8909`
- Retention Multisite (`.wp-env.retention-multisite.json`): port `8910`

Use `KEEP_WP_ENV=1` only while diagnosing failures; test wrappers otherwise destroy their wp-env, including its Docker volumes. Pass PHPUnit/Playwright filters after `--` (for example `-- --filter <Pattern>` or `-- --grep <Pattern>`).

## Multilingual Provider Feature Matrix

| Feature / scenario | Shared or provider-specific | Polylang only | PressWOW Multi-Language only |
| --- | --- | --- | --- |
| Provider exclusivity assertion | Shared | Required | Required |
| Linked host-language form resolution | Shared | Required | Required |
| Linked hostless current-language form resolution | Shared | Required | Required |
| Language-filtered picker and translation IDs | Shared | Required | Required |
| Selected-form fallback for missing or unpublished translations | Shared | Required | Required |
| Initial form-settings copy | Shared | Required | Required |
| Public frontend rendering of private forms | Shared | Required | Required |
| Later per-language settings independence | Provider-specific (Polylang) | Required | Not applicable |
| Ongoing linked settings synchronization | Provider-specific (PressWOW Multi-Language) | Not applicable | Required |
| Form-type eligibility and copy/link field registration | Provider-specific (PressWOW Multi-Language) | Not applicable | Required |
| Integrated one-record localized rendering with no translation IDs | Provider-specific (PressWOW Multi-Language) | Not applicable | Required |
| Privileged exact inactive-membership repair and reactivation | Provider-specific (PressWOW Multi-Language) | Not applicable | Required |
| Public creation lifecycle removes an inactive stale other-group cache member | Provider-specific (PressWOW Multi-Language) | Not applicable | Required |
| Off mode preserves the saved form, raw content, empty translation IDs, and unfiltered picker visibility | Provider-specific (PressWOW Multi-Language) | Not applicable | Required |

`tests/.presswow-multilanguage-consumer` opts Forms into `bin/run-multilingual-provider-matrix.sh` and `bin/run-multilingual-wp-env-adapter.sh` (`PWMLANG_PLUGIN_PATH` overrides the sibling checkout locally; CI uses `PWMLANG_TEST_REF` and `PW_GITHUB_TOKEN`). Provider behavior suites clean up created forms and translations at teardown so repeated runs against a disposable database stay clean.

## Visual Acceptance Contract

Visual changes affecting editor canvas, block modals, document sidebar, settings modal, or public forms must preserve the 62-row contract verified under `tests/e2e/artifacts/visual-acceptance/after/` (131 PNGs + paired JSON geometry records + 4 signed Chrome spot checks; Playwright is authority for responsive breakpoints).

Core constraints and pass criteria:

- Sidebar trigger uses `PluginPostStatusInfo` (after Core status rows, before Trash) as a full-width 40px neutral button with no separate accordion, private selector, or DOM relocation.
- Desktop Forms/Dropdown modals (`>=782px`) match Core Preferences (`750px` wide, `700px` at `1440x1000`, `160px` nav width, `40px` rows, `184px` detail offset, `1px` tolerance; only detail pane scrolls). Below `782px`, settings use public `Navigator` + `Card`, and Dropdown options keep one-line table rows with local horizontal table scroll only.
- Page containers keep symmetric `16px` logical padding (`1px` tolerance); adjacent fields keep `24px` gap (`--pwforms-field-gap`); controls use `border-box`; `scrollWidth <= clientWidth` unless Core matches (M11 2px focus-ring scroll tolerance on 320px modal body). Focus indicators stay unclipped with >=2px stroke or Core focus styling.

| ID | Viewport and State | Acceptance Requirement | Status |
| --- | --- | --- | --- |
| E01 | `1440x1000`, existing single-page form unselected | Symmetric logical padding; controls and buttons inside page content box | Pass |
| E02 | `1440x1000`, page selected | Selection outline clear of controls; first/last child gaps match inset within 1px | Pass |
| E03 | `1440x1000`, new form starter | Starter fields, buttons, page boundary, and appenders align without overlap | Pass |
| E04 | `1440x1000`, field blocks (`text..radio/checkbox`) | Controls `border-box`, inside field wrapper, consistent heights and radii | Pass |
| E05 | `1440x1000`, all buttons + appenders | Previews match tokens; button appender clears last button by block gap | Pass |
| E06 | `1440x1000`, field selected/unselected | No permanent frontend-like border; selection and focus stay distinct | Pass |
| E07 | `1440x1000`, labels Left (120-char label) | Controls share column start within 1px; `16px` logical page insets preserved | Pass |
| E08 | `1440x1000`, labels Top | Consistent label-to-control gap; no duplicate inspector editor | Pass |
| E09 | `1440x1000`, labels In field | Canvas text editable, empty renders placeholder not fallback, accessible name present | Pass |
| E10 | `1440x1000`, required and optional controls | Required marker aligned/announced; optional controls have no stray space | Pass |
| E11 | `1440x1000`, empty/long/accented/Arabic/CJK labels | Empty stays empty; long/non-Latin wraps inside page without overflow | Pass |
| E12 | `1440x1000`, Radio, Checkbox, and Dropdown editing | Radio/checkbox labels canvas-editable; Dropdown keeps only placeholder canvas-editable, default/first option read-only when off | Pass |
| E13 | `1440x1000`, Form Columns (2..6 cols + legacy) | Nested controls contained within both column and page padding | Pass |
| E14 | `783x900`, selected page | Above breakpoint; no overflow; symmetric page/child gaps | Pass |
| E15 | `782x900`, selected page | At Core breakpoint; no 1px collision or clipped appender | Pass |
| E16 | `781x900` and `320x800`, selected page | Narrow stacking; appenders and buttons separate and keyboard-reachable | Pass |
| E17 | `1440x1000`, RTL editor | Logical start/end spacing mirrors; no appender overlaps buttons | Pass |
| E18 | `720x900` (200% zoom reflow) | Reflows without 2D scrolling or hidden actions | Pass |
| O01 | `1440x1000`, Dropdown placeholder on/off | 24px field gap; 40px "Manage options" button; placeholder toggle swaps placeholder/read-only preview cleanly | Pass |
| O02 | `1440x1000`, Dropdown modal CRUD/default | One-line rows (`Default, Label, Value, Up, Down, Remove`); Apply writes once preserving unknown props; Default tracks row or clears | Pass |
| O03 | `1440x1000`, Dropdown invalid draft | >=2 non-empty safe unique values required; Apply keeps modal open with error summary and focuses first invalid input | Pass |
| O04 | `783x900`, `782x900`, `781x900`, `720x900`, `320x800` | 750px desktop through 782px; rows stay one-line; only table scrolls horizontally; fixed footer aligns with body | Pass |
| O05 | `1440x1000`, Dropdown keyboard-only | Focus trapped; position-specific action names + live reorder/removal announcements; close returns focus to trigger | Pass |
| O06 | `1440x1000` RTL and `320x800` multilingual | Logical mirroring without changing option order; off-screen controls scroll into view on focus without page overflow | Pass |
| S01 | `1440x1000`, Form document tab | Full-width Core "Form settings" button, outside separate collapsible panel | Pass |
| S02 | `1440x1000`, sidebar relative order | In `PluginPostStatusInfo` after status rows and before Trash without DOM relocation | Pass |
| S03 | `1440x1000`, trigger hover/active/focus | Visible ring/border, contrast, hover, active, non-color focus outline | Pass |
| S04 | `783x900`, `782x900`, `781x900` sidebar | Remains 40px high, fits row, not clipped or moved into accordion | Pass |
| S05 | `320x800`, mobile sidebar overlay | Reachable, readable, zero horizontal overflow | Pass |
| M01 | `1440x1000`, modal General | Shell width/height, header, close, 160px nav, 40px rows, 184px offset match Core within 1px | Pass |
| M02 | `1440x1000`, General -> Actions -> Confirmation | Identical outer modal dimensions across all three tab switches without reopening | Pass |
| M03 | `1440x1000`, Actions long content | Detail pane scrolls independently; header and navigation fixed | Pass |
| M04 | `1440x1000`, Confirmation sections | Fieldset/legend semantics, Core typography, 2.5rem section rhythm, 1px logical start alignment | Pass |
| M05 | `1440x1000`, nav states | Core blue selected row + chevron without legacy rail/separator | Pass |
| M06 | `1440x1000`, modal desktop keyboard | WAI-ARIA vertical tabs (`tabindex=0/-1`), Arrow Up/Down/Home/End/Enter/Space, Escape focus return | Pass |
| M07 | `783x900`, modal desktop | Desktop geometry preserved 1px above breakpoint | Pass |
| M08 | `782x900`, modal desktop | Desktop mode active at breakpoint with no clipping | Pass |
| M09 | `781x900`, modal category view | Public `Navigator`, `Card`, `ItemGroup`, `Item`, `HStack`, `Icon`, `Text` match Core geometry | Pass |
| M10 | `781x900`, detail view and Back | Boxes within 1px; focuses Back without URL change; Back restores originating category button focus | Pass |
| M11 | `320x800`, mobile modal all views | Fills viewport, all controls reachable, no unexpected overflow | Pass |
| M12 | `320x800`, mobile RTL | Mirrored spacing and chevrons; 1px alignment parity across all three sections | Pass |
| M13 | `720x900` (200% zoom reflow) | Narrow composition without lost content, clipped controls, or 2D scroll | Pass |
| M14 | `1440x1000`, open/close focus | Focus lands on dialog frame (`focusOnMount`), background inert, `aria-label` "Form settings", returns focus | Pass |
| M15 | `1440x1000` and `320x800`, multiple Actions cards | Unique accessible card group names, position-labeled controls, reorder announcement, focus move on remove | Pass |
| F01 | `1440x1000`, single-page default | 24px field gap (+/-1px); aligned control edges inside form box | Pass |
| F02 | `320x800`, single-page default | Single-column reflow, 24px field gaps, zero horizontal overflow or clipping | Pass |
| F03 | `1440x1000` and `320x800`, Left/Top/Inside labels | Visible labels bound; In-field keeps accessible name; edges match preview within 1px | Pass |
| F04 | `1440x1000` and `320x800`, validation errors | One assertive focused summary; `aria-invalid`; unique `aria-describedby`; single-checkbox error on full row | Pass |
| F05 | `1440x1000` and `320x800`, corrected submit | Error boxes hidden, `aria-invalid=false`, active control visible, single status region | Pass |
| F06 | `1440x1000` and `320x800`, Reset with defaults | Restores defaults cleanly; moves focus to first meaningful page-1 control | Pass |
| F07 | `1440x1000` and `320x800`, multi-page initial | Non-intersecting progress, title, controls, Next, Reset; 24px field gaps | Pass |
| F08 | `1440x1000` and `320x800`, multi-page middle/final | Progress advances; Back, Next, Submit, Reset keep authored DOM/tab order | Pass |
| F09 | `1440x1000` and `320x800`, back-edit then forward | Later page replaced from server; focuses first revealed heading or first control | Pass |
| F10 | `1440x1000` and `320x800`, completion receipt | Every HTTP-200 terminal receipt obeys redirect or single `role="status"` inline notice with no rejection field | Pass |
| F11 | `1440x1000` and `320x800`, server/action error | Focused error summary, retry stays enabled, all controls contained | Pass |
| F12 | `1440x1000` and `320x800`, controls & scripts | Wrapping inside box, 1px choice alignment, accurate empty/120-char/accented/Arabic/CJK names | Pass |
| F13 | `1440x1000` and `320x800`, keyboard journey | Every enabled control reached once in DOM order with unclipped focus ring | Pass |
| F14 | `1440x1000` and `320x800`, RTL single/multi | Labels, choices, progress, button order mirror without overflow | Pass |
| F15 | `720x900` (200% zoom reflow) | Reflows without 2D scrolling, clipped errors, or hidden buttons | Pass |
| F16 | `1440x1000`, two embeds of same form | Unique DOM IDs; each `aria-describedby` targets its own form's error node | Pass |
| F17 | `1440x1000`, pending Next/Submit | `aria-busy="true"`, actions disabled without dimension shift, restored after failure | Pass |
| F18 | `1440x1000` and `320x800`, Next/Back/Reset focus | Focus moves inside revealed page (never `BODY` or hidden page); progress announced once | Pass |
