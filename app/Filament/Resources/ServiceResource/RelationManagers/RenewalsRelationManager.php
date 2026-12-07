<?php

namespace App\Filament\Resources\ServiceResource\RelationManagers;

use App\Filament\Resources\InvoiceResource;
use App\Models\ServiceRenewal;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

class RenewalsRelationManager extends RelationManager
{
    protected static string $relationship = 'renewals';

    protected static ?string $title = 'Historial de renovaciones';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('new_ends_at')
            ->columns([
                Tables\Columns\TextColumn::make('created_at')->label('Fecha')->dateTime('d/m/Y H:i'),
                Tables\Columns\TextColumn::make('previous_ends_at')->label('Vencía')->date('d/m/Y')->placeholder('—'),
                Tables\Columns\TextColumn::make('new_ends_at')->label('Nuevo vencimiento')->date('d/m/Y'),
                Tables\Columns\TextColumn::make('amount')->label('Importe')->money('PEN'),
                Tables\Columns\TextColumn::make('source')->label('Origen')->badge()
                    ->formatStateUsing(fn (ServiceRenewal $record) => $record->sourceLabel())
                    ->color(fn (string $state) => $state === 'pago' ? 'success' : 'gray'),
                Tables\Columns\TextColumn::make('invoice.code')->label('Factura')
                    ->placeholder('Sin factura')
                    ->url(fn (ServiceRenewal $record) => $record->invoice_id
                        ? InvoiceResource::getUrl('edit', ['record' => $record->invoice_id])
                        : null),
                Tables\Columns\TextColumn::make('user.name')->label('Realizado por')->placeholder('Sistema'),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
