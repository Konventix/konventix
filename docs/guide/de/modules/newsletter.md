# Newsletter (newsletter)

Newsletter soll einer Brand Mailing-Listen mit Opt-in geben, ohne selbst ein
Versandsystem zu sein. **Das Modul ist heute nur ein Gerüst: Es gibt keine Seite,
keinen Menüpunkt und keine Funktion.** Diese Seite sagt dir, was der Schalter
bewirkt (nichts) und was geplant ist.

**Pro Brand zuschaltbar** (Modul-Schalter, siehe
[Eine Brand einrichten](../03-brand-einrichten.md#module)). Der Schalter hat
derzeit keine Wirkung.

## Wer damit arbeitet

Niemand, denn es gibt noch nichts zu bedienen. Den Schalter bedienen
Betreiber-Nutzer:innen; das Modul bringt keine Standardrolle mit.

## Wo du es findest

Nur als Schalter **Newsletter** in der Karte **Module** unter **Plattform ›
Brands**. Weder in der Konsole noch auf der Brand erscheint etwas, auch wenn der
Schalter an ist.

## Wichtige Begriffe

Alles hier ist Plan, nicht Bestand:

- **Opt-in** — die ausdrückliche Anmeldung zu einer Liste.
- **Liste** und **Abonnement** — eine Mailing-Liste der Brand und wer darauf
  steht, samt Herkunft der Anmeldung.
- **Provider** — das externe Newsletter-System (als Erstes Listmonk), in dem
  Kampagnen entstehen und verschickt werden.

## Typische Aufgaben

Heute gibt es keine. Willst du Teilnehmende anschreiben:

1. Mitteilungen zu einer Veranstaltung an Mitglieder, Angemeldete oder
   Ticketinhaber:innen schickst du schon jetzt als **Ankündigung**, siehe
   [News und Ankündigungen](content.md).
2. Ein Newsletter mit Opt-in-Liste für Interessierte ist noch nicht möglich.

## Gut zu wissen

- Den Schalter einzuschalten legt weder Rollen noch Seiten, Blöcke oder Mails an.
- Die Spezifikation ist vorläufig. Geplant sind Listen je Brand, ein
  Anmeldeformular samt Seitenblock und der Abgleich mit dem externen System;
  Kampagnen schreiben und versenden bleibt dort. Offen sind unter anderem das
  Double-Opt-in und wo die Einwilligung gespeichert wird.
- Laut Roadmap gehört das Modul zur Phase 3, nach dem Release-Umfang. Ein
  Termin ist damit nicht versprochen.
- Der Systemversand der Plattform ([Nachrichten](messaging.md)) und der
  Newsletter bleiben getrennt.

## Auf der Demo-Brand ausprobieren

Hier gibt es nichts auszuprobieren: Die Demo-Brand schaltet das Modul bewusst
nicht ein. Als Operator Admin siehst du den Schalter **Newsletter** in der Karte
**Module** unter **Plattform › Brands**; einschalten ändert nichts Sichtbares.

## Weiterlesen

- [Eine Brand einrichten](../03-brand-einrichten.md#module): die Modul-Tabelle
- [Nachrichten (messaging)](messaging.md) und
  [News und Ankündigungen (content)](content.md): was heute Mitteilungen verschickt
- Für Entwickler:innen:
  [`app-modules/newsletter/SPEC.md`](../../../../app-modules/newsletter/SPEC.md)
  und die [Roadmap](../../../ROADMAP.md)
