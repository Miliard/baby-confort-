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
 * Qué chats revisa: TODOS los que tienen mensajes de la clienta en las
 * últimas 24 h que ninguna PERSONA contestó, también los que atiende el
 * asistente automático (puede no haber entendido). Cada chat se clasifica una sola vez por cada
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
            // Pocas consultas para todos los chats juntos (antes eran tres por
            // chat: con 200 chats, 600 consultas y la pantalla tardaba).
            $ids = WaConversacion::where('archivada', false)
                ->where('ultimo_mensaje_at', '>=', now()->subHours(24))
                ->orderByDesc('ultimo_mensaje_at')->limit(200)->pluck('id')->all();
            if (! $ids) return [];

            $bots = [];
            try {
                if (AsistenteFicha::hayTabla()) {
                    $bots = AsistenteFicha::whereIn('conversacion_id', $ids)->where('estado', 'activo')->pluck('conversacion_id')->flip()->all();
                }
            } catch (\Throwable $e) {
            }

            $ultNuestro = WaMensaje::whereIn('conversacion_id', $ids)->where('direccion', 'saliente')->where('automatico', false)
                ->groupBy('conversacion_id')->selectRaw('conversacion_id, MAX(id) AS m')->pluck('m', 'conversacion_id')->all();

            $suyos = WaMensaje::whereIn('conversacion_id', $ids)->where('direccion', 'entrante')
                ->where('created_at', '>=', now()->subHours(24))
                ->orderBy('id')->get(['id', 'conversacion_id', 'created_at']);

            $res = [];
            foreach ($suyos as $m) {
                $cid = (int) $m->conversacion_id;
                if ((int) $m->id <= (int) ($ultNuestro[$cid] ?? 0)) continue;
                $ts = $m->created_at?->timestamp ?? now()->timestamp;
                if (! isset($res[$cid])) $res[$cid] = ['ultimo' => 0, 'ultimo_ts' => 0, 'desde' => $ts, 'asistente' => isset($bots[$cid])];
                $res[$cid]['ultimo'] = (int) $m->id;
                $res[$cid]['ultimo_ts'] = $ts;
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
        if (! $candado->get()) { static::diag('candado ocupado (otra pantalla está clasificando)'); return 0; }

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
                static::diag('Anthropic respondió ' . $r->status() . ': ' . mb_substr($r->body(), 0, 300));
                return 0;
            }

            $txt = (string) collect($r->json('content', []))->where('type', 'text')->pluck('text')->implode("\n");
            $crudo = $txt;
            $txt = preg_replace('/^```(?:json)?|```$/m', '', trim($txt));
            if (preg_match('/\[.*\]/s', $txt, $mm)) $txt = $mm[0];
            $lista = json_decode($txt, true);
            if (! is_array($lista)) {
                Log::warning('IA prioridad: respuesta sin JSON: ' . mb_substr($crudo, 0, 200));
                static::diag('respuesta sin JSON (stop: ' . $r->json('stop_reason') . '): ' . mb_substr($crudo, 0, 300));
                return 0;
            }
            if (isset($lista['chat'])) $lista = [$lista];   // un solo objeto suelto

            $n = 0;
            foreach ($lista as $o) {
                if (! is_array($o)) continue;
                $id = (int) preg_replace('/\D/', '', (string) ($o['chat'] ?? $o['id'] ?? ''));
                if (! isset($pend[$id])) continue;
                $nivel = in_array($o['prioridad'] ?? '', ['alta', 'media', 'baja'], true) ? $o['prioridad'] : 'media';
                $pts = max(1, min(10, (int) ($o['urgencia'] ?? 0) ?: ['alta' => 8, 'media' => 5, 'baja' => 2][$nivel]));
                Cache::put('ia:prio:' . $id, [
                    'ultimo'    => $pend[$id]['ultimo'],
                    'nivel'     => $nivel,
                    'urgencia'  => $pts,
                    'orden'     => ! empty($o['orden']),
                    'motivo'    => mb_substr(trim((string) ($o['motivo'] ?? '')), 0, 120),
                    'categoria' => mb_substr(trim((string) ($o['categoria'] ?? '')), 0, 30),
                ], now()->addDays(2));
                $n++;
            }
            static::diag('ok: ' . $n . ' de ' . count($bloques) . ' clasificados' . ($n ? '' : ' · respuesta: ' . mb_substr($crudo, 0, 250)));
            return $n;
        } catch (\Throwable $e) {
            Log::warning('IA prioridad: ' . $e->getMessage());
            static::diag('error: ' . mb_substr($e->getMessage(), 0, 300));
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

    /**
     * TODOS los chats que esperan, ya clasificados, del más urgente al menos
     * urgente (a igual urgencia, el que más espera primero). Sin los "✓ Visto".
     */
    public static function ranking(): array
    {
        $res = [];
        foreach (static::candidatos() as $id => $c) {
            $p = static::de($id, $c['ultimo']);
            if (! $p) continue;
            if ((int) Cache::get('ia:prio:visto:' . $id) >= $c['ultimo']) continue;
            $res[$id] = $p + ['urgencia' => 5] + ['desde' => $c['desde'], 'ultimo' => $c['ultimo'], 'asistente' => $c['asistente'] ?? false];
        }
        uasort($res, fn ($a, $b) => [$b['urgencia'], $a['desde']] <=> [$a['urgencia'], $b['desde']]);
        return $res;
    }

    /** Lo que dijo la IA de cada chat que espera (aunque lo hayas marcado "✓ Visto"). [convId => datos] */
    public static function mapa(): array
    {
        $res = [];
        foreach (static::candidatos() as $id => $c) {
            if ($p = static::de($id, $c['ultimo'])) $res[$id] = $p + ['urgencia' => 5, 'desde' => $c['desde']];
        }
        return $res;
    }

    /** Lo último que pasó al clasificar (para revisar si algo falla). */
    private static function diag(string $t): void
    {
        try { Cache::put('ia:prio:diag', now()->format('d/m H:i:s') . ' · ' . $t, now()->addDays(2)); } catch (\Throwable $e) {}
    }

    public static function diagnostico(): array
    {
        $c = static::candidatos();
        return [
            'esperan'      => count($c),
            'clasificados' => count(static::mapa()),
            'pendientes'   => static::pendientes(),
            'ultimo'       => (string) Cache::get('ia:prio:diag', '(nada todavía)'),
            'modelo'       => IaSugerencia::modelo(),
        ];
    }

    /** Cuántos chats esperan y la IA todavía no leyó. */
    public static function pendientes(): int
    {
        $n = 0;
        foreach (static::candidatos() as $id => $c) if (! static::de($id, $c['ultimo'])) $n++;
        return $n;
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
            '- Pregunta por una presentación o producto concreto que vio (aunque lo escriba mal o con otro nombre), cuántos trae, o el envío a su municipio: está cerca de comprar (urgencia 7).',
            '',
            'MEDIA: está interesada pero todavía pregunta en general (precios sin decir talla, qué tallas hay, cómo es el producto), o mandó un audio o foto que hay que revisar.',
            '',
            'BAJA: solo saluda, agradece, "ok", emojis, ya recibió y da las gracias, dice que después escribe, o no tiene que ver con la venta.',
            '',
            'Lo MÁS urgente es la clienta ya decidida a comprar (dice cuántos, pide el total, manda nombre/dirección, pegó la orden) y el pago: esas van arriba de todo. Un reclamo va justo después.',
            'Revisa también los chats donde contestó el ASISTENTE automático: si la clienta ya está decidida o el asistente no le entendió (le repite la pregunta, le contesta otra cosa), súbele la urgencia.',
            '',
            'Responde SOLO con un JSON así, un objeto por chat y nada más:',
            '[{"chat": 123, "prioridad": "alta", "urgencia": 9, "categoria": "quiere comprar", "motivo": "pidió 2 paquetes M y espera el total", "orden": false}]',
            'orden: true SOLO si ya se puede armar la orden de envío: la clienta ya eligió qué lleva (producto o talla) Y ya dio su nombre y su dirección (o dijo que es a la misma dirección de antes), Y después de eso la TIENDA o el ASISTENTE todavía no le mandó la "Orden de Envío". Si falta algo de eso, false.',
            'urgencia: de 1 a 10 (10 = lista para comprar o ya pagó; 1 = solo un gracias). Sirve para ordenar los chats.',
            'categoria: una de "quiere comprar", "pago", "reclamo", "su pedido", "entrega", "insiste", "asistente no entendió", "pregunta", "otro".',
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
