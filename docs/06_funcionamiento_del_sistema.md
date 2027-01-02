# 06 — Funcionamiento del sistema

**SPUI — Sistema de Pantallas Informativas Universitarias (UNRaf)**
Estado del documento: refleja el código tal como está, verificado contra rutas, entidades y base de datos.

Este documento explica **qué hace el sistema y cómo funciona por dentro**. Para el uso concreto del panel, ver `07_manual_uso_cms.md`. Para el servidor, ver `08_pendientes_vm.md`.

---

## 1. Qué resuelve

Reemplazar las carteleras físicas del campus por pantallas que se actualizan solas desde un panel web central. El problema original: la información quedaba desactualizada, no había forma de avisar algo urgente, y cada cartel había que imprimirlo y pegarlo a mano.

Tres cosas lo diferencian de poner un Google Slides en loop:

- **Sigue funcionando sin internet.** Si se corta la red, la pantalla no muestra un error: sigue reproduciendo lo último que descargó.
- **Los reproductores se monitorean solos.** Cada Raspberry Pi informa su temperatura, memoria y disco. Si una se está recalentando, se ve en el panel antes de que falle.
- **Una emergencia interrumpe todo.** Un aviso de evacuación aparece en todas las pantallas en segundos, sin esperar al próximo ciclo de actualización.

---

## 2. Las tres piezas

```
┌──────────────────────────────┐
│  CMS (Symfony)               │   El panel web donde se carga todo.
│  /spui/*                     │   Vive dentro del monolito "intranet".
│                              │
│  API REST  /api/spui/*       │   Lo que consumen las Raspberry Pi.
└──────────┬───────────────────┘
           │
     ┌─────┴──────┬────────────────┐
     │ HTTP       │ MQTT           │
     │ cada 5 min │ tiempo real    │
     │ + horarios │                │
     ▼            ▼                ▼
┌──────────────────────────────────────┐
│  Raspberry Pi (cliente Python)       │
│  · descarga y cachea contenido       │
│  · reproduce en la pantalla (VLC)    │
│  · informa su estado                 │
│  · enciende/apaga según horario      │
└──────────────────────────────────────┘
```

**El CMS** no habla directo con las pantallas: publica información y espera. **La Pi** es la que pregunta ("¿qué tengo que mostrar ahora?"). Lo que el CMS **empuja** por MQTT es poco y acotado:

- **La alerta**, completa, para que interrumpa en el acto (§6).
- **Un aviso de "sincronizá ahora"** cuando cambia algo que afecta a esa pantalla (§6.1). El aviso no lleva el dato: la Pi lo sigue pidiendo por HTTP, así que un broker caído sólo le quita inmediatez, no información.

En sentido contrario, la Pi publica por MQTT su telemetría y su estado de conexión (§5).

---

## 3. Modelo de datos

Base de datos propia (`intranet/spui`), con su propio EntityManager de Doctrine, separada del resto del monolito.

### Infraestructura — dónde está cada pantalla

| Entidad | Qué representa |
|---|---|
| **Edificio** | Un edificio del campus |
| **Ubicacion** | Un sector dentro de un edificio ("Hall de entrada", "Pasillo PB") |
| **Pantalla** | El monitor físico: nombre, estado, playlist de respaldo y el volumen del contenido y de las alertas (desde el 18/12/2026). Resolución, MAC e IP se sacaron el 30/10/2026 |
| **Reproductor** | La Raspberry Pi que controla una o más pantallas. Guarda el **hash** de su API key, nunca la clave |

Cadena: `Edificio → Ubicacion → Pantalla → Reproductor`.

### Contenido — qué se muestra

| Entidad | Qué representa |
|---|---|
| **Contenido** | Una pieza a mostrar. Cinco tipos: `texto`, `imagen`, `video`, `qr`, `cronograma` (hubo un `youtube` hasta el 28/10/2026, ver §5) |
| **CronogramaItem** | Las filas de un contenido tipo cronograma: clase, actividad o evento especial (materia, aula, carrera, año, docente, horario y días de la semana, o la fecha si es un evento) |
| **CodigoQr** | Un QR dinámico con URL destino, vencimiento y contador de escaneos. Pertenece al `Contenido` de tipo `qr` que lo muestra: se crea, se edita y se borra desde ahí, no desde una sección propia |
| **Playlist** | Una lista ordenada de contenidos |
| **PlaylistItem** | Una aparición de un contenido dentro de una playlist, con su orden. Un mismo contenido puede tener varias en la misma playlist (más frecuencia en el loop). La duración no es del ítem: la define el contenido, igual en todas las playlists. Lo que sí depende de la playlist es qué pasa con un contenido sin duración, y lo resuelve `PlaylistItem::getDuracionEfectiva()` (ver §5) |

Un contenido tiene dos estados: **disponible** (como queda al crearlo) y **archivado**. Archivar lo saca de todas las pantallas en el acto: el sync sólo manda los ítems de contenidos disponibles (`Playlist::getItemsVigentes()`), pero el ítem no se borra, así que al desarchivarlo vuelve a su lugar. Los archivados no cuentan para la regla de duración (§5). Si la playlist de una regla queda sin nada que mostrar, la pantalla pasa a su playlist de respaldo.

**Lo vencido también sale de las pantallas solo** (16/12/2026), sin cambiar de estado. Un único criterio, `Contenido::motivoNoSeMuestra()`, decide si un contenido se ve en un momento dado: no si está archivado, si es un QR cuyo código ya no está vigente (`CodigoQr::estaVigenteEl()`: pasó su `expiraEn` o está inactivo) o si es un cronograma fuera de su vigencia (antes de `vigenciaDesde` o después de `vigenciaHasta`; la vigencia sólo cuenta en un cronograma, el único tipo que la carga). Lo usan `Playlist::getItemsVigentes()` (el sync), la regla de duración y las etiquetas del panel (**Vencido**, **Desde el dd/mm**). `Contenido::visibleHasta()` dice hasta cuándo se ve lo que vence: el `expiraEn` del QR, o la medianoche que sigue al `vigenciaHasta`. El ítem nunca se borra: al correrle la fecha, vuelve a su lugar.

- **A la hora justa:** `HorarioProgramacionService::proximoCambio()` suma los `visibleHasta()` de los ítems de la playlist que va a mostrar la pantalla, así `proximo_cambio_seg` apunta también al vencimiento de un QR (los cronogramas caen a medianoche, que ya estaba).
- **Sin red:** cada ítem del sync lleva `visible_hasta` (ISO 8601 con zona, o `null`), y la Pi saltea el ítem pasada esa hora mirando su reloj corregido con el del CMS (`Player._vencido()`, `spui/reloj.py`). Con la hora todavía sin confirmar no saltea nada. Si no queda nada para mostrar, deja la pantalla de espera; sin red no conoce la playlist de respaldo. El `visible_hasta` entra en la firma de la playlist: si le corren el vencimiento, la que gira toma el nuevo.
- **Al guardar,** el formulario confirma qué va a pasar en esa fecha (`modal.js`, `textoConfirmacion()`): cada campo de fecha lleva su texto en `data-spui-avisar-vence` (y `data-spui-avisar-pasada` para una fecha que ya pasó), y un solo modal junta ese texto con el `data-spui-confirmar` del botón, si lo tiene ("Guardar y activar" de una alerta). Hasta el 29/10/2026 había también borrador y publicado, y las playlists tenían Activa/Inactiva (que el sync nunca miraba); se sacaron con la migración `Version20261029120000`.

### Operación — cuándo y cómo

| Entidad | Qué representa |
|---|---|
| **Programacion** | Regla de horario: qué playlist va, dónde y cuándo |
| **ProgramacionEnergetica** | Encendido, apagado y brillo por día para una pantalla |
| **AlertaEmergencia** | Aviso urgente que interrumpe todo |
| **Telemetria** | Cada lectura de temperatura, RAM, disco y latencia de un reproductor |
| **ComandoReproductor** | Un reinicio pedido desde el CMS (programa o equipo) y su resultado (diciembre 2026). Ver §6.3 |
| **EventoReproductor** | El Historial de un reproductor (diciembre 2026): lo que le pasó, anotado por la Pi o por el CMS. Ver §5, «El Historial de cada Pi» |

---

## 4. Cómo se decide qué se muestra

Cuando una Pi pregunta, el CMS resuelve así, **en este orden**:

```
¿Hay una alerta activa para esta pantalla?
   SÍ → se muestra la alerta. Fin. (ignora todo lo demás)
   NO ↓

¿Hay una programación vigente para esta pantalla, ahora?
   Se buscan las reglas activas donde:
     · hoy está entre fecha_inicio y fecha_fin
     · la hora actual está entre hora_inicio y hora_fin
       (fin excluido; «Todo el día» se guarda 00:00–00:00 y vale las 24 h)
     · el día de la semana está en la máscara de días
     · el alcance aplica: esta pantalla, su ubicación, su edificio, o global
   De las que aplican, gana la de MAYOR prioridad.

   SÍ → se reproduce la playlist de esa regla.
   (Lo decide el CMS en cada sync. La Pi no conoce los horarios de las reglas:
   por eso el sync le dice cuándo empieza o termina la próxima, y la Pi vuelve
   a preguntar justo ahí — ver §5, paso 7.)
   NO ↓

¿La pantalla tiene una playlist de respaldo (fallback)?
   SÍ → se reproduce esa.
   NO → pantalla de espera.
```

**El alcance de una regla** puede ser de cuatro niveles, del más específico al más general: una pantalla concreta, una ubicación (todas sus pantallas), un edificio (todas las de todos sus sectores), o global (todas las del campus).

---

## 5. El ciclo de la Raspberry Pi

El cliente Python corre como servicio (`systemd`) y levanta cuatro hilos:

| Hilo | Cada cuánto | Qué hace |
|---|---|---|
| principal | El intervalo del reproductor (5 min por defecto, se configura en el CMS en minutos y llega en el sync como `proxima_sync_seg`); **antes, si empieza o termina una regla de Programación** (`proximo_cambio_seg`, segundos hasta ese borde o hasta la medianoche, más 1 de margen: `HorarioProgramacionService::proximoCambio()`, desde el 15/12/2026); o al instante si llega un `sync_ahora` (al guardar algo en el CMS o con el botón **Sincronizar**) | Pide `/sync`, guarda en caché, descarga archivos, decide qué reproducir. El CMS registra la hora de cada sync (`reproductor.ultimo_sync`) |
| heartbeat | 60 s | Avisa por HTTP que sigue vivo |
| telemetría | 60 s (1 s en vivo) | Publica temperatura, uso de CPU, RAM y disco por MQTT. Con el comando `telemetria_vivo`, además temperatura, CPU y RAM cada 1 s en `spui/telemetria/vivo/{id}`, sin guardar |
| MQTT listener | — | Escucha alertas y los comandos `sync_ahora` y `telemetria_vivo`; reacciona al instante. Publica además el estado de conexión (`online` al conectar, `offline` por LWT si se cae) |

El usuario MQTT de cada Pi es `spui-repro-{id}` (el id llega en el primer sync) y su contraseña se **deriva** de la API key y de `SPUI_MQTT_SALT`, que tiene que ser idéntico en la Pi y en el CMS. Por eso regenerar la API key renueva también la credencial del broker, y un salt distinto deja a la Pi sin alertas instantáneas aunque el sync por HTTP siga andando.

### Un ciclo completo

1. **¿Hay red?** Se chequea con una conexión TCP rápida al host del CMS (más barato que un HTTP con timeout).
2. **Si hay red:** `POST /api/spui/reproductores/sync` con la API key en el header `X-Api-Key`. La respuesta trae la playlist, la alerta activa si la hay, y el horario energético.
3. **Se guarda todo en SQLite local** y se descargan los archivos que falten. Cada archivo se baja a un temporal (`.part`) y sólo pasa al caché, con un reemplazo atómico, cuando llegó completo y su SHA-256 coincide con el que informa el CMS: una descarga cortada o un archivo distinto nunca quedan con el nombre que usa el player. Además, antes de reproducir un archivo del caché se vuelve a comprobar su hash (memorizado por tamaño y fecha, para no recalcularlo en cada vuelta): uno alterado o dañado en disco sale del caché y ese ítem se saltea hasta que haya red para bajarlo de nuevo. Las descargas a medias de una ejecución anterior se borran al arrancar.
4. **Si no hay red:** se usa lo último guardado y se reintenta a los 30 segundos (±10 s al azar) en vez de esperar 5 minutos. El azar es a propósito: si se corta la red del campus, todas las Pi pierden la conexión a la vez y, con un reintento fijo, vuelven a la vez y le caen juntas al CMS (y al límite de 2 syncs por minuto). Con ±10 s llegan repartidas en 20 segundos.
5. **Se aplica el horario energético:** si está fuera de hora, se apaga la pantalla y no se reproduce nada.
6. **Se decide qué mostrar** según la prioridad de la sección 4.
7. **Se le avisa al hilo de reproducción qué mostrar,** y el ciclo espera hasta lo que llegue primero:
   - **el próximo sync:** el intervalo del reproductor o, **si antes empieza o termina una regla de Programación, ese momento** (`proximo_cambio_seg` del sync, `spui/sync.py` `espera_hasta_cambio()`, desde el 15/12/2026). Así una regla entra y sale con un segundo de diferencia: antes, con sync cada 5 minutos, una regla de 19:06 a 19:10 aparecía tarde y se iba a las 19:13;
   - **el próximo encendido o apagado del horario energético,** sin sincronizar: se aplica el horario que ya tiene (`main.py::_hasta_energia()`, `GestorEnergia::segundos_hasta_proximo_cambio()`, desde el 16/12/2026). Antes se aplicaba recién en el próximo sync y el apagado llegaba hasta 5 min tarde.

   Ver "Dos hilos: uno sincroniza, otro muestra", abajo.

### Dos hilos: uno sincroniza, otro muestra

El ciclo de arriba corre en el hilo principal y **nunca muestra nada**: sólo decide qué hay que mostrar y se lo avisa al hilo de reproducción (`spui/reproduccion.py`), que es el **único que usa VLC**. Hasta el 24/10/2026 el mismo hilo sincronizaba y reproducía, y las alertas se mostraban desde el hilo de MQTT. En la Pi real eso daba tres problemas:

- **Mientras había una alerta en pantalla, el sync quedaba bloqueado.** Un cambio guardado en el CMS recién se aplicaba al desactivarla.
- **Un cambio de playlist esperaba a que terminara la vuelta en curso,** que con un video largo podían ser minutos. Antes de eso, la pantalla incluso se quedaba quieta en el último contenido hasta el próximo sync.
- **Dos hilos usaban el mismo reproductor de VLC a la vez,** una carrera que puede cerrar el proceso con un error nativo.

Cómo funciona ahora:

- **La playlist gira sin pausa:** al terminar el último contenido sigue el primero.
- **Si el sync trae algo distinto, se corta en el acto** lo que se está mostrando y se pasa a lo nuevo: otra playlist, el apagado por horario o la pantalla de espera. La misma playlist (misma firma: contenidos, archivos y duraciones) no corta nada, así el sync de cada minuto no reinicia la rotación.
- **Una alerta por MQTT corta la playlist y se muestra enseguida.** Al desactivarse se vuelve a la playlist desde el primer contenido. Una alerta por MQTT no pide un sync: despierta al ciclo sólo para volver a aplicar el horario energético con los datos que ya tiene.
- **Un sync que no responde y se reemplaza por el último guardado** (sin red, o un 429) no revive una alerta que se desactivó por MQTT después de guardarlo, y tampoco saca una que llegó por MQTT. Sólo un sync recién hecho dice la verdad sobre la alerta. Pasó el 24/10/2026: la alerta reaparecía medio segundo después de desactivarla.
- **Después de un 429, se reintenta cuando dice el CMS** (`Retry-After`, unos segundos) y no en el próximo intervalo. El límite es de 4 syncs por minuto (`config/packages/rate_limiter.yaml`).

**Contenidos que cierran el reproductor** (`spui/guardia.py`). Un archivo que VLC no aguanta puede matar el proceso con un error que Python no puede atrapar. systemd lo reinicia, vuelve a mostrar el mismo contenido y entra en un bucle. Por eso, antes de cada contenido se anota cuál es, en `/dev/shm`: en memoria, para no gastar la SD, y se borra al reiniciar la Pi. Si el proceso muere dos veces seguidas mostrando el mismo contenido, se saltea, y el CMS lo muestra en el diagnóstico del reproductor. Volver a subir el archivo (otro hash) o desplegar otra versión del cliente lo vuelve a intentar.

**Cuando VLC se traba** (`spui/trabas.py`, desde el 29/12/2026). Una llamada a VLC puede no volver nunca: no hay error, la pantalla queda congelada con lo que estaba y el resto del programa sigue (sincroniza, atiende MQTT). El 29/12/2026, además, el reinicio pedido desde el CMS esperó a ese hilo para siempre y hubo que desenchufar la Pi. Dos redes de seguridad, con la misma salida: cerrar el proceso para que systemd lo levante a los 10 s.

- **El vigía de la reproducción:** cada espera del reproductor «late» (todas pasan por `Player._atender_ventana()`, cada 0,2 a 0,3 s). Si pasan 90 s sin latir, anota en el Historial «La reproducción se trabó mostrando «…»: se reinició el programa.» y cierra el proceso. Una descarga no cuenta: puede tardar minutos. Si el que no corrió fue el vigía mismo, el detenido fue el proceso entero (un `SIGSTOP`, como en CP08 «colgado»), no la reproducción: al volver, la cuenta empieza de nuevo (30/12/2026). Como no hay cierre limpio, el próximo arranque lo cuenta como un fallo, y la guardia, el contenido que estaba: si traba dos veces seguidas, se saltea.
- **El cierre con límite:** el cierre ordenado tiene 20 s; si algo no responde, se cierra igual (y se anota).

Antes de cerrar por una traba, vuelca en el journal dónde estaba cada hilo (`faulthandler`), bajo «--- Pilas de los hilos (para encontrar la traba) ---»: la causa de fondo está ahí.

### Cómo muestra cada contenido

**Duración.** La regla vive en un solo lugar, `PlaylistItem::getDuracionEfectiva()`. El CMS la calcula y la manda en `duracion_efectiva_seg`, la Pi la obedece y la ventana de ítems del CMS muestra exactamente eso (`etiquetaDuracion()`; `playlists/items.js` repite la regla para recalcular mientras se arma la lista):

| Contenido | Único en la playlist | Comparte playlist |
|---|---|---|
| Video | Se repite en bucle | Dura lo que dura el archivo |
| Con duración propia | Esa duración | Esa duración |
| Permanente (sin duración) | Queda fijo | 10 s (`DURACION_EN_ROTACION`) |
| Cronograma | Gira sus páginas sin fin (`null`) | Pasa todas sus páginas una vez y sigue (viaja `10`, pero la Pi sólo mira que venga un valor) |

En el panel, un cronograma dice **En bucle** o **Según sus páginas**, no el número (16/12/2026: decía «10 s»). El valor que viaja no cambió: con `null` en rotación, la Pi (`player.py`, `_mostrar_cronograma`) lo dejaría girando para siempre.

La duración de un video no la escribe nadie: el CMS la lee del archivo al subirlo (`VideoInspectorService`) y la vuelve a leer si se reemplaza. En la Pi, un video termina cuando VLC informa el final, no a reloj; su duración es sólo el máximo a esperar. Antes se esperaba la duración a reloj y un video sin duración cargada se cortaba a los 10 s.

**Qué videos se aceptan.** Sólo MP4 o MOV con H.264, hasta 1920×1080 (en cualquier orientación) y hasta 30 cuadros por segundo. Es lo que la Pi 4 reproduce fluido: decodifica H.264 por hardware hasta 1080p. Un 1080p a 24 fps se vio fluido en el equipo el 24/10/2026; un 2560×1440 se trababa y llegaba a congelar la pantalla. El CMS lo controla dos veces:

- **En el navegador**, al elegir el archivo (`video-archivo.js`): resolución y duración, antes de subir nada.
- **En el servidor**, al guardar (`VideoInspectorService`): además el códec y los cuadros por segundo, leídos de las cajas del MP4 sin ffprobe ni librerías. Un MP4 **fragmentado** (el que arman los sitios que bajan videos de YouTube) declara duración cero en su encabezado: ahí la duración y los cuadros por segundo salen de sumar sus partes (`moof`). Antes del 29/12/2026 se rechazaba con «No se pudo determinar cuánto dura el video», aunque el navegador mostrara la duración.

WebM y OGG se dejaron de aceptar: la Pi los decodifica por software. Los casos de prueba están en `tools/verificacion/video.php`, dentro de la suite.

**Las imágenes se adaptan al subirlas** (`ImagenNormalizerService`): se giran según la orientación EXIF de la foto, se achican para entrar en 1920×1080 (en cualquier orientación) y se guardan como JPEG, o como PNG si tienen transparencia. La que ya cumple no se toca. Una foto de celular de 4608×3456 girada por EXIF cerraba VLC en la Pi (24/10/2026). A diferencia de los videos, no se rechazan: achicarlas no pierde nada que la pantalla pueda mostrar, y quien carga contenido sube fotos de celular todo el tiempo. Los casos de prueba, incluidas las 8 orientaciones EXIF, están en `tools/verificacion/imagen.php`.

**No hay tipo YouTube** (desde el 28/10/2026). Un video de YouTube se baja desde la PC y se sube como video: así pasa por las mismas validaciones (H.264, ≤1080p, duración real) y la Pi lo muestra fluido y sin red. Se probaron dos caminos antes de decidirlo:

- **VLC no abre un link de YouTube:** queda en `State.Opening` y no muestra nada.
- **Descargarlo en la Pi con `yt-dlp`** (con Deno y ffmpeg) anduvo desde la PC, pero YouTube frenó a la Pi en todos sus modos de acceso, con un 429 y "Sign in to confirm you're not a bot". Destrabarlo exigía iniciar sesión con una cuenta (cookies), algo que no corresponde en un sistema institucional, y depender de que YouTube "confíe" en cada reproductor del campus.

La migración `Version20261028190000` borró los contenidos de ese tipo que había. Si una playlist vieja trae un tipo que el cliente no conoce, la Pi lo saltea en el acto y lo anota una sola vez en el registro.

**Texto, imagen, QR y cronograma se ven como en la vista previa del CMS** (desde noviembre 2026):

- **Plantilla y tema.** Cada uno se dibuja con su plantilla (institucional o sin plantilla) y su tema (claro, oscuro o automático).
  - Lo dibuja `spui/tv.py` con Pillow, con las medidas, colores y fuentes de `assets/spui/css/pantalla-tv.css`. Museo 300 y 700 y los logos van en `pi-client/assets/`. Si se cambia el CSS, hay que cambiar `tv.py`. **Los textos en turquesa** (el título «Cronograma de hoy» y el rótulo «Escaneá con tu celular») usan en el tema claro un turquesa más oscuro, `#147C80` (`--tv-turquesa-texto` y `TEMAS['clara']['turquesa_texto']`): el de la marca, `#1CA1A7`, daba 2,9:1 sobre el fondo claro, por debajo del 3:1 de WCAG para letra grande, y el nuevo da 4,6:1 (02/01/2027). Las franjas, los bordes y la barra «En curso» siguen con el de la marca, y en el tema oscuro no cambia nada. `pi-client/tests/test_tv.py` (`ContrasteTest`) falla si el contraste baja de 3:1.
  - El automático es claro de 07:00 a 19:00. El horario llega en el sync (`tema_horario`) y se ajusta con `SPUI_TEMA_CLARO_DESDE` / `SPUI_TEMA_OSCURO_DESDE` en el CMS.
- **La ventana.** Lo muestra una ventana pygame (`spui/ventana.py`, paquete `pygame-ce`), siempre la misma: un contenido reemplaza al otro sin que se abra ni se cierre nada.
  - VLC queda para el video y el sonido de las alertas, y dibuja el video **dentro** de esa ventana (`set_xwindow`).
  - Una pantalla que no es 16:9 se ve entera, con franjas negras, sin deformarse.
- **El cronograma.**
  - Lo de hoy que no terminó, armado en páginas por altura. Nada se corta ni se achica: una materia larga baja de renglón.
  - Cada página queda sus segundos y se desliza a la izquierda mientras entra la siguiente (1,4 s, la misma curva que el CSS). Se redibuja sólo la tabla.
  - En una rotación pasa todas sus páginas una vez. Si está solo en la playlist, sigue girando y se vuelve a dibujar en cada vuelta: lo que terminó desaparece y lo que empezó pasa a "en curso".
- **Por qué la semana entera.** El sync manda en `contenido.cronograma` las clases (con su máscara de días) y los eventos de hoy a 7 días, más la vigencia. La Pi elige el día y la hora con las mismas reglas que `PantallaTvService` (`tv.filas_del_dia()`).
  - Así pasa sola de un día al otro.
  - Sin conexión con el CMS sigue mostrando lo que corresponde con lo que tiene en caché.
  - El campo anterior, `cronograma_items` (sólo lo de hoy), se sigue mandando para una Pi sin actualizar.
- **La hora en vivo** (desde el 03/11/2026, 24 h, sin segundos): con plantilla, grande en la cabecera con la fecha debajo; sin plantilla, en una píldora oscura arriba a la derecha (no sobre un video, que lo dibuja VLC). Es la hora que confirma el CMS (`spui/reloj.py`).
  - **Cómo se actualiza:** la lámina guarda el recuadro de la hora (`Lamina.zona_hora`) y la ventana repinta sólo ese recuadro al cambiar el minuto, sin redibujar la pantalla.
  - **Sin la ventana** (el método por VLC) no se dibuja, porque quedaría congelada.
  - **En la vista previa del CMS** la mantiene al día `vista-tv.js`, con la hora del navegador.
- **La pantalla de espera** (cuando no hay nada programado ni playlist de respaldo) es institucional desde el 03/11/2026 (`Dibujante.espera()`).
  - **Qué muestra:** la cabecera con el logo, la hora y la fecha; al medio, sobre el azul, el molino en un círculo blanco, "Universidad Nacional de Rafaela" y "Sistema de Pantallas Informativas", con el filete de la marca entre los dos; el lugar en el pie.
  - **Por VLC** (sin la ventana) va sin hora ni fecha.
  - **Reemplaza** al cartel azul con "UNRaf".
- **Del video a lo que sigue** (03/11/2026). Antes de arrancar un video se deja dibujado el contenido siguiente, para la hora en que el video va a terminar (`Player._precargar_siguiente()`). Al terminar, se pinta en la ventana y recién ahí se saca a VLC, que al final queda en negro. Si el video se atrasa más de 90 s o cambió el tema o el día, se dibuja de nuevo.
- **Cuándo se redibuja.** Cada pantalla se dibuja una vez por momento: el día, el tema y, en el cronograma, el minuto. Un contenido permanente se redibuja solo cuando cambia la fecha de la cabecera o llegan las 19.
- **El volumen** (18/12/2026) es de cada pantalla, de 0 a 100 % y relativo al del TV, como el brillo: el TV queda en el nivel que le dejaron al instalarlo y desde el CMS se baja por debajo. El sync lo manda en `audio: {contenido, alertas}`; la Pi le pone el del contenido a los videos y el de alertas al sonido y al video de una alerta (`Player.fijar_audio()`, `_aplicar_volumen()`). Un cambio se oye en el video que está sonando, sin esperar al siguiente, y sin red sigue el del caché. No se usa CEC: sólo manda «subir» o «bajar» de a un paso, muchos TV lo ignoran y no se puede leer en qué nivel quedó.
- **El brillo por software** (pantallas sin DDC/CI) es un velo negro encima de la ventana. Se aplica al instante, sin recargar el contenido. Sobre un video sigue siendo el filtro `adjust` de VLC.
- **Si algo falta,** se sigue viendo con el método anterior, y el motivo llega al panel en el diagnóstico del reproductor:
  - **Sin pygame, o si la ventana no abre:** cada página se guarda como PNG y la muestra VLC, sin animación.
  - **Sin VLC:** se ve todo menos los videos.
  - **A propósito:** `SPUI_VENTANA=false` fuerza el método anterior, para descartar un problema de la ventana en un equipo.
- **Dibujo por software.** `SPUI_ACELERACION=1` le pide a SDL que presente la ventana con la GPU. Queda apagado porque en la Pi 4 lo basado en OpenGL ya dejó la pantalla en negro una vez (`09_instalacion_raspberry.md` §14.1). La velocidad real del deslizamiento queda en el registro: "Deslizamiento de páginas: N cuadros por segundo". En la Pi 4 de banco, con un monitor de 1920×1080, dio 58 por software (02/11/2026), así que la GPU no hace falta.

Sin Pillow, el texto y el cronograma se dibujan como antes (`Player._imagen_de_texto()`): una imagen sobre fondo azul, que se muestra por VLC.

### Por qué sigue andando sin red

Tres mecanismos combinados:

- **Caché SQLite** — la última respuesta de sync completa queda guardada.
- **Prefetch** — al sincronizar se descargan *todos* los archivos de la playlist, no solo el que toca ahora. Cuando se corte la red, ya están.
- **Nunca falla en silencio** — si no hay red ni caché, muestra una pantalla de espera institucional, no un error.

### El Historial de cada Pi (diciembre 2026)

Lo que antes quedaba sólo en el journal de cada equipo se ve en el panel (Reproductores → Más → Historial, `07` §2.4). Se anotan **transiciones, no estados repetidos**, para que sean pocos.

- **En la Pi** (`spui/eventos.py`): `registrar(tipo, nivel, mensaje, datos)` guarda el evento en la tabla `evento` de la misma base SQLite que la caché. El hilo del heartbeat, en cada vuelta y **antes** del heartbeat, manda los pendientes en lotes de 200 (hasta 3 por vuelta) a `POST /api/spui/reproductores/eventos` y borra los que el CMS confirma. Sin red se acumulan (tope 5000: se van los más viejos y se avisa cuántos). Va antes del heartbeat porque, al volver de un corte, es el heartbeat el que hace que el CMS la vea conectada; para entonces lo del corte ya tiene que estar guardado.
- **Qué se anota y dónde:** arranque, con cómo terminó la ejecución anterior (`causa_del_arranque()`: compara el `boot_id` del sistema con el del arranque anterior y si quedó la marca de cierre limpio, `cierre.json`, que escribe `main.py` al recibir SIGTERM: primero, detenido, reinicio ordenado, fallo del programa o corte de corriente); red (`network.VigiaRed`, con `nmcli`: se conectó, la perdió, cambió de red; un cambio de señal no cuenta); servidor (`eventos.VigiaServidor`: dejó de sincronizar —un 429 no cuenta— y volvió, con cuánto duró; lo avisan el ciclo de sync y, desde el 21/12/2026, también el heartbeat, que lo nota al minuto del corte y no al próximo sync, cada 5 minutos, así la duración anotada es la del corte. Un heartbeat que vuelve a andar sólo cierra un corte que vio un heartbeat; uno que vio el sync lo cierra un sync que anda, para no anotar ida y vuelta con el servidor a medias. El motivo sale de `sync._motivo_de()`: «sin red» si no hay conexión, «el servidor no respondió» si se agota el tiempo o responde con error. El «Volvió» se manda apenas se anota, lo cierre el sync o el heartbeat (`enviar_eventos_ahora()`, como el «recibido» de un reinicio), y no con el heartbeat siguiente: así llega junto con el «Se conectó» del CMS); energía y pantalla detectada (`energia.py`); archivo dañado descartado (`sync.py`, `cache.py`) y contenido que cerró el reproductor (`guardia.py`); temperatura sobre 80 °C y de vuelta bajo 75 (`telemetria.py`); alerta recibida, con la demora desde `activada_en`, y quitada (`reproduccion.py`, el punto por el que pasan las alertas de MQTT y del sync); problema nuevo o resuelto del diagnóstico (`heartbeat.py`, comparando sin el detalle entre paréntesis para no anotar ida y vuelta). Lo ya informado se guarda en `<SPUI_CACHE_DIR>/diagnostico-informado.json`, sólo cuando cambia (21/12/2026): después de un reinicio, un problema que la pantalla tiene desde siempre (sin CEC, sin DDC/CI) no se vuelve a anotar como nuevo. En los primeros 3 minutos de cada arranque (`GRACIA_AL_ARRANCAR_SEG`) no se anota nada como resuelto, porque el diagnóstico todavía no está completo (el horario llega con el primer sync y la pantalla se detecta al rato); un problema que sí se resolvió en el reinicio se anota pasado ese margen.
- **La hora:** cada evento guarda la hora corregida con la del CMS (`Reloj.marca()`) y si era confiable. Si no lo era, guarda también el monotonic y el `boot_id`: al mandarlo, si es el mismo arranque y la hora ya está confirmada, se recalcula la exacta; si no, viaja con `hora_aproximada` y el panel lo marca con ≈ (decisión de Mateo, 16/12/2026).
- **En el CMS:** `SyncController::eventos()` (la ruta va junto a sync y heartbeat: sigue habiendo cuatro controllers de API), autenticado con la clave del reproductor, 6 envíos por minuto (`spui_reproductor_eventos`). `HistorialReproductorService::recibir()` guarda en `evento_reproductor`; el `uid` que pone la Pi es único por reproductor, así un lote que se reenvía porque se perdió la respuesta no se duplica. **Dos envíos del mismo lote a la vez** (02/01/2027): `recibir()` bloquea la fila del reproductor (`SELECT … FOR UPDATE`) desde que mira qué uid ya están hasta que graba, así el segundo espera, ve los del primero y los confirma como un reenvío. Antes los dos veían «ninguno está» y el segundo chocaba con el índice único: la VM respondió 500 cuando la Pi volvió a tener red después de 12 h. En la Pi, `HeartbeatSender._enviar_eventos()` tiene además un candado: lo llaman el hilo del heartbeat y el ciclo principal (el «Volvió» de un corte, el «recibido» de un reinicio), y el que llega segundo espera y manda sólo lo que quede. Confirma también los inservibles (sin uid válido, sin mensaje, un tipo que sólo anota el CMS): si no, la Pi los mandaría para siempre. Un tipo desconocido se guarda igual (una Pi más nueva que el CMS).
- **Lo que anota el CMS:** se conectó (heartbeat HTTP y `online` por MQTT, con cuánto estuvo sin señal) y se desconectó (el mantenimiento, con la hora de la última señal), en los mismos puntos que `ConexionPublisherService`; y la clave regenerada.
- **Se actualiza solo:** después de guardar, `HistorialPublisherService` publica `spui/cms/historial/{id}` (sin datos, QoS 0, sin retain). La página del Historial escucha ése y `spui/cms/conexion/{id}` (`conexion-vivo.js`, que acepta varios topics) y vuelve a pedir sus dos zonas. Topic propio para que ningún otro listado se refresque por un evento (decisión de Mateo, 16/12/2026); el usuario web lo lee por el permiso que suma `MqttSecurityService::asegurarClienteWeb()` (clave de caché `.v4`).
- **El resumen** (`HistorialReproductorService::resumen()`): tiempo conectado y cortes salen de los eventos de conexión del CMS; el estado al empezar el período, del último anterior. Si falta un «se desconectó» (el daemon estaba parado), el «se conectó» trae `sin_senal_seg` y el corte se cuenta igual.
- **Se borran solos** a los `SPUI_HISTORIAL_DIAS` (90), en el mantenimiento.

### La hora, el TV y los datos viejos (noviembre 2026)

Decisiones de Mateo del 02/11/2026:

- **La hora: la de la Pi si está sincronizada por internet; si no, la del CMS** (`spui/reloj.py`; opción B, decisión de Mateo del 23/12/2026).
  - **Por qué hace falta.** La Pi no tiene reloj con pila: al arrancar vuelve a la hora con la que se apagó hasta que NTP la corrige, y sin internet eso puede no pasar.
  - **Cómo se corrige.** El CMS manda su hora y su zona en cada sync y cada heartbeat (`servidor_ts`). El cliente guarda la diferencia y la usa para el cronograma, el tema automático, el horario energético y los vencimientos **sólo si la Pi no está sincronizada por NTP** (`timedatectl`, `NTPSynchronized=yes`, consultado como mucho una vez por minuto): recién arrancada sin internet, o en una red sin salida.
  - **Con NTP manda la Pi.** El 19/12/2026 la VM volvió de estar suspendida con el reloj 12 minutos atrasado y la Pi, que tenía la hora exacta, la reemplazó por la del servidor. Ahora, si con NTP las dos difieren más de un minuto, la Pi lo anota en el registro y en su **Historial** (tipo «Servidor», atención: «La hora del servidor difiere … de la de la Pi, que está sincronizada por internet: se usa la de la Pi. Revisá el reloj del servidor.»), una vez por cada cambio de la diferencia, y cuando vuelven a coincidir lo anota también. La zona horaria sigue saliendo del CMS. Con el servidor corrido, el servidor y la Pi pueden discrepar unos minutos en lo que decide el servidor (por ejemplo, cuándo vence un QR): queda a la vista en el Historial.
  - **Sin tocar el sistema.** El reloj del sistema no se cambia (no hace falta root), así que el journal puede seguir con la hora vieja hasta que NTP la arregle.
  - **Mientras la hora sea dudosa** (el CMS todavía no la confirmó y `timedatectl` no dice `NTPSynchronized=yes`), el horario energético no apaga la pantalla.
  - **El límite con HTTPS** (medido en R1, 04/12/2026, `10` §4). Si el reloj de la Pi quedó **antes de la fecha de emisión del certificado** del servidor, la Pi lo rechaza (`certificate is not yet valid`). Entonces no hay sync, ni heartbeat, ni MQTT, y el CMS no puede mandarle la hora: la corrección depende de NTP. La pantalla sigue con el caché, pero no recibe cambios ni alertas. Un atraso menor (horas) sí lo corrige el CMS.
- **El TV apagado con el control** se respeta (`spui/cec.py`).
  - **Cómo se entera.** Si el TV responde a HDMI-CEC, queda corriendo un `cec-client` que escucha lo que avisa el TV. Nunca le pregunta nada.
  - **Qué hace.** Si el TV avisa que pasó a reposo en pleno horario, y no es el eco de una orden nuestra de apagar, queda apagado hasta el próximo encendido del horario o hasta que lo enciendan con el control. En el panel aparece en el diagnóstico del reproductor.
  - **La excepción.** Una alerta lo enciende igual.
  - **Sin CEC** (como el monitor Philips de banco) no hay forma de saberlo sin consultar, así que no se hace nada.
  - **Un solo cliente CEC.** Mientras el `cec-client` corre, las órdenes de encender y apagar salen por él: dos clientes a la vez se disputan el adaptador.
- **Encender por CEC es "a mejor esfuerzo":** se manda al arrancar y en cada encendido del horario o por una alerta, con dos reintentos a los 10 y a los 20 s por si el TV tarda en despertar. Si ya estaba encendido, la ignora.
- **Un cronograma con más de 24 h sin sincronizar** lo avisa en el pie de la plantilla institucional: "Actualizado el 31/10 a las 18:40" en lugar del edificio. Se calcula con la hora del CMS que vino en ese sync, y no se muestra mientras la hora sea dudosa.

---

## 6. La alerta

Es el único caso donde el CMS le manda a la Pi el dato completo sin esperar a que le pregunte (el otro mensaje que empuja, `sync_ahora`, es sólo un aviso — §6.1).

```
Admin presiona "Activar"
        │
        ├──► Se marca activa en la base
        │
        └──► MQTT: topic spui/alertas/emergencia (con retain)
                  └─► cada Pi la recibe en el acto e interrumpe lo que esté mostrando
```

Ese es el caso de una alerta **global**. Una alerta puede apuntar a pantallas concretas (tabla `alerta_pantalla`): entonces se publica en `spui/alertas/reproductor/{id}` de cada reproductor afectado, también con `retain`.

Todos esos mensajes salen por **una sola conexión** al broker: el CMS se conecta una vez, publica en cada topic destino y se desconecta (`AlertaPublisherService::publicarTanda()`). Antes abría una conexión TLS nueva por topic (~30 ms cada una), así que una alerta a 100 pantallas tardaba en llegar a la última unos 3 s más que a la primera. Si la conexión se corta a mitad de la tanda, reconecta una vez y sigue con lo que faltaba; si tampoco puede, lo registra en el log y la alerta igual llega por el próximo `/sync`. Activar nunca falla por culpa del broker.

**`retain` es importante:** el broker guarda el último mensaje del topic, así que una Pi que estaba apagada y arranca después recibe la alerta apenas se conecta. Y si MQTT no está disponible, la alerta igual llega en el próximo `/sync` — solo tarda más.

**Sonido de alerta.** Cada alerta puede tener un sonido personalizado (MP3/WAV, hasta 5 MB, subido desde el formulario del CMS). El payload MQTT y el REST de `/sync` llevan `sonido_url`/`sonido_hash` (no el archivo en sí), así que el sonido correcto se conoce desde el primer instante, sin depender de un segundo round-trip. Si no hay sonido personalizado, o no se puede descargar (sin red, archivo corrupto, etc.), el reproductor genera y usa un tono propio (dos frecuencias tipo "beep-beep", vía el módulo estándar `wave` de Python) — la alerta nunca queda muda por falta de configuración o de conectividad. Mientras la alerta siga activa, vuelve a sonar apenas termina — el reproductor consulta el estado real de VLC, no un reloj fijo — con una pausa opcional de `SPUI_ALERTA_SONIDO_INTERVALO_SEG` (0 por defecto) y con el **volumen de alertas** de la pantalla (§5; `SPUI_ALERTA_SONIDO_VOLUMEN` en `spui.env` queda sólo para un CMS que no lo manda), y se corta de inmediato al desactivarse: la repetición vive dentro del mismo bucle que decide si la alerta sigue viva, no en un timer aparte, para que sea imposible que quede sonando después de que la alerta terminó.

**El dashboard del CMS se actualiza solo, pero no por Mercure.** El proyecto integró `symfony/mercure-bundle` en su momento, pero nunca se completó del lado del navegador: no hay ningún consumidor `EventSource` en el frontend, y `MERCURE_URL` sigue apuntando al valor por defecto. Lo que realmente refresca el panel es `auto-refresh.js` (tarea 1.7.b) — polling cada 20s a la misma ruta del dashboard, con pausa si la pestaña está oculta o hay un modal abierto — más el push por WebSocket MQTT de §3.4 de `docs/README.md`. Desde el 15/10/2026 SPUI ya no publica nada en Mercure: cada Activar/Desactivar esperaba 2 s el timeout de un hub que no existe (medido en `docs/pruebas/2026-10-13_analisis.md`). El bundle sigue instalado porque es config compartida del monorepo. Ver `docs/README.md` para el resto de las decisiones de la tarea 1.7.

Una alerta activa **enciende la pantalla aunque el horario energético diga que debe estar apagada**: avisar una evacuación pesa más que el ahorro.

### 6.1. Los cambios llegan en segundos: `sync_ahora`

Sin ayuda, un cambio hecho en el CMS tardaría hasta un ciclo de sync (5 min) en verse. Para evitarlo, cada vez que se guarda algo que afecta a una pantalla —programación, playlist y sus ítems, contenido, ítems de cronograma, horario energético, datos de la pantalla— el controller:

1. resuelve **a qué reproductores afecta** con `AlcanceReproductorService` (una playlist, por ejemplo, llega a todas las pantallas que la tienen de respaldo o en una programación);
2. llama a `ComandoPublisherService::pedirSyncAhora()`, que publica `{"accion":"sync_ahora"}` en `spui/comandos/reproductor/{id}` de cada uno.

La Pi, al recibirlo, adelanta su próximo sync. Es el patrón **"señal MQTT + pull HTTP"**: el mensaje no lleva datos, sólo el aviso, así que los datos siguen viajando por HTTP con la autenticación y la verificación de hash de siempre. Se publica sin `retain` y con QoS 0: es un aviso transitorio, y un reproductor que se conecta mañana no tiene por qué recibir un "sincronizá ahora" de un cambio viejo. Si el broker está caído, se loguea y el CMS sigue; el cambio llega en el sync periódico.

### 6.2. Acciones sobre reproductores desconectados

Toda acción del CMS que cambia lo que muestra un reproductor se **rechaza si ese reproductor está desconectado** (sin heartbeat dentro de `SPUI_UMBRAL_CONEXION_SEG`). El motivo: el operador vería el cambio guardado en el panel y daría por hecho que llegó a una pantalla que no lo va a recibir hasta quién sabe cuándo.

- **En la interfaz**, el botón aparece atenuado y su tooltip nombra al equipo caído y hace cuánto (`AlcanceReproductorService::motivoBloqueo()`, macro `templates/_macros/bloqueo.html.twig`).
- **En el servidor**, `BloqueoOfflineTrait::bloquearSiOffline()` repite el chequeo y devuelve 409 (JSON en los modales, flash + redirect en navegación normal). Es necesario además de la interfaz porque las rutas son alcanzables directo y porque el equipo se puede caer entre que se dibujó la página y el clic.
- **Excepción deliberada: activar y desactivar una alerta** (también «Guardar y activar»; desde el 31/12/2026, decisión de Mateo). Bloquear sólo conseguía que tampoco la recibieran las pantallas conectadas: con «Todas las pantallas» alcanzaba un equipo caído para no poder mandar una evacuación, ni apagar una alerta en curso. El reproductor caído se pone al día solo al volver, porque su primer sync le dice si hay una alerta activa o ninguna (`alerta_segun_sync()` en `pi-client/main.py`). El aviso de éxito sale en amarillo y nombra esas pantallas (`AlertaCmsController::avisoDesconectadas()`). Editar una alerta activa sigue sin poder hacerse: primero se desactiva.
- **Excepción deliberada: dar de baja un reproductor.** Es justamente lo que se hace cuando un equipo se rompió y no va a volver; bloquearlo dejaba el hardware muerto imposible de sacar del sistema. No cambia lo que muestra ninguna pantalla activa, y la baja revoca su usuario del broker.
- **El bloqueo se actualiza solo en la pantalla abierta, por push.** Reproductores y Alertas se refrescan cada 20 s (`auto-refresh.js`). El Dashboard, cada 20 s **y además** por este mismo aviso (desde el 30/10/2026), para que conectado/desconectado cambie en el momento. Pantallas, Contenidos, Playlists y Programación no hacen polling: el CMS publica `spui/cms/conexion/{id}` (`ConexionPublisherService`) en los tres puntos donde el estado cambia de verdad —el heartbeat HTTP y el `online` por MQTT, sólo si el equipo venía caído, y el mantenimiento cuando lo marca caído—, siempre **después** de grabar. El navegador, suscrito por WebSocket con el usuario de sólo lectura `spui-cms-web` (`conexion-vivo.js`), vuelve a pedir la tabla; el mensaje no se interpreta, sólo dispara el pedido. Se agrupan avisos simultáneos, se espera a que se cierre un modal abierto, y al reconectarse el socket se pide la tabla una vez por si se perdió un aviso. Lo publica el CMS y no la Pi porque el LWT de la Pi no cambia el estado calculado (ver `Reproductor::estadoCalculado()`), y porque escuchar el `online` de la Pi tendría una carrera con la escritura del heartbeat.


### 6.3. Reinicio remoto (diciembre 2026)

Reproductores → Más → **Reiniciar reproductor** (el programa) o **Reiniciar equipo** (la Pi). Uno por vez por reproductor, como mucho cada 2 minutos, sólo con el equipo conectado y con CSRF (`ReproductorCmsController::reiniciar()`, `ReinicioRemotoService::pedir()`). El control y el alta van con la fila del reproductor bloqueada (`SELECT … FOR UPDATE`), así dos pedidos simultáneos no pasan los dos.

- **El pedido:** se guarda un `ComandoReproductor` con los problemas que informaba la Pi en ese momento y se publica en el topic de comandos que ya existía, `spui/comandos/reproductor/{id}`: `{"accion":"reiniciar","tipo":"programa"|"equipo","comando_id":N}`. **Con QoS 1** y esperando la confirmación del broker (`ComandoPublisherService::pedirReinicio()`), a diferencia de `sync_ahora`: si se pierde, no hay sync periódico que lo reemplace. Si el broker no lo acepta, el pedido se borra y el panel lo dice.
- **En la Pi** (`spui/comandos.py`): anota el pedido en `<SPUI_CACHE_DIR>/comando-pendiente.json` y manda enseguida al CMS el evento «recibido» del Historial (`HeartbeatSender.enviar_eventos_ahora()`). El **programa** termina ordenadamente y systemd lo levanta (`Restart=always`, 10 s). El **equipo**: el reproductor no tiene `sudo`; deja `/run/spui/reiniciar` y la unidad de root `spui-reiniciar.path` lo ve y dispara `spui-reiniciar.service`, que borra el archivo y hace `systemctl reboot` (`pi-client/sistema/`). `/run/spui` la crea systemd para el usuario del servicio (`RuntimeDirectory=spui`), así sigue al usuario cuando `endurecer.sh` lo cambia (decisión de Mateo, 18/12/2026), y vive en memoria: después del reinicio no queda nada que lo vuelva a disparar. Sin la unidad, la Pi no reinicia y manda un evento «fallo» con el motivo.
- **La vuelta:** el primer evento de arranque lleva el `comando_id` (`comandos.comando_pendiente()`), y el resumen del Historial lo cuenta como reinicio pedido.
- **El resultado** (`ReinicioRemotoService`): los eventos de la Pi pasan el comando a `recibido` y a `volvio` (`SyncController::eventos()`); el heartbeat que llega al menos 60 s después de volver compara los problemas de antes y de después y lo cierra (`completado`). **Sólo cuenta un problema nuevo** (decisión de Mateo, 20/12/2026): uno que ya estaba antes del pedido, como un TV sin HDMI-CEC, no lo causó el reinicio, así que el resultado es verde («sin problemas nuevos», con cuántos siguen) y ámbar sólo si apareció alguno («con un problema nuevo: …», con la lista completa). La comparación es por texto, sin espacios de más ni el punto final (`ComandoReproductor::problemasNuevos()`, `problemasQueSiguen()`, `problemasResueltos()`). Se espera ese minuto porque el primer heartbeat sale antes de que la Pi termine de detectar la pantalla (decisión de Mateo, 18/12/2026). **Sin «recibido» en un minuto** (la Pi lo manda en segundos), el heartbeat o el mantenimiento lo cierran en rojo, «La Pi no confirmó el pedido», porque puede no haberse reiniciado; si la confirmación llega después, se reabre. Con «recibido» y sin volver en 5 minutos, el mantenimiento lo cierra: «No volvió en 5 minutos». Si vuelve después (se reabre), también espera su minuto antes de comparar: el mantenimiento no cierra uno que volvió hace menos de 60 s (21/12/2026; antes lo comparaba en el acto, con el diagnóstico todavía vacío). La duración usa el mismo texto en el resultado, el Historial y el modal («5 min 26 s», `ComandoReproductor::tardoTexto()`), y el «recibido» nunca queda antes del pedido aunque el reloj de la Pi vaya unos segundos atrás. «Sin problemas» se dice «sin problemas informados», porque la Pi sólo informa lo que detecta (18/12/2026). **En la tarjeta, un chip; el detalle, en un modal** (20/12/2026, pedido de Mateo: el aviso fijo sobrecargaba la tarjeta). El chip (`ComandoReproductor::chipVisible()`, `chipEtiqueta()`) aparece mientras el reinicio está en curso («Reinicio en curso», azul y con latido) o si terminó con un problema que nadie marcó como visto («Reinicio con problemas», «Reinicio sin confirmar», «Reinicio: no volvió», «Reinicio: no se pudo», en ámbar o rojo); si terminó bien, no se muestra. Toma el último pedido de cada reproductor, sin límite de tiempo (`ComandoReproductorRepository::ultimosDe()`), para que un problema no se pierda. Al tocarlo se abre `ReproductorCmsController::reinicio()` (`templates/reproductores/_reinicio_detalle.html.twig`): el aviso (`_reinicio.html.twig`, `avisoTexto()`, con la línea de pasos mientras espera y «N.º intento fallido seguido»), el pedido (qué, cuándo, quién, cuándo lo recibió y cuándo volvió) y tres listas completas: **Problemas nuevos**, **Seguían de antes del pedido** y **Se resolvieron**. Nada se recorta con «…»: el resultado y el mensaje del Historial son `TEXT` (antes se cortaban a 300 caracteres y cada problema a 90). **Entendido** (`reinicioVisto()`, con CSRF) marca el resultado como visto, saca el chip y lo anota en el Historial con quién fue; un reinicio que se reabre vuelve a mostrarlo. El modal avanza solo: su contenido va en `data-spui-vivo-url` y `conexion-vivo.js` lo vuelve a pedir (`?parcial=1`) con cada aviso de `spui/cms/historial/+`, que Reproductores escucha además de los de conexión; cada cambio del reinicio publica ahí después de grabarse. **Ver** sigue mostrando el aviso en **Último reinicio pedido**. Los textos del panel van en lenguaje común, sin remitir a la documentación («La Pi no confirmó el pedido en un minuto: … si vuelve y lo confirma, esto se actualiza solo»). **La Pi ignora un pedido repetido** (`pi-client/spui/comandos.py`): MQTT con QoS 1 puede entregar el mismo `comando_id` dos veces, y el mismo número dentro de los 10 minutos no se vuelve a hacer (`ultimo-comando.json`; no se compara «menor o igual» porque la Pi cambia de servidor y cada uno numera por su cuenta).


### 6.4. Los avisos y la campana (diciembre 2026)

La **campana** del encabezado (`templates/base.html.twig`) reemplazó al botón «Avisos» del Dashboard (decisión de Mateo, 21/12/2026). Junta lo que requiere atención, para cada usuario.

- **El registro** (`Aviso`, tabla `aviso`): cada aviso tiene tipo, categoría (una de las 10 de las preferencias), nivel (urgente, atención o informativo), una **clave** que identifica la situación (`reproductor_desconectado:17`; no se abren dos iguales a la vez), título y detalle en español sin jerga, el enlace como ruta y parámetros (se arma con el router), y cuándo se abrió y se cerró. **Leído es de cada usuario** (`AvisoLectura`, única por aviso y usuario de la intranet).
- **Los revisores** (`src/Service/Avisos/`, interfaz `RevisorAvisos` con la etiqueta `spui.revisor_avisos`): cada uno dice qué pasa **ahora**. `AvisosService::revisar()` los junta, abre lo nuevo, actualiza el texto de lo que sigue (la temperatura, cuántos intentos) y cierra lo que ya no aparece; un revisor que falla no frena a los demás ni cierra lo suyo. Agregar un tipo de aviso es agregar una clase. Los siete de la etapa 4, con los criterios aprobados el 21/12/2026:
  - `ReproductorDesconectadoRevisor`: desconectado **con el mismo criterio que el panel** (`SPUI_UMBRAL_CONEXION_SEG`, 150 s) y su pantalla en horario de encendido, con el mismo criterio que la Pi (sin regla para hoy, encendida). Se revisa además **en el momento en que cambia la conexión**: `ConexionPublisherService::avisar()` (el heartbeat, el `online` del daemon y el mantenimiento) corre `revisar()` sólo de este tipo, así la campana va junto con la tarjeta (decisión de Mateo, 22/12/2026; el 21/12 eran 5 minutos y en la prueba en la VM se notaba la diferencia);
  - `ReproductorSinRegistrarRevisor`: sin señal nunca, dado de alta hace más de **1 h** (`Reproductor::creadoEn`; los anteriores al 21/12/2026 no la tienen y cuentan como viejos);
  - `TemperaturaAltaRevisor`: abre en `SPUI_TEMP_ALERTA_CELSIUS` (80 °C) y cierra **bajo 75 °C**, con una lectura de los últimos 15 minutos;
  - `CpuAltaRevisor`: el promedio de 10 minutos sobre `SPUI_CPU_ALERTA_PORCENTAJE`;
  - `ProblemaInformadoRevisor`: lo que informa la Pi. **No lo cierra en los primeros 3 minutos después de un arranque** (el evento `arranque` del Historial, por su hora de llegada): recién arrancada, la Pi manda el diagnóstico vacío hasta detectar la pantalla, y el aviso se cerraba y se volvía a abrir como nuevo en cada reinicio (22/12/2026, en la VM). Es el mismo margen que usa la Pi en su Historial;
  - `ClaveInvalidaRevisor` y `TareasDetenidasRevisor`: lo mismo que mostraba el Dashboard. La clave anterior de un reproductor **no autentica** (`ReproductorAuthService`: durante 48 h sólo sirve para nombrar al equipo que la usa), así que una Pi con la clave vieja ya cae acá, nombrada; el plan tenía un aviso aparte para «la clave anterior vence y la Pi todavía la usa», y no se hizo porque partía de que esa clave seguía andando (22/12/2026).

  **Los de la etapa 6b-1** (22/12/2026: el estado de pantallas, playlists, reglas y reproductores):
  - `PantallaSinContenidoRevisor` (urgente, «Pantallas sin contenido»): pantalla activa, con reproductor y en su horario de energía, que no tiene nada vigente para mostrar, así que la Pi muestra la pantalla de espera. Se decide con **`ContenidoPantallaService`**, sacado de `SyncController` para que el aviso y el sync no puedan discrepar (regla en horario; si su playlist no tiene nada vigente, el respaldo; si tampoco, espera). El horario de energía, con **`EnergiaPantallaService`**, el mismo que usa `ReproductorDesconectadoRevisor`;
  - `PantallaSinRespaldoRevisor` (atención, misma categoría): pantalla activa sin playlist de respaldo, a cualquier hora (decisión del 15/12/2026);
  - `PlaylistSinVigentesRevisor` (atención, misma categoría): playlist **en uso** (respaldo de una pantalla activa, o de una regla activa que no terminó) vacía o con todo archivado o vencido. Dice quién la usa; con usos en varios edificios, no tiene edificio (la ven todos);
  - `ReglaSinPantallasRevisor` (atención, «Programación»): regla activa y sin terminar cuyo alcance no tiene ninguna pantalla activa (el mismo criterio que `findVigentesParaPantalla()`, al revés);
  - `ReproductorSinActualizarRevisor` (atención, «Conexión»): da señal (heartbeat dentro de `SPUI_UMBRAL_CONEXION_SEG`) pero su último sync tiene más del **doble de su intervalo**: muestra lo que tenía guardado. Un solo aviso para lo que el plan llamaba «no sincroniza» y «usa la caché con el servidor prendido», que desde el servidor son lo mismo (decisión de Mateo, 22/12/2026). Desconectado no cuenta;
  - `ReinicioResultadoRevisor` («Acciones remotas»): el último reinicio de un reproductor terminó mal y nadie tocó **Entendido** (`ComandoReproductor::puedeMarcarVisto()`, el mismo criterio que el chip). No volvió o volvió con problemas nuevos: urgente; no lo confirmó o no lo pudo hacer: atención. **Entendido** lo cierra para todos, junto con el chip (decisión del 22/12/2026); la clave lleva el id del pedido, así que otro reinicio que termine mal es un aviso nuevo;
  - `ReiniciosInesperadosRevisor` (atención, «Problemas que informa la Pi»): más de **2** arranques en 24 h por «fallo» o «corte» (`pi-client/spui/eventos.py`, `_CAUSAS`, sin `comando_id`), por la hora de la Pi. Se cierra cuando en las últimas 24 h quedan 2 o menos.
  **Los de la etapa 6b-2** (23/12/2026: vencimientos y alertas). Avisan **sólo de lo que está en uso** y **uno por cada cosa** (decisiones de Mateo, 23/12/2026); «en uso» lo decide `PlaylistsEnUsoService` (el respaldo de una pantalla activa o la playlist de una regla activa sin terminar), el mismo que usa «playlist sin contenidos»:
  - `ReglaVenceRevisor` («Programación»): regla activa con fecha de fin. Vence al terminar su último día;
  - `ContenidoVenceRevisor` («Contenidos y QR»): un QR activo con vencimiento (`CodigoQr::expiraEn`) o un cronograma con fin de vigencia, en una playlist en uso. Es la misma fecha que decide si se muestra (`Contenido::motivoNoSeMuestra()`);
  - en los dos, **«vence pronto»** se abre con la anticipación más larga que tenga alguien (`PreferenciasService::anticipacionMaxima()`, 7 si nadie la cambió) y guarda la fecha en **`Aviso::venceEn`**; cada usuario lo ve recién dentro de **su** anticipación (`PreferenciasService::todaviaNo()`, que filtra la campana, el número, «Según mis ajustes» de la página Avisos, y no lo cuenta como «oculto por tus ajustes»). Al vencer, «pronto» se cierra y se abre **«venció»** con otra clave (llega de nuevo, sin leer: decisión del 15/12/2026), que todos ven y que se cierra solo a los 7 días, o antes si se cambia la fecha, se desactiva o se borra. La fecha va en la clave: cambiarla cierra el aviso viejo;
  - `AlertaLargaRevisor` («Alertas», atención): alerta activa hace más de 12 h y sin vencimiento; `AlertaVenceRevisor` («Alertas», informativo): alerta activa que vence en menos de una hora. Sin edificio (los ve todo el mundo).
- **El correo** (etapa 8, 23/12/2026; diseño de Mateo, que reemplazó al del plan): `Service\CorreoAvisosService`, que corre `spui:mqtt:subscribe` después de cada revisión de avisos (a mano: `spui:correo:enviar --id=spui`).
  - **Interruptor general** `SPUI_CORREO_ACTIVO` (apagado por defecto): apagado no sale nada ni se acumula; al encenderlo se anota cuándo (caché `spui.correo.encendido_desde`) y no se manda nada abierto antes.
  - **Cada usuario**, en Ajustes de notificaciones → Correo (`PreferenciaNotificacion`, migración `Version20261223131546`): **Recibir correos** (No de entrada; al pasar a Sí se anota `correoActivoDesde`), **Lo urgente, en el momento**, la **hora** y los **días** del reporte diario (como los días de una regla: bit0 = lunes) y los **tipos** que van al correo (`categoriasCorreo`). Los edificios elegidos valen también para el correo. No hay horario de silencio, recordatorio ni «se resolvió».
  - **Lo urgente:** los avisos de nivel urgente que se abren (no silenciados, de sus tipos y edificios), en un correo; los de un mismo ciclo van juntos.
  - **El reporte diario**, a su hora, los días elegidos, **aunque no haya nada** («todo en orden»): lo abierto urgente y de atención, lo que vence, lo cerrado en las últimas 24 horas y el estado de los reproductores de sus edificios. Si activó el correo después de su hora, empieza al día siguiente.
  - **El reporte semanal** (etapa 9, 23/12/2026), con su propio Sí/No (de entrada sí, los lunes a las 07:30), el día y la hora: cómo anduvo la red en los últimos 7 días, en sus edificios. Por reproductor, `HistorialReproductorService::resumen()` (las mismas cuentas que el cuadro del Historial: porcentaje y tiempo conectado, cortes, el más largo, reinicios); los avisos de la semana de sus tipos (por nivel, resueltos, cuánto tardaron en promedio y los que siguen abiertos, sin los silenciados, que salen de los correos; desde el 29/12/2026); las **alertas** que estuvieron activas, con quién las activó y cuánto duraron (`ActivacionAlerta`, que anotan Activar, Desactivar y el mantenimiento al vencer, `HistorialAlertasService`); y los **escaneos de QR** de la semana (`EscaneoQr`, que inserta `CodigoQrController` al redirigir, con la misma retención que el Historial). Uno por semana ISO (`EnvioCorreo` `semanal`, clave `2026-W52`). Migración `Version20261223144610`, que además abre la activación de una alerta que ya estaba activa.
  - **`EnvioCorreo`** (`envio_correo`): uno por (usuario, tipo, clave: `aviso:{id}` o el día), así que no se repite aunque el proceso se reinicie; un error queda anotado y se reintenta hasta 3 veces. Con el último agotado, o los 3 últimos fallados, se abre **«No se pudieron enviar los correos de avisos»** (`CorreoFallaRevisor`, Sistema), que se cierra con el primero que sale bien.
  - **Quién recibe:** el correo de la intranet del usuario (`Shared\Entity\User`, EM `Shared`), si todavía tiene `ROLE_SPUI` o `ROLE_SUPERADMIN` con la jerarquía de roles. En desarrollo (`APP_ENV=dev`) todo va a `SPUI_CORREO_DESARROLLO`, y sin ella no sale nada. Remitente `SPUI_CORREO_REMITENTE` (`intranet@unraf.edu.ar`).
  - **Enlaces absolutos** con `SPUI_URL_PUBLICA` (`config/packages/routing.yaml`, `framework.router.default_uri`): el correo sale del proceso, sin pedido web. Plantillas en `templates/correo/`, con tablas y estilos en cada etiqueta (Gmail y Outlook).
- **La anticipación de cada usuario** (`PreferenciaNotificacion::anticipacionDias`, de 1 a 30, 7 por defecto; migración `Version20261223113413`, que también suma `aviso.vence_en`): en Ajustes de notificaciones, sección «Lo que vence». Guardarla corre en el momento los revisores de vencimiento: una anticipación más larga abre antes los «vence pronto» de todos.
- **Lo guardado en el panel se revisa en el momento** (`EventSubscriber\RevisionAvisosAlGuardar`, 22/12/2026): en cada flush del EntityManager de SPUI anota qué tipos tocó lo guardado (pantallas, playlists, ítems, reglas, contenidos, QR, horarios de energía, ubicaciones y edificios: los de contenido y los de vencimiento; una alerta: los dos de alertas; los ajustes de un usuario: los de vencimiento; un `ComandoReproductor`: el del reinicio; un cambio de `Reproductor::ultimoSync`: «no actualiza su contenido») y, en `kernel.terminate` (con la respuesta ya enviada), corre `revisar()` sólo de esos. Así, asignar una playlist de respaldo cierra su aviso al guardar, y **Entendido** cierra el del reinicio. En la consola no hay `kernel.terminate`: lo de la consola lo revisa el daemon cada minuto.
- **Dónde corre:** dentro de `spui:mqtt:subscribe`, cada `SPUI_INTERVALO_AVISOS_SEG` (60 s), después del mantenimiento. A mano: `spui:avisos:revisar --id=spui`. Como «tareas detenidas» lo tendría que abrir el mismo proceso que se detuvo, lo revisa además el panel al pedir el contador o una página (`AvisosService::revisarSistema()`, como mucho una vez por minuto).
- **Tiempo real, sin sobrecargar la red** (señal MQTT + pedido HTTP): si una revisión abre o cierra algo, `AvisoPublisherService` publica en **`spui/cms/avisos`** sólo `{"v": <versión>}` (QoS 0, sin retain; la versión es el id más alto más la cantidad de cerrados, así sube con cualquier cambio). `core/campana.js` la recibe, espera de 0 a 2 s al azar y pide `GET /spui/avisos/contador` (`{"no_leidos", "urgentes", "v"}`, unos 50 bytes); con la pestaña oculta lo deja para cuando vuelva, e ignora una versión que ya vio. Sólo si no hay broker pregunta cada 2 minutos. El panel se pide al abrirlo (`/spui/avisos/panel`). **Marcar como leído** publica también la señal, con `{"leidos": <id del usuario>, "pestana": …}`: las otras pestañas y navegadores de ese usuario se actualizan, la que marcó la ignora (ya está al día) y las de los demás también, porque leído es de cada uno. Medido el 21/12/2026: **0 pedidos HTTP en 3 minutos** sin avisos nuevos.
- **Una sola conexión MQTT por pestaña** (`core/mqtt-panel.js`, con el `[data-spui-mqtt-panel]` que pone `base.html.twig` y `mqtt.js` cargado una vez ahí): la comparten la campana, `conexion-vivo.js` y el contador de escaneos de un QR (`window.spui.mqtt.suscribir()`). La telemetría en vivo conserva la suya, que existe sólo mientras se la mira. El usuario web del broker suma `spui/cms/avisos` (`MqttSecurityService::asegurarClienteWeb()`, clave de caché `.v5`).
- **Las preferencias de cada usuario** (etapa 5, 22/12/2026): página `/spui/notificaciones` (`NotificacionesCmsController`, entrada **Ajustes de notificaciones** del menú del usuario, botón del mismo nombre en la página Avisos y enlace al pie de la campana; en la UI se llama así desde el 22/12/2026, con el ícono `sliders-horizontal.svg`, para no confundirla con Avisos, que lleva la campana). Se guardan en `PreferenciaNotificacion` (tabla `preferencia_notificacion`, una fila por usuario, migración `Version20261222134641`): `categorias_panel` (mapa categoría → sí/no; la que falta vale sí) y `ambito_edificios` (lista de ids; vacía es «todos»). Quien nunca guardó ve todo. `PreferenciasService::visiblePara()` decide: la categoría prendida y el edificio elegido; **un aviso sin edificio se ve siempre** (tareas detenidas, clave inválida, un reproductor sin pantallas; decisión de Mateo, 22/12/2026). **Un edificio elegido no impide borrarlo:** `PreferenciasService::paraUsuario()` descarta los ids que ya no existen y, si no queda ninguno, vale «todos»; el descarte se guarda en ese momento, con un UPDATE propio, para que un edificio nuevo que reutilizara el número no entre solo en las preferencias de nadie (sin esto, quien había elegido sólo ese edificio dejaba de ver todos los avisos de edificios sin enterarse). El filtro va en `AvisosService::panelPara()`, así que el número, la lista y «Marcar todo como leído» (que marca sólo lo que ese usuario ve) lo respetan; `ocultosPara()` cuenta los que no ve, y la campana lo dice al pie. **Sólo se ofrecen las categorías que hoy tienen avisos** (`PreferenciasService::CATEGORIAS_CON_AVISOS`: conexión, rendimiento, problemas de la Pi, seguridad y sistema; decisión de Mateo, 22/12/2026): el correo y los vencimientos se suman a la página cuando existan. Al guardar, `AvisosService::preferenciasCambiaron()` publica la misma señal que «leído» (`{"v", "leidos": <usuario>}`), y las otras pestañas de ese usuario vuelven a pedir el número. Son sólo del usuario: no cambian lo que ven los demás ni qué avisos se abren.
- **La página Avisos y silenciar** (etapa 6a, 22/12/2026): `/spui/avisos` (`AvisosCmsController::index`, menú lateral **Avisos** y **Ver todos** al pie de la campana) es la historia: tarjetas con estado (abierto, silenciado o cerrado), nivel, categoría, edificio, cuándo se abrió y cuánto duró. Filtros por estado (**Abiertos** por defecto), nivel, categoría, edificio y «Sólo lo mío» (las preferencias del que mira, con el mismo criterio que la campana), más el buscador; la consulta es `AvisoRepository::historia()`. Se actualiza sola con la misma señal que la campana (`conexion-vivo.js` escuchando `spui/cms/avisos`, zona `push`). **Silenciar es para todos y con motivo obligatorio** (decisión de Mateo, 15/12/2026): el aviso sale de la campana de todos mientras su condición siga y la revisión no lo reabre; si se cierra y vuelve a pasar, es un aviso nuevo, sin silenciar. Cada silencio y cada «Quitar silencio» queda en `AvisoSilencio` (tabla `aviso_silencio`, migración `Version20261222151443`: quién, cuándo y por qué), que la tarjeta muestra completo. La versión de la señal suma esos registros, así la campana de todos se entera.
- **Un `online` retenido no es una señal de vida** (21/12/2026): el daemon recibe del broker, cada vez que se reconecta, el último `spui/estado/reproductor/{id}` retenido. Un `online` viejo hacía figurar «conectada» a una Pi que ya no estaba, y la campana abría y cerraba su aviso. Ahora se ignora; un `offline` retenido (el LWT) sí vale.

---

## 7. Seguridad

| Qué | Cómo |
|---|---|
| Panel CMS (`/spui/*`) | Sesión del monolito (Google OAuth) + rol `ROLE_SPUI` o `ROLE_SUPERADMIN` |
| Acciones de un solo botón del CMS (activar, eliminar, toggle…) | Token CSRF propio (`CsrfProtegidoTrait`, intent `spui_action`) además de la sesión. Los formularios de Symfony traen el suyo |
| Endpoints de la Pi (`/sync`, `/heartbeat`, `/telemetria`) | Header `X-Api-Key`, comparada contra un hash SHA-256 |
| Archivos de medios (`/api/spui/media/*`) | También `X-Api-Key`, con protección contra path traversal. Se entregan de a partes, sin cargarlos en memoria, y la Pi verifica el SHA-256 de lo que bajó |
| Redirect y PNG de QR | Público por diseño: los abre el celular de un visitante |
| Broker MQTT | Sin acceso anónimo (`allow_anonymous false`), usuarios y ACL con el plugin Dynamic Security, TLS en 8883. **Permisos por equipo** (29/10/2026): cada reproductor tiene su propio rol, `spui-repro-{id}-rol`, y sólo puede publicar su telemetría (normal y en vivo) y su estado, y suscribirse a la alerta global y a sus propias alertas y comandos. No puede publicar a nombre de otro, leer los comandos de otro ni emitir alertas. El CMS arma el rol al crear el reproductor o regenerar su clave, y lo asegura en cada sync (`MqttSecurityService::asegurarPermisos()`, cacheado 1 h), así que los equipos que ya existían pasaron solos. Lo verifica `tools/verificacion/mqtt_permisos.php` contra el broker real. Detalle en `config/mosquitto/README.md` |
| CORS | Lista blanca configurable (`SPUI_CORS_ORIGINS`) |
| Límite de peticiones | 4 sync/min y 3 heartbeat/min por reproductor; 120/min por IP en el resto de la API |

No hay API de administración: el CRUD JSON que existía bajo `/api/spui/*` duplicaba al CMS sin ningún consumidor y se dio de baja. Bajo `/api/spui` quedan sólo los cuatro controllers de arriba (sync y heartbeat, media, telemetría, QR).

**La API key se muestra una sola vez**, al registrar el reproductor. En la base solo queda el hash SHA-256; no hay forma de recuperarla. Si se pierde, se regenera (lo que invalida la anterior).

---

## 8. Estado de los casos de uso

Contra los 12 casos de uso del diseño (`archivo/02_casos_de_uso.md`, copia local):

| CU | Estado |
|---|---|
| CU-01 Gestionar contenido | ✅ Completo. Se agregó un 6º tipo (`cronograma`) que no estaba en el diseño original |
| CU-02 Crear playlist | ✅ Completo, con drag & drop. Los ítems se arman en una ventana aparte y se persisten con el Guardar de la playlist (alta y edición igual). Un contenido puede repetirse. La duración la define el contenido, no el ítem |
| CU-03 Programar reproducción | ✅ Completo, y con un alcance más que lo planeado (por edificio) |
| CU-04 Alerta de emergencia | ✅ Completo vía MQTT (push a la Pi) + polling (dashboard del CMS, `auto-refresh.js`) — **no** usa Mercure (se quitó la publicación el 15/10/2026), ver §6 |
| CU-05 Registrar reproductor | ✅ Completo |
| CU-06 Sincronizar contenido | ✅ Completo |
| CU-07 Reproducir contenido | ✅ Completo. Incluye modo simulación para probar sin VLC |
| CU-08 Telemetría | ✅ Completo. Umbral configurable (80 °C por defecto) y aviso visible en el dashboard |
| CU-09 Modo offline | ✅ Completo |
| CU-10 Códigos QR | ✅ Completo. El QR codifica el redirect del CMS, por eso se cuentan los escaneos. Se administra desde Contenidos (tipo `qr`), sin sección propia — ver `docs/archivo/auditorias.md` §3.3 |
| CU-11 Programación energética | ✅ Completo (CMS + API + módulo en el cliente Pi) |
| CU-12 Monitorear reproductores | ✅ Completo, con histórico y gráficos |

**Probado con hardware real** (Raspberry Pi 4, agosto 2026): los hallazgos que salieron de esas pruebas —render de alertas, audio por HDMI, hotplug— están en `docs/archivo/auditorias.md` §3.2, y la instalación en `09_instalacion_raspberry.md`.

---

## 9. Decisiones técnicas y por qué

**El QR se guarda como archivo PNG, no se genera al vuelo.**
Así viaja por la misma tubería que una imagen (descarga, verificación por hash, caché offline) y se sigue viendo con la red caída. El PNG codifica la URL de redirect del CMS, no el destino final: por eso se pueden contar los escaneos y cambiar el destino sin reimprimir nada.

**Los gráficos de telemetría son de ECharts, copiado dentro del repo** (`assets/spui/vendor/echarts/`, v5.5.1, licencia Apache 2.0), no por CDN: la red del campus puede no tener salida a internet, y una dependencia externa dejaría la pantalla vacía justo cuando se la quiere mostrar. Dibuja en canvas: el arrastre (dataZoom "inside") y el zoom con la rueda son fluidos aunque haya 60 días de datos. Hasta el 29/10/2026 fueron SVG a mano y después ApexCharts, que redibujaba el SVG entero en cada movimiento y se trababa. Todo cambio de ventana (rueda, botones, rangos, el deslizamiento en vivo) pasa por `Vista.irA()` en `telemetria.js`, que lo anima.

**Telemetría en vivo, a pedido.** Mientras alguien tiene abierta la telemetría de un reproductor, la página le pide al CMS (`POST /spui/reproductores/{id}/telemetria/vivo`) que publique el comando `{"accion":"telemetria_vivo","segundos":120}` en `spui/comandos/reproductor/{id}`, y lo renueva cada 60 s. La Pi publica temperatura y RAM cada 1 s en `spui/telemetria/vivo/{id}` (`pi-client/spui/telemetria.py`), además de la telemetría normal de cada minuto. Ese topic tiene un nivel más que `spui/telemetria/+`, así que el daemon no lo guarda: llega directo al navegador, que lo lee con el usuario de sólo lectura `spui-cms-web`. Con la pestaña oculta o cerrada no se renueva y la Pi vuelve sola a cada minuto a los 2 min como mucho (tope de la Pi: 5 min aunque se pida más).

**El detalle por hora se conserva 60 días** (`MantenimientoService::RETENCION_HORA_DIAS`; antes no se borraba nunca). La página trae los 60 días de una vez (`ReproductorCmsController::datosTelemetria()`: el rollup para las horas cerradas, el crudo para las que todavía no agregó) y los rangos son ventanas sobre esa serie; cada gráfico tiene su propia vista (independiente de los otros, pedido de Mateo del 29/10/2026), con tope en "ahora"; los botones de período mueven los tres. Se exporta en Excel, CSV o PDF desde un modal (`/telemetria/exportar?formato=`): el .xlsx lo escribe `XlsxSimpleService` (el monorepo no tiene PhpSpreadsheet) y el PDF, Dompdf con `telemetria_pdf.html.twig`.

**Uso de CPU** (desde el 03/11/2026).
- **Qué manda la Pi:** `uso_cpu_porcentaje`, el promedio desde la lectura anterior (un minuto; en vivo, un segundo). Lo calcula `MedidorCpu` en `telemetria.py`, con un punto de partida propio para cada publicación: la en vivo no le acorta el intervalo a la de cada minuto.
- **Dónde se guarda:** en `telemetria.uso_cpu_porcentaje` y en el resumen por hora (`cpu_prom`, `cpu_max`). Es opcional: una Pi sin actualizar no lo manda y las lecturas anteriores quedan sin el dato (huecos en el gráfico).
- **El resumen por hora guarda también `lat_prom`,** la latencia promedio, para el Dashboard de 30 días (el crudo se purga a los 7).
- **El aviso del Dashboard:** salta si el promedio de los últimos 10 minutos supera `SPUI_CPU_ALERTA_PORCENTAJE` (90 % por defecto), con al menos 5 lecturas. Un pico de un minuto no avisa.

**Gráfico de la red en el Dashboard** (03/11/2026).
- **Qué hace:** junta a todos los reproductores en un gráfico y deja elegir variable, período y equipos.
- **Los datos:** arranca con la temperatura de 24 h incluida en la página. Lo demás lo pide a `GET /spui/dashboard/serie?variable=&periodo=` (`DashboardController::serie()`).
- **De dónde sale cada período:** 24 h y 7 días, de la telemetría cruda agrupada por hora; 30 días, del resumen por hora más el crudo de las horas que todavía no agregó.
- **El disco** se da como % en uso contra la capacidad de cada equipo.
- **El navegador** filtra los equipos marcados y recuerda la elección en `localStorage`.

**Tamaño del disco.** La Pi manda `espacio_disco_total_mb` con su telemetría (normal y en vivo); el CMS lo guarda en `reproductor.disco_total_mb`, no en cada lectura, porque casi no cambia. Lo usa el indicador de disco en uso.

**Temperatura y RAM van en gráficos separados.**
Son escalas distintas (°C y %). Un eje doble haría que dos series se vean comparables sin serlo.

**El cronograma se ordena por hora en el CMS y en la Pi.**
Antes el CMS lo mostraba por hora y la Pi por orden de carga: lo que veía el admin no era lo que salía en pantalla.

**Dos convenciones de día conviven, a propósito.**
`Programacion` y `CronogramaItem` usan una máscara de bits (bit0 = lunes) porque una regla aplica a varios días a la vez. `ProgramacionEnergetica` usa ISO (1 = lunes … 7 = domingo) porque es una fila por día. Coincide con `date('N')` de PHP y con `isoweekday()` de Python, así que el reproductor no convierte nada.

---

## 10. Deuda técnica conocida

Cosas identificadas y decididas conscientemente, no olvidos:

| Tema | Situación |
|---|---|
| **MQTT sólo por TLS** | Desde el 28/10/2026 la red entra al broker sólo por 8883 con TLS; el 1883 sin cifrar escucha únicamente en `127.0.0.1` (simulador, diagnóstico local). El cliente Pi usa TLS por defecto y necesita el `ca.crt` del broker (`09` §11.1) |
| **HTTP en vez de HTTPS** | Esperable en local. Producción necesita TLS |
| **Bundle `Shared` del monolito** | Las otras apps cargan 1642 imports (jQuery duplicado, DataTables duplicado, CSS legacy). SPUI ya no depende de eso, pero el problema sigue a nivel monolito. No se toca porque afecta a las demás apps |
| **Imagen de fallback** | `pi-client/assets/logo_fallback.png` está en `.gitignore` (no se versiona el binario). Si no existe, el player muestra un texto institucional en su lugar — nunca deja la pantalla en negro |

Resueltos desde la primera versión de esta tabla: el **CSRF en acciones directas** (token propio, ver §7), el **MQTT sin autenticación** (§7) y la **retención de telemetría**, que ya no depende de programar nada — la purga corre dentro del servicio `spui:mqtt:subscribe` (§11).

---

## 10.1. Correcciones de la auditoría de consistencia

Auditoría cruzada de código vs. documentación. Todo lo listado está **corregido**, no pendiente.

> Los puntos 4 y 5 hablan de la API REST de pantallas (`PantallaController`), que después se dio de baja junto con el resto del CRUD JSON sin consumidores (ver §7). Quedan como registro.

| # | Problema detectado | Corrección aplicada |
|---|---|---|
| 1 | `spui.service` ejecutaba `/usr/bin/python3`, pero `install.sh` instala las dependencias en `/opt/spui/venv`. El cliente moría con `ModuleNotFoundError` y systemd lo reiniciaba en loop | `ExecStart` usa `/opt/spui/venv/bin/python3`. `install.sh` agrega una verificación de imports al final para que un problema de dependencias se vea al instalar y no como un restart-loop |
| 2 | El player no tenía rama para el tipo `cronograma`: caía en "Tipo desconocido" y no mostraba nada, pese a que el CMS lo ofrece y `SyncController` le envía `cronograma_items` | `Player._reproducir_cronograma()` renderiza las actividades del día como texto tabulado. Si no hay actividades, lo informa en pantalla |
| 3 | `mostrar_fallback()` dependía de un PNG que no está versionado → pantalla en negro | Si el PNG no existe, se renderiza un texto institucional |
| 4 | `PantallaController::create()` exigía `mac_address` y validaba unicidad, contradiciendo el esquema (nullable, sin índice único desde `Version20260702133532`) y el formulario del CMS, donde es opcional | La MAC pasó a ser opcional en la API; sólo se valida el formato si viene con valor. Se eliminó la validación de unicidad |
| 5 | La API de pantallas no permitía asignar `reproductor_id` ni `playlist_fallback_id`, aunque el CMS sí y `serialize()` devolvía `reproductor_id` | Ambos campos son asignables en `create()` y `update()`, y `playlist_fallback_id` se incluye en la respuesta |
| 6 | La tabla `media_cache` de SQLite y sus métodos (`registrar_media`, `ruta_local`) no se llamaban desde ningún lado: los archivos se resuelven contra el filesystem | Se eliminó el código muerto. El módulo documenta que su alcance es sólo la respuesta del sync |
| 7 | El heartbeat esperaba el intervalo completo antes del primer envío: el reproductor figuraba desconectado el primer minuto tras arrancar | Primer heartbeat inmediato al iniciar el hilo |
| 8 | `requirements.txt` pedía `python-vlc>=3.0.20120801`, que no es una versión real: parece una fecha (2012-08-01) usada como build. Como pip compara numéricamente, `20120801 > 21203` (la última publicada), así que **ninguna versión satisfacía la restricción** y `install.sh` fallaba en el paso 2 | Fijado a `python-vlc>=3.0.18121,<4`. El esquema real es `3.0.<libvlc><build>`, y la serie 3.x es la que corresponde a VLC 3.x de Bookworm |
| 9 | `paho-mqtt>=1.6.1` instala hoy la 2.x, que cambió la API: `mqtt.Client(client_id=...)` sin `CallbackAPIVersion` lanza `ValueError`. Como ambos hilos MQTT capturan la excepción y sólo loguean un warning, **la telemetría y las alertas dejaban de funcionar en silencio** | `nuevo_cliente_mqtt()` en `mqtt_listener.py` detecta la versión de paho y pide `CallbackAPIVersion.VERSION1` cuando corresponde, conservando las firmas de callback. Lo usan el listener y el publisher de telemetría |

---

## 11. Puesta en marcha del lado del servidor

```bash
# Migraciones de la base
php bin/console doctrine:migrations:migrate --id=spui

# Daemon de larga duración: persiste la telemetría y el estado que llegan por MQTT,
# y además corre solo el mantenimiento (cada minuto) y el rollup de telemetría (cada hora)
php bin/console spui:mqtt:subscribe --id=spui
```

En uso real no se lanza a mano: se instala como servicio con `config/servicios/instalar-servicio-telemetria.ps1` (Windows, NSSM) o `config/servicios/instalar-servicio.sh` (Linux, systemd). Ese **único servicio** deja las tres cosas andando; no hace falta —ni conviene— programar aparte `spui:mantenimiento` ni `spui:telemetria:rollup`, que quedan como comandos sueltos para correrlos a mano. Los intervalos se ajustan con `SPUI_INTERVALO_MANTENIMIENTO_SEG` y `SPUI_INTERVALO_ROLLUP_SEG`.

**Si el broker corta la conexión** (por ejemplo, la PC del servidor entra en suspensión), el daemon no termina: espera y se reconecta solo (5, 10, 20… hasta 60 s entre intentos), cierra la conexión a MySQL para que se reabra, y al volver corre de inmediato las tareas que le tocaban. Cada corte y reconexión queda en `var/log/spui/`. Antes de octubre 2026 terminaba con error casi todos los días y dejaba sin telemetría ni avisos de "reproductor caído" hasta reiniciarlo.

⚠️ **El flag `--id=spui` es obligatorio.** Este monolito aloja varias apps y decide cuál cargar según la URL; por consola no hay URL, así que hay que decírselo. Sin el flag, el comando falla con un error confuso sobre `apps/guess`.

**Variables de entorno relevantes.** En esta instalación el runtime lee `.env.local.php` (el dump de `composer dump-env`), no `.env.local`; los defaults versionados están en `.env` de la raíz del monorepo.

| Variable | Para qué | Default |
|---|---|---|
| `DATABASE_URL` | La conexión `spui` se deriva de esta, con `/spui` como base (`config/packages/doctrine.yaml` de la raíz). `SPUI_DATABASE_URL` figura en `.env` pero el contenedor no la lee | — |
| `MQTT_HOST` / `MQTT_PORT` | Broker Mosquitto | ver `.env` |
| `MQTT_USER` / `MQTT_PASS` | Credenciales del CMS en el broker | — |
| `MQTT_ADMIN_USER` / `MQTT_ADMIN_PASS` | Usuario admin de Dynamic Security, con el que el CMS da de alta y revoca a los reproductores | — |
| `SPUI_MQTT_SALT` | Salt de la contraseña MQTT de cada reproductor. **Tiene que ser idéntico en cada Pi** | — |
| `SPUI_STORAGE_DRIVER` | `s3` (default) o `local` — ver `README.md` §3, punto 11 | `s3` |
| `SPUI_UMBRAL_CONEXION_SEG` | Segundos sin heartbeat para considerar desconectado a un reproductor | `150` |
| `SPUI_CORS_ORIGINS` | Orígenes permitidos en la API | `*` (solo aceptable en desarrollo) |
| `SPUI_TEMP_ALERTA_CELSIUS` | Umbral de temperatura | `80.0` |
