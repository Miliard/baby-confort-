<?php

namespace App\Services;

use App\Models\ProductSize;
use App\Models\WaConversacion;
use App\Models\WaMensaje;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * ✨ Sugerencias con IA (Claude). La IA NO le manda nada al cliente: escribe
 * una respuesta en el cuadro del chat y la persona decide si la envía, la
 * corrige o la borra.
 *
 * Se enciende sola cuando está ANTHROPIC_API_KEY en Railway. El modelo se
 * cambia con ANTHROPIC_MODEL (por defecto Haiku 5.5, el más barato).
 *
 * Lo que recibe la IA: las reglas de la tienda, el catálogo real (precios y
 * existencias de hoy), respuestas reales tuyas en casos parecidos (el banco de
 * 🧠 Ejemplos), los últimos mensajes del chat y, si la clienta mandó una foto,
 * la foto.
 */
class IaSugerencia
{
    public static function activa(): bool
    {
        return filled(env('ANTHROPIC_API_KEY'));
    }

    public static function modelo(): string
    {
        return (string) (env('ANTHROPIC_MODEL') ?: 'claude-haiku-5-5');
    }

    /** La respuesta sugerida para el chat, o null si no se pudo. */
    public static function sugerir(WaConversacion $conv): ?string
    {
        if (! static::activa()) return null;

        try {
            $msjs = WaMensaje::where('conversacion_id', $conv->id)->orderByDesc('id')->limit(24)->get()->reverse()->values();
            if ($msjs->isEmpty()) return null;

            $lineas = [];
            foreach ($msjs as $m) {
                $quien = $m->direccion === 'entrante' ? 'CLIENTA' : ($m->automatico ? 'ASISTENTE' : 'TIENDA');
                $t = trim((string) $m->texto);
                if ($m->tipo !== 'text') $t = '[' . $m->tipo . ']' . ($t !== '' ? ' ' . $t : '');
                if ($t === '') continue;
                $lineas[] = $quien . ': ' . mb_substr(preg_replace('/\s+/u', ' ', $t), 0, 600);
            }

            // Lo último que escribió la clienta: para buscar ejemplos parecidos.
            $ultCliente = $msjs->filter(fn ($m) => $m->direccion === 'entrante')->last();
            $consulta = (string) ($ultCliente->texto ?? '');
            $ejemplos = [];
            foreach (\App\Services\Asistente\Ejemplos::parecidos($consulta, 6, $conv->id) as $e) {
                $ejemplos[] = 'Clienta: ' . mb_substr($e['cliente'], 0, 300) . "\nTienda: " . mb_substr($e['respuesta'], 0, 400);
            }

            $contenido = [];
            // La foto de la clienta, si lo último que mandó es una imagen guardada.
            if ($ultCliente && $ultCliente->tipo === 'image' && filled($ultCliente->media_ruta)) {
                $img = static::imagenBase64((string) $ultCliente->media_ruta);
                if ($img) $contenido[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $img[0], 'data' => $img[1]]];
            }

            $pedido = IaManual::ahora() . "\n\n" . static::ficha($conv)
                . "\n\nEJEMPLOS REALES DE CÓMO CONTESTA LA TIENDA (casos parecidos, solo para copiar el tono; los datos de esos ejemplos NO son de esta clienta):\n"
                . ($ejemplos ? implode("\n---\n", $ejemplos) : '(no hay)')
                . "\n\nCONVERSACIÓN (lo más nuevo al final):\n" . implode("\n", $lineas)
                . "\n\nEscribe SOLO el siguiente mensaje de la TIENDA para la clienta. Nada más.";
            $contenido[] = ['type' => 'text', 'text' => $pedido];

            $r = Http::withHeaders([
                'x-api-key'         => (string) env('ANTHROPIC_API_KEY'),
                'anthropic-version' => '2023-06-01',
            ])->timeout(40)->post('https://api.anthropic.com/v1/messages', [
                'model'      => static::modelo(),
                'max_tokens' => 350,
                'system'     => [
                    // Las reglas y el catálogo casi no cambian: se guardan en caché
                    // del lado de Anthropic y salen mucho más baratos.
                    ['type' => 'text', 'text' => static::reglas() . "\n\n" . IaManual::texto() . "\n\n" . static::guion() . "\n\n" . static::catalogo(), 'cache_control' => ['type' => 'ephemeral']],
                ],
                'messages'   => [['role' => 'user', 'content' => $contenido]],
            ]);

            if (! $r->successful()) {
                Log::warning('IA sugerencia: ' . mb_substr($r->body(), 0, 300));
                return null;
            }

            $txt = trim((string) collect($r->json('content', []))->where('type', 'text')->pluck('text')->implode("\n"));
            $txt = trim(preg_replace('/^(TIENDA|Tienda)\s*:\s*/u', '', $txt));
            if ($txt === '') return null;

            static::sumar('ia:stats:generadas');
            return $txt;
        } catch (\Throwable $e) {
            Log::warning('IA sugerencia: ' . $e->getMessage());
            return null;
        }
    }

    /** Las reglas de la tienda (lo que la IA no puede romper). */
    private static function reglas(): string
    {
        $envio = number_format((float) \App\Models\Setting::envio(), 2);
        $pesos = [];
        foreach ((array) config('tallas_peso', []) as $t => $r) $pesos[] = $t . ': ' . $r;

        return implode("\n", [
            'Eres quien atiende el WhatsApp de Baby-Confort, una tienda en El Salvador que vende pañales Aiwibi (de Australia): de cinta (de pegar a los lados) y de calzoncito (tipo pants). Escribes como la tienda: amable, de "usted", corto (1 a 3 oraciones), con 1 o 2 emojis como 😊, sin listas largas.',
            '',
            'REGLAS QUE NUNCA SE ROMPEN:',
            '- Usa SOLO los productos, tallas, unidades y precios del CATÁLOGO de abajo. Si algo no está, di que en este momento no lo tenemos. Nunca inventes precios, promociones ni productos.',
            '- La talla va por PESO, no por edad. RN hasta unas 9 libras. ' . implode(' · ', $pesos) . '. Alias: G = L, XG = XL, XXG = XXL, XXXG = XXXL, P = S; números de otras marcas: 1 = RN, 2 = S, 3 = M, 4 = L, 5 = XL, 6 = XXL, 7 = XXXL.',
            '- Si no sabes la talla, pregunta el peso del bebé (o la talla que usa ahora).',
            '- La talla RN viene SOLO en cinta: el calzoncito no se fabrica para recién nacido porque roza el ombligo mientras sana el cordón. Si pesa 9 libras o más, ofrece la S en calzoncito.',
            '- Las tallas de niño (4 a 7 años, 8 a 14 años) vienen solo en calzoncito.',
            '- Envío: $' . $envio . ' a todo el país (lleve lo que lleve), llega en 24 horas hábiles con Express El Salvador. Para dar el costo del envío, primero pregunta: "Para cotizarle el costo del envío, ¿de qué municipio nos escribe?". En San Miguel la entrega la hace la tienda: pregunta la colonia.',
            '- NUNCA ofrezcas envío gratis, rebajas, descuentos ni precios especiales. Si los piden, di que lo consultas.',
            '- Se paga al recibir (efectivo) o por transferencia.',
            '- La tienda está en San Miguel, plaza Concepción.',
            '- Si la clienta ya eligió, pide su nombre, municipio y dirección para preparar el pedido.',
            '- Si mandó una foto de un paquete de otra marca, di qué talla nuestra le corresponde por el peso que dice el paquete.',
            '- No prometas fechas exactas de entrega ni hables de pedidos ya hechos: eso lo revisa la tienda.',
            '- Responde solo con el texto del mensaje, sin comillas ni explicaciones.',
            '',
            'NUNCA INVENTES DATOS:',
            '- Nombre, dirección, municipio, teléfono, peso, talla, cantidad, total o fecha: solo si están en la FICHA DE LA CLIENTA o la clienta los escribió en el chat. Si falta uno, pregúntalo; no lo supongas.',
            '- Precios y existencias: solo del CATÁLOGO DE HOY. Si una presentación no aparece ahí, no la ofrezcas.',
            '- El total = precio × cantidad + envío. Si no tienes los tres datos seguros, no des un total: pregunta lo que falta.',
            '- Si no sabes algo (un pedido anterior, un pago, cuándo llega, si ya se mandó), di que lo revisas y le confirmas. No adivines.',
        ]);
    }

    /** El guion del asistente automático: los pasos en orden y sus frases. */
    private static function guion(): string
    {
        return implode("\n", [
            'EL GUION DE LA TIENDA (el mismo que sigue el asistente automático). Sigue este orden y usa estas frases; continúa desde el paso donde va la clienta, sin repetir lo que ya se preguntó o se mandó:',
            '1. Talla o peso. Si no se sabe: "¿Para qué talla o peso necesita la información? 😊" (si son libras o kilos no está claro: "¿Son libras o kilos?").',
            '2. Tipo. Si no se sabe: "¿En cuál necesita la información: en cinta (de pegar a los lados) o en calzoncito? 😊"',
            '3. Opciones. Se le mandan las tarjetas (foto + precio) de las presentaciones de esa talla y ese tipo. Esas tarjetas las manda la tienda con un botón: tú NO las escribas. Si ya se mandaron, ayúdale a elegir (explica la diferencia entre ellas) o pregunta cuál le gustó.',
            '4. Municipio. Cuando eligió: "📦 Para cotizarle el costo del envío, ¿nos podría comentar de qué municipio nos escribe? 😊". Si es San Miguel: "¿De qué colonia nos escribe, para confirmarle el costo del envío? 🚚".',
            '5. Total y envío: el precio de lo que eligió más el envío.',
            '6. Datos: "¿Cuántos paquetes le enviamos? 😊" (si falta), y luego nombre completo y dirección exacta (colonia, calle o pasaje, número de casa y un punto de referencia). Pide solo lo que falta.',
            '7. La orden de envío la arma la tienda con un botón: tú NO la escribas. Si ya se mandó, lo siguiente es "¿Toda la información es correcta? 🙏".',
        ]);
    }

    /**
     * Lo que el asistente ya sabe de esta clienta (la ficha) y en qué paso va.
     * Va con cada sugerencia, para que la IA no pregunte lo que ya se sabe ni
     * invente lo que no.
     */
    private static function ficha(WaConversacion $conv): string
    {
        $l = [];
        try {
            $f = \App\Models\AsistenteFicha::de($conv);
            if ($f) {
                $l[] = 'Asistente automático: ' . $f->estadoLegible() . ($f->estado === 'wil' && $f->motivo ? ' (motivo: ' . $f->motivo . ')' : '');
                $paso = (string) ($f->dato('dpaso') ?: $f->paso);
                if ($paso !== '') $l[] = 'Paso donde quedó: ' . $paso;

                $tallas = array_filter((array) $f->dato('tallas', []));
                if ($tallas) $l[] = 'Talla: ' . implode(', ', $tallas);
                if ($p = $f->dato('peso_lb')) $l[] = 'Peso del bebé: ' . $p . ' lb';
                if ($e = $f->dato('edad_meses')) $l[] = 'Edad: ' . $e . ' meses';
                if (($t = $f->dato('tipo')) && $t !== 'ambos') $l[] = 'Tipo: ' . $t;

                $vistas = array_column((array) $f->dato('fotos_enviadas', []), 'id');
                if ($vistas) $l[] = 'Tarjetas ya mandadas: ' . static::nombres($vistas);

                $car = [];
                foreach ((array) $f->dato('carrito', []) as $c) {
                    $n = (int) ($c['cant'] ?? $c['cantidad'] ?? 0);
                    $car[] = ($n ? $n . ' × ' : '(cantidad sin decir) ') . static::nombres([(string) ($c['id'] ?? '')]);
                }
                if ($car) $l[] = 'Eligió: ' . implode('; ', $car);

                foreach (['municipio' => 'Municipio', 'departamento' => 'Departamento', 'colonia' => 'Colonia', 'nombre' => 'Nombre', 'direccion' => 'Dirección', 'telefono' => 'Teléfono'] as $k => $et) {
                    $v = $f->dato($k);
                    if (is_scalar($v) && trim((string) $v) !== '') $l[] = $et . ': ' . trim((string) $v);
                }
                if ($f->dato('envio') !== null && $f->dato('envio_dicho')) $l[] = 'Ya se le dijo el envío: $' . number_format((float) $f->dato('envio'), 2);
            }
            $etq = $conv->etiquetas ?? null;
            if ($etq && method_exists($etq, 'pluck')) {
                $n = $etq->pluck('nombre')->filter()->implode(', ');
                if ($n !== '') $l[] = 'Etiquetas del chat: ' . $n;
            }
        } catch (\Throwable $e) {
        }

        return "FICHA DE LA CLIENTA (lo que ya se sabe; lo que no aparece aquí NO se sabe):\n"
            . ($l ? '- ' . implode("\n- ", $l) : '(nada todavía)');
    }

    /** "Comfy talla M ($17.00)" de una lista de ids de presentaciones. */
    private static function nombres(array $ids): string
    {
        $ids = array_values(array_filter(array_map('strval', $ids)));
        if (! $ids) return '';
        $out = [];
        foreach (ProductSize::with('product')->whereIn('id', $ids)->get() as $s) {
            $out[] = trim(preg_replace('/\s*\(.*$/u', '', (string) ($s->product->name ?? ''))) . ' talla ' . trim((string) $s->size) . ' ($' . number_format((float) $s->price, 2) . ')';
        }
        return $out ? implode(', ', $out) : '(no se reconoce)';
    }

    /** El catálogo de hoy: lo que hay, con precio y unidades. */
    private static function catalogo(): string
    {
        $l = [];
        try {
            $filas = ProductSize::with('product')->where('price', '>', 0)->where('quantity', '>', 0)
                ->whereHas('product', fn ($q) => $q->where('active', true))->get()
                ->sortBy(fn ($s) => [(string) $s->size, $s->product->orden ?? 0]);
            foreach ($filas as $s) {
                $nom = trim(preg_replace('/\s*\(.*$/u', '', (string) $s->product->name));
                $tipo = preg_match('/calzon|pants|calzoncito/iu', (string) $s->product->name) ? 'calzoncito' : 'cinta';
                $l[] = '- Talla ' . trim((string) $s->size) . ' · ' . $nom . ' (' . $tipo . ')'
                    . ((int) $s->unidades ? ' · ' . (int) $s->unidades . ' unidades' : '')
                    . ' · $' . number_format((float) $s->price, 2)
                    . ($s->combo_qty > 0 && $s->combo_price > 0 ? ' · oferta ' . (int) $s->combo_qty . ' por $' . number_format((float) $s->combo_price, 2) : '');
            }
        } catch (\Throwable $e) {
        }
        return "CATÁLOGO DE HOY (con existencia):\n" . ($l ? implode("\n", $l) : '(no se pudo leer)');
    }

    /** [tipo, base64] de una imagen guardada en el sitio (JPG, PNG, WEBP o GIF). */
    private static function imagenBase64(string $ruta): ?array
    {
        try {
            $local = str_starts_with($ruta, 'http') ? null : storage_path('app/public/' . ltrim(preg_replace('#^/?storage/#', '', $ruta), '/'));
            if (! $local || ! is_file($local) || filesize($local) > 4 * 1024 * 1024) return null;
            $tipo = mime_content_type($local) ?: '';
            if (! in_array($tipo, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) return null;
            return [$tipo, base64_encode((string) file_get_contents($local))];
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ── Los interruptores ────────────────────────────────────────────────

    /** El general, por usuario. */
    public static function generalEncendido(?int $uid): bool
    {
        return $uid ? (bool) Cache::get('ia:sug:on:' . $uid, false) : false;
    }

    public static function ponerGeneral(?int $uid, bool $on): void
    {
        if ($uid) Cache::forever('ia:sug:on:' . $uid, $on);
    }

    /** Por chat: auto (sigue al general) · si (siempre) · no (nunca). */
    public static function modoChat(int $convId): string
    {
        $m = (string) Cache::get('ia:sug:chat:' . $convId, 'auto');
        return in_array($m, ['auto', 'si', 'no'], true) ? $m : 'auto';
    }

    public static function ponerModoChat(int $convId, string $modo): void
    {
        in_array($modo, ['si', 'no'], true) ? Cache::forever('ia:sug:chat:' . $convId, $modo) : Cache::forget('ia:sug:chat:' . $convId);
    }

    /** Al enviar: ¿salió igual, corregida o reemplazada? (para medir si acierta) */
    public static function anotarEnvio(?string $sugerida, string $enviado): void
    {
        if (! $sugerida) return;
        $a = mb_strtolower(trim($sugerida)); $b = mb_strtolower(trim($enviado));
        similar_text($a, $b, $pct);
        static::sumar($a === $b ? 'ia:stats:igual' : ($pct >= 60 ? 'ia:stats:corregida' : 'ia:stats:reemplazada'));
    }

    private static function sumar(string $k): void
    {
        try { Cache::add($k, 0, now()->addYears(5)); Cache::increment($k); } catch (\Throwable $e) {}
    }

    public static function estadisticas(): array
    {
        return [
            'generadas'   => (int) Cache::get('ia:stats:generadas', 0),
            'igual'       => (int) Cache::get('ia:stats:igual', 0),
            'corregida'   => (int) Cache::get('ia:stats:corregida', 0),
            'reemplazada' => (int) Cache::get('ia:stats:reemplazada', 0),
        ];
    }
}
