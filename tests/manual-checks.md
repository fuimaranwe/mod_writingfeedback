# Browser acceptance checks

Use an enrolled student and a teacher with report access in a test course. Configure a fake key for failure checks; use an explicitly supplied working Groq key for live feedback.

1. Add an activity as teacher. Check editor instructions/attachments, prompt, word limits, timer, attempts, groups, and completion. Reopen settings: the key is not populated. Invalid word ranges and durations fail validation.
2. As student, start untimed writing. Type/paste paragraphs and Unicode punctuation. Confirm word counts, autosave, explicit save, and restoration after refreshing/reopening the page.
3. Open the draft in two tabs. Save in one; edit/save in the other. Confirm the conflict message preserves local text and stops further saves. Copy text and reload the saved draft.
4. Disconnect the network while typing. Confirm save failure, retained editor text, and navigation warning. Reconnect and save or reload after conflict recovery.
5. Set a one-minute activity. Start, leave, and return; the deadline must not restart. At expiry editing stops. Unsaved local text must be distinguishable from the saved submission. Late API saves fail. A short frozen essay fails word limits; restarting clears it after confirmation.
6. Submit a valid essay. Double-click or interrupt the response: there must be only one submission. Provider failure leaves history and retry available. Retry generates feedback without another allowance; completed results are not regenerated.
7. Revise a submitted essay. Confirm replacement if a draft exists. Submit the revision and verify old text/feedback remain unchanged and the new attempt identifies its source.
8. Teacher reports show permitted students only; test separate groups, name search, and direct access to another group's deletion URL. GET requests cannot delete. Confirm deletion recalculates completion and frees an allowance. Draft copies remain.
9. Verify student access is denied for another student's attempt, another activity's IDs, hidden/unavailable activities, and invalid session keys.
10. Back up/restore with and without user data. Check drafts, feedback, revision mapping, instructions/files, and missing credentials. Course reset and privacy deletion remove draft and submission data.
11. Check keyboard-only editing and controls, visible focus, announced save/error status, 200% zoom, and a narrow mobile viewport. No horizontal overflow; expired essay remains selectable for copying.
12. With a working key, submit a fictional essay and verify constructive writing feedback, selected corrections, no gradebook score, and optional completion. Do not use real student data for this check.
