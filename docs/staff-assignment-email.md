# Staff assignment email delivery

Every committed new assignment or reassignment creates one durable
`staff_assignment_emails` outbox row. Repeated submissions of the current assignee
are a no-op under the existing enquiry row lock. Unassignment and rolled-back or
unauthorized assignments do not produce emails. A later legitimate reassignment
back to a former assignee creates a new email. Notification bell records,
read/unread state, WebSockets, permissions, authentication and presence are unchanged.

Only the enquiry reference, classification, priority, assigning staff name and
assignment timestamp are snapshotted. No client names, contact details, answers,
conversation, summary or priority reasons enter this outbox or email. Delivery
uses the assignee's current registered email and first name. Deleted/deactivated
staff are skipped at delivery time. There are no preferences or opt-outs.

The subject is `New enquiry assigned to you | Lyons Bowe`. Links use
`rtrim(config('staff.frontend_url'), '/').'/my-work'`, configured by
`STAFF_FRONTEND_URL` for the internal dashboard. Assignment time includes the
configured `APP_TIMEZONE` abbreviation (default Europe/London).

All email paths (staff invitation/activation, client verification/password reset,
and assignment) share `emails.partials.brand-header`, with background `#00232e`
and the existing logo. The email verification result web page is not an email
and is unchanged.

## Queue and failure behaviour

After the outer assignment transaction commits, a dispatcher enqueues
`SendStaffAssignmentEmail` on the existing **database** connection, queue
**staff-emails**. It does not use the default `sync` or log mailer: delivery goes
through `Mail::mailer('graph')` and the existing Graph transport/service.

Graph failures are isolated from the assignment. The job tries four times with
60, 300 and 900 seconds between attempts, and a 60-second timeout. The database
queue's `retry_after` must remain greater than 60 seconds (default 90).
After exhaustion, Laravel stores the job in `failed_jobs` and the outbox records
`failed_at`; the failure is logged with its delivery ID. Failed rows are not
silently requeued indefinitely.

Queue dispatch errors are reported without failing the assignment. The committed
outbox row remains pending. `staff:dispatch-assignment-emails` runs every minute
through Laravel's scheduler, recovering rows that were never queued and rows
whose last dispatch is at least an hour old. It does not requeue sent, skipped or
terminally failed rows. The hour delay avoids interfering with normal retries.
Row locks and `sent_at` checks prevent duplicate successful sends from duplicate
queue jobs. Keep the queue database connection on the same application database
for atomic job insertion and dispatch timestamp updates.

As with other Graph sendMail integrations, exactly-once delivery cannot be
proved if Graph accepts a message but the network response or local commit is
lost. This implementation prevents duplicate assignment submissions and known
completed job deliveries; ambiguous transport outcomes may resend on retry.

## Deployment requirements

There is one new migration for the durable outbox. Existing `jobs`,
`failed_jobs`, cache and cache lock tables must also exist. No new dependencies.

Before deploying this feature, install the supplied Supervisor example on each
server, adjusting the PHP path, deployment directory and OS user as appropriate:

```bash
sudo cp deploy/supervisor/lyons-bowe-queue.conf /etc/supervisor/conf.d/lyons-bowe-queue.conf
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl status lyons-bowe-queue
```

The process must show `RUNNING`. Its command is:

```bash
php artisan queue:work database --queue=staff-emails --sleep=3 --tries=4 --timeout=60 --max-time=3600
```

The worker account needs database/cache access and permission to read the
existing Graph certificate. Keep the existing `services.graph` credentials,
mailbox and `MAIL_FROM_*` configuration. Set the correct environment-specific
`STAFF_FRONTEND_URL`, for example:

```dotenv
# Staging
STAFF_FRONTEND_URL=https://staging-team.lyonsbowe.ai
# Production instead
# STAFF_FRONTEND_URL=https://team.lyonsbowe.ai
QUEUE_FAILED_DRIVER=database-uuids
DB_QUEUE_RETRY_AFTER=90
```

Install one Laravel scheduler cron entry as the application OS user (do not add a
duplicate if the scheduler already runs):

```cron
* * * * * cd /var/www/lyons-bowe-ai-backend && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

The deployment workflow still migrates and rebuilds configuration, checks
`sudo supervisorctl status lyons-bowe-queue` for `RUNNING`, and signals
`php artisan queue:restart` so Supervisor reloads worker code. It fails the
deployment check if the required worker is missing/stopped. Provision the worker
before enabling the release. The existing Reverb commands/configuration are unchanged.
A Reverb restart is not required by the email changes themselves.

## Monitoring and recovery

```bash
php artisan queue:failed
php artisan queue:retry <failed-job-uuid>
php artisan staff:dispatch-assignment-emails
php artisan schedule:list
sudo supervisorctl status lyons-bowe-queue
```

Inspect the application log and `staff_assignment_emails.failed_at` when alerts
occur, fix the Graph/credential/network problem, then retry the failed job.
Retries of the original job can deliver failed rows; already-sent/skipped rows
are no-ops. Monitor failed jobs, Supervisor and aged pending outbox rows.

Local tests process database jobs through the real queue worker and Graph mail
transport with the Graph service mocked; they do not send external email.
Remote worker/cron availability must be verified by the deployment operator;
no SSH deployment or external mail delivery was performed during implementation.
