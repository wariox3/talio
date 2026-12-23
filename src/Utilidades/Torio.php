<?php

namespace App\Utilidades;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Cliente de la API de integracion de Torio (/integracion/).
 *
 * Es de solo lectura y vive en el schema publico: se llama sin X-Tenant y no
 * expone datos de adentro de ningun contenedor. Contrato completo en
 * docs/integracion.md del proyecto torio.
 *
 * La llave va en cada peticion y vence (365 dias por defecto): al rotarla se
 * cambia TORIO_TOKEN.
 */
class Torio extends ClienteApi
{
    public function __construct(
        HttpClientInterface $httpClient,
        #[Autowire(env: 'BASE_TORIO')] string $urlBase,
        #[Autowire(env: 'TORIO_TOKEN')] private readonly string $llave,
    ) {
        parent::__construct($httpClient, $urlBase, 'Torio');
    }

    /** Las rutas terminan en "/": sin ella Django responde con un redirect. */
    public function consumoGet(string $url, array $parametros = []): array
    {
        $respuesta = $this->peticion('GET', $url, ['query' => $parametros]);
        if ($respuesta['status'] === 401) {
            $respuesta['mensaje'] = "Torio rechazó la llave de TORIO_TOKEN: {$respuesta['mensaje']}";
        }

        return $respuesta;
    }

    /**
     * GET de un listado recorriendo sus paginas, de 100 en 100 (el maximo de
     * Torio). En exito 'datos' es la lista junta y 'completo' dice si alcanzo
     * a traerla toda: el tope evita un bucle largo.
     */
    public function consumoGetTodos(string $url, array $parametros = [], int $maxPaginas = 10): array
    {
        $resultados = [];
        $completo = false;

        for ($pagina = 1; $pagina <= $maxPaginas && !$completo; $pagina++) {
            $respuesta = $this->consumoGet($url, ['page' => $pagina, 'page_size' => 100] + $parametros);
            if ($respuesta['error']) {
                return $respuesta;
            }

            array_push($resultados, ...($respuesta['datos']['results'] ?? []));
            $completo = empty($respuesta['datos']['next']);
        }

        return ['error' => false, 'status' => 200, 'datos' => $resultados, 'completo' => $completo];
    }

    protected function cabeceras(): array
    {
        return ['Authorization' => 'Api-Key ' . $this->llave];
    }
}
