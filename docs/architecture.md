# Architecture

## Product boundary

Maintenance Tracker is a classic Nextcloud PHP app. Nextcloud owns
authentication, sessions, database connections, user files, and the web shell.
The app owns maintenance-domain data and exposes it through a versioned OCS API
used by the Vue desktop management client and a future offline-first Vue mobile client/PWA, with Capacitor packaging planned when native Android/iOS capabilities are needed.

```text
Nextcloud web UI ─┐
                  ├─ OCS API ─ domain services ─ PostgreSQL/MariaDB/SQLite
Mobile/PWA client ─┘                    │
                                      ├─ Nextcloud Files (receipts/photos)
                                      ├─ Calendar projection
                                      └─ Activity/notifications
```

nginx has no app-specific endpoints. Requests continue through Nextcloud so its
authentication, CSRF handling, rate limiting, logging, and CSP remain in force.

## Runtime baseline

- Nextcloud 33 through 35. Each declared release runs the full disposable
  integration suite on SQLite, PostgreSQL, and MariaDB in CI, plus an
  upgrade-migration test from the v0.1.10 schema.
- PHP 8.4–8.5 syntax. PHP 8.4 is tested by the Nextcloud 33 integration jobs
  using the official Nextcloud images; PHP 8.5 is the production target and has
  its own CI lane, with an informational PHP 8.6 canary. The minimum PHP version
  is 8.4 and will be raised to 8.5 when Nextcloud 33 support is dropped after
  February 17, 2027.
- Only public `OCP` APIs. Private `OC` and `OCA\DAV` classes are not app
  dependencies.
- Vue 3 and current `@nextcloud/vue` packages for the web client.
- Portable migrations and queries for PostgreSQL, MariaDB/MySQL, and SQLite.

The platform choices follow the
[Nextcloud 34 requirements](https://docs.nextcloud.com/server/stable/admin_manual/installation/system_requirements.html),
[app-store rules](https://docs.nextcloud.com/server/stable/developer_manual/app_publishing_maintenance/publishing.html),
and [OCS guidance](https://docs.nextcloud.com/server/stable/developer_manual/basics/controllers.html).

## Application layers

`Controller`
: Translates authenticated OCS requests and domain failures. It never accepts an
  owner user ID from a client.

`Service`
: Applies authorization context, validation, transactions, recurrence rules,
  revision checks, and report calculations.

`Db`
: Nextcloud `Entity`/`QBMapper` classes. Every resource lookup is scoped to an
  already-authorized workspace.

`Integration`
: Narrow interfaces for Calendar, Files, Activity, notifications, exports, and
  profile imports. Domain logic must remain testable without those services.

`Vue`
: Treats OCS as the only backend contract. It does not access Nextcloud internal
  JavaScript globals or database concepts.

## Ownership and sharing

Each user receives one personal workspace on first use. Workspace memberships use
four stable roles: **Owner**, **Manager**, **Contributor**, and **Viewer**. A
legacy persisted `editor` role is migrated and runtime-normalized to `manager`.

Authorization is capability-based rather than role-rank-based. The role name is
only a bundle selector. Manager is an explicit bundle: it can manage current
inventory and read workspace membership/audit history, but it cannot administer
membership. Contributor and Viewer remain read-only on inventory configuration.
For meters/readings, Contributor may record new readings but cannot configure a
meter or correct historical readings; Viewer remains read-only. Later activity
capabilities can extend field-entry behavior without changing existing role meaning.

The authorization catalog also reserves future capability names for maintenance
definitions, activities, evidence, checkout, retention, public report shares,
external submissions, workspace settings, and workspace deletion. Reserved
capabilities are explicitly unimplemented and authorize nothing until their
subsystem lands.

Knowing a workspace or asset UUID never grants access. Controllers authenticate
the Nextcloud user, request a capability from `WorkspaceService`, and only then
allow mappers to access rows constrained by the workspace's internal ID.
Capability-authorized writes acquire the workspace-row write lock. Membership
mutations additionally lock lifecycle state for actor and target users in
stable UID order so account deletion/UID reuse cannot race a grant or role
change.

## Meters and immutable readings

v0.1.4 introduces asset/component meter configuration separately from immutable
observations. Initial meter dimensions are distance, runtime, and usage count.
Canonical persistence uses integer millimetres, seconds, and counts, capped at the JavaScript JSON safe-integer maximum, while each
reading also retains the normalized original value and unit supplied by the
client. This gives future scheduling logic deterministic values without erasing
what a user/device actually reported.

Meters may be marked monotonic. Writes validate a candidate against the nearest
effective reading before and after its observation timestamp, so historical
insertion cannot make an odometer/Hobbs series internally inconsistent. A
correction is another immutable reading linked by `supersedes_id`; it never
updates or deletes the earlier observation. `reading.correct` is intentionally a
stronger capability than `reading.create`.

Meter/read mutations use the same workspace serialization, client-generated UUID
idempotency, change journal, audit stream, and account-lifecycle purge invariants
as the existing domain foundation.

## Offline synchronization

Mutable entities use:

- stable UUIDs at the API boundary;
- integer revisions for optimistic concurrency;
- `created_at`, `updated_at`, and nullable `deleted_at`;
- an append-only `maint_changes` sequence.

The mobile synchronization contract will be completed before packaged mobile
clients depend on it:

1. A Vue/PWA client writes a mutation to durable local storage/outbox first.
2. Client-generated UUIDs and mutation IDs make retries safe.
3. The server rejects stale revisions with `412 Precondition Failed`.
4. The client pulls ordered changes after an opaque cursor.
5. Applying a page and advancing its durable cursor happen atomically.
6. Tombstones are retained long enough for offline devices, with a documented
   full-resync path after expiry.
7. A portable work bundle is an alternate transport through the same canonical
   validation/idempotency ingest path.

The current change table is foundation work, not yet a public sync endpoint.

## Profiles

> Implementation status: v0.1.9 materializes validated profile-v2 components,
> meters, work groups, and work definitions through the existing domain services.

Profiles are untrusted, data-only JSON documents. Runtime installation has its own
server-side bounded validator; it accepts profile v2 only and does not silently
reinterpret profile v1. Bundled profiles use the same validator. HTTPS source URLs
are provenance facts and are never server-side fetch instructions.

The profile installer is an orchestration service, not an alternate persistence
model. It runs behind `profile.install`, the same workspace write serialization and
account-lifecycle transaction used by other mutations, then calls
`ComponentService`, `MeterService`, `WorkGroupService`, `WorkDefinitionService`,
and `AssetService`. Consequently profile-created records obey the same key, unit,
schedule, revision, journal, and audit invariants as manually created records.

`maint_profiles` records workspace profile identity/trust; `maint_prof_revs` keeps
an immutable canonical JSON snapshot plus SHA-256/provenance. Canonicalization sorts object keys and normalizes meter-interval decimal values before hashing so representation-only numeric differences do not create false profile revisions; `maint_asset_prof`
records the one current v0.1.9 materialization and client installation UUID; and
`maint_prof_bind` maps source type/key/ordinal to each materialized UUID. Profile
revision content never becomes mutable domain truth after installation.

A later profile revision produces an explicit user-approved diff. It never silently
rewrites user-adjusted `schedule` policies or re-enables suppressed components.
Multi-instance source references must be unambiguous. Profile-v2 parts materialize
through the canonical part catalog (identity convergence, `part` source bindings, and
`maint_part_compat` compatibility facts); profiles whose part facts cannot be
preserved losslessly fail installation rather than being dropped.

Profile provenance includes an ID, semantic version, data license, source URL,
optional source revision, and content hash. Generic first-party profiles should use
CC0 where possible.

## Work definitions and scheduling

> Implementation status: v0.1.5 candidate materializes asset-scoped work groups, common work definitions, and normalized schedule-rule rows.

Scheduling is a property of a common **work definition**, not a separate record
type. The canonical field name is `schedule`. It is required on work-definition creation; absence is invalid and is never inferred as `none`.

```text
schedule: none
```

means unscheduled/ad-hoc work. Any non-`none` schedule policy denotes scheduled
maintenance. This gives clients a built-in filter without splitting repairs and
recurring maintenance into different definition types:

```text
scheduled   = schedule != none
unscheduled = schedule == none
```

The v0.1.5 policy shape uses `combination: any` (OR semantics). Its implemented
rule types are calendar intervals, configurable business-day intervals, and
meter intervals. Meter rules cover distance, runtime/engine hours, and usage
counts through the v0.1.4 meter foundation, including combinations such as
"six months or 5,000 miles, whichever comes first." Month/year intervals stay
calendar units; they are not approximated as seconds. Condition-driven rules
remain a future extension. Unscheduled definitions cover failures and ad-hoc
work such as a turbocharger or transmission repair.

Periodic Nextcloud `TimedJob`s deliver reminders and calendar projection
(v0.1.12, see “Activity, notifications, and calendar”). The design avoids one
background job per work definition. Production requires system cron.

## Activity, notifications, and calendar

Activity, notifications, and calendar events are projections. The maintenance
data and its append-only audit trail stay authoritative; nothing in v0.1.12
writes back into domain tables or stores a due date or due state.

Three background jobs (system cron) do the work, never inside an app database
transaction, so a rolled-back write never produces an activity or
notification, and core Activity, Notifications, or CalDAV storage never runs
inside our transaction (which PostgreSQL would abort on a caught core error).
`occ maintenance_tracker:integrations:run` runs the same work immediately.

- `ProjectAuditTrail` (5 minutes) reads `maint_audit` after a persisted cursor
  (`audit_projection_cursor` app config, initialized to the end of the trail at
  upgrade so history is not replayed) and publishes Nextcloud Activity events.
  An exclusive lock stops two runners from publishing the same rows. The
  cursor advances after each audit row has been fully projected, so a row is
  never re-projected once completed and never skipped. A crash or kill while a
  row is being projected (after some of its activities or notifications were
  published but before the cursor moved) re-projects that one row on the next
  run, which can duplicate that row's activities for some recipients. A failing
  integration for a row is logged and the row is still marked done. Activity types (each a
  user-configurable Activity setting under “Maintenance Tracker”):
  - maintenance: activity records and maintenance tasks created/updated/archived;
  - evidence: evidence added, archived, linked, unlinked;
  - membership: member added, role changed, removed (the removed user is told);
  - ownership: transfer offered/cancelled/declined/expired/aborted (offerer and
    recipient only), transferred, owner assigned, orphaned (all members).
  Events carry only identifiers and reviewed detail keys (role, target type,
  reason). Names are rendered when the stream is read, and the workspace name
  only while the viewer is still a member. The same projection sends the
  ownership-offer notification to the recipient, withdraws it once the offer is
  accepted, declined, cancelled, expired, or aborted, and tells the offerer about
  declines and expiry.
- `ExpireOwnershipTransfers` (15 minutes) expires pending offers past their
  deadline. Each expiry and its audit row commit together; the guarded status
  update lets a concurrent accept/decline/cancel win.
- `SendMaintenanceReminders` (hourly) enumerates owned workspaces and asks
  `MaintenanceForecastService` (the v0.1.8 policy layer over the v0.1.7 status)
  for each asset. Members with reminders enabled (the default) get one
  notification per (task, completion baseline, level), where level is
  `due_soon`, `due`, or `overdue`. A higher level replaces the earlier one, and
  a new completion or a task leaving the attention window withdraws it.
  `maint_notify_log` records only what was delivered.

### Calendar projection

The public `OCP\Calendar` API lists a user's calendars and writes events to
calendars implementing `ICreateFromString`. It does not offer a public way to
create a calendar or to update or delete an event. The app therefore:

1. lets each user pick one of their own writable calendars (not a calendar
   shared with them, which people outside the workspace may see), or none;
2. never creates a calendar (the UI suggests creating a “Maintenance” calendar
   in the Calendar app);
3. stays fully functional when Calendar/DAV is disabled;
4. writes one all-day, transparent event per (task, completion baseline) for
   the earliest calendar or business-day due date within 30 days back to
   400 days ahead. Meter-only tasks have no date and are not projected;
5. derives the event UID from workspace, user, calendar, task, and baseline,
   checks `maint_cal_events` and a calendar search by UID before writing, and
   records the write, so repeated runs never duplicate an event;
6. avoids private `OCA\DAV` classes.

Events are titled “Maintenance due” with no description, because a calendar
can be shared or synced elsewhere and could otherwise expose health-equipment
details. Because the public API cannot update or delete events, an event stays
after the work is done (the next due date gets a new event), and a changed
schedule does not move an event already written. Both are documented gaps.

## Files and evidence

Evidence bytes (photos, video, receipts, invoices, documents, and other supported files) live in Nextcloud Files, not database BLOBs or the app directory. A user-visible Maintenance Tracker folder is the default storage surface.

The database stores a verified file ID, owner/workspace association, MIME type,
hash, and last-known path. Every read or unlink revalidates file ownership.
Nextcloud then supplies quota enforcement, storage backends, versions, trash,
sharing, previews, and WebDAV access.

Mobile clients will upload bytes through Nextcloud Files/WebDAV and associate the verified file through OCS. Ordinary images use streaming `PUT`; large/resumable uploads can use Nextcloud's chunk upload v2.

### v0.1.11 evidence implementation

Evidence is a workspace record (`maint_evidence`) that references one Nextcloud
file by file ID and links to one to 20 assets, activities, or costs
(`maint_evidence_links`). The app never stores, copies, rewrites, or deletes
file bytes; archiving evidence leaves the file untouched.

**Workspace evidence folder.** Each workspace gets one app-managed folder in
the *workspace owner's* Files: `Maintenance Tracker/<Workspace>/<Asset>/`.
The app tracks the workspace and asset folders by file ID
(`maint_ev_folders`), so renaming or moving them in Files is followed. A
deleted (trashed) folder is never re-adopted by name; a fresh folder is created
with a non-colliding name on the next upload. Asset folders are only followed
while they stay inside the workspace folder, because only that folder is
shared.

The workspace folder is shared with every non-owner member as an ordinary
Nextcloud user share (`maint_ev_shares`), so members browse it in Files as
"shared with me". Share permissions follow the role: Viewer read; Contributor
read/create/update; Manager additionally delete. Reshare is never granted. The
owner needs no share. Shares are reconciled after every membership add, role
change, and removal (removal revokes the share). Share creation only runs while
the owner is the acting user, because Nextcloud's share events (activity,
auto-accept) assume the sharer is the session user. Membership changes are
owner-only, and the owner's first upload in an older workspace also creates the
shares. A sharing failure (for example sharing disabled by the administrator)
is logged as a warning with the workspace UUID and exception class only. It
never blocks the membership change, and members then see an explanatory
reason instead of a path.

Uploads from the app UI ask `POST /evidence-folder/upload-target` for the
destination in the caller's own Files view and a collision-resistant name
(`YYYY-MM-DD-<random>-<name>`). The browser then `PUT`s the bytes through
WebDAV with `If-None-Match: *`, so Nextcloud enforces share permissions,
quota, antivirus, and storage backends. The client then attaches the file by
path. Existing files anywhere in the user's own Files (or shared with them) can
still be linked through the Nextcloud file picker.

**Transactions.** Nextcloud Files and sharing calls never run inside the app's
database transaction. Core code (for example the user mount cache) catches
unique-constraint violations as normal control flow, and on PostgreSQL any failed
statement aborts the whole surrounding transaction. Membership changes therefore
queue folder and share reconciliation with `UserLifecycleService::afterCommit()`,
which runs it after commit (best effort and idempotent; the next membership change
or owner upload reconciles again). Evidence endpoints authorize first, do their
Files work outside any transaction, and wrap only their database writes in a
short `WorkspaceService::runLocked()` transaction.

**Visibility.** File metadata is resolved through the *viewing* user's own
Files at read time. A member sees name, path, preview, and download links only
for files they can open themselves. Otherwise the record reports
`not_shared` (or `missing` once the file is gone) with no name, path, file ID,
or hash. A privately linked file's default title is the kind label, not its
file name.

**Trade-offs (and alternatives rejected).**

- Uploads count against the workspace owner's quota; the UI checks the
  reported free space first, and WebDAV rejects over-quota uploads (507).
- Owner account deletion removes the owner's Files and shares, matching the
  existing rule that deleting the owner purges the whole workspace.
- Files a removed member already downloaded or copied remain theirs.
- Instances with sharing disabled, restricted to groups, or requiring share
  acceptance degrade to "not shared yet / awaiting acceptance".
- Group Folders were rejected as a hard requirement: they are an optional
  admin-installed app with their own ACL model. App data storage was rejected
  because it is not browsable in Files and bypasses user quota and versions.

## Ownership transfer

A workspace has exactly one owner, whose Files hold the evidence folder. Ownership moves
only by an explicit offer that an existing member accepts, or by the account-deletion
default below.

- Offer: owner only (`workspace.ownership.transfer`). One open transfer per workspace.
  Offers expire after `expiresInDays` (1–30, default 7), evaluated lazily on read.
  Cancel, decline, and expiry are audited.
- Quota: the recipient sees the folder size and their free space. Accepting requires
  `acknowledgeQuota` and enough space (unlimited quota always fits).
- Steps (`maint_ws_transfers.step`, compare-and-set):
  - `snapshot`: record evidence file ids and paths in `maint_ws_xfer_items`
  - `unshare`
  - `move`: the target path is persisted first, and the node move keeps file ids
  - `repoint`: evidence follows moved ids or recorded paths; anything else is reported
  - `swap`: one DB transaction for owner, kind `shared`, roles, and audit
  - `share`: shares are re-created from the new owner
  - `done`
- Failure and recovery: a failure leaves the transfer `in_progress` at its step. `resume`
  continues it. `abort` works until the folder has left the old owner's Files.
- No Files or sharing call runs inside an app DB transaction (PostgreSQL 25P02).
- Share changes made on another user's behalf (the recipient accepting, occ, account
  deletion) run with the folder owner as the volatile active user
  (`IUserSession::setVolatileActiveUser`, always restored). Nextcloud share events resolve
  paths relative to the session user.
- Account deletion (`BeforeUserDeletedEvent`):
  - A workspace with other members goes to the longest-standing Manager, and the deleted
    owner leaves.
  - With no Manager, or with `owner_deletion_policy=orphan`, the workspace is marked
    `orphaned_at` and kept. File operations are refused until `assign-owner` runs.
  - Workspaces without other members are purged as before, as are orphans that lose
    their last member.

## Audit trail

`maint_audit` is an append-only workspace event stream distinct from the sync
change journal. It records significant implemented mutations with an
independently versioned event vocabulary, actor UID, subject identity/revision,
timestamp, level, and tightly bounded structured metadata. It does not copy
free-form maintenance notes, receipt/invoice contents, or document bodies.

Current event families cover asset/category/component/specification,
relationship/assignment, and workspace membership mutations. Audit persistence
has no update/delete API. Deleting a member removes authorization membership but
retains that actor UID in audit history for shared work they already performed.
Deleting the owner of a personal workspace purges that workspace and its audit
rows with the rest of the personal data.

## Fitment interoperability

v0.1.10 introduces a design-level separation between maintenance profiles and
portable part-fitment datasets. Profiles answer what an equipment class contains
and how it is maintained. A fitment pack answers which product identities fit
standardized service positions on generalized equipment configurations.

The portable contract is documented in
[`fitment-pack-v1.md`](fitment-pack-v1.md) and validated by
[`fitment-pack-v1.schema.json`](../schemas/fitment-pack-v1.schema.json). Core slot
keys such as `engine.oil_filter` are stable interoperability identifiers; labels
and aliases are presentation/matching aids. Unknown equipment-specific slots and
qualifiers use reverse-DNS-style extension namespaces.

Import follows the same source-vs-domain principle established by profile
installation: retain an immutable normalized source revision and content hash,
then materialize through canonical parts/fitment services with source bindings.
Target matching is advisory and reasoned; Owner/Manager explicitly confirms the
imported equipment-target -> local-asset mapping. No importer rewrites a local
asset or silently treats an alias as authoritative identity.

Canonical JSON is the lossless export authority. A normalized CSV/ZIP projection
supports spreadsheet/community authoring with fixed filenames/headers, bounded
expanded size, path/symlink rejection, and versioned spreadsheet-formula escaping.
Community export deliberately omits local UUIDs, VIN/serial identity, nicknames,
private notes, costs, receipts, service history, and local preference state.

Product/store URLs remain inert HTTPS metadata. No server-side arbitrary URL fetch
is introduced by fitment import, validation, matching, or export.

## Restore

`ImportService` reads a bounded JSON or ZIP export, `ImportPolicy` validates it
against the live schema and builds the UUID and ID maps, and all rows are
inserted into a fresh workspace in one transaction. Evidence bytes are written
to the caller's Files and attached through `EvidenceService` after commit.

## Export

`GET /export` (v0.1.13) is a read-only projection. `ExportPolicy` maps sections to tables and to the read capability each needs, and lists every other workspace-scoped table as explicitly excluded; the project validator fails when a new workspace table is in neither list. `ExportService` reads the permitted tables inside `WorkspaceService::runLocked`, which serializes with every write, so the snapshot is consistent, and records `workspace.exported` in the same short transaction. After commit it resolves evidence through `EvidenceService::toApi` for the caller, optionally copies readable evidence files into temporary files, and builds the ZIP with `ZipArchive` in an `ITempManager` file that is streamed back. The same document shape is the planned input for a future import/restore; until then export is one-way.

## Reports

Reports are deterministic projections over immutable or audited event records.

- Money is stored in integer minor units plus ISO 4217 currency.
- Measurements use exact integer base units and retain the entered unit.
- No automatic cross-currency TCO total is shown without an explicit exchange
  rate source.
- “Tracked cost” is used until acquisition, financing, depreciation, disposal,
  and mileage coverage are sufficient to call a result TCO.
- Mileage deduction reports preserve the rate revision and included trip IDs.
- Standard-mileage estimates stay separate from actual-expense/TCO analysis.

Tax output is recordkeeping support, not tax advice or an automatic
determination of deductibility.

## Release boundary

A Nextcloud App Store artifact is a signed `.tar.gz` containing exactly one
top-level `maintenance_tracker/` directory. Compiled `js/` and `css/` ship;
tests, source, lock/build tooling, and CI configuration do not. The final staged
tree must be integrity-signed before the archive is created.

## Activity ledger boundary

The execution ledger is intentionally separate from maintenance definitions and future due-state materialization. Activity headers are revisioned for descriptive corrections, while work-item and meter-snapshot children use append/read-only persistence. This preserves historical truth and gives later scheduling/due calculations a stable completion baseline.

Activity-created readings reuse the v0.1.4 immutable-reading service and execute inside the existing serialized workspace transaction. A failed child insert therefore cannot leave a half-recorded maintenance activity or orphan service reading.

### Derived due-state projection

v0.1.7 computes maintenance status at read time from work-definition schedules, immutable activity history, and effective meter readings. It does not materialize or cache due-state rows. This keeps schedule changes, archived/corrected activities, and reading supersession immediately consistent. Shared-workspace calendar semantics are UTC until a workspace-level timezone policy is introduced explicitly.


### Forecast policy and occurrence materialization

v0.1.8 keeps three concerns separate. `MaintenanceStatusService` remains the only maintenance-truth calculation. `MaintenanceForecastService` decorates that projection with an explicit reminder policy; `due_soon` therefore means “inside the configured attention window,” never “due.” `MaintenanceOccurrenceService` materializes an actionable work queue from the forecast.

`maint_reminder_policy` stores at most one policy row per workspace. `maint_occurrences` stores workflow lifecycle and a completion-baseline UUID but intentionally omits due dates, due state, meter values, and thresholds. The nullable `open_marker` plus a unique `(workspace_id, definition_id, open_marker)` key gives PostgreSQL, SQLite, and MariaDB/MySQL the same one open occurrence per definition behavior while allowing multiple historical closed rows. Reconciliation is a write-capability operation so it runs behind the existing workspace serialization boundary.

### v0.1.10 fitment runtime foundation

The fitment interoperability contract now has a runtime persistence and interchange layer. Immutable `maint_fit_packs` / `maint_fit_revs` / `maint_fit_imports` preserve source identity; `maint_fit_bind` preserves source-key provenance; generalized targets are stored separately from explicit local-asset mappings; standardized slots and canonical parts are reusable workspace records; source offers and fitment assertions retain imported provenance. One active target mapping is enforced with the same nullable-marker portability pattern used for maintenance occurrences. Canonical JSON remains the lossless content/hash authority, while bounded CSV/ZIP import/export is a reversible spreadsheet projection that converges through the same validator and persistence path. Community JSON or CSV/ZIP export is reconstructed from canonical mapped facts and revalidated rather than replaying private local records. Profile-v2 part materialization, activity parts-used records, vendor management, safe store/vendor links with an administrator switch, and the central cost ledger complete v0.1.10.
