<?php

namespace App\Services;

use App\Models\Product;

/**
 * 📘 El manual del negocio para la IA: cómo funciona Baby-Confort.
 *
 * Se arma con lo que YA está escrito en el sistema (las respuestas del
 * asistente en config/asistente.php, los textos de día y noche, la tabla de
 * tallas, las descripciones de los productos) más lo que se aprendió leyendo
 * los chats reales (cómo se entrega, cómo se paga, qué hacer en cada caso).
 *
 * Así la IA de sugerencias, la de urgencias y la de órdenes saben lo mismo que
 * sabe quien atiende. Si cambia algo del negocio, se cambia en config o acá,
 * y las tres se enteran.
 *
 * texto(): lo que casi no cambia (va en la caché de Anthropic: sale barato).
 * ahora(): lo que depende de la hora (la entrega de hoy): va aparte.
 */
class IaManual
{
    public static function texto(): string
    {
        $envio = number_format((float) \App\Models\Setting::envio(), 2);
        $tiempo = trim((string) \App\Models\Setting::get('envio_tiempo', '24 horas hábiles')) ?: '24 horas hábiles';
        $txt = (array) config('asistente.textos', []);
        $dn = (array) config('asistente.dia_noche', []);

        $l = [
            'MANUAL DEL NEGOCIO (cómo funciona Baby-Confort):',
            '',
            '## La tienda',
            '- Baby-Confort vende pañales Aiwibi (marca de Australia, vienen por barco) por WhatsApp a todo El Salvador. Tienda física en San Miguel, plaza Concepción (a dos cuadras de Sertracen).',
            '- Muchas clientas les dicen "pampers" a todos los pañales: cuando piden "pampers" se refieren a nuestros pañales Aiwibi.',
            '- Certificación Dermatest de Alemania (calidad y compatibilidad con la piel). Son transpirables (no son calurosos).',
            '',
            '## Tipos de pañal',
            '- Cinta: se pega a los lados. ' . (string) ($txt['diferencia'] ?? ''),
            '- Calzoncito (tipo pants): se sube como ropa interior.',
            '- Día: ' . (string) ($dn['dia'] ?? 'más ligero, para cambios frecuentes') . '.',
            '- Noche: ' . (string) ($dn['noche'] ?? 'más grueso y absorbente') . '. También se pueden usar de día.',
            '- Jumbo: el paquete grande de cinta, trae más unidades y sale más barato por pañal.',
            '- Tallas de niño (4 a 7 años, 8 a 14 años): solo calzoncito.',
            '- RN (recién nacido): solo cinta. El calzoncito no se fabrica en RN porque roza el ombligo mientras sana el cordón; con 9 libras o más ya le queda la S, que sí viene en calzoncito.',
            '',
            '## Tallas por peso',
            static::tallas(),
            '',
            '## Envío y entrega',
            '- Envío a todo el país: $' . $envio . ' (lleve lo que lleve), con Express El Salvador. Llega en ' . $tiempo . ' (días hábiles).',
            '- Corte: los pedidos salen a las 2:00 p.m. Antes de esa hora se envía hoy y llega mañana; después, sale mañana. El domingo no se envía ni se entrega; lo que sale el sábado llega el lunes. En asuetos no hay entregas.',
            '- San Miguel: la entrega la hace la tienda; el costo depende de la colonia (se le pregunta la colonia y se le confirma).',
            '- Si no puede recibir en su casa, puede retirar en una sucursal de Express ("cliente pasa recogiendo en la sucursal ___" en la dirección).',
            '- No se prometen horas exactas de entrega. Si pregunta por un pedido que no le ha llegado, se le dice que se revisa y se le confirma.',
            '- Cuando el pedido sale, la clienta recibe el enlace de rastreo (baby-confort.shop/rastreo).',
            '',
            '## Pago',
            '- Al recibir (efectivo, al repartidor) o por transferencia. Si paga por transferencia, el número de cuenta lo pasa la tienda (tú no lo escribas) y el paquete va sin cobro.',
            '- Si mandó la captura del pago, se le agradece y se le confirma que se revisa.',
            '',
            '## Cómo se hace un pedido',
            '1. Talla o peso → 2. cinta o calzoncito → 3. se le mandan las tarjetas de cada presentación (foto, unidades y precio) → 4. elige → 5. municipio (para el envío) → 6. cuántos paquetes, nombre completo y dirección exacta → 7. la tienda le manda la ORDEN DE ENVÍO → 8. la clienta confirma que está correcta → sale el paquete.',
            '- La orden de envío tiene: nombre completo, teléfono, municipio (con departamento), dirección exacta, productos con precio, costo de envío y total a pagar.',
            '',
            '## Casos de todos los días',
            '- Agotado: "Vienen desde Australia por barco 🚢 y ya están en camino. Apenas entren le avisamos por aquí 😊". No des fechas de llegada.',
            '- Toallitas húmedas: casi siempre agotadas; solo ofrécelas si aparecen en el catálogo de hoy.',
            '- Cambio de talla o devolución, reclamos, mayoreo o reventa, rebajas o envío gratis, salud del bebé (rozaduras, alergias): no se resuelven solos; di que lo consultas y la tienda le responde.',
            '- Cliente que repite ("lo mismo de siempre"): se le confirma qué llevó la vez pasada antes de armar la orden.',
            '- Cambios en la orden (otra dirección, otro número de casa): se corrigen en la orden y se le vuelve a confirmar.',
        ];

        // Las preguntas frecuentes, con la respuesta que ya usa el asistente.
        $faq = [];
        foreach ((array) config('asistente.respuestas', []) as $r) {
            $t = (string) ($r['texto'] ?? '');
            if ($t === '' || str_contains($t, '{promos}')) continue;
            $t = str_replace(['{envio}', '{entrega}'], [$envio, $tiempo], $t);
            $p = implode(', ', array_slice((array) ($r['palabras'] ?? []), 0, 4));
            $faq[] = '- Si pregunta (' . $p . '…): ' . preg_replace('/\s+/u', ' ', $t);
        }
        if ($faq) {
            $l[] = '';
            $l[] = '## Respuestas que ya usa la tienda (úsalas tal cual)';
            array_push($l, ...$faq);
        }

        $prod = static::productos();
        if ($prod !== '') {
            $l[] = '';
            $l[] = '## Las presentaciones (qué es cada una)';
            $l[] = $prod;
        }

        return implode("\n", $l);
    }

    /** Lo que depende de la hora: qué decir hoy sobre la entrega. */
    public static function ahora(): string
    {
        try {
            $a = now('America/El_Salvador');
        } catch (\Throwable $e) {
            return '';
        }
        $t = (array) config('asistente.entrega_textos', []);
        $corte = (int) config('asistente.entrega_corte_hora', 14);
        $dia = (int) $a->dayOfWeek;
        $temprano = (int) $a->hour < $corte;
        $txt = match (true) {
            $dia === 0              => $t['domingo'] ?? '',
            $dia === 6              => $temprano ? ($t['sabado_temprano'] ?? '') : ($t['sabado_tarde'] ?? ''),
            $dia === 5 && ! $temprano => $t['viernes_tarde'] ?? '',
            default                 => $temprano ? ($t['temprano'] ?? '') : ($t['tarde'] ?? ''),
        };
        $dias = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
        return 'AHORA: ' . $dias[$dia] . ' ' . $a->format('d/m H:i') . ' (El Salvador).'
            . ((string) $txt !== '' ? ' Si pregunta cuándo le llega, lo que corresponde hoy: "' . $txt . '"' : '');
    }

    private static function tallas(): string
    {
        $l = [];
        foreach ((array) config('tallas_peso', []) as $t => $r) $l[] = '- ' . $t . ': ' . $r;
        if (! $l) {
            $l = ['- RN: hasta unas 9-10 lb', '- S: 9–18 lb', '- M: 13–24 lb', '- L: 20–31 lb', '- XL: 26–37 lb', '- XXL: 33–46 lb', '- XXXL: 39–55 lb'];
        }
        $l[] = '- Alias: G = L, XG = XL, XXG = XXL, P = S. Números de otras marcas: 1 = RN, 2 = S, 3 = M, 4 = L, 5 = XL, 6 = XXL, 7 = XXXL.';
        foreach ((array) config('asistente.tallas_por_edad', []) as $e) {
            if (is_array($e) && count($e) >= 3) $l[] = '- Por edad (si no sabe el peso), de ' . $e[0] . ' a ' . $e[1] . ' meses: ' . str_replace('*', '', (string) $e[2]);
        }
        return implode("\n", $l);
    }

    private static function productos(): string
    {
        try {
            $l = [];
            foreach (Product::where('active', true)->orderBy('orden')->get(['name', 'description']) as $p) {
                $d = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $p->description)));
                $l[] = '- ' . trim((string) $p->name) . ($d !== '' ? ': ' . mb_substr($d, 0, 220) : '');
            }
            return implode("\n", $l);
        } catch (\Throwable $e) {
            return '';
        }
    }
}
