<?php

namespace App\Http\Controllers;

use App\Models\WaConversacion;
use App\Models\WaMensaje;
use App\Services\AutoRespuestas;
use App\Services\WhatsappApi;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * La puerta por donde entran los mensajes de WhatsApp.
 *
 * Meta llama acá dos veces distintas:
 *  · GET  → una sola vez, al registrar el webhook, para comprobar que es tuyo
 *  · POST → cada vez que pasa algo: mensaje nuevo, entregado, leído
 *
 * Regla de oro: SIEMPRE responder 200 y rápido. Si Meta recibe un error o
 * tardamos, reintenta una y otra vez y termina desactivando el webhook.
 */
class WhatsappWebhookController extends Controller
{
    /** Verificación inicial: Meta manda un reto y hay que devolverlo tal cual. */
    public function verificar(Request $request)
    {
        // config() y no env(): al desplegar, la configuración queda en caché y
        // env() deja de devolver nada fuera de los archivos de config.
        $esperado = config('whatsapp.verify_token');

        if ($request->query('hub_mode') === 'subscribe'
            && filled($esperado)
            && hash_equals((string) $esperado, (string) $request->query('hub_verify_token'))) {
            return response($request->query('hub_challenge'), 200)
                ->header('Content-Type', 'text/plain');
        }

        return response('Token de verificación incorrecto', 403);
    }

    /** Todo lo que pasa después entra por acá. */
    public function recibir(Request $request)
    {
        // Dualhook sin las variables puestas todavía: se contesta 503 para que
        // Meta lo vuelva a mandar más tarde en vez de perder el mensaje.
        if (WhatsappApi::esDualhook() && (blank(config('whatsapp.waba_id')) || blank(config('whatsapp.phone_id')))) {
            Log::error('WhatsApp (Dualhook): faltan WHATSAPP_WABA_ID o WHATSAPP_PHONE_ID; aviso rechazado con 503 para reintento.');
            return response()->json(['ok' => false], 503);
        }

        if (! $this->firmaValida($request)) {
            if (WhatsappApi::esDualhook()) {
                Log::warning('WhatsApp (Dualhook): aviso de otra cuenta o número.', [
                    'waba'  => $request->input('entry.0.id'),
                    'phone' => $request->input('entry.0.changes.0.value.metadata.phone_number_id'),
                ]);
            }
            Log::warning('WhatsApp: llegó un webhook con firma inválida.');
            return response()->json(['ok' => true]);   // 200 igual: no dar pistas
        }

        try {
            foreach ($request->input('entry', []) as $entrada) {
                foreach ($entrada['changes'] ?? [] as $cambio) {
                    $valor = $cambio['value'] ?? [];

                    foreach ($valor['messages'] ?? [] as $m) {
                        $this->guardarEntrante($m, $valor);
                    }

                    // Lo que Wil escribe desde el teléfono, en la app de
                    // WhatsApp Business. Con Coexistencia el número vive en los
                    // dos lados, así que sin esto el panel mostraría solo la
                    // mitad de la conversación.
                    foreach ($valor['message_echoes'] ?? [] as $e) {
                        $this->guardarDelTelefono($e);
                    }

                    foreach ($valor['statuses'] ?? [] as $s) {
                        $this->actualizarEstado($s);
                    }
                }
            }
        } catch (\Throwable $e) {
            // Se anota y se sigue: un mensaje raro no puede tumbar el webhook.
            Log::error('WhatsApp webhook: ' . $e->getMessage());

            // PERO si el mensaje del cliente NO quedó guardado, se le contesta
            // a Meta con error para que lo vuelva a mandar en unos minutos (no
            // se duplica: se busca por su id). Antes se contestaba "ok" igual
            // y ese mensaje se perdía para siempre.
            try {
                foreach ($request->input('entry', []) as $entrada) {
                    foreach ($entrada['changes'] ?? [] as $cambio) {
                        foreach (($cambio['value']['messages'] ?? []) as $m) {
                            $id = $m['id'] ?? null;
                            if ($id && ! WaMensaje::where('wa_message_id', $id)->exists()) {
                                return response()->json(['ok' => false], 500);
                            }
                        }
                    }
                }
            } catch (\Throwable $e2) {
                return response()->json(['ok' => false], 500);
            }
        }

        // Con el largo dicho de antemano, Meta da la respuesta por completa
        // apenas la recibe, aunque el asistente siga trabajando después. Sin
        // esto se quedaría esperando a que se cierre la conexión.
        $r = response()->json(['ok' => true]);
        $r->headers->set('Content-Length', (string) strlen((string) $r->getContent()));
        $r->headers->set('Connection', 'close');

        return $r;
    }

    /**
     * Comprueba que el aviso viene de Meta y no de cualquiera.
     *
     * Si no hay App Secret configurado se deja pasar, para poder probar antes de
     * terminar el trámite. En cuanto se configure, empieza a exigirse.
     */
    private function firmaValida(Request $request): bool
    {
        // Con Dualhook la firma viene con la clave de SU app (no la tenemos):
        // en vez de eso se comprueba que el aviso sea de nuestra cuenta y número.
        if (WhatsappApi::esDualhook()) {
            return $this->esDeNuestraCuenta($request->all());
        }

        $secreto = config('whatsapp.app_secret');
        if (blank($secreto)) return true;

        $firma = (string) $request->header('X-Hub-Signature-256');
        if (! str_starts_with($firma, 'sha256=')) return false;

        $calculada = 'sha256=' . hash_hmac('sha256', $request->getContent(), $secreto);

        return hash_equals($calculada, $firma);
    }

    /**
     * Modo Dualhook: el aviso tiene que ser de NUESTRA cuenta de WhatsApp
     * (entry.id) y, en los avisos de mensajes, de NUESTRO número
     * (metadata.phone_number_id). Los avisos de administración que reenvía
     * Dualhook no traen número: con la cuenta basta.
     */
    private function esDeNuestraCuenta(array $aviso): bool
    {
        if (($aviso['object'] ?? '') !== 'whatsapp_business_account') return false;

        // Puede venir más de una, separadas por coma: Meta ahora parte la cuenta
        // en "WhatsApp account" y "Messaging account", con números distintos.
        $wabas = array_values(array_filter(array_map('trim', explode(',', (string) config('whatsapp.waba_id')))));
        $phone = (string) config('whatsapp.phone_id');
        if (! $wabas || $phone === '') {
            Log::error('WhatsApp (Dualhook): faltan WHATSAPP_WABA_ID o WHATSAPP_PHONE_ID en Railway.');
            return false;
        }

        $conNumero = ['messages', 'smb_message_echoes', 'history', 'smb_app_state_sync'];

        foreach ((array) ($aviso['entry'] ?? []) as $entrada) {
            if (! in_array((string) ($entrada['id'] ?? ''), $wabas, true)) return false;

            foreach ((array) ($entrada['changes'] ?? []) as $cambio) {
                if (! in_array($cambio['field'] ?? null, $conNumero, true)) continue;

                if ((string) ($cambio['value']['metadata']['phone_number_id'] ?? '') !== $phone) return false;
            }
        }

        return ! empty($aviso['entry']);
    }

    /** Guarda un mensaje que mandó el cliente. */
    private function guardarEntrante(array $m, array $valor): void
    {
        $waId = $m['from'] ?? null;
        if (! $waId) return;

        // Meta puede repetir el mismo aviso: si ya está, no se duplica.
        $idMeta = $m['id'] ?? null;
        if ($idMeta && WaMensaje::where('wa_message_id', $idMeta)->exists()) return;

        $nombre = $valor['contacts'][0]['profile']['name'] ?? null;
        $conv   = WaConversacion::deNumero($waId, $nombre);

        $tipo  = $m['type'] ?? 'text';

        // 📣 Vino de un anuncio ("Click to WhatsApp"): Meta manda el título y
        // el texto del anuncio. Se guarda 3 días para saber de QUÉ anuncio vino
        // (pañales o termos): a los del anuncio de termos el asistente de
        // pañales no les contesta ("¿qué talla usa su bebé?" no tiene sentido).
        if (! empty($m['referral']) && is_array($m['referral'])) {
            try {
                $ref = trim(($m['referral']['headline'] ?? '') . ' ' . ($m['referral']['body'] ?? '') . ' ' . ($m['referral']['source_url'] ?? ''));
                if ($ref !== '') \Illuminate\Support\Facades\Cache::put('anuncio:' . $conv->id, mb_substr($ref, 0, 500), now()->addDays(3));
            } catch (\Throwable $e) {
            }
        }

        /*
         * Reacción (👍 ❤️ 🙏 sobre un mensaje): se pega al mensaje al que
         * reaccionó, como en WhatsApp. No es un mensaje nuevo: no suma a "sin
         * leer", no mueve el chat en la lista y el asistente no la contesta.
         * Si quitó la reacción, Meta manda el emoji vacío y se borra.
         * Solo si no se encuentra el mensaje (muy viejo) se guarda aparte.
         */
        if ($tipo === 'reaction') {
            $emoji  = (string) ($m['reaction']['emoji'] ?? '');
            $sobre  = $m['reaction']['message_id'] ?? null;
            $objeto = $sobre ? WaMensaje::where('wa_message_id', $sobre)->first() : null;

            if ($objeto && \Illuminate\Support\Facades\Schema::hasColumn('wa_mensajes', 'reaccion')) {
                $objeto->reaccion = $emoji !== '' ? mb_substr($emoji, 0, 32) : null;
                $objeto->save();
                return;
            }
            if ($emoji === '') return;
        }
        $texto = null;
        $mediaId = null;
        $ruta = null;

        // El botón o la opción de lista que tocó, si fue eso.
        $idBoton = null;

        if ($tipo === 'text') {
            $texto = $m['text']['body'] ?? '';
        } elseif (in_array($tipo, ['image', 'video', 'document', 'audio', 'voice'], true)) {
            $mediaId = $m[$tipo]['id'] ?? null;
            $texto   = $m[$tipo]['caption'] ?? null;
        } elseif ($tipo === 'interactive') {
            // Tocó un botón o eligió de una lista del asistente. Se guarda como
            // texto con lo que decía el botón: así se lee en el chat igual que
            // si lo hubiera escrito, y todo lo demás lo trata como un mensaje.
            $sub     = $m['interactive']['type'] ?? '';
            $texto   = $m['interactive'][$sub]['title'] ?? '[botón]';
            $idBoton = $m['interactive'][$sub]['id'] ?? null;
            $tipo    = 'text';
        } elseif ($tipo === 'button') {
            // El botón de respuesta rápida de una plantilla.
            $texto   = $m['button']['text'] ?? '[botón]';
            $idBoton = $m['button']['payload'] ?? null;
            $tipo    = 'text';
        } elseif ($tipo === 'location') {
            // Ubicación: con su enlace de Google Maps, que en el panel se
            // puede tocar. Antes llegaba como "[location]" y había que ir al
            // teléfono a verla. El tipo sigue siendo "location": el asistente
            // la reconoce igual que antes.
            $lat = $m['location']['latitude'] ?? null;
            $lng = $m['location']['longitude'] ?? null;
            $lugar = trim(implode(' · ', array_filter([
                trim((string) ($m['location']['name'] ?? '')),
                trim((string) ($m['location']['address'] ?? '')),
            ])));
            $texto = '📍 Ubicación' . ($lugar !== '' ? ': ' . $lugar : '')
                   . ($lat !== null && $lng !== null ? "\nhttps://maps.google.com/?q={$lat},{$lng}" : '');
        } elseif ($tipo === 'reaction') {
            // Reacción a un mensaje que ya no está en el panel: se guarda aparte.
            $texto = 'Reaccionó ' . ($m['reaction']['emoji'] ?? '');
        } else {
            $texto = '[' . $tipo . ']';
        }

        /*
         * PRIMERO SE GUARDA EL MENSAJE. DESPUÉS SE BAJA LA FOTO.
         *
         * Acá estaba el mensaje perdido. Antes se bajaba la imagen —y se
         * transcribía el audio— ANTES de guardar nada. Las dos cosas son
         * lentas: bajar una foto de Meta son dos viajes, y transcribir un
         * audio puede tardar varios segundos.
         *
         * Y Meta no espera. Su webhook tiene un límite de paciencia corto: si
         * no le contestamos rápido, corta la conexión y da el aviso por
         * fallido. Con la conexión cortada a media descarga, el mensaje NUNCA
         * llegaba a guardarse — y como el aviso ya se dio por entregado en
         * algún reintento, tampoco volvía.
         *
         * Por eso pasaba solo con las fotos y los audios: un mensaje de texto
         * se guarda en milisegundos y nunca alcanzó a chocar con el límite.
         *
         * Guardando primero, aunque la descarga falle o tarde, el mensaje ya
         * está en el chat. La foto se puede traer después con el botón "Ver la
         * imagen", que ya existe y funciona con el media_id.
         */
        $mensaje = WaMensaje::create([
            'conversacion_id' => $conv->id,
            'wa_message_id'   => $idMeta,
            // Si el cliente citó un mensaje nuestro, Meta lo dice acá. Guardarlo
            // hace que la conversación se lea igual que en el teléfono.
            'responde_a'      => $m['context']['id'] ?? null,
            'direccion'  => 'entrante',
            'tipo'       => $tipo,
            'texto'      => $texto,
            'media_id'   => $mediaId,
            'media_ruta' => null,
            'estado'     => 'entregado',
        ]);

        // Ahora sí, con el mensaje a salvo. Si algo de esto falla o se corta,
        // lo único que se pierde es la comodidad, no el mensaje.
        try {
            if ($mediaId && in_array($tipo, ['image', 'audio', 'voice'], true)) {
                $ruta = WhatsappApi::bajarMedia($mediaId);

                if ($ruta) {
                    $mensaje->media_ruta = $ruta;

                    // Nota de voz: se pasa a texto. Si no se puede (sin clave,
                    // audio cortado, lo que sea), queda el reproductor igual.
                    if (in_array($tipo, ['audio', 'voice'], true)) {
                        $dicho = \App\Services\Transcribir::deArchivo($ruta);
                        if ($dicho) {
                            $mensaje->texto = $dicho;
                            $texto = $dicho;
                            $transcrito = true;
                        }
                    }

                    $mensaje->save();

                    // El etiquetado corrió al guardar, cuando el audio todavía
                    // decía "[audio]". Con el texto ya transcrito se vuelve a
                    // mirar: "este me manda para el sábado" dicho en audio no
                    // pasaba a Pedidos (Claribel, 25/11).
                    if (! empty($transcrito)) {
                        \App\Services\Etiquetado::alGuardarMensaje($conv, $dicho, true, false);
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('WhatsApp: media del mensaje ' . $mensaje->id . ': ' . $e->getMessage());
        }

        // Se reabre la ventana de 24 horas y sube en la lista del inbox.
        $conv->ultimo_del_cliente_at = now();
        $conv->anotarUltimo((string) ($texto ?: '[' . $tipo . ']'), false);
        // Una reacción, un sticker o un "gracias"/"ok" después de que una
        // persona le contestó no piden respuesta: no suman a "Sin leer".
        $noPide = in_array($tipo, ['reaction', 'sticker'], true);
        if (! $noPide && $tipo === 'text' && \App\Services\Asistente\Entender::esCortesia((string) $texto)) {
            try {
                $ultNuestro = \App\Models\WaMensaje::where('conversacion_id', $conv->id)->where('id', '<', $mensaje->id)
                    ->orderByDesc('id')->first(['direccion', 'automatico', 'created_at']);
                $noPide = $ultNuestro && $ultNuestro->direccion === 'saliente' && ! $ultNuestro->automatico
                    && $ultNuestro->created_at && $ultNuestro->created_at->gt(now()->subDays(2));
            } catch (\Throwable $e) {
            }
        }
        if (! $noPide) $conv->sin_leer = $conv->sin_leer + 1;
        $conv->archivada = false;
        $conv->save();

        // Acá se mandaba solo el enlace de rastreo que había quedado pendiente
        // por la ventana cerrada. Se quitó: el enlace lo manda Wil a mano. La
        // pieza sigue en EnlacesPendientes::mandar() por si se quiere volver.

        // El asistente de ventas. Solo deja anotado que tiene que contestar:
        // lo hace DESPUÉS de devolverle el 200 a Meta, porque mandar fotos y
        // precios toma varios segundos y Meta no espera.
        // 🔔 Recordatorios pendientes (cada 5 minutos como mucho), después de
        // contestarle a Meta: así funciona aunque el panel esté cerrado.
        app()->terminating(function () {
            try { \App\Services\Seguimiento::siToca(); } catch (\Throwable $e) {}
        });

        $loAtiende = false;
        // 📢 ¿Responde a un estado de WhatsApp? (ver EstadoResponde). Si lo
        // contestó, el asistente y el saludo no contestan encima.
        try {
            $loAtiende = \App\Services\EstadoResponde::quizas($conv, $mensaje, (string) $tipo, $texto);
        } catch (\Throwable $e) {
            Log::warning('Estado responde: ' . $e->getMessage());
        }
        if (! $loAtiende) {
            try {
                $loAtiende = \App\Services\Asistente\Asistente::alLlegar($conv, $mensaje, $idBoton);
            } catch (\Throwable $e) {
                Log::warning('Asistente al llegar: ' . $e->getMessage());
            }
        }

        // Respuesta automática (por ahora, solo la tabla de tallas). Si el
        // asistente ya atiende el chat, no: serían dos respuestas a lo mismo.
        if (! $loAtiende && $tipo === 'text' && filled($texto)) {
            AutoRespuestas::quizasResponder($conv, $texto);
        }

        // 👋 Cliente que vuelve a escribir y el asistente no lo atiende (ya
        // compró, tiene nombre puesto, te lo pasó…): se le saluda una vez.
        if (! $loAtiende) {
            try { \App\Services\SaludoRegreso::quizas($conv, $mensaje, (string) $tipo, $texto); } catch (\Throwable $e) {}
        }

        // Y el aviso a los teléfonos del equipo, aunque tengan el panel
        // cerrado. Si falla, no importa: el mensaje ya quedó guardado.
        try {
            \App\Services\WebPush::avisarATodos();
        } catch (\Throwable $e) {
            Log::warning('Push desde el webhook: ' . $e->getMessage());
        }
    }

    /**
     * Un mensaje que salió del teléfono, no del panel.
     *
     * Llega por el aviso "smb_message_echoes", que solo existe cuando el número
     * está en Coexistencia. Se guarda como saliente y sin agente: así el panel
     * lo muestra del lado derecho y firmado "Desde el teléfono".
     *
     * Importante: NO toca la ventana de 24 horas. Esa la abre el cliente
     * cuando escribe, no nosotros cuando contestamos.
     */
    private function guardarDelTelefono(array $e): void
    {
        $para = $e['to'] ?? null;
        if (! $para) return;

        // Meta reenvía avisos: si ya está guardado, no se duplica.
        $idMeta = $e['id'] ?? null;
        if ($idMeta && WaMensaje::where('wa_message_id', $idMeta)->exists()) return;

        $conv = WaConversacion::deNumero($para);

        $tipo  = $e['type'] ?? 'text';
        $texto = null;
        $mediaId = null;
        $ruta = null;

        if ($tipo === 'text') {
            $texto = $e['text']['body'] ?? '';
        } elseif (in_array($tipo, ['image', 'video', 'document', 'audio'], true)) {
            $mediaId = $e[$tipo]['id'] ?? null;
            $texto   = $e[$tipo]['caption'] ?? null;
        } elseif ($tipo === 'location') {
            // Ubicación: con su enlace de Google Maps, que en el panel se
            // puede tocar. Antes llegaba como "[location]" y había que ir al
            // teléfono a verla. El tipo sigue siendo "location": el asistente
            // la reconoce igual que antes.
            $lat = $m['location']['latitude'] ?? null;
            $lng = $m['location']['longitude'] ?? null;
            $lugar = trim(implode(' · ', array_filter([
                trim((string) ($m['location']['name'] ?? '')),
                trim((string) ($m['location']['address'] ?? '')),
            ])));
            $texto = '📍 Ubicación' . ($lugar !== '' ? ': ' . $lugar : '')
                   . ($lat !== null && $lng !== null ? "\nhttps://maps.google.com/?q={$lat},{$lng}" : '');
        } elseif ($tipo === 'reaction') {
            // Reacción a un mensaje que ya no está en el panel: se guarda aparte.
            $texto = 'Reaccionó ' . ($m['reaction']['emoji'] ?? '');
        } else {
            $texto = '[' . $tipo . ']';
        }

        // Igual que con los entrantes: primero se guarda, después se baja.
        // Meta corta el webhook si tardamos, y con la conexión cortada a media
        // descarga el mensaje se perdía entero.
        $mensaje = WaMensaje::create([
            'conversacion_id' => $conv->id,
            'wa_message_id'   => $idMeta,
            'direccion'  => 'saliente',
            'tipo'       => $tipo,
            'texto'      => $texto,
            'media_id'   => $mediaId,
            'media_ruta' => null,
            'estado'     => 'entregado',
            'user_id'    => null,      // salió del teléfono, no de una cuenta
            'automatico' => false,
        ]);

        try {
            if ($tipo === 'image' && $mediaId) {
                $ruta = WhatsappApi::bajarMedia($mediaId);

                if ($ruta) {
                    $mensaje->media_ruta = $ruta;
                    $mensaje->save();
                }
            }
        } catch (\Throwable $ex) {
            Log::warning('WhatsApp: media saliente ' . $mensaje->id . ': ' . $ex->getMessage());
        }

        // La hora REAL en que salió del teléfono, la que manda Meta. Al
        // reconectar, Meta manda de golpe todo lo que se escribió mientras el
        // panel estuvo caído: sin esto quedaba todo con la hora de llegada y
        // esos chats saltaban arriba de la lista.
        $cuando = isset($e['timestamp']) && is_numeric($e['timestamp'])
            ? \Illuminate\Support\Carbon::createFromTimestamp((int) $e['timestamp'])
            : null;
        $atrasado = $cuando && $cuando->lt(now()->subMinutes(2));

        if ($atrasado) {
            $mensaje->timestamps = false;
            $mensaje->forceFill(['created_at' => $cuando, 'updated_at' => $cuando])->saveQuietly();
        }

        // Si llega atrasado y el chat ya tiene algo más nuevo, no se toca el
        // último mensaje ni el orden de la lista.
        if ($atrasado && $conv->ultimo_mensaje_at && $conv->ultimo_mensaje_at->gte($cuando)) return;

        // Salió del teléfono: cuenta como respondido.
        $conv->anotarUltimo((string) ($texto ?: '[' . $tipo . ']'), true, 'entregado');
        if ($atrasado) $conv->ultimo_mensaje_at = $cuando;
        $conv->archivada = false;
        $conv->save();
    }

    /** Entregado / leído / falló: se refleja en el globo del mensaje. */
    private function actualizarEstado(array $s): void
    {
        $id = $s['id'] ?? null;
        if (! $id) return;

        $mensaje = WaMensaje::where('wa_message_id', $id)->first();
        if (! $mensaje) return;

        $estado = match ($s['status'] ?? '') {
            'sent'      => 'enviado',
            'delivered' => 'entregado',
            'read'      => 'leido',
            'failed'    => 'fallido',
            default     => null,
        };

        if (! $estado) return;

        $datos = ['estado' => $estado];

        if ($estado === 'fallido') {
            $datos['error'] = mb_substr((string) ($s['errors'][0]['title'] ?? 'Meta rechazó el mensaje'), 0, 300);
        }

        $mensaje->update($datos);

        /*
         * Si el mensaje que falló era la foto de un paquete, la foto vuelve a
         * la lista de por mandar.
         *
         * Estas eran las fotos que "no se habían ido" y el panel daba por
         * mandadas. WhatsApp contesta en dos tiempos: primero "recibido" —y
         * ahí se marcaba la foto— y después, cuando va a buscar la imagen a
         * nuestro sitio, recién ahí puede fallar. Ese fallo llegaba acá, se
         * anotaba en el globo del chat... y la foto seguía marcada como
         * mandada. Nunca le llegó al cliente, y nada lo decía.
         */
        if ($estado === 'fallido') {
            try {
                \App\Models\GuiaFoto::where('chat_mensaje_id', $mensaje->id)
                    ->update([
                        'chat_enviada_at' => null,
                        // Y si su tanda ya se había limpiado, vuelve a verse:
                        // una foto que no llegó no puede quedar escondida.
                        'chat_oculta_at'  => null,
                        'chat_error'      => mb_substr('WhatsApp no la entregó: ' . ($datos['error'] ?? ''), 0, 190),
                    ]);
            } catch (\Throwable $e) {
                // Si la columna todavía no existe, no hay nada que devolver.
            }
        }

        // Si era el último de la conversación, la lista también tiene que
        // enterarse: es donde se ven las palomitas de un vistazo.
        try {
            $conv = $mensaje->conversacion;

            if ($conv) {
                $ultimo = WaMensaje::where('conversacion_id', $conv->id)
                    ->orderByDesc('id')->first();

                if ($ultimo && $ultimo->id === $mensaje->id) {
                    $conv->ultimo_estado = $estado;
                    $conv->save();
                }
            }
        } catch (\Throwable $e) {
            // Que no se actualice la palomita no justifica romper el webhook.
        }
    }
}
