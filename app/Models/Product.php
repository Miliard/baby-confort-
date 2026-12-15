<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class Product extends Model
{
    protected $fillable = [
        'orden', 'name', 'brand', 'categoria', 'description', 'image', 'image_upload',
        'gallery', 'features', 'made_in', 'badge', 'oferta', 'stock_warning', 'active', 'siempre_disponible', 'destacado',
        'video_uso',
    ];

    /** Si cambió el video, el número de WhatsApp del viejo ya no sirve. */
    protected static function booted(): void
    {
        static::saving(function (Product $p) {
            if ($p->isDirty('video_uso') && \App\Models\WaConversacion::columnaExiste('products', 'video_media_id')) {
                $p->video_media_id = null;
                $p->video_media_at = null;
            }
        });

        // ♾️ Siempre disponible: todas sus tallas quedan con 999 (no se llevan
        // existencias). Al apagarlo, las cantidades quedan como estén.
        static::saved(function (Product $p) {
            try {
                if ($p->siempre_disponible ?? false) {
                    \App\Models\ProductSize::where('product_id', $p->id)->where('quantity', '<', 999)->update(['quantity' => 999]);
                }
            } catch (\Throwable $e) {
            }
        });
    }

    public function tieneVideo(): bool
    {
        return filled($this->video_uso ?? null);
    }

    /** El video en el sitio (para verlo en el panel). */
    public function videoUrl(): ?string
    {
        return $this->tieneVideo() ? url('/storage/' . ltrim((string) $this->video_uso, '/')) : null;
    }

    /**
     * El número del video en WhatsApp. Si no lo tiene o ya tiene 25 días, lo
     * sube (una vez) y lo guarda. null si no hay video o falló la subida.
     */
    public function videoMediaId(): ?string
    {
        if (! $this->tieneVideo()) return null;
        $vigente = $this->video_media_id && $this->video_media_at
            && \Carbon\Carbon::parse($this->video_media_at)->gt(now()->subDays(25));
        if ($vigente) return (string) $this->video_media_id;

        $ruta = storage_path('app/public/' . ltrim((string) $this->video_uso, '/'));
        if (! is_file($ruta)) return null;
        $id = \App\Services\WhatsappApi::subirMedia($ruta, 'video/mp4');
        if (! $id) return null;
        $this->forceFill(['video_media_id' => $id, 'video_media_at' => now()])->saveQuietly();
        return $id;
    }

    public const CATEGORIAS = [
        'bebe'        => 'Para bebé',
        'accesorios'  => 'Accesorios para bebé',
        'mujer'       => 'Para mujer',
        'adulto'      => 'Para adulto',
    ];

    public const ICONOS_CAT = [
        'bebe' => '👶', 'accesorios' => '🍼', 'mujer' => '🌸', 'adulto' => '🧑',
    ];

    // [slug => nombre] de TODAS las categorías. Lee de la tabla; si falla, usa las 4 por defecto.
    public static function categoriaLabels(): array
    {
        try {
            if (Schema::hasTable('categorias')) {
                $rows = Categoria::orderBy('orden')->orderBy('id')->pluck('nombre', 'slug')->all();
                if (! empty($rows)) return $rows;
            }
        } catch (\Throwable $e) {
        }
        return self::CATEGORIAS;
    }

    public static function categoriaLabel(?string $slug): ?string
    {
        if (! $slug) return null;
        return self::categoriaLabels()[$slug] ?? (self::CATEGORIAS[$slug] ?? $slug);
    }

    // Categorías activas para mostrar en la tienda (colección con ->slug, ->nombre, ->icono).
    // Si $soloSlugs se pasa, filtra a esas. Con fallback total a las 4 por defecto.
    public static function categoriasTienda(?array $soloSlugs = null)
    {
        try {
            if (Schema::hasTable('categorias') && Categoria::query()->exists()) {
                $q = Categoria::where('activo', true)->orderBy('orden')->orderBy('id');
                if ($soloSlugs !== null) $q->whereIn('slug', $soloSlugs);
                return $q->get();
            }
        } catch (\Throwable $e) {
        }

        return collect(self::CATEGORIAS)
            ->map(fn ($nombre, $slug) => (object) [
                'slug'   => $slug,
                'nombre' => $nombre,
                'icono'  => self::ICONOS_CAT[$slug] ?? '🛍️',
            ])
            ->when($soloSlugs !== null, fn ($c) => $c->filter(fn ($x) => in_array($x->slug, $soloSlugs)))
            ->values();
    }

    protected $casts = [
        'active'   => 'boolean',
        'gallery'  => 'array',
        'features' => 'array',
    ];

    public function sizes(): HasMany
    {
        return $this->hasMany(ProductSize::class);
    }

    public function precioDesde(): float
    {
        return (float) ($this->sizes->min('price') ?? 0);
    }

    // Convierte una ruta guardada o un link en URL utilizable
    public static function urlDe(?string $img): ?string
    {
        if (empty($img)) return null;
        return str_starts_with($img, 'http') ? $img : '/storage/' . ltrim($img, '/');
    }

    public function imageUrl(): ?string
    {
        // Si subiste una foto propia, se usa esa; si no, el link.
        if (!empty($this->image_upload)) return '/storage/' . ltrim($this->image_upload, '/');
        return static::urlDe($this->image);
    }

    // Todas las fotos: la principal + la galería
    public function galleryUrls(): array
    {
        $urls = [];
        // Bug corregido: si solo hay foto subida (image_upload) sin link, también cuenta como principal.
        if ($this->image || $this->image_upload) $urls[] = $this->imageUrl();
        foreach (($this->gallery ?? []) as $g) {
            $u = static::urlDe($g);
            if ($u) $urls[] = $u;
        }
        return $urls;
    }
}
