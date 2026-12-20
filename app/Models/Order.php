<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class Order extends Model
{
    protected $fillable = [
        'customer_name', 'phone', 'address', 'municipio',
        'payment', 'subtotal', 'shipping', 'total', 'items', 'status',
        'guia', 'estado_envio', 'cupon', 'descuento', 'revendedor', 'comision',
    ];

    protected $casts = [
        'items'     => 'array',
        'subtotal'  => 'decimal:2',
        'shipping'  => 'decimal:2',
        'total'     => 'decimal:2',
        'descuento' => 'decimal:2',
        'comision'  => 'decimal:2',
    ];

    public const PAGOS = [
        'transferencia' => 'Transferencia bancaria',
        'efectivo'      => 'Efectivo (contra entrega)',
        'link'          => 'Link de pago',
    ];

    // Etapas de la barra de progreso
    public const ETAPAS = [
        1 => 'Pedido confirmado',
        2 => 'Recolectado',
        3 => 'En camino',
        4 => 'Entregado',
    ];

    // Devuelve la etapa actual (1-4). Si hay override manual lo usa; si hay guía,
    // lee el estado real de Express (Sistrack) con caché; si no, etapa 1.
    public function etapaEnvio(): int
    {
        if ($this->estado_envio) {
            return (int) $this->estado_envio;
        }
        return static::etapaDeGuia($this->guia);
    }

    // Lee el estado real de Express (Sistrack) a partir de una guía. Con caché.
    public static function etapaDeGuia(?string $guia): int
    {
        if (empty($guia)) {
            return 1;
        }

        // Sistema nuevo de Express: el estado llega por la API (o por el botón
        // "📦 Actualizar guías"). Si hace rato que no se consulta, se consulta ya.
        \App\Services\ExpressApi::sincronizarSiHaceFalta();
        if ($nuevo = \App\Models\GuiaEstado::de($guia)) {
            if ($nuevo->estado) return max(1, min(4, (int) $nuevo->etapa));
        }

        return Cache::remember('track_' . $guia, 120, function () use ($guia) {
            try {
                $raw = Http::timeout(8)->get('https://expresselsalvador.sistrack.net/track/' . $guia)->body();
                // Reemplaza etiquetas por espacios (para no partir "EN RUTA") y normaliza.
                $t = strtoupper(preg_replace('/<[^>]+>/', ' ', $raw));
                $t = strtr($t, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U']);
                $t = preg_replace('/\s+/', ' ', $t);

                // "ENTREGADO" (no "entrega", que aparece en "fecha estimada de entrega")
                if (str_contains($t, 'ENTREGADO')) return 4;
                foreach (['EN RUTA', 'EN CAMINO', 'CAMINO', 'PILOTO', 'REPARTO', 'TRANSITO', 'DISTRIBUCION', 'SALIO'] as $k) {
                    if (str_contains($t, $k)) return 3;
                }
                if (str_contains($t, 'RECOLECT') || str_contains($t, 'BODEGA') || str_contains($t, 'RECIBID')) return 2;
                return 1;
            } catch (\Throwable $e) {
                return 1;
            }
        });
    }

    public function urlRastreoExpress(): ?string
    {
        return static::urlCourier($this->guia);
    }

    /**
     * Página del courier para ver el detalle. Las guías del sistema nuevo de
     * Express no tienen página pública: se devuelve null y no se muestra el link.
     */
    public static function urlCourier(?string $guia): ?string
    {
        if (empty($guia)) return null;

        $nuevo = \App\Models\GuiaEstado::de($guia);
        // Guías del sistema nuevo: el link público de rastreo que da Express.
        if ($nuevo && $nuevo->estado) return $nuevo->url_publica ?: null;

        return 'https://expresselsalvador.sistrack.net/track/' . $guia;
    }

    // Lee el historial de actualizaciones (estado + fecha/hora) de Express. Con caché.
    // Devuelve un arreglo de ['estado' => ..., 'desc' => ..., 'fecha' => 'd/m/Y g:i A'], del más nuevo al más viejo.
    public static function historialDeGuia(?string $guia): array
    {
        if (empty($guia)) {
            return [];
        }

        if ($nuevo = \App\Models\GuiaEstado::de($guia)) {
            if ($nuevo->estado) return $nuevo->historialParaCliente();
        }

        return Cache::remember('trackhist_' . $guia, 120, function () use ($guia) {
            try {
                $raw   = Http::timeout(8)->get('https://expresselsalvador.sistrack.net/track/' . $guia)->body();
                $texto = preg_replace('/<[^>]+>/', ' ', $raw);
                $texto = preg_replace('/\s+/', ' ', $texto);

                $patron = '/(ENTREGADO|EN RUTA|EN CAMINO|EN TRANSITO|RECOLECTADO|EN BODEGA|CREADO|CANCELADO|DEVUELTO)\s+'
                        . '([A-Za-zÀ-ÿ ]{2,40}?)\s+(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/u';

                $eventos = [];
                $vistos  = [];
                if (preg_match_all($patron, $texto, $ms, PREG_SET_ORDER)) {
                    foreach ($ms as $m) {
                        $estado = trim($m[1]);
                        $desc   = trim($m[2]);
                        $iso    = "{$m[3]}-{$m[4]}-{$m[5]} {$m[6]}:{$m[7]}";
                        $clave  = $estado . '|' . $desc . '|' . $iso;
                        if (isset($vistos[$clave])) {
                            continue;
                        }
                        $vistos[$clave] = true;

                        try {
                            $fecha = \Illuminate\Support\Carbon::parse($iso)->format('d/m/Y g:i A');
                        } catch (\Throwable $e) {
                            $fecha = $iso;
                        }

                        $eventos[] = ['estado' => $estado, 'desc' => $desc, 'fecha' => $fecha];
                    }
                }

                return $eventos;
            } catch (\Throwable $e) {
                return [];
            }
        });
    }

    /**
     * Quita del nombre el listado de tallas, que confunde cuando ya se indica
     * la talla elegida. Ej: "Pañales Comfy Care Talla (P,M,G,XG) Paquete 50un."
     * queda como "Pañales Comfy Care Paquete 50un.".
     */
    public static function nombreSinTallas(string $nombre): string
    {
        $n = preg_replace('/\s*tallas?\s*\([^)]*\)/iu', '', $nombre);
        $n = preg_replace('/\s*\((?:\s*(?:P|M|G|S|L|XL|XXL|XXXL|XG|XXG|XXXG)\s*[,\/]\s*){2,}[^)]*\)/iu', '', $n);
        return trim(preg_replace('/\s{2,}/u', ' ', $n));
    }

    /** "Cinta Jumbo (pegar a los lados )" → "Cinta Jumbo"; sin emojis ni paréntesis. */
    public static function nombreCorto(string $nombre): string
    {
        $n = self::nombreSinTallas($nombre);
        $n = preg_replace('/\s*\([^)]*\)/u', '', $n);
        $n = preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}]/u', '', $n);
        $n = trim(preg_replace('/\s{2,}/u', ' ', $n), " .-\t");
        return $n !== '' ? $n : trim($nombre);
    }

    /** "XL" → "talla XL"; "PAQUETE · 180 ML (6 OZ)" → "180 ml (6 oz)"; "Única" → nada. */
    public static function tallaCorta(string $talla): string
    {
        $t = trim($talla);
        if ($t === '' || $t === '-' || preg_match('/^(u|ú)nic[oa]$/iu', $t)) return '';
        $t = trim(preg_replace('/^paquete\s*[·\-:]\s*/iu', '', $t));
        if (preg_match('/^(rn|s|m|l|g|xl|xxl|xxxl|xg|xxg|xxxg|\d+\s*a\s*\d+\s*a(ñ|n)os)$/iu', $t)) {
            return 'talla ' . (preg_match('/a(ñ|n)os/iu', $t) ? mb_strtolower($t) : mb_strtoupper($t));
        }
        // "S/M (3 UDS)", "180 ML (6 OZ)": unidades en minúscula, más fácil de leer.
        return preg_replace_callback('/\b(UDS|UD|ML|OZ|UNIDADES)\b/u', fn ($m) => mb_strtolower($m[1]), $t);
    }

    // Formato $: quita ".00" si es entero (8.5 -> $8.50, 17 -> $17)
    private function mnyWa($n): string
    {
        // $17 si es entero; si no, siempre con dos decimales ($2.50, no $2.5).
        $f = (float) $n;
        return '$' . (abs($f - round($f)) < 0.001 ? (string) (int) round($f) : number_format($f, 2, '.', ''));
    }

    // Mensaje de "Orden de Envío" para WhatsApp (el que le llega al negocio).
    public function mensajeWhatsApp(): string
    {
        $t  = "\u{1F4E6} Orden de Env\u{00ED}o: \u{1F69A}\n\n";
        $t .= "\u{2705} Nombre completo:\n{$this->customer_name}\n\n";
        $t .= "\u{2705} Direcci\u{00F3}n exacta:\n";
        $t .= "Municipio: {$this->municipio}\n";
        $t .= "{$this->address}\n\n";
        $t .= "\u{2705} Producto(s):\n";
        // Un renglón por producto, fácil de leer de un vistazo (Wil):
        //   • 1 × Cinta Jumbo — talla S — $23
        //   • 1 × Bolsas para leche materna — 180 ml (6 oz) — $6
        // Sin los paréntesis largos del nombre ni "TALLA: ÚNICO".
        foreach (($this->items ?? []) as $it) {
            $nombre = self::nombreCorto((string) ($it['producto'] ?? ''));
            $talla  = self::tallaCorta((string) ($it['talla'] ?? ''));
            $cant   = (int) ($it['cantidad'] ?? 1);

            $linea = "\u{2022} {$cant} \u{00D7} {$nombre}" . ($talla !== '' ? " \u{2014} {$talla}" : '')
                . " \u{2014} " . $this->mnyWa($it['precio'] ?? 0);
            if ($cant > 1) {
                $linea .= " c/u (" . $this->mnyWa($it['subtotal'] ?? 0) . ")";
            }
            $t .= $linea . "\n";
        }
        if ($this->descuento > 0) {
            $t .= "\n\u{1F3AB} Cup\u{00F3}n {$this->cupon}: -$" . number_format($this->descuento, 2, '.', '');
        }
        $t .= "\n\u{2705} Costo de env\u{00ED}o: $" . number_format($this->shipping, 2, '.', '') . "\n\n";
        $pago = self::PAGOS[$this->payment] ?? $this->payment;
        $t .= "\u{1F4B3} Forma de pago: {$pago}\n\n";
        $t .= "\u{1F4B0} Total a pagar: $" . number_format($this->total, 2, '.', '') . "\n\n";
        $t .= "\u{2728} \u{00A1}Gracias por tu preferencia! Tu pedido estar\u{00E1} en camino muy pronto.";
        return $t;
    }

    public function whatsappUrl(): string
    {
        return 'https://wa.me/' . config('babyconfort.whatsapp') . '?text=' . rawurlencode($this->mensajeWhatsApp());
    }

    // Mensaje corto para la alerta de Telegram al negocio.
    public function mensajeTelegram(): string
    {
        $lineas = collect($this->items ?? [])->map(function ($it) {
            $talla = trim((string) ($it['talla'] ?? ''));
            return "\u{2022} " . ($it['cantidad'] ?? '') . "x " . self::nombreSinTallas((string) ($it['producto'] ?? ''))
                . ($talla !== '' && $talla !== '-' ? "\n   \u{27A1} TALLA: " . mb_strtoupper($talla) : '')
                . " - $" . number_format($it['subtotal'] ?? 0, 2);
        })->implode("\n");

        $pago = self::PAGOS[$this->payment] ?? $this->payment;
        $desc = $this->descuento > 0
            ? "\n\u{1F3AB} Cup\u{00F3}n {$this->cupon}: -$" . number_format($this->descuento, 2)
            : '';

        return "\u{1F6D2} NUEVO PEDIDO #{$this->id}\n\n"
            . "\u{1F464} {$this->customer_name}\n"
            . "\u{1F4DE} {$this->phone}\n"
            . "\u{1F4CD} {$this->municipio}\n{$this->address}\n\n"
            . "{$lineas}{$desc}\n"
            . "\u{1F69A} Env\u{00ED}o: $" . number_format($this->shipping, 2) . "\n"
            . "\u{1F4B3} {$pago}\n"
            . "\u{1F4B0} TOTAL: $" . number_format($this->total, 2);
    }

    // Envía una alerta a Telegram si están configurados el token y el chat.
    public function notificarTelegram(): void
    {
        $token = trim((string) Setting::get('telegram_token', ''));
        $chat  = trim((string) Setting::get('telegram_chat', ''));
        if ($token === '' || $chat === '') return;

        try {
            Http::timeout(6)->get("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id' => $chat,
                'text'    => $this->mensajeTelegram(),
            ]);
        } catch (\Throwable $e) {
            // No interrumpir el pedido si Telegram falla.
        }
    }
}
