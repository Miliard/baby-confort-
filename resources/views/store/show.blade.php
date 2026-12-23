@extends('layouts.store')
@section('title', $product->name . ' | Baby-Confort El Salvador')
@section('meta_desc', \Illuminate\Support\Str::limit(strip_tags($product->description ?? ($product->name . ' Aiwibi en El Salvador. Pide por WhatsApp.')), 155))
@section('og_title', $product->name . ' — Baby-Confort')
@section('og_desc', \Illuminate\Support\Str::limit(strip_tags($product->description ?? ''), 200))
@php
    // La vista previa de WhatsApp/Facebook SIEMPRE sale de nuestro dominio.
    // Si el link trae ?t=talla, se usa la foto de ESA talla.
    $tShare   = request('t');
    $ogImgAbs = $tShare
        ? route('store.og', ['product' => $product, 'talla' => $tShare])
        : route('store.og', ['product' => $product]);
    // og:url conserva la talla: si no, WhatsApp guarda una sola vista previa
    // para todas las tallas y siempre muestra la misma foto.
    $ogUrlAbs = route('store.show', $product) . ($tShare ? '?t=' . urlencode($tShare) : '');
@endphp
@section('og_image_abs', $ogImgAbs)
@section('og_url', $ogUrlAbs)
@section('og_image_type', 'image/jpeg')
{{-- Las fotos de producto son cuadradas, no de 1200x630: mejor no declarar medidas. --}}
@section('og_sin_medidas', '1')

@section('content')
@php
    $seoImg = $product->imageUrl();
    $seoImgAbs = $seoImg ? (\Illuminate\Support\Str::startsWith($seoImg, 'http') ? $seoImg : url($seoImg)) : url('/og-image.png');
    $hayStock  = $product->sizes->contains(fn ($s) => (int) $s->quantity > 0);
    $precioMin = (float) ($product->sizes->min('price') ?? 0);
    $precioMax = (float) ($product->sizes->max('price') ?? 0);
    $ldProducto = [
        '@context'    => 'https://schema.org',
        '@type'       => 'Product',
        'name'        => $product->name,
        'image'       => $seoImgAbs,
        'description' => \Illuminate\Support\Str::limit(strip_tags($product->description ?? ''), 300),
        'brand'       => ['@type' => 'Brand', 'name' => $product->brand ?: 'Aiwibi'],
        'offers'      => [
            '@type'         => 'AggregateOffer',
            'priceCurrency' => 'USD',
            'lowPrice'      => number_format($precioMin, 2, '.', ''),
            'highPrice'     => number_format($precioMax, 2, '.', ''),
            'offerCount'    => $product->sizes->count(),
            'availability'  => $hayStock ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
            'url'           => url()->current(),
        ],
    ];
    // Migas de pan para Google (Inicio → Categoría → Producto)
    $migas = [['@type' => 'ListItem', 'position' => 1, 'name' => 'Inicio', 'item' => url('/')]];
    if ($product->categoria) {
        $migas[] = ['@type' => 'ListItem', 'position' => 2, 'name' => \App\Models\Product::categoriaLabel($product->categoria), 'item' => route('store.categoria', $product->categoria)];
    }
    $migas[] = ['@type' => 'ListItem', 'position' => count($migas) + 1, 'name' => $product->name, 'item' => url()->current()];
    $ldMigas = ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $migas];
@endphp
<script type="application/ld+json">{!! json_encode($ldProducto, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
<script type="application/ld+json">{!! json_encode($ldMigas, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
@php
    $fotos = collect($product->galleryUrls())
        ->merge($product->sizes->map(fn ($s) => $s->imageUrl())->filter())
        ->unique()->values()->all();
    $sizesJs = $product->sizes->map(fn ($s) => [
        'size'     => $s->size,
        'weight'   => $s->weight,
        'unidades' => $s->unidades ? (int) $s->unidades : null,
        'details'  => $s->details,
        'imagen'   => $s->imageUrl(),
        'price'    => (float) $s->price,
        'antes'    => $s->price_before ? (float) $s->price_before : null,
        'quantity' => (int) $s->quantity,
        'combo'    => $s->combo_qty ? ['cantidad' => (int) $s->combo_qty, 'precio' => (float) $s->combo_price] : null,
    ])->values();
    $tParam = request('t');
    $tallaSel = $tParam ? $product->sizes->first(fn ($s) => \Illuminate\Support\Str::slug($s->size) === \Illuminate\Support\Str::slug($tParam)) : null;
    $primeraTalla = $tallaSel ?? $product->sizes->firstWhere('quantity', '>', 0) ?? $product->sizes->first();
@endphp

<main class="contenedor"
      x-data="{
        fotos: @js($fotos),
        sizes: @js($sizesJs),
        idx: 0,
        current: '',
        talla: '{{ $primeraTalla->size ?? '' }}',
        cantidad: 1,
        init(){ const s = this.sel(); this.current = (s && s.imagen) ? s.imagen : (this.fotos[0] || ''); },
        sel(){ return this.sizes.find(s => s.size === this.talla) || {}; },
        precio(){ return this.sel().price || 0; },
        money(n){ return '$' + Number(n||0).toFixed(2); },
        pickSize(t){ this.talla = t; const s = this.sel(); this.current = (s && s.imagen) ? s.imagen : (this.fotos[0] || ''); const i = this.fotos.indexOf(this.current); if (i >= 0) this.idx = i; },
        // Al tocar una foto, si esa foto es la de una talla, se selecciona esa talla.
        // (El cliente elige por imagen y espera que la talla cambie con ella.)
        pickFoto(k){
            this.idx = k;
            this.current = this.fotos[k];
            const s = this.sizes.find(x => x.imagen && x.imagen === this.fotos[k]);
            if (s) this.talla = s.size;
        },
        add(){
            const s = this.sel();
            if(!s.size){ alert('Elige una talla'); return; }
            if((s.quantity||0) <= 0){ alert('Esta talla está agotada por el momento. ¡Pronto la tendremos de nuevo!'); return; }
            $store.cart.agregar({ id: {{ $product->id }}, talla: s.size, cantidad: Math.max(1, this.cantidad),
                nombre: @js($product->name), imagen: (s.imagen || this.fotos[0] || ''), precio: s.price, combo: s.combo });
        }
      }">

    <a href="/" class="volver">← Volver a la tienda</a>

    <div class="pdp">
        {{-- Galería --}}
        <div>
            <div class="gal-main">
                @if($product->oferta)<span class="oferta-bubble">{{ $product->oferta }}</span>@endif
                {{-- Producto sin foto: en vez de la imagen rota, un aviso limpio. --}}
                <div x-show="!current" x-cloak style="aspect-ratio:1/1;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:6px;border-radius:14px;background:rgba(148,163,184,.12);color:#64748b;font-size:15px">
                    <span style="font-size:42px">📷</span>Foto próximamente
                </div>
                <img x-show="current" :src="current" x-ref="mimg"
                     x-effect="current; if($refs.mimg){ $refs.mimg.classList.remove('anim'); void $refs.mimg.offsetWidth; $refs.mimg.classList.add('anim'); }"
                     :alt="@js($product->name)">
                <template x-if="fotos.length > 1">
                    <button class="gal-nav prev" @click="pickFoto((idx-1+fotos.length)%fotos.length)">‹</button>
                </template>
                <template x-if="fotos.length > 1">
                    <button class="gal-nav next" @click="pickFoto((idx+1)%fotos.length)">›</button>
                </template>
            </div>
            <div class="gal-thumbs">
                <template x-for="(f, k) in fotos" :key="k">
                    <div class="th" :class="current === f ? 'sel' : ''" @click="pickFoto(k)"><img :src="f"></div>
                </template>
            </div>
        </div>

        {{-- Info --}}
        <div class="pdp-info">
            <div class="trust">
                <div class="avs"><span>👩</span><span>🧑</span><span>👵</span></div>
                <div><b>Confiados por 10000+ padres felices</b><br><span style="color:var(--gris)">Calidad superior para el bienestar de tu bebé</span></div>
            </div>

            <h1>{{ $product->name }}</h1>
            @php $descLarga = mb_strlen(strip_tags($product->description ?? '')) > 240; @endphp
            <div class="desc-wrap" x-data="{ abierto: false }">
                <div class="desc" :class="{{ $descLarga ? '!abierto' : 'false' }} ? 'desc-clamp' : ''">{{ $product->description }}</div>
                @if($descLarga)
                    <button type="button" class="desc-toggle" @click="abierto = !abierto">
                        <span x-text="abierto ? 'Leer menos ▴' : 'Leer más ▾'"></span>
                    </button>
                @endif
            </div>
            <div class="precio">
                <template x-if="sel().antes && sel().antes > sel().price"><span class="precio-antes">$<span x-text="Number(sel().antes).toFixed(2)"></span></span></template>
                $<span x-text="precio().toFixed(2)"></span> <small>USD</small>
            </div>
            <template x-if="sel().unidades">
                <div class="unidades-badge" style="display:inline-flex;align-items:center;gap:7px;margin-top:6px;background:var(--azul-claro);border:1px solid var(--borde);color:var(--azul-osc);border-radius:999px;padding:5px 14px;font-size:13.5px;font-weight:700">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="vertical-align:-2px"><path d="M21 8 12 3 3 8v8l9 5 9-5Z"/><path d="m3 8 9 5 9-5M12 13v8"/></svg>
                    <span><span x-text="sel().unidades"></span> unidades · $<span x-text="(precio() / sel().unidades).toFixed(2)"></span> c/u</span>
                </div>
            </template>

            <hr class="sep">

            {{-- Detalle de la talla elegida (si tiene). Si no, se muestran las características. --}}
            <template x-if="sel().details">
                <div style="white-space:pre-line;background:var(--azul-claro);border:1px solid var(--borde);border-radius:12px;padding:16px;font-size:14px;line-height:1.65;color:var(--texto)" x-text="sel().details"></div>
            </template>
            @if(!empty($product->features))
                <div x-show="!sel().details">
                    @foreach($product->features as $f)
                        <div class="feat"><div class="ic">{{ $f['icon'] ?? '•' }}</div><div>{{ $f['text'] ?? '' }}</div></div>
                    @endforeach
                </div>
            @endif

            <div class="infobar"><span class="dot"></span> Envío en <b style="margin:0 4px">{{ $entregaTexto }}</b> · 🇸🇻 Envío rápido en SV</div>

            <div class="buy-section">
            <div class="size-label">TALLA
                <span x-show="talla" style="background:var(--teal);color:#fff;font-weight:800;font-size:12.5px;letter-spacing:.4px;padding:3px 11px;border-radius:999px;margin-left:8px;text-transform:none"
                      x-text="'Elegiste: ' + talla"></span>
            </div>
            <div class="size-pills">
                @foreach($product->sizes as $s)
                    <button class="spill" :class="talla === '{{ $s->size }}' ? 'sel' : ''"
                            @click="pickSize('{{ $s->size }}')"
                            @if($s->quantity <= 0) disabled title="Agotado por el momento" @endif>{{ $s->size }}@if($s->quantity <= 0) <small>· Agotado</small>@endif</button>
                @endforeach
            </div>

            <div style="display:flex;align-items:center;gap:12px;margin-top:14px">
                <span style="font-size:13px;font-weight:700;color:var(--gris)">Cantidad</span>
                <div class="qtybox">
                    <button @click="cantidad = Math.max(1, cantidad-1)">−</button>
                    <span x-text="cantidad"></span>
                    <button @click="cantidad = cantidad+1">+</button>
                </div>
                <template x-if="sel().combo">
                    <span style="font-size:12.5px;color:var(--coral-osc);font-weight:700">🎉 Combo <span x-text="sel().combo.cantidad"></span> x <span x-text="money(sel().combo.precio)"></span></span>
                </template>
            </div>

            {{-- Urgencia real: solo aparece cuando la talla elegida tiene 5 unidades o menos --}}
            <template x-if="(sel().quantity||0) > 0 && (sel().quantity||0) <= 5">
                <div style="margin-top:12px;display:flex;align-items:center;gap:8px;background:#fff5f2;border:1px solid #f3c6c0;border-radius:10px;padding:9px 12px;font-size:13.5px;font-weight:700;color:var(--coral-osc)">
                    🔥 ¡Quedan pocas unidades de esta talla! Pide hoy para asegurar la tuya.
                </div>
            </template>

            <button class="cta" @click="add()">🛒 Añadir al carrito</button>

            {{-- Compartir este producto (con la talla elegida) --}}
            @php
                $nombreJs = \Illuminate\Support\Js::from($product->name)->toHtml();
                $urlJs    = \Illuminate\Support\Js::from(route('store.show', $product))->toHtml();
                $datosCompartir = "{"
                    . "nombre: {$nombreJs},"
                    . "talla: talla || (sel().size || ''),"
                    . "precio: sel().price || 0,"
                    . "antes: (sel().antes && sel().antes > sel().price) ? sel().antes : null,"
                    . "unidades: sel().unidades || null,"
                    . "combo: sel().combo || null,"
                    . "url: {$urlJs} + (talla ? '?t=' + encodeURIComponent(talla) : ''),"
                    . "imagen: current || (fotos[0] || null)"
                    . "}";
            @endphp
            {{-- Copia el enlace de la talla elegida, con sus unidades y su precio. --}}
            <button class="btn-copiar-link" @click="bcCopiarTexto(bcTextoProducto({!! $datosCompartir !!}), $event.currentTarget)">🔗 Copiar el enlace</button>

            {{-- Copia TODOS los productos que hay en la talla elegida (no las tallas de este producto). --}}
            <button class="btn-copiar-link" @click="bcCopiarTalla(talla || (sel().size || ''), $event.currentTarget)"
                    x-show="talla || sel().size">
                🔗 Copiar todo lo de la talla <span x-text="talla || sel().size"></span>
            </button>
            </div>

            <div class="metarow">
                @if($product->made_in)<div class="m">🏭 Fabricado en <b>{{ $product->made_in }}</b></div>@endif
                @if($product->badge)<div class="m">🏆 <b>{{ $product->badge }}</b></div>@endif
            </div>

            @if($product->stock_warning)
                <div class="warn"><div class="t">⚠ Advertencia: Aviso de pocas unidades</div><div class="b">{{ $product->stock_warning }}</div></div>
            @endif
        </div>
    </div>

    @include('store.partials.size-guide')

    @include('store.partials.faq')

    @include('store.partials.relacionados')

    {{-- Barra fija de compra (solo móvil) --}}
    <div class="buy-sticky">
        <div class="buy-sticky-info">
            <div class="buy-sticky-price">$<span x-text="precio().toFixed(2)"></span></div>
            <div class="buy-sticky-sub">
                <b x-text="talla || '—'"></b><template x-if="sel().unidades"><span> · <b x-text="sel().unidades"></b> uds</span></template>
            </div>
        </div>
        <button class="buy-sticky-btn" @click="add()" :disabled="(sel().quantity||0) <= 0">
            <span x-text="(sel().quantity||0) <= 0 ? 'Agotado' : '🛒 Añadir al carrito'"></span>
        </button>
    </div>
</main>
<style>
    .desc-clamp{display:-webkit-box;-webkit-line-clamp:5;-webkit-box-orient:vertical;overflow:hidden;position:relative}
    .desc-toggle{background:none;border:none;color:var(--azul-osc);font-weight:800;font-size:13.5px;cursor:pointer;padding:6px 0 0;margin-top:2px}
    .desc-toggle:hover{text-decoration:underline}
    .buy-sticky{display:none}
    @media(max-width:820px){
        .buy-sticky{display:flex;position:fixed;left:0;right:0;bottom:0;z-index:60;background:#fff;border-top:1px solid var(--borde);padding:10px 14px;gap:12px;align-items:center;box-shadow:0 -4px 16px rgba(47,127,191,.12)}
        .buy-sticky-info{display:flex;flex-direction:column;line-height:1.15;white-space:nowrap}
        .buy-sticky-price{font-weight:900;font-size:19px;color:var(--azul-osc)}
        .buy-sticky-sub{font-size:11.5px;color:var(--gris);font-weight:600;margin-top:1px}
        .buy-sticky-btn{flex:1;background:var(--teal);color:#fff;border:none;border-radius:12px;padding:14px;font-weight:800;font-size:15px;cursor:pointer}
        .buy-sticky-btn:disabled{background:var(--gris);cursor:not-allowed}
        main.contenedor{padding-bottom:82px}
        .wa-float{bottom:82px}
        /* En móvil: subir TALLA + cantidad + botón justo debajo de la imagen */
        .pdp-info{display:flex;flex-direction:column}
        .pdp-info > *{order:9}
        .pdp-info > .trust{order:1}
        .pdp-info > h1{order:2}
        .pdp-info > .precio{order:3}
        .pdp-info > .unidades-badge{order:4}
        .pdp-info > .buy-section{order:5;margin-top:10px}
        .pdp-info > hr.sep{display:none}
    }
</style>
<script>
    if (window.fbq) fbq('track', 'ViewContent', {
        content_type: 'product',
        content_ids: ['{{ $product->id }}'],
        content_name: @js($product->name),
        value: {{ number_format($product->precioDesde(), 2, '.', '') }},
        currency: 'USD'
    });
</script>
@endsection
