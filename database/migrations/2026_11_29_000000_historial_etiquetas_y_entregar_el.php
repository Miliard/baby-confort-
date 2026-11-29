<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 1. Historial de etiquetas: quién puso o quitó cada etiqueta y cuándo
 *    (Claribel, 25/11: el chat salió de Pedidos y nadie sabía por qué).
 * 2. Pedidos para otro día: "para el sábado" deja anotada la fecha de entrega
 *    y la víspera sale la alerta de mandarlo.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('wa_etiqueta_log')) {
            Schema::create('wa_etiqueta_log', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('conversacion_id')->index();
                $t->unsignedBigInteger('etiqueta_id');
                $t->string('accion', 8);                 // puso | quito
                $t->unsignedBigInteger('user_id')->nullable();
                $t->string('motivo', 190)->nullable();
                $t->timestamp('created_at')->nullable();
            });
        }

        if (Schema::hasTable('wa_conversaciones') && ! Schema::hasColumn('wa_conversaciones', 'entregar_el')) {
            Schema::table('wa_conversaciones', function (Blueprint $t) {
                $t->date('entregar_el')->nullable();
                $t->string('entregar_nota', 190)->nullable();
                $t->timestamp('entregar_desde')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_etiqueta_log');
        if (Schema::hasTable('wa_conversaciones') && Schema::hasColumn('wa_conversaciones', 'entregar_el')) {
            Schema::table('wa_conversaciones', function (Blueprint $t) {
                $t->dropColumn(['entregar_el', 'entregar_nota', 'entregar_desde']);
            });
        }
    }
};
