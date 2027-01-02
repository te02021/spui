# Documentación SPUI — Índice y fuente de verdad

**Este archivo es el punto de entrada.** Antes de escribir o modificar cualquier documento de `docs/`, leer esto para saber qué documento manda sobre cada tema y cuál es la nomenclatura correcta.

---

## 1. Qué documento manda sobre qué

La documentación del repo sostiene al **Informe del Proyecto Final** (se redacta en una sesión aparte; al 15/12/2026 va por la v10 y empieza la v11; en `docs/` quedan la v8 y la v9, locales y fuera de git), que es la referencia del proyecto.

| Documento | Alcance | En el Informe |
|---|---|---|
| `06_funcionamiento_del_sistema.md` | **Cómo funciona el sistema por dentro.** Autoridad, verificado contra el código | §9.3 a §9.10 |
| `07_manual_uso_cms.md` | **Uso del panel, pantalla por pantalla.** Autoridad, verificado contra el código | Manual de uso (Tabla 3) |
| `08_pendientes_vm.md` | **Servidor:** qué pide SPUI a la VM de la intranet y entorno de desarrollo | §9.3, §9.9 |
| `09_instalacion_raspberry.md` | Instalación de la Pi desde cero | Anexo A |
| `10_pruebas.md` y `pruebas/` | **Protocolo y registro de CP01 a CP13, y el piloto** (§5), con los informes del simulador y la evaluación heurística | §9.11, Anexo B |
| `11_mantenimiento.md` | **Después de instalar:** actualizar SPUI en producción, certificado del broker, parches y cambio de las Pi, respaldo, diagnóstico, y la **bitácora** de intervenciones | §9.9 (actualizaciones manuales) |
| `archivo/auditorias.md` | Historial de decisiones y causas de bugs (§3.1 a §3.6) | — |

`archivo/` guarda además, sólo en esta PC y sin versionar, lo que el Informe ya cubre: `00` investigación (§6 y §7), `01` modelo de datos (§9.6), `02` casos de uso (Tabla 4), `03` diagramas (figuras), `04` Gantt (§9.13), `05` arquitectura (§9.3), los tips de conectividad, el contexto inicial y `ESTADO_DESARROLLO.md`. No se mantienen al día.

---

## 2. Nomenclatura canónica (verificada contra el código)

Esta es la terminología real del sistema. **No usar sinónimos** en documentación nueva.

| Término correcto | Término obsoleto / incorrecto | Dónde está definido |
|---|---|---|
| **Reproductor** | ~~Nodo~~ | `src/Entity/Reproductor.php`, tabla `reproductor` |
| Pantalla | — | `src/Entity/Pantalla.php` |
| Ubicación | — | `src/Entity/Ubicacion.php` |
| Edificio | — | `src/Entity/Edificio.php` |
| **Alerta** / **Alertas** (CMS y pantalla del reproductor) | ~~Alerta de emergencia~~ (en UI) | Entidad y tabla siguen siendo `AlertaEmergencia`/`alerta_emergencia` — **no** se renombraron; solo cambió el texto que ve el usuario, porque "de emergencia" no encajaba con avisos cotidianos (cambio de aula) |
| **Avisos** (la campana del encabezado y la página `/spui/avisos`; ícono: la campana, `bell.svg`) | — | `src/Entity/Aviso.php`, tabla `aviso` |
| **Ajustes de notificaciones** (qué avisos ve cada usuario; ícono: `sliders-horizontal.svg`, nunca la campana) | ~~Notificaciones~~, ~~Preferencias~~, ~~Qué me aparece~~ (en UI, hasta el 22/12/2026) | Entidad, tabla y ruta siguen siendo `PreferenciaNotificacion`/`preferencia_notificacion` y `/spui/notificaciones` — **no** se renombraron; sólo cambió el texto que ve el usuario, para que no se confunda con la página Avisos (pedido de Mateo, 22/12/2026) |

> En **rutas, nombres de entidad, etiquetas de UI y pasos operativos** siempre va **Reproductor**.

### Rutas reales

| Qué | Ruta | Origen |
|---|---|---|
| Panel CMS — listado de reproductores | `/spui/reproductores` | `ReproductorCmsController` |
| Panel CMS — telemetría de uno | `/spui/reproductores/{id}/telemetria` | `ReproductorCmsController` |
| Panel CMS — Historial de uno | `/spui/reproductores/{id}/historial` (CSV: `…/historial/exportar`) | `ReproductorCmsController` |
| Panel CMS — Avisos (historia de la campana) | `/spui/avisos` (silenciar: `…/{id}/silenciar`) | `AvisosCmsController` |
| Panel CMS — Ajustes de notificaciones (de cada usuario) | `/spui/notificaciones` | `NotificacionesCmsController` |
| API — sync (lo llama la Pi) | `POST /api/spui/reproductores/sync` | `SyncController` |
| API — heartbeat (lo llama la Pi) | `POST /api/spui/reproductores/heartbeat` | `SyncController` |
| API — eventos del Historial (lo llama la Pi, con el heartbeat) | `POST /api/spui/reproductores/eventos` | `SyncController` |
| API — media (requiere `X-Api-Key`) | `GET /api/spui/media/{archivo}` | `MediaController` |
| API — redirect de un QR (lo abre el celular) | `GET /api/spui/qr/{id}/r` | `CodigoQrController` |
| API — imagen PNG de un QR | `GET /api/spui/qr/{id}/imagen` | `CodigoQrController` |

### Autenticación de la Pi

- Header: **`X-Api-Key`**
- Valor: la API key en claro, 64 caracteres hex (`bin2hex(random_bytes(32))`)
- El CMS guarda solo `hash('sha256', key)` — ver `ReproductorAuthService`

### Topics MQTT reales

| Topic | Dirección | Origen en código |
|---|---|---|
| `spui/alertas/emergencia` | CMS → Pi (con `retain`) | `AlertaPublisherService::MQTT_TOPIC_ALERTA` y `mqtt_listener.py` |
| `spui/alertas/reproductor/{reproductor_id}` | CMS → Pi (con `retain`) | Alertas dirigidas a pantallas puntuales |
| `spui/comandos/reproductor/{reproductor_id}` | CMS → Pi (sin `retain`) | `ComandoPublisherService`: `{"accion":"sync_ahora"}` (QoS 0, `06` §6.1), `{"accion":"telemetria_vivo"}` y, desde el 18/12/2026, `{"accion":"reiniciar","tipo":"programa"\|"equipo","comando_id":N}` (QoS 1, `06` §6.3) |
| `spui/telemetria/{reproductor_id}` | Pi → CMS | `telemetria.py` y `MqttSubscribeCommand::TOPIC_TELEMETRIA` |
| `spui/estado/reproductor/{reproductor_id}` | Pi → CMS | `mqtt_listener.py`: `online` al conectar, `offline` como LWT. Lo consume `MqttSubscribeCommand::procesarEstado()` (ver §3.2) |
| `spui/qr/escaneo/{codigo_qr_id}` | CMS → navegador (WebSocket, 9001) | `QrEscaneoPublisherService` → `qr-escaneos-vivo.js`. Ver §3.3 |
| `spui/cms/conexion/{reproductor_id}` | CMS → navegador (WebSocket, 9001, sin `retain`) | `ConexionPublisherService` → `conexion-vivo.js`: un reproductor cambió de estado de conexión, el navegador vuelve a pedir la tabla (Pantallas, Contenidos, Playlists, Programación y, desde el 30/10/2026, el Dashboard). Ver §3.4 y `06` §6.2 |
| `spui/cms/historial/{reproductor_id}` | CMS → navegador (WebSocket, 9001, sin `retain`, sin datos) | `HistorialPublisherService` → `conexion-vivo.js`: llegaron eventos nuevos al Historial de ese reproductor; sólo lo escucha su página de Historial (desde el 16/12/2026). Ver `06` §5 |

> **No hay topics de power/brightness:** el encendido, el apagado y el brillo los resuelve el cliente Pi con el horario energético que baja por `/sync`, así que siguen funcionando aunque el broker esté caído. Los comandos del CMS a una Pi son `sync_ahora` (no lleva datos: sólo adelanta el próximo sync), `telemetria_vivo` y `reiniciar` (desde el 18/12/2026).

---

## 3. Hechos operativos que se olvidan seguido

Verificados contra código. Si algo "deja de andar", empezar por acá.

1. **La telemetría viaja solo por MQTT.** El Pi la publica al broker; el CMS la persiste con el daemon `php bin/console spui:mqtt:subscribe --id=spui`. **Sin ese proceso corriendo, el dashboard no muestra métricas** aunque la Pi esté publicando bien — y tampoco corren el mantenimiento (reproductores caídos, alertas vencidas, purga) ni el rollup horario, que viven dentro del mismo proceso. Se instala como servicio con `config/servicios/` (ver `06` §11). (Existe además un endpoint REST `/api/spui/reproductores/telemetria`, pero el cliente Python actual **no lo usa**.)

2. **El flag `--id=spui` es obligatorio** en todos los comandos de consola. El monolito aloja varias apps y por consola no hay URL que le indique cuál cargar.

3. **`SPUI_API_URL` termina en `/api/spui`**, sin `/reproductores`. El cliente arma el resto (`sync.py` concatena `/reproductores/sync`).

4. **El formulario de Reproductor pide hostname, versión de firmware y cada cuántos minutos sincroniza** (entero, 1 o más, 5 por defecto; la Pi lo recibe en el sync como `proxima_sync_seg` y `SPUI_SYNC_INTERVAL` de `spui.env` queda sólo como valor de arranque). La pantalla NO se asigna desde ahí — se asigna desde el formulario de **Pantalla**, campo "Reproductor (Raspberry Pi)". La relación es `Pantalla → Reproductor` (ManyToOne): un reproductor puede tener varias pantallas.

5. **La API key se muestra una sola vez**, tanto al registrar el reproductor como al regenerarla, con botón de copiar. No es recuperable: en la base sólo queda su hash. Al regenerarla, la anterior deja de servir en el acto y hay que actualizar `SPUI_API_KEY` en `/etc/spui/spui.env` y reiniciar el servicio. La contraseña MQTT de la Pi se deriva de esa clave, así que se renueva sola con ella.

6. **Rate limiting activo:** 4 sync/min y 3 heartbeat/min por reproductor (`config/packages/rate_limiter.yaml`). Al hacer pruebas manuales con `curl` es fácil comerse un 429.

7. **La config de Mosquitto se pierde al reinstalar.** La que vale es la versionada en `config/mosquitto/mosquitto.conf` (listeners 1883 sólo local, 8883 con TLS para la red y 9001 WebSocket, `allow_anonymous false`, plugin Dynamic Security); la copia del directorio de instalación es descartable. Ya pasó dos veces — procedimiento en `config/mosquitto/README.md`, sección *Recuperación ante reinstalación de Mosquitto*.

8. **El player necesita entorno gráfico.** `python-vlc` no puede renderizar sobre Raspberry Pi OS Lite pelado; si no hay X11 activo, entra en modo simulación y loguea lo que reproduciría.

9. **El servicio corre con el Python del venv**, no el del sistema: `ExecStart=/opt/spui/venv/bin/python3`. En Bookworm el pip del sistema está bloqueado (PEP 668), por eso `install.sh` crea `/opt/spui/venv`. Si se edita el service a mano y se apunta a `/usr/bin/python3`, el cliente muere con `ModuleNotFoundError` y systemd lo reinicia en loop.

10. **La zona horaria la fija la aplicación**, no el php.ini: `TimezoneSubscriber` pone `America/Argentina/Buenos_Aires` en cada request y en cada comando. PHP arranca en UTC en este entorno; sin eso, toda comparación de fechas se corre 3 horas (las alertas figuraban vencidas apenas se creaban).

11. **El almacenamiento de media es conmutable, y S3 es el default** (agosto 2026, antes era `local`): `SPUI_STORAGE_DRIVER=s3` usa el bucket de la intranet, el mismo servicio que viáticos — `local` sigue soportado en `MediaStorageService` sólo como resguardo, no como el modo esperado ni siquiera en desarrollo. Dentro del bucket, `spui/media/` tiene una subcarpeta por tipo: `imagenes/`, `videos/`, `qr/`, `alertas/` (`MediaStorageService::CATEGORIAS` es la única lista que las conoce). `Contenido::rutaArchivo` y `AlertaEmergencia::sonidoArchivo` guardan la ruta completa con categoría (`uploads/spui/imagenes/foo.jpg`), y el Pi la pide en `/api/spui/media/{filename}` con la categoría incluida (`imagenes/foo.jpg`) — el Pi nunca arma esa URL él mismo, siempre la recibe completa del CMS, así que agregar categorías no le rompe nada. **Ojo**: la abstracción sólo la respetan los controllers que la usan explícitamente — antes de agosto 2026, `ContenidoCmsController` y `AlertaCmsController` escribían directo a disco local con `move()`/`hash_file()` ignorando el driver por completo (ver §3.2), así que si aparece un controller nuevo que suba archivos, hay que verificar que pase por `MediaStorageService::guardar()`/`guardarContenido()` con una categoría válida, no asumirlo.

12. **La MAC de `pantalla` es opcional e informativa.** No la consume ninguna función: la identidad del equipo la da el Reproductor por su API key. Es nullable y sin índice único desde `Version20260702133532`.

13. **El sonido de las alertas sale por HDMI (parlantes del TV), nunca por el jack de la Pi.** Necesita `SPUI_AOUT_DEVICE=hdmi:CARD=<id>,DEV=0` en `spui.env` — sin esa variable VLC usa el dispositivo ALSA "default", que no empaqueta el audio en IEC958 como HDMI lo requiere y queda mudo sin ningún error en el log. Procedimiento completo (cómo identificar `<id>` y verificarlo) en `09_instalacion_raspberry.md` §8.6.

14. **El journal de la Pi no es persistente por defecto** (`Storage=auto` sin `/var/log/journal`): un corte de luz o un `reboot` duro borra todo el historial de `journalctl`, incluida la evidencia de lo que acaba de fallar. Activarlo (`sudo mkdir -p /var/log/journal && sudo systemctl restart systemd-journald`) es un paso de instalación (`09_instalacion_raspberry.md` §6.1), no algo para hacer recién cuando ya hace falta. Relacionado: un micro-HDMI flojo puede generar hotplugs intermitentes que el driver de video no siempre recupera solo (monitor sin señal/standby, no solo pantalla negra) — ver §14.2 del mismo documento.

15. **El `php.ini` que de verdad usa Apache en este WAMP no es el que apunta `PHPIniDir`.** Apache corre con `mod_fcgid`, y `httpd-vhosts.conf` le fija `FcgidInitialEnv PHPRC` apuntando directo a `C:\wamp64\bin\php\<versión>\php.ini` — un archivo distinto del symlink `apache2.4.59\bin\php.ini` (→ `phpForApache.ini`) que referencia `PHPIniDir` en `httpd.conf`. `PHPRC` le gana a `PHPIniDir`, así que editar el symlink o `phpForApache.ini` no cambia nada en la práctica, ni siquiera reiniciando WAMP. Para confirmar cuál es el real (antes de tocar cualquier límite de subida), servir un script con `php_ini_loaded_file()` y pedirlo por HTTP — nunca asumir por el nombre del archivo. Los límites que le importan a SPUI (`upload_max_filesize`, `post_max_size`, `memory_limit`) viven en ese `php.ini` real, fuera del repo.

16. **`SPUI_MQTT_SALT` tiene que ser idéntico en el CMS y en cada Pi.** La contraseña MQTT de un reproductor es `sha256(api_key + salt)`; con un salt distinto el broker lo rechaza (`Not authorized`). El síntoma engaña: el sync y el heartbeat van por HTTP y siguen andando, así que la pantalla funciona, pero **las alertas no llegan al instante**, los cambios no llegan en segundos (`sync_ahora`) y la telemetría no se registra. Va en `/etc/spui/spui.env` — ver `09_instalacion_raspberry.md` §11.2.

17. **Con un reproductor desconectado, el CMS no deja cambiar lo que muestra** (botones atenuados + 409 del servidor, ver `06` §6.2). La única acción permitida sobre un equipo caído es darlo de baja. Si un botón "no hace nada", mirar su tooltip antes de buscar un bug. Los botones se destraban solos cuando el equipo vuelve; en Pantallas, Contenidos, Playlists y Programación eso depende del aviso MQTT `spui/cms/conexion/...`: si no se destraban, revisar que el broker y el listener WebSocket 9001 estén arriba — y que el daemon `spui:mqtt:subscribe` esté corriendo, que es quien avisa cuando un equipo se cae.

18. **Si la Pi hace ping al CMS pero no conecta al puerto 80, mirar si hay un antivirus con firewall propio en el host.** Productos como ESET reemplazan al firewall de Windows: las reglas "SPUI – …" de Windows existen y están activas, pero no se aplican, y el antivirus bloquea toda conexión entrante si clasificó la red como no confiable. El síntoma, el 19/10/2026: `Connection to intranet timed out` en el heartbeat y `000` en `curl`, con el ping respondiendo. Para ver quién maneja el firewall: `Get-CimInstance -Namespace root/SecurityCenter2 -ClassName FirewallProduct`. Se resolvió desinstalando ESET (21/10/2026). En el servidor del piloto hay que revisar lo mismo.

19. **El código en disco de la Pi puede ser más nuevo que el que corre.** Si el servicio no se reinicia después de copiar, los tests pasan (leen el disco) y el reproductor sigue con el comportamiento anterior. Pasó el 19/10/2026: el reintento sin red seguía en 30 s fijos con el código del ±10 s ya instalado, y el servicio tenía el PID del arranque. No se pudo determinar por qué no se reinició: la sospecha es un `ssh` del último paso que falló, que el script no revisaba. Desde el 21/10, `deploy.ps1` compara el PID antes y después del reinicio y falla si no cambió. Además, el cliente muestra al arrancar la versión desplegada (`SPUI Client iniciado (versión <commit> <fecha>)`, desde `/opt/spui/VERSION`). Para comprobarlo a mano: `journalctl -u spui -o cat | grep "SPUI Client iniciado" | tail -1`.

20. **La Pi 4 reproduce fluido video H.264 hasta 1920×1080 y 30 cuadros por segundo; el CMS no acepta otros.** Un 2560×1440 se trababa y llegaba a congelar la pantalla (24/10/2026). Ojo con el nombre del archivo: el de prueba se llamaba "uhd-3840-2160" y era de 2560×1440. `VideoInspectorService` lee el archivo real al subirlo y además toma su duración, que es la que usa la playlist; WebM y OGG ya no se aceptan. Si un video "no sube", el motivo está debajo del campo. Ver `06` §5, "Cómo muestra cada contenido".

21. **Las imágenes se adaptan solas al subirlas (derechas, 1920×1080 como máximo) porque una foto grande girada por EXIF cerraba VLC** con `free(): double free detected`, y el servicio entraba en un bucle de reinicios que además agotaba el límite de syncs (24/10/2026). Si igual aparece un contenido que cierra el reproductor, el cliente lo saltea después de dos caídas seguidas y lo informa en el diagnóstico (`spui/guardia.py`). En el journal: `El reproductor se cerró mostrando «…»`.

22. **En la Pi, sólo el hilo de reproducción usa VLC** (`spui/reproduccion.py`). El hilo principal sincroniza y MQTT avisa, pero ninguno de los dos toca VLC: le dicen al hilo de reproducción qué mostrar. Un código nuevo que llame a métodos del player que usan VLC desde otro hilo reabre la carrera que puede cerrar el proceso. Ver `06` §5, "Dos hilos".

23. **No hay tipo de contenido YouTube** (desde el 28/10/2026): VLC no abre el link y YouTube frena las descargas desde la Pi ("confirmá que no sos un bot"). Un video de YouTube se baja desde la PC y se sube como video. Ver `06` §5. Si una Pi tiene instalados Deno, ffmpeg o `yt-dlp` de la prueba de ese día, no molestan: el cliente ya no los usa.

24. **La Pi no conoce los horarios de Programación; el CMS le avisa cuándo cambian** (desde el 15/12/2026). Qué regla vale lo decide el CMS en cada sync (`HorarioProgramacionService`), y el sync manda `proximo_cambio_seg`: cuánto falta para que empiece o termine la próxima regla de esa pantalla, o para la medianoche. La Pi vuelve a sincronizar en ese momento aunque falte para su intervalo. Un cliente anterior a esa fecha ignora el dato y cambia recién en su sync periódico (hasta 5 minutos tarde). El **horario energético**, en cambio, la Pi lo tiene de la semana entera y lo aplica sola: el ciclo despierta también a la hora del próximo encendido o apagado (`GestorEnergia::segundos_hasta_proximo_cambio()`, `main.py::_hasta_energia()`, desde el 16/12/2026; antes esperaba al próximo sync y llegaba hasta 5 min tarde). En el CMS, la etiqueta de cada regla dice **En horario** o **Fuera de horario**, no sólo si está activa.

25. **Lo vencido se saltea solo** (desde el 16/12/2026): un QR pasado su vencimiento o un cronograma fuera de su vigencia no viaja en el sync, aunque siga en la playlist y el contenido esté **Disponible** (en el panel, etiqueta **Vencido** o **Desde el dd/mm**). Si "un contenido no aparece en la pantalla", mirar eso antes de buscar un bug. La Pi también lo saltea sin red, por el `visible_hasta` de cada ítem, pero sólo con la hora confirmada (`spui/reloj.py`); un cliente anterior a esa fecha lo sigue mostrando mientras esté sin red. Un QR que vence adelanta el próximo sync (`proximo_cambio_seg`). Ver `06` §3.

26. **El Historial de cada Pi viaja con el heartbeat y se guarda en la Pi si no hay red** (desde el 16/12/2026). Si en el Historial de un reproductor «falta» algo que pasó durante un corte, todavía no llegó: la Pi lo manda en lotes con el heartbeat, hasta 600 por minuto. Si no llega nunca, mirar que `config/packages/security.yaml` **del monorepo** tenga `eventos` en la regla pública de la API (un `POST` sin clave a `/api/spui/reproductores/eventos` tiene que dar `401`, no `302`): ese archivo no viene con `git pull` de `apps/spui` (`11` §1). En la Pi: `sqlite3 <SPUI_CACHE_DIR>/spui.db "SELECT COUNT(*) FROM evento"` son los pendientes. Ver `06` §5.

27. **Reiniciar el equipo desde el CMS necesita `spui-reiniciar.path` en la Pi** (desde el 18/12/2026). El reproductor no tiene `sudo`: deja un pedido en `/run/spui` y esa unidad de root reinicia. La instala `install.sh`, así que una Pi actualizada con `deploy.ps1` la tiene. Si un reinicio del equipo da «No se pudo hacer», mirar `systemctl status spui-reiniciar.path` en la Pi (tiene que decir `active (waiting)`) y que `spui.service` tenga `RuntimeDirectory=spui`. «La Pi no confirmó el pedido» (al minuto) puede ser una Pi con el cliente anterior, sin conexión con el servidor, o el servidor sin recibir sus eventos (`11` §9). Reiniciar el programa no necesita nada de esto. **En el panel** (desde el 20/12/2026) el reinicio es un chip en la tarjeta que abre el detalle; si un chip de color «no se va», es un resultado con problemas que espera **Entendido**: es a propósito. Ver `06` §6.3.

28. **El volumen es de cada pantalla y relativo al del TV** (desde el 18/12/2026): Pantallas → Editar → Sonido, contenido y alertas de 0 a 100 %. El CMS sólo baja el sonido por debajo del nivel del TV; si «no suena», mirar primero el volumen y el mute del TV (`09` §8.6.1) y después el de la pantalla en el CMS («Sin sonido» en Ver). `SPUI_ALERTA_SONIDO_VOLUMEN` del `spui.env` ya no manda: sólo vale si el CMS no envía el volumen. En la Pi, `journalctl -u spui | grep 'Volumen de la pantalla'` dice qué volumen tomó. Ver `06` §5.

29. **Una Pi endurecida guarda las direcciones del servidor para el arranque** (desde el 19/12/2026): el cortafuegos sólo deja salir hacia ellas. Si el panel muestra **Desconectado** una Pi que responde por SSH, la Pi no llega al servidor: mirar `journalctl -u spui | grep 'Heartbeat falló'` y `sudo nft list set inet spui_fw servidor4` en la Pi (tiene que estar la dirección del servidor), y `tailscale status` si se usa Tailscale. Una Pi endurecida antes de esa fecha necesita volver a correr el paso `cortafuegos` una vez (`09` §18.5).

30. **La campana reemplazó al botón «Avisos» del Dashboard** (desde el 21/12/2026). Los avisos los abre y cierra `spui:mqtt:subscribe` cada `SPUI_INTERVALO_AVISOS_SEG` (60 s) —a mano, `spui:avisos:revisar --id=spui`—, y la campana se entera por `spui/cms/avisos`. Si la campana «no se mueve», mirar que `spui-telemetria` esté corriendo (si se detuvo, la propia campana lo avisa al recargar). Desconectado va junto con el panel (150 s, revisado en el momento en que cambia la conexión) pero sólo en horario de encendido; sin registrar, a la hora del alta; temperatura que se cierra bajo 75 °C; un problema informado no se cierra en los 3 minutos después de un arranque. Marcar como leído actualiza las otras pestañas del mismo usuario. No suena. Ver `06` §6.4.

31. **Cada usuario elige qué le aparece en la campana** (desde el 22/12/2026): menú de su nombre → **Ajustes de notificaciones** (`/spui/notificaciones`, tabla `preferencia_notificacion`): tipos de aviso y edificios. Si alguien dice que «la campana no le avisa» algo que otro sí ve, mirar primero sus ajustes de notificaciones: el pie de su campana dice cuántos avisos tiene ocultos. Los avisos sin edificio se ven siempre, y un edificio elegido que se borra deja de contar (si era el único, vale «todos»). La página ofrece sólo los tipos que hoy tienen avisos. Ver `06` §6.4.

32. **La historia de los avisos está en la página Avisos** (menú lateral, desde el 22/12/2026; `/spui/avisos`): abiertos, silenciados y cerrados, con cuánto duraron. Un aviso **silenciado** no aparece en la campana de nadie mientras su condición siga: si alguien pregunta por qué «la campana no avisa» algo que está pasando, mirar **Estado → Silenciados**, donde figura quién lo silenció y por qué. Silenciar y quitar el silencio quedan en `aviso_silencio`. Ver `06` §6.4.

33. **Llevar la rama a la VM de ensayo es un doble clic** (desde el 22/12/2026): `tools\despliegue\Llevar a la VM.cmd` hace los pasos de `11` §1.1 y termina con un Resumen; los pasos a mano quedan de respaldo. Lo que no viaja con la app (las líneas de SPUI del monorepo) lo compara con la PC y lo avisa, pero no lo corrige.

34. **La campana también avisa de pantallas sin nada para mostrar, playlists vacías en uso, reglas que no llegan a ninguna pantalla, reproductores que no actualizan su contenido y reinicios que terminaron mal o inesperados** (etapa 6b-1, desde el 22/12/2026). Lo que se guarda en el panel se revisa en el momento (`RevisionAvisosAlGuardar`, en `kernel.terminate`), no al minuto. «Pantalla sin contenido» usa `ContenidoPantallaService`, el mismo criterio que el sync: si alguien dice que el aviso miente, el TV muestra lo mismo. Ver `06` §6.4.

35. **Los vencimientos se avisan con la anticipación de cada usuario** (etapa 6b-2, desde el 23/12/2026): una regla, un QR o un cronograma **en uso** que vence se abre con la anticipación más larga de alguien (`Aviso::venceEn`) y cada uno lo ve dentro de la suya (Ajustes de notificaciones → Lo que vence, 7 días por defecto). Si alguien dice que «a otro le apareció y a mí no», mirar primero su anticipación. Al vencer llega otro aviso, «venció», que dura 7 días. Ver `06` §6.4.

36. **El correo de avisos tiene dos llaves** (etapas 8 y 9, desde el 23/12/2026: lo urgente, el reporte diario y el semanal): el interruptor del servidor (`SPUI_CORREO_ACTIVO`, apagado por defecto; `11` §1.2) y «Recibir correos» de cada usuario (No de entrada). Si a alguien no le llega: las dos llaves, sus tipos y días en Ajustes, `envio_correo` (estado y error) y el aviso «No se pudieron enviar los correos de avisos». En desarrollo todo va a `SPUI_CORREO_DESARROLLO`. Los enlaces usan `SPUI_URL_PUBLICA`. Ver `06` §6.4.

37. **En el panel nada se corta con «…»** (pedido de Mateo del 18/12/2026; aplicado en todo el panel el 23/12/2026): un texto que no entra va completo, en los renglones que haga falta (`overflow-wrap: anywhere`), o en un bloque propio. **No usar** `text-overflow: ellipsis`, `-webkit-line-clamp` ni recortar en Twig o PHP (`|slice` con «…», `mb_substr` con «…»), y no esconder el resto en un `title`. Los «…» que quedan no esconden nada: «Cargando…», ejemplos dentro de los campos y el hueco de la paginación.

38. **La hora de la Pi: con NTP manda la suya** (desde el 23/12/2026): sólo sin NTP sincronizado usa la del CMS. Si el Historial de una Pi dice «La hora del servidor difiere … de la de la Pi», el reloj que está mal es el del **servidor** (por ejemplo, una VM que volvió de estar suspendida): revisarlo con `timedatectl` en el servidor. Ver `06` §5.

39. **Una pantalla congelada se arregla sola en un minuto y medio** (desde el 29/12/2026): si la reproducción deja de avanzar 90 s (VLC trabado), la Pi lo anota en el Historial y reinicia el programa; un reinicio pedido desde el CMS se cierra igual a los 20 s. Si pasa, la causa está en el journal de la Pi, bajo «Pilas de los hilos»: `journalctl -u spui --no-pager | grep -A40 'Pilas de los hilos'`. Ver `06` §5.

40. **Si el reloj del servidor retrocede, los heartbeats de las Pis dan 429 hasta que se corrige** (visto el 29/12/2026, en la prueba final): el límite de pedidos (`config/packages/rate_limiter.yaml`) guarda cuándo termina su minuto con la hora del servidor; al atrasarla, ese minuto queda en el futuro y, pasados unos pocos pedidos, rechaza todo. El sync, con un límite más alto, sigue pasando. Mientras tanto el panel puede marcar Desconectada a una Pi que anda. Se arregla solo cuando la hora del servidor vuelve a la de antes, o en el momento si NTP la corrige (`timedatectl`). Es lo que pasa cuando la VM vuelve de estar suspendida con el reloj atrasado.

41. **Las alertas no se bloquean por un reproductor caído** (desde el 31/12/2026, decisión de Mateo): Activar, Desactivar y «Guardar y activar» andan siempre, y el aviso amarillo nombra las pantallas desconectadas. Es la única excepción al bloqueo de `06` §6.2 que cambia lo que muestra una pantalla: no volver a sumarles `bloquearSiOffline()`. La Pi caída se pone al día con su primer sync al volver. Ver `06` §6.2.

42. **Una Pi que llega a la VM de ensayo por Tailscale pierde el servidor al cambiar de Wi-Fi si no tiene su nombre en `/etc/hosts`** (02/01/2027): NetworkManager reescribe `/etc/resolv.conf` y saca el DNS de Tailscale. Síntoma: SSH anda, pero el journal dice `NameResolutionError` y el panel la muestra Desconectada. Del momento: `sudo systemctl restart tailscaled`; de fondo: `09` §16.5.

---

## 4. Convención de placeholders — no escribir IPs concretas

Las direcciones IP de este sistema **no son estables**: host del CMS y reproductores toman IP por DHCP, y cambian según la red (desarrollo local, campus, producción). Documentar una IP concreta genera instrucciones que quedan mal a los pocos días.

**Regla:** en la documentación operativa se usan siempre estos placeholders, y cada guía incluye al principio una tabla para que el lector complete sus valores.

| Placeholder | Qué representa | Cómo se obtiene |
|---|---|---|
| `<ip_del_host>` | PC/servidor donde corre el CMS (Apache) y Mosquitto | Windows: `ipconfig` · Linux: `hostname -I` |
| `<ip_de_la_pi>` | Reproductor Raspberry Pi | En la Pi: `hostname -I` · o escaneo de red |
| `<ip_tailscale_del_host>` / `<ip_tailscale_de_la_pi>` | IP `100.x.y.z` que Tailscale le da a cada equipo (acceso remoto de desarrollo, `09` §16). No cambia con la red | En cada equipo: `tailscale ip -4` |
| `<ip_tailscale_de_la_vm>` | IP `100.x.y.z` de la VM de ensayo en Tailscale: va en el `/etc/hosts` de la Pi junto a su nombre (`09` §16.5). No cambia con la red | En la VM: `tailscale ip -4` |
| `<mac_de_la_pi>` | MAC del reproductor (para reservas DHCP) | En la Pi: `ip link show wlan0` / `eth0` |
| `<tu_usuario>` | Usuario del sistema en la Pi | El definido en el Imager; confirmar con `whoami` |
| `<nombre_conexion>` | Perfil de NetworkManager | `nmcli -t -f NAME,DEVICE connection show --active` |

**Excepción — valores que sí son fijos y se escriben literal:** puertos (`80`, `1883`), rutas de API (`/api/spui`), `127.0.0.1` cuando se está señalando específicamente que ese default es incorrecto, y `0.0.0.0` en configuración de listeners.

**Para desacoplar la configuración de la IP del host:** el reproductor mapea el nombre `intranet` en su `/etc/hosts`, y `SPUI_API_URL` apunta a ese nombre. Cuando la IP del host cambia, se corrige una sola línea. En producción corresponde un nombre DNS real.


---

## 5. Cómo mantener esta documentación

- Cuando se modifique el código, actualizar el documento con autoridad sobre ese tema (§1) **y** esta tabla de nomenclatura si cambió algún nombre.
- Antes de escribir un paso operativo (rutas, menús de `raspi-config`, nombres de campos de formulario), **verificarlo contra el código o contra la pantalla real** — no de memoria. Los menús de herramientas externas cambian entre versiones.
- Si un documento queda superado por otro, marcarlo en §1 como obsoleto en vez de dejar dos versiones compitiendo.
- **Toda intervención de operación** (actualizar el servidor o una Pi, renovar algo, arreglar un problema en producción) se anota en la bitácora de `11_mantenimiento.md` §10. Si es algo que se va a repetir y no está escrito, se agrega ahí como procedimiento en el momento, no después.
- Un documento nuevo con autoridad va en esta tabla **y** como excepción en `.gitignore`, que por defecto ignora todos los `.md`.

---

## 6. Pendientes, según el Informe

Lo que falta para cerrar el Proyecto Final, con la sección del Informe que completa. Plazo: abril de 2027 (un año desde la aprobación del plan, 30/04/2026).

| Pendiente | Sección | Depende de |
|---|---|---|
| ~~Repetir las pruebas sobre la versión final del reproductor~~ **Hecho** (27/11 y R1 el 04/12, `10_pruebas.md`) | §9.11 | — |
| ~~Simulador con 10, 25, 50 y 100~~ **Hecho en la VM local** el 04/12 (`pruebas/2026-12-04_analisis.md`). No se repite en la VM real (decisión del 15/12) | §9.11 (a, b) | — |
| Informe v11: aplicar las decisiones sobre los indicadores (OE1, OE3) y las correcciones de hecho del inventario de compromisos del 15/12 (`archivo/COMPROMISOS_INFORME.md`, local) | Todo el Informe | Sesión del Informe |
| ~~Consultas a la VM de la intranet~~ **Hecho** (04/12 y 09/12: requisitos, NTP y redes del campus, `08_pendientes_vm.md` §1 y §2). S3 y certbot relevados el 15/12 | §9.3 | — |
| Subidas con archivos reales: foto de celular, video con saltos en la barra, un video que no cumpla y su llegada a la Pi | §9.11 | Mateo |
| CP02, segmentación. Sin segundo reproductor real, con el simulador como segundo (se comprueba qué le manda el servidor a cada uno) | Tabla 7 | Segundo reproductor, o el simulador |
| CP10 con un TV con HDMI-CEC (cualquiera, no hace falta el del piloto) | §9.5, Tabla 7 | Un TV y alguien mirando la pantalla |
| ~~Hardening de la Pi~~ **Hecho** el 04/12 (`09` §18). Falta corregir en el §9.9 que las actualizaciones son manuales | §9.9 | — |
| Migración a la VM con HTTPS, y CP11 y CP12 ahí (`08_pendientes_vm.md` §3) | §9.3, §9.9, §9.11 | Fecha que define Mateo en el trabajo |
| **Piloto en la UNRaf, del 16 al 23/12/2026** (`10_pruebas.md` §5): un TV en la oficina, por Wi-Fi, con la VM de ensayo como servidor de 8 a 15. OE3 sin el 99 %: que la pantalla no pierda contenido, con los incidentes registrados | §8.3, §9.11 (c), Anexo C | La preparación de la noche del 15/12 |
| ~~CP13~~ **Hecho** (15/12): **evaluación heurística en lugar de SUS**, `pruebas/2026-12-15_evaluacion_heuristica.md`. H1 se corrigió, y la segunda pasada no encontró ningún problema de severidad 3 o 4 | §9.11 (d), Anexo D | — |
| ~~Medir el consumo con vatímetro~~ **No se mide** (15/12): los valores quedan como estimación citada, y se suma a las limitaciones. Los costos siguen como supuestos | §11.6, §12.3 | — |
| Constancia escrita de la titularidad y licencia de la fuente Museo | §11.2 | Mateo |
| Anexos A y B, a partir de `09` y `10` | §15 | Pruebas finales |
| Análisis de resultados, conclusiones y resumen | §4, §13 | Todo lo anterior |
| Defensa | — | Informe entregado |
