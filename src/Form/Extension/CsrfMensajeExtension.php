<?php

declare(strict_types=1);

namespace SPUI\Form\Extension;

use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * El texto que ve el usuario cuando vence el token CSRF de un formulario.
 *
 * El de Symfony decía «El token CSRF no es válido…»: un término técnico
 * (evaluación heurística N2, 15/12/2026). Pasa cuando la página quedó abierta
 * mucho tiempo, y se dice igual que en las acciones de un solo botón
 * (CsrfProtegidoTrait), que usan esta misma constante.
 *
 * Vale sólo para esta app: la registra el services.yaml de spui
 * (autoconfigure), no la capa compartida de la intranet.
 */
final class CsrfMensajeExtension extends AbstractTypeExtension
{
    public const MENSAJE = 'La página estuvo abierta mucho tiempo y, por seguridad, no se hizo el cambio. Recargá la página e intentá de nuevo.';

    public static function getExtendedTypes(): iterable
    {
        return [FormType::class];
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefault('csrf_message', self::MENSAJE);
    }
}
