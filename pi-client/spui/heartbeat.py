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

import json
import logging
import os
import re
import threading
import time
from typing import Callable, Optional

from spui import eventos as _eventos

logger = logging.getLogger(__name__)

# Lotes por vuelta: con el límite del CMS (6 envíos por minuto) alcanza para
# vaciar 600 eventos por minuto después de un corte largo.
_LOTES_POR_VUELTA = 3

# Después de arrancar, el diagnóstico tarda en estar completo (el horario
# energético llega con el primer sync y la pantalla se detecta al rato: el
# 21/12/2026 los problemas aparecieron 66 s después de arrancar). Mientras
# tanto no se anota nada como resuelto: un problema que no aparece todavía no
# se resolvió, sólo no se detectó.
GRACIA_AL_ARRANCAR_SEG = 180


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
        archivo_diagnostico: Optional[str] = None,
        monotonic: Callable[[], float] = time.monotonic,
        servidor=None,
        hay_cache: Optional[Callable[[], bool]] = None,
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
        # Un solo envío del Historial a la vez (02/01/2027): lo mandan este hilo
        # y el ciclo principal (el «Volvió» de un corte, el «recibido» de un
        # reinicio). Al volver la red salían los dos con el mismo lote, y el
        # servidor respondió 500 al segundo. El que llega segundo espera y
        # manda sólo lo que quede: no se saltea, porque el reinicio necesita
        # que su «recibido» salga antes de cerrar el programa.
        self._envio_eventos = threading.Lock()
        self._tareas = tareas or []
        # Lo que ya se informó al Historial, guardado para el próximo arranque
        # (21/12/2026): sin esto, después de cada reinicio la Pi volvía a
        # anotar como "Problema nuevo" lo que la pantalla no permite desde
        # siempre (CEC, DDC/CI), dos eventos de más por reinicio.
        self._archivo = archivo_diagnostico
        self._mono = monotonic
        self._inicio = monotonic()
        self._problemas_previos: dict[str, str] = self._leer_informados()
        # El vigía del servidor (eventos.VigiaServidor): un heartbeat que falla
        # anota el corte en el momento, sin esperar al próximo sync.
        self._servidor = servidor
        self._hay_cache = hay_cache or (lambda: True)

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

            llego = self._client.heartbeat(diagnostico)
            self._avisar_servidor(llego)
        except Exception:
            logger.exception('Heartbeat falló de forma inesperada — se reintenta en el próximo ciclo.')

    def _avisar_servidor(self, llego: bool) -> None:
        if self._servidor is None:
            return
        if llego:
            # Si cerró un corte, el «Volvió» sale ya, junto con el heartbeat
            # que hace que el CMS anote «Se conectó», y no en la vuelta
            # siguiente, un minuto después (21/12/2026).
            if self._servidor.ok(origen='heartbeat') and self._registro is not None:
                self._enviar_eventos()
            return
        motivo = getattr(self._client, 'motivo_fallo', None)
        if motivo and motivo != '429':
            try:
                hay = self._hay_cache()
            except Exception:
                hay = True
            self._servidor.falla(motivo, hay_cache=hay, origen='heartbeat')

    def _anotar_cambios_de_diagnostico(self, diagnostico: list[str]) -> None:
        actuales = {_clave_problema(p): p for p in diagnostico}
        previos = self._problemas_previos
        cambio = False
        for clave, texto in actuales.items():
            if clave not in previos:
                _eventos.registrar('diagnostico', 'atencion', 'Problema nuevo: ' + texto)
                cambio = True
            elif previos[clave] != texto:
                cambio = True   # el mismo problema con otro detalle: no es nuevo
            previos[clave] = texto
        en_gracia = self._mono() - self._inicio < GRACIA_AL_ARRANCAR_SEG
        for clave in list(previos):
            if clave in actuales or en_gracia:
                continue
            _eventos.registrar('diagnostico', 'info', 'Se resolvió: ' + previos.pop(clave))
            cambio = True
        if cambio:
            self._guardar_informados()

    def _leer_informados(self) -> dict[str, str]:
        if not self._archivo:
            return {}
        try:
            with open(self._archivo, encoding='utf-8') as f:
                datos = json.load(f)
        except (OSError, ValueError):
            return {}   # no hay (la primera vez) o quedó roto: se empieza de cero
        if not isinstance(datos, dict):
            return {}
        return {str(k): str(v) for k, v in datos.items()}

    def _guardar_informados(self) -> None:
        # Sólo cuando cambia (la tarjeta SD no tiene por qué recibir una
        # escritura por minuto) y entero o nada: se escribe aparte y se reemplaza.
        if not self._archivo:
            return
        try:
            nuevo = self._archivo + '.nuevo'
            with open(nuevo, 'w', encoding='utf-8') as f:
                json.dump(self._problemas_previos, f, ensure_ascii=False)
            os.replace(nuevo, self._archivo)
        except OSError as exc:
            logger.warning('No se pudo guardar el diagnóstico informado: %s', exc)

    def enviar_eventos_ahora(self) -> None:
        """Manda los pendientes sin esperar la vuelta (el aviso de un reinicio pedido)."""
        if self._registro is not None:
            self._enviar_eventos()

    def _enviar_eventos(self) -> None:
        with self._envio_eventos:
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
