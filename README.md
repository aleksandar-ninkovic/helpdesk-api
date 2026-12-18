# Helpdesk API

[![tests](https://github.com/aleksandar-ninkovic/helpdesk-api/actions/workflows/tests.yml/badge.svg)](https://github.com/aleksandar-ninkovic/helpdesk-api/actions/workflows/tests.yml)

A multi-tenant shared inbox and help desk: customer email arrives in a team's
inboxes, is threaded into conversations, assigned, answered, tagged, searched
and tracked, with each company on its own subdomain and unable to see any
other's data. This repository is the backend, in Laravel 12 on PHP 8.3. The
agent console is in [helpdesk-web](https://github.com/aleksandar-ninkovic/helpdesk-web).

![An agent's view of a conversation](.github/screenshot.png)

*The interface is deliberately plain: it exists to show what works, and a
proper design is planned separately.*

**Contents:** [Installation](#installation) ·
[Trying it out](#trying-it-out) ·
[Reading the code](#reading-the-code) ·
[Architecture](#architecture) ·
[Decided before they were needed](#decided-before-they-were-needed) ·
[Other decisions](#other-decisions-and-why) ·
[Testing](#testing) ·
[How this was built](#how-this-was-built) · [Roadmap](#roadmap)

---

## Installation

Two repositories, one script each, **API first**: the web app's setup checks
that this one has run and stops if it hasn't.

```bash
git clone https://github.com/aleksandar-ninkovic/helpdesk-api.git
git clone https://github.com/aleksandar-ninkovic/helpdesk-web.git

cd helpdesk-api && ./setup.sh
cd ../helpdesk-web && ./setup.sh
```

Then open **https://acme.helpdesk.test** and sign in.

### What you need

- **Docker** with Compose v2.
- **[mkcert](https://github.com/FiloSottile/mkcert#installation)**, for local
  HTTPS. On Linux, also `libnss3-tools`, so browsers trust its certificates.
- **curl**, and **sudo** once.
- About **3 GB of free memory**. OpenSearch alone takes around 1 GB.

Nothing else goes on your machine: PHP, Composer, Node and every service run in
containers, and you never need to run a command inside one.

**The first run takes about ten minutes**, most of it compiling PHP extensions
into the image. Later runs take seconds.

### What `setup.sh` does

1. Checks for the tools above, and that the ports the stack publishes are free.
2. Creates `.env` from `.env.example`, with generated secrets.
3. Installs mkcert's local certificate authority (it may ask for your password)
   and issues a certificate for `helpdesk.test` and `*.helpdesk.test`.
4. Adds `helpdesk.test`, `acme.helpdesk.test` and `globex.helpdesk.test` to
   `/etc/hosts`, which is what needs sudo. Each tenant is a subdomain, and the
   hosts file has no wildcards.
5. Builds the image, installs Composer dependencies, waits until MariaDB,
   RabbitMQ, OpenSearch and object storage report healthy, then migrates and
   seeds the demo.
6. Makes an HTTPS request to the API, checked against mkcert's authority, so a
   pass means the hostnames, the certificate and the server all work.

It is safe to run again at any time: every step checks what is already there.
`./setup.sh --fresh` wipes the data and starts the demo again.

### If something gets in the way

| Problem | What to do |
|---|---|
| A port is already in use | Setup names it and the variable to change, e.g. `FORWARD_DB_PORT=3307` in `.env`. Then run it again. Only 8443 (the API) and 443 (the web app) cannot move. |
| The browser doesn't trust the certificate | Restart the browser after setup. On Linux, Firefox and Chrome need `libnss3-tools` installed *before* setup runs; install it and run setup again. |
| A hostname doesn't resolve | Check `/etc/hosts` has a line with all three names on `127.0.0.1`. |
| OpenSearch stops or restarts | Usually memory. Give Docker more, or close something. |

Tested on Linux with a clean clone. macOS should work but hasn't been tried;
on Windows, use WSL 2.

**Stopping:** `docker compose down` in each repository. **Removing everything,
data included:** `docker compose down -v`.

---

## Trying it out

The demo has two companies, each with its own address and nothing in common:

| | Address | What they do |
|---|---|---|
| **Acme** | https://acme.helpdesk.test | Project-planning software, Belgrade time. Support, Billing and Sales inboxes. |
| **Globex Outfitters** | https://globex.helpdesk.test | An outdoor-gear shop, Chicago time. Orders & Support and Returns inboxes. |

Every password is `password`:

| Login | Role |
|---|---|
| `owner@acme.test` | Owner: everything, including the admin screens |
| `admin@acme.test` | Admin: the same, but can only manage people ranked below them |
| `agent@acme.test` | Agent: only the inboxes they belong to |
| `agent2@acme.test` | A second agent, so automatic assignment has a choice |

The same four exist for `globex.test`.

Between them they hold 43 conversations from the past couple of weeks, played
through the application rather than inserted (see [Testing](#testing)). So
the times, notifications, search index and sent mail are what the code
produced.

**Watch an email arrive.** In this repository:

```bash
./deliver-mail.sh        # the next one
./deliver-mail.sh 3      # the next three
```

![An email delivered from the terminal arrives in the agent's notifications](.github/deliver-mail.gif)

That delivers the next of ten held-back customer emails through the real
queue. Some start new conversations. Others answer existing ones, so you can
watch a pending conversation reopen, a snoozed one wake, and an answer to a
closed one start afresh. The bell counts them as they come in.

**See what was sent.** Every email the app sends, with its full headers, is in
Mailpit at **http://localhost:8025**.

Worth trying:

- **Reply** to a conversation as an agent, then find the email in Mailpit,
  signed off with the inbox's signature.
- **Type `/`** in the reply box for saved replies, or **`{{`** for
  placeholders such as the customer's first name.
- **Open Tom Whitfield's conversation** in Acme: the banner lists his other
  open conversations and offers to merge them.
- **Search** for "VAT" or "Whitfield" in Acme, or "boots" in Globex.
- **Sign in to Globex** with an Acme login. It is refused, and nothing either
  company holds is reachable from the other's address.
- **As an admin,** look at People, Inboxes (each with a different assignment
  strategy), Business hours, Tags and the Audit log.

---

## Reading the code

If you have ten minutes, these show the most about how the project is built:

| File | Why it's worth reading |
|---|---|
| [`app/Actions/RecordMessage.php`](https://github.com/aleksandar-ninkovic/helpdesk-api/blob/main/app/Actions/RecordMessage.php) | The one way a message enters a conversation, and why its event comes from an action rather than a model hook. |
| [`app/Jobs/ProcessInboundEmail.php`](https://github.com/aleksandar-ninkovic/helpdesk-api/blob/main/app/Jobs/ProcessInboundEmail.php) | Inbound email from raw MIME to a recorded message: routing, tenant resolution, redelivery, threading, assignment, attachments. |
| [`app/Mail/Ingestion/ConversationThreader.php`](https://github.com/aleksandar-ninkovic/helpdesk-api/blob/main/app/Mail/Ingestion/ConversationThreader.php) | Which conversation a reply belongs to, and the rules for reopening, waking and starting afresh. |
| [`app/Models/Scopes/TenantScope.php`](https://github.com/aleksandar-ninkovic/helpdesk-api/blob/main/app/Models/Scopes/TenantScope.php) and [`app/Tenancy/TenantContext.php`](https://github.com/aleksandar-ninkovic/helpdesk-api/blob/main/app/Tenancy/TenantContext.php) | Tenant isolation, and the single place that answers "which tenant is this?". |
| [`app/Tenancy/QueueTenancy.php`](https://github.com/aleksandar-ninkovic/helpdesk-api/blob/main/app/Tenancy/QueueTenancy.php) | How the tenant crosses into queued jobs without any job having to ask. |
| [`tests/Feature/Tenancy/CentralDomainAccessTest.php`](https://github.com/aleksandar-ninkovic/helpdesk-api/blob/main/tests/Feature/Tenancy/CentralDomainAccessTest.php) | The test for the one isolation bug the project has had, written to fail first. |

### Commits worth reading

The history explains its own reasoning. These messages show it best:

- [Replace self-registration with invitations, and close a cross-tenant read](https://github.com/aleksandar-ninkovic/helpdesk-api/commit/8fe94c5ac7b5951f9e3935f86590bbf19180078f): two correct rules composing into a leak, and why neither was weakened.
- [Move work onto RabbitMQ, carrying tenant across the queue boundary](https://github.com/aleksandar-ninkovic/helpdesk-api/commit/2d0b5374294b86d150e2f784770014a518a1f782): tenant propagation made opt-out rather than opt-in.
- [Hold queued dispatches until the transaction commits](https://github.com/aleksandar-ninkovic/helpdesk-api/commit/5e733e9a9bb4e11fe4162391f4b090c4528c9575): jobs queued for rows that were rolled back, demonstrated and then prevented.
- [Send agent replies out, and thread the customer's answer back](https://github.com/aleksandar-ninkovic/helpdesk-api/commit/d464f1db61115b77ed200fca434fa95b01c9e4e8): a header test that passed while the header was never sent, found by reading the real email.
- [Separate where replies come back to from what mail is sent as](https://github.com/aleksandar-ninkovic/helpdesk-api/commit/7645deaa92ea191c4ed4ed126a6559f826755b4f): a decision made early because addresses already sent can never be recalled.
- [Record who did what, in a log that cannot be backfilled](https://github.com/aleksandar-ninkovic/helpdesk-api/commit/3f41372d800cf8e32fdb5d6b54a777d07b739656): an append-only log designed so that erasing a person never means rewriting it.

---

## Architecture

```mermaid
flowchart LR
    spa["helpdesk-web<br/>Vue 3 SPA"]
    provider["Mail provider<br/>(mail:ingest locally)"]

    subgraph api ["helpdesk-api"]
        nginx["nginx"]
        app["Laravel<br/>php-fpm"]
        worker["Queue worker"]
        scheduler["Scheduler"]
    end

    db[("MariaDB")]
    redis[("Redis<br/>cache")]
    mq[["RabbitMQ"]]
    search[("OpenSearch")]
    s3[("S3-compatible<br/>storage (MinIO)")]
    smtp["SMTP<br/>(Mailpit locally)"]

    spa -- "HTTPS + session cookie<br/>tenant.helpdesk.test:8443" --> nginx
    provider -- "raw MIME webhook" --> nginx
    nginx --> app
    app --> db & redis & search & s3
    app -- "jobs, held until commit" --> mq
    mq --> worker
    worker --> db & search & s3 & smtp
    scheduler --> db
```

A modular monolith with its seams already cut. One codebase and one database
today, because nothing has yet shown load that would justify more, but the
parts most likely to leave already talk to the rest through narrow
interfaces and events.

### Tenant isolation

Every tenant shares one database, separated by a `tenant_id` column, and is
resolved from the subdomain on each request.

- **Isolation is automatic.** Tenant-owned models carry a global scope that
  filters every query and a hook that stamps `tenant_id` on every insert.
- **Crossing tenants is never implicit.** The few places that must (routing
  inbound mail to the right tenant, a console reindex) go through a method
  named `acrossAllTenants()`, so every crossing can be found with one search
  and justified in review.
- **No resolved tenant means no filtering, not no rows.** That is deliberate,
  because console commands and platform staff need it, and it is also the
  dangerous state. It was the cause of the one isolation bug this project has
  had: on the central domain, a tenant admin satisfied both the "no tenant,
  don't filter" rule and the "admins see their whole tenant" rule, and could
  read every tenant's conversations. Neither rule was wrong alone, so neither
  was weakened. Instead, a tenant's user can no longer reach a request that
  has no tenant: sign-in refuses them on the central domain, and middleware
  rejects them if they get there anyway. The test for it was written to fail
  against the unfixed code first.
- **The tenant crosses the queue on its own.** It is stamped into every job's
  payload when dispatched and restored before the job runs, so a job written
  without a thought for tenancy is still correct. Opt-out rather than opt-in,
  because opt-in leaves every future job one forgotten line from reading
  across tenants.
- **Search fails closed.** A query with no tenant returns nothing, and every
  hit is re-checked against the database before it is shown, so the index is
  never trusted with authorization.
- **Session cookies are scoped to each subdomain,** so signing in to one
  tenant doesn't carry a session into another.

### Events carry data, not models

When a message is recorded, one domain event, `MessageRecorded`, fans out to
four independent listeners: notifications, the activity feed, outbound email
and search indexing. None of them knows the others exist, and adding a fifth
means adding a class, not editing a publisher.

The event carries **only ids, a few strings and an enum**, never an Eloquent
model. A model in a queued payload drags its class, its relations and its
database connection into every consumer, which ties every consumer to this
codebase. A plain record of what happened does not. The consumer can live in
another process, another repository or another language, and the extraction
doesn't reach back into the rest of the application.

Today those events travel inside Laravel's own queue envelope, because every
consumer is still in this codebase. Extracting a consumer means publishing the
same fields as JSON onto an exchange. That is a change at the publishing end
only, and a small one, because the event already holds nothing else.

Two decisions around the event matter as much as its contents:

- **It is raised by an action, not a model hook.** `RecordMessage` writes the
  message and then announces it. With a model hook, every test factory, import
  and backfill would announce messages nobody received, and forgetting to
  suppress one means real mail to real people. With an action, forgetting
  means an event that silently doesn't fire, which tests notice and the world
  doesn't. Both can be got wrong; this design's accident is the harmless one.
- **Jobs wait for the transaction to commit.** RabbitMQ is not part of a
  database transaction, so a job dispatched inside one can be picked up before
  its rows exist, or after they were rolled back. That was demonstrated here:
  a rolled-back transaction left two jobs queued for a message that never
  existed. Dispatches are now held until commit, for every job by default.

### Boundaries ready for extraction

A service is worth extracting when something pushes the two halves apart: a
different scaling or failure profile, a different data model, an unreliable
third party, or fan-out on write. Nothing here has been extracted, on purpose,
since nothing has proven load. The boundaries are already where an extraction
would need them:

- **Search** sits behind two small interfaces, `ConversationSearch` and
  `MessageIndexer`, with an OpenSearch implementation and a no-op one.
  The index is derived entirely from `MessageRecorded` and can be rebuilt
  from the database with `search:reindex`, so it owns no data of its own.
- **Inbound email** is a webhook that accepts raw MIME and answers
  `202 Accepted` at once; parsing, routing and threading happen in a queued
  job. That is the shape every mail provider posts, and the obvious unit to
  move out with its own retries, isolating an unreliable third party.
- **Identity and tenant resolution** go through one class, `TenantContext`.
  When identity stops arriving as a session cookie (a signed token on an
  internal call, say), the resolvers change and the call sites don't.
- **AI assist** (planned) is the likeliest first real extraction: model calls
  take seconds, fail in ways HTTP doesn't, and cost money per call.

### Idempotency

Mail providers redeliver, and a retried webhook must change nothing.

- **Inbound email** is deduplicated twice: by a unique index on the
  `Message-ID` when the webhook stores it, and again inside the job, per
  tenant, for formats the quick header scan at receipt can't read.
- **Usage events** are recorded at most once per idempotency key, backed by a
  unique index, so a retried job can't meter the same work twice.
- **The rule for what comes next:** every new inbound channel (the widget,
  telephony callbacks) ships with its idempotency key, not after.
- **The scheduled job that wakes snoozed conversations** cannot overlap
  itself, so a restarted scheduler never notifies twice.
- **The setup script and the seeders are re-runnable,** and skip whatever
  already exists.

---

## Decided before they were needed

Some decisions cost almost nothing at the start of a project and a great deal
later, because by then data exists in the wrong shape or can't be
reconstructed. Six were identified and committed to on **the fourth day**,
before nearly all of the features they shape had been written. Five are built;
the sixth, idempotency, is in place on the one inbound channel that exists and
is a rule for every channel that follows:

| Decision | Why it can't wait |
|---|---|
| **Attachments in object storage**, never local disk, under generated keys prefixed by tenant. | Moving later means migrating every file *and* rewriting every reference to it. The tenant prefix also makes offboarding one delete. |
| **An append-only audit log** of privileged actions. | History can't be reconstructed after the fact. A log started late is a log with a hole at the beginning. |
| **Usage metering**: a usage log that records each event at most once, plus when each user was last seen. | Billing questions are asked about the past, and counters that didn't exist can't be backfilled. Last-seen already answers "which seats were used", for per-seat pricing. |
| **Each tenant's timezone and business hours**, as an IANA zone and local wall-clock times. | SLAs, snoozing and reporting all depend on them. Stored this way, a daylight-saving change moves the instant, not the working day. |
| **Idempotency on every inbound channel.** | Every channel redelivers. Deduplication added afterwards means duplicates already in the data. |
| **No hardcoded user-facing strings,** in either repository, with one language and no switcher. | Extracting strings gets more expensive with every screen written. Translating can wait; extracting couldn't. |

Two more followed from them:

- **No personal data in the audit log or the meters.** An append-only log and
  a right to erasure pull in opposite directions: one promises never to
  rewrite history, the other demands it. Recording only ids, action names and
  counts resolves that in advance. Erasing a person means deleting the rows
  the ids point at, and the log stays true without identifying anyone. A test
  pins the audit log's exact column list. The actor's name is looked up when
  the log is read, never copied into it.
- **Where replies come back to is separate from who mail is sent as.** Reply
  addresses are tagged with the conversation and use their own configurable
  domain, independent of the inbox's address. Reply addresses already sent are
  in customers' mailboxes and can never be recalled. Because of this split,
  letting tenants send from their own domains later adds a feature without
  breaking a single address already sent.

How erasure, export and retention will work across every store is designed
in full, though not yet built. What is enforced already are the rules that
keep it possible: no personal data in logs or meters, ids rather than copied
names, and a delete path for every derived store before it holds real data.

---

## Other decisions, and why

- **Session cookies, not bearer tokens.** The SPA signs in with Sanctum's
  cookie mode. An `httpOnly` cookie can't be read by injected JavaScript, so
  cross-site scripting can misuse a session while it runs, but can't steal a
  credential to replay later. The cost of cookies, CSRF, is covered by
  Sanctum's CSRF token.
- **Invitations, not sign-up.** Staff join a tenant only by accepting an
  invitation. The token is stored hashed, like a password reset's, and
  accepting takes the email from the invitation rather than the request, so an
  invitation can't be redirected to another address.
- **Threading uses headers only, never the subject.** A mangled header splits a
  thread, which is visible and fixable. A subject match merges two strangers'
  conversations, which is invisible, and it can't be undone once replies go to
  the wrong person.
- **Replying to a closed conversation starts a new one.** Resolved reopens;
  closed means finished.
- **Quoted text is split from replies when read, not when stored.** The
  original always survives, and a better heuristic applies to every message
  already received.
- **Messages can't be edited.** A message is the record of what the customer
  was sent. That is also why an inbox's signature is written into the stored
  reply: editing the signature later doesn't rewrite history.
- **A merged conversation stays as a pointer** rather than being deleted, so
  the reply address its customer already has still lands in the right place.
- **Attachments are always downloaded as `application/octet-stream` with
  `nosniff`,** through an authorization check, never served as their own type.
  A customer's HTML file can't run in an agent's browser.
- **Round-robin remembers who was assigned last**, not a counter, so people
  joining or leaving an inbox don't reshuffle the rotation. Skill-based routing
  was deliberately not built: a new email has no tags yet, so it would fall
  back to round-robin exactly when it mattered.
- **The scheduler is its own container,** not a second process in the worker.
  A dead worker has its job redelivered; a dead scheduler just stops time, and
  nothing retries what it missed. Separate containers make it obvious which one
  failed.
- **OpenSearch for search** because it handles vector search natively. The
  planned AI assist can then retrieve from the same cluster, filtered by tenant,
  rather than training a model on every tenant's conversations, which no
  filter could ever separate again.

The commit history records the reasoning behind each change, including the
alternatives rejected and the bugs that tests failed to catch. It is meant to
be read.

---

## Testing

**394 tests**, run against a real MariaDB:

```bash
docker compose exec app php artisan test
```

- **Mostly feature tests.** Most of this code composes the framework, and
  testing the framework's own correctness proves nothing. The tests go through
  HTTP, the queue and the database, the way the code is actually used.
- **Unit tests where the logic is this project's own and needs nothing
  around it:**
  - splitting quoted text from a reply;
  - the email parser's rules (which ids count as ancestry and in what order,
    who counts as a recipient, what a part is);
  - reading conversation tags back out of addresses that come from strangers'
    email.
- **Security and isolation tests are seen failing first.** Each one is run
  against the code with the fix removed. A test written afterwards, against
  code that already works, can share the blind spot that let the bug through.
- **The demo is tested too.** It is played through ingestion and the real
  actions, so a test plays all of it and checks that every email was ingested,
  that no step is dated in the future at any hour of the day, and that every
  held-back reply answers something the demo contains.
- **Not everything is in the suite.** Changes that cross a process boundary
  (queue, SMTP, the browser) were also checked live: the delivered headers
  read in Mailpit, screens driven in a headless browser. Two mail bugs were
  found that way while the suite was green.

The web app's 392 tests are described in its own README.

---

## How this was built

With AI assistance throughout, using Claude Code. How much differs by part, so
here it is plainly:

- **The design is mine.** The scope, the architecture and the decisions in
  this README were made by me, including those taken before the features
  existed. The reasoning was written down as it happened, and the commit
  messages carry it.
- **The API was written with AI under close direction.** Prompts were narrow
  and specific, a class or a behaviour at a time rather than whole features.
  Every change was reviewed before it was committed, and I read through the
  whole codebase regularly, so I know it as well as code I typed myself.
- **The frontend was generated,** and checked by me as a user. It exists to
  exercise the API. I reviewed it far less closely than the API, so I do not
  know it the same way. Once the remaining two phase 1 features are done I
  plan to rewrite parts of it by hand and give it a proper design.
- **The tests, the fixtures and the demo emails were generated,** to rules I
  set: assert on what was produced, not on what was asked for; watch every
  security and isolation test fail before trusting it; and write unit tests
  only where the logic is this project's own.

---

## Roadmap

The full plan runs to eight phases, sequenced so that no phase discovers a
requirement that forces an earlier one to be rebuilt. Simplified:

| Phase | What it adds | Where it stands |
|---|---|---|
| **1. The agent experience** | Everything a team needs to work a shared inbox by email | **Nearly done**, see below |
| 0. Infrastructure as code | Terraform for a demo environment that comes up cheaply and goes all the way down again | Designed, then deferred in favour of finishing Phase 1. Its decisions stand. |
| 2. The customer-facing surface | A customer portal, a knowledge base, an embeddable widget | Not started |
| 3. Real time | WebSockets, live chat as a channel, presence, collision detection | Not started |
| 4. SLAs and automation | Response targets on business hours, rules triggered by domain events, CSAT, reporting | Not started; business hours and the events it will run on exist |
| 5. AI assist | Similar conversations, suggested replies, summaries, triage, built on retrieval rather than training | Not started; the search engine was chosen with it in mind |
| 6. Voice | Telephony, recordings, transcripts as conversations | Not started |
| 7. Commercial readiness | Billing, self-serve sign-up, sending from tenants' own domains, GDPR tooling, operations | Not started; billing model decided (per seat, plus per AI resolution) and metering in place |

Phase 0 is numbered first because it describes the stack that already exists,
but was deliberately put off: a running demo can be shown in a screen share,
and the code is what a review actually reads.

**Phase 1 in detail:**

- [x] Tenancy, roles, invitations, deactivation instead of deletion
- [x] Email in and out: webhook ingestion, threading, outbound replies with delivery state
- [x] Quoted-text splitting
- [x] Attachments in both directions
- [x] Search
- [x] Internal notes
- [x] Tags, shared across conversations and contacts
- [x] Saved replies with placeholders, and per-inbox signatures
- [x] Assignment: manual, round-robin, or to whoever has least open
- [x] Snoozing, with the scheduler it needed
- [x] Merging conversations
- [x] In-app notifications, with email as an opt-in
- [x] Audit log, business hours, staff profiles, company details
- [ ] Custom fields (schema decided: typed values per field, definitions archived rather than deleted)
- [ ] Splitting a conversation, and linking related ones

Collision detection (who else is looking at or replying to a conversation)
was moved to Phase 3. It needs presence, and presence wants WebSockets;
building it on polling now would mean building it twice.

## Licence

All rights reserved. The code is published to be read; see [LICENSE](LICENSE).
