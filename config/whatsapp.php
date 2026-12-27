<?php

/**
 * Credenciales de la API de WhatsApp de Meta.
 *
 * Van acá y no sueltas en el código por una razón concreta: cuando Laravel
 * guarda la configuración en caché (cosa que pasa al desplegar), la función
 * env() deja de devolver nada fuera de los archivos de config. Leyéndolas desde
 * acá funcionan siempre, con caché o sin ella.
 *
 * Los valores reales viven en las variables de Railway. Este archivo solo dice
 * de dónde sacarlos.
 */
return [

    // Token de acceso. El de prueba dura 24 horas; el de producción se saca
    // creando un usuario del sistema en business.facebook.com.
    'token' => env('WHATSAPP_TOKEN'),

    // Identificador del número (un número largo). NO es el número de teléfono.
    'phone_id' => env('WHATSAPP_PHONE_ID'),

    // Contraseña que inventamos nosotros y que Meta repite al registrar el
    // webhook, para comprobar que la dirección es realmente nuestra.
    'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),

    // Clave secreta de la app: con ella se comprueba que cada aviso del webhook
    // viene de Meta y no de un tercero.
    'app_secret' => env('WHATSAPP_APP_SECRET'),

    // Versión de la API de Meta contra la que hablamos.
    'version' => env('WHATSAPP_VERSION', 'v21.0'),

    // ─── Proveedor ────────────────────────────────────────────────────────────
    // 'meta'     → hablamos directo con Meta con nuestro propio token (como antes).
    // 'dualhook' → el número está conectado por Dualhook (coexistencia):
    //    · los mensajes ENTRAN directo de Meta a nuestro webhook, pero firmados
    //      con la clave de la app de Dualhook, así que no se revisa la firma sino
    //      que el aviso traiga NUESTRA cuenta (WHATSAPP_WABA_ID) y NUESTRO número
    //      (WHATSAPP_PHONE_ID);
    //    · los mensajes SALEN por api.dualhook.com con la llave dh_live_ (va en
    //      DUALHOOK_API_KEY, en Railway, nunca en el código).
    // En modo dualhook mandan las variables de Railway, no lo guardado por el
    // botón "Conectar mi WhatsApp" (eso es de la conexión vieja).
    'proveedor'    => env('WHATSAPP_PROVEEDOR', 'meta'),
    'dualhook_key' => env('DUALHOOK_API_KEY'),

    // ─── Para el botón de conexión (registro insertado de Meta) ───────────────
    // Identificador público de la aplicación. No es secreto: viaja en el
    // JavaScript de la página, es lo normal.
    'app_id' => env('WHATSAPP_APP_ID', '1338503986007171'),

    // Identificador del ajuste de "Inicio de sesión con Facebook para empresas".
    // Queda anotado por si algún día la cuenta llega a ser proveedor de
    // tecnología, que es lo que Meta exige para el registro insertado. Hoy no
    // se usa: conectamos con un usuario del sistema, que es el camino de quien
    // conecta su propio número.
    'config_id' => env('WHATSAPP_CONFIG_ID', '1414357770650054'),

    // Cuenta de WhatsApp Business donde vive el número (no es el número ni su
    // identificador). Hace falta para suscribir la aplicación y así recibir.
    'waba_id' => env('WHATSAPP_WABA_ID', '362187643649809'),

    // El renglón que cierra cada foto del catálogo. Se puede cambiar acá sin
    // tocar nada más; dejarlo vacío lo quita.
    'pie_catalogo' => env('WHATSAPP_PIE_CATALOGO', '🚚 Entrega a domicilio en todo El Salvador'),

    // ¿Los enlaces salen con tarjeta de vista previa?
    //
    // Va apagado. WhatsApp arma esa tarjeta en formato chico y recorta la
    // imagen del sitio a un cuadrado: de una imagen ancha queda un borrón, y
    // el globo del mensaje sale angosto y desalineado contra los demás. El
    // enlace sin tarjeta se ve y se toca igual.
    //
    // Para volver a encenderla hace falta antes una imagen CUADRADA en el
    // sitio, que es lo único que se ve bien en ese recorte.
    'vista_previa' => env('WHATSAPP_VISTA_PREVIA', false),

    // El catálogo del chat manda cada producto como FOTO grande, con los datos
    // y el enlace a la página en el texto de abajo. En false vuelve a mandarlos
    // como texto con el enlace (WhatsApp arma una tarjetita con foto chica).
    'catalogo_como_foto' => env('WHATSAPP_CATALOGO_COMO_FOTO', true),

];
