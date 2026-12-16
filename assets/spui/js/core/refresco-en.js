// Refresca la zona de un listado justo cuando cambia algo que depende de la
// hora (15/12/2026), sin pedir la página cada 20 s.
//
// La usa Programación: el servidor dice en cuántos segundos empieza o termina
// la próxima regla (HorarioProgramacionService), en un
//     <span hidden data-spui-refrescar-en="N"></span>
// adentro de la zona data-spui-refresh, y acá se programa un único refresco
// para ese momento. Como el span viene con la zona, cada refresco trae el
// próximo plazo y se vuelve a programar.
//
// Con un modal abierto se espera a que se cierre (no se le cambia la lista de
// abajo a quien está editando), igual que el aviso de conexión.
(function () {
    'use strict';

    // Un setTimeout más largo que ~24,8 días se dispara enseguida; el plazo
    // máximo real es la medianoche, así que con esto alcanza y sobra.
    var MAXIMO_MS = 24 * 3600 * 1000;
    var espera = null;
    var pendiente = false;

    function refrescar() {
        var ar = window.spui && window.spui.autoRefresh;
        if (!ar) return;
        if (ar.hayModalAbierto && ar.hayModalAbierto()) { pendiente = true; return; }
        pendiente = false;
        ar.refrescar();
    }

    function programar() {
        if (espera) { clearTimeout(espera); espera = null; }
        var el = document.querySelector('[data-spui-refrescar-en]');
        var seg = el ? parseInt(el.getAttribute('data-spui-refrescar-en'), 10) : 0;
        if (!seg || seg <= 0) return;
        espera = setTimeout(function () { espera = null; refrescar(); }, Math.min(seg * 1000, MAXIMO_MS));
    }

    document.addEventListener('DOMContentLoaded', programar);
    // Cada refresco de la zona trae un plazo nuevo.
    document.addEventListener('spui:refrescado', programar);
    document.addEventListener('spui:modal:cerrado', function () { if (pendiente) refrescar(); });
    // Una pestaña en segundo plano puede atrasar los timers: al volver,
    // auto-refresh.js ya refresca, y eso reprograma.
}());
