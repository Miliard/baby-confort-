<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 📦 Los productos de aiwibi-sv.com que faltaban en la tienda (15), sacados
 * del products.json que guardó Wil. Entran APAGADOS (active = 0) y con stock
 * 0: Wil revisa precio, fotos y tallas en el admin y los enciende cuando
 * quiera. No se toca nada de lo que ya existe; si un nombre ya está, se salta.
 * Fotos: los enlaces de la página de Aiwibi (no se descargan).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('products') || ! Schema::hasTable('product_sizes')) return;
        $archivo = database_path('data/aiwibi-faltantes.json');
        if (! is_file($archivo)) return;
        $lista = json_decode((string) file_get_contents($archivo), true) ?: [];

        $colsP = Schema::getColumnListing('products');
        $colsS = Schema::getColumnListing('product_sizes');
        $orden = (int) (in_array('orden', $colsP, true) ? DB::table('products')->max('orden') : 0);

        foreach ($lista as $p) {
            if (DB::table('products')->where('name', $p['name'])->exists()) continue;

            $fila = [
                'name'        => $p['name'],
                'brand'       => $p['brand'] ?? 'Aiwibi',
                'categoria'   => $p['categoria'] ?? null,
                'description' => $p['description'] ?? null,
                'image'       => $p['image'] ?? null,
                'gallery'     => json_encode($p['gallery'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'active'      => 0,
                'orden'       => ++$orden,
                'created_at'  => now(),
                'updated_at'  => now(),
            ];
            $fila = array_intersect_key($fila, array_flip($colsP));
            $id = DB::table('products')->insertGetId($fila);

            foreach ($p['sizes'] ?? [] as $s) {
                $t = [
                    'product_id'  => $id,
                    'size'        => $s['size'],
                    'price'       => $s['price'],
                    'unidades'    => $s['unidades'] ?? null,
                    'quantity'    => 0,
                    'combo_qty'   => $s['combo_qty'] ?? null,
                    'combo_price' => $s['combo_price'] ?? null,
                    'created_at'  => now(),
                    'updated_at'  => now(),
                ];
                DB::table('product_sizes')->insert(array_intersect_key($t, array_flip($colsS)));
            }
        }
    }

    public function down(): void
    {
        // A propósito vacío: si ya los editaste, no se borran solos.
    }
};
