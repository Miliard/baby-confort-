<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * El chat en vivo con Pusher (Channels), sin librerías extra: cuando entra o
 * sale un mensaje, se le avisa a Pusher y el panel abierto se actualiza en el
 * acto, en vez de preguntar cada 3 segundos si hay algo nuevo.
 *
 * Se enciende solo cuando están puestas en Railway las 4 variables:
 * PUSHER_APP_ID, PUSHER_APP_KEY, PUSHER_APP_SECRET y PUSHER_APP_CLUSTER.
 * Sin ellas todo sigue igual que antes (el panel pregunta cada 3 segundos).
 */
class PushEnVivo
{
    public const CANAL = 'private-panel-wa';

    public static function activo(): bool
    {
        return filled(env('PUSHER_APP_ID')) && filled(env('PUSHER_APP_KEY'))
            && filled(env('PUSHER_APP_SECRET')) && filled(env('PUSHER_APP_CLUSTER'));
    }

    public static function clave(): string
    {
        return (string) env('PUSHER_APP_KEY');
    }

    public static function cluster(): string
    {
        return (string) env('PUSHER_APP_CLUSTER');
    }

    /**
     * Le avisa al panel. Se manda DESPUÉS de contestar (no frena el webhook
     * de Meta ni el envío), y varios avisos del mismo pedido se juntan en uno.
     */
    public static function avisar(string $evento, array $datos = []): void
    {
        if (! static::activo()) return;

        static $pendientes = [];
        $primero = ! $pendientes;
        $pendientes[$evento] = $datos;
        if (! $primero) return;

        app()->terminating(function () use (&$pendientes) {
            foreach ($pendientes as $ev => $d) static::mandar($ev, $d);
            $pendientes = [];
        });
    }

    private static function mandar(string $evento, array $datos): void
    {
        try {
            $id = (string) env('PUSHER_APP_ID');
            $cuerpo = json_encode([
                'name'     => $evento,
                'channels' => [static::CANAL],
                'data'     => json_encode($datos),
            ]);
            $ruta = "/apps/{$id}/events";
            $q = [
                'auth_key'       => static::clave(),
                'auth_timestamp' => (string) time(),
                'auth_version'   => '1.0',
                'body_md5'       => md5($cuerpo),
            ];
            ksort($q);
            $qs = http_build_query($q);
            $q['auth_signature'] = hash_hmac('sha256', "POST\n{$ruta}\n{$qs}", (string) env('PUSHER_APP_SECRET'));

            Http::timeout(3)->withBody($cuerpo, 'application/json')
                ->post('https://api-' . static::cluster() . '.pusher.com' . $ruta . '?' . http_build_query($q));
        } catch (\Throwable $e) {
            // En vivo es una comodidad: si falla, el panel igual se entera
            // con su revisión de respaldo.
            Log::warning('Pusher: ' . $e->getMessage());
        }
    }

    /** La firma para que el navegador (ya con sesión) pueda escuchar el canal privado. */
    public static function firmar(string $socketId, string $canal): ?array
    {
        if (! static::activo() || $canal !== static::CANAL) return null;
        if (! preg_match('/^\d+\.\d+$/', $socketId)) return null;

        return ['auth' => static::clave() . ':' . hash_hmac('sha256', $socketId . ':' . $canal, (string) env('PUSHER_APP_SECRET'))];
    }
}
