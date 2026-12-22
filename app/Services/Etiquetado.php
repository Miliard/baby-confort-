<?php

namespace App\Services;

use App\Models\WaConversacion;
use App\Models\WaEtiqueta;
use Illuminate\Support\Facades\Log;

/**
 * Mueve las conversaciones de etiqueta solas, según lo que pasa en el chat.
 *
 * El problema que resuelve es de personas, no de programa: la orden de envío se
 * escribe, se manda, y a nadie se le ocurre que además hay que ir a ponerle la
 * etiqueta. Así el pedido queda sin marcar y después nadie lo encuentra.
 *
 * Entonces el panel lo hace por su cuenta:
 *
 *   · Aparece una orden de envío en el chat  → etiqueta "pedido"
 *   · Sale el enlace de rastreo              → etiqueta "procesada", y se
 *                                              quita la de "pedido"
 *
 * Da igual de dónde venga el mensaje: escrito desde el panel, desde la app del
 * teléfono, o mandado por el propio cliente. Todos los mensajes pasan por
 * WaMensaje al guardarse, y de ahí se dispara esto.
 *
 * Qué etiqueta juega cada papel lo elige Wil en el admin. Si no eligió
 * ninguna, no pasa nada: no se etiqueta y el panel sigue igual que antes.
 */
class Etiquetado
{
    /** ¿Este texto es una orden de envío? */
    public static function pareceOrden(?string $texto): bool
    {
        $t = trim((string) $texto);
        if ($t === '') return false;

        // La plantilla de Wil lleva el encabezado; "Total a pagar" queda como
        // respaldo por si alguien la escribió a mano sin el título.
        foreach (['Orden de Envío', 'Orden de Envio', 'Total a pagar'] as $pista) {
            if (mb_stripos($t, $pista) !== false) return true;
        }

        return false;
    }

    /**
     * Las formas de decir "quiero comprar", como las escriben los clientes.
     *
     * Se comparan contra el mensaje ya en minúsculas y sin tildes, así que
     * acá van escritas igual: "envieme" y no "envíeme".
     *
     * Para agregar una frase nueva, se suma un renglón. Cada una trata de ir
     * pegada a algo que diga PRODUCTO o CANTIDAD — "me manda dos", "me manda
     * la talla L" — y no suelta. "Me manda" solo también es "me manda el
     * precio" o "me manda una foto", y esos son preguntas, no pedidos: la
     * pestaña se llenaría de gente que solo estaba averiguando.
     */
    private const QUIERE_PEDIR = [
        // "De la talla de 4 a 7 por favor para el día sábado", "talla M porfa",
        // "la XL para mañana": nombra la talla y lo pide (no es pregunta).
        '/^(?!.*(\?|cuanto|precio|tiene|tienen|hay|tendra|tendran|informacion|info|foto|fotos|disponible)).*\b(talla|tallas|4\s*a\s*7|8\s*a\s*1[45]|(de\s+)?la\s+(s|m|l|g|xl|xg|xxl|xxg|xxxl|rn))\b.*\b(por\s*favor|porfa|porfis|xfa|xfavor|para\s+el\s+(dia\s+)?(lunes|martes|miercoles|jueves|viernes|sabado|domingo)|para\s+(hoy|manana|el\s+fin\s+de\s+semana))\b/',
        // "voy a querer uno y uno", "voy a llevar dos", "me va a mandar 2"
        '/\bvoy\s+a\s+(querer|llevar|pedir|ocupar|necesitar|comprar)\b/',
        '/\b(me\s+va\s+a\s+(mandar|enviar|traer)|me\s+lo\s+(manda|envia|trae)|me\s+los\s+(manda|envia|trae))\b/',
        // "uno y uno", "uno de cada uno", "dos y dos"
        '/^(?!.*(\?|cuanto|precio)).*\b(uno|una|dos|tres)\s+y\s+(uno|una|dos|tres)\b(?!\s+(anos|ano|meses|mes|horas|de\s+la))/',
        // "a la misma dirección (de siempre)", "a donde siempre", "lo mismo que pido siempre"
        '/\b(a|para)\s+la\s+misma\s+direccion\b|\bque\s+pido\s+siempre\b|\ba\s+donde\s+siempre\b/',
        // "quiero otro paquete", "quiero 2", "quiero pedir", "quiero la talla L"
        '/\bquiero\s+(otro|otra|un|una|dos|tres|cuatro|cinco|\d+|mas|pedir|encargar|comprar|llevar|hacer\s+(un|mi|el)?\s*pedido)\b(?!\s+(foto|fotos|imagen|imagenes|informacion|info|precio|precios|ubicacion|captura|video|audio|lista|catalogo|cotizacion|numero|cuenta|mensaje))/',
        '/\bquiero\s+(el|la|los|las)\s+(de\s+)?(talla|paquete|paquetes|panales|calzoncito)/',
        '/\b(quisiera|deseo|necesito|ocupo)\s+(otro|otra|un|una|dos|tres|\d+|pedir|encargar|comprar|llevar)\b(?!\s+(foto|fotos|imagen|imagenes|informacion|info|precio|precios|ubicacion|captura|video|audio|lista|catalogo|cotizacion|numero|cuenta|mensaje))/',

        // "Quiero en calzón y de sinta XL" (7729 6003): el producto o la talla
        // aparecen unas palabras después del "quiero" (no pegados). Sin
        // preguntas de precio o información.
        '/^(?!.*(\?|cuanto|precio|informacion|\binfo\b|foto|disponible|\btiene\b|\btienen\b|\bhay\b)).*\b(quiero|quisiera|necesito|ocupo|deseo)\b.{0,30}\b(calzon\w*|calson\w*|calzoncit\w*|cinta|sinta|jumbo|magic|pampers?|pamperes|panal\w*|talla|xl|xxl|xxxl|xg|xxg|rn)\b/',

        // "necesito pamper", "ocupo pañales", "quiero calzoncitos", "busco
        // pampers talla 6": el verbo de querer pegado al PRODUCTO. Pampers es
        // como le dice la gente a cualquier pañal.
        '/\b(necesito|ocupo|quiero|quisiera|deseo|busco|ando\s+buscando)\s+(unos\s+|unas\s+|un\s+|una\s+|los\s+|las\s+|el\s+|la\s+|\d+\s+|dos\s+|tres\s+)?(paquetes?\s+(de\s+)?)?(pampers?|pamper|pamperes|panal|panales|calzoncitos?|calzones|pants|pañal(es)?)\b/',

        // "me manda dos", "mándeme la talla XL", "me puede enviar otro"
        '/\bme\s+(manda|mandas|mandan|envia|envias|envian|trae|traes)\s+(otro|otra|un|una|dos|tres|cuatro|\d+|el\s+paquete|los\s+paquetes|la\s+talla|talla|panales|calzoncito)\b(?!\s+(foto|fotos|imagen|imagenes|informacion|info|precio|precios|ubicacion|captura|video|audio|lista|catalogo|cotizacion|numero|cuenta|mensaje))/',
        '/\b(mandeme|mandame|enviame|envieme|traigame|traeme)\s+(otro|otra|un|una|dos|tres|cuatro|\d+|el\s+paquete|los\s+paquetes|la\s+talla|talla|panales|calzoncito)\b(?!\s+(foto|fotos|imagen|imagenes|informacion|info|precio|precios|ubicacion|captura|video|audio|lista|catalogo|cotizacion|numero|cuenta|mensaje))/',
        '/\bme\s+(puede|podria|pueden|podrian|podes)\s+(mandar|enviar|traer)\s+(otro|otra|un|una|dos|tres|\d+|el\s+paquete|los\s+paquetes|la\s+talla|talla|panales)\b(?!\s+(foto|fotos|imagen|imagenes|informacion|info|precio|precios|ubicacion|captura|video|audio|lista|catalogo|cotizacion|numero|cuenta|mensaje))/',

        // "apues de ese mándeme", "mándemelo", "envíemelo", "tráigamelo".
        // Solos, sin nada después: el producto ya se nombró ANTES ("de ese").
        // Frenado igual si lo que sigue es información y no producto —
        // "mándeme el catálogo", "mándeme su número"— con o sin artículo.
        '/\b(mandeme|mandemelo|mandemelos|mandemela|mandemelas|mandenme|mandenmelo|mandenmelos|mandame|mandamelo|mandamelos|mandamela|mandamelas|enviame|enviamelo|enviamelos|envieme|enviemelo|enviemelos|envienme|traigame|traigamelo|traigamelos|traeme|traemelo|traemelos)\b(?!\s+(el\s+|la\s+|los\s+|las\s+|un\s+|una\s+|unos\s+|unas\s+|su\s+|sus\s+)?(foto|fotos|imagen|imagenes|informacion|info|precio|precios|ubicacion|captura|video|audio|lista|catalogo|cotizacion|numero|cuenta|mensaje|datos|direccion|link|enlace))/',

        // "me lo manda", "me los manda a la casa"
        '/\bme\s+(lo|los|la|las)\s+(manda|mandas|mandan|envia|envias|envian|trae|traes)\b/',

        // Subjuntivo: "para que me envíe uno de esos en talla L", "que me
        // mande dos", "me traiga la L". Se escapaba porque solo estaba "envía".
        '/\bme\s+(envie|envien|mande|manden|traiga|traigan)\s+(otro|otra|un|uno|una|dos|tres|cuatro|\d+|el|la|los|las|ese|esa|esos|esas|este|esta|estos|estas|paquet\w*|talla)\b(?!\s+(el\s+|la\s+|los\s+|las\s+|su\s+|sus\s+)?(foto|fotos|imagen|imagenes|informacion|info|precio|precios|ubicacion|captura|video|audio|lista|catalogo|cotizacion|numero|cuenta|mensaje|datos|direccion|link|enlace))/',
        '/\b(para\s+(que|q)\s+)?me\s+(lo|los|la|las)\s+(envie|envien|mande|manden|traiga|traigan)\b/',

        // "Si es así, me pueden hacer el envío de un paquete por favor", "me
        // hace el envío de dos", "mañana me pueden hacer el envío de un paquete".
        '/^(?!.*(cuanto|precio|costo|cobran|vale|cuesta)).*\b(hacer|hacerme|hacen|hace|haga|hagan|realizar|realicen)\s+(el\s+|un\s+)?(envio|despacho)\s+de\s+(un|una|uno|dos|tres|cuatro|cinco|\d+|el|la|los|las|otro|otra|mi|ese|esa|esos|este|estos)\b/',

        // "quiero hacer un pedido", "cómo hago el pedido", "otro pedido"
        '/\b(hacer|hago|realizar|poner)\s+(un|el|mi|otro|nuevo)?\s*pedido\b/',
        '/\b(otro|nuevo)\s+(pedido|paquete)\b/',
        '/\bcomo\s+(hago|puedo\s+hacer|hacemos|le\s+hago)\s+(el|un|mi)?\s*pedido\b/',

        // "se los encargo", "lo quiero", "me llevo dos", "apártemelo"
        '/\b(le|se\s+lo|se\s+los|se\s+las)\s+(encargo|pido)\b/',
        '/\b(si\s+)?(lo|los|la|las)\s+quiero\b/',
        '/\bme\s+(llevo|quedo\s+con)\b/',
        '/\b(apartame|aparteme|apartemelo|apartemelos)\b/',

        // ── De los chats reales (los que se escapaban) ──────────────────────

        // "me regala un paquetito", "deme ese", "regáleme dos", "me aparta 3
        // bolsas". En El Salvador "me regala" es "me vende". Frenado si lo que
        // sigue es información: "regáleme el precio", "me regala su número".
        '/\bme\s+(regala|regalas|regalan|da|das|dan|vende|vendes|venden|despacha|aparta|apartas|aparten)\s+(un|una|unos|unas|dos|tres|cuatro|\d+|otro|otra|el|la|los|las|ese|esa|esos|esas|este|estos|paquet\w*|bolsa\w*|fardo\w*)\b(?!\s+(el\s+|la\s+|los\s+|las\s+|su\s+|sus\s+)?(precio|precios|foto|fotos|imagen|imagenes|numero|cuenta|informacion|info|datos|direccion|ubicacion|link|enlace|total|catalogo))/',
        '/\b(regaleme|regalame|regalenme|deme|dame|denme|vendame|vendeme|despacheme|apartame|aparteme)\s+(un|una|unos|unas|dos|tres|cuatro|\d+|otro|otra|el|la|los|las|ese|esa|esos|esas|este|esta|estos|estas)\b(?!\s+(el\s+|la\s+|los\s+|las\s+|su\s+|sus\s+)?(precio|precios|foto|fotos|imagen|imagenes|numero|cuenta|informacion|info|datos|direccion|ubicacion|link|enlace|total|catalogo))/',
        '/\b(mandarme|enviarme|traerme)\s+(un|una|unos|dos|tres|\d+)\s+(paquet|bolsa|calzon|panal|pamper)/',

        // Volver a pedir lo mismo: "de los mismos", "lo mismo que me manda
        // siempre", "mismo pedido de la vez pasada", "de estos mismos".
        '/\b(manda|mande|mandeme|envie|envieme|envia|regala|regaleme|deme|dame|necesito|quiero|ocupo)\w*\s+(de\s+)?(los|las|lo|el|la|del)\s+mism[oa]s?\b/',
        '/\b(los|las|lo|la|el)\s+(mism[oa]s?\s+)?(que|q)\s+(siempre\s+)?me\s+(manda|envia|mandan|envian|mando|envio)\b/',
        '/\b(mismo|misma)\s+pedido\b|\bpedido\s+(de\s+)?(la\s+)?vez\s+pasada\b|\b(la|lo)\s+mism[oa]\s+de\s+la\s+vez\s+pasada\b/',
        '/\bde\s+(estos|esos|este|ese|estas|esas)\s+mism[oa]s?\b|\b(los|las)\s+mism[oa]s\s+(\d+|dos|tres|cuatro)\b/',

        // Señalando lo que vio: "esos quiero", "quiero ese", "de este me
        // manda", "mándelos", "si me los puede mandar".
        '/\b(quiero|necesito|ocupo|me\s+manda|mandeme|envieme)\s+(de\s+)?(ese|esa|esos|esas|este|esta|estos|estas)\b/',
        '/\b(de\s+)?(ese|esa|esos|esas|este|esta|estos|estas)\s+(me\s+)?(quiero|necesito|ocupo|manda|mande|me\s+lo\s+manda)\b/',
        '/\b(mandelos|mandelas|mandelo|mandela|envielos|envielas|envielo|enviela)\b/',
        '/\bme\s+(los|las|lo|la)\s+(puede|podria|pueden|podrian|pueda)\s+(mandar|enviar|traer)\b/',

        // Con la cantidad o la talla adelante: "3 me manda", "2 necesito",
        // "L necesito", "quiero XXXL", "quiero de día", "quiero uno de noche".
        '/\b(\d+|dos|tres|cuatro|cinco)\s+(paquetes?\s+|bolsas?\s+)?(me\s+manda|me\s+trae|necesito|quiero|ocupo)\b/',
        '/\b(\d+|dos|tres|cuatro)\s+(paquetes|bolsas|fardos)\s+(las|los)\s+(que|q)\s+quiero\b/',
        '/\b(quiero|necesito|ocupo)\s+(la\s+|el\s+)?(talla\s+)?(xxxl|xxl|xl|rn|xxg|xg)\b/',
        '/\b(talla\s+)?(xxxl|xxl|xl|rn|l|m|s|g)\s+(necesito|quiero|ocupo)\b/',
        '/\b(quiero|necesito|ocupo)\s+(uno|una|dos|tres|\d+)?\s*de\s+(dia|noche|cinta|calzon\w*|recien)\b/',
        '/\b(necesito|ocupo)\s+(la|el)\s+talla\b/',
        '/\bquiero\s+(el|la|los|las)\W+de\s/',
        '/\bquiero\s+(la\s+|una\s+)?(oferta|promo|promocion)\b/',
        '/\b(quiero|quisiera|quiera)\s+(ordenar|encargar)\b/',
        '/\b(necesito|ocupo)\s+(un\s+)?pedido\b/',
        '/\b(necesito|ocupo|quiero)\s+(panpers?|panperes|pamperes|pampers?)\b/',

        // "me ayuda con el pedido de calzoncitos de noche talla L", "ayúdeme
        // con 2 de noche", "me puede ayudar con unos pampers". Frenado si lo
        // que sigue es información: "me ayuda con el precio".
        '/\b(me\s+)?(ayuda|ayude|ayudas|ayudan|ayudeme|ayudame|ayudenme|puede\s+ayudar|podria\s+ayudar|pueden\s+ayudar|podrian\s+ayudar)\s+con\s+(el|un|una|unos|unas|mi|los|las|otro|otra|dos|tres|cuatro|\d+)?\s*(pedido|paquet\w*|bolsa\w*|panal\w*|pamper\w*|panper\w*|calzon\w*|talla|de\s+(noche|dia|cinta))/',
        // "el pedido de calzoncitos", "un pedido de 3 paquetes"
        '/\bpedido\s+de\s+(\d+|dos|tres|cuatro|unos|unas|los|las|un|una)?\s*(paquet\w*|bolsa\w*|panal\w*|pamper\w*|panper\w*|calzon\w*|talla|cinta)/',
        // "para pedir", "puedo pedir", "cómo pido", "le pido"
        '/\b(para|puedo|podria|como)\s+(pedir|pido|encargar|ordenar)\b/',

        // "quería encargar pampers", "queríamos pedir", "quería unos pañales"
        '/\b(queria|queriamos|quisieramos|quiero|quisiera|deseaba|necesitaba|ocupaba)\s+(encargar|encargarle|pedir|pedirle|comprar|comprarle|ordenar|llevar|apartar)\b(?!\s+(foto|fotos|imagen|imagenes|informacion|info|precio|precios|ubicacion|catalogo|cotizacion|numero|cuenta))/',
        '/\b(queria|queriamos|deseaba|necesitaba|ocupaba)\s+(unos\s+|unas\s+|un\s+|una\s+|los\s+|las\s+|\d+\s+|dos\s+|tres\s+)?(paquetes?\s+(de\s+)?)?(pampers?|panpers?|pamperes|panal\w*|calzon\w*|pants)\b/',

        // Más formas de los chats reales: "me gustaría comprar dos bolsitas",
        // "quisiera #3 paquetes", "hoy quisiera el paquete que trae 44",
        // "así sería mi pedido", "me envía este pedido", "podría traérmelo en
        // talla M", "ordenaré esos", "pero quiero de los de la bolsa blanca".
        '/\bme\s+gustaria\s+(comprar|pedir|encargar|ordenar|llevar)\b(?!\s+(informacion|info|precio|precios))/',
        '/\bquisiera\s+(#?\d+|el\s+paquete|los\s+paquetes|unos|unas|normales|de\s+(dia|noche|cinta|calzon\w*))/',
        '/\b(asi\s+seria|seria)\s+mi\s+pedido\b|\bmi\s+pedido\s+(seria|es)\b/',
        '/\bme\s+(envia|manda|mandan|envian)\s+(este|ese|el)\s+pedido\b/',
        '/\b(podria|puede|pueden|podrian)\s+(traermelo|traermelos|mandarmelo|mandarmelos|enviarmelo|enviarmelos)\b/',
        '/\b(ordenare|ordeno|pedire|encargare|me\s+llevare)\b/',
        '/\bquiero\s+de\s+(los|las|la|el)\s+de\b/',
        // Condicional y futuro: "pediría estos", "me llevaría dos", "compraría el
        // de noche", "ordenaría esos", "pediré uno". (No "le pido disculpas" ni
        // "pido información".)
        '/\b(pediria|pediriamos|pedire|pediremos|me llevaria|llevaria|llevariamos|compraria|comprariamos|ordenaria|encargaria|ocuparia|ocupariamos|querria|me quedaria con)\b(?!\s+(la\s+|el\s+|mas\s+)?(informacion|info|precio|precios|foto|fotos|catalogo|disculpa|disculpas|perdon|favor|que me))/',
        '/\b(pido|pedimos)\s+(este|esta|estos|estas|ese|esa|esos|esas|uno|una|dos|tres|\d+|el|la|los|las|de\s+(este|ese|estos|esos))\b(?!\s+(informacion|info|precio|disculpa|favor))/',
        // "Quisiéramos probar estos", "vamos a probar esos", "queremos probarlos".
        '/\b(quiero|quisiera|quisieramos|queremos|queria|queriamos|vamos a|voy a|me gustaria)\s+(probar|probarlos|probarlas|probarlo|probarla)\b(?!\s+(la|el)\s+talla)/',

        // Vuelve por algo que estaba agotado: "aún no tienen de estos", "ya
        // hay de los que pido siempre", "ya les vino de este pamper", "ya
        // tienen la talla S". Quiere comprarlo apenas haya.
        '/\b(aun|todavia|ya)\s+(no\s+)?(tienen|tiene|tendran|tendra|hay|ay|habra|habran|les\s+(llego|llegaron|vino|vinieron|entro|entraron)|le\s+(llego|vino|entro))\s+(de\s+)?(estos|esos|este|ese|estas|esas|los|las|el|la|del|pampers?|panpers?|panal\w*|calzon\w*|talla)\b(?!\s+(pedido|paquete\s+que|guia|envio))/',
        '/\b(ya\s+)?(hay|ay|habra|habran|tienen)\s+(de\s+)?(los|las|lo|el)\s+(que\s+)?(pido|compro|me\s+mandan|llevo)\s+siempre\b/',
        '/^(?!.*(cuanto|precio|\?)).*\b(un|una|dos|tres|cuatro|cinco|\d+)\s+(paquetes?|bolsas?|bolsitas?)\s+(de|del)\s/',

        // Solo la cantidad, citando la tarjeta o después de verla: "2 paquetes",
        // "un paquete por favor", "3 bolsas de esos". (Claudia, 28/11: citó el
        // Magic XXXL, escribió "2 paquetes" y no pasó a Pedidos.)
        '/^(?!.*(cuanto|precio|\?|tiene|tienen|hay|trae|traen|vienen|viene)).{0,12}\b(un|uno|una|dos|tres|cuatro|cinco|seis|\d+)\s+(paquetes?|paquetitos?|bolsas?|bolsitas?|fardos?)\b(\s+(por\s+favor|porfa|porfis|xfa|xfavor|nada\s+mas|de\s+(ese|este|esos|estos|esas|estas)|de\s+la\s+talla\s+\w+|talla\s+\w+|para\s+\w+(\s+\w+)?))*\W*$/',
        // "Siempre talla XXXL", "igual la talla M": lo mismo de siempre.
        '/^(siempre|igual|la\s+misma)\s+(la\s+|en\s+)?talla\s+(rn|s|m|l|g|xl|xg|xxl|xxg|xxxl|xxxg|\d)\b/',
    ];

    /**
     * ¿El cliente está diciendo que quiere comprar?
     *
     * Solo reglas, sin IA, y a propósito: esto se pregunta con CADA mensaje
     * que entra, en el mismo instante en que llega. Una llamada a la IA acá
     * tardaría segundos por mensaje — y el aviso de WhatsApp se corta si
     * tardamos, que es lo que ya hizo perder mensajes una vez.
     *
     * Primero se descartan las negaciones: "ya no lo quiero", "no me mande
     * otro". Ahí las frases de arriba también calzan, y significan lo
     * contrario.
     */
    public static function quierePedir(?string $texto): bool
    {
        $t = mb_strtolower(trim((string) $texto));
        if ($t === '' || mb_strlen($t) < 4) return false;

        $t = strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        $t = preg_replace('/\s+/u', ' ', $t);

        // "no lo quiero", "ya no quiero", "todavía no me mande", "tampoco"
        if (preg_match(
            '/\b(no|ya\s+no|todavia\s+no|aun\s+no|tampoco|nunca)\s+(me\s+)?(lo\s+|los\s+|la\s+|las\s+)?'
            . '(quiero|quisiera|deseo|necesito|ocupo|mande|mandes|envie|envies|traiga)\b/',
            $t
        )) {
            return false;
        }

        foreach (static::QUIERE_PEDIR as $patron) {
            if (preg_match($patron, $t)) return true;
        }

        return false;
    }

    /**
     * Vos (o el equipo) le dijiste al cliente que se lo mandás: "Entonces le
     * mando 2 de talla M", "se lo envío hoy", "le preparo su pedido". Eso es
     * un pedido en marcha: el chat va a Pedidos aunque el cliente no haya
     * escrito "quiero".
     *
     * Tiene que hablar de PRODUCTO (talla, paquete, calzoncito, cinta, su
     * pedido…). "Le mando la foto", "le mando el catálogo", "le mando la guía"
     * o "le mando la ubicación" no cuentan.
     */
    public static function wilConfirmaPedido(?string $texto): bool
    {
        $t = mb_strtolower(trim((string) $texto));
        if ($t === '' || mb_strlen($t) < 8 || mb_strlen($t) > 400) return false;
        $t = strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        $t = preg_replace('/\s+/u', ' ', $t);

        // Pedirle los datos para el envío ("Solo me ayuda con su nombre y su
        // dirección", "me regala su nombre completo") o decirle cuándo sale
        // ("se los estaría enviando mañana"): eso ya es un pedido, aunque no
        // nombre el producto.
        if (preg_match('/\bme\s+(ayuda|ayudas|regala|regalas|da|das|pasa|pasas|brinda|confirma|comparte|escribe|proporciona)\s+(con\s+)?(su|sus|tu|tus)\s+(nombre|nombres|direccion|datos)\b/', $t)
            || preg_match('/\b(ayudeme|ayudenme|ayudame|regaleme|regalame|deme|dame|paseme|pasame|digame|brindeme|confirmeme|escribame|mandeme|envieme)\s+(con\s+)?(su|sus|tu|tus)\s+(nombre|nombres|direccion|datos)\b/', $t)
            || preg_match('/\b(su|sus)\s+(nombre\s+(completo\s+)?y\s+(su\s+)?direccion|datos\s+para\s+(el\s+)?envio)\b/', $t)
            || preg_match('/\bse\s+(lo|los|la|las)\s+(estaria|estariamos|estare|estaremos|voy\s+a\s+estar|vamos\s+a\s+estar)\s+(enviando|mandando|despachando)\b/', $t)
            // "Lo tendría que enviar el lunes", "puedo enviárselo el lunes",
            // "yo lo mando viernes para que le llegue el sábado" (aunque venga
            // pegado: "yiblo mando viernes").
            || preg_match('/\b(se\s+)?(lo|los|la|las|le)\s+(tendria|tendriamos|tengo|tenemos)\s+que\s+(enviar|mandar|despachar)\b/', $t)
            || preg_match('/\b(enviarselo|enviarselos|enviarsela|mandarselo|mandarselos|mandarsela|despacharselo)\s+(el\s+|este\s+|hoy|manana)?\s*(lunes|martes|miercoles|jueves|viernes|sabado|domingo|hoy|manana)?\b/', $t)
            || preg_match('/(lo|los|la|las)\s+(mando|envio|mandamos|enviamos|despacho)\s+(el\s+|este\s+)?(lunes|martes|miercoles|jueves|viernes|sabado|domingo|hoy|manana)\b/', $t)) {
            return true;
        }

        // Preguntas ("¿le mando talla M?") y negaciones no son pedido.
        if (str_contains($t, '?') || preg_match('/\b(no|todavia no|aun no)\s+(se\s+)?(le\s+|lo\s+|los\s+)?(mando|envio|mandamos|enviamos|puedo)\b/', $t)) return false;

        $verbo = '/\b((yo\s+)?(se\s+)?(le|les|lo|los|la|las|se lo|se los|se la|se las)\s+(mando|envio|mandamos|enviamos|despacho|despachamos|preparo|preparamos|alisto|alistamos|apartamos|aparto|separo|separamos)'
               . '|(le|les)\s+(voy|vamos)\s+a\s+(mandar|enviar|preparar|despachar|alistar|apartar)'
               . '|(le|les)\s+hago\s+(la|su)\s+orden|le\s+(armo|preparo)\s+(el|su)\s+pedido)\b/';
        if (! preg_match($verbo, $t)) return false;

        // De qué habla: producto sí; foto, catálogo, enlace, guía, ubicación no.
        if (preg_match('/\b(foto|fotos|imagen|imagenes|catalogo|opciones|presentaciones|enlace|link|guia|rastreo|ubicacion|numero|cuenta|comprobante|audio|video|mensaje|precio|precios|tabla|informacion)\b/', $t)) return false;
        // Dudas, historia y explicaciones: "no sé si le mando L", "la última
        // vez le mandamos XXL", "los mandamos desde San Miguel", devoluciones.
        if (preg_match('/\b(no se si|nose si|la ultima vez|la vez pasada|desde san miguel|mandamos desde|enviamos desde|devoluci\w*|reclamo)\b/', $t)) return false;

        return (bool) preg_match('/\b(talla|tallas|paquete|paquetes|paquetito|calzon\w*|cinta\w*|magic|jumbo|panal\w*|pamper\w*|pedido|orden|xl|xxl|xxxl|rn|\d+\s+de\s+(esos|estos|esas|estas))\b|\b(s|m|l)\b(?=\s|$|[.,!])/', $t);
    }

    /**
     * Las formas de decirle a un cliente que algo no hay, como las escribís.
     *
     * Igual que con los pedidos: el mensaje se compara en minúsculas y sin
     * tildes. Para sumar una frase, un renglón más.
     *
     * El cuidado principal es "no hay" y "no tenemos", que también son "no hay
     * problema" o "no tenemos envío los domingos". Por eso esas dos solo
     * cuentan si enseguida viene algo de producto: la talla, el paquete, "de
     * esa", "en ese".
     */
    private const DICE_AGOTADO = [
        // "se nos agotó", "está agotada", "se agotaron"
        '/\bagot(o|ado|ada|ados|adas|aron|amos|adito|adita|e)\b/',

        // "se nos acabó la XL", "se terminaron"
        '/\bse\s+(nos\s+)?(acabo|acabaron|termino|terminaron)\b/',

        // "no tenemos esa talla", "ya no hay de ese", "no nos queda talla M".
        // Lo de producto tiene que venir enseguida (hasta 12 letras después).
        '/\bno\s+(hay|tenemos|tengo|nos\s+quedan?|me\s+quedan?|contamos\s+con|disponemos\s+de|manejamos)\b'
            . '(?=.{0,12}\b(talla|tallas|paquete|paquetes|existencia|existencias|stock|disponible|de\s+es[aeo]s?|en\s+es[aeo]s?)\b)/',

        // "sin existencia", "fuera de stock", "no está disponible"
        '/\b(sin|fuera\s+de)\s+(existencia|existencias|stock)\b/',
        '/\bno\s+(esta|estan)\s+disponibles?\b/',

        // "le avisamos cuando nos llegue", "le aviso apenas lo tengamos".
        // Con cualquier forma de avisar: aviso, avisamos, avisaremos, le
        // escribo, le informo.
        //
        // OJO con "su": "le avisamos cuando llegue SU pedido" es un aviso de
        // ENVÍO, no de agotado. Si después de "llegue" viene "su", no cuenta.
        '/\b(le|les|te)\s+(aviso|avisamos|avisare|avisaremos|informo|informamos|escribo|escribimos)\s+'
            . '(cuando|apenas|en\s+cuanto|al)\s+(nos\s+)?'
            . '(llegue|lleguen|entre|entren|vuelva|vuelvan|haya|tengamos|tenerlo|tenerla|tenerlos|tenerlas'
            . '|este\s+disponible|esten\s+disponibles|(lo|la|los|las)\s+tengamos|(lo|la|los|las)\s+tenga)\b'
            . '(?!\s+(su|sus|tu|tus)\b)/',

        // Al revés: "en cuanto lo tengamos le avisamos", "apenas nos entre le escribo"
        '/\b(cuando|apenas|en\s+cuanto|al)\s+(nos\s+)?'
            . '(llegue|lleguen|entre|entren|vuelva|vuelvan|haya|tengamos|tenerlo|tenerla|tenerlos|tenerlas'
            . '|(lo|la|los|las)\s+tengamos|(lo|la|los|las)\s+tenga)\b'
            . '(?!\s+(su|sus|tu|tus)\b).{0,20}\b(le|les|te)\s+(aviso|avisamos|avisare|avisaremos|informo|informamos|escribo|escribimos)\b/',

        // "tenerlo le avisamos", así, sin nada antes
        '/\b(tenerlo|tenerla|tenerlos|tenerlas)\b.{0,10}\b(le|les|te)\s+(aviso|avisamos|avisare|avisaremos)\b/',
    ];

    /** ¿Este mensaje le dice al cliente que algo está agotado? */
    public static function diceAgotado(?string $texto): bool
    {
        $t = mb_strtolower(trim((string) $texto));
        if ($t === '' || mb_strlen($t) < 5) return false;

        $t = strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        $t = preg_replace('/\s+/u', ' ', $t);

        foreach (static::DICE_AGOTADO as $patron) {
            if (preg_match($patron, $t)) return true;
        }

        return false;
    }

    /**
     * Le dijiste que algo está agotado: va a la lista de "Agotados".
     *
     * Solo se agrega, no se saca nada. Es la lista de a quién volver a
     * ofrecerle cuando entre la mercadería, y la depurás vos.
     */
    public static function marcarAgotado(WaConversacion $conv): void
    {
        $e = WaEtiqueta::porRol('agotado');
        if ($e) $conv->etiquetas()->syncWithoutDetaching([$e->id]);
    }

    /**
     * Recorre TODO el historial y marca como "Agotados" las conversaciones
     * donde alguna vez se le dijo al cliente que algo no había.
     *
     * Para recuperar lo que pasó antes de que existiera la regla. Se corre
     * una vez, al subir el cambio.
     *
     * Primero se filtra en la base con un LIKE grueso —rápido, trae de más—
     * y después cada mensaje pasa por las reglas de verdad, que son las que
     * descartan "no hay problema" y compañía.
     *
     * @return int cuántas conversaciones se marcaron
     */
    public static function marcarAgotadosDelHistorial(): int
    {
        $e = WaEtiqueta::porRol('agotado');
        if (! $e) return 0;

        $ids = [];

        \App\Models\WaMensaje::where('direccion', 'saliente')
            ->whereNotNull('texto')
            ->where(function ($q) {
                foreach (['%agot%', '%no hay%', '%no tenemos%', '%no tengo%', '%no nos queda%',
                          '%se nos acab%', '%se acab%', '%se termin%', '%existencia%', '%stock%',
                          '%disponible%', '%aviso cuando%', '%le aviso%'] as $pista) {
                    $q->orWhere('texto', 'like', $pista);
                }
            })
            ->select(['id', 'conversacion_id', 'texto'])
            ->chunkById(500, function ($mensajes) use (&$ids) {
                foreach ($mensajes as $m) {
                    if (static::diceAgotado($m->texto)) $ids[$m->conversacion_id] = true;
                }
            });

        if (! $ids) return 0;

        $e->conversaciones()->syncWithoutDetaching(array_keys($ids));

        return count($ids);
    }

    /** ¿Este texto lleva el enlace de rastreo? */
    public static function llevaRastreo(?string $texto): bool
    {
        $t = trim((string) $texto);
        if ($t === '') return false;

        return mb_stripos($t, '/rastreo') !== false;
    }

    /**
     * Se llama con cada mensaje nuevo, venga de donde venga.
     *
     * EL RECORRIDO COMPLETO, en el orden en que pasa:
     *
     *   orden de envío en el chat   → Pedidos
     *   enlace de rastreo mandado   → Preparados      (acá)
     *   foto de la etiqueta mandada → Entregados      (FotosAlChat::mandarUna)
     *
     * Cada paso tiene su propia señal, y eso es lo que hace útil la lista: una
     * conversación que se quedó en Preparados es una a la que le salió el
     * enlace pero NO la foto. Con los dos pasos pegados en uno, esa diferencia
     * no se podía ver.
     *
     * El orden de las preguntas importa: primero el rastreo. Un mensaje que
     * lleva el enlace es un paso más adelante, aunque de casualidad también
     * mencione un total.
     */
    public static function alGuardarMensaje(?WaConversacion $conv, ?string $texto, bool $delCliente = false, bool $automatico = false): void
    {
        if (! $conv) return;

        // Para el historial de etiquetas: qué mensaje la puso o la quitó.
        \App\Models\WaConversacionEtiqueta::$motivo = ($delCliente ? 'cliente' : ($automatico ? 'mensaje automático' : 'tienda'))
            . ' escribió: «' . \Illuminate\Support\Str::limit(trim(preg_replace('/\s+/u', ' ', (string) $texto)), 110) . '»';

        // "Para el sábado": se anota la fecha de entrega (la víspera, alerta).
        if (! $automatico) {
            try { static::anotarFecha($conv, $texto); } catch (\Throwable $e) {}
        }

        try {
            if (static::llevaRastreo($texto)) {
                static::marcarProcesada($conv);

                // El enlace ya salió —desde el panel o desde el teléfono—:
                // se da por mandado, para que no vuelva a salir solo cuando
                // el cliente escriba.
                EnlacesPendientes::darPorMandados($conv);
                return;
            }

            if (static::pareceOrden($texto)) {
                static::marcarPedido($conv);
                return;
            }

            // El cliente dijo que quiere comprar, con cualquiera de las mil
            // formas de decirlo. Va a Pedidos para que no se pierda; si al
            // final no se concretó, lo sacás vos al depurar la pestaña.
            // Si lo está atendiendo el asistente, lo marca él mismo apenas
            // empieza a contestar (marcarlo acá, antes, le pondría la etiqueta
            // de pedido y el asistente creería que hay un pedido abierto).
            if ($delCliente && static::quierePedir($texto)
                && ! \App\Services\Asistente\Asistente::loTiene($conv)) {
                static::marcarIntencion($conv);
            }

            // Se le dijo el precio del envío y contesta que sí ("vaya, no hay
            // problema", "está bien", "sí lo quiero"): AHORA sí es pedido.
            // (Antes pasaba a Pedidos apenas se le decía el envío, aunque no
            // contestara nunca más: falsos positivos.)
            if ($delCliente && ! \App\Services\Asistente\Asistente::loTiene($conv) && static::afirmaTrasEnvio($conv, $texto)) {
                static::marcarIntencion($conv);
            }

            // Le dijiste que se lo mandás ("Entonces le mando la talla M"):
            // también es un pedido en marcha. Solo lo que escribe una persona.
            if (! $delCliente && ! $automatico && static::wilConfirmaPedido($texto)) {
                static::marcarIntencion($conv);
            }

            // Le dijiste que algo no hay: a "Agotados", para volver a
            // ofrecérselo cuando entre. Solo lo que escribís VOS — si el
            // cliente dice "ya se le agotó la paciencia", no cuenta.
            if (! $delCliente && static::diceAgotado($texto)) {
                static::marcarAgotado($conv);
            }
        } catch (\Throwable $e) {
            // Etiquetar es una comodidad. Que falle no puede costar un mensaje
            // ni tumbar el webhook.
            Log::warning('Etiquetado automático: ' . $e->getMessage());
        } finally {
            \App\Models\WaConversacionEtiqueta::$motivo = null;
        }
    }

    // ── Pedidos para otro día ───────────────────────────────────────────────

    /**
     * "Me lo manda para el sábado", "que le llegue el lunes", "lo puedo
     * recibir el 5 de diciembre": la fecha en que lo quiere recibir. null si
     * no dice una (o es pregunta: "¿entregan el sábado?"). Mañana no cuenta:
     * eso es el flujo normal.
     */
    public static function fechaPedida(?string $texto, $ahora = null): ?\Carbon\Carbon
    {
        $t = mb_strtolower(trim((string) $texto));
        if ($t === '' || mb_strlen($t) > 500 || str_contains($t, '?')) return null;
        $t = strtr($t, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        $t = preg_replace('/\s+/u', ' ', $t);
        if (preg_match('/^(entregan|trabajan|hay|abren|atienden|reparten|llegan|hacen|tienen|el repartidor)\b/', $t)) return null;

        $hoy = \Carbon\Carbon::parse($ahora ?: now())->timezone('America/El_Salvador')->startOfDay();

        // Fecha con número: "el 5 de diciembre", "para el 12 de enero".
        $meses = ['enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4, 'mayo' => 5, 'junio' => 6, 'julio' => 7,
                  'agosto' => 8, 'septiembre' => 9, 'setiembre' => 9, 'octubre' => 10, 'noviembre' => 11, 'diciembre' => 12];
        if (preg_match('/\b(para el|el|recib\w* el|llegue el|entreg\w* el)\s+(dia\s+)?(\d{1,2})\s+de\s+(' . implode('|', array_keys($meses)) . ')\b/', $t, $m)) {
            try {
                $f = \Carbon\Carbon::create((int) $hoy->year, $meses[$m[4]], (int) $m[3], 0, 0, 0, 'America/El_Salvador');
                if ($f->lt($hoy)) $f->addYear();
                return $f->diffInDays($hoy, true) >= 2 && $f->diffInDays($hoy, true) <= 45 ? $f : null;
            } catch (\Throwable $e) {
                return null;
            }
        }

        $d = '(lunes|martes|miercoles|jueves|viernes|sabado|domingo)';
        $dia = null;
        if (preg_match('/\b(llegue|llegara|lleguen|recib\w*|reciba|entreg\w*|tenerlo|tenerlos)\s+((por lo menos|a mas tardar|hasta|ya)\s+)?(el\s+|este\s+|para\s+el\s+)?(dia\s+)?' . $d . '\b/', $t, $m)) {
            $dia = $m[6];
        } elseif (preg_match('/\bpara\s+(el\s+|este\s+)?(dia\s+)?' . $d . '\b/', $t, $m)) {
            $dia = $m[3];
        }
        if (! $dia) return null;
        // "No estoy el sábado", "el sábado no puedo".
        if (preg_match('/\bno\s+(\w+\s+){0,2}(el\s+)?' . $dia . '\b|\b' . $dia . '\s+no\b/', $t)) return null;

        $num = ['lunes' => 1, 'martes' => 2, 'miercoles' => 3, 'jueves' => 4, 'viernes' => 5, 'sabado' => 6, 'domingo' => 7][$dia];
        $faltan = ($num - $hoy->dayOfWeekIso + 7) % 7;
        if ($faltan === 0) $faltan = 7;
        if ($faltan <= 1) return null;   // mañana: el flujo de siempre
        return $hoy->copy()->addDays($faltan);
    }

    /** El día que hay que mandarlo para que llegue esa fecha (la víspera; si cae domingo, el sábado). */
    public static function mandarEl(\Carbon\Carbon $entrega): \Carbon\Carbon
    {
        $m = $entrega->copy()->subDay();
        if ($m->dayOfWeekIso === 7) $m->subDay();
        return $m;
    }

    /** Si el mensaje dice para qué día lo quiere, queda anotado en el chat. */
    public static function anotarFecha(WaConversacion $conv, ?string $texto): void
    {
        if (! WaConversacion::columnaExiste('wa_conversaciones', 'entregar_el')) return;
        $f = static::fechaPedida($texto);
        if (! $f) return;

        $conv->forceFill([
            'entregar_el'    => $f->toDateString(),
            'entregar_nota'  => \Illuminate\Support\Str::limit(trim(preg_replace('/\s+/u', ' ', (string) $texto)), 180),
            'entregar_desde' => now(),
        ])->save();
    }

    /**
     * Hay una orden nueva en esta conversación.
     *
     * Una orden nueva EMPIEZA EL RECORRIDO DE CERO. Eso significa soltar las
     * etiquetas del pedido anterior y olvidar la guía vieja que se estaba
     * vigilando.
     *
     * Sin esto pasaba algo grave: un cliente que ya había recibido su pedido
     * volvía a pedir, la conversación quedaba marcada "Pedidos" Y "Entregados"
     * a la vez, y en la siguiente revisión el vigilante miraba la guía VIEJA
     * —que seguía entregada— y le quitaba el "Pedidos". El pedido nuevo
     * desaparecía del tablero y nadie lo armaba.
     */
    public static function marcarPedido(WaConversacion $conv): void
    {
        $pedido = WaEtiqueta::porRol('pedido');
        if (! $pedido) return;

        // syncWithoutDetaching: no le toca las etiquetas que no son del
        // recorrido. Si además está marcada como "San Miguel", sigue estándolo.
        $conv->etiquetas()->syncWithoutDetaching([$pedido->id]);

        // Fuera las del recorrido anterior.
        foreach (['procesada', 'entregada'] as $rol) {
            $e = WaEtiqueta::porRol($rol);
            if ($e) $conv->etiquetas()->detach($e->id);
        }

        // Y a olvidar la guía anterior: si no, el vigilante seguiría
        // preguntando por un paquete que ya llegó hace una semana.
        try {
            $conv->forceFill([
                'guia'              => null,
                'etapa_envio'       => null,
                'entregas_seguidas' => 0,
                'revisado_at'       => null,
            ])->save();
        } catch (\Throwable $e) {
            // Si las columnas todavía no existen, no pasa nada: el etiquetado
            // es lo que importa.
        }
    }

    /**
     * El cliente dijo que quiere comprar. SOLO se le agrega "Pedidos".
     *
     * A diferencia de marcarPedido(), acá no se suelta nada ni se reinicia el
     * recorrido. Y la diferencia importa: una intención no es una orden. El
     * cliente que está en Preparados esperando su paquete y escribe "me manda
     * otro para mi hermana" sigue teniendo un paquete en camino. Si esto le
     * sacara la etiqueta de Preparados, su envío actual desaparecería de la
     * lista donde se controla.
     *
     * Así queda en las dos pestañas a la vez, que es exactamente lo que pasa:
     * tiene un pedido en curso Y quiere otro. Al depurar Pedidos, decidís.
     */
    /**
     * ¿Contesta que sí justo después de que se le dijo el envío? Mira el
     * último mensaje nuestro: si es la leyenda del envío ("El envío más
     * barato…", "lleve lo que lleve") y ella responde afirmativo.
     */
    public static function afirmaTrasEnvio(WaConversacion $conv, ?string $texto): bool
    {
        $n = \App\Services\Asistente\Entender::normalizar($texto);
        if ($n === '') return false;
        $si = \App\Services\Asistente\Entender::siNo($texto) === true
            || static::quierePedir($texto)
            || preg_match('/^(no hay problema|me parece|si me parece|esta bueno|si esta bien|ok esta bien|si gracias|si por favor|me interesa|si me interesa|de acuerdo|esta bien|perfecto|dale|vaya|claro)\b/', $n);
        if (! $si) return false;
        try {
            $ult = \App\Models\WaMensaje::where('conversacion_id', $conv->id)->where('direccion', 'saliente')
                ->where('created_at', '>=', now()->subDays(2))->orderByDesc('id')->value('texto');
            return (bool) preg_match('/env[ií]o m[aá]s barato|lleve lo que lleve|lleves lo que lleves|cobra \$?\d|el env[ií]o es de \$/iu', (string) $ult);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function marcarIntencion(WaConversacion $conv): void
    {
        $pedido = WaEtiqueta::porRol('pedido');
        if (! $pedido) return;

        $conv->etiquetas()->syncWithoutDetaching([$pedido->id]);
    }

    /**
     * Esta conversación ya tiene su guía y su enlace mandado.
     *
     * Acá sí se quita la de "pedido": lo que se está diciendo es que pasó de
     * una etapa a la otra, y dejar las dos puestas haría que apareciera en los
     * dos filtros a la vez.
     */
    public static function marcarProcesada(WaConversacion $conv): void
    {
        $lista = WaEtiqueta::porRol('procesada');
        if ($lista) $conv->etiquetas()->syncWithoutDetaching([$lista->id]);

        $pedido = WaEtiqueta::porRol('pedido');
        if ($pedido) $conv->etiquetas()->detach($pedido->id);

        // "OK." es tu pestaña de "ya lo revisé, listo para la guía". Con la
        // guía hecha ya cumplió: se quita, igual que Pedidos. No tiene papel
        // propio, así que se reconoce por el nombre (OK, OK., ok).
        try {
            $ok = WaEtiqueta::all()->filter(fn ($e) => preg_match('/^\s*ok\.?\s*$/i', (string) $e->nombre))->pluck('id')->all();
            if ($ok) $conv->etiquetas()->detach($ok);
        } catch (\Throwable $e) {
            // Sin esto la guía igual quedó hecha.
        }

        // Que los contadores de las pestañas se actualicen ya, no al minuto.
        try { \Illuminate\Support\Facades\Cache::forget('wa:cuenta_etiquetas'); } catch (\Throwable $e) {}
    }

    /**
     * El courier confirmó la entrega.
     *
     * NO le toca el "Pedidos". Si esa etiqueta está puesta es porque llegó una
     * orden NUEVA después de este envío, y ese pedido todavía está por armarse.
     * Quitárselo acá lo borraba del tablero — que es lo que pasó.
     */
    public static function marcarEntregada(WaConversacion $conv): void
    {
        $fin = WaEtiqueta::porRol('entregada');
        if ($fin) $conv->etiquetas()->syncWithoutDetaching([$fin->id]);

        $lista = WaEtiqueta::porRol('procesada');
        if ($lista) $conv->etiquetas()->detach($lista->id);
    }

    /**
     * Se había marcado entregada y el courier se desdijo.
     *
     * Pasa: al repartidor se le va marcar entregado y lo corrige después. La
     * etiqueta tiene que poder volver, no solo avanzar — si solo avanzara, un
     * error de ellos se quedaría acá para siempre.
     */
    public static function volverAPreparada(WaConversacion $conv): void
    {
        $lista = WaEtiqueta::porRol('procesada');
        if ($lista) $conv->etiquetas()->syncWithoutDetaching([$lista->id]);

        $fin = WaEtiqueta::porRol('entregada');
        if ($fin) $conv->etiquetas()->detach($fin->id);
    }
}
