# Ressourcen (resources)

Ressourcen verwaltet alles, was eine Veranstaltung nur begrenzt oft hat und was jemand für sich belegen kann. Heute heißt das: der Sitzplan der Halle, die Platzwahl der Teilnehmenden und Reihentickets für ganze Gruppen. Auch die Stationen der Halle (Check-in, Infopoint, Turnierleitung, Kaffeebar, Abholstation) zeichnest du hier in den Plan.

**Pro Brand zuschaltbar** (Modul-Schalter, siehe [Eine Brand einrichten](../03-brand-einrichten.md#module)). Ist das Modul aus, verkauft die Brand weiter Anmeldungen, vergibt aber keine Plätze.

## Wer damit arbeitet

- **Planner** legt Kategorien an, zeichnet und veröffentlicht Sitzpläne. **Resource Desk** sieht Pläne und Belegung, setzt Leute um und gibt Plätze frei, zeichnet aber keine Pläne. **Brand Admin** darf beides ([Rollen und Benutzer:innen](../06-rollen-und-benutzer.md)).
- Teilnehmende wählen ihren Platz selbst, wenn ihre Anmeldeart das vorsieht. Gäste sehen den öffentlichen Sitzplan.

## Wo du es findest

- Konsole: **Ressourcen › Kategorien**, **Ressourcen › Sitzpläne**, **Ressourcen › Planansicht**.
- Auf der Übersichtsseite einer Veranstaltung zeigt die Karte **Plätze**, wie viele Plätze **Belegt**, **Zurückgehalten** und **Frei** sind. **Planansicht öffnen** und „… ohne Platz“ führen weiter; das Zweite öffnet **Ohne Sitzplatz**.
- Teilnehmende: **Meine Anmeldungen** und **Meine Tickets** (**Platz wählen**, **Platz ändern**).
- Öffentlich: jede Seite mit dem Block **Öffentlicher Sitzplan** (**Inhalte › Seiten**).

## Wichtige Begriffe

- **Kategorie**: eine Platzart mit Farbe und Symbol (z. B. Sitzplatz). Jeder Platz braucht eine; Kategorien gehören zu einer Veranstaltung.
- **Sitzplan**: der Hallenplan einer Veranstaltung. Er bleibt **Entwurf**, bis du ihn **Veröffentlichen** klickst.
- **Platzvergabe**: **wählen** (Teilnehmende suchen selbst) oder **zuweisen** (die Orga vergibt). Du stellst sie bei der Anmeldeart ein.
- **Reihenticket**: bucht eine ganze, freie **Reihe**; die Gruppe verteilt sich darin.

## Typische Aufgaben

1. **Sitzplan aufbauen:** Lege unter **Kategorien** mit **Neue Kategorie** mindestens eine an. Dann legst du unter **Sitzpläne** mit **Neuer Sitzplan** den Hallenplan an (Veranstaltung, Ort, Maße in Millimetern). Im Editor setzt **Gruppe hinzufügen** eine Reihe oder ein Raster; bei Bedarf kommen Stationen und Beschriftungen dazu. **Prüfen**, **Speichern**, **Veröffentlichen**. Eine fertige Plan-Datei lädst du mit **Importieren**.
2. **Jemanden umsetzen:** Auf **Ohne Sitzplatz** vergibst du Plätze per Klick im Plan oder mit **Platzieren** in der Tabelle. Bei einer bestehenden Anmeldung nutzt du die Karte **Sitzplatz** (**Umsetzen**, **Freigeben**). Für die Orga reservierst du im Editor: Platz anklicken, **Für die Organisation reservieren**.
3. **Reihentickets betreuen:** Sobald es Reihentickets gibt, hat **Ohne Sitzplatz** weitere Tabs: **Reihentickets** zeigt jede gebuchte Reihe, **Reihentickets ohne Platz** die Tickets ohne gewählten Platz, **Offene Reihentickets** die Reihen, die auf Freigabe oder Zahlung warten. Eingreifen kannst du mit **Plätze ändern**, **Plätze tauschen** und **Reihe verschieben**.
4. **Plan zeigen:** In der **Planansicht** wählst du einen **Blickpunkt** (jede Station ist einer), speicherst Ausschnitte mit **Diese Ansicht speichern** und blendest unter **Auf den Plätzen zeigen** Name, Team oder Turnierstatus ein. Die **Beamer- und Druckansicht** ist für den Projektor.

## Gut zu wissen

- Nur veröffentlichte Pläne erreichen Platzwahl, Planansicht und den öffentlichen Block. Der Block zeigt nur Pläne öffentlich gelisteter Veranstaltungen.
- Ändert ein Speichern belegte Plätze, öffnet sich **Belegte Plätze betroffen**. Freigeben schickt die Betroffenen zurück zur Platzwahl, ohne Mail. Eine gebuchte Reihe lässt sich nicht verändern: Verschiebe erst das Reihenticket.
- Gesperrte oder für die Orga reservierte Plätze verbrauchen das verknüpfte Kontingent wie ein Verkauf.
- Namen erscheinen im öffentlichen Sitzplan nur, wenn die Veranstaltung **Namen im öffentlichen Sitzplan** erlaubt **und** die Person **Zeig meinen Benutzernamen im Sitzplan** angehakt hat; gezeigt wird nur der Benutzername.
- Ist eine Veranstaltung abgeschlossen (**Abschließen**), archiviert oder abgesagt, können Käufer:innen und Inhaber:innen Plätze, Reihe und Gruppenname nicht mehr ändern („Die Veranstaltung ist vorbei, …“). Die Orga darf weiter korrigieren. Es zählt der Status, nicht das Datum.
- Für Abholungen im Shop braucht der Plan genau eine aktive, veröffentlichte **Abholstation**. Kontrollpunkte am Einlass binden sich an Stationen des veröffentlichten Plans.

## Auf der Demo-Brand ausprobieren

- Öffne bei **Demo-LAN Vorverkauf** die **Planansicht** des **Saalplans** (Demo-Halle, 32 × 24 m, 176 Plätze): die Blöcke A bis H als Reihen (**Reihe A1** bis **Reihe H2**, B und C bilden den **Clan-Bereich** nur für Reihentickets), zwölf einzelne Plätze (vier barrierefrei), den für die Orga reservierten **Orga-Tisch** mit vier Plätzen, eine gesperrte Insel G, Bühne, Tische, Säulen und Schilder sowie die Stationen Einlass, Infopoint, Turnierleitung, Kaffeebar und Abholung. Probiere **Blickpunkt**, **Gespeicherte Ansichten** (vier sind angelegt) und **Auf den Plätzen zeigen**. Rund 60 % der Einzeltickets haben schon einen Platz gewählt; auch barrierefreie Plätze sind belegt. Im Editor (**Ressourcen › Sitzpläne**) siehst du den „Orga-Tisch“ als reserviert.
- **Ohne Sitzplatz › Reihentickets** zeigt die Reihe von **Ben Demo** (**Reihe B1**) mit dem Gruppennamen **Bens Clan** und den noch nicht weitergegebenen Tickets; bei **Demo-LAN Live** liegt seine Reihe auf **Reihe C1**.
- Als **Anna Demo** siehst du unter **Meine Tickets**, wie die Platzwahl aussieht. Der Menüpunkt **Sitzplan** der Demo-Brand zeigt den öffentlichen Plan des Vorverkaufs.
- **Demo-Turniertag (abgesagt)** trägt ebenfalls den veröffentlichten Saalplan der Demo-Halle, obwohl er in der Demo-Turnhalle stattfand und keine Plätze verkauft.
- **Demo-LAN Rückblick** ist abgeschlossen: Dort sind die Plätze gesperrt. **Demo-LAN Planung** hat eine unveröffentlichte Kopie des Plans, sichtbar nur in der Konsole; sie eignet sich zum Üben von **Prüfen** und **Veröffentlichen**.

## Weiterlesen

- [Anmeldung (registration)](registration.md): Anmeldearten, Platzvergabe, Reihentickets, Kontingente
- [Einlass (admission)](admission.md): Kontrollpunkte an Stationen, Platzanzeige am Check-in
- [Wettbewerb (competition)](competition.md): Turnierstatus auf den Plätzen
- Für Entwickler:innen: [`app-modules/resources/SPEC.md`](../../../../app-modules/resources/SPEC.md)
- Warum so: [ADR-0060](../../../decisions/0060-seating-lives-in-resources.md) (Sitzplätze leben in Ressourcen), [ADR-0090](../../../decisions/0090-row-tickets-book-a-whole-row.md) (Reihentickets), [ADR-0092](../../../decisions/0092-tickets-of-a-closed-event-are-locked-for-self-service.md) (Sperre nach Veranstaltungsende)
