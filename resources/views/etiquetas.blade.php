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
    tr.hecha td{opacity:.55}
    tr.hecha td.ok::after{content:" ✅ impresa";color:#22c55e;font-size:12px}
    .cod{color:#fbbf24;font-weight:700}
    .vacio{padding:40px;text-align:center;color:#9ca3af}
    .ayuda{font-size:12px;color:#9ca3af;padding:10px 18px}
    a{color:#60a5fa}
    a.baja{font-size:20px;margin-left:8px;text-decoration:none}
</style>
</head>
<body>
<div class="top">
    <h1>🖨️ Etiquetas de Express</h1>
    <button class="prin" id="btnSel">🖨️ Imprimir marcadas</button>
    <button id="btnNuevas">🖨️ Imprimir las que no he impreso</button>
    <button id="btnTodas">☑ Marcar todas</button>
    <form method="get" style="margin:0">
        <select name="dias" onchange="this.form.submit()">
            @foreach([1 => 'Hoy y ayer', 3 => 'Últimos 3 días', 7 => 'Últimos 7 días'] as $d => $txt)
                <option value="{{ $d }}" @selected($dias === $d)>{{ $txt }}</option>
            @endforeach
        </select>
    </form>
    <span id="estado"></span>
</div>

<div class="ayuda">
    Se imprime directo desde aquí, sin descargar nada. Si Chrome está configurado para imprimir sin preguntar,
    salen todas seguidas en la impresora predeterminada; si no, en cada una tocás <b>Imprimir</b>.
</div>

@if($filas->isEmpty())
    <div class="vacio">No hay guías de Express en estos días.</div>
@else
<table>
    <thead><tr><th></th><th>Guía</th><th>Cliente</th><th>Cobro</th><th>Estado</th><th>Creada</th><th></th></tr></thead>
    <tbody>
    @foreach($filas as $f)
        <tr data-id="{{ $f['id'] }}">
            <td><input type="checkbox" class="sel" value="{{ $f['id'] }}"></td>
            <td class="ok"><b>{{ $f['guia'] }}</b></td>
            <td>{{ $f['cliente'] ?: '—' }}</td>
            <td class="cod">{{ $f['cod'] !== null && $f['cod'] > 0 ? '$' . number_format($f['cod'], 2) : 'sin cobro' }}</td>
            <td>{{ $f['estado'] }}</td>
            <td>{{ $f['creada']?->format('d/m g:i A') }}</td>
            <td><button type="button" class="uno" data-id="{{ $f['id'] }}">🖨️</button>
                <a href="{{ route('etiquetas.pdf', $f['id']) }}" target="_blank" title="Ver el PDF">👁</a>
                <a href="{{ route('etiquetas.pdf', ['id' => $f['id'], 'descargar' => 1]) }}" class="baja" title="Descargar el PDF (para la app de la impresora)">⬇️</a></td>
        </tr>
    @endforeach
    </tbody>
</table>
@endif

<script>
(function () {
    const base = @json(url('/express/etiqueta'));
    const clave = 'bc-etiquetas-impresas';
    const leer = () => { try { return JSON.parse(localStorage.getItem(clave) || '{}'); } catch (e) { return {}; } };
    const anotar = (id) => { try { const m = leer(); m[id] = Date.now(); localStorage.setItem(clave, JSON.stringify(m)); } catch (e) {} };
    const estado = document.getElementById('estado');

    function pintar() {
        const m = leer();
        document.querySelectorAll('tr[data-id]').forEach(tr => tr.classList.toggle('hecha', !!m[tr.dataset.id]));
    }

    // Una etiqueta: se carga el PDF en un marco escondido y se imprime ahí mismo.
    function imprimirUna(id) {
        return new Promise((ok) => {
            const f = document.createElement('iframe');
            f.style.cssText = 'position:fixed;right:0;bottom:0;width:1px;height:1px;border:0;opacity:0';
            f.src = base + '/' + id;
            let listo = false;
            const fin = () => { if (listo) return; listo = true; anotar(id); pintar(); setTimeout(() => { f.remove(); ok(); }, 1500); };
            f.onload = () => {
                setTimeout(() => {
                    try { f.contentWindow.focus(); f.contentWindow.print(); } catch (e) { window.open(f.src, '_blank'); }
                    // El diálogo de imprimir frena la página; al cerrarlo, sigue la próxima.
                    setTimeout(fin, 1200);
                }, 700);
            };
            setTimeout(fin, 25000);   // por si Express no contesta
            document.body.appendChild(f);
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

    document.querySelectorAll('button.uno').forEach(b => b.addEventListener('click', () => imprimirVarias([b.dataset.id])));
    document.getElementById('btnSel').addEventListener('click', () =>
        imprimirVarias([...document.querySelectorAll('.sel:checked')].map(c => c.value)));
    document.getElementById('btnNuevas').addEventListener('click', () => {
        const m = leer();
        imprimirVarias([...document.querySelectorAll('tr[data-id]')].map(tr => tr.dataset.id).filter(id => !m[id]));
    });
    document.getElementById('btnTodas').addEventListener('click', () => {
        const cs = [...document.querySelectorAll('.sel')];
        const todas = cs.every(c => c.checked);
        cs.forEach(c => c.checked = !todas);
    });
    pintar();
})();
</script>
</body>
</html>
