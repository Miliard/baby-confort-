<?php

namespace App\Services\Asistente;

use App\Models\AsistenteFicha;
use App\Models\ProductSize;
use App\Models\WaConversacion;
use App\Models\WaMensaje;
use App\Services\Etiquetado;
use App\Services\Municipios;
use App\Services\WhatsappApi;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * El asistente de ventas por WhatsApp.
 *
 * Sigue el flujograma: talla o peso → tipo → opciones con precio → carrito →
 * municipio y envío → total → datos → confirmación. Con cada mensaje llena la
 * ficha con todo lo que entienda y pregunta solo lo que falta.
 *
 * Reglas que no se rompen:
 *  · Precios, envío, unidades y existencias salen del catálogo y de las
 *    tablas. Nunca de la IA (acá no hay IA).
 *  · La misma pregunta, como mucho dos veces. A la segunda que no entiende,
 *    le pasa el chat a Wil.
 *  · Si Wil escribe en el chat, se apaga ahí al instante.
 *  · Lo que no es de su trabajo (quejas, salud, rebajas…) va directo a Wil.
 */
class Asistente
{
    use GuionEnsayado;
    use GuionDiagrama;

    /**
     * Mientras el asistente manda mensajes. El etiquetado automático lo mira
     * para no reaccionar a lo que dice el asistente como si lo hubiera dicho
     * Wil (un "Total a pagar" a mitad del pedido lo mandaría a Pedidos).
     */
    public static bool $hablando = false;

    private WaConversacion $conv;
    private AsistenteFicha $f;

    /** Si durante la lectura aparece un motivo para pasárselo a Wil. */
    private ?string $paraWil = null;

    /** El id del botón que tocó, por mensaje. */
    private array $botones = [];

    /** Avisos que van antes de la pregunta del paso ("Disculpe, no le entendí"). */
    private array $avisos = [];

    /** Lo que se le dice al cliente al pasarle el chat a Wil, si no es el de siempre. */
    private ?string $despedidaWil = null;

    /** ¿El municipio es de los que entrega Wil (San Miguel)? */
    private function entregaPropia(): bool
    {
        $mun = Municipios::normalizar((string) $this->f->dato('municipio'));
        if ($mun === '') return false;

        foreach ((array) config('asistente.entrega_propia.municipios', []) as $m) {
            if (Municipios::normalizar($m) === $mun) return true;
        }

        return false;
    }

    /** Si hubo algo que contestar (una reacción o un "gracias" no cuentan). */
    private bool $leyoAlgo = false;

    private function __construct(WaConversacion $conv, AsistenteFicha $f)
    {
        $this->conv = $conv;
        $this->f = $f;
    }

    // ════════════════════════════════════════════════════════════════════════
    // ¿A quién le contesta?
    // ════════════════════════════════════════════════════════════════════════

    /**
     * El botón general del panel (🤖 Asistente encendido / apagado).
     * true o false si se tocó; null si nunca se tocó (manda la configuración).
     */
    public static function interruptor(): ?bool
    {
        try {
            $v = \App\Models\Setting::get('asistente_encendido');
        } catch (\Throwable $e) {
            return null;
        }
        return $v === null ? null : ((string) $v === '1');
    }

    /** ¿Lo encendiste a mano en este chat? */
    public static function encendidoAMano(WaConversacion $conv): bool
    {
        try {
            return (bool) AsistenteFicha::where('conversacion_id', $conv->id)->value('a_mano');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** ¿Está atendiendo a los clientes ahora? (lo que muestra el botón) */
    public static function encendidoGeneral(): bool
    {
        if (! config('asistente.activo')) return false;
        return static::interruptor() ?? (bool) config('asistente.para_todos', false);
    }

    /**
     * Se apagó con el botón: los chats que tenía a mitad de pedido (de las
     * últimas 24 horas) quedan para el equipo, en "🤖 Revisar".
     */
    public static function apagarTodo(): int
    {
        $n = 0;
        try {
            $rev = \App\Models\WaEtiqueta::porRol('asistente');
            $q = AsistenteFicha::where('estado', 'activo')->where('updated_at', '>=', now()->subDay());
            if (\Illuminate\Support\Facades\Schema::hasColumn('asistente_fichas', 'a_mano')) $q->where('a_mano', false);   // los encendidos a mano siguen
            $fichas = $q->get();
            foreach ($fichas as $f) {
                $f->estado = 'wil';
                $f->motivo = 'apagaste el asistente a mitad del pedido';
                $f->save();
                if ($rev && ($conv = WaConversacion::find($f->conversacion_id))) {
                    $conv->etiquetas()->syncWithoutDetaching([$rev->id]);
                }
                $n++;
            }
        } catch (\Throwable $e) {
            Log::warning('Apagando el asistente: ' . $e->getMessage());
        }
        return $n;
    }

    public static function numeroPermitido(WaConversacion $conv): bool
    {
        if (! config('asistente.activo')) return false;

        // El botón general del panel manda: apagado = nadie, encendido = todos.
        // Salvo los chats donde lo encendiste a mano: esos, siempre.
        $sw = static::interruptor();
        if ($sw === false) return static::encendidoAMano($conv);
        if ($sw === true) return true;

        $lista = (array) config('asistente.solo_numeros', []);

        if ($lista) {
            return in_array(WaConversacion::telefonoCorto((string) $conv->wa_id), $lista, true)
                || static::encendidoAMano($conv);
        }

        return (bool) config('asistente.para_todos', false) || static::encendidoAMano($conv);
    }

    /** ¿Está en modo prueba? (lista de números y todavía no para todos) */
    public static function enPrueba(): bool
    {
        if (static::interruptor() === true) return false;
        return (bool) config('asistente.solo_numeros') && ! config('asistente.para_todos');
    }

    /**
     * ¿El asistente se hace cargo de este chat? Lo pregunta el etiquetado
     * automático antes de mandar a Pedidos a alguien que dijo "quiero": si lo
     * atiende el asistente, lo manda él al cerrar el pedido.
     */
    public static function loTiene(?WaConversacion $conv): bool
    {
        try {
            if (! $conv || ! static::numeroPermitido($conv) || ! AsistenteFicha::hayTabla()) return false;

            $f = AsistenteFicha::de($conv);
            if ($f && $f->activa()) return true;

            // Sin mirar la ventana: el cliente está escribiendo justo ahora, y
            // la hora de su último mensaje todavía no se actualizó.
            return static::porQueNoEmpieza($conv, $f, false) === null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** null si puede arrancar; si no, por qué no. */
    public static function porQueNoEmpieza(WaConversacion $conv, ?AsistenteFicha $f, bool $mirarVentana = true): ?string
    {
        // Te lo había pasado (o estaba apagado), pero después le mandaste el
        // aviso de "ya llegó" (a mano o con la plantilla): el asistente vuelve
        // a atender lo que conteste.
        if ($f && in_array($f->estado, ['wil', 'apagado'], true) && static::avisoDespuesDe($conv, $f->updated_at)) {
            // sigue: el turno lo arranca de cero
        } elseif ($f && in_array($f->estado, ['wil', 'apagado'], true)) {
            return 'está apagado en este chat';
        }

        // Contactos a los que les pusiste nombre en el panel: son de San Miguel
        // y los atendés vos. Salvo que enciendas el asistente a mano en ese chat.
        if (trim((string) ($conv->alias ?? '')) !== '' && ! ($f && $f->a_mano)) {
            return 'tiene nombre puesto (lo atendés vos)';
        }

        // Ya compró antes (Wil): lo atienden ustedes. El asistente le contestaba
        // mal y, como el chat quedaba "leído", no lo veían en Sin leer.
        if (static::yaCompro($conv)) return 'ya compró antes (lo atienden ustedes)';

        if ($f && $f->estado === 'terminado' && $f->updated_at && $f->updated_at->gt(now()->subDay())) {
            return 'acaba de cerrar un pedido';
        }

        try {
            // "Entregada" ya no frena: ese pedido está cerrado, y si vuelve a
            // escribir suele ser para pedir otra vez ("de los mismos", caso 4).
            if ($conv->etiquetas()->whereIn('rol', ['pedido', 'procesada', 'sin_cobro'])->exists()) {
                return 'tiene un pedido abierto';
            }
        } catch (\Throwable $e) {
            // Sin etiquetas no hay pedido abierto que cuidar.
        }

        $desde = now()->subHours((int) config('asistente.silencio_si_wil_horas', 12));
        if ($f && $f->desde && $f->desde->gt($desde)) $desde = $f->desde;

        // Lo que escribiste a mano en ese rato, sin contar el aviso de "ya llegó".
        $wilEscribio = WaMensaje::where('conversacion_id', $conv->id)
            ->where('direccion', 'saliente')
            ->where('automatico', false)
            ->where('created_at', '>=', $desde)
            ->get(['id', 'texto'])
            ->contains(fn ($m) => ! static::esAviso((string) $m->texto));

        if ($wilEscribio) return 'Wil está atendiendo';

        if ($mirarVentana && ! $conv->ventanaAbierta()) return 'la ventana de 24 horas está cerrada';

        return null;
    }

    /**
     * ¿Es de otro producto? Por el mensaje ("termo", "pacha", "toallitas",
     * "kit", "parches") o porque vino de un anuncio que no habla de pañales.
     */
    public static function esOtroProducto(WaConversacion $conv, string $texto): bool
    {
        $n = Entender::normalizar($texto);
        $panal = '/\b(panal\w*|pamper\w*|calzoncito\w*|talla|tallas|cinta|libras|kilos|bebe|bb|nino|nina|anos|meses)\b/';
        if (preg_match('/\b(termos?|termito|pachas?|biberon\w*|toallitas?|toallas humedas|kits?|parches?|zancudos?|repelente|chupon\w*|mamila\w*)\b/', $n)
            && ! preg_match($panal, $n)) {
            return true;
        }
        try {
            $anuncio = Entender::normalizar((string) \Illuminate\Support\Facades\Cache::get('anuncio:' . $conv->id, ''));
            if ($anuncio !== '' && ! preg_match('/\b(panal\w*|pamper\w*|calzoncito\w*|talla\w*|aiwibi|comfy)\b/', $anuncio)
                && preg_match('/\b(termos?|pachas?|biberon\w*|toallitas?|kits?|parches?)\b/', $anuncio)
                && ! preg_match($panal, $n)) {
                return true;
            }
        } catch (\Throwable $e) {
        }
        return false;
    }

    /**
     * ¿Ya compró alguna vez? Se le hizo orden de envío, se le mandó el "Tu
     * pedido" o la guía, o está en la libreta de clientes. (ASISTENTE_COMPRADORES=true
     * vuelve a atenderlos.)
     */
    public static function yaCompro(WaConversacion $conv): bool
    {
        if (filter_var(env('ASISTENTE_COMPRADORES', false), FILTER_VALIDATE_BOOLEAN)) return false;
        try {
            if ($conv->cliente()) return true;
            return WaMensaje::where('conversacion_id', $conv->id)->where('direccion', 'saliente')
                ->where(fn ($q) => $q->where('texto', 'like', '%Tu pedido:%')
                    ->orWhere('texto', 'like', '%va en camino%')
                    ->orWhere('texto', 'like', '%ORDEN DE ENV%')
                    ->orWhere('texto', 'like', '%Orden de Env%'))
                ->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** ¿Es el aviso de "ya llegó" que mandás a los de agotados? */
    public static function esAviso(string $texto): bool
    {
        $n = Entender::normalizar($texto);
        if ($n === '') return false;
        foreach ((array) config('asistente.aviso_frases', []) as $frase) {
            $frase = Entender::normalizar((string) $frase);
            if ($frase !== '' && str_contains($n, $frase)) return true;
        }
        return false;
    }

    /** ¿Le mandaste el aviso después de que la guía te pasó el chat? */
    private static function avisoDespuesDe(WaConversacion $conv, $cuando): bool
    {
        if (! $cuando) return false;
        $salientes = WaMensaje::where('conversacion_id', $conv->id)
            ->where('direccion', 'saliente')
            ->where('created_at', '>', $cuando)
            ->orderBy('id')
            ->get(['id', 'texto', 'automatico', 'created_at']);
        $aviso = $salientes->filter(fn ($m) => static::esAviso((string) $m->texto))->last();
        if (! $aviso) return false;
        // Un aviso viejo (más de 7 días) o que ya se atendió después (alguien del
        // equipo escribió, o ya se le hizo la orden) no vuelve a encender el
        // asistente.
        if ($aviso->created_at && $aviso->created_at->lt(now()->subDays(7))) return false;
        return ! $salientes->contains(fn ($m) => $m->id > $aviso->id
            && (! $m->automatico || preg_match('/orden de env|tu pedido|va en camino/iu', (string) $m->texto)));
    }

    // ════════════════════════════════════════════════════════════════════════
    // Entrada
    // ════════════════════════════════════════════════════════════════════════

    /**
     * Lo llama el webhook apenas guarda el mensaje del cliente. No contesta
     * acá: deja anotado que hay que contestar DESPUÉS de devolverle el 200 a
     * Meta. Devuelve true si el asistente se hace cargo.
     */
    public static function alLlegar(WaConversacion $conv, WaMensaje $m, ?string $idBoton = null): bool
    {
        if (! static::numeroPermitido($conv) || ! AsistenteFicha::hayTabla()) return false;

        $f = AsistenteFicha::de($conv);

        // Pregunta por otro producto (termos, pachas, toallitas, kit, parches…)
        // o viene de un anuncio que no es de pañales: no es para el asistente
        // de pañales. Antes a "¿qué precio tienen los termos?" le contestaba
        // "el precio depende de la talla".
        if (static::esOtroProducto($conv, (string) $m->texto)) return false;

        // Con nombre puesto (San Miguel): lo atendés vos, aunque estuviera a medias.
        if (trim((string) ($conv->alias ?? '')) !== '' && ! ($f && $f->a_mano)) return false;

        // Te lo pasó porque no entendió ("Presio", "En la marca"), pero ahora dice
        // la talla o el peso y nadie del equipo escribió desde entonces: lo
        // retoma donde iba. Antes "23 libras tiene mi niño" se quedaba sin respuesta.
        try {
            if ($f && $f->estado === 'wil' && str_starts_with((string) $f->motivo, 'no entendió')
                && $f->updated_at && $f->updated_at->gt(now()->subHours(2))
                && (Entender::tallas((string) $m->texto) || Entender::peso((string) $m->texto))
                && ! WaMensaje::where('conversacion_id', $conv->id)->where('direccion', 'saliente')
                    ->where('automatico', false)->where('created_at', '>', $f->updated_at)->exists()) {
                $f->estado = 'activo';
                $f->motivo = null;
                $f->save();
                $rev = \App\Models\WaEtiqueta::porRol('asistente');
                if ($rev) $conv->etiquetas()->detach($rev->id);
            }
        } catch (\Throwable $e) {
        }

        if (! ($f && $f->activa()) && static::porQueNoEmpieza($conv, $f) !== null) return false;

        if ($idBoton) {
            Cache::put('asistente:boton:' . $m->id, $idBoton, now()->addHour());
        }

        $convId = $conv->id;
        $msgId  = $m->id;

        app()->terminating(function () use ($convId, $msgId) {
            static::trabajar($convId, $msgId);
        });

        return true;
    }

    /** Wil escribió en el chat (desde el panel o desde el teléfono): se apaga. */
    public static function wilEscribio(?WaConversacion $conv): void
    {
        if (! $conv || static::$hablando || ! AsistenteFicha::hayTabla()) return;

        try {
            AsistenteFicha::where('conversacion_id', $conv->id)
                ->whereIn('estado', ['activo', 'listo'])
                ->update(['estado' => 'apagado', 'motivo' => 'escribiste en el chat', 'updated_at' => now()]);
        } catch (\Throwable $e) {
            Log::warning('Asistente al escribir Wil: ' . $e->getMessage());
        }

        // Alguien del equipo ya contestó: sale de "🤖 Revisar".
        try {
            $rev = \App\Models\WaEtiqueta::porRol('asistente');
            if ($rev) $conv->etiquetas()->detach($rev->id);
        } catch (\Throwable $e) {
        }
    }

    /** Corre después de responderle a Meta. */
    public static function trabajar(int $convId, int $msgId): void
    {
        @ignore_user_abort(true);
        @set_time_limit(360);

        try {
            // Si el cliente manda tres mensajes seguidos, se contestan juntos.
            $espera = (int) config('asistente.espera_segundos', 3);
            if ($espera > 0) sleep($espera);

            $hayOtro = fn () => WaMensaje::where('conversacion_id', $convId)
                ->where('direccion', 'entrante')
                ->where('id', '>', $msgId)
                ->exists();

            if ($hayOtro()) return;   // el más nuevo contesta por todos

            // Mensaje corto o a medias ("Hola", "Precio", "Talla", "Buenas tardes"):
            // casi siempre sigue escribiendo. Se le da un rato más antes de
            // mandarle las tarjetas, para no caerle encima mientras escribe.
            $extra = (int) config('asistente.espera_extra', 6);
            if ($extra > 0) {
                $m = WaMensaje::find($msgId);
                $t = Entender::normalizar((string) ($m->texto ?? ''));
                $palabras = $t === '' ? 0 : count(preg_split('/\s+/', $t));
                $corto = $m && $m->tipo === 'text' && $palabras <= 4
                    && ! Entender::peso((string) $m->texto)
                    && ! preg_match('/\?$/', trim((string) $m->texto));
                $talla = $m ? Entender::tallas((string) $m->texto) : [];
                // "Talla M" ya dice lo que quiere: sin espera extra. "Talla" a secas, sí.
                if ($corto && (! $talla || preg_match('/^(hola|buenas|buenos|buen|ola|precio|precios|info|informacion|talla|tallas)$/', $t))) {
                    sleep($extra);
                    if ($hayOtro()) return;
                }
            }

            $candado = Cache::lock('asistente:conv:' . $convId, 300);
            if (! $candado->get()) return;   // ya hay otro contestando: ese lo lee al terminar

            try {
                $conv = WaConversacion::find($convId);
                if (! $conv) return;

                static::$hablando = true;
                static::turno($conv);

                // Lo que escribió MIENTRAS se mandaban las tarjetas ("¿hacen envíos
                // a Metapán?", "¿cuál me recomienda?") se quedaba sin contestar:
                // su aviso llegó con el chat ocupado y se perdió. Al terminar, se lee.
                for ($i = 0; $i < 3; $i++) {
                    $f = AsistenteFicha::where('conversacion_id', $convId)->first();
                    if (! $f || ! $f->activa()) break;
                    $pend = WaMensaje::where('conversacion_id', $convId)
                        ->where('direccion', 'entrante')
                        ->where('id', '>', (int) $f->ultimo_mensaje_id)
                        ->exists();
                    if (! $pend) break;
                    static::turno($conv->fresh());
                }
            } finally {
                static::$hablando = false;
                $candado->release();
            }
        } catch (\Throwable $e) {
            static::$hablando = false;
            Log::error('Asistente: ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
        }
    }

    private static function turno(WaConversacion $conv): void
    {
        $f = AsistenteFicha::firstOrNew(['conversacion_id' => $conv->id]);

        if (! $f->exists) {
            $f->estado = 'listo';
            $f->datos = [];
        }

        $arranca = ! $f->activa();

        if ($arranca && static::porQueNoEmpieza($conv, $f) !== null) return;

        // Los mensajes del cliente que todavía no se leyeron.
        $q = WaMensaje::where('conversacion_id', $conv->id)
            ->where('direccion', 'entrante')
            ->orderBy('id');

        if (! $arranca) {
            $q->where('id', '>', (int) $f->ultimo_mensaje_id);
        } else {
            // Al arrancar: solo lo que escribió después de lo último que se le
            // dijo, y de la última media hora. Nunca el historial entero.
            $ultimoNuestro = (int) WaMensaje::where('conversacion_id', $conv->id)
                ->where('direccion', 'saliente')->max('id');

            $q->where('id', '>', max($ultimoNuestro, (int) $f->ultimo_mensaje_id))
              ->where('created_at', '>=', now()->subMinutes(30));
        }

        $nuevos = $q->limit(10)->get();
        if ($nuevos->isEmpty()) return;

        // Una conversación vieja no se retoma donde quedó: si pasó mucho rato,
        // o si vuelve a saludar después de un rato, se empieza de cero. Si
        // no, un "hola" de mañana seguiría hablando de la talla de ayer.
        if (! $arranca) {
            $ultimoTurno = max(array_merge([0], (array) $f->dato('turnos', [])));
            $pasaron = $ultimoTurno ? (now()->timestamp - $ultimoTurno) / 60 : 0;

            $vieja   = $pasaron >= (int) config('asistente.reiniciar_tras_minutos', 120);
            $saluda  = Entender::esSaludo((string) $nuevos->first()->texto)
                && $pasaron >= (int) config('asistente.reiniciar_si_saluda_minutos', 10);

            if ($vieja || $saluda) $arranca = true;
        }

        if ($arranca) {
            $f->estado = 'activo';
            $f->paso = null;
            $f->motivo = null;
            $f->datos = [];
        }

        $a = new static($conv, $f);

        foreach ($nuevos as $m) {
            $a->botones[$m->id] = Cache::pull('asistente:boton:' . $m->id);
        }

        $a->correr($nuevos);
    }

    // ════════════════════════════════════════════════════════════════════════
    // Un turno: leer todo lo nuevo y contestar una vez
    // ════════════════════════════════════════════════════════════════════════

    private function correr($mensajes): void
    {
        // Freno de mano: demasiadas respuestas en una hora es señal de que algo
        // se trabó (o de que alguien está jugando con el bot).
        $turnos = array_values(array_filter(
            (array) $this->f->dato('turnos', []),
            fn ($t) => $t >= now()->subHour()->timestamp
        ));

        // Modo "ejemplos": la IA conversa mirando cómo contestás vos.
        // Modo "diagrama": el diagrama de Wil, un if y un else por paso.
        if (config('asistente.modo') === 'diagrama') {
            $this->correrConDiagrama($mensajes, $turnos);
            return;
        }

        if (config('asistente.modo') === 'ejemplos') {
            $this->correrConEjemplos($mensajes, $turnos);
            return;
        }

        foreach ($mensajes as $m) {
            $this->leer($m);
            $this->f->ultimo_mensaje_id = $m->id;
            if ($this->paraWil) break;
        }

        if (! $this->paraWil && count($turnos) >= (int) config('asistente.max_turnos_hora', 40)) {
            $this->paraWil = 'demasiados mensajes seguidos';
        }

        if ($this->paraWil) {
            $this->pasarAWil($this->paraWil);
            return;
        }

        // Solo reacciones o un "gracias": se anota que se leyó y nada más.
        if (! $this->leyoAlgo) {
            $this->f->save();
            return;
        }

        $turnos[] = now()->timestamp;
        $this->f->poner('turnos', $turnos);

        $this->responder();

        $this->f->save();
    }

    // ────────────────────────────────────────────────────────────────────────
    // Leer
    // ────────────────────────────────────────────────────────────────────────

    private function leer(WaMensaje $m): void
    {
        $tipo  = (string) $m->tipo;
        $texto = trim((string) $m->texto);

        // Reacciones, stickers y avisos del sistema: no dicen nada.
        // Un mensaje que WhatsApp no deja leer ("unsupported") al principio del
        // chat suele ser el clic en un anuncio: se le saluda igual.
        if (($tipo === 'unsupported' || $texto === '[unsupported]') && ! $this->f->dato('saludado')) {
            $this->leyoAlgo = true;
            return;
        }

        if (in_array($tipo, ['reaction', 'sticker', 'unsupported', 'system', 'ephemeral', 'edit'], true)
            || preg_match('/^\[(reaction|sticker|unsupported|system|ephemeral|edit)\]$/', $texto)) {
            return;
        }

        // Foto, video, documento, ubicación, contacto: lo mira Wil.
        if (in_array($tipo, ['image', 'video', 'document', 'location', 'contacts'], true)
            || preg_match('/^\[(location|contacts|order|image|video|document)\]$/', $texto)) {
            $this->paraWil = 'mandó ' . ([
                'image' => 'una foto', 'video' => 'un video', 'document' => 'un documento',
                'location' => 'una ubicación', 'contacts' => 'un contacto',
            ][$tipo] ?? 'algo que no es texto');
            return;
        }

        // Nota de voz: si se pudo pasar a texto, sigue como texto.
        if (in_array($tipo, ['audio', 'voice'], true) && ($texto === '' || str_starts_with($texto, '['))) {
            $this->paraWil = 'mandó un audio que no se pudo leer';
            return;
        }

        if ($texto === '') return;

        if ($motivo = Entender::motivoParaWil($texto)) {
            $this->paraWil = $motivo;
            return;
        }

        $boton = $this->botones[$m->id] ?? null;

        // "¿Son calientes?": se contesta con lo que dice config y se sigue
        // donde iba. Si en el mismo mensaje dijo algo más, se lee igual.
        $respondio = false;
        if (! $boton && ($r = Entender::respuesta($texto, (array) config('asistente.respuestas', [])))) {
            // "¿Y el envío?": el costo depende de dónde es, así que se le
            // pregunta el municipio antes de seguir (o se le da el costo si ya
            // se sabe). No se le repite el pedido.
            if (str_contains($r, '{envio}') && static::soloAsesora()) {
                // Solo asesora: el envío lo contestás vos.
                $this->paraWil = 'pregunta por el envío';
                return;
            } elseif (str_contains($r, '{envio}')) {
                $this->preguntoEnvio($texto);
            } else {
                $this->avisos[] = $this->rellenar($r);
            }
            $this->leyoAlgo = true;
            $respondio = true;

            // "¿Cuándo tendrán?": a Agotados, para avisarle cuando entre.
            if (str_contains($r, 'Apenas entren')) $this->marcarAgotado();
        }

        // Le respondió a una foto de las que se le mandaron ("este", "lo
        // quiero", "2"): se sabe cuál es por la foto que citó.
        if (! $boton && $m->responde_a && ($sid = ((array) $this->f->dato('tarjetas', []))[$m->responde_a] ?? null)) {
            $corto = count(explode(' ', Entender::normalizar($texto))) <= 5;
            if (Entender::quiereComprar($texto) || Entender::cantidad($texto) !== null || ($corto && ! Entender::preguntaPrecio($texto) && ! $respondio)) {
                if ($this->elegirPresentacion((string) $sid, Entender::cantidad($texto))) {
                    $this->leyoAlgo = true;
                    $this->f->poner('fallos', []);
                    return;
                }
            }
        }

        // "¿Qué precio tiene?", "¿cuántos trae?": si ya vio opciones, se le
        // resumen; si no, se le dice que depende de la talla y se le pregunta.
        if (! $boton && ! $respondio && Entender::preguntaPrecio($texto)) {
            $mostradas = (array) $this->f->dato('mostradas', []);

            if ($mostradas) {
                $lineas = [];
                foreach (array_values($mostradas) as $i => $o) {
                    $lineas[] = ($i + 1) . '. Talla ' . $o['talla'] . ' · ' . $this->tipoDe($o['nombre'])
                        . ($o['unidades'] > 0 ? ' — ' . $o['unidades'] . ' unidades' : '')
                        . ' — *$' . number_format($o['precio'], 2) . '*';
                }
                $this->avisos[] = implode("\n", $lineas);
            } elseif (! Entender::tallas($texto) && ! Entender::peso($texto)) {
                $this->avisos[] = 'Con gusto le doy el precio 😊 Cada talla tiene su precio.';
            }

            $this->leyoAlgo = true;
            $respondio = true;
        }

        if ($boton === 'wil') {
            $this->paraWil = 'pidió hablar con un asesor';
            return;
        }

        // Si era una pregunta ("¿no serán calientes?"), con la respuesta
        // alcanza. Solo se sigue leyendo si además nombró una talla, un tipo o
        // un peso: si no, un "no" del principio se tomaba como "no me gusta
        // ninguna" y te pasaba el chat.
        if ($respondio && ! $boton
            && ! Entender::tallas($texto, true)
            && ! in_array(Entender::tipo($texto), ['cinta', 'calzoncito'], true)
            && ! Entender::peso($texto)) {
            return;
        }

        $paso = $this->siguientePaso();

        /*
         * LA IA ENTIENDE, EL SISTEMA DECIDE.
         *
         * Mientras elige qué llevar, lo que escribe la clienta lo lee la IA
         * con el catálogo de hoy ("2 de noche XL y uno de cinta M", "mejor
         * quíteme el M"). La IA solo devuelve ids del catálogo y cantidades;
         * precios, envío y total los pone el sistema.
         *
         * Los mensajes simples ("2", "la 1", "XL") los resuelven las reglas
         * primero, que son instantáneas y gratis; la IA entra cuando el
         * mensaje es enredado o cuando las reglas no lo entendieron.
         */
        $usaIa = ! $boton && $this->pasoDeEleccion($paso) && InterpretarIA::disponible()
            && ! Entender::esCortesia($texto) && ! Entender::esSaludo($texto);

        $entendio = false;
        $iaProbada = false;

        if ($usaIa && $this->mensajeEnredado($texto)) {
            $iaProbada = true;
            $entendio = $this->entenderConIA($m, $texto);
        }

        if (! $entendio) {
            $entendio = $boton ? $this->leerBoton($boton) : $this->leerTexto($paso, $texto);
        }

        if (! $entendio && $usaIa && ! $iaProbada) {
            $entendio = $this->entenderConIA($m, $texto);
        }

        if ($entendio) {
            $this->leyoAlgo = true;
            $this->f->poner('fallos', []);
            return;
        }

        // Era una pregunta y ya se contestó: no es un error.
        if ($respondio) return;

        // "Lo quiero comprar" cuando todavía falta elegir algo: no es un
        // error, es la mejor noticia. Se le dice que sí y se le pregunta lo
        // que falta (la talla, cuál de las opciones…).
        if (Entender::quiereComprar($texto)) {
            if ($paso === 'opciones') {
                $this->empezarCompra();
            } elseif ($this->f->dato('saludado')) {
                $this->avisos[] = '¡Con gusto! 😊';   // el saludo ya lo dice la primera vez
            }
            $this->leyoAlgo = true;
            return;
        }

        // "Gracias", "ok", un emoji: no hace falta contestar nada.
        if (Entender::esCortesia($texto)) return;

        $this->leyoAlgo = true;

        // El primer mensaje ("Buenas, quisiera información") o un saludo a
        // mitad de camino no son errores: se le hace la pregunta del paso.
        if (! $this->f->dato('saludado') || Entender::esSaludo($texto)) return;

        $this->fallo($paso);
    }

    private function fallo(string $paso): void
    {
        $fallos = (array) $this->f->dato('fallos', []);
        $fallos[$paso] = ($fallos[$paso] ?? 0) + 1;
        $this->f->poner('fallos', $fallos);

        if ($fallos[$paso] >= 2) {
            $this->paraWil = 'no le entendí en el paso ' . $paso;
        }
    }

    private function fallosDe(string $paso): int
    {
        return (int) ($this->f->dato('fallos', [])[$paso] ?? 0);
    }

    /** Tocó un botón o eligió de una lista. */
    private function leerBoton(string $id): bool
    {
        [$clave, $valor] = array_pad(explode(':', $id, 2), 2, '');

        switch ($clave) {
            case 'talla':
                if ($valor === 'peso') { $this->f->poner('pide_peso', true); return true; }
                if ($valor === 'ambas') { $this->elegirTallas((array) $this->f->dato('sugeridas', [])); return true; }
                $this->elegirTallas([$valor]);
                return true;

            case 'unidad':
                return $this->ponerPeso((float) $this->f->dato('peso_valor'), $valor);

            case 'tipo':
                if ($valor === 'diferencia') { $this->f->poner('explicar', true); return true; }
                $this->ponerTipo($valor);
                return true;

            case 'p':
                return $this->elegirPresentacion($valor, null);

            case 'comprar':
                return $this->empezarCompra();

            case 'listo':
                $this->f->quitar('eligiendo', 'agregando', 'elegido');
                return true;

            case 'volver':
                $this->f->quitar('eligiendo', 'tallas', 'mostradas', 'mostrado_clave', 'elegido');
                if ($this->f->dato('tipo_auto')) $this->f->quitar('tipo', 'tipo_auto');
                if ($this->f->dato('carrito')) $this->f->poner('agregando', true);
                return true;

            case 'cant':
                return $this->ponerCantidad((int) $valor);

            case 'carrito':
                return $this->accionCarrito($valor);

            case 'muni':
                if ($valor === 'si') return $this->ponerMunicipio((string) $this->f->dato('muni_propuesto'));
                $this->f->quitar('muni_propuesto');
                $this->avisos[] = 'Entendido. ¿Me lo puede escribir de nuevo? 🙏';
                return true;

            case 'depto':
                return $this->ponerDepartamento($valor);

            case 'total':
                if ($valor === 'si') { $this->f->poner('total_ok', true); return true; }
                $this->f->poner('cambiando', true);
                return true;

            case 'cambiar':
            case 'corr':
                return $this->corregir($valor);

            case 'tel':
                if ($valor === 'este') { $this->f->poner('telefono', $this->conv->telefonoLegible()); return true; }
                $this->f->poner('pide_otro_tel', true);
                return true;

            case 'conf':
                if ($valor === 'si') { $this->f->poner('confirmado', true); return true; }
                $this->f->poner('corrigiendo', true);
                return true;
        }

        return false;
    }

    /** Escribió. Se lee según el paso en que va, más lo que se entienda suelto. */
    private function leerTexto(string $paso, string $texto): bool
    {
        switch ($paso) {
            case 'talla':
            case 'unidad':
            case 'elegir_talla':
                return $this->leerTalla($paso, $texto);

            case 'tipo':
                if ($this->quiereOtraTalla($texto)) return $this->leerBoton('volver');
                if ($this->pesoDePaso($texto)) return true;
                if ($this->preguntaPorOtras($texto)) return true;
                $t = Entender::tipo($texto);
                if ($t === 'diferencia') { $this->f->poner('explicar', true); return true; }
                if ($t) { $this->ponerTipo($t); $this->municipioDePaso($texto); return true; }
                return $this->cambioDeTalla($texto);

            case 'opciones':
            case 'elegir':
                return $this->leerOpcion($texto);

            case 'cantidad':
                // "No, es todo" con el carrito armado: se suelta lo que estaba
                // eligiendo y vuelve al pedido.
                if ($this->f->dato('carrito') && $this->diceEsTodo($texto)) {
                    $this->f->quitar('elegido', 'eligiendo', 'agregando');
                    return true;
                }
                $n = Entender::cantidad($texto);
                if ($n !== null) return $this->ponerCantidad($n);
                // Quizás eligió otra opción en vez de decir cuántos.
                return $this->leerOpcion($texto);

            case 'carrito':
                return $this->leerCarrito($texto);

            case 'municipio':
                if ($this->leerMunicipio($texto)) return true;
                return $this->dejarEnvioPrimero($texto);

            case 'confirmar_muni':
                $s = Entender::siNo($texto);
                if ($s === true) return $this->ponerMunicipio((string) $this->f->dato('muni_propuesto'));
                if ($s === false) { $this->f->quitar('muni_propuesto'); $this->avisos[] = 'Entendido. ¿Me lo puede escribir de nuevo? 🙏'; return true; }
                // Escribió otro municipio directamente.
                $this->f->quitar('muni_propuesto');
                return $this->leerMunicipio($texto);

            case 'depto':
                foreach ((array) $this->f->dato('deptos', []) as $d) {
                    if (str_contains(Entender::normalizar($texto), Entender::normalizar($d))) return $this->ponerDepartamento($d);
                }
                return false;

            case 'total':
                $s = Entender::siNo($texto);
                if ($s === true || Entender::quiereComprar($texto)) { $this->f->poner('total_ok', true); return true; }
                if ($s === false || preg_match('/\b(cambiar|cambio|otro|otra|quitar|agregar)\b/', Entender::normalizar($texto))) {
                    $this->f->poner('cambiando', true);
                    return true;
                }
                return $this->cambioDeTalla($texto);

            case 'cambiar':
            case 'corregir':
                return $this->corregir($this->queCorregir($texto) ?? '');

            case 'colonia':
                // Lo que diga ("col. Ciudad Jardín", "por el centro", "cerca
                // del hospital") sirve: lo interpreta Wil, no el asistente.
                if (Entender::esCortesia($texto) || Entender::esSaludo($texto) || mb_strlen(trim($texto)) < 3) return false;
                $this->f->poner('colonia', mb_substr(trim($texto), 0, 200));
                if (! $this->f->dato('direccion') && Entender::pareceDireccion($texto)) {
                    $this->f->poner('direccion', mb_substr(trim($texto), 0, 250));
                }
                $this->despedidaWil = trim((string) config('asistente.entrega_propia.cierre'));
                $this->paraWil = 'envío en ' . $this->f->dato('municipio') . ': ' . mb_substr(trim($texto), 0, 120);
                return true;

            case 'nombre':
                return $this->leerDatos($texto, 'nombre');

            case 'direccion':
                return $this->leerDatos($texto, 'direccion');

            case 'telefono':
                $tel = Entender::telefonoSV($texto);
                if ($tel) { $this->f->poner('telefono', $tel); return true; }
                if (! $this->conv->esExtranjero() && Entender::siNo($texto) === true) {
                    $this->f->poner('telefono', $this->conv->telefonoLegible());
                    return true;
                }
                if (Entender::siNo($texto) === false) { $this->f->poner('pide_otro_tel', true); return true; }
                return false;

            case 'confirmar':
                $s = Entender::siNo($texto);
                if ($s === true) { $this->f->poner('confirmado', true); return true; }
                if ($s === false || preg_match('/\b(corregir|cambiar|esta mal|no es)\b/', Entender::normalizar($texto))) {
                    $this->f->poner('corrigiendo', true);
                    return true;
                }
                $que = $this->queCorregir($texto);
                return $que ? $this->corregir($que) : false;
        }

        return false;
    }

    // ── Paso 1: talla o peso ─────────────────────────────────────────────────

    private function leerTalla(string $paso, string $texto): bool
    {
        $disponibles = $this->tallasDisponibles();

        $tallas = array_values(array_intersect(Entender::tallas($texto), $disponibles));

        // "Talla 6", "talla 3 de Pampers": la numeración que usan otras marcas.
        // Se pasa a la nuestra con la tabla de config (6 = XXL, 3 = M…).
        if (! $tallas && ! Entender::peso($texto) && Entender::tallaNumerica($texto)) {
            $tipo = Entender::tipo($texto);
            if (in_array($tipo, ['cinta', 'calzoncito'], true)) $this->ponerTipo($tipo);

            if ($this->tallaPorNumero($texto)) return true;

            $this->avisos[] = 'Esa numeración es de otra marca y cada marca mide distinto 😊';
            $this->f->poner('pide_peso', true);
            return true;
        }

        if ($paso === 'elegir_talla') {
            $sug = (array) $this->f->dato('sugeridas', []);

            if (preg_match('/\b(las dos|ambas|los dos|las 2|de las dos|de ambas)\b/', Entender::normalizar($texto))) {
                $this->elegirTallas($sug);
                return true;
            }

            $en = array_values(array_intersect($tallas, $sug));
            if (count($en) === 1) { $this->elegirTallas($en); return true; }
        }

        // Además puede venir el tipo en el mismo mensaje: "calzoncito xl". Solo
        // si lo nombra: un "no sé" acá es de la talla, no del tipo.
        $tipo = Entender::tipo($texto);
        if (in_array($tipo, ['cinta', 'calzoncito'], true)) $this->ponerTipo($tipo);

        $dijoMunicipio = $this->municipioDePaso($texto);

        $n = Entender::normalizar($texto);

        // Todavía no nació: recién nacido, sin vueltas.
        if (preg_match('/\b(no (ha|a) nacido|va a nacer|por nacer|esta por nacer|embarazada|estoy esperando|para cuando nazca|todavia no nace|aun no nace)\b/', $n)
            && in_array('RN', $this->tallasDisponibles(), true)) {
            $this->avisos[] = 'Para cuando nazca le recomendamos la talla *RN* (recién nacido) 👶';
            $this->elegirTallas(['RN']);
            return true;
        }

        // No sabe el peso: se le muestran las tallas para que elija la que usa.
        if (preg_match('/\bno (se|sabe|sabemos|recuerdo|me acuerdo|lo se|estoy segura|estoy seguro)\b.*\b(pesa|peso)\b|\bno lo he pesado\b|\bno la he pesado\b/', $n)) {
            $this->f->quitar('pide_peso', 'dijo_edad');
            $this->avisos[] = 'No se preocupe 😊 Dígame qué talla usa ahora y le ayudo.';
            return true;
        }

        if (count($tallas) === 1) {
            $this->aclararAlias($texto, $tallas[0]);
            $this->elegirTallas($tallas);
            return true;
        }

        if (count($tallas) >= 2) {
            $this->f->poner('sugeridas', array_slice($tallas, 0, 2));
            $this->f->quitar('peso_dicho');
            return true;
        }

        // Una talla que no tenemos.
        $pedidas = Entender::tallas($texto);
        if ($pedidas) {
            // Si la nombró con otro nombre ("XXXG"), se le dice a cuál de las
            // nuestras equivale, para que sepa que se entendió bien.
            $a = Entender::aliasDeTalla($texto, (array) config('asistente.tallas_alias', []));
            $this->avisos[] = $a && count($pedidas) === 1 && mb_strtoupper($a['talla']) === mb_strtoupper($pedidas[0])
                ? "La talla {$a['dicho']} es nuestra talla *" . $this->bonita($pedidas[0]) . '*, pero en este momento no la tenemos 😔 Si me dice cuánto pesa su bebé, le digo si le queda otra.'
                : 'En este momento no tenemos talla ' . implode(' ni ', $pedidas) . ' 😔';
            if ($a) $this->f->poner('pide_peso', true);
            $this->marcarAgotado();
            return true;
        }

        if ($paso === 'unidad') {
            $u = Entender::unidad($texto);
            if ($u) return $this->ponerPeso((float) $this->f->dato('peso_valor'), $u);
        }

        $peso = Entender::peso($texto);

        if ($peso) {
            if ($peso['kg'] === null) {
                $this->f->poner('peso_valor', $peso['valor']);
                return true;
            }

            return $this->ponerPeso($peso['kg'], 'kg', $peso['dicho'] ?? null);
        }

        if (Entender::diceEdad($texto)) {
            $this->f->poner('pide_peso', true);
            $this->f->poner('dijo_edad', true);
            return true;
        }

        // "Quiero calzoncito" sin talla todavía: se entendió algo.
        return in_array($tipo, ['cinta', 'calzoncito'], true) || $dijoMunicipio;
    }

    /**
     * "Quiero calzoncito XL para San Miguel": el municipio se anota de una,
     * aunque todavía no sea su turno. Solo si todavía no hay uno: después, el
     * municipio se cambia a propósito, no de pasada.
     */
    /** "8 A 14 AÑOS" → "8 a 14 años"; las de letra quedan igual. */
    private function bonita(string $talla): string
    {
        return preg_match('/a(ñ|n)os/iu', $talla) ? mb_strtolower($talla) : $talla;
    }

    /**
     * Dijo "talla G" y la nuestra se llama L: se le aclara que es la misma,
     * para que no crea que le mostramos otra cosa.
     */
    private function aclararAlias(string $texto, string $talla): void
    {
        $a = Entender::aliasDeTalla($texto, (array) config('asistente.tallas_alias', []));
        if (! $a || mb_strtoupper($a['talla']) !== mb_strtoupper($talla)) return;

        $otros = $this->otrosNombres($talla, $a['dicho']);
        $this->avisos[] = "La talla {$a['dicho']} es nuestra talla *" . $this->bonita($talla) . '*' . ($otros ? " ({$otros})" : '') . ' 👍';
    }

    /** Los otros nombres de una talla, para aclarar: "en otras marcas, talla 4". */
    private function otrosNombres(string $talla, string $yaDicho = ''): string
    {
        $partes = [];

        foreach ((array) (config('asistente.tallas_alias', [])[mb_strtoupper($talla)] ?? []) as $nom) {
            if (mb_strlen($nom) <= 4 && mb_strtoupper($nom) !== mb_strtoupper($yaDicho)) $partes[] = 'talla ' . mb_strtoupper($nom);
        }

        $nums = array_keys(array_filter((array) config('asistente.tallas_numericas', []), fn ($t) => mb_strtoupper($t) === mb_strtoupper($talla)));
        $nums = array_values(array_filter($nums, fn ($n) => (string) $n !== $yaDicho));
        if ($nums) $partes[] = 'en otras marcas, talla ' . implode(' o ', $nums);

        return implode(' · ', array_slice($partes, 0, 2));
    }

    /**
     * "Talla 6" → XXL, con la tabla de config. true si la pudo traducir (y la
     * eligió, o avisó que no hay). false si ese número no está en la tabla.
     */
    private function tallaPorNumero(string $texto): bool
    {
        $num = Entender::numeroDeTalla($texto);
        if ($num === null) return false;

        $nuestra = ((array) config('asistente.tallas_numericas', []))[$num] ?? null;
        if (! $nuestra) return false;

        if (in_array($nuestra, $this->tallasDisponibles(), true)) {
            $otros = $this->otrosNombres($nuestra, (string) $num);
            $this->avisos[] = "La talla {$num} equivale a nuestra talla *" . $this->bonita($nuestra) . '*' . ($otros ? " ({$otros})" : '') . ' 👍';
            $this->elegirTallas([$nuestra]);
        } else {
            $this->avisos[] = "La talla {$num} equivale a nuestra talla *" . $this->bonita($nuestra) . '*, pero en este momento no la tenemos 😔'
                . ' Si me dice cuánto pesa su bebé, le digo si le queda otra.';
            $this->marcarAgotado();
            $this->f->poner('pide_peso', true);
        }

        return true;
    }

    /**
     * La diferencia entre las opciones que está viendo, con lo que dice el
     * catálogo de cada producto (sus características o la descripción). Nada
     * inventado: si un producto no tiene descripción, se comparan unidades y
     * precio.
     */
    private function compararMostradas(array $mostradas): string
    {
        $lineas = [];
        $tipos = [];

        foreach (array_values($mostradas) as $i => $o) {
            $s = ProductSize::with('product')->find($o['id']);
            $p = $s?->product;

            $resumen = '';
            if ($p) {
                $rasgos = array_values(array_filter(array_map(fn ($x) => trim(strip_tags((string) (is_array($x) ? ($x['texto'] ?? $x['text'] ?? reset($x)) : $x))), (array) ($p->features ?? []))));
                if ($rasgos) {
                    $resumen = implode(' · ', array_slice($rasgos, 0, 2));
                } else {
                    $desc = trim(preg_replace('/\s+/u', ' ', strip_tags((string) ($p->description ?? ''))));
                    if ($desc !== '') {
                        $resumen = preg_split('/(?<=[.!?])\s/u', $desc)[0] ?? $desc;
                    }
                }
            }
            if (mb_strlen($resumen) > 170) $resumen = rtrim(mb_substr($resumen, 0, 167)) . '…';

            $tipo = $this->tipoDe($o['nombre']);
            $tipos[$tipo] = true;

            $lineas[] = '*Opción ' . ($i + 1) . ' — ' . $o['nombre'] . '* (' . $tipo . ', talla ' . $this->bonita($o['talla']) . ")\n"
                . ($resumen !== '' ? $resumen . "\n" : '')
                . ($o['unidades'] > 0 ? $o['unidades'] . ' unidades · ' : '') . '$' . number_format($o['precio'], 2);
        }

        $txt = "Con gusto le explico 😊\n\n" . implode("\n\n", $lineas);

        if (count($tipos) > 1) {
            $txt .= "\n\n" . trim((string) config('asistente.textos.diferencia'));
        }

        return $txt;
    }

    /** Conversación escrita (la clienta escribe y la IA entiende) o con botones. */
    private function conversacion(): bool
    {
        return config('asistente.modo', 'conversacion') !== 'botones';
    }

    /** Lo que va al final de las fotos de una talla. */
    private function finOpciones(): string
    {
        return $this->conversacion()
            ? '¿Le gusta alguna? Dígame cuál y cuántos paquetes, por ejemplo: *2 de la opción 1*. También le muestro otra talla si quiere 😊'
            : 'Para cualquier duda o más información, toque *Más opciones* 😊';
    }

    /** "RN, M, L y XL". */
    private function unir(array $cosas, string $ultimo = ' y '): string
    {
        $cosas = array_values(array_filter($cosas));
        if (count($cosas) <= 1) return (string) ($cosas[0] ?? '');
        return implode(', ', array_slice($cosas, 0, -1)) . $ultimo . end($cosas);
    }

    /** Los pasos en que la clienta está eligiendo qué llevar. */
    private function pasoDeEleccion(string $paso): bool
    {
        return in_array($paso, ['talla', 'unidad', 'elegir_talla', 'tipo', 'opciones', 'elegir', 'cantidad', 'carrito'], true);
    }

    /** Mensajes que las reglas leen mal: varios productos, cambios, frases largas. */
    private function mensajeEnredado(string $texto): bool
    {
        $n = Entender::normalizar($texto);

        return preg_match_all('/\d+/', $n) >= 2
            || (bool) preg_match('/\b(y|tambien|ademas|mejor|cambie|cambieme|quite|quiteme|en vez|sin el|sin la|otro de|otra de)\b/', $n)
            || count(explode(' ', $n)) >= 9;
    }

    /** Le pasa el mensaje a la IA y aplica lo que entendió. */
    private function entenderConIA(WaMensaje $m, string $texto): bool
    {
        try {
            $catalogo = $this->catalogoParaIA();

            $carrito = [];
            foreach ((array) $this->f->dato('carrito', []) as $c) {
                $o = $this->mostrada((string) $c['id']);
                $carrito[] = ['id' => (string) $c['id'], 'cantidad' => (int) $c['cant'], 'producto' => $o ? ($o['nombre'] . ' talla ' . $o['talla']) : ''];
            }

            $mostradas = [];
            foreach (array_values((array) $this->f->dato('mostradas', [])) as $i => $o) {
                $mostradas[] = ['opcion' => $i + 1, 'id' => (string) $o['id'], 'producto' => $o['nombre'] . ' talla ' . $o['talla'] . ' (' . $this->tipoDe($o['nombre']) . ')'];
            }

            $estado = [
                'paso'           => $this->siguientePaso(),
                'mirando_tallas' => (array) $this->f->dato('tallas', []),
                'tipo'           => $this->f->dato('tipo'),
                'mostradas'      => $mostradas,
                'carrito'        => $carrito,
            ];

            $charla = [];
            $previos = WaMensaje::where('conversacion_id', $this->conv->id)
                ->where('id', '<', $m->id)->orderByDesc('id')->limit(10)->get()->reverse();
            foreach ($previos as $p) {
                if (! filled($p->texto)) continue;
                $charla[] = ['quien' => $p->direccion === 'entrante' ? 'CLIENTA' : 'TIENDA', 'texto' => $p->texto];
            }

            $r = InterpretarIA::de($catalogo, $estado, $charla, $texto);
            if ($r === null) return false;

            $ok = $this->aplicarIA($r);

            // Si la IA entendió "talla G" como nuestra L, se aclara igual.
            if ($ok && count($r['tallas']) === 1 && ! $r['items']) $this->aclararAlias($texto, $r['tallas'][0]);

            return $ok;
        } catch (\Throwable $e) {
            Log::warning('Asistente con IA: ' . $e->getMessage());
            return false;
        }
    }

    /** El catálogo de hoy (con existencia) como se le pasa a la IA. */
    private function catalogoParaIA(): array
    {
        $catalogo = [];
        $tallas = array_map('mb_strtoupper', (array) config('asistente.tallas', []));

        foreach ($this->consultaBase()->get()->take(60) as $s) {
            if (! $s->product) continue;
            $t = mb_strtoupper(trim((string) $s->size));
            if (! in_array($t, $tallas, true)) continue;

            $catalogo[] = [
                'id'       => (string) $s->id,
                'talla'    => $t,
                'peso'     => str_replace(['–', 'lb'], [' a ', 'libras'], $this->pesoDe($t)),
                'tipo'     => $this->tipoDe((string) $s->product->name),
                'nombre'   => trim((string) $s->product->name),
                'unidades' => (int) $s->unidades,
                'precio'   => number_format((float) $s->price, 2),
                'oferta'   => ((int) $s->combo_qty > 1 && (float) $s->combo_price > 0) ? (int) $s->combo_qty . ' por $' . number_format((float) $s->combo_price, 2) : '',
            ];
        }

        return $catalogo;
    }

    /** Lo que entendió la IA, al carrito y a la ficha. true si hizo algo. */
    private function aplicarIA(array $r): bool
    {
        $hizo = false;

        if ($r['reemplazar'] && $r['items']) {
            $this->f->quitar('carrito', 'carrito_ok', 'total_ok', 'confirmado');
        }

        if ($r['quitar']) {
            $carrito = array_values(array_filter((array) $this->f->dato('carrito', []), fn ($c) => ! in_array((string) $c['id'], $r['quitar'], true)));
            $this->f->poner('carrito', $carrito);
            $this->f->quitar('carrito_ok', 'total_ok', 'confirmado');
            if (! $carrito) $this->f->quitar('carrito');
            $hizo = true;
        }

        if ($r['items']) {
            $solo = count($r['items']) === 1;

            foreach ($r['items'] as $it) {
                $this->asegurarMostrada($it['id']);

                if ($it['cantidad'] === null && $solo) {
                    // Eligió uno sin decir cuántos: se le pregunta.
                    $this->f->poner('elegido', $it['id']);
                    $this->f->quitar('eligiendo');
                } else {
                    $this->f->poner('elegido', $it['id']);
                    $this->ponerCantidad($it['cantidad'] ?? 1);
                    if ($this->paraWil) return true;
                }
            }

            $this->f->quitar('eligiendo', 'agregando');

            // Como contexto, la talla de lo que pidió: si después dice "y otro
            // de cinta", se sabe de qué talla habla.
            if (! $this->f->dato('tallas')) {
                $tallas = [];
                foreach ($r['items'] as $it) {
                    $o = $this->mostrada($it['id']);
                    if ($o) $tallas[] = mb_strtoupper($o['talla']);
                }
                $this->f->poner('tallas', array_values(array_unique($tallas)));
                $this->f->poner('tipo', $this->f->dato('tipo') ?: 'ambos');
            }

            $hizo = true;
        } else {
            if ($r['peso']) {
                if ($r['peso']['unidad']) {
                    $this->ponerPeso($r['peso']['valor'], $r['peso']['unidad']);
                } else {
                    // Sin unidad: se le pregunta si son libras o kilos.
                    $this->f->quitar('tallas', 'mostradas', 'mostrado_clave', 'elegido');
                    $this->f->poner('peso_valor', $r['peso']['valor']);
                }
                $hizo = true;
            } elseif ($r['tallas']) {
                $hay = array_values(array_intersect($r['tallas'], array_map('mb_strtoupper', $this->tallasDisponibles())));
                if ($hay) {
                    if ($hay !== (array) $this->f->dato('tallas', [])) {
                        $this->elegirTallas(array_slice($hay, 0, 2));
                        if ($this->f->dato('carrito')) { $this->f->poner('agregando', true); $this->f->quitar('carrito_ok'); }
                    }
                } else {
                    $this->avisos[] = 'En este momento no tenemos talla ' . implode(' ni ', array_map(fn ($t) => $this->bonita($t), $r['tallas'])) . ' 😔';
                    $this->marcarAgotado();
                }
                $hizo = true;
            }

            if ($r['tipo'] && $this->f->dato('tallas')) {
                $this->ponerTipo($r['tipo']);
                if ($this->f->dato('carrito')) { $this->f->poner('agregando', true); $this->f->quitar('carrito_ok'); }
                $hizo = true;
            } elseif ($r['tipo']) {
                $this->f->poner('tipo', $r['tipo']);
                $hizo = true;
            }

            if ($r['listo'] && $this->f->dato('carrito')) {
                $this->f->poner('carrito_ok', true);
                $this->f->quitar('agregando', 'eligiendo', 'elegido');
                $hizo = true;
            }
        }

        if ($r['municipio'] && $this->municipioDePaso($r['municipio'])) $hizo = true;

        if ($r['aclaracion']) {
            $this->avisos[] = $r['aclaracion'];
            $hizo = true;
        }

        return $hizo;
    }

    /** Que la presentación esté entre las "mostradas", para poder elegirla. */
    private function asegurarMostrada(string $id): void
    {
        $mostradas = (array) $this->f->dato('mostradas', []);
        foreach ($mostradas as $o) if ((string) $o['id'] === $id) return;

        $s = ProductSize::with('product')->find($id);
        if (! $s || ! $s->product) return;

        $mostradas[] = [
            'id'       => (string) $s->id,
            'nombre'   => trim((string) $s->product->name),
            'talla'    => trim((string) $s->size),
            'unidades' => (int) $s->unidades,
            'precio'   => (float) $s->price,
        ];
        $this->f->poner('mostradas', $mostradas);
    }

    private function diceEsTodo(string $texto): bool
    {
        return Entender::siNo($texto) === false
            || (bool) preg_match('/\b(es todo|eso es todo|nada mas|solo eso|ya no|ninguno|ninguna|asi esta bien|ya esta)\b/', Entender::normalizar($texto));
    }

    private function quiereOtraTalla(string $texto): bool
    {
        return (bool) preg_match('/\b(cambiar (la |de )?talla|otra talla|ver otra|otras tallas|mas tallas|equivoque de talla|no es esa talla)\b/', Entender::normalizar($texto));
    }

    /** Devuelve true si nombró un municipio (aunque ya estuviera anotado). */
    private function municipioDePaso(string $texto): bool
    {
        $m = Municipios::buscarEn($texto);
        if (! $m) return false;

        if (! $this->f->dato('municipio')) $this->ponerMunicipio($m);
        return true;
    }

    private function ponerPeso(float $valor, string $unidad, ?string $dicho = null): bool
    {
        if ($valor <= 0) return false;

        $kg = $unidad === 'lb' ? round($valor * 0.4536, 2) : $valor;
        $dicho = $dicho ?: (rtrim(rtrim(number_format($valor, 1), '0'), '.') . ($unidad === 'lb' ? ' libras' : ' kilos'));

        $this->f->quitar('peso_valor', 'pide_peso', 'dijo_edad');
        $this->f->poner('peso_kg', $kg);
        $this->f->poner('peso_dicho', $dicho);

        // La talla se calcula con TODAS las tallas, y después se mira cuáles
        // hay. Así, si le queda una que está agotada, se le dice eso, y no que
        // su peso "no está en la tabla".
        $r = Tallas::porPeso(
            $kg,
            Tallas::rangos((array) config('tallas_peso', [])),
            (array) config('asistente.tallas', []),
            (array) config('asistente.tallas_nino', [])
        );

        // Recién nacido: mientras la tabla no tenga su rango, va por debajo de
        // la S.
        if ($r['caso'] === 'fuera' && ! isset(Tallas::rangos((array) config('tallas_peso', []))['RN'])
            && $kg > 0 && $kg <= (float) config('asistente.rn_hasta_kg', 4.5)) {
            $r = ['tallas' => ['RN'], 'caso' => 'una'];
        }

        if ($r['caso'] === 'fuera') {
            $this->paraWil = "el peso ({$dicho}) no está en la tabla de tallas";
            return true;
        }

        // Si ya eligió cinta o calzoncito, cuentan solo las tallas que lo
        // tienen: "no hay L de cinta, pero con ese peso la XL sí".
        $tipoPedido = $this->f->dato('tipo_auto') ? null : $this->f->dato('tipo');
        if (in_array($tipoPedido, ['cinta', 'calzoncito'], true)) {
            $conTipo = array_values(array_filter($r['tallas'], fn ($t) => in_array($tipoPedido, $this->tiposEn([$t]), true)));
            $sinTipo = array_values(array_diff(array_intersect($r['tallas'], $this->tallasDisponibles()), $conTipo));

            if ($conTipo) {
                if (count($conTipo) < count($r['tallas'])) {
                    $this->avisos[] = "Con {$dicho}, " . ($tipoPedido === 'cinta' ? 'de cinta' : 'en calzoncito') . ' le queda la talla *' . $conTipo[0] . '* 👍';
                    $this->elegirTallas([$conTipo[0]]);
                    return true;
                }
            } elseif ($sinTipo) {
                $otro = $tipoPedido === 'cinta' ? 'calzoncito' : 'cinta';
                $this->avisos[] = "Con {$dicho} le queda la talla " . implode(' o ', $r['tallas']) . ', pero ' . ($tipoPedido === 'cinta' ? 'de cinta' : 'en calzoncito') . ' no tenemos en esa talla 😔 Sí tenemos ' . $this->nombreTipo($otro) . ':';
                $this->f->poner('tipo', $otro);
                $this->f->quitar('tipo_auto');
                $this->elegirTallas($sinTipo);
                return true;
            }
        }

        $hay = array_values(array_intersect($r['tallas'], $this->tallasDisponibles()));
        $faltan = array_values(array_diff($r['tallas'], $hay));

        if (! $hay) {
            $this->texto('Con ' . $dicho . ' le queda la talla *' . implode('* o la *', $r['tallas']) . '*, pero en este momento no la tenemos 😔');
            $this->marcarAgotado();
            $this->paraWil = 'su talla (' . implode(' / ', $r['tallas']) . ') no tiene existencia';
            return true;
        }

        if ($faltan) {
            // Le quedan dos y una no hay: se ofrece la que hay.
            $this->avisos[] = "Con {$dicho} le quedan la talla {$r['tallas'][0]} y la {$r['tallas'][1]}. La {$faltan[0]} no la tenemos ahora, pero la *{$hay[0]}* sí 👍";
            $this->elegirTallas($hay);
            return true;
        }

        if ($r['caso'] === 'una') {
            $this->avisos[] = "Con {$dicho} le queda la talla *{$r['tallas'][0]}* 👍";
            $this->elegirTallas($r['tallas']);
            return true;
        }

        $this->f->poner('sugeridas', $r['tallas']);
        return true;
    }

    private function elegirTallas(array $tallas): void
    {
        $tallas = array_values(array_filter($tallas));
        if (! $tallas) return;

        $this->f->poner('tallas', $tallas);
        $this->f->quitar('sugeridas', 'peso_valor', 'pide_peso', 'mostradas', 'mostrado_clave', 'elegido', 'eligiendo');

        // Un tipo que se puso solo (porque la talla anterior tenía uno nada
        // más) no se arrastra: el cliente nunca lo eligió. Acá estaba el error
        // de "y en XL" mostrando solo un calzoncito: venía de la L.
        if ($this->f->dato('tipo_auto')) {
            $this->f->quitar('tipo', 'tipo_auto');
        }

        // Si en esas tallas hay un solo tipo, no se pregunta.
        $tipos = $this->tiposEn($tallas);
        $tipo  = $this->f->dato('tipo');

        if (count($tipos) === 1 && $tipo !== $tipos[0]) {
            if ($tipo && $tipo !== 'ambos') {
                $this->avisos[] = 'En talla ' . implode(' y ', $tallas) . ' por ahora solo tenemos ' . $this->nombreTipo($tipos[0]) . ':';
            }
            $this->f->poner('tipo', $tipos[0]);
            $this->f->poner('tipo_auto', true);
        }
    }

    private function nombreTipo(string $tipo): string
    {
        return $tipo === 'cinta' ? 'de cinta' : 'calzoncito';
    }

    /**
     * "¿Solo en calzoncito tienen?", "¿tiene de cinta?", "¿qué otras hay?".
     *
     * Son preguntas sobre lo que hay, no una elección. Se contestan con el
     * catálogo: si hay del otro tipo se muestra todo; si no, se dice que no.
     */
    private function preguntaPorOtras(string $texto): bool
    {
        $n = Entender::normalizar($texto);
        $tallas = (array) $this->f->dato('tallas', []);
        if (! $tallas) return false;

        $enTalla = 'talla ' . implode(' y ', $tallas);
        $tipos   = $this->tiposEn($tallas);
        $actual  = (string) $this->f->dato('tipo');
        $t       = Entender::tipo($texto);

        $pregunta = (bool) preg_match('/\b(solo|solamente|unicamente|nada mas|tiene|tienen|tienes|hay|habra|manejan|otr[oa]s?|mas opciones|mas modelos|que mas|no hay)\b/', $n);

        // "¿Solo en calzoncito tienen?": pregunta si hay del otro, no está
        // eligiendo. Si hay de los dos, se le muestran todas.
        $solo = (bool) preg_match('/\b(solo|solamente|unicamente|nada mas)\b/', $n);

        if (in_array($t, ['cinta', 'calzoncito'], true) && $solo && in_array($t, $tipos, true) && count($tipos) > 1) {
            $otro = $t === 'cinta' ? 'calzoncito' : 'cinta';
            $this->avisos[] = "No, también tenemos " . $this->nombreTipo($otro) . " en {$enTalla}. Aquí están todas las opciones:";
            $this->ponerTipo('ambos');
            return true;
        }

        if (in_array($t, ['cinta', 'calzoncito'], true)) {
            if (! in_array($t, $tipos, true)) {
                // Las tallas se cruzan: puede que en la de al lado sí haya.
                // Con el peso se sabe; sin el peso, se pregunta.
                $this->f->poner('tipo', $t);
                $this->f->quitar('tipo_auto');

                $kg = $this->f->dato('peso_kg');
                if ($kg) {
                    $tallasAntes = $tallas;
                    $this->ponerPeso((float) $kg, 'kg', $this->f->dato('peso_dicho'));
                    if ($this->f->dato('tallas') !== $tallasAntes || $this->f->dato('sugeridas')) return true;
                }

                $this->avisos[] = "En {$enTalla} por ahora no tenemos " . $this->nombreTipo($t) . ' 😔 Pero las tallas se cruzan y puede que le quede la de al lado.';
                $this->f->quitar('tallas', 'mostradas', 'mostrado_clave', 'elegido', 'sugeridas');
                $this->f->poner('pide_peso', true);
                return true;
            }

            if ($t !== $actual) {
                $this->ponerTipo($t);
                $this->f->quitar('tipo_auto');
                return true;
            }

            // Repite el tipo que ya está viendo ("calzoncito"): entendido, no
            // es un error. Se le vuelve a preguntar cuál le gusta.
            if (! $pregunta) return true;

            // Preguntó por el mismo que está viendo: "¿solo en calzoncito tienen?"
            if (count($tipos) > 1) {
                $otro = $t === 'cinta' ? 'calzoncito' : 'cinta';
                $this->avisos[] = "También tenemos " . $this->nombreTipo($otro) . " en {$enTalla}. Aquí están todas las opciones:";
                $this->ponerTipo('ambos');
                $this->f->quitar('tipo_auto');
            } else {
                $this->avisos[] = "Sí, en {$enTalla} por ahora solo tenemos " . $this->nombreTipo($t) . ' 🙏';
            }
            return true;
        }

        if ($pregunta && preg_match('/\b(otr[oa]s?|mas opciones|mas modelos|que mas|no hay mas|solo esa|solo ese|solo eso|nada mas esa|nada mas ese)\b/', $n)) {
            if ($actual !== 'ambos' && count($tipos) > 1) {
                $otro = $actual === 'cinta' ? 'calzoncito' : 'cinta';
                $this->avisos[] = "También tenemos " . $this->nombreTipo($otro) . " en {$enTalla}. Aquí están todas las opciones:";
                $this->ponerTipo('ambos');
                $this->f->quitar('tipo_auto');
            } else {
                $this->avisos[] = "Esas son todas las opciones que tenemos en {$enTalla} por ahora 🙏";
            }
            return true;
        }

        return false;
    }

    /**
     * Dijo el peso cuando ya estaba viendo opciones: "de 10 libras". Se
     * recalcula la talla desde el peso; el tipo que eligió se respeta.
     */
    private function pesoDePaso(string $texto): bool
    {
        $p = Entender::peso($texto);
        if (! $p) return false;

        // Un número suelto a esta altura es una opción o una cantidad, no un
        // peso. Tiene que decir la unidad o "pesa".
        if ($p['kg'] === null && ! preg_match('/\b(pesa|peso|libras?|kilos?|lb|kg)\b/', Entender::normalizar($texto))) return false;

        $this->f->quitar('tallas', 'sugeridas', 'mostradas', 'mostrado_clave', 'elegido', 'carrito_ok', 'total_ok', 'confirmado');
        if ($this->f->dato('tipo_auto')) $this->f->quitar('tipo', 'tipo_auto');
        if ($this->f->dato('carrito')) $this->f->poner('agregando', true);

        if ($p['kg'] === null) {
            $this->f->poner('peso_valor', $p['valor']);
            return true;
        }

        return $this->ponerPeso($p['kg'], 'kg', $p['dicho'] ?? null);
    }

    /** A mitad del camino dijo otra talla con todas las letras: "mejor XXL". */
    private function cambioDeTalla(string $texto): bool
    {
        $t = array_values(array_intersect(Entender::tallas($texto, true), $this->tallasDisponibles()));

        // "¿Y en talla 5?": la numeración de otras marcas también vale acá.
        if (! $t && Entender::tallaNumerica($texto) && $this->tallaPorNumero($texto)) {
            $this->f->quitar('carrito_ok', 'total_ok', 'confirmado');
            if ($this->f->dato('carrito')) $this->f->poner('agregando', true);
            return true;
        }

        if (! $t) return false;

        $this->elegirTallas(array_slice($t, 0, 2));
        $this->f->quitar('carrito_ok', 'total_ok', 'confirmado');
        $this->f->poner('agregando', true);
        return true;
    }

    // ── Paso 2: tipo ─────────────────────────────────────────────────────────

    private function ponerTipo(string $tipo): void
    {
        if (! in_array($tipo, ['cinta', 'calzoncito', 'ambos'], true)) return;
        if ($this->f->dato('tipo') === $tipo) { $this->f->quitar('tipo_auto'); return; }

        $this->f->poner('tipo', $tipo);
        $this->f->quitar('tipo_auto');
        $this->f->quitar('explicar', 'mostradas', 'mostrado_clave', 'elegido');
    }

    // ── Paso 3: opciones ─────────────────────────────────────────────────────

    private function leerOpcion(string $texto): bool
    {
        $mostradas = (array) $this->f->dato('mostradas', []);

        // "Quiero cambiar la talla", "otra talla": al menú de tallas. Va
        // primero: si no, con una sola opción en pantalla, el "quiero" la
        // elegía.
        if ($this->quiereOtraTalla($texto)) return $this->leerBoton('volver');

        // Estaba sumando y dice "no, es todo": vuelve al pedido.
        if ($this->f->dato('carrito') && $this->diceEsTodo($texto)) return $this->leerBoton('listo');

        // "2 de noche y 1 magic": las dos al carrito de una vez.
        if ($varias = Entender::varias($texto, $mostradas)) {
            foreach ($varias as [$vid, $cant]) {
                if ($cant > (int) config('asistente.max_paquetes', 10)) {
                    $this->paraWil = "quiere {$cant} paquetes (posible mayoreo)";
                    return true;
                }
                $this->f->poner('elegido', $vid);
                $this->ponerCantidad($cant);
            }
            return true;
        }

        $id = Entender::opcion($texto, $mostradas);

        if ($id !== null) {
            return $this->elegirPresentacion($id, Entender::cantidad($texto, true));
        }

        // "El de noche" con dos de noche (cinta y calzoncito): se le pregunta
        // cuál, nombrándolos, en vez de "no le entendí".
        $cand = Entender::candidatos($texto, $mostradas);
        if (count($cand) >= 2 && count($cand) <= 4) {
            $l = [];
            foreach (array_values($mostradas) as $i => $o) {
                if (in_array((string) $o['id'], $cand, true)) {
                    $l[] = ($i + 1) . '. ' . $o['nombre'] . ' (' . $this->tipoDe($o['nombre']) . ')';
                }
            }
            $this->avisos[] = "¿Cuál de estos?\n" . implode("\n", $l);
            return true;
        }

        if ($this->cambioDeTalla($texto)) return true;

        if ($this->pesoDePaso($texto)) return true;

        if ($this->preguntaPorOtras($texto)) return true;

        $t = Entender::tipo($texto);
        if ($t === 'ambos') {
            // "Los dos" cuando ya está viendo los dos: entendido, no es error.
            if ($t !== $this->f->dato('tipo')) $this->ponerTipo($t);
            return true;
        }

        // "¿Y cuál es la diferencia?" con varias opciones en pantalla: se
        // comparan ESAS opciones (con lo que dice tu catálogo de cada una),
        // no solo cinta contra calzoncito.
        if ($t === 'diferencia') {
            if (count($mostradas) >= 2) {
                $this->avisos[] = $this->compararMostradas($mostradas);
            } else {
                $this->f->poner('explicar', true);
            }
            return true;
        }

        if (Entender::siNo($texto) === false
            || preg_match('/\b(ninguna|ninguno|no me (gusta|gustan|convence|convencen|sirve|sirven))\b/', Entender::normalizar($texto))) {
            $this->paraWil = 'no le convenció ninguna opción';
            return true;
        }

        return $this->municipioDePaso($texto);
    }

    private function elegirPresentacion(string $id, ?int $cantidad): bool
    {
        $ids = array_map(fn ($o) => (string) $o['id'], (array) $this->f->dato('mostradas', []));
        if (! in_array((string) $id, $ids, true)) return false;

        $this->f->poner('elegido', (string) $id);
        $this->f->quitar('eligiendo');

        if ($cantidad !== null) return $this->ponerCantidad($cantidad);

        return true;
    }

    private function ponerCantidad(int $n): bool
    {
        $id = $this->f->dato('elegido');
        if (! $id || $n <= 0) return false;

        if ($n > (int) config('asistente.max_paquetes', 10)) {
            $this->paraWil = "quiere {$n} paquetes (posible mayoreo)";
            return true;
        }

        $carrito = (array) $this->f->dato('carrito', []);
        $puesto = false;

        foreach ($carrito as &$c) {
            if ((string) $c['id'] === (string) $id) { $c['cant'] = $n; $puesto = true; }
        }
        unset($c);

        if (! $puesto) $carrito[] = ['id' => (string) $id, 'cant' => $n];

        $this->f->poner('carrito', $carrito);
        $this->f->quitar('elegido', 'carrito_ok', 'total_ok', 'confirmado', 'agregando');
        return true;
    }

    // ── Paso 4: carrito ──────────────────────────────────────────────────────

    private function leerCarrito(string $texto): bool
    {
        $n = Entender::normalizar($texto);

        // "Sí" acá quiere decir "sí, agregar más": la pregunta es "¿le
        // agregamos algo más?". "No", "es todo", "nada más": seguir al envío.
        if (Entender::siNo($texto) === false || preg_match('/\b(es todo|eso es todo|nada mas|solo eso|asi esta bien|continuar|seguir|finalizar|terminar|ya no|ninguno|ninguna)\b/', $n)) {
            return $this->accionCarrito('seguir');
        }

        if (Entender::siNo($texto) === true && ! Entender::tipo($texto) && ! Entender::tallas($texto, true)) {
            return $this->accionCarrito('otro');
        }

        if (Entender::quiereComprar($texto) && ! Entender::tipo($texto) && ! Entender::tallas($texto, true)) {
            return $this->accionCarrito('seguir');
        }

        if ($this->cambioDeTalla($texto)) return true;

        if ($this->pesoDePaso($texto)) return true;

        // "¿Tiene de cinta?" con el carrito armado: quiere ver más, sin perder
        // lo que ya eligió.
        if (in_array(Entender::tipo($texto), ['cinta', 'calzoncito', 'ambos'], true) || preg_match('/\b(otras opciones|que mas hay|mas opciones)\b/', $n)) {
            $this->f->quitar('carrito_ok', 'mostrado_clave');
            $this->f->poner('agregando', true);
            if (! $this->preguntaPorOtras($texto)) $this->ponerTipo((string) Entender::tipo($texto));
            return true;
        }

        if (preg_match('/\b(agregar|otro|otra|tambien|ademas|mas)\b/', $n)) return $this->accionCarrito('otro');
        if (preg_match('/\b(cambiar|quitar|borrar|mejor no|otro producto)\b/', $n)) return $this->accionCarrito('cambiar');

        return false;
    }

    private function accionCarrito(string $que): bool
    {
        if ($que === 'seguir') {
            $this->f->poner('carrito_ok', true);
            return true;
        }

        if ($que === 'otro') {
            // "Agregar otro": la lista de la misma talla para sumar otra
            // presentación (el de noche Y el Magic), con "Ver otra talla" por
            // si lo que quiere sumar es de otra talla. Lo que ya lleva no se toca.
            $this->f->quitar('elegido', 'carrito_ok');
            $this->f->poner('agregando', true);

            // Para sumar, la lista trae TODO lo de esa talla, de cinta y de
            // calzoncito: si eligió el calzoncito de noche, que pueda sumar
            // la cinta de día sin volver a empezar.
            $tallas = (array) $this->f->dato('tallas', []);
            if ($tallas && $this->recargarMostradas($tallas)) {
                $this->f->poner('eligiendo', true);
            } else {
                $this->f->quitar('tallas', 'tipo', 'tipo_auto', 'sugeridas', 'mostrado_clave');
            }
            return true;
        }

        if ($que === 'cambiar') {
            $this->f->quitar('carrito', 'carrito_ok', 'elegido', 'mostrado_clave', 'total_ok', 'confirmado');
            return true;
        }

        return false;
    }

    // ── Paso 5: municipio ────────────────────────────────────────────────────

    private function leerMunicipio(string $texto): bool
    {
        $m = Municipios::buscarEn($texto);
        if ($m) return $this->ponerMunicipio($m);

        // Mal escrito: el más parecido, si se parece de verdad.
        $n = Entender::normalizar($texto);
        $n = preg_replace('/^(soy de|somos de|es para|para|en|de|vivo en|desde)\s+/', '', $n);

        if ($n !== '' && count(explode(' ', $n)) <= 4) {
            $mejor = null; $dist = 99;

            foreach (Municipios::todos() as $mun) {
                $d = levenshtein($n, Municipios::normalizar($mun));
                if ($d < $dist) { $dist = $d; $mejor = $mun; }
            }

            $tope = mb_strlen($n) >= 8 ? 2 : 1;

            if ($mejor && $dist <= $tope) {
                $this->f->poner('muni_propuesto', $mejor);
                return true;
            }
        }

        // Solo el departamento: se le pide el municipio.
        foreach (Municipios::departamentos() as $d) {
            if (preg_match('/\b' . preg_quote(Municipios::normalizar($d), '/') . '\b/', Municipios::normalizar($texto))) {
                $this->avisos[] = "¿De qué municipio de {$d}? 🙏";
                return true;
            }
        }

        return false;
    }

    private function ponerMunicipio(string $municipio): bool
    {
        $nombre = Municipios::nombreBueno($municipio) ?: $municipio;
        if (! Municipios::existe($nombre)) return false;

        $deps = array_values(array_unique(Municipios::departamentosDe($nombre)));

        $this->f->poner('municipio', $nombre);
        $this->f->quitar('muni_propuesto', 'total_ok', 'confirmado');

        if (count($deps) === 1) {
            $this->f->poner('departamento', $deps[0]);
            $this->f->quitar('deptos');
        } else {
            $this->f->quitar('departamento');
            $this->f->poner('deptos', array_slice($deps, 0, 3));
        }

        return true;
    }

    private function ponerDepartamento(string $d): bool
    {
        if (! in_array($d, (array) $this->f->dato('deptos', []), true)) return false;

        $this->f->poner('departamento', $d);
        $this->f->quitar('deptos');
        return true;
    }

    /**
     * Preguntó cuánto es el envío. Si ya se sabe de dónde es (o lo dijo en el
     * mismo mensaje: "¿cuánto el envío a Soyapango?"), se le da el costo de
     * una vez; si no, se le pregunta el municipio antes de seguir.
     */
    private function preguntoEnvio(string $texto): void
    {
        $this->municipioDePaso($texto);

        if ($this->f->dato('municipio') && $this->f->dato('departamento') && ! $this->entregaPropia()) {
            $this->avisos[] = $this->textoEnvio();
            return;
        }

        $this->f->poner('envio_primero', true);

        // San Miguel: la pregunta de la colonia ya lo explica todo.
        if (! $this->entregaPropia()) {
            $this->avisos[] = '🚚 Hacemos envíos a todo El Salvador, hasta su casa o lugar de trabajo. El costo depende del municipio.';
        }
    }

    /** "El envío a Soyapango es de $2.50…", con el total si ya hay pedido. */
    private function textoEnvio(): string
    {
        $mun = (string) $this->f->dato('municipio');
        [, $subtotal] = $this->resumenCarrito();
        $envio = $this->envio($subtotal);

        if ($envio === null) {
            return "El costo del envío a *{$mun}* se lo confirmamos al terminar su pedido 🙏";
        }

        $txt = $envio > 0
            ? "🚚 El envío a *{$mun}* es de *$" . number_format($envio, 2) . '* (lleve lo que lleve) y llega en {entrega}.'
            : "🚚 Con su pedido, el envío a *{$mun}* no tiene costo. Llega en {entrega}.";

        if ($subtotal > 0) {
            $txt .= "\nCon su pedido de $" . number_format($subtotal, 2) . ' quedaría en *$' . number_format($subtotal + $envio, 2) . '*.';
        }

        return $this->rellenar($txt);
    }

    /**
     * Se le preguntó el municipio por el envío, pero escribió otra cosa
     * ("agrégueme uno de cinta"): se deja la pregunta y se lee como si
     * siguiera donde iba, para no trabarla.
     */
    private function dejarEnvioPrimero(string $texto): bool
    {
        if (! $this->f->dato('envio_primero')) return false;

        $this->f->quitar('envio_primero', 'muni_propuesto');
        $paso = $this->siguientePaso();

        return $paso === 'municipio' ? false : $this->leerTexto($paso, $texto);
    }

    /** El envío a ese municipio, o null si no se puede cotizar solo. */
    private function envio(float $subtotal): ?float
    {
        $tabla = (array) config('asistente.envio.municipios', []);
        $mun = Municipios::normalizar((string) $this->f->dato('municipio'));

        foreach ($tabla as $nombre => $precio) {
            if (Municipios::normalizar($nombre) === $mun) return (float) $precio;
        }

        if (config('asistente.envio.solo_tabla')) return null;

        return (float) \App\Models\Setting::envioPara($subtotal);
    }

    // ── Paso 6 y 8: cambiar / corregir ───────────────────────────────────────

    private function queCorregir(string $texto): ?string
    {
        $n = Entender::normalizar($texto);

        return match (true) {
            (bool) preg_match('/\b(producto|productos|panal|panales|talla|paquete|paquetes|cantidad|pedido)\b/', $n) => 'productos',
            (bool) preg_match('/\b(municipio|departamento|ciudad|lugar)\b/', $n) => 'municipio',
            (bool) preg_match('/\b(direccion|casa|colonia|calle|referencia)\b/', $n) => 'direccion',
            (bool) preg_match('/\b(nombre|apellido)\b/', $n) => 'nombre',
            (bool) preg_match('/\b(telefono|numero|celular|cel)\b/', $n) => 'telefono',
            (bool) preg_match('/\b(nada|esta bien|todo bien)\b/', $n) => 'nada',
            default => null,
        };
    }

    private function corregir(string $que): bool
    {
        $this->f->quitar('cambiando', 'corrigiendo', 'confirmado');

        switch ($que) {
            case 'productos':
                $this->f->quitar('carrito', 'carrito_ok', 'tallas', 'tipo', 'sugeridas', 'mostradas', 'mostrado_clave', 'elegido', 'total_ok');
                return true;
            case 'municipio':
                $this->f->quitar('municipio', 'departamento', 'deptos', 'total_ok');
                return true;
            case 'nombre':
            case 'direccion':
                $this->f->quitar($que);
                return true;
            case 'telefono':
                $this->f->quitar('telefono');
                $this->f->poner('pide_otro_tel', true);
                return true;
            case 'nada':
                if ($this->f->dato('total_ok')) return true;
                $this->f->poner('total_ok', true);
                return true;
            case 'wil':
                $this->paraWil = 'pidió hablar con un asesor';
                return true;
        }

        return false;
    }

    // ── Paso 7: datos ────────────────────────────────────────────────────────

    private function leerDatos(string $texto, string $paso): bool
    {
        $leido = false;

        // Si mandó todo junto y con etiquetas ("Nombre: … Dirección: …"), se
        // aprovecha todo de una.
        if (substr_count($texto, "\n") >= 1 || preg_match('/\b(nombre|direcci[oó]n|tel[eé]fono)\s*:/iu', $texto)) {
            $p = \App\Services\OrdenWhatsappParser::parsear($texto);

            if (filled($p['nombre'] ?? null) && ! $this->f->dato('nombre')) {
                $nom = Entender::pareceNombre($p['nombre']);
                if ($nom) { $this->f->poner('nombre', $nom); $leido = true; }
            }
            if (filled($p['direccion'] ?? null) && ! $this->f->dato('direccion') && Entender::pareceDireccion($p['direccion'])) {
                $this->f->poner('direccion', mb_substr(trim($p['direccion']), 0, 250));
                $leido = true;
            }
            if (filled($p['telefono'] ?? null) && ! $this->f->dato('telefono')) {
                $tel = Entender::telefonoSV($p['telefono']);
                if ($tel) { $this->f->poner('telefono', $tel); $leido = true; }
            }

            if ($leido) return true;
        }

        $tel = Entender::telefonoSV($texto);

        if ($paso === 'nombre') {
            $sinTel = $tel ? trim(preg_replace('/(?:\+?503[\s-]*)?[267]\d{3}[\s.-]?\d{4}/u', ' ', $texto)) : $texto;
            $nom = Entender::pareceNombre($sinTel);

            if ($nom) {
                $this->f->poner('nombre', $nom);
                if ($tel && ! $this->f->dato('telefono')) $this->f->poner('telefono', $tel);
                return true;
            }

            // Mandó la dirección en vez del nombre: se guarda igual.
            if (Entender::pareceDireccion($texto) && ! $this->f->dato('direccion')) {
                $this->f->poner('direccion', mb_substr(trim($texto), 0, 250));
                $this->avisos[] = 'Anoté la dirección 👍';
                return true;
            }

            return false;
        }

        if ($paso === 'direccion') {
            if (! Entender::pareceDireccion($texto)) return false;

            $this->f->poner('direccion', mb_substr(trim($texto), 0, 250));
            if ($tel && ! $this->f->dato('telefono')) $this->f->poner('telefono', $tel);
            return true;
        }

        return false;
    }

    // ════════════════════════════════════════════════════════════════════════
    // Qué falta
    // ════════════════════════════════════════════════════════════════════════

    private function siguientePaso(): string
    {
        $d = fn ($k, $def = null) => $this->f->dato($k, $def);

        if ($d('cambiando')) return 'cambiar';
        if ($d('corrigiendo')) return 'corregir';

        // Preguntó por el envío: primero se averigua de dónde es (y en San
        // Miguel, la colonia); después se sigue donde iba.
        if ($d('envio_primero')) {
            if (! $d('municipio')) return $d('muni_propuesto') ? 'confirmar_muni' : 'municipio';
            if (! $d('departamento')) return 'depto';
            if ($this->entregaPropia() && ! $d('colonia')) return 'colonia';
        }

        // Ya eligió una presentación (por ejemplo, escribiéndola de una): falta
        // solo cuántos, aunque nunca haya pasado por el paso de la talla.
        if (! $d('carrito_ok') && $d('elegido')) return 'cantidad';

        // Con algo en el carrito y sin estar sumando, no se vuelve a preguntar
        // la talla ni el tipo: va directo al carrito.
        $sumando = ! $d('carrito') || $d('agregando');

        if ($sumando && ! $d('tallas')) {
            if ($d('peso_valor') !== null) return 'unidad';
            if ($d('sugeridas')) return 'elegir_talla';
            return 'talla';
        }

        if ($sumando && ! $d('tipo')) return 'tipo';

        if (! $d('carrito_ok')) {
            if ($d('elegido')) return 'cantidad';
            if (! $d('carrito') || $d('agregando')) return $d('eligiendo') ? 'elegir' : 'opciones';
            return 'carrito';
        }

        if (! $d('municipio')) return $d('muni_propuesto') ? 'confirmar_muni' : 'municipio';
        if (! $d('departamento')) return 'depto';

        // San Miguel: la entrega es tuya y el costo depende de la colonia.
        if ($this->entregaPropia() && ! $d('colonia')) return 'colonia';

        if (! $d('total_ok')) return 'total';

        if (! $d('nombre')) return 'nombre';
        if (! $d('direccion')) return 'direccion';
        if (! $d('telefono')) return 'telefono';

        if (! $d('confirmado')) return 'confirmar';

        return 'fin';
    }

    // ════════════════════════════════════════════════════════════════════════
    // Contestar
    // ════════════════════════════════════════════════════════════════════════

    private function responder(): void
    {
        // Ya dijo de dónde es: se le contesta lo que preguntó (el costo del
        // envío) y se sigue donde iba.
        if ($this->f->dato('envio_primero') && $this->f->dato('municipio') && $this->f->dato('departamento') && ! $this->entregaPropia()) {
            $this->f->quitar('envio_primero');
            $this->avisos[] = $this->textoEnvio();
        }

        $paso = $this->siguientePaso();

        // Cambió de paso: los fallos del anterior ya no cuentan.
        if ($paso !== $this->f->paso) {
            $this->f->poner('fallos', []);
        }
        $this->f->paso = $paso;

        $saludo = $this->f->dato('saludado') ? '' : trim((string) config('asistente.textos.saludo')) . "\n\n";
        $this->f->poner('saludado', true);

        $antes = $saludo . ($this->avisos ? implode("\n", array_unique($this->avisos)) . "\n\n" : '');
        $disculpa = $this->fallosDe($paso) > 0 ? "Disculpe, no le entendí 🙏\n" : '';

        // Solo asesora: de acá en adelante (municipio, envío, datos) es tuyo.
        // Los avisos pueden traer el costo del envío: solo va el saludo.
        if ($this->cortarAntesDeLaOrden($paso, $saludo)) return;

        switch ($paso) {
            case 'talla':          $this->pedirTalla($antes . $disculpa); break;
            case 'unidad':         $this->pedirUnidad($antes . $disculpa); break;
            case 'elegir_talla':   $this->pedirEntreDos($antes . $disculpa); break;
            case 'tipo':           $this->pedirTipo($antes . $disculpa); break;
            case 'opciones':       $this->mostrarOpciones($antes, $disculpa); break;
            case 'elegir':         $this->pedirPresentacion($antes . $disculpa); break;
            case 'cantidad':       $this->pedirCantidad($antes . $disculpa); break;
            case 'carrito':        $this->mostrarCarrito($antes . $disculpa); break;
            case 'municipio':      $this->pedirMunicipio($antes . $disculpa); break;
            case 'confirmar_muni': $this->confirmarMunicipio($antes . $disculpa); break;
            case 'depto':          $this->pedirDepartamento($antes . $disculpa); break;
            case 'colonia':        $this->texto($antes . trim((string) config('asistente.entrega_propia.pregunta'))); break;
            case 'total':          $this->mostrarTotal($antes . $disculpa); break;
            case 'cambiar':        $this->preguntarQueCambiar($antes . $disculpa); break;
            case 'nombre':         $this->texto($antes . $disculpa . "¡Perfecto! Para enviarlo necesito unos datos 📝\n\n¿A nombre de quién va el paquete? (nombre y apellido)"); break;
            case 'direccion':      $this->texto($antes . $disculpa . '¿Cuál es la dirección exacta? Colonia, calle o pasaje, número de casa y un punto de referencia 🏠'); break;
            case 'telefono':       $this->pedirTelefono($antes . $disculpa); break;
            case 'confirmar':      $this->mostrarOrden($antes . $disculpa); break;
            case 'corregir':       $this->preguntarQueCorregir($antes . $disculpa); break;
            case 'fin':            $this->terminar(); break;
        }
    }

    private function pedirTalla(string $antes): void
    {
        if ($this->f->dato('pide_peso')) {
            $pre = $this->f->dato('dijo_edad') ? 'Para recomendarle bien la talla, ' : '';
            $this->texto($antes . $pre . '¿Cuánto pesa su bebé? Por ejemplo: *22 libras* o *10 kilos* ⚖️' . "\n\nSi no sabe el peso, dígame qué talla usa ahora.");
            return;
        }

        if ($this->conversacion()) {
            // Ya vio la lista y ahora hizo una pregunta ("¿y el envío?"): se le
            // contesta y se le pregunta la talla, sin repetirle toda la lista.
            if ($this->f->dato('tallas_vistas') && $this->avisos) {
                $this->texto($antes . '¿Qué talla usa su bebé? Si no está segura, dígame cuánto pesa y le recomiendo la talla 😊');
                return;
            }
            $this->f->poner('tallas_vistas', true);

            $this->texto($antes . "Estas son las tallas que tenemos 👶\n\n" . $this->listaDeTallas()
                . "\n\n¿Qué talla usa su bebé? Si no está segura, dígame cuánto pesa y le recomiendo la talla 😊");
            return;
        }

        $pesos = (array) config('tallas_peso', []);
        $filas = [];

        foreach ($this->tallasDisponibles() as $t) {
            $filas[] = ['id' => 'talla:' . $t, 'titulo' => 'Talla ' . $this->bonita($t), 'detalle' => (string) ($pesos[$t] ?? '')];
        }

        $filas = array_slice($filas, 0, 9);
        $filas[] = ['id' => 'talla:peso', 'titulo' => 'No sé, le digo el peso', 'detalle' => 'Le recomendamos la talla'];

        $this->lista(
            $antes . '¿Qué talla usa su bebé? Si no está segura, dígame cuánto pesa y le recomiendo la talla 😊',
            'Ver detalles',
            $filas
        );
    }

    /**
     * Las tallas con existencia, cada una con su peso en libras (como lo
     * dicen acá) y cómo le dicen otras marcas: así la clienta se ubica sola.
     */
    private function listaDeTallas(): string
    {
        $lineas = [];
        foreach ($this->tallasDisponibles() as $t) {
            $lb = $this->pesoDe($t);
            $alias = array_values(array_filter((array) (config('asistente.tallas_alias', [])[mb_strtoupper($t)] ?? []), fn ($x) => mb_strlen($x) <= 4));
            $nums = array_keys(array_filter((array) config('asistente.tallas_numericas', []), fn ($x) => mb_strtoupper($x) === mb_strtoupper($t)));
            $otros = array_merge($alias, $nums ? ['talla ' . implode('-', $nums)] : []);

            $lineas[] = '• *' . $this->bonita($t) . '*'
                . ($otros ? ' (' . implode(' · ', $otros) . ')' : '')
                . ' — ' . ($lb !== '' ? str_replace(['–', 'lb'], [' a ', 'libras'], $lb) : (mb_strtoupper($t) === 'RN' ? 'recién nacido, hasta ' . (int) round((float) config('asistente.rn_hasta_kg', 4.5) * 2.2046) . ' libras' : ''));
        }

        return implode("\n", $lineas);
    }

    private function pedirUnidad(string $antes): void
    {
        $v = rtrim(rtrim(number_format((float) $this->f->dato('peso_valor'), 1), '0'), '.');

        if ($this->conversacion()) { $this->texto($antes . "¿Son {$v} libras o {$v} kilos?"); return; }

        $this->botones($antes . "¿Son {$v} libras o {$v} kilos?", [
            'unidad:lb' => 'Libras',
            'unidad:kg' => 'Kilos',
        ]);
    }

    private function pedirEntreDos(string $antes): void
    {
        [$a, $b] = array_pad((array) $this->f->dato('sugeridas', []), 2, null);
        if (! $b) { $this->pedirTalla($antes); return; }

        $dicho = $this->f->dato('peso_dicho');

        $cuerpo = $dicho
            ? "Con {$dicho} le quedan bien la talla *{$a}* y la *{$b}*. Si ya está por pasar de talla, conviene la *{$b}* porque le va a durar más 😉\n\n¿Cuál prefiere?"
            : "¿Cuál prefiere, la talla *{$a}* o la *{$b}*?";

        if ($this->conversacion()) {
            $this->texto($antes . ($dicho
                ? "Con {$dicho} le quedan bien la talla *{$a}* y la *{$b}*. Si ya está por pasar de talla, conviene la *{$b}* porque le va a durar más 😉\n\n¿Le muestro la {$a}, la {$b} o las dos?"
                : "¿Le muestro la talla *{$a}*, la *{$b}* o las dos?"));
            return;
        }

        $this->botones($antes . $cuerpo, [
            'talla:' . $a => 'Talla ' . $a,
            'talla:' . $b => 'Talla ' . $b,
            'talla:ambas' => 'Las dos',
        ]);
    }

    private function pedirTipo(string $antes): void
    {
        $this->f->quitar('explicar');

        // La diferencia va siempre en el mensaje, así el tercer botón queda
        // libre para "Los dos": WhatsApp no deja más de tres botones.
        if ($this->conversacion()) {
            $this->texto($antes . '¿Lo prefiere de cinta, calzoncito, o le muestro los dos?' . "\n\n" . trim((string) config('asistente.textos.diferencia')));
            return;
        }

        $this->botones($antes . '¿Lo prefiere de cinta o calzoncito?' . "\n\n" . trim((string) config('asistente.textos.diferencia')), [
            'tipo:cinta'      => 'Cinta',
            'tipo:calzoncito' => 'Calzoncito',
            'tipo:ambos'      => 'Los dos',
        ]);
    }

    private function mostrarOpciones(string $antes, string $disculpa): void
    {
        if ($this->f->dato('explicar')) {
            $antes .= trim((string) config('asistente.textos.diferencia')) . "\n\n";
            $this->f->quitar('explicar');
        }

        $tallas = (array) $this->f->dato('tallas', []);
        $tipo   = (string) $this->f->dato('tipo');
        $clave  = $this->claveMostrado();

        // Ya se le mostraron estas mismas: no se repiten las tarjetas, solo la
        // lista para elegir.
        if ($this->f->dato('mostrado_clave') === $clave && $this->f->dato('mostradas')) {
            $this->menuDeOpciones($antes . $disculpa . $this->finOpciones());
            return;
        }

        $filas = $this->presentaciones($tallas, $tipo);

        // No hay de ese tipo pero sí del otro: se muestra lo que hay.
        if ($filas->isEmpty() && $tipo !== 'ambos') {
            $otras = $this->presentaciones($tallas, 'ambos');
            if ($otras->isNotEmpty()) {
                $antes .= 'En talla ' . implode(' y ', $tallas) . ' por ahora solo tenemos ' . ($tipo === 'cinta' ? 'calzoncito' : 'de cinta') . ":\n\n";
                $this->f->poner('tipo', 'ambos');
                $filas = $otras;
                $clave = $this->claveMostrado();
            }
        }

        if ($filas->isEmpty()) {
            // Un solo mensaje: el aviso y el "le comunico con un asesor" juntos.
            $this->texto($antes . 'En este momento no tenemos disponible talla ' . implode(' ni ', $tallas) . " 😔\n\n"
                . trim((string) config('asistente.textos.asesor')));
            $this->marcarAgotado();
            $this->pasarAWil('no hay existencias en talla ' . implode(' y ', $tallas), false);
            return;
        }

        // Para elegir quedan hasta 9 (van en la lista de "Comprar"); con foto
        // salen solo las primeras: cada foto es un mensaje que Meta cobra.
        $filas = $filas->take(9)->values();
        $conFoto = max(1, (int) config('asistente.max_fotos', 4));

        // El saludo y los avisos ya no van en un mensaje aparte: van arriba de
        // la primera foto, como parte de su texto.
        $prefijo = trim($antes);

        $mostradas = [];
        foreach ($filas as $i => $s) {
            $p = $s->product;
            $mostradas[] = [
                'id'       => (string) $s->id,
                'nombre'   => trim((string) $p->name),
                'talla'    => trim((string) $s->size),
                'unidades' => (int) ($s->unidades ?? 0),
                'precio'   => (float) $s->price,
            ];

            if ($i < $conFoto) {
                $this->tarjeta($s, $i + 1, $i === 0 ? $prefijo : '');
            }
        }

        $this->f->poner('mostradas', $mostradas);
        $this->f->poner('mostrado_clave', $clave);

        $pie = $this->sugerenciaMixta($filas) ?? '';

        if ($filas->count() > $conFoto) {
            $mas = $filas->count() - $conFoto;

            if ($this->conversacion()) {
                // En la conversación no hay menú "Más opciones": las que no
                // salieron con foto se nombran acá mismo, con su número, para
                // que pueda pedirlas igual ("2 de la opción 5").
                $l = [];
                foreach ($filas->slice($conFoto)->values() as $k => $s) {
                    $l[] = '*' . ($conFoto + $k + 1) . '.* Talla ' . $this->bonita(trim((string) $s->size)) . ' · ' . $this->tipoDe((string) $s->product->name)
                        . ' — ' . ((int) $s->unidades > 0 ? (int) $s->unidades . ' u · ' : '') . '$' . number_format((float) $s->price, 2)
                        . ' (' . trim((string) $s->product->name) . ')';
                }
                $pie = trim($pie . "\n\nTambién tenemos:\n" . implode("\n", $l));
            } else {
                $pie = trim($pie . "\n\nHay " . $mas . ($mas === 1 ? ' opción más' : ' opciones más')
                    . ' en esta talla: las ve todas, con su precio, en *Más opciones → Comprar*.');
            }
        }

        // Si está viendo un solo tipo y en esa talla también hay del otro, se
        // le dice: que no se quede creyendo que es lo único.
        $tipoVisto = (string) $this->f->dato('tipo');
        if (in_array($tipoVisto, ['cinta', 'calzoncito'], true)) {
            $otro = $tipoVisto === 'cinta' ? 'calzoncito' : 'cinta';
            if (in_array($otro, $this->tiposEn($tallas), true)) {
                $pie = trim($pie . "\n\n¿Prefiere " . ($otro === 'cinta' ? 'de cinta' : 'calzoncito') . '? También lo tenemos en talla ' . implode(' y ', $tallas) . '.');
            }
        }

        $this->menuDeOpciones(($pie !== '' ? $pie . "\n\n" : '') . $this->finOpciones());
    }

    /**
     * El menú que va debajo de las fotos: "Comprar", otras tallas para seguir
     * mirando y "Hablar con un asesor". Comprar es un paso aparte, a
     * propósito: la clienta primero mira tranquila; si se le pone "comprar"
     * de entrada, se asusta y no entra.
     */
    private function menuDeOpciones(string $cuerpo): void
    {
        if ($this->conversacion()) { $this->texto($cuerpo); return; }

        $actuales = array_map('mb_strtoupper', (array) $this->f->dato('tallas', []));
        $pesos = (array) config('tallas_peso', []);
        $filas = [];

        foreach ($this->tallasDisponibles() as $t) {
            if (in_array(mb_strtoupper($t), $actuales, true)) continue;
            $filas[] = ['id' => 'talla:' . $t, 'titulo' => 'Ver talla ' . $this->bonita($t), 'detalle' => (string) ($pesos[$t] ?? '')];
        }

        // Comprar va primero; abajo, las otras tallas y el asesor.
        $filas = array_merge(
            [['id' => 'comprar', 'titulo' => 'Comprar', 'detalle' => 'Elegir presentación y cantidad']],
            array_slice($filas, 0, 8),
            [['id' => 'wil', 'titulo' => 'Hablar con un asesor', 'detalle' => '']]
        );

        $this->lista($cuerpo, 'Más opciones', $filas);
    }

    /**
     * Rehace la lista de presentaciones de esas tallas con los dos tipos, sin
     * mandar fotos (para "agregar más"). false si no hay nada.
     */
    private function recargarMostradas(array $tallas): bool
    {
        $filas = $this->presentaciones($tallas, 'ambos')->take(8)->values();
        if ($filas->isEmpty()) return false;

        $mostradas = [];
        foreach ($filas as $s) {
            $mostradas[] = [
                'id'       => (string) $s->id,
                'nombre'   => trim((string) $s->product->name),
                'talla'    => trim((string) $s->size),
                'unidades' => (int) ($s->unidades ?? 0),
                'precio'   => (float) $s->price,
            ];
        }

        $this->f->poner('tipo', 'ambos');
        $this->f->quitar('tipo_auto');
        $this->f->poner('mostradas', $mostradas);
        $this->f->poner('mostrado_clave', $this->claveMostrado());
        return true;
    }

    /** Tocó "Quiero comprar": si hay una sola presentación, esa; si no, que elija. */
    private function empezarCompra(): bool
    {
        $mostradas = array_values((array) $this->f->dato('mostradas', []));
        if (! $mostradas) return false;

        if (count($mostradas) === 1) {
            $this->f->poner('elegido', (string) $mostradas[0]['id']);
            $this->f->quitar('eligiendo');
        } else {
            $this->f->poner('eligiendo', true);
        }

        return true;
    }

    /** "¿Cuál quiere comprar?" con la lista de lo que se le mostró. */
    private function pedirPresentacion(string $antes): void
    {
        $filas = [];

        // Lo que se lee primero es la talla y el tipo; el nombre comercial va
        // abajo, en chico. Así se reconoce de un vistazo cuál es cuál.
        foreach (array_values((array) $this->f->dato('mostradas', [])) as $i => $o) {
            $peso = $this->pesoDe($o['talla']);

            $ya = 0;
            foreach ((array) $this->f->dato('carrito', []) as $c) {
                if ((string) $c['id'] === (string) $o['id']) $ya = (int) $c['cant'];
            }

            $filas[] = [
                'id'      => 'p:' . $o['id'],
                // "1. Talla XL · Calzoncito" si cabe en las 24 letras de WhatsApp;
                // si no, sin la palabra "Talla".
                'titulo'  => mb_strlen($t = ($i + 1) . '. Talla ' . $o['talla'] . ' · ' . $this->tipoDe($o['nombre'])) <= 24
                    ? $t
                    : ($i + 1) . '. ' . $o['talla'] . ' · ' . $this->tipoDe($o['nombre']),
                'detalle' => ($peso !== '' ? $peso . ' · ' : '')
                    . ($o['unidades'] > 0 ? $o['unidades'] . ' u · ' : '')
                    . '$' . number_format($o['precio'], 2)
                    . ' · ' . ($ya ? "ya lleva {$ya} · " : '') . $o['nombre'],
            ];
        }

        $hayCarrito = (bool) $this->f->dato('carrito');

        $filas = array_slice($filas, 0, $hayCarrito ? 7 : 8);
        $filas[] = ['id' => 'volver', 'titulo' => 'Ver otra talla', 'detalle' => ''];
        if ($hayCarrito) $filas[] = ['id' => 'listo', 'titulo' => 'No, es todo', 'detalle' => 'Ver mi pedido'];
        $filas[] = ['id' => 'wil', 'titulo' => 'Hablar con un asesor', 'detalle' => ''];

        $cuerpo = $hayCarrito
            ? '¿Qué más le agregamos? 😊 Si quiere varios, puede escribirlo: *2 de noche y 1 Magic*.'
            : '¡Con gusto! 😊 ¿Cuál quiere comprar? Si quiere varios, puede escribirlo: *2 de noche y 1 Magic*.';

        if ($this->conversacion()) {
            $l = [];
            foreach (array_values((array) $this->f->dato('mostradas', [])) as $i => $o) {
                $l[] = '*' . ($i + 1) . '.* Talla ' . $this->bonita($o['talla']) . ' · ' . $this->tipoDe($o['nombre'])
                    . ' — ' . ($o['unidades'] > 0 ? $o['unidades'] . ' u · ' : '') . '$' . number_format($o['precio'], 2)
                    . ' (' . $o['nombre'] . ')';
            }
            $this->texto($antes . ($hayCarrito ? '¿Qué más le agregamos? 😊' : '¡Con gusto! 😊 ¿Cuál quiere?')
                . "\n\n" . implode("\n", $l)
                . "\n\nDígame cuál y cuántos paquetes, por ejemplo: *2 de la 1*."
                . ($hayCarrito ? ' Si ya no quiere más, dígame *es todo*.' : ''));
            return;
        }

        $this->lista($antes . $cuerpo, 'Elegir', $filas);
    }

    private function listaDeOpciones(string $cuerpo, array $mostradas): void
    {
        $filas = [];

        foreach (array_values($mostradas) as $i => $o) {
            $filas[] = [
                'id'      => 'p:' . $o['id'],
                'titulo'  => ($i + 1) . '. ' . $o['nombre'],
                'detalle' => 'Talla ' . $o['talla']
                    . ($o['unidades'] > 0 ? ' · ' . $o['unidades'] . ' u' : '')
                    . ' · $' . number_format($o['precio'], 2),
            ];
        }

        $filas = array_slice($filas, 0, 9);
        $filas[] = ['id' => 'wil', 'titulo' => 'Hablar con un asesor', 'detalle' => ''];

        $this->lista($cuerpo, 'Quiero comprar', $filas);
    }

    /** "Para un mes: 1 de M para terminar y 3 de L para seguir." */
    private function sugerenciaMixta($filas): ?string
    {
        $tallas = (array) $this->f->dato('tallas', []);
        if (count($tallas) !== 2) return null;

        [$chica, $grande] = $tallas;

        /*
         * Prudente y con el peso a la vista. Antes decía siempre "ya está por
         * pasar a la grande, lleve más de esa", aunque el bebé estuviera en
         * la mitad de la talla chica. Ahora:
         *  · sin peso (eligió "las dos" sin decirlo) → no se recomienda nada;
         *  · cerca del tope de la chica → se le dice, y que la grande le va a
         *    servir pronto;
         *  · si no → que le quedan las dos, con la diferencia, y que elija.
         */
        $kg = (float) $this->f->dato('peso_kg');
        $dicho = (string) $this->f->dato('peso_dicho');
        if ($kg <= 0 || $dicho === '') return null;

        $r = Tallas::rangos((array) config('tallas_peso', []));
        $topeChica = $r[mb_strtoupper($chica)]['max'] ?? null;
        if (! $topeChica) return null;

        if ($kg >= $topeChica - 1) {
            return "💡 Con {$dicho} su bebé está cerca del límite de la talla {$chica}. Si va a comprar para varias semanas, le conviene llevar también la {$grande}, que le va a servir cuando crezca un poquito.";
        }

        return "💡 Con {$dicho} le quedan bien las dos: la {$chica} le queda más justa y la {$grande} un poco más holgada.";
    }

    private function pedirCantidad(string $antes): void
    {
        $o = $this->mostrada((string) $this->f->dato('elegido'));
        $que = $o ? "*{$o['nombre']}* talla {$o['talla']}" : 'ese';

        if ($this->conversacion()) {
            $this->texto($antes . "¿Cuántos paquetes de {$que} le enviamos? 😊\n\nDespués le pregunto si quiere agregar algo más.");
            return;
        }

        $this->botones($antes . "¿Cuántos paquetes de {$que} le enviamos? Si son más de 3, escríbame el número 😊\n\nDespués le pregunto si quiere agregar algo más.", [
            'cant:1' => '1',
            'cant:2' => '2',
            'cant:3' => '3',
        ]);
    }

    private function mostrarCarrito(string $antes): void
    {
        [$lineas, $subtotal] = $this->resumenCarrito();

        // Si el pedido no cambió desde la última vez que se le mostró (hizo
        // una pregunta, dijo de dónde es), no se le repite: solo la pregunta.
        $clave = md5(json_encode((array) $this->f->dato('carrito', [])));
        $repetido = $this->f->dato('carrito_visto') === $clave;
        $this->f->poner('carrito_visto', $clave);

        if ($repetido && $this->conversacion()) {
            $this->texto($antes . '¿Le agregamos algo más o así está bien? 😊');
            return;
        }

        // La pregunta es abierta a propósito: "¿le agregamos algo más?". Es
        // el momento de sumar la de cinta, la de noche o la otra talla, antes
        // de pasar al envío.
        if ($this->conversacion()) {
            $this->texto($antes . "🛒 *Su pedido hasta ahora:*\n" . implode("\n", $lineas) . "\n\n*Subtotal: $" . number_format($subtotal, 2) . "*\n\n"
                . '¿Le agregamos algo más (otra presentación, de cinta o calzoncito, u otra talla) o así está bien? 😊');
            return;
        }

        $this->botones($antes . "🛒 *Su pedido hasta ahora:*\n" . implode("\n", $lineas) . "\n\n*Subtotal: $" . number_format($subtotal, 2) . "*\n\n"
            . '¿Le agregamos algo más? Puede ser otra presentación, la de cinta o calzoncito, u otra talla 😊', [
            'carrito:otro'    => 'Sí, agregar más',
            'carrito:seguir'  => 'No, es todo',
            'carrito:cambiar' => 'Cambiar',
        ]);
    }

    private function pedirMunicipio(string $antes): void
    {
        $txt = $this->fallosDe('municipio') > 0
            ? 'No encontré ese municipio. ¿Me lo escribe como aparece? Por ejemplo: *Soyapango*, *Santa Tecla*, *San Miguel* 🙏'
            : '¿Para qué municipio es el envío? 📍';

        // La disculpa general no hace falta: el texto ya lo dice.
        $antes = str_replace("Disculpe, no le entendí 🙏\n", '', $antes);

        $this->texto($antes . $txt);
    }

    private function confirmarMunicipio(string $antes): void
    {
        $m = (string) $this->f->dato('muni_propuesto');

        if ($this->conversacion()) { $this->texto($antes . "¿Quiso decir *{$m}*? (sí o no)"); return; }

        $this->botones($antes . "¿Quiso decir *{$m}*?", [
            'muni:si' => 'Sí',
            'muni:no' => 'No',
        ]);
    }

    private function pedirDepartamento(string $antes): void
    {
        $m = (string) $this->f->dato('municipio');
        $b = [];
        foreach ((array) $this->f->dato('deptos', []) as $d) $b['depto:' . $d] = $d;

        if ($this->conversacion()) {
            $this->texto($antes . "Hay un {$m} en varios departamentos. ¿Cuál es el suyo: " . $this->unir(array_values($b), ' o ') . '?');
            return;
        }

        $this->botones($antes . "Hay un {$m} en varios departamentos. ¿Cuál es el suyo?", $b);
    }

    private function mostrarTotal(string $antes): void
    {
        [$lineas, $subtotal] = $this->resumenCarrito();
        $envio = $this->envio($subtotal);

        if ($envio === null) {
            $this->pasarAWil('no hay precio de envío para ' . $this->f->dato('municipio'));
            return;
        }

        $this->f->poner('envio', $envio);

        $txt = "🧾 Su pedido:\n" . implode("\n", $lineas)
            . "\n\nEnvío a {$this->f->dato('municipio')}: " . ($envio > 0 ? '$' . number_format($envio, 2) : '*gratis* 🎉')
            . "\n*Total: $" . number_format($subtotal + $envio, 2) . "*"
            . "\n\nPuede pagar al recibir o por transferencia 💵";

        $this->botones($antes . $txt, [
            'total:si'      => 'Sí, lo quiero',
            'total:cambiar' => 'Cambiar algo',
        ]);
    }

    private function preguntarQueCambiar(string $antes): void
    {
        if ($this->conversacion()) { $this->texto($antes . '¿Qué le gustaría cambiar: los productos o el municipio?'); return; }

        $this->botones($antes . '¿Qué le gustaría cambiar?', [
            'cambiar:productos' => 'Productos',
            'cambiar:municipio' => 'Municipio',
            'cambiar:wil'       => 'Hablar con asesor',
        ]);
    }

    private function pedirTelefono(string $antes): void
    {
        if ($this->conv->esExtranjero() || $this->f->dato('pide_otro_tel')) {
            $this->texto($antes . '¿A qué número le podemos llamar o escribir para coordinar la entrega? (número de El Salvador, 8 dígitos) 📞');
            return;
        }

        $this->botones($antes . '¿Le podemos llamar o escribir a este mismo número (' . $this->conv->telefonoLegible() . ') para coordinar la entrega? 📞', [
            'tel:este' => 'Sí, a este',
            'tel:otro' => 'Otro número',
        ]);
    }

    private function mostrarOrden(string $antes): void
    {
        // Tu frase de siempre al mandar la orden.
        $pregunta = '¿Me podría revisar la orden de envío para evitar futuros errores? 🙏';
        $botones = ['conf:si' => 'Está correcta', 'conf:corregir' => 'Corregir'];
        $todo = trim(trim($antes) . "\n\n" . $this->textoOrden() . "\n\n" . $pregunta);

        // Un solo mensaje con la orden y los botones. WhatsApp deja hasta
        // 1024 letras en un mensaje con botones; si la orden es más larga
        // (muchos productos), va en dos.
        if (mb_strlen($todo) <= 1020) {
            $this->botones($todo, $botones);
            return;
        }

        $this->texto(trim(trim($antes) . "\n\n" . $this->textoOrden()));
        $this->botones($pregunta, $botones);
    }

    private function preguntarQueCorregir(string $antes): void
    {
        if ($this->conversacion()) {
            $this->texto($antes . '¿Qué dato corrijo: los productos, el municipio, el nombre, la dirección o el teléfono?');
            return;
        }

        $this->lista($antes . '¿Qué dato hay que corregir?', 'Elegir', [
            ['id' => 'corr:productos', 'titulo' => 'Productos',  'detalle' => ''],
            ['id' => 'corr:municipio', 'titulo' => 'Municipio',  'detalle' => (string) $this->f->dato('municipio')],
            ['id' => 'corr:nombre',    'titulo' => 'Nombre',     'detalle' => (string) $this->f->dato('nombre')],
            ['id' => 'corr:direccion', 'titulo' => 'Dirección',  'detalle' => (string) $this->f->dato('direccion')],
            ['id' => 'corr:telefono',  'titulo' => 'Teléfono',   'detalle' => (string) $this->f->dato('telefono')],
            ['id' => 'corr:nada',      'titulo' => 'Nada, está bien', 'detalle' => ''],
            ['id' => 'wil',            'titulo' => 'Hablar con un asesor', 'detalle' => ''],
        ]);
    }

    /** La orden en el mismo formato de siempre: "Procesar orden" la lee igual. */
    private function textoOrden(): string
    {
        [, $subtotal, $renglones] = $this->resumenCarrito();
        $envio = (float) ($this->f->dato('envio') ?? $this->envio($subtotal) ?? 0);

        $mun = (string) $this->f->dato('municipio');
        $dep = (string) $this->f->dato('departamento');
        $lugar = $dep && Municipios::normalizar($dep) !== Municipios::normalizar($mun) ? "{$mun}, {$dep}" : $mun;

        $t = "\u{1F4E6} Orden de Env\u{ED}o: \u{1F69A}\n"
            // Para otra persona: el número de quien PIDE va pegado al nombre y
            // el de quien recibe en "Teléfono" (así lo lee "Procesar orden").
            . "\u{2705} Nombre completo: " . $this->f->dato('nombre')
                . ($this->f->dato('para_otro') && ! $this->conv->esExtranjero() ? ' ' . $this->conv->telefonoLegible() : '') . "\n"
            . "\u{2705} Tel\u{E9}fono: " . $this->f->dato('telefono') . "\n"
            . "\u{2705} Municipio: {$lugar}\n"
            . "\u{2705} Direcci\u{F3}n exacta: " . $this->f->dato('direccion') . "\n"
            . "\u{2705} Producto(s):\n" . implode("\n", $renglones) . "\n"
            . "\u{2705} Costo de env\u{ED}o: $" . number_format($envio, 2) . "\n"
            . "\u{1F4B0} Total a pagar: $" . number_format($subtotal + $envio, 2);

        if (static::enPrueba()) {
            $t .= "\n\n" . config('asistente.textos.prueba');
        }

        return $t;
    }

    private function terminar(): void
    {
        $this->texto(trim((string) config('asistente.textos.gracias')));

        // A la libreta: nombre, dirección, municipio y departamento de este
        // número, para que la próxima vez ya se sepan (cliente activo).
        try {
            if (! $this->conv->esExtranjero()) {
                \App\Models\Cliente::recordar([
                    'telefono'     => (string) $this->conv->telefono,
                    'nombre'       => (string) $this->f->dato('nombre'),
                    'direccion'    => (string) $this->f->dato('direccion'),
                    'municipio'    => (string) $this->f->dato('municipio'),
                    'departamento' => (string) $this->f->dato('departamento'),
                ]);
            }
        } catch (\Throwable $e) {
        }

        $this->f->estado = 'terminado';
        $this->f->motivo = null;

        static::$hablando = false;
        try {
            Etiquetado::marcarPedido($this->conv);
        } catch (\Throwable $e) {
            Log::warning('Asistente al marcar pedido: ' . $e->getMessage());
        } finally {
            static::$hablando = true;
        }

        $this->avisarAlPanel();
    }

    // ════════════════════════════════════════════════════════════════════════
    // Pasar a Wil
    // ════════════════════════════════════════════════════════════════════════

    // ════════════════════════════════════════════════════════════════════════
    // Solo asesora: la orden de envío la hace Wil
    // ════════════════════════════════════════════════════════════════════════

    /** Los pasos que ya son de la orden: de dónde es, envío, datos, total. */
    public const PASOS_DE_ORDEN = [
        'municipio', 'muni_envio', 'muni_duda', 'confirmar_muni', 'depto', 'colonia',
        'envio', 'total', 'datos', 'datos_conf', 'nombre', 'direccion', 'telefono',
        'confirmar', 'orden', 'corregir',
    ];

    public static function soloAsesora(): bool
    {
        return (bool) config('asistente.solo_asesorar', true);
    }

    /**
     * Si el siguiente paso ya es de la orden (y está en "solo asesora"): se le
     * manda lo que iba ANTES de la pregunta (p. ej. "¡Con gusto! 😊 *Pampers*
     * talla M."), sin la pregunta del municipio ni del envío, más el cierre, y
     * el chat pasa a Wil (🤖 Revisar y Pedidos). Devuelve true si cortó.
     */
    /**
     * ETAPA 1 DEL ENVÍO (sobre "solo asesora"). Con un cliente NUEVO, después
     * de elegir (o si pregunta por el envío):
     *   1. "📦 ¡Tenemos cobertura nacional…! ¿De cuál municipio nos escribe?"
     *   2. con el municipio, la leyenda del envío ($2.50) — o el total, si
     *      ya eligió —, el cierre, y el chat pasa a Pedidos. Ahí muere: no
     *      pide datos ni arma la orden (eso es la etapa 2).
     * Cliente antiguo: como antes, te lo pasa sin decir el envío (el suyo lo
     * manejás vos). San Miguel: te lo pasa. ASISTENTE_ETAPA_ENVIO=false la apaga.
     */
    public static function etapaEnvio(): bool
    {
        return static::soloAsesora() && (bool) config('asistente.etapa_envio', true);
    }

    /** ¿Nunca nos compró? (no está en la libreta de clientes ni se lo reconoció). */
    protected function clienteNuevo(): bool
    {
        try {
            if ($this->conv->cliente()) return false;
        } catch (\Throwable $e) {}

        return ! $this->f->dato('conocido');
    }

    protected function envioParaNuevo(): bool
    {
        return static::etapaEnvio() && $this->clienteNuevo();
    }

    private function cortarAntesDeLaOrden(string $paso, string $msg): bool
    {
        if (! static::soloAsesora() || ! in_array($paso, self::PASOS_DE_ORDEN, true)) return false;

        // Wil: si todavía no se sabe de dónde es, PRIMERO se le pregunta el
        // municipio ("📦 Para cotizarle el costo del envío…"), a cualquier
        // cliente. Nunca se cierra ni se pasa sin ese dato.
        if (! $this->f->dato('municipio') && ! $this->f->dato('envio_dicho')
            && in_array($paso, ['municipio', 'muni_envio', 'muni_duda', 'confirmar_muni', 'depto'], true)) return false;

        if ($this->envioParaNuevo()) {
            // Que pregunte de dónde es (y el departamento si hay duda).
            // San Miguel: también se le pregunta la colonia (la entrega es tuya).
            if (in_array($paso, ['municipio', 'muni_envio', 'muni_duda', 'confirmar_muni', 'depto', 'colonia'], true)) return false;

            // La leyenda del envío o el total: se le dicen, sin "¿Le parece
            // bien?", con el cierre, y el chat pasa a Pedidos. Hasta acá llega.
            if (in_array($paso, ['envio', 'total'], true)) {
                // Hasta el precio del envío y nada más: aunque iba a dar el
                // total, se le manda la leyenda del envío. El total lo das vos.
                if ($paso === 'total') {
                    $leyenda = '';
                    foreach ((array) config('asistente.respuestas', []) as $r) {
                        if (str_contains((string) ($r['texto'] ?? ''), '{envio}')) { $leyenda = $this->rellenar((string) $r['texto']); break; }
                    }
                    $msg = trim($leyenda) !== '' ? $leyenda
                        : '🚚 El envío es de $' . number_format((float) \App\Models\Setting::envio(), 2) . ', lleve lo que lleve 😊';
                }
                $txt = trim((string) preg_replace('/\s*¿Le parece bien\?\s*😊?\s*$/u', '', $msg));
                // "Si lleva más, me dice cuántos" es una pregunta: acá el
                // asistente ya se despide y lo seguís vos.
                $txt = trim((string) preg_replace('/\n?\(por 1 paquete; si lleva más, me dice cuántos\)/u', '', $txt));
                // Wil (1/1/2027): el cierre según el momento. Si ya eligió: "Si
                // desea que se lo enviemos, me ayuda con su nombre y dirección";
                // si todavía no, la pregunta de la opción o de la talla.
                $cierre = $this->dgCierreEnvio();
                $cfg = trim((string) config('asistente.confirmar_envio', ''));
                if (str_starts_with($cierre, 'Si desea') && $cfg !== '' && ! str_contains(mb_strtolower($cfg), 'le parece bien')) {
                    $cierre = $cfg;   // si la cambiaste en Railway, manda la tuya
                }
                $todo = trim($txt . ($txt !== '' && $cierre !== '' ? "\n\n" : '') . $cierre);
                if ($todo !== '' && $this->conv->ventanaAbierta()) $this->texto($todo);
                // Todavía NO es tuyo: se espera a que conteste que sí (Wil: muchas
                // no vuelven a contestar y aparecían como "te toca la orden"
                // —falsos positivos, 6680 8843 y 7240 1625—). Si dice que sí o
                // manda sus datos, ahí te lo pasa. Si no contesta, no molesta.
                $this->f->poner('dpaso', 'conf_envio');
                $this->f->paso = 'diagrama · conf_envio';
                return true;
            }
        }

        // El costo del envío o el total no se le dicen: depende del cliente.
        $resto = in_array($paso, ['envio', 'total'], true) ? '' : static::sinPreguntaDeOrden($msg);
        $cierre = trim((string) config('asistente.solo_asesorar_cierre', ''));
        // Si en Railway quedó la frase vieja (ASISTENTE_CIERRE), no se usa.
        if (str_contains(mb_strtolower($cierre), 'en un momento le atiendo')) {
            $cierre = 'Solo me ayuda con su nombre y dirección exacta para prepararle el envío 😊';
        }
        $txt = trim($resto . ($resto !== '' && $cierre !== '' ? "\n\n" : '') . $cierre);

        if ($txt !== '' && $this->conv->ventanaAbierta()) $this->texto($txt);

        $this->pasarAWil('ya eligió: te toca la orden de envío', false);
        return true;
    }

    /** Quita del mensaje la pregunta de la orden y todo lo que sigue. */
    public static function sinPreguntaDeOrden(string $msg): string
    {
        $corte = '/(📦\s*)?¡?Tenemos cobertura nacional|(📦\s*)?Para cotizarle el costo del env[ií]o|¿Desde (cu[aá]l|qu[eé]) municipio|¿De qu[eé] colonia'
            . '|Hay un [^.?\n]{1,60} en varios departamentos|Para enviarlo me regala|¿Se lo enviamos a nombre'
            . '|¿Cu[aá]ntos paquetes le enviamos|¿A qu[eé] n[uú]mero|¿A nombre de qui[eé]n|¿Me regala la direcci[oó]n'
            . '|¡Perfecto! 😊 En San Miguel|No encontr[eé] ese municipio|¿Cu[aá]l es la direcci[oó]n'
            . '|¡Perfecto! Para enviarlo/u';

        return trim((string) (preg_split($corte, $msg, 2)[0] ?? ''));
    }

    private function pasarAWil(string $motivo, bool $avisarAlCliente = true): void
    {
        if ($avisarAlCliente && $this->conv->ventanaAbierta()) {
            // Sin "Le comunico con un asesor": la plática sigue fluida y la
            // retomás vos. Solo se manda un cierre propio del caso (San Miguel,
            // corregir la orden).
            $cierre = trim((string) ($this->despedidaWil ?? ''));
            if ($cierre !== '') $this->texto($cierre);
        }

        // San Miguel (o donde entregues vos): la etiqueta, para encontrarlos.
        if ($this->f->dato('colonia')) {
            try {
                $nom = trim((string) config('asistente.entrega_propia.etiqueta'));
                $e = $nom !== '' ? \App\Models\WaEtiqueta::where('nombre', 'like', '%' . $nom . '%')->first() : null;
                if ($e) $this->conv->etiquetas()->syncWithoutDetaching([$e->id]);
            } catch (\Throwable $ex) {
            }
        }

        $this->f->estado = 'wil';
        $this->f->motivo = mb_substr($motivo, 0, 190);
        $this->f->save();

        // A la pestaña "🤖 Revisar", para que alguien del equipo lo atienda
        // (salvo que haya dicho que no: ahí no hay nada que hacer).
        $dijoNo = str_starts_with($motivo, 'dijo que no') || str_starts_with($motivo, 'no aceptó');
        if (! $dijoNo) {
            try {
                $rev = \App\Models\WaEtiqueta::porRol('asistente');
                if ($rev) $this->conv->etiquetas()->syncWithoutDetaching([$rev->id]);
            } catch (\Throwable $e) {
            }
        }

        // Si ya había elegido algo, va a Pedidos para que no se pierda. Y si
        // está contestando al aviso de "ya llegó" (de la última semana),
        // también: es un cliente que quiere comprar. Salvo que haya dicho que no.
        $dijoQueNo = str_starts_with($motivo, 'dijo que no') || str_starts_with($motivo, 'no aceptó');
        $respondeAviso = ! $dijoQueNo && static::avisoDespuesDe($this->conv, now()->subDays(7));
        $seEchoAtras = str_starts_with($motivo, 'cambió de idea');
        // (Antes también bastaba con que se le hubiera dicho una talla o que
        // eligiera una foto: casi todo terminaba en Pedidos aunque no comprara.
        // Wil: falsos positivos. Ahora a Pedidos solo cuando la clienta
        // confirma (Etiquetado), o si responde al aviso de "ya llegó". Los
        // demás quedan en 🤖 Revisar, que es donde se los pasa.)
        if (! $seEchoAtras && $respondeAviso) {
            static::$hablando = false;
            try {
                Etiquetado::marcarIntencion($this->conv);
            } catch (\Throwable $e) {
                // No importa: el aviso llega igual.
            } finally {
                static::$hablando = true;
            }
        }

        $this->avisarAlPanel();
    }

    /** Que suene y quede como sin leer. */
    private function avisarAlPanel(): void
    {
        try {
            $this->conv->refresh();
            $this->conv->sin_leer = max(1, (int) $this->conv->sin_leer);
            $this->conv->save();
        } catch (\Throwable $e) {
        }

        try {
            \App\Services\WebPush::avisarATodos();
        } catch (\Throwable $e) {
        }
    }

    private function marcarAgotado(): void
    {
        static::$hablando = false;
        try {
            Etiquetado::marcarAgotado($this->conv);
        } catch (\Throwable $e) {
        } finally {
            static::$hablando = true;
        }
    }

    // ════════════════════════════════════════════════════════════════════════
    // Catálogo
    // ════════════════════════════════════════════════════════════════════════

    /** Las tallas de la lista que hoy tienen existencia, en su orden. */
    private function tallasDisponibles(): array
    {
        static $cache = null;
        if ($cache !== null) return $cache;

        $conStock = $this->consultaBase()->get()
            ->map(fn ($s) => mb_strtoupper(trim((string) $s->size)))
            ->unique()->all();

        return $cache = array_values(array_filter(
            (array) config('asistente.tallas', []),
            fn ($t) => in_array(mb_strtoupper($t), $conStock, true)
        ));
    }

    private function consultaBase()
    {
        $fuera = (array) config('asistente.excluir_categorias', []);

        return ProductSize::with('product')
            ->where('price', '>', 0)
            ->where('quantity', '>', 0)
            ->whereHas('product', function ($q) use ($fuera) {
                $q->where('active', true);
                if ($fuera) {
                    $q->where(fn ($w) => $w->whereNotIn('categoria', $fuera)->orWhereNull('categoria'));
                }
            });
    }

    private function esCalzoncito(string $nombre): bool
    {
        $n = Entender::normalizar($nombre);
        foreach ((array) config('asistente.palabras_calzoncito', []) as $p) {
            if (preg_match('/\b' . preg_quote(Entender::normalizar($p), '/') . 's?\b/', $n)) return true;
        }
        return false;
    }

    /** Los tipos que hay en esas tallas: ['calzoncito'], ['cinta'] o los dos. */
    private function tiposEn(array $tallas): array
    {
        $tipos = [];
        foreach ($this->presentaciones($tallas, 'ambos') as $s) {
            $tipos[$this->esCalzoncito((string) $s->product->name) ? 'calzoncito' : 'cinta'] = true;
        }
        return array_keys($tipos);
    }

    private function presentaciones(array $tallas, string $tipo)
    {
        try {
            $up = array_map(fn ($t) => mb_strtoupper($t), $tallas);

            return $this->consultaBase()->get()
                ->filter(fn ($s) => in_array(mb_strtoupper(trim((string) $s->size)), $up, true))
                ->filter(function ($s) use ($tipo) {
                    if ($tipo === 'ambos' || $tipo === '') return true;
                    $es = $this->esCalzoncito((string) $s->product->name);
                    return $tipo === 'calzoncito' ? $es : ! $es;
                })
                ->sortBy(fn ($s) => [array_search(mb_strtoupper(trim((string) $s->size)), $up), $s->product->orden ?? 0, (float) $s->price])
                ->values();
        } catch (\Throwable $e) {
            Log::warning('Asistente, presentaciones: ' . $e->getMessage());
            return collect();
        }
    }

    private function claveMostrado(): string
    {
        return implode('+', (array) $this->f->dato('tallas', [])) . '|' . $this->f->dato('tipo');
    }

    private function mostrada(string $id): ?array
    {
        foreach ((array) $this->f->dato('mostradas', []) as $o) {
            if ((string) $o['id'] === $id) return $o;
        }

        // Puede estar en el carrito de una vuelta anterior.
        $s = ProductSize::with('product')->find($id);

        return $s ? [
            'id' => (string) $s->id, 'nombre' => trim((string) $s->product?->name), 'talla' => trim((string) $s->size),
            'unidades' => (int) $s->unidades, 'precio' => (float) $s->price,
        ] : null;
    }

    /**
     * [renglones para el cliente, subtotal, renglones para la orden]. Los
     * precios se leen de nuevo de la base: si cambió un precio mientras
     * conversaban, vale el de ahora.
     */
    private function resumenCarrito(): array
    {
        $lineas = [];
        $orden = [];
        $subtotal = 0.0;

        foreach ((array) $this->f->dato('carrito', []) as $c) {
            $s = ProductSize::with('product')->find($c['id']);
            if (! $s || ! $s->product) continue;

            $cant = (int) $c['cant'];
            $sub  = (float) $s->subtotalPara($cant);
            $unit = (float) $s->price;
            $nombre = trim((string) $s->product->name);
            $talla  = trim((string) $s->size);

            $subtotal += $sub;

            $lineas[] = "• {$cant} × {$nombre} talla {$talla} — $" . number_format($sub, 2);

            $orden[] = abs($sub - $unit * $cant) < 0.01
                ? "{$cant} {$nombre} talla {$talla} $" . number_format($unit, 2) . ($cant > 1 ? ' ($' . number_format($sub, 2) . ')' : '')
                : "{$cant} {$nombre} talla {$talla} $" . number_format($sub, 2) . ' (oferta ' . (int) $s->combo_qty . ' por $' . number_format((float) $s->combo_price, 2) . ')';
        }

        return [$lineas, round($subtotal, 2), $orden];
    }

    /** La tarjeta de un producto: el mensaje con su enlace (WhatsApp arma la foto). */
    private function tarjeta(ProductSize $s, int $n, string $prefijo = ''): void
    {
        $p = $s->product;

        // Arriba y en negrita la talla (con su peso) y el tipo; el nombre de la
        // presentación va debajo. Es lo que la clienta mira para decidir.
        $talla = trim((string) $s->size);
        $peso  = $this->pesoDe($talla);

        // El nombre tal como lo escribieron en el admin puede traer espacios de
        // más ("…a los lados )"): se limpia para el cliente. Y si el nombre ya
        // dice el tipo ("Cinta de noche…"), no se repite "*Cinta*" encima.
        $nombre = $this->nombreLimpio((string) $p->name);
        $tipo   = $this->tipoDe((string) $p->name);
        $yaDice = mb_stripos($nombre, $tipo === 'Calzoncito' ? 'calzon' : 'cinta') !== false;

        $pie = "*Opción {$n}*\n"
            . '*Talla ' . $this->bonita($talla) . '*' . ($peso !== '' ? " ({$peso})" : '') . "\n"
            . ($yaDice ? "\n" : '*' . $tipo . "*\n\n")
            . $nombre . "\n";

        if ((int) ($s->unidades ?? 0) > 0) $pie .= '*Contiene:* ' . (int) $s->unidades . " unidades\n";

        $pie .= '*Precio:* $' . number_format((float) $s->price, 2) . "\n";

        if ($s->combo_qty > 0 && $s->combo_price > 0) {
            $pie .= '*Oferta:* ' . (int) $s->combo_qty . ' por $' . number_format((float) $s->combo_price, 2) . "\n";
        }

        try {
            $pie .= "\n*Mírelo aquí:*\n" . route('store.show', $p) . '?t=' . urlencode(trim((string) $s->size));
        } catch (\Throwable $e) {
        }

        // El saludo o un aviso, arriba de la primera foto en el mismo mensaje
        // (cada mensaje se cobra). Si quedara demasiado largo para el pie de
        // una foto (WhatsApp deja ~1024 letras), va aparte.
        if ($prefijo !== '') {
            if (mb_strlen($prefijo . "\n\n" . $pie) <= 1000) {
                $pie = $prefijo . "\n\n" . $pie;
            } else {
                $this->texto($prefijo);
            }
        }

        // Como FOTO grande, con los datos y el enlace abajo: la tarjetita del
        // enlace es tan chica que no se aprecia la presentación. WhatsApp
        // solo acepta JPG y PNG; con otra cosa, va como antes.
        $foto = config('asistente.presentacion_como_foto', true) ? $this->fotoDe($s) : null;

        if ($foto) {
            $m = WhatsappApi::enviarImagen($this->conv, $foto, $pie, null, true);

            // WhatsApp tarda en bajar la foto de nuestro sitio, y mientras
            // tanto los textos que salen después le ganan: el menú llegaba
            // arriba y la foto abajo. Se espera a que WhatsApp confirme que la
            // entregó antes de mandar lo siguiente.
            if ($m && $m->estado !== 'fallido') $this->esperarEntrega((int) $m->id);
        } else {
            $m = WhatsappApi::enviarTexto($this->conv, $pie, null, true);
        }

        // Qué presentación es cada foto: si la clienta le responde a una
        // ("este"), se sabe cuál eligió.
        if (! empty($m?->wa_message_id)) {
            $tarjetas = (array) $this->f->dato('tarjetas', []);
            $tarjetas[$m->wa_message_id] = (string) $s->id;
            $this->f->poner('tarjetas', array_slice($tarjetas, -30, null, true));
        }

        if (config('asistente.con_fotos_uso')) {
            foreach (array_slice($s->fotosUsoUrls(), 0, 3) as $u) {
                WhatsappApi::enviarImagen($this->conv, $u, null, null, true);
            }
        }
    }

    /** "Cinta" o "Calzoncito", según el nombre del producto. */
    /** El nombre del producto sin espacios de más: "(de pegar a los lados )" → "(de pegar a los lados)". */
    private function nombreLimpio(string $nombre): string
    {
        return trim(preg_replace(['/\s+/u', '/\(\s+/u', '/\s+\)/u'], [' ', '(', ')'], $nombre));
    }

    private function tipoDe(string $nombre): string
    {
        return $this->esCalzoncito($nombre) ? 'Calzoncito' : 'Cinta';
    }

    /** El peso de esa talla en libras, como se dice acá: "26–37 lb". Vacío si no está. */
    private function pesoDe(string $talla): string
    {
        $t = (string) (config('tallas_peso', [])[mb_strtoupper(trim($talla))] ?? '');

        if (preg_match('/(\d+\s*[–-]\s*\d+)\s*lb/u', $t, $m)) return trim($m[1]) . ' lb';

        return trim($t);
    }

    /**
     * La foto de la presentación, con dirección completa, o null si no tiene
     * o no es JPG/PNG. Primero la de la talla (el empaque exacto); si no, la
     * del producto.
     */
    private function fotoDe(ProductSize $s): ?string
    {
        $ruta = null;

        if (filled($s->image_upload ?? null)) {
            $ruta = '/storage/' . ltrim((string) $s->image_upload, '/');
        } elseif (filled($s->image ?? null)) {
            $ruta = \App\Models\Product::urlDe((string) $s->image);
        } elseif ($s->product) {
            $ruta = $s->product->imageUrl();
        }

        if (! $ruta) return null;

        $ext = strtolower(pathinfo((string) parse_url($ruta, PHP_URL_PATH), PATHINFO_EXTENSION));

        if (in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
            return str_starts_with($ruta, 'http') ? $ruta : url($ruta);
        }

        // WEBP u otro formato guardado acá: se saca una copia en JPG (una sola
        // vez; después se reutiliza) y se manda esa. Si no se puede, null y
        // la presentación sale como tarjeta.
        if (str_starts_with($ruta, '/storage/')) {
            $copia = $this->copiaJpg(substr($ruta, strlen('/storage/')), (int) $s->id);
            if ($copia) return url('/storage/' . $copia);
        }

        return null;
    }

    private function copiaJpg(string $relativa, int $id): ?string
    {
        try {
            $disco = \Illuminate\Support\Facades\Storage::disk('public');
            if (! $disco->exists($relativa)) return null;

            $destino = 'whatsapp/presentaciones/' . $id . '-' . substr(md5($relativa . '|' . $disco->lastModified($relativa)), 0, 12) . '.jpg';
            if ($disco->exists($destino)) return $destino;

            if (! function_exists('imagecreatefromstring') || ! function_exists('imagejpeg')) return null;

            $img = @imagecreatefromstring((string) $disco->get($relativa));
            if (! $img) return null;

            // Fondo blanco: con transparencia, el JPG quedaría con fondo negro.
            $w = imagesx($img);
            $h = imagesy($img);
            $plano = imagecreatetruecolor($w, $h);
            imagefill($plano, 0, 0, imagecolorallocate($plano, 255, 255, 255));
            imagecopy($plano, $img, 0, 0, 0, 0, $w, $h);

            ob_start();
            imagejpeg($plano, null, 88);
            $bytes = ob_get_clean();

            imagedestroy($img);
            imagedestroy($plano);

            if (! $bytes) return null;

            $disco->put($destino, $bytes);

            return $destino;
        } catch (\Throwable $e) {
            Log::warning('Asistente, foto a JPG: ' . $e->getMessage());
            return null;
        }
    }

    // ════════════════════════════════════════════════════════════════════════
    // Mandar
    // ════════════════════════════════════════════════════════════════════════

    /** Lo que queda para esperar fotos en este turno, en segundos. */
    private float $esperaRestante = 25.0;

    /**
     * Espera a que WhatsApp avise que entregó ese mensaje (el aviso llega por
     * el webhook y queda en el mensaje). Como mucho unos segundos por foto, y
     * un tope por turno: si el teléfono del cliente está apagado, el aviso no
     * llega nunca y no se puede quedar esperando para siempre.
     */
    private function esperarEntrega(int $id, float $max = 6.0): void
    {
        $inicio = microtime(true);
        $max = min($max, $this->esperaRestante);

        while ((microtime(true) - $inicio) < $max) {
            $estado = WaMensaje::whereKey($id)->value('estado');
            if (in_array($estado, ['entregado', 'leido', 'fallido'], true)) break;
            usleep(400000);
        }

        $this->esperaRestante = max(0.0, $this->esperaRestante - (microtime(true) - $inicio));
    }

    /** Completa {entrega}, {envio} y {promos} en las respuestas. */
    private function rellenar(string $r): string
    {
        $entrega = trim((string) \App\Models\Setting::get('envio_tiempo', '24 horas hábiles')) ?: '24 horas hábiles';
        $r = str_replace('{entrega}', $entrega, $r);
        $r = str_replace('{envio}', number_format((float) \App\Models\Setting::envio(), 2), $r);

        if (str_contains($r, '{promos}')) {
            $r = str_replace('{promos}', $this->promos(), $r);
        }

        return $r;
    }

    /** Las ofertas "3 por $25" que hay hoy en el catálogo, con existencia. */
    private function promos(): string
    {
        $lineas = [];

        try {
            foreach ($this->consultaBase()->get() as $s) {
                if ((int) $s->combo_qty > 1 && (float) $s->combo_price > 0 && $s->product) {
                    $lineas[] = '• Talla ' . trim((string) $s->size) . ' · ' . $this->tipoDe((string) $s->product->name)
                        . ' (' . trim((string) $s->product->name) . '): *' . (int) $s->combo_qty . ' por $' . number_format((float) $s->combo_price, 2) . '*';
                }
            }
        } catch (\Throwable $e) {
        }

        $lineas = array_values(array_unique($lineas));

        return $lineas
            ? "🎉 Estas son las promociones de hoy:\n" . implode("\n", array_slice($lineas, 0, 8))
            : 'En este momento no tenemos promociones activas, pero los precios ya son muy buenos 😊';
    }

    private function texto(string $t): void
    {
        $t = trim($t);
        if ($t === '') return;

        // Iba a mandar exactamente lo mismo que acaba de mandar (sin nada
        // en medio): no se repite; el chat queda para vos.
        try {
            $ult = \App\Models\WaMensaje::where('conversacion_id', $this->conv->id)
                ->where('direccion', 'saliente')->latest('id')->first(['texto', 'automatico', 'created_at']);
            if ($ult && $ult->automatico && trim((string) $ult->texto) === $t && $ult->created_at && $ult->created_at->gt(now()->subMinutes(15))) {
                // "Entonces hacen envío hasta acá, Ahuachapán" (6121 3200, 7542 8742):
                // vuelve a preguntar por el envío. En vez de repetir la leyenda
                // (y pasártelo), una vez se le confirma corto y se sigue.
                if (str_contains($t, 'envío más barato') && ! $this->f->dato('envio_reconfirmado')) {
                    $this->f->poner('envio_reconfirmado', true);
                    $t = 'Sí 😊 Hasta allá le llega. El envío es de *$' . number_format((float) \App\Models\Setting::envio(), 2) . '*, lleve lo que lleve 🚚';
                } else {
                    if ($this->f->estado !== 'wil') $this->pasarAWil('iba a repetir el mismo mensaje', false);
                    return;
                }
            }
        } catch (\Throwable $e) {
        }

        WhatsappApi::enviarTexto($this->conv, $t, null, true);

        // (Antes: decirle el envío ya la pasaba a Pedidos, aunque no volviera a
        // contestar. Wil: eso son falsos positivos. Ahora pasa a Pedidos
        // cuando ELLA contesta que sí después del envío; ver
        // Etiquetado::afirmaTrasEnvio.)
    }

    /** ¿Este texto es la leyenda del envío ("Solo $2.50, lleve lo que lleve")? */
    private function esLeyendaEnvio(string $t): bool
    {
        foreach ((array) config('asistente.respuestas', []) as $r) {
            $txt = (string) ($r['texto'] ?? '');
            if (! str_contains($txt, '{envio}')) continue;
            $ley = trim($this->rellenar($txt));
            if ($ley !== '' && str_contains($t, mb_substr($ley, 0, 40))) return true;
        }
        return false;
    }

    private function botones(string $cuerpo, array $botones): void
    {
        WhatsappApi::enviarBotones($this->conv, trim($cuerpo), $botones, true);
    }

    private function lista(string $cuerpo, string $boton, array $filas): void
    {
        WhatsappApi::enviarLista($this->conv, trim($cuerpo), $boton, $filas, true);
    }
}
