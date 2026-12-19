<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class ProductSize extends Model
{
    protected $fillable = ['product_id', 'size', 'price', 'price_before', 'weight', 'unidades', 'details', 'image', 'image_upload', 'fotos_uso', 'quantity', 'combo_qty', 'combo_price', 'video_uso'];

    protected $casts = [
        'price'       => 'decimal:2',
        'combo_price' => 'decimal:2',
        'quantity'    => 'integer',
        'unidades'    => 'integer',
        'fotos_uso'   => 'array',
    ];

    /**
     * Las fotos de cómo queda puesta esta talla, con dirección completa.
     *
     * Completa y no relativa porque Meta las va a buscar a nuestro sitio desde
     * afuera: con una ruta relativa no llegaría a ninguna parte.
     *
     * Solo se usan en el chat. La página no las muestra.
     */
    protected static function booted(): void
    {
        static::saved(fn () => static::$videosPorProducto = null);
        static::saving(function (ProductSize $s) {
            if ($s->isDirty('video_uso') && \App\Models\WaConversacion::columnaExiste('product_sizes', 'video_media_id')) {
                $s->video_media_id = null;
                $s->video_media_at = null;
            }
            // ♾️ Producto "siempre disponible": la talla nunca queda agotada.
            try {
                if ($s->product_id && \App\Models\Product::where('id', $s->product_id)->value('siempre_disponible') && (int) $s->quantity < 999) {
                    $s->quantity = 999;
                }
            } catch (\Throwable $e) {
            }
        });
    }

    /**
     * 🎬 La talla que tiene el video de cómo queda: esta, o si no, otra del
     * mismo producto (basta subirlo en una, como las fotos de uso).
     */
    /** product_id => la talla con video (se arma una vez por pedido). */
    private static ?array $videosPorProducto = null;

    public function videoFuente(): ?self
    {
        try {
            if (! \App\Models\WaConversacion::columnaExiste('product_sizes', 'video_uso')) return null;
            if (filled($this->video_uso ?? null)) return $this;
            if (! $this->product_id) return null;
            // Una sola consulta para todos los productos (antes era una por
            // cada talla: 50 consultas cada vez que se abría un chat).
            if (static::$videosPorProducto === null) {
                static::$videosPorProducto = [];
                foreach (static::whereNotNull('video_uso')->where('video_uso', '!=', '')->orderBy('id')->get() as $v) {
                    static::$videosPorProducto[$v->product_id] ??= $v;
                }
            }
            return static::$videosPorProducto[$this->product_id] ?? null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function tieneVideo(): bool
    {
        return (bool) $this->videoFuente();
    }

    public function videoUrl(): ?string
    {
        $f = $this->videoFuente();
        return $f ? url('/storage/' . ltrim((string) $f->video_uso, '/')) : null;
    }

    /** El número del video en WhatsApp (lo sube una vez; se renueva a los 25 días). */
    public function videoMediaId(): ?string
    {
        $f = $this->videoFuente();
        if (! $f) return null;
        if ($f->video_media_id && $f->video_media_at && \Carbon\Carbon::parse($f->video_media_at)->gt(now()->subDays(25))) {
            return (string) $f->video_media_id;
        }
        $ruta = storage_path('app/public/' . ltrim((string) $f->video_uso, '/'));
        if (! is_file($ruta)) return null;
        $id = \App\Services\WhatsappApi::subirMedia($ruta, 'video/mp4');
        if (! $id) return null;
        $f->forceFill(['video_media_id' => $id, 'video_media_at' => now()])->saveQuietly();
        return $id;
    }

    public function fotosUsoUrls(): array
    {
        $rutas = $this->fotos_uso;

        // Son fotos genéricas de cómo queda puesto: sirven para todas las
        // tallas del producto. Si esta talla no tiene, se usan las de otra
        // talla del mismo producto (basta subirlas en una sola).
        if ((! is_array($rutas) || ! $rutas) && $this->product_id) {
            try {
                $otra = static::where('product_id', $this->product_id)
                    ->where('id', '!=', $this->id)
                    ->whereNotNull('fotos_uso')
                    ->get(['id', 'fotos_uso'])
                    ->first(fn ($s) => is_array($s->fotos_uso) && $s->fotos_uso);
                if ($otra) $rutas = $otra->fotos_uso;
            } catch (\Throwable $e) {
            }
        }

        if (! is_array($rutas) || ! $rutas) return [];

        $urls = [];

        foreach ($rutas as $r) {
            $r = trim((string) $r);
            if ($r === '') continue;

            $urls[] = str_starts_with($r, 'http')
                ? $r
                : url('/storage/' . ltrim($r, '/'));
        }

        return $urls;
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    // Foto de la talla: si subiste una, se usa esa; si no, el link. Si no hay, null.
    public function imageUrl(): ?string
    {
        if (!empty($this->image_upload)) return '/storage/' . ltrim($this->image_upload, '/');
        if (!empty($this->image)) return str_starts_with($this->image, 'http') ? $this->image : '/storage/' . ltrim($this->image, '/');
        return null;
    }

    public function subtotalPara(int $cantidad): float
    {
        if ($this->combo_qty && $this->combo_qty > 0 && $this->combo_price) {
            $grupos = intdiv($cantidad, $this->combo_qty);
            $resto  = $cantidad % $this->combo_qty;
            return $grupos * (float) $this->combo_price + $resto * (float) $this->price;
        }
        return $cantidad * (float) $this->price;
    }
}
