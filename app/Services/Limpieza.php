<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Limpieza de lo que se acumula solo y no sirve: NADA de clientes, chats,
 * pedidos ni guías.
 *
 *  · Caché vencida. La caché vive en MySQL (tabla "cache") y el panel escribe
 *    cada 3 segundos; lo vencido no se borra solo y la tabla crece sin fin.
 *  · Candados vencidos (cache_locks) y sesiones de hace más de 7 días.
 *  · Los registros binarios de MySQL (binlogs): MySQL anota CADA escritura y
 *    los guarda 30 días. Sin réplicas no sirven para nada y suelen ser lo que
 *    llena el disco de Railway. Se dejan solo los de las últimas 24 horas.
 *  · El laravel.log, si pasa de 20 MB, se queda con lo último.
 *
 * No hay programador de tareas levantado en Railway, así que corre desde el
 * latido del panel, como mucho cada 6 horas, después de contestar.
 */
class Limpieza
{
    public static function siToca(): void
    {
        try {
            if (! Cache::add('limpieza:corrio', 1, now()->addHours(6))) return;
        } catch (\Throwable $e) {
            return;
        }

        app()->terminating(function () {
            try { static::correr(); } catch (\Throwable $e) {
                Log::warning('Limpieza: ' . $e->getMessage());
            }
        });
    }

    /** @return array<string,int|string> qué se limpió */
    public static function correr(): array
    {
        @set_time_limit(120);
        $hecho = [];

        // Caché y candados vencidos, por tandas para no trabar la base.
        foreach (['cache' => 'expiration', 'cache_locks' => 'expiration'] as $tabla => $col) {
            $n = 0;
            try {
                for ($i = 0; $i < 30; $i++) {
                    $b = DB::table($tabla)->where($col, '<', time())->limit(20000)->delete();
                    $n += $b;
                    if ($b < 20000) break;
                }
            } catch (\Throwable $e) {
            }
            $hecho[$tabla] = $n;
        }

        // Sesiones viejas (las de ahora no se tocan: nadie pierde su sesión).
        try {
            $hecho['sessions'] = DB::table('sessions')->where('last_activity', '<', now()->subDays(7)->timestamp)->delete();
        } catch (\Throwable $e) {
        }

        // Binlogs: solo las últimas 24 horas, y que MySQL ya no guarde 30 días.
        try {
            DB::statement('PURGE BINARY LOGS BEFORE DATE_SUB(NOW(), INTERVAL 1 DAY)');
            $hecho['binlogs'] = 'purgados';
        } catch (\Throwable $e) {
            $hecho['binlogs'] = 'sin permiso: ' . mb_substr($e->getMessage(), 0, 80);
        }
        try {
            DB::statement('SET PERSIST binlog_expire_logs_seconds = 86400');
        } catch (\Throwable $e) {
            try { DB::statement('SET GLOBAL binlog_expire_logs_seconds = 86400'); } catch (\Throwable $e2) {}
        }

        // laravel.log de más de 20 MB: se queda con el último megabyte.
        try {
            $log = storage_path('logs/laravel.log');
            if (is_file($log) && filesize($log) > 20 * 1024 * 1024) {
                $fh = fopen($log, 'rb');
                fseek($fh, -1024 * 1024, SEEK_END);
                $cola = fread($fh, 1024 * 1024);
                fclose($fh);
                file_put_contents($log, "[log recortado el " . now() . "]\n" . $cola);
                $hecho['laravel.log'] = 'recortado';
            }
        } catch (\Throwable $e) {
        }

        Log::info('Limpieza hecha', $hecho);
        return $hecho;
    }

    /** Lo que ocupa cada cosa, en MB, para la página de espacio. */
    public static function espacio(): array
    {
        $r = ['tablas' => [], 'binlogs' => null, 'archivos' => []];

        try {
            $r['tablas'] = collect(DB::select(
                'SELECT table_name AS t, ROUND((data_length + index_length) / 1048576, 1) AS mb, table_rows AS filas
                   FROM information_schema.tables WHERE table_schema = DATABASE()
                  ORDER BY (data_length + index_length) DESC LIMIT 15'
            ))->map(fn ($x) => ['tabla' => $x->t, 'mb' => (float) $x->mb, 'filas' => (int) $x->filas])->all();
        } catch (\Throwable $e) {
        }

        try {
            $logs = DB::select('SHOW BINARY LOGS');
            $bytes = 0;
            foreach ($logs as $l) $bytes += (int) ($l->File_size ?? 0);
            $r['binlogs'] = ['archivos' => count($logs), 'mb' => round($bytes / 1048576, 1)];
        } catch (\Throwable $e) {
            $r['binlogs'] = ['error' => mb_substr($e->getMessage(), 0, 120)];
        }

        foreach (['storage/app' => storage_path('app'), 'storage/logs' => storage_path('logs')] as $nom => $dir) {
            $r['archivos'][$nom] = static::mbDe($dir);
        }

        return $r;
    }

    private static function mbDe(string $dir): float
    {
        $b = 0;
        try {
            if (! is_dir($dir)) return 0;
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) if ($f->isFile()) $b += $f->getSize();
        } catch (\Throwable $e) {
        }
        return round($b / 1048576, 1);
    }
}
