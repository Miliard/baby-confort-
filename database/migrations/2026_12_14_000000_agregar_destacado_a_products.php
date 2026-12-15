<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ✨ "Lo que lo hace especial": una línea corta por producto que va debajo del
 * precio cuando el asistente contesta un estado. Las toallitas Áloe ya
 * quedan con la de Wil.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('products')) return;
        if (! Schema::hasColumn('products', 'destacado')) {
            Schema::table('products', function (Blueprint $t) {
                $t->string('destacado')->nullable();
            });
        }
        DB::table('products')
            ->where('name', 'like', '%oallitas%')
            ->where(fn ($q) => $q->where('name', 'like', '%loe%')->orWhere('name', 'like', '%LOE%'))
            ->whereNull('destacado')
            ->update(['destacado' => 'Sin olor ni colorantes · 99.9% agua · Antialérgicas']);
    }

    public function down(): void
    {
        if (! Schema::hasTable('products') || ! Schema::hasColumn('products', 'destacado')) return;
        Schema::table('products', function (Blueprint $t) {
            $t->dropColumn('destacado');
        });
    }
};
