<?php

declare(strict_types=1);

namespace SPUI\Service;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use SPUI\Entity\EventoReproductor;
use SPUI\Entity\Reproductor;
use SPUI\Repository\EventoReproductorRepository;

/**
 * El Historial de cada reproductor (diciembre 2026): lo que le pasó, a mano en
 * el panel, en vez de sólo en el journal de cada Pi.
 *
 *   - recibir(): los lotes que manda la Pi (POST /api/spui/reproductores/eventos).
 *   - conexion(), registrar(): los que anota el propio CMS (se conectó, se
 *     desconectó, se regeneró la clave). No hacen flush: van en el mismo que
 *     el cambio que los origina.
 *   - resumen(): el cuadro de arriba de la página (tiempo conectado, cortes,
 *     reinicios, problemas abiertos).
 *
 * Ver EventoReproductor para qué se guarda y por qué.
 */
final class HistorialReproductorService
{
    /** Más que esto por pedido se ignora: la Pi manda de a 200. */
    public const MAX_POR_LOTE = 500;

    /** Un evento con hora más adelantada que esto respecto del CMS se toma con la hora de llegada. */
    private const TOLERANCIA_FUTURO_SEG = 300;

    /** Tipos que sólo anota el CMS: una Pi no puede decir que se conectó o que le cambiaron la clave. */
    private const SOLO_CMS = ['conexion', 'clave'];

    /** Causas de un arranque (spui/eventos.py, causa_del_arranque()) que cuentan como inesperadas. */
    public const ARRANQUES_INESPERADOS = ['fallo', 'corte'];

    /** Un mensaje de la Pi más largo que esto no es de SPUI: se descarta (no se recorta). */
    private const MENSAJE_MAX = 2000;

    public function __construct(
        private readonly ManagerRegistry $doctrine,
        private readonly EventoReproductorRepository $repo,
        private readonly HistorialPublisherService $publisher,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Guarda un lote de la Pi. Devuelve los uid que la Pi puede borrar: los
     * nuevos, los que ya estaban (un reenvío) y los que no sirven (se anotan
     * en el log). Confirmar también los inservibles es a propósito: si no, la
     * Pi los mandaría para siempre.
     *
     * @return array{recibidos: list<string>, nuevos: int, eventos: list<EventoReproductor>}
     */
    public function recibir(Reproductor $reproductor, mixed $lista): array
    {
        if (!is_array($lista)) {
            return ['recibidos' => [], 'nuevos' => 0, 'eventos' => []];
        }
        $lista = array_slice(array_values($lista), 0, self::MAX_POR_LOTE);

        $porUid = [];
        $descartados = 0;
        foreach ($lista as $e) {
            $uid = is_array($e) ? (string) ($e['uid'] ?? '') : '';
            if (!preg_match('/^[A-Za-z0-9-]{8,36}$/', $uid)) {
                $descartados++;
                continue;
            }
            $porUid[$uid] = $e;
        }

        $em = $this->doctrine->getManager('SPUI');
        $con = $em->getConnection();
        $ahora = new DateTimeImmutable();
        $nuevos = 0;
        $guardados = [];

        // Con la fila del reproductor bloqueada, desde ver qué uid ya están
        // hasta grabar los nuevos (02/01/2027): la Pi puede mandar el mismo lote
        // dos veces a la vez (el hilo del heartbeat y el «Volvió» de un corte,
        // o un reintento por tiempo de espera mientras el primero todavía
        // graba). Sin esto, los dos veían «ninguno está» y el segundo chocaba
        // con uq_evento_reproductor_uid: HTTP 500 en la VM, al volver la red
        // tras 12 h sin conexión. Con el bloqueo, el segundo espera al primero,
        // ve sus uid ya grabados y los confirma como un reenvío. Mismo patrón
        // que ReinicioRemotoService::pedir().
        if ($porUid === []) {
            $this->avisarDescartados($reproductor, $descartados);
            return ['recibidos' => [], 'nuevos' => 0, 'eventos' => []];
        }
        $con->beginTransaction();
        try {
            $con->executeQuery('SELECT id FROM reproductor WHERE id = ? FOR UPDATE', [$reproductor->getId()]);
            $yaEstaban = array_flip($this->repo->uidsExistentes($reproductor, array_keys($porUid)));
            foreach ($porUid as $uid => $e) {
                if (isset($yaEstaban[$uid])) {
                    continue;
                }
                $tipo = mb_substr(preg_replace('/[^a-z_]/', '', strtolower((string) ($e['tipo'] ?? ''))), 0, 20);
                $mensaje = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) ($e['mensaje'] ?? '')) ?? '');
                // Tope de seguridad para lo que manda la Pi: sus mensajes son de
                // unos cientos de caracteres; uno de más de 2000 no es de SPUI.
                if (mb_strlen($mensaje) > self::MENSAJE_MAX) {
                    $descartados++;
                    continue;
                }
                if ($tipo === '' || in_array($tipo, self::SOLO_CMS, true) || $mensaje === '') {
                    $descartados++;
                    continue;
                }
                $nivel = (string) ($e['nivel'] ?? 'info');
                [$cuando, $aproximada] = $this->hora($e['ocurrido_en'] ?? null, $ahora);

                $evento = (new EventoReproductor())
                    ->setReproductor($reproductor)
                    ->setUid($uid)
                    ->setTipo($tipo)
                    ->setNivel(isset(EventoReproductor::NIVELES[$nivel]) ? $nivel : 'info')
                    ->setMensaje($mensaje)
                    ->setDatos($this->datos($e['datos'] ?? null))
                    ->setOcurridoEn($cuando)
                    ->setHoraAproximada($aproximada || !empty($e['hora_aproximada']))
                    ->setOrigen(EventoReproductor::ORIGEN_PI);
                $em->persist($evento);
                $guardados[] = $evento;
                $nuevos++;
            }
            if ($nuevos > 0) {
                $em->flush();
            }
            $con->commit();
        } catch (\Throwable $e) {
            if ($con->isTransactionActive()) {
                $con->rollBack();
            }
            throw $e;
        }
        if ($nuevos > 0) {
            $this->publisher->avisar([(int) $reproductor->getId()]);
        }
        $this->avisarDescartados($reproductor, $descartados);

        return ['recibidos' => array_keys($porUid), 'nuevos' => $nuevos, 'eventos' => $guardados];
    }

    private function avisarDescartados(Reproductor $reproductor, int $descartados): void
    {
        if ($descartados > 0) {
            $this->logger->warning('SPUI: {n} evento(s) del reproductor {hostname} con formato inválido: se descartan.', [
                'n' => $descartados, 'hostname' => $reproductor->getHostname(),
            ]);
        }
    }

    /**
     * Anota un evento del CMS. Sin flush (lo hace quien llama, junto con el
     * cambio) y sin aviso al navegador: después del flush, avisar().
     *
     * @param array<string, mixed>|null $datos
     */
    public function registrar(Reproductor $reproductor, string $tipo, string $nivel, string $mensaje, ?array $datos = null, ?DateTimeImmutable $cuando = null): EventoReproductor
    {
        $evento = (new EventoReproductor())
            ->setReproductor($reproductor)
            ->setTipo($tipo)
            ->setNivel($nivel)
            ->setMensaje($mensaje)
            ->setDatos($datos)
            ->setOrigen(EventoReproductor::ORIGEN_CMS);
        if ($cuando !== null) {
            $evento->setOcurridoEn($cuando);
        }
        $this->doctrine->getManager('SPUI')->persist($evento);

        return $evento;
    }

    /**
     * Se conectó o se desconectó, desde los tres lugares donde eso pasa de
     * verdad (los mismos que llaman a ConexionPublisherService::avisar()).
     *
     * @param ?DateTimeImmutable $ultimaSenal Al conectarse, la señal anterior
     *        (para decir cuánto estuvo sin señal); al desconectarse, la última
     *        (es cuándo se cortó de verdad, no cuándo lo notó el mantenimiento).
     */
    public function conexion(Reproductor $reproductor, bool $conectado, ?DateTimeImmutable $ultimaSenal): void
    {
        if ($conectado) {
            $sinSenal = $ultimaSenal !== null ? max(0, time() - $ultimaSenal->getTimestamp()) : null;
            $this->registrar(
                $reproductor,
                'conexion',
                'info',
                $sinSenal === null ? 'Se conectó por primera vez.' : 'Se conectó, después de ' . self::duracion($sinSenal) . ' sin señal.',
                ['estado' => 'conectado', 'sin_senal_seg' => $sinSenal],
            );
            return;
        }

        $this->registrar(
            $reproductor,
            'conexion',
            'atencion',
            $ultimaSenal !== null ? 'Se desconectó: sin señal desde las ' . $ultimaSenal->format('H:i') . '.' : 'Se desconectó.',
            ['estado' => 'desconectado'],
            $ultimaSenal,
        );
    }

    /** @param list<int> $reproductorIds */
    public function avisar(array $reproductorIds): void
    {
        $this->publisher->avisar($reproductorIds);
    }

    /**
     * El cuadro de arriba del Historial para un período.
     *
     * Tiempo conectado y cortes salen de los eventos de conexión que anota el
     * CMS: cómo estaba al empezar el período lo dice el último anterior (y si
     * no hay ninguno, lo contrario del primero del período, o el estado de
     * ahora si no cambió nunca). Antes de que existiera el Historial no hay
     * eventos: el período empieza en el primero que haya.
     *
     * @return array{
     *     desde: DateTimeImmutable, hasta: DateTimeImmutable, con_datos: bool,
     *     conectado_seg: int, total_seg: int, porcentaje: ?float,
     *     cortes: int, corte_mas_largo_seg: int,
     *     reinicios_pedidos: int, reinicios_ordenados: int, reinicios_inesperados: int,
     *     problemas_abiertos: int, conectado_texto: string, corte_mas_largo_texto: string,
     * }
     */
    public function resumen(Reproductor $reproductor, DateTimeImmutable $desde, DateTimeImmutable $hasta, bool $conectadoAhora): array
    {
        $conexiones = $this->repo->entre($reproductor, ['conexion'], $desde, $hasta);
        $anterior = $this->repo->ultimoAntesDe($reproductor, 'conexion', $desde);

        $inicio = $desde;
        if ($anterior !== null) {
            $conectado = ($anterior->getDatos()['estado'] ?? '') === 'conectado';
        } elseif ($conexiones !== []) {
            // Sin nada antes: el período arranca en el primer evento.
            $inicio = $conexiones[0]->getOcurridoEn();
            $conectado = ($conexiones[0]->getDatos()['estado'] ?? '') === 'conectado';
        } else {
            $conectado = $conectadoAhora;
        }
        $conDatos = $anterior !== null || $conexiones !== [];

        $conectadoSeg = 0;
        $cortes = [];
        $t = $inicio;
        $corteDesde = $conectado ? null : $inicio;
        foreach ($conexiones as $e) {
            $ahoraConectado = ($e->getDatos()['estado'] ?? '') === 'conectado';
            $cuando = max($e->getOcurridoEn(), $t);
            if ($conectado && $ahoraConectado) {
                // "Se conectó" sin un "se desconectó" antes: el mantenimiento no
                // llegó a anotarlo (el daemon estaba parado). El hueco lo dice
                // el propio evento, con cuánto estuvo sin señal.
                $hueco = (int) ($e->getDatos()['sin_senal_seg'] ?? 0);
                $corteInicio = max($cuando->modify('-' . $hueco . ' seconds'), $t);
                $conectadoSeg += $corteInicio->getTimestamp() - $t->getTimestamp();
                if ($cuando > $corteInicio) {
                    $cortes[] = $cuando->getTimestamp() - $corteInicio->getTimestamp();
                }
            } elseif ($conectado) {
                $conectadoSeg += $cuando->getTimestamp() - $t->getTimestamp();
            }
            if ($conectado && !$ahoraConectado) {
                $corteDesde = $cuando;
            } elseif (!$conectado && $ahoraConectado && $corteDesde !== null) {
                $cortes[] = $cuando->getTimestamp() - $corteDesde->getTimestamp();
                $corteDesde = null;
            }
            $conectado = $ahoraConectado;
            $t = $cuando;
        }
        if ($conectado) {
            $conectadoSeg += $hasta->getTimestamp() - $t->getTimestamp();
        } elseif ($corteDesde !== null) {
            $cortes[] = $hasta->getTimestamp() - $corteDesde->getTimestamp();
        }
        $total = max(0, $hasta->getTimestamp() - $inicio->getTimestamp());

        $reinicios = ['pedido' => 0, 'ordenado' => 0, 'inesperado' => 0];
        foreach ($this->repo->entre($reproductor, ['arranque'], $desde, $hasta) as $a) {
            $causa = (string) ($a->getDatos()['causa'] ?? '');
            if (!empty($a->getDatos()['comando_id'])) {
                $reinicios['pedido']++;
            } elseif (in_array($causa, self::ARRANQUES_INESPERADOS, true)) {
                $reinicios['inesperado']++;
            } elseif ($causa !== 'primero') {
                $reinicios['ordenado']++;
            }
        }

        return [
            'desde'                 => $inicio,
            'hasta'                 => $hasta,
            'con_datos'             => $conDatos,
            'conectado_seg'         => $conectadoSeg,
            'total_seg'             => $total,
            'porcentaje'            => $total > 0 ? round($conectadoSeg / $total * 100, 1) : null,
            'cortes'                => count($cortes),
            'corte_mas_largo_seg'   => $cortes !== [] ? max($cortes) : 0,
            'reinicios_pedidos'     => $reinicios['pedido'],
            'reinicios_ordenados'   => $reinicios['ordenado'],
            'reinicios_inesperados' => $reinicios['inesperado'],
            'problemas_abiertos'    => count($reproductor->getDiagnostico()),
            // Ya legibles, para la página.
            'conectado_texto'       => self::duracion($conectadoSeg),
            'corte_mas_largo_texto' => self::duracion($cortes !== [] ? max($cortes) : 0),
        ];
    }

    /** "45 s", "12 min", "3 h 5 min", "2 d 4 h". */
    public static function duracion(int $segundos): string
    {
        if ($segundos < 60) {
            return $segundos . ' s';
        }
        if ($segundos < 3600) {
            return intdiv($segundos, 60) . ' min';
        }
        if ($segundos < 86400) {
            $m = intdiv($segundos % 3600, 60);
            return intdiv($segundos, 3600) . ' h' . ($m ? ' ' . $m . ' min' : '');
        }
        $h = intdiv($segundos % 86400, 3600);
        return intdiv($segundos, 86400) . ' d' . ($h ? ' ' . $h . ' h' : '');
    }

    /** @return array{0: DateTimeImmutable, 1: bool} la hora en la zona del CMS y si es aproximada */
    private function hora(mixed $valor, DateTimeImmutable $ahora): array
    {
        if (!is_string($valor) || $valor === '') {
            return [$ahora, true];
        }
        try {
            $t = (new DateTimeImmutable($valor))->setTimezone(new DateTimeZone(date_default_timezone_get()));
        } catch (\Exception) {
            return [$ahora, true];
        }
        if ($t->getTimestamp() > $ahora->getTimestamp() + self::TOLERANCIA_FUTURO_SEG) {
            return [$ahora, true];
        }

        return [$t, false];
    }

    /** @return array<string, mixed>|null */
    private function datos(mixed $datos): ?array
    {
        if (!is_array($datos) || $datos === []) {
            return null;
        }
        $json = json_encode($datos);

        // Un cliente no puede llenar la base: los datos son un detalle.
        return $json !== false && strlen($json) <= 2000 ? $datos : null;
    }
}
