# Validation — 3 November 2026

Environment: Moodle 5.3+ (Build 20261013), PHP 8.3.33, MariaDB 11.4.13, Node 22.23.4, Windows.

Passed:

- Moodle PHPUnit: **21 tests, 113 assertions**, in the isolated PHPUnit database/dataroot.
- JavaScript/DOM tests: **6 passed**. Covers Unicode word counts, deadline boundaries, autosave ordering, save-before-submit, frozen saved text, stale-tab protection, and network failure recovery/navigation warnings.
- PHP syntax checks for all plugin PHP files.
- Moodle Grunt AMD production build and ESLint.
- Moodle CSS stylelint.
- Real Moodle course backup/restore: essays, feedback, persistent drafts, and revision references survive; credentials do not. Activity duplication preserves settings without copying credentials.
- Server lifecycle checks: deadline enforcement, immutable submissions, duplicate-token idempotency, word/character limits, attempts, revision lineage, provider retry/cooldown, locks/concurrency, automatic completion and deletion, group restrictions, privacy discovery/deletion, and safe output.
- AJAX entrypoint checks: session-key rejection, own-draft access, foreign draft identity rejection, safe response fields, and hidden activity denial.
- Provider response and payload tests: credentials/rate limits/network/malformed responses produce safe errors, essay data is separate from system instructions, reasoning is not displayed, and truncated feedback is rejected.
- Installed locally at version **2026110300**, after confirming it was the only pending plugin. Used Moodle's module installation API and purged caches; no core/plugin upgrades were needed for other components.
- Verified one registered module, one AJAX function, five capabilities, and all four database tables.

Not verified:

- Live Groq request: no working key was supplied or copied from another activity. All automated provider tests used fake credentials and mocked transport.
- Authenticated browser walkthrough, mobile appearance, and keyboard/screen-reader acceptance: Computer Use stopped because it could not confidently identify Chrome's current URL. No UI automation continued after that stop. Follow `manual-checks.md`.
- PHP CodeSniffer: no installed PHPCS executable was found. PHP syntax, Moodle integration tests, JavaScript lint, and CSS lint passed.

Environment notices:

- PHPUnit initialization rebuilt only its isolated test environment. Its Composer bootstrap updated Composer from 2.10.3 to 2.11.1; project dependencies were already installed.
- Existing OpenSSL configuration warnings appeared during isolated Moodle/LTI/OAuth test-environment setup. Setup completed and the writing feedback suite passed.
- Grunt reported an outdated Browserslist dataset; build and lint completed successfully.
