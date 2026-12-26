# Changelog

All notable changes to Reviewer Invitation & Review Follow-Up (`reviewerFollowUp`).

## 1.0.1.1 — 2026-12-26 — OJS 3.3

- Reminder window: the deadline can be extended while sending the reminder. The new date is saved before the email goes out, the old date in the text is replaced, extending the response deadline also moves the review due date, past dates are refused, and the "days before the deadline" rule can be sent once more for the new date. The window warns when the email text does not contain the current deadline. The change is recorded in the Activity Log with OJS's own text.
- New setting: number of days proposed for a new deadline (default 7, 0 = no proposal).
- Add Reviewer: a box lists the reviewers invited to this submission before (removed before answering, cancelled after accepting, declined, completed; with round and date), and marks them in the list. Information only; the selection is not blocked. Declines and completed reviews show from OJS's records, also from before installation; removed invitations are recorded from installation or upgrade on. Not shown to authors of the submission.
- New table `reviewer_followup_removed` (ids and dates only), created automatically on upgrade and kept when the plugin is disabled or removed. Merging user accounts moves its records.

## 1.0.0.7 — 2026-11-27 — OJS 3.3

- Settings status panel: the last-run time now belongs to this journal, like the counts next to it (it used to show the site-wide run time).
- The panel says when automatic reminders are off for this journal.

## 1.0.0.6 — 2026-11-26 — OJS 3.3

- Interface languages without a translation now show the plugin's texts in English instead of raw keys.
- `version.xml` declares OJS 3.3 compatibility.
- Turkish README moved to `README_TR.md`; this changelog added.

## 1.0.0.5 — 2026-09-24 — OJS 3.3

- Simpler settings page: each reminder always uses its own email template.
- Test mode and the per-run email limit field removed.
- Clearer rule labels and status texts.

## 1.0.0.4 — 2026-09-24 — OJS 3.3

- Manual reminders are prepared in the editor's interface language, as in OJS's own email forms.

## 1.0.0.3 — 2026-09-24 — OJS 3.3

- Email templates show the username on its own line.

## 1.0.0.2 — 2026-09-24 — OJS 3.3

- New displayed name: "Reviewer Invitation & Review Follow-Up".

## 1.0.0.1 — 2026-09-24 — OJS 3.3

- Fewer emails per run when reminders are triggered by page visits.

## 1.0.0.0 — 2026-09-24 — OJS 3.3

- First release: manual "Send Reminder" button, automatic reminder rules, activity log entries and the plugin's own email templates.
