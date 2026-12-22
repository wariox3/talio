<?php
namespace App\Controller\nobelio;

use App\Utilidades\Nobelio;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;

class DocumentoController extends AbstractController
{
    // Los estados son los de DocumentoEstado.Nombre en Nobelio, que es una
    // lista cerrada y sin endpoint de catalogo propio.
    private const ESTADOS = [
        'Todos' => '',
        'Borrador' => 'borrador',
        'Firmado' => 'firmado',
        'Enviado a la DIAN' => 'enviado',
        'Aceptado por la DIAN' => 'aceptado',
        'Rechazado por la DIAN' => 'rechazado',
    ];

    // Filtro por respuesta_validado. Nobelio lo recibe como true/false; el
    // vacio no manda el parametro y trae los dos.
    private const RESPUESTA_VALIDADO = [
        'Todos' => '',
        'Sí' => 'true',
        'No' => 'false',
    ];

    #[Route('/nobelio/documento/lista', name: 'nobelio_documento_lista')]
    public function lista(Request $request, Nobelio $nobelio): Response
    {
        $form = $this->createFormBuilder()
            ->add('id', TextType::class, ['required' => false])
            ->add('estado', ChoiceType::class, ['required' => false, 'choices' => self::ESTADOS])
            ->add('respuestaValidado', ChoiceType::class, ['required' => false, 'choices' => self::RESPUESTA_VALIDADO])
            ->add('numero', TextType::class, ['required' => false])
            ->add('emisor', TextType::class, ['required' => false, 'attr' => ['inputmode' => 'numeric']])
            ->add('btnFiltrar', SubmitType::class, ['label' => 'Filtrar'])
            ->add('btnAnterior', SubmitType::class, ['label' => 'Anterior'])
            ->add('btnSiguiente', SubmitType::class, ['label' => 'Siguiente'])
            ->getForm();
        $form->handleRequest($request);

        // La pagina viaja en un hidden propio, fuera del form, para poder
        // recalcularla despues de handleRequest sin pelearse con el form.
        $pagina = max(1, (int) $request->request->get('pagina', 1));
        $id = '';
        $estado = '';
        $respuestaValidado = '';
        $numero = '';
        $emisor = '';

        if ($form->isSubmitted() && $form->isValid()) {
            $id = trim((string) $form->get('id')->getData());
            $estado = (string) $form->get('estado')->getData();
            $respuestaValidado = (string) $form->get('respuestaValidado')->getData();
            $numero = trim((string) $form->get('numero')->getData());
            $emisor = trim((string) $form->get('emisor')->getData());
            if ($form->get('btnFiltrar')->isClicked()) {
                $pagina = 1;
            } elseif ($form->get('btnAnterior')->isClicked()) {
                $pagina = max(1, $pagina - 1);
            } elseif ($form->get('btnSiguiente')->isClicked()) {
                $pagina++;
            }
        } else {
            // Las acciones son POST y acaban en redirect, asi que la lista se
            // vuelve a pedir por GET: el filtro y la pagina llegan en la query
            // (los pone redirigirALista()) y hay que devolverselos al form, o
            // cada accion tiraria al usuario a la primera pagina sin filtrar.
            $id = trim((string) $request->query->get('id', ''));
            $estado = (string) $request->query->get('estado', '');
            if (!in_array($estado, self::ESTADOS, true)) {
                $estado = '';
            }
            $respuestaValidado = (string) $request->query->get('respuesta_validado', '');
            if (!in_array($respuestaValidado, self::RESPUESTA_VALIDADO, true)) {
                $respuestaValidado = '';
            }
            $numero = trim((string) $request->query->get('numero', ''));
            $emisor = trim((string) $request->query->get('emisor', ''));
            $pagina = max(1, (int) $request->query->get('pagina', 1));
            $form->get('id')->setData($id);
            $form->get('estado')->setData($estado);
            $form->get('respuestaValidado')->setData($respuestaValidado);
            $form->get('numero')->setData($numero);
            $form->get('emisor')->setData($emisor);
        }

        // Lo mas reciente primero. La hora desempata dentro del mismo dia, que
        // es lo normal en un lote de facturacion. Coincide con el orden por
        // defecto del modelo en Nobelio, pero se pide explicito para no quedar
        // a merced de que alla lo cambien.
        $parametros = ['page' => $pagina, 'ordering' => '-fecha_emision,-hora_emision'];
        if ($estado !== '') {
            $parametros['estado'] = $estado;
        }
        if ($respuestaValidado !== '') {
            $parametros['respuesta_validado'] = $respuestaValidado;
        }
        if ($numero !== '') {
            // Nobelio no tiene filtro exacto por numero: va por su SearchFilter,
            // que busca por contenido en el numero, el CUFE y el NIT o la razon
            // social del adquiriente.
            $parametros['search'] = $numero;
        }
        if ($emisor !== '') {
            // Se manda tal cual: si no es un entero Nobelio responde 400
            // diciendo que valor recibio, y ese es el mensaje que sale.
            $parametros['emisor'] = $emisor;
        }

        $documentos = [];
        $total = 0;
        $hayAnterior = false;
        $haySiguiente = false;

        if ($id !== '') {
            // El listado de Nobelio no filtra por id (ignoraria el parametro y
            // los traeria todos), asi que se pide el detalle, que aplica los
            // demas filtros igual que el listado. Hay una sola pagina.
            $pagina = 1;
            unset($parametros['page'], $parametros['ordering']);
            if (!Nobelio::esUuid($id)) {
                $this->addFlash('danger', 'El id del documento no es válido: debe ser el UUID completo.');
            } else {
                $respuesta = $nobelio->consumoGet("api/documentos/documento/{$id}/", $parametros);
                if (!$respuesta['error']) {
                    // El detalle trae los errores y no el conteo del listado.
                    $documento = $respuesta['datos'];
                    $documento['total_errores'] = count($documento['errores'] ?? []);
                    $documentos = [$documento];
                    $total = 1;
                } elseif ($respuesta['status'] !== 404) {
                    // Un 404 es solo que no hay coincidencias: lista vacia.
                    $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
                }
            }
        } elseif (($respuesta = $nobelio->consumoGet('api/documentos/documento/', $parametros))['error']) {
            $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
        } else {
            $datos = $respuesta['datos'];
            $documentos = $datos['results'] ?? [];
            $total = (int) ($datos['count'] ?? 0);
            $hayAnterior = !empty($datos['previous']);
            $haySiguiente = !empty($datos['next']);
        }

        return $this->render('nobelio/documento/lista.html.twig', [
            'form' => $form->createView(),
            'documentos' => $documentos,
            'id' => $id,
            'estado' => $estado,
            'respuestaValidado' => $respuestaValidado,
            'numero' => $numero,
            'emisor' => $emisor,
            'total' => $total,
            'pagina' => $pagina,
            'hayAnterior' => $hayAnterior,
            'haySiguiente' => $haySiguiente,
        ]);
    }

    /**
     * Devuelve a la lista conservando el filtro y la pagina en que se estaba.
     *
     * Los dos viajan en el POST de la accion —el form de acciones los lleva en
     * hidden— y se reponen en la query del redirect, que es lo unico que
     * sobrevive a un GET nuevo. Sin esto, emitir o eliminar desde la pagina 4
     * de los rechazados devolvia a la primera pagina de todos.
     */
    private function redirigirALista(Request $request): Response
    {
        $parametros = [];

        $estado = (string) $request->request->get('estado', '');
        // El estado se reenvia al API tal cual, asi que solo pasa si es uno de
        // los del filtro; cualquier otra cosa se ignora.
        if ($estado !== '' && in_array($estado, self::ESTADOS, true)) {
            $parametros['estado'] = $estado;
        }

        // Igual que el estado: se reenvia al API, asi que solo pasa si es uno
        // de los valores del filtro.
        $respuestaValidado = (string) $request->request->get('respuesta_validado', '');
        if ($respuestaValidado !== '' && in_array($respuestaValidado, self::RESPUESTA_VALIDADO, true)) {
            $parametros['respuesta_validado'] = $respuestaValidado;
        }

        foreach (['numero', 'emisor'] as $filtro) {
            $valor = trim((string) $request->request->get($filtro, ''));
            if ($valor !== '') {
                $parametros[$filtro] = $valor;
            }
        }

        // En el POST el filtro va como filtro_id: "id" es el documento sobre
        // el que actua el boton.
        $id = trim((string) $request->request->get('filtro_id', ''));
        if ($id !== '') {
            $parametros['id'] = $id;
        }

        $pagina = max(1, (int) $request->request->get('pagina', 1));
        if ($pagina > 1) {
            $parametros['pagina'] = $pagina;
        }

        return $this->redirectToRoute('nobelio_documento_lista', $parametros);
    }

    /**
     * Ficha del documento con todo lo que trae el API.
     *
     * El retrieve devuelve el serializer completo —adquiriente, lineas con sus
     * impuestos y errores, todo anidado—, asi que basta una sola peticion. El
     * id es un UUID, no un serial como el del emisor, y se concatena a la url
     * del API: el requirement lo acota a esa forma.
     */
    #[Route('/nobelio/documento/detalle/{id}', name: 'nobelio_documento_detalle', requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function detalle(Nobelio $nobelio, string $id): Response
    {
        $respuesta = $nobelio->consumoGet("api/documentos/documento/{$id}/");
        if ($respuesta['error']) {
            $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");

            return $this->redirectToRoute('nobelio_documento_lista');
        }

        $documento = $respuesta['datos'];

        // Los cambios de estado ante la DIAN no vienen en el retrieve: tienen
        // su propio endpoint. Si falla, la ficha se pinta igual.
        $eventos = [];
        $respuestaEventos = $nobelio->consumoGetTodos('api/documentos/documento-evento/', ['documento' => $id]);
        if ($respuestaEventos['error']) {
            $this->addFlash('danger', "Nobelio: {$respuestaEventos['mensaje']}");
        } else {
            $eventos = $respuestaEventos['datos'];
        }

        // Los envios del documento al adquiriente por correo, uno por intento
        // que llego a la pasarela, haya salido o no. Si falla, la ficha se
        // pinta sin ellos.
        $notificaciones = [];
        $respuestaNotificaciones = $nobelio->consumoGetTodos('api/documentos/documento-notificacion/', ['documento' => $id]);
        if ($respuestaNotificaciones['error']) {
            $this->addFlash('danger', "Nobelio: {$respuestaNotificaciones['mensaje']}");
        } else {
            $notificaciones = $respuestaNotificaciones['datos'];
        }

        // Los avisos a los webhooks del emisor —al validarse o notificarse el
        // documento— tambien van por su endpoint. Igual que los eventos: si
        // falla, la ficha se pinta sin ellos.
        $avisos = [];
        $respuestaAvisos = $nobelio->consumoGetTodos('api/emisores/webhook-aviso/', ['documento' => $id]);
        if ($respuestaAvisos['error']) {
            $this->addFlash('danger', "Nobelio: {$respuestaAvisos['mensaje']}");
        } else {
            $avisos = $respuestaAvisos['datos'];
        }

        // El aviso solo trae el id del webhook; el nombre sale de los webhooks
        // del emisor. Si esto falla basta con el id, asi que no se avisa.
        $nombresWebhook = [];
        if ($avisos && !empty($documento['emisor'])) {
            $respuestaWebhooks = $nobelio->consumoGetTodos('api/emisores/webhook/', ['emisor' => $documento['emisor']]);
            if (!$respuestaWebhooks['error']) {
                foreach ($respuestaWebhooks['datos'] as $webhook) {
                    $nombresWebhook[$webhook['id']] = $webhook['nombre'] ?? '';
                }
            }
        }

        return $this->render('nobelio/documento/detalle.html.twig', [
            'documento' => $documento,
            'adquiriente' => $documento['adquiriente'] ?? [],
            'detalles' => $documento['detalles'] ?? [],
            'errores' => $documento['errores'] ?? [],
            'eventos' => $eventos,
            'notificaciones' => $notificaciones,
            'avisos' => $avisos,
            'nombresWebhook' => $nombresWebhook,
        ]);
    }

    /**
     * Descarga un archivo del documento: el XML firmado o el AttachedDocument.
     *
     * Los dos endpoints devuelven archivo y no JSON, asi que van por
     * consumoArchivo(); el contenido se recibe entero en memoria —un XML UBL
     * son unas decenas de KB— y se reemite como descarga. Cual se pide va en la
     * ruta y acotado por el requirement, igual que en accion(): se concatena a
     * la url del API y uno libre dejaria construir cualquier ruta.
     */
    #[Route('/nobelio/documento/descargar/{archivo}/{id}', name: 'nobelio_documento_descargar',
        requirements: ['archivo' => 'xml|attached', 'id' => '[0-9a-fA-F-]{36}'])]
    public function descargar(Nobelio $nobelio, string $archivo, string $id): Response
    {
        // Ninguno de los dos existe antes de firmar —el attached envuelve el
        // XML firmado—; Nobelio responde 400 explicando por que y ese es el
        // mensaje que sale.
        $respuesta = $nobelio->consumoArchivo("api/documentos/documento/{$id}/{$archivo}/");
        if ($respuesta['error']) {
            $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");

            // Las descargas se piden desde la ficha: se vuelve a ella.
            return $this->redirectToRoute('nobelio_documento_detalle', ['id' => $id]);
        }

        $descarga = new Response($respuesta['contenido'], Response::HTTP_OK, [
            'Content-Type' => $respuesta['tipo'],
        ]);
        $descarga->headers->set('Content-Disposition', $descarga->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            // El nombre lo pone Nobelio con el numero del documento ("FE1.xml",
            // "adFE1.xml"); el id solo es el respaldo por si no viniera.
            $respuesta['nombre'] !== '' ? $respuesta['nombre'] : "{$archivo}-{$id}.xml",
        ));

        return $descarga;
    }

    /**
     * Ejecuta sobre el documento la accion que toca en su estado.
     *
     * Hoy solo es emitir: en Nobelio lleva el documento a su estado final
     * —firma y envia, o, si ya estaba enviado sin veredicto, consulta y aplica
     * lo que diga la DIAN— y responde en "accion" cual de las dos hizo. La accion va en la ruta y no en el cuerpo para que las unicas admitidas
     * sean las del requirement: el id se concatena a la url del API y una
     * accion libre dejaria construir cualquier ruta.
     */
    #[Route('/nobelio/documento/accion/{accion}', name: 'nobelio_documento_accion', methods: ['POST'], requirements: ['accion' => 'emitir'])]
    public function accion(Request $request, Nobelio $nobelio, string $accion): Response
    {
        $id = (string) $request->request->get('id', '');

        if (!$this->isCsrfTokenValid('acciones-documento', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'La petición no es válida.');
        } elseif (!Nobelio::esUuid($id)) {
            $this->addFlash('danger', 'No se indicó sobre qué documento actuar.');
        } else {
            // Nobelio comprueba el estado y responde 400 explicando por que no
            // se puede (ya aceptado, rechazado...); ese es el mensaje que se
            // muestra.
            $respuesta = $nobelio->consumoPost("api/documentos/documento/{$id}/{$accion}/");
            if ($respuesta['error']) {
                $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
            } else {
                // Devuelve el estado en que queda con la descripcion de la
                // DIAN, que es lo que explica un rechazo.
                $datos = $respuesta['datos'];
                $mensaje = ($datos['accion'] ?? '') === 'consultado'
                    ? 'Consultado en la DIAN, sin reenviar.'
                    : 'Enviado a la DIAN.';
                $mensaje .= " Documento en estado '" . ($datos['estado'] ?? '') . "'.";
                if (!empty($datos['descripcion'])) {
                    $mensaje .= " DIAN: {$datos['descripcion']}";
                }

                // Rechazado, o enviado y aun sin veredicto: la peticion fue
                // bien, pero no es un exito.
                if (array_key_exists('es_valido', $datos) && !$datos['es_valido']) {
                    $this->addFlash('warning', $mensaje);
                } else {
                    $this->addFlash('success', $mensaje);
                }
            }
        }

        return $this->redirigirALista($request);
    }

    /**
     * Avisa la validacion a los webhooks del emisor y la da por respondida.
     *
     * Se pide desde el menu de acciones de la ficha, que solo la ofrece para
     * un aceptado con respuesta_validado en false, y vuelve a ella. No cabe en
     * accion(): no devuelve un estado DIAN sino los avisos que se mandaron,
     * uno por webhook con estado_validado.
     *
     * Nobelio vuelve a comprobar que este aceptado, sin respuesta y con algun
     * webhook, y responde 400 explicando cual falta; si ningun webhook
     * contesta 200 responde 502 y el documento sigue igual, asi que se puede
     * reintentar. En ambos casos ese es el mensaje que se muestra.
     *
     * El id va en la ruta, acotado a UUID, porque se concatena a la url del
     * API.
     */
    #[Route('/nobelio/documento/respuesta-validado/{id}', name: 'nobelio_documento_respuesta_validado', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function respuestaValidado(Request $request, Nobelio $nobelio, string $id): Response
    {
        if (!$this->isCsrfTokenValid('acciones-documento-detalle', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'La petición no es válida.');
        } else {
            $respuesta = $nobelio->consumoPost("api/documentos/documento/{$id}/respuesta-validado/");
            if ($respuesta['error']) {
                $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
            } else {
                $avisos = $respuesta['datos']['avisos'] ?? [];
                $conOk = count(array_filter($avisos, fn ($aviso) => ($aviso['codigo_http'] ?? null) === 200));
                $this->addFlash('success', sprintf(
                    'Validación respondida: %d de %d webhook%s contestó 200.',
                    $conOk,
                    count($avisos),
                    count($avisos) === 1 ? '' : 's',
                ));
            }
        }

        return $this->redirectToRoute('nobelio_documento_detalle', ['id' => $id]);
    }

    /**
     * Quita la marca respuesta_validado para poder avisar la validacion otra
     * vez.
     *
     * Solo quita la marca: Nobelio no envia nada ni toca los avisos ya
     * enviados. El documento vuelve a salir con respuesta_validado en false y
     * el menu vuelve a ofrecer responderlo. Si no estaba marcado responde
     * 400, y ese es el mensaje que se muestra.
     *
     * Se pide desde el menu de acciones de la ficha y vuelve a ella. El id va
     * en la ruta, acotado a UUID, porque se concatena a la url del API.
     */
    #[Route('/nobelio/documento/desmarcar-respuesta-validado/{id}', name: 'nobelio_documento_desmarcar_respuesta_validado', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function desmarcarRespuestaValidado(Request $request, Nobelio $nobelio, string $id): Response
    {
        if (!$this->isCsrfTokenValid('acciones-documento-detalle', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'La petición no es válida.');
        } else {
            $respuesta = $nobelio->consumoPost("api/documentos/documento/{$id}/desmarcar-respuesta-validado/");
            if ($respuesta['error']) {
                $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
            } else {
                $this->addFlash('success', 'Respuesta de validado desmarcada: la validación se puede avisar de nuevo.');
            }
        }

        return $this->redirectToRoute('nobelio_documento_detalle', ['id' => $id]);
    }

    /**
     * Devuelve a borrador un documento rechazado por la DIAN.
     *
     * Sirve cuando lo rechazado no estaba en los datos del documento (una
     * regla corregida en Nobelio, el certificado, la resolucion): despues se
     * emite otra vez con el mismo numero y un CUFE nuevo. Nobelio borra el
     * CUFE, el XML firmado, el track_id y el envio; los errores del rechazo
     * se quedan hasta el siguiente envio. Si no esta rechazado responde 400,
     * y ese es el mensaje que se muestra.
     *
     * Se pide desde el menu de acciones de la ficha y vuelve a ella. El id va
     * en la ruta, acotado a UUID, porque se concatena a la url del API.
     */
    #[Route('/nobelio/documento/reiniciar/{id}', name: 'nobelio_documento_reiniciar', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function reiniciar(Request $request, Nobelio $nobelio, string $id): Response
    {
        if (!$this->isCsrfTokenValid('acciones-documento-detalle', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'La petición no es válida.');
        } else {
            $respuesta = $nobelio->consumoPost("api/documentos/documento/{$id}/reiniciar/");
            if ($respuesta['error']) {
                $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
            } else {
                $this->addFlash('success', 'Documento reiniciado: quedó en borrador y se puede emitir de nuevo. La fecha de emisión debe ser la de hoy.');
            }
        }

        return $this->redirectToRoute('nobelio_documento_detalle', ['id' => $id]);
    }

    #[Route('/nobelio/documento/eliminar', name: 'nobelio_documento_eliminar', methods: ['POST'])]
    public function eliminar(Request $request, Nobelio $nobelio): Response
    {
        $id = (string) $request->request->get('id', '');

        if (!$this->isCsrfTokenValid('acciones-documento', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'La petición de borrado no es válida.');
        } elseif (!Nobelio::esUuid($id)) {
            $this->addFlash('danger', 'No se indicó qué documento eliminar.');
        } else {
            // Nobelio solo deja borrar lo que la DIAN no ha validado; si el
            // documento ya esta aceptado responde 400 explicando por que, y ese
            // es el mensaje que se muestra.
            $respuesta = $nobelio->consumoDelete("api/documentos/documento/{$id}/");
            if ($respuesta['error']) {
                $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
            } else {
                $this->addFlash('success', 'Documento eliminado.');
            }
        }

        return $this->redirigirALista($request);
    }

    #[Route('/nobelio/documento/errores/{id}', name: 'nobelio_documento_errores', requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function errores(Nobelio $nobelio, string $id): Response
    {
        // Se abre en ventana emergente desde la ficha del emisor, asi que un
        // fallo no redirige a ningun sitio: se muestra el mensaje en la propia
        // ventana y la tabla queda vacia.
        $documento = [];
        $errores = [];

        $respuesta = $nobelio->consumoGet("api/documentos/documento/{$id}/");
        if ($respuesta['error']) {
            $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
        } else {
            $documento = $respuesta['datos'];
            $errores = $documento['errores'] ?? [];
        }

        return $this->render('nobelio/documento/errores.html.twig', [
            'documento' => $documento,
            'errores' => $errores,
        ]);
    }
}
