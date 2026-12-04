<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 🎬 Un video por producto ("así queda puesto"). Se sube una vez a WhatsApp y
 * se reenvía por su número (video_media_id): mandarlo a 200 clientas no le
 * cuesta nada al servidor. El número dura 30 días; se renueva solo a los 25.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('products') || Schema::hasColumn('products', 'video_uso')) return;
        Schema::table('products', function (Blueprint $t) {
            $t->string('video_uso')->nullable();
            $t->string('video_media_id')->nullable();
            $t->timestamp('video_media_at')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('products') || ! Schema::hasColumn('products', 'video_uso')) return;
        Schema::table('products', function (Blueprint $t) {
            $t->dropColumn(['video_uso', 'video_media_id', 'video_media_at']);
        });
    }
};
