<?php

namespace App\Services\Asistente;

use App\Models\ProductSize;
use App\Models\WaMensaje;
use App\Services\Etiquetado;
use App\Services\Municipios;

/**
 * El diagrama de Wil (Lucidchart), tal cual: un if y un else por paso.
 *
 *   talla     ¿Dijo talla o peso?            NO → pedir talla o peso
 *             ¿Hay esa talla?                NO → pedir el peso (si falta) y sugerir la que hay
 *                                                  ¿Acepta?  NO → agradecer y avisar cuando entre
 *   opciones  Mandar las presentaciones (fotos)
 *             ¿Tiene dudas?                  SÍ → explicar el propósito de cada una
 *             Elige una presentación
 *   municipio "Tenemos cobertura nacional… ¿desde cuál municipio nos escribe?"
 *             ¿San Miguel?                   SÍ → preguntar la colonia y pasarle el chat a Wil
 *   envio     "El envío… vale $2.50 ¿le parece bien?"   NO → no hacer nada
 *   datos     cuántos paquetes, nombre y dirección → la orden de envío
 *   orden     "¿Toda la información es correcta?"      SÍ → listo (a Pedidos)
 *
 * Fuera del diagrama: fotos, audios, rebajas, reclamos, etc. se le pasan a Wil
 * (las mismas reglas de siempre). Las preguntas sueltas se contestan con los
 * textos de config/asistente.php y nada más.
 */
trait GuionDiagrama
{
    /**
     * El cliente respondió citando un mensaje NUESTRO que no está en el mapa de
     * tarjetas del asistente: una tarjeta del catálogo mandada a mano ("*Calzoncito
     * de día.* … *Talla:* L"), el video o las fotos de cómo queda ("Así quedan
     * puestos los *Magic*"). Se reconoce el producto por el nombre escrito y la
     * talla por "Talla X" (o la que está viendo). null si no se reconoce.
     */
    private function dgPresentacionCitada(string $waId): ?string
    {
        try {
            $q = \App\Models\WaMensaje::where('conversacion_id', $this->conv->id)->where('wa_message_id', $waId)->first();
            if (! $q || $q->direccion !== 'saliente' || trim((string) $q->texto) === '') return null;
            $t = (string) $q->texto;
            $nt = Entender::normalizar($t);

            $talla = null;
            $raw = str_replace('*', '', $t);
            // "Talla: L" (catálogo del panel) o "Talla L (20–31 lb)" (tarjeta del asistente).
            if (preg_match('/Talla:\s*([^\n(]+)/iu', $raw, $mt)
                || preg_match('/\bTalla\s+(RN|S|M|L|XL|XXL|XXXL|\d+\s*a\s*\d+\s*años)\b/iu', $raw, $mt)) {
                $talla = mb_strtoupper(trim($mt[1]));
            }
            if (! $talla) $talla = mb_strtoupper((string) (((array) $this->f->dato('tallas', []))[0] ?? ''));
            if ($talla === '') return null;

            $mejor = null; $largo = 0;
            foreach (ProductSize::with('product')->get() as $s) {
                if (! $s->product || mb_strtoupper(trim((string) $s->size)) !== $talla) continue;
                $nom = Entender::normalizar(preg_replace('/\s*\(.*$/u', '', (string) $s->product->name));
                if ($nom !== '' && str_contains($nt, $nom) && mb_strlen($nom) > $largo) { $mejor = $s; $largo = mb_strlen($nom); }
            }
            return $mejor ? (string) $mejor->id : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function correrConDiagrama($mensajes, array $turnos): void
    {
        $textos = [];
        $boton  = null;

        foreach ($mensajes as $m) {
            $this->f->ultimo_mensaje_id = $m->id;
            $t = $this->textoParaEjemplos($m);
            // Clienta NUEVA que en el primer envío manda también una foto o un
            // video (del anuncio, de su paquete): antes se callaba y se lo
            // pasaba a Wil sin saludar. Ahora se le saluda con la tabla de
            // tallas y se le contesta lo que escribió; la foto la ves en el chat.
            if ($this->paraWil && ! $this->f->dato('turnos') && ! $this->f->dato('tallas_vistas')
                && in_array((string) $m->tipo, ['image', 'video'], true)) {
                $this->paraWil = null;
                $this->f->poner('foto_al_inicio', true);
                continue;
            }
            if ($this->paraWil) break;
            if ($b = $this->botones[$m->id] ?? null) $boton = $b;
            if ($t !== null && $t !== '') $textos[] = $t;
            if ($m->responde_a) {
                // La tarjeta la mandó el asistente: ya se sabe cuál es. Si no
                // (la mandaste vos desde el catálogo, o es el video / las fotos
                // de cómo queda), se lee del texto del mensaje citado.
                $sid = ((array) $this->f->dato('tarjetas', []))[$m->responde_a] ?? $this->dgPresentacionCitada((string) $m->responde_a);
                if ($sid) $this->f->poner('citada', (string) $sid);
            }
        }

        // Solo mandó la foto (sin texto) al empezar: igual se le saluda.
        if (! $this->paraWil && ! $textos && ! $boton && $this->f->dato('foto_al_inicio') && ! $this->f->dato('turnos')) {
            $textos[] = 'Hola';
        }

        if (! $this->paraWil && count($turnos) >= (int) config('asistente.max_turnos_hora', 40)) {
            $this->paraWil = 'demasiados mensajes seguidos';
        }
        if ($this->paraWil) {
            $this->pasarAWil($this->paraWil, ! $this->wilEnSilencio);
            return;
        }
        if (! $textos && ! $boton) { $this->f->save(); return; }

        $primero = ! $this->f->dato('turnos');
        $turnos[] = now()->timestamp;
        $this->f->poner('turnos', $turnos);

        // Dijo que quiere comprar ("¿me podría mandar 2 paquetes…?"): a la
        // pestaña Pedidos desde ya, aunque lo siga atendiendo el asistente.
        if (! $this->f->dato('en_pedidos')) {
            foreach ($textos as $t) {
                if (\App\Services\Etiquetado::quierePedir($t) || \App\Services\Etiquetado::afirmaTrasEnvio($this->conv, $t)) {
                    $this->f->poner('en_pedidos', true);
                    $this->dgAPedidos();
                    break;
                }
            }
        }

        $this->dg(implode("\n", $textos), $boton, $primero);
        $this->f->save();
    }

    private function dg(string $texto, ?string $boton, bool $primero): void
    {
        $f = $this->f;
        $this->dgTextoIa = $texto;
        $paso = (string) ($f->dato('dpaso') ?: 'talla');
        $n = Entender::normalizar($texto);
        $hola = $primero ? '¡Hola! 😊 ' : '';
        // La edad queda anotada ("pesa 20 kilos y tiene 6 años"): sirve para
        // sumar la talla de niño a las opciones (ver dgTallasPorPeso).
        try { if (($em = $this->dgEdadEnMeses($n)) !== null && $em >= 12) $f->poner('edad_meses', $em); } catch (\Throwable $e) {}

        // Solo un enlace de otro sitio ("https://cashapp-megaprizes.com/…"): es
        // spam. No se contesta nada.
        if (preg_match('/^\s*https?:\/\/\S+\s*$/iu', $texto) && ! preg_match('/baby-?confort/i', $texto)) return;
        // Cadena de estafa con enlace ("me regalaron 60GB de datos, pruébalo
        // tú también https://…"): no se contesta.
        if (preg_match('/https?:\/\/\S+/iu', $texto) && ! preg_match('/baby-?confort|facebook\.com|fb\.(me|com)|instagram\.com|wa\.me|maps\.(google|app)|goo\.gl/i', $texto)
            && preg_match('/\b(regalaron|regalan|gratis|premio|ganaste|gana|pruebalo|reclama|datos moviles|\d+\s?gb)\b/', $n)) return;

        // Cadena reenviada sin enlace ("Presidente Nayib Bukele: Regalo Navideño
        // de $100 para todos…"): se le contestaba la forma de pago. Nada.
        if (count(explode(" ", $n)) >= 25 && preg_match('/\b(bukele|presidente|gobierno|regalo navideno|bono|subsidio|para todos los salvadorenos|comparte|compartelo|reenvia|reenvialo|cadena|anuncio oficial)\b/', $n)
            && ! preg_match('/\b(talla|panal|panales|pampers?|libras|kilos|calzoncito)\b/', $n)) return;

        // Contesta la cintura ("mide 80 cm", "88 centímetros") cuando le quedaban
        // las dos tallas especiales: se le dice cuál, sin elegirla por él.
        if (in_array($paso, ['talla', 'peso', 'opciones', 'sugerencia'], true)
            && (preg_match('/\b(\d{2,3})\s*(cm|cms|centimetros?|centimetro)\b/', $n, $mc)
                && ($f->dato('pide_cintura') || (preg_match('/\b(cintura|mide|cadera)\b/', $n) && (int) $mc[1] >= 70))
            || ($f->dato('pide_cintura') && preg_match('/^\D{0,25}\b(\d{2,3})\b\D{0,15}$/', $n, $mc) && (int) $mc[1] >= 55 && (int) $mc[1] <= 120
                && ! preg_match('/\b(libras?|lbs?|lb|kilos?|kg|anos|meses|paquetes?|dolares)\b/', $n)))) {
            $f->quitar('pide_cintura');
            $cm = (int) $mc[1];
            $cabe = [];
            foreach ((array) config('asistente.cintura_cm', []) as $t => [$a1, $b1]) {
                if ($cm >= $a1 && $cm <= $b1) $cabe[] = $t;
            }
            $f->quitar('citada');
            // En el límite entre dos (50, 53, 56…) se toma la más grande (le dura más).
            $aprox = in_array($cabe ? $cabe[0] : '', (array) config('asistente.cintura_aprox', []), true) ? ' aproximadamente' : '';
            $sigue = in_array($paso, ['talla', 'peso'], true) ? "\n\nSi me dice cuánto pesa, se lo confirmo 😊" : '';
            $esp = array_values(array_filter($cabe, fn ($t) => preg_match('/^(4|8)\s*A/u', $t)));
            if (count($esp) >= 2) {
                $this->dgDecir('Con ' . $cm . ' cm de cintura le quedan las dos 😊 La *' . $this->bonita(end($esp)) . '* le dura más tiempo; la *' . $this->bonita($esp[0]) . '* le queda más ajustada.', $paso === 'opciones' ? 'opciones' : $paso);
                return;
            }
            if ($cabe) {
                $this->dgDecir('Con ' . $cm . ' cm de cintura le queda' . $aprox . ' la talla *' . $this->bonita(end($cabe)) . '* 😊' . $sigue, $paso);
                return;
            }
            $this->pasarAWil('dio la cintura (' . $cm . ' cm) y no entra en ninguna talla', false);
            return;
        }

        if ($paso === 'opciones' && ! str_contains($n, 'envio') && $this->dgUnaSolaInfo($texto)) return;

        // Contesta al recordatorio ("¿Le quedó alguna duda?") con una despedida o
        // "la otra semana le hago el pedido": no se le vuelve a saludar ni a
        // preguntar la talla (antes: "¡Hola! ¿Para qué talla o peso…?").
        if (! str_contains($texto, '?') && $this->dgDespide($n)) {
            try {
                $ult = WaMensaje::where('conversacion_id', $this->conv->id)->where('direccion', 'saliente')->latest('id')->value('texto');
                if (trim((string) $ult) === \App\Services\Seguimiento::TEXTO) return;
            } catch (\Throwable $e) {
            }
        }

        // "Recibido, no lo esperaba tan rápido, muchísimas gracias", "ya me
        // llegó, gracias": agradece una entrega. No se le saluda ni se le
        // pregunta la talla; lo ves vos.
        if (preg_match('/\b(recibido|ya (lo |los )?recibi|ya (me )?llego|ya (me )?llegaron|me llegaron|ya los tengo|llego bien|llegaron bien|excelente servicio|muy buen servicio|gracias por el envio|no lo esperaba tan rapido|que rapido)\b/', $n)
            && ! str_contains($texto, '?') && ! preg_match('/\b(quiero|otro|otra|mas|necesito|talla|precio)\b/', $n)) {
            $this->pasarAWil('agradece la entrega', false);
            return;
        }

        // "Soy de El Salvador" (contestando la bienvenida): antes se quedaba
        // callado. Se le confirma el envío y se le pide la talla.
        if (in_array($paso, ['talla', 'peso'], true)
            && preg_match('/^\s*(hola\s+)?(yo\s+)?(soy|somos|estoy|estamos|escribo|le escribo)\s+(de|desde|en)\s+(el\s+)?salvador\s*$/', $n)) {
            $this->dgDecir('¡Qué bien! 😊 Hacemos envíos a todo El Salvador 🚚 ¿Para qué talla o peso necesita la información?', 'talla');
            return;
        }

        // "¿Y cuál le sigue a la de recién nacido?", "¿qué talla sigue después
        // de la M?": la talla siguiente (no es que eligió la RN).
        if (preg_match('/\b(cual|que talla|que)\s+(le\s+)?sigue\b|\b(la|que)\s+(talla\s+)?siguiente\b|\bdespues\s+de\s+(la\s+)?(talla\s+)?(rn|recien nacid\w*|s|m|l|xl|xxl)\b/', $n)
            && ($this->dgTallas($texto) || preg_match('/\btallas?\b/', $n))) {
            $base = ($this->dgTallas($texto)[0] ?? null) ?: (((array) $f->dato('tallas', []))[0] ?? null);
            $orden = array_map('mb_strtoupper', (array) config('asistente.tallas', []));
            $i = $base !== null ? array_search(mb_strtoupper((string) $base), $orden, true) : false;
            if ($i !== false && isset($orden[$i + 1])) {
                $sig = $orden[$i + 1];
                $f->poner('dpaso', 'talla');
                $f->quitar('carrito', 'elegido');
                $this->dgConTalla($sig, $hola . 'Después de la *' . $this->bonita((string) $base) . '* sigue la talla *' . $this->bonita($sig) . "* 👇\n\n");
                return;
            }
        }

        // "Y otro de talla M", "otro más", "también uno de…" cuando ya eligió
        // algo: un pedido de varios productos lo armás vos.
        if ((array) $f->dato('carrito', []) && preg_match('/^\s*(y )?(otro|otra|uno mas|otro mas|tambien (otro|otra|uno|una)|ademas (otro|otra|uno|una))\b/', $n)) {
            $this->pasarAWil('quiere otro producto más', false);
            return;
        }

        // Pide dos o más tallas en un mismo mensaje ("M y XL", "S y M
        // precios"): mientras está viendo, se le mandan las tarjetas de cada
        // talla (con su título) y el resumen al final, agrupado por talla (Wil).
        // A mitad del pedido (ya eligió, o hay datos), lo atendés vos.
        foreach (preg_split('/\n+/', $texto) as $l) {
            $ts = array_values(array_unique($this->dgTallas($l)));
            if (count($ts) > 1) {
                if (count($ts) <= 3 && in_array($paso, ['talla', 'peso', 'opciones', 'sugerencia'], true) && ! (array) $f->dato('carrito', [])) {
                    $this->dgAnotarTipo($texto);
                    $this->dgConVariasTallas($ts, $hola);
                    return;
                }
                $this->pasarAWil('pide varias tallas en un mensaje (' . implode(', ', $ts) . ')', false);
                return;
            }
        }

        // ── ¿Quién es? Si ya compró, se cargan sus datos (no se le piden de nuevo).
        $this->dgCargarConocido();

        // Pega una orden de envío (la de un pedido anterior, con sus datos) o
        // pide "lo de siempre": es un pedido; te lo pasa a vos sin contestar,
        // y el chat va a la pestaña Pedidos.
        if (! in_array($paso, ['datos', 'telefono', 'orden'], true)) {
            if (preg_match('/orden de env[ií]o|✅\s*nombre completo|✅\s*direcci[oó]n/iu', $texto)) {
                $this->dgAPedidos();
                $this->pasarAWil('pegó una orden de envío (pedido repetido)', false);
                return;
            }
            // Solo asesora: manda sus datos (nombre, dirección) para el pedido:
            // es tuyo desde ya.
            if (static::soloAsesora() && $this->dgTraeDatos($texto)) {
                $this->dgAPedidos();
                $this->cortarAntesDeLaOrden('datos', '¡Gracias! 😊');
                return;
            }
            if (preg_match('/\b((la )?misma orden( anterior)?|(el )?mismo pedido( anterior)?|este mismo pedido|siempre (la |lo |el )?mism[oa]s?|(otro|un) paquete mas|envieme otro|me (envia|manda) otro( paquete)?|otro paquete de (pamper|panper|panal)\w* (este|el) mismo|lo que me (mandaron|enviaron) la (vez|ves) (anterior|pasada))\b/', $n)
                && ($u = $f->dato('conocido.ultima')) && $this->dgRecompra($u, $texto)) return;
            if (preg_match('/\b(l[oa]s? de siempre|el de siempre|lo de siempre|(el )?mismo pedido|pedido de siempre|similar al (pasado|anterior)|(de )?l[oa]s mism[oa]s (de|que|k)|de l[oa]s mism[oa]s( entonces)?$|otro paquete (de este|igual|de los mismos)|como la (otra|ultima) vez|lo mismo de la (otra|ultima) vez|lo que me (manda|envia|trae) siempre|la que me manda siempre|que siempre me (envian|mandan|traen)|quiero lo mismo|lo mismo( por favor| porfa)?$|igual que la (vez|ultima))\b/', $n)) {
                // Cliente activo y se sabe qué llevó: se le atiende con eso.
                if (($u = $f->dato('conocido.ultima')) && $this->dgRecompra($u, $texto)) return;
                $this->dgAPedidos();
                $this->pasarAWil('pide lo mismo de antes (recompra)', false);
                return;
            }

            // "Una talla más grande", "una talla antes", "la que sigue": desde la
            // talla que llevó la vez pasada.
            if (($u = $f->dato('conocido.ultima')) && ($nueva = $this->dgTallaRelativa($n, (string) $u['talla']))) {
                $this->dgFiltroDeLoQueLlevo($u);
                $f->poner('tallas_vistas', true);
                $this->dgConTalla($nueva, 'Con gusto 😊 Le paso la talla *' . $this->bonita($nueva) . "* 👇\n\n");
                return;
            }
        }

        // "¿Cuándo me llegaría?", "¿me lo traen mañana?", "¿a qué hora?": el
        // día y la hora los decís vos.
        if (preg_match('/\b(cuando|en que momento|que dia|para que dia|a que hora|que hora|hoy|manana|pasado manana|lunes|martes|miercoles|jueves|viernes|sabado|domingo|fin de semana)\b/', $n)
            && preg_match('/\b(llega|llegan|llegaria|llegarian|llegara|llegaran|entrega|entregan|entregar|entregarmelo|entregarmelos|enviar|enviarmelo|mandar|mandarmelo|llevar|llevan|entregaria|entregarian|entregaran|traen|traeria|traerian|traer|traerme|traermelo|traermelos|vendria|vendrian|envian|enviarian|mandan|mandarian|recibiria|recibir|dejar|pasarian|lo tendria|los tendria)\b/', $n)
            && ! preg_match('/\b(cuando (tendran|van a tener|les llega|vuelven|entran|ingresan|hay))\b/', $n)) {
            $this->dgFechaEntrega('pregunta el día u hora de entrega', $paso, $hola);
            return;
        }
        // "Para el viernes se puede", "¿para mañana?", "para el sábado me lo
        // manda": también es el día de entrega.
        if ((preg_match('/\bpara (el |este |el otro |el proximo )?(hoy|manana|pasado manana|lunes|martes|miercoles|jueves|viernes|sabado|domingo|fin de semana|otra semana|la otra semana|la proxima semana|la otra quincena|la quincena)\b/', $n)
                || preg_match('/\b(dentro de|en) (\d{1,2}|un|una|dos|tres|quince|ocho) (dias|semanas?|quincenas?)\b|\bpara (el|la) (\d{1,2}) de (diciembre|enero|este mes|la semana)\b/', $n))
            && (str_contains($texto, '?') || preg_match('/\b(se puede|puede|podria|podrian|seria|serian|me lo|me los|lo tendria|los tendria|quiero|quisiera|ocupo|necesito|lo ocupo|los ocupo|reservar|reserva|aparta|apartar|pedido|mandar|enviar|envie|mande)\b/', $n) || mb_strlen($n) <= 30)) {
            $this->dgFechaEntrega('pregunta o pide un día de entrega', $paso, $hola);
            return;
        }

        // "¿Qué horario tienen?", "¿a qué hora abren/cierran?", "¿trabajan el
        // domingo?": no hay horario fijo y puede ser alguien que está cerca
        // (Wil): te lo pasa, sin contestarle nada.
        if (preg_match('/\bhorarios?\b(?! de (la )?entrega)|\b(a que hora|que hora|hasta que hora)s? (abren|cierran|atienden|trabajan|estan|abre|cierra)\b|\b(estan|esta) (abiertos?|abierta)\b|\b(atienden|trabajan|abren) (hoy|el )?(sabado|domingo|feriado|fin de semana|hoy)\b/', $n)) {
            $this->pasarAWil('pregunta el horario (puede que esté cerca)', false);
            return;
        }

        // Lo primero que dice es que no ("no gracias", "ya no lo ocupo", "ya
        // compré"), típico al contestar el aviso de "ya llegó": no se le
        // insiste con la lista de tallas. Queda para vos, sin contestarle.
        if ($primero && ! str_contains($texto, '?') && ! $this->dgTallas($texto)
            && (Entender::siNo($texto) === false
                || preg_match('/\b(no me interesa|ya no (lo |los |las )?(necesito|ocupo|quiero|usa|usamos)|ya (compre|consegui)|no por (ahora|el momento)|despues (le )?(escribo|aviso))\b/', $n))) {
            $this->pasarAWil('dijo que no (al aviso o al empezar)', false);
            return;
        }

        // ── Una pregunta suelta con respuesta escrita por vos (config) ──────
        // Se contesta eso y nada más. El envío, las promos y "¿llega
        // mañana?" no van por acá.
        // "¿El precio es más envío o ya está incluido?", "¿con envío o qué?"
        // (7220 7609, 6314 6304): se contesta eso, no se le pide la talla.
        if (preg_match('/\b(envio (ya )?(esta |va )?incluido|incluye (el )?envio|incluido (el )?envio|ya (esta|va|viene) incluido|mas (el )?envio o|con (el )?envio o (que|no|sin)|ya con (el )?envio|ya trae (el )?envio|con todo y envio\?)\b/', $n)
            && ! $this->entregaPropia()) {
            $this->dgDecir(trim($hola . 'El precio es solo del paquete 😊 El envío va aparte: *$' . number_format((float) \App\Models\Setting::envio(), 2) . '* (lleve lo que lleve) 🚚'), $paso);
            return;
        }
        $faq = Entender::respuesta($texto, (array) config('asistente.respuestas', []));
        // "¿Cuándo tendrán?", "¿ya ingresaron?" sin decir de qué talla: se le pide la talla.
        if ($faq !== null && $this->dgEsFaqIngreso($faq) && in_array($paso, ['talla', 'peso'], true)
            && ! $this->dgTallas($texto) && ! $f->dato('sin_talla')) {
            $this->dgPedirTallaIngreso($hola);
            return;
        }
        if ($faq !== null && ! str_contains($faq, '{envio}') && ! str_contains($faq, '{promos}')
            && ! $this->dgDiceAlgoDelPaso($paso, $texto)) {
            $this->dgDecir($hola . $this->rellenar($faq), $paso);
            // "¿Solo con envío o tiene tienda física?", "¿dónde están?": después
            // de decirle dónde estamos, el municipio para cotizar el envío (Wil).
            if (str_contains($faq, 'cobertura nacional')) $this->dgPedirMunicipioSiFalta($paso);
            return;
        }

        // ── Solo asesora: "¿cuánto el envío?", "¿cuánto sería todo?" ────────
        // Lo contestás vos: a unos se les cobra envío y a otros no.
        // Cajas (venta por caja / mayoreo): precio aparte, lo hablás vos.
        if (preg_match('/\b(cajas?|por caja|fardo|fardos|al mayoreo)\b/', $n) && ! preg_match('/\bcaja (de )?(pagos|registradora)\b/', $n)) {
            $this->pasarAWil('pregunta por cajas', false);
            return;
        }

        // Para revender, mayoreo, margen de ganancia: eso lo hablás vos.
        if (preg_match('/\b(margen|ganancia|ganancias|para negocio|para mi negocio|para un negocio|revender|reventa|revendo|mayoreo|al por mayor|por mayor|distribuidor|distribuidora|distribuir|precio de mayorista|mayorista)\b/', $n)) {
            $this->pasarAWil('pregunta por precio para revender o mayoreo', false);
            return;
        }

        // Rebaja, envío gratis, descuento: no se contesta, lo decidís vos.
        if (preg_match('/\b(gratis|gratuito|gratuita|gratuitos|grates|regalado|regala el envio|envio incluido|incluye el envio|incluido el envio|no cobran (el )?envio|descuento|descuentito|rebaja|rebajita|mas barato|mas baratos|precio especial|me lo deja|me los deja|me hace precio|me hace un precio|sin costo de envio|sin envio)\b/', $n)) {
            $this->pasarAWil('pide rebaja o envío gratis', false);
            return;
        }

        // Etapa 1 del envío: con el cliente NUEVO esto sí se contesta (abajo:
        // primero el municipio, después la leyenda). Al antiguo, como siempre.
        // El envío es $2.50 para todos (Wil): al cliente antiguo también se le
        // contesta la leyenda (antes "¿costo por envío a Santa Tecla?" se
        // quedaba esperando). Solo el TOTAL ("¿cuánto sería todo?") lo ves vos.
        if (static::soloAsesora() && ! $this->envioParaNuevo()) {
            if ($this->dgPideTotal($n)) {
                $this->pasarAWil('pregunta por el envío o el total', false);
                return;
            }
        }

        // ── "¿Cuánto sería ya con el envío?": el total ─────────────────────
        if ($this->dgPideTotal($n) &&! in_array($paso, ['datos', 'telefono', 'orden', 'colonia'], true)) {
            if (! $f->dato('municipio') && ($muni = Municipios::buscarEn($texto))) $this->ponerMunicipio($muni);
            if ($this->dgTotal($paso, $hola)) return;
        }

        // ── "¿Cuánto vale el envío a Soyapango?" (antes de elegir) ──────────
        // Ya dio el municipio: se le contesta la leyenda del envío y el
        // municipio queda guardado (no se le vuelve a preguntar).
        if (in_array($paso, ['talla', 'peso', 'unidad', 'sugerencia', 'opciones', 'cantidad_item'], true)
            && ($faq = Entender::respuesta($texto, (array) config('asistente.respuestas', []))) !== null
            && str_contains($faq, '{envio}')
            && ($muni = Municipios::buscarEn($texto)) && $this->ponerMunicipio($muni)) {
            if ($this->entregaPropia()) {
                $this->dgDecir($hola . '¿De qué colonia nos escribe, para confirmarle el costo del envío? 🚚', 'colonia');
                return;
            }
            $f->poner('envio', (float) \App\Models\Setting::envio());
            $f->poner('envio_dicho', true);
            // Si sigue con la talla (la dijo, o es el primer mensaje), la
            // pregunta la hace ese paso; si no, la leyenda lleva su cierre.
            $sigue = $paso === 'talla' && ($this->dgTallas($texto) || Entender::peso($texto) || ! $f->dato('tallas_vistas'));
            $this->texto(trim($hola . ($sigue ? $this->rellenar($faq) : $this->dgLeyendaConCierre($this->rellenar($faq)))));
            if (! $sigue) return;
            $hola = '';
        }

        // ── Dice de dónde es sin que se lo pregunten ("Suchitoto, Cuscatlán") ─
        // Se guarda y se le manda la leyenda del envío; sigue donde iba.
        elseif (! static::soloAsesora()
            && in_array($paso, ['talla', 'peso', 'opciones', 'cantidad_item', 'sugerencia'], true)
            && ! $f->dato('municipio')
            && (count(preg_split('/\s+/', trim($n))) <= 6 || preg_match('/\b(vivo en|soy de|somos de|desde|municipio|departamento|depto|colonia|canton|barrio|residencial|para (el|la)? ?(municipio|colonia))\b/', $n))
            && ($muni = Municipios::buscarEn($texto)) && $this->ponerMunicipio($muni)) {
            if (! $this->entregaPropia() && $f->dato('departamento')) {
                $f->poner('envio', (float) \App\Models\Setting::envio());
                $f->poner('envio_dicho', true);
                $faqEnvio = '';
                foreach ((array) config('asistente.respuestas', []) as $r) {
                    if (str_contains((string) ($r['texto'] ?? ''), '{envio}')) { $faqEnvio = (string) $r['texto']; break; }
                }
                $sigue = $paso === 'talla' && ($this->dgTallas($texto) || Entender::peso($texto) || ! $f->dato('tallas_vistas'));
                if ($faqEnvio !== '') $this->texto(trim($hola . ($sigue ? $this->rellenar($faqEnvio) : $this->dgLeyendaConCierre($this->rellenar($faqEnvio)))));
                $hola = '';
            }
            if ($paso !== 'talla') { $f->poner('dpaso', $paso); return; }
            if (! $this->dgTallas($texto) && ! Entender::peso($texto) && $f->dato('tallas_vistas')) return;
        }

        // ── "¿Cuánto vale el envío?" y ya se sabe de dónde es (cliente conocido) ─
        elseif (in_array($paso, ['talla', 'peso', 'unidad', 'sugerencia', 'opciones', 'cantidad_item'], true)
            && $f->dato('municipio') && $f->dato('departamento')
            && ($faq = Entender::respuesta($texto, (array) config('asistente.respuestas', []))) !== null
            && str_contains($faq, '{envio}')) {
            if ($this->entregaPropia()) {
                $this->dgDecir($hola . '¿De qué colonia nos escribe, para confirmarle el costo del envío? 🚚', 'colonia');
                return;
            }
            $f->poner('envio', (float) \App\Models\Setting::envio());
            $f->poner('envio_dicho', true);
            $sigue = $paso === 'talla' && ($this->dgTallas($texto) || Entender::peso($texto) || ! $f->dato('tallas_vistas'));
            $this->texto(trim($hola . ($sigue ? $this->rellenar($faq) : $this->dgLeyendaConCierre($this->rellenar($faq)))));
            if (! $sigue) return;
            $hola = '';
        }

        // ── "¿Cuánto vale el envío?" sin decir de dónde ─────────────────────
        // La leyenda y, como el municipio es imprescindible, se le pregunta.
        // Con la respuesta se sigue donde iba.
        elseif (in_array($paso, ['talla', 'peso', 'unidad', 'sugerencia', 'opciones', 'cantidad_item'], true)
            && ! $f->dato('municipio')
            && ($faq = Entender::respuesta($texto, (array) config('asistente.respuestas', []))) !== null
            && str_contains($faq, '{envio}')) {
            // "Talla de 8 a 14 años, precio con envío" (7734 5798), "pesa 30
            // libras, ¿hacen envíos?" (6121 3200): primero la talla (con
            // precio) y después se le pregunta el municipio. Antes solo se le
            // preguntaba el municipio y la talla se perdía.
            if (in_array($paso, ['talla', 'peso'], true) && ($this->dgTallas($texto) || Entender::peso($texto))) {
                $this->dgTalla($texto, $hola);
                if ($f->dato('dpaso') === 'opciones') {
                    $f->poner('volver_a', 'opciones');
                    $this->dgDecir('📦 Para cotizarle el costo del envío, ¿nos podría comentar de qué municipio nos escribe? 😊', 'muni_envio');
                }
                return;
            }
            $f->poner('volver_a', $paso);
            $f->poner('pend_texto', mb_substr($texto, 0, 300));   // por si también pidió talla
            // Primero el municipio (es imprescindible); la leyenda va después,
            // cuando contesta de dónde es.
            $this->dgDecir(trim($hola . '📦 Para cotizarle el costo del envío, ¿nos podría comentar de qué municipio nos escribe? 😊'), 'muni_envio');
            return;
        }

        // ── Contesta al aviso de "ya llegó": ya se sabe qué había pedido ────
        // (la talla y el tipo de cuando se le dijo "agotado"). Se le mandan
        // esas fotos directo, y si dice "mándeme 2" se toma como pedido.
        if ($paso === 'talla' && ! $boton && ! $f->dato('aviso_visto')
            && ! $this->dgTallas($texto) && ! Entender::peso($texto)) {
            $f->poner('aviso_visto', true);
            if (($ctx = $this->dgContextoDelAviso()) && $this->dgDesdeAviso($ctx, $texto, $hola)) return;
        }

        // ── Tocó un botón o eligió de una lista ─────────────────────────────
        if ($boton && ! str_starts_with($boton, 'conf:')) {
            [$k, $v] = explode(':', $boton, 2) + [1 => ''];
            if ($k === 'talla' && $v === 'peso') { $this->dgDecir('¿Cuánto pesa su bebé? Por ejemplo: *25 libras* 😊', 'peso'); return; }
            if ($k === 'talla') { $this->dgConTalla($v, $hola); return; }
            if ($k === 'tipo')  { $this->dgOpciones($v); return; }
            if ($k === 'op' && ($s = ProductSize::with('product')->find($v))) { $this->dgElegir($s, null); return; }
            if ($k === 'envio') { $this->dgEnvio($v === 'si' ? 'si' : 'no'); return; }
        }

        // "No sería, cuando tenga", "que no sea calzoncito", "mejor no": cambió
        // de idea o quiere otra cosa que no hay. No se insiste: a una persona
        // (y si quiere algo que no hay, queda en Agotados para avisarle).
        if (in_array($paso, ['opciones', 'cantidad_item', 'municipio', 'muni_envio', 'envio', 'datos', 'datos_conf', 'telefono', 'orden'], true)
            && $this->dgSeArrepiente($n)) {
            if (preg_match('/\b(cuando (tenga|haya|tengan|les? (llegue|entre))|que no sea|no sea de|de los otros|otro tipo)\b/', $n)) $this->marcarAgotado();
            $this->pasarAWil('cambió de idea o quiere otra cosa: "' . mb_substr(trim($texto), 0, 80) . '"', false);
            return;
        }

        // Ya había quedado una presentación y ahora dice el otro tipo ("De
        // cinta" cuando se le anotó calzoncito): cambia; se vuelve a elegir.
        if (in_array($paso, ['cantidad_item', 'municipio', 'muni_envio', 'envio', 'datos', 'datos_conf'], true)
            && in_array($t = Entender::tipo($texto), ['cinta', 'calzoncito'], true)
            && ($carrito = (array) $f->dato('carrito', []))) {
            $ult = end($carrito);
            $s = ProductSize::with('product')->find($ult['id'] ?? null);
            if ($s && mb_strtolower($this->tipoDe((string) $s->product->name)) !== $t) {
                array_pop($carrito);
                $f->poner('carrito', array_values($carrito));
                $f->poner('dpaso', 'opciones');
                $this->dgOpciones($texto);
                return;
            }
        }

        if (in_array($paso, ['municipio', 'muni_envio', 'envio', 'cantidad_item', 'sugerencia'], true) && $this->dgPideMasUnidades($n)) {
            $this->dgMasUnidades();
            return;
        }

        switch ($paso) {
            case 'talla':     $this->dgTalla($texto, $hola); return;
            case 'peso':      $this->dgPeso($texto, $hola); return;
            case 'unidad':    $this->dgUnidad($texto); return;
            case 'sugerencia':$this->dgSugerencia($texto); return;
            case 'opciones':  $this->dgOpciones($texto); return;
            case 'municipio': $this->dgMunicipio($texto); return;
            case 'depto':     $this->dgDepto($texto); return;
            case 'colonia':   $this->dgColonia($texto); return;
            case 'envio':     $this->dgEnvio($texto); return;
            case 'datos':     $this->dgDatos($texto); return;
            case 'telefono':  $this->dgTelefono($texto); return;
            case 'orden':     $this->dgOrden($texto, $boton); return;
            case 'cantidad_item': $this->dgCantidadItem($texto); return;
            case 'muni_envio':    $this->dgMuniEnvio($texto); return;
            case 'datos_conf':    $this->dgDatosConf($texto); return;
            case 'recompra':      $this->dgRecompraConf($texto); return;
            case 'conf_envio':    $this->dgConfEnvio($texto); return;
        }
    }

    /**
     * Contesta a "¿Le parece bien para enviárselo?" (después de la leyenda del
     * envío). Sí, o manda nombre/dirección → te lo pasa para la orden. No →
     * nada (sin molestar). Otra cosa (una pregunta) → se sigue atendiendo.
     */
    private function dgConfEnvio(string $texto): void
    {
        $n = Entender::normalizar($texto);
        $motivoSi = 'dijo que sí al envío ($' . number_format((float) $this->f->dato('envio'), 2) . '): te toca la orden';

        // Datos (nombre, dirección) o un sí que no deja dudas: a vos, directo.
        $datos = preg_match('/\b(colonia|col|barrio|bo|casa|calle|pasaje|pje|canton|caserio|residencial|res|lotificacion|urbanizacion|block|poligono|avenida|av|km|frente a|contiguo|a la par|mi nombre|me llamo)\b/', $n)
            || count(array_filter(preg_split('/\R/u', trim($texto)), fn ($l) => trim($l) !== '')) >= 2;
        if ($datos || preg_match('/^(si|sii+|claro|claro que si)\b|\b(mandemelo|mandemelos|mandelo|mandelos|envie(me|melo|melos)|hagale|lo quiero|los quiero|me lo manda|me los manda|si por favor|por favor)\b/', $n)) {
            $this->pasarAWil($motivoSi, false);
            return;
        }
        // Un no claro: no se insiste.
        if (Entender::siNo($texto) === false || preg_match('/\b(no gracias|ya no|despues le aviso|luego le aviso|lo voy a pensar|solo preguntaba|mas adelante)\b/', $n)) {
            $this->f->poner('dpaso', 'opciones');
            return;
        }

        // 🔷 El rombo con IA: "ok", "vaya", "bueno", "está bien", "gracias"…
        // ¿es "mándemelo" o es desinterés? Depende de la plática (Wil).
        [$int, $porQue] = \App\Services\SombraElegir::aceptaEnvio($this->conv);
        if ($int === 'compra' || $int === null) {
            // Si la IA no contestó, se te pasa igual: mejor revisar de más que perder una venta.
            $this->pasarAWil($motivoSi . ($int === null ? ' (la IA no contestó; revisalo)' : ' — IA: ' . $porQue), false);
            return;
        }
        $this->f->poner('dpaso', 'opciones');
        if ($int === 'desinteres' || Entender::esCortesia($texto)) return;   // solo se enteró: no se insiste
        $this->dgOpciones($texto);
    }

    /** ¿El mensaje trae lo que se le está pidiendo en este paso? (para no tomarlo como pregunta suelta) */
    private function dgDiceAlgoDelPaso(string $paso, string $texto): bool
    {
        return match ($paso) {
            'talla', 'peso' => (bool) ($this->dgTallas($texto) || Entender::peso($texto)),
            'municipio', 'muni_envio' => (bool) Municipios::buscarEn($texto),
            'envio', 'orden', 'sugerencia' => Entender::siNo($texto) !== null,
            'datos'         => Entender::pareceDireccion($texto) || Entender::cantidad($texto) !== null,
            'datos_conf'    => Entender::siNo($texto) !== null || Entender::pareceDireccion($texto) || Entender::cantidad($texto) !== null,
            default         => false,
        };
    }

    /** Manda el mensaje y anota en qué paso queda. */
    /** Cuántos paquetes dijo al elegir: "2 paquetes", "quiero 2 de la 1", "deme dos de cinta". */
    private function dgCantidadEn(string $texto): ?int
    {
        if (($c = Entender::cantidad($texto)) !== null) return $c;
        // Varios mensajes juntos ("De este" / "Dos"): cada uno por separado.
        if (str_contains($texto, "\n")) {
            foreach (preg_split('/\n+/', $texto) as $l) if (($c = $this->dgCantidadEn($l)) !== null) return $c;
        }
        $n = Entender::normalizar($texto);
        $verbo = '(quiero|deme|mandeme|me manda|me envia|envieme|mande|necesito|ocupo|seria|serian|regaleme|me regala)';
        if (preg_match('/^\s*' . $verbo . '\s+(\S+)\s+(de|del)\b/u', $n, $m)) {
            return Entender::cantidad($m[2]);
        }
        // "envíeme dos por favor", "si, mándeme 2"
        if (preg_match('/^\s*(si\s+|ok\s+|bueno\s+)?' . $verbo . '\s+(.+)$/u', $n, $m)) {
            return Entender::cantidad(trim($m[3]));
        }
        return null;
    }

    /**
     * Si se le mandó el aviso de "ya llegó" (en los últimos 30 días), lo que
     * había pedido cuando se le dijo que estaba agotado: la talla, el tipo y
     * si era de noche. Null si no hay aviso o no se entiende qué pidió.
     */
    private function dgContextoDelAviso(): ?array
    {
        try {
            $msjs = WaMensaje::where('conversacion_id', $this->conv->id)
                ->where('created_at', '>=', now()->subDays(150))
                ->orderByDesc('id')->limit(150)
                ->get(['id', 'direccion', 'texto', 'created_at', 'automatico'])
                ->sortBy('id')->values();
        } catch (\Throwable $e) {
            return null;
        }

        $aviso = $msjs->filter(fn ($m) => $m->direccion === 'saliente' && Asistente::esAviso((string) $m->texto))->last();
        if (! $aviso || ($aviso->created_at && $aviso->created_at->lt(now()->subDays(30)))) return null;
        // Después del aviso ya se habló con alguien del equipo o ya pidió (orden,
        // "Tu pedido", guía): ese aviso quedó atrás. Antes, un "Buenas noches"
        // semanas después recibía "Le paso la talla L que nos había consultado".
        if ($msjs->contains(fn ($m) => $m->id > $aviso->id && $m->direccion === 'saliente'
            && (! $m->automatico || preg_match('/orden de env|tu pedido|va en camino/iu', (string) $m->texto)))) return null;

        $agotado = $msjs->filter(fn ($m) => $m->direccion === 'saliente' && $m->id < $aviso->id
            && Etiquetado::diceAgotado((string) $m->texto))->last();
        if (! $agotado) return null;

        // Lo que escribió el cliente antes del "agotado" (hasta 2 días antes).
        $desde = $agotado->created_at ? $agotado->created_at->copy()->subHours(48) : null;
        $suyos = $msjs->filter(fn ($m) => $m->direccion === 'entrante' && $m->id < $agotado->id
                && (! $desde || ! $m->created_at || $m->created_at >= $desde)
                && filled($m->texto) && ! str_starts_with(trim((string) $m->texto), '['))
            ->slice(-5)->pluck('texto')->implode(' ');

        // Primero lo que dijo él; si ahí no está, lo que se le contestó.
        $leer = function (string $t) {
            $tallas = $this->dgTallas($t);
            if (! $tallas && ($n = Entender::numeroDeTalla($t)) !== null) {
                $x = config('asistente.tallas_numericas', [])[$n] ?? null;
                if ($x) $tallas = [$x];
            }
            return array_values(array_unique(array_map('mb_strtoupper', $tallas)));
        };
        $tallas = $leer($suyos) ?: $leer((string) $agotado->texto);
        if (! $tallas) return null;

        $tipo = Entender::tipo($suyos);
        if (! in_array($tipo, ['cinta', 'calzoncito'], true)) $tipo = Entender::tipo((string) $agotado->texto);

        return [
            'tallas' => $tallas,
            'tipo'   => in_array($tipo, ['cinta', 'calzoncito'], true) ? $tipo : null,
            'noche'  => (bool) preg_match('/\bnoche|nocturn/', Entender::normalizar($suyos . ' ' . $agotado->texto)),
        ];
    }

    /**
     * Contesta al aviso: se le mandan las fotos de lo que había pedido. Si
     * con eso queda una sola y dice que la quiere ("mándeme 2", "sí"), ya
     * queda elegida. Devuelve false si lo que pidió todavía no hay (sigue el
     * flujo normal).
     */
    private function dgDesdeAviso(array $ctx, string $texto, string $hola): bool
    {
        $f = $this->f;
        $disp = array_map('mb_strtoupper', $this->tallasDisponibles());
        $hay = array_values(array_filter($ctx['tallas'], fn ($t) => in_array($t, $disp, true)));
        if (! $hay) {
            // Lo que pidió todavía no llegó: se le dice y se le sugiere por el peso.
            if (count($ctx['tallas']) === 1) { $this->dgConTalla($ctx['tallas'][0], $hola); return true; }
            return false;
        }

        // Había pedido varias tallas: como siempre, te lo pasa a vos.
        if (count($hay) > 1) {
            $this->pasarAWil('respondió al aviso; había pedido varias tallas (' . implode(', ', $hay) . ')', false);
            return true;
        }

        $t = $hay[0];
        $f->poner('tallas', [$t]);
        $todas = $this->presentaciones([$t], 'ambos');
        // Si al contestar dice el tipo ("Calzoncito"), manda ese.
        $tipoDicho = Entender::tipo($texto);
        if (in_array($tipoDicho, ['cinta', 'calzoncito'], true)) $ctx['tipo'] = $tipoDicho;
        $suyas = $todas->filter(function ($s) use ($ctx) {
            $nombre = (string) $s->product->name;
            if ($ctx['tipo'] && mb_strtolower($this->tipoDe($nombre)) !== $ctx['tipo']) return false;
            if ($ctx['noche'] && ! preg_match('/noche|nocturn/iu', $nombre)) return false;
            return true;
        })->values();
        if ($suyas->isEmpty()) $suyas = $todas;   // lo que pidió no llegó: lo que hay de su talla
        $suyas = $suyas->take(max(1, (int) config('asistente.max_fotos', 4)))->values();

        $enviadas = [];
        $pre = trim($hola . 'Le paso la talla *' . $this->bonita($t) . '* que nos había consultado 👇');
        foreach ($suyas as $s) {
            $nro = count($enviadas) + 1;
            $this->dgTarjeta($s, $nro, $pre);
            $pre = '';
            $enviadas[] = ['opcion' => $nro, 'id' => (string) $s->id];
        }
        $f->poner('fotos_enviadas', $enviadas);
        $f->poner('dpaso', 'opciones');
        $f->paso = 'diagrama · opciones';

        $cant = $this->dgCantidadEn($texto);
        $quiere = $cant !== null || Entender::siNo($texto) === true || Entender::quiereComprar($texto)
            || preg_match('/^\s*(quiero|deme|mandeme|me manda|me envia|envieme|mande|necesito|ocupo|regaleme)\b/u', Entender::normalizar($texto));

        if (count($enviadas) === 1 && $quiere) {
            $this->dgElegir($suyas[0], $cant);
            return true;
        }
        if ($cant !== null) $f->poner('cant_pend', $cant);   // "mándeme 2" y hay varias: el 2 se guarda

        $this->dgPreguntarDespuesDeFotos($this->guionOpcionesVistas());
        return true;
    }

    private function dgDecir(string $msg, string $paso): void
    {
        // Solo asesora: de acá en adelante (municipio, envío, datos) es tuyo.
        if ($this->cortarAntesDeLaOrden($paso, $msg)) return;

        $this->f->poner('dpaso', $paso);
        $this->f->paso = 'diagrama · ' . $paso;
        $this->texto($msg);
    }

    /** No entendió: una vez se le repite, la segunda te lo pasa. */
    /**
     * No entendió lo que escribió: NO se le dice "no le entendí" (suena
     * ilógico). No se le contesta nada y el chat queda para una persona, en
     * 🤖 Revisar, con lo que escribió como motivo.
     */
    private function dgNoEntendi(string $paso, string $repetir): void
    {
        $motivo = 'no entendió (' . $paso . ')';
        if (! $this->dgRutaIaUsada && ($r = $this->dgRutaIa($paso)) !== null) {
            if ($r === true) return;              // la IA escogió un camino y se siguió
            $motivo .= ' · ' . $r;                // lo que dijo la IA, para que lo veas
        }
        $this->pasarAWil($motivo, false);
    }

    /** El texto que se está atendiendo (para el enrutador de la IA). */
    private string $dgTextoIa = '';
    /** Una sola consulta por mensaje (si el camino tampoco entiende, va a Wil). */
    private bool $dgRutaIaUsada = false;

    /**
     * 🔀 La IA escoge el camino del diagrama (Wil): NO le escribe al cliente;
     * solo dice "es un peso", "es la opción 2", "es el municipio Ilopango",
     * "es la pregunta frecuente 5"… El dato se valida acá y se sigue por la
     * rama de siempre, con sus textos fijos.
     * Devuelve true (se siguió un camino), un texto (no se siguió: por qué)
     * o null (la IA está apagada o no contestó).
     */
    private function dgRutaIa(string $paso): bool|string|null
    {
        $this->dgRutaIaUsada = true;
        $modo = \App\Services\SombraElegir::modoRuta();
        if ($modo === 'off' || trim($this->dgTextoIa) === '') return null;
        $f = $this->f;

        // Pasos de la orden (datos, teléfono, orden): ahí no se improvisa.
        $navegando = in_array($paso, ['talla', 'peso', 'unidad', 'sugerencia', 'opciones', 'muni_envio', 'municipio', 'depto', 'envio', 'cantidad_item'], true);
        if (! $navegando) return null;

        $faqs = [];
        foreach ((array) config('asistente.respuestas', []) as $i => $x) {
            $t = (string) ($x['texto'] ?? '');
            if ($t === '' || str_contains($t, '{envio}') || str_contains($t, '{promos}')) continue;
            $faqs[$i] = implode(' / ', array_slice((array) ($x['palabras'] ?? []), 0, 3)) . ' → ' . $t;
        }
        $tallas = array_map('strval', (array) config('asistente.tallas', []));

        $j = \App\Services\SombraElegir::ruta($this->conv, $paso, $faqs, $tallas);
        if ($j === null) return 'la IA no contestó';
        $ruta = (string) $j['ruta'];
        $dicho = 'IA: ' . $ruta . (($j['motivo'] ?? '') !== '' ? ' (' . mb_substr((string) $j['motivo'], 0, 60) . ')' : '');
        if ($modo === 'sombra') return $dicho . ' [sombra]';

        $viendo = in_array($paso, ['talla', 'peso', 'unidad', 'sugerencia', 'opciones', 'muni_envio'], true) && ! (array) $f->dato('carrito', []);

        switch ($ruta) {
            case 'talla':
                $t = mb_strtoupper(trim((string) ($j['talla'] ?? '')));
                if (! $viendo || ! in_array($t, array_map('mb_strtoupper', $tallas), true)) return $dicho . ' [no se pudo]';
                $f->quitar('volver_a', 'pend_texto');
                $f->poner('dpaso', 'talla');
                $this->dgConTalla($t, '');
                return true;

            case 'peso':
                $v = (float) ($j['valor'] ?? 0);
                $u = str_starts_with(mb_strtolower((string) ($j['unidad'] ?? '')), 'k') ? 'kilos' : 'libras';
                $p = ($v > 0 && $v <= 150) ? Entender::peso(rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') . ' ' . $u) : null;
                if (! $viendo || ! $p) return $dicho . ' [no se pudo]';
                $f->quitar('volver_a', 'pend_texto');
                $f->poner('dpaso', 'peso');
                $this->dgConPeso($p, '');
                return true;

            case 'opcion':
                $n = (int) ($j['numero'] ?? 0);
                if ($paso !== 'opciones' || $n < 1 || $n > 12) return $dicho . ' [no se pudo]';
                $this->dgOpciones('opción ' . $n);
                return true;

            case 'municipio':
                $mu = trim((string) ($j['municipio'] ?? ''));
                if ($mu === '' || ! Municipios::buscarEn($mu)) return $dicho . ' [municipio no encontrado]';
                if ($paso === 'municipio') { $this->dgMunicipio($mu); return true; }
                if ($paso !== 'muni_envio') {
                    if (! in_array($paso, ['talla', 'peso', 'unidad', 'sugerencia', 'opciones', 'cantidad_item'], true)) return $dicho . ' [no se pudo]';
                    $f->poner('volver_a', $paso);
                }
                $this->dgMuniEnvio($mu);
                return true;

            case 'envio':
                if ($f->dato('municipio') || ! in_array($paso, ['talla', 'peso', 'unidad', 'sugerencia', 'opciones', 'cantidad_item'], true)) return $dicho . ' [ya tiene municipio]';
                $f->poner('volver_a', $paso);
                $this->dgDecir('📦 Para cotizarle el costo del envío, ¿nos podría comentar de qué municipio nos escribe? 😊', 'muni_envio');
                return true;

            case 'fecha':
                $this->dgFechaEntrega('pregunta el día de entrega (lo vio la IA)', $paso, '');
                return true;

            case 'faq':
                $i = $j['numero'] ?? null;
                if (! is_numeric($i) || ! isset($faqs[(int) $i])) return $dicho . ' [pregunta no encontrada]';
                $txt = (string) (((array) config('asistente.respuestas', []))[(int) $i]['texto'] ?? '');
                $this->dgDecir($this->rellenar($txt), $paso);
                return true;

            case 'cortesia':
                // Solo agradece / dice ok: no se le contesta ni se te pasa.
                $f->paso = 'diagrama · cortesía (IA)';
                return true;
        }
        return $dicho;   // 'wil'
    }

    // ════════════════════════════════════════════════════════════════════════
    // 1 · Talla o peso
    // ════════════════════════════════════════════════════════════════════════

    private function dgTallas(string $texto): array
    {
        // "XLyM", "xl/m", "M-XL": tallas pegadas.
        $t = '(xxxl|xxl|2xl|3xl|xl|rn|l|m|s|g|xg|xxg)';
        $texto = preg_replace('/\b' . $t . '(y|\/|-|\+)' . $t . '\b/iu', '$1 y $3', $texto);
        // "letra M" = talla M; "XG4", "L3" (la talla con el número de otra marca).
        $texto = preg_replace('/\bletra\s+([a-z]{1,4})\b/iu', 'talla $1', $texto);
        $texto = preg_replace('/\b(xxxl|xxl|xl|xxxg|xxg|xg|l|m|g)\s?\d\b/iu', 'talla $1', $texto);
        $tallas = Entender::tallas($texto);
        // Cada mensaje por separado: "Tienen en M" es corto aunque venga
        // junto con otros mensajes.
        $lineas = preg_split('/\n+/', $texto);
        if (count($lineas) > 1) {
            foreach ($lineas as $l) {
                foreach (Entender::tallas($l) as $x) if (! in_array($x, $tallas, true)) $tallas[] = $x;
            }
        }
        if (! $tallas && ($num = Entender::numeroDeTalla($texto)) !== null) {
            $t = config('asistente.tallas_numericas', [])[$num] ?? null;
            if ($t) $tallas = [$t];
        }
        return array_values(array_intersect(array_map('mb_strtoupper', $tallas), array_map('mb_strtoupper', (array) config('asistente.tallas', []))));
    }

    /** Si dice el tipo o "de noche" ("calzoncito de noche"), se guarda para mostrarle solo esas. */
    private function dgAnotarTipo(string $texto): void
    {
        $tipo = Entender::tipo($texto);
        $algo = false;
        if (in_array($tipo, ['cinta', 'calzoncito'], true)) { $this->f->poner('tipo_pedido', $tipo); $algo = true; }
        // "Buenas noches" es un saludo, no un pañal de noche.
        $sinSaludo = preg_replace('/\b(buenas|buena|feliz|linda|bonita|bendecida) noches?\b/', ' ', Entender::normalizar($texto));
        if (preg_match('/\bnoche|nocturn/', $sinSaludo)) { $this->f->poner('noche_pedido', true); $algo = true; }
        if ($p = $this->dgProductoNombrado($texto)) { $this->f->poner('producto_pedido', $p); $algo = true; }
        // En qué turno lo pidió: si fue hace rato, ya no se le dice "eso no hay".
        if ($algo) $this->f->poner('pedido_en', count((array) $this->f->dato('turnos', [])));
    }

    /** "Jumbo", "Magic", "Comfy": la palabra que distingue a un producto, si la nombró. */
    private function dgProductoNombrado(string $texto): ?string
    {
        $n = ' ' . Entender::normalizar($texto) . ' ';
        foreach ((array) config('asistente.productos_por_nombre', ['jumbo', 'magic', 'comfy']) as $w) {
            if (preg_match('/\b' . preg_quote(Entender::normalizar($w), '/') . '\b/', $n)) return Entender::normalizar($w);
        }
        return null;
    }

    /** "Tiene 2 años", "6 meses", "un año con 3 meses": en meses. */
    private function dgEdadEnMeses(string $n): ?int
    {
        $n = preg_replace('/https?:\S+|www\.\S+/', ' ', $n);   // un enlace no dice la edad
        // "4 a 7 años", "8 a 14 años": es la talla de niño, no la edad. "De 1 a
        // 2 años" sí es la edad (se toma la menor).
        // "4.7 años", "4/7", "del 4 7": la talla 4 a 7 (no "7 años" de edad).
        if (preg_match('/\b4\s*[.\/]\s*7\b|\b(del?|la|talla|especial)\s+4\s+7\b/', $n)) return null;
        // "¿Mayores de 7 años?", "más de 7", "de 8 en adelante", "7 para arriba"
        // (7350 8787): es MÁS de esa edad. Antes se leía "7 años" y se le
        // recomendaba la 4 a 7; para mayor de 7 va la 8 a 14 (Wil, 1/1/2027).
        $nums = '(\d{1,2}|un|una|dos|tres|cuatro|cinco|seis|siete|ocho|nueve|diez|once)';
        $pal  = ['un' => 1, 'una' => 1, 'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5, 'seis' => 6, 'siete' => 7, 'ocho' => 8, 'nueve' => 9, 'diez' => 10, 'once' => 11];
        if (! preg_match('/\b(libras?|lbs?|kilos?|kg|meses|mes)\b/', $n)
            && (preg_match('/\b(mayor(es)?|mas|arriba|encima|despues)\s+de\s+(los\s+)?' . $nums . '(\s*(ano|anos|anio|anios|anitos?))?\b/', $n, $mm)
                || preg_match('/\b(de\s+)?' . $nums . '\s*(ano|anos|anio|anios)?\s*(en adelante|para arriba|pa arriba|pa\' arriba|o mas|y mas)\b/', $n, $mm2))) {
            $v = isset($mm) && $mm ? $mm[4] : $mm2[2];
            $anos = $pal[$v] ?? (int) $v;
            // "de 8 en adelante" ya es esa edad; "mayor de 7" es 7 + 1.
            $mas = isset($mm) && $mm ? 1 : 0;
            if ($anos >= 1 && $anos <= 14) return ($anos + $mas) * 12;
        }
        if (preg_match('/\b(\d+)\s*(a|-)\s*\d+\s*anos\b/', $n, $r)) {
            if ((int) $r[1] >= 4) return null;
            return (int) $r[1] * 12;
        }
        $num = ['un' => 1, 'una' => 1, 'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5, 'seis' => 6, 'siete' => 7, 'ocho' => 8, 'nueve' => 9, 'diez' => 10, 'once' => 11];
        $meses = null;
        if (preg_match('/\b(\d{1,2}|un|una|dos|tres|cuatro|cinco|seis|siete|ocho)\s*(ano|anos|anio|anios|anito|anitos|anitoa|anyos)\b/', $n, $m)) {
            $meses = (($num[$m[1]] ?? (int) $m[1])) * 12;
        }
        // "Ya casi me cumple 6" (6859 1313): son años.
        if ($meses === null && preg_match('/\bcumple\w*\s+(\d{1,2}|un|uno|dos|tres|cuatro|cinco|seis|siete|ocho|nueve|diez|once)\b(?!\s*(mes|meses|dias?|semanas?|libras?|lbs?|kilos?|kg))/', $n, $m)) {
            $v = $num[$m[1]] ?? ($m[1] === 'uno' ? 1 : (int) $m[1]);
            if ($v >= 1 && $v <= 14) $meses = $v * 12;
        }
        // "Año y medio", "un año y medio", "2 años y medio", "medio año".
        if (preg_match('/\b(?:(\d{1,2}|un|una|dos|tres|cuatro|cinco|seis|siete|ocho)\s*)?(ano|anos|anio|anios|anito)\s+y\s+medio\b/', $n, $m)) {
            $meses = ((($m[1] ?? '') !== '' ? ($num[$m[1]] ?? (int) $m[1]) : 1)) * 12 + 6;
        } elseif ($meses === null && preg_match('/\bmedio\s+(ano|anio)\b/', $n)) {
            $meses = 6;
        }
        if (preg_match('/\b(\d{1,2}|un|una|dos|tres|cuatro|cinco|seis|siete|ocho|nueve|diez|once)\s*(mes|meses|mese|mece|meces|mesesitos|mesecito|mesecitos|mesesito|m)\b/', $n, $m)
            && ($m[2] !== 'm' || preg_match('/\b(tiene|bebe|nino|nina|edad)\b/', $n))) {
            $meses = ($meses ?? 0) + ($num[$m[1]] ?? (int) $m[1]);
        }
        // "Tiene 20 días de nacido", "15 dia de nasida", "2 semanas": recién nacido.
        if ($meses === null && preg_match('/\b(\d{1,2}|un|una|dos|tres|cuatro|cinco|quince|veinte)\s*(dia|dias|semana|semanas|semanita|semanitas)\b/', $n)
            && preg_match('/\b(nacid[oa]|nasid[oa]|de nacer|tiene|bebe|nina|nino|edad)\b/', $n)) $meses = 0;
        if ($meses === null && preg_match('/\b(va a ser (nina|nino|varon|hembra|nena)|nace (este|el otro|el proximo) mes|nacera|para (este|el proximo) mes que nace|proximo parto|cuando de a luz|cuando nazca)\b/', $n)) $meses = 0;
        if ($meses === null && preg_match('/\b(recien nacid[oa]s?|no ha nacido|no a nacido|todavia no nace|aun no nace|no ha nacido|no nace|va a nacer|por nacer|cuando nazca|esta por nacer|embarazada|estoy embarazada|para (mi|un|el) bebe que viene|nacimiento|no he tenido (a )?mi bebe|aun no he tenido|todavia no he tenido|no lo he tenido|no la he tenido|nace en \w+|va a nacer en|esperando (a )?mi bebe|tener listos? sus panal\w*)\b/', $n)) $meses = 0;
        return $meses;
    }

    /**
     * Lo que dice fuera de lo que se le preguntó, pero que tiene respuesta
     * clara (sacado de los chats reales). True si lo atendió.
     */
    /**
     * "¿Para cuándo lo pueden entregar?" (7993 8972). Wil: la fecha no se puede
     * calcular sin saber de dónde es, así que lo primero es el municipio (que
     * además sirve para cotizar el envío). Se le pregunta, se le da la leyenda
     * del envío y el chat pasa a vos con el municipio ya sabido. Si el municipio
     * ya se sabe, pasa a vos directo.
     */
    private function dgFechaEntrega(string $motivo, string $paso, string $hola): void
    {
        $f = $this->f;
        if (! $f->dato('municipio') && ! in_array($paso, ['muni_envio', 'municipio', 'colonia', 'datos', 'datos_conf', 'telefono', 'orden'], true)) {
            $f->poner('volver_a', in_array($paso, ['talla', 'peso', 'unidad', 'opciones', 'sugerencia', 'cantidad_item'], true) ? $paso : 'opciones');
            $f->poner('fecha_a_wil', $motivo);
            $this->dgDecir(trim($hola . '📦 ¡Con gusto! 😊 Para decirle cuándo le llega y cotizarle el envío, ¿de qué municipio nos escribe?'), 'muni_envio');
            return;
        }
        $this->pasarAWil($motivo, false);
    }

    private function dgSuelto(string $texto, string $paso, string $hola = ''): bool
    {
        $f = $this->f;
        $n = Entender::normalizar($texto);
        $pregunta = $paso === 'peso' ? '¿Cuánto pesa su bebé? Así le digo la talla que le queda 😊' : '¿Qué talla usa su bebé o cuánto pesa? 😊';

        // "sí", "ok", "claro", "si está bien": nada que contestar.
        if (preg_match('/^(si+|claro|ok|okay|oki|si\s+(esta bien|claro|gracias|por favor|porfavor|perfecto|exacto|asi es|creo que si|creo q si))[\s!.]*$/u', $n)) return true;

        // "Talla especial", "tallas especiales" sin edad ni peso: hay DOS (antes
        // se le daba siempre la de 8 a 14). Se le dicen las dos y se pregunta.
        if (in_array($paso, ['talla', 'peso'], true) && preg_match('/\btallas? especial(es)?\b|\bla especial\b/', $n)
            && ! $this->dgTallas($texto) && ! Entender::peso($texto) && $this->dgEdadEnMeses($n) === null) {
            $this->dgDecir('Con gusto 😊 Tenemos dos tallas especiales (calzoncito):' . "\n"
                . '• *4 a 7 años* — de 37 a 64 libras' . "\n" . '• *8 a 14 años* — de 60 a 126 libras' . "\n\n"
                . '¿Qué edad tiene o cuánto pesa? Así le digo cuál le queda 😊', 'peso');
            return true;
        }

        // "Me avisa cuando tenga", "estaré pendiente", "a la espera": queda en
        // Agotados y se le confirma. No hace falta pasártelo.
        if (in_array($paso, ['talla', 'peso', 'opciones', 'sugerencia'], true) && $this->dgPideAviso($n)) {
            // Solo si se le dijo que algo no hay. Si no ("gracias, quedo
            // pendiente" después de preguntar precios), es despedirse.
            if (! $f->dato('sin_talla') && ! $f->dato('agotado_dicho')) {
                $this->texto('Con gusto 😊 Aquí estamos para cuando guste.');
                return true;
            }
            $this->marcarAgotado();
            $this->texto('Con gusto 😊 Apenas entre le avisamos por aquí.');
            return true;
        }

        // "¿Me envía los precios en general?", "la lista de precios": el catálogo
        // completo de la tienda (se filtra por talla o peso), y la talla.
        if (in_array($paso, ['talla', 'peso'], true)
            && preg_match('/\b(precios? en general|precios generales|todos los precios|lista de precios|lista de los precios|catalogo|catalago|todas las tallas y precios)\b/', $n)) {
            $this->dgDecir("Con gusto 😊 Aquí está todo el catálogo con sus precios; se puede filtrar por talla o por peso:\nhttps://www.baby-confort.shop/\n\nSi me dice la talla o el peso de su bebé, le paso aquí las opciones 👶", $paso);
            return true;
        }

        // "Bueno, está bien, gracias", "vaya gracias", "ah entiendo": se despide
        // o asiente. Nada que contestar ni que pasarte.
        if (in_array($paso, ['talla', 'peso', 'opciones', 'sugerencia'], true) && static::dgSoloCortesia($n)) return true;

        // "Gracias, les escribo más tarde", "vamos a estar pendientes": se despide.
        if (in_array($paso, ['talla', 'peso', 'opciones', 'sugerencia'], true) && ! str_contains($texto, '?') && $this->dgDespide($n)) {
            if ($f->dato('sin_talla')) $this->marcarAgotado();
            return true;
        }
        if (in_array($paso, ['talla', 'peso', 'opciones', 'sugerencia'], true) && ! str_contains($texto, '?')
            && preg_match('/\b(le escribo|les escribo|le aviso|les aviso|le confirmo|despues le|mas tarde|luego le|vamos a estar pendientes?|estamos pendientes?|estoy pendiente|voy a estar (al )?pendiente)\b/', $n)
            && ! preg_match('/\b(quiero|necesito|mandeme|envieme|me (manda|envia))\b/', $n)) {
            if ($f->dato('sin_talla')) $this->marcarAgotado();
            return true;
        }

        $enPasos = in_array($paso, ['talla', 'peso', 'opciones', 'sugerencia'], true);

        // Solo asesora: el envío y la entrega (costo, a dónde, cuándo) los
        // contestás vos.
        if ($enPasos && static::soloAsesora() && ! $this->envioParaNuevo() && ! preg_match('/orden de envio/', $n)
            && preg_match('/\b((el|del|de|su|los|hacen|hace|ase|asen|tiene|tienen|cobran|cobra|costo|precio|vale|cuesta|cuanto|y el|sin|con|hay) envios?|envios? (a|al|para|hasta|gratis|incluido)|entregan|entregas|entregar|entregarian|(la|hace|hacen|ase|asen|de|su|cuando|que dia|k dia) entrega|domicilio|a donde (llegan|mandan|entregan)|llegan hasta|mandan a|me (los|lo) (traen|llevan)|que dia (llega|llegan|llegaria|me))\b/', $n)) {
            $this->pasarAWil('pregunta por el envío o la entrega', false);
            return true;
        }

        // "¿Y cuándo van a tener?", "¿hasta cuándo?", "¿falta mucho?" después de
        // decirle que no hay: lo de siempre, que viene en camino y se le avisa.
        if ($enPasos && ($f->dato('sin_talla') || $paso === 'opciones')
            && preg_match('/\b(cuando (van a tener|va a tener|va tener|van tener|tendran|tendra|vuelven|vuelve|les (llega|llegan|entra|entran)|le (vendran|llegan|entran)|vendran|traeran|traen|habra|avera|abra|ingresan|entran|les entra)|hasta cuando|para cuando|cuanto (tiempo )?falta|falta (mucho|bastante)|ya (les |le )?(entro|entraron|llegaron|vinieron|trajeron|ingresaron)|no les entraron|tedran|no se si (tienen|tiene|hay)|disponibilidad)\b/', $n)) {
            $this->marcarAgotado();
            $txt = 'Vienen en camino 🚢 Apenas entren le avisamos por aquí 😊';
            foreach ((array) config('asistente.respuestas', []) as $r) {
                if (str_contains((string) ($r['texto'] ?? ''), 'Apenas entren')) { $txt = (string) $r['texto']; break; }
            }
            $this->texto($txt);
            return true;
        }

        // Dice de dónde es ("San Miguel", "Santa Tecla, La Libertad"): sí le
        // llega. El costo no se dice (lo decís vos); se sigue con la talla.
        if ($enPasos && static::soloAsesora() && count(preg_split('/\s+/', trim($n))) <= 10
            && ! $this->dgTallas($texto) && ! Entender::peso($texto)
            && ($muni = Municipios::buscarEn($texto)) && $this->ponerMunicipio($muni)) {
            $msg = $this->entregaPropia() ? '¡Perfecto! 😊 En San Miguel la entrega la hacemos nosotros 🚚' : '¡Perfecto! 😊 Sí hacemos envíos hasta allá 🚚';
            // "¿Hace envío a Chalatenango?" (7649 0576): preguntó por el envío;
            // se le da la leyenda con el costo, como cuando lo pregunta solo.
            if (! $this->entregaPropia() && preg_match('/\b(envio|envios|envia|envian|enviar|mandan|llegan|llega|hacen entrega|entregan)\b/', $n)) {
                foreach ((array) config('asistente.respuestas', []) as $r) {
                    if (str_contains((string) ($r['texto'] ?? ''), '{envio}') && str_contains((string) $r['texto'], 'barato')) { $msg = $this->rellenar((string) $r['texto']); break; }
                }
            }
            if (in_array($paso, ['talla', 'peso'], true)) $msg .= "\n\n" . $pregunta;
            elseif (str_contains($msg, 'barato')) $msg = $this->dgLeyendaConCierre($msg);   // la leyenda, con su cierre
            $this->texto($msg);
            return true;
        }

        // "¿Paquetes más grandes?", "¿por más cantidad?", "¿el de 80?".
        if (in_array($paso, ['talla', 'peso'], true) && $this->dgPideMasUnidades($n)) {
            $this->dgMasUnidades();
            return true;
        }

        // La edad: lo que suele usar a esa edad, y el peso (que es lo que manda).
        if (in_array($paso, ['talla', 'peso'], true) && ($meses = $this->dgEdadEnMeses($n)) !== null) {
            $edad = $meses === 0 ? 'recién nacido' : ($meses >= 12
                ? (intdiv($meses, 12) === 1 ? '1 año' : intdiv($meses, 12) . ' años') . ($meses % 12 ? ' y ' . ($meses % 12) . ' meses' : '')
                : ($meses === 1 ? '1 mes' : $meses . ' meses'));
            $pista = null;
            foreach ((array) config('asistente.tallas_por_edad', []) as [$d, $h, $txt]) {
                if ($meses >= $d && $meses <= $h) { $pista = $txt; break; }
            }
            // Primer mensaje con la edad ("precio para niño de 4 años"): antes
            // se contestaba la edad sin el saludo ni la tabla de tallas.
            // Primero va la imagen de bienvenida con la tabla; después, lo de la edad.
            if ($hola !== '' && ! $this->f->dato('tallas_vistas') && $this->dgSaludoConTabla($hola)) $hola = '';
            if ($meses === 0) {
                // Recién nacido: siempre la talla RN, y solo esa (la S le queda
                // grande). Si hay, sus fotos. Si no hay, no se le dice "no hay"
                // ni se le ofrece otra: te lo pasa a vos sin contestar.
                $disp = array_map('mb_strtoupper', $this->tallasDisponibles());
                if (in_array('RN', $disp, true)) {
                    $this->dgConTalla('RN', $hola . "¡Felicidades! 🎉 Para recién nacido es la talla *RN* 👇\n\n");
                    return true;
                }
                $this->marcarAgotado();
                $this->pasarAWil('recién nacido: no hay talla RN', false);
                return true;
            }
            // 15 años o más: ya es pañal de adulto (lo atendés vos: cintura, AIWINA).
            if ($meses >= 180) {
                $this->pasarAWil('edad de adulto (' . intdiv($meses, 12) . ' años): pañal de adulto', false);
                return true;
            }
            // Ya dijo el peso antes ("64 libras" y después "la que usa es para 7
            // años"): manda el peso, no se le vuelve a preguntar.
            if (($lbYa = (float) $this->f->dato('peso_lb')) > 0) {
                $tp = array_values(array_intersect($this->dgTallasPorPeso($lbYa), array_map('mb_strtoupper', $this->tallasDisponibles())));
                if ($tp) {
                    $v = rtrim(rtrim(number_format($lbYa, 1), '0'), '.');
                    $tt = end($tp);
                    $msgP = "Con las {$v} libras que me dijo, le queda la talla *" . $this->bonita($tt) . "* 😊 Lo que manda es el peso, más que la edad.";
                    // Si es otra talla de la que ya vio, se le muestran sus fotos.
                    if (! in_array($tt, array_map('mb_strtoupper', (array) $this->f->dato('tallas', [])), true)) {
                        $this->dgConTalla($tt, $msgP . "\n\n");
                    } else {
                        $this->texto($msgP);
                    }
                    return true;
                }
            }
            // De 4 a 7 años: lo que hacés vos, la talla "4 a 7 años" directo (y si
            // es delgadito, la XXXL), en vez de preguntar un peso que casi nunca saben.
            if ($meses >= 48 && $meses < 96) {
                $nino = null;
                foreach ($this->tallasDisponibles() as $td) if (preg_match('/^4\s*a\s*7/u', mb_strtolower($td))) $nino = $td;
                if ($nino) {
                    $this->dgConTalla($nino, $hola . "Con {$edad} lo más seguro es la talla *" . $this->bonita($nino) . "* (37–64 lb) 😊 Si es delgadito, también le puede quedar la *XXXL*. Si me dice cuánto pesa, se lo confirmo 👇\n\n");
                    return true;
                }
            }
            // 8 años o más: la talla de niño "8 a 14 años" (antes decía "XXL o
            // XXXL", que a esa edad ya no le quedan).
            if ($meses >= 96) {
                $nino = null;
                foreach ($this->tallasDisponibles() as $td) if (preg_match('/^8\s*a\s*14/u', mb_strtolower($td))) $nino = $td;
                if ($nino) {
                    $this->dgConTalla($nino, $hola . "Con {$edad} es la talla *" . $this->bonita($nino) . "* (60–126 lb) 😊 Si me dice cuánto pesa, se lo confirmo 👇\n\n");
                    return true;
                }
            }
            // De las tallas de esa edad hay UNA sola: se le muestra esa (lo que
            // hacés vos: "lo más seguro es M"), y el peso la confirma.
            if ($pista) {
                $disp = array_map('mb_strtoupper', $this->tallasDisponibles());
                $deEdad = array_values(array_unique(array_map('mb_strtoupper', $this->dgTallas(str_replace('*', ' ', $pista)))));
                $hayDeEdad = array_values(array_filter($deEdad, fn ($t) => in_array($t, $disp, true)));
                if (count($hayDeEdad) === 1) {
                    $this->dgConTalla($hayDeEdad[0], $hola . "Con {$edad} lo más seguro es la talla *" . $this->bonita($hayDeEdad[0]) . "* 😊 Si me dice cuánto pesa, se lo confirmo 👇\n\n");
                    return true;
                }
            }
            if ($pista) $this->f->poner('pista_edad', $pista);
            $this->dgDecir($hola . ($pista ? "Con {$edad} la mayoría usa talla {$pista}, pero lo que manda es el peso 😊 " : 'Lo que manda es el peso 😊 ')
                . '¿Sabe más o menos cuánto pesa?', 'peso');
            return true;
        }

        if (! in_array($paso, ['talla', 'peso'], true)) return false;

        // "¿Ya ingresaron?", "¿fecha estimada?", "¿aún no tiene del otro?": ¿para qué talla?
        if (preg_match('/\b(ingres|ya (les |le )?(llegaron|llego|entraron|entro|vinieron|trajeron|tiene|tienen|hay)|aun no (tiene|tienen|hay|les|han|an)|todavia no (tiene|tienen|hay|han|an)|fecha estimada|cuando (tendran|van a tener|les llega|ingresan|entran)|no han llegado|ya dispone|disponibilidad)/', $n)) {
            $this->dgPedirTallaIngreso('');
            return true;
        }

        // "¿Qué otras tallas tiene?", "la más grande", "la que sigue", "¿cuál
        // sería la talla?": la lista de las que hay y el peso para recomendar.
        if (! preg_match('/\b(paquete|paquetes|bolsa|bolsas|unidades|cantidad|cinta|calzon\w*|noche)\b/', $n)
            && preg_match('/\b(que (otras? )?tallas?|cuales tallas|otras tallas|de cuales (tiene|tienen|hay)|cuales (tiene|tienen|hay)|(la |una )?(talla )?mas grande|la (talla )?(que sigue|siguiente)|talla (anterior|siguiente|que sigue)|cual seria (la )?talla|cual (me )?recomienda)\b/', $n)) {
            $this->f->poner('tallas_vistas', true);
            $this->dgDecir(trim($hola . "Con gusto 😊 Estas son las tallas que tenemos ahora:\n\n" . implode("\n", $this->guionLineasTallas())
                . "\n\n¿Cuánto pesa su bebé? Así le digo cuál le queda 😊"), 'peso');
            return true;
        }

        // Pregunta el precio, por promos, dice el tipo o cuántos quiere, o
        // que quiere pedir, pero sin decir la talla: con gusto, ¿qué talla?
        $tipo = Entender::tipo($texto);
        $cant = $this->dgCantidadEn($texto) ?? Entender::cantidad($texto, true);
        if ($cant !== null) $f->poner('cant_pend', $cant);
        // "¿Cuántos trae?" (también mal escrito: "cusntos trae", "cuatos vienen").
        if (preg_match('/\bc\w{0,4}t[oa]s?\s+(trae|traen|vienen|viene|unidades|panales|pampers?)\b|\bcuantas unidades\b|\bde cuant[oa]s?\b/', $n)) {
            $this->dgDecir('Con gusto 😊 La cantidad y el precio dependen de la talla. ' . $pregunta, $paso);
            return true;
        }
        if (Entender::preguntaPrecio($texto) || preg_match('/\b(precio|promo|promocion|oferta|3 x|3x)\b/', $n)) {
            // Ya se le preguntó el peso 2 veces y sigue pidiendo precios ("voy a
            // llevarlo a pesar… solo me gustaría saber precios"): no se le
            // pregunta una tercera vez, lo atiende Wil.
            $yaPregunto = \App\Models\WaMensaje::where('conversacion_id', $this->conv->id)->where('direccion', 'saliente')
                ->where('created_at', '>=', now()->subHours(6))->latest('id')->limit(6)->pluck('texto')
                ->filter(fn ($t) => preg_match('/cu[aá]nto pesa/u', (string) $t))->count();
            if ($yaPregunto >= 2) {
                $this->pasarAWil('pide precios y no sabe el peso: "' . mb_substr(trim($texto), 0, 80) . '"', false);
                return true;
            }
            $this->dgDecir('Con gusto 😊 El precio depende de la talla. ' . $pregunta, $paso);
            return true;
        }
        if (in_array($tipo, ['cinta', 'calzoncito'], true) || $cant !== null || Entender::quiereComprar($texto) || $this->dgProductoNombrado($texto)
            || preg_match('/\b(pedido|pedir|encargar|necesito|ocupo|quiero|me manda|mandeme|envieme|una bolsa|un paquete|pampers?|panales)\b/', $n)) {
            $this->dgDecir('Con gusto 😊 ' . $pregunta, $paso);
            return true;
        }
        return false;
    }

    /** Trae los datos del pedido: nombre y dirección (colonia, calle, casa…), largo. */
    private function dgTraeDatos(string $texto): bool
    {
        $n = Entender::normalizar($texto);
        if (mb_strlen($n) < 40) return false;
        $dir = preg_match('/\b(colonia|col|calle|pasaje|pje|avenida|av|block|poligono|residencial|res|barrio|canton|caserio|lotificacion|urbanizacion|casa (#|numero|no)|km|kilometro|punto de referencia)\b/', $n);
        $otro = preg_match('/\b(nombre|a nombre|direccion|municipio|departamento|telefono|tel|cel|recibe|referencia)\b/', $n) || preg_match('/\d{4}[\s-]?\d{4}/', $texto);
        return (bool) ($dir && $otro);
    }

    /** "Le enviamos lo mismo de la vez pasada (*X* talla *Y*)?" */
    /**
     * Dijo la talla con otro nombre ("G", "XG", "talla 4"): se le aclara que es
     * la misma, porque las fotos dicen "L" y la clienta cree que es otra.
     */
    private function dgNotaAlias(string $texto, string $talla): string
    {
        $n = ' ' . Entender::normalizar($texto) . ' ';
        $t = mb_strtoupper($talla);
        if (preg_match('/\b' . preg_quote(mb_strtolower($t), '/') . '\b/u', $n)) return '';   // ya dijo "L"

        $dijo = null;
        foreach ((array) (config('asistente.tallas_alias', [])[$t] ?? []) as $a) {
            if (mb_strlen($a) <= 4 && preg_match('/\b' . preg_quote(mb_strtolower($a), '/') . '\d?\b/u', $n)) { $dijo = mb_strtoupper($a); break; }
        }
        if (! $dijo && preg_match('/\b(talla|numero|etapa)\s*(\d)\b/', $n, $m)
            && mb_strtoupper((string) (config('asistente.tallas_numericas', [])[(int) $m[2]] ?? '')) === $t) {
            $dijo = $m[2];
        }

        return $dijo ? 'La talla *' . $dijo . '* es la misma que la *' . $this->bonita($t) . "* 😊\n\n" : '';
    }

    /** ¿Hay hoy lo que llevó la vez pasada? ['talla' => bool, 's' => la presentación si tiene existencia]. */
    private function dgUltimaHay(array $u): array
    {
        $disp = array_map('mb_strtoupper', $this->tallasDisponibles());
        $s = ! empty($u['size_id']) ? ProductSize::with('product')->find($u['size_id']) : null;
        return [
            'talla' => in_array(mb_strtoupper((string) ($u['talla'] ?? '')), $disp, true),
            's'     => $s && (int) $s->quantity > 0 ? $s : null,
        ];
    }

    private function dgLoDeLaVezPasada(array $u): string
    {
        $s = ! empty($u['size_id']) ? ProductSize::with('product')->find($u['size_id']) : null;
        $nom = $s ? trim(preg_replace('/\s*\(.*$/u', '', (string) $s->product->name)) : '';
        if ($nom === '' && ! empty($u['producto'])) $nom = ucfirst((string) $u['producto']);
        return $nom !== '' ? ' (*' . $nom . '* talla *' . $this->bonita((string) $u['talla']) . '*)' : ' (talla *' . $this->bonita((string) $u['talla']) . '*)';
    }

    /**
     * ¿Nombra el producto que llevó la vez pasada? ("de día" y llevó el
     * Calzoncito de día; "magic" y llevó el Magic.) Solo si es ese y no otro.
     */
    private function dgNombraSuProducto(string $n, array $u): bool
    {
        $s = ! empty($u['size_id']) ? ProductSize::with('product')->find($u['size_id']) : null;
        $suyo = Entender::normalizar((string) ($s?->product->name ?? ($u['producto'] ?? '')));
        if ($suyo === '') return false;

        $claves = ['dia' => '/\b(de dia|dia|blanco|blancos)\b/', 'noche' => '/\b(noche|nocturn\w*)\b/',
                   'magic' => '/\b(magic|majic|magi)\b/', 'jumbo' => '/\b(jumbo|yumbo)\b/', 'comfy' => '/\b(comfy\w*|50 unidades)\b/'];
        foreach ($claves as $k => $rx) {
            if (! preg_match($rx, $n)) continue;
            // Lo que nombró tiene que estar en su producto.
            return (bool) preg_match('/\b' . ($k === 'dia' ? 'dia' : $k) . '/', $suyo);
        }
        return false;
    }

    /** Contesta a "¿Le enviamos lo mismo de la vez pasada?". */
    private function dgRecompraConf(string $texto): void
    {
        $n = Entender::normalizar($texto);
        $u = $this->f->dato('conocido.ultima');
        $igual = Entender::siNo($texto) === true
            || preg_match('/\b(lo mismo|el mismo|la misma|los mismos|las mismas|igual|esos mismos|de esos|de los mismos|asi es|correcto|esa misma|ese mismo)\b/', $n);

        if ($u && $igual && ! $this->dgTallas($texto)) {
            if ($this->dgRecompra($u, $texto)) return;
            $this->pasarAWil('pide lo mismo de antes (recompra)', false);
            return;
        }

        // "¿Ya tiene de día?", "¿hay de los Magic?": pregunta si hay LO MISMO
        // que llevó (nombra su producto). Se le contesta con ESA presentación
        // sola —no con todas las de la talla— y se le vuelve a preguntar.
        if ($u && ! $this->dgTallas($texto) && $this->dgNombraSuProducto($n, $u)) {
            $hay = $this->dgUltimaHay($u);
            $nom = trim(preg_replace('/\s*\(.*$/u', '', (string) ($hay['s']?->product->name ?? '')));
            if ($hay['s']) {
                $this->dgTarjeta($hay['s'], 1, '¡Sí! 😊 Ya tenemos su *' . $nom . '* talla *' . $this->bonita((string) $u['talla']) . '* 👇');
                $this->f->poner('fotos_enviadas', [['opcion' => 1, 'id' => (string) $hay['s']->id]]);
                $this->dgDecir('¿Le enviamos lo mismo de la vez pasada? 😊', 'recompra');
                return;
            }
            $this->marcarAgotado();
            $this->f->poner('dpaso', 'talla');
            $this->dgDecir('En este momento no tenemos' . $this->dgLoDeLaVezPasada($u) . ' 😔 Apenas entre le avisamos por aquí 😊', 'talla');
            return;
        }

        $this->f->poner('dpaso', 'talla');

        // "Quiero de calzoncito", "de noche": no es lo mismo de la vez pasada,
        // pero la talla sí. Se le muestra su talla con lo que pidió (y si eso
        // no hay, se le dice). Antes se le repetía la misma pregunta.
        if ($u && ! empty($u['talla']) && ! $this->dgTallas($texto) && ! Entender::peso($texto)
            && (in_array(Entender::tipo($texto), ['cinta', 'calzoncito'], true) || $this->dgProductoNombrado($texto)
                || preg_match('/\bnoche|nocturn|de dia\b/', $n))) {
            $this->dgAnotarTipo($texto);
            $this->f->poner('tallas_vistas', true);
            $this->dgConTalla((string) $u['talla'], 'Con gusto 😊 ');
            return;
        }

        if (Entender::siNo($texto) === false && ! $this->dgTallas($texto) && ! Entender::peso($texto)) {
            $this->f->poner('tallas_vistas', false);
            $this->dgPedirTalla('Con gusto 😊 ');
            return;
        }
        $this->dgTalla($texto, '');
    }

    /** "Yo le aviso", "le escribo más tarde", "lo voy a pensar": se despide sin elegir. */
    private function dgDespide(string $n): bool
    {
        if (preg_match('/\b(quiero|mandeme|envieme|me (manda|envia|los manda|lo manda)|\d+ paquetes?|de una vez)\b/', $n)) return false;

        // "Mejor esperaré a que entren", "prefiero esperar", "porque me gustan
        // más", "son más cómodos": decide esperar o explica por qué. Nada que contestar.
        if (preg_match('/\b(esperare|esperaremos|voy a esperar|vamos a esperar|mejor espero|prefiero esperar|espero (a )?que (entren|lleguen|tengan|vengan)|esperemos|(porque|por que|es que) (me|le|nos) gusta|son mas comodos|me gustan mas|le quedan mejor)\b/', $n)) return true;

        // "Sí, por favor, estaré a la espera" (de que entre lo agotado): no elige.
        if (preg_match('/\b(estare a la espera|quedo a la espera|estamos a la espera|a la espera|estare pendiente|estaremos pendientes|quedo pendiente|quedo atenta|quedo atento|espero su aviso|me avisa cuando|me avisan cuando|avisenme cuando|aviseme cuando)\b/', $n)) return true;
        // "La otra semana le haré el pedido porque aún tiene un paquete", "el
        // viernes le pido", "más adelante le compro": lo deja para después.
        if (preg_match('/\b(la otra semana|la proxima semana|la semana que viene|el otro mes|el proximo mes|mas adelante|otro dia|el (lunes|martes|miercoles|jueves|viernes|sabado|domingo)|cuando me paguen|cuando cobre|en la quincena|a fin de mes)\b.{0,40}\b(le )?(hare|hago|hacemos|pido|pedire|pedimos|compro|comprare|encargo|confirmo|aviso|escribo|hablo)\b/', $n)
            || preg_match('/\b(le )?(hare|hago|pido|pedire|compro|comprare|confirmo|aviso|escribo)\b.{0,30}\b(la otra semana|la proxima semana|mas adelante|otro dia|despues|luego|en la quincena|a fin de mes)\b/', $n)
            || preg_match('/\b(aun|todavia) (tiene|tengo|le queda|me queda|hay) (un |una )?(paquete|bolsa|pampers?|panales)\b/', $n)) {
            if (! preg_match('/\?/', $n)) return true;
        }
        // "Muchas gracias por la información, pronto me comunicaré, feliz noche".
        if (preg_match('/\b(gracias por la informacion|pronto me comunic\w*|me comunicare|luego me comunic\w*|despues me comunic\w*|feliz (noche|tarde|dia)|que tenga (buena noche|buen dia|buena tarde|feliz)|bendiciones|lo platico|lo consulto con|le pregunto a mi)\b/', $n)
            && ! preg_match('/\?/', $n)) return true;
        // "Ok, yo le voy avisar", "le voy a escribir", "después le confirmo".
        if (preg_match('/\b(le|les)\s+(voy|vamos)\s+(a\s+)?(avisar|escribir|confirmar|decir|hablar|mandar mensaje)\b/', $n)) return true;
        return (bool) preg_match('/\b((yo )?(le|les) (aviso|escribo|confirmo|digo|avisaria|avisare|escribiria|escribire|confirmaria|confirmare)|lo (voy a )?pienso|lo pensare|voy a pensarlo|lo voy a pensar|despues (le|les) (escribo|aviso|confirmo)|mas tarde (le|les)|luego (le|les) (escribo|aviso)|si (lo|los|la|las) voy a querer|cualquier cosa (le|les) (aviso|escribo))\b/', $n);
    }

    /** "Me avisa cuando tenga", "estaré pendiente", "quedo a la espera". */
    private function dgPideAviso(string $n): bool
    {
        if (preg_match('/\b(hora|que dia|entrega|entregan|llega|llegaria|repartidor|direccion)\b/', $n)) return false;

        return (bool) preg_match('/\b(me (avisa|avisan|avise|avisaria|avisarian|habita|habitan|escribe cuando)|avisame|aviseme|avisenme|me (puede|pueden|podria|podrian) (avisar|habitar|escribir)|estare pendiente|estaremos (a la espera|pendientes?)|quedo (pendiente|a la espera)|a la espera|espero (su|el) aviso|cuando (tenga|tengan|haya|les llegue|entren?|vuelvan a tener) (me|nos) (avisa|avisan|escribe|escriben))\b/', $n);
    }

    /**
     * El mensaje es solo de cortesía: cada palabra es "gracias", "bueno",
     * "está bien", "entiendo", "ah", un emoji… Nada que contestar.
     */
    private static function dgSoloCortesia(string $n): bool
    {
        $n = trim(preg_replace('/[^a-z0-9ñ ]+/u', ' ', $n));
        if ($n === '') return true;

        static $ok = ['gracias', 'grasias', 'gracia', 'muchas', 'mil', 'ok', 'okey', 'oki', 'okis', 'dale', 'va', 'vaya', 'valla',
            'baya', 'bueno', 'buena', 'bien', 'esta', 'perfecto', 'listo', 'genial', 'excelente', 'entendido', 'entiendo', 'comprendo',
            'ah', 'aah', 'aaah', 'oh', 'ohh', 'ouh', 'ay', 'ayy', 'aja', 'si', 'claro', 'entonces', 'acuerdo', 'de', 'le', 'se', 'lo',
            'agradezco', 'mucho', 'muy', 'amable', 'que', 'pena', 'lastima', 'ni', 'modo', 'pues', 'dios', 'mio', 'mioo', 'deos',
            'ijole', 'chis', 'chispas', 'uy', 'uff', 'mmm', 'jaja', 'jajaja', 'ok', 'no', 'hay', 'problema', 'tranquilo', 'tranquila',
            'igual', 'bendiciones', 'saludos', 'buenoo', 'aa', 'aaa', 'ha', 'mal', 'preocupe', 'todo', 'oka', 'okk', 'va pues', 'pucha', 'feliz', 'dia', 'tarde', 'noche', 'buen', 'buenas', 'y', 'a', 'usted', 'ustedes', 'por', 'favor', 'xfavor', 'porfa'];

        foreach (explode(' ', preg_replace('/\s+/', ' ', $n)) as $w) {
            if (! in_array($w, $ok, true)) return false;
        }

        return true;
    }

    /**
     * Viendo las fotos dice que quiere esa: "de este quiero", "estos
     * necesito", "uno de estos", "de esos", "sería esta", "uno y uno",
     * "me interesa", "¿cómo los obtengo?". Una pregunta sobre la foto
     * ("¿y de este tiene en M?") no cuenta.
     */
    private function dgEligeEste(string $texto): bool
    {
        $n = Entender::normalizar($texto);
        // "¿Solo de ese?": pregunta si hay más, no elige.
        if ($this->dgPreguntaSoloHay($n)) return false;
        $fuerte = '(quiero|quisiera|necesito|ocupo|interesa|interesad[oa]|enviar|enviarme|mandar|mandarme|envie|mande|obtengo|consigo|pido|compro)';
        if (str_contains($texto, '?') && ! preg_match('/\b' . $fuerte . '\b/', $n)) return false;
        // "¿Y cuándo va a tener? / de esos": pregunta por algo que no hay.
        if (preg_match('/\bcuando (va|van|vaya|vayan|tendra|tendran|tenga|tengan|hay|habra|les llega|entra|entran)\b/', $n)) return false;
        if (preg_match('/\b(tiene|tienen|hay|cuanto|cuantos|trae|traen|vienen|diferencia|igual|mismo que)\b/', $n) && ! preg_match('/\b' . $fuerte . '\b/', $n)) return false;

        $n = preg_replace('/\bde estoy\b/', 'de estos', $n);   // "De estoy quiero dos"
        // "¿Y de estos?": pregunta por otra cosa, no elige.
        if (preg_match('/^y (de )?(este|esta|estos|estas|ese|esa|esos|esas)\b/', $n) && ! preg_match('/\b' . $fuerte . '\b/', $n)) return false;
        if (preg_match('/\b(puede|podria|pueden|podrian) (enviarme|mandarme|enviar|mandar|traerme)\b|\b(enviarme|mandarme|traerme) (un|una|\d|dos|tres) (paquete|paquetes|bolsa|bolsas)\b/', $n)) return true;
        if (preg_match('/^(si+ )?(estos|esos|estas|esas|este|ese|esta|esa)( mism[oa]s?)?( por favor| porfa| xfa)?$/', $n)) return true;
        // "Quisiera este", "quiero esos", "me llevo esta".
        if (preg_match('/\b(quiero|quisiera|deseo|necesito|ocupo|me llevo|me quedo con|pediria|pediriamos|pido|me llevaria|compraria|ordenaria|quisieramos probar|queremos probar|vamos a probar)\s+(este|esta|ese|esa|estos|esos|estas|esas)\b/', $n)) return true;

        return (bool) preg_match('/\b((esos|esas|estos|estas|este|ese|esta|esa) (voy a querer|quiero|envieme|mandeme|me manda|me envia|esta bien|me gusta|me gustan)'
            . '|(ok |si |bueno )?quiero (unos|unas|uno|una|dos|tres|\d)\b|de (esos|estos|esas|estas) (\d|dos|tres|cuatro)|me (los|lo|las|la) (envia|manda|envian|mandan)'
            . '|seria (uno|una) de (estos|estas|esos|esas)'
            . '|de (este|esta|estos|estas|ese|esa|esos|esas)( mism[oa]s?)?( (quiero|necesito|ocupo|seria|serian|por favor|porfa|me (manda|envia|puede)))?$'
            . '|^(y )?(este|esta|estos|estas|ese|esa|esos|esas)( mism[oa]s?)? (quiero|necesito|ocupo|me sirve|me sirven|seria|serian|por favor|porfa|xfavor)'
            . '|(uno|una|un paquete|dos|1|2) de (estos|estas|esos|esas|este|esta|cada uno|cada una)|uno y uno|una y una|uno de cada|una de cada'
            . '|seria (este|esta|ese|esa|estos|estas|esos|esas)|(lo|los|la|las) (quiero|necesito)|me interesa|estoy interesad[oa]'
            . '|como (lo|los|la|las) (obtengo|consigo|pido|compro|adquiero)|me (lo|los|la|las) (puede|podria|pueden|podrian) (enviar|mandar)'
            . '|(este|esta|estos|estas|ese|esa|esos|esas) me (lo|los|la|las)? ?(puede|podria) (enviar|mandar))\b/', $n);
    }

    /**
     * "No entiendo eso de cinta", "¿qué es calzoncito?", "¿a qué se refiere
     * con cinta?", "¿cómo así de pegar a los lados?": no sabe qué es cada tipo.
     */
    private function dgPreguntaQueEsTipo(string $n): bool
    {
        $tipo  = '(cinta|cintas|calzon|calzoncito|calzoncitos|pants|pegar a los lados)';
        $duda  = '(no entiendo|no entendi|no le entiendo|que es|que son|que significa|a que se refiere|como asi|que quiere decir|no se que es|explique|expliqueme|me explica)';
        return (bool) preg_match('/\b' . $duda . '\b.{0,40}\b' . $tipo . '\b/', $n)
            || (bool) preg_match('/\b' . $tipo . '\b.{0,25}\b(no entiendo|no entendi|que es eso|que significa|como es eso)\b/', $n);
    }

    /** Qué es cinta y qué es calzoncito, en palabras simples. $tipos = los que hay en esa talla. */
    private function dgExplicarTipos(array $tipos): string
    {
        $t = "Con gusto le explico 😊\n\n"
           . "• *Cinta* (de pegar a los lados): es el pañal tradicional. Se le pone al bebé acostado y se cierra con las cintas adhesivas de los lados.\n"
           . "• *Calzoncito* (tipo pants): se sube como una ropa interior. Es más práctico cuando el bebé ya se mueve mucho, gatea o camina.";

        if (count($tipos) === 1) {
            return $t . "\n\nEn esta talla tenemos de *" . mb_strtolower($tipos[0]) . '* 😊';
        }

        return $t . "\n\n¿Cuál le gustaría? 😊";
    }

    /**
     * "¿Solo de ese?", "¿solo ese hay?", "¿nada más esa tienen?", "¿no hay
     * más?", "¿no tienen otro?", "¿es la única?": pregunta si hay más
     * opciones. Con un verbo de pedir ("solo ese quiero") ya no es pregunta.
     */
    private function dgPreguntaSoloHay(string $n): bool
    {
        $n = trim($n);
        // "Solo de este tienen en XL": la talla del final no cambia la pregunta.
        $n = trim(preg_replace('/\s+en\s+(talla\s+)?(rn|s|m|l|xl|xxl|xxxl|xg|xxg|xxxg|g|p|\d)$/', '', $n));
        $dem = '(ese|esa|eso|esos|esas|este|esta|estos|estas|esa presentacion|ese tipo)';
        // "Solo así hay", "solo eso hay", "solo de esos tienen"
        if (preg_match('/^(y |o |entonces )?(solo|nada mas|nomas|unicamente|solamente) (asi|eso|esos|esas|esto|estos) (hay|tienen|tiene|les queda|les quedan)$/', $n)) return true;
        // "Pero solo en forma de calzoncito tiene de esa talla", "solo de cinta hay"
        if (preg_match('/\b(solo|nada mas|nomas|unicamente|solamente) (en forma de |de |en |tipo )?(calzoncito\w*|cinta\w*|pants|de pegar)\b.*\b(hay|tienen|tiene|viene|vienen)\b/', $n)) return true;
        return (bool) preg_match('/^(y |o |entonces )?(solo|nada mas|nomas|no mas|unicamente|solamente) (hay |tienen |tiene |queda |quedan )?(de )?' . $dem
                . '( hay| tienen| tiene| les queda| les quedan| queda| quedan| nada mas| nomas| tienen nada mas)?$/', $n)
            || (bool) preg_match('/^(y |o )?(no )?(hay|tienen|tiene|tendran|les quedan?) (mas|otr[oa]s?|algun[oa]? otr[oa]|otra presentacion|otro tipo)( opciones?| presentaciones?| mas)?$/', $n)
            || (bool) preg_match('/^(es|seria|era) (la|el) unic[oa]( que (hay|tienen|tiene))?$/', $n);
    }

    /**
     * "¿Este es calzoncito?", "Son tipo calzón", "¿es de cinta?": pregunta si
     * la que citó (o la que ya eligió) es de ese tipo. Devuelve la respuesta,
     * o null si no es esa pregunta o no se sabe de cuál habla.
     */
    private function dgEsDeTipo(string $texto, array $vistas): ?string
    {
        $n = Entender::normalizar($texto);
        // "Me interesa esta opción. Esos son de pegar a los lados, ¿verdad?":
        // la pregunta va al final de una frase larga; se toma esa parte.
        if (preg_match('/\b((?:este|esta|ese|esa|estos|estas|esos|esas)\s+(?:es|son)\s+(?:de\s+|tipo\s+)?(?:calzon\w*|cinta\w*|pegar|pants)\b.*)$/', $n, $cola)
            && (str_contains($texto, '?') || preg_match('/\bverdad\b/', $n))) {
            $n = $cola[1];
            $texto = $texto . (str_contains($texto, '?') ? '' : '?');
        }
        if (count(preg_split('/\s+/', $n)) > 9) return null;
        if (preg_match('/\b(quiero|quisiera|deme|mandeme|me manda|envieme|necesito|ocupo|hay|tiene|tienen|cuanto|precio)\b/', $n)) return null;
        if (! preg_match('/^(y |pero |entonces |o sea )?((este|esta|ese|esa|estos|estas|esos|esas|el|la|los|las)( que (eleg|ped|escog)\w*)? )?(es |son |seria |serian |viene |vienen )?(de |tipo |de tipo |estilo )?(calzon|calzones|calzoncito|calzoncitos|calzonsito|calzonsitos|cinta|cintas|pegar|pants)\b/', $n)) return null;
        if (! str_contains($texto, '?') && ! preg_match('/^(y |pero |entonces )?(son|es|este es|esta es|ese es|esa es|estos son|esos son)\b/', $n)) return null;

        $id = (string) ($this->f->dato('citada') ?: '');
        if ($id === '' && ($car = (array) $this->f->dato('carrito', []))) $id = (string) (end($car)['id'] ?? '');
        if ($id === '' && count($vistas) === 1) $id = (string) $vistas[0]['id'];
        if ($id === '') return null;
        $s = ProductSize::with('product')->find($id);
        if (! $s) return null;

        $pregunta = preg_match('/calzon|pants/', $n) ? 'Calzoncito' : 'Cinta';
        $real = $this->tipoDe((string) $s->product->name);
        $nom = '*' . trim(preg_replace('/\s*\(.*$/u', '', (string) $s->product->name)) . '*';
        $como = $real === 'Calzoncito' ? 'de calzoncito (se sube como calzón)' : 'de cinta (de pegar a los lados)';

        return $pregunta === $real
            ? 'Sí 😊 ' . $nom . ' es ' . $como . '.'
            : 'No 😊 ' . $nom . ' es ' . $como . ', no de ' . mb_strtolower($pregunta) . '.';
    }

    /** Contesta "¿solo de ese?": sí, esa es la única de ese tipo en esa talla (y si hay del otro tipo, se ofrece). */
    private function dgSoloHayEsa(array $vistas, string $talla): void
    {
        $f = $this->f;
        $tipos = array_values(array_unique(array_map(fn ($v) => $this->tipoDe((string) $v['nombre']), $vistas)));
        $tipo  = count($tipos) === 1 ? $tipos[0] : null;
        $en    = $talla !== '' ? 'En talla *' . $this->bonita($talla) . '* ' : '';
        $de    = $tipo === 'Calzoncito' ? 'de calzoncito ' : ($tipo === 'Cinta' ? 'de cinta ' : '');

        $txt = count($vistas) === 1
            ? 'Así es 😊 ' . $en . $de . 'solo tenemos esa presentación en este momento.'
            : 'Así es 😊 ' . $en . $de . 'solo tenemos esas ' . count($vistas) . ' presentaciones en este momento.';

        // ¿Hay del OTRO tipo en esa talla? Se ofrece (y si dice "sí", se le muestra).
        if ($tipo && $talla !== '') {
            $otro = $tipo === 'Cinta' ? 'Calzoncito' : 'Cinta';
            $hay = ProductSize::with('product')
                ->whereRaw('UPPER(TRIM(size)) = ?', [mb_strtoupper(trim($talla))])
                ->where('quantity', '>', 0)
                ->get()
                ->contains(fn ($s) => $s->product && $s->product->active && $this->tipoDe((string) $s->product->name) === $otro);
            if ($hay) {
                $txt .= "\n\n" . ($otro === 'Calzoncito' ? 'De calzoncito' : 'De cinta (de pegar a los lados)')
                      . ' sí tenemos en talla *' . $this->bonita($talla) . '*. ¿Se la muestro? 😊';
                $f->poner('ofrecido_tipo', mb_strtolower($otro));
            }
        }

        $this->dgDecir($txt, 'opciones');
    }

    /** "¿Cuánto sería ya con el envío?", "con envío incluido", "total con el envío". */
    private function dgPideTotal(string $n): bool
    {
        // "¿Cuenta con envío?", "¿tienen envío?", "¿hacen envío?" preguntan SI
        // hay envío, no el total: eso es la cobertura.
        if (preg_match('/\b(cuenta|cuentan|tiene|tienen|hacen|hace|ase|asen|hay|ofrecen|manejan|trabajan) (con )?(el )?envios?\b/', $n)
            && ! preg_match('/\b(cuanto|total|precio|sale|saldria|seria|vale|cuesta|pagar|pago)\b/', $n)) return false;

        if (! preg_match('/\benvio\b/', $n)) return false;
        if (preg_match('/\b(incluido|incluyendo|en total|total|todo junto|mas el envio|con todo)\b/', $n)) return true;
        // "ya con el envío", "con envío": solo si pregunta cuánto.
        return (bool) preg_match('/\b(ya con|con el envio|con envio)\b/', $n)
            && (bool) preg_match('/\b(cuanto|precio|sale|saldria|seria|serian|vale|cuesta|pagar|queda|quedaria)\b/', $n);
    }

    /**
     * El total con el envío. Si no se sabe de dónde es, primero se pregunta el
     * municipio (y el total se le da después). En San Miguel el envío lo
     * confirmás vos. True si contestó.
     */
    private function dgTotal(string $paso, string $hola): bool
    {
        $f = $this->f;

        // Sin talla todavía: depende de la talla.
        $carrito = (array) $f->dato('carrito', []);
        $ops = $carrito ? [] : $this->guionOpcionesVistas();
        if (! $carrito && ! $ops) return false;

        if (! $f->dato('municipio')) {
            $f->poner('volver_a', $paso);
            $f->poner('pend_total', true);
            $this->dgDecir(trim($hola . "Con gusto 😊\n\n📦 Para cotizarle el costo del envío, ¿nos podría comentar de qué municipio nos escribe? 😊"), 'muni_envio');
            return true;
        }
        if ($this->entregaPropia()) {
            $this->dgDecir(trim($hola . '¿De qué colonia nos escribe, para confirmarle el costo del envío? 🚚'), 'colonia');
            return true;
        }

        $envio = (float) \App\Models\Setting::envio();
        $f->poner('envio', $envio);
        $f->poner('envio_dicho', true);
        $m = fn ($x) => '$' . number_format($x, 2);

        if ($carrito) {
            $lineas = []; $sub = 0;
            foreach ($carrito as $c) {
                $s = ProductSize::with('product')->find($c['id']);
                if (! $s) continue;
                $cant = max(1, (int) ($c['cant'] ?? 1));
                // Con la oferta del combo si aplica (3 × $25), no precio × cantidad.
                $linea = (float) $s->subtotalPara($cant);
                $sub += $linea;
                $lineas[] = '• ' . $cant . ' × *' . trim(preg_replace('/\s*\(.*$/u', '', (string) $s->product->name)) . '* talla ' . trim((string) $s->size) . ': ' . $m($linea);
            }
            $nota = array_filter($carrito, fn ($c) => empty($c['dicha'])) ? "\n(por 1 paquete; si lleva más, me dice cuántos)" : '';
            $txt = trim($hola !== '' ? $hola : 'Con gusto 😊') . "\n\n" . implode("\n", $lineas) . "\n• Envío: " . $m($envio) . "\n\n*Total: " . $m($sub + $envio) . '*' . $nota;
            // Ya eligió: después del total, lo del envío ("¿le parece bien?").
            if (in_array($paso, ['envio', 'municipio', 'muni_envio', 'depto'], true)) {
                $txt .= "\n\n¿Le parece bien? 😊";
                $paso = 'envio';
            }
            $this->dgDecir($txt, $paso);
            return true;
        }

        $l = array_map(fn ($o) => '• *Opción ' . $o['opcion'] . '* (' . trim(preg_replace('/\s*\(.*$/u', '', $o['nombre'])) . '): '
            . $m($o['precio']) . ' + ' . $m($envio) . ' de envío = *' . $m($o['precio'] + $envio) . '*', $ops);
        $this->dgDecir(trim($hola !== '' ? $hola : 'Con gusto 😊') . " Con el envío, por un paquete:\n\n" . implode("\n", $l), $paso);
        return true;
    }

    /** "Los otros": las presentaciones de su talla que todavía no vio, o a una persona. */
    private function dgLosOtros(): void
    {
        $f = $this->f;
        $vistos = array_column((array) $f->dato('fotos_enviadas', []), 'id');
        $tallas = $this->dgTallasSinElegir() ?: (array) $f->dato('tallas', []);
        $otras = $tallas ? $this->presentaciones([$tallas[0]], 'ambos')
            ->filter(fn ($s) => ! in_array((string) $s->id, $vistos, true))->values() : collect();

        if ($otras->isEmpty()) {
            $this->pasarAWil('quiere "los otros" (otro producto: uno que no hay o que llevó antes)', false);
            return;
        }

        $enviadas = [];
        $pre = 'Con gusto 😊 Estas son las otras de talla *' . $this->bonita($tallas[0]) . '* 👇';
        foreach ($this->dgVariadas($otras, max(1, (int) config('asistente.max_fotos', 4))) as $s) {
            $nro = count($enviadas) + 1;
            $this->dgTarjeta($s, $nro, $pre);
            $pre = '';
            $enviadas[] = ['opcion' => $nro, 'id' => (string) $s->id];
        }
        $f->poner('fotos_enviadas', $enviadas);
        $this->dgPreguntarDespuesDeFotos($this->guionOpcionesVistas());
    }

    /**
     * ¿Ya compró antes? Con su número se buscan sus datos: la última orden de
     * envío del chat y, si no hay, la libreta (de las guías). Se guardan para
     * no volver a preguntarle el municipio, el nombre ni la dirección.
     */
    private function dgCargarConocido(): void
    {
        $f = $this->f;
        if ($f->dato('conocido_visto')) return;
        $f->poner('conocido_visto', true);
        if ($this->conv->esExtranjero()) return;

        $o = null; $c = null;
        try { $o = $this->guionUltimaOrden(); } catch (\Throwable $e) {}
        try { $c = \App\Models\Cliente::buscar((string) $this->conv->telefono); } catch (\Throwable $e) {}

        $nombre = trim((string) ($o['nombre'] ?? '')) ?: trim((string) ($c['nombre'] ?? ''));
        $dir    = trim((string) ($o['direccion'] ?? '')) ?: trim((string) ($c['direccion'] ?? ''));
        $muniTx = trim((string) ($o['municipio'] ?? '')) ?: trim((string) ($c['municipio'] ?? ''));
        $depto  = trim((string) ($c['departamento'] ?? ''));

        $nombre = trim(preg_replace('/(?<!\d)[267]\d{3}[\s.\-]?\d{4}(?!\d)/u', '', $nombre), " ,.-");
        if ($nombre === '' || mb_strlen($dir) < 6) return;

        $muni = $muniTx !== '' ? (Municipios::buscarEn($muniTx) ?: Municipios::buscarEn($dir)) : Municipios::buscarEn($dir);
        $f->poner('conocido', [
            'nombre' => $nombre, 'direccion' => $dir, 'municipio' => (string) $muni,
            // Lo que llevó la vez pasada (de la última orden del chat o de la guía).
            'ultima' => $this->dgUltimaCompra((string) ($o['productos'] ?? '') ?: $this->dgProductosDeLaGuia()),
        ]);

        // El municipio ya se sabe: no se le pregunta.
        if ($muni && ! $f->dato('municipio') && $this->ponerMunicipio($muni)) {
            if (! $f->dato('departamento') && $depto !== '') {
                foreach ((array) $f->dato('deptos', []) as $d) {
                    if (Municipios::normalizar($d) === Municipios::normalizar($depto)) { $this->ponerDepartamento($d); break; }
                }
            }
            // Cliente activo: el envío no se le vuelve a explicar. En San Miguel
            // vale el que se le cobró la vez pasada (si se sabe).
            $envAntes = (float) ($o['envio'] ?? 0);
            if (! $this->entregaPropia()) {
                $f->poner('envio', (float) \App\Models\Setting::envio());
                $f->poner('envio_dicho', true);
            } elseif ($envAntes > 0 && $envAntes <= 20) {
                $f->poner('envio', $envAntes);
                $f->poner('envio_dicho', true);
            }
        }
    }

    /** Lo que dice la última guía de este número ("2 Calzoncito de noche talla M"). */
    private function dgProductosDeLaGuia(): string
    {
        try {
            $d = substr(preg_replace('/\D/', '', (string) $this->conv->telefono), -8);
            if (strlen($d) < 8) return '';
            $g = \App\Models\GuiaBorrador::whereRaw("REPLACE(REPLACE(REPLACE(COALESCE(telefono,''),' ',''),'-',''),'+','') LIKE ?", ['%' . $d])
                ->orderByDesc('id')->first();
            return $g ? (string) $g->descripcion : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * De "2 Calzoncito de noche talla M $20.00": la talla, la presentación
     * (si hoy hay), el tipo, si era de noche y cuántos. Null si no se entiende.
     */
    private function dgUltimaCompra(string $productos): ?array
    {
        foreach (preg_split('/\n+|;/', trim($productos)) as $l) {
            $l = trim($l);
            if ($l === '' || ! ($tallas = $this->dgTallas($l))) continue;
            $nl = Entender::normalizar($l);

            $mejor = null; $pts = 0;
            foreach ($this->presentaciones([$tallas[0]], 'ambos') as $s) {
                $nom = Entender::normalizar(preg_replace('/\(.*$/u', '', (string) $s->product->name));
                $hit = count(array_filter(explode(' ', $nom), fn ($w) => mb_strlen($w) >= 4 && str_contains($nl, $w)));
                if ($hit > $pts) { $pts = $hit; $mejor = $s; }
            }
            // "1 calzoncito magic talla L": si el Magic hoy no hay, no se le
            // ofrece otro como si fuera "lo mismo". Queda anotado el Magic.
            $prod = $this->dgProductoNombrado($l);
            if ($mejor && $prod && ! str_contains(Entender::normalizar((string) $mejor->product->name), $prod)) $mejor = null;
            $tipo = Entender::tipo($l);
            return [
                'talla'   => $tallas[0],
                'producto'=> $prod,
                'size_id' => $mejor ? (string) $mejor->id : null,
                'texto'   => mb_substr($l, 0, 120),
                'tipo'    => in_array($tipo, ['cinta', 'calzoncito'], true) ? $tipo : null,
                'noche'   => (bool) preg_match('/\bnoche|nocturn/', $nl),
                'cant'    => preg_match('/^\s*(\d{1,2})\b/', $l, $m) ? (int) $m[1] : null,
            ];
        }
        return null;
    }

    /** "Quiero lo mismo": la misma presentación y talla, si hay; si no, lo que hay de esa talla. */
    private function dgRecompra(array $u, string $texto): bool
    {
        $f = $this->f;
        $f->poner('tallas', [mb_strtoupper((string) $u['talla'])]);
        $f->poner('tallas_vistas', true);

        if (! empty($u['size_id']) && ($s = ProductSize::with('product')->find($u['size_id']))) {
            if ((int) $s->quantity > 0) {
                $f->poner('fotos_enviadas', [['opcion' => 1, 'id' => (string) $s->id]]);
                $this->dgElegir($s, $this->dgCantidadEn($texto));
                return true;
            }
            // Esa presentación se acabó: lo que hay en su talla, con el aviso de
            // que "eso" no hay (lo arma dgMostrar con lo anotado).
            $this->dgAnotarTipo((string) $s->product->name);
        }

        // Esa presentación hoy no está: lo que hay en su talla, del mismo tipo.
        $disp = array_map('mb_strtoupper', $this->tallasDisponibles());
        if (! in_array(mb_strtoupper((string) $u['talla']), $disp, true)) return false;   // ni la talla: a una persona
        $this->dgFiltroDeLoQueLlevo($u);
        $this->dgConTalla((string) $u['talla'], 'Con gusto 😊 ');
        return true;
    }

    /** Para mostrarle primero lo del mismo tipo que llevó (cinta o calzoncito, de noche). */
    private function dgFiltroDeLoQueLlevo(array $u): void
    {
        if (! empty($u['tipo'])) $this->f->poner('tipo_pedido', $u['tipo']);
        if (! empty($u['noche'])) $this->f->poner('noche_pedido', true);
        if (! empty($u['producto'])) $this->f->poner('producto_pedido', $u['producto']);
        if (! empty($u['tipo']) || ! empty($u['noche']) || ! empty($u['producto'])) $this->f->poner('pedido_en', count((array) $this->f->dato('turnos', [])));
    }

    /** "Una talla más grande", "una talla antes", "la que sigue": la talla vecina de la que llevó. */
    private function dgTallaRelativa(string $n, string $talla): ?string
    {
        $mas   = preg_match('/\b(una talla (mas|despues|arriba|mayor|siguiente)|talla mas grande|la (talla )?(que sigue|siguiente)|la otra talla mas grande|subir(le)? (de|una) talla|una mas grande)\b/', $n)
            || (preg_match('/\b(los|las|unos|unas)\s+(de\s+)?(talla\s+)?(mas|ms)\s+grandes?\b/', $n) && ! preg_match('/\b(paquetes?|bolsas?|fardos?|cajas?|unidades)\b/', $n));
        $menos = preg_match('/\b(una talla (antes|menos|abajo|menor|anterior|mas pequena|mas chica)|talla mas (pequena|chica)|la (talla )?anterior|bajar(le)? (de|una) talla|una mas (pequena|chica))\b/', $n);
        if (! $mas && ! $menos) return null;

        $orden = array_map('mb_strtoupper', (array) config('asistente.tallas', []));
        $i = array_search(mb_strtoupper($talla), $orden, true);
        if ($i === false) return null;
        $j = $mas ? $i + 1 : $i - 1;
        return $orden[$j] ?? null;
    }

    /** Contesta a "¿Se lo enviamos a nombre de…, en…?". */
    private function dgDatosConf(string $texto): void
    {
        $f = $this->f;
        $c = (array) $f->dato('conocido', []);
        $n = Entender::normalizar($texto);

        // Cuántos, si lo dijo ("sí, 2").
        $cant = $this->dgCantidadEn($texto) ?? (preg_match('/\b(\d{1,2})\b/', $n, $m) ? (int) $m[1] : null);
        if ($cant && ($sin = $this->dgSinCantidad())) {
            if ($cant > (int) config('asistente.max_paquetes', 10)) { $this->pasarAWil("pide {$cant} paquetes"); return; }
            $this->dgPonerCantidad($sin['i'], $cant);
        }

        $si = Entender::siNo($texto);
        $igual = (bool) preg_match('/\b(la misma|el mismo|misma direccion|mismos datos|igual|correcto|asi es|exacto|ahi mismo|alli mismo|si a esa|a esa misma)\b/', $n);
        $cambia = (bool) preg_match('/\b(otra direccion|otro lugar|otra persona|a nombre de|ya no vivo|me cambie|cambie de|es otra|no es ahi|no ahi)\b/', $n);

        // Cambió: los datos nuevos (si ya los mandó, se leen; si no, se piden).
        if ($si === false || $cambia || (Entender::pareceDireccion($texto) && ! $igual)) {
            $f->poner('conocido_respondido', true);
            // Cambió solo la dirección: el nombre sigue siendo el mismo.
            if (! preg_match('/\b(persona|a nombre|nombre|recibe|mi (mama|hermana|esposo|esposa|suegra|hija|hijo))\b/', $n)) {
                $f->poner('nombre', $c['nombre']);
            }
            // ¿Ya mandó los datos nuevos? (lo que queda sin el "no, a otra dirección")
            $resto = trim(preg_replace('/\b(no|si|es|para|a|otra direccion|otro lugar|otra persona|a nombre de|ya no vivo ahi|me cambie|cambie de casa|es otra|no es ahi|no ahi|mi (mama|papa|hermana|hermano|esposo|esposa|suegra|hija|hijo))\b[\s,.:]*/u', ' ', $n));
            $primero = trim((string) strtok(preg_replace('/^.*?(?:para mi \w+|a nombre de)\s*,?\s*/iu', '', $texto), "\n,"));
            $nom = Entender::pareceNombre($primero);
            if ((mb_strlen($resto) >= 12 && Entender::pareceDireccion($resto)) || ($nom && count(preg_split('/\s+/', trim($nom))) >= 2)) {
                $this->dgDatos(preg_replace('/^.*?(?:para mi \w+|a nombre de)\s*,?\s*/iu', '', $texto));
                return;
            }
            $this->dgPedirDatos('Con gusto 😊 ');
            return;
        }

        // Sí: los de la vez pasada.
        if ($si === true || $igual || $cant) {
            if (! $si && ! $igual && $cant) {   // solo dijo cuántos: falta que confirme los datos
                $this->dgDecir('¿Se lo enviamos a nombre de *' . $c['nombre'] . '*, en *' . $c['direccion'] . '*? 😊', 'datos_conf');
                return;
            }
            $f->poner('conocido_respondido', true);
            $f->poner('nombre', $c['nombre']);
            $f->poner('direccion', $c['direccion']);
            $this->dgPedirDatos('');
            return;
        }

        if (Entender::esCortesia($texto)) return;
        $this->dgNoEntendi('datos_conf', '');
    }

    /**
     * El día de entrega, como lo decís vos. Antes de las 2 p.m. sale hoy;
     * después, mañana. El domingo no se envía; lo del sábado llega el lunes.
     * (Los asuetos no los sabe: ahí lo ajustás vos.)
     */
    private function dgTextoEntrega(): string
    {
        $t = (array) config('asistente.entrega_textos', []);
        if (! $t) return '';
        try {
            $ahora = now('America/El_Salvador');
        } catch (\Throwable $e) {
            return '';
        }
        $corte = (int) config('asistente.entrega_corte_hora', 14);
        $dia = (int) $ahora->dayOfWeek;   // 0 domingo … 6 sábado
        $temprano = (int) $ahora->hour < $corte;

        if ($dia === 0) return (string) ($t['domingo'] ?? '');
        if ($dia === 6) return (string) ($temprano ? ($t['sabado_temprano'] ?? '') : ($t['sabado_tarde'] ?? ''));
        if ($dia === 5 && ! $temprano) return (string) ($t['viernes_tarde'] ?? '');
        return (string) ($temprano ? ($t['temprano'] ?? '') : ($t['tarde'] ?? ''));
    }

    /** ¿Se echó para atrás o pide algo distinto a lo que se le está armando? */
    private function dgSeArrepiente(string $n): bool
    {
        return (bool) preg_match('/\b(cuando (tenga|haya|tengan|les? (llegue|entre))|que no sea|no sea de|mejor no|ya no (lo |los |la |las )?(quiero|ocupo|necesito)|no por ahora|por ahora no|ahorita no|despues (le )?(escribo|aviso|confirmo)|lo voy a pensar|lo pienso|no seria|no lo quiero|no los quiero|cancel)\b/', $n);
    }

    /**
     * La imagen de la tabla de tallas: una dirección (https://…) o un archivo
     * dentro de public/ (por defecto public/img/tabla-tallas.jpg). Null si no está.
     */
    /** La imagen de la tabla de tallas con un saludo de pie (sin pregunta: la pregunta va después). */
    private function dgSaludoConTabla(string $hola): bool
    {
        $img = $this->dgImagenTallas();
        if (! $img) return false;
        try {
            \App\Services\WhatsappApi::enviarImagen($this->conv, $img, trim($hola . 'Será un gusto ayudarle 👶💙 Aquí le dejamos nuestra tabla de tallas por peso.'), null, true);
            $this->f->poner('tallas_vistas', true);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function dgImagenTallas(): ?string
    {
        $img = trim((string) config('asistente.imagen_tallas', ''));
        if ($img === '') return null;
        if (preg_match('#^https?://#i', $img)) return $img;
        try {
            if (function_exists('public_path') && is_file(public_path(ltrim($img, '/')))) return url('/' . ltrim($img, '/'));
        } catch (\Throwable $e) {
        }
        return null;
    }

    /** "¿Más unidades?", "¿paquete más grande?", "¿vienen con más pañales?" */
    private function dgPideMasUnidades(string $n): bool
    {
        return (bool) preg_match('/\b(por mas cantidad|x mas cantidad|mas cantidad|cajas?|fardos?|de \d{2,3} (unidades|panales|panitos|piezas)|paquetes? (grandes?|mas grandes?)|solo (ese|esos|asi) (paquete|venden)|solamente asi venden|los que traen mas|que lleven mas|mas unidades|mas panales|mas pampers|mas cantidad de panales|(paquete|paquetes|bolsa|bolsas|presentacion|presentaciones) (mas grande|de mas)|traen? mas|vengan? con mas|venga con mas|con mas unidades|de mas unidades|mas de \d+ (unidades|panales))\b/', $n);
    }

    /** Las presentaciones de su talla con más unidades que las que vio; si no hay, se le dice cuál trae más. */
    private function dgMasUnidades(): void
    {
        $f = $this->f;
        $tallas = $this->dgTallasSinElegir() ?: (array) $f->dato('tallas', []);
        if (! $tallas) { $this->pasarAWil('pregunta por paquetes con más unidades', false); return; }
        $t = $tallas[0];

        $todas = $this->presentaciones([$t], 'ambos');
        $vistos = array_column((array) $f->dato('fotos_enviadas', []), 'id');
        $maxVisto = (int) $todas->filter(fn ($s) => in_array((string) $s->id, $vistos, true))->max('unidades');
        $mas = $todas->filter(fn ($s) => (int) $s->unidades > $maxVisto)->sortByDesc('unidades')->values();

        if ($mas->isNotEmpty()) {
            $enviadas = [];
            $pre = 'Con gusto 😊 Estas traen más unidades en talla *' . $this->bonita($t) . '* 👇';
            foreach ($mas->take(max(1, (int) config('asistente.max_fotos', 4))) as $s) {
                $nro = count($enviadas) + 1;
                $this->dgTarjeta($s, $nro, $pre);
                $pre = '';
                $enviadas[] = ['opcion' => $nro, 'id' => (string) $s->id];
            }
            $f->poner('fotos_enviadas', $enviadas);
            $f->poner('dpaso', 'opciones');
            $this->dgPreguntarDespuesDeFotos($this->guionOpcionesVistas());
            return;
        }

        $mayor = $todas->sortByDesc('unidades')->first();
        if (! $mayor) { $this->pasarAWil('pregunta por paquetes con más unidades', false); return; }
        $paso = (string) ($f->dato('dpaso') ?: 'opciones');
        $nro = null;
        foreach ((array) $f->dato('fotos_enviadas', []) as $e) if ((string) $e['id'] === (string) $mayor->id) $nro = $e['opcion'];
        $cual = $todas->count() > 1 && $nro
            ? 'la *opción ' . $nro . '* (' . trim(preg_replace('/\s*\(.*$/u', '', (string) $mayor->product->name)) . '), de *' . (int) $mayor->unidades . ' unidades*'
            : 'la de *' . (int) $mayor->unidades . ' unidades*';
        $this->dgDecir('En talla *' . $this->bonita($t) . '* por el momento la presentación que trae más es ' . $cual . ' 😊', $paso);
    }

    /**
     * Tu texto de "Día vs Noche" (config/asistente.php), el de calzoncito o el
     * de cinta según lo que está viendo. Null si no aplica (no hay de día y de
     * noche del mismo tipo entre lo que vio).
     */
    private function dgTextoDiaNoche(array $ops): ?string
    {
        $textos = (array) config('asistente.dia_noche_textos', []);
        if (! $textos || ! $ops) return null;
        $tipos = array_values(array_unique(array_map(fn ($o) => mb_strtolower($o['tipo']), $ops)));
        $hayNoche = (bool) array_filter($ops, fn ($o) => $o['noche']);
        $hayDia   = (bool) array_filter($ops, fn ($o) => ! $o['noche']);
        if (count($tipos) !== 1 || ! $hayNoche || ! $hayDia) return null;
        $t = trim((string) ($textos[$tipos[0]] ?? ''));
        return $t !== '' ? $t : null;
    }

    /**
     * Hasta $max presentaciones, sin dejar afuera ningún tipo: primero una de
     * cada combinación (cinta / calzoncito, de día / de noche), después las
     * demás. Siempre en el orden del catálogo.
     */
    private function dgVariadas($lista, int $max)
    {
        $lista = collect($lista)->values();
        if ($lista->count() <= $max) return $lista;

        $clave = fn ($s) => mb_strtolower($this->tipoDe((string) $s->product->name)) . '|'
            . (preg_match('/noche|nocturn/iu', (string) $s->product->name) ? 'noche' : 'dia');

        $elegidos = [];
        $vistos = [];
        foreach ($lista as $i => $s) {
            $k = $clave($s);
            if (! isset($vistos[$k])) { $vistos[$k] = true; $elegidos[$i] = true; }
        }
        foreach ($lista as $i => $s) {
            if (count($elegidos) >= $max) break;
            $elegidos[$i] = true;
        }
        ksort($elegidos);
        return $lista->only(array_slice(array_keys($elegidos), 0, max($max, count($vistos))))->values();
    }

    /**
     * 🚚 Cómo termina la leyenda del envío (Wil, 1/1/2027). Antes terminaba en
     * "Hasta su casa o lugar de trabajo" sin pregunta, y el cliente no sabía
     * qué seguía: 108 chats de diciembre se quedaron ahí.
     *  · Ya eligió qué llevar      → "Si desea que se lo enviemos, me ayuda con su nombre y dirección 😊"
     *  · Ya vio las opciones       → "¿Cuál de las opciones desea que le enviemos? 😊"
     *  · Todavía no dijo talla     → "¿Qué talla usa su bebé o cuánto pesa? …"
     *    (no se le piden datos sin saber qué quiere ni si lo tenemos)
     */
    private function dgCierreEnvio(): string
    {
        $f = $this->f;
        if ((array) $f->dato('carrito', []) || $f->dato('elegido')) {
            return 'Si desea que se lo enviemos, me ayuda con su nombre y dirección 😊';
        }
        if ((array) $f->dato('fotos_enviadas', [])) {
            return '¿Cuál de las opciones desea que le enviemos? 😊';
        }
        return '¿Qué talla usa su bebé o cuánto pesa? Así le digo qué presentaciones tenemos disponibles 😊';
    }

    /** La leyenda del envío + su cierre. */
    private function dgLeyendaConCierre(string $leyenda): string
    {
        return trim($leyenda) . "\n\n" . $this->dgCierreEnvio();
    }

    /** Al chat le pone la etiqueta de pedido (pestaña Pedidos). */
    private function dgAPedidos(): void
    {
        static::$hablando = false;
        try {
            Etiquetado::marcarIntencion($this->conv);
        } catch (\Throwable $e) {
        } finally {
            static::$hablando = true;
        }
    }

    /** ¿Es tu respuesta de "¿cuándo tendrán?" (la del barco)? */
    private function dgEsFaqIngreso(string $faq): bool
    {
        foreach ((array) config('asistente.respuestas', []) as $r) {
            if (in_array('cuando tendran', (array) ($r['palabras'] ?? []), true)) return trim((string) $r['texto']) === trim($faq);
        }
        return false;
    }

    /** "¿Ya ingresaron?" sin talla: ¿para qué talla?, con la lista de las que hay. */
    private function dgPedirTallaIngreso(string $hola): void
    {
        $this->f->poner('tallas_vistas', true);
        $this->dgDecir($hola . "¿Para qué talla necesita? 😊 Estas son las tallas que tenemos:\n\n" . implode("\n", $this->guionLineasTallas()), 'talla');
    }

    /**
     * La primera vez que se le pide la talla. Antes era "¿Qué talla usa su
     * bebé o cuánto pesa?" a secas, y se sentía brusco: muchos dejaban de
     * contestar. Se le explica por qué se pregunta (cada talla tiene su precio).
     */
    private function pideTallaAmable(): string
    {
        return 'Será un gusto ayudarle. Como cada talla tiene un precio diferente, ¿podría indicarnos la talla o el peso de su bebé? Así podremos brindarle información precisa de inmediato 👶💙';
    }

    /** Las tallas que hay, con sus libras, escritas (sin botones). */
    private function dgPedirTalla(string $hola): void
    {
        // Ya se le mandó el saludo con la tabla en las últimas 24 h (vuelve a
        // tocar el anuncio): no se le repite entero, solo la pregunta.
        if (! $this->f->dato('tallas_vistas')) {
            try {
                $ya = \App\Models\WaMensaje::where('conversacion_id', $this->conv->id)->where('direccion', 'saliente')
                    ->where('created_at', '>=', now()->subDay())
                    ->where(fn ($q) => $q->where('texto', 'like', '%Como cada talla tiene un precio diferente%')
                        ->orWhere('texto', 'like', '%Para qué talla o peso necesita la información%'))->exists();
                if ($ya) {
                    $this->f->poner('tallas_vistas', true);
                    $this->dgDecir(trim($hola . '¿Para qué talla o peso necesita la información? 😊'), 'talla');
                    return;
                }
            } catch (\Throwable $e) {
            }
        }

        // Primera vez: la imagen con la tabla de tallas (si está puesta), con la
        // pregunta de pie. Si no hay imagen, la lista escrita de siempre.
        if (! $this->f->dato('tallas_vistas') && ($img = $this->dgImagenTallas())) {
            $this->f->poner('tallas_vistas', true);
            try {
                \App\Services\WhatsappApi::enviarImagen($this->conv, $img, trim($hola . $this->pideTallaAmable()), null, true);
                $this->f->poner('dpaso', 'talla');
                $this->f->paso = 'diagrama · talla';
                return;
            } catch (\Throwable $e) {
                // Si la imagen no sale, va la lista escrita.
            }
        }

        if (! $this->f->dato('tallas_vistas')) {
            $this->f->poner('tallas_vistas', true);
            $lista = "Estas son las tallas que tenemos:\n\n" . implode("\n", $this->guionLineasTallas());
            $this->dgDecir($hola . $this->pideTallaAmable() . "\n\n" . $lista, 'talla');
            return;
        }
        $this->dgDecir($hola . '¿Qué talla usa su bebé o cuánto pesa? 😊', 'talla');
    }

    private function dgTalla(string $texto, string $hola): void
    {
        $nR = Entender::normalizar($texto);
        // "De 4kilo a 8" (6052 1373): la unidad va pegada al primer número. Se
        // pasa al final ("4 a 8 kilo") para que lo vea el rango de abajo.
        // Antes se tomaba 4 kg (8.8 lb → RN).
        $nR = preg_replace('/\b(\d{1,3})\s*(kilos?|quilos?|kgs?|libras?|lbs?)\s*(a|-|hasta)\s*(\d{1,3})\b(?!\s*(kilos?|quilos?|kgs?|kg|libras?|lbs?|lb)\b)/', '$1 a $4 $2', $nR);

        // "De 37 a 64 libras", "de 13 a 24 libras": el rango de una talla tal
        // cual. Antes se tomaba el número mayor (64 lb → 8 a 14 años, 24 lb → L).
        if (preg_match('/\b(\d{1,3})\s*(a|-|y|hasta|\s)\s*(\d{1,3})\s*(libras?|lbs?|lb|kilos?|quilos?|kgs?|kg)\b/', $nR, $rg)) {
            $enKg = (bool) preg_match('/^(k|q)/', $rg[4]);
            foreach ((array) config('tallas_peso', []) as $tk => $rango) {
                if (preg_match('/(\d+)\s*[–-]\s*(\d+)\s*' . ($enKg ? 'kg' : 'lb') . '/u', (string) $rango, $rr) && (int) $rr[1] === (int) $rg[1] && (int) $rr[2] === (int) $rg[3]) {
                    $nombre = $tk;
                    foreach ($this->tallasDisponibles() as $td) if (mb_strtoupper($td) === mb_strtoupper($tk)) $nombre = $td;
                    $this->dgAnotarTipo($texto);
                    $this->dgConTalla($nombre, $hola);
                    return;
                }
            }
            // "De 27 a 64 libras" (7672 6712): copió el rango de la 4 a 7
            // (37–64) con un número mal. Si un extremo es igual y el otro
            // está cerca, es esa talla (antes: 64 lb → 8 a 14).
            $casi = [];
            foreach ((array) config('tallas_peso', []) as $tk => $rango) {
                if (preg_match('/(\d+)\s*[–-]\s*(\d+)\s*' . ($enKg ? 'kg' : 'lb') . '/u', (string) $rango, $rr)
                    && (((int) $rr[1] === (int) $rg[1] && abs((int) $rr[2] - (int) $rg[3]) <= 10)
                        || ((int) $rr[2] === (int) $rg[3] && abs((int) $rr[1] - (int) $rg[1]) <= 10))) $casi[] = $tk;
            }
            if (count($casi) === 1) {
                $nombre = $casi[0];
                foreach ($this->tallasDisponibles() as $td) if (mb_strtoupper($td) === mb_strtoupper($casi[0])) $nombre = $td;
                $this->dgAnotarTipo($texto);
                $this->dgConTalla($nombre, $hola);
                return;
            }
            // "De 40 a 60 libras" (no es el rango de una talla): se toma el
            // punto medio (50 lb → XXXL). Antes se tomaba el mayor (60 → 8 a 14).
            $a = (float) $rg[1]; $b = (float) $rg[3];
            if ($b > $a && $b - $a <= 30) {
                $medio = ($a + $b) / 2;
                $lb = $enKg ? $medio * 2.2046 : $medio;
                $this->dgAnotarTipo($texto);
                $this->dgConPeso(['kg' => round($lb * 0.4536, 2), 'dicho' => rtrim(rtrim(number_format($lb, 1), '0'), '.') . ' lb'], $hola);
                return;
            }
        }

        // "4XL", "5XL": no existen. La más grande de bebé es la XXXL; después, la de niño.
        if (preg_match('/\b(4\s*xl|5\s*xl|xxxxl|4\s*xg|xxxxg)\b/', $nR)) {
            $this->dgDecir(trim($hola . 'Nuestra talla más grande de bebé es la *XXXL* (39–55 lb) 😊 Después sigue la de *4 a 7 años* (37–64 lb). ¿Cuánto pesa? Así le digo cuál le queda 😊'), 'talla');
            return;
        }

        // "De 0 a 6 meses": quiere de recién nacido en adelante, no "6 meses".
        if (preg_match('/\b(de\s+)?(0|o|cero)\s*(a|-|hasta)\s*(\d{1,2})\s*mes(es)?\b/', $nR)) {
            $this->dgDecir(trim($hola . 'Para recién nacido es la talla *RN* (hasta unas 10 libras) y después sigue la *S* (9–18 lb) 😊 ¿Cuánto pesa su bebé? Así le mando la que le queda 😊'), 'talla');
            return;
        }

        // Ya dijo el peso y después la edad ("70 libras… él tiene 4 años"):
        // manda el peso; no se le vuelve a preguntar cuánto pesa.
        if (! $this->dgTallas($texto) && ! Entender::peso($texto) && ($lbYa = $this->f->dato('peso_lb')) !== null
            && $this->dgEdadEnMeses($nR) !== null && (array) $this->f->dato('fotos_enviadas', [])) {
            $this->dgConPeso(['kg' => round((float) $lbYa * 0.4536, 2), 'dicho' => $lbYa . ' lb'],
                trim($hola . 'Lo que manda es el peso 😊 Con ' . rtrim(rtrim(number_format((float) $lbYa, 1), '0'), '.') . ' libras, aunque tenga esa edad, le queda esta talla.') . "\n\n");
            return;
        }

        $this->dgAnotarTipo($texto);
        // "Mándeme 2 paquetes de … talla XL": los 2 se guardan para cuando elija.
        if (($c = $this->dgCantidadEn($texto) ?? Entender::cantidad($texto, true)) !== null && $this->dgTallas($texto)) $this->f->poner('cant_pend', $c);
        $tallas = $this->dgTallas($texto);
        // "Talla M es muy chiquito, sería XG" (7506 9353): la M la descarta;
        // se toma solo la que dice después. Antes se le mandaban las dos.
        if (count($tallas) > 1) {
            $nD = Entender::normalizar($texto);
            if (preg_match('/\b(chiquit\w*|pequen\w*|apretad\w*|ya no le queda\w*|no le queda\w*|le queda\w* (chic|pequen)\w*)\b/', $nD)
                && preg_match_all('/\b(seria|mejor|mas bien|entonces|ocupo|necesito|quiero|mandeme|deme)\b/', $nD, $mm, PREG_OFFSET_CAPTURE)) {
                $ult = end($mm[0]);
                $despues = $this->dgTallas(substr($nD, $ult[1]));
                if (count($despues) === 1) $tallas = $despues;
            }
        }
        // "Talla L, pesa como 38 lb" (6840 3932): el peso no cabe en la talla
        // que dijo. Manda el peso (antes se le mandaba la L). No si es el
        // rango de la talla ("XL de 12 a 17 kg").
        if (count($tallas) === 1 && ($pT = Entender::peso($texto))
            && ! preg_match('/\d+([.,]\d+)?\s*(lb|lbs|libras?|kg|kilos?|k)?\s*(a|al|-|hasta)\s*\d+/', Entender::normalizar($texto))) {
            $lbT = ! empty($pT['kg']) ? (float) $pT['kg'] * 2.2046 : ((float) ($pT['valor'] ?? 0) >= 26 ? (float) $pT['valor'] : null);
            $rT = $this->guionRangoLb(mb_strtoupper($tallas[0]));
            if ($lbT !== null && $rT && ($lbT > $rT[1] || $lbT < $rT[0])) {
                $pl = $this->pesoDe($tallas[0]);
                $this->dgConPeso($pT, trim($hola . 'La talla *' . $this->bonita($tallas[0]) . '* es de *' . ($pl !== '' ? $pl : $rT[0] . '–' . $rT[1] . ' lb') . '* 😊') . "\n\n");
                return;
            }
        }
        if ($tallas) {
            // Pide dos o más tallas: no se contesta nada, te lo pasa a vos.
            if (count($tallas) > 1) {
                if (count($tallas) <= 3 && ! (array) $this->f->dato('carrito', [])) { $this->dgConVariasTallas($tallas, $hola); return; }
                $this->pasarAWil('pide varias tallas (' . implode(', ', $tallas) . ')', false);
                return;
            }
            // "¿El XL para qué edad es?": se le contesta (va por peso) antes de las fotos.
            $nEdad = Entender::normalizar($texto);
            if (preg_match('/\b(para (que|cuanta) edad|que edad|de que edad|hasta (que|cuantos|cuantas) (edad|meses|anos|libras|kilos)|para cuantos (meses|anos|kilos|libras|quilos)|cuantos (kilos|quilos)|cuantos meses|para (que|cuanto) peso|que peso|cuantas libras|hasta cuanto (peso|pesa)|(da|llega|aguanta|es|sirve) hasta (las |los )?\d+|hasta (las |los )?\d+ (libras|lb|lbs))\b/', $nEdad)
                && ($pl = $this->pesoDe($tallas[0])) !== '') {
                $hola .= 'La talla *' . $this->bonita($tallas[0]) . '* va por peso: de *' . $pl . "* 😊 (la edad cambia mucho de un bebé a otro)\n\n";
            }
            $this->dgConTalla($tallas[0], $hola . $this->dgNotaAlias($texto, $tallas[0]));
            return;
        }

        if ($p = Entender::peso($texto)) { $this->dgConPeso($p, $hola); return; }

        // Dice la edad (o que no ha nacido), aunque sea el primer mensaje.
        if ($this->dgEdadEnMeses(Entender::normalizar($texto)) !== null && $this->dgSuelto($texto, 'talla', $hola)) return;

        // Cliente que ya compró y pide sin decir talla ("necesito pañales",
        // "me manda un paquete"): lo que hacés vos, "¿sería la misma orden?".
        $nt = Entender::normalizar($texto);
        if (($u = $this->f->dato('conocido.ultima')) && ! empty($u['talla']) && ! $this->f->dato('recompra_preguntada')
            && preg_match('/\b(necesito|ocupo|quiero|quisiera|queria|mandeme|envieme|me (manda|envia|puede mandar|puede enviar|podria mandar|podria enviar)|encargar|pedir|hacer (un|el) pedido)\b/', $nt)
            && ! preg_match('/\?|\b(precio|cuanto|ya (tiene|tienen|hay|llegaron|trajeron)|aun no|todavia)\b/', $texto . ' ' . $nt)) {
            // "Me manda este": habla de una foto o un mensaje que citó, que el
            // asistente no ve. Lo de la vez pasada puede ser otra cosa: a vos.
            if (preg_match('/\b(este|esta|estos|estas|ese|esa|esos|esas)\b/', $nt) && ! preg_match('/\b(mismo|misma|mismos|mismas) (pedido|orden)\b/', $nt)) {
                $this->pasarAWil('pide "este" (habla de una foto o mensaje que citó)', false);
                return;
            }
            // Lo que llevó ya no hay en esa talla: se le dice de una vez, en vez
            // de preguntarle si lo quiere y después tener que desdecirse.
            if (! $this->dgUltimaHay($u)['talla']) {
                $this->marcarAgotado();
                $this->f->poner('sin_talla', mb_strtoupper((string) $u['talla']));
                $this->dgDecir(trim(($hola !== '' ? $hola : 'Con gusto 😊 ') . 'Lo que llevó la vez pasada' . $this->dgLoDeLaVezPasada($u)
                    . ' en este momento no lo tenemos 😔 Apenas entre le avisamos por aquí.'), 'talla');
                return;
            }
            $this->f->poner('recompra_preguntada', true);
            $this->dgDecir(trim(($hola !== '' ? $hola : 'Con gusto 😊 ') . '¿Le enviamos lo mismo de la vez pasada' . $this->dgLoDeLaVezPasada($u) . '?'), 'recompra');
            return;
        }

        // Pregunta algo en el primer mensaje ("¿ya tienen de calzoncito?",
        // "aún no han ingresado"): se contesta eso, no solo el saludo.
        if ($this->f->dato('conocido') && ! Entender::esSaludo($texto) && $this->dgSuelto($texto, 'talla', $hola)) return;

        // Cliente activo (ya compró): sin tabla ni envío. Solo el saludo; él
        // dice qué quiere ("lo mismo", "una talla más grande", "talla M"…).
        if ($hola !== '' && $this->f->dato('conocido')) {
            // Viene del anuncio ("¿Cuál es las promociones de Diciembre?") o
            // pregunta precio/información: se le pide la talla, no "¿en qué le
            // podemos servir?" (que no contesta lo que preguntó).
            if (preg_match('/\b(promocion\w*|oferta\w*|precios?|informacion|cuanto (cuesta|vale|sale)|que (cuesta|vale))\b/', Entender::normalizar($texto))) {
                // "¿Qué cuestan los XL con cinta?" (6005 8866): ya dijo la talla;
                // se le muestran, en vez de preguntarle la talla otra vez.
                if ($this->dgTallas($texto)) { $this->dgTalla($texto, '¡Hola, buenas! 😊 '); return; }
                $this->dgDecir('¡Hola, buenas! 😊 ¿Para qué talla o peso necesita la información?', 'talla');
                return;
            }
            $this->dgDecir('¡Hola, buenas! 😊 ¿En qué le podemos servir?', 'talla');
            return;
        }

        // Cliente activo que saluda otra vez ("Hola" y luego "Buenas tardes"):
        // ya se le saludó; no se le manda el saludo de cliente nuevo.
        if ($this->f->dato('conocido') && ! $this->f->dato('tallas_vistas')
            && preg_match('/^(\s*(hola|holi|ola|buenas|buenos|buena|buen|dias|dia|tardes|tarde|noches|noche|que tal|como esta|saludos|bendiciones)[\s,.!]*)+$/', Entender::normalizar($texto))) return;

        // "¿Los Pampers son en forma de calzoncito?": se le contesta y se pide la talla.
        if (in_array(Entender::tipo($texto), ['cinta', 'calzoncito'], true) && (str_contains($texto, '?') || preg_match('/^(los|las|son|es|tienen|hay|y)\b/', Entender::normalizar($texto))) && ! (array) $this->f->dato('fotos_enviadas', [])) {
            $cual = Entender::tipo($texto) === 'calzoncito' ? 'calzoncito' : 'cinta (de pegar a los lados)';
            $this->dgDecir(trim($hola . 'Sí 😊 Tenemos de calzoncito (tipo pants) y de cinta. ¿Qué talla usa su bebé o cuánto pesa? Así le mando las de ' . $cual . ' 😊'), 'talla');
            return;
        }
        // Primer mensaje (saludo, "información", "¿tiene pampers?"): se pide la talla.
        // "¿Cuáles son las promociones de diciembre?" es el texto del anuncio
        // (sirve para saber de cuál viene): NO se contestan promociones, se
        // empieza normal pidiendo la talla o el peso.
        if ($hola !== '' || Entender::esSaludo($texto) || ! $this->f->dato('tallas_vistas')) { $this->dgPedirTalla($hola); return; }

        if (Entender::esCortesia($texto)) return;
        if ($this->dgSuelto($texto, 'talla')) return;
        // Ya vio fotos y dice "de estos", "esos voy a querer": es elegir.
        if ((array) $this->f->dato('fotos_enviadas', []) && $this->dgEligeEste($texto)) { $this->f->poner('dpaso', 'opciones'); $this->dgOpciones($texto); return; }
        $this->dgNoEntendi('talla', '¿Qué talla usa su bebé o cuánto pesa? 😊');
    }

    /**
     * Pidió varias ("M y XL"): se le mandan las presentaciones de TODAS las
     * que hay, cada grupo con su talla arriba. Las que no hay, se le avisa.
     */
    private function dgConVariasTallas(array $tallas, string $hola): void
    {
        $disp = array_map('mb_strtoupper', $this->tallasDisponibles());
        $hay = array_values(array_filter($tallas, fn ($t) => in_array(mb_strtoupper($t), $disp, true)));
        $no  = array_values(array_diff($tallas, $hay));

        if (! $hay) { $this->dgConTalla($tallas[0], $hola); return; }

        $antes = $hola;
        if ($no) {
            $this->marcarAgotado();
            $antes .= 'En este momento no tenemos talla ' . $this->unir(array_map(fn ($t) => $this->bonita($t), $no)) . " 😔\n\n";
        }

        $this->f->poner('tallas', array_map('mb_strtoupper', $hay));
        $this->dgMostrar($antes);
    }

    /** Dijo una talla: si hay, las presentaciones; si no, el peso para sugerir. */
    private function dgConTalla(string $talla, string $hola): void
    {
        $f = $this->f;
        $disp = array_map('mb_strtoupper', $this->tallasDisponibles());

        // "Usa G pero ya le quedan pequeños": la que sigue, no la misma.
        try {
            $ult = Entender::normalizar((string) optional(WaMensaje::where('conversacion_id', $this->conv->id)
                ->where('direccion', 'entrante')->latest('id')->first(['texto']))->texto);
            if (($sig = $this->dgTallaRelativa($ult, $talla)) && mb_strtoupper($sig) !== mb_strtoupper($talla)
                && preg_match('/\b(usa|ocupa|utiliza|uso|ocupo|compro|le compro|es)\b/', $ult)) {
                $hola = trim($hola . ' Si la *' . $this->bonita($talla) . '* ya le queda pequeña, la que sigue es la *' . $this->bonita($sig) . '* 😊') . "\n\n";
                $talla = $sig;
            }
        } catch (\Throwable $e) {
        }

        if (in_array(mb_strtoupper($talla), $disp, true)) {
            $f->poner('tallas', [mb_strtoupper($talla)]);
            $this->dgMostrar($hola);
            return;
        }

        $this->marcarAgotado();
        $f->poner('sin_talla', mb_strtoupper($talla));

        // Ya eligió de otra talla: se le avisa que esta no hay y se sigue.
        if ($f->dato('carrito')) {
            $this->dgDespuesDeElegir('En este momento no tenemos talla ' . $this->bonita($talla) . " 😔\n\n");
            return;
        }

        if ($f->dato('peso_lb') !== null) {
            $this->dgSugerir((float) $f->dato('peso_lb'), $hola . 'En este momento no tenemos talla ' . $this->bonita($talla) . ' 😔 ');
            return;
        }

        $quien = in_array(mb_strtoupper($talla), array_map('mb_strtoupper', (array) config('asistente.tallas_nino', [])), true) ? 'el niño o la niña' : 'su bebé';
        // Lo que contestás vos: agotado, se le avisa apenas entre, y por el peso
        // se ve si otra talla le sirve.
        $this->dgDecir($hola . 'En este momento no tenemos talla ' . $this->bonita($talla) . " 😔 Apenas entre le avisamos por aquí.\n\n"
            . "Si gusta, dígame cuánto pesa {$quien} y le digo si otra talla le puede quedar 😊", 'peso');
    }

    private function dgConPeso(array $p, string $hola): void
    {
        $f = $this->f;

        if (! empty($p['kg'])) {
            $lb = str_ends_with((string) ($p['dicho'] ?? ''), 'lb') ? (float) $p['dicho'] : round($p['kg'] * 2.2046, 1);
        } else {
            $v = (float) ($p['valor'] ?? 0);
            if ($v <= 0) { $this->dgPedirTalla($hola); return; }
            if ($v <= 25) {
                $f->poner('peso_pend', $v);
                $num = rtrim(rtrim(number_format($v, 1), '0'), '.');
                $this->dgDecir($hola . "¿Son {$num} libras o {$num} kilos?", 'unidad');
                return;
            }
            $lb = $v;
        }

        $f->poner('peso_lb', $lb);
        $this->dgPorPeso($lb, $hola);
    }

    private function dgPeso(string $texto, string $hola): void
    {
        // Le pedimos el peso, pero puede contestar con otra talla.
        $this->dgAnotarTipo($texto);
        if ($t = $this->dgTallas($texto)) { $this->dgConTalla($t[0], $hola . $this->dgNotaAlias($texto, $t[0])); return; }
        if ($p = Entender::peso($texto)) { $this->dgConPeso($p, $hola); return; }
        if (Entender::esCortesia($texto)) return;
        // "Ummm no", "ay no sé" (7278 2418, 7629 9218): le dijimos qué tallas usa
        // a esa edad y no sabe el peso. Lo que hacés vos: la más grande de las
        // dos ("lo más seguro es XXL"), en vez de quedarse callado.
        $nP = Entender::normalizar($texto);
        if (($pistaE = (string) $this->f->dato('pista_edad', '')) !== ''
            && (preg_match('/^(\w+ )?(no|nop|nel|no se|no lo se|no se cuanto( pesa)?|no sabria|ni idea|la verdad no( se)?)( (la verdad|exactamente|bien|cuanto pesa|el peso))?$/', $nP)
                // "Fíjese que por el momento no" (7477 1935), "no lo he pesado".
                || (mb_strlen($nP) <= 60 && preg_match('/\b(no se|no lo se|no sabria|ni idea|no lo he pesado|no la he pesado|no tengo (el|su) peso|no se su peso)\b|(^|\s)(por el momento|ahorita|la verdad) no$/', $nP)))) {
            $disp = array_map('mb_strtoupper', $this->tallasDisponibles());
            $deEdad = array_values(array_filter(array_unique(array_map('mb_strtoupper', $this->dgTallas(str_replace('*', ' ', $pistaE)))), fn ($t) => in_array($t, $disp, true)));
            if ($deEdad) {
                $orden = array_map('mb_strtoupper', (array) config('asistente.tallas', []));
                usort($deEdad, fn ($a, $b) => (array_search($a, $orden, true) ?: 0) <=> (array_search($b, $orden, true) ?: 0));
                $t = end($deEdad);
                $nombre = $t;
                foreach ($this->tallasDisponibles() as $td) if (mb_strtoupper($td) === $t) $nombre = $td;
                $this->f->quitar('pista_edad');
                $this->dgConTalla($nombre, 'No se preocupe 😊 Para esa edad lo más seguro es la talla *' . $this->bonita($nombre) . "* 👇\n\n");
                return;
            }
        }
        if ($this->dgSuelto($texto, 'peso')) return;
        // "Mi bebé es algo grande", "es gordito": no sabe el peso. Una vez se le
        // pide de otra forma (antes se pasaba a vos y se quedaba sin respuesta).
        if (preg_match('/\b(es|esta|bien|muy|algo|bastante)\s+(grande|grandecit[oa]|grandote|gordit[oa]|gordo|gorda|grandesit[oa]|largo|larga|alto|alta)\b|\b(no se|no lo se|no se cuanto) (pesa|el peso)\b/', Entender::normalizar($texto))
            && ! $this->f->dato('peso_reasked')) {
            $this->f->poner('peso_reasked', true);
            $this->dgDecir('Entiendo 😊 Para darle la talla exacta: ¿qué talla usa ahora (la que dice el paquete que está usando)? O si sabe más o menos cuánto pesa, también me sirve 😊', 'peso');
            return;
        }
        // Ya vio fotos y dice "de estos", "esos voy a querer": es elegir.
        if ((array) $this->f->dato('fotos_enviadas', []) && $this->dgEligeEste($texto)) { $this->f->poner('dpaso', 'opciones'); $this->dgOpciones($texto); return; }
        $this->dgNoEntendi('peso', '¿Cuánto pesa su bebé? Por ejemplo: *25 libras* 😊');
    }

    private function dgUnidad(string $texto): void
    {
        // "5 kilos" de una vez: ese es el peso (manda lo nuevo).
        if (($p = Entender::peso($texto)) && (! empty($p['kg']) || (float) ($p['valor'] ?? 0) > 25)) {
            $this->f->quitar('peso_pend');
            $this->dgConPeso($p, '');
            return;
        }
        // Corrige el número ("1" y después "5", 7029 5027): se toma el nuevo y
        // se vuelve a preguntar la unidad (antes se quedaba sin entender).
        if (preg_match('/^\s*(\d{1,3}([.,]\d)?)\s*$/u', $texto, $mN) && ! Entender::unidad($texto)) {
            $this->f->poner('peso_pend', (float) str_replace(',', '.', $mN[1]));
            $this->dgDecir('¿Son ' . $mN[1] . ' libras o ' . $mN[1] . ' kilos?', 'unidad');
            return;
        }
        $u = Entender::unidad($texto);
        $v = (float) $this->f->dato('peso_pend');
        if (! $u || $v <= 0) { $this->dgNoEntendi('unidad', '¿Son libras o kilos?'); return; }

        $lb = $u === 'kg' ? round($v * 2.2046, 1) : $v;
        $this->f->quitar('peso_pend');
        $this->f->poner('peso_lb', $lb);
        $this->dgPorPeso($lb, '');
    }

    /** Del peso a la talla: si la que le queda hay, las presentaciones; si no, sugerir. */
    private function dgPorPeso(float $lb, string $hola): void
    {
        // Más de 126 lb: ya no es talla de niño, es pañal de adulto (lo ves vos:
        // cintura, AIWINA). Antes se despedía con "no hay su talla".
        if ($lb > 126) {
            $this->pasarAWil('pesa ' . rtrim(rtrim(number_format($lb, 1), '0'), '.') . ' lb: pañal de adulto', false);
            return;
        }
        $quedan = $this->dgTallasPorPeso($lb);
        $disp = array_map('mb_strtoupper', $this->tallasDisponibles());
        $hay = array_values(array_intersect($quedan, $disp));
        $v = rtrim(rtrim(number_format($lb, 1), '0'), '.');

        // Le quedan las DOS tallas especiales (60–62 lb): se le muestran las dos
        // con la cintura de cada una, y se le pregunta cuánto mide de cintura.
        $esp = array_values(array_filter($hay, fn ($t) => preg_match('/^(4|8)\s*A\s*(7|14)/u', $t)));
        if (count($esp) >= 2) {
            $cin = (array) config('asistente.cintura_cm', []);
            $lin = [];
            foreach ($esp as $t) {
                $c = $cin[$t] ?? null;
                $lin[] = '• *' . $this->bonita($t) . '*' . ($c ? ' — cintura de ' . $c[0] . ' a ' . $c[1] . ' cm' : '');
            }
            $this->f->poner('tallas', $esp);
            $this->f->poner('pide_cintura', true);
            $this->dgMostrar($hola . "Con {$v} libras le pueden quedar las dos tallas especiales 😊\n" . implode("\n", $lin)
                . "\n\nSi me dice cuánto mide de cintura, le digo cuál le queda mejor 👇\n\n");
            return;
        }

        if ($quedan && $hay && $hay[count($hay) - 1] === $quedan[count($quedan) - 1]) {
            // La más grande que le queda (le dura más) y hay.
            $t = $hay[count($hay) - 1];
            $this->f->poner('tallas', [$t]);
            $this->dgMostrar($hola . "Con {$v} libras le queda la talla *" . $this->bonita($t) . "* 😊\n\n");
            // Niño grande (44 lb o más, o 4 años o más) y también le queda la
            // "4 a 7 años": se le avisa que existe (lo que hacés vos), sin
            // mandarle más fotos. Si la quiere, escribe "4 a 7".
            if (! preg_match('/\d+\s*A\s*\d+/u', $t) && ($lb >= 44 || (int) $this->f->dato('edad_meses') >= 48)) {
                foreach ($this->tallasDisponibles() as $td) {
                    $r = $this->guionRangoLb(mb_strtoupper($td));
                    if (preg_match('/^4\s*a\s*7/u', mb_strtolower($td)) && $r && $lb >= $r[0] && $lb <= $r[1]) {
                        $this->texto('👦 Como ya está grandecito, también tenemos la *talla especial ' . $this->bonita($td) . '* (calzoncito). Si la quiere ver, escríbame *4 a 7* 😊');
                        $this->f->poner('ofrecio_especial', $td);
                        break;
                    }
                }
            }
            return;
        }

        $this->dgSugerir($lb, $hola);
    }

    /** Las tallas que le quedan con ese peso, de chica a grande. */
    private function dgTallasPorPeso(float $lb): array
    {
        if ($lb <= (float) config('asistente.rn_hasta_kg', 4.5) * 2.2046) return ['RN'];

        $out = [];
        foreach (array_map('mb_strtoupper', (array) config('asistente.tallas', [])) as $t) {
            $r = $this->guionRangoLb($t);
            if ($r && $lb >= $r[0] && $lb <= $r[1]) $out[] = $t;
        }

        // Al límite de una talla (55 lb y la XXXL llega a 55): ya no le va a
        // quedar, se pasa a la siguiente que le quede con holgura. Con 2 libras
        // o menos de margen se considera al límite.
        $holgadas = array_values(array_filter($out, function ($t) use ($lb) {
            $r = $this->guionRangoLb($t);
            return $r && $lb <= $r[1] - 2;
        }));
        if ($holgadas) $out = $holgadas;

        // Las tallas de niño grande ("4 a 7 años", "8 a 14 años") solo si no
        // le queda ninguna normal. Con 40 libras le quedan XXL, XXXL y "4 a 7
        // años": se elegía la de niño (la más grande), que trae UNA sola
        // presentación de 10 unidades, y la clienta se asustaba con el precio.
        $normales = array_values(array_filter($out, fn ($t) => ! preg_match('/\d+\s*A\s*\d+/u', $t)));
        return $normales ?: $out;
    }

    /** No hay la que pidió (o la que le queda): se sugiere la vecina que sí hay. */
    private function dgSugerir(float $lb, string $antes): void
    {
        $disp = array_map('mb_strtoupper', $this->tallasDisponibles());
        $hay = array_values(array_intersect($this->dgTallasPorPeso($lb), $disp));
        $v = rtrim(rtrim(number_format($lb, 1), '0'), '.');

        if (! $hay) {
            $this->marcarAgotado();
            $this->dgDespedidaSinTalla($antes);
            return;
        }

        $t = $hay[count($hay) - 1];
        $this->f->poner('sugerida', $t);
        $this->dgDecir($antes . "Con {$v} libras le puede quedar la talla *" . $this->bonita($t) . '* 😊 ¿Le muestro las presentaciones de esa talla?', 'sugerencia');
    }

    private function dgSugerencia(string $texto): void
    {
        $f = $this->f;
        $si = Entender::siNo($texto);

        if ($si === true) {
            $f->poner('tallas', [(string) $f->dato('sugerida')]);
            $f->quitar('sugerida');
            $this->dgMostrar('');
            return;
        }
        if ($si === false) { $this->dgDespedidaSinTalla(''); return; }

        if ($t = $this->dgTallas($texto)) { $this->dgConTalla($t[0], ''); return; }
        $this->dgNoEntendi('sugerencia', '¿Le muestro las presentaciones de la talla *' . $this->bonita((string) $f->dato('sugerida')) . '*?');
    }

    /** NO acepta la sugerencia (o no hay nada que le quede). */
    private function dgDespedidaSinTalla(string $antes): void
    {
        $this->texto(trim($antes . 'Le damos las gracias por su consulta 😊 No dude en comunicarse con nosotros, estamos para servirle. '
            . 'Apenas tengamos la talla disponible, nos ponemos en contacto.'));
        $this->f->estado = 'terminado';
        $this->f->motivo = 'no hay su talla (avisarle cuando entre)';
        $this->f->paso = 'diagrama · sin talla';
    }

    // ════════════════════════════════════════════════════════════════════════
    // 2 · Presentaciones, dudas y elección
    // ════════════════════════════════════════════════════════════════════════

    /**
     * Recién nacido en calzoncito: NO se fabrica (el calzoncito roza el ombligo
     * mientras sana el cordón umbilical), así que no es "no tenemos por el
     * momento" ni va a Agotados. Si ya pasa de 9 libras le queda la S, que sí
     * viene en calzoncito; si no se sabe el peso, se le pregunta.
     */
    private function dgRNCalzoncito(string $antes = ''): void
    {
        $f = $this->f;
        $antes = trim(str_replace('👇', '', $antes));
        $f->quitar('sin_talla');
        $exp = 'En recién nacido no se fabrica en calzoncito 😊 Es para cuidarle el ombligo mientras sana el cordón umbilical; por eso la talla *RN* viene solo en cinta (de pegar a los lados).';
        $lb = $f->dato('peso_lb');
        $hayS = in_array('S', array_map('mb_strtoupper', $this->tallasDisponibles()), true);

        if ($lb !== null && (float) $lb >= 9 && $hayS) {
            $f->poner('tipo_pedido', 'calzoncito');
            $f->poner('pedido_en', count((array) $f->dato('turnos', [])));
            $f->poner('tallas', ['S']);
            $this->dgMostrar(trim($antes . ' ' . $exp) . "\n\nComo ya pesa " . rtrim(rtrim(number_format((float) $lb, 1), '0'), '.') . ' libras, le queda la talla *S*, que sí viene en calzoncito 👇');
            return;
        }
        if ($lb !== null && (float) $lb < 9) {
            $f->poner('tallas', ['RN']);
            $this->dgMostrar(trim($antes . ' ' . $exp) . "\n\nCon " . rtrim(rtrim(number_format((float) $lb, 1), '0'), '.') . ' libras lo indicado es la *RN* en cinta 👇');
            return;
        }
        $this->dgDecir(trim($antes . ' ' . $exp) . "\n\n" . ($hayS
            ? 'Si su bebé ya pesa más de 9 libras, le queda la talla *S*, que sí viene en calzoncito 😊 ¿Cuánto pesa?'
            : '¿Cuánto pesa su bebé? Así le digo la talla que le queda 😊'), 'peso');
    }

    private function dgMostrar(string $antes): void
    {
        $f = $this->f;
        $tallas = (array) $f->dato('tallas', []);
        $varias = count($tallas) > 1;
        $max = max(1, (int) config('asistente.max_fotos', 4)) * max(1, count($tallas));
        $enviadas = [];

        // Pidió un tipo ("calzoncito de noche"): solo esas, si hay.
        $tipoPed = (string) $f->dato('tipo_pedido', '');
        $nochePed = (bool) $f->dato('noche_pedido');
        $prodPed = (string) $f->dato('producto_pedido', '');
        // ¿Lo pidió en este mensaje o en el anterior? (si fue hace rato, no se le dice "eso no hay")
        $reciente = count((array) $f->dato('turnos', [])) - (int) $f->dato('pedido_en', -99) <= 1;
        $f->quitar('tipo_pedido', 'noche_pedido', 'producto_pedido', 'pedido_en');

        // Recién nacido en calzoncito: no se fabrica (ver dgRNCalzoncito).
        if ($tipoPed === 'calzoncito' && array_map('mb_strtoupper', $tallas) === ['RN']) {
            $this->dgRNCalzoncito($antes);
            return;
        }

        // Las mismas tarjetas que se le acaban de mandar ("Talla S que vale"
        // justo después de las de S, o lo que escribió mientras se mandaban):
        // no se le reenvían las 5 otra vez; se le dicen los precios en un mensaje.
        $clave = implode(',', array_map('mb_strtoupper', $tallas)) . '|' . $tipoPed . '|' . ($nochePed ? 1 : 0) . '|' . $prodPed;
        $sinFiltro = $tipoPed === '' && ! $nochePed && $prodPed === '';
        $mismaTalla = explode('|', (string) $f->dato('mostrado'))[0] === explode('|', $clave)[0];
        if (($f->dato('mostrado') === $clave || ($sinFiltro && $mismaTalla)) && (now()->timestamp - (int) $f->dato('mostrado_ts', 0)) < 1800
            && ($yaVio = (array) $f->dato('fotos_enviadas', []))) {
            $lineas = [];
            foreach ($yaVio as $e) {
                $s = ProductSize::with('product')->find($e['id']);
                if (! $s) continue;
                $lineas[] = '• *Opción ' . $e['opcion'] . '*: ' . trim(preg_replace('/\s*\(.*$/u', '', (string) $s->product->name))
                    . ((int) $s->unidades ? ' (' . (int) $s->unidades . ' unidades)' : '') . ': *$' . number_format((float) $s->price, 2) . '*' . $this->dgOferta($s->id);
            }
            // "Talla l" y "L" seguidos (o mientras se mandaban): no se le repite nada.
            if ($lineas && (now()->timestamp - (int) $f->dato('mostrado_ts', 0)) < 120) {
                $f->poner('dpaso', 'opciones');
                return;
            }
            if ($lineas) {
                $f->poner('dpaso', 'opciones');
                $this->texto(trim(trim($antes) . "\n\n" . 'Son las que le mandé arriba 👆 Talla *' . implode(', ', array_map(fn ($t) => $this->bonita($t), $tallas)) . "*:\n\n" . implode("\n", $lineas)));
                return;
            }
        }

        foreach ($tallas as $t) {
            $primeraDeTalla = true;
            $lista = $this->presentaciones([$t], 'ambos');
            if (! $varias && ($tipoPed !== '' || $nochePed || $prodPed !== '')) {
                $suyas = $lista->filter(function ($s) use ($tipoPed, $nochePed, $prodPed) {
                    $nom = (string) $s->product->name;
                    if ($prodPed !== '' && ! str_contains(Entender::normalizar($nom), $prodPed)) return false;
                    if ($tipoPed !== '' && mb_strtolower($this->tipoDe($nom)) !== $tipoPed) return false;
                    if ($nochePed && ! preg_match('/noche|nocturn/iu', $nom)) return false;
                    return true;
                })->values();
                if ($suyas->isNotEmpty()) {
                    $lista = $suyas;
                } else {
                    // Lo que pidió ("calzoncito de noche") no hay en esta talla:
                    // se le dice antes de las fotos, en vez de mostrarle otra cosa
                    // como si fuera lo que pidió. Y queda en Agotados.
                    $que = trim(($prodPed !== '' ? ucfirst($prodPed) . ' ' : '')
                        . ($tipoPed !== '' ? 'de ' . $tipoPed : '') . ($nochePed ? ' de noche' : ''));
                    // Wil: NO se le dice "no hay" cuando en esa talla hay otras
                    // presentaciones: muchas veces la clienta confunde día y
                    // noche, o hay otra que le sirve igual. Te lo pasa a vos,
                    // sin contestarle, para que le ofrezcas la alternativa.
                    if ($que !== '' && $reciente) {
                        $this->pasarAWil('pide ' . $que . ' en talla ' . $this->bonita($t) . ' (no hay; hay otras presentaciones)', false);
                        return;
                    }
                }
            }
            // Si hay más de las que se mandan, que no falte ningún tipo (cinta,
            // calzoncito, de día, de noche): antes salían solo las primeras y
            // el calzoncito de noche se quedaba afuera.
            $lista = $this->dgVariadas($lista, max(1, (int) config('asistente.max_fotos', 4)));
            foreach ($lista as $s) {
                if (count($enviadas) >= $max) break 2;
                $nro = count($enviadas) + 1;

                // Arriba de la primera foto de cada talla: "Talla M 👇".
                $pre = '';
                if (! $enviadas) $pre = trim($antes);
                if ($varias && $primeraDeTalla) $pre = trim($pre . "\n\n" . '*Talla ' . $this->bonita($t) . '* 👇');

                $this->dgTarjeta($s, $nro, $pre);
                $enviadas[] = ['opcion' => $nro, 'id' => (string) $s->id];
                $primeraDeTalla = false;
            }
        }
        $f->poner('fotos_enviadas', $enviadas);
        $f->poner('mostrado', $clave);
        $f->poner('mostrado_ts', now()->timestamp);

        // Después de las fotos, según lo que hay en esa talla:
        //  · de cinta Y de calzoncito → botones [Calzoncito] [Cinta]
        //  · solo de un tipo           → "Solo tenemos estas presentaciones de …"
        //    y si son varias, una lista para elegir cuál.
        $this->dgPreguntarDespuesDeFotos($this->guionOpcionesVistas());
    }

    private function dgPreguntarDespuesDeFotos(array $ops): void
    {
        $this->f->poner('dpaso', 'opciones');
        $this->f->paso = 'diagrama · opciones';

        $cintas = array_values(array_filter($ops, fn ($o) => $o['tipo'] === 'Cinta'));
        $calzon = array_values(array_filter($ops, fn ($o) => $o['tipo'] === 'Calzoncito'));

        // Resumen corto de precio y unidades (Wil: muchas preguntaban "¿cuántos
        // trae?" aunque estaba en cada tarjeta). Va en el mismo mensaje.
        $resumen = count($ops) > 1 ? $this->dgResumen($ops) . "\n\n" : '';

        if ($cintas && $calzon) {
            $this->texto($resumen . '¿En cuál necesita la información: en cinta (de pegar a los lados) o en calzoncito? 😊');
            return;
        }

        $todas = $cintas ?: $calzon;
        $tipo = $cintas ? 'cinta (de pegar a los lados)' : 'calzoncito';

        if (count($todas) <= 1) {
            // Si en el mismo mensaje preguntó cuántos trae o el precio ("¿cuántos
            // pañales tiene el paquete de recién nacido?"), se le contesta eso
            // directo, en vez de "Solo tenemos esta presentación".
            try {
                $ultC = (string) optional(WaMensaje::where('conversacion_id', $this->conv->id)->where('direccion', 'entrante')->latest('id')->first(['texto']))->texto;
                if (preg_match('/\bcuant[oa]s?\b|\bprecio|\bcuesta|\bvale|\bvalen|\bque cuesta/u', Entender::normalizar($ultC))
                    && $this->dgUnaSolaInfoForzada()) return;
            } catch (\Throwable $e) {
            }
            // Con oferta (tallas especiales: 3 por $25): se le dice de una vez.
            $of = '';
            $s1 = $todas ? ProductSize::find($this->dgIdDeOpcion($todas[0]['opcion'])) : null;
            if ($s1 && (int) $s1->combo_qty > 1 && (float) $s1->combo_price > 0) {
                $of = "\n\n🎁 *Promoción:* " . (int) $s1->combo_qty . ' paquetes por *$' . number_format((float) $s1->combo_price, 2) . '*';
            }
            $this->texto('Solo tenemos esta presentación de ' . $tipo . ' 😊' . $of);
            return;
        }

        // Sin "¿Cuál desea?": no se presiona. El cliente elige cuando quiera.
        $this->texto($resumen . 'Solo tenemos estas presentaciones de ' . $tipo . ' 😊');
    }

    /**
     * Hay UNA sola presentación a la vista (tallas especiales) y pregunta
     * cuántos trae, cuánto cuesta o confirma la promo: se contesta con los
     * datos de esa presentación. Se mira ANTES que lo demás (antes, "¿cuántos
     * calzoncitos trae el paquete?" se quedaba sin respuesta).
     */
    /** La info de la única presentación vista, sin mirar el texto (ya se sabe que preguntó). */
    /**
     * Ya tiene el precio y cuántos trae (6825 7182: "o sea, ¿30 pampers por $25?").
     * Wil: es imperativo preguntarle de qué municipio es, para cotizarle el
     * envío; con ese dato se le atiende más rápido. Una sola vez por chat, y
     * solo si todavía no se sabe. Con la respuesta va la leyenda del envío y
     * se sigue con las opciones.
     */
    private function dgPedirMunicipioSiFalta(string $volver = 'opciones'): void
    {
        $f = $this->f;
        if ($f->dato('municipio') || $f->dato('muni_preguntado') || $f->dato('envio_dicho')) return;
        $f->poner('muni_preguntado', true);
        $f->poner('volver_a', in_array($volver, ['talla', 'peso', 'unidad', 'opciones', 'sugerencia', 'cantidad_item'], true) ? $volver : 'opciones');
        $this->dgDecir('📦 Para cotizarle el envío, ¿de qué municipio nos escribe? 😊', 'muni_envio');
    }

    private function dgUnaSolaInfoForzada(): bool
    {
        return $this->dgUnaSolaInfo('cuantos trae');
    }

    private function dgUnaSolaInfo(string $texto): bool
    {
        // Hay UNA sola presentación y pregunta cuántos trae, cuánto cuesta, o
        // confirma la promo ("o sea 30 pañales por 25"): se le contesta con los
        // datos de esa presentación (antes se quedaba callado o la repetía).
        $f = $this->f;
        $n0 = Entender::normalizar($texto);
        $opsU = $this->guionOpcionesVistas();
        if (count($opsU) === 1
            && preg_match('/^(y )?(cuanto )?(vale|valen|cuesta|cuestan)$|^(y )?cuant[oa]s?( \w+)?$|\bcuant[oa]s?\s+(\w+\s+){0,2}(trae|traen|vienen|viene|tiene|contiene|hay)\b|\bc\w{0,4}t[oa]s?\s*(trae|traen|vienen|viene|trae cada|unidades)|\bcuantas unidades\b|\b(solo )?(son|trae|traen|vienen|viene) (\d+|diez)\b(?!\s*(anos|ano|meses|mes|libras?|lbs?|kilos?|kg))|\b(solo )?(tiene|tienen) (\d+|diez)\s+(unidades|panales|pampers?|calzoncitos?)\b|\bcuanto (cuesta|vale|sale|es)\b|\bque (cuesta|vale|valen|cuestan)\b|\bque precio\b|\bprecio\b|\b(o sea|osea)\b.*\b\d+\b|\b\d+\s*(panales|pampers?|unidades)\s*(por|en|a)\s*\$?\d+|\b(paquetes? o (panales|pampers?|unidades)|(panales|pampers?) o paquetes?)\b/', $n0)
            && ! preg_match('/\b(quiero|quisiera|deme|mandeme|me manda|envieme|necesito|ocupo)\b/', $n0)
            && ! $this->dgTallas($texto)) {
            $o = $opsU[0];
            $f->quitar('citada');
            $s1 = ($id1 = $this->dgIdDeOpcion((int) $o['opcion'])) ? ProductSize::find($id1) : null;
            $combo = $s1 && (int) $s1->combo_qty > 1 && (float) $s1->combo_price > 0
                ? "\n🎁 *Promoción:* " . (int) $s1->combo_qty . ' paquetes'
                    . (! empty($o['unidades']) ? ' (' . ((int) $s1->combo_qty * (int) $o['unidades']) . ' pañales)' : '')
                    . ' por *$' . number_format((float) $s1->combo_price, 2) . '*'
                : '';
            $si = preg_match('/\b(o sea|osea)\b|\b\d+\s*(panales|pampers?|unidades)\s*(por|en|a)\b|\b(solo )?(son|trae|traen|vienen|viene) (\d+|diez)\b(?!\s*(anos|ano|meses|mes|libras?|lbs?|kilos?|kg))|\b(tiene|tienen) (\d+|diez) (unidades|panales)\b/', $n0) ? 'Así es 😊 ' : 'Con gusto 😊 ';
            $nom = trim(preg_replace('/\s*\(.*$/u', '', (string) $o['nombre']));
            $this->dgDecir($si . 'Cada paquete de *' . $nom . '*' . (! empty($o['unidades']) ? ' trae *' . (int) $o['unidades'] . ' unidades*' : '')
                . ' y cuesta *$' . number_format((float) $o['precio'], 2) . '*.' . $combo, 'opciones');
            $this->dgPedirMunicipioSiFalta();
            return true;
        }
        return false;
    }

    /**
     * " · 🎁 *3 por $25.00*" si esa presentación tiene oferta (Wil: cuando
     * preguntan el precio se decía "10 unidades $10" y no la promoción).
     */
    private function dgOferta($id): string
    {
        try {
            $s = $id ? ProductSize::find($id) : null;
            if ($s && (int) $s->combo_qty > 1 && (float) $s->combo_price > 0) {
                return ' · 🎁 *' . (int) $s->combo_qty . ' por $' . number_format((float) $s->combo_price, 2) . '*';
            }
        } catch (\Throwable $e) {
        }
        return '';
    }

    /** "📋 En resumen: • Opción 1: Comfy Care (cinta) · 50 u · $17.00 …" */
    private function dgResumen(array $ops): string
    {
        $l = [];
        $tallasR = array_values(array_unique(array_filter(array_map(fn ($o) => mb_strtoupper(trim((string) ($o['talla'] ?? ''))), $ops))));
        $porTalla = count($tallasR) > 1;
        $tAnt = null;
        foreach ($ops as $o) {
            // Varias tallas: un título por talla ("*Talla M:*").
            $tO = mb_strtoupper(trim((string) ($o['talla'] ?? '')));
            if ($porTalla && $tO !== $tAnt) { $l[] = ($tAnt === null ? '' : "\n") . '*Talla ' . $this->bonita($tO) . ':*'; $tAnt = $tO; }
            $nom = (string) $o['nombre'];
            $nom = preg_replace('/\s*📌.*$|\s*\(.*$/u', '', $nom);                 // sin "📌 Tipo Cinta (…)"
            $nom = trim(preg_replace('/[^\p{L}\p{N}\s.\-]/u', '', $nom));          // sin emojis
            $nom = trim(preg_replace('/^(pa[ñn]ales|pañal)\s+/iu', '', $nom));
            $nom = trim(preg_replace('/\s+tipo\s+(cinta|calzoncito|pants).*$/iu', '', $nom));   // "… Tipo Cinta"
            $nom = trim(preg_replace('/\s+para\s+beb[eé]s\b/iu', '', $nom));
            if ($nom === '' || preg_match('/^para\b/iu', $nom)) $nom = trim('Pañales ' . $nom);
            $l[] = '• Opción ' . $o['opcion'] . ': ' . $nom . ' (' . mb_strtolower((string) $o['tipo']) . ')'
                . (! empty($o['unidades']) ? ' · ' . (int) $o['unidades'] . ' u' : '')
                . ' · *$' . number_format((float) $o['precio'], 2) . '*'
                . $this->dgOferta($this->dgIdDeOpcion($o['opcion']));
        }
        return "📋 En resumen:\n" . implode("\n", $l);
    }

    /** Para elegir la presentación: escrito, con el número de opción (sin botones). */
    private function dgListaDeOpciones(string $cuerpo, array $ops): void
    {
        $l = array_map(fn ($o) => 'la *opción ' . $o['opcion'] . '* (' . trim(preg_replace('/\s*\(.*$/u', '', $o['nombre'])) . ')', $ops);
        $cuerpo = preg_replace('/[\s?😊]+$/u', '', $cuerpo);
        $this->texto(trim($cuerpo . ($l ? ': ' . $this->unir($l, ' o ') . '?' : '?') . ' 😊'));
    }

    /**
     * Varias del mismo tipo: ¿cuál desea? Nunca "¿de día o de noche?": la
     * clienta cree que la de noche solo se puede usar de noche (y al revés).
     */
    private function dgComoLasQuiere(array $ops): string
    {
        return '¿Cuál desea: ' . $this->unir(array_map(fn ($o) => 'la *opción ' . $o['opcion'] . '* (' . $o['nombre'] . ')', $ops), ' o ') . '?';
    }

    private function dgOpciones(string $texto): void
    {
        $f = $this->f;
        // Con varias tallas, cuenta solo lo de las que faltan elegir.
        $faltan = array_map('mb_strtoupper', $this->dgTallasSinElegir() ?: (array) $f->dato('tallas', []));
        $vistas = [];
        foreach ((array) $f->dato('fotos_enviadas', []) as $e) {
            $s = ProductSize::with('product')->find($e['id']);
            if ($s && in_array(mb_strtoupper(trim((string) $s->size)), $faltan, true)) {
                $vistas[] = ['id' => (string) $s->id, 'nombre' => trim((string) $s->product->name), 'unidades' => (int) $s->unidades, 'precio' => (float) $s->price];
            }
        }

        // "Ok, yo le aviso si los voy a querer", "lo voy a pensar": se despide,
        // NO eligió (el "ok" del principio no es un sí). Nada que contestar.
        if ($this->dgDespide(Entender::normalizar($texto))) {
            if ($f->dato('sin_talla')) $this->marcarAgotado();
            $f->quitar('citada');
            return;
        }

        $n0 = Entender::normalizar($texto);

        // "Me manda video de esto": los videos los tenés vos (TikTok). Antes se
        // le preguntaba "¿de cuál le enviamos: opción 1 u opción 2?" y nada.
        if (preg_match('/\bvideos?\b/', $n0)) {
            $hecho = $this->dgMandarVideos($vistas);
            $f->quitar('citada');
            if (! $hecho) $this->pasarAWil('pide un video (ese producto no tiene video subido)', false);
            return;
        }

        // "¿De cuánto es la cintura?", "¿qué medida de cintura tiene?": se le
        // dice la cintura de la talla que está viendo (las de bebé, aprox.).
        if (preg_match('/\b(cintura|medida|mide|miden|centimetros|cm)\b/', $n0) && ! preg_match('/\b(ajustable|ajustables|elastic\w*|\d{2,3}\s*(cm|centimetros))\b/', $n0)
            && preg_match('/\b(cuanto|cuantos|que|de cuanto|cual|para)\b/', $n0)) {
            $cin = (array) config('asistente.cintura_cm', []);
            $vistasT = array_values(array_unique(array_map('mb_strtoupper', (array) $f->dato('tallas', []))));
            $lin = [];
            foreach ($vistasT as $t) {
                if (! isset($cin[$t])) continue;
                $ap = in_array($t, (array) config('asistente.cintura_aprox', []), true) ? ' (aprox.)' : '';
                $lin[] = 'La talla *' . $this->bonita($t) . '* es para cintura de *' . $cin[$t][0] . ' a ' . $cin[$t][1] . ' cm*' . $ap . '.';
            }
            if ($lin) {
                $f->quitar('citada');
                $this->dgDecir('Con gusto 😊 ' . implode("\n", $lin), 'opciones');
                return;
            }
        }

        // "¿Los de cinta traen cintura ajustable?", "¿son suaves?": pregunta CÓMO
        // es el producto. Antes la palabra "cinta" se tomaba como que eligió
        // cinta y se le reenviaban las tarjetas. Eso lo contestás vos.
        if (str_contains($texto, '?') && preg_match('/\b(ajustable|ajustables|elastic\w*|cintura|suaves?|gruesos?|delgad\w*|material|tela|olor|perfume|fragancia|indicador|humedad|transpira\w*)\b/', $n0)
            && ! preg_match('/\b(quiero|deme|mandeme|me manda|envieme)\b/', $n0)) {
            $f->quitar('citada');
            $this->pasarAWil('pregunta cómo es el producto: "' . mb_substr(trim($texto), 0, 80) . '"', false);
            return;
        }

        // "¿Y para una niña de 9 años?", "y para un bebé de 3 meses": pide OTRA
        // talla por la edad (antes se tomaba como que elegía la opción 1).
        if (preg_match('/^(y )?(para|pa) (una?|mi|el|la|otr[oa])?\s*(nina|nino|bebe|bb|hija|hijo|nieta|nieto|sobrin[oa]|nena|nene)?\s*(de|d)?\s*\d{1,2}\s*(anos|ano|meses|mes)\b/', $n0)
            || preg_match('/^(y )?(tallas? especiales?|la especial|talla especial)\b/', $n0)) {
            $f->quitar('citada');
            $f->poner('dpaso', 'talla');
            $this->dgTalla($texto, '');
            return;
        }

        // "Gracias, mi nieto es especial y de eso me cuesta…, muy amable":
        // agradece o cuenta algo; NO elige (antes "de eso" se tomaba como
        // "de ese" y se le pedía el municipio).
        if (preg_match('/^(ok |ah |a |si |bueno )?(muchas |mil )?(gracias|muy amable|que amable|se lo agradezco|le agradezco)\b/', $n0)
            && ! preg_match('/\b(quiero|quisiera|deme|mandeme|me manda|envieme|necesito|ocupo|paquetes?|\d+)\b/', $n0)) {
            $f->quitar('citada');
            return;
        }

        // "Información del primero", "más detalles de la opción 2": pide los
        // datos de esa presentación, NO la elige.
        if (preg_match('/\b(informacion|info|detalles|mas datos|caracteristicas)\b/', $n0)
            && ! preg_match('/\b(quiero|quisiera|deme|mandeme|me manda|envieme|necesito|ocupo|comprar|pedir)\b/', $n0)) {
            $ops = $this->guionOpcionesVistas();
            $cual = null;
            $ordinal = ['primer' => 1, 'primero' => 1, 'primera' => 1, 'segundo' => 2, 'segunda' => 2, 'tercero' => 3, 'tercera' => 3, 'cuarto' => 4, 'cuarta' => 4, 'quinto' => 5, 'quinta' => 5, 'sexto' => 6, 'sexta' => 6];
            if (preg_match('/\bopcion\s*(\d)\b/', $n0, $mo)) $cual = (int) $mo[1];
            elseif (preg_match('/\b(primer|primero|primera|segundo|segunda|tercero|tercera|cuarto|cuarta|quinto|quinta|sexto|sexta)\b/', $n0, $mo)) $cual = $ordinal[$mo[1]];
            foreach ($ops as $o) {
                if ($cual !== null && (int) $o['opcion'] !== $cual) continue;
                if ($cual === null && count($ops) !== 1) break;
                $f->quitar('citada');
                $nom = trim(preg_replace('/\s*\(.*$/u', '', (string) $o['nombre']));
                $txt = 'Con gusto 😊 La *opción ' . $o['opcion'] . '* es *' . $nom . '* (' . mb_strtolower((string) $o['tipo']) . ')'
                    . (! empty($o['unidades']) ? ': trae *' . (int) $o['unidades'] . ' unidades*' : '')
                    . ' y cuesta *$' . number_format((float) $o['precio'], 2) . '*' . $this->dgOferta($this->dgIdDeOpcion($o['opcion'])) . '.'
                    . (! empty($o['rasgos']) ? "\n" . $o['rasgos'] : '')
                    . (! empty($o['noche']) ? "\n🌙 Es de noche: más gruesa y absorbente, para dormir toda la noche." : '');
                $this->dgDecir($txt, 'opciones');
                return;
            }
        }

        // "Con este lo puedo dejar durmiendo de noche": pregunta si sirve para
        // la noche (aunque no ponga "?"). Se le contesta, no se elige.
        // "¿Cuánto tiempo les dura puesto?", "¿cuántas horas aguanta?": cuánto
        // absorbe (antes se contestaba la entrega por el "cuánto tiempo").
        if (preg_match('/\b(dura|duran|aguanta|aguantan|cuantas horas)\b/', $n0)
            && ! preg_match('/\b(noche|dormir|durmiendo)\b/', $n0)
            && ! preg_match('/\b(quiero|quisiera|deme|mandeme|me manda|envieme|entrega|llega|llegan|envio)\b/', $n0)) {
            $f->quitar('citada');
            $dn = (array) config('asistente.dia_noche', []);
            $this->dgDecir("Con gusto 😊\n🌙 *De noche:* " . (string) ($dn['noche'] ?? '') . "\n☀️ *De día:* " . (string) ($dn['dia'] ?? ''), 'opciones');
            return;
        }
        if ((preg_match('/\b(puedo|se puede|sirve|aguanta|aguantan|dura|duran|cuanto tiempo|cuantas horas)\b.*\b(noche|dormir|durmiendo|toda la noche)\b/', $n0)
                || preg_match('/\b(noche)\b.*\b(aguanta|aguantan|dura|duran|cuanto tiempo|cuantas horas)\b/', $n0))
            && ! preg_match('/\b(quiero|quisiera|deme|mandeme|me manda|envieme)\b/', $n0)) {
            $f->quitar('citada');
            $dn = (array) config('asistente.dia_noche', []);
            $this->dgDecir('Sí 😊 Tienen alta absorción. Para toda la noche lo ideal son los *de noche*: '
                . (string) ($dn['noche'] ?? 'más gruesos y absorbentes') . ' 🌙', 'opciones');
            return;
        }

        // "Tengo duda con la talla porque en otros usa talla 7": se le
        // mandaban las de otra talla. La duda de talla la resolvés vos.
        if (preg_match('/\b(duda|dudas) (con|de|en|sobre|por) (la |su )?talla\b|\bno se (si|que|cual) talla\b|\ben otr[oa]s? (marcas? )?(usa|le queda|ocupa)\b/', $n0)) {
            $f->quitar('citada');
            $this->pasarAWil('tiene duda con la talla', false);
            return;
        }

        // "¿Este es calzoncito?", "Son tipo calzón" (de la que eligió o citó):
        // se le dice qué es ESA, en vez de mandarle las de calzoncito como si
        // hubiera cambiado de idea.
        if ($r = $this->dgEsDeTipo($texto, $vistas)) {
            $f->quitar('citada');
            $this->texto($r);
            return;
        }

        // "¿La opción 2 es como los Pampers, verdad?": pregunta cómo es, no la elige.
        if (str_contains($texto, '?') && preg_match('/\bopcion\s*(\d)\b/', $n0, $on)
            && preg_match('/\b(verdad|es como|son como|es igual|son iguales|parecid[oa]s?|como los pampers|como pampers|es de cinta|es de calzon\w*)\b/', $n0)) {
            foreach ($this->guionOpcionesVistas() as $o) {
                if ((int) $o['opcion'] !== (int) $on[1]) continue;
                $f->quitar('citada');
                $nom = trim(preg_replace('/\s*\(.*$/u', '', (string) $o['nombre']));
                $this->dgDecir($o['tipo'] === 'Cinta'
                    ? 'Sí 😊 La opción ' . $on[1] . ' (*' . $nom . '*) es de cinta, de pegar a los lados, como los pañales tradicionales.'
                    : 'La opción ' . $on[1] . ' (*' . $nom . '*) es de calzoncito (tipo pants): se sube como calzón 😊', 'opciones');
                return;
            }
        }

        // "¿Y cuál le sigue a la de recién nacido?", "RN ya no le quedan", "es
        // gordito, ¿qué talla sigue?": la talla siguiente (antes se tomaba como
        // que elegía la que estaba viendo).
        if (preg_match('/\b((cual|que|q)\s+(talla\s+)?(le\s+)?sigue|la\s+(talla\s+)?(que\s+sigue|siguiente)|despues\s+de\s+la|ya\s+no\s+le\s+(queda|quedan|sirve|sirven)|una\s+talla\s+mas(\s+grande)?)\b/', $n0)) {
            $base = mb_strtoupper((string) (((array) $f->dato('tallas', []))[0] ?? ''));
            if (($dicha = $this->dgTallas($texto)) && count($dicha) === 1) $base = mb_strtoupper($dicha[0]);
            $orden = array_map('mb_strtoupper', (array) config('asistente.tallas', []));
            $i = array_search($base, $orden, true);
            if ($i !== false && isset($orden[$i + 1])) {
                $sig = $orden[$i + 1];
                $nombre = $sig;
                foreach ($this->tallasDisponibles() as $td) if (mb_strtoupper($td) === $sig) $nombre = $td;
                $f->quitar('citada');
                $f->poner('tallas', []);
                $pl = $this->pesoDe($nombre);
                $this->dgConTalla($nombre, 'Después de la *' . $this->bonita($base) . '* sigue la *' . $this->bonita($nombre) . '*' . ($pl !== '' ? ' (' . $pl . ')' : '') . " 😊\n\n");
                return;
            }
        }

        // "Otro para uno de 2 meses", "y otro para la niña de 3 años": es para
        // OTRO bebé (otra talla). Eso lo atendés vos, como dos tallas.
        if (preg_match('/\b(otro|otra|tambien)\b.*\bpara\b.*\b(\d{1,2}|un|una|dos|tres)\s*(mes|meses|mesec|ano|anos)\b/', $n0)) {
            $f->quitar('citada');
            $this->pasarAWil('pide para otro bebé (otra talla)', false);
            return;
        }

        // "¿Y calzones para lavar no tiene?": pañales de tela, no manejamos.
        if (preg_match('/\b(para lavar|de tela|lavables?|reutilizables?|ecologicos de tela)\b/', $n0)) {
            $f->quitar('citada');
            $this->dgDecir('Por el momento no manejamos pañales de tela para lavar 😊 Solo desechables, que son los de las fotos.', 'opciones');
            return;
        }

        // "Número 3 usa mi bebé", "usa la talla 4": habla de la TALLA (otra marca),
        // no de la opción 3. Antes se tomaba como que eligió la opción 3.
        if (preg_match('/\b(numero|talla|etapa|n)\s*(\d)\b/', $n0, $nt0) && preg_match('/\b(usa|ocupa|utiliza|uso|ocupo|le queda|es la|es el|seria)\b/', $n0)
            && ! preg_match('/\bopcion\b/', $n0)) {
            $tNum = (string) (config('asistente.tallas_numericas', [])[(int) $nt0[2]] ?? '');
            $tAct = mb_strtoupper((string) (((array) $f->dato('tallas', []))[0] ?? ''));
            if ($tNum !== '') {
                $f->quitar('citada');
                if (mb_strtoupper($tNum) === $tAct) {
                    $this->dgDecir('La talla *' . $nt0[2] . '* es la misma que la *' . $this->bonita($tNum) . '* 😊 Son las que le mandé arriba 👆', 'opciones');
                } else {
                    $this->dgAnotarTipo($texto);
                    $this->dgConTalla($tNum, 'La talla *' . $nt0[2] . '* es la misma que la *' . $this->bonita($tNum) . "* 😊\n\n");
                }
                return;
            }
        }

        // "¿Estos son los de 23 dólares, verdad?", "la que trae 96, ¿qué precio?":
        // pregunta cuál es, por el precio o las unidades. Se le dice, no se elige.
        if ((str_contains($texto, '?') || preg_match('/\b(verdad|cual es el precio|que precio|cuanto (cuesta|vale))\b/', $n0))
            && (preg_match('/(?:\$\s*(\d{1,3})|\b(\d{1,3})\s*(?:dolares|dolar|usd)\b)/', $texto . ' ' . $n0, $pm)
                || preg_match('/\b(?:trae|traen|de|con)\s+(\d{2,3})\b(?!\s*(libras?|lbs?|kilos?|meses|anos))/', $n0, $um))) {
            $precio = isset($pm) && $pm ? (int) (($pm[1] ?? '') !== '' ? $pm[1] : ($pm[2] ?? 0)) : 0;
            $unid = isset($um) && $um ? (int) $um[1] : 0;
            $hallados = [];
            foreach ($vistas as $v) {
                if (($precio && (int) round($v['precio']) === $precio) || ($unid && (int) $v['unidades'] === $unid)) $hallados[] = $v;
            }
            if ($hallados) {
                $f->quitar('citada');
                $ops = $this->guionOpcionesVistas();
                $lin = [];
                foreach ($hallados as $h) {
                    $nro = '';
                    foreach ($ops as $o) if ($this->dgIdDeOpcion($o['opcion']) === (string) $h['id']) $nro = 'Opción ' . $o['opcion'] . ': ';
                    $lin[] = '• ' . $nro . '*' . trim(preg_replace('/\s*\(.*$/u', '', $h['nombre'])) . '* (' . $this->tipoDe($h['nombre']) . ')'
                        . ($h['unidades'] ? ', ' . $h['unidades'] . ' unidades' : '') . ': *$' . number_format($h['precio'], 2) . '*' . $this->dgOferta($h['id']);
                }
                // Una sola: se recuerda; si después dice "sí, me interesa", es esa.
                if (count($hallados) === 1) $f->poner('senalada', (string) $hallados[0]['id']); else $f->quitar('senalada');
                $this->dgDecir((count($lin) === 1 ? 'Es esta 😊' : 'Son estas 😊') . "\n" . implode("\n", $lin), 'opciones');
                return;
            }
        }

        // "¿Y qué ofertas hay para la opción 1?": PREGUNTA por la oferta, no
        // elige. Si esa presentación tiene oferta, se le dice; si no, te lo
        // pasa a vos (no se le dice "no hay").
        if (preg_match('/\b(ofertas?|promo\w*|descuentos?|rebajas?)\b/', $n0)
            && (str_contains($texto, '?') || preg_match('/\b(que|cual|cuales|hay|tiene|tienen|habra)\b/', $n0))
            && ! preg_match('/\b(quiero|quisiera|deme|mandeme|me manda|envieme)\b/', $n0)) {
            $f->quitar('citada');
            $ops = $this->guionOpcionesVistas();
            $cual = preg_match('/\bopcion\s*(\d)\b/', $n0, $mo) ? (int) $mo[1] : null;
            $lin = [];
            foreach ($ops as $o) {
                if ($cual !== null && (int) $o['opcion'] !== $cual) continue;
                $of = $this->dgOferta($this->dgIdDeOpcion($o['opcion']));
                if ($of !== '') $lin[] = '• Opción ' . $o['opcion'] . ': ' . trim(preg_replace('/\s*\(.*$/u', '', (string) $o['nombre'])) . $of;
            }
            if ($lin) { $this->dgDecir("¡Sí! 😊\n" . implode("\n", $lin), 'opciones'); return; }
            $this->pasarAWil('pregunta por ofertas' . ($cual ? ' de la opción ' . $cual : ''), false);
            return;
        }

        // "Quiero la promoción de 3 x 25", "deme la oferta": elige la que tiene
        // oferta (si es una sola) con la cantidad de la oferta. Antes se quedaba
        // callado y lo atendías vos.
        if (preg_match('/\b(promo\w*|oferta|\d\s*x\s*\d+|\d\s+por\s+\d+)\b/', $n0)
            && (preg_match('/\b(quiero|quisiera|deme|mandeme|me da|me manda|envieme|llevo|me llevo|seria|serian|esa|ese|la de|el de|si)\b/', $n0))
            && ! str_contains($texto, '?')) {
            $conOferta = [];
            foreach ($vistas as $v) {
                $sv = ProductSize::with('product')->find($v['id']);
                if ($sv && (int) $sv->combo_qty > 0 && (float) $sv->combo_price > 0) $conOferta[] = $sv;
            }
            if (count($conOferta) === 1) {
                $f->quitar('citada');
                $this->dgElegir($conOferta[0], (int) $conOferta[0]->combo_qty);
                return;
            }
        }

        // "El de 17 dólares talla M", "la de $23", "el de 96 unidades": ELIGE por
        // precio o unidades (sin pregunta). Si es una sola, se elige; si hay
        // varias con ese precio, se le pregunta cuál (antes se quedaba callado).
        if (! str_contains($texto, '?')
            && (preg_match('/\b(el|la|los|las|ese|esa|esos|esas|quiero|deme|mandeme)\b.{0,12}(?:\$\s*(\d{1,3})|\b(\d{1,3})\s*(?:dolares|dolar|usd)\b)/', $n0 . ' ' . str_replace('$', ' $', $texto), $pe)
                || preg_match('/\b(el|la|los|las|ese|esa)\s+de\s+(\d{2,3})\s*(unidades|pañales|panales)\b/u', $n0, $ue))) {
            $precio = ! empty($pe) ? (int) (($pe[2] ?? '') !== '' ? $pe[2] : ($pe[3] ?? 0)) : 0;
            $unid = ! empty($ue) ? (int) $ue[2] : 0;
            $hallados = [];
            foreach ($vistas as $v) {
                if (($precio && (int) round($v['precio']) === $precio) || ($unid && (int) $v['unidades'] === $unid)) $hallados[] = $v;
            }
            if (count($hallados) === 1 && ($s1 = ProductSize::with('product')->find($hallados[0]['id']))) {
                $f->quitar('citada');
                $this->dgElegir($s1, $this->dgCantidadEn($texto));
                return;
            }
            if (count($hallados) > 1) {
                $f->quitar('citada');
                $ops = $this->guionOpcionesVistas();
                $lin = [];
                foreach ($hallados as $h) {
                    $nro = '';
                    foreach ($ops as $o) if ($this->dgIdDeOpcion($o['opcion']) === (string) $h['id']) $nro = 'Opción ' . $o['opcion'] . ': ';
                    $lin[] = '• ' . $nro . '*' . trim(preg_replace('/\s*\(.*$/u', '', $h['nombre'])) . '* (' . $this->tipoDe($h['nombre']) . ')'
                        . ($h['unidades'] ? ', ' . $h['unidades'] . ' unidades' : '');
                }
                $this->dgDecir('Con gusto 😊 De ese precio tenemos ' . (count($lin) === 2 ? 'dos' : count($lin)) . ":
" . implode("
", $lin) . "

¿Cuál le gustaría?", 'opciones');
                return;
            }
        }

        // "Bríndeme información de ambas", "de las dos": de cinta y de
        // calzoncito. Se le resume todo en un mensaje (antes te lo pasaba).
        if (preg_match('/\b(ambas|ambos|las dos|los dos|de todas|de todos|las 2|los 2)\b/', $n0)
            && preg_match('/\b(informacion|info|precio|precios|brinde|brindeme|deme|digame|mande|muestre|ver|saber)\b/', $n0) && $vistas) {
            $f->quitar('citada');
            $lin = [];
            foreach ($this->guionOpcionesVistas() as $o) {
                $lin[] = '• *Opción ' . $o['opcion'] . '* (' . $o['tipo'] . '): ' . trim(preg_replace('/\s*\(.*$/u', '', $o['nombre']))
                    . (! empty($o['unidades']) ? ', ' . $o['unidades'] . ' unidades' : '') . ': *$' . number_format((float) $o['precio'], 2) . '*' . $this->dgOferta($this->dgIdDeOpcion($o['opcion']));
            }
            if ($lin) { $this->dgDecir("Con gusto 😊 Estas son todas las de su talla:\n" . implode("\n", $lin), 'opciones'); return; }
        }

        // "Si el niño pesa 126", "pesa 60 libras": dice el peso mirando las
        // tarjetas. Es preguntar si le queda, NO elegir (7300 6980: se tomaba
        // como que eligió y se le pedía el municipio).
        // Un número suelto grande ("110") no es cantidad de paquetes: es el peso.
        $cantP = $this->dgCantidadEn($texto);
        if ($cantP !== null && $cantP > (int) config('asistente.max_paquetes', 10)) $cantP = null;
        // "La XXXL cuántos trae, la de 39 a 55 libras" (6170 2519): es el
        // rango de la talla, no el peso del niño.
        if (($p = Entender::peso($texto)) && $cantP === null
            && ! preg_match('/\b(quiero|deme|mandeme|me manda|envieme|necesito|ocupo)\b/', $n0)
            && ! preg_match('/\b\d+([.,]\d+)?\s*(lb|lbs|libras?|kg|kilos?)?\s*(a|al|-|hasta)\s*\d+\s*(lb|lbs|libras?|kg|kilos?)\b/', $n0)) {
            $lb = ($p['kg'] ?? null) !== null ? (float) $p['kg'] * 2.2046 : ((float) ($p['valor'] ?? 0) >= 40 ? (float) $p['valor'] : null);
            $t0 = (string) (((array) $f->dato('tallas', []))[0] ?? '');
            $r = $t0 !== '' ? $this->guionRangoLb(mb_strtoupper($t0)) : null;
            if ($lb !== null && $r) {
                $f->quitar('citada');
                $f->poner('peso_lb', round($lb, 1));
                $v = rtrim(rtrim(number_format($lb, 1), '0'), '.');
                $pl = $this->pesoDe($t0);
                // Al límite (18 lb y la S llega a 18): ya no le va a quedar; se
                // le manda la siguiente, igual que cuando dice el peso primero.
                $mejor = $this->dgTallasPorPeso($lb)[0] ?? null;
                if ($lb >= $r[0] && $lb <= $r[1] && ($r[1] - $lb) <= 2 && $mejor && mb_strtoupper($mejor) !== mb_strtoupper($t0)) {
                    $nombre = $mejor;
                    foreach ($this->tallasDisponibles() as $td) if (mb_strtoupper($td) === mb_strtoupper($mejor)) $nombre = $td;
                    $f->poner('tallas', []);
                    $this->dgConTalla($nombre, 'Con ' . $v . ' libras ya está en el límite de la *' . $this->bonita($t0) . '* 😊 Le va a quedar mejor la *' . $this->bonita($nombre) . "* 👇\n\n");
                    return;
                }
                if ($lb >= $r[0] && $lb <= $r[1]) {
                    $justo = ($r[1] - $lb) <= 6 ? ', justo en el límite de esa talla' : '';
                    $this->dgDecir('Sí 😊 Con ' . $v . ' libras le queda la talla *' . $this->bonita($t0) . '*' . ($pl !== '' ? ' (' . $pl . ')' : '') . $justo . '.', 'opciones');
                    return;
                }
                if ($lb > 126) { $this->pasarAWil('dice que pesa ' . $v . ' lb (más que la talla más grande)', false); return; }
                $otra = $this->dgTallasPorPeso($lb)[0] ?? null;
                if ($otra && mb_strtoupper($otra) !== mb_strtoupper($t0)) {
                    $nombre = $otra;
                    foreach ($this->tallasDisponibles() as $td) if (mb_strtoupper($td) === mb_strtoupper($otra)) $nombre = $td;
                    $f->poner('tallas', []);
                    $this->dgConTalla($nombre, 'Con ' . $v . ' libras le queda mejor la talla *' . $this->bonita($nombre) . "* 😊 👇\n\n");
                    return;
                }
            }
        }

        // "¿Esta le quedaría a un bebé de 2 meses?", "¿le sirve a mi niña?":
        // PREGUNTA si le queda, no elige (antes se tomaba como que la quería).
        if (preg_match('/\b(le|les)\s+(quedaria|quedarian|quedara|queda|quedan|serviria|servirian|sirve|sirven)\b|\bes\s+para\s+(un|una)\s+(bebe|nino|nina)\b/', $n0)
            // Que sea pregunta: "el que le queda bien es el G3" cuenta lo que usa, no pregunta.
            && (str_contains($texto, '?') || preg_match('/\b(verdad|quedaria|quedarian|serviria|servirian|quedara)\b/', $n0))
            && ! preg_match('/\bno\s+(le|les)\s+(queda|quedan|sirve|sirven)\b|\b(quiero|quisiera|deme|mandeme|me manda|envieme|necesito|ocupo)\b/', $n0)) {
            $f->quitar('citada');
            $t0 = (string) (((array) $f->dato('tallas', []))[0] ?? '');
            $pl = $t0 !== '' ? $this->pesoDe($t0) : '';
            $lb = $f->dato('peso_lb');
            if ($t0 !== '' && $lb !== null) {
                $txt = 'Sí 😊 Con ' . rtrim(rtrim(number_format((float) $lb, 1), '0'), '.') . ' libras le queda bien la talla *' . $this->bonita($t0) . '*' . ($pl !== '' ? ' (' . $pl . ')' : '') . '. Lo que manda es el peso, no la edad 😊';
            } elseif ($t0 !== '') {
                $txt = 'La talla *' . $this->bonita($t0) . '* es' . ($pl !== '' ? ' de *' . $pl . '*' : '') . ' 😊 Lo que manda es el peso: ¿cuánto pesa su bebé?';
            } else {
                $txt = 'Lo que manda es el peso 😊 ¿Cuánto pesa su bebé? Así le digo la talla que le queda.';
            }
            $this->dgDecir($txt, 'opciones');
            return;
        }

        // "¿Cuál es el mejor, el de cinta o el de pegar?", "no sé cuál me
        // recomienda": se le explica, no se le reenvían las de cinta.
        if (preg_match('/\b(cual (es )?(el |la )?(mejor|mas recomendable)|cual (me )?(recomienda|recomiendan|aconseja|sugiere)|que me (recomienda|aconseja|sugiere)|recomiendeme|cual (me )?conviene|cual seria (el |la )?mejor)\b/', $n0)) {
            $f->quitar('citada');
            $tipos = array_values(array_unique(array_map(fn ($v) => $this->tipoDe((string) $v['nombre']), $vistas)));
            $opsR = $this->guionOpcionesVistas();
            $txt = (count($tipos) > 1 && ! preg_match('/\b(noche|dia)\b/', $n0))
                ? $this->dgExplicarTipos($tipos)
                : ($this->dgTextoDiaNoche($opsR) ?? ($opsR ? $this->guionDiferenciaReglas($opsR) : ''));
            if ($txt !== '') { $this->dgDecir($txt, 'opciones'); return; }
        }

        // Le ofrecimos el otro tipo ("En calzoncito sí tenemos… ¿se la
        // muestro?") y dice que sí: se le muestra ese, NO se elige la que vio.
        if ($otro = $f->dato('ofrecido_tipo')) {
            $f->quitar('ofrecido_tipo');
            if (Entender::siNo($texto) === true && $this->dgCantidadEn($texto) === null
                && ! preg_match('/\b(quiero|deme|mandeme|me manda|envieme|necesito|ocupo|ese|esa|este|esta)\b/', Entender::normalizar($texto))) {
                $f->quitar('citada');
                $f->poner('tipo_pedido', $otro);
                $f->poner('pedido_en', count((array) $f->dato('turnos', [])));
                if (! empty($faltan[0])) { $this->dgConTalla((string) $faltan[0], ''); return; }
            }
        }

        // Le ofrecimos la talla especial 4 a 7 ("si la quiere ver, escríbame
        // 4 a 7") y dice "sí, me interesa" (7218 4925): se le muestra esa. Antes
        // se tomaba como que elegía y se le preguntaba "¿de cuál le enviamos?".
        if (($esp = (string) $f->dato('ofrecio_especial', '')) !== '') {
            $nE = Entender::normalizar($texto);
            if (! $this->dgTallas($texto) && $this->dgCantidadEn($texto) === null
                && preg_match('/\b(si|me interesa|interesa|la quiero ver|quiero ver|muestre(mela)?|ensene(mela)?|mandemela|esa|la especial|talla especial)\b/', $nE)
                && ! preg_match('/\b(opcion|la \d|el \d|xxxl|cinta|magic|de dia|de noche)\b/', $nE)) {
                $f->quitar('ofrecio_especial', 'citada');
                $this->dgConTalla($esp, '');
                return;
            }
        }

        // "No entiendo eso de cinta", "¿qué es calzoncito?": pregunta qué es
        // cada tipo. Antes la palabra "cinta" se tomaba como que eligió cinta
        // y se le volvían a mandar todas las de cinta, sin explicarle nada.
        if ($this->dgPreguntaQueEsTipo(Entender::normalizar($texto))) {
            $f->quitar('citada');
            $tipos = array_values(array_unique(array_map(fn ($v) => $this->tipoDe((string) $v['nombre']), $vistas)));
            $this->dgDecir($this->dgExplicarTipos($tipos), 'opciones');
            return;
        }

        // Elige DOS o más ("la opción 4 y 5", "también este", "uno de cada
        // uno"): un carrito de varios productos lo armás vos. Antes se tomaba
        // solo la primera y la otra se perdía.
        $nv = Entender::normalizar($texto);
        if (preg_match('/\bopcion(es)? \d+\s*(y|,|e)\s*(la |el |opcion )?\d+\b|\b(la|el) \d+ (y|e) (la|el) \d+\b|\btambien (este|ese|esta|esa|estos|esos|quiero|me (manda|envia)|de este|de ese|uno)\b|\b(uno|una|1) de cada\b|\bde cada (uno|una|opcion|presentacion)\b/', $nv)
            || (! str_contains($texto, '?') && preg_match('/\b(las dos opciones|me (llevo|manda|envia) (los|las) dos|quiero (los|las) dos|ambos)\b/', $nv))) {
            $f->quitar('citada');
            $this->pasarAWil('eligió más de una presentación', false);
            return;
        }

        // "¿Tiene fotos reales?", "¿cómo quedan puestos?": las fotos de uso.
        if ($vistas && $this->dgPideFotosDeUso($texto, $vistas)) {
            $f->quitar('citada');
            $f->poner('dpaso', 'opciones');
            return;
        }

        // "¿Solo de ese?", "¿no hay más?", "¿nada más ese tienen?": pregunta si
        // hay otras opciones. NO está eligiendo (antes se tomaba como compra).
        if ($vistas && $this->dgPreguntaSoloHay(Entender::normalizar($texto))) {
            $f->quitar('citada');
            $this->dgSoloHayEsa($vistas, (string) ($faltan[0] ?? ''));
            return;
        }

        // "¿Para cuánto peso es?", "¿de qué peso es la M?": el rango de la talla.
        if (preg_match('/\b(para )?(cuanto|que|cual) (peso|libras|kilos)\b|\bhasta cuanto pesa\b|\bpara que peso\b/', $n0)
            && ! Entender::peso($texto)) {
            $ts = array_values(array_unique(array_map('mb_strtoupper', $this->dgTallas($texto) ?: (array) $f->dato('tallas', []))));
            $lin = [];
            foreach ($ts as $t) {
                if ($r = $this->guionRangoLb($t)) $lin[] = 'La talla *' . $this->bonita($t) . '* es para bebés de *' . $r[0] . ' a ' . $r[1] . ' libras* (' . round($r[0] / 2.2046) . '–' . round($r[1] / 2.2046) . ' kg).';
            }
            if ($lin) { $f->quitar('citada'); $this->dgDecir('Con gusto 😊 ' . implode("\n", $lin), 'opciones'); return; }
        }

        // "¿Y si le quedan a niños gorditos?" viendo una talla especial: la
        // cintura (lo que dice el empaque). Las de bebé no: lo ves vos.
        if (preg_match('/\b(gordit\w*|gordo|gorda|llenit\w*|cadera\w*|ancho|anchit\w*|grueso de cintura|panzon\w*)\b/', $n0)) {
            $cin = (array) config('asistente.cintura_cm', []);
            $lin = [];
            foreach (array_unique(array_map('mb_strtoupper', (array) $f->dato('tallas', []))) as $t) {
                if (isset($cin[$t])) $lin[] = 'La talla *' . $this->bonita($t) . '* tiene cintura ajustable de *' . $cin[$t][0] . ' a ' . $cin[$t][1] . ' cm*.';
            }
            if ($lin) { $f->quitar('citada'); $this->dgDecir("Sí 😊 Son elásticos y se ajustan.\n" . implode("\n", $lin), 'opciones'); return; }
        }

        // "La niña se ve delgada, entonces es pamper pequeño" (6106 6682):
        // se le pregunta el peso y, como casi nunca lo saben, de una vez se le
        // dice cuál es la talla anterior por si es delgadito (Wil).
        if (preg_match('/\b(delgad\w*|flac\w*|flaquit\w*|delgadit\w*|menudit\w*|es (pequen|chiquit)\w* de cuerpo)\b/', $n0)
            && ! Entender::peso($texto) && ! $this->dgTallas($texto)) {
            $t0 = (string) (((array) $f->dato('tallas', []))[0] ?? '');
            $orden = array_map('mb_strtoupper', (array) config('asistente.tallas', []));
            $i = $t0 !== '' ? array_search(mb_strtoupper($t0), $orden, true) : false;
            $ant = ($i !== false && $i > 0) ? $orden[$i - 1] : null;
            $txt = 'Con gusto 😊 Lo que manda es el peso. ¿Sabe más o menos cuánto pesa?';
            if ($ant && ($pl = $this->pesoDe($ant)) !== '') {
                $txt .= "\n\nSi no lo sabe: la talla anterior es la *" . $this->bonita($ant) . '* (' . $pl . '). Si es delgadito(a), esa le puede quedar mejor. Si la quiere ver, escríbame *' . $this->bonita($ant) . '* 😊';
            }
            $f->quitar('citada');
            $this->dgDecir($txt, 'opciones');
            return;
        }

        // "¿Los de noche se pueden poner de día?", "porque hace bastante pipí".
        if (preg_match('/\bnoche\b.*\b(de dia|en el dia|durante el dia|en la manana|cualquier hora)\b|\b(de dia|durante el dia)\b.*\bnoche\b/', $n0)
            && preg_match('/\b(puede|pueden|puedo|se les|sirven?|usar|poner)\b/', $n0)) {
            $f->quitar('citada');
            $this->dgDecir('Sí 😊 Los de noche se pueden usar a cualquier hora. Como aguantan más (hasta *2 litros*), son buena opción si el bebé hace bastante pipí 🌙', 'opciones');
            return;
        }

        // "La opción 1 trae 50 unidades": lo confirma (antes iba al rombo y a vos).
        if (preg_match('/\bopcion\s*(\d)\b.*\b(trae|tiene|son|viene|vienen)\s+(\d{1,3})\b/', $n0, $mu)
            && ! preg_match('/\b(quiero|quisiera|deme|mandeme|me manda|envieme|necesito|ocupo)\b/', $n0)) {
            foreach ($this->guionOpcionesVistas() as $o) {
                if ((int) $o['opcion'] !== (int) $mu[1] || empty($o['unidades'])) continue;
                $f->quitar('citada');
                $ok = (int) $o['unidades'] === (int) $mu[3];
                $this->dgDecir(($ok ? 'Así es 😊 ' : 'Con gusto 😊 ') . 'La *opción ' . $o['opcion'] . '* trae *' . (int) $o['unidades'] . ' unidades* y cuesta *$'
                    . number_format((float) $o['precio'], 2) . '*' . $this->dgOferta($this->dgIdDeOpcion((int) $o['opcion'])) . '.', 'opciones');
                return;
            }
        }

        // "Es un niño especial", "no camina", "tiene autismo": cuenta algo de su
        // niño, no pregunta. Antes se le repetía "Solo tenemos esta presentación".
        if (! str_contains($texto, '?')
            && preg_match('/\b(es (un|una) (nino|nina|bebe|joven|muchacho|muchacha)? ?(especial|espesial)|nino especial|nina especial|tiene (autismo|paralisis|discapacidad|sindrome)|no camina|no habla|es especial)\b/', $n0)
            && ! preg_match('/\b(quiero|quisiera|deme|mandeme|me manda|envieme|cuanto|precio|cuantos)\b/', $n0)) {
            $f->quitar('citada');
            return;
        }

        if ($this->dgUnaSolaInfo($texto)) return;

        // ¿Eligió una? (por número, por nombre, o respondiendo a la foto)
        // Una pregunta ("¿tendrán de más unidades?") no es elegir, aunque
        // responda citando la foto o nombre algo de la opción.
        // "El precio", "esté que precio", "¿y cuánto sale?": pregunta el precio
        // (aunque cite la foto), no está eligiendo.
        $esPregunta = (str_contains($texto, '?') || preg_match('/^\s*(tendran|tendra|tiene|tienen|hay|habra|cual|cuales|que|como|cuanto|cuantos|cuantas|de cuantos|vienen|traen|son|es)\b/', $nn ?? Entender::normalizar($texto))
                || preg_match('/\b(precio|precios|cuanto (cuesta|vale|sale|es)|que cuesta|que vale|a como)\b/', Entender::normalizar($texto)))
            && ! preg_match('/\b(quiero|deme|mandeme|me manda|envieme|la opcion|opcion \d)\b/', Entender::normalizar($texto));

        // "Y la opción 5, ¿cuál es la diferencia?": nombra la opción pero
        // PREGUNTA, no elige (antes se tomaba como que eligió la 5).
        // "De 43 a 50" (libras) tampoco es elegir: el 50 no es "la de 50
        // unidades".
        $nq = Entender::normalizar($texto);
        if (preg_match('/\b(diferencia|diferencias|en que se diferencia|cual es (la )?mejor|cual me conviene|cual es mas|que tienen? de diferentes?|para que (es|sirve)|como es|como son)\b/', $nq)
            && ! preg_match('/\b(quiero|deme|mandeme|me manda|envieme)\b/', $nq)) {
            $esPregunta = true;
        }
        if (preg_match('/^\s*(de\s+)?\d{1,3}\s*(a|-|y)\s*\d{1,3}\s*(lb|lbs|libras?|kg|kilos?)?\s*$/', $nq)) {
            $esPregunta = true;
        }
        // "¿Y el Magic?", "y la de noche": pregunta por ella, no la elige.
        if (preg_match('/^\s*y (el|la|los|las|de|del) /', $nq) && ! preg_match('/\b(quiero|deme|mandeme|me manda|envieme|tambien)\b/', $nq)) {
            $esPregunta = true;
        }

        // "¿Tendrán de más unidades?", "¿paquete más grande?"
        if ($this->dgPideMasUnidades(Entender::normalizar($texto))) { $f->quitar('citada'); $this->dgMasUnidades(); return; }

        // Decir solo el tipo ("de pegar a los lados", "calzoncito") contesta
        // "¿cómo lo desea?": no es elegir una presentación, aunque esas
        // palabras estén en el nombre del producto.
        $nt = Entender::normalizar($texto);
        $soloTipo = in_array(Entender::tipo($texto), ['cinta', 'calzoncito'], true)
            && ! preg_match('/\b(quiero|quisiera|deme|mandeme|me manda|envieme|necesito|ocupo|opcion|la \d|el \d|\d+ paquetes?)\b/', $nt)
            && $this->dgCantidadEn($texto) === null && ! $this->dgProductoNombrado($texto);
        // "De estas tengo por el momento", "todavía me quedan", "casi se me
        // terminan": cuenta lo que tiene, no está pidiendo. No se elige nada.
        if (preg_match('/\b(de (estas|estos|esas|esos|esta|este) (tengo|todavia tengo|aun tengo)|todavia (tengo|me quedan)|aun (tengo|me quedan)|ya tengo|tengo (todavia|aun|por el momento)|por el momento tengo|me quedan|se me (estan )?(terminando|acabando)|casi se me (terminan|acaban)|ya casi se me)\b/', $nt)
            && ! preg_match('/\b(quiero|quisiera|deme|mandeme|me manda|envieme|necesito|ocupo|\d+ paquetes?)\b/', $nt)) {
            $f->quitar('citada');
            return;
        }

        // Citar la foto no alcanza: "No dan margen de ganancia para negocios"
        // citando la foto del Comfy se tomaba como que eligió el Comfy. La cita
        // vale si el mensaje es corto o dice que lo quiere.
        $citada = $f->dato('citada');
        if ($citada) {
            $nc = Entender::normalizar($texto);
            $eligeConCita = ! preg_match('/\b(no|margen|ganancia|negocio|revender|reventa|mayoreo|mayor|distribuidor|precio|cuanto|cuesta|vale)\b/', $nc)
                && (mb_strlen($nc) <= 25
                    || preg_match('/\b(quiero|quisiera|ese|esa|este|esta|esos|esas|estos|estas|me lo|me los|deme|mandeme|envieme|lo llevo|los llevo|me interesa|opcion|si|de este|de ese)\b/', $nc));
            if (! $eligeConCita) $citada = null;
            // "Opción 2" escrito, respondiendo a OTRO mensaje (6680 8843: citó
            // la foto del de día y escribió "Opcion 2" = Magic): manda el número
            // escrito, no el mensaje citado.
            if ($citada && preg_match('/\b(opcion|opc|numero|la|el)\s*#?\s*\d{1,2}\b|^\s*\d{1,2}\s*$/', $nc) && Entender::opcion($texto, $vistas)) $citada = null;
        }
        $id = ($esPregunta || $soloTipo) ? null : ($citada ?: Entender::opcion($texto, $vistas));
        // Se le acababa de decir "Es esta 😊 Opción 4…" y contesta "sí, me
        // interesa", "esa", "ok": eligió ESA (antes se le volvía a preguntar
        // de cuál, con toda la lista).
        if (! $id && ! $esPregunta && ($sen = (string) $f->dato('senalada')) !== ''
            && (Entender::siNo($texto) === true || Entender::quiereComprar($texto) || preg_match('/\b(me interesa|esa|ese|esa misma|ese mismo)\b/', Entender::normalizar($texto)))) {
            $id = $sen;
        }
        $f->quitar('senalada');
        if ($soloTipo) $f->quitar('citada');

        // Hay una sola opción y dice "quiero 2", "sí", "lo quiero": es esa.
        // "Bueno gracias", "ok gracias" es despedirse, no elegir.
        $soloGracias = (bool) preg_match('/\bgracias\b/', Entender::normalizar($texto))
            && $this->dgCantidadEn($texto) === null && ! Entender::quiereComprar($texto)
            && ! preg_match('/\b(quiero|deme|mandeme|me manda|envieme|necesito|ocupo)\b/u', Entender::normalizar($texto));
        if (! $id && count($vistas) === 1 && ! $soloGracias && ! $esPregunta
            && ($this->dgCantidadEn($texto) !== null || Entender::siNo($texto) === true || Entender::quiereComprar($texto)
                || preg_match('/^\s*(quiero|deme|mandeme|me manda|necesito|ocupo)\b/u', Entender::normalizar($texto)))) {
            $id = $vistas[0]['id'];
        }
        $f->quitar('citada');
        if ($id && ($elegida = ProductSize::with('product')->find($id))) {
            $this->dgElegir($elegida, $this->dgCantidadEn($texto));
            return;
        }

        // Dijo el tipo o día/noche ("en calzoncito los quiero", "el de
        // noche"): si con eso queda UNA sola, esa es la que eligió.
        $idsVistas = array_column($vistas, 'id');
        $ops = array_values(array_filter($this->guionOpcionesVistas(), fn ($o) => in_array($this->dgIdDeOpcion($o['opcion']), $idsVistas, true)));
        $nn = Entender::normalizar($texto);
        // Pide OTRA talla ("y la talla M"): se suman sus fotos, sin perder las de antes.
        $nuevas = array_values(array_diff($this->dgTallas($texto), (array) $f->dato('tallas', [])));
        // "¿Y la XXL sí tiene en calzón?": pregunta por OTRA talla (una sola):
        // se le muestra esa, con lo que pidió (y si no hay, se le dice).
        if (count($nuevas) === 1 && count($this->dgTallas($texto)) === 1 && ! preg_match('/\b(tambien|ademas|y otr[oa]|mas otr[oa])\b/', $nn)) {
            $this->dgAnotarTipo($texto);
            $f->poner('tallas', []);
            $this->dgConTalla($nuevas[0], '');
            return;
        }
        if ($nuevas) {   // pide otra talla más ("y también la L"): se suma, si son pocas
            $todas = array_values(array_unique(array_merge(array_map('mb_strtoupper', (array) $f->dato('tallas', [])), array_map('mb_strtoupper', $nuevas))));
            if (count($todas) <= 3 && ! (array) $f->dato('carrito', [])) {
                $this->dgAnotarTipo($texto);
                $this->dgConVariasTallas($todas, '');
                return;
            }
            $this->pasarAWil('pide varias tallas (' . implode(', ', array_merge((array) $f->dato('tallas', []), $nuevas)) . ')', false);
            return;
        }

        // "¿Cuál es la diferencia entre el de noche y el de día?": es una
        // pregunta, no un filtro. Se contesta y no se reenvían fotos.
        if (Entender::tipo($texto) === 'diferencia' || $this->guionPideDiferencia($nn)
            || preg_match('/\b(diferencia|diferencias|en que se diferencian|que tienen? de diferentes?|cual es mejor|cual me conviene|entre (el|la|los|las)? ?(de )?(noche|dia).*(y|o) (el|la|los|las)? ?(de |d )?(noche|dia))\b/', $nn)) {
            $txt = $this->dgTextoDiaNoche($ops) ?? ($ops ? $this->guionDiferenciaReglas($ops) : '');
            if ($txt !== '') { $this->dgDecir($txt, 'opciones'); return; }
        }

        // El tipo que dijo antes ("de cinta") sigue valiendo cuando después
        // dice "de noche".
        $quiereNoche = (bool) preg_match('/\bnoche|nocturn|dormir/', $nn);
        $quiereDia   = (bool) preg_match('/\bde dia\b|\bdiario|para el dia/', $nn);
        // "De noche y de día", "día o noche": cualquiera de las dos, no filtra.
        if (preg_match('/\bnoche (y|o) (de |para el )?dia\b|\bdia (y|o) (de |para la )?noche\b/', $nn)) { $quiereNoche = false; $quiereDia = false; }
        $tipo = Entender::tipo($texto);
        if (in_array($tipo, ['cinta', 'calzoncito'], true)) $f->poner('dtipo', $tipo);
        elseif ($f->dato('dtipo') && ($quiereNoche || $quiereDia)) $tipo = (string) $f->dato('dtipo');
        if (in_array($tipo, ['cinta', 'calzoncito'], true) || $quiereNoche || $quiereDia) {
            $tVer = array_map('mb_strtoupper', $this->dgTallasSinElegir() ?: (array) $f->dato('tallas', []));
            if ($tipo === 'cinta' && count($tVer) === 1 && in_array($tVer[0], array_map('mb_strtoupper', (array) config('asistente.tallas_nino', [])), true)) {
                $f->quitar('citada');
                $this->dgDecir('La talla *' . $this->bonita($tVer[0]) . '* viene solo en calzoncito (tipo pants) 😊 No se fabrica de cinta.'
                    . (preg_match('/^4/', $tVer[0]) ? ' Si lo necesita de pegar a los lados, la talla más grande en cinta es la *XXXL* (39–55 lb).' : ''), 'opciones');
                return;
            }
            if ($tipo === 'calzoncito' && array_map('mb_strtoupper', $this->dgTallasSinElegir() ?: (array) $f->dato('tallas', [])) === ['RN']) {
                $f->quitar('citada');
                $this->dgRNCalzoncito();
                return;
            }
            $sirven = array_values(array_filter($ops, function ($o) use ($tipo, $quiereNoche, $quiereDia) {
                if (in_array($tipo, ['cinta', 'calzoncito'], true) && mb_strtolower($o['tipo']) !== $tipo) return false;
                if ($quiereNoche && ! $o['noche']) return false;
                if ($quiereDia && $o['noche']) return false;
                return true;
            }));
            // "Quiero 2 de cinta": los 2 se guardan para cuando elija cuál.
            if (($c = $this->dgCantidadEn($texto)) !== null) $f->poner('cant_pend', $c);

            // Del catálogo hay más de ese tipo que las que vio ("tenemos varios
            // de pegar a los lados"): se le mandan todas las de su talla.
            $tallasVer = $this->dgTallasSinElegir() ?: (array) $f->dato('tallas', []);
            if ($tallasVer && count($tallasVer) === 1) {
                $cat = $this->presentaciones([$tallasVer[0]], 'ambos')->filter(function ($s) use ($tipo, $quiereNoche, $quiereDia) {
                    $nom = (string) $s->product->name;
                    if (in_array($tipo, ['cinta', 'calzoncito'], true) && mb_strtolower($this->tipoDe($nom)) !== $tipo) return false;
                    $esNoche = (bool) preg_match('/noche|nocturn/iu', $nom);
                    if ($quiereNoche && ! $esNoche) return false;
                    if ($quiereDia && $esNoche) return false;
                    return true;
                })->values();
                if ($cat->count() > count($sirven) && ! ($this->dgCantidadEn($texto) !== null && $cat->count() === 1)) {
                    $enviadas = [];
                    foreach ($this->dgVariadas($cat, max(1, (int) config('asistente.max_fotos', 4))) as $s) {
                        $nro = count($enviadas) + 1;
                        $this->dgTarjeta($s, $nro, '');
                        $enviadas[] = ['opcion' => $nro, 'id' => (string) $s->id];
                    }
                    $f->poner('fotos_enviadas', $enviadas);
                    $this->dgPreguntarDespuesDeFotos($this->guionOpcionesVistas());
                    return;
                }
            }

            // Si además dice que lo quiere ("quiero 2 de noche"), es una
            // elección. Si solo dice el tipo ("calzoncito"), se le reenvían
            // las fotos de ese tipo y nada más: todavía no eligió.
            $explicito = $this->dgCantidadEn($texto) !== null || Entender::quiereComprar($texto) || (bool) $f->dato('cant_pend')
                || (bool) preg_match('/^\s*(quiero|deme|mandeme|me manda|necesito|ocupo|lo quiero|los quiero)\b/u', $nn)
                // "Y quisiera los calzoncitos de día": lo quiere, aunque no empiece con "quiero".
                || (bool) preg_match('/\b(quisiera|quiero|deseo|me llevo)\s+(los|las|el|la|unos|unas)?\s*(de\s+)?(calzon\w*|cinta\w*|pants|de dia|de noche|magic|jumbo)/u', $nn);

            // Pidió varias tallas y en alguna no hay de ese tipo ("cinta" y en
            // M solo hay calzoncito): se le dice, en vez de callarlo.
            $que = trim((in_array($tipo, ['cinta', 'calzoncito'], true) ? 'de ' . $tipo : '') . ($quiereNoche ? ' de noche' : ($quiereDia ? ' de día' : '')));
            $nota = $this->dgTallasSinEseTipo($ops, $sirven, $que);

            if (count($sirven) === 1 && $explicito) {
                $s = ProductSize::with('product')->find($this->dgIdDeOpcion($sirven[0]['opcion']));
                if ($s) {
                    if ($nota !== '') $this->texto($nota);
                    $this->dgElegir($s, $this->dgCantidadEn($texto));
                    return;
                }
            }

            if ($sirven && count($sirven) < count($ops)) {
                $this->dgReenviar($sirven, $nota);
                return;
            }

            if (count($sirven) > 1) {
                // Todas las que vio son de lo que pidió: se le dice, sin preguntarle cuál.
                $f->poner('dpaso', 'opciones');
                $que = trim((in_array($tipo, ['cinta', 'calzoncito'], true) ? 'de ' . $tipo : '') . ($quiereNoche ? ' de noche' : ($quiereDia ? ' de día' : '')));
                $this->texto((count($sirven) === 2 ? 'Las dos son ' : 'Todas son ') . $que . ' 😊');
                return;
            }

            if (! $sirven) {
                // No se le dice "no hay": hay otras presentaciones en la talla y
                // la alternativa la ofrecés vos (Wil).
                $this->pasarAWil('pide ' . ($que !== '' ? $que : 'otra presentación') . ' (no hay en esa talla; hay alternativas)', false);
                return;
            }
        }

        // Ya eligió de una talla y a la otra le dice que no ("no", "así está
        // bien"): se quita esa talla y sigue.
        if (Entender::siNo($texto) === false && (array) $f->dato('carrito', []) && ($faltan = $this->dgTallasSinElegir())) {
            $f->poner('tallas', array_values(array_filter((array) $f->dato('tallas', []), fn ($t) => mb_strtoupper($t) !== mb_strtoupper($faltan[0]))));
            $this->dgDespuesDeElegir('Con gusto 😊' . "\n\n");
            return;
        }

        // ¿Tiene dudas? → se le explica el propósito de cada una.
        // Solo si pregunta por la diferencia o para qué es cada una (un "?"
        // suelto no basta: "¿De sinta?" es otra cosa).
        $duda = Entender::tipo($texto) === 'diferencia' || $this->guionPideDiferencia($nn)
            || preg_match('/\b(cual es (la )?(mejor|diferencia)|diferencia|para que (es|son|sirve)|que es|como es|como son|explique|expliqueme|duda)\b/', $nn);
        if ($duda) {
            $txt = $ops ? ($this->dgTextoDiaNoche($ops) ?? $this->guionDiferenciaReglas($ops)) : '';
            if ($txt !== '') { $this->dgDecir($txt, 'opciones'); return; }
        }

        if (Entender::siNo($texto) === false || Entender::esCortesia($texto)) return;   // "no, gracias": sin insistir

        // Otra talla en vez de elegir.
        if ($t = $this->dgTallas($texto)) { $this->dgConTalla($t[0], ''); return; }

        // "Y los de 37 a 64 libras": el rango de una talla (dgTalla lo reconoce).
        if (preg_match('/\b\d{1,3}\s*(a|-|y|hasta|\s)\s*\d{1,3}\s*(libras?|lbs?|lb|kilos?|quilos?|kgs?|kg)\b/', Entender::normalizar($texto))) { $this->dgTalla($texto, ''); return; }

        // Dice el peso viendo las fotos: si la talla que está viendo le queda,
        // se le confirma y sigue eligiendo; si no, se busca la que le queda.
        if ($p = Entender::peso($texto)) {
            $lb = ! empty($p['kg']) ? (str_ends_with((string) ($p['dicho'] ?? ''), 'lb') ? (float) $p['dicho'] : round($p['kg'] * 2.2046, 1)) : (float) ($p['valor'] ?? 0);
            $actual = mb_strtoupper((string) (((array) $f->dato('tallas', []))[0] ?? ''));
            if ($lb > 25 || ! empty($p['kg'])) {
                if ($actual !== '' && in_array($actual, $this->dgTallasPorPeso($lb), true)) {
                    $f->poner('peso_lb', $lb);
                    $v = rtrim(rtrim(number_format($lb, 1), '0'), '.');
                    $this->dgDecir('Con ' . $v . ' libras le queda bien la talla *' . $this->bonita($actual) . '* 😊', 'opciones');
                    return;
                }
            }
            // La talla que estaba viendo no le queda con ese peso: se le dice por qué.
            $prev = '';
            if ($actual !== '' && ($plA = $this->pesoDe($actual)) !== '') {
                $prev = 'La talla *' . $this->bonita($actual) . '* es de ' . $plA . ' 😊 ';
            }
            $this->dgConPeso($p, $prev);
            return;
        }

        // Pregunta el precio o cuántos trae: el de cada opción, y nada más.
        if ($ops && (Entender::preguntaPrecio($texto) || preg_match('/\b(precio|cuanto (me )?sale|en total|cuantos trae)\b/', $nn))) {
            $l = array_map(fn ($o) => '• *Opción ' . $o['opcion'] . '* (' . trim(preg_replace('/\s*\(.*$/u', '', $o['nombre'])) . '): $'
                . number_format($o['precio'], 2) . ' · ' . $o['unidades'] . ' unidades' . $this->dgOferta($this->dgIdDeOpcion($o['opcion'])), $ops);
            $this->dgDecir("Con gusto 😊\n\n" . implode("\n", $l), 'opciones');
            $this->dgPedirMunicipioSiFalta();
            return;
        }

        // "2 paquetes", "quiero uno" y hay varias: ¿de cuál? (el número se guarda)
        if (count($ops) > 1 && ($this->dgCantidadEn($texto) !== null || Entender::quiereComprar($texto)
                || preg_match('/^\s*(quiero|deme|mandeme|me manda|envieme|necesito|ocupo)\b/u', $nn))) {
            if (($c = $this->dgCantidadEn($texto)) !== null) $f->poner('cant_pend', $c);
            $this->dgListaDeOpciones('Con gusto 😊 ¿De cuál le enviamos?', $ops);
            return;
        }

        // "De este quiero", "estos necesito", "uno de estos", "de esos": eligió.
        // Si vio una sola, es esa. Si vio varias: en "solo asesora" te lo pasa
        // (vos ves en el chat cuál citó); si no, se le pregunta cuál.
        if ($this->dgEligeEste($texto)) {
            if (count($vistas) === 1 && ($s = ProductSize::with('product')->find($vistas[0]['id']))) {
                $this->dgElegir($s, $this->dgCantidadEn($texto));
                return;
            }
            if (static::soloAsesora()) {
                $this->cortarAntesDeLaOrden('municipio', '¡Con gusto! 😊');
                return;
            }
            if ($ops) { $this->dgListaDeOpciones('Con gusto 😊 ¿De cuál le enviamos?', $ops); return; }
        }

        if ($this->dgSuelto($texto, 'opciones')) return;

        // "Yo quería de los otros", "el otro", "esos no": si de esa talla hay
        // presentaciones que no vio, se le mandan; si ya vio todas, es otro
        // producto (uno que no hay o que llevó antes): a una persona.
        if (preg_match('/\b(l[oa]s otr[oa]s|el otro|la otra|de otr[oa]s?|otro tipo|otra marca|otra presentacion|esos no|esas no|no son esos|no de esos|los de antes|los que (me )?(lleve|compre|mandaron)|de aquell[oa]s|aquell[oa]s|ya no tienen de)\b/', $nn)) {
            $this->dgLosOtros();
            return;
        }

        // Dice la edad viendo las fotos ("tiene 2 años, no sé cuánto pesa").
        if ($this->dgEdadEnMeses($nn) !== null && $this->dgSuelto($texto, 'peso')) return;

        // "¿Y hay de día y de noche?", "ay d día y de noche d calsoncito":
        // pregunta si hay de los dos. Se le explica cuál es de día y cuál de
        // noche, con lo que está viendo.
        if ($ops && preg_match('/\bdia\b/', $nn) && preg_match('/\bnoche\b/', $nn)
            && ($txt = $this->dgTextoDiaNoche($ops))) {
            $this->dgDecir($txt, 'opciones');
            return;
        }

        $this->dgNoEntendi('opciones', '¿Cuál de las opciones le interesa? Puede decirme el número 😊');
    }

    /** Pide otra talla después de ver las fotos: se suman sus fotos, numeradas a continuación. */
    private function dgAgregarTallas(array $nuevas): void
    {
        $f = $this->f;
        $disp = array_map('mb_strtoupper', $this->tallasDisponibles());
        $hay = array_values(array_filter($nuevas, fn ($t) => in_array(mb_strtoupper($t), $disp, true)));
        $no  = array_values(array_diff($nuevas, $hay));

        $antes = '';
        if ($no) {
            $this->marcarAgotado();
            $antes = 'En este momento no tenemos talla ' . $this->unir(array_map(fn ($t) => $this->bonita($t), $no)) . ' 😔';
        }
        if (! $hay) { $this->dgDecir($antes, 'opciones'); return; }

        $f->poner('tallas', array_values(array_unique(array_merge((array) $f->dato('tallas', []), array_map('mb_strtoupper', $hay)))));
        $enviadas = (array) $f->dato('fotos_enviadas', []);

        foreach ($hay as $t) {
            $primera = true;
            foreach ($this->presentaciones([$t], 'ambos')->take(max(1, (int) config('asistente.max_fotos', 4))) as $s) {
                $nro = count($enviadas) + 1;
                $pre = $primera ? trim($antes . "\n\n*Talla " . $this->bonita($t) . '* 👇') : '';
                $this->dgTarjeta($s, $nro, $pre);
                $enviadas[] = ['opcion' => $nro, 'id' => (string) $s->id];
                $primera = false; $antes = '';
            }
        }
        $f->poner('fotos_enviadas', $enviadas);

        // La pregunta, solo con lo de la talla nueva.
        $nuevasUp = array_map('mb_strtoupper', $hay);
        $ops = array_values(array_filter($this->guionOpcionesVistas(), function ($o) use ($nuevasUp) {
            $s = ProductSize::with('product')->find($this->dgIdDeOpcion($o['opcion']));
            return $s && in_array(mb_strtoupper(trim((string) $s->size)), $nuevasUp, true);
        }));
        $this->dgPreguntarDespuesDeFotos($ops);
    }

    /** Eligió una presentación: al pedido, y sigue con la otra talla o el municipio. */
    private function dgElegir(ProductSize $s, ?int $cant): void
    {
        $f = $this->f;

        // 🔷 El rombo: ¿de verdad está pidiendo, o solo pregunta / agradece /
        // se despide? Decide la IA (Haiku) leyendo el chat, en vez de reglas
        // de palabras. Si dice que no pide → no se da por elegida y el chat
        // pasa a 🤖 Revisar, sin decirle nada al cliente. Si la IA no contesta,
        // sigue la regla de siempre. Lo obvio ("1", "la 2", "el primero") no
        // se pregunta.
        $eligio = trim((string) $s->product->name) . ' talla ' . trim((string) $s->size);
        try {
            $ultimo = Entender::normalizar((string) optional(\App\Models\WaMensaje::where('conversacion_id', $this->conv->id)
                ->where('direccion', 'entrante')->latest('id')->first(['texto']))->texto);
            $obvio = (bool) preg_match('/^(la |el )?(opcion |numero |# ?)?\d{1,2}$|^(la |el )?(primer[oa]?|segund[oa]|tercer[oa]|cuart[oa])( opcion)?$/', trim($ultimo));
            // "Este quiero", "estos estarían bien" viendo varias opciones y sin
            // decir cuál (7662 5412). Wil: en cuanto dice que lo quiere, se le
            // pregunta el municipio para cotizar el envío; después le da la
            // leyenda y el chat pasa a vos (vos confirmás cuál y hacés la orden).
            // No pasa por la IA ni se elige una opción a ciegas.
            if (! $obvio && ! $f->dato('citada') && count($this->guionOpcionesVistas()) > 1
                && preg_match('/\b(estos|estas|esos|esas|este|esta|ese|esa)\b/', $ultimo)
                // Que diga que lo QUIERE ("este quiero", "estos estarían bien",
                // "ese mándeme") o sea solo "este". "¿Y esos no les molestan a
                // los bebés?" (6192 1041) es una pregunta, aunque no lleve "?".
                && (preg_match('/\b(quiero|quisiera|mandeme|mandemelo|me lo manda|me los manda|envieme|deme|estaria bien|estarian bien|esta bien|me gusta\w*|seria|serian|ese mero|esos meros|llevo|me llevo|ocupo|necesito)\b/', $ultimo)
                    || count(preg_split('/\s+/', trim($ultimo))) <= 3)
                && ! preg_match('/\b(que|como|cuanto|cuantos|cuantas|cual|cuales|donde|molest\w*|pica\w*|irrita\w*|duran?|aguanta\w*|sirve\w*|quedan?|traen?|vienen?|son de|es de)\b/', $ultimo)
                && ! preg_match('/\b(opcion|primer|segund|tercer|cuart|quint|\d)\b|\b(cinta|calzoncito|magic|jumbo|comfy|noche|dia)\b/', $ultimo)
                && ! str_contains($ultimo, '?')) {
                $f->quitar('citada');
                if (! $f->dato('municipio')) {
                    $f->poner('volver_a', 'opciones');
                    $f->poner('vago_a_wil', true);
                    $this->dgDecir('¡Con gusto! 😊 📦 Para cotizarle el costo del envío, ¿nos podría comentar de qué municipio nos escribe?', 'muni_envio');
                    return;
                }
                $this->pasarAWil('quiere comprar (dijo "' . mb_substr($ultimo, 0, 40) . '"): falta saber cuál opción', false);
                return;
            }
            $modo = \App\Services\SombraElegir::modo();
            if (! $obvio && $modo === 'decide') {
                [$pide, $porQue] = \App\Services\SombraElegir::decidir($this->conv, $eligio);
                if ($pide === false) {
                    $f->quitar('citada');
                    // Era una pregunta ("cada paquetito tiene 10?"): si se puede
                    // contestar con los datos, se contesta; si no, a vos.
                    if ($this->dgUnaSolaInfo((string) optional(\App\Models\WaMensaje::where('conversacion_id', $this->conv->id)
                        ->where('direccion', 'entrante')->latest('id')->first(['texto']))->texto)) return;
                    $this->pasarAWil('IA: no está pidiendo todavía (' . $eligio . ') — ' . $porQue, false);
                    return;
                }
            } elseif (! $obvio && $modo === 'sombra') {
                \App\Services\SombraElegir::anotar($this->conv, $eligio);
            }
        } catch (\Throwable $e) {
        }
        if ($cant && $cant > (int) config('asistente.max_paquetes', 10)) { $this->pasarAWil("pide {$cant} paquetes"); return; }

        $carrito = (array) $f->dato('carrito', []);
        $carrito = array_values(array_filter($carrito, fn ($c) => (string) $c['id'] !== (string) $s->id));
        // Lo dijo antes de elegir ("mándeme 2" y había varias).
        if ($cant === null && ($pend = (int) $f->dato('cant_pend'))) $cant = $pend;
        $f->quitar('cant_pend');
        $carrito[] = ['id' => (string) $s->id, 'cant' => $cant ?: 1, 'dicha' => $cant !== null];
        $f->poner('carrito', $carrito);
        $f->quitar('dtipo');

        $que = '*' . $this->nombreLimpio((string) $s->product->name) . '* talla ' . $this->bonita(trim((string) $s->size));


        // Quedan tallas por elegir y no dijo cuántos de esta: se pregunta ya,
        // antes de pasar a la otra.
        if ($this->dgTallasSinElegir() && $cant === null) {
            $this->dgDecir('¡Con gusto! 😊 ¿Cuántos paquetes de ' . $que . ' le enviamos?', 'cantidad_item');
            return;
        }

        // Cliente nuevo que eligió: las fotos reales de cómo queda puesto, de
        // ilustración (si están subidas en el admin).
        $this->dgFotosDeUso($s);

        // Si dijo cuántos, va en la confirmación ("2 paquetes de *Magic* talla M").
        $cuantos = $cant && $cant > 1 ? $cant . ' paquetes de ' : '';
        $this->dgDespuesDeElegir('¡Con gusto! 😊 ' . $cuantos . $que . ".\n\n");
    }

    /**
     * La tarjeta de una presentación y, debajo, sus fotos reales de cómo
     * queda puesto (cliente nuevo, una vez por producto). Ver dgFotosDeUso.
     */
    private function dgTarjeta(ProductSize $s, int $nro, string $pre): void
    {
        // La explicación ("Con 19 libras le queda la talla M 😊") va en su
        // propio mensaje, ANTES de las fotos: pegada al pie de la primera foto
        // el cliente no la veía.
        if (trim($pre) !== '') {
            $this->texto(trim($pre));
            $pre = '';
        }
        $this->tarjeta($s, $nro, $pre);
        // Debajo de la tarjeta: el video de cómo queda (si el producto lo tiene),
        // y si no, las fotos de uso. Solo a clientes nuevos, una vez por producto.
        if (! $this->dgVideoDeTarjeta($s)) $this->dgFotosDeUso($s);
    }

    /** 🎬 El video del producto debajo de su tarjeta (cliente nuevo, una vez por producto). */
    private function dgVideoDeTarjeta(ProductSize $s): bool
    {
        try {
            $p = $s->product;
            if (! $p || ! $s->tieneVideo()) return false;
            if (! $this->clienteNuevo() || ! $this->conv->ventanaAbierta()) return false;
            $ya = array_map('strval', (array) $this->f->dato('videos_enviados', []));
            if (in_array((string) $p->id, $ya, true)) return true;   // ya lo vio: tampoco las fotos
            $mid = $s->videoMediaId();
            if (! $mid) return false;
            \App\Services\WhatsappApi::enviarVideo($this->conv, $mid, 'Así quedan puestos los *' . $this->nombreLimpio((string) $p->name) . '* 😊', null, true, $s->videoUrl());
            $ya[] = (string) $p->id;
            $this->f->poner('videos_enviados', $ya);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Fotos reales de cómo queda puesto ("📷 Cómo queda puesto" en el admin).
     * Solo a clientes nuevos, máximo 2 por presentación y una sola vez por
     * producto en el chat. Sirven las de cualquier talla del producto.
     * True si mandó alguna.
     */
    private function dgFotosDeUso(ProductSize $s): bool
    {
        try {
            if (! $this->clienteNuevo() || ! $this->conv->ventanaAbierta()) return false;

            $ya = array_map('strval', (array) $this->f->dato('uso_enviadas', []));
            if (in_array((string) $s->product_id, $ya, true)) return false;

            $urls = array_slice($s->fotosUsoUrls(), 0, 2);
            if (! $urls) return false;

            // WhatsApp solo acepta JPG/PNG: lo demás (webp, heic…) se pasa a JPG.
            $urls = array_values(array_filter(array_map(function ($u) {
                $ruta = str_contains($u, '/storage/') ? '/storage/' . explode('/storage/', $u, 2)[1] : $u;
                return \App\Services\FotoWhatsapp::url($ruta, (int) (crc32($u) % 1000000));
            }, $urls)));
            if (! $urls) return false;

            $nombre = $this->nombreLimpio((string) ($s->product->name ?? ''));
            foreach ($urls as $i => $u) {
                \App\Services\WhatsappApi::enviarImagen($this->conv, $u,
                    $i === 0 ? 'Así se ven puestos los *' . $nombre . '* 😊' : null, null, true);
            }

            $ya[] = (string) $s->product_id;
            $this->f->poner('uso_enviadas', $ya);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** "¿Tiene fotos reales?", "¿cómo quedan puestos?": manda las de lo que está viendo. True si mandó. */
    private function dgPideFotosDeUso(string $texto, array $vistas): bool
    {
        $n = Entender::normalizar($texto);
        if (! preg_match('/\b(fotos? de referencia|foto(s)? (de )?como (queda|quedan|se ve|se ven|se mira|se miran)|como (se )?(mira|miran|queda|quedan|ve|ven) puest[oa]s?|fotos? (reales?|de verdad|puest[oa]s?|de como (se )?(ven|quedan))|como (se )?(ven|quedan|queda|lucen) (puest[oa]s?|en el bebe|en la bebe|en el nino|en la nina)|(tiene|tienen|hay|me manda|mandeme|me puede mandar) (alguna |una |unas )?fotos?( reales?)?$|se ven puest[oa]s?)\b/', $n)) return false;

        $ids = [];
        if ($c = $this->f->dato('citada')) $ids[] = (string) $c;
        elseif (count($vistas) === 1) $ids[] = (string) $vistas[0]['id'];
        else foreach ($vistas as $v) $ids[] = (string) $v['id'];

        $mando = false; $productos = 0;
        foreach ($ids as $id) {
            if ($productos >= 2) break;
            $s = ProductSize::with('product')->find($id);
            if ($s && $this->dgFotosDeUso($s)) { $mando = true; $productos++; }
        }
        // Sin fotos de uso, pero con video: el video.
        if (! $mando && $this->dgMandarVideos($vistas)) return true;
        // Pidió fotos y de eso no hay fotos de uso subidas: se las mandás vos.
        if (! $mando) {
            $this->pasarAWil('pide fotos de cómo queda puesto', false);
            return true;
        }
        return $mando;
    }

    /**
     * 🎬 "¿Tiene video?", "mándeme video de esto": el video del producto del que
     * habla (el que citó, el que eligió, o los que está viendo; máximo 2). Sale
     * por su número de WhatsApp, sin cargar el servidor. Uno por producto y
     * por chat. False si ninguno tiene video (te lo pasa a vos).
     */
    private function dgMandarVideos(array $vistas): bool
    {
        try {
            if (! \App\Models\WaConversacion::columnaExiste('products', 'video_uso') || ! $this->conv->ventanaAbierta()) return false;
            $f = $this->f;
            $ids = [];
            if ($c = $f->dato('citada')) $ids[] = (string) $c;
            elseif ($car = (array) $f->dato('carrito', [])) $ids[] = (string) (end($car)['id'] ?? '');
            else foreach ($vistas as $v) $ids[] = (string) $v['id'];

            // Una por producto: la presentación que tiene (o hereda) el video.
            $tallas = [];
            foreach (array_filter($ids) as $id) {
                $s = ProductSize::with('product')->find($id);
                if ($s && $s->product && $s->tieneVideo()) $tallas[$s->product_id] = $s;
            }
            if (! $tallas) return false;

            $ya = array_map('strval', (array) $f->dato('videos_enviados', []));
            $nuevas = array_filter($tallas, fn ($s) => ! in_array((string) $s->product_id, $ya, true));
            if (! $nuevas) { $this->texto('Es el video que le mandé arriba 👆😊'); return true; }

            $mando = false;
            foreach (array_slice($nuevas, 0, 2, true) as $s) {
                $mid = $s->videoMediaId();
                if (! $mid) continue;
                $nom = $this->nombreLimpio((string) $s->product->name);
                \App\Services\WhatsappApi::enviarVideo($this->conv, $mid, 'Así quedan puestos los *' . $nom . '* 😊', null, true, $s->videoUrl());
                $ya[] = (string) $s->product_id;
                $mando = true;
            }
            $f->poner('videos_enviados', $ya);
            return $mando;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** La siguiente talla que pidió, o el municipio si ya no quedan. */
    private function dgDespuesDeElegir(string $antes): void
    {
        if ($faltan = $this->dgTallasSinElegir()) {
            $this->f->poner('dpaso', 'opciones');
            $ops = array_values(array_filter($this->guionOpcionesVistas(), function ($o) use ($faltan) {
                $s = ProductSize::with('product')->find($this->dgIdDeOpcion($o['opcion']));
                return $s && mb_strtoupper(trim((string) $s->size)) === mb_strtoupper($faltan[0]);
            }));

            // Sus fotos ya no están entre las enviadas (se reenviaron solo las
            // de otro tipo): se le vuelven a mandar las de esa talla.
            if (! $ops) {
                if (trim($antes) !== '') $this->texto(trim($antes));
                $antes = '';
                $enviadas = (array) $this->f->dato('fotos_enviadas', []);
                $pre = '*Talla ' . $this->bonita($faltan[0]) . '* 👇';
                foreach ($this->presentaciones([$faltan[0]], 'ambos')->take(max(1, (int) config('asistente.max_fotos', 4))) as $s) {
                    $nro = count($enviadas) + 1;
                    $this->dgTarjeta($s, $nro, $pre);
                    $pre = '';
                    $enviadas[] = ['opcion' => $nro, 'id' => (string) $s->id];
                }
                $this->f->poner('fotos_enviadas', $enviadas);
                $ops = array_values(array_filter($this->guionOpcionesVistas(), function ($o) use ($faltan) {
                    $s = ProductSize::with('product')->find($this->dgIdDeOpcion($o['opcion']));
                    return $s && mb_strtoupper(trim((string) $s->size)) === mb_strtoupper($faltan[0]);
                }));
                if (! $ops) {   // ya no hay nada de esa talla: se quita y sigue
                    $this->f->poner('tallas', array_values(array_filter((array) $this->f->dato('tallas', []), fn ($t) => mb_strtoupper($t) !== mb_strtoupper($faltan[0]))));
                    $this->dgDespuesDeElegir('');
                    return;
                }
            }
            $this->dgListaDeOpciones(trim($antes . '¿Y de la talla *' . $this->bonita($faltan[0]) . '*, cuál desea? 😊'), $ops);
            return;
        }

        // Ya preguntó el envío a su municipio y se le contestó: a los datos.
        if ($this->f->dato('envio_dicho') && $this->f->dato('municipio') && $this->f->dato('departamento')) {
            $this->dgPedirDatos($antes);
            return;
        }
        // Ya había dicho de dónde es (San Miguel o con el departamento por
        // aclarar): se sigue desde ahí, sin volver a preguntar el municipio.
        if ($this->f->dato('municipio')) {
            if (trim($antes) !== '') $this->texto(trim($antes));
            if (! $this->f->dato('departamento') && $this->f->dato('deptos')) {
                $this->dgDecir('Hay un ' . $this->f->dato('municipio') . ' en varios departamentos. ¿Cuál es el suyo: ' . $this->unir((array) $this->f->dato('deptos', []), ' o ') . '?', 'depto');
                return;
            }
            $this->dgDespuesDelMunicipio();
            return;
        }

        $this->dgDecir($antes . '📦 Para cotizarle el costo del envío, ¿nos podría comentar de qué municipio nos escribe? 😊', 'municipio');
    }

    /** Las tallas que pidió y de las que todavía no eligió nada. */
    private function dgTallasSinElegir(): array
    {
        $elegidas = [];
        foreach ((array) $this->f->dato('carrito', []) as $c) {
            if ($s = ProductSize::with('product')->find($c['id'])) $elegidas[] = mb_strtoupper(trim((string) $s->size));
        }
        return array_values(array_filter((array) $this->f->dato('tallas', []), fn ($t) => ! in_array(mb_strtoupper($t), $elegidas, true)));
    }

    private function dgCantidadItem(string $texto): void
    {
        $cant = Entender::cantidad($texto) ?? (preg_match('/\b(\d{1,2})\b/u', $texto, $m) ? (int) $m[1] : null);
        $sin = $this->dgSinCantidad();
        if (! $cant || ! $sin) { $this->dgNoEntendi('cantidad_item', '¿Cuántos paquetes le enviamos?'); return; }
        if ($cant > (int) config('asistente.max_paquetes', 10)) { $this->pasarAWil("pide {$cant} paquetes"); return; }

        $this->dgPonerCantidad($sin['i'], $cant);
        $this->dgDespuesDeElegir('');
    }

    /** El último producto del pedido al que todavía no se le dijo cuántos. */
    private function dgSinCantidad(): ?array
    {
        $carrito = (array) $this->f->dato('carrito', []);
        for ($i = count($carrito) - 1; $i >= 0; $i--) {
            if (empty($carrito[$i]['dicha'])) {
                $s = ProductSize::with('product')->find($carrito[$i]['id']);
                return ['i' => $i, 'que' => $s ? trim((string) $s->product->name) . ' talla ' . trim((string) $s->size) : 'ese producto'];
            }
        }
        return null;
    }

    private function dgPonerCantidad(int $i, int $cant): void
    {
        $carrito = (array) $this->f->dato('carrito', []);
        if (! isset($carrito[$i])) return;
        $carrito[$i]['cant'] = $cant;
        $carrito[$i]['dicha'] = true;
        $this->f->poner('carrito', $carrito);
    }

    /** Reenvía solo las fotos de lo que pidió ("calzoncito"), numeradas de nuevo. */
    /**
     * Las tallas pedidas en las que no queda nada de lo que dijo ("cinta"):
     * "En talla *M* no tenemos de cinta 😔, solo de calzoncito." Vacío si en
     * todas hay.
     */
    private function dgTallasSinEseTipo(array $ops, array $sirven, string $que): string
    {
        $talla = function ($o) {
            $s = ProductSize::with('product')->find($this->dgIdDeOpcion($o['opcion']));
            return $s ? mb_strtoupper(trim((string) $s->size)) : '';
        };
        $porTalla = [];
        foreach ($ops as $o) if (($t = $talla($o)) !== '') $porTalla[$t][] = $o;
        $conAlgo = array_unique(array_filter(array_map($talla, $sirven)));

        $lineas = [];
        foreach ($porTalla as $t => $suyas) {
            if (in_array($t, $conAlgo, true)) continue;
            $tipos = array_values(array_unique(array_map(fn ($o) => mb_strtolower($o['tipo']), $suyas)));
            $solo = (str_starts_with($que, 'de cinta') || str_starts_with($que, 'de calzoncito')) && count($tipos) === 1
                ? ', solo de ' . $tipos[0] : '';
            $lineas[] = 'En talla *' . $this->bonita($t) . '* en este momento no tenemos ' . $que . ' 😔' . ($solo ? $solo . '.' : '');
        }
        return implode("\n", $lineas);
    }

    private function dgReenviar(array $sirven, string $antes = ''): void
    {
        $ids = [];
        foreach ($sirven as $o) if ($id = $this->dgIdDeOpcion($o['opcion'])) $ids[] = $id;

        $enviadas = [];
        foreach ($ids as $id) {
            $s = ProductSize::with('product')->find($id);
            if (! $s) continue;
            $nro = count($enviadas) + 1;
            $this->dgTarjeta($s, $nro, $antes);
            $antes = '';
            $enviadas[] = ['opcion' => $nro, 'id' => (string) $s->id];
        }
        $this->f->poner('fotos_enviadas', $enviadas);

        $this->dgPreguntarDespuesDeFotos($this->guionOpcionesVistas());
    }

    private function dgIdDeOpcion(int $nro): ?string
    {
        foreach ((array) $this->f->dato('fotos_enviadas', []) as $e) {
            if ((int) $e['opcion'] === $nro) return (string) $e['id'];
        }
        return null;
    }

    // ════════════════════════════════════════════════════════════════════════
    // 3 · Municipio y envío
    // ════════════════════════════════════════════════════════════════════════

    private function dgMunicipio(string $texto): void
    {
        $f = $this->f;
        $m = Municipios::buscarEn($texto) ?: Municipios::aproximado($texto);

        if (! $m) {
            if ($this->dgReiterarCobertura($texto, 'municipio')) return;
            // En vez del municipio pregunta por una talla ("y la M a qué
            // precio"): se sigue con la talla.
            if ($this->dgTallas($texto) || Entender::peso($texto)) { $this->dgTalla($texto, ''); return; }
            if ($this->dgSoloDepartamento($texto, 'municipio')) return;
            if ($this->dgEsperarMunicipio($texto)) return;
            if ((Entender::esCortesia($texto) || Entender::siNo($texto) === true) && ! $f->dato('muni_repetido')) {
                $f->poner('muni_repetido', true);
                $this->dgDecir('Para cotizarle el costo del envío, ¿de qué municipio nos escribe? 😊', 'municipio');
                return;
            }
            $this->dgNoEntendi('municipio', 'No encontré ese municipio 🙏 ¿Me lo escribe de nuevo? Por ejemplo: *Soyapango*, *Santa Tecla*');
            return;
        }

        $this->ponerMunicipio($m);
        if (! $f->dato('departamento')) {
            $this->dgDecir('Hay un ' . $f->dato('municipio') . ' en varios departamentos. ¿Cuál es el suyo: ' . $this->unir((array) $f->dato('deptos', []), ' o ') . '?', 'depto');
            return;
        }
        $this->dgDespuesDelMunicipio();
    }

    /**
     * Contestó solo el departamento ("La paz"): se le pregunta de qué municipio,
     * con el nombre de antes del reordenamiento (es el que usa Express).
     * Antes se quedaba callado esperando el mensaje siguiente.
     */
    private function dgSoloDepartamento(string $texto, string $paso): bool
    {
        $d = Municipios::soloDepartamento($texto);
        if (! $d) return false;
        $ej = array_slice(Municipios::deDepartamento($d), 0, 3);
        $this->dgDecir('¿De qué municipio de *' . $d . '* nos escribe? 😊'
            . ($ej ? ' Por ejemplo: ' . implode(', ', $ej) . '.' : ''), $paso);
        return true;
    }

    /**
     * Ya se le dijo la cobertura y en vez del municipio pregunta otra vez por
     * el envío ("¿cuenta con envío?", "¿hacen envíos?"): no se le repite el
     * mismo mensaje; se le contesta corto que sí y se le pide el municipio.
     * Una sola vez: si vuelve a preguntar, te lo pasa.
     */
    private function dgReiterarCobertura(string $texto, string $paso): bool
    {
        $n = Entender::normalizar($texto);
        if (! preg_match('/\benvios?\b|\bentregan\b|\bdomicilio\b|\bmandan\b/', $n)) return false;
        if (preg_match('/\b(gratis|gratuit)/', $n)) return false;   // eso lo decidís vos (arriba)
        if ($this->f->dato('cobertura_reiterada')) return false;
        $this->f->poner('cobertura_reiterada', true);
        $this->dgDecir('¡Sí, claro! 😊 Enviamos a todo El Salvador 🚚 Para cotizarle el costo del envío, ¿de qué municipio nos escribe?', $paso);
        return true;
    }

    /**
     * Le preguntamos el municipio y contestó algo corto que no es un
     * municipio: "El Salvador", "a todo el país", "calzoncitos", "de
     * calzoncito". Casi siempre el municipio viene en el mensaje siguiente
     * ("San Salvador"). No se le contesta ni se pasa: se espera.
     * Una sola vez; si vuelve a pasar, sigue lo de siempre.
     */
    private function dgEsperarMunicipio(string $texto): bool
    {
        $n = Entender::normalizar($texto);
        if ($n === '' || str_contains($texto, '?')) return false;
        if (count(preg_split('/\s+/', $n)) > 5) return false;
        if (preg_match('/\b(no|cuanto|precio|donde|como|cuando|que)\b/', $n)) return false;
        if ($this->f->dato('muni_esperado')) return false;
        $this->f->poner('muni_esperado', true);
        return true;
    }

    /** Contestó de dónde escribe, después de preguntar el envío: se guarda y se sigue donde iba. */
    private function dgMuniEnvio(string $texto): void
    {
        $f = $this->f;
        $volver = (string) ($f->dato('volver_a') ?: 'talla');
        $m = Municipios::buscarEn($texto) ?: Municipios::aproximado($texto);

        // "El Salvador, departamento Cuscatlán" (7240 2095): solo dijo el
        // departamento. Fuera de San Miguel el envío cuesta lo mismo en todo
        // el departamento: se le da la leyenda (antes se quedaba sin respuesta).
        $deptoOk = false;
        if (! $m) {
            $nT = Municipios::normalizar($texto);
            foreach (Municipios::departamentos() as $d) {
                $nd = trim(preg_replace('/\s+/u', ' ', preg_replace('/\b(de|del|el|la)\b/u', ' ', Municipios::normalizar($d))));
                if ($nd === '' || str_contains($nd, 'san miguel')) continue;
                if (preg_match('/\b' . preg_quote($nd, '/') . '\b/u', $nT)) { $deptoOk = true; $f->poner('depto_envio', $d); break; }
            }
        }

        if (! $deptoOk && (! $m || ! $this->ponerMunicipio($m))) {
            if (! $m && $this->dgReiterarCobertura($texto, 'muni_envio')) return;
            if (! $m && ($this->dgTallas($texto) || Entender::peso($texto))) {
                $f->quitar('volver_a', 'pend_texto');
                $this->dgTalla($texto, '');
                return;
            }
            // "¿Tiene tallas?", "para niño de un mes": todavía está en la talla.
            if (! $m && ($this->dgEdadEnMeses(Entender::normalizar($texto)) !== null || preg_match('/\b(tallas?|tllas?|peso|pesa|libras?|kilos?)\b/', Entender::normalizar($texto)))) {
                $f->quitar('volver_a', 'pend_texto');
                $f->poner('dpaso', 'talla');
                $this->dgTalla($texto, '');
                return;
            }
            if (! $m && $this->dgSoloDepartamento($texto, 'muni_envio')) return;
            if (! $m && $this->dgEsperarMunicipio($texto)) return;
            // En vez del municipio dijo la talla o el peso: se sigue con eso.
            if ($volver === 'talla' && ($this->dgTallas($texto) || Entender::peso($texto))) {
                $f->quitar('volver_a', 'pend_texto');
                $this->dgTalla($texto, '');
                return;
            }
            $this->dgNoEntendi('muni_envio', 'No encontré ese municipio 🙏 ¿Me lo escribe de nuevo? Por ejemplo: *Soyapango*, *Santa Tecla*');
            return;
        }

        if ($this->entregaPropia()) {
            $f->quitar('volver_a', 'pend_texto');
            $this->dgDecir('¿De qué colonia nos escribe, para confirmarle el costo del envío? 🚚', 'colonia');
            return;
        }

        $f->poner('envio', (float) \App\Models\Setting::envio());
        $f->poner('envio_dicho', true);
        $pend = (string) $f->dato('pend_texto', '');
        $f->quitar('volver_a', 'pend_texto');
        $f->poner('dpaso', $volver);

        // Había preguntado cuánto sería con el envío: ahora sí, el total.
        // Sin haber elegido, solo la leyenda: "hasta donde da el precio del envío"
        // (antes salía el total de cada opción con el envío sumado).
        if ($f->dato('pend_total')) {
            $f->quitar('pend_total');
            if ((array) $f->dato('carrito', []) && $this->dgTotal($volver, '¡Gracias! 😊 ')) return;
        }

        // Ya dijo de dónde es: la leyenda del envío, y se espera lo que conteste.
        $leyenda = '';
        foreach ((array) config('asistente.respuestas', []) as $r) {
            if (str_contains((string) ($r['texto'] ?? ''), '{envio}')) { $leyenda = $this->rellenar((string) $r['texto']); break; }
        }
        if ($leyenda === '') $leyenda = '🚚 Envío: $' . number_format((float) $f->dato('envio'), 2) . ', hasta su casa o lugar de trabajo.';
        // Con su cierre, salvo que enseguida vayan las fotos de la talla que pidió.
        $vanFotos = $volver === 'talla' && ($this->dgTallas($pend) || Entender::peso($pend));
        $this->dgDecir($vanFotos ? $leyenda : $this->dgLeyendaConCierre($leyenda), $volver);

        // Vino de un "este quiero" sin decir cuál: ya tiene el envío; lo demás
        // (cuál opción, datos y la orden) lo hacés vos.
        // Había preguntado para cuándo le llega: con el municipio ya sabido, la
        // fecha se la das vos.
        if (($fechaMotivo = (string) $f->dato('fecha_a_wil', '')) !== '') {
            $f->quitar('fecha_a_wil', 'vago_a_wil');
            $this->pasarAWil($fechaMotivo . ' — ya se le dio el envío; falta decirle la fecha', false);
            return;
        }
        if ($f->dato('vago_a_wil')) {
            $f->quitar('vago_a_wil');
            $this->pasarAWil('quiere comprar: ya se le dio el envío; falta saber cuál opción y hacer la orden', false);
            return;
        }

        // Si en el mismo mensaje del envío había pedido una talla, sus fotos.
        if ($volver === 'talla' && ($this->dgTallas($pend) || Entender::peso($pend))) $this->dgTalla($pend, '');
    }

    private function dgDepto(string $texto): void
    {
        foreach ((array) $this->f->dato('deptos', []) as $d) {
            if (str_contains(Municipios::normalizar($texto), Municipios::normalizar($d))) {
                $this->ponerDepartamento($d);
                $this->dgDespuesDelMunicipio();
                return;
            }
        }
        $this->dgNoEntendi('depto', '¿De qué departamento: ' . $this->unir((array) $this->f->dato('deptos', []), ' o ') . '?');
    }

    private function dgDespuesDelMunicipio(): void
    {
        if ($this->entregaPropia()) {
            $this->dgDecir('¿De qué colonia nos escribe, para confirmarle el costo del envío? 🚚', 'colonia');
            return;
        }

        $envio = (float) \App\Models\Setting::envio();
        $this->f->poner('envio', $envio);

        // Tu leyenda del envío, la de config/asistente.php ("¡El envío más
        // barato del mercado!…"), con el monto de Configuración.
        $leyenda = '';
        foreach ((array) config('asistente.respuestas', []) as $r) {
            if (str_contains((string) ($r['texto'] ?? ''), '{envio}')) { $leyenda = $this->rellenar((string) $r['texto']); break; }
        }
        if ($leyenda === '') $leyenda = '🚚 Envío: $' . number_format($envio, 2) . ', hasta su casa o lugar de trabajo.';

        $this->dgDecir($leyenda . "\n\n¿Le parece bien? 😊", 'envio');
    }

    private function dgColonia(string $texto): void
    {
        if (mb_strlen(trim($texto)) < 3 || Entender::esCortesia($texto)) return;
        $this->f->poner('colonia', mb_substr(trim($texto), 0, 200));
        $this->despedidaWil = trim((string) config('asistente.entrega_propia.cierre'));
        $this->pasarAWil('envío en ' . $this->f->dato('municipio') . ': ' . mb_substr(trim($texto), 0, 120));
    }

    private function dgEnvio(string $texto): void
    {
        $si = Entender::siNo($texto);

        if ($si === false) {
            // NO → no hacer nada. Se apaga en este chat, sin decirle nada.
            $this->pasarAWil('no aceptó el envío', false);
            return;
        }

        if ($si === true) {
            $this->dgPedirDatos('¡Excelente! 😊 ');
            return;
        }

        $this->dgNoEntendi('envio', '¿Le parece bien el envío? 😊');
    }

    // ════════════════════════════════════════════════════════════════════════
    // 4 · Cantidad, nombre y dirección → la orden
    // ════════════════════════════════════════════════════════════════════════

    private function dgPedirDatos(string $antes): void
    {
        $f = $this->f;

        // Cliente conocido: se le confirman los datos de la vez pasada en vez
        // de pedírselos todos ("¿Se lo enviamos a nombre de…, en…?").
        $c = (array) $f->dato('conocido', []);
        if ($c && ! $f->dato('nombre') && ! $f->dato('direccion') && ! $f->dato('conocido_respondido')) {
            $donde = trim($c['direccion'] . ($c['municipio'] && ! str_contains(Entender::normalizar($c['direccion']), Entender::normalizar($c['municipio'])) ? ', ' . $c['municipio'] : ''));
            $conf = 'se lo enviamos a nombre de *' . $c['nombre'] . '*, en *' . $donde . '*';
            $msg = ($sin = $this->dgSinCantidad())
                ? '¿Cuántos paquetes le enviamos? Y ' . $conf . ', ¿verdad? 😊'
                : '¿' . mb_strtoupper(mb_substr($conf, 0, 1)) . mb_substr($conf, 1) . '? 😊';
            $this->dgDecir($antes . $msg, 'datos_conf');
            return;
        }

        $falta = [];
        if ($sin = $this->dgSinCantidad()) $falta[] = '• ¿Cuántos paquetes' . (count((array) $f->dato('carrito', [])) > 1 ? ' de *' . $sin['que'] . '*' : '') . ' le enviamos?';
        if (! $f->dato('nombre'))         $falta[] = '• Nombre completo';
        if (! $f->dato('direccion'))      $falta[] = '• Dirección exacta (colonia, calle o pasaje, número de casa y un punto de referencia)';

        if (! $falta) { $this->dgDespuesDeDatos(); return; }

        // Solo falta cuántos: la pregunta sola, sin lista.
        if (count($falta) === 1 && $this->dgSinCantidad()) {
            $this->dgDecir($antes . '¿Cuántos paquetes le enviamos? 😊', 'datos');
            return;
        }

        $this->dgDecir($antes . "Para enviarlo me regala por favor:\n\n" . implode("\n", $falta), 'datos');
    }

    private function dgDatos(string $texto): void
    {
        $f = $this->f;
        $leyo = false;

        // Cuántos: "2", "2 paquetes", o un número al principio ("2, Ana Pérez…").
        $cant = Entender::cantidad($texto) ?? (preg_match('/^\s*(\d{1,2})\b/u', $texto, $m) ? (int) $m[1] : null);
        if ($cant && ($sin = $this->dgSinCantidad())) {
            if ($cant > (int) config('asistente.max_paquetes', 10)) { $this->pasarAWil("pide {$cant} paquetes"); return; }
            $this->dgPonerCantidad($sin['i'], $cant);
            $leyo = true;
        }

        // Nombre y dirección: "Ana Pérez, Col. Escalón pasaje 2 casa 5" o en renglones.
        $sinNumero = trim(preg_replace('/^\s*\d{1,2}\s*(paquetes?)?\s*[,.\-]?\s*/u', '', $texto));
        foreach (preg_split('/\n+/', $sinNumero) as $renglon) {
            $partes = array_map('trim', explode(',', $renglon, 2));
            $nom = Entender::pareceNombre($partes[0]);
            // "Quiero", "Sí", "Gracias", "2 paquetes"… no son nombres.
            if ($nom && preg_match('/\b(quiero|quisiera|deme|mandeme|envieme|si|no|ok|gracias|hola|buenas|buenos|dias|tardes|noches|paquetes?|bolsas?|talla|calzoncitos?|cinta|panales|pampers?|por favor|porfa|listo|bueno|claro|perfecto|seria|son|es|para|el|la|los)\b/', Entender::normalizar($nom))
                && count(preg_split('/\s+/', trim($nom))) < 2) $nom = null;
            if ($nom && preg_match('/^(quiero|quisiera|deme|mandeme|envieme|gracias|hola|buenas|buenos|si |ok )/', Entender::normalizar($nom))) $nom = null;
            if (! $f->dato('nombre') && $nom) {
                $f->poner('nombre', $nom);
                $leyo = true;
                if (count($partes) === 2 && ! $f->dato('direccion') && Entender::pareceDireccion($partes[1])) {
                    $f->poner('direccion', $partes[1]);
                }
            } elseif (! $f->dato('direccion') && Entender::pareceDireccion($renglon)) {
                $f->poner('direccion', trim($renglon));
                $leyo = true;
            }
        }

        // Si las reglas no alcanzaron, la IA solo para separar nombre y dirección.
        if (! $f->dato('nombre') || ! $f->dato('direccion')) {
            try {
                $r = Vendedora::leer([
                    'catalogo' => [], 'datos' => [], 'tallas' => [], 'estado' => ['ultima_pregunta' => 'Nombre completo y dirección exacta'],
                    'charla' => [], 'nuevo' => $texto, 'ejemplos' => [], 'permitidos' => [],
                ]);
                if ($r) {
                    if (! $f->dato('nombre') && $r['nombre'])       { $f->poner('nombre', $r['nombre']); $leyo = true; }
                    if (! $f->dato('direccion') && $r['direccion']) { $f->poner('direccion', $r['direccion']); $leyo = true; }
                }
            } catch (\Throwable $e) {
            }
        }

        if (! $leyo) {
            if (Entender::esCortesia($texto)) return;
            $this->dgNoEntendi('datos', "Para enviarlo me regala por favor su nombre completo y la dirección exacta 🙏");
            return;
        }

        // La dirección nueva dice otro municipio (lo manda a otra casa): ese
        // manda, pero solo si el municipio que había era el de la vez pasada
        // (no el que dijo hoy) y no es el nombre de un barrio o colonia
        // ("Barrio Las Flores" no es el municipio Las Flores).
        if (($dir = (string) $f->dato('direccion')) !== '' && ($m = Municipios::buscarEn($dir))
            && Municipios::normalizar($m) !== Municipios::normalizar((string) $f->dato('municipio'))
            && (! $f->dato('municipio') || ($f->dato('conocido.municipio')
                && Municipios::normalizar((string) $f->dato('municipio')) === Municipios::normalizar((string) $f->dato('conocido.municipio'))))
            && ! preg_match('/\b(barrio|bo|colonia|col|residencial|res|reparto|urbanizacion|urb|lotificacion|lot|canton|caserio|comunidad|calle|pasaje|pje|avenida|av|hacienda|finca)\.?\s+(de\s+|la\s+|las\s+|el\s+|los\s+)*' . preg_quote(Municipios::normalizar($m), '/') . '\b/', Municipios::normalizar($dir))) {
            $this->ponerMunicipio($m);
            if ($this->entregaPropia()) {
                $this->dgDecir('¿De qué colonia es, para confirmarle el costo del envío? 🚚', 'colonia');
                return;
            }
            if (! $f->dato('departamento') && $f->dato('deptos')) {
                $this->pasarAWil('dirección nueva: falta aclarar el departamento de ' . $m, false);
                return;
            }
        }

        $this->dgPedirDatos('');
    }

    private function dgDespuesDeDatos(): void
    {
        $f = $this->f;

        if (! $f->dato('telefono')) {
            if ($this->conv->esExtranjero()) {
                $this->dgDecir('¿A qué número de El Salvador le llamamos a quien recibe, para coordinar la entrega? 📞', 'telefono');
                return;
            }
            $f->poner('telefono', $this->conv->telefonoLegible());
        }

        $nombre = trim(strtok((string) $f->dato('nombre'), ' ') ?: '');
        $this->f->poner('orden_mostrada', true);
        $this->f->poner('dpaso', 'orden');
        $this->f->paso = 'diagrama · orden';

        $entrega = $this->entregaPropia() ? '' : $this->dgTextoEntrega();
        $this->texto('¡Gracias' . ($nombre !== '' ? ', ' . $nombre : '') . "! 😊\n\n" . $this->textoOrden()
            . ($entrega !== '' ? "\n\n" . $entrega : '')
            . "\n\n¿Toda la información es correcta? Así evitamos errores 🙏");
    }

    private function dgTelefono(string $texto): void
    {
        $tel = Entender::telefonoSV($texto);
        if (! $tel) { $this->dgNoEntendi('telefono', '¿A qué número de El Salvador le llamamos? (8 dígitos) 📞'); return; }
        $this->f->poner('telefono', $tel);
        $this->dgDespuesDeDatos();
    }

    private function dgOrden(string $texto, ?string $boton): void
    {
        if ($boton === 'conf:si' || ($boton === null && Entender::siNo($texto) === true)) {
            $this->f->poner('confirmado', true);
            $this->terminar();
            return;
        }

        if ($boton === 'conf:corregir' || Entender::siNo($texto) === false || preg_match('/\b(corregir|cambiar|esta mal|no es|equivocad)/', Entender::normalizar($texto))) {
            $this->despedidaWil = 'Con gusto 😊 En un momento le ayudamos a corregirlo.';
            $this->pasarAWil('quiere corregir la orden');
            return;
        }

        // Corrige el municipio ("San José la Fuente, La Unión") o la dirección
        // después de ver la orden: se cambia y se le vuelve a mostrar.
        if (($m = Municipios::buscarEn($texto)) && $this->ponerMunicipio($m)) {
            if ($this->entregaPropia()) {
                $this->dgDecir('¿De qué colonia es, para confirmarle el costo del envío? 🚚', 'colonia');
                return;
            }
            if (! $this->f->dato('departamento') && $this->f->dato('deptos')) {
                $this->dgDecir('Hay un ' . $this->f->dato('municipio') . ' en varios departamentos. ¿Cuál es el suyo: ' . $this->unir((array) $this->f->dato('deptos', []), ' o ') . '?', 'depto');
                return;
            }
            // Si además mandó una dirección más completa, también.
            if (mb_strlen(trim($texto)) > mb_strlen($m) + 12 && Entender::pareceDireccion($texto)) $this->f->poner('direccion', trim($texto));
            $this->f->poner('envio', (float) \App\Models\Setting::envio());
            $this->dgDespuesDeDatos();
            return;
        }
        if (Entender::pareceDireccion($texto) && mb_strlen(trim($texto)) >= 15) {
            $this->f->poner('direccion', trim($texto));
            $this->dgDespuesDeDatos();
            return;
        }

        if (Entender::esCortesia($texto)) return;
        $this->dgNoEntendi('orden', '¿Toda la información de la orden es correcta? 🙏');
    }
}
