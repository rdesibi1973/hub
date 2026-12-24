# Savannah Explorers Hub — notes for Claude Code

Internal web app of Savannah Explorers (Arusha, Tanzania) and Savannah Holidays Ltd
(Mauritius): requests/CRM, bookings in Dropbox, invoices, itineraries (ITI), operations,
Memo Board. PHP + MySQL on BlueHost, no framework. Owner: Roberto De Sibi.

Full overview: `README.md` (modules, conventions, DB tables). Some README notes are
outdated — this file wins where they disagree (PHP version, local lint).

## Where things are
- `modules/leads/` — requests, BackOffice, payments, CK, pricing, **Agent API** (`agent_api.php`,
  entry `api/agent/index.php`). Shared logic in `modules/leads/includes/`
  (`booking_service.php`, `calc_service.php`, `folder_parser.php`, `grp_status.php`, `ck_lib.php`,
  `ck_pipeline.php` = CK tracker stage / deadlines / `_CK` block over the Booking follow-up lines).
- `modules/invoices/` — invoices, credit notes. Shared logic: `includes/invoice_service.php`
  (numbering, recalculation, payments, folder status, PDF, import); `config.php` = bootstrap only.
- `modules/memo/` — Memo Board; logic in `memo_lib.php` (follow-ups, next steps, routines).
- **AI buttons of ITI** (logic `modules/iti/includes/iti_ai_service.php`, limits in ITI → Settings → AI): every new AI button calls
  `iti_ai_call()`, which checks the spending limits and records the real cost in `iti_ai_usage`; never a separate connection.
  **Pre-check + Program assistant** (since 23 Nov 2026, trial): `iti_final_precheck()` (no AI) lists on program_final.php what to fix /
  decide / map / check in the Calc; the assistant chat (Sonnet 5.5, `includes/iti_ai_chat_service.php`, endpoint `program_chat.php`,
  panel `assets/program_chat.js`, table `iti_ai_chats`) starts only with nothing to fix, proposes mappings / sample as cards the seller
  confirms (saved through `iti_final_map_text()`, same path as the page), memos Roberto on missing master data; limit per conversation
  `ai_limit_chat`. Transcripts: Settings → AI. Works for quotes in the sales phase too (`iti_final_is_quote()`: request not Booked)
  as for booked trips. Room types required on quotes too (not on a quote priced on several pax sheets); the guests' own
  arrival / departure flights are never required (bought later, also after confirmation).
- **Missing translations** (30 Nov 2026; `modules/iti/includes/iti_translate.php`): most samples have no ES / DE texts; a program
  generated from the Calc, created from a sample or switched to another language fills what it lacks with `iti_translate_fill()`
  (`iti_ai_call()` action `translate`, never throws; the editor shows "Translate missing texts" while some are missing). A new path that
  makes a client program in a chosen language calls it. Source language: `iti_texts_sources()` (not the display language when that is the target).
- **Create Program with AI** (29 Nov 2026; logic `modules/iti/includes/iti_ai_job_service.php`, page `modules/iti/program_ai.php`
  + `assets/program_ai.js`, Agent API `ai_program_*` / `lodge_costs` / `lodge_cost_propose` / `iti_alias_propose`, migration 090):
  replaces "Create from sample" on the request page. The seller picks a Calc template — or a Calc already in the request folder
  (`spec.base_calc`, `aij_folder_calcs()`, 30 Nov 2026: kept as it is, only the changes done) — + changes (pax with ages, rooms, lodges per
  template day, days to remove / add, activities with day, beach extension); the job (`iti_ai_program_jobs`) is worked by Claude Code on
  Roberto's PC (`tools/ai_program_worker.bat`, Windows task, skill `docs/skills/ai-program.md`): copy_program → fill_calc →
  iti_final_from_calc on the closest sample (never failed for a weak fit, 30 Nov 2026) → days that differ from the Calc / notes
  rewritten with `iti_update_day` in all 5 languages. Questions → `needs_info` + mail, the seller answers on the page. `done` until the seller validates the Calc
  (the seller owns the price). Lodge costs come from `/000_Contracts` into `iti_lodge_costs` (proposed → confirmed by the seller's
  validation → approved / rejected by Roberto on `program_ai.php?queue=1`). The worker maps Calc texts for the booking only, never
  shared aliases. Runs on the Claude Code subscription, not `iti_ai_call()` (not an ITI AI button).
  **Cloud fallback** (5 Dec 2026): no PC free + a job waiting 5 min → GitHub Actions `ai_program_cloud.yml` / `tools/ai_program_cloud.py`
  runs the same skill ("Cloud mode") on the Anthropic API credits (100 USD / month, shared with the ITI buttons), cap per month
  `AI_PROGRAM_CLOUD_CAP` (default 50; `aij_cloud_gate()`, costs in `iti_ai_cloud_runs`); Dropbox only through Agent API `ai_files`
  (`/000_Contracts` read only, the working job's Calc get / put by rev). Secrets on GitHub: `HUB_AGENT_KEY`, `ANTHROPIC_API_KEY`.
  Started by the Hub (12 Dec 2026): GitHub's schedule ran only every 8–16 h, so `aij_cloud_dispatch()` (cron_booking_gate.php every minute, ck_cron.php, the
  program_ai.php poll while a job is queued) does `workflow_dispatch` when the gate says go, at most once per 10 min; token
  `AI_PROGRAM_GITHUB_TOKEN` (else `CK_GITHUB_TOKEN`) in includes/config.php, "Actions: read and write" on `rdesibi1973/hub`.
  Both PCs (office + home) have the Windows task "Hub AI Program Worker" (every minute, priority 5 = normal:
  at the default 7 a busy PC starved it, 22 Dec 2026). A PC busy on a job does not check the queue: a second job goes to the cloud after 5 min.
  "Use per seller" table on the queue page / Agent API `ai_program_usage` (`aij_usage_by_seller()`).
  **Partner trips** (8 Dec 2026; Kenya with BTG: one partner runs everything): the form's "Trip run by a partner" asks the
  Calc (upload or the one in the folder), the partner's program and its price — BTG writes it in the mail, not in program or invoice:
  mail file or pasted text, or an invoice (all → `partner/`) (`aij_partner_uploads()` / `aij_partner_store()`, `spec.partner`,
  `ai_files` area `partner`, skill §P). The partner's total sits on the trip row above Totals (H + I, read as `trip_item`), never on a
  day row. Price to the client ≥ partner's net + 18 % (`AIJ_PARTNER_MIN_MARKUP`, total and per person), else the worker asks the seller.
  Sellers' guide IT / EN: `modules/iti/program_ai_help.php` ("?" next to the button, link on program_ai.php; 1 Dec 2026) —
  static text, change it when the form, the statuses or the seller mails change.
- **Lodge photos by kind** (3 Dec 2026; `modules/iti/includes/iti_photos.php`): `iti_lodges.photo_kinds` = `{photo URL: room|bathroom|exterior|common|other}`,
  set on ITI → Lodges or `iti_lodge_photos` `kinds`; column added by `iti_photos_schema()`. The client documents read `lodge_gallery`
  (`iti_photos_for_doc()`: main, room, bathroom, rest), web + PDF + Word. A new writer of `iti_lodges.photos` keeps the kinds.
- **Vouchers / meals / flights of a program** (1 Dec 2026; `modules/iti/includes/voucher_program.php`, Agent API `iti_vouchers`):
  meal basis of a night = `iti_night_basis()` (iti_functions.php; also the documents' stays summary) — never from the check-in day's
  flags alone. Transfers are catalogue routes: a new path that writes day transfers from a route uses `{route: id}`
  (`iti_transfers_replace()`), and a client copy of a sample links free texts with `iti_tr_link_free_texts()` (done in
  `iti_duplicate_program()`). Guests' international flights = `iti_program_booking.arrival_details` / `departure_details`, read with
  `iti_if_program()` (`includes/iti_intl_flights.php`; vouchers, `iti_doc_data()` ✈ lines, `iti_program`, `iti_update_program`).
  Header line "Zanzibar, Dar es Salaam & Pemba transfers" only when `iti_voucher_beach_contact_needed()`; numbers from ITI settings
  (`voucher_contacts()`). No master voucher (dropped by Roberto, 1 Dec 2026): agencies get the final program + the vouchers.
- **Start / end airport of the itinerary map** (17 Dec 2026; `modules/iti/includes/iti_map_airports.php`, used by `iti_day_airport()`):
  catalogue transfer = its route's destination; free text = its first / last place, in 5 languages ("Arusha" / "Manyara" alone are
  never the airport); a flight that goes on from there moves the pin. Two alternatives ("JRO o di Arusha") = one pin, both in the
  legend. Test: `tools/tests/iti_map_airport_test.php`.
- **Confirmed program of a request** (2 Dec 2026; logic `modules/iti/includes/iti_confirmed_service.php`, Agent API
  `iti_confirmed_program`): `iti_programs.status = 'confirmed'`, at most one per request (`iti_conf_set()` unmarks the others).
  Request page "Itineraries shortcut" lists confirmed → active → older versions / cancelled, with kind / Calc / date; "☆ Confirmed"
  marks it. Set at booking by `iti_conf_auto()` (Confirm Safari: chosen in the panel / `program_id`, else the only final, else the
  only program; group import too); a regenerated final keeps the mark. Header of the request page: "★ CONFIRMED PROGRAM" link.
  **One program per number + programme** (Roberto, 2 / 4 Dec 2026): program number = its Calc's `01_` / `02_` (`iti_conf_number()`; a
  final's Ref. is renumbered to its Calc); versions = same `iti_conf_key()` (`01|dumashort`; `01_…_Pumba` is an alternative, not a
  version), at most one active per key per request (`iti_conf_plan()` / `iti_conf_heal_superseded()`: confirmed, else
  newest from a Calc, else newest; the rest older versions; undo by hand `iti_conf_restore()`). A new path that creates / links / renumbers a client program
  calls `iti_conf_after_change()`. A new reader of "the program of the booking" prefers it;
  a new path that books a request calls `iti_conf_auto()`.
- **Program T&C** (logic `modules/iti/includes/iti_terms.php`; 30 Nov 2026): standard versions (STANDARD DIRECT / AGENTS) + an agency's
  own (`agencies.iti_terms_id`, migration 091, e.g. YEADIMTRAVEL AGENTS 20 % deposit) chosen by `iti_terms_for_request()`; a new path
  that creates / links a client program calls `iti_terms_apply()`. Country versions (8 Dec 2026): a name with KENYA (`iti_terms_country_of_name()`)
  is used only for a program of that country (`iti_terms_program_country()`), also before the agency's own; never the default elsewhere. Dedicated T&C of one program: `iti_terms_override_save()` / `_remove()`
  (editor box + Agent API `iti_terms_override`); Agent API `iti_terms_list`, `iti_terms_save`, `iti_update_program terms_id`.
- **Beach locality** (22 Dec 2026; `modules/iti/includes/iti_locality.php`): Zanzibar lodges share one destination, the village (Kiwengwa,
  Nungwi) is free text in day titles / subtitle. Lodge → `iti_lodges.locality` (ITI → Lodges), else read from its texts (`iti_loc_of()`).
  A path that changes a night's lodge calls `iti_loc_sync()` (editor, `iti_update_day`, `iti_final_generate()`): titles + subtitle in every
  language, narratives only listed to check. Test: `tools/tests/iti_locality_test.php`.
- `modules/iti/` — itinerary builder. `includes/` (root) — config (server-only), auth, db, mail.
  **Shared ITI data** (logic `modules/iti/includes/iti_shared_service.php`, since 16 Nov 2026): aliases, lodges, activities,
  destinations, routes, airlines, imports and samples are changed on the Hub by an admin only (`iti_can_edit_shared()`,
  `iti_sh_guard_post()`); the Agent API acts as Roberto's agent. The staff map a Calc text for their booking only
  (`iti_alias_propose()` → `iti_alias_proposals`, approved in ITI → Aliases or `iti_alias_decide`). Every write to shared
  data is logged with `iti_sh_log()` / `iti_sh_log_row()` (`iti_change_log`, restore in ITI → History): a new writer does the same.
  **Sample of a final program** (`includes/iti_final.php` `iti_final_pick_sample()`): chosen from the Calc CONTENT (nights /
  lodges vs each sample's days), not the file name; the Calc code tag (`hub_program_code` + extra codes in `iti_sample_codes`,
  one code → one sample, set by an admin only) is a tie-break and the prices source. Sellers / Agent API override for one
  booking only (`sample_id`); no sample close enough → memo to Roberto.
  **Start of the day** (24 Dec 2026): `iti_final_check_starts()` / `iti_final_match_sample()` compare each day's start with last night's lodge
  (`iti_final_lodge_spot()`: Serengeti north / centre / Ndutu by coordinates). An added or rewritten day (`start_clash`) uses `use_route`, never the alias's
  route directly. Orangi AI / FB from the price: `iti_final_orangi_meal()`, limits in `ITI_FINAL_ORANGI`. Test: `tools/tests/iti_final_start_test.php`.
  **Trekking** (since 21 Nov 2026): `safari_type` `trekking` (labels in `iti_safari_labels()`), standard rows by
  `iti_standard_inclusions.program_kind` (`ALL` / `safari` / `trekking`, `iti_trek_kinds()`); a path that sets or changes a
  programme's type to / from trekking calls `iti_trek_sync_inclusions()`. Lodge types `hut` / `campsite` have no category.
  `iti_programs.cover_photo` overrides the automatic cover (`iti_doc_day_photos()` / `iti_mag_cover()`).
- `modules/operations/` — movements, Medivac, lunch boxes, **Booking follow-up** (`booking_followup.php`; logic
  `includes/followup_service.php` + `followup_classify.php`, shared with the Agent API `followup_*` and
  `tools/followup_local_scan.php`, which reads the supplier PDFs on the office PC because BlueHost cannot).
  **`_PROVISIONAL` folders** (24 Nov 2026, private or group: no room list yet): follow-up keeps only rooms count, supplier holds /
  expiry, group and manual lines, gate holds only (`followup_prov_keeps()`); never `_CK` (`ck_pipeline_block()`, `CK_FOLDER_PROVISIONAL_MSG`).
  **`_PROGRESS` folders** (25 Nov 2026): only supplier / ticket / group / manual lines and gate lines of a refused status change
  (`followup_progress_keeps()`); the gate checks the folder when it leaves `_PROGRESS`.
  **Shorter list** (25 Nov 2026): a line closed by staff stays closed for every check until the finding changes (`followup_same_finding()`);
  one "provisional" line per supplier document (`followup_doc_id()`); `FU_PROV_UNTIL_PAID` (Heart and Soul) = provisional without expiry is no line;
  group Orangi "rooms still provisional" / SafariCheck "GRP unsold rooms" are no line before arrival − 60 days (`followup_group_rooms_wait()`).
- **Movement extractor** (Operations → Calc → arrivals / departures; one copy `modules/operations/movement_extractor.js`,
  loaded by `operations/index.php` and `leads/index.php`; 21 Dec 2026): main arrival / departure date = the date in the
  flight text of the line landing at / leaving from a safari airport (`22DEC`, `22/12`; year from the Calc days), not the
  first / last Calc day — kept with a red note when it differs, Calc day + hint when the text has none. Each "N pax"
  sub-group keeps its own lines (a flight on the label line is its flight line). `ops_movements` checks a night-shift
  time (00:00–06:00) against the flight date exactly (`ops_move_date_check()`). Tests: `tools/tests/ops_movement_date_test.php`,
  `tools/tests/movement_extractor_test.html` (served over http, launch.json `movement-extractor-test`).
  A sub-group with no flight line in RECAP reads the tab named after that client (`mxOwnTabLines()`), never another group's
  lines; none → no time + "flight missing in Calc". Flight numbers only with a known airline code (`OPS_AIRLINES` /
  `MX_AIRLINES`, same list in both files). **Night confirmation** (21 Dec 2026, `modules/operations/night_confirm.js`):
  every arrival / departure saved at 00:00–06:00 shows a dialog (flight date, night the driver goes, Calc text; one dialog
  for a batch); `api/save_movement.php` refuses it without `night_confirmed=1` and stores `night_confirmed_by` / `_at`
  (migration 096 / `ops_movements_schema()`). A new path that saves a movement goes through `mxSaveMovement()` or the
  same check. Test: `tools/tests/night_confirm_test.html`.
- **Jeep demand** (`modules/operations/jeep_demand.php`, endpoint `api/jeep_demand.php`; logic `includes/jeep_service.php`, shared
  with the Agent API `jeep_demand` / `jeep_demand_day` / `jeep_demand_scan`; since 22 Nov 2026): jeeps per day = Calc JEEP ÷ Cost per
  Jeep, per `/001_Safari` folder (+ `00_YYYY` archives) in `ops_jeep_scan` / `ops_jeep_days` (keyed by Dropbox id; migration 087).
  Kept current by `ck_cron.php` (≤ 60 s per run). Reading rules = the Cowork prototype (`/Exchange/JeepUtilization/`); a change to
  them bumps `JEEP_READER_VERSION`. Phase 2 (fleet, guide assignment) not built.
- **Booking mail** (`modules/operations/booking_mail.php`, `booking_mail_cron.php` from cron-job.org; logic `includes/booking_mail_service.php`,
  `includes/passport_service.php`): headers of glady@ / operations@ crossed with the follow-up (own table, Sales Response untouched); admin opens
  one thread with a logged reason and replies from the same mailbox; passports → `passports/` + Calc after a person confirms. Off until
  `BOOKING_MAIL_LIVE`, which goes on only after the staff notice (`docs/STAFF_NOTICE_MAIL.md`). From the Agent API, mails are read
  with the `staff_mail_*` actions below (the Booking mail page actions themselves are not exposed; the reply is, as `staff_mail_reply`).
- **Staff mail** (Agent API `staff_mail_mailboxes` / `_search` / `_get` / `_attachment` / `_save_eml` (→ booking `mails/`) / `_reply`; logic `includes/staff_mail_service.php`, reusing the
  MIME parsing of `booking_mail_service.php`): any mailbox @savannahexplorers.com, straight from the Maildir, **read-only** (files never
  renamed or moved: mails stay unread; no move / delete). Only send: `staff_mail_reply` (`sm_reply()`), in the thread, from glady@ /
  operations@ only (their passwords in config.php), needs `BOOKING_MAIL_LIVE`, dry-run unless confirm. `_get` / `_attachment` need a `reason`, logged in `mail_access_log` +
  `agent_audit_log` (no bodies). Passport numbers masked, passport-named attachments withheld. Off with `STAFF_MAIL_API` false.
- `modules/security/` — mail security scan (`mail_scan.php`, CLI on cPanel cron, or `mail_scan_cron.php` from cron-job.org; logic
  `includes/mail_security_service.php`, shared with the Agent API `mail_security_status`).
- **Sales Response** (`modules/leads/sales_response.php`, CLI `sales_response_scan.php` on cPanel cron or `sales_response_cron.php` from cron-job.org; logic
  `includes/sales_response_service.php`, shared with the Agent API `sales_response_status`): seller reply times from
  Maildir **headers only** — never store or show mail bodies. **Daily seller mail** (5 Dec 2026, trial; `sr_seller_alerts()`, Agent API
  `sales_response_seller_alerts`): 07:00 EAT to Asia / Agustin / Nuru / Anderson / Daniela (`SR_SELLER_ALERTS`) with their own waits
  (held while the seller's office Gmail is not up to date — `sr_gmail_status()`, `last_scan.gmail`, 7 Dec 2026; a Gmail problem never
  shows as "ok" and no longer fails the run)
  of the last 30 days (`SR_WAIT_MAX_DAYS`: older ones are off every list and mail, for all sellers, 13 Dec 2026; KPIs keep them),
  links to `sales_response.php?mark=<key>` = only that client, where the seller marks "no reply needed" (own waits, reason required).
  Replies from a phone have no thread headers: linked by same subject + address (`sr_conv_key()`). A later mail of ours to the same person, on any subject, takes a wait off the lists,
  not out of the KPIs (`sr_last_mail_to()`, 13 Dec 2026). Off until
  `SALES_RESPONSE_SELLER_LIVE`, which goes on only after the staff notice.
- **Dropbox conflicted copies** (`modules/leads/dropbox_conflicts.php`, nightly from `ck_cron.php` after its reply; logic
  `includes/dbx_conflict_service.php`, shared with the Agent API `dropbox_conflicts*`): copies in `/001_Safari` resolved when
  safe (trash / cell merge), else memo + mail to the CK owner. Analysis only until `DBX_CONFLICTS_LIVE`.
- **Server files to Dropbox** (13 Dec 2026; `modules/leads/includes/server_upload_service.php`, Agent API `server_file_to_dropbox` /
  `_status` / `server_file_delete`): mailbox backups `/home4/savannp5/mail-backup-*` → `/Archive/` in resumable pieces, one job per file
  (`dropbox_upload_jobs`), sent by `cron_booking_gate.php` after the gate; hash checked before `done` and before any delete.
  Test: `tools/tests/server_upload_test.php`.
- **Draft mails** (`includes/drafts_service.php` in `modules/leads/`, Agent API `drafts_cleanup`, page `drafts_cleanup.php`): a booking's
  `mails/` = real mails only; `.eml` with `X-Unsent: 1` (Cowork's draft copies) move to `old/`. Readers of `mails/` skip drafts.
- **Procedures** (`modules/leads/procedures.php`, proxy `procedure_file.php`; logic `includes/procedures_service.php`,
  "?" links map `includes/procedures_map.php`): office procedure PDFs read live from Dropbox `/Operations/OfficeProcedures`
  (one copy only, cached by `rev`); `orig/` Word sources for admins only, `old/` never.
- **Booking gate** (logic `modules/leads/includes/booking_gate_service.php`, panel `assets/booking_gate.js` + endpoint
  `booking_gate.php`, worker `cron_booking_gate.php`, Agent API `gate_status` / `gate_run`): AI booking check before a folder
  leaves `_PROGRESS` (first payment tag) or `_PROVISIONAL` (any status but `_CANCELLED` / `_PROGRESS`; toward `_PROGRESS` is always free).
  Only those two sources are gated (27 Nov 2026): no tag and DEPOSIT → BALANCE / BALANCE-CASH / PAID are free (accountant).
  GRP participants carry their own sub-folder tag (27 Nov 2026): new ones `_PROGRESS` (`bo_grp_member_name()`), old untagged ones
  via Agent API `grp_member_tags` (`includes/grp_member_service.php`); a member is blocked only on its own / the group's services,
  not on another participant's (`bg_member_scope()` in the run snapshot, applied in `bg_state()`). A new path that renames a private folder out of `_PROGRESS` calls `booking_gate_check()` first and refuses
  on `refused`. `_CANCELLED` only → `_PROGRESS`, or back to `/<year>/<Customer>(<Agency>-<Agent>)` as a quote (not Booked, not a group;
  callers pass `dest_path` — `bg_reopen_quote_ok()`; Agent API `reopen_cancelled`, request page "Reopen as quote", `folder_reopen_quote()`). GRP members (24 Nov 2026): one shared check on the group parent (Calc on RECAP + the parent's invoices/ / bookings/;
  `bg_grp_member()`, `bg_group_rids()`, `bg_check_dir()`), a block over the pax is `group_block` until arrival − 60 days. A folder not found at its path (rename outside the Hub still syncing) is `CalcFolderMissingException`, not "no Calc":
  `bg_start_run()` waits, `folder_heal_forget()` + retries twice, else no run (7 Dec 2026). Issue → blocking table `BG_ISSUES` (also in `docs/AGENT_API.md`). Enforced since 13 Nov 2026; `define('BOOKING_GATE_ENFORCE', false)` in includes/config.php = shadow mode (warns only).
- **Travel info** (Booked "✈ Travel info"; logic `includes/predeparture_service.php`, shared with the Agent API
  `predeparture_*`): pre-departure mail per language / country — Jambo, visa, NIC / ZIC, Ebola form. Agency bookings are written
  to the consultant "for your clients" (`predep_recipient()`, 1 Dec 2026). **Automatic** (1 Dec 2026, `predeparture_cron.php` from
  cron-job.org — not in `ck_cron.php`: the root and leads `mail_helper.php` can't be loaded together): 21–30 days before arrival,
  sent from the seller's address when sure (ITI program it / en, countries from its days, recipient, seller user), else to Roberto's
  memo "Travel info to decide" (`predep_todo_memo()`; he resolves them, sellers get nothing; `predeparture_dismiss`)
  (`predep_auto_plan()`, table `predep_auto`, migration 092); `agencies.predep_auto_off` = agency sends its own.
  Test mode (memo for Roberto) until `PREDEP_AUTO_LIVE`.
- **Folder link by Dropbox id** (`requests.dropbox_id`, migration 082; logic `modules/leads/includes/folder_link_service.php`,
  Agent API `folder_resolve` / `folder_ids_backfill` / `folders_orphans` / `archive_cancelled`, admin page `relink_folders.php`):
  a folder moved / renamed outside the Hub is found by its id and the link heals itself (`folder_heal()`; status never
  changed — warning + memo). A new reader of a request's folder calls `folder_heal($db, $token, $r)` before
  `req_folder_path($r)`; a new writer that creates a request folder saves the id (`folder_id_store()`). Nightly orphan
  memo `folders-orphans` from `ck_cron.php`.
- **Status Parked** (waiting for the agency; logic `modules/leads/includes/parked_service.php`, since 20 Nov 2026): off the
  pipeline, not open, not Lost. Transitions in `bs_status_check()`; `parked_at` / `parked_by` / `parked_from` /
  `parked_wake_after` (= now on every park) set and cleared by `bs_set_request_status()` (pages writing `status` directly
  call `pk_sync_fields()`; a new park path sets `parked_wake_after` too). Wakes up by itself on a timeline mail_received /
  client_request / user note (`tl_add()` hook) and on a client mail after `parked_wake_after` **about that file** — folder name
  in the subject, same thread, direct client's own address; the agency address alone never wakes, it goes to "Possibili
  risvegli" (`pk_wake_from_mail()` / `pk_possible_wakeups()`, `ck_cron.php` → `pk_cron()`). **Auto-wake off since 21 Nov 2026**:
  only with `PARKED_AUTOWAKE_LIVE` (`pk_autowake_live()`); off, no status change / "Request reactivated" mail, the matches go to
  "Possibili risvegli" and Roberto wakes by hand. Daily auto-close report-only until
  `PARKED_AUTOCLOSE_LIVE`. `'Parked'` must be in `STATUSES` (server config).
- **GRP programme in group folder names** (logic `modules/leads/includes/grp_program_service.php`, since 20 Nov 2026): group
  parent `…_GRP{DDMM}{Duma|Simba|Nyumbu}(Agency-Agent)_START…`, programme once right after the code (DumaShort is private, not
  Duma). A new path that names / renames a group folder goes through `bo_grp_normalise()` / `bo_grp_insert()`; groups of
  another programme on the same code are different groups (`bo_grp_split()`). Report `grp_names_report` / `grp_names.php`.
- **Commercial referrers / commissions** (27 Nov 2026; logic `modules/leads/includes/commission_service.php`, page `commissions.php`,
  endpoint `commission_split.php`, Agent API `list_commercial_referrers` / `commissions_report` / `set_commission_split` / `commission_backfill`,
  migration 088 — tables also created by `comm_schema()`): referrers Promoservice 5 % (no commission on penalties), Lamprati 3 % (semester),
  Elena Perfetti 5 % (network of her own since 4 Dec 2026: `agencies.type` `elena`, suffix `-ELE`, migration 093). Types and suffixes
  only in `agency_types()` / `agency_with_suffix()` (agency_service.php). Split `[{referrer_id, rate}]` on the agency (default; NULL = from `agencies.type`) and on each agency contact
  (`referrer_from`, history `agency_contact_referrer_log`); `requests.agency_contact_id` = the consultant (matched by email on create).
  Resolution `comm_resolve()`: snapshot → contact → agency → folder tag. Frozen at confirmation (`comm_snapshot()` in `bs_confirm_commit()`
  and `gi_import()`, cleared by rollback); a new path that books a request calls `comm_snapshot()`. `agencies.type` / `-PS` stay as they are.
  A GRP member's agency / `-PS` / `-LAM` / `-ELE` = its own subfolder tag, not the group's (`folder_own_agency()`; `folder_agency()` stays the
  parent's for operations tags). Duplicate agencies: `agency_merge()` (Agent API `merge_agency`; moves requests + contacts, deactivates, sets
  `agencies.merged_into` so the old tag still finds the kept agency — a new lookup by short name / tag calls `agency_merged_target()`).
- **Commissions ledger** (5 Dec 2026; logic `modules/leads/includes/commission_ledger_service.php`, page `commission_ledger.php` = menu / Reports →
  💰 Commissions (opens on sellers month by month, `cl_monthly_summary()` / Agent API `commissions_monthly`; `commissions.php` = network report per booking, linked from it), Agent API `commissions_ledger` / `commission_set` / `_approve` / `_fixed_postpone` / `_line_add` / `_payment_add` / …, migration 094 —
  tables also by `cl_schema()`): sellers + networks, **admin only** — every page / export / AJAX checks `cl_can_see()` server-side, and nothing about
  commissions goes to the request timeline (staff read it): changes go to `commission_audit`. Lines made by `cl_on_confirm()` (bs_confirm_commit,
  gi_import; a new path that books a request calls it), kept current by `cl_sync_request()` (end of `sync_request_value()`, status changes),
  `cl_on_reassign()`, `cl_on_rollback()`, nightly `cl_cron_daily()` in ck_cron.php (fixed fees). Seller rates proposed from the Calc
  (`cl_seller_proposal()`; Anderson / Nuru / Agustin from his 6th = seller table of 7 Dec 2026, `cl_table_rate()`, foreign agencies
  alike; rules editable in `commission_settings`), approved by Roberto; networks auto-approved. The old `commission_pct` /
  `commission_usd` / `SHOW_COMMISSIONS` displays are gone.
- **Incoming auto-assign** (29 Nov 2026; logic `modules/leads/includes/lead_autoassign_service.php`, hourly `lead_autoassign_cron.php`
  from cron-job.org, seller-load panel on `staging.php`, Agent API `incoming_add` / `incoming_assign_status` / `incoming_assign_run`):
  direct-client leads in `lead_staging` (HubSpot Form / iBot, info@ mails added by Cowork as source `Email`) evaluated once each
  (`lead_autoassign`, by `lead_key` = `LA_KEY_SQL`, never `staging_id`: ids come back, 16 Dec 2026): first by trip (`la_topic()`, 13 Dec 2026: Kilimanjaro trekking → Nuru; Kenya without Tanzania, Italian client → Daniela), then IT → Nuru / Anderson / Asia / Paola (20 Dec 2026; the IT / EN form alone loses to a foreign phone / email domain unless
  the client's own text agrees, `la_contact_language()`, 21 Dec 2026; the form's language = its name, `la_form_language()`, never the fields `numero_di_persone` / `periodo`,
  which the EN forms and iBot fill too, 24 Dec 2026), EN → Agustin (+ Nuru / Anderson on overflow / leave; EN from an Italian client,
  `la_italian_origin()` = .it / +39 / IT form / name / IP, → least loaded of the three, 30 Nov 2026), other → Agustin / Nuru /
  Anderson, lowest 7-day direct load, `leave_entries`; agency / spam / duplicate / unclear → held + mail to Roberto.
  Per seller (14 Dec 2026, `lead_seller_rules`, `la_rules_save()`, "Edit" in the panel / Agent API `incoming_seller_rules`): share % (also from
  a date), maximum in 7 days, pause — no fake leave; a new reader of "who is available" uses `la_can_take()`. Shadow until
  `LEAD_AUTOASSIGN_LIVE`; live = `bs_create_request()` as Approve. Approve / merge / dismiss call `la_record_outcome()` (shadow accuracy).
- **Provisional is not sold** (6 Dec 2026; logic `modules/leads/includes/sales_service.php`, Agent API `sales_report`): a Booked request whose
  folder is `_PROVISIONAL` (or a GRP member without its own payment tag in a `_PROVISIONAL` group, or status `Provisional`) is shown apart, not
  counted as sold, unless "Include provisional" (`?prov=1`). Left `_PROVISIONAL` for `_PROGRESS` (7 Dec 2026, Roberto) = still provisional
  until the folder gets DEPOSIT / BALANCE / PAID (`sales_prov_history()` / `sales_prov_pending()` from timeline / ck_events renames; so
  `sales_is_provisional()` / `sales_prov_sql()` take the PDO, else `$GLOBALS['db']`). Sale date = that payment tag's day (else the exit day,
  else `confirmation_date`). A new reader of sales figures uses `sales_period()` / `sales_rows()` / `sales_sold_sql()` and never drops
  deactivated sellers (`agents.active = 0`): what they sold stays in rows and totals, "(inactive)" (13 Dec 2026); commission lines are not made
  for provisional (`cl_provisional_sync()` on folder renames, after `sales_prov_history($db, true)`, + nightly). Out of `_PROGRESS` toward a payment tag, a booking
  born provisional with nothing paid (or with no invoice) gets "Provisional proposed" (`sales_prov_hints()`: BackOffice Change to,
  Agent API `update_folder_status` / `rename_folder` warning) — a hint, never a refusal.
- **Calc sheets hidden in Excel** (24 Nov 2026) are not part of the Calc: `sc_xlsx_sheets()` (safari_check.php) leaves them out
  (`true` as 2nd arg = all), SafariCheck `parse_excel.visible_sheets()` too. A new reader of a Calc's sheet list uses these.
- `migrations/NNN_name.sql` — not applied by deploy. `docs/` — AGENT_API, FOLDER_NAMING,
  INFRASTRUCTURE, KB_Quotazioni_Safari.

**Rule:** logic used by both a Hub page and the Agent API lives in a shared service file
(`*_service.php` / `memo_lib.php`); pages and `agent_api.php` stay thin. Don't duplicate it.

## Checking changes
- No local server or DB. Lint every changed PHP file: `C:\Utility\PHP\php.exe -l <file>`.
- JS: `node --check` if available, else `python -c "import esprima; esprima.parseScript(open(f).read())"`.
- UI changes: build a static harness (page HTML + JS + mocked XHR) in the scratchpad and look at it
  in the browser pane. Say clearly what could only be tested on the server.
- **Shell commands (avoids permission prompts):** no `for`/`while` loops, `$(…)` or shell variables
  in Bash commands — they always trigger a manual approval. One command per call: to lint one file, run
  `C:/Utility/PHP/php.exe -l <file>` with the explicit path; for several files or anything more complex, write one
  script in `.scratch/` (not in git) and run it with `python .scratch/<name>.py` or
  `C:/Utility/PHP/php.exe .scratch/<name>.php`. Full rules: "Comandi shell" at the end of this file.

## Server facts
- **PHP 8.3** since 28 Sep 2026 (was 8.0). New code may use PHP 8, but match the file you edit
  (`modules/memo/` and `grp_status.php` are kept PHP-7 style).
- **MySQL, not MariaDB**: no `ADD COLUMN IF NOT EXISTS`. For new columns either a migration or a
  lazy schema function (check `INFORMATION_SCHEMA` once, then `ALTER` in try/catch — see `memo_schema()`).
- Timezone: server is US; the Hub runs on EAT via `includes/timezone.php` (PHP `Africa/Dar_es_Salaam`
  + `hub_db_timezone($pdo)` → MySQL session `+03:00`, so `NOW()` matches `date()`). It is loaded by
  `session_boot.php`/`auth.php`, `db.php`, `iti_functions.php` and, on the server, the off-repo
  `modules/leads/config.php` (top `require_once` + `hub_db_timezone()` in its `db()`). A new PDO
  connection must call `hub_db_timezone()`. DATETIME rows written before Oct 2026 by non-API pages are US time.
- AJAX/JSON handlers: `ob_start()` first so warnings don't break JSON.
- Server-only, never in git: `includes/config.php`, `modules/leads/config.php`, `api.txt` (agent key).
  Constants there: `AGENT_API_KEY`, `AGENT_API_USER`, `AGENT_MEMO_USER`, `MEMO_CRON_TOKEN`,
  `MAILBOX_USER` / `MAILBOX_PASS` (info@ over IMAP, `includes/mailbox_service.php`), Dropbox/HubSpot keys.

## Git and deploy
- Commit / push / deploy **only when Roberto asks**. Commit message ends with the Co-Authored-By line.
- Push: `git push origin main` (needs sandbox disabled). Deploy: run
  `C:\Dropbox\Exchange\Savannah-Hub\DeployHub.bat` with stdin from `/dev/null` (needs sandbox disabled).
  It POSTs the pushed commit to `deploy_hook.php` (HTTPS, no SSH / git on the server); deployed only if the
  output ends with `DEPLOY OK <sha>`. Verify: `DeployHub.bat dry` → "0 file(s) would change".
  Fallback if the hook is broken: `DeployHubSSH.bat` (old SSH + `deploy.sh`, may hit the 25-process limit;
  then verify on the server with `git diff origin/main --stat -- modules migrations`).
  Don't run `bin\hub-push.bat` from a tool — it ends on `pause` and hangs.
- BlueHost SSH often refuses repeated connections: wait and retry once.
- Deploy does not delete files on the server; removed files must be deleted by hand (the hook lists them).

## Business rules that matter in code
- **Passport numbers live only in the booking's `passports/` folder and in the Calc passport column**, written there by
  the Passports flow (`modules/operations/includes/passport_service.php`) after a person confirms each row. Never in the
  Hub DB, logs, memos, reports, chat, mail text or Agent API output; every other read of guests / CK still skips them.
- Invoices `SE-YYYY-NNNN` = Savannah Explorers; `SH-YYYY-NNNN` = Savannah Holidays, paid on the
  **AfrAsia** account (Roberto checks it, not the accountant). Old Zoho invoices keep `INV-…`.
- Dropbox: inquiries in `/2026/<Name>(<Agency>-<Agent>)`, confirmed bookings in `/001_Safari/`
  with date and payment tags (`_DEPOSIT`, `_BALANCE`, `_PAID`, `_CK` last). See `docs/FOLDER_NAMING.md`;
  `folder_parser.php` is the authority.
- Agent API: actions that move folders, send mail or overwrite data are dry-run unless `"confirm": true`;
  every call goes to `agent_audit_log`. Document new actions in `docs/AGENT_API.md`.

## Comandi shell
- Comandi semplici, uno per chiamata: niente variabili shell ($S), heredoc, `&` o catene lunghe.
- Script temporanei: crearli con lo strumento di scrittura file nella cartella `.scratch/`
  del repo (esclusa da git), poi lanciarli con `python .scratch/nome.py`.
- Non scrivere mai password o chiavi negli script in `.scratch/`.
- Raggruppare le verifiche in un solo script invece di molti comandi separati.
- Chiedere sempre il mio ok prima di: deploy, push, scritture sul database, invio mail,
  modifiche o cancellazioni in Dropbox fuori dalla cartella di questo repo.
- Eccezione: i lavori automatici già approvati (worker "Create Program with AI", controllo delle 06:30 del
  Booking follow-up) seguono la loro procedura senza chiedere l'ok.
