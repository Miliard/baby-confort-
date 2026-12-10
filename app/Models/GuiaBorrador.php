<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * Guías que se van armando en la pantalla "Crear guías", antes de bajar el Excel.
 * Se guardan en la base para que no se pierdan si se cae el internet, se reinicia
 * la página o se cambia de aplicación.
 */
class GuiaBorrador extends Model
{
    protected $table = 'guias_borrador';

    protected $fillable = [
        'nombre', 'telefono', 'telefono_recibe', 'direccion',
        'municipio', 'departamento', 'descripcion', 'cobrar', 'enviado_at',
        'user_id', 'lote', 'descargado_at',
    ];

    protected $casts = [
        'cobrar'        => 'decimal:2',
        'enviado_at'    => 'datetime',
        'descargado_at' => 'datetime',
        'lote'          => 'integer',
    ];

    /** ¿Todavía no se ha bajado? Entonces va en el lote que viene. */
    public function pendiente(): bool
    {
        return is_null($this->lote ?? null);
    }

    /** ¿La tabla ya tiene la columna de lotes? */
    public static function hayLotes(): bool
    {
        static $hay = null;

        if ($hay !== null) return $hay;

        try {
            $hay = Schema::hasTable('guias_borrador')
                && Schema::hasColumn('guias_borrador', 'lote');
        } catch (\Throwable $e) {
            $hay = false;
        }

        return $hay;
    }

    /** Las que van a salir en la próxima descarga. */
    public static function delProximoLote()
    {
        try {
            if (! Schema::hasTable('guias_borrador')) return collect();
            if (! static::hayLotes()) return static::orderByDesc('id')->get();

            return static::whereNull('lote')->orderByDesc('id')->get();
        } catch (\Throwable $e) {
            return collect();
        }
    }

    /** El número que le toca al próximo lote. */
    public static function proximoNumero(): int
    {
        try {
            if (! static::hayLotes()) return 1;

            return ((int) static::max('lote')) + 1;
        } catch (\Throwable $e) {
            return 1;
        }
    }

    public function autor(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'user_id');
    }

    /**
     * ¿Ya se le armó una guía a ese teléfono en los últimos días? (pendiente o
     * ya descargada en un lote). Sirve para avisar antes de mandar el mismo
     * pedido dos veces: pasó con una orden corregida (la primera y la
     * corregida salieron en dos envíos seguidos, dos guías de Express).
     * Compara los últimos 8 dígitos del teléfono del cliente y del que recibe.
     */
    public static function recientePara(?string $tel, ?string $telRecibe = null, int $horas = 72): ?self
    {
        try {
            $nums = [];
            foreach ([$tel, $telRecibe] as $t) {
                $d = substr(preg_replace('/\D/', '', (string) $t), -8);
                if (strlen($d) === 8) $nums[] = $d;
            }
            if (! $nums) return null;
            return static::where('created_at', '>=', now()->subHours($horas))
                ->where(function ($q) use ($nums) {
                    foreach (array_unique($nums) as $d) {
                        $q->orWhereRaw("REPLACE(REPLACE(REPLACE(telefono, ' ', ''), '-', ''), '+', '') LIKE ?", ['%' . $d])
                          ->orWhereRaw("REPLACE(REPLACE(REPLACE(COALESCE(telefono_recibe, ''), ' ', ''), '-', ''), '+', '') LIKE ?", ['%' . $d]);
                    }
                })
                ->orderByDesc('id')->first();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** "pendiente, va en el próximo envío" / "ya salió en el envío #12". */
    public function estadoCorto(): string
    {
        $lote = $this->lote ?? null;
        return $lote === null ? 'está en la cola, todavía sin enviar' : 'ya salió en el envío #' . $lote;
    }

    /**
     * Cuándo se armó, en hora de El Salvador y en formato de 12 horas.
     *
     * Hoy se dice la hora sola, ayer se dice "Ayer", y más atrás la fecha:
     * lo que uno necesita saber de una guía vieja es el día, no el minuto.
     */
    public function cuando(): string
    {
        $f = $this->created_at ?? null;
        if (! $f) return '';

        $local = $f->timezone(config('app.zona_local'));
        $hoy   = now()->timezone(config('app.zona_local'));
        $hora  = strtolower($local->format('g:i a'));

        if ($local->isSameDay($hoy))                   return $hora;
        if ($local->isSameDay($hoy->copy()->subDay())) return 'Ayer ' . $hora;

        return $local->format('d/m') . ' ' . $hora;
    }

    /**
     * El teléfono en dos grupos de cuatro, que es como se lee en El Salvador.
     *
     * "78258725" no se lee: se cuenta. "7825 8725" se lee de un golpe, y es
     * además como viene escrito en la guía y como lo dicta el cliente.
     */
    public function telefonoLegible(): string
    {
        $d = preg_replace('/\D/', '', (string) $this->telefono);

        if (strlen($d) === 11 && str_starts_with($d, '503')) $d = substr($d, 3);

        return strlen($d) === 8 ? substr($d, 0, 4) . ' ' . substr($d, 4) : ($d ?: '—');
    }

    /** Quién la armó. Null si es de antes de que se empezara a guardar. */
    public function quien(): ?string
    {
        try {
            return $this->autor?->name;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** ¿Ya se le mandó el enlace de rastreo a este cliente? */
    public function yaEnviado(): bool
    {
        return ! is_null($this->enviado_at ?? null);
    }

    /** Lista guardada (vacía si la tabla aún no existe). */
    public static function lista()
    {
        try {
            if (! Schema::hasTable('guias_borrador')) return collect();

            // Con el autor cargado de una vez: si no, la lista consulta la
            // tabla de usuarios una vez por guía.
            return Schema::hasColumn('guias_borrador', 'user_id')
                ? static::with('autor')->orderByDesc('id')->get()
                : static::orderByDesc('id')->get();
        } catch (\Throwable $e) {
            return collect();
        }
    }

    /**
     * Mensaje listo para pegarle al cliente apenas se arma la guía.
     * No lleva número de guía a propósito: el cliente rastrea con su teléfono,
     * así el mismo mensaje le sirve hoy y dentro de tres meses.
     */
    public static function mensajeCliente(array $fila): string
    {
        // Primera palabra que parezca un nombre de verdad.
        $primero = null;
        foreach (preg_split('/\s+/u', trim((string) ($fila['nombre'] ?? ''))) as $palabra) {
            $p = trim($palabra, " .,-");
            if (mb_strlen($p) >= 3 && preg_match('/^[\p{L}]+$/u', $p)) {
                $primero = \Illuminate\Support\Str::title($p);
                break;
            }
        }

        // Saludo
        $t = $primero
            ? "\u{A1}Hola {$primero}! \u{1F499}\n\n"
            : "\u{A1}Hola! \u{1F499}\n\n";

        // Lo que lleva: una línea por producto, no todo en un párrafo
        $productos = static::partirDescripcion($fila['descripcion'] ?? '');
        if ($productos) {
            $t .= "*Tu pedido:*\n";
            foreach ($productos as $p) {
                $t .= "\u{2022} {$p}\n";
            }
            $t .= "\n";
        }

        // Pago y entrega, cada dato en su renglón
        $cobrar = (float) ($fila['cobrar'] ?? 0);
        $t .= $cobrar > 0
            ? "*A pagar al recibir:* $" . number_format($cobrar, 2) . "\n"
            : "*Pago:* Ya est\u{E1} cancelado \u{2705}\n";

        $entrega = trim((string) \App\Models\Setting::get('envio_tiempo', '24 horas h\u{E1}biles')) ?: '24 horas hábiles';
        $t .= "*Entrega:* {$entrega}\n\n";

        // El enlace va solo en su renglón: si lleva emoji pegado, WhatsApp lo parte feo.
        $t .= "*Segu\u{ED} tu paquete aqu\u{ED}:*\n"
            . static::enlaceRastreo($fila['telefono'] ?? null, isset($fila['id']) ? (int) $fila['id'] : null) . "\n\n"
            . "Guard\u{E1} este enlace, te sirve para este pedido y para los que vengan \u{1F499}";

        return $t;
    }

    /**
     * Parte "2 Calzoncito Magic talla XXL, 1 paquete de 50 unidades" en líneas
     * separadas y limpia repeticiones tipo "cincuenta 50" que deja el dictado.
     */
    public static function partirDescripcion(?string $texto): array
    {
        $t = trim((string) $texto);
        if ($t === '') return [];

        $numeros = [
            'cincuenta' => '50', 'cuarenta' => '40', 'treinta' => '30', 'veinte' => '20',
            'diez' => '10', 'nueve' => '9', 'ocho' => '8', 'siete' => '7', 'seis' => '6',
            'cinco' => '5', 'cuatro' => '4', 'tres' => '3', 'dos' => '2', 'uno' => '1',
        ];

        // Se corta por salto de línea, coma, punto y coma o " + ".
        $partes = [];
        foreach (preg_split('/\r\n|\n|\r|\s*[,;]\s*|\s+\+\s+/u', $t) as $p) {
            // Quita viñetas o guiones que ya trajera el texto pegado.
            $p = preg_replace('/^[\s\-\x{2013}\x{2014}\x{00B7}\x{2022}*>»]+/u', '', (string) $p);
            $p = trim($p, " \t.\u{00A0}");
            if ($p === '') continue;

            // "cincuenta 50" → "50" (el dictado escribe el número dos veces)
            foreach ($numeros as $palabra => $cifra) {
                $p = preg_replace('/\b' . $palabra . '\s+' . $cifra . '\b/iu', $cifra, $p);
                $p = preg_replace('/\b' . $cifra . '\s+' . $palabra . '\b/iu', $cifra, $p);
            }

            $p = preg_replace('/\s{2,}/u', ' ', $p);
            $p = preg_replace('/\btalla\s+/iu', 'talla ', $p);
            $partes[] = \Illuminate\Support\Str::ucfirst($p);
        }

        return $partes;
    }

    /**
     * Enlace de rastreo de ESTE envío. Con el id de la guía, el cliente ve este
     * paquete y no el último que se le entregó (con solo el teléfono, un cliente
     * que repite veía su pedido anterior). Sin id, cae al teléfono.
     */
    public static function enlaceRastreo(?string $telefono, ?int $id = null): string
    {
        $base = route('store.rastreo.guia');
        if ($id) return $base . '?e=' . static::codigoEnvio($id);

        $d = preg_replace('/\D/', '', (string) $telefono);
        if (strlen($d) >= 8) $d = substr($d, -8);

        return strlen($d) === 8 ? $base . '?tel=' . $d : $base;
    }

    /** Código del enlace de un envío: "123-a1b2c3d4" (id + firma, para que no se adivine). */
    public static function codigoEnvio(int $id): string
    {
        return $id . '-' . substr(hash_hmac('sha256', 'envio-' . $id, (string) config('app.key')), 0, 8);
    }

    /** Lee el código del enlace. Devuelve la guía de la cola, o null si no vale. */
    public static function deCodigo(?string $codigo): ?self
    {
        if (! preg_match('/^(\d+)-([a-f0-9]{8})$/', trim((string) $codigo), $m)) return null;
        if (! hash_equals(static::codigoEnvio((int) $m[1]), $m[0])) return null;

        try {
            return static::find((int) $m[1]);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Convierte a arreglo simple, como lo espera el generador de Excel. */
    public function aFila(): array
    {
        return [
            'cuando'          => $this->cuando(),
            'quien'           => $this->quien(),
            'lote'            => $this->lote,
            'pendiente'       => $this->pendiente(),
            'tel_legible'     => $this->telefonoLegible(),
            'nombre'          => $this->nombre,
            'telefono'        => $this->telefono,
            'telefono_recibe' => $this->telefono_recibe,
            'direccion'       => $this->direccion,
            'municipio'       => $this->municipio,
            'departamento'    => $this->departamento,
            'descripcion'     => $this->descripcion,
            'cobrar'          => (float) $this->cobrar,
        ];
    }
}
