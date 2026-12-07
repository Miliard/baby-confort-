<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * ⏱️ Medidor del panel de chat: cuánto tarda el servidor en cada clic, cuántas
 * consultas hace a la base de datos y cuáles son las más lentas.
 *
 * Solo mide y guarda las últimas 30 peticiones en caché (nada de clientes).
 * Se ve en /chat/rendimiento (solo el administrador). Sirve para saber qué
 * aligerar primero, en vez de adivinar.
 */
class Rendimiento
{
    private static bool $escuchando = false;
    private static bool $activo = false;
    private static float $inicio = 0.0;
    private static array $consultas = [];

    public static function empezar(): void
    {
        static::$activo = true;
        static::$inicio = microtime(true);
        static::$consultas = [];

        // Una sola vez por proceso: el servidor puede reutilizar el proceso
        // entre peticiones y no hay que sumar oyentes repetidos.
        if (! static::$escuchando) {
            static::$escuchando = true;
            try {
                DB::listen(function ($q) {
                    if (! static::$activo) return;
                    static::$consultas[] = [(float) $q->time, (string) $q->sql];
                });
            } catch (\Throwable $e) {
            }
        }
    }

    public static function terminar(string $accion): void
    {
        if (! static::$activo) return;
        static::$activo = false;

        try {
            $total = (microtime(true) - static::$inicio) * 1000;
            $sumaDb = array_sum(array_column(static::$consultas, 0));

            // Las consultas agrupadas por su forma (sin los números), para ver
            // cuál se repite muchas veces.
            $grupos = [];
            foreach (static::$consultas as [$ms, $sql]) {
                $k = mb_substr(preg_replace('/\b\d+\b/', '?', $sql), 0, 160);
                $grupos[$k] = [($grupos[$k][0] ?? 0) + 1, ($grupos[$k][1] ?? 0) + $ms];
            }
            uasort($grupos, fn ($a, $b) => $b[1] <=> $a[1]);
            $top = [];
            foreach (array_slice($grupos, 0, 8, true) as $sql => [$n, $ms]) {
                $top[] = round($ms) . ' ms · ' . $n . '× · ' . $sql;
            }

            $lista = (array) Cache::get('perf:panel', []);
            array_unshift($lista, [
                'cuando'    => now('America/El_Salvador')->format('H:i:s'),
                'accion'    => $accion,
                'total_ms'  => (int) round($total),
                'db_ms'     => (int) round($sumaDb),
                'consultas' => count(static::$consultas),
                'top'       => $top,
            ]);
            Cache::put('perf:panel', array_slice($lista, 0, 30), now()->addHours(6));
        } catch (\Throwable $e) {
        }
    }

    public static function ultimas(): array
    {
        return (array) Cache::get('perf:panel', []);
    }
}
