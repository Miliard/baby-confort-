<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Sin botón de enviar": al colaborador marcado se le quita el botón Enviar
 * del chat (y el Enter), así no puede mandar mensajes escritos por él. Sigue
 * pudiendo usar el catálogo con /talla, ver los chats y trabajar las guías.
 * Por defecto apagado: nadie pierde nada hasta que lo marques.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || Schema::hasColumn('users', 'sin_enviar')) return;
        Schema::table('users', function (Blueprint $t) {
            $t->boolean('sin_enviar')->default(false);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'sin_enviar')) return;
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('sin_enviar');
        });
    }
};
