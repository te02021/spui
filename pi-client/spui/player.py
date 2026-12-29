"""
Reproductor multimedia para SPUI Pi Client.

Tipos de contenido soportados (deben coincidir con SPUI\Enum\TipoContenido):
  texto      → texto mostrado con overlay VLC marquee
  imagen     → imagen estática (PNG, JPG) mostrada N segundos
  video      → archivo de video reproducido N segundos
  qr         → imagen PNG del QR (descargada del CMS)
  cronograma → tabla de actividades del día, renderizada como texto

Modo simulación:
  Si VLC no está instalado (dev en Windows sin VLC), el player imprime
  lo que reproduciría y espera 1-3 segundos. Toda la lógica de scheduling,
  alertas y sincronización funciona igual — sólo falta el output de pantalla.

NOTA Pi-only:
  La salida HDMI fullscreen requiere entorno de escritorio o Raspberry Pi OS.
  En modo headless (sin display), VLC muestra "no video output available".
  Para producción: iniciar X11 o usar Raspberry Pi OS Desktop + autostart.
"""

import hashlib
import logging
import math
import os
import struct
import threading
import time
import wave
from contextlib import nullcontext
from datetime import datetime, timedelta
from typing import Optional

import config

logger = logging.getLogger(__name__)

# VLC es opcional — si no está instalado se usa modo simulación
try:
    import vlc  # python-vlc
    _VLC_IMPORTABLE = True
except ImportError:
    _VLC_IMPORTABLE = False


# Ubicar el servidor X (DISPLAY y cookie) vive en spui/x11.py: lo usa también
# la gestión energética para xrandr.
from spui.x11 import buscar_display as _buscar_display  # noqa: E402
from spui.x11 import buscar_xauthority as _buscar_xauthority  # noqa: E402

# Desde noviembre 2026 el texto, la imagen, el QR y el cronograma se dibujan
# con su plantilla y su tema (spui/tv.py) en una ventana propia
# (spui/ventana.py); VLC queda para el video y el sonido. Si falta Pillow o
# pygame, se sigue como antes: todo por VLC.
try:
    from spui import tv as _tv  # noqa: E402
except Exception:   # sin Pillow
    _tv = None
from spui.ventana import PYGAME_DISPONIBLE as _PYGAME_DISPONIBLE  # noqa: E402
from spui.ventana import Ventana  # noqa: E402


def _volumen(valor, defecto: int) -> int:
    """Un volumen del sync, de 0 a 100; si no es un número, el de defecto."""
    if isinstance(valor, bool):
        return defecto
    try:
        return max(0, min(100, int(valor)))
    except (TypeError, ValueError):
        return defecto


def _detectar_video() -> tuple[bool, Optional[str], Optional[str]]:
    """
    Averigua si se puede dibujar en pantalla.

    Se llama al CREAR el Player, no al importar el módulo: los mensajes que se
    emiten durante el import se pierden, porque main.py todavía no configuró el
    logging. Por eso el arranque no decía ni "reproductor activo" ni "modo
    simulación", y el equipo quedaba en negro sin ninguna pista del motivo.

    Devuelve (puede_dibujar, display, motivo_si_no_puede).
    """
    if not _VLC_IMPORTABLE and not (_PYGAME_DISPONIBLE and _tv is not None and config.VENTANA):
        return False, None, 'Ni python-vlc ni pygame están instalados en la Raspberry Pi.'

    display = _buscar_display()
    if display is None:
        return False, None, (
            'No se encontró ningún servidor gráfico X11 (no hay socket en '
            '/tmp/.X11-unix ni la variable DISPLAY). VLC necesita uno para dibujar. '
            'Ver docs/09_instalacion_raspberry.md §8.'
        )

    os.environ['DISPLAY'] = display
    cookie = _buscar_xauthority()
    if cookie:
        os.environ['XAUTHORITY'] = cookie

    return True, display, None


class Player:
    """
    Reproductor thread-safe para items de playlist y alertas de emergencia.

    Las alertas tienen prioridad máxima: el método reproducir_playlist()
    detecta la flag y retorna anticipadamente para que main.py procese la alerta.
    """

    # Tiempo máximo de espera simulada en dev (evita tests lentos)
    _MAX_SIM_WAIT = 3

    # Módulos de salida de vídeo, del más confiable al menos, por si en algún
    # equipo el primero no dibuja. Se puede forzar uno con SPUI_VOUT en
    # /etc/spui/spui.env.
    #   xcb_x11 → salida X11 clásica, sin aceleración 3D (la más compatible)
    #   xcb_xv  → X11 con overlay de vídeo por hardware
    #   gl/glx  → OpenGL; más rápidas pero dependen de drivers 3D bien configurados
    _VOUT_ALTERNATIVAS = ('xcb_x11', 'xcb_xv', 'gl', 'glx')

    def __init__(self, media_dir: str, sync_client=None, guardia=None, reloj=None, vigia=None):
        self._media_dir = media_dir
        # Late en cada espera, para que una traba de VLC no deje la pantalla
        # congelada (spui/trabas.py, 29/12/2026). None en las pruebas.
        self._vigia = vigia
        # Lo que se está mostrando, para decirlo si la reproducción se traba.
        self.titulo_en_curso: Optional[str] = None
        # La hora corregida con la del CMS (spui/reloj.py) para el cronograma y el tema.
        self._reloj = reloj
        # Saltea los contenidos que cerraron el reproductor (spui/guardia.py).
        self._guardia = guardia
        # Corta lo que se está mostrando para pasar al programa nuevo en el
        # acto (spui/reproduccion.py): una playlist distinta, una alerta, el
        # apagado. Lo prende otro hilo; lo revisan las esperas de acá.
        self._interrumpido = threading.Event()
        # Tipos desconocidos ya avisados en el registro (una vez cada uno).
        self._tipos_avisados: set[str] = set()
        # Mismo cliente HTTP que ya descarga imágenes/video (sync.py): permite
        # bajar y cachear un sonido de alerta personalizado con la misma
        # verificación de hash. Puede llegar None (p.ej. uso directo del
        # Player en una prueba) — se resuelve igual con lo que haya en caché.
        self._sync_client = sync_client
        self._lock = threading.Lock()
        self._alerta: Optional[dict] = None
        self._stop = threading.Event()
        self._vlc: Optional['vlc.Instance'] = None
        self._media_player: Optional['vlc.MediaPlayer'] = None
        # Reproductor de audio DEDICADO a la alerta, separado del que dibuja
        # el texto/marquee: así el sonido no pisa ni es pisado por lo visual.
        self._audio_player: Optional['vlc.MediaPlayer'] = None
        # Se completa al reproducir, si el contenido no llega a pantalla completa.
        self.problema_pantalla: Optional[str] = None
        # Evita recargar la pantalla de espera en cada ciclo (haría parpadeo).
        self._mostrando_fallback = False
        # Qué playlist está puesta ahora, para no recargarla si no cambió.
        self._firma_actual: Optional[str] = None
        # Brillo por software (filtro adjust de VLC), 1.0 = sin oscurecer.
        self._brillo_sw = 1.0
        # La ventana del TV (spui/ventana.py). La abre el hilo de reproducción
        # (reintentar_pantalla), el único que la usa: SDL no admite dos hilos.
        self._ventana: Optional[Ventana] = None
        self._ventana_intentada = False
        self._dibujante = _tv.Dibujante() if _tv is not None else None
        # Láminas ya dibujadas, por clave (contenido + fecha + hora + tema).
        self._laminas: dict = {}
        # Dónde está la pantalla y el horario del tema automático (del sync).
        self._lugar: Optional[str] = None
        self._horario_tema: Optional[dict] = None
        # VLC está mostrando un video dentro de la ventana del TV.
        self._video_activo = False
        # VLC dibuja dentro de la ventana del TV y no en una propia.
        self._incrustado = False
        # _momento_tv() de lo que quedó en pantalla (ver reproducir_playlist).
        self._momento_actual = ''
        # La lámina del contenido que sigue a un video, ya dibujada (_precargar_siguiente).
        self._precarga: Optional[dict] = None
        # La hora del CMS en el sync que se está mostrando (ver fijar_entorno).
        self._actualizado: Optional[datetime] = None
        # Volumen por pantalla, de 0 a 100 y relativo al del TV (ver
        # fijar_audio): el del contenido va a los videos; el de alertas, al
        # sonido y al video de una alerta. Hasta el primer sync (o con un CMS
        # que no lo manda), el contenido suena entero y la alerta con
        # SPUI_ALERTA_SONIDO_VOLUMEN, como antes.
        self._volumen_contenido = 100
        self._volumen_alertas = config.ALERTA_SONIDO_VOLUMEN
        # El último aplicado a VLC (None = hay que aplicarlo): ver _aplicar_volumen.
        self._volumen_aplicado: Optional[int] = None
        self._volumen_sonido_aplicado: Optional[int] = None

        # La detección va acá y no en el import: durante el import todavía no
        # hay logging configurado y estos mensajes se perdían, dejando la
        # pantalla en negro sin explicación en el journal.
        puede_dibujar, display, motivo = _detectar_video()
        self.motivo_simulacion: Optional[str] = motivo
        self._simulacion = not puede_dibujar

        if not puede_dibujar:
            logger.warning('Modo SIMULACIÓN (sin salida de pantalla): %s', motivo)
            return

        if not _VLC_IMPORTABLE:
            # Sin VLC igual se ve todo lo que dibuja la ventana del TV.
            self.problema_pantalla = 'python-vlc no está instalado: no se pueden mostrar los videos.'
            logger.warning('%s', self.problema_pantalla)
            return

        logger.info('Inicializando VLC (DISPLAY=%s)…', display)

        # Salida de vídeo: se puede forzar con SPUI_VOUT si en algún equipo la
        # elegida no funciona. Ver _VOUT_ALTERNATIVAS para los valores válidos.
        self._vout = os.environ.get('SPUI_VOUT', 'xcb_x11').strip() or 'xcb_x11'

        # Salida de audio: por default se deja que VLC/el sistema decidan (lo
        # normal es que respeten lo que raspi-config → System Options → Audio
        # tenga elegido, HDMI o jack 3.5mm). Si el ruteo del sistema no queda
        # firme, esto fuerza el dispositivo ALSA explícito sin depender de esa
        # configuración — mismo criterio que SPUI_VOUT para el video. El valor
        # se busca con `aplay -L` en la Pi (ej. 'plughw:CARD=Headphones,DEV=0').
        aout_device = os.environ.get('SPUI_AOUT_DEVICE', '').strip()
        opciones_audio = ('--aout=alsa', f'--alsa-audio-device={aout_device}') if aout_device else ()

        try:
            # Sólo opciones seguras y bien soportadas. Nada que pueda impedir
            # que VLC cree su ventana de salida: acá estuvo el problema de que
            # el reproductor decía estar reproduciendo con la pantalla en negro
            # (--no-video-deco impide la salida de vídeo en varias builds).
            #
            # El marco de la ventana lo dibuja el gestor de ventanas, no VLC,
            # así que se resuelve en Openbox — ver
            # docs/09_instalacion_raspberry.md §8.5.
            self._vlc = vlc.Instance(
                # Módulo de salida de vídeo EXPLÍCITO. Sin esto VLC elige solo
                # entre los 21 que tiene instalados, y en la Pi 4 elegía uno
                # basado en OpenGL (gl / egl_x11) que crea la ventana pero no
                # llega a dibujar: quedaba una ventana de 1920x1080 en negro y
                # VLC informaba State.Playing igual, sin ningún error.
                #
                # xcb_x11 es la salida X11 clásica: no depende de aceleración
                # 3D y es la que anda en cualquier Pi con X corriendo.
                f'--vout={self._vout}',
                # Escalado automático al tamaño de la ventana (que es toda la
                # pantalla). Conserva la proporción original: el contenido
                # entra completo y sin recortes, y lo que sobra queda en negro.
                # Ojo con --no-autoscale: hace lo contrario, deja las imágenes
                # chicas en su tamaño real en medio de la pantalla.
                '--autoscale',
                # Sin el "reproduciendo ahora" (metadata del archivo) sobre el
                # contenido normal. OJO: NO se agrega --no-osd acá — ese flag
                # apaga el mismo subsistema de overlays que usa el filtro marq
                # de las alertas (mostrar_alerta), y con --no-osd puesto el
                # texto rojo de la alerta nunca llegaba a dibujarse, ni con
                # fondo ni sin él. Nada en este reproductor desatendido
                # dispara los popups de volumen/seek que --no-osd evitaría, así
                # que sacarlo no tiene contra en la práctica.
                '--no-video-title-show',
                # El puntero desaparece solo tras un segundo sin moverse.
                '--mouse-hide-timeout=1000',
                '--quiet',
                *opciones_audio,
            )
            if self._vlc is None:
                raise RuntimeError('vlc.Instance() devolvió None')

            self._media_player = self._vlc.media_player_new()

            # --fullscreen es una opción del REPRODUCTOR, no de la instancia:
            # pasarla a vlc.Instance() no hace nada (por eso el contenido se
            # veía en una ventana). Hay que pedirlo sobre el media player.
            self._media_player.set_fullscreen(True)
            try:
                self._media_player.video_set_mouse_input(False)
                self._media_player.video_set_key_input(False)
            except Exception:
                # Sólo evita que el contenido reaccione al mouse/teclado.
                # Si la build de VLC no lo soporta, no vale la pena abortar.
                pass

            logger.info('VLC listo (salida de vídeo: %s) — el contenido se va a mostrar en pantalla.', self._vout)
        except Exception as exc:
            # Hay display pero VLC no arrancó (falta un códec, el usuario del
            # servicio no tiene permiso sobre la pantalla, etc.). Se sigue en
            # simulación en vez de tumbar el reproductor: así el equipo queda
            # visible en el CMS con el motivo, en lugar de reiniciarse en bucle.
            self._vlc = None
            self._media_player = None
            if self._puede_usar_ventana():
                # La ventana del TV igual muestra todo menos los videos.
                self.problema_pantalla = f'VLC no pudo inicializarse ({exc}): no se pueden mostrar los videos.'
                logger.error('%s', self.problema_pantalla)
                return
            self._simulacion = True
            self.motivo_simulacion = f'VLC no pudo inicializarse: {exc}'
            logger.error('VLC no pudo inicializarse (%s) — modo SIMULACIÓN.', exc)

    # ── Ventana del TV ─────────────────────────────────────────────────────

    def _puede_usar_ventana(self) -> bool:
        return config.VENTANA and _PYGAME_DISPONIBLE and self._dibujante is not None

    def _abrir_ventana(self) -> None:
        """
        Abre la ventana del TV la primera vez que se puede dibujar. Corre en el
        hilo de reproducción. Si no abre, se sigue como antes (todo por VLC) y
        se avisa al CMS: se ve, pero sin plantillas animadas.
        """
        if self._ventana_intentada or self._simulacion or not self._puede_usar_ventana():
            return
        self._ventana_intentada = True
        ventana = Ventana(acelerada=config.ACELERACION)
        if not ventana.abrir():
            self.problema_pantalla = (ventana.motivo or 'No se pudo abrir la ventana del reproductor.') + \
                ' Se muestra el contenido con el método anterior, sin animaciones.'
            logger.error('%s', self.problema_pantalla)
            return
        self._ventana = ventana
        ventana.brillo(self._brillo_sw)
        # El video se dibuja dentro de esta ventana, no en una de VLC.
        if self._media_player is not None:
            ident = ventana.id_nativo()
            try:
                if ident and os.name == 'nt':
                    self._media_player.set_hwnd(ident)
                elif ident:
                    self._media_player.set_xwindow(ident)
                if ident:
                    self._media_player.set_fullscreen(False)
                    self._incrustado = True
            except Exception as exc:
                logger.warning('VLC no pudo dibujar dentro de la ventana del TV (%s): usa la suya.', exc)
        self._firma_actual = None
        self._mostrando_fallback = False

    def pantalla_cambio(self) -> None:
        """
        La resolución cambió (SPUI_RESOLUCION, o la señal que vuelve): la
        ventana del TV se rehace a ese tamaño. Se llama desde cualquier hilo;
        la rehace el de reproducción (_atender_ventana), el dueño de la ventana.
        """
        self._reabrir_ventana = True
        self._interrumpido.set()

    def _rehacer_ventana(self) -> None:
        if not getattr(self, '_reabrir_ventana', False):
            return
        self._reabrir_ventana = False
        if self._ventana is None:
            return
        logger.info('Cambió la resolución: se vuelve a abrir la ventana del TV a su tamaño nuevo.')
        if self._video_activo:
            self._parar_vlc()
            self._video_activo = False
        self._ventana.cerrar()
        self._ventana = None
        self._incrustado = False
        self._ventana_intentada = False
        self._abrir_ventana()

    def fijar_entorno(self, lugar: Optional[str], horario_tema: Optional[dict],
                      actualizado: Optional[str] = None) -> None:
        """
        Lo que manda el sync para dibujar: el lugar del pie, el horario del
        tema automático y la hora del CMS en ese sync (`servidor_ts`), que dice
        de cuándo es lo que se muestra si viene del caché.
        """
        self._lugar = lugar or None
        self._horario_tema = horario_tema if isinstance(horario_tema, dict) else None
        try:
            self._actualizado = datetime.fromisoformat(actualizado).replace(tzinfo=None) if actualizado else None
        except (TypeError, ValueError):
            self._actualizado = None

    def fijar_audio(self, audio: Optional[dict]) -> None:
        """
        El volumen que manda el sync por pantalla (`audio: {contenido,
        alertas}`, de 0 a 100). Lo aplica el hilo de reproducción, el único
        que usa VLC (_aplicar_volumen): acá sólo se anota. Un valor que falta o
        no es un número deja el de antes; sin `audio` (un CMS viejo) vale lo
        de siempre: el contenido al 100 y la alerta con
        SPUI_ALERTA_SONIDO_VOLUMEN.
        """
        if not isinstance(audio, dict):
            audio = {}
        nuevo = (_volumen(audio.get('contenido'), 100),
                 _volumen(audio.get('alertas'), config.ALERTA_SONIDO_VOLUMEN))
        # Al journal la primera vez (qué tomó al arrancar, aunque sea 100/100)
        # y en cada cambio: así se ve qué volumen tiene sin ir a escuchar.
        if (not getattr(self, '_volumen_anunciado', False)
                or nuevo != (getattr(self, '_volumen_contenido', None), getattr(self, '_volumen_alertas', None))):
            logger.info('Volumen de la pantalla: contenido %d %%, alertas %d %%.', *nuevo)
            self._volumen_anunciado = True
        self._volumen_contenido, self._volumen_alertas = nuevo

    def _volumen_deseado(self) -> int:
        """El del reproductor de video: con una alerta en pantalla, el de alertas."""
        if self._tiene_alerta():
            return getattr(self, '_volumen_alertas', config.ALERTA_SONIDO_VOLUMEN)
        return getattr(self, '_volumen_contenido', 100)

    def _aplicar_volumen(self) -> None:
        """
        Pone en VLC el volumen que corresponde, si cambió desde la última vez.
        Lo llama el hilo de reproducción: al arrancar cada medio y mientras
        espera (_atender_ventana), así un cambio en el CMS se oye en el video
        que está sonando, sin esperar al siguiente. También el sonido de la
        alerta, si está sonando.
        """
        mp = getattr(self, '_media_player', None)
        if mp is not None:
            deseado = self._volumen_deseado()
            if deseado != getattr(self, '_volumen_aplicado', None):
                try:
                    # -1 = VLC todavía no tiene salida de audio: se reintenta en la próxima espera.
                    if mp.audio_set_volume(deseado) != -1:
                        self._volumen_aplicado = deseado
                except Exception as exc:
                    logger.warning('No se pudo fijar el volumen del video: %s', exc)
        sonido = getattr(self, '_audio_player', None)
        alertas = getattr(self, '_volumen_alertas', config.ALERTA_SONIDO_VOLUMEN)
        if sonido is not None and alertas != getattr(self, '_volumen_sonido_aplicado', None):
            try:
                if sonido.audio_set_volume(alertas) != -1:
                    self._volumen_sonido_aplicado = alertas
            except Exception as exc:
                logger.warning('No se pudo fijar el volumen de la alerta: %s', exc)

    # ── API pública ────────────────────────────────────────────────────────

    # Duración que se aplica a un contenido sin duración propia cuando comparte
    # playlist con otros: en el CMS "vacío" significa permanente, pero dentro de
    # una rotación eso dejaría a los demás sin mostrarse nunca.
    _DURACION_POR_DEFECTO = 10

    # Los tipos que sabe mostrar este cliente (los de SPUI\Enum\TipoContenido).
    _TIPOS_CONOCIDOS = ('texto', 'imagen', 'video', 'qr', 'cronograma')

    # Un video se muestra hasta que termina; su duración (la del archivo, que el
    # CMS lee al subirlo) es el máximo a esperar si VLC no avisa el final, más
    # este margen por lo que tarda en arrancar. Sin duración, el tope.
    _MARGEN_FIN_VIDEO_SEG = 5
    _TOPE_VIDEO_SEG = 3600

    # Un ítem permanente devuelve None, no un número: "permanente" es un estado,
    # no una cantidad de segundos. Antes acá había un tope de 300 s inventado por
    # el cliente, y el resultado era que una imagen configurada para verse
    # siempre se borraba a los 5 minutos y dejaba la pantalla en negro.
    PERMANENTE = None

    def reproducir_playlist(self, items: list[dict], sync_client=None) -> bool:
        """
        Reproduce la playlist una vuelta. Devuelve True si hay que dar otra
        vuelta a continuación, False si lo que quedó en pantalla es fijo (un
        contenido permanente, la pantalla de espera, o todos los contenidos
        salteados): ahí el hilo de reproducción espera un cambio en vez de
        girar en vacío.

        Un contenido permanente (único ítem sin duración) se carga una sola vez
        y se deja en pantalla: en las vueltas siguientes se detecta que ya está
        puesto y no se vuelve a cargar, para que no parpadee. Si el CMS cambia
        la programación, la firma cambia y recién ahí se reemplaza.
        """
        if not items:
            self.mostrar_fallback()
            return False

        firma = self._firma_playlist(items)

        # Único contenido permanente que ya está en pantalla: no tocar nada.
        # Salvo que haya cambiado lo que dice por la hora (la fecha de la
        # cabecera, el tema automático a las 19): ahí se vuelve a dibujar.
        # Salvo también que haya vencido: ahí se saltea y queda la de espera.
        if (
            len(items) == 1
            and self._resolver_duracion(items[0], 1) is None
            and firma == self._firma_actual
            and not self._mostrando_fallback
            and self._momento_tv(items[0].get('contenido') or {}) == self._momento_actual
            and not self._vencido(items[0])
        ):
            return False

        self._firma_actual = firma
        self._momento_actual = ''
        mostrados = 0

        for i, item in enumerate(items):
            if self._tiene_alerta() or self._stop.is_set() or self._interrumpido.is_set():
                return True

            duracion = self._resolver_duracion(item, len(items))
            contenido = item.get('contenido') or {}
            if self._vencido(item):
                continue
            if self._guardia is not None and self._guardia.salteado(contenido):
                continue
            if contenido.get('tipo') == 'video':
                self._precargar_siguiente(items[(i + 1) % len(items)], sync_client, duracion)
            if self._guardia is not None:
                self._guardia.empezar(contenido)
            self.titulo_en_curso = contenido.get('titulo') or contenido.get('tipo') or 'un contenido'
            self._latir()
            self._reproducir_item(item, sync_client, duracion)
            if self._guardia is not None:
                self._guardia.terminar(contenido)
            mostrados += 1

            # Permanente: ya quedó en pantalla y ahí se queda. Salvo un
            # cronograma, que gira sus páginas: si se cortó (un cambio de
            # brillo por VLC, la señal HDMI que vuelve), sigue en el acto.
            if duracion is None:
                return not self._simulacion and contenido.get('tipo') == 'cronograma'

        if mostrados == 0:
            # Todos salteados (por la guardia o vencidos): que no quede la
            # pantalla vacía.
            self.mostrar_fallback()
            return False
        return True

    def _vencido(self, item: dict) -> bool:
        """
        Si ya pasó el visible_hasta del ítem (un QR que venció, un cronograma
        pasado su "Hasta"; diciembre 2026). Con red, el CMS ya no lo manda: la
        Pi vuelve a sincronizar a esa hora (proximo_cambio_seg). Esto cubre la
        Pi sin red, que sigue con la playlist de la caché.

        Con la hora todavía sin confirmar (spui/reloj.py) no se saltea nada:
        mostrar un rato de más es mejor que sacar contenido por un reloj mal
        puesto. Un valor ilegible tampoco saca nada.
        """
        hasta = item.get('visible_hasta')
        if not hasta:
            return False
        try:
            limite = datetime.fromisoformat(str(hasta))
        except ValueError:
            return False
        reloj = getattr(self, '_reloj', None)
        if reloj is not None and not reloj.confiable():
            return False
        if limite.tzinfo is not None:
            ahora_ts = reloj.marca() if reloj is not None else time.time()
            vencido = ahora_ts >= limite.timestamp()
        else:
            vencido = self._ahora() >= limite
        if vencido:
            # Una vez por contenido, no en cada vuelta.
            avisados = self.__dict__.setdefault('_vencidos_avisados', set())
            clave = ((item.get('contenido') or {}).get('id'), str(hasta))
            if clave not in avisados:
                avisados.add(clave)
                logger.info('«%s» venció (%s): ya no se muestra.',
                            (item.get('contenido') or {}).get('titulo') or 'Contenido', hasta)
        return vencido

    @staticmethod
    def _firma_playlist(items: list[dict]) -> str:
        """
        Identifica el contenido de la playlist para saber si cambió entre syncs.

        Se usan id, hash del archivo y duración: si el operador reemplaza el
        archivo o cambia la duración desde el CMS, la firma cambia y el
        contenido se recarga aunque el id sea el mismo.
        """
        partes = []
        for item in items:
            c = item.get('contenido') or {}
            partes.append('{}:{}:{}:{}:{}'.format(
                c.get('id'),
                c.get('hash_archivo') or c.get('contenido_texto') or '',
                item.get('duracion_efectiva_seg'),
                # Si le corren el vencimiento, la playlist que gira tiene que
                # tomar el nuevo: si no, seguiría salteándolo con el viejo.
                item.get('visible_hasta') or '',
                # Plantilla, tema, título y las actividades del cronograma.
                _tv.firma(c) if _tv is not None else '',
            ))
        return '|'.join(partes)

    def _momento_tv(self, contenido: dict) -> str:
        """
        Lo que cambia con la hora en lo que dibuja el TV: el día (la fecha de
        la cabecera), el tema si es automático y, en un cronograma, el minuto
        (una clase que termina, otra que pasa a estar en curso).
        """
        if _tv is None or not _tv.para_mostrar(contenido):
            return ''
        ahora = self._ahora()
        tema = _tv.tema_efectivo((contenido.get('presentacion') or {}).get('tema') or 'oscuro', ahora, self._horario_tema)
        formato = '%Y-%m-%d %H:%M' if contenido.get('tipo') == 'cronograma' else '%Y-%m-%d'
        viejo = self._actualizado_viejo() if contenido.get('tipo') == 'cronograma' else None
        return f'{ahora.strftime(formato)}|{tema}|{self._lugar or ""}|{viejo or ""}'

    def _resolver_duracion(self, item: dict, total_items: int) -> Optional[int]:
        """
        Segundos que debe durar un ítem, o None si es permanente.

        La fuente de verdad es el CMS: si allá se cargó como permanente, acá se
        muestra de forma permanente. El cliente no inventa topes.

        El CMS envía duracion_efectiva_seg = null cuando el contenido no tiene
        duración propia ni override, que en el panel significa "permanente".
        Ojo: la clave viaja presente con valor null, así que un
        item.get('clave', 10) NO cubre este caso — devuelve None y rompía toda
        la aritmética aguas abajo (era el TypeError que tiraba el reproductor).

        Criterio:
          - permanente + único contenido → se muestra siempre (None).
          - permanente + varios contenidos → duración por defecto, porque si no
            los demás no se verían nunca.
          - con valor → exactamente ese valor.
        """
        # Se distingue "el CMS mandó null" (permanente, intencional) de "la
        # clave no vino" (respuesta incompleta o de una versión vieja del
        # servidor). En el segundo caso no se asume permanente: dejaría un
        # contenido fijo para siempre por un error de datos.
        if 'duracion_efectiva_seg' not in item:
            logger.warning(
                'El servidor no informó la duración del contenido — se usan %ds.',
                self._DURACION_POR_DEFECTO,
            )
            return self._DURACION_POR_DEFECTO

        duracion = item.get('duracion_efectiva_seg')
        es_video = ((item.get('contenido') or {}).get('tipo')) == 'video'

        if duracion is None:
            if total_items == 1:
                return self.PERMANENTE
            # Un video sin duración en una rotación es uno subido antes de que
            # el CMS la leyera del archivo: se ve completo (el tope es sólo
            # para no quedar esperando para siempre si VLC no avisa el final).
            return self._TOPE_VIDEO_SEG if es_video else self._DURACION_POR_DEFECTO

        try:
            duracion = int(duracion)
        except (TypeError, ValueError):
            logger.warning('Duración inválida (%r) — se usan %ds.', duracion, self._DURACION_POR_DEFECTO)
            return self._DURACION_POR_DEFECTO

        # Una duración de 0 o negativa haría pasar el contenido de largo.
        return duracion if duracion > 0 else self._DURACION_POR_DEFECTO

    def mostrar_alerta(self, alerta: dict) -> None:
        """
        Override inmediato: muestra la alerta hasta que se desactive.

        Llega por dos vías, MQTT (push inmediato) o REST (respuesta del
        sync) — desde que AlertaPublisherService y SyncController mandan las
        mismas claves planas (contenido_tipo/contenido_url/contenido_hash,
        además de sonido_url/sonido_hash), da igual por cuál de las dos llegó:
        el título y el mensaje se ven al instante siempre, y si hay una
        imagen/video adjunto se intenta mostrar de fondo desde el primer
        momento, sin esperar un sync REST posterior.

        Si algo falla acá, hay que limpiar self._alerta: el estado se marca al
        entrar, y quedarse marcado sin nada en pantalla dejaba al reproductor
        convencido de estar mostrando una alerta — no volvía a la playlist ni
        bajaba el brillo, en silencio y sin error visible.
        """
        if not isinstance(alerta, dict):
            logger.error('Alerta con formato inesperado (%s) — se ignora.', type(alerta).__name__)
            return

        with self._lock:
            self._alerta = alerta

        # La alerta tapa la playlist, así que al desactivarse hay que volver a
        # cargar el contenido: se invalida la firma para forzar la recarga.
        self._firma_actual = None
        self._mostrando_fallback = False

        try:
            titulo  = alerta.get('titulo') or 'ALERTA DE EMERGENCIA'
            mensaje = alerta.get('mensaje') or ''
            logger.warning('ALERTA: %s', titulo)

            fondo_ruta, fondo_tipo = self._resolver_contenido_alerta(alerta)

            # Video de fondo: la composición con Pillow es sólo para imagen
            # fija — "hornear" texto sobre un video pediría extraer frames,
            # fuera de alcance acá. Ese caso (y si Pillow no está disponible o
            # la composición falla) sigue el camino anterior, marq sobre VLC.
            imagen_alerta = None
            if fondo_tipo == 'video' and self._vlc is None:
                # Sin VLC el video no se puede mostrar: la alerta va sin fondo.
                fondo_ruta, fondo_tipo = None, None
            if fondo_tipo != 'video':
                imagen_alerta = self._generar_imagen_alerta(
                    titulo, mensaje, fondo_ruta if fondo_tipo == 'imagen' else None,
                )

            if imagen_alerta:
                self._reproducir_imagen_alerta(imagen_alerta)
            else:
                self._reproducir_texto(
                    f'{titulo}\n\n{mensaje}', duracion=None, es_alerta=True,
                    fondo_ruta=fondo_ruta, fondo_tipo=fondo_tipo,
                )
            # Terminó (se desactivó o la reemplazó otra): el sonido se corta
            # acá, en el mismo hilo que lo arrancó.
            self._detener_sonido()
        except Exception:
            logger.exception('Falló al mostrar la alerta — se vuelve a la programación normal.')
            with self._lock:
                self._alerta = None
            self._parar_vlc()
            self._detener_sonido()

    def _resolver_contenido_alerta(self, alerta: dict) -> tuple[Optional[str], Optional[str]]:
        """
        Ruta local + tipo ('imagen'/'video') del contenido adjunto a la
        alerta, o (None, None) si no hay, no es un tipo mostrable de fondo, o
        no se pudo resolver (sin red y sin caché). El llamador cae al texto
        solo en cualquiera de esos casos — nunca rompe la alerta por esto, el
        texto es lo que importa en una emergencia.
        """
        tipo = alerta.get('contenido_tipo')
        url  = alerta.get('contenido_url')
        if tipo not in ('imagen', 'video') or not url:
            return None, None

        if self._sync_client is None:
            local = os.path.join(self._media_dir, url.rstrip('/').split('/')[-1])
            if os.path.exists(local):
                return local, tipo
            logger.warning('Contenido de alerta no cacheado y sin cliente de sync — se muestra solo el texto.')
            return None, None

        # Verifica el caché (hash incluido) antes de bajar nada: ver _resolver_local.
        try:
            with self._sin_contar_traba():
                return self._sync_client.descargar_media(url, alerta.get('contenido_hash')), tipo
        except Exception as exc:
            logger.warning('No se pudo descargar el contenido de la alerta (%s) — se muestra solo el texto.', exc)
            return None, None

    def marcar_alerta(self, alerta: dict) -> None:
        """
        Deja anotada la alerta para que la playlist se corte en el acto, sin
        tocar VLC. La muestra el hilo de reproducción (spui/reproduccion.py),
        el único que usa VLC: dos hilos usando el mismo reproductor de VLC a
        la vez lo pueden cerrar con un error nativo.
        """
        with self._lock:
            self._alerta = alerta
        self._interrumpido.set()

    def desactivar_alerta(self) -> None:
        """
        Sólo cambia el estado; se puede llamar desde cualquier hilo. El hilo de
        reproducción, que está esperando en _esperar_alerta(), lo nota en
        menos de medio segundo y ahí mismo corta la imagen y el sonido
        (mostrar_alerta). Antes esto paraba VLC desde el hilo de MQTT mientras
        el otro hilo lo estaba usando.
        """
        with self._lock:
            self._alerta = None
        logger.info('Alerta desactivada — volviendo a programación normal.')
        # La pantalla queda vacía: hay que volver a cargar la playlist aunque
        # la programación no haya cambiado.
        self._firma_actual       = None
        self._mostrando_fallback = False

    def interrumpir(self) -> None:
        """Corta lo que se está mostrando (desde cualquier hilo)."""
        self._interrumpido.set()

    def limpiar_interrupcion(self) -> None:
        self._interrumpido.clear()

    # Texto institucional que se muestra cuando no hay nada programado.
    _TEXTO_FALLBACK = 'UNRaf\nSistema de Pantallas Informativas'

    def mostrar_fallback(self, duracion: Optional[int] = None) -> None:
        """
        Pantalla de espera cuando no hay programación activa ni playlist de
        respaldo configurada.

        Por defecto es permanente: queda en pantalla hasta que haya contenido
        real que mostrar. Una pantalla en negro en un pasillo parece un equipo
        roto, así que siempre tiene que haber algo.

        Se prefiere una imagen antes que el texto por overlay: el marquee de VLC
        depende de que haya un medio de vídeo debajo y es bastante más frágil.
        Si no hay imagen en assets/, se genera una la primera vez.
        """
        # Si ya se está mostrando el fallback, no se vuelve a cargar: recargarlo
        # en cada ciclo haría parpadear la pantalla. Con la ventana del TV se
        # vuelve a dibujar sólo si cambió el día (la fecha de la cabecera) o el
        # lugar; la hora la mantiene al día la ventana.
        momento = f'{self._ahora():%Y-%m-%d}|{getattr(self, "_lugar", None) or ""}'
        if self._mostrando_fallback and (self._ventana is None or momento == getattr(self, '_fallback_momento', None)):
            return

        # La pantalla de espera institucional (03/11/2026, spui/tv.py).
        if self._ventana is not None and self._dibujante is not None:
            if not self._mostrando_fallback:
                logger.info('[FALLBACK] Sin programación — se muestra la pantalla de espera.')
            self._poner(self._dibujante.espera(self._ahora(), self._lugar, con_hora=True))
            self._mostrando_fallback = True
            self._fallback_momento = momento
            return

        logo = self._imagen_fallback()

        if not self._simulacion and logo:
            logger.info('[FALLBACK] Sin programación — se muestra la pantalla de espera.')
            self._reproducir_imagen(logo, duracion)
            self._mostrando_fallback = True
            return

        logger.info('[FALLBACK] Sin programación (texto).')
        self._reproducir_texto(self._TEXTO_FALLBACK, duracion)
        self._mostrando_fallback = True

    def _imagen_fallback(self) -> Optional[str]:
        """
        Ruta de la imagen de espera. Si no existe, intenta generarla una vez.

        La generación usa Pillow si está disponible; si no, se cae al texto.
        Se guarda en el directorio de medios (escribible por el servicio), no
        junto al código, que puede ser de sólo lectura.
        """
        propia = os.path.join(os.path.dirname(__file__), '..', 'assets', 'logo_fallback.png')
        if os.path.exists(propia):
            return propia

        # La pantalla de espera institucional (03/11/2026) sin hora ni fecha,
        # que por VLC quedarían congeladas. Una por lugar (va en el pie).
        if self._dibujante is not None:
            lugar = getattr(self, '_lugar', None) or ''
            clave = hashlib.sha1(lugar.encode('utf-8')).hexdigest()[:8]
            ruta = os.path.join(self._media_dir, f'_espera_v3_{clave}.png')
            if os.path.exists(ruta):
                return ruta
            try:
                os.makedirs(self._media_dir, exist_ok=True)
                self._dibujante.espera(self._ahora(), lugar or None).fondo.save(ruta)
                return ruta
            except Exception as exc:
                logger.warning('No se pudo dibujar la pantalla de espera (%s): se usa la anterior.', exc)

        # v2: el nombre cambia con el diseño para que se regenere la vieja.
        generada = os.path.join(self._media_dir, '_fallback_v2.png')
        if os.path.exists(generada):
            return generada

        try:
            from PIL import Image, ImageDraw   # noqa: PLC0415 — opcional, sólo acá

            # Antes se dibujaba con la fuente de mapa de bits de PIL, que no
            # escala: el cartel salía chiquito en el centro y de lejos no se
            # leía (28/10/2026). Ahora, con la fuente de marca, del tamaño de
            # un cartel: "UNRaf" grande y el nombre del sistema debajo.
            ancho, alto = 1920, 1080
            img  = Image.new('RGB', (ancho, alto), self._AZUL)
            draw = ImageDraw.Draw(img)
            titulo, subtitulo = self._TEXTO_FALLBACK.split('\n', 1)
            f_titulo = self._fuente_alerta(300)
            f_sub    = self._fuente_alerta(72)
            c_t = draw.textbbox((0, 0), titulo, font=f_titulo)
            c_s = draw.textbbox((0, 0), subtitulo, font=f_sub)
            alto_t, alto_s, separacion = c_t[3] - c_t[1], c_s[3] - c_s[1], 70
            y = (alto - (alto_t + separacion + alto_s)) / 2
            draw.text(((ancho - (c_t[2] - c_t[0])) / 2 - c_t[0], y - c_t[1]), titulo, font=f_titulo, fill=self._BLANCO)
            # Una línea fina entre los dos, como separador institucional.
            y_linea = y + alto_t + separacion / 2
            draw.line([(ancho / 2 - 260, y_linea), (ancho / 2 + 260, y_linea)], fill=(255, 255, 255), width=4)
            y_sub = y + alto_t + separacion
            draw.text(((ancho - (c_s[2] - c_s[0])) / 2 - c_s[0], y_sub - c_s[1]), subtitulo, font=f_sub, fill=self._BLANCO)
            os.makedirs(self._media_dir, exist_ok=True)
            img.save(generada)
            logger.info('Imagen de espera generada en %s', generada)
            return generada
        except Exception as exc:
            logger.warning('No se pudo generar la imagen de espera (%s) — se usará texto.', exc)
            return None

    # ── Pantalla de alerta compuesta ─────────────────────────────────────
    # Se arma como UNA imagen (fondo + título + mensaje ya "horneados" con
    # Pillow) en vez de superponer texto en vivo con el filtro marq de VLC.
    # Mismo motivo que ya llevó a _imagen_fallback() a preferir una imagen: el
    # marquee es frágil (depende de opciones globales de la instancia de VLC,
    # como se vio con --no-osd) y acá el texto es demasiado importante para
    # dejarlo a mitad de camino de una prueba real. Con la imagen ya resuelta,
    # se muestra por el mismo camino de imagen fija que ya es confiable.

    _ALERTA_RENDER_NOMBRE = '_alerta_render.png'
    _ALERTA_ANCHO = 1920
    _ALERTA_ALTO  = 1080

    # Paleta institucional (mismos valores que --unraf-error / --unraf-azul
    # en assets/unraf-ui/css/unraf-estilos.min.css).
    _ROJO_ALERTA        = (255, 34, 61)
    _ROJO_ALERTA_OSCURO = (156, 20, 37)
    _BLANCO             = (255, 255, 255)

    def _fuente_alerta(self, tamano: int):
        """
        Museo 700 (la fuente de marca de UNRaf, misma familia que usa el CMS)
        va empaquetada en pi-client/assets/ — no depende de que esté instalada
        en el sistema. Es la primera opción; DejaVu Sans Bold (preinstalada en
        Raspberry Pi OS, paquete fonts-dejavu-core) es el resguardo si por
        algún motivo el archivo propio no está. Sin ninguna de las dos, cae a
        la fuente de mapa de bits de PIL, que NO escala — el mensaje se vería
        siempre chico sin importar `tamano`, justo lo que no se puede permitir
        en algo que tiene que leerse de lejos, pero sigue siendo mejor que
        romper la alerta por esto.
        """
        from PIL import ImageFont   # noqa: PLC0415 — opcional, sólo acá

        propia = os.path.join(os.path.dirname(__file__), '..', 'assets', 'Museo700-Regular.otf')
        for ruta in (
            propia,
            '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSansCondensed-Bold.ttf',
        ):
            if os.path.exists(ruta):
                try:
                    return ImageFont.truetype(ruta, tamano)
                except Exception:
                    continue
        return ImageFont.load_default()

    @staticmethod
    def _envolver_texto(draw, texto: str, fuente, max_ancho: int) -> list[str]:
        """Parte `texto` en líneas que entran en max_ancho, palabra por palabra."""
        lineas: list[str] = []
        for parrafo in texto.split('\n'):
            palabras = parrafo.split()
            if not palabras:
                lineas.append('')
                continue
            actual = palabras[0]
            for palabra in palabras[1:]:
                prueba = actual + ' ' + palabra
                caja = draw.textbbox((0, 0), prueba, font=fuente)
                if caja[2] - caja[0] <= max_ancho:
                    actual = prueba
                else:
                    lineas.append(actual)
                    actual = palabra
            lineas.append(actual)
        return lineas

    def _generar_imagen_alerta(self, titulo: str, mensaje: str, fondo_ruta: Optional[str]) -> Optional[str]:
        """
        Compone la pantalla completa de la alerta. Devuelve la ruta del PNG
        generado, o None si Pillow no está disponible o algo falló — en ese
        caso el llamador cae al texto por marq (versión degradada, pero mejor
        que nada, mismo criterio de resiliencia que el resto del sistema).

        La imagen adjunta (si hay) se estira al tamaño exacto del espacio
        debajo del título: ocupa el 100% del ancho y el alto, sin recortar
        ningún borde y sin franjas de otro color alrededor. No conserva la
        proporción original de la foto (se deforma si no coincide con la
        del espacio disponible) — es la contrapartida de no perder nunca
        contenido de la imagen por un recorte. El mensaje va superpuesto con
        una placa semitransparente oscura sólo detrás de su propio bloque de
        texto, no sobre toda la imagen: así queda legible sin taparle los
        colores reales a la foto.
        """
        try:
            from PIL import Image, ImageDraw   # noqa: PLC0415 — opcional, sólo acá
        except ImportError:
            logger.warning('Pillow no disponible — la alerta se muestra con el texto superpuesto de VLC.')
            return None

        try:
            ancho, alto = self._ALERTA_ANCHO, self._ALERTA_ALTO
            margen = 160
            img = Image.new('RGB', (ancho, alto), self._ROJO_ALERTA)
            draw = ImageDraw.Draw(img)

            # Banda superior: el título DE ESTA alerta (no un rótulo fijo
            # genérico) — es lo que identifica cuál alerta es de un vistazo.
            alto_banda = 170
            draw.rectangle([(0, 0), (ancho, alto_banda)], fill=self._ROJO_ALERTA_OSCURO)
            if titulo:
                fuente_banda = self._fuente_alerta(58)
                lineas_titulo = self._envolver_texto(draw, titulo, fuente_banda, ancho - margen)[:2]
                alto_linea_banda = (draw.textbbox((0, 0), 'Ag', font=fuente_banda)[3]) * 1.25
                y_banda = (alto_banda - alto_linea_banda * len(lineas_titulo)) / 2
                for linea in lineas_titulo:
                    caja = draw.textbbox((0, 0), linea, font=fuente_banda)
                    draw.text(((ancho - (caja[2] - caja[0])) / 2, y_banda), linea, font=fuente_banda, fill=self._BLANCO)
                    y_banda += alto_linea_banda

            # Región de contenido: todo lo que queda debajo del título y por
            # encima del pie. La imagen (si hay) la llena entera sin recortar.
            y_ini = alto_banda
            y_fin = alto - 90
            alto_region = y_fin - y_ini

            if fondo_ruta and os.path.exists(fondo_ruta):
                try:
                    # Estirada al tamaño exacto de la región (ancho, alto_region):
                    # llena TODO el espacio, sin recortar ningún borde y sin
                    # dejar franjas de otro color. No conserva la proporción
                    # original — se deforma si la imagen no es 1920x(alto_region)
                    # — a cambio de ocupar el 100% del espacio siempre.
                    fondo = Image.open(fondo_ruta).convert('RGB')
                    fondo = fondo.resize((ancho, alto_region), Image.LANCZOS)
                    img.paste(fondo, (0, y_ini))
                except Exception as exc:
                    logger.warning(
                        'No se pudo componer la imagen adjunta de la alerta (%s) — se muestra sin ella.',
                        exc,
                    )

            # Mensaje: lo más grande e importante de toda la pantalla. Si no
            # entra en el espacio libre, se reduce el tamaño en vez de
            # recortarlo — nunca se pierde parte del mensaje por overflow.
            # Se centra verticalmente en la región de contenido, no pegado
            # arriba, para que quede bien tanto con imagen como sin ella.
            if mensaje:
                draw = ImageDraw.Draw(img)   # el paste de arriba invalidó el draw viejo
                tamano = 88
                while tamano > 36:
                    fuente_mensaje = self._fuente_alerta(tamano)
                    lineas = self._envolver_texto(draw, mensaje, fuente_mensaje, ancho - margen)
                    alto_linea = (draw.textbbox((0, 0), 'Ag', font=fuente_mensaje)[3]) * 1.3
                    if alto_linea * len(lineas) < alto_region - 40:
                        break
                    tamano -= 6

                y = y_ini + (alto_region - alto_linea * len(lineas)) / 2

                # Placa semitransparente oscura SÓLO detrás del bloque de
                # texto (con relleno), no sobre toda la región: así el
                # mensaje queda legible encima de cualquier imagen sin
                # taparle los colores reales al resto de la foto.
                if fondo_ruta and os.path.exists(fondo_ruta):
                    relleno = 24
                    ancho_bloque = max(
                        (draw.textbbox((0, 0), linea, font=fuente_mensaje)[2] for linea in lineas),
                        default=0,
                    )
                    placa = Image.new(
                        'RGBA',
                        (int(ancho_bloque + relleno * 2), int(alto_linea * len(lineas) + relleno * 2)),
                        (0, 0, 0, 130),
                    )
                    img.paste(
                        placa,
                        (int((ancho - placa.width) / 2), int(y - relleno)),
                        placa,
                    )

                for linea in lineas:
                    caja = draw.textbbox((0, 0), linea, font=fuente_mensaje)
                    draw.text(((ancho - (caja[2] - caja[0])) / 2, y), linea, font=fuente_mensaje, fill=self._BLANCO)
                    y += alto_linea

            # Pie institucional, chico y discreto.
            draw = ImageDraw.Draw(img)
            fuente_pie = self._fuente_alerta(28)
            pie = 'UNRaf · Sistema de Pantallas Informativas'
            caja = draw.textbbox((0, 0), pie, font=fuente_pie)
            draw.text(((ancho - (caja[2] - caja[0])) / 2, alto - 55), pie, font=fuente_pie, fill=self._BLANCO)

            ruta = os.path.join(self._media_dir, self._ALERTA_RENDER_NOMBRE)
            os.makedirs(self._media_dir, exist_ok=True)
            img.save(ruta)
            return ruta
        except Exception as exc:
            logger.error('No se pudo componer la imagen de la alerta (%s) — se usa el texto superpuesto de VLC.', exc)
            return None

    # ── Texto y cronograma como imagen ───────────────────────────────────
    _AZUL           = (11, 61, 145)    # mismo fondo que la pantalla de espera
    _AZUL_OSCURO    = (7, 40, 97)
    _TEXTO_PREFIJO  = '_texto_'
    _TEXTO_GUARDADAS = 30              # imágenes de texto que se conservan en el caché

    def _imagen_de_texto(self, texto: str, titulo: Optional[str] = None) -> Optional[str]:
        """
        PNG a pantalla completa con el texto de un contenido (o un cronograma,
        con su título en una banda arriba), o None si no se pudo armar.

        Se guarda una por texto (el nombre sale de un hash): en cada vuelta de
        la playlist se reusa la misma imagen en vez de volver a dibujarla, y un
        texto editado en el CMS da otro nombre, así que nunca se muestra uno
        viejo. Se conservan las últimas _TEXTO_GUARDADAS.

        El tamaño de letra se achica hasta que todo el texto entra: nunca se
        corta una parte. Un cronograma (con título) va alineado a la izquierda,
        como una tabla; un texto suelto, centrado.
        """
        clave = hashlib.sha1(f'v1\0{titulo or ""}\0{texto}'.encode('utf-8')).hexdigest()[:16]
        ruta = os.path.join(self._media_dir, f'{self._TEXTO_PREFIJO}{clave}.png')
        if os.path.exists(ruta):
            return ruta

        try:
            from PIL import Image, ImageDraw   # noqa: PLC0415 — opcional, sólo acá
        except ImportError:
            logger.warning('Pillow no disponible — el texto se muestra con el texto superpuesto de VLC.')
            return None

        try:
            ancho, alto = self._ALERTA_ANCHO, self._ALERTA_ALTO
            margen = 140
            img  = Image.new('RGB', (ancho, alto), self._AZUL)
            draw = ImageDraw.Draw(img)

            y_ini = 0
            if titulo:
                alto_banda = 170
                draw.rectangle([(0, 0), (ancho, alto_banda)], fill=self._AZUL_OSCURO)
                fuente_titulo = self._fuente_alerta(64)
                linea = self._envolver_texto(draw, titulo, fuente_titulo, ancho - margen)[0]
                caja = draw.textbbox((0, 0), linea, font=fuente_titulo)
                draw.text(((ancho - (caja[2] - caja[0])) / 2, (alto_banda - (caja[3] - caja[1])) / 2 - caja[1]),
                          linea, font=fuente_titulo, fill=self._BLANCO)
                y_ini = alto_banda

            alto_region = alto - y_ini - 60
            centrado = titulo is None
            tamano = 140 if centrado else 64
            while True:
                fuente = self._fuente_alerta(tamano)
                lineas = self._envolver_texto(draw, texto, fuente, ancho - 2 * margen)
                alto_linea = draw.textbbox((0, 0), 'Ag', font=fuente)[3] * 1.35
                if alto_linea * len(lineas) <= alto_region - 40 or tamano <= 28:
                    break
                tamano -= 6

            y = y_ini + 30 + max(0, (alto_region - alto_linea * len(lineas)) / 2)
            for linea in lineas:
                caja = draw.textbbox((0, 0), linea, font=fuente)
                x = (ancho - (caja[2] - caja[0])) / 2 if centrado else margen
                draw.text((x, y), linea, font=fuente, fill=self._BLANCO)
                y += alto_linea

            os.makedirs(self._media_dir, exist_ok=True)
            img.save(ruta)
            self._podar_imagenes_de_texto()
            return ruta
        except Exception as exc:
            logger.error('No se pudo dibujar el texto (%s) — se usa el texto superpuesto de VLC.', exc)
            return None

    def _podar_imagenes_de_texto(self) -> None:
        """Deja sólo las últimas imágenes de texto: cada edición de un texto genera una nueva."""
        try:
            viejas = sorted(
                (os.path.join(self._media_dir, n) for n in os.listdir(self._media_dir)
                 if n.startswith(self._TEXTO_PREFIJO) and n.endswith('.png')),
                key=os.path.getmtime,
            )
            for ruta in viejas[:-self._TEXTO_GUARDADAS]:
                os.remove(ruta)
        except OSError as exc:
            logger.warning('No se pudieron limpiar imágenes de texto viejas: %s', exc)

    def _reproducir_imagen_alerta(self, ruta: str) -> None:
        """Muestra la pantalla de alerta ya compuesta, hasta que se desactive."""
        if self._simulacion:
            logger.info('[SIM] ALERTA (imagen compuesta): %s', os.path.basename(ruta))
            self._esperar_alerta()
            return

        if self._ventana is not None:
            self._poner(self._dibujante.de_imagen(ruta))
            self._esperar_alerta()
            return

        media = self._vlc.media_new(ruta)
        media.add_option(':image-duration=-1')
        self._reproducir_media(media, es_imagen_fija=True)
        self._esperar_alerta()
        self._parar_vlc()   # al desactivarse, se limpia para volver a la playlist

    def reintentar_pantalla(self) -> bool:
        """
        Vuelve a intentar tomar la pantalla si se arrancó sin entorno gráfico.

        El servicio puede iniciar antes de que X11 termine de levantar. Sin
        esto, el reproductor quedaba en modo simulación hasta que alguien lo
        reiniciara a mano: arrancaba, no encontraba pantalla y se rendía para
        siempre. Se llama desde el ciclo principal, así que se recupera solo en
        cuanto X aparece.

        Devuelve True si a partir de ahora puede dibujar. Corre en el hilo de
        reproducción, que es también el que abre la ventana del TV.
        """
        if not self._simulacion:
            self._rehacer_ventana()
            self._abrir_ventana()
            return True
        if not _VLC_IMPORTABLE and not self._puede_usar_ventana():
            return False

        display = _buscar_display()
        if display is None:
            return False

        os.environ['DISPLAY'] = display
        cookie = _buscar_xauthority()
        if cookie:
            os.environ['XAUTHORITY'] = cookie

        try:
            if _VLC_IMPORTABLE:
                # Sin --no-osd acá tampoco — ver el comentario en __init__ sobre
                # por qué apagaba el texto de las alertas.
                aout_device = os.environ.get('SPUI_AOUT_DEVICE', '').strip()
                opciones_audio = ('--aout=alsa', f'--alsa-audio-device={aout_device}') if aout_device else ()
                self._vlc = vlc.Instance(
                    '--autoscale', '--no-video-title-show',
                    '--mouse-hide-timeout=1000', '--quiet',
                    *opciones_audio,
                )
                if self._vlc is None:
                    raise RuntimeError('vlc.Instance() devolvió None')
                self._media_player = self._vlc.media_player_new()
                self._media_player.set_fullscreen(True)
        except Exception as exc:
            if not self._puede_usar_ventana():
                logger.warning('Reintento de pantalla fallido: %s', exc)
                return False
            self._vlc = self._media_player = None
            self.problema_pantalla = f'VLC no pudo inicializarse ({exc}): no se pueden mostrar los videos.'

        self._simulacion         = False
        self.motivo_simulacion   = None
        self._firma_actual       = None     # forzar recarga: hay que dibujar todo de nuevo
        self._mostrando_fallback = False
        logger.info('Entorno gráfico disponible (DISPLAY=%s) — reproductor activo.', display)
        self._abrir_ventana()
        return True

    def esta_mostrando_alerta(self) -> bool:
        with self._lock:
            return self._alerta is not None

    def ajustar_brillo(self, fraccion: float) -> Optional[str]:
        """
        Oscurece la imagen (1.0 = normal, 0.0 = negro). Es el último recurso del
        horario energético cuando la pantalla no deja controlar su brillo
        (spui/brillo.py): no baja el consumo, pero anda con cualquier pantalla.
        Lo que está en pantalla se vuelve a cargar para que tome el brillo nuevo.
        """
        nuevo = max(0.0, min(1.0, float(fraccion)))
        if abs(nuevo - self._brillo_sw) < 0.005:
            return None
        self._brillo_sw = nuevo
        if self._ventana is not None and not self._video_activo:
            # El velo de la ventana lo pone el hilo de reproducción en su
            # próxima espera (_atender_ventana), sin cortar lo que se ve.
            logger.info('Brillo por software: %d%%.', round(nuevo * 100))
            return None
        logger.info('Brillo por software (VLC): %d%%.', round(nuevo * 100))
        self.forzar_recarga()
        return None

    def forzar_recarga(self) -> None:
        """
        Hace que el próximo ciclo vuelva a cargar el contenido aunque no haya
        cambiado. Se usa al restablecer la señal HDMI tras un apagado por
        horario (xrandr --auto): la salida se recrea y no hay garantía de que
        la ventana de VLC siga a pantalla completa.
        """
        self._firma_actual = None
        self._mostrando_fallback = False
        self._interrumpido.set()

    def en_negro(self) -> None:
        """Fuera de horario: no se reproduce nada (lo llama el hilo de reproducción)."""
        self._parar_vlc()
        self._video_activo = False
        if self._ventana is not None:
            self._ventana.cubierta(False, redibujar=False)
            self._ventana.negro()
        self._firma_actual = None
        self._momento_actual = ''

    def detener(self) -> None:
        self._stop.set()
        self._parar_vlc()
        self._detener_sonido()

    # ── Reproducción por tipo ──────────────────────────────────────────────

    def _reproducir_item(self, item: dict, sync_client, duracion: int) -> None:
        """
        Reproduce un ítem.

        `duracion` ya viene resuelta por _resolver_duracion: o un entero
        positivo de segundos, o None si el contenido es permanente.
        """
        self._mostrando_fallback = False

        contenido = item.get('contenido') or {}
        tipo      = contenido.get('tipo') or ''

        # Un tipo que este cliente no conoce (por ejemplo 'youtube', que el CMS
        # dejó de tener el 28/10/2026) se saltea en el acto, sin anotarlo como
        # "Reproduciendo" ni esperar su duración: no hay nada que mostrar.
        if tipo not in self._TIPOS_CONOCIDOS:
            if tipo not in self._tipos_avisados:
                self._tipos_avisados.add(tipo)
                logger.warning('Tipo de contenido desconocido (%s): se saltea.', tipo or 'vacío')
            return

        # %s y no %d: con un contenido permanente la duración es None, y %d
        # revienta el formateo del log (lo que tiraba el proceso entero).
        if duracion is None:
            cuanto = 'permanente'
        elif tipo == 'video' and duracion >= self._TOPE_VIDEO_SEG:
            cuanto = 'hasta que termine'   # el tope no es una duración real
        else:
            cuanto = f'{duracion}s'
        logger.info('Reproduciendo [%s] "%s" (%s)', tipo, contenido.get('titulo') or '', cuanto)

        # Todo menos el video, con su plantilla y su tema (spui/tv.py).
        if _tv is not None and _tv.para_mostrar(contenido):
            local = None
            if tipo in ('imagen', 'qr'):
                url_descarga = contenido.get('url_descarga') or ''
                local = self._resolver_local(url_descarga, contenido, sync_client)
                if not local:
                    self._archivo_no_disponible(contenido, url_descarga)
                    return
            self._mostrar_tv(contenido, local, duracion)
            return

        if tipo == 'texto':
            # contenido_texto es nullable en el CMS: un texto sin cuerpo llega
            # como null, y el default de .get() no lo cubre.
            self._reproducir_texto(contenido.get('contenido_texto') or '', duracion)

        elif tipo in ('imagen', 'video', 'qr'):
            # url_descarga es la URL completa: http://servidor/api/spui/media/filename.ext
            # Es nullable: un contenido sin archivo cargado la manda en null.
            url_descarga = contenido.get('url_descarga') or ''
            local = self._resolver_local(url_descarga, contenido, sync_client)
            if local:
                if tipo == 'video':
                    self._reproducir_video(local, duracion)
                else:
                    self._reproducir_imagen(local, duracion)
            else:
                self._archivo_no_disponible(contenido, url_descarga)

        elif tipo == 'cronograma':
            # El CMS ya filtró los items por el día de hoy y los ordenó por hora
            # (ver SyncController::serializeItem). Acá sólo se formatean.
            self._reproducir_cronograma(
                contenido.get('titulo', ''),
                contenido.get('cronograma_items') or [],
                duracion,
            )

        else:
            logger.warning('Tipo desconocido: %s', tipo)
            self._esperar(duracion)

    def _archivo_no_disponible(self, contenido: dict, url_descarga: str) -> None:
        """
        El archivo no está en el caché y no se pudo descargar. No se espera
        indefinidamente por algo que no se puede mostrar: se deja la pantalla
        de espera y se reintenta en el próximo ciclo, cuando el prefetch quizá
        ya lo haya traído.
        """
        logger.warning(
            'Archivo no disponible: %s — se muestra la pantalla de espera.',
            url_descarga or '(sin archivo)',
        )
        self.problema_pantalla = (
            f'No se pudo obtener el archivo de "{contenido.get("titulo") or "un contenido"}". '
            'Se está mostrando la pantalla de espera.'
        )
        self._mostrando_fallback = False   # forzar que se dibuje
        self.mostrar_fallback()
        # La firma se invalida para reintentar el contenido real luego.
        self._firma_actual = None

    # ── El TV: plantilla, tema y páginas (noviembre 2026) ─────────────────

    # Láminas dibujadas que se guardan (un cronograma de 4 páginas son ~30 MB).
    _LAMINAS_GUARDADAS = 4

    def _lamina(self, contenido: dict, archivo: Optional[str] = None):
        """
        La lámina del contenido a esta hora. Se dibuja una sola vez por
        momento (_momento_tv: día, tema y, en un cronograma, minuto): en la
        próxima vuelta de la playlist se reusa.
        """
        # La hora en vivo sólo con la ventana del TV, que la mantiene al día
        # cada minuto: por VLC quedaría congelada en la hora en que se dibujó.
        con_hora = self._ventana is not None
        clave = f'{_tv.firma(contenido)}|{self._momento_tv(contenido)}|{archivo or ""}|{con_hora}'
        lamina = self._laminas.get(clave)
        if lamina is None:
            lamina = self._tomar_precarga(contenido, archivo)
            if lamina is not None:
                lamina.clave = clave
                self._laminas[clave] = lamina
        if lamina is None:
            inicio = time.monotonic()
            lamina = self._dibujante.lamina(contenido, self._ahora(), self._lugar, self._horario_tema, archivo,
                                            actualizado=self._actualizado_viejo(), con_hora=con_hora)
            lamina.clave = clave
            logger.debug('Lámina de "%s" dibujada en %.2f s (%d página/s).',
                         contenido.get('titulo') or '', time.monotonic() - inicio, lamina.cantidad)
            self._laminas[clave] = lamina
            while len(self._laminas) > self._LAMINAS_GUARDADAS:
                self._laminas.pop(next(iter(self._laminas)))
        return lamina

    # Hasta cuánto puede diferir la hora para la que se dibujó de antemano. Si
    # el video se atrasa más, se dibuja de nuevo y se ve negro un instante.
    _PRECARGA_TOLERANCIA_SEG = 90

    def _precargar_siguiente(self, item: dict, sync_client, duracion: Optional[int]) -> None:
        """
        Antes de un video, deja dibujado lo que sigue, para la hora en que va a
        terminar. Al terminar, VLC queda en negro: si recién ahí se dibujaba
        (un cronograma tarda un rato en la Pi), se veía negro todo ese tiempo
        (03/11/2026). Se hace antes de arrancar el video porque ahí el dibujo
        no le quita procesador, y mientras tanto sigue a la vista lo de antes.
        """
        self._precarga = None
        contenido = item.get('contenido') or {}
        if (self._ventana is None or _tv is None or not _tv.para_mostrar(contenido)
                or duracion is None or duracion >= self._TOPE_VIDEO_SEG):
            return
        try:
            archivo = None
            if contenido.get('tipo') in ('imagen', 'qr'):
                archivo = self._resolver_local(contenido.get('url_descarga') or '', contenido, sync_client)
                if not archivo:
                    return
            cuando = self._ahora() + timedelta(seconds=duracion)
            lamina = self._dibujante.lamina(contenido, cuando, self._lugar, self._horario_tema, archivo,
                                            actualizado=self._actualizado_viejo(), con_hora=True)
            self._ventana.preparar(lamina)
            self._precarga = {'firma': _tv.firma(contenido), 'archivo': archivo, 'cuando': cuando, 'lamina': lamina}
        except Exception as exc:   # se dibuja al terminar el video, como antes
            logger.warning('No se pudo preparar el contenido que sigue al video: %s', exc)

    def _tomar_precarga(self, contenido: dict, archivo: Optional[str]):
        """La lámina preparada antes del video, si es de este contenido y todavía vale."""
        previa, self._precarga = getattr(self, '_precarga', None), None
        if previa is None or previa['firma'] != _tv.firma(contenido) or previa['archivo'] != archivo:
            return None
        ahora = self._ahora()
        tema = (contenido.get('presentacion') or {}).get('tema') or 'oscuro'
        if (abs((ahora - previa['cuando']).total_seconds()) > self._PRECARGA_TOLERANCIA_SEG
                or ahora.date() != previa['cuando'].date()
                or _tv.tema_efectivo(tema, ahora, self._horario_tema) != _tv.tema_efectivo(tema, previa['cuando'], self._horario_tema)):
            return None
        return previa['lamina']

    def _mostrar_tv(self, contenido: dict, archivo: Optional[str], duracion: Optional[int]) -> None:
        """Texto, imagen, QR o cronograma, con su plantilla y su tema."""
        if self._simulacion:
            # Se dibuja igual: así un dato que llega mal se ve también en la PC.
            lamina = self._lamina(contenido, archivo)
            logger.info('[SIM] %s "%s": %d página/s', contenido.get('tipo'), contenido.get('titulo') or '', lamina.cantidad)
            self._esperar_simulado(duracion)
            return

        if contenido.get('tipo') == 'cronograma':
            self._mostrar_cronograma(contenido, duracion)
            return

        self._poner(self._lamina(contenido, archivo))
        self._momento_actual = self._momento_tv(contenido)
        # Permanente: queda en pantalla. Si cambia el día o el tema, la
        # próxima vuelta lo nota (reproducir_playlist) y lo vuelve a dibujar.
        if duracion is not None:
            self._esperar(duracion)

    def _mostrar_cronograma(self, contenido: dict, duracion: Optional[int]) -> None:
        """
        Cada página queda sus segundos y se desliza a la izquierda mientras
        entra la siguiente. En una rotación se pasan todas una vez (por eso en
        el CMS su duración dice "Según sus páginas"); solo en la playlist,
        siguen girando. Al volver a la primera se dibuja de nuevo: lo que ya
        terminó deja de ocupar lugar y lo que empezó pasa a "en curso".
        """
        lamina, i = self._lamina(contenido), 0
        self._poner(lamina)
        while True:
            self._esperar(lamina.segundos)
            if self._cortado():
                return
            if i + 1 < lamina.cantidad:
                nueva, j = lamina, i + 1
            elif duracion is not None:
                return   # una vuelta por las páginas, y sigue la playlist
            else:
                nueva, j = self._lamina(contenido), 0
            if nueva is lamina and j == i:
                continue   # una sola página y nada cambió
            if lamina.cantidad == 1 and nueva.cantidad == 1:
                self._poner(nueva)   # una sola página: se reemplaza, no se desliza
            else:
                self._deslizar(lamina, i, nueva, j)
            lamina, i = nueva, j

    def _poner(self, lamina, pagina: int = 0) -> None:
        """Muestra una lámina: en la ventana del TV o, si no hay, por VLC como imagen."""
        if self._ventana is not None:
            # Si había un video, la ventana de VLC queda encima: se saca
            # recién ahora, con lo nuevo listo, para que no haya negro. Sin
            # redibujar: reaparecería lo de antes del video. Se pinta antes de
            # sacarla y otra vez después, porque lo que estaba tapado se pierde.
            self._ventana.preparar(lamina)
            if self._video_activo:
                self._video_activo = False
                self._ventana.cubierta(False, redibujar=False)
                self._ventana.mostrar(lamina, pagina)
                self._parar_vlc()
            self._ventana.mostrar(lamina, pagina)
            return
        self._reproducir_imagen(self._lamina_png(lamina, pagina), None)

    def _deslizar(self, sale, i_sale: int, entra, i_entra: int) -> None:
        if self._ventana is not None and not self._video_activo:
            self._ventana.deslizar(sale, i_sale, entra, i_entra, self._cortado)
        else:
            self._poner(entra, i_entra)   # por VLC: de una página a la otra, sin animación

    def _lamina_png(self, lamina, pagina: int) -> str:
        """La página como PNG en el caché, para mostrarla por VLC (sin la ventana del TV)."""
        nombre = hashlib.sha1(lamina.clave.encode('utf-8')).hexdigest()[:12]
        ruta = os.path.join(self._media_dir, f'{self._TEXTO_PREFIJO}tv_{nombre}_{pagina}.png')
        if not os.path.exists(ruta):
            os.makedirs(self._media_dir, exist_ok=True)
            lamina.plana(pagina).save(ruta)
            self._podar_imagenes_de_texto()
        return ruta

    def _soltar_ventana(self) -> None:
        """VLC no llegó a mostrar nada: la ventana del TV vuelve a estar a la vista."""
        if self._ventana is not None and self._video_activo:
            self._video_activo = False
            self._parar_vlc()
            self._ventana.cubierta(False)

    def _ahora(self) -> datetime:
        reloj = getattr(self, '_reloj', None)
        return reloj.ahora() if reloj is not None else datetime.now()

    # Tras cuánto sin sincronizar el cronograma avisa de cuándo es lo que muestra.
    _VIEJO_TRAS = timedelta(hours=24)

    def _actualizado_viejo(self) -> Optional[datetime]:
        """
        Cuándo se bajó del CMS lo que se está mostrando, si fue hace más de
        24 h (si no, None). Con la hora todavía dudosa no se dice nada: no se
        sabe cuánto pasó.
        """
        actualizado = getattr(self, '_actualizado', None)
        reloj = getattr(self, '_reloj', None)
        if actualizado is None or (reloj is not None and not reloj.confiable()):
            return None
        return actualizado if self._ahora() - actualizado > self._VIEJO_TRAS else None

    def _cortado(self) -> bool:
        return self._tiene_alerta() or self._stop.is_set() or self._interrumpido.is_set()

    def _reproducir_cronograma(self, titulo: str, items: list[dict], duracion: Optional[int]) -> None:
        """
        Renderiza un cronograma como texto tabulado (sólo sin Pillow).

        items llega ya filtrado por día y ordenado por hora desde el CMS; cada
        entrada tiene nombre, aula, hora_inicio y hora_fin. Una lista vacía
        significa que hoy no hay actividades: se informa en vez de dejar la
        pantalla en blanco.
        """
        if not items:
            self._reproducir_texto('Sin actividades programadas para hoy.', duracion, titulo=titulo)
            return

        lineas = []
        for it in items:
            horario = f"{it.get('hora_inicio', '')} a {it.get('hora_fin', '')}"
            aula    = it.get('aula') or ''
            nombre  = it.get('nombre', '')
            lineas.append(f"{horario} · {nombre}" + (f" · {aula}" if aula else ''))

        self._reproducir_texto('\n'.join(lineas), duracion, titulo=titulo)

    def _resolver_local(self, url_descarga: str, contenido: dict, sync_client) -> Optional[str]:
        """
        Devuelve la ruta local del archivo multimedia.
        url_descarga es la URL completa devuelta por el API (url_descarga).
        Extrae el filename de la URL para calcular la ruta local.
        """
        if not url_descarga:
            return None
        nombre = url_descarga.rstrip('/').split('/')[-1]
        if sync_client is None:
            # Sin cliente (uso directo del Player, pruebas): sólo el caché.
            local = os.path.join(self._media_dir, nombre)
            if os.path.exists(local):
                return local
            logger.warning('Archivo no cacheado y sin red: %s', nombre)
            return None
        # descargar_media primero verifica el caché (hash incluido) y sólo baja
        # el archivo si falta o no coincide: así un archivo alterado o a medias
        # nunca se reproduce, haya red o no.
        try:
            with self._sin_contar_traba():
                return sync_client.descargar_media(url_descarga, contenido.get('hash_archivo'))
        except Exception as exc:
            logger.error('No hay una copia válida de %s (%s): se saltea.', nombre, exc)
            return None

    # ── VLC wrappers ──────────────────────────────────────────────────────

    def _reproducir_media(self, media, es_imagen_fija: bool = False) -> bool:
        """
        Pone un medio en pantalla completa y arranca la reproducción. Devuelve
        True si llegó a mostrarse. Si no, quien llama pasa al contenido
        siguiente sin esperar su duración: antes la pantalla quedaba trabada
        todo ese tiempo (pasó con un link de YouTube, 28/10/2026).

        El fullscreen se vuelve a pedir en CADA medio a propósito: VLC lo
        asocia a la ventana de salida de vídeo, y esa ventana se recrea al
        cambiar de contenido, así que el estado no siempre sobrevive. Pedirlo
        una sola vez al inicializar alcanzaba para el primer archivo y después
        el resto salía en ventana.

        `es_imagen_fija` cambia cómo se juzga el estado State.Ended: en una
        imagen es normal y el fotograma queda visible; en un vídeo significa
        que se cortó. Ver el detalle en la comprobación de estado, más abajo.
        """
        # Brillo por software (pantallas sin DDC/CI ni backlight, ver
        # spui/brillo.py): el filtro adjust va en el medio, ANTES de reproducir.
        # Una imagen fija se decodifica una sola vez; cambiar el filtro con el
        # fotograma ya en pantalla no la oscurecería.
        if self._brillo_sw < 0.995:
            media.add_option(':video-filter=adjust')
            media.add_option(f':brightness={self._brillo_sw:.2f}')

        if self._ventana is not None:
            self._ventana.cubierta(True)
            self._video_activo = True
        self._media_player.set_media(media)
        self._volumen_aplicado = None
        self._aplicar_volumen()

        # play() devuelve -1 si no pudo arrancar. Ignorar ese valor era la razón
        # de que el log dijera "Reproduciendo" con la pantalla en negro.
        if self._media_player.play() == -1:
            self.problema_pantalla = (
                'VLC no pudo iniciar la reproducción. Revisá que la Raspberry tenga '
                'entorno gráfico y que el archivo sea reproducible.'
            )
            logger.error('%s', self.problema_pantalla)
            return False

        # Dentro de la ventana del TV ya ocupa toda la pantalla: pedirle
        # pantalla completa a VLC lo sacaría de ahí.
        if not self._incrustado:
            try:
                self._media_player.set_fullscreen(True)
            except Exception as exc:
                logger.warning('No se pudo forzar pantalla completa: %s', exc)

        # Confirmar que efectivamente está dibujando. VLC tarda un instante en
        # abrir la salida de vídeo, así que se le da un margen antes de juzgar.
        estado_ok = False
        for _ in range(20):                      # hasta ~2 segundos
            if self._stop.is_set():
                return False
            estado = self._media_player.get_state()
            if estado == vlc.State.Playing:
                estado_ok = True
                self._volumen_aplicado = None
                self._aplicar_volumen()
                break
            if estado == vlc.State.Error:
                break
            if estado == vlc.State.Ended:
                # Con una imagen fija, VLC llega a Ended en cuanto termina de
                # decodificarla: no hay flujo que seguir reproduciendo. El
                # fotograma QUEDA en pantalla, así que esto no es un fallo.
                #
                # Tratarlo como error dejaba la pantalla sin contenido y
                # reportaba "puede estar en negro" cuando la imagen se veía
                # perfecto. Aparecía sobre todo al reiniciar el reproductor con
                # una única imagen permanente programada, porque ahí VLC llega a
                # Ended antes de que este bucle alcance a ver Playing.
                estado_ok = es_imagen_fija
                break
            time.sleep(0.1)

        if not estado_ok:
            self.problema_pantalla = (
                f'El contenido no llegó a mostrarse en pantalla (estado de VLC: '
                f'{self._media_player.get_state()}). La pantalla puede estar en negro.'
            )
            logger.error('%s', self.problema_pantalla)
            return False

        if self._incrustado:
            self.problema_pantalla = None
            return True

        # Reproduce bien: se comprueba el fullscreen. Si el gestor de ventanas
        # ignora el pedido, el contenido se ve enmarcado — algo que sólo se nota
        # mirando la pantalla en persona, así que se informa al panel.
        try:
            if not self._media_player.get_fullscreen():
                self.problema_pantalla = (
                    'El contenido se está viendo en una ventana en lugar de ocupar toda la '
                    'pantalla. Falta configurar Openbox para que no le ponga marco a VLC '
                    '(ver docs/09_instalacion_raspberry.md §8.5).'
                )
                logger.warning('%s', self.problema_pantalla)
            else:
                self.problema_pantalla = None
        except Exception as exc:
            logger.warning('No se pudo verificar el estado de pantalla completa: %s', exc)
        return True

    def _reproducir_imagen(self, path: str, duracion: Optional[int]) -> None:
        """duracion=None → la imagen queda en pantalla hasta que algo la reemplace."""
        if self._simulacion:
            logger.info('[SIM] imagen: %s%s', os.path.basename(path),
                        ' (permanente)' if duracion is None else f' ({duracion}s)')
            self._esperar_simulado(duracion)
            return

        media = self._vlc.media_new(path)
        # -1 = VLC deja la imagen indefinidamente; el tiempo lo controlamos
        # nosotros con _esperar(), no VLC.
        media.add_option(':image-duration=-1')
        if not self._reproducir_media(media, es_imagen_fija=True):
            return

        # Sin duración no hay nada que esperar: la imagen ya está en pantalla y
        # ahí se queda. Tampoco se llama a _parar_vlc(): borrar el medio dejaría
        # la pantalla en negro, que es justo lo que hay que evitar.
        if duracion is not None:
            self._esperar(duracion)

    def _reproducir_video(self, path: str, duracion: Optional[int]) -> None:
        if self._simulacion:
            logger.info('[SIM] video: %s', os.path.basename(path))
            self._esperar_simulado(duracion)
            return
        if self._vlc is None:
            # Hay ventana del TV pero no VLC (ver __init__): el video se saltea.
            logger.warning('Video salteado: VLC no está disponible (%s).', os.path.basename(path))
            return

        media = self._vlc.media_new(path)
        # Un video permanente se repite en bucle en vez de quedarse en el último
        # fotograma congelado.
        if duracion is None:
            media.add_option(':input-repeat=65535')

        if not self._reproducir_media(media):
            self._soltar_ventana()
            return

        if duracion is not None:
            self._esperar_fin_video(duracion)

    def _esperar_fin_video(self, maximo: int) -> None:
        """
        Espera a que el video termine. Antes se esperaba la duración a reloj:
        un video que tardaba un segundo en arrancar se cortaba un segundo antes
        del final, y uno sin duración cargada se cortaba a los 10 s.

        Corta antes si llega una alerta o se detiene el cliente, igual que
        _esperar(). `maximo` (la duración del archivo) es la red de seguridad
        si VLC nunca informa el final.
        """
        fin = time.monotonic() + maximo + self._MARGEN_FIN_VIDEO_SEG
        while time.monotonic() < fin:
            if self._tiene_alerta() or self._stop.is_set() or self._interrumpido.is_set():
                return
            estado = self._media_player.get_state()
            if estado in (vlc.State.Ended, vlc.State.Error, vlc.State.Stopped):
                return
            self._atender_ventana()
            time.sleep(0.25)

    def _reproducir_texto(
        self,
        texto: Optional[str],
        duracion: Optional[int],
        es_alerta: bool = False,
        fondo_ruta: Optional[str] = None,
        fondo_tipo: Optional[str] = None,
        titulo: Optional[str] = None,
    ) -> None:
        """
        Muestra texto en pantalla, opcionalmente superpuesto sobre una imagen o
        video de fondo (fondo_ruta/fondo_tipo — hoy sólo lo usa mostrar_alerta,
        para el contenido multimedia adjunto a una alerta).

        Un contenido de texto o un cronograma se dibujan como UNA imagen
        (_imagen_de_texto) y se muestran por el camino de imagen fija, el mismo
        que ya usan la pantalla de espera y la alerta. Antes iban con el filtro
        marq de VLC sobre blank://, y en la Pi no se veía nada: la pantalla
        quedaba en negro durante todo el turno del texto. El marq queda sólo
        como reserva si Pillow no está.

        duracion=None significa "sin límite", y se resuelve distinto según el caso:
          - alerta: se queda hasta que la desactiven (bucle vigilando el estado).
          - contenido permanente: se deja en pantalla y se vuelve enseguida, para
            no bloquear el ciclo de sync.
        """
        texto = texto or ''
        label = 'ALERTA' if es_alerta else 'TEXTO'

        if self._simulacion:
            extra = f' (fondo: {os.path.basename(fondo_ruta)})' if fondo_ruta else ''
            logger.info('[SIM] %s: %s%s', label, texto[:120], extra)
            if es_alerta and duracion is None:
                self._esperar_alerta()
            else:
                self._esperar_simulado(duracion)
            return

        if not es_alerta and not fondo_ruta:
            imagen = self._imagen_de_texto(texto, titulo)
            if imagen:
                self._reproducir_imagen(imagen, duracion)
                return
        if titulo:
            texto = f'{titulo}\n\n{texto}'

        if fondo_ruta:
            media = self._vlc.media_new(fondo_ruta)
            # Mismo criterio que _reproducir_imagen/_reproducir_video: la
            # imagen se deja fija (el tiempo lo controla self._esperar_alerta,
            # no VLC) y el video se repite en loop mientras dure la alerta.
            if fondo_tipo == 'video':
                media.add_option(':input-repeat=65535')
            else:
                media.add_option(':image-duration=-1')
        else:
            # blank:// NO es infinito por default: sin esta opción, VLC
            # termina el "clip" en un par de segundos y pasa a State.Ended,
            # que _reproducir_media() trata como error real (es_imagen_fija
            # queda en False acá abajo) — la alerta de texto puro quedaba sin
            # mostrar nada. Mismo fix que ya usa el video en loop: repetir en
            # vez de dejar que termine.
            media = self._vlc.media_new('blank://')
            media.add_option(':input-repeat=65535')

        media.add_option(':sub-filter=marq')
        media.add_option(f':marq-marquee={texto}')
        media.add_option(':marq-position=8')   # centro
        media.add_option(':marq-size=48')
        if es_alerta:
            media.add_option(':marq-color=0xFF0000')

        self._reproducir_media(media, es_imagen_fija=bool(fondo_ruta) and fondo_tipo != 'video')

        if duracion is not None:
            self._esperar(duracion)
        elif es_alerta:
            # La alerta sí bloquea: tiene que verse hasta que la den de baja.
            self._esperar_alerta()
            self._parar_vlc()   # al desactivarse, se limpia para volver a la playlist
        # Texto permanente: queda en pantalla, sin esperar ni borrar.

    # ── Utilidades ────────────────────────────────────────────────────────

    def _esperar(self, segundos: Optional[float]) -> None:
        """
        Espera N segundos en incrementos de 0.5s revisando alertas y stop.

        Acepta None como red de seguridad: la duración ya viene normalizada
        desde _resolver_duracion, pero éste es el punto donde un None terminaba
        matando el proceso ('float + NoneType'), así que no se vuelve a confiar
        en que el llamador siempre haga lo correcto.
        """
        if segundos is None:
            segundos = self._DURACION_POR_DEFECTO

        deadline = time.monotonic() + segundos
        while time.monotonic() < deadline:
            if self._tiene_alerta() or self._stop.is_set() or self._interrumpido.is_set():
                return
            self._atender_ventana()
            time.sleep(0.2)

    def atender(self) -> None:
        """Lo llama el hilo de reproducción mientras espera con algo fijo en pantalla."""
        self._atender_ventana()

    def _latir(self) -> None:
        """La reproducción sigue avanzando (spui/trabas.py)."""
        vigia = getattr(self, '_vigia', None)
        if vigia is not None:
            vigia.latir()

    def _sin_contar_traba(self):
        """Una descarga puede tardar minutos con una red lenta: no es una traba."""
        vigia = getattr(self, '_vigia', None)
        return vigia.pausa() if vigia is not None else nullcontext()

    def _atender_ventana(self) -> None:
        """Mientras se espera: el volumen, avisos de la ventana del TV y el brillo por software."""
        # Todas las esperas pasan por acá, cada 0,2 a 0,3 s: es el latido.
        self._latir()
        self._aplicar_volumen()
        ventana = getattr(self, '_ventana', None)
        if ventana is None:
            return
        if getattr(self, '_reabrir_ventana', False) or ventana.cambio_la_pantalla():
            self._reabrir_ventana = True
            self._rehacer_ventana()
            return
        try:
            ventana.brillo(self._brillo_sw)
            ventana.hora(self._ahora().strftime('%H:%M'))
            ventana.atender()
        except Exception as exc:
            logger.warning('Error atendiendo la ventana del TV: %s', exc)

    def _esperar_alerta(self) -> None:
        """
        Mantiene la alerta en pantalla hasta que se desactive o se apague el
        cliente, y repite el sonido en cuanto termina de reproducirse (más la
        pausa de SPUI_ALERTA_SONIDO_INTERVALO_SEG, que ahora es el tiempo de
        espera DESPUÉS de terminar, no un intervalo de reloj fijo) — un
        sonido de 1 segundo se repite cada 1 segundo (+ pausa), no cada 20,
        que era el default viejo de esta constante mal aprovechado como
        intervalo absoluto.

        El sonido va DENTRO de este mismo bucle a propósito, y no en un hilo
        o timer aparte: así queda estructuralmente atado a la misma condición
        (self._tiene_alerta()) que decide si la alerta sigue viva. Un timer
        separado podría sobrevivir a la desactivación si algo fallaba al
        cancelarlo — acá no hay nada que cancelar, en cuanto el bucle termina
        no hay más repeticiones posibles.

        El archivo a reproducir se resuelve una sola vez (puede implicar una
        descarga) y se reutiliza en cada repetición, no se vuelve a resolver
        cada vez.
        """
        ruta_sonido: Optional[str] = None
        sonido_resuelto = False
        sonando = False        # True mientras la repetición actual sigue en curso
        fin_pausa = 0.0        # monotonic; 0 = sin pausa pendiente

        # Mientras siga vigente ESTA alerta: si se desactiva o llega otra
        # distinta, se sale y el hilo de reproducción muestra lo que toque.
        mostrada = self._alerta_actual()
        while mostrada is not None and self._alerta_actual() is mostrada and not self._stop.is_set():
            if config.ALERTA_SONIDO_ACTIVO:
                terminado = not sonando
                if sonando:
                    reproductor = self._sonido_player()
                    estado = reproductor.get_state() if reproductor else None
                    terminado = estado is None or estado in (
                        vlc.State.Ended, vlc.State.Stopped, vlc.State.Error, vlc.State.NothingSpecial,
                    )
                    if terminado:
                        sonando = False
                        fin_pausa = time.monotonic() + config.ALERTA_SONIDO_PAUSA_SEG

                if terminado and time.monotonic() >= fin_pausa:
                    if not sonido_resuelto:
                        alerta_actual   = self._alerta_actual()
                        ruta_sonido     = self._resolver_sonido(alerta_actual) if alerta_actual else None
                        sonido_resuelto = True
                    self._reproducir_sonido(ruta_sonido)
                    sonando = ruta_sonido is not None
            self._atender_ventana()
            time.sleep(0.3)

    def _esperar_simulado(self, duracion: Optional[int]) -> None:
        """
        Espera acotada para el modo simulación (sin pantalla).

        Un contenido permanente no puede bloquear el hilo para siempre cuando no
        hay nada que mostrar: se espera un instante y se sigue, así el ciclo de
        sync continúa y el equipo mantiene su heartbeat. Además evita el
        min(None, 3), que reventaba con los contenidos permanentes.
        """
        if duracion is None:
            self._esperar(self._MAX_SIM_WAIT)
        else:
            self._esperar(min(duracion, self._MAX_SIM_WAIT))

    def _tiene_alerta(self) -> bool:
        with self._lock:
            return self._alerta is not None

    def _alerta_actual(self) -> Optional[dict]:
        with self._lock:
            return self._alerta

    def _parar_vlc(self) -> None:
        if not self._simulacion and self._media_player:
            try:
                self._media_player.stop()
            except Exception:
                pass

    # ── Sonido de alerta ─────────────────────────────────────────────────

    _TONO_ALERTA_NOMBRE = '_alerta_tono_default.wav'

    def _resolver_sonido(self, alerta: dict) -> Optional[str]:
        """
        Ruta local del sonido a reproducir para esta alerta: el personalizado
        del CMS si se puede conseguir, si no el tono generado localmente.

        Nunca devuelve None salvo que ni siquiera se pueda generar el tono por
        defecto (por ejemplo, sin espacio en disco) — es la única forma de que
        una alerta quede sin sonido cuando se espera escuchar algo.
        """
        url = alerta.get('sonido_url')

        if url:
            if self._sync_client is not None:
                try:
                    with self._sin_contar_traba():
                        return self._sync_client.descargar_media(url, alerta.get('sonido_hash'))
                except Exception as exc:
                    logger.warning(
                        'No se pudo obtener el sonido de alerta personalizado (%s) — se usa el tono por defecto.',
                        exc,
                    )
            else:
                # Sin cliente de sync (uso directo del Player) se prueba el
                # caché local por si ya se había descargado en otra corrida.
                nombre = url.rstrip('/').split('/')[-1]
                local  = os.path.join(self._media_dir, nombre)
                if os.path.exists(local):
                    return local
                logger.warning('Sonido de alerta personalizado no cacheado y sin cliente de sync — se usa el tono por defecto.')

        return self._tono_alerta_default()

    def _tono_alerta_default(self) -> Optional[str]:
        """
        Tono de alerta genérico: dos frecuencias tipo "beep-beep", ~0.9s.

        Se genera una sola vez con el módulo estándar 'wave' (sin bundlear
        ningún binario ni depender de red) y se cachea en media_dir. Es lo que
        garantiza que el reproductor JAMÁS quede mudo en una emergencia,
        incluso sin sonido personalizado configurado y sin conexión al CMS.
        """
        ruta = os.path.join(self._media_dir, self._TONO_ALERTA_NOMBRE)
        if os.path.exists(ruta):
            return ruta

        try:
            os.makedirs(self._media_dir, exist_ok=True)
            framerate = 22050
            with wave.open(ruta, 'wb') as wf:
                wf.setnchannels(1)
                wf.setsampwidth(2)
                wf.setframerate(framerate)
                # (frecuencia Hz, duración s); frecuencia 0 = silencio (pausa entre beeps).
                for frecuencia, duracion in ((880, 0.35), (0, 0.12), (660, 0.35)):
                    n_muestras = int(framerate * duracion)
                    for i in range(n_muestras):
                        if frecuencia == 0:
                            muestra = 0
                        else:
                            muestra = int(32767 * 0.5 * math.sin(2 * math.pi * frecuencia * i / framerate))
                        wf.writeframesraw(struct.pack('<h', muestra))
            logger.info('Tono de alerta por defecto generado en %s', ruta)
            return ruta
        except Exception as exc:
            logger.error('No se pudo generar el tono de alerta por defecto (%s) — la alerta quedará sin sonido.', exc)
            return None

    def _sonido_player(self) -> Optional['vlc.MediaPlayer']:
        """
        Reproductor de audio dedicado a la alerta (una sola vez, reutilizado
        en cada repetición). Separado del que dibuja el texto para no
        interferir con el marquee.
        """
        if self._simulacion or self._vlc is None:
            return None
        if self._audio_player is None:
            try:
                self._audio_player = self._vlc.media_player_new()
            except Exception as exc:
                logger.warning('No se pudo crear el reproductor de audio de alerta: %s', exc)
                return None
        return self._audio_player

    def _reproducir_sonido(self, ruta: Optional[str]) -> None:
        if not ruta or not config.ALERTA_SONIDO_ACTIVO:
            return

        if self._simulacion:
            logger.info('[SIM] sonido de alerta: %s', os.path.basename(ruta))
            return

        reproductor = self._sonido_player()
        if reproductor is None:
            logger.warning('Sonido de alerta: no hay reproductor de audio disponible (ver warning anterior).')
            return

        try:
            media = self._vlc.media_new(ruta)
            reproductor.set_media(media)
            # El de alertas de la pantalla (fijar_audio), o SPUI_ALERTA_SONIDO_VOLUMEN
            # si el CMS no lo mandó. Se fuerza en cada repetición: una emergencia no
            # depende de en qué volumen haya quedado el equipo.
            volumen = getattr(self, '_volumen_alertas', config.ALERTA_SONIDO_VOLUMEN)
            reproductor.audio_set_volume(volumen)
            self._volumen_sonido_aplicado = None
            # play() devuelve -1 si no pudo arrancar — sin este chequeo (mismo
            # caso que ya cubre _reproducir_media() para lo visual) el sonido
            # podía fallar en silencio: ni error en el log ni audio en el
            # parlante, sin ninguna pista de por qué.
            if reproductor.play() == -1:
                logger.warning('Sonido de alerta: VLC no pudo iniciar la reproducción de %s.', os.path.basename(ruta))
                return
            logger.info(
                'Sonido de alerta reproduciendo: %s (volumen: %d %%).',
                os.path.basename(ruta), volumen,
            )
        except Exception as exc:
            logger.warning('No se pudo reproducir el sonido de alerta: %s', exc)

    def _detener_sonido(self) -> None:
        if self._audio_player is not None:
            try:
                self._audio_player.stop()
            except Exception:
                pass
