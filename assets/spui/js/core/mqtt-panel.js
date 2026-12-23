// Una sola conexión MQTT por pestaña (diciembre 2026).
//
// Con la campana en todas las páginas, cada función en vivo con su propia
// conexión las duplicaba. Esta abre una sola, con el usuario web de sólo
// lectura (los data-* de [data-spui-mqtt-panel], que pone base.html.twig), y
// la comparten:
//   - la campana (core/campana.js, spui/cms/avisos);
//   - los avisos de conexión de los listados (core/conexion-vivo.js);
//   - el contador de escaneos de un QR (core/qr-escaneos-vivo.js).
// La telemetría en vivo sigue con la suya, que existe sólo mientras se mira.
//
//   window.spui.mqtt.suscribir(topic, fn(topic, texto)) → cancelar()
//   window.spui.mqtt.onEstado(fn(conectado, volvio))   (se llama al toque con el estado actual)
//
// Si no hay broker, no se rompe nada: la página funciona, sólo que lo que se
// actualizaba solo hay que recargarlo (la campana, además, pregunta cada 2 min).
(function () {
    'use strict';

    window.spui = window.spui || {};

    var cliente   = null;
    var conectado = false;
    var yaConecto = false;
    var subs      = {};   // topic → [fn]
    var estados   = [];

    // + es un nivel; # es todo lo que sigue.
    function coincide(patron, topic) {
        if (patron === topic) return true;
        var p = patron.split('/'), t = topic.split('/');
        for (var i = 0; i < p.length; i++) {
            if (p[i] === '#') return true;
            if (i >= t.length || (p[i] !== '+' && p[i] !== t[i])) return false;
        }
        return p.length === t.length;
    }

    function avisarEstado(volvio) {
        estados.forEach(function (fn) {
            try { fn(conectado, volvio); } catch (e) { /* una función que falla no corta a las demás */ }
        });
    }

    function suscribir(topic, fn) {
        var nuevo = !subs[topic];
        (subs[topic] = subs[topic] || []).push(fn);
        if (nuevo && cliente && conectado) cliente.subscribe(topic);
        return function cancelar() {
            var lista = subs[topic];
            if (!lista) return;
            var i = lista.indexOf(fn);
            if (i >= 0) lista.splice(i, 1);
            if (!lista.length) {
                delete subs[topic];
                if (cliente && conectado) cliente.unsubscribe(topic);
            }
        };
    }

    function onEstado(fn) {
        estados.push(fn);
        try { fn(conectado, false); } catch (e) { /* idem */ }
    }

    window.spui.mqtt = { suscribir: suscribir, onEstado: onEstado, conectado: function () { return conectado; } };

    var el = document.querySelector('[data-spui-mqtt-panel]');
    if (!el || typeof mqtt === 'undefined') return;

    cliente = mqtt.connect(el.dataset.spuiMqttUrl, {
        username: el.dataset.spuiMqttUsuario,
        password: el.dataset.spuiMqttPassword,
        // Sufijo aleatorio: dos pestañas con el mismo id se echarían entre sí.
        clientId: 'spui-web-' + Math.random().toString(16).slice(2, 10),
        clean: true,
        connectTimeout: 5000,
        reconnectPeriod: 5000
    });

    cliente.on('connect', function () {
        var topics = Object.keys(subs);
        if (topics.length) cliente.subscribe(topics);
        conectado = true;
        // volvio: el socket se había cortado y pudo perderse un aviso (se
        // publican sin retain). Quien escucha se pone al día.
        avisarEstado(yaConecto);
        yaConecto = true;
    });

    function caido() {
        if (!conectado) return;
        conectado = false;
        avisarEstado(false);
    }
    cliente.on('close', caido);
    cliente.on('offline', caido);

    cliente.on('message', function (topic, payload) {
        var texto = payload ? payload.toString() : '';
        Object.keys(subs).forEach(function (patron) {
            if (!coincide(patron, topic)) return;
            subs[patron].slice().forEach(function (fn) {
                try { fn(topic, texto); } catch (e) { /* idem */ }
            });
        });
    });

    // Sin manejador, mqtt.js tira cada reintento como excepción no capturada.
    cliente.on('error', function () {});

    // Cerrar prolijo al irse de la página: no dejar sesiones colgadas en el
    // broker hasta que venza el keepalive.
    window.addEventListener('pagehide', function () {
        try { cliente.end(true); } catch (e) { /* ya estaba cerrado */ }
    });
}());
