<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ReminderLogResource\Pages;
use App\Models\ReminderLog;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Avisos de vencimiento que ya salieron. Solo lectura: responde a "¿le
 * avisamos a este cliente?" sin tener que buscar en el correo.
 */
class ReminderLogResource extends Resource
{
    use \App\Filament\Concerns\SpanishLabels;

    protected static ?string $model = ReminderLog::class;

    protected static ?string $navigationIcon = 'heroicon-o-bell-alert';

    protected static ?string $navigationGroup = 'Facturación';

    protected static ?string $navigationLabel = 'Avisos enviados';

    protected static ?string $modelLabel = 'aviso';

    protected static ?string $pluralModelLabel = 'avisos enviados';

    protected static ?int $navigationSort = 4;

    // Lo ven quienes ya ven la cobranza: es parte del mismo trabajo.
    public static function canViewAny(): bool
    {
        return auth()->user()?->can('view invoice') ?? false;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('client'))
            ->columns([
                Tables\Columns\TextColumn::make('created_at')->label('Enviado')
                    ->dateTime('d/m/Y H:i')->sortable(),
                Tables\Columns\TextColumn::make('client.name')->label('Cliente')
                    ->searchable()
                    ->description(fn (ReminderLog $r) => $r->recipient)
                    ->url(fn (ReminderLog $r) => $r->client
                        ? ClientResource::getUrl('view', ['record' => $r->client])
                        : null),
                Tables\Columns\TextColumn::make('kind')->label('Tipo')->badge()
                    ->formatStateUsing(fn (string $state) => ucfirst($state))
                    ->color(fn (string $state) => match ($state) {
                        'factura' => 'warning', 'dominio' => 'info', default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('subject_name')->label('Concepto')->searchable()->wrap(),
                Tables\Columns\TextColumn::make('due_date')->label('Vencimiento')->date('d/m/Y')->sortable(),
                Tables\Columns\TextColumn::make('offset_days')->label('Momento')
                    ->formatStateUsing(fn (ReminderLog $r) => $r->momentLabel())
                    ->color(fn (int $state) => $state < 0 ? 'danger' : null),
                Tables\Columns\TextColumn::make('channels')->label('Canales')->placeholder('—'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('kind')->label('Tipo')->options([
                    'servicio' => 'Servicio', 'dominio' => 'Dominio', 'factura' => 'Factura',
                ]),
                Tables\Filters\SelectFilter::make('client_id')->label('Cliente')
                    ->relationship('client', 'name')->searchable()->preload(),
            ])
            ->defaultSort('created_at', 'desc')
            ->emptyStateHeading('Todavía no salió ningún aviso')
            ->emptyStateDescription('Aparecerán aquí a medida que se acerquen los vencimientos. Los días de aviso se ajustan en Configuración.');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListReminderLogs::route('/'),
        ];
    }
}
