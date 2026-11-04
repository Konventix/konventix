# ADR-0098: Badges at the entrance: a pre-printed A6, a label on demand, Konventix as the data source

**Status:** accepted (2026-11-04, operator; decision log Round 24,
D-BDG-01 … D-BDG-13; GitLab #655). Builds on ADR-0004, ADR-0015, ADR-0033,
ADR-0051/0052 and ADR-0065. It does not change ADR-0033: entrance devices stay
free of personal data. The label station is a second device class beside them.

## Context

Until 0.37 a badge was a PDF that the console printed one at a time
(D-ADM-05, `IssueBadge`), carrying the entrance token as its QR. For a LAN party
with several hundred visitors that is the wrong shape. Visitors arrive in a
stream, want a lanyard in their hand within seconds, and want to find each other
afterwards. The operator wanted a badge in two parts: something every visitor
gets alike, and something personal that appears when they arrive.

Three things made this more than a print button. A badge is worn openly, so
whatever its QR code says is shown to everyone in the hall. The entrance
devices that scan tickets deliberately carry no personal data (ADR-0033), and a
printer needs a name. And the printer stands behind the venue's NAT, where
Konventix cannot reach it.

## Decision

1. **A badge is a pre-printed A6 plus a label on demand (D-BDG-01).** Both are
   handed over with a lanyard at the entrance. There is no print-at-home. The
   A6 is produced outside Konventix, the same for everyone.

2. **Konventix is the data source; the printer is not part of it (D-BDG-02).**
   A small client on a Raspberry Pi fetches finished labels and prints them. It
   lives in its own repository, `konventix/label-station`, with its own
   releases, issues and test on real hardware. 0.38.0 still carried a
   reference script under `contrib/label-station`; develop removed it. What
   stays in Konventix (Admission) is the server side: stations, jobs, the
   rendering and the `/api/label-station` contract.

3. **The visitor chooses what the label shows (D-BDG-03).** Five switches per
   ticket: username, name, seat, ticket type, social handles. Until they choose,
   username, seat and ticket type are on; name and handles are opt-in. A
   **profile QR** to `/u/{username}` is on the label whenever the username is
   shown and the holder has one: it follows the Username switch (0.38.1; the
   operator can decide otherwise later). **There is no entrance token on the badge or the
   label.** A label can be changed until the moment it prints; there is no
   deadline. The preview on the ticket page is the very image that is printed.

4. **Connect works by request and acceptance (D-BDG-04), and a connection
   unlocks a contact list per event and each other's social handles (D-BDG-05).**
   The handles are visible to the connection even where the profile hides them.
   There are no direct messages.

5. **The back of the badge is the organiser's (D-BDG-06, D-BDG-10).** Event
   information and the published agenda are printed on the A6, which the
   organiser designs outside Konventix. Konventix provides no print template.
   The label sits on the front and needs a free area of about 103 by 56 mm.

6. **Released with the load-time work in 0.38.0 (D-BDG-07).** The lanes and the
   print switch followed in 0.38.1.

7. **Printer and label (D-BDG-08).** Dymo LabelWriter 550, label 101 by 54 mm
   (Dymo 99014). Konventix renders a one-bit PNG, 1109 by 608 px (300 dpi, the printer's imageable area on the 99014 label), or
   rotated by 90 degrees for the printer's head (the station's `rotate`
   setting, 90 by default). The same data are also delivered as JSON `fields`
   for a client that wants its own layout; the JSON carries only what the holder
   enabled. The image is never stored.

8. **Crew wears the same badge (D-BDG-09).** Same pre-printed A6, same label; only
   the ticket type shows the role, and always does.

9. **The label prints at the first check-in and needs no action from the staff
   (D-BDG-11).** The first standing check-in of an admission queues one `first`
   job. Staff check in through the entrance PWA, take the label from the
   printer and hand over the badge. Re-entries print nothing. Reprints and test
   labels are requested from the console.

10. **A station can stop printing on check-in (D-BDG-12).** The switch "Print on
    check-in" (default on) is per station. Off means only test labels and
    reprints.

11. **Lanes (D-BDG-13).** A checkpoint may have lanes. A scanner may stand on a
    lane; a printer on a lane, on the whole checkpoint (all lanes), or on the
    whole event. All of it is optional; without an assignment the behaviour is
    the checkpoint's. The routing is under "Which printer gets a label" below.

## Why the entry token is not on a worn badge

A badge hangs on a chest all weekend and is photographed. The ticket's QR is a
bearer credential: whoever scans a photo of it may be admitted, and the ticket
is the thing that is checked at the door (ADR-0033). Printing it on the badge
turns every badge into a copy of a key. The QR on the label therefore points at
the public profile page, which is meant to be shown, and the entry token stays
on the ticket. The PDF badge from the console (D-ADM-05) is unchanged and still
carries the token; it is not the badge of this decision.

## Why a label station is its own device class

An `EntranceDevice` receives the delta feed and sends scans, and its whole trust
model is that nothing in either carries personal data (ADR-0033): a lost tablet
leaks ticket references, not people. A printer needs exactly the opposite, a
name and a handle. Giving the printer an entrance device's token would have meant
either breaking that promise or inventing a second, privileged kind of
entrance device. A `LabelStation` is a separate table with a separate token
(`kls_`, stored as a SHA-256 hash, shown once, revocable, with an expiry), bound
to brand and event and optionally to a checkpoint and a lane. Its API is a
different route group with a different guard. It can fetch the jobs of its own
station, load their labels, acknowledge them and report its printer. It cannot
read the delta feed, tickets or any list. An entrance device cannot call the
label API. A test pins that the entrance feed stays free of personal data.

## Why pull and not push

The Raspberry Pi stands at the venue, behind NAT, on a network nobody at the
operator controls. Konventix would need a tunnel, a fixed address or a push
service, and every one of those is something to run and secure. So the Pi asks:
it calls `GET /api/label-station/jobs` regularly, loads each label, prints and
acknowledges (`POST .../ack`, or `.../fail` with a reason). A job that was
fetched and not acknowledged for 60 seconds is delivered again. A job that is
still open after 30 minutes expires: a label for someone who has been inside for
half an hour is not wanted. Jobs are deleted after 30 days; only the job is
stored (admission, station, kind, status, times), never the label. Because the
station asks, `last_seen_at` is a free liveness signal, and the console and the
alert use it. The cost is a delay of one polling interval, which at an entrance
is less than the time it takes to walk to the printer. The contract carries an
`api_version` (1) and the client reports its version and printer state
(`POST /api/label-station/status`, latest report only); fields are only added
within a version.

## Lanes and the routing rules

*Active*: not revoked, not expired. *Online*: seen within 60 seconds. *Least
busy*: the fewest jobs pending or fetched, ties to the oldest station. From a set
of stations, the least busy online one that has "Print on check-in" on is
chosen; if none is online, the least busy enabled one holds the label until it
comes back; if all are off, nothing prints (an explicit off decides, it does not
fall through to the next set). The sets, in order, for a first check-in:

1. the printers on the **scanner's lane**; if none is online, an online
   all-lanes printer of the checkpoint takes over, else the label waits at the
   lane's own printer;
2. else the checkpoint's **all-lanes** printers;
3. else the checkpoint's **lane** printers (an unassigned scanner, or a lane
   without a printer);
4. else the **event-wide** printers (the checkpoint has no active printer at
   all, or the check-in has no checkpoint);
5. else none; that is logged, and a reprint is still possible.

A **console check-in** has no door and takes none of these (0.38.1): the
event-wide printers that print on check-in first; with none, any enabled active
printer of the event, picked as above (online and least busy, else it holds). A
printer with "Print on check-in" off is never chosen for it. Which check-in is
"first" is decided under a lock on the admission: the standing `in` check-in with
the least `(scanned_at, id)`; a database index allows one live `first` job per
admission. Undoing that check-in expires its still-pending job, and an expired or
failed job does not stop the next first check-in from printing.

A set is **never failed over to the next**, apart from the one step in 1. The
reason is where printers stand. A whole-event printer is likely at the info
point, and a label that appears there for someone who walked in at a door is
worse than a label that waits at the door until its printer is back. The same
goes for another lane's printer. An open job at the right place is visible in
the console, and the alert fires when it sits there. A label in the wrong place
is not noticed by anybody.

## Where the code lives

Admission owns settings (`admission_badge_settings`), rendering, stations,
lanes, jobs, the API and the `BadgeIssuance` entry (written when the station
acknowledges, so the reprint flag stays derived from the ledger). Community owns
Connect and the contact list. Admission may not import Community (ADR-0004), so
it builds the profile URL from the brand's host and reads the holder's social
links from its own `Person` read model, projected from Identity's profile event.
The community-module half is described in its SPEC.

## Alternatives considered

**Print the entrance QR on the badge.** Rejected, see above.

**One entrance device class with a "may print" flag.** Rejected: it would give
every tablet the means to read names, or every printer the delta feed.

**Push to the printer, or a tunnel to the Pi.** Rejected as above.

**Konventix drives the printer (CUPS from the server, or a driver in the app).**
Rejected by the operator (D-BDG-02): drivers and hardware are not what Konventix
should own.

**A print template for the A6.** Rejected by the operator (D-BDG-10); organisers
have their own designers and printers.

**Fail a label over to any reachable printer.** Rejected, see routing.

## Consequences

- A visitor's name reaches a printer only if they switched it on, and a changed
  holder resets the switches.
- Mail from a connection request is off by default (in-app only) because a
  stranger can trigger it.
- An instance that prints needs, per event, at least one station, the Pi, the
  printer and genuine Dymo labels (the 550 reads a chip in the roll).
- The client is released independently. A server change that breaks a client
  raises `api_version`; a client treats a missing value as 1 and a higher major
  version as a warning, not a stop.
- Post-deploy steps and the alert are in `docs/operations.md` (Label stations).
