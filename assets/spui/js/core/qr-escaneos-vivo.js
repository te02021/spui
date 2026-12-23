// Contador de escaneos de un código QR, en vivo.
//
// El CMS publica en spui/qr/escaneo/{id} en el mismo momento en que alguien
// escanea (QrEscaneoPublisherService); acá el navegador queda suscrito a ese
// topic por WebSocket y actualiza el número solo. No hay ningún timer ni
// ninguna consulta periódica: entre escaneo y escaneo esta página no manda un
// solo byte, que es justo el punto — un QR puede no escanearse en todo el día.
//
// La suscripción existe SÓLO mientras el modal Ver de un contenido QR está
// abierto, y se cancela al cerrarlo. Va por la conexión única de la pestaña
// (core/mqtt-panel.js, diciembre 2026), con el usuario web de sólo lectura.
(function () {
    'use strict';

    var SELECTOR = '[data-spui-qr-escaneos][data-spui-mqtt-topic]';

    var cancelar    = null;
    var topicActual = null;

    function desconectar() {
        if (cancelar) cancelar();
        cancelar    = null;
        topicActual = null;
    }

    // Deja el número nuevo y lo resalta un momento, para que el cambio se note
    // aunque nadie estuviera mirando esa fila exacta.
    function pintar(valor) {
        var el = document.querySelector('[data-spui-qr-escaneos]');
        if (!el || el.textContent.trim() === String(valor)) return;

        el.textContent = valor;
        el.style.transition = 'color .2s ease';
        el.style.color = 'var(--unraf-turquesa, #1CA1A7)';
        el.style.fontWeight = '600';
        setTimeout(function () {
            el.style.color = '';
            el.style.fontWeight = '';
        }, 900);
    }

    function conectar(el) {
        var topic = el.dataset.spuiMqttTopic;
        var mq = window.spui && window.spui.mqtt;
        if (!topic || !mq) return;

        topicActual = topic;
        cancelar = mq.suscribir(topic, function (t, texto) {
            try {
                var datos = JSON.parse(texto);
                if (typeof datos.usos === 'number') pintar(datos.usos);
            } catch (e) { /* payload ajeno o cortado: se ignora */ }
        });
    }

    // El modal reemplaza el contenido de #spuiAbmBody al abrir y lo vacía al
    // cerrar: observar ese nodo cubre los dos casos con una sola regla, sin
    // depender de qué eventos dispare modal.js.
    function sincronizar() {
        var el = document.querySelector(SELECTOR);

        if (!el) { desconectar(); return; }
        if (cancelar && el.dataset.spuiMqttTopic === topicActual) return;

        desconectar();
        conectar(el);
    }

    document.addEventListener('DOMContentLoaded', function () {
        var cuerpo = document.getElementById('spuiAbmBody');
        if (!cuerpo) return;

        new MutationObserver(sincronizar).observe(cuerpo, { childList: true, subtree: true });
        sincronizar();
    });
})();
