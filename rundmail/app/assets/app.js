(() => {
  const CSRF = document.body.dataset.csrf;
  const $ = (s) => document.querySelector(s);

  async function api(aktion, daten = {}) {
    const fd = new FormData();
    fd.append('aktion', aktion);
    for (const [k, v] of Object.entries(daten)) fd.append(k, v);
    const r = await fetch('api.php', { method: 'POST', body: fd, headers: { 'X-CSRF': CSRF } });
    let j;
    try { j = await r.json(); } catch { j = { fehler: 'Serverfehler (' + r.status + ')' }; }
    return j;
  }

  // Hinweise nach ein paar Sekunden ausblenden
  document.querySelectorAll('.flash.ok').forEach((el) => setTimeout(() => el.classList.add('weg'), 3500));

  // ---------------------------------------------------- Adressen: Häkchen direkt speichern + Suche
  document.querySelectorAll('#adress-tabelle .toggle').forEach((cb) => {
    cb.addEventListener('change', async () => {
      const tr = cb.closest('tr');
      cb.disabled = true;
      const r = await api('umschalten', { id: tr.dataset.id, feld: cb.dataset.feld, wert: cb.checked ? '1' : '0' });
      cb.disabled = false;
      if (r.fehler) { alert(r.fehler); cb.checked = !cb.checked; return; }
      tr.classList.toggle('faellig', !!r.faellig);
      tr.children[tr.children.length - 2].textContent = r.naechste;
    });
  });
  // „Alle markieren“: Kopf-Häkchen spiegelt den Zustand der sichtbaren Zeilen
  const alle = $('#alle-versenden');
  const sichtbareVersenden = () => [...document.querySelectorAll('#adress-tabelle tbody tr')]
    .filter((tr) => !tr.hidden).map((tr) => tr.querySelector('.toggle[data-feld=versenden]')).filter(Boolean);
  const kopfAktualisieren = () => {
    if (!alle) return;
    const cbs = sichtbareVersenden(), an = cbs.filter((c) => c.checked).length;
    alle.checked = cbs.length > 0 && an === cbs.length;
    alle.indeterminate = an > 0 && an < cbs.length;
    alle.disabled = cbs.length === 0;
  };
  if (alle) {
    kopfAktualisieren();
    document.querySelectorAll('#adress-tabelle .toggle[data-feld=versenden]').forEach((cb) => cb.addEventListener('change', () => setTimeout(kopfAktualisieren, 0)));
    alle.addEventListener('change', async () => {
      const wert = alle.checked;
      const cbs = sichtbareVersenden().filter((c) => c.checked !== wert);
      if (!cbs.length) return kopfAktualisieren();
      const ids = cbs.map((c) => c.closest('tr').dataset.id);
      alle.disabled = true;
      const r = await api('umschalten_viele', { ids: ids.join(','), wert: wert ? '1' : '0' });
      alle.disabled = false;
      if (r.fehler) { alert(r.fehler); return kopfAktualisieren(); }
      cbs.forEach((c) => {
        const tr = c.closest('tr'), z = r.zeilen[tr.dataset.id];
        if (!z) return;
        c.checked = wert;
        tr.classList.toggle('faellig', !!z.faellig);
        tr.children[tr.children.length - 2].textContent = z.naechste;
      });
      kopfAktualisieren();
    });
  }
  const suche = $('#suche');
  if (suche) {
    suche.addEventListener('input', () => {
      const q = suche.value.toLowerCase();
      document.querySelectorAll('#adress-tabelle tbody tr').forEach((tr) => {
        tr.hidden = q && !tr.textContent.toLowerCase().includes(q);
      });
      kopfAktualisieren();
    });
  }

  // ---------------------------------------------------- Mailtext: Werkzeuge, Live-Vorschau
  const ta = $('#f-text');
  if (ta) {
    let geaendert = false;
    const form = $('#text-form');
    form.addEventListener('input', () => { geaendert = true; });
    form.addEventListener('submit', () => { geaendert = false; });
    window.addEventListener('beforeunload', (e) => { if (geaendert) { e.preventDefault(); e.returnValue = ''; } });

    const einfuegen = (vorlage) => {
      const [vor, nach = ''] = vorlage.split('|');
      const s = ta.selectionStart, e = ta.selectionEnd;
      const auswahl = ta.value.slice(s, e);
      ta.setRangeText(vor + auswahl + nach, s, e, 'end');
      if (!auswahl) ta.selectionStart = ta.selectionEnd = s + vor.length;
      ta.focus();
      ta.dispatchEvent(new Event('input', { bubbles: true }));
    };
    document.querySelectorAll('#werkzeuge [data-tag]').forEach((b) => b.addEventListener('click', () => einfuegen(b.dataset.tag)));
    document.querySelectorAll('[data-bild]').forEach((b) =>
      b.addEventListener('click', () => einfuegen('<img src="bilder/' + b.dataset.bild + '">|')));

    // Platzhalter: in das Feld einsetzen, in dem zuletzt der Cursor stand
    let ziel = form.anrede_herr;
    form.querySelectorAll('[data-ziel]').forEach((el) => el.addEventListener('focus', () => {
      form.querySelectorAll('[data-ziel]').forEach((x) => x.classList.remove('ziel-aktiv'));
      el.classList.add('ziel-aktiv');
      ziel = el;
    }));
    document.querySelectorAll('[data-platzhalter]').forEach((b) => b.addEventListener('mousedown', (ev) => {
      ev.preventDefault();   // Cursor im Feld lassen
      const s = ziel.selectionStart ?? ziel.value.length, e = ziel.selectionEnd ?? s;
      ziel.setRangeText(b.dataset.platzhalter, s, e, 'end');
      ziel.focus();
      ziel.dispatchEvent(new Event('input', { bubbles: true }));
    }));

    const frame = $('#live-vorschau');
    const fuer = $('#vorschau-fuer');
    let timer, nr = 0;
    const aktualisieren = async () => {
      const meine = ++nr;
      const r = await api('live', {
        id: fuer ? fuer.value : 0, text: ta.value, betreff: form.betreff.value,
        anrede_herr: form.anrede_herr.value, anrede_frau: form.anrede_frau.value,
        anrede_sonst: form.anrede_sonst.value, anrede_ersatz: form.anrede_ersatz.value,
      });
      if (meine !== nr) return;   // eine neuere Vorschau ist schon unterwegs
      if (r.html) frame.srcdoc = r.html;
      if ($('#anrede-probe')) $('#anrede-probe').textContent = r.anrede || '(leer)';
      if ($('#betreff-probe')) $('#betreff-probe').textContent = r.betreff || '(leer)';
    };
    form.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(aktualisieren, 400); });
    if (fuer) fuer.addEventListener('change', aktualisieren);
    aktualisieren();

    window.anhangHoch = (slot) => {
      if (geaendert && !confirm('Der Text hat ungespeicherte Änderungen, die beim Hochladen verloren gehen. Trotzdem fortfahren?')) return;
      geaendert = false;
      $('#anhang-slot').value = slot;
      $('#anhang-datei').click();
    };
    const bildBtn = $('#bild-datei');
    if (bildBtn) bildBtn.addEventListener('click', (e) => {
      if (geaendert && !confirm('Der Text hat ungespeicherte Änderungen, die beim Hochladen verloren gehen. Trotzdem fortfahren?')) e.preventDefault();
      else geaendert = false;
    });
  }

  // ---------------------------------------------------- Versand
  const btnVorschau = $('#btn-vorschau');
  if (btnVorschau) {
    const dlg = $('#vorschau-dlg');
    btnVorschau.addEventListener('click', async () => {
      const r = await api('vorschau', { id: $('#test-empf').value });
      if (r.fehler) return alert(r.fehler);
      const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
      $('#vorschau-meta').innerHTML =
        '<div><b>Von:</b> ' + esc(r.von) + '</div><div><b>An:</b> ' + esc(r.an) + '</div>' +
        '<div><b>Betreff:</b> ' + esc(r.betreff) + '</div>' +
        (r.anhaenge.length ? '<div><b>Anhänge:</b> ' + esc(r.anhaenge.join(', ')) + '</div>' : '');
      $('#vorschau-frame').srcdoc = r.html;
      dlg.showModal();
    });

    $('#btn-test').addEventListener('click', async (ev) => {
      const b = ev.currentTarget;
      b.disabled = true; b.textContent = 'Sende …';
      const r = await api('test', { id: $('#test-empf').value, an: $('#test-an').value });
      b.disabled = false; b.textContent = 'Testmail senden';
      alert(r.ok ? 'Testmail wurde an ' + $('#test-an').value + ' gesendet.' : 'Fehler: ' + r.fehler);
    });

    let stop = false;
    $('#btn-stop').addEventListener('click', () => { stop = true; $('#btn-stop').disabled = true; });

    $('#btn-start').addEventListener('click', async () => {
      const modus = document.querySelector('input[name=modus]:checked').value;
      const liste = await api('liste', { modus });
      if (liste.fehler) return alert(liste.fehler);
      const ids = liste.ids;
      if (!ids.length) return alert('Es gibt gerade keine Empfänger für diese Auswahl.');
      if (!confirm(ids.length + ' Mail(s) jetzt wirklich versenden?')) return;

      stop = false;
      const laufR = await api('lauf_start');
      const lauf = laufR.lauf || '';
      const start = $('#btn-start'), stopBtn = $('#btn-stop');
      start.disabled = true; stopBtn.hidden = false; stopBtn.disabled = false;
      $('#fortschritt').hidden = false;
      $('#fortschritt').scrollIntoView({ behavior: 'smooth' });
      const log = $('#versand-log'); log.innerHTML = '';
      const balken = $('#balken-innen'), status = $('#status-text');
      const pauseNach = +document.body.dataset.pauseNach, pauseSek = +document.body.dataset.pauseSek;
      let ok = 0, fehler = 0, gesendet = 0;
      const zeile = (text, art) => { const li = document.createElement('li'); li.className = art; li.textContent = text; log.prepend(li); };
      let warnenBeimVerlassen = (e) => { e.preventDefault(); e.returnValue = ''; };
      window.addEventListener('beforeunload', warnenBeimVerlassen);

      for (let i = 0; i < ids.length && !stop; i++) {
        status.textContent = 'Sende ' + (i + 1) + ' von ' + ids.length + ' …';
        const r = await api('senden', { id: ids[i], modus, lauf });
        if (r.ok) { ok++; gesendet++; zeile('✓ ' + r.an, 'ok'); }
        else if (r.uebersprungen) { zeile('– übersprungen (nicht mehr fällig): ' + r.an, 'leise'); }
        else { fehler++; gesendet++; zeile('✗ ' + (r.an || '') + ' – ' + r.fehler, 'fehler'); }
        balken.style.width = Math.round(((i + 1) / ids.length) * 100) + '%';

        if (gesendet > 0 && gesendet % pauseNach === 0 && i < ids.length - 1 && !stop) {
          for (let s = pauseSek; s > 0 && !stop; s--) {
            status.textContent = 'Pause, damit der Mailserver nicht blockiert … weiter in ' + s + ' s';
            await new Promise((res) => setTimeout(res, 1000));
          }
        }
      }
      window.removeEventListener('beforeunload', warnenBeimVerlassen);
      status.textContent = (stop ? 'Angehalten. ' : 'Fertig. ') + ok + ' gesendet' + (fehler ? ', ' + fehler + ' Fehler (siehe Protokoll)' : '') + '.';
      if (ok + fehler > 0) {
        const b = await api('lauf_ende', { lauf });
        const werte = b.bericht ? Object.values(b.bericht) : [];
        const ok = werte.filter((v) => v === 'ok').length;
        if (ok) status.textContent += ' Protokoll an ' + ok + ' Absender gemailt.';
        if (werte.length > ok) status.textContent += ' Protokoll-Mail konnte nicht verschickt werden.';
      }
      start.disabled = false; stopBtn.hidden = true;
      const neu = document.createElement('a'); neu.href = 'index.php'; neu.className = 'btn'; neu.textContent = 'Übersicht aktualisieren';
      status.after(neu);
    });
  }

  // ---------------------------------------------------- Absender: SMTP-Test
  document.querySelectorAll('[data-smtp-test]').forEach((b) => b.addEventListener('click', async () => {
    const out = $('#smtp-ergebnis');
    out.textContent = 'Verbinde …';
    const r = await api('smtp_test', { id: b.dataset.smtpTest });
    out.textContent = r.ok ? '✓ Verbindung und Anmeldung erfolgreich.' : '✗ ' + r.fehler;
    out.className = r.ok ? 'hinweis ok' : 'hinweis fehler';
  }));
})();

// Absender: Mailserver-Vorlage füllt die Felder
(() => {
  const v = document.getElementById('smtp-vorlage');
  if (!v) return;
  v.addEventListener('change', () => {
    if (!v.value) return;
    const [host, port, sec] = v.value.split('|');
    const h = document.getElementById('smtp-host');
    h.value = host;
    document.getElementById('smtp-port').value = port;
    document.getElementById('smtp-secure').value = sec;
    if (!host) { h.focus(); h.placeholder = 'Servername eintragen'; }
  });
})();

// Versand: Zeitsteuerung + Protokoll-Schalter
(() => {
  const CSRF = document.body.dataset.csrf;
  const api = async (aktion, daten = {}) => {
    const fd = new FormData(); fd.append('aktion', aktion);
    for (const [k, v] of Object.entries(daten)) fd.append(k, v);
    const r = await fetch('api.php', { method: 'POST', body: fd, headers: { 'X-CSRF': CSRF } });
    try { return await r.json(); } catch { return { fehler: 'Serverfehler (' + r.status + ')' }; }
  };
  const sch = document.getElementById('bericht-schalter');
  if (sch) sch.addEventListener('change', () => api('bericht_schalter', { wert: sch.checked ? '1' : '0' }));
  const btn = document.getElementById('btn-planen');
  if (btn) btn.addEventListener('click', async () => {
    const zeit = document.getElementById('plan-zeit').value;
    const modus = document.querySelector('input[name=modus]:checked').value;
    if (!zeit) return alert('Bitte Datum und Uhrzeit wählen.');
    const r = await api('planen', { zeit, modus });
    if (r.fehler) return alert(r.fehler);
    location.href = 'index.php#planung';
    location.reload();
  });
  document.querySelectorAll('[data-plan-weg]').forEach((b) => b.addEventListener('click', async () => {
    if (!confirm('Geplanten Versand wirklich abbrechen?')) return;
    await api('plan_weg', { id: b.dataset.planWeg });
    location.reload();
  }));
})();

// Protokoll: fehlgeschlagene Mail erneut senden
document.querySelectorAll('[data-erneut]').forEach((b) => b.addEventListener('click', async () => {
  b.disabled = true; b.textContent = 'Sende …';
  const fd = new FormData(); fd.append('aktion', 'erneut'); fd.append('id', b.dataset.erneut);
  const r = await fetch('api.php', { method: 'POST', body: fd, headers: { 'X-CSRF': document.body.dataset.csrf } }).then((x) => x.json()).catch(() => ({ fehler: 'Serverfehler' }));
  if (r.ok) { location.reload(); return; }
  alert(r.fehler || 'Fehler'); b.disabled = false; b.textContent = 'Erneut senden';
}));
