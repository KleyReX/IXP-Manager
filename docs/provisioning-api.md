# Provisioning API

A stateless, machine-to-machine API through which an external system such as an ordering or
billing platform creates, reads, changes and removes members, their contacts and portal users,
and their connections to the exchange - instead of writing to IXP Manager's database.

It exists because the existing API v4 is a read and export surface: it publishes switch
configuration, route server configuration, Nagios targets and DNS data, but has no endpoint
which creates a member, a user or a port. Those live only in the web controllers.

> **Note on the existing endpoints.** The POST endpoints under `admin/api/v4` — including
> `switch/{s}/switch-port-prewired` — are built for the browser. That route group carries the
> `web` middleware, whose `PreventRequestForgery` accepts a request only with the session's CSRF
> token or a same-origin `Sec-Fetch-Site` header. This API sits in its own route group without
> `web`, authenticated by API key alone.

## Off by default

These endpoints do not exist until an operator asks for them:

```dotenv
IXP_API_PROVISIONING_ENABLED=true
```

Without it the routes are never registered and every path answers `404`. They are the only
endpoints in IXP Manager which let an external caller create and change business objects, so an
upgrade must not be able to expose an installation to something it did not choose.

`POST /onboarding` keeps the references of its orders in the table `provisioning_references`,
which IXP Manager's migrations create and extend: run `php artisan migrate` with the update, as
after any upgrade. Without the table an order with a reference fails.

Further keys under `ixp_api.provisioning`: `require_api_key` (`IXP_API_PROVISIONING_REQUIRE_KEY`,
default true), `allowed_ips` (`IXP_API_PROVISIONING_ALLOWED_IPS`, comma-separated addresses and
CIDR ranges, empty means unrestricted; an entry which is neither, such as `192.0.2.0/` or
`10.0.0.0/x`, matches nothing and is logged as an error), `rate_limit`
(`IXP_API_PROVISIONING_RATE_LIMIT`, default 60 a minute per user — the owner of the key, so
several keys of one user share it — zero disables), `manage_superusers`
(`IXP_API_PROVISIONING_MANAGE_SUPERUSERS`, default false: superusers are left to the web UI, see
*Superusers*), `orderable_port_types` (`IXP_API_PROVISIONING_ORDERABLE_PORT_TYPES`, default
`0,1`: the switch port types which can be ordered - see *Switches, infrastructures and free
ports*), `duplicate_asn` (`IXP_API_PROVISIONING_DUPLICATE_ASN`, default `allow`: whether a new
member may have an AS number another member holds - see *An AS number in use*), `auto_ip.exclude`
(`IXP_API_PROVISIONING_AUTO_IP_EXCLUDE`, default empty: addresses and networks `"auto"` never
hands out - see *Creating a connection*), `snmp_poll.timeout_ms`, `.retries` and `.deadline`
(`IXP_API_PROVISIONING_SNMP_POLL_TIMEOUT_MS`, `_RETRIES`, `_DEADLINE`, defaults 1000, 5 and 0 for
none: the bounds of an SNMP poll of a switch - see *Discovering switch ports (SNMP)*),
`readiness.snmp_max_age_minutes` (`IXP_API_PROVISIONING_READINESS_SNMP_MAX_AGE_MINUTES`, default
60: how old the stored state of a switch port may be - see *Readiness*) and
`readiness.irrdb_max_age_hours` (`IXP_API_PROVISIONING_READINESS_IRRDB_MAX_AGE_HOURS`, default
24: how old a member's IRRDB data may be). The rate limit counts only requests which passed
everything in front of it — the allow-lists, the key and its privilege, the ids in the path and
`X-Correlation-Id` — so callers sharing an address do not share it and requests with an invalid
key do not use it up. A request over the limit gets `429` with `Retry-After`. Every answer to a
request which counted carries `X-RateLimit-Limit` and `X-RateLimit-Remaining`, an error of the
endpoint included; a request refused before the limit gets neither, and with a zero limit no
answer does.

`allowed_ips` - the global list and the list of a key - is checked against the address Laravel
reports for the request, which honours `TRUSTED_PROXIES` and `TRUSTED_HEADERS` (see
`.env.example`):

- Without `TRUSTED_PROXIES` it is the address which connected. Behind a reverse proxy on another
  host every request then appears to come from the proxy: list the proxy only if it admits
  nobody but the calling system.
- With the proxy in `TRUSTED_PROXIES` and `for` in `TRUSTED_HEADERS` it is the client address the
  proxy forwards, so the lists name the calling system, not the proxy. Setting `TRUSTED_PROXIES`
  where the lists name the proxy changes the address checked: change the lists at the same
  time, or the calling system is refused.
- `TRUSTED_PROXIES=*` trusts whichever host connects. Use it only if IXP Manager cannot be
  reached except through the proxy: otherwise a caller which reaches it directly sends an
  allowed address in `X-Forwarded-For`, and the allow-lists no longer restrict anything.

The host name the calling system uses must be the host of `APP_URL` or be listed in
`TRUSTED_HOSTS`. A request for any other host name - an internal alias, an IP address - is
refused with `400` and changes nothing (except with `APP_ENV=local`).

Links in the mails a request sends - the link to set a password in the welcome email - start
with `APP_URL`, its scheme included, whatever host name and scheme the calling system used: the
person they are mailed to cannot be expected to reach an internal name. Mails sent from the
console link to `APP_URL` as well.

## Authentication

Every endpoint requires a **superuser** API key, passed in the header:

```
X-IXP-Manager-API-Key: ixpm_ident1234567_sec876543210...
```

A non-superuser key gets `403`; no key gets `401`. `GET /ping` confirms the key and returns the
resolved username — the way to verify a deployment without creating anything.

The key is the only credential these endpoints accept. A browser session is not accepted in
place of a key, and not alongside one either: the cookies of a request carrying a key are
discarded before the session starts, so a logged-in superuser's browser cannot vouch for a key
that is wrong.

Four operational points:

- **Keys expire after at most 12 months** (`ixp_fe.api_keys.max_expires_duration`). An
  unattended service will fail with `401` exactly once a year unless the key is rotated.
- **`allowed_ips` on an API key is enforced on these endpoints** — for modern and legacy keys
  alike — and nowhere else in IXP Manager. The same key used against other API v4 endpoints
  is not restricted by it, so it remains a full-access superuser credential there. Restrict
  `/admin` at the web server or firewall to the address of the calling system as well.
  The key management UI does not show the column; it is set in the database, in the same
  format as the global list:

  ```sql
  UPDATE api_keys SET allowed_ips = '192.0.2.10,2001:db8::/48' WHERE token_identifier = 'ident1234567';
  ```

  The token identifier is the part of a modern key between the first and the second `_`.
- **The global `allowed_ips` is checked first**, before the key is looked at or an id in the
  path is looked up: a caller from an address it excludes gets `403` for every request, and
  learns nothing about keys or ids. The allow-list of the key is checked once the key is known.
- **The key cannot lock itself out.** It authenticates as its owner. IXP Manager refuses the
  key of a disabled user or of a user whose default member is not active, and these endpoints
  refuse a user who is not a superuser on that member. A request which would bring one of those
  about is refused with `409` and changes nothing: closing or suspending the owner's own member
  (`PATCH /member/{cust}`), and disabling, renaming or deleting the owner or lowering its
  privilege on its default member (see *Users*). Such a change is made in the web UI, or with
  another superuser's key.

## Conventions

- Base path: `/admin/api/v4/provisioning`
- **`X-Correlation-Id`** (optional, every endpoint): 1 to 100 characters from
  `A-Z a-z 0-9 . _ : -`; an empty value counts as not sent (see below), anything else is `422`
  before anything is written, whether webhooks are on or off. Stamped on every webhook event
  the request causes, so that a caller which also receives the webhooks recognises the echo of
  its own commands - see [provisioning-webhooks.md](provisioning-webhooks.md) - and echoed in
  the `X-Correlation-Id` header of every answer once the request has passed the allow-lists,
  the key and its privilege and the ids in the path: the endpoint's own answers, errors
  included, and the `429` of the rate limit carry it; a `401`, a `403`, the `404` of an unknown
  id and the `422` of an invalid value do not. An empty value gets neither an echo nor a
  correlation id: it names no command, and web servers and proxies need not pass an empty
  header on.
- Anything which creates, changes or removes state uses `POST`, `PATCH` or `DELETE` — never
  `GET`. There is no `PUT`: nothing is replaced wholesale.
- **`PATCH` changes only what it is given.** A field left out keeps its value; a field sent as
  `null` is cleared, or refused where the web form requires it. The request is completed with
  the stored values and validated as the web edit form would validate the whole record — users,
  contacts and notes excepted, whose PATCH validates only the fields sent (see there) — and the
  response carries `changed`: the fields which actually changed, empty when the PATCH matched
  what was stored.
- **Ids in a path are digits.** `member/2abc` matches no route and is a `404`; it is never looked
  up. (Route model binding would otherwise hand such a value to MySQL, which casts `2abc` to `2`:
  a PATCH of `member/2abc` would change member 2.)
- **Ids come from the path, never from the body.** A `cust` or `id` key in a request body is
  ignored. Where the inherited web rules read the record being changed through such a name -
  members, billing details, new users, the sections of an onboarding order - it is removed before
  validation, because a body value would take the route's place: that ends in a `500`, or exempts
  somebody else's username from the uniqueness check. The user and member link endpoints remove
  every key named like one of their route parameters (`u`, `cust`) for the same reason. Any other
  field a request does not take is ignored as well.
- Responses are JSON, with one exception worth knowing: `401` and `403` raised by IXP Manager's
  own API v4 middleware (`ApiAuthenticate`, `assert.privilege`) are plain text (`Unauthorized.`,
  `API key expired`, `Insufficient permissions`), not JSON. Only the guards added here answer with
  `{message}`. A client must not assume a JSON body on an authentication failure.
- Every representation is an explicit field list, built by the presenters in
  `IXP\Support\Provisioning\Presenters` rather than by the model's `toArray()`: a column added to
  the schema does not appear on its own, and no secret ever does - no password hash, remember-me
  token, SNMP community or BGP MD5 secret (those are write-only, reported as `*_set`).
- Validation failures are `422` with `message` and `errors`, the latter keyed by field.
  Refusals raised by the code itself — an address outside the pool, an unusable switch port —
  are `422` with `message` only. Text the database cannot store — an emoji for a column in
  `utf8mb3`, a `Ł` for one in `latin1` — is `422` with `errors` and
  `reason: unsupported_characters`, found before anything else is checked: see *Text the
  database cannot store*.
- `201` for something created, `200` for a read, a change, a delete or a no-op — and for a
  `POST` which found what it would have created (`POST /irrdb-source`) — `404` for an unknown
  id, `409` for a conflict which is not a validation problem: the state a record is in refuses
  the change, with a `message` saying why (a billing change for a member whose billing its
  reseller manages, the last port of a connection), or another request won a race. A refused
  request writes nothing.
- `202` for a request which queued a job rather than doing the work itself, with `Location`
  where to follow it (`POST /member/{cust}/irrdb/refresh` on an installation with a queue
  worker). `503` when the installation, or a service it relies on - the mail server, bgpq3 /
  bgpq4 and the IRRDB, a switch polled by SNMP - cannot do what was asked; `500` only for the
  unexpected.
- Where a caller has to tell several `409` or `503` of an endpoint apart, the body carries
  `reason` next to `message`: a fixed snake_case word, listed with the endpoint.
- Booleans in a query string are `1` or `0`: Laravel's `boolean` rule refuses the words `true`
  and `false` there. `current` on `GET /member` takes both forms; `active` on `GET /switch`,
  `GET /patch-panel` and `GET /patch-panel-port` also takes `all`.
- Lists say when they are incomplete: `truncated` where a `limit` cut one short, `total` where
  one is paged with `limit` and `offset`.

## Members

```http
GET   /admin/api/v4/provisioning/member
POST  /admin/api/v4/provisioning/member
GET   /admin/api/v4/provisioning/member/{cust}
PATCH /admin/api/v4/provisioning/member/{cust}
GET   /admin/api/v4/provisioning/member/{cust}/billing-registration
PATCH /admin/api/v4/provisioning/member/{cust}/billing-registration
POST  /admin/api/v4/provisioning/member/{cust}/offboard
GET   /admin/api/v4/provisioning/member-tag
GET   /admin/api/v4/provisioning/member/{cust}/tag
PATCH /admin/api/v4/provisioning/member/{cust}/tag
```

The member payload is validated with the same rules as the web form, plus a small addition —
see *Validation* below.

```json
{
  "name": "Example Networks Ltd",
  "shortname": "example",
  "abbreviatedName": "EXAMPLE",
  "type": 1,
  "status": 1,
  "datejoin": "2026-08-01",
  "autsys": 65550,
  "maxprefixes": 500,
  "maxprefixesv6": 500,
  "peeringemail": "peering@example.com",
  "peeringmacro": "AS-EXAMPLE",
  "nocemail": "noc@example.com",
  "peeringdb_oauth": true
}
```

`shortname` is lower-case letters and digits only (`^[a-z0-9]+$`), at most 30 characters, and
unique. The web rule enforces the format in full (#1205); an older rule only required one
such character, so existing members may hold others — see *Changing a member* for how those
are treated. `datejoin` and `dateleave` are `Y-m-d`.

`peeringdb_oauth` — whether the member's users may log in with their PeeringDB account — is
accepted on creation as well as on change. Left out, it takes the database default, which is
`true`, as in the web form, where the box is ticked for a new member. The `member` section of
`POST /onboarding` accepts it too, since it is validated with the same rules.

`PeeringDB` lookup remains available at the existing endpoint
`GET /admin/api/v4/customer/query-peeringdb/asn/{asn}` and is a useful way to pre-fill this.

`duplicate_asn` (`allow`, `allow_if_left` or `refuse`) says what to do when another member holds
the AS number already - see *An AS number in use*. It is not stored, and `PATCH /member/{cust}`
takes it as well.

A member's portal users are created with `POST /member/{cust}/user` and its connections with
`POST /member/{cust}/connection`; both are described under *Users* and *Connections*.

### An AS number in use

IXP Manager does not require an AS number to be unique, and neither does this API by default:
`POST /member` creates a member whose AS number another member holds, as the web form does. Some
duplicates are wanted - a network connected directly and through a reseller - but each one costs
something: the route server configuration builds one import filter per AS number, the peering
matrix keys by it, and the PeeringDB login has to choose one member for it. A caller, or the
installation, can therefore have such a member refused:

| `duplicate_asn` | an AS number another member holds is |
| --- | --- |
| `allow` | accepted — the default |
| `allow_if_left` | refused while one of those members has not left |
| `refuse` | refused, whether those members have left or not |

A member **has left** when its leave date is today or earlier — the definition IXP Manager uses
to decide who may log in (`Customer::scopeNotDeleted()`), so a member offboarded today can be
followed by a new one today. Neither the status nor a leave date in the future counts: a
suspended member, one not connected yet, one which has not joined yet and one with a leave date
next month all hold their AS number. A member's type does not matter either — an associate member
with an AS number in the column holds it like any other. A member without an AS number, an
associate member being the usual one, is not checked.

`duplicate_asn` in the request wins; without it — or with `null` — the setting
`ixp_api.provisioning.duplicate_asn` (`IXP_API_PROVISIONING_DUPLICATE_ASN`) applies, in either
direction. A caller refused under `refuse` can therefore decide that the second member is wanted
and send `allow`. A setting which is none of the three values — a typo such as `refuze`, or
`allow-if-left` — is read as `refuse` and logged as an error every time it is used: a mistake must
not let in the duplicates the setting was meant to keep out, and it refuses only what would be a
duplicate. Case and surrounding spaces do not matter; empty is `allow`. Before switching the
setting, look for the duplicates that exist already
(`GET /member?autsys=...`, or in the database:
`SELECT autsys, COUNT(*) FROM cust WHERE autsys IS NOT NULL GROUP BY autsys HAVING COUNT(*) > 1`),
and tell the callers which do not send the field.

A refusal is `409`, and nothing is created:

```json
{
  "message": "AS64500 is used by Example Networks (id 42, left on 2026-03-31) already. Nothing was created. To create the member with this AS number all the same, send duplicate_asn: allow.",
  "reason": "asn_in_use",
  "autsys": 64500,
  "duplicate_asn": "refuse",
  "members": [
    { "id": 42, "name": "Example Networks", "shortname": "example", "type": 1, "status": 1,
      "autsys": 64500, "datejoin": "2019-05-01", "dateleave": "2026-03-31", "left": true }
  ]
}
```

`duplicate_asn` is the rule which was applied, and `members` the members it counted, in `id`
order: under `allow_if_left` those which have not left, under `refuse` all of them - except for a
member coming back with its AS number (see *A member who comes back*). `left` is "has left" as
defined above, not `has_left` of the member representation, which any leave date makes true;
`GET /member/{cust}` has everything else.

Validation comes first: a `shortname` which is taken is a `422` before the AS number is looked at.
A member returning under its old shortname therefore gets the `422`, not this list — look the AS
number up with `GET /member?autsys=` instead.

The check and the creation run under a lock on the AS number (see *Concurrency*), so of two
requests for one AS number the second sees the member the first one created. Another request
which holds that lock for more than five seconds makes this one give up with `409` and
`{"message": ..., "reason": "asn_locked"}`, having checked and created nothing: send it again.
Under `allow`, and for a member without an AS number, there is no check and no lock.

`PATCH /member/{cust}` applies the rule to the two changes which make a member one more holder
of an AS number: another AS number, and coming back after it has left (see *A member who comes
back*). The refusal reads "Nothing was changed", and nothing is.

The rule is this API's. The web UI neither checks nor takes the lock, and creates duplicates.
AS numbers above 2147483647 do not fit `cust.autsys`: MySQL, which IXP Manager runs
without strict mode, stores 2147483647 instead, and the check does not find a duplicate among
such members.

### The member representation

Every member endpoint — create, read, change, list — returns the same field list, so a member
can be diffed against the caller's records whichever way it was fetched. The fields are the ones
`POST /member` takes, plus:

| field | meaning |
| --- | --- |
| `id` | `cust.id` |
| `is_current` | Joined on or before today and the leave date, if any, not yet passed — `Customer::SQL_CUST_CURRENT`, the definition the switch, route server, IRRDB and IX-F exports use. **True through the leave date itself.** |
| `has_left` | A leave date is set — any leave date, a future one included (`Customer::hasLeft()`). A PeeringDB OAuth login, for one, links no member on that basis. |
| `in_manrs`, `in_peeringdb` | Maintained by the scheduled MANRS and PeeringDB jobs. Read-only. |
| `tags` | The member's tags, `[{id, tag, display_as, internal_only}]` ordered by `id`, internal ones included; `[]` for none. Set with `PATCH /member/{cust}/tag` - see *Member tags*. |
| `creator` | Who created the member, as a string: the user id for members created through the web UI or this API, a username on older rows. |
| `lastupdatedby` | User id of the last save of the web edit form, or of the last `PATCH /member/{cust}` or `PATCH /member/{cust}/tag` which changed something; `null` if there was none. |
| `created_at`, `updated_at` | ISO 8601 with offset. `datejoin` and `dateleave` are `Y-m-d`, or `null` (below). |

`is_current` and `has_left` disagree for a member whose leave date is today or in the future:
it has left in the sense of `has_left` and is still current. Ask the question you mean.
`is_current` is evaluated by MySQL with `CURRENT_DATE()`, exactly as the exports evaluate it — so
around midnight it follows the database's clock, which need not be in `app.timezone`.

`datejoin` and `dateleave` are `null` where the column holds no calendar date. MySQL, which IXP
Manager runs without strict mode, stores a date it cannot read as `0000-00-00` instead of refusing
it — a value the web rule `date` passes, such as `24.11.2026`, ends up so (see *Validation*). IXP
Manager counts a leave date like that as set and passed: `has_left` is true and `is_current` false
although `dateleave` is `null`.

The response to `POST /member` is the member as stored, read back after the insert, so a field
left to its database default is reported with that default — `peeringdb_oauth` as `true`.

### Listing members

```http
GET /member?current=1&autsys=65550
GET /member?updated_since=2026-11-01T00:00:00Z&limit=500
```

```json
{
  "members": [ { "id": 97, "shortname": "example", "...": "as GET /member/{cust}" } ],
  "total": 1
}
```

Ordered by `id`. `total` counts every match, not just the page.

| parameter | selects |
| --- | --- |
| `limit` | page size, default 100, at most 1000 |
| `offset` | members to skip, in `id` order |
| `status` | `1` Normal, `2` Not Connected, `3` Suspended |
| `type` | `1` Full, `2` Associate, `3` Internal, `4` Pro-bono |
| `current` | `1`/`true`: `is_current` members; `0`/`false`: all others, a member without a join date included. The two partition the members. |
| `autsys` | AS number |
| `shortname` | exact shortname (the column's collation compares case-insensitively) |
| `q` | substring of the name or the shortname; `%` and `_` are literal |
| `reseller` | members resold by this member id |
| `tag` | members carrying this tag (`cust_tag.id`) |
| `updated_since` | `updated_at` at or after this point in time — see below |

An unknown member id for `reseller`, an unknown tag, a value outside the sets above and **any
parameter not in this table** are `422`. The web member list ignores what it does not
recognise; for an unattended caller a misspelt `shortname` would return the first page of all
members, and the first entry would look like the match.

**`updated_since` is a convenience, not a change feed.** It compares with `cust.updated_at`,
inclusively, and an offset in the value is honoured. Feed back the greatest `updated_at` you have
seen and expect to see those members again. Where it misleads:

- Writes which bypass Eloquent leave `updated_at` alone. The daily MANRS and PeeringDB jobs
  (`ixp-manager:update-in-manrs`, `ixp-manager:update-in-peeringdb`) reset `in_manrs` /
  `in_peeringdb` for every member that way, so a member dropping out of MANRS or PeeringDB is
  never reported.
- Conversely those jobs then set the flag again through the model, which touches `updated_at`:
  every current member listed in MANRS or PeeringDB shows up as changed after every run.
- A member whose `updated_at` is NULL — one never changed through Eloquent — never matches.
- Changes to the billing and registration details are not changes to `cust` and do not touch
  its `updated_at` — except when a PATCH has to create a missing record and links it to the
  member.
- A change of tags through `PATCH /member/{cust}/tag` moves `updated_at`; one made in the web
  UI does not.

### Changing a member

`PATCH /member/{cust}` takes any subset of the member's fields — the ones `POST /member` takes.
A field that is left out keeps its value; a field sent as `null` is cleared. Setting a leave date
is therefore just:

```json
{ "dateleave": "2026-11-01" }
```

The change is validated as the web edit form validates it: the request is completed with the
member's current values and the result runs through the same rules. **A stored value which is not
sent never fails the change.** Members created before a rule was tightened, or outside the web
form, hold values the rules refuse today — a shortname with capitals, a hyphen or a dot from
before the format `^[a-z0-9]+$` was enforced, a NOC phone number with a slash or more than 25
characters, an empty `nocemail` or `peeringpolicy`. What the rules find wrong with a field which
is not sent is ignored, and the field keeps its value; a field which is empty today and not sent
is not filled in at all. The reseller checks across fields still see the completed request, so
`{"isReseller": false}` is refused while the member has resold members.

A join or leave date stored as `0000-00-00`, which `GET` shows as `null` (see *The member
representation*), is such a value too: it stays as it is unless a date is sent. `null` sent for it
is what `GET` showed sent back, and changes nothing — the date is neither validated nor written,
nor named in `changed`. A member read with `GET` and sent back as a whole therefore remains one
which has left. Only a real date replaces such a value; to clear a leave date like that, send a
date first and `null` after it.

A value that is sent is validated in full, also when it is the stored value sent back. The one
exception is the web form's own: the shortname's format is checked only when the shortname is
changed — `required`, the maximum length of 30 and uniqueness always.

Only the fields sent are written. The reseller in particular is left alone unless `isResold` or
`reseller` is sent; the web edit form, which shows those fields only in reseller mode, clears it
on every save otherwise.

For an associate member the AS number, the peering and the NOC fields do not apply (see
*Validation*): a PATCH which would change one of them is refused with `422` — clearing a stored
value with `null` included. The stored value sent back unchanged is accepted, so a member read
with `GET` can be sent back as a whole.

The response is the member as `GET /member/{cust}` returns it, plus `changed`: the attributes
which actually changed, empty if the PATCH matched what was stored. `true` and `false` match a
stored `1` and `0`, `false` matches an `activepeeringmatrix` stored as `NULL`, which `GET` shows
as `false`, and `null` a date stored as `0000-00-00` (above). A PATCH which changes nothing
writes nothing — `lastupdatedby` and `updated_at` stay as they are, so a replayed request does
not put the member into `updated_since`. Fields outside the edit form (`id`, `creator`, the
company detail ids, `tags`, ...) are ignored: a member read with `GET` can be sent back with its
`tags`, and they stay as they are. Tags are set with `PATCH /member/{cust}/tag`.

**The member of the key's own user cannot be deactivated here.** IXP Manager refuses the key of
a user whose default member is suspended or has left, so a PATCH of that member which sets
`status` to *Suspended*, or a leave date which has passed, would lock the caller out with its own
request. It is refused with `409` and nothing changes. The check is the query `ApiAuthenticate`
runs, asked inside the transaction, so it judges the change exactly as the next request would.

**Another AS number, or a member coming back, is checked against `duplicate_asn`** - sent with
the PATCH, or the installation's default - as a new member is (see *An AS number in use*): a
refusal is `409` with `reason: asn_in_use`, and nothing is changed. A member comes back when a
leave date which has been reached - today or earlier - is replaced by none, or by one in the
future. Every other change is written without a check, also for a member which shares its AS
number already: the leave date of a member which is still here, the status, any other field.
`duplicate_asn` is never written and never in `changed`.

### A member who comes back

A member which has left and returns under its AS number can be brought back, or created anew.
Where `duplicate_asn` is `refuse`, `POST /member` refuses the new record with `409` and lists the
old one; where it is `allow_if_left` or `allow`, nothing points to the old record at all. Look
for it first: `GET /member?autsys=64500`.

**Bringing the old record back** keeps its id, its history, its billing and registration details,
its contacts and its users:

1. **Review its users and contacts** (`GET /member/{cust}/user`, `GET /member/{cust}/contact`)
   and remove what should not come back. Its users can log in again the moment step 2 has gone
   through, whatever the join date - the accounts of people who have long left the company among
   them.
2. **`PATCH /member/{cust}`** with `{"dateleave": null, "status": 1}`, and a new `datejoin` if
   the exchange counts the membership from the return. This is checked under `refuse` and
   `allow_if_left`: another member with the AS number which has not left makes it a `409` with
   that member listed. Members which have left do not count here, under `refuse` either - they
   held the AS number alongside this one before, and bringing it back adds no new holder. Stored
   values the rules refuse today do not fail the PATCH unless they are sent (see *Changing a
   member*).
3. **The billing and registration details**, if they have changed:
   `PATCH /member/{cust}/billing-registration`.
4. **The connection**: `POST /member/{cust}/connection`, which refuses a member whose leave date
   has passed, or which is suspended - hence the PATCH first.

**A new record** - under `allow_if_left`, or with `duplicate_asn: allow_if_left` or `allow` in
the request - leaves the old one as it is, as history. It needs a shortname of its own: the old
record keeps its shortname, which is unique (`422`). The old record keeps its users, too. A user
who logs in through PeeringDB and is linked to no member with the AS number which is without a
leave date - not linked yet, or linked to the old record only - is linked to the member with the
AS number which has none, the one with the lowest id if there are several, provided that member
takes PeeringDB logins: full or pro-bono, not suspended, `peeringdb_oauth` set; otherwise the
login links none. A leave date there is any leave date, one in the future included - not "has
left" as defined above (`Customer::hasLeft()`). A link to the old record stays - a PeeringDB login
removes only links it made itself, and only to a member whose network PeeringDB does not list for
the user or which has `peeringdb_oauth` off - so such a user is linked to both records. A user
who does not log in through PeeringDB stays with the old record only.

The order of the two steps matters for the check, not for the result: a member brought back
while a second one with the AS number has not left is refused under either rule; a second member
created while the first has not left is refused under `allow_if_left` as well.

`POST /member/{cust}/offboard` with an explicit leave date in the future moves the leave date of
a member which has left without this check, and its users can log in again until then (see
*Offboarding a member*).

### Member tags

```http
GET   /member-tag
GET   /member/{cust}/tag
PATCH /member/{cust}/tag
```

Member tags (`cust_tag`) are labels an exchange attaches to members, to group them and to filter
the member list (`GET /member?tag={id}`) and the exports. The tags themselves are defined in the
web UI; this API reads them and sets them on members, but creates, renames or deletes none. An id
which names no tag is refused, never turned into a new tag.

`GET /member-tag` lists them, ordered by `tag` as the web list is, so that a caller can map names
to ids:

```json
{
  "member_tags": [
    { "id": 3, "tag": "route-server-only", "display_as": "Route Server Only",
      "description": null, "internal_only": false,
      "created_at": "2026-06-19T11:38:28+00:00", "updated_at": "2026-06-19T11:38:28+00:00" }
  ]
}
```

`GET /member/{cust}/tag` answers `{"tags": [...]}`: the member's tags as the member
representation carries them, `{id, tag, display_as, internal_only}` ordered by `id`.

`PATCH /member/{cust}/tag` sets them, in one of two ways:

- `tags` is the complete list of tag ids, as the web form posts it: a tag missing from it is
  removed, and `[]` or `null` removes every tag.
- `add` and/or `remove` change single tags and leave every other tag alone - for a caller which
  is not the only one to set tags, staff in the web UI included. A tag in `add` which the member
  has, or in `remove` which it does not have, is no change.

```json
{ "add": [ 3 ], "remove": [ 1 ] }
```

The answer is the member's tags after the request, plus `changed`: `["tags"]`, or `[]` when the
request changed nothing.

```json
{
  "tags": [ { "id": 3, "tag": "route-server-only", "display_as": "Route Server Only", "internal_only": false } ],
  "changed": [ "tags" ]
}
```

- **Refused with `422`, and nothing written:** an id which names no tag, the same id twice in one
  list, `tags` together with `add` or `remove`, the same id in `add` and in `remove`, a body with
  none of the three, and any other key - a misspelt `tags` must not be a successful request which
  changed nothing. The web form validates nothing; an unknown id ends there in a database error.
- **Internal tags** (`internal_only`) are listed, shown and set like any other, as the web UI does
  for superusers - the only users this API admits. A calling system which shows tags to members
  has to leave them out itself.
- **A change is a change of the member:** `lastupdatedby` names the key's owner and `updated_at`
  moves, so that `updated_since` finds it. The web UI leaves the member row alone when tags change.
  A request which changes nothing writes nothing, so it can be repeated safely.
- **Only the tags are validated**, not the member: a member which holds values the member rules
  refuse today, or which has left or is suspended, can be tagged, as in the web UI.
- **Tags reach beyond IXP Manager.** The IX-F member export (`/api/v4/member-export/ixf`) lists a
  member's tags under `ixp_manager.tags` when it is asked for `?withtags=1` - every tag but the
  internal ones unless a superuser asks - and the export is public by default
  (`IXP_API_JSONEXPORTSCHEMA_PUBLIC`). A tag named in `IXP_API_JSONEXPORTSCHEMA_EXCLUDE_TAGS` takes
  the member out of that export altogether. A tag set here has the same effect as one set in the
  web UI, without anybody looking at the result.
- **`409`** with `reason: concurrent_change` comes only from a race with the web UI, which set the
  same tag on the same member at the same moment. Nothing was changed; read the tags again and
  retry.

`POST /member` and the `member` section of `POST /onboarding` take no tags: `tags` sent there is
ignored, like any other field they do not take, and the member is created without any. Set them
afterwards with this PATCH, which can be repeated without harm. Offboarding leaves a member's tags
as they are.

### Billing and registration details

```http
GET   /member/{cust}/billing-registration
PATCH /member/{cust}/billing-registration
```

The member's registered company details and billing details — the web's "Billing /
Registration Details" form. `POST /member` and `POST /onboarding` create both records - the
registered name set to the member's name, everything else empty; this is how they are filled
without writing to the database.

```json
{
  "billing_registration": {
    "member_id": 97,
    "billing_managed_by_reseller": false,
    "registration": {
      "registeredName": "Example Networks GmbH", "companyNumber": "HRB 12345",
      "jurisdiction": "Frankfurt am Main", "address1": "Hanauer Landstrasse 1",
      "address2": null, "address3": null, "townCity": "Frankfurt", "postcode": "60314",
      "country": "DE", "notes": null,
      "created_at": "2026-08-01T10:00:00+02:00", "updated_at": "2026-11-24T21:03:34+01:00"
    },
    "billing": {
      "billingContactName": "Accounts Payable", "billingFrequency": "QUARTERLY",
      "billingAddress1": "Postfach 100", "billingAddress2": null, "billingAddress3": null,
      "billingTownCity": "Offenbach", "billingPostcode": "63065", "billingCountry": "DE",
      "billingEmail": "billing@example.net", "billingTelephone": "+49 69 1234567",
      "purchaseOrderRequired": false, "purchaseOrderNumber": null,
      "invoiceMethod": "EMAIL", "invoiceEmail": "invoices@example.net",
      "vatRate": "19", "vatNumber": "DE123456789", "billingNotes": null,
      "created_at": "2026-08-01T10:00:00+02:00", "updated_at": "2026-11-24T21:03:34+01:00"
    }
  }
}
```

The field names are the web form's, and `PATCH` takes the same names, flat:

```json
{ "billingEmail": "billing@example.net", "vatNumber": "DE123456789" }
```

Both records have a `notes` column. `notes` is the registration record's; the billing record's
is `billingNotes` — the web form's mapping. `country` and `billingCountry` are ISO 3166 alpha-2
codes, `billingFrequency` one of `MONTHLY`, `2MONTHLY`, `QUARTERLY`, `HALFYEARLY`, `ANNUALLY`,
`NOBILLING`, `invoiceMethod` `EMAIL` or `POST`, `purchaseOrderRequired` a boolean.

PATCH semantics are those of `PATCH /member/{cust}`: left out keeps, `null` clears, the
response carries `changed` (under the field names above), and only the fields sent are written.
A stored value which is not sent never fails the change — a `billingTelephone` from before the
phone number rule (7 to 25 characters of digits, spaces and `+ - ( ) .`, a `+` only in front,
at least 7 digits), a `country` or `billingCountry` written as a name rather than an ISO code.
It keeps its value. What is sent is validated in full, a stored value sent back included.

A record the member lacks — possible for members written to the database directly — reads as
`null`, and is created when a PATCH has something to store in it, as `POST /member` would have
created it.

Both tables are `latin1` in IXP Manager's schema: besides emoji, they cannot hold `Ł`, `ź`,
Cyrillic or CJK - `ü`, `ó`, `€` and the rest of Windows-1252 they can. Such a value is refused
with `422` and `reason: unsupported_characters` (see *Text the database cannot store*); an
installation whose tables were converted takes what they hold.

**Resold members in reseller mode.** With reseller mode on (`IXP_RESELLER_ENABLED`), a resold
member's billing is its reseller's business: the web form has no billing section for it and
leaves the record alone. `billing_managed_by_reseller` is then `true`, and a PATCH which would
change a billing field is refused with `409` — as a whole, registration fields included. Billing
fields sent with the values already stored are no change and are accepted. The billing record is
still reported, and its stored values are not validated on such a member's PATCH, since the web
form does not post them. (`IXP_RESELLER_RESOLD_BILLING` only hides links in the web UI; the web
controller does not consult it, and neither does the API.)

**Notification.** `IXP\Events\Customer\BillingDetailsChanged` fires when — and only when — the
billing record actually changed. The web fires it on every save of the form; for an unattended
caller retrying a PATCH that would mail the accounts team each time. Its listener mails
`ixp_fe.customer.billing_updates_notify` if set, and never for a resold member, in reseller
mode or not. The event fires after the change has been committed. A notification which fails —
the mail server is down, say — leaves the change made: the answer is the `200` for it, with the
failure in `warnings` (always present, empty when there is nothing to say) and in the IXP
Manager log. Nobody has been notified then; a retry of the PATCH changes nothing and notifies
nobody either, so whoever is to know must be told otherwise.

### Offboarding a member

```http
POST /admin/api/v4/provisioning/member/{cust}/offboard
```

Takes a member off the exchange, in one transaction:

- **Every connection is torn down**, each exactly as `DELETE /connection/{vi}` removes one - it is
  the same code: the physical interfaces through the inherited, fanout-aware `deletePi()`, the
  VLAN interfaces with their configured MACs, the discovered MACs, the sflow receivers and the
  virtual interface. Switch ports, IP addresses and MAC addresses are free for the next order;
  the address records stay in their VLAN's pool.
- **The member is closed**: a leave date (the one given, or today) and the status `2`,
  *Not Connected* - unless it is *Suspended*, which it stays.
- **The member record, its portal users and its contacts stay**, as history. Nothing else is
  changed. What the offboarding leaves behind is reported under `warnings`.

IXP Manager itself has no such action: the web closes a member by setting the leave date in the
edit form, which releases nothing. `PATCH /member/{cust}` and one `DELETE /connection/{vi}` per
connection reach the same end, but not atomically - a caller failing halfway is left with a
member half gone. Here all of it happens or none of it, and a dry run shows which.

Every field is optional:

```json
{ "dateleave": "2026-11-30", "dry_run": true, "expect_shortname": "example", "reason": "Contract 4711 terminated" }
```

| field | meaning |
| --- | --- |
| `dateleave` | `Y-m-d`, a real calendar date. Default: today - unless the member already has a leave date of today or earlier, which is then kept (below). Past and future dates are accepted, and so is one before `datejoin`: an order cancelled before the member joined. |
| `dry_run` | Boolean, default `false`. `true` answers what the request would do and does nothing. `1`/`0` and the strings `"true"`/`"false"` are accepted as well. Sent empty or `null` - a caller's variable left empty - it is a `422`, never read as `false`. |
| `expect_shortname` | The shortname of the member the caller means. If it is not exactly the shortname of `{cust}`, the answer is `422` and nothing is changed. Sent empty or `null`, it is a `422` as well. |
| `reason` | Up to 255 characters. Written to the log line of the offboarding and nowhere else; line breaks and other control characters become spaces. |

**Any other key is a `422`.** On purpose: a misspelt `dry_run` - `dryrun`, `dry-run` - must not
turn a preview into the real thing. There is no `status` either: an offboarded member is
*Not Connected*, or stays *Suspended*.

**Unattended clients should send `expect_shortname`.** The offboarding cannot be undone through
the API, and the member id is all that names its target. A wrong id - a mapping error in the
calling system, a stale cache - would otherwise take the wrong member off the exchange;
with `expect_shortname` it is a `422` instead.

**What the leave date means.** IXP Manager reads it on two clocks, which disagree about the day
itself:

- Logins and API keys: `Customer::scopeNotDeleted()` compares the leave date with the current
  date *and time*, so **a leave date of today already counts as left** - from the first second
  of the day, the member's users are refused (see the warnings below).
- The configuration exports - switch, route server, IRRDB, IX-F - use `Customer::SQL_CUST_CURRENT`
  and keep the member current **through** its leave date: `is_current` stays `true` until the
  day after. With the connections gone that changes little in the exports, but every other
  consumer of `is_current` sees a member still current on its leave date.

A leave date in the future does not postpone anything: the connections go now. To offboard on a
future date, call this endpoint on that date. *Not Connected* counts as active in IXP Manager, so
until a future leave date the member's users can still log in. A *Suspended* member stays
suspended - the suspension is somebody's decision, and *Not Connected* would let its users back
in until the leave date - so its users stay locked out.

When no leave date is sent and the member already has one which has been reached - today or
earlier - it is kept: it records when the member left, and a retry on a later day must not move
it. One in the future is brought forward to today, since the member is leaving now.

#### The answer

`200`, with what changed, what was removed and what stays behind:

```json
{
  "member": { "id": 97, "shortname": "example", "status": 2, "dateleave": "2026-11-24",
              "is_current": true, "has_left": true, "...": "as GET /member/{cust}" },
  "changed": [ "dateleave", "status" ],
  "removed": {
    "connections": [
      { "id": 1, "custid": 97, "name": "Port-Channel", "trunk": false, "lag_framing": true,
        "channelgroup": 1,
        "physical_interfaces": [
          { "id": 1, "status": 1, "speed": 1000, "duplex": "full", "rate_limit": null, "autoneg": true,
            "switchport": 3, "switchport_name": "GigabitEthernet3", "switch": 1, "switch_name": "switch1" },
          { "id": 2, "...": "the second port of the LAG" }
        ],
        "vlan_interfaces": [
          { "id": 1, "vlan": 1, "ipv4enabled": true, "ipv4address": "10.1.0.10", "ipv6enabled": true,
            "ipv6address": "2001:db8:1::10", "...": "as GET /member/{cust}/connection" }
        ] },
      { "id": 2, "...": "the second connection" }
    ],
    "physical_interfaces": 3,
    "vlan_interfaces": 2,
    "mac_addresses": 0,
    "discovered_mac_addresses": 0,
    "sflow_receivers": 0,
    "ip_addresses": [
      { "id": 10,  "vlan": 1, "protocol": 4, "address": "10.1.0.10" },
      { "id": 16,  "vlan": 1, "protocol": 6, "address": "2001:db8:1::10" },
      { "id": 137, "vlan": 2, "protocol": 4, "address": "10.2.0.11" },
      { "id": 417, "vlan": 2, "protocol": 6, "address": "2001:db8:2::11" }
    ]
  },
  "warnings": [
    "This member has 6 staged and 6 production route server filter rule(s). They stay: with no route server session left they have no effect, and IXP Manager removes them only with the member itself.",
    "1 portal user(s) have no active member besides this one: example-admin (id 5). They are neither disabled nor deleted, but from 2026-11-24 on IXP Manager refuses their login (\"Your user account is not associated with any active members.\"), ends a session of theirs at its next request and refuses their API keys. DELETE user/{u} removes a user for good."
  ],
  "dry_run": false
}
```

- `member` - as `GET /member/{cust}` returns it, after the change.
- `changed` - the member attributes which changed, `dateleave` and `status`, as
  `PATCH /member/{cust}` reports them; empty when they already held what was asked for. A
  *Suspended* member keeps its status, so for it only `dateleave` can appear.
- `removed.connections` - one entry per connection torn down, in the shape
  `GET /member/{cust}/connection` returns, as it was just before.
- `removed.physical_interfaces`, `vlan_interfaces`, `mac_addresses` (configured, `l2address`),
  `discovered_mac_addresses` (`macaddress`, filled by the layer 2 address tooling) and
  `sflow_receivers` - how many of each went with them.
- `removed.ip_addresses` - every address released to its pool: the pool entry's id (the `id` of
  `GET /vlan/{vlan}/address`), its VLAN, its family and the address.
- `warnings` - what stays behind; see below. Not errors: the request succeeded.
- `dry_run` - whether this was only a preview.

**Idempotent.** A member without connections whose leave date and status already are what the
request asks for is not written at all: `200`, nothing removed, `changed: []`. A retry of an
offboarding which went through answers as the first call did, except that nothing is removed -
unlike `DELETE /connection/{vi}`, which answers `404` the second time.

**Dry run.** With `dry_run: true` the request goes through every step - the checks, the member
change, the teardown, the warnings - inside its transaction, and then rolls all of it back. The
answer is therefore what the real request would answer, not a second implementation's guess: the
same body, short of `dry_run` and the member's `updated_at`, and the same `409`. Nothing is
written, logged or taken out of the cache. While it runs, a dry run holds the same row locks as
the real request.

**Refused with `409`, and nothing changed:**

- **The member is of type `3`, *Internal*** - the exchange itself: route servers, monitoring,
  its own equipment. Its addresses and ports would be free for the next order while still in
  use. If such a member really is to go, change its type first (`PATCH /member/{cust}`).
- **A connection of the member belongs to a core bundle** - the exchange's own backbone, which
  `DELETE /connection/{vi}` refuses as well. Remove the core bundle in the web interface first.
- **The member is the default member of the API key's own user**, and the offboarding would
  deactivate it - refused exactly as `PATCH /member/{cust}` refuses it: IXP Manager would refuse
  the key afterwards, and nothing could undo that through the API. A leave date of today or
  earlier does this. A later one passes the check, as it does for `PATCH`, with a warning that
  the key stops working on that day.

`404` for an unknown member, `403` for a key which is not a superuser's, `422` for a malformed
body or a member whose shortname is not `expect_shortname`.

#### What stays behind

The `warnings`, in the order they appear. Each is somebody's decision, so the offboarding reports
it and changes nothing:

| warning | why it matters |
| --- | --- |
| A **reseller fanout port** linked to one of the member's ports | Handled as `DELETE /connection/{vi}` handles it - by IXP Manager's own `deletePi()`, as the web does: the link goes, the fanout interface stays on the reseller's connection, and its switch port becomes a peering port. When a reseller is offboarded, its fanout ports are unlinked from the resold members' interfaces, which stay. Those rows of the other member are written under a lock (see *Concurrency*). |
| A **patch panel port** still allocated to the member - one warning per port, with its circuit reference (`PPP-00012`), state and switch port | An offboarding does not cease cross-connects. If the switch port it is patched to was one of the member's, that port is released, but this API neither offers nor accepts it for another member until the cross-connect is ceased (see *Switches, infrastructures and free ports*); the web UI does not check. IXP Manager refuses to delete the member until the port is ceased. |
| **Colocated equipment** recorded for the member; **console server connections** assigned to it | Things in the exchange's racks. Nothing removes the records. |
| The member's own **route server filters**, staged and production | Without a route server session they have no effect. IXP Manager removes them only when the member is deleted. |
| **Route server filters of other members naming this one as their peer** | They stay, without effect - and while they exist IXP Manager cannot delete this member: the foreign key has no cascade. |
| **Resold members** of a reseller which have not left | Offboarding the reseller does not offboard them. IXP Manager refuses to delete a reseller while they remain. |
| **Portal users with no active member besides this one** | See below. |
| **Portal users whose default member this is, but who belong to another active member** | See below. |
| The member is the **default member of the API key's own user**, and the leave date lies ahead | IXP Manager accepts the key until that day and refuses it from then on, unless the user has another default member by then. |

**What IXP Manager does with the member's users**, from the leave date on - today included:

- **A user with no active member besides this one cannot log in** - this was their only
  member, or their others have left or are suspended. `LoginController` finds no active member
  and logs them straight out again: "Your user account is not associated with any active
  members." A session already open ends at its next request (`Authenticate`), and their API keys
  are refused with `401` (`ApiAuthenticate`). The accounts are neither disabled nor deleted;
  `DELETE /user/{u}` removes one for good.
- **A user with another active member whose default member this was** has their session ended
  at its next request; at their next login IXP Manager makes an active member the default, with
  a notice. Until then their API keys are refused - `ApiAuthenticate` looks at the default member
  only.
- "Active" is judged when the offboarding runs: a member of theirs which leaves later counts as
  active.
- **For a Suspended member all of this holds already**, not only from the leave date on: it stays
  Suspended, and IXP Manager counts a suspended member as not active. Its users are locked out
  now, and the warnings about them say so ("already now, as the member is Suspended").
- Users for whom this was neither the only nor the default member notice nothing, except that
  they can no longer switch to it.

#### What it does not do

- **No switch or router is touched.** As everywhere in this API, the switch configuration, the
  route servers and reverse DNS follow when they next pull their configuration.
- **The MACs go without a notification each.** As `DELETE /connection/{vi}` does, the configured
  MACs are deleted in bulk: no `Layer2Address\Deleted` event per MAC, unlike
  `DELETE /vlan-interface/{vli}`. With webhooks enabled, each connection's `connection.deleted`
  carries its MACs as they were before.
- **A new connection is refused only from the day after the leave date.** From then on
  `POST /member/{cust}/connection` answers `409` unless `"ignore_member_state": true` is sent
  (see *Creating a connection*); for a member which stays *Suspended* it does so at once. On the
  leave date itself, and before a leave date in the future, it accepts one; the web wizard
  accepts one at any time.
- **No quarantine for what it releases.** The IP addresses and switch ports are free for the next
  order the moment the request commits, as after `DELETE /connection/{vi}` or a deletion in the
  web interface. `"auto"` takes the numerically lowest free address of the VLAN, so the next order
  there may well get an address just released - while other members may still have BGP sessions
  configured to it, and monitoring or reverse DNS may still name the old member. Likewise
  `GET /port/free` lists a released port at once - unless a cross-connect still allocated to the
  member is cabled to it (see the patch panel warning). A caller which wants a period before an
  address or a port is used again keeps it itself: it has both in `removed`, and can give an
  explicit address instead of `"auto"` meanwhile.
- **Users, cross-connects and filters stay** - see the warnings; contacts stay as well.

Each connection removed is logged as `DELETE /connection/{vi}` logs it, marked "(offboarding)",
followed by one line for the member naming what changed, how many connections went and the
`reason`. A request which changed nothing logs nothing.

## Contacts

```http
GET    /admin/api/v4/provisioning/contact-group
GET    /admin/api/v4/provisioning/member/{cust}/contact
POST   /admin/api/v4/provisioning/member/{cust}/contact
GET    /admin/api/v4/provisioning/contact/{contact}
PATCH  /admin/api/v4/provisioning/contact/{contact}
DELETE /admin/api/v4/provisioning/contact/{contact}
```

A member's contact persons — the NOC engineer, the person who receives the invoices — and their
roles. The equivalent of the web UI's contact form (`Contact\ContactController`).

```json
{
  "name": "Erika Mustermann",
  "position": "Head of Network Operations",
  "email": "erika@example.net",
  "phone": "+49 69 1234567",
  "mobile": "+49 170 1234567",
  "notes": "Prefers email.",
  "roles": [ 1, 2 ]
}
```

Only `name` is required. `POST /member/{cust}/contact` answers `201` with the contact:

```json
{
  "contact": {
    "id": 42, "custid": 97, "name": "Erika Mustermann",
    "position": "Head of Network Operations", "email": "erika@example.net",
    "phone": "+49 69 1234567", "mobile": "+49 170 1234567", "notes": "Prefers email.",
    "roles": [ { "id": 1, "name": "Billing", "type": "ROLE" },
               { "id": 2, "name": "Technical", "type": "ROLE" } ],
    "created_at": "2026-11-24T20:15:02+00:00", "updated_at": "2026-11-24T20:15:02+00:00"
  }
}
```

The member comes from the route; a `custid` in the body of a `POST` is ignored. `creator` and
`lastupdatedby` are set as the web sets them — the username and the id of the key's owner — and
are not part of the representation.

Two things the web UI does for custadmins do not happen here, because the key is a superuser's:
nothing keeps a contact to one member, and `notes` — which the web shows to superusers only,
never to the member's own users — is returned in full. A calling system with a member portal
has to apply both itself.

### Roles

`roles` is the complete list of the contact's contact groups, as ids from `GET /contact-group`.
The name follows the web form, which posts every group as `roles[]` — the ROLE type and any
other configured type alike — and each entry of a response carries its `type`.

Contact groups are optional. They are configured in `config/contact_group.php`, a file a stock
installation does not have (only `config/contact_group.php.dist`), and — as on the web contact
pages — they are on only when that file defines the `ROLE` type:

- `GET /contact-group` lists the groups of the configured types with `"enabled": true`, or
  answers `"enabled": false` and an empty list. `?type=ROLE` and `?active=1` (or `0`) filter.
- A contact can be given an active group of a configured type: what the web form offers.
  Anything else — an inactive group, a group of another type, any group while groups are off —
  is `422` under `roles`. The web controller drops an unknown id silently; a caller would
  believe the role had been set.

```json
{
  "enabled": true,
  "contact_groups": [
    { "id": 1, "name": "Billing", "description": "Contact role for billing matters",
      "type": "ROLE", "active": true, "limited_to": 0,
      "created_at": "2014-01-06T12:54:22+00:00", "updated_at": null }
  ]
}
```

**Group limits are checked before anything is written.** A group with `limited_to` n holds at
most n contacts per member; `0` means unlimited. A full group is `422` under `roles` and nothing
is saved. The web saves the contact first and finds the group full afterwards, which leaves a
contact without its roles behind an error message. The check runs inside the transaction that
writes the contact, under a row lock on the member, so two requests cannot both take the last
place.

### Changing a contact

`PATCH /contact/{contact}` takes any subset of the fields above, plus `custid`. A field that is
left out keeps its value; a field sent as `null` is cleared — except `name`, which the web rules
require. Each field sent is validated with the web edit form's rule for it; fields not sent are
neither validated nor written.

- **A stored value which is not sent is not validated.** Contacts may carry values from before
  the current rules — a phone number such as `069/1234567` from before `IsPhone`, `notes` longer
  than 255 characters, an empty `name`. They do not block a change of roles or of the address.
  Sent, such a value is refused like any other.
- **`roles` is only touched when it is sent.** The web edit form always posts the complete form
  and detaches every active group missing from `roles[]`; a PATCH of a phone number therefore
  must not, and does not, strip the contact of its roles. Sent, `roles` is the complete set, and
  `[]` or `null` removes every group the API can give.
- **Groups the API cannot give are never taken away** — inactive ones, or of a type that is not
  configured. They can be sent back as they are, so what `GET` returns can be PATCHed back
  unchanged. (The web keeps inactive groups too, but detaches active groups of an unconfigured
  type, which its form never shows.)
- **`custid` moves the contact to another member**, as the web edit form does for superusers.
  The contact takes its groups along and needs room in each limited one at the new member,
  otherwise the move is `422` under `custid`. The web checks only the groups an edit adds.
- `creator` is kept, and the editor goes to `lastupdatedby`. The web overwrites `creator` with
  the editor's username on every edit.
- A change of roles alone is a change of the contact: it moves `updated_at` and sets
  `lastupdatedby`. The web leaves the contact row alone then, so its `updated_at` does not show
  role changes. A PATCH that matches what is stored writes nothing.

The response is the contact as `GET /contact/{contact}` returns it, plus `changed`: the columns
which actually changed, in table order, and `roles` when the groups changed — empty when nothing
did.

### Listing and deleting

`GET /member/{cust}/contact` lists the member's contacts, ordered by name. `?role={id}`
restricts it to one contact group; an id which names no group is `422`. The web list ignores a
filter it does not recognise and shows every contact, which here would hand a caller asking for
its billing contacts all of them. The filter reads the stored group links, configured or not.

`DELETE /contact/{contact}` removes the contact's group links and the contact in one transaction
— `contact_to_group` references the contact without `ON DELETE CASCADE` — and answers
`{"deleted": true}`. A second delete is `404`.

### Pitfalls

- **`POST` is not idempotent.** A caller which times out and retries creates a second contact.
  List the member's contacts before retrying.
- **`position` is cut to 50 characters.** The web rule allows 255, but the column is
  `varchar(50)` and the database connection runs with strict mode off, so the excess is silently
  dropped rather than refused. In the same way `email` is validated without a length limit for a
  `varchar(255)` column, and `creator` keeps the first 32 characters of a username.
- **`409`** comes only from a race with a change made in the web UI at the same moment: the API
  serialises its own changes of one contact on a row lock, the web takes none. Nothing was
  written; read the contact again and retry.
- The web edit form still strips the groups it does not show. That is why the API gives a
  contact only groups the form can offer — anything else would vanish with the next edit made
  in the web UI.

## Notes

```http
GET    /admin/api/v4/provisioning/member/{cust}/note
POST   /admin/api/v4/provisioning/member/{cust}/note
GET    /admin/api/v4/provisioning/note/{cn}
PATCH  /admin/api/v4/provisioning/note/{cn}
DELETE /admin/api/v4/provisioning/note/{cn}
```

The notes staff keep on a member (`cust_notes`) — the notes tab of the web member overview, whose
dialog writes them through `Api\V4\Customer\Note\CustomerNotesController`. A note is `private`
when it is shown to superusers only; the others are shown to the member's own users as well. A
superuser's key reads and writes both, as a superuser does in the web UI.

```json
{
  "note": {
    "id": 9, "custid": 97, "title": "Cross-connect ordered",
    "note": "Patch panel **A**, port 4.\n\nLoA sent to the NOC.",
    "private": true,
    "created_at": "2026-11-24T14:08:00+00:00", "updated_at": "2026-11-24T14:08:00+00:00"
  }
}
```

This is the representation the webhooks send as `data` of `note.*`. `note` is Markdown, returned
as stored: nothing is rendered and nothing is escaped. The web UI renders it through Parsedown in
safe mode and escapes the title; a caller which displays notes has to do the same — a note may
contain HTML, and the title is plain text which may contain `<` and `&`.

`GET /member/{cust}/note` answers `{"notes": [...]}`, newest first as the web tab lists them
(`created_at`, then `id`, descending), and an empty list for a member without notes.
`?private=1` lists the private notes only, `?private=0` only those the member's users see. The
filter fails closed: an empty value (`?private=`), anything but `1` or `0`, and any other
parameter — a misspelt `?privat=0` — are `422`, never a list of every note.

### Writing notes

`POST /member/{cust}/note` creates a note and answers `201` with it, read back from the database:

```json
{ "title": "Cross-connect ordered", "note": "Patch panel **A**, port 4.\n\nLoA sent to the NOC." }
```

`title` (at most 255 characters) and `note` are required; `private` is `true` when left out, as
the web dialog's "public" box starts unchecked. `"private": false` shows the note to the member's
users at once. The field is named after the column, as the representation names it, so that what
`GET` returns can be sent back; the web form's `public` is an unknown field here, ignored like
`custid` or any other — a note sent with `"public": 1` stays private. The member comes from the
route.

`PATCH /note/{cn}` changes any of `title`, `note` and `private`. A field left out keeps its value
and is not validated; none can be cleared, so `null` is `422`. A note stays with its member. The
answer is the note plus `changed` — the columns which actually changed, in table order (`private`,
`title`, `note`), empty when the PATCH matched what was stored. Such a PATCH writes nothing, keeps
`updated_at` and notifies nobody. `DELETE /note/{cn}` answers `{"deleted": true, "warnings": []}`;
a second delete is `404`.

- **Emails, as from the web UI.** Creating, editing and deleting a note fire IXP Manager's own
  note events, whose listener mails the active superusers as the note settings of their profile
  ask — every note by default, the watched ones, or none — or only the address in
  `IXP_FE_CUSTOMER_NOTES_ONLYSENDTO`. As in the web UI, a change of `private` alone sends no
  email. The emails name the key's owner as the author; the entry IXP Manager writes into its
  `log` table names the owner as well. A system which writes many notes mails as many: set the
  preferences or the address before an import.
- **A failed email does not undo the change.** The events fire once the change has been
  committed, and the email is sent while the request runs. A mail server which is down keeps the
  answer waiting and then fails: the note is created, changed or deleted all the same, the failure
  is logged, and the answer says so in `warnings` (`[]` otherwise). Do not retry.
- **`POST` is not idempotent.** A caller which times out and retries creates a second note. List
  the member's notes before retrying.
- **Stored as sent.** The text is not checked or cleaned: what a caller sends is what the web UI
  and every other reader get, so a note may contain HTML. The web UI renders it safely; any other
  consumer must, too. Leading and trailing white space of title and text is trimmed, as for every
  field of every request, and a title or text of white space only is refused.
- **Emoji only where the database stores them.** The v5 schema creates `cust_notes` in `utf8`,
  and no migration converts it. Where the database reads that as the three-byte `utf8mb3` — MySQL
  does, and MariaDB with `UTF8_IS_UTF8MB3` in its `old_mode` — title and text cannot hold
  characters outside the Basic Multilingual Plane, emoji for one. Such a note is refused with
  `422` and `reason: unsupported_characters`, naming `title` or `note`: nothing is written and
  nobody is notified. (Unchecked, MySQL 8 would refuse the statement itself, a `500`; MariaDB
  would store `?` and answer `201`.) A table converted to `utf8mb4` stores them as sent,
  without a change of code — see *Text the database cannot store*. The answers of `POST` and
  `PATCH` are read back from the database all the same.
- **The key's owner keeps its unread notes.** Saving a note in the web UI marks the member's notes
  as read for whoever saved it. The API does not: the owner of the key has not seen them.
- **A deleted note is not gone.** The `log` table keeps the text of every version of a note —
  this API's changes and the web UI's alike — after the note itself has been deleted.
- **Notes outlive an offboarding.** `POST /member/{cust}/offboard` leaves them, readable and
  writable, with the member. Deleting the member in the web UI deletes its notes with it, and the
  webhooks report each note they send as `note.deleted`.
- **Webhooks** report every change as `note.created`, `note.updated` or `note.deleted`, private
  notes only when `IXP_WEBHOOKS_INCLUDE_PRIVATE_NOTES` is set — see
  [provisioning-webhooks.md](provisioning-webhooks.md). A change of `private` alone is reported
  there although it sends no email.

## Users

```http
GET    /admin/api/v4/provisioning/user
GET    /admin/api/v4/provisioning/user/{u}
PATCH  /admin/api/v4/provisioning/user/{u}
DELETE /admin/api/v4/provisioning/user/{u}
POST   /admin/api/v4/provisioning/user/{u}/welcome-email

GET    /admin/api/v4/provisioning/member/{cust}/user
POST   /admin/api/v4/provisioning/member/{cust}/user
GET    /admin/api/v4/provisioning/member/{cust}/user/{u}
POST   /admin/api/v4/provisioning/member/{cust}/user/{u}
PATCH  /admin/api/v4/provisioning/member/{cust}/user/{u}
DELETE /admin/api/v4/provisioning/member/{cust}/user/{u}
```

Portal users, and the links which give them access to members. A user has one privilege **per
member** — a link (`customer_to_users`) carries it — so the endpoints under `/user` treat the
person, and those under `/member/{cust}/user` one member's users.

### Creating a user

`POST /member/{cust}/user` creates a user for the member and sends the welcome email carrying the
link to set a password. The password is random and never returned. `send_welcome_email: false`
(default `true`) leaves the mail out - for a user who is to be invited later, say - as
`php artisan user:create` does without `--send-welcome-email`. The account is not lost without
it: the user sets a password with *Forgot password* on the login page, giving their username, or
is sent the welcome email later with `POST /user/{u}/welcome-email` and `{"resend": false}` (see
*Resending the welcome email*). The customer comes from the route, so a `custid` in the body is
ignored. The API takes `enabled` (boolean, default true); the web form's inverted `disabled`
field is not reproduced. `privs` 3 (superuser) is accepted only on an internal member, as in the
web, and only where the API manages superusers (see *Superusers*). `existing_email` (`allow`, the
default, or `refuse`) decides whether a user may be created for an address which has an account
already — see the next section.

The answer is `201` with the member's view of the user, as `GET /member/{cust}/user/{u}` returns
it, and `welcome_email`, what became of the welcome email:

```json
{ "user": { "id": 314, "username": "examplenet-noc", "...": "..." }, "welcome_email": "sent" }
```

- `sent` — handed to the mail server without an error. That is not a confirmation of delivery,
  and with `MAIL_MAILER=log` or `array` nobody receives it.
- `failed` — sending it failed: the mail server is down, say. The user exists all the same, and
  the failure is in the IXP Manager log. `POST /user/{u}/welcome-email` with `{"resend": false}`
  sends it once the mail server is back.
- `skipped` — `send_welcome_email` was `false`.
- `skipped_disabled` — the user was created disabled (`enabled: false`). Its link would lead to
  an account which cannot log in, and would usually have expired by the time the user is enabled
  (links are valid for `auth.passwords.users.expire` minutes, 12 hours by default), so it is not
  sent, whatever `send_welcome_email` says. The web sends the mail all the same.

To invite a user later: create the user with `enabled: false`; when the time has come, enable
it - `PATCH /user/{u}` with `{"enabled": true}` - and send the welcome email with
`POST /user/{u}/welcome-email` and `{"resend": false}`.

Like any field this endpoint does not know, a misspelt `send_welcome_email` is ignored, and the
mail goes out; `welcome_email` in the answer shows it.

The mail is sent once the user has been committed, so a mail which fails cannot turn the answer
into a `500` whose retry finds the username taken. A username which another request took while
this one was being processed is a `409`, and nothing is created (see *Concurrency*).

### Finding a user before creating one

IXP Manager does not require a unique email address, and by default `POST /member/{cust}/user`
does not look for an existing account. A person who already works for another member should get
a second member link, not a second user — two accounts mean two passwords and two 2FA setups, and
disabling one leaves the other. The recommended way, the one the web UI's create wizard takes in
its "check email" step:

1. Look the address up: `GET /user?email=…`.
2. Found: link that user to the member, `POST /member/{cust}/user/{u}` (see *Linking an existing
   user*) — or, in an onboarding order, `"user": {"id": 314, "privs": 2}` in place of the new
   user's details (see *Onboarding*).
3. Not found: create the user with `"existing_email": "refuse"`. The server then refuses with
   `409`, and creates nothing, should an account with that address exist after all — the lookup
   was skipped, or a retry follows a request whose answer was lost:

```json
{ "message": "A user with this email address exists already (id 314). Nothing was created. ...",
  "user_ids": [ 314 ] }
```

The address is matched as in the lookup, whatever its case. The check is not atomic: two requests
at the same moment can still each create a user. Without `existing_email`, or with `allow`, the
user is created whatever exists, as by the web form. An onboarding order takes the field as
`user.existing_email`; refused, nothing of the order is created, and the message says how the
order links the existing user instead.

The lookup:

```http
GET /user?email=noc@example.net
```

```json
{
  "users": [
    { "id": 314, "username": "examplenet-noc", "name": "Erika Mustermann",
      "email": "noc@example.net", "authorisedMobile": null, "enabled": true,
      "custid": 97, "peeringdb_id": null, "creator": "provisioning",
      "created_at": "2026-08-01T10:00:00+02:00", "updated_at": "2026-08-01T10:00:00+02:00",
      "links": [
        { "id": 1201, "custid": 97, "user_id": 314, "privs": 2,
          "created_by": { "type": "api", "user_id": 1 },
          "last_login_date": "2026-11-20T08:14:03+01:00", "last_login_from": "192.0.2.10",
          "last_login_via": "Login",
          "created_at": "2026-08-01T10:00:00+02:00", "updated_at": "2026-11-20T08:14:03+01:00" }
      ] }
  ],
  "count": 1,
  "truncated": false
}
```

The email match is exact and case-insensitive. Further filters, all optional and combined with
AND: `username` (exact), `q` (substring of username, name or email, at least two characters;
`%` and `_` are literal), `member` (linked to this member), `privs` (has a link with this
privilege — on `member` when that is given, so `?member=97&privs=2` means "custadmins of member
97"), `enabled` (`1` or `0`) and `limit` (default 100, max 1000; `truncated` says whether there was
more).

A filter which is present but empty is a `422`, not ignored. `?email=` must not answer a duplicate
check with a list of everybody.

### Two shapes of a user

A user has one privilege per member, not one overall, so the API shows a user in two ways:

- **The person** — `GET /user`, `GET /user/{u}`, `PATCH /user/{u}`: who they are, plus `links`,
  one per member they can act for, each with its `privs`, who made it (`created_by`) and the
  user's last login to that member (`last_login_date`, `last_login_from`, `last_login_via`).
- **A member's user** — everything under `/member/{cust}/user`, creation included: the same
  person fields, plus `privs` and `link` for *that* member only. Other members do not appear.

`custid` is the user's default member: the one they act for after logging in, and the link IXP
Manager reads their privilege from. `enabled` is the inverse of the `disabled` column; a legacy
`NULL` there counts as enabled, as it does at login.

Neither shape contains the password hash, a remember-me token or anything about 2FA, and both are
explicit field lists, so a column added to the schema does not appear on its own.

### Changing a user

`PATCH /user/{u}` takes any subset of the web edit form's fields: `name`, `username`, `email`,
`authorisedMobile` and `enabled`. As with members, a field left out keeps its value and a field
sent as `null` is cleared — or refused, where the web form requires it (`name`, `username`,
`email`). The response is the user plus `changed`, the fields which actually changed, under the
API's names (`enabled`, not `disabled`). A PATCH which matches what is stored writes nothing, not
even `lastupdatedby`.

```json
{ "enabled": false }
```

Each field sent is validated with the web edit form's rule for it, plus `enabled` — the same delta
as creation. Things worth knowing:

- **Disabling ends the user's remember-me sessions**, as the web edit does. Their API keys and app
  passwords stay; IXP Manager refuses the keys of a disabled user, and enabling the user again
  restores them.
- **Only the fields sent are validated and written.** Stored values may predate the current
  rules: many legacy users have no `name`, which the web form requires, an `authorisedMobile`
  such as `069/1234567` was valid before `IsPhone`, a username with upper case or an `@` before
  the username rule. None of them blocks a change to another field — disabling such a user works.
  The web edit form, which posts every field, refuses such changes until the value is corrected.
  A value which is sent is validated in full.
- **A sent `email` is stored lowercased**, as on creation. The web edit stores it as typed; an
  address which is not sent is not rewritten.
- **`authorisedMobile` follows the phone number rule**, as on creation: the inherited
  `IXP\Rules\IsPhone`, 7 to 25 characters of digits, spaces and `+ - ( ) .`.
- Fields outside the form (`custid`, `creator`, `password`, the web's `disabled`, `privs`, ...)
  are ignored. A privilege lives on a link: `PATCH /member/{cust}/user/{u}`.

### Deleting a user

`DELETE /user/{u}` removes the person everywhere, in one transaction: their member links and the
login history of each, API keys, app passwords (their login records cascade), remember-me tokens
and 2FA enrolment. Log rows the user wrote would block the delete (`log.user_id` has a foreign key
without `ON DELETE`), so they are copied into the application log and removed, exactly as the web
does it. Unlike the web, nothing is deleted by the wrong column: the web's own attempt at the app
password login records can hit somebody else's.

To end one member's access only, remove the link instead.

**A user of several members is only deleted with `?all_members=1`.** The two requests are easily
confused, and a delete cannot be undone. Without the confirmation, a user with links to more than
one member is a `409` which names those members, and nothing is deleted:

```json
{ "message": "This user has access to 2 customers (ids 97, 98), and deleting the user ends it for all of them. ...",
  "member_ids": [ 97, 98 ] }
```

The links are counted in the deleting transaction, under a lock on the user and their links: a
link made in the meantime, in the web UI say, is either counted or waits for the delete. A user of
one member is deleted without it. `all_members` is a query string boolean: `1` or `0`.

Deleting the same user twice gives `200`, then `404` - also when the two requests arrive at the
same moment: the second waits for the first one's lock on the user and then finds the user gone.

### Resending the welcome email

`POST /user/{u}/welcome-email` sends the welcome email again — the mail user creation sends, in
its "resent" wording, carrying a fresh link to set a password. Welcome links expire after
`auth.passwords.users.expire` minutes (12 hours by default, as the mail says), which makes this
the everyday remedy for "I never set my password". Building the mail issues a new token, so the
link of any earlier welcome email stops working.

```json
{ "sent": true, "email": "noc@example.net", "remaining": 4 }
```

The body is optional. With `{"resend": false}` the mail has the wording of user creation rather
than that of a reminder — for a user whose first welcome email this is: created with
`send_welcome_email: false`, created disabled and enabled since, or whose welcome email `failed`.
`resend` is a boolean (default `true`); anything else is a `422`, and nothing is sent.

Every call mails a third party, so it is limited to **5 sends per user per hour**. The sixth is a
`429` with `Retry-After`; `remaining` counts down to it. Only mails which actually went out
count. A disabled user (whose link would lead to an account that cannot log in), a user without
an address or with one the mailer would refuse, and — unless the API manages superusers — a
superuser get `409`, before a new token is issued. An address the mailer refuses is not an RFC
5322 address, stored by an older version or written to the database directly; no retry sends the
mail until it is corrected with `PATCH /user/{u}`. A mail which cannot be sent — the mail server
refuses it, say, or the mailer is misconfigured — is a `503`: nothing was sent, but the earlier
link may be gone all the same, so retry once the cause, which the IXP Manager log names, is
fixed.

### A member's users

`GET /member/{cust}/user` lists the member's users, ordered by username, each with its privilege
on and link to this member — the list a calling system reconciles against.
`GET /member/{cust}/user/{u}` reads one; it is `404` when the user exists but is not linked to the
member.

### Linking an existing user

`POST /member/{cust}/user/{u}` gives a user who already exists access to another member:

```json
{ "privs": 1 }
```

The answer is `201` with the member's view of the user. The user is told by email that they can
now act for the member — the web sends the same mail — and the link records the key owner as its
creator (`created_by: {type: api, user_id}`). The user's default member stays what it was.
`send_welcome_email: false` (default `true`) leaves the mail out. `welcome_email` says what became
of it - `sent`, `failed` or `skipped` - as when a user is created. A mail which fails - the mail
server is down, a legacy user has no address - leaves the link in place. No endpoint sends this
mail again: `POST /user/{u}/welcome-email` sends the welcome email, with a link to set a password,
which is a different mail. An onboarding order links a user to the member it creates by the same
rules (see *Onboarding*).

Validated with the web request's rules, with one narrowing: `privs` must be 1 to 3. The web accepts
0 (PUBLIC) here, which creates a link that grants nothing. `3` (superuser) is only accepted on an
internal member (`type: 3`), as everywhere, and only where the API manages superusers; a user who
already is one is not linked either (`409`, see *Superusers*). A link which already exists is a
`409` — use PATCH to change its privilege.

### Changing the privilege

`PATCH /member/{cust}/user/{u}` with `{"privs": 2}`. The response carries `changed`: `["privs"]`,
or `[]` when the privilege was already that. A body without `privs` keeps it. `404` when the user
is not linked to the member.

The web changes privileges through an AJAX endpoint which answers HTTP 200 with `success: false`
when it refuses; the API reproduces its checks and answers `422` instead. Unless the API manages
superusers, a sent `"privs": 3` is a `422` as well, and any change to the links of a user who
holds superuser privileges is a `409` (see *Superusers*).

### Removing a link

`DELETE /member/{cust}/user/{u}` removes the link and its login history. If the member was the
user's default, the default moves to the member of the user's oldest remaining link whose member
is active and has not left — and only when there is none, to that of the oldest remaining link.
IXP Manager refuses every API key of a user whose default member is inactive or has left, and
only a web login would move the default on; the web takes whichever link comes first.

**A user's last link is not removed.** A user without a member cannot log in, has no privilege
and serves no purpose; the web UI never offers this, and crashes when it is done anyway — after
deleting the link, leaving the user pointing at a member they no longer belong to. The API
answers `409`, naming the member, and the alternative: to remove the person — login, API keys and
app passwords included — `DELETE /user/{u}`. Through this API a user therefore always has at
least one member.

The links are counted under a lock on the user and then their links, the order in which
`DELETE /user/{u}` takes them: two removals cannot each take one of the last two links, and a
concurrent delete of the user is waited for. What the request finds once it holds the locks
decides — a user deleted or a link removed in the meantime is a `404`, a user who holds
superuser privileges by then is a `409` (see *Superusers*), and the default moves if the member
is the user's default by then.

### Superusers

A superuser can do everything in IXP Manager — settings, API keys, every member and user — and
the account does not go away when an API key is revoked. So by default this API leaves superusers
to the web UI. Only where the operator sets

```dotenv
IXP_API_PROVISIONING_MANAGE_SUPERUSERS=true
```

(`ixp_api.provisioning.manage_superusers`) does it handle them like any other user. Until then:

- **Privilege 3 is not granted.** `POST /member/{cust}/user`, `POST` and
  `PATCH /member/{cust}/user/{u}` and the `user` section of `POST /onboarding` refuse
  `"privs": 3` with `422` on `privs` (`user.privs`) — on an internal member too, where the web
  rule would allow it.
- **A user who holds privilege 3 on any member is left alone.** `PATCH` and `DELETE /user/{u}`,
  `POST /user/{u}/welcome-email`, and `POST`, `PATCH` and `DELETE /member/{cust}/user/{u}` answer
  `409`, whichever member the request names, as does `POST /onboarding` whose `user` section links
  such a user (`"reason": "superuser"`, and nothing is created). Reading and finding such a user
  (`GET /user?privs=3`) work as for any other user.

Without this, whoever holds the key — the calling system, or anybody who got hold of the key —
could create an administrator account of their own, or take one over by changing its address
and sending it the welcome email, and keep that access after the key is revoked. Any member
counts, not only the default one IXP Manager reads the privilege from: the default member changes
at login, and at the user's choice.

The checks of `privs` run after the web's own rules, so a superuser asked for on a member which is
not internal is refused once, with the web's message.

### The key owner is protected

The key's owner is a superuser, so while the API does not manage superusers every change to it is
refused anyway (see *Superusers*). Where it does, these endpoints still refuse with `409` anything
which would lock the API out:

- disabling the owner (every key of a disabled user is refused with `401`);
- changing the owner's username (every change made through this API is logged, and recorded in
  `user.creator`, under it);
- deleting the owner (the key would go with it);
- lowering or removing the owner's link to its default member (IXP Manager reads the owner's
  privilege from it; anything below superuser is a `403` on every further request);
- the owner demoting itself on another member while it is the last active user with that
  privilege there — the guard the web applies to everybody's own account.

Everything else about the owner may change. A second superuser's key, or the web UI, can do the
rest. The owner's own member is protected in the same way — see *Changing a member*.

### Password hashes in older change log rows

IXP Manager's change log, the `log` table, records a user's and an app password's attributes on
every change. It records the password hash and an app password's salt as `(hidden)`; rows
written by an older IXP Manager hold them as they were. Deleting a user — here or in the web UI —
copies the log rows that user wrote into the application log as they are (see *Deleting a user*).
The scheduled `utils:expunge-logs` deletes change log rows once they are six months old - every
night at 03:04, those written before midnight of the day six months back - so where the scheduler
runs, the last of these rows is gone six months and a day after the upgrade; until then, and
where the scheduler does not run, they stay. To find them:

```sql
SELECT id, model, model_id, action, created_at
  FROM log
 WHERE model IN ( 'User', 'AppPassword' )
   AND (    JSON_UNQUOTE( JSON_EXTRACT( models, '$.new.password' ) )     <> '(hidden)'
         OR JSON_UNQUOTE( JSON_EXTRACT( models, '$.old.password' ) )     <> '(hidden)'
         OR JSON_UNQUOTE( JSON_EXTRACT( models, '$.changed.password' ) ) <> '(hidden)'
         OR JSON_UNQUOTE( JSON_EXTRACT( models, '$.new.salt' ) )         <> '(hidden)'
         OR JSON_UNQUOTE( JSON_EXTRACT( models, '$.old.salt' ) )         <> '(hidden)'
         OR JSON_UNQUOTE( JSON_EXTRACT( models, '$.changed.salt' ) )     <> '(hidden)' );
```

and to replace the values as the change log records them, keeping everything else:

```sql
UPDATE log
   SET models = JSON_REPLACE( models,
         '$.new.password', '(hidden)', '$.old.password', '(hidden)', '$.changed.password', '(hidden)',
         '$.new.salt',     '(hidden)', '$.old.salt',     '(hidden)', '$.changed.salt',     '(hidden)' )
 WHERE model IN ( 'User', 'AppPassword' )
   AND JSON_CONTAINS_PATH( models, 'one', '$.new.password', '$.old.password', '$.changed.password' );
```

Back up the table first, and run the cleanup before deleting users. Backups, and application logs
written by an earlier deletion, keep the hashes; they are outside the database's reach.

## Connections

```http
POST   /admin/api/v4/provisioning/member/{cust}/connection
GET    /admin/api/v4/provisioning/member/{cust}/connection
GET    /admin/api/v4/provisioning/connection
GET    /admin/api/v4/provisioning/connection/{vi}
PATCH  /admin/api/v4/provisioning/connection/{vi}
DELETE /admin/api/v4/provisioning/connection/{vi}
POST   /admin/api/v4/provisioning/connection/{vi}/physical-interface
GET    /admin/api/v4/provisioning/physical-interface/{pi}
PATCH  /admin/api/v4/provisioning/physical-interface/{pi}
POST   /admin/api/v4/provisioning/physical-interface/{pi}/move
DELETE /admin/api/v4/provisioning/physical-interface/{pi}
```

A connection is a member's virtual interface: its physical interfaces on switch ports, and its
VLAN interfaces with their addresses. `{vi}` is the connection's virtual interface id - the `id`
every connection representation carries - and `{pi}` a physical interface id from its
`physical_interfaces`. The VLAN interfaces have endpoints of their own, described under
*VLAN interfaces and MAC addresses*.

**Every write answers `warnings`** - what it did or found which does not stop it, and which
the caller should know; always present, empty when there is nothing to say:

- IRRDB filtering on a route server client whose member has no IRRDB source - the route
  servers will block every prefix of the member;
- the channel group and bundle name the LAG bookkeeping assigned, and a LAG left without a
  bundle name, which the switch configuration would name `''`;
- what a removal did to a reseller fanout link - another member's port.

The first two are the web UI's own messages, which it keeps for the next page view - which an
API caller never has.

### Creating a connection

`POST /member/{cust}/connection` creates the virtual interface, the physical interface on a
switch port, the VLAN interface and its addresses — the equivalent of the web UI's "add a port"
wizard.

```json
{
  "vlanid": 1,
  "switch": 7,
  "switchportid": 412,
  "speed": 10000,
  "rate_limit": 1000,
  "ipv4enabled": true,
  "ipv4address": "auto",
  "ipv4hostname": "example.peering.example.net",
  "ipv6enabled": true,
  "ipv6address": "auto",
  "ipv6hostname": "example.peering.example.net",
  "rsclient": true,
  "irrdbfilter": true
}
```

**`"auto"` allocates the next free address** in the VLAN. The web wizard requires an explicit
address because an operator picks one from a list rendered in the browser; an unattended caller
has no list.

`"auto"` takes the numerically lowest free address of the VLAN's pool which it may hand out. It
never hands out a row which does not hold a readable address of the family, nor the network's
own addresses, which the web UI adds to a pool along with the rest of a network: the network and
the broadcast address of an IPv4 network of /30 or shorter, and the subnet-router anycast address
(the first address) of an IPv6 network of /126 or shorter. A /31, a /32, a /127 and a /128 have
none. The networks are the VLAN's network information (`network_info` in `GET /vlan/{vlan}`),
every row of the family; keep it right - without it nothing is excluded on this account. Nor
does `"auto"` hand out an address the pool holds more than once, in different notations: the web
adds a row for the notation an operator types, assigns that one, and the other looks free. When
the pool has free addresses but none which `"auto"` may take, the `422` says so.

**Setting addresses aside.** `IXP_API_PROVISIONING_AUTO_IP_EXCLUDE` lists addresses and networks
which `"auto"` never hands out, in any VLAN: the addresses of route servers, collectors,
monitoring or infrastructure to come which no VLAN interface holds - `"auto"`, taking the lowest
free address, would hand them out first. Comma-separated, IPv4 and IPv6 mixed, each entry an
address or a network starting at its first address; each applies to the pools of its family.
`192.0.2.0/28,192.0.2.16/30` sets aside everything below 192.0.2.20. An explicit address is not
restricted by it. An entry which is neither - `192.0.2.5/24`, a range, a typo - is not skipped:
`"auto"` is then unavailable in every VLAN, a `503` with `reason: auto_ip_exclude_invalid` and
nothing written, and the entry is logged as an error until it is corrected. Explicit addresses
still work.

An explicit address must already exist in the VLAN's pool. This is stricter than the web path,
which creates the address record on demand — for an unattended caller that turns a typo into a
stray address that nothing will ever clean up. It is compared with the pool numerically, so an
IPv6 address is found in whatever notation the pool stores it, and assigned as stored. Where the
pool holds one address in several notations - the web adds a row for the notation an operator
types - the address is taken when any of them is assigned.

`status` defaults to *connected* and `duplex` to *full*; both can be set explicitly.

With `lag_framing`, the connection gets a channel group no other connection on its switch uses,
and the switch vendor's bundle name if it has no `name` - the LAG bookkeeping of
`PATCH /connection/{vi}`, which the web wizard does not apply. When the configured range
(`IXP_FE_CHANNELGROUP_START` / `IXP_FE_CHANNELGROUP_END`) has no channel group left on the
switch, that is a `409` and nothing is created.

A member which is an associate, has left (`dateleave` before today) or is suspended gets no
connection: `409`, unless `"ignore_member_state": true` is sent - for the connection of an
onboarding too. Its port would be configured on the switch, while the route server
configuration leaves such a member out; nobody would be told. The web offers associates no
connection at all. A member whose joining date lies ahead is not refused. Today is the
database's, `CURRENT_DATE()` in the time zone of the MySQL session, as the route server
configuration counts it - not necessarily the day in `app.timezone`.

The switch port is checked before anything is written: it must exist, belong to `switch` and be
one `GET /port/free` offers - no physical interface, the port and its switch active, an orderable
type, no cross-connect in the way - or one cabled to a patch panel port allocated to this member,
and its switch must belong to the VLAN's infrastructure, otherwise `422`. An
infrastructure is one switching fabric with its own VLANs, and the peering LANs of two of them
often share a tag: ids mixed up by a caller would give a connection which the switch puts into
its own VLAN of that tag, with an address and route server sessions of the other fabric. The web
does not check this; an operator picks both from lists. The response is `201` with the connection
and `warnings`. IRRDB filtering is on unless `irrdbfilter: false` is sent - the column default -
so a route server client of a member without an IRRDB source is warned about.

### Reading connections

`GET /member/{cust}/connection` lists the member's connections in the shape `POST` returns.

`GET /connection/{vi}` returns a connection with everything `PATCH /connection/{vi}` can change:

```json
{
  "connection": {
    "id": 501, "custid": 97, "name": "ae", "description": "Example Networks primary",
    "mtu": null, "trunk": false, "lag_framing": true, "fastlacp": true, "channelgroup": 4,
    "physical_interfaces": [
      { "id": 733, "status": 1, "speed": 10000, "duplex": "full", "rate_limit": null,
        "autoneg": true, "switchport": 412, "switchport_name": "xe-0/0/9", "switch": 7,
        "switch_name": "swi1-fra", "connection": 501, "switchport_type": 1, "notes": null }
    ],
    "vlan_interfaces": [ { "...": "as in the member-scoped list" } ]
  }
}
```

It is a superset of what `POST` and `GET /member/{cust}/connection` return: every field those
carry is here with the same value, plus `description`, `mtu` and `fastlacp` on the connection
and `connection`, `switchport_type` and `notes` on each physical interface. The member-scoped
endpoints keep their shape, so the fuller one is only returned by the connection and physical
interface endpoints. The VLAN interfaces are the same in both shapes; `GET /vlan-interface/{vli}`
reports every field of one.

`switchport_type` is the switch port's type (`1` peering, `3` core, `6` fanout, `7` reseller,
...). It explains the refusals below: interfaces on core and fanout ports are not changed here.

`GET /connection` lists connections across members, a page at a time, in id order:

```http
GET /connection?member=97
GET /connection?switch=7&status=4&limit=50&offset=0
```

```json
{ "connections": [ { "...": "as GET /connection/{vi}" } ],
  "count": 1, "total": 1, "limit": 50, "offset": 0 }
```

All filters are optional and combine: `member` (customer id), `switch` (connections with a port
on that switch), `vlan` (with a VLAN interface in it), `status` (with a physical interface in
that status - `4` lists everything awaiting a cross-connect). `limit` defaults to 100, at most
1000. A filter naming something which does not exist is a `422`, as on `port/free`, rather than
an empty page which looks like an answer. Core bundle connections are listed too; their ports
have `switchport_type` 3.

### Changing a connection

`PATCH /connection/{vi}` takes any subset of `name`, `description`, `mtu`, `trunk`,
`channelgroup`, `lag_framing` and `fastlacp`. A field that is left out keeps its value; a field
sent as `null` is cleared. Only the fields sent are written, and the response is the connection
plus `changed`, the attributes which actually changed, and `warnings`:

```json
{ "lag_framing": true }
```

```json
{ "connection": { "...": "as GET /connection/{vi}", "lag_framing": true, "channelgroup": 4 },
  "changed": [ "name", "channelgroup", "lag_framing" ],
  "warnings": [ "Channel group: 4 automatically assigned for LAG." ] }
```

The change is validated as the web edit form of a virtual interface validates it, and then the
rules that form's controller applies inline are applied in the same order:

- **LAG bookkeeping is the web's.** Switching LAG framing on assigns a channel group no other
  connection on the switch uses, and the switch vendor's bundle name if the connection has no
  name - which is why `changed` can list fields the request did not mention. No channel group
  left in the configured range is a `409`, not the web's `500`.
- **A channel group must be unique on the switch.** One another connection on the same switch
  uses is a `409`, and nothing is written.
- **A LAG with several ports keeps its channel group** - removing it is a `409`, as the web
  refuses it.
- **Surrounding double quotes are stripped from `name`.** The web form wraps a name with
  trailing whitespace in them so that it survives the trimming every request goes through, and
  this API trims the same way: `"\"ae0 \""` stores `ae0 `.
- A connection without a physical interface keeps no name, channel group or LAG settings - the
  web resets them, and so does this.

Stricter than the web, each a `409`:

- **LAG framing cannot be switched off while the connection has more than one port.** The switch
  configuration export renders only the first port of a connection without it; IXP Manager's own
  diagnostics flag that state as an error.
- **A connection of a core bundle is not changed here.** Both ends must match, and the core
  bundle's edit changes them together.

`custid` is ignored: moving a connection to another member changes who is billed for a port and
is not something a settings change should do by accident. Other fields are ignored as well.

### Adding a physical interface

`POST /connection/{vi}/physical-interface` adds a port to an existing connection - in practice a
further member of a LAG:

```json
{ "switch": 7, "switchportid": 413, "speed": 10000 }
```

`status` defaults to *connected* and `duplex` to *full*, as for `POST /member/{cust}/connection`;
`rate_limit`, `autoneg` and `notes` may be given. The answer is `201` with the new
`physical_interface` and `warnings`.

- **The port passes the gate every member port passes**: it exists, belongs to `switch` and is
  one `GET /port/free` offers - or one cabled to a patch panel port allocated to the connection's
  member - on the infrastructure of the connection's VLANs - otherwise `422`, or `409` if a
  request this one waited for gave the connection - one without a VLAN interface until then - a
  VLAN of another infrastructure. The web checks none of this.
- **A LAG stays on one switch.** A port on another switch than the connection's other ports is a
  `422`; the web only warns. IXP Manager assumes no multi-chassis LAGs, and the switch
  configuration export would name ports a switch does not have.
- **A second port needs LAG framing** - `409` otherwise, because the switch configuration of a
  connection without LAG framing carries only its first port and the new one would never be
  configured. Switch it on with `PATCH /connection/{vi}` first; that reconfigures the live port
  too, which is why it is not done implicitly.
- A connection of a core bundle is refused with `409`.

The LAG settings are worked out after the new port exists. The web does it before, which clears
them on a connection without a port and picks a missing channel group from the old set of ports.
The port's type becomes peering, or reseller if the connection's first port is a reseller port.

Reseller fanout links (`fanout`, `switch-fanout`, `switch-port-fanout`) are not supported and are
ignored; they are managed in the web UI.

### Changing a physical interface

`PATCH /physical-interface/{pi}` takes any subset of `status`, `speed`, `duplex`, `rate_limit`,
`autoneg` and `notes`, with the same semantics as `PATCH /connection/{vi}`. A `rate_limit` of `0`
is stored as none, as on the web. A physical interface has no `description` - its free text is
`notes`; the connection carries the description.

```json
{ "status": 2 }
```

Where the interface is - its switch, port and connection - is not changed by a PATCH, whatever
the body says; that is `/move`.

- **A reseller fanout link survives.** The web edit calls `processFanoutPhysicalInterface()` on
  every save, which deletes the related fanout interface - with the reseller's fanout connection,
  its VLAN interfaces and its MAC addresses, if that was its only port - whenever the request
  carries no `fanout` field. This API never calls it. The fanout port does follow a new speed,
  status or duplex, as on the web.
- Interfaces on fanout ports (changed through their peering interface) and in core links (changed
  through the core bundle) are refused with `409`, as the web refuses or special-cases them.

Setting `status` to *disabled* or *not connected* takes a port out of the generated
configuration at the next pull; nothing records what it was before.

### Moving a physical interface

```json
POST /physical-interface/733/move
{ "switch": 7, "switchportid": 414, "speed": 100000 }
```

`switch` and `switchportid` are required. Any field `PATCH` takes may be changed in the same
step - moving to a port of another speed is the usual reason to move at all, and doing both at
once means no configuration is ever generated for a 10G setting on a 100G port. `changed` lists
`switchportid` and whatever else changed; `warnings` is there as for every write
(`PATCH /physical-interface/{pi}` answers it too, always empty).

On the web a move is a side effect of the edit form, which checks nothing about the target: a
taken port ends in a `500`. Here the target passes the same gate as a new port (`422`) - a port
on another infrastructure than the connection's VLANs included, a port cabled to a patch panel
port allocated to the connection's member accepted - a LAG member stays on its LAG's switch
(`422`), and the connection's channel group is validated again on the new switch, which may
already use it - `409`, and nothing moves. The infrastructure and the LAG's switch are checked
again under the connection's lock, as for a new port (`409`). Asking for the port the interface
is already on moves nothing. The new port becomes a peering port, or a reseller port if the old
one was; the old one keeps its type, as on the web, and is free for the next order. Interfaces
on fanout ports and in core links are refused with `409`.

### Removing a physical interface

`DELETE /physical-interface/{pi}` removes one port of a connection and answers
`{"deleted": true, "warnings": []}`. **Never the last one**: a connection without a physical
interface keeps its addresses but appears in no switch configuration. The web allows it and
leaves exactly that behind; here it is a `409`, and `DELETE /connection/{vi}` removes the whole
connection.

The removal is the inherited `deletePi()`, fanout-aware and without the web's `related` option, as
for `DELETE /connection/{vi}`: a reseller's fanout interface is unlinked and its port returned to
peering, not deleted - and `warnings` says so. Those rows of the reseller are locked and read
under the lock before they are written, as `DELETE /connection/{vi}` takes them (see
*Concurrency*). `deletePi()` works out the LAG settings but never saves them; this API saves them.
A single remaining port stays a single-member LAG. An interface in a core link is refused with
`409`, as on the web. Removing the same interface twice gives `200`, then `404`.

### Removing a connection

`DELETE /connection/{vi}` removes the virtual interface with its physical interfaces, VLAN
interfaces and MAC addresses, in one transaction; its addresses return to the VLAN's pool, and the
answer is `{"deleted": true, "warnings": []}`. A reseller fanout link of one of its ports is
removed as `DELETE /physical-interface/{pi}` removes it, and `warnings` names it. It refuses with
`409` if the virtual interface belongs to a core bundle. Removing the same connection twice gives
`200`, then `404`. The configured MACs go in bulk, without the `Layer2Address\Deleted` event that
`DELETE /vlan-interface/{vli}` raises for each of them; with webhooks enabled, the
`connection.deleted` carries them, with the VLAN interfaces and ports, as they were before.

## VLAN interfaces and MAC addresses

```http
POST   /admin/api/v4/provisioning/connection/{vi}/vlan-interface
GET    /admin/api/v4/provisioning/vlan-interface/{vli}
PATCH  /admin/api/v4/provisioning/vlan-interface/{vli}
DELETE /admin/api/v4/provisioning/vlan-interface/{vli}

GET    /admin/api/v4/provisioning/vlan-interface/{vli}/mac
POST   /admin/api/v4/provisioning/vlan-interface/{vli}/mac
GET    /admin/api/v4/provisioning/mac?mac=&member=&vlan=
DELETE /admin/api/v4/provisioning/mac/{l2a}
```

A VLAN interface is a connection's presence in one VLAN: its addresses and hostnames, the
route server, collector and AS112 sessions it takes part in, the prefix limits and MD5 secrets
of those sessions, and the MACs configured for it. These endpoints let a member join, change or
leave one VLAN while its port stays — moving from a quarantine VLAN to the peering LAN, taking
a second VLAN, renumbering, rotating an MD5 secret.

### Adding a VLAN to a connection

`{vi}` is the connection's `virtualinterface.id`, as `POST /member/{cust}/connection` returns
it. The body takes the VLAN interface fields of that endpoint:

```json
{
  "vlanid": 2,
  "ipv4enabled": true,
  "ipv4address": "auto",
  "ipv4hostname": "example.lan2.example.net",
  "ipv6enabled": true,
  "ipv6address": "auto",
  "ipv6hostname": "example.lan2.example.net",
  "ipv4bgpmd5secret": "s3cret-handed-to-the-member",
  "rsclient": true,
  "irrdbfilter": true
}
```

Addresses work exactly as for a new connection: `"auto"` takes the numerically next free
address of the VLAN's pool, an explicit address must already be in the pool and free, and an
enabled family must have an address — `"auto"` relaxes the type of the rule, never the
requirement. With `ixp_fe.vlaninterfaces.hostname_required` (the default) an enabled family needs
a hostname too, as in the web form.

Fields which are left out take what `POST /member/{cust}/connection` gives them: the column
defaults — IRRDB filtering on, the other flags off — and `busyhost` false.

**Max prefixes are not copied from the member.** The web form pre-fills `ipv4maxbgpprefix` /
`ipv6maxbgpprefix` with the member's `maxprefixes` / `maxprefixesv6`, which stores a copy on the
interface — frozen: a later change to the member's limits no longer reaches this interface's
route server sessions. Left out, they stay null, and the router configuration falls back to the
member's limits each time it is generated (then to `ixp.default_maxprefixes`). That is also what
`POST /member/{cust}/connection` does. A caller who wants the frozen copy sends the numbers.

**One VLAN interface per VLAN and connection.** Stricter than the web, which does not check:
nothing in the schema stops a second interface of the same connection in the same VLAN, which
then gets addresses of its own and appears twice in the port's switch configuration. The likely
way there for an unattended caller is a create retried after a timeout, so the `422` names the
interface that exists (`errors.vlanid`): a caller can carry on with it rather than guess.

**The VLAN must belong to the infrastructure of the connection's ports**, as for a new
connection or a port added to one: a port of one fabric cannot carry a VLAN of another. `422`
otherwise, naming the port, or `409` if a request this one waited for gave the connection - one
without a port until then - a port of another infrastructure. The web does not check it.

A connection which belongs to a core bundle is refused with `409` — that is the exchange's
backbone, not a member's port. `DELETE /connection/{vi}` refuses it likewise.

The response is `201` with the interface, as `GET` returns it, and `warnings`:

```json
{
  "vlan_interface": { "id": 812, "connection": 501, "custid": 97, "vlan": 2, "...": "..." },
  "warnings": [
    "You have enabled IRRDB filtering for this VLAN interface's route server sessions. However, the customer does not have an IRRDB source set. ...",
    "802.1q framing is not set on connection 501 but it has more than one VLAN interface. Without it the port can carry one VLAN only."
  ]
}
```

Warnings do not stop the request. They are the web UI's own: the IRRDB one is raised by the
same helper the web uses, which keeps it in the session for a page view an API caller never has;
the 802.1q one is shown on the web's connection page. `warnings` is always present, empty when
there is nothing to say.

### Reading a VLAN interface

`GET /vlan-interface/{vli}` returns every field the web edit form can change, under the names
that form — and `PATCH` — use, plus `connection`, `custid`, `mac_addresses` (the configured MACs,
as `GET /vlan-interface/{vli}/mac` lists them), `created_at` and `updated_at`.

**MD5 secrets are write-only.** `ipv4bgpmd5secret_set` / `ipv6bgpmd5secret_set` say whether one
is configured; the secret itself is never returned, by any endpoint. A secret is 1 to 80
printable ASCII characters other than space, `"` and `\` - see *Validation*. It is the member's
credential for its route server sessions — once handed over at provisioning it has no business
in every read of the interface, nor in the logs of whatever reads it. Lost, it is replaced.

The representation is a strict superset of the VLAN interfaces `GET /member/{cust}/connection`
embeds: every field there is here, with the same name and type. That includes the
`maxbgpprefix` object `{ "ipv4": …, "ipv6": … }`; `ipv4maxbgpprefix` / `ipv6maxbgpprefix` carry
the same numbers under the names `PATCH` takes. The fields the embedded shape leaves out —
`mcastenabled`, `rsmorespecifics`, `busyhost`, the `canping` and `monitorrcbgp` flags, and whether
an MD5 secret is set — are all here.

### Changing a VLAN interface

`PATCH /vlan-interface/{vli}` takes any subset of the edit form's fields: `vlanid`,
`irrdbfilter`, `mcastenabled`, `rsclient`, `rsmorespecifics`, `as112client`, `busyhost`, and per
family `…enabled`, `…address`, `…hostname`, `…bgpmd5secret`, `…canping`, `…monitorrcbgp`,
`…maxbgpprefix`. A field left out keeps its value; a field sent as `null` is cleared (the flags
are true or false — null is refused). Rotating a secret is just:

```json
{ "ipv4bgpmd5secret": "n3w-s3cret", "ipv6bgpmd5secret": "n3w-s3cret" }
```

The response is the interface, `changed` — the fields which actually changed, under the request's
names, so `ipv4address` rather than the column `ipv4addressid`, and never with a value — and
`warnings`. A PATCH which repeats what is stored answers `200` with `changed: []`.

The change is validated as the web edit form validates it: the request is completed with the
interface's current values and the whole record runs through the rules. That matters because
the rules depend on each other. `{"ipv4address": null}` on an interface with IPv4 enabled is
refused (`422`), and so is `{"ipv6enabled": true}` without an address — the completed record
would break the invariant that an enabled family has an address. What is then *written* is only
the fields that were sent, on top of the interface as it stands under a row lock: the completion
is for validation, and writing it back would undo a change another request made to a different
field in the meantime. The web rules apply in full otherwise: an interface whose enabled family
has no hostname while `hostname_required` is on cannot be changed until it gets one — the edit
form would not save it either.

Addresses:

- **The current address, or `"auto"` for a family which has one, changes nothing.** `"auto"`
  asks for an address, not a different one, so a retried PATCH does not walk through the pool.
  The current address may be written in any notation; where the pool holds it in several, the
  interface keeps the row it holds.
- **An explicit other address renumbers.** It must be in the VLAN's pool and free; the old
  address returns to the pool (the address record stays — it belongs to the VLAN).
- **Disabling a family keeps its address reserved**, as the web form does. Send
  `"ipv6address": null` as well to return it to the pool.

**Moving to another VLAN** (`vlanid`) is part of the edit form and is accepted, with what the
web does not check. The old VLAN's addresses cannot come along: for every family which holds an
address, send a new one, `"auto"` or `null`, or the `422` says so for that field. The MACs of the
interface must not be configured on another interface of the new VLAN, since a MAC is unique
within a VLAN (`errors.vlanid` names them). A connection still has one interface per VLAN, and
the new VLAN must belong to the infrastructure of the connection's ports, as for a new VLAN
interface (`422`).

```json
{ "vlanid": 1, "ipv4address": "auto", "ipv6address": "auto" }
```

`virtualinterfaceid` cannot change — an interface does not move between connections — and is
ignored like any other field outside the form.

### Removing a VLAN interface

`DELETE /vlan-interface/{vli}` removes the interface and the MACs configured for it; its
addresses return to the pool. The answer is `{"deleted": true, "warnings": []}`, then `404` on a
repeat.

**Not the last one of a connection** — that is `409`. A connection without a VLAN interface is a
port in no VLAN: the switch configuration silently drops it while the port stays assigned. A
member leaving its last VLAN is leaving through this port; that is `DELETE /connection/{vi}`.
The web UI allows it.

Each MAC removed with the interface raises the same `Layer2Address\Deleted` event as
`DELETE /mac/{l2a}`, after the commit. The web's own delete removes them in bulk without one, so
whoever keeps switch MAC filters in step with the change notification e-mail would never hear of
them. An interface with MACs is not deleted when that notification is mandatory but cannot be
sent (`503`, see *The change notification* below); one which fails after the commit is a warning
per MAC.

### Configured MAC addresses

The MAC addresses an operator registers for a VLAN interface (`Layer2Address`) — what switch
automation turns into port security or MAC filters. The MACs a switch has learned are a different
thing and not part of this API.

The web endpoints for this exist, but sit in the `web` route group and so are built for the
browser (session, CSRF token or same-origin header); they also answer `200` for a refusal. These
endpoints apply the same checks — as validation rules, held to the web's verdicts by
`MacAddressRulesParityTest` — and raise the same events.

```json
{ "mac": "00:1A:2B:3C:4D:5E" }
```

- **Any usual notation**: case, colons, dashes, dots and spaces do not matter. The MAC is stored
  as the web stores it — twelve lowercase hex digits — and reported both ways:

  ```json
  { "mac_address": { "id": 4711, "mac": "001a2b3c4d5e", "mac_colon": "00:1a:2b:3c:4d:5e",
      "vlan_interface": 812, "connection": 501, "vlan": 2, "custid": 97,
      "member_name": "Example Networks GmbH", "created_at": "2026-11-24T20:03:34+00:00" } }
  ```

- **Unique within a VLAN**, on whichever of its interfaces — this one included. A duplicate is a
  `422` naming the interface which has the MAC, so a caller whose earlier attempt timed out can
  tell its own MAC from somebody else's. The same MAC in another VLAN is accepted.
- **The change notification**: adding and deleting raise `Layer2Address\Added` / `Deleted`, which
  send the e-mail of `ixp_fe.layer2-addresses.email_on_change_dest` when
  `email_on_superuser_change` is set — exactly as a superuser's change in the web UI does. Like
  the web, nothing is changed when the notification is mandatory but its destination is not a
  valid e-mail address: that is a `503` (the web answers `401`, but the key is not what is
  wrong), and the error log says so. The mail is sent synchronously once the change has
  committed; if it fails then — the mail server is down — the change stands, the failure is
  logged with its exception, as every side effect's, and the answer is the usual `201` / `200`
  with a line in `warnings`. Retrying would find the MAC added, or gone, and not send the
  notification either: whoever is to be notified has to be told some other way.
- **No customer limits.** `ixp_fe.layer2-addresses.customer_params` (minimum and maximum number of
  MACs) applies to members editing their own MACs, not to superusers — so not here. A caller
  acting on a member's behalf enforces them itself.

`GET /mac` answers which member owns a MAC: `?mac=` in any notation, `?member=` (a member id),
`?vlan=` (a VLAN id), combined with AND, each optional. Without any, every configured MAC is
listed — the whole set a reconciliation compares against, in one request. An unknown member or
VLAN is an empty list, not a `404`. A `mac` which is not twelve hex digits is a `422`.

`DELETE /mac/{l2a}` answers `{"deleted": true, "warnings": []}`. Adding a MAC answers the MAC
and `warnings` as well; both are empty unless the change notification failed.

## IRRDB data

```http
GET  /admin/api/v4/provisioning/member/{cust}/irrdb
POST /admin/api/v4/provisioning/member/{cust}/irrdb/refresh
```

The prefixes and ASNs IXP Manager fetches for a member from its IRRDB source with bgpq3 or
bgpq4, from which the route server filters of an IRRDB filtered member are built. The scheduled
`irrdb:update-prefix-db` and `irrdb:update-asn-db` commands keep them up to date; the web UI
lists them per member and protocol.

`GET /member/{cust}/irrdb` reports what is stored and where it comes from. It reads only:

```json
{ "irrdb": { "custid": 97,
    "source": { "id": 1, "host": "whois.ripe.net", "source": "RIPE", "notes": null,
                "member_count": 187, "created_at": null, "updated_at": null },
    "querier": "bgpq3",
    "filtered": { "ipv4": true, "ipv6": false },
    "query": { "ipv4": "AS-EXAMPLE", "ipv6": "AS-EXAMPLE" },
    "prefix": { "ipv4": { "count": 1843, "updated_at": "2026-12-17T06:00:12+00:00" },
                "ipv6": { "count": 0, "updated_at": null } },
    "asn":    { "ipv4": { "count": 12, "updated_at": "2026-12-17T06:00:14+00:00" },
                "ipv6": { "count": 0, "updated_at": null } } } }
```

- `source` is the member's IRRDB source as `GET /irrdb-source/{irrdbconfig}` shows it, or null.
- `querier` is the query utility of the installation, `bgpq3` or `bgpq4` - null when
  `IXP_IRRDB_UTILITY` is `none` or unknown, or its executable cannot be found.
- `filtered`, per protocol: a route server client over the protocol and IRRDB filtered (on any
  VLAN interface) - the rule of the web UI and of the update itself. Only then is the IRRDB
  queried for the protocol; for a protocol which is not filtered, an update deletes what is
  stored.
- `query`, per protocol: exactly what bgpq3 / bgpq4 is asked for - the member's AS macro for
  the protocol (`peeringmacrov6`, else `peeringmacro`), else its AS number as `as<n>`.
- `count` is the number of entries stored. `updated_at` is the last successful update, as
  `irrdb_update_logs` records it, null for never. An update which deleted the data of a protocol
  that is not filtered, or which kept the stored data because the IRRDB answered with nothing,
  does not count.

The entries themselves are not listed - a member can have hundreds of thousands. The web UI
lists them.

### Refreshing a member's IRRDB data

`POST /member/{cust}/irrdb/refresh` fetches a member's prefixes and ASNs again, at once, rather
than at the next run of the scheduled update - after its `peeringmacro`, `peeringmacrov6`,
`autsys` or `irrdb` has been changed (`PATCH /member/{cust}`), or after IRRDB filtering has been
switched on for it (`irrdbfilter` on a VLAN interface). It runs the update the scheduled
commands and the web UI's update button run - the same code, unchanged: the query, the
comparison with what is stored, the guard against an empty answer, the route server cache and
`irrdb_update_logs`.

```json
{ "type": "prefix", "protocol": 6 }
```

Both fields are optional: `type` is `prefix` or `asn`, `protocol` is `4` or `6`; left out or
null, each means both, as the scheduled update does it. A key the endpoint does not know is a
`422`: a misspelt `protocol` would otherwise widen the refresh to both protocols - and
refreshing both deletes the data of a protocol for which the member is not filtered, as the
scheduled update deletes it.

**Where it runs depends on the installation**, not on the request:

- With `QUEUE_CONNECTION=sync` - the default, and how the web UI's update button works without
  a queue worker - the refresh runs in the request. The answer is `200` with the member's IRRDB
  data, the refresh included, or the failure (below).
- With a queue worker (`redis` with Horizon, say), the refresh is queued. The answer is `202`
  with the same body, `refresh.state` `queued`, `Location` pointing at `GET /member/{cust}/irrdb`
  and `Retry-After: 10`. Poll that until `refresh.state` is `completed` or `failed`.

`GET /member/{cust}/irrdb` reports the member's latest refresh through this endpoint in
`refresh`, or null if there was none in the past week:

```json
"refresh": { "id": "9b1f6c1e-3f0e-4d0a-9a51-2f4c8e1d7b20", "state": "completed",
    "types": [ "prefix", "asn" ], "protocols": [ 4, 6 ],
    "queued_at": "2026-12-17T10:15:02+00:00", "started_at": "2026-12-17T10:15:02+00:00",
    "finished_at": "2026-12-17T10:15:09+00:00",
    "result": {
      "prefix": { "ipv4": { "outcome": "updated", "total": 1843, "added": 3, "removed": 1 },
                  "ipv6": { "outcome": "cleared", "total": 0, "added": 0, "removed": null },
                  "message": "Example not a RS client or IRRDB filtered for IPv6. IPv6 prefixes, if any, wiped from database.",
                  "seconds": { "network": 5.912, "database": 0.844, "processing": 0.051 } },
      "asn": { ... } },
    "error": null }
```

- `state`: `queued`, `running`, `completed`, `failed` - or `lost`: still queued an hour after
  it was queued, or still running an hour after it started, when its locks have expired. The
  process which was to run it never reported back: a queue worker which died, or none running
  at all. Start another one. Should the old one reach a worker after all, it does nothing.
- `result`, per type - null for a type which was not refreshed or not reached - and per
  protocol - null for one which was not refreshed: `updated` (the stored data now matches the
  IRRDB; `total` entries in the answer, `added` new, `removed` no longer there), `irr_empty`
  (the IRRDB answered with nothing, so nothing was changed - the update never deletes a
  member's data on an empty answer; `message` says so when there was data to keep) or
  `cleared` (the member is not filtered for the protocol, so its data for it was deleted; the
  update does not count how much).
- `error`: null, or `kind` - `irr_query` (bgpq3 / bgpq4 failed, or ran into its time limit of 60
  seconds per query), `configuration` or `internal` - and `message`. An internal error is
  described in the application log only.
- **What completed stays.** Every protocol of every type is a transaction of its own, so a
  refresh which fails half-way keeps what it did before - `result` shows it, and `updated_at`
  next to the counts.

The record is kept in the cache, one per member, for a week; a member's next refresh replaces
it. There is no history: what a refresh changed lasts in the data and in `updated_at`.

Refused before anything is started, in this order:

- `409` with `reason` `no_irrdb_source`: the member has no IRRDB source, so there is nothing to
  query - the update would delete what is stored instead. The web UI does not check this.
- `409` with `reason` `not_rs_filtered`: the member is not a route server client over the
  protocol - over either, without one - with IRRDB filtering. The web UI's rule and message.
- `503` with `reason` `querier_unavailable`: `IXP_IRRDB_UTILITY` is `none` or unknown, or the
  executable of bgpq3 / bgpq4 cannot be found; or `cache_unsuitable`: the cache is not a
  persistent one or cannot provide locks (see *Concurrency*).
- `429` with `Retry-After`: 10 refreshes of this member have been started within the last
  hour. Each one queries the IRRDB, which is somebody else's service. Refused requests do not
  count.
- `409` with `reason` `refresh_running`: a refresh of this member through this endpoint is
  queued or running - of either type: a member's refreshes take turns, as it has one record;
  the message names it. Or `update_in_progress`: the scheduled update, the web UI or a manual
  run is updating the member's data of that type right now.

Run in the request, a refresh which fails is `503` with `reason` `irr_query_failed` (or
`querier_unavailable`, should bgpq3 / bgpq4 have become unusable in between), or `500` for an
internal error; the message says what failed, `GET /member/{cust}/irrdb` what was done before.
A queue which refuses the job - `QUEUE_CONNECTION=database` without the `jobs` table, which
IXP Manager does not create - is a `500` as well, and nothing was started: it does not count
against the limit.

**Large members.** Run in the request, a refresh takes as long as the update takes from the
scheduler - for an AS-SET with hundreds of thousands of prefixes, minutes, and as much memory. A
web server's time and memory limits are usually tighter than the command line's: the request can
fail where the scheduled update succeeds. Such a refresh is recorded as `failed`, and its locks
are released. An installation which refreshes very large members through this endpoint runs a
queue worker. If the caller gives up waiting, the refresh still runs to its end;
`GET /member/{cust}/irrdb` reports it.

**In a queue worker** the job is tried once - a failed refresh is reported, not repeated
against the IRRDB - and may run for an hour from when it starts instead of the worker's default
of 60 seconds: it renews its locks then, for as long. A job which reaches a worker only after
its locks have expired - more than an hour after the request - does nothing and is recorded as
`failed`, as the scheduled update or another refresh may be at the member by then. A queue
delivers a job again when it has not finished within its connection's `retry_after` - 90
seconds in `config/queue.php`, which a large member exceeds. The refresh ignores that second
delivery and runs on, but it leaves an entry in `failed_jobs` (`MaxAttemptsExceededException`)
which can be disregarded.

No webhook events: the stored prefixes and ASNs are not among the resources webhooks report,
and nothing in the member's representation changes.

## Reference data

```http
GET  /admin/api/v4/provisioning/ping
GET  /admin/api/v4/provisioning/switch
POST /admin/api/v4/provisioning/switch/{switch}/snmp-poll
GET  /admin/api/v4/provisioning/infrastructure
GET  /admin/api/v4/provisioning/port/free
GET  /admin/api/v4/provisioning/vlan
GET  /admin/api/v4/provisioning/vlan/{vlan}
GET  /admin/api/v4/provisioning/vlan/{vlan}/address
POST /admin/api/v4/provisioning/vlan/{vlan}/address
GET  /admin/api/v4/provisioning/irrdb-source
POST /admin/api/v4/provisioning/irrdb-source
GET  /admin/api/v4/provisioning/irrdb-source/{irrdbconfig}
GET  /admin/api/v4/provisioning/facility
GET  /admin/api/v4/provisioning/facility/{location}
GET  /admin/api/v4/provisioning/rack
GET  /admin/api/v4/provisioning/rack/{cabinet}
GET  /admin/api/v4/provisioning/vendor
GET  /admin/api/v4/provisioning/patch-panel
GET  /admin/api/v4/provisioning/patch-panel/{pp}
GET  /admin/api/v4/provisioning/patch-panel-port
```

What an ordering system needs to place an order and to keep its own records in step with
IXP Manager's. Everything here reads, except the IRRDB source find-or-create, adding
addresses to a pool and the SNMP poll of a switch's ports.

One representation per kind of object, used wherever that object appears: a VLAN looks the
same in `GET /vlan`, nested in `GET /infrastructure` and in the header of
`GET /vlan/{vlan}/address`.

`ping` confirms the key and returns the resolved username (see *Authentication*).

### Switches, infrastructures and free ports

`GET /switch` lists the active switches by default. Two filters:

- `?active=1` (the default), `?active=0` for switches out of service, `?active=all`. A `NULL`
  in the column counts as inactive, as it does for `port/free` and for orders, so every switch
  appears under exactly one of `1` and `0`. Without `active=0`, a switch somebody has just
  deactivated simply vanishes from the listing, which looks the same as a deletion.
- `?infrastructure=<id>`.

Each switch carries `active`, and `rack`, `facility` and `vendor` - ids for `GET /rack`,
`GET /facility` and `GET /vendor`. A switch reaches its facility only through its rack, so
without them an ordering system that sells ports per facility could not tell which switches
stand where. The SNMP community is never part of the response, nor are the SNMP-maintained
columns.

`GET /infrastructure` lists the infrastructures with their VLANs, and `country`, `ixf_ix_id`,
`peeringdb_ix_id` and `exclude_from_ixf_export`: the identifiers under which the exchange is
known to PeeringDB and the IX-F database. The nested VLANs carry the full VLAN representation.

`GET /port/free` walks every active switch and returns the ports which can be ordered: no
physical interface attached, the port itself active, of an orderable type, and no cross-connect
in the way. Every write which takes a switch port applies the same rule, so a port offered here
is accepted there.

- Only ports of type *unset* or *peering* are ever returned: core, management, monitor, fanout
  and reseller ports are infrastructure, and offering them would let a caller reassign the
  fabric.
- The SNMP poll adds every new interface it finds as an active *unset* port - VLAN interfaces
  and the switch's own uplinks included, depending on `IXP_SNMP_ALLOWED_INTERFACE_TYPES`. An
  installation which classifies its member ports as *peering* can set
  `IXP_API_PROVISIONING_ORDERABLE_PORT_TYPES=1`: then only those are offered and accepted, and
  nothing the poll adds is sold before someone has looked at it. The default, `0,1`, keeps
  *unset* ports orderable, as the web UI does. Only `0` and `1` count; a value with neither -
  `peering`, say - is read as `1`, so that a typo restricts ordering rather than widening it.
- An inactive port - taken out of service in the web UI, typically because it no longer exists
  on the switch: the poll leaves such a port in the database - is never offered nor accepted.
- A port cabled to a patch panel port - the switch port the web UI's patch panel port form
  names - is offered only while that patch panel port is allocated to no member and available
  for use: *available*, *prewired*, *awaiting cease* or *ceased*, the web UI's "available for
  use". A port whose cross-connect is allocated to a member - typically a former member's after
  an offboarding, until somebody ceases it - is not offered, and an order for any other member is
  refused with `422`; an order for the member it is allocated to is accepted, whatever its state.
  A port without a patch panel port is not affected.
- The port's operational and administrative state as the poll last saw it is not considered: a
  free port is commonly shut down until it is handed out.
- Each port names the patch panel port it is cabled to in `patch_panel_port` - or `null`: which
  cross-connect an order for the port would use, and whether it is prewired or still to be made.
  The first fields of a port of `GET /patch-panel-port` (see "Patch panels" below); `custid` is
  always `null` here. A patch panel port which belongs to no panel - the schema allows it, the
  patch panel list leaves it out - is named by its `number`, with `patch_panel` and
  `patch_panel_name` `null`; so is one whose duplex partner belongs to no panel, with its own
  panel in `patch_panel`.

```http
GET /port/free?infrastructure=1&limit=50
```

```json
{
  "ports": [
    { "switchport": 412, "name": "xe-0/0/9", "type": 0,
      "switch": 7, "switch_name": "swi1-fra", "infrastructure": 1,
      "patch_panel_port": { "id": 12, "circuit_reference": "PPP-00012",
        "name": "F1/F2 (Fibre, duplex port: 1)", "number": 1, "patch_panel": 4,
        "patch_panel_name": "FRA1-MMR-01", "state": 8, "custid": null } },
    { "switchport": 413, "name": "xe-0/0/10", "type": 0,
      "switch": 7, "switch_name": "swi1-fra", "infrastructure": 1,
      "patch_panel_port": null }
  ],
  "count": 2,
  "truncated": false
}
```

### Discovering switch ports (SNMP)

```http
POST /admin/api/v4/provisioning/switch/{switch}/snmp-poll
```

Reads a switch and its ports by SNMP, as the scheduled `switch:snmp-poll` - every five minutes -
and the web UI's poll of a switch's ports do, with the same code, unchanged. An interface found
for the first time becomes an active port of type *unset*, which `GET /port/free` offers and an
order accepts at once (unless `IXP_API_PROVISIONING_ORDERABLE_PORT_TYPES` leaves *unset* out).
The ports found again have their name, ifName and the other columns the poll maintains updated,
the switch its platform details and `lastPolled`. Which interfaces count is
`IXP_SNMP_ALLOWED_INTERFACE_TYPES`, as for the scheduled poll.

What it is for: an interface just added on a switch - a subinterface for a reseller's member,
say - is polled in here rather than at the next scheduled poll, and the new port is then given
to the member with `POST /member/{cust}/connection`.

The body is optional: `dry_run: true` reads the switch the same way and answers alike, but writes
nothing - it is the poll's own `nosave` - so a port the poll would add has `id: null`. As on
`POST /member/{cust}/offboard`, a key the endpoint does not know is a `422`, so that a misspelt
`dry_run` cannot turn into the real poll.

```json
{ "switch": { "id": 7, "name": "swi1-fra", "infrastructure": 1, "hostname": "swi1-fra.example.net",
              "active": true, "rack": 3, "facility": 2, "vendor": 12 },
  "dry_run": false,
  "polled_at": "2026-12-17T10:15:04+00:00",
  "counts": { "seen": 52, "new": 1, "changed": 1, "missing": 1, "duplicates": 0, "manual": 0 },
  "new": [ { "id": 1201, "name": "Ethernet12/1.501", "switch": 7, "switch_name": "swi1-fra",
             "infrastructure": 1, "type": 0, "active": true, "physical_interface": null,
             "connection": null, "custid": null, "free": true,
             "if_index": 1000501, "if_name": "Et12/1.501" } ],
  "changed": [ { "id": 412, "name": "Ethernet9/1", "...": "...", "if_index": 9001, "if_name": "Et9/1",
                 "previous": { "name": "Ethernet9", "if_name": "Et9" } } ],
  "missing": [ { "id": 398, "name": "Ethernet4/1", "...": "...", "if_index": 4001, "if_name": "Et4/1" } ],
  "warnings": [ "Not reported by the switch, and left as they are (see missing): 1 port." ] }
```

- `switch` as `GET /switch` shows it - never the SNMP community. `polled_at` is the switch's
  `lastPolled`.
- A port is what the `switch_port` webhooks carry (see
  [provisioning-webhooks.md](provisioning-webhooks.md)), plus `if_index` and `if_name`, by which
  the switch knows it. The other columns the poll maintains - states, speed, MTU, MAU, ifAlias -
  are left out.
- `new`: the interfaces added as ports. `changed`: ports whose `name` (ifDescr) or `if_name`
  changed, with what they were in `previous`. `missing`: ports with an ifIndex the switch did not
  report - left as they are: the poll neither deletes nor deactivates a port, the scheduled one
  does not either. `counts` adds `seen`, the interfaces of the types polled, `duplicates` and
  `manual`: ports without an ifIndex, added by hand, which no poll touches.
- `warnings`, one line each, name what is worth a look but stops nothing: the missing ports and
  how many of them are assigned to a connection; a port with the ifIndex of another one, which
  the poll updated in its stead; a new interface with the name of a missing port - the switch
  may have renumbered its interfaces, and a connection on the old port is to be moved to the new
  one (`POST /physical-interface/{pi}/move`); a new interface with the name of a port added by
  hand; and a switch which reported no interface at all.

Refused before anything is sent to the switch, and nothing is changed:

- `409` with `reason` `switch_inactive` (`active` is not set), `polling_disabled` (`poll` is
  off), `no_hostname` or `no_community`: the scheduled poll leaves such a switch out, or skips it.
- `503` with `reason` `snmp_unavailable`: the PHP SNMP extension is not installed.
- `409` with `reason` `poll_in_progress`: another request through this API is polling the switch
  right now (see *Concurrency*).

**Not one transaction, and bounded.** The switch's own details are read and saved first, then
each port is read and saved in turn - as the scheduled poll does it, and not in one transaction:
a switch is not to be waited for while rows are locked. The poll stops at the first request the
switch does not answer, and once `IXP_API_PROVISIONING_SNMP_POLL_DEADLINE` seconds have passed,
if set:

- `503` with `reason` `no_response`: the switch did not answer a request within the timeout and
  its retries - it cannot be reached, does not accept the community, or a filter drops the
  requests. That includes a request the scheduled poll would go on without, for a MIB it takes
  as unsupported (MAU, LAG): a switch which answers those with an error is polled all the same,
  one which leaves them unanswered cannot be polled here.
- `503` with `reason` `deadline`: the deadline passed. A request sent before it can take its
  timeouts beyond it.
- `503` with `reason` `snmp_error`: a request the poll cannot do without failed otherwise - the
  switch answered it with an error, or its hostname cannot be resolved; the message names the
  OID.
- `503` with `reason` `inconsistent_data`: the switch answered with tables which do not fit
  together - an interface in one walk and not in the next, as when one is added or removed while
  the poll reads them. A port the poll had just added for a new interface can be left without its
  name until the repeat.
- `503` with `reason` `unsupported_characters`: the switch reported text the database refused -
  the name or description of an interface with an emoji, for a `switchport` table in `utf8mb3`,
  or bytes which are not UTF-8. The text is the switch's, so it is no `422`: there is nothing for
  the caller to correct. A repeat stops at the same port until the text is changed on the switch
  or the table is converted to `utf8mb4`. MariaDB outside strict mode refuses nothing and stores
  `?` for such characters; the poll then goes on.

A poll which stops goes no further than the port it was reading - nothing is read after the
stop, not even what the poll had read already. That port is saved with what had been read of it:
the MAU columns whose requests got no answer, or were no longer sent, are left empty until the
next poll, as the scheduled poll leaves those of a MAU request which fails.

The message says whether anything had been written. What had stays - the next scheduled poll
would complete it as well - and repeating the request completes it: the poll is idempotent, and
a repeat reports as `new` only what is still new. The same goes for an answer which never
reaches the caller, a proxy which gave up waiting, say: the poll runs to its end all the same,
and the ports it added are found with `GET /port/free?switch={switch}` or by their
`switch_port.created` webhooks.

How long a poll may take is set under `ixp_api.provisioning.snmp_poll`:
`IXP_API_PROVISIONING_SNMP_POLL_TIMEOUT_MS` (default 1000) and
`IXP_API_PROVISIONING_SNMP_POLL_RETRIES` (default 5) - those of the scheduled poll, so a switch
which does not answer costs six seconds - and `IXP_API_PROVISIONING_SNMP_POLL_DEADLINE` (default
0: none, as for the scheduled poll). Set the deadline below the time the web server and any
proxy in front of it wait for an answer.

A poll is logged (`Provisioning API: SNMP poll of switch ... as <user>`), as is one which stopped
after it had written; the community never is. The switch is saved without an entry in IXP
Manager's change log, as the scheduled poll saves it: made by a request, that entry would hold
the whole row, the community included. A dry run logs nothing.

Webhooks: a port added is a `switch_port.created`, a changed name a `switch_port.updated` - as for
the scheduled poll, but stamped with the request's origin and correlation id. A dry run raises
none; a poll which stopped with `503` after it had begun to write raises those of what it wrote.

### VLANs

`GET /vlan` lists the VLANs with the flags an order depends on. A connection names its VLAN by
id, and only these flags tell a public peering LAN from a private or a quarantine VLAN - without
them a caller could attach a member to the wrong one without noticing.

```json
{
  "vlans": [
    { "id": 1, "name": "Peering LAN", "number": 900, "infrastructure": 1,
      "private": false, "config_name": "peering", "export_to_ixf": true,
      "peering_matrix": true, "peering_manager": true },
    { "id": 3, "name": "Quarantine LAN", "number": 901, "infrastructure": 1,
      "private": false, "config_name": "quarantine", "export_to_ixf": false,
      "peering_matrix": false, "peering_manager": false }
  ]
}
```

Filters, which combine: `?infrastructure=<id>`, `?private=1|0`, `?export_to_ixf=1|0`. Ordered by
802.1Q tag, as the web list is.

`GET /vlan/{vlan}` is the same object plus `network_info`, the subnet per protocol:

```json
{
  "vlan": {
    "id": 1, "name": "Peering LAN", "number": 900, "infrastructure": 1, "...": "...",
    "network_info": {
      "ipv4": { "id": 1, "protocol": 4, "network": "198.51.100.0", "masklen": 24 },
      "ipv6": { "id": 2, "protocol": 6, "network": "2001:db8:99::", "masklen": 64 }
    }
  }
}
```

Both keys are always there; a protocol without network information is `null`. The web UI
allows one row per VLAN and protocol, the schema does not enforce it; should there be two, the
newer is reported, which is also the one the member dashboard shows. The legacy columns
`rs1address`, `rs2address` and `dnsfile` are not reported - nothing maintains them.

### Address pools

`GET /vlan/{vlan}/address` lists a VLAN's address pool, ordered numerically, each address marked
free or in use. Addresses are added to a pool ahead of time - in the web UI, or with
`POST /vlan/{vlan}/address` (see *Adding addresses to a pool* below); no endpoint reserves one — a
caller which wants the next free address asks for `"auto"` when it creates the connection.
`?free=1` restricts the listing to unassigned addresses, `?protocol=4` or `6` to one family and
`?network=` to one network; `?limit=` caps it per family (default 200, at most 2000).

Every address which is not free names who holds it - the columns the web address list shows:

```json
{ "id": 342, "address": "198.51.100.102", "free": false,
  "assigned_to": { "custid": 97, "member_name": "Example Networks GmbH",
                   "connection": 501, "vlan_interface": 733,
                   "hostname": "example.peering.example.net" } }
```

`assigned_to` is `null` for a free address, so `free` and `assigned_to` always agree.
`connection` is the virtual interface id `DELETE /connection/{vi}` takes; `hostname` is the
VLAN interface's hostname for that address family.

`?network=` takes `address/length` or a bare address:

- A network belongs to one family, so it **implies the protocol**: the other family is left
  out of the response, exactly as `protocol` leaves it out. A `protocol` which contradicts the
  network is a `422`, not an empty list.
- The network has to **start at its first address**: `10.0.0.5/24` is refused, and the message
  names `10.0.0.0/24`. The web UI's delete-by-network form insists on the same, because the
  other reading is far more often a typo than an intention.
- A bare address names that one address - "who holds 198.51.100.102?" in one call.
- Unlike the web form, which only takes a /24 or longer (IPv6: /120), any prefix length is
  accepted. A filter enumerates nothing; it compares numerically, so a /16 costs no more than
  a /28. The comparison is on the numeric form, so the notation of a stored IPv6 address does
  not matter.

`free`, `limit` and `network` combine; `total` counts what the filters matched, and `truncated`
says whether `limit` cut the list short.

**Free is not the same as what `"auto"` takes.** `?auto=1` lists only the addresses `"auto"`
would hand out, in the order it would - without the network's own addresses, an address stored
in two notations or what `IXP_API_PROVISIONING_AUTO_IP_EXCLUDE` sets aside (see *Creating a
connection*). It is the query `"auto"` takes its first row of, so the first address listed is the
one the next `"auto"` of that family gets, unless another request allocates in between. It
implies `free`; `free=0` with it is a `422`. It combines with `protocol`, `network` and `limit`,
and `total` counts what `"auto"` may take. While an entry of the exclusion list is broken it is the
`503` `"auto"` itself answers.

#### Adding addresses to a pool

`POST /vlan/{vlan}/address` is the web UI's *Add IP addresses* form, with the same fields less
`vlan`, which is the path's:

```json
{ "network": "2001:db8:99::/120", "decimal": false, "overflow": false, "skip": true, "dry_run": false }
```

- `network` (required) is `address/length` or a bare address, which adds that one address. As
  in the web form an IPv4 network is a /24 to a /32 and an IPv6 network a /120 to a /128 - a
  pool holds each address as a row of its own; add a larger network in parts - and it has to
  start at its first address (`10.0.0.5/24` is a `422` naming `10.0.0.0/24`). Any notation is
  read, upper case and leading zeros included; the addresses are added in canonical form, as
  the web form adds them.
- `decimal` (IPv6 only, ignored for IPv4 as in the web form) adds only the addresses whose last
  group is written in decimal digits - `::10` to `::99`, but not `::a`. With `overflow` it
  adds as many of them as the network has addresses, past the end of the network if need be.
  The addresses are the web form's, generated by its own code. Without `overflow` that code
  never reaches the last address of the network: when it generates no address at all - a
  single address, or a network without a decimal one - the answer is a `422` on `decimal`,
  where the web form reports that nothing was added; when it leaves out a last address whose
  last group is decimal, a warning names it. Send a single address without `decimal`.
- `skip` (default `false`, as in the web form): without it nothing is added if the pool holds
  any of the addresses already - `409` with `reason: addresses_exist`, naming them in
  `preexisting`. With it only the missing ones are added, so the request can be repeated;
  when none is missing the answer is `200` with nothing added. An address the pool holds in
  another notation counts as held - unlike the web form, which compares the text and would add
  a second row for it.
- `dry_run` performs the request and rolls it back: the same answer and the same refusals,
  `dry_run: true`, the addresses which would be added with `id: null`, no log.
- Any other key, `vlan` included, is a `422`. The flags take `true`/`false`, `1`/`0` and the
  strings `"true"`/`"false"`.

The answer is `201` when addresses were added, `200` otherwise:

```json
{ "vlan": { "id": 2, "name": "Peering LAN 1", "number": 10, "...": "..." },
  "protocol": 6, "dry_run": false,
  "added": [ { "id": 9001, "address": "2001:db8:99::", "free": true, "assigned_to": null }, "..." ],
  "preexisting": [],
  "warnings": [ "1 of the addresses added are never handed out by \"auto\": 2001:db8:99:: (subnet-router anycast address of 2001:db8:99::/64). An explicit address may still name them." ] }
```

`added` and `preexisting` are ordered numerically, in the shape of the listing - `preexisting`
names who holds each. `warnings` names what is worth a look but stops nothing: addresses outside
every network of the VLAN's network information - a typo, or the information is missing -, those
`"auto"` never hands out and why (see *Creating a connection*), a broken
`IXP_API_PROVISIONING_AUTO_IP_EXCLUDE`, and the last address `decimal` left out; at most five
addresses each, and how many more.

This is how a caller allocates by a scheme of its own - an address derived from the member's
AS number, say: it works the address out, adds it with `skip: true`, and names it explicitly
when it creates the connection or the VLAN interface. An explicit address is not restricted by
what `"auto"` skips.

The VLAN row is locked first, as every request which allocates `"auto"` in the VLAN locks it, so
a pool fill and an allocation in one VLAN queue. The web form takes no lock: an address it adds
at the same moment is a `409` with `reason: concurrent_insert`, nothing added, and
`preexisting` as the pool now holds it - repeat with `skip: true`. Adding addresses is logged;
the webhooks do not report address pools.

### IRRDB sources

A member refers to its IRRDB source by id - `irrdb` in the member payload - while PeeringDB names
it in its `irr_as_set`, as in `RIPE::AS-EXAMPLE`. The web customer form turns one into the other
in the browser, creating the source when it is missing, through an endpoint built for the browser
(session, CSRF token or same-origin header). These are the same operations for a machine:

```http
GET  /irrdb-source
GET  /irrdb-source/{irrdbconfig}
POST /irrdb-source
```

```json
{ "host": "whois.radb.net", "source": "ALTDB", "notes": "for AS-EXAMPLE" }
```

**`POST /irrdb-source` is a find-or-create.** When a source with the same host and the same
source list exists already, the response is `200` with that source and `"created": false` - it
is returned unchanged, and `notes` in the request is not applied to it. Otherwise the source is
created: `201` and `"created": true`. A caller can send this whenever it needs a source id,
without looking first, and retry it freely:

```json
{ "irrdb_source": { "id": 14, "host": "whois.radb.net", "source": "ALTDB",
                    "notes": "for AS-EXAMPLE", "member_count": 0,
                    "created_at": "2026-11-24T10:00:00+00:00",
                    "updated_at": "2026-11-24T10:00:00+00:00" },
  "created": true }
```

- The match **ignores case** - host names are case-insensitive, and so are IRR source names to
  bgpq3/bgpq4 - but is otherwise literal: `RADB,RIPE` and `RIPE,RADB` are different sources,
  since the order of a source list is the order of preference.
- There is no `protocol`: `irrdbconfig` has no such column
  (`2021_09_17_144421_modernise_irrdb_conf_table` removed it), so host and source are all there is.
- Neither the web UI nor the schema keeps sources unique. Two simultaneous requests for the
  same new source do not both create it (see *Concurrency*). A source created in the web UI at
  the same instant can still slip past - the web UI permits duplicates anyway - and where
  duplicates exist already, the oldest is the one returned.

`member_count` is the number of members referring to the source, departed members included -
the same count the web UI checks before it lets a source be deleted.

### Facilities, racks and vendors

```http
GET /facility
GET /facility/{location}
GET /rack?facility=<id>
GET /rack/{cabinet}
GET /vendor
```

The schema calls a facility a *location* and a rack a *cabinet*; the API uses the words of the
web UI, as its users do, and the route parameters keep the model names. A rack names its
facility in `facility`; a switch names both, so `facility -> rack -> switch` can be followed in
either direction. The fields are those of the web views: for a facility its names, address,
PeeringDB facility id and NOC and office contacts; for a rack its colocation reference, height,
type and which way its units count (`u_counts_from`: `1` from the top, `2` from the bottom).
`GET /vendor` has no show endpoint - the list carries every field.

An unknown `?facility=` is a `422`, as an unknown `?infrastructure=` is everywhere else.

### Patch panels

```http
GET /patch-panel
GET /patch-panel/{pp}
GET /patch-panel-port
```

Where cross-connects can be made, and what they are cabled to: the patch panels, and their
ports across panels. An ordering system which picks the port for an order can see which
cross-connects are free, which are prewired to a switch port and which belong to whom - and
match its own records by the colocation provider's and its ticket references. Choosing is left to
the caller; nothing here allocates a port or changes its state.

`GET /patch-panel` lists the panels by name, `GET /patch-panel/{pp}` reads one - an inactive one
too. A panel names its `rack` and the rack's `facility`, and counts its `ports`: `total` and
`available_for_use`, a duplex pair counted once.

`GET /patch-panel-port` lists ports a page at a time, by id, like `GET /connection`: `limit`
(default 100, at most 1000), `offset`, and `count` and `total` in the answer. Its filters, all
optional and combined:

- the panel's: `patch_panel`, `facility`, `rack`, `cable_type` (`1` UTP, `2` SMF, `3` MMF,
  `999` other), `connector_type` (`1` RJ45, `2` SC, `3` LC, `4` MU, `999` other) and `active`;
- the port's: `state`, `available`, `switchport`, `switch` (of the switch port it is cabled
  to) and `member` (it is allocated to).

`GET /patch-panel` takes the panel's filters but `patch_panel`. A parameter an endpoint does not
know is a `422`, as on `GET /member`, and so is a filter naming something which does not exist.

```json
{ "id": 12, "circuit_reference": "PPP-00012", "name": "F1/F2 (Fibre, duplex port: 1)", "number": 1,
  "patch_panel": 4, "patch_panel_name": "FRA1-MMR-01", "state": 3, "custid": 97,
  "available_for_use": false, "patch_panel_active": true, "rack": 3, "facility": 2,
  "cable_type": 2, "connector_type": 3, "switchport": 412, "switchport_name": "xe-0/0/9",
  "switch": 7, "switch_name": "swi1-fra", "duplex_slaves": [ 13 ], "internal_use": false,
  "chargeable": 1, "owned_by": 2, "description": null, "colo_circuit_ref": "XC-4711",
  "colo_billing_ref": null, "ticket_ref": "ORD-2026-04711", "assigned_at": "2026-11-10",
  "connected_at": "2026-11-12", "cease_requested_at": null, "ceased_at": null,
  "last_state_change": "2026-11-12", "created_at": "...", "updated_at": "..." }
```

- **States** are numbers, as everywhere in this API: `1` Available, `2` Awaiting Xconnect, `3`
  Connected, `4` Awaiting Cease, `5` Ceased, `6` Broken, `7` Reserved, `8` Prewired - cabled to
  a switch port and allocated to nobody - and `999` Other. `available=1` is the web UI's
  "available for use": available, prewired, awaiting cease and ceased; `available=0` the rest.
  A port awaiting cease is available for use, since it will be free soon - but it usually still
  names the member in `custid`, and then `GET /port/free` does not offer its switch port.
- **Only master and simplex ports are listed**, as in the web UI's list. A duplex pair is
  represented by its master: the web UI changes only the master's state, so the second port of a
  pair in use usually still says "available". `duplex_slaves` names the others of the pair, and
  `name` both fibres, as the LoA does - or only the master's `number`, as a string, if one of the
  others belongs to no patch panel.
- **Only active panels by default**, for both lists: an ordering system would otherwise see the
  ports of a panel taken out of service as available. `active=0` lists the others, `active=all`
  both. A caller which reconciles by `member` or `switchport` asks with `active=all`: the web UI
  lets a panel be deactivated while ports awaiting cease or prewired still name a member or a
  switch port. `patch_panel` naming an inactive panel lists nothing without it.
- The references the web UI's reset leaves empty are `null`.
- **Never returned**: notes and private notes, the LoA code - what the public LoA verification
  link checks - the port's files, and the panel's location notes. Not even whether they exist.

Finding a cross-connect for an order in facility 2 - a prewired one, if there is any:

```http
GET /patch-panel-port?facility=2&connector_type=3&state=8
GET /patch-panel-port?facility=2&connector_type=3&state=1
```

A prewired port's `switchport` is the port to order, on `switch` - when `GET /port/free` offers
it, and there, too, the port names its `patch_panel_port`. It does not offer it when the switch
port is taken, out of service (the port or its switch inactive) or of a type this installation
does not offer for ordering (`IXP_API_PROVISIONING_ORDERABLE_PORT_TYPES`; the SNMP poll creates
ports of type unset), or when the patch panel port names a member - the web UI does not prevent
that for a prewired one. For an available one the cross-connect to a switch port is still to be
made: the switch ports to choose from are those `GET /port/free?switch=<id>` offers on the
switches `GET /switch` places in facility 2.

## Onboarding

```http
POST /admin/api/v4/provisioning/onboarding
```

Creates a member, optionally a user, and optionally a connection **in one transaction**.

`POST /member`, `POST /member/{cust}/user` and `POST /member/{cust}/connection` can be called in
sequence, but that sequence is not atomic: a caller whose second request fails is left with a
half-provisioned member. Here the whole order lands or none of it does.

```json
{
  "reference": "ORD-2026-04711",
  "member":     { "...": "as POST /member" },
  "user":       { "...": "as POST /member/{cust}/user, without custid" },
  "connection": { "...": "as POST /member/{cust}/connection" }
}
```

Sections are nested because `name` means something different for a member, a user and a virtual
interface. `user` and `connection` are optional; sent as `null`, they count as left out. Each
section is validated with the rules of its own endpoint, and, as there, a `cust` or `id` key in a
section is ignored - except the `id` of a user section which links an existing user, below.
`user.existing_email: refuse` refuses the whole order with `409` when the address has an account
already (see *Finding a user before creating one*), and `member.duplicate_asn` refuses it when
another member holds the AS number (see *An AS number in use*); a replay is answered before
either check. `user.send_welcome_email: false` leaves the welcome email out; a user created with
`user.enabled: false` is not sent it either.

**Linking an existing user.** Instead of creating a user, the order can give one who exists
access to the member it creates, as `POST /member/{cust}/user/{u}` does — in the same
transaction:

```json
{ "member": { "...": "as POST /member" }, "user": { "id": 314, "privs": 2 } }
```

A user section links when it has an `id` and no `username`; with a `username` it creates a user,
ignoring its `id`. It takes the rules of the link: `privs` 1 to 3 (`3` only on an internal
member, and only where the API manages superusers), `send_welcome_email`, and nothing only a new
user has — `name`, `email`, `authorisedMobile`, `enabled` or `existing_email` is a `422`, as is a
user who does not exist or was deleted while the order was processed. A user who holds superuser
privileges is not linked unless the API manages superusers: `409` with `"reason": "superuser"`,
and nothing is created. The link records the key owner as its creator, and the user's default
member stays what it was. The user is sent the mail of the link — they can now act for the member,
no password link — unless `user.send_welcome_email` is `false`, and `welcome_email` says what
became of it. `user` in the answer, and in a replay, is the user linked.

**`reference` makes retries safe.** It is the caller's own order identifier, any non-empty
string of up to 191 characters. Apart from surrounding whitespace, which is trimmed, references
are compared exactly: two which differ only in case or in accents are two references. A caller
which times out and retries with the same reference gets the original result back:

```json
{ "created": false, "reference": "ORD-2026-04711",
  "member": { "id": 97, "shortname": "example" },
  "user": { "id": 314, "username": "example-noc" },
  "connection": { "id": 501 } }
```

with status `200` rather than `201`. `user` and `connection` are present when the first call
created them (or linked the user) and they still exist — a caller which timed out never saw the
first response, and the replay is the quickest way to learn those ids (`GET /member/{cust}/user`
and `GET /member/{cust}/connection` list them too). Without a reference, a retry creates no
second member: it is refused — with `422` for the shortname the first call took, or with `409`
while that call is still being processed — and does not learn what the first call created.
`GET /member?shortname=` finds the member. The `409` cannot tell that call from another order
which took the shortname, and says to look for the member first: a different shortname would
create a second member for the same order.

A reference answers only a repeat: the same order, sent with a key of the same user. The body
without `reference` is compared with the first call's; the order of keys, a number sent as a
string, a boolean sent as `1` or `0`, a key sent as `null` or left out and `member.duplicate_asn`
make no difference, anything else does. The order belongs in the body, and the query string is
not compared, so a parameter which a client or a proxy adds to each attempt does not make a
repeat another order. A section of the order is the exception: a `member`, `user` or `connection`
which the body leaves out is read from the query string, and is then compared as part of the
order. A known reference with a different order, or from another user's key, is refused with
`409` and `"reason": "reference_conflict"`, and nothing is created — an ordering system which
reuses an order number is not told that another order's member is its own.

The `201` answer carries `warnings`, as `POST /member/{cust}/connection` does - a member created
without an IRRDB source whose connection is a route server client with IRRDB filtering is the
usual one - and `welcome_email`, as `POST /member/{cust}/user` does: what became of the welcome
email to the user created, `null` for an order without a user. A mail which fails leaves the
order in place. A replay sends no mail and carries neither `welcome_email` nor `warnings`: what
became of the first call's mail, and what the first call warned about, are not kept.

This endpoint does not orchestrate anything beyond the database. Rolling configuration out to
switches, regenerating route server configuration and updating reverse DNS remain the caller's
responsibility; it only makes the IXP Manager side of an order indivisible.

## Readiness

```http
GET /admin/api/v4/provisioning/member/{cust}/readiness
```

Whether a member is set up completely - "is it done?" - and if not, what is missing or still
under way: for an ordering system which has created a member, its users and its connections and
wants to know before it tells the customer. One verdict, and the checks it rests on.

It reads IXP Manager's database and nothing else, and writes nothing. No switch is polled and
nothing is locked: the state of a port is what the scheduled SNMP poll stored last. It takes no
parameters - any is a `422`. The answer is `200` for every member, one which is not ready
included: that is a state, not an error.

```json
{ "readiness": { "custid": 97, "verdict": "pending", "ready": false,
    "generated_at": "2026-12-17T10:15:02+00:00",
    "counts": { "pass": 12, "warn": 0, "pending": 1, "fail": 0, "unknown": 0, "skip": 1 },
    "checks": [
      { "key": "member.current", "id": "member.current", "group": "member", "status": "pass",
        "source": "database", "subject": { "type": "member", "id": 97 }, "protocol": null,
        "router": null, "message": "The member is current.",
        "data": { "is_current": true, "has_left": false, "left": false,
                  "datejoin": "2026-12-01", "dateleave": null } },
      { "key": "port.status:physical_interface=501", "id": "port.status", "group": "port",
        "status": "pending", "source": "database",
        "subject": { "type": "physical_interface", "id": 501 }, "protocol": null, "router": null,
        "message": "The physical interface is not connected yet: Awaiting X-Connect.",
        "data": { "status": 4, "speed": 10000, "switch": 1, "switch_name": "switch1",
                  "switchport": 23, "switchport_name": "Ethernet23",
                  "fanout_physical_interface": null } },
      "..." ] } }
```

Every check has one of six statuses:

| status | meaning |
| --- | --- |
| `pass` | as it should be |
| `warn` | works, but somebody should look at it |
| `pending` | not done yet, and expected to come about in the course of things, without anything in IXP Manager being corrected: a cross-connect, the join date, the member's side of a link - or the member's status being set to normal once it is connected |
| `fail` | not done, and will not be until something in IXP Manager is changed |
| `unknown` | IXP Manager's data cannot tell - a switch port the SNMP poll has not reached lately, say; or the check failed with an error, which its `message` says and the log explains |
| `skip` | does not apply to this member |

The heaviest status of all checks decides the `verdict`: any `fail` makes it `not_ready`, else
any `pending` makes it `pending`, else any `unknown` makes it `unknown`, else any `warn` makes it
`ready_with_warnings`; otherwise it is `ready`. A skipped check does not count. `ready` is true
for `ready` and `ready_with_warnings`. `counts` has every status, with `0` for none.

- `id` names the check; `key` tells the checks of one answer apart - the id, then the subject
  (unless it is the member), the protocol and the route server:
  `addresses.ip:vlan_interface=77:ipv6`. Both are stable; `message` - what was found, in
  English, for a person - is not.
- `subject` is what the check is about, with its id: the `member`, a `connection` (virtual
  interface), a `physical_interface` or a `vlan_interface`. A check of connections or
  interfaces is in the answer once per subject. Where the member has none, it is there once for
  the member, `skip`, with every data key `null` - so every check is in every answer, in the
  order of the table below.
- `protocol` is `4` or `6` for a check of one protocol, else `null`; `router` the id of the route
  server for a check of one, else `null`.
- `source` is `database` for every check.
- `data` has the keys listed below, always all of them; after an error they are all `null`.
  Codes are IXP Manager's integers (`status`, `type`), dates `Y-m-d`, times ISO 8601. No secret
  is among them, and users appear by id only.

| check | per | status | `data` |
| --- | --- | --- | --- |
| `member.current` | member | `fail` without a join date and once the member has left; `pending` before its join date; `warn` with a leave date in the future | `is_current`, `has_left`, `left`, `datejoin`, `dateleave` |
| `member.status` | member | `pass` normal, `pending` not connected, `fail` suspended | `status` |
| `member.type` | member | `pass` full, pro-bono and associate members; `warn` internal ones (infrastructure of the exchange) | `type`, `connections_expected` (false for an associate member) |
| `member.asn` | member | `fail` without an AS number; `skip` for an associate member | `autsys` |
| `member.contact` | member | `warn` without a peering or a NOC email address; `skip` for an associate member | `missing`: `peeringemail`, `nocemail` |
| `users.enabled` | member | `fail` when no enabled user is linked to the member - `warn` where its users can log in with PeeringDB (`AUTH_PEERINGDB_ENABLED` and the member's `peeringdb_oauth`) | `users`: `user_id`, `privs`, `enabled`, `last_login_date` of each link; `peeringdb_oauth` |
| `users.admin` | member | `warn` when no enabled user administers the member (privilege 2 or more); `skip` without an enabled user | `admins` |
| `connection.present` | member | `fail` without a connection which has a physical interface and a VLAN interface | `connections`, `with_physical_interface`, `with_vlan_interface` |
| `connection.config` | connection | the checks of the web UI's connection diagnostics (`VirtualInterfaceDiagnosticSuite`) which read the connection only - port types, LAG, LAG speeds, trunk, MTU; an error there fails, a warning warns | `findings`: `status` and `name` of each which did not pass. The names are the diagnostics', not part of this contract. |
| `port.status` | physical interface | `pass` connected; `pending` quarantine, awaiting cross-connect, not connected; `fail` disabled, or on no switch port | `status`, `speed`, `switch`, `switch_name`, `switchport`, `switchport_name`, `fanout_physical_interface` |
| `port.link` | physical interface | from the switch port as the SNMP poll stored it: `fail` not up, for a connected interface - `pending` for one not connected yet; `warn` up at another speed than configured; `unknown` never polled, or not within `snmp_max_age_minutes`; `skip` on a switch which is not polled (inactive, polling off or no SNMP community) and for a disabled interface | `ifAdminStatus`, `ifOperStatus`, `ifHighSpeed` (the switch port's, as SNMP reports them), `speed` (configured), `lastSnmpPoll` |
| `addresses.ip` | VLAN interface and protocol | `fail` for a protocol enabled without an address; `skip` for one not enabled. A VLAN interface with neither protocol has one check without a protocol: `fail` - `skip` in a private VLAN. | `vlan`, `vlan_name`, `enabled`, `address`, `hostname` |
| `addresses.mac` | VLAN interface | `warn` without a configured MAC address | `vlan`, `mac_count` |
| `irrdb.source` | member | `fail` for a member IRRDB filtered as a route server client (`rsclient` and `irrdbfilter` on a VLAN interface) without an IRRDB source - the route servers accept none of its prefixes, as the web UI warns when such a VLAN interface is saved; `skip` for one which is not | `irrdb` (`cust.irrdb`), `source` (the source's `source`, such as `RIPE`) |
| `irrdb.filtering` | member | `warn` for a route server client which is not IRRDB filtered on every VLAN interface; `skip` for a member which is no route server client | `fully_filtered`, `more_specifics_allowed` (`rsmorespecifics` on a VLAN interface) |
| `irrdb.prefixes`, `irrdb.asns` | protocol | from the stored IRRDB data and when the IRRDB tasks last updated it: `pending` before the first update is recorded, for up to `irrdb_max_age_hours` after `eligible_since` - `fail` after - and for as long as the scheduled update does not take the member in; `fail` with an update recorded and nothing stored; `warn` for an update older than `irrdb_max_age_hours`; `skip` where the tasks do not query the IRRDB (no source, or no IRRDB filtered route server client over the protocol) | `expected`, `stored`, `updated_at`, `eligible_since`, `query`, `max_age_hours` |
| `route_server.configured` | VLAN interface and protocol | `pass` when the route server configuration of the VLAN and protocol is generated with the VLAN interface; `pending` when it is not yet - it takes members which are current and neither suspended nor associate members, on a connected port, which the checks above report; `skip` for a VLAN interface which is no route server client, a protocol not enabled, and a VLAN without a route server for the protocol | `vlan`, `routers` (the ids of the VLAN's route servers for the protocol), `included` |
| `route_server.deployed` | VLAN interface, protocol and route server | `pass` when the route server has reported an update of its configuration since `changed_at`; `pending` when it has not, yet - `paused` and `updating` say whether its updates are paused or one is under way; `unknown` when it has never reported one; `skip` while the VLAN interface is not in the configuration | `handle`, `last_updated`, `last_update_started`, `paused`, `updating`, `changed_at` |

An associate member has no connections: all checks after `users.admin` are skipped for it.

**IRRDB data.** `irrdb.prefixes` and `irrdb.asns` are expected where the scheduled IRRDB update
(`irrdb:update-prefix-db` and `irrdb:update-asn-db`, every six hours) and
`POST /member/{cust}/irrdb/refresh` query the IRRDB for the protocol - `filtered` of
`GET /member/{cust}/irrdb` and an IRRDB source; `query` is what they ask for, the member's AS
macro or AS number. The scheduled update takes in only members which are current, have the
status normal and are not associate members (`Customer::currentActive( true )`, as the commands
select members without `--id` or `--asn`): for any other, data never fetched is `pending` for as
long as that lasts - `member.current` and `member.status` say why - and the refresh fetches it
at once. `updated_at` is when an update was last recorded - only an update which
found something is - and `stored` whether anything is stored now: an indexed lookup, not a
count; `GET /member/{cust}/irrdb` counts. `eligible_since` is the latest of the member's
creation, its join date (from 00:00 of the database's day, see below) and the last change of one
of its IRRDB filtered route server client VLAN interfaces (their `updated_at`): what is not
fetched within `irrdb_max_age_hours` of it fails - the scheduled update has run several times by
then, and something stops it. A change of the member's own record does not start the time
again - IXP Manager saves the records of members listed in PeeringDB or MANRS every day
(`ixp-manager:update-in-peeringdb`, `ixp-manager:update-in-manrs`), so their `updated_at` says
nothing about IRRDB. After setting the member's IRRDB source or AS macro, or its status to
normal, refresh its data (`POST /member/{cust}/irrdb/refresh`) rather than wait for the
scheduled update.

**Route servers.** The route servers of a VLAN interface are the routers of its VLAN and
protocol of type route server, quarantine ones not included. `route_server.configured` asks the
selection IXP Manager generates their configuration from (`VlanInterfaceAggregator::forProto()`,
as the configuration generator calls it) whether it has the VLAN interface.
`route_server.deployed` compares when each route server last reported a new
configuration loaded - `routers.last_updated`, which its update script sets through
`POST /api/v4/router/updated/{handle}`, as `last_update_started` through
`POST /api/v4/router/get-update-lock/{handle}` - with `changed_at`: the last change of the VLAN
interface or its connection's ports (their `updated_at`), the member's creation or its join date
(from 00:00 of the database's day, see below), whichever is latest. A change of the member's own
record is not among them: IXP Manager saves the records of members listed in PeeringDB or MANRS
every day (`ixp-manager:update-in-peeringdb`, `ixp-manager:update-in-manrs`), which changes
nothing in the route server configuration - so a member set back from suspended to normal, say,
is reported deployed before its route servers have next updated. A route server whose update
script does not report has never updated as far as IXP Manager knows: `unknown`. Whether the BGP
session is up is not checked - that needs the route server's looking glass, which the web UI
asks.

**Current, has left, left.** `member.current` reports three answers to "is the member still
here?", and they differ:

- `is_current` - joined on or before today, and the leave date, if any, not passed:
  `Customer::SQL_CUST_CURRENT`, which decides whether the member is in the switch, route server
  and IX-F exports - as `GET /member/{cust}` reports it. True through the leave date itself.
- `has_left` - a leave date is set, any, one in the future included (`Customer::hasLeft()`), as
  `GET /member/{cust}` reports it.
- `left` - the leave date is today or earlier: the member has left, as IXP Manager refuses its
  users' logins and as `duplicate_asn` reads it (see *An AS number in use*).

On its leave date a member has `left` and is still current; with a leave date ahead it
`has_left` and has not `left`. The check fails once the member has `left`, and warns while a
leave date lies ahead.

`is_current` takes today from the database - `CURRENT_DATE()`, in the time zone of the MySQL
session, as the exports do - and `left` from the application, in `app.timezone`, as the login
does. IXP Manager does not align the two time zones; where they differ, the two answers have a
different today for the hours between the two midnights. A join date therefore begins at 00:00
of the database's day: that is when the route server configuration and the scheduled IRRDB update
take the member in, and `eligible_since` and `changed_at` give that moment in `app.timezone`.

The checks call the logic IXP Manager decides these things with: the member's type, status and
dates through `Customer` and `GET /member/{cust}`'s `is_current`, the configuration of a
connection through the web UI's diagnostics, IRRDB filtering through the predicates the IRRDB
tasks apply, route server configuration through the selection it is generated from. Their
thresholds are configurable: `ixp_api.provisioning.readiness.snmp_max_age_minutes`
(`IXP_API_PROVISIONING_READINESS_SNMP_MAX_AGE_MINUTES`, default 60 - the hour after which the
web UI's port diagnostics call the stored state stale; the poll runs every five minutes) and
`ixp_api.provisioning.readiness.irrdb_max_age_hours`
(`IXP_API_PROVISIONING_READINESS_IRRDB_MAX_AGE_HOURS`, default 24 - the day after which the web
UI's IRRDB diagnostics call the data stale).

The answer costs a fixed number of queries, however many connections the member has - about
thirty - plus one for each VLAN and protocol in which it is a route server client with a route
server, and one where IRRDB data is expected but has never been fetched.

## Validation

The API form requests **extend the web ones** rather than restating their rules, so a rule
changed in the web request applies here automatically. Each adds a declared delta, and
`RulesParityTest` subtracts that delta and asserts the remainder is identical — divergence fails
a test rather than surfacing as a behavioural difference. Where the web validates inline, in a
controller, there is nothing to extend: the API restates those rules, and a parity test sends the
same payloads to the web and to the API and asserts that the same fields fail.

PATCH requests are completed with the record's current values before validation, so a change is
validated as the web edit form would validate the whole record. The completion is for
validation only: members, billing details, connections, physical interfaces and VLAN interfaces
write only the fields sent, so that a change another request made to a different field in the
meantime is not undone by values read before it. For members and billing details, what the rules
find wrong with a stored value which is not sent is ignored as well — see *Changing a member*.
Users, contacts and notes are not completed at all: their rules validate each field on its own,
so the API validates and writes only the fields sent, and a stored value from before the current
rules does not block a change to another field.

### Members

The customer delta covers fillable attributes the web request does not validate. Three are
worth naming: the columns are `dateleave`, `MD5Support` and `isReseller`. The web rules refer
to `dateleft` and `md5support`, which match nothing, and have no rule for `isReseller` at all,
so on the web all three values reach `Customer::create()` unvalidated. The web rules are left
alone; the API validates the names the schema actually uses.

`peeringdb_oauth` is in the customer delta: the web create and edit forms post it and the
column is fillable, but no web rule names it, so `validated()` would drop it. `duplicate_asn` is
in the delta too; like `isResold` it is no column and is never written (see *An AS number in use*).
`UpdateCustomer` adds nothing of its own — its rules and delta are `StoreCustomer`'s.

`datejoin` and `dateleave` are taken as `Y-m-d` only — in `POST /member`, `PATCH /member/{cust}`
and the `member` section of `POST /onboarding`. The web rule `date` also passes `24.11.2026` or
`11/24/2026`; such a value reaches the database as sent, and MySQL, which IXP Manager runs without
strict mode, stores a date it cannot read as `0000-00-00` — for a leave date, a member which has
left as far as every export is concerned. `dateleave` is checked by its delta rule
(`date_format:Y-m-d`); `datejoin` keeps the web rule, which the delta must not shadow, and is
checked after it.

The reseller is checked more closely than on the web, whose rule is `exists:cust,id` and whose
form offers resellers only. A `reseller` which is sent must be a member with `isReseller` set,
other than the member itself, and is accepted only with `isResold` true — otherwise `422`. On
`PATCH /member/{cust}` an `isResold` which is not sent stands for the member's current state, so
a resold member moves to another reseller with `{"reseller": 42}` alone. The web rules have no
rule for `reseller` on an associate member, and `Customer\Store` skips its reseller checks for
one; the API applies both to every type. An unknown reseller of an associate member is therefore
a `422` rather than a database error, and `{"type": 2, "isReseller": false}` cannot take the flag
from a reseller which still has resold members. The `member` section of `POST /onboarding` gets
the same checks, and stores the reseller of a resold associate member as `POST /member` does.

For an associate member (`type` 2) the web rules cover the common fields only — `name`, `type`,
`shortname`, `corpwww`, `datejoin`, `status` and `abbreviatedName` — and the API adds its delta.
`autsys`, `maxprefixes`, `maxprefixesv6`, `peeringemail`, `peeringmacro`, `peeringmacrov6`,
`peeringpolicy`, `irrdb`, `nocphone`, `noc24hphone`, `nocemail`, `nochours` and `nocwww` are not
validated for one, and since the API writes validated fields only, they would be dropped without
a word. They are refused instead: sent with a value which would not be stored, each is `422` — in
`POST /member`, `PATCH /member/{cust}` and the `member` section of `POST /onboarding`. On
creation `null` or an empty string is no value and is accepted. A PATCH may send the stored value
back unchanged — `null` or an empty string where nothing is stored. `null` or an empty string
against a stored value is a change, which would not be stored either, and is `422`. The web form,
which writes `$r->all()`, stores them for an associate member unvalidated.

`UpdateBillingRegistration` extends the web's `Customer\BillingInformation`; its delta is
`purchaseOrderRequired` (boolean), which the web form posts but no web rule validates — the
web writes `$r->all()`, this API only validated fields. `MemberRulesParityTest` holds it to the
web rules like the others, and also asserts that every validated field is written and every
written field is validated, fillable and readable back.

`GET /member` has no web request to extend: the admin list reads its filters unvalidated and
ignores what it does not recognise. `ListCustomers` validates them against the sets the web
uses.

`PATCH /member/{cust}/tag` has none either: the web tag form (`CustomerTagController::link()`)
validates nothing. `UpdateMemberTags` checks every id against `cust_tag` and refuses duplicates
and keys it does not know; `MemberTagTest` compares the rows the web form and the API write.

### Contacts

The web validates contacts inline, in `ContactController::checkForm()`, so there is no web form
request to extend. `StoreContact` reproduces those rules — the superuser branch, which requires
`custid` — and adds `roles` as its delta; `UpdateContact` applies the same rules to the fields a
PATCH sends. `ContactParityTest` holds the copy to the original: it captures the rules
`checkForm()` hands to the validator and compares them with the copy, so a change to the web
rules fails a test; it sends the same invalid payloads to the web form and to the API and asserts
that the same fields fail; and it compares the rows and group links both entry points leave
behind.

### Notes

The web UI validates notes only in the browser: its dialog requires a title and a text, and
`CustomerNotesController` stores whatever reaches it - an empty title ends on the `NOT NULL`
column. `StoreNote` states what the dialog and the table require: `title` required, a string of at
most 255 characters (the column is `varchar(255)`, and strict mode is off, so a longer title would
be cut silently); `note` required, a string; `private` a boolean. `UpdateNote` applies the same
rules to the fields a PATCH sends. `NoteParityTest` creates, changes and deletes notes through the
web endpoints and through this API and compares the rows and the events.

### Users

`POST /member/{cust}/user` extends the web's `User\Store` and adds `enabled`, `existing_email`
and `send_welcome_email`; its refusal of superuser privileges (see *Superusers*) is an after-hook
next to the web's, not a changed rule, as in the link requests and the onboarding order.
`PATCH /user/{u}` extends the web edit request (`User\Update`) and adds `enabled` as well.
`DELETE /user/{u}` extends the web delete request and adds `all_members`. The web request for
linking a user (`User\CustomerToUser\Store`) is `final`, so the API delegates to it rather than
extending it: its rules are evaluated against the API request, with `privs` declared as an
override and `send_welcome_email` as its delta. An onboarding order which links a user takes the
same rules, with `user.id` for the route's user. The web validates privilege changes inline in
the controller, so the API reproduces those checks and `UserRulesParityTest` sends the same
values to the web route and to the API and compares what each refuses. The same test compares the
rules of the edit, delete and link requests with the web's, as `RulesParityTest` does for user
creation, members and connections.

### Connections and physical interfaces

For a new connection, `ipv4address` / `ipv6address` are replaced rather than added to, since they
must also accept `"auto"`. Only the address *type* is relaxed - the wizard's conditional
requirement stays, so an enabled address family still demands an address. `ipv4hostname` /
`ipv6hostname` are the wizard's rule with `bail` in front: without it a hostname which is not a
string would reach `IdnValidate`, whose `idn_to_ascii()` throws a `TypeError` - a `500` instead of a
`422`, for `POST /member/{cust}/connection` and the connection section of `POST /onboarding`
alike. `RulesParityTest` holds the override to exactly the wizard rule plus `bail`. The MD5
secrets are the wizard's rule plus the check described for VLAN interfaces below. The delta adds
the fields the wizard has no form control for: `name`, `description`, `mtu`, `lag_framing`,
`fastlacp` and `busyhost`. `name`, `description` and `mtu` take the rules of the web's virtual
interface form - an MTU from 1 to 64000 - which `PATCH /connection/{vi}` validates the whole
record against; a connection created with an MTU outside them could not be changed by any later
`PATCH`. `ignore_member_state` is in the delta too; it is not a column, but the caller's
permission to connect a member which is an associate, has left or is suspended.

`PATCH /connection/{vi}` uses `UpdateConnection`, which extends the request of the web edit form
of a virtual interface (`StoreVirtualInterface`). Its delta is `trunk`, `lag_framing` and
`fastlacp`: the form posts them, but its request never validates them, so on the web they reach
the model unchecked. `custid`, which those rules require, is always the connection's own.

The physical interface endpoints use `StorePhysicalInterface`, which extends the web request of
the same name, with `UpdatePhysicalInterface` and `MovePhysicalInterface` extending it in turn,
so all three validate a port alike. The delta is `autoneg`. The fanout fields are removed before
validation, because the inherited rules switch on `fanout`.

`InterfaceParityTest` holds the requests to the web rules plus the declared delta, and sends the
same invalid payloads to the web routes and to the API to check that the same fields fail. It
also checks that the web and the API refuse the same connection changes - a channel group removed
from a LAG with several ports, a channel group in use on the switch - and the removal of an
interface in a core link.

### VLAN interfaces and MAC addresses

The VLAN interface requests extend the web's `StoreVlanInterface`, which serves the web's create
and edit forms alike. The delta is empty: the web rules cover every field, and
`virtualinterfaceid` — a hidden field there — comes from the route here. Six rules are replaced,
each checked by `VlanInterfaceRulesParityTest`:

- `ipv4address` / `ipv6address`, to accept `"auto"`, as for connections — the conditional
  `required` stays.
- `ipv4hostname` / `ipv6hostname`: the web rule with `bail` in front, and nothing else. Without
  it a hostname which is not a string reaches `IdnValidate`, whose `idn_to_ascii()` throws a
  `TypeError` — `"ipv4hostname": ["x"]` is a `500` on the web. `POST /member/{cust}/connection`
  takes the same `bail` (see above).
- `ipv4bgpmd5secret` / `ipv6bgpmd5secret`: the web rule, and on top of it 1 to 80 printable
  ASCII characters other than space, `"` and `\`. The route server, route collector and AS112
  configurations write the secret into a quoted string as it is: a quote, a backslash or a line
  break ends the string early, and the configuration of the whole VLAN fails to parse - or
  carries what followed. A TCP MD5 key has at most 80 bytes; a longer secret is a session which
  never comes up. `POST /member/{cust}/connection` and the connection of `POST /onboarding` check
  their secrets the same way. `PATCH` checks a secret it is sent; a stored one it is not sent -
  from the web UI, say, which does not check - is left as it is and does not block the change.

`VlanInterfaceRulesParityTest` also fails when a field is added to the web edit form, so that
whether `PATCH` takes it is decided rather than forgotten.

The MAC endpoint has no web form request to extend — the web controller checks inline
(`Api\V4\Layer2AddressController::store()`). `StoreMacAddress` restates those checks as rules
and `MacAddressRulesParityTest` sends the same MACs to both and compares the verdicts. A `mac`
which is not a string is a `500` on the web; here it is a `422`.

Neither the web rules nor these range-check the max prefixes: a negative value is stored as `0`
by MySQL (IXP Manager does not run it in strict mode), which the router configuration reads as
"no interface limit, use the member's". Send `null` to say that.

### IRRDB sources

The payload is validated as the web form validates it: `host` required, a host name of at most
255 characters; `source` required, at most 255. The web UI validates these inline in its
controller, so there is no form request to extend; `IrrdbSourceTest` instead sends the same
invalid payloads to the web form and to the API and asserts that the same fields fail. Two
differences, both deliberate: `notes` is validated (`nullable|string`; the web form stores it
unchecked), and a `host` that is not a string is a `422` - the web form's host-name check hands
it to `idn_to_ascii()`, which turns an array into a 500.

### Text the database cannot store

Most tables of IXP Manager date from its v5 schema, which creates them in `utf8`; two of them,
`company_billing_detail` and `company_registration_detail`, are `latin1`, with the columns later
migrations added. MySQL reads `utf8` as the three-byte `utf8mb3`, which holds the Basic
Multilingual Plane only: no emoji, no CJK ideographs of extension B, no mathematical letters and
digits pasted from a word processor. MariaDB does the same where its `old_mode` contains
`UTF8_IS_UTF8MB3` - the default of many releases since 10.6; `SELECT @@old_mode` tells - and
reads `utf8` as `utf8mb4` without it. `latin1` is Windows-1252 on both. The tables Laravel's
migrations created - `log`, the webhook tables, `provisioning_references` - are `utf8mb4`.

Unchecked, such text ends differently by database. MySQL 8 refuses a statement with a character
its column cannot hold - error 3988, whatever the `sql_mode`, as the parameters of the prepared
statements are converted to the column's character set - which would be a `500`: a caller
retrying on `5xx` would send it again and again, and the log would get the statement with all its
values, BGP MD5 secrets and password hashes included. MariaDB outside strict mode, as IXP Manager
connects, stores `?` for it and reports success.

So every write request checks its text fields against the character sets of the columns they go
to - once the request is authorised, and before any rule runs, so before a `unique` or `exists`
compares the text with a column which cannot hold it. Text a column cannot store is `422`, every
such field named with the column, its character set and the characters as code points:

```json
{
  "message": "The database of this installation cannot store characters sent in title, note. Nothing was created.",
  "reason": "unsupported_characters",
  "errors": {
    "title": [ "The title contains characters the database cannot store in cust_notes.title (utf8mb3): U+1F680. Characters outside the Basic Multilingual Plane, such as emoji, are not supported by this installation." ],
    "note": [ "The note contains characters the database cannot store in cust_notes.note (utf8mb3): U+1F680, U+1F6F0. Characters outside the Basic Multilingual Plane, such as emoji, are not supported by this installation." ]
  }
}
```

Nothing has been looked up, locked or written then, and an onboarding order records no
reference: sent again with the text corrected, under the same reference, it is a new order.
What else is wrong with the request is reported once the text is fixed. Text which is not valid
UTF-8 is refused for every column. Which text is refused is the installation's, not the API's: the
character sets are read from `information_schema` - one query for the whole database, kept in the
cache for ten minutes and forgotten after `php artisan migrate` - so a column converted to
`utf8mb4` takes emoji at once. After converting a table by hand, run `php artisan cache:clear`,
or allow ten minutes.

- `POST /member` and the `member` section of `POST /onboarding` copy the name to the registered
  name of the new member, which is `latin1`: a member named `Łódź IX` is refused there, on
  `name`. A change of the name with `PATCH /member/{cust}` is not copied, and taken.
- Should such text reach the database all the same, on a path the check does not know, the
  database's refusal is answered with the same `422`, naming the fields of the request with
  characters outside the Basic Multilingual Plane, or else outside `latin1` - the database does
  not say which column refused. Every write of this API runs in a transaction, rolled back by
  then. Where no field of the request explains the refusal - text the write took from elsewhere -
  it stays a `500`. Either way the log gets a line with the route and the fields, and neither the
  statement nor its values. MariaDB outside strict mode refuses nothing: there only the check
  keeps `?` out of the database.
- The SNMP poll of a switch writes the switch's text, not the caller's: see *Discovering switch
  ports (SNMP)*, `503` with `reason: unsupported_characters`.
- The filters of the lists - `q` and `shortname` of `GET /member`, `q`, `username` and `email` of
  `GET /user` - are not checked. What such a term matches in a `utf8mb3` column, and whether
  MySQL 8 refuses the query instead, has not been verified.
- The web UI does not check: depending on the database it refuses such text with an error, or
  stores `?`.

**For operators: the lasting fix is converting the tables to `utf8mb4`** - with
`ALTER TABLE ... CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci`, table by table,
after a backup and in a maintenance window, then `php artisan cache:clear`. The API then takes
such text without a change of code, and the web UI stores it as well. That collation is the
connection's and that of the tables Laravel created, so comparisons across tables keep working;
under it all characters outside the Basic Multilingual Plane compare as equal, for a `unique`
index as well. An index over several long text columns can exceed the 3072 bytes InnoDB allows
for one: the `ALTER` then fails and changes nothing.

## Concurrency

Address allocation takes a row lock inside the request's transaction. Switch port assignment is
checked before anything is written, and the write happens in the same transaction.

Neither check can see a competing order which has not committed yet, so two orders for the same
port or the same address can both pass them. The unique indexes on
`physicalinterface.switchportid` and `vlaninterface.ipv4addressid` / `ipv6addressid` then refuse
whichever loses. Every endpoint which takes a port or an address answers that with `409` and
rolls back everything — `/member/{cust}/connection` and `/onboarding` alike, and adding or moving
a physical interface. A retry will normally produce a `422` naming the resource that is now
taken.

**Connections and physical interfaces.** Channel groups must be unique per switch, and nothing in
the schema enforces that. Two requests for connections on one switch could otherwise pick or
check the same number, neither seeing the other's uncommitted write. Every write of a connection
or a physical interface therefore runs in one transaction which first locks the rows of the
switches involved, then the connection's row. Creating a connection -
`POST /member/{cust}/connection` and the connection of `POST /onboarding` - locks the switch of
its port before it reads or writes anything else. The same lock means two removals cannot each
take one of a connection's last two ports. `DELETE /connection/{vi}` takes the locks too, and
reads what to remove under them: a port or VLAN interface which a request it waited for added is
removed with the others, rather than by the foreign keys' cascade without any record of it. Which
switches to lock is read before the transaction; if a request this one waited for has moved a
port of the connection to a switch not locked, or to another switch than a new port's - a LAG
across two switches - the answer is `409` and nothing is written: retry the request. The same
goes for a VLAN interface of another infrastructure than a new or moved port's, which such a
request added to a connection without one.

**VLAN interfaces and MAC addresses.** Every write takes its locks in one order — the connection,
the interface, the VLAN, then the addresses — so that two of them queue rather than deadlock, and
takes them before its first plain read: under MySQL's REPEATABLE READ that read fixes the
snapshot every later check sees, which must include what a request it waited for committed.
Creating a connection locks the VLAN right after the switch, for the same reason: two orders in
one VLAN queue, and the second allocates from the addresses the first left free. The checks made
during validation (one interface per VLAN, a MAC unique within a VLAN) are repeated under those
locks, and so is the infrastructure of the connection's ports; a request which lost a race to
another one gets `409`, as does one whose change another request made impossible in between (an
address gone, say), and nothing is written. A MAC's uniqueness within a VLAN exists only in that
check — the schema enforces uniqueness per interface — so every MAC write locks the VLAN row and
checks again before it inserts. Removing a connection with `DELETE /connection/{vi}` locks its
VLAN interfaces, after the connection, before it deletes their MACs; the offboarding locks the
VLAN interfaces of all the member's connections, after the connections, before it deletes any MAC.

**Contacts.** Group limits are checked under a row lock on the member — on a PATCH, the contact
and the member it ends up with — so two requests through this API cannot both take the last place
in a group. The web UI takes no lock: a group link it adds at the same moment can collide with
one this API adds, which is what a `409` from the contact endpoints means.

**Notes.** `PATCH` and `DELETE /note/{cn}` read the note again under a row lock before they
write, so two requests through this API for one note queue: a change after a delete, and the
second of two deletes, is a `404`. The web UI takes no lock; its save overwrites the whole note.

**Member tags.** `PATCH /member/{cust}/tag` locks the member's row before it reads the member's
tags, so two requests for one member queue: with `tags` the later one wins as a whole, with `add`
and `remove` neither loses a change. The tags it adds are read with a shared lock, so a tag
deleted in the web UI after validation found it is a `422` rather than a database error. The web
UI takes no lock: a tag it sets on the same member at the same moment collides with the one this
API inserts, which is what a `409` from this endpoint means.

**Members.** A shortname taken by another request between validation and write is a `409` from
`POST /member`, and nothing is created - the uniqueness check cannot see a member which has not
been committed yet, so two requests for the same shortname both pass it, and the unique index
refuses whichever writes second. That request may have been an earlier attempt of the same one -
a retry after a timeout - so the message sends the caller to `GET /member?shortname=` before it
chooses another shortname, as `POST /onboarding` does for an order without a reference.
`PATCH /member/{cust}` answers a new shortname another request gave another member in the
meantime with `409` too, and changes nothing.

**Users.** Deleting a user and removing a link lock the user's row, then the user's links, and
decide on what they find under those locks: two requests cannot each remove one of the last two
links, a second delete of the same user is a `404`, and a user made a superuser in the meantime is
refused. A username taken by another request between validation and write is a `409` from
`POST /member/{cust}/user` and `PATCH /user/{u}`, and nothing is written - the uniqueness check
cannot see a user which has not been committed yet, so two requests for the same username both
pass it, and the unique index refuses whichever writes second. A link made by another request in
the meantime is a `409` from `POST /member/{cust}/user/{u}`. An onboarding order which links an
existing user locks the user's row before it writes the link - after the switch and the VLAN of
its connection - so that a deletion of that user waits for the order or the order for it; a user
deleted in the meantime is a `422`, and nothing of the order is created.

**AS numbers.** Where `duplicate_asn` is `allow_if_left` or `refuse`, creating a member -
`POST /member` and the member of `POST /onboarding` - checks for other members with its AS number
and creates it under a named database lock per AS number (`GET_LOCK`,
`ixpm_provisioning_asn_<asn>_<hash>`, `<hash>` being the first 16 hex digits of the SHA-1 of the
database name, so that installations sharing a database server do not wait for each other); so
does `PATCH /member/{cust}` for another AS number or a member coming back. The lock is taken
before the transaction begins and released after it has committed, so the second of two requests
for one AS number waits and then sees the first one's member. A row lock would not do:
`cust.autsys` has no index, so a locking read would lock every member and wait for every
transaction which holds one, the IRRDB updates among them. A request which waits longer
than five seconds is refused with `409` (`asn_locked`). Two repeats of one onboarding order which
race each other are told apart by their reference: the second finds the first's member, and is
answered with the first one's result. The web UI does not take the lock, and a named lock holds
on one database server: on a cluster with several writing nodes, requests on different nodes do
not wait for each other.

**Address pools.** `POST /vlan/{vlan}/address` locks the VLAN row before it reads the pool, as
every request which allocates `"auto"` in the VLAN does, so the two queue. An address the web UI
adds at the same moment - it takes no lock - reaches the unique key first: `409` with
`reason: concurrent_insert`, and nothing added.

**IRRDB sources.** `POST /irrdb-source` looks the source up with a locking read in the same
transaction as the insert, so under MySQL's default isolation level (REPEATABLE READ) the second
of two simultaneous requests for the same new source waits for the first and then finds its row.

**IRRDB refreshes.** The scheduled `irrdb:update-prefix-db` and `irrdb:update-asn-db`, the web
UI's update button and `POST /member/{cust}/irrdb/refresh` share one lock per member and kind of
data (prefixes, ASNs), so that two updates of the same data do not run at once and trip over
each other's inserts. The scheduled update skips a member whose data is being updated, with a
warning, and catches up at its next run. A refresh through this API takes the locks before it
is queued and holds them until it has ended, so a refresh while the scheduled update is at the
member is a `409`. It also takes a lock of its own per member, whatever type it refreshes, so a
second refresh through this API - of the same type or the other one - is a `409` as well, and
the member's record of its latest refresh has one writer at a time. The locks are cache locks -
they have to hold across the web server, the scheduler and a queue worker - and expire after an
hour should the process holding them die. That needs a cache which can lock across processes: a
`file` cache works on one server (the web server and the scheduler both need to write to its
directory), `redis` or `memcached` across several; without one the refresh is a `503`.

**SNMP polls.** `POST /switch/{switch}/snmp-poll` holds a named database lock per switch
(`GET_LOCK`, `ixpm_snmp_poll_<id>_<hash>`, `<hash>` the first 16 hex digits of the SHA-1 of the
database name, as for AS numbers) while it polls: a second poll of the same switch through this
API is refused at once with `409` (`reason: poll_in_progress`) rather than kept waiting for the
switch; polls of different switches run side by side. It holds no row lock: each port is saved
in turn, outside a transaction, so that nothing waits for the switch. The scheduled
`switch:snmp-poll` and the web UI's poll take no lock. Where one of them polls the same switch
at the same moment, both write the same ports from what the switch answered each - and an
interface new to both can be added twice; the next poll through this API reports the second port
among `duplicates`.

**Offboarding.** An offboarding locks the member's row first, then its connections in id order. A
second offboarding of the same member waits, and then finds nothing left to do. A connection
ordered for the member at the same moment waits for the offboarding as well - its insert takes a
shared lock on the member's row for the foreign key - and is created after it: it is not torn
down, and the member then has a connection again. A deadlock is retried, from a fresh read of
everything.

The teardown - the offboarding's and `DELETE /connection/{vi}`'s, and the removal of a single port
with `DELETE /physical-interface/{pi}` - also writes rows of another member when a reseller fanout
link is involved: it clears the link on the resold member's interface, or makes the reseller's
fanout port a peering port. Those rows are locked and read under the lock before they are written,
so that a change another request made to them in the meantime - the interface linked to another
fanout port, the fanout interface moved to another port - is seen rather than overwritten. The
interface being removed is read under a lock too: one the web UI removed in the meantime is
skipped - `DELETE /physical-interface/{pi}` answers `404` -, and the other end of its link left as
it is. Both ends of a link take these locks in the same order, the resold member's interface
first, so that taking down a reseller and a member it resells at the same moment queues rather
than deadlocks.

## What is deliberately absent

- **No endpoint reserves an address on its own.** An address held by nothing but a promise
  leaks if the caller then fails. Allocation happens inside the connection transaction, where
  it either sticks or is rolled back with everything else.
- **`"auto"` knows the pool, not what surrounds it.** It does not skip the peering addresses of
  the routers configured in IXP Manager - route servers, collectors, AS112 - nor an address an
  interface holds in another VLAN with the same subnet, a quarantine VLAN say, which the web UI
  warns about; it follows no address scheme, and it cannot be limited to a range per request.
  Set such addresses aside with `IXP_API_PROVISIONING_AUTO_IP_EXCLUDE`, or name addresses
  explicitly. An explicit address is not checked against other VLANs either.
- **No deletion of members, and no suspension with an exact restore.**
  `POST /member/{cust}/offboard` closes a member and releases its ports, addresses and MACs; it
  deletes neither the member nor its users. Hard deletion (`CustomerAggregator::deleteObject()`)
  is for members created by mistake and stays in the web UI. A suspension which can be undone
  exactly needs somewhere to record what each field held before; there is no such place in the
  schema today.
- **No `"auto"` MD5 secret.** The web form generates one in the browser; an API that generated one
  would have to return it, and secrets are never returned. The caller generates the secret it
  hands to the member.
- **No duplicate endpoint for VLAN interfaces.** The web's "duplicate VLAN interface" is
  `POST /connection/{vi}/vlan-interface` plus `POST /vlan-interface/{vli}/mac` here — or, to move
  rather than copy, `PATCH` with `vlanid`.
- **No queue for the welcome email.** It is sent while the request runs, so that
  `welcome_email` can say what became of it and nothing depends on a queue worker. A mail server
  which keeps it waiting keeps the answer waiting; a caller which cannot wait creates the user
  with `send_welcome_email: false` and sends it with `POST /user/{u}/welcome-email` and
  `{"resend": false}`. Neither is there a setting which leaves the mail out for
  every user: that is decided per request.
- **No unique AS number.** `duplicate_asn` refuses a duplicate on request; nothing in the schema
  does. IXP Manager allows duplicates, installations hold some, and the web UI creates them
  without asking.
- **No endpoint to bring a member back.** It is a `PATCH` of the leave date and the status,
  after the users and contacts have been reviewed - a decision per member which no single call
  should take (see *A member who comes back*).
- **Reference data is not changed here.** No endpoint changes a VLAN, a switch, a facility, a
  rack, a vendor, a member tag or a patch panel, and an IRRDB source can be found or created but
  not changed or deleted; those remain web UI operations. Tags are set on members, never created
  on the way. A VLAN's address pool can be extended (`POST /vlan/{vlan}/address`); removing
  addresses from it stays in the web UI. The SNMP poll of a switch
  (`POST /switch/{switch}/snmp-poll`) writes what the scheduled poll writes - the switch's
  platform details and its ports, new ones included - and nothing else: a port's type and state
  and the switch's settings stay with the web UI.
- **No tags in `POST /member` or `POST /onboarding`.** A new member's tags are set afterwards
  with `PATCH /member/{cust}/tag`, which can be repeated without harm.
- **No rewrite of older change log rows.** The password hashes and app password salts which rows
  of the `log` table written by an older IXP Manager hold stay there until an operator removes
  them, or until the scheduled `utils:expunge-logs` deletes the rows six months after they were
  written; no migration rewrites the table (see *Password hashes in older change log rows*).
- **No cross-connect is allocated, changed or ceased, and no LoA is issued.** The patch panel
  endpoints only read; allocating a port to a member, its state changes and the LoA stay in the
  web UI, which also sends the emails that go with them. Which port suits an order is the
  caller's choice: the API lists what is there and applies no rule of preference.
- **No list of a member's IRRDB entries.** `GET /member/{cust}/irrdb` counts the prefixes and
  ASNs stored for a member, but does not list them - a member can have hundreds of thousands.
  The web UI lists them. For the same reason a refresh reports how many entries it added and
  removed, not which.
- **No refresh of every member's IRRDB data, and no history of refreshes.** The scheduled
  update refreshes every member; `POST /member/{cust}/irrdb/refresh` is for the one whose
  macro, AS number, source or filtering has just changed, and is limited per member. Only a
  member's latest refresh is reported, for a week.
- **No IRRDB refresh as part of another request.** `PATCH /member/{cust}` and `POST /onboarding`
  do not refresh the member's IRRDB data - they stay quick and transactional, and an IRRDB
  query can take minutes. The caller sends the refresh after them.
- **No rendered notes, and no notes across members.** A note's text is the Markdown stored; the
  HTML the web UI shows is its own rendering. Notes are listed per member, without paging - to
  follow the notes of every member, a caller uses the webhooks (`note.*`).
- **No author of a note, and no notes moved.** `cust_notes` records no author; who wrote a note
  is in the emails, in the `log` table and in the webhooks' `actor`. A note belongs to its member
  for good: to move it, create it at the other member and delete it.
- **No watching and no read status of notes, and no way to leave the email out.** Which notes a
  user watches and has read are that person's preferences, kept in the web UI. The emails go
  out as the installation's settings say, whoever writes the note.
- **No SNMP poll of every switch, nor of an inactive one, and no removal of a port the switch no
  longer reports.** The scheduled `switch:snmp-poll` polls every active switch every five
  minutes; `POST /switch/{switch}/snmp-poll` is for the one which has just been given a new
  interface. A switch which is not active, or not to be polled, is refused, as the scheduled
  poll leaves it out. A port the switch no longer reports is listed in `missing` and left in the
  database, as by every poll; taking it out of service, or deleting it, is the web UI's.
- **No rules on what a poll may write.** A poll which finds the interfaces renumbered, or no
  interface at all, writes what it found - as the scheduled poll would five minutes later all
  the same. It names such findings in `warnings` rather than refusing; whether a connection has
  to move to another port is decided by somebody who has looked.
- **No live check of a member's readiness.** `GET /member/{cust}/readiness` reads the database:
  it does not poll a switch port, ping an address or ask a route server about a session - the
  web UI's diagnostics do that, for a person to read. What it knows of a port is what the
  scheduled SNMP poll stored last, of a route server what its update script reported.
- **No event when a member becomes ready.** The verdict is worked out when it is asked for, and
  not stored; nothing records when it changed, and no webhook reports it. A caller asks again.

## Webhooks

The other direction - IXP Manager telling the ordering system about changes, whoever made them,
including staff and member users in the web UI - is described in
[provisioning-webhooks.md](provisioning-webhooks.md). It is off by default
(`IXP_WEBHOOKS_ENABLED`) and needs `php artisan migrate` for its three tables.

## Machine-readable specification

`docs/provisioning-api.openapi.yaml` — OpenAPI 3.1, hand written, no generator package and no
build step. 49 paths with 75 operations, 118 schemas, every field derived from the controllers,
the presenters and the merged validation rules rather than from this prose. Its tags follow the
sections above.

Worth knowing when reading it: a taken or unusable switch port, and an address outside the pool
or already assigned, answer `422`, not `409` — they are found before anything is written. `409`
arises from two kinds of cause, and the `409` response of each operation says which apply:

- **A race lost to another request**, refused by a unique index or by a check repeated under a
  lock: a port or an address at `/member/{cust}/connection` and `/onboarding` (where the
  shortname and the username can be taken too, and the message names which), adding or moving a
  physical interface and the VLAN interface endpoints; a duplicate VLAN interface or MAC; a
  contact group link (no `reason`) or a member tag (`reason: concurrent_change`, at
  `PATCH /member/{cust}/tag`) written by the web UI at the same moment; a shortname at
  `POST /member` and `PATCH /member/{cust}`, a username or a member link taken in the meantime;
  another request for the same AS number which held its lock for too long (`reason: asn_locked`,
  at `POST /member`, `/onboarding` and `PATCH /member/{cust}`); an
  address added to a pool by the web UI at the same moment (`reason: concurrent_insert`); an
  IRRDB refresh of a member whose data another process is updating already
  (`reason: update_in_progress`), or which has a refresh through this API queued or running
  (`reason: refresh_running`); an SNMP poll of a switch which another request through this API is
  polling (`reason: poll_in_progress`).
- **The state of a record refusing the change**: a reused onboarding reference whose member has
  since been deleted, or which another order or another user's key recorded
  (`reason: reference_conflict`); a connection of a core bundle (`DELETE` and
  `PATCH /connection/{vi}`, adding a port or a VLAN interface); the LAG rules of a connection;
  the last physical interface or the last VLAN interface of a connection; an interface on a
  fanout port or in a core link; a user's last member link, or a link which exists already; an
  address which has an account already, under `existing_email: refuse`
  (`POST /member/{cust}/user`, and `user.existing_email` at `/onboarding`; the body carries
  `user_ids`); a user of several members deleted without `all_members=1` (`DELETE /user/{u}`; the
  body carries `member_ids`); while the API does not manage superusers, any change to a user who
  holds superuser privileges on any member (`PATCH` and `DELETE /user/{u}`, its welcome email,
  `POST`, `PATCH` and `DELETE /member/{cust}/user/{u}`; no `reason`) and linking one by an
  onboarding order (`reason: superuser`); an AS number which other members hold, under
  `duplicate_asn` (`reason: asn_in_use`, at `POST /member`, `/onboarding` and
  `PATCH /member/{cust}`); billing managed by a reseller; a welcome email to a disabled user or
  one without an address, or with an address no mail can be sent to; an internal member, or a
  connection of the member in a core bundle, at `POST /member/{cust}/offboard`; addresses a pool
  holds already, without `skip` (`reason: addresses_exist`); a member without an IRRDB source
  (`reason: no_irrdb_source`) or IRRDB filtering (`reason: not_rs_filtered`) at
  `POST /member/{cust}/irrdb/refresh`; a switch which is not active (`reason: switch_inactive`),
  not to be polled (`polling_disabled`), or without hostname (`no_hostname`) or SNMP community
  (`no_community`) at `POST /switch/{switch}/snmp-poll`; and anything which would lock the API key
  out.
