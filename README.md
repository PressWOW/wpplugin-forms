# PressWOW Forms

Build reusable forms in the WordPress block editor. Embed a form with page-specific settings, validate calculated fields and collect single-page or multi-page responses. Actions support email, webhooks, MailerLite and single-site user registration.

Requires WordPress 7.2+ and PHP 8.5+. PressWOW Multi-Language and Akismet are optional. WordPress checks for updates through PressWOW Console.

For development, use Node 26 and pnpm 12.30.1. Run `composer install` and `pnpm install --frozen-lockfile`, then `composer qa`, `composer test:unit` and `pnpm run release:gate`.

See [Architecture](docs/architecture.md), [Integration](docs/integration.md) and [Testing](docs/testing.md).

Licensed under the [MIT License](LICENSE.md).
