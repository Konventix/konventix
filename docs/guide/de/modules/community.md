# Community (community)

Community ist der Ort, an dem sich die Teilnehmenden einer Brand begegnen: Profilseiten mit Pinnwand, die Shoutbox während einer Veranstaltung, Chats zu Turnier und Match und die Moderation dazu. Profile gehören der Brand und überdauern einzelne Veranstaltungen; Chaträume gehören zu einer Veranstaltung, einem Wettbewerb oder einem Match.

**Pro Brand zuschaltbar** (Modul-Schalter, siehe [Eine Brand einrichten](../03-brand-einrichten.md#module)). Ist das Modul aus, gibt es keine Profilseiten und keine Chats.

## Wer damit arbeitet

- Teilnehmende pflegen ihr Profil, schreiben auf Pinnwände und in die Shoutbox.
- Die Shoutbox moderiert, wer die Berechtigung `community.moderate-community` hat: **Brand Admin** oder eine eigene Rolle damit. Gemeldete Beiträge und Profile landen in der Moderationswarteschlange, die die Rolle **Moderator** bearbeitet ([Rollen und Benutzer:innen](../06-rollen-und-benutzer.md)).

## Wo du es findest

- Konsole: **Community › Gesperrte Profile**. Die Shoutbox einer Veranstaltung öffnest du über den Knopf **Shoutbox** auf ihrer Übersichtsseite. Meldungen stehen unter **Plattform › Moderation**. Die Chats von Wettbewerben liegen im **Chat-Postfach** des Wettbewerbs.
- Öffentlich: Profile unter `/u/<benutzername>`. Die Shoutbox erreichen eingelassene Teilnehmende über die Hub-Karte **Shoutbox** (**Zum ganzen Raum**); Wettbewerb und Match haben einen **Chat**.
- Profil einstellen: **Profileinstellungen** (dort auch die Vorschau „Dein Profil so ansehen, wie andere es sehen“).

## Wichtige Begriffe

- **Profil und Pinnwand**: die Seite einer Person mit Motto, Status-Emoji und Beiträgen anderer Mitglieder.
- **Shoutbox**: der Chat einer Veranstaltung („Wall“), nur für eingelassene Teilnehmende.
- **Raum**: ein Chat zu einer Veranstaltung, einem Wettbewerb oder einem Match.
- **Stummschalten** und **Wall sperren**: die Werkzeuge der Moderation.
- **Gesperrtes Profil**: eine Brand sperrt die Seite einer Person; sie bleibt Mitglied.

## Typische Aufgaben

1. **Shoutbox moderieren:** Öffne **Shoutbox** an der Veranstaltung. **Wall sperren** (mit Notiz) hält alles lesbar, aber niemand kann schreiben; **Wall entsperren** hebt das auf. Bei einer Nachricht entfernst du sie mit **Entfernen** (Begründung nur für die Moderation) oder schaltest die Person mit **Stummschalten** für eine Dauer stumm. Der Grund wird der Person gezeigt. **Stummschaltung aufheben** beendet das.
2. **Gemeldetes Profil bearbeiten:** In **Plattform › Moderation** (Reiter **Meldungen**) wählst du bei einer gemeldeten Profilseite **Profil sperren** oder **Felder zurücksetzen …**; mit **Verwerfen** schließt du eine unbegründete Meldung. Die Sperre hebst du unter **Community › Gesperrte Profile** mit **Entsperren** wieder auf.
3. **Im Turnier mitreden:** Im **Chat-Postfach** eines Wettbewerbs antwortet die Turnierleitung auf Wettbewerbs- und Match-Chats, sperrt einen Raum oder schaltet jemanden stumm.
4. **Sich verbinden:** Tippe auf einem Profil (zum Beispiel über den QR-Code auf einem Badge) auf **Verbinden**; die andere Person antwortet unter **Meine Kontakte**. Siehe [Badges am Einlass](../10-badges-am-einlass.md#verbinden).

## Gut zu wissen

- Die Shoutbox lesen und beschreiben nur Teilnehmende, die am Einlass eingelassen sind, solange die Veranstaltung läuft. Ist die Veranstaltung abgeschlossen oder abgesagt, ist sie dauerhaft schreibgeschützt; die Nachrichten werden 30 Tage danach gelöscht (Match-Chats nach 90 Tagen).
- Erlaubt sind fünf Nachrichten pro zehn Sekunden und Person, jeweils bis 500 Zeichen.
- Teilnehmende erscheinen nur mit ihrem Benutzernamen, nie mit dem echten Namen. Nur im Chat-Postfach der Turnierleitung sieht die Moderation auch echte Namen.
- Wer seine Profilseite sehen darf, stellt jede Person selbst ein: **Öffentlich**, **Intern** (eingeloggte Mitglieder, die Voreinstellung) oder **Nur Veranstaltung**. Pinnwand-Beiträge sehen und schreiben nur eingeloggte Mitglieder der Brand.
- Eine Profilsperre gilt nur für die Brand, auf der sie gesetzt wurde, und macht die Seite für alle unauffindbar, auch für die Person selbst.
- „Wer ist da“ zeigt nur, wer gerade im Raum ist. Das ist kein Anwesenheitsnachweis. Erfolge (Achievements) gibt es noch nicht.

## Auf der Demo-Brand ausprobieren

- **Demo-LAN Live**: Öffne **Shoutbox** an der Veranstaltung. Du siehst den Verlauf des Wochenendes, eine entfernte Zeile (Werbung, die die Moderation gelöscht hat) und eine bis zum Ende stummgeschaltete Person, und du kannst die Wall sperren. Die Chats der Turniere findest du im **Chat-Postfach** des Wettbewerbs und auf den Match-Seiten; zu einem Match von Davids Team gibt es einen kurzen Chat.
- **Demo-LAN Rückblick** und **Demo-LAN Archiv** haben einen kurzen Shoutbox-Verlauf, schreibgeschützt. Er wird 30 Tage nach dem Ende gelöscht und ist daher nach einigen Wochen leer.
- Profile mit Pinnwand-Beiträgen und Antworten findest du unter `/u/demo-anna`, `/u/demo-ben`, `/u/demo-clara` und `/u/demo-david` sowie bei einigen Mitgliedern; diese vier Demo-Konten haben ihr Profil öffentlich gestellt. Ein Profil ist gesperrt: **Community › Gesperrte Profile** zeigt es mit dem Grund, **Entsperren** hebt die Sperre auf.
- Als **Anna Demo**, die bei **Demo-LAN Live** eingecheckt ist, kannst du in der Hub-Karte **Shoutbox** selbst schreiben.

## Weiterlesen

- [Wettbewerb (competition)](competition.md): Chats zu Wettbewerb und Match
- [Identität (identity)](identity.md): Profil, Benutzername und die Auflistung als Teilnehmer:in
- [Einlass (admission)](admission.md): wer als eingelassen gilt
- Für Entwickler:innen: [`app-modules/community/SPEC.md`](../../../../app-modules/community/SPEC.md)
- Warum so: [ADR-0065](../../../decisions/0065-participant-surfaces-show-the-handle.md) (Benutzername statt Klarname), [ADR-0067](../../../decisions/0067-community-owns-event-scoped-rooms.md) (Räume gehören zu Veranstaltungen)
