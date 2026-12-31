# Atomos 24-hour response monitor (StackCP)

Standalone, CLI-only companion to the existing hosted Support Center Laravel application. It does not replace `HOST-CRON.php`, routes, existing scheduler, mobile, RMA web, or credentials. Uses the application's existing, encrypted Atomos credentials and database guard. No Zendesk writes, no customer replies, and no new credentials in Git. Only the configured internal inbox receives a digest.

## Behavior

- Search export pages through active ticket statuses (`new`, `open`, `pending`, `hold`) **created within the rolling last 90 days (UTC)**. Older tickets are excluded even if still open. Solved/closed/deleted tickets are excluded and inactive local states are reconciled only after a complete scan.
- Classifies public conversation authors via Zendesk requester/user roles; ignores internal notes and known automation channels/author IDs. Unknown/ambiguous public authors and missing public conversations are counted, not blamed. Known bots using an ordinary human-looking channel must be explicitly configured by author ID. Do not assume an agent's actual identity from the custom field; it is the reported ticket owner, not necessarily the author of the last reply.
- First Reply Overdue: 24 calendar hours since the first unanswered customer message, no prior agent public reply. Agent Reply Overdue: 24 calendar hours since the first unanswered customer message in the current episode. Additional customer replies never reset that deadline. Awaiting Customer Response: 24 calendar hours since the latest public agent reply. If a new response arrives, the conversation episode changes automatically.
- Email rows contain direct links, Agent Name from the **explicit custom field ID** (drop-down tag mapped to its visible name), assigned group resolved from `group_id`, category, Zendesk status, latest public reply times, waiting time, and alert status. No customer names, addresses, message text, subject, attachments, or tokens in email. The agent's default assignee ID is never used as fallback. Missing custom value shows Unassigned. RMA classification is via configured fields and explicit tags; check the dry-run against the actual dashboard. Every active ticket within the 90-day window is scanned regardless of category.
- One combined email per run containing newly overdue episodes and previously alerted episodes due for a 24-hour reminder. No email if nothing is due. Calendar hours, including weekends; UTC calculations, PKT display. No agent-specific emails are sent.
- Two dedicated MySQL tables store derived waiting metadata, last-sent episode, and delivery reservations. Unchanged tickets use a 24-hour maximum cached analysis lifetime; due alerts are re-checked directly with Zendesk to reduce search-index staleness. The first scan may take several minutes. If scan pagination, connection, or budget fails, no digest is sent; successfully scanned cache rows can be resumed on the next pass. The 25-minute scan budget keeps repeated work bounded, although an in-flight HTTP request may take longer. A filesystem lock prevents overlapping monitor runs on the same host.
- SMTP acceptance is recorded, not assumed to be inbox delivery. If delivery outcome is uncertain or the process crashes during send, subsequent sends stop, pending an operator review. Do not manually authorize retry without checking the receiving mailbox/SMTP logs. That deliberate fail-closed behavior prevents blind duplicate sends.

## Deploy only this module

On Windows, use the included `DEPLOY-STACKCP.ps1` with your existing SSH target, key path, PHP binary, and project root relative to your SSH home. It stages only the five known files, compares SHA-256 checksums, runs PHP lint and offline tests, then moves the module into `ops/atomos-response-monitor` (backing up an earlier module if present). No `.env`, private key, application source or existing scheduler files are uploaded or overwritten. The app's existing `LocalDatabase::guard()` must allow the hosted database; the script does not bypass or replace it. Do not deploy the local-only Laravel backend over the hosted application.

Example (replace host and key with your already configured values):

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\DEPLOY-STACKCP.ps1 `
  -SshTarget 'YOUR_ACCOUNT@ssh.gb.stackcp.com' `
  -IdentityFile "$env:USERPROFILE\.ssh\YOUR_EXISTING_KEY" `
  -RemoteRoot 'supportcenter-production'
```

## Configure and verify on the server

SSH in, `cd "$HOME/supportcenter-production"`, then use the same PHP binary as the existing hosted cron:

```sh
/usr/bin/php84 ops/atomos-response-monitor/run.php --fields
/usr/bin/php84 ops/atomos-response-monitor/run.php --configure
/usr/bin/php84 ops/atomos-response-monitor/run.php --init
/usr/bin/php84 ops/atomos-response-monitor/run.php --scan
/usr/bin/php84 ops/atomos-response-monitor/run.php --test-email
/usr/bin/php84 ops/atomos-response-monitor/run.php --status
```

`--fields` lists live custom field IDs, titles and types. During `--configure`, enter the approved internal inbox, **exact Agent Name field ID**, optional RMA field IDs (or use exact-title discovery) and optional known bot author IDs. The private configuration lives under `storage/app/private/atomos-response-monitor/config.json` and is disabled by default. The configuration command makes GET requests for reference validation only. `--init` creates only the two monitor tables, no existing rows are changed. `--scan` writes monitor state but sends no email; `--dry-run` does not write ticket state. Both verify complete pagination. Review output for agent labels, groups, RMA categories, skipped/ambiguous tickets and times; only the first 30 due rows are printed. If the first scan hits the time budget, repeat `--scan` to resume from cache.

The app must have a working, authenticated `MAIL_MAILER=smtp` with `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`, and the provider's appropriate transport scheme. Use your existing hosting mailbox credentials in the production environment only. Do not print or commit them. Refresh Laravel config as appropriate if environment settings changed. Default `log`, `array`, `sendmail`, `failover`, or unauthenticated SMTP are deliberately rejected. `--test-email` sends only a synthetic test message to the configured inbox (no live ticket data). Confirm receipt before enabling.

```sh
/usr/bin/php84 ops/atomos-response-monitor/run.php --enable
/usr/bin/php84 ops/atomos-response-monitor/run.php --status
```

Enable requires successful full scan and SMTP test in the preceding 24 hours for the same configuration. To test the first **real** combined digest after reviewing the scan:

```sh
/usr/bin/php84 ops/atomos-response-monitor/run.php --send
```

It will send actual due ticket IDs and agent/group details to the configured inbox; if nothing is due, no email. Do not run this until the recipient and output have been verified.

## StackCP Scheduled Tasks / Cron Jobs

If `crontab -l` is restricted, use the StackCP panel for this hosting package, Scheduled Tasks/Cron Jobs. Add a **separate** job, leaving the current `HOST-CRON.php` entry untouched. Every 30 minutes, offset from the existing on-the-hour/half-hour job:

```text
10,40 * * * *
```

Command (use the verified **absolute** hosted application path if the panel does not expand `$HOME`):

```sh
cd "$HOME/supportcenter-production" && /usr/bin/php84 ops/atomos-response-monitor/run.php --send >> storage/logs/atomos-response-monitor.log 2>&1
```

Do not use a public URL cron, because this is a CLI-only command. Confirm that the hosting user runs this script and has permission to write application storage and both monitor tables. After the next scheduled slot:

```sh
cd "$HOME/supportcenter-production"
tail -n 30 storage/logs/atomos-response-monitor.log
/usr/bin/php84 ops/atomos-response-monitor/run.php --status
```

Look for `SCAN_COMPLETE` (includes `lookback_days:90` and `created_since`) and `DIGEST_ACCEPTED_BY_SMTP` or `NO_NEW_OR_DUE_REMINDERS`. If the field mapping, API or SMTP fails, inspect the reported stage. Do not clear sent-state tables to retry. Review and rotate the monitor log using existing hosting log maintenance. Logs contain counts, stages and delivery IDs, not message bodies or tokens.

### Pause / rollback

`--disable` prevents alert sends without touching the original cron; disable/delete only the new schedule in StackCP if desired. Restore a prior module directory from the preserved copy if necessary. No destructive database rollback is required. If the status reports `DELIVERY_REVIEW <id>`, inspect the inbox and SMTP logs for the delivery reference. Once verified, use `--resolve-delivery <id> sent` if actually received/accepted, or `--resolve-delivery <id> retry` only if definitely not delivered. The next run re-evaluates current tickets before any retry; never assume a network timeout means non-delivery.

## Offline tests

`php test.php` needs PHP 8.3+ only, no Laravel, API, database or mail. PHP lint and these synthetic tests verify rules, time boundaries, ignored messages, dedupe decisions, grouping, field mapping and HTML escaping. They do not prove live Zendesk permissions, hosting DB compatibility or SMTP inbox delivery. Those are verified through the staged deployment gates above.
