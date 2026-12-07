<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\AuthorizesWithPermissions;
use App\Filament\Resources\ServiceResource\Pages;
use App\Filament\Resources\ServiceResource\RelationManagers;
use App\Models\Client;
use App\Models\Product;
use App\Models\Service;
use App\Services\BillingRunner;
use App\Services\ServiceManager;
use App\Support\BillingCycle;
use App\Support\Status;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class ServiceResource extends Resource
{
    use \App\Filament\Concerns\SpanishLabels;

    use AuthorizesWithPermissions;

    public static function permissionName(): string
    {
        return 'service';
    }

    protected static ?string $model = Service::class;

    protected static ?string $navigationIcon = 'heroicon-o-server-stack';

    protected static ?string $navigationGroup = 'Servicios';

    protected static ?string $navigationLabel = 'Servicios contratados';

    protected static ?string $modelLabel = 'servicio';

    protected static ?string $pluralModelLabel = 'servicios contratados';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'name';

    /**
     * Renovaciones que pidió un cliente desde su portal y nadie atendió.
     */
    public static function getNavigationBadge(): ?string
    {
        $count = static::getModel()::whereNotNull('renewal_requested_at')->count();

        return $count ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Renovaciones solicitadas por clientes';
    }

    /**
     * Campos del servicio. Los comparte la ficha del cliente, que da de alta
     * servicios sin volver a preguntar a quién pertenecen.
     *
     * @return array<int, Forms\Components\Component>
     */
    public static function formSchema(bool $withClient = true): array
    {
        return [
            Forms\Components\Section::make('Qué se contrata')
                ->columns(2)
                ->schema([
                    Forms\Components\Select::make('client_id')->label('Cliente')
                        ->relationship('client', 'name')
                        ->searchable()->preload()->required()
                        ->live()
                        ->afterStateUpdated(function ($state, Forms\Set $set, Forms\Get $get) {
                            // Un plan a medida de otro cliente no puede quedar
                            // seleccionado al cambiar de cliente.
                            $product = Product::find($get('product_id'));

                            if ($product?->client_id && $product->client_id !== (int) $state) {
                                $set('product_id', null);
                            }

                            $set('domain_id', null);

                            // Descuento negociado con el cliente: se propone,
                            // no se impone; el administrador puede quitarlo.
                            $client = Client::find($state);

                            if ($client?->discount_percent > 0 && blank($get('discount_type'))) {
                                $set('discount_type', 'percent');
                                $set('discount_value', (float) $client->discount_percent);
                                $set('discount_reason', 'Descuento acordado con el cliente');
                            }
                        })
                        ->visible($withClient),

                    Forms\Components\Select::make('product_id')->label('Plan')
                        ->options(fn (Forms\Get $get, ?Service $record, $livewire) => static::planOptions(
                            static::clientIdFrom($get, $livewire),
                            $record?->product_id,
                        ))
                        ->searchable()
                        ->live()
                        ->placeholder('Sin plan: servicio a medida')
                        ->helperText('Los planes a medida de este cliente aparecen primero. Sin plan, el servicio se define solo con lo de abajo.')
                        ->afterStateUpdated(function ($state, Forms\Set $set, Forms\Get $get) {
                            if ($product = Product::find($state)) {
                                $set('name', $product->name);
                                $set('billing_cycle', $product->billing_cycle);
                                $set('cycle_months', $product->cycle_months);
                                $set('price', (float) $product->price);
                            }

                            static::suggestEnd($get, $set);
                        }),

                    Forms\Components\TextInput::make('name')->label('Nombre del servicio')
                        ->required()->maxLength(255)
                        ->helperText('Como lo verá el cliente: «Hosting Emprende · miempresa.com».')
                        ->columnSpanFull(),

                    Forms\Components\Select::make('domain_id')->label('Dominio relacionado')
                        ->relationship(
                            'domain',
                            'name',
                            fn (Builder $query, Forms\Get $get, $livewire) => $query
                                ->when(static::clientIdFrom($get, $livewire), fn (Builder $q, $id) => $q->where('client_id', $id)),
                        )
                        ->searchable()->preload()
                        ->placeholder('Ninguno'),

                    Forms\Components\Select::make('status')->label('Estado')
                        ->options(Status::options('service'))
                        ->default('activo')->required()
                        ->helperText('«Pendiente» es un servicio que todavía no se entrega: se activa al cobrar su primera factura.'),
                ]),

            Forms\Components\Section::make('Precio y ciclo')
                ->description('El precio pactado es de este servicio: cambiar la tarifa del plan no lo toca.')
                ->columns(3)
                ->schema([
                    Forms\Components\Select::make('billing_cycle')->label('Ciclo de facturación')
                        ->options(BillingCycle::options())
                        ->default('anual')->required()
                        ->live()
                        ->afterStateUpdated(function ($state, Forms\Set $set, Forms\Get $get) {
                            if ($product = Product::find($get('product_id'))) {
                                $set('price', $product->priceFor($state, (int) $get('cycle_months') ?: null));
                            }

                            static::suggestEnd($get, $set);
                        }),

                    Forms\Components\TextInput::make('cycle_months')->label('Cada cuántos meses')
                        ->numeric()->minValue(1)->maxValue(120)->suffix('meses')
                        ->visible(fn (Forms\Get $get) => $get('billing_cycle') === BillingCycle::CUSTOM)
                        ->required(fn (Forms\Get $get) => $get('billing_cycle') === BillingCycle::CUSTOM)
                        ->live(onBlur: true),

                    Forms\Components\TextInput::make('price')->label('Precio pactado por periodo')
                        ->numeric()->minValue(0)->prefix('S/')->default(0)->required()
                        ->live(onBlur: true)
                        ->hint(function (Forms\Get $get): ?string {
                            $product = Product::find($get('product_id'));

                            return $product
                                ? 'Tarifa del plan: S/ '.number_format($product->priceFor($get('billing_cycle'), (int) $get('cycle_months') ?: null), 2)
                                : null;
                        }),

                    Forms\Components\Select::make('discount_type')->label('Descuento')
                        ->options(['percent' => 'Porcentaje', 'amount' => 'Monto fijo'])
                        ->placeholder('Sin descuento')
                        ->live(),

                    Forms\Components\TextInput::make('discount_value')->label('Valor del descuento')
                        ->numeric()->minValue(0)
                        ->maxValue(fn (Forms\Get $get) => $get('discount_type') === 'percent' ? 100 : null)
                        ->prefix(fn (Forms\Get $get) => $get('discount_type') === 'percent' ? '%' : 'S/')
                        ->default(0)
                        ->visible(fn (Forms\Get $get) => filled($get('discount_type')))
                        ->required(fn (Forms\Get $get) => filled($get('discount_type')))
                        ->live(onBlur: true),

                    Forms\Components\DatePicker::make('discount_ends_at')->label('Descuento válido hasta')
                        ->native(false)->displayFormat('d/m/Y')
                        ->visible(fn (Forms\Get $get) => filled($get('discount_type')))
                        ->helperText('Vacío = sin fecha de fin.'),

                    Forms\Components\TextInput::make('discount_reason')->label('Motivo del descuento')
                        ->maxLength(255)
                        ->placeholder('Cliente antiguo, promoción de aniversario…')
                        ->visible(fn (Forms\Get $get) => filled($get('discount_type')))
                        ->helperText('Aparece en la factura junto al concepto.')
                        ->columnSpan(2),

                    Forms\Components\Placeholder::make('effective_price')->label('Se cobra por periodo')
                        ->content(function (Forms\Get $get): string {
                            $preview = new Service([
                                'price' => (float) $get('price'),
                                'billing_cycle' => $get('billing_cycle'),
                                'cycle_months' => (int) $get('cycle_months') ?: null,
                                'discount_type' => $get('discount_type'),
                                'discount_value' => (float) $get('discount_value'),
                                'discount_ends_at' => $get('discount_ends_at'),
                            ]);

                            return 'S/ '.number_format($preview->effectivePrice(), 2).' '.$preview->cycleSuffix();
                        })
                        ->columnSpanFull(),
                ]),

            Forms\Components\Section::make('Fechas y renovación')
                ->columns(3)
                ->schema([
                    Forms\Components\DatePicker::make('starts_at')->label('Fecha de contratación')
                        ->native(false)->displayFormat('d/m/Y')
                        ->default(today()),

                    Forms\Components\DatePicker::make('ends_at')->label('Vence el')
                        ->native(false)->displayFormat('d/m/Y')
                        ->afterOrEqual('starts_at')
                        // Un servicio activo que se renueva sin fecha de
                        // vencimiento nunca avisa ni se factura: se exige.
                        ->required(fn (Forms\Get $get) => $get('status') === 'activo'
                            && BillingCycle::isRecurring($get('billing_cycle')))
                        ->validationMessages(['required' => 'Indica hasta cuándo está pagado: sin esa fecha el servicio no avisa ni se renueva.'])
                        ->helperText('Hasta cuándo está pagado. Vacío en un servicio pendiente: lo fija el primer cobro.')
                        ->hintAction(
                            Forms\Components\Actions\Action::make('fill_period')
                                ->label('Un periodo desde el inicio')
                                ->icon('heroicon-m-calendar-days')
                                ->action(fn (Forms\Get $get, Forms\Set $set) => static::suggestEnd($get, $set, force: true)),
                        ),

                    Forms\Components\Toggle::make('auto_renew')->label('Renovación automática')
                        ->default(true)
                        ->inline(false)
                        ->helperText('Emite sola la factura de renovación antes del vencimiento. Desmárcala si este servicio se renueva solo cuando tú o el cliente lo decidan.'),
                ]),

            Forms\Components\Section::make('Condiciones y cobro')
                ->columns(2)
                ->collapsed(fn (?Service $record) => $record !== null
                    && blank($record->special_terms) && blank($record->payment_link) && blank($record->notes))
                ->schema([
                    Forms\Components\Textarea::make('special_terms')->label('Condiciones especiales')
                        ->rows(3)
                        ->placeholder('Incluye 2 horas de soporte al mes. Precio congelado hasta diciembre de 2027.')
                        ->helperText('Lo acordado con este cliente. Él lo ve en el detalle de su servicio.'),

                    Forms\Components\Textarea::make('notes')->label('Notas internas')
                        ->rows(3)
                        ->helperText('Solo las ve el equipo.'),

                    // El enlace es propio de lo contratado, por eso vive aquí y no
                    // en el catálogo de métodos. Si está vacío, el botón no sale.
                    Forms\Components\TextInput::make('payment_link')
                        ->label('Enlace de pago del servicio')
                        ->url()
                        ->prefixIcon('heroicon-m-link')
                        ->placeholder('https://pago.izipay.pe/...')
                        ->helperText('Opcional. Sin enlace, el cliente no ve el botón de pagar en línea.'),

                    Forms\Components\Toggle::make('allows_invoice_request')
                        ->label('El cliente puede solicitar factura')
                        ->inline(false)
                        ->helperText('Muestra «Solicitar factura» en su portal para los pagos de este servicio.'),
                ]),
        ];
    }

    public static function form(Form $form): Form
    {
        return $form->schema(static::formSchema());
    }

    /**
     * Cliente al que se le está contratando: el del formulario o, dentro de
     * la ficha de un cliente, el dueño de la ficha.
     */
    protected static function clientIdFrom(Forms\Get $get, mixed $livewire): ?int
    {
        $id = $get('client_id');

        if (! $id && method_exists($livewire, 'getOwnerRecord')) {
            $owner = $livewire->getOwnerRecord();
            $id = $owner instanceof Client ? $owner->getKey() : null;
        }

        return $id ? (int) $id : null;
    }

    /**
     * Propone el vencimiento: un periodo completo desde la fecha de
     * contratación. No pisa una fecha que ya esté puesta, salvo que se pida.
     */
    protected static function suggestEnd(Forms\Get $get, Forms\Set $set, bool $force = false): void
    {
        if (! $force && (filled($get('ends_at')) || $get('status') !== 'activo')) {
            return;
        }

        $start = Carbon::parse($get('starts_at') ?: today());

        // El periodo incluye su último día: contratado el 7 de diciembre por
        // un año, está pagado hasta el 6 de diciembre siguiente, igual que
        // en los pedidos del portal y en las renovaciones.
        $end = BillingCycle::isRecurring($get('billing_cycle'))
            ? BillingCycle::advance($start, $get('billing_cycle'), (int) $get('cycle_months') ?: null)->subDay()
            : null;

        if ($end || $force) {
            $set('ends_at', ($end ?? $start->copy()->addYear()->subDay())->toDateString());
        }
    }

    /**
     * Planes que se le pueden contratar a un cliente, con su precio a la
     * vista y agrupados: primero los armados para él.
     *
     * @return array<string, array<int, string>>
     */
    public static function planOptions(?int $clientId, ?int $currentId = null): array
    {
        $plans = Product::query()
            ->availableFor($clientId)
            ->where(fn (Builder $q) => $q->where('is_active', true)
                // El plan ya asignado se conserva aunque se haya retirado.
                ->when($currentId, fn (Builder $q) => $q->orWhere('id', $currentId)))
            ->orderBy('category')->orderBy('price')
            ->get();

        $label = fn (Product $plan) => sprintf(
            '%s — S/ %s %s',
            $plan->name,
            number_format((float) $plan->price, 2),
            $plan->cycleSuffix(),
        );

        return array_filter([
            'A medida de este cliente' => $plans->whereNotNull('client_id')->mapWithKeys(fn (Product $p) => [$p->id => $label($p)])->all(),
            'Planes comerciales' => $plans->whereNull('client_id')->mapWithKeys(fn (Product $p) => [$p->id => $label($p)])->all(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['client', 'product', 'domain']))
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Servicio')
                    ->searchable()->sortable()
                    ->description(fn (Service $r) => $r->product?->name
                        ? ($r->product->isCustom() ? 'Plan a medida · ' : 'Plan · ').$r->product->name
                        : 'Sin plan · a medida')
                    ->wrap(),

                Tables\Columns\TextColumn::make('client.name')->label('Cliente')
                    ->searchable()->sortable()
                    ->url(fn (Service $r) => $r->client ? ClientResource::getUrl('view', ['record' => $r->client]) : null),

                Tables\Columns\TextColumn::make('price')->label('Se cobra')
                    ->state(fn (Service $r) => $r->effectivePrice())
                    ->money('PEN')
                    ->sortable()
                    ->description(fn (Service $r) => $r->cycleLabel())
                    // El distintivo avisa de que este servicio no sigue la
                    // tarifa del plan: es lo primero que hay que saber antes
                    // de tocarle el precio.
                    ->icon(fn (Service $r) => $r->hasNegotiatedTerms() ? 'heroicon-m-star' : null)
                    ->iconColor('warning')
                    ->tooltip(fn (Service $r) => $r->hasNegotiatedTerms()
                        ? ($r->discountLabel() ?? 'Condiciones negociadas con el cliente')
                        : null),

                Tables\Columns\TextColumn::make('ends_at')->label('Vence')
                    ->date('d/m/Y')->sortable()
                    ->placeholder('Sin fecha')
                    ->description(fn (Service $r) => static::dueIn($r))
                    ->color(fn (Service $r) => match (true) {
                        ! $r->ends_at || in_array($r->status, ['cancelado', 'pendiente'], true) => null,
                        $r->ends_at->isPast() => 'danger',
                        $r->ends_at->lte(today()->addDays(30)) => 'warning',
                        default => null,
                    }),

                Tables\Columns\TextColumn::make('status')->label('Estado')->badge()
                    ->formatStateUsing(fn (string $state) => Status::label('service', $state))
                    ->color(fn (string $state) => Status::color('service', $state))
                    ->description(fn (Service $r) => $r->renewal_requested_at ? 'El cliente pidió renovar' : null),

                Tables\Columns\IconColumn::make('auto_renew')->label('Auto')
                    ->boolean()->toggleable()
                    ->tooltip('Renovación automática'),

                Tables\Columns\IconColumn::make('allows_invoice_request')
                    ->label('Pide factura')->boolean()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->label('Estado')
                    ->options(Status::options('service'))->multiple(),

                Tables\Filters\SelectFilter::make('billing_cycle')->label('Ciclo')
                    ->options(BillingCycle::options()),

                Tables\Filters\SelectFilter::make('category')->label('Tipo de servicio')
                    ->options(ProductResource::categories())
                    ->query(fn (Builder $query, array $data) => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, string $category) => $q->whereHas('product', fn (Builder $p) => $p->where('category', $category)),
                    )),

                Tables\Filters\Filter::make('vence_pronto')->label('Vence en 30 días o ya venció')
                    ->query(fn (Builder $query) => $query
                        ->whereIn('status', ['activo', 'vencido', 'suspendido'])
                        ->whereDate('ends_at', '<=', today()->addDays(30))),

                Tables\Filters\Filter::make('renovacion_solicitada')->label('Renovación solicitada')
                    ->query(fn (Builder $query) => $query->whereNotNull('renewal_requested_at')),

                Tables\Filters\Filter::make('negociado')->label('Con descuento o condiciones')
                    ->query(fn (Builder $query) => $query->where(fn (Builder $q) => $q
                        ->whereNotNull('discount_type')
                        ->orWhereNotNull('special_terms')
                        ->orWhere('billing_cycle', BillingCycle::CUSTOM))),

                Tables\Filters\TernaryFilter::make('auto_renew')->label('Renovación automática'),
            ])
            ->actions([
                Tables\Actions\Action::make('renovar')
                    ->label('Renovar')
                    ->icon('heroicon-m-arrow-path')
                    ->color('success')
                    ->visible(fn (Service $r) => $r->status !== 'cancelado' && auth()->user()?->can('update service'))
                    ->modalHeading(fn (Service $r) => "Renovar {$r->name}")
                    ->modalDescription('Mueve el vencimiento ahora mismo. Si generas la factura, el cliente la verá en su portal para pagarla.')
                    ->modalSubmitActionLabel('Renovar')
                    ->fillForm(fn (Service $r) => [
                        'new_ends_at' => app(ServiceManager::class)->suggestNextEnd($r)->toDateString(),
                        'amount' => $r->effectivePrice(),
                        'generate_invoice' => true,
                    ])
                    ->form([
                        Forms\Components\DatePicker::make('new_ends_at')->label('Nuevo vencimiento')
                            ->native(false)->displayFormat('d/m/Y')->required(),
                        Forms\Components\TextInput::make('amount')->label('Importe de esta renovación')
                            ->numeric()->minValue(0)->prefix('S/')->required()
                            ->helperText('Puedes cobrar un importe distinto solo por esta vez; el precio pactado no cambia.'),
                        Forms\Components\Toggle::make('generate_invoice')->label('Generar la factura'),
                    ])
                    ->action(function (Service $record, array $data) {
                        app(ServiceManager::class)->renew(
                            $record,
                            Carbon::parse($data['new_ends_at']),
                            (float) $data['amount'],
                            (bool) ($data['generate_invoice'] ?? false),
                        );

                        Notification::make()
                            ->title('Servicio renovado')
                            ->body('Vence el '.$record->refresh()->ends_at->format('d/m/Y').'.')
                            ->success()->send();
                    }),

                Tables\Actions\ActionGroup::make([
                    // Emite la factura del periodo siguiente sin mover la
                    // fecha: el vencimiento avanza cuando se cobre.
                    Tables\Actions\Action::make('facturar')
                        ->label('Facturar periodo')
                        ->icon('heroicon-m-document-plus')
                        ->visible(fn (Service $r) => in_array($r->status, ['activo', 'pendiente', 'vencido', 'suspendido'], true)
                            && auth()->user()?->can('create invoice'))
                        ->requiresConfirmation()
                        ->modalHeading('Facturar el siguiente periodo')
                        ->modalDescription(function (Service $r): string {
                            $billing = app(BillingRunner::class);

                            return sprintf(
                                'Se emitirá una factura por S/ %s (%s a %s). El servicio se extiende cuando el pago quede registrado.',
                                number_format($r->effectivePrice($billing->periodStart($r)), 2),
                                $billing->periodStart($r)->format('d/m/Y'),
                                $billing->periodEnd($r)->format('d/m/Y'),
                            );
                        })
                        ->action(function (Service $record) {
                            $billing = app(BillingRunner::class);

                            if ($billing->alreadyInvoiced($record)) {
                                Notification::make()
                                    ->title('Ese periodo ya está facturado')
                                    ->body('Revisa las facturas del cliente antes de emitir otra.')
                                    ->warning()->send();

                                return;
                            }

                            $invoice = $billing->invoiceService($record);

                            Notification::make()
                                ->title("Factura {$invoice->code} emitida")
                                ->body('Total: S/ '.number_format((float) $invoice->total, 2))
                                ->success()
                                ->actions([
                                    \Filament\Notifications\Actions\Action::make('ver')
                                        ->label('Abrir factura')
                                        ->url(InvoiceResource::getUrl('edit', ['record' => $invoice])),
                                ])
                                ->send();
                        }),

                    Tables\Actions\Action::make('suspender')
                        ->label('Suspender')
                        ->icon('heroicon-m-pause-circle')
                        ->color('warning')
                        ->visible(fn (Service $r) => in_array($r->status, ['activo', 'vencido'], true) && auth()->user()?->can('update service'))
                        ->form([
                            Forms\Components\TextInput::make('reason')->label('Motivo')
                                ->placeholder('Falta de pago')->maxLength(255),
                        ])
                        ->action(function (Service $record, array $data) {
                            app(ServiceManager::class)->suspend($record, $data['reason'] ?? null);
                            Notification::make()->title('Servicio suspendido')->warning()->send();
                        }),

                    Tables\Actions\Action::make('reactivar')
                        ->label('Reactivar')
                        ->icon('heroicon-m-play-circle')
                        ->color('success')
                        ->visible(fn (Service $r) => in_array($r->status, ['suspendido', 'cancelado'], true) && auth()->user()?->can('update service'))
                        ->requiresConfirmation()
                        ->action(function (Service $record) {
                            app(ServiceManager::class)->reactivate($record);
                            Notification::make()
                                ->title('Servicio reactivado')
                                ->body('Estado: '.Status::label('service', $record->refresh()->status).'.')
                                ->success()->send();
                        }),

                    Tables\Actions\Action::make('cancelar')
                        ->label('Cancelar')
                        ->icon('heroicon-m-x-circle')
                        ->color('danger')
                        ->visible(fn (Service $r) => $r->status !== 'cancelado' && auth()->user()?->can('update service'))
                        ->modalDescription('El servicio deja de facturarse y de avisar. Las facturas ya emitidas no se tocan.')
                        ->form([
                            Forms\Components\TextInput::make('reason')->label('Motivo')
                                ->placeholder('El cliente migró a otro proveedor')->maxLength(255),
                        ])
                        ->action(function (Service $record, array $data) {
                            app(ServiceManager::class)->cancel($record, $data['reason'] ?? null);
                            Notification::make()->title('Servicio cancelado')->success()->send();
                        }),

                    Tables\Actions\EditAction::make(),
                ]),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('ends_at', 'asc');
    }

    /**
     * "En 12 días", "Hoy", "Hace 3 días": lo que de verdad se quiere saber
     * al mirar una fecha de vencimiento.
     */
    public static function dueIn(Service $service): ?string
    {
        if (! $service->ends_at || in_array($service->status, ['cancelado', 'pendiente'], true)) {
            return null;
        }

        $days = (int) today()->diffInDays($service->ends_at->copy()->startOfDay(), false);

        return match (true) {
            $days === 0 => 'Hoy',
            $days === 1 => 'Mañana',
            $days > 1 => "En {$days} días",
            $days === -1 => 'Ayer',
            default => 'Hace '.abs($days).' días',
        };
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\AccessesRelationManager::class,
            RelationManagers\RenewalsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListServices::route('/'),
            'create' => Pages\CreateService::route('/create'),
            'edit' => Pages\EditService::route('/{record}/edit'),
        ];
    }
}
