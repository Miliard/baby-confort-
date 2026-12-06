<?php

namespace App\Services;

use App\Models\AsistenteFicha;
use App\Models\WaConversacion;
use App\Models\WaMensaje;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 🚨 La IA clasifica los chats que esperan a una persona: alta, media o baja
 * prioridad, con el motivo en pocas palabras. Los de prioridad ALTA salen en
 * una ventana al entrar al panel de chat.
 *
 * No toca etiquetas, no contesta, no manda nada: solo ordena la atención.
 *
 * Qué chats revisa: los que tienen mensajes de la clienta en las últimas 24 h
 * que ninguna PERSONA contestó, y donde el asistente automático no está
 * atendiendo (ahí contesta él). Cada chat se clasifica una sola vez por cada
 * mensaje nuevo de la clienta: el resultado se guarda y no se vuelve a pagar.
 */
class IaPrioridad
{
    /** Se espera a que la clienta termine de escribir antes de clasificar. */
    private const ESPERA_SEG = 45;

    /**
     * Los chats que esperan a una persona.
     * [convId => ['ultimo' => id del último mensaje de ella, 'desde' => timestamp del primero sin contestar]]
     */
    public static function candidatos(): array
    {
        return Cache::remember('ia:prio:candidatos', 20, function () {
            $res = [];
            $convs = WaConversacion::where('archivada', false)
                ->where('ultimo_mensaje_at', '>=', now()->subHours(24))
                ->orderByDesc('ultimo_mensaje_at')->limit(80)->get(['id']);

            foreach ($convs as $c) {
                try {
                    $f = AsistenteFicha::hayTabla() ? AsistenteFicha::de($c) : null;
                    if ($f && $f->activa()) continue;   // lo atiende el asistente
                } catch (\Throwable $e) {
                }

                $ultNuestro = (int) WaMensaje::where('conversacion_id', $c->id)->where('direccion', 'saliente')
                    ->where('automatico', false)->max('id');
                $suyos = WaMensaje::where('conversacion_id', $c->id)->where('direccion', 'entrante')
                    ->where('id', '>', $ultNuestro)->where('created_at', '>=', now()->subHours(24))
                    ->orderBy('id')->get(['id', 'created_at']);
                if ($suyos->isEmpty()) continue;

                $res[$c->id] = [
                    'ultimo'    => (int) $suyos->last()->id,
                    'ultimo_ts' => $suyos->last()->created_at?->timestamp ?? now()->timestamp,
                    'desde'     => $suyos->first()->created_at?->timestamp ?? now()->timestamp,
                ];
            }
            return $res;
        });
    }

    /** Lo que dijo la IA de ese chat (si ya lo clasificó con su último mensaje). */
    public static function de(int $convId, int $ultimo): ?array
    {
        $r = Cache::get('ia:prio:' . $convId);
        return is_array($r) && (int) ($r['ultimo'] ?? 0) === $ultimo ? $r : null;
    }

    /**
     * Clasifica los que faltan (hasta $max, en UNA sola llamada a la IA).
     * Devuelve cuántos clasificó.
     */
    public static function clasificarPendientes(int $max = 10): int
    {
        if (! IaSugerencia::activa()) return 0;

        $pend = [];
        foreach (static::candidatos() as $id => $c) {
            if (static::de($id, $c['ultimo'])) continue;
            if ($c['ultimo_ts'] > now()->timestamp - self::ESPERA_SEG) continue;   // sigue escribiendo
            $pend[$id] = $c;
            if (count($pend) >= $max) break;
        }
        if (! $pend) return 0;

        // Uno a la vez: si dos pantallas laten juntas, no se paga doble.
        $candado = Cache::lock('ia:prio:corriendo', 90);
        if (! $candado->get()) return 0;

        try {
            $bloques = [];
            foreach ($pend as $id => $c) {
                $conv = WaConversacion::find($id);
                if (! $conv) continue;
                $bloques[] = "=== CHAT " . $id . " ===\n" . static::resumen($conv);
            }
            if (! $bloques) return 0;

            $r = Http::withHeaders([
                'x-api-key'         => (string) env('ANTHROPIC_API_KEY'),
                'anthropic-version' => '2023-06-01',
            ])->timeout(60)->post('https://api.anthropic.com/v1/messages', [
                'model'      => IaSugerencia::modelo(),
                'max_tokens' => 120 + 90 * count($bloques),
                'system'     => [['type' => 'text', 'text' => static::reglas(), 'cache_control' => ['type' => 'ephemeral']]],
                'messages'   => [['role' => 'user', 'content' => implode("\n\n", $bloques)
                    . "\n\nDevuelve SOLO el JSON (una lista, un objeto por chat)."]],
            ]);

            if (! $r->successful()) {
                Log::warning('IA prioridad: ' . mb_substr($r->body(), 0, 300));
                return 0;
            }

            $txt = (string) collect($r->json('content', []))->where('type', 'text')->pluck('text')->implode("\n");
            if (preg_match('/\[.*\]/s', $txt, $mm)) $txt = $mm[0];
            $lista = json_decode($txt, true);
            if (! is_array($lista)) {
                Log::warning('IA prioridad: respuesta sin JSON: ' . mb_substr($txt, 0, 200));
                return 0;
            }

            $n = 0;
            foreach ($lista as $o) {
                $id = (int) ($o['chat'] ?? 0);
                if (! isset($pend[$id])) continue;
                $nivel = in_array($o['prioridad'] ?? '', ['alta', 'media', 'baja'], true) ? $o['prioridad'] : 'media';
                Cache::put('ia:prio:' . $id, [
                    'ultimo'    => $pend[$id]['ultimo'],
                    'nivel'     => $nivel,
                    'motivo'    => mb_substr(trim((string) ($o['motivo'] ?? '')), 0, 120),
                    'categoria' => mb_substr(trim((string) ($o['categoria'] ?? '')), 0, 30),
                ], now()->addDays(2));
                $n++;
            }
            return $n;
        } catch (\Throwable $e) {
            Log::warning('IA prioridad: ' . $e->getMessage());
            return 0;
        } finally {
            $candado->release();
        }
    }

    /**
     * Los de prioridad ALTA que siguen esperando y no marcaste "✓ Visto",
     * el que más espera primero.
     * [convId => ['motivo', 'categoria', 'desde', 'ultimo']]
     */
    public static function urgentes(): array
    {
        $res = [];
        foreach (static::candidatos() as $id => $c) {
            $p = static::de($id, $c['ultimo']);
            if (! $p || $p['nivel'] !== 'alta') continue;
            if ((int) Cache::get('ia:prio:visto:' . $id) >= $c['ultimo']) continue;
            $res[$id] = $p + ['desde' => $c['desde'], 'ultimo' => $c['ultimo']];
        }
        uasort($res, fn ($a, $b) => $a['desde'] <=> $b['desde']);
        return $res;
    }

    /** "✓ Visto": sale de la ventana hasta que la clienta escriba algo nuevo. */
    public static function marcarVisto(int $convId): void
    {
        $c = static::candidatos()[$convId] ?? null;
        $ultimo = $c['ultimo'] ?? (int) WaMensaje::where('conversacion_id', $convId)->where('direccion', 'entrante')->max('id');
        Cache::put('ia:prio:visto:' . $convId, (int) $ultimo, now()->addDays(3));
    }

    private static function reglas(): string
    {
        return implode("\n", [
            'Eres el asistente de Baby-Confort, una tienda de pañales en El Salvador que vende por WhatsApp. Te paso varios chats donde la clienta espera respuesta de una persona. Para cada uno decide la prioridad de atención:',
            '',
            'ALTA (contestar ya, se puede perder la venta o hay un problema):',
            '- Quiere comprar o ya eligió: dice cuántos quiere, "me lo manda", "lo quiero", pide el total, manda nombre/dirección, pegó una orden.',
            '- Mandó o habla de un pago o transferencia, o una captura de pago.',
            '- Reclamo o problema: no le llegó, llegó mal, talla equivocada, le cobraron de más, está molesta.',
            '- Pregunta por su pedido ya hecho, o pide una fecha/hora de entrega concreta.',
            '- Lleva mucho esperando y sigue escribiendo (insiste, "hola??", "me atienden?").',
            '',
            'MEDIA: está interesada pero todavía pregunta (precios, tallas, cómo es el producto, el envío), o mandó un audio o foto que hay que revisar.',
            '',
            'BAJA: solo saluda, agradece, "ok", emojis, ya recibió y da las gracias, dice que después escribe, o no tiene que ver con la venta.',
            '',
            'Responde SOLO con un JSON así, un objeto por chat y nada más:',
            '[{"chat": 123, "prioridad": "alta", "categoria": "quiere comprar", "motivo": "pidió 2 paquetes M y espera el total"}]',
            'categoria: una de "quiere comprar", "pago", "reclamo", "su pedido", "entrega", "insiste", "pregunta", "otro".',
            'motivo: máximo 12 palabras, en español, lo concreto que pidió (sin inventar nada que no esté en el chat).',
        ]);
    }

    /** El chat resumido para la IA: quién habló, qué dijo y hace cuánto. */
    private static function resumen(WaConversacion $conv): string
    {
        $msjs = WaMensaje::where('conversacion_id', $conv->id)->orderByDesc('id')->limit(14)->get()->reverse();
        $l = [];
        foreach ($msjs as $m) {
            $quien = $m->direccion === 'entrante' ? 'CLIENTA' : ($m->automatico ? 'ASISTENTE' : 'TIENDA');
            $t = trim((string) $m->texto);
            if ($m->tipo !== 'text') $t = '[' . $m->tipo . ']' . ($t !== '' ? ' ' . $t : '');
            if ($t === '') continue;
            $hace = $m->created_at ? $m->created_at->diffForHumans(null, true, true) : '';
            $l[] = '(' . $hace . ') ' . $quien . ': ' . mb_substr(preg_replace('/\s+/u', ' ', $t), 0, 300);
        }
        $etq = '';
        try { $etq = $conv->etiquetas->pluck('nombre')->filter()->implode(', '); } catch (\Throwable $e) {}
        return ($etq !== '' ? 'Etiquetas: ' . $etq . "\n" : '') . implode("\n", $l);
    }
}
