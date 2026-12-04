<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 🎬 El video de cómo queda va en la presentación (la talla), igual que las
 * fotos de uso: se sube en una talla y sirve para todas las del producto.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('product_sizes') || Schema::hasColumn('product_sizes', 'video_uso')) return;
        Schema::table('product_sizes', function (Blueprint $t) {
            $t->string('video_uso')->nullable();
            $t->string('video_media_id')->nullable();
            $t->timestamp('video_media_at')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('product_sizes') || ! Schema::hasColumn('product_sizes', 'video_uso')) return;
        Schema::table('product_sizes', function (Blueprint $t) {
            $t->dropColumn(['video_uso', 'video_media_id', 'video_media_at']);
        });
    }
};
