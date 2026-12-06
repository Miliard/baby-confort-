<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <script>(function(){try{var t=localStorage.getItem('bc_theme');var s=window.matchMedia&&window.matchMedia('(prefers-color-scheme: dark)').matches;if(t==='dark'||(!t&&s)){document.documentElement.classList.add('dark');}}catch(e){}})();</script>
    <title>@yield('title', 'Baby-Confort | Pañales Aiwibi antialérgicos en El Salvador')</title>
    <link rel="canonical" href="{{ url()->current() }}">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="Baby-Confort">
    <meta property="og:title" content="@yield('og_title', 'Pañales Aiwibi antialérgicos | Baby-Confort El Salvador 👶')">
    <meta property="og:description" content="@yield('og_desc', 'Pañales y calzoncitos Aiwibi antialérgicos, alta absorción y protección de noche. Entrega en todo El Salvador. Pide fácil por WhatsApp.')">
    <meta property="og:image" content="@yield('og_image_abs', request()->schemeAndHttpHost() . '/' . trim(\Illuminate\Support\Facades\View::yieldContent('og_image', 'og-image.png'), '/'))">
    <meta property="og:image:type" content="@yield('og_image_type', 'image/png')">
    {{-- Solo se declaran las medidas cuando sabemos que son exactas: si no coinciden
         con la foto real, WhatsApp descarta la vista previa y no muestra imagen. --}}
    @hasSection('og_sin_medidas')
    @else
        <meta property="og:image:width" content="1200">
        <meta property="og:image:height" content="630">
    @endif
    <meta property="og:image:alt" content="@yield('og_title', 'Baby-Confort')">
    <meta property="og:locale" content="es_SV">
    <meta property="og:url" content="@yield('og_url', request()->url())">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="description" content="@yield('meta_desc', 'Pañales Aiwibi antialérgicos en El Salvador: alta absorción, hipoalergénicos y protección de noche. Calzoncitos, pañales de bebé y talla especial. Pide por WhatsApp con entrega a domicilio.')">
    <meta name="keywords" content="@yield('meta_keywords', 'pañales Aiwibi, pañales antialérgicos, pañales El Salvador, calzoncitos Aiwibi, pañales de noche, pañales hipoalergénicos, pañales de bebé, talla especial')">
    {{-- Datos estructurados del negocio (ayuda a Google a mostrar la tienda con nombre y logo) --}}
    <script type="application/ld+json">{!! json_encode([
        '@context' => 'https://schema.org',
        '@type'    => 'OnlineStore',
        'name'     => 'Baby-Confort',
        'url'      => url('/'),
        'logo'     => asset('favicon-192.png'),
        'image'    => asset('og-image.png'),
        'areaServed' => 'SV',
        'sameAs'   => [],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
    <link rel="icon" type="image/png" sizes="32x32" href="{{ asset('favicon-32.png') }}">
    <link rel="icon" type="image/png" sizes="192x192" href="{{ asset('favicon-192.png') }}">
    <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">
    @php $fbPixel = \App\Models\Setting::get('fb_pixel', ''); @endphp
    @if($fbPixel)
    <script>
    !function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?
    n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;
    n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;
    t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,
    document,'script','https://connect.facebook.net/en_US/fbevents.js');
    fbq('init', '{{ $fbPixel }}');
    fbq('track', 'PageView');
    </script>
    <noscript><img height="1" width="1" style="display:none"
    src="https://www.facebook.com/tr?id={{ $fbPixel }}&ev=PageView&noscript=1"/></noscript>
    @endif
    <script>window.BC_ENVIO = {{ (float) ($envio ?? 2.5) }};</script>
    <script>window.BC_ENVIO_GRATIS = {{ (float) \App\Models\Setting::envioGratisDesde() }};</script>
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>

    {{-- Rubik para títulos, Nunito Sans para texto. Solo los pesos que se usan:
         cada peso extra es más que descargar antes de ver la página.
         display=swap muestra el texto con la letra del sistema mientras cargan,
         así nunca se ve una página en blanco esperando la tipografía. --}}
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Nunito+Sans:wght@400;600;700;800&family=Rubik:wght@500;600;700;800&display=swap" rel="stylesheet">

    <style>
        :root{
            /* El azul pasó de #4aa3df a #1558b0. No es gusto: el celeste sobre
               blanco daba 2.6 de contraste y el mínimo legible es 4.5. Los
               precios, los enlaces y los títulos en celeste se leían mal a
               plena luz — que es donde la gente mira un teléfono. Este da 6.9.
               El celeste sigue vivo como --azul-claro, para fondos. */
            --azul:#1558b0;--azul-osc:#0f4488;--azul-claro:#eaf2fd;
            --teal:#2fb2ac;--teal-osc:#259a95;
            --coral:#ff8a80;--coral-osc:#e5695f;

            /* Texto más oscuro y gris secundario más firme, por lo mismo. */
            --texto:#0f172a;--gris:#475569;
            --borde:#e2e8f0;--ok:#15803d;--fondo:#f7f9fc;

            /* Color exclusivo del botón de compra. Va aparte del teal de marca
               porque teal + texto blanco solo da 2.1:1 de contraste. */
            --cta:#c2410c;--cta-osc:#9a330a;--on-cta:#ffffff;

            --sombra:0 1px 2px rgba(15,23,42,.06),0 8px 24px rgba(15,23,42,.06);
            --sombra-lg:0 2px 4px rgba(15,23,42,.08),0 16px 40px rgba(15,23,42,.10);
            --radio:16px;--radio-sm:10px;--radio-lg:24px;

            /* Escala de espaciados. Tener una escala y no números sueltos es lo
               que hace que las pantallas se vean de la misma familia. */
            --s1:8px;--s2:16px;--s3:24px;--s4:32px;--s5:48px;--s6:72px;

            --tipo-titulo:"Rubik",system-ui,sans-serif;
            --tipo-texto:"Nunito Sans",system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;
        }
        *{box-sizing:border-box}
        body{margin:0;background:var(--fondo);color:var(--texto);font-family:var(--tipo-texto);font-size:16px;line-height:1.55;-webkit-font-smoothing:antialiased}

        /* Los títulos con su propia tipografía: es lo que le da carácter a la
           página sin tener que cambiar ninguna estructura. */
        h1,h2,h3{font-family:var(--tipo-titulo);line-height:1.2;letter-spacing:-.01em}

        /* El anillo de foco. Sin esto, quien navega con teclado no sabe dónde
           está parado. Con :focus-visible solo aparece al usar el teclado, así
           que con el mouse no se ve nada raro. */
        :focus-visible{outline:3px solid var(--azul);outline-offset:2px;border-radius:6px}

        /* Saltar al contenido: el primer tabulador de la página. Escondido
           hasta que alguien lo enfoca. */
        .saltar{position:absolute;left:-9999px;top:0;background:var(--azul);color:#fff;
                padding:12px 20px;z-index:100;border-radius:0 0 var(--radio-sm) 0;font-weight:700}
        .saltar:focus{left:0}
        img{max-width:100%;display:block}
        a{color:inherit;text-decoration:none}
        .contenedor{max-width:1100px;margin:0 auto;padding:0 16px}
        .header{position:sticky;top:0;z-index:50;background:#fff;border-bottom:1px solid var(--borde);box-shadow:0 2px 8px rgba(47,127,191,.05)}
        .header-inner{display:flex;align-items:center;justify-content:space-between;height:64px}
        .logo{display:flex;align-items:center;gap:10px;font-weight:800;font-size:20px}
        .logo-badge{width:38px;height:38px;border-radius:12px;background:linear-gradient(135deg,var(--azul),var(--azul-osc));color:#fff;display:grid;place-items:center;font-size:20px}
        .logo .marca span{color:var(--azul-osc)}
        .logo .marca small{display:block;font-size:11px;color:var(--gris);font-weight:500}
        .btn-carrito{position:relative;border:1px solid var(--borde);background:#fff;padding:9px 14px;border-radius:999px;font-weight:700;cursor:pointer;display:flex;align-items:center;gap:8px;font-size:15px}
        .btn-carrito:hover{border-color:var(--azul)}
        .ham-btn{background:none;border:1px solid var(--borde);border-radius:10px;width:40px;height:40px;font-size:20px;cursor:pointer;color:var(--azul-osc);display:grid;place-items:center;flex:none}
        .ham-btn:hover{border-color:var(--azul)}
        .ham-menu{background:#fff;border-bottom:1px solid var(--borde);box-shadow:0 8px 18px rgba(47,127,191,.08)}
        .ham-menu .contenedor{display:flex;flex-direction:column;padding:6px 16px 12px}
        .ham-menu a{padding:12px 6px;border-bottom:1px solid var(--borde);color:var(--texto);text-decoration:none;font-weight:700;font-size:15px}
        .ham-menu a:last-child{border-bottom:none}
        .ham-menu a:hover{color:var(--azul-osc)}
        .badge{position:absolute;top:-8px;right:-8px;background:var(--coral);color:#fff;border-radius:999px;min-width:20px;height:20px;font-size:12px;font-weight:800;display:grid;place-items:center;padding:0 5px}
        .hero{background:linear-gradient(135deg,var(--azul-claro),#fff);border-bottom:1px solid var(--borde);padding:36px 0}
        .hero h1{margin:0 0 8px;font-size:28px;line-height:1.15}
        .hero p{margin:0;color:var(--gris);font-size:16px;max-width:620px}
        .pills{margin-top:16px;display:flex;flex-wrap:wrap;gap:8px}
        .pill-i{background:#fff;border:1px solid var(--borde);color:var(--azul-osc);padding:6px 12px;border-radius:999px;font-size:13px;font-weight:600;display:inline-flex;align-items:center;gap:7px}
        .pill-i svg{flex:none}
        .seccion-titulo{font-size:22px;margin:28px 0 4px}
        .seccion-sub{color:var(--gris);margin:0 0 20px;font-size:15px}
        /* catálogo */
        .grid{display:grid;gap:18px;grid-template-columns:repeat(auto-fill,minmax(240px,1fr));padding-bottom:48px}
        @media(max-width:600px){.grid{grid-template-columns:repeat(2,1fr);gap:12px}}
        .pcard{background:#fff;border:1px solid var(--borde);border-radius:var(--radio);overflow:hidden;display:flex;flex-direction:column;box-shadow:var(--sombra);transition:transform .08s, box-shadow .08s}
        .pcard:hover{transform:translateY(-3px);box-shadow:0 12px 26px rgba(47,127,191,.16)}
        .pcard .img{background:#fff;aspect-ratio:1/1;display:grid;place-items:center;padding:14px;border-bottom:1px solid var(--borde)}
        .pcard .img img{width:100%;height:100%;max-height:100%;object-fit:contain}
        .pcard .body{padding:16px;display:flex;flex-direction:column;gap:6px;flex:1}
        .pcard .marca{font-size:12px;color:var(--gris);text-transform:uppercase;letter-spacing:.5px}
        .pcard .nom{font-size:16px;font-weight:700;line-height:1.25;flex:1}
        .pcard .precio{color:var(--azul-osc);font-weight:800;font-size:18px}
        .pcard .ver{margin-top:6px;background:var(--cta);color:var(--on-cta);text-align:center;border-radius:10px;padding:9px;font-weight:700;font-size:14px;min-height:44px;display:grid;place-items:center}
        .pcard:hover .ver{background:var(--cta-osc)}
        .pcard .unidad{font-size:12.5px;color:var(--gris);font-weight:600;margin-top:-2px}
        /* ===== Página de producto ===== */
        .pdp{display:grid;grid-template-columns:1.1fr 1fr;gap:30px;padding:24px 0 48px}
        @media(max-width:820px){.pdp{grid-template-columns:1fr;gap:20px}}
        .gal-main{background:#fff;border:1px solid var(--borde);border-radius:16px;overflow:hidden;aspect-ratio:1/1;display:grid;place-items:center;position:relative}
        .gal-main img{width:100%;height:100%;object-fit:contain}
        .gal-nav{z-index:3}
        .gal-main img.anim{animation:slideFade .7s ease}
        @keyframes slideFade{0%{opacity:0;transform:translateX(34px)}100%{opacity:1;transform:translateX(0)}}
        .gal-nav{position:absolute;top:50%;transform:translateY(-50%);width:44px;height:44px;border-radius:999px;background:#fff;border:1px solid var(--borde);box-shadow:0 2px 10px rgba(15,23,42,.12);color:#2b3a4a;cursor:pointer;font-size:20px;display:grid;place-items:center}
        .gal-nav.prev{left:10px}.gal-nav.next{right:10px}
        .gal-thumbs{display:flex;gap:10px;margin-top:12px;flex-wrap:wrap}
        .gal-thumbs .th{width:74px;height:74px;border-radius:10px;overflow:hidden;border:2px solid var(--borde);cursor:pointer;background:#fff;display:grid;place-items:center;padding:4px}
        .gal-thumbs .th.sel{border-color:var(--teal)}
        .gal-thumbs .th img{width:100%;height:100%;object-fit:contain}
        .trust{display:flex;align-items:center;gap:10px;background:#fff5f2;border-radius:12px;padding:10px 12px;font-size:13px}
        .trust .avs{display:flex}
        .trust .avs span{width:26px;height:26px;border-radius:999px;background:var(--azul-claro);border:2px solid #fff;margin-left:-8px;display:grid;place-items:center;font-size:13px}
        .pdp h1{font-size:26px;margin:14px 0 8px;line-height:1.2}
        .pdp .desc{color:var(--gris);font-size:15px;line-height:1.6}
        .pdp .precio{font-size:22px;font-weight:800;margin:12px 0}
        .pdp .precio small{color:var(--gris);font-weight:600;font-size:14px}
        hr.sep{border:none;border-top:1px solid var(--borde);margin:16px 0}
        .feat{display:flex;align-items:flex-start;gap:10px;margin:9px 0;font-size:14.5px}
        .feat .ic{width:30px;height:30px;border-radius:8px;background:var(--azul-claro);display:grid;place-items:center;font-size:16px;flex:none}
        .infobar{display:flex;align-items:center;gap:8px;background:#fff5f2;border-radius:10px;padding:9px 12px;font-size:13.5px;margin:12px 0;color:var(--texto)}
        .infobar .dot{width:9px;height:9px;border-radius:999px;background:var(--teal)}
        .size-label{font-size:12px;font-weight:700;color:var(--gris);letter-spacing:.5px;margin:14px 0 8px}
        .size-pills{display:flex;flex-wrap:wrap;gap:10px}
        .spill{border:1px solid var(--borde);background:#fff;border-radius:999px;padding:9px 16px;cursor:pointer;font-weight:700;font-size:14px}
        .spill.sel{border-color:var(--teal);background:#e9f8f7;color:var(--teal-osc)}
        .spill:disabled{opacity:.7;cursor:not-allowed;color:var(--gris);border-style:dashed;background:#f7f9fb}
        .spill:disabled small{color:var(--coral-osc);font-weight:800;font-size:10.5px}
        .cta{margin-top:16px;background:var(--cta);color:var(--on-cta);border:none;border-radius:12px;padding:15px;font-size:16px;font-weight:800;width:100%;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:8px}
        .cta:hover{background:var(--cta-osc)}
        .metarow{display:flex;gap:16px;margin-top:16px;flex-wrap:wrap}
        .metarow .m{display:flex;align-items:center;gap:8px;font-size:13px;color:var(--gris)}
        .metarow .m b{color:var(--texto)}
        .warn{margin-top:16px;border:1px solid #f3c6c0;background:#fff5f2;border-radius:12px;padding:14px}
        .warn .t{color:var(--coral-osc);font-weight:800;font-size:14px;margin-bottom:4px}
        .warn .b{font-size:13.5px;color:var(--texto);line-height:1.55}
        .volver{display:inline-flex;gap:6px;align-items:center;color:var(--gris);font-size:14px;margin:16px 0 0}
        /* ===== inputs / botones comunes ===== */
        .campo{display:flex;flex-direction:column;gap:5px}
        .campo label{font-size:13px;font-weight:600}
        select,input,textarea{width:100%;border:1px solid var(--borde);border-radius:10px;padding:10px 12px;font-size:15px;font-family:inherit;background:#fff;color:var(--texto)}
        select:focus,input:focus,textarea:focus{outline:none;border-color:var(--azul)}
        .btn{border:none;border-radius:12px;padding:12px 16px;font-size:15px;font-weight:700;cursor:pointer;width:100%}
        .btn-azul{background:var(--azul);color:#fff}.btn-azul:hover{background:var(--azul-osc)}
        .btn-coral{background:var(--coral);color:#fff}.btn-coral:hover{background:var(--coral-osc)}
        .btn-verde{background:var(--ok);color:#fff}
        .btn-linea{background:#fff;border:1px solid var(--borde);color:var(--texto)}
        .btn:disabled{opacity:.5;cursor:not-allowed}
        /* ===== carrito (drawer) ===== */
        .overlay{position:fixed;inset:0;background:rgba(20,40,60,.45);z-index:60;display:flex;justify-content:flex-end}
        .drawer{width:100%;max-width:420px;background:var(--fondo);height:100%;display:flex;flex-direction:column;box-shadow:-8px 0 30px rgba(0,0,0,.15)}
        .drawer-head{padding:18px;background:#fff;border-bottom:1px solid var(--borde);display:flex;align-items:center;justify-content:space-between}
        .drawer-head h3{margin:0;font-size:18px}
        .cerrar{border:none;background:none;font-size:26px;cursor:pointer;color:var(--gris);line-height:1}
        .drawer-body{flex:1;overflow-y:auto;padding:16px;display:flex;flex-direction:column;gap:12px}
        .drawer-foot{background:#fff;border-top:1px solid var(--borde);padding:16px}
        .item{background:#fff;border:1px solid var(--borde);border-radius:12px;padding:12px;display:flex;gap:12px}
        .item img{width:56px;height:56px;object-fit:contain;background:var(--azul-claro);border-radius:8px;padding:4px}
        .item .nom{font-weight:700;font-size:14px;line-height:1.3}
        .item .meta{font-size:12.5px;color:var(--gris);margin-top:4px;display:flex;align-items:center;gap:6px;flex-wrap:wrap}
        .talla-badge{background:var(--teal);color:#fff;font-weight:800;font-size:12px;letter-spacing:.4px;padding:3px 9px;border-radius:999px;white-space:nowrap}
        .lineabajo{display:flex;align-items:center;justify-content:space-between;margin-top:8px}
        .qtybox{display:flex;align-items:center;gap:8px}
        .qtybox button{width:28px;height:28px;border-radius:8px;border:1px solid var(--borde);background:#fff;cursor:pointer;font-size:16px;font-weight:700}
        .quitar{border:none;background:none;color:var(--coral-osc);font-size:12.5px;cursor:pointer;font-weight:600}
        .total-fila{display:flex;align-items:center;justify-content:space-between;margin-bottom:12px}
        .total-fila b{font-size:22px;color:var(--azul-osc)}
        .vacio{text-align:center;color:var(--gris);padding:40px 10px}.vacio .emoji{font-size:40px}
        .form-grid{display:flex;flex-direction:column;gap:12px}
        .pago-ops{display:flex;flex-direction:column;gap:8px}
        .pago-op{border:1px solid var(--borde);border-radius:10px;padding:11px 12px;display:flex;gap:10px;align-items:center;cursor:pointer;background:#fff;font-size:14px}
        .pago-op.sel{border-color:var(--azul);background:var(--azul-claro)}.pago-op input{width:auto}
        .aviso{font-size:12.5px;color:var(--gris);background:var(--azul-claro);padding:10px 12px;border-radius:10px}
        .envio-gratis-bar{background:linear-gradient(135deg,#eef8f2,#eaf5fc);border:1px solid #cfe8dc;border-radius:12px;padding:11px 13px;margin-bottom:4px}
        .egb-msg{font-size:13px;color:var(--texto);margin-bottom:8px}
        .egb-msg b{color:var(--teal-osc)}
        .egb-ok{color:var(--teal-osc);font-weight:700}
        .egb-track{height:8px;background:#e2ebe6;border-radius:999px;overflow:hidden}
        .egb-fill{height:100%;background:linear-gradient(90deg,var(--teal),var(--ok));border-radius:999px;transition:width .35s ease}
        .error{font-size:12.5px;color:var(--coral-osc)}
        .cupon-box{margin-bottom:10px}
        .cupon-row{display:flex;gap:8px}
        .cupon-input{flex:1;border:1px dashed var(--borde);border-radius:10px;padding:10px 12px;font-size:14px}
        .cupon-btn{flex:none;border:none;background:var(--azul);color:#fff;border-radius:10px;padding:0 16px;font-weight:700;font-size:14px;cursor:pointer}
        .cupon-btn:disabled{opacity:.6;cursor:default}
        .cupon-ok{display:flex;align-items:center;justify-content:space-between;gap:10px;background:#eef8f2;border:1px solid #bfe6cf;border-radius:10px;padding:9px 12px;font-size:14px;color:var(--texto)}
        .cupon-ok b{color:var(--teal-osc)}
        .cupon-quitar{border:none;background:none;color:var(--coral-osc);font-size:12.5px;font-weight:700;cursor:pointer}
        .cupon-error{font-size:12.5px;color:var(--coral-osc);margin-top:6px}
        html.dark .cupon-input{background:#16202f;color:var(--texto)}
        html.dark .cupon-ok{background:#14261c;border-color:#2f5a3f}
        .footer{border-top:1px solid var(--borde);background:#fff;padding:28px 0;margin-top:20px;color:var(--gris);font-size:14px}
        .footer b{color:var(--texto)}
        .footer-links{display:flex;flex-wrap:wrap;gap:8px 18px;margin-top:12px}
        .footer-links a{color:var(--azul-osc);font-weight:700;text-decoration:none;font-size:13.5px}
        .footer-links a:hover{text-decoration:underline}
        .wa-float{position:fixed;right:18px;bottom:18px;z-index:70;width:58px;height:58px;border-radius:999px;background:#25D366;display:grid;place-items:center;box-shadow:0 6px 18px rgba(0,0,0,.28);transition:transform .1s}
        .wa-float:hover{transform:scale(1.07)}
        .wa-float svg{width:32px;height:32px;fill:#fff}
        .wa-float .tip{position:absolute;right:70px;background:#fff;color:var(--texto);border:1px solid var(--borde);border-radius:10px;padding:7px 11px;font-size:13px;font-weight:600;white-space:nowrap;box-shadow:var(--sombra);opacity:0;pointer-events:none;transition:opacity .15s}
        .wa-float:hover .tip{opacity:1}
        /* Fondo galaxia pastel (limpio y suave) */
        body{background:
            radial-gradient(1100px 620px at 12% 8%, rgba(179,201,255,.40), transparent 62%),
            radial-gradient(1000px 700px at 88% 16%, rgba(224,190,255,.34), transparent 60%),
            radial-gradient(950px 650px at 78% 92%, rgba(255,201,231,.26), transparent 60%),
            radial-gradient(700px 500px at 30% 80%, rgba(198,240,255,.30), transparent 62%),
            linear-gradient(180deg,#eef3ff 0%,#f5f0ff 45%,#fef6fb 100%);
            background-attachment:fixed;}
        .hero{background:transparent !important;border-bottom:1px solid rgba(255,255,255,.6) !important}
        .footer{background:rgba(255,255,255,.7)}
        /* Slider guía de tallas */
        .sg-wrap{max-width:640px;margin:28px auto;background:rgba(255,255,255,.75);backdrop-filter:blur(6px);border:1px solid #e7ddff;border-radius:22px;padding:22px;text-align:center;box-shadow:0 10px 30px rgba(120,120,200,.15)}
        .sg-wrap h3{margin:0 0 14px;font-size:20px;color:var(--azul-osc)}
        .sg-view{display:flex;align-items:center;justify-content:center;gap:10px}
        .sg-slide{flex:1;background:linear-gradient(135deg,#eaf2ff,#f3ecff);border-radius:16px;padding:24px 16px;min-height:120px;display:flex;flex-direction:column;justify-content:center;gap:6px;animation:sgIn .5s ease}
        @keyframes sgIn{0%{opacity:.2;transform:translateX(18px)}100%{opacity:1;transform:translateX(0)}}
        .sg-talla{font-size:26px;font-weight:800;color:#5a6fb0}
        .sg-kg{font-size:20px;font-weight:700;color:var(--texto)}
        .sg-lb{font-size:15px;color:var(--gris)}
        .sg-arrow{width:40px;height:40px;border-radius:999px;border:none;background:#fff;box-shadow:var(--sombra);cursor:pointer;font-size:22px;color:var(--azul-osc);flex:none}
        .sg-dots{display:flex;gap:7px;justify-content:center;margin-top:14px}
        .sg-dots span{width:9px;height:9px;border-radius:999px;background:#d7ddef;cursor:pointer}
        .sg-dots span.on{background:var(--azul);width:22px;border-radius:999px}
        .sg-msg{margin:16px 0 12px;color:var(--texto);font-weight:600}
        .sg-wa{display:inline-flex;align-items:center;gap:8px;background:#25D366;color:#fff;padding:10px 18px;border-radius:999px;font-weight:700;font-size:14px}
        .sg-sub{margin:-8px 0 16px;color:var(--gris);font-size:13.5px}
        .sg-group-title{text-align:left;color:var(--azul-osc);font-size:12.5px;font-weight:800;text-transform:uppercase;letter-spacing:.04em;margin:0 0 9px}
        .sg-group-title.alt{color:#c04d80;margin-top:18px}
        .sg-grid{display:grid;gap:10px}
        .sg-grid-3{grid-template-columns:repeat(3,1fr)}
        .sg-grid-2{grid-template-columns:repeat(2,1fr)}
        @media(max-width:460px){.sg-grid-3{grid-template-columns:repeat(2,1fr)}}
        .sg-card{display:flex;flex-direction:column;align-items:center;gap:7px;background:#fff;border:1px solid var(--borde);border-radius:12px;padding:13px 8px;text-align:center;transition:border-color .12s,box-shadow .12s}
        .sg-card:hover{border-color:var(--azul);box-shadow:0 4px 12px rgba(74,163,223,.16)}
        .sg-card.nino{border-color:#f4c0d1}
        .sg-card.nino:hover{border-color:#d4537e;box-shadow:0 4px 12px rgba(212,83,126,.16)}
        .sg-cpill{background:linear-gradient(135deg,var(--azul),var(--azul-osc));color:#fff;font-weight:800;font-size:13.5px;border-radius:999px;padding:5px 15px}
        .sg-cpill.alt{background:linear-gradient(135deg,#e87ba6,#d4537e)}
        .sg-crango{color:var(--gris);font-size:12px;font-weight:600}
        .sg-help{background:var(--azul-claro);border-radius:12px;padding:12px 14px;color:var(--texto);font-size:13px;margin:16px 0 12px}
        .sg-list{display:grid;gap:9px}
        @media(min-width:560px){.sg-list{grid-template-columns:1fr 1fr}}
        .sg-row{display:flex;align-items:center;gap:12px;background:linear-gradient(135deg,#eef4ff,#f4eeff);border:1px solid #e7ddff;border-radius:14px;padding:10px 12px}
        .sg-pill{flex:none;min-width:92px;text-align:center;background:linear-gradient(135deg,#8fb4f2,#a99bf0);color:#fff;font-weight:800;border-radius:10px;padding:7px 10px;font-size:14px}
        .sg-pill.alt{background:linear-gradient(135deg,#f6a5c8,#c79bf0);min-width:104px}
        .sg-range{font-weight:700;color:var(--texto);font-size:14.5px}
        .sg-esp-title{margin:16px 0 8px;font-weight:800;color:#b06aa8}
        .sg-row{cursor:pointer;transition:border-color .12s, box-shadow .12s}
        .sg-row:hover{border-color:#c3aefb}
        .sg-row.sel{border-color:var(--azul);box-shadow:0 0 0 2px rgba(74,163,223,.25)}
        .sg-more{margin-left:auto;font-size:12px;color:var(--azul-osc);font-weight:800;white-space:nowrap}
        .sg-panel{margin-top:14px;background:#fff;border:1px solid var(--borde);border-radius:14px;padding:14px;text-align:left}
        .sg-panel .h{font-weight:800;margin-bottom:10px;color:var(--azul-osc)}
        .sg-prod{display:flex;gap:12px;align-items:center;background:#f8fbff;border:1px solid var(--borde);border-radius:12px;padding:9px 10px;margin-bottom:8px}
        .sg-prod img{width:48px;height:48px;object-fit:contain;background:var(--azul-claro);border-radius:8px;padding:3px;flex:none}
        .sg-prod .n{font-weight:700;font-size:14px;line-height:1.25}
        .sg-prod .d{font-size:12.5px;color:var(--gris);margin-top:2px}
        .sg-prod .go{margin-left:auto;color:var(--teal-osc);font-weight:800;font-size:13px;white-space:nowrap}
        .sg-none{font-size:13.5px;color:var(--gris);background:#f8fbff;border:1px dashed var(--borde);border-radius:10px;padding:10px}
        .btn-compartir{margin-top:8px;width:100%;border:1px solid var(--azul);background:#eef6ff;color:var(--azul-osc);border-radius:10px;padding:10px;font-weight:700;font-size:14px;cursor:pointer;transition:background .1s}
        .btn-compartir:hover{background:#e0f7e9}
        html.dark .btn-compartir{background:#14261c;border-color:#2f5a3f;color:#63d891}
        .btn-compartir:disabled{opacity:.85;cursor:default}
        /* El de copiar es el principal (azul); compartir queda como alternativa */
        .btn-compartir-alt{border-color:var(--borde);background:#fff;color:var(--gris);font-size:12.5px;padding:7px;margin-top:6px}
        /* Discreto: solo lo usa quien vende, no debe competir con "Añadir al carrito" */
        .btn-copiar-link{margin-top:10px;width:100%;border:1px solid var(--borde);background:transparent;color:var(--gris);border-radius:10px;padding:8px;font-weight:600;font-size:12.5px;cursor:pointer;transition:background .1s,color .1s}
        .btn-copiar-link:hover{background:#f7fafc;color:var(--azul-osc)}
        .btn-copiar-link:disabled{opacity:.9;cursor:default;color:var(--teal-osc);border-color:var(--teal)}
        html.dark .btn-copiar-link:hover{background:#16202f;color:#7fb6ff}
        .fila-imagen{display:flex;gap:6px;margin-top:6px}
        .fila-imagen .btn-compartir{flex:1;width:auto}
        .btn-compartir-alt:hover{background:#f7fafc}
        html.dark .btn-compartir-alt{background:#16202f;border-color:var(--borde);color:var(--gris)}
        .agotado-chip{position:absolute;top:10px;left:10px;z-index:3;background:#55606e;color:#fff;font-weight:800;font-size:12px;padding:6px 12px;border-radius:999px;letter-spacing:.3px}
        .oferta-bubble{position:absolute;top:10px;left:10px;z-index:3;background:linear-gradient(135deg,#d94b3f,#b93327);color:#fff;font-weight:800;font-size:12.5px;padding:7px 13px;border-radius:999px;box-shadow:0 4px 12px rgba(229,105,95,.45);transform:rotate(-7deg);letter-spacing:.3px}
        .pcard .img{position:relative}
        .gal-main .oferta-bubble{top:12px;left:12px;font-size:13.5px}
        .precio-antes{color:var(--gris);text-decoration:line-through;font-weight:600;margin-right:8px;font-size:.82em}
        /* ===== Botón modo noche ===== */
        .theme-btn{background:none;border:1px solid var(--borde);border-radius:999px;width:40px;height:40px;font-size:18px;cursor:pointer;display:grid;place-items:center;flex:none;line-height:1}
        .theme-btn:hover{border-color:var(--azul)}
        .theme-btn .th-moon,.theme-btn .th-sun{display:grid;place-items:center}
        .theme-btn .th-sun{display:none}
        html.dark .theme-btn .th-moon{display:none}
        html.dark .theme-btn .th-sun{display:grid}
        /* Los botones no heredan el color del texto: sin esto el ícono salía
           negro, y en modo oscuro no se veía. En claro va del color del texto;
           en oscuro, el sol amarillo y el borde más visible. */
        .theme-btn{color:var(--azul-osc)}
        html.dark .theme-btn{color:#ffd76a;border-color:rgba(255,255,255,.28)}
        html.dark .theme-btn:hover{border-color:#ffd76a}

        /* ===== MODO NOCHE ===== */
        html.dark{
            --azul:#5cb0e6;--azul-osc:#9ccff2;--azul-claro:#16273f;
            --teal:#3cc7c0;--teal-osc:#63d8d1;
            --coral:#ff9a90;--coral-osc:#ffb2aa;
            --texto:#e7eef6;--gris:#9db0c2;
            --borde:#2a3547;--ok:#43c07f;--fondo:#0e1420;
            --cta:#f97316;--cta-osc:#fb8a3c;--on-cta:#16110a;
            --sombra:0 6px 18px rgba(0,0,0,.4);
        }
        html.dark body{
            /* Fondo sólido con una sola veladura: el producto es lo unico que
               tiene que llamar la atencion. (El cielo estrellado estaba aqui.) */
            background:
                radial-gradient(1200px 700px at 50% 0%, rgba(38,60,104,.28), transparent 70%),
                linear-gradient(180deg,#0e1420 0%,#111a2b 55%,#0e1622 100%);
            background-attachment:fixed;
        }
        html.dark .hero{background:transparent !important;border-bottom:1px solid rgba(255,255,255,.08) !important}

        /* ===== MODO OSCURO: cielo de noche con nubes y estrellas =====
           Inspirado en el fondo de los empaques: azul de noche, nubes suaves,
           estrellitas y una luna. Solo en modo oscuro; el modo claro queda
           como estaba. Todo dibujado acá (sin imágenes que descargar). */
        html.dark body{
            background:
                radial-gradient(900px 520px at 85% 0%, rgba(120,150,230,.22), transparent 70%),
                linear-gradient(180deg,#0f1b45 0%,#16295f 45%,#1d3577 75%,#13224f 100%) !important;
            background-attachment:fixed !important}
        html.dark body::before{content:"";position:fixed;inset:0;z-index:-1;pointer-events:none;
            background:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='480' height='300' viewBox='0 0 480 300'%3E%3Ccircle cx='165' cy='77' r='1.5' fill='%23fff' fill-opacity='0.35'/%3E%3Ccircle cx='37' cy='274' r='0.8' fill='%23fff' fill-opacity='0.7'/%3E%3Ccircle cx='298' cy='29' r='1' fill='%23fff' fill-opacity='0.35'/%3E%3Ccircle cx='44' cy='222' r='1.5' fill='%23fff' fill-opacity='0.35'/%3E%3Ccircle cx='123' cy='46' r='1.5' fill='%23fff' fill-opacity='0.35'/%3E%3Ccircle cx='423' cy='289' r='0.8' fill='%23fff' fill-opacity='0.5'/%3E%3Ccircle cx='322' cy='298' r='0.8' fill='%23fff' fill-opacity='0.9'/%3E%3Ccircle cx='25' cy='113' r='0.8' fill='%23fff' fill-opacity='0.5'/%3E%3Ccircle cx='148' cy='214' r='1' fill='%23fff' fill-opacity='0.35'/%3E%3Ccircle cx='292' cy='157' r='1' fill='%23fff' fill-opacity='0.35'/%3E%3Ccircle cx='297' cy='292' r='1' fill='%23fff' fill-opacity='0.7'/%3E%3Ccircle cx='49' cy='280' r='0.8' fill='%23fff' fill-opacity='0.35'/%3E%3Ccircle cx='316' cy='105' r='1.5' fill='%23fff' fill-opacity='0.9'/%3E%3Ccircle cx='397' cy='160' r='1.5' fill='%23fff' fill-opacity='0.9'/%3E%3Ccircle cx='185' cy='153' r='1' fill='%23fff' fill-opacity='0.5'/%3E%3Ccircle cx='357' cy='124' r='0.8' fill='%23fff' fill-opacity='0.7'/%3E%3Ccircle cx='268' cy='253' r='1.2' fill='%23fff' fill-opacity='0.9'/%3E%3Ccircle cx='147' cy='37' r='0.8' fill='%23fff' fill-opacity='0.9'/%3E%3Ccircle cx='84' cy='175' r='1' fill='%23fff' fill-opacity='0.9'/%3E%3Ccircle cx='215' cy='20' r='0.8' fill='%23fff' fill-opacity='0.7'/%3E%3Ccircle cx='174' cy='179' r='1.5' fill='%23fff' fill-opacity='0.9'/%3E%3Ccircle cx='35' cy='47' r='1.2' fill='%23fff' fill-opacity='0.9'/%3E%3Ccircle cx='356' cy='33' r='0.8' fill='%23fff' fill-opacity='0.7'/%3E%3Ccircle cx='331' cy='295' r='1.5' fill='%23fff' fill-opacity='0.7'/%3E%3Ccircle cx='366' cy='197' r='1.2' fill='%23fff' fill-opacity='0.35'/%3E%3Ccircle cx='236' cy='181' r='1' fill='%23fff' fill-opacity='0.35'/%3E%3Ccircle cx='252' cy='30' r='1' fill='%23fff' fill-opacity='0.7'/%3E%3Ccircle cx='66' cy='126' r='1.5' fill='%23fff' fill-opacity='0.9'/%3E%3Ccircle cx='469' cy='254' r='0.8' fill='%23fff' fill-opacity='0.5'/%3E%3Ccircle cx='229' cy='205' r='1.2' fill='%23fff' fill-opacity='0.5'/%3E%3Ccircle cx='419' cy='220' r='1.2' fill='%23fff' fill-opacity='0.9'/%3E%3Ccircle cx='183' cy='194' r='1' fill='%23fff' fill-opacity='0.5'/%3E%3Ccircle cx='42' cy='90' r='1' fill='%23fff' fill-opacity='0.5'/%3E%3Ccircle cx='337' cy='119' r='0.8' fill='%23fff' fill-opacity='0.9'/%3E%3Ccircle cx='425' cy='93' r='1.2' fill='%23fff' fill-opacity='0.7'/%3E%3Ccircle cx='2' cy='74' r='1.5' fill='%23fff' fill-opacity='0.7'/%3E%3Ccircle cx='312' cy='289' r='1.2' fill='%23fff' fill-opacity='0.5'/%3E%3Ccircle cx='353' cy='263' r='0.8' fill='%23fff' fill-opacity='0.9'/%3E%3Cpath d='M60 44 Q60.96 49.04 66 50 Q60.96 50.96 60 56 Q59.04 50.96 54 50 Q59.04 49.04 60 44Z' fill='%23fff' fill-opacity='0.9'/%3E%3Cpath d='M210 116 Q210.64 119.36 214 120 Q210.64 120.64 210 124 Q209.36 120.64 206 120 Q209.36 119.36 210 116Z' fill='%23fff' fill-opacity='0.8'/%3E%3Cpath d='M330 35 Q330.8 39.2 335 40 Q330.8 40.8 330 45 Q329.2 40.8 325 40 Q329.2 39.2 330 35Z' fill='%23fff' fill-opacity='0.85'/%3E%3Cpath d='M420 193 Q421.12 198.88 427 200 Q421.12 201.12 420 207 Q418.88 201.12 413 200 Q418.88 198.88 420 193Z' fill='%23fff' fill-opacity='0.9'/%3E%3Cpath d='M140 236 Q140.64 239.36 144 240 Q140.64 240.64 140 244 Q139.36 240.64 136 240 Q139.36 239.36 140 236Z' fill='%23fff' fill-opacity='0.7'/%3E%3Cpath d='M280 256.5 Q280.56 259.44 283.5 260 Q280.56 260.56 280 263.5 Q279.44 260.56 276.5 260 Q279.44 259.44 280 256.5Z' fill='%23fff' fill-opacity='0.7'/%3E%3Cpath d='M450 77 Q450.48 79.52 453 80 Q450.48 80.48 450 83 Q449.52 80.48 447 80 Q449.52 79.52 450 77Z' fill='%23fff' fill-opacity='0.75'/%3E%3C/svg%3E") 0 0 / 480px 300px repeat}
        html.dark .hero{position:relative;overflow:hidden;border-bottom:none !important;
            background:
                url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='220' height='160' viewBox='0 0 220 160'%3E%3Cdefs%3E%3Cfilter id='g'%3E%3CfeGaussianBlur stdDeviation='6'/%3E%3C/filter%3E%3C/defs%3E%3Ccircle cx='150' cy='70' r='46' fill='%23ffe9a8' fill-opacity='.18' filter='url(%23g)'/%3E%3Cpath d='M150 32 A38 38 0 1 0 150 108 A44 44 0 0 1 150 32Z' fill='%23ffe7a0' fill-opacity='.95'/%3E%3Cpath d='M60 34 Q60.96 39.04 66 40 Q60.96 40.96 60 46 Q59.04 40.96 54 40 Q59.04 39.04 60 34Z' fill='%23fff' fill-opacity='0.9'/%3E%3Cpath d='M95 116 Q95.64 119.36 99 120 Q95.64 120.64 95 124 Q94.36 120.64 91 120 Q94.36 119.36 95 116Z' fill='%23fff' fill-opacity='0.8'/%3E%3C/svg%3E") right 4% top 18px / 220px 160px no-repeat,
                url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='1440' height='180' viewBox='0 0 1440 180' preserveAspectRatio='none'%3E%3Cdefs%3E%3Cfilter id='b' x='-20%25' y='-60%25' width='140%25' height='220%25'%3E%3CfeGaussianBlur stdDeviation='20'/%3E%3C/filter%3E%3C/defs%3E%3Cg filter='url(%23b)'%3E%3Cellipse cx='80' cy='82' rx='180' ry='40' fill='%23c9d8ff' fill-opacity='0.16'/%3E%3Cellipse cx='330' cy='92' rx='220' ry='44' fill='%23c9d8ff' fill-opacity='0.18'/%3E%3Cellipse cx='620' cy='80' rx='200' ry='40' fill='%23c9d8ff' fill-opacity='0.15'/%3E%3Cellipse cx='900' cy='94' rx='240' ry='46' fill='%23c9d8ff' fill-opacity='0.18'/%3E%3Cellipse cx='1180' cy='82' rx='200' ry='40' fill='%23c9d8ff' fill-opacity='0.16'/%3E%3Cellipse cx='1400' cy='90' rx='180' ry='44' fill='%23c9d8ff' fill-opacity='0.18'/%3E%3Cellipse cx='200' cy='108' rx='250' ry='30' fill='%23c9d8ff' fill-opacity='0.22'/%3E%3Cellipse cx='560' cy='112' rx='270' ry='32' fill='%23c9d8ff' fill-opacity='0.24'/%3E%3Cellipse cx='960' cy='110' rx='290' ry='30' fill='%23c9d8ff' fill-opacity='0.22'/%3E%3Cellipse cx='1320' cy='112' rx='250' ry='32' fill='%23c9d8ff' fill-opacity='0.24'/%3E%3C/g%3E%3C/svg%3E") center bottom / 100% 180px no-repeat,
                transparent !important}
        html.dark .hero > *{position:relative;z-index:1}
        html.dark .hero h1{color:#fff}
        html.dark .hero p,html.dark .hero .hero-lead{color:#d9e4ff}
        @media(max-width:820px){
            html.dark .hero{background:
                url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='220' height='160' viewBox='0 0 220 160'%3E%3Cdefs%3E%3Cfilter id='g'%3E%3CfeGaussianBlur stdDeviation='6'/%3E%3C/filter%3E%3C/defs%3E%3Ccircle cx='150' cy='70' r='46' fill='%23ffe9a8' fill-opacity='.18' filter='url(%23g)'/%3E%3Cpath d='M150 32 A38 38 0 1 0 150 108 A44 44 0 0 1 150 32Z' fill='%23ffe7a0' fill-opacity='.95'/%3E%3Cpath d='M60 34 Q60.96 39.04 66 40 Q60.96 40.96 60 46 Q59.04 40.96 54 40 Q59.04 39.04 60 34Z' fill='%23fff' fill-opacity='0.9'/%3E%3Cpath d='M95 116 Q95.64 119.36 99 120 Q95.64 120.64 95 124 Q94.36 120.64 91 120 Q94.36 119.36 95 116Z' fill='%23fff' fill-opacity='0.8'/%3E%3C/svg%3E") right -20px top 6px / 160px 116px no-repeat,
                url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='1440' height='180' viewBox='0 0 1440 180' preserveAspectRatio='none'%3E%3Cdefs%3E%3Cfilter id='b' x='-20%25' y='-60%25' width='140%25' height='220%25'%3E%3CfeGaussianBlur stdDeviation='20'/%3E%3C/filter%3E%3C/defs%3E%3Cg filter='url(%23b)'%3E%3Cellipse cx='80' cy='82' rx='180' ry='40' fill='%23c9d8ff' fill-opacity='0.16'/%3E%3Cellipse cx='330' cy='92' rx='220' ry='44' fill='%23c9d8ff' fill-opacity='0.18'/%3E%3Cellipse cx='620' cy='80' rx='200' ry='40' fill='%23c9d8ff' fill-opacity='0.15'/%3E%3Cellipse cx='900' cy='94' rx='240' ry='46' fill='%23c9d8ff' fill-opacity='0.18'/%3E%3Cellipse cx='1180' cy='82' rx='200' ry='40' fill='%23c9d8ff' fill-opacity='0.16'/%3E%3Cellipse cx='1400' cy='90' rx='180' ry='44' fill='%23c9d8ff' fill-opacity='0.18'/%3E%3Cellipse cx='200' cy='108' rx='250' ry='30' fill='%23c9d8ff' fill-opacity='0.22'/%3E%3Cellipse cx='560' cy='112' rx='270' ry='32' fill='%23c9d8ff' fill-opacity='0.24'/%3E%3Cellipse cx='960' cy='110' rx='290' ry='30' fill='%23c9d8ff' fill-opacity='0.22'/%3E%3Cellipse cx='1320' cy='112' rx='250' ry='32' fill='%23c9d8ff' fill-opacity='0.24'/%3E%3C/g%3E%3C/svg%3E") center bottom / 220% 150px no-repeat,
                transparent !important}
        }
        html.dark .header,
        html.dark .ham-menu,
        html.dark .drawer-head,
        html.dark .drawer-foot,
        html.dark .buy-sticky{background:#121b2a;border-color:var(--borde)}
        html.dark .footer{background:rgba(18,27,42,.85);border-color:var(--borde)}
        html.dark .pcard,
        html.dark .btn-carrito,
        html.dark .ham-btn,
        html.dark .item,
        html.dark .qtybox button,
        html.dark .pago-op,
        html.dark .sg-card,
        html.dark .sg-prod,
        html.dark .sg-panel,
        html.dark .sg-arrow,
        html.dark .faq-item,
        html.dark .gracias-card,
        html.dark .cat-chip,
        html.dark .pill-i,
        html.dark .buscador,
        html.dark .btn-linea,
        html.dark input,
        html.dark select,
        html.dark textarea{background:#16202f;color:var(--texto);border-color:var(--borde)}
        html.dark .trust,
        html.dark .infobar{background:#182338;border:1px solid var(--borde)}
        html.dark .warn{background:#2a1e1e;border-color:#5a3a36}
        html.dark .faq-garantia{background:#14261c;border-color:#2f5a3f}
        html.dark .envio-gratis-bar{background:linear-gradient(135deg,#14261c,#132339);border-color:var(--borde)}
        html.dark .egb-track{background:#233043}
        html.dark .buscador-x{background:#233043;color:var(--gris)}
        html.dark .sg-wrap{background:rgba(20,30,48,.78);border-color:var(--borde)}
        html.dark .sg-slide{background:linear-gradient(135deg,#16233a,#1e1838)}
        html.dark .sg-dots span{background:#33405a}
        html.dark .sg-none{background:#16202f;border-color:var(--borde)}
        html.dark .drawer{background:var(--fondo)}
        html.dark .conf-card,
        html.dark .resena-card,
        html.dark .trk-card,
        html.dark .gbtn-more{background:#16202f;color:var(--texto);border-color:var(--borde)}
        html.dark .trk-line{background:#233043}
        html.dark .trk-dot{background:#16202f;border-color:#233043;color:var(--gris)}
        html.dark .trk-estado{background:#182338;border-color:var(--borde)}
        html.dark .cat-cta{background:linear-gradient(135deg,#16273f,#1e1838);border-color:var(--borde)}
        html.dark .gracias-resumen{background:#182338}
    </style>
</head>
<body>
{{-- El primer tabulador de la página. Quien navega con teclado no tiene que
     pasar por todo el menú cada vez que cambia de pantalla. --}}
<a class="saltar" href="#contenido">Saltar al contenido</a>

{{-- 🎄 Navidad: del 1 de diciembre al 6 de enero (TEMPORADA_NAVIDAD=false lo apaga). --}}
@include('store._navidad')

<div x-data>
    {{-- Header --}}
    @php
        $catsConProductos = \App\Models\Product::where('active', true)->whereNotNull('categoria')->distinct()->pluck('categoria')->all();
        $menuCats = \App\Models\Product::categoriasTienda($catsConProductos);
    @endphp
    <header class="header" x-data="{ menu: false }">
        <div class="contenedor header-inner">
            <div style="display:flex;align-items:center;gap:10px">
                <button class="ham-btn" @click="menu = !menu" aria-label="Menú"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg></button>
                <a href="/" class="logo">
                    <span class="logo-badge" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M9 11h.01M15 11h.01M9.2 15.2a4 4 0 0 0 5.6 0"/></svg></span>
                    <span class="marca">Baby-<span>Confort</span><small>Bienestar para tu bebé</small></span>
                </a>
            </div>
            <div style="display:flex;align-items:center;gap:10px">
                <button class="theme-btn" onclick="bcToggleTheme()" aria-label="Cambiar modo día/noche" title="Modo día/noche">
                    <span class="th-moon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8Z"/></svg></span><span class="th-sun"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M6.3 17.7l-1.4 1.4M19.1 4.9l-1.4 1.4"/></svg></span>
                </button>
                <button class="btn-carrito" @click="$store.cart.abierto = true">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="8" cy="21" r="1"/><circle cx="19" cy="21" r="1"/><path d="M2.05 2.05h2l2.66 12.42a2 2 0 0 0 2 1.58h9.78a2 2 0 0 0 1.95-1.57l1.65-7.43H5.12"/></svg> Carrito
                    <span class="badge" x-show="$store.cart.cantidadTotal() > 0" x-text="$store.cart.cantidadTotal()"></span>
                </button>
            </div>
        </div>
        <div class="ham-menu" x-show="menu" x-transition @click.away="menu = false" style="display:none">
            <div class="contenedor">
                <a href="{{ route('store.index') }}">🏠 Todo el catálogo</a>
                @foreach($menuCats as $c)
                    <a href="{{ route('store.categoria', $c->slug) }}">{{ $c->icono }} {{ $c->nombre }}</a>
                @endforeach
                <a href="{{ route('store.rastreo.guia') }}">📦 Rastrea tu pedido</a>
            </div>
        </div>
    </header>

    <main id="contenido">
        @yield('content')
    </main>

    <footer class="footer">
        <div class="contenedor"><b>Baby-Confort</b> · Pedidos por WhatsApp · El Salvador 🇸🇻<br>Atención personalizada para coordinar tu entrega.
            <div class="footer-links">
                <a href="{{ route('store.rastreo.guia') }}">📦 Rastrea tu pedido</a>
                <a href="{{ route('store.nosotros') }}">Nosotros</a>
                <a href="{{ route('store.devoluciones') }}">Cambios y devoluciones</a>
                <a href="{{ route('store.privacidad') }}">Privacidad</a>
            </div>
        </div>
    </footer>

    {{-- Carrito / checkout (en todas las páginas) --}}
    <template x-if="$store.cart.abierto">
        <div class="overlay" @click="$store.cart.abierto = false">
            <aside class="drawer" @click.stop x-data="{ get c(){ return $store.cart } }">
                <div class="drawer-head">
                    <h3 x-text="c.paso === 'carrito' ? 'Tu carrito 🛒' : 'Tus datos 📝'"></h3>
                    <button class="cerrar" @click="c.cerrar()">×</button>
                </div>

                <template x-if="c.items.length === 0">
                    <div class="drawer-body"><div class="vacio"><div class="emoji">🍼</div><p>Tu carrito está vacío.</p>
                        <button class="btn btn-linea" @click="c.abierto=false">Ver productos</button></div></div>
                </template>

                <template x-if="c.items.length > 0 && c.paso === 'carrito'">
                    <div style="display:flex;flex-direction:column;flex:1;overflow:hidden">
                        <div class="drawer-body">
                            <template x-if="c.gratisDesde > 0">
                                <div class="envio-gratis-bar">
                                    <div class="egb-msg" x-show="c.faltaGratis() > 0">
                                        🚚 Te faltan <b x-text="c.money(c.faltaGratis())"></b> para <b>envío gratis</b>
                                    </div>
                                    <div class="egb-msg egb-ok" x-show="c.faltaGratis() === 0">
                                        🎉 ¡Felicidades! Tienes <b>envío gratis</b>
                                    </div>
                                    <div class="egb-track"><div class="egb-fill" :style="'width:'+c.progresoGratis()+'%'"></div></div>
                                </div>
                            </template>
                            <template x-for="i in c.items" :key="i.key">
                                <div class="item">
                                    <img :src="i.imagen" :alt="i.nombre">
                                    <div style="flex:1">
                                        <div class="nom" x-text="i.nombre"></div>
                                        <div class="meta">
                                            <span class="talla-badge" x-text="'TALLA ' + i.talla"></span>
                                            <span x-text="c.money(i.precio)"></span> c/u
                                            <template x-if="i.combo"><span> · combo <span x-text="i.combo.cantidad"></span>x<span x-text="c.money(i.combo.precio)"></span></span></template>
                                        </div>
                                        <div class="lineabajo">
                                            <div class="qtybox"><button @click="c.cambiar(i.key,-1)">−</button><span x-text="i.cantidad"></span><button @click="c.cambiar(i.key,1)">+</button></div>
                                            <b x-text="c.money(c.subtotal(i))"></b>
                                        </div>
                                        <button class="quitar" @click="c.quitar(i.key)">Quitar</button>
                                    </div>
                                </div>
                            </template>
                        </div>
                        <div class="drawer-foot">
                            <div style="display:flex;justify-content:space-between;font-size:14px;color:var(--gris);margin-bottom:4px"><span>Productos</span><span x-text="c.money(c.totalProductos())"></span></div>
                            <div style="display:flex;justify-content:space-between;font-size:14px;color:var(--gris);margin-bottom:8px"><span>Envío</span><span x-text="c.envioEfectivo() === 0 ? '¡Gratis! 🎉' : c.money(c.envioEfectivo())"></span></div>
                            <div class="cupon-box">
                                <template x-if="!c.cupon">
                                    <div class="cupon-row">
                                        <input class="cupon-input" x-model="c.cuponInput" placeholder="🎟️ ¿Tienes un cupón?" @keydown.enter.prevent="c.aplicarCupon()">
                                        <button class="cupon-btn" @click="c.aplicarCupon()" :disabled="c.cuponCargando"><span x-text="c.cuponCargando ? '…' : 'Aplicar'"></span></button>
                                    </div>
                                </template>
                                <template x-if="c.cupon">
                                    <div class="cupon-ok"><span>🎟️ <b x-text="c.cupon.codigo"></b> · −<span x-text="c.cupon.porcentaje"></span>%</span><button class="cupon-quitar" @click="c.quitarCupon()">Quitar</button></div>
                                </template>
                                <div class="cupon-error" x-show="c.cuponError" x-text="c.cuponError"></div>
                            </div>
                            <template x-if="c.cupon">
                                <div style="display:flex;justify-content:space-between;font-size:14px;color:var(--teal-osc);font-weight:700;margin-bottom:8px"><span>Descuento (<span x-text="c.cupon.porcentaje"></span>%)</span><span x-text="'− ' + c.money(c.descuento())"></span></div>
                            </template>
                            <div class="total-fila"><span>Total</span><b x-text="c.money(c.totalFinal())"></b></div>
                            <button class="btn btn-coral" @click="c.irADatos()">Continuar con el pedido →</button>
                            <button class="btn btn-linea" style="margin-top:8px" @click="c.abierto=false">← Seguir comprando</button>
                        </div>
                    </div>
                </template>

                <template x-if="c.items.length > 0 && c.paso === 'datos'">
                    <div style="display:flex;flex-direction:column;flex:1;overflow:hidden">
                        <div class="drawer-body"><div class="form-grid">
                            <div class="campo"><label>Nombre completo *</label><input x-model="c.cliente.customer_name" placeholder="Ej: Lupe de López"></div>
                            <div class="campo"><label>Teléfono / WhatsApp *</label><input x-model="c.cliente.phone" inputmode="tel" placeholder="Ej: 7777-7777"></div>
                            <div class="campo"><label>Municipio *</label><input x-model="c.cliente.municipio" placeholder="Ej: San Vicente, San Vicente"></div>
                            <div class="campo"><label>Dirección exacta *</label><textarea rows="3" x-model="c.cliente.address" placeholder="Colonia, calle, casa, referencia"></textarea></div>
                            <div class="campo"><label>Forma de pago</label><div class="pago-ops">
                                <template x-for="(label,k) in c.pagos" :key="k">
                                    <label class="pago-op" :class="c.cliente.payment===k?'sel':''"><input type="radio" name="pago" :value="k" x-model="c.cliente.payment"><span x-text="label"></span></label>
                                </template>
                            </div></div>
                            <template x-if="c.cliente.payment==='link'"><div class="aviso">Te enviaremos el link de pago por WhatsApp al confirmar. 💳</div></template>
                            <div class="campo"><label>Código de vendedor <span style="color:var(--gris);font-weight:400">(opcional)</span></label><input x-model="c.cliente.revendedor" placeholder="Si alguien te atendió, escribe su código" style="text-transform:uppercase"></div>
                            <template x-if="c.error"><div class="error" x-text="c.error"></div></template>
                        </div></div>
                        <div class="drawer-foot">
                            <div style="display:flex;justify-content:space-between;font-size:14px;color:var(--gris);margin-bottom:4px"><span>Productos</span><span x-text="c.money(c.totalProductos())"></span></div>
                            <div style="display:flex;justify-content:space-between;font-size:14px;color:var(--gris);margin-bottom:8px"><span>Envío</span><span x-text="c.envioEfectivo() === 0 ? '¡Gratis! 🎉' : c.money(c.envioEfectivo())"></span></div>
                            <template x-if="c.cupon">
                                <div style="display:flex;justify-content:space-between;font-size:14px;color:var(--teal-osc);font-weight:700;margin-bottom:8px"><span>Descuento <span x-text="c.cupon.codigo"></span> (<span x-text="c.cupon.porcentaje"></span>%)</span><span x-text="'− ' + c.money(c.descuento())"></span></div>
                            </template>
                            <div class="total-fila"><span>Total a pagar</span><b x-text="c.money(c.totalFinal())"></b></div>
                            <button class="btn btn-verde" @click="c.confirmar()" :disabled="c.enviando"><span x-text="c.enviando?'Enviando…':'Confirmar y enviar pedido ✅'"></span></button>
                            <button class="btn btn-linea" style="margin-top:8px" @click="c.paso='carrito'">← Volver al carrito</button>
                        </div>
                    </div>
                </template>
            </aside>
        </div>
    </template>

    <a class="wa-float" href="https://wa.me/{{ config('babyconfort.whatsapp') }}?text=Hola%2C%20tengo%20una%20duda%20sobre%20sus%20productos%20%F0%9F%91%B6" target="_blank" rel="noopener" aria-label="Escríbenos por WhatsApp">
        <span class="tip">¿Dudas? Escríbenos 💬</span>
        <svg viewBox="0 0 24 24"><path d="M12.04 2c-5.46 0-9.91 4.45-9.91 9.91 0 1.75.46 3.45 1.32 4.95L2 22l5.25-1.38c1.45.79 3.08 1.21 4.79 1.21h.01c5.46 0 9.91-4.45 9.91-9.91 0-2.65-1.03-5.14-2.9-7.01C17.18 3.03 14.69 2 12.04 2zm5.8 14.03c-.24.68-1.2 1.25-1.97 1.42-.53.11-1.22.2-3.56-.76-2.99-1.24-4.91-4.28-5.06-4.48-.15-.2-1.21-1.61-1.21-3.07 0-1.46.77-2.18 1.04-2.48.27-.3.59-.37.79-.37.2 0 .39 0 .56.01.18.01.42-.07.66.5.24.58.82 2 .89 2.14.07.15.12.32.02.52-.1.2-.15.32-.3.5-.15.18-.31.4-.44.53-.15.15-.3.31-.13.6.17.3.76 1.25 1.63 2.03 1.12 1 2.07 1.31 2.37 1.46.3.15.47.12.64-.07.17-.2.73-.85.93-1.14.2-.3.4-.25.66-.15.27.1 1.71.81 2 .96.3.15.5.22.57.35.07.12.07.72-.17 1.4z"/></svg>
    </a>
</div>

<script>
/* ===== Compartir productos por WhatsApp (disponible en toda la tienda) ===== */
function bcUrlConRev(url){
    try {
        const rev = new URLSearchParams(location.search).get('rev') || localStorage.getItem('bc_rev');
        if (rev) url += (url.includes('?') ? '&' : '?') + 'rev=' + encodeURIComponent(rev.toUpperCase());
    } catch(e) {}
    return url;
}

// Bloque de texto de UN producto (se usa solo y en la lista de varios)
// Los nombres del catálogo traen emojis (👶 📌) que chocan con los del mensaje
// y lo dejan cargado. Para compartir se manda el nombre limpio.
function bcNombreLimpio(nombre){
    return String(nombre || '')
        .replace(/[\u{1F000}-\u{1FAFF}\u{2600}-\u{27BF}\u{2B00}-\u{2BFF}\u{FE0F}\u{2190}-\u{21FF}]/gu, '')
        .replace(/\s{2,}/g, ' ')
        .replace(/^[\s\-–—·]+|[\s\-–—·]+$/g, '')
        .trim();
}

// Bloque corto: se usa cuando se mandan varios productos en una lista.
function bcBloqueProducto(d){
    let t = '*' + bcNombreLimpio(d.nombre) + '* — Talla ' + d.talla + '\n';
    t += '$' + Number(d.precio).toFixed(2);
    if (d.antes) t += ' (antes $' + Number(d.antes).toFixed(2) + ')';
    if (d.unidades) t += ' · ' + d.unidades + ' unidades';
    t += '\n';
    if (d.combo) t += 'Combo: ' + d.combo.cantidad + ' x $' + Number(d.combo.precio).toFixed(2) + '\n';
    t += bcUrlConRev(d.url);
    return t;
}

// Envía el mensaje. En teléfonos intenta adjuntar las FOTOS REALES de los productos
// (además copia el texto al portapapeles por si WhatsApp no lo pega como descripción).
// Si no se puede (computadora, o la foto no lo permite), comparte el texto con el link
// y WhatsApp muestra la foto del producto en la vista previa del link.
async function bcEnviar(t, imagenes){
    if (imagenes && imagenes.length && navigator.canShare) {
        try {
            const files = [];
            for (const u of imagenes.slice(0, 10)) {
                const res = await fetch(u);
                if (!res.ok) throw new Error('img');
                const blob = await res.blob();
                const ext = ((blob.type || '').split('/')[1] || 'jpg').replace('jpeg', 'jpg');
                files.push(new File([blob], 'baby-confort-' + (files.length + 1) + '.' + ext, { type: blob.type || 'image/jpeg' }));
            }
            if (files.length && navigator.canShare({ files: files })) {
                try { await navigator.clipboard.writeText(t); } catch(e) {}
                await navigator.share({ files: files, text: t, title: 'Baby-Confort' });
                return;
            }
        } catch(e) { /* foto bloqueada o red lenta: seguimos con el texto */ }
    }
    if (navigator.share) {
        try { await navigator.share({ text: t }); return; } catch(e) {}
    }
    const w = window.open('https://wa.me/?text=' + encodeURIComponent(t), '_blank');
    if (!w) location.href = 'https://wa.me/?text=' + encodeURIComponent(t);
}

// Compartir UN producto
function bcCompartir(d){
    bcEnviar('🍼 ' + bcBloqueProducto(d) + '\n🚚 Entrega a domicilio en todo El Salvador',
        d.imagen ? [d.imagen] : []);
}

// Texto de UN producto (nombre, talla, precio y enlace)
// Mensaje de UN producto: cada dato en su renglón, el enlace solo al final.
// Así WhatsApp no lo apelmaza y el cliente lee de un vistazo qué le mandan.
function bcTextoProducto(d){
    let t = '*' + bcNombreLimpio(d.nombre) + '*\n\n';

    if (d.talla)    t += '*Talla:* ' + d.talla + '\n';
    if (d.unidades) t += '*Contiene:* ' + d.unidades + ' unidades\n';

    t += '*Precio:* $' + Number(d.precio).toFixed(2);
    if (d.antes) t += '  ~$' + Number(d.antes).toFixed(2) + '~';
    t += '\n';

    if (d.combo) {
        t += '*Oferta:* ' + d.combo.cantidad + ' por $' + Number(d.combo.precio).toFixed(2) + '\n';
    }

    t += '\n*Miralo aquí:*\n' + bcUrlConRev(d.url) + '\n\n';
    t += '🚚 Entrega a domicilio en todo El Salvador';

    return t;
}

// Copia el texto al portapapeles y avisa en el botón (sin abrir WhatsApp).
async function bcCopiarTexto(texto, boton){
    try {
        await navigator.clipboard.writeText(texto);
    } catch(e) {
        const ta = document.createElement('textarea');
        ta.value = texto;
        ta.style.cssText = 'position:fixed;top:-1000px';
        document.body.appendChild(ta); ta.select();
        try { document.execCommand('copy'); } catch(err) {}
        ta.remove();
    }
    if (boton) {
        const antes = boton.innerHTML;
        boton.innerHTML = '✅ ¡Copiado! Ya podés pegarlo';
        boton.disabled = true;
        setTimeout(function(){ boton.innerHTML = antes; boton.disabled = false; }, 1800);
    }
}

// Convierte una imagen (jpg/webp) a PNG, que es lo único que acepta el portapapeles.
async function bcImagenPng(url){
    const resp = await fetch(url, { mode: 'cors' });
    const blob = await resp.blob();
    if (blob.type === 'image/png') return blob;

    const bitmap = await createImageBitmap(blob);
    const c = document.createElement('canvas');
    c.width = bitmap.width; c.height = bitmap.height;
    c.getContext('2d').drawImage(bitmap, 0, 0);
    return await new Promise(function(res){ c.toBlob(res, 'image/png'); });
}

// Copiar la info de UN producto (para pegarla en un chat ya abierto).
// Intenta copiar FOTO + TEXTO juntos; si el navegador no deja, copia solo el texto.
async function bcCopiarProducto(d, boton){
    const texto = '🍼 ' + bcBloqueProducto(d) + '\n🚚 Entrega a domicilio en todo El Salvador';

    if (d.imagen && window.ClipboardItem && navigator.clipboard && navigator.clipboard.write) {
        const original = boton ? boton.innerHTML : null;
        if (boton) { boton.innerHTML = '⏳ Preparando la foto…'; boton.disabled = true; }
        try {
            const png = await bcImagenPng(d.imagen);
            await navigator.clipboard.write([ new ClipboardItem({
                'image/png':  png,
                'text/plain': new Blob([texto], { type: 'text/plain' }),
            }) ]);
            if (boton) {
                boton.innerHTML = '✅ ¡Foto y texto copiados!';
                setTimeout(function(){ boton.innerHTML = original; boton.disabled = false; }, 2000);
            }
            return;
        } catch(e) {
            if (boton) { boton.innerHTML = original; boton.disabled = false; }
        }
    }

    bcCopiarTexto(texto, boton);
}

// Copiar la info de VARIOS productos
function bcCopiarVarios(items, boton){
    if (!items.length) return;
    bcCopiarTexto(bcTextoVarios(items), boton);
}

// Copia SOLO la imagen (sin texto). Así WhatsApp Web no se queda solo con el texto.
async function bcCopiarSoloImagen(url, boton){
    if (!url) return;
    const antes = boton ? boton.innerHTML : null;
    if (boton) { boton.innerHTML = '⏳ Preparando…'; boton.disabled = true; }
    try {
        const png = await bcImagenPng(url);
        await navigator.clipboard.write([ new ClipboardItem({ 'image/png': png }) ]);
        if (boton) {
            boton.innerHTML = '✅ Imagen copiada';
            setTimeout(function(){ boton.innerHTML = antes; boton.disabled = false; }, 2000);
        }
    } catch(e) {
        if (boton) {
            boton.innerHTML = '✕ No se pudo copiar';
            setTimeout(function(){ boton.innerHTML = antes; boton.disabled = false; }, 2200);
        }
    }
}

/**
 * Arma una imagen con los datos escritos abajo (tipo, talla, unidades y precio),
 * para poder mandar varias de golpe sin escribir nada en el chat.
 * Devuelve un blob JPG.
 */
async function bcImagenConDatos(urlFoto, datos){
    const img = new Image();
    img.crossOrigin = 'anonymous';
    await new Promise(function(ok, mal){
        img.onload = ok; img.onerror = mal; img.src = urlFoto;
    });

    // Lienzo cuadrado con la foto arriba y una franja blanca abajo.
    const L = 1000;                      // ancho final
    const franja = Math.round(L * 0.26); // alto de la franja
    const c = document.createElement('canvas');
    c.width = L; c.height = L + franja;
    const x = c.getContext('2d');

    // Fondo blanco (por si la foto tiene transparencias)
    x.fillStyle = '#ffffff';
    x.fillRect(0, 0, c.width, c.height);

    // Foto centrada, sin deformar
    const escala = Math.min(L / img.width, L / img.height);
    const an = img.width * escala, al = img.height * escala;
    x.drawImage(img, (L - an) / 2, (L - al) / 2, an, al);

    // Línea que separa la foto de la franja
    x.fillStyle = '#e2e8ee';
    x.fillRect(0, L, L, 3);

    const centro = L / 2;
    let y = L + Math.round(franja * 0.30);

    // 1) Tipo de producto y talla
    x.fillStyle = '#2b3a4a';
    x.font = 'bold 54px system-ui, Segoe UI, Arial';
    x.textAlign = 'center';
    let titulo = datos.tipo || '';
    if (datos.talla) titulo += (titulo ? '  ·  ' : '') + 'Talla ' + datos.talla;
    x.fillText(bcCortar(x, titulo, L - 60), centro, y);

    // 2) Unidades
    y += Math.round(franja * 0.26);
    if (datos.unidades) {
        x.fillStyle = '#6b7c8c';
        x.font = '40px system-ui, Segoe UI, Arial';
        x.fillText(datos.unidades + ' unidades', centro, y);
    }

    // 3) Precio
    y += Math.round(franja * 0.30);
    x.fillStyle = '#2f7fbf';
    x.font = 'bold 66px system-ui, Segoe UI, Arial';
    x.fillText('$' + Number(datos.precio || 0).toFixed(2), centro, y);

    return await new Promise(function(res){ c.toBlob(res, 'image/jpeg', 0.92); });
}

// Recorta el texto si no cabe a lo ancho
function bcCortar(ctx, texto, ancho){
    let t = texto;
    while (t.length > 4 && ctx.measureText(t).width > ancho) t = t.slice(0, -2);
    return t === texto ? t : t + '…';
}

/**
 * Manda TODAS las tallas de un solo golpe, cada imagen ya con sus datos escritos.
 * Usa el "compartir" del sistema: se elige WhatsApp y van todas juntas, sin carpetas.
 * Si el equipo no lo soporta, se bajan los archivos como respaldo.
 */
async function bcCompartirTallas(nombreProducto, tallas, fotoPorDefecto, boton){
    const antes = boton ? boton.innerHTML : null;
    const archivos = [];

    for (let i = 0; i < tallas.length; i++) {
        const t = tallas[i];
        if (boton) boton.innerHTML = '⏳ Armando ' + (i + 1) + ' de ' + tallas.length + '…';
        try {
            const blob = await bcImagenConDatos(t.imagen || fotoPorDefecto, {
                tipo: nombreProducto, talla: t.size, unidades: t.unidades, precio: t.price,
            });
            const nombre = (nombreProducto + ' ' + t.size).replace(/[^\w\sáéíóúñÁÉÍÓÚÑ-]/gi, '').trim() + '.jpg';
            archivos.push(new File([blob], nombre, { type: 'image/jpeg' }));
        } catch(e) { /* si una falla, seguimos */ }
    }

    if (!archivos.length) {
        if (boton) { boton.innerHTML = '✕ No se pudieron armar'; setTimeout(function(){ boton.innerHTML = antes; }, 2500); }
        return;
    }

    // 1) Compartir del sistema (elegís WhatsApp y van todas juntas)
    try {
        if (navigator.canShare && navigator.canShare({ files: archivos })) {
            if (boton) boton.innerHTML = '📤 Elegí WhatsApp…';
            await navigator.share({ files: archivos, title: nombreProducto });
            if (boton) { boton.innerHTML = '✅ Enviadas'; setTimeout(function(){ boton.innerHTML = antes; }, 2500); }
            return;
        }
    } catch(e) {
        // si se cancela el diálogo, no se hace nada más
        if (e && e.name === 'AbortError') { if (boton) boton.innerHTML = antes; return; }
    }

    // 2) Respaldo: se bajan (quedan en la barra de descargas para arrastrarlas)
    if (boton) boton.innerHTML = '⬇️ Bajando…';
    for (const f of archivos) {
        const a = document.createElement('a');
        a.href = URL.createObjectURL(f);
        a.download = f.name;
        document.body.appendChild(a); a.click(); a.remove();
        setTimeout(function(){ URL.revokeObjectURL(a.href); }, 120000);
        await new Promise(function(r){ setTimeout(r, 900); });
    }
    if (boton) {
        boton.innerHTML = '✅ ' + archivos.length + ' listas abajo ⬇️';
        setTimeout(function(){ boton.innerHTML = antes; }, 3200);
    }
}

/**
 * Baja varios productos (cada uno con su propio nombre, talla, unidades y precio
 * escritos en la imagen). Sirve para mandar de golpe todo lo que hay en una talla.
 */
async function bcDescargarConDatos(items, boton){
    const antes = boton ? boton.innerHTML : null;
    let hechas = 0;

    for (let i = 0; i < items.length; i++) {
        const t = items[i];
        if (boton) boton.innerHTML = '⏳ Armando ' + (i + 1) + ' de ' + items.length + '…';

        try {
            const blob = await bcImagenConDatos(t.imagen, {
                tipo: t.nombre, talla: t.size, unidades: t.unidades, precio: t.price,
            });

            const a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            a.download = ((t.nombre || 'producto') + ' ' + (t.size || ''))
                .replace(/[^\w\sáéíóúñÁÉÍÓÚÑ-]/gi, '').trim() + '.jpg';
            document.body.appendChild(a); a.click(); a.remove();
            setTimeout(function(){ URL.revokeObjectURL(a.href); }, 120000);
            hechas++;
            await new Promise(function(r){ setTimeout(r, 900); });
        } catch(e) { /* si una falla, seguimos con las demás */ }
    }

    if (boton) {
        boton.innerHTML = hechas
            ? '✅ ' + hechas + ' listas (abajo ⬇️)'
            : '✕ No se pudieron armar';
        setTimeout(function(){ boton.innerHTML = antes; }, 3000);
    }
}

// Baja al equipo TODAS las tallas, cada una con sus datos escritos en la imagen.
async function bcDescargarTallas(nombreProducto, tallas, fotoPorDefecto, boton){
    const antes = boton ? boton.innerHTML : null;
    let hechas = 0;

    for (let i = 0; i < tallas.length; i++) {
        const t = tallas[i];
        if (boton) boton.innerHTML = '⏳ Armando ' + (i + 1) + ' de ' + tallas.length + '…';

        try {
            const blob = await bcImagenConDatos(t.imagen || fotoPorDefecto, {
                tipo:     nombreProducto,
                talla:    t.size,
                unidades: t.unidades,
                precio:   t.price,
            });

            const a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            a.download = (nombreProducto + ' ' + t.size).replace(/[^\w\sáéíóúñÁÉÍÓÚÑ-]/gi, '').trim() + '.jpg';
            document.body.appendChild(a); a.click(); a.remove();
            setTimeout(function(){ URL.revokeObjectURL(a.href); }, 120000);
            hechas++;
            await new Promise(function(r){ setTimeout(r, 900); }); // el navegador respira
        } catch(e) { /* si una foto falla, seguimos con las demás */ }
    }

    if (boton) {
        boton.innerHTML = hechas ? '✅ ' + hechas + ' imágenes listas' : '✕ No se pudieron armar';
        setTimeout(function(){ boton.innerHTML = antes; }, 2600);
    }
}

// Descarga la imagen al equipo, para arrastrarla al chat.
async function bcDescargarImagen(url, nombre){
    if (!url) return;
    try {
        const resp = await fetch(url, { mode: 'cors' });
        const blob = await resp.blob();
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = (nombre || 'producto').replace(/[^\w\sáéíóúñ-]/gi, '').trim().slice(0, 60) + '.jpg';
        document.body.appendChild(a); a.click(); a.remove();
        setTimeout(function(){ URL.revokeObjectURL(a.href); }, 120000);
    } catch(e) {
        window.open(url, '_blank');
    }
}

// Texto completo de VARIOS productos (lista numerada con todos los detalles)
function bcTextoVarios(items){
    let t = '🍼 ¡Mira estos productos de Baby-Confort!\n\n';
    items.forEach(function(d, i){
        t += (i + 1) + ') ' + bcBloqueProducto(d) + '\n\n';
    });
    t += '🚚 Entrega a domicilio en todo El Salvador. ¡Pide el tuyo!';
    return t;
}

// Copia TODOS los productos que hay en una talla (S, M, L, XL, XXL, XXXL).
// No es "todas las tallas de este producto": es "todos los productos de esta talla".
// Los precios los pide en vivo a la tienda, así nunca copia un precio viejo.
async function bcCopiarTalla(talla, boton){
    if (!talla) return;
    const antes = boton ? boton.innerHTML : null;
    if (boton) { boton.innerHTML = '⏳ Buscando…'; boton.disabled = true; }

    // "S/M" o "M - L" puede pertenecer a varios grupos: probamos cada pedazo.
    const partes = String(talla).toUpperCase().split(/[\/\s\-]+/).filter(Boolean);

    try {
        const r = await fetch('/mensajes.json', { cache: 'no-store' });
        const d = await r.json();
        let item = null;
        for (const p of partes) {
            item = (d.tallas || []).find(function(x){ return String(x.talla).toUpperCase() === p; });
            if (item) break;
        }
        if (boton) { boton.innerHTML = antes; boton.disabled = false; }
        if (!item) {
            if (boton) { boton.innerHTML = '✕ No hay productos en esa talla'; setTimeout(function(){ boton.innerHTML = antes; }, 2200); }
            return;
        }
        // Le pega el código de revendedora a cada enlace, si viene con uno.
        const texto = item.texto.replace(/https?:\/\/\S+/g, function(u){ return bcUrlConRev(u); });
        await bcCopiarTexto(texto, boton);
    } catch(e) {
        if (boton) { boton.innerHTML = '✕ Sin conexión'; boton.disabled = false; setTimeout(function(){ boton.innerHTML = antes; }, 2200); }
    }
}

// Compartir VARIOS productos en un solo mensaje
function bcCompartirVarios(items){
    if (!items.length) return;
    bcEnviar(bcTextoVarios(items), items.map(function(d){ return d.imagen; }).filter(Boolean));
}

function bcToggleTheme(){
    var h = document.documentElement;
    h.classList.toggle('dark');
    try { localStorage.setItem('bc_theme', h.classList.contains('dark') ? 'dark' : 'light'); } catch(e){}
}
</script>
<script>
document.addEventListener('alpine:init', () => {
    Alpine.store('cart', {
        items: JSON.parse(localStorage.getItem('bc_cart') || '[]'),
        envio: (window.BC_ENVIO ?? 2.5),
        gratisDesde: (window.BC_ENVIO_GRATIS ?? 0),
        abierto: false, paso: 'carrito', enviando: false, error: '',
        cupon: JSON.parse(localStorage.getItem('bc_cupon') || 'null'), cuponInput: '', cuponError: '', cuponCargando: false,
        pagos: { transferencia:'Transferencia bancaria', efectivo:'Efectivo (contra entrega)', link:'Link de pago' },
        // Si el cliente llegó por un link con ?rev=CODIGO (compartido por una vendedora),
        // el código se guarda y se rellena solo en el checkout para registrar su comisión.
        cliente: { customer_name:'', phone:'', municipio:'', address:'', payment:'transferencia',
            revendedor: (function(){ try {
                const r = new URLSearchParams(location.search).get('rev');
                if (r) localStorage.setItem('bc_rev', r.toUpperCase());
                return localStorage.getItem('bc_rev') || '';
            } catch(e) { return ''; } })() },

        save(){ localStorage.setItem('bc_cart', JSON.stringify(this.items)); },
        money(n){ return '$' + Number(n||0).toFixed(2); },

        agregar(item){ // {id, talla, cantidad, nombre, imagen, precio, combo}
            const key = item.id + '|' + item.talla;
            const ex = this.items.find(i => i.key === key);
            if (ex) ex.cantidad += item.cantidad;
            else this.items.push({ ...item, key });
            this.save(); this.abierto = true; this.paso = 'carrito';
            if (window.fbq) fbq('track','AddToCart',{content_type:'product',content_ids:[String(item.id)],content_name:item.nombre,value:Number((item.precio*Math.max(1,item.cantidad)).toFixed(2)),currency:'USD'});
        },
        cambiar(key,d){ const i=this.items.find(x=>x.key===key); if(!i)return; i.cantidad+=d; if(i.cantidad<=0)this.quitar(key); else this.save(); },
        quitar(key){ this.items=this.items.filter(i=>i.key!==key); this.save(); },
        subtotal(i){ if(i.combo && i.combo.cantidad>0){ const g=Math.floor(i.cantidad/i.combo.cantidad), r=i.cantidad%i.combo.cantidad; return g*i.combo.precio + r*i.precio; } return i.cantidad*i.precio; },
        totalProductos(){ return this.items.reduce((s,i)=>s+this.subtotal(i),0); },
        envioEfectivo(){ const g=Number(this.gratisDesde||0); if(g>0 && this.totalProductos()>=g) return 0; return Number(this.envio||0); },
        faltaGratis(){ const g=Number(this.gratisDesde||0); if(g<=0) return 0; return Math.max(0, g - this.totalProductos()); },
        progresoGratis(){ const g=Number(this.gratisDesde||0); if(g<=0) return 0; return Math.min(100, (this.totalProductos()/g)*100); },
        descuento(){ if(!this.cupon) return 0; return this.totalProductos() * (Number(this.cupon.porcentaje||0)/100); },
        async aplicarCupon(){
            this.cuponError='';
            const code=(this.cuponInput||'').trim();
            if(!code){ this.cuponError='Escribe un código.'; return; }
            this.cuponCargando=true;
            try{
                const res=await fetch('/cupon/validar?codigo='+encodeURIComponent(code),{headers:{'Accept':'application/json'}});
                const data=await res.json();
                if(!data.ok){ this.cupon=null; this.cuponError=data.error||'Cupón no válido.'; this.cuponCargando=false; return; }
                this.cupon={codigo:data.codigo, porcentaje:data.porcentaje};
                this.cuponInput=data.codigo; this.cuponCargando=false;
                try{ localStorage.setItem('bc_cupon', JSON.stringify(this.cupon)); }catch(e){}
            }catch(e){ this.cuponError='No se pudo validar. Revisa tu conexión.'; this.cuponCargando=false; }
        },
        quitarCupon(){ this.cupon=null; this.cuponInput=''; this.cuponError=''; try{ localStorage.removeItem('bc_cupon'); }catch(e){} },
        irADatos(){
            if (window.fbq) fbq('track','InitiateCheckout',{value:Number(this.totalFinal().toFixed(2)),currency:'USD',num_items:this.cantidadTotal(),content_ids:this.items.map(i=>String(i.id))});
            this.paso='datos';
        },
        totalFinal(){ return Math.max(0, this.totalProductos() - this.descuento()) + this.envioEfectivo(); },
        cantidadTotal(){ return this.items.reduce((s,i)=>s+i.cantidad,0); },
        cerrar(){ this.abierto=false; this.paso='carrito'; this.error=''; },

        async confirmar(){
            this.error='';
            const c=this.cliente;
            if(!c.customer_name.trim()||!c.phone.trim()||!c.municipio.trim()||!c.address.trim()){ this.error='Completa todos los campos obligatorios (*).'; return; }
            if((c.phone.match(/\d/g)||[]).length < 8){ this.error='Revisa tu teléfono: debe tener al menos 8 dígitos para poder contactarte.'; return; }
            this.enviando=true;
            try{
                const token=document.querySelector('meta[name="csrf-token"]').content;
                const res=await fetch('/pedido',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-TOKEN':token,'Accept':'application/json'},
                    body:JSON.stringify({...c, cupon:(this.cupon?this.cupon.codigo:null), items:this.items.map(i=>({product_id:i.id,size:i.talla,cantidad:i.cantidad}))})});
                const data=await res.json();
                if(!res.ok||!data.ok){ this.error=data.error||'Ocurrió un error.'; this.enviando=false; return; }
                if(window.fbq){ fbq('track','Purchase',{value:Number(this.totalFinal().toFixed(2)),currency:'USD',num_items:this.cantidadTotal(),content_type:'product',content_ids:this.items.map(i=>String(i.id))}); }
                this.items=[]; this.save(); this.enviando=false;
                this.cupon=null; this.cuponInput=''; try{ localStorage.removeItem('bc_cupon'); }catch(e){}
                window.location.href = '/gracias/' + data.folio;
            }catch(e){ this.error='No se pudo enviar. Revisa tu conexión.'; this.enviando=false; }
        },
    });
});
</script>
</body>
</html>
