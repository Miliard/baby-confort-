<x-filament-panels::page>
    <div class="mx-auto w-full max-w-xl">

        {{-- Secciones: crear guía · fotos · clientes --}}
        <x-filament::tabs class="mb-5">
            <x-filament::tabs.item :active="$seccion === 'crear'" wire:click="$set('seccion','crear')" icon="heroicon-m-pencil-square">
                Crear guía
            </x-filament::tabs.item>
            {{-- 🖨️ Imprimir etiquetas (Wil): en medio de Crear guía y Fotos.
                 Abre la lista de guías con 🖨️ / ⬇️ para cada una. --}}
            <x-filament::tabs.item tag="a" :href="route('etiquetas.lista')" target="_blank" icon="heroicon-m-printer">
                Imprimir
            </x-filament::tabs.item>
            <x-filament::tabs.item :active="$seccion === 'fotos'" wire:click="$set('seccion','fotos')" icon="heroicon-m-camera">
                Fotos
            </x-filament::tabs.item>
        </x-filament::tabs>

        {{-- ─────────── CREAR GUÍA ─────────── --}}
        <div @class(['hidden' => $seccion !== 'crear'])>

            {{-- Buscar un cliente ya guardado (si no está, se llena a mano abajo) --}}
            <div class="mb-5">
                <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
                    <x-filament::input type="text" wire:model.live.debounce.400ms="buscaCliente"
                        placeholder="¿Cliente conocido? Buscá por teléfono o nombre" />
                </x-filament::input.wrapper>

                @if(trim($buscaCliente) !== '')
                    <div class="mt-2 space-y-2">
                        @forelse($this->clientes->take(6) as $c)
                            <button type="button" wire:click="usarCliente({{ $c->id }})"
                                class="flex w-full items-center gap-3 rounded-xl border border-gray-200 bg-white p-3 text-left shadow-sm transition hover:border-primary-400 dark:border-white/10 dark:bg-gray-900">
                                <div class="min-w-0 flex-1">
                                    <div class="flex items-center gap-2">
                                        <span class="truncate text-sm font-semibold text-gray-950 dark:text-white">{{ $c->nombre ?: 'Sin nombre' }}</span>
                                        <x-filament::badge color="success" size="xs">{{ $c->veces }}</x-filament::badge>
                                    </div>
                                    <p class="mt-0.5 truncate text-xs text-gray-500 dark:text-gray-400">
                                        {{ $c->telefono }} · {{ $c->municipio }}{{ $c->departamento ? ', ' . $c->departamento : '' }}
                                    </p>
                                </div>
                                <x-filament::icon icon="heroicon-m-arrow-right-circle" class="h-5 w-5 flex-none text-primary-600" />
                            </button>
                        @empty
                            <div class="rounded-xl border border-dashed border-gray-300 p-4 text-center text-xs text-gray-500 dark:border-white/10 dark:text-gray-400">
                                No está guardado. Llená los datos abajo y quedará para la próxima. 👇
                            </div>
                        @endforelse
                    </div>
                @endif
            </div>

            <form wire:submit="agregar" id="bc-formulario">
                @if($editando)
                    <div class="mb-3 flex items-center gap-2 rounded-xl border border-warning-300 bg-warning-50 px-3 py-2 text-sm font-semibold text-warning-700 dark:border-warning-500/40 dark:bg-warning-500/10 dark:text-warning-400">
                        ✏️ Estás corrigiendo una guía de la lista
                    </div>
                @endif

                {{ $this->form }}

                <div class="mt-4 flex gap-2">
                    <x-filament::button type="submit" size="lg"
                        :color="$editando ? 'warning' : 'success'" class="flex-1 justify-center">
                        {{ $editando ? '💾 Guardar cambios' : '➕ Agregar a la lista' }}
                    </x-filament::button>

                    @if($editando)
                        <x-filament::button type="button" size="lg" color="gray" outlined
                            icon="heroicon-m-x-mark" wire:click="cancelarEdicion" title="Cancelar la corrección">
                            Cancelar
                        </x-filament::button>
                    @else
                        <x-filament::button type="button" size="lg" color="gray" outlined
                            icon="heroicon-m-arrow-path" wire:click="limpiarCampos" title="Limpiar los campos">
                            Limpiar
                        </x-filament::button>
                    @endif
                </div>
            </form>

            {{-- Lista acumulada (guardada en la base: no se pierde) --}}
            <div class="mt-8">
                <div class="mb-3 flex items-center justify-between">
                    <h3 class="text-base font-bold text-gray-950 dark:text-white">
                        📦 Guías listas
                        <span class="ml-1 rounded-full bg-primary-600 px-2 py-0.5 text-xs font-bold text-white">
                            {{ count($lista) }}
                        </span>
                    </h3>
                    @if(count($lista))
                        <x-filament::link color="danger" tag="button" wire:click="vaciar" wire:confirm="¿Vaciar toda la lista?" size="sm">
                            Vaciar
                        </x-filament::link>
                    @endif
                </div>

                @php
                    // "repetido" solo entre las que todavía no salieron: las de
                    // envíos anteriores quedan en la lista y no cuentan.
                    $conteoTel = collect($lista)
                        ->filter(fn ($x) => $x['pendiente'] ?? true)
                        ->map(fn ($x) => preg_replace('/\D/', '', (string) ($x['telefono'] ?? '')))
                        ->countBy();
                    $faltanMensaje = collect($lista)->reject(fn ($x) => $x['enviado'] ?? false)->count();
                @endphp

                {{-- La revisión mira solo lo que está por salir. Lo de lotes ya
                     cerrados no tiene arreglo desde acá: ese Excel ya se subió. --}}
                @php
                    $porSalir = collect($lista)->filter(fn ($g) => $g['pendiente'] ?? true)->values();
                    $chequeo  = \App\Services\RevisarGuia::resumen($porSalir->all());
                @endphp

                @if($porSalir->count() !== count($lista))
                    <div class="mb-2 rounded-lg bg-gray-100 px-3 py-2 text-xs font-semibold text-gray-600 dark:bg-white/5 dark:text-gray-300">
                        📦 <b>{{ $porSalir->count() }}</b>
                        {{ $porSalir->count() === 1 ? 'guía espera' : 'guías esperan' }} el próximo lote.
                        Las demás ya se bajaron y no vuelven a salir.
                    </div>
                @endif

                @if($chequeo['errores'] > 0 || $chequeo['ojos'] > 0)
                    <div @class([
                        'mb-2 rounded-lg px-3 py-2 text-xs font-semibold',
                        'bg-danger-50 text-danger-700 dark:bg-danger-500/10 dark:text-danger-400'    => $chequeo['errores'] > 0,
                        'bg-warning-50 text-warning-700 dark:bg-warning-500/10 dark:text-warning-400' => $chequeo['errores'] === 0,
                    ])>
                        @if($chequeo['errores'] > 0)
                            ⚠ {{ $chequeo['errores'] }}
                            {{ $chequeo['errores'] === 1 ? 'guía sale mal así' : 'guías salen mal así' }}.
                            Corregilas con el lápiz antes de bajar el Excel.
                        @else
                            👁 {{ $chequeo['ojos'] }}
                            {{ $chequeo['ojos'] === 1 ? 'guía merece' : 'guías merecen' }} una mirada.
                        @endif
                    </div>
                @endif

                @if(count($lista))
                    <div @class([
                        'mb-2 rounded-lg px-3 py-2 text-xs font-semibold',
                        'bg-danger-50 text-danger-700 dark:bg-danger-500/10 dark:text-danger-400'    => $faltanMensaje > 0,
                        'bg-success-50 text-success-700 dark:bg-success-500/10 dark:text-success-400' => $faltanMensaje === 0,
                    ])>
                        @if($faltanMensaje > 0)
                            📩 Falta mandarle el enlace a {{ $faltanMensaje }}
                            {{ $faltanMensaje === 1 ? 'cliente' : 'clientes' }}
                        @else
                            ✅ Ya les mandaste el enlace a todos
                        @endif
                    </div>
                @endif

                {{-- El botón de bajar el lote va ARRIBA de la lista, no al final.

                     Estaba abajo del todo, y eso tenía dos problemas. Uno: con
                     veinte guías había que recorrerlas todas para llegar. Dos,
                     y peor: justo debajo están los botones de volver a bajar un
                     lote YA cerrado. Dos cosas que se parecen, pegadas, y la de
                     abajo manda a Sistrack un archivo que ya subiste.

                     Acá arriba queda separado de esos, y a la vista apenas
                     entrás: la lista va de lo más nuevo a lo más viejo, así que
                     lo que está esperando lote es lo primero que se ve, y el
                     botón está justo encima de eso. --}}
                @if($porSalir->count())
                    @php
                        $nPorSalir   = $porSalir->count();
                        $totalCobrar = number_format($porSalir->sum(fn ($g) => (float) ($g['cobrar'] ?? 0)), 2);
                        $hayApi      = \App\Services\ExpressApi::configurada();
                    @endphp
                    <div class="mb-3 rounded-xl border border-primary-300 bg-primary-50/60 p-3 dark:border-primary-500/50 dark:bg-primary-500/10">
                        @if($hayApi)
                            {{-- Lo principal: crear las órdenes directo en Express, sin Excel. --}}
                            @php $msgExpress = '¿Crear ' . $nPorSalir . ' ' . ($nPorSalir === 1 ? 'orden' : 'órdenes') . " en Express?\n\nTotal a cobrar: $" . $totalCobrar . "\n\nSe crean de verdad en Express. Revise que los datos estén bien."; @endphp
                            <x-filament::button size="lg" icon="heroicon-m-paper-airplane"
                                x-data x-on:click="if (confirm({{ \Illuminate\Support\Js::from($msgExpress) }})) window.bcExpress($wire, false)"
                                class="w-full justify-center">
                                📤 Enviar {{ $nPorSalir }} a Express
                            </x-filament::button>

                            <div class="mt-2 flex flex-wrap items-center justify-center gap-x-4 gap-y-1 text-xs">
                                @if($nPorSalir > 1)
                                    <button type="button" class="font-semibold text-primary-600 hover:underline"
                                        x-data x-on:click="if (confirm('¿Crear SOLO la primera orden en Express, para probar?')) window.bcExpress($wire, true)">
                                        Enviar solo 1 de prueba
                                    </button>
                                @endif
                                <button type="button" class="text-gray-500 hover:underline dark:text-gray-400" wire:click="descargar">
                                    o bajar el Excel (lote {{ \App\Models\GuiaBorrador::proximoNumero() }})
                                </button>
                            </div>

                            <p class="mt-2 text-center text-xs text-gray-600 dark:text-gray-400">
                                Cada guía vuelve con su número de Express y queda lista para el seguimiento.
                                Las etiquetas para imprimir se descargan en Express.
                            </p>
                        @else
                            <x-filament::button wire:click="descargar" size="lg" icon="heroicon-m-arrow-down-tray"
                                class="w-full justify-center">
                                Bajar lote {{ \App\Models\GuiaBorrador::proximoNumero() }} ({{ $nPorSalir }})
                            </x-filament::button>

                            <p class="mt-2 text-center text-xs text-gray-600 dark:text-gray-400">
                                Subí este archivo en Express → <span class="font-semibold">Importación masiva</span>.
                                Al bajarlo, {{ $nPorSalir === 1 ? 'esta queda marcada' : 'estas quedan marcadas' }}
                                y lo que agregues después arranca el lote siguiente.
                            </p>
                        @endif
                    </div>
                @elseif(count($lista))
                    <p class="mb-3 rounded-xl border border-dashed border-gray-300 p-4 text-center text-sm text-gray-500 dark:border-white/10 dark:text-gray-400">
                        Todo lo de la lista ya se bajó. Lo que agregues ahora va a formar el
                        <span class="font-semibold">lote {{ \App\Models\GuiaBorrador::proximoNumero() }}</span>.
                    </p>
                @endif

                <div class="space-y-2">
                    @php $corteDibujado = false; @endphp

                    @forelse($lista as $g)
                        @php
                            $tel = preg_replace('/\D/', '', (string) ($g['telefono'] ?? ''));
                            $rep = $tel !== '' && ($g['pendiente'] ?? true) && ($conteoTel[$tel] ?? 0) > 1;

                            // Lo que está raro en esta guía, si hay algo.
                            $avisos  = \App\Services\RevisarGuia::de($g);
                            $conMal  = \App\Services\RevisarGuia::tieneError($g);

                            $esPend = $g['pendiente'] ?? true;
                        @endphp

                        {{-- La línea de corte. La lista va de lo más nuevo a lo
                             más viejo, así que arriba están las que esperan y
                             abajo las que ya bajaste: la línea cae justo en el
                             medio y dice, literal, hasta dónde llegaste. --}}
                        @if(! $esPend && ! $corteDibujado)
                            @php $corteDibujado = true; @endphp
                            <div class="flex items-center gap-3 py-1">
                                <div class="h-px flex-1 bg-success-400/60"></div>
                                <span class="whitespace-nowrap rounded-full bg-success-50 px-3 py-1 text-xs font-bold text-success-700 dark:bg-success-500/10 dark:text-success-400">
                                    ✅ Hasta aquí ya descargaste
                                </span>
                                <div class="h-px flex-1 bg-success-400/60"></div>
                            </div>
                        @endif

                        <div wire:key="guia-{{ $g['id'] ?? $loop->index }}" @class([
                            'flex items-start gap-3 rounded-xl border p-3 shadow-sm transition',
                            'bg-white dark:bg-gray-900',
                            'border-danger-300 dark:border-danger-500/50'   => $rep || $conMal,
                            'border-warning-300 dark:border-warning-500/50' => ! $rep && ! $conMal && $avisos,
                            'border-primary-300 dark:border-primary-500/50' => $loop->first && ! $rep && ! $conMal && ! $avisos,
                            'border-gray-200 dark:border-white/10'          => ! $loop->first && ! $rep && ! $conMal && ! $avisos,
                        ]) x-data="{ menu: false }">

                            {{-- 👆 Tocar la tarjeta abre una ventana con botones grandes
                                 (Wil: los íconos chiquitos no se atinan en el teléfono). --}}
                            <template x-teleport="body">
                                <div x-show="menu" x-cloak x-transition.opacity
                                     class="fixed inset-0 z-50 flex items-end justify-center bg-black/60 p-3 sm:items-center"
                                     x-on:click.self="menu = false" x-on:keydown.escape.window="menu = false">
                                    <div class="w-full max-w-sm rounded-2xl bg-white p-4 shadow-xl dark:bg-gray-900">
                                        <div class="mb-1 text-lg font-bold text-gray-950 dark:text-white">{{ $g['tel_legible'] ?? $g['telefono'] }}</div>
                                        <div class="mb-1 text-sm text-gray-600 dark:text-gray-300">{{ $g['nombre'] }}</div>
                                        <div class="mb-4 text-xs text-gray-500 dark:text-gray-400">
                                            {{ $g['municipio'] }} · {{ $g['descripcion'] }}
                                            @if(! empty($g['guia'])) · Guía <b>{{ $g['guia'] }}</b>@endif
                                        </div>

                                        <div class="grid gap-2">
                                            <button type="button"
                                                class="w-full rounded-xl px-4 py-3 text-left text-base font-semibold text-white {{ ($g['enviado'] ?? false) ? 'bg-success-600' : 'bg-danger-600' }}"
                                                data-msg="{{ \App\Models\GuiaBorrador::mensajeCliente($g) }}"
                                                x-on:click="bcCopiarGuia($el, {{ $g['id'] ?? 0 }}, $wire); menu = false">
                                                {{ ($g['enviado'] ?? false) ? '✅ Enlace ya enviado · copiar otra vez' : '📋 Copiar mensaje para el cliente' }}
                                            </button>

                                            @if(! empty($g['express_id']))
                                                {{-- En el celular se DESCARGA (para abrirla en Print Label);
                                                     en la computadora se abre para imprimir. --}}
                                                @php $esCel = (bool) preg_match('/Android|iPhone|iPad|Mobile/i', (string) request()->header('User-Agent')); @endphp
                                                <a href="{{ route('etiquetas.pdf', array_filter(['id' => $g['express_id'], 'marcar' => 1, 'descargar' => $esCel ? 1 : null])) }}" @unless($esCel) target="_blank" @endunless
                                                   x-on:click="{{ ($g['impresa'] ?? false) ? "if (! confirm('Esta etiqueta ya se imprimió. ¿Imprimirla otra vez?')) { \$event.preventDefault(); return; } " : '' }}menu = false"
                                                   class="block w-full rounded-xl px-4 py-3 text-base font-semibold {{ ($g['impresa'] ?? false) ? 'bg-amber-600 text-white' : 'bg-gray-800 text-white dark:bg-gray-700' }}">
                                                    {{ ($g['impresa'] ?? false) ? ($esCel ? '🔁 Descargar etiqueta otra vez (ya impresa)' : '🔁 Reimprimir etiqueta (ya impresa)') : ($esCel ? '⬇️ Descargar etiqueta para imprimir' : '🖨️ Imprimir etiqueta') }}
                                                </a>
                                            @else
                                                <div class="w-full rounded-xl bg-gray-100 px-4 py-3 text-sm text-gray-500 dark:bg-white/5 dark:text-gray-400">
                                                    🖨️ La etiqueta estará lista cuando la guía esté creada en Express.
                                                </div>
                                            @endif

                                            @if($urlChat = $this->chatUrl($g['telefono'] ?? null))
                                                <a href="{{ $urlChat }}" x-on:click="menu = false"
                                                   class="block w-full rounded-xl bg-success-600 px-4 py-3 text-base font-semibold text-white">
                                                    💬 Ir al chat del cliente
                                                </a>
                                            @endif

                                            <button type="button" wire:click="editar({{ $g['id'] ?? 0 }})" x-on:click="menu = false"
                                                class="w-full rounded-xl bg-warning-500 px-4 py-3 text-left text-base font-semibold text-white">
                                                ✏️ Corregir la guía
                                            </button>

                                            <button type="button" wire:click="quitar({{ $g['id'] ?? 0 }})"
                                                wire:confirm="¿Quitar esta guía de la lista?" x-on:click="menu = false"
                                                class="w-full rounded-xl border border-danger-400 px-4 py-3 text-left text-base font-semibold text-danger-600 dark:text-danger-400">
                                                🗑️ Quitar de la lista
                                            </button>

                                            <button type="button" x-on:click="menu = false"
                                                class="mt-1 w-full rounded-xl px-4 py-2 text-sm text-gray-500 dark:text-gray-400">
                                                Cerrar
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </template>

                            <div class="min-w-0 flex-1 cursor-pointer" x-on:click="menu = true" title="Tocar para ver las opciones">
                                {{-- En el teléfono: aviso de que se toca para ver opciones. --}}
                                <div class="mb-1 flex justify-end sm:hidden"><span class="rounded-full bg-gray-100 px-2 py-0.5 text-[11px] font-semibold text-gray-500 dark:bg-white/10 dark:text-gray-300">Tocar para opciones ›</span></div>
                                {{-- El teléfono arriba y en grande: es el dato con
                                     el que se busca una guía, se cruza con el chat
                                     y se rastrea el paquete. El nombre sirve para
                                     saber de quién es; el número, para trabajar. --}}
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class="font-mono text-base font-bold tracking-wide text-primary-600 dark:text-primary-400">
                                        {{ $g['tel_legible'] ?? $g['telefono'] }}
                                    </span>
                                    @if($loop->first)
                                        <x-filament::badge color="primary" size="xs">última</x-filament::badge>
                                    @endif
                                    @if($rep)
                                        <x-filament::badge color="danger" size="xs">repetido</x-filament::badge>
                                    @endif
                                    @if($conMal)
                                        <x-filament::badge color="danger" size="xs">revisar</x-filament::badge>
                                    @endif

                                    {{-- En qué lote está. Sin esto no habría cómo
                                         saber cuál ya se subió a Sistrack. --}}
                                    @if($g['pendiente'] ?? true)
                                        <x-filament::badge color="warning" size="xs">espera lote</x-filament::badge>
                                    @else
                                        <x-filament::badge color="gray" size="xs">lote {{ $g['lote'] }}</x-filament::badge>
                                    @endif
                                </div>

                                <div class="truncate text-sm font-semibold text-gray-950 dark:text-white">
                                    {{ $g['nombre'] }}
                                </div>

                                {{-- Cuándo se armó y quién la armó. Con varias
                                     personas metiendo guías en la misma cola,
                                     uno mira la lista y no sabe cuáles son
                                     suyas. --}}
                                @if(($g['cuando'] ?? '') !== '' || ($g['quien'] ?? null))
                                    <p class="mt-0.5 text-xs text-gray-400 dark:text-gray-500">
                                        @if(($g['cuando'] ?? '') !== '')
                                            🕐 {{ $g['cuando'] }}
                                        @endif
                                        @if($g['quien'] ?? null)
                                            · <span class="font-semibold">{{ $g['quien'] }}</span>
                                        @endif
                                    </p>
                                @endif

                                {{-- Sin el teléfono: ya va arriba en grande. --}}
                                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                    {{ $g['municipio'] }}, {{ $g['departamento'] }}
                                </p>

                                <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                    {{ $g['descripcion'] }}
                                    @if($g['cobrar'] > 0)
                                        · <span class="font-semibold text-success-600 dark:text-success-400">Cobrar ${{ number_format($g['cobrar'], 2) }}</span>
                                    @else
                                        · <span class="font-medium">Pagado</span>
                                    @endif
                                </p>

                                {{-- Lo que está raro en esta guía. Se dice acá, donde
                                     todavía se puede corregir con el lápiz, y no
                                     después de que el paquete ya salió. --}}
                                @if($avisos)
                                    <div class="mt-1.5 space-y-0.5">
                                        @foreach($avisos as $a)
                                            <p @class([
                                                'text-xs font-medium',
                                                'text-danger-600 dark:text-danger-400'   => $a['nivel'] === 'error',
                                                'text-warning-600 dark:text-warning-400' => $a['nivel'] !== 'error',
                                            ])>
                                                {{ $a['nivel'] === 'error' ? '⚠' : '👁' }} {{ $a['texto'] }}
                                            </p>
                                        @endforeach
                                    </div>
                                @endif
                            </div>

                            {{-- En el teléfono no se muestran (se atinaban mal): todo
                                 está en la ventana que se abre al tocar la tarjeta. --}}
                            <div class="hidden flex-none items-center gap-1.5 sm:flex">
                                {{-- Mensaje listo para el cliente: se puede mandar YA, sin esperar el PDF.
                                     Rojo = falta mandarlo · Verde = ya enviado. --}}
                                {{-- El mensaje viaja en un atributo, NO en el estado de Alpine.
                                     Alpine solo llena su estado la primera vez que dibuja la fila:
                                     si se guardara ahí, al corregir la guía el botón seguiría
                                     copiando el texto viejo. En el atributo, Livewire lo refresca. --}}
                                <div x-data="{}">
                                    <x-filament::button
                                        size="xs"
                                        :color="($g['enviado'] ?? false) ? 'success' : 'danger'"
                                        data-msg="{{ \App\Models\GuiaBorrador::mensajeCliente($g) }}"
                                        x-on:click.stop="bcCopiarGuia($el, {{ $g['id'] ?? 0 }}, $wire)">
                                        {{ ($g['enviado'] ?? false) ? '✅ Enlace enviado' : '📋 Copiar mensaje' }}
                                    </x-filament::button>
                                </div>

                                {{-- 💬 Directo al chat de ese cliente (Wil). --}}
                                @if($urlChat = $this->chatUrl($g['telefono'] ?? null))
                                    <x-filament::icon-button tag="a" :href="$urlChat"
                                        icon="heroicon-m-chat-bubble-left-right" color="success" size="sm"
                                        label="Abrir el chat de este cliente" />
                                @endif

                                {{-- 🖨️ Etiqueta de esta guía (ya creada en Express). Verde = ya
                                     se imprimió; gris = todavía no. Abre el PDF y queda marcada. --}}
                                @if(! empty($g['express_id']))
                                    <x-filament::icon-button tag="a" target="_blank"
                                        :href="route('etiquetas.pdf', ['id' => $g['express_id'], 'marcar' => 1])"
                                        icon="heroicon-m-printer" :color="($g['impresa'] ?? false) ? 'success' : 'gray'" size="sm"
                                        :label="($g['impresa'] ?? false) ? 'Etiqueta ya impresa — tocar para reimprimir' : 'Imprimir la etiqueta de esta guía'" />
                                @endif

                                <x-filament::icon-button
                                    icon="heroicon-m-pencil-square" color="warning" size="sm"
                                    wire:click="editar({{ $g['id'] ?? 0 }})" label="Corregir esta guía" />

                                <x-filament::icon-button
                                    icon="heroicon-m-x-mark" color="danger" size="sm"
                                    wire:click="quitar({{ $g['id'] ?? 0 }})"
                                    wire:confirm="¿Quitar esta guía de la lista?" label="Quitar de la lista" />
                            </div>
                        </div>
                    @empty
                        <div class="rounded-xl border border-dashed border-gray-300 p-6 text-center text-sm text-gray-500 dark:border-white/10 dark:text-gray-400">
                            Aún no has agregado guías.<br>
                            Pegá una orden arriba y tocá <span class="font-semibold">"Agregar a la lista"</span>.
                        </div>
                    @endforelse
                </div>

                {{-- Acá abajo YA NO va el botón de bajar el lote: se subió
                     arriba de la lista. Quedaba pegado a los de volver a bajar
                     un lote cerrado, y equivocarse de botón significa mandarle
                     a Sistrack un archivo que ya subiste. --}}

                {{-- Volver a bajar un lote ya cerrado: pasa que se pierde el
                     archivo o que Sistrack rechaza la carga. No reabre nada. --}}
                @php
                    $lotes = collect($lista)->reject(fn ($g) => $g['pendiente'] ?? true)
                        ->groupBy('lote')->sortKeysDesc();
                @endphp

                @if($lotes->count())
                    <div class="mt-4 flex flex-wrap items-center gap-2">
                        <span class="text-xs font-semibold text-gray-500 dark:text-gray-400">
                            Bajar de nuevo:
                        </span>
                        @foreach($lotes as $n => $g)
                            <x-filament::button size="xs" color="gray"
                                wire:click="bajarLote({{ $n }})" wire:key="lote-{{ $n }}">
                                Lote {{ $n }} ({{ $g->count() }})
                            </x-filament::button>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>

        {{-- ─────────── FOTOS ─────────── --}}
        <div @class(['hidden' => $seccion !== 'fotos'])>
            @include('filament.partials.subir-fotos')
        </div>

    </div>

    {{-- Barra de progreso: al agregar una guía y al mandar a Express. Avanza
         con cada paso real (la guía guardada, cada orden que Express aceptó). --}}
    <div wire:ignore x-data="{ on: false, h: 0, t: 0, mal: 0, tit: '', det: '', fin: false }"
         @bc-prog.window="Object.assign($data, $event.detail)"
         x-show="on" x-cloak role="status" aria-live="polite"
         style="position:fixed;left:50%;bottom:24px;transform:translateX(-50%);z-index:9999;width:min(440px,calc(100vw - 24px));background:#fff;color:#111;border:1px solid rgba(148,163,184,.4);border-radius:14px;padding:11px 14px 10px;box-shadow:0 10px 30px rgba(0,0,0,.2)">
        <div style="display:flex;justify-content:space-between;gap:10px;font-size:13.5px;font-weight:700;margin-bottom:7px">
            <span x-text="tit"></span>
            <b x-show="t > 1" x-text="h + ' de ' + t"></b>
        </div>
        <div style="height:9px;border-radius:99px;background:rgba(148,163,184,.25);overflow:hidden">
            <i style="display:block;height:100%;border-radius:99px;transition:width .35s ease"
               :style="'width:' + (t ? Math.round(h * 100 / t) : 0) + '%;background:' + (mal ? '#f59e0b' : '#22c55e')"></i>
        </div>
        <div style="font-size:12px;opacity:.75;margin-top:6px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis" x-text="det"></div>
    </div>
</x-filament-panels::page>

{{-- Si falta un campo, lo resalta y salta a él (útil en el teléfono) --}}
@push('scripts')
    <script>
    // Copia el mensaje del cliente leyéndolo del atributo en el momento del clic.
    // Así siempre sale la versión corregida más reciente, no la que había cuando
    // se dibujó la fila. Solo se marca como enviado si de verdad se copió.
    window.bcCopiarGuia = async function (boton, id, wire) {
        const texto = boton.dataset.msg || '';
        if (!texto) return;

        let copiado = false;
        try {
            await navigator.clipboard.writeText(texto);
            copiado = true;
        } catch (e) {
            // Respaldo para navegadores viejos o conexiones sin candado.
            const ta = document.createElement('textarea');
            ta.value = texto;
            ta.style.cssText = 'position:fixed;top:-1000px;opacity:0';
            document.body.appendChild(ta);
            ta.select();
            try { copiado = document.execCommand('copy'); } catch (err) {}
            ta.remove();
        }

        if (!copiado) {
            alert('No se pudo copiar. Tocá y mantené sobre el mensaje para copiarlo a mano.');
            return;
        }

        if (id && wire) wire.marcarEnviado(id);
    };
    </script>


    <script>
        document.addEventListener('livewire:init', () => {
            Livewire.on('enfocar-campo', (e) => {
                const campo = (e && (e.campo ?? e[0]?.campo)) || null;
                if (!campo) return;
                setTimeout(() => {
                    const el = document.querySelector('[wire\\:model="data.' + campo + '"], [id$="data.' + campo + '"]')
                        || document.querySelector('[name="data.' + campo + '"]');
                    if (!el) return;
                    el.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    try { el.focus({ preventScroll: true }); } catch (err) {}
                    const caja = el.closest('.fi-fo-field-wrp') || el;
                    caja.style.transition = 'box-shadow .2s';
                    caja.style.boxShadow = '0 0 0 3px rgba(239,68,68,.45)';
                    setTimeout(() => { caja.style.boxShadow = ''; }, 1800);
                }, 60);
            });

            // Al tocar el lápiz de una guía, sube al formulario para no buscarlo.
            Livewire.on('ir-al-formulario', () => {
                setTimeout(() => {
                    const f = document.getElementById('bc-formulario');
                    if (f) f.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }, 120);
            });
        });
    </script>

    <script src="https://cdn.jsdelivr.net/npm/jsqr@1.4.0/dist/jsQR.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/tesseract.js@5/dist/tesseract.min.js"></script>
    <script>
    (() => {
        const input = document.getElementById('fotos-input');
        const cont  = document.getElementById('resultados');
        // "let" y no "const": el token se renueva mientras la página está
        // abierta. Con "const" quedaba fijo el de la hora en que se abrió, y
        // a las dos horas el servidor lo rechazaba con "CSRF token mismatch".
        let token = document.querySelector('meta[name="csrf-token"]')?.content;

        // Tres cuentas separadas, no dos. Antes "fallo" mezclaba las que no
        // tenían QR con las que no se pudieron subir, y el cartel final decía
        // "17 sin QR" cuando en realidad las 17 tenían QR y lo que había
        // fallado era la subida. Un cartel que miente sobre la causa manda a
        // buscar el problema en el lugar equivocado.
        let ok = 0, fallo = 0, sinQr = 0, repetidas = 0;
        let guiasTanda = new Set();

        /**
         * Pide un token nuevo al servidor. true si lo consiguió.
         *
         * false quiere decir que la sesión se cerró del todo: ahí no hay token
         * que valga, hay que volver a entrar.
         */
        async function refrescarToken() {
            try {
                const r = await fetch('{{ route('token.fresco') }}', {
                    headers: { 'Accept': 'application/json' },
                    credentials: 'same-origin',
                    cache: 'no-store',
                });
                if (!r.ok) return false;

                const d = await r.json();
                if (!d || !d.token) return false;

                token = d.token;
                const meta = document.querySelector('meta[name="csrf-token"]');
                if (meta) meta.setAttribute('content', d.token);
                return true;
            } catch (e) {
                return false;
            }
        }

        // Mientras la página esté abierta, cada 10 minutos. Así la sesión no
        // vence nunca con la página a la vista, que es justo el caso del
        // teléfono abierto en Guías toda la mañana.
        setInterval(refrescarToken, 10 * 60 * 1000);

        // Y al volver a la pestaña después de un rato en otra app: el
        // intervalo se frena cuando el teléfono duerme la página.
        document.addEventListener('visibilitychange', () => {
            if (!document.hidden) refrescarToken();
        });

        /*
         * SALIR DE LA PANTALLA A MEDIA TANDA.
         *
         * El teléfono duerme la página cuando salís a otra app o se apaga la
         * pantalla, y con ella se para la subida. Tres cosas para que no se
         * pierda nada:
         *  1. Mientras sube, la pantalla se mantiene encendida sola (Wake Lock).
         *  2. Si una foto se cortó porque la página se durmió, al volver se
         *     reintenta sola, sin tocar nada.
         *  3. El servidor ya no hace esperar a la IA: cada foto sube en un
         *     par de segundos y la etiqueta se lee después, del lado del
         *     servidor, aunque cierres la pantalla.
         */
        let huboPausa = false;
        let subiendo = false;
        let candado = null;

        async function pantallaEncendida() {
            try {
                if ('wakeLock' in navigator && !candado) {
                    candado = await navigator.wakeLock.request('screen');
                    candado.addEventListener('release', () => { candado = null; });
                }
            } catch (e) { candado = null; }
        }

        function soltarPantalla() {
            try { if (candado) candado.release(); } catch (e) {}
            candado = null;
        }

        document.addEventListener('visibilitychange', () => {
            if (document.hidden) {
                if (subiendo) huboPausa = true;
            } else if (subiendo) {
                // Al volver, el candado de la pantalla se perdió: se pide otro.
                pantallaEncendida();
            }
        });

        /** Espera a que la página vuelva a estar a la vista. */
        function cuandoVisible() {
            if (!document.hidden) return Promise.resolve();
            return new Promise((r) => {
                const f = () => { if (!document.hidden) { document.removeEventListener('visibilitychange', f); r(); } };
                document.addEventListener('visibilitychange', f);
            });
        }

        // Carga la imagen a un canvas (reducida) para leer el QR.
        const aCanvas = (img, maxLado) => {
            const escala = Math.min(1, maxLado / Math.max(img.width, img.height));
            const c = document.createElement('canvas');
            c.width = Math.round(img.width * escala);
            c.height = Math.round(img.height * escala);
            c.getContext('2d', { willReadFrequently: true }).drawImage(img, 0, 0, c.width, c.height);
            return c;
        };

        const recorte = (img, x, y, w, h, escala) => {
            const c = document.createElement('canvas');
            c.width = Math.round(w * escala); c.height = Math.round(h * escala);
            c.getContext('2d', { willReadFrequently: true })
             .drawImage(img, x, y, w, h, 0, 0, c.width, c.height);
            return c;
        };

        const leerCanvas = (c) => {
            const ctx = c.getContext('2d', { willReadFrequently: true });
            const d = ctx.getImageData(0, 0, c.width, c.height);
            const r = jsQR(d.data, c.width, c.height, { inversionAttempts: 'attemptBoth' });
            return r ? r.data : null;
        };

        // Busca el QR: primero con la API nativa, luego con jsQR probando la imagen
        // completa y por zonas (el QR suele ir abajo a la derecha).
        async function leerQR(file, img) {
            try {
                if ('BarcodeDetector' in window) {
                    const det = new BarcodeDetector({ formats: ['qr_code'] });
                    const res = await det.detect(await createImageBitmap(file));
                    if (res && res.length) return res[0].rawValue;
                }
            } catch (e) {}

            // jsQR acierta más con imágenes CHICAS: se prueba de menor a mayor.
            for (const lado of [640, 520, 760, 440, 900, 1100]) {
                const t = leerCanvas(aCanvas(img, lado));
                if (t) return t;
            }

            // Respaldo: por zonas (mosaico con traslape), cada una en tamaño chico.
            const W = img.width, H = img.height;
            const tw = W * 0.55, th = H * 0.45;
            for (const fy of [0, 0.22, 0.44, 0.55]) {
                for (const fx of [0, 0.22, 0.45]) {
                    const x = W * fx, y = H * fy;
                    const w = Math.min(tw, W - x), h = Math.min(th, H - y);
                    if (w < 40 || h < 40) continue;
                    const esc = Math.min(1, 620 / Math.max(w, h));
                    const t = leerCanvas(recorte(img, x, y, w, h, esc));
                    if (t) return t;
                }
            }
            return null;
        }

        // Ninguna espera se puede quedar colgada. Si un paso tarda de más se
        // sigue con un valor de respaldo. Sin esto, la pantalla se quedaba
        // "pegada" sin mostrar ningún error, que es como se veía la falla.
        function conLimite(promesa, ms, respaldo) {
            return Promise.race([
                promesa,
                new Promise((r) => setTimeout(() => r(respaldo), ms)),
            ]);
        }

        // Lee el texto de la parte de arriba de la etiqueta (donde va "Para: nombre teléfono")
        // para sacar el número del cliente. Se hace una sola vez y en zona recortada, para que sea rápido.
        //
        // OJO: esto descarga un modelo de reconocimiento de texto desde internet.
        // Si la descarga se traba, la espera nunca termina y TODA la subida se
        // detiene ahí. Por eso arriba está el límite de tiempo: el nombre y el
        // teléfono son un extra; la foto es lo importante y debe subir igual.
        let lector = null;
        async function leerDatosCliente(img) {
            try {
                if (typeof Tesseract === 'undefined') return {};
                if (!lector) {
                    lector = await conLimite(Tesseract.createWorker('eng'), 15000, null);
                    if (!lector) return {};
                }

                const c = recorte(img, img.width * 0.03, img.height * 0.10, img.width * 0.95, img.height * 0.25,
                                  Math.min(2, 1700 / (img.width * 0.95)));

                const res = await conLimite(lector.recognize(c), 12000, null);
                if (!res) return {};

                const data = res.data;
                const t = (data.text || '').replace(/\s+/g, ' ');

                const tel = t.match(/(?:^|[^\d])([267]\d{3})[\s.-]?(\d{4})(?![\d])/);
                const nom = t.match(/Para:?\s*([A-Za-zÀ-ÿ' ]{3,60})/i);

                return {
                    telefono: tel ? (tel[1] + ' ' + tel[2]) : null,
                    nombre: nom ? nom[1].trim() : null,
                };
            } catch (e) {
                return {};
            }
        }

        const sacarGuia = (txt) => {
            if (!txt) return null;
            const m = String(txt).match(/(\d{5,10})\s*$/) || String(txt).match(/(\d{5,10})/);
            return m ? m[1] : null;
        };

        const tarjeta = (nombre, src) => {
            const d = document.createElement('div');
            d.style.cssText = 'display:flex;gap:12px;align-items:center;border:1px solid #e5e7eb;border-radius:12px;padding:10px;background:#fff';
            d.innerHTML = `<a href="${src}" target="_blank" rel="noopener" title="Abrir la foto en grande">
                  <img src="${src}" style="width:64px;height:64px;object-fit:cover;border-radius:8px;flex:none;cursor:zoom-in">
                </a>
                <div style="flex:1;min-width:0">
                  <div style="font-size:12.5px;color:#6b7280;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">${nombre}</div>
                  <div class="estado" style="font-weight:700;font-size:14px;margin-top:3px">Leyendo QR…</div>
                  <div class="acciones" style="display:flex;flex-wrap:wrap;gap:6px;margin-top:7px"></div>
                </div>`;
            cont.prepend(d);
            return d;
        };

        let loteActual = null;

        // ---- Barra de progreso ----
        const caja    = document.getElementById('progreso-caja');
        const barra   = document.getElementById('progreso-barra');
        const pTexto  = document.getElementById('progreso-texto');
        const pNum    = document.getElementById('progreso-num');
        const pDet    = document.getElementById('progreso-detalle');

        function progreso(hechas, total, texto, detalle) {
            caja.style.display = 'block';
            barra.style.width = total ? Math.round((hechas / total) * 100) + '%' : '0%';
            pNum.textContent = hechas + ' de ' + total;
            if (texto)   pTexto.textContent = texto;
            if (detalle !== undefined) pDet.innerHTML = detalle;
        }

        input.addEventListener('change', async () => {
            const files = [...input.files];
            if (!files.length) return;
            ok = 0; fallo = 0; sinQr = 0; repetidas = 0;
            guiasTanda = new Set();
            cont.innerHTML = '';
            // Todas las fotos de esta tanda comparten el mismo lote.
            loteActual = new Date().toISOString().slice(0, 19).replace('T', ' ');
            progreso(0, files.length, 'Revisando la sesión…', '');

            // Token nuevo ANTES de empezar. Si la página estuvo abierta horas,
            // el que tiene ya no sirve — y sin esto se descubría recién con la
            // primera foto rechazada, y después con las otras dieciséis.
            const sesionViva = await refrescarToken();

            if (!sesionViva) {
                progreso(0, files.length, 'Se cerró la sesión',
                    '<b style="color:#dc2626">Entrá de nuevo al panel en otra pestaña y después '
                    + 'volvé a elegir las fotos acá.</b> No se subió ninguna todavía.');
                input.value = '';
                return;
            }

            progreso(0, files.length, 'Procesando fotos…',
                '📱 <b>Dejá esta pantalla abierta hasta que termine.</b> Si salís, al volver sigue sola.');

            subiendo = true;
            huboPausa = false;
            pantallaEncendida();

            let i = 0;
            for (const file of files) {
                i++;
                progreso(i - 1, files.length, 'Leyendo foto ' + i + '…');

                const url = URL.createObjectURL(file);
                const img = new Image();
                await new Promise(r => { img.onload = r; img.onerror = r; img.src = url; });

                const texto = await leerQR(file, img);
                const guia = sacarGuia(texto);

                /*
                 * Sin QR la foto SE SUBE IGUAL, sin número de guía.
                 *
                 * Antes acá se frenaba: aparecía un campo pidiendo el número
                 * escrito a mano y la foto no entraba hasta que alguien lo
                 * tecleaba. Si cerrabas la página, la foto se perdía.
                 *
                 * Pero para mandarle la foto al cliente la guía no sirve —
                 * sirve el TELÉFONO. La guía es para el rastreo, y eso se
                 * completa después o no se completa.
                 *
                 * Así que entra igual y lo que falte se escribe abajo, en la
                 * lista, con la foto ya guardada y a la vista. Se sigue
                 * contando como "sin leer" para que sepas cuáles mirar.
                 */
                if (!guia) {
                    // Solo "sin QR", no "fallo": la foto se va a subir igual.
                    // Si además falla la subida, eso lo cuenta subir() aparte.
                    sinQr++;

                    progreso(i - 1, files.length, 'Sin QR · leyendo el teléfono…');
                    const datos = await conLimite(leerDatosCliente(img), 15000, {});

                    const card = tarjeta(file.name, url);
                    const est = card.querySelector('.estado');
                    const acc = card.querySelector('.acciones');

                    const r = await subir(file, '', est, acc, datos, img);

                    if (r && r.ok) {
                        est.innerHTML = datos && datos.telefono
                            ? '<span style="color:#b45309">⚠ Sin QR — se guardó con el teléfono '
                              + datos.telefono + '. Revisalo en la lista de abajo.</span>'
                            : '<span style="color:#b45309">⚠ Sin QR y sin teléfono — se guardó igual. '
                              + 'Escribile el teléfono en la lista de abajo.</span>';
                    }

                    const ver = document.createElement('a');
                    ver.href = url; ver.target = '_blank'; ver.rel = 'noopener';
                    ver.textContent = '🔍 Ver foto grande';
                    ver.style.cssText = 'background:#f1f5f9;border:1px solid #e5e7eb;border-radius:8px;padding:7px 12px;font-size:13px;font-weight:600;color:#334155;text-decoration:none';
                    acc.appendChild(ver);

                    progreso(i, files.length, 'Procesando fotos…', resumen());
                    continue;
                }

                // Dos fotos de la misma guía en la misma tanda se guardan como
                // UNA: la segunda reemplaza a la primera. Es lo correcto —es
                // el mismo paquete— pero baja la cuenta, y sin decirlo parecía
                // que se habían perdido fotos: subías 17 y veías 12.
                if (guiasTanda.has(guia)) repetidas++;
                guiasTanda.add(guia);

                progreso(i - 1, files.length, 'Guía ' + guia + ' · leyendo datos…');
                const datos = await conLimite(leerDatosCliente(img), 15000, {});
                const r = await subir(file, guia, null, null, datos, img);

                // Si falló, ANTES no se veía nada: la tarjeta solo se creaba
                // cuando el QR no se leía. Ahora la falla se muestra y se puede
                // reintentar sin volver a elegir la foto.
                if (r && !r.ok) {
                    const card = tarjeta(file.name + ' · guía ' + guia, url);
                    const est2 = card.querySelector('.estado');
                    const acc2 = card.querySelector('.acciones');
                    est2.innerHTML = '<span style="color:#dc2626">✕ ' + (r.error || 'No se pudo subir') + '</span>';

                    const rb = document.createElement('button');
                    rb.type = 'button'; rb.textContent = '🔄 Reintentar';
                    rb.style.cssText = 'background:#2563eb;color:#fff;border:none;border-radius:8px;padding:8px 14px;font-weight:700;font-size:13px;cursor:pointer';
                    rb.addEventListener('click', async () => {
                        rb.disabled = true;
                        est2.textContent = 'Reintentando…';
                        const r2 = await subir(file, guia, est2, acc2, datos, img);
                        rb.disabled = false;
                        if (r2 && r2.ok) rb.remove();
                    });
                    acc2.appendChild(rb);
                }

                progreso(i, files.length, 'Procesando fotos…', resumen());
            }

            input.value = '';
            subiendo = false;
            soltarPantalla();

            // La IA termina de leer las etiquetas en el servidor unos segundos
            // después: se refresca la lista otra vez para que aparezcan los
            // teléfonos que leyó.
            [25000, 60000].forEach((ms) => setTimeout(() => {
                try { if (window.Livewire) window.Livewire.dispatch('fotos-subidas'); } catch (e) {}
            }, ms));

            // Las fotos suben por fuera de Livewire —el QR se lee acá, en el
            // navegador— así que el panel no se entera de que hay fotos nuevas.
            // Este aviso es el que hace aparecer la lista de "mandarles la foto
            // por el chat" sin tener que recargar la página a mano.
            try {
                if (ok > 0 && window.Livewire) window.Livewire.dispatch('fotos-subidas');
            } catch (e) {}

            // El título dice lo más grave que pasó, no lo primero que se contó.
            // Una subida fallida pesa más que un QR ilegible: la foto sin QR
            // igual quedó guardada, la que falló no está en ningún lado.
            const titulo = fallo
                ? 'Terminó con ' + fallo + (fallo === 1 ? ' foto que NO se subió' : ' fotos que NO se subieron')
                : (sinQr ? '¡Listo! (' + sinQr + ' sin QR, revisalas abajo)' : '¡Listo! Todas guardadas ✅');

            progreso(files.length, files.length, titulo,
                resumen() +
                @js($this->enlaceGuias()
                    ? ' &nbsp;·&nbsp; <a href="' . $this->enlaceGuias() . '" style="color:#2563eb;font-weight:700">Ver las guías →</a>'
                    : ''));

            try { if (window.Livewire) Livewire.dispatch('$refresh'); } catch (e) {}
        });

        /*
         * "Compartir foto y texto": en el teléfono abre el menú de compartir
         * con la foto Y el texto juntos; se elige WhatsApp y el chat del
         * cliente. Si el teléfono o el navegador no lo permiten (en la PC, por
         * ejemplo), copia el texto y abre la foto para guardarla.
         */
        window.bcCompartirFoto = async function (b) {
            const url = b.dataset.url, texto = b.dataset.texto || '', nombre = b.dataset.nombre || 'foto.jpg';
            const antes = b.textContent;
            b.disabled = true; b.textContent = 'Preparando…';
            try {
                const blob = await (await fetch(url, { credentials: 'same-origin' })).blob();
                const archivo = new File([blob], nombre, { type: blob.type || 'image/jpeg' });
                if (navigator.canShare && navigator.canShare({ files: [archivo] })) {
                    await navigator.share({ files: [archivo], text: texto });
                    b.textContent = '✓ Compartida';
                    return;
                }
                throw new Error('sin compartir');
            } catch (e) {
                if (e && e.name === 'AbortError') { b.textContent = antes; return; }
                try { await navigator.clipboard.writeText(texto); } catch (x) {}
                window.open(url, '_blank');
                b.textContent = '✓ Texto copiado · foto abierta';
            } finally {
                b.disabled = false;
                setTimeout(() => { b.textContent = antes; }, 2500);
            }
        };

        /*
         * "Copiar imagen": deja la FOTO en el portapapeles, para pegarla en el
         * chat de WhatsApp (en la PC con Ctrl+V; en el teléfono, mantener
         * apretado el cuadro de escribir → Pegar).
         *
         * El portapapeles solo acepta PNG, así que la foto se pasa a PNG en el
         * momento. El ClipboardItem se arma al toque, con la imagen "en
         * camino": Safari y algunos teléfonos solo dejan copiar si se hace en
         * el mismo instante del toque.
         *
         * Si el navegador no deja copiar imágenes, se abre la foto: ahí se
         * mantiene apretada y se elige "Copiar imagen" del propio teléfono.
         */
        window.bcCopiarImagen = function (b) {
            const url = b.dataset.url;
            const antes = b.textContent;
            const listo = (t) => { b.textContent = t; setTimeout(() => { b.textContent = antes; }, 2200); };

            const comoPng = fetch(url, { credentials: 'same-origin' })
                .then(r => r.blob())
                .then(blob => new Promise((ok, mal) => {
                    if (blob.type === 'image/png') return ok(blob);
                    const img = new Image();
                    img.onload = () => {
                        const c = document.createElement('canvas');
                        c.width = img.naturalWidth; c.height = img.naturalHeight;
                        c.getContext('2d').drawImage(img, 0, 0);
                        c.toBlob(p => p ? ok(p) : mal(new Error('png')), 'image/png');
                    };
                    img.onerror = mal;
                    img.src = URL.createObjectURL(blob);
                }));

            try {
                if (!navigator.clipboard || !window.ClipboardItem) throw new Error('sin portapapeles');
                b.textContent = 'Copiando…';
                navigator.clipboard.write([new ClipboardItem({ 'image/png': comoPng })])
                    .then(() => listo('✓ Imagen copiada'))
                    .catch(() => { window.open(url, '_blank'); listo('Mantené apretada la foto → Copiar'); });
            } catch (e) {
                window.open(url, '_blank');
                listo('Mantené apretada la foto → Copiar');
            }
        };

        // Botones de copiar de la lista guardada (funcionan aunque Livewire redibuje).
        document.addEventListener('click', async (e) => {
            const b = e.target.closest('.js-copiar');
            if (!b) return;
            const txt = b.dataset.copiar || '';
            try {
                await navigator.clipboard.writeText(txt);
            } catch (err) {
                const ta = document.createElement('textarea');
                ta.value = txt; document.body.appendChild(ta); ta.select();
                document.execCommand('copy'); ta.remove();
            }
            const antes = b.textContent;
            b.textContent = '✓ Copiado';
            setTimeout(() => { b.textContent = antes; }, 1300);
        });

        // ---- Control de "por cuál cliente voy" ----
        let enviados = 0, totalSubidas = 0;

        function actualizarContador() {
            if (!totalSubidas || !pDet) return;
            pDet.innerHTML = `📨 <b>${enviados} de ${totalSubidas}</b> enviados`
                + (fallo ? ` · <span style="color:#dc2626">✕ ${fallo} sin leer</span>` : '');
        }

        // Marca la tarjeta en la que estás trabajando ahora.
        function marcarActiva(card) {
            document.querySelectorAll('.tarjeta-activa').forEach(c => {
                c.classList.remove('tarjeta-activa');
                if (!c.classList.contains('tarjeta-lista')) c.style.opacity = '1';
                c.style.boxShadow = 'none';
                c.style.borderColor = '#e5e7eb';
            });
            if (card.classList.contains('tarjeta-lista')) return;
            card.classList.add('tarjeta-activa');
            card.style.borderColor = '#2563eb';
            card.style.boxShadow = '0 0 0 3px rgba(37,99,235,.20)';
            card.style.opacity = '1';
        }

        // Marca la tarjeta como ya enviada (se copió el enlace = último paso).
        function marcarLista(card) {
            if (card.classList.contains('tarjeta-lista')) return;
            card.classList.add('tarjeta-lista');
            card.classList.remove('tarjeta-activa');
            card.style.borderColor = '#86efac';
            card.style.background = '#f0fdf4';
            card.style.boxShadow = 'none';
            card.style.opacity = '.6';

            const est = card.querySelector('.estado');
            if (est && !est.querySelector('.sello')) {
                const s = document.createElement('span');
                s.className = 'sello';
                s.textContent = ' ✓ Enviado';
                s.style.cssText = 'color:#059669;font-size:12.5px';
                est.appendChild(s);
            }
            enviados++;
            actualizarContador();
        }

        // Botón que copia un texto al portapapeles y avisa al tocarlo.
        // 'marcaFinal' = al copiarlo, la tarjeta queda marcada como enviada.
        function botonCopiar(etiqueta, texto, color, card, marcaFinal = false) {
            const b = document.createElement('button');
            b.type = 'button';
            b.textContent = etiqueta;
            b.style.cssText = `background:${color};color:#fff;border:none;border-radius:8px;padding:8px 12px;font-weight:700;font-size:13px;cursor:pointer`;
            b.addEventListener('click', async () => {
                const original = b.textContent;
                try {
                    await navigator.clipboard.writeText(texto);
                } catch (e) {
                    const ta = document.createElement('textarea');
                    ta.value = texto; document.body.appendChild(ta); ta.select();
                    document.execCommand('copy'); ta.remove();
                }
                b.textContent = '✓ Copiado';
                setTimeout(() => { b.textContent = original; }, 1400);

                if (card) marcaFinal ? marcarLista(card) : marcarActiva(card);
            });
            return b;
        }

        // Botón verde que abre el WhatsApp del cliente con el mensaje ya escrito.
        function agregarWhatsapp(acc, datos, guia) {
            if (!acc || acc.querySelector('.wa-btn')) return;

            const d = datos.telefono.replace(/\D/g, '');
            const enlace = location.origin + '/rastreo?guia=' + guia;
            const msg = '¡Sigue tu pedido, Baby-Confort!\n\nGuía ' + guia +
                        '\nRastréalo aquí: ' + enlace +
                        '\n\nAhí podés ver la foto de tu paquete. ¡Gracias por tu preferencia!';

            const card = acc.closest('div[style*="border"]');

            const a = document.createElement('a');
            a.className = 'wa-btn';
            a.href = 'https://wa.me/503' + d + '?text=' + encodeURIComponent(msg);
            a.target = '_blank'; a.rel = 'noopener';
            a.textContent = '💬 WhatsApp ' + datos.telefono;
            a.style.cssText = 'background:#25D366;color:#fff;border-radius:8px;padding:8px 12px;font-weight:700;font-size:13px;text-decoration:none';
            // Mandar por WhatsApp también cuenta como enviado.
            a.addEventListener('click', () => { if (card) marcarLista(card); });
            acc.prepend(a);

            acc.appendChild(botonCopiar('📞 ' + datos.telefono, datos.telefono, '#059669', card));

            if (datos.nombre) {
                const n = document.createElement('div');
                n.textContent = '👤 ' + datos.nombre;
                n.style.cssText = 'width:100%;font-size:12.5px;color:#6b7280;margin-top:2px';
                acc.appendChild(n);
            }
        }

        // Achica la foto antes de mandarla. Las cámaras de teléfono sacan
        // imágenes de 4 a 10 MB y el servidor las rechaza en silencio por
        // pasarse del límite de subida de PHP. Con el lado largo en 1600 px
        // la etiqueta se sigue leyendo perfecto y pesa unos 300 KB: sube
        // rápido con datos móviles y ocupa mucho menos disco.
        // Además de achicar, SIEMPRE reescribe a JPG si el formato no es
        // JPG ni PNG: los iPhone guardan en HEIC y el servidor no lo acepta.
        function achicar(file, img) {
            return new Promise((listo) => {
                try {
                    if (!img || !img.width || !img.height) return listo(file);

                    const yaEsBuena = file.type === 'image/jpeg' || file.type === 'image/png';
                    if (yaEsBuena && file.size <= 900 * 1024) return listo(file);

                    const c = aCanvas(img, 1600);
                    if (!c.width || !c.height) return listo(file);

                    c.toBlob((blob) => {
                        if (!blob || blob.size === 0) return listo(file);
                        listo((yaEsBuena && blob.size >= file.size) ? file : blob);
                    }, 'image/jpeg', 0.82);
                } catch (e) {
                    listo(file);
                }
            });
        }

        /** La línea de cuentas: guardadas, sin QR y las que no se subieron. */
        function resumen() {
            let t = '✅ ' + ok + ' guardadas';
            if (sinQr) t += ' · <b style="color:#b45309">⚠ ' + sinQr + ' sin QR</b>';
            if (fallo) t += ' · <b style="color:#dc2626">✕ ' + fallo + ' no se subieron</b>';
            if (repetidas) t += ' · <b style="color:#2563eb">' + repetidas
                + (repetidas === 1 ? ' era de una guía repetida' : ' eran de guías repetidas')
                + ' (quedan como una sola)</b>';
            return t;
        }

        async function subir(file, guia, est, acc, datos, img, intento = 0) {
            if (est) est.textContent = 'Subiendo guía ' + guia + '…';
            huboPausa = false;

            // Si achicar tarda de más, se manda la foto tal como vino.
            const liviana = await conLimite(achicar(file, img), 8000, file);

            const fd = new FormData();
            fd.append('guia', guia);
            fd.append('foto', liviana, 'guia-' + guia + '.jpg');
            if (datos && datos.nombre)   fd.append('nombre', datos.nombre);
            if (datos && datos.telefono) fd.append('telefono', datos.telefono);
            if (loteActual)              fd.append('lote', loteActual);

            // Y si el servidor no contesta en 60 segundos, se corta esta foto y
            // se sigue con la siguiente, en vez de detener toda la tanda.
            const corte = new AbortController();
            const reloj = setTimeout(() => corte.abort(), 60000);

            const mandar = () => fetch('{{ route('fotos.subir') }}', {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': token, 'Accept': 'application/json' },
                body: fd,
                signal: corte.signal,
            });

            try {
                let res = await mandar();

                /*
                 * 419 = el token venció a mitad de tanda. Se pide uno nuevo y
                 * se reintenta UNA vez, sin que se note.
                 *
                 * Antes el primer 419 era el principio del desastre: fallaba
                 * esa y las dieciséis siguientes, todas por lo mismo, y había
                 * que reintentarlas una por una.
                 */
                if (res.status === 419 && await refrescarToken()) {
                    res = await mandar();
                }

                clearTimeout(reloj);

                // El servidor no siempre responde JSON: si la foto se pasa del
                // límite de PHP devuelve una página de error, y antes eso se
                // veía como "error de conexión", que despistaba.
                const crudo = await res.text();
                let data = null;
                try { data = JSON.parse(crudo); } catch (e) {}

                // Si después del reintento sigue en 419, la sesión se cerró del
                // todo. Recargar la página perdería las fotos elegidas; entrar
                // en otra pestaña no: la sesión nueva se comparte, y el botón
                // Reintentar de cada tarjeta ya la va a usar.
                if (res.status === 419) {
                    fallo++;
                    const motivo = 'Se cerró la sesión. Entrá al panel en otra pestaña y tocá Reintentar acá — no hace falta volver a elegir la foto.';
                    if (est) est.innerHTML = '<span style="color:#dc2626">✕ ' + motivo + '</span>';
                    return { ok: false, error: motivo };
                }

                if (!data) {
                    fallo++;
                    const motivo = res.status === 413 ? 'La foto pesa demasiado para el servidor'
                                 : 'El servidor respondió mal (' + res.status + ')';
                    if (est) est.innerHTML = '<span style="color:#dc2626">✕ ' + motivo + '</span>';
                    return { ok: false, error: motivo };
                }

                if (data.ok) {
                    ok++;
                    if (est) est.innerHTML = `<span style="color:#059669">✓ Guía ${data.guia}</span>`;

                    if (acc) {
                        const card = acc.closest('div[style*="border"]');
                        totalSubidas++; actualizarContador();

                        acc.innerHTML = '';
                        acc.appendChild(botonCopiar('📋 Guía', data.guia, '#2563eb', card));
                        if (data.telefono) {
                            acc.appendChild(botonCopiar('📞 ' + data.telefono, data.telefono, '#059669', card));
                        }
                        // Copiar el enlace es el último paso: marca la tarjeta como enviada.
                        acc.appendChild(botonCopiar('🔗 Enlace', data.rastreo, '#7c3aed', card, true));

                        const ver = document.createElement('a');
                        ver.href = data.rastreo; ver.target = '_blank'; ver.rel = 'noopener';
                        ver.textContent = 'Abrir ↗';
                        ver.style.cssText = 'background:#f1f5f9;border:1px solid #e5e7eb;border-radius:8px;padding:8px 12px;font-size:13px;font-weight:600;color:#334155;text-decoration:none';
                        acc.appendChild(ver);
                    }
                    return { ok: true };
                } else {
                    fallo++;
                    // Laravel manda los errores de validación en "errors".
                    const motivo = data.error
                        || (data.errors && Object.values(data.errors)[0] && Object.values(data.errors)[0][0])
                        || data.message || 'Error al subir';
                    if (est) est.innerHTML = '<span style="color:#dc2626">✕ ' + motivo + '</span>';
                    return { ok: false, error: motivo };
                }
            } catch (e) {
                clearTimeout(reloj);

                // Se cortó porque la página se durmió (saliste de la
                // pantalla): al volver se reintenta sola, hasta dos veces.
                if (intento < 2 && (huboPausa || document.hidden)) {
                    if (est) est.textContent = 'Pausada · sigue al volver a esta pantalla…';
                    await cuandoVisible();
                    return subir(file, guia, est, acc, datos, img, intento + 1);
                }

                fallo++;
                const motivo = e.name === 'AbortError'
                    ? 'El servidor no respondió en 60 s'
                    : 'Error de conexión';
                if (est) est.innerHTML = '<span style="color:#dc2626">✕ ' + motivo + '</span>';
                return { ok: false, error: motivo };
            }
        }
    })();
    </script>
@endpush

@push('scripts')
<script>
    (function () {
        function avisar(d) { window.dispatchEvent(new CustomEvent('bc-prog', { detail: d })); }
        var ocupado = false;

        // 📤 A Express de a una: la barra avanza con cada orden que Express aceptó.
        window.bcExpress = async function (wire, soloUna) {
            if (ocupado) return;
            ocupado = true;
            try {
                avisar({ on: true, fin: false, tit: '📤 Preparando el envío a Express…', h: 0, t: 1, mal: 0, det: 'Revisando las guías' });
                var r = await wire.expressPreparar(!!soloUna);
                if (!r || !r.guias || !r.guias.length) { avisar({ on: false }); return; }
                var t = r.guias.length, h = 0, creadas = 0, problema = null;
                avisar({ tit: '📤 Creando órdenes en Express…', h: 0, t: t, det: '' });
                for (var i = 0; i < t; i++) {
                    var g = r.guias[i];
                    avisar({ det: (i + 1) + '. ' + g.nombre });
                    var x = null;
                    try { x = await wire.expressUna(g.id, r.lote); } catch (e) { x = { ok: false, error: 'Se cortó la conexión' }; }
                    h++;
                    if (!x || !x.ok) { problema = g.nombre + ': ' + ((x && x.error) || 'error'); avisar({ h: h, mal: 1 }); break; }
                    creadas++;
                    if (x.cobroMal) { problema = '⚠️ ' + g.nombre + ': ' + x.cobroMal + ' Se detuvo el envío.'; avisar({ h: h, mal: 1 }); break; }
                    avisar({ h: h });
                }
                avisar({ fin: true, tit: problema ? '⚠️ Se detuvo: ' + creadas + ' creadas' : '✅ ' + creadas + ' creadas en Express',
                         det: problema ? problema : 'Lote ' + r.lote });
                await wire.expressTerminar(r.lote, creadas, problema);
                setTimeout(function () { avisar({ on: false }); }, problema ? 6000 : 2500);
            } catch (e) {
                avisar({ on: false });
            } finally {
                ocupado = false;
            }
        };

        // ➕ Agregar a la lista: los pasos reales de la petición (se manda →
        // el servidor la guarda → vuelve la lista al día).
        document.addEventListener('livewire:init', function () {
            Livewire.hook('commit', function ({ commit, respond, succeed, fail }) {
                var calls = (commit && commit.calls) || [];
                if (!calls.some(function (c) { return c.method === 'agregar'; })) return;
                avisar({ on: true, fin: false, mal: 0, tit: '💾 Guardando la guía…', h: 1, t: 4, det: 'Enviando los datos' });
                var lento = setTimeout(function () { avisar({ det: 'El servidor está guardando la guía, el cliente y el rastreo…', h: 2 }); }, 400);
                respond(function () { clearTimeout(lento); avisar({ h: 3, det: 'Guardada. Actualizando la lista…' }); });
                succeed(function (r) {
                    var ds = (r && r.effects && r.effects.dispatches) || [];
                    var ok = ds.some(function (d) { return d.name === 'guia-guardada'; });
                    if (ok) {
                        avisar({ h: 4, fin: true, tit: '✅ Guardada en la lista', det: '' });
                        setTimeout(function () { avisar({ on: false }); }, 1200);
                    } else {
                        // Faltaba un dato o pidió confirmar: lo dice el aviso de arriba.
                        avisar({ on: false });
                    }
                });
                fail(function () {
                    clearTimeout(lento);
                    avisar({ mal: 1, tit: '⚠️ No se pudo guardar', det: 'Revisá la conexión y tocá Agregar otra vez.' });
                    setTimeout(function () { avisar({ on: false }); }, 4000);
                });
            });
        });
    })();
</script>
@endpush
