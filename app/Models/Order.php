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

    /**
     * La "Orden de Envío" con el MISMO formato que la que manda Wil desde el
     * chat (📦 *ORDEN DE ENVÍO* 🚚 · 👤 Nombre · 📱 Teléfono · 📍 Municipio ·
     * 🏠 Dirección · 🛍️ SU PEDIDO · 🚚 Envío · 💰 TOTAL A PAGAR). Así el
     * pedido de la página llega listo, por WhatsApp y por Telegram, sin
     * tener que acomodarlo.
     */
    public function mensajeWhatsApp(): string
    {
        $municipio = trim((string) $this->municipio);
        try {
            $M = \App\Services\Municipios::class;
            $antes = trim(explode(',', $municipio)[0]);
            if ($antes !== '' && ! str_contains($municipio, ',') && $M::existe($antes)) {
                $bueno = $M::nombreBueno($antes) ?: $antes;
                $depto = $M::departamentoSeguro($bueno);
                $municipio = $bueno . ($depto ? ', ' . $depto : '');
            }
        } catch (\Throwable $e) {
        }
        $dinero = fn ($n) => '$' . number_format((float) $n, 2, '.', '');

        $out = ["\u{1F4E6} *ORDEN DE ENV\u{00CD}O* \u{1F69A}", ''];
        $out[] = "\u{1F464} *Nombre:* " . trim((string) $this->customer_name);
        if (trim((string) $this->phone) !== '') $out[] = "\u{1F4F1} *Tel\u{00E9}fono:* " . trim((string) $this->phone);
        if ($municipio !== '') $out[] = "\u{1F4CD} *Municipio:* " . $municipio;
        $out[] = "\u{1F3E0} *Direcci\u{00F3}n:* " . trim(preg_replace('/\s*\R\s*/u', ', ', (string) $this->address));
        $out[] = '';
        $out[] = '━━━━━━━━━━━━━━';
        $out[] = "\u{1F6CD}\u{FE0F} *SU PEDIDO*";
        foreach (($this->items ?? []) as $it) {
            $nombre = self::nombreCorto((string) ($it['producto'] ?? ''));
            $talla  = self::tallaCorta((string) ($it['talla'] ?? ''));
            $cant   = max(1, (int) ($it['cantidad'] ?? 1));
            $sub    = (float) ($it['subtotal'] ?? ((float) ($it['precio'] ?? 0) * $cant));
            $out[] = "\u{2022} *{$cant} {$nombre}" . ($talla !== '' ? ' ' . $talla : '') . "* \u{2014} *" . $dinero($sub) . '*';
        }
        if ($this->descuento > 0) {
            $out[] = "\u{1F3AB} Cup\u{00F3}n {$this->cupon}: -" . $dinero($this->descuento);
        }
        $out[] = '━━━━━━━━━━━━━━';
        $out[] = '';
        $out[] = "\u{1F69A} Env\u{00ED}o: " . $dinero($this->shipping);
        $pago = self::PAGOS[$this->payment] ?? $this->payment;
        if (trim((string) $pago) !== '') $out[] = "\u{1F4B3} Forma de pago: {$pago}";
        $out[] = "\u{1F4B0} *TOTAL A PAGAR: " . $dinero($this->total) . '*';
        $out[] = '';
        $out[] = "\u{2728} \u{00A1}Gracias por tu preferencia! Tu pedido estar\u{00E1} en camino muy pronto.";
        return implode("\n", $out);
    }

    public function whatsappUrl(): string
    {
        return 'https://wa.me/' . config('babyconfort.whatsapp') . '?text=' . rawurlencode($this->mensajeWhatsApp());
    }

    // Aviso corto de Telegram; la orden va en un segundo mensaje, lista para copiar.
    public function mensajeTelegram(): string
    {
        return "\u{1F6D2} NUEVO PEDIDO #{$this->id} de la p\u{00E1}gina \u{00B7} {$this->phone}\n"
            . "\u{1F447} La orden de abajo ya va con el formato de siempre: copiala y pegala en el chat.";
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
            Http::timeout(6)->get("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id' => $chat,
                'text'    => $this->mensajeWhatsApp(),
            ]);
        } catch (\Throwable $e) {
            // No interrumpir el pedido si Telegram falla.
        }
    }
}
