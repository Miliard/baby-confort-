<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 📢 El "estado del día": qué producto publicó Wil en su estado de WhatsApp
 * (24 h). WhatsApp no le pasa al panel a qué estado responde el cliente, así
 * que se anota aquí para que el asistente sepa de qué le hablan.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('estados_dia')) return;
        Schema::create('estados_dia', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('product_id')->index();
            $t->string('nota', 160)->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->timestamp('expira_at')->index();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('estados_dia');
    }
};
