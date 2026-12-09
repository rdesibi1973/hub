---
name: diamante-groups
description: Il Diamante 2027 Panorama groups and set departures: Calc checks, confirming a group (folder move, Hub import), staff mails, invoice, programme without prices.
---

# Il Diamante groups (Panorama della Tanzania)

Use when Il Diamante, a Panorama group (Panorama01…22, PanoramaDavide…) or a Diamante set departure comes up, or Roberto types /diamante-groups.
Reply to Roberto in Italian; staff mails in English; mails to Diamante in Italian ("tu", "Buongiorno <Nome>,"; the closing "Rimango a disposizione… / Buona giornata / Roberto" is in the signature, never in the body — `agency-email` §2).
For anything not covered here, read project memory `areas/diamante-groups` (status of each group, past mistakes).

Hub access and fixed rules: as in the project instructions (dry run first, confirm only after his ok; no mail without his ok; never passport numbers; stop and say so when something fails or doesn't add up).
API reference for the group actions: `docs/AGENT_API.md` in the Hub repo, section "Il Diamante set departures".

Memo: at the start create one `doing` memo (clear title, linked request, stable `ext_key` e.g. `work-panorama05-conferma`); update it if Roberto says "parcheggia". When Roberto says the work is finished, delete it with `memo_delete` (dry run, then `confirm`; don't leave it as done). Never close it on your own. No payment memo (SE invoice).

## 1. Where things are

- Provisional group folders: `C:\Dropbox\itineraries\SafariClassic\it\Agenzia\Diamante\2027-Groups` (`<MM>_<DDMMM>_PanoramaNN_(Diamante-PS-Roberto)_START…_END…_PROVISIONAL`).
- Diamante price files: the two tariff Excels in `C:\Dropbox\itineraries\SafariClassic\it\Agenzia\Diamante\2027`.
- Release date (written rule with Pure, 22 Oct 2026): Pure Tarangire and Pure Ndutu hold every Panorama block until 60 days before arrival (Pure mail saved as `Pure_60day_release_all_Panorama_2026-10-22.eml` in `2027-Groups` and in `bookings` of each confirmed group). Release date of a group = group start date minus 60 days: by then decide with Il Diamante, confirm the rooms sold and release the others at Pure and on our lodges (ResRequest). The release date is written in the Calc of each group (cell F3). The dates are followed in one Hub memo (`ext_key` `diamante-release-dates`), due on the next release date.
- Our lodges (ResRequest): same 60-day release as Pure for Diamante groups, even if the Orangi voucher says block bookings must be confirmed 90 days before arrival (Roberto, 05 Nov 2026). At 90 days before arrival only check the situation (rooms sold, what Il Diamante expects); release at 60 days. Both dates are in the release-dates memo. No mail to the booking team about this: they don't release Diamante groups.
- Diamante operations: reservation.africa@ildiamante.com (Vincenzo, Gianfranco, Claudia); Lorenzo at Il Diamante confirms prices when in doubt. Every client booking has a Diamante REF: always quote it.

## 2. Prices — decided case by case with Roberto

### Pricing rule 2027 (agreed with Lorenzo, Il Diamante, 12 Nov 2026)

- **1 jeep, no tour leader** (catalogue set departures): SET DEPARTURE **2-7 pax** tariff — price per person in double room, jeep included (no jeep line).
- **2+ jeeps with Davide or another tour leader**: **group** tariff — jeep price + price per person of the month the safari starts.
- Extras on both: balloon 500 pp, bush dinner 15 pp, Masai boma 60 per jeep, extra transfer 80 per car.
- Teen in the third bed: both reductions add up — third bed -15% (accommodation) and teen -300 (park fees; applies also in double or single).
- Festive period: January rate when only the arrival day falls in 16/12–05/01.
- Karatu when the Marera View Lodge is full: Haradali Karatu is our usual alternative, no supplement. If Il Diamante asks for Acacia Farm Lodge instead: supplement **125 USD per person per night** (Roberto, 19 Nov 2026; Acacia 2027 FB high season 222 pp + levy vs Marera 125 pp in the Calc).
- End of season 2027: a joint report with Lorenzo (departures, pax, jeeps), for information only, to plan 2028. No end-of-season adjustment or margin sharing (Roberto, 12 Nov 2026).
- Calc: F9 = price pp + extras pp; F10 = F9 × pax + per-jeep extras (+ jeep only for group tariff) − reductions; note the tariff in G10.

- Which of the two Excels applies, and which price inside it, depends on the group and the period. Never decide it alone and never use price figures from memory.
- For each group: open both Excels, tell Roberto which file and which line/price you think applies and why (group type, pax, period), and wait for his ok before using it in the Calc or the invoice.
- If Roberto is unsure, prepare a short mail to Lorenzo (Il Diamante) asking to confirm the price (Italian, "tu"; draft as in `agency-email` §2; send only after his ok).
- Once agreed, note the price and its source (file + line) in the report, so the same case is not asked twice.
- Check the Calc against the agreed price; report differences to Roberto instead of fixing them.

## 3. Calc check (before confirming)

- Set departures include balloon, bush dinner and Masai boma; Diamante tells us only if someone skips an activity. The bush dinner is charged to Diamante but has no cost in the Calc.
- Extra services (pre-night, day use) = own Calc rows in chronological order; an extra on the same date as a group day goes into that day's row.
- Before writing any day activity, check the row date (A17 + offset): the balloon once landed one row off.
- Marera is FB: next day's lunch included.
- Panorama groups close at max 6 pax: with 5 pax only one more, as a single — keep the last room of the block.
- Ndutu: from June 2027 book Ndutu Naabi Glamping (our lodge).

## 4. Confirm a group (Agent API — no Dropbox connector, no import page)

1. `move_group_folder` dry run with `source` = the provisional folder name (or full path under `/itineraries/SafariClassic/it/Agenzia/Diamante/2027-Groups/`). It moves it to `/001_Safari/` and turns `_PROVISIONAL` into `_BALANCE` (default `new_suffix`; `new_name` only if the name must change).
   - Pax arriving before the group (pre-night): START = first arrivals' date, MIDT = group arrival date → pass the full `new_name`.
   - Pass `import` with the Hub fields (pax, value_usd, notes…) to create the Hub request in the same call.
   - Show Roberto: from → to, warnings, blocking, import preview (duplicates). Confirm after his ok.
   - Move ok but import failed (`moved: true, imported: false`) → report it and run `import_group_folder` separately; don't move the folder again.
2. Folder already in `/001_Safari/` (or import still missing): `import_group_folder` with `folder`, `pax`, `value_usd` (optional overrides). `exact` duplicate → `mode: update` + `target_id`; never `allow_duplicate` without asking. NOT `create_request`.
3. Hub request: status Booked, payment Balance.
4. Payment: no deposit — full balance due 30 days before arrival, followed with the `_BALANCE` folder status and payments.php.

## 5. Staff booking mail

- To Glady AND Lydia: operations@savannahexplorers.com (never Glady only). English. From Gmail (see `agency-email` §2).
- Subject with the folder name (no payment suffix).
- Content: group, dates, pax and rooms (exactly as per the request), lodges per night, activities (balloon, bush dinner, boma), Diamante REF.
- Priority when checking supplier bookings: make sure the rooms are still held (not released), not just deposits.
- Room-type changes (e.g. a triple) only when the group is closed; unsold block rooms decided 60 days before arrival; Tarangire Safari Lodge lunch booked only at the end, with final pax.
- While the group is open, do not ask suppliers to update notes, names, rooms sold or invoices (ResRequest notes, Pure invoices…): it is extra work and confuses the suppliers. All of this is done once, when the group is closed. Before that, only make sure the block is still held.

## 6. Invoice

`invoice-workflow`: one SE invoice to IL DIAMANTE BLU SRL, one line per item, matching the breakdown sent to Diamante, at the prices agreed in §2; due 30 days before arrival.

**Sending the invoice** (Lorenzo, 12 Nov 2026): a new mail (not a reply in other threads) from savannah.explorers@gmail.com
to **reservation.africa@ildiamante.com** (they check it and archive it), Cc **fornitori@ildiamante.com** (they add it to the
payment schedule) and Lorenzo (lorenzo.rettore@ildiamante.com). Subject "Fattura <number> - <group> <dates>"; body: group, dates,
pax with rooms and REF, total and due date; PDF attached. An updated invoice says which one it replaces. Draft `.eml` first,
send only after Roberto's ok. Send each invoice when its group is closed (sold pax final), not before.

**Departures tracker** `Diamante/2027/Diamante_2027_Partenze.xlsx` (one row per departure, for the end-of-season report with Lorenzo): every time a Diamante invoice is created or changed, or a group is booked, cancelled or changes pax/jeeps, update its row — status (BOOKED / PROVISIONAL / BLOCCO / CANCELLED), tariff (2-7 pax / Gruppi), adults/teen/child, jeeps, tour leader, invoice number, total (invoice, or Calc F10 if not invoiced yet), cost (Calc B7); PromoService 5% of the total and the net margin are formulas. The tracker is INTERNAL and is never sent as it is: for Lorenzo build a separate file with only the shared columns (departure, dates, status, tariff, pax, jeeps, tour leader, invoice, total) and no legend/notes. Never mention PromoService, its commission, our costs or margins to Il Diamante (Roberto, 12 Nov 2026). Cancelled groups stay in the list without amounts.

## 7. Programme

Final programme from the Calc (`booking-confirmation` §5), WITHOUT prices, as Word (docx). Exclusions: NIC (mandatory insurance for all visitors to Tanzania); no ZIC/Zanzibar lines for safari-only groups.

## 8. Report (Italian, short)

```
<PanoramaNN> <date> – <pax> pax – REF Diamante <...>
Prezzo proposto: <file> – <riga> = <importo> (perché) – da confermare / confermato da te / da chiedere a Lorenzo
Calc: ok / differenze: ...
move_group_folder (prova): <vecchio nome> → /001_Safari/<nuovo nome>
Import Hub (prova): duplicati nessuno / possibile #id
Mail staff: bozza pronta per operations@
Serve da te: ok su prezzo / spostare / importare / inviare
```
