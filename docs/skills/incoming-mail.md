---
name: incoming-mail
description: Read the new mails on info@ and put the first requests of private (direct) clients into the Hub's Incoming with incoming_add, so the hourly auto-assign job gives them to a seller. Not agencies, suppliers, replies on existing requests, newsletters or spam.
---

# Client mails on info@ → Incoming

Use when Roberto says "porta le richieste di info@ in Incoming", "leggi le nuove richieste su info@", "controlla info@ per
nuovi clienti", or types /incoming-mail. Reply to Roberto in Italian, short.

Hub access and fixed rules: as in the project instructions (dry run first; never passport numbers; stop and say so when
something fails or doesn't add up). API reference: `docs/AGENT_API.md` → "Incoming: direct-client leads and automatic
assignment". Hub page: Incoming Leads (`staging.php`), panel "Seller load".

## What the Hub does after you (don't redo it)

Every hour (cron-job.org, minute 10) the Hub syncs HubSpot and evaluates each new Incoming lead once: language → seller
(Italian → Nuru / Anderson / Asia; English → Agustin, Nuru / Anderson when he has many more or is on leave; other languages →
Agustin / Nuru / Anderson), lowest load of the last 7 days, leave from the leave sheet. Agencies, spam, duplicates and unclear
leads are held and Roberto gets a mail. **Shadow mode** until Roberto turns it live: the job only proposes (column "Auto").
Your job is only to bring the mail leads into Incoming — never assign them yourself, never `create_request` for them.

## 1. New mails

- `mail_list` on info@ (`folder` INBOX, `since` = the day of your last run or yesterday, `limit` 100). Never `mark_seen`:
  Roberto reads info@ himself and the mails must stay unread. No `mail_flag`, no `mail_move`.
- Skip at once (from the list): our own addresses (@savannahexplorers.com, savannah.explorers@gmail.com, dany.savexp@gmail.com),
  HubSpot / website notifications (those leads already come from HubSpot), suppliers / lodges / airlines, banks, newsletters,
  automatic replies, delivery failures.

## 2. Is it a new private client?

`mail_get` (without `mark_seen`, without `request_id`) for the remaining ones. Add it only when **all** are true:
- a person asks for a trip for themselves / family / friends (safari, Kilimanjaro, Zanzibar, Tanzania…);
- not an agency or tour operator: no "nostri clienti", "per un cliente", "tour operator", "agenzia", net rates, a travel
  company domain or signature, nor an agency already in the Hub (`list_agencies` by name / domain when in doubt);
- not about an existing request: `find_requests` by the sender's email (and by name). A hit → it is a reply for that seller,
  don't add it (tell Roberto in the report if it looks unanswered);
- not a reply in a thread (`in_reply_to` set, "Re:" to one of our mails) — unless it is clearly a new trip from a new person.

When unsure, don't add it: list it in the report as "da vedere".

## 3. Add it — dry run, then confirm

`incoming_add` (POST) with:
- `customer_name` = the client's name and surname as signed / in the sender (no `(…)` tag; no agency name);
- `email` = the sender's (or Reply-To) address; `phone` if written in the mail;
- `text` = the client's request as written (the body without the quoted thread and the signature; **delete any passport
  number**); `subject`; `message_id` = `message_id` from `mail_get` (mandatory: it prevents doubles); `mail_date` = YYYY-MM-DD;
- `language` (`it`, `en`, `fr`, `es`, `de`…) — the language the client wrote in;
- `destination` / `period` / `pax` only when the mail says them clearly.

First without `confirm`: check `dup_flag` (possible / definite → still add it: the job will hold it and Roberto decides,
but say so in the report). Then the same call with `"confirm": true`. A **409** "already in Incoming / already handled" is
fine — skip it. Mail leads are not mailed to the client; nobody answers from here.

## 4. Report (Italian, plain text, no emoji)

```
info@ → Incoming del <data> (mail lette <N>, dal <data>)

Aggiunte a Incoming: <N>
- <nome> <email> — <lingua> — <oggetto breve> [duplicato possibile #id]

Da vedere (non aggiunte): <N>
- <mittente> — <oggetto> — perché: <agenzia? / risposta a richiesta #id / non chiaro>

Il job orario le valuta al prossimo giro (minuto 10); proposte nella colonna Auto di Incoming.
```
