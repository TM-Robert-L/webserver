(function () {
  'use strict';
  const $$ = (s, r = document) => Array.from(r.querySelectorAll(s));

  // Navigation auf dem Handy
  $$('[data-toggle-nav]').forEach(b => b.addEventListener('click', () => document.getElementById('nav').classList.toggle('open')));

  // Sofort absenden bei Auswahländerung
  $$('[data-autosubmit]').forEach(el => el.addEventListener('change', () => el.form && el.form.submit()));

  // Rückfrage vor dem Löschen
  $$('form[data-confirm]').forEach(f => f.addEventListener('submit', e => {
    if (!confirm(f.dataset.confirm)) e.preventDefault();
  }));

  // Schnellwahl Stunden
  const hours = document.getElementById('hours');
  $$('[data-quick-hours] [data-h]').forEach(b => b.addEventListener('click', () => {
    if (!hours) return;
    hours.value = String(b.dataset.h).replace('.', ',');
    hours.focus();
  }));

  // Stunden aus Von/Bis berechnen
  const tf = document.getElementById('t_from'), tt = document.getElementById('t_to');
  function calc() {
    if (!tf || !tt || !hours || !tf.value || !tt.value) return;
    const [h1, m1] = tf.value.split(':').map(Number), [h2, m2] = tt.value.split(':').map(Number);
    const min = (h2 * 60 + m2) - (h1 * 60 + m1);
    if (min > 0) hours.value = String(Math.round(min / 60 * 100) / 100).replace('.', ',');
  }
  tf && tf.addEventListener('change', calc);
  tt && tt.addEventListener('change', calc);

  // Fachbereiche: alle mit Stunden / keine
  $$('[data-check-all]').forEach(b => b.addEventListener('click', () => {
    $$('input[name="' + b.dataset.checkAll + '"]').forEach(c => { c.checked = c.dataset.has === '1'; });
  }));
  $$('[data-check-none]').forEach(b => b.addEventListener('click', () => {
    $$('input[name="' + b.dataset.checkNone + '"]').forEach(c => { c.checked = false; });
  }));

  // PDF herunterladen statt ansehen
  $$('#nachweis-form button[name="pdf"]').forEach(b => b.addEventListener('click', () => {
    const f = b.form;
    let d = f.querySelector('input[name="download"]');
    if (b.hasAttribute('data-download')) {
      if (!d) { d = document.createElement('input'); d.type = 'hidden'; d.name = 'download'; d.value = '1'; f.appendChild(d); }
    } else if (d) d.remove();
  }));

  // Tastenkürzel in der Tagesansicht: Alt+← / Alt+→
  document.addEventListener('keydown', e => {
    if (!e.altKey) return;
    const link = e.key === 'ArrowLeft' ? document.querySelector('.daynav a[title="Vortag"]')
               : e.key === 'ArrowRight' ? document.querySelector('.daynav a[title="Nächster Tag"]') : null;
    if (link) { e.preventDefault(); location.href = link.href; }
  });
})();

// Abwesenheit gewählt → Stunden mit dem Tageswert vorbelegen
(function () {
  const sel = document.getElementById('target'), hours = document.getElementById('hours');
  if (!sel || !hours) return;
  sel.addEventListener('change', () => {
    const o = sel.options[sel.selectedIndex];
    if (o && o.dataset.hours && hours.value.trim() === '') hours.value = o.dataset.hours;
  });
})();

// Abwesenheits-Knöpfe: Name in „Tätigkeit“, Auswahl und Stunden übernehmen – gespeichert wird mit „Speichern“
(function () {
  const text = document.getElementById('text'), sel = document.getElementById('target'), hours = document.getElementById('hours');
  document.querySelectorAll('[data-abs-target]').forEach(b => b.addEventListener('click', () => {
    if (text) text.value = b.dataset.absName;
    if (sel) sel.value = b.dataset.absTarget;
    if (hours) hours.value = b.dataset.absHours;
    document.querySelectorAll('[data-abs-target]').forEach(x => x.classList.toggle('on', x === b));
    const save = text && text.form.querySelector('.btn.primary');
    if (save) save.focus();
  }));
})();
