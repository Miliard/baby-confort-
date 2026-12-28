<?php

namespace App\Services;

use App\Models\WaConversacion;
use App\Models\WaMensaje;

/**
 * 👋 Cliente que vuelve a escribir (ya compró, o tiene el chat con vos) y el
 * asistente no lo atiende: antes se quedaba sin respuesta hasta que alguien
 * lo viera. Ahora se le saluda una vez, como lo hacés vos:
 *   "Hola" / "Buenos días"          → "¡Hola, buenas! 😊 ¿Cómo le podemos servir?"
 *   (siempre la pregunta; nunca "en un momento le atendemos": el cliente se iba)
 *
 * Solo si:
 *  - es SOLO un saludo ("Hola", "Buenas tardes"); si ya dijo lo que quiere, nada;
 *  - pasados 5 s (SALUDO_REGRESO_ESPERA) no escribió nada más ni contestó nadie;
 *  - el asistente NO tomó el mensaje (si lo toma, contesta él);
 *  - es el primer mensaje después de un rato (6 h sin nada en el chat);
 *  - no es un "gracias", "ok", reacción ni sticker;
 *  - nadie del equipo escribió en los últimos 30 minutos.
 * Se apaga con SALUDO_REGRESO=false.
 */
class SaludoRegreso
{
    public const HOLA     = '¡Hola, buenas! 😊 ¿Cómo le podemos servir?';
    public const ENSEGUIDA = '¡Hola, buenas! 😊 Con gusto, en un momento le atendemos.';

    public static function quizas(WaConversacion $conv, WaMensaje $mensaje, string $tipo, ?string $texto): void
    {
        if (! filter_var(env('SALUDO_REGRESO', true), FILTER_VALIDATE_BOOLEAN)) return;
        if (in_array($tipo, ['reaction', 'sticker', 'unsupported', 'location', 'contacts'], true)) return;

        $t = trim((string) $texto);
        if ($tipo === 'text' && ($t === '' || \App\Services\Asistente\Entender::esCortesia($t))) return;

        // Agradece, avisa que ya le llegó o manda el comprobante: no es para
        // "¿Cómo le podemos servir?" (sonaba a robot: "Ya vino mi paquete,
        // muchas gracias" → "¡Hola! ¿Cómo le podemos servir?").
        $nS = \App\Services\Asistente\Entender::normalizar($t);
        if (! str_contains($t, '?') && preg_match('/\b(gracias|comprobante|ya (me )?(vino|llego|llegaron|vinieron)|ya (lo |los )?recibi|ya (los |lo |las )?(retire|retiro|recogi|pase a (traer|retirar|recoger))|recibido|le (comparto|envio|mando) (el )?(comprobante|pago)|ya le (pague|transferi|deposite))\b/', $nS)) return;
        // Pregunta por su pedido ("¿cuándo recibo el pedido?", "¿ya viene mi
        // paquete?") (7051 5282): "¿Cómo le podemos servir?" no le contesta
        // nada. Se queda en Sin leer para que lo veas vos.
        if (preg_match('/\b(mi|el|su|del) (pedido|paquete|orden|encargo)\b|\b(cuando|a que hora|que dia|ya)\b.*\b(llega|llegan|llegaria|recib\w*|viene|vienen|traen|entregan|mandan|envian)\b/', $nS)) return;
        if ($tipo === 'image' && $t === '') {
            // Una foto sola (comprobante, captura): la ve el equipo.
            return;
        }

        // Cadena o enlace raro (spam): nada.
        if (preg_match('/https?:\/\//i', $t) && ! preg_match('/baby-?confort/i', $t)) return;

        // Solo un saludo de verdad ("Hola", "Buenas tardes"). Si ya dijo lo que
        // quiere ("quiero el mismo pedido XL pero una talla menos"), el "¿Cómo le
        // podemos servir?" sobra y suena a que no lo leímos (Wil): no se manda.
        $nS0 = \App\Services\Asistente\Entender::normalizar($t);
        if ($tipo !== 'text' || ! preg_match('/^(hola+|ola|buen(o|a)?s?( dias| tardes| noches)?|buenas|buen dia|que tal|hola buen(o|a)s?( dias| tardes| noches)?|hola que tal|saludos|disculpe|hola disculpe)(\s+(hola|buenas|buen dia|buenos dias|buenas tardes|buenas noches|que tal|como esta|como estan|bendiciones|disculpe))*\s*$/', $nS0)) return;

        try {
            // El mensaje anterior del chat (de quien sea): tiene que haber pasado
            // un rato. Lo que el cliente escribió en el último minuto (un "Hola"
            // y enseguida "Buenas tardes") cuenta como el mismo arranque.
            $anterior = WaMensaje::where('conversacion_id', $conv->id)->where('id', '<', $mensaje->id)
                ->where(fn ($q) => $q->where('direccion', '!=', 'entrante')->orWhere('created_at', '<', now()->subMinute()))
                ->orderByDesc('id')->first(['id', 'created_at']);
            if (! $anterior) return;   // cliente nuevo: lo atiende el asistente (o la bienvenida)
            $horas = (int) env('SALUDO_REGRESO_HORAS', 6);
            if ($anterior->created_at && $anterior->created_at->gt(now()->subHours($horas))) return;

            // Alguien del equipo escribió hace poco: ya lo están atendiendo.
            if (WaMensaje::where('conversacion_id', $conv->id)->where('direccion', 'saliente')
                ->where('automatico', false)->where('created_at', '>=', now()->subMinutes(30))->exists()) return;
            // Ya venían hablando con alguien del equipo en las últimas 24 h y no
            // es un saludo ("Mire, ¿y eso lo tiene usted?"): un "¡Hola! ¿Cómo le
            // podemos servir?" ahí suena a robot. Se deja para el equipo.
            $equipoHoy = WaMensaje::where('conversacion_id', $conv->id)->where('direccion', 'saliente')
                ->where('automatico', false)->where('created_at', '>=', now()->subDay())->exists();
        } catch (\Throwable $e) {
            return;
        }

        $n = \App\Services\Asistente\Entender::normalizar($t);
        $soloSaludo = $tipo === 'text'
            && preg_match('/^(hola+|ola|buen(o|a)?s?( dias| tardes| noches)?|buenas|buen dia|que tal|hola buen(o|a)s?( dias| tardes| noches)?|hola que tal|saludos|disculpe|hola disculpe)(\s+(hola|buenas|buen dia|buenos dias|buenas tardes|buenas noches|que tal|como esta|como estan|bendiciones|disculpe))*\s*$/', $n);

        if (! empty($equipoHoy) && ! $soloSaludo) return;

        // Siempre la pregunta (Wil): "en un momento le atendemos" hace que el
        // cliente se vaya del chat; "¿cómo le podemos servir?" lo deja
        // escribiendo lo que ocupa, y cuando alguien entra ya está dicho.
        $cuerpo = self::HOLA;
        $msgId  = $mensaje->id;

        app()->terminating(function () use ($conv, $cuerpo, $msgId) {
            try {
                // Primero se espera a que termine de escribir (5 s). Si mandó
                // algo más ("Hola" → "quiero el mismo pedido"), decide ese
                // mensaje: si ya dice lo que quiere, no se saluda.
                sleep((int) env('SALUDO_REGRESO_ESPERA', 5));
                if (WaMensaje::where('conversacion_id', $conv->id)->where('direccion', 'entrante')
                    ->where('id', '>', $msgId)->exists()) return;
                // Mientras tanto contestó alguien del equipo: tampoco.
                if (WaMensaje::where('conversacion_id', $conv->id)->where('direccion', 'saliente')
                    ->where('id', '>', $msgId)->exists()) return;

                \App\Models\WaMensaje::$noMarcarLeido = true;
                try { WhatsappApi::enviarTexto($conv, $cuerpo, null, true); } finally { \App\Models\WaMensaje::$noMarcarLeido = false; }
            } catch (\Throwable $e) {
            }
        });
    }
}
