<?php

namespace App\Filament\Resources;

use App\Filament\Resources\InvoiceResource\Pages;
use App\Filament\Resources\InvoiceResource\RelationManagers;
use App\Models\Invoice;
use App\Models\PaymentMethod;
use App\Services\ApisPeruService;
use App\Models\Service;
use App\Services\PaymentManager;
use App\Support\BillingSettings;
use App\Filament\Concerns\AuthorizesWithPermissions;
use App\Support\Status;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class InvoiceResource extends Resource
{
    use \App\Filament\Concerns\SpanishLabels;

    use AuthorizesWithPermissions;

    public static function permissionName(): string
    {
        return 'invoice';
    }

    protected static ?string $model = Invoice::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationGroup = 'Facturación';

    protected static ?string $modelLabel = 'factura';

    protected static ?string $pluralModelLabel = 'facturas';

    protected static ?int $navigationSort = 1;

    /**
     * Facturas que el cliente pidió y que todavía no se emiten: son trabajo
     * pendiente del administrador.
     */
    public static function getNavigationBadge(): ?string
    {
        $count = static::getModel()::whereNotNull('invoice_requested_at')
            ->where('sunat_status', '!=', 'aceptado')
            ->count();

        return $count ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    /**
     * Campos de una línea de factura. Los comparten el alta de la factura y
     * la pestaña de ítems, para que una línea se cargue igual en los dos
     * sitios.
     *
     * @param  \Closure(Forms\Get): ?int  $clientId  cliente de la factura, para ofrecer solo sus servicios
     */
    public static function itemSchema(\Closure $clientId): array
    {
        return [
            Forms\Components\Select::make('service_id')
                ->label('Servicio que se cobra')
                ->options(fn (Forms\Get $get) => ($id = $clientId($get))
                    ? Service::where('client_id', $id)->where('status', '!=', 'cancelado')->orderBy('name')->pluck('name', 'id')
                    : [])
                ->searchable()
                ->live()
                // Elegir el servicio propone la línea completa: su precio
                // real (con descuentos) y hasta cuándo quedaría renovado.
                ->afterStateUpdated(function ($state, Forms\Set $set) {
                    $service = Service::find($state);

                    if (! $service) {
                        return;
                    }

                    $set('description', $service->name);
                    $set('unit_price', $service->effectivePrice());

                    if ($service->isRecurring() && $service->ends_at) {
                        $set('period_start', $service->ends_at->toDateString());
                        $set('period_end', $service->nextPeriodEnd()->toDateString());
                    }
                })
                ->helperText('Opcional. Deja vacío para un cobro suelto.')
                ->columnSpan(2),
            Forms\Components\TextInput::make('description')
                ->label('Descripción')
                ->required()
                ->maxLength(255)
                ->columnSpan(2),
            Forms\Components\TextInput::make('quantity')
                ->label('Cantidad')
                ->numeric()->minValue(0.01)->default(1)->required(),
            Forms\Components\TextInput::make('unit_price')
                ->label('Precio unitario')
                ->numeric()->minValue(0)->prefix('S/')->default(0)->required(),
            Forms\Components\Hidden::make('period_start'),
            Forms\Components\DatePicker::make('period_end')
                ->label('Renueva el servicio hasta')
                ->visible(fn (Forms\Get $get) => filled($get('service_id')))
                ->helperText('Al cobrarse la factura, el servicio queda renovado hasta esta fecha. Déjalo vacío si este cobro no es una renovación.')
                ->columnSpan(2),
        ];
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Datos de la factura')->columns(2)->schema([
                Forms\Components\Select::make('client_id')->label('Cliente')
                    ->relationship('client', 'name')->searchable()->preload()->required()
                    ->live()
                    // Cambiar de cliente una factura con cobros dejaría los
                    // pagos apuntando a otro titular.
                    ->disabled(fn (?Invoice $record) => (bool) $record?->payments()->exists()),
                Forms\Components\TextInput::make('code')->label('Código')
                    ->default(fn () => Invoice::generateCode())
                    ->required()->unique(ignoreRecord: true),
                Forms\Components\DatePicker::make('issued_at')->label('Fecha de emisión')->default(now())->required(),
                Forms\Components\DatePicker::make('due_at')->label('Fecha de vencimiento')
                    ->default(fn () => now()->addDays(BillingSettings::dueDays()))
                    ->afterOrEqual('issued_at'),
                Forms\Components\DatePicker::make('period_start')->label('Periodo facturado · desde')
                    ->helperText('Tramo que cubre el cobro. Opcional.')
                    ->live(),
                Forms\Components\DatePicker::make('period_end')->label('Periodo facturado · hasta')
                    ->afterOrEqual('period_start'),
            ]),

            // Al crear, las líneas se cargan aquí mismo; después se editan en
            // la pestaña "Ítems de la factura".
            Forms\Components\Section::make('Qué se cobra')
                ->description('El total sale de estas líneas. Podrás agregar o corregir líneas después.')
                ->visibleOn('create')
                ->schema([
                    Forms\Components\Repeater::make('items')
                        ->hiddenLabel()
                        ->relationship('items')
                        ->schema(static::itemSchema(fn (Forms\Get $get) => (int) $get('../../client_id') ?: null))
                        ->columns(4)
                        ->defaultItems(1)
                        ->addActionLabel('Agregar línea')
                        ->reorderable(false)
                        ->itemLabel(fn (array $state) => $state['description'] ?? null),
                ]),

            // El estado y los importes no se teclean: salen de las líneas y
            // de los cobros registrados. Así una factura nunca figura
            // "pagada" sin un pago que lo respalde.
            Forms\Components\Section::make('Importes y estado')
                ->columns(['default' => 2, 'lg' => 6])
                ->visibleOn('edit')
                ->schema([
                    Forms\Components\Placeholder::make('status_label')->label('Estado')
                        ->content(fn (Invoice $record) => Status::label('invoice', $record->status)),
                    Forms\Components\Placeholder::make('subtotal_label')->label('Subtotal')
                        ->content(fn (Invoice $record) => 'S/ '.number_format((float) $record->subtotal, 2)),
                    Forms\Components\Placeholder::make('tax_label')
                        ->label(fn (Invoice $record) => $record->prices_include_tax ? 'IGV (incluido)' : 'IGV')
                        ->content(fn (Invoice $record) => 'S/ '.number_format((float) $record->tax, 2)),
                    Forms\Components\Placeholder::make('total_label')->label('Total')
                        ->content(fn (Invoice $record) => 'S/ '.number_format((float) $record->total, 2)),
                    Forms\Components\Placeholder::make('paid_label')->label('Cobrado')
                        ->content(fn (Invoice $record) => 'S/ '.number_format($record->amountPaid(), 2)),
                    Forms\Components\Placeholder::make('balance_label')->label('Saldo')
                        ->content(fn (Invoice $record) => 'S/ '.number_format($record->balance(), 2)),
                ]),
            // Datos con los que el cliente pidió su comprobante. Se muestran
            // como referencia y no se editan aquí: son los que él declaró.
            Forms\Components\Section::make('Factura solicitada por el cliente')
                ->columns(3)
                ->visible(fn (?Invoice $record) => $record?->invoiceWasRequested())
                ->schema([
                    Forms\Components\Placeholder::make('requested_at')->label('Solicitada el')
                        ->content(fn (Invoice $record) => $record->invoice_requested_at?->format('d/m/Y H:i')),
                    Forms\Components\Placeholder::make('requested_doc')->label('Documento')
                        ->content(fn (Invoice $record) => strtoupper($record->billing_document_type ?? '').' '.$record->billing_document_number),
                    Forms\Components\Placeholder::make('requested_name')->label('Nombre o razón social')
                        ->content(fn (Invoice $record) => $record->billing_name),
                    Forms\Components\Placeholder::make('requested_address')->label('Dirección fiscal')
                        ->content(fn (Invoice $record) => $record->billing_address ?: '—'),
                    Forms\Components\Placeholder::make('requested_email')->label('Correo de envío')
                        ->content(fn (Invoice $record) => $record->billing_email ?: '—'),
                ]),
            Forms\Components\Section::make('Comprobante electrónico (SUNAT / APISPERU)')
                ->columns(3)
                ->collapsed()
                ->schema([
                    Forms\Components\Select::make('document_type')->label('Tipo de comprobante')->options([
                        'nota_venta' => 'Nota de venta (interno)',
                        'boleta' => 'Boleta',
                        'factura' => 'Factura',
                    ])->default('nota_venta'),
                    Forms\Components\TextInput::make('series')->label('Serie')->placeholder('F001 / B001'),
                    Forms\Components\TextInput::make('number')->label('Número'),
                    Forms\Components\Placeholder::make('sunat_status_label')
                        ->label('Estado SUNAT')
                        ->content(fn (?Invoice $record) => Status::label('sunat', $record?->sunat_status ?? 'no_enviado')),
                ]),
            // Para el comprobante que se emite fuera del sistema (el PDF del
            // contador, un recibo escaneado). El cliente lo descarga desde su
            // portal en lugar del recibo que genera zupraHost.
            Forms\Components\Section::make('Comprobante adjunto')
                ->description('Sube aquí la factura o el recibo en PDF o imagen. El cliente podrá descargarlo.')
                ->collapsed(fn (?Invoice $record) => ! $record?->hasAttachment())
                ->schema([
                    Forms\Components\FileUpload::make('attachment_path')
                        ->label('Archivo')
                        ->disk('public')
                        ->directory('invoices')
                        ->acceptedFileTypes(['application/pdf', 'image/png', 'image/jpeg'])
                        ->maxSize(8192)
                        ->downloadable()
                        ->openable()
                        ->helperText('PDF o imagen, hasta 8 MB.'),
                    Forms\Components\TextInput::make('attachment_name')
                        ->label('Nombre a mostrar')
                        ->placeholder('Factura F001-000128'),
                ]),
            Forms\Components\Textarea::make('notes')->label('Notas')->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('code')->label('Código')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('client.name')->label('Cliente')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('issued_at')->label('Emisión')->date()->sortable()
                    ->description(fn (Invoice $r) => $r->periodLabel()),
                Tables\Columns\TextColumn::make('due_at')->label('Vence')->date()->sortable()
                    ->color(fn ($state, Invoice $r) => $state && $state->isPast() && $r->status !== 'pagado' ? 'danger' : null),
                Tables\Columns\TextColumn::make('total')->label('Total')->money('PEN')->sortable(),
                Tables\Columns\TextColumn::make('paid_sum')->label('Cobrado')->money('PEN')
                    ->state(fn (Invoice $r) => $r->amountPaid())
                    ->color(fn (Invoice $r) => $r->amountPaid() > 0 ? 'success' : 'gray'),
                Tables\Columns\TextColumn::make('balance')->label('Saldo')->money('PEN')
                    ->state(fn (Invoice $r) => $r->balance())
                    ->weight('bold')
                    ->color(fn (Invoice $r) => $r->balance() > 0 ? 'danger' : 'success'),
                Status::column('status', 'invoice', 'Estado'),
                Status::column('sunat_status', 'sunat', 'SUNAT')->toggleable(),
                Tables\Columns\TextColumn::make('invoice_requested_at')->label('Factura pedida')
                    ->badge()
                    ->state(fn (Invoice $r) => $r->invoiceWasRequested()
                        ? ($r->isElectronicallyIssued() ? 'Emitida' : 'Pendiente')
                        : null)
                    ->color(fn (Invoice $r) => $r->isElectronicallyIssued() ? 'success' : 'warning')
                    ->description(fn (Invoice $r) => $r->invoiceWasRequested()
                        ? $r->billing_document_number
                        : null)
                    ->placeholder('—'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->label('Estado')->options(Status::options('invoice')),
                Tables\Filters\Filter::make('con_saldo')->label('Solo con saldo pendiente')
                    ->query(fn ($query) => $query->outstanding()),
                Tables\Filters\Filter::make('vencidas')->label('Solo vencidas')
                    ->query(fn ($query) => $query->overdue()),
                Tables\Filters\Filter::make('factura_solicitada')
                    ->label('Con factura solicitada sin emitir')
                    ->query(fn ($query) => $query->whereNotNull('invoice_requested_at')
                        ->where('sunat_status', '!=', 'aceptado')),
            ])
            ->actions([
                // Dar por pagada una factura tiene que dejar rastro en pagos:
                // el portal del cliente suma comprobantes aprobados, no el
                // estado de la factura.
                Tables\Actions\Action::make('registrar_pago')
                    ->label('Registrar cobro')
                    ->icon('heroicon-m-banknotes')
                    ->color('success')
                    ->modalHeading(fn (Invoice $r) => "Registrar cobro de {$r->code}")
                    ->modalSubmitActionLabel('Registrar')
                    ->visible(fn (Invoice $r) => $r->balance() > 0 && auth()->user()?->can('create payment'))
                    ->fillForm(fn (Invoice $r) => [
                        'amount' => $r->balance(),
                        'method' => 'transferencia',
                        'paid_at' => today(),
                    ])
                    ->form([
                        Forms\Components\TextInput::make('amount')->label('Monto cobrado')
                            ->numeric()->prefix('S/')->required()
                            ->minValue(0.01)
                            ->helperText(fn (Invoice $r) => 'Saldo actual: S/ '.number_format($r->balance(), 2)),
                        // Los mismos métodos que ve el cliente, más efectivo y manual.
                        Forms\Components\Select::make('method')->label('Método')
                            ->options(fn () => \App\Models\PaymentMethod::methodOptions())->required(),
                        Forms\Components\DatePicker::make('paid_at')->label('Fecha del cobro')->required(),
                        Forms\Components\TextInput::make('operation_code')->label('Código de operación'),
                        Forms\Components\Textarea::make('admin_note')->label('Observación'),
                    ])
                    ->action(function (Invoice $r, array $data) {
                        app(PaymentManager::class)->register($r, $data);
                        Notification::make()->title('Cobro registrado')
                            ->body('La factura quedó como «'.Status::label('invoice', $r->refresh()->status).'».')
                            ->success()->send();
                    }),
                Tables\Actions\Action::make('anular')
                    ->label('Anular')
                    ->icon('heroicon-m-x-circle')
                    ->color('danger')
                    ->visible(fn (Invoice $r) => $r->status !== 'anulado' && auth()->user()?->can('update invoice'))
                    ->requiresConfirmation()
                    ->modalDescription('Deja de contar como deuda. Si ya había renovado un servicio, el vencimiento vuelve a donde estaba.')
                    ->action(function (Invoice $r) {
                        $r->update(['status' => 'anulado']);
                        $r->client?->syncDebtorStatus();
                    }),
                // Anular no es definitivo: al reabrir, el estado se vuelve a
                // calcular con los cobros que la factura ya tenía.
                Tables\Actions\Action::make('reabrir')
                    ->label('Reabrir')
                    ->icon('heroicon-m-arrow-uturn-left')
                    ->color('gray')
                    ->visible(fn (Invoice $r) => $r->status === 'anulado' && auth()->user()?->can('update invoice'))
                    ->requiresConfirmation()
                    ->action(function (Invoice $r) {
                        $r->update(['status' => 'pendiente']);
                        app(PaymentManager::class)->syncInvoiceStatus($r->refresh());
                        $r->client?->syncDebtorStatus();
                    }),
                Tables\Actions\Action::make('enviar_sunat')
                    ->label('Emitir SUNAT')
                    ->icon('heroicon-m-paper-airplane')
                    ->color('info')
                    ->visible(fn (Invoice $r) => in_array($r->document_type, ['boleta', 'factura']) && $r->sunat_status === 'no_enviado' && auth()->user()?->can('update invoice'))
                    ->requiresConfirmation()
                    ->action(function (Invoice $r) {
                        try {
                            app(ApisPeruService::class)->send($r);
                            Notification::make()->title('Comprobante enviado a SUNAT')->success()->send();
                        } catch (\Throwable $e) {
                            Notification::make()->title('Error al emitir')->body($e->getMessage())->danger()->send();
                        }
                    }),
                Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\ItemsRelationManager::class,
            RelationManagers\PaymentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListInvoices::route('/'),
            'create' => Pages\CreateInvoice::route('/create'),
            'edit' => Pages\EditInvoice::route('/{record}/edit'),
        ];
    }
}
