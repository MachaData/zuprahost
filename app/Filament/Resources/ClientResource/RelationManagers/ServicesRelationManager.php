<?php

namespace App\Filament\Resources\ClientResource\RelationManagers;

use App\Filament\Resources\ServiceResource;
use App\Models\Service;
use App\Support\Status;
use Filament\Forms\Form;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * Servicios del cliente desde su ficha.
 *
 * Usa el mismo formulario que Servicios contratados: antes tenía uno propio,
 * recortado, que no dejaba elegir plan ni poner descuento, y un servicio
 * creado aquí quedaba distinto a uno creado desde el menú.
 */
class ServicesRelationManager extends RelationManager
{
    protected static string $relationship = 'services';

    protected static ?string $title = 'Servicios contratados';

    public function form(Form $form): Form
    {
        return $form->schema(ServiceResource::formSchema(withClient: false));
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->modifyQueryUsing(fn ($query) => $query->with('product'))
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Servicio')
                    ->description(fn (Service $r) => $r->product?->name ?? 'Sin plan · a medida'),
                Tables\Columns\TextColumn::make('price')->label('Se cobra')
                    ->state(fn (Service $r) => $r->effectivePrice())
                    ->money('PEN')
                    ->description(fn (Service $r) => $r->cycleLabel())
                    ->icon(fn (Service $r) => $r->hasNegotiatedTerms() ? 'heroicon-m-star' : null)
                    ->iconColor('warning')
                    ->tooltip(fn (Service $r) => $r->hasNegotiatedTerms()
                        ? ($r->discountLabel() ?? 'Condiciones negociadas con el cliente')
                        : null),
                Tables\Columns\TextColumn::make('ends_at')->label('Vence')->date('d/m/Y')
                    ->placeholder('Sin fecha')
                    ->description(fn (Service $r) => ServiceResource::dueIn($r)),
                Tables\Columns\TextColumn::make('status')->label('Estado')->badge()
                    ->formatStateUsing(fn (string $state) => Status::label('service', $state))
                    ->color(fn (string $state) => Status::color('service', $state)),
            ])
            ->defaultSort('ends_at')
            ->headerActions([
                Tables\Actions\CreateAction::make()->label('Contratar servicio')->modalWidth('5xl'),
            ])
            ->actions([
                Tables\Actions\EditAction::make()->modalWidth('5xl'),
                // Renovar, facturar, suspender y los accesos viven en la
                // pantalla del servicio.
                Tables\Actions\Action::make('abrir')
                    ->label('Abrir')
                    ->icon('heroicon-m-arrow-top-right-on-square')
                    ->url(fn (Service $record) => ServiceResource::getUrl('edit', ['record' => $record])),
                Tables\Actions\DeleteAction::make(),
            ]);
    }
}
