// La campana del encabezado (diciembre 2026, etapa 4 de las notificaciones).
//
// El número (lo que este usuario no leyó) viene en el HTML. Después se
// actualiza solo, sin recargar y sin sonido:
//   - cuando llega la señal spui/cms/avisos (AvisoPublisherService), se pide
//     el contador (~50 bytes). Antes se espera de 0 a 2 s al azar, para que
//     muchas pestañas no pidan todas en el mismo instante; con la pestaña
//     oculta se deja para cuando vuelva; una señal con la misma versión que
//     ya se vio se ignora;
//   - sólo mientras no haya conexión con el broker, se pregunta cada 2 min.
// Mientras el broker anda y nada cambia, la campana no manda un solo pedido.
//
// El panel se pide al abrirlo, y otra vez si llega la señal con él abierto.
(function () {
    'use strict';

    var TOPIC = 'spui/cms/avisos';
    var SIN_BROKER_MS = 120000;

    var raiz = document.querySelector('[data-spui-campana]');
    if (!raiz) return;

    var btn    = raiz.querySelector('[data-spui-desp]');
    var cuenta = raiz.querySelector('[data-spui-campana-cuenta]');
    var icono  = raiz.querySelector('[data-spui-campana-icono]');
    var cuerpo = raiz.querySelector('[data-spui-campana-cuerpo]');

    var versionVista = parseInt(raiz.dataset.spuiCampanaV, 10) || 0;
    var miUsuario    = parseInt(raiz.dataset.spuiCampanaUsuario, 10) || 0;
    // Esta pestaña: al marcar como leído se manda, y su propia señal se ignora
    // (ya está al día).
    var miPestana    = Math.random().toString(36).slice(2, 12);
    var pendiente    = false;
    var espera       = null;
    var sondeo       = null;

    function token() {
        var meta = document.querySelector('meta[name="spui-csrf-token"]');
        return meta ? meta.content : '';
    }

    function abierto() { return btn.getAttribute('aria-expanded') === 'true'; }

    function pintar(c) {
        var n = c.no_leidos || 0;
        versionVista = Math.max(versionVista, c.v || 0);
        btn.classList.toggle('is-grave', n > 0 && c.urgentes > 0);
        btn.classList.toggle('is-hay', n > 0 && !c.urgentes);
        cuenta.textContent = n > 99 ? '99+' : String(n);
        cuenta.hidden = n === 0;
        icono.src = n ? raiz.dataset.spuiIconoCon : raiz.dataset.spuiIconoSin;
        btn.setAttribute('aria-label', n ? (n === 1 ? '1 aviso sin leer' : n + ' avisos sin leer') : 'Avisos: ninguno sin leer');
    }

    function pedirContador() {
        if (document.hidden) { pendiente = true; return; }
        pendiente = false;
        fetch(raiz.dataset.spuiCampanaContador, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, cache: 'no-store' })
            .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
            .then(pintar)
            .catch(function () { /* queda el número anterior: la próxima señal lo pone al día */ });
        if (abierto()) pedirPanel();
    }

    function pedirPanel() {
        fetch(raiz.dataset.spuiCampanaPanel, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, cache: 'no-store' })
            .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); })
            .then(function (html) {
                cuerpo.innerHTML = html;
                if (window.spui.actualizarTiempos) window.spui.actualizarTiempos();
            })
            .catch(function () {
                cuerpo.innerHTML = '<p class="spui-campana-vacio">No se pudieron cargar los avisos. Probá de nuevo en un momento.</p>';
            });
    }

    function alLlegarSenal(topic, texto) {
        var datos = {};
        try { datos = JSON.parse(texto) || {}; } catch (e) { /* sin datos: se pide igual */ }
        if (datos.leidos !== undefined) {
            // Alguien marcó avisos como leídos: sólo le importa a sus propias
            // pestañas (leído es de cada uno).
            if (datos.leidos !== miUsuario || datos.pestana === miPestana) return;
        } else if (datos.v && datos.v <= versionVista) {
            return;
        }
        if (espera) return;
        espera = setTimeout(function () { espera = null; pedirContador(); }, Math.random() * 2000);
    }

    document.addEventListener('visibilitychange', function () {
        if (!document.hidden && pendiente) pedirContador();
    });

    // Al abrir el panel (desplegable.js cambia aria-expanded con el clic).
    btn.addEventListener('click', function () {
        setTimeout(function () { if (abierto()) pedirPanel(); }, 0);
    });

    // Tocar un aviso: queda leído y se sigue al enlace. keepalive para que el
    // pedido llegue aunque la página ya se esté yendo.
    cuerpo.addEventListener('click', function (e) {
        var a = e.target.closest('[data-spui-aviso-leer]');
        if (!a) return;
        var fd = new FormData();
        fd.append('_token', token());
        fd.append('_pestana', miPestana);
        try {
            fetch(a.dataset.spuiAvisoLeer, { method: 'POST', body: fd, keepalive: true, headers: { 'X-Requested-With': 'XMLHttpRequest' } });
        } catch (err) { /* se va igual: sigue sin leer */ }
    });

    cuerpo.addEventListener('click', function (e) {
        var b = e.target.closest('[data-spui-avisos-leidos]');
        if (!b) return;
        e.preventDefault();
        b.disabled = true;
        var fd = new FormData();
        fd.append('_token', token());
        fd.append('_pestana', miPestana);
        fetch(b.dataset.spuiAvisosLeidos, { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.json(); })
            .then(function (c) {
                if (c.success === false) throw new Error(c.message || '');
                pintar(c);
                pedirPanel();
            })
            .catch(function (err) {
                b.disabled = false;
                window.spui.showFlash((err && err.message) || 'No se pudo marcar como leído. Probá de nuevo.', 'error');
            });
    });

    // Con broker: sólo la señal. Sin broker: cada 2 min, hasta que vuelva.
    function sinBroker(activo) {
        if (activo && !sondeo) sondeo = setInterval(pedirContador, SIN_BROKER_MS);
        if (!activo && sondeo) { clearInterval(sondeo); sondeo = null; }
    }

    if (window.spui.mqtt && document.querySelector('[data-spui-mqtt-panel]')) {
        window.spui.mqtt.suscribir(TOPIC, alLlegarSenal);
        window.spui.mqtt.onEstado(function (conectado, volvio) {
            sinBroker(!conectado);
            // Volvió la conexión: pudo perderse una señal en el medio.
            if (conectado && volvio) pedirContador();
        });
    } else {
        sinBroker(true);
    }
}());
