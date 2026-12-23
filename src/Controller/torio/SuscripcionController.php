<?php
namespace App\Controller\torio;

use App\Utilidades\Torio;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class SuscripcionController extends ListaController
{
    #[Route('/torio/suscripcion/lista', name: 'torio_suscripcion_lista')]
    public function lista(Request $request, Torio $torio): Response
    {
        $filtros = $this->formularioFiltros()
            ->add('cliente_id', TextType::class, ['required' => false, 'attr' => ['inputmode' => 'numeric']])
            ->add('vigente', ChoiceType::class, ['required' => false, 'placeholder' => 'Todas', 'choices' => ['Vigente' => 'true', 'Vencida' => 'false']])
            ->add('vence_hasta', DateType::class, ['required' => false, 'widget' => 'single_text', 'input' => 'string']);

        return $this->listar($request, $torio, $filtros, 'suscripcion', 'torio/suscripcion/lista.html.twig');
    }
}
