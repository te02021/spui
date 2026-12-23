<?php

declare(strict_types=1);

namespace SPUI\Service\Avisos;

use DateTimeImmutable;
use SPUI\Entity\ComandoReproductor;
use SPUI\Repository\ComandoReproductorRepository;
use SPUI\Repository\ReproductorRepository;

/**
 * Un reinicio pedido desde el panel que terminó mal (diciembre 2026, etapa
 * 6b-1, categoría «Acciones remotas»): no volvió, volvió con problemas
 * nuevos, la Pi no lo confirmó o no lo pudo hacer. Es el mismo criterio que
 * el chip de la tarjeta del reproductor (ComandoReproductor::puedeMarcarVisto),
 * y se cierra igual: con «Entendido», para todos (decisión de Mateo,
 * 22/12/2026). Un pedido nuevo que también termina mal es un aviso nuevo.
 */
final class ReinicioResultadoRevisor implements RevisorAvisos
{
    use DatosReproductorTrait;

    public const TIPO = 'reinicio_resultado';

    public function __construct(
        private readonly ReproductorRepository $reproductores,
        private readonly ComandoReproductorRepository $comandos,
    ) {
    }

    public function tipo(): string { return self::TIPO; }

    public function revisar(DateTimeImmutable $ahora): iterable
    {
        $porId = [];
        foreach ($this->reproductores->findAll() as $r) {
            $porId[(int) $r->getId()] = $r;
        }
        foreach ($this->comandos->ultimosDe(array_keys($porId)) as $id => $c) {
            if (!$c->puedeMarcarVisto()) {
                continue;
            }
            $r = $porId[$id];
            $noVolvio = $c->getEstado() === ComandoReproductor::SIN_RESPUESTA && ($c->getRecibidoEn() !== null || $c->getVolvioEn() !== null);
            [$que, $nivel] = match (true) {
                $c->getEstado() === ComandoReproductor::FALLO => ['no pudo hacer el reinicio', 'atencion'],
                $c->getEstado() === ComandoReproductor::SIN_RESPUESTA && !$noVolvio => ['no confirmó el reinicio', 'atencion'],
                $noVolvio => ['no volvió del reinicio', 'urgente'],
                default => ['volvió del reinicio con problemas nuevos', 'urgente'],
            };
            [$ruta, $param] = self::enlaceA($r);
            yield new AvisoDetectado(
                clave: self::TIPO . ':' . $id . ':' . $c->getId(),
                categoria: 'acciones',
                nivel: $nivel,
                titulo: '«' . $r->getHostname() . '» ' . $que,
                detalle: 'Reinicio ' . ($c->esEquipo() ? 'del equipo' : 'del programa') . ' pedido el ' . $c->getPedidoEn()->format('d/m') . ' a las ' . $c->getPedidoEn()->format('H:i') . '.'
                    . ($c->getResultado() ? ' ' . $c->getResultado() : '') . "\n"
                    . 'El detalle está en el chip de su tarjeta, en Reproductores: «Entendido» cierra este aviso para todos.',
                ruta: $ruta,
                rutaParametros: $param,
                entidadTipo: 'reproductor',
                entidadId: $id,
                edificioId: self::edificioDe($r),
            );
        }
    }
}
