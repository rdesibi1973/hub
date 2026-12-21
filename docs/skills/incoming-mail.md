---
name: incoming-mail
description: Roberto gives one or more sender addresses (new client requests on info@); read those mails and bring each request into the Hub — straight to the seller he names with create_request, otherwise into Incoming with incoming_add so the hourly auto-assign job picks the seller. A scan of the whole inbox only when he asks for it.
---

# Client mails on info@ → new requests

Use when Roberto gives one or more email addresses of new requests on info@ ("queste sono nuove richieste: a@x.it,
b@y.com", "crea la richiesta per la mail di …", "assegnala a Nuru"), or types /incoming-mail. Reply in Italian, short.

Hub access and fixed rules: as in the project instructions (never passport numbers; stop and say so when something fails
or doesn't add up). API reference: `docs/AGENT_API.md` → "Incoming: direct-client leads and automatic assignment".
Hub page: Incoming Leads (`staging.php`), panel "Seller load".

**Roberto's list is the decision**: the addresses he gives are new client requests. You don't judge whether to take them —
you read the mail, extract the data and bring it into the Hub. Don't read other mails of info@ unless he asks (§5).

## 1. Find each mail

For each address: `mail_list` on info@ (`folder` INBOX, `from` = the address, `limit` 10). Take the newest mail from that
address that is a trip request; if the client wrote several mails, read them all (`mail_get`) and use them together.
- `mail_get` **without** `mark_seen` and without `request_id`: Roberto reads info@ himself, the mails stay unread. No
  `mail_flag`, no `mail_move`.
- Not found in INBOX → try `q` = the address (it may be in Reply-To or forwarded by a colleague), then tell Roberto.
- More than one candidate and it is not clear which → ask, don't guess.

## 2. Before creating: duplicates

`find_requests` by the client's email and by name (surname). A hit → stop for that address and tell Roberto (request
#id, seller, status): it may be a reply for an existing request, he decides. Same for an agency (the sender writes for
"clienti", a tour operator, an agency in `list_agencies`): say so and wait.

## 3. Extract the data

- `customer_name` = the client's name and surname (signature or sender name; never the agency; no `(…)` tag). Only a first
  name → use the email ("anna.verdi@…" → Anna Verdi) only when it is obvious, else ask.
- `email` = the sender's address (Reply-To if set); `phone` / WhatsApp if written.
- Request text = the client's own words (the body without the quoted thread and the signature; **delete any passport number**).
- `destination` (Safari, Kilimanjaro, Safari+Beach, Meru Trekking, Trekking+Safari, Tailor-made, Other), `period`, `pax` —
  only what the mail says.
- Language the client wrote in. "Eleonora Ongaro" (the blog) mentioned → the folder tag is `EleonoraOngaro` instead of `Drct`.

## 4a. Roberto names the seller → create the request now

"assegnala a Nuru" (or a seller for each address) → `create_request` with `"confirm": true` (rule of 9 Nov 2026, as
`daily-check` §2: no dry run once the seller is known):
`customer_name`, `email`, `whatsapp` (phone), `source` "Email", `channel` "direct", `agent` = the seller, `destination`,
`period`, `pax`, `initial_request` = the request text with the subject on top, `direct_tag` "EleonoraOngaro" only for the
blog referral, `notify_agent: true` (false only when the seller is Roberto De Sibi, id 14). A 409 / `dup_candidates` →
stop and tell Roberto, never `dup_override` on your own.
Then `mail_get` once more **with** `request_id` = the new request (logs the client's mail in its timeline; still no `mark_seen`).

## 4b. No seller named → Incoming, the hourly job assigns it

`incoming_add` (POST): `customer_name`, `email`, `phone`, `text` = the request text, `subject`, `message_id` (from
`mail_get`, mandatory: no doubles), `mail_date` (YYYY-MM-DD), `language` (`it`, `en`, `fr`…), `destination` / `period` / `pax`
when clear. First without `confirm` (check `dup_flag`: possible / definite → add it anyway, the job holds it, say so),
then with `"confirm": true`. A 409 "already in Incoming / already handled" → skip it.
The job runs every hour at minute 10: Italian → Nuru / Anderson / Asia / Paola, English → Agustin (Nuru / Anderson when he has many
more or is on leave; an Italian client writing in English → the least loaded of Agustin / Nuru / Anderson: the job
recognises them from the email / phone / name, so `language` stays the language the mail is written in), other languages →
Agustin / Nuru / Anderson. It creates the request and notifies the seller; doubtful leads (duplicate, agency, spam,
unclear) stay in Incoming and Roberto gets a mail. Never `create_request` for a lead you put in Incoming.

## 5. Whole inbox — only when Roberto asks ("controlla tu info@")

`mail_list` INBOX `since` = yesterday (or the day he says), skip our own addresses (@savannahexplorers.com,
savannah.explorers@gmail.com, dany.savexp@gmail.com), HubSpot / website notifications (they come from HubSpot already),
suppliers, banks, newsletters, auto-replies. Don't add anything: list the mails that look like new private-client requests
(sender, subject, one line) and wait for Roberto to confirm which ones — then §1–4 for those.

## 6. Report (Italian, plain text, no emoji)

```
Nuove richieste da info@ — <data>

Create e assegnate: <N>
- <nome> <email> → <venditore> — richiesta #<id> <cartella> — notifica inviata
Messe in Incoming (le assegna il job alle <hh>:10): <N>
- <nome> <email> — <lingua> — <oggetto breve> [duplicato possibile #id]
Non fatte: <N>
- <indirizzo> — perché: <mail non trovata / già cliente #id / sembra agenzia / nome da confermare>
```
