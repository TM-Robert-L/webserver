"""
iPad-Seite fuer die Raumplan-Anzeige.

Ein kleiner Webserver (nur Python-Standardbibliothek) laeuft im selben Programm wie das
E-Paper. Er zeigt die Wochen-Ansicht pro Raum und erlaubt mit PIN das Eintragen, Aendern
und Loeschen einzelner Termine. Serientermine werden nur angezeigt.

Die Nextcloud selbst sieht das iPad nie: Alle Zugriffe laufen ueber den Pi.
"""

import datetime as dt
import json
import logging
import os
import threading
import time
import uuid
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, urlparse

import raumplan as rp

log = logging.getLogger("raumplan.web")
HIER = os.path.dirname(os.path.abspath(__file__))
TAGE = 7                      # pro Abruf eine ganze Woche Mo-So


class Fehler(Exception):
    def __init__(self, status, text, **daten):
        super().__init__(text)
        self.status, self.text, self.daten = status, text, daten


# ---------------------------------------------------------------------------
# Hilfen
# ---------------------------------------------------------------------------

def _normale(eintraege):
    return [e for e in eintraege if rp.raum_art(e) == "raum"]


def _abschnitte(tr, tage, tz):
    """Termin in Tagesstuecke zerlegen: [{tag, von, bis, ganztags}] (von/bis in Minuten)."""
    stuecke = []
    for tag in tage:
        if tr.ganztags:
            if tr.start <= tag < tr.ende:
                stuecke.append({"tag": tag.isoformat(), "ganztags": True})
            continue
        t0 = dt.datetime.combine(tag, dt.time(0), tz)
        t1 = t0 + dt.timedelta(days=1)
        s, e = max(tr.start, t0), min(tr.ende, t1)
        if e < s or (e == s and not (tr.start == tr.ende and t0 <= tr.start < t1)):
            continue
        if s == t0 and e == t1:
            stuecke.append({"tag": tag.isoformat(), "ganztags": True})
        else:
            von = int((s - t0).total_seconds() // 60)
            bis = int((e - t0).total_seconds() // 60)
            stuecke.append({"tag": tag.isoformat(), "ganztags": False, "von": von, "bis": max(bis, von + 15)})
    return stuecke


def _termin_json(tr, tage, tz, normale, felder):
    if tr.ganztags:
        datum, bis_datum = tr.start, tr.ende - dt.timedelta(days=1)
        von = bis = ""
    else:
        datum, bis_datum = tr.start.date(), tr.ende.date()
        von, bis = tr.start.strftime("%H:%M"), tr.ende.strftime("%H:%M")
    return {
        "uid": tr.uid, "titel": tr.titel, "ort": tr.ort, "kategorien": tr.kategorien,
        "serie": tr.serie, "ganztags": tr.ganztags,
        "erinnerung": tr.erinnerung, "erinnerung_gemerkt": tr.erinnerung_gemerkt,
        "datum": datum.isoformat(), "bis_datum": bis_datum.isoformat(), "von": von, "bis": bis,
        "zu": [e for e in normale if rp.passt(tr, e, felder)],
        "stuecke": _abschnitte(tr, tage, tz),
    }


# Zeitzonen-Block fuer Europe/Berlin in der kompakten Form, wie ihn auch Nextcloud und Outlook
# schreiben. (Die automatisch erzeugte Langform mit hunderten RDATE-Werten koennen manche
# Bibliotheksversionen nicht lesen -> Speichern schlug fehl.)
_VTZ_BERLIN = """BEGIN:VCALENDAR
BEGIN:VTIMEZONE
TZID:Europe/Berlin
BEGIN:DAYLIGHT
TZOFFSETFROM:+0100
TZOFFSETTO:+0200
TZNAME:CEST
DTSTART:19700329T020000
RRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU
END:DAYLIGHT
BEGIN:STANDARD
TZOFFSETFROM:+0200
TZOFFSETTO:+0100
TZNAME:CET
DTSTART:19701025T030000
RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU
END:STANDARD
END:VTIMEZONE
END:VCALENDAR
"""


def _zeitzone_ergaenzen(cal, tz):
    """Fehlenden VTIMEZONE-Block fuer die verwendete Zeitzone ergaenzen."""
    import icalendar
    vorhanden = {str(c.get("TZID")) for c in cal.walk("VTIMEZONE")}
    name = getattr(tz, "key", str(tz))
    if name in vorhanden:
        return
    if name == "Europe/Berlin":
        vtz = icalendar.Calendar.from_ical(_VTZ_BERLIN.replace("\n", "\r\n")).walk("VTIMEZONE")[0]
        cal.subcomponents.insert(0, vtz)
    elif hasattr(cal, "add_missing_timezones"):
        cal.add_missing_timezones()


def _ueberschneidung(a_start, a_ende, b):
    """Ueberschneiden sich [a_start, a_ende) und Termin b? Ganztags zaehlt der ganze Tag."""
    if b.ganztags:
        tz = a_start.tzinfo
        b_s = dt.datetime.combine(b.start, dt.time(0), tz)
        b_e = dt.datetime.combine(b.ende, dt.time(0), tz)
    else:
        b_s, b_e = b.start, b.ende
    return a_start < b_e and b_s < a_ende


# ---------------------------------------------------------------------------
# Logik
# ---------------------------------------------------------------------------

class Seite:
    def __init__(self, app):
        self.app = app
        self.c = app.c
        self.tz = app.tz
        self.web = self.c["web"]
        # etwas kuerzer als der Abfragetakt der Seite -> jede Abfrage holt frische Daten
        self.frisch = max(5, self.web.get("aktualisieren_sek", 30) - 2)
        self.fehlversuche = []          # Zeitpunkte falscher PIN-Eingaben
        self.besucher = {}              # (ip, geraet) -> was dieses Geraet gerade anzeigt
        self.ctx = threading.local()    # wer stellt gerade die Anfrage (ip, geraet)
        self.lock = threading.Lock()

    # --- Lesen -------------------------------------------------------------
    def sichtbar(self, kal):
        """Darf das anfragende Geraet diesen Kalender sehen? (Einstellung nur_fuer)"""
        erlaubt = kal.get("nur_fuer") or []
        if not erlaubt:
            return True
        ip = getattr(self.ctx, "ip", "")
        geraet = getattr(self.ctx, "geraet", "") or ""
        namen = {ip.lower(), geraet.strip().lower(), self.geraet_name(ip, geraet).lower()}
        return bool(namen & set(erlaubt))

    def kalender(self, nr):
        liste = self.c["kalender_liste"]
        try:
            kal = liste[int(nr)]
        except (ValueError, IndexError, TypeError):
            raise Fehler(400, "Unbekannter Kalender")
        if not self.sichtbar(kal):
            raise Fehler(404, "Unbekannter Kalender")
        return kal

    def start(self):
        heute = dt.datetime.now(self.tz).date()
        return {
            "kalender": [{"nr": i, "titel": k["titel"], "bearbeitbar": k.get("bearbeitbar", True),
                          "bezeichnung": k.get("bezeichnung", "Raum")}
                         for i, k in enumerate(self.c["kalender_liste"]) if self.sichtbar(k)],
            "heute": heute.isoformat(),
            "montag": rp.aktueller_montag(heute).isoformat(),
            "start_stunde": self.web["start_stunde"],
            "ende_stunde": self.web["ende_stunde"],
            "zurueck_min": self.c.get("zurueck_min", 10),
            "nachtruhe": self.c.get("nachtruhe"),
            "pin_noetig": bool(self.web["pin"]),
            "pin_laenge": len(self.web["pin"][0]) if self.web["pin"] else 4,
            "aktualisieren_sek": self.web["aktualisieren_sek"],
        }

    def suche(self, kal_nr, text):
        """Termine eines Kalenders nach Woertern in Titel, Ort und Kategorie durchsuchen."""
        kal = self.kalender(kal_nr)
        woerter = [w for w in " ".join(str(text or "").lower().split()).split(" ") if w]
        if not woerter or len(" ".join(woerter)) < 2:
            raise Fehler(400, "Bitte mindestens 2 Zeichen eingeben.")
        heute = dt.datetime.now(self.tz).date()
        zurueck, vor = self.web.get("suche_zurueck", 3), self.web.get("suche_vor", 12)
        monate = []
        for i in range(-zurueck, vor + 1):
            m = heute.month - 1 + i
            monate.append((heute.year + m // 12, m % 12 + 1))
        termine, gesehen = [], set()
        for j, m in monate:
            liste, _, _ = self.app.daten(kal["name"], j, m)
            for tr in liste:
                schluessel = (tr.uid, str(tr.start))
                if schluessel not in gesehen:
                    gesehen.add(schluessel)
                    termine.append(tr)
        felder = kal.get("zuordnung", ["kategorie"])
        normale = _normale(rp.raeume_ermitteln(kal["eintraege"], termine, felder))
        treffer = []
        for tr in termine:
            heuhaufen = " ".join([tr.titel, tr.ort] + tr.kategorien).lower()
            if all(w in heuhaufen for w in woerter):
                treffer.append(tr)
        treffer.sort(key=lambda t: (t.start if isinstance(t.start, dt.datetime)
                                    else dt.datetime.combine(t.start, dt.time(0), self.tz)))
        gekuerzt = len(treffer) > 300
        erster = dt.date(*monate[0], 1)
        letzter = (dt.date(*monate[-1], 28) + dt.timedelta(days=4)).replace(day=1) - dt.timedelta(days=1)
        return {
            "treffer": [_termin_json(t, [], self.tz, normale, felder) for t in treffer[:300]],
            "anzahl": len(treffer), "gekuerzt": gekuerzt,
            "von": erster.isoformat(), "bis": letzter.isoformat(), "heute": heute.isoformat(),
        }

    def woche(self, kal_nr, montag_text):
        kal = self.kalender(kal_nr)
        try:
            tag = dt.date.fromisoformat(montag_text)
        except (TypeError, ValueError):
            raise Fehler(400, "Ungültiges Datum")
        montag = tag - dt.timedelta(days=tag.weekday())
        tage = [montag + dt.timedelta(days=i) for i in range(TAGE)]
        termine, stand, fehler = self.app.termine_bereich(kal, montag, TAGE, max_alter=self.frisch)
        felder = kal.get("zuordnung", ["kategorie"])
        eintraege = rp.raeume_ermitteln(kal["eintraege"], termine, felder)
        normale = _normale(eintraege)
        liste = []
        for tr in termine:
            j = _termin_json(tr, tage, self.tz, normale, felder)
            if j["stuecke"]:
                liste.append(j)
        liste.sort(key=lambda j: (j["datum"], not j["ganztags"], j["von"]))
        return {
            "montag": montag.isoformat(),
            "heute": dt.datetime.now(self.tz).date().isoformat(),
            "eintraege": eintraege,
            "normale": normale,
            "farben": {e: kal.get("farben", {})[e.lower()] for e in normale if e.lower() in kal.get("farben", {})},
            "bearbeitbar": kal.get("bearbeitbar", True),
            "termine": liste,
            "stand": stand,
            "fehler": fehler,
        }

    # --- PIN ---------------------------------------------------------------
    def pruefe_pin(self, pin):
        """Gibt die Nummer der passenden PIN zurueck (1, 2, ...); ohne PIN-Schutz 0."""
        import hmac
        pins = self.web["pin"]
        if not pins:
            return 0
        with self.lock:
            jetzt = time.time()
            self.fehlversuche = [t for t in self.fehlversuche if jetzt - t < 300]
            if len(self.fehlversuche) >= 10:
                raise Fehler(429, "Zu viele falsche PINs – bitte 5 Minuten warten.")
        eingabe = str(pin or "").encode()
        for nr, richtig in enumerate(pins, 1):
            if hmac.compare_digest(eingabe, richtig.encode()):
                return nr
        with self.lock:
            self.fehlversuche.append(time.time())
        time.sleep(1.5)          # bremst Durchprobieren
        raise Fehler(403, "PIN falsch")

    # --- Schreiben ---------------------------------------------------------
    def _zeiten(self, d):
        try:
            datum = dt.date.fromisoformat(d.get("datum", ""))
            bis_datum = dt.date.fromisoformat(d.get("bis_datum") or d["datum"])
        except (KeyError, ValueError):
            raise Fehler(400, "Bitte ein gültiges Datum wählen.")
        if d.get("ganztags"):
            if bis_datum < datum:
                raise Fehler(400, "Das Enddatum liegt vor dem Startdatum.")
            return datum, bis_datum + dt.timedelta(days=1), True
        try:
            von = dt.time.fromisoformat(d.get("von", ""))
            bis = dt.time.fromisoformat(d.get("bis", ""))
        except ValueError:
            raise Fehler(400, "Bitte Beginn und Ende angeben.")
        start = dt.datetime.combine(datum, von, self.tz)
        ende = dt.datetime.combine(bis_datum, bis, self.tz)
        if ende <= start:
            raise Fehler(400, "Das Ende muss nach dem Beginn liegen.")
        if ende - start > dt.timedelta(days=31):
            raise Fehler(400, "Termine über mehr als einen Monat bitte in der Nextcloud anlegen.")
        return start, ende, False

    def _konflikte(self, kal, raum, start, ende, ganztags, eigene_uid):
        if not raum:
            return []
        if ganztags:
            start = dt.datetime.combine(start, dt.time(0), self.tz)
            ende = dt.datetime.combine(ende, dt.time(0), self.tz)
        von = start.date()
        tage = (ende.date() - von).days + 1
        termine, _, _ = self.app.termine_bereich(kal, von, tage, max_alter=self.frisch)
        felder = kal.get("zuordnung", ["kategorie"])
        treffer = []
        for tr in termine:
            if tr.uid and tr.uid == eigene_uid:
                continue
            if rp.passt(tr, raum, felder) and _ueberschneidung(start, ende, tr):
                zeit = "ganztägig" if tr.ganztags else f"{tr.start:%d.%m. %H:%M}–{tr.ende:%H:%M}"
                treffer.append(f"{zeit} {tr.titel}")
        return treffer

    def _raum_setzen(self, comp, kal, raum, normale):
        """Raum so speichern, wie der Kalender ihn zuordnet (Kategorie, Ort oder Titel)."""
        felder = kal.get("zuordnung", ["kategorie"])
        if not raum:
            return
        if "kategorie" in felder:
            alte = rp._kategorien_aus(comp)
            bleiben = [k for k in alte if k.strip().lower() not in {n.lower() for n in normale}]
            comp.pop("CATEGORIES", None)
            comp.add("CATEGORIES", bleiben + [raum])
        elif "ort" in felder:
            comp.pop("LOCATION", None)
            comp.add("LOCATION", raum)
        elif "titel" in felder:
            titel = str(comp.get("SUMMARY", ""))
            if raum.lower() not in titel.lower():
                comp.pop("SUMMARY", None)
                comp.add("SUMMARY", f"{raum}: {titel}")

    # --- Geraete / Admin -------------------------------------------------------
    def geraet_name(self, ip, angabe=""):
        angabe = " ".join(str(angabe or "").split())[:40]
        return angabe or self.c.get("geraete", {}).get(ip) or ip

    def besuch(self, ip, geraet, kal_nr, raum, browser):
        try:
            kal_titel = self.kalender(kal_nr)["titel"]
        except Fehler:
            kal_titel = "?"
        jetzt = time.time()
        with self.lock:
            alt = self.besucher.get((ip, geraet or ""))
            self.besucher[(ip, geraet or "")] = {
                "ip": ip, "name": self.geraet_name(ip, geraet), "kalender": kal_titel,
                "raum": str(raum or "")[:60], "zuletzt": jetzt,
                "seit": alt["seit"] if alt and jetzt - alt["zuletzt"] < 300 else jetzt,
                "browser": "iPad" if "iPad" in browser else "iPhone" if "iPhone" in browser
                           else "Mac" if "Macintosh" in browser else "Windows" if "Windows" in browser
                           else "Android" if "Android" in browser else "Browser",
            }
            # Eintraege aelter als 1 Tag vergessen
            for k in [k for k, v in self.besucher.items() if jetzt - v["zuletzt"] > 86400]:
                del self.besucher[k]

    def admin(self, d):
        self.pruefe_pin(d.get("pin"))
        jetzt = time.time()
        with self.lock:
            liste = sorted(self.besucher.values(), key=lambda v: -v["zuletzt"])
        geraete = [{**v, "vor_sek": int(jetzt - v["zuletzt"]), "seit_min": int((jetzt - v["seit"]) // 60),
                    "aktiv": jetzt - v["zuletzt"] < 90} for v in liste]
        zeilen = []
        pfad = self.c.get("_protokoll")
        if pfad and os.path.exists(pfad):
            with open(pfad, encoding="utf-8", errors="replace") as f:
                zeilen = f.readlines()[-80:]
        return {"geraete": geraete, "protokoll": "".join(zeilen),
                "protokoll_datei": os.path.basename(pfad) if pfad else ""}

    def _bereit(self, d):
        """Gemeinsame Pruefungen fuer Speichern und Loeschen."""
        nr = self.pruefe_pin(d.get("pin"))
        kal = self.kalender(d.get("kal", 0))
        if not kal.get("bearbeitbar", True):
            raise Fehler(403, "Dieser Kalender kann hier nicht bearbeitet werden.")
        wer = (f", PIN {nr}" if nr else "") + f", {self.geraet_name(d.get('_ip', ''), d.get('geraet'))}"
        return kal, wer

    def _hole_einzel(self, kal, uid):
        try:
            obj = self.app.quelle.hole(kal["name"], uid)
        except Exception:
            raise Fehler(404, "Der Termin wurde nicht gefunden – vielleicht schon gelöscht?")
        comps = list(obj.icalendar_instance.walk("VEVENT"))
        if not comps:
            raise Fehler(404, "Der Termin wurde nicht gefunden.")
        if len(comps) > 1 or any("RRULE" in c or "RECURRENCE-ID" in c or "RDATE" in c for c in comps):
            raise Fehler(409, "Serientermine bitte in der Nextcloud ändern.")
        return obj, comps[0]

    def speichern(self, d):
        kal, wer = self._bereit(d)
        titel = " ".join(str(d.get("titel", "")).split())[:200]
        if not titel:
            raise Fehler(400, "Bitte einen Titel eingeben.")
        start, ende, ganztags = self._zeiten(d)
        tag0 = start if ganztags else start.date()
        termine_woche, _, _ = self.app.termine_bereich(kal, tag0 - dt.timedelta(days=tag0.weekday()), TAGE)
        normale = _normale(rp.raeume_ermitteln(kal["eintraege"], termine_woche, kal.get("zuordnung", ["kategorie"])))
        raum = str(d.get("raum", "")).strip()
        if normale and raum not in normale:
            raise Fehler(400, f"Bitte bei „{kal.get('bezeichnung', 'Raum')}“ eine Auswahl treffen.")
        uid = str(d.get("uid") or "")

        if not d.get("trotzdem"):
            konflikte = self._konflikte(kal, raum, start, ende, ganztags, uid)
            if konflikte:
                raise Fehler(409, f"{raum} ist zu dieser Zeit schon belegt.", konflikte=konflikte)

        jetzt = dt.datetime.now(dt.timezone.utc)
        if uid:
            obj, comp = self._hole_einzel(kal, uid)
            for feld in ("SUMMARY", "DTSTART", "DTEND", "DURATION", "LAST-MODIFIED", "DTSTAMP"):
                comp.pop(feld, None)
            comp.add("SUMMARY", titel)
            comp.add("DTSTART", start)
            comp.add("DTEND", ende)
            comp.add("DTSTAMP", jetzt)
            comp.add("LAST-MODIFIED", jetzt)
            seq = int(comp.get("SEQUENCE", 0) or 0) + 1
            comp.pop("SEQUENCE", None)
            comp.add("SEQUENCE", seq)
            self._raum_setzen(comp, kal, raum, normale)
            cal = obj.icalendar_instance
            _zeitzone_ergaenzen(cal, self.tz)
            self.app.quelle.speichere(obj)
            log.info("iPad: Termin geändert: %s (%s%s)", titel, kal["titel"], wer)
        else:
            import icalendar
            cal = icalendar.Calendar()
            cal.add("PRODID", "-//Raumplan-Anzeige//iPad//DE")
            cal.add("VERSION", "2.0")
            ev = icalendar.Event()
            uid = f"{uuid.uuid4()}@raumplan-anzeige"
            ev.add("UID", uid)
            ev.add("SUMMARY", titel)
            ev.add("DTSTART", start)
            ev.add("DTEND", ende)
            ev.add("DTSTAMP", jetzt)
            ev.add("CREATED", jetzt)
            ev.add("LAST-MODIFIED", jetzt)
            self._raum_setzen(ev, kal, raum, normale)
            cal.add_component(ev)
            _zeitzone_ergaenzen(cal, self.tz)
            self.app.quelle.neu(kal["name"], cal.to_ical().decode())
            log.info("iPad: Termin eingetragen: %s (%s%s)", titel, kal["titel"], wer)
        self.app.nach_aenderung(kal["name"])
        return {"ok": True, "uid": uid}

    def erinnerung(self, d):
        """Erinnerung (VALARM) aus- oder wieder einschalten. Gilt bei Serien fuer die ganze Serie.
        Beim Ausschalten wird der Alarm im Termin gemerkt (X-RAUMPLAN-ALARM) und beim
        Einschalten genau so wiederhergestellt; ohne gemerkten Alarm: 15 Minuten vorher."""
        import base64
        import icalendar
        kal, wer = self._bereit(d)
        an = bool(d.get("an"))
        try:
            obj = self.app.quelle.hole(kal["name"], str(d.get("uid") or ""))
        except Exception:
            raise Fehler(404, "Der Termin wurde nicht gefunden – vielleicht schon gelöscht?")
        comps = list(obj.icalendar_instance.walk("VEVENT"))
        if not comps:
            raise Fehler(404, "Der Termin wurde nicht gefunden.")
        jetzt = dt.datetime.now(dt.timezone.utc)
        for comp in comps:
            alarme = [sub for sub in comp.subcomponents if sub.name == "VALARM"]
            if not an and alarme:
                text = b"".join(a.to_ical() for a in alarme)
                comp.pop("X-RAUMPLAN-ALARM", None)
                comp.add("X-RAUMPLAN-ALARM", base64.b64encode(text).decode())
                comp.subcomponents = [sub for sub in comp.subcomponents if sub.name != "VALARM"]
            elif an and not alarme:
                gemerkt = str(comp.get("X-RAUMPLAN-ALARM", ""))
                neu = []
                if gemerkt:
                    try:
                        roh = base64.b64decode(gemerkt).decode()
                        neu = list(icalendar.Calendar.from_ical(
                            "BEGIN:VCALENDAR\r\n" + roh + "END:VCALENDAR\r\n").walk("VALARM"))
                    except Exception:
                        neu = []
                if not neu:
                    a = icalendar.Alarm()
                    a.add("ACTION", "DISPLAY")
                    a.add("DESCRIPTION", str(comp.get("SUMMARY", "Erinnerung")))
                    a.add("TRIGGER", dt.timedelta(minutes=-15))
                    neu = [a]
                for a in neu:
                    comp.add_component(a)
                comp.pop("X-RAUMPLAN-ALARM", None)
            else:
                continue
            comp.pop("LAST-MODIFIED", None)
            comp.add("LAST-MODIFIED", jetzt)
        self.app.quelle.speichere(obj)
        log.info("iPad: Erinnerung %s: %s (%s%s)", "an" if an else "aus", comps[0].get("SUMMARY", ""), kal["titel"], wer)
        self.app.nach_aenderung(kal["name"])
        return {"ok": True, "serie": len(comps) > 1 or any("RRULE" in c for c in comps)}

    def neustart(self, d):
        nr = self.pruefe_pin(d.get("pin"))
        fehler = self.app.neustart()
        if fehler:
            raise Fehler(400, f"Neustart abgebrochen – die config.ini hat einen Fehler: {fehler}")
        log.info("Neustart per iPad (%s%s)", self.geraet_name(d.get("_ip", ""), d.get("geraet")),
                 f", PIN {nr}" if nr else "")
        return {"ok": True}

    def loeschen(self, d):
        kal, wer = self._bereit(d)
        obj, comp = self._hole_einzel(kal, str(d.get("uid") or ""))
        titel = str(comp.get("SUMMARY", ""))
        self.app.quelle.loesche(obj)
        log.info("iPad: Termin gelöscht: %s (%s%s)", titel, kal["titel"], wer)
        self.app.nach_aenderung(kal["name"])
        return {"ok": True}


# ---------------------------------------------------------------------------
# HTTP
# ---------------------------------------------------------------------------

def _handler(seite):
    class Handler(BaseHTTPRequestHandler):
        server_version = "Raumplan"

        def log_message(self, fmt, *args):      # Zugriffe nicht ins Protokoll schreiben
            pass

        def _antwort(self, status, daten, art="application/json; charset=utf-8"):
            body = daten if isinstance(daten, bytes) else json.dumps(daten, ensure_ascii=False).encode()
            self.send_response(status)
            self.send_header("Content-Type", art)
            self.send_header("Content-Length", str(len(body)))
            self.send_header("Cache-Control", "no-store")
            self.end_headers()
            self.wfile.write(body)

        def _ausfuehren(self, funktion):
            try:
                self._antwort(200, funktion())
            except Fehler as f:
                self._antwort(f.status, {"fehler": f.text, **f.daten})
            except Exception as e:
                log.exception("iPad-Seite: Fehler")
                text = str(e)
                if any(x in text for x in ("403", "Forbidden", "404", "NotFound", "could not be found")):
                    meldung = ("Keine Schreibrechte für diesen Kalender – bitte in der Nextcloud prüfen, "
                               "ob die Freigabe „Kann bearbeiten“ hat.")
                elif any(x in text for x in ("401", "Unauthorized")):
                    meldung = "Anmeldung bei der Nextcloud fehlgeschlagen – App-Passwort prüfen."
                elif any(x in text.lower() for x in ("timeout", "connection", "name resolution")):
                    meldung = "Die Nextcloud ist gerade nicht erreichbar – bitte später noch einmal versuchen."
                else:
                    meldung = f"Fehler beim Speichern in der Nextcloud: {text[:200]}"
                self._antwort(500, {"fehler": meldung})

        def do_GET(self):
            url = urlparse(self.path)
            q = {k: v[0] for k, v in parse_qs(url.query).items()}
            seite.ctx.ip, seite.ctx.geraet = self.client_address[0], q.get("geraet", "")
            if url.path in ("/", "/index.html"):
                import html
                with open(os.path.join(HIER, "ipad.html"), encoding="utf-8") as f:
                    seite_html = f.read()
                titel = html.escape(seite.web.get("titel", "Raumplan"))
                seite_html = (seite_html.replace("<title>Raumplan</title>", f"<title>{titel}</title>")
                              .replace('content="Raumplan"', f'content="{titel}"'))
                self._antwort(200, seite_html.encode("utf-8"), "text/html; charset=utf-8")
            elif url.path == "/api/start":
                self._ausfuehren(seite.start)
            elif url.path == "/api/suche":
                self._ausfuehren(lambda: seite.suche(q.get("kal", 0), q.get("q", "")))
            elif url.path == "/api/woche":
                seite.besuch(self.client_address[0], q.get("geraet"), q.get("kal", 0), q.get("raum"),
                             self.headers.get("User-Agent", ""))
                self._ausfuehren(lambda: seite.woche(q.get("kal", 0), q.get("montag")))
            else:
                self._antwort(404, {"fehler": "nicht gefunden"})

        def do_POST(self):
            laenge = int(self.headers.get("Content-Length") or 0)
            if laenge > 20000:
                return self._antwort(413, {"fehler": "zu groß"})
            try:
                d = json.loads(self.rfile.read(laenge) or b"{}")
            except ValueError:
                return self._antwort(400, {"fehler": "ungültige Anfrage"})
            pfad = urlparse(self.path).path
            if isinstance(d, dict):
                d["_ip"] = self.client_address[0]
                seite.ctx.ip, seite.ctx.geraet = self.client_address[0], str(d.get("geraet") or "")
            if pfad == "/api/admin":
                self._ausfuehren(lambda: seite.admin(d))
            elif pfad == "/api/pin":
                self._ausfuehren(lambda: (seite.pruefe_pin(d.get("pin")), {"ok": True})[1])
            elif pfad == "/api/termin":
                self._ausfuehren(lambda: seite.speichern(d))
            elif pfad == "/api/neustart":
                self._ausfuehren(lambda: seite.neustart(d))
            elif pfad == "/api/erinnerung":
                self._ausfuehren(lambda: seite.erinnerung(d))
            elif pfad == "/api/loeschen":
                self._ausfuehren(lambda: seite.loeschen(d))
            else:
                self._antwort(404, {"fehler": "nicht gefunden"})

    return Handler


def starte(app, blockierend=False):
    seite = Seite(app)
    port = app.c["web"]["port"]
    server = ThreadingHTTPServer(("0.0.0.0", port), _handler(seite))
    server.daemon_threads = True
    log.info("iPad-Seite läuft auf Port %d", port)
    if blockierend:
        try:
            server.serve_forever()
        except KeyboardInterrupt:
            pass
    else:
        threading.Thread(target=server.serve_forever, daemon=True).start()
    return server
