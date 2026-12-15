<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/** 📢 Producto publicado en el estado de WhatsApp (vale 24 horas). */
class EstadoDia extends Model
{
    protected $table = 'estados_dia';
    protected $fillable = ['product_id', 'nota', 'user_id', 'expira_at'];
    protected $casts = ['expira_at' => 'datetime'];

    public function product(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public static function hayTabla(): bool
    {
        static $hay = null;
        if ($hay !== null) return $hay;
        try { return $hay = Schema::hasTable('estados_dia'); } catch (\Throwable $e) { return $hay = false; }
    }

    /** Los que siguen vivos, con su producto. */
    public static function activos()
    {
        if (! static::hayTabla()) return collect();
        try {
            return static::with('product.sizes')->where('expira_at', '>', now())->orderBy('id')->get()
                ->filter(fn ($e) => $e->product)->values();
        } catch (\Throwable $e) {
            return collect();
        }
    }

    /** "$15.00 · Celeste, Rosado · 🎁 3 por $9.00" con lo que tiene existencia. */
    public function resumenPrecio(): string
    {
        $p = $this->product;
        if (! $p) return '';
        $tallas = $p->sizes->filter(fn ($s) => (float) $s->price > 0 && (int) $s->quantity > 0);
        if ($tallas->isEmpty()) $tallas = $p->sizes->filter(fn ($s) => (float) $s->price > 0);
        if ($tallas->isEmpty()) return '';
        $precios = $tallas->pluck('price')->map(fn ($x) => (float) $x)->unique()->sort()->values();
        $txt = $precios->count() === 1
            ? '$' . number_format($precios[0], 2)
            : 'desde $' . number_format($precios[0], 2);
        $nombres = $tallas->pluck('size')->map(fn ($x) => trim((string) $x))
            ->reject(fn ($x) => in_array(mb_strtolower($x), ['única', 'unica', ''], true))->unique()->values();
        if ($nombres->isNotEmpty()) $txt .= ' · ' . $nombres->implode(', ');
        $combo = $tallas->first(fn ($s) => (int) $s->combo_qty > 1 && (float) $s->combo_price > 0);
        if ($combo) $txt .= "\n🎁 Promoción: " . (int) $combo->combo_qty . ' paquetes por $' . number_format((float) $combo->combo_price, 2);
        return $txt;
    }
}
