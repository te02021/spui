// "Entendido" en el modal del reinicio (20/12/2026).
//
// Un reinicio que terminó con un problema deja un chip en la tarjeta hasta que
// alguien lo marca como visto. El botón está adentro del contenido que
// conexion-vivo.js reemplaza con cada aviso, así que el clic se escucha en el
// documento y no en el botón (uno nuevo seguiría andando).
//
// No pasa por data-spui-action: ese abre una confirmación encima del modal, y
// acá no hay nada que confirmar.
(function () {
    'use strict';

    function token() {
        var meta = document.querySelector('meta[name="spui-csrf-token"]');
        return meta ? meta.content : '';
    }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('[data-spui-visto]') : null;
        if (!btn || btn.disabled) return;
        e.preventDefault();
        btn.disabled = true;
        btn.classList.add('spui-btn-submitting');

        var fd = new FormData();
        fd.append('_token', token());
        fetch(btn.dataset.spuiVisto, {
            method: 'POST',
            body: fd,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.success === false) throw new Error(data.message || '');
                if (window.spui.closeModal) window.spui.closeModal();
                if (window.spui.refreshTable) window.spui.refreshTable();
            })
            .catch(function (err) {
                btn.disabled = false;
                btn.classList.remove('spui-btn-submitting');
                window.spui.showFlash((err && err.message) || 'No se pudo marcar como visto. Probá de nuevo.', 'error');
            });
    });
}());
