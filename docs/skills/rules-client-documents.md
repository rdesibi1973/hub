# Rules for everything an agency or a client sees

Not a skill: the shared rules that `sales-agent`, `agency-email` and `booking-confirmation` read before writing anything an agency or a client sees: the ITI programme, its Word / PDF, the client link, quote and confirmation emails. Later the Hub's AI buttons for the staff will read this same file (Phase 2), so the rules live here only, not copied in the skills.
Only rules about the content go here. How to work (asking Roberto, dry runs, the order of the API calls) stays in each skill.
When a rule changes, change it here (with the date) and not in a skill.

## 1. Prices

- The price to the customer (Calc F9) is the same figure in the Calc, the programme and the email. The only exception is a special price for a direct client, which goes only in the email (see below).
- **Direct clients:** the programme (ITI / PDF) always shows the rack price (F9), also when we grant a discount or a special price. The discount or special price goes only in the quote email ("per voi possiamo fare … usd per persona"), never in the programme or the PDF, so a programme forwarded to an agency shows the rack. Never give a direct client the STO or net price. No "riservata / personale" disclaimers (16 Oct 2026).
- **Agencies:** net price, "quota netta", "base N pax" (Italian programme price line: "NNNN USD - base N pax").
- **Group departures** (Simba / Duma / Nyumbu di gruppo, GRP): never "base N pax" or "quota netta per il gruppo di N pax" in the email, the ITI price table or the price notes, because the group may hold other travellers. Write "quota netta per persona" (23 Oct 2026, DiCredico).
- **Private group quoted for several group sizes** (one Calc pax sheet per size, e.g. 10 / 11 / 12 pax): one price row per size, "Quota per persona, base N pax", smallest group first, no total. Never for GRP group departures (7 Nov 2026).
- Prices are whole numbers (ITI prints no decimals): teen and child prices are rounded to a whole number so the Calc, the Word and the email show the same figure.
- ZNZ / Pemba transfers are per car, on their own line after the per-person total.
- Zanzibar transfers airport – hotel – airport cost the same for every hotel on the island (only Stone Town hotels may cost less). When the hotel is not known yet (e.g. a quote without the Zanzibar hotel), keep the transfer in the price and don't write that it depends on the hotel's area or that it will be checked (Roberto, 26 Nov 2026, Folli).

## 2. Links and attachments

- **Agencies:** never `links.public`, in an email or anywhere else: it shows our net price. To forward to its client, the agency gets `links.agency` (same page with photos and map, no prices, no T&C, emergency contact only; it keeps the Savannah name and logo) (23 Dec 2026). The Word attachment (`<ref_number>.docx`) stays (19 Oct 2026). Never the normal PDF either: it has a button to the page with prices. An agency that wants no Savannah brand: the neutral PDF (`iti_document` `neutral=1`). `links.agency` hides the price table, not a price typed in the texts: check intro, days and inclusions first. Programs still in Wetu don't have this link: they need a personal program in ITI.
- **Direct clients:** the link in the email ("Qui trovi il programma dettagliato giorno per giorno, con le foto dei lodge: <link>") and the PDF attached.

## 3. Names never shown

- **Domestic flights and balloon safari, before booking:** never name the airline or the balloon operator (programme, Word, email), because we know who operates them only after booking. In ITI the airline is hidden automatically on every client document (web, PDF, Word, public link) until the flight has a `flight_no` (ticket issued, 1 Dec 2026): keep `flight_route_id` (no more manual `custom` flight workaround), and write the inclusions as "voli interni Arusha – Serengeti e ritorno" / "safari in mongolfiera", with no company name. After booking, the final programme and the confirmation to the agency do carry airline, flight number and times (see `booking-confirmation`).
- **Partners** (the Kenya DMC, later Uganda / Madagascar …): never mention them to agencies or clients, not for availability, quotes, lodges or emergencies. They see Savannah as handling everything. Write "we will check availability", not "with our partner in Kenya". The client-facing emergency contact is always Savannah's office; don't mention the partner's Medivac (12 Oct 2026). Every text must be free of the partner's name, brand, domain, e-mails and phone numbers: the Hub refuses (422) a programme text containing them (list: Hub → ITI Settings → Partner names; `iti_supplier_blocklist`).

## 4. Wording

- English emails and programme texts: "program", never "programme" (Roberto's preference, 19 Oct 2026).
- **Group programmes** (STO / Gruppi Word, ITI programmes of GRP folders): never "Safari privato" or "jeep ad uso esclusivo". Group wording: "Safari di gruppo" and "jeep … condivisa con gli altri partecipanti del gruppo". ITI programmes with `safari_type` group get the right cover; the jeep line lives in the inclusions (`iti_update_inclusions`) (26 Oct 2026).
- **Group departure or private safari, who each one suits** (every email that mentions the group departures Duma / Simba / Nyumbu di gruppo, GRP, also a reply that only gives the dates, not just quotes; agencies and direct clients): always explain it.
  - Group departures (gruppi a raccolta) are good value for couples and for people travelling alone who join a group with other participants already signed up. A person alone cannot open a departure (guaranteed with minimum 2 pax).
  - Ready-made groups of 3 pax or more (family, friends, several families together): the private safari is the better choice, with jeep and guide only for them and free dates.
  - Italian wording: "Le partenze di gruppo sono convenienti per le coppie e per chi viaggia da solo e si aggiunge a un gruppo con altre persone già iscritte (la partenza è garantita con minimo 2 partecipanti). Per i gruppi precostituiti da 3 persone in su, come famiglie e gruppi di amici, conviene invece il safari privato, con jeep e guida solo per loro e date libere." (Roberto, 14 and 17 Dec 2026, Via Con Noi and Golden Eagle).
- **Medical evacuation cover:** write "Medivac" (standard inclusion line "copertura Medivac (…)" / "Medivac cover (…)"), never "Flying Doctors", "AMREF" or "AMREF Flying Doctors", in programmes, Word, PDF and emails, in every language (23 Nov 2026; Flying Doctors removed 4 Dec 2026).
- **Private safaris:** no sample text that contradicts it (e.g. "transfer condiviso con altri viaggiatori").
- **Services not quoted** (e.g. a Zanzibar extension still to be priced): never list them as programme days ("Day 12–13: relax on the beach…"), because it looks as if they are included. The day-by-day list stops at the last quoted service ("transfer to Arusha airport – end of our services"); the part not quoted goes in one separate line after the programme ("Zanzibar beach extension: not included in this quotation, we will quote it…") and in the exclusions (14 Nov 2026, MartaDelCastillo).
- **Italian programmes:** no shared-transfer disclaimer on Day 1; "Pranzo pic-nic nel cratere"; "under 12"; guide "in lingua italiana"; savannahexplorers.com; "NIC o ZIC" as mandatory insurance in the exclusions (§5); meal plan stated for beach and Arusha stays.

## 5. Costs outside the quote (exclusions)

- **NIC or ZIC**, the mandatory insurance: one OR the other, depending on the point of entry — mainland Tanzania (Kilimanjaro, Arusha, Dar es Salaam) → NIC; Zanzibar → ZIC. Only one is needed. USD 44 per person; in force since 1 Oct 2026, bought before travel or on arrival; it does not replace the client's own travel insurance. Italian exclusion line: "NIC o ZIC (assicurazione obbligatoria, a seconda del punto d'ingresso), USD 44 per persona"; when the entry point is certain (e.g. arrival at Kilimanjaro) the programme and the email may name only the right one ("NIC (assicurazione obbligatoria per la Tanzania)"). Never "NIC e ZIC" (26 Oct 2026; corrected by Roberto 11 Nov 2026, EKOSEP27Jabali).
- **Zanzibar entry:** no separate visa, the Tanzania visa covers it. Flights Serengeti (Seronera) – Dar es Salaam: no direct flights, they stop in Zanzibar; don't say whether clients change plane (9 Nov 2026, RemoLenci).
- **Zanzibar** infrastructure tax: USD 5 per person per night, paid at the hotel. Only with Zanzibar.
- **Kenya:** mandatory Kenya health insurance, USD 44 per person (children included) plus the portal fees, bought only on the government portal together with the eTA (etakenya.go.ke or insurance.ecitizen.go.ke; no policy document: keep the reference and the "Valid" screenshot). In force since 6 Oct 2026; EAC citizens exempt. Italian exclusion line: "assicurazione sanitaria obbligatoria per il Kenya, USD 44 per persona (bambini inclusi) più le commissioni del portale, da acquistare sul portale governativo insieme all'eTA" (15 Oct 2026).
- **Mafia:** "tasse del Parco Marino di Mafia, da pagare con carta di credito all'arrivo", "immersioni ed escursioni extra a Mafia". The flight Arusha – Mafia is "non diretto, di solito con scalo a Dar es Salaam".
