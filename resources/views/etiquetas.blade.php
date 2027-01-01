<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>🖨️ Imprimir etiquetas · Baby-Confort</title>
<style>
    body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;margin:0;background:#111827;color:#e5e7eb}
    .top{position:sticky;top:0;background:#1f2937;padding:14px 18px;display:flex;gap:10px;align-items:center;flex-wrap:wrap;border-bottom:1px solid #374151;z-index:2}
    h1{font-size:18px;margin:0 12px 0 0}
    button,select{font-size:15px;border-radius:10px;border:1px solid #4b5563;background:#374151;color:#fff;padding:9px 14px;cursor:pointer}
    button.prin{background:#16a34a;border-color:#16a34a;font-weight:700}
    button:disabled{opacity:.5;cursor:wait}
    #estado{font-size:14px;color:#fbbf24}
    table{width:100%;border-collapse:collapse}
    td,th{padding:10px 12px;border-bottom:1px solid #374151;text-align:left;font-size:14px}
    th{color:#9ca3af;font-weight:600;font-size:12px;text-transform:uppercase}
    tr.hecha td{opacity:.6}
    .imp{display:block;color:#22c55e;font-size:12px;font-weight:600}
    button.re{background:#92400e;border-color:#b45309}
    .cod{color:#fbbf24;font-weight:700}
    .vacio{padding:40px;text-align:center;color:#9ca3af}
    .ayuda{font-size:12px;color:#9ca3af;padding:10px 18px}
    a{color:#60a5fa}
    a.baja{font-size:20px;margin-left:8px;text-decoration:none}
</style>
</head>
<body>
<div class="top">
    <h1 data-version="3">🖨️ Etiquetas del {{ $dia->toDateString() === $hoy ? 'día de hoy' : $dia->locale('es')->isoFormat('dddd D [de] MMMM') }} <span style="font-size:13px;color:#9ca3af">({{ $filas->count() }})</span></h1>
    <button class="prin" id="btnSel">🖨️ Imprimir marcadas</button>
    <button id="btnNuevas">🖨️ Imprimir las que no he impreso</button>
    <button class="prin" id="btnTira" style="background:#2563eb;border-color:#2563eb">⬇️ Descargar en UN solo PDF</button>
    <button id="btnTodas">☑ Marcar todas</button>
    {{-- 📅 Un solo día: el de hoy, salvo que elijás otro. --}}
    <form method="get" style="margin:0;display:flex;gap:6px;align-items:center">
        <a href="?dia={{ $hoy }}" style="text-decoration:none"><button type="button" class="{{ $dia->toDateString() === $hoy ? 'prin' : '' }}">Hoy</button></a>
        <a href="?dia={{ \Illuminate\Support\Carbon::parse($hoy)->subDay()->toDateString() }}" style="text-decoration:none"><button type="button" class="{{ $dia->toDateString() === \Illuminate\Support\Carbon::parse($hoy)->subDay()->toDateString() ? 'prin' : '' }}">Ayer</button></a>
        <input type="date" name="dia" value="{{ $dia->toDateString() }}" max="{{ $hoy }}" onchange="this.form.submit()"
               style="font-size:15px;border-radius:10px;border:1px solid #4b5563;background:#374151;color:#fff;padding:7px 10px">
    </form>
    <span id="estado"></span>
</div>

<div class="ayuda">
    Cada etiqueta que imprimís o descargás queda marcada <b>✅ Impresa</b> (con la hora), en el celular y en la computadora por igual.
    <b>"Imprimir las que no he impreso"</b> se salta las ya impresas. Si una salió mal o se arruinó, tocá <b>🔁 Reimprimir</b> en esa fila.
</div>

@if($filas->isEmpty())
    <div class="vacio">No hay guías creadas en Express este día (de 12:00 am a 11:59 pm).</div>
@else
<table>
    <thead><tr><th></th><th>Guía</th><th>Cliente</th><th>Cobro</th><th>Estado</th><th>Creada en Express</th><th></th></tr></thead>
    <tbody>
    @foreach($filas as $f)
        <tr data-id="{{ $f['id'] }}" data-impresa="{{ $f['impresa'] ? 1 : 0 }}" class="{{ $f['impresa'] ? 'hecha' : '' }}">
            <td><input type="checkbox" class="sel" value="{{ $f['id'] }}"></td>
            <td class="ok"><b>{{ $f['guia'] }}</b>
                <span class="imp" data-imp>{{ $f['impresa'] ? '✅ Impresa ' . $f['impresa']->format('d/m g:i A') : '' }}</span></td>
            <td>{{ $f['cliente'] ?: '—' }}</td>
            <td class="cod">{{ $f['cod'] !== null && $f['cod'] > 0 ? '$' . number_format($f['cod'], 2) : 'sin cobro' }}</td>
            <td>{{ $f['estado'] }}</td>
            <td>{{ $f['creada']?->format('g:i A') }}</td>
            <td><button type="button" class="uno {{ $f['impresa'] ? 're' : '' }}" data-id="{{ $f['id'] }}">{{ $f['impresa'] ? '🔁 Reimprimir' : '🖨️' }}</button>
                <a href="{{ route('etiquetas.pdf', $f['id']) }}" target="_blank" title="Ver el PDF (no la marca como impresa)">👁</a>
                <a href="{{ route('etiquetas.pdf', ['id' => $f['id'], 'descargar' => 1, 'marcar' => 1]) }}" class="baja" data-baja="{{ $f['id'] }}" title="Descargar el PDF (para la app de la impresora)">⬇️</a></td>
        </tr>
    @endforeach
    </tbody>
</table>
@endif

<script src="https://cdnjs.cloudflare.com/ajax/libs/pdf-lib/1.17.1/pdf-lib.min.js"></script>
<script>
(function () {
    const base = '/express/etiqueta';   // relativa: sirve con o sin "www"
    const estado = document.getElementById('estado');

    // Marca la fila como impresa en pantalla (el servidor ya la anotó al
    // entregar el PDF con ?marcar=1).
    function anotar(id) {
        const tr = document.querySelector('tr[data-id="' + id + '"]');
        if (!tr) return;
        const ahora = new Date();
        tr.dataset.impresa = '1';
        tr.classList.add('hecha');
        const s = tr.querySelector('[data-imp]');
        if (s) s.textContent = '✅ Impresa ' + ahora.toLocaleDateString('es-SV', {day: '2-digit', month: '2-digit'})
            + ' ' + ahora.toLocaleTimeString('es-SV', {hour: 'numeric', minute: '2-digit'});
        const b = tr.querySelector('button.uno');
        if (b) { b.textContent = '🔁 Reimprimir'; b.classList.add('re'); }
    }

    // Una etiqueta: se carga el PDF en un marco escondido y se imprime ahí mismo.
    function imprimirUna(id) {
        return new Promise((ok) => {
            const f = document.createElement('iframe');
            f.style.cssText = 'position:fixed;right:0;bottom:0;width:1px;height:1px;border:0;opacity:0';
            let listo = false;
            const fin = () => { if (listo) return; listo = true; anotar(id); setTimeout(() => { f.remove(); ok(); }, 1500); };
            f.onload = () => {
                setTimeout(() => {
                    try { f.contentWindow.focus(); f.contentWindow.print(); } catch (e) { window.open(f.src, '_blank'); }
                    // El diálogo de imprimir frena la página; al cerrarlo, sigue la próxima.
                    setTimeout(fin, 1200);
                }, 700);
            };
            setTimeout(fin, 30000);   // por si Express no contesta
            // Con el diseño de la tienda (logo arriba), igual que al descargar.
            armarPdf([id], null, false).then(bytes => {
                f.src = bytes ? URL.createObjectURL(new Blob([bytes], {type: 'application/pdf'})) : base + '/' + id + '?marcar=1';
                document.body.appendChild(f);
            });
        });
    }

    async function imprimirVarias(ids) {
        if (!ids.length) { estado.textContent = 'No hay ninguna marcada.'; return; }
        document.querySelectorAll('button').forEach(b => b.disabled = true);
        for (let i = 0; i < ids.length; i++) {
            estado.textContent = '🖨️ Imprimiendo ' + (i + 1) + ' de ' + ids.length + '…';
            await imprimirUna(ids[i]);
        }
        estado.textContent = '✅ Listo: ' + ids.length + (ids.length === 1 ? ' etiqueta' : ' etiquetas');
        document.querySelectorAll('button').forEach(b => b.disabled = false);
    }

    document.querySelectorAll('button.uno').forEach(b => b.addEventListener('click', () => {
        const tr = b.closest('tr');
        // Ya impresa: se pregunta, para no sacarla dos veces sin querer.
        if (tr && tr.dataset.impresa === '1') {
            const cuando = (tr.querySelector('[data-imp]') || {}).textContent || 'ya impresa';
            if (!confirm(cuando.trim() + '.\n¿Imprimirla otra vez (salió mal o se arruinó)?')) return;
        }
        imprimirVarias([b.dataset.id]);
    }));
    document.getElementById('btnSel').addEventListener('click', () =>
        imprimirVarias([...document.querySelectorAll('.sel:checked')].map(c => c.value)));
    document.getElementById('btnNuevas').addEventListener('click', () =>
        imprimirVarias([...document.querySelectorAll('tr[data-id]')].filter(tr => tr.dataset.impresa !== '1').map(tr => tr.dataset.id)));
    // ⬇️ Un solo PDF con todas las etiquetas (una por página, 4x6), para
    // abrirlo UNA vez en la app de la impresora. Si hay marcadas, solo esas;
    // si no, las que faltan por imprimir del día; si ya están todas, todas.
    document.getElementById('btnTira').addEventListener('click', async () => {
        let ids = [...document.querySelectorAll('.sel:checked')].map(c => c.value);
        if (!ids.length) ids = [...document.querySelectorAll('tr[data-id]')].filter(tr => tr.dataset.impresa !== '1').map(tr => tr.dataset.id);
        if (!ids.length) {
            if (!confirm('Todas las de este día ya están impresas. ¿Descargarlas todas otra vez en un solo PDF?')) return;
            ids = [...document.querySelectorAll('tr[data-id]')].map(tr => tr.dataset.id);
        }
        if (!ids.length) { estado.textContent = 'No hay guías este día.'; return; }
        await armarPdf(ids, 'etiquetas-' + @json($dia->toDateString()) + '.pdf', true);
    });

    // ✏️ Arma el PDF con el diseño de la tienda (logo arriba + correlativo).
    // Lo usan el botón del lote, el ⬇️ de cada fila y el enlace ?solo=ID.
    async function armarPdf(ids, nombreArchivo, numerar) {
        if (!window.PDFLib) { estado.textContent = '⚠️ No cargó el armador de PDF. Recargá la página.'; return; }
        document.querySelectorAll('button').forEach(b => b.disabled = true);
        try {
            const junto = await PDFLib.PDFDocument.create();
            let malas = 0;
            for (let i = 0; i < ids.length; i++) {
                estado.textContent = '⬇️ Juntando ' + (i + 1) + ' de ' + ids.length + '…';
                try {
                    const r = await fetch(base + '/' + ids[i] + '?marcar=1', {credentials: 'same-origin'});
                    if (!r.ok) { malas++; continue; }
                    const doc = await PDFLib.PDFDocument.load(await r.arrayBuffer());
                    const pags = await junto.copyPages(doc, doc.getPageIndices());
                    pags.forEach(p => junto.addPage(p));
                    anotar(ids[i]);
                } catch (e) { malas++; }
            }
            if (!junto.getPageCount()) { estado.textContent = '⚠️ Express no entregó ninguna etiqueta. Probá en un momento.'; return; }

            // ✏️ Cada etiqueta (4x6 = 288 x 432 puntos), con lo que pidió Wil:
            //  · ARRIBA: se tapa el recuadro de "XPRESS · Emisor" y va la marca
            //    de la tienda (logo si existe /logo-etiqueta.png + nombre + WhatsApp).
            //  · ABAJO A LA IZQUIERDA, adentro del recuadro: el correlativo grande.
            // Las medidas son proporcionales al tamaño de la página, por si
            // Express la manda un poco distinta.
            const negrita = await junto.embedFont(PDFLib.StandardFonts.HelveticaBold);
            const normal  = await junto.embedFont(PDFLib.StandardFonts.Helvetica);
            const marca   = await junto.embedFont(PDFLib.StandardFonts.HelveticaBoldOblique);   // gruesa e inclinada, al estilo XPRESS
            let logo = null;
            try {
                const rl = await fetch('/logo-etiqueta.png?v=2', {cache: 'no-store'});
                if (rl.ok) logo = await junto.embedPng(await rl.arrayBuffer());
            } catch (e) {}
            if (!logo) console.warn('Etiquetas: no cargó /logo-etiqueta.png');
            const negro = PDFLib.rgb(0, 0, 0), blanco = PDFLib.rgb(1, 1, 1);

            junto.getPages().forEach((pg, i) => {
                const W = pg.getWidth(), H = pg.getHeight();
                const kx = W / 288, ky = H / 432;

                // Arriba: blanco sobre el recuadro (deja el borde de afuera).
                const x0 = 10 * kx, x1 = 278 * kx, yb = 368 * ky, yt = 424 * ky;
                pg.drawRectangle({x: x0, y: yb, width: x1 - x0, height: yt - yb, color: blanco});
                // Logo: /logo-etiqueta.png (Aiwibi, negro sobre blanco). Si no está,
                // un koala dibujado con formas.
                if (logo) {
                    // Logo de Aiwibi (negro sobre blanco) a la izquierda y los
                    // datos de la tienda a la derecha.
                    const alto = (yt - yb) - 10 * ky;
                    const ancho = logo.width * (alto / logo.height);
                    pg.drawImage(logo, {x: x0 + 8 * kx, y: yb + 5 * ky, width: ancho, height: alto});
                    const tx = x0 + 8 * kx + ancho + 12 * kx;
                    pg.drawText('Distribuidor', {x: tx, y: yb + 38 * ky, size: 9 * ky, font: normal, color: negro});
                    pg.drawText('Baby Confort', {x: tx, y: yb + 22 * ky, size: 15 * ky, font: negrita, color: negro});
                    pg.drawText('WhatsApp 6860-1764', {x: tx, y: yb + 8 * ky, size: 11 * ky, font: normal, color: negro});
                } else {
                    // Sin logo: koala dibujado y el nombre.
                    const cx = x0 + 32 * kx, cy = yb + 26 * ky, s = ky;
                    const C = (x, y, rx, ry, estilo) => pg.drawEllipse(Object.assign({x: cx + x * s, y: cy + y * s, xScale: rx * s, yScale: ry * s}, estilo));
                    C(-15, 8, 9, 9, {color: negro}); C(15, 8, 9, 9, {color: negro});
                    C(-15, 8, 5.5, 5.5, {color: blanco}); C(15, 8, 5.5, 5.5, {color: blanco});
                    C(0, 0, 14, 12.5, {color: blanco, borderColor: negro, borderWidth: 2.2 * s});
                    C(-6, 2, 1.8, 1.8, {color: negro}); C(6, 2, 1.8, 1.8, {color: negro});
                    C(0, -3, 4, 5.5, {color: negro});
                    const tx = x0 + 62 * kx, nombre = 'BABY CONFORT', tam = 21 * ky;
                    pg.drawText(nombre, {x: tx, y: yb + 26 * ky, size: tam, font: marca, color: negro});
                    pg.drawRectangle({x: tx, y: yb + 21 * ky, width: marca.widthOfTextAtSize(nombre, tam), height: 1.6 * ky, color: negro});
                    pg.drawText('WhatsApp 6860-1764', {x: tx, y: yb + 8 * ky, size: 11 * ky, font: normal, color: negro});
                }

                // (Sin QR propio: Wil, 30/12. El único QR es el de Express,
                //  para que el repartidor no escanee el equivocado.)

                // Abajo a la izquierda: el correlativo (solo el número).
                if (numerar) pg.drawText(String(i + 1), {x: 18 * kx, y: 18 * ky, size: 30 * ky, font: negrita, color: negro});
            });

            // 📏 Margen de seguridad (Wil: la impresora se comía la línea de
            // ARRIBA y al papel le sobraba abajo). Cada etiqueta se achica un
            // poco y se BAJA: más margen arriba, menos abajo.
            const ESCALA = 0.93, ARRIBA = 20;   // ARRIBA = puntos de margen arriba (~7 mm); abajo quedan ~3.5 mm
            const final = await PDFLib.PDFDocument.create();
            for (const pg of junto.getPages()) {
                const W = pg.getWidth(), H = pg.getHeight();
                const emb = await final.embedPage(pg);
                const nueva = final.addPage([W, H]);
                const w = W * ESCALA, h = H * ESCALA;
                nueva.drawPage(emb, {x: (W - w) / 2, y: H - h - ARRIBA, width: w, height: h});
            }

            const bytes = await final.save();
            if (nombreArchivo === null) return bytes;   // para imprimir directo (🖨️)
            const a = document.createElement('a');
            a.href = URL.createObjectURL(new Blob([bytes], {type: 'application/pdf'}));
            a.download = nombreArchivo;
            document.body.appendChild(a); a.click(); a.remove();
            estado.textContent = '✅ Listo: ' + junto.getPageCount() + ' etiquetas en un solo PDF'
                + (logo ? '' : ' · ⚠️ sin logo (recargá la página)')
                + (malas ? ' · ⚠️ ' + malas + ' no se pudieron bajar (quedan sin marcar)' : '');
        } finally {
            document.querySelectorAll('button').forEach(b => b.disabled = false);
        }
    }

    // ⬇️ de cada fila: también con el diseño (sin número, es una sola).
    document.querySelectorAll('a[data-baja]').forEach(a => a.addEventListener('click', (ev) => {
        ev.preventDefault();
        const tr = a.closest('tr');
        const g = tr ? (tr.querySelector('td.ok b') || {}).textContent : a.dataset.baja;
        armarPdf([a.dataset.baja], 'etiqueta-' + (g || a.dataset.baja).trim() + '.pdf', false);
    }));

    // ?solo=ID (desde Crear guías): baja esa etiqueta con el diseño, sola.
    const solo = new URLSearchParams(location.search).get('solo');
    if (solo && /^\d+$/.test(solo)) {
        window.addEventListener('load', () => armarPdf([solo], 'etiqueta-' + solo + '.pdf', false));
    }

    document.getElementById('btnTodas').addEventListener('click', () => {
        const cs = [...document.querySelectorAll('.sel')];
        const todas = cs.every(c => c.checked);
        cs.forEach(c => c.checked = !todas);
    });
})();
</script>
</body>
</html>
