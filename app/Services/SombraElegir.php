<?php

namespace App\Services;

use App\Models\WaConversacion;
use App\Models\WaMensaje;
use Illuminate\Support\Facades\Cache;

/**
 * 🔷 El rombo "¿escogió o solo pregunta?" lo decide Claude Haiku (modo
 * 'decide', ver modo()). En modo 'sombra' solo anota, como se explica abajo.
 *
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

    /**
     * ELEGIR_IA: 'decide' (por defecto: la IA decide en el rombo), 'sombra'
     * (solo anota) u 'off'. SOMBRA_ELEGIR=false también lo apaga.
     */
    public static function modo(): string
    {
        if ((string) env('ANTHROPIC_API_KEY') === '') return 'off';
        if (! filter_var(env('SOMBRA_ELEGIR', true), FILTER_VALIDATE_BOOLEAN)) return 'off';
        $m = strtolower(trim((string) env('ELEGIR_IA', 'decide')));
        return in_array($m, ['decide', 'sombra', 'off'], true) ? $m : 'decide';
    }

    public static function activa(): bool
    {
        return static::modo() !== 'off';
    }

    /**
     * 🔷 EL ROMBO: ¿de verdad está pidiendo? La IA decide y el algoritmo
     * sigue por un lado o por el otro. Devuelve [pide (bool|null), por_que].
     * null = la IA no contestó → manda la regla de siempre.
     * La misma decisión vale 2 minutos para ese chat (varias tallas seguidas).
     */
    public static function decidir(WaConversacion $conv, string $eligio): array
    {
        $clave = 'elegir:ia:' . $conv->id;
        if (is_array($ya = Cache::get($clave))) return $ya;
        $r = static::consultar((int) $conv->id, $eligio, now(), 8);
        $res = [$r['pide'], $r['por_que']];
        if ($r['pide'] !== null) Cache::put($clave, $res, 120);
        static::guardar($r + ['modo' => 'decide']);
        return $res;
    }

    /**
     * 🔷 Rombo del "¿Le parece bien para enviárselo?" (Wil, 6820 2184): el
     * cliente contestó algo corto ("ok", "vaya", "bueno", "está bien") y eso
     * puede ser "mándemelo" o "ok, gracias, ya vi". Lo decide la IA leyendo
     * la plática. Devuelve ['compra'|'desinteres'|'pregunta'|null, por qué].
     * null = la IA no contestó.
     */
    public static function aceptaEnvio(WaConversacion $conv): array
    {
        $id = (int) $conv->id;
        $msgs = WaMensaje::where('conversacion_id', $id)->orderByDesc('id')->limit(14)
            ->get(['direccion', 'tipo', 'texto'])->reverse()->values();
        $chat = $msgs->map(function ($m) {
            $t = trim((string) $m->texto);
            if ($t === '') $t = '[' . ($m->tipo ?: 'adjunto') . ']';
            return ($m->direccion === 'saliente' ? 'Tienda' : 'Cliente') . ': ' . mb_substr($t, 0, 350);
        })->implode("\n");
        $ultimo = trim((string) optional($msgs->where('direccion', 'entrante')->last())->texto);

        $sistema = "Sos revisor de una tienda de pañales por WhatsApp en El Salvador. La tienda le dijo al cliente el costo del envío "
            . "y le preguntó \"¿Le parece bien para enviárselo?\". Leé la plática y decidí qué quiso decir el cliente con su respuesta.\n"
            . "compra = acepta que se lo manden (\"sí\", \"ok\" o \"vaya\" aceptando, \"está bien, mándelo\", da sus datos, pregunta cómo pagar o cuándo llega porque ya lo quiere).\n"
            . "desinteres = solo se entera y no compra todavía (\"ok gracias\", \"vaya, luego le aviso\", \"lo voy a pensar\", \"solo preguntaba\", agradece y se despide).\n"
            . "pregunta = hace otra pregunta sin decir todavía si lo quiere (otra talla, precio, diferencias, fotos).\n"
            . "Si duda entre compra y desinteres, mirá el tono de toda la plática: quien eligió una opción y dio su municipio suele estar comprando.\n"
            . "Contestá SOLO un JSON: {\"intencion\": \"compra\"|\"desinteres\"|\"pregunta\", \"por_que\": \"máximo 15 palabras\"}";
        $base = ['chat' => $id, 'tel' => WaConversacion::telefonoCorto((string) $conv->telefono), 'cliente' => mb_substr($ultimo, 0, 200),
                 'eligio' => '¿Le parece bien el envío?', 'pide' => null, 'por_que' => '', 'modo' => 'envio'];
        try {
            $r = IA::claude([
                'model'      => (string) env('ANTHROPIC_MODEL_SOMBRA', 'claude-haiku-5-5'),
                'max_tokens' => 150,
                'system'     => $sistema,
                'messages'   => [['role' => 'user', 'content' => "Chat (lo último abajo):\n" . $chat]],
            ], 8);
        } catch (\Throwable $e) {
            static::guardar($base + ['por_que' => 'sin respuesta']);
            return [null, 'sin respuesta'];
        }
        $texto = $r->successful() ? IA::textoClaude($r) : '';
        $int = null; $porQue = $r->successful() ? '' : 'error ' . $r->status();
        if (preg_match('/\{.*\}/s', $texto, $m)) {
            $j = json_decode($m[0], true);
            if (is_array($j) && in_array($j['intencion'] ?? null, ['compra', 'desinteres', 'pregunta'], true)) {
                $int = $j['intencion'];
                $porQue = mb_substr(trim((string) ($j['por_que'] ?? '')), 0, 160);
            }
        }
        static::guardar(array_merge($base, ['pide' => $int === null ? null : $int === 'compra', 'por_que' => ($int ? $int . ': ' : '') . $porQue]));
        return [$int, $porQue];
    }

    /**
     * RUTA_IA: 'decide' (por defecto: la IA escoge el camino del diagrama
     * cuando las reglas no entienden), 'sombra' (solo anota qué camino habría
     * tomado; el chat pasa a Wil como siempre) u 'off'.
     */
    public static function modoRuta(): string
    {
        if (static::modo() === 'off') return 'off';
        $m = strtolower(trim((string) env('RUTA_IA', 'decide')));
        return in_array($m, ['decide', 'sombra', 'off'], true) ? $m : 'decide';
    }

    /**
     * 🔀 "No entendió": la IA NO contesta al cliente. Solo dice por cuál camino
     * del diagrama seguir (y el dato que hace falta: talla, peso, número de
     * opción, municipio, número de pregunta frecuente). El algoritmo valida
     * ese dato y manda SUS textos fijos. Devuelve ['ruta' => ..., ...] o null.
     */
    public static function ruta(WaConversacion $conv, string $paso, array $faqs, array $tallas): ?array
    {
        $id = (int) $conv->id;
        $msgs = WaMensaje::where('conversacion_id', $id)->orderByDesc('id')->limit(14)
            ->get(['direccion', 'tipo', 'texto'])->reverse()->values();
        $chat = $msgs->map(function ($m) {
            $t = trim((string) $m->texto);
            if ($t === '') $t = '[' . ($m->tipo ?: 'adjunto') . ']';
            return ($m->direccion === 'saliente' ? 'Tienda' : 'Cliente') . ': ' . mb_substr($t, 0, 350);
        })->implode("\n");
        $ultimo = trim((string) optional($msgs->where('direccion', 'entrante')->last())->texto);

        $listaFaq = '';
        foreach ($faqs as $i => $txt) $listaFaq .= "  {$i}: " . mb_substr($txt, 0, 110) . "\n";

        $sistema = "Sos el enrutador de un asistente automático de una tienda de pañales por WhatsApp en El Salvador. "
            . "El asistente no entendió el último mensaje del cliente. Vos NO le escribís al cliente: solo elegís qué camino seguir; "
            . "el asistente manda sus propios textos.\n"
            . "Paso en que va la plática: {$paso}.\n"
            . "Caminos (elegí uno):\n"
            . "- talla: dice o confirma una talla. Dato \"talla\" exactamente una de: " . implode(', ', $tallas) . ".\n"
            . "- peso: dice cuánto pesa el bebé. Datos \"valor\" (número) y \"unidad\" (\"libras\" o \"kilos\").\n"
            . "- opcion: escoge una de las opciones numeradas que la tienda le mostró. Dato \"numero\".\n"
            . "- municipio: dice de qué municipio es. Dato \"municipio\" (nombre, sin el departamento).\n"
            . "- envio: pregunta cuánto cuesta el envío o si hacen envíos, sin decir de dónde es.\n"
            . "- fecha: pregunta cuándo le llega o pide un día de entrega.\n"
            . "- faq: es una de estas preguntas frecuentes. Dato \"numero\":\n{$listaFaq}"
            . "- cortesia: solo agradece, saluda, dice ok/gracias/luego aviso, o manda un emoji, sin pedir nada.\n"
            . "- wil: cualquier otra cosa (salud o alergias, rebajas, horario, varios productos, reclamo, pedido ya hecho, "
            . "algo que no está en la lista, o si dudás). Dato \"motivo\" (máximo 10 palabras).\n"
            . "Solo elegí talla/peso/opcion/municipio si el dato lo dice el cliente claramente. Ante la duda: wil.\n"
            . "Contestá SOLO un JSON, por ejemplo {\"ruta\":\"peso\",\"valor\":22,\"unidad\":\"libras\",\"por_que\":\"dice que pesa 22 libras\"}.";

        $base = ['chat' => $id, 'tel' => WaConversacion::telefonoCorto((string) $conv->telefono), 'cliente' => mb_substr($ultimo, 0, 200),
                 'eligio' => 'no entendió (' . $paso . ')', 'pide' => null, 'por_que' => '', 'modo' => 'ruta'];
        try {
            $r = IA::claude([
                'model'      => (string) env('ANTHROPIC_MODEL_SOMBRA', 'claude-haiku-5-5'),
                'max_tokens' => 200,
                'system'     => $sistema,
                'messages'   => [['role' => 'user', 'content' => "Chat (lo último abajo):\n" . $chat]],
            ], 8);
        } catch (\Throwable $e) {
            static::guardar($base + ['por_que' => 'sin respuesta']);
            return null;
        }
        $texto = $r->successful() ? IA::textoClaude($r) : '';
        $j = null;
        if (preg_match('/\{.*\}/s', $texto, $m)) $j = json_decode($m[0], true);
        $ok = is_array($j) && in_array($j['ruta'] ?? null, ['talla', 'peso', 'opcion', 'municipio', 'envio', 'fecha', 'faq', 'cortesia', 'wil'], true);
        $dato = $ok ? trim((string) ($j['talla'] ?? $j['municipio'] ?? (isset($j['valor']) ? $j['valor'] . ' ' . ($j['unidad'] ?? '') : '') ?: ($j['numero'] ?? $j['motivo'] ?? ''))) : '';
        static::guardar(array_merge($base, [
            'por_que' => $ok ? mb_substr($j['ruta'] . ($dato !== '' ? ' [' . $dato . ']' : '') . ': ' . trim((string) ($j['por_que'] ?? '')), 0, 250)
                             : ($r->successful() ? 'respuesta rara' : 'error ' . $r->status()),
        ]));
        return $ok ? $j : null;
    }

    /** Lo llama el asistente justo cuando da por elegida una presentación. */
    public static function anotar(WaConversacion $conv, string $eligio): void
    {
        if (static::modo() !== 'sombra') return;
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
        $r = static::consultar($id, $eligio, $hasta, 25);
        if ($r['tel'] !== '') static::guardar($r + ['modo' => 'sombra']);
    }

    /** Le pregunta a Haiku. Siempre devuelve el registro (pide null si falló). */
    private static function consultar(int $id, string $eligio, $hasta, int $timeout): array
    {
        $conv = WaConversacion::find($id);
        $base = ['chat' => $id, 'tel' => '', 'cliente' => '', 'eligio' => mb_substr($eligio, 0, 120), 'pide' => null, 'por_que' => ''];
        if (! $conv) return $base;
        $base['tel'] = WaConversacion::telefonoCorto((string) $conv->telefono);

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
        $base['cliente'] = mb_substr($ultimo, 0, 200);

        $sistema = "Sos revisor de una tienda de pañales por WhatsApp en El Salvador. "
            . "La tienda le mostró opciones al cliente y el sistema automático cree que el cliente YA ESCOGIÓ una para comprar.\n"
            . "Leé el chat y decí si el cliente de verdad está escogiendo/pidiendo esa presentación, "
            . "o si solo pregunta (precio, ofertas, envío, otra talla, otra edad, diferencias), agradece, se despide o dice que después avisa.\n"
            . "Es pide=true si dice que lo quiere aunque también pregunte algo (\"quiero 2 de esos, ¿cuánto es con envío?\", \"sí me interesa\", \"el de 17 dólares\", \"mándeme ese\").\n"
            . "Es pide=false si solo pregunta por una opción (\"¿qué ofertas hay para la opción 1?\", \"¿y ese cuánto trae?\"), pide otra talla o edad, o dice gracias/feliz noche/luego le aviso.\n"
            . "Contestá SOLO un JSON: {\"pide\": true|false, \"por_que\": \"máximo 15 palabras\"}";
        $entrada = "Lo que el sistema cree que eligió: {$eligio}\n\nChat (lo último abajo):\n{$chat}";

        try {
            $r = IA::claude([
                'model'      => (string) env('ANTHROPIC_MODEL_SOMBRA', 'claude-haiku-5-5'),
                'max_tokens' => 200,
                'system'     => $sistema,
                'messages'   => [['role' => 'user', 'content' => $entrada]],
            ], $timeout);
        } catch (\Throwable $e) {
            $base['por_que'] = 'sin respuesta';
            return $base;
        }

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

        $base['pide'] = $pide;
        $base['por_que'] = $porQue;
        return $base;
    }

    private static function guardar(array $r): void
    {
        // En la base (la caché se borra en cada actualización del servidor).
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('ia_decisiones')) {
                \Illuminate\Support\Facades\DB::table('ia_decisiones')->insert([
                    'conversacion_id' => $r['chat'] ?? null,
                    'telefono'        => mb_substr((string) ($r['tel'] ?? ''), 0, 20),
                    'cliente'         => mb_substr((string) ($r['cliente'] ?? ''), 0, 255),
                    'eligio'          => mb_substr((string) ($r['eligio'] ?? ''), 0, 160),
                    'pide'            => $r['pide'],
                    'por_que'         => mb_substr((string) ($r['por_que'] ?? ''), 0, 255),
                    'modo'            => mb_substr((string) ($r['modo'] ?? ''), 0, 10),
                    'created_at'      => now(),
                    'updated_at'      => now(),
                ]);
                return;
            }
        } catch (\Throwable $e) {
        }
        $lista = (array) Cache::get(self::CLAVE, []);
        $lista[] = ['cuando' => now('America/El_Salvador')->format('Y-m-d H:i')] + $r;
        Cache::put(self::CLAVE, array_slice($lista, -self::MAX), now()->addDays(30));
    }

    public static function lista(): array
    {
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('ia_decisiones')) {
                return \Illuminate\Support\Facades\DB::table('ia_decisiones')->orderByDesc('id')->limit(self::MAX)->get()
                    ->reverse()->map(fn ($x) => [
                        'cuando'  => \Carbon\Carbon::parse($x->created_at)->timezone('America/El_Salvador')->format('Y-m-d H:i'),
                        'chat'    => $x->conversacion_id,
                        'tel'     => $x->telefono,
                        'cliente' => $x->cliente,
                        'eligio'  => $x->eligio,
                        'pide'    => $x->pide === null ? null : (bool) $x->pide,
                        'por_que' => $x->por_que,
                        'modo'    => $x->modo,
                    ])->values()->all();
            }
        } catch (\Throwable $e) {
        }
        return array_values((array) Cache::get(self::CLAVE, []));
    }
}
