/*
 * Inventario Fácil — comportamiento del front (celular primero).
 * Sin dependencias externas.
 */
(function () {
  'use strict';

  var $ = function (sel, ctx) { return (ctx || document).querySelector(sel); };
  var $$ = function (sel, ctx) { return Array.prototype.slice.call((ctx || document).querySelectorAll(sel)); };

  // ----------------------------------------------------------------------
  // Registro de errores JS (solo usuarios con sesión; el servidor lo valida)
  // ----------------------------------------------------------------------
  window.addEventListener('error', function (ev) {
    if (typeof invfacil_ajax === 'undefined') { return; }
    try {
      var fd = new FormData();
      fd.append('action', 'invfacil_log_js_error');
      fd.append('nonce', invfacil_ajax.nonce);
      fd.append('error_msg', String(ev.message || 'error') + ' en línea ' + (ev.lineno || '?'));
      fetch(invfacil_ajax.url, { method: 'POST', body: fd, credentials: 'same-origin' }).catch(function () {});
    } catch (e) { /* nada */ }
  });

  function aviso(contenedor, texto, clase) {
    var viejo = $('.invf-aviso-js', contenedor);
    if (viejo) { viejo.remove(); }
    var d = document.createElement('div');
    d.className = (clase || 'inv-msj-warn') + ' invf-aviso-js';
    d.setAttribute('role', 'alert');
    d.textContent = texto;
    contenedor.insertBefore(d, contenedor.firstChild);
    d.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }

  function storage() {
    try { return window.localStorage; } catch (e) { return null; }
  }

  // ----------------------------------------------------------------------
  // Botón "Sumar": el mismo producto aparece en varias partes de la cocina;
  // en vez de reemplazar lo contado, suma la nueva cantidad encontrada.
  // ----------------------------------------------------------------------
  function parseNumeroLocal(v) {
    v = String(v || '').replace(/[^\d.,\-]/g, '');
    var ultimoPunto = v.lastIndexOf('.'), ultimaComa = v.lastIndexOf(',');
    if (ultimoPunto !== -1 && ultimaComa !== -1) {
      v = (ultimaComa > ultimoPunto) ? v.replace(/\./g, '').replace(',', '.') : v.replace(/,/g, '');
    } else {
      v = v.replace(',', '.');
    }
    var n = parseFloat(v);
    return isNaN(n) ? 0 : n;
  }

  // Busca el <select> de "Unidad" del mismo producto (columna hermana en el mismo .invf-row).
  function selectUnidadDe(envoltorio) {
    var fila = envoltorio.closest('.invf-row');
    return fila ? $('.invf-select', fila) : null;
  }

  function abrirSumador(boton) {
    var envoltorio = boton.closest('.invf-cant-wrap');
    if (!envoltorio) { return; }
    var principal = $('.invf-input-cant', envoltorio);
    var selectPrincipal = selectUnidadDe(envoltorio);
    var existente = envoltorio.parentNode.querySelector('.invf-sumador');
    if (existente) { existente.remove(); if (existente.__boton === boton) { return; } }

    var fila = document.createElement('div');
    fila.className = 'invf-sumador';
    fila.__boton = boton;
    fila.innerHTML =
      '<input type="text" inputmode="decimal" pattern="[0-9.,]+" class="invf-input invf-input-sumar" placeholder="Cantidad encontrada aquí" autocomplete="off">' +
      '<select class="invf-select invf-select-sumar"></select>' +
      '<button type="button" class="invf-btn invf-btn-success invf-btn-sm" data-invf-confirmar-sumar>Sumar</button>' +
      '<button type="button" class="invf-btn invf-btn-ghost invf-btn-sm" data-invf-cancelar-sumar>Cancelar</button>';
    envoltorio.parentNode.insertBefore(fila, envoltorio.nextSibling);

    var campo = $('.invf-input-sumar', fila);
    var selSum = $('.invf-select-sumar', fila);
    if (selectPrincipal) {
      selSum.innerHTML = selectPrincipal.innerHTML;
      // Por defecto sugiere una unidad distinta a la principal (p. ej. "Trago" en vez de "Unidad"),
      // ya que lo más común es que lo recién encontrado esté en otra unidad.
      selSum.selectedIndex = selSum.options.length > 1 ? 1 : 0;
    }
    campo.focus();

    var confirmar = function () {
      var cantidadIngresada = parseNumeroLocal(campo.value);
      var factor = 1;
      if (selectPrincipal && selSum.options.length) {
        var unidadBase = (selectPrincipal.value || '').toUpperCase();
        var unidadSuma = (selSum.value || '').toUpperCase();
        if (unidadBase !== '' && unidadSuma !== '' && unidadBase !== unidadSuma) {
          var tabla = (window.invfacil_conversiones || {})[unidadBase];
          var hallado = tabla && Object.prototype.hasOwnProperty.call(tabla, unidadSuma) ? tabla[unidadSuma] : null;
          if (hallado === null) {
            aviso(fila, 'No hay una conversión configurada entre "' + selSum.value + '" y "' + selectPrincipal.value + '". Cree esa conversión en el panel de conversiones o sume en la misma unidad.', 'inv-msj-error');
            return;
          }
          factor = hallado;
        }
      }
      var equivalente = cantidadIngresada * factor;
      var total = parseNumeroLocal(principal.value) + equivalente;
      principal.value = (Math.round(total * 10000) / 10000).toString();
      principal.dispatchEvent(new Event('input', { bubbles: true }));
      fila.remove();
    };
    $('[data-invf-confirmar-sumar]', fila).addEventListener('click', confirmar);
    $('[data-invf-cancelar-sumar]', fila).addEventListener('click', function () { fila.remove(); });
    campo.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); confirmar(); } });
  }

  document.addEventListener('click', function (e) {
    var boton = e.target.closest('[data-invf-sumar]');
    if (boton) { e.preventDefault(); abrirSumador(boton); }
  });


  // ----------------------------------------------------------------------
  // Firma en pantalla táctil
  // ----------------------------------------------------------------------
  function Pad(canvas) {
    var self = this;
    this.canvas = canvas;
    this.ctx = canvas.getContext('2d');
    this.largo = 0;
    this.dibujando = false;
    this.ultimo = null;
    this.ajustar();

    canvas.addEventListener('pointerdown', function (e) {
      e.preventDefault();
      self.dibujando = true;
      self.ultimo = self.pos(e);
      try { canvas.setPointerCapture(e.pointerId); } catch (x) { /* nada */ }
      self.punto(self.ultimo);
    });
    canvas.addEventListener('pointermove', function (e) {
      if (!self.dibujando) { return; }
      e.preventDefault();
      var p = self.pos(e);
      self.trazo(self.ultimo, p);
      self.ultimo = p;
    });
    var fin = function () { self.dibujando = false; self.ultimo = null; };
    canvas.addEventListener('pointerup', fin);
    canvas.addEventListener('pointercancel', fin);
    canvas.addEventListener('pointerleave', fin);
    window.addEventListener('resize', function () { self.ajustar(true); });
  }

  Pad.prototype.estilo = function () {
    this.ctx.lineWidth = 2.6;
    this.ctx.lineCap = 'round';
    this.ctx.lineJoin = 'round';
    this.ctx.strokeStyle = '#0f172a';
    this.ctx.fillStyle = '#0f172a';
  };

  Pad.prototype.ajustar = function (conservar) {
    var c = this.canvas;
    var w = c.clientWidth, h = c.clientHeight;
    if (!w || !h) { return; }
    if (conservar && c.width === Math.round(w * (window.devicePixelRatio || 1))) { return; }
    var previo = (conservar && this.largo > 0) ? c.toDataURL() : null;
    var dpr = window.devicePixelRatio || 1;
    c.width = Math.round(w * dpr);
    c.height = Math.round(h * dpr);
    this.ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    this.estilo();
    if (previo) {
      var img = new Image(), self = this;
      img.onload = function () { self.ctx.drawImage(img, 0, 0, w, h); };
      img.src = previo;
    }
  };

  Pad.prototype.pos = function (e) {
    var r = this.canvas.getBoundingClientRect();
    return { x: e.clientX - r.left, y: e.clientY - r.top };
  };
  Pad.prototype.punto = function (p) {
    this.ctx.beginPath();
    this.ctx.arc(p.x, p.y, 1.3, 0, Math.PI * 2);
    this.ctx.fill();
    this.largo += 2;
  };
  Pad.prototype.trazo = function (a, b) {
    this.ctx.beginPath();
    this.ctx.moveTo(a.x, a.y);
    this.ctx.lineTo(b.x, b.y);
    this.ctx.stroke();
    this.largo += Math.hypot(b.x - a.x, b.y - a.y);
  };
  Pad.prototype.limpiar = function () {
    this.ctx.save();
    this.ctx.setTransform(1, 0, 0, 1, 0, 0);
    this.ctx.clearRect(0, 0, this.canvas.width, this.canvas.height);
    this.ctx.restore();
    this.largo = 0;
  };
  Pad.prototype.conFirma = function () { return this.largo >= 60; };
  Pad.prototype.dataURL = function () { return this.canvas.toDataURL('image/png'); };

  function iniciarFirmas(form) {
    var pads = [];
    $$('canvas[data-invf-pad]', form).forEach(function (cv) {
      var pad = new Pad(cv);
      pad.destino = cv.getAttribute('data-invf-pad');
      cv.__pad = pad;
      pads.push(pad);
      var limpiar = $('[data-invf-limpiar]', cv.parentNode);
      if (limpiar) { limpiar.addEventListener('click', function () { pad.limpiar(); }); }
    });
    form.__pads = pads;
  }

  function validarFirmas(form) {
    var pads = form.__pads || [];
    for (var i = 0; i < pads.length; i++) {
      if (!pads[i].conFirma()) {
        aviso(form, '⚠️ Ambas firmas son obligatorias. Firme con el dedo dentro de cada recuadro.');
        pads[i].canvas.scrollIntoView({ behavior: 'smooth', block: 'center' });
        return false;
      }
    }
    pads.forEach(function (p) {
      var campo = $('input[name="' + p.destino + '"]', form);
      if (campo) { campo.value = p.dataURL(); }
    });
    return true;
  }

  // ----------------------------------------------------------------------
  // Filas dinámicas a partir de <template>
  // ----------------------------------------------------------------------
  function clonarPlantilla(tplId, idx) {
    var tpl = document.getElementById(tplId);
    if (!tpl) { return null; }
    var cont = document.createElement('div');
    cont.innerHTML = tpl.innerHTML.replace(/__IDX__/g, String(idx));
    return cont.firstElementChild;
  }

  // ----------------------------------------------------------------------
  // Flujo del verificador: borrador local + respaldo + envío
  // ----------------------------------------------------------------------
  function iniciarConteo(form) {
    var raiz = form.closest('.invf-conteo');
    var conteoId = raiz ? raiz.getAttribute('data-conteo') : '';
    var claveBorrador = 'invfacil_borrador_' + conteoId;
    var contNuevos = document.getElementById('contenedor-nuevos-productos');
    var nuevoIdx = 0;
    var indices = [];

    function agregarNuevo(idx) {
      var nodo = clonarPlantilla('tpl-nuevo-producto', idx);
      if (nodo && contNuevos) { contNuevos.appendChild(nodo); indices.push(idx); }
    }

    function guardarBorrador() {
      var st = storage();
      if (!st) { return; }
      var datos = {};
      $$('input:not([type="hidden"]):not([type="search"]), select, textarea', form).forEach(function (el) {
        if (el.name) { datos[el.name] = el.value; }
      });
      try { st.setItem(claveBorrador, JSON.stringify({ data: datos, nuevos: indices, idx: nuevoIdx })); } catch (e) { /* cuota */ }
    }

    function cargarBorrador() {
      var st = storage();
      var crudo = st && st.getItem(claveBorrador);
      if (!crudo) { return; }
      try {
        var b = JSON.parse(crudo);
        nuevoIdx = b.idx || 0;
        (b.nuevos || []).forEach(function (i) { agregarNuevo(i); });
        Object.keys(b.data || {}).forEach(function (n) {
          var el = form.querySelector('[name="' + n.replace(/"/g, '\\"') + '"]');
          if (el) { el.value = b.data[n]; }
        });
        var nota = document.createElement('div');
        nota.className = 'inv-msj-ok';
        nota.textContent = '💾 Se restauró su borrador automáticamente.';
        form.insertBefore(nota, form.firstChild);
        setTimeout(function () { nota.remove(); }, 6000);
      } catch (e) { /* borrador dañado: se ignora */ }
    }

    var btnAgregar = document.getElementById('btn-agregar-producto');
    if (btnAgregar) {
      btnAgregar.addEventListener('click', function () {
        nuevoIdx++;
        agregarNuevo(nuevoIdx);
        guardarBorrador();
        var ultimo = contNuevos && contNuevos.lastElementChild;
        if (ultimo) { ultimo.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
      });
    }
    form.addEventListener('click', function (e) {
      var q = e.target.closest('[data-invf-quitar]');
      if (!q) { return; }
      var caja = q.closest('.invf-producto');
      if (caja) {
        var m = caja.innerHTML.match(/nuevos_items\[(\d+)\]/);
        if (m) { indices = indices.filter(function (i) { return String(i) !== m[1]; }); }
        caja.remove();
        guardarBorrador();
      }
    });
    form.addEventListener('input', guardarBorrador);
    form.addEventListener('change', guardarBorrador);
    cargarBorrador();

    function leerFilas() {
      var filas = [];
      $$('.invf-producto', form).forEach(function (caja) {
        var d = { id: '', cod: '', nom: '', cant: '', und: '', f: '', obs: '' };
        var t = $('.invf-producto-titulo', caja);
        d.nom = t ? t.textContent.replace(/^✨\s*/, '').trim() : '';
        $$('input, select, textarea', caja).forEach(function (i) {
          var m = i.name.match(/^(items|nuevos_items)\[(\d+)\]\[(\w+)\]$/);
          if (!m) { return; }
          if (m[1] === 'items') { d.id = m[2]; }
          if (m[3] === 'codigo') { d.cod = i.value; }
          else if (m[3] === 'cantidad') { d.cant = i.value; }
          else if (m[3] === 'unidad_conteo') { d.und = i.value; }
          else if (m[3] === 'fecha_vencimiento') { d.f = i.value; }
          else if (m[3] === 'observaciones') { d.obs = i.value; }
          else if (m[3] === 'nombre_producto') {
            var partes = i.value.split(' - ');
            d.cod = partes.shift().trim();
            d.nom = partes.join(' - ').trim() || d.cod;
          }
        });
        filas.push(d);
      });
      return filas;
    }

    function csvCelda(v) { return '"' + String(v).replace(/"/g, '""') + '"'; }

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (form.__enviando) { return; }

      var suma = 0;
      $$('input[name*="[cantidad]"]', form).forEach(function (inp) {
        var v = parseFloat(String(inp.value).replace(',', '.').replace(/[^\d.\-]/g, ''));
        if (!isNaN(v)) { suma += v; }
      });
      if (suma <= 0) {
        aviso(form, '🛡️ BLOQUEO DE SEGURIDAD: el inventario está completamente vacío (suma total = 0). Si hay un error de visualización, use el buscador.', 'inv-msj-error');
        return;
      }
      if (!window.confirm('¿Revisó bien las cantidades?')) { return; }

      var intento = $('input[name="intento_actual"]', form).value;
      var csv = '\uFEFFID_Item,Codigo,Nombre,Cantidad,Unidad,Fecha,Observaciones,Intento\n';
      leerFilas().forEach(function (d) {
        csv += [d.id, csvCelda(d.cod), csvCelda(d.nom), csvCelda(d.cant), csvCelda(d.und), csvCelda(d.f), csvCelda(d.obs), csvCelda(intento)].join(',') + '\n';
      });
      var url = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8;' }));
      var archivo = 'Respaldo_Inv_' + conteoId + '_Intento_' + intento + '.csv';

      var btn = $('.inv-btn-enviar', form);
      if (btn) { btn.style.display = 'none'; }
      var viejo = document.getElementById('caja-rescate-movil');
      if (viejo) { viejo.remove(); }

      var caja = document.createElement('div');
      caja.id = 'caja-rescate-movil';
      caja.className = 'invf-rescate';
      caja.innerHTML =
        '<h3>🛡️ Paso de seguridad</h3>' +
        '<p>Para no perder datos si falla el internet, descargue su respaldo antes de enviar.</p>' +
        '<a class="invf-btn invf-btn-info invf-btn-block invf-btn-lg" id="btn-respaldo" download="' + archivo + '" href="' + url + '">1. 📥 Descargar respaldo</a>' +
        '<button type="button" class="invf-btn invf-btn-primary invf-btn-block invf-btn-lg" id="btn-enviar-final" style="display:none">2. 📤 Enviar al sistema</button>';
      form.appendChild(caja);
      caja.scrollIntoView({ behavior: 'smooth', block: 'center' });

      $('#btn-respaldo', caja).addEventListener('click', function () {
        this.textContent = '✅ Respaldo descargado';
        this.classList.add('is-hecho');
        $('#btn-enviar-final', caja).style.display = 'block';
      });
      $('#btn-enviar-final', caja).addEventListener('click', function () {
        enviarFinal(this, caja);
      });
    });

    function enviarFinal(btn, caja) {
      if (form.__enviando) { return; }
      form.__enviando = true;
      btn.textContent = '⏳ Transmitiendo datos…';
      btn.disabled = false;
      btn.style.pointerEvents = 'none';
      btn.style.opacity = '0.7';
      caja.style.opacity = '0.7';

      // Los ítems existentes viajan empaquetados en un solo campo JSON.
      var maleta = {};
      $$('.invf-producto', form).forEach(function (caja2) {
        var m = caja2.innerHTML.match(/name="items\[(\d+)\]\[codigo\]"/);
        if (!m) { return; }
        var id = m[1];
        var g = function (n) { var el = caja2.querySelector('[name="items[' + id + '][' + n + ']"]'); return el ? el.value : ''; };
        maleta[id] = { codigo: g('codigo'), cantidad: g('cantidad') || '0', unidad_conteo: g('unidad_conteo') || 'Unidad', fecha_vencimiento: g('fecha_vencimiento'), observaciones: g('observaciones') };
        $$('input, select, textarea', caja2).forEach(function (i) { if (i.name.indexOf('items[') === 0) { i.disabled = true; } });
      });

      [['maleta_json', JSON.stringify(maleta)], ['invfacil_enviar_firma', '1']].forEach(function (par) {
        var h = document.createElement('input');
        h.type = 'hidden'; h.name = par[0]; h.value = par[1];
        form.appendChild(h);
      });
      setTimeout(function () { HTMLFormElement.prototype.submit.call(form); }, 250);
    }
  }

  // ----------------------------------------------------------------------
  // Arranque
  // ----------------------------------------------------------------------
  document.addEventListener('DOMContentLoaded', function () {

    // Buscador de productos
    $$('[data-invf-filtro]').forEach(function (inp) {
      var sel = inp.getAttribute('data-invf-filtro');
      inp.addEventListener('input', function () {
        var q = inp.value.toLowerCase().trim();
        $$(sel).forEach(function (el) {
          var n = el.getAttribute('data-nombre') || '';
          el.style.display = (n.indexOf(q) !== -1 || n === 'nuevo') ? '' : 'none';
        });
      });
    });

    // Campo de cantidad: limpia el 0 al enfocar
    document.addEventListener('focusin', function (e) {
      if (e.target.matches && e.target.matches('[data-invf-cero]') && (e.target.value === '0' || e.target.value === '0.0')) { e.target.value = ''; }
    });
    document.addEventListener('focusout', function (e) {
      if (e.target.matches && e.target.matches('[data-invf-cero]') && e.target.value.trim() === '') { e.target.value = '0'; }
    });

    // Pestañas
    $$('[data-invf-tab]').forEach(function (b) {
      b.addEventListener('click', function () {
        $$('.invf-panel').forEach(function (p) { p.classList.remove('is-active'); });
        $$('[data-invf-tab]').forEach(function (t) { t.classList.remove('is-active'); });
        var panel = document.getElementById(b.getAttribute('data-invf-tab'));
        if (panel) { panel.classList.add('is-active'); }
        b.classList.add('is-active');
      });
    });

    // Filtros del histórico
    var hist = $$('[data-invf-hist]');
    if (hist.length) {
      var filtrar = function () {
        var sede = ($('#filtro-sede-hist').value || '').toLowerCase();
        var fecha = $('#filtro-fecha-hist').value;
        $$('.invf-fila-hist').forEach(function (f) {
          var ok = (!sede || f.getAttribute('data-sede') === sede) && (!fecha || f.getAttribute('data-fecha') === fecha);
          f.style.display = ok ? '' : 'none';
        });
      };
      hist.forEach(function (el) { el.addEventListener('change', filtrar); });
    }

    // Filas de traslado
    var btnFila = document.getElementById('btn-agregar-fila');
    if (btnFila) {
      var idxFila = 1;
      btnFila.addEventListener('click', function () {
        var nodo = clonarPlantilla('tpl-fila-traslado', idxFila++);
        var cont = document.getElementById('traslado-items-container');
        if (nodo && cont) { cont.appendChild(nodo); $('input', nodo).focus(); }
      });
      var contFilas = document.getElementById('traslado-items-container');
      if (contFilas) {
        contFilas.addEventListener('click', function (e) {
          var q = e.target.closest('[data-invf-quitar]');
          if (q) { q.closest('.invf-fila-producto').remove(); }
        });
      }
    }

    // Formularios con firma
    $$('form[data-invf-firmas]').forEach(iniciarFirmas);

    // Flujo del verificador
    $$('form[data-invf-conteo]').forEach(iniciarConteo);

    // Confirmaciones, firmas y bloqueo de doble envío
    document.addEventListener('submit', function (e) {
      var form = e.target;
      if (!form.matches || form.hasAttribute('data-invf-conteo')) { return; }

      var conf = form.getAttribute('data-confirmar');
      if (conf && !window.confirm(conf)) { e.preventDefault(); return; }

      if (form.hasAttribute('data-invf-firmas') && !validarFirmas(form)) { e.preventDefault(); return; }

      var bloqueo = form.getAttribute('data-invf-bloquear');
      if (bloqueo !== null) {
        if (form.__enviado) { e.preventDefault(); return; }
        form.__enviado = true;
        $$('button[type="submit"]', form).forEach(function (b) {
          b.setAttribute('aria-busy', 'true');
          b.classList.add('is-ocupado');
          b.style.pointerEvents = 'none';
          if (bloqueo) { b.textContent = '⏳ ' + bloqueo; }
        });
      }
    });

    // Al volver con el botón "atrás" no deben quedar formularios bloqueados
    window.addEventListener('pageshow', function (e) {
      if (e.persisted) {
        $$('form').forEach(function (f) { f.__enviado = false; });
        $$('.is-ocupado').forEach(function (b) { b.classList.remove('is-ocupado'); b.style.pointerEvents = ''; b.removeAttribute('aria-busy'); });
      }
    });
  });
})();
