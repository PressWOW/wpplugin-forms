# Testing

Use PHP 8.5, Node 26 and pnpm 12.30.1. Install dependencies with `composer install` and `pnpm install --frozen-lockfile`. The workspace runner serializes Docker work. Run `./bin/check --full --no-cache` for a complete uncached check and `./bin/sync-public --check` to verify the public export.

## Tier 1 - offline

- `composer qa` validates Composer, checks the ten block manifests against both generated registries, lints PHP and runs PHPStan and PHPCS.
- `composer test:unit` runs 23 pure PHP test files under `qa/phpunittests`, including `Plugin_Boot_Smoke_Test`. PHP and Jest runners use five JSON fixtures under `tests/fixtures` for formulas, structured text, compiled validation, rule normalization and calculated validation dependencies.
- `pnpm run release:gate` builds the editor and frontend, lints JavaScript and CSS, and runs 54 Jest suites. `pnpm run test:js` loads `qa/jest.config.js`, which extends the shared config with `tests/js/jest.setup.js` and WordPress mocks in `tests/js/__mocks__/@wordpress/`. Use `tests/js/helpers/` for editor fixtures, DOM setup and React rendering.

## Tier 2 - WordPress

Run standalone Docker-backed commands through `~/projects/presswow/plugins/scripts/with-wp-env-lock`. The test site uses port 8909 and PHPUnit uses the separate `wptests_` table prefix. The development site uses 8908.

- `composer test:integration` selects the integration suite in `phpunit.xml.dist`. The 56 test files under `tests/phpunit` use shared setup in `Support/Integration_Test_Case.php`. Coverage includes capabilities, CSRF, XSS, SSRF, GDPR export and erasure, query counts and a guard against option-table LIKE scans.
- `composer test:retention:multisite` checks network activation, deactivation and uninstall on port 8910.
- `composer test:multilingual` uses the consumer marker `tests/.presswow-multilanguage-consumer` and a real PressWOW Multi-Language checkout. Set `PWMLANG_PLUGIN_PATH` to override its location. `phpunit-multilingual.xml.dist` loads `tests/bootstrap-multilingual.php` and runs three test classes in `tests/multilingual/`. Integrated and lifecycle tests precede the shared behavior test because translation creation commits the PHPUnit transaction.

## Multilingual Provider Feature Matrix

| Feature / scenario | Shared or provider-specific | PressWOW Multi-Language only |
| --- | --- | --- |
| Provider exclusivity assertion | Shared | Required |
| Linked host and current-language resolution | Shared | Required |
| Picker filtering, translation IDs and selected-form fallback | Shared | Required |
| Initial settings copy and frontend rendering | Shared | Required |
| Linked settings synchronization and post-type eligibility | Provider-specific (PressWOW Multi-Language) | Required |
| Integrated projection from one record without sibling IDs | Provider-specific (PressWOW Multi-Language) | Required |
| Inactive membership repair, reactivation and stale cache removal | Provider-specific (PressWOW Multi-Language) | Required |
| Off mode preserves raw content and picker visibility | Provider-specific (PressWOW Multi-Language) | Required |

## Tier 3 - browser journeys

`pnpm run test:e2e` runs 17 Playwright specs under `tests/e2e`. The wrapper installs Arabic when needed and activates the test theme and plugin once. The shared fixture in `helpers/test-fixture.js` resets state through `POST /pwforms-test/v1/reset` and reports uncaught page errors and failed assets. The test-only endpoints live in `mu-plugins/`.

`responsive-rtl-keyboard-behavior.spec.js` checks responsive layout, RTL and keyboard behavior directly in the browser. To target a spec, pass its path directly after `pnpm run test:e2e`.

## Release checks

`bin/build.php` runs the Composer release gate and the frontend install, build, lint and test scripts. It smoke-tests the release ZIP. Run the full check separately for browser coverage. The build script does not regenerate or validate the translation POT.
