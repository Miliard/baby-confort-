<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Los calzoncitos de natación (paquete de 10) van a Accesorios, como los
 * sueltos: en "Para bebé" el asistente los ofrecía junto a los pañales de
 * todos los días (salía "Opción 7: natación" en la talla L).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('products')) return;
        DB::table('products')->where('name', 'like', '%natación%')->orWhere('name', 'like', '%natacion%')
            ->update(['categoria' => 'accesorios']);
    }

    public function down(): void
    {
    }
};
