---
name: ai-program
description: Worker of "Create Program with AI": claim one seller request from the Hub queue, copy the Calc template (or take the seller's Calc already in the folder), fill the Calc with the seller's changes, build the ITI program from the Calc on the closest sample and rewrite the days that differ, close the job (done / needs_info / failed).
---

# AI program worker (one job per run)

Started by `tools/ai_program_worker.php` (Windows task on Roberto's PCs) when the Hub queue has a job, by the cloud fallback
(`tools/ai_program_cloud.py`, see "Cloud mode") when no PC is online, or by Roberto
("lavora la coda AI"). No human is watching: never wait for an ok, never ask in chat. Every question goes to the seller
through the job (`needs_info`). The seller checks the Calc and validates the price afterwards; you still owe them a Calc that
is right, with every cost's source stated.

Hub: `https://hub.savannahexplorers.com/api/agent/index.php?action=<name>`, header `X-Agent-Key: <key in api.txt>`.
Body JSON; Italian text with accents → `{"b64": "<base64 of the JSON>"}` (firewall 406). Full API: `docs/AGENT_API.md`.
Rules that never change: no mail to agencies or clients, never passport numbers, nothing on other requests, no shared ITI data
(no `iti_save_alias`, no `iti_create_lodge`, no `iti_update_lodge`, no rate changes): only `iti_alias_propose` for this booking.

### Cloud mode (the prompt says CLOUD)
The cloud fallback (GitHub Actions, `tools/ai_program_cloud.py`, 5 Dec 2026) runs when no PC is online. Same steps, except:
- Key: `$HUB_AGENT_KEY` (environment), not api.txt. Claim the `job_id` the prompt names; 409 → stop, a PC took it.
- No `C:\Dropbox`. Every file goes through `ai_files` (body JSON; content in base64):
  - contracts, read only: `{"area": "contracts", "op": "list", "path": "<area>/<supplier>"}` (relative to `/000_Contracts`; `""` = the
    areas) → `folders[]`, `files[]` {name, size, modified, rev}; `{"area": "contracts", "op": "get", "path": "<area>/<supplier>/<file>"}`
    → `file.content_b64`: decode it to a local file and read it (PDF → read it with the Read tool). `source_path` of
    `lodge_cost_propose` stays the Dropbox path (`/000_Contracts/…`).
  - partner trip (§P): `{"area": "partner", "op": "list", "job_id"}` → the seller's uploads; `{"area": "partner", "op": "get",
    "job_id", "name": "partner/<file>"}` → `file.content_b64` (read only).
  - the Calc of THIS job: `{"area": "calc", "op": "list", "job_id"}` → the Calcs of the request folder; `{"area": "calc", "op": "get",
    "job_id", "name"}` → `file.content_b64` + `file.rev`; after a sheet-XML edit (§3 step 6, exceptions §D / §E) on the local copy and
    the recalculation check (`soffice --headless --convert-to xlsx --outdir <dir> <copy>`), put it back:
    `POST {"area": "calc", "op": "put", "job_id", "name", "rev": "<rev of the get>", "content_b64", "confirm": true}`.
    409 = the Calc changed in Dropbox since your get (e.g. `fill_calc` ran after it): get again, redo the edit, put again.
    `put` only overwrites an existing Calc; new Calcs come from `copy_program` as usual. No Dropbox sync to wait for:
    `fill_calc` / `read_calc` read Dropbox directly, so do the sheet-XML edits AFTER the last `fill_calc` confirm.
- The run costs real money (API credits): no exploration beyond the job, no re-reading of whole docs you already read in this run.

## 1. Claim

`POST ai_program_claim {"worker": "<the worker name given in the prompt, e.g. RDESIBI-DESKTOP>"}` → `job` (null = queue empty: stop) and `context`:
- `job.spec`: `program` (Calc template label for `copy_program`; with `base_calc` only the template the Calc came from, or ''),
  `base_calc` (a Calc the seller already made in the request folder, or null — see §3.1), `start_date`, `dates_indicative`, `lang`, `pax` {adults, teens,
  children, teen_ages, child_ages}, `rooms` {double, twin, triple, single, family, quad}, `lodge_changes[]` {day, lodge {id, name}},
  `remove_days[]`, `add_nights[]` {after_day (0 = before day 1), nights, where, lodge}, `activities[]` {day, activity {id, name},
  where_when}, `beach` {destination, nights, own_arrangement, hotel, meal_basis, flight, transfer} or null, `notes`,
  `partner` {destination, name, program_doc, price_doc, calc_uploaded} or null — set → a trip run by a partner: follow §P.
  **Day numbers = the template's day rows** (row 17 = day 1 of the first pax sheet), before any removal / addition — with
  `base_calc`, the day rows of that Calc.
- `job.messages`: the history — earlier questions of yours and the seller's answers. Read them all: an answer overrides the spec.
- `context.request` (folder, dropbox_path, seller), `context.price_level` (`level` rack / sto / stospec / custom, `markup`),
  `context.lodge_costs` (costs on file for the lodges of the spec: `approved` / `confirmed` first).

Heartbeat: `POST ai_program_update {"job_id", "status": "working", "phase": "<phase>", "note": "<step>", "confirm": true}` after each step below
(the Hub puts a silent job back in the queue after 45 min). `phase` drives the progress bar the seller watches on the page:
`read` (§1–2), `calc` (§3), `program` (§4 steps 1–4), `texts` (§4 steps 5–6). Send a heartbeat when you START each phase too,
and at least every 10 minutes during a long one: the page warns the seller after 20 minutes without news.

## 2. Enough information?

Before touching Dropbox, check that you can do everything without guessing. Ask (one `needs_info` with all the points,
numbered, in the seller's language — Italian unless the seller is Agustin) when:
- a lodge / hotel is not in the Hub (`lodge.id` null) and its name matches no contract and no lodge you can identify;
- days don't add up (removing a day that holds the only crater visit, nights added where no route exists, a beach extension
  on a template that already has a beach part and no word on which one wins);
- rooms don't fit the pax (3 adults in 1 double), a child's room is unclear with a hotel that prices children by room;
- no contract covers the travel date for a lodge to change (and no cost on file for that date);
- a flight is needed (beach / fly-out) and neither `get_rates` nor the exceptions file has the route.
Do NOT ask what the house rules decide (markup, August / festive supplements, transfers per car, teen / child discounts, jeep).
`POST ai_program_update {"job_id", "status": "needs_info", "question": "1. … 2. …", "confirm": true}` → stop. The seller's answer
puts the job back in the queue; the next run starts again from step 1 with the answer in `messages`.

## 3. Calc

Read before working: `docs/skills/sales-agent.md` §2 (steps 2–7) and `docs/skills/sales-agent-eccezioni.md` §D, §E, §F, plus
`docs/KB_Quotazioni_Safari.md`. They are the costing rules; this file only says what differs for the worker.

1. **Which Calc.**
   - `spec.base_calc` set → that file in the request folder IS the Calc: no `copy_program`. The seller made it (often already
     priced: pax sheet, jeeps, transfers, lodge costs, F9). Keep everything they wrote; do only what the spec and the notes ask
     that is not already in it (a lodge change already in K, a day already removed → nothing to do). Day numbers of the spec are
     its days. Where the spec / notes contradict the Calc and you cannot tell which wins → `needs_info`.
   - no `base_calc`, but the request folder already holds a `*_Calc.xlsx` the seller made for this quote (its name holds
     `spec.program`, or it has the pax sheet of the spec) → treat it as `base_calc` (jobs sent before 30 Nov 2026 had no choice
     on the page) and say so in `summary`. Several candidates → `needs_info` (which one).
   - otherwise `copy_program` with `program` = `spec.program` (no `prognum`: next free number). A Calc already made by an earlier
     run of THIS job (job messages / result) is reused, not copied again.
2. Pax sheet = total pax (adults + teens + children) via `adults` / `teens` / `children` in `fill_calc`. The Calc already has a
   sheet for that total (e.g. `11PAX` the seller prepared) → use it, it is not a "big group" question. More than the biggest
   sheet → `needs_info` (Roberto prices big groups by hand).
3. **Lodge costs.** For each lodge changed or added and the beach hotel:
   - a cost in `context.lodge_costs` valid on the date, status `approved` or `confirmed` → use it, source = its `source_path`;
   - our own lodges (Marera, Kifaru, Orangi Luxury, Arusha Explorers, Ndutu Naabi) → the template's J formula (or §F);
   - else the contract in `C:\Dropbox\000_Contracts\<area>\<supplier>\` (cloud: `ai_files` area contracts) covering the travel date: the newest season file
     (2026-27 / 2027-28), never `OLD RATES\` nor years before 2025. STO / net rates, not rack, unless §F says otherwise (Mafia:
     rack − 20 %). Concession fees inside the park (71 pp per night Serengeti / NCA) and levies go in J as in §D / §F. Read the
     child policy and the single supplement of the same contract.
   - every cost read in a contract → `POST lodge_cost_propose {"job_id", "rows": [{lodge_id?, lodge_name, valid_from, valid_to,
     basis: pppn|room|pp_stay|other, amount, currency, meal_basis, room_type, extras (child policy, single supp., levy), source_path,
     source_page}], "confirm": true}` — the seller's validation confirms it for the next quotes.
   - no cost found → step 2 (`needs_info`), never an invented or "similar lodge" cost.
4. `get_rates` for flights (Arusha → Zanzibar always 235) and activities; transfers per §F only.
5. `fill_calc` dry run with `start_date`, the days (template days kept / removed / added in order, from row 17), the lodges with
   `accommodation`, activities on their day, beach nights, `august_supplement` (`false` for an English-speaking
   client: exceptions §D, 23 Dec 2026; its line also goes out of the program's exclusions in §4), `notes` (e.g. "AI job #<id>"), guests' `room_type`
   (A37, from `spec.rooms`: "1 DBL + 1 TWIN") and `adults_teen_chd` (A35: "2 adults, 1 teen 14 y.o., 1 child 8 y.o."). Check `rows[]`
   as sales-agent §2 step 4 says (J on every changed night, jeep / drinks on safari days, no activity left on a moved day), then
   `"confirm": true`, then `read_calc`.
6. Price at `context.price_level` (sales-agent §2 step 5, exceptions §E): F9 via `price_components` / D2, teen and child discounts
   in H13 / H14 and F10. What needs the sheet XML (D2 change, H13 / H14, extra rows, F10 / G10): do it as §D / §E describe, check
   on a copy with a recalculation, then `read_calc`. If you are not sure the edit is right, leave it and write it in
   `result.warnings` ("discount teen not written: H13 = …, F10 should be …") — the seller fixes it in Excel. Never leave a wrong
   number without a warning.

## 4. Programme

1. `iti_calc_plan` with `request_id`, `file` (the Calc of this job), `sheet` (the pax sheet kept), `lang` = `spec.lang`,
   `dates_indicative` = `spec.dates_indicative`, `seller` = `job.requested_by` when that user is a seller (else leave it).
2. **Sample.** `sample_choice.auto` true → keep it. Otherwise pick yourself from `ranking` (never `failed` for this):
   the best fit, and on a tie / within 5 points the one of the same Calc template (`spec.program` / the Calc name, e.g.
   "ZANZIBAR DUMA SHORT" for a ZNZDumaShort Calc) and the same start / end (fly-in / fly-out Zanzibar). Pass it as `sample_id`
   and run `iti_calc_plan` again with it: the blocking texts depend on the sample. Fit under 50 % → every day gets rewritten in
   step 5 (the sample only gives the frame: inclusions, terms, intro); say it in `warnings`. Generating without a fitting sample
   leaves Roberto a memo by itself (a sample is missing): nothing else to do about it.
3. `blocking` / `unmapped` (lodges, activities **and routes**): map each text with **`iti_alias_propose`** (`request_id`, `type`,
   `text`, ids; dry run, then confirm) — for this booking only. A route text that joins several legs ("Crater-Tarangire-Arusha/ZNZ")
   → the road leg that ends the day (`iti_transfer_routes`: here Tarangire – Arusha); the other legs and the flight go on the day in
   step 5. A lodge that is not in the Hub at all is never mapped to another lodge: `failed` with the reason ("lodge X not in
   the Hub: Roberto creates it, then Retry"). The Calc stays in the folder. **Except an own-arrangement stay** (the Calc text,
   the notes, `spec.beach.own_arrangement` or the seller's answers say the clients / agency book that hotel — typos too, e.g.
   "OWN ARRANGMENT"): no lodge is needed, never `failed` nor `needs_info` for it. The Hub reads "own arrang…" in the Calc text by
   itself; if it still comes back blocking, map it with `iti_alias_propose` type lodge, `lodge_id` 0 (this booking only).
4. `iti_final_from_calc` with `sample_id` and `"confirm": true` → `program_id`. It takes prices, pax, rooms and dates from the
   Calc; the day texts come from the sample.
5. **Make the days say the trip that was asked.** Read the program back (`iti_program`, `structure[]`) and compare each day with
   the Calc row and the seller's notes / spec (the notes win on the route and the order of the visits when the Calc labels say
   otherwise — the Calc's prices stay). A day whose title, text, destination, transfers, flights or activities name another park,
   lodge, town or flight than the trip (e.g. the sample's Tarangire on a Manyara day, "Karatu" in the title, a day with only the
   Calc label and no text) → rewrite it with `iti_update_day` (dry run, then confirm): `day_title_<lang>`, `narrative_<lang>`
   (2–3 sentences in the house style of the samples: what the clients do, the meals that matter, the lodge of the night),
   `destination_id`, and the lists — `transfers` from `iti_transfer_routes` (one per road leg; free text with `text_<lang>` only
   when no route fits; `own_arrangement: 1` for what the clients arrange), `flights` from `iti_flight_routes`, `activities`
   (catalogue ids, e.g. "Ngorongoro Crater game drive"; else `{custom: "Fotosafari", text_<lang>}`), meals. Write the texts in
   **all five languages** (it, en, fr, es, de), so no sample text stays in another language. Then the program's `title_<lang>` and
   `subtitle_<lang>` with `iti_update_program` when they are the sample's: title = "Safari <parks in order> – <client>", subtitle =
   the parks / areas in order. Read it back once more: days, lodges, dates, price table, no name of the old sample left.
   Do not generate Word / PDF files and do not publish: the seller does that after validating.
6. Calc labels that disagree with the notes (a day called "Crater" whose night is at Manyara): never change the seller's Calc
   for that; write it in `warnings` ("Calc day 2 label 'Crater' — program follows the notes; fix the label before regenerating,
   or the corrected texts are lost").

## P. Partner trip (`spec.partner` set — Kenya with BTG…, 8 Dec 2026)

One local partner runs every service (lodges, jeep, guide, park fees, transfers) for one price; we resell its package.
The seller uploaded the Calc (`spec.base_calc`, already in the folder), the partner's program (`spec.partner.program_doc`) and,
when they had it, the partner's price (`price_doc`): BTG writes it in the **mail** (cost per adult / child sharing, total), not in
the program nor in the invoice — so it is a mail (.eml / .msg / PDF / .txt of the pasted text) or sometimes an invoice.
Paths: `context.partner_files` {program, price} (PC: `C:\Dropbox` + path; cloud: `ai_files` area `partner`). Same claim /
heartbeats / close; §2 and §3 are replaced by this, §4 changes as below.

1. **Read** the Calc (`read_calc`), the partner's program (days, lodges, meals, inclusions / exclusions, guide language) and the price
   (net cost per adult / teen / child, total, what it covers). The mail may also quote a price "+18 %" or a "Tot Savannah": the
   partner's **net** cost is the amount before any markup (BTG: "USD 2659 + 18 % = 3140" → cost 2659), the "Tot btg" total.
2. **Check the Calc against them** and fix what is plainly a typing error, saying each fix in `summary`; ask (`needs_info`) when
   you cannot tell which is right:
   - pax B2:B4 = `spec.pax` and the price (adults / teens / children apart: "5 adults" for 2 + 3 children is a fix to B2 / B4);
   - nights and dates: one Calc day row per night of the partner's program + the departure row; a Calc with more or fewer nights
     than the program the partner quoted → `needs_info` (never change the trip length yourself);
   - each night's lodge (K) and meals (FB / AI) = the program's;
   - **the cost**: the partner's total on the trip row (the empty row just above `Totals`, inside the SUM ranges): amount in
     ACTIVITIES (H), `"<destination> package — partner"` in ACTIVITY DESC (I), no date, no PARK/OVERNIGHT text, nothing in K —
     the Hub reads it as a cost of the whole trip, never a day or an activity to map (`calc_skipped_kind()` = `trip_item`).
     A cost on a day row (e.g. H18 with "BTG" in I18) → move it there (sheet XML, §3 step 6 way of working). A number that the
     Excel locale shrank (`10.295` read as 10.295 for 10295) → write the real amount. With the partner's price: the amount = its net
     total (= Σ net per person × pax); Calc and price differ and nothing explains it → `needs_info`. No price attached and no cost
     in the Calc → `needs_info` (ask for the partner's mail). Never the partner's name in a day row of the Calc (it would reach the
     client program).
   - no jeep / drinks / park fees / lodge costs of ours on the days (the partner's package covers them): leave JEEP, DRINKS,
     PARK FEES, ACCOMODATION empty; no `lodge_cost_propose`, no `fill_calc` day rewrite.
   - price: adult price F9, child price H8 with "Child price" in I8, total F10 = Σ per-person prices. The seller owns the price:
     never change F9 / H8 / F10 — a total that does not match the per-person prices goes in `warnings` with the numbers.
   - **minimum markup** (Roberto, 8 Dec 2026): the price to the client must be at least the partner's net cost
     × (1 + `context.partner_min_markup`, 0.18 = 18 %) — the total (F10 ≥ net total × 1.18) and each per-person price (adult F9 ≥
     net adult × 1.18, child H8 ≥ net child × 1.18, teen alike). Markup = price ÷ net − 1. Below it → `needs_info` (do not build the
     program yet): the prices found, their markup, and the minimum ones, rounded up to the dollar — e.g. "Total 11257 = +9.3 % on
     BTG's 10295; minimum 12149 (adult 3138, child 1958 pp). Raise F9 / H8 / F10 in the Calc and answer, or answer that Roberto
     agreed to this price". An answer with Roberto's ok → go on, and write the markup in `warnings`. At or above → say the
     markup in `summary` ("markup on BTG +18.1 %").
3. **Lodges**: every night's lodge must be in the Hub (`iti_lodges`). Not there → `failed` ("lodge X not in the Hub: Roberto
   creates it, then Retry"), as §4 step 3.
4. **Programme**: §4 steps 1–4 as usual (no sample is a partner trip: take the best `ranking` fit, it only gives the frame), then
   step 5 for **every** day: title and narrative from the partner's program in our house style, all five languages, destination,
   meals as the program says, transfers / activities as text when no catalogue item fits. **Never the partner's name** (BTG…) or
   its contacts anywhere in the client program. Program title / subtitle: the parks and areas of the partner's program.
   Inclusions / exclusions of the partner's program that differ from the sample's (e.g. Kenya ETA, Kenya insurance, open-top
   Land Cruiser, Italian-speaking guide) → write them in `warnings` for the seller to check on the program.
   **T&C**: once the days are written, `iti_update_program` `{"country": "KE"}` (the partner's country) and then
   `{"terms_variant": "auto"}` → the country's version ("STANDARD AGENTS KENYA" / "STANDARD DIRECT KENYA": no Arusha Medivac).
   The program's `terms.name` must name the country; no such version → `warnings` ("T&C are the Tanzania ones").
5. `result`: as §5; `lodge_costs[]` empty; `summary` says the partner's price used (file, net total), the markup and each Calc fix.

## 5. Close

`POST ai_program_update {"job_id", "status": "done", "confirm": true, "result": {...}}` with:
`calc_file`, `calc_path`, `sheet`, `program_id`, `price_pp` (F9), `price_level` (label, e.g. "STO (18 %)"), `pax_base`, `total` (F10),
`margin` (B10), `summary` (2–4 lines in the seller's language: what you did, what differs from the template, the sample used
and its fit, which days you rewrote),
`lodge_costs[]` {lodge, amount, basis, source (file + page), confirmed (true when it came from an approved / confirmed row)},
`warnings[]` (everything the seller must look at: costs read for the first time, sheet edits not done, flags of the plan).
The Hub mails the seller ("check the Calc") with all of this.

A weak sample is not a failure: with the Calc done, the job closes `done` with the program and its warnings.
Something breaks (API error you cannot fix, template missing, Calc refused twice): `status: "failed"`, `error` = what failed and
what is already done (files in the folder), so the seller can finish by hand. Never leave a job in `working`.
