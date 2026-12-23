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
 * El resultado va al modal del reinicio, que abre el chip de la tarjeta (ComandoReproductor::avisoTexto, templates/reproductores/_reinicio_detalle.html.twig)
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

    /** La Pi confirma el pedido en segundos: sin confirmar en este tiempo, se avisa. */
    public const CONFIRMAR_SEG = 60;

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
        $em = $this->doctrine->getManager('SPUI');
        $con = $em->getConnection();

        // Los controles y el alta, con la fila del reproductor bloqueada: si
        // dos personas aprietan a la vez, el segundo pedido espera al primero
        // y ve que ya hay uno en curso (18/12/2026). Sin esto, los dos podían
        // pasar el control antes de que ninguno se guardara.
        $con->beginTransaction();
        try {
            $con->executeQuery('SELECT id FROM reproductor WHERE id = ? FOR UPDATE', [$reproductor->getId()]);
            $ultimo = $this->repo->ultimo($reproductor);
            $rechazo = null;
            if ($ultimo !== null && $ultimo->enCurso()) {
                $rechazo = 'Ya hay un reinicio de «' . $host . '» en curso. Esperá a que vuelva: el chip de su tarjeta muestra cómo avanza.';
            } elseif ($ultimo !== null && ($hace = time() - $ultimo->getPedidoEn()->getTimestamp()) < self::ESPERA_ENTRE_PEDIDOS_SEG) {
                $rechazo = 'A «' . $host . '» se le pidió un reinicio hace ' . HistorialReproductorService::duracion($hace)
                    . '. Esperá ' . HistorialReproductorService::duracion(self::ESPERA_ENTRE_PEDIDOS_SEG - $hace) . ' para pedir otro.';
            }
            if ($rechazo !== null) {
                $con->rollBack();
                return ['ok' => false, 'tipo' => 'warning', 'mensaje' => $rechazo];
            }

            $comando = (new ComandoReproductor($reproductor, $accion))
                ->setPedidoPor($pedidoPor)
                ->setProblemasAntes($reproductor->getDiagnostico());
            $em->persist($comando);
            $em->flush();   // el id viaja en el mensaje
            $con->commit();
        } catch (\Throwable $e) {
            if ($con->isTransactionActive()) {
                $con->rollBack();
            }
            throw $e;
        }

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
            . ' La pantalla queda en negro mientras tanto. El chip «Reinicio en curso» de su tarjeta muestra cómo avanza.'];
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
            if ($comando === null || $comando->getReproductor()->getId() !== $reproductor->getId()) {
                continue;
            }
            $estado = (string) ($e->getDatos()['estado'] ?? '');
            // Se había dado por no confirmado (la confirmación llegó tarde,
            // por ejemplo con los eventos que la Pi juntó sin red): se reabre,
            // para no dejar en rojo un reinicio que sí ocurrió.
            if ($comando->getEstado() === ComandoReproductor::SIN_RESPUESTA
                && ($e->getTipo() === 'arranque' || $estado === ComandoReproductor::RECIBIDO)) {
                $comando->reabrir(ComandoReproductor::ENVIADO);
                $this->historial->registrar($reproductor, 'comando', 'info',
                    'La Pi confirmó tarde el reinicio ' . ($comando->esEquipo() ? 'del equipo' : 'del programa') . ': se vuelve a esperar el resultado.',
                    ['comando_id' => $comando->getId(), 'estado' => 'reabierto']);
            }
            if (!$comando->enCurso()) {
                continue;
            }
            if ($e->getTipo() === 'arranque') {
                // La hora del arranque es la de la Pi; si llegó aproximada o
                // antes del pedido (reloj sin confirmar), la de llegada.
                $volvio = $e->isHoraAproximada() || $e->getOcurridoEn() < $comando->getPedidoEn()
                    ? $e->getRecibidoEn() : $e->getOcurridoEn();
                $comando->setEstado(ComandoReproductor::VOLVIO)->setVolvioEn($volvio);
                $cambio = true;
            } elseif ($e->getTipo() === 'comando' && $estado === ComandoReproductor::RECIBIDO
                && $comando->getEstado() === ComandoReproductor::ENVIADO) {
                // La hora es la de la Pi: si su reloj va un poco atrás, el
                // «recibido» quedaba antes del pedido (21/12/2026, 1 s).
                $recibido = $e->getOcurridoEn() < $comando->getPedidoEn() ? $comando->getPedidoEn() : $e->getOcurridoEn();
                $comando->setEstado(ComandoReproductor::RECIBIDO)->setRecibidoEn($recibido);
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
        // La Pi da señal pero no confirmó el pedido: no le llegó o no lo entiende.
        $ultimo = $this->repo->ultimo($reproductor);
        if ($ultimo !== null && $ultimo->getEstado() === ComandoReproductor::ENVIADO
            && time() - $ultimo->getPedidoEn()->getTimestamp() >= self::CONFIRMAR_SEG) {
            $this->noConfirmo($ultimo);
            $cerro = true;
        }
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
        // Sin confirmar en un minuto (la Pi lo confirma en segundos) y, ya
        // confirmados, sin volver en 5 minutos.
        $vencidos = array_merge(
            $this->repo->pedidosAntesDe([ComandoReproductor::ENVIADO], new DateTimeImmutable(sprintf('-%d seconds', self::CONFIRMAR_SEG))),
            $this->repo->pedidosAntesDe([ComandoReproductor::RECIBIDO, ComandoReproductor::VOLVIO], new DateTimeImmutable(sprintf('-%d seconds', self::SIN_RESPUESTA_SEG))),
        );
        $cerrados = [];
        foreach ($vencidos as $comando) {
            // Uno que acaba de volver (un pedido viejo que se confirmó tarde)
            // espera su minuto como cualquier otro: al arrancar, la Pi todavía
            // no detectó la pantalla y se compararía con un diagnóstico vacío
            // (21/12/2026). Lo cierra el heartbeat o la próxima vuelta.
            if ($comando->getEstado() === ComandoReproductor::VOLVIO
                && time() - $comando->getVolvioEn()->getTimestamp() < self::COMPARAR_TRAS_SEG) {
                continue;
            }
            $cerrados[] = $comando;
            match ($comando->getEstado()) {
                // Volvió pero no mandó otro heartbeat: se compara con lo último que se sabe.
                ComandoReproductor::VOLVIO => $this->evaluar($comando, $comando->getReproductor()->getDiagnostico()),
                ComandoReproductor::ENVIADO => $this->noConfirmo($comando),
                default => $this->cerrar($comando, ComandoReproductor::SIN_RESPUESTA, 'No volvió en 5 minutos.', 'urgente'),
            };
        }
        if ($cerrados !== []) {
            $this->doctrine->getManager('SPUI')->flush();
            $this->historial->avisar(array_map(fn(ComandoReproductor $c) => (int) $c->getReproductor()->getId(), $cerrados));
        }
        return count($cerrados);
    }

    private function noConfirmo(ComandoReproductor $comando): void
    {
        $this->cerrar($comando, ComandoReproductor::SIN_RESPUESTA,
            // En lenguaje común y sin remitir a la documentación: lo lee quien
            // usa el panel (20/12/2026). El diagnóstico técnico está en 11 §9.
            'La Pi no confirmó el pedido en un minuto: puede que no se haya reiniciado. Lo más común es que haya perdido '
            . 'la conexión con el servidor; si vuelve y lo confirma, esto se actualiza solo.', 'urgente');
    }

    /**
     * El resultado, al minuto de volver. Sólo cuentan los problemas NUEVOS: uno
     * que ya estaba antes del reinicio (el TV sin HDMI-CEC) no lo causó el
     * reinicio y no lo pone en ámbar (decisión de Mateo, 20/12/2026). Las
     * listas completas (nuevos, los que siguen, los resueltos) se ven en el
     * modal del reinicio; acá van completas también, nunca recortadas.
     *
     * @param list<string> $despues
     */
    private function evaluar(ComandoReproductor $comando, array $despues): void
    {
        // El mismo formato que el modal («5 min 26 s»), no el redondeado del Historial.
        $tardo = $comando->tardoTexto() ?? '0 s';
        $comando->setProblemasDespues($despues);
        $nuevos = $comando->problemasNuevos();
        $siguen = count($comando->problemasQueSiguen());

        if ($nuevos === []) {
            // "Informados": la Pi sólo dice lo que detecta; una pantalla en
            // negro que no detecta no aparece acá (18/12/2026).
            $this->cerrar($comando, ComandoReproductor::COMPLETADO,
                'Volvió en ' . $tardo . ', sin problemas nuevos.'
                . ($siguen > 0 ? ' ' . ($siguen === 1 ? 'Sigue 1 que ya estaba antes del pedido.' : 'Siguen ' . $siguen . ' que ya estaban antes del pedido.') : '')
                . ' Conviene mirar la pantalla: la Pi sólo informa lo que detecta.', 'ok');
            return;
        }
        $lista = implode('; ', array_map(static fn(string $p) => rtrim(trim($p), '. '), $nuevos));
        $this->cerrar($comando, ComandoReproductor::COMPLETADO,
            'Volvió en ' . $tardo . ', con ' . (count($nuevos) === 1 ? 'un problema nuevo' : count($nuevos) . ' problemas nuevos')
            . ': ' . lcfirst($lista) . '.', 'atencion');
    }

    private function cerrar(ComandoReproductor $comando, string $estado, string $resultado, string $nivel): void
    {
        $comando->terminar($estado, $resultado, $nivel);
        $this->historial->registrar($comando->getReproductor(), 'comando', $nivel === 'ok' ? 'info' : $nivel,
            'Reinicio ' . ($comando->esEquipo() ? 'del equipo' : 'del programa') . ': ' . lcfirst($resultado),
            ['comando_id' => $comando->getId(), 'estado' => $estado]);
    }
}
