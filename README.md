# Writing feedback

An independent Moodle 5.3+ activity for essay practice with Groq AI feedback. Students write plain text, save drafts, submit essays, and revise previous submissions. No gradebook score is created.

## Installation

1. Copy this directory to `public/mod/writingfeedback`.
2. Back up the database and moodledata. Open **Site administration → Notifications** and review pending changes before installing. Do not run a general upgrade without reviewing unrelated plugins.
3. Add **Writing feedback** to a course. Set the essay question, feedback criteria, word limits, optional writing duration, and submission allowance. Enter a Groq API key for this activity.
4. PHP cURL, Sodium, outbound HTTPS to `api.groq.com`, and a writable Moodle encryption-key directory are required. Use HTTPS for remote students.

No Speaking feedback dependency, core changes, theme overrides, audio processing, document extraction, or cron worker is required.

## Writing behavior

- Default: untimed, unlimited submissions, minimum words disabled, maximum 1,000 words. Teachers can choose a maximum up to 5,000 words; minimum must not exceed maximum. All essays have a 50,000 Unicode-character cap.
- A word is a nonempty run separated by Unicode separator/control characters or en/em dashes. Literal HTML is treated as essay text, never markup. The browser and server use the same counting rules; the server decides whether submission is valid.
- **Start writing** creates one draft per student/activity. Autosave runs after 800 ms without typing and every five seconds while changes remain. **Save draft** saves explicitly. Successful saves show confirmation; failures retain text on the page and show an error. Leaving with unsaved changes triggers a browser warning. There is no offline or browser-local persistence.
- Concurrent tabs use draft IDs and revision numbers. Stale saves are rejected, preserving local text for copying. **Reload saved draft** replaces local text after confirmation.
- Activity instructions, feedback criteria, word limits, and duration are snapshotted when the draft starts. Later setting changes apply to new/restarted drafts. The submission allowance is checked against current activity settings.
- Timed writing accepts 1–180 minutes. Starting establishes a server deadline which continues while away. At expiry the editor becomes read-only and the server rejects further saves. Only the last successfully saved essay can be submitted. Unsaved text remains visible for copying, alongside a separate saved-essay preview. Network delays can cause final changes to miss the deadline.
- Expiry does not automatically submit or call the provider. Word limits still apply. Restarting requires confirmation, clears the draft, and starts a fresh timer. This is practice, not a secure or proctored exam; pasting and restarting are allowed.
- **Get feedback** saves pending edits if time permits, then atomically submits the saved draft. Repeated submission requests with the same token return the existing attempt. Draft saves, restarts, and feedback retries do not consume additional attempts.
- **Revise as new attempt** copies a submitted essay into a fresh draft, with a new timer if configured. Replacing an existing draft requires confirmation. Submitting the revision consumes another attempt and preserves its source-attempt reference.
- Submitted essays are immutable. Students see their own history. Teachers review submitted work, respecting group restrictions. Unsubmitted drafts are not included in teacher reports.
- Teachers with the separate deletion capability can delete submissions via a POST confirmation. Deletion frees an attempt allowance, clears references to that source attempt, and recalculates automatic completion. Copies already made for revisions remain. Manual completion and teacher overrides are preserved.

## AI feedback and credentials

Feedback uses Groq `openai/gpt-oss-120b`, low reasoning effort, no tools, no displayed reasoning, and up to 4,096 completion tokens. Feedback covers task response, strengths, organization, grammar, vocabulary, selected corrections, and next steps. Teachers can customize the prompt. AI feedback can be wrong and does not establish authorship or detect plagiarism.

Only explicit submission/feedback requests send essays to Groq. Draft saves remain in Moodle. The task and essay are JSON data in a user message, separate from the teacher's system criteria. The UI displays only normal assistant content sanitized by Moodle's Markdown renderer. Credentials, raw provider errors, and prompts are not included in learner AJAX responses.

Keys use Moodle `core\encryption` in a separate table. Blank retains the key; explicit clear removes it. Backups and duplication never include keys. Restored activities require a new key. Securely back up Moodle's encryption-key directory (`secretdataroot/key`, or `dataroot/secret/key`); a database backup alone cannot recover encrypted keys.

One provider call per student/activity and two per activity may run concurrently. Calls have 10-second connection and 90-second overall timeouts; PHP raises its execution limit to 120 seconds. Busy/rate-limited submissions remain saved for explicit retry. Provider timeouts can be ambiguous and retries may incur another provider charge. There is no sitewide quota or queue. Configure PHP/proxy timeouts and Groq capacity accordingly.

## Data lifecycle

Drafts, submitted essays, task snapshots, and feedback persist until explicit draft replacement, authorized submission deletion, course reset, activity deletion, or Moodle privacy deletion. Drafts are not automatically purged. Backups include drafts and attempts only with user data enabled; restore remaps user IDs and revision links, assigns fresh submission tokens, and retains timer deadlines with Moodle's restore date offset. Instruction attachments use Moodle File API access checks.

Privacy API discovery/export/deletion covers draft-only users as well as submitted work. Moodle deletion cannot remove content already retained by Groq; configure the site's external processing policy accordingly.

## Developer validation

From the Moodle root, using the isolated PHPUnit configuration:

```text
php public/admin/tool/phpunit/cli/init.php
php vendor/bin/phpunit --test-suffix=_test.php public/mod/writingfeedback/tests
node --test public/mod/writingfeedback/tests/editor_test.mjs
node_modules/.bin/grunt amd --root=public/mod/writingfeedback
node_modules/.bin/grunt stylelint:css --root=public/mod/writingfeedback
```

On Windows use `grunt.cmd`. The JavaScript tests use the Moodle checkout's existing jsdom dependency. Automated tests use fake keys and mocked provider responses. See `tests/manual-checks.md` for browser acceptance and `tests/validation.md` for actual results.

### AJAX contract

`mod_writingfeedback_attempt` accepts `cmid`, `action`, optional `draftid`, `revision`, `essay`, `attemptid`, `token`, and `page`. Actions: `load`, `start`, `save`, `restart`, `revise`, `submit`, `feedback`, `status`, `list`. Every operation validates module context, availability, the view/submit capabilities, and session key; submission access checks ownership and activity scope.

`save`, `restart`, `revise`, and `submit` validate draft identity and revision. `revise` also requires an owned source attempt. `submit` uses a 16–64 character alphanumeric/hyphen token for idempotency. `feedback` retries the same submission and skips completed results. Responses contain learner-visible draft/attempt data and current submission count; `list` is paginated at 25 entries.
