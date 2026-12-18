"""
Thread de background que envía heartbeat periódicamente al CMS.

El CMS usa esto para marcar estado_conexion='conectado' y registrar
el timestamp de ultimo_heartbeat en la entidad Reproductor.

Además viaja el diagnóstico: los problemas que el reproductor detecta por su
cuenta y que el operador tiene que poder ver en el panel, sin entrar por SSH.

Desde diciembre 2026 también manda el Historial (spui/eventos.py): en cada
vuelta revisa la red, anota los problemas que aparecen o se resuelven y manda
los eventos pendientes, ANTES del heartbeat. El orden importa: si la Pi
vuelve de un corte, el heartbeat es lo que hace que el CMS la vea conectada y
avise al panel, y para entonces lo que pasó durante el corte ya tiene que
estar guardado.

Si el heartbeat falla (red caída), lo registra como warning y sigue
intentando en el siguiente ciclo — no interrumpe el player.
"""

import logging
import re
import threading
from typing import Callable, Optional

from spui import eventos as _eventos

logger = logging.getLogger(__name__)

# Lotes por vuelta: con el límite del CMS (6 envíos por minuto) alcanza para
# vaciar 600 eventos por minuto después de un corte largo.
_LOTES_POR_VUELTA = 3


def _clave_problema(texto: str) -> str:
    """
    El mismo problema con otro detalle entre paréntesis (el texto de una
    excepción, un código) no es un problema nuevo: sin esto, un corte de red
    anotaría "nuevo" y "resuelto" cada minuto.
    """
    return re.sub(r'\s*\([^)]*\)', '', texto).strip()


class HeartbeatSender(threading.Thread):
    def __init__(
        self,
        sync_client,
        interval: int = 60,
        recolectar_diagnostico: Optional[Callable[[], list[str]]] = None,
        registro_eventos=None,
        tareas: Optional[list[Callable[[], None]]] = None,
    ):
        super().__init__(daemon=True, name='heartbeat')
        self._client = sync_client
        self._interval = interval
        self._stop = threading.Event()
        # Se pide en cada envío (y no una sola vez al arrancar) para que un
        # problema que aparece o se resuelve más tarde se refleje en el panel.
        self._recolectar = recolectar_diagnostico
        # El Historial: de dónde salen los eventos a mandar (spui/eventos.py),
        # y lo que se revisa en cada vuelta para anotar cambios (la red).
        self._registro = registro_eventos
        self._tareas = tareas or []
        self._problemas_previos: dict[str, str] = {}

    def run(self) -> None:
        logger.info('Heartbeat iniciado (cada %ds)', self._interval)

        # Primer envío inmediato: si esperáramos el intervalo completo, el
        # reproductor figuraría como desconectado en el dashboard durante el
        # primer minuto después de arrancar, que es justo cuando se lo mira.
        self._enviar()

        while not self._stop.wait(timeout=self._interval):
            self._enviar()

    def _enviar(self) -> None:
        """
        SyncClient.heartbeat() ya captura los errores de red, pero cualquier
        otra excepción que se escape mataría este hilo en silencio: el
        reproductor seguiría reproduciendo y el dashboard lo mostraría como
        desconectado para siempre, sin ninguna pista del motivo.
        """
        try:
            for tarea in self._tareas:
                try:
                    tarea()
                except Exception:
                    logger.exception('Falló una revisión del historial — se sigue.')

            diagnostico: list[str] = []
            if self._recolectar is not None:
                try:
                    diagnostico = self._recolectar()
                except Exception:
                    # Que falle la recolección no puede impedir el heartbeat:
                    # sin heartbeat el equipo figura desconectado, que es peor.
                    logger.exception('No se pudo recolectar el diagnóstico.')
                else:
                    self._anotar_cambios_de_diagnostico(diagnostico)

            if self._registro is not None:
                try:
                    self._enviar_eventos()
                except Exception:
                    logger.exception('No se pudieron mandar los eventos del historial — quedan para la próxima vuelta.')

            self._client.heartbeat(diagnostico)
        except Exception:
            logger.exception('Heartbeat falló de forma inesperada — se reintenta en el próximo ciclo.')

    def _anotar_cambios_de_diagnostico(self, diagnostico: list[str]) -> None:
        actuales = {_clave_problema(p): p for p in diagnostico}
        for clave, texto in actuales.items():
            if clave not in self._problemas_previos:
                _eventos.registrar('diagnostico', 'atencion', 'Problema nuevo: ' + texto)
        for clave, texto in self._problemas_previos.items():
            if clave not in actuales:
                _eventos.registrar('diagnostico', 'info', 'Se resolvió: ' + texto)
        self._problemas_previos = actuales

    def enviar_eventos_ahora(self) -> None:
        """Manda los pendientes sin esperar la vuelta (el aviso de un reinicio pedido)."""
        if self._registro is not None:
            self._enviar_eventos()

    def _enviar_eventos(self) -> None:
        for _ in range(_LOTES_POR_VUELTA):
            lote = self._registro.pendientes()
            if not lote:
                return
            recibidos = self._client.enviar_eventos(lote)
            if not recibidos:
                return   # sin red o el CMS no respondió: quedan para la próxima vuelta
            self._registro.confirmar(recibidos)
            if len(lote) < _eventos.LOTE:
                return

    def detener(self) -> None:
        self._stop.set()
