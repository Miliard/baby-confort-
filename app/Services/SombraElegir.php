<?php

namespace App\Services;

use App\Models\WaConversacion;
use App\Models\WaMensaje;
use Illuminate\Support\Facades\Cache;

/**
 * 🕶 Segunda opinión EN SOMBRA: cada vez que el asistente da por hecho que el
 * cliente escogió una presentación, Claude Haiku lee el chat y dice si de
 * verdad la pidió o solo estaba preguntando / agradeciendo / despidiéndose.
 *
 * NO cambia nada en el chat: el asistente sigue igual. Solo se anota el
 * resultado (Cache 'sombra:elegir', últimos 300) y sale en el respaldo
 * (datos/etiquetas.json → "sombra") para comparar en una semana cuántos
 * errores habría atajado.
 *
 * Se corre después de contestarle a Meta (app()->terminating), así no hace
 * más lento el webhook. Se apaga con SOMBRA_ELEGIR=false.
 */
class SombraElegir
{
    private const CLAVE = 'sombra:elegir';
    private const MAX = 300;

    public static function activa(): bool
    {
        return filter_var(env('SOMBRA_ELEGIR', true), FILTER_VALIDATE_BOOLEAN)
            && (string) env('ANTHROPIC_API_KEY') !== '';
    }

    /** Lo llama el asistente justo cuando da por elegida una presentación. */
    public static function anotar(WaConversacion $conv, string $eligio): void
    {
        if (! static::activa()) return;
        $id = (int) $conv->id;
        // Una sola revisión por chat cada 2 minutos (varias tallas seguidas).
        if (! Cache::add('sombra:elegir:' . $id, 1, 120)) return;
        $hasta = now();

        app()->terminating(function () use ($id, $eligio, $hasta) {
            try { static::revisar($id, $eligio, $hasta); } catch (\Throwable $e) {}
        });
    }

    public static function revisar(int $id, string $eligio, $hasta): void
    {
        $conv = WaConversacion::find($id);
        if (! $conv) return;

        $msgs = WaMensaje::where('conversacion_id', $id)
            ->where('created_at', '<=', $hasta)
            ->orderByDesc('id')->limit(16)->get(['direccion', 'tipo', 'texto', 'automatico'])
            ->reverse()->values();

        $chat = $msgs->map(function ($m) {
            $quien = $m->direccion === 'saliente' ? 'Tienda' : 'Cliente';
            $t = trim((string) $m->texto);
            if ($t === '') $t = '[' . ($m->tipo ?: 'adjunto') . ']';
            return $quien . ': ' . mb_substr($t, 0, 400);
        })->implode("\n");
        $ultimo = trim((string) optional($msgs->where('direccion', 'entrante')->last())->texto);

        $sistema = "Sos revisor de una tienda de pañales por WhatsApp en El Salvador. "
            . "La tienda le mostró opciones al cliente y el sistema automático cree que el cliente YA ESCOGIÓ una para comprar.\n"
            . "Leé el chat y decí si el cliente de verdad está escogiendo/pidiendo esa presentación, "
            . "o si solo pregunta (precio, ofertas, envío, otra talla, otra edad, diferencias), agradece, se despide o dice que después avisa.\n"
            . "Contestá SOLO un JSON: {\"pide\": true|false, \"por_que\": \"máximo 15 palabras\"}";
        $entrada = "Lo que el sistema cree que eligió: {$eligio}\n\nChat (lo último abajo):\n{$chat}";

        $r = IA::claude([
            'model'      => (string) env('ANTHROPIC_MODEL_SOMBRA', 'claude-haiku-5-5'),
            'max_tokens' => 200,
            'system'     => $sistema,
            'messages'   => [['role' => 'user', 'content' => $entrada]],
        ], 25);

        $texto = $r->successful() ? IA::textoClaude($r) : '';
        $pide = null;
        $porQue = $r->successful() ? '' : 'error ' . $r->status();
        if (preg_match('/\{.*\}/s', $texto, $m)) {
            $j = json_decode($m[0], true);
            if (is_array($j)) {
                $pide = isset($j['pide']) ? (bool) $j['pide'] : null;
                $porQue = mb_substr(trim((string) ($j['por_que'] ?? '')), 0, 160);
            }
        }

        $lista = (array) Cache::get(self::CLAVE, []);
        $lista[] = [
            'cuando'  => now('America/El_Salvador')->format('Y-m-d H:i'),
            'chat'    => $id,
            'tel'     => WaConversacion::telefonoCorto((string) $conv->telefono),
            'cliente' => mb_substr($ultimo, 0, 200),
            'eligio'  => mb_substr($eligio, 0, 120),
            'pide'    => $pide,
            'por_que' => $porQue,
        ];
        Cache::put(self::CLAVE, array_slice($lista, -self::MAX), now()->addDays(30));
    }

    public static function lista(): array
    {
        return array_values((array) Cache::get(self::CLAVE, []));
    }
}
