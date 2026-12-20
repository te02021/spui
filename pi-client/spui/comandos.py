"""
Reinicio pedido desde el CMS (diciembre 2026, etapa 2 del plan de diciembre).

Llega por MQTT en spui/comandos/reproductor/{id}:
    {"accion": "reiniciar", "tipo": "programa"|"equipo", "comando_id": N}

  1. Se anota el pedido en <SPUI_CACHE_DIR>/comando-pendiente.json y se manda
     enseguida al CMS el evento "recibido" (Historial), sin esperar al
     heartbeat: el panel pasa de "enviado" a "recibido" en el momento.
  2. "programa": el reproductor termina ordenadamente y systemd lo vuelve a
     levantar (Restart=always en spui.service).
  3. "equipo": el usuario del reproductor (spui en una Pi endurecida) no tiene
     sudo ni lo necesita. Deja un archivo en su /run/spui (RuntimeDirectory de
     spui.service, decisión de Mateo, 18/12/2026) y la unidad
     spui-reiniciar.path, de root, lo ve y dispara spui-reiniciar.service, que
     borra el archivo y reinicia el equipo. Así el reproductor puede pedir un
     reinicio y nada más.
  4. Al volver, el primer evento de arranque lleva el comando_id
     (comando_pendiente()), y el CMS compara los problemas de antes y después.

Si no se puede (le faltan las unidades de systemd), se avisa al CMS con un
evento "fallo" y no se reinicia nada.

Un pedido repetido se ignora (20/12/2026). MQTT con QoS 1 entrega "al menos
una vez": el mismo comando_id puede llegar dos veces, y sin esto la Pi se
reiniciaba otra vez. Se guarda el último atendido y cuándo; el mismo número
dentro de los 10 minutos no se vuelve a hacer. No se compara "menor o igual":
la Pi puede cambiar de servidor (la PC de desarrollo, la VM), y cada uno
numera los pedidos por su cuenta.
"""

import json
import logging
import os
import subprocess
import time
from typing import Callable, Optional

from spui import eventos

logger = logging.getLogger(__name__)

ARCHIVO_PENDIENTE = 'comando-pendiente.json'
ARCHIVO_ULTIMO = 'ultimo-comando.json'
REPETIDO_SEG = 600
TIMBRE = 'reiniciar'
UNIDAD_TIMBRE = 'spui-reiniciar.path'


def _dir_run() -> str:
    # systemd la pasa en RUNTIME_DIRECTORY cuando el servicio tiene RuntimeDirectory=.
    return os.environ.get('RUNTIME_DIRECTORY') or '/run/spui'


def _unidad_activa() -> bool:
    """Si spui-reiniciar.path está escuchando (no hace falta root para preguntarlo)."""
    try:
        r = subprocess.run(['systemctl', 'is-active', UNIDAD_TIMBRE], capture_output=True, text=True, timeout=5, check=False)
    except (OSError, subprocess.SubprocessError):
        return False
    return r.stdout.strip() == 'active'


def pedir_reinicio(payload: dict, *, dir_estado: str,
                   enviar_eventos: Callable[[], None],
                   salir_programa: Callable[[], None],
                   dir_run: Optional[str] = None,
                   unidad_activa: Callable[[], bool] = _unidad_activa,
                   reloj: Callable[[], float] = time.time) -> Optional[str]:
    """
    Atiende un pedido de reinicio. Devuelve qué se hizo ('programa', 'equipo',
    'fallo') o None si el pedido no se entiende (se ignora).
    """
    tipo = payload.get('tipo')
    try:
        comando_id = int(payload.get('comando_id'))
    except (TypeError, ValueError):
        comando_id = 0
    if tipo not in ('programa', 'equipo') or comando_id <= 0:
        logger.warning('Pedido de reinicio con formato inesperado: %s', payload)
        return None

    if _repetido(dir_estado, comando_id, reloj()):
        logger.warning('Pedido de reinicio repetido (comando %d): ya se atendió, no se vuelve a hacer.', comando_id)
        return 'repetido'
    _anotar_atendido(dir_estado, comando_id, reloj())

    que = 'el programa' if tipo == 'programa' else 'el equipo'
    datos = {'comando_id': comando_id, 'tipo': tipo}

    if tipo == 'equipo':
        timbre = os.path.join(dir_run or _dir_run(), TIMBRE)
        motivo = None
        if not unidad_activa():
            motivo = f'falta la unidad {UNIDAD_TIMBRE} en esta Pi: hay que volver a instalar el cliente (deploy.ps1)'
        else:
            try:
                _guardar_pendiente(dir_estado, comando_id, tipo)
                with open(timbre, 'w', encoding='utf-8') as f:
                    f.write(str(comando_id))
            except OSError as exc:
                _borrar_pendiente(dir_estado)
                motivo = f'no se pudo escribir {timbre} ({exc})'
        if motivo:
            logger.error('No se puede reiniciar el equipo: %s.', motivo)
            eventos.registrar('comando', 'atencion', f'Recibió el pedido de reiniciar el equipo, pero {motivo}.',
                              {**datos, 'estado': 'fallo', 'motivo': motivo})
            _enviar(enviar_eventos)
            return 'fallo'
        logger.warning('Reinicio del equipo pedido desde el CMS (comando %d).', comando_id)
        eventos.registrar('comando', 'info', f'Recibió el pedido de reiniciar {que}: se reinicia ahora.',
                          {**datos, 'estado': 'recibido'})
        _enviar(enviar_eventos)
        # spui-reiniciar.service hace el resto; este proceso lo detiene systemd.
        return 'equipo'

    try:
        _guardar_pendiente(dir_estado, comando_id, tipo)
    except OSError as exc:   # igual se reinicia: sólo el CMS no va a saber que volvió por esto
        logger.warning('No se pudo anotar el pedido de reinicio: %s', exc)
    logger.warning('Reinicio del programa pedido desde el CMS (comando %d).', comando_id)
    eventos.registrar('comando', 'info', f'Recibió el pedido de reiniciar {que}: se reinicia ahora.',
                      {**datos, 'estado': 'recibido'})
    _enviar(enviar_eventos)
    salir_programa()
    return 'programa'


def comando_pendiente(dir_estado: str) -> Optional[dict]:
    """Al arrancar: el pedido que causó este reinicio, si lo hubo (se lee una sola vez)."""
    ruta = os.path.join(dir_estado, ARCHIVO_PENDIENTE)
    try:
        with open(ruta, encoding='utf-8') as f:
            datos = json.load(f)
    except (OSError, ValueError):
        return None
    finally:
        _borrar_pendiente(dir_estado)
    return datos if isinstance(datos, dict) and datos.get('comando_id') else None


def _repetido(dir_estado: str, comando_id: int, ahora: float) -> bool:
    try:
        with open(os.path.join(dir_estado, ARCHIVO_ULTIMO), encoding='utf-8') as f:
            datos = json.load(f)
        return (isinstance(datos, dict) and datos.get('comando_id') == comando_id
                and 0 <= ahora - float(datos.get('atendido', 0)) < REPETIDO_SEG)
    except (OSError, ValueError, TypeError):
        return False


def _anotar_atendido(dir_estado: str, comando_id: int, ahora: float) -> None:
    # Si no se puede anotar, se atiende igual: un reinicio de más es mejor que
    # uno que no se hace.
    try:
        with open(os.path.join(dir_estado, ARCHIVO_ULTIMO), 'w', encoding='utf-8') as f:
            json.dump({'comando_id': comando_id, 'atendido': ahora}, f)
    except OSError as exc:
        logger.warning('No se pudo anotar el pedido de reinicio atendido: %s', exc)


def _guardar_pendiente(dir_estado: str, comando_id: int, tipo: str) -> None:
    with open(os.path.join(dir_estado, ARCHIVO_PENDIENTE), 'w', encoding='utf-8') as f:
        json.dump({'comando_id': comando_id, 'tipo': tipo}, f)


def _borrar_pendiente(dir_estado: str) -> None:
    try:
        os.remove(os.path.join(dir_estado, ARCHIVO_PENDIENTE))
    except OSError:
        pass


def _enviar(enviar_eventos: Callable[[], None]) -> None:
    try:
        enviar_eventos()
    except Exception as exc:   # sin red: el evento queda y sale con el heartbeat
        logger.warning('No se pudo mandar enseguida el aviso del reinicio: %s', exc)
