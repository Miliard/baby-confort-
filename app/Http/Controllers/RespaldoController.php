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
    public function mensajes(Request $r)
    {
        $clave = (string) env('RESPALDO_CLAVE', '');
        $dada  = (string) ($r->header('X-Respaldo-Clave') ?: '');
        if ($clave === '' || strlen($clave) < 16 || ! hash_equals($clave, $dada)) abort(404);

        $desde  = max(0, (int) $r->query('desde', 0));
        $limite = min(2000, max(50, (int) $r->query('limite', 1000)));
        $zona   = 'America/El_Salvador';
        $nombres = \App\Models\User::pluck('name', 'id');

        // Los de los últimos 2 minutos esperan a la próxima vuelta: así un audio
        // ya llega transcrito y una foto con su pie.
        $ms = WaMensaje::with('conversacion')
            ->where('id', '>', $desde)
            ->where('created_at', '<=', now()->subMinutes(2))
            ->orderBy('id')->limit($limite)
            ->get(['id', 'conversacion_id', 'direccion', 'tipo', 'texto', 'automatico', 'user_id', 'estado', 'created_at']);

        $out = $ms->map(function ($m) use ($zona, $nombres) {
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
            ];
        })->values();

        return response()->json([
            'ultimo_id' => $out->last()['id'] ?? $desde,
            'cuantos'   => $out->count(),
            'mensajes'  => $out,
        ], 200, ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'], JSON_UNESCAPED_UNICODE);
    }
}
