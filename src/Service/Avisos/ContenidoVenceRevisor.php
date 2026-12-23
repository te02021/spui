<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;
use SPUI\Entity\Contenido;
use SPUI\Enum\TipoContenido;
use SPUI\Service\PlaylistsEnUsoService;
use SPUI\Service\PreferenciasService;

/**
 * Un QR o un cronograma en uso que vence pronto, o que venció hace menos de
 * 7 días (diciembre 2026, etapa 6b-2, categoría «Contenidos y QR»). «En uso»
 * es estar en una playlist que usa una pantalla activa o una regla activa
 * (PlaylistsEnUsoService; decisión de Mateo, 23/12/2026). Uno por cada
 * contenido, con su enlace (decisión del mismo día). La fecha es la misma que
 * decide si se muestra (Contenido::motivoNoSeMuestra()): el vencimiento del
 * QR, o el último día de vigencia del cronograma.
 */
final class ContenidoVenceRevisor implements RevisorAvisos
{
    use FechasAvisoTrait;

    public const TIPO = 'contenido_vence';

    public function __construct(
        private readonly PlaylistsEnUsoService $enUso,
        private readonly PreferenciasService $preferencias,
    ) {
    }

    public function tipo(): string { return self::TIPO; }

    public function revisar(DateTimeImmutable $ahora): iterable
    {
        $anticipacion = $this->preferencias->anticipacionMaxima();
        /** @var array<int, array{contenido: Contenido, donde: list<string>, edificios: array<string, ?int>}> $contenidos */
        $contenidos = [];
        foreach ($this->enUso->enUso($ahora) as ['playlist' => $pl, 'usos' => $usos, 'edificios' => $edificios]) {
            foreach ($pl->getItems() as $item) {
                $c = $item->getContenido();
                $contenidos[$c->getId()] ??= ['contenido' => $c, 'donde' => [], 'edificios' => []];
                $contenidos[$c->getId()]['donde'][] = '«' . $pl->getNombre() . '» (' . implode(', ', $usos) . ')';
                $contenidos[$c->getId()]['edificios'] += $edificios;
            }
        }

        foreach ($contenidos as ['contenido' => $c, 'donde' => $donde, 'edificios' => $edificios]) {
            if ($c->estaArchivado()) {
                continue;
            }
            $qr = $c->getTipo() === TipoContenido::Qr ? $c->getCodigoQr() : null;
            if ($qr !== null && $qr->isActivo() && $qr->getExpiraEn() !== null) {
                $vence = $qr->getExpiraEn();
                $cuando = self::diaYHora($vence);
                $que = 'El QR «' . $c->getTitulo() . '»';
            } elseif ($c->esCronograma() && $c->getVigenciaHasta() !== null) {
                $vence = $c->getVigenciaHasta()->setTime(0, 0)->modify('+1 day');
                $cuando = self::dia($c->getVigenciaHasta());
                $que = 'El cronograma «' . $c->getTitulo() . '»';
            } else {
                continue;
            }
            $momento = self::momentoDe($vence, $ahora, $anticipacion);
            if ($momento === null) {
                continue;
            }
            $pronto = $momento === 'pronto';
            $titulo = $qr !== null
                ? $que . ($pronto ? ' vence ' : ' venció ') . $cuando
                // El cronograma se muestra todo su último día: «terminó el» ese día, como una regla.
                : $que . ($pronto ? ' se muestra hasta ' : ' terminó ') . $cuando;
            yield new AvisoDetectado(
                clave: ($pronto ? 'contenido_vence:' : 'contenido_vencio:') . $c->getId() . ':' . $vence->format('Y-m-d\TH:i'),
                categoria: 'contenidos',
                nivel: 'atencion',
                titulo: $titulo,
                detalle: 'Está en ' . implode('; ', array_unique($donde)) . ".\n"
                    . ($pronto
                        ? 'Después deja de mostrarse solo. Si tiene que seguir, cambiale la fecha en Contenidos.'
                        : 'Ya no se muestra. Si tenía que seguir, cambiale la fecha en Contenidos.'),
                ruta: 'spui_cms_contenidos_index',
                rutaParametros: ['q' => $c->getTitulo()],
                entidadTipo: 'contenido',
                entidadId: $c->getId(),
                edificioId: PlaylistsEnUsoService::edificioUnico($edificios),
                venceEn: $vence,
            );
        }
    }
}
