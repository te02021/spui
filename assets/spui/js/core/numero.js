// Campos numéricos con botones − y + (04/12/2026), en lugar de las flechitas del
// navegador, que son chicas, distintas en cada navegador e incómodas con el dedo.
//
// Se aplica solo a los input[type=number] dentro de un .spui-form. El <input> sigue
// siendo el mismo: se puede escribir el número, las flechas del teclado siguen
// andando y es el que viaja en el formulario. Los botones respetan min, max y step,
// y mantenerlos apretados repite el paso. Cada cambio dispara 'input' y 'change',
// así que validacion-vivo.js y duracion-minutos.js se enteran como si se tipeara.
//
// Un campo vacío que significa algo (la duración vacía es "Permanente") no se
// llena con −: sólo + lo lleva al mínimo.
(function () {
    'use strict';

    var ESPERA_REPETIR_MS = 450;
    var CADA_REPETIR_MS = 70;
    var SVG = {
        menos: '<svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M3 8h10"/></svg>',
        mas: '<svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M3 8h10M8 3v10"/></svg>'
    };

    function limite(input, attr, defecto) {
        var v = input.getAttribute(attr);
        return v === null || v === '' || isNaN(Number(v)) ? defecto : Number(v);
    }

    function valor(input) {
        var t = (input.value || '').trim();
        return t === '' || isNaN(Number(t)) ? null : Number(t);
    }

    function pintar(input) {
        var w = input._spuiNumero;
        if (!w) return;
        var v = valor(input);
        var apagado = input.disabled || input.readOnly;
        w.menos.disabled = apagado || v === null || v <= limite(input, 'min', -Infinity);
        w.mas.disabled = apagado || (v !== null && v >= limite(input, 'max', Infinity));
    }

    /** Un paso hacia arriba (+1) o hacia abajo (-1). Devuelve false si no cambió nada. */
    function paso(input, dir) {
        var min = limite(input, 'min', -Infinity);
        var max = limite(input, 'max', Infinity);
        var step = limite(input, 'step', 1) || 1;
        var v = valor(input);
        var nuevo;
        if (v === null) {
            if (dir < 0) return false;
            nuevo = isFinite(min) ? min : 0;
        } else {
            nuevo = v + dir * step;
        }
        nuevo = Math.min(max, Math.max(min, nuevo));
        if (v !== null && nuevo === v) return false;
        input.value = String(nuevo);
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
        pintar(input);
        return true;
    }

    function boton(input, dir) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'spui-numero-btn spui-numero-' + (dir < 0 ? 'menos' : 'mas');
        // Fuera del orden de tabulación: con el teclado se usan las flechas del propio campo.
        b.tabIndex = -1;
        b.setAttribute('aria-label', dir < 0 ? 'Restar' : 'Sumar');
        if (input.id) b.setAttribute('aria-controls', input.id);
        b.innerHTML = dir < 0 ? SVG.menos : SVG.mas;

        var espera = null, repetir = null;
        function parar() {
            clearTimeout(espera); clearInterval(repetir);
            espera = repetir = null;
        }
        b.addEventListener('pointerdown', function (e) {
            if (e.button !== 0 || b.disabled) return;
            e.preventDefault();   // que el foco no salte al botón ni se seleccione texto
            parar();
            if (!paso(input, dir)) return;
            espera = setTimeout(function () {
                repetir = setInterval(function () { if (!paso(input, dir)) parar(); }, CADA_REPETIR_MS);
            }, ESPERA_REPETIR_MS);
        });
        ['pointerup', 'pointerleave', 'pointercancel', 'blur'].forEach(function (ev) { b.addEventListener(ev, parar); });
        // Activado sin puntero (un lector de pantalla, por ejemplo).
        b.addEventListener('click', function (e) { if (e.detail === 0) paso(input, dir); });
        return b;
    }

    function mejorar(input) {
        if (input._spuiNumero) return;
        var envoltura = document.createElement('div');
        envoltura.className = 'spui-numero';
        input.parentNode.insertBefore(envoltura, input);
        var menos = boton(input, -1), mas = boton(input, 1);
        envoltura.appendChild(menos);
        envoltura.appendChild(input);
        envoltura.appendChild(mas);
        input._spuiNumero = { menos: menos, mas: mas };
        pintar(input);
    }

    function iniciar(raiz) {
        (raiz || document).querySelectorAll('.spui-form input[type="number"]').forEach(mejorar);
    }

    document.addEventListener('DOMContentLoaded', function () { iniciar(); });
    document.addEventListener('spui:modal:loaded', function (e) { iniciar(e.target); });
    document.addEventListener('input', function (e) {
        if (e.target && e.target._spuiNumero) pintar(e.target);
    });
}());
