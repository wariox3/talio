<?php
namespace App\Controller\torio;

use App\Utilidades\Torio;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Los clientes de Torio: cada uno es un contenedor con su propio schema. */
class ClienteController extends ListaController
{
    // CtnCliente.ESTADO_CHOICES en Torio: en que va la creacion del contenedor.
    private const ESTADOS = [
        'Creando' => 'creando',
        'Listo' => 'listo',
        'Error' => 'error',
    ];

    #[Route('/torio/cliente/lista', name: 'torio_cliente_lista')]
    public function lista(Request $request, Torio $torio): Response
    {
        $filtros = $this->formularioFiltros()
            ->add('nombre', TextType::class, ['required' => false])
            ->add('estado', ChoiceType::class, ['required' => false, 'placeholder' => 'Todos', 'choices' => self::ESTADOS])
            ->add('activo', ChoiceType::class, ['required' => false, 'placeholder' => 'Todos', 'choices' => ['Sí' => 'true', 'No' => 'false']])
            ->add('suscripcion_vigente', ChoiceType::class, ['required' => false, 'placeholder' => 'Todas', 'choices' => ['Vigente' => 'true', 'Vencida' => 'false']]);

        return $this->listar($request, $torio, $filtros, 'cliente', 'torio/cliente/lista.html.twig');
    }

    #[Route('/torio/cliente/detalle/{id}', name: 'torio_cliente_detalle', requirements: ['id' => '\\d+'])]
    public function detalle(Torio $torio, int $id): Response
    {
        $respuesta = $torio->consumoGet("integracion/cliente/{$id}/");
        if ($respuesta['error']) {
            $this->addFlash('danger', $respuesta['status'] === 404
                ? "Torio: no existe el cliente {$id}."
                : "Torio: {$respuesta['mensaje']}");

            return $this->redirectToRoute('torio_cliente_lista');
        }

        return $this->render('torio/cliente/detalle.html.twig', [
            'cliente' => $respuesta['datos'],
        ]);
    }
}
