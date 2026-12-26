# Changelog — Savannah Explorers Hub

Running log of notable changes and current build state. Module-level "active / pending" status lives in `README.md` §3; this file holds dated detail that goes stale quickly.

> Format: newest first. Dates are approximate (session dates).

---

## Current build state (snapshot)

**Operational modules:** Leads/CRM, Invoices, ITI, Operations, Wetu, Leave Calendar, Memo Board, RBAC, Quotes/Pricing.

**RBAC:** fully implemented, permissions editable from UI. Roles seeded: admin, manager, operations, staff, accountant (+ ITI-specific roles).

**Pending / not yet done:**
- PHP help system (Option D): global `help.php` + contextual ⓘ tooltips + per-page "? Help" button — planned, not built
- `INFRASTRUCTURE.md`: cron section + additive-deploy note still to be added
- `db_schema.sql`: regenerate to include `iti_*` and `memos` tables
- Security: rotate `API_KEY`, `API_IMPORT_KEY`, verify `ANTHROPIC_API_KEY` (see README §9)

---

## 2026-12-26 — CK tracker and requests: Dropbox ids compared exactly
- `ck_folders.dropbox_id` and `requests.dropbox_id` ignored letter case (as the jeep table below): a new folder whose id equals another one except
  for case would have been left out of the CK tracker in silence, and "Reopen as quote" could mark another folder's tracker row gone. Preventive.
- Both columns compare exactly (migration 099, also by `ck_schema_case()` / `fl_schema()`); a folder the tracker cannot add is named in the
  error log and in `ck_scan()` `ignored`. Test: `tools/tests/ck_dropbox_id_case_test.php`.
- `dbx_conflicts.file_id` (Dropbox conflicted copies) too: there a clash would have overwritten the other copy's row (migration 100, also by `dbxc_schema()`).

## 2026-12-26 — Jeep demand: the scan never ran on the server
- Dropbox ids can differ by letter case only (`…ACwCKw` / `…ACwcKw`); the unique key on `ops_jeep_scan.dropbox_id` ignored
  case, so the second folder gave error 1062 and stopped every scan since 22 Nov: no Calc read, page without figures.
- The column now compares exactly (migration 098, also by `jeep_schema_case()`); a folder that cannot be saved or read is
  skipped and named in the cron log (`discover.errors`), the others go on. Test: `tools/tests/jeep_discover_test.php`.

## 2026-12-26 — CK check: folder renamed while the check runs

- The SafariCheck runner's API (`ck_agent_api.php`: list, file, iti) finds the folder by its Dropbox id (`ck_live_folder_name()`) when it was renamed
  after the last tracker scan: the check no longer fails with HTTP 500 when the status changes just before it starts.

## 2026-12-26 — Booking check: single supplement written in a text

- The single supplement kept apart from the lodge costs is recognised in any wording above the day table ("Inc ZNZ transfers + single suppl 825",
  "Single room supplement", "inc 1 suppl. SGL (350)"), not only as the "single supplement" cell: false "Invoice over the Calc cost" on request 3588.

## 2026-12-24 — Booking check: "Booked By Customer" is own arrangement

- A Calc hotel text ending with "booked by customer / client / guest / agent / agency" is no longer asked for an invoice (false block on request 3613),
  nor for a cost in column J. "Booked by agent for <name>" in a group is still checked.

## 2026-12-24 — Route tab: time of the transfers written by hand

- Driving time and km are read from the transfer text too ("circa 1 ora e mezza", "3 h 30 min", "6-7 ore" = the longer one), so they count for the total and the long drive warning.
  Without a time in the text it stays "?" / "+". Trains and boats are not counted as driving.

## 2026-12-24 — Program editor: Route tab (read only)

- New tab after Days: one row per day with start, destination, transfers / flights, driving time and km, activities, overnight + meal basis, and the itinerary map.
  Everything is read from the days; click a day to change it.
- "To check" lines: transfer that starts where the guests did not sleep, no transfer between two areas, no lodge, more than 6 hours of driving, start / end of the trip missing.
- Logic `modules/iti/includes/iti_route_recap.php`, page part `iti_route_tab.php`; test `tools/tests/iti_route_recap_test.php`.

## 2026-12-24 — Interface texts in English

- Italian labels and messages of the Hub pages put in English: program editor buttons ("PDF / Word without prices", "Neutral PDF (agency's client)", "Copied"),
  voucher checks, ITI import tools, reasons of the incoming auto-assign (Incoming page, request timeline, mail to Roberto), commissions export, seller mapping errors.
- Unchanged: client documents by language, the Italian version of the sellers' guide, the Italian mails to Roberto. Auto-assign reasons already saved stay in Italian.
- "Cancel" in the program editor is readable again (was white on pale pink).

## 2026-12-24 — Program editor: days on top, one day at a time

- `program_edit.php` tab Days: the days are tiles on top (always in view), only the chosen day is shown below; "Show all days" = the old continuous view.
  Script moved to `assets/program_days.js`. Starting point, transfer and destination on one row; "Delete day" inside the open day.
- A changed day has a dot and is named "not saved"; saving another day asks to save them together; leaving the page asks first. The page reopens on
  the day just saved (`&day=`). Add / delete / change the order save the changed days first. The header Save sends only the changed days.
- A day that fails to save is now reported (the AJAX save always answered ok) and stays on the page.
- Fixed: "Own Arrangement" and the language tabs of a sample acted on Day 1 whatever day they were used on.

## 2026-12-24 — Final program from the Calc: start of the day, Orangi meal plan

- Each day starts where the guests slept the night before (`iti_final_check_starts()`, `iti_final_match_sample()`): a sample day that leaves from
  another area is no longer copied (Kifaru → Mara Pure got "Karatu – Ngorongoro – Serengeti"), and an added day takes its label's route only
  when it starts there, else a catalogue route between the two areas, else none, with a flag. Northern Serengeti / Central Serengeti / Ndutu told apart by the coordinates.
- Two lodges in different parts of the Serengeti no longer count as the same destination when the sample is matched.
- Orangi without a meal in the Calc: full board up to 560 USD per double, all inclusive from 640; in between, no price or single rooms → the
  seller must write AI or FB. A written meal always wins. `iti_calc_plan` `nights[]`: new `meal_from`, `start_area`, `sample_text_used`.
- Test: `tools/tests/iti_final_start_test.php`.

## 2026-12-23 — Booking gate: Force unlock for everyone

- Every logged-in Hub user can press "Force unlock" (before: Roberto only). Reason of at least 10 characters still required; panel and
  timeline show who unlocked. Still not available through the Agent API.

## 2026-12-23 — ITI: agency link without prices

- Every personal program has a second public link, which the agency can forward to its client: same Magazine page without prices, price
  notes and T&C, with the emergency contact only. Program page → "Agency link (no prices)"; Agent API → `links.agency`.
- The existing link is unchanged and now labelled "Client link (with prices)": direct clients only.
- Own token (`iti_programs.agency_token`, migration 097, also added on first use); prices removed on the server
  (`iti_doc_agency_view()`), `layout=classic` ignored. Cancelled program → 404.
- The PDF without prices (`_SenzaPrezzi.pdf`) no longer has the "digital itinerary" button: it opened the page with prices.
  Files already saved keep it: generate them again before sending.

## 2026-12-23 — Travel info: pause between automatic mails

- The daily run waits 4 seconds between two mails (`PREDEP_AUTO_PAUSE`): sent in a burst, BlueHost refused the ones after the tenth.

## 2026-12-23 — Flight times with AM / PM, client name of the final program

- Guests' flights in the Calc / program: "07.10 PM" was read 07:10 (request 2727), now 19:10 — program, guide sheet, vouchers and
  their pick-up time. AM / PM on one time only → kept as written + warning. Dates `25.09.2027` and dates before the flight number are
  read; the next leg's date is no longer taken. Nothing to migrate (read from the saved text); files already generated do not change.
- Same rules in the Operations checks and movement extractor (`includes/flight_times.php`). Test: `tools/tests/iti_intl_flights_test.php`.
- Title of a final program: the Calc guest who is the Hub customer, not the first of the list; capitals → proper case.

## 2026-12-22 — Travel info mail: safari & trekking guide, visa site

- Italian mails with mainland Tanzania link the "Guida al Safari ed al Trekking in Tanzania" (smartphone and PC PDF); also in
  "Documents for clients" on the Itineraries page. Italian only: no link in the other languages. New version of the guide: same file
  names, then `tools/upload_guida.bat`.
- Visa link: `visa.immigration.go.tz` (the eVisa site, as in the guides) instead of the general immigration portal.

## 2026-12-22 — Travel info mail: only one of NIC / ZIC

- Safari + Zanzibar trips: the mail asked for both insurances; only one is needed, that of the first point of entry (mainland
  Tanzania → NIC, Zanzibar → ZIC), as in the insurance PDF and the Jambo guides. In it / en / fr / es, with both official portals.
- Test in `tools/tests/predeparture_map_test.php`.

## 2026-12-22 — Travel info mail: map of the northern Tanzania parks

- The pre-departure mail links the map (`TanzaniaMap-compressed.pdf`) after the Jambo guide, in it / en / fr / es, when the trip
  has mainland Tanzania (`tz`); not on Zanzibar-only or Kenya-only trips. Also in "Documents for clients" on the Itineraries page.
- `tools/upload_jambo.bat` uploads it to www.savannahexplorers.com/pdf/: run it **before** the deploy, else the link gives a 404.
- Test `tools/tests/predeparture_map_test.php`.

## 2026-12-22 — ITI: beach place follows a lodge change

- Mvuvi (Kiwengwa) replaced by The Z Hotel (Nungwi) left "Kiwengwa" in day titles and subtitle: both lodges have the destination
  "Zanzibar". Now swapped in every language, in the editor, `iti_update_day` and the program from Calc (`iti_locality.php`);
  narratives naming the old place are listed to check. New field "Beach locality" on ITI → Lodges (column added by itself).

## 2026-12-16 — Incoming auto-assign: new leads skipped (staging_id reused)

- A new lead could get the `lead_staging.id` of an old, deleted one and was skipped as "already evaluated" (#39: evaluation
  17 days older than the lead), with no error and no mail. Evaluations are now tied to the lead key (`LA_KEY_SQL`: HubSpot id /
  `m_…`, else id + arrival time) in `la_run()`, `la_status()` and `la_record_outcome()`. Migration 095, **before** the code.
- A lead proposed in shadow mode and never handled is evaluated again once live (same row updated); shadow "hold" stays held.
- Live, leads in Incoming for more than 2 hours that the job neither assigned nor held are mailed once, section "FERME IN
  INCOMING" (`la_stuck()`, `lead_staging.stuck_alerted_at`).
- Test `tools/tests/lead_autoassign_key_test.php`.

## 2026-12-01 — ITI: no airline on domestic flights until ticketed

- Client programme outputs (magazine web, Word, PDF, neutral PDF, public link `itinerary.php`, legacy `export_word.php`,
  Agent API `iti_program` day `flights`) print a flight's airline only when it has a `flight_no`; otherwise route and times
  only (Roberto: the carrier is confirmed only after booking; SposiLug27 #490). Own arrangement still never shows one.
- `iti_doc_data()` adds `flights_ops` (always with the airline) and `iti_guide_data()` uses it, so the guide sheet keeps
  the airline; flight vouchers, Hub editor and `program_view.php` (staff) unchanged. `iti_program_build.php` still copies the
  route operator into `airline_company`.

## 2026-11-24 — Rename / confirm date check follows the DATE formulas

- A Calc written by a tool and never re-saved in Excel has a saved value only in A17; A18+ are `=SUM(A17+1)` formulas with
  no saved value, so the rename check read the trip as one day ("Calc end 11 Apr ≠ END 18 Apr", April11 Yeadimtravel).
  `sc_trip_dates()` takes the formulas (`sc_xlsx_sheet()['f']`) and follows `=A17+1` / `=SUM(A17+1)` / shared children;
  used by the rename check (`fs_rename_plan`) and the confirm Excel checks. `calc_verify()` still reads saved values only.

## 2026-11-24 — `_PROVISIONAL` folders: rooms count only in Booking follow-up, never `_CK`

- Roberto (April11 Yeadimtravel, 12 rooms held before the agency sells the departure, moved `_DEPOSIT` → `_PROVISIONAL`):
  without a room list the pax and room types are unknown. Every `_PROVISIONAL` folder (private or group) keeps in Booking
  follow-up only supplier holds / expiry, group, gate and manual lines and the rooms-count issues (`followup_prov_keeps()`,
  `followup_path_is_provisional()` in followup_service.php); the rest is skipped in `followup_apply()` and its open lines close
  as `auto_resolved` there and in `followup_close_stale()`. They come back once the folder is confirmed.
- Booking gate lines on a `_PROVISIONAL` folder: only holds (`booking_provisional`, `stay_missing`, `booking_cancelled`) and
  `group_block`; the pax / room-type points stay in the gate panel / report (GruppoCate, Rivolta).
- `_CK` refused on a `_PROVISIONAL` folder (`ck_pipeline_block()` with the target name, `CK_FOLDER_PROVISIONAL_MSG`): CK tracker
  "Set CK", BackOffice Rename / Agent API `rename_folder` (also a `_CK` folder renamed back to `_PROVISIONAL`), request edit.
  No Claude check due on a `_PROVISIONAL` row (`needs_check` false): the booking gate runs when it leaves `_PROVISIONAL`.

## 2026-11-24 — Booking follow-up: no Claude-check lines for activities organised by the guide

- `booking_check` already left out the guide's activities (Mto wa Mbu, Materuni, bomas, Eyasi… since 14 Nov), but the
  skill table still named "Mto wa Mbu walk" as a supplier booking, so a check could still report it ("No booking for the
  Mto wa Mbu walk", VaniaLaRocca). The regex `BC_GUIDE_ACTIVITY` moved to `modules/leads/includes/guide_activities.php`
  (shared); `followup_guide_activity_only()` (followup_classify.php) drops such findings in `followup_ck_upsert()`
  (→ `ignored[]`) and open lines close once (`followup_rules_once_e()`, meta `rules_2026_11e`). Skill booking-check §4
  Activity fixed. Test `tools/tests/followup_guide_activity_test.php`.

## 2026-11-24 — Booking follow-up: no Claude-check lines for room type / bed layout

- A Claude-check finding that only asks for another room type or bed layout with the right pax ("Eyasi (3 Sngl) for the
  couple: change to a double room") is dropped — the lodge manager adapts the room, also moving beds (Roberto, VaniaLaRocca).
  `followup_room_layout_only()` (followup_classify.php), used by `followup_ck_upsert()` (→ `ignored[]`); open lines of that
  kind close once (`followup_rules_once_d()`, meta `rules_2026_11d`). Skill booking-check §4 Rooms updated. Test
  `tools/tests/followup_room_layout_test.php`.

## 2026-11-24 — Booking follow-up: "✉ Mail" to the owner; gate re-reads stale "file type" lines

- **✉ Mail** on every line the user can work (notes cell, next to Save): to the line's owner by default, or any active Hub
  user; sent as the logged-in user (From / Reply-To / signature), the line's client / folder / issue / details and a link
  added under the message. Saved as a note of the line ("✉ Mail to <name> <email> — subject: message", author = sender) and
  in the request's notes (`email_sent`). Logic `followup_mail_owner()` (followup_service.php), endpoint `api/followup.php?action=mail`,
  test `tools/tests/followup_mail_owner_test.php`.
- **Booking gate**: open "File type .X is not read by the gate" lines for a type the gate reads now (.xls since 14 Nov) are
  re-checked by `ck_cron.php` (`bg_reread_stale_unreadable()`, ≤ 3 runs per call, skips bookings checked < 12 h ago).

## 2026-11-24 — Booking gate on GRP folders

- GRP folders are gated too (they were out of scope in v1). One check per group, on the group parent: its single Calc read
  on `RECAP` (whole group) against the parent's `invoices/` + `bookings/` (`bc_request(..., $wholeGroup)`). The run is shared
  by every member (`bg_latest_run()` / `bg_latest_runs()` look across `bg_group_rids()`); report and staleness use the parent
  (`bg_check_dir()`). BackOffice "Apply (group)" now calls the gate; the GRP rows show the check badge / run link; the request
  panel says "group check"; Agent API `gate_run` no longer refuses groups.
- Group block rule (skill booking-check, 25 Oct 2026): a stay / flight / activity booked for more pax than the RECAP — and the
  amount of that service — is the note `group_block` until arrival − 60 days, then blocking with "release the unsold rooms /
  seats". Fewer pax always block. Tests in `tools/tests/booking_gate_test.php`.

## 2026-11-22 — Jeep demand: custom period

- Summary tab → "Custom period": any from / to (presets: last 30 days, next 90 days, high season Jul–Oct, Christmas
  20 Dec – 6 Jan) → average, median, 90th percentile, max + date, jeep-days, days ≥ 30 for that period, next to the same
  dates of every other year with data, + "days with at least N jeeps" for each; link to the period day by day.
  `jeep_period_report()` / `jeep_shift_year()` in `jeep_service.php`, endpoint `?action=period`, Agent API
  `jeep_demand` `compare=1` → `same_period_other_years[]`.

## 2026-11-22 — Operations → Jeep demand (phase 1)

- How many safari jeeps Savannah needs per day / week / month, read from each confirmed safari's Calc: JEEP cell ÷
  Cost per Jeep (doubled day = 2, half arrival day = 0.5, beach = 0, multi-jeep safari = n). Same rules as the Cowork
  prototype (Dropbox `/Exchange/JeepUtilization/scan2.py` + `agg.py`): Calc = Excel with the header (older ones without
  `_Calc` in the name too), real names before copies, highest prefix; group Calc = RECAP + client-sheet days not in
  RECAP (CANC sheets out); else the CONF sheet, the only sheet, or the sheet with most days (flagged).
- New `modules/operations/includes/jeep_service.php` (scan, read, reports), tables `ops_jeep_scan` / `ops_jeep_days` /
  `ops_jeep_meta` (migration `087_jeep_demand.sql`, also created lazily). Folders keyed by Dropbox id: status renames and
  the move to `00_YYYY` keep one row; a folder moved to `00_CANCELED` loses its days. A Calc is downloaded again only
  when the folder's Excel names / revs change; a Calc saved without formula values is calculated with PhpSpreadsheet
  when present, else listed in Data quality.
- Page `modules/operations/jeep_demand.php` (+ `jeep_demand.js`, `api/jeep_demand.php`), linked from the Operations tabs
  ("🚙 Jeep demand", English UI): summary by year (average, median, 90th percentile, max + date, jeep-days, days ≥ 30;
  current year up to yesterday + booked apart), monthly bars, weekly lines, "days with at least N jeeps" curve, daily
  bars with click → safaris on the road that day, guides table, Data quality tab, CSV export, provisional on / off.
  "Refresh now" (Operations module), "Rebuild all" (admin, batches of 25 s until done).
- `ck_cron.php`: a jeep step after the parked step (≤ 60 s per run, resumable).
- Agent API: `jeep_demand`, `jeep_demand_day` (GET), `jeep_demand_scan` (POST, dry-run unless confirm).
- Checked locally on the office PC's Dropbox copy (1,364 folders, 10 s): identical to the prototype's `jeep_daily.csv`
  (2025: average 11.24, median 9, 90th 28, max 44.3 on 10 Aug, 32 days ≥ 30; 2026 to 21 Nov: 9.24 / 7 / 19.7 / 35.95 on
  11 Aug / 10) and 0 folders differing from `jeep_trips.csv`.

## 2026-11-20 — GRP folders carry the programme (Duma / Simba / Nyumbu)

- Case: request 3406 (AdolfoPiazza, El Kebir): a group opened through Confirm Safari CREATE got only `GRP0209`, fixed by hand
  to `…_GRP0209Nyumbu(Elkebir-Roberto)_…`. Rule (Roberto): group parent `…_GRP{DDMM}{Programme}(Agency-Agent)_START…`,
  programme once, right after the code; member sub-folder and Calc name unchanged; DumaShort is not a group programme.
- New `modules/leads/includes/grp_program_service.php`: `bo_grp_normalise()` (programme found anywhere / any spelling →
  written once after the code; text inside `(…)` never read; two programmes → "Programme unclear … choose one"),
  `bo_grp_insert()` (moved from booking_service.php, now normalising), `bo_grp_calc_programs()`, `bo_grp_resolve_program()`,
  `bo_grp_split()`, `bo_grp_rename_warning()`, `bo_grp_names_report()`.
- Confirm Safari (`bs_confirm_plan()`, BackOffice + Agent API `confirm_preview` / `confirm_booking`): field `grp_program`
  (BackOffice: "Programme" select next to the GRP code, Auto by default), else request folder name, else the group Calc
  (`…_NyumbuGRP_Calc.xlsx`); preview `grp_program`, `grp_program_source`. CREATE with no programme or with sources that
  disagree → blocked (no override). `bo_find_grps()`: groups of another programme on the same code are different groups
  (`other_programme_grps`, info only); CREATE blocked only by same-programme / legacy groups; ADD auto-selects the same
  programme and, for a group named without / with a misplaced programme, suggests the normalised name (`grp_rename`,
  BackOffice one-click rename, scope group).
- `rename_folder` / BackOffice Rename on a group: warning (not blocking) with the suggested name when not normalised.
  Java `api_confirm_safari.php`: `warnings[]` for a group named without the programme.
- Report (no automatic rename): Agent API `grp_names_report`, admin page `grp_names.php` (link in Re-link Folders).
- `bg_is_group()`: a programme before the code (`NyumbuGRP0209`) is a group too. Checked with both forms:
  `parse_folder_dates()`, `get_date_folder()`, `folder_payment_status()`, `ck_is_group_folder()`, followup / ops / local scan
  `GRP\d{4}`. Test `tools/tests/grp_program_test.php`.

## 2026-11-19 — Dropbox conflicts: original-side changes, hint, readable dates

- Case: conflict 303 (request 3195, Florio GRP2212). The Hub listed only K23 (copy empties it); the original also had
  A17, A19:A22 back as real dates and a new payment note in G11 — not shown, so the copy looked as valid as the original.
  Not a diff bug: on the base revision (14 Nov 13:53) those cells already had the copy's values.
- `dbx_conflict_service.php`: `dbxc_decide()` also returns `original` (cells only the original changed); `conflict` rows
  store them as `cells[]` with `side: original` after the copy's (`side: copy | both`), 40 per side; `n_cells` stays the
  copy-side count (auto rules unchanged), new `n_cells_original`, `original_saved`. `hint` per row (page, API, memo, mail):
  "Original is newer (saved 2h19 later) and also changed 6 cells → the copy is probably outdated", copy newer, text dates.
- Dates: `dbxc_cells()` reads the number formats (values unchanged — same cells as the data-only read, checked on the
  real pair); date cells shown as `2026-12-22`, never the serial; a date stored as text gets `text_date` and "⚠ date stored
  as text". Files compared with `dbxc_same()` (sheets + cells).
- Lead Tracker → Conflicts: "Copy changed N · Original changed M", muted group "Changed only in the original (kept)", hint
  under the result. Test `tools/tests/dbx_conflict_test.php`.
- Who wrote the text dates: Calc revision of 13 Nov 2026 10:46 EAT, saved by Microsoft Excel (lastModifiedBy "Harrison
  Godson") — `A18:A22` formulas (`=A17+1`) replaced by values / text; no Hub writer ran on that file then. Hub writers
  (`calc_fill`, `dbxc_merge` / passports) write serials and formulas, never formatted values. Scan of 173 active Calcs:
  no other column-A text dates.

## 2026-11-18 — rename_folder: GRP member re-link touches the member only

- Bug: `rename_folder` with `current_path` on a GRP member treated the member sub-folder as the group parent — `group_folder`
  set to the member name, member doubled in `dropbox_url`, every request of the old `group_folder` rewritten (#2799 ended on
  #2844's folder). Five requests needed a data fix.
- `folder_service.php`: `scope` (`member` default for a member / `group`), `fs_rename_plan()` computes every write once —
  dry run `affected[]` = what the confirm writes; after the write each path is checked, else rolled back (409
  `verify_failed`). A group-scope path inside a booking folder, or a member folder outside a group folder, is refused.
  BackOffice → Rename… on a group row stays group-scoped.
- `folder_link_service.php`: `fl_member_find()` — a GRP member without id whose parent was renamed is healed as real parent
  + own name (nightly `folders_orphans` included); `fl_link_set()` keeps a member's `group_folder` on the request page /
  bulk re-link. Test: `tools/tests/folder_rename_group_test.php`.

## 2026-11-15 — Credit notes no longer reopen the invoice balance; archive_cancelled skips 00_ folders

- A credit note was recorded on its invoice as a **negative payment**: a fully paid invoice went back to Partially Paid
  with the credit as "due" (SE-2026-0004, -0332, -0493, -0280), and a credit applied elsewhere counted twice. Now the CN is
  its own document. Per invoice T / P / C / U (credit notes issued on it, part already used): `net_due = T − C`,
  `balance = net_due − P + U`; < 0 = **credit to client** (status Fully Paid). `balance_due` is stored signed; lists that add
  up what is to collect (invoices list, reports, Payments page, CK follow-up) take `GREATEST(balance_due, 0)`.
  A CN can give back at most `min(C, max(0, P − net_due))` (date order): its `remaining`; on an unpaid invoice 0.
  Applying a CN to its own source invoice is refused (already deducted there).
- Invoice page / PDF: one line per credit note under Payment Made (`Credit note CN-… (-)`, `Credit used on … (+)`), then
  Balance Due or **Credit to client**; badge "Fully Paid — credit to client".
- Credit note page: **Refund paid** (date, amount, reference: allocation of kind `refund`, lazy schema `cn_alloc_schema()`
  adds `credit_note_allocations.kind` / `reference` and makes `invoice_id` nullable), **Edit notes**, "To give back" line.
- Agent API: invoice shape `credit_to_client` (`balance` ≥ 0), `get_invoice` `credited` / `credit_used` / `net_due`;
  `create_credit_note` dry run `balance_after`, `cn_available`; credit notes `to_give_back`, `refunds[]`; new
  `refund_credit_note`, `update_credit_note` (notes / `remove_through`), `save_credit_note_pdf`, `cn_migrate_legacy`
  (one-off: cancels the old negative payments, recalculates; dry run first).
- `archive_cancelled`: with `request_id` on a request already archived, it climbed to `00_CANCELED` (ends with
  "CANCELED") and proposed moving the whole archive into itself (request 435, not confirmed). `folder_is_cancelled()` is now
  false for `00_*`; a request already under `00_CANCELED/` → `unchanged` (+ status Cancelled on confirm when needed).
- Tests: `tools/tests/credit_note_balance_test.php` (new), `tools/tests/folder_link_test.php` §8.

## 2026-11-14 — Booking gate: old Excel (.xls) supplier invoices read

- Butiama Beach (Mafia) sends its pro-forma as a binary `.xls` (BIFF8, Mac Excel): the gate said "no document" and blocked
  (BandiniQuercioli, request 3343). New `modules/leads/includes/xls_reader.php` (pure PHP, no library: BlueHost has no
  PhpSpreadsheet / Composer): OLE2 + BIFF8 shared strings, labels, numbers, RK / MULRK, formula results; date-formatted cells
  as `YYYY-MM-DD` (46411 → 2027-01-24), percentages as `20%`. The AI gets the cell text row by row, as for `.xlsx`; the text
  goes through `bg_scrub()` (passport numbers / DOB) first. `.xlsm` read as `.xlsx`; an `.xlsx` renamed `.xls` too. `.ods` not read.
- A document that cannot be read (damaged / password-protected / Excel 95 `.xls`, `.msg` …): report section
  **Documents not read** (file, reason, save-as-PDF hint) above Blocking; a "missing" service now names that file
  ("Not read: BUATIAMA - INV.xls — it may be the document for this service …"). `bg_evaluate()` returns `not_read[]`.
- Agent API `booking_check`: `.xls` evidence (not in old/) carries `text` (what the gate reads) or `read_error`.
- Tests: `tools/tests/booking_gate_test.php [path to a .xls]` (the Butiama file is client data: not in git).

## 2026-11-13 — Booking gate: room / pax fixes (Rivolta), cancelled folders only back to PROGRESS

- Extraction v2 (cached documents read again once): one room entry per room line with the room name as printed, never a bed
  layout split into rooms; adults / children = total of the service. Same-stay objects of one document merged.
- Rooms: blocking only when the rooms do not hold the pax; type differences / no family room = warning `rooms_note`;
  "(1Dbl & 2Sngl)", Villa, Family, Quad = family. Pax printed per room × rooms. One finding per service and issue.
- Adults vs children compared separately: children booked where the Calc has adults → blocking `stay_pax`, audience sales.
  Teens count as adults at the lodges.
- `_CANCELLED` → anything but `_PROGRESS` refused by rule (private folders), even with a passed check.

## 2026-11-13 — Groups only when named; booking gate: toward PROGRESS always free

- `ck_is_group_folder()` / `followup_group_kind()`: a group is a GRPnnnn / Il Diamante / Panorama / GRUPPO folder or one Hub
  group requests use; a `_PROVISIONAL` tag alone is a private safari (Roberto, 13 Nov 2026 — Rivolta, request 3091, was asked
  to "close the group" before `_CK`). Open group lines of such folders close at the next group scan.

- `bg_transition_gated()`: a move to `_PROGRESS` is never gated, from any status (PROVISIONAL / CANCELLED / a payment tag):
  the bookings are still being made. PROVISIONAL → payment tag / no tag / `_CK` stays gated.

## 2026-11-13 — Booking gate: also when a folder leaves PROVISIONAL

- `bg_transition_gated()`: a private folder leaving `_PROVISIONAL` for any status but `_CANCELLED` (PROGRESS, payment tag, no
  tag, `_CK` added) needs a passed check, on every path, the CK tracker `_CK` marker included (`ck_set_marker()`).
- `bg_tag()` reads `PROVISIONAL` and `CANCELLED`; `gate_status.in_scope` true for every private folder (Rivolta, request 3091,
  showed `tag: ""`, `in_scope: false`). Panel, BackOffice link and CK tracker badge also on Provisional bookings.

## 2026-11-13 — Undated Calc rows: one rule for booking_check, the gate and the ITI final program

- `calc_skipped_kind()` (calc_reader.php) classifies each undated row under the day rows: `lost_day` (lodge + cost in J: the
  only error), `annotation` (supplier + INVOICE / CHECKED marks, no cost: attached to the service it names), `trip_item`
  (no hotel text: MEDIVAC, insurance… — never a day), `note` (warning). `iti_final_calc_review()` no longer refuses the
  program for Cavalli rows 21 (MEDIVAC) / 22 (Flight link marks). Tests in `tools/tests/booking_gate_test.php`.

## 2026-11-13 — Booking gate: AI booking check before a folder leaves PROGRESS

- `modules/leads/includes/booking_gate_service.php` (handoff "Booking gate", 12–13 Nov): run = collect (Calc services +
  `invoices/` / `bookings/` files) → AI extraction per document (`iti_ai_call()` action `booking_gate`, cached by Dropbox
  `content_hash`, passports / DOB never kept) → deterministic evaluation (`BG_ISSUES` table: blocking vs warning; transfers
  never block) → `booking-check.html` in the folder → Booking follow-up lines type `gate` (source `gate_check`) → memo to the
  booking person. Tables `booking_gate_runs` / `_docs` / `_cache` (migration 083, also lazy `bg_schema()`).
- The gate (`booking_gate_check()`): PROGRESS → DEPOSIT / BALANCE / BALANCE-CASH / PAID refused while the latest run is not
  passed / overridden or is out of date — BackOffice Rename + Change status, invoice "Update Folder", request edit form, Agent
  API `rename_folder` / `update_folder_status` (409, also dry run). Java endpoints: after the fact (timeline + memo + run).
  Enforced by default (Roberto, 13 Nov: a real test needs the block); `BOOKING_GATE_ENFORCE` false in config = shadow mode.
  Gated = a folder without a payment tag getting its first one (PROGRESS / PROVISIONAL / no tag → DEPOSIT…): no way round.
  Force unlock: rdesibi only, reason, timeline + agent_audit_log.
- api_update_status.php: the lookup + update + JSON reply ran twice (duplicated block since the first commit) — removed.
- UI: "Booking check" panel on the request page and on Booking follow-up filtered on a request (`assets/booking_gate.js`,
  endpoint `booking_gate.php`, which is also the admin cost page); badge in the CK tracker Pipeline column.
- Worker `cron_booking_gate.php` (cron-job.org every minute, `CK_CRON_TOKEN` / `MEMO_CRON_TOKEN`).
- Agent API: `gate_status`, `gate_run`. `booking_check`: services carry `cost`, evidence `hash`; Calc annotation rows (Cavalli
  row 22) are attached to the service they name with an info note. Calc reader: `stay_cost` / `act_cost` per day.
- Route rule (Cavalli, 13 Nov): last airport of the Calc row = destination, compared with the document's last STA airport;
  the amount is checked only after date, route and pax match. Test: `tools/tests/booking_gate_test.php`.

## 2026-11-13 — Stable Dropbox folder link (folder id), self-healing path, orphan check

- `requests.dropbox_id` (migration 082, also lazy `fl_schema()`): the Dropbox folder id, unchanged by move / rename.
  Saved on create (Hub, Agent API, Java GUI endpoint), Confirm Safari, Rollback, re-link (rename_folder, request page).
- `includes/folder_link_service.php`: `folder_heal()` — stored path, else the id → rewrites `dropbox_url` /
  `practice_code` (a moved group: every member + `group_folder`), timeline `folder_relinked`; suffix ≠ Hub status →
  warning + memo `folder-status:<id>`, status untouched; deleted id → clear error. Wired into the Calc reader / fill,
  passports, ITI document save + ref number, attachment save, copy programs, confirm, rename, payment-tag rename,
  invoice Update Folder, postpone, request_resume, request page Re-link, bulk Re-link Folders.
- Backfill (`folder_ids_backfill`, Re-link Folders page), nightly orphan check (`ck_cron.php` after 05:00 →
  memo `folders-orphans`; `folders_orphans`), `archive_cancelled` → `/001_Safari/00_CANCELED/00_<trip year>/`.
- Test: `tools/tests/folder_link_test.php` (SQLite + Dropbox stub, the two cancelled 2027 folders of 13 Nov).

## 2026-11-13 — CK tracker: SafariCheck reads the ITI programme from its PDF in the folder
- A direct client gets the ITI programme as `<Ref. Number>.pdf`, not a Word: a booking whose programme was a
  proposal not marked Confirmed (e.g. NicolaMarta, #123) got "Word file not found" although the PDF sent to the
  client was in the folder.
- `iti_ck_export.php`: `?action=iti` also returns `documents` — the skipped programmes with a start date, with full
  data; `doc_names` now lists the `.pdf` names too (`<ref_number>.pdf`, `<Title>_<LANG>.pdf`). Hashed in the fingerprint.
- safariagent `iti_program.choose()`: after final / Confirmed / final from another Calc, a `documents` programme whose
  own file is at the top of the folder (GRP: client sub-folder, PDFs there now staged as placeholders) is used,
  noted "proposal, not marked Confirmed; its file … is in the folder". "Word file not found" says to save the PDF too.

## 2026-11-12 — Draft .eml out of mails/ into old/
- Rule (Roberto): a booking folder's `mails/` holds real mails only; Cowork's draft copies (`.eml` with `X-Unsent: 1`) go to
  `old/`. Draft = `.eml` + `X-Unsent: 1` in the header block (64 KB Range read, CRLF files included) — never by name.
- `modules/leads/includes/drafts_service.php`: `drafts_cleanup()` (Agent API `drafts_cleanup`, BackOffice page
  `drafts_cleanup.php` "✉ Drafts out of mails/", admin): dry run unless confirm; `/001_Safari` (+ `00_YYYY`, `00_CANCELED`, group
  members) and `/<year>` inquiry folders; parallel Dropbox listing in chunks, ~100 s per call, `next_offset`; moves to `old/`
  with "(2)" on a clash, never deletes; timeline note on the request; page runs also in `agent_audit_log`.
- Readers skip drafts: "Set expiry" proof list, `expiry_override_proof` check (draft refused), and `followup_save_eml`
  (`staff_mail_save_eml`, page upload, Booking mail "Save as proof") refuses to write a draft into `mails/`.
- No Hub code writes draft `.eml` into booking folders (drafts are made by Cowork in `Exchange/Draft-mail`): nothing to change there.
- Live dry run (read-only): REMCO1108 / request 2882 → 9 drafts, `2026-10-22_Uzuri_P247-P248 extension to 30-11.eml` kept;
  `/001_Safari` = 1755 folders, ~96 per 40 s. Tests: `tools/tests/drafts_cleanup_test.php` (25 checks).
- Not done yet (handoff §4, after Roberto's first run): weekly automatic move in the cron + count in the memo digest.

## 2026-11-12 — Booking mail: "Save as proof & set expiry" (handoff §5)
- Thread view (admin, reason already given to open it): on each mail received from the supplier, "📅 Save as proof & set
  expiry" → date confirmed in the mail + optional name → Check (dry run: path, passport attachments removed) → Save. The mail
  is saved as .eml into the line's booking `mails/` (eml_sanitize.php) and the line's expiry set with it as proof —
  `bm_save_proof()` → `followup_set_expiry()`, same rules as the follow-up page; logged in `mail_access_log` (`save_proof`).
  `api/booking_mail.php` action `proof`. Mailbox only read. Off until `BOOKING_MAIL_LIVE`, like the rest of Booking mail.

## 2026-11-12 — Booking follow-up: tabs — Provisional as default, Transfers apart
- Hotels, flights and balloons fill up, transfers always have availability: transfer lines (e.g. REMCO1108's two Zanzibar
  transfers next to Uzuri) no longer hide the provisional bookings. One mapping, `followup_tab_of()` (page, counts,
  `followup_list`): Provisional (default) · Transfers · Tickets · Groups · Docs / Calc (everything else — no line lost) · Problem ·
  All open · Closed. Live data on 12 Nov: 31 + 35 + 2 + 11 + 34 = 113 open.
- A transfer still open ≤ `FOLLOWUP_TRANSFER_ALERT_DAYS` (30) before its date is in Provisional too ("Transfer ≤ 30 d");
  the memo digest lists transfers only under that rule ("Transfer non confermati entro 30 giorni").
- Each tab: count + red badge of its urgent lines. "Expiring ≤ 7 days" counts Provisional-tab lines only. The tab is kept only
  in the URL (`?tab=`); the plain page opens on Provisional; a link to one booking opens the first tab that has its lines.
  The old "Checks" tab is gone: the "Check findings open" card opens All open filtered on Claude check (`?type=ck` too).
- Agent API `followup_list`: `tab` (default `all`), rows carry `tab`, `tabs[]`, `transfer_alert`.

## 2026-11-12 — Booking follow-up: manual expiry when the supplier extends by mail
- Suppliers often extend a provisional hold by mail without a new pro-forma (real case REMCO1108, Ngorongoro Uzuri P247/P248:
  pro-forma of 19/10 expiring 30/10, hold confirmed by mail to glady@ on 22/10 until 30/11): the line stayed "Provisional
  expired / URGENT". Migration `081_followup_expiry_override.sql` (also lazy, `followup_schema_override()`): `booking_followups`
  + `expiry_override`, `expiry_override_by`, `expiry_override_at`, `expiry_override_proof` (relative to the booking folder).
- Effective expiry `COALESCE(expiry_override, expiry_date)` (`followup_effective_expiry()`): provisional / expired, deadline and
  priority (`followup_due()`), "URGENT / d late", stat card "Expiring ≤ 7 days", memo digest ("proroga via mail"), request view,
  CK tracker `_CK` block text (`ck_pipeline.php`), `followup_list` (`expiry_date` effective + `doc_expiry_date`, `expiry_override {…}`).
- Scan (`followup_apply()`): keeps writing `expiry_date`, never the override; a document with expiry ≥ the override clears it
  (event "override superseded by <file>"); Confirmed → `auto_confirmed` as before; a past override is expired / urgent again.
- Page: expiry cell "30 Nov 2026 (by mail)" with who / when / proof link on hover, document expiry struck through
  ("pro-forma: 30 Oct"); "📅 Set expiry" (module `booking_followup_edit` or admin): date + proof required — a `.eml` already in
  the booking's `mails/` (listed) or uploaded and saved there (`AAAA-MM-GG_<Supplier>_<Ref> extension to DD-MM.eml` from the
  mail's Date header). `api/followup.php` `mails`, `set_expiry`; logic `followup_set_expiry()`, `followup_proof_files()`,
  `followup_save_eml()` (shared with the Agent API).
- Agent API: `followup_update` + `expiry_override` / `expiry_override_proof` (dry run unless `confirm`, proof must exist);
  new `staff_mail_save_eml` (POST, dry run unless `confirm`; raw message → `<booking>/mails/`, mailbox untouched, passport
  attachments replaced and numbers masked by `modules/operations/includes/eml_sanitize.php`; reason required, `api_save_eml` log).
- Test: `tools/tests/followup_expiry_override_test.php` (SQLite + stubs, 54 checks).

## 2026-11-10 — Price levels RACK / STO / STOSPEC; sample clean-up follow-ups
- `includes/price_level_service.php`: `agencies.price_level` (rack | sto default | stospec | custom) + `custom_markup` (lazy columns),
  12 % floor, GRP STOSPEC 16 %. Hub Agencies (column + edit), request page "Price level" (direct client → RACK), Agent API
  `list_agencies` / `update_agency`.
- `get_rates` (`calc_program_prices`): season folder `/Agenzia/2026-27/` first (the root Nyumbu_Calc still had the old prices),
  sample Calc codes accepted, per sheet `cost`, `stospec` (cost × 1.14 ÷ pax, up to 5), `sto_formula` / `sto_check`.
- `iti/includes/iti_price_service.php`: new personal programme from a sample with a Calc code → price table 2–6 pax at the level +
  notes in 5 languages (single, teen / child, high season 35 USD, valid until 31 Dec 2027; ITI settings `price_valid_until`,
  `price_season_supplement`). `iti_create_personal` `price_level`; Hub "Create from sample" of a request fills it too.
- Clean-up page section 6: #29 day 4 free text → game-drive activity (5 languages); 199 / 250 inclusions translated from the other
  samples; "programme" → "program" in English inclusions (samples + standard rows).
- Docs: AGENT_API, `docs/ITI_module_reference_EN.md` (now in the repo: transfer catalogue, price levels), skill sales-agent.

## 2026-11-10 — ITI samples clean-up, transfers from the catalogue in every language
- Dry run (Agent API, read-only) of the 25 samples: "shared arrival transfer" sentence on day 1 of 12 private samples (it/en/fr;
  no sample has any es/de narrative); group samples 199/200/201 with client name / date in the en/fr titles and "private safari"
  in the en/fr intro; 36 distinct free-text transfers, Italian only. `iti_transfer_routes` was **not** empty (~96 routes from
  `iti_import_transfers.php`), but its durations disagreed with the samples (Roberto: the sample texts win).
- New `includes/iti_transfer_service.php`: route labels per language (written `label_<lang>` or generated: short place names +
  via-point + duration), `game_drive` flag ("with a game drive on the way"), the shared-sentence strip. Lazy columns:
  `iti_transfer_routes.via_destination`, `label_<lang>`; `iti_day_transfers.transfer_route_id`, `game_drive`.
- Documents (`iti_doc_data`): a linked transfer prints its label in the document language; a free text prints only in the
  program language or with its translation, else it is left out and listed in `missing_texts` (type `transfer`). Private
  safaris never print the shared-transfer sentence (group safaris keep it).
- Hub editor: transfers picked from the list (labels in the program language, game-drive variants for park → park routes);
  free text still possible. Transfers & Flights page: via + labels per language.
- Agent API: day items `transfers: [{transfer_route_id, game_drive}]`; `iti_transfer_routes` returns labels;
  `iti_create_transfer_route` takes via / labels; new `iti_update_transfer_route` (dry-run unless confirm).
- New admin page `modules/iti/sample_cleanup.php` (logic `includes/iti_sample_cleanup.php`): dry run → Apply per section —
  shared sentence, group titles, new private sample NYUMBU SAFARI (copy of 199, code Nyumbu), catalogue durations / new routes,
  sample transfers → routes (+ flights split out of "volo …" texts). Not applied yet.

## 2026-11-06 — Roberto Capri deactivated; agent "Roberto" = Roberto De Sibi
- Checked: agent 14 "Roberto" (folders `-Roberto`) was already linked to user 1 `rdesibi` (`users.agent_id = 14`), so the
  booking mail of e.g. request 3181 is signed Roberto De Sibi / Reply-To info@ without `sign_as`. The Capri signature came only
  from `sign_as: "roberto"`, which was Capri's username.
- DB (no migration): user 15 Roberto Capri → `is_active = 0`, username `roberto` → `roberto.capri` (history kept; agent 9
  was already inactive). He can no longer log in (`auth.php` / `api_login.php`), `sign_as: "roberto"` now 404s.
- Inactive users no longer sign or receive mail as the request's agent: `is_active = 1` added to `agent_user_for_agent()`
  (agent_api.php), `pp_agent_email()` (postpone_lib.php, booking Cc), `inv_sales_contact()` (invoice Cc), `predep_sender()`
  (Travel info), `api_get_agent_email.php` and the memo reminder cron (`cron_reminders.php`). Before, they fell back to an
  inactive user (`ORDER BY is_active DESC`). New-request / reassign notifications already filtered active users; Sales Response
  sellers and the memo digest never included Capri.
- Capri still owns 75 requests (agent 9: 10 Booked, all travelled and `_CK`; 65 old Inquiry) — not reassigned, Roberto decides.
- `docs/AGENT_API.md`: `sign_as` is the username (`rdesibi`), not needed for agent "Roberto".

## 2026-11-02 — Credit notes in the Agent API
- New actions `list_credit_notes`, `create_credit_note`, `apply_credit_note`; `get_invoice.credit_notes[]` with applied, remaining
  and `applied_to[]`. Logic in `invoice_service.php` (`cn_create`, `cn_apply_plan`, `cn_find`), shared with `cn_add.php` / `cn_view.php`.
- Credit note status `Issued` → `Partially applied` → `Applied`; payment method `Credit note` for applied credits.
  **`migrations/076_credit_note_applied.sql` must run before the deploy:** `sql_mode` is not strict, so without the new ENUM value
  the method would silently be stored empty. It also updates what was applied already (CN-2026-0006 → Applied, payment 838).
- Credit note page too: same-currency credit pays the exact amount (no more floor to the unit; floor only with a rate); cancelling
  a payment made with a credit note gives the credit back; no new credit note on a cancelled invoice; issue / apply / cancel go
  in the request timeline; applying closes payment memos. The refusals over balance, other currency and second application are API only.
- Request value (`sync_request_value`): credit applied to an invoice of the same request is no longer subtracted. Credit that is not
  applied, or applied to another request, still is. No stored value changed when this went in.

## 2026-10-25 — Dropbox conflicted copies: nightly check
- Calc kept open in Excel on one PC while another PC or the Hub saves it → Dropbox "conflicted copy" (all PCs share one
  Dropbox account, so Dropbox file locking cannot help). New nightly run, started by the existing `ck_cron.php` job
  after its reply (works 01:00–07:00 EAT; standalone `conflicts_cron.php` also available), logic `includes/dbx_conflict_service.php`, page `dropbox_conflicts.php`
  ("🔀 Conflicts" in the Lead Tracker menu), Agent API `dropbox_conflicts` / `dropbox_conflicts_run`.
- Each copy in `/001_Safari` (not `old/`, not the top-level archives `00_…` / `2022` / `99_office`) is compared cell by cell with the original and its
  Dropbox version history: copies that add nothing, or that changed other cells than the original (merged into it,
  `.xlsx`, ≤ 40 cells, ≤ 30 days old, emptying no cell, read back before and after upload), go to the Dropbox trash; the
  rest → memo + email to the booking's CK owner. Found by Dropbox search (the full tree, 56,000 files, took 2 min and
  lost the MySQL connection); rows keyed by Dropbox file id. First server dry run: 258 copies outside `old/`.
- **Not live yet**: until `DBX_CONFLICTS_LIVE` is set in `includes/config.php` the run only analyses. To do on the
  server: add the cron-job.org job, check the page after a night, then set the constant.

## 2026-10-25 — CK procedure, "?" links, "Group closed"
- New office procedure **CK AND BOOKING FOLLOW-UP** (Dropbox `/Operations/OfficeProcedures`, Word source in `orig/`, same
  layout as the other procedures, English then Italian): listed by the procedures page automatically.
- "?" links: `procedures_map.php` keys `ck_followup` (page 1) and `ck_payments` (section 6, page 2); on Booking follow-up and
  the CK tracker (next to `folder_status`), and `ck_payments` on Payments. `proc_help_link($key, $base)`: `$base` for pages
  outside `modules/leads/` (Booking follow-up now loads `modules/leads/config.php` for the Dropbox listing, as its API does).
- **Group closed** (migration 075, also created by `ck_ensure_schema()`): `ck_folders.group_closed_at` / `group_closed_by`,
  `ck_events` `group_closed` / `group_reopened`. `ck_is_group_folder()` (GRPnnnn, Diamante / Panorama, GRUPPO, `_PROVISIONAL`,
  folders used as `group_folder`). `_CK` on a group not closed is refused everywhere the provisional block applies
  (`ck_pipeline_block()`: CK tracker Set CK, Rename…, `rename_folder` 409, request edit) with "Group not closed: mark it closed
  in the CK tracker first"; `ck_pipeline_block_message()` words both reasons. CK tracker: group state + "👥 Group closed" /
  "↩ Reopen group" (admin, CK owner, booking owner), "Blocked" tile counts open groups too. Agent API: `ck_status` `is_group`,
  `group_closed`, `group_closed_at`, `group_closed_by`; new `ck_set_group_closed`. Digest: groups arriving ≤ 60 days not closed.

## 2026-10-25 — CK owner default = the seller of the folder
- `ck_owner_rule()` defaults to `seller` (was `fixed:rdesibi`; `CK_OWNER_DEFAULT` in the server config still overrides).
  Seller = the last name in the folder's `(…)` tag that is a Hub user (`ck_seller_names()`, `ck_seller_user()`):
  username or first name, channel / destination tags and `TZ`/`KE` suffixes skipped; "Roberto" in a tag = `rdesibi`
  (`CK_OWNER_TAG_ALIASES`; Roberto Capri is `roberto`). Sellers who left: `CK_OWNER_LEFT` in the server config
  (`['sultan' => 'saruni', 'micky' => 'saruni']`). Not matched → no CK owner ("not assigned"); CK tracker tooltip names the
  tag's seller, Owner filter "No CK owner". Owners set by hand and open sales lines keep their owner.

## 2026-10-25 — Booking follow-up: Claude transfer findings merge with SafariCheck lines
- Bug (Buffone, request 2802): `ck_findings_upsert` `transfer_missing` 5 / 10 Feb (supplier Iddi, "ZNZ airport → Z Hotel")
  came back as `would_add` next to the open SafariCheck lines 187 / 188 ("Transfer 05 Feb · Karatu-Ark-ZNZ") — the match
  still required the same supplier / service words. `followup_service_match()`: transfers and activities match on request +
  type + date; stays keep the lodge match. On merge the line keeps its owner and gets `claude_check` in `sources`.
- `followup_service_type()`: SafariCheck issues typed from the code (`sc_transfer` → transfer, `sc_flight` → flight,
  `sc_dates` → dates, others → stay). `followup_backfill_keys()` (once, flag `backfill_keys_2`): service_key recomputed on
  open lines without one and on every open SafariCheck line. `followup_list` rows show `service_key`.

## 2026-10-25 — One pipeline: CK tracker + Booking follow-up
- **Migration 074** (additive; `followup_schema()` does the same on first use): `booking_followups` types `safaricheck` and
  `manual`, columns `sources` (JSON: the checks still reporting the line), `service_key`, `due_date`, `due_reason`; table
  `booking_followup_meta`. The first scan / page view after deploy (`followup_backfill()`, once) writes the SafariCheck points of
  every upcoming booking's last check, and gives the open lines their service key, deadline and — when nobody owns them — their
  default owner.
- **One list**: every check writes into `booking_followups` (supplier / ticket / group scans, SafariCheck, Claude check,
  staff). A finding about a service another check has open (`followup_service_match()`: same request + audience, same supplier
  ref or same service type + date + supplier, initials too) joins that line's `sources` instead of a new line; a check that
  no longer reports it leaves `sources`; the line closes when none is left. A confirmed supplier document clears every
  "provisional" source of that service (`followup_clear_confirmed()`). `followup_apply()` rewritten for it.
- **SafariCheck booking points** → lines `type: safaricheck` when the runner posts a result (`ck_sc_booking_points()`,
  `CK_SC_BOOKING_POINTS` in `ck_lib.php`: stays, transfers, flights, dates, pax; naming / document points stay in the CK
  tracker). Ticking a point in the SafariCheck report closes its line (`ck_confirm.php`).
- **Owner on insert for every check** (booking → booking owner, sales → CK owner, accounts → Roberto); never reassigned.
- **Deadlines** (`followup_due()`): provisional expiry, supplier payment (check-in − 30 days; Orangi always; other lodges the
  days read in the document terms — `followup_classify()` reads `payment_days`, `FU_CLASSIFY_VERSION` 3, the office PC scan
  sends it), group release (arrival − 60), ticketing limit or flight − 7, else service − 14. Priority from the deadline:
  URGENT overdue / ≤ 7 days, HIGH ≤ 30. Default sort by priority and deadline.
- **Pipeline** (`modules/leads/includes/ck_pipeline.php`): stage confirmed → booked → issues → ready → ck, nearest deadline,
  days since the Claude check, `needs_check` / `next_check_reason` (first check after 7 days booked, re-check at 60 / 30 days
  before arrival). CK tracker: "Pipeline" column, row colour red / amber from the lines' priority (else the SafariCheck
  colour), view + tile "To check", tile "Blocked".
- **`_CK` blocked while a booking is provisional** (no override): `ck_set_marker()` (CK tracker button disabled with the
  reasons), `folder_rename()` (BackOffice Rename…, Agent API `rename_folder` → 409, also on the dry run), request edit form.
- Booking follow-up page: deadline under the priority, "found by" chips, filter "Found by", tab "Checks" (Claude check +
  SafariCheck), link to the CK tracker row and the booking-check report on every line of the booking, "＋ Add line" (manual
  lines with an editable deadline).
- Agent API: `ck_status` (`pipeline_stage`, `open_lines`, `open_by_audience`, `open_by_source`, `next_due_date`, `needs_check`
  filter + `next_check_reason`, `ck_blocked`, `ck_blocked_by[]`, `last_claude_check_at`, `last_safaricheck_at`),
  `ck_findings_upsert` (`merged[]` / `would_merge[]`, `cleared[]`, `service_type`), `followup_list` (`source`, `due_before`;
  rows with `sources[]`, `due_date`, `due_reason`), `rename_folder` (409 block), `followup_upsert` (`payment_days`).
- Memo digest: section "CK findings" → "Bookings pipeline" (URGENT lines by owner, CK blocked by provisional bookings ≤ 60
  days, first checks due).

## 2026-10-25 — CK owners, booking owners and CK findings in Booking follow-up
- **Migration 073** (additive; `ck_ensure_schema()` / `followup_schema()` do the same on first use): `ck_folders` gets
  `ck_owner_user_id`, `booking_owner_user_id`, `owners_updated_at/_by`, the cached default booking owner
  (`booking_owner_auto_id/_text/_at`) and the last booking check (`findings_checked_at`, `findings_report_path`);
  `booking_followups` gets type `ck`, `audience` (`booking` / `sales` / `accounts`, NULL = booking), `issue` VARCHAR(40)
  (was ENUM), `doc_status_text` VARCHAR(500), close reason `auto_resolved`.
- Owners (`ck_lib.php`): CK owner default from `CK_OWNER_DEFAULT` (`fixed:rdesibi` when not set; `seller` = the user
  linked to the request's agent, `CK_SELLER_HANDOVER` for sellers who left); booking owner default = the name most
  often in the Calc CHECKED column among the stays (read through the cached `ops_calc()`, `OPS_CALC_VERSION` 4 adds
  `checked`). CK tracker: two owner columns (grey = default, inline select of every active user for admin and the row's
  owners), owner filter (me / user / no booking owner), "📌 N findings open" link, warning when setting `_CK` with
  open lines. Owner changes logged in `ck_events`.
- CK findings: `followup_ck_upsert()` — the findings of a booking check replace the booking's open ck lines (new →
  default owner by audience, missing → `auto_resolved`, resolved but still reported → re-opened); passport numbers
  stripped. `followup_ck_drafts()` — one English mail draft per owner, nothing sent.
- Booking follow-up: owners open to **every active user** (no more Glady / Lydia only); the current owner of a line
  works it without the module; reassign / not relevant: admin or the current owner. Tab + stat card "CK findings",
  filter "For" (audience), report link on ck lines; request view shows ck lines.
- Agent API: `ck_status` adds `ck_owner`, `booking_owner`, `open_findings`, `open_followup`, `ck_ready`,
  `findings_checked_at` (+ `owner` filter, `owners_pending`); new `ck_set_owners`, `ck_findings_upsert` (both dry-run
  unless confirm), `ck_findings_drafts` (read-only); `followup_list` accepts `type=ck`, `audience`; `rename_folder`
  warns when adding `_CK` with open lines. Memo digest: section "CK findings" (new by owner, open > 3 days, arrivals
  < 60 days).

## 2026-10-15 — ITI activities editable from the Agent API; documents print catalogue texts only in the programme language
- Agent API: `iti_activities` returns `name_<lang>` / `description_<lang>` for the 5 languages + `name_langs[]` /
  `description_langs[]` and takes `missing=name_<lang>|description_<lang>` (like lodges / destinations); new `iti_activity`
  (`activity_id` → the row) and `iti_update_activity` (`activity_id` + `fields`: `name_<lang>`, `description_<lang>`,
  `activity_type`, `destination_id` (null = generic), `duration_hours` → `changes {field: {from, to}}`, dry-run unless confirm).
  Logic in `modules/iti/includes/iti_content_service.php` (`iti_cs_activities` / `iti_cs_activity_row` / `iti_cs_update`);
  `iti_pb_activities()` removed. No migration: the 10 language columns were already there (SHOW COLUMNS, 15 Oct).
- Documents (magazine web, PDF, Word, guide sheet — all built from `iti_doc_data()`): the name / description of an activity,
  lodge or destination missing in the programme language is no longer replaced by the English one; the box is left out
  (`iti_doc_own()`), and `iti_doc_data()['missing_texts']` / `iti_program` `missing_texts[]` list the gaps. The programme's
  own texts keep the fallback.
- `iti_create_activity` no longer copies the first name into the languages not given (that hid the gap).

## 2026-10-14 — Booking follow-up: groups 60 days before arrival (+ ARK-ZNZ seats)
- New line type `group` (tab Groups, card "Groups to finalize", Run check "Groups"): every GRP folder, Il Diamante set
  departures and private groups tagged `_PROVISIONAL` arriving within 60 days. `group_to_finalize` collects client
  sub-folders, the Excel (RECAP + client sheets, or the Panorama workbook: pax, rooms), supplier blocks ("block 3 double
  rooms (6 adults)"), documents still provisional and names TBA, for the booking team to release / confirm and finalise.
  `group_znz_flight`: seats on the Zanzibar flight invoices ("Count: Adult: 4", "2XAdult") vs pax with ARK-ZNZ in their
  Calc sheet, ticketing time limit as expiry. A group closed by staff is not re-opened by the check.
- Classifier: block / rooms notes, names TBA, flight seats and direction (towards Zanzibar only), ticketing time limit;
  tested on the group folders of Oct 2026 – Aug 2027 (GRP2710: 4 seats = Ferri 2 + Pizi 2; Savannah collective GRPs:
  0 client folders vs the Orangi block). `followup_upsert` keeps every document sent (also groups without a confirmed
  request); the office PC scan runs the group check after sending. Cron `&type=group` daily. Migration 070 (or on first use).

## 2026-10-14 — Booking follow-up: provisional bookings + missing domestic tickets
- The 9 Oct Excel of supplier bookings still provisional went back and forth by mail untouched. Now one page,
  Operations → 📌 Booking follow-up (`modules/operations/booking_followup.php`, also on the Hub home, the Lead Tracker
  bar and the Operations tabs): stat cards, tabs All open / Provisional / Tickets / Problem / Closed, filters (owner incl.
  nobody, priority, supplier, trip month, search), Take in charge, inline contacted / status / notes, history per line,
  "Run check now". Everyone logged in can view; edits need the new module `booking_followup_edit` (Admin → Roles,
  "Booking follow-up (edit)"; added to the list in `admin/roles.php`, not in the server `MODULES`); admin also reassigns
  and closes as not relevant. Request page: a "Booking follow-up" box with the booking's open lines (GRP: the group's).
- The check (`modules/operations/includes/followup_service.php`): supplier documents in `<booking>/invoices/` (not `old/`)
  of confirmed trips not ended, classified by `followup_classify.php` (ResRequest "Reservation Status: Provisional
  (Expires …)", Orangi vouchers Confirmed with "x rooms provisional" notes, TNS / Sopa "will expire on", AeroCRS flight
  "Request", "Status: OPTION" …; tested on the 410 PDFs of the current trips, with and without pdftotext -layout); tickets
  from `ops_flight_tickets_report()` (flights in the next 14 days, no ticket file). Upsert by dedupe key, staff fields never
  touched, auto-close (confirmed / ticket saved / trip ended / not found), re-open when still provisional, every change in
  `booking_followup_events`. Tables: migration `069_booking_followup.sql` (or created on first use).
- BlueHost cannot read PDFs (no pdftotext, no Composer): the server supplier scan says so and reads nothing new.
  `tools\followup_local_scan.bat [--confirm]` reads the PDFs on the office PC (Git's pdftotext) and sends them to the new
  Agent API action `followup_upsert`. Agent API: `followup_list`, `followup_scan`, `followup_update`, `followup_upsert`
  (dry-run unless confirm). Cron `modules/operations/followup_cron.php` (tickets daily, supplier Monday). Memo digest:
  section "📌 Booking follow-up" (new, problems, not taken in charge > 2 days, expiring ≤ 7 days, tickets ≤ 7 days).

## 2026-10-13 — CK tracker: SafariCheck reads programmes built in ITI
- SafariCheck (cloud runner) only read a Wetu Word: a booking whose programme was made in ITI got
  "Word file not found", and an ITI Word export (no Wetu tables) would give false reds.
- `ck_agent_api.php ?action=iti`: the ITI programme of the folder's requests — the active final one(s),
  else the newest personal one, with a start date; GRP: per client sub-folder — as SafariCheck data
  (stays night by night with meal basis from the day flags, room type, pax, adult/teen USD price from
  the price table, internal flights, exclusions). Shared logic: `modules/iti/includes/iti_ck_export.php`.
- safariagent (`iti_program.py`, `run.py`, `ci_check.py`): the ITI programme is checked when the folder
  has no programme `.docx` or the `.docx` is its ITI export; a Wetu Word still wins. The report notes the
  source; programme changes change the fingerprint (nightly re-check).
- Which programme is the booking's (same day, second step): only active finals generated from a Calc in
  `/001_Safari/` (a final generated while the request was still in `/2026/` does not count) and programmes
  marked Confirmed in ITI; `?action=iti` returns them as `programs` (`chosen_by` final / confirmed) and the
  others as `skipped` with the reason. The runner takes the final from the Calc it checks (file name; the
  folder is not compared, it is renamed as tags change), else the one Confirmed programme (several = red),
  else a final from another Calc (yellow); with none, "Word file not found" lists the skipped ones.

## 2026-10-09 — Incoming approve: channel + agency, shared folder name
- Bug: approving an Incoming lead never stored `agency_id` and stored `channel` only when the folder
  field was empty — but the form always pre-filled it, so almost every approval got `channel = NULL`.
  Agency leads got their "(Agency-Agent)" tag only by hand-typing it into the folder name (#2923).
- `staging.php` approve form: Channel (Direct / Agency / SB / Other, default Direct) and, for Agency, the
  searchable agency picker with ➕ Add (as `request_add.php`; agency mandatory). The folder preview follows
  channel / agency / agent; a hand-edited name is marked "edited by hand" (↺ rebuild) and is the only case
  where `folder_name_override` is sent. Eleonora Ongaro referral flag only for Direct (still "(Agent-EleonoraOngaro)",
  channel direct).
- `staging_action.php` approve now goes through `bs_create_request()` (own Dropbox / INSERT / notify code
  removed): stores `channel` + `agency_id`, folder built by `bs_request_folder_name()`, logs the
  "Request received" timeline event, CustomerInfo.txt gets the CUSTOMER block like New Request. The service's
  duplicate check is skipped (the operator reviewed the drawer flags; the lead would match itself in `lead_staging`).
- `booking_service.php`: `bs_request_folder_name()` takes an optional direct tag (default "Drct");
  new `bs_folder_name_error()` (Name(Tag), exactly one "(…)" tag at the end, no "/" or "\");
  `bs_create_request()` options `direct_tag`, `folder_name` (validated), `initial_request_optional`.
- `tools/backfill_request_channel.php`: reads the LAST "(…)" tag (broken double-tag names); direct also for
  `(RobertoCapri)`, any `EleonoraOngaro` tag and `(Nuru-Trekk|Trek|Tekk)`; `--list` prints each row filled.
  Then also `(Roberto-Trek)` direct; agent-first tags `(Sultan-Yeadimtravel)`, one-token `(SouriTrip)` /
  `(GoWorld_Alex)` read as agencies; aliases AVIT, Adriana, Avventure, Areatour, SouriTip, FedericaKailas.
  Run on the server 9 Oct: 118 requests filled in three runs (87 direct, 31 agency), 534 still NULL (mostly one-word
  `Client(Agent)` folders, agency spellings with no agency record, no folder). NULL-id lists kept in
  `~/channel_null_ids_20261009*.txt`.

## 2026-10-09 — Re-link a folder moved outside the Hub; agency edit; customer-name guard
- `rename_folder` / BackOffice "Rename…": new `current_path` (re-link a folder moved or renamed outside the
  Hub, e.g. #2923) and `rename_files` (also the `NN_<old name>…` Calc / Word files). Shared code in
  `folder_service.php` (`fs_rename_validate`, `fs_relink_resolve`, `fs_file_renames`, `fs_allowed_roots`).
  A re-link to Booked sets `confirmation_date` / `start_date` (no Rollback: no confirm snapshot). "Folder not
  found" suggests `current_path` with up to 3 candidates; the BackOffice form reopens with the path field.
- `update_request`: `agency_id` / `channel` (folder not renamed; warning with the suggested name,
  `bs_agency_tag_hint()`). Edit Request: Channel + Agency fields (admin/manager).
- Customer name guard (`bs_customer_name_error()`): no `( ) [ ]` in the name — New Request (inline),
  `create_request`, Incoming approve, Edit Request, Java `api_create_request.php`. Incoming approve also
  refuses a typed folder name with more than one `(…)` tag.
- `bs_camel_case()` keeps mixed-case words (`Luca DeSanctis` → `LucaDeSanctis`, was `Lucadesanctis`); Incoming
  approve and `api_create_request.php` now use it instead of their own copies.

## 2026-10-09 — Invoice PDF: one layout for the page and Dompdf
- `modules/invoices/includes/invoice_html.php` is now the only invoice / credit note layout (tables + class
  CSS, no flex / grid): `invoice_pdf.php` and `cn_pdf.php` (Print / Save as PDF) and Dompdf
  (`inv_pdf()` → API `save_invoice_pdf`, `api_send_invoice_email.php`, `invoices_zip.php`) render the same body.
- Dompdf PDFs now look like the printed page: logo + "Invoice", BALANCE DUE, issuer block, BILL TO, dates
  (Terms / Due Date only when set — no more "Due Date: —", no Currency row), ITEM & DESCRIPTION, Sub Total /
  Total / Payment Made / Balance Due, NOTES and TERMS & CONDITIONS side by side; SH: AfrAsia bank details per currency.
- The design follows Chrome's print (background graphics off): no dark table header or grey Balance Due fill,
  on screen too. SH bank-details block more compact (an SH invoice with 2 lines fits one A4 page) and never split.
- Dompdf uses Open Sans like the page: static TTF in `modules/invoices/assets/fonts/` (300 / 400 / 600 / 700,
  OFL), options from `inv_doc_dompdf_options()` (font folder in chroot, metrics cached in `sys_get_temp_dir()`).
  Checked against the Chrome print of SE-2026-0177: same column positions and line positions within 1–2 pt.
- `invoice_pdf.php` / `cn_pdf.php` now require login + invoices permission (`requireInvoiceAccess()`); before,
  any invoice or credit note could be opened by id without logging in. File name unchanged.

## 2026-10-09 — Agent API: Il Diamante group folders; update_request dry-run
- New `includes/group_import_service.php` (`gi_parse`, `gi_duplicates`, `gi_validate`, `gi_import`, plus
  `gi_plan` / `gi_move_plan` for the API): the logic of Import Group Folder, moved out of `import_folder.php`
  and `api_import_folder_parse.php` (same behaviour; pax / value now checked as numbers). An import now logs
  a "Group folder imported" timeline event.
- API `import_group_folder` (folder in `/001_Safari` → request, Booked / Balance; duplicate rules exact → 409,
  high → 409 unless `allow_duplicate`) and `move_group_folder` (`…/Diamante/2027-Groups/…_PROVISIONAL` →
  `/001_Safari/…_BALANCE|_DEPOSIT|_PAID`, optional `import` in the same call). Both dry-run unless `"confirm": true`.
- **Breaking for callers:** API `update_request` is now **dry-run unless `"confirm": true`** and returns
  `changes {field: {from, to}}` (on 7 Oct it changed pax / value of #3023 at the first call).
- API: Hub DB down → `{"ok":false,"error":"database unavailable"}` HTTP 503 instead of an HTML text
  (`includes/db.php`, flag `DB_FAIL_JSON`).
- Request view, imported groups (`group_folder` = `practice_code`, e.g. #3055, #3064): Dropbox folder no longer
  shown as `<folder>/<folder>`; CK box says "not in the CK tracker yet" instead of "not in 001_Safari" when the
  folder is in 001_Safari but not scanned yet. `req_folder_path()` fallback no longer doubles the name.
- Fix: renaming an imported group (Rename… / `rename_folder`, group payment tag in `grp_status.php`, `_CK`
  sync in `ck_lib.php`) wrote `dropbox_url = …/<new>/<old>` and left `practice_code` on the old name;
  now both follow the new name.

## 2026-10 — ITI ref number and file names = the copy_program Word
- Rule: a client programme's `ref_number` and every programme file saved in the booking folder are named
  like the Word `copy_program` copied there (`01_Name(Agency-Agent)_PumbaSafari`). Shared naming:
  `bs_program_file_name()` / `bs_copied_programs()` (`booking_service.php`).
- API: `iti_update_program` edits `ref_number` (max 60, no `\ / : * ? " < > |`); `iti_create_personal`
  derives it from the folder (exactly one copied Word, or `calc_file`; else 409 with the candidates);
  `iti_document` saves `<ref>.docx` / `<ref>.pdf` / `<ref>_Guida.pdf` (warning if no ref); `iti_program`
  returns `ref_number`. Documented in `docs/AGENT_API.md`.
- ITI editor: the header 💾 Save also saves Program Details when changed (+ unsaved-changes warning);
  Ref. Number validated; linking a request derives it with the same rule.

## 2026-10 — Agent API `rename_folder` (free rename, shared with BackOffice "Rename…")
- New `includes/folder_service.php`: the BackOffice free-rename logic (validation, `bo_do_rename`,
  CK tracker, `status_change` timeline — on every request of a group) moved out of `backoffice.php`
  into `folder_rename()` / `fs_rename_validate()` / `fs_rename_preview()` / `fs_rename_record()`.
  BackOffice "Rename…" and "Change status" use it; behaviour unchanged.
- API `rename_folder` (POST): `request_id`, `new_name`, `confirm`. Dry-run by default → `current`,
  `new_name`, `is_group`, `status_from_name`, `dropbox_path_old/new`, `warnings` (date tags malformed or
  out of order, `MM_DDMON_` prefix ≠ START, `_CK` not last, tags dropped, Calc dates ≠ new name).
  With confirm: Dropbox + Hub (name, URL, status/payment_status from the suffix) + CK + timeline.
  No email. Documented in `docs/AGENT_API.md`.
- Fix (UI + API): the folder is located by its stored `dropbox_url` first, then Dropbox search —
  search lags after a rename, so a second rename in a row failed with "not found".
- Tested on request 530 (rename + back); first real use: 2608 END08SEP → END08NOV2026.

## 2026-09 — Kilimanjaro Calc templates → .xlsx, safari layout
- The 7 Kili templates in `/itineraries/Kili/it/Trekking/` (`*_CalcPrice.xls`) converted to
  `*_Calc.xlsx` with the safari Calc layout, so Safari check, Payments, fill_calc and "📊 Excel"
  handle them: TOT PAX B1 / Adults B2 / Teenagers B3 / Children B4 / Jeeps B5, Totals on row 30,
  Tot price / Deposit (30%) / Balance in F10:F12, rack / sto / single supp in H9:H11,
  teen / child price + discount in H6:H7 / H13:H14, guests from row 43. Trek parameters (days,
  porters, guides, cooker) stay in H1:I4; the trek cost block is G33:H45.
- Formula changes: trek costs and hotels count all pax (B1, was adults only — children were
  ignored); Total Price `=SUM(B7:B8)*(1+D1)` (bank commission counted once — B7 already holds it);
  Price pp TO divided by TOT PAX; deposit 30% of Tot price (was 30% + 1.5% bank commission).
  With adults only, every computed value is unchanged (checked sheet by sheet).
- `std_programs.php`: Trekking programs copy the new files as `…_Calc.xlsx`. The old `.xls` are
  still in the folder — archive them once this is deployed.

## 2026-09 — "📊 Open Excel" link next to "📂 Open folder"
- BackOffice, Payments and Request view: new link that opens the booking's quotation Excel
  (`savannah://open?path=<folder>&open=calc`). The local handler picks the file with the same rule
  as `fill_calc`: top-level `*_Calc.xlsx` (Office `~$` lock files skipped), else any
  `.xlsx/.xlsm/.xls`; if several, the highest leading number wins. No Excel → it opens the folder.
  Also on every other "📂 Open": BackOffice contract / file-search folders, CK tracker, GRP groups.
  A GRP member's link carries `&up=1`: no Excel in the member's sub-folder → the group's Calc
  (same rule as Payments).
- `tools/savannah-open/savannah-open.js`: new `open=calc` mode; lists files via Shell.Application
  (JScript `Enumerator` over FSO `.Files` returns nothing on Windows 11 24H2). **Re-run
  `install.cmd` on each PC** to get it — an old handler ignores `open=calc` and just opens the folder.

## 2026-09 — ITI: import STO sample programmes (Wetu Word exports)
- `modules/iti/iti_import_sto.php` (button "Import STO" on Programs → Sample): reads the Wetu
  Word exports in Dropbox (`/itineraries/SafariClassic/it/Agenzia/2026-27/STO`) and creates Sample
  programmes — days, day titles and texts, transfers, activities, meals, included / not included,
  route (subtitle) and introduction (new `intro_<lang>` column). Fills lodge / destination
  descriptions only where empty; unknown lodges/places kept as free text. Preview before import;
  re-import replaces (tracked by new `source_ref` column). Parser handles Italian-localised Word
  styles (Titolo1…) and content controls. Prices are not imported (they come from the Calc Excel).

## 2026-09 — Agent API phase 2: rates, fill_calc, Calc checks
- `get_rates`: program prices read from the Calc template pax sheets (H9 rack, H10 sto,
  H11 single, H13/H14 discounts) + flight routes and activities/transfers with **cost and sale**
  (existing `rate_pax` / `rate` are costs; new `sale_pax` / `sale` columns, editable in Pricing).
- `fill_calc`: fills the booking Calc server-side (PhpSpreadsheet 1.29) with the house rules —
  single pax sheet, H6:I14 cleared, F9 as formula, date cascade, flight cost from the rate table,
  hotels, guests, room type, flights — recalculates (saved values for the Hub parser), uploads with a
  Dropbox rev check and re-verifies. Dry-run unless `"confirm": true`.
- Confirm preview (UI + API) gains Calc house-rule checks; `error` level shown as red ✖ and blocks
  the API confirm unless forced. `rollback_booking` added to the API (logic shared with BackOffice).

## 2026-09 — Agent API v1 (Claude runs the booking workflow)
- `api/agent/index.php?action=…` → `modules/leads/agent_api.php`: find_requests,
  list_agencies, create_request, update_request, list_standard_programs, copy_program,
  confirm_preview, confirm_booking, send_booking_email. Key `AGENT_API_KEY`
  (header `X-Agent-Key`) acting as Hub user `AGENT_API_USER`; HTTPS only, 60/min,
  every call in `agent_audit_log`; confirm/email are dry-runs without `"confirm": true`.
  See `docs/AGENT_API.md`.
- Refactor: request creation, Copy Programs and Confirm Safari (+ booking email
  template/sender) moved into `modules/leads/includes/booking_service.php`, now used
  by `request_add.php`, `request_view.php`, `backoffice.php`, `ajax_booking_email.php`
  and the API — one implementation for UI and agent.
- Not yet: rate tables / `get_rates`, `fill_calc`, new Calc validations (handoff §4–6).

## 2026-09 — CK tracker: automatic SafariCheck (phase 2)
- When a folder first reaches Deposit/Balance/Balance-Cash/Paid (booking done),
  the Hub marks it for a check and starts the safariagent workflow on GitHub
  Actions (`workflow_dispatch`, repo `CK_GITHUB_REPO`, token `CK_GITHUB_TOKEN`).
  Also a **▶ Check** button per row, and a nightly run (pending requests +
  upcoming folders without CK whose files changed — fingerprint of content hashes).
- `ck_agent_api.php` (token `CK_AGENT_TOKEN`): queue / recursive listing / file
  download / result. The runner has **no Dropbox credentials**; the API serves only
  what the checks open (top-level xlsx/xlsm/docx/pdf and `invoices/*.pdf`) —
  passports and everything else are recreated by the runner as empty placeholders
  (only counted). Results in `ck_checks` (traffic light, checks, parsed booking
  facts for phase 3, file list, HTML report shown sandboxed by `ck_report.php`).
- CK tracker: Check column (🟢🟡🔴 + counts, link to report, ⏳ while running),
  "Check RED" tab/tile.

## 2026-09 — CK tracker (Leads → ✅ CK)
- New page `modules/leads/ck_tracker.php`, replacing the Java "Groups & CK →
  Missing CK" (`MissingCK.bat`). Lists every top-level booking folder in
  `/001_Safari` with days to arrival, stage (Progress → Deposit/Balance/…), days
  in that stage, and days waiting for the CK since booking finished. Urgency
  bands for folders without `_CK`: red < 60 days to arrival, amber 60–90
  (supplier penalties), grey > 90. Tabs: Missing CK / In booking / CK done / All;
  filters by sales person (sellers default to their own), started trips, other
  destinations (Kenya/Uganda/… — left out by the old script).
- **Set CK / Remove CK** renames the Dropbox folder (`…_CK`), syncs the
  requests (private `practice_code` or GRP members' `group_folder` + url) and
  records who did it. Anyone with Leads access can use it.
- History in `ck_folders` / `ck_events` (migration `058_ck_tracking.sql`, also
  created lazily). Folders are keyed by Dropbox file ID, so renames are tracked.
  Changes come from a scan of `/001_Safari` on each page visit, from BackOffice
  status changes (with the user), and from `ck_cron.php?token=…` (MEMO_CRON_TOKEN,
  or CK_CRON_TOKEN if defined) for the external cron service. The first scan is a
  baseline: existing stages/CKs show "before tracking".
- Phase 2 (planned): run the safariagent checks automatically when a folder
  reaches Deposit/Balance/Balance-Cash, and reset the CK when the booking changes.

## 2026-09 — Itinerary map: start/end airports + layout (ITI)
- The map now shows the trip **start and end** — the arrival/departure airport —
  in addition to the overnight stops. Airports are derived from the first/last
  day's transfers (free-text, matched by IATA `[CODE]` or name) or flights
  (route codes); when none is found it falls back to the day's start / final
  destination coordinates. New airport coordinate table + matchers in
  `iti_functions.php` (`iti_map_airports`, `iti_match_airport`, `iti_day_airport`).
- New `iti_get_program_map()` returns the full route (airport start → numbered
  stops → airport end), grouped markers, and legend rows with per-leg
  straight-line distance. Airports render as a distinct slate ✈ pin.
- Layout: larger map with the **legend beside it** (stacks on mobile) via a
  shared `includes/iti_map_script.php` + restyled `includes/iti_map_legend.php`,
  used by `program_view.php` and `itinerary.php`. Legend shows distances.
- Word export (`export_word.php` + `iti_map.php`) plots the same airport pins
  (slate, labelled with the IATA code) and lists arrival/stops/departure with
  distances. `iti_map.php` markers now accept a per-point `label`/`airport`.
- New labels: `iti_lbl_map_start/end/airdist`.

## 2026-09 — Itinerary map: merged markers + legend (ITI)
- Fixed overlapping map markers: when a stop is visited more than once (e.g. a
  return to the same lodge on day 2 and day 4) the two pins used to stack and one
  disappeared. Stops sharing coordinates now collapse into a single marker whose
  label combines the numbers ("2 & 4"). The route line still visits every point
  in order, so the out-and-back leg stays drawn.
- New `iti_group_map_points()` helper (`includes/iti_functions.php`) is the single
  source of the grouping, used by both interactive maps and the export.
- Added a **legend** under the map (new `includes/iti_map_legend.php`) listing each
  numbered stop and its name — shown on `program_view.php` (client view) and
  `itinerary.php` (editor), and as a table under the map in the Word export
  (`export_word.php`). New label `iti_lbl_map_legend()`.
- Interactive markers are now auto-width pills so combined numbers fit; the PNG/Word
  export (`includes/iti_map.php`) draws the same pill via a new `iti_map_pill()`.

## 2026-08 — Voucher generator (ITI)
- New `modules/iti/vouchers.php`: upload a WeTu Word programme (.docx) + the Excel
  calc (.xlsx), review/edit traveller names (Mr/Mrs), dietary notes, per-lodge
  details and transfers/internal flights, then download vouchers as **PDF**
  (Dompdf) or **Word** (PhpWord)
- Accommodation vouchers skip own-arrangement stays; transfer vouchers auto-attach
  the departing flight; meal basis mapped (FB/HB/B&B → full text); dates parsed
  from the Italian programme
- Each voucher carries the Savannah Explorers logo + standard phone contacts
  (Office / Emergency / Zanzibar transfers) and a highlighted service band (lodge
  name or transfer route); review screen has per-voucher include/skip checkboxes
- Zanzibar airport drop-offs get an automatic pick-up-timing note (4.5h intl /
  3.5h internal), editable in review
- Input parsing is dependency-free (ZipArchive + DOM) — no new vendor libs needed
- `includes/voucher_lib.php`: parsers, model builder, lodge lookup, both renderers
- Migration `054_iti_voucher_lodges.sql`: `iti_voucher_lodges` directory (GPS /
  phone / address per lodge, missing from the WeTu export), seeded from existing
  vouchers; the review screen can fill + save new lodges
- Hub dashboard gains a **Vouchers** card; ITI nav gains a **Vouchers** tab

## 2026-06 — Memo reminders: extra recipients
- Reminder form now shows who the email goes to (your account, by default) and an
  optional "Also send to" field for additional comma-separated addresses
- Migration `053_memo_reminder_recipients.sql` adds `memos.reminder_emails`
- `cron_reminders.php` sends each reminder to the owner + any validated extras

## 2026-06 — Memo Board
- New `modules/memo/` module: per-user memos/todos/notes, post-it UI, drag-to-reorder, pin-to-top
- Self-scheduled email reminders (one-shot + recurring daily/weekly/monthly), self-advancing
- `cron_reminders.php` token-protected endpoint (`MEMO_CRON_TOKEN`), EAT timezone
- Migration `050_memo_module.sql` (table `memos`, soft-delete, `recur_rule`, `sort_order`)

## 2026-06 — ITI Settings & T&C
- `modules/iti/settings.php`: company info (admin-only), emergency contacts, logo upload, T&C management
- Per-program T&C overrides in `program_edit.php`
- T&C editor upgraded to Quill rich-text + `iti_sanitize_richtext()` sanitizer + `iti_richtext_to_phpword()` renderer
- `iti_terms_conditions`: column `version` renamed to `name` (varchar 20→50)

## 2026-05 — RBAC: operations role
- New `operations` role (Operations Hub only)
- Permission map after migration:
  - `admin` → hub, operations, leave, leads, admin
  - `manager` → hub, operations, leave
  - `operations` → hub, operations
  - `staff` → hub (operations removed)
  - `accountant` → hub, leads

## 2026-05 — Shared request visibility
- All staff now see all requests (removed `WHERE agent_id = self` force-filter in `requests.php`)
- Staff can view any request detail (removed access-denied redirect in `request_view.php`)
- Accountant role: full edit access to requests (overrides `isLeadsRestricted()` in `request_edit.php` / `request_view.php`)

## 2026-05 — Invoices module
- New `modules/invoices/`: invoices, credit notes, payments, Zoho PDF importer
- Numbering `SE/SH-YYYY-NNNN`; two issuers (Savannah Explorers Ltd, Savannah Holidays Ltd)
- Import/search API endpoints (`X-Hub-Token` / `API_IMPORT_KEY`)
- Cross-links between Leads and Invoices nav

## 2026-05 — Wetu integration
- `modules/leads/wetu.php`: build personalised itineraries from Wetu Sample programmes
- SOAP (auth + itinerary ops) + JSON REST (sample list); samples cached at login

## 2026-05 — Dropbox reconciliation
- `reconcile.php`: scans `/001_Safari/` or `/YYYY/`, matches folder names to `practice_code`
- `dropbox_list_folder()` with pagination added to `dropbox_helper.php`

## 2026-05 — Password reset
- `password_resets` table; `forgot_password.php`, `reset_password.php`, `change_password.php`

## 2026-05 — Email templates & booked requests
- `email_templates.php`: public/private templates, Quill editor, `$[ParameterName]` placeholders
- `booked.php`: start-date sorting, shared `includes/send_modal.php`
- `dropbox_open.php`: shareable Dropbox links (refresh-token exchange, `sharing.write` scope)
