# Mail

Konventix verschickt Bestätigungen, Tickets, Rechnungen und Benachrichtigungen
per Mail. Die Einstellungen gelten je Brand: **Nachrichten ›
Mail-Einstellungen** (`/admin/mail-settings`), für die in der Konsole
ausgewählte Brand.

## Versandweg

Ohne weitere Angaben sendet die Brand über den Mailserver, der für die ganze
Instanz konfiguriert ist (Helm-Values bzw. `MAIL_*`). Soll eine Brand über
ihren eigenen Server senden, setze **Über den eigenen SMTP-Server dieser Brand
senden** und trage Host, Port, Benutzername, Passwort und das Verfahren ein
(„Automatisch“, `smtp` mit STARTTLS oder `smtps` mit TLS). Das Passwort wird
verschlüsselt gespeichert.

## Absender

Unter **Absender** legst du Absendername, Absenderadresse und optional eine
Antwortadresse fest. Die Absenderadresse muss zur Domain passen, für die der
Mailserver senden darf (SPF/DKIM), sonst landen Mails im Spam.

## Sendekontingent

Das **Sendekontingent** begrenzt Mails pro Stunde und pro Tag und reserviert
einen Anteil für Massenversand, damit ein Newsletter keine Ticketmails
blockiert. Leer gelassen gilt der Standard der Instanz. Läuft das Kontingent
voll, warten Mails, statt verloren zu gehen; dringende Mails hält das
Kontingent nie zurück. Brands ohne eigenen SMTP-Server teilen sich ein
gemeinsames Kontingent.

## Testen

Mit **Testmail an mich senden** schickst du dir eine Mail mit genau diesen
Einstellungen. Prüfe Absender, Darstellung und ob sie im Posteingang (nicht
im Spam) ankommt.

Die Texte der Mails passt du unter **Nachrichten › Nachrichtenvorlagen** an;
verschickte Nachrichten findest du unter **Nachrichten**.

Weiter mit [Zahlungen](05-zahlungen.md).
