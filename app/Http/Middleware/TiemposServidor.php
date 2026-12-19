<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * ⏱️ Cuánto tarda el servidor en cada pedido (solo para quien inició sesión).
 *
 * Agrega el encabezado estándar "Server-Timing", que el navegador muestra en
 * las herramientas de desarrollo (Red → Tiempos) y que se puede leer con
 * performance.getEntriesByType('resource'). No cambia nada de lo que se ve:
 * es para medir dónde se va el tiempo y acelerar el panel con datos, no a ojo.
 *
 *   total  = desde que arrancó PHP hasta tener la respuesta
 *   db     = tiempo en la base de datos (y cuántas consultas)
 *   t1..t3 = las 3 consultas más lentas (solo la tabla, sin datos)
 */
class TiemposServidor
{
    public function handle(Request $request, Closure $next)
    {
        $n = 0; $ms = 0.0; $lentas = [];
        try {
            DB::listen(function ($q) use (&$n, &$ms, &$lentas) {
                $n++;
                $ms += (float) $q->time;
                $tabla = preg_match('/\bfrom\s+[`"]?(\w+)/i', (string) $q->sql, $m) ? $m[1] : 'otra';
                $lentas[] = [(float) $q->time, $tabla];
            });
        } catch (\Throwable $e) {
        }

        $resp = $next($request);

        try {
            if (! auth()->check()) return $resp;
            $inicio = defined('LARAVEL_START') ? LARAVEL_START : ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
            $total = (microtime(true) - $inicio) * 1000;
            usort($lentas, fn ($a, $b) => $b[0] <=> $a[0]);
            $partes = [
                'total;dur=' . round($total, 1),
                'db;dur=' . round($ms, 1) . ';desc="' . $n . ' consultas"',
            ];
            foreach (array_slice($lentas, 0, 3) as $i => [$t, $tabla]) {
                $partes[] = 't' . ($i + 1) . ';dur=' . round($t, 1) . ';desc="' . $tabla . '"';
            }
            $resp->headers->set('Server-Timing', implode(', ', $partes));
        } catch (\Throwable $e) {
        }

        return $resp;
    }
}
