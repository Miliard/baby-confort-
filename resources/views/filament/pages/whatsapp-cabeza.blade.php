{{-- Estilos de la pantalla de WhatsApp. Van en el <head> una sola vez (render hook
     en AppServiceProvider): antes iban dentro del componente y se mandaban y se
     comparaban de nuevo en CADA clic y cada refresco (~70 KB cada vez). --}}
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Noto+Color+Emoji&display=swap">
<style>
    /* Las proporciones salen de medir Wasapi: lista de 400 px y separación de
       24 px. Con 320 el nombre y la vista previa quedaban apretados. */
    /* 132 px descontaba la barra de arriba MÁS los 64 de relleno de la sección.
       Ese relleno ya no existe, así que descontar de más dejaba espacio
       muerto abajo. Ahora solo se descuenta la barra. */
    .wa{display:grid;grid-template-columns:400px 1fr;gap:0;align-items:start;
        height:calc(100dvh - 72px);min-height:460px}

    @media(max-width:1200px){ .wa{grid-template-columns:340px 1fr} }

    /* ── Pantalla ancha: la lista crece y muestra más de cada plática ───────
       Con 2000 px el chat se llevaba 1600 y los globos no pasan de cierto
       ancho: el medio quedaba vacío. Ese ancho pasa a la lista, que muestra
       los dos mensajes de antes del último (.wa-hist): se ve de qué va cada
       chat sin entrar. El chat sigue teniendo de sobra (~1350 px). */
    @media(min-width:1400px){
        .wa{grid-template-columns:clamp(420px, 30vw, 620px) 1fr}
        .wa .wa-hist{display:block}   /* .wa delante: gana a la regla base de abajo */
    }

    /* Lista y chat pegados, como WhatsApp Web: un solo bloque con las
       esquinas redondeadas por fuera y una línea fina en medio. Antes eran dos
       tarjetas con 20 px de separación, y por ahí asomaba el fondo negro. */
    @media(min-width:901px){
        .wa-izq{border-top-right-radius:0 !important;border-bottom-right-radius:0 !important;border-right:none !important}
        .wa-der{border-top-left-radius:0 !important;border-bottom-left-radius:0 !important}
    }

    /* Los mensajes de antes del último, en la lista (solo pantalla ancha). */
    .wa-hist{display:none;margin-top:4px}
    .wa-hist-l{font-size:12.5px;line-height:1.35;color:var(--wa-suave);
               overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .wa-hist-l b{font-weight:700}
    .wa-hist-l.cli b{color:#e5695f}
    .wa-hist-l.yo b{color:#3fae7a}

    /* El título "WhatsApp" no dice nada que no se sepa por el menú de arriba,
       y se lleva casi 100 px de alto de conversación. */
    .fi-header{display:none !important}

    /* ── LA FRANJA NEGRA, POR FIN ───────────────────────────────────────────
       Filament envuelve la página en:

           <section class="flex flex-col gap-y-8 py-8">

       py-8 son 32 píxeles arriba y 32 abajo. Eso era la franja.

       Lo que me costó encontrarlo: esa sección NO lleva la clase "fi-page".
       Son utilidades de Tailwind y nada más. Estuve apagando .fi-page,
       .fi-main y .fi-main-ctn, que existen pero no eran las que ponían el
       espacio. Y midiendo tampoco se cerraba, porque el relleno está DENTRO
       del contenedor: no es un hueco entre dos elementos.

       :has() la agarra por lo único estable que tiene — contener el panel —
       en vez de por un nombre de clase que puede cambiar en la próxima
       versión. Va sin media query: el espacio sobra igual en la computadora. */
    section:has(.wa){padding-top:0 !important;padding-bottom:0 !important;
                     gap:0 !important}

    /* ── Y LA FRANJA DE LOS COSTADOS ────────────────────────────────────────
       Misma historia, otro elemento. El <main> es:

           <main class="fi-main mx-auto h-full w-full px-4 md:px-6 lg:px-8">

       px-4 md:px-6 lg:px-8 = 16 píxeles a cada lado, 24 en pantalla mediana,
       32 en la grande. Eso es lo que se ve como franja negra a izquierda y
       derecha.

       Ese relleno estaba apagado SOLO dentro del @media de 900. En la
       computadora seguía puesto, y es justo donde más molesta: son 64 píxeles
       de ancho que no son ni lista ni conversación.

       Mismo criterio que arriba: se agarra por contener el panel, no por el
       nombre de la clase. Así solo se apaga en esta página; el resto del admin
       conserva su aire. */
    main:has(.wa){padding-left:0 !important;padding-right:0 !important;
                  padding-top:0 !important;padding-bottom:0 !important;
                  max-width:100% !important}
    div:has(> main .wa){padding:0 !important}

    /* ── Gris secundario, uno por tema ──────────────────────────────────────
       Estaba escrito a mano, el mismo gris, en todos lados. Sobre el fondo
       oscuro da 5.6 de contraste y está bien; sobre blanco da 2.8, y el mínimo
       para texto es 4.5. O sea: en modo claro las horas, las ayudas y las
       vistas previas se leían mal. Un valor por tema lo arregla de una vez. */
    /* ── 😊 Emojis ── */
    .wa, .wa textarea, .wa input, .wa button{font-family:var(--font-family, 'Inter'), 'Noto Color Emoji', ui-sans-serif, system-ui, sans-serif}
    .wa-emo{font-family:'Noto Color Emoji', 'Apple Color Emoji', 'Segoe UI Emoji', sans-serif}
    .wa-emo-caja{position:absolute;bottom:115%;left:0;z-index:60;width:320px;max-width:86vw;background:#fff;color:#111;
        border:1px solid rgba(127,127,127,.3);border-radius:12px;padding:8px;box-shadow:0 8px 24px rgba(0,0,0,.18)}
    html.dark .wa-emo-caja{background:#1e293b;color:#e5e7eb}
    .wa-emo-buscar{width:100%;box-sizing:border-box;padding:7px 10px;border:1px solid rgba(127,127,127,.35);border-radius:8px;
        font-size:14px;background:transparent;color:inherit;margin-bottom:6px}
    .wa-emo-tabs{display:flex;justify-content:space-between;border-bottom:1px solid rgba(127,127,127,.25);padding-bottom:4px}
    .wa-emo-tabs .wa-emo{font-size:18px;padding:4px 3px;border:none;background:none;cursor:pointer;border-radius:6px;opacity:.6}
    .wa-emo-tabs .wa-emo.on{opacity:1;background:rgba(127,127,127,.18)}
    .wa-emo-titulo{font-size:11.5px;color:var(--wa-suave);margin:6px 2px 2px;text-transform:capitalize}
    .wa-emo-grilla{display:grid;grid-template-columns:repeat(8,1fr);gap:1px;height:230px;overflow-y:auto;align-content:start}
    .wa-emo-grilla .wa-emo{font-size:23px;line-height:1;padding:5px 0;border:none;background:none;cursor:pointer;border-radius:6px}
    .wa-emo-grilla .wa-emo:hover{background:rgba(127,127,127,.15)}
    .wa-emo-nada{grid-column:1/-1;font-size:13px;color:var(--wa-suave);padding:14px 4px;text-align:center}
    /* En el teléfono la fila de botones se desliza de lado (overflow-x), y eso
       recorta todo lo que se sale de ella: la caja se abría pero no se veía.
       Ahí la caja flota fija sobre la pantalla, de lado a lado, justo encima
       del botón (la altura la pone colocar() en el JS). */
    .wa-emo-caja.fijo{position:fixed;left:6px;right:6px;bottom:auto;width:auto;max-width:none;z-index:80}
    .wa-emo-caja.fijo .wa-emo-grilla{grid-template-columns:repeat(auto-fill,minmax(40px,1fr))}
    .wa-emo-caja.fijo .wa-emo-grilla .wa-emo{font-size:26px;padding:6px 0}
    :root{--wa-suave:#5b6b7f}
    html.dark{--wa-suave:#94a3b8}

    /* ── Los dos colores de "quién habló" ───────────────────────────────────
       Uno por tema, no un valor fijo: sobre fondo oscuro hacen falta tonos
       claros, y sobre blanco hacen falta oscuros. Los cuatro pasan el mínimo
       de contraste para texto (4.5), así que se leen de verdad, no solo se
       distinguen de lejos.

       Verdes y rojos apagados a propósito. Un verde o un rojo fuertes, en una
       lista entera y repetidos cincuenta veces, cansan a los diez minutos —
       y esta pantalla se mira todo el día. */
    :root{--wa-mio-txt:#0f7a4d;--wa-suyo-txt:#c0322a}
    html.dark{--wa-mio-txt:#6fcfa0;--wa-suyo-txt:#f59289}

    /* ── Respuesta al toque ─────────────────────────────────────────────────
       En el teléfono no hay "hover": si un botón no responde al apretarlo, se
       siente muerto y uno lo toca de nuevo. Un cambio inmediato al presionar
       es lo que hace que la interfaz se sienta viva. */
    .wa-chip:active,.wa-fil:active,.wa-pend:active,.wa-volver:active,
    .wa-clavo:active,.wa-resp-btn:active,.wa-opcion:active,.wa-slash-op:active,
    .wa-foto:active,.wa-pres:active,.wa-procesar:active{
        transform:scale(.97);filter:brightness(.92)
    }
    .wa-item:active{background:rgba(120,140,170,.18)}

    /* ── Quien pidió menos movimiento, menos movimiento ─────────────────────
       Es un ajuste del sistema operativo, y hay gente que lo activa porque el
       movimiento le marea de verdad. Se respeta. */
    @media(prefers-reduced-motion:reduce){
        *,*::before,*::after{
            animation-duration:.01ms !important;animation-iteration-count:1 !important;
            transition-duration:.01ms !important;scroll-behavior:auto !important
        }
        .wa-chip:active,.wa-fil:active,.wa-pend:active,.wa-volver:active,
        .wa-clavo:active,.wa-resp-btn:active{transform:none}
    }

    /* Etiquetas largas y cortas, según el ancho.
       OJO CON EL ORDEN: estos dos valores por defecto tienen que ir ANTES del
       @media. Una consulta de medios no suma especificidad, así que si la regla
       general va después, gana igual y anula la del teléfono. Eso dejó al botón
       "Orden de envío" sin texto: las dos versiones escondidas a la vez y solo
       el ícono a la vista. */
    .wa-t-largo{display:inline}
    .wa-t-corto{display:none}

    /* En el teléfono se ve una cosa a la vez, como WhatsApp: la lista, o el
       chat abierto ocupando toda la pantalla. Antes se apilaban las dos y
       había que bajar media pantalla para llegar al cuadro de escribir. */
    @media(max-width:900px){
        /* En el teléfono cada píxel de alto es contexto de la conversación.
           El título "WhatsApp" y los márgenes de Filament se comían un tercio
           de la pantalla para no decir nada que no se sepa. */
        /* Cero arriba: el chat arranca pegado a la barra gris de Filament.
           Antes quedaba una franja negra entre las dos —el aire que Filament le
           deja a cualquier página— y en un teléfono eso son píxeles de
           conversación tirados para no mostrar nada. */
        /* Y a los costados también. Filament deja aire a izquierda y derecha
           para que el contenido no toque el borde; en una página normal está
           bien, pero acá ese aire son dos franjas negras y menos ancho para los
           globos y para la cabecera, que es la que se estaba cortando. */
        .fi-main{padding:0 !important;max-width:100% !important}
        .fi-main-ctn{padding:0 !important}
        .fi-page{gap:0 !important}
        .fi-page > *{gap:0 !important;margin-top:0 !important}
        /* Filament separa las secciones de la página entre sí; acá hay una sola. */
        .fi-page > * + *{margin-top:0 !important}

        /* Esa franja de arriba está casi vacía. No se le puede meter el nombre
           del contacto (es de Filament, fuera de esta página), pero sí se puede
           achicar.

           OJO: hay que achicar la barra Y el nav de adentro. Antes solo tocaba
           el nav, y la barra seguía midiendo lo mismo: lo que sobraba se veía
           como una franja negra debajo del menú. Y no había forma de cerrarla
           midiendo, porque no era un hueco entre dos elementos — era el fondo
           de la barra asomando por dentro. */
        .fi-topbar{box-shadow:none !important;
                   min-height:0 !important;height:auto !important;
                   padding-top:0 !important;padding-bottom:0 !important}
        .fi-topbar > *{min-height:0 !important}
        .fi-topbar nav{min-height:44px !important;height:44px !important;
                       padding-top:.2rem !important;padding-bottom:.2rem !important}

        .wa-cab .wa-nombre-col{min-width:70px}

        /* --wa-alto lo mantiene el JS de abajo con el alto REAL que queda
           libre cuando el teclado está abierto. El calc es el respaldo para
           navegadores que no avisan del teclado. */
        /* 46 px = lo que mide la barra gris de Filament ya achicada. Antes se
           descontaban 52 por el aire que había encima del panel; ese aire ya no
           existe, así que descontar de más dejaba una franja negra abajo. */
        .wa{grid-template-columns:1fr;gap:0;min-height:0;
            height:var(--wa-alto, calc(100dvh - 46px))}

        /* Con el teclado abierto, la página se traba.
           Antes el panel se clavaba con position:fixed y se le corregía el
           "top" en cada evento; eso generaba un ida y vuelta —mover el panel
           desplazaba la página, y el desplazamiento volvía a mover el panel—
           que se veía como un sube y baja.
           Trabando el desplazamiento no hay adónde rebotar: el panel mide
           exactamente lo que se ve y se queda quieto. */
        html.wa--teclado,
        html.wa--teclado body{overflow:hidden;overscroll-behavior:none}
        .wa--abierta .wa-izq{display:none}
        .wa:not(.wa--abierta) .wa-der{display:none}

        /* ☰ dentro de un chat: la lista de chats sale como cajón por la
           izquierda, encima de la conversación, sin salir de ella. */
        html.wa--cajon .wa--abierta .wa-izq{
            display:flex !important;position:fixed;z-index:40;left:0;
            top:var(--bc-top, 44px);bottom:0;width:min(90vw,420px);height:auto;
            box-shadow:8px 0 28px rgba(0,0,0,.45);
            animation:waCajon .18s ease-out}
        @keyframes waCajon{from{transform:translateX(-100%)}to{transform:none}}
        .bc-velo{display:none}
        html.wa--cajon .bc-velo{display:block;position:fixed;inset:0;z-index:39;
            top:var(--bc-top, 44px);background:rgba(0,0,0,.45)}
        /* De borde a borde, sin esquinas ni marco. Cualquier curva o borde deja
           ver el fondo negro y vuelve a parecer que hay una franja. En el
           teléfono el panel ES la pantalla: no tiene que parecer una tarjeta
           puesta encima de algo. */
        .wa-col{border-radius:0;border:none}
        .wa-glo{max-width:88%}
        /* min-height porque la cabecera se desliza de lado, y una caja que se
           desliza recorta también hacia arriba: con el número y "Ponerle
           nombre" en dos renglones, al número se le cortaba la mitad de arriba.
           Con alto suficiente no hay nada que recortar. */
        .wa-cab{padding:7px 9px;gap:6px;min-height:54px}
        .wa-cab .wa-nombre-col > div{line-height:1.25}
        .wa-tab{padding:0 7px;font-size:14px}
        .wa-volver{display:inline-flex !important}
        .wa-fila2{grid-template-columns:1fr}
        .wa-chat{padding:10px}
        /* El área segura de abajo: en los teléfonos con barra de gestos, sin
           esto el botón de Enviar queda debajo de la barra del sistema y al
           tocarlo se sale de la aplicación en vez de mandar el mensaje. */
        .wa-abajo{padding:8px 8px calc(8px + env(safe-area-inset-bottom))}
        .wa-escribir{padding:8px 10px}

        /* Etiquetas cortas para que las tres pestañas entren en un renglón */
        .wa-t-largo{display:none}
        .wa-t-corto{display:inline}

        .wa-filtros{flex-wrap:nowrap;overflow-x:auto;scrollbar-width:none}
        .wa-filtros::-webkit-scrollbar{display:none}
        /* Los filtros y los chips de pendientes, a altura de dedo.
           En la computadora se aciertan con el puntero; en el teléfono, con
           22 px de alto, se falla y se termina abriendo una conversación. */
        .wa-fil{flex:none;min-height:38px;padding:7px 13px;font-size:12.5px}
        .wa-pend{min-height:38px;padding:8px 13px;font-size:12.5px}
        .wa-volver{width:42px;height:42px}
        .wa-clavo{font-size:16px;padding:9px 10px;margin:-9px 0 -9px -10px}
    }

    /* Solo aparece en pantallas chicas: en la computadora estorba. */
    .wa-volver{display:none;border:none;background:rgba(120,140,170,.16);cursor:pointer;
               border-radius:9px;width:34px;height:34px;font-size:17px;align-items:center;
               justify-content:center;font-family:inherit;color:inherit;flex:none}

    /* ── El de volver, clavado ──────────────────────────────────────────────
       La cabecera se desliza de lado para que entren las pestañas y las
       etiquetas sin partir el renglón. Efecto no buscado: el botón de salir
       se iba con ellas. Y es el único del que dependés para volver a la
       lista — quedarte sin él mientras buscás una pestaña es quedarte
       encerrado.

       position:sticky dentro de un contenedor que se desliza a lo ancho lo
       deja quieto en el borde izquierdo mientras el resto pasa por detrás.

       Dos detalles para que se vea bien:

       · El fondo TIENE que ser opaco. El de los otros botones es translúcido
         y se vería el texto de la cabecera moviéndose por debajo.
       · La primera sombra no es sombra: es un bloque sólido de 7 px del color
         del panel, para tapar el hueco que la fila deja entre botones. La
         segunda sí es sombra, y es la que cuenta que ahí hay algo pasando
         por detrás. */
    :root{--wa-cab-bg:#fff}
    html.dark{--wa-cab-bg:#16202f}

    .wa-atras{position:sticky;left:0;z-index:4;background:#e9edf3;
              box-shadow:7px 0 0 var(--wa-cab-bg),
                         14px 0 11px -8px rgba(10,16,26,.30)}
    html.dark .wa-atras{background:#26344a;
                        box-shadow:7px 0 0 var(--wa-cab-bg),
                                   14px 0 11px -8px rgba(0,0,0,.55)}

    .wa-col{background:#fff;border:1px solid #e5e7eb;border-radius:14px;
            display:flex;flex-direction:column;overflow:hidden;height:100%}
    html.dark .wa-col{background:#16202f;border-color:rgba(255,255,255,.10)}

    /* ── Lo que quedó a medias ──
       Se desliza si no entra, como el carrusel de filtros: en el teléfono es
       mejor que se corra de lado a que parta el renglón en tres. */
    .wa-pendientes{display:flex;gap:6px;margin-bottom:9px;overflow-x:auto;
                   scrollbar-width:none;-ms-overflow-style:none;padding-bottom:2px}
    .wa-pendientes::-webkit-scrollbar{display:none}
    .wa-pend{flex:none;border:1px solid var(--c);background:transparent;color:inherit;
             border-radius:999px;padding:5px 11px;font-size:11.5px;font-weight:600;
             font-family:inherit;cursor:pointer;white-space:nowrap;
             text-decoration:none;display:inline-flex;align-items:center;gap:4px}
    .wa-pend b{color:var(--c);font-weight:800;font-size:13px}
    .wa-pend:hover{background:rgba(120,140,170,.12)}
    /* Encendido = ese filtro está puesto. Sin esto no habría cómo saber por qué
       la lista se ve corta, ni cómo volver a verla entera. */
    .wa-pend.on{background:var(--c);border-color:var(--c);color:#fff}
    .wa-pend.on b{color:#fff}
    /* Rojo lo que espera a un cliente; ámbar lo que espera a vos. */
    .wa-pend-rojo{--c:#e5695f}
    .wa-pend-ambar{--c:#d4a017}
    .wa-pend-azul{--c:#4aa3df}

    .wa-top{padding:11px 13px;border-bottom:1px solid #e5e7eb;flex:none}
    html.dark .wa-top{border-color:rgba(255,255,255,.10)}

    .wa-lista{overflow-y:auto;flex:1}
    .wa-item{width:100%;text-align:left;padding:11px 13px;border:none;background:none;
             cursor:pointer;border-bottom:1px solid rgba(120,140,170,.14);display:block}
    .wa-item:hover{background:rgba(120,140,170,.10)}
    .wa-item.on{background:rgba(74,163,223,.14)}
    /* 📦 Resumen de paquetes en la cabecera del chat */
    .wa-envios{display:flex;gap:6px;align-items:center;flex-wrap:wrap;text-decoration:none;margin:0 6px}
    .wa-env{font-size:12px;font-weight:600;padding:4px 9px;border-radius:999px;white-space:nowrap;
            border:1px solid rgba(120,140,170,.3);color:var(--wa-suave)}
    .wa-env b{color:inherit;font-size:13px}
    .wa-env.b{color:#d4a017;border-color:rgba(212,160,23,.5)}
    .wa-env.r{color:#4aa3df;border-color:rgba(74,163,223,.5)}
    .wa-env.e{color:#2e9e6b;border-color:rgba(46,158,107,.5)}
    .wa-env.i{color:#e5695f;border-color:rgba(229,105,95,.6)}
    .wa-envios:hover .wa-env{filter:brightness(1.2)}
    /* 📌 Chat fijado: franja amarilla a la izquierda y fondo apenas amarillo (Wil). */
    .wa-item.fijo{box-shadow:inset 5px 0 0 #facc15;background:rgba(250,204,21,.08)}
    .wa-item.fijo:hover{background:rgba(250,204,21,.14)}
    .wa-item.fijo.on{background:rgba(74,163,223,.16)}
    /* Tipografía un punto más grande, como la de Wasapi: base de 15 px.
       Buena parte de la sensación de "se ve chiquito" estaba acá. */
    .wa-nom{font-weight:700;font-size:15px;display:flex;gap:7px;align-items:center}
    /* ── De quién fue el último mensaje, por color ──────────────────────────
       Verde lo escribimos nosotros, rojo lo escribió el cliente.

       Antes la diferencia era gris contra blanco, y a media pantalla de chats
       todo se veía del mismo tono claro: había que fijarse en si estaban los
       puntitos del semáforo para saber si ya habías contestado. Eso es leer,
       no ver.

       El color se lee sin leer. Y usa el mismo idioma que el resto del panel:
       rojo es lo que espera a alguien, verde es lo que ya salió. */
    .wa-prev{font-size:13.5px;color:var(--wa-mio-txt);margin-top:3px;overflow:hidden;
             text-overflow:ellipsis;white-space:nowrap}

    /* Sin palomitas y con la barrita: el último mensaje es del cliente y está
       esperando respuesta. Es el estado que hay que poder ver de lejos. */
    /* Solo el color y la negrita. Había además una barrita roja a la
       izquierda, de cuando el texto no tenía color propio; con el texto ya en
       rojo, la barrita decía dos veces lo mismo. */
    .wa-prev-debo{color:var(--wa-suyo-txt);font-weight:600}
    /* El renglón chico de abajo: solo el teléfono, y solo cuando arriba va un
       nombre que vos pusiste. El nombre del perfil de WhatsApp no se muestra. */
    .wa-apodo{font-size:11.5px;color:var(--wa-suave);opacity:.8;margin-top:1px;overflow:hidden;
              text-overflow:ellipsis;white-space:nowrap}

    /* El chinche de la lista. Fija y suelta desde acá, sin entrar al chat:
       cuando uno quiere fijar una conversación, la está viendo en la lista.
       Apagado en gris mientras no está fijada, para que no parezca que sí.
       El área de toque es más grande que el dibujo: en el teléfono, un ícono
       de 11 px no se acierta. */
    .wa-clavo{border:none;background:none;cursor:pointer;font-family:inherit;
              font-size:13px;line-height:1;padding:4px 5px;margin:-4px 0 -4px -5px;
              border-radius:7px;flex:none;filter:grayscale(1);opacity:.35}
    .wa-clavo:hover{opacity:.8;background:rgba(120,140,170,.18)}
    .wa-clavo.on{filter:none;opacity:1}

    /* El de copiar el número. Como el de fijar: sirve en el teléfono y en la
       computadora, así que se muestra en los dos. */
    .wa-copia{display:inline-flex;font-size:15px}
    @media(max-width:900px){ .wa-clavo{font-size:15px;padding:6px 7px;margin:-6px 0 -6px -7px} }
    /* Apagado mientras no está fijado, para que no parezca que ya lo está.
       El display va acá porque .wa-volver se esconde en la computadora, y este
       botón sirve en los dos lados. */
    .wa-fijar{display:inline-flex;filter:grayscale(1);opacity:.5}
    .wa-fijar.on{filter:none;opacity:1;background:rgba(46,158,107,.18)}

    .wa-alias-btn{border:none;background:none;cursor:pointer;font-family:inherit;
                  color:inherit;font-size:12px;padding:0;text-decoration:underline;
                  text-decoration-style:dotted;text-underline-offset:3px}
    .wa-alias-btn.on{color:inherit;font-weight:700;text-decoration:none}
    .wa-alias-btn:hover{color:#2e9e6b}

    .wa-alias-edit{display:flex;gap:6px;align-items:center;flex:1;min-width:180px}
    .wa-alias-edit .wa-in{flex:1;min-width:120px}
    .wa-hora{font-size:11.5px;color:var(--wa-suave);float:right;font-weight:400}
    .wa-pin{background:#e5695f;color:#fff;font-size:10.5px;font-weight:800;
            border-radius:999px;padding:1px 7px;flex:none}
    /* "✓ Leído" al lado del número de sin leer: solo en la computadora. */
    .wa-leido{display:none;border:1px solid rgba(120,140,170,.45);background:none;color:var(--wa-suave);
              font-family:inherit;font-size:10.5px;font-weight:700;border-radius:999px;
              padding:1px 8px;cursor:pointer;flex:none;margin-left:auto}
    .wa-leido:hover{border-color:#2e9e6b;color:#2e9e6b}
    @media(min-width:901px){ .wa-leido{display:inline-flex} }
    /* 🔥 Calientes: el motivo y el botón "✓ Listo" (en PC y en el teléfono). */
    .wa-cal{display:flex;align-items:center;justify-content:space-between;gap:6px;margin-top:3px;
            font-size:12px;color:#f97316;font-weight:600}
    .wa-cal span{min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .wa-cal-listo{flex:none;border:1px solid rgba(249,115,22,.55);background:none;color:#f97316;
                  border-radius:999px;font-size:12px;font-weight:700;padding:3px 10px;cursor:pointer;font-family:inherit}
    .wa-cal-listo:hover{background:rgba(249,115,22,.12)}
    .wa-quien{font-size:10.5px;color:#4aa3df;font-weight:700}
    .wa-iasug{display:flex;justify-content:space-between;align-items:center;gap:8px;margin:0 0 6px;padding:6px 10px;
              border-radius:10px;font-size:12.5px;background:rgba(139,92,246,.12);border:1px solid rgba(139,92,246,.45)}
    .wa-selbar{position:sticky;top:0;z-index:6;display:flex;flex-wrap:wrap;gap:6px;align-items:center;padding:8px 10px;
               background:rgba(46,158,107,.12);border-bottom:1px solid rgba(46,158,107,.4);font-size:13px}
    /* La casilla de "Marcar leídos". Se llamaba .wa-sel, igual que la caja del
       desplegable de Departamento del pedido, y la achicaba a 18 px. */
    .wa-selchk{position:absolute;left:8px;top:50%;transform:translateY(-50%);width:18px;height:18px;accent-color:#2e9e6b}
    .wa-item:has(.wa-selchk){padding-left:34px}
    /* 📅 Pedido para otro día y 🕓 historial de etiquetas. */
    .wa-entrega{display:flex;align-items:center;justify-content:space-between;gap:10px;margin:6px 10px 0;padding:8px 12px;
                border-radius:10px;font-size:13px;line-height:1.4;background:rgba(59,130,246,.12);border:1px solid rgba(59,130,246,.45)}
    .wa-entrega.tarde{background:rgba(239,68,68,.12);border-color:rgba(239,68,68,.55)}
    .wa-hist{margin:6px 10px 0;padding:8px 12px;border-radius:10px;font-size:12.5px;border:1px solid rgba(148,163,184,.35);
             max-height:240px;overflow:auto}
    .wa-hist-cab{display:flex;justify-content:space-between;align-items:center;margin-bottom:6px}
    .wa-hist-fila{display:flex;gap:10px;padding:4px 0;border-top:1px solid rgba(148,163,184,.18)}
    .wa-hist-cuando{flex:none;opacity:.7;font-variant-numeric:tabular-nums}

    /* Una sola fila con todo. Si no entra, se desliza de derecha a izquierda
       en vez de partirse en varios renglones y comerse el chat. */
    .wa-cab{padding:9px 12px;border-bottom:1px solid #e5e7eb;flex:none;
            display:flex;flex-wrap:nowrap;gap:8px;align-items:center;
            overflow-x:auto;scrollbar-width:none}
    .wa-cab::-webkit-scrollbar{display:none}
    .wa-cab > *{flex:none}
    .wa-cab .wa-nombre-col{flex:1 1 auto;min-width:80px}
    .wa-cab .wa-nombre-col > div{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
    html.dark .wa-cab{border-color:rgba(255,255,255,.10)}

    /* ── La ficha del cliente ──
       Un renglón, no una tarjeta: el alto que ocupe se lo quita a la
       conversación, y la conversación es el trabajo. Abierta puede crecer;
       cerrada tiene que costar casi nada. */
    .wa-ficha{flex:none;border-bottom:1px solid #e5e7eb;background:rgba(74,163,223,.06)}
    html.dark .wa-ficha{border-color:rgba(255,255,255,.10);background:rgba(74,163,223,.08)}
    .wa-ficha-top{width:100%;display:flex;align-items:center;justify-content:space-between;
                  gap:10px;border:none;background:none;cursor:pointer;font-family:inherit;
                  color:inherit;text-align:left;padding:9px 12px;min-height:44px}
    .wa-ficha-res{display:flex;align-items:center;gap:9px;flex-wrap:wrap;min-width:0;
                  font-size:12.5px}
    .wa-ficha-res b{font-weight:700;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .wa-ficha-veces{background:rgba(46,158,107,.16);color:#15603f;font-weight:800;
                    font-size:11px;border-radius:999px;padding:2px 9px;flex:none}
    html.dark .wa-ficha-veces{color:#9fe1cb}
    .wa-ficha-flecha{color:var(--wa-suave);font-size:14px;flex:none}

    .wa-ficha-mas{padding:0 12px 11px;font-size:13px}
    .wa-ficha-fila{display:flex;gap:10px;padding:5px 0;align-items:baseline}
    .wa-ficha-fila span{flex:none;width:74px;font-size:11.5px;color:var(--wa-suave);
                        text-transform:uppercase;letter-spacing:.03em;font-weight:700}
    .wa-ficha-fila b{font-weight:600;line-height:1.45}
    .wa-ficha-copiar{margin-top:7px;border:1px solid #d1d5db;background:none;color:inherit;
                     font-family:inherit;font-size:12.5px;font-weight:700;cursor:pointer;
                     border-radius:9px;padding:9px 13px;min-height:44px;width:100%}
    html.dark .wa-ficha-copiar{border-color:rgba(255,255,255,.16)}
    .wa-ficha-ojo{margin-top:9px;font-size:11.5px;color:var(--wa-suave);line-height:1.45}

    .wa-chat{flex:1;overflow-y:auto;padding:14px;display:flex;flex-direction:column;gap:8px;
             background:#f6f8fa}
    html.dark .wa-chat{background:#0f1828}
    /* Nada de white-space aquí: iría contra toda la sangría de la plantilla y
       llenaría el globo de aire. Los saltos de línea los respeta .wa-txt. */
    .wa-glo{max-width:74%;padding:9px 13px;border-radius:13px;font-size:15px;line-height:1.45;
            word-wrap:break-word;text-align:left}
    .wa-txt{white-space:pre-wrap;overflow-wrap:anywhere}
    /* La reacción del cliente, colgando del borde de abajo del globo. */
    .wa-glo:has(.wa-reac){position:relative;margin-bottom:12px}
    .wa-reac{position:absolute;bottom:-13px;right:12px;font-size:15px;line-height:1;
             padding:3px 6px;border-radius:999px;background:#fff;border:1px solid rgba(120,140,170,.35);
             box-shadow:0 1px 3px rgba(0,0,0,.18)}
    html.dark .wa-reac{background:#1e293b;border-color:rgba(255,255,255,.15)}
    /* El globo que ya se ve pero todavía no salió. Apagado, no gris: tiene que
       leerse como "va en camino", no como "falló". Cuando Meta confirma,
       recupera el color solo. */
    .wa-yendo{opacity:.62}
    /* Los enlaces adentro de un globo. Subrayados y de otro color: en un chat,
       si no se ve que se puede tocar, no se toca. */
    .wa-enlace{color:#4aa3df;text-decoration:underline;text-underline-offset:2px;
               /* El globo bloquea la selección para poder deslizarlo; el enlace
                  necesita recibir el toque igual. */
               -webkit-user-select:text;user-select:text;pointer-events:auto}
    .wa-enlace:hover{opacity:.8}
    /* En los mensajes propios el fondo es verde: el celeste no contrasta. */
    .wa-mio .wa-enlace,.wa-auto .wa-enlace{color:#d9f2e4}

    /* Notas de voz: el reproductor arriba y abajo lo que dijo. */
    .wa-audio{width:100%;max-width:260px;height:38px;display:block;margin-bottom:6px}
    .wa-dicho{font-size:10.5px;font-weight:800;opacity:.6;margin-bottom:3px;
              text-transform:uppercase;letter-spacing:.03em}
    .wa-bajar{border:1px dashed currentColor;background:none;color:inherit;opacity:.75;
              border-radius:9px;padding:6px 11px;font-size:12.5px;cursor:pointer;
              font-family:inherit;margin-bottom:5px;display:block}
    .wa-bajar:hover{opacity:1}
    .wa-bajar:disabled{opacity:.4;cursor:wait}
    /* Verde apagado en vez del verde manzana de antes: sobre fondo oscuro
       aquel brillaba tanto que cansaba leerlo. */
    .wa-mio{align-self:flex-end;background:#dfeee0;color:#1b3a24;border-bottom-right-radius:4px}
    html.dark .wa-mio{background:#20443a;color:#e4f2ea}
    .wa-suyo{align-self:flex-start;background:#fff;color:#16202f;border:1px solid #e5e7eb;
             border-bottom-left-radius:4px}
    html.dark .wa-suyo{background:#1c2739;color:#eef2f7;border-color:rgba(255,255,255,.10)}
    .wa-auto{align-self:flex-end;background:#e6eefc;color:#1c3b63;border-bottom-right-radius:4px}
    html.dark .wa-auto{background:#26374f;color:#d6e4f7}
    .wa-mal{align-self:flex-end;background:#fdeaea;color:#8a1c1c;border:1px solid #e5695f}
    /* El pie se apaga con color y no con opacity: opacity en el padre apagaría
       también las palomitas, y un hijo no puede recuperarla. */
    .wa-pie{font-size:10.5px;margin-top:3px;text-align:right;color:rgba(0,0,0,.45)}
    html.dark .wa-pie{color:rgba(255,255,255,.5)}

    /* ── La separación entre días ───────────────────────────────────────────
       Va centrada y en su propia pastilla, no alineada con los globos: no es
       un mensaje de nadie, es una marca en el tiempo, y tiene que leerse como
       otra cosa.

       align-self:center porque el chat es un flex en columna y, sin eso,
       la pastilla se estiraría de lado a lado. */
    .wa-dia{align-self:center;margin:6px 0 2px}
    .wa-dia span{display:inline-block;padding:3px 12px;border-radius:999px;
                 font-size:11.5px;font-weight:700;letter-spacing:.02em;
                 background:rgba(120,140,170,.16);color:var(--wa-suave)}
    html.dark .wa-dia span{background:rgba(255,255,255,.08)}

    /* La luz del semáforo: gris salió, amarillo le llegó al teléfono, verde lo
       leyó, rojo falló. Un punto, no palomitas — una palomita y dos palomitas
       son el mismo dibujo y en el teléfono hay que fijarse para distinguirlas;
       un color se lee sin leer.

       El letter-spacing negativo de antes era para juntar las dos palomitas.
       Ahora es un solo carácter y sobraría. */
    .wa-check{font-size:21px;margin-left:6px;vertical-align:-3px;
              /* line-height a 0 para que el punto crezca sin estirar el
                 renglón de la hora. Sin esto, agrandarlos separa todo. */
              line-height:0;
              /* Los dos puntos, separados: pegados se leen como uno solo
                 gordo y se pierde la mitad de la información. */
              letter-spacing:3px;
              /* Un halo del mismo color: los despega del fondo del globo, que
                 en los mensajes propios es de un tono parecido. */
              text-shadow:0 0 5px currentColor}
    @media(max-width:900px){ .wa-check{font-size:24px;letter-spacing:3.5px;vertical-align:-4px} }

    /* ── Responder a un mensaje puntual ── */
    .wa-resp-btn{border:none;background:none;cursor:pointer;font-family:inherit;color:inherit;
                 font-size:12px;padding:0 5px 0 0;opacity:.55}
    .wa-resp-btn:hover{opacity:1}

    /* El globo se corre con el dedo, así que no debe quedar seleccionado
       mientras se arrastra. */
    .wa-glo{touch-action:pan-y;-webkit-user-select:none;user-select:none}
    .wa-txt{-webkit-user-select:text;user-select:text}

    @media(max-width:900px){
        /* Área de toque de 44 px, que es el mínimo para el dedo.
           El dibujo sigue chico —no queremos tres íconos gigantes adentro del
           globo— pero el área que responde al toque es la que importa: son
           tres botones seguidos y errarle a uno significa copiar cuando
           querías responder.

           El margen negativo compensa el relleno, así el pie del globo no
           crece de alto por esto. */
        .wa-resp-btn{font-size:16px;opacity:.75;
                     min-width:44px;min-height:44px;
                     padding:0 6px;margin:-11px 0;
                     display:inline-flex;align-items:center;justify-content:center}
    }

    .wa-cita{border-left:3px solid currentColor;padding:4px 0 4px 8px;margin-bottom:6px;
             font-size:12.5px;line-height:1.4;opacity:.72}
    .wa-cita-q{font-weight:800;font-size:11px;margin-bottom:2px}
    /* Mensajes fijados: una barra arriba del chat, como en WhatsApp. */
    .wa-fijados{border-bottom:1px solid rgba(127,127,127,.25);background:rgba(250,204,21,.10);
        padding:4px 10px;font-size:13px;flex-shrink:0}
    .wa-fijado{display:flex;align-items:center;gap:8px;padding:4px 2px}
    .wa-fijado + .wa-fijado{border-top:1px dashed rgba(127,127,127,.25)}
    .wa-fijado-txt{flex:1;min-width:0;cursor:pointer;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;border-radius:4px}
    .wa-fijado-txt:hover{background:rgba(127,127,127,.12)}
    .wa-fijado-quien{font-weight:700;color:var(--wa-suave);margin-right:4px}
    .wa-fijado-x{border:none;background:none;cursor:pointer;color:var(--wa-suave);font-size:14px;padding:2px 6px}
    .wa-resp-btn.on{opacity:1}
    .wa-cita-ir{cursor:pointer;border-radius:4px}
    .wa-cita-ir:hover{background:rgba(127,127,127,.12)}
    /* El mensaje al que se llegó tocando una cita: se ilumina un momento. */
    .wa-glo.wa-resalta{animation:waResalta 1.8s ease-out}
    @keyframes waResalta{0%,30%{box-shadow:0 0 0 3px #4aa3df,0 0 18px rgba(74,163,223,.6)}100%{box-shadow:0 0 0 0 transparent}}

    .wa-citando{display:flex;gap:10px;align-items:center;margin-bottom:8px;
                background:rgba(120,140,170,.12);border-left:3px solid #2e9e6b;
                border-radius:0 9px 9px 0;padding:7px 10px}
    .wa-citando-x{font-size:12.5px;color:var(--wa-suave);overflow:hidden;
                  text-overflow:ellipsis;white-space:nowrap}
    /* La miniatura de la foto que está esperando para salir. */
    .wa-pend-img{width:52px;height:52px;object-fit:cover;border-radius:7px;flex:none;display:block}
    /* Tamaño de miniatura, como WhatsApp. Antes ocupaban el 74% del ancho del
       chat y una sola foto te tapaba la conversación entera. Se toca y se abre
       grande en otra pestaña. */
    .wa-glo img{max-width:230px;max-height:290px;width:auto;height:auto;object-fit:cover;
                border-radius:9px;display:block;margin-bottom:5px;cursor:zoom-in}
    @media(max-width:900px){ .wa-glo img{max-width:190px;max-height:240px} }

    .wa-abajo{padding:11px;border-top:1px solid #e5e7eb;flex:none}
    html.dark .wa-abajo{border-color:rgba(255,255,255,.10)}
    /* Crece sola con lo que se escribe, hasta cierto punto: después hace
       scroll adentro en lugar de comerse el chat entero. */
    .wa-escribir{width:100%;border:1px solid #d1d5db;border-radius:11px;padding:11px 13px;
                 font-size:15px;font-family:inherit;background:transparent;color:inherit;
                 resize:none;min-height:46px;max-height:38vh;overflow-y:auto;line-height:1.45}
    /* En el teléfono el cuadro de escribir se encoge y se estira solo:
       UN renglón mientras estás leyendo la conversación, TRES mientras
       escribís. Ni un píxel de la pantalla se queda ocupado por algo que no
       estás usando en ese momento.

       El tope va en renglones y no en porcentaje de pantalla: un tercio de la
       pantalla daba tres renglones en un teléfono chico y siete en uno grande.
       Tres renglones son tres en cualquiera. */
    @media(max-width:900px){
        .wa-escribir{--wa-renglones:1;
                     max-height:calc(var(--wa-renglones) * 1.45em + 26px);
                     transition:max-height .18s ease}
        /* wa--teclado la pone el JS cuando el cursor está en el cuadro. */
        html.wa--teclado .wa-escribir{--wa-renglones:3}

        /* Con algo escrito adentro, NUNCA un solo renglón.
           El renglón único es para cuando el cuadro está vacío y no estorba.
           Pero al traer una respuesta rápida el cuadro se llena sin que vos
           toques nada: si ahí se queda en un renglón, tu propio texto queda
           aplastado y hay que abrirlo a mano para verlo. */
        .wa--con-texto .wa-escribir{--wa-renglones:3}

        /* Abierto a lo alto: para LEER un texto largo que acaba de entrar, no
           para escribir. Se limita a la mitad de lo que se ve, así queda algo
           de conversación arriba y uno no pierde el hilo de a qué contesta. */
        .wa--caja-grande .wa-escribir,
        html.wa--teclado .wa--caja-grande .wa-escribir{
            max-height:calc(var(--wa-alto, 100vh) * .48)
        }
    }

    /* El botón de abrir y cerrar. Solo tiene sentido en el teléfono: en la
       computadora el cuadro ya llega a 38vh y no aprieta a nadie. */
    .wa-agrandar{display:none}
    @media(max-width:900px){
        .wa-agrandar{display:block;width:100%;border:none;background:none;
                     font-family:inherit;font-size:11px;font-weight:700;
                     color:var(--wa-suave);cursor:pointer;padding:0 0 5px;text-align:right;
                     letter-spacing:.02em}
        .wa-agrandar:hover{color:inherit}
    }
    /* ── La lista que abre la barra "/" ──
       Va flotando ENCIMA del cuadro de escribir, no debajo: debajo quedaría
       tapada por el teclado del teléfono, que es justo donde más sirve. */
    .wa-slash-wrap{position:relative}
    .wa-slash{position:absolute;left:0;right:0;bottom:calc(100% + 6px);z-index:30;
              max-height:min(440px, 60vh);overflow-y:auto;padding:5px;
              background:#fff;border:1px solid #d1d5db;border-radius:12px;
              box-shadow:0 -10px 30px rgba(10,16,26,.20)}
    html.dark .wa-slash{background:#16202f;border-color:rgba(255,255,255,.16)}
    .wa-slash-t{font-size:12px;font-weight:800;color:var(--wa-suave);text-transform:uppercase;
                letter-spacing:.04em;padding:6px 9px 4px}
    .wa-slash-op{display:block;width:100%;text-align:left;border:none;background:none;
                 font-family:inherit;color:inherit;cursor:pointer;padding:8px 9px;
                 border-radius:8px}
    .wa-slash-op:hover{background:rgba(120,140,170,.14)}
    .wa-slash-op b{display:block;font-size:14px}
    .wa-slash-op span{display:block;font-size:12px;color:var(--wa-suave);margin-top:2px;
                      overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .wa-slash-nada{padding:9px;font-size:12px;color:var(--wa-suave)}
    /* Las respuestas rápidas en tarjetas, como el catálogo. */
    .wa-rap-grilla{display:grid;grid-template-columns:repeat(auto-fill,minmax(140px,1fr));gap:8px;padding:4px}
    .wa-rap{display:flex;flex-direction:column;gap:4px;text-align:left;border:1.5px solid #e5e7eb;
            background:none;border-radius:12px;padding:7px;cursor:pointer;font-family:inherit;color:inherit;min-width:0}
    html.dark .wa-rap{border-color:rgba(255,255,255,.12)}
    .wa-rap:hover{border-color:#2e9e6b;background:rgba(46,158,107,.08)}
    .wa-rap-foto{position:relative;display:block;width:100%;aspect-ratio:4/3;border-radius:8px;overflow:hidden;
                 background:rgba(120,140,170,.12)}
    .wa-rap-foto img{width:100%;height:100%;object-fit:cover;display:block}
    .wa-rap-foto em{position:absolute;right:5px;bottom:5px;font-style:normal;font-size:11px;font-weight:800;
                    background:rgba(0,0,0,.6);color:#fff;border-radius:999px;padding:1px 7px}
    /* Sin foto: en vez de un dibujo, el comando con que se llama (/hola). */
    .wa-rap-sin{display:grid;place-items:center;padding:6px;text-align:center;word-break:break-word;
                font-family:ui-monospace,Menlo,Consolas,monospace;font-size:17px;font-weight:800;color:#2e9e6b}
    .wa-rap b{font-size:13.5px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .wa-rap-txt{font-size:11.5px;color:var(--wa-suave);line-height:1.35;overflow:hidden;
                display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical}

    /* La franja del asistente de ventas, arriba del chat. */
    .wa-bot{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:6px;
            padding:6px 10px;font-size:12.5px;border-bottom:1px solid rgba(120,140,170,.25);
            background:rgba(74,163,223,.10)}
    .wa-bot.wil{background:rgba(229,83,75,.13)}
    .wa-bot.off{background:rgba(120,140,170,.10)}
    .wa-bot-txt{min-width:0}
    .wa-bot-btns{display:flex;gap:6px;flex:none}

    /* Las miniaturas de las fotos de cada respuesta. Del tamaño justo para
       reconocer cuál es cuál; más grandes, la lista mostraría dos respuestas
       y habría que deslizar para todo. */
    .wa-slash-fotos{display:flex;gap:5px;align-items:center;margin-top:6px}
    .wa-slash-fotos img{width:44px;height:44px;object-fit:cover;border-radius:7px;
                        flex:none;background:rgba(120,140,170,.15)}
    .wa-slash-fotos em{font-style:normal;font-size:12px;font-weight:700;
                       color:var(--wa-suave);padding-left:2px}
    @media(max-width:900px){
        .wa-slash{max-height:45vh}
        .wa-rap-grilla{grid-template-columns:repeat(auto-fill,minmax(110px,1fr));gap:6px}
        .wa-slash-op{padding:10px 9px}
        /* El catálogo de la talla (/m) en el teléfono: una sola fila que se
           desliza de lado. En grilla quedaba alto y, con el teclado abierto,
           la parte de arriba (justo el catálogo) quedaba fuera de la pantalla. */
        .wa-cat-fila{display:flex;overflow-x:auto;gap:6px;padding:4px;scroll-snap-type:x mandatory;
                     scrollbar-width:none}
        .wa-cat-fila::-webkit-scrollbar{display:none}
        .wa-cat-fila .wa-rap{flex:0 0 112px;scroll-snap-align:start}
        .wa-solo-pc{display:none !important}
    }

    .wa-btns{display:flex;gap:7px;flex-wrap:wrap;margin-top:8px;align-items:center}

    /* ── Con el teclado abierto en el teléfono ──────────────────────────────
       Acá el espacio es poquísimo: entre el teclado y un cuadro de texto lleno
       (una orden de envío ocupa seis renglones) no quedaba sitio para leer lo
       que escribió el cliente, que es justo lo que uno necesita ver mientras
       contesta. Así que mientras el teclado está arriba:

         · el cuadro de escribir no pasa de TRES RENGLONES, y de ahí en
           adelante hace scroll adentro;
         · los botones se van a un solo renglón que se desliza, en vez de
           apilarse en tres;
         · al chat se le garantiza un pedazo mínimo, que es lo que se estaba
           comiendo todo lo demás.

       El tope va en renglones y no en porcentaje de pantalla, que fue el
       primer intento: un tercio de la pantalla daba tres renglones en un
       teléfono chico y siete en uno grande. Tres renglones son tres renglones
       en cualquiera. Para cambiar cuántos, se toca --wa-renglones y nada más.

       Al cerrar el teclado vuelve todo como estaba. */
    html.wa--teclado .wa-escribir{--wa-renglones:3;
                                  max-height:calc(var(--wa-renglones) * 1.45em + 18px);
                                  min-height:40px;padding:8px 11px;font-size:15px}
    html.wa--teclado .wa-abajo{padding:7px 9px}
    /* Los botones en UN renglón que se desliza, con teclado y sin teclado.
       Antes solo se apretaban con el teclado abierto, y sin él se partían en
       dos filas que se comían el alto de dos globos de conversación. Al
       deslizarse, caben todos igual: los que más usás quedan a la vista y el
       resto a un empujón. */
    @media(max-width:900px){
        .wa-btns{flex-wrap:nowrap;overflow-x:auto;margin-top:7px;
                 scrollbar-width:none;-ms-overflow-style:none;padding-bottom:2px}
        .wa-btns::-webkit-scrollbar{display:none}
        .wa-btns > *{flex:none}

        /* Enviar, clavado a la izquierda. El carrusel pasa por detrás.

           Es el botón que más se toca, y al correr la fila para buscar una
           talla se iba con ella: había que volver a deslizar para encontrarlo.
           Mismo arreglo que la flecha de volver de la cabecera.

           El botón de Filament ya tiene fondo sólido, así que no se ve el texto
           de los otros pasando por debajo. La "sombra" de 8 px no es sombra: es
           un bloque del color del panel que tapa el hueco entre botones. */
        .wa-btns .wa-enviar-fijo{position:sticky;left:0;z-index:4;
                                 box-shadow:8px 0 0 var(--wa-cab-bg),
                                            15px 0 11px -8px rgba(10,16,26,.30)}
        html.dark .wa-btns .wa-enviar-fijo{box-shadow:8px 0 0 var(--wa-cab-bg),
                                                      15px 0 11px -8px rgba(0,0,0,.55)}
    }
    html.wa--teclado .wa-btns{margin-top:6px}
    html.wa--teclado .wa-chat{min-height:calc(var(--wa-alto, 100vh) * .26)}
    /* La cabecera del contacto también cede un poco: con el teclado abierto
       el número ya lo tenés a la vista, no hace falta tanto aire. */
    html.wa--teclado .wa-cab{padding:5px 9px}

    /* El de mandar una foto del aparato. Es un <label>, no un <button>, así
       que hay que darle a mano lo que un botón trae solo: el cursor de mano y
       el no partirse en dos renglones dentro del carrusel. */
    .wa-foto-btn{cursor:pointer;white-space:nowrap;display:inline-flex;
                 align-items:center;user-select:none}
    .wa-foto-btn:hover{border-color:#4aa3df;color:#2b7fb8}
    html.dark .wa-foto-btn:hover{color:#8ecbf0}
    .wa-foto-btn:active{transform:scale(.97);filter:brightness(.92)}
    /* Mientras sube, apagado y sin manito: que se note que ya está trabajando
       y que tocarlo de nuevo no sirve. Sin esto se toca tres veces y se
       mandan tres fotos. */
    .wa-foto-btn--yendo{opacity:.55;cursor:wait;pointer-events:none}

    /* Los botones de respuesta al lado de Enviar. Se crean desde el admin. */
    .wa-chip{border:1px solid #d1d5db;background:#fff;border-radius:999px;
             padding:6px 13px;font-size:12.5px;font-weight:600;cursor:pointer;
             font-family:inherit;color:inherit;white-space:nowrap}
    .wa-chip:hover{border-color:#2e9e6b;color:#15603f}
    html.dark .wa-chip{background:#1c2739;border-color:rgba(255,255,255,.16)}
    html.dark .wa-chip:hover{color:#9fe1cb}

    /* Las tallas se distinguen de las respuestas: estas mandan de una, sin
       pasar por el cuadro de texto, así que conviene que no se confundan. */
    .wa-chip-ia{border-color:#b06cd6;color:#8b4fb8;font-weight:700}
    .wa-chip-ia:hover{background:#b06cd6;color:#fff;border-color:#b06cd6}
    html.dark .wa-chip-ia{color:#cfa6e8}
    .wa-chip-ia:disabled{opacity:.55;cursor:wait}

    .wa-chip-talla{border-color:#4aa3df;color:#2b7fb8;font-weight:800}
    .wa-chip-talla:hover{background:#4aa3df;color:#fff;border-color:#4aa3df}
    html.dark .wa-chip-talla{color:#8ecbf0}
    .wa-chip-n{opacity:.6;font-weight:600;font-size:10.5px}

    .wa-aviso{border-radius:11px;padding:10px 13px;font-size:13px;margin-bottom:12px;line-height:1.55}
    .wa-aviso-mal{background:rgba(229,105,95,.14);border:1px solid #e5695f;color:#b91c1c}
    .wa-aviso-ok{background:rgba(46,158,107,.13);border:1px solid #2e9e6b;color:#15603f}
    html.dark .wa-aviso-mal{color:#f5c4b3} html.dark .wa-aviso-ok{color:#9fe1cb}

    .wa-vacio{flex:1;display:grid;place-items:center;color:var(--wa-suave);font-size:14px;text-align:center;padding:30px}
    /* ── Pestañas de la derecha ── */
    /* Las pestañas ahora son botones dentro de la misma fila de la cabecera. */
    .wa-tab{border:1.5px solid transparent;background:rgba(120,140,170,.14);cursor:pointer;
            font-family:inherit;font-size:15px;border-radius:9px;height:30px;padding:0 9px;
            color:inherit;display:inline-flex;gap:4px;align-items:center;flex:none}
    .wa-tab:hover{background:rgba(120,140,170,.26)}
    .wa-tab.on{background:rgba(46,158,107,.20);border-color:#2e9e6b}
    .wa-tab-pin{background:#2e9e6b;color:#fff;font-size:10px;font-weight:800;
                border-radius:999px;padding:1px 6px}

    /* ── Formulario de pedido ── */
    .wa-panel{flex:1;overflow-y:auto;padding:16px}
    .wa-campo{margin-bottom:11px}
    .wa-lab{font-size:11.5px;font-weight:700;color:var(--wa-suave);display:block;margin-bottom:4px;
            text-transform:uppercase;letter-spacing:.03em}
    /* Ojo con esto: acá va "background-color" y no "background" a secas. El
       atajo reinicia también el fondo repetido, y Filament le pone a los
       desplegables una flechita como imagen de fondo: al reiniciarse, esa
       flechita se repetía en mosaico a lo ancho de todo el campo. */
    .wa-in{width:100%;border:1px solid #d1d5db;border-radius:9px;padding:8px 11px;
           font-size:14px;font-family:inherit;background-color:transparent;color:inherit}
    html.dark .wa-in{border-color:rgba(255,255,255,.16)}

    /* El desplegable: le quitamos la flecha de Filament y dibujamos una sola,
       nuestra, con el triangulito de abajo. */
    select.wa-in{appearance:none;-webkit-appearance:none;background-image:none;
                 padding-right:32px;cursor:pointer}
    .wa-sel{position:relative}
    .wa-sel::after{content:'';position:absolute;right:13px;top:50%;margin-top:-6px;
                   width:8px;height:8px;pointer-events:none;transform:rotate(45deg);
                   border-right:2px solid var(--wa-suave);border-bottom:2px solid var(--wa-suave)}
    /* La lista que se abre la dibuja el sistema: sin esto sale en blanco
       encima del panel oscuro y no se lee. */
    select.wa-in option{background:#ffffff;color:#111827}
    html.dark select.wa-in{color-scheme:dark}
    html.dark select.wa-in option{background:#1f2937;color:#e5e7eb}
    /* 12 px es el piso para que un texto se lea sin esfuerzo. Debajo de eso,
       lo que pasa no es que cueste: es que no se lee y se pasa por alto. */
    .wa-ayuda{font-size:12px;color:var(--wa-suave);margin-top:4px;line-height:1.4}

    /* ── El buscador de municipio ── */
    [x-cloak]{display:none !important}
    .wa-busca{position:relative}
    /* La lista flota sobre lo de abajo: si empujara el formulario, cada vez que
       se abre saltaría todo hacia abajo. */
    .wa-opciones{position:absolute;left:0;right:0;z-index:20;margin-top:4px;
                 max-height:240px;overflow-y:auto;
                 background:#fff;border:1px solid #d1d5db;border-radius:11px;
                 box-shadow:0 12px 30px rgba(10,16,26,.18);padding:4px}
    html.dark .wa-opciones{background:#16202f;border-color:rgba(255,255,255,.16)}
    .wa-opcion{display:block;width:100%;text-align:left;border:none;background:none;
               font-family:inherit;font-size:14px;color:inherit;cursor:pointer;
               padding:9px 11px;border-radius:8px}
    .wa-opcion:hover{background:rgba(120,140,170,.14)}
    .wa-opcion-nada{padding:10px 11px;font-size:12.5px;color:var(--wa-suave)}
    @media(max-width:900px){
        /* Más alto para el dedo, y la lista más corta para que no tape el
           teclado cuando está abierto. */
        .wa-opcion{padding:11px}
        .wa-opciones{max-height:190px}
    }
    .wa-fila2{display:grid;grid-template-columns:1fr 1fr;gap:10px}
    .wa-linea{display:grid;grid-template-columns:1fr 78px 34px;gap:8px;align-items:center;
              margin-bottom:8px}

    /* Cuatro columnas: producto, cantidad, precio y la ✕.
       El producto se lleva lo que sobra; los otros tres son fijos y angostos,
       porque un precio y una cantidad no necesitan más. */
    .wa-linea-4{display:grid;grid-template-columns:1fr 62px 84px 34px;gap:7px;
                align-items:center}
    @media(max-width:900px){
        /* En el teléfono no entran cuatro. El producto se lleva un renglón
           entero para arriba y abajo van los números, que son cortos. */
        .wa-linea-4{grid-template-columns:1fr 84px 34px}
        .wa-linea-4 > :first-child{grid-column:1 / -1}
    }

    /* El renglón chico de abajo: de dónde salió el precio y cuánto suma.
       Sin esto, un número suelto en el campo no dice si lo cotizaste vos en el
       chat o si lo puso el sistema desde el catálogo — y esa diferencia es la
       que decide si hay que corregirlo. */
    .wa-linea-pie{font-size:11.5px;color:var(--wa-suave);margin-top:3px;
                  padding-left:2px;line-height:1.4}
    .wa-x{border:none;background:rgba(229,105,95,.14);color:#b91c1c;border-radius:8px;
          cursor:pointer;font-size:15px;font-weight:700;height:36px;font-family:inherit}
    .wa-x:hover{background:rgba(229,105,95,.26)}
    .wa-sep{border-top:1px solid rgba(120,140,170,.18);margin:14px 0}
    .wa-tot{display:flex;justify-content:space-between;font-size:13.5px;padding:4px 0}
    .wa-tot-grande{font-size:17px;font-weight:800;padding-top:8px}

    /* ── Respuestas rápidas ── */
    .wa-resp{width:100%;text-align:left;border:1px solid #e5e7eb;background:#fff;
             border-radius:11px;padding:11px 13px;cursor:pointer;margin-bottom:8px;
             font-family:inherit;display:block}
    html.dark .wa-resp{background:#1c2739;border-color:rgba(255,255,255,.10)}
    .wa-resp:hover{border-color:#2e9e6b}
    .wa-resp-t{font-weight:700;font-size:13.5px}
    .wa-resp-p{font-size:12px;color:var(--wa-suave);margin-top:3px;overflow:hidden;
               text-overflow:ellipsis;white-space:nowrap}

    /* La orden pegada arriba del formulario, para comparar sin cambiar de ventana */
    .wa-origen{border:1px solid #d4a017;background:rgba(234,179,8,.10);border-radius:11px;
               padding:11px 13px;margin-bottom:16px}
    .wa-origen-t{display:flex;justify-content:space-between;align-items:center;
                 font-size:12px;font-weight:700;color:#7a5600;margin-bottom:7px}
    html.dark .wa-origen-t{color:#f0d79a}
    .wa-origen-x{white-space:pre-wrap;font-size:13px;line-height:1.6;max-height:300px;
                 overflow-y:auto;font-family:ui-monospace,Menlo,Consolas,monospace}

    /* Los dos cuadros de comparar, lado a lado y arriba de todo — también en el
       teléfono, que era donde no se podía. Antes la orden iba arriba y la
       previa al final, con el formulario entero en medio: comparar obligaba a
       subir y bajar, y lo que cuesta se deja de hacer.

       Quedan pegados arriba mientras se llena el formulario, con tope de alto
       y scroll adentro de cada uno, para que nunca se coman la pantalla. */
    .wa-arriba{display:grid;grid-template-columns:1fr 1fr;gap:10px;align-items:start;
               margin-bottom:14px;position:sticky;top:0;z-index:5;
               /* Fondo opaco: los dos cuadros son translúcidos y, sin esto, el
                  formulario se vería pasar por debajo mientras se desplaza. */
               background:#fff;padding-bottom:8px}
    html.dark .wa-arriba{background:#16202f}
    /* Sin orden pegada queda solo la previa: que ocupe todo el ancho. */
    .wa-arriba-sola{grid-template-columns:1fr}
    .wa-arriba .wa-origen{margin-bottom:0}
    .wa-arriba .wa-previa{margin-top:0}

    @media(max-width:900px){
        /* En el teléfono, más chico y más apretado: el objetivo es que los dos
           entren a la vez, no que se lean cómodos. Para leer cómodo está el
           formulario de abajo. */
        /* Los dos cuadros de comparar, uno al lado del otro.
           Acá había letra de 9.5 px. La apreté yo para que los dos entraran, y
           es el peor lugar posible para hacerlo: este recuadro es el que se
           lee para revisar una guía ANTES de guardarla. Si cuesta leerlo, se
           lee por encima, y por ahí se cuela el error que todo esto quería
           evitar.
           Ahora el piso es 12 px, que es el mínimo legible. Entran igual
           porque cada cuadro se desliza por dentro. */
        .wa-arriba{gap:7px;margin-bottom:11px}
        .wa-arriba .wa-origen,
        .wa-arriba .wa-previa{padding:9px 10px;max-height:44vh;overflow-y:auto}
        .wa-arriba .wa-origen-x{font-size:12px;line-height:1.5;max-height:none}
        .wa-arriba .wa-origen-t,
        .wa-arriba .wa-previa-t{font-size:12px;margin-bottom:6px}
        .wa-arriba .wa-pv{font-size:13px;padding:4px 0;gap:2px;
                          flex-direction:column;align-items:flex-start}
        .wa-arriba .wa-pv span{font-size:12px;opacity:.8}
    }

    /* El aviso de municipio/departamento, justo debajo de los dos campos. */
    .wa-zona{border-radius:9px;padding:8px 11px;font-size:12.5px;line-height:1.5;
             margin:-4px 0 12px;font-weight:600}
    .wa-zona-ok{background:rgba(46,158,107,.13);color:#15603f}
    .wa-zona-mal{background:rgba(229,105,95,.16);color:#b91c1c}
    .wa-zona-ojo{background:rgba(234,179,8,.16);color:#7a5600}
    html.dark .wa-zona-ok{color:#9fe1cb}
    html.dark .wa-zona-mal{color:#f5c4b3}
    html.dark .wa-zona-ojo{color:#f0d79a}

    .wa-cola{margin-top:14px;font-size:12.5px;line-height:1.6;color:var(--wa-suave);
             border-top:1px solid rgba(120,140,170,.18);padding-top:12px}
    .wa-cola b{color:inherit;font-weight:800}

    .wa-previa{border:1px solid #2e9e6b;background:rgba(46,158,107,.07);border-radius:11px;
               padding:12px 14px;margin-top:14px}
    .wa-previa-t{font-size:12px;font-weight:800;color:#15603f;margin-bottom:9px}
    html.dark .wa-previa-t{color:#9fe1cb}
    .wa-pv{display:flex;gap:10px;padding:5px 0;font-size:13px;
           border-bottom:1px solid rgba(46,158,107,.16);align-items:baseline}
    .wa-pv:last-child{border-bottom:none}
    .wa-pv span{color:var(--wa-suave);min-width:104px;flex:none}
    .wa-pv b{word-break:break-word}
    .wa-mini{border:none;background:rgba(120,140,170,.18);border-radius:7px;padding:3px 9px;
             font-size:11px;cursor:pointer;font-family:inherit;color:inherit;font-weight:700}

    /* Sólido y no translúcido a propósito: el globo propio ya es verde claro,
       así que un verde transparente encima se volvía invisible. */
    .wa-procesar{border:none;background:#15603f;color:#fff;border-radius:9px;
                 padding:7px 12px;font-size:12px;font-weight:700;cursor:pointer;
                 font-family:inherit;margin-top:8px;display:block;width:100%;
                 box-shadow:0 1px 3px rgba(0,0,0,.18)}
    .wa-procesar:hover{background:#0f4730}

    /* ── Etiquetas ── */
    /* Un solo renglón deslizable, en cualquier pantalla. */
    /* Los días, debajo del buscador. Solo se ven cuando estás buscando. */
    .wa-dias{display:flex;gap:5px;align-items:center;flex-wrap:wrap;margin-top:8px}
    .wa-dias-t{font-size:12px;font-weight:700;color:var(--wa-suave);text-transform:uppercase;
               letter-spacing:.03em;margin-right:2px}

    .wa-filtros{display:flex;gap:5px;flex-wrap:nowrap;margin-top:9px;
                overflow-x:auto;scrollbar-width:none;padding-bottom:2px}
    .wa-filtros::-webkit-scrollbar{display:none}
    .wa-filtros > *{flex:none}

    /* La manito de arrastrar solo cuando de verdad hay algo que arrastrar.
       La clase la pone el JavaScript midiendo si el contenido se desborda. */
    .wa-desliza{cursor:grab}
    .wa-desliza:active{cursor:grabbing}
    .wa-fil{border:1.5px solid var(--c);background:none;color:var(--c);border-radius:999px;
            padding:3px 9px;font-size:11px;font-weight:700;cursor:pointer;font-family:inherit;
            display:inline-flex;gap:5px;align-items:center}
    .wa-fil.on{background:var(--c);color:#fff}
    .wa-fil-n{opacity:.8;font-weight:600}

    .wa-marcas{display:flex;gap:4px;flex-wrap:wrap;margin-top:5px}
    .wa-marca{font-size:9.5px;font-weight:800;color:#fff;border-radius:5px;padding:1px 6px;
              letter-spacing:.02em}

    .wa-plegar{border:none;background:rgba(120,140,170,.16);cursor:pointer;border-radius:9px;
               width:32px;height:30px;font-size:15px;font-family:inherit;color:inherit;flex:none}
    .wa-plegar:hover{background:rgba(120,140,170,.30)}

    /* Las etiquetas viven en la misma fila deslizable de la cabecera. */
    .wa-etq{border:1px dashed var(--c);background:none;color:var(--c);border-radius:999px;
            padding:5px 11px;font-size:11.5px;font-weight:700;cursor:pointer;
            font-family:inherit;opacity:.75;white-space:nowrap;flex:none}
    .wa-etq:hover{opacity:1}
    .wa-etq.on{background:var(--c);color:#fff;border-style:solid;opacity:1}

    /* ── La ventana del catálogo ── */
    .wa-cat-grupo{position:sticky;top:-1px;z-index:2;background:var(--wa-fondo-modal,#fff);font-weight:800;font-size:14.5px;
                  padding:10px 2px 6px;margin-top:8px;border-bottom:2px solid rgba(46,158,107,.35)}
    html.dark .wa-cat-grupo{background:#16202f}
    .wa-cat-talla{display:flex;align-items:center;justify-content:space-between;font-size:13px;font-weight:700;
                  color:var(--wa-suave);margin:10px 2px 4px}
    .wa-cat-todos{border:1px solid rgba(127,127,127,.35);background:none;border-radius:999px;padding:2px 10px;
                  font-size:11.5px;cursor:pointer;color:inherit}
    /* ── El lote para Express ── */
    /* 📌 Aviso de fijados: suave, en el centro. */
    .wa-modal-fondo.wa-fij-fondo{background:rgba(10,16,26,.35)}
    .wa-fij-aviso{width:min(460px,92vw);max-height:80vh;overflow:auto;background:#fff;border-radius:16px;
                  padding:16px 16px 12px;box-shadow:0 20px 50px rgba(10,16,26,.25);border:2px solid #f5c542;
                  animation:waFijIn .25s ease-out}
    html.dark .wa-fij-aviso{background:#16202f}
    .wa-fij-aviso{position:relative}
    .wa-fij-cerrar{position:absolute;top:8px;right:8px;border:none;background:rgba(127,127,127,.12);border-radius:50%;
                   width:30px;height:30px;font-size:15px;cursor:pointer;color:var(--wa-suave)}
    .wa-fij-t{font-size:15px;font-weight:800;margin-bottom:10px;padding-right:34px}
    .wa-fij-item{border:1px solid rgba(120,140,170,.3);border-radius:12px;padding:9px 10px;margin-bottom:8px;
                 background:rgba(245,197,66,.08)}
    .wa-fij-quien{font-size:11.5px;color:var(--wa-suave);font-weight:700;margin-bottom:3px}
    .wa-fij-txt{font-size:14px;white-space:pre-line;line-height:1.4}
    .wa-fij-btns{display:flex;gap:6px;flex-wrap:wrap;margin-top:8px}
    @keyframes waFijIn{from{opacity:0;transform:translateY(8px) scale(.98)}to{opacity:1;transform:none}}
    .wa-lote-t{font-size:13px;font-weight:800;margin:2px 0 8px}
    .wa-lote-t span{font-weight:600;color:var(--wa-suave)}
    .wa-lote-fila{display:flex;gap:10px;align-items:flex-start;justify-content:space-between;
                  padding:8px 2px;border-bottom:1px solid rgba(120,140,170,.16);font-size:13px}
    .wa-lote-dato{min-width:0;flex:1}
    .wa-lote-sub{font-size:12px;color:var(--wa-suave);margin-top:2px}
    .wa-lote-mot{font-size:12.5px;font-weight:700;color:#d4a017;margin-top:2px}
    .wa-lote-estado{flex:none;text-align:right;font-size:12.5px;max-width:45%}
    .wa-lote-esp{color:var(--wa-suave)}
    .wa-lote-ok{color:#2e9e6b;font-weight:700}
    .wa-lote-mal{color:#e5695f;font-weight:600}
    .wa-modal-fondo{position:fixed;inset:0;background:rgba(10,16,26,.62);z-index:60;
                    display:grid;place-items:center;padding:18px}
    .wa-modal{background:#fff;border-radius:16px;width:100%;max-width:460px;
              max-height:86vh;display:flex;flex-direction:column;overflow:hidden;
              box-shadow:0 18px 50px rgba(0,0,0,.32)}
    html.dark .wa-modal{background:#16202f}

    .wa-modal-cab{display:flex;align-items:center;gap:10px;padding:14px 16px;
                  border-bottom:1px solid #e5e7eb;font-size:15px;flex:none}
    html.dark .wa-modal-cab{border-color:rgba(255,255,255,.10)}
    .wa-modal-cab b{flex:1}
    .wa-modal-x,.wa-modal-atras{border:none;background:rgba(120,140,170,.16);cursor:pointer;
                border-radius:9px;width:30px;height:30px;font-size:14px;font-family:inherit;
                color:inherit;flex:none}
    .wa-modal-cuerpo{padding:16px;overflow-y:auto;flex:1}
    .wa-modal-pie{padding:13px 16px;border-top:1px solid #e5e7eb;display:flex;gap:12px;
                  align-items:center;flex-wrap:wrap;flex:none}
    html.dark .wa-modal-pie{border-color:rgba(255,255,255,.10)}

    .wa-tallas{display:grid;grid-template-columns:repeat(auto-fill,minmax(108px,1fr));gap:9px}
    .wa-talla-btn{border:1.5px solid #d1d5db;background:none;border-radius:12px;padding:13px 9px;
                  cursor:pointer;font-family:inherit;color:inherit;display:flex;
                  flex-direction:column;gap:3px;align-items:center}
    .wa-talla-btn:hover{border-color:#2e9e6b;background:rgba(46,158,107,.08)}
    .wa-talla-btn.on{border-color:#2e9e6b;background:rgba(46,158,107,.16)}
    html.dark .wa-talla-btn{border-color:rgba(255,255,255,.16)}
    .wa-talla-n{font-size:19px;font-weight:800}
    .wa-talla-c{font-size:11px;color:var(--wa-suave)}

    .wa-pres{width:100%;border:1.5px solid #e5e7eb;background:none;border-radius:11px;
             padding:11px 13px;margin-bottom:8px;cursor:pointer;font-family:inherit;
             color:inherit;display:flex;gap:11px;align-items:center;text-align:left}
    html.dark .wa-pres{border-color:rgba(255,255,255,.12)}
    .wa-pres.on{border-color:#2e9e6b;background:rgba(46,158,107,.09)}
    .wa-pres-check{width:22px;height:22px;border-radius:6px;border:1.5px solid #cbd5e1;
                   display:grid;place-items:center;font-size:13px;font-weight:800;flex:none}
    .wa-pres.on .wa-pres-check{background:#2e9e6b;border-color:#2e9e6b;color:#fff}
    .wa-foto{width:100%;border:1.5px solid #e5e7eb;background:none;border-radius:11px;
             padding:9px;margin-bottom:8px;cursor:pointer;font-family:inherit;color:inherit;
             display:flex;gap:11px;align-items:center;text-align:left}
    html.dark .wa-foto{border-color:rgba(255,255,255,.12)}
    .wa-foto:hover{border-color:#2e9e6b;background:rgba(46,158,107,.07)}
    .wa-foto.on{border-color:#2e9e6b;background:rgba(46,158,107,.11)}
    .wa-foto.on .wa-pres-check{background:#2e9e6b;border-color:#2e9e6b;color:#fff}
    .wa-foto img{width:56px;height:56px;object-fit:cover;border-radius:8px;flex:none}
    .wa-foto b{display:block;font-size:14px}
    .wa-foto-p{display:block;font-size:12px;color:var(--wa-suave);margin-top:2px}

    .wa-uso{display:flex;gap:9px;align-items:center;font-size:12.5px;cursor:pointer;
            background:rgba(120,140,170,.10);border-radius:9px;padding:9px 11px}
    .wa-uso-no{opacity:.5;cursor:not-allowed}

    .wa-pres-t{display:block;font-weight:700;font-size:14px}
    .wa-pres-p{display:block;font-size:12.5px;color:var(--wa-suave);margin-top:2px}

    .wa-eti{font-size:11px;font-weight:700;border-radius:7px;padding:2px 8px}
    .wa-eti-ok{background:rgba(46,158,107,.16);color:#15603f}
    .wa-eti-mal{background:rgba(229,105,95,.16);color:#b91c1c}
    html.dark .wa-eti-ok{color:#9fe1cb} html.dark .wa-eti-mal{color:#f5c4b3}
</style>

<style>
    .wa-prog{position:fixed;left:50%;bottom:92px;transform:translateX(-50%);z-index:9999;
             width:min(420px,calc(100vw - 24px));background:var(--wa-panel,#fff);color:inherit;
             border:1px solid rgba(148,163,184,.35);border-radius:14px;padding:11px 14px 10px;
             box-shadow:0 10px 30px rgba(0,0,0,.18)}
    html.dark .wa-prog{background:#1f2937}
    .wa-prog-cab{display:flex;justify-content:space-between;gap:10px;font-size:13.5px;font-weight:700;margin-bottom:7px}
    .wa-prog-barra{height:9px;border-radius:99px;background:rgba(148,163,184,.25);overflow:hidden}
    .wa-prog-barra i{display:block;height:100%;width:0;border-radius:99px;background:#25d366;transition:width .35s ease}
    .wa-prog-barra i.mal{background:#f59e0b}
    .wa-prog-det{font-size:12px;opacity:.75;margin-top:6px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}

    /* 📱 Teléfono: los globos aprovechan el ancho de la pantalla (Wil: se veían
       "gorditos", cortando a menos de la mitad). Las reglas de teléfono de
       arriba (88%, relleno de 10 px) quedaban pisadas por las generales, que
       vienen después en la hoja; por eso van acá al final y más específicas. */
    @media(max-width:900px){
        .wa .wa-chat{padding:8px 6px}
        .wa .wa-chat .wa-glo{max-width:92%;padding:8px 11px}
    }
</style>
