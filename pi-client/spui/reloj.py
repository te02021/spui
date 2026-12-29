"""
La hora del reproductor, corregida con la del CMS (noviembre 2026).

La Pi no tiene reloj propio con pila (se decidió no sumar el módulo RTC):
al arrancar, Raspberry Pi OS vuelve a la hora con la que se apagó
(fake-hwclock) hasta que NTP la corrige, y sin internet eso puede no pasar
nunca. Con esa hora el cronograma mostraría otro día y el horario energético
apagaría la pantalla a deshora.

El CMS manda su hora en cada sync y en cada heartbeat (`servidor_ts`, con su
zona horaria). Acá se guarda la diferencia con el reloj de la Pi y se usa para
todo lo que depende de la hora (cronograma, tema automático, horario
energético). El reloj del sistema no se toca: no hace falta root y el cliente
no cambia la configuración del equipo (decisión de Mateo, 02/11/2026).

Cuál manda (decisión de Mateo, 23/12/2026, §9.3 del plan de notificaciones):
**si el sistema está sincronizado por NTP, la hora de la Pi**; si no (recién
arrancada sin internet, o en una red sin salida), la del CMS. El 19/12/2026 la
VM volvió de estar suspendida con el reloj 12 minutos atrasado y la Pi, que
tenía la hora exacta por NTP, la reemplazó por la del servidor. Ahora no: si
con NTP las dos difieren más de un minuto, se avisa en el registro y en el
Historial (tipo «servidor»), para que el problema del servidor se vea en el
panel, y se sigue con la de la Pi.

La hora es "confiable" si el CMS ya la confirmó en esta ejecución o si el
sistema la sincronizó por NTP. Mientras no lo sea, el horario energético no
apaga la pantalla (spui/energia.py): una pantalla prendida de más es mejor
que una apagada en pleno horario de clases.

La zona horaria también sale del CMS (Argentina, sin horario de verano): la
hora local no depende de cómo quedó configurada la Pi.
"""

import logging
import subprocess
import threading
import time
from datetime import datetime, timezone
from typing import Callable, Optional

logger = logging.getLogger(__name__)

# Una diferencia mayor que esto con el CMS se anota en el registro.
_AVISAR_DIFERENCIA_SEG = 60
# Cada cuánto se vuelve a preguntar a systemd si el reloj está sincronizado.
_REVISAR_NTP_SEG = 60


def _ntp_sincronizado_por_defecto() -> bool:
    """Si systemd ya sincronizó el reloj por NTP (una consulta local, sin red)."""
    try:
        r = subprocess.run(['timedatectl', 'show', '-p', 'NTPSynchronized', '--value'],
                           capture_output=True, timeout=5, check=False)
        return r.stdout.decode().strip() == 'yes'
    except (OSError, subprocess.SubprocessError):
        return False


def _avisar_por_defecto(nivel: str, mensaje: str, datos: dict) -> None:
    """Al Historial de la Pi. Se importa acá: spui.eventos usa este reloj."""
    from spui import eventos
    eventos.registrar('servidor', nivel, mensaje, datos)


class Reloj:
    def __init__(self,
                 ahora_sistema: Callable[[], float] = time.time,
                 ntp_sincronizado: Callable[[], bool] = _ntp_sincronizado_por_defecto,
                 avisar: Callable[[str, str, dict], None] = _avisar_por_defecto,
                 monotonico: Callable[[], float] = time.monotonic):
        self._sistema = ahora_sistema
        self._ntp = ntp_sincronizado
        self._avisar = avisar
        self._monotonico = monotonico
        self._lock = threading.Lock()
        self._diferencia: Optional[float] = None       # segundos a sumarle al reloj de la Pi
        self._zona: Optional[timezone] = None
        self._ntp_ok = False
        self._ntp_revisado: Optional[float] = None

    def _ntp_sincronizado(self) -> bool:
        """Si el sistema está sincronizado por NTP. Una consulta local, como mucho una vez por minuto."""
        ahora = self._monotonico()
        if self._ntp_revisado is None or ahora - self._ntp_revisado >= _REVISAR_NTP_SEG:
            self._ntp_revisado = ahora
            try:
                self._ntp_ok = bool(self._ntp())
            except Exception:   # noqa: BLE001 — una consulta que falla no frena nada
                self._ntp_ok = False
        return self._ntp_ok

    def _diferencia_a_usar(self) -> float:
        """Lo que se le suma al reloj de la Pi: nada si está sincronizada por NTP; si no, la diferencia con el CMS."""
        with self._lock:
            diferencia = self._diferencia
        if diferencia is None or self._ntp_sincronizado():
            return 0.0
        return diferencia

    def registrar_servidor(self, servidor_ts: Optional[str], ida_y_vuelta: float = 0.0) -> None:
        """
        La hora que mandó el CMS en una respuesta. Se toma la mitad del viaje
        de ida y vuelta como demora de la respuesta. Un valor ilegible se ignora.
        """
        if not servidor_ts:
            return
        try:
            servidor = datetime.fromisoformat(str(servidor_ts))
        except ValueError:
            logger.warning('Hora del CMS ilegible: %r', servidor_ts)
            return
        if servidor.tzinfo is None:
            return
        diferencia = servidor.timestamp() + ida_y_vuelta / 2 - self._sistema()
        with self._lock:
            anterior = self._diferencia
            self._diferencia = diferencia
            self._zona = timezone(servidor.utcoffset())
        cambio = anterior is None or abs(anterior - diferencia) >= _AVISAR_DIFERENCIA_SEG
        if self._ntp_sincronizado():
            # Manda la de la Pi: si el servidor está corrido, se avisa y nada más.
            if abs(diferencia) >= _AVISAR_DIFERENCIA_SEG and cambio:
                texto = ('La hora del servidor difiere ' + _legible(diferencia) + ' de la de la Pi, que está '
                         'sincronizada por internet: se usa la de la Pi. Revisá el reloj del servidor.')
                logger.warning(texto)
                self._avisar_seguro('atencion', texto, {'diferencia_seg': round(diferencia)})
            elif anterior is not None and abs(anterior) >= _AVISAR_DIFERENCIA_SEG and abs(diferencia) < _AVISAR_DIFERENCIA_SEG:
                texto = 'La hora del servidor volvió a coincidir con la de la Pi.'
                logger.info(texto)
                self._avisar_seguro('info', texto, {'diferencia_seg': round(diferencia)})
            elif anterior is None:
                logger.info('Hora de la Pi sincronizada por internet; la del CMS difiere %.1f s.', diferencia)
        elif abs(diferencia) >= _AVISAR_DIFERENCIA_SEG and cambio:
            logger.warning('El reloj de la Pi difiere %s de la hora del CMS: se usa la del CMS.', _legible(diferencia))
        elif anterior is None:
            logger.info('Hora confirmada con el CMS (diferencia %.1f s).', diferencia)

    def _avisar_seguro(self, nivel: str, texto: str, datos: dict) -> None:
        try:
            self._avisar(nivel, texto, datos)
        except Exception:   # noqa: BLE001 — anotar en el Historial nunca frena el sync
            logger.debug('No se pudo anotar la diferencia de hora en el Historial.', exc_info=True)

    def ahora(self) -> datetime:
        """La hora local (sin zona, como datetime.now()): la de la Pi con NTP; si no, corregida con la del CMS."""
        with self._lock:
            zona = self._zona
        t = self._sistema() + self._diferencia_a_usar()
        if zona is None:
            return datetime.fromtimestamp(t)
        return datetime.fromtimestamp(t, zona).replace(tzinfo=None)

    def marca(self) -> float:
        """
        El instante corregido, en segundos desde 1970 (como time.time()): para
        comparar con una hora del CMS que trae su zona, sin depender de cuál
        tenga configurada la Pi (el visible_hasta de un ítem, diciembre 2026).
        """
        return self._sistema() + self._diferencia_a_usar()

    def confiable(self) -> bool:
        """Si la hora se puede creer: el CMS la confirmó, o el sistema la sincronizó por NTP."""
        with self._lock:
            if self._diferencia is not None:
                return True
        return self._ntp_sincronizado()


def _legible(segundos: float) -> str:
    s = abs(int(segundos))
    if s < 3600:
        return f'{s // 60} min {s % 60} s'
    dias, s = divmod(s, 86400)
    texto = f'{s // 3600} h {s % 3600 // 60} min'
    return f"{dias} {'día' if dias == 1 else 'días'} {texto}" if dias else texto


# El reloj del proceso: lo comparten el sync (que le pasa la hora del CMS),
# el player y el horario energético.
RELOJ = Reloj()
