<?php

namespace App\Filament\Resources;

use App\Filament\Resources\PaymentResource\Pages;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Services\PaymentManager;
use App\Filament\Concerns\AuthorizesWithPermissions;
use App\Support\Status;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class PaymentResource extends Resource
{
    use \App\Filament\Concerns\SpanishLabels;

    use AuthorizesWithPermissions;

    public static function permissionName(): string
    {
        return 'payment';
    }

    protected static ?string $model = Payment::class;

    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationGroup = 'Facturación';

    protected static ?string $modelLabel = 'pago';

    protected static ?string $pluralModelLabel = 'pagos';

    protected static ?int $navigationSort = 2;

    public static function getNavigationBadge(): ?string
    {
        $count = static::getModel()::where('status', 'pendiente')->count();

        return $count ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make()->columns(2)->schema([
                Forms\Components\Select::make('client_id')->label('Cliente')
                    ->relationship('client', 'name')->searchable()->preload()->required()
                    ->live()
                    ->afterStateUpdated(fn (Forms\Set $set) => $set('invoice_id', null)),
                // Solo las facturas de ese cliente: un pago no puede saldar
                // la factura de otro.
                Forms\Components\Select::make('invoice_id')->label('Factura que paga')
                    ->relationship(
                        'invoice',
                        'code',
                        fn ($query, Forms\Get $get) => $query->when($get('client_id'), fn ($q, $id) => $q->where('client_id', $id)),
                    )
                    ->getOptionLabelFromRecordUsing(fn (\App\Models\Invoice $record) => sprintf(
                        '%s · S/ %s · %s',
                        $record->code,
                        number_format((float) $record->total, 2),
                        Status::label('invoice', $record->status),
                    ))
                    ->searchable()->preload()
                    ->helperText('Sin factura, el pago queda a cuenta y no reduce ningún saldo.')
                    ->live()
                    ->afterStateUpdated(function ($state, Forms\Get $get, Forms\Set $set) {
                        if (blank($get('amount')) && ($invoice = \App\Models\Invoice::find($state))) {
                            $set('amount', $invoice->balance());
                        }
                    }),
                Forms\Components\TextInput::make('amount')->label('Monto pagado')->numeric()->minValue(0.01)->prefix('S/')->required(),
                Forms\Components\Select::make('method')->label('Método de pago')
                    ->options(fn () => PaymentMethod::methodOptions())
                    ->default('transferencia')->required(),
                Forms\Components\DatePicker::make('paid_at')->label('Fecha de pago')->default(now()),
                Forms\Components\TextInput::make('operation_code')->label('Código de operación'),
                Forms\Components\Select::make('status')->label('Estado')
                    ->options(Status::options('payment'))
                    // Lo que registra el equipo ya está conciliado; "por
                    // validar" es para los comprobantes que sube el cliente.
                    ->default('aprobado')->required(),
                Forms\Components\FileUpload::make('receipt_path')->label('Comprobante')
                    ->image()->directory('receipts')->columnSpanFull(),
                Forms\Components\Textarea::make('admin_note')->label('Observación del administrador')->columnSpanFull(),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('client.name')->label('Cliente')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('invoice.code')->label('Factura')->searchable(),
                Tables\Columns\TextColumn::make('amount')->label('Monto')->money('PEN')->sortable(),
                Tables\Columns\TextColumn::make('method')->label('Método')->badge()
                    ->formatStateUsing(fn (?string $state) => \App\Models\PaymentMethod::methodOptions()[$state] ?? ucfirst((string) $state))
                    ->color('gray'),
                Tables\Columns\TextColumn::make('paid_at')->label('Fecha')->date()->sortable(),
                Tables\Columns\ImageColumn::make('receipt_path')->label('Comprobante')->toggleable(),
                Status::column('status', 'payment', 'Estado'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->label('Estado')->options(Status::options('payment')),
            ])
            ->actions([
                Tables\Actions\Action::make('aprobar')
                    ->label('Aprobar')
                    ->icon('heroicon-m-check')
                    ->color('success')
                    ->visible(fn (Payment $r) => $r->status !== 'aprobado' && auth()->user()?->can('update payment'))
                    ->requiresConfirmation()
                    ->action(function (Payment $r) {
                        app(PaymentManager::class)->approve($r);
                        Notification::make()->title('Pago aprobado')->success()->send();
                    }),
                Tables\Actions\Action::make('rechazar')
                    ->label('Rechazar')
                    ->icon('heroicon-m-x-mark')
                    ->color('danger')
                    ->visible(fn (Payment $r) => $r->status !== 'rechazado' && auth()->user()?->can('update payment'))
                    ->form([
                        Forms\Components\Textarea::make('admin_note')->label('Motivo')->required(),
                    ])
                    ->action(function (Payment $r, array $data) {
                        app(PaymentManager::class)->reject($r, $data['admin_note']);
                        Notification::make()->title('Pago rechazado')->warning()->send();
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

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPayments::route('/'),
            'create' => Pages\CreatePayment::route('/create'),
            'edit' => Pages\EditPayment::route('/{record}/edit'),
        ];
    }
}
