# MahbubDesk

## About

MahbubDesk is a multi-workspace customer support desk. Agents work tickets, customers use a portal, and each workspace keeps its own queue, knowledge base, SLA targets, and automation rules.

The interface is a Laravel 12 and Inertia React app. Data stays in SQLite for local development. Redis holds the cache and the job queues, which [Laravel Horizon](https://laravel.com/docs/horizon) runs. [Laravel Reverb](https://reverb.laravel.com) pushes live updates over WebSockets. Outgoing mail is captured by [Mailpit](https://mailpit.axllent.org/). Inbound support mail can be pulled from the free [testmail.app](https://testmail.app) inbox. Every service is free and self-hosted; nothing needs a paid account.

## Preview

The desk uses a dark ledger theme: paper, ink, and a ticket-stub mark. Light mode is available from the header.

| | |
| --- | --- |
| Welcome | Sign in |
| <img src="docs/preview/welcome.png" alt="MahbubDesk welcome page" width="420"> | <img src="docs/preview/login.png" alt="Sign-in form with a 30-day remember-me option" width="420"> |
| Analytics | Ticket queue |
| <img src="docs/preview/dashboard.png" alt="Northwind Support analytics dashboard" width="420"> | <img src="docs/preview/tickets.png" alt="Ticket queue with status filters and tags" width="420"> |

A ticket keeps the conversation, a public reply, and an internal note on one page.

<img src="docs/preview/ticket.png" alt="Ticket conversation for request number 5" width="720">

## What you can do

- Run more than one workspace, with roles for owner, organization admin, manager, agent, and customer.
- Triage tickets by status, priority, category, assignee, and tag. Replies can include files. Internal notes stay off the customer portal.
- Open the analytics dashboard and follow a metric into the matching ticket list. Customers can rate a resolved ticket from 1 to 5, and that score feeds satisfaction.
- Publish a help center, invite teammates, and manage SLA policies.
- Define automation rules: when a ticket is created, updated, or still unresolved, assign a team, notify someone, set an SLA, or escalate to a manager.
- Issue a Sanctum API token and call `/api/v1` for the signed-in user's organizations and tickets.
- Watch work happen live: the ticket queue, ticket pages, dashboards, and the customer portal update as soon as anyone changes a ticket. Customers track their request like a parcel, from received to closed.

## Requirements

- PHP 8.2+ with the SQLite, Argon2, pcntl and posix extensions. Horizon needs pcntl and posix; Homebrew and most Linux PHP builds include them. On Windows, use WSL or Docker.
- Composer
- Node.js 20+
- Redis 7 or newer. `docker compose up -d redis` starts one, or `brew install redis && brew services start redis`. Redis is open source and free to run yourself.
- Mailpit, if you want to read verification and notification mail in a browser

## Setup

Start Redis before running the seeder (see Requirements). Seeding creates demo tickets, which flushes the workspace cache in Redis.

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan reverb:install --no-interaction   # writes REVERB_APP_ID, REVERB_APP_KEY and REVERB_APP_SECRET to .env
touch database/database.sqlite
php artisan migrate --seed
npm install
npm run build
```

`php artisan migrate --seed` creates the demo workspaces and accounts below. Every seeded account uses the password `password`.

| Email | Who | Where they land |
| --- | --- | --- |
| `owner@desk.test` | Ava Chen, Northwind owner | Northwind Support desk |
| `admin@desk.test` | Marcus Hale, organization admin | Northwind Support desk |
| `agent@desk.test` | Priya Shah, agent | Assigned Northwind tickets |
| `super@desk.test` | Platform admin | Platform workspace console |
| `marina@harbor.test` | Marina Ortiz, Harbor owner | Harbor Digital desk |

Contacts such as `sofia@northline.com` are customers on tickets. They do not have a password until someone registers with that same email address. The contact is linked, and the new user becomes a customer, only after that email is verified. New accounts must verify their email before they can use the desk. Tick "Remember me" on the login form to stay signed in on that browser for 30 days, until you log out.

## Run it

Start Redis first (see Requirements), then:

```bash
composer run dev
```

That starts the PHP server, Horizon (the queue workers, restarted when PHP files change), Reverb (WebSockets on port 8080), the log tail, Vite, and the scheduler. Open [http://127.0.0.1:8000](http://127.0.0.1:8000). The "Live" badge in the header turns green once the browser is connected.

The scheduler imports inbound mail, queues the time-based automations about once a minute, and records Horizon metrics. You can also run those jobs by hand:

```bash
php artisan desk:poll-testmail
php artisan desk:run-automations            # evaluates every workspace here and now
php artisan desk:run-automations --queue    # one queued job per workspace, as the scheduler does
```

No Redis? Set `CACHE_STORE=database` and `QUEUE_CONNECTION=database` in `.env` and run `composer run dev:no-redis`, which uses a plain queue worker instead of Horizon. Live updates still work, because Reverb does not need Redis for a single server.

## Live updates, queues and caching

```text
ticket or message saved ─► observer ─► TicketActivityRecorder
                                          │
                    ┌─────────────────────┴──────────────────────┐
                    ▼                                            ▼
   cache version bump (Redis)                 one event per ticket, after the request
   cached figures recompute on next read      ─► "realtime" queue ─► Horizon ─► Reverb ─► browsers
                                                                                  │
                                              pages reload their props over Inertia ◄┘
```

**Live updates.** Model observers report every ticket and message write, whichever path made it: the desk, the customer portal, the API, inbound email, or an automation. `App\Realtime\TicketActivityRecorder` collects the writes of one request or job and broadcasts one event per ticket when it finishes, after its transactions have committed. Pages then reload their own props over Inertia, so the usual access checks decide what anyone sees.

- Staff events go to private channels that mirror who can see a ticket: the whole workspace for owners and admins, a team for its managers, the unassigned queue of a team for agents allowed to see it, and an agent's own tickets. A ticket that moves is announced on its old and new channels, so it leaves one queue as it appears in the other. `routes/channels.php` checks every subscription again.
- Customer events go to the customer's own channel. They cover public replies and the fields the portal shows: status, priority and subject. They never name staff or mention internal notes or assignment.
- On a ticket page, a presence channel shows which colleagues have the ticket open and who is typing. If someone else is writing a public reply while you are too, the page warns you before the customer gets two answers.
- The tab that made a change is left out of the broadcast (`X-Socket-ID`), and a half-written reply survives a live reload.

**Queues.** Workers drain the queues in this order: `realtime` (broadcasts), `notifications` (mail), `inbound` (email to ticket), `automations` (escalation scans), `default`. Horizon runs `realtime` under its own supervisor, so live updates never wait behind a slow mail server. Escalations run as one job per workspace, de-duplicated while a run is pending, and share a lock with the "Run escalations" button. Payloads that carry secrets, such as password-reset and invitation links, are encrypted while they wait in Redis.

The Horizon dashboard is at [/horizon](http://127.0.0.1:8000/horizon), for platform administrators only (`super@desk.test`), in every environment. Set `HORIZON_NOTIFY_EMAIL` to get mail about long queue waits.

**Caching.** Analytics for the dashboard, the customer portal and `/api/v1/reports` are cached in Redis per workspace and per visibility scope: admins share one entry, everyone else gets their own. Each key embeds a workspace version token, and any ticket write replaces the token, so a change is never hidden behind the cache. Entries are fresh for 30 seconds and may be served for two more minutes while they refresh in the background. When many dashboards reload at once, one request computes the figures and the others wait for its result. Rate limits and scheduler locks use Redis too. Sessions stay in the database, because Settings > Sessions lists and revokes them there.

**Production notes.**

- Run `php artisan reverb:start` and `php artisan horizon` under a process manager such as Supervisor. After a deploy, run `php artisan horizon:terminate` and `php artisan reverb:restart`.
- Put Reverb behind your TLS proxy and set `REVERB_CLIENT_HOST`, `REVERB_CLIENT_PORT=443` and `REVERB_CLIENT_SCHEME=https` to the address browsers use. The Content-Security-Policy allows that WebSocket address automatically.
- For several Reverb servers behind a load balancer, set `REVERB_SCALING_ENABLED=true`; they share messages through Redis.
- Give Redis persistence (`appendonly yes`) so queued jobs survive a restart. If you cap its memory, use `maxmemory-policy volatile-lru` so only expiring cache entries are evicted, never queued jobs.

## Docker

Docker runs the whole stack: the desk, Horizon, Reverb, the scheduler, Redis, and Mailpit, one container each. SQLite is stored in a volume. The first start creates the application key and migrates. Demo accounts are seeded only when `SEED_DEMO=true`, which `compose.yaml` sets for local use. Uploaded files stay in the `desk-storage` volume.

```bash
docker compose up --build
```

Open [http://localhost:8000](http://localhost:8000). WebSockets are on port 8080. Mail sent by the app is at [http://localhost:8025](http://localhost:8025). Sign in with `owner@desk.test` and the password `password`.

The database and application key stay in the `desk-data` volume. Uploads stay in `desk-storage`, and Redis data in `desk-redis`. `docker compose down` keeps them. `docker compose down -v` deletes them. The `REVERB_APP_*` values in `compose.yaml` are for local use; set your own anywhere else.

## Mail

**Mail the app sends** (verification, password reset, invitations, ticket notifications) goes to Mailpit when `MAIL_MAILER=mailpit`.

```bash
brew install mailpit
mailpit
```

Open [http://localhost:8025](http://localhost:8025). A verification link only works while you are still signed in, in the same browser.

**Mail customers send to the desk** is optional. Set `INBOUND_EMAIL_DRIVER=testmail` and fill `TESTMAIL_NAMESPACE` and `TESTMAIL_API_KEY` from the [testmail.app console](https://testmail.app/console). Do not commit those values. Each workspace receives mail at:

```text
{TESTMAIL_NAMESPACE}.{workspace-slug}@inbox.testmail.app
```

For the seeded Northwind workspace and a namespace of `tfv4l`, that address is `tfv4l.northwind-support@inbox.testmail.app`. Mail sent to `northwind-support@inbox.testmail.app` never arrives, because the namespace prefix is missing. The Email page in the desk shows the address the app is actually polling.

Postmark is supported as an alternate inbound driver. Leave `INBOUND_EMAIL_SECRET` empty and the webhook rejects requests.

## Tests

```bash
php artisan test
```

Tests use an in-memory database, the array cache and a synchronous queue, so they need no services. The `redis` group runs against a real server, and CI starts one:

```bash
docker compose up -d redis
REDIS_TESTS=1 php artisan test --group=redis
```

They use Redis databases 14 and 15, so your development queues and cache are left alone.

## License

Copyright (c) 2026 adib-26. All Rights Reserved.

MahDesk is not open source. You may not use, copy, modify, or distribute this project without prior written permission from the copyright holder.

Laravel and the other third-party packages this app uses keep their own licenses. The MIT license on the Laravel framework does not grant a license to the MahDesk application code.
