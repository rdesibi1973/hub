---
name: staff-compensations
description: Sales staff commissions (Anderson, Nuru, Agustin, Asia, Daniela): rules per seller and markup (updated 7 Dec 2026), the monthly calculation Claude does from the sellers' own lists and the Hub, where it is tracked, how to record what was paid.
---

# Staff compensations (sales commissions)

Use when Roberto asks to calculate or check commissions ("commissioni", "<venditore> - commissioni <mese>", "Commission for ..."), to rate a request against the commission scale, or types /staff-compensations.
Reply to Roberto in Italian, short: what is ok, what doesn't add up, what needs his decision.

Monthly workflow (Roberto, 4 Dec 2026; Saruni is moving to other duties): every seller (Anderson, Nuru, Agustin, Asia, Daniela) sends their own list of the month's bookings by mail to info@, as Asia and Daniela already do. Claude does the calculation from the Hub (§4) and keeps it in the verified worksheet (§1); Saruni's Drive worksheet is no longer the reference.
Never pay, never write "paid" in a Calc, never send mails without Roberto's ok.

Hub access and fixed rules: as in the project instructions (dry run first, confirm only after his ok; no mail without his ok; never passport numbers; stop and say so when something fails or doesn't add up).
Memo: at the start create one `doing` memo (stable `ext_key` e.g. `work-commissioni-<mese>`); update it if Roberto says "parcheggia"; delete it only when he says the work is finished.

## 1. Where commissions live

- Old worksheet (Saruni's, up to Nov 2026, history only): `TotalRequests 2026.xlsx` / `TotalRequests 2026_backup.xlsx` on Google Drive (savannah.explorers@gmail.com, `My Drive\Commissions\`), one worksheet per month; the Hub "Commissions" card opens it. Saruni fills it and announces it by mail to info@ ("Commission for ...", usually no attachment).
  - Columns: A seller, B folder/client, C sale value USD, D commission (formula `=C*rate`), E status notes ("ok", "not yet received", "paid <MONTH>" on the TOTAL row), J/L/M payment table (bank account, USD, TSH at the exchange rate in L6).
- Worksheet (Claude's, the reference from Dec 2026): `C:\Dropbox\Exchange\Savannah-Hub\strategy\Commissioni venditori 2026.xlsx`, one sheet per month (e.g. "Nov 2026"): seller, booking, Hub confirmation date, invoice total, deposit, markup, our lodges, rate, commission (formula), status (to pay / waiting deposit / December / no comm), note; totals per seller and summary. Each month add a new sheet with the same columns; bookings "waiting deposit" are carried over to the month the deposit arrives. Each month's sheet ends with a PAYMENT TABLE (seller, account holder, bank account, USD = the seller's total, rate USD/TSH, TSH, paid by, status). Anderson, Nuru and Agustin are paid by Greyson, who converts to TSH and fills the rate (Roberto, 4 Dec 2026); their accounts are in the Nov 2026 sheet (copied from Saruni's old sheet). Copy the table to each new month. Asia and Daniela are paid by Savannah Holidays against their invoice (60 USD bank charges deducted).
- Each booking's Calc Excel: once a commission is paid, the amount goes in the ACTIVITIES column with description "paid <MONTH>" (e.g. "paid SEPT"). GRP files: in the client's own worksheet, not the RECAP.
- Seller invoices (sellers who invoice Savannah Holidays Ltd): Alessia → `C:\Dropbox\SafariBookings\SafariBookings 2023_2026\Consultants\Alessia\<year>\INVOICE`; Daniela (Daniela Maggi) → `C:\Users\savan\Documents\DanielaMaggi\2026`. Asia (Asia Caruso) → `C:\Users\savan\Documents\AsiaCaruso\2026` (`Invoice 00N - <date> Asia Caruso.xlsx` + PDF; ask access to that folder once). New invoice = same format as the previous ones, next number, PDF.

## 2. General rules (all sellers)

Rules decided by Roberto on 7 Dec 2026 (they confirm his mail "Sales team meeting minutes" of 17 Dec 2025 and the 2026 special offers). The previous version of this skill is archived in `docs/skills/archive/staff-compensations_rules-until-2026-12-07.md` (also in git history): use it only to see what applied before.

- Commission depends only on the markup applied and on the lodges in the programme, never on the client's language or nationality.
- When: the commission is paid as soon as the deposit has been received. A booking without the deposit stays in the list as "not yet received" and is paid in a later month, when the deposit arrives.
- Base: the full invoice total of the booking (`get_invoice`), even though only the deposit has been paid. This is a big favour to the sales staff.
- Cancellation: if the safari is later cancelled, the commission is recalculated on what the client actually paid (deposit / penalty kept). The difference already paid to the seller is deducted from their next commissions — show it in the report as a negative line on the original booking.
- Markup: the one actually used for the price in the booking's Calc (`read_calc` doesn't return it: open the Calc; D1 = Markup %, D2 = Markup TO %; the effective markup is the one that gives F9 "Price to customer"). When F10 "Tot price" is below B9 (price lowered by hand), compute it as F10 / B7 (Total Costs) − 1: e.g. Blajco Nov 2026, D1 12% but 5,040 / 4,625 = 9% → no commission.
- Agency bookings: Italian and foreign agencies follow the same table as direct clients (Roberto, 7 Dec 2026 — the old "no commission on foreign agencies" and "foreign agents 10% → 0.5%" rules no longer apply).
- Seller = the agent in the folder name, e.g. `Name(Anderson-Drct)`, `Name(Agency-Anderson)`. A seller who takes over a booking already confirmed by another seller (folder already in `/001_Safari/`) does not get the commission (e.g. Encounter Africa / Robison, confirmed to Micky, later followed by Anderson). Check who actually quoted and got the confirmation (agency mails in the sellers' mailboxes).
- Lowering the price of our lodges or of the jeep is the same as lowering the markup. Special agreements and discounts count only if confirmed in writing by Roberto or Greyson.
- The seller's job is to sell in the interest of Savannah, which pays salaries, commissions and all the costs (Roberto, 7 Dec 2026).
- Roberto may make exceptions: when a booking doesn't fit, or the seller's figure differs from the rule, don't treat it as an error — list it and ask him.

## 3. Rules per seller

### Anderson, Nuru and Agustin

Same table for all three (Agustin: only from his 6th booking of the month, see below).

| Markup | With The Orangi Collection lodges at full price | Otherwise |
|---|---|---|
| 16% or more | 2% | 1% |
| 14–15% | 1% | 0.5% |
| 10–13% | 0.5% | 0.5% |
| 8–9%, March–May offer (any lodges) | 0.5% | 0.5% |
| below 10% outside March–May, or below 8% | 0 | 0 |

- The 10–13% band includes the 2026 special offer (10% markup, 0.5%), valid also in 2027. The 8% offer applies to safaris in March, April and May, with any lodges.
- "With The Orangi Collection lodges at full price" = all nights in Arusha, Manyara/Karatu and Serengeti Central are in our lodges: Arusha Explorers Lodge (Arusha), Ngorongoro Marera Mountain View Lodge (Manyara/Karatu), Serengeti Kifaru Tented Lodge and Serengeti Orangi River Luxury Lodge (Serengeti Central), each costed in the Calc at no less than the price below. Nights in other zones (Tarangire, Ndutu, North Serengeti, Zanzibar...) don't affect the condition. Check it night by night in the Calc (ACCOMMODATION column J).
- Full price, double room per night:

  | Lodge | Rest of the year | March–May |
  |---|---|---|
  | Arusha Explorers Lodge | 160 USD HB accepted for the commission, but sellers are expected to quote it at 210 HB at least (Roberto, 7 Dec 2026) | 160 HB (120 BB) |
  | Ngorongoro Marera Mountain View Lodge | 250 USD FB | 200 FB |
  | Serengeti Kifaru Tented Lodge | 527 USD FB | 445 FB |
  | Serengeti Orangi River Luxury Lodge | 527 FB (free upgrade from Kifaru, tolerated) or 640 AI or more | 500 FB |

  - In March–May the discounted prices count as full price.
  - Orangi in AI below 640 → special price: find out where and by how much and list it for Roberto.
  - Lower than the table → special price → the "Otherwise" column.
  - Calc formulas are per room (e.g. `=527*$B$1/2` = 527 per double room). Other room types (single, triple): compare per person.
  - When unsure, list it and ask Roberto.
- Trekking: 1%. Trekking + safari in one booking: 1% on the trekking part, the safari part follows the table above (e.g. Ruzzier Oct 2026: =2255*3*0.01+(3525-2255)*3*0.02).
- August: from 1 to 20 August, safaris with an Italian-speaking guide are not sold below 18% markup.

### Asia, Alessia, Daniela

Daniela also gets a fixed fee of 500 USD per month on top of her commissions (her invoice to Savannah Holidays shows it as a line "Salary"). November 2026: no sales, the 500 USD was postponed to December (Roberto, 4 Dec 2026), so December pays 1,000 USD fixed + commissions. When a month has no sales, ask Roberto whether to postpone the fixed fee again.

New requests (from 13 Oct 2026) — commission scale by markup:

| Markup | Commission |
|---|---|
| 25% or more | 4% |
| 21–24% | 3% |
| 18–20% | 2% |
| 12–17% | 1% |
| below 12% | none |

Bookings already in progress before then keep the old rule: 2% agency / 4% direct client, no 5-safari minimum.

### Agustin

Full salary when he reaches 5 bookings in the month; from the 6th booking of the month onwards he gets commission with the Anderson / Nuru / Agustin table above (markup + lodges) (Roberto, 7 Dec 2026). Counting: Hub "Booked" date, calendar month (1st to last day), a booking without the deposit paid does not count. The Booked date is the request's `confirmation_date` (`request_resume`); the month written next to a booking in a list ("Oct booking") is not reliable. In the report, write next to each booking the date it was confirmed in the Hub and its position in that month (e.g. "confirmed 16 Nov, 1st in November - no comm") (Roberto, 4 Dec 2026: Saruni had paid 0.5% on all 7 November bookings).

## 4. Monthly calculation

Start from the seller's mail (info@, `mail_list` with the seller's name or "commission"). For each booking in the seller's list, and for every booking of that seller confirmed in the month that the list leaves out (`find_requests` agent=<seller> status=Booked, then `request_resume` → `confirmation_date`), plus the bookings carried over as "waiting deposit" from earlier sheets:
1. Real booking: `find_requests` → request, folder in `/001_Safari/`, seller in the folder name. Cancelled (`00_CANCELED`) → recalculate on what was actually paid (§2) and deduct any difference already paid.
2. Deposit received: invoice `paid` > 0 (`find_invoices`), folder status not `_DEPOSIT`. Otherwise → "not yet received", not in this month's total.
3. Not paid before: earlier monthly worksheets + "paid <MONTH>" in the Calc.
4. Calc total = invoice total; a difference → flag.
5. Rate: markup from the Calc → rules in §2–3 (Orangi condition, Orangi special prices, trekking part) → expected %.
6. Amount = expected % × invoice total, computed in code; compare with the seller's own figure and explain every difference in the Note column. Write the month's sheet in the worksheet (§1) with totals per seller; payment table USD × rate = TSH.
7. Also look for bookings of these sellers cancelled since the last payment (`/001_Safari/00_CANCELED`) whose commission was already paid → deduction.

## 5. After Roberto's ok

- Write "paid <MONTH>" + amount in each booking's Calc (ACTIVITIES column; GRP → client's worksheet). Calc not open in Excel on his PC.
- Sellers who invoice Savannah Holidays (Asia, Daniela; Alessia for her remaining files): prepare their invoice as in §1, 60 USD bank charges deducted.
- Reply to each seller with the result (their language: English for Anderson, Nuru, Agustin; Italian for Asia and Daniela), as a reply to their mail per `agency-email`, only after his ok: bookings paid, bookings moved to a later month (deposit not received) and why, differences from their figure.
- Mark the paid rows in the worksheet (Status "paid <date>") once Roberto confirms the transfers were made.

## 6. Report (Italian, plain text, no emoji)

```
Commissioni <mese> – <venditore>
Totale venditore: <importo>   Totale calcolato: <importo>

- <cartella> – markup <x>% – Orangi: sì/no (prezzo speciale sì/no) – deposito: sì/no – <y>% di <totale fattura> = <commissione> [ok / venditore <importo>: <motivo>]
- <cartella cancellata> – ricalcolo su <pagato> = <nuova commissione> – da recuperare <differenza>

Da pagare dopo il deposito: ...
Da decidere (eccezioni / fuori regola): ...
Serve da te: ...
```
