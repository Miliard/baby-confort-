{{--
    🎄 Toque de Navidad para la tienda.

    Se ve solo del 1 de diciembre al 6 de enero (hora de El Salvador). Para
    apagarlo antes: TEMPORADA_NAVIDAD=false en Railway. Para verlo fuera de
    fecha (probar): TEMPORADA_NAVIDAD=true.

    Lo que pone: una cinta arriba con el saludo, una guirnalda de luces bajo
    el encabezado, un gorrito en el logo, nieve que cae suave (poca, y nada si
    el teléfono pide "reducir movimiento") y un tono navideño en la portada.
    No cambia precios, botones ni textos de compra.
--}}
@php
    $navForzado = env('TEMPORADA_NAVIDAD');
    $navHoy = now('America/El_Salvador');
    $navEnFecha = ($navHoy->month === 12) || ($navHoy->month === 1 && $navHoy->day <= 6);
    $navActiva = $navForzado === null || $navForzado === ''
        ? $navEnFecha
        : filter_var($navForzado, FILTER_VALIDATE_BOOLEAN);
@endphp
@if($navActiva)
<style>
    /* Cinta de arriba */
    .nav-cinta{position:relative;z-index:51;background:linear-gradient(90deg,#b91c1c,#dc2626 40%,#15803d 60%,#166534);color:#fff;
        text-align:center;font-weight:700;font-size:13.5px;padding:7px 12px;letter-spacing:.01em}
    .nav-cinta span{display:inline-block;animation:navBrillo 3s ease-in-out infinite}
    @keyframes navBrillo{0%,100%{opacity:1}50%{opacity:.82}}

    /* Guirnalda de luces bajo el encabezado */
    .header{position:sticky}
    .header::after{content:"";position:absolute;left:0;right:0;bottom:-7px;height:10px;pointer-events:none;
        background:
          radial-gradient(circle at 10px 4px,#ef4444 3px,transparent 4px) 0 0/80px 10px repeat-x,
          radial-gradient(circle at 30px 4px,#facc15 3px,transparent 4px) 0 0/80px 10px repeat-x,
          radial-gradient(circle at 50px 4px,#22c55e 3px,transparent 4px) 0 0/80px 10px repeat-x,
          radial-gradient(circle at 70px 4px,#3b82f6 3px,transparent 4px) 0 0/80px 10px repeat-x;
        animation:navLuces 1.6s steps(2) infinite}
    @keyframes navLuces{50%{filter:brightness(1.6) saturate(1.3)}}

    /* Gorrito en el logo */
    .logo-badge{position:relative;overflow:visible}
    .nav-gorro{position:absolute;top:-15px;left:-9px;width:34px;height:26px;transform:rotate(-18deg);pointer-events:none}

    /* Portada con tono navideño */
    .hero{background:
        radial-gradient(circle at 12% 20%,rgba(220,38,38,.10),transparent 40%),
        radial-gradient(circle at 88% 30%,rgba(21,128,61,.10),transparent 40%),
        linear-gradient(135deg,var(--azul-claro),#fff) !important}
    .nav-saludo{display:inline-flex;align-items:center;gap:6px;margin:0 0 10px;padding:5px 12px;border-radius:999px;
        background:#fef2f2;color:#b91c1c;font-weight:700;font-size:13px;border:1px solid #fecaca}
    html.dark .nav-saludo{background:rgba(220,38,38,.15);color:#fca5a5;border-color:rgba(248,113,113,.35)}

    /* Nieve */
    .nav-nieve{position:fixed;inset:0;pointer-events:none;z-index:40;overflow:hidden}
    .nav-copo{position:absolute;top:-12px;color:#fff;text-shadow:0 0 3px rgba(21,88,176,.55);user-select:none;
        animation-name:navCae;animation-timing-function:linear;animation-iteration-count:infinite}
    @keyframes navCae{to{transform:translate3d(var(--dx,20px),105vh,0) rotate(220deg)}}
    @media (prefers-reduced-motion: reduce){
        .nav-nieve{display:none}
        .nav-cinta span,.header::after{animation:none}
    }

    .footer .nav-pie{display:block;margin-top:6px;font-weight:700}
</style>

<div class="nav-cinta" role="note"><span>🎄 ¡Felices fiestas de parte de Baby-Confort! · Entregas a todo El Salvador 🎁</span></div>

<div class="nav-nieve" aria-hidden="true"></div>

<script>
    (function () {
        var quieto = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
        function poner() {
            // El gorrito sobre el logo.
            var b = document.querySelector('.logo-badge');
            if (b && !b.querySelector('.nav-gorro')) {
                b.insertAdjacentHTML('afterbegin',
                    '<svg class="nav-gorro" viewBox="0 0 34 26" aria-hidden="true">' +
                    '<path d="M3 21 C6 9, 15 2, 27 5 C24 9, 25 14, 29 17 L31 21 Z" fill="#dc2626"/>' +
                    '<rect x="1" y="19" width="30" height="6" rx="3" fill="#fff"/>' +
                    '<circle cx="30" cy="17" r="3.4" fill="#fff"/></svg>');
            }
            // Un saludo arriba del título de la portada.
            var h = document.querySelector('.hero h1');
            if (h && !document.querySelector('.nav-saludo')) {
                h.insertAdjacentHTML('beforebegin', '<div class="nav-saludo">🎅 Temporada navideña</div>');
            }
            var f = document.querySelector('.footer .contenedor');
            if (f && !f.querySelector('.nav-pie')) f.insertAdjacentHTML('beforeend', '<span class="nav-pie">🎄 ¡Feliz Navidad y próspero Año Nuevo! ✨</span>');

            // La nieve: poca (18 en teléfono, 32 en computadora).
            var n = document.querySelector('.nav-nieve');
            if (quieto || !n || n.childElementCount) return;
            var cuantos = window.innerWidth < 700 ? 18 : 32, copos = ['❄', '❅', '❆', '•'];
            for (var i = 0; i < cuantos; i++) {
                var c = document.createElement('span');
                c.className = 'nav-copo';
                c.textContent = copos[i % copos.length];
                c.style.left = (Math.random() * 100) + 'vw';
                c.style.fontSize = (8 + Math.random() * 12) + 'px';
                c.style.opacity = (0.45 + Math.random() * 0.5).toFixed(2);
                c.style.animationDuration = (9 + Math.random() * 10) + 's';
                c.style.animationDelay = (-Math.random() * 18) + 's';
                c.style.setProperty('--dx', (Math.random() * 80 - 40) + 'px');
                n.appendChild(c);
            }
        }
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', poner); else poner();
    })();
</script>
@endif
