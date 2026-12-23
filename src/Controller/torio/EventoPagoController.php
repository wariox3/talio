<?php
namespace App\Controller\torio;

use App\Utilidades\Torio;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Lo que Wompi le aviso a Torio, se haya aplicado o no. */
class EventoPagoController extends ListaController
{
    // Los estados de una transaccion de Wompi, que Torio guarda tal cual.
    private const ESTADOS = [
        'Aprobado' => 'APPROVED',
        'Pendiente' => 'PENDING',
        'Rechazado' => 'DECLINED',
        'Anulado' => 'VOIDED',
        'Error' => 'ERROR',
    ];

    #[Route('/torio/evento-pago/lista', name: 'torio_evento_pago_lista')]
    public function lista(Request $request, Torio $torio): Response
    {
        $filtros = $this->formularioFiltros()
            ->add('fecha_desde', DateType::class, ['required' => false, 'widget' => 'single_text', 'input' => 'string'])
            ->add('fecha_hasta', DateType::class, ['required' => false, 'widget' => 'single_text', 'input' => 'string'])
            ->add('estado', ChoiceType::class, ['required' => false, 'placeholder' => 'Todos', 'choices' => self::ESTADOS])
            ->add('transaccion', TextType::class, ['required' => false])
            ->add('referencia', TextType::class, ['required' => false]);

        return $this->listar($request, $torio, $filtros, 'evento-pago', 'torio/evento_pago/lista.html.twig');
    }
}
