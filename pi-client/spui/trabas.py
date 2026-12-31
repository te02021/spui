"""
Que una traba de VLC no deje la pantalla congelada ni el programa sin cerrar.

El 29/12/2026, en la prueba final, el hilo de reproducción quedó adentro de una
llamada a VLC y no volvió nunca: la pantalla se congeló con el contenido que
estaba (el resto del programa seguía: sincronizaba y atendía MQTT). Al pedir
el reinicio desde el CMS, el cierre esperó a ese hilo para siempre y systemd
nunca lo volvió a levantar: hubo que desenchufar la Pi. No quedó ningún error
en el registro, porque no es un error: es una espera sin fin dentro de
código nativo, que Python no puede cortar.

Dos redes de seguridad, las dos con la misma salida (cerrar el proceso; systemd
lo vuelve a levantar a los 10 s, `Restart=always`):

- VigiaReproduccion: el hilo de reproducción «late» en cada espera (todas
  pasan por Player._atender_ventana, cada 0,2 a 0,3 s). Si deja de latir más
  de LIMITE_SEG, está trabado. Durante una descarga no se cuenta (puede tardar
  minutos con una red lenta, y no es una traba).
- cerrar_con_limite: el cierre ordenado tiene LIMITE_CIERRE_SEG; si algo no
  responde, se cierra igual.

Si el que no corrió fue el vigía mismo, el que se detuvo fue el proceso entero
(un SIGSTOP, como el de la prueba CP08 «colgado»), no la reproducción: al
volver, la cuenta empieza de nuevo en vez de dar una traba que no existió
(30/12/2026).

Antes de cerrar por una traba se vuelca en el journal dónde estaba cada hilo
(faulthandler): la causa de fondo está en esa pila, y sin ella no hay forma de
saber qué llamada a VLC no volvió. La nota de la guardia (spui/guardia.py)
queda: si el mismo contenido traba dos veces seguidas, se saltea.
"""

import faulthandler
import logging
import os
import sys
import threading
import time
from contextlib import contextmanager
from typing import Callable, Optional

logger = logging.getLogger(__name__)

# Sin latir más que esto, el hilo de reproducción está trabado. Sus esperas
# laten cada menos de un segundo; armar una lámina o arrancar un video tarda
# unos segundos. Un minuto y medio no confunde nada de eso con una traba.
LIMITE_SEG = 90.0
INTERVALO_REVISION_SEG = 5.0

# El cierre ordenado (detener hilos, VLC, guardar) tarda menos de 6 s.
LIMITE_CIERRE_SEG = 20.0


def volcar_pilas() -> None:
    """Dónde está cada hilo, al journal (stderr). Nunca falla."""
    try:
        sys.stderr.write('--- Pilas de los hilos (para encontrar la traba) ---\n')
        faulthandler.dump_traceback(file=sys.stderr, all_threads=True)
        sys.stderr.flush()
    except Exception:   # noqa: BLE001 - es lo último que se hace antes de cerrar
        pass


def _salir(codigo: int) -> None:
    """Cierra el proceso ya, sin esperar a ningún hilo (os._exit). systemd lo levanta."""
    for h in logging.getLogger().handlers:
        try:
            h.flush()
        except Exception:   # noqa: BLE001
            pass
    os._exit(codigo)


class VigiaReproduccion(threading.Thread):
    """
    Revisa cada INTERVALO_REVISION_SEG que el hilo de reproducción siga latiendo.

    No cuenta hasta el primer latido (el arranque puede tardar) ni mientras
    haya una pausa abierta (una descarga). Avisa una sola vez: `al_trabarse`
    recibe los segundos sin latir y normalmente no vuelve (cierra el proceso).
    """

    def __init__(self, al_trabarse: Callable[[float], None], limite: float = LIMITE_SEG,
                 intervalo: float = INTERVALO_REVISION_SEG,
                 monotonic: Callable[[], float] = time.monotonic):
        super().__init__(daemon=True, name='vigia-reproduccion')
        self._al_trabarse = al_trabarse
        self._limite = limite
        self._intervalo = intervalo
        self._monotonic = monotonic
        self._lock = threading.Lock()
        self._ultimo: Optional[float] = None
        self._pausas = 0
        self._parar = threading.Event()
        self._avisado = False
        self._ultima_revision: Optional[float] = None

    def latir(self) -> None:
        with self._lock:
            self._ultimo = self._monotonic()

    @contextmanager
    def pausa(self):
        """Lo de adentro puede tardar lo que haga falta (una descarga): no cuenta como traba."""
        with self._lock:
            self._pausas += 1
        try:
            yield
        finally:
            with self._lock:
                self._pausas -= 1
                self._ultimo = self._monotonic()

    def sin_latir(self) -> Optional[float]:
        """Segundos desde el último latido, o None si no corresponde contar."""
        with self._lock:
            if self._ultimo is None or self._pausas > 0:
                return None
            return self._monotonic() - self._ultimo

    def revisar(self) -> bool:
        """Una revisión. True si encontró la traba (y avisó)."""
        ahora = self._monotonic()
        anterior, self._ultima_revision = self._ultima_revision, ahora
        if anterior is not None and ahora - anterior > self._limite:
            # El vigía revisa cada INTERVALO_REVISION_SEG: si pasó más que el
            # límite desde su revisión anterior, no corrió nadie del proceso, y
            # la reproducción no tuvo cómo latir. No es una traba.
            logger.info('El programa estuvo detenido %d s (no la reproducción sola): la cuenta del vigía empieza de nuevo.',
                        round(ahora - anterior))
            self.latir()
            return False
        segundos = self.sin_latir()
        if segundos is None or segundos <= self._limite or self._avisado:
            return False
        self._avisado = True
        self._al_trabarse(segundos)
        return True

    def detener(self) -> None:
        self._parar.set()

    def run(self) -> None:
        while not self._parar.wait(self._intervalo):
            try:
                self.revisar()
            except Exception as exc:   # noqa: BLE001 - el vigía no puede caerse
                logger.warning('Error en el vigía de la reproducción: %s', exc)


def cerrar_con_limite(motivo_log: str, antes_de_salir: Optional[Callable[[], None]] = None,
                      limite: float = LIMITE_CIERRE_SEG) -> threading.Timer:
    """
    Arranca la cuenta del cierre: si en `limite` segundos el proceso no terminó,
    vuelca las pilas, corre `antes_de_salir` y sale con código 0 (fue un cierre
    pedido, no un fallo). Devuelve el Timer, por si el cierre termina antes.
    """
    def _vencido() -> None:
        logger.error('%s: el cierre no terminó en %d s (algo no responde, seguramente VLC). Se cierra igual.',
                     motivo_log, round(limite))
        volcar_pilas()
        if antes_de_salir is not None:
            try:
                antes_de_salir()
            except Exception as exc:   # noqa: BLE001
                logger.warning('No se pudo terminar el cierre: %s', exc)
        _salir(0)

    timer = threading.Timer(limite, _vencido)
    timer.daemon = True
    timer.start()
    return timer
