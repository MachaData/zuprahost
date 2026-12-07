<?php

namespace App\Filament\Pages;

use App\Models\Setting;
use App\Support\BillingSettings;
use App\Support\Branding;
use App\Support\MailDelivery;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Tabs;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Arr;

class Settings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?string $navigationGroup = 'Administración';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Configuración';

    protected static ?string $title = 'Configuración';

    protected static string $view = 'filament.pages.settings';

    public ?array $data = [];

    /**
     * Clave => grupo con el que se guarda en la tabla `settings`. El grupo
     * sirve para saber de dónde salió cada valor cuando se revisa la tabla.
     *
     * @var array<string, string>
     */
    protected array $keys = [
        'brand_name' => 'marca',
        'brand_logo' => 'marca',
        'brand_favicon' => 'marca',
        'brand_color' => 'marca',
        'apisperu_enabled' => 'apisperu',
        'apisperu_token' => 'apisperu',
        'apisperu_base_url' => 'apisperu',
        'company_ruc' => 'empresa',
        'company_name' => 'empresa',
        'company_address' => 'empresa',
        'billing_auto_invoice' => 'cobranza',
        'billing_lead_days' => 'cobranza',
        'billing_due_days' => 'cobranza',
        'billing_time' => 'cobranza',
        'billing_invoice_domains' => 'cobranza',
        'billing_prices_include_tax' => 'cobranza',
        'billing_tax_rate' => 'cobranza',
        'reminders_enabled' => 'avisos',
        'reminders_days_before' => 'avisos',
        'reminders_days_after' => 'avisos',
        'reminders_time' => 'avisos',
        'reminders_channel_mail' => 'avisos',
        'reminders_channel_panel' => 'avisos',
        'reminders_channel_whatsapp' => 'avisos',
    ];

    /** Los que se guardan como sí/no. */
    protected array $flags = [
        'apisperu_enabled', 'billing_auto_invoice', 'billing_invoice_domains',
        'billing_prices_include_tax', 'reminders_enabled',
        'reminders_channel_mail', 'reminders_channel_panel', 'reminders_channel_whatsapp',
    ];

    public static function canAccess(): bool
    {
        return auth()->user()?->hasRole('Administrador') ?? false;
    }

    public function mount(): void
    {
        $data = [];
        foreach (array_keys($this->keys) as $key) {
            $data[$key] = Setting::get($key);
        }

        // Lo que nunca se guardó muestra el valor con el que el sistema ya
        // está trabajando, para que la pantalla diga la verdad.
        foreach (BillingSettings::DEFAULTS as $key => $default) {
            $data[$key] ??= $default;
        }

        foreach ($this->flags as $key) {
            $data[$key] = in_array($data[$key] ?? null, ['1', 1, true], true);
        }

        $data['apisperu_base_url'] ??= config('apisperu.base_url');
        $data['brand_name'] = $data['brand_name'] ?: Branding::DEFAULT_NAME;
        $data['brand_color'] = $data['brand_color'] ?: Branding::DEFAULT_COLOR;

        $this->form->fill($data);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Tabs::make('Configuración')
                    ->id('configuracion')
                    ->persistTabInQueryString('seccion')
                    ->tabs([
                        Tabs\Tab::make('Marca')->id('marca')->icon('heroicon-o-swatch')->schema([
                        Section::make('Marca')
                            ->description('El logo y el color se aplican al panel de administración, al portal del cliente y a los comprobantes en PDF.')
                            ->columns(2)
                            ->schema([
                                TextInput::make('brand_name')
                                    ->label('Nombre comercial')
                                    ->maxLength(60)
                                    ->required(),

                                ColorPicker::make('brand_color')
                                    ->label('Color principal')
                                    ->hex()
                                    ->helperText('Se usa en botones y enlaces del portal.'),

                                FileUpload::make('brand_logo')
                                    ->label('Logo')
                                    ->image()
                                    ->disk('public')
                                    ->directory('branding')
                                    ->visibility('public')
                                    ->imageEditor()
                                    ->maxSize(1024)
                                    ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/svg+xml', 'image/webp'])
                                    ->helperText('PNG o SVG con fondo transparente. Alto recomendado: 80 px. Máximo 1 MB.'),

                                FileUpload::make('brand_favicon')
                                    ->label('Favicon')
                                    ->image()
                                    ->disk('public')
                                    ->directory('branding')
                                    ->visibility('public')
                                    ->maxSize(256)
                                    ->acceptedFileTypes(['image/png', 'image/x-icon', 'image/svg+xml'])
                                    ->helperText('Cuadrado, 64×64 px o más. El icono de la pestaña del navegador.'),
                            ]),
                        ]),

                        Tabs\Tab::make('Cobranza')->id('cobranza')->icon('heroicon-o-banknotes')->schema([
                            Section::make('Facturas de renovación')
                                ->description('Cómo y cuándo se emite la factura del periodo siguiente de cada servicio.')
                                ->columns(3)
                                ->schema([
                                    Toggle::make('billing_auto_invoice')->label('Emitir las facturas automáticamente')
                                        ->helperText('Cada día se facturan los servicios con renovación automática que entran en la ventana. Apagado, las emites tú desde Facturas o desde cada servicio.')
                                        ->columnSpanFull(),
                                    TextInput::make('billing_lead_days')->label('Anticipación')
                                        ->numeric()->integer()->minValue(0)->maxValue(120)->suffix('días')->required()
                                        ->helperText('Cuántos días antes del vencimiento se emite.'),
                                    TextInput::make('billing_due_days')->label('Plazo para pagar')
                                        ->numeric()->integer()->minValue(0)->maxValue(120)->suffix('días')->required()
                                        ->helperText('Desde la emisión de la factura.'),
                                    TextInput::make('billing_time')->label('Hora de emisión')
                                        ->placeholder('07:30')->required()
                                        ->regex('/^([01]\\d|2[0-3]):[0-5]\\d$/')
                                        ->validationMessages(['regex' => 'Usa el formato de 24 horas HH:MM, por ejemplo 07:30.'])
                                        ->helperText('Hora de Lima, formato 24 h.'),
                                    Toggle::make('billing_invoice_domains')->label('Facturar también los dominios que renovamos nosotros')
                                        ->helperText('Incluye en la factura del cliente la renovación de sus dominios gestionados. Los que renueva él con otro proveedor nunca se cobran.')
                                        ->columnSpanFull(),
                                ]),

                            Section::make('Impuesto')
                                ->description('Se aplica a las facturas que se emitan desde ahora. Las ya emitidas conservan sus totales.')
                                ->columns(3)
                                ->schema([
                                    TextInput::make('billing_tax_rate')->label('IGV')
                                        ->numeric()->minValue(0)->maxValue(100)->suffix('%')->required(),
                                    Toggle::make('billing_prices_include_tax')->label('Los precios ya incluyen el IGV')
                                        ->inline(false)
                                        ->helperText('Encendido: un plan de S/ 118 se factura por S/ 118 (S/ 100 + IGV). Apagado: se factura por S/ 139.24, con el IGV sumado encima.')
                                        ->columnSpan(2),
                                ]),
                        ]),

                        Tabs\Tab::make('Avisos')->id('avisos')->icon('heroicon-o-bell-alert')->schema([
                            Section::make('Recordatorios de vencimiento')
                                ->description('Avisos automáticos sobre servicios, dominios y facturas. Cada aviso sale una sola vez.')
                                ->columns(3)
                                ->schema([
                                    Toggle::make('reminders_enabled')->label('Enviar recordatorios')
                                        ->helperText('Apagado, los estados se siguen actualizando pero no se le escribe a nadie.')
                                        ->columnSpanFull(),
                                    TextInput::make('reminders_days_before')->label('Días antes del vencimiento')
                                        ->placeholder('10, 3, 0')
                                        ->regex('/^\\s*(\\d{1,3}\\s*(,\\s*\\d{1,3}\\s*)*)?$/')
                                        ->validationMessages(['regex' => 'Escribe números separados por comas, por ejemplo: 10, 3, 0.'])
                                        ->helperText('Separados por comas. 0 es el mismo día.'),
                                    TextInput::make('reminders_days_after')->label('Días después, si sigue pendiente')
                                        ->placeholder('3, 7')
                                        ->regex('/^\\s*(\\d{1,3}\\s*(,\\s*\\d{1,3}\\s*)*)?$/')
                                        ->validationMessages(['regex' => 'Escribe números separados por comas, por ejemplo: 3, 7.'])
                                        ->helperText('Vacío = no insistir después de vencer.'),
                                    TextInput::make('reminders_time')->label('Hora de envío')
                                        ->placeholder('08:00')->required()
                                        ->regex('/^([01]\\d|2[0-3]):[0-5]\\d$/')
                                        ->validationMessages(['regex' => 'Usa el formato de 24 horas HH:MM, por ejemplo 08:00.'])
                                        ->helperText('Hora de Lima, formato 24 h.'),
                                ]),

                            Section::make('Por dónde se avisa')
                                ->description('Vale para los recordatorios y para los avisos de pago, factura nueva y renovación.')
                                ->columns(3)
                                ->schema([
                                    Toggle::make('reminders_channel_mail')->label('Correo electrónico')
                                        ->helperText(MailDelivery::isConfigured()
                                            ? 'Hay un servidor de correo configurado.'
                                            : 'Todavía no hay servidor de correo (MAIL_MAILER): los correos solo quedan en el registro.'),
                                    Toggle::make('reminders_channel_panel')->label('Campana del portal')
                                        ->helperText('El cliente los ve en «Avisos» al entrar.'),
                                    Toggle::make('reminders_channel_whatsapp')->label('WhatsApp')
                                        ->helperText(config('whatsapp.enabled')
                                            ? 'La integración de WhatsApp está activa.'
                                            : 'Requiere activar la integración (WHATSAPP_ENABLED y credenciales).'),
                                ]),
                        ]),

                        Tabs\Tab::make('Empresa y SUNAT')->id('empresa')->icon('heroicon-o-building-office')->schema([
                        Section::make('Empresa emisora')
                            ->description('Datos usados en los comprobantes electrónicos.')
                            ->columns(2)
                            ->schema([
                                TextInput::make('company_ruc')->label('RUC de la empresa'),
                                TextInput::make('company_name')->label('Razón social'),
                                TextInput::make('company_address')->label('Dirección fiscal')->columnSpanFull(),
                            ]),

                        Section::make('Facturación electrónica (APISPERU)')
                            ->description('Configura la integración con APISPERU para emitir comprobantes ante SUNAT.')
                            ->columns(2)
                            ->schema([
                                Toggle::make('apisperu_enabled')->label('Activar envío real a SUNAT')
                                    ->helperText('Si está desactivado, los comprobantes se simulan sin enviarse.')
                                    ->columnSpanFull(),
                                TextInput::make('apisperu_token')->label('Token JWT')->password()->revealable()->columnSpanFull(),
                                TextInput::make('apisperu_base_url')->label('URL base de la API')->url(),
                            ]),
                        ]),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        // getState() valida y, de paso, mueve los archivos subidos del
        // directorio temporal al disco público. Las rutas definitivas quedan
        // en $this->data, no en el valor que devuelve.
        $this->form->getState();

        // Las listas de días se guardan ya ordenadas y sin repetidos: lo que
        // se lee al volver a abrir es lo que el sistema va a usar.
        foreach (['reminders_days_before', 'reminders_days_after'] as $key) {
            $this->data[$key] = implode(', ', BillingSettings::parseDays($this->data[$key] ?? ''));
        }

        foreach ($this->keys as $key => $group) {
            Setting::set($key, $this->normalize($this->data[$key] ?? null), $group);
        }

        Notification::make()->title('Configuración guardada')->success()->send();
    }

    /**
     * FileUpload guarda su estado como [uuid => ruta]; el resto de campos son
     * escalares. Todo acaba en la tabla como texto.
     */
    protected function normalize(mixed $value): string
    {
        if (is_array($value)) {
            $value = Arr::first($value);
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return (string) ($value ?? '');
    }

    protected function getFormActions(): array
    {
        return [
            \Filament\Actions\Action::make('save')
                ->label('Guardar')
                ->submit('save'),
        ];
    }
}
