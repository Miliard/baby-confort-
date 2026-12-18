<?php

namespace App\Providers;

use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // En produccion (detras del proxy de Railway) forzar https en URLs y assets
        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }

        // ⚡ Pantalla de WhatsApp: sus estilos (~70 KB) y scripts (~50 KB) van una
        // sola vez al cargar la página, fuera del componente. Antes iban adentro
        // y se volvían a mandar y a comparar en cada clic y cada refresco.
        // Sirve para /admin/whatsapp y /chat/whatsapp (es la misma página).
        \Filament\Support\Facades\FilamentView::registerRenderHook(
            \Filament\View\PanelsRenderHook::HEAD_END,
            fn (): string => view('filament.pages.whatsapp-cabeza')->render(),
            scopes: [\App\Filament\Pages\Whatsapp::class],
        );
        \Filament\Support\Facades\FilamentView::registerRenderHook(
            \Filament\View\PanelsRenderHook::BODY_END,
            fn (): string => view('filament.pages.whatsapp-scripts')->render(),
            scopes: [\App\Filament\Pages\Whatsapp::class],
        );
    }
}
