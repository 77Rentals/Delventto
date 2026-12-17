/* Owner editor for /<slug>/editar/#k=<key>.
   The key stays in the link's fragment (never sent as part of a URL) and goes to the
   server only in the X-Owner-Key header. The form edits a copy of the guide; every change
   asks the server for a fresh preview, and Guardar publishes it. */
(function () {
  'use strict';

  var slug = document.body.getAttribute('data-slug') || '';
  var key = (function () {
    var m = /(?:^|[#&])k=([A-Za-z0-9_-]{16,200})/.exec(location.hash || '');
    return m ? m[1] : '';
  })();
  var api = '/api/owner/' + slug;

  var formEl = document.getElementById('ed-form');
  var frame = document.getElementById('ed-frame');
  var stateEl = document.getElementById('ed-state');
  var saveBtn = document.getElementById('ed-save');

  var guide = null;
  var palettes = [];
  var motions = [];
  var dirty = false;
  var previewTimer = null;
  var previewSeq = 0;
  var saving = false;

  var PALETTE_LABELS = {
    caribe: 'Caribe (turquesa y dorado)', macondo: 'Macondo (morado y dorado)', arena: 'Arena (arena y terracota)',
    selva: 'Selva (verdes de la Sierra)', atardecer: 'Atardecer (coral y naranja)', coral: 'Coral (rosa y azul mar)',
    noche: 'Noche (azul oscuro y dorado)', cafetal: 'Cafetal (café y crema)', buganvilia: 'Buganvilia (fucsia y verde)',
    bahia: 'Bahía (azul y blanco)', tayrona: 'Tayrona (verde selva y arena)', blanco: 'Blanco (minimalista)'
  };
  var MOTION_LABELS = {
    marino: 'Mantarrayas y peces', tortugas: 'Tortugas marinas', burbujas: 'Burbujas', mariposas: 'Mariposas',
    colibries: 'Colibríes', aves: 'Aves', palmas: 'Hojas de palma', flores: 'Flores de buganvilia',
    luciernagas: 'Luciérnagas', ninguno: 'Sin animación'
  };

  /* ───── small helpers ───── */
  function el(tag, attrs, kids) {
    var n = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === 'text') { n.textContent = attrs[k]; } else if (k === 'class') { n.className = attrs[k]; } else { n.setAttribute(k, attrs[k]); }
    });
    (kids || []).forEach(function (c) { if (c) { n.appendChild(c); } });
    return n;
  }
  function T(v) { return (v && typeof v === 'object') ? { es: v.es || '', en: v.en || '' } : { es: typeof v === 'string' ? v : '', en: '' }; }
  function setState(text, kind) { stateEl.textContent = text; stateEl.className = 'ed-state' + (kind ? ' is-' + kind : ''); }

  function request(method, path, body) {
    return fetch(path, {
      method: method,
      headers: { 'X-Owner-Key': key, 'Content-Type': 'application/json' },
      body: body === undefined ? undefined : JSON.stringify(body),
      cache: 'no-store',
      credentials: 'same-origin'
    }).then(function (r) {
      return r.json().catch(function () { return { ok: false, error: 'Respuesta inesperada del servidor.' }; })
        .then(function (data) { data.__status = r.status; return data; });
    });
  }

  function changed() {
    dirty = true;
    saveBtn.disabled = saving;
    setState('Cambios sin guardar', 'dirty');
    clearTimeout(previewTimer);
    previewTimer = setTimeout(refreshPreview, 600);
  }

  /* ───── fields ───── */
  function textInput(value, onInput, opts) {
    opts = opts || {};
    var input = el(opts.multiline ? 'textarea' : 'input', opts.multiline ? { rows: opts.rows || 4 } : { type: opts.type || 'text' });
    if (opts.maxlength) { input.setAttribute('maxlength', String(opts.maxlength)); }
    if (opts.placeholder) { input.setAttribute('placeholder', opts.placeholder); }
    input.value = value || '';
    input.addEventListener('input', function () { onInput(input.value); changed(); });
    return input;
  }

  /* A bilingual text: Spanish box, then English box (left empty, the guide shows the Spanish). */
  function bilingual(label, getT, setT, opts) {
    opts = opts || {};
    var t = T(getT());
    var wrap = el('div', { class: 'ed-field' + (opts.compact ? ' ed-compact' : '') });
    if (label) { wrap.appendChild(el('label', { class: 'ed-label', text: label })); }
    var es = textInput(t.es, function (v) { var c = T(getT()); c.es = v; setT(c); }, { multiline: opts.multiline, rows: opts.rows, maxlength: opts.maxlength, placeholder: opts.placeholder || 'En español' });
    var en = textInput(t.en, function (v) { var c = T(getT()); c.en = v; setT(c); }, { multiline: opts.multiline, rows: opts.rows, maxlength: opts.maxlength, placeholder: 'In English (si lo dejas vacío, se muestra el español)' });
    es.classList.add('ed-es');
    en.classList.add('ed-en');
    wrap.appendChild(el('div', { class: 'ed-lang', text: 'ES' }));
    wrap.appendChild(es);
    wrap.appendChild(el('div', { class: 'ed-lang', text: 'EN' }));
    wrap.appendChild(en);
    return wrap;
  }

  function plain(label, getV, setV, opts) {
    opts = opts || {};
    var wrap = el('div', { class: 'ed-field' + (opts.half ? ' ed-half' : '') });
    wrap.appendChild(el('label', { class: 'ed-label', text: label }));
    wrap.appendChild(textInput(getV(), setV, opts));
    if (opts.hint) { wrap.appendChild(el('p', { class: 'ed-hint', text: opts.hint })); }
    return wrap;
  }

  function select(label, options, labels, getV, setV) {
    var wrap = el('div', { class: 'ed-field ed-half' });
    wrap.appendChild(el('label', { class: 'ed-label', text: label }));
    var s = el('select');
    options.forEach(function (o) { s.appendChild(el('option', { value: o, text: labels[o] || o })); });
    s.value = getV() || options[0];
    s.addEventListener('change', function () { setV(s.value); changed(); });
    wrap.appendChild(s);
    return wrap;
  }

  /* A list of items with add, remove and move up. render(item, index) returns the item's fields. */
  function list(opts) {
    var box = el('div', { class: 'ed-list' });
    function draw() {
      box.textContent = '';
      var items = opts.get();
      items.forEach(function (item, i) {
        var row = el('div', { class: 'ed-item' });
        var head = el('div', { class: 'ed-item-head' }, [el('span', { class: 'ed-item-n', text: opts.itemLabel + ' ' + (i + 1) })]);
        if (i > 0) {
          var up = el('button', { type: 'button', class: 'ed-mini', title: 'Subir', text: '↑' });
          up.addEventListener('click', function () { var a = opts.get(); var t = a[i - 1]; a[i - 1] = a[i]; a[i] = t; opts.set(a); draw(); changed(); });
          head.appendChild(up);
        }
        var del = el('button', { type: 'button', class: 'ed-mini ed-del', title: 'Quitar', text: 'Quitar' });
        del.addEventListener('click', function () { var a = opts.get(); a.splice(i, 1); opts.set(a); draw(); changed(); });
        head.appendChild(del);
        row.appendChild(head);
        row.appendChild(opts.render(item, i));
        box.appendChild(row);
      });
      if (items.length < opts.max) {
        var add = el('button', { type: 'button', class: 'ed-add', text: '+ ' + opts.addLabel });
        add.addEventListener('click', function () { var a = opts.get(); a.push(opts.blank()); opts.set(a); draw(); changed(); });
        box.appendChild(add);
      }
    }
    draw();
    return box;
  }

  function iconTextList(field, itemLabel, addLabel, max, defIcon) {
    if (!Array.isArray(guide[field])) { guide[field] = []; }
    return list({
      get: function () { return guide[field]; },
      set: function (a) { guide[field] = a; },
      max: max, itemLabel: itemLabel, addLabel: addLabel,
      blank: function () { return { icon: defIcon, text: { es: '', en: '' } }; },
      render: function (it) {
        var w = el('div', { class: 'ed-row' });
        var ic = el('div', { class: 'ed-field ed-icon' }, [el('label', { class: 'ed-label', text: 'Ícono' }),
          textInput(it.icon, function (v) { it.icon = v; }, { maxlength: 8 })]);
        w.appendChild(ic);
        w.appendChild(bilingual('Texto', function () { return it.text; }, function (t) { it.text = t; }, { compact: true }));
        return w;
      }
    });
  }

  function section(title, help, kids) {
    var s = el('details', { class: 'ed-sec', open: '' });
    s.appendChild(el('summary', { text: title }));
    if (help) { s.appendChild(el('p', { class: 'ed-help', text: help })); }
    kids.forEach(function (k) { s.appendChild(k); });
    return s;
  }

  /* ───── the form ───── */
  function buildForm() {
    var g = guide;
    formEl.textContent = '';
    formEl.appendChild(el('p', { class: 'ed-note', text: 'Cambia lo que quieras: la vista previa se actualiza mientras escribes. Cuando estés listo, toca «Guardar y publicar» y tus huéspedes verán la nueva versión.' }));
    formEl.appendChild(el('div', { class: 'ed-problems', id: 'ed-problems', hidden: '' }));

    if (!g.theme) { g.theme = {}; }
    formEl.appendChild(section('Colores y animación', 'Elige la paleta de colores y los animalitos que flotan en tu guía.', [
      el('div', { class: 'ed-row' }, [
        select('Paleta de colores', palettes, PALETTE_LABELS, function () { return g.theme.palette; }, function (v) { g.theme.palette = v; }),
        select('Animación', motions, MOTION_LABELS, function () { return g.theme.motion; }, function (v) { g.theme.motion = v; })
      ])
    ]));

    if (!Array.isArray(g.highlights)) { g.highlights = []; }
    formEl.appendChild(section('Presentación', null, [
      bilingual('Nombre del apartamento', function () { return g.name; }, function (t) { g.name = t; }, { maxlength: 60 }),
      bilingual('Frase de presentación', function () { return g.tagline; }, function (t) { g.tagline = t; }, { maxlength: 200 }),
      el('label', { class: 'ed-label', text: 'Destacados (hasta 4, cortos)' }),
      list({
        get: function () { return g.highlights; }, set: function (a) { g.highlights = a; }, max: 4,
        itemLabel: 'Destacado', addLabel: 'Agregar destacado', blank: function () { return { es: '', en: '' }; },
        render: function (it, i) { return bilingual('', function () { return g.highlights[i]; }, function (t) { g.highlights[i] = t; }, { compact: true, maxlength: 40 }); }
      }),
      bilingual('Mensaje de bienvenida', function () { return g.welcome; }, function (t) { g.welcome = t; }, { multiline: true, rows: 6, maxlength: 1500 })
    ]));

    if (!g.quietHours) { g.quietHours = { from: '', to: '' }; }
    formEl.appendChild(section('Horarios', null, [
      el('div', { class: 'ed-row' }, [
        plain('Check-in', function () { return g.checkin; }, function (v) { g.checkin = v; }, { type: 'time', half: true }),
        plain('Check-out', function () { return g.checkout; }, function (v) { g.checkout = v; }, { type: 'time', half: true })
      ]),
      el('div', { class: 'ed-row' }, [
        plain('Silencio desde', function () { return g.quietHours.from; }, function (v) { g.quietHours.from = v; }, { type: 'time', half: true }),
        plain('Silencio hasta', function () { return g.quietHours.to; }, function (v) { g.quietHours.to = v; }, { type: 'time', half: true })
      ])
    ]));

    if (!g.lock) { g.lock = { steps: [] }; }
    if (!Array.isArray(g.lock.steps)) { g.lock.steps = []; }
    g.lock.steps = g.lock.steps.map(function (s) { return (s && s.text) ? s : { text: T(s) }; });
    formEl.appendChild(section('Cómo llegar y entrar', 'No escribas aquí códigos de puerta: esos los mandas tú por WhatsApp.', [
      list({
        get: function () { return g.lock.steps; }, set: function (a) { g.lock.steps = a; }, max: 6,
        itemLabel: 'Paso', addLabel: 'Agregar paso', blank: function () { return { title: { es: '', en: '' }, text: { es: '', en: '' } }; },
        render: function (st) {
          return el('div', {}, [
            bilingual('Título', function () { return st.title; }, function (t) { st.title = t; }, { compact: true, maxlength: 40 }),
            bilingual('Qué hacer', function () { return st.text; }, function (t) { st.text = t; }, { compact: true, multiline: true, rows: 2 })
          ]);
        }
      })
    ]));

    if (!g.ac) { g.ac = { steps: [] }; }
    if (!Array.isArray(g.ac.steps)) { g.ac.steps = []; }
    g.ac.steps = g.ac.steps.map(function (s) { return { t: T(s) }; });
    formEl.appendChild(section('Aire acondicionado', 'Pasos para encenderlo y una nota importante. Si lo dejas vacío, la guía no muestra los pasos.', [
      list({
        get: function () { return g.ac.steps; }, set: function (a) { g.ac.steps = a; }, max: 8,
        itemLabel: 'Paso', addLabel: 'Agregar paso', blank: function () { return { t: { es: '', en: '' } }; },
        render: function (st) {
          return bilingual('', function () { return st.t; }, function (t) { st.t = t; }, { compact: true, multiline: true, rows: 2 });
        }
      }),
      bilingual('Nota importante', function () { return g.ac.note; }, function (t) { g.ac.note = t; }, { multiline: true, rows: 2 })
    ]));

    if (!g.wifi) { g.wifi = { ssid: '', password: '' }; }
    formEl.appendChild(section('WiFi', 'Si lo dejas vacío, la guía no muestra la sección de WiFi.', [
      el('div', { class: 'ed-row' }, [
        plain('Nombre de la red', function () { return g.wifi.ssid; }, function (v) { g.wifi.ssid = v; }, { half: true, maxlength: 40 }),
        plain('Contraseña', function () { return g.wifi.password; }, function (v) { g.wifi.password = v; }, { half: true, maxlength: 64 })
      ])
    ]));

    formEl.appendChild(section('Lo que tiene el apartamento', null, [iconTextList('features', 'Detalle', 'Agregar detalle', 12, '✨')]));

    formEl.appendChild(section('Agua del grifo', null, [
      bilingual('', function () { return g.tapWater; }, function (t) { g.tapWater = t; }, { multiline: true, rows: 2 })
    ]));

    formEl.appendChild(section('Café', 'Si lo dejas vacío, la guía no muestra esta parte.', [
      bilingual('', function () { return g.coffee; }, function (t) { g.coffee = t; }, { multiline: true, rows: 3 })
    ]));

    formEl.appendChild(section('Basura y reciclaje', 'Si lo dejas vacío, la guía no muestra esta parte.', [
      bilingual('', function () { return g.waste; }, function (t) { g.waste = t; }, { multiline: true, rows: 3 })
    ]));

    formEl.appendChild(section('Reglas de la casa', null, [iconTextList('rules', 'Regla', 'Agregar regla', 15, '📌')]));
    formEl.appendChild(section('Antes de salir', null, [iconTextList('beforeLeaving', 'Punto', 'Agregar punto', 10, '✅')]));

    if (!g.places) { g.places = { own: [] }; }
    if (!Array.isArray(g.places.own)) { g.places.own = []; }
    formEl.appendChild(section('Tus recomendaciones', 'Restaurantes, playas o planes que tú recomiendas. Aparecen junto a los del edificio.', [
      list({
        get: function () { return g.places.own; }, set: function (a) { g.places.own = a; }, max: 10,
        itemLabel: 'Lugar', addLabel: 'Agregar lugar',
        blank: function () { return { name: '', tag: { es: '', en: '' }, distance: { es: '', en: '' }, text: { es: '', en: '' }, mapsQuery: '' }; },
        render: function (pl) {
          return el('div', {}, [
            plain('Nombre', function () { return pl.name; }, function (v) { pl.name = v; }, { maxlength: 60 }),
            bilingual('Tipo (por ejemplo: Restaurante, Playa)', function () { return pl.tag; }, function (t) { pl.tag = t; }, { compact: true, maxlength: 30 }),
            bilingual('Distancia (por ejemplo: 5 min a pie)', function () { return pl.distance; }, function (t) { pl.distance = t; }, { compact: true, maxlength: 30 }),
            bilingual('Por qué lo recomiendas', function () { return pl.text; }, function (t) { pl.text = t; }, { compact: true, multiline: true, rows: 2, maxlength: 300 }),
            plain('Búsqueda en Google Maps (opcional)', function () { return pl.mapsQuery; }, function (v) { pl.mapsQuery = v; }, { maxlength: 120, hint: 'Si lo dejas vacío usamos el nombre y Santa Marta.' })
          ]);
        }
      })
    ]));

    if (!g.hosts) { g.hosts = {}; }
    formEl.appendChild(section('Anfitriones', null, [
      plain('Nombres', function () { return g.hosts.names; }, function (v) { g.hosts.names = v; }, { maxlength: 60 }),
      plain('WhatsApp', function () { return g.hosts.whatsapp; }, function (v) { g.hosts.whatsapp = v; }, { type: 'tel', maxlength: 20, hint: 'Con el indicativo, por ejemplo +573001234567.' }),
      bilingual('Sobre ustedes', function () { return g.hosts.about; }, function (t) { g.hosts.about = t; }, { multiline: true, rows: 4, maxlength: 800 })
    ]));
  }

  /* ───── preview and save ───── */
  function showProblems(problems) {
    var box = document.getElementById('ed-problems');
    if (!box) { return; }
    box.textContent = '';
    if (!problems || !problems.length) { box.hidden = true; return; }
    box.hidden = false;
    box.appendChild(el('p', { class: 'ed-problems-title', text: 'Antes de guardar, corrige esto:' }));
    var ul = el('ul');
    problems.slice(0, 12).forEach(function (p) { ul.appendChild(el('li', { text: p.message || String(p) })); });
    box.appendChild(ul);
  }

  function refreshPreview() {
    var seq = ++previewSeq;
    request('POST', api + '/preview', { guide: guide }).then(function (data) {
      if (seq !== previewSeq) { return; }
      if (!data.ok) { setState(data.error || 'No se pudo actualizar la vista previa', 'error'); return; }
      var y = 0;
      try { y = frame.contentWindow ? frame.contentWindow.scrollY : 0; } catch (e) { y = 0; }
      frame.onload = function () { try { frame.contentWindow.scrollTo(0, y); } catch (e) { /* ignore */ } };
      frame.srcdoc = data.html;
      showProblems(data.problems);
      if (dirty && !saving) { setState(data.problems && data.problems.length ? 'Hay cosas por corregir' : 'Cambios sin guardar', data.problems && data.problems.length ? 'error' : 'dirty'); }
    }).catch(function () {
      if (seq === previewSeq) { setState('Sin conexión. Revisa tu internet.', 'error'); }
    });
  }

  function save() {
    if (saving) { return; }
    saving = true;
    saveBtn.disabled = true;
    setState('Guardando…', '');
    request('PUT', api, { guide: guide }).then(function (data) {
      saving = false;
      if (data.ok) {
        dirty = false;
        saveBtn.disabled = true;
        showProblems([]);
        setState('Guardado. Tu guía ya está publicada.', 'ok');
      } else {
        saveBtn.disabled = false;
        showProblems(data.problems);
        setState(data.error || 'No se pudo guardar', 'error');
        var box = document.getElementById('ed-problems');
        if (box && !box.hidden) { box.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
      }
    }).catch(function () {
      saving = false;
      saveBtn.disabled = false;
      setState('Sin conexión. Tus cambios siguen aquí; intenta guardar otra vez.', 'error');
    });
  }

  saveBtn.addEventListener('click', save);
  window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } });

  Array.prototype.forEach.call(document.querySelectorAll('.ed-tab'), function (b) {
    b.addEventListener('click', function () {
      document.body.setAttribute('data-view', b.getAttribute('data-view'));
      Array.prototype.forEach.call(document.querySelectorAll('.ed-tab'), function (o) { o.classList.toggle('is-on', o === b); });
    });
  });

  function fail(msg) {
    formEl.textContent = '';
    formEl.appendChild(el('p', { class: 'ed-note ed-bad', text: msg }));
    setState('', '');
  }

  if (!key) {
    fail('Este enlace no es válido. Abre el enlace completo que te enviamos.');
    return;
  }
  request('GET', api).then(function (data) {
    if (!data.ok) { fail(data.__status === 404 ? 'Este enlace no es válido. Abre el enlace completo que te enviamos.' : (data.error || 'No se pudo cargar tu guía.')); return; }
    guide = data.guide;
    palettes = data.palettes || [];
    motions = data.motions || [];
    buildForm();
    setState('Todo guardado', 'ok');
    refreshPreview();
  }).catch(function () { fail('No se pudo cargar tu guía. Revisa tu internet y recarga la página.'); });
})();
