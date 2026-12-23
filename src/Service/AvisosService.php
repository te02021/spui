<?php

declare(strict_types=1);

namespace SPUI\Service;

use DateTimeImmutable;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use SPUI\Entity\Aviso;
use SPUI\Entity\AvisoSilencio;
use SPUI\Repository\AvisoLecturaRepository;
use SPUI\Repository\AvisoRepository;
use SPUI\Service\Avisos\AvisoDetectado;
use SPUI\Service\Avisos\RevisorAvisos;
use SPUI\Service\Avisos\TareasDetenidasRevisor;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * El registro de avisos (diciembre 2026, etapa 4 de las notificaciones).
 *
 * revisar() junta lo que detectan los revisores (src/Service/Avisos/), abre
 * lo nuevo y cierra lo que ya no aparece. Lo corre spui:mqtt:subscribe cada
 * SPUI_INTERVALO_AVISOS_SEG (y a mano, spui:avisos:revisar). Si cambió algo,
 * publica la señal para que la campana de cada pestaña se actualice sola.
 *
 * Lo que muestra la campana es de cada usuario: leído o no (AvisoLectura).
 */
final class AvisosService
{
    /** Cada cuánto, como mucho, el panel revisa por su cuenta si las tareas automáticas corren. */
    private const REVISAR_SISTEMA_SEG = 60;

    /** @param iterable<RevisorAvisos> $revisores */
    public function __construct(
        #[AutowireIterator('spui.revisor_avisos')]
        private readonly iterable $revisores,
        private readonly AvisoRepository $avisos,
        private readonly AvisoLecturaRepository $lecturas,
        private readonly AvisoPublisherService $publisher,
        private readonly PreferenciasService $preferencias,
        private readonly ManagerRegistry $doctrine,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Abre lo nuevo y cierra lo que ya no está. Con $tipos, sólo esos
     * revisores, y sólo cierra los suyos. Un revisor que falla no frena a los
     * demás, y lo suyo no se cierra (no se sabe si sigue pasando).
     *
     * @param list<string>|null $tipos
     * @return array{abiertos: int, cerrados: int}
     */
    public function revisar(?DateTimeImmutable $ahora = null, ?array $tipos = null): array
    {
        $ahora ??= new DateTimeImmutable();
        $detectados = [];
        $revisados = [];
        foreach ($this->revisores as $revisor) {
            if ($tipos !== null && !in_array($revisor->tipo(), $tipos, true)) {
                continue;
            }
            try {
                foreach ($revisor->revisar($ahora) as $d) {
                    $detectados[$d->clave] = [$revisor->tipo(), $d];
                }
                $revisados[] = $revisor->tipo();
            } catch (\Throwable $e) {
                $this->logger->error('SPUI: el revisor de avisos {tipo} falló: {msg}', ['tipo' => $revisor->tipo(), 'msg' => $e->getMessage()]);
            }
        }
        if ($revisados === []) {
            return ['abiertos' => 0, 'cerrados' => 0];
        }

        $em = $this->doctrine->getManager('SPUI');
        $abiertos = $this->avisos->abiertosPorClave($revisados);
        $nuevos = $cerrados = 0;
        foreach ($detectados as $clave => [$tipo, $d]) {
            if (isset($abiertos[$clave])) {
                // Sigue: se actualiza el texto (la temperatura, cuántos intentos),
                // sin avisar a nadie: no es un aviso nuevo.
                $this->volcar($abiertos[$clave], $d);
                continue;
            }
            $aviso = new Aviso($tipo, $clave, $ahora);
            $this->volcar($aviso, $d);
            $em->persist($aviso);
            $nuevos++;
        }
        foreach ($abiertos as $clave => $aviso) {
            if (!isset($detectados[$clave])) {
                $aviso->cerrar($ahora);
                $cerrados++;
            }
        }
        $em->flush();

        if ($nuevos + $cerrados > 0) {
            $this->publisher->avisar($this->avisos->version());
        }
        return ['abiertos' => $nuevos, 'cerrados' => $cerrados];
    }

    /**
     * Las tareas automáticas corren dentro del mismo proceso que revisa los
     * avisos: si se detiene, nadie abriría ese aviso. Por eso lo revisa
     * también el panel, cuando lo pide un navegador, como mucho una vez por
     * minuto para todos.
     */
    public function revisarSistema(): void
    {
        $this->cache->get('spui.avisos.revision_sistema', function (ItemInterface $item): bool {
            $item->expiresAfter(self::REVISAR_SISTEMA_SEG);
            $this->revisar(null, [TareasDetenidasRevisor::TIPO]);
            return true;
        });
    }

    /** Cuántos avisos abiertos hay que este usuario no ve por sus preferencias (para decírselo en la campana). */
    public function ocultosPara(int $usuarioId): int
    {
        // Un «vence pronto» más lejos que la anticipación de este usuario no
        // está oculto: todavía no le toca (etapa 6b-2).
        $pref = $this->preferencias->paraUsuario($usuarioId);
        return count(array_filter($this->avisos->visibles(),
            fn(Aviso $a) => !$this->preferencias->visiblePara($a, $pref) && !$this->preferencias->todaviaNo($a, $pref)));
    }

    /** @return array{no_leidos: int, urgentes: int, v: int} lo que muestra el número de la campana */
    public function contadorPara(int $usuarioId): array
    {
        $noLeidos = $urgentes = 0;
        foreach ($this->panelPara($usuarioId) as [$aviso, $leido]) {
            if (!$leido) {
                $noLeidos++;
                $urgentes += $aviso->esUrgente() ? 1 : 0;
            }
        }
        return ['no_leidos' => $noLeidos, 'urgentes' => $urgentes, 'v' => $this->avisos->version()];
    }

    /**
     * Los avisos abiertos y sin silenciar que este usuario eligió ver (sus
     * preferencias: categorías y edificios), sin leer primero (y dentro, los
     * urgentes primero y los más nuevos arriba).
     *
     * @return list<array{0: Aviso, 1: bool}> el aviso y si este usuario lo leyó
     */
    public function panelPara(int $usuarioId): array
    {
        $pref = $this->preferencias->paraUsuario($usuarioId);
        $visibles = array_values(array_filter($this->avisos->visibles(), fn(Aviso $a) => $this->preferencias->visiblePara($a, $pref)));
        $leidos = $this->lecturas->leidosPor($usuarioId, array_map(static fn(Aviso $a) => (int) $a->getId(), $visibles));
        $filas = array_map(static fn(Aviso $a) => [$a, isset($leidos[$a->getId()])], $visibles);
        usort($filas, static fn(array $x, array $y) => (int) $x[1] <=> (int) $y[1]);   // estable: conserva el orden de visibles()
        return $filas;
    }

    /**
     * Marca como leídos y, si cambió algo, avisa a las otras pestañas y
     * navegadores de ESE usuario (22/12/2026: en la prueba en la VM, el
     * segundo navegador seguía mostrando el número).
     *
     * @param list<int>|null $avisoIds null = todos los que ve hoy (según sus preferencias)
     */
    public function marcarLeidos(int $usuarioId, ?array $avisoIds = null, ?string $pestana = null): int
    {
        $avisoIds ??= array_map(static fn(array $f) => (int) $f[0]->getId(), $this->panelPara($usuarioId));
        $n = $this->lecturas->marcar($usuarioId, $avisoIds);
        if ($n > 0) {
            $this->publisher->avisar($this->avisos->version(), $usuarioId, $pestana);
        }
        return $n;
    }

    /**
     * Silencia un aviso abierto, para todos y con su motivo (etapa 6a; decisión
     * de Mateo, 15/12/2026). Sale de la campana de todos en el momento.
     * Devuelve false si ya estaba cerrado o silenciado: no cambia nada.
     */
    public function silenciar(Aviso $aviso, int $usuarioId, string $quien, string $motivo): bool
    {
        if (!$aviso->estaAbierto() || $aviso->estaSilenciado()) {
            return false;
        }
        $ahora = new DateTimeImmutable();
        $aviso->silenciar($ahora, $usuarioId, $motivo);
        $this->guardarSilencio(new AvisoSilencio($aviso, AvisoSilencio::SILENCIAR, $motivo, $usuarioId, $quien, $ahora));
        return true;
    }

    /** Vuelve a la campana un aviso silenciado que sigue abierto. False si no había nada que quitar. */
    public function quitarSilencio(Aviso $aviso, int $usuarioId, string $quien): bool
    {
        if (!$aviso->estaAbierto() || !$aviso->estaSilenciado()) {
            return false;
        }
        $aviso->quitarSilencio();
        $this->guardarSilencio(new AvisoSilencio($aviso, AvisoSilencio::QUITAR, null, $usuarioId, $quien, new DateTimeImmutable()));
        return true;
    }

    private function guardarSilencio(AvisoSilencio $s): void
    {
        $em = $this->doctrine->getManager('SPUI');
        $em->persist($s);
        $em->flush();
        // La campana de todos, y la página Avisos abierta en otro navegador.
        $this->publisher->avisar($this->avisos->version());
    }

    /**
     * Guardó sus preferencias: las otras pestañas y navegadores de ESE usuario
     * vuelven a pedir el número, que puede haber cambiado (etapa 5). Es la misma
     * señal que «marcar leído».
     */
    public function preferenciasCambiaron(int $usuarioId): void
    {
        $this->publisher->avisar($this->avisos->version(), $usuarioId);
    }

    private function volcar(Aviso $aviso, AvisoDetectado $d): void
    {
        $aviso->setCategoria($d->categoria)
            ->setNivel($d->nivel)
            ->setTitulo($d->titulo)
            ->setDetalle($d->detalle)
            ->setEnlace($d->ruta, $d->rutaParametros)
            ->setEntidad($d->entidadTipo, $d->entidadId)
            ->setEdificioId($d->edificioId)
            ->setVenceEn($d->venceEn);
    }
}
