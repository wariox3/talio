<?php
namespace App\Controller\nobelio;

use App\Utilidades\Nobelio;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\UrlType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class EmisorController extends AbstractController
{
    use FiltroCuentaTrait;

    // Los `tipo` que acepta POST api/emisores/software/ (SoftwareDianTipoEnum).
    private const TIPOS_SOFTWARE = [
        'Facturación electrónica' => 'facturacion',
        'Nómina electrónica' => 'nomina',
        'Documento equivalente electrónico' => 'documento_equivalente',
    ];

    // Tope de POST api/emisores/software/{id}/habilitar/: Nobelio corta a los
    // 75 s y gunicorn a los 120; con esto se le deja contestar.
    private const SEGUNDOS_HABILITAR = 110;

    // Los `motivo` con que termina habilitar/ (apps/emisores/servicios/habilitacion.py).
    private const MOTIVOS_HABILITAR = [
        'set_aceptado' => 'La DIAN aceptó el Set de Pruebas: el software y el emisor quedaron habilitados.',
        'sin_pendientes' => 'No quedan documentos pendientes: todos están aceptados o rechazados. Si hay rechazados, corríjalos y vuelva a llamar.',
        'con_errores' => 'Lo que queda no se pudo emitir: revise el error de cada documento.',
        'dian_sin_respuesta' => 'La DIAN no respondió y el proceso se cortó a mitad. Vuelva a llamar: sigue donde quedó.',
        'tiempo_agotado' => 'Se agotó el tiempo de la petición. Vuelva a llamar: sigue donde quedó, sin reenviar nada.',
    ];

    #[Route('/nobelio/emisor/lista', name: 'nobelio_emisor_lista')]
    public function lista(Request $request, Nobelio $nobelio): Response
    {
        $constructor = $this->createFormBuilder()
            ->add('search', TextType::class, ['required' => false]);
        $form = $this->agregarFiltroCuenta($constructor, $nobelio)
            ->add('btnFiltrar', SubmitType::class, ['label' => 'Filtrar'])
            ->add('btnAnterior', SubmitType::class, ['label' => 'Anterior'])
            ->add('btnSiguiente', SubmitType::class, ['label' => 'Siguiente'])
            ->getForm();
        $form->handleRequest($request);

        // La pagina viaja en un hidden propio, fuera del form, para poder
        // recalcularla despues de handleRequest sin pelearse con el form.
        $pagina = max(1, (int) $request->request->get('pagina', 1));
        $busqueda = '';
        $cuenta = null;

        if ($form->isSubmitted() && !$form->isValid()) {
            // Se lista sin filtros: hay que decirlo para que no pase por filtrado.
            $this->addFlash('danger', 'Hay un filtro con un valor no válido: se muestran todos los emisores.');
            $pagina = 1;
        } elseif ($form->isSubmitted()) {
            $busqueda = trim((string) $form->get('search')->getData());
            $cuenta = $form->get('cuenta')->getData();
            if ($form->get('btnFiltrar')->isClicked()) {
                $pagina = 1;
            } elseif ($form->get('btnAnterior')->isClicked()) {
                $pagina = max(1, $pagina - 1);
            } elseif ($form->get('btnSiguiente')->isClicked()) {
                $pagina++;
            }
        }

        $parametros = ['page' => $pagina];
        if ($busqueda !== '') {
            $parametros['search'] = $busqueda;
        }
        if ($cuenta !== null) {
            $parametros['cuenta'] = $cuenta;
        }

        $emisores = [];
        $total = 0;
        $hayAnterior = false;
        $haySiguiente = false;

        $respuesta = $nobelio->consumoGet('api/emisores/emisor/', $parametros);
        if ($respuesta['error']) {
            $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
        } else {
            // DRF pagina con PageNumberPagination: {count, next, previous, results}.
            $datos = $respuesta['datos'];
            $emisores = $datos['results'] ?? [];
            $total = (int) ($datos['count'] ?? 0);
            $hayAnterior = !empty($datos['previous']);
            $haySiguiente = !empty($datos['next']);
        }

        return $this->render('nobelio/emisor/lista.html.twig', [
            'form' => $form->createView(),
            'emisores' => $emisores,
            // [id => nombre]: el emisor solo trae el id de su cuenta, y los
            // nombres ya se consultaron para el filtro.
            'cuentas' => array_flip($form->get('cuenta')->getConfig()->getOption('choices')),
            'total' => $total,
            'pagina' => $pagina,
            'hayAnterior' => $hayAnterior,
            'haySiguiente' => $haySiguiente,
        ]);
    }

    /**
     * Elimina un emisor desde la lista. El id se concatena a la url del API,
     * asi que se acota antes de usarlo.
     */
    #[Route('/nobelio/emisor/eliminar', name: 'nobelio_emisor_eliminar', methods: ['POST'])]
    public function eliminar(Request $request, Nobelio $nobelio): Response
    {
        $emisor = (string) $request->request->get('emisor', '');

        if (!$this->isCsrfTokenValid('emisores', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'La petición de borrado no es válida.');
        } elseif (!ctype_digit($emisor)) {
            $this->addFlash('danger', 'No se indicó qué emisor eliminar.');
        } else {
            $respuesta = $nobelio->consumoDelete("api/emisores/emisor/{$emisor}/");
            if ($respuesta['error']) {
                $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
            } else {
                $this->addFlash('success', 'Emisor eliminado.');
            }
        }

        return $this->redirectToRoute('nobelio_emisor_lista');
    }

    /**
     * Edita solo la referencia_externa del emisor, en ventana aparte desde la
     * lista. Va por PATCH con ese unico campo para no tocar el resto. El id se
     * concatena a la url del API: el requirement lo acota.
     */
    #[Route('/nobelio/emisor/editar/{id}', name: 'nobelio_emisor_editar', requirements: ['id' => '\\d+'])]
    public function editar(Request $request, Nobelio $nobelio, int $id): Response
    {
        $emisor = [];
        $respuestaEmisor = $nobelio->consumoGet("api/emisores/emisor/{$id}/");
        if ($respuestaEmisor['error']) {
            $this->addFlash('danger', "Nobelio: {$respuestaEmisor['mensaje']}");
        } else {
            $emisor = $respuestaEmisor['datos'];
        }

        $form = $this->createFormBuilder(['referenciaExterna' => $emisor['referencia_externa'] ?? null])
            ->add('referenciaExterna', TextType::class, ['required' => false])
            ->add('btnGuardar', SubmitType::class, ['label' => 'Guardar'])
            ->getForm();
        $form->handleRequest($request);

        if ($emisor && $form->isSubmitted() && $form->isValid()) {
            $respuesta = $nobelio->consumoPatch("api/emisores/emisor/{$id}/", [
                'referencia_externa' => trim((string) $form->get('referenciaExterna')->getData()),
            ]);
            if ($respuesta['error']) {
                $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
            } else {
                $this->addFlash('success', 'Emisor actualizado. Recargue la lista para ver los cambios.');

                return $this->redirectToRoute('nobelio_emisor_editar', ['id' => $id]);
            }
        }

        return $this->render('nobelio/emisor/editar.html.twig', [
            'form' => $form->createView(),
            'emisor' => $emisor,
        ]);
    }

    #[Route('/nobelio/emisor/detalle/{id}', name: 'nobelio_emisor_detalle', requirements: ['id' => '\\d+'])]
    public function detalle(Nobelio $nobelio, int $id): Response
    {
        $respuesta = $nobelio->consumoGet("api/emisores/emisor/{$id}/");
        if ($respuesta['error']) {
            $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
            return $this->redirectToRoute('nobelio_emisor_lista');
        }

        $emisor = $respuesta['datos'];

        $certificados = [];
        $listaCertificados = $nobelio->consumoGet('api/emisores/certificado/', ['emisor' => $id]);
        if ($listaCertificados['error']) {
            $this->addFlash('danger', "Nobelio: {$listaCertificados['mensaje']}");
        } else {
            $certificados = $listaCertificados['datos']['results'] ?? [];
        }

        $software = [];
        $listaSoftware = $nobelio->consumoGet('api/emisores/software/', ['emisor' => $id]);
        if ($listaSoftware['error']) {
            $this->addFlash('danger', "Nobelio: {$listaSoftware['mensaje']}");
        } else {
            $software = $listaSoftware['datos']['results'] ?? [];
        }

        $resoluciones = [];
        $listaResoluciones = $nobelio->consumoGet('api/emisores/resolucion/', ['emisor' => $id]);
        if ($listaResoluciones['error']) {
            $this->addFlash('danger', "Nobelio: {$listaResoluciones['mensaje']}");
        } else {
            $resoluciones = $this->marcarHabilitadas($nobelio, $emisor, $listaResoluciones['datos']['results'] ?? []);
        }

        $webhooks = [];
        $listaWebhooks = $nobelio->consumoGet('api/emisores/webhook/', ['emisor' => $id]);
        if ($listaWebhooks['error']) {
            $this->addFlash('danger', "Nobelio: {$listaWebhooks['mensaje']}");
        } else {
            $webhooks = $listaWebhooks['datos']['results'] ?? [];
        }

        return $this->render('nobelio/emisor/detalle.html.twig', [
            'emisor' => $emisor,
            'certificados' => $certificados,
            'software' => $software,
            'resoluciones' => $resoluciones,
            'webhooks' => $webhooks,
        ]);
    }

    /**
     * Ventana para registrar un webhook del emisor.
     *
     * Nobelio pide nombre y URL, y las dos banderas dicen de que se le avisa:
     * de la validacion de la DIAN y de la notificacion al adquiriente. La URL
     * tiene que ser HTTPS —el aviso lleva datos fiscales—; eso lo valida
     * Nobelio y su mensaje es el que se muestra. El emisor sale del detalle
     * desde donde se abre.
     */
    /**
     * Le pone a cada resolucion `habilitada`: si el emisor ya esta habilitado
     * ante la DIAN para la operacion que esa resolucion numera. Con eso el
     * detalle deja de ofrecer documentos de prueba, que ya no hacen falta.
     *
     * La resolucion trae `tipo_factura` como id del catalogo, no como codigo,
     * asi que se cruza con el catalogo: el 20 es documento equivalente y los
     * demas (01 factura, 05 documento soporte) van con facturacion. Si el
     * catalogo falla o el tipo no aparece, queda sin marcar y se sigue
     * ofreciendo crear: Nobelio dira si no se puede.
     */
    private function marcarHabilitadas(Nobelio $nobelio, array $emisor, array $resoluciones): array
    {
        if (!$resoluciones) {
            return [];
        }

        $codigos = [];
        $catalogo = $nobelio->consumoGetTodos('api/catalogos/tipo-factura/');
        if (!$catalogo['error']) {
            $codigos = array_column($catalogo['datos'], 'codigo', 'id');
        }

        foreach ($resoluciones as &$resolucion) {
            $codigo = $codigos[$resolucion['tipo_factura'] ?? ''] ?? null;
            $campo = $codigo === '20' ? 'habilitado_documento_equivalente' : 'habilitado_facturacion';
            $resolucion['habilitada'] = $codigo !== null && !empty($emisor[$campo]);
        }
        unset($resolucion);

        return $resoluciones;
    }

    #[Route('/nobelio/emisor/webhook-nuevo/{id}', name: 'nobelio_emisor_webhook_nuevo', requirements: ['id' => '\\d+'])]
    public function webhookNuevo(Request $request, Nobelio $nobelio, int $id): Response
    {
        $form = $this->formularioWebhook();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $respuesta = $nobelio->consumoPost('api/emisores/webhook/', ['emisor' => $id] + $this->datosWebhook($form));
            if ($respuesta['error']) {
                // Sin redirect: asi el form conserva lo digitado para corregir.
                $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
            } else {
                $this->addFlash('success', sprintf(
                    'Webhook %s registrado. Recargue el detalle del emisor para verlo.',
                    $respuesta['datos']['id'] ?? '',
                ));

                return $this->redirectToRoute('nobelio_emisor_webhook_nuevo', ['id' => $id]);
            }
        }

        $emisor = [];
        $respuestaEmisor = $nobelio->consumoGet("api/emisores/emisor/{$id}/");
        if ($respuestaEmisor['error']) {
            $this->addFlash('danger', "Nobelio: {$respuestaEmisor['mensaje']}");
        } else {
            $emisor = $respuestaEmisor['datos'];
        }

        return $this->render('nobelio/emisor/webhook.html.twig', [
            'form' => $form->createView(),
            'emisor' => $emisor,
            'webhook' => [],
        ]);
    }

    /**
     * Ventana para editar un webhook: nombre, URL y de que se le avisa.
     *
     * Va por PATCH y sin `emisor`: Nobelio no deja cambiar un webhook de
     * emisor, y mandarlo solo serviria para arriesgar ese 400. El form se llena
     * con lo que tiene Nobelio en el GET y, si el guardado falla, conserva lo
     * digitado. El id es un entero que se concatena a la url del API: el
     * requirement lo acota.
     */
    #[Route('/nobelio/emisor/webhook-editar/{id}', name: 'nobelio_emisor_webhook_editar', requirements: ['id' => '\\d+'])]
    public function webhookEditar(Request $request, Nobelio $nobelio, int $id): Response
    {
        $webhook = [];
        $respuestaWebhook = $nobelio->consumoGet("api/emisores/webhook/{$id}/");
        if ($respuestaWebhook['error']) {
            $this->addFlash('danger', "Nobelio: {$respuestaWebhook['mensaje']}");
        } else {
            $webhook = $respuestaWebhook['datos'];
        }

        $form = $this->formularioWebhook($webhook);
        $form->handleRequest($request);

        if ($webhook && $form->isSubmitted() && $form->isValid()) {
            $respuesta = $nobelio->consumoPatch("api/emisores/webhook/{$id}/", $this->datosWebhook($form));
            if ($respuesta['error']) {
                $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
            } else {
                $this->addFlash('success', 'Webhook actualizado. Recargue el detalle del emisor para ver los cambios.');

                return $this->redirectToRoute('nobelio_emisor_webhook_editar', ['id' => $id]);
            }
        }

        $emisor = [];
        if (!empty($webhook['emisor'])) {
            $respuestaEmisor = $nobelio->consumoGet("api/emisores/emisor/{$webhook['emisor']}/");
            if (!$respuestaEmisor['error']) {
                $emisor = $respuestaEmisor['datos'];
            }
        }

        return $this->render('nobelio/emisor/webhook.html.twig', [
            'form' => $form->createView(),
            'emisor' => $emisor,
            'webhook' => $webhook,
        ]);
    }

    /**
     * El form del webhook, vacio para el alta o con lo que tiene Nobelio para
     * editar.
     */
    private function formularioWebhook(array $webhook = []): FormInterface
    {
        return $this->createFormBuilder([
            'nombre' => $webhook['nombre'] ?? null,
            'url' => $webhook['url'] ?? null,
            'estadoValidado' => (bool) ($webhook['estado_validado'] ?? false),
            'estadoNotificado' => (bool) ($webhook['estado_notificado'] ?? false),
        ])
            ->add('nombre', TextType::class, ['attr' => ['maxlength' => 150]])
            // Sin protocolo por defecto: si no se escribe https:// que lo diga
            // Nobelio, en vez de completarlo aqui con http://.
            ->add('url', UrlType::class, ['default_protocol' => null, 'attr' => ['maxlength' => 500, 'placeholder' => 'https://']])
            // Con el que Nobelio firma los avisos; sin el no manda ninguno. Es
            // de solo escritura —nunca vuelve en el GET—, asi que sale vacio.
            ->add('secreto', TextType::class, ['required' => false, 'attr' => ['maxlength' => 255, 'autocomplete' => 'off']])
            ->add('estadoValidado', CheckboxType::class, ['required' => false])
            ->add('estadoNotificado', CheckboxType::class, ['required' => false])
            ->add('btnGuardar', SubmitType::class, ['label' => 'Guardar'])
            ->getForm();
    }

    /**
     * Lo que se manda a Nobelio, igual en el alta y en la edicion. El secreto
     * solo va si se digito: mandarlo vacio lo borraria.
     */
    private function datosWebhook(FormInterface $form): array
    {
        $datos = [
            'nombre' => trim((string) $form->get('nombre')->getData()),
            'url' => trim((string) $form->get('url')->getData()),
            'estado_validado' => (bool) $form->get('estadoValidado')->getData(),
            'estado_notificado' => (bool) $form->get('estadoNotificado')->getData(),
        ];
        $secreto = trim((string) $form->get('secreto')->getData());
        if ($secreto !== '') {
            $datos['secreto'] = $secreto;
        }

        return $datos;
    }

    /**
     * Elimina un webhook y vuelve al detalle del emisor, en su pestaña.
     *
     * El id del webhook es un entero y se concatena a la url del API, asi que
     * se acota antes de usarlo. El emisor solo sirve para volver.
     */
    #[Route('/nobelio/emisor/webhook-eliminar/{id}', name: 'nobelio_emisor_webhook_eliminar', methods: ['POST'], requirements: ['id' => '\\d+'])]
    public function webhookEliminar(Request $request, Nobelio $nobelio, int $id): Response
    {
        $webhook = (string) $request->request->get('webhook', '');

        if (!$this->isCsrfTokenValid('webhooks-emisor', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'La petición de borrado no es válida.');
        } elseif (!ctype_digit($webhook)) {
            $this->addFlash('danger', 'No se indicó qué webhook eliminar.');
        } else {
            $respuesta = $nobelio->consumoDelete("api/emisores/webhook/{$webhook}/");
            if ($respuesta['error']) {
                $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
            } else {
                $this->addFlash('success', 'Webhook eliminado.');
            }
        }

        return $this->redirectToRoute('nobelio_emisor_detalle', ['id' => $id, '_fragment' => 'webhooks']);
    }

    /**
     * Ventana que consulta en la DIAN las resoluciones del emisor y muestra
     * lo que responde, separado por software.
     *
     * Nobelio pregunta los rangos de numeracion (GetNumberingRange) con cada
     * software del emisor que se numera con resolucion —facturacion y
     * documento equivalente; el de nomina no— y no guarda nada. Sin ninguno
     * responde 400, y si la DIAN falla con alguno, 502.
     *
     * La clave tecnica no viaja; solo se dice si la DIAN la trae. Cuando un
     * software no tiene rangos, `descripcion` es la que explica por que ("No
     * registra prefijos asociados al codigo de software"), y por eso se
     * muestra siempre.
     *
     * Guardarlas es cosa de resolucionImportar(), que se ofrece en la pestaña
     * de resoluciones.
     */
    #[Route('/nobelio/software/resolucion-consulta/{id}', name: 'nobelio_software_resolucion_consulta', requirements: ['id' => '\\d+'])]
    public function resolucionConsulta(Nobelio $nobelio, int $id): Response
    {
        $softwares = [];
        $respuesta = $nobelio->consumoGet('api/emisores/software/resolucion-consulta/', ['emisor' => $id]);
        if ($respuesta['error']) {
            $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
        } else {
            $softwares = $respuesta['datos']['softwares'] ?? [];
        }

        return $this->render('nobelio/emisor/resolucion_consulta.html.twig', [
            'emisor' => $id,
            'softwares' => $softwares,
            'tiposSoftware' => array_flip(self::TIPOS_SOFTWARE),
        ]);
    }

    /**
     * Importa de la DIAN las resoluciones del emisor y vuelve a su detalle,
     * en la pestaña de resoluciones.
     *
     * Nobelio pregunta a la DIAN con cada software aceptado del emisor
     * —facturacion y documento equivalente; el de nomina no se numera con
     * resolucion— y crea las que al emisor le falten, comparando prefijo y
     * numero, con su clave tecnica. Las que ya tiene no las toca, y el tipo
     * de factura lo decide el software: 01 el de facturacion y 20 el de
     * documento equivalente. Sin ningun software aceptado, o si la DIAN no
     * devuelve rangos, responde 400 y su mensaje es el que se muestra.
     *
     * Comparte formulario y token con resolucionEliminar(): el boton solo
     * cambia el destino con `formaction`.
     */
    #[Route('/nobelio/emisor/resolucion-importar/{id}', name: 'nobelio_emisor_resolucion_importar', methods: ['POST'], requirements: ['id' => '\\d+'])]
    public function resolucionImportar(Request $request, Nobelio $nobelio, int $id): Response
    {
        if (!$this->isCsrfTokenValid('resoluciones-emisor', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'La petición de importación no es válida.');
        } else {
            $respuesta = $nobelio->consumoPost('api/emisores/resolucion/importar-dian/', ['emisor' => $id]);
            if ($respuesta['error']) {
                $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
            } else {
                // Nobelio solo dice cuantas creo: cero quiere decir que el
                // emisor ya las tenia todas.
                $creadas = (int) ($respuesta['datos']['creadas'] ?? 0);
                $this->addFlash('success', match (true) {
                    $creadas === 0 => 'No hay resoluciones nuevas: el emisor ya tiene todas las que devuelve la DIAN.',
                    $creadas === 1 => 'Se importó 1 resolución de la DIAN.',
                    default => "Se importaron {$creadas} resoluciones de la DIAN.",
                });
            }
        }

        return $this->redirectToRoute('nobelio_emisor_detalle', ['id' => $id, '_fragment' => 'resoluciones']);
    }

    /**
     * Ventana para registrar una resolucion del emisor a mano.
     *
     * Lo normal es importarlas de la DIAN con resolucionImportar(); esta es
     * para la que la DIAN no devuelve o todavia no se puede consultar. El
     * emisor sale del detalle desde donde se abre y el tipo de factura se
     * elige del catalogo: Nobelio lo espera como id, no como codigo. El
     * consecutivo es opcional —sin el, Nobelio arranca en el rango desde—, y
     * la clave tecnica tambien, pero sin ella no se puede calcular el CUFE.
     */
    #[Route('/nobelio/emisor/resolucion-nueva/{id}', name: 'nobelio_emisor_resolucion_nueva', requirements: ['id' => '\\d+'])]
    public function resolucionNueva(Request $request, Nobelio $nobelio, int $id): Response
    {
        $form = $this->formularioResolucion([], $this->opcionesTipoFactura($nobelio));
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $respuesta = $nobelio->consumoPost('api/emisores/resolucion/', [
                'emisor' => $id,
                'tipo_factura' => (int) $form->get('tipoFactura')->getData(),
            ] + $this->datosResolucion($form));
            if ($respuesta['error']) {
                // Sin redirect: asi el form conserva lo digitado para corregir.
                $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
            } else {
                $this->addFlash('success', sprintf(
                    'Resolución %s registrada. Recargue el detalle del emisor para verla.',
                    $respuesta['datos']['id'] ?? '',
                ));

                return $this->redirectToRoute('nobelio_emisor_resolucion_nueva', ['id' => $id]);
            }
        }

        $emisor = [];
        $respuestaEmisor = $nobelio->consumoGet("api/emisores/emisor/{$id}/");
        if ($respuestaEmisor['error']) {
            $this->addFlash('danger', "Nobelio: {$respuestaEmisor['mensaje']}");
        } else {
            $emisor = $respuestaEmisor['datos'];
        }

        return $this->render('nobelio/emisor/resolucion.html.twig', [
            'form' => $form->createView(),
            'emisor' => $emisor,
            'resolucion' => [],
        ]);
    }

    /**
     * Ventana para editar una resolucion: numero, fechas, rango, consecutivo
     * y si esta activa.
     *
     * Va por PATCH, como webhookEditar(), y sin `emisor` ni `tipo_factura`:
     * ninguno de los dos se cambia desde aqui. La clave tecnica es de solo
     * escritura en Nobelio —nunca vuelve en el GET—, asi que el campo sale
     * vacio y solo se manda si se digita: en blanco se conserva la que hay.
     */
    #[Route('/nobelio/emisor/resolucion-editar/{id}', name: 'nobelio_emisor_resolucion_editar', requirements: ['id' => '\\d+'])]
    public function resolucionEditar(Request $request, Nobelio $nobelio, int $id): Response
    {
        $resolucion = [];
        $respuestaResolucion = $nobelio->consumoGet("api/emisores/resolucion/{$id}/");
        if ($respuestaResolucion['error']) {
            $this->addFlash('danger', "Nobelio: {$respuestaResolucion['mensaje']}");
        } else {
            $resolucion = $respuestaResolucion['datos'];
        }

        $form = $this->formularioResolucion($resolucion);
        $form->handleRequest($request);

        if ($resolucion && $form->isSubmitted() && $form->isValid()) {
            $respuesta = $nobelio->consumoPatch("api/emisores/resolucion/{$id}/", $this->datosResolucion($form));
            if ($respuesta['error']) {
                // Sin redirect: asi el form conserva lo digitado para corregir.
                $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
            } else {
                $this->addFlash('success', 'Resolución actualizada. Recargue el detalle del emisor para ver los cambios.');

                return $this->redirectToRoute('nobelio_emisor_resolucion_editar', ['id' => $id]);
            }
        }

        $emisor = [];
        if (!empty($resolucion['emisor'])) {
            $respuestaEmisor = $nobelio->consumoGet("api/emisores/emisor/{$resolucion['emisor']}/");
            if (!$respuestaEmisor['error']) {
                $emisor = $respuestaEmisor['datos'];
            }
        }

        return $this->render('nobelio/emisor/resolucion.html.twig', [
            'form' => $form->createView(),
            'emisor' => $emisor,
            'resolucion' => $resolucion,
        ]);
    }

    /**
     * El form de la resolucion, vacio para el alta o con lo que tiene Nobelio
     * para editar.
     *
     * El tipo de factura solo se pide en el alta —despues no se cambia—, y
     * por eso el campo solo existe cuando llegan sus opciones. El consecutivo
     * es obligatorio al editar y opcional al crear.
     */
    private function formularioResolucion(array $resolucion = [], array $tiposFactura = []): FormInterface
    {
        $editando = (bool) $resolucion;

        $builder = $this->createFormBuilder([
            'numeroResolucion' => $resolucion['numero_resolucion'] ?? null,
            'fechaResolucion' => $resolucion['fecha_resolucion'] ?? null,
            'prefijo' => $resolucion['prefijo'] ?? null,
            'rangoDesde' => $resolucion['rango_desde'] ?? null,
            'rangoHasta' => $resolucion['rango_hasta'] ?? null,
            'consecutivoActual' => $resolucion['consecutivo_actual'] ?? null,
            'vigenteDesde' => $resolucion['vigente_desde'] ?? null,
            'vigenteHasta' => $resolucion['vigente_hasta'] ?? null,
            'ambiente' => isset($resolucion['ambiente']) ? (string) $resolucion['ambiente'] : null,
            // Una resolucion nueva nace activa, igual que en Nobelio.
            'activa' => $editando ? (bool) ($resolucion['activa'] ?? false) : true,
        ]);
        if (!$editando) {
            $builder->add('tipoFactura', ChoiceType::class, ['choices' => $tiposFactura]);
        }

        return $builder
            ->add('numeroResolucion', TextType::class, ['attr' => ['maxlength' => 50]])
            // `input` string: las fechas van y vuelven como 'Y-m-d', que es
            // como las manda y las espera Nobelio.
            ->add('fechaResolucion', DateType::class, ['widget' => 'single_text', 'input' => 'string'])
            ->add('prefijo', TextType::class, ['required' => false, 'attr' => ['maxlength' => 10]])
            ->add('rangoDesde', IntegerType::class, ['attr' => ['min' => 0]])
            ->add('rangoHasta', IntegerType::class, ['attr' => ['min' => 0]])
            ->add('consecutivoActual', IntegerType::class, ['required' => $editando, 'attr' => ['min' => 0]])
            ->add('vigenteDesde', DateType::class, ['widget' => 'single_text', 'input' => 'string'])
            ->add('vigenteHasta', DateType::class, ['widget' => 'single_text', 'input' => 'string'])
            ->add('claveTecnica', TextType::class, ['required' => false, 'attr' => ['maxlength' => 255, 'autocomplete' => 'off']])
            // Nobelio lo exige en el alta: no se deduce del numero, lo indica
            // quien crea la resolucion. Se puede corregir al editar.
            ->add('ambiente', ChoiceType::class, [
                'choices' => ['1 - Producción' => '1', '2 - Habilitación' => '2'],
                'placeholder' => $editando ? false : 'Seleccione...',
            ])
            ->add('activa', CheckboxType::class, ['required' => false])
            ->add('btnGuardar', SubmitType::class, ['label' => 'Guardar'])
            ->getForm();
    }

    /**
     * Lo que se manda a Nobelio, igual en el alta y en la edicion. La clave
     * tecnica solo va si se digito: mandarla vacia la borraria. El
     * consecutivo solo falta en el alta, y sin el Nobelio toma el rango desde.
     */
    private function datosResolucion(FormInterface $form): array
    {
        $datos = [
            'numero_resolucion' => trim((string) $form->get('numeroResolucion')->getData()),
            'fecha_resolucion' => $form->get('fechaResolucion')->getData(),
            'prefijo' => trim((string) $form->get('prefijo')->getData()),
            'rango_desde' => $form->get('rangoDesde')->getData(),
            'rango_hasta' => $form->get('rangoHasta')->getData(),
            'vigente_desde' => $form->get('vigenteDesde')->getData(),
            'vigente_hasta' => $form->get('vigenteHasta')->getData(),
            'activa' => (bool) $form->get('activa')->getData(),
            'ambiente' => (int) $form->get('ambiente')->getData(),
        ];
        $consecutivo = $form->get('consecutivoActual')->getData();
        if ($consecutivo !== null) {
            $datos['consecutivo_actual'] = $consecutivo;
        }
        $claveTecnica = trim((string) $form->get('claveTecnica')->getData());
        if ($claveTecnica !== '') {
            $datos['clave_tecnica'] = $claveTecnica;
        }

        return $datos;
    }

    /**
     * Los tipos de factura activos del catalogo para el ChoiceType del alta:
     * "codigo - nombre" => id, que es lo que espera `tipo_factura`.
     */
    private function opcionesTipoFactura(Nobelio $nobelio): array
    {
        $respuesta = $nobelio->consumoGetTodos('api/catalogos/tipo-factura/');
        if ($respuesta['error']) {
            $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");

            return [];
        }

        $opciones = [];
        foreach ($respuesta['datos'] as $tipo) {
            if ($tipo['activo'] ?? true) {
                $opciones["{$tipo['codigo']} - {$tipo['nombre']}"] = (string) $tipo['id'];
            }
        }

        return $opciones;
    }

    /**
     * Elimina una resolucion y vuelve al detalle del emisor, en su pestaña.
     *
     * Igual que en webhookEliminar(): el id de la resolucion se concatena a
     * la url del API, asi que se acota antes de usarlo, y el emisor solo
     * sirve para volver.
     */
    #[Route('/nobelio/emisor/resolucion-eliminar/{id}', name: 'nobelio_emisor_resolucion_eliminar', methods: ['POST'], requirements: ['id' => '\\d+'])]
    public function resolucionEliminar(Request $request, Nobelio $nobelio, int $id): Response
    {
        $resolucion = (string) $request->request->get('resolucion', '');

        if (!$this->isCsrfTokenValid('resoluciones-emisor', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'La petición de borrado no es válida.');
        } elseif (!ctype_digit($resolucion)) {
            $this->addFlash('danger', 'No se indicó qué resolución eliminar.');
        } else {
            $respuesta = $nobelio->consumoDelete("api/emisores/resolucion/{$resolucion}/");
            if ($respuesta['error']) {
                $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
            } else {
                $this->addFlash('success', 'Resolución eliminada.');
            }
        }

        return $this->redirectToRoute('nobelio_emisor_detalle', ['id' => $id, '_fragment' => 'resoluciones']);
    }

    /**
     * Ventana para editar un software: identificador, PIN y TestSetId.
     *
     * Va por PATCH, como webhookEditar(), y sin `emisor` ni `tipo`: Nobelio
     * no deja cambiar ninguno de los dos. El PIN es de solo escritura en
     * Nobelio —nunca vuelve en el GET—, asi que el campo sale vacio y solo se
     * manda si se digita: en blanco se conserva el que hay. Con el Set de
     * Pruebas aceptado Nobelio rechaza cualquier cambio; por eso el detalle
     * solo ofrece editar los que estan sin habilitar.
     */
    #[Route('/nobelio/emisor/software-editar/{id}', name: 'nobelio_emisor_software_editar', requirements: ['id' => '\\d+'])]
    public function softwareEditar(Request $request, Nobelio $nobelio, int $id): Response
    {
        $software = [];
        $respuestaSoftware = $nobelio->consumoGet("api/emisores/software/{$id}/");
        if ($respuestaSoftware['error']) {
            $this->addFlash('danger', "Nobelio: {$respuestaSoftware['mensaje']}");
        } else {
            $software = $respuestaSoftware['datos'];
        }

        $form = $this->createFormBuilder([
            'identificador' => $software['identificador'] ?? null,
            'testSetId' => $software['test_set_id'] ?? null,
        ])
            ->add('identificador', TextType::class, ['attr' => ['maxlength' => 100]])
            ->add('pin', TextType::class, ['required' => false, 'attr' => ['maxlength' => 100, 'autocomplete' => 'off']])
            ->add('testSetId', TextType::class, ['required' => false, 'attr' => ['maxlength' => 100]])
            ->add('btnGuardar', SubmitType::class, ['label' => 'Guardar'])
            ->getForm();
        $form->handleRequest($request);

        if ($software && $form->isSubmitted() && $form->isValid()) {
            $datos = [
                'identificador' => trim((string) $form->get('identificador')->getData()),
                'test_set_id' => trim((string) $form->get('testSetId')->getData()),
            ];
            $pin = trim((string) $form->get('pin')->getData());
            if ($pin !== '') {
                $datos['pin'] = $pin;
            }

            $respuesta = $nobelio->consumoPatch("api/emisores/software/{$id}/", $datos);
            if ($respuesta['error']) {
                // Sin redirect: asi el form conserva lo digitado para corregir.
                $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
            } else {
                $this->addFlash('success', 'Software actualizado. Recargue el detalle del emisor para ver los cambios.');

                return $this->redirectToRoute('nobelio_emisor_software_editar', ['id' => $id]);
            }
        }

        $emisor = [];
        if (!empty($software['emisor'])) {
            $respuestaEmisor = $nobelio->consumoGet("api/emisores/emisor/{$software['emisor']}/");
            if (!$respuestaEmisor['error']) {
                $emisor = $respuestaEmisor['datos'];
            }
        }

        return $this->render('nobelio/emisor/software_editar.html.twig', [
            'form' => $form->createView(),
            'emisor' => $emisor,
            'software' => $software,
        ]);
    }

    /**
     * Elimina un software y vuelve al detalle del emisor, en su pestaña.
     *
     * Igual que en webhookEliminar(): el id del software se concatena a la
     * url del API, asi que se acota antes de usarlo, y el emisor solo sirve
     * para volver.
     */
    #[Route('/nobelio/emisor/software-eliminar/{id}', name: 'nobelio_emisor_software_eliminar', methods: ['POST'], requirements: ['id' => '\\d+'])]
    public function softwareEliminar(Request $request, Nobelio $nobelio, int $id): Response
    {
        $software = (string) $request->request->get('software', '');

        if (!$this->isCsrfTokenValid('software-emisor', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'La petición de borrado no es válida.');
        } elseif (!ctype_digit($software)) {
            $this->addFlash('danger', 'No se indicó qué software eliminar.');
        } else {
            $respuesta = $nobelio->consumoDelete("api/emisores/software/{$software}/");
            if ($respuesta['error']) {
                $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
            } else {
                $this->addFlash('success', 'Software eliminado.');
            }
        }

        return $this->redirectToRoute('nobelio_emisor_detalle', ['id' => $id, '_fragment' => 'software']);
    }

    /**
     * Desactiva la habilitacion de un software y vuelve al detalle del
     * emisor, en su pestaña.
     *
     * Nobelio baja `set_pruebas_aceptado` del software y la bandera
     * `habilitado_*` del emisor para esa operacion. Comparte formulario y
     * token con softwareEliminar(): el boton solo cambia el destino con
     * `formaction`.
     */
    #[Route('/nobelio/emisor/software-desactivar/{id}', name: 'nobelio_emisor_software_desactivar', methods: ['POST'], requirements: ['id' => '\\d+'])]
    public function softwareDesactivar(Request $request, Nobelio $nobelio, int $id): Response
    {
        $software = (string) $request->request->get('software', '');

        if (!$this->isCsrfTokenValid('software-emisor', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'La petición de desactivación no es válida.');
        } elseif (!ctype_digit($software)) {
            $this->addFlash('danger', 'No se indicó qué software desactivar.');
        } else {
            $respuesta = $nobelio->consumoPost("api/emisores/software/{$software}/desactivar/");
            if ($respuesta['error']) {
                $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
            } else {
                $this->addFlash('success', 'Software desactivado.');
            }
        }

        return $this->redirectToRoute('nobelio_emisor_detalle', ['id' => $id, '_fragment' => 'software']);
    }

    /**
     * Ventana para registrar un software del emisor.
     *
     * Pide lo que Nobelio exige (tipo, identificador y PIN) mas el TestSetId,
     * que es opcional pero sin el no se puede enviar el Set de Pruebas; el
     * emisor sale del detalle desde donde se abre. El resto —fabricante,
     * codigo del PT— tiene default en Nobelio.
     */
    #[Route('/nobelio/emisor/software-nuevo/{id}', name: 'nobelio_emisor_software_nuevo', requirements: ['id' => '\\d+'])]
    public function softwareNuevo(Request $request, Nobelio $nobelio, int $id): Response
    {
        $form = $this->createFormBuilder()
            ->add('tipo', ChoiceType::class, ['choices' => self::TIPOS_SOFTWARE])
            ->add('identificador', TextType::class, ['attr' => ['maxlength' => 100]])
            ->add('pin', TextType::class, ['attr' => ['maxlength' => 100]])
            ->add('testSetId', TextType::class, ['required' => false, 'attr' => ['maxlength' => 100]])
            ->add('btnGuardar', SubmitType::class, ['label' => 'Guardar'])
            ->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $respuesta = $nobelio->consumoPost('api/emisores/software/', [
                'emisor' => $id,
                'tipo' => $form->get('tipo')->getData(),
                'identificador' => trim((string) $form->get('identificador')->getData()),
                'pin' => trim((string) $form->get('pin')->getData()),
                'test_set_id' => trim((string) $form->get('testSetId')->getData()),
            ]);
            if ($respuesta['error']) {
                // Sin redirect: asi el form conserva lo digitado para corregir.
                $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
            } else {
                $this->addFlash('success', sprintf(
                    'Software %s registrado. Recargue el detalle del emisor para verlo.',
                    $respuesta['datos']['id'] ?? '',
                ));

                return $this->redirectToRoute('nobelio_emisor_software_nuevo', ['id' => $id]);
            }
        }

        $emisor = [];
        $respuestaEmisor = $nobelio->consumoGet("api/emisores/emisor/{$id}/");
        if ($respuestaEmisor['error']) {
            $this->addFlash('danger', "Nobelio: {$respuestaEmisor['mensaje']}");
        } else {
            $emisor = $respuestaEmisor['datos'];
        }

        return $this->render('nobelio/emisor/software_nuevo.html.twig', [
            'form' => $form->createView(),
            'emisor' => $emisor,
        ]);
    }

    /**
     * Ventana para sembrar un documento de prueba sobre una resolucion.
     *
     * Se abre con abrirVentana() desde la linea de la resolucion, asi que un
     * fallo no redirige a ningun sitio: el mensaje sale en la propia ventana.
     *
     * El consecutivo es opcional —sin el, Nobelio toma el siguiente libre de
     * la resolucion—, y por eso el campo no es `required` y el cuerpo va vacio
     * cuando no se digita. El tipo de documento no se pide: lo decide el
     * `tipo_factura` de la resolucion.
     */
    #[Route('/nobelio/resolucion/documento-prueba/{id}', name: 'nobelio_resolucion_documento_prueba', requirements: ['id' => '\\d+'])]
    public function documentoPrueba(Request $request, Nobelio $nobelio, int $id): Response
    {
        $form = $this->createFormBuilder()
            ->add('consecutivo', IntegerType::class, ['required' => false, 'attr' => ['min' => 1]])
            ->add('btnCrear', SubmitType::class, ['label' => 'Crear'])
            ->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $consecutivo = $form->get('consecutivo')->getData();
            $datos = $consecutivo !== null ? ['consecutivo' => $consecutivo] : [];

            // Nobelio comprueba el rango y los consecutivos ya usados, y
            // responde 400 explicando por que no se puede ("El consecutivo N
            // esta fuera del rango", etc.); ese es el mensaje que se muestra.
            $respuesta = $nobelio->consumoPost("api/emisores/resolucion/{$id}/crear-documento-prueba/", $datos);
            if ($respuesta['error']) {
                $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
            } else {
                $creado = $respuesta['datos'];
                $this->addFlash('success', sprintf(
                    "Documento %s creado en estado '%s'. Queda en borrador: se emite desde Documentos.",
                    $creado['numero'] ?? '',
                    $creado['estado'] ?? '',
                ));
            }

            // Redirect despues del POST: la ventana se queda abierta para
            // sembrar el siguiente, y un F5 no vuelve a crear el documento.
            return $this->redirectToRoute('nobelio_resolucion_documento_prueba', ['id' => $id]);
        }

        // Solo para encabezar la ventana: sin esto no se ve sobre que
        // resolucion se esta creando, que es lo unico que distingue a una de
        // otra cuando hay varias en el emisor.
        $resolucion = [];
        $respuestaResolucion = $nobelio->consumoGet("api/emisores/resolucion/{$id}/");
        if ($respuestaResolucion['error']) {
            $this->addFlash('danger', "Nobelio: {$respuestaResolucion['mensaje']}");
        } else {
            $resolucion = $respuestaResolucion['datos'];
        }

        // El numero sale propuesto: el consecutivo actual de la resolucion,
        // que es el siguiente a usar. Sigue siendo editable, y borrarlo deja
        // que elija Nobelio.
        if (!$form->isSubmitted() && isset($resolucion['consecutivo_actual'])) {
            $form->get('consecutivo')->setData((int) $resolucion['consecutivo_actual']);
        }

        return $this->render('nobelio/emisor/documento_prueba.html.twig', [
            'form' => $form->createView(),
            'resolucion' => $resolucion,
        ]);
    }

    /**
     * Ventana para sembrar una nomina de prueba sobre un software de nomina.
     *
     * Hermana de documentoPrueba(), pero cuelga del software y no de una
     * resolucion: la nomina no se numera con resolucion, asi que quien la
     * numera es el prefijo de pruebas del emisor. Nobelio solo la crea sobre
     * un software de tipo `nomina` —en uno de facturacion responde 400—, y por
     * eso la accion solo se ofrece en esas lineas.
     *
     * El consecutivo tampoco es requerido: sin el toma el siguiente libre.
     */
    #[Route('/nobelio/software/nomina-prueba/{id}', name: 'nobelio_software_nomina_prueba', requirements: ['id' => '\\d+'])]
    public function nominaPrueba(Request $request, Nobelio $nobelio, int $id): Response
    {
        $form = $this->createFormBuilder()
            ->add('consecutivo', IntegerType::class, ['required' => false, 'attr' => ['min' => 1]])
            ->add('btnCrear', SubmitType::class, ['label' => 'Crear'])
            ->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $consecutivo = $form->get('consecutivo')->getData();
            $datos = $consecutivo !== null ? ['consecutivo' => $consecutivo] : [];

            $respuesta = $nobelio->consumoPost("api/emisores/software/{$id}/crear-nomina-prueba/", $datos);
            if ($respuesta['error']) {
                $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
            } else {
                $creada = $respuesta['datos'];
                // El periodo se dice porque no se elige: Nobelio continua la
                // serie hacia atras para no repetir trabajador y periodo, que
                // es lo que la DIAN rechaza con la regla 90.
                $periodo = $creada['periodo'] ?? [];
                $this->addFlash('success', sprintf(
                    "Nómina %s creada en estado '%s'%s. Queda en borrador: se emite desde Nómina.",
                    $creada['numero'] ?? '',
                    $creada['estado'] ?? '',
                    count($periodo) === 2 ? " para el periodo {$periodo[0]} a {$periodo[1]}" : '',
                ));
            }

            return $this->redirectToRoute('nobelio_software_nomina_prueba', ['id' => $id]);
        }

        // Form aparte y con nombre propio: crear-nota-ajuste-prueba va sin
        // cuerpo, asi que no debe arrastrar el consecutivo del form de arriba.
        // Nobelio toma la nomina mas reciente aceptada por la DIAN y sin
        // errores y crea sobre ella once notas de reemplazo en borrador; si no
        // hay ninguna responde 400 y no crea nada.
        $formNotaAjuste = $this->container->get('form.factory')->createNamedBuilder('nota_ajuste')
            ->add('btnCrearNotaAjuste', SubmitType::class, ['label' => 'Crear notas de ajuste'])
            ->getForm();
        $formNotaAjuste->handleRequest($request);

        if ($formNotaAjuste->isSubmitted() && $formNotaAjuste->isValid()) {
            $respuesta = $nobelio->consumoPost("api/emisores/software/{$id}/crear-nota-ajuste-prueba/", []);
            if ($respuesta['error']) {
                $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
            } else {
                // El esquema de Nobelio no documenta la respuesta, asi que el
                // mensaje no depende de sus campos.
                $this->addFlash('success', 'Notas de ajuste creadas en borrador: se emiten desde Nómina.');
            }

            return $this->redirectToRoute('nobelio_software_nomina_prueba', ['id' => $id]);
        }

        $software = [];
        $respuestaSoftware = $nobelio->consumoGet("api/emisores/software/{$id}/");
        if ($respuestaSoftware['error']) {
            $this->addFlash('danger', "Nobelio: {$respuestaSoftware['mensaje']}");
        } else {
            $software = $respuestaSoftware['datos'];
        }

        return $this->render('nobelio/emisor/nomina_prueba.html.twig', [
            'form' => $form->createView(),
            'formNotaAjuste' => $formNotaAjuste->createView(),
            'software' => $software,
        ]);
    }

    /**
     * Ventana que emite el Set de Pruebas de un software y consulta su estado
     * en la DIAN.
     *
     * Nobelio toma los documentos de pruebas del emisor —facturas y notas
     * credito en el de facturacion, nominas y notas de ajuste en el de
     * nomina—, firma y envia lo pendiente y consulta lo enviado hasta el
     * veredicto. Trabaja en la propia peticion, hasta unos 75 segundos: si se
     * corta (`dian_sin_respuesta` o `tiempo_agotado`) se vuelve a llamar y
     * sigue donde quedo, sin reenviar nada. Por eso el resultado se pinta en
     * la misma respuesta del POST y no con un redirect: el boton queda para
     * volver a llamar.
     *
     * Solo sobre un software de facturacion o de nomina sin el set aceptado;
     * en otro caso Nobelio responde 400 y su mensaje es el que se muestra.
     */
    #[Route('/nobelio/software/habilitar/{id}', name: 'nobelio_software_habilitar', requirements: ['id' => '\\d+'])]
    public function softwareHabilitar(Request $request, Nobelio $nobelio, int $id): Response
    {
        $form = $this->createFormBuilder()
            ->add('btnHabilitar', SubmitType::class, ['label' => 'Emitir / consultar'])
            ->getForm();
        $form->handleRequest($request);

        $resultado = null;
        if ($form->isSubmitted() && $form->isValid()) {
            // Nobelio no contesta hasta terminar (o agotar su presupuesto de
            // 75 s): los limites normales del cliente lo cortarian.
            set_time_limit(self::SEGUNDOS_HABILITAR + 30);
            $respuesta = $nobelio->consumoPost("api/emisores/software/{$id}/habilitar/", [], self::SEGUNDOS_HABILITAR);
            if ($respuesta['error']) {
                $this->addFlash('danger', "Nobelio: {$respuesta['mensaje']}");
            } else {
                $resultado = $respuesta['datos'];
                $motivo = (string) ($resultado['motivo'] ?? '');
                $this->addFlash(
                    match ($motivo) {
                        'set_aceptado' => 'success',
                        'sin_pendientes' => 'info',
                        default => 'warning',
                    },
                    self::MOTIVOS_HABILITAR[$motivo] ?? "Nobelio terminó con motivo '{$motivo}'.",
                );
            }
        }

        // Despues del POST, para que el estado del set salga ya actualizado.
        $software = [];
        $respuestaSoftware = $nobelio->consumoGet("api/emisores/software/{$id}/");
        if ($respuestaSoftware['error']) {
            $this->addFlash('danger', "Nobelio: {$respuestaSoftware['mensaje']}");
        } else {
            $software = $respuestaSoftware['datos'];
        }

        return $this->render('nobelio/emisor/software_habilitar.html.twig', [
            'form' => $form->createView(),
            'software' => $software,
            'resultado' => $resultado,
        ]);
    }
}
