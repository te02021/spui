<?php

declare(strict_types=1);

namespace SPUI\Service;

use DateTimeImmutable;
use Doctrine\Persistence\ManagerRegistry;
use SPUI\Enum\EstadoConexion;
use SPUI\Repository\AlertaEmergenciaRepository;
use SPUI\Repository\EventoReproductorRepository;
use SPUI\Repository\ReproductorRepository;
use SPUI\Repository\TelemetriaHoraRepository;
use SPUI\Repository\TelemetriaRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Tareas periódicas de mantenimiento de la red de reproductores: reconciliar
 * el estado de conexión persistido, purgar telemetría vieja y desactivar
 * alertas vencidas.
 *
 * Extraído de MantenimientoCommand para que tanto el comando de consola (uso
 * manual/diagnóstico, con --dry-run) como el daemon spui:mqtt:subscribe
 * (ejecución periódica automática, ver MqttSubscribeCommand) llamen a la
 * misma lógica sin duplicarla.
 *
 * Expuesto en dos métodos con cadencias distintas a propósito —
 * ejecutarGeneral() y revisarAlertasVencidas() — porque no todas estas
 * tareas tienen la misma urgencia; ver el docblock de cada una.
 */
final class MantenimientoService
{
    /**
     * Días de telemetría CRUDA a conservar.
     *
     * Bajó de 90 a 7 al incorporarse telemetria_hora: el histórico largo vive
     * en el rollup, que ocupa 1/60 y es lo que los gráficos consumen para los
     * rangos de 7 y 30 días. El crudo sólo hace falta para el detalle de las
     * últimas 24 h, así que 7 días deja margen de sobra.
     *
     * IMPORTANTE: el rollup (TelemetriaRollupService) tiene que correr ANTES
     * que la purga. Si la purga se adelanta, borra lecturas que aún no
     * fueron agregadas y esas horas se pierden del histórico. El daemon
     * respeta ese orden (ver MqttSubscribeCommand::tick()); si se invoca este
     * servicio manualmente, es responsabilidad de quien lo llama.
     */
    public const RETENCION_DIAS_DEFAULT = 7;

    /**
     * Días del detalle por hora (telemetria_hora) a conservar: es lo que se
     * grafica y se exporta a Excel. Hasta el 29/10/2026 no se borraba nunca;
     * 60 días es lo que se ofrece exportar, y a 1 fila por hora y reproductor
     * son 1440 filas por equipo.
     */
    public const RETENCION_HORA_DIAS = 60;

    public function __construct(
        private readonly ManagerRegistry $doctrine,
        private readonly ReproductorRepository $reproductorRepo,
        private readonly TelemetriaRepository $telemetriaRepo,
        private readonly TelemetriaHoraRepository $telemetriaHoraRepo,
        private readonly AlertaEmergenciaRepository $alertaRepo,
        private readonly AlertaPublisherService $alertaPublisher,
        private readonly ConexionPublisherService $conexionPublisher,
        private readonly HistorialReproductorService $historial,
        private readonly EventoReproductorRepository $eventoRepo,
        private readonly ReinicioRemotoService $reinicio,
        private readonly HistorialAlertasService $historialAlertas,
        // Cuántos días se guarda el Historial de cada reproductor (diciembre
        // 2026, decisión de Mateo: 90). 0 = no se borra nunca.
        #[Autowire('%env(int:default:spui_historial_dias_default:SPUI_HISTORIAL_DIAS)%')]
        private readonly int $historialDias = 90,
    ) {
    }

    /**
     * Reproductores caídos + purga de telemetría vieja.
     *
     * Separado de revisarAlertasVencidas() porque esto no tiene urgencia de
     * UX (ver el comentario de spui_intervalo_mantenimiento_default en
     * services.yaml) — puede correr cada 60s o más sin que nadie lo note.
     *
     * @return array{
     *     caidos: list<array{hostname: string, id: int, ultimo_heartbeat: ?string}>,
     *     telemetria_purgada: int,
     *     telemetria_purga_deshabilitada: bool,
     *     historial_purgado: int,
     *     historial_dias: int,
     *     reinicios_vencidos: int,
     * }
     */
    public function ejecutarGeneral(int $segundosUmbral, int $retencionDias, bool $dryRun = false): array
    {
        $em = $this->doctrine->getManager('SPUI');

        // ── Reproductores caídos ─────────────────────────────────────────────
        //
        // Desde que el panel calcula el estado con Reproductor::estadoCalculado(),
        // esto ya no es lo que hace que un equipo caído se vea como tal: la
        // pantalla dice la verdad aunque este servicio no corra nunca. Se
        // mantiene para que la columna estado_conexion quede coherente con lo
        // que se muestra, porque la lee la API REST y cualquier consulta SQL
        // directa.
        $limite = new DateTimeImmutable(sprintf('-%d seconds', $segundosUmbral));
        $caidos = $this->reproductorRepo->findConectadosSinHeartbeatDesde($limite);

        $caidosInfo = [];
        foreach ($caidos as $reproductor) {
            $caidosInfo[] = [
                'hostname'         => $reproductor->getHostname(),
                'id'               => $reproductor->getId(),
                'ultimo_heartbeat' => $reproductor->getUltimoHeartbeat()?->format('Y-m-d H:i:s'),
            ];
            if (!$dryRun) {
                $reproductor->setEstadoConexion(EstadoConexion::Desconectado);
                // Al Historial con la hora de la última señal: es cuándo se
                // cortó de verdad, no cuándo lo notó esta revisión.
                $this->historial->conexion($reproductor, false, $reproductor->getUltimoHeartbeat());
            }
        }
        if (!$dryRun && $caidosInfo !== []) {
            $em->flush();

            // Éste es el único punto donde "se cayó" se vuelve un hecho: el
            // estado se deduce del tiempo, y nada más lo nota. Avisarle al
            // panel después de grabar, para que trabe los botones de las
            // pantallas afectadas sin que nadie recargue.
            $this->conexionPublisher->avisar(
                array_column($caidosInfo, 'id'),
                ConexionPublisherService::DESCONECTADO,
            );
            $this->historial->avisar(array_column($caidosInfo, 'id'));
        }

        // ── Purga de telemetría ──────────────────────────────────────────────
        $telemetriaPurgada = 0;
        $purgaDeshabilitada = $retencionDias === 0;
        if (!$purgaDeshabilitada && !$dryRun) {
            $corte = new DateTimeImmutable(sprintf('-%d days', $retencionDias));
            $telemetriaPurgada = $this->telemetriaRepo->purgarAnterioresA($corte);
        }
        if (!$dryRun) {
            $this->telemetriaHoraRepo->purgarAnterioresA(new DateTimeImmutable(sprintf('-%d days', self::RETENCION_HORA_DIAS)));
        }

        // ── Reinicios pedidos que no volvieron en 5 minutos ─────────────────
        $reiniciosVencidos = $dryRun ? 0 : $this->reinicio->revisarVencidos();

        // ── Purga del Historial ──────────────────────────────────────────────
        $historialPurgado = 0;
        if (!$dryRun && $this->historialDias > 0) {
            $historialPurgado = $this->eventoRepo->purgarAnterioresA(new DateTimeImmutable(sprintf('-%d days', $this->historialDias)));
            // Los escaneos de QR con su hora (etapa 9), con la misma retención.
            $this->doctrine->getConnection('spui')->executeStatement('DELETE FROM escaneo_qr WHERE en < ?',
                [(new DateTimeImmutable(sprintf('-%d days', $this->historialDias)))->format('Y-m-d H:i:s')]);
        }

        return [
            'caidos'                        => $caidosInfo,
            'telemetria_purgada'             => $telemetriaPurgada,
            'telemetria_purga_deshabilitada' => $purgaDeshabilitada,
            'historial_purgado'             => $historialPurgado,
            'historial_dias'                => $this->historialDias,
            'reinicios_vencidos'            => $reiniciosVencidos,
        ];
    }

    /**
     * Desactiva las alertas de emergencia vencidas y empuja la baja por MQTT.
     *
     * Separado de ejecutarGeneral() porque acá sí importa la latencia: una
     * alerta vencida que sigue interrumpiendo pantallas se nota. Pensado para
     * correr cada pocos segundos (spui_intervalo_alertas_default) — es una
     * consulta indexada sobre una tabla chica, no un problema correrla seguido.
     *
     * @return list<array{titulo: string, id: int, expiraba: ?string}>
     */
    public function revisarAlertasVencidas(bool $dryRun = false): array
    {
        // Nada las desactivaba antes de esto: quedaban con activa = 1 para
        // siempre, seguían saliendo como vigentes en el dashboard y su
        // mensaje MQTT retenido se le entregaba a cualquier Pi que se
        // reconectara.
        $expiradas = $this->alertaRepo->findActivasExpiradas();

        $expiradasInfo = [];
        foreach ($expiradas as $alerta) {
            $expiradasInfo[] = [
                'titulo'   => $alerta->getTitulo(),
                'id'       => $alerta->getId(),
                'expiraba' => $alerta->getExpiraEn()?->format('Y-m-d H:i'),
            ];
            if (!$dryRun) {
                $alerta->desactivar();
                // Terminó a su hora de vencimiento, no cuando lo notó el mantenimiento.
                $this->historialAlertas->terminada($alerta, \SPUI\Entity\ActivacionAlerta::VENCIO, $alerta->getExpiraEn());
            }
        }
        if (!$dryRun && $expiradasInfo !== []) {
            $this->doctrine->getManager('SPUI')->flush();
            // Recién después del flush: si la publicación falla, la alerta
            // igual quedó desactivada en la base.
            foreach ($expiradas as $alerta) {
                $this->alertaPublisher->publicarDesactivacion($alerta);
            }
        }

        return $expiradasInfo;
    }
}
