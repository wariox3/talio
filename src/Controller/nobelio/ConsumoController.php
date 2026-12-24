<?php
namespace App\Controller\nobelio;

use App\Utilidades\Excel;
use App\Utilidades\Nobelio;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Cuanto uso Nobelio cada emisor en un periodo: lo que la DIAN acepto en
 * produccion. Salen todos los emisores, en cero los que no tuvieron consumo.
 */
class ConsumoController extends AbstractController
{
    use FiltroCuentaTrait;

    #[Route('/nobelio/consumo', name: 'nobelio_consumo')]
    public function consumo(Request $request, Nobelio $nobelio, Excel $excel): Response
    {
        // Al entrar, lo que va del mes.
        $hoy = new \DateTimeImmutable('now', new \DateTimeZone('America/Bogota'));
        $constructor = $this->createFormBuilder(['desde' => $hoy->format('Y-m-01'), 'hasta' => $hoy->format('Y-m-d')])
            ->add('desde', DateType::class, ['widget' => 'single_text', 'input' => 'string'])
            ->add('hasta', DateType::class, ['widget' => 'single_text', 'input' => 'string'])
            ->add('emisor', TextType::class, ['required' => false, 'attr' => ['inputmode' => 'numeric']]);
        $form = $this->agregarFiltroCuenta($constructor, $nobelio)
            ->add('mostrar', ChoiceType::class, ['choices' => ['Todos' => 'todos', 'Solo con consumo' => 'consumo']])
            ->add('btnFiltrar', SubmitType::class, ['label' => 'Filtrar'])
            ->add('btnExcel', SubmitType::class, ['label' => 'Excel'])
            ->getForm();
        $form->handleRequest($request);

        $desde = (string) $form->get('desde')->getData();
        $hasta = (string) $form->get('hasta')->getData();
        $consumos = null;

        if ($form->isSubmitted() && !$form->isValid()) {
            $this->addFlash('danger', 'Hay un filtro con un valor no válido.');
        } elseif ($desde === '' || $hasta === '') {
            $this->addFlash('danger', 'Indique las dos fechas del periodo.');
        } else {
            $consumos = $this->consultar(
                $nobelio,
                $desde,
                $hasta,
                trim((string) $form->get('emisor')->getData()),
                $form->get('cuenta')->getData(),
            );
        }

        // El servicio no filtra por esto: se quitan aqui los que van en cero.
        if ($consumos && $form->get('mostrar')->getData() === 'consumo') {
            $consumos = array_values(array_filter($consumos, fn (array $consumo) => $consumo['total'] > 0));
            if (!$consumos) {
                $this->addFlash('warning', 'Ningún emisor tuvo consumo en el periodo.');
            }
        }

        if ($consumos && $form->isSubmitted() && $form->get('btnExcel')->isClicked()) {
            return $excel->descarga(
                sprintf('consumo_nobelio_%s_%s.xlsx', str_replace('-', '', $desde), str_replace('-', '', $hasta)),
                'consumo',
                ['Desde', 'Hasta', 'Id emisor', 'NIT', 'Emisor', 'Documentos', 'Nóminas', 'Eventos', 'Total'],
                array_map(fn (array $consumo) => [
                    $desde,
                    $hasta,
                    $consumo['emisor'],
                    $consumo['numero_identificacion'],
                    $consumo['razon_social'],
                    $consumo['documentos'],
                    $consumo['nominas'],
                    $consumo['eventos'],
                    $consumo['total'],
                ], $consumos),
            );
        }

        $totales = [];
        foreach (['documentos', 'nominas', 'eventos', 'total'] as $campo) {
            $totales[$campo] = array_sum(array_column($consumos ?? [], $campo));
        }

        return $this->render('nobelio/consumo.html.twig', [
            'form' => $form->createView(),
            'consumos' => $consumos,
            'totales' => $totales,
        ]);
    }

    /** Una fila por emisor, o null si algo fallo (el aviso ya queda puesto). */
    private function consultar(Nobelio $nobelio, string $desde, string $hasta, string $emisor, ?int $cuenta): ?array
    {
        $parametros = ['fecha_desde' => $desde, 'fecha_hasta' => $hasta];
        if ($emisor !== '') {
            // Tal cual: si no es un entero, Nobelio responde 400 explicandolo.
            $parametros['emisor'] = $emisor;
        }
        if ($cuenta !== null) {
            $parametros['cuenta'] = $cuenta;
        }

        $respuesta = $nobelio->consumoGet('api/informes/consumo/', $parametros);
        if ($respuesta['error']) {
            $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");

            return null;
        }
        if (!$respuesta['datos']) {
            // Un emisor sin consumo sale en ceros: la lista vacia es que no
            // existe o que no es de la cuenta.
            $this->addFlash('danger', match (true) {
                $emisor !== '' && $cuenta !== null => "Nobelio: el emisor {$emisor} no existe o no es de la cuenta.",
                $emisor !== '' => "Nobelio: no existe el emisor {$emisor}.",
                $cuenta !== null => 'Nobelio: la cuenta no tiene emisores.',
                default => 'Nobelio: no hay emisores.',
            });
        }

        return array_map(
            fn (array $fila) => $fila + ['total' => $fila['documentos'] + $fila['nominas'] + $fila['eventos']],
            $respuesta['datos'],
        );
    }
}
