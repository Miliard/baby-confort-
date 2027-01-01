<?php

/**
 * El asistente de ventas por WhatsApp.
 *
 * QUIÉN LO RECIBE — tres variables en Railway:
 *
 *   ASISTENTE=true                   · lo enciende. Sin esto no le contesta a nadie.
 *   ASISTENTE_SOLO_NUMEROS=79670366  · mientras se prueba: SOLO estos números
 *                                      (8 dígitos, separados por coma).
 *   ASISTENTE_PARA_TODOS=true        · recién cuando esté probado. Sin esto,
 *                                      aunque la lista quede vacía, no le
 *                                      contesta a ningún cliente.
 *
 * Todo lo demás de este archivo son las tablas que usa para contestar. Lo que
 * dice "CONFIRMAR" son números puestos de ejemplo: corregilos con los tuyos.
 */
return [

    'activo' => (bool) env('ASISTENTE', false),

    /*
    | Cómo conversa:
    |   conversacion · la clienta escribe como quiera y la IA lo entiende con
    |                  el catálogo. Botones solo para confirmar (total, teléfono
    |                  y la orden final). Es el que se eligió.
    |   botones      · como antes: menús y listas para tocar.
    |   diagrama     · el diagrama de Wil (Lucidchart), un if y un else por
    |                  paso: talla → presentaciones → municipio → envío $2.50
    |                  → cantidad, nombre y dirección → orden. Sin IA que invente.
    |   ejemplos     · la IA conversa sola mirando cómo contestás VOS en tus
    |                  chats reales (el banco de ejemplos). El sistema solo
    |                  cuida precios, el envío, San Miguel y arma la orden.
    */
    'modo' => env('ASISTENTE_MODO', 'conversacion'),

    /*
    | Solo asesora: tallas, presentaciones, precios y agotados. Cuando la
    | clienta ya eligió (o pregunta por el envío o el total), NO pregunta de
    | dónde escribe ni arma la orden: le pasa el chat a Wil, que sabe a quién
    | se le cobra envío y a quién no. Para volver al modo completo:
    | ASISTENTE_SOLO_ASESORAR=false en Railway.
    |
    | 'cierre' es lo que se le dice a la clienta al pasarlo (vacío = nada).
    */
    'solo_asesorar' => (bool) env('ASISTENTE_SOLO_ASESORAR', true),
    // Wil: NUNCA "En un momento le atiendo" (el cliente se va del chat y no
    // vuelve, 7589 2614). Se le piden los datos, con sus palabras.
    'solo_asesorar_cierre' => env('ASISTENTE_CIERRE', 'Solo me ayuda con su nombre y dirección exacta para prepararle el envío 😊'),
    // Después del precio del envío se le PREGUNTA (Wil): "En un momento le
    // atiendo" daba por hecho que aceptó el envío sin que dijera que sí.
    // (1/1/2027) Wil: "Si desea que se lo enviemos, me ayuda con su nombre y dirección".
    'confirmar_envio' => env('ASISTENTE_CONFIRMAR_ENVIO', 'Si desea que se lo enviemos, me ayuda con su nombre y dirección 😊'),

    /*
    | Etapa 1 del envío (con solo_asesorar): al cliente NUEVO se le pregunta el
    | municipio y se le da la leyenda del envío (o el total), y ahí pasa a
    | Pedidos. No pide datos ni arma la orden. false = como antes.
    */
    'etapa_envio' => (bool) env('ASISTENTE_ETAPA_ENVIO', true),

    // El banco de ejemplos (modo "ejemplos"): de cuántos días de chats se
    // arma, cuántos guarda como mucho y cuántos le pasa a la IA por turno.
    'ejemplos' => [
        'dias'    => (int) env('ASISTENTE_EJEMPLOS_DIAS', 180),
        'maximo'  => 8000,
        'cuantos' => 10,
    ],

    // La IA que entiende los pedidos escritos. gpt-5-mini es barato y rápido;
    // es independiente de OPENAI_MODELO (el de "Mejorar" y las órdenes).
    // Con ASISTENTE_IA=false se apaga y quedan solo las reglas.
    'usar_ia'   => (bool) env('ASISTENTE_IA', true),
    'modelo_ia' => env('ASISTENTE_MODELO', 'gpt-5-mini'),

    'solo_numeros' => array_values(array_filter(array_map(
        fn ($n) => substr(preg_replace('/\D/', '', $n), -8),
        explode(',', (string) env('ASISTENTE_SOLO_NUMEROS', ''))
    ))),

    'para_todos' => (bool) env('ASISTENTE_PARA_TODOS', false),

    /*
    |--------------------------------------------------------------------------
    | Frenos
    |--------------------------------------------------------------------------
    */

    // Si el cliente manda varios mensajes seguidos, se espera este rato y se
    // contestan juntos, en vez de una respuesta por mensaje.
    // Antes eran 3 s: la clienta seguía escribiendo y le caían las tarjetas
    // encima. Ahora 7 s, y si el mensaje es corto ("Hola", "Precio", "Talla")
    // se espera un poco más (espera_extra), porque casi siempre sigue escribiendo.
    'espera_segundos' => (int) env('ASISTENTE_ESPERA', 7),
    'espera_extra'    => (int) env('ASISTENTE_ESPERA_EXTRA', 6),

    // Si Wil escribió en el chat en estas horas, el asistente no arranca.
    'silencio_si_wil_horas' => 12,

    // El aviso de "ya llegó" que Wil manda desde el teléfono a los clientes
    // de agotados NO cuenta como "Wil está atendiendo": si el cliente
    // contesta, la guía le responde. Se reconoce por estas frases (sin
    // tildes, en minúscula). Ej.: "Ya están disponibles las presentaciones".
    'aviso_frases' => [
        'ya estan disponible',
        'ya esta disponible',
        'ya nos llego',
        'ya nos llegaron',
        'ya llego',
        'ya llegaron',
        'ya tenemos disponible',
        'ya hay disponible',
        'ya hay existencia',
    ],

    // La imagen con la tabla de tallas que se manda en el primer mensaje (en
    // vez de la lista escrita). Un archivo dentro de public/ o una dirección
    // https://. Si no existe, se manda la lista escrita.
    'imagen_tallas' => env('ASISTENTE_IMAGEN_TALLAS', '/img/tabla-tallas.jpg'),

    // El día de entrega que va en la orden, como lo dice Wil. Hora de corte:
    // lo pedido antes sale hoy; lo de después, mañana.
    'entrega_corte_hora' => 14,
    'entrega_textos' => [
        'temprano'        => 'Le envío hoy mismo su pedido para que lo reciba mañana 🚚',
        'tarde'           => 'Por la hora ⏰, se los estaría enviando mañana para que le lleguen al siguiente día 🚚📦, ya que los pedidos de hoy con entrega para mañana salieron a las 2:00 p.m. 😊',
        'viernes_tarde'   => 'Por la hora ⏰, se los estaría enviando mañana sábado para que le lleguen el lunes 🚚📦, ya que los pedidos de hoy salieron a las 2:00 p.m. 😊',
        'sabado_temprano' => 'Le envío hoy sábado su pedido para que lo reciba el lunes 🚚',
        'sabado_tarde'    => 'Por la hora ⏰, se los estaría enviando el lunes para que le lleguen el martes 🚚📦 😊',
        'domingo'         => 'Dado que hoy es domingo, no sería posible enviarlos. Los enviaría mañana para que le lleguen al día siguiente.',
    ],

    // La plantilla de "ya llegó" para los clientes de agotados (📣 Avisar).
    // El nombre y el idioma tienen que ser los de WhatsApp Manager; el texto
    // es lo que queda a la vista en el chat del panel (el mismo de la plantilla).
    'plantilla_aviso' => [
        'nombre' => env('ASISTENTE_PLANTILLA_AVISO', 'aviso_disponibles'),
        'idioma' => env('ASISTENTE_PLANTILLA_IDIOMA', 'es'),
        'precio' => 0.074,   // por mensaje, aproximado (Meta, Resto de Latinoamérica)
        'texto'  => "¡Hola! 😊 Le saludamos de Baby-Confort.\n\nLe contamos que ya están disponibles las presentaciones de pañales Aiwibi que nos había consultado 🎉\n\nSi gusta, díganos qué talla necesita y con gusto le enviamos las opciones 👶",
    ],

    // Máximo de respuestas del asistente por chat en una hora (un pedido
    // completo son unas 15). Si se pasa,
    // algo raro está pasando: se lo pasa a Wil.
    'max_turnos_hora' => 40,

    // Si la conversación quedó parada este rato, el siguiente mensaje empieza
    // de cero. Y si vuelve a saludar ("hola") después de este otro rato, también.
    // 12 horas y no 2: la clienta que contesta "Calzoncito" a las 3 horas está
    // respondiendo lo que se le preguntó; empezar de cero le volvía a mandar
    // todas las fotos con "¡Hola!". Si saluda, sí se empieza de nuevo (abajo).
    'reiniciar_tras_minutos'      => 720,
    'reiniciar_si_saluda_minutos' => 10,

    // Más paquetes que esto en un solo producto huele a mayoreo: a Wil.
    'max_paquetes' => 10,

    // Mandar también las fotos de cómo queda puesto (las de "fotos de uso" de
    // cada talla), además de la tarjeta del producto.
    'con_fotos_uso' => (bool) env('ASISTENTE_FOTOS_USO', false),

    // Cada presentación sale como FOTO grande con sus datos y el enlace
    // abajo. En false sale como antes: texto con la tarjetita del enlace.
    // Solo se manda como foto si es JPG o PNG (WhatsApp no acepta otras); si
    // no, va como tarjeta.
    'presentacion_como_foto' => (bool) env('ASISTENTE_COMO_FOTO', true),

    // Cuántas presentaciones se mandan con foto por talla. Era 4, y una talla
    // tiene hasta 6 (Comfy, Jumbo, cinta de noche, calzoncito de día, de noche
    // y Magic): la Jumbo y otras se quedaban afuera aunque estuvieran
    // habilitadas. 8 = todas las que haya en existencia. Las que están en 0 o
    // inactivas no salen igual.
    'max_fotos' => (int) env('ASISTENTE_MAX_FOTOS', 8),

    /*
    |--------------------------------------------------------------------------
    | Tallas que ofrece, en este orden
    |--------------------------------------------------------------------------
    |
    | Tienen que escribirse igual que en el catálogo. Los pesos salen de
    | config/tallas_peso.php, la misma tabla de la tienda.
    |
    */
    'tallas' => ['RN', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL', '4 A 7 AÑOS', '8 A 14 AÑOS'],

    // Cintura (cm) de las tallas especiales, según Wil. Solo estas: a los
    // clientes de bebé no se les habla de centímetros (casi nunca los saben).
    // Cuando por el peso le quedan las dos (60–62 lb), se le pregunta la cintura.
    'cintura_cm' => [
        '4 A 7 AÑOS'  => [75, 90],
        '8 A 14 AÑOS' => [85, 95],
    ],

    // Hasta este peso (kg) se sugiere recién nacido, mientras config/tallas_peso.php
    // no tenga el rango de RN. Cuando lo pongas ahí, manda ese.
    'rn_hasta_kg' => 4.5,

    // La numeración que usan otras marcas ("talla 6" de Pampers) y a cuál de
    // las nuestras equivale. Si una clienta dice un número que no está acá,
    // se le pregunta el peso.
    'tallas_numericas' => [
        0 => 'RN',
        1 => 'RN',
        2 => 'S',
        3 => 'M',
        4 => 'L',
        5 => 'XL',
        6 => 'XXL',
        7 => 'XXXL',
    ],

    // Cómo le dicen a cada talla otras marcas y la gente. Cuando la clienta
    // usa uno de estos nombres, se le aclara a cuál de las nuestras equivale
    // ("La talla G es nuestra talla L, en otras marcas talla 4").
    'tallas_alias' => [
        'S'    => ['P', 'pequeña'],
        'L'    => ['G', 'grande'],
        'XL'   => ['XG', 'extra grande'],
        'XXL'  => ['XXG'],
        'XXXL' => ['XXXG'],
    ],

    // Las de niño grande solo se sugieren por peso si ninguna de bebé le queda.
    'tallas_nino' => ['4 A 7 AÑOS', '8 A 14 AÑOS'],

    // Solo para orientar cuando la clienta dice la edad y no el peso ("tiene
    // 2 años"): qué tallas usa la mayoría a esa edad. Igual se le pide el
    // peso, que es lo que manda. [desde meses, hasta meses, texto]
    'tallas_por_edad' => [
        [0, 1, '*RN* o *S*'],
        [2, 4, '*S* o *M*'],
        [5, 9, '*M* o *L*'],
        [10, 17, '*L*'],
        [18, 35, '*L* o *XL*'],
        [36, 47, '*XL* o *XXL*'],
        [48, 95, '*XXL*, *XXXL* o *4 a 7 años*'],
        [96, 200, '*8 a 14 años*'],
    ],

    // Productos que NO ofrece aunque tengan talla S, M, L… (el pañal de adulto
    // también tiene talla M). Son las categorías del catálogo.
    'excluir_categorias' => ['adulto', 'mujer', 'accesorios'],

    /*
    |--------------------------------------------------------------------------
    | Cinta o calzoncito
    |--------------------------------------------------------------------------
    |
    | Se decide por el NOMBRE del producto: si tiene alguna de estas palabras es
    | calzoncito; si no, es de cinta.
    |
    */
    'palabras_calzoncito' => ['calzoncito', 'calzon', 'pants', 'pant', 'braga', 'training'],

    /*
    |--------------------------------------------------------------------------
    | Pañales al día en cada talla — CONFIRMAR
    |--------------------------------------------------------------------------
    |
    | Con esto sugiere cuántos paquetes llevar para un mes cuando el bebé está
    | entre dos tallas. Si una talla queda en null, no sugiere cantidades.
    |
    */
    'consumo_diario' => [
        'S'    => 8,
        'M'    => 7,
        'L'    => 6,
        'XL'   => 5,
        'XXL'  => 5,
        'XXXL' => 4,
        '4 A 7 AÑOS'  => 3,
        '8 A 14 AÑOS' => 2,
    ],

    /*
    |--------------------------------------------------------------------------
    | Envío por municipio
    |--------------------------------------------------------------------------
    |
    | 'Soyapango' => 3.00, uno por renglón, escrito como en la lista de
    | municipios. Los que no estén acá cobran el envío general de
    | Configuración (con su envío gratis si lo tenés puesto).
    |
    | Si ponés 'solo_tabla' => true, un municipio que no esté acá no se cotiza:
    | se le pasa el chat a Wil.
    |
    */
    /*
    |--------------------------------------------------------------------------
    | Donde la entrega la hacés vos
    |--------------------------------------------------------------------------
    |
    | En estos municipios el envío no se cotiza solo: depende de la colonia
    | (hay lugares cerca donde no cobrás y lugares lejos donde sí). El
    | asistente pregunta la colonia o el lugar de entrega y te pasa el chat
    | para que vos le digas el costo. Nunca dice "gratis".
    |
    */
    'entrega_propia' => [
        'municipios' => ['San Miguel'],
        'etiqueta'   => 'San Miguel',   // se le pone al chat, si existe
        'pregunta'   => '¡Perfecto! 😊 En San Miguel la entrega la hacemos nosotros. ¿En qué colonia, barrio o lugar sería la entrega? Así le confirmamos el costo del envío 🚚',
        'cierre'     => 'Gracias 😊 En un momento le confirmamos el costo del envío a esa zona.',
    ],

    'envio' => [
        'solo_tabla' => false,
        'municipios' => [
            // 'San Salvador' => 2.50,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Preguntas que contesta solo
    |--------------------------------------------------------------------------
    |
    | Si el cliente pregunta algo de esto, se le contesta con este texto y se
    | sigue donde iba. Las palabras se comparan sin tildes ni mayúsculas.
    | Lo que se diga acá tiene que ser cierto: es lo que va a leer el cliente.
    |
    | Las preguntas de salud (rozaduras, alergias, irritación) NO van acá:
    | esas siempre te las pasa a vos.
    |
    */
    'respuestas' => [
        [
            // "¿A qué hora vienen a dejarlo?": lo que Wil contesta siempre.
            'palabras' => ['a que hora', 'a que horas', 'aque hora', 'aque horas', 'que hora llega', 'que hora vendrian', 'que horas vendrian', 'horario de entrega', 'hora de entrega', 'como a que hora'],
            'texto'    => 'La empresa de envíos le llama antes de llegar 📞 No dan una hora fija, pero la mayoría de entregas son por la mañana 😊',
            'excepto'  => '/\b(abren|cierran|atienden|abierto|tienda)\b/',
        ],
        [
            // "¿Tiene indicador de humedad?" (Wil: todas las presentaciones).
            'palabras' => ['indicador de humedad', 'indicador', 'lineas de humedad', 'linea de humedad', 'cambia de color', 'rayita', 'rayitas'],
            'texto'    => '¡Sí! 😊 Todas nuestras presentaciones tienen *indicador de humedad*: la línea cambia de color cuando ya toca cambiarlo.',
        ],
        [
            // "¿Venden por unidad?", "¿sueltos?" (Wil: "por lo pronto solo paquetes").
            'palabras' => ['por unidad', 'por unidades', 'sueltos', 'sueltas', 'unidades sueltas', 'venden sueltos', 'al detalle', 'por pieza', 'por piezas'],
            'texto'    => 'Por ahora solo vendemos por paquete 😊',
            'excepto'  => '/\bnatacion\b/',
        ],
        [
            // "¿No es muy caliente?": tu respuesta de los chats (son transpirables).
            'palabras' => ['calientes', 'caliente', 'caluroso', 'calurosos', 'calor', 'acaloran', 'acalora', 'sudan', 'sudor', 'sofocan', 'transpiran', 'transpirable', 'respiran', 'frescos', 'frescas', 'muy gruesos', 'muy grueso'],
            'texto'    => 'No 😊 Son transpirables: tienen perforaciones que dejan pasar el aire, así que no son calurosos. Los de noche son más dobles, pero respiran igual que los de día 👶✨',
        ],
        [
            'palabras' => ['piel sensible', 'pieles sensibles', 'delicada', 'delicado', 'hipoalergenico', 'hipoalergenicos', 'dermatest', 'certificado', 'certificacion', 'son buenos', 'son buenas', 'calidad'],
            'texto'    => 'Nuestros productos cuentan con certificación *Dermatest de Alemania*, lo que significa que han sido evaluados en pruebas relacionadas con la seguridad y compatibilidad con la piel, obteniendo una calificación de excelencia. Es un respaldo de calidad que brinda mayor confianza al elegir el cuidado para su bebé 👶✨',
        ],
        [
            // "¿Y este lo puede usar en el día también?" (viendo uno de noche)
            'palabras' => ['de dia tambien', 'en el dia tambien se', 'tambien se pueden usar', 'tambien se puede usar', 'se pueden usar de dia', 'se pueden usar en el dia', 'sirven de dia', 'usar en el dia', 'usar para el dia', 'usar de dia', 'sirve para el dia', 'sirven para el dia', 'se puede usar de dia', 'para el dia tambien', 'en el dia tambien', 'tambien de dia', 'tambien en el dia', 'usarlos de dia', 'usarlo de dia'],
            'texto'    => '¡Sí! 😊 Se pueden usar de día también. Los de noche son un poco más gruesos y absorbentes, así que de día le duran más tiempo puestos.',
        ],
        [
            'palabras' => ['absorben', 'absorbe', 'absorcion', 'absorbentes', 'mas absorbente', 'se pasan', 'se rebalsan', 'derrama', 'derraman', 'toda la noche', 'aguantan', 'aguanta', 'se llenan', 'bueno para la noche', 'buenos para la noche', 'bueno igual para noche', 'igual para noche', 'sirve para la noche', 'sirven para la noche', 'sirve para noche', 'para la noche tambien', 'de noche tambien', 'aguanta la noche', 'aguantan la noche'],
            // "¿Todos tienen la misma absorción?": no todos aguantan igual (Wil).
            'texto'    => "Todos tienen alta absorción 😊\n🌙 *De noche:* más gruesos, aguantan hasta *2 litros* (toda la noche).\n☀️ *De día:* más ligeros, aguantan hasta *1.5 litros*.",
        ],
        [
            'palabras' => ['que marca', 'cual marca', 'de que marca', 'son originales', 'de donde son', 'de donde vienen', 'son de el salvador', 'son de aqui', 'son importados', 'australia', 'son chinos', 'son americanos', 'son gringos', 'de que pais', 'de donde son los panales', 'de que pais son', 'son de estados unidos'],
            'texto'    => 'Son pañales *Aiwibi* y vienen desde Australia 🇦🇺',
            // "¿Cuál es la diferencia entre el Magic y el que dice Australia?" es
            // pregunta de diferencia, no de origen.
            'excepto'  => '/\b(diferencia|diferencias|cual es mejor|cual me recomienda)\b/',
        ],
        [
            'palabras' => ['tienda fisica', 'tiendas fisicas', 'local fisico', 'tienen local', 'tienen tienda', 'tiene tienda', 'tiene local', 'solo con envio', 'solo envio', 'solo envios', 'solo por envio', 'puedo ir a traer', 'puedo pasar a traer', 'pasar a recoger', 'ir a recoger', 'adonde se encuentra', 'a donde se encuentra', 'adonde estan', 'adonde queda', 'donde se encuentra', 'donde se encuentran', 'donde esta ubicado', 'donde esta ubicada', 'es en el salvador', 'estan en el salvador', 'esta en el salvador', 'son en el salvador', 'en que pais se encuentran', 'en que pais estan', 'en que pais esta', 'en que pais queda', 'donde los puedo adquirir', 'adonde los puedo', 'a donde los puedo', 'donde puedo adquirir', 'donde los consigo', 'donde puedo comprar', 'desde donde', 'de donde los envian', 'sucursal', 'sucursales', 'solo en linea', 'en tienda o', 'venta es en tienda', 'venden en tienda', 'donde estan', 'donde quedan', 'donde queda', 'ubicados', 'ubicada', 'ubicacion de la tienda', 'tienda fisica', 'tienen tienda', 'tienen local', 'de donde son ustedes', 'donde se encuentran', 'donde se ubican', 'donde estan ubicados', 'donde los encuentro', 'donde se ubica', 'donde se encuentra ubicado', 'donde se encuentran ubicados', 'ubicacion por favor', 'la ubicacion de la tienda', 'su ubicacion', 'donde los venden', 'donde venden', 'donde los puedo comprar', 'en tiendas o supermercados', 'supermercados', 'tienen tienda', 'tiene tienda', 'visitarlos', 'tienda para visitar', 'direccion de la tienda', 'la direccion en san miguel', 'la direccion para ir', 'direccion para ir', 'brindarme la direccion', 'darme la direccion', 'pasarme la direccion', 'ir a traerlos', 'ir a traer', 'pasar a traer', 'pasar a recoger', 'ir a recoger', 'recogerlos alla', 'puedo ir a', 'llegar a la tienda'],
            // Primero el envío a todo el país, después la tienda: que lea que se lo
            // mandamos antes de ver que estamos en San Miguel (caso 8).
            'texto'    => '📦 ¡Tenemos cobertura nacional en nuestros envíos! 🇸🇻 Y nuestra tienda está en *San Miguel, plaza Concepción* (a dos cuadras de Sertracen) 📍',
        ],
        [
            // Transferencia, tarjeta y número de cuenta te los pasa (caso 5).
            'palabras' => ['forma de pago', 'formas de pago', 'como pago', 'como se paga', 'como seria el pago', 'como le pago', 'contra entrega', 'pago al recibir', 'se paga al recibir', 'pagar al recibir', 'efectivo', 'metodo de pago', 'metodos de pago', 'el pago es', 'el pago seria', 'contraentrega', 'contra-entrega', 'se paga contra', 'pago contra', 'se le paga al', 'pagar al repartidor', 'pagar cuando llegue', 'pago cuando'],
            'texto'    => 'Puede pagar al recibir o por transferencia, como usted prefiera 😊',
        ],
        [
            'palabras' => ['hacen envio', 'hace envio', 'hacen entrega a domicilio', 'entrega a domicilio', 'adonde entrega', 'adonde entregan', 'a donde entregan', 'a donde entrega', 'cuanto cuesta el envio', 'cuanto es el envio', 'que me los traigan', 'que me lo traigan', 'que me las traigan', 'cuanto cobran por traer', 'cuanto me cobran por traer', 'cuanto por traerlos', 'cuanto cuesta que me', 'cuanto sale que me', 'cuanto cobran a domicilio', 'de envio', 'vale el envio', 'cobran el envio', 'cuanto sale el envio', 'costo de envio', 'costo del envio', 'precio del envio', 'cobran envio', 'el envio', 'envios', 'envio nacional', 'envios nacionales', 'acen envios', 'asen envios', 'hacen entregas', 'y el envio', 'entregas en', 'entregan en', 'hacen envios', 'hace envios', 'hacen envio', 'envian a', 'llegan a', 'mandan a', 'a domicilio', 'todo el pais', 'los envian', 'lo envian', 'ustedes envian', 'si envian', 'los mandan', 'hacen el envio', 'hay envio', 'hay envios', 'tienen envio', 'tienen envios', 'traen a', 'traen hasta', 'los traen', 'lo traen', 'llevan a', 'llevan hasta', 'llegan hasta', 'precio con envio', 'con todo y envio', 'con el envio', 'dan servicio', 'recargo', 'cobran extra', 'cobran algo', 'cobran por el envio', 'cobran por envio', 'extra por envio', 'extra por el envio', 'costo por envio', 'costo por el envio', 'precio por envio', 'por el envio', 'por envio', 'envio a', 'envio para', 'envio hasta', 'envios a', 'envios para', 'envio ala', 'envios ala', 'ay envio', 'ay envios', 'ai envios', 'tiene envio', 'tiene costo el envio', 'coston', 'costo de a envio'],
            'texto'    => "⚡ ¡El envío más barato del mercado! 🚚\n💲 Solo \${envio} (¡lleve lo que lleve!)\n⏱️ Entrega rápida en 24 horas (en la mayoría de pedidos)\n🏠 Hasta su casa o lugar de trabajo",
        ],
        [
            // "¿Llega mañana / hoy / el domingo?" no se contesta (caso 6).
            'palabras' => ['cuanto tarda', 'cuanto tardan', 'tiempo de entrega', 'cuantos dias', 'en cuanto tiempo', 'cuanto tiempo', 'dentro de cuanto', 'en cuantos dias', 'cuanto se tarda', 'cuanto demora', 'cuanto se demora', 'cuanto dura la entrega', 'que dias entregan', 'que dias envian', 'que dias hacen', 'que dia entregan', 'dias de entrega', 'cuando llegaria', 'cuando llegarian', 'aproximadamente cuando', 'en cuanto llega', 'en cuanto llegan'],
            'texto'    => 'La entrega es en {entrega} 🚚',
            // "¿Cuánto tiempo les dura puesto?" es del pañal, no de la entrega.
            'excepto'  => '/\b(dura|duran|durar|puesto|puestos|aguanta|aguantan|absorbe|cambiar|cambio)\b/',
        ],
        [
            // "¿Qué significa cinta jumbo?"
            'palabras' => ['que significa jumbo', 'que significa cinta jumbo', 'que significa cinta yumbo', 'que es jumbo', 'que es el jumbo', 'que es cinta jumbo', 'que es yumbo', 'que significa yumbo', 'jumbo que es', 'por que jumbo'],
            'texto'    => '*Jumbo* es el paquete grande de cinta (de pegar a los lados) 😊 Trae más unidades (de 70 a 96 según la talla) y sale más barato por pañal.',
        ],
        [
            // "Son para niña" (6117 8230): sirven igual.
            'palabras' => ['son para nina', 'son para nino', 'es para nina', 'es para nino', 'para nina o nino', 'de nina o de nino', 'unisex', 'sirven para nina', 'sirven para nino', 'hay de nina', 'hay de nino'],
            'texto'    => 'Sirven igual para niña y niño 😊',
        ],
        [
            // "¿Solo en esas cantidades vienen los paquetes?" (6156 0619).
            'palabras' => ['solo en esas cantidades', 'solo esas cantidades', 'solo asi vienen', 'solo de esos vienen', 'no hay paquetes mas pequenos', 'no hay paquetes mas chicos', 'paquete mas pequeno', 'paquetes mas pequenos', 'solo esas presentaciones'],
            'texto'    => 'Así es 😊 Por el momento solo tenemos esas presentaciones.',
        ],
        [
            // "Son hipoalergénicos, ¿verdad?" (7457 7854): lo que contestás vos.
            'palabras' => ['hipoalergenico', 'hipoalergenicos', 'hipo alergenico', 'hipo alergenicos', 'antialergico', 'antialergicos', 'anti alergico', 'anti alergicos'],
            'texto'    => 'Sí 😊 Son antialérgicos, sin fragancia ni colorantes.',
        ],
        [
            // "¿Y tiene fragancia?" (6070 1308). Lo que contestás vos.
            'palabras' => ['fragancia', 'perfume', 'perfumado', 'perfumados', 'tienen olor', 'tiene olor', 'huelen', 'aroma'],
            'texto'    => 'No tienen fragancia ni colorantes 😊 Son antialérgicos, suaves con la piel del bebé.',
        ],
        [
            'palabras' => ['promocion', 'promociones', 'promo', 'promos', 'oferta', 'ofertas', '3 x 25', '3x25', '3 por 25', 'combo'],
            'texto'    => '{promos}',
        ],
        [
            'palabras' => ['cuando tendran', 'cuando van a tener', 'cuando entran', 'cuando entrarian', 'cuando les llega', 'cuando vuelven', 'cuando hay', 'de nuevo disponible', 'nuevamente', 'cuando tenga me avisa', 'me avisa cuando', 'avisame cuando', 'aviseme cuando'],
            'texto'    => 'Vienen desde Australia por barco 🚢 y ya están en camino. Apenas entren le avisamos por aquí 😊',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Textos
    |--------------------------------------------------------------------------
    */
    /*
    | Día y noche: lo que se le explica cuando pregunta la diferencia entre
    | uno de día y uno de noche (vale igual para calzoncito y para cinta).
    | Un producto es "de noche" si su nombre dice noche; los demás, de día.
    */
    'dia_noche' => [
        'noche' => 'más grueso y absorbente, soporta hasta *2 litros*. Diseñado para uso prolongado, como durante el sueño: mayor retención para evitar fugas y mantiene al bebé seco hasta la mañana',
        'dia'   => 'más ligero, soporta hasta *1.5 litros*. Para bebés en constante movimiento y cambios frecuentes: fresco, cómodo y con buena absorción',
    ],

    // "¿Cuál es la diferencia entre el de día y el de noche?": tu texto, tal
    // cual, para calzoncito y para cinta.
    'dia_noche_textos' => [
        'calzoncito' => "🩷 Calzoncito de Día vs Calzoncito de Noche 🩷\n\nCalzoncito de Día:\n✔️ Más ligero y para bebés en constante movimiento\n✔️ Diseñado para cambios frecuentes\n✔️ Ideal para mantener frescura y comodidad durante el día\n✔️ Buena absorción para bebés activos\n\nCalzoncito de Noche:\n💤 Más grueso y absorbente\n💤 Diseñado para uso prolongado, como durante el sueño\n💤 Mayor capacidad de retención para evitar fugas nocturnas\n💤 Mantiene al bebé seco hasta la mañana\n\n📌 Ambos son tipo pants, fáciles de colocar y cómodos para el bebé.",
        'cinta' => "🩷 Cinta de Día vs Cinta de Noche 🩷\n\nCinta de Día:\n✔️ Más ligera y para bebés en constante movimiento\n✔️ Diseñada para cambios frecuentes\n✔️ Ideal para mantener frescura y comodidad durante el día\n✔️ Buena absorción para bebés activos\n\nCinta de Noche:\n💤 Más gruesa y absorbente\n💤 Diseñada para uso prolongado, como durante el sueño\n💤 Mayor capacidad de retención para evitar fugas nocturnas\n💤 Mantiene al bebé seco hasta la mañana\n\n📌 Ambas son de cinta, se pegan a los lados y son cómodas para el bebé.",
    ],

    'textos' => [
        'saludo'     => '¡Hola! 😊 Con gusto le ayudamos.',
        'diferencia' => "La de *cinta* se pega a los lados: ideal para bebés que todavía no caminan.\n"
                      . "El *calzoncito* se sube como ropa interior: más cómodo para bebés que ya gatean o caminan.",
        'asesor'     => 'Le comunico con un asesor, en un momento le atiende 😊',
        'gracias'    => '¡Gracias por su compra! 💙 En breve le confirmamos el envío.',
        'prueba'     => '🧪 PEDIDO DE PRUEBA — no procesar',
    ],
];
