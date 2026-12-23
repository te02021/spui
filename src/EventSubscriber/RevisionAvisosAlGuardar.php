<?php

declare(strict_types=1);

namespace SPUI\EventSubscriber;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\UnitOfWork;
use Psr\Log\LoggerInterface;
use SPUI\Entity\AlertaEmergencia;
use SPUI\Entity\CodigoQr;
use SPUI\Entity\ComandoReproductor;
use SPUI\Entity\Contenido;
use SPUI\Entity\Edificio;
use SPUI\Entity\Pantalla;
use SPUI\Entity\Playlist;
use SPUI\Entity\PlaylistItem;
use SPUI\Entity\PreferenciaNotificacion;
use SPUI\Entity\Programacion;
use SPUI\Entity\ProgramacionEnergetica;
use SPUI\Entity\Reproductor;
use SPUI\Entity\Ubicacion;
use SPUI\Service\Avisos\AlertaLargaRevisor;
use SPUI\Service\Avisos\AlertaVenceRevisor;
use SPUI\Service\Avisos\ContenidoVenceRevisor;
use SPUI\Service\Avisos\PantallaSinContenidoRevisor;
use SPUI\Service\Avisos\PantallaSinRespaldoRevisor;
use SPUI\Service\Avisos\PlaylistSinVigentesRevisor;
use SPUI\Service\Avisos\ReglaSinPantallasRevisor;
use SPUI\Service\Avisos\ReglaVenceRevisor;
use SPUI\Service\Avisos\ReinicioResultadoRevisor;
use SPUI\Service\Avisos\ReproductorSinActualizarRevisor;
use SPUI\Service\AvisosService;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Los avisos que dependen de lo que se guarda en el panel se revisan en el
 * momento, no al minuto (diciembre 2026, etapa 6b-1): asignar una playlist de
 * respaldo cierra «sin playlist de respaldo» al guardar, y «Entendido» en un
 * reinicio cierra su aviso junto con el chip.
 *
 * En cada flush se anota qué tipos de avisos tocó lo guardado; al terminar
 * el pedido (kernel.terminate, ya con la respuesta enviada) se revisan sólo
 * esos. No dentro del flush: revisar guarda avisos, y un flush dentro de otro
 * no se puede. En la consola no hay kernel.terminate: el proceso de fondo
 * revisa todo cada SPUI_INTERVALO_AVISOS_SEG igual.
 */
#[AsDoctrineListener(event: Events::onFlush, connection: 'spui')]
#[AsEventListener(event: KernelEvents::TERMINATE)]
final class RevisionAvisosAlGuardar
{
    /** Lo que decide qué muestra una pantalla, o a qué pantallas llega algo. */
    private const DE_CONTENIDO = [Pantalla::class, Playlist::class, PlaylistItem::class, Programacion::class,
        Contenido::class, CodigoQr::class, ProgramacionEnergetica::class, Ubicacion::class, Edificio::class];
    private const TIPOS_DE_CONTENIDO = [PantallaSinContenidoRevisor::TIPO, PantallaSinRespaldoRevisor::TIPO,
        PlaylistSinVigentesRevisor::TIPO, ReglaSinPantallasRevisor::TIPO, ReglaVenceRevisor::TIPO, ContenidoVenceRevisor::TIPO];
    /** Una anticipación más larga abre antes los «vence pronto» de todos (etapa 6b-2). */
    private const TIPOS_DE_VENCIMIENTO = [ReglaVenceRevisor::TIPO, ContenidoVenceRevisor::TIPO];
    private const TIPOS_DE_ALERTAS = [AlertaLargaRevisor::TIPO, AlertaVenceRevisor::TIPO];

    /** @var array<string, true> */
    private array $tipos = [];

    public function __construct(
        // Un closure y no el servicio: AvisosService trae a todos los
        // revisores, y este oyente se crea junto con el EntityManager que ellos
        // usan. Se pide recién al revisar.
        /** @var \Closure(): AvisosService */
        #[AutowireServiceClosure(AvisosService::class)]
        private readonly \Closure $avisos,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $uow = $args->getObjectManager()->getUnitOfWork();
        foreach ([$uow->getScheduledEntityInsertions(), $uow->getScheduledEntityUpdates(), $uow->getScheduledEntityDeletions()] as $entidades) {
            foreach ($entidades as $e) {
                $this->anotar($e, $uow);
            }
        }
    }

    public function onKernelTerminate(): void
    {
        if ($this->tipos === []) {
            return;
        }
        $tipos = array_keys($this->tipos);
        $this->tipos = [];
        try {
            ($this->avisos)()->revisar(null, $tipos);
        } catch (\Throwable $e) {
            $this->logger->error('SPUI: no se pudieron revisar los avisos al guardar: {msg}', ['msg' => $e->getMessage()]);
        }
    }

    private function anotar(object $e, UnitOfWork $uow): void
    {
        if ($e instanceof AlertaEmergencia) {
            foreach (self::TIPOS_DE_ALERTAS as $t) {
                $this->tipos[$t] = true;
            }
            return;
        }
        if ($e instanceof PreferenciaNotificacion) {
            foreach (self::TIPOS_DE_VENCIMIENTO as $t) {
                $this->tipos[$t] = true;
            }
            return;
        }
        if ($e instanceof ComandoReproductor) {
            $this->tipos[ReinicioResultadoRevisor::TIPO] = true;
            return;
        }
        if ($e instanceof Reproductor) {
            // Sólo cuando sincroniza (no en cada heartbeat): cierra «no actualiza su contenido».
            if (array_key_exists('ultimoSync', $uow->getEntityChangeSet($e))) {
                $this->tipos[ReproductorSinActualizarRevisor::TIPO] = true;
            }
            return;
        }
        foreach (self::DE_CONTENIDO as $clase) {
            if ($e instanceof $clase) {
                foreach (self::TIPOS_DE_CONTENIDO as $t) {
                    $this->tipos[$t] = true;
                }
                return;
            }
        }
    }
}
