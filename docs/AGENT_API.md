# Hub Agent API (v1)

JSON API that lets Claude (Cowork / Claude Code / scheduled tasks) run the booking
workflow — new request → copy standard program → Confirm Safari → booking email —
without driving the web UI.

- **Endpoint:** `https://hub.savannahexplorers.com/api/agent/index.php?action=<name>`
- **Code:** `modules/leads/agent_api.php` (thin) → `modules/leads/includes/booking_service.php`
  (the same functions `request_add.php`, `request_view.php` Copy Programs and
  `backoffice.php` Confirm Safari use).
- GET actions take query parameters; POST actions take a JSON body.

## Setup (server, once)

1. Generate a key: `openssl rand -hex 32`.
2. In the **server-only** root `includes/config.php` add:
   ```php
   define('AGENT_API_KEY',  '<the key>');
   define('AGENT_API_USER', 'claude_agent');   // Hub username the key acts as
   ```
3. In Hub → Admin → Users create user `claude_agent` (active, role `manager`,
   agent = the agent new requests should default to, e.g. Roberto).
4. Optional: run `migrations/060_agent_api.sql` (the audit table is otherwise created on first call).

## Security

| Rule | How |
|---|---|
| Auth | Header `X-Agent-Key: <AGENT_API_KEY>` (constant-time compare). |
| Identity | Calls act as `AGENT_API_USER`; it must exist and be active. |
| HTTPS only | Plain HTTP → 403. |
| Rate limit | 60 calls/min → 429. |
| Audit | Every call (including failures and dry-runs) → `agent_audit_log` (action, request_id, user, HTTP code, dry_run, payload, result, IP). |
| Dry-run by default | `update_request`, `confirm_booking`, `send_booking_email`, `rollback_booking`, `rename_folder`, `reopen_cancelled`, `import_group_folder`, `move_group_folder`, `set_request_status`, `reassign_request`, `pipeline_move`, `cancel_invoice_payment`, `cancel_invoice`, `restore_invoice`, `update_folder_status`, `import_zoho_invoice`, `create_invoice`, `update_invoice`, `send_invoice_email`, `memo_delete`, `create_agency`, `update_agency`, `save_agency_contact`, `delete_agency_contact`, `mail_send`, `mail_move`, `ck_request_check`, `ck_set_owners`, `ck_findings_upsert`, `followup_scan`, `followup_update`, `followup_upsert`, `staff_mail_save_eml`, `staff_mail_reply`, `drafts_cleanup`, `folder_ids_backfill`, `folders_orphans` (memo), `archive_cancelled`, `set_commission_split`, `commission_backfill`, `incoming_seller_rules`, `server_file_to_dropbox` and `server_file_delete` (among others) do nothing unless the body has `"confirm": true`. |
| No deletes | No delete endpoint (mail included), except `memo_delete`, which is soft (`deleted_at`, the row stays), and `server_file_delete` (a server backup already verified in Dropbox, for good). Undo a confirm with `rollback_booking` (or BackOffice → Rollback). |
| Mailbox | The key also reads `info@` (`mail_*`): keep `api.txt` as private as the mailbox password. |

**Server firewall (Mod_Security) — always send `User-Agent: Mozilla/5.0 (compatible; SavannahHubAgent/1.0)`.**
BlueHost's firewall scores requests: the default `curl/…` or `Python-urllib/…` user agent from a cloud IP starts with a
high score, and then even plain calls (`iti_lodges&q=Mdonya`) can cross the threshold and get HTTP 406, seemingly at
random (access log, 4 Oct 2026: 9 of ~110 curl calls blocked, 0 of the calls with the agent user agent). Many 406 in a
row can block the IP for a few minutes. With curl: `-A "Mozilla/5.0 (compatible; SavannahHubAgent/1.0)"`
(the examples write it as `-A "$UA"` with `UA="Mozilla/5.0 (compatible; SavannahHubAgent/1.0)"`).
If a call is still blocked: send JSON with `\uXXXX` escapes (`ensure_ascii`), or wrap the body as
`{"b64": "<base64 of the UTF-8 JSON>"}` (GET: `&b64=<base64 of a JSON object of the parameters>`), wait a minute, retry once.

Responses: `{"ok": true, …}` or `{"ok": false, "error": "…", …}` with a matching HTTP code
(400 bad input, 403 auth, 404 not found, 409 duplicate / blocked, 422 partial, 429 rate, 5xx server/Dropbox).
Hub database down → **503** `{"ok": false, "error": "database unavailable"}` (since 9 Oct 2026; before, an HTML
text): an outage, not a bad call — wait and retry, don't change the request.

## Actions

### `find_requests` (GET)
Filters (at least one): `q` (name / folder / email substring), `status` (one value or several
comma-separated, e.g. `Quoted,Hot-Quoted`), `agent` (agent id, agent name, or Hub username such as
`rdesibi`; two agents are called Roberto: 14 = Roberto De Sibi, the other is Roberto Capri — prefer the id
or the username), `channel` (`agency`|`direct`|`sb`|`other`), `year` (received). `limit` ≤ 100.
Use it as the duplicate check before `create_request`.

Each row also has `channel`, `agency_id`, `agency_name`, `last_activity_at` (latest timeline event,
summary or note) and `has_summary` — see [Request timeline](#request-timeline). Every request shape (`request`
in other answers too) carries `dropbox_path` and `dropbox_id` (the folder's Dropbox id, see
[Folder link by Dropbox id](#folder-link-by-dropbox-id); `null` until stored).
`channel` / `agency_id` are stored since Oct 2026 (migration 067); older rows were filled from the
folder name only where it is conclusive (`-Drct`, `-SB`, or a known agency short name), so on the
rest they are `null` and a `channel` filter does not match them.
Every request shape also carries `provisional` (bool, since 6 Dec 2026): a **provisional booking** — status Booked with its folder tagged
`_PROVISIONAL` (or a GRP member with no payment tag of its own in a `_PROVISIONAL` group), or status `Provisional` (set by the Hub's
rename / Back-office) unless `_CANCELLED`. Rooms held, not confirmed by the client: **not sold** — never count it in sales figures
(see [`sales_report`](#sales_report-get)).

```bash
curl -sH "$H" "$U?action=find_requests&status=Quoted,Hot-Quoted&agent=rdesibi&channel=agency"
```

### `list_agencies` (GET)
`q` → `[{id, name, short_name, type, active, address, email, price_level {level, markup, label}, contacts[]}]` (inactive agencies included);
`price_level.level` = `rack` | `sto` (default) | `stospec` | `custom` (`markup` = fraction, e.g. 0.15) — the level to quote this agency at;
`contacts[]` = `{id, agency_id, name, role, email, phone, primary, notes}`, primary first.
Commercial referrer (since 27 Nov 2026, see [Commercial referrers](#commercial-referrers-and-commissions)): `referrer_split {split[], label, source
agency|type, warning}` = the agency default (`source: type` = not stored yet, from `type`); `needs_contact` (more than one contact and
some with their own referrer → requests need the consultant); each contact adds `referrer_split` (`null` = agency default, `[]` = none),
`referrer_label`, `referrer_from`, `referrer_note`, `confirmed_bookings`, `first_booking`, `bookings_before_cutoff` (bookings before
`COMM_NEW_CONSULTANT_CUTOFF`, 0 = a "new" consultant).
`iti_terms` (30 Nov 2026) = the agency's own T&C for its programs `{id, name, active}`, `null` = default STANDARD AGENTS (see `update_agency`).

### `create_agency` (POST)
Adds an agency, same as Agencies → Add in the Hub (`agency_create()` in `includes/agency_service.php`, also used by
the ➕ Add Agency button and the Java BackOffice). **Dry-run unless `"confirm": true`.**
`name`*, `short_name` (default: the name in CamelCase, "eko spostamenti" → `EkoSpostamenti`, "ILV Travel" → `ILVTravel`), `type`
(`savannah` default | `promoservice` → short name ends `-PS` | `lamprati` → `-LAM` | `elena` → `-ELE`, since 4 Dec 2026), `address`, `email`.
The short name is the agency part of folder tags `(Short-Agent)`: no spaces, brackets or `/ \ : * ? " < > |` (400).
An agency whose name or short name already exists, ignoring case, spaces and punctuation
(`EKO-spostamenti` = `Eko Spostamenti`), → **409** with `existing[]` — use that id. Run `list_agencies` first.
→ `{dry_run: true, agency: {name, short_name, type, address, email}}`; with `confirm` → `{created: true, agency: {id, …}}`.
Then `create_request` / `update_request` with `agency_id`.

```bash
curl -sA "$UA" -H "$H" -X POST "$U?action=create_agency" -d '{"name":"Viaggi del Mappamondo","email":"info@example.it"}'                  # dry run
curl -sA "$UA" -H "$H" -X POST "$U?action=create_agency" -d '{"name":"Viaggi del Mappamondo","email":"info@example.it","confirm":true}'
```

### `update_agency` (POST)
Edits an agency, same as Agencies → Edit in the Hub (`agency_update()` in `includes/agency_service.php`).
**Dry-run unless `"confirm": true`.** `agency_id`* plus any of `name`, `short_name`, `type`, `active` (bool),
`address`, `email` (top level or inside `fields`); only the fields given change, `""` / `null` clears address / email.
`short_name` `""` → CamelCase of the name; a new `type` re-applies the `-PS` / `-LAM` / `-ELE` suffix to the short name
(it does not touch a stored default split: `referrer_split: null` in the same call = back to the split of the type).
Same checks as `create_agency` (email, short-name characters, **409** + `existing[]` when the new name / short name
belongs to another agency); unknown id → 404.
→ `{dry_run: true, agency: {…after}, changes: {field: {from, to}}, warning}`; with `confirm` → `{updated: true, …}`;
nothing different → `{unchanged: true}`. Changing the short name does **not** rename Dropbox folders: old folders keep the
old `(Short-Agent)` tag (`warning`).
`price_level` (`rack` | `sto` | `stospec` | `custom`) + `custom_markup` (0.15 or 15 = 15 %; never below 12 % → 400; `custom_markup`
alone implies `custom`) → `changes.price_level {from, to}` and `agency.price_level`.
`referrer_split` (agency default commercial referrer): a list `[{referrer_id | referrer, rate?}]` (rate omitted = the referrer's
default), a preset key from `list_commercial_referrers` (`r1`, `ps_el`, `none`…), or `null` / `"default"` = from `type` again →
`changes.referrer_split {from, to}`, `agency.referrer_split`; a split that does not match `type` (folder suffix) gives a `warning` — the
type is never changed by it. Logged in `agency_contact_referrer_log`.
`iti_terms_id` (30 Nov 2026): the agency's own T&C for its ITI programs — an active standard version from `iti_terms_list`; `null` / `0`
= default by variant (STANDARD AGENTS) → `changes.iti_terms {from, to}` (`{id, name}` or null), `agency.iti_terms`. Applies to the
programs made afterwards (and `terms_variant: auto`); existing programs keep their `terms_id` — change them with `iti_update_program`.

```bash
curl -sA "$UA" -H "$H" -X POST "$U?action=update_agency" -d '{"agency_id":164,"address":"Via Roma 1, 00100 Roma"}'                 # dry run
curl -sA "$UA" -H "$H" -X POST "$U?action=update_agency" -d '{"agency_id":164,"address":"Via Roma 1, 00100 Roma","confirm":true}'
```

### `merge_agency` (POST)
Duplicate agency → the one to keep (`agency_merge()` in `includes/agency_service.php`, since 27 Nov 2026). **Dry-run unless
`"confirm": true`.** `from_agency_id`* (the duplicate), `into_agency_id`* (kept). Its requests, contacts (made non-primary) and
`agency_contact_referrer_log` rows move to the kept agency; an empty `email` / `address` of the kept agency is filled from the
duplicate; the duplicate is deactivated (`active` false, never deleted) and gets `agencies.merged_into` = the kept agency, so its
folder tag / short name (invoice Bill To, `create_request` `agency_short`, program T&C) still leads to the kept one (6 Dec 2026). Each moved request gets a timeline event
"Agency merged: <from> → <to>". Frozen commission splits and folder names are not changed (`warnings[]` when types or short names differ).
→ `{from, into, requests [{id, customer_name, status}], contacts [{id, name, email}], fill {field: value}, warnings, dry_run | merged}`.
Same id twice → 400; unknown id → 404.

```bash
curl -sA "$UA" -H "$H" -X POST "$U?action=merge_agency" -d '{"from_agency_id":149,"into_agency_id":222}'                  # dry run
curl -sA "$UA" -H "$H" -X POST "$U?action=merge_agency" -d '{"from_agency_id":149,"into_agency_id":222,"confirm":true}'
```

### `save_agency_contact` (POST)
Adds or edits a contact of an agency, same as the contacts on the Agencies page (`agency_contact_save()` in
`includes/agency_service.php`). **Dry-run unless `"confirm": true`.** `agency_id`*, `contact_id` (edit; omit to add),
`name` (* when adding), `role`, `email`, `phone`, `notes`, `primary` (bool) — top level or inside `fields`. On an edit
only the fields given change; `""` / `null` clears (not the name). `primary: true` makes the agency's other contacts
non-primary. Adding a contact whose email, or name (ignoring case and punctuation), is already a contact of the agency
→ **409** with `existing[]` — edit that one instead. Invalid email → 400; unknown agency / contact → 404.
→ `{dry_run: true, contact, changes: {field: {from, to}}}`; with `confirm` → `{created: true | updated: true, contact: {id, …}}`;
nothing different → `{unchanged: true}`. Existing contacts and their ids: `contacts[]` in `list_agencies`.
Commercial referrer of the consultant: `referrer_split` (same forms as in `update_agency`; `null` / `"default"` = agency default),
`referrer_from` (`YYYY-MM-DD`; omitted when the split changes = today), `referrer_note`. Each change is logged
(`agency_contact_referrer_log`: who, when, from → to). A split totalling more than the agency default → `warnings[]` (not blocking:
only with Roberto's ok). Bookings already confirmed keep their frozen split.

### `delete_agency_contact` (POST)
`contact_id`* → `{dry_run: true, contact}`; with `"confirm": true` → `{deleted: true, contact}`.

```bash
curl -sA "$UA" -H "$H" -X POST "$U?action=save_agency_contact" -d '{"agency_id":164,"name":"Anna Rossi","role":"Booking","email":"anna@example.it","phone":"+39 02 1234567","primary":true}'   # dry run
curl -sA "$UA" -H "$H" -X POST "$U?action=save_agency_contact" -d '{"agency_id":164,"contact_id":31,"phone":"+39 333 1234567","confirm":true}'
```

### `create_request` (POST)
**Dry-run unless `"confirm": true`** (since Oct 2026): the dry run checks the fields and the duplicates and returns
`folder_name`, `dropbox_path` and `values`; no folder, no request.

Same fields as the New Request form:
`customer_name`*, `initial_request`*, `channel` (`agency`|`direct`|`sb`|`other`, default agency),
`agency_id` **or** `agency_short`, `agent_id` **or** `agent` (default: the API user's agent),
`email`, `whatsapp`, `source` (Email), `destination`, `period`, `pax`, `status` (Inquiry),
`value_usd`, `commission_pct`, `date_paid`, `notes`, `date_received` (today),
`notify_agent` (default **true**, but **false** when the agent is Roberto, id 14, or there is no agent — since
23 Nov 2026; before, the default was false), `dup_override` (default false),
`direct_tag` (channel direct only, letters / digits: the folder tag instead of `Drct`, e.g. `EleonoraOngaro` for the blog
referral → `/2026/AnnaVerdi(Nuru-EleonoraOngaro)`; since 29 Nov 2026),
`agency_contact_id` (the consultant who sent it, from `contacts[]` of `list_agencies`; omitted → the contact whose email is the
request `email`; a contact of another agency → 400). Dry run and result show `commission_split` (provisional) and `warnings[]` —
"Which consultant?" when the agency has consultants with their own referrer (LabTravel) and none is set.

Notification ("New request assigned to you", `notify_agent_new_request()`): `"notify_agent": false` is respected;
`true` with agent 14 still sends nothing (Roberto is never notified). The dry run shows `will_notify` (bool),
`notify_to` (recipient e-mail), `notify_agent {id, name}` and `notify_reason` (when not notifying). After confirm,
`notify` = `{sent, error, to, reason}` — `reason` when not sent: `explicit_false`, `agent_is_roberto`, `no_agent`,
`no_email`, `self_assigned`, `mail_error: …`. To resend later: `notify_request_agent`.

Creates the Dropbox folder `/2026/<Name>(<AgencyShort>-<Agent>)` + subfolders + `CustomerInfo.txt`,
then the DB row (which also stores `channel` and, for agency requests, `agency_id`). A likely duplicate → **409** with `dup_candidates`; resend with `"dup_override": true`
only if it is really new.

`customer_name` is the client's name only: a name with `(` `)` `[` `]` (e.g. `LucaDeSanctis(LasciatiViaggiare-Daniela)`)
→ **400** "Write only the client name — the Hub adds (Agency-Agent) itself" (same rule on New Request, Incoming
approve, Edit Request and the Java `api_create_request.php`). The folder name keeps a mixed-case word as typed:
`Luca DeSanctis` → `LucaDeSanctis` (all-lower / ALL-CAPS words are capitalised: `mario ROSSI` → `MarioRossi`).

### `update_request` (POST)
**Dry-run unless `"confirm": true`** (since 9 Oct 2026; before, it wrote at the first call).
`request_id` + any of `customer_name, email, whatsapp, source, destination, period, start_date, pax, value_usd,
commission_pct, date_paid, initial_request, notes, agency_id, channel, agency_contact_id` (top level or inside `fields`; `""` / `null` clears).
`agency_contact_id` must be a contact of the request's agency (a new `agency_id` without it drops a contact of the old agency);
on a confirmed booking it does not change the frozen commission split (`warnings[]` → `set_commission_split`).
`commission_usd` is recomputed when `value_usd` or `commission_pct` change. Status / folder are **not**
editable here (use `set_request_status` below, `confirm_booking` / BackOffice, `rename_folder`).
The seller is **not** changed here either: `agent_id` / `agent` → **400** "use reassign_request" (one way to do it,
with its checks, timeline event and folder tag — see [`reassign_request`](#reassign_request-post)).

- `agency_id` must exist (`list_agencies`) and sets `channel` = `agency` unless `channel` is given.
  `channel` is `agency|direct|sb|other`; `agency` needs an agency (given or already stored); another channel
  clears the stored agency (`agency_id` + a non-agency channel together → 400).
- The folder is **not** renamed: when the folder's `(Agency-Agent)` tag does not name the new agency,
  `warnings[]` gives the suggested folder name — rename it with `rename_folder`.
- A changed `customer_name` follows the `create_request` name rule (400 on `(` `)` `[` `]`).
- `start_date` (`YYYY-MM-DD`, for date changes on Booked requests) writes a `status_change` timeline event
  "Start date changed: <from> → <to>". Only this field changes, for this request only (not the other members
  of a group): when the folder's `_START` differs, `warnings[]` says so — the Booked list, CK tracker and Travel
  info read the date from the folder, so rename it with `rename_folder`; the Calc is not touched.

Dry run → `{dry_run: true, changes: {field: {from, to}}, ignored, warnings, request}` — only the fields that differ
(`7890` = `7890.00`). With `confirm` → `{dry_run: false, updated: [fields], changes, ignored, warnings, request}`.

```bash
curl -sA "$UA" -H "$H" -X POST "$U?action=update_request" -d '{"request_id":3023,"pax":4,"value_usd":15780}'                 # dry run
curl -sA "$UA" -H "$H" -X POST "$U?action=update_request" -d '{"request_id":3023,"pax":4,"value_usd":15780,"confirm":true}'
curl -sA "$UA" -H "$H" -X POST "$U?action=update_request" -d '{"request_id":2923,"agency_id":54,"customer_name":"LucaDeSanctis"}'   # dry run
```

### Commercial referrers and commissions
Since 27 Nov 2026 (logic `includes/commission_service.php`, page Commissions `commissions.php`, migration 088 — the tables are also
created on first use). The commission goes to whoever brought the agency in and follows it:
**Promoservice** 5 % (no commission on cancellation penalties), **Lamprati** 3 % (counted per semester; already in the agency net
price), **Elena Perfetti** 5 % on the agencies she brings (`type` `elena`, suffix `-ELE`, since 4 Dec 2026, e.g.
`Simona4pax(ILVTravel-ELE-Roberto)`). LabTravel / Euphemia (`EuphemiaLabTravel-PS`) is one agency of autonomous
consultants: consultants who already worked with Savannah via Promoservice stay Promoservice 5 %, new ones (no booking before
`COMM_NEW_CONSULTANT_CUTOFF`, default 2026-12-01 — to be confirmed by Roberto) are Promoservice 2.5 + Elena 2.5 (preset `ps_el`).
LabTravel folder names keep `-PS`: the split lives in the Hub data only.

A **split** is `[{referrer_id, rate}]` (rate in %). The split of a request: snapshot (`requests.commission_split_json`, frozen at
`confirm_booking` / group import) → its consultant (`agency_contact_id`, from `referrer_from`) → the agency default → the folder tag
(`-PS` / `-LAM` / `-ELE`) when the request has no `agency_id` → none. `commission_split` in `find_requests`, `request_resume`, `create_request`,
`confirm_booking` = `{agency_contact, split[{referrer_id, referrer, rate}], label, total, source (snapshot|contact|agency|type|folder_tag|none),
provisional, warning, snapshot_at}`. A rollback of the confirmation drops the frozen split (a manual one stays).
**GRP member (27 Nov 2026):** its agency and `-PS` / `-LAM` / `-ELE` come from its own subfolder tag (`MarcoLao(IlTuareg-LAM-Roberto)` inside a
`(GoWorld-Roberto)` group = Il Tuareg, Lamprati), not from the group parent (`folder_own_agency()` in `folder_parser.php`); the request's
`agency` field, the folder-tag warning and `update_request`'s rename hint read the member's subfolder. A Lamprati client with no agency
(`DanieleSandri_GRP0301(Daniela-LAM)`) = `channel` direct + split Lamprati.

#### `list_commercial_referrers` (GET)
→ `referrers[] {id, name, kind rep|internal, default_rate, on_penalties, period month|semester, agency_type, active}`,
`presets {key: {label, split}}` (usable as `referrer_split` / `split`), `new_consultant_cutoff`. Referrers are edited by Roberto on the
Commissions page only.

#### `sales_report` (GET)
Sold in a period, the same numbers as the Hub's Sales report (logic `includes/sales_service.php` `sales_report()`, 6 Dec 2026). Read only.
`from`, `to` (default 1 Jan → today), `basis` = `sale` (default) | `travel` (start date), `include_provisional` (default false),
`agent` (agent id), `agency_id`.
- **Provisional bookings are not sold** (folder `_PROVISIONAL`, see `provisional` in [`find_requests`](#find_requests-get)): left out of
  `sold` and listed apart, unless `include_provisional` (then `sold` includes them and `provisional` = "of which").
- **Sale date** (`basis` sale): the day the folder left `_PROVISIONAL` (timeline / CK tracker renames), else the confirmation date; a provisional
  booking is placed on its confirmation date. STAFF folders never count.
→ `{from, to, basis, include_provisional, rule, totals {sold, provisional}, by_seller[] {agent_id, agent, sold, provisional},
by_network {savannah, sav_direct, sav_agency, promoservice, lamprati, elena}, by_channel {agency, direct (incl. SB), sb, not_classified},
by_agency[] {agency_id, agency, network, sold, provisional}, provisional[] {request_id, folder, customer, agency, agent, status, value_usd,
pax, confirmation_date, start_date}, moved[] (sold on the day their folder got DEPOSIT / BALANCE / PAID after _PROVISIONAL — a booking that went _PROVISIONAL → _PROGRESS stays provisional until then: + left_provisional = sale_date)}`; every `sold` /
`provisional` = `{n, sales (USD, value_usd), pax}`.

```bash
curl -sA "$UA" -H "$H" "$U?action=sales_report&from=2026-01-01&to=2026-11-22&agency_id=261"
```

#### `commissions_report` (GET)
`referrer_id` (omit = all), `from`, `to` (default: this year), `basis` = `booked` (confirmation date, else date received — default)
| `travel` (start date) | `paid` (date of the last payment, fully paid bookings only), `format` = `json` (default) | `csv` | `xlsx`
(→ `file {name, size, content_base64}`: decode to a file, never print it).
→ `rows[]` one per booking × currency × referrer: `request_id, folder, agency, contact, status, cancelled, booked_date, travel_date,
paid_date, period (YYYY-MM, or YYYY-H1/H2 for Lamprati), currency, invoices, invoice_total, credit_notes, penalty, penalty_excluded, base,
referrer, rate, commission, split, split_source, provisional, note (no invoice / not fully paid)`; `totals[] {referrer, currency, bookings,
base, commission, by_period[]}`; `warnings[]` (bookings of an agency that needs the consultant and has none).
Base = **paid** invoices not Cancelled (an invoice with nothing paid is left out, named in `note`) − credit notes (credit applied to an
invoice of the same request stays in, as `value_usd`). For a referrer with `on_penalties` false (Promoservice) a cancelled booking
(status Cancelled / `_CANCELLED`) is all penalty → base 0; a cancellation line inside a live trip stays in the base (as paid so far).
Only bookings (confirmed / Booked / Cancelled). `warnings[]` also flags a request whose own folder tag disagrees with its agency
(`-PS` folder on a non-Promoservice agency, e.g. a GRP member stored with the group's agency; or a Promoservice agency without `-PS`).
Provisional bookings (folder `_PROVISIONAL`, 6 Dec 2026) are left out → `excluded_provisional[] {request_id, folder, agency}`: no
commission until the folder leaves `_PROVISIONAL`. (The row field `provisional` is something else: the split is not frozen yet.)

#### `set_commission_split` (POST D)
`request_id*`, `split*` (list, preset key, or `null` = drop the frozen split: back to consultant / agency default), `reason*`.
Roberto's decision only. Timeline `status_change` "Commission split changed: <from> → <to>" + reason.
→ `{dry_run, from, to, changed, commission_split, request}`.

#### `commission_backfill` (GET dry run / POST D)
Data setup after deploy: agencies with no stored default get the one of their `type` (savannah → none), confirmed bookings with no
frozen split get the **agency default** (not the consultant: LabTravel history = Promoservice 5 %). Dry run → counts per split
(`agencies.by_label`, `bookings.by_label`, `bookings.sample[]`); `"confirm": true` writes. Same as Commissions → Backfill.

```bash
curl -sA "$UA" -H "$H" "$U?action=list_agencies&q=LabTravel"
curl -sA "$UA" -H "$H" -X POST "$U?action=save_agency_contact" -d '{"agency_id":77,"contact_id":412,"referrer_split":"ps_el","referrer_from":"2026-12-03","referrer_note":"new consultant via Elena"}'   # dry run
curl -sA "$UA" -H "$H" "$U?action=commissions_report&referrer_id=1&from=2026-01-01&to=2026-12-31"
curl -sA "$UA" -H "$H" -X POST "$U?action=set_commission_split" -d '{"request_id":3101,"split":[{"referrer_id":1,"rate":5}],"reason":"existing consultant"}'   # dry run
```

`commissions_report` rows also carry `ledger {line_id, status, pay_state, currency, amount, paid, open, period}` (null = no ledger line yet).

### Commissions ledger (sellers + networks) — admin only
Since 5 Dec 2026 (logic `includes/commission_ledger_service.php`, page Reports → 💰 Commissioni `commission_ledger.php`, migration 094 —
tables also created on first use). **Roberto only**: no other role sees a page, column, export or field about commissions; the Agent API
key acts as his agent. Nothing goes to the request timeline (staff read it): every change is in `commission_audit`.
Beneficiaries: sellers (Anderson, Nuru, Agustin = TSH, paid by Greyson; Asia, Daniela = USD via Savannah Holidays; Alessandra = rate
by hand; Alessia, remaining files) and networks (Promoservice, Lamprati, Elena — Elena's fixed fee is salary, not here; her lines from 2027).
- **Lines** (`kind`): `commission` (one per beneficiary × request, made at `confirm_booking` / group import), `fixed` (Daniela 500 USD /
  month "Salary", Lamprati 1,800 EUR / semester; made by the nightly cron), `clawback` (negative: commission already paid on a booking
  later cancelled / reduced, deducted from the next payments), `opening`, `adjustment`. Amounts in the line's own `currency` (`amount`, `base`).
- **Sellers:** rate proposed from the Calc (skill staff-compensations §2–3; markup D1/D2, `F10 < B9` = price lowered by hand → markup
  F10/B7 − 1). Anderson / Nuru (`orangi`) and Agustin from his 6th booking with deposit in the month (`position`; the first 5 → 0): seller
  table of 7 Dec 2026 — markup rounded to the whole % as the Calc shows it, bands `16+` 2 % / 1 %, `14–15` 1 % / 0.5 %, `10–13` 0.5 %
  (column "our lodges at full price": every night in Arusha / Karatu / Central Serengeti in our lodges at or above the minimum, March–May
  minimums by night date, else "otherwise"); 8–9 % with the safari starting in March–May → 0.5 %; else 0; trekking 1 %. Italian and
  foreign agencies alike (no exclusion since 7 Dec 2026). Scale sellers (Asia, Daniela): scale, markup < 12 % → 0. `status` `proposed` / `to_review` (with `review[]` reasons) until **approved by Roberto**
  (`approved_by`, `approved_at`). Payable from the first payment > 0 (or a DEPOSIT / BALANCE / PAID tag), period = that month.
  No rates for bookings confirmed before go-live.
- **Networks:** rate of the frozen split, auto-approved (not when cancelled or warned); payable by start date (`basis` travel, default —
  to be confirmed) or deposit; period = quarter.
- **Base** = invoices not Cancelled − credit notes. A base change > 1 % after approval, a cancellation, a seller reassignment → `to_review`.
  **Cancelled:** base = penalty kept; `no_comm_on_penalty` ON by default (commission 0) — Roberto unticks it when the penalty is commissionable.
- **Payments** per beneficiary, any currency (`fx_rate` as written: USD per EUR, TSH per USD), allocated FIFO by `payable_from` (same currency
  first, then USD lines by `amount_usd`); what is left stays on account. Line `pay_state` `waiting | payable | paid`.
- Periods: `2026-11` (month), `2026-Q4`, `2026-H2`, `2026`.
- The old `requests.commission_pct` / `commission_usd` (Sales Report "Total Comm", `SHOW_COMMISSIONS`) are no longer shown anywhere;
  `update_request` still accepts them but nothing reads them.
- **Provisional bookings** (folder `_PROVISIONAL`, 6 Dec 2026, `cl_provisional_sync()`): no line. Confirm Safari / group import / backfills
  make none (audit `confirm_skipped_provisional`); a booking put back to `_PROVISIONAL` loses its unpaid lines (audit
  `line_deleted_provisional`; a paid one stays, `to_review`); when the folder leaves `_PROVISIONAL` the lines are made as at confirmation
  (audit `lines_after_provisional`). Done on every folder status change in the Hub / API and by the nightly cron for renames elsewhere.

#### `commissions_ledger` (GET)
`period` (default this month), `beneficiary` (id or start of name), `state` (`proposed|to_review|payable|waiting|paid|all`),
`format` `json` | `xlsx` (internal) | `xlsx_clean` (for Promoservice / Lamprati: folder, client, agency, departure, totals, base, rate,
commission) → `file {name, size, content_base64}`.
→ `{period, from, to, beneficiaries[] {beneficiary, to_approve[], due[] (open, payable up to the period end), waiting[], paid_lines[],
payments[] {id, paid_at, amount, currency, fx_rate, amount_usd, reference, paid_by, allocation[], on_account}, totals {CUR: {to_approve,
due, carried, waiting, paid_in_period}}, balance {CUR: {due, waiting, to_approve, paid, on_account}}}}`. A line: `id, kind, request_id,
folder, customer, agency, confirmation_date, start_date, invoice_total, credit_notes, deposit, markup, orangi, special_price, position,
currency, base, rate, amount, manual_amount, allocated, open, status, pay_state, payable_from, period, cancelled, no_comm_on_penalty,
parent_line_id, reasons[], review[], approved_by, approved_at, note`.

#### `commissions_monthly` (GET)
`kind` `seller` (default) | `network`, `months` (default 12, max 60) — the page's "Venditori — mese per mese" table
(`cl_monthly_summary()`). → `{kind, periods[] (newest first, then `older` = earlier periods, only what is still open / to approve,
and `waiting` = no deposit / travel yet), current, beneficiaries {id: {id, name, active}}, cells {period: {ben_id: {CUR: cell}}},
period_totals {period: {CUR: cell}}, ben_totals {ben_id: {CUR: cell}}}`; cell = `{lines, amount, approved, to_approve, on_hold, paid,
open (approved − paid), last_paid, review (lines to_review)}`. Period of a line = its `period`, else that of `payable_from`; rejected lines left out.

#### `commission_beneficiaries` (GET) · `commission_beneficiary_save` (POST D)
List with `rule` (`orangi|scale|agustin|manual|network`), `cadence`, `basis`, `pay_currency`, fixed fee, `balance`. Save: `id` (0 + `name`
+ `kind` = new) + any of `rule, cadence, basis, pay_currency, fixed_amount, fixed_currency, fixed_every (month|semester), fixed_label,
fixed_from, agent_id, referrer_id, note, active` → `{beneficiary, changes}`.

#### `commission_settings` (GET / POST D)
GET → `rules` (`bands` `[[from %, our lodges, otherwise], …]`, `offer_mar_may {from_markup, rate, months}`, `lodges[]` with `min` /
`min_mar_may` / `min_ai` / `min_bb_mar_may`, `min_markup` (scale sellers only), scale, trekking, `agustin {free_first}`…) + `defaults`.
`orangi` and `foreign_agency_match` are old keys, no longer read. A saved lodge lacking a default key gets it from the defaults.
POST `rules{}` (whole object, known keys only) saves.

#### `commission_set` (POST D)
`line_id*` + any of `rate` (%; amount follows rate × base), `amount` (fixed by hand; `null` = back to rate × base), `status`
(`proposed|to_review|approved|on_hold|rejected`; rejected = "no commission", amount 0), `note`, `no_comm_on_penalty`, `period`, `reason`.
→ `{line, changes}`.

#### `commission_approve` (POST D)
`line_ids*[]`, `note` — "Approved by Roberto" with the rate / amount as they are (a seller line with no rate is refused). → `{approved[], errors[]}`.

#### `commission_fixed_postpone` (POST D)
`line_id*` (a `fixed` line not paid yet), `note` — "Rinvia al periodo successivo" (e.g. Daniela Nov 2026 → Dec: December pays 1,000).
→ `{line_id, from, to}`.

#### `commission_line_add` (POST D)
`beneficiary*`, `kind` `opening` (default) | `adjustment` | `commission` (needs `request_id`, refused if the line exists), `amount*`,
`currency`, `period`, `payable_from`, `base`, `rate`, `note`, `reason`, `key` (opening: unique, so a rerun adds nothing), `approve`
(true = approved at once; default **proposed**: Roberto approves it on the page — 5 Dec 2026).
`kind` `commission` with a `rate` and no `amount` = a normal line: amount = rate × base, payable from the deposit (sellers) / travel date
(networks), as if made at confirmation — used for bookings confirmed before the ledger that still wait for their deposit.

#### `commission_payment_add` (POST D)
`beneficiary*`, `amount*`, `currency*`, `fx_rate`, `amount_usd`, `paid_at` (default today), `reference`, `paid_by`, `note`, `allocate`
`auto` | `[line ids]` (those first). Lump sums on account are fine. Dry run → the allocation plan; confirm → `{payment, allocation[], balance}`.

#### `commission_payment_cancel` (POST D)
`payment_id*`, `reason*` — the allocations go back to open.

#### `commission_network_backfill` (GET dry run / POST D)
`from`, `to` (start dates; default this year): network lines for bookings already confirmed with a frozen split (opening of the ledger).
Seller lines: `commission_seller_backfill`. Provisional bookings are skipped (`skipped_provisional[]` request ids).

#### `commission_seller_backfill` (GET dry run / POST D)
Seller lines for bookings confirmed before the ledger existed (5 Dec 2026). `from`, `to` = confirmation dates (default 2026-11-01 → today,
Booked only) or `request_ids` (array or comma list). Skips a request whose seller already has a line of any kind there (an `opening` line
from the old worksheet counts). Each gets the same proposal as Confirm Safari (rate from the Calc, status proposed / to_review, never
approved; deposit from the invoices). Dry run → `rows[] {request_id, folder, seller, confirmation_date, invoice_total, deposit}`.
Seller lines matured on a deposit: invoice payment, or a `_BALANCE` / `_BALANCE-CASH` / `_PAID` tag — `_DEPOSIT` = asked, not received.
Provisional bookings are skipped (`skipped[]` "provisional").

```bash
curl -sA "$UA" -H "$H" "$U?action=commissions_ledger&period=2026-Q4&beneficiary=Lamprati"
curl -sA "$UA" -H "$H" -X POST "$U?action=commission_approve" -d '{"line_ids":[12,13],"note":"ok"}'   # dry run
curl -sA "$UA" -H "$H" -X POST "$U?action=commission_payment_add" -d '{"beneficiary":"Lamprati","amount":2708,"currency":"EUR","fx_rate":1.1494,"reference":"bonifico","paid_by":"Roberto"}'   # dry run
```

### `set_request_status` (POST)
**Dry-run unless `"confirm": true`.** Same rules as the status menu in the Hub
(`bs_set_request_status()` in `includes/booking_service.php`).

- `request_id` **or** `request_ids` (array, max 50)
- `status`: `Inquiry` | `Quoted` | `Hot-Quoted` | `Lost` | `Cancelled` | `Parked` (see [Parked](#status-parked-waiting-for-the-agency); optional `note`)
- `lost_reason` — **required for Lost**: `insufficient_budget` | `trip_postponed` | `no_more_replies` |
  `booked_elsewhere` | `agent_request` | `other` (same list as the "Mark as Lost" modal: `includes/lost_reasons.php`);
  `lost_note` optional. Lost writes `lost_reason` / `lost_note` and adds a request note
  "Marked Lost — <reason>: <note>".

Rules:
- `Booked` → **409**: bookings go through `confirm_booking` (folder + DB together).
- A request that is **Booked now** is not changed here (any status) → **409**: use `rollback_booking` / BackOffice.
- **Reopen** (Lost → `Inquiry` / `Quoted` / `Hot-Quoted`): as in the Hub status menu, `lost_reason` and `lost_note`
  are **cleared**; the "Marked Lost" request note and the `status_change` timeline event stay as history.
- A real change logs a `status_change` event in the request timeline (author: `claude_agent`).
  A request already in that status is left alone and reported `unchanged: true`.
- **Change the Lost reason**: `Lost` on a request already Lost with a different `lost_reason` or `lost_note`
  rewrites only those two fields (status untouched), adds the request note "Lost reason changed: <old> → <new>: <note>"
  and a `status_change` timeline event; the result carries `lost_reason_was`. Same reason and note → `unchanged: true`.
  (Hub: "change" link next to the Lost reason on the request page.)
- Each request is handled on its own (a failure does not stop the others). All ok → 200; some failed → **422**;
  a single id that fails → its own code (404 not found, 409 Booked, 400 bad input).

Response: `{ok, dry_run, status, to_change|changed, unchanged, failed, results, reopen_rule}`; each result is
`{id, ok, customer_name, folder, current_status, new_status, lost_reason}` plus `unchanged: true`, or
`error_code` + `error`, or `effects` (dry run) / `done` (confirm) — the list of writes — and, on a reopen,
`reopen: "Lost → Quoted"`, `lost_reason_removed`, `lost_note_removed`.

```bash
curl -sA "$UA" -H "$H" -X POST "$U?action=set_request_status" -d '{"request_ids":[2410,2411],"status":"Lost","lost_reason":"no_more_replies","lost_note":"No reply after 3 follow-ups"}'
curl -sA "$UA" -H "$H" -X POST "$U?action=set_request_status" -d '{"request_ids":[2410,2411],"status":"Lost","lost_reason":"no_more_replies","confirm":true}'
curl -sA "$UA" -H "$H" -X POST "$U?action=set_request_status" -d '{"request_id":2451,"status":"Quoted"}'   # reopen, dry run
curl -sA "$UA" -H "$H" -X POST "$U?action=set_request_status" -d '{"request_id":3120,"status":"Parked","note":"Quote sent to the agency"}'   # park, dry run
```

### Status Parked (waiting for the agency)
Since 20 Nov 2026 (`includes/parked_service.php`). A quote sent to an agency that comes back if and when its client
decides: **off the pipeline, not open, not Lost**. Hub label "Parked – waiting for the agency". Use it instead of Lost
`agent_request` (that reason is no longer offered in the Lost modals; it stays valid for history).

- **To Parked** from `Inquiry`, `Quoted`, `Hot-Quoted`, `Lost` (reopen + park: lost reason / note cleared, history stays);
  from `Booked` / `Cancelled` → **409** (`error_code` `park_from`). Writes `parked_at`, `parked_by`, `parked_from`
  (the status to restore; `Quoted` when parked from Lost) and `parked_wake_after` = now (only mails after it can wake the
  request; the Lost → Parked migration keeps `parked_at` = the Lost date but `parked_wake_after` = the migration time).
  A `note` becomes a request note "Parked: …".
- **From Parked** to `Inquiry`, `Quoted`, `Hot-Quoted`, `Lost` (with reason), `Booked` (`confirm_booking`, like a Quoted
  request); `Cancelled` → **409** (`park_to`). Leaving Parked clears the parked fields.
- Every change logs a `status_change` timeline event ("Quoted → Parked" and back).
- **Wake-up** (by itself, author system) → status back to `parked_from`, event "Reactivated: <why>", mail to the
  request's agent "Request reactivated: <folder>" (nothing to the agency / client). A mail sent by us never wakes it.
  **Off since 21 Nov 2026** (Roberto): only with `define('PARKED_AUTOWAKE_LIVE', true)` in includes/config.php. Off, nothing
  below changes the status or sends mail; the mails that would wake a request are listed in **Possibili risvegli** (why
  ends "– auto-wake off") and the request is woken by hand (`set_request_status`).
  - A manual timeline note / call, or a `mail_received` / `client_request` event (`timeline_add`, request page, `mail_get`
    with `request_id`); a `mail_received` with `event_at` before `parked_wake_after` does not wake it.
  - A client mail (Sales Response index, headers only; every 30 min from `ck_cron.php`), dated after `parked_wake_after`
    and in the last 14 days, **about that file** (since 20 Nov 2026 — the agency's address alone woke every Parked request
    of the agency, and old October mails woke migrated ones):
    - `folder` — the folder name `Name(Agency-Agent)` in the subject (spaces / case ignored); `name` — the part before
      `(` when distinctive (≥ 6 letters/digits, not a generic word such as Capodanno, Safari, Famiglia). Only from the
      agency (address or company domain), the request e-mail or a personal mailbox (Gmail…); from another company (a
      lodge answering an availability request) → possible wake-up only;
    - `thread` — In-Reply-To / References hold a Message-ID tied to the request: logged in its timeline
      (`refs.mail_message_id`), linked by Sales Response by folder name, a direct client's own mails, and the replies in
      those threads (never a link made by the agency's address / domain);
    - `client` — direct clients: sender = the client's e-mail stored on the request.
    A mail naming several Parked folders wakes each. The event says why and when: "Reactivated: folder name in subject –
    mail from x@y.it, 21 Nov 2026 09:00 – <subject>" / "same thread as <message-id>" / "client e-mail".
  - **Possibili risvegli**: a mail from the agency of Parked requests that matches none of them (no folder name, no
    thread) wakes nothing; it is listed for Roberto (requests page with status Parked, memo digest, `parked_wakeups`).
- **Auto-close** (daily, `ck_cron.php`): Parked + trip over (`start_date` past; else the folder dates; else parked more
  than 180 days — `PARKED_STALE_DAYS`) → Lost `no_more_replies`, note "Closed automatically: …", event
  "Parked auto-close: Parked → Lost". **Report-only** until `define('PARKED_AUTOCLOSE_LIVE', true)` in includes/config.php.
- `find_requests`: `status=Parked`; every row carries `parked_at`, `parked_from`, `parked_wake_after`.
- `pipeline_list`: excluded unless `include_parked=1` (or `column=parked`): extra column `parked`, cards with
  `parked_at`, `days_parked`. `pipeline_move` `column=parked` parks, moving a Parked card to new / wip / quoted / hot
  unparks it with that column's status (`booked` → 409).

### `parked_wakeups` (GET)
For the daily round. `limit` (30), `days` (14), `ids` (optional, comma list: limit `would_wake` to those requests) →
`{parked_now, autoclose_live, autowake_live, stale_days, events: [{request_id, customer_name, status_now, event_at, kind: wakeup|autoclose,
title, body}], would_close: [{id, customer_name, folder, agent, parked_at, trip_date, basis}], would_wake: [{id, folder,
rule: folder|name|thread|client, why, from, subject, mail_at, status_to}], possible_wakeups: [{from, subject, mail_at,
mailbox, candidates: [{id, folder, customer_name, why}]}]}` — `would_close` / `would_wake` = what the next auto-close /
mail wake-up run would do (dry run, nothing written); `possible_wakeups` = agency mails of the last `days` (≤ 14) that name
no Parked file: wake one by hand with `set_request_status` if it is about it.

```bash
curl -sA "$UA" -H "$H" "$U?action=parked_wakeups&days=7"
curl -sA "$UA" -H "$H" "$U?action=parked_wakeups&ids=2936,2975,3019,3103"   # would_wake must be []
```

### `reassign_request` (POST)
**Dry-run unless `"confirm": true`.** Changes the seller of a request (since 20 Nov 2026) — same service as the
agent select of Edit Request (`bs_reassign_request()` in `includes/reassign_service.php`).

- `request_id` **or** `request_ids` (array, max 50 — e.g. to move a seller's leftovers in one go)
- `agent_id` **or** `agent` (agent id, Hub username, or agent name — exact, else a unique substring). Two agents are
  called Roberto: the name alone → **400** ambiguous with `candidates[]`; use `14` or `rdesibi`.
- `notify_agent` (alias `notify`; default **true**, **false** when the new seller is Roberto, id 14 — since 23 Nov 2026):
  mail "Request reassigned to you" to the new seller (`notify_agent_reassigned()`; never to agent 14, nor when the new
  seller is the API user's own agent). `unchanged: true` sends nothing — use `notify_request_agent`.
- `retag_folder` (default false): rename the folder tag `(…-<old agent>)` → `(…-<new agent>)` with `folder_rename()`
  (same as `rename_folder`: booking gate, verify-after-write, CK tracker). Only the last `(…)` group changes; dates and
  status tags of `/001_Safari` folders stay. Rules as `create_request`: agency → `(Short-Agent)`, direct → `(Agent-Drct)`
  (a custom direct tag such as `(Agent-EleonoraOngaro)` is kept), SB → `(Agent-SB)`, other → `(Agent)`; old rows without
  `channel` are read from the tag.
- `allow_booked` (default false), `note` (timeline body).

Rules:
- Unknown request / agent → **404**; inactive agent → **400** (inactive agents only stay on their old requests).
- **Booked** → **409** unless `"allow_booked": true` (the seller of a booking changes commissions: Roberto decides).
  Lost / Cancelled are allowed, with a warning.
- Same agent → `unchanged: true`, nothing written.
- Writes `agent_id`, `assigned_at` (`assign_touch()`: sales responsiveness KPIs) and a `status_change` timeline event
  "Reassigned: <old> → <new>" (body = `note`, author `claude_agent`). Edit Request logs the same event (author = the user).
- Folder: without `retag_folder` → `warnings[]` + `suggested_folder`. **Group members** (`group_folder` set) are never
  retagged — warning only (`rename_folder` scope member by hand). A rename that fails after the DB write keeps the new
  seller: `ok: true`, `folder_rename {from, to, error}` and a warning — retry with `rename_folder`.
- Open Booking follow-up lines with audience `sales` are **not** moved (this version): `warnings[]` gives their count.
- Each request is handled on its own: all ok → 200; some failed → **422**; a single id that fails → its own code.

Response: `{ok, dry_run, agent_to {id, name, active}, will_notify, notify_to, notify_reason, to_change|changed, unchanged,
failed, results}`; each result is
`{id, ok, customer_name, folder, status, agent_from {id, name}, agent_to, unchanged, suggested_folder, warnings[]}` plus
`effects[]` (dry run) or `done[]`, `folder_rename` (`{from, to}` | `{from, to, error}` | `null`) and `notify`
(`{sent, error, to, reason}` | `null`) on confirm; a failure has `error`.

```bash
curl -sA "$UA" -H "$H" -X POST "$U?action=reassign_request" -d '{"request_id":3095,"agent":"rdesibi","retag_folder":true,"note":"Alessia left; client replied 19/11"}'   # dry run
curl -sA "$UA" -H "$H" -X POST "$U?action=reassign_request" -d '{"request_id":3095,"agent":"rdesibi","retag_folder":true,"note":"Alessia left; client replied 19/11","confirm":true}'
# → agent Alessia → Roberto, folder /2026/EnricoTonioli(Alessia-Drct) → /2026/EnricoTonioli(Roberto-Drct)
```

### `notify_request_agent` (POST)
**Dry-run unless `"confirm": true`** (since 23 Nov 2026). Resends the "New request assigned to you" mail (the same one
`create_request` sends, `notify_agent_new_request()`) to the request's current seller — e.g. when the notification was
forgotten at creation.

- `request_id`*, `note` (optional extra line in the mail, after the intro).
- Dry run: `{request_id, agent {id, name}, to, subject, body}` (body preview).
- Confirm: sends the mail and logs a timeline `note` "Notification sent to <agent>" → `{ok, sent: true, request_id, agent, to, subject}`.
- **400** when the request has no seller, the seller is Roberto (id 14) or has no e-mail; **502** when the mail server refuses it.

```bash
curl -sA "$UA" -H "$H" -X POST "$U?action=notify_request_agent" -d '{"request_id":3511}'   # dry run
curl -sA "$UA" -H "$H" -X POST "$U?action=notify_request_agent" -d '{"request_id":3511,"note":"Sorry, this one was not notified on Sunday.","confirm":true}'
```

### Incoming: direct-client leads and automatic assignment (29 Nov 2026)
Direct-client leads wait in **Incoming** (`lead_staging`, page `staging.php`): Form / iBot from HubSpot, and — new — client
mails on info@ that Cowork adds with `incoming_add`. An hourly job (`lead_autoassign_cron.php` from cron-job.org, logic
`includes/lead_autoassign_service.php`, `la_run()`) syncs HubSpot, evaluates every new lead once and assigns it.
A lead is recognised by its **lead key** (HubSpot id, or `m_…` for a mail: `LA_KEY_SQL`), never by `staging_id`: ids of handled
leads come back on new ones (16 Dec 2026). A lead proposed in shadow mode and still waiting is evaluated again once live; a held
one is not. Live, a lead still in Incoming after 2 hours that the job neither assigned nor held is mailed to Roberto once
("FERME IN INCOMING"). The rules:

- **By trip first** (13 Dec 2026, `la_topic()`): **Kilimanjaro trekking**, any language → Nuru (a climb in the text, a route name,
  or "trekking" in the form / iBot activities for Tanzania — not the airport or the view); **Kenya from an Italian client**
  (Italian text, or English with `la_italian_origin()`) → Daniela, not when Tanzania is asked too. Whatever their load; on
  leave / inactive → the language rules below.
- **Italian** → Nuru / Anderson / Asia / Paola (Paola since 20 Dec 2026; Asia and Paola Italian only); **English** → Agustin, with Nuru / Anderson when he has many more direct requests
  in 7 days (> 1.5 × their average + 2) or is on leave; **English from an Italian client** (30 Nov 2026,
  `la_italian_origin()`: 2 points needed — email `.it`, +39, Italian HubSpot form, "Italy / Italian" in
  the text, Italian first name + Italian-style surname = 2 each; first name or surname alone, Italian city / airport in the
  text, HubSpot `ip_country` Italy, a 3xx mobile without prefix (US numbers look the same) = 1 each) → the least loaded of Agustin / Nuru / Anderson, reason and signals in the
  proposal (`it_origin`); **other languages** → Agustin / Nuru / Anderson (translator / AI).
  Inside a pool: the seller with the fewest direct requests assigned in the last 7 days, then fewest open requests.
  Leave = `leave_entries` today.
- **Per seller** (14 Dec 2026, table `lead_seller_rules`, "Edit" in the Seller load panel of Incoming, admin only, or
  `incoming_seller_rules`): **share %** (default 100; 50 = about half the leads of a colleague at 100: the load compared is
  (direct requests in 7 days + 1) ÷ share), also from a future date; **maximum in 7 days**; **pause** from / to. Paused or at the
  maximum = as on leave, in every pool, trips included; nobody left → held. A pool of one seller (Kilimanjaro, Kenya) ignores the
  share. Only the automatic assignment: a person can still give them a lead. Daniela only for Kenya, Roberto never. Weekends too. Pools: `LEAD_AUTOASSIGN_POOLS` (`it`, `en`, `en_help`, `other`, `kili`, `kenya_it`).
- Language: the client's text (stop words), else the Italian / English form fields, else the email domain / +39; iBot uses
  the form fields first (the conversation holds the bot's questions). `"Eleonora Ongaro"` in the text → folder tag `EleonoraOngaro`.
- **Held** (stays in Incoming, Roberto gets a mail): duplicate / same email on a request, agency (agency email domain,
  travel-trade domain, "nostri clienti"; "tour operator" / "travel agency" only when the writer means themselves, `la_agency_words()`), spam, no email nor phone, bad name, no data, language unknown,
  nobody available.
- **Shadow mode** until `LEAD_AUTOASSIGN_LIVE` (includes/config.php): proposals only (column "Auto" on Incoming, pre-selected
  in Approve), compared with what the person then does. Live: `bs_create_request()` as Approve (channel direct, seller notified,
  timeline note "Assigned automatically to …"). One mail per run with what is new; a HubSpot sync error once.

#### `incoming_add` (POST)
**Dry-run unless `"confirm": true`.** A direct client's mail on info@ → Incoming (source `Email`), assigned by the next run.
For Cowork: add only first requests of **private clients** (a person asking for a trip). Not: agencies / tour operators,
suppliers, replies in a thread of an existing request (client already in the Hub → `find_requests` by email first),
newsletters, spam, staff. When unsure, leave the mail for a person.
- `customer_name`* (the client only, no `(…)` tag), `email` or `phone`*, `text`* (the client's request, as written —
  no passport numbers), `message_id` (the mail's Message-ID: the same mail is never added twice), `mail_date` (YYYY-MM-DD),
  `subject`, `language` (`it`, `en`, `fr` … when you know it; else detected), `destination`, `period`, `pax`, `note`.
- Duplicate check as HubSpot leads (`hs_check_duplicates()`): `dup_flag` clean / possible / definite — a non-clean lead is held.
- **409** when the mail is already in Incoming or was already handled (`lead_key` = `m_` + hash of the Message-ID); **400** on invalid input.
- → `{ok, staging_id, lead_key, dup_flag, dup_refs}`; dry run → `{ok, dry_run, lead_key, dup_flag, dup_refs, lead}`.

```bash
curl -sA "$UA" -H "$H" -X POST "$U?action=incoming_add" -d '{"customer_name":"Anna Verdi","email":"anna.verdi@gmail.com","text":"Buongiorno, siamo due adulti…","message_id":"<abc@mail.gmail.com>","mail_date":"2026-11-29","subject":"Safari agosto"}'   # dry run
```

#### `incoming_assign_status` (GET)
`days` (default 30, for the accuracy). → `{ok, mode (shadow|live), pools, sellers [{name, agent_id, agent_name, active, langs,
leave_today, leave_until, error, share_pct, next_share_pct, next_share_from, max_7d, pause_from, pause_to, paused_today,
capped, today, d7, d30 (direct assigned), agency_d7, open, open_direct}], next {it, en, other, kili, kenya_it:
{agent, reason}|null}, runs [last 8 lead_autoassign_run rows], proposals {staging_id (of the lead now in Incoming): {decision assign|hold,
agent_id, agent, language, direct_tag, reason, flags[], evaluated_at, mode}}, accuracy {days, compared, same, held_then_approved,
held_then_removed, assigned_then_removed}}`.

#### `incoming_seller_rules` (POST)
**Dry-run unless `"confirm": true`.** `agent_id`* (a seller of the pools) and at least one of: `share_pct` (10–100), `next_share_pct` +
`next_share_from` (a share that starts by itself on that date), `max_7d` (≥ 1), `pause_from` / `pause_to` (both days included;
without `pause_from` it starts today). Only the keys given change; `""` or `null` clears (share → 100).
→ `{ok, agent, before, after, dry_run}`; **400** on invalid values or an agent outside the pools.

```bash
curl -sA "$UA" -H "$H" -X POST "$U?action=incoming_seller_rules" -d '{"agent_id":12,"next_share_pct":50,"next_share_from":"2027-01-01"}'   # dry run
```

#### `incoming_italian_backtest` (GET, read-only)
`months` (default 12, ≤ 36), `all` (1 = every row, else the English ones). The language and Italian-client rules applied
to past direct requests (`channel` direct or `-Drct)` in the folder), to see who got the Italian clients writing in English.
No HubSpot raw data on requests, so the IP country / form fields don't count. → `{ok, months, total, by_agent {agent: {it,
en, en_it_origin, other, unknown}}, rows [{id, agent, status, date_received, customer_name, email_domain, lang, lang_why,
it_score, it_why}]}`.

#### `incoming_assign_run` (POST)
Dry run: evaluates the Incoming leads not checked yet (live: also the shadow proposals still waiting) and returns the decisions — nothing written, no HubSpot sync.
`"confirm": true`: a real run now (sync, record, mail; creates requests only with `LEAD_AUTOASSIGN_LIVE`).
→ `{ok, msg, run_id, mode, synced, sync_error, results [{staging_id, customer_name, email, source, decision, agent_id, agent,
language, direct_tag, flags[], reason, request_id}]}`; **409** when another run is in progress.

### Create Program with AI (29 Nov 2026)
The seller picks a Calc template on the request page ("🤖 Create Program with AI", `modules/iti/program_ai.php`) and lists the
changes; the job waits in `iti_ai_program_jobs` until the worker on Roberto's PC (`tools/ai_program_worker.bat`, Windows task
every minute → Claude Code with the skill `docs/skills/ai-program.md`) claims it, copies the template, fills the Calc and builds the
programme. Logic: `modules/iti/includes/iti_ai_job_service.php`. Statuses `queued → working → needs_info | done → validated`,
`failed`, `cancelled`. `done` = ready for the seller, who checks the Calc (price) and presses "Calc checked" (`validated`).
A `working` job with no heartbeat for 45 min goes back to the queue (failed after 3 claims).

#### `ai_program_queued` (GET)
`worker?` (the PC name), `info?`. → `{ok, queued}`: the worker's check before starting Claude (also puts stale jobs back in
the queue). With `worker` the PC is recorded as alive (`iti_ai_workers`, shown on `program_ai.php?queue=1`: online = seen in 5 min or
working a job). An answer with `queued: 0` is not written to the audit log.

#### `ai_program_jobs` (GET)
`status?` (one of the statuses; default: open + changed in the last 7 days), `limit?`; or `job_id` → that job + `context`.
Job: `id, request_id, customer_name, folder, status, program, requested_by, spec, spec_lines[], messages[] {at, from seller|worker,
user, text}, result, error, attempts, claimed_by, created_at, updated_at, validated_by, validated_at`.

#### `ai_program_usage` (GET)
`period?` = `week` (default, from Monday) | `lastweek` | `30d` | `all`. The "Use per seller" table of `program_ai.php?queue=1`
(5 Dec 2026, `aij_usage_by_seller()`): every active seller (user whose agent owns requests of the last 90 days) + any user who used it.
→ `{ok, period, label, from, to, rows [{username, name, jobs, requests (distinct), validated, done, needs_info, open (queued + working),
failed, cancelled, last_job, ai_calls, ai_cost (ITI AI buttons, `iti_ai_usage` status ok), chats (`iti_ai_chats`)}], total,
system {ai_calls, ai_cost, who[]}}` — `system` = automatic calls (booking gate worker, the Agent API user, no user), not in rows / total.

#### Cloud fallback (5 Dec 2026)
When no PC worker is free, GitHub Actions (`.github/workflows/ai_program_cloud.yml` → `tools/ai_program_cloud.py`, started by the Hub's every-minute cron)
runs the same skill with Claude Code on the Anthropic API credits. Logic `aij_cloud_*()` (iti_ai_job_service.php) and
`modules/iti/includes/iti_ai_files_service.php`. Cap per month: `AIJ_CLOUD_CAP_USD` (50) or `AI_PROGRAM_CLOUD_CAP` in includes/config.php (0 = off).

##### `ai_program_cloud_gate` (GET)
→ `{ok, go, reason, job_id, waited_min, pcs_online[], month {runs, cost_usd, cap_usd}}`. `go` only when the oldest queued job waited
5 min (since it entered the queue), no worker whose name does not start with `cloud` was seen in 5 min (off, or busy on another job), no cloud run is
working, and the month's cloud cost is under the cap.

##### `ai_program_cloud_cost` (POST D)
`job_id`, `cost_usd*` (Claude Code `total_cost_usd`), `turns`, `model`, `outcome` (the job status after the run), `run_url`,
`started_at`, `note`. → `{ok, id, month}` (table `iti_ai_cloud_runs`, shown on `program_ai.php?queue=1`).

##### `ai_files` (GET / POST D for put)
Dropbox through the Hub's token, for the cloud worker only — two places:
- `area: "contracts"` (read only, under `/000_Contracts`): `op: "list"`, `path` (relative, `""` = root) → `path, folders[], files[]
  {name, size, modified, rev}`; `op: "get"`, `path` of a pdf / xlsx / xls / docx / doc / txt / csv → `file {path, name, size, rev,
  modified, content_b64}`. No `..`.
- `area: "calc"`, `job_id*` of a job in status `working`: `op: "list"` → the `*Calc*.xlsx` of its request folder; `op: "get"`, `name`
  → `file` as above; `op: "put"`, `name`, `rev*` (of the get), `content_b64*` → overwrites that existing Calc only if still at `rev`
  (409 otherwise: get again). Dry run → `would_put`; `"confirm": true` → `saved {path, size, rev}`.
- `area: "partner"` (8 Dec 2026, read only), `job_id*` of a `working` partner job: `op: "list"` → `files[] {name, kind program|price}`
  (the seller's uploads, `spec.partner.program_doc` / `price_doc`); `op: "get"`, `name` = one of them → `file` as above.
Files up to 20 MB. The audit log keeps names and sizes, never the content.

#### `ai_program_claim` (POST)
`worker?` (name in the log), `job_id?` (default: the oldest queued). → `job` (null = queue empty) + `context` {`request` {id,
customer_name, status, folder, seller, dropbox_path, channel, group_folder}, `price_level` (as `price_level_for_request()`),
`requested_by` {username, name}, `lodge_costs[]` (costs on file for the lodges of the spec, valid on the start date)}.
409 when `job_id` is not queued. `spec`: `program` (label for `copy_program`), `base_calc` (30 Nov 2026: a Calc the seller
already made in the request folder — the worker starts from it, no `copy_program`, day numbers = its days; null = template), `start_date`, `dates_indicative`, `lang`,
`pax` {adults, teens, children, teen_ages[], child_ages[]}, `rooms` {double|twin|triple|single|family|quad: n},
`lodge_changes[]` {day, lodge {id|null, name}}, `remove_days[]`, `add_nights[]` {after_day (0 = before day 1), nights, where, lodge},
`activities[]` {day, activity {id|null, name}, where_when}, `beach` {destination, nights, own_arrangement, hotel, meal_basis, flight,
transfer}|null, `notes`. Day numbers = the template's day rows (row 17 = day 1), before removals / additions.
`partner` (8 Dec 2026) {destination (Kenya…), name (BTG…), program_doc, price_doc|null (paths relative to the request folder, both
in `partner/`; the price = the partner's mail — .eml / .msg / PDF, or a .txt of the text the seller pasted — or an invoice),
calc_uploaded (original name of the Calc the seller uploaded, saved as `base_calc`)|null} or null: a trip run by one partner —
`program` is '', no lodge / day / activity / beach changes; `context.partner_files` {program, price} = full Dropbox paths,
`context.partner_min_markup` (0.18: price to the client ≥ partner's net × 1.18, total and per person — skill §P).

#### `ai_program_update` (POST D)
`job_id*`, `status*`: `working` (heartbeat, `note?`, `phase?` = `read` | `calc` | `program` | `texts` — the step bar on
`program_ai.php`, 1 Dec 2026; without it the page guesses the phase from the note's words) | `needs_info` (`question*` → mail to the seller with the link to answer) |
`done` (`result*` {`calc_file*`, `program_id*`, `calc_path`, `sheet`, `price_pp`, `price_level`, `pax_base`, `total`, `margin`,
`summary`, `lodge_costs[]` {lodge, amount, basis, source, confirmed}, `warnings[]`} → mail "check the Calc") | `failed` (`error*`
→ mail to the seller, cc Roberto). The job must be `working` (409 otherwise). Dry run returns `would_set` and the `mail`
{to, cc, subject, body}; `"confirm": true` saves and sends (`mail.sent`). To: who asked; cc: the request's seller when another user.

#### `iti_alias_propose` (POST D)
`request_id*`, `type*` (lodge|activity|route), `text*` (the Calc text), `lodge_id` (+ `meal_basis`) | `activity_id` |
`transfer_route_id` / `flight_route_id`. A mapping **for this booking only**, like the staff on the Hub page (pending proposal,
approved for everyone in ITI → Aliases or `iti_alias_decide`). The AI worker uses this, never `iti_save_alias`.

#### `lodge_costs` (GET)
`lodge_id?`, `q?` (name), `date?` (valid on), `status?` (proposed|confirmed|approved|rejected; default all but rejected).
→ `basis` (labels) + `costs[]` {id, lodge_id, lodge_name, valid_from, valid_to, basis (pppn|room|pp_stay|other), meal_basis,
room_type, amount, currency, extras, source_path, source_page, status, job_id, proposed_by/_at, decided_by/_at, note};
approved / confirmed first. Lodge costs are not otherwise in the Hub: they come from the contracts in `/000_Contracts`.

#### `lodge_cost_propose` (POST D)
`rows[]*` {`lodge_id?`, `lodge_name*` (or lodge_id), `valid_from*`, `valid_to*`, `basis*`, `amount*` (> 0), `currency?` (USD),
`meal_basis?`, `room_type?`, `extras?` (child policy, single supplement, levies), `source_path*` (the contract), `source_page?`},
`job_id?`. Status `proposed`; the seller's validation of that job turns them `confirmed`; Roberto approves / rejects on
`program_ai.php?queue=1`. A row identical to one on file (not rejected) is skipped → `{added[], skipped[]}`.

### `pipeline_list` (GET)
The sales Pipeline board (Hub → Pipeline) as data — same rules as the page (`pl_fetch()` / `pl_column_for()` in
`includes/pipeline_service.php`). Columns `new` (NEW), `wip` (WIP), `quoted` (QUOTED), `hot` (HOT), `booked`
(CONFIRMED). The column comes from the status; only WIP and HOT are manual (`requests.pipeline_column`): Inquiry → NEW
(WIP if moved there), Quoted → QUOTED (HOT if moved there), Hot / Hot-Quoted → HOT, Booked without `_CK` and trip not
started → CONFIRMED, `_CK` → off the board.

Filters: `agent` (id / username / name, as `reassign_request`; default all), `channel`, `year` (received), `column` (one
or a comma list), `include_parked` (Parked requests in an extra `parked` column, see [Parked](#status-parked-waiting-for-the-agency)), `stale_days` (only cards whose last activity is at least N days old), `limit` ≤ 200 (cards returned;
the column totals count every matching card).

→ `{columns: [{key, label, count, value_usd}], count, total, cards: [{id, customer_name, column, status, pipeline_column,
agent, agency, channel, folder, destination, period, pax, value_usd, date_received, start_date, assigned_at,
last_activity_at, days_since_activity, summary_next_step, waiting_on, has_ck}]}`. `last_activity_at` as in
`find_requests` (latest timeline event, summary or note); `days_since_activity` counts from it, else from `assigned_at`,
else `date_received`. `summary_next_step` / `waiting_on` come from the request summary (`summary_set`).
Sorted by column, then oldest activity first (the ones to chase on top).

```bash
curl -sA "$UA" -H "$H" "$U?action=pipeline_list&agent=rdesibi&year=2026"
curl -sA "$UA" -H "$H" "$U?action=pipeline_list&column=quoted,hot&stale_days=7"
```

### `pipeline_move` (POST)
**Dry-run unless `"confirm": true`.** Same effects as a drag & drop on the board (`pl_move()`).
`request_id` **or** `request_ids` (max 50), `column` (`new` | `wip` | `quoted` | `hot` | `booked` | `parked`).
`parked` parks (Inquiry / Quoted / Hot-Quoted / Lost only); a Parked card moved to new / wip / quoted / hot leaves Parked.

- Sets `pipeline_column` and the status of the column: `new` / `wip` → Inquiry, `quoted` → Quoted, `hot` → Hot-Quoted.
  A status change logs a `status_change` timeline event.
- `booked` (CONFIRMED) only moves the card — it **never books** anything (bookings: `confirm_booking`).
- Booked / Cancelled keep their status (a Booked card stays CONFIRMED until `_CK`: reported `unchanged` + `note`).
  **Lost → 409** "reopen with set_request_status first".
- A card that would stay in the same column with the same status → `unchanged: true`, nothing written.

Response: `{ok, dry_run, column, to_change|changed, unchanged, failed, results, rule}`; each result is
`{id, ok, customer_name, column_from, column_to, status_from, status_to}` plus `unchanged`, `note` (the card does not end
up in the requested column) or `error`. All ok → 200; some failed → 422; a single id that fails → its own code.

```bash
curl -sA "$UA" -H "$H" -X POST "$U?action=pipeline_move" -d '{"request_ids":[3101,3102],"column":"quoted"}'   # dry run
curl -sA "$UA" -H "$H" -X POST "$U?action=pipeline_move" -d '{"request_ids":[3101,3102],"column":"quoted","confirm":true}'
```

Not built yet (ask Roberto first): a follow-up date per request (`next_followup_at`) and a "to chase" list (today in memos /
`summary_set.next_step`), probability / weighted value per column.

### `list_standard_programs` (GET)
Program codes by group (`DumaShort`, `BeachDumaShort`, …) and the Confirm Safari `destinations`.
A program with a `disabled` reason (template missing in Dropbox) is not copied: `copy_program`
lists it under `disabled`. The switch-off list is `bs_std_programs_disabled()` in `booking_service.php`.

### `copy_program` (POST)
`request_id`, `program` (or `programs: [...]`), optional `prognum` (int or string; default: next free number;
`2` / `"2"` → `02`). Files are named `NN_<customer part>_<dst>`, customer part = `<customer>(<agency>-<agent>)`
(`fs_name_core()`): the same base in a `/2026/` folder and in a confirmed `/001_Safari/…_START…` folder, e.g.
`02_EU0210(EuphemiaLabTravel-PS-Roberto)_BeachDumaShort_Calc.xlsx` (since 22 Nov 2026; before, a copy into a confirmed
folder carried the whole folder name). Returns `prognum`, `copied`, `skipped` (already there), `missing` (template not found), `unknown`.
`with_word` (bool, default **false**, 9 Dec 2026 — Agent API only; the Hub page "Copy Programs" still copies Word + Calc):
false / omitted → only the programme Calc (`NN_<customer part>_<Prog>_Calc.xlsx`) is copied; the old Word template is not
(the client programme Word is made by ITI, `iti_document`) and its would-be name is listed in `not_copied_word[]` (not in
`missing`). A programme with no Calc template → `missing` "<label> — no Calc template — pass with_word: true" (422).
`true` → Word + Calc, as before.

### `get_rates` (GET)
`program?` (e.g. `DumaShort`), `q?` (alias `search`: filters flights **and** activities), `route?` / `activity?`
(filter one list only), `date?` (default today). Every word of the filter must match ("Arusha Zanzibar" → routes with both);
the reply echoes `filter {route, activity}`. Flights match route / origin / destination / airline, activities name / category / notes.
- `program.sheets[]`: prices read from the program's **Calc template** (the single source of truth),
  per pax sheet: `rack` (H9), `sto` (H10), `single_suppl`, `teen_discount`, `child_discount` (the H cell next to the
  "single supplement" / "teenager discount" / "child discount" label in column I: single in row 11 or 12 depending on the template, teen 13, child 14),
  and since Nov 2026 `cost` (B6:B8), `pax_total` (B1), `stospec` = the **published** STOSPEC price when a STOSPEC Calc exists in
  `/2026-27/STOSPEC/` (its F9 per pax sheet; file `<Name>_Calc.xlsx`, `<Name>_CalcSTOSPEC.xlsx` or `<Name>STOSPEC_Calc.xlsx`;
  `stospec_source: stospec_calc`, `program.stospec_template`), else computed (cost × 1.14 ÷ pax, rounded up to 5 USD; 1.16 on GRP
  files; `stospec_source: formula`); `stospec_formula` = the computed one always (e.g. Gran Safari: published 4255, computed 4250),
  `sto_formula` (the same at the sheet's D2) and `sto_check` (`sto_formula` = typed H10; `false` = the template's typed STO and
  its costs disagree — check the Calc before quoting). `program.template` = the file read: the season folder
  (`/itineraries/SafariClassic/it/Agenzia/2026-27/`) wins over the standard template; `program` also takes a sample's Calc code
  (`Kiboko`, `MigrazioneEstate`, `Simba3`). `program.grp`, `program.stospec_markup`.
- **Price levels** (agency `price_level`, see `list_agencies`): RACK 25 % direct clients, STO 18 % standard agencies (default),
  STOSPEC 14 % partners (GRP 16 %), custom ≥ 12 %. Quote at the agency's level; below it only with Roberto's ok.
- `flights[]`: `route`, `cost_pp` (rate_pax — what we pay, written in the Calc), `sale_pp` (sale_pax — price to agency) valid on `date`.
- `activities[]`: activities / transfers / safari-fixed with `cost` (rate), `sale`, `per` (pax|fixed).

The existing rates in Hub → Pricing → Jeep, Activities & Flights are **costs** (quotes add the markup on them); the new "Sale" column holds the price to the agency.

### `update_rate` (POST)
`type` (`flight`|`activity`|`jeep`), `id` (from `get_rates`), and any of `cost` (what we pay — `rate_pax` / `rate`),
`sale` (price to agency; not for jeep), `valid_from`, `valid_to` (YYYY-MM-DD or null), `active` (bool), `notes`.
Returns `before` / `after`; dry-run unless `"confirm": true`.

### `add_flight_rates` (POST)
`routes[]` as `replace_flight_rates`, appended to the price list (other rows untouched; a row with the same `route` and
`valid_from` is skipped and reported). Dry-run unless `"confirm": true`.

### `replace_flight_rates` (POST)
`routes[]` `{route, origin, destination, airline?, cost, sale?, valid_from, valid_to?, notes?}` — replaces the whole
`flight_routes` table (price-list update). Old rows are returned as `old_rows_backup` (and kept in the audit log).
Dry-run unless `"confirm": true`.

### `fill_calc` (POST)
Fills the booking's `NN_<folder>_<Prog>_Calc.xlsx` server-side (PhpSpreadsheet) with the house rules,
recalculates, and verifies the result the way the Hub parser reads it. **Dry-run** (built and verified
on a copy) unless `"confirm": true`; then uploaded with Dropbox `mode=update` + `rev` (409 if the file
changed meanwhile, e.g. saved from Excel), re-downloaded and re-verified.

| Field | Rule applied |
|---|---|
| `pax_sheet` (or `adults`/`teens`/`children`) | the other pax sheets deleted (names with trailing spaces handled); `RECAP` and non-pax sheets stay (GRP quotes). In a group calc only bare `NPAX` sheets go, client sheets like `1PAX Cacioli` stay. Kept-sheet formulas pointing at a deleted sheet → warning (#REF!) |
| `keep_sheets` `["3PAX"]` | sheets kept even if they are pax sheets (422 if not in the Calc) |
| — | H6:I14 cleared |
| `price_components` `[1625,255,70]` | F9 = `=1625+255+70` (never a hardcoded total). An item may be arithmetic on numbers only (`+ - * / ( )`, no cells), to show where a price comes from: `[124,"90/6",255,"140/6","258*5"]` → `=124+90/6+255+140/6+258*5`. Anything else → 422 |
| `august_supplement` `true` | adds `35 × safari nights` between 1 and 25 August to F9 (beach nights excluded: from `mid_date`, else Zanzibar/coast names in B/K). `false` = does not apply (no warning) |
| `start_date` | A17 = date; A18+ `=SUM(A{n-1}+1)` extended to the last day, same format |
| `days[]` | from row 17 + `row_offset`; each: `label` (B), `flight` = route id/name → C `=<cost_pp>*$B$1` from the rate table (or `flight_cost_pp`, warned if not in the table), `park_fees` (F) + `park_fees_desc` (G), `activity` `{rate: name/id}` (cost from table) or `{amount, desc}` → H/I, `accommodation` (J), `hotel` → K, `repeat` n (every value copied to each repeated row) |
| `null` on any day field | **`null` = empty cell(s)**, a field left out = the template's value stays. Works for `label` (B; also `""`), `flight` / `flight_cost_pp` (C; `flight_cost_pp: 0` too, no warning), `jeep` (D), `drinks` (E), `park_fees` (F), `park_fees_desc` (G), `activity` (H and I), `accommodation` (J), `hotel` (K) — on every row of a `repeat` too: e.g. 4 beach nights `{"repeat":4,"label":"Znz","flight":null,"activity":null,"accommodation":"=218*$B$1","hotel":"Royal Zanzibar"}` |
| `days[].accommodation`, `days[].park_fees`, `days[].jeep` (D), `days[].drinks` (E) | a number (`279`) or a formula on numbers and cells (`"=279"`, `"=(250+71)*$B$1"`). Changing `hotel` on a template row without `accommodation` → warning "hotel changed, J cost left from the template (Kifaru 1054)" |
| `keep_extra_rows` | default `false`: the template day rows **after the last row written by `days[]`** up to the Totals row are emptied in A–K (date cascade, label, costs, descriptions, hotel; formatting, L–O and the Totals sums untouched) and listed in `cleared_rows[]` — a 7-day trip on an 11-row template no longer reads to the template's last day. `true` keeps them (rare). No `days[]` → nothing cleared |
| `notes` `["Quote STO 3135 pp", …]` | price notes (quotes given to the agency) in column M from M1 down to the row above the day header (M1:M15 on the standard templates); `[]` / `null` empties that area, left out = unchanged. Never in EXTRA DETAILS (client data for the staff) nor L–O of the Totals row (they enter B7/B8). M cell with a formula → 422. `read_calc` returns them as `notes[]` |
| `no_jeep` `true` | beach-only stay on a safari template: clears jeep (D) and drinks (E) on every day row; `days[].jeep` / `drinks` still win. Totals and the summary cells are recalculated |
| `days[].activity.amount` | a number or a formula, as above (`"=50+(50+15)*$B$1"`) |
| `total_price` (F10), `total_price_note` (G10) | when costs are added after the per-person total: `"=F9*$B$1+100"`, `"Inc Dar transfers"`. Not given = the template's F10 / G10 stay; `total_price_note: null` clears G10 |
| `guests[]` `{name,title,country}` | rows 43+ A/B/F, upper case; country ITALY inferred for -PS/-LAM/-ELE agencies |
| `room_type` | A37; default `1 DBL` for MR+MRS |
| `adults_teen_chd` | A35; default "2 adults" |
| `arrival`, `departure` | A51, A56. **Only these two** → details-only mode, below |
| `mid_date` | first beach night, for the hotel-on-every-beach-night check |
| `file` | which Calc if the folder has several (GRP member with no Calc of its own: the group folder's Calc, warning) |

Returns `kept_sheets[]` / `removed_sheets[]`, `f9` (the formula written), `f10` (`"=F9*$B$1+100 → 3500"`), `august_supplement` `{safari_nights[], pp_per_night, amount_pp, added}`,
`rows[]` `{row, date, cells {B…K}, changed[]}` — every day row as written (formulas as `"=215*$B$1 → 430"`)
and the columns this call changed, to review before `confirm` —, `cleared_rows[]` (template rows emptied after the last day,
e.g. `[24,25,26,27]`), `notes[]` (when given) and `verify`: `passed`, `checks[]` (see below),
`price_to_customer`, `total_price`, `total_costs`, `margin` (B10), `to_price_pp` (D10) — all read on the filled pax sheet,
also when RECAP is kept. HTTP 422 if a check has level `error`.
**Only the flights (22 Dec 2026).** A body with just `arrival` and / or `departure` (+ `request_id`, `file`, `pax_sheet`, `confirm`) writes those
cells and nothing else, for a booking already priced: no `price_components` / `start_date`, no H6:I14 clearing, no sheet deleted, no
recalculation (written in the sheet XML, `calc_details_service.php`). E.g. `{"request_id":2987,"arrival":"ET 815 ADD-JRO 07FEB 10:45","departure":"ET 814 JRO-ADD 16FEB 19:10"}`.
Row = the one below the title "ARRIVAL … DETAILS" / "DEPARTURE … DETAILS". Returns `mode: "details"`, `sheet`, `changes[]` `{field, cell, from, to}` and
`verify` (the cells hold the text, every other cell and formula unchanged; checked before the upload and on the file read back). Dry-run unless
`confirm`. 422: more than one pax sheet or a group Calc without `pax_sheet` (the sheets are listed), title not found; 409: file changed meanwhile;
400: empty text. Rule errors already in the Calc are `warnings[]`, never a refusal. Timeline: `calc_update` "Flights updated in the Calc".

fill_calc adds two checks: `error` a night with a hotel in K but J empty or 0 (except "own arrangement", and the camps / huts of a climb — rows
"Kili1…", "Meru1…", "Marangu1…" in B — when that run of rows has the climb's cost in H; a real hotel on a climb row, "Kili6 | Arusha Explorers", still needs its J);
`warn` safari nights between 1 and 25 August with no supplement in `price_components` and no `august_supplement`.

### `read_calc` (GET)
Read-only. `request_id`, optional `file` (which Calc if the folder has several), `sheet` (pax sheet
name). Reads the booking's Calc (no PhpSpreadsheet needed) and returns:
`file`, `calc_path`, `calc_rev` (Dropbox rev — compare later to spot changes), `sheet`,
`pax` `{adults, teen, child, tl, total_guests, tl_source?}` (adults / teen / child = paying pax, B2–B4; `tl` = free Tour
Leaders, found in the sheet name "8PAX+1TL(9PAX)", the pax text "8 paying + 1 TL", or H4 "TL costs" + the guest list;
`total_guests` = paying + TL), `jeeps` (B5), `pax_text` ("3 adults"), `room_config` (A37), `extra_details`,
`start_date`, `end_date`, `nights`,
`days[]` `{row, date, label, flight_cost, park_fees_desc, activity_desc, hotel_text, invoice, checked}`,
`guests[]` `{name, title, dob, country, tba}` (no passport numbers), `guests_tba`, `arrival`, `departure`,
`price_to_customer` (F9), `price_total`, `price_sto`, `notes[]` (text in column M above the day header — `fill_calc` `notes`), `warnings[]`.
- Day dates = the hard-typed date (A17, or a date typed later after a gap) + row offset; a formula's
  saved value is only compared (warning if different).
- Several pax sheets: the one whose name contains **CONF** is read (warning); none or several
  marked → 422 "not finalised".
- Group calcs (RECAP sheet): pass `sheet` = the client's own sheet (`"1PAX Cacioli"`: that client's days,
  guests and flights) or `"RECAP"` (the whole group: every client's guests and flights). Without `sheet` → 422
  listing the client sheets.
- **GRP member** (client sub-folder of a group): no Calc in its own folder → the group Calc in the group
  folder above it (warning; `file` is looked up there too). `folder` stays the client folder, `calc_folder`
  is where the Calc was found. A group Calc found there without `sheet` → the client's sheet (named like the
  customer, or the only client sheet / the only `…PAX…` sheet); no match → 422 listing the client sheets. Same rule in `fill_calc`,
  `booking_check`, `iti_calc_plan` / `iti_final_from_calc` (documents are still saved in the client folder).
- `flight_cost` is the saved FLIGHTS amount of that day (e.g. `=215*$B$1` → 430 for 2 pax).
- **Calc file names** (9 Dec 2026; `sc_is_calc_name()` / `sc_calc_prefer_fixed()` in `safari_check.php`, used by
  `calc_pick_file()`): top-level `*_Calc.xlsx` or `*_Calc_FIXED.xlsx` (Calc repaired / re-saved by SafariCheck or by hand).
  Never `old/` (nor its `*_Calc_FIXED_<date>.xlsx` backups), `~$` lock files or Dropbox conflicted copies. Same progressive
  number with both names → the `_FIXED` one, warning naming both (`candidates` leaves the plain one out; `file` still
  accepts it by its exact name). Otherwise as before: highest number, client folder then group folder. A `_FIXED` file
  read → warning `Calc is a _FIXED file (…)`; `file` returns the real name, and `fill_calc` writes back to that same
  file (`copy_program` still creates `_Calc.xlsx`). Same rule in `fill_calc`, `booking_check`, `iti_calc_plan` /
  `iti_final_from_calc`, the gate, Safari check, Payments / invoices / Operations Calc readers.

### `booking_check` (GET)
Read-only, for the Cowork skill `booking-check` (verify a booked safari). `request_id`, optional
`file`, `sheet` (as `read_calc`; a group calc is read on `RECAP` by default). Returns:
- `folder`, `group_folder` (GRP member: the group folder, its evidence is listed too), `local_folder`
  (`C:\Dropbox\…`, where Cowork reads the files and writes `booking-check.html`), `customer`, `status`, `payment`;
- `calc`: as `read_calc` without `days` (file, sheet, pax, room_config, arrival/departure, guests, warnings);
- `services[]` in date order:
  `accommodation` `{name, check_in, check_out, nights, own, calc_invoice[], calc_checked[], rows[]}`
  (consecutive nights in the same hotel; `own` = The Orangi Collection → booked in ResRequest, evidence
  is the "SV" file), `flight` `{date, route, cost, rows}`, `transfer` / `activity` `{date, text, route, rows}`
  (one per ACTIVITY DESC item; in-house items — emergency, medivac, lunch boxes, hot lunch, Olduvai, church visit, and the
  activities organised by the safari guide — town / city tour, Iraqw and Maasai bomas, Mto wa Mbu, Materuni, Lake Eyasi
  (Hadzabe, Datoga), Lake Natron, Napuro / Napuru, Lake Duluti walk / canoe (not transfers), guide / driver accommodation paid on the spot, Kilimanjaro / Meru climb (the camps / huts on those routes, `BC_TREK_CAMP`, are no `accommodation` either) — skipped; `activity.own` = run by our lodges, e.g. "Natural Walk" at Marera);
- `evidence[]` `{scope own|group, path, name, ext, size, old}`: every file in `invoices/` and `bookings/`
  (any format; `old` = inside an "old…" sub-folder). Old binary Excel `.xls` (not in old/; Butiama Beach pro-formas) also
  carry `text` — the cell text the booking gate reads ("Row N | A: … | B: …", date cells as YYYY-MM-DD, passport / DOB
  stripped) — or `read_error` ("Excel .xls could not be read (…) — save it as PDF and re-run.");
- `summary`: services per type, `evidence_files`, `stays_without_invoice_or_checked`.
The INVOICE amount sits on the first row of a block, and one invoice may cover several services
("ARUSHA, MARERA & KIFARU - SV", one transfer mail for all transfers): match by content, not by name.
Since 13 Nov 2026 services also carry `cost` (stays: column J summed over the block; activities: column H of the row,
on its first supplier activity) and evidence files their Dropbox `hash`. **Calc annotation rows**: a row under the day
rows with text in the HOTEL column and INVOICE / CHECKED marks but no date and no cost (Cavalli row 22 "Flight link |
Invoice$290 | Glady") is not a service: its marks go to the service it names (flight words → the nearest flight above;
else a service sharing a word; else the nearest one above) in `calc_invoice` / `calc_checked`, the service gets
`annotations[] {row, text, invoice, checked}`, and `calc.warnings` says "move INVOICE / CHECKED to the service row".
**Undated rows, one rule everywhere** (`calc_skipped_kind()` in `calc_reader.php`; `calc.skipped_rows[].kind` in `read_calc`): `lost_day` = a
lodge with a cost in J and no date (the only error, also in `iti_calc_plan` / `iti_final_from_calc` `review.errors`), `annotation` = as above
(warning), `trip_item` = no hotel text, a cost of the whole trip such as MEDIVAC row 21 (never a day, nothing reported), `note` = hotel text with
no cost and no marks (warning).

### Booking gate — `gate_status` (GET), `gate_run` (POST)
The AI booking check the booking team runs from the Hub before a folder leaves `_PROGRESS` (handoff 12–13 Nov 2026;
`includes/booking_gate_service.php`, panel on the request page, CK tracker badge, Booking follow-up filtered on a request,
admin page `booking_gate.php`). Same rules as the skill `booking-check`; the documents are read by the AI (extraction only:
dates, pax, rooms, meal plan, legs, amounts — never passport numbers or dates of birth, stripped again in PHP) and judged by PHP.
A run: collect (Calc services + `invoices/` / `bookings/` files) → documents read by `cron_booking_gate.php` (cron-job.org every
minute, token as `ck_cron.php`) or by the open panel → evaluation → `booking-check.html` in the folder (overwritten) → Booking
follow-up lines type `gate` (source `gate_check`, `details.blocking`), booking lines owned by the user who tried the status
change / ran the check (the CK booking owner is set to that user when empty), sales → CK owner, accounts → Roberto. **No memo**
(Roberto, 27 Nov 2026): the result is on the request panel, `booking-check.html`, Booking follow-up, CK badge and timeline. Documents already read (same Dropbox `content_hash`) are never sent again; tokens and cost per run.
- `gate_status` — `request_id`; optional `stale=0` (skip the Dropbox comparison). Returns `state`
  (`none|queued|running|passed|stale|blocked|error|overridden`), `allowed`, `reason`, `run {id, docs_total, docs_done,
  blocking_count, warning_count, tokens_in, tokens_out, cost_usd, model, …}`, `blocking[]`, `warnings[]` `{issue, label, text,
  audience, service_date}`, `report_path`, `enforced`, `tag` (`PROVISIONAL` / `PROGRESS` / `DEPOSIT` / `BALANCE` / `BALANCE-CASH` / `PAID` / `CANCELLED` / `''`), `in_scope` (always true:
  groups too since 24 Nov 2026), `group_folder` (GRP member: the parent the shared check runs on, else null).
- `gate_run` — `request_id`; dry-run unless `"confirm": true`. Queues a run (an active one is returned, `existing: true`);
  no Calc / several CONF / old quotes → the run ends at once, blocked `calc_not_clean`. A GRP member queues its group's check.
- **Older Claude-check lines** (24 Nov 2026, `followup_gate_supersede_ck()`): a complete run (every document read, Calc readable)
  removes the `claude_check` source from that booking's open **booking**-audience lines the gate does not report (no `gate_check`
  source); a line left with no source closes `auto_resolved` (event "not reported by the booking gate run N"). Sales / accounts
  lines and the final-program / deposit / balance lines are left alone; a later Claude check reporting it again re-opens the line.
- **The gate**: `rename_folder` and `update_folder_status` giving a private folder its first payment tag (`_DEPOSIT` / `_BALANCE` /
  `_BALANCE-CASH` / `_PAID`) — from `_PROGRESS` only (Roberto, 27 Nov 2026: from no tag — e.g. a GRP member folder — or between
  payment tags the accountant is never stopped) — **or a
  private folder leaving `_PROVISIONAL` for any other status** (a payment tag, no tag, `_CK` added — also from the CK tracker)
  except `_CANCELLED`; **toward `_PROGRESS` is always free, from any status** (Roberto, 13 Nov 2026) → **409 also on the dry run** (`booking_gate` in the body) unless the latest run is `passed` and not
  out of date (Calc or evidence changed since) or `overridden`. **A `_CANCELLED` private folder can only go back to `_PROGRESS`**:
  any other move is refused by rule (409, `state: cancelled_rule`, "A cancelled folder can only go back to PROGRESS, or to the inquiry root as a quote …"), even with a passed check. Same refusal on every Hub path (BackOffice Rename / Change status,
  invoice "Update Folder", request edit form). **Exception — reopen as a quote** (Roberto, 17 Nov 2026; request 2837): `_CANCELLED` →
  no status tag is allowed when all hold: (1) the destination is under an inquiry root (`DROPBOX_BASE_PATH` = `/2026`, or the next
  year), not `/001_Safari`; (2) the new name is the inquiry form `<Customer>(<Agency>-<Agent>)` (no `MM_DDMON_` prefix, START / END,
  status tag or `_CK`); (3) the request is not a group and its Hub status is `Cancelled`, `Quoted`, `Hot-Quoted` or `Inquiry` (never
  `Booked`). Only the paths that know the destination apply it: `rename_folder` / BackOffice Rename with `current_path` (re-link of a
  folder already moved into `/2026`) and `reopen_cancelled` / request page "Reopen as quote" (`bg_reopen_quote_ok()`). The Java BackOffice endpoints (`api_rename_folder.php`, `api_update_status.php`)
  rename on disk first: they cannot refuse — timeline + a run started (`booking_gate_warning`).
  A refused attempt with no usable run starts one. Later moves (DEPOSIT → BALANCE → PAID) are not gated.
- **GRP participants carry their own tag** (27 Nov 2026): Create GRP / Add to GRP name the participant's sub-folder
  `<Customer>(<Agency>-<Agent>)_PROGRESS` (`bo_grp_member_name()`); its PROGRESS → first payment tag is gated like a private
  folder, and a member in PROGRESS / PROVISIONAL does not count for the parent's tag (`grp_client_tag()`). The shared group run
  keeps in its snapshot `member_scope` = which client sheets each RECAP service is in (`bg_member_scope()`: same type / dates /
  text in some sheets but not all, or a Calc label naming the participant "Zanzibar (Bonfante)"): for a member, a blocking item
  on a service of **other** participants only becomes a warning "(Not this participant — sheet)" and the member's state can be
  `passed` while the run is `blocked`. Services in every sheet or in none (texts differ) stay the group's and block everybody.
  A service of some participants only is checked against **their** pax (sum of their sheets' paying pax), and the group's room
  list does not apply to it (FlavioMarioni, 27 Nov 2026).
- **GRP: one RECAP stay with two lodges** (28 Nov 2026, `bg_split_stays()`): a hotel text such as
  `Airport Planet Lodge HB (Florio) + Arusha Explorers HB (Marioni)` is two stays on the same nights, one per part, each scoped
  to its participants as above (pax, rooms, cost = their sheets' column J; cost not found → amount not checked, note). Split
  only on a `+` outside brackets and only when every part names someone in brackets: `Arusha Explorers HB (Florio 1 DBL +
  Marioni 1 SGL)` / `Marera View Lodge (1 DBL + 1 SGL)` stay one stay. A document of another Calc stay on the same nights is
  that stay's, never `booked_differs` for this one.
- **Day room on the departure day** (28 Nov 2026, all folders): a last Calc row "… day room" of the same lodge as the stay
  ending that day (`bc_services()` `day_room`) lets the document end one day later (day room booked as one more night) — note,
  not `stay_dates`.
- **GRP follow-up lines** (28 Nov 2026): the run's lines go on the member it was started from; when a group run finishes, the
  open gate lines of the **other** members (an older run of the same check) close as `auto_resolved`. One set of open gate
  lines per group, whichever participant runs the check.
- `grp_member_tags` (GET dry run / POST with `"confirm": true`; `includes/grp_member_service.php`): participants (Booked, sub-folder
  inside a group parent) whose sub-folder has no status tag → `[{request_id, customer, folder, group_folder, group_tag,
  payment_status, tag, new_name}]`, tag = their `payment_status` (Deposit → DEPOSIT …) else PROGRESS. Optional `request_ids`
  (array or comma list) and `tags` `{request_id: TAG}` to override. Confirm renames the sub-folders (ids kept), updates
  `practice_code` / `dropbox_url` (payment_status untouched), timeline note → `renamed[]`, `errors[]`.
- **GRP folders** (24 Nov 2026): one check per group, on the group parent — its single Calc read on `RECAP` (the whole group;
  the per-participant sheets only say whose services are whose, see above) against the parent's `invoices/` + `bookings/`. The run is shared by every member
  (any member's `gate_status` / `gate_run` / CK badge sees it); `booking-check.html` goes in the parent. BackOffice "Apply
  (group)" and a member's own status change are gated the same way. A supplier block with more pax / rooms / seats than the
  RECAP is `group_block` (a note) until the release date, arrival − 60 days, then blocking ("release the unsold rooms /
  seats"); the invoice amount of that service follows the same rule. Fewer pax than the RECAP always block. The cancelled
  rule and the reopen as a quote still do not apply to groups.
- **Enforced** since 13 Nov 2026 (Roberto: block from day one). `define('BOOKING_GATE_ENFORCE', false)` in includes/config.php
  = shadow mode: runs, reports and lines work, the status change is allowed with a warning. **Force unlock**: any logged-in Hub user
  (since 23 Dec 2026; before, Roberto only), on the request page, reason required, name + reason in the timeline; not through the API.
- **Formats read**: PDF, images (jpg / png / gif / webp), Word `.docx`, Excel `.xlsx` / `.xlsm` / `.xls` (old binary Excel
  97–2019, `xls_reader.php`: cell text, date cells as YYYY-MM-DD), `.eml` (+ up to 5 PDF / image attachments), `.txt` / `.csv` /
  `.html`, Outlook `.msg` best effort. Anything else, or a file that cannot be read (damaged, password-protected, Excel 95 …):
  status `error`, warning `doc_unreadable` and the report section **Documents not read** (file, reason, "save it as PDF" hint);
  a service with no other document stays `*_missing` (blocking) and its text names the file not read.
- Config: `ANTHROPIC_API_KEY`, optional `ANTHROPIC_MODEL_EXTRACT` (default the ITI model). Calls go through `iti_ai_call()`
  (action `booking_gate`): the Hub's monthly AI limit applies (ITI → Settings → AI), not the person's own limit.

| issue | blocks | audience | when |
|---|---|---|---|
| `calc_not_clean` | yes | sales | no Calc, Calc only as conflicted copy, several CONF sheets / old quotes (sheets hidden in Excel are not counted) |
| `stay_missing` / `flight_missing` / `activity_missing` | yes | booking | no document (own lodges: no Orangi Collection SV). An activity line with no date on the same document as a stay covering the Calc activity's day (a camp invoice with "SUNDOWNER") counts as that activity |
| `stay_dates` | yes | booking | check-in / check-out / nights differ (split documents or one invoice for two blocks of the same lodge are fine) |
| `stay_pax` / `flight_pax` / `activity_pax` | yes | booking | adults + children ≠ Calc pax (pax printed per room × rooms when that gives the Calc pax); with a free TL (`pax.tl`) paying pax **or** paying + TL are right; guide / driver rooms ("Driver/Guide Room", "Guide (FB)") are not guests; GRP check: a flight with **fewer** seats than the group Calc is a note, not `flight_pax` (seats bought as participants confirm, amount not checked). Private safari with only some guests on a night (early arrival, 4 Dec 2026): the Calc day says it — PARK/OVERNIGHT "John & Esther only (2 pax)", or the hotel / activity text "… (2 pax)" — and that stay / activity is checked against those pax (`part_pax`, `bc_part_pax()`); without those words the whole party is expected. Night of the tour leaders alone (Davide Rossi, 22 Dec 2026; only with `pax.tl` > 0): "TL pre-night" / "TL only" / "only 2 TL" in the hotel or PARK/OVERNIGHT text, or "(1 DBL BB - 2 TL)" when those rooms hold exactly the TLs (`part_tl`, `bc_tl_only_pax()`); its cost gets no TL share in the amount check |
| `stay_pax_note` | no | booking | stay pax ≠ Calc but the rooms booked fit (`bg_rooms_fit()`): every room type readable, they hold the Calc's paying pax and are not in excess — no more rooms than the Calc (Calc rooms unreadable: one room fewer would not hold them). Groups book rooms before the final room list (Roberto, 24 Nov 2026); the invoice amount is still checked. Also a day room at another lodge booked for other pax than the Calc |
| `stay_pax` | yes | **sales** | same total, but children booked where the Calc has adults (teens count as adults): check ages with the seller. When neither B2–B4 nor the ADULTS/TEEN/CHD line splits them, the dates of birth of the Calc's guest list do (`bg_guest_ages()`: under 12 / 12–15 / 16+, only the counts are kept; Di Mattia, 22 Dec 2026) — a report note, no block when they agree with the document |
| `stay_rooms` | yes | booking | the rooms booked do not hold the pax (family / villa 4, triple 3, double / twin 2, single 1); room names give the type ("Jambo (1Dbl & 2Sngl)" = one family room). A ROOMS TYPE cell written lodge by lodge, parts separated by `;` or a new line ("Treetops 1 Tree House; Kilimamoja and Oldeani 1 DBL + 1 TWIN"), is read per lodge (`bg_rooms_for_stay()`); a room named as in the Calc's part for that lodge is accepted whatever it is thought to hold (`bg_rooms_as_calc()`, note). A Calc triple booked as a double / twin whose document states all the guests ("Twin Room, Rms 1, Ad 3") is a triple (`bg_rooms_third_guest()`, note; 22 Dec 2026) |
| `rooms_unread` | no | booking | some room types on the document not readable (a code such as Gold Zanzibar "DGV", counted as 2 guests), as many rooms as the Calc, the pax not held on that count: check the triple / extra bed (Roberto, 8 Dec 2026). Fewer rooms than the Calc stays `stay_rooms`. Also: the Calc's part for that lodge is not readable, the document has another room and it does not hold the pax |
| `rooms_note` | no | booking | no family room although the Calc asks for one. Other type differences with the right pax and rooms that hold them (double vs twin, triple / family room for a couple, Orangi bed layouts such as "Kilimanjaro (1Dbl & 2Sngl)" for 1 DBL) are **not** a finding: only a note on the service in the report (Roberto, 20 Nov 2026 — the lodge assigns the beds) |
| `guide_rooms` | no | booking | more guide / driver rooms than jeeps (Calc B5); up to one per jeep is only a note on the service |
| `stay_meal_plan` | yes | booking | BB / RO booked, or two levels below the Calc's FB / HB (`meal_plan_note`, warning: FB vs HB). Meals billed apart on the same document count: B&B + "Dinner" / HB supplement = HB, + lunch and dinner = FB |
| `doc_inconsistent` | yes | booking | header nights ≠ arrival → departure ≠ nights billed |
| `booked_differs` | yes | booking | another lodge on the same dates: first by lodge identity (both texts mapped to an ITI lodge via `iti_lodge_aliases` / lodge names, or both naming an Orangi Collection lodge — one SV line per lodge is matched to its own lodge, never by date alone; a generic document name contained in several lodge names, e.g. "Pure Migration Camp" = Ndutu and Mara camps, counts as any of them, before the aliases), then names compared, AI asked only when still unknown: fix the booking or update the Calc |
| `flight_date` / `flight_route` | yes | booking | route rule: last airport of the Calc row = destination, origin among the airports before it (or the one a Calc details line names); a park after the last airport ("Zanzibar-Serengeti") = any of its airstrips (`BG_AREA_STRIPS`); compared with the first STD / last STA airport; a lower price never makes it right |
| `invoice_mismatch` | yes | booking | net (after commission) > Calc cost + 5 USD, per supplier (single supplement allowance used once per trip, read from its label or from the text next to the total); NCA tented camp invoice without the concession fee. With a TL: Calc cost + TL share (cost ÷ paying pax × TL; the TL's real costs are in H4), tolerance max(5 USD, 1 %) — stays, flights, activities. A 1 % tax / levy on its own line of the stay's document is in the amount shown, but alone never blocks (note; `bg_stay_levies()`) |
| `child_as_adult` | yes | booking | Calc has children / teens, the stay bills everyone as adults |
| `wrong_document` | yes | booking | a document dated outside the trip; the trip ends at the folder's `_END` date when that is later than the last Calc day (own beach stay after the safari) |
| `booking_cancelled` | yes | booking | the document says cancelled |
| `transfer_missing` / `transfer_unconfirmed` | no | booking | external transfers (own JRO / ARK pick-ups: in-house, nothing reported). "ZNZ transfers Gold: arrival 07/08 + departure 19/08 (60+60)" = two transfers, each on its own date (`bc_transfer_leg()`); one item "… A/R" also takes the return leg of the same confirmation |
| `client_flights_missing` | no | sales | ARRIVAL / DEPARTURE details empty or TBA (`bg_flight_unknown()`); a run that finds both closes the Claude-check line (`followup_gate_close_client_flights()`) |
| `booking_provisional` | no | booking | correct but provisional (still blocks `_CK`); past its expiry the text says "EXPIRED on …" (still a warning) |
| `flight_unpaid` | no | booking | airline pro-forma not paid, payment time limit today or later; a limit already past is a note only |
| `doc_unmatched` | no | booking | a booked stay / flight / activity / transfer line inside the trip with no Calc service (e.g. an extra night): cancel it or add it to the Calc (also listed under "Documents not matched"). Not for a day room of the Calc on the departure day booked as one night, also at another lodge than the last night's (23 Dec 2026) |
| `group_block` | no | booking | GRP: a block over the RECAP pax before arrival − 60 days (after it: the pax / amount issue blocks) |
| `lodge_name_unsure` / `doc_unreadable` / `meal_plan_note` | no | booking | as named |

### Calc checks (also in Confirm preview, UI + API)
`error`: more than one pax sheet · a beach night (≥ MIDT) without hotel · formula cells with no saved
value (Hub would read End = Start). `warn`: H6:I14 not empty · F9 empty · flight cost not in the
rate table / not `=cost*$B$1` · other nights without hotel · guests / country / title / room type missing.
`confirm_booking` blocks on `error` unless `"force": true`; the BackOffice shows them (red ✖) but never blocks.

### `confirm_preview` (POST)
`request_id`, `start`, `end`, optional `mid`, `mid2`, `dest`, `grp` (`NONE`|`CREATE`|`ADD`),
`grp_code` (DDMM), `grp_main`, `grp_program` (`Duma`|`Simba`|`Nyumbu`), `program_id?` (confirmed itinerary program, see `confirm_booking`).
Dates: ISO `2027-01-19` or Hub format (`19JAN`; `end` = `28JAN2027`). `dest`: a label from
`list_standard_programs.destinations`, or its suffix (`ZNZ`, `TREK`, `KENYA`…); empty = Tanzania safari.
Returns `new_name`, `checks` (Excel dates vs folder dates, flights, GRP, destination) and `blocking`.
**Destination check** (`warn`, not blocking): the places in the Calc day rows (place names, and
ITI lodges through their destination's country) must fit `dest` — e.g. Masai Mara with a Tanzania
safari, Serengeti with `KENYA`, mainland places with `ZNZ`, no route/hut with `TREK`, only Zanzibar
places with a Tanzania safari. Nairobi / Dar / Kigali / Entebbe / JNB on the first or last day = transit.
If you get this warning, ask the seller which destination is right before you confirm.

**Group programme** (Roberto, 20 Nov 2026; logic `includes/grp_program_service.php`). A group parent is named
`…_GRP{DDMM}{Programme}(Agency-Agent)_START…` (e.g. `09_02SEP_AdolfoPiazza_GRP0209Nyumbu(Elkebir-Roberto)_…`), the
programme written once, right after the code; the member sub-folder keeps `Client(Agency-Agent)`; the Calc name is not touched.
`DumaShort` is a private safari, never the Duma group programme.
- Programme for `CREATE` / `ADD`, in this order: `grp_program` → the request folder name → the group Calc at the top of the
  request folder (`…_DumaGRP_Calc.xlsx` / `_SimbaGRP_` / `_NyumbuGRP_`; a DumaShort Calc is not a group). The preview returns
  `grp_program` and `grp_program_source` (`field`|`folder`|`calc`). A `grp_program` that disagrees with the folder / Calc wins,
  with a `warn` check. Any other value than Duma / Simba / Nyumbu → 400.
- **Blocking (no `force`):** `CREATE` with no programme found → "Choose the group programme (Duma / Simba / Nyumbu)";
  sources that disagree (e.g. folder Simba, Calc Nyumbu) → "Programme unclear: … — choose one" (resend with `grp_program`).
- **Normalisation** (also for `ADD`, `rename_folder` and `grp_names_report`): the programme found anywhere in the name, in any
  case or spelling (`GRP0209_Nyumbu`, `GRP0209-nyumbu`, `NyumbuGRP0209`, `GRP-Nyumbu-0209`, `AdolfoPiazzaNyumbu_GRP0209`,
  doubled) is removed from there and written once after the code — never added a second time. Whole words only (case-insensitive,
  not inside other words); text inside `(…)` is never read. Own departures like `GRP2108Nyumbu_(Savannah-Roberto)` stay as they are.
- **Existing groups:** a Simba and a Nyumbu group on the same day are two groups. `existing_grps` = groups of the code with the
  same programme or none written (legacy); `other_programme_grps` = another programme (info check only). `CREATE` is blocked
  only by `existing_grps` ("Proceed anyway" / `force`). `ADD` auto-selects the group of the same programme; if its name has the
  programme missing or misplaced → `warn` check + `grp_rename` `{from, to, request_id}`: rename it with `rename_folder`
  (`request_id`, `scope: "group"`, `new_name: to`) after the seller's ok (BackOffice: one-click button in the preview).

### `confirm_booking` (POST)
Same input + `"confirm": true`. Without it → dry-run (= preview). With blocking issues → 409
unless `"force": true`. Moves the folder to `001_Safari`, renames it
`MM_DDMON_<folder>_STARTddMON[_MIDTddMON]_ENDddMONyyyy_PROGRESS`, status → Booked,
snapshot stored for Rollback. The commission split is frozen now (consultant → agency default) and returned as
`commission_split {split, label, source}` (see [Commercial referrers](#commercial-referrers-and-commissions)).
**Confirmed itinerary program** (2 Dec 2026, see `iti_confirmed_program`): the preview returns `iti_programs`
`{current, auto, candidates[]}` (`{id, title, kind, calc_file, made_at}`); `current` = already marked, `auto` = the one the confirm
will mark (the only active final program, else the only active program). Two alternatives quoted together (`01_…_DumaShort` and
`01_…_Pumba`, neither from a Calc) are both `candidates` and `auto` is null (4 Dec 2026). With several `candidates` pass `program_id` (ask the
seller which one the client confirmed); without it none is marked and the request page asks. The confirm returns
`iti_confirmed {result (kept|chosen|auto|ambiguous|none|error), program_id, candidates}`; it never fails the confirm.
**Lost request** (Roberto, 18 Oct 2026): preview and confirm fail (400, `hint`) unless `"reopen_lost": true` — ask the
seller first. With it, the preview shows `reopen` ("Lost (reason) → Quoted, then confirmed") and the confirm reopens the
request exactly like the status menu (Lost → Quoted, Lost reason/note cleared, timeline) before moving the folder; if the
move then fails the request stays Quoted. Cancelled requests are not confirmed from the BackOffice.

**Booking email at confirm time.** `confirm_preview` and the `confirm_booking` dry run also return
`email` (`to[]`, `cc[]`, `subject`, `body`, `sender_user_id`): the booking-team email as it will be
with the new folder name. Optional `email` object in the body = the edits (same keys as
`send_booking_email` below) + `"send": true` → after a successful confirm the edited email is sent
in the same call (response: `email`, `email_sent`, `email_error` if it failed — the confirm stays
done; retry with `send_booking_email`). Without `send` nothing is mailed. A `send` with no valid To → 400.
```json
{"request_id":2958,"start":"2027-01-19","end":"2027-01-28","confirm":true,
 "email":{"send":true,"cc_remove":["savannah.explorers@gmail.com"],"no_invoice":true,
          "body_extra":"Provisional bookings until 30 Oct for 15 double/twin; room list to follow."}}
```

### `send_booking_email` (POST)
`request_id` (must be Booked). Edits of the template, all optional:
`to[]` / `cc[]` (replace the template lists), `to_add[]` / `cc_add[]`, `to_remove[]` / `cc_remove[]`,
`subject`, `body` (replaces the template text; the "Thanks / Best Regards, <sender>" closing, signature and
Reply-To are still added), `keep_closing` (default true; false → no closing after `body`; also not added when
`body` already contains "regards"), `body_extra` (inserted before "Thanks"), `no_invoice` (true → drops the
"Esther - prepare the not paid invoice" line, e.g. group options invoiced when the group closes),
`sign_as` (Hub **username**, not the agent name — Roberto De Sibi is `rdesibi`: active user whose name, HTML signature and
Reply-To are used instead of the request agent's; unknown or inactive → 404; recipients stay those of the request's agent —
add the signer with `cc_add` if wanted). Not needed for agent "Roberto" (folders `-Roberto`): its user is already rdesibi.
Only active users sign: a request whose agent's user is inactive (e.g. Roberto Capri, agent 9) gets no signature / Reply-To,
and no Cc to that user,
`sender_name` (only the name in the closing, wins over `sign_as`; signature and Reply-To do not change).
Without `"confirm": true` → returns the email that *would* be sent, with `sender_name`, `reply_to` and
`has_signature`. No valid To → 400. Same keys in the `email` object of `confirm_preview` / `confirm_booking`.
Shared logic: `bs_booking_email_edit()`, `bs_mail_sender()` (booking_service.php).

### `rollback_booking` (POST)
`request_id`. Undoes a Hub confirmation exactly like BackOffice → Rollback…: moves the folder
back to where it was before Confirm Safari and restores name, status (never Booked → Inquiry),
payment status and group. Without `"confirm": true` → returns `from`, `to` and `restore` only.
409 if there is no confirm snapshot, the original location already exists, or a GRP still has
other members.

### `rename_folder` (POST)
Free rename of the booking folder — the same as BackOffice → **Rename…** (shared code:
`includes/folder_service.php`, `folder_rename()`). No email is sent (unlike Reschedule).
`request_id`*, `new_name`*, `current_path`, `scope`, `rename_files`, `confirm`.
A `_PROGRESS` folder renamed to a payment tag may get a "set _PROVISIONAL instead" warning + `provisional_proposed`
(see `update_folder_status`).

- **`scope` — GRP members** (request with `group_folder` and its own sub-folder, `practice_code` ≠ `group_folder`).
  Since 18 Nov 2026 (a member re-link used to rename / rewrite the whole group):
  - `"member"` — **the default for a member**: only that request's own sub-folder. `current_path` = the member
    sub-folder (e.g. `/001_Safari/<group folder>/BrunoPizi_GRP2710(HTSViaggi-Daniela)_PAID`). Writes `practice_code` =
    `new_name`, `group_folder` = the real parent's name (basename of the parent of `current_path`), `dropbox_url` =
    parent/`new_name`, `dropbox_id`; renamed on disk only when `new_name` ≠ its basename. When the parent's real name
    differs from the stored `group_folder` (renamed by hand), the **other members of that same stored group** follow
    (`group_folder` + path) only when their own sub-folder is found inside that parent (by name, and their id when they
    have one); the others are left as they are and listed in `skipped[]`. Refused (409) when the member folder is not
    inside a group folder (e.g. directly in `/001_Safari`). Message: "Member … re-linked".
  - `"group"` — the shared **group parent** (`group_folder`) is renamed and every request of the group is updated (status
    only; each client keeps its payment status). `current_path` = the parent folder; a path inside another booking folder
    (a member sub-folder) is refused (409). BackOffice → Rename… on a group row always works this way.
  - Without `scope`, a member whose `new_name` starts with the group's `MM_DDMON_` prefix → 400 (it meant the group:
    pass `"scope":"group"`). A private request takes no `scope` (400); an imported group / group parent request without
    its own sub-folder is always `"group"`. The response carries the resolved `scope`.
  - **Group programme** (20 Nov 2026): a group `new_name` not in the normalised form `…_GRP{DDMM}{Duma|Simba|Nyumbu}(…)`
    (programme missing, misplaced, misspelt, doubled, two programmes) gets a `warnings[]` line with the suggested name — not
    blocking (§ `confirm_preview`, Group programme).
- **`affected[]`** (dry run and confirm, the same list — `fs_rename_plan()`): every request the confirm writes,
  `{id, customer_name, folder_from, folder_to, group_folder_from, group_folder_to, dropbox_url_from, dropbox_url_to}`
  (+ `status_from/_to`, `payment_status_from/_to` when the suffix sets them). `skipped[]` `{id, customer_name, folder, reason}`.
- **Check after the write**: each touched request must store the planned path and names, and the renamed folder must exist
  in Dropbox; otherwise the DB is put back (and a Dropbox rename undone) → 409 with `verify_failed[]` — no half-done re-link.
A private folder from `_PROGRESS` to `_DEPOSIT` / `_BALANCE` / `_BALANCE-CASH` / `_PAID` goes through the booking gate
(§ Booking gate): 409 with `booking_gate` while the check has not passed, also on the dry run.

- **`current_path` (re-link)** — the folder's real Dropbox path when it was moved or renamed **outside the
  Hub** (the stored path no longer exists and its name is not found by search), e.g.
  `/001_Safari/07_27JUL_Lucadesanctis(lasciativiaggiareDaniela)_START27JUL_END03AUG2027_PROGRESS`. The rename
  starts from there. It must exist, be a folder, sit under `/2026`, `/2027` or `/001_Safari` (the inquiry root
  `DROPBOX_BASE_PATH`, the next year, `CK_BASE`), and no other request may point to it (→ 409).
  `new_name` may equal its basename: pure re-link, no Dropbox rename. Equal to the stored path → ignored.
  A re-link whose suffix makes the request **Booked** (it was not) also sets `confirmation_date` = today (if empty)
  and `start_date` from the name — warning "Booked via re-link: no confirm snapshot, Rollback not available".
  The timeline event is "Folder re-linked" with `relinked from <stored path>`.
  A cancelled booking already moved by hand into `/2026` re-links with `current_path` + `new_name` = its inquiry name
  (e.g. `/2026/GaiaSpagnoletto(Anderson-Drct)`): allowed by the gate's reopen-as-quote exception (§ Booking gate) when the
  request is not Booked; the status is untouched (no tag). `reopen_cancelled` does the whole thing in one step.
- **`rename_files: true`** — also renames the files inside (recursive, e.g. `old/`) named `NN_<old>…`
  (`<old>` = the stored name, the folder's current name, or the customer part of either) to
  `NN_<customer part of new_name>…` — e.g. the `_Calc.xlsx` and Word copied by `copy_program`. The customer part
  drops the `MM_DDMON_` prefix and `_START…`: `01_LucaDeSanctis(LasciatiViaggiare-Daniela)_MigrazioneEstate_Calc.xlsx`,
  as the files are named after a Hub confirm. Dry run lists them in `file_renames[{from, to}]`; with confirm →
  `files_renamed[]`, `files_failed{}` (a failed file never undoes the folder rename).
- **Without `"confirm": true` → dry run**, nothing changes. Returns `current`, `new_name`, `is_group`, `relink`,
  `status_from_name` `{matched, status, payment_status, current_status, current_payment_status}` (what the
  new suffix sets: `_DEPOSIT` → Booked/Deposit, `_PAID` → Booked/Paid, `_PROGRESS` → Booked, `_CANCELLED` →
  Cancelled …; no status tag → status untouched; a group sets the status only), `dropbox_path_old` (re-link:
  the stored path), `current_path` (re-link: the real one), `dropbox_path_new`, `warnings[]` and `calc_dates`
  `{start, end}` (the `*_Calc.xlsx` itinerary dates, or null).
- **With `"confirm": true`** → renames the Dropbox folder, updates `practice_code` / `group_folder`,
  `dropbox_url`, `status` / `payment_status` (when the suffix matches), the CK tracker, and logs a
  `status_change` timeline event (on every request of a group). Same fields + `renamed: true`.
- **Errors (nothing changed):** 404 request not found, `current_path` not in Dropbox · 400 no folder, empty name,
  invalid characters (`\ / : * ? " < > |`), identical name (without `current_path`), `current_path` outside the
  allowed roots or a file · 409 folder not found in Dropbox (stored path, then search: the message suggests
  `current_path` and `candidates[]` lists up to 3 folders in `/001_Safari` found by the customer name),
  `current_path` already used by another request, destination folder already exists · 502 Dropbox/DB failure.
- **Adding `_CK` while a booking is provisional → 409** (also on the dry run; no override — Roberto, 25 Oct 2026):
  `ck_blocked: true`, `ck_blocked_by[]` ("Serengeti Classic View 29 Dec – provisional, expired 31 Jul"): an open Booking
  follow-up line with a provisional issue from any check, or a document now in `invoices/` (not `old/`) read as provisional /
  on request by the last supplier scan (`ck_pipeline_block()`). The same rule in BackOffice → Rename…, the CK tracker "Set CK"
  and the request edit form. Other open lines: a warning ("Setting _CK with N open Booking follow-up line(s) …").
- **`_CK` on a folder tagged `_PROVISIONAL` → 409** (24 Nov 2026, no override): "Folder still _PROVISIONAL: confirm the
  booking first (room list, payment tag)" — adding `_CK` to a `_PROVISIONAL` name, or renaming a `_CK` folder back to
  `_PROVISIONAL`. Same in the CK tracker "Set CK" and the request edit form; `ck_status` lists the row as `ck_blocked`, and no
  Claude check is due on it (`needs_check` false): the booking gate checks it when it leaves `_PROVISIONAL`.
- **Adding `_CK` to a group not marked closed → 409** "Group not closed: mark it closed in the CK tracker first" (no
  override; `ck_set_group_closed`). Both reasons in one message when both apply: "Still provisional: …. Group not closed: …".
- **Warnings (dry run, never blocking):** date tag malformed (`START29OC`), START / MIDT / END not in
  order (e.g. END before START) or spanning > 60 days, `_CK` not last, `MM_DDMON_` prefix ≠ START,
  `_CK` / status tag / START / END dropped from the current name, another request already using the name,
  Calc start/end ≠ the new name's START/END.

```bash
curl -sA "Mozilla/5.0 (compatible; SavannahHubAgent/1.0)" -H "$H" -X POST "$U?action=rename_folder" \
     -d '{"request_id":873,"new_name":"02_10FEB_Rossi(BTG-Roberto)_START10FEB_END16FEB2027_DEPOSIT"}'                  # dry run
curl -sA "Mozilla/5.0 (compatible; SavannahHubAgent/1.0)" -H "$H" -X POST "$U?action=rename_folder" \
     -d '{"request_id":873,"new_name":"02_10FEB_Rossi(BTG-Roberto)_START10FEB_END16FEB2027_DEPOSIT","confirm":true}'
# re-link a folder moved outside the Hub (dry run), fixing its name and the files inside
curl -sA "Mozilla/5.0 (compatible; SavannahHubAgent/1.0)" -H "$H" -X POST "$U?action=rename_folder" \
     -d '{"request_id":2923,"current_path":"/001_Safari/07_27JUL_Lucadesanctis(lasciativiaggiareDaniela)_START27JUL_END03AUG2027_PROGRESS","new_name":"07_27JUL_LucaDeSanctis(LasciatiViaggiare-Daniela)_START27JUL_END03AUG2027_PROGRESS","rename_files":true}'
```
BackOffice → **Rename…**: when the folder is not found, the form reopens with a **Current Dropbox path** field
(and the candidates); "Folder moved outside the Hub?" opens it directly. Checkbox = `rename_files`.
Since 13 Nov 2026 the folder is first looked up by its Dropbox id (below), so `current_path` is only needed for
requests whose id is not stored yet.

### `reopen_cancelled` (POST)
A cancelled private booking comes back as a new quote (the client asks again): one step instead of move + re-link + status
by hand (Roberto, 17 Nov 2026). Shared code: `includes/folder_service.php` `folder_reopen_quote()`, also the request page
button **↩ Reopen as quote** (Cancelled requests, admin / manager or the seller).
`request_id`*, `status` (`Quoted` default | `Hot-Quoted` | `Inquiry`), `new_name` (default: the inquiry form of the current
name — `MM_DDMON_`, `_START…`, status tag and `_CK` dropped: `09_28SEP_GaiaSpagnoletto(Anderson-Drct)_START28SEP_END02OCT2026_CANCELLED`
→ `GaiaSpagnoletto(Anderson-Drct)`), `year` (inquiry root; default the trip year when it is `/2026` or `/2027`, else
`DROPBOX_BASE_PATH`), `current_path` (the folder's real path when it was already moved by hand), `confirm`.

- The folder is found like every reader: stored path → Dropbox id (self-heal) → search by name (also inside
  `/001_Safari/00_CANCELED/**`), or `current_path` (under `/2026`, `/2027` or `/001_Safari`, no other request on it).
- **Refused (409, nothing changed):** request Booked; group (GRP member / group parent); status other than Cancelled / Quoted /
  Hot-Quoted / Inquiry; not cancelled (by folder name or status) and no `current_path` under the inquiry root; destination
  already exists; folder not found (`candidates[]`). 400: bad `status` / `year` / `current_path`, `new_name` not the inquiry form.
- **Dry run** → `from`, `stored_path`, `to`, `new_name`, `moved`, `status_from` / `status_to`, `payment_status_from`,
  `confirmation_date_from`, `invoices[{number, status, currency, total, balance_due}]`, `followup_open` (open Booking follow-up
  lines), `ck_rows[]` (active CK tracker rows), `warnings[]` — every invoice not Cancelled is a warning (e.g. SE-2026-0578 for
  request 2837): **invoices and follow-up lines are never touched**.
- **`"confirm": true`** → Dropbox move (the folder keeps its id), `practice_code`, `dropbox_url`, `dropbox_id`; `payment_status`
  and `confirmation_date` cleared (the confirm snapshot and the history stay); status set (`bs_set_request_status`, timeline
  `status_change` when it changes); active CK tracker rows marked gone; timeline `folder_relinked` "Reopened as quote: <from> → <to>".

```bash
curl -sA "Mozilla/5.0 (compatible; SavannahHubAgent/1.0)" -H "$H" -X POST "$U?action=reopen_cancelled" -d '{"request_id":2837}'   # dry run
# folder already moved by hand into /2026
curl -sA "Mozilla/5.0 (compatible; SavannahHubAgent/1.0)" -H "$H" -X POST "$U?action=reopen_cancelled" \
     -d '{"request_id":2837,"current_path":"/2026/GaiaSpagnoletto(Anderson-Drct)","confirm":true}'
```

### Folder link by Dropbox id
`requests.dropbox_id` (migration 082) = the folder's Dropbox id (`id:…`), which **never changes on move or rename**.
It is saved when the Hub creates the folder (`create_request`, New Request, the Java GUI endpoint), on Confirm Safari
(the member's new sub-folder for CREATE GRP), Rollback and a re-link (`rename_folder` `current_path`, request page
🔗 Re-link / ✎ Pick manually); older requests get it from the backfill. Logic: `includes/folder_link_service.php`.

**Self-heal (every folder reader):** stored path (`dropbox_url`) exists → used (its id saved / refreshed: the path
wins when the Hub re-created the folder). Gone → the folder is fetched **by its id** and the link is rewritten at
once: `dropbox_url`, `practice_code` (new basename) and, when a group folder was moved / renamed, `group_folder`
and the URL of **every member**. Timeline `folder_relinked` "Folder auto-relinked" (`auto-relinked: <old> → <new>`)
on each request changed. The status is **never** changed by the suffix: when the new name says something else than
the Hub (`_CANCELLED` while Booked, `_DEPOSIT` while payment empty …) → `warnings[]` + a memo for Roberto
(`ext_key folder-status:<request_id>`). Id unknown to Dropbox (deleted) → clear error "Folder deleted or not
reachable", never a guess by name. No id stored and path gone: a **GRP member** is looked for as `<real group
parent>/<its own folder name>` — the parent found through another member of the same `group_folder` that has an id, else
by the group code (`GRPddmm`) in a Dropbox search under `/001_Safari`; exactly one match, else nothing (the usual case:
the parent renamed by hand, e.g. `_BALANCE` → `_PAID_CK`; the whole group then follows by path). Otherwise the old
fallback (search by name). The request page Re-link / ✎ Pick manually and the bulk page set only that request: a GRP
member picked inside a group folder also gets that folder's name as `group_folder` (`fl_link_set()`). One resolution
per request per call. Readers wired: Calc read / fill (`read_calc`, `fill_calc`, `booking_check`), passports,
`iti_document` / `iti_vouchers` save and the ref number, `mail_attachment` / `staff_mail_attachment` save,
`copy_program`, `confirm_*` (current path), `rename_folder`, payment-tag renames, invoice Update Folder, postpone,
`request_resume`, the request page Re-link and the bulk Re-link Folders page. Folders moved into
`/001_Safari/00_CANCELED/<year>/` are valid targets (under the `/001_Safari` root of `rename_folder`).

#### `folder_resolve` (GET)
`request_id`*. The folder now, healed if it moved (as above — automatic, like any reader, no confirm).
→ `request` (fresh `dropbox_path`, `dropbox_id`, `folder`, `group_folder`), `folder` `{state: ok | relinked |
no_folder | missing | deleted | error, path, id, relinked_from, warnings[], error}`.

#### `folder_ids_backfill` (GET dry run / POST confirm)
Requests with a folder and no `dropbox_id`: `get_metadata(stored path)` → id. `after_id` (cursor, default 0),
`limit` (≤ 300, default 100; ~50 s budget). Dry run → `checked`, `found`, `not_found[] {id, customer_name, folder,
path, status}` (= the links already broken: re-link them), `next_after_id`, `remaining`, `done`. `"confirm": true`
→ also `saved`. Resend with `after_id` until `done`. Same on the Re-link Folders page (admin) → **Folder ids**.

#### `folders_orphans` (GET report / POST confirm)
The nightly check, now: (1) live requests (not Lost / Cancelled; trip not ended > 30 days, or an inquiry received
< 400 days ago) whose folder cannot be resolved; folders found by id are healed on the way (`healed[]`);
(2) folders **directly** under `/001_Safari` (config `FOLDER_ORPHAN_ROOTS` to change it; the inquiry years are left out:
many folders there were made outside the Hub) that no request knows (by id, path, folder or group name); a root that
does not exist is skipped in silence — `00_*`, year folders, non-booking names and the skip list (config `FOLDER_ORPHAN_SKIP`,
default `99_office`, `MEDIVAC_COVERAGE`, `WMA`, `Claude outputs`) are left out. `budget` (s, ≤ 150), `max_checks`
(Dropbox lookups, ≤ 400). → `unresolved[]`, `orphans[] {path, id}`, `healed[]`, `unchecked`, `errors[]`.
`"confirm": true` also writes the memo `folders-orphans` on Roberto's board (rewritten, never duplicated; closed when
both lists are empty). The nightly run: `ck_cron.php`, once a day after 05:00 EAT, after its reply.

#### `archive_cancelled` (GET dry run / POST confirm)
Moves every `/001_Safari` folder ending in `_CANCELLED` (or, with `request_id`, that request's top folder — its
group folder for a member; refused unless cancelled by name or Hub status) into
`/001_Safari/00_CANCELED/00_<year of the trip END>/` (created if missing). Dry run → `moves[] {from, to, requests[],
status_set[]}`, `skipped[]` (destination exists). Confirm → moves, rewrites the requests' paths, sets status
**Cancelled** where it was not (closing their Booking follow-up lines), timeline `folder_relinked` "Folder archived
(cancelled)". Convenience only: a folder moved by hand is healed anyway.
Archive / system folders are never moved: anything starting with `00_` (`00_CANCELED`, `00_POSTPONED`, `00_2026`,
`00_CreditNotes` …) is not a cancelled booking (`folder_is_cancelled()` is false for them). With `request_id` and the
folder already under `/001_Safari/00_CANCELED/` → `unchanged: true`, `path`, `moves: []` and `status_set` (the request
when its Hub status is not Cancelled yet; confirm sets it, closes its Booking follow-up lines and logs `status_change`).

```bash
curl -sH "$H" "$U?action=folder_resolve&request_id=3012"
curl -sH "$H" "$U?action=folder_ids_backfill&limit=200"                                   # dry run
curl -sA "Mozilla/5.0 (compatible; SavannahHubAgent/1.0)" -H "$H" -X POST "$U?action=folder_ids_backfill" -d '{"limit":200,"confirm":true}'
curl -sH "$H" "$U?action=folders_orphans"
curl -sH "$H" "$U?action=archive_cancelled"                                               # dry run
curl -sH "$H" "$U?action=grp_names_report"
```

#### `grp_names_report` (GET, read-only)
Every group folder at the top of `/001_Safari` (name with `GRP{DDMM}`) whose name is not in the normalised form
`…_GRP{DDMM}{Duma|Simba|Nyumbu}(…)` (§ `confirm_preview`, Group programme). `groups[] {folder, code, program,
program_source (name|calc), issue, suggested, request_id}`: programme from the name, else from the group Calc at the folder
top (up to `calc_lookups`, default 80, listings); `suggested` = the normalised name (null when no programme is found or the
name holds two); `request_id` = a member request for `rename_folder` (`scope: "group"`, `new_name: suggested`). Nothing is
renamed: one by one, dry run then confirm, after Roberto's ok. Hub page: `grp_names.php` (admin, link in Re-link Folders).

### Il Diamante set departures — `move_group_folder` + `import_group_folder`
Confirming a Diamante group (Panorama01, 05, 07, 10, PanoramaDavide …) = two steps: move the provisional
folder `/itineraries/SafariClassic/it/Agenzia/Diamante/2027-Groups/<MM>_<DDMMM>_PanoramaNN_(Diamante-PS-Roberto)_START…_END…_PROVISIONAL`
to `/001_Safari/` with `_PROVISIONAL` → `_BALANCE`, then import it as a Hub request (status Booked, payment
Balance, pax, value) — the same as Hub → **Import Group Folder** (shared code: `includes/group_import_service.php`).
`create_request` is not used for these groups. One call does both: `move_group_folder` with `import`.

The imported request stores the folder name in both `practice_code` and `group_folder` and
`dropbox_url` = `/001_Safari/<folder>`; later renames (payment tag, `_CK`) keep the three in step.

#### `import_group_folder` (POST)
**Dry-run unless `"confirm": true`.**
- `folder`* — the folder name as it is in `/001_Safari` (name only, no path).
- Optional overrides (default = read from the name by the Hub parser): `customer_name` (PanoramaNN),
  `source` (tour operator, `Diamante`), `agent_id` (handler matched to an agent), `destination` (Tanzania),
  `period`, `start_date` (YYYY-MM-DD), `status` (default **Booked**), `payment_status` (`''`|`Deposit`|`Balance`|
  `Balance-Cash`|`Paid`; default from the suffix, else **Balance**), `pax`, `value_usd`, `notes`
  (default "Handler · Agency code · TO").
- `mode`: `create` (default) | `update` + `target_id` (overwrite an existing request with this folder).
- `allow_duplicate` (default false).

Checks (all in the dry run):
- `blocking` `folder_missing` — the folder is not in `/001_Safari` → 404 on confirm.
- Duplicates (`duplicates[]` `{id, customer_name, status, folder, start_date, period, level, reason}`, ranked):
  `exact` (same folder already imported) → `blocking` `duplicate_exact`, 409 in `create` mode — use `mode: update`;
  `high` (same group + dates with another suffix, or same name + start date) → `duplicate_high`, 409 unless
  `allow_duplicate: true`; `low` (same name) → warning only. In `update` mode the target itself is not a duplicate.
- Invalid values (status, payment status, date, pax / value not numbers, agent or target not found) → 400 `errors[]`.

Dry run → `{dry_run: true, folder, mode, parsed, values (what will be written), duplicates, blocking[{code, message}], warnings}`.
Confirm → `{dry_run: false, request_id, mode, request}` and a timeline event **"Group folder imported"**
(`confirmation`, author the API user; the Hub page logs it too).

```bash
curl -sA "$UA" -H "$H" -X POST "$U?action=import_group_folder" -d '{"folder":"08_10AUG_Panorama10_(Diamante-PS-Roberto)_START10AUG_END17AUG2027_BALANCE","pax":2,"value_usd":7890}'
curl -sA "$UA" -H "$H" -X POST "$U?action=import_group_folder" -d '{"folder":"…","pax":2,"value_usd":7890,"confirm":true}'
curl -sA "$UA" -H "$H" -X POST "$U?action=import_group_folder" -d '{"folder":"…","mode":"update","target_id":3042,"pax":2,"confirm":true}'
```

#### `move_group_folder` (POST)
**Dry-run unless `"confirm": true`.**
- `source`* — the folder name (looked up in `…/Diamante/2027-Groups/`) or its full path under
  `/itineraries/SafariClassic/it/Agenzia/Diamante/`. Must end with `_PROVISIONAL`.
- `new_suffix` — `BALANCE` (default) | `DEPOSIT` | `PAID`: `_PROVISIONAL` at the end is replaced by it.
- `new_name` — the full new name (overrides `new_suffix`; warning if it has no booking tag).
- `import` — object with the `import_group_folder` fields (without `folder`): after the move, imports the
  moved folder in the same call.

Rules: destination = `/001_Safari/<new name>`; source missing → 404, destination already there → 409
(both listed in `blocking` on the dry run). Name checked with the `rename_folder` rules (date tags, prefix =
START, `_CK` last → `warnings`). Dropbox **move** (not copy + delete), returns the new `dropbox_path`.
With `import`, the import is checked **before** moving (as `import_preview`; the folder-exists check runs
after the move): an import that would be refused (400 / 409) means nothing is moved. If the import still fails after the
move, the move stays done: **422** `{ok: false, moved: true, imported: false, import_error, dropbox_path}` — finish
with `import_group_folder` on `new_name`.

Dry run → `{dry_run: true, from, to, new_name, warnings, blocking, import_preview?}`.
Confirm → `{dry_run: false, moved: true, from, to, new_name, dropbox_path, warnings}` + with `import`
`{imported: true, request_id, mode, request}`.

```bash
curl -sA "$UA" -H "$H" -X POST "$U?action=move_group_folder" -d '{"source":"09_14SEP_Panorama14_(Diamante-PS-Roberto)_START14SEP_END21SEP2027_PROVISIONAL","import":{"pax":2,"value_usd":7890}}'   # dry run
curl -sA "$UA" -H "$H" -X POST "$U?action=move_group_folder" -d '{"source":"09_14SEP_Panorama14_…_PROVISIONAL","import":{"pax":2,"value_usd":7890},"confirm":true}'
```

### `iti_programs` (GET)
`q?`, `type?` (`sample`|`personal`), `lead_request_id?` (alias `request_id`: the programs of one Hub request) →
ITI programs: id, title, lead_request_id, language, days, published, public_url.

### `iti_confirmed_program` (GET / POST)
The itinerary program the client confirmed (2 Dec 2026; logic `modules/iti/includes/iti_confirmed_service.php`):
`iti_programs.status = 'confirmed'`, **at most one per request** — marking one puts the others of the request back to `sent`
(published) / `draft`. Travel info, the follow-up language and the CK export (`ck_agent_api.php ?action=iti`: the other programs
of the request are `skipped`, reason "not the confirmed program of the request") use it first.
- GET `request_id` → `confirmed` (row or null) and `programs[]` `{id, title, status, confirmed, active, cancelled, superseded_by,
  kind (calc|ai|sample|import|manual), kind_label, calc_file, made_at, start_date, published, language, stage, ref_number, number, version_key}` — confirmed first,
  then active (not cancelled / superseded), newest first.
- POST `request_id`, `program_id` → mark it; or `"unset": true` (+ `program_id?`, default the confirmed one) → remove the mark.
  Dry-run unless `"confirm": true`. 400 on a program not of the request, cancelled, or superseded (mark the newer version, or `restore` it first).
- POST `request_id`, `program_id`, `"restore": true` (4 Dec 2026) → the program is no longer an older version (`superseded_by`
  cleared), then the rule below is applied again → `changed`, `was_superseded_by` (null = it was not an older version),
  `older_versions[]` (programs it replaces), `programs[]`. Dry-run unless `"confirm": true`. It does not mark the program: call
  again without `restore`. 400 when an active program has the same `version_key` and wins (it would be an older version again
  at once): give one its own number (`iti_update_program` `ref_number` `02_…`) or cancel the other. Request page: "Restore" link
  next to "older version of #N".
- Set automatically by `confirm_booking` / Confirm Safari and the group import (see `confirm_booking`). A final program
  regenerated from the same Calc keeps the mark. Logged in the request timeline (`program_update`).
- **One program per number + programme** (Roberto, 2 Dec 2026; programme since 4 Dec 2026): a program carries the number of its
  Calc (`01_…_Calc.xlsx` → Ref. Number `01_…`; `iti_final_from_calc` renumbers the Ref. to the Calc's number). Two programs are
  versions of each other only with the same `version_key` = number + programme (`01|dumashort`), from the Calc name
  `NN_<folder>_<Prog>_Calc.xlsx`, else from the Ref. Number `NN_<folder>_<Prog>`. The folder part, upper / lower case, punctuation and
  a final `Safari` / `GRP` / `Gruppo` do not count, and a Copy Programs Word name equals its Calc's (`SimbaSafari_Zanzibar` =
  `BeachSimba`). So `01_…_DumaShort` and `01_…_Pumba` are two alternatives, both active. A Ref. without programme (`01_<folder>`)
  belongs to the only programme of that number, if there is just one.
  A request has **at most one active program per key**: the confirmed one stays (or the newest regeneration of its Calc, which
  takes the mark), else the newest generated from a Calc, else the newest; the others become older versions (`superseded_by`,
  kept). Applied after `iti_create_personal`, `iti_update_program` (`lead_request_id` / `ref_number`), `iti_import_program`,
  `iti_final_from_calc` and when a request's programs are read (heals older pairs, e.g. after a folder rename, and restores
  programs marked as older versions of a different one, with a timeline line); `iti_update_program` returns
  `changes.superseded.older_versions`.

### `iti_texts` (GET)
`program_id`, `lang` (`en`|`it`|`fr`|`es`|`de`), `all?`, `from?` (source language; default: the program's display language when it
is not `lang`, else the first of it / en / fr… with the title or intro written — 30 Nov 2026: a program set to Spanish with its texts
still in Italian returned nothing) → `from` (source language) and `items[]` `{key, source, target}`:
the texts to translate — program title/route/intro, day titles and texts, activity notes, day transfers (`t<id>`), included / not included,
and the descriptions of the program's lodges and destinations. Without `all`, only those still empty in `lang`.

### `iti_save_texts` (POST)
`program_id`, `lang`, `texts` `{"<key>": "<translation>", …}`, `from?` (the same as given to `iti_texts`), `overwrite?` (default false: only empty fields are written,
so edited translations are kept). Dry-run unless `"confirm": true`. Lets Claude translate programs in a session
(no Anthropic API billing). **Automatic translation (30 Nov 2026):** most samples have no Spanish / German, so a program made in
those languages came out in English with Italian pieces. `iti_final_from_calc`, `iti_create_personal` (from a sample) and a language
change in the Hub editor now fill the missing texts with AI (`iti_translate_fill()` in `modules/iti/includes/iti_translate.php`,
Sonnet through `iti_ai_call()`, action `translate`, Hub limits) and return `translation` `{filled, missing, error, message}`;
`missing` > 0 = still not translated (AI off / limit / error): translate them with `iti_texts` / `iti_save_texts`.

### ITI personal programs (Cowork)
Code: `modules/iti/includes/iti_program_service.php` (+ `iti_final.php` for the Calc). **Personal** programs
are changed; **samples** too (13 Nov 2026) for their content only — `iti_update_program` (texts, `safari_type`, `show_tip_note`,
`country`, `display_language`, `display_currency`; client fields → 400: `ref_number`, dates, pax, `pax_label_<lang>`, prices,
`price_notes*`, `lead_request_id`, `terms_variant`), `iti_update_day`, `iti_set_days`, `iti_add_day`, `iti_delete_day`,
`iti_update_inclusions`. A sample edit changes the template of future programs, not the programs already made from it.
`iti_publish`, `iti_document`'s guide and `iti_save_as_sample` stay personal-only. Every response with a program carries `links`:
`preview` (internal, magazine), `edit`, `word` (editable .docx for agencies, Hub login), `public` (client link,
magazine layout). A personal program's public link is always on — no publishing step; the token is made the
first time it is needed — until the program is cancelled. The PDF with prices carries it too (not the `no_prices` PDF, not the Word).
`agency` (23 Dec 2026; personal only, null for a sample or a cancelled program) = the same magazine page for the agency to
**forward to its client**: no prices, price notes or T&C, and only the emergency contact; logo, photos, map, days, included /
excluded, tip note and "Download PDF" stay. It has a token of its own (made on first use, a copy of the program gets a new one),
so the page with prices cannot be reached from it. `public` shows our price: direct clients only, never an agency. Prices typed by
hand in the free texts (intro, days, inclusions) are not detected. Without the Savannah brand: `iti_document` `neutral=1`.

Typical flows:
- **Proposal:** `iti_samples` → `iti_create_personal` (sample + client data) → `iti_update_program` / `iti_update_day`
  for the client's changes → send `links.public`.
- **Final (after booking):** `iti_calc_plan` (reads the request's `*_Calc.xlsx` from Dropbox) → if `unmapped`,
  `iti_save_alias` for each text → `iti_final_from_calc` with confirm → `links.public`.

**Transfers as catalogue routes (1 Dec 2026).** A day the final adds from the Calc gets its route alias's **route** (not a
"Road transfer from … to …" text). A client program copied from a sample (`iti_final_from_calc`, `iti_create_personal`, Hub "Create
from sample" / duplicate) links the sample's free-text transfers to routes when the text names the places without doubt
(`iti_tr_match_text()`: "Karatu-Arusha-Kilimanjaro 3 ore…" → route 87, "Arusha – Tarangire – Karatu" → 15 + 51; game-drive wording
kept); the rest stays text and is returned as `transfers_unlinked [{day, text}]` (also on the Hub page message). `iti_calc_plan`
`flags` lists the sample's own free-text transfers that cannot be linked (to link in the sample by an admin). Samples are never
changed by this; programs made before keep their texts until edited.

**Ref. number and file names (rule).** A client programme is named like the programme Word that `copy_program`
put in the request folder — same progressive number and prefix as its Calc; with no Word there (`copy_program` copies the
Calc only since 9 Dec 2026) like its Calc without `_Calc` (`01_…_LUXSimba_Calc.xlsx` → `01_…_LUXSimba`):
Calc `01_MarcoCiaolo(OceanoPoint-Roberto)_Pumba_Calc.xlsx`, Word `01_MarcoCiaolo(OceanoPoint-Roberto)_PumbaSafari.docx`
→ `ref_number` = `01_MarcoCiaolo(OceanoPoint-Roberto)_PumbaSafari`, and every programme file the API saves in the booking
folder is `<ref_number>.docx` / `<ref_number>.pdf` / `<ref_number>_Guida.pdf`. `ref_number`: max 120 characters (the column; was 60 until Oct 2026),
no `\ / : * ? " < > |`. `iti_create_personal` sets it from the folder; `iti_update_program` changes it.

#### `iti_samples` (GET)
`q?` → `samples[]` `{id, code (Calc code), title, route, language, days}`.

#### `iti_program` (GET)
`program_id`, `lang?` → `ref_number`, header (title, subtitle, intro, start_date, pax, prices, included / excluded), `days[]`
(`day, date, title, destination, lodge, meals, transfers, activities, narrative, lodge_photos, dest_photo`), `arrival` / `departure`
(the guests' international flights: raw + parsed + `day`, null = none; also a line in that day's `flights`), `terms` and `links`
(`preview`, `edit`, `word`, `pdf`, `guide` (personal only, else null), `public` (with prices), `agency` (no prices, personal only, else null) — `word` / `pdf` / `guide` need a Hub login).
`terms` = the T&C the documents print: `{variant (direct | agency | custom), terms_id, name, source (program = chosen on the
program | request = from the linked request | default), request_variant}`.
`missing_texts[]` `{type (activity | lodge | destination | transfer), id, name, field (name_<lang> | description_<lang>), days[]}` = the
catalogue texts that do not exist in the program language (`lang`, else the program's): the documents leave them out (see
**Texts in the program language** below). Check it before `iti_document` and fill them with `iti_update_activity` /
`iti_update_lodge` / `iti_update_destination`. `transfer` (Nov 2026) = a free-text day transfer with no `description_<lang>` in
a language other than the program's (`id` = the day-transfer row): replace it with a catalogue route (`iti_update_day`
`transfers: [{transfer_route_id}]`) or translate it (`iti_texts` / `iti_save_texts`, key `t<id>`).
On a **private** safari the documents never print the sentence "the arrival transfer may be shared with other Savannah
Explorers travellers" (any language); group safaris keep it.
`show_tip_note` (0 | 1) and `tip_note_day` = the day the tip note lands on in this language, null = no note (switched off,
no text in the language, or no safari day) — see **Tip note** below; check it before `iti_document`.
`pax_open` (0 | 1), `pax_label` (the wording printed in this language, null = none) and `pax_label_<lang>` (the five stored values) — see **Open participants** below.

**Open participants (9 Nov 2026).** For fam trips and offers "base 4/5/6 pax + 1 TL", where a fixed number would be wrong.
`pax_label_<lang>` = free wording, one line, max 200 characters (`da 4 a 6 partecipanti + 1 accompagnatore`): when filled it replaces the
computed number on the cover, the recap, the magazine web page and every `iti_document` format (pdf, docx, guide). It is per language, with
no fallback: empty in the document's language = the computed line. `pax_open` = 1, on any safari type: no number on the documents (with no
`pax_label`, no participants line at all) and no booking total — a price row starting "Totale pratica" / "Total booking" / "Prix total" /
"Precio total" / "Gesamt" is not printed and not in `prices`; it stays stored and comes back with `pax_open` 0. The other rows and the
notes are printed as written, so write the rates per person there (`Base 4 partecipanti`, …). Both are set with `iti_create_personal` /
`iti_update_program` (dry-run unless confirm) or, for the wording, in the Hub editor ("Dicitura partecipanti"); `iti_save_as_sample` clears them. Vouchers keep the numbers.

**Indicative dates (9 Nov 2026).** When the client has not fixed the dates, the Calc holds likely ones. The Calc does not say
which kind they are: the Hub page asks after reading it, and `iti_final_from_calc` with confirm requires `dates_indicative` (0 = exact,
1 = indicative; ask the seller). It is stored on the program (0 | 1, also in `iti_program` / `iti_update_program`). The documents
then show the period with "date indicative" and no date day by day. Confirm Safari warns while a program of the request is on indicative dates.

**Tip note (25 Oct 2026).** The client documents (magazine web page / public link, PDF, Word — never the guide sheet) end the
last safari day with a quiet note on tipping the guide (about 10 USD per adult per safari day, at the client's discretion).
Last safari day = the last day that leaves from or arrives in a park / reserve / conservation area (destination `type`
`park` | `reserve`, region "National Parks", or "National Park" / "Conservation Area" / "Reserve" in its name; departure = where
the night before was spent or the day's start; arrival = the day's destination or its lodge's area; Ndutu is set to `reserve`
once on the server) or has a `game_drive` / `walking_safari` activity — or a free-text activity whose text is a game drive
("Fotosafari", "Game drive", "safari fotografico"…, as in the samples imported from WeTu). Serengeti → flight to Zanzibar = the flight day; a beach or trekking-only program has none.
Worked out when the document is made — nothing is written in the days, old programs get it too. The text is the one in
ITI Settings → Tip note for the program language (none there → no note). Per program: `show_tip_note` (default 1; copied by
`iti_create_personal`, `iti_save_as_sample` and `iti_final_from_calc` from the sample), set with `iti_update_program`.
The standard "not included" items have a "Tips (as a guideline, 10 USD per adult per day for the guide)" line (country `ALL`,
kind `safari` — a trek gets the trekking crew's line instead, see **Trekking / cover photo**) for new programs; add it to an
existing personal program with `iti_update_inclusions` only when asked.

**Texts in the program language (15 Oct 2026).** In every document (magazine web page, PDF, Word, guide sheet) the name and
description of an activity, lodge or destination are printed only in the program language — never English or another
language. Missing (or only the website blurb) → that box is not printed: an activity without its name in the language
(and no day note in that language) is left out of the day's list, a destination without its name has no description box, a
lodge without its description shows name, photos and contacts only. The program's own texts (title, intro, day titles and
narratives, included / excluded, T&C) keep the language fallback.

**T&C per client type:** direct clients (request folder `Name(Agent-Drct)`) get the standard version named DIRECT —
balance and cancellation penalties at **60 days**; agencies the version named AGENTS — **45 days**. Set on create, when the
linked request changes (Hub editor) and on `iti_final_from_calc`; a program with its own dedicated T&C is never changed.
With no T&C chosen, the documents use the linked request's version.

#### `iti_document` (GET)
The program as a file in the magazine layout (cover, route map, stays, day by day with photos, prices,
included / excluded, contacts, terms). The stays summary shows the meals served at each lodge, not the check-in day's (full days; 1 night: lunch and dinner of the day + breakfast of the next; all inclusive on any night → all inclusive), and no meals for free-text hotels booked by the agency. `program_id`, `format?` (`pdf` default, rendered on the server with Dompdf;
`docx` = editable Word for agencies; `guide` = PDF for the safari guide: transfer / flight and accommodation
recap with check-in / check-out, then the day by day — no photos, intro, prices, lodge descriptions, terms or tip note,
file `…_GUIDE_<LANG>.pdf`; `guide_docx` (or `guide_word`) = the same guide sheet as an editable Word, `…_GUIDE_<LANG>.docx`;
**personal programs only**, a sample → 400), `lang?` (default: the program's language, the guide sheet included),
`no_prices?` (`1` / `true`, 18 Nov 2026): `pdf` / `docx` without the "price per person" block (table + the language's price notes);
inclusions / exclusions, tip note and terms stay, and they start at the top of their page. The program's data is not changed.
Reply `file.no_prices: true`; with `guide` / `guide_docx` it is ignored (`file.note` "guide has no prices already").
`neutral?` (`1` / `true`, 26 Nov 2026, **`format=pdf` only**, else 400): white-label PDF the agency forwards to its own client —
no prices / price notes, no Savannah logo, footer, contacts, T&C or digital-itinerary link; "Savannah Explorers / Holidays"
(with the preposition before it), `@savannahexplorers…` addresses and our links are taken out of the printed texts (the word
"savannah" alone stays; photos untouched). Inclusions / exclusions and the tip note stay. Named `<Title>_<LANG>.pdf`, never the
`ref_number` (it holds the agency's name); `save_as` still works. Reply `file.neutral: true`, `file.scrubbed` = mentions removed
(> 0 → read the PDF before it goes out). Hub: program page → "📄 Neutral PDF (agency's client)" (`export_mag_word.php?…&format=pdf&neutral=1`).
The guide sheet (21 Oct 2026) has only the safari part: Zanzibar / beach nights and the departure day after them are left
out (the day the clients fly to the sea stays, without the beach hotel); day 1 shows the arrival flight
(`iti_program_booking.arrival_details`, from the Calc — only programs generated from a Calc have it).
→ `file {program_id, name, mime, size, format, lang, content_base64}` (`format` is the file type: `guide` → `pdf`, `guide_docx` → `docx`). Decode and save it as `file.name`.
To put it in Dropbox instead: `save: true` (the program's `lead_request_id` folder), or `request_id` / `folder_path`;
`save_as?` (file name), `overwrite?` (an existing file is kept unless true; Dropbox keeps the old version)
→ `file` (no content), `saved_to`, `overwritten`. The audit log omits the file content.
**File name** (`file.name` and the saved file) = the `ref_number`: `<ref>.docx` (docx), `<ref>.pdf` (pdf),
`<ref>_Guida.pdf` (guide), `<ref>_Guida.docx` (guide_docx), `<ref>_SenzaPrezzi.pdf` / `.docx` (`no_prices`, same Italian suffix
in every language — the file with prices is never overwritten by it); `save_as` overrides it. A program without `ref_number` keeps the old name
(`<Title>_<LANG>.docx`, `<Title>_<LANG>_SenzaPrezzi.pdf`) and the reply has `file.warning` — set it with `iti_update_program` first.
On the Hub: program page → "📕 PDF without prices" / "⬇ Word without prices" (`export_mag_word.php?…&no_prices=1`). For a web page without
prices send `links.agency` (`links.public` keeps the prices). The normal PDF of a personal program has a button to `links.public`: not for agencies. The `no_prices` / neutral PDF and the Word have none.
A Word copied by `copy_program` with `with_word: true` has the same name as the `docx`: the first save → **409** (expected); ask Roberto
before resending with `"overwrite": true`. (By default `copy_program` copies no Word since 9 Dec 2026.)
Photos make files of a few MB; generating can take up to a minute.
```bash
curl -sH "$H" "$U?action=iti_document&program_id=412&format=pdf" | jq -r .file.content_base64 | base64 -d > prog.pdf
curl -sH "$H" "$U?action=iti_document&program_id=412&format=docx&lang=en&save=1"      # → booking folder, <ref_number>.docx
curl -sH "$H" "$U?action=iti_document&program_id=412&format=guide&save=1"            # guide sheet → booking folder
curl -sH "$H" "$U?action=iti_document&program_id=412&format=pdf&no_prices=1&save=1"  # → <ref>_SenzaPrezzi.pdf
curl -sH "$H" "$U?action=iti_document&program_id=412&format=pdf&neutral=1"          # white label → <Title>_<LANG>.pdf
```

#### `iti_vouchers` (GET)
`program_id`, `format` (pdf default | docx), `your_ref` (the agency's reference: printed as "Your Ref no."; without it the line is
left out), `preview` (true = the vouchers' content + `warnings`, no file), and `save` / `request_id` / `folder_path` / `overwrite` /
`save_as` like `iti_document`. English, one page per voucher, built from the Hub data (1 Dec 2026 rules, program 180):
- **Accommodation**: one per stay (consecutive nights in one lodge and room; own-arrangement stays get none). **Meal basis night by
  night** (`iti_night_basis()`): dinner of the night's day, breakfast of the next morning, lunch = the next day's lunch (full day at the
  lodge, or the packed lunch of the day the guests leave) only when the lodge serves lunch — the check-in day's lunch flag (the final from
  the Calc writes the lodge's board there: "Arusha Explorers HB" → 0) or the night before at the same lodge. So a road lunch before
  check-in is never a lodge meal, and the last night before a day without lunch is Half Board. D+B+L = Full Board, D+B = Half Board,
  B = Bed and Breakfast, all inclusive flag = All Inclusive, D only = Dinner and Bed, none = Room Only. Nights that differ →
  "Full Board (nights of 22–23 Dec); Half Board (night of 24 Dec)". Preview: `accommodations[].meal_nights[{date, code}]`.
  The stays summary of the documents uses the same rule.
- **Transfers**: from the catalogue route — title = the places ("Karatu – Arusha – Kilimanjaro Airport"); **Pick Up** = the airport
  (with its code), else last night's lodge (first drive of the day), else the place; **Drop Off** = the airport, else tonight's lodge
  (last drive), else the place. Consecutive routes of a day that follow each other (15 + 51) are **one** voucher. A free-text transfer
  is split on " – " / "→" / hyphens between names, the duration ("1 ora di trasferimento", "about 2 hours") never in a field, and
  gives a warning (link it to a route). Preview: `transfers[].title`, `duration_min`, `pickup_time`.
- **Flights**: internal flights (`iti_day_flights`, not own arrangement) get a flight voucher and go on that day's airport transfer.
  The guests' **international** flights (`iti_program_booking.arrival_details` / `departure_details`, from the Calc or
  `iti_update_program fields.arrival / departure`) get no voucher of their own: the arrival goes on the transfer from that airport on
  its date ("Flight Arrives: ET 867, 18:05"), the departure on the transfer to it ("Flight Departs: ET 814, 19:10" + **suggested
  pick-up time** = flight − 3 h at the airport − the routes' `duration_min`, "to be reconfirmed by the guide"; Zanzibar keeps its own
  note). Text not readable (expected "ET 867 ADD-JRO 21DEC 15:45-18:05", several legs allowed) → put as text in the transfer notes +
  warning. Preview: `intl_flights {arrival, departure}` (raw + parsed: `flight_no`, `airline`, `from_code`, `to_code`, `date`,
  `dep_time`, `arr_time`, `parsed`, `warning` = AM / PM on one of the two times only, also in `warnings`).
- Preview also lists `activities[{date, name}]` (no voucher).
- **Header** (every voucher): Office, Emergency Mobile and Email always; "Zanzibar, Dar es Salaam & Pemba transfers: +255 773 053 725"
  only when the program goes there (`beach_contact`, same on all its vouchers; 1 Dec 2026): a night's lodge in the `Zanzibar`
  region (Zanzibar, Stone Town, Pemba) or Dar es Salaam, a transfer route / internal flight to or from those places or the ZNZ / DAR /
  PMA airports, or a free text naming them. Mafia is not included. Numbers: ITI settings `office_phone`, `emergency_phone`,
  `office_email`, `beach_transfer_phone` (defaults in `voucher_lib.php` `VOUCHER_CONTACTS`). No master voucher: agencies get the
  final program (Word, `no_prices` if wanted) + these vouchers.
- `warnings`: lodge without phone / GPS / room, free-text transfer, international flight on no airport transfer, airport pick-up on
  day 1 without an arrival flight, no guest names.
```bash
curl -sH "$H" "$U?action=iti_vouchers&program_id=180&preview=1" | jq '.vouchers.accommodations[] | {lodge, meal}'
curl -sH "$H" "$U?action=iti_vouchers&program_id=180&your_ref=ITOP-4411&save=1"   # PDF → booking folder
```

#### `iti_create_personal` (POST)
`sample_id`, `lead_request_id?` (Hub request), `calc_file?`, `fields?` — any of `ref_number`, `title_<lang>`, `subtitle_<lang>`, `intro_<lang>`,
`start_date` (YYYY-MM-DD: dates appear on the cover and on each day), `pax_adults`, `pax_teens` (under 16), `pax_children` (under 12), `pax_open` (0 | 1) and `pax_label_<lang>` (see **Open participants**),
`display_language`, `display_currency`, `safari_type` (`private` | `group` | `beach` | `trekking`), `show_tip_note` (0 | 1, see **Tip note**; default from the sample, 0 for a trek), `cover_photo` (see **Trekking / cover photo**), `price_table_json` (`[{label, price, currency, bold?}]`; `bold: true` prints the row in bold — a row starting "Totale pratica" / "Total booking" is bold unless `bold: false`), `price_notes_<lang>`.
Copies the sample (days, activities, prices, inclusions) as a draft proposal, with the T&C of the request's client type
(`fields.terms_variant` = `direct` | `agency` forces one). Dry-run unless `"confirm": true` (→ plan with `terms_variant`,
`ref_number` and `ref_source`); confirmed → `program_id`, `links`, `terms` and the full `program`.
**Prices (Nov 2026):** `price_level?` (`rack` | `sto` | `stospec` | `custom` + `custom_markup` | `none`). Default: the linked
request's level — direct client (channel direct / `-Drct` folder) → `rack`, else the agency's `price_level` (default `sto`); no
request and no `price_level` → no table. With a sample that has a Calc code, `price_table_json` gets "Per person, based on N pax"
for 2–6 pax at that level (rack H9, sto H10, stospec / custom = cost × (1 + markup) ÷ pax, rounded up to 5 USD; GRP files
STOSPEC 16 %) and `price_notes_<lang>` (5 languages) the single supplement, teen / child reductions, the high-season supplement
(35 USD pp per night, 1–25 Aug and 24/25/26/31 Dec) and "Net rates valid for travel until 31 December 2027" (rack: "Rates…").
The plan shows `prices {level, label, source, code, template, rows, notes (program language), prices {pax: price}, warning}`
or `prices.error` (no Calc code, template not readable): nothing is filled then. `fields.price_table_json` /
`price_notes_<lang>` given win. Samples never carry prices. Same automatic table on the Hub "Create from sample" of a request.
**ref_number:** `fields.ref_number` wins. Otherwise, with `lead_request_id`, it is the name (no extension) of the programme
Word `copy_program` put in the request folder (`NN_<folder>_<Prog>Safari.docx`) when there is exactly one; `calc_file`
(e.g. `01_…_Pumba_Calc.xlsx`) picks the Word of that Calc (same `NN_` and programme). No programme Word in the folder
(9 Dec 2026: `copy_program` copies the Calc only): the Calc's name without `_Calc` — `calc_file` when it is an `NN_…_Calc.xlsx`
of the folder, else the single one there (`source: calc`). None or several → **409**, nothing
created, with `word_candidates`, `calc_files`, `folder` and `hint`: resend with `fields.ref_number` or `calc_file` — never guess.
**safari_type:** `private` ("Safari privato in Tanzania" / "Safari privato con guida" on the cover and facts line of web,
PDF and Word) or `group` ("Safari di gruppo in Tanzania" / "Safari di gruppo con guida"; 5 languages; the country follows the
programme's `country` — see **Programmes outside Tanzania**) or `beach` (no safari: "Soggiorno al mare in Tanzania" / "Soggiorno al mare",
section "Il viaggio in breve"; T&C unchanged) or `trekking` (Kilimanjaro / Meru climb, 21 Nov 2026: "Trekking privato in Tanzania" /
"Trekking privato con guida", section "Il trekking in breve"; EN "Private trek in Tanzania" / "Private guided trek", FR "Trek privé en
Tanzanie", ES "Trekking privado en Tanzania", DE "Privates Trekking in Tansania"). `fields.safari_type` wins;
otherwise the sample's when it is a group safari, a beach stay or a trek; `trekking` when a climb route is in the ref_number, the Calc
file or the request folder (`Marangu`, `Machame`, `Lemosho`, `Rongai`, `Umbwe`, `Northern Circuit`, `MeruTrek`, `Meru` + a number —
a bare "Kili" / "Meru" does not count: lodges and the airport carry them); `group` when `GRP` is there (`_DumaGRP`, `_GRP0301`,
`GRP1508Simba`); else `private`. `beach` is never set by itself: pass it. Same rule for `iti_import_program`, `iti_final_from_calc`
and the Hub's copy buttons; the plan shows it. `iti_program` returns `safari_type`; change it with `iti_update_program`.

**Trekking / cover photo (21 Nov 2026).**
- A trek has no safari-guide tip note (`show_tip_note` 0 by default) and, in "not included", the trekking crew's tips line
  (standard row of kind `trekking`: IT "mance allo staff del trekking (indicativamente 150-200 USD per partecipante)", 5 languages)
  instead of the safari guide's (kind `safari`, "Mance (indicativamente 10 USD per adulto al giorno per la guida)"). NIC / ZIC stays;
  the catch-all line ("tutto quanto non espressamente incluso") stays last — new standard lines go before it.
- Climb + safari (huts and parks in one program): keep `private` / `group`; it gets **both** tip lines and the tip note on the last
  safari day. `trekking` is for climb-only programs.
- Changing `safari_type` to or from `trekking` (`iti_update_program`, Hub editor) also switches `show_tip_note` (unless given in the
  same call) and swaps the tip line; the dry run shows it as `changes.excluded_standard {removed[], added[]}`. A copy of a safari
  sample made a trek by `iti_create_personal` does the same (plan `excluded_standard`). Items of kind `ALL` are never touched, and a
  line typed by hand with the same text counts as present.
- Huts / high camps are lodges with `lodge_type` `hut` / `campsite` and no category (see `iti_create_lodge`). The documents print
  their kind with the night ("Rifugio" / "Campo tendato in quota"; EN "Mountain hut" / "Mountain campsite") where the room goes:
  stays table, day chips, guide sheet. `iti_program` days carry `lodge_kind`.
- **`cover_photo`** (any program, samples included; copied to the programs made from it): `"destination:21"` (that destination's
  first photo; `"destination:21:3"` = its 3rd), `"lodge:154"`, an https URL, or null = automatic. Automatic = the park where most
  days are spent; with no park day (a trek), the destination with the most nights (the night's destination or its lodge's area,
  towns last). `iti_program` returns `cover_photo` (chosen, or null) and `cover` (the photo the documents use).
- Trekking samples: `iti_samples` rows carry `safari_type`; the Kilimanjaro ones are `trekking` (first: #391 Marangu 8 giorni).
  The Final-program sample picker never mixes trekking and safari samples (−25 points) when most Calc nights are in huts /
  campsites or its code names the route.

#### `iti_update_program` (POST)
`program_id`, `fields` (same list — `ref_number`, `show_tip_note`, `pax_open` and `pax_label_<lang>` included, see the rules above; an empty `pax_label_<lang>` clears it — plus `terms_variant` = `direct` | `agency` | `auto` (from the linked request: the agency's own T&C first, see **T&C**), **or** `terms_id` = one active standard version from `iti_terms_list` (30 Nov 2026), and `lead_request_id` = the Hub request to link, null to unlink: a new link applies the request's T&C, unless `terms_variant` / `terms_id` is given, and adds a timeline line) → `changes`
(a T&C change shows as `terms_id {from, to, name}`, with `variant_from` / `variant_to` for `terms_variant`, `name_from` for `terms_id`).
Dry-run unless confirm. `terms_variant` and `terms_id` in the same call → 400; `terms_id` not an active standard version (unknown, inactive,
another program's dedicated T&C) → 400; either one on a program with its own dedicated T&C → **409** (remove it first: `iti_terms_override`
with `"remove": true`). Not on samples (client field).
`fields.arrival` / `fields.departure` (1 Dec 2026): the guests' international flights, as written in the Calc
("ET 867 ADD-JRO 21DEC 15:45-18:05", "ET 814 JRO-ADD 26DEC 19:10"; `""` / null = remove) → `iti_program_booking`, used by
`iti_vouchers`, the documents (a ✈ line on the arrival / departure day) and `iti_program` (`arrival` / `departure`: raw + parsed +
`day`). `changes.arrival {from, to, parsed}`; a text not readable is kept and shown as text (`changes.arrival.warning`).
Times in 24 or 12 hours (23 Dec 2026): "07.10 PM" = 19:10, "12.15 AM" = 00:15; the text stays as written, `parsed` has 24 h. AM / PM
on one of the two times only ("7:10-9:30 PM") → the other is kept as written, never guessed, and `changes.arrival.warning` (also
`parsed.warning`) says to check it. The leg's date is read after the route or before the flight number, `25SEP` or `25.09.2027` /
`25/09/2027`; an arrival landing after midnight (23:30-01:10) has the landing day.
Not on samples. The final from the Calc fills them from the Calc's arrival / departure cells.

#### T&C of the programs (30 Nov 2026)
Standard versions (ITI Settings → T&C, `program_id` NULL): **1 STANDARD DIRECT**, **2 STANDARD AGENTS**, plus any agency's own version.
Which one a program prints: its `terms_id`, else the linked request's — direct client (`-Drct` folder) → DIRECT; agency → the agency's
own version when `agencies.iti_terms_id` is set (`update_agency iti_terms_id`, Agencies page "Programs T&C"), else STANDARD AGENTS.
Set on `iti_create_personal`, `iti_final_from_calc`, `iti_import_program`, a new `lead_request_id`, `terms_variant: auto` and the Hub
"Create from sample" buttons; never over a program's dedicated T&C. The default of a variant is the latest active version whose name
starts with "STANDARD" (then any other name with DIRECT / AGENT in it); a version set on an agency is never another agency's default.
`terms` in `iti_program` / `iti_create_personal` / `iti_update_program`: `{variant (direct | agency | custom), terms_id, name, source
(program | agency | country | request | default), deposit_pct, request_variant, expected {terms_id, name, source}}` — `expected` = what the
linked request's agency / channel gives: a `terms_id` different from `expected.terms_id` (and not `custom`) is worth checking.

**Country versions (8 Dec 2026).** A standard version whose name names a country ("STANDARD AGENTS KENYA", "STANDARD DIRECT KENYA":
no Arusha Medivac paragraph) is picked only for a program of that one country (`iti_programs.country` / its days' destinations, as the
documents' "Safari privato in Kenya"; `TZ+KE` = mixed → the Tanzania version) — before the agency's own version too (`source`
`country`). Never the default of its variant for other programs. `iti_update_program` `country` on a program linked to a request
re-applies its T&C (`changes.terms_id.why` = `country`); after days are rewritten, `terms_variant: auto` does it.

#### `iti_terms_list` (GET)
`active_only?` (default 1), `with_content?` (0 / 1), `lang?` (with `with_content`: only that language) → `terms[]` `{id, name,
variant (direct | agency | null, from the name), effective_date, is_active, deposit_pct (from the EN text: "30% deposit" / "deposit of
30 %"; null if not found), agencies [{id, name}] (agencies using it as their own T&C), content_<lang>?}` + `program_overrides_count`
(programs with their own dedicated T&C).

```bash
curl -sA "$UA" -H "$H" "$U?action=iti_terms_list"
```

#### `iti_terms_override` (POST)
A personal program's **dedicated T&C** (only that program; never a sample) — same as the "Dedicated T&C for this program" box of
the Hub editor (`iti_terms_override_save()` / `iti_terms_override_remove()` in `iti_terms.php`). **Dry-run unless `"confirm": true`.**
`program_id`*, `name?` (default the existing override's, else "Custom — program #<id>"), then either
- `from_terms_id` (copies the 5 languages of a standard version) and/or `replace` `[{from, to}]` — plain text applied to every
  language; a space in `from` also matches `&nbsp;` / U+00A0 (kept as it was), a `from` starting / ending with a digit never matches
  inside a longer number (`30%` does not touch `130%`); `30%` does not match `30 %` — give both;
- or `content_<lang>` (HTML, sanitised like the editor) for the languages given; the others keep the base.
The base is the existing override, else the T&C the program prints now (so `replace` alone works). `from_terms_id` + `content_<lang>` → 400.
`remove: true` → deletes the override and puts the program back on its linked request's T&C (agency's own / channel; `then`).
Dry run → `action` (create | update), `override_id`, `name`, `base`, `deposit_pct {from, to}`, `languages.<lang> {length_before, length,
replacements, excerpts[] (≤ 5 per rule: "…before [old → new] after…")}`, `warnings[]` (a language with 0 replacements, an empty text);
confirmed → also `terms_id` (the override) and `terms` (`variant: custom`). Logged in `agent_audit_log`.

```bash
curl -sA "$UA" -H "$H" -X POST "$U?action=iti_terms_override" -d '{"program_id":476,"from_terms_id":2,"replace":[{"from":"30%","to":"20%"},{"from":"30 %","to":"20 %"}]}'
curl -sA "$UA" -H "$H" -X POST "$U?action=iti_terms_override" -d '{"program_id":476,"remove":true,"confirm":true}'
```

#### `iti_terms_save` (POST)
A **standard** version (ITI Settings → T&C; admin — the Agent API acts as Roberto's agent). **Dry-run unless `"confirm": true`.**
`id?` (update; none = create), `name` (required on create; unique among standard versions; the variant comes from it: DIRECT / AGENT…),
`effective_date?` (YYYY-MM-DD, default today), `is_active?` (default 1), and the texts as in `iti_terms_override` (`from_terms_id` and/or
`replace`, or `content_<lang>`; create needs `from_terms_id` or `content_<lang>`). Same dry-run report (`deposit_pct`, `languages`,
`warnings`) → confirmed `terms_id`. A new version for one agency is not the default of its variant (a "STANDARD …" name wins): set it on
the agency with `update_agency iti_terms_id`.

```bash
curl -sA "$UA" -H "$H" -X POST "$U?action=iti_terms_save" -d '{"name":"YEADIMTRAVEL AGENTS","from_terms_id":2,"replace":[{"from":"30%","to":"20%"},{"from":"30 %","to":"20 %"}]}'
```

#### `iti_update_day` (POST)
`program_id`, `day` (number), `fields`: `day_title_<lang>`, `narrative_<lang>`, `end_lodge_id` **or** `end_lodge`
(name, must match one lodge), `end_lodge_custom`, `room_type`, `room_category`, `destination_id`, `destination_custom`, `meal_breakfast` /
`meal_lunch` / `meal_dinner` (0/1), `own_arrangement` (0/1, own-arrangement stay — see Day items) → `changes`. Dry-run unless confirm.
A new lodge in another beach locality (Mvuvi, Kiwengwa → The Z Hotel, Nungwi; 22 Dec 2026) also swaps the name in the day titles and the
subtitle, every language → `locality` `{swaps[], titles[] (day numbers), subtitle, check[]}`; `check` = texts naming the old place, not changed.

#### Day items (used by `iti_create_personal` `days[]`, `iti_set_days`, `iti_add_day`, `iti_update_day`)
Every key optional: `day_title_<lang>`, `narrative_<lang>`, `end_lodge_id` | `end_lodge` (name), `end_lodge_custom`,
`room_type` (free text in the program language, e.g. "1 camera matrimoniale + 1 tripla"; shown next to the lodge, ignored with no overnight),
`room_category` (Nov 2026: the hotel's room category as the hotel names it, e.g. "Junior Suite Sea View" — beach hotels, Meliá…;
pick from the lodge's `room_categories` when it has them; printed as written in every language, before the room type:
"Junior Suite Sea View (1 camera matrimoniale)"; ignored with no overnight; not kept by `iti_save_as_sample`), `destination_id` | `destination` (name or code), `destination_custom`, `start_lodge_id`, `start_destination_id`,
`start_custom`, `transfer_route_id`, `transfer_custom`, `meal_breakfast` / `meal_lunch` / `meal_dinner` /
`meal_all_inclusive` (0/1), `own_arrangement` (0/1, below), and three lists — each one given **replaces** the day's list (`[]` = none):
- `transfers`: **preferred** `[{transfer_route_id, game_drive?: 0|1}]` — a road transfer from the catalogue (`iti_transfer_routes`),
  printed in every document language with the route label ("Karatu – Ngorongoro – Serengeti, circa 3 ore" / "…, about 3 hours");
  `game_drive: 1` = "with a game drive on the way", no time. Free text only when no route fits:
  `["Dar airport – Serena Hotel, about 40 min", …]` (program language) or `[{description, text_<lang>?: "<translation>"}]`;
  a free text whose text is unchanged keeps its translations, and a document in another language prints it only with its
  `text_<lang>` (else left out and listed in `missing_texts`). `structure[]` returns catalogue transfers as
  `{transfer_route_id, game_drive, description}` (description = the label in the program language) and free texts as strings.
  Flights go in `flights`, not inside a transfer text;
- `activities`: `[{activity_id} | {activity: "<name>"} | {custom: "<text>", text_<lang>?: "<translation>"}]` (see `iti_activities`; a catalogue activity shows its own name);
  a free-text activity (`custom`, stored as `activity_custom` + `custom_note_<lang>`, e.g. "Fotosafari" / "Game drive" in
  samples imported from WeTu) shows its `text_<lang>`, else the custom text. The Hub editor lists these too and keeps their
  translations when a day is saved (before Oct 2026 it did not show them, and saving the day deleted them);
- `flights`: `[{flight_route_id | custom, airline?, flight_no?: "UI 403", dep?: "07:40", arr?: "10:05", note_<lang>?}]` (see `iti_flight_routes`).
  `flight_no` and the times go on the flight voucher and on the transfer to / from the airport that day.
`iti_program` returns `structure[]`: the stored days in this same shape (with ids), to edit and send back.
Flights are shown on the day (magazine web, Word, PDF, neutral PDF, public link) as "✈ Dar Es Salaam → Ruaha · 07:40–10:05":
**the airline is printed only once the flight has a `flight_no`** (ticket issued) — "✈ Dar Es Salaam → Ruaha · Auric Air UI 403 · 07:40–10:05"
(1 Dec 2026: the carrier is confirmed only after booking). Flight vouchers, the guide sheet and the Hub editor always show it;
`airline` is still copied from the route (needed for the booking). `iti_program` day `flights` = the client text.
**Own arrangement (17 Nov 2026):** `own_arrangement: 1` on a transfer (`{transfer_route_id, own_arrangement}` or
`{description, own_arrangement}`) or a flight = booked by the clients. Every document (web, PDF, Word, guide sheet) prints the
route followed by "own arrangement, not included — our services resume on arrival" (5 languages, `iti_oa_text()`; on the
program's last day only "own arrangement, not included"; an own-arrangement flight shows no airline or flight number); such a
transfer gives no transfer time to the day, and vouchers leave the row out. `structure[]` returns the flag (a free-text
transfer with it comes back as `{description, own_arrangement: 1}`). Hub editor: the "Own arr." box on each transfer / flight row.
**Own-arrangement stay (18 Nov 2026):** day field `own_arrangement: 1` = the night's hotel is booked by the agency / clients
(`end_lodge_custom` = the hotel name, e.g. "Seaclub Style Sandies Nungwi Beach"; a catalogue `end_lodge_id` is allowed too).
Every document prints the hotel name followed by "own arrangement, not included" (IT "organizzazione personale, non incluso";
`iti_oa_stay_text()`, 5 languages), with **no room and no meals** for that night (lunch / dinner of the day and breakfast of
the next morning are left out, the stays summary shows no meal plan); **`iti_vouchers` (and the Hub "Vouchers" button)
issue no accommodation voucher** for it and give no "no phone, GPS" warning — the transfers to / from that hotel keep
their vouchers (we do them). Programs made before the flag: a hotel text "Own Arrangement", or one containing "own
arrangement" / "organizzazione personale", counts as the same. `structure[]` returns `own_arrangement` (0/1), `iti_save_as_sample`
keeps it. Hub editor: the "🏨 Own Arrangement" tick in the day's Accommodation block (choosing "Own Arrangement" as the lodge sets it too).
The final from the Calc sets it on its own (below).

#### `iti_create_personal` without a sample
No `sample_id` = blank program for a trip with no matching sample: `fields.title_<display_language>` and `days[]`
are required. With a `sample_id`, `days[]` (optional) replaces the sample's days.

#### `iti_set_days` (POST)
`program_id`, `days[]` (ordered day items) → replaces all the days (and their transfers / activities / flights) in one
transaction; `duration_days` follows. Dry-run (counts, validation errors) unless `"confirm": true`.

#### `iti_add_day` / `iti_delete_day` (POST)
`program_id`, `after_day` (0 = at the start) + `fields` (day item) / `day` → the following days are renumbered.
Dry-run unless confirm.

#### `iti_inclusions` (GET) / `iti_update_inclusions` (POST)
`iti_inclusions` `country?` (`TZ` | `KE` | `TZ+KE`), `kind?` (`safari` | `trekking`) → the standard rows `{std_id, country, program_kind, text_<lang>}` by `included` / `excluded`;
with `country`, only that country's rows and the `ALL` ones (a Kenya programme never gets NIC / the Tanzania visa; TZ+KE gets both);
with `kind`, only that kind's rows and the `ALL` ones (a trek: the crew's tips, not the guide's).
`iti_standard_inclusions.country`: `TZ` (every row before Oct 2026), `KE` (eTA, health insurance USD 44 — seeded), `ALL` (set by hand for generic items).
`iti_standard_inclusions.program_kind` (21 Nov 2026): `ALL` (default), `safari` (the guide's tips, std 4), `trekking` (the crew's tips — seeded).
`iti_update_inclusions`: `program_id`, `included[]` and / or `excluded[]` — items `{std_id}`, `{text_<lang>…}` or a
plain string (program language). Each list given replaces that list in one transaction; an empty list is refused.

#### `iti_update_standard_inclusion` (POST)
`std_id`*, `text_<lang>` (at least one; only the languages given change, an empty text or one over 1000 characters is refused)
→ `{std_id, item_type, changes {text_<lang>: {before, after}}, linked_rows, rows_with_own_text}`. Dry-run unless `"confirm": true`.
Programme rows that keep their own copy of the text do not follow the standard row (their text wins): `rows_with_own_text` counts them.

#### Master data: `iti_flight_routes`, `iti_activities`, `iti_transfer_routes` (GET) and `iti_create_…` (POST)
- `iti_flight_routes` `q? from? to?` (airport name or code); `iti_create_flight_route` `fields`: `from_airport`*,
  `to_airport`*, `from_code`, `to_code`, `operator`, `flight_type` (`scheduled`|`charter`), `duration_min`, `notes_<lang>`.
- `iti_activities` (list with all 5 languages, see **ITI master data — activities**); `iti_create_activity` `fields`:
  `name_en` / `name_it`*, `name_<lang>`, `activity_type`
  (`game_drive`|`walking_safari`|`cultural`|`boat`|`balloon`|`hiking`|`beach`|`other`), `destination_id` | `destination`,
  `description_<lang>`, `duration_hours`. A language not given stays empty (no copy of another language, since 15 Oct 2026).
- `iti_transfer_routes` `from? to?` (name or code) → `{id, from_destination, from_name, via_destination, via_name, to_destination,
  to_name, duration_min, distance_km, road_type, labels {<lang>: text}, own_labels {<lang>: written label}}`.
  `iti_create_transfer_route` `fields`: `from_destination`*, `to_destination`* (id, name or code), `via_destination`
  (printed between them), `duration_min`, `distance_km`, `road_type` (`tarmac`|`gravel`|`mixed`), `label_<lang>`, `notes_<lang>`
  → also `labels` (what the documents will print).
- `iti_update_transfer_route` (Nov 2026) `route_id`, `fields`: the same (`via_destination: null` removes it, `label_<lang>: ""` goes back
  to the generated label) + `is_active` → `changes`, `labels_before` / `labels_after`, `linked_day_transfers` (every programme linked to
  the route prints the new label). Dry-run unless confirm.
Duplicates are refused with the existing id. Dry-run unless confirm.

**Transfer labels (10 Nov 2026).** A route prints `label_<lang>` when written; otherwise it is generated: the short place names in the
document language (park / conservation-area / "Town" words dropped: "Parco Nazionale del Serengeti" → "Serengeti"), the via-point,
and the duration ("circa 1 ora e mezza", "about 1.5 hours", "environ 1 h 30", "aprox. 1 hora y media", "ca. 1,5 Stunden"). A place
without its name in the language → the transfer is left out and `missing_texts` lists the destination (`name_<lang>`). The durations
are those the samples sell (Roberto, 10 Nov 2026), not road estimates. Hub page: ITI → Transfers & Flights (via + labels);
the day editor picks transfers from this list (free text still possible).

#### Programmes outside Tanzania — country (Oct 2026)
`iti_programs.country` (`TZ`, `KE`, mixed `TZ+KE`; `fields.country` in `iti_create_personal` / `iti_update_program`, `null` = from the
destinations): empty → the countries of the programme's destinations (`iti_destinations.country`, the name: "Kenya"), else Tanzania.
It sets the cover kicker ("Safari privato in Kenya", "Safari privé en Tanzanie et au Kenya") and the standard included / excluded
of an import. `iti_program` returns `country` and `source` (`{supplier, file}` of an imported programme — internal, never printed).
T&C and the contacts on the documents are always Savannah's (office + emergencies), whatever the country.
Columns / table added lazily on first use (`iti_ensure_country_schema()`, no migration to run).

#### `iti_create_destination` (POST)
`fields`: `name_en`*, `country`* (`KE` / `TZ` / … or the name), `name_<lang>` (the documents print the destination only in
the programme language: send `name_it` too), `code` (3–4 letters, unique; made from the name when missing: Amboseli → AMB,
Tsavo West → TSW), `type` (`park` | `reserve` | `lake` | `city` | `beach` | `airport` | `other`), `region` (default from the
type: park / reserve → National Parks, airport → Airports, else the country), `latitude`, `longitude`, `description_<lang>`.
Same name (EN / IT) or code → **400** with `existing` (the row). Dry-run (`would_create`, `missing_names`) unless confirm → `created`.
Cover photo afterwards with `iti_destination_photo`. Airports / airstrips stay separate rows (flights and transfers only).
`iti_destinations` takes `country?` (`KE` or the name) and `missing=stub`; rows show `country`, `type`, `needs_completion`.

#### `iti_import_program` (POST) — a partner's programme (text) → a Savannah personal programme
The text (Word / PDF / email) is parsed by Claude (Cowork now; a Hub page with the Anthropic API later — same code path,
`modules/iti/includes/iti_import_service.php`), never by PHP: the input is already structured.
```json
{ "lead_request_id": 3138, "country": "KE", "display_language": "it", "create_missing": true,
  "fields": { "title_it": "Kenya Classic – Gruppo Bramardi", "title_en": "Kenya Classic", "pax_adults": 15,
              "price_table_json": [...], "price_notes_it": "...", "ref_suffix": "KenyaClassic" },
  "source": { "supplier": "BTG", "file": "BTG_Kenya_7N8D_....pdf" },
  "days": [ { "day_title_en": "Nairobi – Amboseli", "day_title_it": "Nairobi – Amboseli",
              "narrative_en": "...", "narrative_it": "...", "destination": "Amboseli National Park",
              "end_lodge": "Kibo Safari Camp", "meals": "B,L,D",
              "activities": [{"custom": "Game drive", "text_it": "Fotosafari"}],
              "transfers": ["Nairobi – Amboseli, circa 4 ore"] } ],
  "included": [{"text_en": "...", "text_it": "..."}], "excluded": [{"text_en": "...", "text_it": "..."}] }
```
- **Days:** the day items of `iti_set_days` (both languages stored: `_en` and `_<display_language>`) plus `destination` /
  `end_lodge` as text (or `destination_id` / `end_lodge_id` to force a row), `meals` (`"B,L,D"`, `"(B,L,D)"`, `BB`, `HB`, `FB`, `AI`;
  `meal_*` keys win). For new rows: `destination_type`, `destination_country` (required for a new destination of a mixed
  programme), `destination_name_<lang>`, `end_lodge_type`, `end_lodge_category` (default from the name / `mid`; a name with
  "Hut" / "Huts" → `hut`, a Kilimanjaro / Meru route camp — Shira, Barranco, Karanga, Barafu, Mweka… Camp — → `campsite`,
  both without category).
- **Name matching** (only rows of the programme's countries; airports never): exact 100 → same without the generic words
  (Camp / Lodge / Resort / Hotel / & / Spa; National Park / Reserve …) 95 → one contained in the other 85 → similarity %; ≥ 80 and
  not tied = matched. `matches[]` `{kind, text, matched_id, matched_name, score, candidates[]}`.
- **Not found:** with `"create_missing": true` stubs are created (`needs_completion = 1`; a lodge's area = the day's
  destination; a name that exists in another country or inactive → `conflict`, pass the id). Without it, `to_create[]` lists them
  and a confirm stores them as free text on the day.
- **Included / not included:** the lists given, plus the country's standard items not already there (`"standard": false` = only the given),
  of the programme's kind (a trek: the crew's tips, not the guide's; a safari with a hut / campsite night: both), placed before the
  catch-all line when the list has one. `safari_type` as `iti_create_personal` (a route name in the ref → `trekking`, tip note off).
- **ref_number:** `fields.ref_number`; else the request folder's programme Word (as `iti_create_personal`); with none there
  `NN_<folder>_<ref_suffix or title before " – ">` (`01_Kenya2027(BramardiViaggi-Roberto)_KenyaClassic`). Several Words → 409.
- **Supplier guard:** any text (all but `source`) containing a blocklisted term or `source.supplier` → **422** `supplier_hits[]`
  `{field, term, supplier}`, nothing saved. Same guard on `iti_update_program`, `iti_update_day`, `iti_set_days`, `iti_add_day`,
  `iti_update_inclusions`, `iti_save_texts` and `iti_document` (on the printed texts) for programmes with a `source.supplier`.
  (Edits on the Hub page `program_edit.php` are not checked.)
- **Dry run** (default) → `country`, `title`, `ref_number` / `ref_source`, `safari_type`, `terms_variant`, `days[]` `{day, title,
  destination {state: matched|new|text, id, name}, lodge {…}, meals}`, `matches[]`, `to_create[]`, `included[]`, `excluded[]`,
  `warnings[]` (day without destination / lodge, last day with a lodge, meals not given / no dinner / lunch on the last day,
  `nights` ≠ days − 1, `_<lang>` texts missing or looking English, Tanzania items on a non-TZ programme, Kenya without eTA),
  `photo_gaps[]`, `text_gaps[]` (lodges / destinations without photos or without text in the programme language).
- **Confirm** → stubs, programme (blank, `stage` proposal, T&C of the request's channel), days and lists in **one transaction**
  → `program_id`, `created {destinations[], lodges[]}`, `links`, `program`.

#### `iti_supplier_blocklist` (GET / POST)
GET → `blocklist` `{"BTG": ["BTG", "Bridge The Gap", "btgltd.com"], …}`. POST `supplier`, `add[]`, `remove[]` (names, brands,
domains, e-mails, phone numbers — matched as whole words, any case; phones by their last 9 digits). Dry-run unless confirm.
Also editable in the Hub: ITI → Settings → Partner names.

#### `iti_save_as_sample` (POST)
`program_id` (a finished personal program), `title` or `title_<lang>` (required), `code?` (Calc code) → a new sample:
same days / lists, client data removed (dates, pax, prices, request, publication). The personal program is not changed.
Dry-run unless confirm. `code` must be free (no sample has it, main or extra) → else **400**; with a code Roberto gets a
memo to check the new sample (the code applies to every booking). The code is what the Calc file name gives, e.g.
`…_ChuiSafari_Calc.xlsx` → `ChuiSafari`.

#### `iti_publish` (POST)
`program_id`, `publish?` (default true; false = unpublish) → `links.public` (with prices), `links.agency` (no prices, for agencies). Dry-run unless confirm.
Only needed for samples: a personal program's link is on without it (unpublish does not turn it off; cancel does).

#### `iti_delete_draft` (POST, 21 Nov 2026)
`program_id` → deletes a leftover personal draft for good (days, prices, inclusions with it). Refused (400) for a sample, a
program linked to a request (`lead_request_id`), one ever published (`is_published`) or a final program. Dry run (default) →
`program_id`, `title`, `status`, `ref_number`, `days`, `created_by`, `created_at`, `copies[]` (programs made from it: they keep
their content, only their `sample_id` link is cleared); `"confirm": true` → the same + `deleted: true`. Case: program 390, the
draft sample 391 was saved from. Ask Roberto before confirming.

#### `iti_calc_plan` (GET) / `iti_final_from_calc` (POST)
`request_id`, `sample_id?` (this booking only; default: the sample chosen from the Calc content, below), `lang?`, `file?`, `sheet?`,
`price_sheets?` (list or `"10PAX,11PAX,12PAX"`).
- **Sample chosen from the Calc content (16 Nov 2026)**, not from the file name (a Calc saved as 02 from 01 keeps the name
  but may be another trip): every sample is scored on the share of Calc nights it matches (same lodge, same destination or a
  lodge within 30 km), season of its title (+2 / −10), private vs group (−15), the sample tagged with the file's code (+3,
  tie-break), language. Chosen when the best matches ≥ 70% and is 5 points ahead; else the code's sample when within 10
  points of the best; else none (→ pass `sample_id`; generating then leaves Roberto a memo `iti-sample-nofit:<code>`).
  With fewer than half the hotels mapped the content says little: the code's sample is used for now. Plan: `sample`
  {id, title, `chosen` (Calc content | Calc name (content not decisive) | by hand), `why`} and `sample_choice`
  {auto, how, why, reliable, hotels_mapped "n/m", ranking[] {id, title, fit %, days, why} (best 5)}.
- **`sheet`**: the pax sheet the programme is built from. A quote Calc often has several pax sheets and none marked CONF:
  without `sheet` → 400, and the message lists the sheets. **Sheets hidden in Excel are not part of the Calc** (24 Nov 2026,
  `sc_xlsx_sheets()`, and SafariCheck `visible_sheets()`): not listed, not counted for CONF, never read by default — one visible
  pax sheet + hidden old quotes = a clean Calc. A hidden sheet named in `sheet` is still read.
- **`price_sheets`** (quote for several group sizes): the price table gets one row per sheet, "Quota per persona, base N pax",
  smallest group first, with no total. The `sheet` is always included. A sheet whose nights or hotels differ from `sheet` is
  flagged in `calc.warnings` and `same_itinerary: false`, because it is another itinerary, not a price option. Never for GRP
  group departures ("base N pax" is forbidden there).

**Required in the Calc (9 Nov 2026):** adults / teenagers / children, room types (cell under ROOMS TYPE) and dates that are not
the template's (not in the past; if not known yet, likely dates, then `dates_indicative: 1`). The plan's `review` =
`{errors[], warnings[], singles, expected_total}`: with `errors` nothing is generated (409). The total on the program is always
F10, filled by the seller with discounts and supplements; `warnings` reports when it differs from adults × F9 + teenagers and
children at their prices + single supplement × singles. The price table shows the teen / child price with its discount in the label,
and a single supplement row when the room types have singles (also for 1 pax). The Hub page asks to confirm pax, rooms, dates and prices first.
**Quote** (request not Booked yet): no room types is a `review.warnings` line, not a blocking error; with several `price_sheets`
the days get no room type.
**Day rows (12 Nov 2026):** a row of the day table is a day when it has a date / formula in A **or** text in column B
(PARK/OVERNIGHT): a day inserted by hand often leaves the departure row with no date. Such a row gets the previous day + 1 and a
`calc.warnings` line "Row N has no date: used … Fix the Calc." A row with a hotel / activity / fees but no date and no column B is
a `review.errors` line (blocking), never silently dropped. `calc.days` / `calc.nights` (nights = days − 1, the last row being the
departure day), `price_options[].nights`, `nights[]` and the program's duration all come from that one day list; a last row with
a hotel is warned ("no departure day"). The generation also refuses (nothing saved) if the program does not get one day per Calc row.
**Group departure still filling up:** `group_open: 1` (Hub: the tick on the confirmation step) lifts the pax and room types requirement (`review.open_errors`);
dates stay required. The program then has `pax_open` 1, safari type group, no participants, no room types and no total: only the price list per person (adult, teen and
child with discount, single supplement). Regenerate without it when the group is final.
**Eleonora Ongaro discount:** `promo_ongaro: 1` (Hub: the tick on the confirmation step, 25 Nov 2026) for the clients of the blogger:
every per-person price in `price_table` is 100 USD lower (`ITI_FINAL_PROMO_PP`), the total by 100 × the paying pax (single supplement
unchanged), plus a last row without price "Sconto Eleonora Ongaro: 100 USD a persona, già applicato". The Calc itself is not changed.
**Day trip:** a day added from the Calc in the same lodge as the night before keeps its route when the route starts where the lodge is (Karatu → Lake Eyasi, lodge in Karatu); the day text is then the description of the place reached.
**Activity of the place (17 Nov 2026):** a day added from the Calc whose Calc activities include a catalogue activity tied to
the day's destination (or to the place reached on a day trip) gets that activity's description as day text, not the
destination's (which the documents already print in the destination box). The Calc "crater" fee maps to the activity
"Ngorongoro Crater game drive" (destination NCA): a crater day added from the Calc then tells the descent into the crater. A
game drive tied to a place also replaces the day's plain "Fotosafari" / "Game drive" line (a sample day keeps its text).
**Departure day (17 Nov 2026):** the Calc's last day takes the sample's departure day only when both leave from the same
place — the first place of the Calc label vs the first place of the sample day's title ("Serengeti Kogatende-Arusha" never
takes "Karatu-Arusha-Kilimanjaro", although both name Arusha); otherwise it is added from the Calc (its route alias needed).
A flight added from a route alias on a day with no flight cost in the Calc is saved as **own arrangement** and the day is
flagged for review.
**Own-arrangement hotel (18 Nov 2026):** a Calc night whose hotel is a lodge alias without `lodge_id`, or whose text contains
"own arrangement" ("Riu Palace Nungwi - own arrangement", no alias needed, never blocking) → `nights[]` `own_arrangement: true`,
`lodge_state` `'own'` (was `'nothing'`), `lodge` = the name without the suffix; the day gets `own_arrangement` 1, `end_lodge_custom`
"Riu Palace Nungwi", no room type / category, no lunch / dinner that day and no breakfast the next morning (see Day items).
A text with "own arrangement" whose alias points to a lodge keeps the lodge and is flagged the same way. A second night under the same Calc label ("Serengeti-Northern" twice) is never a day trip: no transfer
and no destination text that day.
**Start of the day (24 Dec 2026):** each day must start where the guests slept the night before (`nights[]` `start_area`; the Serengeti
is told apart by the lodge's coordinates: Northern Serengeti / Central Serengeti / Ndutu; Karatu, Ngorongoro, Manyara and Lake Eyasi are neighbours).
A sample day that starts in another area is not matched, or only as a last resort when it ends in the same lodge: then
`sample_text_used` is false, only its activities and meals are kept, and title, text and transfer are made as for an added day. The route
of an added day comes from its label's alias only when it starts there; else from a catalogue route between the two areas (flagged); else there is
no transfer and the flag "No route from X to Y in the catalogue". A day kept from the sample whose first road transfer starts elsewhere is
flagged too. Never on day 1, on a day with a flight or to / from an island, or on another night in the same lodge.
**Orangi meal plan (24 Dec 2026):** lodge 1 (Serengeti Orangi River Luxury Lodge) is AI, or FB at the Kifaru price. The meal written in the
Calc always wins (`meal_from` `text`; AI under 640 USD per double = a `review.warnings` line); not written, it comes from the price per double
= accommodation cost ÷ (paying pax ÷ 2): up to 560 → FB (flagged), 640 or more → AI (`price`), before the alias's `meal_basis`. In between, with no
price or with single rooms → a `review.errors` line (blocking): the seller writes AI or FB in the Calc. Limits: `ITI_FINAL_ORANGI` (iti_final.php).
**Seller:** the program goes under the request's seller (`seller` in the plan = username; pass `seller` for another active one), in `created_by`;
who generates it stays in `generated_by`, so someone can finalise programs for other sellers.

Plan: `calc` (file, files = every Calc of the folder, rev, pax, sheet, sheets = pickable sheets, warnings, days, nights,
price_options [{sheet, pax_total, pax, price_to_customer, nights, same_itinerary}], price_table = the rows the programme
will get), `sample`, `nights[]` (date, label, hotel text → lodge, state (`ok` | `unmapped` | `own` | `none`), own_arrangement, meal,
meal_from (`text` | `price` | `alias` | null), room_category, activities, from_sample_day, sample_text_used, start_area, flags), `unmapped` {lodge|activity|route: {norm: text}}, `blocking`, `existing_finals` (id, calc_file,
superseded_by). Several Calc files (e.g. the same safari with other lodges) → pass `file`; each file has its own final.
GRP member: the Calc is found in the group folder when the client folder has none, read on the client's sheet (see `read_calc`).
`iti_final_from_calc` with `"confirm": true` generates the final program (an older final built from the same Calc
file is superseded) → `program_id`, `program`, `calc {file, warnings}`. 409 when the Calc cannot be read.
`calc.warnings` (plan, dry run and generation; also in `read_calc`) has a line when AM / PM is written on only one of the two times of
the guests' arrival / departure flight (23 Dec 2026, see `iti_update_program`).
Title = sample title + client name: the Calc guest who is the Hub customer (case, accents, spaces ignored), else the first guest;
a name all in capitals is written in proper case ("MARTINA ELISEO" → "Martina Eliseo").
How the plan and the final are built (`modules/iti/includes/iti_final.php`, same on the Hub page "Create Itinerary Program
from Excel Calc"):
- **Sample choice**: from the Calc content (`iti_final_pick_sample()`, see above). The Hub shows the reason and the next
  closest samples with their %, and the picker lists the closest first. Each park where the Calc sleeps and the sample
  never goes (or the sample sleeps and the Calc never names) costs 15 points (`ITI_FINAL_AREA_PENALTY`, Karatu = Ngorongoro,
  gateway towns and Zanzibar ignored — a beach extension is added from the Calc; why: "not the same parks (Serengeti)"):
  two Ndutu nights never take Duma Short + Zanzibar.
- **Subtitle places**: a sample place the final no longer visits is swapped in the subtitle for the Calc's place of the same
  area (Central Serengeti → Ndutu; `iti_final_subtitle_places()`); a Calc place of an area the sample never names
  (Zanzibar after a safari-only sample) is appended.
- **Beach extension in the intro**: Calc nights in Zanzibar, Mafia or Pemba (`ITI_FINAL_BEACH_AREAS`, from the lodge's
  destination) that the sample intro does not name add, in every language, "Estensione mare a Zanzibar." / "Beach extension
  in Zanzibar." … before "Safari in breve:" / "The safari at a glance:" and the place at the end of the "- Destinazioni:" /
  "- Destinations:" line (`iti_final_intro_add_beach()`). A part whose marker is missing is skipped.
- **Sample lodges kept only as text** ("Mara Pure Migration (Jul - Oct)") are read through the lodge aliases, else the closest
  lodge name, so the day still matches; the plan flags them ("link the lodge in the sample").
- **Places check** (23 Oct 2026): the Calc label ("Znz-Home", "Karatu-Ark-ZNZ") and the sample day (titles + destination)
  are read as places (Kili/JRO → Kilimanjaro, Ark → Arusha, Znz/Kiwengwa/Nungwi → Zanzibar, Ndutu → Serengeti, crater →
  Ngorongoro…; unknown words such as "Home" are ignored). The Calc departure day takes the sample's last day only when
  the places do not clash — "Znz-Home" never takes a "Karatu-Arusha-Kilimanjaro" departure: it is added from the Calc and
  flagged "Departure not taken from the sample". A matched day whose places share nothing is flagged "Places differ".
- **Migration camps, season rule:** a camp is a lodge of type `mobile_camp` or one with a season twin (`season_twin_id`, see
  Lodges). Open months: the camp's own (`season_months`, ticked on the lodge page — e.g. Untamed, which also opens in the
  central Serengeti April–June and November: all year), else by area: north (Mara / Kogatende) June–October, Ndutu
  December–March, a camp that moves itself all but April, May, November. A night in a month the camp is closed goes to
  its twin when the twin is open: "Pure Migration" mapped once → Mara Pure Migration Camp in July, Ndutu Pure Migration
  Camp in January, with a "Season rule" flag; otherwise the night is flagged "closed in <month>". The lodge suggestion for an unmapped hotel text follows the same rule.
- **Room category** (Nov 2026): the words after the hotel name in the Calc hotel text (meal suffix removed) — "Melia Zanzibar
  Junior Suite Sea View (AI)" → "Junior Suite Sea View". Matched to the lodge's `room_categories` (exact, or close to exactly
  one: "Garden View" → "Garden View Room"); words that name a room but match none of them are kept as typed and the night is
  flagged "Room category … not in the lodge's list: check it". No room word left = no category. Never taken from the sample
  day, nor for a migration camp swapped to its twin.
- **Activities:** a Calc activity of the same kind as one already on the sample day (a common word of 6+ letters, e.g.
  "camminata"; game drives excluded) replaces it instead of being added next to it.
- **Prices:** the price table is the price to the customer from the Calc, per person for each pax type of the Calc —
  adult (F9 "Price to customer"), teenager ("Teenager price", H7), child ("Child price", H8) — then the total (F10
  "Tot price", bold: "Totale pratica (2 adulti, 1 ragazzo, 1 bambino)"), labels in the program language.
- **Added days** (not in the sample): another night in the same lodge gets no transfer and "Full day game drive" (beach:
  free day). Guest rows "TBA" / "waiting" / "?" are not saved as names. The title drops the sample's season / rate tags
  ("Lug-Set", "Inverno STO Dic2026-Mar2027") and ends with the first named guest of the Calc.

The new final's `ref_number` (`iti_final_ref_number()`): the ref of the final it replaces (kept when it was set by hand), else
the programme Word copied next to that Calc, else the Calc's name without `_Calc` (`01_Name(Agency-Agent)_Code`).

#### `iti_save_alias` (POST)
`type` (`lodge`|`activity`|`route`), `text` (the Calc text), `lodge_id` (+ `meal_basis` BB|HB|FB|AI) |
`activity_id` | `transfer_route_id` / `flight_route_id`. A lodge alias without `lodge_id` = own arrangement
(the night becomes an own-arrangement stay: hotel name + "own arrangement, not included", no voucher, meals or room). Dry-run unless confirm. The alias applies to **every** future Calc with that text, so only after
Roberto's ok on that alias. Logged in `iti_change_log` (see `iti_change_log`).

**Shared ITI data (16 Nov 2026).** Aliases, lodges, activities, destinations, routes, airlines and samples are changed on
the Hub by an admin only (`modules/iti/includes/iti_shared_service.php`); the API acts as Roberto's agent. The staff map
an unknown Calc text **for their booking only**: a mapping proposal, used at once for that booking and for the others only
after Roberto approves it (Hub ITI → Aliases → "Awaiting approval", or `iti_alias_decide`). `iti_calc_plan` counts a
booking's pending proposals as mapped and lists them in `mapped_for_this_booking_only` {lodge, activity, route}.

#### `iti_alias_proposals` (GET)
Staff mappings. Optional `status` (`pending` default | `approved` | `rejected` | `all`), `request_id`, `user`, `limit`.
Returns `proposals[]`: `id`, `type`, `text`, `target` (readable), the target ids, `meal_basis`, `request_id`, `customer`,
`status`, `proposed_by` / `_at`, `decided_by` / `_at`, `decision_note`, `alias_for_everyone_now` (an alias saved for that
text in the meantime: approving replaces it).

#### `iti_alias_decide` (POST)
`proposal_id`, `decision` (`approve` | `reject`), `note?`; to correct before approving, the right `lodge_id` (+ `meal_basis`) |
`activity_id` | `transfer_route_id` / `flight_route_id`. Approve = saved as the alias for every program (pending proposals
of other bookings with the same text and target are approved with it). Reject = the text is asked again for that booking.
Rejected or corrected → memo to whoever proposed it; `programs_to_check[]` lists that booking's programs generated since
(regenerate them). Dry-run unless confirm — only after Roberto's ok on that proposal.

#### `iti_change_log` (GET)
History of the shared ITI data, newest first. Optional `entity` (`lodge_alias`, `activity_alias`, `route_alias`, `lodge`,
`activity`, `destination`, `transfer_route`, `flight_route`, `airline`, `proposal`), `entity_id`, `user`, `q` (name),
`since` (`YYYY-MM-DD`), `limit` (≤ 500). Returns `changes[]`: `id`, `entity`, `entity_id`, `label`, `action` (create |
update | delete | approve | reject | restore), `changed_by`, `changed_at`, `source` (hub | agent_api), `note`, `restored`,
`changes` {field: {from, to}}. A change is put back by an admin on the Hub page ITI → History (no API action).

#### `iti_aliases` (GET)
Read only, for the review of the Calc mappings. Optional `type` (`lodge`|`activity`|`route`, default all), `since`
(`YYYY-MM-DD`: saved or changed from that day on), `q` (part of the alias). Returns `counts` (per type: `total`, `maps_to_nothing`)
and `aliases[]`: `type`, `alias`, `target`, `target_detail` (lodge: destination; activity: Italian name; route: the flight),
`ids`, `meal_basis`, `maps_to_nothing` (true = known text with no target: on purpose for "medivac" or an own-arrangement hotel,
to check otherwise), `changed_by`, `changed_at`. Corrections go through `iti_save_alias` after Roberto's ok.

#### `iti_tag_sample` (POST) — dry run only
`sample_id`, and `code` (the Calc code, e.g. `BeachSimba`) **or** `request_id` (+ `file?`: the code is read from that
request's Calc name) → what tagging would do: `code`, `sample` {id, title}, `as` (`main` when the sample has no code yet,
else `extra`: a sample never loses its own code), `removed_from[]` {id, title} (other samples holding the code),
`changed`, `note`. **With `"confirm": true` → 403** and a memo for Roberto (`iti-sample-code:<code>`): the tag is shared
by every booking, so only an admin sets it, on the Hub page "Create Itinerary Program from Excel Calc" → Sample program
("also tag it" ticked). Since 16 Nov 2026 the tag only breaks ties when the Calc content is not decisive and gives the
prices of proposals made from the sample; for one booking pass `sample_id` to `iti_calc_plan` / `iti_final_from_calc`.

Codes: one code → one sample; a sample has one **main** code (`hub_program_code`, the Calc template of its prices) and
any number of **extra** codes (table `iti_sample_codes`, e.g. a Classic Calc on the same programme).
`iti_final_find_sample()` looks at both.

### ITI master data — lodges and destinations
Code: `modules/iti/includes/iti_content_service.php` (+ `iti_photos.php`, shared with the Lodges / Destinations pages).
Photos are what the magazine layout (`&layout=mag`) shows: lodge card and stays (lodge, first photo = main),
day header and program cover (destination).

#### `iti_lodges` (GET)
`q?` (lodge / destination name), `destination?` (id, name or code), `active?` (`1` default, `0`, `all`),
`missing?` (`photos` | `room_photo` | `bathroom_photo` = no photo of that kind, huts / campsites left out | `coords` | `website` | `description_<lang>` | `placeholder` | `stub` = made by `iti_import_program`, to complete), `limit?` ≤ 300 →
`lodges[]` `{id, name, destination_id, destination, category, lodge_type, type, website, latitude, longitude, photos[], photo_kinds{}, room_categories[], description_langs[], active, needs_completion}`.
`photo_kinds` = what each photo shows, `{photo URL: room|bathroom|exterior|common|other}` (3 Dec 2026). The client documents show main photo, first
`room` ("Sample room") and first `bathroom` first; the other photos open in the online gallery.
`room_categories` = the room categories the hotel sells (beach hotels, Meliá…; `[]` for most lodges), offered as the day's `room_category`.
`lodge_type` is the name used by `iti_create_lodge` / `iti_update_lodge`; `type` is the same value, kept for older callers.

#### `iti_lodge` (GET)
`lodge_id` → the same plus `phone, emergency_phone, email, address, description_<lang>` (all 5).

#### `iti_destinations` / `iti_destination` (GET)
`q?`, `active?`, `missing?` (`photo` | `coords` | `description_<lang>` | `placeholder`) → `destinations[]`
`{id, code, name, region, latitude, longitude, cover_photo, lodges, description_langs[], active}`;
`iti_destination` (`destination_id`) adds `name_<lang>` and `description_<lang>`.

`missing=description_<lang>` also lists texts that are only the website blurb ("Savannah Explorers - Tour Operator for Safari
in Tanzania…"); `missing=placeholder` lists rows with that blurb in any language. The documents never print it: the box is
left out (no other language — see **Texts in the program language** under `iti_program`).

#### `iti_lodge_photos` (POST)
`lodge_id` + one of: `photos` [ordered final list, ≤ 12, first = main] | `add` [appended] ; `remove?` [];
`kinds?` {photo link as sent | current URL | upload `name`: `room`|`bathroom`|`exterior`|`common`|`other`, `""` clears} — may be sent alone
(photos unchanged); photos not named keep theirs; the reply has the resulting `kinds`. Always tag the room and the bathroom of a new lodge.
`download?` (default **true**: web links are downloaded, checked as images, shrunk to 2000 px and stored in
`uploads/lodges/`; `false` keeps them as links). Photos already on the lodge stay as they are.
`uploads?` [{`name`, `content_base64`}] sends our own photo files (no web link), appended after the links
(base64 omitted from the audit log). Keep a body under ~8 MB: send a few files per call, then `add`/`uploads` again.
Dry-run (returns `plan[]` `{url, action: keep|download|link}` and `remove[]`) unless `"confirm": true`.
With confirm → `photos[]` (final, local URLs) and `errors[]` (links that could not be downloaded; 422 if any).
Removed photos stored in `uploads/` are deleted. Only public http(s) hosts are fetched (no private addresses),
≤ 15 MB, ≤ 3 redirects, 25 s each.

#### `iti_destination_photo` (POST)
`destination_id`, `photo` (one link) — or `remove: [<current>]` to clear. Same download and dry-run rules;
the new photo replaces the old cover.

#### `iti_create_lodge` (POST)
`fields`: `name`*, `destination_id`*, `category` (`budget`|`mid`|`luxury`|`ultra_luxury`; null / omitted for a hut or campsite),
`lodge_type` (`lodge`|`tented_camp`|`hotel`|`mobile_camp`|`house`|`hut`|`campsite` — `hut` = mountain hut, "Rifugio";
`campsite` = Kilimanjaro / Meru high camp in tents, "Campo tendato in quota"; 21 Nov 2026) + any field of `iti_update_lodge` except `needs_completion`. A name that already exists
(exact or contained) → 400 with the existing lodge. Dry-run unless `"confirm": true`; then `created` (the lodge).
Photos afterwards with `iti_lodge_photos`.

#### `iti_update_lodge` / `iti_update_destination` (POST)
`lodge_id` / `destination_id`, `fields` `{…}`. Lodge: `website, phone, emergency_phone, email, address,
description_<lang>, latitude, longitude, destination_id, category` (`budget|mid|luxury|ultra_luxury`; null only for a hut /
campsite — send `lodge_type` in the same call when changing both), `lodge_type`
(`lodge|tented_camp|hotel|mobile_camp|house|hut|campsite`), `room_categories` (the whole list: an array or one per line, ≤ 30 of
≤ 100 characters, duplicates dropped; `[]` clears — also accepted by `iti_create_lodge`), `locality` (beach village, a known name such as
`Nungwi`; null = read from the lodge's texts; `iti_lodges` returns `locality` + `locality_set`). Destination: `name_<lang>, description_<lang>, region, latitude, longitude`.
Both: `needs_completion` (0 once an imported stub has its photos and texts).
Returns `changes` `{field: {from, to}}` (only what differs). Dry-run unless `"confirm": true`.
A lodge's name stays on the Lodges page — and so does its **season twin** (`season_twin_id`, "Same camp in the other
season": a migration camp's counterpart in the other area, e.g. Tanzania Bush Camps Ndutu Mobile Camp ↔ Mara River
Camp; set on one camp, both are updated; shown as "⇄ …" in the Lodges list) and its **open months** (`season_months`).
Not editable through the API; see the season
rule under `iti_final_from_calc`. Its area (the "Parco Nazionale del Serengeti" under the name in the documents)
is its `destination_id`: use the park / area, not the airstrip (`… Airstrip` destinations are for flights and transfers).

### ITI master data — activities
Code: `modules/iti/includes/iti_content_service.php` (same as lodges / destinations; Hub page ITI → Activities). The documents
print an activity's `name_<lang>` in the program language only (descriptions are not printed today).

#### `iti_activities` (GET)
`q?` (any name), `destination?` (id, name or code), `active?` (`1` default, `0`, `all`),
`missing?` (`name_<lang>` | `description_<lang>` — empty; a description holding only the website blurb counts as missing) →
`activities[]` `{id, activity_type, destination_id, destination, duration_hours, active, name_en, name_it, name_fr, name_es,
name_de, description_en, description_it, description_fr, description_es, description_de, name_langs[], description_langs[]}`.

#### `iti_activity` (GET)
`activity_id` → `activity` (the same shape, one row).

#### `iti_update_activity` (POST)
`activity_id`, `fields` `{…}`: `name_<lang>`, `description_<lang>` (`""` clears; `name_en` cannot be empty), `activity_type`
(`game_drive|walking_safari|cultural|boat|balloon|hiking|beach|other`), `destination_id` (`null` = generic, valid everywhere),
`duration_hours` (number or `null`). Returns `changes` `{field: {from, to}}` (only what differs). Dry-run unless
`"confirm": true`; then also `activity` (the saved row). Audited like the other `iti_update_*`.

```bash
curl -sA "$UA" -H "$H" "$U?action=iti_activities&missing=name_fr"
curl -sA "$UA" -H "$H" "$U?action=iti_activity&activity_id=4"
curl -sA "$UA" -H "$H" -X POST "$U?action=iti_update_activity" -d '{"activity_id":4,"fields":{"name_fr":"Visite du village de Mto wa Mbu","name_de":"Besuch des Dorfes Mto wa Mbu"}}'   # dry run
```

## Invoices

Same logic as the invoice page (`modules/invoices/invoice_view.php`), shared through
`modules/invoices/includes/invoice_service.php`. Every invoice action takes `invoice_id`
**or** `invoice_number` (e.g. `SE-2026-0012`); the audit row carries the invoice's `request_id`.

**Balance and credit notes (since 15 Nov 2026).** A credit note is its own document, **never a negative payment**.
Per invoice: T = total, P = active payments, C = active credit notes issued on it, U = part of those credit notes
already used (applied to other invoices + refunds paid). `net_due = T − C` (also the revenue), `balance = net_due − P + U`:
> 0 still to collect, = 0 `Fully Paid`, < 0 **credit to client** of −balance (status `Fully Paid`). In every invoice
shape `balance` is never below 0 and `credit_to_client` carries the credit. A credit note can give back at most
`min(C, max(0, P − net_due))` (spread over the invoice's CNs in date order), so its `remaining` (= `cn_available`)
is that minus what was already used: a CN on an unpaid invoice just wipes the unpaid part (`remaining` 0).

### `find_invoices` (GET)
`q` (invoice number / bill-to / customer / folder substring), `request_id`, `status`
(`New`|`Partially Paid`|`Fully Paid`|`Cancelled`), `unpaid=1` (balance > 0, not cancelled — credits to client are not
unpaid), `limit` ≤ 100.
At least one filter. → `invoices[]` `{id, number, issuer, bill_to, currency, issue_date, due_date,
total, paid, balance, credit_to_client, status, request_id, folder, follow_up}`.

### `get_invoice` (GET)
→ `invoice` (+ `credited` C, `credit_used` U, `net_due`, address, terms, notes, T&C, created/updated), `items[]`, `payments[]`
(`{id, date, amount, method, reference, notes, cancelled, cancelled_at, cancellation_reason}`, cancelled
ones included), `credit_notes[]` (those issued on this invoice: `{id, number, date, currency, total, applied,
to_give_back, remaining, status, reason, applied_to[], refunds[]}`, see `list_credit_notes`), `folder` (`{request_id, folder, current_tag,
payment_status, group_folder, dropbox_path}` or null), `pdf_name`, `methods`, `folder_statuses`.
The PDF shows each active credit note under "Payment Made" (`Credit note CN-… (-) amount`, then `Credit used on …
(+) amount` for its used part), then `Balance Due` or `Credit to client`.

### `add_invoice_payment` (POST)
`date` (YYYY-MM-DD, default today), `amount`* (> 0), `method` (`Bank Transfer`|`Credit Card`|`Cash`|`Other`,
default Bank Transfer), `reference`, `notes`. Recalculates the invoice (status New → Partially / Fully Paid)
and the request value (`recalculate_invoice` + `sync_request_value`).
- **409 duplicate** when an active payment has the same amount and the same reference (no reference:
  the same date) — resend with `"allow_duplicate": true` only if it is really a second payment.
- **409** when the amount is more than the balance due — `"allow_overpayment": true` to accept it.
- **409** on a Cancelled invoice.
Returns `payment_id`, the updated `invoice` and `folder` (to decide the next `update_folder_status`).
The folder is **not** renamed automatically.

### `cancel_invoice_payment` (POST)
`payment_id`*, `reason`*. The payment is kept, marked cancelled, and the invoice recalculated.
A payment made by `apply_credit_note` gives the credit back to the credit note (remaining and status updated).
Without `"confirm": true` → returns the payment and `balance_after` only.

### `cancel_invoice` (POST)
`invoice_id`* (or `invoice_number`), `reason`* (≤ 255 chars). Same effect as Cancel on the invoice page
(`inv_cancel_invoice`): status `Cancelled`, `balance_due` and `amount_paid` 0, request value resynced
(`sync_request_value`), timeline event "Invoice <number> — cancelled: <reason>". The reason is not written on
the invoice (its `notes` are printed on the PDF). Refused, nothing changed:
- **400** `reason` missing.
- **409** already `Cancelled`.
- **409** active payments (> 0, `Credit note` applications included) → `payments[]` `{id, date, amount, method, reference}`:
  cancel them first with `cancel_invoice_payment`, or issue a credit note. Stricter than the page on purpose:
  money received must never disappear from `amount_paid` silently.
- **409** credit notes issued on this invoice, not Cancelled, applied to **other** invoices → `credit_notes[]`
  `{id, number, total, applied_to[]}`.

Dry run → `invoice`, `folder`, `reason`, `request_value_before` (now) / `request_value_after` (what
`sync_request_value` would set), `memos_to_close[]`, `warnings[]`:
- linked request not `Cancelled` / `Lost` ("Request #N is still Booked");
- another active invoice on the same request (normal when an invoice is re-issued);
- a credit note on this invoice still holding credit (cancel it too if no credit is owed);
- an open memo waiting for this invoice's payment (ext_key `pay-<number>`, or `auto_close` = payment on it).

With `"confirm": true` → `cancelled: true`, the same fields with `invoice` re-read, and `memo_closed[]`
`{id, title, ext_key, user_id, opened_next}`: those memos are marked done ("Invoice … cancelled — closed
automatically", next steps opened). The folder is not renamed (use `rename_folder` for `_CANCELLED`).

### `restore_invoice` (POST)
`invoice_id`* (or `invoice_number`). Same as Restore on the invoice page (`inv_restore_invoice`): back to `New`,
then recalculated — with active payments the status becomes Partially / Fully Paid. **409** if not Cancelled.
Dry run → `invoice`, `folder`, predicted `final_status`, `active_payments_total`. Confirm → `restored: true`,
`invoice`, `folder`, `final_status`, `warning` (set when payments made it other than New).

### `list_credit_notes` (GET)
Filters, all optional: `invoice_id` (the invoice the credit note was issued on), `request_id`, `agency_id` (the
request's agency), `status` (`Issued`|`Partially applied`|`Applied`|`Cancelled`), `limit` ≤ 200 (default 100).
→ `credit_notes[]` `{id, number, date, currency, total, applied, to_give_back, remaining, status, reason, invoice_id,
invoice_number, request_id, agency_id, bill_to, applied_to[], refunds[]}`. `applied_to[]` lists the active applications:
`{allocation_id, invoice_id, invoice_number, amount, amount_invoice, currency, date, payment_id}`; `refunds[]` the refunds
paid `{allocation_id, amount, date, reference, notes}`. `to_give_back` = what the CN can give back at most (see above),
`remaining` = `to_give_back` − applied − refunded; 0 on a Cancelled credit note.

### `create_credit_note` (POST)
`invoice_id`* (or `invoice_number`), `amount`* (> 0), `reason`*, `date` (YYYY-MM-DD, default today). Same logic as
"+ Credit Note" on the invoice page (`cn_create`), with one credit line: number `CN-YYYY-NNNN`. Never a payment: the
invoice balance goes **down** by the amount (a fully paid invoice shows a credit to client = amount and the CN
`remaining` = amount; on an unpaid invoice it just lowers the balance, `remaining` 0). The request value goes down by
the amount. Event in the request timeline.
- **409** when the credit notes of the invoice (this one included) would exceed its total, or on a Cancelled invoice.
- `warnings[]`: the client will have a credit; a credit note of the same amount already on the invoice. Neither blocks.
Dry-run unless `"confirm": true` → `next_number`, `invoice`, `amount`, `balance_after` (signed: < 0 = credit to client),
`invoice_status_after`, `credit_to_client_after`, `cn_available`, `request_value_change`, `warnings`. Confirmed →
`credit_note`, `invoice`, `folder`. No PDF is saved (`save_credit_note_pdf`) and the folder is not renamed.

### `apply_credit_note` (POST)
`credit_note_id`* or `credit_note_number`*, `invoice_id`* (or `invoice_number`) of the invoice to pay,
`amount` (default: all the remaining credit), `date` (default today), `notes`, `allow_overpaid`.
Same logic as "Apply Credit" on the credit note page (`cn_apply_to_invoice`), in the same currency only:
a payment on the invoice (method `Credit note`, reference = CN number) for the exact amount, CN status
`Issued` → `Partially applied` → `Applied`, invoice balance, status and request value recalculated, memos with
`auto_close_on_payment` closed as with any payment, event in the request timeline.
Refused with **409**:
- amount above the remaining credit, or the credit note already fully applied;
- amount above the invoice balance, unless `"allow_overpaid": true`;
- credit note and invoice in different currencies (the credit note page takes an FX rate for these);
- Cancelled credit note or Cancelled invoice;
- the credit note already applied to that invoice (an active application: cancel it on the credit note page first);
- the credit note's own source invoice (its credit is already deducted there).
The application raises U on the source invoice (its credit to client goes down) and is a payment on the target.
Request value (`sync_request_value`):
credit applied to an invoice of the same request is no longer subtracted, so the value goes back up by that amount;
credit not applied, or applied to another request, stays subtracted.
Dry-run unless `"confirm": true` → `amount_cn`, `amount_invoice`, `fx_rate`, `cn_remaining_after`, `cn_status_after`,
`balance_after`, `invoice_status_after`, `request_value_change`, `credit_note`, `invoice`, `warnings`. Confirmed → the same
fields (from the saved data) + `allocation_id`, `payment_id`, `amount`, `memos_closed`, `folder`. The folder is **not** renamed automatically.
Needs `migrations/076_credit_note_applied.sql` (new payment method).

### `refund_credit_note` (POST)
`credit_note_id`* or `credit_note_number`*, `amount` (default: all the remaining credit), `date` (default today),
`reference`, `notes`. Same as "Record Refund" on the credit note page (`cn_record_refund`): the credit was **actually
paid back** to the client. Recorded as an allocation of kind `refund` (no target invoice): CN `remaining` down, U of
the source invoice up (its credit to client down). **409** Cancelled CN, no credit left, amount above the remaining.
Dry-run unless `"confirm": true` → `amount`, `cn_remaining_after`, `cn_status_after`, `credit_note`. Confirmed →
the same + `allocation_id`. Cancel it on the credit note page (Cancel on the usage line).

### `update_credit_note` (POST)
`credit_note_id`* or `credit_note_number`*, and `notes` (new text, `""` = none) **or** `remove_through` (cuts the
notes from the start up to and including that text, and the blank lines after it; **409** when not found). Same as
"Edit notes" on the credit note page (`cn_update_notes`); the notes are printed on the CN PDF. Dry-run unless
`"confirm": true` → `notes_before`, `notes_after`, `changed`. Then `save_credit_note_pdf` with `"overwrite": true`.

### `save_credit_note_pdf` (POST)
Like `save_invoice_pdf`: renders `Credit Note <number>.pdf` (Dompdf, same layout as `cn_pdf.php`) into the booking
folder of the source invoice's request, or `folder_path`. **409** when the file exists unless `"overwrite": true`
(Dropbox keeps the old version). → `path`, `size`, `rev`, `overwritten`, `credit_note`.

### `cn_migrate_legacy` (GET dry run / POST confirm) — one-off, 15 Nov 2026
Credit notes created before then were recorded as a negative payment (method `Other`, reference `CN-YYYY-NNNN`, not
an application) on their invoice. Dry run → `rows[]` per invoice `{invoice, credit_notes[] {payment_id, cn, amount,
cn_status}, total, paid_before / paid_after, credited, credit_used, balance_before / balance_after, status_before /
status_after, credit_to_client_after, cn_available_after}` (also invoices with active credit notes whose stored balance
changes with the new formula), `warnings[]` (CN not found, Cancelled CN with an active payment, CN applied to its own
invoice). Confirm → those payments cancelled ("Migrated: credit notes no longer recorded as negative payments"),
invoices recalculated + `sync_request_value`, `migrated` = payments cancelled. A second run finds nothing.

```bash
curl -sH "$H" "$U?action=list_credit_notes&invoice_id=331"
curl -sH "$H" -X POST "$U?action=apply_credit_note" -d '{"credit_note_number":"CN-2026-0003","invoice_id":331}'
curl -sH "$H" -X POST "$U?action=refund_credit_note" -d '{"credit_note_number":"CN-2026-0005","date":"2026-10-20","reference":"Refunded by Roberto (personal account)"}'   # dry run
curl -sH "$H" "$U?action=cn_migrate_legacy"                                                # dry run
```

### `update_folder_status` (POST)
`request_id`* — or `invoice_id` / `invoice_number` (its request) —, `status`* =
`PROGRESS`|`PROVISIONAL`|`DEPOSIT`|`BALANCE`|`BALANCE-CASH`|`FULLY PAID` (`PAID` accepted).
**No invoice is needed** for any status: `PROVISIONAL` (lodges on option, agency not confirmed yet) and `PROGRESS`
come before invoicing; for the payment tags the status is Roberto's call. `request_id` + an invoice of another
request → 409. Logic: `req_update_folder_status()` in `modules/invoices/includes/invoice_service.php`
(the invoice page's **Update Folder** goes through it too).
**Provisional proposed** (6 Dec 2026, `sales_prov_hints()` in `includes/sales_service.php`; also on `rename_folder` to a payment
tag): a folder still `_PROGRESS` that was `_PROVISIONAL` before with nothing paid, or that has no invoice at all, gets a
`warnings[]` line ("set _PROVISIONAL instead of a payment tag") and `provisional_proposed` (true = born provisional). A hint
only, never refused: a provisional booking is not counted as sold. BackOffice → Change to preselects Provisional on the
same bookings (born provisional) and asks before a payment tag.
Renames the booking's Dropbox folder tag (`_CK` stays last), sets `requests.payment_status`
(DEPOSIT → Deposit, BALANCE → Balance, BALANCE-CASH → Balance-Cash, PAID → Paid; PROGRESS / PROVISIONAL → null),
and re-tags the GRP parent folder. Without `"confirm": true` → `request_id`, `current`, `new_name`, `new_tag`,
`group_folder` only. Same tag already → `unchanged`. Confirmed → `old_name`, `new_name`, `new_tag`, `dropbox_url`,
`group_msg`, `folder`. `warnings[]` (never blocking) on DEPOSIT / BALANCE / BALANCE-CASH / PAID when the request's
active invoices do not match: no active invoice, PAID with a balance still due, BALANCE with no payment recorded.
Out of `_PROGRESS` on a private folder: the booking gate (§ Booking gate) → 409 with `booking_gate` while the check has not passed,
also on the dry run.

### `save_invoice_pdf` (POST)
Renders the PDF server-side (Dompdf) with the same layout as the invoice page's Print / Save as PDF, the
emailed invoice and the ZIP export — one template, `modules/invoices/includes/invoice_html.php` — and uploads it as
`Invoice <number>.pdf` (the name *Invoice Check — Dropbox* looks for) into the booking folder
(GRP client: the client sub-folder). `overwrite` (default false: 409 if the file exists; Dropbox keeps
the old version when overwritten), `folder_path` (optional full Dropbox path, overrides the folder).
Returns `path`, `size`, `rev`, `overwritten`.

### `send_invoice_email` (POST)
Same as **Send by email** on the invoice page (shared `inv_mail_defaults` / `inv_send_email` in
`modules/invoices/includes/invoice_service.php`): the invoice PDF (same Dompdf render as `save_invoice_pdf`)
attached as `Invoice_<number>.pdf`, sent with BlueHost `mail()` From `noreply@savannahexplorers.com`,
Reply-To `accountant@savannahexplorers.com` (not from info@ — no copy in a Sent folder).
`invoice_id`* or `invoice_number`*. Optional, each falls back to the page's default:
- `to` (string `"a@x, b@y"` or list) — default the linked request's email; 400 when there is none.
- `cc` — default `accountant@` + the **sales of the request** (agent → users.email), unless already in To.
  `"cc": ""` / `[]` = no Cc. `"cc_sales": false` keeps the default Cc without the sales.
- `subject` — default `<Bill to> trip with Savannah Explorers`; `body` — default Esther's receipt text
  ("…your money was successfully received…"): pass a different body for an invoice not yet paid.

Invalid addresses are dropped; a Cc already in To is not repeated. Dry-run unless `"confirm": true` →
`email {to, cc, subject, body, attachment, from, reply_to}`, `invoice`, `sales {name, email}|null`,
`warnings[]` (invoice Cancelled; sales not in To / Cc). After sending, the request timeline gets a `mail_sent`
event "Invoice <number> sent by email" (`timeline_event_id`) — also when Esther sends from the page.

### `import_zoho_invoice` (POST)
Brings an old Zoho invoice into Hub with its **original number** (Claude reads the Zoho PDF and sends the
fields): `invoice_number`* (e.g. `INV-002417`), `bill_to_name`*, `issue_date`*, `items[]`*
`{description, quantity, unit_price, line_total?}`, `issuer` (Savannah Explorers Ltd), `currency` (USD|EUR),
`request_id`, `bill_to_address`, `due_date`, `terms`, `notes`, `terms_conditions`, `total` (checked against the
items: 422 if different), `payment_amount`, `payment_date`, `payment_method`, `payment_reference`.
409 if the number already exists. Without `"confirm": true` → `would_create` summary only.
(The web importer `modules/invoices/api_import.php` uses the same code.)

### `create_invoice` (POST)
Same as **New Invoice** (`invoice_add.php`, shared `inv_prepare` / `inv_create`): number `SE-YYYY-NNNN`
(Savannah Explorers Ltd) or `SH-YYYY-NNNN` (Savannah Holidays Ltd — paid on AfrAsia), status New.
Fields (top level or in `fields`): `items[]`* `{description, quantity (default 1), unit_price}` (negative
price = discount line; the first line is the trip line "<Customer> N pax trip in …"), `issuer` (`SE`|`SH` or the
full name, default SE), `currency` (USD|EUR, default USD), `request_id`, `bill_to_name`* — or `agency_id`
(name, address and the agency T&C, 45 days) / `customer_id` (name, address) —, `bill_to_address`,
`issue_date` (default today), `due_date`, `terms` (default Due on Receipt), `notes`, `terms_conditions`
(default 60-day T&C), `follow_up`, `follow_up_note`, `total?` (checked against the items: 422 if different).
- With `request_id` the lines are checked against the booking's **Calc Excel** like the page: `failed`
  keys `pax` (TOT PAX = trip line qty and "N pax"), `total` (Tot price, USD only), `excel` (Calc not read).
  A failed check blocks the create (409) unless its key is in `ignore_checks` (`["pax"]`, or `true` = all);
  `calc_sheet` picks the sheet when several fit. Ignored checks are logged on the invoice, as on the page.
- **409 duplicate** when the request already has an invoice (not cancelled) with the same total and currency —
  `"allow_duplicate": true` for a real second invoice.
Dry-run unless `"confirm": true` → `would_create` + `calc_check`. Then → `invoice`, `items`, `calc_check`, `folder`.
The PDF is not saved: follow with `save_invoice_pdf`.

### `update_invoice` (POST)
Same as **Edit Invoice**. `invoice_id` / `invoice_number`, then only the fields to change (same names as
`create_invoice`, top level or in `fields`; `request_id: 0` unlinks) and/or `items` (replaces **all** the lines).
Refused (409): a Cancelled invoice; another `issuer` (it is in the number — cancel and create a new one);
another `currency` once payments exist; a new total below the amount paid unless `"allow_overpaid": true`
(then `create_credit_note` for the refund). Payments and status are recalculated, and the request value.
Dry-run unless `"confirm": true` → `changes {field: {from, to}}` (items / total included), `balance_after`.
The Dropbox PDF is not updated — `save_invoice_pdf` with `"overwrite": true` afterwards.

```bash
curl -sH "$H" "$U?action=find_invoices&q=Fiorini"
curl -sH "$H" "$U?action=get_invoice&invoice_number=SE-2026-0012"
curl -sH "$H" -X POST "$U?action=add_invoice_payment" -d '{"invoice_id":412,"date":"2026-10-01","amount":1950,"reference":"FT2627401","notes":"Deposit"}'
curl -sH "$H" -X POST "$U?action=update_folder_status" -d '{"request_id":3529,"status":"PROVISIONAL"}'            # preview — no invoice needed
curl -sH "$H" -X POST "$U?action=update_folder_status" -d '{"request_id":3529,"status":"DEPOSIT","confirm":true}'
curl -sH "$H" -X POST "$U?action=update_folder_status" -d '{"invoice_id":412,"status":"DEPOSIT"}'                 # by invoice (its request) — still accepted
curl -sH "$H" -X POST "$U?action=save_invoice_pdf" -d '{"invoice_id":412,"overwrite":true}'
curl -sH "$H" -X POST "$U?action=send_invoice_email" -d '{"invoice_number":"SE-2026-0012"}'                   # preview: to / cc (with sales) / subject / body
curl -sH "$H" -X POST "$U?action=send_invoice_email" -d '{"invoice_number":"SE-2026-0012","to":"booking@agency.it","confirm":true}'
curl -sH "$H" -X POST "$U?action=create_invoice" -d '{"request_id":873,"agency_id":12,"issuer":"SE","items":[{"description":"Rossi 4 pax trip in Tanzania from 10 Feb until 16 Feb 2027","quantity":4,"unit_price":2450}]}'   # dry run
curl -sH "$H" -X POST "$U?action=update_invoice" -d '{"invoice_number":"SE-2026-0012","due_date":"2026-12-01","confirm":true}'
curl -sH "$H" -X POST "$U?action=cancel_invoice_payment" -d '{"invoice_id":412,"payment_id":901,"reason":"Recorded twice","confirm":true}'
curl -sH "$H" -X POST "$U?action=cancel_invoice" -d '{"invoice_number":"SE-2026-0595","reason":"Group cancelled by the agency, nothing paid"}'   # dry run
curl -sH "$H" -X POST "$U?action=cancel_invoice" -d '{"invoice_number":"SE-2026-0595","reason":"Group cancelled by the agency, nothing paid","confirm":true}'
curl -sH "$H" -X POST "$U?action=restore_invoice" -d '{"invoice_number":"SE-2026-0595"}'                      # dry run: predicted final_status
```

## Memo Board (follow-ups)

Claude writes to **one** user's Memo Board: `AGENT_MEMO_USER` (Hub username) in the server-only
`includes/config.php`; if not defined, the active user sharing the API user's agent (Roberto).
Memos stay private to that user unless shared in the Hub. Logic: `modules/memo/memo_lib.php`
(columns added on first use, or run `migrations/064_memo_followups.sql`).

| Status | Meaning |
|---|---|
| `open` / `doing` | to do / in progress |
| `waiting` | waiting for someone (`waiting_on`); `due_date` = follow-up date; shown first on the board |
| `pending` | a next step — hidden until its parent is done, then opened with due = today + `days_after` |
| `done` / `archived` | closed |

**Morning digest (not an API action).** `modules/memo/cron_digest.php?token=MEMO_CRON_TOKEN`, called by
cron-job.org Mon–Sat 06:00 EAT (Africa/Nairobi), emails the `AGENT_MEMO_USER` board to `MEMO_DIGEST_TO` (both in
`includes/config.php`) with subject `[Memo Hub] YYYY-MM-DD – N da sollecitare, M scaduti`: overdue,
follow-ups due today, next 7 days, in progress, routines, and a last line
`DIGEST-COUNTS: sollecitare=…; scaduti=…; attesa7=…; incorso=…; leads=…; sh_aperte=…`. Open memos
without a due date are left out. Once a day (`memo_digest_log`); `&force=1` resends, `&dry=1` shows
the HTML without sending. The scheduled Cowork recap reads this email from Gmail instead of
calling the API. Rows come from `memo_rows()` and `memo_routines_status()`, the same code as
`memo_list` / `routine_status`.

### `memo_list` (GET)
`status` (comma list, default `open,doing,waiting`), `q`, `request_id`, `invoice_id`, `ext_key`,
`follow_up_due=1` (due date today or earlier). → `memos[]` `{id, title, status, waiting_on, due_date,
reminder_at, priority, body (text), request_id, folder, invoice_id, invoice_number, invoice_balance,
afrasia, auto_close_on_payment, next_steps[], source, ext_key}`.

### `memo_save` (POST)
Creates, or updates when `id` / `ext_key` matches (use `ext_key` such as `cn-asilia-glady` so repeated runs
update instead of duplicating). Fields: `title`*, `body` (plain text), `status` (`open`|`doing`|`waiting`),
`waiting_on`, `due_date`, `reminder_at` (`YYYY-MM-DD HH:MM` EAT, email), `priority`, `request_id`,
`invoice_id` or `invoice_number` (request taken from the invoice), `auto_close_on_payment` (closed when a
payment is recorded on that invoice — by the Hub page or `add_invoice_payment`), `next_steps[]`
`{title, days_after?, body?}` (replaces the pending ones), `ext_key`. A `waiting` memo with a `due_date` and no
reminder gets an email reminder at 08:00 that day. Created memos are marked 🤖 Claude.
The reply has a top-level `request_id` when the memo is linked to a request (memos also appear in
`request_resume`).

**What not to put on the board.** A memo (or a `next_steps` entry) is something **Roberto** has to do or
follow up. Never create memos for Claude's own work steps — API calls and Hub bookkeeping such as
"register the payment (`add_invoice_payment`)", "update the invoice PDF (`save_invoice_pdf`)",
"save in Inv4Agents", "update the Calc / folder": do them in the session, or say in the reply what is
still to do. A payment memo with `auto_close_on_payment` needs no next steps for recording that payment.

### `memo_set_status` (POST)
`id` or `ext_key`, `status` (`open`|`doing`|`waiting`|`done`|`archived`), `note` (appended when done).
`done` opens the next steps → `opened_next[]`.

### `memo_delete` (POST)
Deletes memos from the owner's board, like the bin on the Memo Board (same code, `memo_delete()` in
`memo_lib.php`): soft — `deleted_at` is set, the row stays in the DB (no restore through the API).
`id` or `ext_key`, or `ids` (array, max 50). **Dry-run unless `"confirm": true`** → `{dry_run, to_delete, memos[]}`;
with `confirm` → `{deleted: [ids], memos[]}`. One unknown id (or a memo on another user's board) → 404, nothing
deleted. Pending next steps of a deleted memo are left as they are (as on the board); they never open.
To close a finished task use `memo_set_status` `done` — delete only memos that are wrong, duplicated or no longer wanted.

```bash
curl -sA "$UA" -H "$H" -X POST "$U?action=memo_delete" -d '{"ids":[812,813]}'                  # dry run
curl -sA "$UA" -H "$H" -X POST "$U?action=memo_delete" -d '{"ids":[812,813],"confirm":true}'
```

`add_invoice_payment` returns `memos_closed[]` (memos closed automatically by that payment).

### Routines — `routine_status` (GET) / `routine_done` (POST)
Recurring checks on top of the Memo Board (definitions: `MEMO_ROUTINES` in `memo_lib.php`):

| key | every | count |
|---|---|---|
| `leads` — assign Incoming Leads | 3 h | rows in `lead_staging` |
| `mail` — Gmail + Bluehost, new requests → create & assign | 3 h | — |
| `payments` — payments to request (Payments page) | 3 days | — |
| `afrasia` — check the AfrAsia account | 3 days | SH invoices with open balance |

`routine_status` → `routines[]` `{key, title, every_hours, last_done, hours_since, due, count, attention}`.
`routine_done` `{key, note?}` records the check (shown as "(Claude)" on the board). Typical round:
read `routine_status`, do the due ones (e.g. Gmail via the connector and Bluehost via `mail_list unseen=1`
→ `find_requests` / `create_request`),
then `routine_done` with a short note ("3 new mails, 1 request created").

```bash
curl -sH "$H" -X POST "$U?action=memo_save" -d '{"ext_key":"cn-asilia","title":"Credit note Asilia","status":"waiting","waiting_on":"Glady (Asilia)","due_date":"2026-10-06","body":"Mail sent 2 Oct asking for the CN"}'
curl -sH "$H" -X POST "$U?action=memo_save" -d '{"title":"Balance Etnia – Rossi","status":"waiting","waiting_on":"Etnia","invoice_number":"SH-2026-0041","auto_close_on_payment":true,"due_date":"2026-10-05","next_steps":[{"title":"Pay Lake Natron Camp","days_after":2}]}'
curl -sH "$H" "$U?action=memo_list&follow_up_due=1"
```

## Mailboxes info@ and Gmail (IMAP)

Lets Claude read and answer `info@savannahexplorers.com` without logging in to the BlueHost
webmail, and draft / send from Gmail (`savannah.explorers@gmail.com`). Logic: root
`includes/mailbox_service.php` (PHP imap extension, on BlueHost).

**Which mailbox** — every `mail_*` action takes `mailbox` = `info` (default) | `gmail`; `mail_draft` /
`mail_send` take it as `from` (same values). Roberto's rule: a **reply** goes from the mailbox the mail
arrived on; **new mails and staff mails** go from Gmail.
- `info` — BlueHost, IMAP on `localhost`; `mail_send` uses the server mail() and keeps a copy in `INBOX.Sent`.
- `gmail` — IMAP `imap.gmail.com:993`, `mail_send` via SMTP `smtp.gmail.com:587` (STARTTLS); Gmail files the
  Sent copy itself. Drafts go to the Gmail Drafts folder, found by its `\Drafts` flag (the name is in the
  account language, e.g. `[Gmail]/Bozze`); `GMAIL_DRAFTS` overrides it.

**Setup (server, once)** — in the server-only root `includes/config.php`:
```php
define('MAILBOX_USER', 'info@savannahexplorers.com');
define('MAILBOX_PASS', '<mailbox password>');
// optional: define('MAILBOX_IMAP', '{localhost:993/imap/ssl/novalidate-cert}');
// optional: define('MAILBOX_NAME', 'Savannah Explorers');   // From name
// optional: define('MAILBOX_SENT', 'INBOX.Sent'); define('MAILBOX_DRAFTS', 'INBOX.Drafts');

// Gmail: Google account → Security → 2-Step Verification on → App passwords → "Hub"
define('GMAIL_USER', 'savannah.explorers@gmail.com');
define('GMAIL_APP_PASSWORD', '<16-character app password>');
// optional: define('GMAIL_NAME', 'Savannah Explorers'); define('GMAIL_DRAFTS', '[Gmail]/Bozze');
```
Without them the `mail_*` actions for that mailbox answer 503. If the mailbox password is changed in cPanel,
update `MAILBOX_PASS` too (calls then fail with "IMAP login failed"); a revoked Gmail app password fails the same way.
Passwords are never written to the audit log (only the request body is logged, and it never carries them).

Messages are addressed by `folder` (default `INBOX`; BlueHost names: `INBOX.Sent`, `INBOX.Archive`, …;
Gmail: `INBOX`, `[Gmail]/All Mail`, labels) + `uid`. Reading never marks a message as seen unless
`mark_seen: true`. There is no delete. The audit log keeps who/subject for `mail_get` / `mail_attachment`,
not bodies or files.

### `mail_folders` (GET)
→ `folders[]` `{name, messages, unseen}`.

### `mail_list` (GET)
`folder`, `unseen=1`, `flagged=1`, `from`, `to`, `subject`, `q` (full text), `since` / `before`
(YYYY-MM-DD), `limit` ≤ 100 (default 30), `offset`. Newest first.
→ `total`, `messages[]` `{uid, date, from, to, subject, seen, flagged, answered, size, has_attachments}`.

### `mail_get` (GET)
`uid`*, `folder`, `mark_seen=1`. → `message` `{uid, date, from[], reply_to[], to[], cc[], subject,
message_id, in_reply_to, references, seen, flagged, answered, body (plain text; HTML converted),
body_truncated, has_html, attachments[] {part, name, mime, size, inline}}` (small inline images such as
signature logos are left out).
With `request_id` the message is logged in that request's timeline as `mail_received` (sender, date,
first 1500 characters; `refs.mail_message_id`) → `timeline_event_id`. Once per Message-ID: reading it again
returns the same event. Use it in the mail round for client / agency emails about a request.

### `mail_attachment` (GET)
`uid`*, `part`* (from `mail_get`), `folder`. → `attachment {name, mime, size, content_base64}` (≤ 10 MB).
With `request_id` (booking folder) or `folder_path` (full Dropbox path) the file is **saved to Dropbox**
instead → `saved_to`; `save_as` renames it; an existing file is kept unless `overwrite: true`.

### `mail_flag` (POST)
`uid` or `uids[]`, `folder`, `seen` and/or `flagged` (true/false).

### `mail_move` (POST)
`uid` or `uids[]`, `folder`, `to_folder`* (must exist). Dry-run unless `"confirm": true`.

### `mail_draft` (POST) / `mail_send` (POST)
`from` = `info` (default) | `gmail`. `to`, `cc`, `bcc` (string or list), `subject`, `body` (plain text) or
`body_html` (a plain-text part is added from it), `attachments[]` `{name, content_base64}` (≤ 10 MB each).
The signature is part of the body (Cowork adds OfficeGmail.html); nothing is appended.
Replies, threaded with In-Reply-To / References:
- `reply_to_uid` (+ `reply_folder`) — a message of the same mailbox: `to` defaults to the sender (Reply-To),
  `subject` to "Re: …".
- `in_reply_to` (Message-ID, `<…@…>`) + `references` (its References header, string or list) + `subject`
  — a message read with another tool (the Gmail connector). Gmail threads the draft under the original when
  the subject matches ("Re: <original subject>").
- Both given: `in_reply_to` / `references` win over the original's headers. Only `<…@…>` tokens are kept in
  References (original References + its Message-ID); an empty header on the original stays empty.
- Both headers are sent unencoded and folded, one ID per line; `References` always ends with `in_reply_to` and is
  capped to the first ID + the last 20.

- `mail_draft` saves it in **Drafts** — nothing is sent; Roberto sends it from webmail / Gmail / phone.
- `mail_send` is a dry-run (→ `email` preview) unless `"confirm": true`; then it sends, keeps a copy in
  **Sent** (Gmail: automatically) and marks the original as answered (`reply_to_uid`).
- → `email {from, mailbox, to, cc, bcc, subject, in_reply_to, references, body, attachments}`.
- Optional `request_id`: a confirmed `mail_send` is logged in that request's timeline (`mail_sent`,
  `refs.mail_box` `bluehost` | `gmail`, → `timeline_event_id`). Drafts are not logged.

```bash
curl -sH "$H" "$U?action=mail_list&unseen=1&limit=20"
curl -sH "$H" "$U?action=mail_get&uid=48213"
curl -sH "$H" "$U?action=mail_attachment&uid=48213&part=2&request_id=2958"        # → booking folder
curl -sH "$H" -X POST "$U?action=mail_draft" -d '{"reply_to_uid":48213,"body":"Dear Anna,\nthank you …"}'
curl -sH "$H" -X POST "$U?action=mail_flag"  -d '{"uids":[48213,48214],"seen":true}'
curl -sH "$H" "$U?action=mail_folders&mailbox=gmail"
# Gmail draft in an existing thread (Message-ID / References from the Gmail connector)
curl -sH "$H" -X POST "$U?action=mail_draft" -d '{"from":"gmail","to":"agent@agency.it","subject":"Re: Rossi 12 Oct","in_reply_to":"<CAF12ab@mail.gmail.com>","references":"<CAE99@mail.gmail.com> <CAF12ab@mail.gmail.com>","body_html":"<p>Dear Anna, …</p>"}'
curl -sH "$H" -X POST "$U?action=mail_send"  -d '{"from":"gmail","to":"staff@savannahexplorers.com","subject":"Lunch boxes 14 Oct","body":"…"}'   # dry-run
```

## Staff mailboxes (read-only; replies from glady@ / operations@)

Search and read **any mailbox @savannahexplorers.com** — booking (glady@, operations@), sellers, shared boxes — for
Cowork, without passwords: the files are read straight from the server Maildir (`~/mail/savannahexplorers.com/<user>/`).
Logic: root `includes/staff_mail_service.php` (MIME parsing shared with `booking_mail_service.php`). Roberto's rule
(11 Nov 2026, `docs/STAFF_NOTICE_MAIL.md`): read by the administrator, or by the agent on his request, for work
reasons, with the reason recorded.

- **Read-only**: Maildir files are opened for reading only, never renamed or moved — flags do not change, unread
  mails stay unread for their owner. No move, delete or flag. Sending: only `staff_mail_reply`, from glady@ / operations@
  (below); a mail in any other staff mailbox is answered from info@ / Gmail with `mail_send`.
- **Mailboxes** = every directory with `cur/` under the domain: a new employee appears by themselves. **Folders** =
  `INBOX` + sub-folders (`Sent`, `Archive`, personal ones); trash, junk / spam and drafts are never read.
- **Passports**: numbers are masked as `[removed]` in subjects and texts ("passport no. …" and machine-readable MRZ
  lines). Attachments whose name says passport / passaporto / pasaporte / passeport / reisepass are listed as
  `withheld: true` (name hidden) and never returned or saved. A passport scan with a generic name (`IMG_1234.jpg`)
  is not recognised: don't save attachments of passport mails — passports go through the Hub Passports flow.
- **Log**: `staff_mail_get` / `staff_mail_attachment` / `staff_mail_save_eml` need `reason` (≥ 10 characters) → `mail_access_log` (the
  Booking mail access record: who, mailbox, Message-ID hash, request, reason; actions `api_get`, `api_attachment`, `api_save_eml`)
  and `agent_audit_log` (without body or file). A search with `q` (reads bodies) is recorded as `api_search` with the query.
- Off when `define('STAFF_MAIL_API', false);` is in the server-only `includes/config.php` (→ 503).
- A message is addressed by `mailbox` (`glady` or `glady@savannahexplorers.com`) + `folder` + `key` (the Maildir
  base name, stable when the owner reads or flags the mail), all from `staff_mail_search`.

### `staff_mail_mailboxes` (GET)
→ `mailboxes[]` `{mailbox, folders[]}`.

### `staff_mail_search` (GET)
`mailbox` (one, a list `glady,nuru`, or `all` / empty = every mailbox), `folder` (empty = all), `since` / `before`
(YYYY-MM-DD, `before` excluded; default the last 30 days), `from`, `to` (To + Cc), `subject`, `q` (text: subject,
addresses and body), `message_id` (the whole thread: Message-ID, In-Reply-To or References), `limit` ≤ 100 (default 30),
`cursor`, optional `reason` (written with a `q` search). Every word of a filter must appear (case-insensitive). Newest first.
→ `messages[]` `{mailbox, folder, key, date, from, to, subject, direction (client | savannah | internal | auto),
message_id, size, has_attachments}`, `scanned {files, headers, bodies}`, `truncated`, `next_cursor`.

How it stays fast: 1) the period is applied on the Maildir file names (they start with the delivery time — no file
opened); 2) only the header block is read for `from` / `to` / `subject` / `message_id`; 3) the body (first 512 KB, text
parts only) is read for `q` only when the headers did not already match. Per call at most 4000 headers, 400 bodies and
20 seconds: then `truncated: true` and `next_cursor` — call again with `cursor` to continue the same search.
Narrow by mailbox and period for text searches over months. Nothing is indexed or stored.

### `staff_mail_get` (GET)
`mailbox`*, `folder`*, `key`*, `reason`*, optional `request_id` (written in the logs). → `message` `{mailbox, folder, key,
date, from, reply_to, to, cc, subject, direction, message_id, in_reply_to, references, body (plain text; HTML converted;
passport numbers masked), body_truncated, has_html, attachments[] {part, name, mime, size, withheld}}`.

### `staff_mail_attachment` (GET)
`mailbox`*, `folder`*, `key`*, `part`* (from `staff_mail_get`), `reason`*. → `attachment {mailbox, folder, key, part, name,
mime, size, content_base64}` (≤ 10 MB, else 413). With `request_id` (booking folder) or `folder_path` the file is **saved
to Dropbox** instead → `saved_to` (`save_as`, `overwrite` as `mail_attachment`). A passport file → 403.

### `staff_mail_save_eml` (POST)
The whole message saved as `.eml` into a booking folder's **`mails/`** (proof of a supplier's extension for
`followup_update` `expiry_override_proof`; `mails/`, not `bookings/` — booking-check reads `bookings/`). **Dry run unless
`"confirm": true`.** `mailbox`*, `folder`*, `key`* (`uid` accepted as an alias), `reason`* (as `staff_mail_get`), and the
booking: `request_id` or `folder_path` (full Dropbox path of the booking folder); optional `save_as` (".eml" added; default
`YYYY-MM-DD_<subject>.eml` with the mail's date — suggested for proofs: `YYYY-MM-DD_<Supplier>_<Ref> extension to DD-MM.eml`),
`overwrite` (default false → 409 if the file is there). The mailbox stays read-only (the Maildir file is only read).
Attachments named passport / passaporto / pasaporte / passeport / reisepass are **replaced** by a short text part, and
passport numbers are masked in the text parts and the subject (`modules/operations/includes/eml_sanitize.php`); other
attachments and the headers are kept as they are. → `path` (full Dropbox path), `proof` (`mails/<name>`, to pass to
`followup_update`), `size`, `removed_attachments[]`, `masked` (parts masked), `exists`, `saved_to` (confirmed), `mail {mailbox,
folder, key, subject, from, date}`. Logged in `mail_access_log` (`api_save_eml`, with the reason and the path) and `agent_audit_log`.

### `staff_mail_reply` (POST)
Reply in the thread **from the booking mailbox holding the mail** — `glady` or `operations` only (the mailboxes whose
password, `BOOKING_MAIL_GLADY_PASS` / `BOOKING_MAIL_OPERATIONS_PASS`, is in the server-only `includes/config.php`); any
other mailbox → 403. Same logic as the reply on the Booking mail page (`sm_reply()` in `staff_mail_service.php`, recipients
from `bm_reply_recipients()`), so it also needs `BOOKING_MAIL_LIVE` (else 409 "Not active yet"). **Dry run unless
`"confirm": true`.** `mailbox`*, `folder`*, `key`* (from `staff_mail_search`; `uid` accepted), `reason`* (≥ 10 characters),
`body` (plain text) and/or `body_html` (complete, with its own signature; then `body` is the text part). The line
"Booking Team / Savannah Explorers" is added only when `body_html` is absent and `body` has no "Booking Team"; with
`body_html` nothing is added to either part (the caller's signature is final, 13 Nov 2026). Optional `cc`, `attachments [{name, content_base64}]` (≤ 10 MB each),
`request_id` (a confirmed reply is logged in its timeline, `mail_sent`).
- Fixed by the original, not by the call: **To** = the sender (Reply-To) of a received mail, or the outside recipients of
  a mail we sent; **Subject** "Re: …"; `In-Reply-To` / `References` from the original. No outside recipient or no
  Message-ID → 409. From = the mailbox ("Savannah Explorers Booking Team"), sent with the server mail(), copy in that
  mailbox's **Sent** over IMAP (a failed copy → `warning`, the mail is still sent). The original Maildir file is not touched.
- → `email {from, mailbox, to, cc, bcc, subject, in_reply_to, references, body, attachments}`; confirmed: `sent_folder`,
  `warning`, `timeline_event_id`. Logged in `mail_access_log` (`api_reply`, with the reason) and `agent_audit_log` (body omitted).

```bash
curl -sH "$H" "$U?action=staff_mail_mailboxes"
curl -sH "$H" "$U?action=staff_mail_search&mailbox=glady,operations&q=Rossi%20Ndutu&since=2026-10-01"
curl -sH "$H" "$U?action=staff_mail_search&mailbox=nuru&from=client@gmail.com"
curl -sH "$H" "$U?action=staff_mail_search&mailbox=all&message_id=CAF12ab@mail.gmail.com"      # the whole thread
curl -sH "$H" "$U?action=staff_mail_get&mailbox=glady&folder=INBOX&key=1731312000.M12P34.box2233,S=5120&reason=Rossi%20booking%20check"
curl -sH "$H" "$U?action=staff_mail_attachment&mailbox=glady&folder=INBOX&key=1731312000.M12P34.box2233,S=5120&part=2&reason=Lodge%20voucher&request_id=2958"
curl -sH "$H" -X POST "$U?action=staff_mail_reply" -d '{"mailbox":"glady","folder":"INBOX","key":"1731312000.M12P34.box2233,S=5120","reason":"Rossi: confirm the Ndutu dates","body":"Dear Anna,\nplease confirm …","request_id":2958}'   # dry-run
```

## Back office (read-only)

The data of the Hub back-office pages, for the Cowork "back-office" skill (`docs/skills/back-office.md`).
Same queries as the pages (shared services: `modules/leads/includes/payments_service.php`,
`modules/leads/includes/ck_lib.php`, `modules/operations/includes/ops_service.php`). All GET and read-only
except `ck_request_check`. "Booked" = request status Booked / Paid / Balance / Deposit, not cancelled.
Dates come from the folder name (`_START…` / `_END…`). The `ops_*` and `flight_tickets` actions read each
booking's Calc from Dropbox; it is cached (`ops_calc_cache`) and downloaded again only when the file changes,
so the first call over a period can take a minute. `calc=0` skips the Calc (no cross-check). Max 62 days per call.
Group bookings (GRP, Calc with a RECAP sheet in the group folder): each member is read from its own client
sheet, matched by name ("1PAX Cacioli" ~ AnnamariaCaciolli); with one client sheet that one; with no match the
RECAP sheet (whole group) and a warning in the Calc `warnings`.
Passport numbers are never read or returned.

### `payments_due` (GET)
The Payments page list (bookings at `_DEPOSIT` / `_BALANCE` / `_BALANCE-CASH`) with invoices, payments and due dates.
`days` (default 14: next due date within N days, overdue included), `overdue=1` (only overdue),
`stage` (`Deposit` | `Balance` | `Balance-Cash`), `issuer` (`SE` | `SH`; bookings without invoice drop out).
Due-date rule (the page stores none): deposit 30% at `confirmation_date`; balance 60 days before START for
direct clients, 45 for agencies (`channel` agency, else a folder tag without `Drct`); Il Diamante: no deposit,
balance 30 days before arrival. The next due is the deposit while the folder is `_DEPOSIT` and the invoice
payments don't cover 30%, else the balance.
→ `counts`, `rows[]` `{request_id, folder, client_folder, customer, agency, agent, client_type, start_date, stage,
confirmation_date, days_since_confirmation, invoice_number, invoice_ids[], issuer, currency, total, paid, balance,
deposit_due, deposit_due_date, balance_due_date, invoice_due_date, next_due (deposit|balance), next_due_date,
days_to_due, overdue_days, last_payment_date, last_contact (latest mail_sent in the timeline / Payments notes),
memo_id (open payment memo on the invoice), notes[]}`, sorted by `next_due_date`;
`sleeping[]` (confirmed > 7 days ago with **no invoice** — `reason: no_invoice` — or still `Deposit` with no
payment and no invoice activity for 7 days — `deposit_no_payment`); `no_due_date[]` (no confirmation date /
no START in the folder).

### `ck_status` (GET)
The CK tracker: every booking folder at the top of `/001_Safari` (a private safari or a whole GRP). Runs the
same Dropbox scan as the page first (`scan=0` skips it; a failed scan → `scan_warning`, last known state).
Tanzania only; trips already started are left out unless `past=1` or `q`.
`has_ck=0|1`, `start_before` (YYYY-MM-DD), `q` (folder / customer / agent words), `needs_check=1` (the bookings the Claude
booking check should take now — see Pipeline below).
→ `rows[]` `{ck_folder_id, request_id, request_ids[], folder, agent, start_date, days_to_arrival, band
(red < 60 days · amber 60–90 · grey > 90), stage, ck_due (booking done, no _CK), waiting_days, has_ck, ck_at,
ck_by, check_requested_at, last_checked_at, overall (green|yellow|red|grey|error), n_red, n_yellow,
reds[] / yellows[] ("Section — Title" of the open points; confirmed ones left out), check_error, report_url,
last_note, ck_owner, booking_owner, booking_owner_calc, open_findings {booking, sales, accounts}, open_followup {supplier,
ticket, group, safaricheck, manual}, findings_checked_at, findings_report_path, pipeline_stage, open_lines, open_by_audience,
open_by_source, urgent_lines, next_due_date, next_due_reason, last_claude_check_at, last_safaricheck_at, days_since_check,
needs_check, next_check_reason, is_group, group_closed, group_closed_at, group_closed_by (name), ck_blocked, ck_blocked_by[],
ck_ready, followup_url}`. To set `_CK` use `rename_folder` (it keeps `_CK` last; **refused with 409 while a booking is
provisional or a group is not closed**, a warning for other open lines).
- **Owners** (Oct 2026, migration 073): `ck_owner` / `booking_owner` = `{user_id, username, name, email, default}` or `null`.
  `default: true` = not set by hand, computed by the rule (a later change of rule applies to every such row):
  CK owner = `CK_OWNER_DEFAULT` in the server config — `seller` (**default since 25 Oct 2026**) or `fixed:<username>`.
  `seller` = the seller in the folder tag: the last name of the `(…)` block that is a Hub user (username or first name),
  channel / destination tags and country suffixes skipped — `(Asia-Drct)` → asia, `(AzetaviaggiTo-LAM-Daniela)` → daniela,
  `(DimensioneAvventura-DanielaTZ-KE)` → daniela, `(Roberto-Goworld)` → rdesibi. **"Roberto" in a tag = rdesibi** (Roberto De
  Sibi; Roberto Capri is the user `roberto`). Sellers who left → `CK_OWNER_LEFT` in the server config
  (`['sultan' => 'saruni', 'micky' => 'saruni']`; the older `CK_SELLER_HANDOVER` is read too). Not matched to an active user
  → `ck_owner: null` ("not assigned", set it by hand; CK tracker filter Owner → "No CK owner"). A folder without a `(…)`
  block: the user linked to the request's sales agent. Owners set with `ck_set_owners` are kept; open sales lines keep
  their owner (the default owner is given on insert only). Booking owner = the user named most often in the Calc CHECKED column among the stays
  ("Lydia", "Glady"; `booking_owner_calc` = the names read), none → `null` ("not assigned"). The Calc names are read once
  per 12 h (cached Calc, `ops_calc`), at most ~40 s per call: `owners_pending` > 0 → call again (`owners_refresh=0` skips it).
  Top level: `owner_rule`, `owners_pending`. Filter `owner=<username>` (CK or booking owner).
- **Pipeline** (Oct 2026, migration 074; `modules/leads/includes/ck_pipeline.php`, the same as the CK tracker "Pipeline" column).
  `pipeline_stage`: `confirmed` (booked, no supplier document in `invoices/` yet) → `booked` (documents present, not checked by
  both SafariCheck and the Claude check) → `issues` (at least one open Booking follow-up line, any check, any audience) →
  `ready` (SafariCheck and Claude check done, nothing open, nothing provisional) → `ck` (`_CK` set).
  `open_lines` / `open_by_audience {booking, sales, accounts}` / `open_by_source {supplier_scan, ticket_scan, group_scan,
  safaricheck, claude_check, manual}` / `urgent_lines`; `next_due_date` / `next_due_reason` = the nearest deadline of its open
  lines (see Booking follow-up — deadlines). `last_claude_check_at` (= `findings_checked_at`), `last_safaricheck_at`,
  `days_since_check` (Claude check).
- **Check early, then again**: `needs_check: true` + `next_check_reason` — `first_check` (documents present, booked for more
  than 7 days — `booking_done_at` — and never checked by Claude), `recheck_60` / `recheck_30` (arrival within 60 / 30 days and
  the last Claude check older than that mark). Trips started, outside Tanzania: never. `needs_check=1` keeps only those rows,
  so Cowork takes "the bookings to check this week" instead of whole months.
- **`_CK` blocked while a booking is provisional** (Roberto, 25 Oct 2026; no force flag): `ck_blocked: true` + `ck_blocked_by[]`
  ("Serengeti Classic View 29 Dec – provisional, expired 31 Jul") when an open line of the booking has, from any check, issue
  `provisional`, `provisional_expired`, `on_request`, `orangi_rooms_provisional` or `booking_provisional`. `rename_folder`, the
  CK tracker "Set CK" button and the request edit form also refuse a document now in `invoices/` (not `old/`) that the last
  supplier scan read as provisional / on request. Other open lines (transfers, tickets, client info…) only warn.
- **Groups: `_CK` only after "Group closed"** (Roberto, 25 Oct 2026; migration 075): `is_group` = a GRPnnnn folder, Il Diamante /
  Panorama, a name with `GRUPPO`, or a folder Hub requests use as `group_folder` (`ck_is_group_folder()`). A `_PROVISIONAL`
  tag alone is a private safari, not a group (Roberto, 13 Nov 2026). Until a person marks it closed (final pax and room list, unsold rooms / seats released) —
  CK tracker button "✓ Mark group closed" or `ck_set_group_closed` — `ck_blocked_by[]` includes "Group not closed: mark it closed in
  the CK tracker first". `group_closed_at` / `group_closed_by` = when / who; reopening clears them. Private files are not affected.
- `ck_ready: true` = a booking check was sent (`ck_findings_upsert`), nothing provisional and no line of the booking open.

### `ck_set_group_closed` (POST)
`request_id` or `ck_folder_id` + `closed` (`true` = group closed, `false` = reopen). **Dry run unless `"confirm": true`.** Group
rows only (409 "Not a group folder" otherwise). Logged in `ck_events` (`group_closed` / `group_reopened`, who / when). The key
acts with admin rights; on the CK tracker the button is for admin, the row's CK owner and booking owner, and the booking team (Glady, Lydia:
`CK_BOOKING_TEAM_EMAILS` / `_NAMES`, `ck_can_close_group()`) on any group. → `{ok, dry_run,
ck_folder_id, folder, changed, group_closed, group_closed_at}`.

### `ck_set_owners` (POST)
`ck_folder_id` or `request_id` + `ck_owner?` / `booking_owner?` (username or user id of an active user; `null` = back to the
default rule). **Dry run unless `"confirm": true`.** Every change is logged in `ck_events` (`ck_owner` / `booking_owner`,
from → to). → `changes {field: [from, to]}`, `owners {ck_owner, booking_owner}` after. Hub page: CK tracker, the two owner
columns (admin and the row's current owners).

### `ck_findings_upsert` (POST)
The findings of a booking check (skill `booking-check`) → lines `type: ck` in Booking follow-up, routed to the right owner.
**Dry run unless `"confirm": true`.** `request_id`, `checked_at` (ISO), `report_path` (the folder's `booking-check.html`:
name under the folder, `/001_Safari/…` or the local `C:\Dropbox\001_Safari\…` path), `findings[]` (max 200):
`{audience: booking|sales|accounts, issue, service_date? (YYYY-MM-DD), service (Calc text), supplier?, text (what is wrong /
what to do, ≤ 500 chars), source_file?, service_type?}` (`stay`, `flight`, `transfer`, `activity`, `payment`, `invoice`,
`client_info`, `dates`, `other` — guessed from the issue and the texts when not sent).
- `issue`: short code — `transfer_missing`, `booking_provisional`, `flight_unpaid`, `client_flights_missing`,
  `invoice_mismatch`, `payment_mismatch`, `other` (any `a-z0-9_` code up to 40 chars is kept).
- Owner on insert: `booking` → the CK folder's booking owner, `sales` → its CK owner, `accounts` → Roberto. Never changed by
  a later upsert (staff reassign); `staff_status`, `notes`, `contacted_at` are never touched.
- The findings **replace** the booking's open ck lines: key `CK|request|audience|issue|service_date|service` → new lines
  added, the ones still reported updated (text, file), the ones not sent close as `auto_resolved`; a line staff closed as
  `resolved` and still reported re-opens (event "still reported by CK check"); `not_relevant` stays closed. `findings: []`
  = the check found nothing → every open ck line of the booking closes. A second identical upsert changes nothing.
- **Merge** (one list, migration 074): a finding about a service another check already has open for the booking (same
  audience and the same supplier ref, or the same service type + service date + supplier — "Serengeti Classic View Camp" =
  "Serengeti Classic View" = "SCVC"; for **transfers and activities type + date is enough**, whatever the text / supplier:
  SafariCheck "Transfer 05 Feb · Karatu-Ark-ZNZ" = Claude "Transfer ZNZ airport → Z Hotel", supplier Iddi; stays keep the
  lodge match) is **not** a new line: `claude_check` is added to that line's `sources` (`merged[]`:
  `{id (the line), into_type, into_issue, sources[], owner (its current owner — kept)}`). No more skipping supplier lines by
  hand: send every finding. When a later check no longer reports it, `claude_check` leaves the line (`cleared[]`); the line
  closes only when no other check reports it.
- Passport numbers: never in `text` (a "passport no. …" number is replaced by `[removed]`).
- Room type / bed layout only (24 Nov 2026): a finding whose text only asks for another room type or bed layout with the
  right pax ("Eyasi (3 Sngl) for the couple: change to a double room") is dropped — the lodge manager adapts the room — and
  listed in `ignored[] {finding, text, why}` (`followup_room_layout_only()`).
- → dry run: `would_add[]`, `would_merge[]`, `would_update[]`, `would_close[]`, `would_clear[]`, `would_reopen[]`; confirm:
  `add[]`, `merged[]`, `update[]`, `close[]`, `cleared[]`, `reopen[]` — each `{id?, request_id, folder, audience, service,
  service_date, issue, file, status (text), owner (username)}`; `unchanged`, `owners {booking, sales, accounts}`, `errors[]`
  (findings skipped and why).

### `ck_findings_drafts` (GET)
Open ck lines grouped by owner → **one mail draft per owner** in English. **Read-only: it does not send.** `request_ids`
(array or `2958,3001`) or `since` (YYYY-MM-DD: lines seen by a check since then). → `drafts[]` `{to_user, to_name, to_email,
subject, html, text, lines[] {id, request_id, folder, audience, issue, service_date, service, text, staff_status}}` (lines
nobody owns: `to_user: null`). Cowork saves each draft as an `.eml` in `C:\Dropbox\Exchange\Draft-mail\`; Roberto approves
and sends (no automatic mail to owners).

### `ck_request_check` (POST)
`request_id` or `ck_folder_id`. Queues a SafariCheck run (`check_requested_at`) and starts the runner, as
"Run check" on the CK tracker (result in ~2 minutes, else in the nightly run). Dry-run (→ `would_check`)
unless `"confirm": true`.

### `ops_movements` (GET)
Arrivals and departures saved in Operations (real dates, not the 06:00 night shift of the daily view), cross-checked
with the bookings. `from`, `to` (default today → +14 days), `calc=0`.
→ `counts`, `rows[]` `{date, type (arrival|departure), movement_id, request_id, folder, customer, pax, flight,
time, from_to, transfer (driver), hotel, notes, source (calc = saved from the Calc extractor | manual),
calc_value (Calc ARRIVAL / DEPARTURE DETAILS text), match, diffs[] {field (date|flight|time), ops, calc, night?},
night? (time 00:00–06:00), night_confirmed? ({by, at} | null: confirmed in the Hub's night dialog before saving)}`.
Calc flights = known airline code + number (`OPS_AIRLINES`; "il 21/12" is no flight), the airline alone ("TK IST-JRO",
"… 00:15 TK"), parentheses read only when the rest has none; a Calc airline alone matches any Operations flight of
that airline, "by TK" = TK (21 Dec 2026):
- `ok` — matched to a booking (customer name, date ± 7 days) and consistent with the Calc;
- `diff` — date beyond ± 1 day (a time 00:00–06:00, the night shift of the daily list: not the flight date
  exactly — the date on the Calc line of that time, +1 for an overnight leg; `night: true`, since 21 Dec 2026),
  flight or time not in the Calc text. A row whose time is in the Calc text is never skipped as a mid-trip leg;
- `missing_in_ops` — a booking starting / ending in the period with no arrival / departure row;
- `manual_only` — an Operations row with no booking (or a name the match did not recognise).
`warnings[]`: within 7 days, flight / time empty or TBA, a booking with no Operations row, or
"Night movement date ≠ flight date" (the daily list shows it on the wrong night), or "Night movement not confirmed"
(a 00:00–06:00 row saved before the night dialog existed, or written outside the Hub pages).

### `ops_lunch_boxes` (GET)
Lunch boxes (current + history tables) by safari date. `from`, `to` (default today → +14), `calc=0`.
→ `rows[]` `{id, date, client, request_id, folder, pax, jeeps, guide, box_type, lodge (overnight before, from the
Calc), diet_notes (EXTRA DETAILS), notes, folder_name, source}` (the lunch box table has no departure time);
`missing[]` `{date, request_id, folder, customer, pax, start_date, end_date, lodge, safari_day, extra_details}`:
a safari day (park fees / safari park) after a night in Arusha in the Calc with no lunch box for that date;
`calc_unreadable[]` (several pax sheets and none CONF, no Calc …: check by hand).

### `ops_medivac` (GET)
Medivac registrations by coverage start (current + archive), and the Tanzania safaris starting in the
period that are not registered. `from`, `to` (default today → +30), `calc=0`.
Rule: Tanzania safaris only; trekking + safari included; trekking only, Only Zanzibar, Staff and other
countries excluded (→ `excluded[]` with `reason`).
→ `rows[]` `{group_ref, group_name, tour_agent, request_id, folder, start_date, end_date, guests[] {name, title,
nationality}, warnings[], source}`; `missing[]` `{request_id, folder, customer, pax, start_date, end_date, reason,
guests[] (from the Calc), warnings[]}`. Warnings: TBA names, missing nationality, Calc not readable.
Never passport numbers (the Medivac page keeps its own passport column; the API does not select it).

### `flight_tickets` (GET)
Bookings starting in `from`–`to` (default today → +30) with a domestic flight booked by Savannah (Calc
FLIGHT cost > 0), and the ticket files in the booking folder (top-level names with ticket / e-ticket / PNR /
boarding / airline names, or anything in `flights/`; a GRP member's group folder too).
→ `counts`, `rows[]` `{request_id, folder, customer, pax, start_date, end_date, flights[] {date, route (Calc day
text), cost}, ticket_files[], status (ok | missing | unknown = Calc not readable, + msg)}`.
Not yet: `sent` (a mail with the ticket in the request timeline), `vouchers_status`.

```bash
curl -sH "$H" "$U?action=payments_due&days=21"
curl -sH "$H" "$U?action=payments_due&overdue=1&issuer=SH"
curl -sH "$H" "$U?action=ck_status&has_ck=0&start_before=2027-01-15"
curl -sH "$H" -X POST "$U?action=ck_request_check" -d '{"request_id":2958}'                 # dry-run
curl -sA "$UA" -H "$H" "$U?action=ck_status&owner=lydia"
curl -sA "$UA" -H "$H" "$U?action=ck_status&needs_check=1&owners_refresh=0"                # the bookings to check now
curl -sA "$UA" -H "$H" -X POST "$U?action=ck_set_owners" -d '{"request_id":2958,"booking_owner":"glady"}'                 # dry-run
curl -sA "$UA" -H "$H" -X POST "$U?action=ck_set_group_closed" -d '{"request_id":1144,"closed":true}'                    # dry-run
curl -sA "$UA" -H "$H" -X POST "$U?action=ck_findings_upsert" -d '{"request_id":2958,"checked_at":"2026-10-25T10:00:00","report_path":"booking-check.html","findings":[{"audience":"booking","issue":"transfer_missing","service_date":"2026-12-05","service":"Transfer ZNZ airport - hotel","text":"No transfer booked for the ZNZ arrival: book it and save the confirmation in bookings/"}]}'   # dry-run
curl -sA "$UA" -H "$H" "$U?action=ck_findings_drafts&since=2026-10-25"
curl -sH "$H" "$U?action=ops_movements&from=2026-10-14&to=2026-10-28"
curl -sH "$H" "$U?action=ops_lunch_boxes"
curl -sH "$H" "$U?action=ops_medivac&from=2026-10-12&to=2026-11-12"
curl -sH "$H" "$U?action=flight_tickets"
```

### Jeep demand — `jeep_demand`, `jeep_demand_day`, `jeep_demand_scan`
How many jeeps the confirmed safaris need, read from each folder's Calc (page Operations → Jeep demand,
logic `modules/operations/includes/jeep_service.php`, tables `ops_jeep_scan` / `ops_jeep_days`, migration 087).
Per day: JEEP cell ÷ "Cost per Jeep" (doubled day = 2, half arrival day = 0.5, beach = 0, 3-jeep safari = 3); group
folders (RECAP) count once: RECAP days + client-sheet days not in RECAP. Folders of `/001_Safari` + `00_2024…` archives;
not `00_CANCELED`, `-STAFF`, folders without `END`. Kept current by `ck_cron.php` (every run, ≤ 60 s: Calcs whose files
changed, each folder re-checked every 20 h). Not covered: transfers not in Calcs, other operators' work, old `.xls`.

`jeep_demand` (GET) — `from`, `to` (default this year), `group` = `day` | `week` | `month` (default month; week 1 =
1–7 Jan, 52 = 23–31 Dec), `include_provisional` (default 1; `0` leaves out `_PROVISIONAL` / `_PROGRESS`). At most 3 years.
→ `totals` `{days, avg, median, p90, max, max_day, jeep_days, days_ge30}` (every day of the range, 0 included),
`rows[]` `{period, avg, median, p90, max, max_day, jeep_days, days}` (`day` rows add `provisional`, `safaris`),
`scan` `{folders, by_status, queued, last_run, full_started, last_scanned_at}`.
`compare=1` adds `same_period_other_years[]` `{from, to, booked_days, days, avg, median, p90, max, max_day, jeep_days,
days_ge30}`: the same dates in every other year with data (2024 → next year; 29 Feb → 28 Feb), as the page's "Custom period".

`jeep_demand_day` (GET) — `date`, `include_provisional`. → `jeeps` (total), `rows[]` `{folder, folder_path, url,
request_id, jeeps (that day), jeeps_header (Calc B5), pax, guide (as written), kind (PVT|GRP), stage, provisional,
start_day, end_day}`.

`jeep_demand_scan` (POST D) — `mode` = `incremental` (also re-checks every `/001_Safari` folder now) | `full` (every
archive, every folder queued again) | `continue` (works through the queue only). ~50 s per call, resumable: after `full`,
repeat `continue` until `remaining` = 0. → `{discover {seen, new, moved, removed, dirs_failed, errors}, checked, read,
unchanged, failed, statuses, remaining, seconds, summary}`. Writes only the jeep tables.
`discover.errors[]` = folders that could not be saved (`name: reason`): skipped, tried again by the next run.

```bash
curl -sH "$H" "$U?action=jeep_demand&from=2025-01-01&to=2025-12-31&group=month"
curl -sH "$H" "$U?action=jeep_demand&from=2026-07-01&to=2026-10-31&compare=1"     # high season vs the other years
curl -sH "$H" "$U?action=jeep_demand_day&date=2025-08-10"
curl -sH "$H" -X POST "$U?action=jeep_demand_scan" -d '{"mode":"full","confirm":true}'
curl -sH "$H" -X POST "$U?action=jeep_demand_scan" -d '{"mode":"continue","confirm":true}'
```

### Booking follow-up — `followup_list`, `followup_scan`, `followup_update`, `followup_upsert`
The open items the booking team chases (Hub: Operations → 📌 Booking follow-up, `modules/operations/booking_followup.php`;
logic `modules/operations/includes/followup_service.php`, documents read by `followup_classify.php`; tables
`booking_followups`, `booking_followup_events`, `booking_followup_docs`, `booking_followup_runs` — migration 069 or created on first use).
- **One list** (Oct 2026, migration 074): every check writes here — `supplier_scan`, `ticket_scan`, `group_scan`, `safaricheck`
  (SafariCheck runner), `claude_check` (`ck_findings_upsert`), `manual` (staff, page "＋ Add line"). `sources` on each row:
  `[{source, label, issue, issue_label, text, since}]` = the checks reporting it now. A new finding about a service another
  check has open (same request + audience, and the same supplier ref or the same service type + date + supplier; transfers
  and activities: type + date) joins that line (`service_key` = `R<request>|<type>|<date>|<supplier words>`, in the rows;
  SafariCheck issues typed `sc_transfer` → transfer, `sc_flight` → flight, `sc_dates` → dates, the others → stay); a check that no longer reports it leaves `sources`, the
  line closes when none is left (`auto_trip_ended` always closes). A confirmed supplier document clears every "provisional"
  source of that service (`auto_confirmed` for all checks). Owner on insert (every check): `booking` → the CK folder's
  booking owner, `sales` → CK owner, `accounts` → Roberto, no booking owner → nobody; lines with an owner are never
  reassigned automatically (the first run after 074 gives the open lines without an owner their default once).
- `type: safaricheck` — the SafariCheck points about **bookings** (red / yellow, not ticked "correct"), written when the runner
  posts a result (`ck_agent_api.php`); the result replaces the booking's open safaricheck lines. Mapped titles
  (`CK_SC_BOOKING_POINTS`, `ck_lib.php`): Accommodation `Nights differ:`, `Check-in differs:`, `Invoice dates differ:`,
  `Rooms differ:`, `Basis differs:`, `GRP rooms short:`, `GRP unsold rooms:`; Transfers `Transfer <date> · …`, `Excel note:`;
  Flights `Flight in Word not in Excel`, `Flights invoiced but not quoted`; Arrival / Departure `… flight not on the trip …`;
  Dates `Start / End date mismatch`; PAX `PAX count mismatch`. Issues `sc_nights_differ`, `sc_checkin_differs`,
  `sc_invoice_dates`, `sc_rooms_differ`, `sc_basis_differs`, `sc_grp_rooms_short`, `sc_grp_unsold`, `sc_transfer`,
  `sc_flight`, `sc_dates`, `sc_pax`. Naming points ("Lodge not found in Word: …", "Lodge in Word not in Excel: …") and
  document-only points (prices, Word texts, sheets) stay in the CK tracker. Ticking a point in the SafariCheck report closes its
  line (`auto_resolved`, unless another check reports it).
- **`_PROVISIONAL` folders: rooms count only** (Roberto, 24 Nov 2026 — rooms held, no room list: pax and room types not known).
  Any folder tagged `_PROVISIONAL` (private or group; a GRP member under a `_PROVISIONAL` parent too) keeps only the lines of
  type `supplier` (holds and their expiry), `group`, `manual`, and from the other checks (booking gate included) the issues
  `sc_rooms_differ`, `sc_grp_rooms_short`, `sc_grp_unsold`, `group_block`, `group_release`, `stay_missing`, `booking_cancelled`
  and the "still provisional" ones
  (`FU_PROV_KEEP_TYPES` / `FU_PROV_KEEP_ISSUES`, `followup_prov_keeps()`). Everything else (pax, room types, Word ≠ Excel, nights,
  basis, transfers, tickets, Claude check, the gate's pax / room-type points — still in the gate panel / report) is not written (`skipped_provisional` in the run summary) and its open lines close
  as `auto_resolved` (on the next run of that check, and on every page view / scan, `followup_close_stale()`); they come back by
  themselves once the folder has another tag.
- **Shorter list (Roberto, 25 Nov 2026)**:
  - **Closed by staff stays closed, every check** — a line staff closed (`staff_status` resolved / not relevant) is not re-opened by
    the next run reporting the same thing (supplier and ticket lines too, not only CK / SafariCheck / gate); it re-opens only when
    the finding changes: another issue (provisional → `provisional_expired` when the expiry passes), text or expiry date.
    A new finding of another check that says what staff already closed (same document still provisional with the same expiry,
    or the same issue on the same service — `followup_same_finding()`) joins that closed line as a source and it stays
    closed (summary `merged[]` with `into_closed`). A line closed with a note "duplicate of …" is not such a judgement.
  - **One "provisional" line per supplier document** — "still provisional" findings (`FU_PROVISIONAL_ISSUES`) on the same file
    of the same booking folder (`followup_doc_id()`: folder stem + file name) are one line, whatever the check and however
    many stays the document covers (the booking gate reports one per Calc stay): a run folds its own into one (the others'
    lines close `auto_merged`), and a new one joins another check's open line of that document. A confirmed document clears
    the provisional sources of that document's lines too.
  - **Provisional until paid** (`FU_PROV_UNTIL_PAID`: Heart and Soul) — a provisional document of these suppliers **without an
    expiry date** raises no line (the rooms are held until paid, and we pay at the end; summary `skipped_until_paid`); its open
    lines close `auto_resolved`. With an expiry printed it is a hold like any other.
  - **Group rooms not sold yet** — an Orangi voucher "rooms still provisional" (`orangi_rooms_provisional`) and SafariCheck
    "GRP unsold rooms" (`sc_grp_unsold`) in a group folder (GRP / Diamante / GRUPPO, `followup_group_kind()`; `FU_GROUP_WAIT_ISSUES`)
    are no line before the group release (arrival − 60 days, `followup_group_rooms_wait()`; summary `skipped_group_rooms`): the
    group fills up and is reduced to the rooms sold at 60 days. "GRP rooms short" (fewer booked than sold) stays a line.
    Once: `rules_2026_11g` closes the open ones.
  - Once (meta `rules_2026_11f`, `followup_rules_once_f()`): the open lines are cleaned up by these rules.
  - The page opens on URGENT + HIGH lines (deadline within 30 days); the NORMAL ones are behind "▾ Show N NORMAL lines"
    (all shown with a priority filter, a search, or one booking / group).
- **`_PROGRESS` folders: booking checks wait for the first payment** (Roberto, 25 Nov 2026 — confirmed, not paid: documents
  still missing by nature). Kept: types `supplier` (holds, expiry), `ticket`, `group`, `manual`, and booking-gate lines of a run
  started by a refused status change (`details.gate_trigger` = `status_change`; older lines: the run's `trigger_src`).
  Booking gate run by hand / API, Claude check and SafariCheck lines are not written (`skipped_progress`) and their open lines
  close `auto_resolved` (`followup_folder_keeps()`, `followup_close_stale()`); the gate checks the folder when it leaves `_PROGRESS`.
- **Rules of 11 Nov 2026** (`docs/HUB_FOLLOWUP_RULES_HANDOFF.md`):
  - **Trip over / request gone** — on every scan and page view, every open line of a trip whose end (else start) is past
    closes (`auto_trip_ended`, SafariCheck and manual lines too), and the lines of a `Cancelled` / `Lost` request close
    (`auto_request_cancelled`) — unless an active request has the same folder: then they move to it (event `request_id`).
  - **One line per transfer and day** — `service_key` of a dated transfer = `R<request>|transfer|<date>`; SafariCheck and the
    Claude check merge their transfer points of the same day into one candidate (keys `SC|<req>|transfer|<date>`,
    `CK|<req>|<audience>|transfer|<date>`), and a SafariCheck transfer joins the Claude check's line of that day (any
    audience). Older duplicate lines were merged once (`auto_merged`). The date in a SafariCheck transfer title is read in
    the widest trip window (Excel + Word: a beach extension or a Zanzibar stay before the safari is only in the Word; a
    Word date more than 60 days off is ignored). An undated `Excel note: …` transfer point (written under the Calc grid) is
    about every transfer of the booking: it joins each dated transfer line; with none, it stays one line dated with the
    first Calc transfer (`facts.excel.transfers`, SafariCheck runner from 11 Nov 2026), keeping owner and status.
  - **"Word ≠ Excel" to the seller** — `sc_pax`, `sc_dates`, `sc_basis_differs`, `sc_nights_differ`, `sc_checkin_differs`:
    `audience` `sales`, owner = the seller in the folder tag (`-Roberto` → Roberto; Micky / Sultan: English-speaking
    clients → Agustin, Italian → Anderson, by the ITI program language; Sara → no owner, Roberto assigns). Open lines
    were moved once. Groups not closed (`_PROVISIONAL`, Il Diamante / GRP before "group closed" on the CK tracker): no
    pax / Word lines.
  - **Transfers waiting for the client's flight** — an open transfer line of a booking with an open
    `client_flights_missing` line on that day (or, undated, on the first / last day) has no deadline, priority `3-NORMAL`,
    `waiting_flight {line_id, owner}` and its text starts "Waiting for the client's flight (line #…)".
  - **Claude-check lines the Hub can verify** — a "deposit / balance not received" line closes (`auto_resolved`) when
    the request's invoices have a payment (deposit) or are paid in full (balance), or the status is past it (Balance /
    Paid for a deposit, Paid for a balance) — every page view and scan; a "final program missing" line closes when a
    program (.docx / .pdf at the top of the folder, not an invoice / CK report / payment slip) was saved after the check —
    daily scan. Other Claude-check lines not seen by a check for 14 days: `recheck` (date of that check) and the text
    starts "To re-check (Claude check of …)": run the booking check again on that booking.
  - **Cancelled trips** — a folder tagged `_CANCELLED` / `_CANCELED` (also `…_CANCELLED_CK`; `folder_is_cancelled()` in
    `folder_parser.php`) is skipped by every check: supplier / ticket / group scans on the server, the office PC scan
    (`tools/followup_local_scan.php`: 001_Safari, 00_YYYY, the `--extra` Diamante folders and the members of a cancelled
    group — no PDF read; the cancelled folders of trips not ended are sent in `scanned` only), and `followup_upsert` (rows
    of a cancelled folder ignored; a cancelled folder in `rows` or `scanned` closes its lines → `cancelled_folders`,
    `cancelled_closed`). Its open lines close as
    **`auto_cancelled`** ("Trip cancelled"): at once when the folder is renamed (`rename_folder`, BackOffice Change status,
    `update_folder_status`) or the request is set to `Cancelled` (`set_request_status` — not when an active request has
    the same folder: its lines move there), and on every page view / scan (the line's folder as named now, or the
    request's current folder). Lines of the request, of the folder stem without a request (`S|F:<stem>|…`) and of a
    group's members. Never re-opened while the folder keeps the tag. Lost requests keep `auto_request_cancelled`.
  - **Lines of a folder with several requests** belong to the first **active** one (lowest id), never to a Cancelled / Lost
    duplicate (GRP0101: request 1144 unlinked once, its lines → 2263). BackOffice warns when two requests point at the same folder.
- `type: manual` — added from the page by the booking team (`request_id`, audience, text, service?, service date?, deadline?,
  owner?), closed by staff only; its deadline is editable.
- **Deadlines and priority**: `due_date` / `due_reason` / `due_days` = the earliest of the provisional expiry printed on the
  document; the supplier payment of a stay (check-in − 30 days: Orangi Collection always — changes within 30 days only by
  Roberto —, other lodges the days read in the document terms, `payment_days`, else 30); group block release (arrival − 60
  days: GRP / Il Diamante / `_PROVISIONAL`); a domestic flight's ticketing time limit on the pro-forma, else the flight − 7
  days; otherwise the service (or arrival) − 14 days. `priority` from it: `1-URGENT` overdue or ≤ 7 days, `2-HIGH` ≤ 30 days,
  `3-NORMAL` later. Default sort: priority, nearest deadline, not taken in charge, problems, service date.
- `type: supplier` — documents in `<booking>/invoices/` (top level; `invoices/old/` is never read) of confirmed bookings not
  ended (same set as Operations: `_END` tag, not cancelled): `issue` `provisional`, `provisional_expired` (expiry printed and
  past), `on_request` (flight invoice), `orangi_rooms_provisional` (voucher Confirmed with a note "… provisional"),
  `unreadable` (no text in the PDF). Payment files (swift, receipt, bank …) are skipped.
- `type: ticket` — domestic flights in the next 14 days of bookings with no ticket file (the `flight_tickets` logic):
  `ticket_missing`; a Calc that cannot be read → `unreadable` with the reason.
- `type: group` — group folders at the top of `/001_Safari` arriving within **60 days**: every `GRPnnnn` folder,
  Il Diamante set departures (`(Diamante…)` / `Panorama…`) and private agency groups named `GRUPPO` (since 13 Nov 2026 a
  `_PROVISIONAL` tag alone is a private safari, not a group).
  `group_to_finalize`: what the check could collect for the booking team, which checks and finalises (release /
  confirm services, room list, arrival / departure flights): client sub-folders (GRP: one per confirmed client), the Excel
  (`*_Calc.xlsx`, else the Panorama workbook: RECAP + client sheets, pax and rooms), supplier blocks ("block 3 double rooms
  (6 adults)"), documents still provisional, names TBA. `group_znz_flight` (when a flight to Zanzibar is booked or a client has
  ARK-ZNZ in the Calc): seats on the flight invoices vs pax with the flight in their Calc sheet → "seats match", "N seat(s) to
  release", "N pax without a seat"; `expiry_date` = ticketing time limit. The full data is in `details`. A group line
  closed by staff is **not** re-opened by the next check; a group folder no longer found closes as `auto_not_found`.
  **GRP (11 Nov 2026):** both lines appear only once the group is marked "group closed" on the CK tracker (final pax);
  before that the scan lists the folder in `waiting_group_closed` and its open lines close as `auto_resolved` (they
  come back when the group is closed). `group_to_finalize` of a GRP closes by itself (`auto_resolved`) when the RECAP
  pax equal the sum of the client sheets. Il Diamante / private groups: unchanged.
  PDF facts come from the server reader or from the office PC scan (`followup_upsert` keeps every document sent, also for
  group folders without a confirmed request); the Excel is read on the server.
- `type: ck` (Oct 2026, migration 073) — findings of the booking check before the CK, sent by `ck_findings_upsert` (see
  there). `audience` `booking` (missing transfer, provisional booking, domestic flight not paid / ticketed → the booking
  owner), `sales` (information missing from the client: international flights, room requests, names → the CK owner),
  `accounts` (client invoice / payment that doesn't match → Roberto). Supplier / ticket / group lines have `audience`
  `booking`. `issue` is a free short code; `doc_status_text` = what is wrong / what to do; `report_url` /
  `report_open_url` = the folder's `booking-check.html` (shown on every line of the booking).
- **Owners: any active Hub user** (since 25 Oct 2026; before only Glady / Lydia). The booking team (module
  `booking_followup_edit`) takes in charge and edits every line; the **current owner** of a line can edit it too
  (status, notes, take) without the module — e.g. a seller who owns a `sales` line. Reassign and `not_relevant`: admin or
  the current owner (a line nobody owns can also be assigned by the booking team).
- One line per `dedupe_key`: request + supplier reference (WB…, booking ID), else request + supplier + service date;
  tickets request + flight date + route. GRP: documents in the group folder belong to the group's first request (a
  member's `request_id` filter shows them too).
- **Folders without a confirmed booking** (sent by `followup_upsert`): group folders in `/001_Safari` (GRP, Diamante /
  Panorama, GRUPPO) and folders outside it (Diamante provisional groups, `/itineraries/SafariClassic/it/Agenzia/Diamante/20xx-Groups`)
  get their own lines with `request_id` `null`, `folder` = path under `/001_Safari` or absolute Dropbox path, key
  `S|F:<folder stem>|…`. When the booking is confirmed (folder in `/001_Safari` with the same stem), the next upsert moves
  those lines to it, with owner, notes and history (event `booking`).
- The check writes only the document fields; `owner`, `staff_status`, `notes` are the staff's. Each note saved is kept
  (event `notes`, `notes_log` in the rows); `notes` is the last one. `contacted_at` is still accepted but no longer shown. Lines are never
  deleted. They close with `close_reason`: `auto_confirmed` (the same reference in a document reading Confirmed without a
  provisional note), `auto_ticket_saved`, `auto_trip_ended`, `auto_not_found` (the file left `invoices/` and nothing else has
  that reference — check it was not moved without a confirmed one), `auto_request_cancelled` (request Lost),
  `auto_cancelled` (trip cancelled), `auto_merged` (joined another line of the same service), `manual` (staff: `resolved`;
  admin: `not_relevant`). `auto_trip_ended`, `auto_request_cancelled` and `auto_merged` are never re-opened by a check;
  `auto_cancelled` only if the folder loses its `_CANCELLED` tag.
  A line still found provisional after a staff `resolved` (or an auto-close) is **re-opened**; `not_relevant` stays closed.
- **Expiry extended by mail (12 Nov 2026, migration 081):** suppliers often confirm a longer hold by mail without a new
  pro-forma. Staff (page "📅 Set expiry", module `booking_followup_edit` or admin) or `followup_update` set
  `expiry_override` with a **mandatory proof**: the supplier's mail saved as `.eml` in the booking's `mails/` folder (not
  `bookings/`, which booking-check reads; `staff_mail_save_eml` saves it from glady@ / operations@). Effective expiry =
  `COALESCE(expiry_override, expiry_date)`: it drives provisional / expired, the deadline and priority, the stat card
  "Expiring ≤ 7 days", the memo digest and the CK tracker (`_CK` block text). The scan keeps writing `expiry_date` from
  the document and never touches the override, except: a document of the same reference with an expiry **≥ the
  override** clears it (event `expiry_override` "override superseded by <file>"); a Confirmed document closes the line
  (`auto_confirmed`) as usual; once the override is past the line is expired / urgent again. Every change is an event.
- **PDFs on the server:** BlueHost has no `pdftotext` and no Composer today, so `followup_scan` type `supplier` only uses
  documents already read and returns `reader: "none"` + a `warning`. Two ways: (a) on the office PC run
  `tools\followup_local_scan.bat [--confirm]` (reads `C:\Dropbox\001_Safari` and the Diamante `20*-Groups` folders (`--extra`),
  same rules, PDFs without text through the Windows OCR, sends `followup_upsert`); (b) install a reader
  on the server: `smalot/pdfparser` in `vendor/` (pure PHP), or a static `pdftotext` binary with its path in
  `FOLLOWUP_PDFTOTEXT` (`includes/config.php`).

#### `followup_list` (GET)
`type` (`supplier` | `ticket` | `group` | `ck` | `safaricheck` | `manual`), `audience` (`booking` — includes the lines without one — | `sales` | `accounts`),
`status` (`open` default | `closed` | `all`), `owner` (username | user id | `none`),
`priority` (`1-URGENT` | `2-HIGH` | `3-NORMAL`, or `1`/`2`/`3`), `request_id`, `q` (client / folder / supplier / ref / notes),
`source` (a check in the line's sources: `supplier_scan` | `ticket_scan` | `group_scan` | `safaricheck` | `claude_check` | `manual`),
`due_before` (YYYY-MM-DD: deadline on or before), `close_reason` (closed lines: `auto_cancelled`, `auto_trip_ended`, … — the
labels are in `close_reasons`). The page has the same filter ("Closed as", tab Closed).
`tab` (12 Nov 2026) = the page tab: `provisional` | `transfers` | `tickets` | `groups` | `docs` | `problem` | `all` (default: no tab
filter, as before) | `closed` — same lines as the page tab (`followup_tab_of()`; open lines, `closed` = closed lines). Each open line is in
exactly one of provisional / transfers / tickets / groups / docs: service type transfer → `transfers` (whatever the issue); flight
not paid / ticket missing → `tickets`; group lines and GRP unsold rooms → `groups`; still provisional (provisional, expired, on request,
booking provisional, Orangi rooms) or a balloon → `provisional`; everything else (Word ≠ Excel, rooms / dates differ, unreadable, other)
→ `docs`. A transfer still open with its service within `FOLLOWUP_TRANSFER_ALERT_DAYS` (30, `includes/config.php` may override) is
listed in `provisional` too (`transfer_alert: true`, page mark "Transfer ≤ 30 d"); `problem` = `staff_status` problem, any tab.
→ `count`, `close_reasons` `{code: label}`, `last_check_at` `{supplier, ticket}`, `last_checks`, `rows[]` `{id, type, audience, request_id, customer, folder, folder_url,
file_url, folder_open_url, file_open_url, start_date, end_date, service_date, days_left, supplier, supplier_ref, service, source_file, issue, issue_label,
doc_status_text, report_url, report_open_url, expiry_date (effective: the mail override if set), doc_expiry_date (printed on the document),
expiry_override (null or {date, by_user_id, by, at, proof (relative to the folder, "mails/….eml"), proof_path, proof_url, proof_open_url}),
expired (on the effective expiry), booked_by, owner, owner_name, contacted_at, staff_status, notes, notes_log[] {at, by, text} (newest first), priority,
due_date, due_reason, due_days, service_type, service_key, tab (its own tab), tabs[] (every tab listing it), transfer_alert,
sources[] {source, label, issue, issue_label, text, since}, ck_tracker_url,
first_seen_at, last_seen_at, closed_at, closed_by, close_reason, events_count}` — priority first (from the deadline), then the
nearest deadline, not taken in charge, problems, service date.

#### `followup_scan` (POST)
Runs the check. **Dry run unless `"confirm": true`** (the dry run returns what would change). `type` `supplier` | `ticket` | `group` |
`all` (default), `request_id` (one booking). → `supplier` / `ticket` summaries `{added[], updated[], merged[] (joined another
check's line), closed[] (+ reason), cleared[] (this check left a line another check still reports), reopened[], unreadable[], unchanged}`; supplier also `units`, `units_complete`, `reader`, `partial` (time budget used up —
run again, each PDF is read once per Dropbox revision), `errors[]`.

#### `followup_update` (POST)
`id` + any of `owner` (username / id of any active Hub user, or `null`), `contacted_at` (YYYY-MM-DD or `""`), `staff_status` (`open`, `in_progress`,
`problem` — needs a note —, `resolved`, `not_relevant`), `notes`, `due_date` (lines `type: manual` only),
`expiry_override` (YYYY-MM-DD confirmed by the supplier by mail, or `null` to clear — the document's expiry counts again) with
`expiry_override_proof` (**required to set a date**: a file in the line's booking folder, `"mails/2026-10-22_Uzuri_P247 extension to 30-11.eml"`
or its full Dropbox path; it must exist — 404 otherwise). Override: open lines of a provisional booking only (409 closed, 400 otherwise);
stored with `expiry_override_by` = the API user (`claude_agent`) and `_at`; issue / deadline re-judged on the new expiry.
Dry run unless `"confirm": true` (the dry run checks the proof too, writes nothing). Acts as `AGENT_API_USER`
with the follow-up admin rights (not relevant); every change is an event (who / when). → `changes {field: [old, new]}`, `row`.

#### `followup_upsert` (POST)
Supplier documents read elsewhere (office PC, Cowork) — also the way to load a baseline. Dry run unless `"confirm": true`.
`rows[]` `{folder (path under /001_Safari, e.g. "00_2027/…" or "<GRP>/<member>"; or an absolute Dropbox path "/itineraries/…" for a folder outside it) | request_id, source_file
("invoices/x.pdf"), supplier?, supplier_ref?, service_date?, issue? | status: "confirmed", doc_status_text?, expiry_date?,
booked_by?, payment_days? (supplier payment N days before check-in, read in the terms), ticket_limit?}` (max 2000), `scanned[]` = folders whose `invoices/` were read completely (their lines not sent close as
`auto_not_found`; rows with `status: confirmed` close their reference). Folder names match by stem (status tags ignored).
A group folder without a confirmed booking, or a folder outside `/001_Safari`, gets its own lines (see above).
→ the summary + `matched`, `unmatched[]`, `folders_without_booking`.

```bash
curl -sA "$UA" -H "$H" "$U?action=followup_list&tab=provisional"                 # what the page opens on
curl -sA "$UA" -H "$H" "$U?action=followup_list&owner=none&priority=1"
curl -sA "$UA" -H "$H" "$U?action=followup_list&request_id=2958&status=all"
curl -sA "$UA" -H "$H" -X POST "$U?action=followup_scan" -d '{"type":"ticket"}'                                   # dry run
curl -sA "$UA" -H "$H" -X POST "$U?action=followup_scan" -d '{"type":"group"}'                                    # dry run: groups arriving within 60 days
curl -sA "$UA" -H "$H" -X POST "$U?action=followup_scan" -d '{"type":"all","confirm":true}'
curl -sA "$UA" -H "$H" -X POST "$U?action=followup_update" -d '{"id":12,"staff_status":"problem","notes":"Lodge full on 1 Jan, alternatives asked"}'   # dry run
# Supplier extended by mail: 1) save the mail as proof, 2) set the expiry (both dry run until "confirm": true)
curl -sA "$UA" -H "$H" -X POST "$U?action=staff_mail_save_eml" -d '{"mailbox":"glady","folder":"INBOX","key":"1729581300.M5P7.box2233,S=48211","request_id":2882,"save_as":"2026-10-22_Uzuri_P247 extension to 30-11","reason":"Uzuri P247 hold extended to 30/11","confirm":true}'
curl -sA "$UA" -H "$H" -X POST "$U?action=followup_update" -d '{"id":431,"expiry_override":"2026-11-30","expiry_override_proof":"mails/2026-10-22_Uzuri_P247 extension to 30-11.eml","confirm":true}'
curl -sA "$UA" -H "$H" -X POST "$U?action=followup_upsert" -d '{"rows":[{"folder":"12_30DEC_ElenaManfroni(UnEmozionePerSempre-PS-Roberto)_START30DEC_MIDT04JAN_END08JAN2027_BALANCE","source_file":"invoices/Lion'"'"'s paw-INV.pdf","supplier":"Lion'"'"'s Paw","supplier_ref":"WB41803","service_date":"2027-01-01","issue":"provisional_expired","doc_status_text":"Provisional (expires 28 Sep 2026)","expiry_date":"2026-09-28","booked_by":"Lydia"}],"scanned":[]}'   # dry run
```
Checks are run by hand for now (page → Run check now → All; office PC scan for the PDFs). Optional cron (cron-job.org, not set up): `modules/operations/followup_cron.php?token=…&type=ticket` daily 05:30, `&type=group` daily 05:40, `&type=supplier` Monday 05:30
(token `FOLLOWUP_CRON_TOKEN`, else `MEMO_CRON_TOKEN`; `&dry=1` = summary only). The memo digest (06:00) lists new lines,
problems, lines not taken in charge for > 2 days, provisional expiring ≤ 7 days and tickets missing ≤ 7 days, and a
section "Bookings pipeline" for Roberto: URGENT lines by owner, bookings blocked from the CK by a provisional booking and
arriving within 60 days, bookings waiting for their first check, then new check findings (Claude / SafariCheck) by owner and
findings open > 3 days. No mail goes to the owners automatically.

## Mail security (read-only)

The cPanel account's mailboxes, filters, forwarders, auto-replies and catch-all are scanned by
`modules/security/mail_scan.php` (cPanel cron, daily 06:30 EAT) or `modules/security/mail_scan_cron.php?token=…`
(cron-job.org, daily 06:30 EAT; token `MAIL_SCAN_CRON_TOKEN`, else `MEMO_CRON_TOKEN`; cPanel token over HTTPS only, at most one
scan a day; same run, `mss_run()`; logic `modules/security/includes/mail_security_service.php`,
tables `migrations/071_mail_security.sql`). Daily email `[Mail Security] ALERT …` only on changes, Monday
`[Mail Security] Weekly …` always, `[Mail Security] SCAN FAILED …` if the scan breaks — to `MAIL_SCAN_TO`
(default savannah.explorers@gmail.com). Background: the Oct 2026 "GLAD" filter on agustin@ that redirected
client mail to savanah.explorers@gmail.com. cPanel is read over HTTPS UAPI with `CPANEL_API_TOKEN`
(includes/config.php); the `uapi` command line is only the fallback (it starts processes on the account, which
has a process limit) and a token failure sends `[Mail Security] WARNING … – cPanel token not working`.

HIGH: a filter delivering outside our domains (savannah.explorers@gmail.com counts as ours), discarding,
bouncing, saving to a folder or piping; a filter with ≥ 5 "contains @domain" rules; a forwarder / catch-all
to an outside address; any address that looks like ours but is not (savanah…, savannah-explorers@gmail…).
Items in the approved baseline (seeded by the first run, HIGH items excluded) are not alerted again unless they change.
Approve after checking: on the server `php ~/public_html/hub/modules/security/mail_scan.php --approve=<key>`
(no API action for that yet).

### `mail_security_status` (GET)
Reads the last run from the DB (never calls cPanel). → `status` (`ok` | `alerts` | `scan_failed` | `stale` = no good
scan for > 26 h | `never_run`), `last_run {at, ok, error, mailed}`, `last_good_scan {at, hours_ago, source (uapi|token),
state_unchanged_since}`, `counts {mailboxes, filters, forwarders, autoreplies, catchall_not_fail, alerts, high}` (same
as the email's `MAILSCAN:` line), `alerts[] {change (added|changed|removed|present), level (HIGH|normal), key, kind,
label, old_label, reasons[], detail}`, `high_items[] {key, label, reasons[], approved}`, `baseline_items`.

```bash
curl -sA "$UA" -H "$H" "$U?action=mail_security_status"
```

## Sales responsiveness (read-only)

How fast the sellers (Asia, Alessia, Anderson, Nuru, Agustin — not Roberto / Daniela) answer clients by email,
request by request. `modules/leads/sales_response_scan.php --cron` (cPanel cron, hourly at :05) or
`modules/leads/sales_response_cron.php?token=…` (cron-job.org, daily 23:30 for the scan + 07:05 for the mails; token `SALES_RESPONSE_CRON_TOKEN`, else
`MEMO_CRON_TOKEN`; same run, `sr_run()`, a MySQL lock skips overlaps) reads only the **headers**
(From, To, Cc, Date, Subject, Message-ID, In-Reply-To, References) of the sellers' mailboxes and the shared info@,
safari@ (`SR_SHARED_BOXES`, since 19 Oct 2026; sales@ dropped 21 Oct 2026) straight from the Maildirs — no bodies, no attachments —
and, since 23 Oct 2026, the office Gmail of Roberto and Daniela over IMAP (`SR_GMAIL_BOXES`: "All Mail", the same header
fields only, incremental on UID, at most `SR_GMAIL_MAX` a run). Their app passwords go in the server-only `includes/config.php`:
`GMAIL_APP_PASSWORD` (savannah.explorers@gmail.com, also used by the `mail_*` actions) and `DANY_GMAIL_APP_PASSWORD`
(dany.savexp@gmail.com); while one is missing that account is skipped (`gmail_skipped` in the run counts); a login /
IMAP error makes the run fail (SCAN FAILED mail) after the rest is indexed. Sellers: Asia, Alessia, Anderson, Nuru,
Agustin, Daniela (safari@) and Roberto (info@) since 23 Oct 2026; Roberto's reminders go to his Gmail, Daniela's to safari@ (since 5 Dec 2026; before, her Gmail).
A linked client mail on a shared mailbox is a client message for the seller of the request (`written_to` shows where
the client wrote); unlinked mail there is ignored. One Message-ID = one message (To seller + Cc info@ counts once). Logic `modules/leads/includes/sales_response_service.php`,
tables `migrations/072_sales_response.sql`, page `modules/leads/sales_response.php` (admin / manager: every seller and
reminders; anyone else: only their own agent, `users.agent_id`). Emails to `SALES_RESPONSE_TO`
(default savannah.explorers@gmail.com): daily 07:00 `[Sales Response] <date> – N mail senza risposta >24h` (only with
`SALES_RESPONSE_LIVE` true and something to report), Monday `[Sales Response] Weekly <date>` (always, "TEST" until LIVE),
`[Sales Response] SCAN FAILED <date>` on errors. First run: TEST report with the seller mapping and 90 days.

- **Linking**: 1. In-Reply-To = a mail already linked; 2. the counterpart address = request email / agency / agency
  contact (or same company domain); several open requests → References, then folder name in the subject, then — a "Re:"
  with no thread headers, as phone mail apps send (13 Dec 2026) — the conversation with the same subject and address (last
  mail ≤ `SR_CONV_DAYS` 60 days), else the most recent one, `ambiguous`; 3. folder name `Name(Agency-Agent)` in the subject, only for a free-mail counterpart.
  Lost / Cancelled requests keep their history (their replies count in the KPIs) but never appear in the alerts.
- **Direct clients and agencies** (`SR_CHANNELS`; agencies since 23 Oct 2026): `channel` direct / agency, or for
  requests without a channel: agency_id → agency, an "(…-SB)" folder → sb, else direct. SB / Other requests are linked
  (better matching) but not counted anywhere (KPIs, lists, reminders).
- **client** = outside sender; **savannah** = from our domains (or Roberto's Gmail) to an outside address; internal
  mail, auto-replies, lists, bounces and no-reply senders are ignored. One of ours linked by thread counts only if its
  To/Cc reaches the client of that request (request / agency address, company domain, or an address the client wrote
  from): a forward from info@ to a seller is not an answer.
- A wait = the first unanswered client mail (several in a row = one wait) until the next savannah mail.
  The seller's clock starts when the seller has the request (Roberto, 23 Oct 2026): a wait still open when the request is
  assigned in the Hub (`requests.assigned_at`, else `created_at`) starts there, not at the client mail. The office's part of a
  new lead (first client mail → `created_at`) is `office_h`. A new request whose first mail is ours, or with no mail yet
  (web form, phone; needs a request email), is a wait from the assignment (`no_client_mail`), only if assigned after the
  mail index starts. Booked requests (`confirmation_date` set: Booked / Provisional, folder in /001_Safari/) are not
  tracked from the confirmation day (Roberto, 23 Oct 2026): later mail and waits still open then are left out. Threshold 24 clock hours, always. Evening / weekend / holiday = 18:00–08:00 EAT, Sat, Sun, Tanzanian holidays
  (`SR_HOLIDAYS`, Eid / Maulid dates are estimates). Leave days (`leave_entries`) count like any other day: sellers
  on leave must still answer (Roberto, 18 Oct 2026); `in_ferie` / `on_leave` are only notes. On request
  (`exclude_leave=1`, page checkbox) the waits starting on a leave day are left out of the KPIs (`on_leave_excluded`).

### `sales_response_status` (GET)
Params: `week` (any `YYYY-MM-DD` of the week; default last complete week), or `month` (`YYYY-MM`, compared with the month
before), or `from` / `to` (`YYYY-MM-DD`, compared with the same number of days before) — then `week`/`prev` in the sellers
are that period and the previous one, see `period`; `agent_id`, `exclude_leave` (1 = leave days out
of the KPIs; default 0, as the weekly email), `channel` (`direct` | `agency`; default both, as the weekly email).
Same numbers as the weekly email.
→ `week {start, end}`, `previous_weeks` (4), `live`, `leave_excluded`, `channel`, `sellers[] {name, agent_id, agent_name, mailbox, leave_names[],
mapping_error, week, prev (the 4 weeks before, pooled), total, weeks {monday: metrics}, open_unanswered}` where metrics =
`{due, answered_24h, pct_24h, late, median_h, p90_h, answered, off_due, off_answered_24h, pct_off_24h, new_leads,
new_leads_median_h, office_n, office_median_h, client_msgs, sent_msgs, on_leave_excluded}`; `unanswered[] {seller, request_id, folder, customer,
client, subject (of the last client mail), first_client_at (null: no client mail), waiting_since (seller's clock), no_client_mail,
last_client_at, client_msgs, hours_waiting (since waiting_since), written_to ("info@, alessia@"), in_ferie, ambiguous, url, key,
to_verify (the seller's office Gmail when it is not up to date, else null)}`,
`unanswered_old` (how many waits are left out of `unanswered[]` / `open_unanswered` because the last client mail is more than
`SR_WAIT_MAX_DAYS` (30) days old: all sellers, every list and mail since 13 Dec 2026; the KPIs keep them),
`unanswered_other_mail` (how many are left out because we wrote later to the same person, on any request or subject — Roberto,
13 Dec 2026, `sr_last_mail_to()`; not the automatic "Travel information" mails, not new requests with no client mail; KPIs unchanged),
`dismissed[]` (waits marked "no reply needed", same fields + `dismissed_at, dismissed_by, note`),
`new_leads[]` (with `written_to`, `assigned_at`, `office_hours`, `hours` = seller time),
`silent[]` (our mail last, client silent 7+ days, not Booked), `last_scan {status (ok|stale|scan_failed|never_run|gmail_incomplete), …,
gmail {address: {status (ok|skipped|error|backlog|stale|never), detail, seller, last_read_at, last_uid, last_mail_utc, indexed}}}`,
`limits[]` (first a line per office Gmail not up to date), `footer`.
Office Gmail (7 Dec 2026, `sr_gmail_status()`): each scan records `ok` / `skipped` (app password constant not set) / `error` /
`backlog` (more than `SR_GMAIL_MAX` headers left) per box; `stale` = not read for 26 h. A box not up to date no longer fails the
run: `last_scan.status` = `gmail_incomplete`, Roberto gets "[Sales Response] Gmail non letta" (once a day), the waits of
its seller (`SR_GMAIL_SELLER`: dany.savexp@ → Daniela, savannah.explorers@ → Roberto) are `to_verify` and that seller's
daily mail is held. Linking (`sr_link_one()`): when several requests share the counterpart (a network such as Promoservice
forwarding from info@promoservice.net), an outside address of the mail (To / Cc too) that belongs to one request only decides.
Reminders: the Hub page (unanswered list, filter by seller, tick the mails) mails the seller the list from the Hub,
reply-to `SALES_RESPONSE_TO`, logged in `sales_response_reminder` (shown as "reminded <date>"); logic `sr_send_reminder()`
(`$confirm` false = preview), no Agent API action (the automatic daily version: `sales_response_seller_alerts`).

### `sales_response_dismiss` (POST, dry-run unless `confirm`)
Mark an unanswered client mail "no reply needed" (24 Oct 2026): the client's last mail only closes the thread
("thanks, I'll update you") — Sales Response sees headers only and cannot tell. Check the thread first (e.g. in Gmail).
Body: `key` (= `unanswered[].key`, `request_id|Y-m-d H:i`), `note` (optional, why), `undo` (true = take the mark away;
then `key` from `dismissed[]`), `confirm`. The marked wait leaves the unanswered list, the daily alert, the reminders and
the KPIs; a newer client mail on the same wait brings it back. Table `sales_response_dismissed` (created on first use);
the Hub page has the same button (admin / manager; since 5 Dec 2026 also the seller on their own waits, reason required)
and an Undo list. Logic `sr_dismiss()`.
→ `{ok, key, item, done}`.

### `sales_response_seller_alerts` (GET preview; POST send with `confirm`)
Daily mail to each seller (trial, 5 Dec 2026): sellers `SR_SELLER_ALERTS` (Asia, Agustin, Nuru, Anderson, Daniela;
override `SALES_RESPONSE_SELLER_ALERTS`), each with their own waits > 24h (same as `unanswered[]`, so none older than 30 days) in two groups —
client mails without a reply / new requests with no mail from us (web form, phone). Every row links the request and
`sales_response.php?mark=<key>`, which shows only that client: the seller writes the reason and marks it "no reply needed". No mail when nothing waits or
when the seller is on leave today. From noreply@, reply-to `SALES_RESPONSE_TO`; logged in `sales_response_reminder`
(`sent_by` = `auto`). The 07:xx run sends them only with `SALES_RESPONSE_SELLER_LIVE` true (after the staff notice);
CLI `sales_response_scan.php --sellers` / `--sellers-test` (with `--print` to see them). Logic `sr_seller_alerts()`,
mail `sr_reminder_email(…, 'daily')` (the page reminder uses the same layout).
Params: `names` (array, only these sellers), `test` (every mail to `SALES_RESPONSE_TO`, subject "TEST for <name>", not
logged, leave ignored), `confirm`.
→ `{ok, live, test, sent, failed, names, sellers[] {name, to, n, skipped (nothing waiting | on leave today | held: Gmail … not up to date | …), subject, text, sent}}`.

```bash
curl -sA "$UA" -H "$H" "$U?action=sales_response_status"
curl -sA "$UA" -H "$H" "$U?action=sales_response_status&week=2026-10-12&agent_id=7"
curl -sA "$UA" -H "$H" -X POST "$U?action=sales_response_dismiss" -d '{"key":"1234|2026-10-22 15:45","note":"client said thanks, will update us","confirm":true}'
curl -sA "$UA" -H "$H" "$U?action=sales_response_seller_alerts"
curl -sA "$UA" -H "$H" -X POST "$U?action=sales_response_seller_alerts" -d '{"test":true,"confirm":true}'
```

## Dropbox conflicted copies

A Calc kept open in Excel on one PC while another PC (all on the same Dropbox account) or the Hub saves it leaves a
"conflicted copy" next to the original: `X (Savannah Explorers's conflicted copy 2026-10-22).xlsx`,
`X (Copia in conflitto di … 2026-10-16).xlsx`, ` 1` added for a second one the same day. Since 25 Oct 2026
`modules/leads/ck_cron.php` (the existing CK cron-job.org job, every 30 min, after its reply; or the standalone
`modules/leads/conflicts_cron.php?token=…`; works only 01:00–07:00 EAT, each call goes on
where the last stopped until the night is done; token `DBX_CONFLICTS_CRON_TOKEN`, else `MEMO_CRON_TOKEN`) checks every
copy in `/001_Safari` (sub-folders `old/` and top-level folders that are not bookings — `00_2025` / `2022` archives, `99_office` — left out; found by Dropbox search, then
only those folders listed — the full tree is 56,000 files) against its original and the original's Dropbox version
history, cell by cell (formula text, every sheet; revisions Dropbox no longer serves are skipped). Logic `modules/leads/includes/dbx_conflict_service.php`, tables
`dbx_conflicts` / `dbx_conflict_meta` (created on first use), page `modules/leads/dropbox_conflicts.php`.

- Resolved by the Hub — the copy goes to the Dropbox trash (restorable from Deleted files), a timeline event on the
  request: `identical`, `old_version` (= an earlier revision of the original), `already_in` (its changes are already
  in the original), `merged` (copy and original changed different cells: the copy's cells are written into the
  original, `.xlsx` only, at most 40 cells, copy saved in the last 30 days and emptying no cell the original has; the
  rewritten file must read back equal to the original plus those cells, before and after the rev-checked upload, else
  nothing is uploaded). `lone_copy` (7 Dec 2026): no original next to the copy (moved to `old/` or deleted) and no
  other Excel of the same program number (`01_…`) in the folder → the copy is renamed to the original name
  (rev-checked, `action` renamed, `detail.renamed_to`), not trashed.
- For a person: `conflict` (`reason`: same cells changed in both, sheets added / removed, copy empties cells, too many
  cells, copy older than 30 days, not `.xlsx`, rewrite would change other cells), `no_original` (only when another
  Excel of the same program number is in the folder: original renamed?), `not_excel`,
  `no_history`, `error`. Trip end: CK tracker, else the folder name (`END16AUG2025`).
- Owner = the booking's CK owner (`ck_owners_resolve()`, the seller in the folder tag; not matched → rdesibi). Live
  nights only: one memo per owner and booking on the Memo Board (`source` dropbox, `ext_key` dbxc:…, rewritten each
  night, closed when the copies are gone) and one email per owner with the new copies to fix and what the Hub resolved
  on their bookings. Trips ended more than 7 days ago are ignored: not analysed, not resolved, not listed (their rows
  are deleted on the next run).
- **`DBX_CONFLICTS_LIVE`** (server config, `includes/config.php`): until true the nightly run only analyses (nothing
  moved, written, memoed or mailed; merges are built and read back but not uploaded) and the page shows what it would do.

### `dropbox_conflicts` (GET)
Params: `owner_user_id` (only that owner's), `days` (closed ones, default 30).
→ `live`, `last_run {at, live, conflicts, checked, left, gone, past, outcomes, errors[], notified}`, `last_done` (date),
`open[]` and `closed[]` `{id, path, file, original, folder, request_id, owner, owner_user_id, trip_end, saved_at, outcome,
outcome_label, auto (resolved by the Hub when live), status (open | resolved | gone = fixed by hand), action (trashed |
merged), reason, error, base_saved, original_saved (when the original was saved, EAT), n_cells (cells the copy changed
that the original does not have — the count the automatic rules use), n_cells_original (`conflict` only: cells only the
original changed, kept as they are; null on rows analysed before 19 Nov 2026), hint (rows for a person only, e.g.
"Original is newer (saved 2h19 later) and also changed 6 cells → the copy is probably outdated"; "⚠ N cells with a date
stored as text"), cells[] {cell ("2pax!J20"), side (copy | both = changed in both to different values | original = only
the original changed it, kept), base, original, copy, both (= side both), text_date (files where the value is a date
stored as text: "base" / "original" / "copy") — copy-side cells first, then original-side ones, at most 40 of each;
cells with a date format shown as `2026-12-22`, never the Excel serial; passport numbers never stored: "(hidden)" below a
PASSPORT header, "[hidden]" for a document-like token in other text}, first_seen_at, checked_at, resolved_at, mailed_at,
dropbox_url}`.

### `dropbox_conflicts_run` (POST, dry-run unless `confirm`)
Check now, `budget` seconds (default 120, max 240; `left` > 0 = call again). Dry run: analysis only. `confirm`: also
resolves what is safe (trash / merge), even before `DBX_CONFLICTS_LIVE`; memos and mails stay with the nightly run.
→ `{ok, live, conflicts, checked, left, gone, past (copies of past trips skipped), outcomes {outcome: n}, errors[], done}`.

```bash
curl -sA "$UA" -H "$H" "$U?action=dropbox_conflicts"
curl -sA "$UA" -H "$H" -X POST "$U?action=dropbox_conflicts_run" -d '{"budget":120}'
```

### `drafts_cleanup` (POST, dry-run unless `confirm`)
Draft mails out of the booking folders' `mails/` into `old/` (Roberto, 12 Nov 2026: `mails/` = real mails only — received,
sent, supplier proofs; Cowork's draft copies go to `old/`). Logic `modules/leads/includes/drafts_service.php`; same code as
BackOffice → "✉ Drafts out of mails/" (`modules/leads/drafts_cleanup.php`, admin).
A file is a **draft** only if it is `.eml` **and** its header block (before the first empty line, first 64 KB read with a
Range request — bodies are never read) has `X-Unsent: 1` (case-insensitive, spaces tolerated). Never decided by the name;
other files are never touched; nothing is deleted.
Params: `scope` `safari` (`/001_Safari`, its `00_YYYY` / `00_CANCELED` containers included) | `requests` (`/<last year>`,
`/<this year>`, `/<next year>`) | `all` (default); or `request_id` (that booking's folder only); `limit_folders` (default: as many
as fit in ~100 s), `offset`. Group folders: their member sub-folders' `mails/` too.
Dry run → `{folders_total, offset, next_offset (null = scope done — else call again with it), folders_scanned,
folders_with_mails, drafts_found, folders_affected, unreadable, results[] {folder, request_id, drafts[], kept[], unreadable[]?}, errors[]}`.
A header that cannot be read (Dropbox busy) is read again once; still not → `unreadable` (left in `mails/`, never counted as kept
or moved): run the same offset again later.
`confirm` → the drafts move to `<folder>/old/<same name>` (`old/` created if missing; a name already there gets "(2)", "(3)"…),
`moved`, `results[].moves[] {from, to, result}`; a timeline note on the linked request ("N draft mails moved from mails/ to old/").
Readers ignore drafts: the Booking follow-up "Set expiry" proof list hides them, `followup_update` refuses a draft as
`expiry_override_proof`, and `staff_mail_save_eml` / "Save as proof" refuse to write a draft into `mails/`.
Real case (12 Nov 2026): REMCO1108 (request 2882) — 9 drafts, `2026-10-22_Uzuri_P247-P248 extension to 30-11.eml` kept.

```bash
curl -sA "$UA" -H "$H" -X POST "$U?action=drafts_cleanup" -d '{"request_id":2882}'                    # dry run, one booking
curl -sA "$UA" -H "$H" -X POST "$U?action=drafts_cleanup" -d '{"request_id":2882,"confirm":true}'
curl -sA "$UA" -H "$H" -X POST "$U?action=drafts_cleanup" -d '{"scope":"all","offset":0}'            # dry run; repeat with next_offset
```

## Server files to Dropbox

Large files of the BlueHost account (zipped mailboxes of people who left) copied from the server straight to Dropbox, without
passing through an office PC (13 Dec 2026). Logic `modules/leads/includes/server_upload_service.php`, table
`dropbox_upload_jobs` (created on first use), worker `modules/leads/cron_booking_gate.php` (the existing every-minute
cron-job.org job, after its reply and after the booking gate).

- **Source**: only files below `/home4/savannp5/mail-backup-*`, given relative to the home (`mail-backup-2026-12/micky.zip`);
  `..`, absolute paths and symlinks are refused. Other folders: `SERVER_FILE_BASES` (array of patterns) in `includes/config.php`.
- **Destination**: only below `/Archive/` (`SERVER_FILE_DBX_ROOTS`, array). Missing folders are created by the upload.
- One job per file: `queued` → `uploading` → `verifying` → `done` | `failed`. The worker sends pieces of 32 MB for about 40 s per
  run and goes on from the saved offset at the next one; one worker and one file at a time.
- `done` only when size **and** `content_hash` in Dropbox match the bytes read on the server.
- `failed` (start it again with a new call): the server file changed during the copy, a file with that name appeared in
  Dropbox, no space, 20 temporary errors in a row (network, 429 — `Retry-After` respected —, 5xx), session lost 3 times.
- **Memo** for Roberto, one per day (`ext_key` `server-to-dropbox-<date>`): written when all files of a call are finished, or as soon
  as one fails.

### `server_file_to_dropbox` (POST, dry-run unless `confirm`)
Params: `files[]` **or** `dir` + `pattern` (`*.zip`, that folder only); `dest_folder`*; `overwrite` (default false);
`delete_source_after_verify` (default false: deletes the server file, for good, once the copy is verified). At most 50 files.
→ `files[]` `{file, ok, size, mtime, dest_path, dest_exists, dest_size, chunks, code?, error?}`, `n_ok`, `n_refused`, `total_bytes`;
with `confirm` also `job_ids[]`. A file with a problem (`code` 400 / 403 / 404, 409 = already in Dropbox or being copied) does not
stop the others; HTTP error only when none can be copied.

### `server_file_to_dropbox_status` (GET)
Params: `job_id`, or nothing = the last `limit` (30) jobs, newest first.
→ `jobs[]` `{job_id, status, file, dropbox_path, bytes_sent, bytes_total, percent, dropbox_size, content_hash, content_hash_match
(null until checked), error, errors_in_a_row, retry_at, restarts, overwrite, delete_source_after_verify, source_deleted_at,
created_by, created_at, updated_at, finished_at}`. `error` on a job not failed = the last temporary problem.

### `server_file_delete` (POST, dry-run unless `confirm`)
Deletes the server copy of `done` jobs: `job_ids[]`*. **For good, there is no trash on the server.** Checked again at that moment:
same size and date on the server, same size and hash in Dropbox; otherwise the file stays (`error` says why).
→ `files[]` `{job_id, file, size, dropbox_path, ok, deleted, error?}`.

```bash
curl -sA "$UA" -H "$H" -X POST "$U?action=server_file_to_dropbox" -d '{"dir":"mail-backup-2026-12","pattern":"*.zip","dest_folder":"/Archive/Mail-ex-staff/2026-12"}'   # dry run
curl -sA "$UA" -H "$H" -X POST "$U?action=server_file_to_dropbox" -d '{"files":["mail-backup-2026-12/front-office.zip"],"dest_folder":"/Archive/Mail-ex-staff/2026-12","confirm":true}'
curl -sA "$UA" -H "$H" "$U?action=server_file_to_dropbox_status"
curl -sA "$UA" -H "$H" -X POST "$U?action=server_file_delete" -d '{"job_ids":[1]}'   # dry run
```

## Pre-departure travel info

The mail sent before the trip, also from Leads → Booked "✈ Travel info" (1 Nov 2026): Jambo PDF, map of the northern Tanzania
parks (PDF, only with `tz`; 22 Dec 2026), safari & trekking guide (smartphone + PC PDF, only `it` with `tz`), passport, Tanzania visa
(visa.immigration.go.tz) / Kenya eTA, NIC / ZIC (+ insurance PDF) / Kenya health insurance, Ebola health form
(afyamsafiri.moh.go.tz, Zanzibar healthtravelznz.mohz.go.tz), own travel insurance with evacuation, Zanzibar hotel tax.
Logic `modules/leads/includes/predeparture_service.php`. Languages `it | en | fr | es`; countries `tz` (mainland Tanzania),
`znz` (Zanzibar), `ke` (Kenya) — only those items go in. Defaults: language and country of the linked itinerary
(`iti_programs.lead_request_id`) — countries from its days (night lodge / destination: Kenya by the destination's country or a
Kenya place name, Zanzibar by name or lodge coordinates, else mainland) — else words in the folder / request type (Zanzibar,
beach, Kenya, Masai Mara, Serengeti…), language `it` — a guess: check `countries` before sending. A mail counts as sent
when a `request_notes` email starts with the subject prefix (`Informazioni di viaggio`, `Travel information`,
`Informations de voyage`, `Información para el viaje`).
**Agency or direct** (1 Dec 2026, `predep_recipient()`): a `-Drct` folder tag = direct → to the request email, "Dear <customer>".
Otherwise agency → written to the consultant "for your clients <customer> (travelling on …)", ready to forward; to the request
email, else the request's agency contact / primary contact / agency email; the greeting names the contact whose address it goes to.

**Automatic send** (1 Dec 2026, `predeparture_cron.php` from cron-job.org, once a day after 07:00 EAT): trips arriving in
21–30 days without travel info are decided once each (table `predep_auto`). Sent automatically from the seller's address when
everything is sure — linked ITI program in `it` / `en` with a display language, countries from its days (no day without lodge /
destination except the last; no Zanzibar / Kenya in the folder words that the days lack), a recipient, a seller with a Hub
user, a private booking not `_PROGRESS` / `_PROVISIONAL`. Otherwise the case goes to Roberto's list — one memo "Travel info to
decide" (ext_key `predep-todo`, rewritten every run; the sellers get nothing) with reasons and proposed language / countries /
recipient; arrivals under 21 days (late bookings) too. A case leaves the list once its mail is logged as sent (Booked → ✈
Travel info or `predeparture_email`), when dismissed (`predeparture_dismiss`) or once the trip has started. Agencies with
`predep_auto_off` (they send their own documents) are skipped. Test mode until `PREDEP_AUTO_LIVE` in includes/config.php:
nothing sent, a daily memo for Roberto lists what would happen (ext_key `predep-auto-shadow`).

### `predeparture_list` (GET)
Booked requests (Booked / Paid / Balance / Deposit, not cancelled) arriving from today to today + `days` (default 30,
max 120), arrival order; `only_unsent` drops those already sent.
→ `{days, count, requests[] {…request, arrival, email, travel_info_sent (datetime | null), defaults {lang, countries[],
program_id, lang_from (iti | default), countries_from (days | words), words[], days_known, days_unknown}}}`.

### `predeparture_email` (POST, dry-run unless `confirm`)
`request_id`; optional `lang`, `countries` (array or "tz,znz"), `audience` (`agency | direct`, default from the folder tag),
`greeting_name` ("" = no name), `to` (array or comma list; default `predep_recipient()`), `subject`, `body` (HTML, replaces
the built one). Sent from the Hub as the request's agent (From / Reply-To / signature, BCC to the agent), logged in
`request_notes` (the Booked page shows ✓).
→ `{dry_run, request, lang, countries, audience, greeting_name, arrival, travel_info_sent, email {from, to[], subject, body}}`;
409 when the agent has no Hub user with an email or the send fails.

### `predeparture_auto_status` (GET)
What the daily run would decide now for each trip in the 30-day window without travel info, and the decisions logged in the
last `days` (default 30). → `{live, window_days [21, 30], last_run, due[] {request_id, customer_name, folder, arrival, days,
action (send | review | skip), reasons[], audience, lang, countries[], to[], greeting_name, from, already_decided}, log[]}`
(`log[].outcome`: sent | review | dismissed | skipped; test mode would_send | would_review | would_skip; `closed_at` set =
left Roberto's list).

### `predeparture_dismiss` (POST, dry-run unless `confirm`)
`request_id`, `reason` (required): a case of Roberto's list needs no mail from the Hub (sent outside it, not needed).
→ `{dismissed, open}` (cases left); 404 when the request is not in the list.

### `predeparture_auto_run` (POST, dry-run unless `confirm`)
Dry run = `due[]` as above. `"confirm": true` runs the daily decision now (same as the cron, also on a day it already ran;
decisions already taken are not repeated) — sends only with `PREDEP_AUTO_LIVE`. → `{result}` (one log line).

`update_agency` takes `predep_auto_off` (true = the agency sends its own travel info); `list_agencies` returns it.

```bash
curl -sA "$UA" -H "$H" "$U?action=predeparture_list&only_unsent=1"
curl -sA "$UA" -H "$H" -X POST "$U?action=predeparture_email" -d '{"request_id":123,"lang":"it","countries":["tz","znz"]}'
curl -sA "$UA" -H "$H" "$U?action=predeparture_auto_status"
curl -sA "$UA" -H "$H" -X POST "$U?action=update_agency" -d '{"agency_id":12,"predep_auto_off":true,"confirm":true}'
```

## Request timeline

A running history and a short "where are we" summary for each request, so a new session can pick
up a practice that started weeks earlier in another chat. Staff see the same thing in the Hub
(request page → 🕓 Timeline; requests list → Last activity). Logic: `modules/leads/includes/timeline_service.php`
(tables created on first use, or run `migrations/065_request_timeline.sql`).

- **Events** (`request_timeline`): append-only. Authors are `claude` (these actions), `user` (Hub page) or
  `system` (automatic, below). An event can be hidden (soft delete), not deleted. The older Notes of the
  request page (and template emails logged there) are merged in the list as read-only rows with
  `source: "notes"` and an id like `"n123"`.
- **Summary** (`request_summary`): one text per request, max 1500 characters, with `next_step` and
  `waiting_on` (`client` | `agency` | `supplier` | `us`). Each save keeps the previous text as a
  `note` event "Summary updated — previous version".
- `session_url` must start with `https://claude.ai/`. A passport-like number next to "passport /
  passaporto" gives a warning in `warnings[]` (not a block). Never write passport numbers.

`event_type`: `note`, `client_request`, `quote_sent`, `program_update`, `calc_update`, `mail_sent`,
`mail_received`, `call`, `confirmation`, `invoice`, `payment`, `supplier`, `status_change`, `folder_relinked`
(system: folder moved outside the Hub and re-linked by its id), `issue`.

`refs` (all optional, shown as links in the Hub): `program_id`, `program_version`, `calc_file`, `invoice_id`,
`invoice_number`, `payment_id`, `mail_message_id`, `mail_box`, `memo_ext_key`, `price_total`, `currency`,
`dropbox_path`.

**Automatic events** (`author_type: system`, `source: auto`, only on real writes, never dry-runs; the
same request + type + title within 60 s is logged once; a logging error never fails the action):

| Trigger (Hub page or API) | Event |
|---|---|
| `create_request` / New Request | `client_request` "Request received" (first 500 chars of the initial request) |
| `import_group_folder` (also via `move_group_folder`) / Import Group Folder | `confirmation` "Group folder imported" (folder, status, pax, value; `refs.dropbox_path`) |
| `copy_program` / Copy programs | `program_update` "Copied program …" |
| `fill_calc` with confirm | `calc_update` (+ `refs.calc_file`, `price_total`) |
| `iti_create_personal`, "Create from sample" on a request, `iti_final_from_calc` / Final program page, `iti_publish`, `iti_document` / `iti_vouchers` saved to Dropbox | `program_update` (+ `refs.program_id`) |
| `confirm_booking` / Confirm Safari | `confirmation` "Booking confirmed — <folder>" |
| `rollback_booking` / Rollback | `status_change` "Confirmation rolled back" |
| `send_booking_email` / BackOffice booking email | `mail_sent` |
| `send_invoice_email` / invoice page Send by email | `mail_sent` "Invoice <number> sent by email" (`refs.invoice_id`) |
| `create_invoice`, `update_invoice`, `import_zoho_invoice`, `cancel_invoice` / `restore_invoice` and the invoice page Cancel / Restore (request invoices) | `invoice` ("Invoice <number> — cancelled: <reason>", `refs.reason`) |
| `add_invoice_payment`, `cancel_invoice_payment` (and the invoice page) | `payment` |
| `update_folder_status` / Update Folder, BackOffice status change, request status change | `status_change` |
| `update_request` with a new `start_date` | `status_change` "Start date changed: <from> → <to>" |
| Any folder reader finding the folder moved / renamed outside the Hub (by its Dropbox id), `archive_cancelled` | `folder_relinked` "Folder auto-relinked" / "Folder archived (cancelled)" (`auto-relinked: <old> → <new>`, `refs.dropbox_path`) |

### `timeline_list` (GET)
`request_id`*, `limit` (default 50, ≤ 500), `since` (`YYYY-MM-DD[ HH:MM]`), `types` (comma list),
`include_hidden=1`, `include_notes=0` (leave out the older Notes). → `request`, `summary`, `events[]`
newest first `{id, event_at, event_type, title, body, next_step, author_type, author, triggered_by, source,
session_url, refs, pinned, hidden}`.

### `timeline_add` (POST)
`request_id`*, `event_type`*, `title`* (≤ 200), `body`, `next_step`, `event_at` (default now, EAT; can be in
the past), `session_url`, `refs` {…}, `pinned`, `source: "cowork"` (else `api`). **Written directly — no
confirm** (append-only, can be hidden). → `event_id`, `event`, `warnings[]`.

### `timeline_update` (POST)
`event_id`*, any of `title`, `body`, `next_step`, `event_at`, `session_url`, `refs`, `pinned`, `hidden`.
System events: only `pinned` / `hidden`. Preview (`changes`) unless `"confirm": true`.

### `summary_set` (POST)
`request_id`*, `summary`* (≤ 1500), `next_step`, `waiting_on`, `session_url`, `source: "cowork"`.
Preview with `previous` and `new` unless `"confirm": true`; then → `summary`, `previous_kept_as_note`.

### `request_resume` (GET)
`request_id`, or `q` (name / folder / email, as `find_requests`; several matches → 409 with
`candidates[]`). Everything needed to pick up a practice:
`request` `{id, customer_name, email, agency, agent, status, payment_status, period, pax, value_usd,
destination, folder, group_folder, dropbox_path, dropbox_id, folder_link, date_received, confirmation_date, start_date,
initial_request}` — the folder is healed first if it moved outside the Hub; `folder_link` `{state, relinked_from,
warnings[], error}` (null when Dropbox was not asked),
`summary`, `events[]` (last 20, pinned first, Notes merged), `programs[]` `{program_id, title, type, stage,
language, status, updated_at, public_link}`, `calc_files[]` (`*_Calc*.xlsx` in the folder; null without a
folder), `invoices[]` `{invoice_number, total, amount_paid, balance_due, status, …}`, `memos[]`
`{ext_key, title, status, waiting_on, due_date}`, `client_history[]` (other requests with the same email —
or, without email, the same customer name — any year / agency), `last_activity_at`.

```bash
curl -sH "$H" "$U?action=request_resume&q=Rossi"
curl -sH "$H" -X POST "$U?action=timeline_add" -d '{"request_id":2958,"event_type":"quote_sent","title":"Quote v2 sent — USD 6,450","body":"DumaShort 7n + Zanzibar 4n","refs":{"program_id":412,"price_total":6450,"currency":"USD"},"session_url":"https://claude.ai/chat/…","source":"cowork"}'
curl -sH "$H" -X POST "$U?action=summary_set" -d '{"request_id":2958,"summary":"Quote v2 sent 6 Oct …","next_step":"Send v3 with Manyara","waiting_on":"us"}'   # preview; add "confirm":true
```
Italian text with accents or "–" can trip the server firewall (406): send the body as `{"b64": "<base64 of the JSON>"}`.

**Backfill (once, optional)**: `php tools/timeline_backfill.php [--months=12] [--confirm]` over SSH seeds the
last 12 months from `requests.notes`, confirmation dates, invoices and payments (dry-run without `--confirm`;
safe to re-run).

## Example — Fiorini (TVT)

```bash
H='X-Agent-Key: <key>'; U='https://hub.savannahexplorers.com/api/agent/index.php'
curl -sH "$H" "$U?action=find_requests&q=Fiorini"
curl -sH "$H" "$U?action=list_agencies&q=TVT"
curl -sH "$H" -X POST "$U?action=create_request" -d '{"customer_name":"Patrizia Fiorini","agency_id":164,"agent":"Roberto","initial_request":"Duma Short + Zanzibar, 2 pax, Jan 2027","pax":2,"destination":"Safari & Beach"}'
curl -sH "$H" -X POST "$U?action=copy_program" -d '{"request_id":2958,"program":"DumaShort"}'
curl -sH "$H" "$U?action=get_rates&program=DumaShort&q=Zanzibar"
curl -sH "$H" -X POST "$U?action=fill_calc" -d @fiorini_calc.json                      # dry-run; add "confirm":true to write
curl -sH "$H" "$U?action=read_calc&request_id=2958"                                     # the Calc as data (read-only)
curl -sH "$H" -X POST "$U?action=confirm_preview" -d '{"request_id":2958,"start":"2027-01-19","mid":"2027-01-22","end":"2027-01-28"}'
curl -sH "$H" -X POST "$U?action=confirm_booking" -d '{"request_id":2958,"start":"2027-01-19","mid":"2027-01-22","end":"2027-01-28","confirm":true}'
curl -sH "$H" -X POST "$U?action=send_booking_email" -d '{"request_id":2958}'                  # dry-run
curl -sH "$H" -X POST "$U?action=send_booking_email" -d '{"request_id":2958,"confirm":true}'
curl -sH "$H" -X POST "$U?action=rollback_booking" -d '{"request_id":2958}'                    # dry-run
curl -sH "$H" -X POST "$U?action=rollback_booking" -d '{"request_id":2958,"confirm":true}'
```

`fiorini_calc.json`:
```json
{"request_id":2958,"pax_sheet":"2PAX","start_date":"2027-01-19","mid_date":"2027-01-22",
 "price_components":[1625,255,70],
 "days":[{"row_offset":3,"label":"Karatu-Manyara-Arusha-znz","flight":"Arusha-Zanzibar",
          "activity":{"amount":60,"desc":"transfer ZNZ airport-Riu Palace"},"hotel":"Riu Palace Nungwi - own arrangement"},
         {"label":"zanzibar","hotel":"Riu Palace Nungwi - own arrangement","repeat":5},
         {"label":"zanzibar-home","activity":{"amount":60,"desc":"transfer Riu Palace-ZNZ airport"}}],
 "guests":[{"name":"Patrizia Fiorini","title":"MRS"},{"name":"Giuseppe Saccone","title":"MR"}],
 "arrival":"ET 815 19 JAN AT 10.40 JRO (ET 737 MXP-ADD 18 JAN)",
 "departure":"ET 812 28 JAN AT 19.10 ZNZ (ET 736 ADD-MXP 29 JAN)"}
```

## Server requirement
`fill_calc` and `get_rates.program` need **PhpSpreadsheet 1.29** in the Hub root `vendor/` — see
`composer.json` (the Hub runs on PHP 8.3 since 28 Sep 2026). `save_invoice_pdf` needs **dompdf**
(same `vendor/`, already used by the invoice email). Everything else, `read_calc` included, works without them.

## Not yet
- MCP server / connector wrapper
