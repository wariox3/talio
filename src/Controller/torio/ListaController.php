<?php
namespace App\Controller\torio;

use App\Utilidades\Torio;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lo comun de las listas de Torio, que son todas iguales: filtros, pagina y
 * tabla, sin ninguna accion.
 *
 * Como solo leen, los filtros van por GET y sin nombre de formulario: los
 * campos se llaman igual que los parametros de la API y una lista filtrada se
 * puede enlazar (del cliente a sus suscripciones, por ejemplo).
 */
abstract class ListaController extends AbstractController
{
    protected function formularioFiltros(): FormBuilderInterface
    {
        return $this->container->get('form.factory')->createNamedBuilder('', FormType::class, null, [
            'method' => 'GET',
            'csrf_protection' => false,
        ]);
    }

    /** Los filtros digitados, listos para la API: los vacios no viajan. */
    protected function parametros(FormInterface $form): array
    {
        return array_filter(
            (array) $form->getData(),
            fn ($valor) => $valor !== null && $valor !== '',
        );
    }

    protected function listar(Request $request, Torio $torio, FormBuilderInterface $filtros, string $recurso, string $plantilla): Response
    {
        $form = $filtros->getForm();
        $form->handleRequest($request);

        $pagina = max(1, (int) $request->query->get('pagina', 1));
        $datos = [];

        if ($form->isSubmitted() && !$form->isValid()) {
            // Sin consultar: la lista sin filtrar pareceria la respuesta.
            $this->addFlash('danger', 'Hay un filtro con un valor no válido.');
        } else {
            $respuesta = $torio->consumoGet("integracion/{$recurso}/", ['page' => $pagina] + $this->parametros($form));
            if ($respuesta['error']) {
                $this->addFlash('danger', "Torio: {$respuesta['mensaje']}");
            } else {
                $datos = $respuesta['datos'];
            }
        }

        return $this->render($plantilla, [
            'form' => $form->createView(),
            'registros' => $datos['results'] ?? [],
            'total' => (int) ($datos['count'] ?? 0),
            'pagina' => $pagina,
            'hayAnterior' => !empty($datos['previous']),
            'haySiguiente' => !empty($datos['next']),
        ]);
    }
}
