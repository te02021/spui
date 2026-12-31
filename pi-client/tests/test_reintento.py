"""
Reintento sin red con dispersión al azar (jitter): al volver la red de un
edificio, las Pis no reintentan todas en el mismo instante.

Correr desde la carpeta del cliente:
    python -m unittest discover -s tests -v
"""

import os
import sys
import unittest

sys.path.insert(0, os.path.join(os.path.dirname(__file__), '..'))

import main  # noqa: E402


class EsperaReintentoTest(unittest.TestCase):
    def test_queda_dentro_de_30_mas_menos_10(self):
        for _ in range(2000):
            espera = main._espera_reintento()
            self.assertGreaterEqual(espera, 20)
            self.assertLessEqual(espera, 40)

    def test_no_es_siempre_la_misma(self):
        esperas = {round(main._espera_reintento(), 1) for _ in range(200)}
        self.assertGreater(len(esperas), 50, 'si fueran todas iguales no dispersaría nada')


class _Respuesta:
    def __init__(self, codigo, cabeceras):
        self.status_code = codigo
        self.headers = cabeceras


class _ErrorHttp(Exception):
    def __init__(self, codigo, cabeceras=None):
        super().__init__(f'HTTP {codigo}')
        self.response = _Respuesta(codigo, cabeceras or {})


class EsperaTrasFalloTest(unittest.TestCase):
    """Un 429 se reintenta cuando el CMS dice, no en el próximo intervalo (24/10/2026)."""

    def test_un_429_respeta_retry_after(self):
        espera = main._espera_tras_fallo(_ErrorHttp(429, {'Retry-After': '7'}))
        self.assertGreaterEqual(espera, 7)
        self.assertLessEqual(espera, 9)

    def test_un_retry_after_absurdo_se_acota(self):
        self.assertLessEqual(main._espera_tras_fallo(_ErrorHttp(429, {'Retry-After': '9999'})), 62)
        self.assertGreaterEqual(main._espera_tras_fallo(_ErrorHttp(429, {'Retry-After': '-3'})), 1)
        self.assertLessEqual(main._espera_tras_fallo(_ErrorHttp(429, {'Retry-After': 'mañana'})), 17)

    def test_otro_fallo_espera_como_sin_red(self):
        for exc in (_ErrorHttp(500), ConnectionError('sin ruta')):
            espera = main._espera_tras_fallo(exc)
            self.assertGreaterEqual(espera, 20)
            self.assertLessEqual(espera, 40)



class _EnergiaFalsa:
    def __init__(self, segundos=None, falla=False):
        self.segundos, self.falla = segundos, falla

    def segundos_hasta_proximo_cambio(self, ahora):
        if self.falla:
            raise ValueError('regla rota')
        return self.segundos


class HastaEnergiaTest(unittest.TestCase):
    """El ciclo despierta a la hora del próximo encendido o apagado (16/12/2026)."""

    def test_un_cambio_de_energia_antes_del_sync_adelanta_el_despertar(self):
        import time
        proximo_sync = time.monotonic() + 300
        momento = main._hasta_energia(proximo_sync, _EnergiaFalsa(60))
        self.assertAlmostEqual(momento - time.monotonic(), 60, delta=2)

    def test_un_cambio_despues_del_sync_no_cambia_nada(self):
        import time
        proximo_sync = time.monotonic() + 300
        self.assertEqual(main._hasta_energia(proximo_sync, _EnergiaFalsa(3600)), proximo_sync)

    def test_sin_horario_o_con_un_error_espera_el_sync(self):
        import time
        proximo_sync = time.monotonic() + 300
        self.assertEqual(main._hasta_energia(proximo_sync, _EnergiaFalsa(None)), proximo_sync)
        self.assertEqual(main._hasta_energia(proximo_sync, _EnergiaFalsa(falla=True)), proximo_sync)


if __name__ == '__main__':
    unittest.main()
