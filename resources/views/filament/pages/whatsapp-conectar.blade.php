<x-filament-panels::page>

<style>
    .wc-caja{background:#fff;border:1px solid #e5e7eb;border-radius:14px;padding:18px 20px;
             max-width:760px;line-height:1.6;margin-bottom:16px}
    html.dark .wc-caja{background:#16202f;border-color:rgba(255,255,255,.10)}

    .wc-aviso{border-radius:11px;padding:12px 15px;font-size:13.5px;margin-bottom:16px;
              line-height:1.6;max-width:760px}
    .wc-ok{background:rgba(46,158,107,.13);border:1px solid #2e9e6b;color:#15603f}
    .wc-mal{background:rgba(229,105,95,.14);border:1px solid #e5695f;color:#b91c1c}
    html.dark .wc-ok{color:#9fe1cb} html.dark .wc-mal{color:#f5c4b3}

    .wc-dato{display:flex;gap:10px;padding:7px 0;border-bottom:1px solid rgba(120,140,170,.16);
             font-size:13.5px;flex-wrap:wrap}
    .wc-dato:last-child{border-bottom:none}
    .wc-et{color:#94a3b8;min-width:210px}
    .wc-val{font-weight:700;font-family:ui-monospace,Menlo,Consolas,monospace;word-break:break-all}

    .wc-pasos{margin:12px 0 0;padding-left:20px;font-size:13.5px}
    .wc-pasos li{margin-bottom:6px}
    .wc-btns{display:flex;gap:10px;flex-wrap:wrap;margin-top:16px;align-items:center}
</style>

@if($mensaje)
    <div class="wc-aviso {{ $tono === 'ok' ? 'wc-ok' : 'wc-mal' }}">{{ $mensaje }}</div>
@endif

@if(! $this->hayCredenciales())
    <div class="wc-aviso wc-mal">
        <b>Faltan las credenciales.</b> En Railway tienen que estar cargadas
        <code>WHATSAPP_TOKEN</code> (el identificador del usuario del sistema) y
        <code>WHATSAPP_PHONE_ID</code>. Después del deploy, recargá esta página.
    </div>
@endif

<div class="wc-caja">
    <b style="font-size:15px">Lo que hay configurado</b>
    <div style="margin-top:10px">
        <div class="wc-dato"><span class="wc-et">Identificador de acceso</span>
            <span class="wc-val">{{ filled($this->phoneId()) && $this->hayCredenciales() ? 'cargado' : 'falta' }}</span></div>
        <div class="wc-dato"><span class="wc-et">Identificador del número</span>
            <span class="wc-val">{{ $this->phoneId() ?: '—' }}</span></div>
        <div class="wc-dato"><span class="wc-et">Cuenta de WhatsApp Business</span>
            <span class="wc-val">{{ $this->wabaId() ?: '—' }}</span></div>
        <div class="wc-dato"><span class="wc-et">Número</span>
            <span class="wc-val">{{ $this->numero() ?: 'sin comprobar' }}</span></div>
        <div class="wc-dato"><span class="wc-et">Suscrita para recibir</span>
            <span class="wc-val">{{ $this->suscrita() ? 'sí · ' . ($this->conectadoEl() ?: '') : 'todavía no' }}</span></div>
    </div>
</div>

<div class="wc-caja">
    <b style="font-size:15px">Los dos pasos</b>
    <ol class="wc-pasos">
        <li><b>Probar</b> · le pregunta a Meta de quién es el número. Si contesta con
            tu número, el identificador de acceso sirve.</li>
        <li><b>Suscribir</b> · le dice a Meta que este panel atiende tu cuenta. Sin esto
            podrías enviar, pero no entraría ni un mensaje.</li>
    </ol>

    <div class="wc-btns">
        <x-filament::button wire:click="probar" color="gray" icon="heroicon-m-signal">
            Probar
        </x-filament::button>

        <x-filament::button wire:click="suscribir" color="success" icon="heroicon-m-link">
            Suscribir la app a mi cuenta
        </x-filament::button>
    </div>

    <div style="margin-top:14px;font-size:12.5px;color:#94a3b8">
        Suscribir dos veces no rompe nada: Meta simplemente vuelve a decir que sí.
    </div>
</div>


<div class="wc-caja" style="margin-top:18px">
    <b style="font-size:15px">🔌 Volver a conectar el teléfono (código QR)</b>
    <ol class="wc-pasos">
        <li>Tocá el botón azul. Se abre una ventana de Meta: entrá con tu Facebook del negocio.</li>
        <li>Elegí la empresa <b>Baby Confort</b> y, cuando lo pida, el número <b>+503 6860 1764</b>.</li>
        <li>Cuando aparezca el <b>código QR</b>, en el teléfono: WhatsApp Business → Ajustes →
            Aplicaciones y servicios comerciales → <b>Tu empresa → Añadir empresa → Conectar</b>, y escaneálo.</li>
        <li>Esperá a que la ventana se cierre sola y diga "Conectado".</li>
    </ol>
    <div class="wc-aviso wc-mal" style="margin-top:10px">
        Si en algún momento te pide <b>verificar por SMS</b> o "registrar el número de nuevo", <b>no sigas</b>:
        eso se lleva el número del teléfono. Cerrá la ventana y avisame.
    </div>
    @if($this->listoParaConectar())
        <button type="button" id="wcBoton"
                style="background:#1d4ed8;color:#fff;border:none;border-radius:11px;padding:12px 20px;font-size:15px;font-weight:700;cursor:pointer;margin-top:8px">
            Volver a conectar con QR
        </button>
        <div id="wcEstado" style="margin-top:12px;font-size:13.5px;min-height:20px"></div>
    @else
        <div class="wc-aviso wc-mal">Falta configuración (identificador de la app, del ajuste o la clave secreta).</div>
    @endif
</div>

@if($this->listoParaConectar())
<script>
(function () {
    var APP_ID = '{{ $this->appId() }}', CONFIG_ID = '{{ $this->configId() }}';
    var DESTINO = '{{ route('whatsapp.conectar') }}', CSRF = '{{ csrf_token() }}';
    var boton = document.getElementById('wcBoton'), estado = document.getElementById('wcEstado');
    var sesion = null;
    function decir(t, c) { estado.textContent = t; estado.style.color = c || '#94a3b8'; }

    window.fbAsyncInit = function () { FB.init({ appId: APP_ID, autoLogAppEvents: true, xfbml: true, version: 'v21.0' }); };
    (function (d, s, id) {
        if (d.getElementById(id)) return;
        var js = d.createElement(s); js.id = id; js.src = 'https://connect.facebook.net/es_LA/sdk.js';
        d.body.appendChild(js);
    }(document, 'script', 'facebook-jssdk'));

    window.addEventListener('message', function (e) {
        if (!e.origin || e.origin.indexOf('facebook.com') === -1) return;
        var d; try { d = JSON.parse(e.data); } catch (x) { return; }
        if (!d || d.type !== 'WA_EMBEDDED_SIGNUP') return;
        if (d.event === 'FINISH' || d.event === 'FINISH_ONLY_WABA' || d.event === 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING') {
            sesion = d.data || null;
        } else if (d.event === 'CANCEL') {
            decir('Cerraste la ventana antes de terminar. No se guardó nada.', '#b45309');
        } else if (d.event === 'ERROR') {
            decir('Meta devolvió un error: ' + ((d.data && d.data.error_message) || 'desconocido'), '#b91c1c');
        }
    });

    boton.addEventListener('click', function () {
        if (typeof FB === 'undefined') { decir('Todavía está cargando lo de Meta. Esperá unos segundos y probá otra vez.', '#b45309'); return; }
        sesion = null;
        decir('Abriendo la ventana de Meta…');
        FB.login(function (r) {
            var codigo = r && r.authResponse && r.authResponse.code;
            if (!codigo) { decir('No se completó la conexión. Si cerraste la ventana, probá de nuevo.', '#b45309'); return; }
            // Meta a veces avisa la cuenta un instante después del código.
            setTimeout(function () {
                if (!sesion || !sesion.waba_id) { decir('Meta no devolvió la cuenta. Probá de nuevo y llegá hasta el final.', '#b45309'); return; }
                guardar(codigo, sesion.waba_id, sesion.phone_number_id || '');
            }, 1200);
        }, {
            config_id: CONFIG_ID,
            response_type: 'code',
            override_default_response_type: true,
            extras: { setup: {}, featureType: 'whatsapp_business_app_onboarding', sessionInfoVersion: '3' }
        });
    });

    function guardar(codigo, wabaId, phoneId) {
        decir('Guardando la conexión…'); boton.disabled = true;
        fetch(DESTINO, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': CSRF, 'Accept': 'application/json' },
            body: JSON.stringify({ code: codigo, waba_id: wabaId, phone_number_id: phoneId })
        })
        .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, c: j }; }); })
        .then(function (r) {
            boton.disabled = false;
            if (!r.ok || !r.c.ok) { decir(r.c.error || 'No se pudo guardar la conexión.', '#b91c1c'); return; }
            if (r.c.aviso) { decir(r.c.aviso, '#b45309'); return; }
            decir('✅ Conectado: ' + (r.c.numero || 'listo') + '. Recargando…', '#15803d');
            setTimeout(function () { location.reload(); }, 1600);
        })
        .catch(function () { boton.disabled = false; decir('Se cortó la conexión con el servidor. Probá de nuevo.', '#b91c1c'); });
    }
})();
</script>
@endif

</x-filament-panels::page>
