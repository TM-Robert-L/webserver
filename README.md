# Webserver – Kinderschutzbund

Alle selbst gebauten Webserver-Projekte, die auf dem QNAP-NAS (Container Station) laufen.

| Ordner | Was ist das? |
|---|---|
| `rundmail/` | Rundmail-System (PHP), Anleitung in `rundmail/app/ANLEITUNG.md` |
| `taetigkeiten/` | Tätigkeitsnachweis / Stundennachweis als Web-App (PHP) |
| `kalender-verein/` | Raum- und Autoplan aus der Nextcloud, Anzeige fürs iPad (Python) |

## Was hier bewusst NICHT drin ist
- **Daten** (`data/`, Datenbanken, Bilder, Anhänge) – die bleiben nur auf dem NAS.
- **Passwörter**: Im Kalender kommt die echte `config.ini` nur aufs NAS. Hier liegt nur
  `config.example.ini` als Vorlage. Rundmail-Passwort über die Umgebungsvariable `RUNDMAIL_PASSWORT`.
- **Pförtner** (Nginx Proxy Manager): enthält SSL-Schlüssel und wird über seine Oberfläche verwaltet.

## Ablauf bei Änderungen
1. Änderung hier im Repository machen (mit Claude oder direkt auf GitHub).
2. Geänderte Dateien auf das NAS nach `/share/Container/<projekt>/` kopieren.
3. Container in der Container Station neu starten, falls nötig.
