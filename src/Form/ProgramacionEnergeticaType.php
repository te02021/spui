<?php

declare(strict_types=1);

namespace SPUI\Form;

use SPUI\Entity\ProgramacionEnergetica;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\RangeType;
use Symfony\Component\Form\Extension\Core\Type\TimeType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Range;

/**
 * Horario de encendido/apagado y brillo de una pantalla para un día concreto.
 *
 * El día no se edita acá: viene fijado por la fila de la grilla semanal desde
 * la que se abre el formulario (una regla por pantalla y día, ver el unique
 * constraint uq_pantalla_dia).
 */
class ProgramacionEnergeticaType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            // "Encendida en un horario" o "Apagada todo el día" (15/12/2026): un día sin
            // regla queda siempre encendido, así que no había forma de apagar un fin de
            // semana entero. No se guarda aparte: apagada son las horas 00:00 a 00:00
            // (ProgramacionEnergetica::estaApagadaTodoElDia), puestas en PRE_SUBMIT.
            // Mismo criterio que "Todo el día" de ProgramacionType.
            ->add('estado', ChoiceType::class, [
                'label'       => 'Ese día',
                'mapped'      => false,
                'expanded'    => true,
                'placeholder' => false,
                'choices'     => ['Encendida en un horario' => 'horario', 'Apagada todo el día' => 'apagada'],
            ])
            ->add('horaEncendido', TimeType::class, [
                'label'       => 'Hora de encendido',
                'label_attr'  => ['class' => 'unraf-form-label'],
                'widget'      => 'single_text',
                'input'       => 'datetime_immutable',
                'attr'        => ['class' => 'unraf-form-control'],
                'constraints' => [new NotBlank(message: 'Indicá la hora de encendido.')],
            ])
            ->add('horaApagado', TimeType::class, [
                'label'       => 'Hora de apagado',
                'label_attr'  => ['class' => 'unraf-form-label'],
                'widget'      => 'single_text',
                'input'       => 'datetime_immutable',
                'attr'        => ['class' => 'unraf-form-control'],
                'constraints' => [new NotBlank(message: 'Indicá la hora de apagado.')],
            ])
            // RangeType renderiza <input type="range">: una barra de volumen en vez
            // de una caja de números. Paso 1, cualquier valor de 0 a 100 (pedido de
            // Mateo, 10/10/2026; antes iba de 5 en 5). El valor se muestra al
            // costado y lo actualiza range-input.js en vivo.
            ->add('nivelBrillo', RangeType::class, [
                'label'       => 'Nivel de brillo (%)',
                'label_attr'  => ['class' => 'unraf-form-label'],
                'attr'        => [
                    'class'           => 'spui-range',
                    'min'             => 0,
                    'max'             => 100,
                    'step'            => 1,
                    'data-spui-range' => '1',
                ],
                'constraints' => [
                    new NotBlank(message: 'El brillo es obligatorio.'),
                    new Range(notInRangeMessage: 'El brillo debe estar entre {{ min }} y {{ max }}.', min: 0, max: 100),
                ],
            ]);

        // Apagada todo el día: las horas no se ven en el formulario, así que se
        // completan acá, antes de validar (las dos son obligatorias).
        $builder->addEventListener(FormEvents::PRE_SUBMIT, function (FormEvent $e): void {
            $datos = $e->getData();
            if (is_array($datos) && ($datos['estado'] ?? '') === self::ESTADO_APAGADA) {
                $datos['horaEncendido'] = '00:00';
                $datos['horaApagado']   = '00:00';
                $e->setData($datos);
            }
        });

        // Al abrir, el estado sale de las horas guardadas.
        $builder->addEventListener(FormEvents::POST_SET_DATA, function (FormEvent $e): void {
            $regla = $e->getData();
            $apagada = $regla instanceof ProgramacionEnergetica && $regla->estaApagadaTodoElDia();
            $e->getForm()->get('estado')->setData($apagada ? self::ESTADO_APAGADA : 'horario');
        });
    }

    public const ESTADO_APAGADA = 'apagada';

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ProgramacionEnergetica::class,
        ]);
    }
}
