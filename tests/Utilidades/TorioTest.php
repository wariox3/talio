<?php

namespace App\Tests\Utilidades;

use App\Utilidades\Torio;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class TorioTest extends TestCase
{
    public function testMandaLaLlaveYLosFiltros(): void
    {
        $respuesta = new MockResponse('{"count": 0, "results": []}');
        $torio = new Torio(new MockHttpClient($respuesta), 'https://torio.test/', 'pre.secreto');

        $resultado = $torio->consumoGet('integracion/cliente/', ['page' => 2, 'activo' => 'true']);

        $this->assertFalse($resultado['error']);
        $this->assertSame('https://torio.test/integracion/cliente/?page=2&activo=true', $respuesta->getRequestUrl());
        $this->assertContains('Authorization: Api-Key pre.secreto', $respuesta->getRequestOptions()['headers']);
    }

    public function testRecorreLasPaginasYAvisaSiNoLasTrajoTodas(): void
    {
        $paginas = fn () => new MockHttpClient([
            new MockResponse('{"next": "x", "results": [{"id": 1}]}'),
            new MockResponse('{"next": null, "results": [{"id": 2}]}'),
        ]);

        $todas = (new Torio($paginas(), 'https://torio.test/', 'a.b'))->consumoGetTodos('integracion/evento-pago/');
        $this->assertSame([1, 2], array_column($todas['datos'], 'id'));
        $this->assertTrue($todas['completo']);

        $una = (new Torio($paginas(), 'https://torio.test/', 'a.b'))->consumoGetTodos('integracion/evento-pago/', [], 1);
        $this->assertSame([1], array_column($una['datos'], 'id'));
        $this->assertFalse($una['completo']);
    }

    public function testUn401NombraLaVariableDeLaLlave(): void
    {
        $respuesta = new MockResponse('{"detail": "Llave de API inactiva o vencida."}', ['http_code' => 401]);
        $torio = new Torio(new MockHttpClient($respuesta), 'https://torio.test/', 'pre.secreto');

        $this->assertSame(
            'Torio rechazó la llave de TORIO_TOKEN: Llave de API inactiva o vencida.',
            $torio->consumoGet('integracion/cliente/')['mensaje'],
        );
    }
}
