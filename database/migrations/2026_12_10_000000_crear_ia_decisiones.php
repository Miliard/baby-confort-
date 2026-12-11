<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 🔷 Lo que decide la IA en el rombo "¿escogió o solo pregunta?" (ver
 * SombraElegir). Antes se guardaba en la caché, que se borra en cada
 * actualización del servidor: se perdían los datos para medir.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ia_decisiones')) return;
        Schema::create('ia_decisiones', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('conversacion_id')->nullable()->index();
            $t->string('telefono', 20)->nullable();
            $t->string('cliente', 255)->nullable();
            $t->string('eligio', 160)->nullable();
            $t->boolean('pide')->nullable();
            $t->string('por_que', 255)->nullable();
            $t->string('modo', 10)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ia_decisiones');
    }
};
