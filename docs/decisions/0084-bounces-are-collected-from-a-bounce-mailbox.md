# ADR-0084: Bounces are collected from a bounce mailbox

**Status:** accepted (2026-10-20; design
`docs/superpowers/specs/2026-10-20-mail-bounce-collection-design.md`, #562,
0.33.0). Amends ADR-0041 point 4 ("provider bounce webhooks"). Uses the
"configuration default, console override" shape of ADR-0058, ADR-0082 and
ADR-0083.

## Context

Per-brand transports are plain SMTP (ADR-0028) and emit no webhooks, so
ADR-0041's provider bounce webhooks had nothing to listen to. Bounces went
back to the From address and were read by nobody; an operator typed
suppressions in by hand, and #529 built everything downstream of a
`hard_bounce` suppression. Dev and staging send through Mailpit; production
keeps its relay until after 1.0 and then moves to Mailcow (Postfix +
Dovecot), which keeps the envelope sender and supports plus addressing.

## Decision

1. **A dedicated bounce mailbox per transport.** Every outgoing mail's SMTP
   envelope sender (`Return-Path`, set as a header because Laravel builds the
   envelope from `Sender:` > `Return-Path:` > `From:`, and `Sender:` reads
   "on behalf of" in Outlook) is the transport's bounce address — as VERP
   `bounces+<token>@domain` unless switched off. From and Reply-To stay.
   The operator's mailbox comes from the environment (`MAIL_BOUNCE_*`, the
   password in the `mail` secret group) with console overrides; a brand with
   its own SMTP may bring its own. A mailbox counts only when address, IMAP
   host, username and password resolve; a brand mailbox only while the brand
   has its own transport. The environment's password applies only while the
   effective IMAP host and username equal the environment's own, so removing
   a console password can never send it to another server. Nothing
   configured: nothing changes but the Message-ID.
2. **Signed references, no address fallback.** `token = lower(ulid) "-"
   sig`, where the ULID is the delivery-log row's id and `sig` the first 50
   bits of HMAC-SHA256 under a key derived from APP_KEY (previous keys
   accepted). Konventix always sets `Message-ID: <token@from-domain>`, so a
   bounce that quotes our headers is attributable with VERP off. A bounce
   whose reference does not verify changes nothing; the suppressed address
   is the delivery row's `recipient_email`, never the DSN's.
3. **One pipeline, two sources.** `messaging:collect-bounces` (every 5
   minutes, `onOneServer`, overlap lock 15 minutes, 4-minute budget, 200
   mails) reads each mailbox over IMAP (`webklex/php-imap`'s protocol
   layer), and `messaging:ingest-bounce {path}` reads one file; both hand
   the raw source to `BounceProcessor` (parse → classify → attribute →
   record). Konventix never deletes from the mailbox: every handled mail
   moves to `Processed` or `Unrecognised`. The server must offer MOVE or
   UIDPLUS; there is no folder-wide expunge, so a server with neither is
   refused. A mail whose recording keeps failing stays for the next pass and
   moves to `Unrecognised` (reason `aged_out`) after three days, so one
   poison mail cannot starve the rest.
4. **Classification.** RFC 3464 first, then conservative text heuristics,
   then auto-replies (MTAs mark their own bounces auto-replied). 4.x.x is
   soft; of 5.x.x, 5.2.2, 5.2.3, 5.4.7 and the classes 5.3, 5.5, 5.6, 5.7 are
   soft — they describe our message, sender or the receiving system, not the
   address.
5. **Effects.** A hard bounce suppresses the address (`hard_bounce`); the
   third soft bounce of distinct deliveries within seven days does too
   (`soft_bounce_repeated`). Identity marks accounts for both reasons and a
   lift clears either (amends ruling U6 of #529). The delivery row moves
   from `sent` to `bounced`, which still counts as sent.
6. **Console.** A Sperrliste (`messaging.manage-suppression-list`, granted
   to Operator Admin) lists and lifts mail suppressions; mail settings show
   the bounce mailbox with a uniform-failure "Verbindung testen" and the
   recent bounces; the message log shows "Unzustellbar (Bounce)". Mailbox
   passwords are never flashed back to the form (`dontFlash`).

## Consequences

- Relays that rewrite `MAIL FROM` for their own bounce handling (SES,
  Mailgun, Brevo) never deliver bounces to this mailbox.
- The bounce domain must be allowed to send for by SPF; DMARC alignment
  through SPF holds only for the From domain or a subdomain, otherwise DKIM
  must carry it.
- Complaints (ARF) and provider webhooks remain out of scope; ARF mail lands
  in `Unrecognised`.
- The mailbox holds personal data; its retention is the mail server's
  (operations recommends an expiry for both folders).
