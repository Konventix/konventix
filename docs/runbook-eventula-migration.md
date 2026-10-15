# Runbook: Eventula → Konventix

Der Ablauf der Datenmigration, Schritt für Schritt, mit den Befehlen, die
wirklich laufen. Der Entwurf dahinter steht in
`docs/superpowers/specs/2026-09-22-eventula-migration-design.md`; warum es
keinen Importer gibt, steht dort im ersten Abschnitt.

Seit 0.15.0 läuft die Migration auch über die Token-API, mit einem Wrapper
(Abschnitt „Lauf über die API“ weiter unten). Die tinker-Schritte hier bleiben
als Rückfall, bis die Produktion abgenommen ist.

Erprobt am 22.09.2026 gegen `konventix-stage` (Image `0.8.2`).
Jeder Schritt nennt am Ende seine Referenzwerte — stimmen die nicht, ist der
Schritt nicht fertig.

## Vorbedingungen

- Der Dump des Altsystems liegt lokal (`<dump>.sql`, MySQL 8.4).
- `kubectl` erreicht den Zielnamespace, `docker` läuft.
- **Mailversand kann nichts nach draußen schicken.** Auf Staging zeigt
  `MAIL_HOST` auf `mailpit-smtp.mailpit.svc.cluster.local`. Vor einem Lauf
  gegen Produktion: Mail-Driver auf `log` oder Queue pausieren (C2), und das
  vor dem ersten Schritt prüfen, nicht danach.
- Die Ziel-Brand existiert (`sxlan`).
- Der §19-Schalter des Betreibers steht richtig — siehe Schritt 2.1.

Umgebung für alle Schritte:

```bash
export KUBECONFIG=~/.kube/config
export NS=konventix-stage
export WORK=$(mktemp -d)          # Auszüge und Zuordnungen; am Ende löschen
mkdir -p "$WORK/work" "$WORK/map"

# Als Funktionen, nicht als Variablen: zsh zerlegt einen mehrwortigen
# Variablenwert nicht in Argumente, `$KCTX exec …` sucht dann ein Programm
# namens "kubectl --context rancher -n …" und schreibt eine leere Datei,
# ohne sich zu beschweren. In einer Gegenprüfung ist das eine falsche
# Entwarnung.
kx()  { kubectl --context rancher -n "$NS" "$@"; }
psq() { kx exec konventix-db-1 -c postgres -- psql -U postgres -d konventix "$@"; }

export POD=$(kx get pod -l app.kubernetes.io/component=web -o name | head -1 | cut -d/ -f2)
```

## Schritt 0 — Dump in eine Wegwerf-MySQL

Der Dump wird nie in die Zieldatenbank gespielt. Er wird lokal gelesen, und
zwar in einem Container, der danach verschwindet.

```bash
openssl rand -hex 16 > "$WORK/mysql-root-pw"
chmod 600 "$WORK/mysql-root-pw"

docker run -d --name eventula-mig \
  -e MYSQL_ROOT_PASSWORD="$(cat "$WORK/mysql-root-pw")" \
  -e MYSQL_DATABASE=eventula \
  -p 127.0.0.1:13306:3306 \
  mysql:8.4 --skip-log-bin

until docker exec eventula-mig mysqladmin ping -uroot \
      -p"$(cat "$WORK/mysql-root-pw")" --silent 2>/dev/null; do sleep 2; done

docker exec -i eventula-mig mysql -uroot -p"$(cat "$WORK/mysql-root-pw")" \
  eventula < <dump>.sql

export EVENTULA_MYSQL_PW_FILE="$WORK/mysql-root-pw"
cd konventix-poc/contrib/eventula-migration
```

An `127.0.0.1` gebunden, damit die Produktionsdaten nicht im Netz stehen.

**Jeder** MySQL-Aufruf braucht `--default-character-set=utf8mb4` — die Skripte
tun das. Die Tabellen sind `utf8mb3_unicode_ci` mit sauberem UTF-8; ein Client
mit der Standard-Collation `latin1_swedish_ci` zeigt `Bioh?rnchen` statt
`Biohörnchen` und schriebe den Müll auch so weiter.

Referenz: 59 Tabellen, `select count(*) from users` = 932, `max(id)` = 973
(Dump `2026-09-22-001.sql`; die frühere 973 war die höchste Id, nicht die Anzahl).

## Schritt 1 — Nutzer

### 1.1 Rollen der Brand anlegen

Eine frische Instanz hat auf der Brand keine Rollen; ohne sie gibt es kein
Ziel für die Admin-Zuordnung.

```bash
kx exec $POD -c web -- php artisan permissions:sync --no-interaction
psq -c "select name, default_key from roles r
          join brands b on b.id=r.brand_id where b.slug='sxlan';"
```

Erwartet: `Default roles for [SXLAN]: 6 created`, darunter
`Brand Admin / platform.brand-admin`.

### 1.2 Konten ausziehen

```bash
python3 extract-users.py > "$WORK/work/users.ndjson"
```

Meldet nach stderr: `253 Konten, 143 mit Steam, 14 ohne E-Mail, 17 Brand-Admins`.

Bricht das Skript mit „ergibt keinen gueltigen Handle" ab, fehlt ein Konto in
`handles.tsv`. Das ist Absicht: ein Handle, den die Daten nicht hergeben, wird
entschieden und aufgeschrieben, nicht stillschweigend geraten.

### 1.3 Konten anlegen

```bash
kx cp "$WORK/work/users.ndjson" $POD:/tmp/users.ndjson -c web
kx cp apply-users.php            $POD:/tmp/apply-users.php -c web
kx exec $POD -c web -- php artisan tinker /tmp/apply-users.php \
  > "$WORK/map/users.raw" 2> "$WORK/map/users.err"

# tinker hängt einen Prompt an; nur die Zuordnungszeilen behalten
grep -E '^[0-9]+\s' "$WORK/map/users.raw" > "$WORK/map/users.tsv"
cat "$WORK/map/users.err"
```

Erwartet auf einer leeren Instanz: `253 angelegt, 0 schon vorhanden,
143 mit Steam, 14 Platzhalter-Adressen, 17 Brand-Admins`.

`map/users.tsv` ist die Mapping-Tabelle `eventula_user_id → ULID → Handle →
created|existing`. **Sie wird gebraucht**, sobald Bestellungen migriert werden.

Der Lauf ist idempotent auf der E-Mail-Adresse: ein zweiter Durchlauf legt
nichts doppelt an und meldet `existing`. Bricht er mittendrin ab, einfach
wiederholen.

### 1.4 Gegenprüfung

```bash
psq -c "
select 'users imported' as check, (count(*)-1)::text from users
union all select 'with password',     count(*)::text from users where password is not null
union all select 'placeholder email', count(*)::text from users where email like '%@pending.invalid'
union all select 'unverified',        count(*)::text from users where email_verified_at is null
union all select 'steam identities',  count(*)::text from social_identities where provider='steam'
union all select 'brand memberships', count(*)::text from brand_memberships
union all select 'brand admins',      count(*)::text from model_has_roles mr
           join roles r on r.id=mr.role_id where r.default_key='platform.brand-admin'
union all select 'person projections', count(*)::text from admission_people
union all select 'state != active',    count(*)::text from users where state <> 'active'
union all select 'steam linked != registered', count(*)::text from social_identities s
           join users u on u.id=s.user_id where s.linked_at <> u.created_at;"
```

| Prüfung | Sollwert | Warum |
|---|---|---|
| users imported | 253 | Umfang; `-1` ist der Operator-Admin der Instanz |
| with password | 159 | 158 aus Eventula + Operator-Admin |
| placeholder email | 14 | Steam-Konten ohne Adresse (#293) |
| unverified | 14 | genau die Platzhalter, sonst niemand |
| steam identities | 143 | |
| brand memberships | 253 | jedes importierte Konto kennt die Brand |
| brand admins | 17 | Login seit 30.10.2025 (SX30) |
| person projections | 253 | `UserRegistered` ist bei jedem angekommen |
| state != active | 0 | in Eventula ist niemand gesperrt |
| steam linked != registered | 0 | Eventula kennt kein Verknüpfungsdatum; `linked_at` = Registrierung |

Ein importiertes Konto ohne `brand_memberships`-Zeile für die Brand, in die
es importiert wurde, bekommt keine Passwort-Reset-Mail — `AuthMailer` findet
keine Brand und überspringt den Versand nur mit einer Log-Zeile (#311). Prüfen:
`select count(*) from users u left join brand_memberships m on m.user_id = u.id where m.id is null;`
— muss `0` sein.

Dann feldweise gegen die Quelle — Name, E-Mail, Passwort-Hash und SteamID
jedes einzelnen Kontos:

```bash
psq -At -F$'\t' -c "
select u.username, u.name, u.email, coalesce(u.password,''), coalesce(s.provider_user_id,'')
  from users u left join social_identities s on s.user_id=u.id
 where u.username <> 'operator-admin' order by u.username;" > "$WORK/kx-users.tsv"

python3 verify-users.py "$WORK/work/users.ndjson" "$WORK/kx-users.tsv"
```

Erwartet: `verglichen: 253 Konten, Abweichungen: 0`. Jede Abweichung ist zu
erklären, sonst gilt C12 (Abbruch).

### 1.4a Read-Models der Konten nachziehen

`apply-users.php` feuert nur `UserRegistered`. Community-Profile („Mitglied
seit"), Competitions verknüpfte Konten und weitere Read-Models kennen die
Konten erst nach den Backfills aus `docs/operations.md` (beide idempotent):

```bash
kx exec $POD -c web -- php artisan identity:replay-profiles
kx exec $POD -c web -- php artisan identity:announce-social-identities
psq -c "select count(*), min(member_since) from community_members;"
```

Erwartet: `Replayed 254 account profile(s)`, `Announced 143 linked
identity(ies)`, `community_members` = 254 mit `min` = 2021-12-14 (Eventulas
ältestes Konto — `member_since` kommt aus `first_seen_at`).

### 1.5 Zustimmungen

Die importierten Konten sind nie durch ein Registrierungsformular gegangen
und haben den Pflichttexten der Brand deshalb nie zugestimmt (#350). Dieser
Schritt trägt die Zustimmung nach, datiert auf den Import und nicht auf einen
Login, und schreibt sie erst, wenn es die Texte auch gibt — deshalb ein
eigener Schritt statt eines Teils von 1.3.

Voraussetzung: die Pflichttexte der Brand (oder des Betreibers) sind
veröffentlicht und in Kraft. Sonst meldet der Befehl „nothing to grant", und
die Konten werden wie bisher beim ersten Login gefragt.

`granted_at` ist der Import-Zeitpunkt aus 1.3 — der Moment, in dem
`apply-users.php` die `brand_memberships`-Zeilen geschrieben hat —, in UTC.
Deren `created_at` ist der echte Schreibzeitpunkt; das Skript datiert nur
`first_seen_at` zurück. **Nicht** `users.created_at` nehmen: das ist Eventulas
Registrierungsdatum jedes Kontos, und das jüngste davon kann Monate vor der
Migration liegen. Die `created_at`-Spalten halten UTC, weil `APP_TIMEZONE`
UTC ist:

```bash
psq -At -c "select to_char(max(m.created_at), 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') from brand_memberships m join brands b on b.id=m.brand_id where b.slug='sxlan';"
```

Das Maximum stimmt nur, solange seit 1.3 keine neue Mitgliedschaft
dazugekommen ist (Registrierung oder erster Login eines nicht importierten
Kontos, etwa des Operator-Admins, auf der Brand). Deshalb 1.5 möglichst
direkt nach 1.4 ausführen, bevor die Brand öffnet.

Ist die Brand schon offen, den Zeitpunkt aus dem Protokoll des 1.3-Laufs
nehmen, oder das Maximum auf die zurückdatierten Zeilen beschränken —
`apply-users.php` datiert nur bei importierten Konten `first_seen_at` zurück:

```bash
psq -At -c "select to_char(max(m.created_at), 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') from brand_memberships m join brands b on b.id=m.brand_id where b.slug='sxlan' and m.first_seen_at < m.created_at - interval '1 day';"
```

Der Befehl selbst lässt jede Mitgliedschaft aus, deren `created_at` nach
`--joined-by` liegt (ohne die Option: nach `--granted-at`): wer nach dem
Import dazukam, bekommt keine Zeile.

Wurden die Pflichttexte erst **nach** dem Import veröffentlicht, das Datum
vorher entscheiden: dann `--granted-at=<effective_at der Texte>` **und**
`--joined-by=<Import-Zeitpunkt>` übergeben. So behauptet keine Zeile die
Zustimmung zu einem Text, den es noch nicht gab, und wer zwischen Import und
Veröffentlichung dazukam, gilt trotzdem nicht als importiert. Der Befehl
warnt pro Version, deren `effective_at` nach `--granted-at` liegt.

Erst trocken, dann echt:

```bash
kx exec $POD -c web -- php artisan compliance:grant-imported-consents --brand=sxlan --granted-at=<Wert> --dry-run
kx exec $POD -c web -- php artisan compliance:grant-imported-consents --brand=sxlan --granted-at=<Wert>
```

Erwartet (Gegenprobe): `member(s)` = `brand memberships` aus 1.4, und auf einer leeren
Instanz `granted` = Mitglieder × Pflichtversionen. Ein zweiter Lauf meldet
`Granted 0`. Eine Warnung „took effect after --granted-at" heißt, dass ein
Text erst nach dem Import in Kraft trat — die Zeile wird trotzdem
geschrieben; ob das so datiert sein soll, entscheidet der Betreiber.

Gegenprüfung — `eventula-import` muss die ausgegebene Zahl sein:

```bash
psq -c "select capture_context, count(*) from consents group by 1;"
```

### Was Schritt 1 bewusst nicht tut

- **Kein Guthaben.** `credit_total` und die 213 `credit_log`-Zeilen bleiben in
  Eventula.
- **Keine Mail.** Kein Listener auf `UserRegistered` verschickt etwas; sie
  schreiben nur Projektionen (Personen, Empfänger, Autor:innen, Profile).
  Die Begrüßungsmail an alle importierten Konten ist ein eigener, gewollter
  Schritt (Schritt 4, #158, C18) und der Point of no return.
- **Keine Sitzungen, keine Tokens, keine Passwort-Resets.** Wer ein Passwort
  hatte, hat es weiter; der Rest kommt über Steam oder „Passwort vergessen".
- **Keine Zustimmung ohne veröffentlichten Text, und keine erneute Zustimmung
  über einen Widerruf.** 1.5 schreibt nur, was die Brand heute verlangt, und
  wer einer Version schon zugestimmt oder sie widerrufen hat, bleibt unberührt.

## Schritt 2 — Events, Registrierungsarten und Ort

### 2.1 §19-Schalter des Betreibers prüfen

Eventulas Preise sind Endpreise. Konventix deklariert `unitAmountNet` und
lässt Commerce die Steuer rechnen (ADR-0017). Der Musterverein e. V. ist
Kleinunternehmer nach §19 UStG (Entscheidung 22.09.2026), also trägt die
Rechnung keine Umsatzsteuerzeile und der Eventula-Preis geht unverändert
durch — 45,00 deklariert, 45,00 bezahlt.

Steht der Schalter falsch, würde aus 45,00 ein Endpreis von 53,55. Vor dem
Import prüfen:

```bash
kx exec $POD -c web -- php artisan tinker --execute='
  $o = \Konventix\Platform\Models\Operator::query()->firstOrFail();
  echo $o->name." small_business_scheme=".var_export($o->small_business_scheme,true)."\n";'
```

Erwartet `true`. Gesetzt wird er in der Konsole unter den
Betreiber-Einstellungen; §19 ist eine Wahl des Betreibers gegenüber dem
Finanzamt, keine Eigenschaft der Brand (ADR-0030).

### 2.2 Events ausziehen

```bash
python3 extract-events.py > "$WORK/work/events.ndjson"
```

Erwartet: `6 Events, 64 Ticketarten, 1 davon zur Unterscheidung umbenannt, 4 ausgelassen, 7 Crew/Freiticket angelegt, 1 Ort(e)`.

Zwei Sonderfälle, beide Entscheidungen vom 30.09.2026 und im Skript als
Eventula-Ids festgehalten:

- **„10er Reihe" kommt nicht mit** (`SKIP_TYPES`: 55, 56 in SX30, 62, 67 in
  SX31). Sie gab sechs Personen Einlass und zehn Plätze, vier davon für
  Ausrüstung — das bildet Konventix noch nicht ab, und verkauft wurde keine
  (0 Tickets). Hätte eine doch ein Ticket, bricht der Auszug ab.
- **„+1 Tisch" kommt ohne Einlass** (`EXTRA_SEAT_TYPES`: 5, 15, 24, 37, 51,
  68). Es ist ein Zusatzplatz („additional seat") aus derselben Kategorie wie
  die Personenplätze — die Person mit eigenem Ticket belegt zwei Tische, der
  Stuhl am zweiten bleibt leer; mit dem üblichen Admission-Grant entstünde je Kauf ein
  zweiter Teilnehmer (65 Käufe über alle Events). Die Art bekommt eine leere
  Grant-Liste; den Platz-Grant setzt 2.5.
- **„Crew" und „Freiticket" entstehen neu** (`SYNTHETIC_TYPES`). Eventula führt
  Crew- und Freitickets ohne Ticketart und ohne Kauf (`staff`/`free` am
  Ticket, 35 Stück, 32 nicht widerrufen). Je Event mit solchen Tickets legt der
  Auszug eine Art zu 0 Euro mit Einlass an: Crew in SX26 (14) und SX30 (9),
  Freiticket in SX26 (2), SX27 (3), SX28 (1), SX29 (1), SX30 (2). Ihre
  Zuordnung in `map/events.tsv` heißt `staff:<Event-Id>` bzw.
  `free:<Event-Id>`; der Verkaufsschritt legt für diese Tickets eine Anmeldung,
  aber keine Bestellung an.

Migriert werden die Events 2, 3, 4, 6, 7 (SX26–SX30) und 9 (SX31). **Nicht**
dabei: 1 (`INTERNAL TESTING - NO BUY!!!`), 5 (`Attendee-Mülltonne`) und
8 (`SX29 Testlan`) — Werkzeuge des Altsystems, keine Veranstaltungen.

Zu der einen Umbenennung: SX27 hat zwei Ticketarten namens „Standard", zu 35
und zu 20 Euro, beide verkauft (14 und 6 Tickets). Der Import erkennt eine
vorhandene Ticketart an `event + name`; ohne Unterscheidung fände die zweite
die erste, es entstünde eine Ticketart zu wenig, und im Verkaufsschritt hingen
sechs Tickets am falschen Preis. Der erste Träger des Namens behält ihn, jeder
weitere bekommt seinen Preis angehängt: `Standard (20.00 EUR)`.

Zum Ort: Eventula hat genau einen (`event_venues` 1, „Mensa Hochschule
Stralsund"), alle Events hängen daran, Bilder gibt es keine. Der Auszug hängt
ihn jedem Event an. Eventulas Slug `venuenamehere-9` ist ein Rest der Vorlage;
der Konventix-Slug `mensa-hochschule-stralsund` steht in `VENUE_SLUGS` und ist
eine Entscheidung. `address_street` wird Adresszeile 1, `address_1`/`address_2`
Zeile 2, das Land `Germany` wird `DE`. Ein Ort ohne Slug oder ein Land ohne
ISO-Code bricht den Auszug ab.

### 2.3 Events anlegen

```bash
kx cp "$WORK/work/events.ndjson" $POD:/tmp/events.ndjson -c web
kx cp apply-events.php            $POD:/tmp/apply-events.php -c web
kx exec $POD -c web -- php artisan tinker /tmp/apply-events.php \
  > "$WORK/map/events.raw" 2> "$WORK/map/events.err"

grep -E '^(venue|event|type)\s' "$WORK/map/events.raw" > "$WORK/map/events.tsv"
cat "$WORK/map/events.err"
```

Erwartet auf einer leeren Instanz:
`6 Events angelegt (0 vorhanden), 64 Ticketarten angelegt (0 vorhanden),
1 Orte angelegt (0 vorhanden), 6 Ortszuweisungen`. Ein zweiter Lauf meldet
`0 Orte angelegt (1 vorhanden), 0 Ortszuweisungen`.

Den Ort legt `CreateVenue` an und weist ihn per `AssignVenue` als primären Ort
zu — dieselben Actions wie die Konsole, also mit `VenueCreated` und
`VenueAssigned`. Koordinaten, Zugang, Anfahrt, Parken und Bilder kennt Eventula
nicht; sie werden nach dem Import in der Konsole ergänzt.

`map/events.tsv` hält beide Zuordnungen — `event` und `type`, je mit
Eventula-Id und ULID. **Die Typ-Zeilen sind die Eingabe des
Verkaufsschritts.**

Jede Ticketart kommt mit `settlement = external` herein. Das ist der Kern des
ganzen Vorgangs: `external` heißt „anderswo abgerechnet", und damit entsteht
über die Ereigniskette keine Commerce-Bestellung und keine GoBD-Rechnungsnummer
für Umsätze aus 2022–2026 (#295, ADR-0031).

Auch SX31 kommt `unlisted` und mit `settlement = external` herein. Nichts wird
sichtbar oder verkäuflich, bevor 2.5 gelaufen ist.

### 2.4 Gegenprüfung

```bash
psq -At -F$'\t' -c "
select e.slug, e.state, e.starts_at, e.ends_at, coalesce(v.slug,'')
  from events e
  left join event_venues ev on ev.event_id=e.id and ev.is_primary
  left join venues v on v.id=ev.venue_id
 order by e.slug;" > "$WORK/kx-events.tsv"
psq -At -F$'\t' -c "
select e.slug, rt.name, rt.price_declaration->>'unitAmountNet', rt.settlement,
       (select count(*) from json_array_elements(rt.grants::json) g where g->>'kind'='admission')
  from registration_types rt join events e on e.id=rt.event_id
 order by e.slug, rt.name;" > "$WORK/kx-types.tsv"

python3 verify-events.py "$WORK/work/events.ndjson" "$WORK/kx-events.tsv" "$WORK/kx-types.tsv"
```

Erwartet: `verglichen: 6 Events, 64 Ticketarten, Abweichungen: 0` — der
Vergleich prüft auch, dass jedes Event `mensa-hochschule-stralsund` als
primären Ort hat und nur „+1 Tisch" ohne Admission-Grant ist. Der Ort selbst:

```bash
psq -c "select slug, name, address_line1, address_line2, postal_code, city, country_code,
               (select count(*) from event_venues ev where ev.venue_id=v.id and ev.is_primary) events
          from venues v;"
```

Erwartet: eine Zeile, `Zur Schwedenschanze 15` / `Hochschule Stralsund` /
`18435 Stralsund` / `DE`, `events` = 6.

| Event | Zustand | Ticketarten |
|---|---|---|
| sxlan-26 (11/2022) | concluded | 9 |
| sx27 (04/2023) | concluded | 6 |
| sx28 (11/2023) | concluded | 9 |
| sx29 (11/2024) | concluded | 15 |
| sx30 (10/2025) | concluded | 16 |
| sx31 (11/2026) | published | 9 |

`concluded` und nicht `archived`: die Teilnehmer sollen ihre Historie weiter
sehen.

### 2.4a Read-Models der Events nachziehen

`apply-events.php` legt die Events per `Event::create` an, ohne die
Ereigniskette. Die Read-Models anderer Module bleiben dann leer — sichtbar
zuerst in der Konsole: die Registrierungsarten zeigen unter „Angeboten bei"
die ULID statt des Eventnamens (`registration_event_summaries` leer). Der
Backfill aus `docs/operations.md` baut sie aus dem aktuellen Stand, samt Ort
und Lebenszyklus:

```bash
kx exec $POD -c web -- php artisan event:replay-details --with-state
psq -c "select name, slug from registration_event_summaries order by name;"
```

Erwartet: `Re-emitted the lifecycle state of 6 event(s)` und sechs Zeilen
SX26–SX31.

### 2.5 SX31 von Hand richtigstellen

Der Import bringt SX31 auf denselben Weg wie die Historie — bewusst
zurückhaltend. Was das laufende Event wirklich braucht, entscheidet ein
Mensch in der Konsole. Bis diese Liste abgearbeitet ist, ist SX31 nicht
verkaufsbereit:

- [ ] **Sichtbarkeit** des Events von `unlisted` auf `public`.
- [ ] **Settlement** der verkäuflichen Ticketarten von `external` auf
      `instant` — erst damit entsteht bei einem Kauf eine Konventix-Bestellung
      mit Rechnung. **Erst nach Schritt 3**, zusammen mit den beiden
      Sichtbarkeiten: vorher zählten Kontingente ohne die 24 Eventula-Tickets.
      Die vier „SX30 Special"-Varianten sind Vorverkauf und ausverkauft; sie
      müssen als Ziel existieren, aber nicht verkäuflich sein.
- [ ] **Sichtbarkeit** der verkäuflichen Ticketarten von `link` auf `public`.
- [ ] **Kontingente** setzen (Eventula: 160 Gesamtkapazität, `quantity` je
      Ticketart). Der Import legt keine an — ein Kontingent ist die Obergrenze
      und gehört gesetzt, nicht abgeleitet (#282).
- [ ] **Seating-Grant** auf den Ticketarten, die einen Platz geben sollen, und
      der Sitzplan — auch auf „+1 Tisch": 1 Platz aus **derselben
      Kategorie** wie die Personenplätze, kein Einlass. Es ist ein
      „additional seat" (Zusatzplatz): derselbe Stuhl-und-Tisch-Platz, nur
      nutzt die Person zwei Tische, der Stuhl am zweiten bleibt leer. Die
      Person setzt ihn selbst, sinnvollerweise neben ihren eigenen. In Eventula hat SX31 einen Plan „Mensa" **ohne eine
      einzige Sitzzeile** — zu migrieren ist hier nichts, der Plan wird neu
      gebaut. Wichtig: der Grant muss stehen, **bevor** Anmeldungen bestätigt
      werden. Eine bereits bestätigte Anmeldung auf einer Ticketart, die den
      Grant erst danach bekommt, erhält keinen Platzanspruch, und es gibt
      keinen Nachzieh-Befehl (`docs/operations.md`, „Cutover hand-over").
- [ ] **Verkaufsfenster** (`sales_start`/`sales_end`) gegen Eventula prüfen.
- [ ] **Preise** gegen Eventula prüfen: 35 / 42 / 15 / 22 (SX30 Special)
      und 45 / 52 / 20 / 27 / 15.

### Was Schritt 2 bewusst nicht tut

- **Keine „10er Reihe".** Siehe 2.2; kommt eine solche Reihe wieder, braucht
  sie eine eigene Sitzplan-Kategorie mit Selbstplatzierung.
- **Keine Ortsdetails.** Der Ort kommt mit Name und Adresse; Koordinaten,
  Zugang, Anfahrt, Parken und Bilder gibt es in Eventula nicht.
- **Keine Kontingente.** Siehe 2.5.
- **Kein Seating.** Die 394 belegten Plätze aus SX26–SX30 bleiben in Eventula;
  SX31 hat keine.
- **Keine Turniere, Zeitpläne, Galerien, News.** Timetables sind ein eigenes
  Vorhaben (#106).

## Schritt 3 — Verkäufe

Erprobt am 30.09.2026 gegen Staging (Chart 0.12.1). Voraussetzung: Schritt 2
samt 2.5 **vor** diesem Schritt — die Platz-Grants und Kontingente der SX31-Arten
müssen stehen, denn eine bestätigte Anmeldung bekommt nachträglich keinen
Platzanspruch, und ein Kontingent zählt nur, was nach seiner Verknüpfung
gebucht wird.

### 3.1 Was mitkommt — Entscheidungen vom 30.09.2026

Von 547 Tickets der sechs Events kommen **486**:

- **Nicht:** 60 widerrufene Tickets (58 davon hatten ein gültiges
  Ersatzticket im selben Event), 1 unbezahlte Abendkasse (`onsite` +
  `Pending`), Shop-Bestellungen, Einlass-Historie (`signed_in`).
- **Mit Bestellung:** 449 bezahlte Käufe (393 PayPal, 42 Stripe, 14 Bar) mit
  454 Tickets, 13.167,30 €. Ein Kauf mit mehreren Tickets wird eine Bestellung
  mit einer Zeile und einer Anmeldung je Ticket.
- **Ohne Bestellung:** 32 Crew- und Freitickets (Arten aus 2.2) und die
  `system`-Käufe der SX30-Crew — Anmeldung mit Einlass, keine Zahlung.
- **Person:** die Anmeldung gehört `tickets.user_id` (wem das Ticket
  zugewiesen ist), die Bestellung `purchases.user_id` (wer bezahlt hat). In
  Eventula ist `owner_id` der Käufer, nicht der Teilnehmer; bei zwei
  SX30-Tickets (503, 535) fallen die beiden auseinander.
- **Preis:** Eventula speichert keinen Kaufbetrag; bezahlt ist der Preis der
  Art. **Zeitstempel sind UTC** (die ersten Check-ins liegen in UTC 1–2 h vor
  Einlass) und gehen unverändert hinüber, wie `users.created_at` in Schritt 1.

Jede Bestellung: `legacy_source = 'eventula'`, `legacy_reference =
'purchase:<Eventula-Purchase-Id>'`, `status = paid`, `paid_at` = Kaufzeitpunkt,
Steuer über den `TaxCalculator` mit dem §19-Schalter des Betreibers
(`small_business`, 0,00 Steuer). Der Marker ist die Sperre: keine
Rechnungsnummer, keine Erstattung, keine manuelle Zahlung — die Konsole
antwortet darauf mit 422 und zeigt die Herkunft an. Genau eine `payments`-Zeile:
`succeeded`, `provider` `paypal|stripe|cash`, `provider_transaction_id` =
Eventula-Transaktions-Id (Bar: leer), `external_id` NULL (hält
`ReconcilePayments` fern), `settlement_account_id` NULL, `received_at` =
Kaufzeitpunkt. Die Zeilen verweisen per `settles_kind = registration` auf die
Anmeldungen.

Die Anmeldung schreibt `apply-sales.php` direkt (die Wächter von
`SubmitRegistration` lehnen die Historie ab: Arten `link`, Verkaufsfenster
vorbei, Pflichttexte), feuert `RegistrationSubmitted` von Hand und bestätigt
über `ConfirmRegistration` — so entstehen Einlässe, Platzansprüche und die
Projektionen, und für `external` keine Abrechnung. Alles wird per
`Carbon::setTestNow` auf den Kaufzeitpunkt datiert. Kein `OrderPaid`, also
keine Rechnung.

**Keine Mail:** die beiden Mail-Listener (`MailOnRegistrationSubmitted`,
`MailOnRegistrationConfirmed`) meldet das Skript in seinem eigenen Prozess ab;
es bricht mit Exit 1 ab, wenn `messaging_messages` danach gewachsen ist. Vor
einem Lauf gegen Produktion trotzdem zusätzlich die Vorbedingung oben (Queue
`messaging` angehalten oder Mail-Driver `log`).

### 3.2 Verkäufe ausziehen

```bash
MAP_DIR="$WORK/map" python3 extract-sales.py > "$WORK/work/sales.ndjson"
```

Erwartet: `449 Bestellungen mit 454 Tickets, 32 Tickets ohne Bestellung;
ausgelassen: 1 Abendkasse unbezahlt, 60 widerrufen` und
`je Event: 2=104, 3=53, 4=110, 6=114, 7=81, 9=24`.

Der Auszug liest die ULIDs aus `map/users.tsv` und `map/events.tsv` und bricht
ab, wenn ein Konto, eine Art oder eine Zahlungsart fehlt.

### 3.3 Verkäufe anlegen

Erst trocken — derselbe Lauf zweimal in einer Transaktion, die zurückgerollt
wird (der zweite Durchgang prüft die Idempotenz). Ein Wrapper genügt:

```php
<?php // /tmp/dry-sales.php
Illuminate\Support\Facades\DB::beginTransaction();
try { require '/tmp/apply-sales.php'; require '/tmp/apply-sales.php'; }
finally { Illuminate\Support\Facades\DB::rollBack(); }
```

```bash
kx cp "$WORK/work/sales.ndjson" $POD:/tmp/sales.ndjson -c web
kx cp apply-sales.php            $POD:/tmp/apply-sales.php -c web
kx exec $POD -c web -- php artisan tinker /tmp/dry-sales.php   # trocken
kx exec $POD -c web -- php artisan tinker /tmp/apply-sales.php \
  > "$WORK/map/sales.raw" 2> "$WORK/map/sales.err"
grep -P '^ticket\t' "$WORK/map/sales.raw" > "$WORK/map/sales.tsv"
cat "$WORK/map/sales.err"
```

Erwartet: `449 Bestellungen angelegt (0 vorhanden), 486 Anmeldungen angelegt
(0 vorhanden), 24 Kontingent-Einheiten, Nachrichten 0 -> 0`. Ein zweiter Lauf
meldet `0 … angelegt (449 vorhanden)`, `(486 vorhanden)`.

### 3.4 Gegenprüfung

```bash
psq -At -F$'\t' -c "select id, registration_type_id, registrant_user_id, status, payment_status
  from registrations;" > "$WORK/kx-registrations.tsv"
psq -At -F$'\t' -c "select o.legacy_reference, o.id, o.payer_user_id, o.status, o.total_gross,
       coalesce(max(p.provider),''), count(p.id)
  from orders o left join payments p on p.order_id=o.id
 where o.legacy_source='eventula' group by o.id;" > "$WORK/kx-orders.tsv"

python3 verify-sales.py "$WORK/work/sales.ndjson" "$WORK/map/sales.tsv" \
  "$WORK/kx-registrations.tsv" "$WORK/kx-orders.tsv"
psq -c "select name, capacity, consumed from quotas;" \
    -c "select state, count(*) from resource_claims group by 1;" \
    -c "select count(*) from invoices;"
```

Erwartet: `verglichen: 486 Tickets, 449 Bestellungen, Abweichungen: 0`,
„Sitzplätze" 160/**24**, 24 `unplaced` Platzansprüche (SX31), 0 Rechnungen.
Einlässe: 426 (486 minus 60 „+1 Tisch" ohne Einlass).

### 3.5 Read-Models nachziehen

```bash
kx exec $POD -c web -- php artisan registration:announce-ownership   # 486
kx exec $POD -c web -- php artisan registration:announce-standing    # 486
kx exec $POD -c web -- php artisan admission:announce-ownership      # 426
kx exec $POD -c web -- php artisan event:replay-details --with-state # 6
kx exec $POD -c web -- php artisan commerce:backfill-order-events    # 449
```

`commerce:backfill-order-events` (seit 0.23.3, nach `announce-standing`)
hängt die Bestellungen an ihr Event; ohne ihn fehlen tinker-importierte
Bestellungen in den Event-Ansichten (Bestellungen, Kasse, Gutschriften). Beim
Lauf über die API steht das Event schon am Import (Abnahmelauf 14.10.2026:
„0 order(s) linked", 454 von 454 mit Event); dort ist er nur die Gegenprobe.

Danach SX31 freigeben (2.5, die Punkte „nach Schritt 3") und den Sitzplan
veröffentlichen — erst dann können die 24 SX31-Teilnehmer ihre Plätze wählen.

`map/*.tsv` bis zur Abnahme aufbewahren: `sales.tsv` ist die Zuordnung
Eventula-Ticket → Anmeldung → Bestellung.

## Schritt 4 — Willkommens-Mail an alle Konten (#158, #354)

Die Begrüßungsmail geht als **eine Ankündigung** der Brand hinaus: der ganze
Text per Mail, an jedes aktive Mitglied der Brand genau einmal, in den Wellen,
die das Kontingent des Mail-Providers erlaubt. Das ist der Point of no return
(C18) — was hinausging, lässt sich nicht zurückholen. Deshalb in dieser
Reihenfolge: Empfänger prüfen, Vorlage prüfen, Budget kennen, Test an die
Allowlist, erst dann veröffentlichen (#158).

Vorher die Vorbedingung vom Anfang dieses Runbooks **umkehren**: Mail-Driver
wieder auf den echten Transport, Queue nicht mehr pausiert (C2). Ohne das
landet die Welle im Log oder bleibt in der Queue liegen.

### 4.1 Empfänger-Read-Model prüfen

Messaging kann nur Konten erreichen, die in seinem Empfänger-Read-Model
stehen. Ein Mitglied ohne Zeile dort wird von der Welle übersprungen — mit
einer Warnung im Log, aber ohne Mail:

```bash
psq -c "
select count(*) from brand_memberships m
  join brands b on b.id = m.brand_id
  left join messaging_recipients r on r.id = m.user_id
 where b.slug = 'sxlan' and r.id is null;"
```

Erwartet `0`. Sonst das Read-Model aus Identity neu füllen und erneut prüfen:

```bash
kx exec $POD -c web -- php artisan identity:replay-profiles
```

### 4.2 Vorlage prüfen

Konsole → Message templates (Nachrichtenvorlagen) → `messaging.announcement`.
Die Standardvorlage druckt den Volltext über eine Schleife über
`$paragraphs`. Hat die Brand eine eigene Anpassung aus der Zeit davor, fehlt
diese Schleife, und die Mail trägt nur Titel und Link. Dann je Sprache „Reset
to default" (Auf Standard zurücksetzen) oder die Schleife aus der
Standardvorlage in die Anpassung übernehmen.

### 4.3 Budget kennen

Konsole → Mail settings (Mail-Einstellungen): die Übersicht zeigt je Brand
das wirksame Budget (Standard 100 pro Stunde, 500 pro Tag; ohne eigenen
SMTP-Transport teilen sich alle Brands eines).

Eine Ankündigungswelle ist ein *Bulk*-Versand und nutzt nur einen Anteil
jedes Fensters — `MAIL_QUOTA_BULK_SHARE`, Standard `0.7`; der Rest bleibt für
Bestellbestätigungen, Passwort-Resets und Ähnliches. Der Anteil ist eine
Umgebungsvariable der Anwendung (im Chart über `extraEnv`), keine
Einstellung der Brand.

Rechnung für `sxlan`: 253 Konten, davon 14 Platzhalter-Adressen, die nie eine
Mail bekommen (4.7) — bleiben 239 Mails.

| Anteil | pro Stunde | pro Tag | Wellen | letzte Welle (veröffentlicht 19:00 UTC) |
|---|---|---|---|---|
| `0.7` (Standard) | 70 | 350 | 70 / 70 / 70 / 29 | 22:00 — etwa 3 h |
| `1.0` | 100 | 500 | 100 / 100 / 39 | 21:00 — etwa 2 h |

Die Welle beginnt mit dem nächsten minütlichen Lauf der Freigabe
(`messaging:flush-held`, höchstens eine Minute nach dem Veröffentlichen),
jede weitere zur nächsten vollen UTC-Stunde. Die Dauer reicht bis zum
*Beginn* der Stunde, in der die letzte Welle hinausgeht; „normal" kommt nur
das 30-Minuten-Sammelfenster davor dazu (4.4), kein ganzes Stundenfenster.
Die Grenzen zählen alles, was über das Budget ging, nicht nur die Welle:
Wurde in der laufenden Stunde schon gemailt oder mitten in der Stunde
veröffentlicht, ist die erste Welle kleiner. Die Karte „E-Mail" nennt die
genaue Zeit (4.7). Das Tagesbudget reicht, solange an dem Tag
vorher nicht schon mehr als 111 Mails (bei `0.7`) über das Budget liefen —
der Tag des gemeinsamen Budgets endet um Mitternacht UTC; sonst läuft der
Rest am nächsten Tag weiter. `1.0` ist schneller, lässt aber während der
Welle keinen Platz für Transaktionsmails; die warten dann aufs nächste
Fenster.

### 4.4 Ankündigung anlegen

Konsole → Inhalte (Content) → Neuer Eintrag:

- Typ **Ankündigung**.
- Sichtbarkeit ist für die Mail egal: „Alle" und „Eingeloggte Nutzer:innen"
  erreichen beide alle aktiven Mitglieder der Brand. Sie steuert nur, wer
  die Seite ohne Login sieht.
- Dringlichkeit „normal" oder „dringend" — **beide laufen in Wellen**: jede
  Mail der Welle wird zurückgehalten, und die minütliche Freigabe
  (`messaging:flush-held`) lässt sie im Rahmen des Bulk-Anteils hinaus.
  „Dringend" überspringt nur das 30-Minuten-Sammelfenster und zeigt das
  Banner auf der Seite; „normal" wartet erst dieses Fenster ab, in den
  Ruhezeiten (22 bis 8 Uhr) bis 8 Uhr.
- Schalter „Den ganzen Text per Mail senden" an, speichern.

### 4.5 Testversand an die Allowlist

Auf derselben Seite, Karte „E-Mail" (englisch „Mail"): unter
„Testempfänger:innen" bis zu 10 Adressen, eine pro Zeile, dann „Test
senden". Der Test
nutzt den **gespeicherten** Text — der Knopf ist gesperrt, solange Änderungen
ungespeichert sind. Er veröffentlicht nichts, braucht das Recht
`content.manage-entries`, wartet weder auf Kontingent noch Sammelfenster
(zählt aber mit) und ist je Operator auf 10 Versuche pro Minute und
30 Adressen pro Stunde begrenzt.

Im Postfach lesen: Absender, Betreff, Text vollständig, Link auf die
Ankündigung, Sprache der Brand. Die Testzeilen stehen im Message-Log unter
`entry:<id>:test` und zählen nicht zur Welle.

### 4.6 Veröffentlichen

„Veröffentlichen" (Recht `content.publish-entries`). Bei „normal" keine
zweite Ankündigung innerhalb von 30 Minuten davor oder danach
veröffentlichen — sonst fasst das Sammelfenster beide zu einer Sammelmail
mit Titeln und Links zusammen, ohne Volltext. Ein erneutes Veröffentlichen
(zurücknehmen, wieder veröffentlichen) verschickt nichts noch einmal: jede
Zeile der Welle trägt `entry:<id>`, und wer darunter schon eine Mail-Zeile
hat, wird übersprungen.

Die Welle ist ein Job auf der `messaging`-Queue und kommt ohne Eingriff
durch:

- Bricht sie mit einer Exception ab, versucht sie es selbst nach 30 s,
  dann nach 120 s und danach alle 120 s erneut, bis die 30 Minuten um sind.
- Läuft sie über das Timeout des Messaging-Supervisors (75 s), holt die Queue
  sie nach etwa 90 s (`REDIS_QUEUE_RETRY_AFTER`) wieder ab; die Sperre der
  Welle läuft nach 90 s ab und steht dann nicht mehr im Weg.
- In beiden Fällen setzt sie dort fort, wo sie stand — wer schon eine Mail
  hat, bekommt keine zweite. Eine Welle, die pro Versuch mehr als 75 s
  braucht, erreicht so über mehrere Versuche innerhalb von 30 Minuten alle.
- Erst nach diesen 30 Minuten landet eine hängende Welle bei den Failed Jobs
  in Horizon; ein Retry dort ist aus demselben Grund gefahrlos.
- Ein zweites Veröffentlichen desselben Eintrags, während die Welle läuft,
  wartet hinter ihr und verschickt nichts Neues; wartet es länger als
  30 Minuten, schlägt es fehl, ohne jemandem zu mailen.

### 4.7 Beobachten

- **Karte „E-Mail"** auf der Ankündigung: Gesendet, Eingereiht,
  Zurückgehalten, Fehlgeschlagen, Gesperrt, Übersprungen, dazu
  „Voraussichtlich fertig um …" (rechnet mit dem Bulk-Anteil).
  **Zurückgehalten** ist der Wellen-Hold: die Mail geht noch raus.
  **Nicht zugestellt (Allowlist)** erscheint nur, wenn die Allowlist
  (Dev/Staging) die Mail abfängt: sie geht nie raus. Die Kachel fehlt, solange
  sie 0 zeigt; in Produktion bleibt sie leer. Dieselben beiden Stati stehen
  im Nachrichtenprotokoll-Filter.
- **„Im Nachrichtenprotokoll öffnen"** führt ins Message-Log, gefiltert auf
  `correlation=entry:<id>` (braucht `messaging.view-message-log`).
- **Übersprungen** sind die Platzhalter-Adressen (`@pending.invalid`, #293):
  erwartet **14**. Gesperrt sind Mitglieder, die Ankündigungen per Mail
  abbestellt haben oder auf der Sperrliste stehen.
- Dieselben Zahlen per SQL (die Id steht in der URL des Editors):

  ```bash
  psq -c "
  select status, status_reason, count(*) from messaging_messages
   where correlation_key = 'entry:<id>' and channel = 'mail'
   group by 1, 2 order by 1;"
  ```

  Fertig ist die Welle, wenn nichts mehr `queued` oder `held` ist; die
  Summe aller Zeilen ist dann die Zahl der aktiven Mitglieder (direkt nach
  der Migration 253, siehe 1.4).
- **Provider-Dashboard** für Zustellung und Bounces. Jeden harten Bounce in
  die Sperrliste der Brand eintragen (#158), damit spätere Mails ihn nicht
  wieder versuchen:

  ```bash
  kx exec $POD -c web -- php artisan tinker --execute='
    $b = \Konventix\Platform\Models\Brand::query()->where("slug", "sxlan")->firstOrFail();
    app(\Konventix\Messaging\Actions\AddSuppression::class)->handle(
      $b->id, \Konventix\Messaging\Enums\Channel::Mail, "<adresse>", null, "hard_bounce");'
  ```

## Lauf über die API

Ab 0.15.0 läuft die ganze Migration über die Token-API (`/v1`), mit einem
Wrapper statt tinker: `contrib/eventula-migration/run-migration.sh`. Die
tinker-Schritte oben bleiben als Rückfall, bis die Produktion abgenommen ist;
ihre feldweisen Vergleiche (`verify-*.py` gegen die Zieldatenbank) hat der
Wrapper nicht, er prüft die Zahlen, die die API selbst nennt.

Der Wrapper baut auf diesen Dateien auf, alle in `contrib/eventula-migration/`:
`api.py` (HTTP-Client), `to_api.py` (Auszug → Nutzlast, rein, mit Tests in
`tests/`), `maps.py` (Zuordnungen aus der API), `export-setup.py` /
`apply-setup.py` (Event-Setup, Spec §5.6). Die Auszüge `extract-*.py` sind
unverändert.

### Vorbereitung

- **API-Host.** Der Betreiber braucht `api_host` (z. B. `api.staging.sxlan.de`).
  Die Konsole setzt ihn nicht: nur `konventix:install --api-host`, also der
  Chart-Wert `install.apiHost` bei einer frischen Installation. Ohne ihn
  antwortet `/v1` mit 404.
- **Token.** In der Konsole unter dem Betreiber ausstellen, mit
  `platform.import-data` und den Rechten für Rollen, Orte, Events, Ticketarten,
  Kontingente, Richtlinien. Er gilt standardmäßig 30 Tage. Nur als
  Umgebungsvariable setzen, nie auf der Kommandozeile und nie in ein Ticket:
  der Wrapper druckt ihn nirgends, und `api.py` nimmt Klartext-HTTP nur nach
  loopback.
- **Der Betreiber hat `smallBusinessScheme = true`** (Schritt 2.1; der Wrapper
  prüft es und hält sonst an).
- **Mail kann nichts nach draußen schicken**, wie in den Vorbedingungen
  oben. Importe stellen selbst keine Mail in die Queue; das ist eine
  zweite Sicherung, nicht die erste.
- `python3`, `docker`, `openssl`; `pandoc` für die Rechtstexte; `glab`, wenn
  der Wrapper #380 selbst nachsehen soll.

```bash
export KONVENTIX_API_URL=https://api.<operator-host>      # mit oder ohne /v1
export KONVENTIX_API_TOKEN=kvx_...                        # Ziel
export KONVENTIX_SOURCE_API_URL=https://api.<staging>     # nur Schritt 6
export KONVENTIX_SOURCE_API_TOKEN=kvx_...
export WORK=$(mktemp -d)                                  # Auszüge, Nutzlasten, Zustand; am Ende löschen
```

### Aufruf

```bash
cd konventix-poc/contrib/eventula-migration
./run-migration.sh --dry-run --work "$WORK" <dump>.sql      # erst trocken
./run-migration.sh --work "$WORK" --texts-reviewed \
    --setup-plan sx31=<Plan-ULID> <dump>.sql               # dann echt
```

Optionen: `--from N` / `--to M` (Schritte 1 bis 11; Schritt 12 nur mit `--step help`), `--work DIR` (für jede
Wiederholung dasselbe), `--texts-dir`, `--texts-reviewed`, `--convert-texts`,
`--texts-version`, `--texts-effective-at`, `--policy-scope brand|operator`,
`--consent-gate-fixed`, `--setup-file`, `--setup-events`, `--setup-plan`,
`--skip-setup`, `--keep-mysql`, `--expect`, `--extract-help`,
`--convert-help`, `--help-dir`, `--help-reviewed`, `--step help`. `--help` nennt sie alle.

**Sollwerte je Dump.** Die eingebauten Sollwerte gelten für
`2026-09-22-001.sql`. Ein neuerer Dump bringt seine Werte als Datei mit
(`--expect contrib/eventula-migration/expect/<dump>.env`, Zeilen
`EXPECT_NAME=Wert`). Abgeleitet werden sie aus den Auszügen des neuen Dumps
und gegengeprüft, indem dieselbe Ableitung auf dem alten Dump die
eingebauten Werte ergibt; ein Mensch nimmt die Datei ab, bevor sie läuft.

**Nach jeder Prüfzeile hält der Wrapper an**, wenn der Wert nicht stimmt. Dazu
kommen die harten Stopps des Clients: jede Antwort außerhalb 2xx, jeder
Eintrag mit Status `failed` (der nächste Batch wird dann nicht mehr gesendet),
eine Batch-Antwort mit anderer Länge als die Anfrage und ein Trockenlauf, den
der Server nicht mit `Konventix-Dry-Run: true` bestätigt. Ein Stopp ist keine
Katastrophe: alles ist idempotent auf den Referenzen (`user:<id>`,
`event:<id>`, `type:<id>`, `ticket:<id>`, `purchase:<id>`), also einfach die
Ursache beheben und mit `--from <Schritt>` auf demselben `--work` weitermachen.

### Die Schritte

| # | Was | Prüfzeile, bei Abweichung Stopp |
|---|---|---|
| 1 | Dump in die Wegwerf-MySQL (`127.0.0.1:13306`), Auszüge Konten und Events | `59` Tabellen, `932` Konten; `253 Konten, 143 mit Steam, 14 ohne E-Mail, 17 Brand-Admins`; `6 Events, 64 Ticketarten, …` |
| 2 | `GET /operator` | `smallBusinessScheme` ist `true` |
| 3 | `POST roles:sync` | die Rolle `platform.brand-admin` existiert |
| 4 | Konten: `imports/accounts`, erst trocken, dann echt; danach die beiden Backfills | Summary: 253 Konten, 143 Steam, 14 Platzhalter; 17 Brand-Admins, 158 mit Passwort, 14 unverifiziert, 253 Mitglieder; `Replayed N account profile(s)` mit N ≥ 253, `Announced N` mit N ≥ 143 (siehe „Zahlen, die die ganze Brand zählen“) |
| 5 | Ort (`POST venues`), Events, primärer Ort, Ticketarten je Event | 6 Events (5 `concluded`, 1 `published`), 6 mit Ort, 64 Ticketarten, 6 ohne Grant („+1 Tisch“); `Re-emitted the lifecycle state of 6 event(s)` |
| 6 | Event-Setup: Export aus Staging, Anlegen im Ziel, Export des Ziels | Abgleich Eingabe gegen Ziel: 0 Abweichungen |
| 7 | Richtlinien anlegen, alle Texte als Entwurf; veröffentlicht werden hier nur Texte ohne Zustimmung (`privacy`, `imprint`, `withdrawal`) | nur mit `--texts-reviewed` |
| 8 | Zuordnungen aus der API, Auszug der Verkäufe, Anmeldungen, dann Bestellungen | `449 Bestellungen mit 454 Tickets, 32 …`; 486 Anmeldungen (454 bezahlt, 32 ohne), 449 Bestellungen, 13167.30 €, 0 Rechnungen, `messages.queuedSince == 0`; brandweite Zahlen (Anmeldungen, Kontingent „Sitzplätze“ 24, Einlässe 426, unplatzierte Ansprüche 24) als Stand zu Laufbeginn plus Zuwachs |
| 9 | Read-Models: `registration:announce-ownership`, `…-standing`, `admission:announce-ownership`, `event:replay-details`; danach von Hand `commerce:backfill-order-events` (3.5) | die Zahl in der Ausgabe ist mindestens 486 / 486 / 426 / 6 |
| 10 | Pflichttexte veröffentlichen und ihre Zustimmungen schreiben | siehe unten |
| 11 | Go-live-Liste ausdrucken, Wegwerf-MySQL entfernen | — |
| 12 | Hilfe: Kategorien und Fragen (`--extract-help`, `--convert-help`, `--step help --help-reviewed`) | `2 Kategorien, 25 Einträge, 5 Bilder`; am Ende `2 categories, 25 entries, 5 images; failures: 0` von `verify-help.py` |

Die Go-live-Liste (Event öffentlich, Ticketarten `instant`/`public`,
Sitzplan veröffentlichen, Willkommensmail) bleibt Handarbeit — Abschnitt 2.5
und Schritt 4 oben. Ohne `--keep-mysql` wird die Wegwerf-MySQL nur nach einem
vollständigen Lauf entfernt; nach einem Stopp steht sie für die Wiederholung.

### Was ein Trockenlauf beweist, und was nicht

`--dry-run` schickt jeden Aufruf, der es kann, mit `dryRun=true`: die API
führt ihn in einer Transaktion aus, die immer zurückgerollt wird, und
bestätigt das mit `Konventix-Dry-Run: true` (fehlt der Header, bricht der
Wrapper ab). Es bleibt also nichts stehen, und **spätere Schritte sehen nicht,
was frühere angelegt hätten**. Jeder Schritt läuft deshalb trocken gegen das,
was auf dem Ziel schon steht.

Auf einer leeren Instanz beweist ein Trockenlauf:

- Schritte 1 und 2 vollständig (die lokalen Zahlen und der §19-Schalter);
- die Konten (Schritt 4), **sobald Schritt 3 einmal echt gelaufen ist**: jeder
  der 253 Einträge besteht die Validierung, der Hash-Aufwand, Benutzername und
  Adresse kollidieren mit nichts. Auf einer frischen Installation fehlt die
  Rolle `platform.brand-admin`, bis `roles:sync` lief, und der Trockenlauf
  meldet die 17 Brand-Admins als `failed`. `roles:sync` legt nur die
  Standardrollen an und ist idempotent: `--from 2 --to 3` echt, dann trocken
  weiter;
- Ort, Events und die Richtlinien-Entwürfe, soweit der Aufruf allein bestehen kann.

Er beweist **nicht**: Ticketarten, Anmeldungen, Bestellungen und die
Zustimmungen — sie brauchen Konten, Events und Ticketarten, die ein
Trockenlauf nicht anlegt; der Wrapper meldet sie als `skipped in dry run`.
Ebenfalls nicht trocken laufen die Routen ohne Trockenlauf-Unterstützung
(`400 dry_run_unsupported`): `roles:sync`, die Backfills, der Sitzplan-Import
und das Veröffentlichen eines Plans, das Setzen der Grants einer Ticketart.
Auch die Prüfzeilen über gespeicherte Zahlen (Summary, Zählungen) werden
trocken nicht ausgewertet. Auf einer Instanz, auf der Teile schon stehen,
reicht der Trockenlauf entsprechend weiter. Den Rest beweist erst der echte
Lauf — der dafür nach jeder Prüfzeile anhält und wiederholbar ist. Deshalb
bei der Produktion zuerst den Trockenlauf, dann Schritt für Schritt echt
(`--from 4 --to 4`, prüfen, `--from 5 --to 5`, …), bis das Vertrauen da ist.

Im echten Lauf geht jeder Import zusätzlich **erst trocken, dann echt**; der
trockene Durchgang fängt Validierungsfehler ab, bevor etwas geschrieben wird.

### Idempotenz und Wiederholung

- Ein Batch hat 100 Einträge (`KONVENTIX_BATCH_SIZE`, 1 bis 500). Mehr nicht:
  ein Konto kostet den Server rund 140 ms, 500 auf einmal liefen auf Staging
  in PHPs 30-Sekunden-Grenze (HTTP 500, 14.10.2026).
- Jeder Batch trägt einen `Idempotency-Key`, der aus
  Schritt, Batch-Nummer und Hash der Nutzlast gebildet wird: derselbe Batch
  hat denselben Schlüssel, die API antwortet binnen 24 Stunden mit der
  gespeicherten Antwort, und die Referenzen halten den Rest.
- Das hat eine Kehrseite: antwortete der Server auf einen Batch mit
  `failed`-Einträgen und behebst du die Ursache **auf dem Server**, ohne die
  Daten zu ändern, kommt dieselbe Fehlerantwort aus dem Cache zurück. Der
  Wrapper sagt das dazu (`replayed`). Dann `KONVENTIX_IDEM_EPOCH=2` setzen
  (und bei jedem weiteren Mal hochzählen).
- Dubletten innerhalb eines Batches sind kein Fehler: der zweite Eintrag mit
  derselben Referenz ist `existing`.

### Zeiten

Eventula speichert UTC. Konten-, Kauf- und Zustimmungszeiten gehen als `…Z`
hinaus; der Server lehnt Zeiten ohne Zone und Zeiten in der Zukunft ab. Die
**Wanduhrzeiten der Events** und die Verkaufsfenster der Ticketarten gehen wie
im tinker-Lauf ohne Zone hinaus und gelten in der Zeitzone des Events
(`Europe/Berlin`, ADR-0027) — sonst verschöbe sich jedes Event um eine bis zwei
Stunden gegenüber dem, was in 2.4 abgenommen wurde.

### Rechtstexte (Schritt 7)

Die Texte kommen aus Eventulas HTML und werden mit
`pandoc -f html -t gfm-raw_html --wrap=none` nach Markdown gewandelt (ohne
`-raw_html` blieben die `<div>`-Gerüste des Seitenbaukastens im Text). **Ein Mensch liest das Ergebnis**, bevor der Wrapper
etwas veröffentlicht; ohne `--texts-reviewed` verweigert Schritt 7 den echten
Lauf (trocken läuft er, weil nichts veröffentlicht wird).

```bash
mkdir -p "$WORK/texts"      # dort <slug>.html ablegen: registration-terms, terms, privacy, imprint, withdrawal
./run-migration.sh --work "$WORK" --convert-texts           # schreibt <slug>.md daneben
# jede .md lesen, korrigieren; dann Schritt 7 mit --texts-reviewed
```

Festgelegt im Wrapper (`text_requires`, `text_basis`, `text_name`; ändern, wer
anders entscheidet):

| Text | verlangt Zustimmung | Rechtsgrundlage | Wer hat zugestimmt |
|---|---|---|---|
| `registration-terms` (Nutzungsbedingungen) | ja | `contract` | alle 253 bei der Registrierung |
| `terms` (AGB für Käufe) | ja | `contract` | 201 Käufer |
| `privacy` | nein | `legitimate_interest` | — |
| `imprint` | nein | `legitimate_interest` | — (Richtlinie plus Fußzeile) |
| `withdrawal` (Widerruf) | nein | `contract` | neu, niemand |

Der Wrapper legt Richtlinie und Entwurf an (`reference` =
`eventula:<slug>:<version>`, ein zweiter Lauf legt keine zweite Version an) und
veröffentlicht mit `effectiveAt` = Ende des Konten-Imports: die Texte ohne
Zustimmung in Schritt 7, die Pflichttexte in Schritt 10. Die Richtlinien
gehören der Brand (`--policy-scope brand`); Texte des Betreibers brauchen
einen Token auf Betreiberebene.

### Hilfe (Schritt 12)

Die Hilfeseiten (2 Kategorien, 25 Einträge, 5 davon mit eingebetteten Bildern)
kommen ins FAQ-Modul. Entwurf: `docs/superpowers/specs/2026-10-15-faq-module-design.md`.

**Vorbedingung.** Das Modul **FAQ** ist für die Brand an (`Brand > Modules`),
und der Token darf das FAQ pflegen (`faq.manage-entries`). **Zuerst Staging,
dann Produktion.** Die Wegwerf-MySQL läuft nur bis Schritt 11: **extrahiere die
Hilfe vorher** (sie bleibt danach im `$WORK`), den Rest kannst du danach tun.
Für `--convert-help` muss `pandoc` im `PATH` des Betreiber-Rechners stehen.

```bash
./run-migration.sh --work "$WORK" --extract-help
./run-migration.sh --work "$WORK" --convert-help          # schreibt <id>.md daneben, nennt Auffälligkeiten
# jede .md lesen, korrigieren; die Platzhalter ![…](image:NAME) NICHT verändern
./run-migration.sh --work "$WORK" --dry-run --step help
./run-migration.sh --work "$WORK" --step help --help-reviewed
```

1. **Extrahieren.** Prüfzeile `2 Kategorien, 25 Einträge, 5 Bilder`; bei
   Abweichung Stopp. Die Slugs sind Eventulas `nice_name`; ein Name, der nicht
   `^[a-z0-9]+(-[a-z0-9]+)*$` entspricht oder doppelt vorkommt, hält den Auszug
   an. Der Importer lässt den Server nie einen Slug erfinden: ein Slug, den eine
   andere Zeile hält, wird mit 422 abgelehnt, damit `/help#<nice_name>` hält.
   Die Bilder liegen als Dateien unter `help/images/<id>/`, die Texte als
   `<id>.html`.
2. **Wandeln.** `--convert-help` schreibt je Eintrag eine `.md` (pandoc,
   `gfm-raw_html`) und nennt Auffälligkeiten (z. B. `table lost`).
3. **Von Hand lesen.** Jede `.md` ganz lesen. Besonders: Anleitungen mit
   Bildern (Reihenfolge und Beschriftung, die Platzhalter
   `![…](image:NAME)` bleiben unverändert, jeder Name muss zu einer Datei in
   `images/` passen, sonst hält der Wrapper), Tabellen (gehen bei pandoc
   gern verloren oder werden Fließtext), eingebettete Videos und iframes (fallen
   weg; als Link nachtragen), Listen und Überschriften. Zeigt der Wrapper
   keine Auffälligkeit, heißt das nur, dass pandoc nichts bemerkt hat.
4. **Trockenlauf.** `--dry-run --step help` prüft die Kategorien (Nutzlast,
   Slugs). **Die Einträge werden übersprungen**, solange ihre Kategorien auf dem
   Ziel nicht existieren (`skipped … their categories do not exist yet`) — auf
   einem frischen Ziel (Produktion beim ersten Mal) beweist der Trockenlauf
   deshalb weder die Bilder noch die Anfragegröße. Beides beweist erst ein
   Trockenlauf der Einträge, nachdem die Kategorien existieren: Schritt 12 auf
   Staging echt laufen lassen und dort den Trockenlauf wiederholen (er legt
   nichts an und speichert keine Datei). Auf Produktion gilt der Staging-Beweis;
   dort kommt der Trockenlauf der Einträge erst nach dem Lauf der Kategorien.
   Die Anfragegröße ist der Punkt: der größte Eintrag hat rund 3,4 MB
   Nutzlast, der Ingress erlaubt 12m, PHP 32M. Den größten Eintrag (14) allein
   probt man so gegen ein Ziel, das die Kategorien hat; die Bilder müssen lesbar sein (JPEG/PNG/GIF/WebP, höchstens 10 MiB).
5. **Echter Lauf.** `--step help --help-reviewed` (ohne das Flag verweigert der
   Wrapper). Er legt zuerst die Kategorien, dann die Einträge an, idempotent auf
   `eventula:help-category:<id>` und `eventula:help-entry:<id>`; ein Eintrag ist
   veröffentlicht, wenn es seine Kategorie in Eventula war. Eine Wiederholung
   legt weder Einträge noch Bilder doppelt an.
6. **Verifizieren.** Der Wrapper prüft die Zahlen (`faq categories` 2,
   `faq entries` 25; gezählt werden **alle** FAQ-Zeilen der Brand — hat jemand
   vorher in der Konsole Kategorien oder Fragen angelegt, schlägt die Prüfung
   deshalb fehl, obwohl der Import stimmt) und `verify-help.py` Eintrag für Eintrag: Referenz, Slug
   (= `nice_name`), veröffentlicht-Flag, Kategorie, `media:` in der Antwort,
   wo die Quelle Bilder hatte. Das Ende lautet
   `2 categories, 25 entries, 5 images; failures: 0`; jede `FAIL`-Zeile ist ein
   Stopp.

**Danach von Hand, im Browser:**

- `/help` zeigt beide Kategorien und 25 Fragen; die fünf Anleitungen zeigen
  ihre Bilder.
- Die alten Links: `/help` (gleiche URL), `/help/faq` leitet auf `/help#faq`
  weiter (der Link aus der SX31-Beschreibung), `/faq` auf `/help`, und
  `/help#<nice_name>` öffnet die Frage.
- Der Fußzeilen-Link **Hilfe** auf `/help` steht in den Fußzeilen-Links der
  Brand (`docs/operations.md`, „FAQ (0.25.0)“); der Import setzt ihn nicht.

Die Reihenfolge im Ganzen: Extrahieren (vor Schritt 11) → Wandeln → Lesen →
Staging trocken → Staging echt → prüfen → Produktion trocken → Produktion
echt (`--help-reviewed`, mit denselben, schon gelesenen `.md`) → prüfen →
Fußzeilen-Link. Ein Fehler in einem Text wird im Quell-`.md` korrigiert und der
Schritt wiederholt: dieselbe Referenz aktualisiert den Eintrag. **Achtung:**
Eine Wiederholung überschreibt Änderungen, die jemand an importierten Zeilen
in der Konsole gemacht hat (Antwort, Sichtbarkeit, Veröffentlichung, Slug,
Reihenfolge werden aus der `.md` und dem Eventula-Status neu gesetzt). Nach
dem ersten Lauf Texte deshalb nur noch in der Konsole ändern, oder die
Wiederholung bewusst in Kauf nehmen.

### Zustimmungen und die Reihenfolge (Schritte 7 und 10, #380)

Eine veröffentlichte, in Kraft getretene Version, die Zustimmung verlangt,
fragt **jedes Konto ohne Zustimmung beim nächsten Login** — es geht keine Mail
hinaus, aber der Login ist gesperrt, bis zugestimmt ist. Deshalb gilt:

1. Schritt 7 legt Richtlinien und **Entwürfe** an. Texte ohne Zustimmung
   (`privacy`, `imprint`, `withdrawal`) werden dort veröffentlicht, die beiden
   Pflichttexte nicht.
2. Schritt 10 veröffentlicht `registration-terms` **unmittelbar vor** seinen
   Zustimmungen und schreibt sie sofort (`consents:grant-imported`, in einem
   trockenen Durchgang vorab geprüft). Vor dem Veröffentlichen legt der Wrapper
   eine Marke `state/consent-pending-<slug>` an und löscht sie nach den
   Zustimmungen. Steht eine Marke, druckt **jeder** Lauf auf diesem `--work`
   beim Beenden eine laute Warnung — auch ein späterer mit anderem `--from`:
   wiederholen mit `--from 10`, bevor sich jemand anmelden kann.
3. `consents:grant-imported` gibt **jede** in Kraft getretene Pflichtversion
   den Mitgliedern, die keine haben, und meldet `members`, `granted`,
   `skipped` summiert über diese Versionen. Bei genau einer Version gilt
   `granted + skipped == members`; der Wrapper prüft das vor dem echten Aufruf
   und hält sonst an (z. B. wenn `terms` schon gälte: dann bekämen alle
   Mitglieder eine Zustimmung zu AGB, denen nur 201 Käufer zugestimmt haben).
4. `terms` (AGB für Käufe) wird erst veröffentlicht und für die 201 Käufer
   importiert (`imports/consents`, Zahl 201 wird geprüft), wenn **#380**
   geschlossen ist: der Zustimmungs-Zwang ignoriert die Richtlinien-Bindungen
   und fragte sonst alle Konten nach den Kauf-AGB. Der Wrapper liest den Stand
   mit `glab issue view 380 -R $KONVENTIX_GITLAB_PROJECT` (Standard
   `konventix/konventix`; schlägt das fehl, gilt #380 als offen), oder du sagst
   es mit `--consent-gate-fixed`. Ist es offen, bleibt `terms` ein Entwurf, und
   der Wrapper warnt laut. Nach der Behebung: `--from 10 --consent-gate-fixed`
   — das wiederholt die Zustimmungen von `registration-terms` (nichts mehr zu
   tun, `skipped = members`) und veröffentlicht dann `terms` mit seinen Käufern.
   Die Prüfung der Käufer-Zustimmungen zählt die Zeilen der Richtlinie `terms`
   mit Erfassungskontext `eventula`.

Datiert werden die Zustimmungen auf das Ende des Konten-Imports
(Schritt 4, `state/accounts-imported-at`), nicht auf einen Login — dieselbe
Regel wie in 1.5.

### Zahlen, die die ganze Brand zählen

Mehrere Antworten und Backfills zählen die **ganze Brand**, nicht nur, was der
Import angelegt hat. Auf einer frischen Instanz ist das schon der
Operator-Admin: `consents:grant-imported` meldet 254 Mitglieder (253 importierte
plus er), `identity:replay-profiles` 254 Profile. Der Wrapper vergleicht deshalb
so:

- Mitglieder, Profile, Steam-Identitäten, Backfill-Zahlen: **mindestens** die
  erwartete Zahl (253 / 143 / 486 / 426 / 6).
- Summary-Werte der ganzen Brand (Anmeldungen nach Status und Zahlung, Einlässe,
  unplatzierte Ansprüche, Verbrauch des Kontingents): **Stand zu Laufbeginn plus
  erwarteter Zuwachs**. Der Stand steht in `state/baseline.json`.
- Zahlen, die nur Importiertes zählen (Konten, Bestellungen, Summen): exakt.

`state/run-start` und `state/baseline.json` entstehen **zusammen, einmal**: beim
ersten echten Lauf auf diesem `--work`, der Schritt 2 oder später umfasst, vor
dem ersten schreibenden Aufruf. Die Baseline ist die Antwort von
`GET imports/summary` zu diesem Zeitpunkt. Ein Trockenlauf legt weder Baseline
noch `run-start` an. Spätere Läufe behalten beide, damit `messages.queuedSince`
und die Zuwächse alles abdecken, was ein abgebrochener Lauf schon getan hat.

Gibt es auf dem `--work` schon einen `run-start`, aber keine Baseline (etwa
ein Lauf aus einer Zeit davor), **hält der Wrapper an**: eine jetzt gezogene
Baseline enthielte die Schreibzugriffe des früheren Laufs. Dann
`--baseline-file FILE` (die Summary von vor dem ersten Lauf) oder, wenn das Ziel
vorher leer war, `--accept-no-baseline` (die Zahlen der ganzen Brand werden dann
absolut verglichen). Wer neu beginnen will, nimmt ein neues `--work`.

Veröffentlichte Texte merkt sich der Wrapper in `state/published-<slug>`; ein
Wiederholungslauf veröffentlicht sie nicht noch einmal. Lehnt der Server das
Veröffentlichen ab (HTTP-Fehler), ist nichts in Kraft getreten: der Wrapper
löscht die Marke `consent-pending-<slug>` und hält an. Kommt gar keine Antwort,
bleibt die Marke stehen (der Text könnte gelten), und die laute Warnung folgt.

### Event-Setup (Schritt 6)

Es gibt keinen `setup`-Endpunkt (Spec §5.6): `export-setup.py` liest Kategorien,
Sitzplan, Grants und Kontingente aus Staging in eine Datei ohne
Kategorie-ULIDs, `apply-setup.py` legt sie im Ziel an — Kategorien, Plan,
Grants, Kontingente — und exportiert das Ziel danach noch einmal: **0
Abweichungen oder Abbruch**. Kategorien und Kontingente entstehen nur, wenn es
sie nicht gibt; Grants werden nur gesetzt, wenn sie abweichen. Ein Sitzplan
kommt als **Entwurf**, ihn zu veröffentlichen bleibt Handarbeit.

Die Pläne lassen sich nicht auflisten: `--setup-plan <event>=<Plan-ULID>`
nennt sie. Die Zustandsdatei `$WORK/state/setup-applied.json` merkt, welcher
Plan schon im Ziel liegt, weil ein zweiter Import einen zweiten Plan anlegte —
geht sie verloren, den schon importierten Plan in der Konsole prüfen, bevor
Schritt 6 wiederholt wird.

**Was der Export nicht sieht** (die API gibt es nicht her):
Kategorien kommen mit Namen, Slug und Modus; `holdMinutes`, Farbe, Symbol,
Reihenfolge und Standardform bekommen im Ziel Vorgabewerte (Hold 0, Farben
reihum, Reihenfolge wie exportiert). Ticketart-Updates nehmen Preis,
Zahlungsart und Sichtbarkeit vom **Ziel** und Genehmigung, Zahlungsfrist,
Verkaufsfenster und Höchstmenge aus dem Auszug dieses Laufs
(`work/events.ndjson`) — Änderungen an diesen Feldern, die in Staging von Hand
gemacht wurden, kommen nicht mit. Kontingente ändert die API nicht: steht eines
mit anderer Kapazität im Ziel, bricht Schritt 6 ab.

### Abnahmelauf

**14.10.2026**, `konventix-stage` frisch installiert (Chart
0.24.3, Image 0.24.2), Dump `2026-10-14-001.sql` mit
`--expect expect/2026-10-14-001.env`, Batches zu 100.

| # | Ergebnis |
|---|---|
| 1 | 59 Tabellen, 938 Konten im Dump; Auszüge wie erwartet |
| 2–3 | §19 `true`; `roles:sync` echt (siehe Trockenlauf) |
| 4 | 253 Konten, 143 Steam, 14 Platzhalter, 17 Brand-Admins, 158 mit Passwort; `replay-profiles` 254, `announce-social-identities` 143 |
| 5 | 1 Ort, 6 Events (5 `concluded`, 1 `published`), 64 Ticketarten, 6 ohne Grant; `event:replay-details` **von Hand** (siehe unten) |
| 6 | `--skip-setup`: SX31-Setup in Konsole und über `apply-setup.py` (Kategorien `normal`/`orga`, Kontingent „Sitzplätze“ 160 an allen 9 Arten, Sitz-Grant „Normal“ `pick`, Becher-Label), Abgleich 0 Abweichungen |
| 7 | 5 Richtlinien; `privacy`, `imprint`, `withdrawal` veröffentlicht |
| 8 | 491 Anmeldungen (459 bezahlt, 32 ohne), 454 Bestellungen, 13299.30 €, 0 Rechnungen, `queuedSince` 0, Kontingent 29, 431 Einlässe, 29 unplatzierte Ansprüche; `failed` = 0 in jedem Batch |
| 9 | 491 / 491 / 431; `event:replay-details` von Hand 6 |
| 10 | `registration-terms` 254 Zustimmungen (253 + Operator-Admin), `terms` 201 Käufer |

Gefunden und behoben: 500 Konten je Batch liefen in PHPs 30-s-Grenze
(Batchgröße 100); `event:replay-details` fehlte im Web-Worker (behoben in
36ed0a83, bis zum Release von Hand); Event-Beschreibungen kamen als HTML
(Auszug wandelt jetzt in Text); `api_host` fehlte nach der Installation.

## Aufräumen

Nach jedem Lauf, auch nach einem abgebrochenen (beim Lauf über die API steht die Wegwerf-MySQL, bis ein vollständiger Lauf sie entfernt; `$WORK` enthält Namen und Passwort-Hashes):

```bash
kx exec $POD -c web -- rm -f /tmp/users.ndjson /tmp/events.ndjson \
                             /tmp/apply-users.php /tmp/apply-events.php
docker rm -f eventula-mig
# map/*.tsv vorher wegsichern, wenn Schritt 3 noch aussteht
rm -rf "$WORK"
```

Die Auszüge enthalten Klarnamen, Adressen und Passwort-Hashes. Sie gehören
weder ins Repo noch in ein Ticket noch in einen Chat — nur `map/*.tsv` ist
aufzubewahren, und auch das nur bis der Cutover durch ist.
