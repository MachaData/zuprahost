<?php

namespace App\Filament\Resources\InvoiceResource\RelationManagers;

use App\Filament\Resources\InvoiceResource;
use App\Models\Invoice;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'Ítems de la factura';

    public function form(Form $form): Form
    {
        return $form
            ->columns(4)
            ->schema(InvoiceResource::itemSchema(fn () => $this->getOwnerRecord()->client_id));
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('description')
            ->columns([
                Tables\Columns\TextColumn::make('description')->label('Descripción')->wrap()
                    ->description(fn ($record) => $record->period_end && ($record->service_id || $record->domain_id)
                        ? 'Renueva hasta el '.$record->period_end->format('d/m/Y')
                        : null),
                Tables\Columns\TextColumn::make('quantity')->label('Cant.'),
                Tables\Columns\TextColumn::make('unit_price')->label('P. unit.')->money('PEN'),
                Tables\Columns\TextColumn::make('total')->label('Total')->money('PEN'),
            ])
            ->headerActions([
                Tables\Actions\CreateAction::make()
                    ->after(fn () => $this->recalc()),
            ])
            ->actions([
                Tables\Actions\EditAction::make()->after(fn () => $this->recalc()),
                Tables\Actions\DeleteAction::make()->after(fn () => $this->recalc()),
            ]);
    }

    protected function recalc(): void
    {
        /** @var Invoice $invoice */
        $invoice = $this->getOwnerRecord();
        $invoice->refresh()->recalculateTotals();
    }
}
