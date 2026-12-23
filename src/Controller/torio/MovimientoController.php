<?php
namespace App\Controller\torio;

use App\Utilidades\Excel;
use App\Utilidades\Torio;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Los pagos aplicados: cada movimiento sale de un evento de pago aprobado. */
class MovimientoController extends ListaController
{
    /**
     * Columnas del Excel: encabezado => campo de /integracion/movimiento/.
     *
     * Las del contacto (a quien se le factura) salen vacias mientras el Torio
     * al que se apunta no entregue los campos contacto_*.
     */
    private const COLUMNAS_EXCEL = [
        'Id' => 'id',
        'Fecha' => 'fecha',
        'Vence' => 'fecha_vence',
        'Tipo' => 'tipo',
        'Concepto' => 'concepto',
        'Valor' => 'valor',
        'Id evento pago' => 'evento_pago_id',
        'Transacción' => 'transaccion',
        'Id cliente' => 'cliente_id',
        'Cliente' => 'cliente_nombre',
        'Id usuario' => 'usuario_id',
        'Usuario' => 'usuario_email',
        'Id contacto' => 'contacto_id',
        'Contacto id tipo identificación' => 'contacto_identificacion_id',
        'Contacto tipo identificación' => 'contacto_identificacion_nombre',
        'Contacto código identificación' => 'contacto_identificacion_codigo',
        'Contacto número identificación' => 'contacto_numero_identificacion',
        'Contacto DV' => 'contacto_digito_verificacion',
        'Contacto nombre' => 'contacto_nombre_corto',
        'Contacto dirección' => 'contacto_direccion',
        'Contacto id ciudad' => 'contacto_ciudad_id',
        'Contacto ciudad' => 'contacto_ciudad_nombre',
        'Contacto código postal' => 'contacto_ciudad_codigo_postal',
        'Contacto departamento' => 'contacto_departamento_nombre',
        'Contacto país' => 'contacto_pais_nombre',
        'Contacto celular' => 'contacto_celular',
        'Contacto correo' => 'contacto_correo',
        'Contacto id usuario' => 'contacto_usuario_id',
    ];

    /** Tope del Excel, en paginas de 100 movimientos. */
    private const PAGINAS_EXCEL = 100;

    #[Route('/torio/movimiento/lista', name: 'torio_movimiento_lista')]
    public function lista(Request $request, Torio $torio): Response
    {
        return $this->listar($request, $torio, $this->filtros(), 'movimiento', 'torio/movimiento/lista.html.twig');
    }

    /** Todos los movimientos que cumplen los filtros de la lista, no solo su pagina. */
    #[Route('/torio/movimiento/excel', name: 'torio_movimiento_excel', methods: ['GET'])]
    public function excel(Request $request, Torio $torio, Excel $excel): Response
    {
        $form = $this->filtros()->getForm();
        $form->handleRequest($request);

        // Con un filtro no valido, la lista ya muestra el aviso.
        if (!$form->isSubmitted() || $form->isValid()) {
            $respuesta = $torio->consumoGetTodos('integracion/movimiento/', $this->parametros($form), self::PAGINAS_EXCEL);
            if ($respuesta['error']) {
                $this->addFlash('danger', "Torio: {$respuesta['mensaje']}");
            } elseif (!$respuesta['completo']) {
                // Un Excel a medias pareceria completo.
                $this->addFlash('danger', 'Hay demasiados movimientos para un solo Excel: acote las fechas.');
            } elseif (!$respuesta['datos']) {
                $this->addFlash('danger', 'No hay movimientos para exportar.');
            } else {
                return $excel->descarga(
                    'movimientos_torio_' . (new \DateTime('now', new \DateTimeZone('America/Bogota')))->format('Ymd_Hi') . '.xlsx',
                    'movimientos',
                    array_keys(self::COLUMNAS_EXCEL),
                    array_map($this->filaExcel(...), $respuesta['datos']),
                );
            }
        }

        return $this->redirectToRoute('torio_movimiento_lista', $request->query->all());
    }

    private function filtros(): FormBuilderInterface
    {
        return $this->formularioFiltros()
            ->add('fecha_desde', DateType::class, ['required' => false, 'widget' => 'single_text', 'input' => 'string'])
            ->add('fecha_hasta', DateType::class, ['required' => false, 'widget' => 'single_text', 'input' => 'string'])
            ->add('cliente_id', TextType::class, ['required' => false, 'attr' => ['inputmode' => 'numeric']]);
    }

    private function filaExcel(array $movimiento): array
    {
        // La hora ya viene en la de Bogota; el valor, como texto.
        $movimiento['fecha'] = (new \DateTime($movimiento['fecha']))->format('Y-m-d H:i:s');
        $movimiento['valor'] = (float) $movimiento['valor'];

        return array_map(fn (string $campo) => $movimiento[$campo] ?? null, array_values(self::COLUMNAS_EXCEL));
    }
}
