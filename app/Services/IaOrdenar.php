<?php

namespace App\Services;

use App\Models\WaConversacion;
use App\Models\WaMensaje;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * ⭐ "Ordenar con IA": un modelo barato (Haiku) lee los chats SIN LEER (de las
 * últimas 24 horas y sin respuesta de una persona) y los
 * agrupa por prioridad para la pestaña ⭐ Prioridad:
 *
 *   1 🔴 Urgente     ya decidió / confirmó / mandó datos / pago / reclamo / su pedido
 *   2 🟠 Importante  pregunta concreta sin contestar, está interesada
 *   3 ⚪ Sin apuro   saludo, gracias, solo vio las tarjetas, ya atendido, spam
 *
 * No contesta, no cambia etiquetas. Se corre con el botón del panel (también
 * desde el teléfono), por tandas de 10 chats, fuera del panel para no frenarlo.
 */
class IaOrdenar
{
    private const POR_TANDA = 10;

    public static function disponible(): bool
    {
        return filled(env('ANTHROPIC_API_KEY'));
    }

    public static function modelo(): string
    {
        return (string) (env('ANTHROPIC_MODEL_ORDENAR') ?: env('ANTHROPIC_MODEL') ?: 'claude-haiku-5-5');
    }

    /**
     * Empieza una vuelta nueva.
     *
     * Entran TODOS los chats donde la clienta escribió en las últimas 24 horas
     * (estén o no "sin leer": abrir un chat no lo resuelve). Antes de la IA se
     * deciden con reglas fijas, que no fallan:
     *   🔴 mandó sus datos y todavía no tiene orden de envío
     *   🔴 confirmó la orden y todavía no tiene enlace
     *   (fuera) lo último lo escribió una persona y no hay nada de lo de arriba
     *   ⚪ lo último lo dijo el asistente y no se lo pasó a nadie
     * Lo demás lo lee la IA.
     */
    public static function empezar(): array
    {
        $cand = WaConversacion::where('archivada', false)
            ->where('ultimo_del_cliente_at', '>=', now()->subDay())
            ->orderByDesc('ultimo_mensaje_at')->limit(250)->pluck('id')->all();

        $fichas = [];
        try {
            if ($cand && \App\Models\AsistenteFicha::hayTabla()) {
                $fichas = \App\Models\AsistenteFicha::whereIn('conversacion_id', $cand)->pluck('estado', 'conversacion_id')->all();
            }
        } catch (\Throwable $e) {
        }

        $ids = [];
        $hechos = [];
        foreach ($cand as $id) {
            $ms = WaMensaje::where('conversacion_id', $id)->where('created_at', '>=', now()->subDays(2))
                ->orderBy('id')->get(['id', 'direccion', 'automatico', 'tipo', 'texto']);
            if ($ms->isEmpty()) continue;

            $ultOrden = null; $ultEnlace = null; $ultDatos = null; $ultSiTrasOrden = null;
            foreach ($ms as $i => $m) {
                $t = (string) $m->texto;
                if ($m->direccion === 'saliente') {
                    if (preg_match('/ORDEN DE ENV[IÍ]O/iu', $t)) $ultOrden = $i;
                    if (preg_match('/\*Tu pedido:\*|Segu[ií] tu paquete|Tu paquete ya va en camino/u', $t)) $ultEnlace = $i;
                } else {
                    if (static::traeDatos($t)) $ultDatos = $i;
                    if ($ultOrden !== null && $i > $ultOrden && \App\Services\Asistente\Entender::siNo($t) === true) $ultSiTrasOrden = $i;
                }
            }

            // 🔴 Mandó sus datos y no se le ha hecho la orden.
            if ($ultDatos !== null && ($ultOrden === null || $ultOrden < $ultDatos) && ($ultEnlace === null || $ultEnlace < $ultDatos)) {
                $hechos[$id] = ['nivel' => 1, 'motivo' => '📦 mandó sus datos, falta hacerle la orden'];
                continue;
            }
            // 🔴 Confirmó la orden y no se le ha mandado el enlace.
            if ($ultSiTrasOrden !== null && ($ultEnlace === null || $ultEnlace < $ultOrden)) {
                $hechos[$id] = ['nivel' => 1, 'motivo' => '🔗 confirmó la orden, falta mandarle el enlace'];
                continue;
            }

            $u = $ms->last();
            // Le contestó una persona de último: resuelto.
            if ($u->direccion === 'saliente' && ! $u->automatico) continue;
            // Le contestó el asistente y no se lo pasó a nadie: sin apuro.
            if ($u->direccion === 'saliente' && $u->automatico && ($fichas[$id] ?? '') !== 'wil') {
                $hechos[$id] = ['nivel' => 3, 'motivo' => 'el asistente ya le contestó; ella no ha vuelto a escribir'];
                continue;
            }
            $ids[] = $id;
        }

        $run = ['ids' => array_merge(array_keys($hechos), $ids), 'hechos' => $hechos, 'inicio' => now()->timestamp];
        Cache::put('prioridad:run', $run, now()->addHours(2));
        if (! $ids) static::publicar($run);
        return ['total' => count($run['ids']), 'hechos' => count($hechos), 'falta' => count($ids)];
    }

    /** ¿El mensaje trae los datos para la orden? (dirección, o la plantilla de orden pegada) */
    private static function traeDatos(string $t): bool
    {
        $n = \App\Services\Asistente\Entender::normalizar($t);
        if (preg_match('/orden de envio|nombre completo|direccion exacta/', $n)) return true;
        if (mb_strlen($n) < 25) return false;
        return (bool) preg_match('/\b(colonia|col|calle|pasaje|pje|barrio|canton|caserio|residencial|avenida|av|casa\\s*(#|n|no|numero)?\\s*\\d+|lotificacion|urbanizacion|block|poligono|km|kilometro|frente a|punto de referencia|referencia)\b/', $n);
    }

    /** Lee la siguiente tanda. Al terminar, publica la lista en ⭐ Prioridad. */
    public static function tanda(): array
    {
        $run = Cache::get('prioridad:run');
        if (! is_array($run)) return ['total' => 0, 'hechos' => 0, 'falta' => 0, 'listo' => true];

        $pend = array_values(array_filter($run['ids'], fn ($id) => ! isset($run['hechos'][$id])));
        $lote = array_slice($pend, 0, self::POR_TANDA);

        if ($lote) {
            $res = static::clasificar($lote);
            foreach ($lote as $id) {
                // Si la IA no devolvió ese chat, queda "sin apuro" para no trabar la vuelta.
                $run['hechos'][$id] = $res[$id] ?? ['nivel' => 3, 'motivo' => '(no se pudo leer)'];
            }
            Cache::put('prioridad:run', $run, now()->addHours(2));
        }

        $falta = count($run['ids']) - count($run['hechos']);
        if ($falta <= 0) static::publicar($run);

        return ['total' => count($run['ids']), 'hechos' => count($run['hechos']), 'falta' => max(0, $falta), 'listo' => $falta <= 0];
    }

    /** Arma la lista final: por grupo (1, 2, 3) y, dentro, el que más espera primero. */
    private static function publicar(array $run): void
    {
        $esperas = WaConversacion::whereIn('id', array_keys($run['hechos']))->pluck('ultimo_del_cliente_at', 'id');
        $filas = [];
        foreach ($run['hechos'] as $id => $h) {
            $t = $esperas[$id] ?? null;
            $filas[] = ['conv' => (int) $id, 'nivel' => (int) $h['nivel'], 'motivo' => (string) $h['motivo'],
                'ts' => $t ? \Carbon\Carbon::parse($t)->timestamp : PHP_INT_MAX];
        }
        usort($filas, fn ($a, $b) => [$a['nivel'], $a['ts']] <=> [$b['nivel'], $b['ts']]);
        foreach ($filas as $i => &$f) { $f['orden'] = $i; unset($f['ts']); }
        unset($f);
        Cache::forever('prioridad:wil', ['generado' => now()->timestamp, 'chats' => $filas, 'por' => 'ia']);
        Cache::forget('prioridad:hechos');

        // Ya los leyó la IA: salen de "Sin leer" (Wil). Quedan en ⭐ Prioridad,
        // agrupados, hasta que se les conteste. Si la clienta vuelve a
        // escribir, regresa a "Sin leer" sola.
        try {
            WaConversacion::whereIn('id', array_keys($run['hechos']))->where('sin_leer', '>', 0)->update(['sin_leer' => 0]);
        } catch (\Throwable $e) {
        }
    }

    /** [convId => ['nivel','motivo']] para un grupo de chats, en UNA llamada. */
    private static function clasificar(array $ids): array
    {
        $bloques = [];
        foreach (WaConversacion::whereIn('id', $ids)->get() as $c) {
            $bloques[] = '=== CHAT ' . $c->id . " ===\n" . static::resumen($c);
        }
        if (! $bloques) return [];

        try {
            $r = IA::claude([
                'model'      => static::modelo(),
                'max_tokens' => 2500,
                'system'     => [['type' => 'text', 'text' => static::reglas(), 'cache_control' => ['type' => 'ephemeral']]],
                'messages'   => [['role' => 'user', 'content' => implode("\n\n", $bloques) . "\n\nDevuelve SOLO el JSON."]],
            ], 60);
            if (! $r->successful()) {
                Log::warning('IA ordenar: ' . $r->status() . ' ' . mb_substr($r->body(), 0, 200));
                return [];
            }
            $txt = preg_replace('/^```(?:json)?|```$/m', '', trim(IA::textoClaude($r)));
            if (preg_match('/\[.*\]/s', $txt, $m)) $txt = $m[0];
            $lista = json_decode($txt, true);
            if (! is_array($lista)) return [];
            $out = [];
            foreach ($lista as $o) {
                if (! is_array($o)) continue;
                $id = (int) preg_replace('/\D/', '', (string) ($o['chat'] ?? ''));
                if (! in_array($id, $ids, true)) continue;
                $out[$id] = [
                    'nivel'  => max(1, min(3, (int) ($o['grupo'] ?? 3))),
                    'motivo' => mb_substr(trim((string) ($o['motivo'] ?? '')), 0, 140),
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            Log::warning('IA ordenar: ' . $e->getMessage());
            return [];
        }
    }

    private static function reglas(): string
    {
        return implode("\n", [
            'Eres el asistente de Baby-Confort, tienda de pañales por WhatsApp en El Salvador. Te paso chats que están SIN LEER en el panel. Para cada uno decide en qué grupo va, para que el dueño atienda primero lo importante:',
            '',
            'GRUPO 1 (urgente): la clienta ya decidió o está comprando: dice cuántos, "lo quiero", eligió una presentación, mandó nombre/dirección, confirmó la orden ("sí, está bien") y falta el enlace, habla de un pago o mandó comprobante, pregunta por SU pedido o cuándo le llega, tiene un reclamo, o insiste porque nadie le contesta.',
            'GRUPO 2 (importante): está interesada y tiene una pregunta concreta SIN contestar (precio de una talla, envío a su municipio, si le queda, diferencia entre presentaciones, ubicación), o mandó audio/foto que hay que revisar.',
            'GRUPO 3 (sin apuro): solo saluda, solo mandó el texto del anuncio y no siguió, vio las tarjetas y no contestó, dice gracias/ok/después le aviso, ya se le contestó todo y no pide nada, spam o cadenas.',
            '',
            'REGLAS CLAVE (para no dar prioridad a lo que no es):',
            '- "¿Cuál es las promociones de Diciembre?" es el texto automático del anuncio, NO es una pregunta real. Si solo mandó eso (o eso y un saludo) y no siguió, es grupo 3.',
            '- Si la TIENDA o el ASISTENTE ya le contestaron lo último que preguntó y ella no volvió a escribir, es grupo 3.',
            '- Si el pedido ya se hizo (ya tiene orden de envío, enlace o guía, "va en camino") y ella solo agradece o dice ok/entiendo/vaya, es grupo 3.',
            '- "Ok", "gracias", "vaya", "entiendo", "está bien", emojis o stickers como ÚLTIMO mensaje, sin pregunta ni pedido, es grupo 3.',
            '- Grupo 1 SOLO si en sus ÚLTIMOS mensajes hay algo que necesita acción de la tienda ya: datos para la orden, confirmación de orden sin enlace, pago, reclamo, pregunta por su pedido.',
            '- Si el ASISTENTE le dijo "En un momento le atiendo" y ella ya eligió o mandó datos, es grupo 1; si solo preguntó algo, grupo 2.',
            '',
            'Responde SOLO un JSON, un objeto por chat:',
            '[{"chat": 123, "grupo": 1, "motivo": "confirmó la orden, falta mandarle el enlace"}]',
            'motivo: máximo 12 palabras, concreto, sin inventar nada que no esté en el chat.',
        ]);
    }

    private static function resumen(WaConversacion $conv): string
    {
        $l = [];
        foreach (WaMensaje::where('conversacion_id', $conv->id)->orderByDesc('id')->limit(12)->get()->reverse() as $m) {
            $quien = $m->direccion === 'entrante' ? 'CLIENTA' : ($m->automatico ? 'ASISTENTE' : 'TIENDA');
            $t = trim((string) $m->texto);
            if (mb_strlen($t) > 220) $t = mb_substr($t, 0, 220) . '…';
            if ($m->tipo !== 'text') $t = '[' . $m->tipo . ']' . ($t !== '' ? ' ' . $t : '');
            if ($t === '') continue;
            $hace = $m->created_at ? $m->created_at->diffForHumans(null, true, true) : '';
            $l[] = '(' . $hace . ') ' . $quien . ': ' . preg_replace('/\s+/u', ' ', $t);
        }
        return implode("\n", $l);
    }
}
