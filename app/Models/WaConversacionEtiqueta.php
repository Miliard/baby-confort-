<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Facades\DB;

/**
 * La unión chat ↔ etiqueta. Existe solo para anotar en el historial cada vez
 * que se pone o se quita una etiqueta: quién (el usuario del panel, o el
 * sistema) y por qué (el mensaje que la disparó, "a mano", el rastreo…).
 */
class WaConversacionEtiqueta extends Pivot
{
    protected $table = 'wa_conversacion_etiqueta';
    public $timestamps = false;
    public $incrementing = false;

    /** Lo que se está haciendo cuando cambia una etiqueta (lo llenan quienes etiquetan). */
    public static ?string $motivo = null;

    protected static function booted(): void
    {
        static::created(fn (self $p) => static::anotar($p, 'puso'));
        static::deleted(fn (self $p) => static::anotar($p, 'quito'));
    }

    private static function anotar(self $p, string $accion): void
    {
        try {
            if (! WaConversacion::columnaExiste('wa_etiqueta_log')) return;
            $uid = null;
            try { $uid = auth()->id(); } catch (\Throwable $e) {}
            DB::table('wa_etiqueta_log')->insert([
                'conversacion_id' => (int) $p->getAttribute('conversacion_id'),
                'etiqueta_id'     => (int) $p->getAttribute('etiqueta_id'),
                'accion'          => $accion,
                'user_id'         => $uid,
                'motivo'          => mb_substr((string) (static::$motivo ?? ($uid ? 'a mano en el panel' : 'automático')), 0, 190),
                'created_at'      => now(),
            ]);
        } catch (\Throwable $e) {
            // El historial es para mirar después: nunca frena el etiquetado.
        }
    }
}
