<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Detecta una clase de aviso (diciembre 2026). AvisosService junta lo que
 * devuelven todos, abre lo nuevo y cierra lo que ya no aparece: un revisor
 * sólo dice qué pasa AHORA, no guarda nada. Agregar un tipo de aviso es
 * agregar una clase que implemente esto.
 */
#[AutoconfigureTag('spui.revisor_avisos')]
interface RevisorAvisos
{
    /** El tipo de los avisos que abre (reproductor_desconectado, …): cierra sólo los suyos. */
    public function tipo(): string;

    /** @return iterable<AvisoDetectado> */
    public function revisar(DateTimeImmutable $ahora): iterable;
}
