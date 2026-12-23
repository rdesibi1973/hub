---
name: booking-confirmation
description: Confirm a Savannah safari booking in the Hub: Calc checks, confirm_preview/confirm_booking, booking email to staff, invoice hand-off, final programme from the Calc.
---

# Booking confirmation

Use when Roberto says a client/agency confirmed ("confermato", "conferma la pratica", "hanno confermato"), or types /booking-confirmation.
Reply in Italian, short: what is ready, what needs his ok, next step.
Il Diamante Panorama groups do NOT follow this flow: use `diamante-groups`.

Hub access and fixed rules: as in the project instructions (dry run first, confirm only after his ok; no mail without his ok; never passport numbers; stop and say so when something fails or doesn't add up).
Final programme and confirmation mail (what the agency or the client sees): `rules-client-documents.md` in this folder.

Memo: at the start create one `doing` memo (clear title, linked request, stable `ext_key` e.g. `work-<client>-conferma`); update it if Roberto says "parcheggia". When Roberto says the work is finished, delete it with `memo_delete` (dry run, then `confirm`; don't leave it as done). Never close it on your own. The memo covers only this session's work (e.g. "quote + reply to the agency"): later steps (waiting for the booking team's confirmations, invoice, final programme) do NOT go in its next_steps — they are done in a new session with a new memo (15 Oct 2026).

## 0. What we ask the client / agency when they confirm (30 Nov 2026)

Same list for direct clients and for agencies / TOs. When a confirmation arrives, reply asking for whatever is still missing (draft `.eml` as in `agency-email`, after Roberto's ok):
- participants' names (full names as on the passport);
- arrival and departure flight details (flight numbers, dates, times);
- any medical or dietary notes — ideally together with the confirmation;
- passport copies (for the park permits) and travel insurance (with medical evacuation, for MEDIVAC) — these can also come later.
Plus, when relevant to the programme: the beach hotel name if they book it themselves (needed for the Zanzibar transfers).
Don't ask for the NIC / ZIC (the client's own business). Never read or copy passport numbers.

## 1. Identify the booking

`find_requests` → `request_id`, folder in `/2026/`, agency, agent. If there are several Calcs (`01_`, `02_`…), ask which one is confirmed.
- **Client name in the folder:** if the request still has a placeholder name (e.g. `SposiJun27`, "Famiglia…", a code), before `confirm_preview` rename it to the lead passenger's FirstLast (e.g. `SimonePalese`): `update_request` (`customer_name`, and `start_date` if empty) and `rename_folder` with `rename_files: true` — dry run, then confirm (13 Nov 2026).
- **Cancelled request confirmed again (new dates):** if `find_requests` shows status Cancelled (e.g. an earlier trip cancelled, the client comes back), before `confirm_preview`: `reopen_cancelled` (`current_path` when the folder is still in `/2026`) and `update_request` with the new `start_date` — dry run, then confirm. Check with `find_invoices` that the old invoice is Cancelled, and move the old trip's files (old Calcs/Words, old invoice PDF, supplier invoices in `invoices/`) into `old/` (18 Nov 2026, GianlucaBenni).
- **Only the confirmed Calc at the top before the preview:** `confirm_preview` / `confirm_booking` have no file parameter and read the highest-numbered Calc. Move the non-confirmed Calcs (and their Words) into `old/` BEFORE `confirm_preview`, otherwise the checks come from the wrong Calc (13 Nov 2026, SimonePalese read 02 Simba instead of 01 Pumba).
- **Booking confirmed straight away, no request in the Hub yet** (the agency sends "CONFERMA" with a standard programme we never quoted, e.g. Etnia): `find_requests` (name, passenger, agency) for duplicates → `create_request` as in `sales-agent` §1 → `copy_program` (two-digit `prognum`) → `fill_calc` (pax sheet, `start_date`, `price_components`, guests, room, arrival / departure, extra days such as a domestic flight on the last day) dry run, then confirm after his ok → continue with §2 (19 Nov 2026, GiuseppeMensa).

## 2. Check the Calc before confirming (`read_calc`)

- only ONE PAX sheet (the confirmed pax count);
- H6:I14 cleared when adults only; with teens the teen discount stays in H13/I13 (see `sales-agent` §2);
- F9 as a formula of the per-person components (e.g. `=1625+255`): STO price for agencies, rack for direct clients — the same figure as programme and email; ZNZ/Pemba transfers per car in F10, not F9;
- **STOSPEC agencies** (`list_agencies` → `price_level` stospec, e.g. Etnia, EKO): the safari price per person is the F9 of the STOSPEC Calc in `/itineraries/SafariClassic/it/Agenzia/2026-27/STOSPEC/<Prog>_Calc.xlsx` (pax sheet confirmed) — `get_rates` with `program` gives it as `stospec` (`stospec_source: stospec_calc`). Domestic flights at the pricelist sale price (`get_rates` `flights[].sale_pp`, e.g. Arusha → Zanzibar 255) as their own item in `price_components` (e.g. `=2830+255`); in col C the cost (`=235*$B$1`). `stospec-prices.docx` in that folder is out of date (no Migrazione Inverno): don't use it as the source. `copy_program` copies the STO template (D2 = 18 %): F9 is what counts; set D2 to 14 % in the sheet XML when the PC is reachable (19 Nov 2026, GiuseppeMensa);
- a hotel on every night, beach nights included ("<hotel> - own arrangement" when the agency books it); meal plan stated for Zanzibar/Pemba/Mafia/Arusha;
- rooms exactly as requested (man+woman couple = 1 DBL; families of 4 in quadruple at Orangi Collection lodges);
- guests from row 43: "First Last", MR/MRS, country (Italian names + Italian agency → ITALY); arrival A51, departure A56;
- cached formula values present (otherwise the Hub reads End date = Start date).
- rooms: the Hub reads the value in the row BELOW the "ROOMS TYPE" header (A37 header, A38 value) — keep the header, write the rooms under it.
- **Groups (gruppi a raccolta / agency group departures):** guests stay TBA — the agency sends the room list with names only if and when the group confirms. Rooms = the block requested (e.g. "15 double/twin"); some rooms may be released and singles added when the group closes. Keep the H6:I14 block (single supplement, teen/child discounts) until the group confirms: supplements and discounts are applied then. Don't flag these as missing. In `send_booking_email` add a `body_extra` asking for provisional bookings until the option date Roberto gives, for the room block, with room list and singles to follow (13 Oct 2026).
- **GRP Calc = RECAP + 2PAX:** every GRP departure Calc (our own optioned departures and the client Calcs of a group) must have the `RECAP` sheet before `2PAX`: pax = the room block booked (3 rooms = 6 pax, 6 rooms = 12 pax, from the lodge confirmations in `invoices/`), jeeps to match (max 7 pax per jeep, so 12 pax = 2 jeeps), client table linked to the 2PAX deposit/balance. If it is missing, flag it and add it copying the layout of `Gruppi/SimbaGRP_Calc.xlsx` (the Nyumbu templates in `Gruppi` and `Gruppi/Summer2027` have it since 10 Nov 2026). Nyumbu group Ndutu night = Ndutu Naabi Glamping, costed 527 USD per room like Kifaru (10 Nov 2026).
- **GRP client sheet:** each confirmed client of a group has ONE sheet `2PAX <Client>` (e.g. `2PAX DiCredico`) next to `RECAP`, with any extras booked for that client (extra nights, private activities, transfers) as extra day rows, and F9 = the total per person as a formula of its parts (e.g. `=2475+20+360`), so F10 = the invoice total. No separate sheets per extension (e.g. `MASAI`): the Hub reads one sheet for the final programme, deposit and checks. If the RECAP points at the client sheet (`'2PAX'!F11`), update the references after renaming. Editing with openpyxl drops the saved formula values: recalculate (LibreOffice headless) and check with `read_calc` before going on (29 Oct 2026).
- **GRP RECAP — Zanzibar flights:** when a client of a group has the Arusha → Zanzibar flight in his `2PAX <Client>` sheet (col C), report it in the `RECAP` on the day the group flies, col C = `=235*N` with N = the clients flying to ZNZ (e.g. `=235*2`), never `=…*$B$1` (that counts the whole group). Several clients flying: add them up in the same cell (e.g. `=235*2+235*3`). Flights on own arrangement are not reported. Check it every time a client is added to a GRP Calc (13 Nov 2026, GRP0101 / GRP0801).
- **GRP RECAP — whole programme:** when a client joins a GRP with extra nights / days (arrives before or leaves after the group, private extensions), the `RECAP` must hold the programme of ALL participants from the first night booked in a hotel to the last day: one row per date, saying whom each service is for (e.g. `Arusha NP (Marioni)`, `Airport Planet Lodge HB (Florio) + Arusha Explorers HB (Marioni)`), jeep / fees / activities / rooms summed per day (e.g. `=250*2` for 1 DBL + 1 SGL). Keep the booking team's check columns (L/M) on the rows they belong to (14 Nov 2026, GRP2212 Marioni).
Anything missing: list it and ask, don't fix silently. Calc not open in Excel on his PC; after a local edit wait for Dropbox sync before any Hub action.

## 3. Confirm

1. `confirm_preview` with start, mid / mid2 (or NA), end, destination, grp (NONE unless a real gruppo a raccolta). Show the new folder name, every check/warning AND the booking email it returns (`email`: To / Cc / subject / body).
   Kenya in the folder name if the trip includes Kenya; fam trips = agency + "FamTrip". Destination: leave it empty (Tanzania) for a safari, also with a Zanzibar/beach extension; `ZNZ` (or another suffix) only when the whole trip is in that destination, because it ends up in the folder name (13 Oct 2026).
2. Changes to the email go in an `email` object (`to_add`/`to_remove`/`cc_add`/`cc_remove`, `to`/`cc` to replace, `subject`, `body` for a full rewrite, `body_extra`, `no_invoice`): rerun the preview with it and show the result until Roberto is happy.
   - `body` replaces the template text; the closing ("Thanks / Best Regards, <name>") is added automatically, unless the text already contains "regards" or `keep_closing: false`. To add only a few lines, prefer `body_extra`, which keeps the template.
   - **Roberto's own bookings (agent "Roberto" / folders `-Roberto`):** remove accountant@ (Esther) and nuru@ from the booking email (`to_remove`) and add `no_invoice: true`. Roberto does the invoice and the final programme himself, so the email doesn't ask Esther or Nuru for them (13 Nov 2026, BandiniQuercioli). Also drop the "Nuru - prepare the final program" line (`body` = template text without it, booking notes at the end). Cc as the template (savannah.explorers@gmail.com, saruni@): don't add info@, don't remove saruni@ (13 Nov 2026, SimonePalese).
   - Signed by the request agent by default. When Roberto handles the file, use `sign_as: "rdesibi"` (Roberto De Sibi: name, HTML signature, Reply-To info@; agent "Roberto" / folders `-Roberto` already sign as rdesibi without `sign_as`; never `sign_as: "roberto"` — Roberto Capri left, his user is inactive and the call returns 404, 6 Nov 2026; `sender_name` changes only the name in the closing). Recipients stay the agent's: remove the seller with `cc_remove` if needed (2 Nov 2026, Chinnapong).
3. After his ok on folder AND email → `confirm_booking` with `confirm: true` and the same `email` + `"send": true`: folder to `/001_Safari/`, status Booked, email sent in one call. Check `email_sent`; if false, say so and retry with `send_booking_email` (same edits). If he wants to confirm now and mail later, omit `send` and use `send_booking_email` afterwards.
   - **Where the keys go (26 Nov 2026, Kiboko3paxDec26):** in `confirm_booking` `"send": true` goes INSIDE the `email` object (`"email": {..., "send": true}`); at the top level it is ignored and nothing is mailed (`email_sent` comes back null). `send_booking_email` instead takes the edits as top-level fields (`to_remove`, `body`, `body_extra`, `no_invoice`, `subject`, `sign_as`…), NOT inside an `email` object: nested edits are ignored and the standard template goes out (to accountant@ and nuru@, with the Esther / Nuru lines, without the booking notes).
   - Before any `send_booking_email` with `confirm`, run it once without `confirm` and check to / cc / subject / body are the approved ones.
4. Check that only the confirmed Calc is at the top of the booking folder (the others were moved to `old/` before the preview, §1).
5. **GRP member starting earlier / ending later than the group:** after `confirm_booking` (grp `ADD`) rename the group parent folder with `rename_folder` on the member's request (dry run, then confirm after his ok): prefix and `_START` = the new first date, add `_MIDT<group start>`, `_END` = the new last date; the GRP code stays the group's arrival (e.g. `12_21DEC_FabrizioFlorio_GRP2212(GoWorld-Roberto)_START21DEC_MIDT22DEC_END29DEC2026_BALANCE`). All the group's requests are updated (14 Nov 2026).
6. **New group opened by a client (grp `CREATE`) — programme in the GRP code:** a Duma / Simba / Nyumbu group departure folder carries the programme after the code, as our own provisional departures do (`GRP2108Nyumbu`): `09_02SEP_AdolfoPiazza_GRP0209Nyumbu(Elkebir-Roberto)_START…`. Until the Hub adds it by itself, after `confirm_booking` rename the group parent with `rename_folder` `scope: "group"` (dry run, then confirm after his ok). The client sub-folder keeps its name. When a client joins an existing group (`ADD`), check the parent already has the suffix (20 Nov 2026, AdolfoPiazza). If the programme is already in the name but in another place or form (`NyumbuGRP0209`, `GRP0209_nyumbu`, in the client part), don't add it again: rename to the right form, the word once right after the code (`GRP0209Nyumbu`). Programme in the name ≠ programme in the Calc → ask Roberto.
7. **No booking email when everything is already booked:** e.g. only Orangi Collection nights already confirmed in ResRequest, with safari transfers and activities done by our own guides and vehicles — skip `send_booking_email` (14 Nov 2026).
8. **Lodges on option / waiting for the agency's confirmation → `_PROVISIONAL`, no invoice:** after `confirm_booking` the folder stays `_PROGRESS` while the booking team is taking the options; only when they have finished (options taken, expiry dates known) move it to `_PROVISIONAL` with `update_folder_status` (`request_id` + `"status": "PROVISIONAL"`, dry run, then confirm after his ok). The booking email names the `_PROGRESS` folder. Back to `PROGRESS` the same way. An invoice is never needed for the folder status (30 Nov 2026, Kiboko3paxDec26; PROGRESS first: 30 Nov 2026, FrancescoPistelli GRP3108).

## 3b. Date change on a booked file (2 Nov 2026, Chinnapong)

1. Calc: `fill_calc` on the confirmed sheet with the new `start_date`, lodges and costs (dry run, then confirm); teen discount in H13 + F10 after the last `fill_calc`.
2. Invoice: `update_invoice` with the new dates in the description and the new prices (dry run, then confirm), then `save_invoice_pdf` with `overwrite: true`. A deposit kept as a credit note: `apply_credit_note` (dry run, then confirm).
3. Folder: `rename_folder` with the new dates and `_PROGRESS` while the booking team rebooks; back to the payment tag (e.g. `_BALANCE`) when they have finished. The rename does not update the request `start_date`: change it with `update_request` (dry run, then confirm).
4. Booking mail (`send_booking_email`): new dates day by day, which old bookings to move (deposits / invoices already paid), what not to book (e.g. the Kenya part handled by Roberto). Recipients for a rebooking: glady@ and operations@ (Lydia); no accountant@ / nuru@, and no seller in Cc when Roberto handles the file (`cc_remove`); `no_invoice: true` when the invoice is already updated. Use `sign_as: "rdesibi"` when he handles the file.

## 4. Invoice

Hand off to `invoice-workflow`.

## 5. Final programme (from the Calc)

1. `iti_calc_plan` with `request_id`. If `blocking` is not empty: for each unknown Calc text propose the right lodge / activity / route (`iti_lodges`, …); `iti_save_alias` only after his ok on THAT alias — a new blocking alias that shows up later (e.g. a route after the hotel alias) needs its own ok. Never guess.
   The Hub chooses the sample from the Calc content (`sample_choice`: why, and the closest samples with their %): tell the seller which one. If `sample` is null (no sample close enough), propose one of the closest and pass `sample_id` (this booking only); then check `from_sample_day` against the Calc dates: a non-safari row at the end ("departure (own arrangement)") can take the sample's last day, leaving the real last safari day empty. Fix it after generating (`iti_update_day` the right day, `iti_delete_day` the extra one). Do not tag samples: linking a Calc code to a sample applies to every booking, so Roberto does it on the Hub page (`iti_tag_sample` is a dry run only; with confirm it returns 403 and leaves him a memo). The `sample_id` you pass is for this booking only (16 Nov 2026).
2. `iti_final_from_calc` dry run → confirm after ok. No sample for the Calc programme code → say so, don't invent one.
   - The confirm needs `dates_indicative` (`0` = the Calc dates are exact, `1` = indicative): without it the call is refused (27 Nov 2026, MassimoBellavita).
   - **Flight times and title:** right after generating, compare the arrival / departure times in the program with the Calc and the tickets: a Calc written with AM / PM is misread ("07.10 PM" came out 07:10 instead of 19:10). Fix with `iti_update_program` `arrival` / `departure` in 24h format. The title takes the first name of the guest list: it must be the client of the booking ("Simba Safari – Martina Eliseo"). Dry run, then confirm, before making the PDF / Word (23 Dec 2026, MartinaEliseo).
   - **Families with teens / children:** the Calc keeps them in the adult count (the teen discount is in H13), so the final reads e.g. 4 adults and a price table "Adulto 2200 / Totale pratica (4 adulti) 8292", with the warning "Tot price (F10) … add up to 8800". Right after generating, fix it with `iti_update_program` (dry run, then confirm): `pax_adults` / `pax_teens` / `pax_children`, the title in proper case ("Simba Safari – Famiglia Bellavita", not the name in capitals) and `price_table_json` with one line per type (e.g. Adulto 2200, Ragazzo 12-15 anni 1946 = 2200 − 254, Totale pratica (2 adulti + 2 ragazzi) 8292) (27 Nov 2026, MassimoBellavita).
3. ITI `ref_number` = the Calc name without `_Calc` (e.g. `01_MarcoCiaolo(OceanoPoint-Roberto)_PumbaSafari`).
4. **GRP member:** `iti_final_from_calc` reads the group Calc, so the program gets the group Calc's name (e.g. `01_FabrizioFlorio(GoWorld-Roberto)_SimbaGRP`). Before the Word, set `ref_number` to the member (`iti_update_program`, e.g. `01_FlavioMarioni(SeprioViaggi-Roberto)_SimbaGRP`) and the title in proper case; days not in the sample (extensions, arrival / departure days) need their texts, meals and activities set with `iti_update_day` / `iti_add_day` (14 Nov 2026).
4. Check with `iti_program`: days, lodges, dates, room types, meals; flag days without photo or text. Also flag sample texts that contradict the booking (group / private wording: `rules-client-documents` §4). Last safari day with a game drive (e.g. Manyara before the flight): breakfast + picnic lunch. Domestic flight on the day: `flights` with airline, flight_no, dep / arr from the booking (17 Oct 2026).
5. `iti_document`: `docx` for agencies, `pdf` for direct clients, `guide` for the safari guide (same language as the client programme). Saved as `<ref_number>.docx/.pdf` in the booking folder; on 409 ask before `overwrite: true`.
6. Before creating a flight or transfer route (`iti_create_flight_route` / `iti_create_transfer_route`), look for it with `iti_flight_routes&q=<airport>` / the full `iti_transfer_routes` list: the `from=` / `to=` filter can hide an existing route (ZNZ → ARK 279 was there, a duplicate 301 was created and had to be deactivated). Domestic flight already booked: `flights: [{flight_route_id, airline}]` with the airline actually booked (e.g. 279 + "Flightlink"), not a new route per airline (10 Nov 2026, EneaMeco).
7. Safari starting with a domestic flight (e.g. beach first, then Zanzibar → Arusha) on a sample whose day 1 is the Kilimanjaro arrival: the final takes the sample day ("Aeroporto del Kilimanjaro – Arusha"). Fix it after generating with `iti_update_day`: title, narrative, `flights` (route + airline), `transfers` (hotel → Zanzibar airport 99, Arusha airport → Arusha 5). Beach nights "<hotel> - own arrangement" before the safari: no meals (`meal_*` 0) and a short text ("Giornata libera al mare."); arrival day with the transfer Zanzibar airport → hotel (route 105) (10 Nov 2026, EneaMeco).

## 5b. Booking cancelled

After `rename_folder` to `_CANCELLED` (dry run, his ok): `find_invoices` with `request_id`. Open invoice with nothing paid → propose `cancel_invoice` (`invoice-workflow` §8). Something paid → don't cancel: ask Roberto about penalties / refund (credit note).

## 6. Reminders (only if relevant)

- Savannah needs passport copies (park permits) and a copy of the travel insurance: ask the agency/client.
- Booking team: rooms booked exactly as per the request (room type and pax).

## 7. Final confirmation to the agency (after `booking-check` is all OK)

Reply in the agency's thread, from the mailbox it arrived on (`agency-email`). Model: the Waelti / Fenice mail of 17 Oct 2026. Content, in this order:
1. "ti confermo la pratica: lodge e volo interno sono tutti prenotati e confermati."
2. "Riepilogo:" day by day (date, what they do, lodge, meal plan); answers to the agency's open questions.
3. Confirmed services: every stay (lodge, dates, nights, room, meal plan) and every domestic flight (airline, flight no., times, passengers, baggage 20 kg hold + 5 kg hand on ALL domestic flights, any airline (confirmed by Roberto 17 Oct and 21 Nov 2026)) — with the times the agency needs (e.g. for its own Zanzibar transfer). "Gli orari dei voli interni a volte vengono modificati dalla compagnia: in caso ti avvisiamo subito."
4. NIC / travel insurance (copy with emergency evacuation cover) if still missing.
5. Payment: first `find_invoices` with `request_id` — what is still unpaid. Lines as on the invoice ("<services>: <price> usd x <n> pax", "Totale: <n> usd"), invoice number and due date, then "Coordinate bancarie:" (SE: Exim Bank; SH: AfrAsia, see `invoice-workflow`). Already fully paid → say so instead.
6. "Allego programma confermato ed invoice." — attachments ALWAYS: the final programme Word (`<ref_number>.docx`, regenerated after the last change) and the invoice PDF; check the invoice total = Calc total = mail total before attaching. No programme link for agencies (`rules-client-documents` §2).
Draft the complete .eml (with attachments), show it, send with `mail_send` (`attachments`, `reply_to_uid`, `request_id`; payload > a few MB → post it from a file, `--data-binary @file`) only after his ok on THAT text. Any change after the ok → show it again before sending. Never send a partial confirmation and fix it with a second mail (17 Oct 2026).

## 8. Report (Italian, plain text, no emoji)

```
Conferma <cartella> (prova)
Calc: ok / da sistemare: ...
Nuova cartella: <nome>
Mail booking: A ... Cc ... – testo pronto
Serve da te: ok per confermare / ok per inviare la mail
Poi: fattura (deposito <importo>) e programma finale
```

