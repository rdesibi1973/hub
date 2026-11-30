---
name: yeadim-groups
description: Yeadimtravel (Israel, Golan) groups and private safaris: Roberto handles them personally; fixed service standards (lunches, rooms, breakfast, Serengeti sundowner), Ngorongoro 24-hour rule, 2027 rates, checks before quoting and confirming.
---

# Yeadimtravel groups (Israel)

Use when Yeadimtravel / Yeadim, Golan, or an Israeli group from this agency comes up, or Roberto types /yeadim-groups.
Reply to Roberto in Italian; mails to Golan / Yeadimtravel in English ("program", not "programme"); staff mails in English.

Hub access and fixed rules: as in the project instructions (dry run first, confirm only after his ok; no mail without his ok; never passport numbers; stop and say so when something fails or doesn't add up).
General flow (request, quote, confirmation, invoice): `sales-agent`, `booking-confirmation`, `invoice-workflow`, `agency-email`. This skill only adds what is specific to Yeadimtravel.

## 1. Who and how

- Agency: Yeadimtravel (Israel), owner Golan. Premium groups, mostly older travellers, usually with a tour leader (TL free); 3 jeeps = up to 18 pax + TL.
- From the 2027 season Roberto handles Yeadimtravel personally (quotes, changes, contact with Golan). Earlier files were handled by Anderson and Sultan (sellers).
- New Yeadimtravel requests: assign to Roberto in the Hub; folder and Calc names `<Name>(Yeadimtravel-Roberto)`. Agency name always `Yeadimtravel` exactly, order (Agency-Agent). Older files have `YeadimTravel` and the order swapped in the Calc name (`Sultan-YeadimTravel`): don't copy that.
- Golan's position (Oct 2026): he will not negotiate every quote; he expects our best price from the start. Never quote "high to leave room for a discount".

## 2. Fixed service standards (check in every quote, Calc, staff mail and program)

1. Lunch included on the arrival day AND on the departure day. Arrival day: lunch line or a FB lodge in Arusha (not HB); departure day: hot lunch (Arusha Explorers, 30 pp in the 2027 Calc). If the flight times make a lunch impossible, tell Roberto instead of dropping it.
2. Older travellers: request rooms close to reception / main areas at every lodge, above all at Ngorongoro Marera Mountain View (Karatu), where the cottages are spread out. Write it in the staff booking mail and in the lodge reservation remarks, naming the guests with walking difficulty when known.
3. Breakfast: fresh vegetables (tomatoes, cucumbers, peppers or a fresh salad) every morning. Ask each lodge in the reservation remarks; at the Orangi Collection lodges tell the lodge manager too.
4. Sundowner in the Serengeti, always for their groups: at Serengeti Orangi River Luxury Lodge or Serengeti Kifaru Tented Lodge, one sundowner with 1 drink per person. Put it in the Calc (activities), in the program and in the lodge booking.
5. Dietary / medical notes from the pax list (gluten-free, vegetarian-eats-fish, no spice, walking difficulty) go in the Calc and in every lodge request.

## 3. Ngorongoro – the 24-hour rule (plan it, don't discover it on safari)

- The NCA entry permit is valid 24 hours from the time the jeep enters the NCA gate. Overnight inside the NCA (Lion's Paw, The Rim, Embalakai…) and then driving to the Serengeti easily goes over 24 h.
- Over 24 h → extra 71 USD pp (clients AND TL) + the extra fees for each jeep and guide, even if the crater is not entered again. Fee amounts: from `get_rates`, never from memory.
- How to plan it (crater → Serengeti): morning activity in Karatu → enter the NCA late morning → crater game drive → overnight on the crater rim → next morning continue to the Serengeti, exiting at Naabi within 24 h of the entry time. The Karatu activity goes in the Calc and in the program.
- Before sending a quote with a night inside the NCA: write the gate times (entry, crater, exit at Naabi) day by day and check they fit in 24 h. If they don't, tell Roberto and propose the Karatu morning activity; don't change the program alone.
- If a group will knowingly exceed the 24 h, the extra must be in the Calc and in the price, and stated to Golan in the quote – never charged during the safari.
- Night at Ngorongoro Lion's Paw (inside the NCA): ALWAYS add a second NCA fee of 71 USD per person (clients, children and TL included) on the day they leave the NCA, so the clients leave at a comfortable time with no early start (Roberto, 30 Nov 2026, JonatanRaz). In the Calc: 71*$B$1 in the park fees (col F) of the exit day, "NCA exit >24h 71 pp" in col G; write in the program that they can leave at a relaxed time.

## 4. Programs and prices 2027

- Folder: `/itineraries/SafariClassic/it/Agenzia/Yeadimtravel/2027/` (C:\Dropbox\itineraries\SafariClassic\it\Agenzia\Yeadimtravel\2027). Two programs requested by Golan, 8 days / 7 nights, each with Calc (tabs 6 / 12 / 18 pax), Word program and rate sheet:
  - Summer Safari (`SafariSummer_Calc.xlsx`, `SafariSummer_Yeadimtravel_2027.docx`): Arusha Explorers – Tarangire / Marera – Crater / Lion's Paw – Orangi River 2 nights – Mara Pure Migration 2 nights – flight Kogatende-Arusha, hot lunch Arusha Explorers, JRO.
  - Winter Safari (`SafariWinter_Calc.xlsx`, tabs HIGH = Jan–Mar & Dec, LOW = Apr–Nov; `SafariWinter_Yeadimtravel_2027.docx`): Arusha Explorers – flight Arusha-Seronera, Orangi River 2 nights – Masek (Ndutu) 2 nights – Lion's Paw – Crater / Marera – Arusha (hot lunch), JRO.
  - A real group = copy of the right Calc tab into the request folder, with the real dates and pax; then check it against §2 and §3.
- Internal rate sheet: `Yeadimtravel_2027_Rates_INTERNAL.pdf` in the same folder. Use it, not prices from memory; if a lodge contract has changed, tell Roberto before quoting.
- Selling prices are net per person with 1 TL free, plus single supplement. Markup 10% (unless Roberto sets another).
- Price for EVERY group size from 6 to 18 pax + TL — one Calc sheet per size (6PAX, 7PAX … 18PAX), not only 6 / 12 / 18: otherwise with e.g. 10 pax Golan claims the 12-pax price and we lose, because jeeps and TL are spread over fewer payers (Roberto, 20 Nov 2026, YoungAdults).
  - Jeeps: max 7 people per jeep, TL included → 6 pax = 1 jeep, 7–13 pax = 2 jeeps, 14–18 pax = 3 jeeps.
  - TL costs per day in col P, spread with `=ROUNDUP(H4/$B$1,-1)` added to F9 (`=<rounded D10>+ROUNDUP(H4/$B$1,-1)`). TL at the Orangi Collection lodges: 50 contribution under 12 pax, free from 12 pax (only the 71 concession inside the Serengeti); other lodges per contract (e.g. Pure: TL 100 per night under 15 paying, free from 15).
  - In the mail to Golan always explain why the price per person goes up at 7 and 14 pax (a new jeep: jeeps and TL are fixed costs shared by the paying travellers) and why we give a price for every group size.
  - Always state the single supplement (single cost difference per lodge in col R, `H7 =CEILING(R30*(1+$D$2),5)`); triple rooms at the same price per person.
  - Arusha Explorers Lodge: maximum 9 rooms per group — larger groups need some triple rooms; say so in the program and the mail.
- Payment terms 2027 for Yeadimtravel: deposit 20% at booking, balance 45 days before arrival.
- Every Yeadimtravel program (proposal and final) must print Yeadimtravel's own T&C with the 20% deposit, never the standard AGENTS version (30%) — Roberto, 20 Nov 2026. The Hub keeps it as the standard version **YEADIMTRAVEL AGENTS**, set on the Yeadimtravel agency (id 87, `agencies.iti_terms_id`): programs created for a Yeadimtravel request get it by themselves (`terms.source` = `agency`). After creating the program, check `terms` in `iti_program` (`name` YEADIMTRAVEL AGENTS, `deposit_pct` 20); if it is not, `iti_update_program` with `fields.terms_id` = the YEADIMTRAVEL AGENTS id (`iti_terms_list`) — on a program with a dedicated T&C (`variant: custom`, e.g. 476 JonatanRaz, made 30 Nov 2026 before the agency version existed) remove that first with `iti_terms_override` `"remove": true`, which puts the agency version back. If `iti_terms_list` has no YEADIMTRAVEL AGENTS yet or agency 87 has no `iti_terms`, tell Roberto (create: `iti_terms_save` from STANDARD AGENTS with `replace` 30% → 20% / 30 % → 20 %; then `update_agency` `iti_terms_id`, both dry run first). Then regenerate the Word / PDF and check they print "20% deposit". Never send Golan a Word with the 30% deposit.
- Any price below the sheet, or any change to the markup: only with Roberto's explicit ok.

## 5. Checklist before sending a quote or confirming

```
Yeadimtravel <Name> <dates> – <pax> + TL – <jeeps> jeep
Prezzo: <program> <season> <pax band> = <USD pp> + suppl. singola <USD> (rate sheet 2027)
Pranzo arrivo: ok / manca – Pranzo partenza: ok / manca
Ngorongoro 24 h: ingresso <ora> – uscita Naabi <ora> = ok / sfora (proposta: …)
Camere vicino reception (Marera e altri): richieste sì / no
Colazione con verdure fresche: richiesta ai lodge sì / no
Sundowner Serengeti (Orangi / Kifaru, 1 bibita pp): nel Calc, nel programma e nella prenotazione sì / no
Note pax (dieta, mobilità): riportate nel Calc e nelle richieste lodge sì / no
Termini: deposito 20% – saldo 45 gg prima
Serve da te: …
```

## 6. Feedback from Golan, October 2026 group (for context)

Very positive about the organisation and the personal attention. Special thanks to Andrew (manager, Serengeti Orangi River Luxury Lodge) and to the staff of Orangi and of the lodge in Karatu. The points in §2–§4 come from that feedback.
