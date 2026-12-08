<?php

namespace App\Services;

use App\Models\AsistenteFicha;
use App\Models\WaConversacion;
use App\Models\WaMensaje;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * 🔔 Recordatorio suave a la clienta que vio las tarjetas y se quedó callada.
 *
 * UNA sola vez por conversación (por cada vez que se le mandan tarjetas),
 * unas 3 horas después de su último mensaje y siempre dentro de las 24 horas
 * que WhatsApp deja escribir sin plantilla. Solo de día (7 a. m. a 8 p. m.).
 *
 * Solo a quien está atendiendo el asistente y le mandó las opciones. Si una
 * persona del equipo escribió en el chat, no: ahí lo llevan ustedes.
 *
 * Se apaga con SEGUIMIENTO=false en Railway.
 */
class Seguimiento
{
    public const TEXTO = '¿Le quedó alguna duda con las opciones? 😊 Con gusto le ayudo.';

    private const ESPERA_HORAS = 3;
    private const HASTA_HORAS  = 20;   // margen para no pasarse de las 24 h
    private const POR_VUELTA   = 10;

    /** Corre como mucho cada 5 minutos (lo llaman el panel y el webhook). */
    public static function siToca(): int
    {
        if (! filter_var(env('SEGUIMIENTO', true), FILTER_VALIDATE_BOOLEAN)) return 0;
        if (! config('asistente.activo')) return 0;
        if (! Cache::add('seguimiento:tick', 1, 300)) return 0;

        $h = (int) now('America/El_Salvador')->hour;
        if ($h < 7 || $h >= 20) return 0;

        $candado = Cache::lock('seguimiento:corriendo', 120);
        if (! $candado->get()) return 0;
        try {
            return static::correr();
        } catch (\Throwable $e) {
            Log::warning('Seguimiento: ' . $e->getMessage());
            return 0;
        } finally {
            $candado->release();
        }
    }

    private static function correr(): int
    {
        if (! AsistenteFicha::hayTabla()) return 0;

        $fichas = AsistenteFicha::where('estado', 'activo')
            ->where('updated_at', '>=', now()->subHours(self::HASTA_HORAS + 2))
            ->where('updated_at', '<=', now()->subHours(self::ESPERA_HORAS))
            ->orderBy('updated_at')->limit(80)->get();

        $n = 0;
        foreach ($fichas as $f) {
            if ($n >= self::POR_VUELTA) break;
            try {
                if (static::mandarSiCorresponde($f)) $n++;
            } catch (\Throwable $e) {
                Log::warning('Seguimiento chat ' . $f->conversacion_id . ': ' . $e->getMessage());
            }
        }
        return $n;
    }

    private static function mandarSiCorresponde(AsistenteFicha $f): bool
    {
        // Solo si se le mandaron las opciones y quedó en ese paso.
        if (! (array) $f->dato('fotos_enviadas', [])) return false;
        if ((string) $f->dato('dpaso') !== 'opciones') return false;
        if ($f->dato('carrito')) return false;   // ya eligió: eso lo lleva el asistente / Wil

        $conv = WaConversacion::find($f->conversacion_id);
        if (! $conv || $conv->archivada || ! $conv->ventanaAbierta()) return false;
        if (! \App\Services\Asistente\Asistente::numeroPermitido($conv)) return false;

        $ultCliente = WaMensaje::where('conversacion_id', $conv->id)->where('direccion', 'entrante')->orderByDesc('id')->first(['id', 'created_at']);
        if (! $ultCliente || ! $ultCliente->created_at) return false;
        $hace = $ultCliente->created_at->diffInMinutes(now());
        if ($hace < self::ESPERA_HORAS * 60 || $hace > self::HASTA_HORAS * 60) return false;

        // Después de su último mensaje: solo lo del asistente (nadie del equipo).
        $despues = WaMensaje::where('conversacion_id', $conv->id)->where('id', '>', $ultCliente->id)->get(['direccion', 'automatico', 'texto']);
        if ($despues->isEmpty()) return false;
        if ($despues->contains(fn ($m) => $m->direccion === 'saliente' && ! $m->automatico)) return false;
        // Ya se le mandó el recordatorio después de su último mensaje.
        if ($despues->contains(fn ($m) => trim((string) $m->texto) === self::TEXTO)) return false;

        // Tampoco si una persona escribió en el chat en las últimas 24 horas.
        if (WaMensaje::where('conversacion_id', $conv->id)->where('direccion', 'saliente')->where('automatico', false)
            ->where('created_at', '>=', now()->subDay())->exists()) return false;

        WhatsappApi::enviarTexto($conv, self::TEXTO, null, true);
        return true;
    }
}
