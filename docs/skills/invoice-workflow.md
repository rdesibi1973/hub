---
name: invoice-workflow
description: Create or change a Savannah invoice (SE/SH), register payments in the Hub and the Calc, issue and apply credit notes: dry run, Calc check, confirm after ok, folder status, invoice PDF to Dropbox.
---

# Invoice workflow (Hub)

Use when Roberto asks to make, fix or check an invoice ("fattura"), to register a payment ("è arrivato il bonifico", "pagamento ricevuto", "hanno mandato la contabile"), to issue or use a credit note ("credit note", "nota di credito", "CN"), or types /invoice-workflow.
Reply to Roberto in Italian, short: what you prepared, what needs his ok, next step.

Hub access and fixed rules: as in the project instructions (dry run first, confirm only after his ok; no mail without his ok; never passport numbers; stop and say so when something fails or doesn't add up).

Memo: at the start create one `doing` memo (clear title, linked request/invoice, stable `ext_key` e.g. `work-<client>-fattura`); update it if Roberto says "parcheggia". When Roberto says the work is finished, delete it with `memo_delete` (dry run, then `confirm`; don't leave it as done). Never close it on your own.

Reference list for all payments (SE and SH): https://hub.savannahexplorers.com/modules/leads/payments.php

## 1. Identify the booking

- `find_requests` (name, folder, agency) → `request_id`, folder name, agency.
- `read_calc` on the booking's Calc → total, pax, services, what was already invoiced/paid.

## 2. Issuer and bill-to

- `SE-…` = Savannah Explorers Ltd. `SH-…` = Savannah Holidays Ltd (Mauritius) → AfrAsia account; Roberto checks SH payments himself, not the accountant.
- Etnia (Etnia SRL / Etnia Viaggi) always pays Savannah Holidays (AfrAsia USD).
- Promoturismo = Alhambra Viaggi → invoice to ALHAMBRA VIAGGI.
- Promoservice (Paolo Maresi) is a representative, not invoiced: bill the actual agency.
- Agencies: pass `agency_id`. Direct clients: bill the client.
- Agency without an address in the Hub (`list_agencies` shows `address`): look for it in the agency's mails (signature, often an image) and save it with `update_agency` (dry run, then confirm) before creating the invoice, so the bill-to has the address (13 Oct 2026).
- Agency not in the Hub: `list_agencies` (try the short name and part of the name) first; if it is really missing, propose `create_agency` (name, type `savannah` / `promoservice` for Promoservice agencies / `lamprati` / `elena` for the agencies brought by Elena Perfetti, email if known) — dry run, show Roberto the short name used in the folder tag, `confirm` after his ok; a 409 means it exists: use that id.
- Some `SE-…` numbers are really Savannah Holidays invoices (switched after creation; the number can't change): don't "fix" them.
- Old Zoho invoices are `INV-…` (`import_zoho_invoice`).
- If issuer or bill-to is unclear, ask before preparing.

## 3. Create an invoice

1. Build `items` from the Calc (description, quantity, unit price). Terms: 30% deposit to confirm; balance 60 days before start (direct) or 45 days (agencies). Il Diamante: no deposit, full balance 30 days before arrival.
2. `create_invoice` dry run with `request_id`, `agency_id` (agencies), `issuer` SE/SH, `items`.
3. Show Roberto: issuer, bill-to, lines, total, currency, due date, `calc_check` result.
4. `calc_check` fails → report the exact difference vs the Calc. Never `ignore_checks`, `allow_duplicate` or `allow_overpaid` unless he says so.
5. After his ok → confirm.
6. Offer `save_invoice_pdf` (practice folder; `overwrite: true` only if a PDF already existed and he agrees).
   After a new booking's deposit invoice don't touch the folder status: the booking team sets `_DEPOSIT` when the bookings are done (13 Oct 2026).
7. SH invoices only: propose the payment memo — `waiting`, linked to the invoice, `auto_close_on_payment`, `ext_key` `pay-<invoice number>`, `waiting_on` = client/agency, `due_date` = when to chase, supplier to pay afterwards in `next_steps`. SE invoices: no payment memo.

## Bank details for payment requests

Savannah Explorers Ltd (SE invoices, USD):
- Beneficiary: Savannah Explorers Ltd, Engosheraton, P.O. Box 16726, Arusha - Tanzania
- Bank: Exim Bank (T) Ltd, P.O. Box 1431, 9 Samora Avenue, Dar es Salaam - Tanzania
- Account Number: 0030024670 (USD)
- Swift: EXTNTZTZ

Savannah Explorers Ltd also has a CRDB account — agencies may pay there, it is ours (confirmed by Roberto 30 Oct 2026, GoWorld deposit for SE-2026-0640):
- Bank: CRDB Bank PLC, Tanzania
- Account Number: 0250467872701
- Swift: CORUTZTZXXX
Check an announced payment on the account it was actually sent to (see the POP), not only on Exim.

Savannah Holidays Ltd (SH invoices): AfrAsia account — details from Roberto (not recorded here yet).

## 4. Change an invoice

- `update_invoice` with only the fields that change. `items` REPLACES all lines: always send the full list.
- **One booking = one valid invoice.** When the booking changes (group grows or shrinks, pax or price change, dates moved to another year, trip re-quoted), change the existing invoice with `update_invoice`. If a new invoice is really needed (other issuer or bill-to), in the same session: move the payments of the old one to the new one (`cancel_invoice_payment` on the old, `add_invoice_payment` on the new, same dates and references) and cancel the old one (§8), so no payment is counted twice and no old invoice stays open (15 Nov 2026: Boserman SE-2026-0477 → 0449, Fiore 0248 vs 0256-0259, Mattei, Giordano, LisbiValdez, Finauri, Maldifassi, Kanaloa, Chutima, BTM, Pini).
- Group invoiced per family / per sub-group: cancel the single group invoice, or never create it.
- A trip moved to new dates with the money already paid: don't park the payment as a credit note on the same invoice — keep the payment on the (updated) invoice. Only for a different booking or a voucher for a future trip use a credit note (§7).
- Cancelled trip with money retained as penalty: bring the invoice down to the amount actually retained (one line "cancellation penalty", fully paid); nothing paid → cancel the invoice (§8). Never leave the full amount open: it inflates revenue and open balances (15 Nov 2026).
- Dry run → show from/to and new total → confirm after ok → offer `save_invoice_pdf` with `overwrite: true`.
- SH invoice: if total or due date changed, propose updating its payment memo.

## 5. Payment announced but not received ("in arrivo")

A transfer the client/agency says was sent, or a payment advice (e.g. "Comunicazione di pagamento"), is NOT a received payment:
- do NOT register it in the Hub, do NOT change invoice or folder status, never mark anything paid;
- in the Calc write "ON THE WAY dd/mm/yyyy" in G11 (deposit) or G12 (balance);
- every note written in the Calc is in English ("ON THE WAY", "RECEIVED", "incoming, not yet received"), never Italian ("in arrivo") (19 Oct 2026);
- writing in the Calc: never re-save the file with openpyxl (it drops the saved values of every formula, and `read_calc` / the Hub then miss totals and balances). Insert the note directly into the sheet XML (inline string, other files of the .xlsx copied unchanged), or open the Calc in Excel; first keep a copy in `old/`; afterwards check `read_calc` has no warnings (25 Oct 2026);
- propose forwarding the agency's original payment mail, with its attachment, to Saruni and Doreen, with the folder name in the subject (draft, send only after his ok).

## 6. Payment received

Money actually on the account (bank statement / AfrAsia) or cash collected by Saruni.
1. `add_invoice_payment`: date, amount, method (`Bank Transfer` | `Credit Card` | `Cash` | `Other`), reference, notes (where the proof is: POP file, Calc note). It has NO dry run — it saves at once: show Roberto date, amount and method and call it only after his ok. It refuses duplicates (same amount + reference): never force `allow_duplicate` without asking.
   Proof of payment, in this order: POP in the folder, Calc note ("PAID dd MMM-SARUNI", "CASH COLLECTED…", "RECEIVED…"), the old Zoho invoice PDF in the folder (`INV-…` with "Balance Due $0.00" = paid in Zoho: register its payments on the Hub invoice with the Calc dates and the Zoho number as reference). No proof → ask Saruni (who collects payments and cash), don't register.
2. Calc: amount in F11 (deposit) or F12 (balance), "RECEIVED dd/mm/yyyy" in G11/G12, the bank-statement line as a cell comment. NEVER in columns N "DEPOSIT PD" / O "BALANCE PD" (those are payments to suppliers). Calc not open in Excel on his PC; wait for Dropbox sync before the next Hub action. Write it as in §5 (no openpyxl re-save).
3. Folder status = what is still due: deposit received → `BALANCE`, or `BALANCE-CASH` when the balance will be paid in cash (ask if unclear); everything received → `PAID` (= fully paid). `DEPOSIT` only while the deposit is still due. `BALANCE` also without a deposit when the safari starts within 60 days or in special cases (full balance requested directly): then the Hub warning "no payment is recorded" is expected and can be ignored (Roberto, 11 Dec 2026, SabrinaDellafiore SE-2026-0710). `update_folder_status` with `request_id` (the invoice is not needed) dry run → confirm after ok.
4. Offer the updated `save_invoice_pdf` (`overwrite: true`).
5. SH invoice: its payment memo closes by itself when fully paid; after a partial payment propose updating it (new balance, next chase date). If a supplier must now be paid, remind Roberto (from `next_steps`).

## 7. Credit notes

Our own credit notes `CN-YYYY-NNNN`, always issued on an invoice. A supplier's credit note is not this: it is a memo (`waiting`).
- Check first: `list_credit_notes` (`invoice_id`, `request_id`, `agency_id` or `status`) → total, applied, remaining, source invoice, where it was applied. `get_invoice` shows the same under `credit_notes[]`.
- Issue: `create_credit_note` with `invoice_id`, `amount`, `reason`, `date` if not today. Since 15 Nov 2026 a credit note reduces what the client owes on its invoice (`net_due = total − credit notes`; revenue goes down by the same amount); it is no longer a negative payment. If the client had already paid more than `net_due`, the difference is a **credit to the client** (`credit_to_client`, CN `remaining`) until it is applied to another invoice or recorded as "Refund paid" on the credit note page (money actually sent back). Show Roberto `next_number`, `balance_after`, `cn_available` and any `warnings`; confirm after his ok.
- Notes printed on the CN PDF can be changed afterwards ("Edit notes" on the credit note page / `update_credit_note`): check them before sending — no drafts or leftover text.
- Use the credit on an invoice: `apply_credit_note` with `credit_note_number` (or `credit_note_id`), `invoice_id`, `amount` only for a partial use (default: all the remaining). Show Roberto `amount_invoice`, `balance_after`, `invoice_status_after`, `cn_remaining_after`, `cn_status_after` and any `warnings`; confirm after his ok.
- Never `allow_overpaid` without asking. Refused (409), report it and don't work around it: over the remaining credit, over the invoice balance, another currency (only the credit note page takes an FX rate), cancelled credit note or invoice, credit note already applied to that invoice.
- A credit note applied to its own source invoice, or to another invoice of the same request, is accepted: the request value goes back up by the amount applied (`request_value_change`). Tell Roberto.
- To undo an application: Cancel on the credit note page, or `cancel_invoice_payment` on the `Credit note` payment (the credit comes back).
- Afterwards, as for a payment (§6): folder status from what is still due, offer `save_invoice_pdf` with `overwrite: true`. Applying a credit is not money on the account: nothing to check on the bank statement.

## 8. Cancel an invoice

Periodic check (Roberto, 15 Nov 2026): open invoices (`find_invoices&unpaid=1`, split the search with `q` = `SE-2026-00`, `SE-2026-01`… because of the 100 limit) whose trip is over, or whose booking is cancelled — Hub status Cancelled/Lost **or** a folder name with CANCELLED / CANCELED / CANCEL / typos (also in `/001_Safari/00_CANCELED/00_<year>/`), plus active (also fully paid) invoices on cancelled trips. For each: cancelled → cancel or bring to the penalty; past trip → find the proof of payment (§6) or the duplicate; real credit → follow up.


When a booking is cancelled, or an invoice was issued by mistake / is being re-issued.
1. `cancel_invoice` dry run with `invoice_number` (or `invoice_id`) and a `reason` (short, English, e.g. "Group cancelled by the agency, nothing paid").
2. Show Roberto: invoice, total, paid, `request_value_before` → `request_value_after`, every `warnings[]` line (request still Booked, another active invoice, credit note still holding credit, payment memo that will be closed). Confirm only after his ok.
3. 409 with `payments[]`: money was received. Never work around it (no cancelling payments on your own, no "fix" through the invoice page): ask Roberto — refund / penalty via credit note, or cancel the payments with `cancel_invoice_payment` if they were wrong. Same for a 409 on credit notes applied to other invoices.
4. After confirm: report `memo_closed` (SH `pay-…` memo). Don't `save_invoice_pdf`: the PDF template doesn't show the status, so a new PDF would look like a valid invoice. The folder isn't touched: if the booking is cancelled, `rename_folder` to `_CANCELLED` is a separate step (dry run, his ok).
5. Undo: `restore_invoice` dry run (shows `final_status`: New, or Partially / Fully Paid with active payments) → confirm after ok.

## 9. Report (Italian, plain text, no emoji)

```
Fattura <SE/SH>-… (prova) – <cartella pratica>
Emittente: <SE/SH>   Intestata a: <...>
Righe:
- <descrizione> – <q.tà> x <prezzo> = <totale>
Totale: <importo valuta>   Scadenza: <data>
Controllo Calc: ok / differenza <importo> (<motivo>)
Memo pagamento: proposto (solo SH) / non serve (SE)
Serve da te: ok per confermare
```
