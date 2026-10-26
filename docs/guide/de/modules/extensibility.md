# Erweiterungen (extensibility)

Die Token-API ist der Weg, auf dem Programme von außen mit Konventix sprechen:
ein Skript, ein Datenimport, eine Anbindung. Sie nutzen eine versionierte
JSON-Schnittstelle unter `/v1` und melden sich mit einem Token an, der Rollen
hat wie ein Mensch. Für den Orga-Alltag ist das selten nötig; es ist ein
Werkzeug des Betreibers.

**Pro Brand zuschaltbar** (Modul-Schalter, siehe
[Eine Brand einrichten](../03-brand-einrichten.md#module)), aber der Schalter
ändert hier nichts: Tokens und API gehören dem Betreiber, nicht einer Brand.

## Wer damit arbeitet

- **Operator Admin** (Betreiber-Nutzer:innen) stellen Tokens aus, ändern ihre
  Rollen und widerrufen sie. Dieses Recht lässt sich keiner Brand-Rolle geben,
  auch nicht **Brand Admin**; wer nur Brand-Rollen hat, sieht die Seite nicht.
  Siehe
  [Was nur dem Betreiber vorbehalten ist](../06-rollen-und-benutzer.md#was-nur-dem-betreiber-vorbehalten-ist).

## Wo du es findest

- Konsole: **Erweiterungen › API-Tokens** (`/admin/settings/api-tokens`).
- Voraussetzung unter **Plattform › Betreiber**: **Token-API aktiviert**, siehe
  [Betreibereinstellungen](../02-erster-start.md#betreibereinstellungen). Ohne
  eigenen API-Host (bei der Installation gesetzt) wird `/v1` gar nicht
  ausgeliefert.
- Die Schnittstelle selbst: `https://<api-host>/v1/…`, zum Beispiel `/v1/me` und
  `/v1/openapi.json`.

## Wichtige Begriffe

- **Token** — der Zugangsschlüssel eines Programms. Er handelt als eigene
  Identität, nicht als die Person, die ihn ausgestellt hat.
- **Rollen** — was der Token darf, genau wie bei Menschen. Du kannst nur Rollen
  vergeben, die du selbst hast, und nur Rollen für den ganzen Betreiber.
- **Gültig für** — 30 Tage (Standard), **Bis zu einem Datum** oder **Nie**. Das
  Geheimnis des Tokens erscheint nur einmal.
- **Status** — **Aktiv**, **Abgelaufen** oder **Entzogen**.
- **Zuletzt benutzt** — zeigt, ob ein Token noch gebraucht wird (sonst **Nie
  benutzt**).
- **API-Host** — der eigene Hostname der API; er unterscheidet sich vom
  Admin-Host und von allen Brand-Domains.

## Typische Aufgaben

**Einen Token ausstellen**

1. Öffne **Erweiterungen › API-Tokens**. Trage unter **Token ausstellen** bei
   **Name** eine Bezeichnung ein, hake die nötigen **Rollen** an (so wenige wie
   möglich) und wähle **Gültig für**.
2. Klicke **Token ausstellen**. Die Karte **Dein neuer Token** zeigt das
   Geheimnis nur einmal („Dieses Geheimnis wird nur einmal angezeigt. Speichere es
   jetzt.“): **Kopieren**, sicher ablegen, **Erledigt**.
3. Nutze ihn im Programm als Bearer-Token:
   `curl -H "Authorization: Bearer <token>" https://<api-host>/v1/me` zeigt, wer
   der Token ist, welche Rollen und welche Rechte er hat.

**Rollen ändern oder widerrufen** — In der Tabelle öffnest du die Aktionen einer
Zeile: **Rollen ändern** gilt ab der nächsten Anfrage des Tokens; **Widerrufen**
weist jedes System mit diesem Token ab der nächsten Anfrage ab und lässt sich
nicht rückgängig machen.

## Gut zu wissen

- Behandle einen Token wie ein Passwort: nicht in Chats, Tickets oder Repos.
- Jedes Modul bringt eigene Endpunkte mit; die vollständige Liste liefert
  `/v1/openapi.json`. Schreibende Aufrufe laufen über dieselben Regeln wie die
  Konsole, und das Prüfprotokoll nennt den Token als Handelnden. Bei Endpunkten,
  die es anbieten, probiert `?dryRun=true` einen Aufruf aus, ohne zu speichern.
- Schaltet der Betreiber die Token-API ab, weist die Schnittstelle Aufrufe mit
  einem Token ab; die Tokens bleiben erhalten und gelten wieder, sobald sie an ist.
- Pro Token sind standardmäßig 600 Anfragen pro Minute erlaubt.
- Wird ein Konto zusammengeführt, taucht ein noch aktiver Token des
  geschlossenen Kontos im Bericht auf („Noch aktiv, bitte prüfen“); stelle ihn
  bei Bedarf neu aus.
- Webhooks und OAuth-Anwendungen gibt es nicht; sie sind für später geplant.

## Auf der Demo-Brand ausprobieren

Die Demo-Brand legt keine Tokens an, denn Tokens gehören dem Betreiber und nicht
einer Brand; sie schaltet auch das Modul nicht ein. Als **Brand Admin** siehst du
die Seite deshalb nicht. Bist du **Operator Admin**, öffne **Erweiterungen ›
API-Tokens**, stelle einen Übungs-Token mit kurzer Laufzeit und der kleinsten
nötigen Rolle aus, rufe `/v1/me` ab und widerrufe ihn danach. Sprich das vorher
mit dem Betreiber ab, denn die Seite gilt für die ganze Instanz.

## Weiterlesen

- [Hilfe und FAQ (faq)](faq.md): Fragen lassen sich über die Token-API
  importieren
- [Rollen und Benutzer:innen](../06-rollen-und-benutzer.md)
- Für Entwickler:innen:
  [`app-modules/extensibility/SPEC.md`](../../../../app-modules/extensibility/SPEC.md),
  die [OpenAPI-Beschreibung](../../../api/openapi.json) und warum es die API gibt:
  [ADR-0073](../../../decisions/0073-token-api-for-automation.md)
