<?php

declare(strict_types=1);

namespace SPUI\Form;

use SPUI\Entity\Aviso;
use SPUI\Entity\Edificio;
use SPUI\Entity\PreferenciaNotificacion;
use SPUI\Service\PreferenciasService;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TimeType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Range;

/**
 * Las preferencias de avisos de un usuario (diciembre 2026, etapa 5): qué
 * categorías ve en la campana y de qué edificios. Los campos no se mapean
 * directo (la entidad guarda un mapa por categoría y una lista de ids): los
 * vuelca NotificacionesCmsController::guardar().
 */
final class PreferenciaNotificacionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var PreferenciaNotificacion $p */
        $p = $options['data'] ?? new PreferenciaNotificacion(0);

        foreach (PreferenciasService::CATEGORIAS_CON_AVISOS as $cat) {
            $builder->add('cat_' . $cat, CheckboxType::class, [
                'label'    => Aviso::CATEGORIAS[$cat],
                'mapped'   => false,
                'required' => false,
                'data'     => $p->verEnCampana($cat),
            ]);
        }

        $builder
            ->add('ambito', ChoiceType::class, [
                'label'    => 'De qué edificios',
                'mapped'   => false,
                'expanded' => true,
                'choices'  => ['Todos los edificios' => 'todos', 'Sólo estos edificios' => 'elegir'],
                'data'     => $p->todosLosEdificios() ? 'todos' : 'elegir',
                'invalid_message' => 'Elegí «Todos los edificios» o «Sólo estos edificios».',
                'constraints'     => [new NotBlank(message: 'Elegí «Todos los edificios» o «Sólo estos edificios».')],
            ])
            ->add('edificios', EntityType::class, [
                'label'        => 'Edificios',
                'mapped'       => false,
                'required'     => false,
                'expanded'     => true,
                'multiple'     => true,
                'class'        => Edificio::class,
                'em'           => 'SPUI',
                'choice_label' => fn(Edificio $e) => $e->getNombre(),
                'choice_value' => fn(?Edificio $e) => $e?->getId(),
            ])
            // Etapa 6b-2: cuántos días antes aparece lo que vence.
            ->add('anticipacionDias', IntegerType::class, [
                'label'           => 'Avisarme',
                'label_attr'      => ['class' => 'unraf-form-label'],
                'invalid_message' => 'Ingresá una cantidad entera de días, sin decimales.',
                'attr'            => [
                    'class'     => 'unraf-form-control',
                    'min'       => 1,
                    'max'       => PreferenciaNotificacion::ANTICIPACION_MAXIMA,
                    'step'      => 1,
                    'inputmode' => 'numeric',
                    'data-spui-entero' => '1',
                ],
                'constraints'     => [
                    new NotBlank(message: 'Indicá con cuántos días de anticipación.'),
                    new Range(notInRangeMessage: 'Elegí entre {{ min }} y {{ max }} días.', min: 1, max: PreferenciaNotificacion::ANTICIPACION_MAXIMA),
                ],
            ]);
        // Los edificios ya elegidos los marca el controller (setData), con los
        // Edificio de la base.

        // Con «Sólo estos edificios», al menos uno: el error va debajo del campo.
        // Correo (etapa 8, diseño de Mateo del 23/12/2026).
        $builder
            ->add('correoActivo', CheckboxType::class, ['label' => 'Recibir correos', 'required' => false])
            ->add('correoUrgentes', CheckboxType::class, ['label' => 'Lo urgente, en el momento', 'required' => false])
            ->add('diarioHora', TimeType::class, [
                'label'        => 'A qué hora',
                'label_attr'   => ['class' => 'unraf-form-label'],
                'widget'       => 'single_text',
                'input'        => 'string',
                'input_format' => 'H:i',
                'attr'         => ['class' => 'unraf-form-control'],
                'invalid_message' => 'Elegí una hora válida.',
                'constraints'  => [new NotBlank(message: 'Elegí a qué hora te llega el reporte diario.')],
            ])
            ->add('diarioDias', ChoiceType::class, [
                'label'    => 'Qué días',
                'mapped'   => false,
                'required' => false,
                'multiple' => true,
                'expanded' => true,
                'choices'  => ['Lunes' => 1, 'Martes' => 2, 'Miércoles' => 3, 'Jueves' => 4, 'Viernes' => 5, 'Sábado' => 6, 'Domingo' => 7],
                'data'     => $p->getDiarioDias(),
            ]);
        // Reporte semanal (etapa 9).
        $builder
            ->add('semanalActivo', CheckboxType::class, ['label' => 'Reporte semanal', 'required' => false])
            ->add('semanalDia', ChoiceType::class, [
                'label'    => 'Qué día',
                'expanded' => true,
                'multiple' => false,
                'placeholder' => false,
                'choices'  => ['Lunes' => 1, 'Martes' => 2, 'Miércoles' => 3, 'Jueves' => 4, 'Viernes' => 5, 'Sábado' => 6, 'Domingo' => 7],
                'invalid_message' => 'Elegí un día de la semana.',
            ])
            ->add('semanalHora', TimeType::class, [
                'label'        => 'A qué hora',
                'label_attr'   => ['class' => 'unraf-form-label'],
                'widget'       => 'single_text',
                'input'        => 'string',
                'input_format' => 'H:i',
                'attr'         => ['class' => 'unraf-form-control'],
                'invalid_message' => 'Elegí una hora válida.',
                'constraints'  => [new NotBlank(message: 'Elegí a qué hora te llega el reporte semanal.')],
            ]);
        foreach (PreferenciasService::CATEGORIAS_CON_AVISOS as $cat) {
            $builder->add('correo_' . $cat, CheckboxType::class, [
                'label'    => Aviso::CATEGORIAS[$cat],
                'mapped'   => false,
                'required' => false,
                'data'     => $p->verEnCorreo($cat),
            ]);
        }

        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $e): void {
            $form = $e->getForm();
            if ($form->get('correoActivo')->getData() && count($form->get('diarioDias')->getData() ?? []) === 0) {
                $form->get('diarioDias')->addError(new FormError('Elegí al menos un día para el reporte diario.'));
            }
            if ($form->get('ambito')->getData() === 'elegir' && count($form->get('edificios')->getData() ?? []) === 0) {
                $form->get('edificios')->addError(new FormError('Elegí al menos un edificio, o «Todos los edificios».'));
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => PreferenciaNotificacion::class]);
    }
}
