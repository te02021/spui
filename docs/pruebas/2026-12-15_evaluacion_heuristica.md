# Evaluación heurística del panel (CP13), 15/12/2026

**Qué es.** Una evaluación de usabilidad por inspección, sin usuarios: un evaluador recorre la interfaz y la contrasta con los 10 principios de Nielsen (1994). Cada problema se anota con el principio que no cumple y su severidad. Reemplaza al cuestionario SUS en CP13 (decisión de Mateo, 15/12/2026): con 1 o 2 operadores reales, un puntaje SUS no es representativo, y depende de que respondan una encuesta.

**Indicador (OE3):** ningún problema de severidad 3 o 4 sin resolver.

**Escala de severidad (Nielsen):**

| Valor | Significado |
|---|---|
| 0 | No es un problema de usabilidad |
| 1 | Cosmético: se corrige si sobra tiempo |
| 2 | Menor: prioridad baja |
| 3 | Importante: prioridad alta |
| 4 | Catastrófico: hay que corregirlo antes de usar el sistema |

## Cómo se hizo

- **Versión evaluada:** el panel de la VM de ensayo, el servidor del piloto, en modo producción. Commit del panel `1e633b0`, igual al de la rama de trabajo: no hubo cambios en el panel después.
- **Material:**
  - las 66 capturas de la suite (`tools/verificacion/capturas.mjs`), del 15/12/2026, en escritorio (1366 px) y en celular (390 px): todas las secciones, sus formularios vacíos, guardados con campos vacíos y los modales Ver;
  - la lectura de las plantillas y los controladores, para los mensajes y las confirmaciones que la captura no muestra.
- **Recorrido:**
  - **las tareas del operador:** crear un contenido, armar una playlist, programarla, y crear, activar y desactivar una alerta;
  - **la supervisión:** el Dashboard y la ficha de un reproductor;
  - **las pantallas de infraestructura:** edificios, ubicaciones, pantallas y reproductores.
- **Evaluador:** uno solo, el desarrollo. Revisión de Mateo.
- **No se evaluó:** la pantalla de Telemetría. La suite no la pudo capturar: arma mal su dirección cuando la intranet está bajo el prefijo `/Intranet/public/`. Es un error de la herramienta, no del panel, y está pendiente de corregir.

**Limitación.** Nielsen recomienda de 3 a 5 evaluadores, porque cada uno encuentra una parte de los problemas. Con uno solo, y siendo el propio desarrollo, es probable que queden problemas sin detectar. La evaluación tampoco mide la satisfacción de quienes usan el panel. Debe declararse en las limitaciones del Informe.

## Problemas encontrados

| # | Dónde | Problema | Principio | Sev. |
|---|---|---|---|---|
| H1 | Alertas, al crear | **La alerta se crea inactiva, y el aviso sólo dice «Alerta "…" creada.».** Nada indica que todavía no llegó a ninguna pantalla ni que falta activarla. En una emergencia, quien la carga puede creer que ya está en las pantallas | 1. Visibilidad del estado del sistema | **3** |
| H2 | Alertas, listado | **«Activar» está dentro del menú «Más»,** detrás de «Ver». La acción principal de la sección, y la más urgente, queda a dos clics más la confirmación, y no se ve a primera vista | 7. Flexibilidad y eficiencia / 6. Reconocer antes que recordar | 2 |
| H3 | Todo el panel | **No hay ayuda dentro del panel.** El manual de uso (`docs/07`) existe, pero sólo en el repositorio; no hay un enlace desde el panel. Sí hay textos de ayuda junto a los campos que lo necesitan | 10. Ayuda y documentación | 2 |
| H4 | Alertas, al activar | El aviso dice «Reproductores notificados **vía MQTT**»: un término técnico que el operador no necesita | 2. Lenguaje del usuario | 1 |
| H5 | Reproductores | Algunos avisos nombran «broker MQTT», «¿Mosquitto corriendo?» o «`SPUI_API_KEY` en el `spui.env`». Esta sección la usa quien administra los equipos, que sí conoce esos términos, pero igual se puede decir sin jerga | 2. Lenguaje del usuario | 1 |
| H6 | Contenidos, nuevo | Sin tipo elegido, el error dice «Este campo es obligatorio.» debajo de los botones de tipo. Sería más claro «Elegí un tipo de contenido» | 9. Mensajes de error | 1 |
| H7 | Playlists | El botón que abre la ventana para agregar y ordenar contenidos se llama **«Ver ítems»**, aunque ahí también se editan | 2. Lenguaje del usuario / 4. Consistencia | 1 |
| H8 | Programación, nueva regla | «Vigente desde» empieza vacío, y no hay una forma rápida de decir «todo el día» (hay que escribir 00:00 y 23:59) | 7. Flexibilidad y eficiencia | 1 |
| H9 | Dashboard, celular | En el gráfico de 24 h, las horas del eje se superponen («20:0015 dic04:00») | 8. Diseño estético y minimalista | 1 |
| H10 | Alertas, sin JavaScript | Si el alta de una alerta llega sin JavaScript, el aviso de éxito sale con estilo de error (`addFlash('error', …)`). El panel siempre usa JavaScript, así que en la práctica no se ve | 4. Consistencia | 1 |

**Resultado:** 1 problema de severidad 3 (H1), 2 de severidad 2 y 7 de severidad 1. Ninguno de severidad 4. **El indicador se cumple cuando se resuelva H1.**

## Lo que el panel ya cumple, por principio

| Principio | Evidencia |
|---|---|
| 1. Visibilidad del estado | Dashboard con el estado de cada reproductor en vivo (conectado, desconectado, sin registrar), y la última señal y sincronización en la ficha. Los botones se traban en vivo cuando un reproductor se desconecta, y se destraban cuando vuelve |
| 2. Lenguaje del usuario | Todo en español y con nombres del dominio: pantalla, contenido, playlist, alerta. Fechas en formato local. Ayudas en lenguaje simple («A mayor número, más prioridad») |
| 3. Control y libertad | «Cancelar» en cada formulario y cierre de cada modal. Archivar un contenido lo saca de las pantallas sin borrarlo, y se puede desarchivar |
| 4. Consistencia | La misma base para todos los formularios y modales Ver; siempre «Guardar» y «Cancelar»; las mismas tarjetas con filtros en todos los listados |
| 5. Prevención de errores | Confirmación antes de cada acción de un solo botón: activar, desactivar, archivar, sincronizar. Las acciones que no llegarían a una pantalla desconectada se bloquean en la interfaz y en el servidor. Las subidas se validan en el navegador antes de enviarse (tamaño, tipo, video H.264 hasta 1080p) |
| 6. Reconocer antes que recordar | El tipo, el alcance y los días se eligen con botones a la vista, sin códigos. Programación ordenada en «¿Qué se muestra?», «¿Dónde?» y «¿Cuándo?» |
| 7. Flexibilidad y eficiencia | Buscador en vivo y filtros en los listados; botones − y + en los números; la vista previa del TV muestra lo que se va a ver sin ir a la pantalla |
| 8. Diseño minimalista | Tarjetas con lo esencial y las acciones secundarias en «Más». Los modales Ver muestran bloques sin cajas por dato |
| 9. Mensajes de error | El error aparece debajo del campo, en rojo y en español, nunca como un mensaje técnico. Los bloqueos explican el motivo: «Desconectado: spui-pi-01 (hace 5 min). La acción estará disponible cuando el reproductor vuelva.» |
| 10. Ayuda | Textos de ayuda en los campos que lo necesitan: duración, prioridad, sonido de la alerta. El manual completo está en `docs/07` (ver H3) |

## Correcciones propuestas

Cada una necesita el OK de Mateo, como siempre.

| # | Propuesta | Tamaño |
|---|---|---|
| H1 | Que el aviso de alta diga «Alerta "…" creada. **Todavía no está en ninguna pantalla:** activala cuando corresponda.», y que el formulario de alta tenga un segundo botón, **«Guardar y activar»**, con la misma confirmación que Activar | Chico |
| H2 | En las alertas inactivas, «Activar» como botón visible junto a «Ver», fuera del menú «Más» | Chico |
| H3 | Un enlace «Ayuda» en el menú del usuario, que abra el manual de uso. Habría que publicarlo dentro del panel, porque hoy sólo está en el repositorio | Mediano |
| H4–H10 | Ajustes de texto y uno de estilo (H9) | Chicos |

## Para el Informe

- **CP13 (Tabla 7):** «Evaluación heurística del panel (Nielsen, 1994)», con el criterio «sin problemas de severidad 3 o 4 sin resolver». Resultado: el de este informe, actualizado cuando se corrija H1.
- **Bibliografía:** Nielsen, J. (1994). Heuristic evaluation. En J. Nielsen y R. L. Mack (Eds.), *Usability inspection methods* (pp. 25–62). John Wiley & Sons.
- **Limitaciones:** un solo evaluador, que además es el desarrollo; no se midió la satisfacción de los operadores.
- **El Anexo D** pasa de ser el cuestionario SUS a ser la tabla de los 10 principios con la escala de severidad.
