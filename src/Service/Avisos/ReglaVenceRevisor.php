<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;
use SPUI\Repository\ProgramacionRepository;
use SPUI\Service\PreferenciasService;

/**
 * Una regla de Programación activa que termina pronto, o que terminó hace
 * menos de 7 días (diciembre 2026, etapa 6b-2, categoría «Programación»).
 * Sólo las activas: una desactivada no se muestra (decisión de Mateo,
 * 23/12/2026: sólo avisa lo que está en uso). «Pronto» se abre con la
 * anticipación más larga de alguien y cada usuario lo ve dentro de la suya
 * (Aviso::venceEn). Al vencer, el «pronto» se cierra y se abre «terminó»,
 * con otra clave: llega de nuevo, porque la fecha pudo estar lejos y la
 * gente se olvida (decisión del 15/12/2026).
 */
final class ReglaVenceRevisor implements RevisorAvisos
{
    use DatosPantallaTrait;
    use FechasAvisoTrait;

    public const TIPO = 'regla_vence';

    public function __construct(
        private readonly ProgramacionRepository $programaciones,
        private readonly PreferenciasService $preferencias,
    ) {
    }

    public function tipo(): string { return self::TIPO; }

    public function revisar(DateTimeImmutable $ahora): iterable
    {
        $anticipacion = $this->preferencias->anticipacionMaxima();
        foreach ($this->programaciones->findAll() as $r) {
            if (!$r->isActivo() || $r->getFechaFin() === null) {
                continue;
            }
            $ultimoDia = $r->getFechaFin()->setTime(0, 0);
            $vence = $ultimoDia->modify('+1 day');   // se muestra todo su último día
            $momento = self::momentoDe($vence, $ahora, $anticipacion);
            if ($momento === null) {
                continue;
            }
            $playlist = $r->getPlaylist()?->getNombre();
            $deQue = 'La regla ' . ($playlist !== null ? 'de «' . $playlist . '»' : 'sin playlist');
            $pronto = $momento === 'pronto';
            yield new AvisoDetectado(
                clave: ($pronto ? 'regla_vence:' : 'regla_vencio:') . $r->getId() . ':' . $ultimoDia->format('Y-m-d'),
                categoria: 'programacion',
                nivel: 'atencion',
                titulo: $deQue . ($pronto ? ' termina ' : ' terminó ') . self::dia($ultimoDia),
                detalle: 'Es para ' . self::alcanceDe($r) . '. '
                    . ($pronto
                        ? 'Se muestra hasta ese día inclusive; después, sus pantallas vuelven a lo que muestran sin ella.' . "\n" . 'Si tiene que seguir, cambiale la fecha de fin.'
                        : 'Ya no se muestra.' . "\n" . 'Si tenía que seguir, cambiale la fecha de fin; si no, desactivala o eliminala.'),
                ruta: 'spui_cms_programacion_index',
                rutaParametros: $playlist !== null ? ['q' => $playlist] : [],
                entidadTipo: 'programacion',
                entidadId: $r->getId(),
                edificioId: self::edificioDeRegla($r),
                venceEn: $vence,
            );
        }
    }
}
