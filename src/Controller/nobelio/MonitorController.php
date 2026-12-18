<?php
namespace App\Controller\nobelio;

use App\Utilidades\Nobelio;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class MonitorController extends AbstractController
{
    #[Route('/nobelio/monitor', name: 'nobelio_monitor')]
    public function monitor(Nobelio $nobelio): Response
    {
        // Todo el tablero sale de una sola llamada: conteos, gráfica por hora
        // (24 franjas en la hora local de Nobelio, sin borradores) y los 10
        // últimos documentos de producción.
        $respuesta = $nobelio->consumoGet('api/monitor/');
        if ($respuesta['error']) {
            $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");

            return $this->render('nobelio/monitor.html.twig', [
                'rechazados' => null,
                'pendientes' => null,
                'sinRespuestaValidado' => null,
                'nominasRechazadas' => null,
                'nominasPendientes' => null,
                'softwareSinSet' => null,
                'labels' => [],
                'data' => [],
                'totalEmitidos' => 0,
                'errorGrafica' => true,
                'ultimosDocumentos' => [],
            ]);
        }

        $datos = $respuesta['datos'];
        $documentos = $datos['documentos'] ?? [];
        $nominas = $datos['nominas'] ?? [];
        $franjas = $datos['emitidos_por_hora'] ?? [];

        // "hora" llega como AAAA-MM-DDTHH:00; la gráfica solo muestra la hora.
        $labels = array_map(fn ($franja) => substr((string) $franja['hora'], 11, 2), $franjas);
        $valores = array_map(fn ($franja) => (int) $franja['total'], $franjas);

        return $this->render('nobelio/monitor.html.twig', [
            'rechazados' => (int) ($documentos['rechazado'] ?? 0),
            'pendientes' => $this->pendientes($documentos),
            'sinRespuestaValidado' => (int) ($documentos['aceptado_sin_respuesta_validado'] ?? 0),
            'nominasRechazadas' => (int) ($nominas['rechazado'] ?? 0),
            'nominasPendientes' => $this->pendientes($nominas),
            'softwareSinSet' => (int) ($datos['software_sin_set'] ?? 0),
            'labels' => $labels,
            'data' => $valores,
            'totalEmitidos' => array_sum($valores),
            'errorGrafica' => false,
            'ultimosDocumentos' => $datos['ultimos_documentos'] ?? [],
        ]);
    }

    private function pendientes(array $conteos): array
    {
        return [
            'borrador' => (int) ($conteos['borrador'] ?? 0),
            'firmado' => (int) ($conteos['firmado'] ?? 0),
            'enviado' => (int) ($conteos['enviado'] ?? 0),
        ];
    }
}
