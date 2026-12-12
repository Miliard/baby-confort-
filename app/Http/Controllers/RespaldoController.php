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
