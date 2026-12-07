<?php

namespace App\Filament\Resources\ClientResource\RelationManagers;

use App\Filament\Resources\HostingResource;
use App\Models\Hosting;
use App\Models\Service;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * Cuentas de alojamiento del cliente, desde su propia ficha.
 *
 * Aquí se da de alta lo esencial; el consumo y los datos técnicos completos
 * se editan en Servicios → Hosting, para no tener dos formularios iguales.
 */
class HostingsRelationManager extends RelationManager
{
    protected static string $relationship = 'hostings';

    protected static ?string $title = 'Hosting';

    public function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('service_id')
                ->label('Servicio asociado')
                // Solo los servicios de este cliente: vincular el de otro le
                // mostraría accesos ajenos en su portal.
                ->relationship('service', 'name', fn ($query) => $query->where('client_id', $this->getOwnerRecord()->getKey()))
                ->searchable()
                ->preload()
                ->live()
                ->afterStateUpdated(function ($state, Forms\Set $set) {
                    $service = Service::with('product')->find($state);

                    if (! $service) {
                        return;
                    }

                    $set('plan', $service->product?->name ?? $service->name);
                    $set('domain_id', $service->domain_id);
                    $set('expires_at', $service->ends_at?->toDateString());
                })
                ->helperText('Al vincularlo, el cliente lo ve en el detalle de ese servicio.'),
            Forms\Components\Select::make('domain_id')
                ->label('Dominio principal')
                ->relationship('domain', 'name', fn ($query) => $query->where('client_id', $this->getOwnerRecord()->getKey()))
                ->searchable()
                ->preload(),
            Forms\Components\TextInput::make('plan')->label('Plan de hosting'),
            Forms\Components\Select::make('status')->label('Estado')->options([
                'activo' => 'Activo', 'suspendido' => 'Suspendido',
                'vencido' => 'Vencido', 'cancelado' => 'Cancelado',
            ])->default('activo')->required(),
            Forms\Components\TextInput::make('server')->label('Servidor'),
            Forms\Components\TextInput::make('server_ip')->label('IP del servidor'),
            Forms\Components\TextInput::make('directadmin_user')->label('Usuario del panel'),
            Forms\Components\DatePicker::make('expires_at')->label('Vencimiento'),
            Forms\Components\Textarea::make('notes')->label('Notas internas')->columnSpanFull(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('plan')
            ->columns([
                Tables\Columns\TextColumn::make('domain.name')->label('Dominio')->placeholder('—'),
                Tables\Columns\TextColumn::make('service.name')->label('Servicio')->placeholder('Sin vincular'),
                Tables\Columns\TextColumn::make('plan')->label('Plan'),
                Tables\Columns\TextColumn::make('server')->label('Servidor')->toggleable(),
                Tables\Columns\TextColumn::make('expires_at')->label('Vence')->date('d/m/Y'),
                Tables\Columns\TextColumn::make('status')->label('Estado')->badge()
                    ->formatStateUsing(fn (string $state) => ucfirst($state))
                    ->color(fn (string $state) => match ($state) {
                        'activo' => 'success', 'suspendido' => 'warning', 'vencido' => 'danger', default => 'gray',
                    }),
            ])
            ->headerActions([
                Tables\Actions\CreateAction::make()->label('Añadir hosting'),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\Action::make('detalle')
                    ->label('Consumo y accesos')
                    ->icon('heroicon-m-arrow-top-right-on-square')
                    ->url(fn (Hosting $record) => HostingResource::getUrl('edit', ['record' => $record])),
                Tables\Actions\DeleteAction::make(),
            ]);
    }
}
