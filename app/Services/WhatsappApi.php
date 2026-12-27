<?php

namespace App\Services;

use App\Models\WaConversacion;
use App\Models\WaMensaje;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Todo lo que habla con la API de WhatsApp de Meta.
 *
 * Las credenciales SIEMPRE salen de variables de entorno, nunca del código:
 *   WHATSAPP_TOKEN         · token de acceso permanente
 *   WHATSAPP_PHONE_ID      · id del número (no el número en sí)
 *   WHATSAPP_VERIFY_TOKEN  · el que se escribe al registrar el webhook
 *   WHATSAPP_APP_SECRET    · para comprobar que el webhook viene de Meta
 *
 * Si faltan, el panel sigue abriendo y mostrando el historial: solo no puede
 * mandar. Así se puede construir y probar antes de tener el trámite con Meta.
 */
class WhatsappApi
{
    /** Memoria de la petición, para no ir a la base en cada mensaje. */
    private static array $guardadas = [];

    /**
     * Las credenciales salen de dos lados, en este orden:
     *
     *  1. La base de datos, si el botón "Conectar mi WhatsApp" ya se usó. Así
     *     reconectar no obliga a redesplegar ni a tocar Railway.
     *  2. config/whatsapp.php, que lee las variables de Railway.
     *
     * Nunca con env() directo: al desplegar, Laravel guarda la configuración en
     * caché y a partir de ahí env() devuelve null fuera de los archivos de
     * config. Ese error ya nos costó una tarde.
     */
    private static function guardado(string $clave): ?string
    {
        if (array_key_exists($clave, static::$guardadas)) {
            return static::$guardadas[$clave];
        }

        try {
            $valor = \App\Models\Setting::get($clave);
        } catch (\Throwable $e) {
            // Sin base (migraciones a medias, por ejemplo) seguimos con config.
            $valor = null;
        }

        return static::$guardadas[$clave] = (filled($valor) ? (string) $valor : null);
    }

    /** Se llama después de conectar, para que el valor nuevo se use ya. */
    public static function olvidarGuardadas(): void
    {
        static::$guardadas = [];
    }

    /** ¿El número está conectado por Dualhook? (ver config/whatsapp.php) */
    public static function esDualhook(): bool
    {
        return config('whatsapp.proveedor') === 'dualhook';
    }

    public static function token(): ?string
    {
        if (static::esDualhook()) return config('whatsapp.dualhook_key') ?: null;

        return static::guardado('whatsapp_token') ?: (config('whatsapp.token') ?: null);
    }

    public static function phoneId(): ?string
    {
        if (static::esDualhook()) return config('whatsapp.phone_id') ?: null;

        return static::guardado('whatsapp_phone_id') ?: (config('whatsapp.phone_id') ?: null);
    }

    /** Identificador de la cuenta de WhatsApp Business (no del número). */
    public static function wabaId(): ?string
    {
        // En Railway pueden ir dos separadas por coma: se usa la primera.
        if (static::esDualhook()) return trim(explode(',', (string) config('whatsapp.waba_id'))[0]) ?: null;

        return static::guardado('whatsapp_waba_id');
    }

    /** A dónde se mandan las peticiones: Meta directo o Dualhook. */
    private static function base(): string
    {
        return static::esDualhook() ? 'https://api.dualhook.com' : 'https://graph.facebook.com';
    }

    /** El número tal como lo muestra Meta, solo para enseñarlo en pantalla. */
    public static function numeroLegible(): ?string
    {
        return static::guardado('whatsapp_numero');
    }

    private static function version(): string
    {
        // Dualhook solo acepta exactamente la v25.0.
        if (static::esDualhook()) return 'v25.0';

        return config('whatsapp.version', 'v21.0');
    }

    /** ¿Está configurado como para poder mandar? */
    public static function configurado(): bool
    {
        return filled(static::token()) && filled(static::phoneId());
    }

    /**
     * El cliente para hablar con Meta, con reintento cuando la conexión se
     * cae ANTES de mandar nada.
     *
     * "cURL error 35: Connection reset by peer" es eso: se cortó al abrir la
     * conexión segura, el mensaje nunca salió. Pasa de vez en cuando con
     * Meta y no es culpa nuestra; reintentar un segundo después casi siempre
     * funciona. Solo se reintenta en esos errores (6, 7 y 35): si la conexión
     * se cae DESPUÉS de mandar, Meta pudo haberlo recibido y reintentar le
     * llegaría repetido al cliente.
     */
    private static function http()
    {
        return Http::withToken(static::token())
            ->retry(3, 800, function ($e) {
                return $e instanceof \Illuminate\Http\Client\ConnectionException
                    && preg_match('/cURL error (6|7|35)\b/', $e->getMessage());
            }, false);
    }

    private static function url(string $recurso = 'messages'): string
    {
        return static::base() . '/' . static::version() . '/' . static::phoneId() . '/' . $recurso;
    }

    /**
     * Manda un texto y lo guarda en el chat.
     *
     * Devuelve el mensaje guardado. Si falla, queda con estado "fallido" y el
     * motivo a la vista: nunca se pierde en silencio.
     */
    public static function enviarTexto(
        WaConversacion $conv,
        string $texto,
        ?int $userId = null,
        bool $automatico = false,
        ?string $respondeA = null,
    ): WaMensaje {
        return static::despacharTexto(
            static::anotarSaliente($conv, $texto, $userId, $automatico, $respondeA)
        );
    }

    /**
     * Deja el mensaje escrito en el chat, todavía sin mandarlo.
     *
     * Es la primera mitad de enviarTexto, separada para que el globo pueda
     * aparecer en pantalla enseguida. Llamar a Meta toma entre medio segundo y
     * dos, y ese rato con la pantalla quieta es lo que se siente lento. Así el
     * mensaje se ve al instante en gris y se confirma solo un momento después.
     *
     * Quien no necesite esa distinción puede seguir llamando a enviarTexto,
     * que hace las dos mitades de corrido.
     */
    public static function anotarSaliente(
        WaConversacion $conv,
        string $texto,
        ?int $userId = null,
        bool $automatico = false,
        ?string $respondeA = null,
    ): WaMensaje {
        $mensaje = WaMensaje::create([
            'conversacion_id' => $conv->id,
            'direccion'  => 'saliente',
            'tipo'       => 'text',
            'texto'      => $texto,
            'responde_a' => $respondeA,
            'estado'     => 'enviando',
            'user_id'    => $userId,
            'automatico' => $automatico,
        ]);

        // La lista de la izquierda también tiene que enterarse enseguida: si
        // no, el globo aparece arriba pero la conversación sigue mostrando el
        // mensaje anterior hasta el siguiente latido.
        static::refrescarConversacion($conv, $texto, 'enviando');

        return $mensaje;
    }

    /** La segunda mitad: la llamada a Meta y el resultado. */
    public static function despacharTexto(WaMensaje $mensaje): WaMensaje
    {
        // Ya se mandó (o ya falló): no se manda dos veces. Sin esto, un doble
        // toque o un reintento del navegador le llegaría repetido al cliente.
        if ($mensaje->estado !== 'enviando') return $mensaje;

        $conv = $mensaje->conversacion;
        if (! $conv) return $mensaje;

        $texto     = (string) $mensaje->texto;
        $respondeA = $mensaje->responde_a;

        if (! static::configurado()) {
            $mensaje->update([
                'estado' => 'fallido',
                'error'  => 'Falta configurar WHATSAPP_TOKEN y WHATSAPP_PHONE_ID.',
            ]);
            return $mensaje;
        }

        try {
            $cuerpo = [
                'messaging_product' => 'whatsapp',
                'to'                => $conv->wa_id,
                'type'              => 'text',
                // La vista previa del enlace va apagada. Cuando estaba
                // encendida, WhatsApp recortaba la imagen ancha del sitio a un
                // cuadradito y salía un borrón ilegible, y de paso el globo
                // quedaba angosto y desalineado contra los demás. Apagada, el
                // enlace se sigue viendo y se sigue tocando: lo único que se
                // pierde es la tarjeta.
                'text' => [
                    'preview_url' => (bool) config('whatsapp.vista_previa', false)
                                  || static::llevaProducto($texto),
                    'body'        => $texto,
                ],
            ];

            // Con esto, al cliente le llega citado el mensaje al que respondés,
            // igual que cuando uno responde desde el teléfono.
            if (filled($respondeA)) {
                $cuerpo['context'] = ['message_id' => $respondeA];
            }

            $r = static::http()
                ->timeout(20)
                ->post(static::url(), $cuerpo);

            if ($r->successful()) {
                $mensaje->update([
                    'estado'        => 'enviado',
                    'wa_message_id' => $r->json('messages.0.id'),
                ]);
            } else {
                $mensaje->update([
                    'estado' => 'fallido',
                    'error'  => mb_substr((string) $r->json('error.message', $r->body()), 0, 300),
                ]);
            }
        } catch (\Throwable $e) {
            $mensaje->update([
                'estado' => 'fallido',
                'error'  => mb_substr($e->getMessage(), 0, 300),
            ]);
        }

        static::refrescarConversacion($conv, $texto, $mensaje->estado);

        return $mensaje;
    }

    /**
     * Un mensaje con botones para tocar (máximo 3).
     *
     * $botones = ['id' => 'Título', ...]. WhatsApp corta el título en 20
     * letras, así que se recorta acá para que no lo rechace.
     *
     * En el panel se guarda como texto, con los botones abajo entre
     * corchetes, para que se lea qué se le ofreció.
     */
    public static function enviarBotones(WaConversacion $conv, string $cuerpo, array $botones, bool $automatico = true): WaMensaje
    {
        $botones = array_slice($botones, 0, 3, true);

        $lista = [];
        foreach ($botones as $id => $titulo) {
            $lista[] = ['type' => 'reply', 'reply' => [
                'id'    => mb_substr((string) $id, 0, 200),
                'title' => mb_substr((string) $titulo, 0, 20),
            ]];
        }

        $visible = $cuerpo . "\n\n" . implode('  ', array_map(fn ($t) => '[' . mb_substr((string) $t, 0, 20) . ']', $botones));

        return static::despacharInteractivo($conv, $visible, $automatico, [
            'type'   => 'button',
            'body'   => ['text' => mb_substr($cuerpo, 0, 1024)],
            'action' => ['buttons' => $lista],
        ]);
    }

    /**
     * Un mensaje con una lista desplegable (máximo 10 opciones).
     *
     * $filas = [['id' => …, 'titulo' => …, 'detalle' => …], …]. El título se
     * corta en 24 letras y el detalle en 72, que es lo que WhatsApp permite.
     */
    public static function enviarLista(
        WaConversacion $conv,
        string $cuerpo,
        string $boton,
        array $filas,
        bool $automatico = true,
    ): WaMensaje {
        $filas = array_slice(array_values($filas), 0, 10);

        $rows = [];
        $visible = [];

        foreach ($filas as $f) {
            $row = [
                'id'    => mb_substr((string) $f['id'], 0, 200),
                'title' => mb_substr((string) $f['titulo'], 0, 24),
            ];

            if (filled($f['detalle'] ?? null)) {
                $row['description'] = mb_substr((string) $f['detalle'], 0, 72);
            }

            $rows[] = $row;
            $visible[] = '• ' . $row['title'] . (isset($row['description']) ? ' — ' . $row['description'] : '');
        }

        return static::despacharInteractivo($conv, $cuerpo . "\n\n[" . mb_substr($boton, 0, 20) . "]\n" . implode("\n", $visible), $automatico, [
            'type'   => 'list',
            'body'   => ['text' => mb_substr($cuerpo, 0, 1024)],
            'action' => [
                'button'   => mb_substr($boton, 0, 20),
                'sections' => [['title' => 'Opciones', 'rows' => $rows]],
            ],
        ]);
    }

    /** Lo común a botones y listas: guardar, mandar y anotar cómo salió. */
    /**
     * Manda una plantilla aprobada en WhatsApp Manager (sirve aunque hayan
     * pasado las 24 horas). $visible es el texto que queda en el chat del
     * panel, para que veas qué se le mandó.
     */
    public static function enviarPlantilla(WaConversacion $conv, string $nombre, string $idioma, string $visible): WaMensaje
    {
        $mensaje = WaMensaje::create([
            'conversacion_id' => $conv->id,
            'direccion'  => 'saliente',
            'tipo'       => 'template',
            'texto'      => $visible,
            'estado'     => 'enviando',
            'user_id'    => null,
            'automatico' => true,
        ]);

        if (! static::configurado()) {
            $mensaje->update(['estado' => 'fallido', 'error' => 'Falta configurar el enlace con Meta.']);
            return $mensaje;
        }

        try {
            $r = static::http()
                ->timeout(20)
                ->post(static::url(), [
                    'messaging_product' => 'whatsapp',
                    'to'       => $conv->wa_id,
                    'type'     => 'template',
                    'template' => ['name' => $nombre, 'language' => ['code' => $idioma]],
                ]);

            $r->successful()
                ? $mensaje->update(['estado' => 'enviado', 'wa_message_id' => $r->json('messages.0.id')])
                : $mensaje->update(['estado' => 'fallido', 'error' => mb_substr((string) $r->json('error.message', $r->body()), 0, 300)]);
        } catch (\Throwable $e) {
            $mensaje->update(['estado' => 'fallido', 'error' => mb_substr($e->getMessage(), 0, 300)]);
        }

        static::refrescarConversacion($conv, strtok($visible, "\n") ?: $visible, $mensaje->estado);

        return $mensaje;
    }

    private static function despacharInteractivo(WaConversacion $conv, string $visible, bool $automatico, array $interactivo): WaMensaje
    {
        $mensaje = WaMensaje::create([
            'conversacion_id' => $conv->id,
            'direccion'  => 'saliente',
            'tipo'       => 'text',
            'texto'      => $visible,
            'estado'     => 'enviando',
            'user_id'    => null,
            'automatico' => $automatico,
        ]);

        if (! static::configurado()) {
            $mensaje->update(['estado' => 'fallido', 'error' => 'Falta configurar el enlace con Meta.']);
            return $mensaje;
        }

        try {
            $r = static::http()
                ->timeout(20)
                ->post(static::url(), [
                    'messaging_product' => 'whatsapp',
                    'to'          => $conv->wa_id,
                    'type'        => 'interactive',
                    'interactive' => $interactivo,
                ]);

            $r->successful()
                ? $mensaje->update(['estado' => 'enviado', 'wa_message_id' => $r->json('messages.0.id')])
                : $mensaje->update(['estado' => 'fallido', 'error' => mb_substr((string) $r->json('error.message', $r->body()), 0, 300)]);
        } catch (\Throwable $e) {
            $mensaje->update(['estado' => 'fallido', 'error' => mb_substr($e->getMessage(), 0, 300)]);
        }

        static::refrescarConversacion($conv, strtok($visible, "\n") ?: $visible, $mensaje->estado);

        return $mensaje;
    }

    /**
     * ¿El mensaje lleva el enlace de un producto de la tienda?
     *
     * Para esos, la vista previa SÍ se enciende. La tarjeta que arma WhatsApp
     * muestra la foto del producto, y tocarla abre la página — que es lo que
     * se quiere: que el cliente toque la imagen y caiga en el producto.
     *
     * Una FOTO mandada como foto no hace eso: WhatsApp la abre en grande y
     * ahí se queda. No hay forma de que una foto lleve a una página.
     *
     * La vista previa sigue apagada para lo demás (el rastreo, la portada),
     * porque ahí la imagen es la general del sitio, ancha, y WhatsApp la
     * recorta a un cuadradito ilegible. Las páginas de producto tienen su
     * propia imagen, la del producto, y esa se ve bien.
     */
    public static function llevaProducto(?string $texto): bool
    {
        return (bool) preg_match('~/producto/\d+~', (string) $texto);
    }

    /**
     * Manda una imagen por su dirección pública, con un texto al pie.
     *
     * Meta descarga la foto de nuestro sitio, así que la dirección tiene que
     * ser absoluta y alcanzable desde fuera. Por eso se arma con url().
     */
    public static function enviarImagen(
        WaConversacion $conv,
        string $urlPublica,
        ?string $pie = null,
        ?int $userId = null,
        bool $automatico = false,
    ): WaMensaje {
        $mensaje = WaMensaje::create([
            'conversacion_id' => $conv->id,
            'direccion'  => 'saliente',
            'tipo'       => 'image',
            'texto'      => $pie,
            // Se guarda la dirección para que el globo la muestre en el panel.
            'media_ruta' => $urlPublica,
            'estado'     => 'enviando',
            'user_id'    => $userId,
            'automatico' => $automatico,
        ]);

        if (! static::configurado()) {
            $mensaje->update([
                'estado' => 'fallido',
                'error'  => 'Falta configurar el enlace con Meta.',
            ]);
            return $mensaje;
        }

        try {
            $imagen = ['link' => $urlPublica];
            if (filled($pie)) $imagen['caption'] = $pie;

            $r = static::http()
                ->timeout(30)
                ->post(static::url(), [
                    'messaging_product' => 'whatsapp',
                    'to'    => $conv->wa_id,
                    'type'  => 'image',
                    'image' => $imagen,
                ]);

            if ($r->successful()) {
                $mensaje->update([
                    'estado'        => 'enviado',
                    'wa_message_id' => $r->json('messages.0.id'),
                ]);
            } else {
                $mensaje->update([
                    'estado' => 'fallido',
                    'error'  => mb_substr((string) $r->json('error.message', $r->body()), 0, 300),
                ]);
            }
        } catch (\Throwable $e) {
            $mensaje->update([
                'estado' => 'fallido',
                'error'  => mb_substr($e->getMessage(), 0, 300),
            ]);
        }

        static::refrescarConversacion($conv, $pie ?: '📷 Foto', $mensaje->estado);

        return $mensaje;
    }

    /** Sube un archivo a WhatsApp (una vez) y devuelve su número para reenviarlo. */
    public static function subirMedia(string $rutaLocal, string $mime): ?string
    {
        if (! static::configurado() || ! is_file($rutaLocal)) return null;
        try {
            $r = Http::withToken(static::token())->timeout(120)
                ->attach('file', fopen($rutaLocal, 'r'), basename($rutaLocal), ['Content-Type' => $mime])
                ->post(static::url('media'), ['messaging_product' => 'whatsapp', 'type' => $mime]);
            if ($r->successful() && $r->json('id')) return (string) $r->json('id');
            \Illuminate\Support\Facades\Log::warning('WhatsApp subir media: ' . mb_substr($r->body(), 0, 300));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('WhatsApp subir media: ' . $e->getMessage());
        }
        return null;
    }

    /**
     * Manda un video ya subido (por su número): el video sale de los
     * servidores de WhatsApp, no del nuestro.
     */
    public static function enviarVideo(
        WaConversacion $conv,
        string $mediaId,
        ?string $pie = null,
        ?int $userId = null,
        bool $automatico = false,
        ?string $urlParaPanel = null,
    ): WaMensaje {
        $mensaje = WaMensaje::create([
            'conversacion_id' => $conv->id,
            'direccion'  => 'saliente',
            'tipo'       => 'video',
            'texto'      => $pie,
            'media_ruta' => $urlParaPanel,
            'estado'     => 'enviando',
            'user_id'    => $userId,
            'automatico' => $automatico,
        ]);

        try {
            $video = ['id' => $mediaId];
            if (filled($pie)) $video['caption'] = $pie;
            $r = static::http()->timeout(30)->post(static::url(), [
                'messaging_product' => 'whatsapp',
                'to'    => $conv->wa_id,
                'type'  => 'video',
                'video' => $video,
            ]);
            $r->successful()
                ? $mensaje->update(['estado' => 'enviado', 'wa_message_id' => $r->json('messages.0.id')])
                : $mensaje->update(['estado' => 'fallido', 'error' => mb_substr((string) $r->json('error.message', $r->body()), 0, 300)]);
        } catch (\Throwable $e) {
            $mensaje->update(['estado' => 'fallido', 'error' => mb_substr($e->getMessage(), 0, 300)]);
        }

        static::refrescarConversacion($conv, $pie ?: '🎬 Video', $mensaje->estado);
        return $mensaje;
    }

    /**
     * Deja la conversación con su último mensaje y la sube en la lista.
     *
     * Anota además que el último fue nuestro y en qué estado quedó, para que
     * la lista pueda mostrar las palomitas sin consultar los mensajes.
     */
    public static function refrescarConversacion(
        WaConversacion $conv,
        string $texto,
        ?string $estado = null,
    ): void {
        $conv->anotarUltimo($texto, true, $estado);
        $conv->save();
    }

    /**
     * Baja una imagen que mandó el cliente y la guarda en el disco público.
     * Son dos pasos: primero Meta da la dirección, después se descarga con el
     * mismo token.
     */
    public static function bajarMedia(string $mediaId): ?string
    {
        if (! static::configurado()) return null;

        try {
            $info = Http::withToken(static::token())->timeout(20)
                ->get(static::base() . '/' . static::version() . '/' . $mediaId);

            // Con Dualhook el archivo se baja por su propia ruta /content (la
            // dirección temporal de Meta no se entrega).
            $url = static::esDualhook()
                ? static::base() . '/' . static::version() . '/' . $mediaId . '/content'
                : $info->json('url');
            if (! $url) return null;

            $archivo = Http::withToken(static::token())->timeout(40)->get($url);
            if (! $archivo->successful()) return null;

            // El tipo viene como "audio/ogg; codecs=opus": nos quedamos con la
            // primera parte para elegir la extensión.
            $mime = trim(explode(';', (string) $info->json('mime_type'))[0]);

            $ext = match ($mime) {
                'image/png'   => 'png',
                'image/webp'  => 'webp',
                'image/jpeg'  => 'jpg',
                'audio/ogg'   => 'ogg',   // las notas de voz de WhatsApp
                'audio/mpeg'  => 'mp3',
                'audio/mp4'   => 'm4a',
                'audio/aac'   => 'aac',
                'audio/amr'   => 'amr',
                'audio/wav'   => 'wav',
                'video/mp4'   => 'mp4',
                'application/pdf' => 'pdf',
                default       => 'bin',
            };

            $carpeta = str_starts_with($mime, 'audio/') ? 'whatsapp/audios' : 'whatsapp';
            $ruta = $carpeta . '/' . $mediaId . '.' . $ext;
            Storage::disk('public')->put($ruta, $archivo->body());

            // El disco puede estar lleno y guardar devuelve false en silencio.
            if (! Storage::disk('public')->exists($ruta)
                || (int) Storage::disk('public')->size($ruta) === 0) {
                return null;
            }

            return $ruta;
        } catch (\Throwable $e) {
            Log::warning('WhatsApp: no se pudo bajar la imagen ' . $mediaId . ': ' . $e->getMessage());
            return null;
        }
    }

    /** Le dice a Meta que el mensaje ya se leyó (las dos palomitas azules). */
    public static function marcarLeido(string $waMessageId): void
    {
        if (! static::configurado()) return;

        try {
            Http::withToken(static::token())->timeout(10)->post(static::url(), [
                'messaging_product' => 'whatsapp',
                'status'            => 'read',
                'message_id'        => $waMessageId,
            ]);
        } catch (\Throwable $e) {
            // Que no se lea no es motivo para romper nada.
        }
    }
}
