<?php

namespace App\Filament\Pages;

use App\Models\Setting;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

class Configuracion extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-cog-6-tooth';
    protected static ?string $navigationLabel = 'Configuración';
    protected static ?string $navigationGroup = 'Ajustes';
    protected static ?string $title = 'Configuración';
    protected static string $view = 'filament.pages.configuracion';

    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill([
            'envio' => Setting::get('envio', '2.50'),
            'envio_tiempo' => Setting::get('envio_tiempo', '24 horas hábiles'),
            'envio_gratis_desde' => Setting::get('envio_gratis_desde', '0'),
            'fb_pixel' => Setting::get('fb_pixel', ''),
            'telegram_token' => Setting::get('telegram_token', ''),
            'telegram_chat' => Setting::get('telegram_chat', ''),
        ]);
    }

    public function form(Form $form): Form
    {
        return $form->schema([
            TextInput::make('envio')->label('Costo de envío')->numeric()->prefix('$')->required()
                ->helperText('Se suma al total de cada pedido.'),
            TextInput::make('envio_tiempo')->label('Tiempo de entrega')->required()
                ->helperText('Texto que se muestra en la página del producto. Ej: 24 horas hábiles'),
            TextInput::make('envio_gratis_desde')->label('Envío gratis desde ($)')->numeric()->prefix('$')
                ->helperText('Si el cliente compra este monto o más (en productos), el envío es gratis y se muestra una barra "Te faltan $X para envío gratis". Pon 0 para desactivarlo.')
                ->placeholder('Ej: 25'),
            TextInput::make('fb_pixel')->label('ID del Píxel de Facebook')
                ->helperText('Pega el ID (número) de tu Píxel de Meta para medir tu campaña. Déjalo vacío para desactivarlo.')
                ->placeholder('Ej: 1234567890123456'),

            \Filament\Forms\Components\Section::make('🔔 Alerta de pedidos por Telegram')
                ->description('Recibe un aviso instantáneo en tu Telegram cada vez que entra un pedido. Deja los campos vacíos para desactivarlo.')
                ->schema([
                    TextInput::make('telegram_token')->label('Token del bot')
                        ->helperText('Te lo da @BotFather al crear tu bot. Ej: 123456789:AAG...')
                        ->placeholder('123456789:AAG...'),
                    TextInput::make('telegram_chat')->label('Chat ID')
                        ->helperText('Tu ID de chat (te lo da @userinfobot). Ahí llegarán los avisos.')
                        ->placeholder('Ej: 987654321'),
                ])->columns(2),

        ])->statePath('data');
    }

    public function guardar(): void
    {
        $data = $this->form->getState();
        Setting::put('envio', $data['envio']);
        Setting::put('envio_tiempo', $data['envio_tiempo']);
        Setting::put('envio_gratis_desde', $data['envio_gratis_desde'] ?? '0');
        Setting::put('fb_pixel', trim($data['fb_pixel'] ?? ''));
        Setting::put('telegram_token', trim($data['telegram_token'] ?? ''));
        Setting::put('telegram_chat', trim($data['telegram_chat'] ?? ''));
        Notification::make()->title('Configuración guardada')->success()->send();
    }

    // ── 🩺 WhatsApp: ¿por qué no salen los mensajes? ─────────────────────────
    /** Lo que contestó Meta al revisar el número (sin el token). */
    public ?array $diagWa = null;
    /** PIN de 6 dígitos de verificación en dos pasos: lo escribe el dueño. */
    public string $pinWa = '';

    /**
     * Le pregunta a Meta cómo está el número con el que manda el panel:
     * estado, plataforma (CLOUD_API = conectado a la API), nombre, calidad.
     * "Account not registered" (#133010) = el número no está registrado en la
     * API aunque en WhatsApp Manager diga "Conectado".
     */
    public function diagnosticarWa(): void
    {
        $api = \App\Services\WhatsappApi::class;
        if (! $api::configurado()) {
            $this->diagWa = ['error' => 'No hay token o identificador del número guardados.'];
            return;
        }
        try {
            $r = \Illuminate\Support\Facades\Http::withToken($api::token())->timeout(15)
                ->get('https://graph.facebook.com/' . config('whatsapp.version', 'v21.0') . '/' . $api::phoneId(), [
                    'fields' => 'display_phone_number,verified_name,status,platform_type,code_verification_status,quality_rating,name_status,messaging_limit_tier,is_official_business_account,throughput',
                ]);
            $this->diagWa = ['phone_id' => $api::phoneId(), 'http' => $r->status()] + ((array) $r->json());
            // A qué cuenta (WABA) pertenece y qué apps reciben sus mensajes:
            // si la nuestra no está en la lista, los mensajes no entran al panel.
            $v = config('whatsapp.version', 'v21.0');
            $waba = $api::wabaId() ?: config('whatsapp.waba_id');
            if ($waba) {
                $w = \Illuminate\Support\Facades\Http::withToken($api::token())->timeout(15)
                    ->get('https://graph.facebook.com/' . $v . '/' . $waba, ['fields' => 'id,name,currency,owner_business_info,ownership_type']);
                $this->diagWa['waba'] = ['id' => $waba, 'http' => $w->status()] + ((array) $w->json());
                $sa = \Illuminate\Support\Facades\Http::withToken($api::token())->timeout(15)
                    ->get('https://graph.facebook.com/' . $v . '/' . $waba . '/subscribed_apps');
                $this->diagWa['apps_que_reciben'] = ['http' => $sa->status()] + ((array) $sa->json());
                $nums = \Illuminate\Support\Facades\Http::withToken($api::token())->timeout(15)
                    ->get('https://graph.facebook.com/' . $v . '/' . $waba . '/phone_numbers', ['fields' => 'id,display_phone_number,platform_type,status']);
                $this->diagWa['numeros_de_la_cuenta'] = ['http' => $nums->status()] + ((array) $nums->json());
            }
        } catch (\Throwable $e) {
            $this->diagWa = ['error' => mb_substr($e->getMessage(), 0, 200)];
        }
    }

    /**
     * Registra de nuevo el número en la API (lo que arregla el #133010). Pide
     * el PIN de verificación en dos pasos: si el número no tenía, este queda
     * como el PIN nuevo.
     */
    public function registrarWa(): void
    {
        $pin = preg_replace('/\D/', '', $this->pinWa);
        if (strlen($pin) !== 6) {
            Notification::make()->title('El PIN son 6 números')->warning()->send();
            return;
        }
        $api = \App\Services\WhatsappApi::class;
        try {
            $r = \Illuminate\Support\Facades\Http::withToken($api::token())->timeout(20)
                ->post('https://graph.facebook.com/' . config('whatsapp.version', 'v21.0') . '/' . $api::phoneId() . '/register', [
                    'messaging_product' => 'whatsapp',
                    'pin' => $pin,
                ]);
        } catch (\Throwable $e) {
            Notification::make()->title('Meta no contestó')->body(mb_substr($e->getMessage(), 0, 200))->danger()->send();
            return;
        } finally {
            $this->pinWa = '';
        }
        if ($r->successful() && ($r->json('success') === true)) {
            Notification::make()->title('✅ Número registrado de nuevo')->body('Probá mandar un mensaje en el panel.')->success()->persistent()->send();
        } else {
            $e = (array) $r->json('error');
            Notification::make()->title('No se pudo registrar')
                ->body('(#' . ($e['code'] ?? $r->status()) . ') ' . ($e['error_user_msg'] ?? $e['message'] ?? 'sin detalle'))
                ->danger()->persistent()->send();
        }
        $this->diagnosticarWa();
    }
}
