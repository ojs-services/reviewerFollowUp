# Reviewer Invitation & Review Follow-Up

**English** · [Türkçe](README_TR.md)

Generic plugin for **OJS 3.3** (3.3.0-14 or newer). It reminds reviewers who have not answered a review invitation, or who accepted but have not submitted their review, manually from the reviewer list or automatically by rules, and logs every attempt.

- Version 1.0.1.1 · License GNU GPL v3 (`LICENSE`) · Author: OJS Services <info@ojs-services.com>
- Tested on OJS 3.3.0-22 (PHP 8.2 and PHP 7.4 syntax). Code targets PHP 7.3+.

## Installation

1. Settings → Website → Plugins → **Upload a New Plugin**, choose `reviewerFollowUp-ojs3.3-1.0.1.1.tar.gz`.
2. Enable **Reviewer Invitation & Review Follow-Up** in the Generic Plugins list.
3. Optional: open its **Settings** to switch on automatic reminders.

No `config.inc.php` change, server cron job or file-system access is required. Copying the folder to `plugins/generic/reviewerFollowUp` also works: the plugin creates its tables and email templates itself when it is enabled. Upgrades: use **Upgrade** on the plugin row with the new package.

## Manual reminders

Review stage → reviewer row → open the row (▸) → **Send Reminder**. The button appears only for assignments that are still waiting on the reviewer: not declined, not cancelled, not completed, in the current review round. The modal shows the invitation, response, acceptance and due dates and the last reminder (from this plugin or from OJS), picks the template by the reviewer's state (invitation not answered → `REVIEWER_FOLLOWUP_INVITE`, accepted → `REVIEWER_FOLLOWUP_REVIEW`) and lets you edit subject and message. Disabled reviewer accounts cannot be reminded. Who may send: the same roles as OJS's own reviewer tools (journal managers, assigned section editors and assigned assistants of the review stage; never a user who is an author of the submission).

**Extending the deadline in the same window:** the modal shows the deadline that applies (the response deadline while the invitation is unanswered, the review due date after acceptance). When it has passed, a new date is proposed (today plus the number of days set in the plugin settings, 7 by default) and selected; otherwise "keep the deadline" is selected. If you choose a new date:
- the date is saved first, then the email is sent; if the email fails, the new date stays and you are told so;
- the old date in the subject and message is replaced with the new one; if the text does not contain the current deadline, the modal says so, and you can add the new date yourself;
- extending the response deadline moves the review due date by the same number of days;
- dates in the past are refused;
- the "days before the deadline" rule can be sent once more for the new date;
- the change appears in the submission's Activity Log, with OJS's own text;
- if the reviewer answers while the window is open, nothing is changed or sent.

OJS's own Edit window for review dates is unchanged. Automatic reminders never change a deadline.

**Difference from OJS's own "Send Reminder" link:** OJS shows its link only after a deadline has passed and always uses the "you agreed to review" text, even when the reviewer never answered. This plugin's button is available as long as the assignment is open and chooses the right text. OJS's link stays untouched; both can be used.

## Previously invited reviewers

In **Add Reviewer**, a box above the reviewer list shows who was invited to this submission before, with the round and date: removed before answering, cancelled after accepting, declined, or completed. Those reviewers are also marked in the list. This is for information only: the plugin does not block the selection. Declines, cancellations and completed reviews are shown from OJS's own records, including those from before the plugin was installed. Invitations removed before the reviewer answered are recorded only from the plugin's installation (or upgrade to 1.0.1.1) on, because OJS deletes them; the plugin stores only ids and dates, no names or email addresses. Only users who can open the Add Reviewer form see it, never an author of the submission.

## Automatic reminders (off by default)

Per journal, in the plugin settings. Each value is in days, 0 turns the rule off:

| Rule | Sent when |
|---|---|
| Invitation not answered: first / second reminder | X / Y days after the invitation |
| Days before the response deadline | the response deadline is that many days away |
| Invitation accepted but review not yet submitted: first / second reminder | X / Y days after acceptance |
| Days before the review due date | the due date is that many days away (`{$daysRemaining}` in the template) |

Safeguards:
- Rules only apply to assignments created after automatic reminders were switched on (can be changed).
- Each rule is sent at most once per assignment.
- Nothing goes out when any reminder reached the reviewer in the last 24 hours (plugin or OJS's own link; adjustable).
- A reminder more than 3 days late is skipped instead of sent.

The settings page shows this journal's last automatic run (time and counts), a warning when OJS's own automatic review reminders are also on, the upcoming automatic reminders (who will be emailed on the next run) and the recently sent reminders.

### When do automatic reminders run?

- **Acron** (OJS's built-in scheduler plugin, usually enabled) runs them once a day. After installing, enable the plugin once so Acron picks up the task.
- If Acron is off, any logged-in visit to an OJS back-office page triggers a run at most once an hour (only when automatic reminders are on in at least one journal).
- Optional real cron: `php tools/runScheduledTasks.php plugins/generic/reviewerFollowUp/scheduledTasks.xml`

Runs never overlap: the plugin holds a lock that expires by itself after 15 minutes if a run crashes.

## Email templates

`REVIEWER_FOLLOWUP_INVITE`, `REVIEWER_FOLLOWUP_REVIEW`, `REVIEWER_FOLLOWUP_DUE_SOON`, `REVIEWER_FOLLOWUP_RESPONSE_DUE`, editable under Settings → Workflow → Emails. Each reminder always uses the plugin's own template: invitation reminders `REVIEWER_FOLLOWUP_INVITE`, review reminders `REVIEWER_FOLLOWUP_REVIEW`, "due date approaching" `REVIEWER_FOLLOWUP_DUE_SOON`, "response deadline approaching" `REVIEWER_FOLLOWUP_RESPONSE_DUE`. Language, as in OJS's own email forms: a manual reminder is prepared in the editor's interface language; automatic reminders use the journal's primary language. If the template has no text in that language, the journal's primary language and then English are used.

Variables: `{$reviewerName}`, `{$reviewerUserName}`, `{$submissionTitle}`, `{$submissionReviewUrl}`, `{$responseDueDate}`, `{$reviewDueDate}`, `{$daysRemaining}`, `{$passwordResetUrl}`, `{$contextName}`, `{$editorialContactSignature}`. With one-click reviewer access enabled in the journal, the review link carries an access key (as in OJS).

## Records

Every attempt (sent, failed, skipped) is written to the plugin's own log; sent reminders also appear in the submission's Activity Log. "Sent" means the OJS mail system accepted the message; delivery to the inbox cannot be confirmed. Sending a reminder does not change OJS's review assignment data; the only change the plugin makes there is a new deadline the editor chooses in the reminder window (response and review due dates). Its tables (`reviewer_followup_log`, `reviewer_followup_sent`, `reviewer_followup_removed`) are kept when the plugin is disabled or removed.

The internal plugin name stays `reviewerFollowUp` (folder, settings, tables, template keys).

## Translations

English, Turkish, Spanish. In any other interface language the plugin's texts appear in English.

Changes: [CHANGELOG.md](CHANGELOG.md)

---

Developed by OJS Services — https://ojs-services.com · info@ojs-services.com
