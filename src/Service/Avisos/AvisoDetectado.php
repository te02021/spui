<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;
use SPUI\Entity\Aviso;

/**
 * Lo que encontró un revisor: una situación que tiene que estar avisada. La
 * clave la identifica (no se abren dos iguales a la vez). Los textos van en
 * español, sin jerga técnica: los lee quien usa el panel.
 */
final class AvisoDetectado
{
    /** @param array<string, mixed> $rutaParametros */
    public function __construct(
        public readonly string $clave,
        public readonly string $categoria,
        public readonly string $nivel,
        public readonly string $titulo,
        public readonly ?string $detalle = null,
        public readonly ?string $ruta = null,
        public readonly array $rutaParametros = [],
        public readonly ?string $entidadTipo = null,
        public readonly ?int $entidadId = null,
        public readonly ?int $edificioId = null,
        /** Cuándo vence lo que avisa (6b-2): futuro es «vence pronto», y cada usuario lo ve dentro de su anticipación. */
        public readonly ?DateTimeImmutable $venceEn = null,
    ) {
        if (!isset(Aviso::CATEGORIAS[$categoria]) || !isset(Aviso::NIVELES[$nivel])) {
            throw new \InvalidArgumentException(sprintf('Aviso %s: categoría o nivel desconocido (%s, %s).', $clave, $categoria, $nivel));
        }
    }
}
