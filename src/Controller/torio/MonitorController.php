<?php
namespace App\Controller\torio;

use App\Utilidades\Torio;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Torio no tiene un endpoint de monitor como Nobelio: el tablero se arma con
 * los listados de /integracion/. De los conteos solo se usa `count`, asi que
 * se piden con una fila por pagina.
 */
class MonitorController extends AbstractController
{
    /** Dias que cubren la grafica y los pagos sin aplicar, contando hoy. */
    private const DIAS_PAGOS = 30;

    /** Una suscripcion esta por vencer si termina en estos dias. */
    private const DIAS_POR_VENCER = 7;

    #[Route('/torio/monitor', name: 'torio_monitor')]
    public function monitor(Torio $torio): Response
    {
        // Torio filtra y responde las fechas en hora de Bogota.
        $hoy = new \DateTimeImmutable('today', new \DateTimeZone('America/Bogota'));
        $desde = $hoy->modify('-' . (self::DIAS_PAGOS - 1) . ' days');

        // Los mismos filtros van a la API y al enlace de cada tarjeta.
        $filtros = [
            'conError' => ['estado' => 'error'],
            'creando' => ['estado' => 'creando'],
            'sinSuscripcion' => ['activo' => 'true', 'suscripcion_vigente' => 'false'],
            'porVencer' => ['vigente' => 'true', 'vence_hasta' => $hoy->modify('+' . self::DIAS_POR_VENCER . ' days')->format('Y-m-d')],
            'aprobados' => ['estado' => 'APPROVED', 'fecha_desde' => $desde->format('Y-m-d')],
        ];
        $vista = [
            'filtros' => $filtros,
            'diasPagos' => self::DIAS_PAGOS,
            'diasPorVencer' => self::DIAS_POR_VENCER,
        ];

        $datos = $this->consultar($torio, $filtros);
        if ($datos === null) {
            return $this->render('torio/monitor.html.twig', $vista + [
                'conteos' => null,
                'labels' => [],
                'data' => [],
                'valorAprobado' => 0,
                'ultimosEventos' => [],
            ]);
        }

        // Todos los dias del rango, tambien los que no tuvieron pagos.
        $porDia = [];
        for ($i = 0; $i < self::DIAS_PAGOS; $i++) {
            $porDia[$desde->modify("+{$i} days")->format('Y-m-d')] = 0;
        }
        $sinAplicar = 0;
        $valor = 0.0;
        foreach ($datos['aprobados'] as $evento) {
            $dia = substr((string) $evento['fecha'], 0, 10);
            if (isset($porDia[$dia])) {
                $porDia[$dia]++;
            }
            $valor += (float) $evento['vr_original'];
            // Aprobado y sin movimiento: el pago entro y no se aplico.
            if (empty($evento['movimiento_id'])) {
                $sinAplicar++;
            }
        }

        return $this->render('torio/monitor.html.twig', $vista + [
            'conteos' => $datos['conteos'] + ['sinAplicar' => $sinAplicar],
            'labels' => array_map(fn ($dia) => substr($dia, 8, 2) . '/' . substr($dia, 5, 2), array_keys($porDia)),
            'data' => array_values($porDia),
            'valorAprobado' => $valor,
            'ultimosEventos' => $datos['ultimos'],
        ]);
    }

    /**
     * Todas las consultas del tablero, o null si alguna falla. Se corta en la
     * primera: con Torio caido, seguir seria esperar el tiempo limite de cada una.
     */
    private function consultar(Torio $torio, array $filtros): ?array
    {
        $conteos = [];
        foreach (['conError' => 'cliente', 'creando' => 'cliente', 'sinSuscripcion' => 'cliente', 'porVencer' => 'suscripcion'] as $clave => $recurso) {
            $respuesta = $torio->consumoGet("integracion/{$recurso}/", ['page_size' => 1] + $filtros[$clave]);
            if ($respuesta['error']) {
                return $this->fallo($respuesta);
            }
            $conteos[$clave] = (int) ($respuesta['datos']['count'] ?? 0);
        }

        $ultimos = $torio->consumoGet('integracion/evento-pago/', ['page_size' => 10]);
        if ($ultimos['error']) {
            return $this->fallo($ultimos);
        }

        $aprobados = $torio->consumoGetTodos('integracion/evento-pago/', $filtros['aprobados']);
        if ($aprobados['error']) {
            return $this->fallo($aprobados);
        }
        if (!$aprobados['completo']) {
            $this->addFlash('warning', 'Torio: hay más pagos de los que consulta el monitor; la gráfica y los pagos sin aplicar solo cuentan los más recientes.');
        }

        return [
            'conteos' => $conteos,
            'ultimos' => $ultimos['datos']['results'] ?? [],
            'aprobados' => $aprobados['datos'],
        ];
    }

    private function fallo(array $respuesta): null
    {
        $this->addFlash('danger', "Torio: {$respuesta['mensaje']}");

        return null;
    }
}
