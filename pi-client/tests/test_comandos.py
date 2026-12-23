"""
Reinicio pedido desde el CMS (spui/comandos.py, diciembre 2026): se anota, se
avisa al CMS enseguida y se reinicia el programa o el equipo; al volver, el
arranque lleva el comando_id.

Correr desde la carpeta del cliente:
    python -m unittest discover -s tests -v
"""

import json
import os
import shutil
import sys
import tempfile
import threading
import unittest
from unittest import mock

sys.path.insert(0, os.path.join(os.path.dirname(__file__), '..'))

from spui import comandos, eventos  # noqa: E402
from spui.mqtt_listener import MqttListener  # noqa: E402


class Anotador:
    def __enter__(self):
        self.anotados = []
        self._p = mock.patch.object(eventos, 'registrar',
                                    lambda tipo, nivel, mensaje, datos=None, clave=None: self.anotados.append((tipo, nivel, mensaje, datos)))
        self._p.start()
        return self

    def __exit__(self, *exc):
        self._p.stop()


class PedirReinicioTest(unittest.TestCase):
    def setUp(self):
        self.estado = tempfile.mkdtemp()
        self.run = tempfile.mkdtemp()
        self.addCleanup(shutil.rmtree, self.estado, True)
        self.addCleanup(shutil.rmtree, self.run, True)
        self.enviados = 0
        self.salio = 0

    def _pedir(self, payload, unidad=True):
        def enviar():
            self.enviados += 1

        def salir():
            self.salio += 1
        return comandos.pedir_reinicio(payload, dir_estado=self.estado, enviar_eventos=enviar,
                                       salir_programa=salir, dir_run=self.run, unidad_activa=lambda: unidad)

    def test_programa_anota_avisa_y_sale(self):
        with Anotador() as a:
            self.assertEqual(self._pedir({'accion': 'reiniciar', 'tipo': 'programa', 'comando_id': 7}), 'programa')
        self.assertEqual(self.salio, 1)
        self.assertEqual(self.enviados, 1)   # el "recibido" sale antes de cerrar
        self.assertEqual(a.anotados[0][3], {'comando_id': 7, 'tipo': 'programa', 'estado': 'recibido'})
        self.assertEqual(comandos.comando_pendiente(self.estado), {'comando_id': 7, 'tipo': 'programa'})
        self.assertIsNone(comandos.comando_pendiente(self.estado))   # se lee una sola vez

    def test_equipo_toca_el_timbre_y_no_sale(self):
        with Anotador() as a:
            self.assertEqual(self._pedir({'tipo': 'equipo', 'comando_id': 8}), 'equipo')
        with open(os.path.join(self.run, 'reiniciar'), encoding='utf-8') as f:
            self.assertEqual(f.read(), '8')
        self.assertEqual(self.salio, 0)       # lo detiene systemd al reiniciar
        self.assertEqual(a.anotados[0][3]['estado'], 'recibido')
        self.assertEqual(comandos.comando_pendiente(self.estado)['tipo'], 'equipo')

    def test_sin_la_unidad_avisa_el_fallo_y_no_deja_nada(self):
        with Anotador() as a:
            self.assertEqual(self._pedir({'tipo': 'equipo', 'comando_id': 9}, unidad=False), 'fallo')
        self.assertFalse(os.path.exists(os.path.join(self.run, 'reiniciar')))
        self.assertIsNone(comandos.comando_pendiente(self.estado))
        tipo, nivel, mensaje, datos = a.anotados[0]
        self.assertEqual((tipo, nivel, datos['estado']), ('comando', 'atencion', 'fallo'))
        self.assertIn('spui-reiniciar.path', mensaje)
        self.assertIn('spui-reiniciar.path', datos['motivo'])
        self.assertEqual(self.enviados, 1)

    def test_sin_poder_escribir_el_timbre_tambien_es_fallo(self):
        with Anotador() as a:
            r = comandos.pedir_reinicio({'tipo': 'equipo', 'comando_id': 10}, dir_estado=self.estado,
                                        enviar_eventos=lambda: None, salir_programa=lambda: None,
                                        dir_run=os.path.join(self.run, 'no', 'existe'), unidad_activa=lambda: True)
        self.assertEqual(r, 'fallo')
        self.assertIsNone(comandos.comando_pendiente(self.estado))
        self.assertEqual(a.anotados[0][3]['estado'], 'fallo')

    def _pedir_a_las(self, payload, ahora):
        def enviar():
            self.enviados += 1

        def salir():
            self.salio += 1
        return comandos.pedir_reinicio(payload, dir_estado=self.estado, enviar_eventos=enviar,
                                       salir_programa=salir, dir_run=self.run, unidad_activa=lambda: True,
                                       reloj=lambda: ahora)

    def test_el_mismo_pedido_dos_veces_reinicia_una(self):
        # MQTT con QoS 1 puede entregar el mismo comando dos veces (20/12/2026).
        pedido = {'accion': 'reiniciar', 'tipo': 'programa', 'comando_id': 30}
        with Anotador() as a:
            self.assertEqual(self._pedir_a_las(pedido, 1000.0), 'programa')
            self.assertEqual(self._pedir_a_las(pedido, 1030.0), 'repetido')
        self.assertEqual(self.salio, 1)
        self.assertEqual(len(a.anotados), 1)   # el repetido no va al Historial

    def test_pasados_10_minutos_el_mismo_numero_se_atiende(self):
        # Otro servidor (la PC o la VM) puede volver a usar el mismo número.
        pedido = {'accion': 'reiniciar', 'tipo': 'programa', 'comando_id': 31}
        with Anotador():
            self._pedir_a_las(pedido, 1000.0)
            self.assertEqual(self._pedir_a_las(pedido, 1000.0 + comandos.REPETIDO_SEG + 1), 'programa')
        self.assertEqual(self.salio, 2)

    def test_otro_numero_o_uno_menor_se_atiende(self):
        with Anotador():
            self._pedir_a_las({'accion': 'reiniciar', 'tipo': 'programa', 'comando_id': 40}, 1000.0)
            self.assertEqual(self._pedir_a_las({'accion': 'reiniciar', 'tipo': 'programa', 'comando_id': 3}, 1010.0), 'programa')
        self.assertEqual(self.salio, 2)

    def test_el_equipo_repetido_tampoco_se_reinicia_dos_veces(self):
        pedido = {'accion': 'reiniciar', 'tipo': 'equipo', 'comando_id': 50}
        with Anotador():
            self.assertEqual(self._pedir_a_las(pedido, 1000.0), 'equipo')
            os.remove(os.path.join(self.run, comandos.TIMBRE))
            self.assertEqual(self._pedir_a_las(pedido, 1005.0), 'repetido')
        self.assertFalse(os.path.exists(os.path.join(self.run, comandos.TIMBRE)))

    def test_un_registro_roto_no_impide_atender(self):
        with open(os.path.join(self.estado, comandos.ARCHIVO_ULTIMO), 'w', encoding='utf-8') as f:
            f.write('{roto')
        with Anotador():
            self.assertEqual(self._pedir_a_las({'accion': 'reiniciar', 'tipo': 'programa', 'comando_id': 60}, 1000.0), 'programa')

    def test_un_pedido_raro_se_ignora(self):
        with Anotador() as a:
            self.assertIsNone(self._pedir({'tipo': 'todo', 'comando_id': 1}))
            self.assertIsNone(self._pedir({'tipo': 'programa', 'comando_id': 'x'}))
            self.assertIsNone(self._pedir({'tipo': 'programa'}))
        self.assertEqual((self.salio, a.anotados), (0, []))

    def test_sin_red_el_aviso_queda_y_reinicia_igual(self):
        def falla():
            raise ConnectionError('sin red')
        with Anotador():
            r = comandos.pedir_reinicio({'tipo': 'programa', 'comando_id': 11}, dir_estado=self.estado,
                                        enviar_eventos=falla, salir_programa=lambda: setattr(self, 'salio', 1),
                                        dir_run=self.run, unidad_activa=lambda: True)
        self.assertEqual((r, self.salio), ('programa', 1))


class ArranqueConComandoTest(unittest.TestCase):
    def test_el_arranque_lleva_el_comando(self):
        with Anotador() as a:
            eventos.registrar_arranque('detenido', 'abc', {'comando_id': 7, 'tipo': 'programa'})
            eventos.registrar_arranque('reinicio_ordenado', 'abc', {'comando_id': 8, 'tipo': 'equipo'})
            eventos.registrar_arranque('fallo', 'abc', None)
        self.assertEqual(a.anotados[0][3]['comando_id'], 7)
        self.assertIn('reinicio del programa pedido desde el CMS', a.anotados[0][2])
        self.assertIn('reinicio del equipo', a.anotados[1][2])
        self.assertNotIn('comando_id', a.anotados[2][3])


class ListenerTest(unittest.TestCase):
    def test_el_listener_pasa_el_pedido(self):
        recibido = threading.Event()
        datos = {}

        def on_reiniciar(payload):
            datos.update(payload)
            recibido.set()
        listener = MqttListener('broker', 8883, on_alerta=lambda p: None, on_desactivar=lambda: None,
                                on_reiniciar=on_reiniciar)
        msg = mock.Mock(topic='spui/comandos/reproductor/17',
                        payload=json.dumps({'accion': 'reiniciar', 'tipo': 'equipo', 'comando_id': 3}).encode())
        listener._on_message(None, None, msg)
        self.assertTrue(recibido.wait(2))
        self.assertEqual(datos['comando_id'], 3)


if __name__ == '__main__':
    unittest.main()
