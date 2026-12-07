# Changelog

All notable changes to `revenexx/app-sdk` are listed here. The package follows
[semantic versioning](https://semver.org).

## 3.5.0

- **Count and group in one read.** `Client::aggregate($entity, ['group' => …, 'count'
  => true, 'sum' | 'avg' | 'min' | 'max' => […], 'where' => …, 'inner' => …])` answers
  one row per group with `count` and `<fn>_<path>` per measure
  (`avg_completeness_ratio`). Names are columns or JSON paths only; anything else is
  `400 invalid_aggregate` before any request. `inner` keeps rows with a related row
  matching its `where` (an inner join on another entity of the client). Needs the
  `list` permission and an adapter implementing the new `AggregatesRows` (mock and
  remote do). New class `Aggregate` (`aggregates` AC-1 to AC-10).
- **JSON paths and `cs` in a `where`.** A key may be `col->key` or `col->>key`, read
  on the mock as Postgres reads it; `cs` (contains) joins the operators, a list sent
  as JSON to a JSON column and as an array literal otherwise. `Query::toParams` takes
  the entity's columns as an optional second argument (`query-language` AC-10, AC-11).
- **A read past the time limit is `503 query_timeout`.** PostgreSQL `57014` used to
  answer `500 data_error` (`data-plane-errors` AC-8).

## 3.4.0

- **Safe retries from a device (ADR-0151).** `$c->idempotencyKey` carries the
  `Idempotency-Key` the gateway passed on (null when absent or malformed). New class
  `Retry`: `createOnce()` creates a record named by a device-made `client_id` once
  and answers the existing record on a repeat; `updateAtVersion()` applies an edit
  only at the version it was based on and otherwise throws `409 version_conflict`
  with the current record (`versionConflict()`); `isClientId()` and
  `idempotencyKeyFrom()` (`safe-retries` AC-1 to AC-7).

## 3.3.0

- **`$c->scope($permission, $dimension)` and the actor's data scope and limits
  (ADR-0148).** `Actor` reads `x-revenexx-scope` and `x-revenexx-limits` for every
  subject: `scope` (each key's level `own`, `team` or `all`, and the person's team),
  `limits`, `scopeOf()` and `limit()`. An absent header is `null`, never "all".
  `$c->scope()` answers `null`, a `DataScope` for `all`, or the membership the
  gateway serves at `GET /v1/scope/{dimension}`, asked at most once per request and
  level. A scope that cannot be determined throws `503 scope_unavailable`, never an
  unscoped answer. New classes `Router\Scope` and `Router\DataScope`; `App` takes a
  `scope` option. The docs call the subject `sales_user`; the caller kind and the
  plane stay `rep` (`data-scope` AC-1 to AC-11).

## 3.2.0

- **`GatewayCounter` counts zero for an App the tenant does not have.** When the
  gateway answers `403` with the code `app_not_installed`, nothing of the owning
  App is here (never installed, or uninstalled with its data deleted), so nothing
  of it can point at the record: `count()`
  answers `0` and `blocker()` answers `null`. Before, that answer was "could not be
  checked", and a purge on a tenant without the other App was refused for good.
  Every other refusal is still `null` and an `unverifiable` blocker:
  `403 app_suspended`, because a suspended installation, or one uninstalled
  with its data kept, still holds its rows,
  and `404 not_found`, because a wrong path answers `404` too
  (`trash-routes` AC-13).

## 3.1.0

It removes a field from two refusals and keeps their status and code.

- **`unknown_field` and `unknown_filter` name only the offending keys.** Both refusals
  answered the keys that would have been accepted in `details['allowed']`, and a
  mounted route handed that list to its caller — a storefront learned every column
  name of a resource from one wrong key. `details['allowed']` is gone:
  `400 unknown_field` (from `create()`, `createMany()`, `update()` and `updateIf()`)
  answers `details['unknown']`, with `details['index']` for a record of
  `createMany()` as before, and `400 unknown_filter` (from `Crud::mount`'s list)
  answers `details['unknown']`. The messages no longer point at `details.allowed`.
  `details` is part of a refusal's answer; this is a minor by decision, since no App
  reads the field (`docs/versioning.md`).

## 3.0.0

A major release: it changes what a mounted route answers and
the status and code of a refusal (`docs/versioning.md`).

- **Breaking — rows the `Client` returns carry no `tenant_id`.** `get()`, `list()`,
  `page()`, and the rows `create()`, `createMany()`, `update()` and `updateIf()`
  answer come without it, and so does every embedded relation row the `select`
  names, at any depth — and therefore every `Crud::mount` and `Trash::mount` answer.
  The client strips at the row level: the value of a `json` / `jsonb` column is
  returned as stored, its own `tenant_id` included, so a record read and sent back
  writes its documents back as they were. The rules that compare against the stored
  tenant read the adapter's row, and `Crud::mount`'s `PUT` settles a body's
  `tenant_id` against the request's tenant without handing it on: the request's
  tenant is dropped, another is still `400 store_owned_field` (`crud-routes` AC-14). An answer a handler builds itself is written as given. An App
  whose code has to read the tenant from a row creates the client with
  `keepTenantId: true`. `Tenant::withoutTenantId()` strips rows read past the client,
  shallowly (`data-client` AC-21 to AC-24).
- **Breaking — a create refused for want of a grant names `tenant_id` or the key.**
  When the data plane refuses `create()` or `createMany()` with SQLSTATE 42501 and the
  write names `tenant_id` or a key the store assigns, the refusal is `400
  store_owned_field` naming it in `details['field']` (`tenant_id` first), as
  `Crud::mount`'s `POST` answers. It was `401` "unauthenticated". A key the caller
  assigns is granted and never blamed; that refusal, like any other, keeps its answer
  (`data-client` AC-20).
- **A key the store assigns** is now also an identity key or one defaulting to
  `uuid_generate_v4()` or `nextval(…)`, besides `serial` and `gen_random_uuid()` — for
  `Crud::mount`'s `POST` too.
- **Breaking for tests — the mock refuses a create naming `tenant_id` or a key the store
  assigns**, even as null, with the `401` the grant makes production answer, so through
  the client a test sees the same `400` (`mock-fidelity` AC-7).

Raising an App to `^3`: drop `tenant_id` from tests that compare a read with seeded
rows or expect it in an answer; seed rows with an explicit store-assigned key or
`tenant_id` through the mock's `seed` instead of creating them; drop `tenant_id` from
capability response schemas; and create the `Client` with `keepTenantId` only if the
App's code must read the tenant from a row.

## 2.2.0

A record read and sent back is written as the change it makes. Every write that
answered before still answers.

- **A record read and sent back with `PUT` is an edit.** `Crud::mount`'s `PUT`, and
  `Client::update()` / `updateIf()` for every patch, drop the fields a read carries
  when they repeat the record: the key and `tenant_id` (no UPDATE grant — the data
  plane answered `401`; another value is `400 store_owned_field`, naming it in
  `details['field']`), `updated_at` unless it is the only field (a touch still
  writes, nested routes included; a repeated key or tenant does not count), `created_at` naming the same instant (another one is written, as
  before), every generated column, and a column named in the new `readOnly` option
  equal to the stored value (another value is `400 read_only_field`). When nothing is left nothing is written: `update()` and `PUT`
  answer the record, `updateIf()` the record while its condition holds, else null. A
  body of `[]` is still `400 empty_update` (`data-client` AC-19, `crud-routes`
  AC-12).
- **A trash column sent as null is dropped on a mounted route** while the record
  holds null too — what a live record reads. A value, or null to a record in the
  trash, is still `400 read_only_field` (`crud-routes` AC-11).
- **`POST` refuses a key the store assigns and another tenant** with `400
  store_owned_field`; the request's tenant and null are dropped (`crud-routes` AC-13).
- **The mock refuses an update naming the key or `tenant_id`** with the `401` the
  grant makes production answer (`mock-fidelity` AC-6).

## 2.1.0

It adds a call and keeps every 2.0 promise.

- **`createMany($entity, $rows)` inserts a list of records in one request.** PostgREST
  inserts a JSON array in one statement, and Apps write sets that way. Every record is
  checked like one create before anything is sent: a key that is not a column is
  `400 unknown_field`, a record with no field `400 empty_create`, one that is not a
  record or names other fields than the first `400 bad_request`, each naming the record
  in `details['index']`. An empty list is `400 empty_create`. It answers the created
  rows, in order. On the mock, a primary key twice in the list or one already stored is
  `409 unique_violation`, nothing stored. An adapter takes part by implementing the new
  `CreatesMany` interface; the client never emulates it. `create()` still takes one
  record (`data-client` AC-18).
- **The mock keeps its seed when the first call is a create or a remove.** Either one,
  before any read, wrote past the seed, so the seeded rows were gone or came back.

## 2.0.0

The first entry narrows every write, and a narrowing
is a major (`docs/versioning.md`). A `Crud::mount` route or a mock-backed test that
wrote a key the entity does not declare starts failing with it.

2.0.0 is also the first release of what was listed here as 1.2.0 — the trash, its
purge, `GatewayCounter` and the two audit headers. That version was never tagged, so
an App on `^1.1` has none of it; the entries are below, after the 2.0.0 changes.

- **Breaking — a write names only the columns the App declares.** `create`, `update` and
  `updateIf` — and therefore `POST` / `PUT` on a `Crud::mount` collection — refuse a
  key that is not a column of the entity with `400 unknown_field`, naming every such
  key in `details['unknown']` (and the writable columns in `details['allowed']`),
  before any request. Refused, never dropped. Any document inside a `jsonb` column,
  `tenant_id`, the system columns the schema declares and entities without column
  metadata are unchanged. The columns `trash: true` and `external_id: true` add are
  writable whenever the entity carries the flag (`new Entity(..., trash: true,
  externalId: true)`), declared or not. The mock and remote adapters refuse the same
  keys when used directly. Same as the JavaScript SDK (`data-client` AC-13 to AC-15).
- **Breaking — a write is one record.** `create`, `update` and `updateIf` on an entity
  with column metadata, and `POST` / `PUT` on a `Crud::mount` collection, refuse a list
  — a non-empty array keyed exactly `0` … `n-1`, which is what both `[…]` and
  `{"0":…}` decode to — with `400 bad_request` and the message `a write takes one
  record, as a JSON object — not a list`, before any request. `[]` stays an empty
  record.
- **A create with no field is refused.** `create($entity, [])` (also what `{}` decodes
  to), and `POST []` / `POST {}` on a `Crud::mount` collection, answer `400
  empty_create` (`request body must contain at least one field to create`) on the mock
  and the remote adapter alike, before any request. The remote adapter used to send
  `[]`, which PostgREST read as a bulk insert of no rows, and answered `500
  empty_representation`; the mock stored a row of defaults (`data-client` AC-17). A list used to reach the mounted routes as keys `0`, `1`, … and fail as
  `unknown_field`; a handler that passed `$c->body` on was the same. Same as the
  JavaScript SDK (`data-client` AC-16).
- **A mounted list filters on the columns the entity's flags add.** `Crud::mount`
  accepts the trash columns (`trash: true`) and `external_id` (`external_id: true`) as
  list filters whether or not `columns` names them, and names them in
  `details['allowed']` of an `unknown_filter`, so a list accepts every column a write
  may name (`list-filters` AC-9). A key the App claims in `queryParams` stays the
  App's key.
- **Breaking — a mounted trash entity does not take the trash columns in a body.** On
  an entity with `trash: true`, `POST` / `PUT` of `Crud::mount` refuse a body that sets
  `deleted_at`, `deleted_by`, `deleted_by_id`, `trash_batch` or `purge_blocked_reason`
  (declared or not, `null` included) with `400 read_only_field`, naming them in
  `details['fields']`. Only `Trash::mount` writes them, through the client.
  `external_id` stays writable (`crud-routes` AC-11).
- **A value list in `where` keeps each value whole.** `['col' => [a, b]]` and
  `['op' => 'in', 'value' => [a, b]]` send every value double-quoted, with `"` and
  `\` inside it escaped, the way PostgREST reads a list. A value with a comma used
  to be split in two and match nothing; one with a parenthesis broke the filter
  and failed the whole read. Same as the JavaScript SDK (`query-language` AC-9).
- **`$c->actor->rep`** and plane **`rep`**: a sales rep the gateway resolved
  (`x-revenexx-caller: rep` with `x-revenexx-rep`, ADR-0132 §9). Trust is
  always `asserted`. The rep code arrives percent-encoded as UTF-8 and is
  decoded with `rawurldecode`; a code that does not decode is no rep. A rep
  without a code is no rep and holds no permission, and a call that says `rep`
  ignores the contact headers, with or without a code. `Actor::HEADERS` gains
  `caller` and `rep`. Same promises as the JavaScript SDK (`acting-person` AC-8
  to AC-11).
- **`$settings->set($c, $values, ifAbsent: true)`** and **`$c->setSettings($values, true)`**
  store the App's own tenant-level settings through the gateway
  (`PATCH /v1/settings/apps/{app}`), forwarding the platform's
  `x-revenexx-app-context`. Never throws: `['ok' => false, …]` on a refusal, an
  unreachable gateway, or a request without an app context (event/schedule runs). A
  write that stored something drops the tenant's cached reads. `writeTransport` is the
  test seam.
- **`stored`** on `load()` names the keys the tenant stored rather than defaulted.

Listed as 1.2.0 before, never tagged, released with 2.0.0:

- **`Trash::mount` gives an entity with `trash: true` its trash in one call**, the same
  as `mountTrash` in the JavaScript SDK. `DELETE <path>/{id}` puts a live row
  into the trash with its live children as one group and deletes a trashed row for
  good; `POST <path>/{id}/restore` brings the group back. `guard` refuses the trash
  (`409 trash_blocked`), `blockers` refuse the final delete (`409 delete_blocked`),
  `canDeleteForGood` can require its own permission (`403 not_permitted`). A check that
  throws blocks.
- **`$trash->purge($caller)`** is the scheduled job. It reads `trash_retention_days`
  through the gateway (`GET /v1/audit/settings`, 90 when unset;
  `REVENEXX_AUDIT_SETTINGS_URL` overrides the URL), deletes for good what is older
  through the same blockers, and writes the reason a row stays into
  `purge_blocked_reason`. When the retention cannot be read the run is skipped.
- **`GatewayCounter`** counts another App's records through the gateway for a cross-app
  blocker. A count it cannot get is an `unverifiable` blocker.
- **The `runtime` adapter forwards the request's `X-Revenexx-Audit`** to the data plane
  unchanged with every request, like `X-Revenexx-Market`. Baseline uses it to
  name the person behind a call in the record history; the SDK never reads it. Without
  one, or with a value that is not one line of visible ASCII, no header is sent and
  nothing else changes. `RemoteAdapter` takes it as the named argument `audit:`.
  `Actor` is unchanged.
- **The `runtime` adapter forwards the request's `X-Revenexx-Audit-Note`** to the data
  plane unchanged with every request, next to `X-Revenexx-Audit`. It says what a change
  is and why (URI-encoded JSON `{"title":"…","reason":"…"}`, sent by the Cockpit on a
  rollback); Baseline stores it with the history entry. The SDK never reads it and it
  never changes who is acting. Over 8192 bytes, or not one line of printable ASCII, it
  is dropped and nothing else changes. An App describing its own change passes
  `'auditNote' => …` in the runtime config (empty sends none); `RemoteAdapter` takes the
  named argument `auditNote:`.

## 1.1.1

Documentation only; no change in behaviour.

- **README rewritten for App developers.** It covers installation, generating the
  typed client with the revenexx CLI, a function entrypoint, the data client and
  queries, adapters, the router and one-line CRUD, errors and their codes, settings,
  the acting person, events, testing on the mock and versioning.
- **The compare-and-set retry loop** for an atomic decrement with `updateIf`.
- **Docblocks** refer to the JavaScript SDK by name.
- **`composer test` passes in a checkout of this package alone.** The tests that need
  the cases shared with the JavaScript SDK are skipped there.

## 1.1.0

- **Refusals are readable through the revenexx platform client.** Every refusal body
  now also carries `message` (the same as `error`) and `type` (the same as `code`).
  These are the names the platform client reads, so a caught refusal carries the
  App's reason and code instead of an empty message.
- **`Refusal::of($e)`** reads a refusal into `status`, `code`, `message`, `details`
  and the App that answered. It works for your own `HttpError` and for another App's
  refusal caught from the platform client, and answers `null` for a crash.
- **An uncaught refusal from another App** is logged with what the other App said.
  The caller still gets `500 internal_error`.

## 1.0.0

The first release. From here, the public classes and methods, the answers of the
routes the SDK mounts, and the status and `code` of every refusal are bound by
semantic versioning.

- **Data client:** `Client` with `list`, `page`, `get`, `create`, `update`,
  `updateIf` and `remove`. An operation the manifest does not grant is refused with
  `403 not_permitted`.
- **Adapters:** `mock` for tests, `remote` for a development tenant, and `runtime`,
  which is configured from the request the function serves.
- **Errors:** `HttpError` with stable codes. Refusals from the data plane are mapped
  to a status and a code, and no table or constraint name reaches a caller.
- **Router:** `Router\App` and `Router\RouteContext`. Answers are written as real
  JSON lists and objects.
- **One-line CRUD:** `Router\Crud::mount`. A list filter that cannot be applied is
  refused, never ignored.
- **Who is acting:** `Router\Actor`.
- **Settings:** `Settings`, resolved per market, cached, and falling back to your
  defaults when the platform cannot be reached.
- **The App's own events:** `events()->emit()`, recorded instead of published on the
  `mock` adapter.
