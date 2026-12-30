<?php

namespace App\Http\Controllers;

use App\Models\GuiaEstado;
use App\Models\GuiaFoto;
use App\Services\ExpressApi;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * 🖨️ Imprimir las etiquetas de Express desde el admin (Wil, 29/12).
 *
 * Express entrega la etiqueta en PDF por su API (orders/{id}/label). Acá:
 *  - pdf($id):   la etiqueta de UNA guía, para abrir o imprimir directo;
 *  - lista():    las guías recientes con casillas y "🖨️ Imprimir" (una o todas),
 *                sin entrar a la página de Express ni descargar nada al teléfono.
 *
 * Solo guías nuestras (las que están en guia_estados). La clave de Express
 * nunca sale del servidor: el navegador pide el PDF a ESTE servidor.
 */
class EtiquetaController extends Controller
{
    /**
     * Cuáles ya se imprimieron (express_id => cuándo). Se guarda en el
     * servidor, no en cada teléfono: así el celular y la computadora ven lo
     * mismo. Se queda con lo de los últimos 20 días.
     */
    public static function impresas(): array
    {
        $m = json_decode((string) \App\Models\Setting::get('etiquetas_impresas', '{}'), true);
        return is_array($m) ? $m : [];
    }

    public static function marcarImpresa(int $id): void
    {
        try {
            $m = static::impresas();
            $m[(string) $id] = now()->timestamp;
            $limite = now()->subDays(20)->timestamp;
            $m = array_filter($m, fn ($t) => (int) $t >= $limite);
            \App\Models\Setting::put('etiquetas_impresas', json_encode($m));
        } catch (\Throwable $e) {
        }
    }

    /** El número interno de Express de una guía (para el botón 🖨️ de Crear guías). */
    public static function idDeGuia(?string $guia): ?int
    {
        if (blank($guia) || ! GuiaEstado::hayTabla()) return null;
        $id = GuiaEstado::where('guia', preg_replace('/\D/', '', (string) $guia))->value('express_id');
        return $id ? (int) $id : null;
    }

    public function pdf(int $id)
    {
        abort_unless(ExpressApi::configurada(), 503, 'Falta TNT_API_KEY en Railway.');
        abort_unless(GuiaEstado::hayTabla() && GuiaEstado::where('express_id', $id)->exists(), 404);

        // Diez minutos en caché: imprimir dos veces la misma no vuelve a pedirla.
        $pdf = Cache::remember('etiqueta:' . $id, 600, function () use ($id) {
            $modo = (string) \App\Models\Setting::get('tnt_api_modo', 'bearer');
            $res = Http::timeout(30)->withHeaders(ExpressApi::cabeceras($modo))
                ->get(ExpressApi::base() . '/orders/' . $id . '/label');
            if (! $res->successful() || ! str_contains((string) $res->header('Content-Type'), 'pdf')) {
                return null;
            }
            return base64_encode($res->body());
        });

        if (! $pdf) {
            Cache::forget('etiqueta:' . $id);
            abort(502, 'Express no entregó la etiqueta de esa guía. Probá de nuevo en un momento.');
        }

        $guia = (string) GuiaEstado::where('express_id', $id)->value('guia');

        // ?marcar=1 viene de los botones 🖨️ / ⬇️: queda como impresa.
        if (request()->boolean('marcar')) static::marcarImpresa($id);

        return response(base64_decode($pdf), 200, [
            'Content-Type'        => 'application/pdf',
            // ?descargar=1: baja el archivo (para abrirlo desde la app de la
            // impresora en el celular); si no, se abre en el visor.
            'Content-Disposition' => (request()->boolean('descargar') ? 'attachment' : 'inline')
                . '; filename="etiqueta-' . ($guia ?: $id) . '.pdf"',
            'Cache-Control'       => 'private, max-age=600',
        ]);
    }

    public function lista()
    {
        $filas = collect();
        $tz = 'America/El_Salvador';

        // 📅 UN solo día del calendario de El Salvador (12:00 am a 11:59 pm),
        // por la hora en que la guía se CREÓ EN EXPRESS desde el admin. Antes
        // era "últimos N días" contados hacia atrás desde ahora, y se colaban
        // guías del día anterior (Wil).
        try {
            $dia = \Illuminate\Support\Carbon::parse((string) request('dia', ''), $tz)->startOfDay();
        } catch (\Throwable $e) {
            $dia = now($tz)->startOfDay();
        }
        if (! request()->filled('dia')) $dia = now($tz)->startOfDay();
        $desde = $dia->copy()->setTimezone('UTC');
        $hasta = $dia->copy()->endOfDay()->setTimezone('UTC');

        if (GuiaEstado::hayTabla()) {
            $guiasDelDia = \App\Models\GuiaBorrador::whereNotNull('guia')->where('guia', '!=', '')
                ->whereBetween('express_at', [$desde, $hasta])
                ->orderBy('express_at')->get(['guia', 'express_at', 'nombre', 'telefono']);
            $porGuia = $guiasDelDia->keyBy(fn ($b) => preg_replace('/\D/', '', (string) $b->guia));

            $estados = GuiaEstado::whereNotNull('express_id')
                ->whereIn('guia', $porGuia->keys()->all())
                ->whereNotIn('estado', ['CANCELLED', 'CANCELED', 'DELETED'])
                ->get()
                // En el orden en que se crearon (como el lote).
                ->sortBy(fn ($e) => optional($porGuia->get($e->guia))->express_at)->values();

            $nombres = GuiaFoto::whereIn('guia', $estados->pluck('guia')->all())
                ->orderByDesc('id')->get(['guia', 'nombre', 'telefono'])->unique('guia')->keyBy('guia');

            $impresas = static::impresas();

            foreach ($estados as $e) {
                $g = $nombres->get($e->guia);
                $imp = $impresas[(string) $e->express_id] ?? null;
                $filas->push([
                    'impresa' => $imp ? \Illuminate\Support\Carbon::createFromTimestamp((int) $imp)->setTimezone($tz) : null,
                    'id'      => (int) $e->express_id,
                    'guia'    => $e->guia,
                    'cliente' => $e->nombre ?: ($g ? trim($g->nombre . ($g->telefono ? ' · ' . $g->telefono : '')) : ''),
                    'cod'     => $e->cod !== null ? (float) $e->cod : null,
                    'estado'  => GuiaEstado::traducir($e->estado)[1] ?? $e->estado,
                    'creada'  => ($b = $porGuia->get($e->guia)) && $b->express_at
                        ? \Illuminate\Support\Carbon::parse($b->express_at, 'UTC')->setTimezone($tz) : null,
                ]);
            }
        }

        return view('etiquetas', [
            'filas' => $filas,
            'dia'   => $dia,
            'hoy'   => now($tz)->toDateString(),
        ]);
    }
}
