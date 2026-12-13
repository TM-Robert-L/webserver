#!/usr/bin/env python3
"""
Raumplan-Anzeige fuer Raspberry Pi + Waveshare 7.5" E-Paper (schwarz/weiss, 800x480).

Liest einen Nextcloud-Kalender per CalDAV, filtert die Termine nach Raum
(= Kategorie des Termins) und zeigt eine Wochen- oder Monatsansicht an.

Tasten (an GPIO, gegen GND):
  Raum zurueck / Raum vor / zurueck / vor (Woche bzw. Monat)
  (beide Blaettertasten gleichzeitig gedrueckt -> zurueck zu heute)
  Taste 5: naechster Kalender (z. B. Raumplan -> Autoplan)

Aufruf:
  python3 raumplan.py                     # normaler Betrieb mit Display + Tasten
  python3 raumplan.py --png bild.png      # echte Kalenderdaten holen, nur als Bild speichern
  python3 raumplan.py --demo bild.png     # Beispieldaten, kein Server und kein Display noetig
  Optionen fuer --png/--demo: --kalender 2  --eintrag 2  --woche 2026-11-16  --monat 2026-12  --ansicht monat
"""

import argparse
import calendar
import configparser
import datetime as dt
import hashlib
import logging
import re
import os
import sys
import threading
import time
from zoneinfo import ZoneInfo

from PIL import Image, ImageDraw, ImageFont

HIER = os.path.dirname(os.path.abspath(__file__))
log = logging.getLogger("raumplan")

MONATE = ["Januar", "Februar", "März", "April", "Mai", "Juni", "Juli",
          "August", "September", "Oktober", "November", "Dezember"]
WOCHENTAGE = ["Mo", "Di", "Mi", "Do", "Fr", "Sa", "So"]
WOCHE_TAGE = 6          # Wochenansicht: Mo bis Sa

BREITE, HOEHE = 800, 480


# ---------------------------------------------------------------------------
# Konfiguration
# ---------------------------------------------------------------------------

def _liste(text):
    return [x.strip() for x in (text or "").split(",") if x.strip()]


def _ja(text):
    return text.strip().lower() not in ("nein", "no", "false", "0", "aus")


def _zuordnung(text):
    felder = [f.lower() for f in _liste(text)] or ["kategorie"]
    falsch = [f for f in felder if f not in ("kategorie", "ort", "titel")]
    if falsch:
        sys.exit(f"config.ini: unbekannte zuordnung '{', '.join(falsch)}' (erlaubt: kategorie, ort, titel)")
    return felder


def _nachtruhe_lesen(text):
    """'22-6' -> (22, 6); leer -> None"""
    text = text.strip()
    if not text:
        return None
    try:
        von, bis = (int(x) for x in text.replace(" ", "").split("-"))
        return von % 24, bis % 24
    except ValueError:
        sys.exit(f"config.ini: nachtruhe '{text}' nicht verstanden (Beispiel: nachtruhe = 22-6)")


def _pins_lesen(text):
    """'1234, 5678' -> ['1234', '5678']; alle PINs: nur Ziffern, 4-8 Stellen, gleich lang."""
    pins = _liste(text)
    for p in pins:
        if not p.isdigit() or not 4 <= len(p) <= 8:
            sys.exit(f"config.ini: PIN '{p}' ungültig – nur Ziffern, 4 bis 8 Stellen.")
    if len({len(p) for p in pins}) > 1:
        sys.exit("config.ini: alle PINs müssen gleich viele Stellen haben (z. B. pin = 1234, 5678).")
    return pins


FARBNAMEN = {
    "blau": "#2f6fdf", "dunkelblau": "#1e3a8a", "hellblau": "#38bdf8", "türkis": "#0ea5b7",
    "grün": "#1f9d55", "dunkelgrün": "#166534", "hellgrün": "#65a30d", "gelb": "#ca8a04",
    "orange": "#e08a00", "rot": "#d9364a", "dunkelrot": "#991b1b", "pink": "#db2777",
    "lila": "#8b5cf6", "violett": "#6d28d9", "braun": "#92400e", "grau": "#64748b",
}


def _farben_lesen(text, abschnitt):
    """'Saal: grün, Büro: #2f6fdf' -> {'saal': '#1f9d55', 'büro': '#2f6fdf'}"""
    import re
    farben = {}
    for teil in _liste(text):
        if ":" not in teil:
            sys.exit(f"config.ini [{abschnitt}] farben: '{teil}' – bitte als 'Name: Farbe' schreiben.")
        name, farbe = (x.strip() for x in teil.rsplit(":", 1))
        f = farbe.lower().replace("ue", "ü") if farbe.lower() not in FARBNAMEN else farbe.lower()
        if f in FARBNAMEN:
            farben[name.lower()] = FARBNAMEN[f]
        elif re.fullmatch(r"#[0-9a-fA-F]{6}", farbe):
            farben[name.lower()] = farbe.lower()
        else:
            sys.exit(f"config.ini [{abschnitt}] farben: '{farbe}' unbekannt. Möglich: "
                     + ", ".join(FARBNAMEN) + " oder ein Farbcode wie #2f6fdf")
    return farben


def _bezeichnung_raten(titel):
    t = titel.lower()
    if "auto" in t or "fahrzeug" in t or "fuhrpark" in t:
        return "Auto"
    if "abfall" in t or "müll" in t or "muell" in t or "tonne" in t:
        return "Tonne"
    return "Raum"


def _kalender_liste(cfg):
    """Abschnitte [kalender1], [kalender2] ... ; ohne solche Abschnitte gilt der alte
    Eintrag 'kalender' unter [nextcloud] zusammen mit 'raeume' unter [anzeige]."""
    abschnitte = sorted((s for s in cfg.sections() if s.lower().startswith("kalender")),
                        key=lambda s: int("".join(ch for ch in s if ch.isdigit()) or 0))
    liste = []
    for s in abschnitte:
        name = cfg.get(s, "name")
        # ohne eigenen Titel: Freigabe-Zusatz "(Besitzer)" weglassen, z. B. "Raumplan (Bianca Radisch)" -> "Raumplan"
        kurz = re.sub(r"\s*\([^()]*\)\s*$", "", name).strip() or name
        liste.append({"name": name, "titel": cfg.get(s, "titel", fallback=kurz).strip() or kurz,
                      "eintraege": _liste(cfg.get(s, "eintraege", fallback="")),
                      "kategorie_zeigen": _ja(cfg.get(s, "kategorie_zeigen", fallback="ja")),
                      "zuordnung": _zuordnung(cfg.get(s, "zuordnung", fallback="kategorie")),
                      "bearbeitbar": _ja(cfg.get(s, "bearbeitbar", fallback="ja")),
                      # wie die Eintraege heissen (Raum, Auto, Tonne ...): Formular, Termin-Ansicht, Meldungen
                      "bezeichnung": (cfg.get(s, "bezeichnung", fallback="").strip()
                                      or _bezeichnung_raten(cfg.get(s, "titel", fallback=name))),
                      # nur auf diesen Geraeten anzeigen (Geraetename oder IP); leer = ueberall
                      "nur_fuer": [x.lower() for x in _liste(cfg.get(s, "nur_fuer", fallback=""))],
                      "farben": _farben_lesen(cfg.get(s, "farben", fallback=""), s)})
    if not liste:
        name = cfg.get("nextcloud", "kalender")
        liste.append({"name": name, "titel": name,
                      "eintraege": _liste(cfg.get("anzeige", "raeume", fallback=""))})
    return liste


def lade_config(pfad):
    cfg = configparser.ConfigParser()
    if not cfg.read(pfad, encoding="utf-8"):
        sys.exit(f"Konfigurationsdatei nicht gefunden: {pfad}")
    c = {
        "url": cfg.get("nextcloud", "url"),
        "benutzer": cfg.get("nextcloud", "benutzer"),
        "passwort": cfg.get("nextcloud", "passwort"),
        "kalender_liste": _kalender_liste(cfg),
        "zeitzone": cfg.get("anzeige", "zeitzone", fallback="Europe/Berlin"),
        "zeitformat": cfg.get("anzeige", "zeitformat", fallback="kurz"),
        "ansicht": cfg.get("anzeige", "ansicht", fallback="woche").strip().lower(),
        "aktualisieren_min": cfg.getint("anzeige", "aktualisieren_minuten", fallback=10),
        "zurueck_min": cfg.getint("anzeige", "zurueck_nach_minuten", fallback=10),
        "nachtruhe": _nachtruhe_lesen(cfg.get("anzeige", "nachtruhe", fallback="")),
        "halten_sek": cfg.getfloat("tasten", "halten_sekunden", fallback=5),
        "mail": {
            "aktiv": _ja(cfg.get("mail", "aktiv", fallback="nein")),
            "server": cfg.get("mail", "server", fallback=""),
            "port": cfg.getint("mail", "port", fallback=587),
            "verschluesselung": cfg.get("mail", "verschluesselung", fallback="starttls").strip().lower(),
            "benutzer": cfg.get("mail", "benutzer", fallback=""),
            "passwort": cfg.get("mail", "passwort", fallback=""),
            "absender": cfg.get("mail", "absender", fallback=""),
            "empfaenger": _liste(cfg.get("mail", "empfaenger", fallback="")),
            "nach_minuten": cfg.getint("mail", "nach_minuten", fallback=15),
        },
        "web": {
            "aktiv": _ja(cfg.get("web", "aktiv", fallback="nein")),
            "port": cfg.getint("web", "port", fallback=8080),
            "pin": _pins_lesen(cfg.get("web", "pin", fallback="")),
            "start_stunde": cfg.getint("web", "start_stunde", fallback=7),
            "ende_stunde": cfg.getint("web", "ende_stunde", fallback=21),
            "aktualisieren_sek": max(10, cfg.getint("web", "aktualisieren_sekunden", fallback=30)),
            "suche_zurueck": max(0, cfg.getint("web", "suche_monate_zurueck", fallback=3)),
            "suche_vor": max(1, cfg.getint("web", "suche_monate_voraus", fallback=12)),
            "titel": cfg.get("web", "titel", fallback="Raumplan").strip() or "Raumplan",
        },
        "display": cfg.get("anzeige", "display", fallback="epd7in5_V2"),
        "tasten": {
            "raum_zurueck": cfg.getint("tasten", "raum_zurueck", fallback=5),
            "raum_vor": cfg.getint("tasten", "raum_vor", fallback=6),
            "monat_zurueck": cfg.getint("tasten", "monat_zurueck", fallback=13),
            "monat_vor": cfg.getint("tasten", "monat_vor", fallback=19),
            "kalender": cfg.getint("tasten", "kalender", fallback=26),
        },
    }
    # Geraetenamen fuer die Admin-Uebersicht: [geraete]  192.168.178.45 = iPad Flur
    c["geraete"] = {k.strip(): v.strip() for k, v in cfg.items("geraete")} if cfg.has_section("geraete") else {}
    c["_pfad"] = os.path.abspath(pfad)
    return c


# ---------------------------------------------------------------------------
# Kalender lesen
# ---------------------------------------------------------------------------

class Termin:
    def __init__(self, titel, start, ende, ganztags, kategorien, ort="", uid="", serie=False,
                 erinnerung=False, erinnerung_gemerkt=False):
        self.titel = titel
        self.ort = ort
        self.uid = uid              # fuer Aenderungen ueber die iPad-Seite
        self.serie = serie          # Teil eines Serientermins -> nur anzeigen
        self.erinnerung = erinnerung                    # Termin hat einen Alarm (VALARM)
        self.erinnerung_gemerkt = erinnerung_gemerkt    # ausgeschalteter Alarm ist im Termin gemerkt
        self.start = start          # datetime (lokal) oder date
        self.ende = ende            # datetime (lokal) oder date (exklusiv)
        self.ganztags = ganztags
        self.kategorien = kategorien

    def __repr__(self):
        return f"<Termin {self.titel} {self.start}-{self.ende} {self.kategorien}>"


def _kategorien_aus(comp):
    """CATEGORIES kann einzeln, mehrfach oder komma-getrennt vorkommen."""
    roh = comp.get("CATEGORIES")
    if roh is None:
        return []
    if not isinstance(roh, list):
        roh = [roh]
    namen = []
    for eintrag in roh:
        if hasattr(eintrag, "cats"):
            werte = [str(x) for x in eintrag.cats]
        else:
            text = eintrag.to_ical().decode() if hasattr(eintrag, "to_ical") else str(eintrag)
            werte = text.split(",")
        namen += [w.replace("\\,", ",").strip() for w in werte if w.strip()]
    return namen


_EMOJI = re.compile("[\U0001F000-\U0001FAFF\u2600-\u27BF\uFE0F\u200D\u2B00-\u2BFF]")


def _sauber(text):
    """Emojis entfernen (kann das Display nicht) und Leerzeichen glaetten."""
    return " ".join(_EMOJI.sub("", str(text)).split())


def _kal_name(kal):
    try:
        return kal.get_display_name()
    except AttributeError:
        return kal.name


class KalenderQuelle:
    def __init__(self, c):
        import caldav  # erst hier importieren, damit --demo ohne caldav laeuft
        self.tz = ZoneInfo(c["zeitzone"])
        self.client = caldav.DAVClient(url=c["url"], username=c["benutzer"], password=c["passwort"])
        self._kalender = {}
        self.lock = threading.RLock()   # E-Paper und iPad-Seite teilen sich die Verbindung

    def _hole_kalender(self, name):
        if name not in self._kalender:
            principal = self.client.principal()
            alle = principal.calendars()
            for kal in alle:
                if _kal_name(kal) == name or str(kal.url).rstrip("/").endswith("/" + name):
                    self._kalender[name] = kal
                    break
            else:
                namen = ", ".join(_kal_name(k) or "?" for k in alle)
                raise RuntimeError(f"Kalender '{name}' nicht gefunden. Vorhanden: {namen}")
        return self._kalender[name]

    def termine(self, name, jahr, monat):
        with self.lock:
            return self._termine(name, jahr, monat)

    # --- Schreiben (iPad-Seite) ---------------------------------------------
    def neu(self, name, ical):
        with self.lock:
            return self._hole_kalender(name).save_event(ical)

    def hole(self, name, uid):
        with self.lock:
            return self._hole_kalender(name).event_by_uid(uid)

    def speichere(self, obj):
        with self.lock:
            obj.save()

    def loesche(self, obj):
        with self.lock:
            obj.delete()

    def _termine(self, name, jahr, monat):
        kal = self._hole_kalender(name)
        tz = self.tz
        von = dt.datetime(jahr, monat, 1, tzinfo=tz)
        bis = (von + dt.timedelta(days=32)).replace(day=1)
        objekte = kal.search(start=von, end=bis, event=True, expand=True)
        liste = []
        for obj in objekte:
            for comp in obj.icalendar_instance.walk("VEVENT"):
                start = comp.decoded("DTSTART")
                if "DTEND" in comp:
                    ende = comp.decoded("DTEND")
                elif "DURATION" in comp:
                    ende = start + comp.decoded("DURATION")
                else:
                    ende = start + (dt.timedelta(days=1) if not isinstance(start, dt.datetime) else dt.timedelta(0))
                ganztags = not isinstance(start, dt.datetime)
                if not ganztags:
                    start = start.astimezone(tz) if start.tzinfo else start.replace(tzinfo=tz)
                    ende = ende.astimezone(tz) if ende.tzinfo else ende.replace(tzinfo=tz)
                liste.append(Termin(_sauber(comp.get("SUMMARY", "")) or "(ohne Titel)", start, ende,
                                    ganztags, _kategorien_aus(comp), _sauber(comp.get("LOCATION", "")),
                                    str(comp.get("UID", "")),
                                    "RRULE" in comp or "RECURRENCE-ID" in comp or "RDATE" in comp,
                                    any(sub.name == "VALARM" for sub in comp.subcomponents),
                                    "X-RAUMPLAN-ALARM" in comp))
        return liste


def demo_termine(jahr, monat, tz):
    """Beispieldaten fuer die Vorschau ohne Server."""
    def t(tag, h1, m1, h2, m2, titel, raum):
        return Termin(titel, dt.datetime(jahr, monat, tag, h1, m1, tzinfo=tz),
                      dt.datetime(jahr, monat, tag, h2, m2, tzinfo=tz), False, [raum])
    liste = [
        t(3, 14, 0, 17, 0, "Kinderturnen", "Saal"),
        t(5, 9, 30, 12, 0, "Vorstandssitzung", "Saal"),
        t(5, 13, 0, 16, 0, "Umgang", "Saal"),
        t(5, 17, 0, 19, 0, "Elterncafé", "Saal"),
        t(10, 14, 0, 17, 0, "Kinderturnen", "Saal"),
        t(12, 10, 0, 11, 30, "Beratung", "Saal"),
        t(13, 13, 0, 16, 0, "Umgang", "Saal"),
        t(17, 14, 0, 17, 0, "Kinderturnen", "Saal"),
        t(19, 8, 0, 10, 0, "Frühstückstreff", "Saal"),
        t(19, 10, 30, 12, 0, "Elternkurs", "Saal"),
        t(19, 13, 0, 15, 0, "Umgang", "Saal"),
        t(19, 15, 30, 17, 0, "Hausaufgabenhilfe", "Saal"),
        t(19, 18, 0, 20, 0, "Mitgliederversammlung", "Saal"),
        t(24, 14, 0, 17, 0, "Kinderturnen", "Saal"),
        t(26, 18, 0, 21, 0, "Weihnachtsfeier Planung", "Saal"),
        t(4, 9, 0, 12, 0, "Beratung", "Büro 1"),
    ]
    liste.append(Termin("Renovierung", dt.date(jahr, monat, 27), dt.date(jahr, monat, 30), True, ["Saal"]))
    return liste


# ---------------------------------------------------------------------------
# Termine auf Tage verteilen
# ---------------------------------------------------------------------------

def _zeit(t, format_):
    if format_ == "lang":
        return f"{t.hour:02d}:{t.minute:02d}"
    return f"{t.hour}:{t.minute:02d}" if t.minute else f"{t.hour}"


ALLE_NAMEN = {"alle räume", "alle raeume", "alle"}
OHNE_NAMEN = {"ohne raum", "ohne kategorie"}


def raum_art(raum):
    """"Alle ..." (z. B. "Alle Autos", "Alle Räume") = alle Termine,
    "Ohne ..." (z. B. "Ohne Raum", "Ohne Auto") = Termine ohne Kategorie."""
    n = " ".join((raum or "").lower().split())
    if not n or n in ALLE_NAMEN or n.startswith("alle "):
        return "alle"
    if n in OHNE_NAMEN or n == "ohne" or n.startswith("ohne "):
        return "ohne"
    return "raum"


def passt(tr, eintrag, felder):
    """Gehoert der Termin zu diesem Eintrag (Raum, Auto ...)?
    kategorie: Kategorie ist genau der Eintrag; ort/titel: Eintrag kommt darin vor.
    Gross-/Kleinschreibung ist egal."""
    e = eintrag.strip().lower()
    if "kategorie" in felder and any(k.strip().lower() == e for k in tr.kategorien):
        return True
    if "ort" in felder and e in tr.ort.lower():
        return True
    if "titel" in felder and e in tr.titel.lower():
        return True
    return False


def termine_pro_tag(termine, raum, daten, tz, zeitformat, kategorie_zeigen=True,
                    felder=("kategorie",), alle_eintraege=None):
    """daten: Liste von dt.date -> {datum: [(sortierschluessel, text, zeit, titel), ...]}

    Besondere Namen: "Alle ..." (alle Termine, zugeordneter Eintrag vor dem Titel)
    und "Ohne ..." (Termine, die keinem Eintrag der Liste zugeordnet sind)."""
    tage = {}
    art = raum_art(raum)
    normale = [e for e in (alle_eintraege or []) if raum_art(e) == "raum"]
    for tr in termine:
        treffer = [e for e in normale if passt(tr, e, felder)]
        if art == "ohne":
            if treffer or (not normale and tr.kategorien):
                continue
        elif art == "raum" and not passt(tr, raum, felder):
            continue
        elif art == "alle" and kategorie_zeigen:
            vorne = treffer or (tr.kategorien if not normale else [])
            if vorne:
                tr = Termin(f"{', '.join(vorne)}: {tr.titel}", tr.start, tr.ende, tr.ganztags,
                            tr.kategorien, tr.ort)
        for tag in daten:
            tag_start = dt.datetime(tag.year, tag.month, tag.day, tzinfo=tz)
            tag_ende = tag_start + dt.timedelta(days=1)
            if tr.ganztags:
                d = tag_start.date()
                if tr.start <= d < tr.ende:
                    tage.setdefault(tag, []).append((dt.time(0), tr.titel, "", tr.titel))
                continue
            if tr.ende <= tag_start or tr.start >= tag_ende:
                if not (tr.start == tr.ende and tag_start <= tr.start < tag_ende):
                    continue
            s = max(tr.start, tag_start)
            e = min(tr.ende, tag_ende)
            if s == tag_start and e == tag_ende:
                tage.setdefault(tag, []).append((dt.time(0), tr.titel, "", tr.titel))
                continue
            von = _zeit(s, zeitformat)
            bis = "24" if e == tag_ende else _zeit(e, zeitformat)
            zeit = f"{von}–{bis}" if s != e else von
            tage.setdefault(tag, []).append((s.time(), f"{zeit} {tr.titel}", zeit, tr.titel))
    for tag in tage:
        tage[tag].sort(key=lambda x: x[0])
    return tage


def raeume_ermitteln(eintraege, termine, felder=("kategorie",)):
    if eintraege:
        return eintraege
    gefunden = set()
    if "kategorie" in felder:
        gefunden |= {k for t in termine for k in t.kategorien}
    if "ort" in felder:
        gefunden |= {t.ort for t in termine if t.ort}
    gefunden = sorted(gefunden)
    if not gefunden:
        return ["Alle"]          # Kalender ganz ohne Kategorien (z. B. Abfall): ein Reiter fuer alles
    if any(not any(passt(t, e, felder) for e in gefunden) for t in termine):
        gefunden.append("Ohne Zuordnung")
    return gefunden or ["Alle"]


# ---------------------------------------------------------------------------
# Zeichnen
# ---------------------------------------------------------------------------

def _font(name, groesse):
    for ordner in ("/usr/share/fonts/truetype/dejavu", HIER):
        pfad = os.path.join(ordner, name)
        if os.path.exists(pfad):
            return ImageFont.truetype(pfad, groesse)
    return ImageFont.load_default()


F_TITEL = _font("DejaVuSans-Bold.ttf", 26)
F_MONAT = _font("DejaVuSans.ttf", 22)
F_KLEIN = _font("DejaVuSans.ttf", 12)
F_WTAG = _font("DejaVuSans-Bold.ttf", 13)
F_TAG = _font("DejaVuSans-Bold.ttf", 13)
F_EINTRAG = _font("DejaVuSansCondensed.ttf", 12)


def _kuerzen(draw, text, font, breite):
    if draw.textlength(text, font=font) <= breite:
        return text
    while text and draw.textlength(text + "…", font=font) > breite:
        text = text[:-1]
    return text + "…"


def schwarzweiss(img):
    """Kantengeglaettet zeichnen und dann hart auf schwarz/weiss setzen -> saubere Schrift."""
    return img.point(lambda p: 255 if p > 150 else 0, mode="1")


def zeichne_monat(raum, raum_nr, raum_anzahl, kal_titel, jahr, monat, tage, heute, stand, fehler=None):
    img = Image.new("L", (BREITE, HOEHE), 255)
    d = ImageDraw.Draw(img)

    # Kopfzeile
    kopf_h = 44
    d.text((10, 8), raum or "Alle Räume", font=F_TITEL, fill=0)
    monat_txt = f"{MONATE[monat - 1]} {jahr}"
    mw = d.textlength(monat_txt, font=F_MONAT)
    d.text((BREITE - 10 - mw, 6), monat_txt, font=F_MONAT, fill=0)
    info = f"{kal_titel}  ·  {raum_nr}/{raum_anzahl}  ·  Stand {stand}"
    if fehler:
        info = f"Keine Verbindung – Daten von {stand}"
    iw = d.textlength(info, font=F_KLEIN)
    d.text((BREITE - 10 - iw, 29), info, font=F_KLEIN, fill=0)
    d.line((0, kopf_h, BREITE, kopf_h), fill=0, width=2)

    # Wochentage
    wt_h = 20
    spalte = BREITE / 7
    for i, wt in enumerate(WOCHENTAGE):
        x = i * spalte + spalte / 2 - d.textlength(wt, font=F_WTAG) / 2
        d.text((x, kopf_h + 3), wt, font=F_WTAG, fill=0)
    oben = kopf_h + wt_h
    d.line((0, oben, BREITE, oben), fill=0, width=1)

    # Raster
    wochen = calendar.Calendar(firstweekday=0).monthdayscalendar(jahr, monat)
    zeile_h = (HOEHE - oben) / len(wochen)
    zeilen_abstand = 14
    for w, woche in enumerate(wochen):
        y0 = oben + w * zeile_h
        if w:
            d.line((0, y0, BREITE, y0), fill=0)
        for s, tag in enumerate(woche):
            x0 = s * spalte
            if s:
                d.line((x0, oben, x0, HOEHE), fill=0)
            if not tag:
                # Tage ausserhalb des Monats leicht schraffieren
                w_, h_ = int(spalte) - 1, int(zeile_h) - 1
                muster = Image.new("L", (w_, h_), 255)
                md = ImageDraw.Draw(muster)
                for k in range(-h_, w_, 8):
                    md.line((k, 0, k + h_, h_), fill=0)
                img.paste(muster, (int(x0) + 1, int(y0) + 1))
                continue
            ist_heute = (jahr, monat, tag) == (heute.year, heute.month, heute.day)
            nr = str(tag)
            if ist_heute:
                bw = d.textlength(nr, font=F_TAG) + 8
                d.rectangle((x0 + 2, y0 + 2, x0 + 2 + bw, y0 + 18), fill=0)
                d.text((x0 + 6, y0 + 3), nr, font=F_TAG, fill=255)
                d.rectangle((x0 + 1, y0 + 1, x0 + spalte - 1, y0 + zeile_h - 1), outline=0, width=2)
            else:
                d.text((x0 + 5, y0 + 3), nr, font=F_TAG, fill=0)

            eintraege = [e[1] for e in tage.get(dt.date(jahr, monat, tag), [])]
            platz = int((zeile_h - 21) // zeilen_abstand)
            if len(eintraege) > platz:
                rest = len(eintraege) - (platz - 1)
                eintraege = eintraege[:platz - 1] + [f"+{rest} weitere"]
            for i, text in enumerate(eintraege):
                text = _kuerzen(d, text, F_EINTRAG, spalte - 8)
                d.text((x0 + 4, y0 + 20 + i * zeilen_abstand), text, font=F_EINTRAG, fill=0)
    return schwarzweiss(img)


F_W_DATUM = _font("DejaVuSans-Bold.ttf", 16)
F_W_ZEIT = _font("DejaVuSansCondensed-Bold.ttf", 18)
F_W_TITEL = _font("DejaVuSansCondensed.ttf", 18)
F_W_TITEL_KLEIN = _font("DejaVuSansCondensed.ttf", 15)
F_GROSS = _font("DejaVuSans-Bold.ttf", 44)
F_INFO = _font("DejaVuSans.ttf", 16)
F_INFO_B = _font("DejaVuSans-Bold.ttf", 16)
F_W_INFO = _font("DejaVuSans.ttf", 14)


def _umbrechen_passend(draw, text, breite, max_zeilen):
    """Wie _umbrechen, aber wenn ein Wort nicht in die Spalte passt, erst eine kleinere
    Schrift probieren, bevor das Wort getrennt wird."""
    zu_lang = any(draw.textlength(w, font=F_W_TITEL) > breite for w in text.split())
    if zu_lang and all(draw.textlength(w, font=F_W_TITEL_KLEIN) <= breite for w in text.split()):
        return _umbrechen(draw, text, F_W_TITEL_KLEIN, breite, max_zeilen), F_W_TITEL_KLEIN
    return _umbrechen(draw, text, F_W_TITEL, breite, max_zeilen), F_W_TITEL


def _umbrechen(draw, text, font, breite, max_zeilen):
    woerter = text.split()
    zeilen, aktuell = [], ""
    for w in woerter:
        probe = (aktuell + " " + w).strip()
        if draw.textlength(probe, font=font) <= breite:
            aktuell = probe
            continue
        if aktuell:
            zeilen.append(aktuell)
        aktuell = w
        while draw.textlength(aktuell, font=font) > breite:   # sehr langes Wort
            n = len(aktuell)
            while n > 1 and draw.textlength(aktuell[:n] + "-", font=font) > breite:
                n -= 1
            zeilen.append(aktuell[:n] + "-")
            aktuell = aktuell[n:]
    if aktuell:
        zeilen.append(aktuell)
    if len(zeilen) > max_zeilen:
        zeilen = zeilen[:max_zeilen]
        zeilen[-1] = _kuerzen(draw, zeilen[-1] + " …", font, breite)
    return zeilen or [""]


def zeichne_woche(raum, raum_nr, raum_anzahl, kal_titel, montag, tage, heute, stand, fehler=None,
                  anzahl_tage=WOCHE_TAGE):
    img = Image.new("L", (BREITE, HOEHE), 255)
    d = ImageDraw.Draw(img)
    sonntag = montag + dt.timedelta(days=anzahl_tage - 1)   # letzter angezeigter Tag (Fr oder Sa)

    # Kopfzeile
    kopf_h = 44
    d.text((10, 8), raum or "Alle Räume", font=F_TITEL, fill=0)
    kw = montag.isocalendar()[1]
    if montag.month == sonntag.month:
        zeitraum = f"{montag.day}.–{sonntag.day}. {MONATE[sonntag.month - 1]} {sonntag.year}"
    elif montag.year == sonntag.year:
        zeitraum = f"{montag.day}. {MONATE[montag.month - 1][:3]} – {sonntag.day}. {MONATE[sonntag.month - 1][:3]} {sonntag.year}"
    else:
        zeitraum = f"{montag.strftime('%d.%m.%Y')} – {sonntag.strftime('%d.%m.%Y')}"
    titel = f"KW {kw}  ·  {zeitraum}"
    tw = d.textlength(titel, font=F_MONAT)
    d.text((BREITE - 10 - tw, 6), titel, font=F_MONAT, fill=0)
    info = f"{kal_titel}  ·  {raum_nr}/{raum_anzahl}  ·  Stand {stand}"
    if fehler:
        info = f"Keine Verbindung – Daten von {stand}"
    iw = d.textlength(info, font=F_KLEIN)
    d.text((BREITE - 10 - iw, 29), info, font=F_KLEIN, fill=0)
    d.line((0, kopf_h, BREITE, kopf_h), fill=0, width=2)

    # Spalten
    spalte = BREITE / anzahl_tage
    tag_kopf_h = 26
    oben = kopf_h + tag_kopf_h
    innen = spalte - 10
    for i in range(anzahl_tage):
        datum = montag + dt.timedelta(days=i)
        x0 = i * spalte
        if i:
            d.line((x0, kopf_h, x0, HOEHE), fill=0)
        beschriftung = f"{WOCHENTAGE[i]} {datum.day}.{datum.month}."
        bw = d.textlength(beschriftung, font=F_W_DATUM)
        if datum == heute:
            d.rectangle((x0 + 1, kopf_h + 1, x0 + spalte - 1, oben), fill=0)
            d.text((x0 + spalte / 2 - bw / 2, kopf_h + 4), beschriftung, font=F_W_DATUM, fill=255)
            d.rectangle((x0 + 1, oben, x0 + spalte - 1, HOEHE - 1), outline=0, width=2)
        else:
            d.text((x0 + spalte / 2 - bw / 2, kopf_h + 4), beschriftung, font=F_W_DATUM, fill=0)
        d.line((x0, oben, x0 + spalte, oben), fill=0)

        # Eintraege vorbereiten: jeder Eintrag = Liste von (text, font, invertiert)
        bloecke = []
        for _, _, zeit, titel in tage.get(datum, []):
            if not zeit:   # ganztags
                zeilen, f = _umbrechen_passend(d, titel, innen - 6, 2)
                bloecke.append([(z, f, True) for z in zeilen])
            else:
                zeilen, f = _umbrechen_passend(d, titel, innen, 3)
                bloecke.append([(zeit, F_W_ZEIT, False)] + [(z, f, False) for z in zeilen])

        zeile_h, abstand = 21, 8
        y = oben + 5
        verfuegbar = HOEHE - 4
        for n, block in enumerate(bloecke):
            hoehe = len(block) * zeile_h
            rest = len(bloecke) - n
            braucht_hinweis = rest > 1
            reserve = (zeile_h + 2) if braucht_hinweis else 0
            if y + hoehe + reserve > verfuegbar:
                d.text((x0 + 5, y), f"+{rest} weitere", font=F_W_INFO, fill=0)
                break
            if block[0][2]:   # ganztags: schwarzer Balken
                d.rectangle((x0 + 3, y - 1, x0 + spalte - 3, y + hoehe), fill=0)
            for k, (text, font, inv) in enumerate(block):
                d.text((x0 + (8 if inv else 5), y + k * zeile_h), text, font=font, fill=255 if inv else 0)
            y += hoehe + abstand
            if n < len(bloecke) - 1:
                d.line((x0 + 5, y - abstand / 2 - 1, x0 + spalte - 5, y - abstand / 2 - 1), fill=0)
    return schwarzweiss(img)


# ---------------------------------------------------------------------------
# Display
# ---------------------------------------------------------------------------

class Display:
    def __init__(self, modell):
        try:
            import importlib
            self.mod = importlib.import_module(f"waveshare_epd.{modell}")
        except ImportError as e:
            sys.exit(f"Waveshare-Treiber nicht gefunden ({e}). Siehe ANLEITUNG.md, Schritt 3.")
        self.epd = self.mod.EPD()
        self.lock = threading.Lock()

    def zeige(self, img):
        with self.lock:
            self.epd.init()
            self.epd.display(self.epd.getbuffer(img))
            self.epd.sleep()


# ---------------------------------------------------------------------------
# Hauptprogramm
# ---------------------------------------------------------------------------

def aktueller_montag(heute):
    """Montag der aktuellen Woche; sonntags schon die naechste Woche."""
    montag = heute - dt.timedelta(days=heute.weekday())
    if heute.weekday() == 6:
        montag += dt.timedelta(weeks=1)
    return montag


# Tastennamen (wie in [tasten] der config.ini)
RZ, RV, WZ, WV, KAL = "raum_zurueck", "raum_vor", "monat_zurueck", "monat_vor", "kalender"

TASTEN_HILFE = [
    ("Raum ◀ / ▶", "Raum bzw. Auto wechseln"),
    ("Woche ◀ / ▶", "Woche (Monat) blättern"),
    ("Kalender", "nächster Kalender"),
    ("Woche ◀ + ▶", "zurück zu heute"),
    ("Raum ◀ + ▶", "sofort aktualisieren"),
    ("Kalender + Woche ▶", "Woche ↔ Monat"),
    ("Raum ◀ + Kalender", "diese Info-Seite"),
    ("Raum ◀ + ▶  5 s halten", "Neustart"),
    ("Kalender  5 s halten", "Ausschalten"),
]


def _befehl(*args):
    import subprocess
    try:
        return subprocess.run(args, capture_output=True, text=True, timeout=5).stdout.strip()
    except Exception:
        return ""


def zeichne_meldung(titel, text):
    img = Image.new("1", (BREITE, HOEHE), 1)
    d = ImageDraw.Draw(img)
    tw = d.textlength(titel, font=F_GROSS)
    d.text(((BREITE - tw) / 2, HOEHE / 2 - 60), titel, font=F_GROSS, fill=0)
    for i, zeile in enumerate(text.split("\n")):
        zw = d.textlength(zeile, font=F_INFO)
        d.text(((BREITE - zw) / 2, HOEHE / 2 + 10 + i * 26), zeile, font=F_INFO, fill=0)
    return img


def zeichne_info(zeilen):
    img = Image.new("1", (BREITE, HOEHE), 1)
    d = ImageDraw.Draw(img)
    d.text((10, 8), "Info", font=F_TITEL, fill=0)
    hinweis = "beliebige Taste: zurück"
    d.text((BREITE - 10 - d.textlength(hinweis, font=F_KLEIN), 18), hinweis, font=F_KLEIN, fill=0)
    d.line((0, 44, BREITE, 44), fill=0, width=2)
    d.line((BREITE / 2, 44, BREITE / 2, HOEHE), fill=0)
    y = 56
    for name, wert in zeilen:
        d.text((10, y), name, font=F_INFO_B, fill=0)
        d.text((130, y), _kuerzen(d, str(wert), F_INFO, BREITE / 2 - 140), font=F_INFO, fill=0)
        y += 26
    y = 56
    d.text((BREITE / 2 + 10, y), "Tasten", font=F_INFO_B, fill=0)
    y += 30
    for tasten, was in TASTEN_HILFE:
        d.text((BREITE / 2 + 10, y), tasten, font=F_INFO_B, fill=0)
        d.text((BREITE / 2 + 10, y + 19), was, font=F_INFO, fill=0)
        y += 42
    return img


class TastenSteuerung:
    """Erkennt einzelne Tasten, Kombinationen und langes Halten.

    Eine Geste beginnt mit dem ersten Druck und endet, wenn alle Tasten losgelassen sind.
    Kurze Gesten werden beim Loslassen ausgewertet (dadurch loest eine Kombination nicht
    vorher schon die Einzelaktion aus), lange Gesten nach halten_sek, waehrend noch gehalten wird."""

    def __init__(self, pins, ausloesen, halten_sek=5.0):
        from gpiozero import Button
        self.ausloesen = ausloesen
        self.halten_sek = halten_sek
        self.lock = threading.Lock()
        self.gedrueckt, self.geste = set(), set()
        self.start, self.erledigt = 0.0, False
        self.tasten = {}
        for name, pin in pins.items():
            b = Button(pin, pull_up=True, bounce_time=0.05)
            b.when_pressed = lambda n=name: self._druck(n)
            b.when_released = lambda n=name: self._los(n)
            self.tasten[name] = b
        threading.Thread(target=self._waechter, daemon=True).start()

    def _druck(self, name):
        with self.lock:
            if not self.gedrueckt:
                self.geste, self.start, self.erledigt = set(), time.time(), False
            self.gedrueckt.add(name)
            self.geste.add(name)

    def _los(self, name):
        with self.lock:
            self.gedrueckt.discard(name)
            if self.gedrueckt or self.erledigt or not self.geste:
                return
            geste, self.geste = frozenset(self.geste), set()
        self.ausloesen(geste, False)

    def _waechter(self):
        while True:
            time.sleep(0.1)
            with self.lock:
                bereit = (self.gedrueckt and not self.erledigt and self.gedrueckt == self.geste
                          and time.time() - self.start >= self.halten_sek)
                geste = frozenset(self.geste) if bereit else None
            if geste and self.ausloesen(geste, True):
                with self.lock:
                    self.erledigt = True


class Melder:
    """Schickt eine Mail, wenn die Nextcloud laenger nicht erreichbar ist, und eine zweite,
    wenn sie wieder geht. Kann der Pi selbst gerade keine Mail senden (kein Internet),
    wird es beim naechsten Mal nachgeholt."""

    def __init__(self, c):
        self.m = c.get("mail", {})
        self.tz = ZoneInfo(c.get("zeitzone", "Europe/Berlin"))
        self.lock = threading.Lock()
        self.ausfall_seit = None
        self.letzter_fehler = ""
        self.gemeldet = False
        self.letzter_versuch = 0.0

    @property
    def aktiv(self):
        return bool(self.m.get("aktiv") and self.m.get("server") and self.m.get("empfaenger"))

    def senden(self, betreff, text):
        import smtplib
        import ssl
        from email.message import EmailMessage
        from email.utils import formatdate, make_msgid
        m = self.m
        msg = EmailMessage()
        msg["Subject"] = betreff
        msg["From"] = m["absender"] or m["benutzer"]
        msg["To"] = ", ".join(m["empfaenger"])
        msg["Date"] = formatdate(localtime=True)
        msg["Message-ID"] = make_msgid(domain="raumplan.local")
        msg.set_content(text)
        art = m["verschluesselung"]
        kontext = ssl.create_default_context()
        if art == "ssl":
            server = smtplib.SMTP_SSL(m["server"], m["port"], timeout=20, context=kontext)
        else:
            server = smtplib.SMTP(m["server"], m["port"], timeout=20)
        try:
            if art == "starttls":
                server.starttls(context=kontext)
            if m["benutzer"]:
                server.login(m["benutzer"], m["passwort"])
            server.send_message(msg)
        finally:
            try:
                server.quit()
            except Exception:
                pass

    def _info(self):
        import socket
        ip = ""
        try:
            ip = subprocess_ausgabe(["hostname", "-I"]).split()[0]
        except Exception:
            pass
        return f"Gerät: {socket.gethostname()} ({ip or 'IP unbekannt'})"

    def _im_hintergrund(self, betreff, text, danach):
        def los():
            try:
                self.senden(betreff, text)
                log.info("Mail gesendet: %s", betreff)
                danach(True)
            except Exception as e:
                log.warning("Mail konnte nicht gesendet werden: %s", e)
                danach(False)
        threading.Thread(target=los, daemon=True).start()

    def fehler(self, text):
        if not self.aktiv:
            return
        with self.lock:
            jetzt = time.time()
            if self.ausfall_seit is None:
                self.ausfall_seit, self.gemeldet = jetzt, False
            self.letzter_fehler = text
            faellig = (not self.gemeldet and jetzt - self.ausfall_seit >= self.m["nach_minuten"] * 60
                       and jetzt - self.letzter_versuch >= 300)
            if not faellig:
                return
            self.letzter_versuch = jetzt
            seit = dt.datetime.fromtimestamp(self.ausfall_seit, self.tz)
        betreff = "Raumplan-Anzeige: Nextcloud nicht erreichbar"
        text = (f"Die Raumplan-Anzeige erreicht die Nextcloud seit {seit:%d.%m.%Y %H:%M} Uhr nicht mehr.\n\n"
                f"Letzte Fehlermeldung:\n{text}\n\n"
                f"Das Display zeigt so lange die zuletzt geladenen Termine an.\n"
                f"Sobald die Verbindung wieder steht, kommt eine weitere Mail.\n\n{self._info()}\n")

        def danach(ok):
            if ok:
                with self.lock:
                    self.gemeldet = True
        self._im_hintergrund(betreff, text, danach)

    def ok(self):
        if not self.aktiv:
            return
        with self.lock:
            if self.ausfall_seit is None:
                return
            seit, gemeldet, fehler = self.ausfall_seit, self.gemeldet, self.letzter_fehler
            dauer = time.time() - seit
            self.ausfall_seit, self.gemeldet = None, False
        if not gemeldet and dauer < self.m["nach_minuten"] * 60:
            return                  # kurzer Aussetzer -> keine Mail
        von = dt.datetime.fromtimestamp(seit, self.tz)
        bis = dt.datetime.now(self.tz)
        minuten = int(dauer // 60)
        dauer_text = f"{minuten // 60} Std. {minuten % 60} Min." if minuten >= 60 else f"{minuten} Min."
        betreff = "Raumplan-Anzeige: Nextcloud wieder erreichbar"
        text = (f"Die Nextcloud ist wieder erreichbar.\n\n"
                f"Ausfall: {von:%d.%m. %H:%M} bis {bis:%d.%m. %H:%M} Uhr ({dauer_text})\n"
                + ("" if gemeldet else f"(Die Warnung konnte während des Ausfalls nicht gesendet werden.)\n"
                   f"Letzte Fehlermeldung: {fehler}\n")
                + f"\n{self._info()}\n")
        self._im_hintergrund(betreff, text, lambda ok: None)


def subprocess_ausgabe(args):
    import subprocess
    return subprocess.run(args, capture_output=True, text=True, timeout=5).stdout


class App:
    def __init__(self, c, quelle, display):
        self.c = c
        self.tz = ZoneInfo(c["zeitzone"])
        self.quelle = quelle
        self.display = display
        self.ansicht = c.get("ansicht", "woche")
        self.raum_idx = 0
        self.kal_idx = 0
        self.navigiert = False        # True, sobald jemand von "heute" weggeblaettert hat
        self.letzte_taste = time.time()
        self.info = False
        self.neu_laden = False
        self.letzter_fehler = "–"
        self.melder = Melder(c)
        self.cache = {}           # (kalender, jahr, monat) -> (zeitpunkt, termine, stand)
        self.letzter_hash = None
        self.ereignis = threading.Event()
        self.lock = threading.Lock()
        self._auf_heute()

    # --- fuer die iPad-Seite -----------------------------------------------
    def termine_bereich(self, kal, von, tage, max_alter=None):
        """Termine eines Kalenders fuer 'tage' Tage ab Datum 'von' (aus dem Zwischenspeicher)."""
        daten = [von + dt.timedelta(days=i) for i in range(tage)]
        termine, staende, fehler = [], [], False
        for j, m in sorted({(t.year, t.month) for t in daten}):
            t, st, f = self.daten(kal["name"], j, m, max_alter=max_alter)
            termine += t
            staende.append(st)
            fehler = fehler or f
        return termine, min(staende), fehler

    def neustart(self):
        """config.ini pruefen und das Programm neu starten (z. B. nach Aenderungen an der config.ini).
        Gibt bei einer fehlerhaften config.ini die Fehlermeldung zurueck und startet NICHT neu."""
        try:
            lade_config(self.c["_pfad"])
        except SystemExit as e:
            return str(e)
        threading.Timer(0.8, self._neustart_jetzt).start()
        return None

    def _neustart_jetzt(self):
        log.info("Neustart …")
        logging.shutdown()
        if self.display is None:
            # nur Webseite (z. B. im Container): Programm sofort neu ausfuehren
            os.execv(sys.executable, [sys.executable] + sys.argv)
        # mit E-Paper und Tasten: beenden, systemd startet neu (GPIO wird so sauber freigegeben)
        os._exit(0)

    def nach_aenderung(self, kal_name):
        """Nach Eintragen/Aendern/Loeschen: Zwischenspeicher verwerfen, E-Paper sofort neu zeichnen."""
        for key in [k for k in self.cache if k[0] == kal_name]:
            del self.cache[key]
        self.letzter_hash = None
        self.ereignis.set()

    def _auf_heute(self):
        heute = dt.datetime.now(self.tz).date()
        self.jahr, self.monat = heute.year, heute.month
        self.montag = aktueller_montag(heute)

    # --- Daten -------------------------------------------------------------
    def daten(self, kal_name, jahr, monat, erzwingen=False, max_alter=None):
        """max_alter: wie alt (Sekunden) der Zwischenspeicher sein darf; Standard = E-Paper-Intervall."""
        if max_alter is None:
            max_alter = self.c["aktualisieren_min"] * 60
        key = (kal_name, jahr, monat)
        jetzt = time.time()
        eintrag = self.cache.get(key)
        if eintrag and not erzwingen and jetzt - eintrag[0] < max_alter:
            return eintrag[1], eintrag[2], False
        try:
            termine = self.quelle.termine(kal_name, jahr, monat)
            stand = dt.datetime.now(self.tz).strftime("%d.%m. %H:%M")
            self.cache[key] = (jetzt, termine, stand)
            self.melder.ok()
            return termine, stand, False
        except Exception as e:
            log.warning("Abruf fehlgeschlagen: %s", e)
            self.melder.fehler(str(e))
            self.letzter_fehler = f"{dt.datetime.now(self.tz):%d.%m. %H:%M} {e}"
            if eintrag:
                return eintrag[1], eintrag[2], True
            return [], "–", True

    def bild(self, erzwingen=False):
        with self.lock:
            jahr, monat, montag, idx = self.jahr, self.monat, self.montag, self.raum_idx
            kliste = self.c["kalender_liste"]
            kal = kliste[self.kal_idx % len(kliste)]
            ansicht = self.ansicht
        heute = dt.datetime.now(self.tz).date()
        if ansicht == "monat":
            daten = [dt.date(jahr, monat, t) for t in range(1, calendar.monthrange(jahr, monat)[1] + 1)]
            monate = [(jahr, monat)]
        else:
            daten = [montag + dt.timedelta(days=i) for i in range(WOCHE_TAGE)]
            monate = sorted({(t.year, t.month) for t in daten})
        termine, staende, fehler = [], [], False
        for j, m in monate:
            t, st, f = self.daten(kal["name"], j, m, erzwingen)
            termine += t
            staende.append(st)
            fehler = fehler or f
        stand = min(staende)
        felder = kal.get("zuordnung", ["kategorie"])
        raeume = raeume_ermitteln(kal["eintraege"], termine, felder)
        idx %= len(raeume)
        raum = raeume[idx]
        tage = termine_pro_tag(termine, raum, daten, self.tz, self.c["zeitformat"],
                               kal.get("kategorie_zeigen", True), felder, raeume)
        if ansicht == "monat":
            img = zeichne_monat(raum, idx + 1, len(raeume), kal["titel"], jahr, monat, tage, heute, stand, fehler)
        else:
            # Samstag nur anzeigen, wenn dort etwas eingetragen ist -> sonst breitere Spalten Mo-Fr
            samstag = montag + dt.timedelta(days=5)
            anzahl = 6 if tage.get(samstag) else 5
            img = zeichne_woche(raum, idx + 1, len(raeume), kal["titel"], montag, tage, heute, stand, fehler,
                                anzahl_tage=anzahl)
        # Hash ohne "Stand"-Zeit, damit nicht jede Abfrage ein Neuzeichnen ausloest
        inhalt = repr((kal["name"], ansicht, raum, jahr, monat, montag, sorted(tage.items()), fehler, heute)).encode()
        return img, hashlib.md5(inhalt).hexdigest(), len(raeume)

    def info_bild(self):
        ip = _befehl("hostname", "-I").split()
        wlan = ""
        for zeile in _befehl("nmcli", "-t", "-f", "active,ssid", "dev", "wifi").splitlines():
            if zeile.startswith("yes:"):
                wlan = zeile[4:]
        try:
            sek = float(open("/proc/uptime").read().split()[0])
            laufzeit = f"{int(sek // 86400)} T {int(sek % 86400 // 3600)} Std"
        except Exception:
            laufzeit = "?"
        try:
            temp = f"{int(open('/sys/class/thermal/thermal_zone0/temp').read()) / 1000:.0f} °C"
        except Exception:
            temp = "?"
        staende = [v[2] for v in self.cache.values()]
        kliste = self.c["kalender_liste"]
        zeilen = [
            ("Name", f"{_befehl('hostname') or '?'}.local"),
            ("IP", ", ".join(ip[:2]) or "keine Verbindung"),
            ("WLAN", wlan or "?"),
            ("Abruf", max(staende) if staende else "–"),
            ("Fehler", self.letzter_fehler),
            ("Kalender", ", ".join(k["titel"] for k in kliste)),
            ("Ansicht", self.ansicht),
            ("Laufzeit", laufzeit),
            ("Temperatur", temp),
            ("Jetzt", dt.datetime.now(self.tz).strftime("%d.%m.%Y %H:%M")),
        ]
        return zeichne_info(zeilen)

    def aktualisiere(self, erzwingen_anzeige=False, neu_laden=False):
        if self.info:
            self.display.zeige(self.info_bild())
            self.letzter_hash = None
            return
        img, h, _ = self.bild(neu_laden)
        if erzwingen_anzeige or h != self.letzter_hash:
            log.info("Zeichne Display neu")
            self.display.zeige(img)
            self.letzter_hash = h

    # --- Tasten ------------------------------------------------------------
    def _blaettern(self, schritt):
        if self.ansicht != "monat":
            self.montag += dt.timedelta(weeks=schritt)
        else:
            m = self.monat - 1 + schritt
            self.jahr += m // 12
            self.monat = m % 12 + 1

    def geste(self, tasten, lang):
        """Wird von der TastenSteuerung aufgerufen. Gibt True zurueck, wenn eine lange Geste
        erkannt wurde."""
        if lang:
            if tasten == {KAL}:
                self.beenden("Ausgeschaltet", "Stecker erst ziehen, wenn die grüne LED am Pi aus ist\n"
                             "(ca. 20 Sekunden). Zum Einschalten Stecker wieder einstecken.", "poweroff")
                return True
            if tasten == {RZ, RV}:
                self.beenden("Neustart …", "Die Anzeige ist in etwa 1–2 Minuten wieder da.", "reboot")
                return True
            return False
        log.info("Tasten: %s", "+".join(sorted(tasten)))
        with self.lock:
            self.letzte_taste = time.time()
            if self.info:                       # Info-Seite: jede Taste schliesst sie
                self.info = False
            elif tasten == {RZ}:
                self.raum_idx -= 1
            elif tasten == {RV}:
                self.raum_idx += 1
            elif tasten == {WZ}:
                self._blaettern(-1); self.navigiert = True
            elif tasten == {WV}:
                self._blaettern(+1); self.navigiert = True
            elif tasten == {KAL}:
                self.kal_idx += 1; self.raum_idx = 0
            elif tasten == {WZ, WV}:
                self._auf_heute(); self.navigiert = False
            elif tasten == {RZ, RV}:
                self.neu_laden = True
            elif tasten == {KAL, WV}:
                self.ansicht = "monat" if self.ansicht == "woche" else "woche"
            elif tasten == {RZ, KAL}:
                self.info = True
            else:
                return False
        self.ereignis.set()
        return False

    def beenden(self, titel, text, aktion):
        log.info("%s per Taste", titel)
        self.display.zeige(zeichne_meldung(titel, text))
        ergebnis = __import__("subprocess").run(["sudo", "-n", "systemctl", aktion],
                                                capture_output=True, text=True)
        if ergebnis.returncode != 0:
            log.error("%s nicht moeglich: %s", aktion, ergebnis.stderr.strip())
            self.letzter_fehler = f"{aktion} nicht erlaubt (sudo)"
            self.display.zeige(zeichne_meldung("Nicht möglich", "Dem Benutzer fehlen die Rechte (sudo).\n"
                                               "Details auf der Info-Seite."))
            time.sleep(5)
            self.letzter_hash = None
            self.ereignis.set()

    # --- Hauptschleife -----------------------------------------------------
    def _nachtruhe(self):
        bereich = self.c.get("nachtruhe")
        if not bereich:
            return False
        von, bis = bereich
        h = dt.datetime.now(self.tz).hour
        return (von <= h < bis) if von < bis else (h >= von or h < bis)

    def lauf(self):
        if self.c.get("web", {}).get("aktiv"):
            import webseite
            webseite.starte(self)
        self.steuerung = TastenSteuerung(self.c["tasten"], self.geste, self.c.get("halten_sek", 5))
        self.aktualisiere(erzwingen_anzeige=True)
        letzte_abfrage = time.time()
        intervall = self.c["aktualisieren_min"] * 60
        zurueck = self.c.get("zurueck_min", 10) * 60
        while True:
            gedrueckt = self.ereignis.wait(timeout=30)
            if gedrueckt:
                # kurz warten, falls mehrmals hintereinander gedrueckt wird
                while True:
                    self.ereignis.clear()
                    if not self.ereignis.wait(timeout=0.8):
                        break
                laden, self.neu_laden = self.neu_laden, False
                if laden:
                    letzte_abfrage = time.time()
                self.aktualisiere(erzwingen_anzeige=True, neu_laden=laden)
                continue
            with self.lock:
                still = time.time() - self.letzte_taste
                # nach einer Weile ohne Tastendruck zurueck zur Startansicht
                if zurueck and still >= zurueck and (self.navigiert or self.raum_idx or self.kal_idx
                                                    or self.info or self.ansicht != self.c.get("ansicht", "woche")):
                    log.info("Keine Taste seit %d Min. -> zurueck zur Startansicht", still // 60)
                    self.navigiert, self.info = False, False
                    self.raum_idx = self.kal_idx = 0
                    self.ansicht = self.c.get("ansicht", "woche")
                # ohne Blaettern folgt die Anzeige immer der aktuellen Woche (auch ueber Wochenwechsel)
                if not self.navigiert:
                    self._auf_heute()
            if self.info:
                continue
            if time.time() - letzte_abfrage >= intervall and not self._nachtruhe():
                letzte_abfrage = time.time()
                self.aktualisiere(neu_laden=True)
            else:
                self.aktualisiere()   # z. B. Tageswechsel -> heute-Markierung


class DemoQuelle:
    def __init__(self, tz):
        self.tz = tz

    def termine(self, name, jahr, monat):
        if name == "Autoplan":
            tz = self.tz
            def t(tag, h1, h2, titel, auto):
                return Termin(titel, dt.datetime(jahr, monat, tag, h1, tzinfo=tz),
                              dt.datetime(jahr, monat, tag, h2, tzinfo=tz), False, [auto])
            return [t(3, 8, 12, "Hausbesuche", "VW Bus"), t(5, 13, 18, "Einkauf Tafel", "VW Bus"),
                    t(17, 9, 15, "Fahrt Jugendamt", "Caddy"), t(19, 7, 17, "Ausflug Kita", "VW Bus"),
                    Termin("Werkstatt", dt.date(jahr, monat, 20), dt.date(jahr, monat, 21), True, ["Caddy"])]
        return demo_termine(jahr, monat, self.tz)


def kategorien_pruefen(c, quelle, config_pfad, uebernehmen):
    """Kategorien aller Kalender sammeln, mit der config.ini vergleichen und auf Wunsch ergaenzen."""
    import collections
    import re
    heute = dt.date.today()
    monate = []
    for i in range(-12, 13):
        m = heute.month - 1 + i
        monate.append((heute.year + m // 12, m % 12 + 1))
    with open(config_pfad, encoding="utf-8") as f:
        text = f.read()
    hat_abschnitte = re.search(r"^\[kalender\d+\]", text, re.M | re.I) is not None
    neue_listen = {}
    for nr, kal in enumerate(c["kalender_liste"], 1):
        zaehler = collections.Counter()
        schreibweisen = collections.defaultdict(collections.Counter)
        print(f"\n{kal['titel']}  (Kalender „{kal['name']}“) – lese 25 Monate …", flush=True)
        try:
            for j, m in monate:
                for t in quelle.termine(kal["name"], j, m):
                    for k in t.kategorien:
                        zaehler[k.lower()] += 1
                        schreibweisen[k.lower()][k] += 1
        except Exception as e:
            print(f"  Fehler beim Lesen: {e}")
            continue
        vorhanden = {e.lower() for e in kal["eintraege"]}
        if not zaehler:
            print("  keine Kategorien gefunden")
            continue
        fehlend = []
        for k, anzahl in zaehler.most_common():
            # haeufigste Schreibweise; bei Gleichstand die mit Grossbuchstaben
            name = max(schreibweisen[k].items(), key=lambda x: (x[1], x[0] != x[0].lower()))[0]
            drin = k in vorhanden
            print(f"  {'✓' if drin else '+'} {name:<35} {anzahl:>4} {'Termin' if anzahl == 1 else 'Termine'}")
            if not drin:
                fehlend.append(name)
        if not fehlend:
            print("  → alle Kategorien stehen schon in der config.ini")
            continue
        print(f"  → fehlen in der config.ini: {', '.join(fehlend)}")
        normale = [e for e in kal["eintraege"] if raum_art(e) == "raum"]
        besondere = [e for e in kal["eintraege"] if raum_art(e) != "raum"]
        neue_listen[nr] = normale + fehlend + besondere

    if not neue_listen:
        return
    if not uebernehmen:
        print("\nZum Eintragen denselben Befehl mit --uebernehmen ausführen.")
        return
    if not hat_abschnitte:
        print("\nDie config.ini hat noch keine [kalender1]-Abschnitte – bitte die Liste von Hand eintragen.")
        return
    zeilen = text.splitlines(keepends=True)
    for nr, liste in neue_listen.items():
        neue_zeile = f"eintraege = {', '.join(liste)}\n"
        start = next((i for i, z in enumerate(zeilen) if z.strip().lower() == f"[kalender{nr}]"), None)
        if start is None:
            print(f"[kalender{nr}] nicht gefunden – übersprungen")
            continue
        ende = next((i for i in range(start + 1, len(zeilen)) if zeilen[i].lstrip().startswith("[")), len(zeilen))
        treffer = next((i for i in range(start + 1, ende) if re.match(r"\s*eintraege\s*=", zeilen[i], re.I)), None)
        if treffer is not None:
            zeilen[treffer] = neue_zeile
        else:
            name_zeile = next((i for i in range(start + 1, ende) if re.match(r"\s*name\s*=", zeilen[i], re.I)), start)
            zeilen.insert(name_zeile + 1, neue_zeile)
    sicherung = config_pfad + ".bak"
    with open(sicherung, "w", encoding="utf-8") as f:
        f.write(text)
    with open(config_pfad, "w", encoding="utf-8") as f:
        f.write("".join(zeilen))
    print(f"\nconfig.ini ergänzt (Sicherung: {sicherung}).")
    print("Bitte prüfen (z. B. Kategorien, die keine Räume sind, wieder entfernen) und dann:")
    print("  sudo systemctl restart raumplan")


def protokoll_datei_einrichten(c):
    """Protokoll zusaetzlich als Datei protokoll.log neben die config.ini schreiben
    (max. 1 MB, 3 alte Dateien werden aufgehoben)."""
    from logging.handlers import RotatingFileHandler
    pfad = os.path.join(os.path.dirname(c["_pfad"]), "protokoll.log")
    try:
        h = RotatingFileHandler(pfad, maxBytes=1_000_000, backupCount=3, encoding="utf-8")
    except OSError as e:
        log.warning("Protokolldatei nicht möglich: %s", e)
        return
    h.setFormatter(logging.Formatter("%(asctime)s %(message)s"))
    h.addFilter(lambda rec: not (rec.name.startswith("caldav") and rec.levelno < logging.ERROR))
    logging.getLogger().addHandler(h)
    c["_protokoll"] = pfad


def main():
    ap = argparse.ArgumentParser(description="Raumplan auf E-Paper anzeigen")
    ap.add_argument("--config", default=os.path.join(HIER, "config.ini"))
    ap.add_argument("--png", metavar="DATEI", help="echte Daten holen und nur als Bild speichern")
    ap.add_argument("--demo", metavar="DATEI", help="Beispieldaten als Bild speichern (ohne Server)")
    ap.add_argument("--eintrag", "--raum", dest="raum", type=int, default=1,
                    help="Nummer des Eintrags (Raum, Auto ...) fuer --png/--demo")
    ap.add_argument("--kalender", type=int, default=1, help="Kalender-Nummer fuer --png/--demo")
    ap.add_argument("--monat", help="Monat fuer --png/--demo, z. B. 2026-11")
    ap.add_argument("--woche", help="ein Tag der Woche fuer --png/--demo, z. B. 2026-11-16")
    ap.add_argument("--ansicht", choices=["woche", "monat"], help="Ansicht fuer --png/--demo")
    ap.add_argument("--testmail", action="store_true", help="Test-Mail mit den Einstellungen aus [mail] senden")
    ap.add_argument("--kategorien", action="store_true",
                    help="alle Kategorien der Kalender auflisten (12 Monate zurueck und voraus)")
    ap.add_argument("--uebernehmen", action="store_true",
                    help="mit --kategorien: fehlende Kategorien in die config.ini eintragen")
    ap.add_argument("--nur-web", action="store_true",
                    help="nur die iPad-Seite starten (ohne E-Paper und Tasten), z. B. zum Testen")
    args = ap.parse_args()
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(message)s")
    # caldav meldet harmlose Outlook-Eigenheiten als Warnung und setzt seine Log-Stufe selbst
    # zurueck; deshalb hier per Filter alles unter "Fehler" von caldav ausblenden.
    for h in logging.getLogger().handlers:
        h.addFilter(lambda rec: not (rec.name.startswith("caldav") and rec.levelno < logging.ERROR))

    if args.demo:
        c = {"zeitzone": "Europe/Berlin", "zeitformat": "kurz", "aktualisieren_min": 10,
             "kalender_liste": [{"name": "Raumplan", "titel": "Raumplan", "eintraege": []},
                                {"name": "Autoplan", "titel": "Autoplan", "eintraege": []}],
             "ansicht": "woche"}
        quelle = DemoQuelle(ZoneInfo("Europe/Berlin"))
    else:
        c = lade_config(args.config)
        protokoll_datei_einrichten(c)
        quelle = KalenderQuelle(c)

    if args.demo or args.png:
        app = App(c, quelle, display=None)
        if args.ansicht:
            app.ansicht = args.ansicht
        if args.monat:
            app.jahr, app.monat = map(int, args.monat.split("-")[:2])
            if not args.ansicht:
                app.ansicht = "monat"
        if args.woche:
            tag = dt.date.fromisoformat(args.woche)
            app.montag = tag - dt.timedelta(days=tag.weekday())
        app.raum_idx = args.raum - 1
        app.kal_idx = args.kalender - 1
        img, _, anzahl = app.bild()
        ziel = args.demo or args.png
        img.save(ziel)
        print(f"Bild gespeichert: {ziel}  ({anzahl} Einträge gefunden)")
        return

    if args.testmail:
        melder = Melder(c)
        if not melder.aktiv:
            sys.exit("In der config.ini fehlt [mail] mit aktiv = ja, server und empfaenger.")
        try:
            melder.senden("Raumplan-Anzeige: Test-Mail",
                          f"Diese Test-Mail kommt von der Raumplan-Anzeige.\n"
                          f"Wenn du sie liest, funktionieren die Mail-Einstellungen.\n\n{melder._info()}\n")
            print("Test-Mail gesendet an:", ", ".join(c["mail"]["empfaenger"]))
        except Exception as e:
            sys.exit(f"Test-Mail fehlgeschlagen: {e}")
        return

    if args.kategorien:
        kategorien_pruefen(c, quelle, args.config, args.uebernehmen)
        return

    if args.nur_web:
        import webseite
        app = App(c, quelle, display=None)
        webseite.starte(app, blockierend=True)
        return

    app = App(c, quelle, Display(c["display"]))
    try:
        app.lauf()
    except KeyboardInterrupt:
        pass


if __name__ == "__main__":
    main()
