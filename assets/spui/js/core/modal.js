// Motor de modales ABM (alta/baja/modificación) por AJAX.
// Tras inyectar el HTML de un form dispara `spui:modal:loaded` para que otros
// módulos (switch-toggle, content-type-fields) inicialicen su estado.
(function () {
    document.addEventListener('DOMContentLoaded', function () {
        var overlay = document.getElementById('spuiAbmOverlay');
        if (!overlay) return;

        var modal   = document.getElementById('spuiAbmModal');
        var titleEl = document.getElementById('spuiAbmTitle');
        var bodyEl  = document.getElementById('spuiAbmBody');
        var closeEl = document.getElementById('spuiAbmClose');
        var volverEl = document.getElementById('spuiAbmVolver');
        var closeTimer = null;

        // A qué vista vuelve el botón "Volver" del encabezado: sólo cuando esta vista
        // reemplazó a otra desde un botón con data-spui-volver (los ítems de un cronograma
        // abiertos desde su modal Ver). Abierta de cualquier otra forma, no hay Volver.
        var volverA = null;
        function mostrarVolver(destino) {
            volverA = destino || null;
            if (volverEl) volverEl.hidden = !volverA;
        }

        // Token CSRF para los POST de un solo botón (activar/eliminar/toggle/etc.)
        // que arman su propio FormData acá mismo, sin pasar por un <form> de
        // Symfony (esos ya traen el suyo). Ver CsrfProtegidoTrait del lado PHP.
        var csrfMeta  = document.querySelector('meta[name="spui-csrf-token"]');
        var csrfToken = csrfMeta ? csrfMeta.content : '';

        // Bloquear el scroll de la página saca la barra de la derecha y el
        // contenido se ensanchaba de golpe. Se compensa con un padding del
        // mismo ancho (lo que hace Bootstrap): la franja queda bajo el velo
        // del modal y nada salta. (30/10/2026; antes se probó
        // scrollbar-gutter: stable, que dejaba una franja blanca fija.)
        function bloquearScroll() {
            var barra = window.innerWidth - document.documentElement.clientWidth;
            document.body.style.overflow = 'hidden';
            if (barra > 0) document.body.style.paddingRight = barra + 'px';
        }
        function liberarScroll() {
            document.body.style.overflow = '';
            document.body.style.paddingRight = '';
        }

        function openModal() {
            if (closeTimer !== null) { clearTimeout(closeTimer); closeTimer = null; }
            overlay.classList.add('is-open');
            overlay.setAttribute('aria-hidden', 'false');
            bloquearScroll();
            setTimeout(function () {
                if (!bodyEl) return;
                var el = bodyEl.querySelector('input:not([type=hidden]):not(.spui-opcion-input),select,textarea');
                if (el) el.focus();
            }, 270);
        }

        function closeModal() {
            if (closeTimer !== null) { clearTimeout(closeTimer); closeTimer = null; }
            overlay.classList.remove('is-open');
            overlay.setAttribute('aria-hidden', 'true');
            liberarScroll();
            nivel1Url = null;
            nivel1Size = null;
            mostrarVolver(null);
            // Para quien haya postergado algo mientras el modal estaba abierto
            // (conexion-vivo.js no refresca la tabla de atrás con un modal
            // encima, y la refresca al cerrarlo).
            document.dispatchEvent(new CustomEvent('spui:modal:cerrado'));
            closeTimer = setTimeout(function () {
                closeTimer = null;
                bodyEl.innerHTML = '';
                titleEl.textContent = '';
                modal.className = 'spui-abm-modal';
            }, 230);
        }

        function setTitle(t) { titleEl.textContent = t || ''; }

        function showSpinner(title) {
            setTitle(title || '');
            bodyEl.innerHTML = '<div class="spui-abm-loading"><div class="spui-spinner"></div><span>Cargando…</span></div>';
        }

        // Notifica a otros módulos que se inyectó contenido nuevo en el modal.
        function notifyLoaded() {
            bodyEl.dispatchEvent(new CustomEvent('spui:modal:loaded', { bubbles: true }));
        }

        // ── Refrescar tabla ──
        function refreshTable() {
            var tableEl = document.getElementById('spui-table-body');
            if (!tableEl) return;
            tableEl.classList.add('is-refreshing');
            fetch(location.pathname + location.search, { cache: 'no-store' })
                .then(function (r) { return r.text(); })
                .then(function (html) {
                    var doc = new DOMParser().parseFromString(html, 'text/html');
                    var fresh = doc.getElementById('spui-table-body');
                    if (fresh) {
                        tableEl.innerHTML = fresh.innerHTML;
                        // Y los chips de filtro: sus cantidades cambian con lo
                        // que se acaba de hacer (silenciar un aviso, eliminar un
                        // contenido). Sin esto quedaban con el número viejo hasta
                        // tocar un filtro (29/12/2026).
                        var chips = document.getElementById('spui-filtros-zona');
                        var chipsNuevos = doc.getElementById('spui-filtros-zona');
                        if (chips && chipsNuevos) chips.innerHTML = chipsNuevos.innerHTML;
                        bindTableButtons();
                        // El mismo aviso que el refresco automático: sin él, las
                        // tarjetas nuevas no se acomodaban (lista-acciones.js centra
                        // los botones que bajan de renglón) hasta el próximo
                        // refresco, unos 20 s después, y en celular se veían
                        // saltar de la izquierda al centro (15/12/2026).
                        document.dispatchEvent(new CustomEvent('spui:refrescado'));
                    }
                })
                .catch(function () { /* silent */ })
                .finally(function () { tableEl.classList.remove('is-refreshing'); });
        }

        // URL que cargó el modal de nivel 1. La necesita el nivel 2 para poder
        // refrescar la capa de abajo después de guardar (ver
        // closeModal2YRefrescaNivel1).
        var nivel1Url = null;
        var nivel1Size = null;

        // ── Abrir formulario en modal ──
        function openFormModal(url, title, size, volver) {
            nivel1Url = url;
            nivel1Size = size || null;
            mostrarVolver(volver);
            showSpinner(title);
            if (size) modal.classList.add(size);
            openModal();
            fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, cache: 'no-store' })
                .then(function (r) {
                    if (!r.ok) throw new Error('HTTP ' + r.status);
                    return r.json();
                })
                .then(function (data) {
                    if (data.title) setTitle(data.title);
                    bodyEl.innerHTML = data.html || '';
                    notifyLoaded();
                    bindFormInBody();
                    // Los botones que abren el nivel 2 llegan con este HTML, así
                    // que hay que bindearlos acá: bindTableButtons() sólo mira
                    // los data-spui-form/action del nivel 1.
                    if (window.spui.bindOpeners2) window.spui.bindOpeners2();
                    bindAbrirEnNivel1();
                })
                .catch(function () {
                    bodyEl.innerHTML = '<div class="alert alert-danger">Error al cargar el formulario. Intentá de nuevo.</div>';
                });
        }

        // Botones dentro del modal que REEMPLAZAN su contenido por otra vista,
        // sin abrir una capa nueva ni navegar: data-spui-abrir="url" (+ title,
        // size). Ej: "Ver ítems" desde el detalle o la edición de un
        // cronograma, que pasa al listado de ítems en el mismo modal.
        function bindAbrirEnNivel1() {
            bodyEl.querySelectorAll('[data-spui-abrir]').forEach(function (btn) {
                if (btn._spuiAbrir) return;
                btn._spuiAbrir = true;
                btn.addEventListener('click', function (e) {
                    e.preventDefault();
                    if (bloqueado(btn)) return;
                    var volver = btn.hasAttribute('data-spui-volver')
                        ? { url: nivel1Url, title: titleEl.textContent, size: nivel1Size }
                        : null;
                    openFormModal(btn.dataset.spuiAbrir, btn.dataset.spuiTitle, btn.dataset.spuiSize || null, volver);
                });
            });
        }

        // Volver a la vista anterior, con su tamaño: el modal de ítems es más ancho que el Ver.
        if (volverEl) {
            volverEl.addEventListener('click', function () {
                if (!volverA) return;
                var destino = volverA;
                modal.className = 'spui-abm-modal';
                openFormModal(destino.url, destino.title, destino.size);
            });
        }

        // ── Archivos elegidos, a través de un error de validación ──
        // Cuando el servidor rechaza el formulario devuelve el HTML de nuevo, y
        // un <input type="file"> no se puede repoblar desde el HTML: el archivo
        // que el usuario ya había elegido se perdía y tenía que buscarlo otra
        // vez. Se pasa el FileList del input viejo al nuevo (mismo name) y se
        // avisa con un 'change', para que las vistas previas y la validación en
        // vivo lo tomen como recién elegido. Si el error era del archivo mismo,
        // queda ahí marcado para que lo quiten o lo reemplacen.
        function archivosElegidos(contenedor) {
            var porNombre = {};
            if (!contenedor) return porNombre;
            contenedor.querySelectorAll('input[type="file"]').forEach(function (input) {
                if (input.name && input.files && input.files.length) porNombre[input.name] = input.files;
            });
            return porNombre;
        }
        function restaurarArchivos(contenedor, porNombre) {
            Object.keys(porNombre).forEach(function (nombre) {
                var input = contenedor.querySelector('input[type="file"][name="' + nombre + '"]');
                if (!input) return;
                try { input.files = porNombre[nombre]; } catch (e) { return; }
                // spuiRestaurado: el error que acaba de mandar el servidor para
                // este archivo (ej: no es audio aunque diga .mp3) tiene que
                // seguir a la vista; validacion-vivo.js no lo limpia por esto.
                var ev = new Event('change', { bubbles: true });
                ev.spuiRestaurado = true;
                input.dispatchEvent(ev);
            });
        }

        // ── Envío de formularios, con progreso si lleva archivo ──
        // fetch() no informa cuánto lleva subido, así que un video de cientos
        // de MB dejaba el modal "colgado" sin ninguna señal. Si el formulario
        // trae un archivo elegido se envía con XMLHttpRequest, que sí informa
        // el avance, y se muestra una barra con el porcentaje y los MB. Al
        // terminar de llegar el archivo, el servidor todavía lo procesa (lo
        // sube a S3, calcula el hash): esa parte se muestra como "Procesando…",
        // sin porcentaje, porque desde acá no se puede medir.
        function tieneArchivo(form) {
            return Array.from(form.querySelectorAll('input[type="file"]')).some(function (i) {
                return i.files && i.files.length;
            });
        }

        function barraDeSubida(form) {
            var cont = document.createElement('div');
            cont.className = 'spui-subida';
            cont.setAttribute('role', 'status');
            cont.innerHTML = '<div class="spui-subida-barra"><span></span></div><small></small>';
            var acciones = form.querySelector('[type="submit"]');
            var ancla = acciones ? acciones.closest('.d-flex') || acciones : null;
            if (ancla && ancla.parentElement) ancla.parentElement.insertBefore(cont, ancla);
            else form.appendChild(cont);
            return cont;
        }

        function tamano(bytes) {
            return window.spui.formatearTamano ? window.spui.formatearTamano(bytes) : Math.round(bytes / 1048576) + ' MB';
        }

        /**
         * Los datos del form, más el botón con el que se envió si tiene name:
         * así el servidor distingue, por ejemplo, "Solo guardar" de "Guardar y
         * activar" en el alta de una alerta. new FormData(form) solo no lo incluye.
         */
        function datosDe(form, boton) {
            var fd = new FormData(form);
            if (boton && boton.name) fd.append(boton.name, boton.value || '');
            return fd;
        }

        /** Envía el form y resuelve con el JSON de respuesta. */
        function enviarFormulario(form, url, boton) {
            if (!tieneArchivo(form)) {
                return fetch(url, {
                    method: 'POST',
                    body: datosDe(form, boton),
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                }).then(function (r) { return r.json(); });
            }

            var barra = barraDeSubida(form);
            var relleno = barra.querySelector('span');
            var texto = barra.querySelector('small');
            texto.textContent = 'Subiendo archivo…';

            return new Promise(function (resolve, reject) {
                var xhr = new XMLHttpRequest();
                xhr.open('POST', url);
                xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
                xhr.upload.onprogress = function (e) {
                    if (!e.lengthComputable) return;
                    var pct = Math.min(100, Math.round(e.loaded / e.total * 100));
                    relleno.style.width = pct + '%';
                    texto.textContent = 'Subiendo archivo… ' + pct + ' % · ' + tamano(e.loaded) + ' de ' + tamano(e.total);
                };
                xhr.upload.onload = function () {
                    relleno.style.width = '100%';
                    barra.classList.add('is-procesando');
                    texto.textContent = 'Archivo recibido. Procesando en el servidor…';
                };
                xhr.onload = function () {
                    barra.remove();
                    try { resolve(JSON.parse(xhr.responseText)); } catch (e) { reject(e); }
                };
                xhr.onerror = xhr.onabort = function () { barra.remove(); reject(new Error('red')); };
                xhr.send(datosDe(form, boton));
            });
        }

        /**
         * A quién llega lo que se va a activar, para el texto de la confirmación:
         * "todas las pantallas", "la pantalla X" o "3 pantallas: A, B y C". Lo lee
         * del selector de alcance ([data-spui-alcance]) del mismo form.
         */
        function resumenDestino(form) {
            var esc = window.spui.escHtml;
            var alcance = form.querySelector('[data-spui-alcance] input[type="radio"]:checked');
            if (alcance && alcance.value === 'todas') return '<strong>todas las pantallas</strong>';
            var nombres = Array.prototype.map.call(
                form.querySelectorAll('[data-spui-si-alcance="elegir"] input[type="checkbox"]:checked'),
                function (c) {
                    var l = form.querySelector('label[for="' + c.id + '"]');
                    var n = l && (l.querySelector('[data-spui-nombre]') || l);
                    return n ? n.textContent.trim() : '';
                });
            if (!nombres.length) return 'las pantallas elegidas';
            var marcadas = nombres.map(function (n) { return '<strong>' + esc(n) + '</strong>'; });
            if (marcadas.length === 1) return 'la pantalla ' + marcadas[0];
            if (marcadas.length <= 3) return 'las pantallas ' + marcadas.slice(0, -1).join(', ') + ' y ' + marcadas[marcadas.length - 1];
            return '<strong>' + marcadas.length + ' pantallas</strong>: ' + marcadas.slice(0, 3).join(', ') + ' y ' + (marcadas.length - 3) + ' más';
        }

        var DIAS = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];

        /**
         * "viernes 20/12 a las 18:00" (un datetime-local) o "viernes 20/12
         * inclusive" (un date: rige todo ese día). Con el año sólo si no es
         * este. null si el valor no es una fecha.
         */
        function fechaLegible(valor) {
            var m = /^(\d{4})-(\d{2})-(\d{2})(?:T(\d{2}):(\d{2}))?/.exec(valor || '');
            if (!m) return null;
            var d = new Date(+m[1], +m[2] - 1, +m[3], m[4] ? +m[4] : 0, m[5] ? +m[5] : 0);
            if (isNaN(d.getTime())) return null;
            var texto = DIAS[d.getDay()] + ' ' + m[3] + '/' + m[2] +
                (d.getFullYear() !== new Date().getFullYear() ? '/' + m[1] : '');
            var conHora = m[4] ? texto + ' a las ' + m[4] + ':' + m[5] : texto;
            return {
                texto: m[4] ? conHora : texto + ' inclusive',
                // Sin "inclusive": para decir que ya pasó.
                corto: conHora,
                // Un date vale hasta el final de ese día.
                pasada: m[4] ? d <= new Date() : new Date(+m[1], +m[2] - 1, +m[3] + 1) <= new Date()
            };
        }

        /** **así** pasa a <strong>así</strong>, en un texto ya escapado. */
        function conNegritas(html) {
            return html.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
        }

        /**
         * Lo que hay que confirmar antes de enviar el form con este botón, en
         * HTML, o null si se envía directo (diciembre 2026):
         *
         *   - el data-spui-confirmar del botón, si lo tiene (siempre);
         *   - por cada campo de fecha con data-spui-avisar-vence="…{fecha}…"
         *     que tenga valor y esté a la vista, qué va a pasar al llegar esa
         *     fecha. Si la fecha ya pasó, data-spui-avisar-pasada (si no lo
         *     tiene, no dice nada: el servidor la rechaza).
         *
         * Todo en un solo modal: "Guardar y activar" de una alerta con
         * vencimiento no pide dos confirmaciones seguidas.
         */
        function textoConfirmacion(form, boton) {
            if (!boton) return null;
            var esc = window.spui.escHtml;
            var partes = [];
            if (boton.dataset.spuiConfirmar) {
                partes.push(conNegritas(esc(boton.dataset.spuiConfirmar)).replace('{destino}', resumenDestino(form)));
            }
            form.querySelectorAll('[data-spui-avisar-vence]').forEach(function (campo) {
                if (!campo.value || campo.disabled || campo.closest('[hidden]')) return;
                var fecha = fechaLegible(campo.value);
                if (!fecha) return;
                var plantilla = fecha.pasada ? campo.dataset.spuiAvisarPasada : campo.dataset.spuiAvisarVence;
                if (!plantilla) return;
                partes.push(conNegritas(esc(plantilla)).replace('{fecha}', '<strong>' + esc(fecha.pasada ? fecha.corto : fecha.texto) + '</strong>'));
            });
            return partes.length ? partes.join(' ') : null;
        }

        /**
         * Pide confirmación antes de mandar el form, en un modal propio con el
         * fondo desenfocado, encima del formulario (15/12/2026; antes era una
         * franja en el pie). Llega acá sólo con el form válido:
         * validacion-vivo.js frena el envío antes, en fase de captura, así que
         * los errores aparecen bajo cada campo y no después de confirmar. Al
         * aceptar se vuelve a enviar con ese mismo botón.
         *
         *   data-spui-confirmar="…{destino}…"   el texto; {destino} = resumenDestino()
         *   data-spui-confirm-titulo="…"        el título
         *   data-spui-confirm-label="…"         el botón que confirma (si no, el texto del botón)
         *   data-spui-variant="activar"         su color (spui-btn-<variante>; si no, el del botón)
         *
         * textoHtml: el que armó textoConfirmacion(). Lo usan "Guardar y
         * activar" del alta de una alerta y todo Guardar de un form con una
         * fecha de vencimiento cargada (diciembre 2026).
         */
        function pedirConfirmacion(form, boton, textoHtml) {
            var esc = window.spui.escHtml;
            var anterior = document.querySelector('.spui-confirmar-overlay');
            if (anterior) anterior.remove();

            var texto = textoHtml || esc(boton.dataset.spuiConfirmar || '¿Confirmás?')
                .replace('{destino}', resumenDestino(form));
            var icono = boton.querySelector('img');
            // Sin variante, el color del propio botón (el Guardar de un alta o de una edición).
            var clasePropia = Array.prototype.filter.call(boton.classList, function (c) { return /^spui-btn-/.test(c) && c !== 'spui-btn-submitting'; })[0];
            var btnCls = boton.dataset.spuiVariant ? 'spui-btn-' + boton.dataset.spuiVariant : (clasePropia || 'spui-btn-crear');

            var capa = document.createElement('div');
            capa.className = 'spui-confirmar-overlay';
            capa.innerHTML =
                '<div class="spui-confirmar-caja" role="alertdialog" aria-modal="true" aria-labelledby="spuiConfirmarTitulo" aria-describedby="spuiConfirmarTexto">' +
                (icono ? '<span class="spui-confirmar-icono spui-confirmar-icono-' + esc(boton.dataset.spuiVariant || 'crear') + '"><img src="' + esc(icono.getAttribute('src')) + '" alt=""></span>' : '') +
                '<h4 class="spui-confirmar-titulo" id="spuiConfirmarTitulo">' + esc(boton.dataset.spuiConfirmTitulo || (boton.dataset.spuiConfirmar ? 'Confirmar' : 'Antes de guardar')) + '</h4>' +
                '<p class="spui-confirmar-texto" id="spuiConfirmarTexto">' + texto + '</p>' +
                '<div class="spui-confirmar-botones">' +
                '<button type="button" class="unraf-btn spui-btn-back" data-confirm-no>Cancelar</button>' +
                '<button type="button" class="unraf-btn ' + btnCls + '" data-confirm-si>' +
                (icono ? '<img src="' + esc(icono.getAttribute('src')) + '" class="spui-action-icon" alt=""> ' : '') +
                esc(boton.dataset.spuiConfirmLabel || boton.textContent.trim() || 'Confirmar') + '</button>' +
                '</div></div>';
            document.body.appendChild(capa);
            requestAnimationFrame(function () { capa.classList.add('is-open'); });

            function cerrar(volverFoco) {
                document.removeEventListener('keydown', porTeclado, true);
                capa.classList.remove('is-open');
                setTimeout(function () { capa.remove(); }, 200);
                if (volverFoco) boton.focus();
            }
            // Esc cancela; Tab no sale de la caja (es modal).
            function porTeclado(e) {
                if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); cerrar(true); }
                else if (e.key === 'Tab') {
                    var bs = capa.querySelectorAll('button');
                    var primero = bs[0], ultimo = bs[bs.length - 1];
                    if (e.shiftKey && document.activeElement === primero) { e.preventDefault(); ultimo.focus(); }
                    else if (!e.shiftKey && document.activeElement === ultimo) { e.preventDefault(); primero.focus(); }
                }
            }
            document.addEventListener('keydown', porTeclado, true);
            capa.addEventListener('mousedown', function (e) { if (e.target === capa) cerrar(true); });
            capa.querySelector('[data-confirm-no]').addEventListener('click', function () { cerrar(true); });
            var si = capa.querySelector('[data-confirm-si]');
            si.focus();
            si.addEventListener('click', function () {
                cerrar(false);
                form._spuiConfirmado = true;
                if (form.requestSubmit) { form.requestSubmit(boton); }
                else { boton.click(); }
            });
        }

        function bindFormInBody() {
            // Cancelar/Cerrar se engancha aunque el contenido no sea un form
            // data-spui-ajax: el modal de exportar la telemetría es un form que
            // descarga un archivo, y su Cancelar no hacía nada.
            if (bodyEl) {
                bodyEl.querySelectorAll('[data-spui-close]').forEach(function (b) {
                    if (b._spuiCierra) return;
                    b._spuiCierra = true;
                    b.addEventListener('click', closeModal);
                });
            }
            var form = bodyEl && bodyEl.querySelector('form[data-spui-ajax]');
            if (!form) return;
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                // El botón con el que se envió (con Enter, el primero del form).
                var btn = e.submitter || form.querySelector('[type=submit]');
                var aConfirmar = form._spuiConfirmado ? null : textoConfirmacion(form, btn);
                if (aConfirmar) {
                    pedirConfirmacion(form, btn, aConfirmar);
                    return;
                }
                form._spuiConfirmado = false;
                if (btn) btn.classList.add('spui-btn-submitting');
                enviarFormulario(form, form.getAttribute('action') || location.href, btn)
                .then(function (data) {
                    if (data.success && data.abrir) {
                        // Guardado, y el servidor pide seguir en otra vista del
                        // mismo modal (ej: crear un cronograma → sus ítems).
                        if (data.message) window.spui.showFlash(data.message, data.type || 'success');
                        refreshTable();
                        openFormModal(data.abrir.url, data.abrir.title, data.abrir.size || null);
                    } else if (data.success) {
                        closeModal();
                        if (data.message) window.spui.showFlash(data.message, data.type || 'success');
                        if (data.redirect) { window.location.href = data.redirect; }
                        else if (data.apiKey) { showApiKeyModal(data.apiKey, data.hostname || ''); }
                        else { refreshTable(); }
                    } else {
                        if (data.html) {
                            var archivos = archivosElegidos(form);
                            bodyEl.innerHTML = data.html;
                            notifyLoaded();
                            bindFormInBody();
                            restaurarArchivos(bodyEl, archivos);
                        } else {
                            if (btn) btn.classList.remove('spui-btn-submitting');
                            window.spui.showFlash(data.message || 'Error al guardar. Revisá el formulario.', 'error');
                        }
                    }
                })
                .catch(function () {
                    if (btn) btn.classList.remove('spui-btn-submitting');
                    window.spui.showFlash('Error de red. Intentá de nuevo.', 'error');
                });
            });
        }

        // ── API key inline (reproductores) ──
        // regenerada=true cambia el texto: al regenerar, la clave anterior ya
        // dejó de servir y hay que actualizar la Pi para que vuelva a sincronizar.
        function showApiKeyModal(key, hostname, regenerada) {
            modal.className = 'spui-abm-modal';
            setTitle('Clave del reproductor — ' + hostname);
            var esc = window.spui.escHtml;
            var aviso = regenerada
                ? '<strong>¡Guardá esta clave ahora!</strong> No volverá a mostrarse. ' +
                  'La clave anterior dejó de funcionar: hasta que la cambies en la Raspberry Pi, ' +
                  'ese reproductor no va a recibir cambios.'
                : '<strong>¡Guardá esta clave ahora!</strong> No volverá a mostrarse.';
            // Sin nombres de archivos ni comandos: el paso a paso está en las guías.
            var instruccion = regenerada
                ? 'Cargala en la configuración de la Raspberry Pi en lugar de la anterior y reiniciá el reproductor. ' +
                  'El paso a paso está en la guía de mantenimiento, «Cambiar la clave de un reproductor».'
                : 'Va en la configuración de la Raspberry Pi al instalarla: guía de instalación, «Configurar la conexión al CMS».';
            bodyEl.innerHTML =
                '<div class="alert alert-warning">' + aviso + '</div>' +
                '<label class="unraf-form-label">Clave</label>' +
                '<div class="d-flex gap-2 mb-3">' +
                '<input type="text" class="unraf-form-control font-monospace" id="spuiApiKeyDisplay" readonly value="' + esc(key) + '">' +
                '<button type="button" class="unraf-btn unraf-btn-light" id="spuiApiKeyCopy" style="min-width:5.5rem;text-align:center">Copiar</button>' +
                '</div>' +
                '<p class="text-muted small">' + instruccion + '</p>' +
                '<div class="d-flex justify-content-end mt-3"><button type="button" class="unraf-btn unraf-btn-institucion" data-spui-close>Listo</button></div>';
            openModal();
            window.spui.attachCopyButton(document.getElementById('spuiApiKeyCopy'), function () { return key; });
            bodyEl.querySelectorAll('[data-spui-close]').forEach(function (b) { b.addEventListener('click', closeModal); });
            refreshTable();
        }

        // ── Confirmación de acción (POST) ──
        // reload=true fuerza recarga completa en vez de refrescar sólo la tabla.
        // Necesario en pantallas donde la acción cambia contenido fuera de
        // #spui-table-body (ej: el banner de alerta activa del dashboard).
        function openActionModal(url, title, message, variant, reload, confirmLabel, icono) {
            modal.className = 'spui-abm-modal modal-sm';
            setTitle(title || 'Confirmar acción');
            // data-spui-variant nombra la ACCIÓN (activar, publicar, archivar…),
            // no un color genérico. Así el botón del modal sale con el mismo
            // color que el botón que lo abrió en el listado. Antes había sólo
            // tres variantes de color y casi todo caía en el rojo de eliminar,
            // que era el motivo de que Activar se viera como una acción
            // destructiva.
            var btnCls = variant ? 'spui-btn-' + variant : 'spui-btn-eliminar';
            var btnLabel = confirmLabel || (variant === 'eliminar' || !variant ? 'Eliminar' : 'Confirmar');
            bodyEl.innerHTML =
                '<p class="mb-0 text-secondary" style="font-size:.95rem">' + window.spui.escHtml(message) + '</p>' +
                '<div class="d-flex justify-content-end gap-2 pt-3 mt-3 border-top">' +
                '<button type="button" class="unraf-btn spui-btn-back" data-spui-close>Cancelar</button>' +
                // data-spui-icono: el mismo ícono del botón que abrió la
                // confirmación (lo pone decorarBotones, ver más abajo).
                '<button type="button" class="unraf-btn ' + btnCls + '" id="spuiAbmActionBtn"' +
                (icono ? ' data-spui-icono="' + window.spui.escHtml(icono) + '"' : '') + '>' + btnLabel + '</button>' +
                '</div>';
            bodyEl.querySelector('[data-spui-close]').addEventListener('click', closeModal);
            var actionBtn = document.getElementById('spuiAbmActionBtn');
            actionBtn.addEventListener('click', function () {
                actionBtn.classList.add('spui-btn-submitting');
                actionBtn.disabled = true;
                var fd = new FormData();
                fd.append('_token', csrfToken);
                fetch(url, {
                    method: 'POST',
                    body: fd,
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    closeModal();
                    var tp = (data.success !== false) ? (data.type || 'success') : 'error';
                    if (data.message) window.spui.showFlash(data.message, tp);
                    if (data.success !== false) {
                        if (data.redirect) window.location.href = data.redirect;
                        // La clave regenerada viaja en la respuesta y sólo se puede
                        // ver una vez (en la base queda sólo el SHA-256). Sin esta
                        // rama se descartaba en silencio y el reproductor quedaba
                        // inutilizable: la clave vieja ya no servía y la nueva no
                        // había forma de conocerla.
                        else if (data.apiKey) showApiKeyModal(data.apiKey, data.hostname || '', true);
                        else if (reload) window.location.reload();
                        else refreshTable();
                    }
                })
                .catch(function () {
                    closeModal();
                    window.spui.showFlash('Error de red.', 'error');
                });
            });
            openModal();
        }

        // ── Bind botones de tabla (idempotente) ──
        /**
         * Frena el clic si la acción está bloqueada por conectividad.
         *
         * El botón se marca con data-spui-bloqueado desde Twig cuando alguno de
         * los reproductores que afecta está desconectado. En vez de anular
         * pointer-events —que además de impedir el clic borra el tooltip—, se
         * intercepta acá y se avisa el motivo, que es lo que el operador
         * necesita saber.
         *
         * El servidor rechaza igual estas acciones con 409: esto es sólo para
         * que no haya que llegar hasta allá para enterarse.
         */
        function bloqueado(btn) {
            if (btn.dataset.spuiBloqueado === undefined) return false;
            window.spui.showFlash(
                btn.dataset.spuiBloqueado || 'El reproductor está desconectado.',
                'warning'
            );
            return true;
        }

        function bindTableButtons() {
            document.querySelectorAll('[data-spui-form]').forEach(function (btn) {
                if (btn._spuiBound) return;
                btn._spuiBound = true;
                btn.addEventListener('click', function () {
                    if (bloqueado(btn)) return;
                    openFormModal(btn.dataset.spuiForm, btn.dataset.spuiTitle, btn.dataset.spuiSize || null);
                });
            });
            document.querySelectorAll('[data-spui-action]').forEach(function (btn) {
                if (btn._spuiBound) return;
                btn._spuiBound = true;
                btn.addEventListener('click', function () {
                    if (bloqueado(btn)) return;
                    openActionModal(
                        btn.dataset.spuiAction,
                        btn.dataset.spuiTitle,
                        btn.dataset.spuiMessage || '¿Confirmar esta acción?',
                        btn.dataset.spuiVariant,
                        btn.dataset.spuiReload !== undefined,
                        btn.dataset.spuiConfirmLabel,
                        btn.querySelector('img') && btn.querySelector('img').getAttribute('src')
                    );
                });
            });
        }

        // ═══════════════════════════════════════════════════════════════════
        //  SEGUNDO NIVEL DE MODAL
        // ═══════════════════════════════════════════════════════════════════
        // Un modal que se abre ENCIMA del nivel 1 sin cerrarlo (ej: "Ver ítems"
        // desde el modal de edición de una playlist). Es un overlay gemelo con
        // IDs propios, no una pila genérica: alcanzan dos capas y así el motor
        // del nivel 1 —del que depende todo el CMS— queda sin tocar.
        //
        // Los botones que abren acá usan data-spui-form2 / data-spui-action2.
        // Con los atributos sin el 2 abrirían en el nivel 1, pisando el modal
        // de abajo y perdiendo lo que el usuario tuviera cargado.
        var overlay2 = document.getElementById('spuiAbmOverlay2');
        var modal2, titleEl2, bodyEl2, closeEl2, closeTimer2 = null;
        // baseUrl2 es la vista "de fondo" del nivel 2 (la lista de ítems).
        // Los sub-formularios que se abren encima NO la pisan: al guardar hay que
        // volver a la vista de fondo, no recargar el form que se acaba de enviar.
        // Por eso van en su propia variable.
        var baseUrl2 = null, baseTitle2 = null, baseSize2 = null;

        if (overlay2) {
            modal2   = document.getElementById('spuiAbmModal2');
            titleEl2 = document.getElementById('spuiAbmTitle2');
            bodyEl2  = document.getElementById('spuiAbmBody2');
            closeEl2 = document.getElementById('spuiAbmClose2');
        }

        // Ojo: openModal2/closeModal2 NO tocan document.body.style.overflow.
        // El nivel 2 sólo se abre desde el nivel 1, que ya bloqueó el scroll; si
        // lo tocaran, cerrar el de arriba lo destrabaría con el de abajo todavía
        // abierto y el fondo scrollearía detrás del modal.
        function openModal2() {
            if (closeTimer2 !== null) { clearTimeout(closeTimer2); closeTimer2 = null; }
            overlay2.classList.add('is-open');
            overlay2.setAttribute('aria-hidden', 'false');
            overlay.classList.add('is-dimmed');
            setTimeout(function () {
                if (!bodyEl2) return;
                var el = bodyEl2.querySelector('input:not([type=hidden]),select,textarea');
                if (el) el.focus();
            }, 270);
        }

        function closeModal2() {
            if (closeTimer2 !== null) { clearTimeout(closeTimer2); closeTimer2 = null; }
            overlay2.classList.remove('is-open');
            overlay2.setAttribute('aria-hidden', 'true');
            overlay.classList.remove('is-dimmed');
            baseUrl2 = baseTitle2 = baseSize2 = null;
            closeTimer2 = setTimeout(function () {
                closeTimer2 = null;
                bodyEl2.innerHTML = '';
                titleEl2.textContent = '';
                modal2.className = 'spui-abm-modal';
            }, 230);
        }

        function notifyLoaded2() {
            bodyEl2.dispatchEvent(new CustomEvent('spui:modal:loaded', { bubbles: true }));
        }

        function injectLevel2(data) {
            if (data.title) titleEl2.textContent = data.title;
            bodyEl2.innerHTML = data.html || '';
            notifyLoaded2();
            bindFormInBody2();
            bindLevel2Buttons();
        }

        function cargarEnNivel2(url) {
            bodyEl2.innerHTML = '<div class="spui-abm-loading"><div class="spui-spinner"></div><span>Cargando…</span></div>';
            fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, cache: 'no-store' })
                .then(function (r) {
                    if (!r.ok) throw new Error('HTTP ' + r.status);
                    return r.json();
                })
                .then(injectLevel2)
                .catch(function () {
                    bodyEl2.innerHTML = '<div class="alert alert-danger">Error al cargar. Intentá de nuevo.</div>';
                });
        }

        // Abre la vista de fondo del nivel 2 (se la recuerda para poder volver).
        function openFormModal2(url, title, size) {
            baseUrl2   = url;
            baseTitle2 = title || '';
            baseSize2  = size || null;
            titleEl2.textContent = baseTitle2;
            modal2.className = 'spui-abm-modal' + (size ? ' ' + size : '');
            openModal2();
            cargarEnNivel2(url);
        }

        // Sub-formulario dentro del nivel 2: se dibuja en la misma capa pero sin
        // tocar la vista de fondo, para poder volver a ella al guardar o cancelar.
        function openSubFormModal2(url, title) {
            titleEl2.textContent = title || '';
            cargarEnNivel2(url);
        }

        // Vuelve a la vista de fondo. La usan las acciones de adentro
        // (agregar/quitar) para reflejar el cambio sin cerrar nada.
        //
        // Si el nivel 2 NO tiene vista de fondo propia (baseUrl2 === null) es
        // porque se abrió como sub-vista de un modal de nivel 1 —el caso de la
        // grilla de energía, que vive abajo y abre el form de cada día acá
        // arriba—. Ahí "volver" significa cerrar esta capa y refrescar la de
        // abajo, que es la que quedó desactualizada.
        function refreshModal2() {
            if (!baseUrl2) { closeModal2YRefrescaNivel1(); return; }
            titleEl2.textContent = baseTitle2 || '';
            modal2.className = 'spui-abm-modal' + (baseSize2 ? ' ' + baseSize2 : '');
            cargarEnNivel2(baseUrl2);
        }

        // Cierra el nivel 2 y recarga el contenido del nivel 1 desde el
        // servidor, para que refleje lo que se acaba de guardar arriba.
        function closeModal2YRefrescaNivel1() {
            closeModal2();
            if (nivel1Url) {
                fetch(nivel1Url, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, cache: 'no-store' })
                    .then(function (r) { return r.json(); })
                    .then(function (data) {
                        if (data.title) setTitle(data.title);
                        bodyEl.innerHTML = data.html || '';
                        notifyLoaded();
                        bindFormInBody();
                        bindOpeners2();
                    })
                    .catch(function () { /* el modal de abajo queda como estaba */ });
            }
        }

        function bindFormInBody2() {
            var form = bodyEl2.querySelector('form[data-spui-ajax]');
            // Cancelar dentro de un SUB-formulario vuelve a la lista; en la vista
            // de fondo cierra la capa. Si cerrara siempre, cancelar "Agregar
            // contenido" tiraría abajo todo el modal de ítems.
            var enSubForm = !!form && baseUrl2 !== null;
            bodyEl2.querySelectorAll('[data-spui-close]').forEach(function (b) {
                b.addEventListener('click', enSubForm ? refreshModal2 : closeModal2);
            });
            if (!form) return;
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                var btn = form.querySelector('[type=submit]');
                if (btn) btn.classList.add('spui-btn-submitting');
                enviarFormulario(form, form.getAttribute('action') || location.href)
                .then(function (data) {
                    if (data.success) {
                        if (data.message) window.spui.showFlash(data.message, 'success');
                        // A diferencia del nivel 1, acá data.redirect NO navega:
                        // saldría de la página y se llevaría puestos los dos
                        // modales. El contrato del nivel 2 es refrescarse.
                        refreshModal2();
                    } else if (data.html) {
                        var archivos = archivosElegidos(form);
                        injectLevel2({ html: data.html });
                        restaurarArchivos(bodyEl2, archivos);
                    } else {
                        if (btn) btn.classList.remove('spui-btn-submitting');
                        window.spui.showFlash(data.message || 'Error al guardar.', 'error');
                    }
                })
                .catch(function () {
                    if (btn) btn.classList.remove('spui-btn-submitting');
                    window.spui.showFlash('Error de red. Intentá de nuevo.', 'error');
                });
            });
        }

        // POST + refresco del nivel 2. Es el motor de las acciones de esta capa:
        // lo usan tanto las que preguntan antes (openActionModal2) como las que
        // se ejecutan de una (quitar un ítem, agregar un contenido).
        //
        // El botón se deshabilita mientras vuela el pedido: sin confirmación de
        // por medio, dos clics rápidos mandarían dos POST. No hace falta
        // rehabilitarlo en el camino feliz porque refreshModal2() reemplaza el
        // DOM entero; sí en el error, donde el botón sigue siendo el mismo nodo.
        function postAndRefresh2(url, body, btn, onError) {
            if (btn) { btn.disabled = true; btn.classList.add('spui-btn-submitting'); }
            var fd = body || new FormData();
            fd.append('_token', csrfToken);
            fetch(url, {
                method: 'POST',
                body: fd,
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.message) {
                    window.spui.showFlash(data.message, data.success !== false ? 'success' : (data.type || 'error'));
                }
                if (data.success !== false) {
                    refreshModal2();
                } else {
                    if (btn) { btn.disabled = false; btn.classList.remove('spui-btn-submitting'); }
                    if (onError) onError();
                }
            })
            .catch(function () {
                if (btn) { btn.disabled = false; btn.classList.remove('spui-btn-submitting'); }
                if (onError) onError();
                window.spui.showFlash('Error de red. Intentá de nuevo.', 'error');
            });
        }

        // Confirmación de acción dentro del nivel 2: pregunta en una franja de
        // esta misma capa (no puede abrir otro modal) y al aceptar delega en
        // postAndRefresh2. Hoy no la emite ningún template — el quitar de ítems
        // pasó a ejecutarse sin preguntar — pero queda para la próxima acción
        // destructiva que aparezca en el nivel 2.
        function openActionModal2(url, message, variant, confirmLabel) {
            var host = bodyEl2.querySelector('[data-spui-confirm-host]');
            if (!host) return;
            var btnCls = variant ? 'spui-btn-' + variant : 'spui-btn-eliminar';
            host.innerHTML =
                '<div class="spui-confirm-inline">' +
                '<p class="mb-2">' + window.spui.escHtml(message) + '</p>' +
                '<div class="d-flex justify-content-end gap-2">' +
                '<button type="button" class="unraf-btn spui-btn-back unraf-btn-sm" data-confirm-no>Cancelar</button>' +
                '<button type="button" class="unraf-btn ' + btnCls + ' unraf-btn-sm" data-confirm-si>' + (confirmLabel || 'Eliminar') + '</button>' +
                '</div></div>';
            host.querySelector('[data-confirm-no]').addEventListener('click', function () { host.innerHTML = ''; });
            var btnSi = host.querySelector('[data-confirm-si]');
            btnSi.addEventListener('click', function () {
                postAndRefresh2(url, null, btnSi, function () { host.innerHTML = ''; });
            });
        }

        function bindLevel2Buttons() {
            // Adentro del nivel 2 los data-spui-form2 son SUB-formularios: se
            // dibujan en esta misma capa y al guardar se vuelve a la lista.
            bodyEl2.querySelectorAll('[data-spui-form2]').forEach(function (btn) {
                if (btn._spuiBound2) return;
                btn._spuiBound2 = true;
                btn.addEventListener('click', function () {
                    openSubFormModal2(btn.dataset.spuiForm2, btn.dataset.spuiTitle);
                });
            });
            bodyEl2.querySelectorAll('[data-spui-action2]').forEach(function (btn) {
                if (btn._spuiBound2) return;
                btn._spuiBound2 = true;
                btn.addEventListener('click', function () {
                    openActionModal2(
                        btn.dataset.spuiAction2,
                        btn.dataset.spuiMessage || '¿Confirmar esta acción?',
                        btn.dataset.spuiVariant,
                        btn.dataset.spuiConfirmLabel
                    );
                });
            });

            // Acción sin confirmación: se ejecuta al primer clic. Para lo que es
            // fácil de deshacer (quitar un ítem de una playlist se revierte
            // volviéndolo a agregar desde la lista de abajo), preguntar molesta
            // más de lo que protege.
            bodyEl2.querySelectorAll('[data-spui-action2-now]').forEach(function (btn) {
                if (btn._spuiBound2) return;
                btn._spuiBound2 = true;
                btn.addEventListener('click', function () {
                    postAndRefresh2(btn.dataset.spuiAction2Now, null, btn);
                });
            });

            // POST con un campo, para los botones de fila. El nombre del campo
            // viaja en el data-* y no hardcodeado acá: modal.js es el motor de
            // todo el CMS y no tiene por qué saber de playlists.
            bodyEl2.querySelectorAll('[data-spui-post2]').forEach(function (btn) {
                if (btn._spuiBound2) return;
                btn._spuiBound2 = true;
                btn.addEventListener('click', function () {
                    var fd = new FormData();
                    if (btn.dataset.spuiPostField) {
                        fd.append(btn.dataset.spuiPostField, btn.dataset.spuiPostValue || '');
                    }
                    postAndRefresh2(btn.dataset.spuiPost2, fd, btn);
                });
            });
        }

        // Botones del NIVEL 1 que operan sobre el nivel 2 (ej: "Ver ítems"
        // dentro del modal de edición de una playlist, o cada día dentro del
        // modal de energía). Idempotente, igual que bindTableButtons.
        function bindOpeners2() {
            if (!overlay2) return;

            // Abre una vista en el nivel 2. Con data-spui-subvista la capa de
            // arriba NO se queda como vista de fondo propia: al guardar se
            // cierra y se refresca la de abajo. Es lo que corresponde cuando el
            // nivel 1 ya es la lista (energía) y no un formulario de edición
            // como en playlists, donde el nivel 2 sí tiene su propia lista.
            document.querySelectorAll('[data-spui-form2]').forEach(function (btn) {
                if (btn._spuiBound2) return;
                btn._spuiBound2 = true;
                btn.addEventListener('click', function () {
                    if (bloqueado(btn)) return;
                    if (btn.dataset.spuiSubvista !== undefined) {
                        baseUrl2 = baseTitle2 = baseSize2 = null;
                        titleEl2.textContent = btn.dataset.spuiTitle || '';
                        modal2.className = 'spui-abm-modal' + (btn.dataset.spuiSize ? ' ' + btn.dataset.spuiSize : '');
                        openModal2();
                        cargarEnNivel2(btn.dataset.spuiForm2);
                        return;
                    }
                    openFormModal2(btn.dataset.spuiForm2, btn.dataset.spuiTitle, btn.dataset.spuiSize || null);
                });
            });

            // Acciones con confirmación que se ejecutan contra el servidor y
            // refrescan la capa de abajo. Antes sólo existían dentro del nivel
            // 2; la grilla de energía las necesita desde el nivel 1.
            document.querySelectorAll('[data-spui-action2]').forEach(function (btn) {
                if (btn._spuiBound2) return;
                btn._spuiBound2 = true;
                btn.addEventListener('click', function () {
                    if (bloqueado(btn)) return;
                    abrirConfirmacionNivel2(
                        btn.dataset.spuiAction2,
                        btn.dataset.spuiTitle,
                        btn.dataset.spuiMessage || '¿Confirmar esta acción?',
                        btn.dataset.spuiVariant,
                        btn.dataset.spuiConfirmLabel,
                        btn.querySelector('img') && btn.querySelector('img').getAttribute('src')
                    );
                });
            });
        }

        /**
         * Confirmación en el nivel 2 para una acción disparada desde el nivel 1.
         *
         * Se dibuja como una capa propia encima (no una franja dentro del modal
         * de abajo) para respetar el patrón del CMS: lo que pide confirmación
         * aparece por encima de lo que se está mirando. Al aceptar, ejecuta y
         * refresca la capa de abajo con el resultado.
         */
        function abrirConfirmacionNivel2(url, title, message, variant, confirmLabel, icono) {
            baseUrl2 = baseTitle2 = baseSize2 = null;
            titleEl2.textContent = title || 'Confirmar';
            // Una confirmación va angosta, como la del nivel 1: el ancho grande
            // es para los modales con información.
            modal2.className = 'spui-abm-modal modal-sm';
            openModal2();

            var btnCls = variant ? 'spui-btn-' + variant : 'spui-btn-eliminar';
            bodyEl2.innerHTML =
                '<p class="mb-0 text-secondary" style="font-size:.95rem">' + window.spui.escHtml(message) + '</p>' +
                '<div class="d-flex justify-content-end gap-2 pt-3 mt-3 border-top">' +
                '<button type="button" class="unraf-btn spui-btn-back" data-confirm-no>Cancelar</button>' +
                '<button type="button" class="unraf-btn ' + btnCls + '" data-confirm-si' +
                (icono ? ' data-spui-icono="' + window.spui.escHtml(icono) + '"' : '') + '>' +
                window.spui.escHtml(confirmLabel || 'Confirmar') + '</button>' +
                '</div>';

            bodyEl2.querySelector('[data-confirm-no]').addEventListener('click', closeModal2);

            var btnSi = bodyEl2.querySelector('[data-confirm-si]');
            btnSi.addEventListener('click', function () {
                btnSi.disabled = true;
                btnSi.classList.add('spui-btn-submitting');
                var fd = new FormData();
                fd.append('_token', csrfToken);
                fetch(url, {
                    method: 'POST',
                    body: fd,
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (data.message) {
                        window.spui.showFlash(data.message, data.success !== false ? 'success' : (data.type || 'error'));
                    }
                    if (data.success !== false) {
                        closeModal2YRefrescaNivel1();
                    } else {
                        btnSi.disabled = false;
                        btnSi.classList.remove('spui-btn-submitting');
                    }
                })
                .catch(function () {
                    btnSi.disabled = false;
                    btnSi.classList.remove('spui-btn-submitting');
                    window.spui.showFlash('Error de red. Intentá de nuevo.', 'error');
                });
            });
        }
        window.spui.bindOpeners2 = bindOpeners2;
        // Para que un contenido del nivel 2 se cierre solo al terminar (la
        // ventana de ítems de una playlist, al Guardar o Cancelar).
        window.spui.closeModal2 = closeModal2;
        // Lo mismo para el nivel 1 (la exportación de telemetría se cierra al
        // terminar la descarga).
        window.spui.closeModal = closeModal;

        // Se exponen para el refresco automatico: cuando auto-refresh.js
        // reemplaza el HTML de una zona, los botones nuevos necesitan volver a
        // asociarse o quedan inertes (por ejemplo el "Desactivar" del banner de
        // alerta del dashboard). bindTableButtons es idempotente gracias al
        // flag _spuiBound, asi que llamarla de mas no duplica listeners.
        window.spui.bindTableButtons = bindTableButtons;
        window.spui.refreshTable = refreshTable;

        if (overlay2) {
            overlay2.addEventListener('click', function (e) { if (e.target === overlay2) closeModal2(); });
            if (closeEl2) closeEl2.addEventListener('click', closeModal2);
        }

        // ── Cerrar con backdrop / ESC ──
        overlay.addEventListener('click', function (e) { if (e.target === overlay) closeModal(); });
        if (closeEl) closeEl.addEventListener('click', closeModal);
        document.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape') return;
            // El de arriba primero: ESC cierra sólo la capa activa.
            if (overlay2 && overlay2.classList.contains('is-open')) { closeModal2(); return; }
            if (overlay.classList.contains('is-open')) closeModal();
        });

        // ── Ícono + texto en los botones de los modales (02/11/2026) ──
        // Guardar lleva una tilde, Cancelar una cruz y el que confirma una
        // acción, el ícono del botón que la abrió (data-spui-icono). Se agrega
        // acá, apenas aparece cualquier contenido en un modal (formulario,
        // confirmación, el mismo formulario que vuelve con errores), para que
        // todos queden iguales sin tocar cada template. Un botón que ya trae
        // su ícono no se toca.
        function decorarBotones(raiz) {
            var iconos = window.spui.iconos || {};
            raiz.querySelectorAll('button.unraf-btn, a.unraf-btn').forEach(function (b) {
                if (b.querySelector('img')) return;
                var texto = b.textContent.trim();
                var src = b.getAttribute('data-spui-icono')
                    || (texto === 'Guardar' || texto === 'Solo guardar' || texto === 'Listo' ? iconos.check : null)
                    || (texto === 'Cancelar' ? iconos.x : null);
                if (!src) return;
                var img = document.createElement('img');
                img.src = src;
                img.alt = '';
                img.className = 'spui-action-icon';
                b.insertBefore(img, b.firstChild);
            });
        }
        // ── Acciones de cada fila dentro de un modal: sólo el ícono ──
        // Un modal no ocupa toda la pantalla, así que las acciones de las filas
        // (los ítems de un cronograma, la grilla de energía, el catálogo de una
        // playlist) van como íconos cuadrados, y al pasar el mouse o llegar
        // con el teclado aparece su nombre (CSS .spui-solo-icono, con
        // data-spui-tip). El title nativo se saca: se verían los dos carteles.
        // Si el botón está bloqueado, el cartel dice por qué.
        var ACCIONES_DE_FILA = '.spui-acciones .unraf-btn, [data-spui-item-agregar], [data-spui-item-quitar]';
        function soloIconos(raiz) {
            raiz.querySelectorAll(ACCIONES_DE_FILA).forEach(function (b) {
                if (b.classList.contains('spui-solo-icono') || !b.querySelector('img')) return;
                var nombre = b.textContent.trim() || b.getAttribute('title') || '';
                var titulo = b.getAttribute('title') || '';
                b.classList.add('spui-solo-icono');
                b.setAttribute('aria-label', nombre);
                // Un title distinto del nombre es el motivo de un bloqueo:
                // ése es el que hay que leer.
                b.setAttribute('data-spui-tip', titulo && titulo !== nombre && titulo.length > nombre.length + 12 ? titulo : nombre);
                b.removeAttribute('title');
            });
        }

        [bodyEl, bodyEl2].forEach(function (cuerpo) {
            if (!cuerpo || typeof MutationObserver === 'undefined') return;
            new MutationObserver(function () { decorarBotones(cuerpo); soloIconos(cuerpo); })
                .observe(cuerpo, { childList: true, subtree: true });
        });

        bindTableButtons();
    });
}());
