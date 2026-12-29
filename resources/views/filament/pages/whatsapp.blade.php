<x-filament-panels::page>

{{-- Los estilos y los scripts de esta pantalla están en whatsapp-cabeza y
     whatsapp-scripts (van una sola vez, no en cada actualización). --}}

@if(! $this->configurado())
    <div class="wa-aviso wa-aviso-mal">
        <b>Falta conectar el número.</b> El panel funciona y guarda todo, pero todavía no
        puede enviar ni recibir.
        @if(! (auth()->user()?->solo_chat ?? false))
            Se arregla en
            <a href="{{ \App\Filament\Pages\WhatsappConectar::getUrl() }}"
               style="text-decoration:underline;font-weight:700">Conectar WhatsApp</a>,
            en el menú de la izquierda. Es una sola vez.
        @else
            Avisale a Wil para que conecte el número; es cosa de un minuto.
        @endif
    </div>
@endif

{{-- El latido no es un $refresh: primero pregunta si cambió algo y, si no,
     no redibuja nada. Ver el comentario de latir() en la página.

     wa-despachar es la segunda mitad del envío: el servidor anota el mensaje,
     el navegador lo dibuja, y recién entonces se pide la llamada a Meta. Por
     eso el globo aparece al instante en vez de después de la espera. --}}
<div class="bc-velo" wire:ignore onclick="document.documentElement.classList.remove('wa--cajon')"></div>
@php $enVivo = \App\Services\PushEnVivo::activo(); @endphp
<div class="wa {{ $abierta ? 'wa--abierta' : '' }}" data-abierta="{{ $abierta }}" @if($enVivo) wire:poll.30s="latir" @else wire:poll.3s="latir" @endif
     x-on:wa-despachar.window="$wire.despachar($event.detail.id)">

    {{-- ═══ IZQUIERDA: las conversaciones ═══ --}}
    <div class="wa-col wa-izq">
        <div class="wa-top">

            {{-- Lo que quedó a medias, en un renglón.
                 El panel sabía las cuatro cosas por separado, cada una en su
                 pantalla. Juntas se leen de un vistazo, y cada número lleva a
                 su lista. Es para dejar de acordarse y empezar a mirar. --}}
            @php $pend = $this->pendientes(); @endphp

            {{-- Solo lo del circuito de las guías. "Sin responder" y "Sin leer"
                 estaban de más: la barra roja de cada conversación ya marca las
                 que esperan respuesta, y "Sin leer" ya vive en el carrusel de
                 filtros de abajo. Repetirlo acá gastaba un renglón de pantalla
                 para no decir nada nuevo. --}}
            {{-- "Sin guía" se quitó: era la etiqueta Pedidos contada de otra
                 forma, y esa ya está en el carrusel de abajo. Dos botones para
                 lo mismo no ayudan, confunden. --}}
            @if($pend['sin_enlace'])
                <div class="wa-pendientes">
                    @if($pend['sin_enlace'] && $this->enlaceCola())
                        <a href="{{ $this->enlaceCola() }}" class="wa-pend wa-pend-ambar"
                           title="Guías armadas a las que no les mandaste el enlace de rastreo">
                            <b>{{ $pend['sin_enlace'] }}</b> sin enlace
                        </a>
                    @endif

                    {{-- El botón de "revisar entregas" se quitó junto con el
                         vigilante automático: buscaba la guía por teléfono y en
                         un cliente que vuelve a pedir encontraba la anterior.
                         El paso a Entregados se hace a mano. --}}
                </div>
            @endif

            {{-- El buscador, y debajo los días — que solo aparecen al tocarlo.
                 Vivían fijos en el carrusel y ahí estorbaban: buscar por fecha
                 es algo que se hace de vez en cuando, no todo el día. Ahora se
                 muestran cuando ya estás en modo "buscar", que es cuando
                 sirven, y se esconden al salir.

                 focusin en el contenedor y no focus en el campo: así también
                 cuenta el foco que cae adentro de lo que dibuja Filament.
                 Y se cierra al tocar afuera, no al perder el foco — si se
                 cerrara al perderlo, tocar un día lo haría desaparecer antes
                 de que el toque llegue. --}}
            <div x-data="{ abierto: @js($filtroDia !== null) }"
                 x-on:focusin="abierto = true"
                 x-on:click.outside="abierto = @js($filtroDia !== null)">

                <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
                    <x-filament::input type="text" wire:model.live.debounce.400ms="buscar"
                        placeholder="Buscar nombre o número" />
                </x-filament::input.wrapper>

                <div class="wa-dias" x-show="abierto" x-cloak>
                    <span class="wa-dias-t">Con movimiento…</span>
                    {{-- Por horas hacia atrás, no por día del calendario: "24 h"
                         a las 7 de la mañana incluye lo de anoche. --}}
                    {{-- Solo lo que se usa: últimas 24 h y el día anterior. Para lo demás, el rango de horas. --}}
                    @foreach(['hoy' => 'Últimas 24 h', 'ayer' => 'Ayer (24 a 48 h)'] as $clave => $texto)
                        <button type="button" wire:click="filtrarDia('{{ $clave }}')"
                                wire:key="dia-{{ $clave }}"
                                class="wa-fil {{ $filtroDia === $clave ? 'on' : '' }}"
                                style="--c:#4aa3df"
                                aria-pressed="{{ $filtroDia === $clave ? 'true' : 'false' }}"
                                aria-label="Ver solo las conversaciones con movimiento {{ mb_strtolower($texto) }}">
                            {{ $texto }}
                        </button>
                    @endforeach

                    {{-- De una hora a otra, hora de El Salvador. "De 20:00 a
                         06:00" es de anoche a hoy (lo de la madrugada). --}}
                    <span class="wa-dias-t" style="display:block;margin-top:6px">Rango (de una hora a otra):</span>
                    <span style="display:inline-flex;gap:4px;align-items:center;flex-wrap:wrap">
                        <input type="time" wire:model="horaDesde" class="wa-fil" style="--c:#4aa3df;padding:2px 6px" aria-label="Desde la hora">
                        <span style="font-size:12px">a</span>
                        <input type="time" wire:model="horaHasta" class="wa-fil" style="--c:#4aa3df;padding:2px 6px" aria-label="Hasta la hora">
                        <button type="button" wire:click="filtrarRangoHoras"
                                class="wa-fil {{ $filtroDia === 'rango' ? 'on' : '' }}" style="--c:#4aa3df"
                                aria-pressed="{{ $filtroDia === 'rango' ? 'true' : 'false' }}">Ver</button>
                        @if($filtroDia === 'rango')
                            <button type="button" wire:click="filtrarDia('rango')" class="wa-fil" style="--c:#94a3b8" aria-label="Quitar el rango de horas">✕</button>
                        @endif
                    </span>
                </div>
            </div>

            {{-- Solo aparece si todavía no se dieron los permisos. Una vez
                 activados, se esconde solo. --}}
            <button type="button" id="wa-permiso" onclick="waPedirPermiso()"
                    class="wa-chip" style="display:none;margin-top:8px;width:100%">
                🔔 Activar avisos con sonido
            </button>

            {{-- Todos los filtros en un solo renglón que se desliza de derecha
                 a izquierda, en vez de apilarse hacia abajo. Los sin leer van
                 primero: es lo que uno busca al abrir el panel. --}}
            @php
                $etqs = $this->etiquetas();
                $cuentas = $this->cuentaEtiquetas();
                // 🔥 Calientes (motivo y botón Listo en la lista).
                $calientesLista = $soloCalientes ? $this->calientes() : [];
                $sinLeer = $this->cuantasSinLeer();
            @endphp

            {{-- Lo que vigila el JavaScript. Va acá adentro porque esta parte
                 se refresca sola cada 3 segundos.

                 data-n es el número que va en la pestaña del navegador.
                 data-ult es el que DISPARA el sonido: el id del último mensaje
                 que entró. Ver ultimoEntranteId() para por qué el contador no
                 servía de disparador. --}}
            <span id="wa-sinleer"
                  data-n="{{ $sinLeer }}"
                  data-ult="{{ $this->ultimoEntranteId() }}"
                  style="display:none"></span>

            {{-- El botón general del asistente: encendido contesta a todos los
                 clientes que escriban; apagado no contesta a nadie. Al apagarlo,
                 lo que tenía a medias pasa a la pestaña 🤖 Revisar. --}}
            @php $botOn = $this->asistenteGeneralEncendido(); @endphp
            <button type="button" wire:click="asistenteGeneralAlternar" wire:loading.attr="disabled"
                    wire:confirm="{{ $botOn ? '¿Apagar el asistente? Deja de contestar a todos, y los chats que tenía a medias pasan a 🤖 Revisar.' : '¿Encender el asistente? Va a contestar a los clientes que escriban (no entra en chats que el equipo esté atendiendo).' }}"
                    class="wa-fil on" style="--c:{{ $botOn ? '#16a34a' : '#e5695f' }};margin-top:8px;font-weight:700"
                    aria-pressed="{{ $botOn ? 'true' : 'false' }}">
                🤖 Asistente: {{ $botOn ? 'ENCENDIDO' : 'APAGADO' }}
            </button>

            {{-- 📢 Estado del día: qué producto publicaste en tu estado de
                 WhatsApp. Abajo, los que están activos ahora. --}}
            @php $estAct = $this->estadosActivos(); @endphp
            <button type="button" wire:click="abrirEstado" class="wa-fil {{ $estAct->isNotEmpty() ? 'on' : '' }}"
                    style="--c:#d97706;margin-top:8px;font-weight:700">
                📢 Estado del día{{ $estAct->isNotEmpty() ? ' (' . $estAct->count() . ')' : '' }}
            </button>
            @if($estAct->isNotEmpty())
                <div style="font-size:12px;color:var(--wa-suave);margin-top:4px">
                    📢 Hoy: {{ $estAct->map(fn ($e) => trim((string) $e->product->name))->implode(' · ') }}
                </div>
            @endif

            {{-- Se quitaron (Wil, 12/12): 🔊 Probar sonido, 📥 Descargar chats
                 (el respaldo de la PC ya baja todo), 📋 Agotados, 📣 Avisar y
                 🧠 Ejemplos. Las rutas siguen existiendo por si se necesitan. --}}

            <div class="wa-filtros">
                {{-- aria-pressed en los filtros: sin eso, un lector de pantalla
                     dice "Sin leer, botón" tanto si está puesto como si no. --}}
                {{-- 📦 Pedidos, primero de todo (Wil). Es la etiqueta con el papel
                     "pedido"; abajo, en la fila de etiquetas, ya no se repite. --}}
                @php
                    $etqPedido = $etqs->first(fn ($x) => ($x->rol ?? null) === 'pedido')
                        ?? $etqs->first(fn ($x) => mb_strtolower(trim((string) $x->nombre)) === 'pedidos');
                    // 📍 San Miguel, a la par de Pedidos (Wil). Abajo ya no se repite.
                    $etqSanMiguel = $etqs->first(fn ($x) => str_contains(mb_strtolower(trim((string) $x->nombre)), 'san miguel'));
                @endphp
                @foreach(array_filter([$etqPedido, $etqSanMiguel]) as $e)
                    <button type="button" wire:click="filtrarPor({{ $e->id }})"
                            wire:key="filtro-{{ $e->id }}"
                            class="wa-fil {{ $filtroEtiqueta === $e->id ? 'on' : '' }}"
                            style="--c:{{ $e->hex() }}"
                            aria-pressed="{{ $filtroEtiqueta === $e->id ? 'true' : 'false' }}">
                        {{ $e->nombre }}
                        @if(($cuentas[$e->id] ?? 0) > 0)
                            <span class="wa-fil-n">{{ $cuentas[$e->id] }}</span>
                        @endif
                    </button>
                @endforeach
                <button type="button" wire:click="alternarSinLeer"
                        class="wa-fil {{ $soloSinLeer ? 'on' : '' }}" style="--c:#e5695f"
                        aria-pressed="{{ $soloSinLeer ? 'true' : 'false' }}">
                    Sin leer
                    @if($sinLeer > 0)<span class="wa-fil-n">{{ $sinLeer }}</span>@endif
                </button>
                {{-- 🚨 En Sin leer: orden por urgencia (la IA leyó cada chat) o por llegada. --}}
                @if($soloSinLeer && $this->iaActiva())
                    <button type="button" wire:click="alternarOrdenSinLeer" class="wa-fil {{ $sinLeerPorIa ? 'on' : '' }}" style="--c:#dc2626"
                            title="Ordenar los sin leer por la urgencia que les puso la IA, o por orden de llegada">
                        {{ $sinLeerPorIa ? '🚨 Por urgencia' : '🕓 Por llegada' }}</button>
                @endif

                {{-- ☑ Marcar varios como leídos de una vez (sin abrirlos). --}}
                <button type="button" wire:click="alternarModoSeleccion"
                        class="wa-fil {{ $modoSeleccion ? 'on' : '' }}" style="--c:#2e9e6b"
                        aria-pressed="{{ $modoSeleccion ? 'true' : 'false' }}"
                        title="Marcar varios chats como leídos de una vez">☑ Marcar leídos</button>

                {{-- ✨ Sugerencias con IA: el interruptor general (solo para tu usuario). --}}
                @if($this->iaActiva())
                    <button type="button" wire:click="alternarIaGeneral"
                            class="wa-fil {{ $this->iaGeneral() ? 'on' : '' }}" style="--c:#8b5cf6"
                            aria-pressed="{{ $this->iaGeneral() ? 'true' : 'false' }}"
                            title="Encendido: al abrir un chat donde la clienta espera, la IA deja una respuesta sugerida en el cuadro (no envía nada)">
                        ✨ IA {{ $this->iaGeneral() ? 'encendida' : 'apagada' }}
                    </button>

                    {{-- 🚨 Urgentes según la IA: al entrar se revisan solos (y se abre
                         la ventana si hay); este botón la vuelve a abrir. --}}
                    {{-- La IA clasifica APARTE del panel (fetch a /chat/ia-clasificar):
                         así los clics no esperan a la IA. Al entrar lee todo lo que
                         falta; después, cada minuto, lo nuevo. Cuando termina una
                         tanda, el panel se refresca una vez para mostrar las etiquetas. --}}
                    <span wire:key="ia-urgentes-entrar" x-data
                          x-init="if (!window.bcIaClasif) { window.bcIaClasif = true; (async () => {
                              const url = '{{ route('chat.iaclasificar') }}';
                              const tanda = async (primera) => {
                                  let falta = -1, antes = -2, vueltas = 0, hizo = 0;
                                  while (falta !== 0 && falta !== antes && vueltas < 25) {
                                      antes = falta; vueltas++;
                                      try { const r = await (await fetch(url, {credentials: 'same-origin', headers: {'Accept': 'application/json'}})).json();
                                            falta = r.pendientes ?? 0; hizo += (r.clasificados ?? 0); } catch (e) { break; }
                                  }
                                  if (hizo > 0 || primera) { await $wire.revisarUrgentes(primera); }
                              };
                              await tanda(true);
                              setInterval(() => tanda(false), 60000);
                          })(); }" style="display:none"></span>
                    @php $nUrg = $this->cuantosUrgentes(); $nRank = count($this->urgentesIa()); @endphp
                    @if($nRank)
                        <button type="button" wire:click="abrirUrgentes" class="wa-fil {{ $nUrg ? 'on' : '' }}" style="--c:#dc2626"
                                title="Todos los chats que esperan respuesta, ordenados por la IA del más urgente al menos urgente">
                            🚨 Por urgencia{{ $nUrg ? ' · ' . $nUrg . ($nUrg === 1 ? ' urgente' : ' urgentes') : '' }}</button>
                    @endif
                @endif

                {{-- 🔥 Las que están por comprar y esperan respuesta: primero la
                     de más interés y la que más espera. El número cuenta las
                     🔥🔥🔥 (pegó orden, mandó datos, dice que lo quiere, pide el total). --}}
                @php $nCalientes = $this->cuantasCalientes(); @endphp
                {{-- ⭐ Prioridad: la lista que arma Claude leyendo los chats (desde la
                     computadora de Wil). Sale de acá el chat que ya contestaste. --}}
                {{-- ⭐ Ordenar con IA: lee los sin leer (modelo barato, por tandas) y
                     los agrupa en ⭐ Prioridad. Funciona también desde el teléfono. --}}
                @if($this->puedeOrdenarIa())
                    <button type="button" class="wa-fil" style="--c:#7c3aed" x-data="{ txt: '⭐ Ordenar con IA', yendo: false }"
                            x-bind:disabled="yendo" x-text="txt"
                            x-on:click="if (yendo) return; yendo = true; (async () => {
                                const url = '{{ route('chat.iaordenar') }}';
                                try {
                                    let r = await (await fetch(url + '?empezar=1', {credentials: 'same-origin', headers: {Accept: 'application/json'}})).json();
                                    if (r.error) { txt = '⚠️ ' + r.error; yendo = false; return; }
                                    let vueltas = 0;
                                    while (r.falta > 0 && vueltas < 40) {
                                        txt = '⭐ Leyendo ' + r.hechos + ' de ' + r.total + '…';
                                        r = await (await fetch(url, {credentials: 'same-origin', headers: {Accept: 'application/json'}})).json();
                                        vueltas++;
                                    }
                                    txt = '⭐ Listo (' + r.total + ')';
                                    await $wire.verPrioridad();
                                } catch (e) { txt = '⚠️ No se pudo, pruebe otra vez'; }
                                yendo = false;
                            })()">⭐ Ordenar con IA</button>
                @endif

                @php $nPri = count($this->prioridades()); @endphp
                @if($nPri || $soloPrioridad)
                    <button type="button" wire:click="alternarPrioridad"
                            class="wa-fil {{ $soloPrioridad ? 'on' : '' }}" style="--c:#7c3aed"
                            aria-pressed="{{ $soloPrioridad ? 'true' : 'false' }}"
                            title="Ordenados por Claude {{ $this->prioridadGenerada() ? '(' . $this->prioridadGenerada() . ')' : '' }}">
                        ⭐ Prioridad @if($nPri)<span class="wa-fil-n">{{ $nPri }}</span>@endif
                    </button>
                @endif

                <button type="button" wire:click="alternarCalientes"
                        class="wa-fil {{ $soloCalientes ? 'on' : '' }}" style="--c:#f97316"
                        aria-pressed="{{ $soloCalientes ? 'true' : 'false' }}"
                        title="Clientas por comprar que esperan respuesta">
                    🔥 Calientes
                    @if($nCalientes > 0)<span class="wa-fil-n">{{ $nCalientes }}</span>@endif
                </button>

                {{-- Acá iba el filtro "Sin responder". La barra roja al costado
                     de cada conversación ya dice lo mismo sin ocupar lugar en
                     el carrusel. El método alternarSinResponder() sigue vivo. --}}

                @foreach($etqs as $e)
                    @continue($etqPedido && $e->id === $etqPedido->id)
                    @continue($etqSanMiguel && $e->id === $etqSanMiguel->id)
                    <button type="button" wire:click="filtrarPor({{ $e->id }})"
                            wire:key="filtro-{{ $e->id }}"
                            class="wa-fil {{ $filtroEtiqueta === $e->id ? 'on' : '' }}"
                            style="--c:{{ $e->hex() }}"
                            aria-pressed="{{ $filtroEtiqueta === $e->id ? 'true' : 'false' }}">
                        {{ $e->nombre }}
                        @if(($cuentas[$e->id] ?? 0) > 0)
                            <span class="wa-fil-n">{{ $cuentas[$e->id] }}</span>
                        @endif
                    </button>
                @endforeach
            </div>

            {{-- 📥 Pasar a la cola de guías todos los de la pestaña puesta (la de OK.):
                 primero revisa y muestra qué sale y qué hay que mirar. --}}
            @if($filtroEtiqueta)
                <button type="button" wire:click="prepararLote" wire:loading.attr="disabled" wire:target="prepararLote"
                        class="wa-fil" style="--c:#16a34a;margin-top:8px;font-weight:700"
                        title="Revisa todas las órdenes de esta pestaña y las pasa a la cola de guías (Crear guías)">
                    <span wire:loading.remove wire:target="prepararLote">📥 Pasar a la cola todos los de esta pestaña</span>
                    <span wire:loading wire:target="prepararLote">⏳ Revisando las órdenes…</span>
                </button>
            @endif
        </div>

        {{-- ⚡ Si la lista no cambió, va vacía y el navegador se queda con la suya
             (ver listaIgual() en la página y morph.updating en los scripts). --}}
        @php $listaIgual = $this->listaIgual(); @endphp
        <div class="wa-lista" @if($listaIgual) data-igual="1" @endif>
            @unless($listaIgual)
            @if($modoSeleccion)
                <div class="wa-selbar">
                    <b>{{ count($seleccion) }} marcados</b>
                    <button type="button" class="wa-mini" wire:click="seleccionarTodos">Todos los de la lista</button>
                    <button type="button" class="wa-mini" wire:click="marcarSeleccionLeidos" @disabled(! count($seleccion))>✓ Marcar como leídos</button>
                    <button type="button" class="wa-mini" wire:click="alternarModoSeleccion">Cancelar</button>
                </div>
            @endif
            {{-- ⭐ Prioridad: limpiar de una vez los que la IA dejó sin apuro. --}}
            @if($soloPrioridad)
                @php $nSinApuro = count(array_filter($this->prioridades(), fn ($p) => (int) $p['nivel'] === 3)); @endphp
                <div class="wa-selbar">
                    <b>⭐ Ordenado {{ $this->prioridadGenerada() ? 'el ' . $this->prioridadGenerada() : '' }}</b>
                    @if($nSinApuro)
                        <button type="button" class="wa-mini" wire:click="leerSinApuro"
                                title="Saca de esta lista los ⚪ que no necesitan nada">✓ Quitar los ⚪ ({{ $nSinApuro }})</button>
                    @endif
                </div>
            @endif
            @forelse($this->conversaciones() as $c)
                {{-- ⭐ Títulos de grupo en la pestaña Prioridad. --}}
                @if($soloPrioridad && ($priG = $this->prioridades()[$c->id] ?? null) && ($priG['nivel'] ?? 0) !== ($priGrupoAnt ?? null))
                    @php $priGrupoAnt = $priG['nivel']; @endphp
                    <div style="padding:8px 13px 4px;font-size:12px;font-weight:800;letter-spacing:.02em;color:{{ [1 => '#dc2626', 2 => '#d97706', 3 => '#64748b'][$priG['nivel']] ?? '#64748b' }}">
                        {{ [1 => '🔴 URGENTES: ya deciden, pagan o reclaman', 2 => '🟠 IMPORTANTES: preguntas sin contestar', 3 => '⚪ SIN APURO'][$priG['nivel']] ?? '' }}
                    </div>
                @endif
                {{-- Esta fila era un <button>. Dejó de serlo para que el chinche
                     de fijar pueda ser un botón de verdad adentro: un botón
                     dentro de otro botón no es HTML válido y los navegadores
                     hacen cualquier cosa con él. Ahora es un div que se
                     comporta como botón — con rol y con teclado, para que siga
                     funcionando sin ratón. --}}
                <div wire:click="{{ $modoSeleccion ? 'alternarSeleccion(' . $c->id . ')' : 'abrir(' . $c->id . ')' }}" wire:key="conv-{{ $c->id }}"
                     role="button" tabindex="0"
                     x-on:keydown.enter.prevent="$wire.abrir({{ $c->id }})"
                     x-on:keydown.space.prevent="$wire.abrir({{ $c->id }})"
                     class="wa-item {{ $abierta === $c->id ? 'on' : '' }} {{ $c->fijada() ? 'fijo' : '' }}">

                    @if($modoSeleccion)
                        <input type="checkbox" class="wa-selchk" tabindex="-1" aria-label="Seleccionar el chat de {{ $c->titulo() }}"
                               @checked(in_array($c->id, $seleccion, true)) style="pointer-events:none">
                    @endif
                    <span class="wa-hora">{{ $c->horaUltimo() }}</span>

                    <span class="wa-nom">
                        {{-- .stop para que fijar no abra también la conversación. --}}
                        <button type="button"
                                class="wa-clavo {{ $c->fijada() ? 'on' : '' }}"
                                wire:click.stop="fijar({{ $c->id }})"
                                aria-pressed="{{ $c->fijada() ? 'true' : 'false' }}"
                                aria-label="{{ $c->fijada() ? 'Soltar' : 'Fijar arriba' }} el chat de {{ $c->titulo() }}"
                                title="{{ $c->fijada() ? 'Soltar este chat de arriba' : 'Fijar este chat arriba' }}"><span aria-hidden="true">📌</span></button>
                        {{ $c->titulo() }}
                        @if(! empty($c->entregar_el))<span title="Pedido para el {{ \App\Filament\Pages\Whatsapp::nombreDia(\Carbon\Carbon::parse($c->entregar_el)) }}">📅</span>@endif
                        @if($c->sin_leer > 0)<span class="wa-pin">{{ $c->sin_leer }}</span>
                            {{-- Solo en la computadora: marcarlo leído sin entrar. --}}
                            <button type="button" class="wa-leido" wire:click.stop="marcarLeida({{ $c->id }})"
                                    title="Marcar como leído sin abrir el chat"
                                    aria-label="Marcar como leído el chat de {{ $c->titulo() }}">✓ Leído</button>
                        @endif
                    </span>

                    @if($c->subtitulo())
                        <div class="wa-apodo">{{ $c->subtitulo() }}</div>
                    @endif

                    {{-- ⭐ Por qué está en la lista de prioridad y "✓ Hecho". --}}
                    @if($soloPrioridad && ($pri = $this->prioridades()[$c->id] ?? null))
                        @php $priCol = [1 => '#dc2626', 2 => '#d97706', 3 => '#64748b'][$pri['nivel']] ?? '#64748b'; @endphp
                        <div style="display:flex;gap:6px;align-items:flex-start;font-size:12px;line-height:1.35;margin-top:3px;color:{{ $priCol }}">
                            <b style="white-space:nowrap">{{ $pri['nivel'] === 1 ? '🔴' : ($pri['nivel'] === 2 ? '🟠' : '⚪') }}</b>
                            <span style="flex:1">{{ $pri['motivo'] }}</span>
                            <button type="button" class="wa-cal-listo" wire:click.stop="prioridadHecho({{ $c->id }})"
                                    title="Sacarlo de la lista">✓ Hecho</button>
                        </div>
                    @endif

                    {{-- 🚨 Lo que leyó la IA en este chat (solo el administrador lo ve). --}}
                    @php $iaL = $this->iaMapaLista()[$c->id] ?? null; @endphp
                    @if($iaL)
                        @php $iaCol = ['alta' => '#dc2626', 'media' => '#d97706', 'baja' => '#94a3b8'][$iaL['nivel']] ?? '#94a3b8'; @endphp
                        <div style="font-size:11.5px;line-height:1.35;margin-top:2px;color:{{ $iaCol }}" title="La IA leyó este chat">
                            <b>{{ $iaL['nivel'] === 'alta' ? '🔴' : ($iaL['nivel'] === 'media' ? '🟠' : '⚪') }} {{ $iaL['urgencia'] }}/10 · {{ $iaL['categoria'] }}</b>
                            <span style="opacity:.85">— {{ \Illuminate\Support\Str::limit($iaL['motivo'], 70) }}</span>
                        </div>
                    @endif

                    {{-- En 🔥 Calientes: por qué está acá y "✓ Listo" para sacarlo
                         sin responder (ya corregiste el cobro, ya lo viste).
                         Vuelve solo si la clienta escribe algo caliente nuevo. --}}
                    @if($soloCalientes && isset($calientesLista[$c->id]))
                        <div class="wa-cal">
                            <span>{{ $calientesLista[$c->id]['puntos'] >= 4 ? '💳' : str_repeat('🔥', min(3, $calientesLista[$c->id]['puntos'])) }}
                                {{ $calientesLista[$c->id]['motivo'] }}</span>
                            <button type="button" class="wa-cal-listo" wire:click.stop="calienteListo({{ $c->id }})"
                                    title="Sacarlo de Calientes sin responder"
                                    aria-label="Sacar de Calientes el chat de {{ $c->titulo() }}">✓ Listo</button>
                        </div>
                    @endif

                    {{-- Los dos mensajes de antes del último (solo en pantalla
                         ancha): de qué va la plática sin entrar al chat. --}}
                    @if($c->relationLoaded('historial') && $c->historial->isNotEmpty())
                        <div class="wa-hist">
                            @foreach($c->historial as $h)
                                @php
                                    $hTexto = trim((string) $h->texto);
                                    $hMedia = match ($h->tipo) {
                                        'image' => '📷 Foto', 'audio', 'voice' => '🎤 Audio', 'video' => '🎬 Video',
                                        'document' => '📄 Documento', 'sticker' => 'Sticker', default => '',
                                    };
                                    $hQuien = $h->direccion === 'entrante' ? 'Cliente' : ($h->automatico ? '🤖' : 'Vos');
                                @endphp
                                <div class="wa-hist-l {{ $h->direccion === 'entrante' ? 'cli' : 'yo' }}">
                                    <b>{{ $hQuien }}:</b>
                                    {{ $hMedia !== '' && ($hTexto === '' || $h->tipo !== 'text') ? $hMedia . ($hTexto !== '' ? ' · ' : '') : '' }}{{ \Illuminate\Support\Str::limit(preg_replace('/\s+/u', ' ', $hTexto), 140) }}
                                </div>
                            @endforeach
                        </div>
                    @endif

                    {{-- Las palomitas delante de la vista previa cuentan la
                         historia de un vistazo: si están, ya contestaste. --}}
                    <div class="wa-prev {{ $c->sinResponder() ? 'wa-prev-debo' : '' }}">
                        @if($c->marcaUltimo())
                            <span class="wa-check" style="color:{{ $c->colorUltimo() }}">{{ $c->marcaUltimo() }}</span>
                        @endif
                        {{ $c->ultimo_texto ?: '—' }}
                    </div>

                    @if($c->etiquetas->count())
                        <div class="wa-marcas">
                            @foreach($c->etiquetas as $e)
                                <span class="wa-marca" style="background:{{ $e->hex() }}">{{ $e->nombre }}</span>
                            @endforeach
                        </div>
                    @endif

                    @if($c->agente)
                        <div class="wa-quien" style="color:{{ $c->agente->colorAgente() }}">
                            ● {{ $c->agente->name }}
                        </div>
                    @endif
                </div>
            @empty
                <div style="padding:24px 14px;color:var(--wa-suave);font-size:13px;text-align:center">
                    No hay conversaciones todavía.<br>
                    Van a aparecer solas cuando alguien escriba.
                </div>
            @endforelse

            {{-- La lista carga de 60 en 60: así se sabe que hay más abajo. --}}
            @php $totalLista = $this->totalConversaciones(); $vistos = min($limiteLista, $totalLista); @endphp
            @if($totalLista > 0)
                <div style="padding:12px 14px 18px;text-align:center;font-size:12.5px;color:var(--wa-suave)">
                    Mostrando {{ $vistos }} de {{ $totalLista }} chats
                    @if($totalLista > $limiteLista)
                        <br>
                        <button type="button" wire:click="verMasChats" wire:loading.attr="disabled" wire:target="verMasChats"
                                class="wa-fil" style="margin-top:8px">
                            <span wire:loading.remove wire:target="verMasChats">⬇️ Ver {{ min(60, $totalLista - $limiteLista) }} más</span>
                            <span wire:loading wire:target="verMasChats">Cargando…</span>
                        </button>
                    @endif
                </div>
            @endif
            @endunless
        </div>
    </div>

    {{-- ═══ DERECHA: el chat ═══ --}}
    <div class="wa-col wa-der">
        @php $conv = $this->conversacion(); @endphp

        @if(! $conv)
            <div class="wa-vacio">Elegí una conversación de la izquierda para empezar.</div>
        @else
            @php $resp = $this->respuestas(); @endphp

            {{-- Una sola fila con todo, que se desliza de derecha a izquierda.
                 Antes eran tres renglones: datos, botones y pestañas. --}}
            <div class="wa-cab">
                {{-- El de volver va PRIMERO y se queda clavado a la izquierda
                     (ver .wa-atras en el CSS). La fila se desliza; este no.
                     Era el único botón del que dependés para salir, y se
                     perdía de vista justo cuando estabas corriendo la fila
                     para buscar una pestaña.

                     La flecha ← de antes era el carácter de texto pelado: se
                     ve de un grosor distinto en cada teléfono y queda flaca al
                     lado de los emojis. Esta es dibujada, con las puntas
                     redondeadas, y hereda el color y el grosor que le
                     pongamos. --}}
                <button type="button" class="wa-volver wa-atras" wire:click="cerrarChat"
                        aria-label="Volver a la lista de conversaciones"
                        title="Volver a la lista"><svg viewBox="0 0 24 24" width="21" height="21"
                        fill="none" stroke="currentColor" stroke-width="2.3"
                        stroke-linecap="round" stroke-linejoin="round"
                        aria-hidden="true"><path d="M15 5 8 12l7 7"/></svg></button>

                {{-- Sin botón para entrar al pedido: se llega procesando una
                     orden del chat, que es el único camino que tiene sentido.
                     El de volver solo aparece cuando estás adentro. --}}
                @if($pestana === 'pedido')
                    <button type="button" class="wa-tab on" wire:click="verPestana('chat')"
                            title="Volver a la conversación">💬</button>
                @endif

                {{-- Acá iba un botón de pantalla completa. Se quitó cuando el
                     cuadro de escribir empezó a encogerse solo y el chat a
                     anclarse con el teclado: el espacio que el botón peleaba ya
                     lo tenemos sin pedirlo. --}}

                {{-- Fijar va acá y no en la lista: cada fila de la lista ya es
                     un botón entero, y un botón adentro de otro no se puede.
                     Acá además se fija el chat que estás leyendo, que es el
                     momento en que uno se da cuenta de que lo quiere a mano. --}}
                {{-- aria-label y no solo title: el title lo lee el mouse, no el
                     lector de pantalla ni el teléfono. aria-pressed dice si
                     está puesto, que es media información del botón. --}}
                <button type="button" class="wa-volver wa-fijar {{ $conv->fijada() ? 'on' : '' }}"
                        wire:click="fijar({{ $conv->id }})"
                        aria-pressed="{{ $conv->fijada() ? 'true' : 'false' }}"
                        aria-label="{{ $conv->fijada() ? 'Soltar este chat de arriba de la lista' : 'Fijar este chat arriba de la lista' }}"
                        title="{{ $conv->fijada() ? 'Soltar este chat de arriba' : 'Fijar este chat arriba de la lista' }}"><span aria-hidden="true">📌</span></button>

                {{-- Copiar el número en 4x4, con el espacio en medio.
                     Así es exactamente como quedó guardado en Sistrack —el
                     Excel lo manda así en la columna NOMBRE— y pegándolo con
                     el mismo formato el buscador de ellos lo encuentra de una.
                     Sin el espacio no calza y hay que ponerlo a mano. --}}
                <button type="button" class="wa-volver wa-copia"
                        data-copiar="{{ $conv->telefonoLegible() }}"
                        onclick="waCopiar(this)"
                        aria-label="Copiar el número {{ $conv->telefonoLegible() }}"
                        title="Copiar el número del cliente"><span aria-hidden="true">📋</span></button>

                @if($editandoAlias)
                    <div class="wa-alias-edit">
                        <input type="text" class="wa-in" wire:model="aliasTexto"
                               placeholder="Ej: Marta San Miguel" autofocus
                               wire:keydown.enter.prevent="guardarAlias">
                        <x-filament::button size="xs" wire:click="guardarAlias">Guardar</x-filament::button>
                        <button type="button" class="wa-mini" wire:click="cancelarAlias">✕</button>
                    </div>
                @else
                <div class="wa-nombre-col" style="flex:1;min-width:110px">
                    <div style="font-weight:800;font-size:15px">{{ $conv->titulo() }}</div>

                    <div style="font-size:12px;color:var(--wa-suave)">
                        <button type="button" class="wa-alias-btn {{ $conv->nombrePropio() ? 'on' : '' }}"
                                wire:click="editarAlias"
                                title="{{ $conv->nombrePropio() ? 'Cambiar el nombre' : 'Ponerle un nombre a este contacto' }}">
                            {{ $conv->subtitulo() ?: '✏️ Ponerle nombre' }}
                        </button>
                        @if($pestana === 'chat')
                            @if($conv->ventanaAbierta())
                                · <span class="wa-eti wa-eti-ok">Puede responder · {{ $conv->ventanaLegible() }}</span>
                            @else
                                · <span class="wa-eti wa-eti-mal">Ventana cerrada</span>
                            @endif
                            {{-- 💳 Pagó por transferencia: la foto de su etiqueta sale
                                 con "Ya está cancelado ✅" en vez del monto. --}}
                            · <button type="button" class="wa-alias-btn" wire:click="marcarYaPago"
                                      wire:confirm="¿Este cliente ya pagó (transferencia)? La foto de su etiqueta va a decir «Ya está cancelado» en vez del monto a cobrar."
                                      title="Ya pagó por transferencia: la foto de la etiqueta sale sin monto a cobrar">💳 Ya pagó</button>
                        @endif
                    </div>
                </div>
                @endif

                {{-- 📦 Cómo van los paquetes (Wil): bodega · ruta · entregados hoy.
                     Tocarlo abre Seguimiento Express con la lista completa. --}}
                @php $env = $this->resumenEnvios(); @endphp
                <a href="{{ \App\Filament\Pages\SeguimientoExpress::getUrl() }}" target="_blank" class="wa-envios"
                   title="Paquetes de Express de los últimos 30 días{{ $env['cuando'] ? ' · actualizado hace ' . $env['cuando'] : '' }}. Tocá para ver la lista.">
                    <span class="wa-env b">🏬 Bodega <b>{{ $env['bodega'] }}</b></span>
                    <span class="wa-env r">🚚 En ruta <b>{{ $env['ruta'] }}</b></span>
                    <span class="wa-env e">✅ Entregados hoy <b>{{ $env['hoy'] }}</b></span>
                    @if($env['incid'] > 0)<span class="wa-env i">⚠️ Incidencias <b>{{ $env['incid'] }}</b></span>@endif
                </a>

                {{-- El chat se toma solo al contestar, así que no hay botones
                     para eso. Pero el aviso de que ya lo está atendiendo otro
                     se ve siempre: enterarse tarde es justo lo que hay que
                     evitar cuando son tres personas en el mismo número. --}}
                @if($conv->agente_id && $conv->agente_id !== auth()->id())
                    <span class="wa-eti wa-eti-mal">
                        Atiende {{ $conv->agente?->name }}
                    </span>
                @endif

                {{-- El botón verde "Orden de envío" se quitó (Wil, 29/11). La función
                     plantillaOrden() sigue en Whatsapp.php por si se vuelve a poner. --}}

                {{-- Las etiquetas van acá mismo, en la fila que ya se desliza.
                     Antes estaban detrás de un botón: eran dos toques para
                     algo que se hace veinte veces al día. --}}
                @if($pestana !== 'pedido')
                    @foreach($etqs as $e)
                        @php $puesta = $conv->etiquetas->contains($e->id); @endphp
                        <button type="button" wire:click="alternarEtiqueta({{ $e->id }})"
                                wire:key="etq-{{ $conv->id }}-{{ $e->id }}"
                                class="wa-etq {{ $puesta ? 'on' : '' }}"
                                style="--c:{{ $e->hex() }}"
                                title="{{ $puesta ? 'Quitar' : 'Poner' }} «{{ $e->nombre }}»">
                            {{ $puesta ? '✓' : '+' }} {{ $e->nombre }}
                        </button>
                    @endforeach
                    {{-- Quién puso o quitó cada etiqueta, y por qué. --}}
                    <button type="button" class="wa-etq" style="--c:#94a3b8" wire:click="$toggle('verHistorial')"
                            title="Historial de etiquetas de este chat">🕓 Historial</button>
                    @if($this->iaActiva())
                        @php $iaM = $this->iaModoChat(); @endphp
                        {{-- "✨ Sugerir" se pasó al lado de Enviar (en el teléfono quedaba muy arriba). --}}
                        <button type="button" class="wa-etq {{ $iaM !== 'auto' ? 'on' : '' }}" style="--c:#8b5cf6"
                                wire:click="ponerIaChat('{{ $iaM === 'auto' ? 'si' : ($iaM === 'si' ? 'no' : 'auto') }}')"
                                title="En este chat: Automático (sigue el interruptor general) → Siempre → Nunca">
                            ✨ Este chat: {{ $iaM === 'si' ? 'siempre' : ($iaM === 'no' ? 'nunca' : 'automático') }}
                        </button>
                    @endif
                @endif
            </div>

            @if($verHistorial)
                @php $hist = $this->historialEtiquetas(); @endphp
                <div class="wa-hist">
                    <div class="wa-hist-cab"><b>🕓 Historial de etiquetas</b>
                        <button type="button" class="wa-mini" wire:click="$set('verHistorial', false)">Cerrar</button></div>
                    @forelse($hist as $h)
                        <div class="wa-hist-fila">
                            <span class="wa-hist-cuando">{{ $h['cuando'] }}</span>
                            <span><b>{{ $h['accion'] }} «{{ $h['etiqueta'] }}»</b> · {{ $h['quien'] }}
                                @if($h['motivo'] !== '')<br><i>{{ $h['motivo'] }}</i>@endif</span>
                        </div>
                    @empty
                        <div class="wa-hist-fila">Todavía no hay cambios anotados (se empezó a anotar el 29/11).</div>
                    @endforelse
                </div>
            @endif

            {{-- 📅 Pedido para otro día: cuándo lo quiere recibir y cuándo hay que mandarlo. --}}
            @if(! empty($conv->entregar_el))
                @php
                    $fEnt = \Carbon\Carbon::parse($conv->entregar_el, 'America/El_Salvador');
                    $fMan = \App\Services\Etiquetado::mandarEl($fEnt);
                    $tardeEnt = $fMan->lt(now('America/El_Salvador')->startOfDay());
                @endphp
                <div class="wa-entrega {{ $tardeEnt ? 'tarde' : '' }}">
                    <span>📅 Lo quiere recibir el <b>{{ \App\Filament\Pages\Whatsapp::nombreDia($fEnt) }}</b> · mandarlo el <b>{{ \App\Filament\Pages\Whatsapp::nombreDia($fMan) }}</b>
                        @if($tardeEnt) · <b>¡se pasó!</b> @endif
                        @if($conv->entregar_nota)<br><i>«{{ \Illuminate\Support\Str::limit($conv->entregar_nota, 110) }}»</i>@endif</span>
                    <span style="display:flex;gap:6px;flex:none">
                        <button type="button" class="wa-mini" wire:click="quitarEntrega" title="Ya se hizo su guía o ya salió">✓ Ya salió</button>
                        <button type="button" class="wa-mini" wire:click="quitarEntrega" title="No es un pedido para esa fecha">✕ Quitar</button>
                    </span>
                </div>
            @endif

            {{-- ═══ El asistente de ventas en este chat ═══
                 Solo aparece en los chats donde puede atender (mientras se
                 prueba, solo en los números de prueba). Dice qué está haciendo
                 y deja apagarlo, encenderlo o empezar de cero. --}}
            @php $bot = $pestana === 'chat' ? $this->asistenteEnChat() : null; @endphp

            @if($bot)
                <div class="wa-bot {{ $bot['clase'] }}">
                    <span class="wa-bot-txt">
                        🤖 <b>Asistente:</b> {{ $bot['estado'] }}
                        @if($bot['paso']) · paso {{ $bot['paso'] }} @endif
                        @if($bot['motivo']) · <i>{{ $bot['motivo'] }}</i> @endif
                    </span>

                    <span class="wa-bot-btns">
                        @if($bot['encendido'])
                            <button type="button" class="wa-mini" wire:click="asistenteApagar">Apagar</button>
                        @else
                            <button type="button" class="wa-mini" wire:click="asistenteEncender">Encender</button>
                        @endif

                        @if($bot['prueba'])
                            <button type="button" class="wa-mini" wire:click="asistenteReiniciar"
                                    wire:confirm="¿Empezar la prueba de cero? Se borra lo que el asistente llevaba anotado y se quitan las etiquetas de pedido de este chat.">
                                Reiniciar prueba
                            </button>
                        @endif
                    </span>
                </div>
            @endif

            {{-- La ficha del cliente (📍 municipio · Nª compra) se quitó: Wil no la usaba. --}}

            @if($pestana === 'chat')
            {{-- Los mensajes fijados del chat (la dirección, lo que pidió, un
                 acuerdo): tocar uno lleva hasta él. Solo se ven en el panel. --}}
            @php $fijados = $this->mensajesFijados(); @endphp
            @if($fijados->isNotEmpty())
                <div class="wa-fijados" aria-label="Mensajes fijados">
                    @foreach($fijados as $fm)
                        <div class="wa-fijado" wire:key="fij-{{ $fm->id }}">
                            <span aria-hidden="true">📌</span>
                            <span class="wa-fijado-txt" role="button" tabindex="0" title="Ir al mensaje"
                                  x-data
                                  x-on:click="waIrA({{ $fm->id }}, $wire)"
                                  x-on:keydown.enter.prevent="waIrA({{ $fm->id }}, $wire)">
                                <span class="wa-fijado-quien">{{ $fm->esDelCliente() ? $conv->titulo() : 'Vos' }}:</span>{{ $fm->resumen(120) }}
                            </span>
                            <button type="button" class="wa-fijado-x" wire:click="fijarMensaje({{ $fm->id }})"
                                    aria-label="Soltar este mensaje fijado" title="Soltar">✕</button>
                        </div>
                    @endforeach
                </div>
            @endif
            <div class="wa-chat" data-conv="{{ $abierta }}">
                @php $diaAnterior = null; $losMensajes = $this->mensajes(); @endphp

                {{-- Se cargan los últimos 50: los de antes, con este botón. --}}
                @if($this->hayAnteriores($losMensajes->count()))
                    <div style="text-align:center;margin:4px 0 10px">
                        <button type="button" class="wa-fil" style="--c:#94a3b8"
                                wire:click="verAnteriores({{ (int) optional($losMensajes->first())->id }})"
                                wire:loading.attr="disabled" wire:target="verAnteriores">
                            <span wire:loading.remove wire:target="verAnteriores">⬆️ Ver mensajes anteriores</span>
                            <span wire:loading wire:target="verAnteriores">Cargando…</span>
                        </button>
                    </div>
                @endif

                @forelse($losMensajes as $m)
                    {{-- La fecha va en una separación entre días, no pegada a
                         cada globo. Repetirla en los veinte mensajes de un
                         mismo día es ruido: lo que uno necesita saber es dónde
                         empieza cada día, y eso se ve una sola vez.

                         Es como lo hace WhatsApp, y no por copiarlo: en una
                         conversación larga la fecha solo importa cuando
                         cambia. --}}
                    @if($m->diaClave() !== $diaAnterior)
                        @php $diaAnterior = $m->diaClave(); @endphp
                        <div class="wa-dia"><span>{{ $m->diaLegible() }}</span></div>
                    @endif

                    @php
                        $clase = $m->esDelCliente() ? 'wa-suyo'
                               : ($m->estado === 'fallido' ? 'wa-mal'
                               : ($m->automatico ? 'wa-auto' : 'wa-mio'));

                        // Todavía en camino: se dibuja apagado hasta que Meta
                        // confirme. Es el globo que aparece al instante.
                        if ($m->estado === 'enviando') $clase .= ' wa-yendo';
                    @endphp

                    <div class="wa-glo {{ $clase }}" wire:key="msg-{{ $m->id }}" id="wa-msg-{{ $m->id }}">
                        @php $cita = $m->citado(); @endphp
                        @if($cita)
                            {{-- Tocar la cita lleva al mensaje original, como en
                                 WhatsApp. Si es viejo y no está cargado, se
                                 cargan más mensajes hasta llegar a él. --}}
                            <div class="wa-cita wa-cita-ir" role="button" tabindex="0"
                                 title="Ir al mensaje"
                                 x-data
                                 x-on:click.stop="waIrA({{ $cita->id }}, $wire)"
                                 x-on:keydown.enter.prevent="waIrA({{ $cita->id }}, $wire)">
                                <div class="wa-cita-q">{{ $cita->esDelCliente() ? $conv->titulo() : 'Vos' }}</div>
                                {{ $cita->resumen() }}
                            </div>
                        @elseif($m->direccion === 'entrante' && filled($m->responde_a))
                            {{-- Responde a algo que no está en el chat: casi
                                 seguro a un estado de WhatsApp. --}}
                            <div class="wa-cita" title="Respondió a algo que no está en este chat (casi seguro, a tu estado)">
                                <div class="wa-cita-q">📢 Respondió a un estado</div>
                            </div>
                        @endif

                        @if($m->esAudio())
                            @if($m->url())
                                <audio class="wa-audio" controls preload="none" src="{{ $m->url() }}"></audio>
                            @endif
                            @if(filled($m->texto))
                                <div class="wa-dicho">🎙️ Lo que dijo</div>
                            @else
                                <i style="opacity:.7">🎙️ Nota de voz — no se pudo pasar a texto</i>
                            @endif
                        @elseif($m->tipo === 'video' && $m->url())<video class="wa-video" controls preload="none" src="{{ $m->url() }}" style="max-width:260px;border-radius:10px;display:block"></video>
                        @elseif($m->url())<a href="{{ $m->url() }}" target="_blank" rel="noopener"><img src="{{ $m->url() }}" alt="Imagen del cliente" loading="lazy" decoding="async"></a>@elseif($m->tipo === 'image' && filled($m->media_id))<button type="button" class="wa-bajar" wire:click="bajarImagen({{ $m->id }})" wire:loading.attr="disabled">🖼️ Ver la imagen</button>@elseif($m->tipo !== 'text')<i style="opacity:.7">[{{ $m->tipo }}]</i>@endif

                        {{-- El texto va en su propio elemento y pegado a las llaves:
                             el globo respeta los saltos de línea, así que cualquier
                             espacio o sangría de la plantilla se dibujaría tal cual. --}}
                        {{-- Va sin escapar porque textoHtml() ya escapó todo a
                             mano antes de armar los enlaces. Ver el comentario
                             del método: el orden es escapar y después enlazar. --}}
                        @if(filled($m->texto))<div class="wa-txt">{!! $m->textoHtml() !!}</div>@endif

                        <div class="wa-pie">
                            @php $deQuien = $m->esDelCliente() ? 'del cliente' : 'tuyo'; @endphp

                            @if(filled($m->wa_message_id))
                                {{-- Al tocarlo, el cursor queda listo en el cuadro de
                                     escribir: en el mismo toque (así el teléfono
                                     abre el teclado) y otra vez al redibujar. --}}
                                <button type="button" class="wa-resp-btn"
                                        wire:click="responderA({{ $m->id }})"
                                        onclick="window.waEnfocar && window.waEnfocar()"
                                        aria-label="Responder a este mensaje {{ $deQuien }} de las {{ $m->hora() }}"
                                        title="Responder a este mensaje"><span aria-hidden="true">↩</span></button>
                            @endif

                            @if(filled($m->texto))
                                {{-- Copiar: el texto viaja en un atributo, no en el
                                     JavaScript, así Livewire lo refresca solo cuando
                                     el mensaje cambia. --}}
                                <button type="button" class="wa-resp-btn"
                                        data-copiar="{{ $m->texto }}"
                                        onclick="waCopiar(this)"
                                        aria-label="Copiar el texto de este mensaje"
                                        title="Copiar este texto"><span aria-hidden="true">📋</span></button>

                                {{-- Traerlo al cuadro de escribir. Es lo que uno
                                     quiere de verdad cuando se le fue una letra:
                                     corregir y mandar de nuevo. --}}
                                <button type="button" class="wa-resp-btn"
                                        wire:click="reusar({{ $m->id }})"
                                        aria-label="Traer este texto al cuadro para corregirlo y mandarlo de nuevo"
                                        title="Traerlo abajo para corregirlo y mandarlo de nuevo"><span aria-hidden="true">✏️</span></button>
                            @endif

                            {{-- 📌 Fijarlo arriba del chat (solo en el panel). --}}
                            @if(\App\Filament\Pages\Whatsapp::hayMensajesFijados())
                                <button type="button" class="wa-resp-btn {{ $m->fijado_at ? 'on' : '' }}"
                                        wire:click="fijarMensaje({{ $m->id }})"
                                        aria-pressed="{{ $m->fijado_at ? 'true' : 'false' }}"
                                        aria-label="{{ $m->fijado_at ? 'Soltar' : 'Fijar arriba del chat' }} este mensaje"
                                        title="{{ $m->fijado_at ? 'Soltar este mensaje' : 'Fijar este mensaje arriba del chat' }}"><span aria-hidden="true">📌</span></button>
                            @endif

                            {{-- La fecha completa en el title: la separación de
                                 arriba dice de qué día es, pero si estás a
                                 mitad de una conversación larga ya la pasaste.
                                 Con esto se consulta sin subir. --}}
                            <span title="{{ $m->fechaYHora() }}">{{ $m->hora() }}</span>
                            @if(! $m->esDelCliente())
                                · <b style="color:{{ $m->colorFirma() }}">{{ $m->firma() }}</b>
                                <span class="wa-check" style="color:{{ $m->colorEstado() }}"
                                      title="{{ $m->queSignifica() }}">{{ $m->marcaEstado() }}</span>
                            @endif
                        </div>

                        {{-- Alineado a la IZQUIERDA y con quiebre de palabra.
                             El pie normal va a la derecha porque ahí solo hay
                             una hora y tres íconos; un motivo de error es una
                             frase, y a la derecha se lee mal y se corta contra
                             el borde del globo. --}}
                        @if($m->estado === 'fallido' && $m->error)
                            <div class="wa-pie" style="opacity:1;text-align:left;
                                        line-height:1.4;margin-top:5px;
                                        white-space:normal;overflow-wrap:anywhere">⚠ {{ $m->error }}</div>

                            {{-- Volver a mandar el mismo mensaje sin escribirlo de
                                 nuevo. Casi siempre es un corte de conexión con
                                 Meta que al segundo intento pasa. --}}
                            @if($m->tipo === 'text' || ($m->tipo === 'image' && str_starts_with((string) $m->media_ruta, 'http')))
                                <button type="button" class="wa-mini" style="margin-top:6px"
                                        wire:click="reintentarEnvio({{ $m->id }})"
                                        wire:loading.attr="disabled">↻ Volver a mandar</button>
                            @endif
                        @endif

                        {{-- ✏️ El "Tu pedido" lleva el enlace de rastreo con el número de
                             la guía (rastreo?e=123-…): de acá se salta directo a
                             corregir ese envío en Guías (Wil). --}}
                        @if($m->direccion === 'saliente' && ! (auth()->user()?->solo_chat ?? false) && preg_match('/rastreo\?e=(\d+)-[a-f0-9]{8}/', (string) $m->texto, $mEnv))
                            <a class="wa-procesar" style="display:block;text-align:center;text-decoration:none"
                               href="{{ \App\Filament\Pages\CrearGuia::getUrl(['editar' => (int) $mEnv[1]]) }}">
                                ✏️ Editar este envío
                            </a>
                        @endif

                        {{-- ➕ Tarjeta del catálogo (producto/ID?t=TALLA): al pedido con
                             presentación, talla y precio, sin escribirlos (Wil). --}}
                        @if($m->direccion === 'saliente' && preg_match('~/producto/\d+~', (string) $m->texto) && preg_match('/precio:/iu', (string) $m->texto))
                            <button type="button" class="wa-procesar" style="background:#1d4ed8"
                                    wire:click="tarjetaAlPedido({{ $m->id }})" wire:loading.attr="disabled">
                                ➕ Al pedido
                            </button>
                        @endif

                        {{-- Si el mensaje parece una orden de envío, se puede
                             procesar sin salir de acá. --}}
                        @if(\App\Services\Etiquetado::pareceOrden($m->texto))
                            <button type="button" class="wa-procesar"
                                    wire:click="procesarOrden({{ $m->id }})">
                                📦 Procesar esta orden
                            </button>
                        @endif

                        {{-- La reacción del cliente a este mensaje, como en WhatsApp. --}}
                        @if(filled($m->reaccion ?? null))
                            <span class="wa-reac" title="Reacción del cliente">{{ $m->reaccion }}</span>
                        @endif
                    </div>
                @empty
                    <div class="wa-vacio">Todavía no hay mensajes en esta conversación.</div>
                @endforelse
            </div>

            <div class="wa-abajo {{ $cajaGrande ? 'wa--caja-grande' : '' }} {{ trim($texto) !== '' ? 'wa--con-texto' : '' }}">
                @if($conv->ventanaAbierta())
                    @php $citando = $this->mensajeCitado(); @endphp
                    @if($citando)
                        <div class="wa-citando">
                            <div style="flex:1;min-width:0">
                                <div class="wa-cita-q">
                                    Respondiendo a {{ $citando->esDelCliente() ? $conv->titulo() : 'vos mismo' }}
                                </div>
                                <div class="wa-citando-x">{{ $citando->resumen(120) }}</div>
                            </div>
                            <button type="button" class="wa-mini" wire:click="cancelarRespuesta">✕</button>
                        </div>
                    @endif

                    {{-- La foto que viene con una respuesta rápida. Espera acá
                         hasta que le des a Enviar, para que puedas corregir el
                         texto antes: sale como una sola imagen con ese texto de
                         pie, no como dos mensajes sueltos. --}}
                    @php $pendiente = $this->fotoPendiente(); @endphp
                    @if($pendiente)
                        <div class="wa-citando" style="border-left-color:#4aa3df">
                            @php
                                $todasF = $pendiente->urls();
                                $nFotos = count($todasF) - count(array_intersect($rapidaFotosQuitadas, array_keys($todasF)));
                            @endphp
                            {{-- Cada foto se toca para quitarla o ponerla (✓ va, ✕ no va). --}}
                            <div style="display:flex;gap:4px;flex-wrap:wrap;max-width:60%">
                                @foreach($todasF as $i => $u)
                                    @php $fuera = in_array($i, $rapidaFotosQuitadas, true); @endphp
                                    <button type="button" wire:click="alternarFotoRapida({{ $i }})" wire:key="rf-{{ $i }}"
                                            title="{{ $fuera ? 'No va: tocá para ponerla' : 'Va: tocá para quitarla' }}"
                                            style="position:relative;border:none;padding:0;background:none;cursor:pointer;opacity:{{ $fuera ? '.35' : '1' }}">
                                        <img src="{{ $u }}" alt="" class="wa-pend-img">
                                        <span style="position:absolute;right:2px;bottom:2px;font-size:12px;background:{{ $fuera ? '#e5695f' : '#16a34a' }};color:#fff;border-radius:50%;width:16px;height:16px;line-height:16px;text-align:center">{{ $fuera ? '✕' : '✓' }}</span>
                                    </button>
                                @endforeach
                            </div>
                            <div style="flex:1;min-width:0">
                                <div class="wa-cita-q">
                                    📷 {{ $nFotos === 1 ? 'Va 1 foto' : "Van {$nFotos} fotos" }}{{ count($todasF) > 1 ? ' de ' . count($todasF) : '' }}
                                </div>
                                <div class="wa-citando-x">
                                    {{ count($todasF) > 1
                                        ? 'Tocá una foto para quitarla o ponerla. Lo que escribas abajo va de pie de la primera.'
                                        : 'Lo que escribas abajo sale de pie de la imagen' }}
                                </div>
                            </div>
                            <button type="button" class="wa-mini" wire:click="quitarFotoPendiente"
                                    title="Mandar solo el texto, sin la foto">✕</button>
                        </div>
                    @endif

                    {{-- El atajo mira si hay Shift: sin él manda, con él deja
                         saltar de línea. Antes se bloqueaba cualquier Enter y
                         no se podía escribir un mensaje de dos renglones. --}}
                    {{-- Abrir y cerrar el cuadro a lo alto. Se abre solo cuando
                         cae un texto largo —una respuesta rápida, una mejora—
                         porque ahí es cuando hace falta leerlo entero. --}}
                    <button type="button" class="wa-agrandar" wire:click="alternarCaja"
                            title="{{ $cajaGrande ? 'Achicar el cuadro' : 'Agrandar el cuadro para leer todo' }}">
                        {{ $cajaGrande ? '⌃ Achicar' : '⌄ Ver todo el texto' }}
                    </button>

                    {{-- Escribir "/" abre las respuestas rápidas, como en la app
                         de WhatsApp Business. Se filtra tecleando: "/cob" deja
                         solo cobertura. Es más rápido que buscar el botón entre
                         diez, y no ocupa lugar en pantalla.

                         Solo cuenta si la barra es lo ÚNICO escrito y todavía no
                         hay espacios. Así un enlace con barras —o una fracción—
                         nunca dispara la lista. --}}
                    @php
                        $paraSlash = $resp->map(fn ($r) => [
                            'id'     => $r->id,
                            'titulo' => $r->titulo,
                            // Sin texto, la previa dice cuántas fotos lleva: si
                            // quedara vacía, en la lista no se sabría qué es.
                            'previa' => filled($r->texto)
                                ? \Illuminate\Support\Str::limit(strip_tags((string) $r->texto), 70)
                                : ($r->cuantasFotos() === 1 ? 'Solo 1 foto' : 'Solo ' . $r->cuantasFotos() . ' fotos'),
                            'foto'   => $r->tieneFoto(),
                            // Las miniaturas, para ver QUÉ foto va antes de
                            // elegirla. Hasta 4: más no entran en el renglón,
                            // y el resto se cuenta con "+2".
                            'fotos'  => array_slice($r->urls(), 0, 4),
                            'mas'    => max(0, $r->cuantasFotos() - 4),
                        ])->values();
                        // /m, /xl, /rn…: el catálogo de esa talla, para mandarlo
                        // desde la misma barra.
                        $catSlash = $this->catalogoParaSlash();
                    @endphp

                    <div class="wa-slash-wrap"
                         x-data="{
                             abierto: false,
                             termino: '',
                             lista: @js($paraSlash),
                             catalogo: @js($catSlash),
                             get talla() {
                                 const t = (this.termino || '').trim().toUpperCase();
                                 if (t === '') return null;
                                 const alias = { '2XL': 'XXL', '3XL': 'XXXL', 'G': 'L', 'XG': 'XL', 'XXG': 'XXL', 'XXXG': 'XXXL' };
                                 const k = alias[t] || t;
                                 return this.catalogo[k] ? k : null;
                             },
                             get deTalla() {
                                 return this.talla ? (this.catalogo[this.talla].items || []) : [];
                             },
                             mandarTalla(ids) {
                                 const t = this.catalogo[this.talla].talla;
                                 this.abierto = false;
                                 this.termino = '';
                                 window.waMandarCatalogo($wire, t, ids);
                             },
                             get exacta() {
                                 const f = this.filtradas;
                                 return f.length && this.limpio(f[0].titulo).trim() === this.limpio(this.termino);
                             },
                             limpio(s) {
                                 return (s || '').toString().toLowerCase()
                                     .normalize('NFD').replace(/[̀-ͯ]/g, '');
                             },
                             get filtradas() {
                                 const t = this.limpio(this.termino);
                                 if (t === '') return this.lista;
                                 // Estricto: el comando tiene que EMPEZAR con lo
                                 // escrito (/n: solo las que empiezan con n),
                                 // no contenerlo en el medio. El exacto va primero,
                                 // así Enter manda ese y no otro.
                                 const tit = r => this.limpio(r.titulo).trim();
                                 return this.lista
                                     .filter(r => tit(r).startsWith(t))
                                     .sort((a, b) => (tit(b) === t) - (tit(a) === t) || tit(a).length - tit(b).length);
                             },
                             alEscribir(valor) {
                                 const m = (valor || '').match(/^\/(\S*)$/);
                                 if (m) { this.termino = m[1]; this.abierto = true; }
                                 else   { this.abierto = false; this.termino = ''; }
                             },
                             elegir(r) {
                                 this.abierto = false;
                                 this.termino = '';
                                 // Las de solo texto salen de una: que el chat baje a verla.
                                 if (! (r.fotos && r.fotos.length) && window.waAlMandar) window.waAlMandar();
                                 $wire.usarRespuesta(r.id);
                             }
                         }"
                         x-on:click.outside="abierto = false"
                         x-on:wa-abrir-rapidas.window="abierto = ! abierto; termino = ''">

                        <div class="wa-slash" x-show="abierto" x-cloak>
                            {{-- /m → el catálogo de la talla M: todas de una, o una sola. --}}
                            <template x-if="talla">
                                <div>
                                    <div class="wa-slash-t" x-text="'📦 Catálogo talla ' + catalogo[talla].talla"></div>
                                    <div class="wa-rap-grilla wa-cat-fila">
                                        <button type="button" class="wa-rap wa-rap-todas" x-on:click="mandarTalla(deTalla.map(p => p.id))"
                                                title="Una foto por presentación, con precio y enlace (Enter)">
                                            <span class="wa-rap-foto wa-rap-sin">📦</span>
                                            <b x-text="'Mandar todas (' + deTalla.length + ')'"></b>
                                            <span class="wa-rap-txt">Foto, precio y enlace de cada una · Enter</span>
                                        </button>
                                        <template x-for="p in deTalla" :key="'cat' + p.id">
                                            <button type="button" class="wa-rap" x-on:click="mandarTalla([p.id])" :title="p.nombre">
                                                <span class="wa-rap-foto">
                                                    <template x-if="p.foto"><img :src="p.foto" alt="" loading="lazy"></template>
                                                </span>
                                                <b x-text="p.nombre"></b>
                                                <span class="wa-rap-txt" x-text="'$' + p.precio + (p.unidades ? ' · ' + p.unidades + ' unidades' : '')"></span>
                                            </button>
                                        </template>
                                        {{-- 🎬 El video de cómo queda, de los productos que lo tienen. --}}
                                        <template x-for="p in deTalla.filter(x => x.video)" :key="'vid' + p.id">
                                            <button type="button" class="wa-rap" x-on:click="abierto = false; termino = ''; $wire.mandarVideo(parseInt(p.id))" :title="'Video: ' + p.nombre">
                                                <span class="wa-rap-foto wa-rap-sin">🎬</span>
                                                <b x-text="'Video · ' + p.nombre"></b>
                                                <span class="wa-rap-txt">Así queda puesto</span>
                                            </button>
                                        </template>
                                    </div>
                                </div>
                            </template>

                            <div class="wa-slash-t" x-show="filtradas.length" :class="talla ? 'wa-solo-pc' : ''">Respuestas rápidas</div>

                            {{-- En tarjetas, como el catálogo: la foto arriba (si la
                                 tiene), el nombre y un pedacito del texto. Se
                                 reconoce de un vistazo, sin leer la lista. --}}
                            <div class="wa-rap-grilla" :class="talla ? 'wa-solo-pc' : ''">
                                <template x-for="r in filtradas" :key="r.id">
                                    <button type="button" class="wa-rap" x-on:click="elegir(r)" :title="r.previa">
                                        <template x-if="r.fotos && r.fotos.length">
                                            <span class="wa-rap-foto">
                                                <img :src="r.fotos[0]" alt="" loading="lazy">
                                                <em x-show="(r.fotos.length + (r.mas || 0)) > 1"
                                                    x-text="'+' + (r.fotos.length - 1 + (r.mas || 0))"></em>
                                            </span>
                                        </template>
                                        <template x-if="! (r.fotos && r.fotos.length)">
                                            <span class="wa-rap-foto wa-rap-sin" x-text="'/' + (r.titulo || '').trim()"></span>
                                        </template>
                                        <b x-text="r.titulo"></b>
                                        <span class="wa-rap-txt" x-text="r.previa"></span>
                                    </button>
                                </template>
                            </div>

                            <div class="wa-slash-nada" x-show="filtradas.length === 0 && ! talla">
                                Ninguna se llama así. Borrá la barra para seguir escribiendo.
                            </div>

                            {{-- Cerrar a mano. Abierta con el botón ⚡, no hay una
                                 barra que borrar para que se vaya. --}}
                            <button type="button" class="wa-slash-op"
                                    style="text-align:center;color:var(--wa-suave);font-size:12px"
                                    x-on:click="abierto = false">
                                Cerrar
                            </button>
                        </div>

                        {{-- ✨ Al abrir el chat, si toca, la IA deja su sugerencia en el cuadro. --}}
                        @if($this->iaActiva())
                            <span wire:key="ia-auto-{{ $abierta }}" x-data x-init="$wire.sugerirSiToca()" style="display:none"></span>
                        @endif
                        @if($ordenIa)
                            <div class="wa-iasug" style="border-color:#2e9e6b;background:rgba(46,158,107,.10)">
                                <span>📦 <b>Orden armada por la IA</b> — revisa nombre, dirección, productos y total antes de enviar.</span>
                                <button type="button" class="wa-mini" wire:click="descartarOrdenIa">Descartar</button>
                            </div>
                        @endif
                        @if($sugerencia)
                            <div class="wa-iasug">
                                <span>✨ <b>Sugerencia de la IA</b> — revísala antes de enviar. Si no te sirve, bórrala.</span>
                                <button type="button" class="wa-mini" wire:click="descartarSugerencia">Descartar</button>
                            </div>
                        @endif
                        <textarea class="wa-escribir" rows="2" wire:model="texto"
                                  placeholder="Escribí tu respuesta… o / para las rápidas"
                                  spellcheck="true" lang="es"
                                  x-on:input="alEscribir($event.target.value)"
                                  x-on:keydown.escape="abierto = false"
                                  x-on:keydown.enter="
                                      if (abierto && (filtradas.length || talla)) {
                                          $event.preventDefault();
                                          if (exacta || ! talla) elegir(filtradas[0]);
                                          else mandarTalla(deTalla.map(p => p.id));
                                          return;
                                      }
                                      if (! $event.shiftKey && window.innerWidth > 900 && {{ $this->puedeEnviar() ? 'true' : 'false' }}) {
                                          $event.preventDefault();
                                          window.waProvisorio && window.waProvisorio();
                                          window.waAlMandar && window.waAlMandar();
                                          $wire.enviar();
                                      }
                                  "
                                  {{-- Pegar una captura (Ctrl+V) o arrastrar una imagen al
                                       cuadro: se manda como el botón 📎 Foto, después de
                                       confirmar (para no mandar una captura equivocada). --}}
                                  x-on:paste="
                                      const its = Array.from(($event.clipboardData && $event.clipboardData.items) || []);
                                      const fotos = its.filter(i => i.kind === 'file' && i.type.startsWith('image/')).map(i => i.getAsFile()).filter(Boolean);
                                      if (! fotos.length) return;
                                      $event.preventDefault();
                                      if (! confirm(fotos.length === 1 ? '¿Mandarle esta imagen al cliente?' : '¿Mandarle estas ' + fotos.length + ' imágenes al cliente?')) return;
                                      $wire.uploadMultiple('fotoSuelta', fotos);
                                  "
                                  x-on:dragover.prevent=""
                                  x-on:drop="
                                      const fotos = Array.from(($event.dataTransfer && $event.dataTransfer.files) || []).filter(f => f.type.startsWith('image/'));
                                      if (! fotos.length) return;
                                      $event.preventDefault();
                                      if (! confirm(fotos.length === 1 ? '¿Mandarle esta imagen al cliente?' : '¿Mandarle estas ' + fotos.length + ' imágenes al cliente?')) return;
                                      $wire.uploadMultiple('fotoSuelta', fotos);
                                  "></textarea>
                    </div>

                    {{-- ── El renglón de botones, en orden de uso ──────────────────
                         1. Enviar — clavado a la izquierda, nunca se va.
                         2. Mejorar y Respuestas — lo que se hace con el texto.
                         3. Las tallas — el catálogo de esa talla de un toque.
                         4. Las fotos — de este aparato y las guardadas.

                         Las respuestas rápidas dejaron de ser botones sueltos acá.
                         Eran diez botones de texto empujando todo lo demás fuera
                         de la pantalla. Ahora están detrás de "⚡ Respuestas" y
                         de la barra "/", que abren la misma lista. --}}
                    <div class="wa-btns">
                        {{-- Clavado: el carrusel se desliza por detrás y Enviar se
                             queda en su lugar. Es el botón que más se toca, y se
                             perdía de vista justo cuando corrías la fila para
                             buscar una talla. Ver .wa-enviar-fijo en el CSS. --}}
                        @if($this->puedeEnviar())
                        <x-filament::button size="sm" wire:click="enviar" icon="heroicon-m-paper-airplane"
                            class="wa-enviar-fijo">
                            Enviar
                        </x-filament::button>
                        @endif

                        {{-- ✨ Sugerir: la IA escribe una respuesta en el cuadro (no envía
                             nada). Al lado de Enviar para tenerlo a mano en el teléfono. --}}
                        @if($this->iaActiva())
                            <button type="button" class="wa-chip" style="border-color:#8b5cf6;color:#8b5cf6;font-weight:700"
                                    wire:click="sugerirAhora" wire:loading.attr="disabled" wire:target="sugerirAhora"
                                    title="La IA escribe una respuesta en el cuadro. No envía nada.">
                                <span wire:loading.remove wire:target="sugerirAhora">✨ Sugerir</span>
                                <span wire:loading wire:target="sugerirAhora">✨ Pensando…</span>
                            </button>
                        @endif

                        {{-- Acá iba "✨ Mejorar" (corregir con IA). Se quitó a pedido
                             de Wil. El método mejorar() sigue en Whatsapp.php. --}}

                        @if($textoAntes !== '')
                            <button type="button" class="wa-chip" wire:click="deshacerMejora"
                                    title="Volver a como lo escribiste vos">↶ Deshacer</button>
                        @endif

                        {{-- Abre la misma lista que la barra "/", arriba del cuadro
                             de escribir. Sin ir al servidor: es solo mostrarla.

                             stopPropagation porque la lista se cierra sola al
                             tocar afuera de ella, y este botón ESTÁ afuera: sin
                             frenar el toque, se abría y se cerraba en el mismo
                             instante. --}}
                        @if($resp->count())
                            <button type="button" class="wa-chip"
                                    onclick="event.stopPropagation(); window.dispatchEvent(new CustomEvent('wa-abrir-rapidas'))"
                                    title="Ver las respuestas rápidas (también con / en el cuadro)">
                                ⚡ Respuestas
                            </button>
                        @endif

                        {{-- Las tallas, todas detrás de un solo botón.

                             Estuvieron sueltas en el renglón, una por talla, para
                             ahorrar un toque. Pero son muchas: el renglón se
                             volvía una fila larguísima y lo demás quedaba fuera
                             de la pantalla. Un botón que abre la grilla de tallas
                             cuesta un toque más y deja el renglón corto.

                             catalogoDeTalla() sigue existiendo, por si algún día
                             conviene volver a poner alguna talla suelta —la que
                             más se vende— al lado de este botón. --}}
                        <button type="button" class="wa-chip wa-chip-talla" wire:click="abrirCatalogo"
                                title="Elegir la talla y mandarle el catálogo">
                            🛒 Catálogo
                        </button>

                        {{-- 😊 Emojis: todos (hasta los más nuevos), con buscador en
                             español, por categoría y "Recientes". Se dibujan con la
                             letra Noto Color Emoji (la de Android/Google), no con la
                             de Windows, que se ve vieja y no trae los nuevos.
                             La lista (public/js/emojis-es.json) se baja la primera
                             vez que se abre. wire:ignore: el refresco no la cierra. --}}
                        <span wire:ignore x-data="waEmojis()" style="position:relative;display:inline-block"
                              x-on:click.outside="abierto = false" x-on:keydown.escape.window="abierto = false">
                            <button type="button" class="wa-chip wa-emo" x-on:click="abrir()" x-ref="boton"
                                    title="Poner un emoji" aria-label="Poner un emoji">😊</button>
                            <div x-show="abierto" x-cloak class="wa-emo-caja" x-ref="caja">
                                <input type="search" class="wa-emo-buscar" placeholder="Buscar emoji… (corazón, bebé, risa)"
                                       x-model="q" x-ref="buscar" aria-label="Buscar emoji">
                                <div class="wa-emo-tabs" x-show="!q">
                                    <template x-for="t in tabs" :key="t.id">
                                        <button type="button" class="wa-emo" :class="{ 'on': grupo === t.id }"
                                                x-on:click="grupo = t.id" :title="t.nombre" x-text="t.icono"></button>
                                    </template>
                                </div>
                                <div class="wa-emo-titulo" x-text="titulo()"></div>
                                <div class="wa-emo-grilla">
                                    <template x-for="(e, k) in lista()" :key="k + e">
                                        <button type="button" class="wa-emo" x-on:click="poner(e)" x-text="e"></button>
                                    </template>
                                    <div class="wa-emo-nada" x-show="cargando">Cargando…</div>
                                    <div class="wa-emo-nada" x-show="!cargando && fallo">No se pudo bajar la lista. Tocá 😊 otra vez.</div>
                                    <div class="wa-emo-nada" x-show="!cargando && lista().length === 0"
                                         x-text="q ? 'No hay emojis con esa palabra.' : 'Todavía no usaste ninguno.'"></div>
                                </div>
                            </div>
                        </span>

                        {{-- Mandar una foto de la computadora o del teléfono.

                             Hasta ahora solo salían fotos YA cargadas en el
                             admin: las del catálogo y las de las respuestas
                             rápidas. Eso sirve para lo que se repite, y no
                             sirve para lo que pasa una vez.

                             Es un <label> con el input escondido adentro, no un
                             botón: así el toque abre el selector de archivos
                             directo, sin JavaScript de por medio. En el
                             teléfono eso además ofrece la cámara.

                             accept="image/*" y capture ausente a propósito: con
                             capture forzaría la cámara y no dejaría elegir una
                             foto de la galería, que es lo que más vas a hacer. --}}
                        <label class="wa-chip wa-foto-btn"
                               wire:loading.class="wa-foto-btn--yendo" wire:target="fotoSuelta"
                               title="Mandar una foto desde este aparato">
                            <span wire:loading.remove wire:target="fotoSuelta">📎 Foto</span>
                            <span wire:loading wire:target="fotoSuelta">Subiendo…</span>

                            {{-- "multiple": se eligen varias de una vez en la galería
                                 del teléfono. Salen en el orden en que se tocaron. --}}
                            <input type="file" accept="image/*" multiple wire:model="fotoSuelta"
                                   style="display:none"
                                   aria-label="Elegir una o varias fotos para mandar al cliente">
                        </label>

                        {{-- Acá iba "📷 Guardadas". Se quitó: las fotos que se
                             repiten van como respuestas rápidas con foto, que ya
                             salen con su texto de pie y se eligen desde ⚡ o con
                             la barra "/". Eran dos lugares para lo mismo.
                             abrirFotos() sigue existiendo por si se vuelve. --}}

                        {{-- En el teléfono el Enter salta línea siempre, así que
                             esta ayuda solo aplica en la computadora. --}}
                        <span class="wa-t-largo" style="font-size:11.5px;color:var(--wa-suave)">
                            Enter envía · Shift+Enter salta línea · Ctrl+V pega una captura
                        </span>
                    </div>
                @else
                    <div class="wa-aviso wa-aviso-mal" style="margin:0">
                        <b>Pasaron más de 24 horas desde su último mensaje.</b>
                        WhatsApp no deja escribir libremente fuera de esa ventana: solo plantillas
                        aprobadas por Meta. Lo más simple es esperar a que el cliente escriba de
                        nuevo, o llamarlo.
                    </div>
                @endif
            </div>
            @endif

            {{-- ═══ PESTAÑA: tomar el pedido sin salir del chat ═══ --}}
            @if($pestana === 'pedido')
            <div class="wa-panel">

                {{-- Los dos cuadros de comparar, arriba y uno al lado del otro.
                     Comparar ES el trabajo: si hay que subir y bajar la pantalla
                     para hacerlo, se deja de hacer y por ahí se cuelan los
                     errores. Abajo quedan los campos para escribir. --}}
                <div class="wa-arriba {{ filled($pedOrigen) ? '' : 'wa-arriba-sola' }}">
                    @if(filled($pedOrigen))
                        <div class="wa-origen">
                            <div class="wa-origen-t">
                                <span>📦 La orden</span>
                                <button type="button" class="wa-mini" wire:click="limpiarPedido">Descartar</button>
                            </div>
                            <div class="wa-origen-x">{{ $pedOrigen }}</div>
                        </div>
                    @endif

                    <div class="wa-previa">
                        <div class="wa-previa-t">📄 Como va en la guía</div>

                        <div class="wa-pv"><span>Nombre</span><b>{{ $pedNombre ?: '—' }}</b></div>
                        <div class="wa-pv"><span>Teléfono</span><b>{{ $pedTelefono ?: '—' }}</b></div>
                        @if(trim($pedTelefonoRecibe) !== '')
                            <div class="wa-pv"><span>Llamar a</span><b>{{ $pedTelefonoRecibe }}</b></div>
                        @endif
                        <div class="wa-pv"><span>Dirección</span><b>{{ $pedDireccion ?: '—' }}</b></div>
                        <div class="wa-pv"><span>Municipio</span><b>{{ $pedMunicipio ?: '—' }}</b></div>
                        <div class="wa-pv"><span>Departamento</span><b>{{ $pedDepartamento ?: '—' }}</b></div>
                        <div class="wa-pv"><span>Contenido</span><b>{{ $this->descripcionPedido() ?: '—' }}</b></div>
                        <div class="wa-pv"><span>Cobrar</span><b>${{ number_format($this->totalPedido(), 2) }}</b></div>
                    </div>
                </div>

                <div>
                @php $viejo = $this->clienteConocido(); @endphp

                @if($viejo)
                    <div class="wa-aviso wa-aviso-ok">
                        <b>Ya te compró antes.</b>
                        {{ $viejo['veces'] ?? 1 }} {{ ($viejo['veces'] ?? 1) == 1 ? 'vez' : 'veces' }}.
                        Los datos de abajo salen de la última entrega — revisá que sigan buenos.
                    </div>
                @endif

                {{-- wire:model.live.debounce en los tres campos de texto.

                     Con "wire:model" a secas, lo que escribís se queda en el
                     navegador hasta que algo más provoque un viaje al
                     servidor. Y el recuadro "Como va en la guía" lo dibuja el
                     servidor — así que mostraba el valor viejo, o un guión,
                     mientras vos veías tu texto en el campo de abajo.

                     Eso rompe lo único que ese recuadro tiene que hacer:
                     mostrar lo que va a salir en la guía. Un recuadro de
                     verificación que muestra algo distinto de la verdad es
                     peor que no tenerlo, porque se confía en él.

                     Los 500 ms son para no mandar un viaje por cada tecla. Es
                     una pausa corta al dejar de escribir; no se siente. --}}
                <div class="wa-campo">
                    <label class="wa-lab">Nombre de quien recibe</label>
                    <input type="text" class="wa-in" wire:model.live.debounce.500ms="pedNombre">
                </div>

                <div class="wa-campo">
                    <label class="wa-lab">Teléfono</label>
                    <input type="text" class="wa-in" wire:model.live.debounce.500ms="pedTelefono">
                </div>

                {{-- Departamento primero y municipio después, los dos de lista.
                     Escribiéndolo a mano se puede formar una pareja imposible
                     —"San Vicente, San Salvador"— y ese paquete se va al otro
                     lado del país. Eligiendo, esa pareja no se puede ni armar:
                     la lista de municipios solo trae los del departamento. --}}
                <div class="wa-campo">
                    <label class="wa-lab">Departamento</label>
                    <div class="wa-sel">
                        <select class="wa-in" wire:model.live="pedDepartamento">
                            <option value="">Elegí el departamento…</option>
                            @foreach($this->departamentos() as $d)
                                <option value="{{ $d }}">{{ $d }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>

                @php $susMunicipios = $this->municipiosDelDepartamento(); @endphp

                {{-- Buscador de municipio: la lista entera a la vista Y un campo
                     para escribir y filtrarla.

                     Ni el desplegable cerrado ni el campo de texto pelado
                     servían. El primero obliga a buscar con el dedo entre veinte;
                     el segundo no deja ver qué hay. Acá se abre la lista al
                     tocarlo, y si escribís tres letras se reduce a lo que calza.

                     El filtrado es en el navegador, sin ir al servidor: por eso
                     responde con cada tecla. --}}

                {{-- wire:key con el departamento adentro. NO es decorativo:
                     era el motivo de que no se pudiera elegir San Salvador.

                     La lista de municipios se le entrega a Alpine dentro del
                     x-data, y Alpine lee el x-data UNA SOLA VEZ, cuando nace
                     el elemento. Después Livewire puede redibujar el atributo
                     todas las veces que quiera: Alpine ya no lo vuelve a
                     mirar.

                     Entonces pasaba esto: el formulario abría con el
                     departamento del pedido ANTERIOR ya puesto, y la lista
                     nacía con los municipios de ese departamento. Cambiabas a
                     San Salvador, Livewire actualizaba todo lo de abajo... y
                     la lista seguía siendo la vieja. San Salvador no estaba
                     ahí, así que el buscador contestaba "no hay ninguno que se
                     llame así" — y no había forma de elegirlo.

                     Con la llave, al cambiar de departamento Livewire da el
                     elemento por otro, Alpine lo arma de nuevo, y la lista
                     nace con los municipios que corresponden. --}}
                {{-- wire:ignore: el panel se redibuja con cada mensaje que entra
                     (en vivo). Sin esto, Livewire borraba la lista de opciones
                     que arma Alpine mientras estabas escribiendo, y "se
                     escondían las opciones". Al cambiar de departamento la llave
                     cambia y el buscador se arma de nuevo igual. --}}
                <div class="wa-campo wa-busca" wire:ignore
                     wire:key="muni-{{ $pedDepartamento ?: 'todos' }}"
                     x-data="{
                         abierto: false,
                         buscar: @js($pedMunicipio),
                         porDepto: @js($this->municipiosPorDepartamento()),

                         limpio(s) {
                             return (s || '').toString().toLowerCase()
                                 .normalize('NFD').replace(/[\u0300-\u036f]/g, '');
                         },
                         /* Todos los municipios con su departamento: [{m, d}]. */
                         get pares() {
                             const r = [];
                             for (const d in this.porDepto) for (const m of this.porDepto[d]) r.push({ m, d });
                             return r;
                         },
                         /* Sin escribir: los del departamento elegido (o todos).
                            Escribiendo: busca en TODOS los departamentos lo que
                            CONTIENE lo escrito (sin mayúsculas ni tildes). Primero
                            los del departamento elegido y los que empiezan así. */
                         get filtradas() {
                             const t = this.limpio(this.buscar).trim();
                             const dep = $wire.pedDepartamento;
                             if (t === '') {
                                 return (dep && this.porDepto[dep]) ? this.porDepto[dep].map(m => ({ m, d: dep })) : this.pares;
                             }
                             const ok = this.pares.filter(p => this.limpio(p.m).includes(t));
                             const peso = p => (p.d === dep ? 0 : 2) + (this.limpio(p.m).startsWith(t) ? 0 : 1);
                             return ok.sort((x, y) => peso(x) - peso(y)).slice(0, 60);
                         },
                         elegir(p) {
                             this.buscar = p.m;
                             this.abierto = false;
                             /* Primero el departamento y después el municipio, en el
                                mismo envío: así el municipio no se borra por no ser
                                del departamento que estaba puesto. */
                             if ($wire.pedDepartamento !== p.d) $wire.pedDepartamento = p.d;
                             $wire.set('pedMunicipio', p.m);
                         }
                     }"
                     x-on:click.outside="abierto = false">

                    <label class="wa-lab">Municipio</label>

                    <input type="text" class="wa-in" x-model="buscar"
                           x-on:focus="abierto = true"
                           x-on:input="abierto = true"
                           x-on:keydown.escape="abierto = false"
                           x-on:keydown.enter.prevent="filtradas.length && elegir(filtradas[0])"
                           x-on:blur="if (buscar !== $wire.pedMunicipio) $wire.set('pedMunicipio', buscar)"
                           placeholder="Escribí el municipio (ej. chapeltique) o tocá para ver la lista"
                           autocomplete="off">

                    <div class="wa-opciones" x-show="abierto" x-cloak>
                        <template x-for="p in filtradas" :key="p.m + '|' + p.d">
                            <button type="button" class="wa-opcion"
                                    x-on:mousedown.prevent=""
                                    x-on:click="elegir(p)">
                                <span x-text="p.m"></span>
                                <span x-show="p.d !== $wire.pedDepartamento" x-text="' · ' + p.d" style="opacity:.6;font-size:12.5px"></span>
                            </button>
                        </template>

                        <div class="wa-opcion-nada" x-show="filtradas.length === 0">
                            No hay ninguno que se llame así.
                        </div>
                    </div>

                    <div class="wa-ayuda">
                        @if(! empty($susMunicipios))
                            Los {{ count($susMunicipios) }} de {{ $pedDepartamento }}.
                        @else
                            Todos. Al elegir uno, el departamento se completa solo.
                        @endif
                    </div>
                </div>

                {{-- El segundo teléfono: solo hace falta cuando el pedido va
                     para otra persona. Va debajo y no al lado del primero, para
                     que no se confundan al llenarlos de prisa. --}}
                <div class="wa-campo">
                    <label class="wa-lab">Teléfono de quien recibe (opcional)</label>
                    <input type="text" class="wa-in" wire:model.live.debounce.500ms="pedTelefonoRecibe"
                           placeholder="Solo si el paquete va para otra persona">
                    <div class="wa-ayuda">
                        Es al que llama el repartidor. Vacío, se usa el del cliente.
                    </div>
                </div>

                <div class="wa-campo">
                    <label class="wa-lab">Dirección exacta</label>
                    <textarea class="wa-in" rows="2"
                              wire:model.live.debounce.500ms="pedDireccion"></textarea>
                </div>

                {{-- El departamento ya se eligió arriba, antes del municipio. --}}

                @php $zona = $this->revisionZona(); @endphp
                @if($zona['estado'] === 'error')
                    <div class="wa-zona wa-zona-mal">
                        ⚠ {{ $zona['mensaje'] }}
                    </div>
                @elseif($zona['estado'] === 'ambiguo')
                    <div class="wa-zona wa-zona-ojo">
                        {{ $zona['mensaje'] }}
                    </div>
                @elseif($zona['estado'] === 'desconocido')
                    <div class="wa-zona wa-zona-ojo">
                        {{ $zona['mensaje'] }}
                    </div>
                @elseif($zona['estado'] === 'ok')
                    <div class="wa-zona wa-zona-ok">
                        ✓ {{ $pedMunicipio }} pertenece a {{ $pedDepartamento }}
                    </div>
                @endif

                {{-- ── Los renglones del pedido, uno por uno ──────────────────
                     Acá estaba el agujero: las líneas se llenaban al procesar
                     la orden pero NO se mostraban en ninguna parte. Solo se
                     veía el texto y el total, así que no había forma de mirar
                     renglón por renglón si el precio era el que se cotizó.

                     El precio que se muestra es el del CHAT cuando se habló
                     uno, porque eso es lo que el cliente espera pagar. Cuando
                     no se habló, sale el del catálogo y se dice que viene de
                     ahí. Si los dos existen y no coinciden, se ven los dos. --}}
                <div class="wa-campo">
                    <label class="wa-lab">Lo que lleva, renglón por renglón</label>

                    @forelse($pedLineas as $i => $l)
                        @php
                            $precioUsa = $this->precioLinea($l);
                            $precioCat = $this->precioCatalogo($l);
                            $delChat   = trim((string) ($l['precio'] ?? '')) !== '';
                            $difiere   = $delChat && $precioCat > 0 && abs($precioUsa - $precioCat) >= 0.01;
                        @endphp

                        <div wire:key="linea-{{ $i }}" style="margin-bottom:10px">
                            <div class="wa-linea-4">
                                <div class="wa-sel">
                                    <select class="wa-in" wire:model.live="pedLineas.{{ $i }}.size_id">
                                        <option value="">Elegí el producto…</option>
                                        @foreach($this->opcionesProductos() as $id => $et)
                                            <option value="{{ $id }}">{{ $et }}</option>
                                        @endforeach
                                    </select>
                                </div>

                                <input type="text" inputmode="numeric" class="wa-in"
                                       wire:model.live="pedLineas.{{ $i }}.cantidad"
                                       aria-label="Cantidad">

                                <input type="text" inputmode="decimal" class="wa-in"
                                       wire:model.live="pedLineas.{{ $i }}.precio"
                                       placeholder="{{ $precioCat > 0 ? number_format($precioCat, 2) : 'c/u' }}"
                                       aria-label="Precio de cada uno">

                                <button type="button" class="wa-x" wire:click="quitarLinea({{ $i }})"
                                        aria-label="Quitar este renglón">✕</button>
                            </div>

                            {{-- De dónde salió el precio y cuánto suma. Sin esto
                                 un número suelto no dice si lo cotizaste vos o
                                 lo puso el sistema. --}}
                            @if($precioUsa > 0)
                                <div class="wa-linea-pie">
                                    @if($difiere)
                                        <span style="color:#d4a017;font-weight:700">
                                            ⚠ ${{ number_format($precioUsa, 2) }} del chat
                                        </span>
                                        · el catálogo dice ${{ number_format($precioCat, 2) }}
                                    @elseif($delChat)
                                        ${{ number_format($precioUsa, 2) }} c/u, del chat
                                    @else
                                        ${{ number_format($precioUsa, 2) }} c/u, del catálogo
                                    @endif
                                    · suma
                                    <b>${{ number_format($precioUsa * max(1, (int) ($l['cantidad'] ?? 1)), 2) }}</b>
                                </div>
                            @endif
                        </div>
                    @empty
                        <div class="wa-ayuda" style="margin-bottom:8px">
                            Todavía no hay renglones. Se llenan solos al procesar una orden
                            del chat, o los agregás acá abajo.
                        </div>
                    @endforelse

                    <button type="button" class="wa-mini" wire:click="agregarLinea">
                        + Agregar renglón
                    </button>
                </div>

                <div class="wa-campo">
                    <label class="wa-lab">Productos, tal como van en la guía</label>
                    <textarea class="wa-in" rows="3" wire:model.live="pedProductosTexto"
                              placeholder="Se llena solo al procesar una orden"></textarea>
                    <div class="wa-ayuda">
                        Este es el texto que ve el repartidor. Los renglones de arriba son
                        para la cuenta.
                    </div>
                </div>

                <div class="wa-sep"></div>

                <div class="wa-campo">
                    <label class="wa-lab">A cobrar</label>
                    <input type="text" class="wa-in" wire:model.live="pedCobrarManual"
                           placeholder="Sale de la orden">
                </div>

                <div class="wa-btns" style="margin-top:16px;display:flex;flex-wrap:wrap;gap:8px">
                    @if(\App\Services\ExpressApi::configurada())
                        {{-- Lo normal: guardar y crearla en Express de una vez. --}}
                        <x-filament::button wire:click="guardarYEnviarPedido" icon="heroicon-m-paper-airplane"
                            wire:loading.attr="disabled" wire:target="guardarYEnviarPedido,guardarPedido">
                            <span wire:loading.remove wire:target="guardarYEnviarPedido">📤 Guardar y enviar a Express</span>
                            <span wire:loading wire:target="guardarYEnviarPedido">Creando en Express…</span>
                        </x-filament::button>
                        <x-filament::button color="gray" wire:click="guardarPedido" icon="heroicon-m-check-circle"
                            wire:loading.attr="disabled" wire:target="guardarYEnviarPedido,guardarPedido">
                            Solo guardar en la cola
                        </x-filament::button>
                    @else
                        <x-filament::button wire:click="guardarPedido" icon="heroicon-m-check-circle">
                            Guardar en la cola de guías
                        </x-filament::button>
                    @endif
                </div>

                {{-- Que se vea adónde va lo que se guarda, sin tener que
                     adivinar ni ir a comprobarlo a otra pantalla. --}}
                @php $enCola = $this->enCola(); @endphp
                <div class="wa-cola">
                    <b>¿Y después?</b>
                    <b>📤 Guardar y enviar</b> la crea en Express ya, con su número de guía: solo falta imprimir la etiqueta en Express.
                    <b>Solo guardar</b> la deja en la cola (hoy hay
                    <b>{{ $enCola }} {{ $enCola == 1 ? 'guía esperando' : 'guías esperando' }}</b>) para enviarlas juntas desde <b>Crear guías</b>.

                    @if($this->enlaceCola())
                        <div style="margin-top:9px">
                            <x-filament::button tag="a" size="xs" color="gray"
                                href="{{ $this->enlaceCola() }}" icon="heroicon-m-table-cells">
                                Ir a la cola y bajar el Excel
                            </x-filament::button>
                        </div>
                    @endif
                </div>
                </div>
            </div>
            @endif

        @endif
    </div>
</div>

{{-- ═══ 📤 El lote para Express ══════════════════════════════════════════
     Lo que sale solo, con su cobro, y lo que hay que mirar, con el motivo.
     El envío lo hace el navegador de a una guía (enviarDelLote), así no
     choca con el tiempo máximo y cada renglón se pone ✅ o ❌ a la vista.
     wire:ignore: el refresco de cada 3 s no borra los ✅ que van saliendo. --}}
{{-- 📌 Aviso suave al entrar a un chat con mensajes fijados (encargos,
     fechas, acuerdos). Sale cada vez que se entra; se cierra con "Entendido". --}}
@if($avisoFijados && $avisoFijados === $abierta)
@php $avFij = $this->mensajesFijados(); $avConv = $this->conversacion(); @endphp
@if($avFij->isNotEmpty())
{{-- Se cierra también tocando afuera (la orilla de la pantalla) o con la ✕,
     al instante: no hay que esperar al servidor ni buscar "Entendido". --}}
<div class="wa-modal-fondo wa-fij-fondo" x-data="{ v: true, cerrar() { this.v = false; $wire.cerrarAvisoFijados() } }" x-show="v"
     x-on:keydown.escape.window="cerrar()" x-on:click.self="cerrar()">
    <div class="wa-fij-aviso" role="dialog" aria-modal="true" aria-label="Mensajes fijados de este chat">
        <button type="button" class="wa-fij-cerrar" x-on:click="cerrar()" aria-label="Cerrar" title="Cerrar">✕</button>
        <div class="wa-fij-t">📌 Tenés {{ $avFij->count() === 1 ? 'un mensaje fijado' : $avFij->count() . ' mensajes fijados' }} en este chat</div>
        @foreach($avFij as $fm)
            <div class="wa-fij-item" wire:key="avfij-{{ $fm->id }}">
                <div class="wa-fij-quien">{{ $fm->esDelCliente() ? ($avConv?->titulo() ?? 'Cliente') : 'Vos' }}
                    · fijado {{ optional($fm->fijado_at)->timezone('America/El_Salvador')?->format('d/m H:i') }}</div>
                <div class="wa-fij-txt">{{ $fm->resumen(240) }}</div>
                <div class="wa-fij-btns">
                    <button type="button" class="wa-fil" style="--c:#2e9e6b"
                            x-on:click="$wire.cerrarAvisoFijados(); setTimeout(() => waIrA({{ $fm->id }}, $wire), 150)">Ir al mensaje</button>
                    <button type="button" class="wa-fil" style="--c:#94a3b8"
                            wire:click="soltarDesdeAviso({{ $fm->id }})" title="Ya está hecho: quitar el 📌">✓ Ya lo hice (soltar)</button>
                </div>
            </div>
        @endforeach
        <div style="text-align:right;margin-top:10px">
            <button type="button" class="wa-fil on" style="--c:#2e9e6b" x-on:click="cerrar()">Entendido</button>
        </div>
    </div>
</div>
@endif
@endif

{{-- 🚨 TODOS los chats que esperan respuesta, ordenados por la IA del más
     urgente al menos urgente (arriba la clienta decidida a comprar y los
     pagos). Incluye los que atiende el asistente (🤖), por si no entendió.
     Sale sola al entrar si hay de prioridad alta. "✓ Visto" lo saca hasta que
     la clienta escriba algo nuevo. La IA no toca etiquetas ni contesta. --}}
@if($verUrgentes)
@php $urg = $this->urgentesIa(); $urgFalta = $this->iaPendientes(); @endphp
@if($urg || $urgFalta)
<div class="wa-modal-fondo" x-data x-on:keydown.escape.window="$wire.cerrarUrgentes()">
    <div class="wa-modal" style="max-width:600px;max-height:88vh;display:flex;flex-direction:column" role="dialog" aria-modal="true" aria-label="Chats por urgencia">
        <div class="wa-modal-cab">
            <b>🚨 Chats por urgencia ({{ count($urg) }})</b>
            <button type="button" class="wa-modal-x" wire:click="cerrarUrgentes" aria-label="Cerrar">✕</button>
        </div>
        <div class="wa-modal-cuerpo">
            @if($urgFalta)
                <div style="font-size:12px;opacity:.7;margin-bottom:6px">✨ La IA está leyendo {{ $urgFalta }} {{ $urgFalta === 1 ? 'chat más' : 'chats más' }}…</div>
            @endif
            @foreach($urg as $uid => $u)
                @php
                    $min = max(1, (int) floor((now()->timestamp - $u['desde']) / 60));
                    $col = ['alta' => '#dc2626', 'media' => '#e5a23f', 'baja' => '#94a3b8'][$u['nivel']] ?? '#94a3b8';
                @endphp
                <div wire:key="urg-{{ $uid }}" style="display:flex;gap:10px;align-items:center;padding:9px 0 9px 10px;border-bottom:1px solid rgba(120,140,170,.2);border-left:4px solid {{ $col }}">
                    <div style="flex:1;min-width:0">
                        <div style="font-weight:700">{{ $u['conv']->titulo() }}
                            <span style="font-weight:700;font-size:11px;color:{{ $col }};margin-left:4px">{{ $u['urgencia'] }}/10 · {{ $u['categoria'] }}</span>
                            @if($u['asistente'])<span style="font-size:11px;opacity:.7" title="Lo está atendiendo el asistente automático">🤖</span>@endif
                            @if($this->tieneOrdenIa($uid))<span style="font-size:11px;font-weight:700;color:#2e9e6b;margin-left:4px" title="La IA ya le armó la orden de envío: ábrelo para revisarla">📦 orden lista</span>@endif
                        </div>
                        <div style="font-size:13px;opacity:.85">{{ $u['motivo'] }}</div>
                        <div style="font-size:11px;opacity:.6">Espera hace {{ $min < 60 ? $min . ' min' : floor($min / 60) . ' h ' . ($min % 60) . ' min' }}</div>
                    </div>
                    <button type="button" class="wa-fil on" style="--c:#2e9e6b" wire:click="abrirUrgente({{ $uid }})">Abrir</button>
                    <button type="button" class="wa-fil" style="--c:#94a3b8" wire:click="urgenteVisto({{ $uid }})"
                            title="Sacarlo de la lista hasta que escriba algo nuevo">✓ Visto</button>
                </div>
            @endforeach
        </div>
        <div class="wa-modal-pie">
            <span style="flex:1;font-size:11px;opacity:.6">Ordenado por la IA leyendo cada chat. No cambió etiquetas ni contestó nada.</span>
            <button type="button" class="wa-fil" style="--c:#94a3b8" wire:click="cerrarUrgentes">Cerrar</button>
        </div>
    </div>
</div>
@endif
@endif

@if($lote)
@php
    $loteListos  = $lote['listos'] ?? [];
    $loteRevisar = $lote['revisar'] ?? [];
    $loteTotal   = array_sum(array_column($loteListos, 'cobro'));
@endphp
<div class="wa-modal-fondo">
    <div class="wa-modal" style="max-width:760px" wire:ignore
         x-data="{
             yendo: false, hechos: {},
             async mandar(id, aunSinCobro) {
                 this.hechos[id] = { estado: 'yendo' };
                 try {
                     const r = await $wire.enviarDelLote(id, aunSinCobro);
                     this.hechos[id] = r && r.ok ? { estado: 'ok', guia: r.guia, nota: r.nota } : { estado: 'mal', error: (r && r.error) || 'No salió' };
                 } catch (e) { this.hechos[id] = { estado: 'mal', error: 'Se cortó la conexión. Probá de nuevo.' }; }
             },
             async mandarTodos(ids) {
                 if (! confirm('¿Pasar ' + ids.length + ' guías a la cola?\n\nTotal a cobrar: ${{ number_format($loteTotal, 2) }}\n\nQuedan en Crear guías (no se mandan a Express todavía) y a cada cliente le sale su rastreo.')) return;
                 this.yendo = true;
                 for (const id of ids) { if (this.hechos[id] && this.hechos[id].estado === 'ok') continue; await this.mandar(id, false); }
                 this.yendo = false;
             },
             cuantos(estado) { return Object.values(this.hechos).filter(h => h.estado === estado).length; }
         }">

        <div class="wa-modal-cab">
            <b>📥 Pasar a la cola de guías · {{ $lote['nombre'] }}</b>
            <button type="button" class="wa-modal-x" wire:click="cerrarLote" x-bind:disabled="yendo" aria-label="Cerrar">✕</button>
        </div>

        <div class="wa-modal-cuerpo">
            <div class="wa-lote-t">✅ Listas para salir: {{ count($loteListos) }}
                @if($loteListos) <span>· a cobrar ${{ number_format($loteTotal, 2) }}</span> @endif
            </div>
            @forelse($loteListos as $it)
                <div class="wa-lote-fila">
                    <div class="wa-lote-dato">
                        <b>{{ $it['tel'] }}</b> · {{ $it['municipio'] }} · <b>${{ number_format($it['cobro'], 2) }}</b>
                        <div class="wa-lote-sub">{{ \Illuminate\Support\Str::limit($it['producto'], 110) }}</div>
                    </div>
                    <div class="wa-lote-estado">
                        <template x-if="!hechos[{{ $it['id'] }}]"><span class="wa-lote-esp">Esperando</span></template>
                        <template x-if="hechos[{{ $it['id'] }}] && hechos[{{ $it['id'] }}].estado === 'yendo'"><span>⏳ Pasando…</span></template>
                        <template x-if="hechos[{{ $it['id'] }}] && hechos[{{ $it['id'] }}].estado === 'ok'">
                            <span class="wa-lote-ok" x-text="'✅ En la cola' + (hechos[{{ $it['id'] }}].nota ? ' · ' + hechos[{{ $it['id'] }}].nota : '')"></span>
                        </template>
                        <template x-if="hechos[{{ $it['id'] }}] && hechos[{{ $it['id'] }}].estado === 'mal'">
                            <span class="wa-lote-mal">❌ <span x-text="hechos[{{ $it['id'] }}].error"></span>
                                <button type="button" class="wa-mini" wire:click="abrirDelLote({{ $it['id'] }})">Abrir</button></span>
                        </template>
                    </div>
                </div>
            @empty
                <div class="wa-lote-sub" style="padding:8px 2px">Ninguna sale sola.</div>
            @endforelse

            @if($loteRevisar)
                <div class="wa-lote-t" style="margin-top:16px;color:#d4a017">⚠️ Para revisar: {{ count($loteRevisar) }}</div>
                @foreach($loteRevisar as $it)
                    <div class="wa-lote-fila">
                        <div class="wa-lote-dato">
                            <b>{{ $it['tel'] }}</b>
                            @if($it['municipio']) · {{ $it['municipio'] }} @endif
                            @if($it['cobro'] > 0) · ${{ number_format($it['cobro'], 2) }} @endif
                            <div class="wa-lote-mot">{{ $it['motivo'] }}</div>
                            @if($it['producto'])<div class="wa-lote-sub">{{ \Illuminate\Support\Str::limit($it['producto'], 110) }}</div>@endif
                        </div>
                        <div class="wa-lote-estado">
                            <template x-if="hechos[{{ $it['id'] }}] && hechos[{{ $it['id'] }}].estado === 'ok'">
                                <span class="wa-lote-ok" x-text="'✅ En la cola'"></span>
                            </template>
                            <template x-if="hechos[{{ $it['id'] }}] && hechos[{{ $it['id'] }}].estado === 'yendo'"><span>⏳ Pasando…</span></template>
                            <template x-if="!hechos[{{ $it['id'] }}] || hechos[{{ $it['id'] }}].estado === 'mal'">
                                <span style="display:inline-flex;gap:6px;flex-wrap:wrap;justify-content:flex-end">
                                    @if($it['sinCobro'])
                                        <button type="button" class="wa-mini" x-on:click="mandar({{ $it['id'] }}, true)" x-bind:disabled="yendo"
                                                title="Ya pagó: va con cobro $0">Pasar igual (ya pagó)</button>
                                    @endif
                                    <button type="button" class="wa-mini" wire:click="abrirDelLote({{ $it['id'] }})" x-bind:disabled="yendo">Abrir y corregir</button>
                                </span>
                            </template>
                        </div>
                    </div>
                @endforeach
            @endif
        </div>

        <div class="wa-modal-pie">
            <span style="font-size:12.5px;color:var(--wa-suave);flex:1">
                <span x-show="cuantos('ok') || cuantos('mal')" x-text="'En la cola ' + cuantos('ok') + (cuantos('mal') ? ' · fallaron ' + cuantos('mal') : '')"></span>
            </span>
            @if($loteListos)
                <x-filament::button color="success" icon="heroicon-m-paper-airplane"
                    x-on:click="mandarTodos({{ json_encode(array_column($loteListos, 'id')) }})" x-bind:disabled="yendo">
                    <span x-show="!yendo">Pasar {{ count($loteListos) }} a la cola</span>
                    <span x-show="yendo">Pasando…</span>
                </x-filament::button>
            @endif
            <x-filament::button color="gray" wire:click="cerrarLote" x-bind:disabled="yendo">Cerrar</x-filament::button>
        </div>
    </div>
</div>
@endif

{{-- ═══ La ventana de las fotos guardadas ═════════════════════════════════ --}}
@if($fotosAbiertas)
<div class="wa-modal-fondo" wire:click="cerrarFotos">
    <div class="wa-modal" wire:click.stop>

        @php $fotos = $this->fotosGuardadas(); @endphp

        <div class="wa-modal-cab">
            <b>📷 Fotos para mandar</b>
            @if($fotos->count() > 1)
                <button type="button" class="wa-mini" wire:click="marcarTodasLasFotos">
                    {{ count($fotosElegidas) === $fotos->count() ? 'Ninguna' : 'Todas' }}
                </button>
            @endif
            <button type="button" class="wa-modal-x" wire:click="cerrarFotos">✕</button>
        </div>

        <div class="wa-modal-cuerpo">
            @if($fotos->count())
                <div style="font-size:13px;color:var(--wa-suave);margin-bottom:12px">
                    Tocá las que querés mandar. Se van todas juntas, una detrás de otra.
                </div>
            @endif

            @forelse($fotos as $f)
                @php $marcada = in_array((string) $f->id, $fotosElegidas, true); @endphp
                <button type="button" class="wa-foto {{ $marcada ? 'on' : '' }}"
                        wire:key="foto-{{ $f->id }}"
                        wire:click="alternarFoto(@js((string) $f->id))">
                    <span class="wa-pres-check">{{ $marcada ? '✓' : '' }}</span>
                    <img src="{{ $f->url() }}" alt="{{ $f->titulo }}">
                    <span style="flex:1;min-width:0">
                        <b>{{ $f->titulo }}</b>
                        @if(filled($f->pie))
                            <span class="wa-foto-p">{{ \Illuminate\Support\Str::limit($f->pie, 70) }}</span>
                        @endif
                    </span>
                </button>
            @empty
                <div style="font-size:13.5px;color:var(--wa-suave);line-height:1.6;padding:10px 0">
                    Todavía no hay fotos guardadas.<br><br>
                    Se suben en el menú, en <b>Fotos para mandar</b>. Son las que mandás
                    seguido y no son del catálogo: el producto ya puesto, el empaque
                    abierto, lo que te pidan ver antes de comprar.
                </div>
            @endforelse

            @if(! (auth()->user()?->solo_chat ?? false))
                <div style="margin-top:14px">
                    <x-filament::button tag="a" size="sm" color="gray" icon="heroicon-m-plus"
                        href="{{ \App\Filament\Resources\WaFotoResource::getUrl('create') }}">
                        Subir fotos
                    </x-filament::button>
                </div>
            @endif
        </div>

        @if(count($fotosElegidas))
            <div class="wa-modal-pie">
                <x-filament::button wire:click="mandarFotosElegidas" icon="heroicon-m-paper-airplane">
                    Mandar {{ count($fotosElegidas) }}
                    {{ count($fotosElegidas) == 1 ? 'foto' : 'fotos' }}
                </x-filament::button>

                <span style="font-size:11.5px;color:var(--wa-suave)">
                    Salen seguidas, en el orden de la lista.
                </span>
            </div>
        @endif
    </div>
</div>
@endif

{{-- ═══ 📢 Estado del día ═══════════════════════════════════════════════════ --}}
@if($estadoAbierto)
<div class="wa-modal-fondo" wire:click="cerrarEstado">
    <div class="wa-modal" wire:click.stop>
        <div class="wa-modal-cab">
            <b>📢 Estado del día</b>
            <button type="button" class="wa-modal-x" wire:click="cerrarEstado">✕</button>
        </div>
        <div class="wa-modal-cuerpo">
            <div style="font-size:13px;color:var(--wa-suave);margin-bottom:12px;line-height:1.5">
                Cuando publiques un estado en el teléfono, anotá aquí qué producto es.
                Si alguien responde "Precio" o "Foto", el asistente le contesta con el precio y el enlace de ese producto.
                Dura 24 horas, como el estado.
            </div>

            @php $act = $this->estadosActivos(); @endphp
            @foreach($act as $e)
                <div class="wa-pres on" wire:key="est-{{ $e->id }}" style="cursor:default">
                    <span style="flex:1">
                        <span class="wa-pres-t">{{ $e->product->name }}</span>
                        <span class="wa-pres-p">{{ $e->resumenPrecio() }}@if($e->nota) · {{ $e->nota }}@endif · hasta {{ $e->expira_at->timezone('America/El_Salvador')->format('d/m h:i a') }}</span>
                    </span>
                    <button type="button" class="wa-fijado-x" wire:click="quitarEstado({{ $e->id }})" title="Quitar">✕</button>
                </div>
            @endforeach

            <div class="wa-sep"></div>

            <label style="font-size:13px;font-weight:700">Producto del estado</label>
            <select wire:model="estadoProducto" class="wa-fil" style="--c:#94a3b8;width:100%;margin:6px 0 10px;padding:8px">
                <option value="">— Escogé el producto —</option>
                @foreach($this->productosParaEstado() as $pid => $pnom)
                    <option value="{{ $pid }}">{{ $pnom }}</option>
                @endforeach
            </select>
            <label style="font-size:13px;font-weight:700">Nota (opcional)</label>
            <input type="text" wire:model="estadoNota" maxlength="160" placeholder="Ej.: precio especial de diciembre"
                   class="wa-fil" style="--c:#94a3b8;width:100%;margin:6px 0 12px;padding:8px">
            <x-filament::button wire:click="agregarEstado" icon="heroicon-m-plus">Agregar (24 horas)</x-filament::button>
        </div>
    </div>
</div>
@endif

{{-- ═══ La ventana del catálogo ═══════════════════════════════════════════
     Todo en una sola página (Wil): agrupado por pañales de bebé (por talla),
     adulto (por talla), pachas y accesorios, toallitas y mujer. Se marca lo
     que se le va a mandar y listo, sin entrar y salir de páginas. --}}
@if($catalogoAbierto)
<div class="wa-modal-fondo" wire:click="cerrarCatalogo">
    <div class="wa-modal" wire:click.stop>

        <div class="wa-modal-cab">
            <b>🛒 Catálogo</b>
            @if(count($elegidas))
                <button type="button" class="wa-chip" style="margin-left:auto;margin-right:8px" wire:click="limpiarCatalogo">Quitar marcas ({{ count($elegidas) }})</button>
            @endif
            <button type="button" class="wa-modal-x" wire:click="cerrarCatalogo">✕</button>
        </div>

        <div class="wa-modal-cuerpo">
            @php $cat = $this->catalogoCompleto(); @endphp

            <button type="button" class="wa-chip" wire:click="mandarCatalogo"
                    style="width:100%;text-align:center;margin-bottom:10px">
                📋 Mandar solo la lista de precios, sin fotos
            </button>

            @if(! count($cat))
                <div style="font-size:13.5px;color:var(--wa-suave);line-height:1.6">
                    No hay presentaciones con existencia. Revisá las cantidades en el admin.
                </div>
            @endif

            @foreach($cat as $g => $subs)
                <div class="wa-cat-grupo">{{ \App\Filament\Pages\Whatsapp::GRUPOS[$g] ?? $g }}</div>
                @if(in_array($g, \App\Filament\Pages\Whatsapp::GRUPOS_CON_TALLA, true))
                    {{-- Como antes: los botones de talla. Al tocar una se abre aquí
                         mismo, debajo, con todo marcado. --}}
                    <div class="wa-tallas" style="margin-top:6px">
                        @foreach($subs as $talla => $pres)
                            @php $ab = in_array($g . '|' . $talla, $tallasAbiertas, true); @endphp
                            <button type="button" class="wa-talla-btn {{ $ab ? 'on' : '' }}"
                                    wire:key="ct-{{ $g }}-{{ $talla }}"
                                    wire:click="abrirTallaCatalogo(@js($g), @js((string) $talla))">
                                <span class="wa-talla-n">{{ $talla }}</span>
                                <span class="wa-talla-c">{{ $pres->count() }} {{ $pres->count() == 1 ? 'producto' : 'productos' }}</span>
                            </button>
                        @endforeach
                    </div>
                    @foreach($subs as $talla => $pres)
                        @if(in_array($g . '|' . $talla, $tallasAbiertas, true))
                            <div class="wa-cat-talla"><span>Talla {{ $talla }}</span>
                                <button type="button" class="wa-cat-todos" wire:click="abrirTallaCatalogo(@js($g), @js((string) $talla))">Cerrar</button>
                            </div>
                            @foreach($pres as $s)
                                @php $marcado = in_array((string) $s->id, $elegidas, true); @endphp
                                <button type="button" class="wa-pres {{ $marcado ? 'on' : '' }}" wire:key="pres-{{ $s->id }}"
                                        wire:click="alternarProducto(@js((string) $s->id))">
                                    <span class="wa-pres-check">{{ $marcado ? '✓' : '' }}</span>
                                    <span style="flex:1">
                                        <span class="wa-pres-t">{{ $s->product?->name }}</span>
                                        <span class="wa-pres-p">${{ number_format((float) $s->price, 2) }}@if((int) ($s->unidades ?? 0) > 0) · {{ (int) $s->unidades }} uds @endif @if(! $this->tieneFoto($s)) · <i>sin foto</i> @endif</span>
                                    </span>
                                </button>
                            @endforeach
                        @endif
                    @endforeach
                @else
                    @foreach($subs as $talla => $pres)
                        @foreach($pres as $s)
                            @php $marcado = in_array((string) $s->id, $elegidas, true); @endphp
                            <button type="button" class="wa-pres {{ $marcado ? 'on' : '' }}" wire:key="pres-{{ $s->id }}"
                                    wire:click="alternarProducto(@js((string) $s->id))">
                                <span class="wa-pres-check">{{ $marcado ? '✓' : '' }}</span>
                                <span style="flex:1">
                                    <span class="wa-pres-t">{{ $s->product?->name }}@if(! in_array(mb_strtolower(trim((string) $s->size)), ['única', 'unica', ''], true)) · {{ $s->size }}@endif</span>
                                    <span class="wa-pres-p">${{ number_format((float) $s->price, 2) }}@if((int) ($s->unidades ?? 0) > 0) · {{ (int) $s->unidades }} uds @endif @if(! $this->tieneFoto($s)) · <i>sin foto</i> @endif</span>
                                </span>
                            </button>
                        @endforeach
                    @endforeach
                @endif
            @endforeach
        </div>

        @if(count($elegidas))
            @php $usos = $this->cuantasFotosUso(); @endphp

            <div class="wa-modal-pie" style="flex-direction:column;align-items:stretch;gap:9px">
                <label class="wa-uso {{ $usos ? '' : 'wa-uso-no' }}">
                    <input type="checkbox" wire:model.live="conFotosUso" @disabled(! $usos)>
                    <span>
                        <b>También las fotos reales de cómo queda puesto</b>
                        @if($usos)
                            <span style="color:var(--wa-suave)">· {{ $usos }} {{ $usos == 1 ? 'foto' : 'fotos' }} más</span>
                        @else
                            <span style="color:var(--wa-suave)">· lo marcado no tiene fotos cargadas</span>
                        @endif
                    </span>
                </label>

                <div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap">
                    <x-filament::button x-data x-on:click="window.waMandarCatalogo($wire)" icon="heroicon-m-paper-airplane">
                        Mandar {{ count($elegidas) + ($conFotosUso ? $usos : 0) }}
                        {{ (count($elegidas) + ($conFotosUso ? $usos : 0)) == 1 ? 'foto' : 'fotos' }}
                    </x-filament::button>

                    <span style="font-size:11.5px;color:var(--wa-suave)">
                        Una foto por producto, con su precio y su enlace.
                    </span>
                </div>
            </div>
        @endif
    </div>
</div>
@endif


{{-- Barra de progreso al mandar el catálogo: avanza con cada mensaje que de
     verdad salió (el navegador los pide de uno en uno). Si va lento es que
     está lento, no trabado. --}}
<div wire:ignore x-data="{ on: false, h: 0, t: 0, mal: 0, det: '', fin: false }"
     @wa-prog.window="Object.assign($data, $event.detail)"
     x-show="on" x-cloak class="wa-prog" role="status" aria-live="polite">
    <div class="wa-prog-cab">
        <span x-text="fin ? (mal ? '⚠️ Terminó con fallas' : '✅ Catálogo enviado') : '📤 Enviando catálogo…'"></span>
        <b x-text="h + ' de ' + t"></b>
    </div>
    <div class="wa-prog-barra"><i :class="mal ? 'mal' : ''" :style="'width:' + (t ? Math.round(h * 100 / t) : 0) + '%'"></i></div>
    <div class="wa-prog-det" x-text="det"></div>
</div>



</x-filament-panels::page>
