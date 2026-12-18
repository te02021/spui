<?php

declare(strict_types=1);

namespace SPUI\Service;

use DateTimeImmutable;
use Doctrine\Persistence\ManagerRegistry;
use SPUI\Entity\ComandoReproductor;
use SPUI\Entity\EventoReproductor;
use SPUI\Entity\Reproductor;
use SPUI\Repository\ComandoReproductorRepository;

/**
 * Reiniciar el programa o el equipo de una Pi desde el CMS, y saber si sirvió
 * (diciembre 2026, etapa 2 del plan de diciembre, §3B.B).
 *
 *   pedir()              el botón de Reproductores → Más: guarda el pedido con
 *                        los problemas de ese momento y lo publica por MQTT.
 *   alRecibirEventos()   los eventos de la Pi con comando_id: "recibido" (o
 *                        "fallo") y el arranque que lo cierra ("volvio").
 *   alHeartbeat()        al minuto de volver compara los problemas de antes y
 *                        de después, y deja el resultado (decisión de Mateo,
 *                        18/12/2026: el primer heartbeat sale antes de que la
 *                        Pi termine de detectar la pantalla).
 *   revisarVencidos()    el mantenimiento: a los 5 minutos sin volver, "No
 *                        volvió en 5 minutos".
 *
 * El resultado va a la tarjeta del reproductor (ComandoReproductor::textoChip)
 * y a su Historial, como evento del CMS de tipo "comando".
 */
final class ReinicioRemotoService
{
    /** Un pedido, como mucho cada esto (además de uno por vez). */
    public const ESPERA_ENTRE_PEDIDOS_SEG = 120;

    /** Sin volver en este tiempo, se da por perdido. */
    public const SIN_RESPUESTA_SEG = 300;

    /** Cuánto después de volver se comparan los problemas. */
    public const COMPARAR_TRAS_SEG = 60;

    public function __construct(
        private readonly ManagerRegistry $doctrine,
        private readonly ComandoReproductorRepository $repo,
        private readonly ComandoPublisherService $publisher,
        private readonly HistorialReproductorService $historial,
    ) {
    }

    /**
     * El pedido del operador. Quien llama ya revisó CSRF y que el reproductor
     * esté conectado (BloqueoOfflineTrait).
     *
     * @return array{ok: bool, mensaje: string, tipo: ?string}
     */
    public function pedir(Reproductor $reproductor, string $accion, ?string $pedidoPor): array
    {
        $host = $reproductor->getHostname();
        $ultimo = $this->repo->ultimo($reproductor);
        if ($ultimo !== null && $ultimo->enCurso()) {
            return ['ok' => false, 'tipo' => 'warning', 'mensaje' =>
                'Ya hay un reinicio de «' . $host . '» en curso. Esperá a que vuelva: el resultado aparece en su tarjeta.'];
        }
        $hace = $ultimo !== null ? time() - $ultimo->getPedidoEn()->getTimestamp() : null;
        if ($hace !== null && $hace < self::ESPERA_ENTRE_PEDIDOS_SEG) {
            return ['ok' => false, 'tipo' => 'warning', 'mensaje' =>
                'A «' . $host . '» se le pidió un reinicio hace ' . HistorialReproductorService::duracion($hace)
                . '. Esperá ' . HistorialReproductorService::duracion(self::ESPERA_ENTRE_PEDIDOS_SEG - $hace) . ' para pedir otro.'];
        }

        $em = $this->doctrine->getManager('SPUI');
        $comando = (new ComandoReproductor($reproductor, $accion))
            ->setPedidoPor($pedidoPor)
            ->setProblemasAntes($reproductor->getDiagnostico());
        $em->persist($comando);
        $em->flush();   // el id viaja en el mensaje

        if (!$this->publisher->pedirReinicio($comando)) {
            $em->remove($comando);
            $em->flush();
            return ['ok' => false, 'tipo' => null, 'mensaje' =>
                'No se pudo enviar el pedido a «' . $host . '» en este momento. Probá de nuevo en unos minutos.'];
        }

        $this->historial->registrar($reproductor, 'comando', 'info',
            'Se pidió reiniciar ' . $comando->que() . ($pedidoPor ? ' (' . $pedidoPor . ')' : '') . '.',
            ['comando_id' => $comando->getId(), 'estado' => ComandoReproductor::ENVIADO]);
        $em->flush();
        $this->historial->avisar([(int) $reproductor->getId()]);

        return ['ok' => true, 'tipo' => null, 'mensaje' => 'Pedido enviado: «' . $host . '» '
            . ($comando->esEquipo() ? 'se reinicia y vuelve en alrededor de un minuto.' : 'reinicia el programa y vuelve en unos 15 segundos.')
            . ' La pantalla queda en negro mientras tanto. El resultado aparece en su tarjeta.'];
    }

    /**
     * Los eventos nuevos de la Pi que traen comando_id. No hace flush: va en
     * el mismo que los guarda quien llama.
     *
     * @param list<EventoReproductor> $eventos
     */
    public function alRecibirEventos(Reproductor $reproductor, array $eventos): bool
    {
        $cambio = false;
        foreach ($eventos as $e) {
            $id = (int) ($e->getDatos()['comando_id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $comando = $this->repo->find($id);
            if ($comando === null || $comando->getReproductor()->getId() !== $reproductor->getId() || !$comando->enCurso()) {
                continue;
            }
            $estado = (string) ($e->getDatos()['estado'] ?? '');
            if ($e->getTipo() === 'arranque') {
                // La hora del arranque es la de la Pi; si llegó aproximada o
                // antes del pedido (reloj sin confirmar), la de llegada.
                $volvio = $e->isHoraAproximada() || $e->getOcurridoEn() < $comando->getPedidoEn()
                    ? $e->getRecibidoEn() : $e->getOcurridoEn();
                $comando->setEstado(ComandoReproductor::VOLVIO)->setVolvioEn($volvio);
                $cambio = true;
            } elseif ($e->getTipo() === 'comando' && $estado === ComandoReproductor::RECIBIDO
                && $comando->getEstado() === ComandoReproductor::ENVIADO) {
                $comando->setEstado(ComandoReproductor::RECIBIDO)->setRecibidoEn($e->getOcurridoEn());
                $cambio = true;
            } elseif ($e->getTipo() === 'comando' && $estado === ComandoReproductor::FALLO) {
                // El motivo lo manda la Pi aparte (desde diciembre 2026); si no, el texto entero.
                $motivo = (string) ($e->getDatos()['motivo'] ?? $e->getMensaje());
                $comando->terminar(ComandoReproductor::FALLO, 'No se pudo hacer: ' . rtrim($motivo, '. ') . '.', 'atencion');
                $cambio = true;
            }
        }
        return $cambio;
    }

    /**
     * En cada heartbeat (con el diagnóstico recién guardado): cierra los que
     * volvieron hace al menos un minuto. Sin flush. Devuelve si cerró alguno.
     */
    public function alHeartbeat(Reproductor $reproductor): bool
    {
        $cerro = false;
        foreach ($this->repo->volvieron($reproductor) as $comando) {
            if (time() - $comando->getVolvioEn()->getTimestamp() >= self::COMPARAR_TRAS_SEG) {
                $this->evaluar($comando, $reproductor->getDiagnostico());
                $cerro = true;
            }
        }
        return $cerro;
    }

    /**
     * Mantenimiento: los que a los 5 minutos no se cerraron. Hace flush y
     * avisa al panel. Devuelve cuántos cerró.
     */
    public function revisarVencidos(): int
    {
        $vencidos = $this->repo->enCursoPedidosAntesDe(new DateTimeImmutable(sprintf('-%d seconds', self::SIN_RESPUESTA_SEG)));
        foreach ($vencidos as $comando) {
            match ($comando->getEstado()) {
                // Volvió pero no mandó otro heartbeat: se compara con lo último que se sabe.
                ComandoReproductor::VOLVIO => $this->evaluar($comando, $comando->getReproductor()->getDiagnostico()),
                ComandoReproductor::ENVIADO => $this->cerrar($comando, ComandoReproductor::SIN_RESPUESTA,
                    'No respondió el pedido. Puede tener el programa sin actualizar (sin reinicio remoto).', 'urgente'),
                default => $this->cerrar($comando, ComandoReproductor::SIN_RESPUESTA, 'No volvió en 5 minutos.', 'urgente'),
            };
        }
        if ($vencidos !== []) {
            $this->doctrine->getManager('SPUI')->flush();
            $this->historial->avisar(array_map(fn(ComandoReproductor $c) => (int) $c->getReproductor()->getId(), $vencidos));
        }
        return count($vencidos);
    }

    /** @param list<string> $despues */
    private function evaluar(ComandoReproductor $comando, array $despues): void
    {
        $tardo = HistorialReproductorService::duracion((int) $comando->tardoSeg());
        $antes = $comando->getProblemasAntes();
        $comando->setProblemasDespues($despues);

        if ($despues === []) {
            $this->cerrar($comando, ComandoReproductor::COMPLETADO, $antes === []
                ? 'Volvió en ' . $tardo . ', sin problemas.'
                : 'Volvió en ' . $tardo . '. Antes: ' . self::resumen($antes) . '; ahora: sin problemas.', 'ok');
            return;
        }
        $this->cerrar($comando, ComandoReproductor::COMPLETADO,
            'Volvió en ' . $tardo . ', pero sigue: ' . self::resumen($despues) . '.', 'atencion');
    }

    private function cerrar(ComandoReproductor $comando, string $estado, string $resultado, string $nivel): void
    {
        $comando->terminar($estado, $resultado, $nivel);
        $this->historial->registrar($comando->getReproductor(), 'comando', $nivel === 'ok' ? 'info' : $nivel,
            'Reinicio ' . ($comando->esEquipo() ? 'del equipo' : 'del programa') . ': ' . lcfirst($resultado),
            ['comando_id' => $comando->getId(), 'estado' => $estado]);
    }

    /** Los problemas en una línea: los dos primeros y cuántos más. @param list<string> $problemas */
    private static function resumen(array $problemas): string
    {
        $cortos = array_map(
            static fn(string $p) => mb_strlen($p) > 90 ? rtrim(mb_substr($p, 0, 88), ' .,;') . '…' : rtrim($p, '. '),
            array_slice($problemas, 0, 2),
        );
        $mas = count($problemas) - 2;
        return lcfirst(implode('; ', $cortos)) . ($mas > 0 ? ' y ' . $mas . ' más' : '');
    }
}
