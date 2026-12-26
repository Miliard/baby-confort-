<x-filament-panels::page>
    <form wire:submit="guardar">
        {{ $this->form }}
        <div style="margin-top:1rem">
            <x-filament::button type="submit">Guardar</x-filament::button>
        </div>
    </form>

    <x-filament::section style="margin-top:1.5rem">
        <x-slot name="heading">🩺 WhatsApp: ¿salen los mensajes?</x-slot>
        <p style="font-size:13px;opacity:.8;margin-bottom:.75rem">
            Revisa con Meta el número con el que manda el panel. Si dice que no está registrado
            (error #133010 "Account not registered"), abajo se registra de nuevo con tu PIN.
        </p>
        <x-filament::button wire:click="diagnosticarWa" wire:loading.attr="disabled" color="gray">Revisar el número</x-filament::button>

        @if($diagWa)
            <pre style="margin-top:.75rem;font-size:12px;white-space:pre-wrap;background:rgba(0,0,0,.25);padding:.75rem;border-radius:8px">{{ json_encode($diagWa, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
        @endif

        <div style="margin-top:1rem;display:flex;gap:.5rem;align-items:center;flex-wrap:wrap">
            <input type="password" inputmode="numeric" maxlength="6" autocomplete="off" wire:model="pinWa"
                   placeholder="PIN de 6 dígitos"
                   style="width:170px;padding:.45rem .6rem;border-radius:8px;border:1px solid rgba(128,128,128,.4);background:transparent">
            <x-filament::button wire:click="registrarWa" wire:loading.attr="disabled" color="warning">Registrar el número de nuevo</x-filament::button>
        </div>
        <p style="font-size:12px;opacity:.7;margin-top:.4rem">
            El PIN es el de la verificación en dos pasos del número. Si nunca pusiste uno, el que escribás acá queda como PIN.
        </p>
    </x-filament::section>
</x-filament-panels::page>
