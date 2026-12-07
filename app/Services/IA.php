<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * El cable a la inteligencia artificial, sin saber para qué se usa.
 *
 * Acá vive solo el transporte: la clave, el modelo, la temperatura y las
 * diferencias entre los dos proveedores. Quién le pide qué, y con qué
 * instrucciones, es problema de quien la llame.
 *
 * Existe porque el corrector de textos ya tenía todo esto escrito adentro, y
 * al aparecer el segundo uso —leer órdenes— la opción era copiarlo. Copiado,
 * un arreglo hecho de un lado se olvida del otro: fue exactamente lo que pasó
 * con la temperatura, que faltaba y nadie lo vio hasta que la IA empezó a
 * contestar distinto cada vez.
 *
 * (MejorarTexto todavía tiene su propia copia. Conviene moverla acá, pero eso
 * es tocar algo que hoy funciona: se hace aparte, no de paso.)
 */
class IA
{
    public static function disponible(): bool
    {
        return filled(static::clave());
    }

    public static function proveedor(): string
    {
        return config('ia.proveedor', 'openai');
    }

    private static function clave(): ?string
    {
        return config('ia.' . static::proveedor() . '.clave') ?: null;
    }

    /** Un modelo distinto solo para este pedido (lo usa el asistente de ventas). */
    private static ?string $modeloForzado = null;

    private static function modelo(): string
    {
        if (static::$modeloForzado && static::proveedor() === 'openai') return static::$modeloForzado;

        return (string) config('ia.' . static::proveedor() . '.modelo');
    }

    /**
     * Igual que pedir(), pero con un modelo elegido para esto. Así el asistente
     * de ventas usa gpt-5-mini (barato y rápido) aunque OPENAI_MODELO diga otro.
     */
    public static function pedirConModelo(string $modelo, string $instrucciones, string $entrada, float $temperatura = 0.0): ?string
    {
        $antes = static::$modeloForzado;
        static::$modeloForzado = trim($modelo) ?: null;

        try {
            return static::pedir($instrucciones, $entrada, $temperatura);
        } finally {
            static::$modeloForzado = $antes;
        }
    }

    /**
     * Los modelos que razonan no aceptan que les fijen la temperatura: si se
     * les manda, contestan un error y no hacen nada.
     */
    private static function aceptaTemperatura(): bool
    {
        $m = strtolower(static::modelo());

        foreach (['gpt-5', 'o1', 'o3', 'o4', 'o5'] as $familia) {
            if (str_starts_with($m, $familia)) return false;
        }

        return true;
    }

    /**
     * Una pregunta, una respuesta en texto. Null si no se pudo.
     *
     * Nunca lanza excepciones: quien llama está atendiendo a un cliente y no
     * puede quedarse con la pantalla rota por un problema de red.
     */
    public static function pedir(string $instrucciones, string $entrada, float $temperatura = 0.0): ?string
    {
        if (! static::disponible()) return null;
        if (trim($entrada) === '')  return null;

        try {
            return static::proveedor() === 'openai'
                ? static::conOpenAI($instrucciones, $entrada, $temperatura)
                : static::conAnthropic($instrucciones, $entrada, $temperatura);
        } catch (\Throwable $e) {
            Log::warning('IA: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Llamada a Claude (Messages API) con el "pensamiento" apagado: estos
     * trabajos (clasificar, sugerir, leer una orden) no lo necesitan, y si el
     * modelo piensa se come los tokens y la respuesta llega vacía ("stop:
     * max_tokens" sin texto). Si la API no acepta apagarlo, se reintenta sin
     * ese ajuste.
     */
    public static function claude(array $cuerpo, int $timeout = 45): \Illuminate\Http\Client\Response
    {
        $h = Http::withHeaders([
            'x-api-key'         => (string) env('ANTHROPIC_API_KEY'),
            'anthropic-version' => '2023-06-01',
        ])->timeout($timeout);

        $r = $h->post('https://api.anthropic.com/v1/messages', $cuerpo + ['thinking' => ['type' => 'disabled']]);
        if ($r->status() === 400 && str_contains(mb_strtolower($r->body()), 'thinking')) {
            $r = $h->post('https://api.anthropic.com/v1/messages', $cuerpo);
        }
        return $r;
    }

    /** El texto de una respuesta de Claude (sin los bloques de pensamiento). */
    public static function textoClaude(\Illuminate\Http\Client\Response $r): string
    {
        return trim((string) collect($r->json('content', []))->where('type', 'text')->pluck('text')->implode("\n"));
    }

    /**
     * Lo mismo que pedir(), pero siempre con Claude (ANTHROPIC_API_KEY y el
     * modelo de ANTHROPIC_MODEL), sin importar cuál sea el proveedor general.
     * Lo usa la orden de envío con IA. null si no hay clave o no contestó.
     */
    public static function pedirClaude(string $sistema, string $entrada, float $temp = 0.0, int $maxTokens = 1500): ?string
    {
        $clave = (string) env('ANTHROPIC_API_KEY');
        if ($clave === '' || trim($entrada) === '') return null;
        try {
            $r = static::claude([
                    'model'       => \App\Services\IaSugerencia::modelo(),
                    'max_tokens'  => max($maxTokens, 2000),
                    'temperature' => $temp,
                    'system'      => $sistema,
                    'messages'    => [['role' => 'user', 'content' => $entrada]],
                ], 45);
            if (! $r->successful()) {
                Log::warning('IA Claude (' . $r->status() . '): ' . mb_substr($r->body(), 0, 200));
                return null;
            }
            $t = static::textoClaude($r);
            return $t !== '' ? $t : null;
        } catch (\Throwable $e) {
            Log::warning('IA Claude: ' . $e->getMessage());
            return null;
        }
    }

    private static function conOpenAI(string $sistema, string $entrada, float $temp): ?string
    {
        $cuerpo = [
            'model'    => static::modelo(),
            'messages' => [
                ['role' => 'system', 'content' => $sistema],
                ['role' => 'user',   'content' => $entrada],
            ],
        ];

        if (static::aceptaTemperatura()) $cuerpo['temperature'] = $temp;

        /*
         * Cuánto "piensa" antes de contestar. Solo los modelos que razonan
         * (gpt-5, o3…) tienen esto, y por defecto piensan bastante: con gpt-5,
         * leer un chat tardaba más de 30 segundos, el panel cortaba la espera
         * y se quedaba sin respuesta — en silencio.
         *
         * Para sacar datos de un chat o corregir un mensaje no hace falta
         * pensar mucho: "low" contesta en segundos. Se cambia con la variable
         * IA_ESFUERZO en Railway (low, medium, high).
         */
        if (! static::aceptaTemperatura()) {
            $cuerpo['reasoning_effort'] = (string) config('ia.esfuerzo', 'low');
        }

        $r = Http::withToken(static::clave())->timeout(30)
            ->post('https://api.openai.com/v1/chat/completions', $cuerpo);

        // Si el modelo no reconoce el ajuste de esfuerzo, se reintenta sin él
        // en vez de quedarse sin respuesta.
        if ($r->status() === 400 && isset($cuerpo['reasoning_effort'])
            && str_contains((string) $r->json('error.message', ''), 'reasoning')) {
            unset($cuerpo['reasoning_effort']);
            $r = Http::withToken(static::clave())->timeout(30)
                ->post('https://api.openai.com/v1/chat/completions', $cuerpo);
        }

        if (! $r->successful()) {
            Log::warning('IA (openai ' . $r->status() . '): '
                . mb_substr((string) $r->json('error.message', ''), 0, 160));
            return null;
        }

        $t = trim((string) $r->json('choices.0.message.content'));

        return $t !== '' ? $t : null;
    }

    private static function conAnthropic(string $sistema, string $entrada, float $temp): ?string
    {
        $r = Http::withHeaders([
                'x-api-key'         => static::clave(),
                'anthropic-version' => '2023-06-01',
            ])->timeout(30)
            ->post('https://api.anthropic.com/v1/messages', [
                'model'       => static::modelo(),
                'max_tokens'  => 1500,
                'temperature' => $temp,
                'system'      => $sistema,
                'messages'    => [['role' => 'user', 'content' => $entrada]],
            ]);

        if (! $r->successful()) {
            Log::warning('IA (anthropic ' . $r->status() . ')');
            return null;
        }

        $t = trim((string) $r->json('content.0.text'));

        return $t !== '' ? $t : null;
    }

    /**
     * Una pregunta con una imagen adjunta. Para leer etiquetas.
     *
     * La imagen va DENTRO del pedido, en base64, y no como una dirección para
     * que la vayan a buscar. Así no depende de que nuestro sitio le conteste
     * a OpenAI a tiempo, ni de que la foto ya esté publicada — que es
     * justamente lo que hizo fallar tantas fotos por el lado de WhatsApp.
     */
    public static function leerImagen(string $instrucciones, string $rutaAbsoluta, float $temperatura = 0.0): ?string
    {
        if (! static::disponible())     return null;
        if (! is_file($rutaAbsoluta))   return null;

        try {
            $bytes = file_get_contents($rutaAbsoluta);
            if ($bytes === false || $bytes === '') return null;

            $mime = mime_content_type($rutaAbsoluta) ?: 'image/jpeg';
            $b64  = base64_encode($bytes);

            return static::proveedor() === 'openai'
                ? static::imagenOpenAI($instrucciones, $mime, $b64, $temperatura)
                : static::imagenAnthropic($instrucciones, $mime, $b64, $temperatura);
        } catch (\Throwable $e) {
            Log::warning('IA (imagen): ' . $e->getMessage());
            return null;
        }
    }

    private static function imagenOpenAI(string $sistema, string $mime, string $b64, float $temp): ?string
    {
        $cuerpo = [
            'model'    => static::modelo(),
            'messages' => [
                ['role' => 'system', 'content' => $sistema],
                ['role' => 'user', 'content' => [
                    ['type' => 'text', 'text' => 'Leé esta etiqueta de envío.'],
                    ['type' => 'image_url', 'image_url' => ['url' => "data:{$mime};base64,{$b64}"]],
                ]],
            ],
        ];

        if (static::aceptaTemperatura()) $cuerpo['temperature'] = $temp;

        $r = Http::withToken(static::clave())->timeout(20)
            ->post('https://api.openai.com/v1/chat/completions', $cuerpo);

        if (! $r->successful()) {
            Log::warning('IA imagen (openai ' . $r->status() . '): '
                . mb_substr((string) $r->json('error.message', ''), 0, 160));
            return null;
        }

        $t = trim((string) $r->json('choices.0.message.content'));

        return $t !== '' ? $t : null;
    }

    private static function imagenAnthropic(string $sistema, string $mime, string $b64, float $temp): ?string
    {
        $r = Http::withHeaders([
                'x-api-key'         => static::clave(),
                'anthropic-version' => '2023-06-01',
            ])->timeout(20)
            ->post('https://api.anthropic.com/v1/messages', [
                'model'       => static::modelo(),
                'max_tokens'  => 800,
                'temperature' => $temp,
                'system'      => $sistema,
                'messages'    => [['role' => 'user', 'content' => [
                    ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => $b64]],
                    ['type' => 'text', 'text' => 'Leé esta etiqueta de envío.'],
                ]]],
            ]);

        if (! $r->successful()) {
            Log::warning('IA imagen (anthropic ' . $r->status() . ')');
            return null;
        }

        $t = trim((string) $r->json('content.0.text'));

        return $t !== '' ? $t : null;
    }

    /**
     * Saca el JSON de una respuesta, aguantando que venga adornado.
     *
     * Aunque se le pida JSON pelado, a veces lo envuelve en ```json ... ``` o
     * le pone una frase delante. Pedirlo mejor no alcanza: hay que aguantarlo.
     */
    public static function json(?string $respuesta): ?array
    {
        $t = trim((string) $respuesta);
        if ($t === '') return null;

        // Lo de adentro del primer { hasta el último }.
        $desde = strpos($t, '{');
        $hasta = strrpos($t, '}');

        if ($desde === false || $hasta === false || $hasta <= $desde) return null;

        $datos = json_decode(substr($t, $desde, $hasta - $desde + 1), true);

        return is_array($datos) ? $datos : null;
    }
}
