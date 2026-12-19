<?php

namespace App\Http\Controllers;

use App\Models\WaMensaje;
use Illuminate\Http\Request;

/**
 * La "puerta" del respaldo en la computadora de Wil. NO guarda nada: entrega
 * los mensajes que ya están en la base, de a tandas, desde el último que la
 * computadora ya tiene. Solo responde con la clave de RESPALDO_CLAVE (Railway).
 */
class RespaldoController extends Controller
{
    private function revisarClave(Request $r): void
    {
        $clave = (string) env('RESPALDO_CLAVE', '');
        $dada  = (string) ($r->header('X-Respaldo-Clave') ?: '');
        if ($clave === '' || strlen($clave) < 16 || ! hash_equals($clave, $dada)) abort(404);
    }

    /**
     * 🗄️ Copia completa de la base de datos, comprimida (.sql.gz), para la
     * computadora de Wil. Railway no hace respaldos de la base en este plan:
     * esta es la copia de seguridad de pedidos, guías, clientes y chats.
     *
     * Se arma al vuelo, tabla por tabla y de a tandas (no carga todo en
     * memoria), y se manda comprimida mientras se arma. Se deja afuera lo que
     * no sirve para recuperar nada: la caché, los candados y las sesiones.
     * Para restaurar: mysql -u USUARIO -p BASE < archivo.sql (después de descomprimir).
     */
    public function base(Request $r)
    {
        $this->revisarClave($r);
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');

        $fuera = ['cache', 'cache_locks', 'sessions'];
        $nombre = 'baby-confort-' . now('America/El_Salvador')->format('Y-m-d_Hi') . '.sql.gz';

        return response()->stream(function () use ($fuera) {
            $pdo = \Illuminate\Support\Facades\DB::connection()->getPdo();
            $z = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
            $out = function (string $t) use ($z) { echo deflate_add($z, $t, ZLIB_NO_FLUSH); };

            $out("-- Baby-Confort: copia de la base de datos\n-- " . now('America/El_Salvador')->toDateTimeString() . " (hora de El Salvador)\n\n");
            $out("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET UNIQUE_CHECKS=0;\n\n");

            $tablas = array_map(fn ($x) => array_values((array) $x)[0], \Illuminate\Support\Facades\DB::select("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'"));
            foreach ($tablas as $t) {
                if (in_array($t, $fuera, true)) continue;
                $crear = (array) \Illuminate\Support\Facades\DB::selectOne('SHOW CREATE TABLE `' . $t . '`');
                $out("DROP TABLE IF EXISTS `{$t}`;\n" . (array_values($crear)[1] ?? '') . ";\n\n");

                // De a 1000 filas, por la llave primaria si tiene "id" (rápido) o por desplazamiento.
                $tieneId = \Illuminate\Support\Facades\Schema::hasColumn($t, 'id');
                $ultimo = null; $desde = 0;
                while (true) {
                    $q = \Illuminate\Support\Facades\DB::table($t);
                    if ($tieneId) {
                        if ($ultimo !== null) $q->where('id', '>', $ultimo);
                        $filas = $q->orderBy('id')->limit(1000)->get();
                    } else {
                        $filas = $q->offset($desde)->limit(1000)->get();
                        $desde += 1000;
                    }
                    if ($filas->isEmpty()) break;
                    $vals = [];
                    foreach ($filas as $f) {
                        $f = (array) $f;
                        if ($tieneId) $ultimo = $f['id'];
                        $vals[] = '(' . implode(',', array_map(fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), $f)) . ')';
                    }
                    $cols = '`' . implode('`,`', array_keys((array) $filas->first())) . '`';
                    $out("INSERT INTO `{$t}` ({$cols}) VALUES\n" . implode(",\n", $vals) . ";\n");
                    if (count($vals) < 1000) break;
                    if (function_exists('ob_get_level') && ob_get_level() > 0) @ob_flush();
                    flush();
                }
                $out("\n");
            }
            $out("SET FOREIGN_KEY_CHECKS=1;\nSET UNIQUE_CHECKS=1;\n-- fin\n");
            echo deflate_add($z, '', ZLIB_FINISH);
        }, 200, [
            'Content-Type' => 'application/gzip',
            'Content-Disposition' => 'attachment; filename="' . $nombre . '"',
            'X-Accel-Buffering' => 'no',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Foto del momento de los chats: nombre, teléfono y en qué etiqueta está
     * cada uno (Pedidos, Preparados…). Entran los que tienen alguna etiqueta y
     * los que tuvieron mensajes en los últimos 7 días. Se pide entera cada vez.
     */
    public function etiquetas(Request $r)
    {
        $this->revisarClave($r);
        $zona = 'America/El_Salvador';

        $orden = \App\Models\WaEtiqueta::orderBy('orden')->pluck('nombre')->values()->all();

        $convs = \App\Models\WaConversacion::with('etiquetas')
            ->where('archivada', false)
            ->where(function ($q) {
                $q->whereHas('etiquetas')->orWhere('ultimo_mensaje_at', '>=', now()->subDays(7));
            })
            ->orderByDesc('ultimo_mensaje_at')->limit(5000)->get();

        $fichas = [];
        try {
            if (\App\Models\AsistenteFicha::hayTabla()) {
                $fichas = \App\Models\AsistenteFicha::whereIn('conversacion_id', $convs->pluck('id'))->get(['conversacion_id', 'estado', 'motivo'])->keyBy('conversacion_id');
            }
        } catch (\Throwable $e) {
        }

        $out = $convs->map(function ($c) use ($zona, $fichas) {
            $f = $fichas[$c->id] ?? null;
            return [
                'chat'      => $c->id,
                'tel'       => \App\Models\WaConversacion::telefonoCorto((string) $c->telefono),
                'nombre'    => trim((string) ($c->alias ?: $c->nombre)),
                'etiquetas' => $c->etiquetas->pluck('nombre')->values()->all(),
                'ultimo'    => $c->ultimo_mensaje_at?->timezone($zona)->format('Y-m-d H:i'),
                'sin_leer'  => (int) $c->sin_leer,
                'entregar'  => $c->entregar_el ? \Carbon\Carbon::parse($c->entregar_el)->format('Y-m-d') : null,
                'asistente' => $f ? trim($f->estado . ($f->estado === 'wil' && $f->motivo ? ': ' . $f->motivo : '')) : null,
            ];
        })->values();

        return response()->json([
            'generado'  => now($zona)->format('Y-m-d H:i:s'),
            'orden'     => $orden,
            'chats'     => $out,
            // 🕶 Segunda opinión en sombra sobre cada "eligió" (ver SombraElegir).
            'sombra'    => \App\Services\SombraElegir::lista(),
        ], 200, ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'], JSON_UNESCAPED_UNICODE);
    }

    /**
     * ⭐ La lista de prioridad que arma Claude en la computadora de Wil
     * (prioridades.json en la carpeta del respaldo). Se guarda tal cual y el
     * panel la muestra en la pestaña "⭐ Prioridad".
     * {generado, chats: [{tel, nivel (1 urgente · 2 importante · 3 normal), motivo}]}
     */
    public function prioridades(Request $r)
    {
        $this->revisarClave($r);
        $datos = $r->json()->all();
        $lista = [];
        foreach ((array) ($datos['chats'] ?? []) as $i => $c) {
            $tel = \App\Models\WaConversacion::telefonoCorto((string) ($c['tel'] ?? ''));
            if ($tel === '') continue;
            $conv = \App\Models\WaConversacion::where('telefono', 'like', '%' . $tel)->orderByDesc('ultimo_mensaje_at')->first(['id']);
            if (! $conv) continue;
            $lista[] = [
                'conv'   => (int) $conv->id,
                'nivel'  => max(1, min(3, (int) ($c['nivel'] ?? 3))),
                'motivo' => mb_substr(trim((string) ($c['motivo'] ?? '')), 0, 160),
                'orden'  => $i,
            ];
        }
        \Illuminate\Support\Facades\Cache::forever('prioridad:wil', [
            'generado' => now()->timestamp,
            'chats'    => $lista,
        ]);
        return response()->json(['ok' => true, 'guardados' => count($lista)]);
    }

    public function mensajes(Request $r)
    {
        $this->revisarClave($r);

        $desde  = max(0, (int) $r->query('desde', 0));
        $limite = min(2000, max(50, (int) $r->query('limite', 1000)));
        $zona   = 'America/El_Salvador';
        $nombres = \App\Models\User::pluck('name', 'id');

        // Los del último minuto esperan a la próxima vuelta: así un audio ya
        // llega transcrito y una foto con su pie. (Era 2 minutos; con el
        // respaldo cada minuto, 1 alcanza.)
        $ms = WaMensaje::with('conversacion')
            ->where('id', '>', $desde)
            ->where('created_at', '<=', now()->subMinute())
            ->orderBy('id')->limit($limite)
            ->get(['id', 'conversacion_id', 'direccion', 'tipo', 'texto', 'automatico', 'user_id', 'estado', 'created_at', 'responde_a']);

        // 📢 La "marca" de respuesta: a qué mensaje responde. Si ese mensaje no
        // está en ningún chat, casi seguro es la respuesta a un ESTADO.
        $citas = $ms->pluck('responde_a')->filter()->unique()->values();
        $conocidas = $citas->isEmpty() ? collect()
            : WaMensaje::whereIn('wa_message_id', $citas)->pluck('wa_message_id')->flip();

        $out = $ms->map(function ($m) use ($zona, $nombres, $conocidas) {
            $c = $m->conversacion;
            $quien = $m->direccion === 'entrante' ? 'CLIENTE'
                : ($m->automatico ? 'ASISTENTE' : 'TIENDA' . ($m->user_id && isset($nombres[$m->user_id]) ? '·' . trim(explode(' ', (string) $nombres[$m->user_id])[0]) : ''));
            return [
                'id'      => $m->id,
                'fecha'   => $m->created_at?->timezone($zona)->format('Y-m-d H:i:s'),
                'chat'    => $m->conversacion_id,
                'tel'     => $c ? \App\Models\WaConversacion::telefonoCorto((string) $c->telefono) : '',
                'nombre'  => $c ? trim((string) ($c->alias ?: $c->nombre)) : '',
                'quien'   => $quien,
                'tipo'    => $m->tipo,
                'texto'   => (string) $m->texto,
                'estado'  => $m->estado,
                'responde_a'      => $m->responde_a ?: null,
                'responde_estado' => $m->direccion === 'entrante' && filled($m->responde_a) && ! isset($conocidas[$m->responde_a]),
            ];
        })->values();

        return response()->json([
            'ultimo_id' => $out->last()['id'] ?? $desde,
            'cuantos'   => $out->count(),
            'mensajes'  => $out,
        ], 200, ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'], JSON_UNESCAPED_UNICODE);
    }
}
