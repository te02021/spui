"""
Por qué falló un pedido al CMS, en las palabras del Historial (spui/sync.py,
_motivo_de, 21/12/2026): el heartbeat lo usa para anotar el corte.

Correr desde la carpeta del cliente:
    python -m unittest discover -s tests -v
"""

import os
import sys
import unittest
from unittest import mock

import requests

sys.path.insert(0, os.path.join(os.path.dirname(__file__), '..'))

from spui import sync  # noqa: E402


def _http(codigo):
    resp = requests.Response()
    resp.status_code = codigo
    return requests.exceptions.HTTPError(response=resp)


class MotivoTest(unittest.TestCase):
    def test_sin_conexion_es_sin_red(self):
        self.assertEqual(sync._motivo_de(requests.exceptions.ConnectionError('Name resolution')), 'sin red')

    def test_tiempo_agotado_es_el_servidor_no_respondio(self):
        # Lo que pasó el 19/12 con la VM fuera de Tailscale: ConnectTimeout.
        self.assertEqual(sync._motivo_de(requests.exceptions.ConnectTimeout('timed out')), 'el servidor no respondió')
        self.assertEqual(sync._motivo_de(requests.exceptions.ReadTimeout('timed out')), 'el servidor no respondió')

    def test_un_error_del_servidor_y_el_429(self):
        self.assertEqual(sync._motivo_de(_http(500)), 'el servidor no respondió')
        self.assertEqual(sync._motivo_de(_http(429)), '429')


class HeartbeatMotivoTest(unittest.TestCase):
    def _cliente(self, efecto):
        c = sync.SyncClient.__new__(sync.SyncClient)
        c._base = 'http://cms'
        c._session = mock.Mock()
        c._session.post.side_effect = efecto
        return c

    def test_deja_el_motivo_y_lo_limpia_al_volver(self):
        c = self._cliente(requests.exceptions.ConnectionError('sin red'))
        with self.assertLogs('spui.sync', 'WARNING'):
            self.assertFalse(c.heartbeat([]))
        self.assertEqual(c.motivo_fallo, 'sin red')

        ok = mock.Mock(status_code=200)
        ok.json.return_value = {}
        c._session.post.side_effect = None
        c._session.post.return_value = ok
        c._hora_del_cms = lambda *a: None
        self.assertTrue(c.heartbeat([]))
        self.assertIsNone(c.motivo_fallo)


if __name__ == '__main__':
    unittest.main()
