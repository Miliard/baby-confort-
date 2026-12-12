<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ✍️ Descripciones y características más claras (con la información de
 * Aiwibi, en palabras sencillas) para 13 productos. Solo cambia
 * "description" y "features": precios, tallas, fotos y stock no se tocan.
 * El texto anterior queda guardado en "productos_texto_respaldo" por si se
 * quiere volver. Cada producto se busca por id Y por una palabra de su nombre
 * (si no coincide, no se toca).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('products')) return;
        $archivo = database_path('data/textos-productos-2026-12.json');
        if (! is_file($archivo)) return;

        if (! Schema::hasTable('productos_texto_respaldo')) {
            Schema::create('productos_texto_respaldo', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('product_id')->index();
                $t->text('description')->nullable();
                $t->json('features')->nullable();
                $t->timestamps();
            });
        }

        $hayFeatures = Schema::hasColumn('products', 'features');
        foreach (json_decode((string) file_get_contents($archivo), true) ?: [] as $p) {
            $prod = DB::table('products')->where('id', $p['id'])->first();
            if (! $prod) continue;
            $nombre = mb_strtolower(strtr((string) $prod->name, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n']));
            if (! str_contains($nombre, $p['clave'])) continue;

            DB::table('productos_texto_respaldo')->insert([
                'product_id'  => $prod->id,
                'description' => $prod->description ?? null,
                'features'    => $hayFeatures ? ($prod->features ?? null) : null,
                'created_at'  => now(),
                'updated_at'  => now(),
            ]);

            $cambios = ['description' => $p['description'], 'updated_at' => now()];
            if ($hayFeatures) $cambios['features'] = json_encode($p['features'], JSON_UNESCAPED_UNICODE);
            DB::table('products')->where('id', $prod->id)->update($cambios);
        }
    }

    public function down(): void
    {
        // Volver al texto anterior a mano desde productos_texto_respaldo.
    }
};
