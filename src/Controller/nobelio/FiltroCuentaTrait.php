<?php
namespace App\Controller\nobelio;

use App\Utilidades\Nobelio;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;

/** El filtro por cuenta del emisor, para los controladores que lo ofrecen. */
trait FiltroCuentaTrait
{
    /** Agrega el campo `cuenta`: su valor es el id, o null si van todas. */
    private function agregarFiltroCuenta(FormBuilderInterface $constructor, Nobelio $nobelio): FormBuilderInterface
    {
        return $constructor->add('cuenta', ChoiceType::class, [
            'required' => false,
            'placeholder' => 'Todas',
            'choices' => $this->cuentas($nobelio),
            'choice_translation_domain' => false,
        ]);
    }

    /** Las cuentas para el filtro, [nombre => id]. */
    private function cuentas(Nobelio $nobelio): array
    {
        $respuesta = $nobelio->consumoGetTodos('api/emisores/cuenta/', [], 30);
        if ($respuesta['error']) {
            $this->addFlash('danger', "Nobelio: no se pudieron consultar las cuentas. {$respuesta['mensaje']}");

            return [];
        }

        return array_column($respuesta['datos'], 'id', 'nombre');
    }
}
