<?php

use App\Http\Controllers\OrderController;
use App\Http\Controllers\StoreController;
use Illuminate\Support\Facades\Route;

// Tienda: catálogo
Route::get('/', [StoreController::class, 'index'])->name('store.index');

// Página individual de un producto
Route::get('/producto/{product}', [StoreController::class, 'show'])->name('store.show');

// Colección por talla (todos los productos en esa talla)
Route::get('/talla/{talla}', [StoreController::class, 'talla'])->name('store.talla');

// Categoría (menú hamburguesa)
Route::get('/categoria/{cat}', [StoreController::class, 'categoria'])->name('store.categoria');

// Rastreo genérico por número de guía (para clientes que escriben directo)
Route::get('/rastreo', [StoreController::class, 'rastreoGuia'])->name('store.rastreo.guia');

// Página de seguimiento del pedido (barra de progreso)
Route::get('/rastreo/{order}', [StoreController::class, 'rastreo'])->name('store.rastreo');

// Página de "¡Gracias por tu pedido!" (post-compra)
Route::get('/gracias/{order}', [StoreController::class, 'gracias'])->name('store.gracias');

// Páginas de confianza
Route::get('/nosotros', [StoreController::class, 'nosotros'])->name('store.nosotros');
Route::get('/devoluciones', [StoreController::class, 'devoluciones'])->name('store.devoluciones');
Route::get('/privacidad', [StoreController::class, 'privacidad'])->name('store.privacidad');

// Mapa del sitio para buscadores (SEO)
Route::get('/sitemap.xml', [StoreController::class, 'sitemap'])->name('store.sitemap');
Route::get('/mensajes.json', [StoreController::class, 'mensajes'])->name('store.mensajes');

// Hoja imprimible de la remuneración (el navegador la guarda como PDF).
// Solo para quien esté dentro del panel.
Route::get('/remuneracion/imprimir', function (\Illuminate\Http\Request $request) {
    $desde = $request->query('desde') ?: null;
    $hasta = $request->query('hasta') ?: null;

    $m = \App\Models\CierreDia::remuneracion(
        $desde,
        $hasta,
        (float) ($request->query('comision') ?: 2.5),
        (float) ($request->query('porEnvio') ?: 3.40),
    );

    $periodo = ($desde || $hasta)
        ? 'Del ' . ($desde ? \Illuminate\Support\Carbon::parse($desde)->format('d/m/Y') : 'inicio')
          . ' al ' . ($hasta ? \Illuminate\Support\Carbon::parse($hasta)->format('d/m/Y') : 'hoy')
        : 'Todo el historial';

    return view('remuneracion-imprimir', compact('m', 'periodo'));
})->middleware(['web', 'auth'])->name('remuneracion.imprimir');

// Foto de vista previa para WhatsApp/Facebook, servida desde nuestro dominio.
Route::get('/og/producto/{product}/{talla?}', [\App\Http\Controllers\OgImageController::class, 'producto'])
    ->where('talla', '.*')->name('store.og');

// Atajo para los colaboradores: baby-confort.shop/whatsapp entra directo al
// inbox, sin pasar por el admin ni tener que recordar la dirección larga.
Route::redirect('/whatsapp', '/chat/whatsapp');
Route::redirect('/chat', '/chat/whatsapp');

// ─── WhatsApp ────────────────────────────────────────────────────────────────
// Meta llama a estas dos rutas, así que van SIN sesión y SIN CSRF: quien manda
// no es un navegador. La seguridad es la firma que se comprueba adentro.
Route::get('/webhook',  [\App\Http\Controllers\WhatsappWebhookController::class, 'verificar']);
Route::post('/webhook', [\App\Http\Controllers\WhatsappWebhookController::class, 'recibir'])
    ->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class]);

// El botón "Conectar mi WhatsApp". Esta sí es del navegador y del dueño, así
// que va con sesión y con CSRF.
Route::post('/whatsapp/conectar', [\App\Http\Controllers\WhatsappConexionController::class, 'guardar'])
    ->middleware(['web', 'auth'])->name('whatsapp.conectar');

// ─── Avisos al teléfono con la aplicación cerrada ────────────────────────────
// 🗄️ Respaldo de los chats en la computadora de Wil (con clave, sin sesión).
Route::get('/respaldo/mensajes', [\App\Http\Controllers\RespaldoController::class, 'mensajes'])
    ->middleware('throttle:60,1')->name('respaldo.mensajes');
Route::post('/respaldo/prioridades', [\App\Http\Controllers\RespaldoController::class, 'prioridades'])
    ->middleware('throttle:20,1')->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class, \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class])
    ->name('respaldo.prioridades');
Route::get('/respaldo/etiquetas', [\App\Http\Controllers\RespaldoController::class, 'etiquetas'])
    ->middleware('throttle:20,1')->name('respaldo.etiquetas');
// 🗄️ Copia completa de la base (.sql.gz), una vez al día desde la computadora de Wil.
Route::get('/respaldo/base', [\App\Http\Controllers\RespaldoController::class, 'base'])
    ->middleware('throttle:6,60')->name('respaldo.base');

Route::middleware(['web', 'auth'])->group(function () {
    Route::get('/chat/push-clave',   [\App\Http\Controllers\PushController::class, 'clave'])->name('push.clave');
    Route::post('/chat/suscribir',   [\App\Http\Controllers\PushController::class, 'suscribir'])->name('push.suscribir');
    Route::post('/chat/desuscribir', [\App\Http\Controllers\PushController::class, 'desuscribir'])->name('push.desuscribir');

    // La consulta el trabajador en segundo plano, que no manda el token de
    // formulario: va por GET justamente para no necesitarlo.
    Route::get('/chat/sin-leer', [\App\Http\Controllers\PushController::class, 'sinLeer'])->name('push.sinleer');

    // Todas las conversaciones en un archivo, sin datos personales, para
    // analizarlas y mejorar el asistente.
    Route::get('/chat/descargar-chats', [\App\Http\Controllers\ChatsExportController::class, 'descargar'])->name('chats.descargar');

    // A quién se le dijo "está agotado", con lo que pidió y su teléfono, para
    // avisarles cuando entre la mercadería.
    Route::get('/chat/descargar-agotados', [\App\Http\Controllers\AgotadosExportController::class, 'descargar'])->name('agotados.descargar');

    // Mandarles la plantilla de "ya llegó" de un solo botón.
    Route::get('/chat/avisar-agotados', [\App\Http\Controllers\AgotadosExportController::class, 'avisar'])->name('agotados.avisar');
    Route::post('/chat/avisar-agotados', [\App\Http\Controllers\AgotadosExportController::class, 'enviar'])->name('agotados.enviar');

    // Qué ocupa el disco (MySQL y archivos). Con ?limpiar=1 limpia ya lo que
    // se acumula solo (caché vencida, binlogs, sesiones viejas). Nada de clientes.
    Route::get('/chat/espacio', function (\Illuminate\Http\Request $r) {
        $hecho = $r->boolean('limpiar') ? \App\Services\Limpieza::correr() : null;
        return response()->json(['limpieza' => $hecho] + \App\Services\Limpieza::espacio(), 200, [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    })->name('chat.espacio');

    // ⭐ "Ordenar con IA": lee los sin leer por tandas (Haiku) y arma la pestaña
    // ⭐ Prioridad. Aparte del panel para no frenarlo. Solo el administrador.
    Route::get('/chat/ia-ordenar', function (\Illuminate\Http\Request $r) {
        $u = auth()->user();
        abort_if(! $u || (bool) ($u->solo_chat ?? false), 403);
        if (! \App\Services\IaOrdenar::disponible()) return response()->json(['error' => 'Falta ANTHROPIC_API_KEY en Railway'], 422);
        @set_time_limit(120);
        return response()->json($r->boolean('empezar') ? \App\Services\IaOrdenar::empezar() : \App\Services\IaOrdenar::tanda());
    })->middleware('throttle:60,1')->name('chat.iaordenar');

    // ⏱️ Cuánto tarda cada clic del panel en el servidor (últimas 30). Solo admin.
    Route::get('/chat/rendimiento', function () {
        $u = auth()->user();
        abort_if(! $u || (bool) ($u->solo_chat ?? false), 403);
        return response()->json(\App\Services\Rendimiento::ultimas(), 200, [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    })->name('chat.rendimiento');

    // 🚨 La IA clasifica los chats que esperan. Va APARTE del panel (Livewire):
    // la llamada a la IA tarda varios segundos y, dentro del panel, frenaba
    // cada clic que se daba mientras tanto. Solo el administrador.
    Route::get('/chat/ia-clasificar', function () {
        $u = auth()->user();
        if (! $u || (bool) ($u->solo_chat ?? false) || ! \App\Services\IaSugerencia::activa()
            || ! filter_var(env('IA_PANEL', false), FILTER_VALIDATE_BOOLEAN)) return response()->json(['pendientes' => 0, 'altas' => 0]);
        $n = \App\Services\IaPrioridad::clasificarPendientes(12);
        $altas = count(array_filter(\App\Services\IaPrioridad::ranking(), fn ($p) => $p['nivel'] === 'alta'));
        return response()->json(['clasificados' => $n, 'pendientes' => \App\Services\IaPrioridad::pendientes(), 'altas' => $altas]);
    })->middleware('throttle:40,1')->name('chat.iaclasificar');

    // Pusher: firma para que el panel (con sesión) escuche los avisos en vivo.
    Route::post('/chat/push-auth', function (\Illuminate\Http\Request $r) {
        $f = \App\Services\PushEnVivo::firmar((string) $r->input('socket_id'), (string) $r->input('channel_name'));
        return $f ? response()->json($f) : response()->json(['error' => 'no'], 403);
    })->name('chat.pushauth');

    // Cuántos mensajes mandó cada persona del equipo (los del teléfono no
    // tienen usuario y salen como "desde el teléfono"). ?dias=7 por defecto.
    Route::get('/chat/quien-contesta', function (\Illuminate\Http\Request $r) {
        $dias = max(1, min(90, (int) $r->query('dias', 7)));
        $desde = now()->subDays($dias);
        $nombres = \App\Models\User::pluck('name', 'id');
        $base = \App\Models\WaMensaje::where('direccion', 'saliente')->where('automatico', false)->where('created_at', '>=', $desde);
        $porUsuario = (clone $base)->selectRaw('user_id, count(*) as n, count(distinct conversacion_id) as chats')
            ->groupBy('user_id')->orderByDesc('n')->get()
            ->map(fn ($x) => ['quien' => $x->user_id ? ($nombres[$x->user_id] ?? 'usuario ' . $x->user_id) : 'desde el teléfono / sin usuario',
                              'mensajes' => (int) $x->n, 'chats' => (int) $x->chats])->values();
        $porDia = (clone $base)->whereNotNull('user_id')
            ->selectRaw("user_id, DATE(CONVERT_TZ(created_at, '+00:00', '-06:00')) as dia, count(*) as n")
            ->groupBy('user_id', 'dia')->orderBy('dia')->get()
            ->groupBy('dia')->map(fn ($g) => $g->mapWithKeys(fn ($x) => [($nombres[$x->user_id] ?? $x->user_id) => (int) $x->n]));
        return response()->json(['ultimos_dias' => $dias, 'por_persona' => $porUsuario, 'por_dia' => $porDia],
            200, [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    })->name('chat.quien');
});

// Fotos de paquetes (solo con sesión iniciada en el panel)
Route::middleware('auth')->group(function () {
    // Página de respaldo: formulario simple, sin JavaScript. Si la subida
    // normal se traba, esta siempre debería funcionar.
    Route::get('/subir-foto', [\App\Http\Controllers\GuiaFotoController::class, 'formularioSimple'])->name('fotos.simple');
    Route::post('/subir-foto', [\App\Http\Controllers\GuiaFotoController::class, 'guardarSimple'])->name('fotos.simple.guardar');

    // Borra fotos vacías, vacía el registro de errores y aplica la retención.
    Route::post('/liberar-espacio', [\App\Http\Controllers\GuiaFotoController::class, 'liberar'])->name('fotos.liberar');
    Route::post('/dias-fotos', [\App\Http\Controllers\GuiaFotoController::class, 'cambiarDias'])->name('fotos.dias');

    /*
     * Un token de formulario nuevo, para la página que sube fotos.
     *
     * Esa página lee el token UNA vez, al abrirse. Si queda abierta en el
     * teléfono de la mañana a la tarde, el token envejece y el servidor
     * rechaza todas las fotos con "CSRF token mismatch" — las diecisiete, de
     * una, sin guardar ninguna.
     *
     * Con esto la página pide uno nuevo antes de cada tanda y cada pocos
     * minutos mientras está abierta, y de paso eso mantiene viva la sesión.
     * Va por GET para no necesitar el token que justamente está pidiendo.
     */
    Route::get('/token-fresco', fn () => response()->json(['token' => csrf_token()]))
        ->name('token.fresco');

    Route::post('/fotos-paquete', [\App\Http\Controllers\GuiaFotoController::class, 'subir'])->name('fotos.subir');
    Route::post('/guias-pdf', [\App\Http\Controllers\GuiaFotoController::class, 'importarPdf'])->name('guias.pdf');

    // Prueba de la API oficial de Express (muestra la forma de las respuestas, datos tapados).
    Route::get('/express/prueba-api', [\App\Http\Controllers\ExpressPuenteController::class, 'pruebaApi'])->name('express.prueba');

    // 🖨️ Etiquetas de Express: imprimir desde el admin sin entrar a Express.
    Route::get('/express/etiquetas', [\App\Http\Controllers\EtiquetaController::class, 'lista'])->name('etiquetas.lista');
    Route::get('/express/etiqueta/{id}', [\App\Http\Controllers\EtiquetaController::class, 'pdf'])->whereNumber('id')->name('etiquetas.pdf');
    Route::delete('/fotos-paquete/{foto}', [\App\Http\Controllers\GuiaFotoController::class, 'eliminar'])->name('fotos.eliminar');
});

// Valida un cupón (devuelve el % de descuento si es válido).
// throttle: máx. 30 intentos por minuto por IP (evita adivinar códigos por fuerza bruta).
Route::get('/cupon/validar', [StoreController::class, 'validarCupon'])
    ->middleware('throttle:30,1')->name('store.cupon');

// Recibe el pedido del carrito (JSON) y devuelve el link de WhatsApp.
// throttle: máx. 10 pedidos por minuto por IP (evita pedidos basura automatizados).
Route::post('/pedido', [OrderController::class, 'store'])
    ->middleware('throttle:10,1')->name('order.store');
