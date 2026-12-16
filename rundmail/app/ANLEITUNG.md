# Rundmail – Web-Version

Das ist die Web-Version der Excel-Datei „rundmail“. Sie macht dasselbe wie die Makros, braucht aber kein Outlook und kein Excel mehr und läuft im Browser.

## Was ihr braucht

- Webspace mit **PHP 8.0 oder neuer** (IONOS, Strato, all-inkl., Hetzner usw. – fast jeder Vereins-Webspace kann das)
- Die Zugangsdaten zum Postfach (z. B. tm@dksb-zittau.de) und den **SMTP-Server** eures Mail-Anbieters

## Installation (ca. 10 Minuten)

1. **`config.php` öffnen** und eintragen:
   - `passwort` – das Passwort, mit dem ihr euch im Rundmail-System anmeldet
   - optional `smtp_host`, `smtp_port`, `smtp_secure` – geht auch bequem über die Website (Absender → Mailserver). Steht beim Hoster unter „E-Mail-Einstellungen / Postausgangsserver“.
     Beispiele: IONOS `smtp.ionos.de` / 587 / tls · Strato `smtp.strato.de` / 465 / ssl · all-inkl `w0xxxxxx.kasserver.com` / 587 / tls
2. Den ganzen Ordner per FTP hochladen, z. B. nach `https://eure-seite.de/rundmail/`.
3. Adresse im Browser öffnen und anmelden.
4. Unter **Absender** beim Kürzel TM (und den anderen) auf „Bearbeiten“: Anbieter wählen (z. B. goneo), Benutzer und **Postfach-Passwort** eintragen, speichern, dann **„Verbindung testen“**.
5. Unter **Mailtext → Bilder** das Weihnachtsbild `christ.jpg` hochladen (lag vorher in `C:\Users\…\Desktop\Mail`).
6. Auf **Versand** eine **Testmail** an euch selbst schicken.

Beim ersten Aufruf wird die Datenbank angelegt und mit Text, Anreden, Anhang-Namen, Absendern und Adressen aus der Excel-Datei gefüllt.

## Installation auf der QNAP (Container Station)

Es wird das offizielle Image `php:8.3-apache` verwendet, ohne eigenen Build. Es läuft auf Intel/AMD- und ARM-QNAPs.

1. In **File Station** unter `Container` den Ordner `rundmail` anlegen, darin `app` und `data`:
   `/share/Container/rundmail/app` und `/share/Container/rundmail/data`
2. Den **Inhalt** des Rundmail-Ordners (index.php, lib, assets, docker …) nach `…/rundmail/app` kopieren.
3. **Container Station → Anwendungen → Erstellen**, Name `rundmail`, und den Inhalt von `docker-compose.yml` einfügen.
   Vorher dort eintragen: `RUNDMAIL_PASSWORT`, `SMTP_HOST`, `SMTP_PORT`, `SMTP_SECURE`, ggf. den Port `8085`.
4. **Erstellen** klicken, danach `http://<IP-der-QNAP>:8085` öffnen.
5. Weiter mit Schritt 4 der normalen Installation (Absender-Passwort, Bild, Testmail).

Hinweise:
- Die Einstellungen aus `docker-compose.yml` haben Vorrang vor `config.php`. Die `config.php` muss im Container nicht angepasst werden.
- Alle Daten liegen in `/share/Container/rundmail/data`. Diesen Ordner in die QNAP-Datensicherung (HBS) aufnehmen.
- Wenn ein Reverse Proxy (z. B. der QNAP-eigene, Nginx Proxy Manager oder Traefik) schon andere Container nach außen bringt, kann Rundmail genauso eingehängt werden. Dann am besten nur über https und nicht offen ins Internet stellen.
- Updates: neue Dateien nach `…/rundmail/app` kopieren und den Container neu starten. Die Daten bleiben erhalten.

## Mehrere User

Jeder Absender ist auch ein User mit eigener Adressliste, eigenem Mailtext (Betreff, Anreden, Text, Anhänge), eigenen geplanten Versänden und eigenem Protokoll.

- **Anmelden:** Benutzer = Kürzel (z. B. `TM`), dazu das Login-Passwort des Users.
- **Admin:** Benutzer `admin` (oder leer lassen) mit dem Passwort aus `config.php` / `RUNDMAIL_PASSWORT`. Der Admin sieht alles, wählt oben rechts unter **Liste**, welche Liste er bearbeitet, und verwaltet unter **Absender & User** die Postfächer und Logins. Einzelne User können per Häkchen ebenfalls Admin-Rechte bekommen.
- **User anlegen:** Absender & User → Bearbeiten (oder „+ Neuer Absender / User“) → **Login-Passwort** setzen (mind. 8 Zeichen). Ohne Login-Passwort kann sich der User nicht anmelden. „Login sperren“ entzieht den Zugang wieder.
- **User sehen** nur ihr eigenes Postfach („Mein Postfach“) und ihre eigene Liste. CSV-Import landet immer in der eigenen Liste; dieselbe Adresse darf in mehreren Listen stehen.
- Hat ein User noch keinen eigenen Mailtext gespeichert, sieht er den bisherigen gemeinsamen Text als Vorlage.
- Ein User lässt sich erst löschen, wenn seine Liste leer ist (Adressen → „Liste leeren“).
- **Alle markieren:** Das Häkchen im Kopf der Spalte „Versenden“ schaltet alle sichtbaren Zeilen an oder aus – zusammen mit der Suche z. B. nur alle Adressen aus einem Ort.

## Anrede und Felder aus der Adressliste

In Betreff, Anrede und Mailtext können Felder des Empfängers eingesetzt werden. Auf der Seite **Mailtext** fügen die Knöpfe sie an der Cursor-Position ein:

| Platzhalter | wird ersetzt durch |
|---|---|
| `{Ansprechpartner}` | Spalte „AP“ / Ansprechpartner |
| `{Kunde}` | Spalte „Kunde“ |
| `{Anrede}` | „Herr“ oder „Frau“ (bei „sonstig“ leer) |

**Zusatzfelder aus der CSV:** Jede weitere Spalte einer importierten CSV (z. B. „Vorname“, „Funktion“, „Ort“) wird automatisch ein Feld – mit eigenem Knopf auf der Seite Mailtext, z. B. `{Vorname}`. Felder lassen sich auch von Hand anlegen und entfernen (Seite **Adressen → Felder für Anrede und Text**) und beim Empfänger bearbeiten.

Beim Import erkannte Spaltennamen: Kunde/Firma/Organisation, Anrede (auch „Hr.“/„Fr.“), AP/Ansprechpartner/Nachname, eMail/E-Mail/Email, Versenden, Intervall, Letzte Mail am, Notiz/Bemerkung. Fehlt „Versenden“, werden alle Importierten zum Versand markiert; fehlt „Absender“, gilt der erste Absender.

Beispiele: `Liebe {Vorname},` · `Sehr geehrter Herr {Ansprechpartner},` · `Hallo liebes Team von {Kunde},`

Reihenfolge, wenn Felder fehlen: Anrede für „Herr“/„Frau“ → bei leerem Feld die Anrede für „sonstig“ → ist auch dort ein Feld leer, die **Ersatz-Anrede** (ohne Felder). Die Vorschau lässt sich für jeden Empfänger einzeln anzeigen.

## Zeitgesteuert senden & Protokoll

- **Versand → 3. Zeitgesteuert senden:** Datum/Uhrzeit wählen, oben „Fällige“ oder „Alle markierten“ auswählen, „Versand planen“. Die QNAP verschickt dann selbst – der eigene Rechner muss nicht an sein. Geplante Versände lassen sich bis zum Start abbrechen (und während des Laufs anhalten).
- Verwendet werden Mailtext und Adressen **zum Zeitpunkt des Versands**.
- **Protokoll:** Nach jedem Versand (geplant oder von Hand) bekommt jeder beteiligte Absender eine Mail mit der Liste „gesendet / Fehler“. Abschaltbar mit dem Häkchen unter „2. Rundmail senden“.
- Die Zeitsteuerung läuft im Rundmail-Container (siehe `command:` in `docker-compose.yml`). Solange sie nicht läuft, zeigt die Versand-Seite einen gelben Hinweis.

## So entspricht es der Excel-Datei

| Excel | Web |
|---|---|
| Blatt „Mailtext“ (Betreff, Anreden, Zeile 1–74) | Seite **Mailtext** – ein Textfeld, jede Zeile = eine Zeile in der Mail, mit Live-Vorschau |
| „na“ in einer Zeile | einfach keine Zeile schreiben (alte „na“-Zeilen werden weiterhin übersprungen) |
| HTML-Bausteine (Farbe, Fett, ○, ✓) | Knöpfe über dem Textfeld |
| `<img src=C:\…>` | Bild hochladen → „Einfügen“. Wird beim Versand in die Mail eingebettet |
| Anhänge 1–6 (Dateiauswahl) | Seite **Mailtext → Anhänge** – gehen an **alle** Empfänger |
| Blatt „Adressen“ | Seite **Adressen** – Häkchen „Versenden“ direkt in der Tabelle (die Anhang-Spalten INFO, Spot, Termin 1–3, ZBV entfallen) |
| Outlook-Konto je Absender-Kürzel | Seite **Absender** (E-Mail, Mailserver, Login, Signatur – je Postfach) |
| Outlook-Signatur (`…\Signatures\TM.htm`) | Feld „Signatur“ beim Absender |
| Knopf „Testmail“ | **Versand → Testmail** (an eine beliebige Adresse) und **Vorschau** |
| Makro „mails_senden“ | **Versand → Fällige senden** – setzt „Letzte Mail am“ |
| Makro „mails_senden_alle“ | **Versand → Alle markierten senden** – Datum bleibt unverändert |
| Pause 90 s nach je 20 Mails | genauso (einstellbar in `config.php`) |

**Wann ist jemand „fällig“?** „Versenden“ ist angehakt und
- es gibt noch kein Datum „Letzte Mail“ → sofort, oder
- das Intervall (Tage) seit der letzten Mail ist abgelaufen.
Ist kein Intervall eingetragen, bekommt der Empfänger die Mail nur einmal. (Im Excel-Makro hätte ein leeres Intervall zu einem Fehler geführt.)

Mehrere E-Mail-Adressen pro Empfänger mit Komma trennen.

## Adressen aus Excel übernehmen

Auf **Adressen → CSV exportieren** klicken, die Datei in Excel öffnen, Adressen hineinkopieren, als **CSV (Trennzeichen-getrennt)** speichern und über **CSV importieren** wieder hochladen. Ein „x“ in einer Spalte zählt als angehakt.

## Sicherheit

- Alle Daten (Datenbank, Anhänge, Bilder) liegen im Ordner `data/`. Er wird per `.htaccess` gesperrt, und die Datenbank-Datei hat einen zufälligen Namen.
- Noch sicherer: in `config.php` bei `daten_ordner` einen Ordner **außerhalb** des Web-Verzeichnisses angeben.
- Unbedingt ein eigenes, starkes Passwort in `config.php` setzen und die Seite nur über **https://** aufrufen.
- **Datensicherung:** gelegentlich den Ordner `data/` per FTP herunterladen.

## Hinweise zum Versand

- Während des Versands das Browserfenster offen lassen. „Anhalten“ stoppt nach der aktuellen Mail. Wer schon versendet wurde, ist danach nicht mehr fällig, ihr könnt also einfach später weitermachen.
- Viele Hoster begrenzen die Zahl der Mails pro Stunde. Bei sehr großen Verteilern ggf. `pause_nach` / `pause_sekunden` in `config.php` anpassen.
- Jede Mail (auch Fehler) steht unter **Protokoll**. Bei einer fehlgeschlagenen Mail gibt es dort den Knopf **„Erneut senden“**.
- Verbindungsprobleme zum Mailserver (z. B. „Temporary failure in name resolution“) versucht Rundmail automatisch bis zu 3-mal mit kurzer Pause, bevor es einen Fehler meldet.

Versand über [PHPMailer](https://github.com/PHPMailer/PHPMailer) (LGPL, liegt in `lib/PHPMailer`).
