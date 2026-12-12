<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ♾️ "Siempre disponible": el producto se vende sin llevar existencias (Wil no
 * quiere estar metiendo cantidades). Sus tallas quedan con 999.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('products') || Schema::hasColumn('products', 'siempre_disponible')) return;
        Schema::table('products', function (Blueprint $t) {
            $t->boolean('siempre_disponible')->default(false);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('products') || ! Schema::hasColumn('products', 'siempre_disponible')) return;
        Schema::table('products', function (Blueprint $t) {
            $t->dropColumn('siempre_disponible');
        });
    }
};
