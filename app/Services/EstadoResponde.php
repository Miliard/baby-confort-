<?php

namespace App\Services;

use App\Models\EstadoDia;
use App\Models\WaConversacion;
use App\Models\WaMensaje;
use Illuminate\Support\Facades\Cache;

/**
 * 📢 Respuestas a los estados de WhatsApp.
 *
 * WhatsApp no le dice al panel a qué estado responde el cliente: llega
 * "Precio" a secas. Si hay un 📢 Estado del día activo y el mensaje tiene
 * pinta de respuesta a un estado (corto, pregunta precio/foto/si hay, y el
 * chat no venía hablando de nada), el rombo de IA (Haiku) decide si de verdad
 * es del estado y de cuál producto. El texto lo arma el algoritmo con los
 * datos del producto: la IA no escribe nada al cliente.
 *
 *   precio / foto / si hay → precio, colores/tallas y el enlace con las fotos
 *   varios estados y no se sabe cuál → "¿De cuál le interesa?" con la lista
 *   lo quiere / otra cosa / no está claro → no contesta (lo ves vos)
 *
 * Se apaga con ESTADO_RESPONDE=false.
 */
class EstadoResponde
{
    /** true si contestó (el asistente y el saludo ya no contestan). */
    public static function quizas(WaConversacion $conv, WaMensaje $m, string $tipo, ?string $texto): bool
    {
        if (! filter_var(env('ESTADO_RESPONDE', true), FILTER_VALIDATE_BOOLEAN)) return false;
        if ($tipo !== 'text') return false;
        $t = trim((string) $texto);
        if ($t === '' || mb_strlen($t) > 120) return false;

        $estados = EstadoDia::activos();
        if ($estados->isEmpty()) return false;

        $n = \App\Services\Asistente\Entender::normalizar($t);
        // Pinta de respuesta a un estado: pregunta corta de precio, foto, si hay…
        if (! preg_match('/\b(precio|precios|cuanto|cuesta|cuestan|vale|valen|costo|foto|fotos|disponible|disponibles|hay|tiene|tienen|info|informacion|me interesa|interesa|colores?|quiero|lo quiero|la quiero|uno|una|este|esta|esos|esas)\b/', $n)
            && ! preg_match('/^\W*$/u', $t)) return false;
        // Habla de pañales: eso es para el asistente de siempre.
        if (preg_match('/\b(talla|tallas|panal\w*|pamper\w*|calzoncito\w*|cinta|libras|kilos|meses|anos|bebe|bb)\b/', $n)) return false;

        // El chat no venía hablando: nada en las últimas 3 horas (antes de este).
        try {
            if (WaMensaje::where('conversacion_id', $conv->id)->where('id', '<', $m->id)
                ->where('created_at', '>=', now()->subHours(3))->exists()) return false;
        } catch (\Throwable $e) {
            return false;
        }
        // Una vez cada 2 horas por chat.
        if (! Cache::add('estado:resp:' . $conv->id, 1, 7200)) return false;

        [$esEstado, $cual, $quiere] = static::decidir($t, $estados);
        static::anotar($conv, $t, $esEstado, $cual, $quiere);
        if (! $esEstado) { Cache::forget('estado:resp:' . $conv->id); return false; }
        if ($quiere === 'pedido' || $quiere === 'otro') return false;   // lo ves vos

        if ($cual === null && $estados->count() > 1) {
            $lin = $estados->map(fn ($e) => '• *' . trim((string) $e->product->name) . '* — ' . $e->resumenPrecio())->implode("\n");
            static::mandar($conv, "¡Hola! 😊 ¿De cuál le interesa?\n\n" . $lin);
            return true;
        }
        $e = $cual !== null ? ($estados[$cual] ?? $estados->first()) : $estados->first();
        $p = $e->product;
        $txt = '¡Hola! 😊 *' . trim((string) $p->name) . "*\n💲 " . $e->resumenPrecio()
            . (filled($p->destacado ?? null) ? "\n✅ " . trim((string) $p->destacado) : '')
            . (filled($e->nota) ? "\n✨ " . trim((string) $e->nota) : '')
;   // Solo información, sin "¿Se lo enviamos?" (Wil: no presionar al cliente).
        // Las fotos del producto, en grande (Wil): la principal con el texto
        // de pie y hasta 2 más de la galería. Sin foto, va el enlace.
        $fotos = array_values(array_filter(array_map(
            fn ($u) => $u ? (str_starts_with($u, 'http') ? $u : url($u)) : null,
            method_exists($p, 'galleryUrls') ? $p->galleryUrls() : [$p->imageUrl()]
        )));
        if ($fotos) {
            static::mandarFotos($conv, array_slice($fotos, 0, 3), $txt);
        } else {
            static::mandar($conv, $txt . "\n\n📸 Mírelo aquí: " . url('/producto/' . $p->id));
        }
        return true;
    }

    /**
     * El rombo: [es del estado, índice del producto o null, qué quiere].
     * Sin IA (o si falla): con un solo estado activo, sí y de ese.
     */
    private static function decidir(string $texto, $estados): array
    {
        $porDefecto = [true, $estados->count() === 1 ? 0 : null, 'info'];
        if ((string) env('ANTHROPIC_API_KEY') === '') return $porDefecto;

        $lista = $estados->values()->map(fn ($e, $i) => $i . ': ' . trim((string) $e->product->name) . ' (' . $e->resumenPrecio() . ')')->implode("\n");
        $sistema = "Una tienda de El Salvador publicó estos productos en sus estados de WhatsApp hoy:\n{$lista}\n\n"
            . "Un cliente escribió un mensaje suelto. WhatsApp no dice si responde a un estado.\n"
            . "Decidí si el mensaje parece una respuesta a uno de esos estados, de cuál (por el número, o null si no se sabe), "
            . "y qué quiere: \"info\" (precio, foto, si hay, colores), \"pedido\" (ya lo quiere comprar) u \"otro\".\n"
            . "Contestá SOLO JSON: {\"es_estado\": true|false, \"producto\": número|null, \"quiere\": \"info\"|\"pedido\"|\"otro\"}";
        try {
            $r = IA::claude([
                'model'      => (string) env('ANTHROPIC_MODEL_SOMBRA', 'claude-haiku-5-5'),
                'max_tokens' => 120,
                'system'     => $sistema,
                'messages'   => [['role' => 'user', 'content' => 'Mensaje del cliente: ' . $texto]],
            ], 8);
            if (! $r->successful() || ! preg_match('/\{.*\}/s', IA::textoClaude($r), $mm)) return $porDefecto;
            $j = json_decode($mm[0], true);
            if (! is_array($j)) return $porDefecto;
            $cual = isset($j['producto']) && is_numeric($j['producto']) && isset($estados[(int) $j['producto']]) ? (int) $j['producto'] : null;
            return [(bool) ($j['es_estado'] ?? false), $cual, in_array($j['quiere'] ?? '', ['info', 'pedido', 'otro'], true) ? $j['quiere'] : 'info'];
        } catch (\Throwable $e) {
            return $porDefecto;
        }
    }

    /** Fotos en grande; el texto va de pie de la primera. */
    private static function mandarFotos(WaConversacion $conv, array $urls, string $pie): void
    {
        app()->terminating(function () use ($conv, $urls, $pie) {
            \App\Models\WaMensaje::$noMarcarLeido = true;
            try {
                foreach ($urls as $i => $u) {
                    try { WhatsappApi::enviarImagen($conv, $u, $i === 0 ? $pie : null, null, true); } catch (\Throwable $e) {}
                }
            } finally {
                \App\Models\WaMensaje::$noMarcarLeido = false;
            }
        });
    }

    private static function mandar(WaConversacion $conv, string $txt): void
    {
        app()->terminating(function () use ($conv, $txt) {
            try { \App\Models\WaMensaje::$noMarcarLeido = true;
                try { WhatsappApi::enviarTexto($conv, $txt, null, true); } finally { \App\Models\WaMensaje::$noMarcarLeido = false; } } catch (\Throwable $e) {}
        });
    }

    /** Queda anotado junto a las demás decisiones de la IA (ia_decisiones). */
    private static function anotar(WaConversacion $conv, string $t, bool $es, ?int $cual, string $quiere): void
    {
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('ia_decisiones')) {
                \Illuminate\Support\Facades\DB::table('ia_decisiones')->insert([
                    'conversacion_id' => $conv->id,
                    'telefono'        => WaConversacion::telefonoCorto((string) $conv->telefono),
                    'cliente'         => mb_substr($t, 0, 255),
                    'eligio'          => 'estado:' . ($cual === null ? '?' : $cual),
                    'pide'            => $es,
                    'por_que'         => 'quiere: ' . $quiere,
                    'modo'            => 'estado',
                    'created_at'      => now(),
                    'updated_at'      => now(),
                ]);
            }
        } catch (\Throwable $e) {
        }
    }
}
