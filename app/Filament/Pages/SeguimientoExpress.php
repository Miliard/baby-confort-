<?php

namespace App\Filament\Pages;

use App\Models\GuiaEstado;
use App\Models\GuiaFoto;
use App\Models\Setting;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;

/**
 * Seguimiento de paquetes con el sistema nuevo de Express (Facilito / T&T).
 *
 * Consulta la API oficial de Express y muestra en qué va cada guía.
 */
class SeguimientoExpress extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-truck';
    protected static ?string $navigationLabel = 'Seguimiento Express';

    /** Grupo del menú solo en el panel admin (en Mensajes la barra va sin grupos). */
    public static function getNavigationGroup(): ?string
    {
        return \Filament\Facades\Filament::getCurrentPanel()?->getId() === 'admin' ? 'Envíos' : null;
    }

    protected static ?string $title = '📦 Seguimiento de paquetes';
    protected static ?int $navigationSort = 3;

    protected static string $view = 'filament.pages.seguimiento-express';

    /** Tarjeta elegida: filtra la lista (null = todas). */
    public ?string $filtro = null;

    public function filtrar(string $clave): void
    {
        $this->filtro = $this->filtro === $clave ? null : $clave;
    }

    /** Botón "🔄 Actualizar ahora": consulta la API oficial de Express. */
    public function actualizarAhora(): void
    {
        $r = \App\Services\ExpressApi::sincronizar(10);

        if ($r['ok']) {
            \Filament\Notifications\Notification::make()
                ->title('✅ ' . $r['revisadas'] . ' guías actualizadas desde Express')
                ->body('Entregadas: ' . $r['entregadas'] . ' · En ruta: ' . $r['en_ruta'] . ' · En bodega: ' . $r['bodega'])
                ->success()->send();
        } else {
            \Filament\Notifications\Notification::make()
                ->title('No se pudo actualizar')
                ->body($r['error'] ?? 'Error desconocido')
                ->danger()->send();
        }
    }

    /** Resultado de "🖨️ Probar etiqueta" (qué ofrece Express para imprimir). */
    public ?array $pruebaEtiqueta = null;

    /**
     * 🖨️ ¿Express entrega la etiqueta (PDF) por la API? Toma la guía más
     * reciente y: 1) mira qué campos de la orden parecen etiqueta/PDF/enlace,
     * 2) prueba las rutas típicas de etiqueta y anota qué devuelve cada una
     * (código y tipo de archivo). No guarda ni imprime nada; no muestra la key.
     */
    public function probarEtiqueta(): void
    {
        $r = ['guia' => null, 'campos' => [], 'rutas' => [], 'error' => null];

        try {
            if (! \App\Services\ExpressApi::configurada()) throw new \RuntimeException('Falta TNT_API_KEY en Railway.');

            $e = GuiaEstado::whereNotNull('express_id')->orderByDesc('id')->first();
            if (! $e) throw new \RuntimeException('Todavía no hay guías con número interno de Express. Tocá 🔄 Actualizar ahora primero.');
            $id = (int) $e->express_id;
            $r['guia'] = $e->guia . ' (orden ' . $id . ')';

            // 1) La orden: campos que suenan a etiqueta, PDF o enlace.
            $o = \App\Services\ExpressApi::llamar('GET', 'orders/' . $id);
            $orden = $o['json']['data']['order'] ?? $o['json']['data'] ?? $o['json']['order'] ?? $o['json'] ?? [];
            $buscar = function ($v, $ruta = '') use (&$buscar, &$r) {
                if (! is_array($v)) return;
                foreach ($v as $k => $x) {
                    $p = $ruta === '' ? (string) $k : $ruta . '.' . $k;
                    if (is_array($x)) { $buscar($x, $p); continue; }
                    if (preg_match('/label|etiqueta|pdf|print|guide|waybill|document|url|link|file/i', (string) $k)) {
                        $r['campos'][$p] = is_string($x) ? mb_substr($x, 0, 160) : $x;
                    }
                }
            };
            $buscar(is_array($orden) ? $orden : []);
            $r['campos']['(respuesta de la orden)'] = 'HTTP ' . $o['status'];

            // 2) Rutas típicas de etiqueta.
            $modo = (string) Setting::get('tnt_api_modo', 'bearer');
            $base = \App\Services\ExpressApi::base();
            foreach (["orders/$id/label", "orders/$id/labels", "orders/$id/pdf", "orders/$id/print",
                      "orders/$id/guide", "orders/$id/waybill", "orders/$id/document", "labels/$id",
                      "orders/$id/label?format=pdf", "orders/$id/label?size=4x6"] as $ruta) {
                try {
                    $res = \Illuminate\Support\Facades\Http::timeout(20)
                        ->withHeaders(\App\Services\ExpressApi::cabeceras($modo))
                        ->get($base . '/' . $ruta);
                    $tipo = (string) $res->header('Content-Type');
                    $r['rutas'][$ruta] = 'HTTP ' . $res->status() . ' · ' . ($tipo ?: 'sin tipo')
                        . ' · ' . strlen($res->body()) . ' bytes'
                        . (str_contains($tipo, 'json') ? ' · ' . mb_substr(preg_replace('/\s+/', ' ', $res->body()), 0, 160) : '');
                } catch (\Throwable $ex) {
                    $r['rutas'][$ruta] = 'error: ' . mb_substr($ex->getMessage(), 0, 120);
                }
            }
        } catch (\Throwable $ex) {
            $r['error'] = $ex->getMessage();
        }

        $this->pruebaEtiqueta = $r;
    }

    /**
     * Tarjetas iguales a las del Panel de Control de Express: cada estado en
     * su tarjeta (no juntados) y "Entregadas" solo las de HOY.
     */
    public const TARJETAS = [
        'CREATED'     => ['📝', 'Creadas'],
        'IN_WAREHOUSE'=> ['🏬', 'En bodega'],
        'ASSIGNED'    => ['👤', 'Asignadas'],
        'PICKED_UP'   => ['📦', 'Recolectadas'],
        'IN_TRANSIT'  => ['🚚', 'En ruta'],
        'POR_RECOGER' => ['🙋', 'Por recolectar'],
        'INCIDENT'    => ['⚠️', 'Incidencias'],
        'HOY'         => ['✅', 'Entregadas hoy'],
    ];

    /** Estado de Express → tarjeta. */
    protected static function tarjetaDe(?string $estado): ?string
    {
        $e = strtoupper((string) $estado);
        return match (true) {
            in_array($e, ['CREATED', 'PENDING'])                                    => 'CREATED',
            in_array($e, ['READY_FOR_PICKUP', 'PENDING_PICKUP'])                    => 'POR_RECOGER',
            in_array($e, ['IN_WAREHOUSE', 'RECEIVED'])                              => 'IN_WAREHOUSE',
            $e === 'ASSIGNED'                                                       => 'ASSIGNED',
            in_array($e, ['PICKED_UP', 'COLLECTED'])                                => 'PICKED_UP',
            in_array($e, ['IN_TRANSIT', 'OUT_FOR_DELIVERY', 'ON_ROUTE'])            => 'IN_TRANSIT',
            in_array($e, ['INCIDENT', 'FAILED'])                                    => 'INCIDENT',
            default                                                                 => null,
        };
    }

    public function getViewData(): array
    {
        $filas = collect();
        $resumen = array_fill_keys(array_keys(self::TARJETAS), 0);
        $entregadas30 = 0;
        $tz = 'America/El_Salvador';
        $hoy = now($tz)->toDateString();

        if (GuiaEstado::hayTabla()) {
            try {
                // Las borradas/anuladas en Express no se cuentan ni se listan.
                $estados = GuiaEstado::where('updated_at', '>=', now()->subDays(30))
                    ->whereNotNull('estado')
                    ->whereNotIn('estado', ['CANCELLED', 'CANCELED', 'DELETED'])
                    ->orderByDesc('cambio_at')->limit(300)->get();

                $nombres = GuiaFoto::whereIn('guia', $estados->pluck('guia')->all())
                    ->orderByDesc('id')->get(['guia', 'nombre', 'telefono'])->unique('guia')->keyBy('guia');

                $aiwibi = 0; $aiwibiCobro = 0.0;

                foreach ($estados as $e) {
                    $g = $nombres->get($e->guia);
                    $nombre = $e->nombre ?: ($g ? trim(($g->telefono ? $g->telefono . ' ' : '') . $g->nombre) : '');
                    $esAiwibi = (bool) preg_match('/AIWIB[IY]/iu', $nombre . ' ' . (string) $e->contenido);
                    $entregadaHoy = (int) $e->etapa >= 4 && $e->entregado_at
                        && $e->entregado_at->copy()->setTimezone($tz)->toDateString() === $hoy;
                    $tarjeta = (int) $e->etapa >= 4 ? ($entregadaHoy ? 'HOY' : 'ENTREGADA') : self::tarjetaDe($e->estado);

                    if ($esAiwibi) {
                        $aiwibi++;
                        $aiwibiCobro += (float) $e->cod;
                    }

                    // La lista muestra solo lo de la tarjeta elegida.
                    $pasa = match ($this->filtro) {
                        null     => true,
                        'AIWIBI' => $esAiwibi,
                        default  => $tarjeta === $this->filtro,
                    };

                    if ($pasa) {
                        $filas->push([
                            'guia'       => $e->guia,
                            'cliente'    => $nombre,
                            'estado'     => GuiaEstado::traducir($e->estado)[1],
                            'etapa'      => (int) $e->etapa,
                            'repartidor' => $e->repartidor,
                            'cuando'     => $e->cambio_at?->copy()->setTimezone($tz)->format('d/m g:i A'),
                            'cod'        => $e->cod !== null ? (float) $e->cod : null,
                            'aiwibi'     => $esAiwibi,
                        ]);
                    }

                    if ((int) $e->etapa >= 4) {
                        $entregadas30++;
                        if ($e->entregado_at && $e->entregado_at->copy()->setTimezone($tz)->toDateString() === $hoy) {
                            $resumen['HOY']++;
                        }
                    } elseif ($t = self::tarjetaDe($e->estado)) {
                        $resumen[$t]++;
                    }

                }

                // Primero lo que está en camino; las entregadas, al final.
                $filas = $filas->sortBy(fn ($f) => $f['etapa'] >= 4 ? 1 : 0)->values();
            } catch (\Throwable $e) {
                // sin datos todavía
            }
        }

        $ultimaApi = Setting::get('express_api_ultima');

        return [
            'aiwibi'       => $aiwibi ?? 0,
            'aiwibiCobro'  => round($aiwibiCobro ?? 0, 2),
            'filtro'       => $this->filtro,
            'ultimaApi'    => $ultimaApi ? Carbon::parse($ultimaApi)->setTimezone($tz)->format('d/m/Y g:i A') : null,
            'apiLista'     => \App\Services\ExpressApi::configurada(),
            'filas'        => $filas,
            'resumen'      => $resumen,
            'tarjetas'     => self::TARJETAS,
            'activas'      => array_sum($resumen) - $resumen['HOY'],
            'entregadas30' => $entregadas30,
            'hayTabla'     => GuiaEstado::hayTabla(),
        ];
    }
}
