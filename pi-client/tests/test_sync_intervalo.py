"""
Pruebas del intervalo de sync que fija el CMS (proxima_sync_seg), sin red.

Correr desde la carpeta del cliente:
    python -m unittest discover -s tests -v
"""

import os
import sys
import unittest

sys.path.insert(0, os.path.join(os.path.dirname(__file__), '..'))

from spui.sync import MINIMO_CAMBIO_SEG, MINIMO_SYNC_SEG, espera_hasta_cambio, intervalo_desde_sync  # noqa: E402


class IntervaloDesdeSyncTest(unittest.TestCase):
    def test_usa_el_intervalo_del_cms(self):
        self.assertEqual(intervalo_desde_sync({'proxima_sync_seg': 120}, 300), 120)

    def test_intervalo_largo_se_respeta(self):
        self.assertEqual(intervalo_desde_sync({'proxima_sync_seg': 7 * 24 * 3600}, 300), 7 * 24 * 3600)

    def test_por_debajo_del_minimo_se_sube_al_minimo(self):
        # El CMS acepta 4 syncs por minuto; menos de 30 s no tiene sentido y deja poco margen para los avisos.
        self.assertEqual(intervalo_desde_sync({'proxima_sync_seg': 5}, 300), MINIMO_SYNC_SEG)

    def test_sin_dato_o_invalido_sigue_con_el_actual(self):
        for datos in ({}, {'proxima_sync_seg': None}, {'proxima_sync_seg': 'mucho'}, {'proxima_sync_seg': 0},
                      {'proxima_sync_seg': -60}, None):
            self.assertEqual(intervalo_desde_sync(datos, 300), 300, datos)



class EsperaHastaCambioTest(unittest.TestCase):
    """proximo_cambio_seg: el CMS avisa cuándo empieza o termina una regla (15/12/2026)."""

    def test_un_cambio_antes_del_intervalo_adelanta_el_sync(self):
        # Sync cada 5 min y una regla que empieza en 70 s: se sincroniza a los 70 s.
        self.assertEqual(espera_hasta_cambio({'proximo_cambio_seg': 70}, 300), 70)

    def test_un_cambio_despues_del_intervalo_no_cambia_nada(self):
        self.assertEqual(espera_hasta_cambio({'proximo_cambio_seg': 3600}, 300), 300)
        self.assertEqual(espera_hasta_cambio({'proximo_cambio_seg': 300}, 300), 300)

    def test_un_cambio_inmediato_espera_el_minimo(self):
        self.assertEqual(espera_hasta_cambio({'proximo_cambio_seg': 0.5}, 300), MINIMO_CAMBIO_SEG)

    def test_sin_dato_o_invalido_sigue_con_el_intervalo(self):
        # Un CMS anterior no lo manda: la Pi se comporta como antes.
        for datos in ({}, {'proximo_cambio_seg': None}, {'proximo_cambio_seg': 'pronto'},
                      {'proximo_cambio_seg': 0}, {'proximo_cambio_seg': -5}, None):
            self.assertEqual(espera_hasta_cambio(datos, 300), 300, datos)


if __name__ == '__main__':
    unittest.main()
