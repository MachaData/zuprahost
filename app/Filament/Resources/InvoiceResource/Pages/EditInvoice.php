<?php

namespace App\Filament\Resources\InvoiceResource\Pages;

use App\Filament\Resources\InvoiceResource;
use App\Models\Invoice;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditInvoice extends EditRecord
{
    protected static string $resource = InvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // Una factura con cobros o ya declarada a SUNAT es parte de la
            // contabilidad: se anula, no se borra.
            Actions\DeleteAction::make()
                ->visible(fn (Invoice $record) => ! $record->payments()->exists()
                    && ! $record->isElectronicallyIssued()),
        ];
    }

    /**
     * Los importes cambian desde las pestañas de ítems y cobros; al volver a
     * guardar se muestran los vigentes.
     */
    protected function afterSave(): void
    {
        $this->getRecord()->refresh();
    }
}
