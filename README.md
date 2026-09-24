# Reviewer Follow-Up (Hakem Takibi)

Generic plugin for **OJS 3.3.0-14 or newer (3.3.0.x)**. Sends follow-up reminders to reviewers who have not answered a review invitation, or who accepted but have not submitted their review, and logs every send attempt.

> **Status: development build 1.0.0.0 (Sprint 1, skeleton).** The plugin installs its tables and email templates and has a settings page. The manual reminder button (Sprint 2) and the automatic rules and scheduler (Sprint 3) are not in this build yet: it does not send any email.

- License: GNU GPL v3 (see `LICENSE`)
- Author: OJS Services <info@ojs-services.com>
- Repository: `ojs-services/reviewerFollowUp`, branch `stable-3_3_0`, version series `1.x.x.x`

## Installation

1. Settings → Website → Plugins → **Upload a New Plugin**, choose `reviewerFollowUp-<version>.tar.gz`.
2. Enable **Reviewer Follow-Up** in the Generic Plugins list.
3. Optional: open its **Settings**.

No `config.inc.php` change, server cron job or file-system access is required. Copying the folder to `plugins/generic/reviewerFollowUp` also works: the plugin creates its tables and email templates itself the first time it is enabled.

Updating: upload the new package with **Upgrade** on the plugin's row. The package contains an `upgrade.xml`, so OJS runs the plugin installer during the upgrade.

## What it installs

| Item | Name |
|---|---|
| Tables | `reviewer_followup_log` (append-only send log), `reviewer_followup_sent` (one row per automatic rule sent, unique per review assignment and rule) |
| Email templates | `REVIEWER_FOLLOWUP_INVITE`, `REVIEWER_FOLLOWUP_REVIEW`, `REVIEWER_FOLLOWUP_DUE_SOON`, `REVIEWER_FOLLOWUP_RESPONSE_DUE`. Editable under Settings → Workflow → Emails. |
| Languages | English (`en_US`), Turkish (`tr_TR`), Spanish (`es_ES`) |

The tables are kept when the plugin is disabled or removed, so the send history is never lost.

The plugin never writes to OJS's own review assignment fields (`date_reminded`, `reminder_was_automatic`).

## Settings (per journal)

- **Automatic reminders:** off by default. Day values for each rule; 0 turns a rule off.
  - Invitation not answered: first and second reminder (days after the invitation), days before the response deadline.
  - Review accepted, not submitted: first and second reminder (days after acceptance).
  - Days before the review due date.
- **Email templates:** the template each rule sends (the plugin's templates or the matching core templates).
- **Safety:** maximum emails per run, hours to wait after any reminder to the same reviewer, "only assignments created after automatic reminders were switched on", test mode with a test address.

## Translations

| Language | Interface | Email templates | Review |
|---|---|---|---|
| English (`en_US`) | ✔ | ✔ | — |
| Turkish (`tr_TR`) | ✔ | ✔ | — |
| Spanish (`es_ES`) | ✔ | ✔ | **Waiting for Kerim's approval** (translated by the developer, not yet reviewed) |

---

## Türkçe özet

OJS 3.3.0-14 ve üzeri için genel eklenti. Değerlendirme davetini yanıtlamamış ya da kabul edip değerlendirmesini göndermemiş hakemlere hatırlatma gönderir ve her denemeyi kayda alır.

**Durum:** geliştirme sürümü 1.0.0.0 (Sprint 1, iskelet). Tablolar, e-posta şablonları ve ayarlar sayfası hazır. Elle hatırlatma butonu ve otomatik kurallar sonraki sürümlerde gelecek; bu sürüm hiç e-posta göndermez.

**Kurulum:** Ayarlar → Web Sitesi → Eklentiler → Yeni Eklenti Yükle, ardından Genel Eklentiler listesinden etkinleştirin. `config.inc.php` değişikliği, sunucu cron'u ya da dosya sistemi erişimi gerekmez. Klasörü doğrudan kopyalamak da çalışır; eklenti ilk etkinleştirildiğinde tablolarını ve şablonlarını kendisi kurar.

**İspanyolca çeviriler (`es_ES`) Kerim onayı bekliyor.**
