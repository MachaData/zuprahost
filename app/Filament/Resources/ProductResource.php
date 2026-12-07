<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ProductResource\Pages;
use App\Filament\Concerns\AuthorizesWithPermissions;
use App\Models\Product;
use App\Support\BillingCycle;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;

class ProductResource extends Resource
{
    use \App\Filament\Concerns\SpanishLabels;

    use AuthorizesWithPermissions;

    public static function permissionName(): string
    {
        return 'product';
    }

    protected static ?string $model = Product::class;

    protected static ?string $navigationIcon = 'heroicon-o-cube';

    protected static ?string $navigationGroup = 'Catálogo';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Planes y productos';

    protected static ?string $modelLabel = 'plan';

    protected static ?string $pluralModelLabel = 'planes y productos';

    protected static ?string $recordTitleAttribute = 'name';

    public static function categories(): array
    {
        return [
            'hosting' => 'Hosting',
            'dominio' => 'Dominio',
            'vps' => 'VPS',
            'correo' => 'Correo corporativo',
            'ssl' => 'Certificado SSL',
            'mantenimiento' => 'Mantenimiento WordPress',
            'seo' => 'SEO mensual',
            'optimizacion' => 'Optimización web',
            'licencia' => 'Licencia de plugin',
            'desarrollo' => 'Desarrollo web',
            'soporte' => 'Soporte técnico',
            'migracion' => 'Migración web',
            'backup' => 'Backups',
            'landing' => 'Landing page',
            'anuncios' => 'Gestión de anuncios',
            'consultoria' => 'Consultoría',
            'otro' => 'Otro',
        ];
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('El plan')->columns(2)->schema([
                Forms\Components\TextInput::make('name')->label('Nombre')->required()->maxLength(255)->columnSpanFull(),
                Forms\Components\Select::make('category')->label('Categoría')->options(self::categories())->required(),

                // Un plan con cliente es a medida: solo se le puede contratar
                // a él y nunca sale en el sitio público. Los planes comerciales
                // no se ven afectados por lo que se arme aquí.
                Forms\Components\Select::make('client_id')->label('Plan exclusivo de')
                    ->relationship('client', 'name')
                    ->searchable()->preload()
                    ->placeholder('Plan comercial: para todos')
                    ->helperText('Elige un cliente para armar un plan a medida que solo él puede contratar.'),

                Forms\Components\Textarea::make('description')->label('Descripción')->rows(2)->columnSpanFull(),

                Forms\Components\Toggle::make('is_active')->label('Se puede contratar')->default(true)
                    ->helperText('Apagado, deja de ofrecerse; quienes ya lo tienen no cambian.'),
                Forms\Components\Toggle::make('is_renewable')->label('Se renueva')->default(true)
                    ->helperText('Apagado, se cobra una vez y no genera facturas de renovación.'),
            ]),

            Forms\Components\Section::make('Precio y ciclo')
                ->description('El precio es sin descuentos. Lo negociado con cada cliente se ajusta en su servicio, no aquí.')
                ->columns(3)
                ->schema([
                    Forms\Components\Select::make('billing_cycle')->label('Ciclo principal')
                        ->options(BillingCycle::options())
                        ->default('anual')->required()->live(),
                    Forms\Components\TextInput::make('cycle_months')->label('Cada cuántos meses')
                        ->numeric()->minValue(1)->maxValue(120)->suffix('meses')
                        ->visible(fn (Forms\Get $get) => $get('billing_cycle') === BillingCycle::CUSTOM)
                        ->required(fn (Forms\Get $get) => $get('billing_cycle') === BillingCycle::CUSTOM),
                    Forms\Components\TextInput::make('price')->label('Precio de venta')
                        ->numeric()->minValue(0)->prefix('S/')->default(0)->required(),
                    Forms\Components\TextInput::make('cost')->label('Costo interno')
                        ->numeric()->minValue(0)->prefix('S/')->default(0)
                        ->helperText('Para calcular el margen. El cliente no lo ve.'),

                    // El mismo plan en otros ciclos, normalmente más barato a
                    // plazo largo. Lo que no se cargue aquí se calcula en
                    // proporción al precio principal.
                    Forms\Components\Repeater::make('cycle_prices')->label('Precio en otros ciclos')
                        ->helperText('Opcional. Un ciclo que no cargues se calcula en proporción al precio principal.')
                        ->schema([
                            Forms\Components\Select::make('cycle')->label('Ciclo')
                                ->options(BillingCycle::fixedOptions())
                                ->required()
                                ->disableOptionsWhenSelectedInSiblingRepeaterItems(),
                            Forms\Components\TextInput::make('price')->label('Precio')
                                ->numeric()->minValue(0)->prefix('S/')->required(),
                        ])
                        ->columns(2)
                        ->defaultItems(0)
                        ->reorderable(false)
                        ->addActionLabel('Añadir ciclo')
                        ->visible(fn (Forms\Get $get) => ! in_array($get('billing_cycle'), [BillingCycle::ONE_TIME, BillingCycle::CUSTOM], true))
                        ->columnSpanFull(),
                ]),

            // Lo que distingue un plan de otro. Se copia como límite al dar de
            // alta el hosting del cliente y se muestra en el detalle del
            // servicio como "Lo que incluye tu plan".
            Forms\Components\Section::make('Qué incluye el plan')
                ->description('Deja en blanco lo que no aplique a este producto. 0 significa ilimitado.')
                ->columns(3)
                ->schema([
                    Forms\Components\TextInput::make('email_accounts_limit')->label('Cuentas de correo')
                        ->numeric()->placeholder('No aplica'),
                    Forms\Components\TextInput::make('disk_limit_mb')->label('Espacio en disco')
                        ->numeric()->suffix('MB')->placeholder('No aplica'),
                    Forms\Components\TextInput::make('bandwidth_limit_mb')->label('Transferencia mensual')
                        ->numeric()->suffix('MB')->placeholder('No aplica'),
                    Forms\Components\TextInput::make('websites_limit')->label('Sitios web')
                        ->numeric()->placeholder('No aplica'),
                    Forms\Components\TextInput::make('databases_limit')->label('Bases de datos')
                        ->numeric()->placeholder('No aplica'),
                    Forms\Components\Select::make('panel_type')->label('Panel que se entrega')
                        ->options(\App\Models\ServiceAccess::TYPES)
                        ->placeholder('Ninguno')
                        ->helperText('Prellena el acceso al dar de alta el servicio.'),

                    Forms\Components\Repeater::make('specs')
                        ->label('Otras características')
                        ->helperText('Lo que no es un número: "Backups diarios", "SSL incluido", "8 GB de RAM"…')
                        ->columns(2)
                        ->columnSpanFull()
                        ->defaultItems(0)
                        ->addActionLabel('Añadir característica')
                        ->schema([
                            Forms\Components\TextInput::make('label')->label('Característica')->required(),
                            Forms\Components\TextInput::make('value')->label('Detalle')->placeholder('✓'),
                        ]),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Plan')->searchable()->sortable()
                    ->description(fn (Product $r) => $r->client ? 'A medida · '.$r->client->name : null),
                Tables\Columns\TextColumn::make('category')->label('Categoría')->badge()
                    ->formatStateUsing(fn ($state) => self::categories()[$state] ?? $state),
                Tables\Columns\TextColumn::make('price')->label('Precio')->money('PEN')->sortable()
                    ->description(function (Product $r): string {
                        $others = collect($r->cyclePriceTable())->except($r->billing_cycle)
                            ->map(fn (float $price, string $cycle) => 'S/ '.number_format($price, 2).' '.BillingCycle::suffix($cycle));

                        return $r->cycleLabel().($others->isNotEmpty() ? ' · '.$others->implode(' · ') : '');
                    }),
                Tables\Columns\TextColumn::make('cost')->label('Costo')->money('PEN')->toggleable(),
                // Cuántos clientes dependen de este plan: es lo que decide si
                // un cambio de precio o una baja son inocuos o no.
                Tables\Columns\TextColumn::make('services_count')->label('Contratado por')
                    ->counts('services')
                    ->suffix(' servicios')
                    ->sortable(),
                Tables\Columns\IconColumn::make('is_active')->label('Se ofrece')->boolean(),
                Tables\Columns\IconColumn::make('is_renewable')->label('Se renueva')->boolean()->toggleable(),
            ])
            ->modifyQueryUsing(fn ($query) => $query->with('client'))
            ->defaultSort('name')
            ->filters([
                Tables\Filters\SelectFilter::make('category')->label('Categoría')->options(self::categories()),
                Tables\Filters\SelectFilter::make('billing_cycle')->label('Ciclo')->options(BillingCycle::options()),
                Tables\Filters\TernaryFilter::make('is_active')->label('Se ofrece'),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),

                // Casi todos los planes nacen como variante de otro: copiar y
                // ajustar evita volver a escribir quince características.
                Tables\Actions\ReplicateAction::make()
                    ->label('Duplicar')
                    ->icon('heroicon-o-document-duplicate')
                    // services_count no es una columna: lo añade el withCount
                    // de la tabla y al copiarlo el insert falla.
                    ->excludeAttributes(['created_at', 'updated_at', 'services_count'])
                    ->beforeReplicaSaved(function (Product $replica): void {
                        $replica->name = $replica->name.' (copia)';
                        // Sale desactivado a propósito: un plan a medio ajustar
                        // no debe poder contratarse.
                        $replica->is_active = false;
                    })
                    ->successRedirectUrl(fn (Product $replica): string => static::getUrl('edit', ['record' => $replica])),

                // Plan a medida a partir de uno comercial: se copia con todo
                // lo que incluye y queda atado a un cliente. El original no
                // cambia ni un céntimo.
                Tables\Actions\Action::make('personalizar')
                    ->label('A medida para un cliente')
                    ->icon('heroicon-o-user-plus')
                    ->color('gray')
                    ->visible(fn (Product $r) => ! $r->isCustom() && auth()->user()?->can('create product'))
                    ->modalHeading(fn (Product $r) => "Plan a medida a partir de «{$r->name}»")
                    ->modalDescription('Crea una copia exclusiva para un cliente. El plan comercial y quienes ya lo tienen no cambian.')
                    ->modalSubmitActionLabel('Crear plan a medida')
                    ->fillForm(fn (Product $r) => [
                        'name' => $r->name.' · a medida',
                        'price' => (float) $r->price,
                        'billing_cycle' => $r->billing_cycle,
                    ])
                    ->form([
                        Forms\Components\Select::make('client_id')->label('Cliente')
                            ->options(fn () => \App\Models\Client::orderBy('name')->pluck('name', 'id'))
                            ->searchable()->required(),
                        Forms\Components\TextInput::make('name')->label('Nombre del plan')->required()->maxLength(255),
                        Forms\Components\Select::make('billing_cycle')->label('Ciclo')
                            ->options(BillingCycle::fixedOptions() + [BillingCycle::ONE_TIME => 'Pago único'])
                            ->required(),
                        Forms\Components\TextInput::make('price')->label('Precio acordado')
                            ->numeric()->minValue(0)->prefix('S/')->required(),
                    ])
                    ->action(function (Product $record, array $data) {
                        $custom = $record->replicate(['services_count']);
                        $custom->fill([
                            'client_id' => $data['client_id'],
                            'name' => $data['name'],
                            'billing_cycle' => $data['billing_cycle'],
                            'price' => $data['price'],
                            // La tabla de ciclos del original ya no aplica al precio nuevo.
                            'cycle_prices' => null,
                            'is_active' => true,
                        ])->save();

                        Notification::make()
                            ->title('Plan a medida creado')
                            ->body('Ajusta lo que incluye y contrátalo desde la ficha del cliente.')
                            ->success()->send();

                        return redirect(static::getUrl('edit', ['record' => $custom]));
                    }),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\BulkAction::make('activate')
                        ->label('Activar')
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->requiresConfirmation()
                        ->deselectRecordsAfterCompletion()
                        ->action(fn (Collection $records) => $records->each->update(['is_active' => true])),

                    Tables\Actions\BulkAction::make('deactivate')
                        ->label('Desactivar')
                        ->icon('heroicon-o-x-circle')
                        ->color('warning')
                        ->requiresConfirmation()
                        ->modalDescription('Los servicios ya contratados no cambian; el plan solo deja de ofrecerse.')
                        ->deselectRecordsAfterCompletion()
                        ->action(fn (Collection $records) => $records->each->update(['is_active' => false])),

                    // Subir la lista de precios un 8 % a mano, plan por plan,
                    // es donde se cuelan los errores de tipeo.
                    Tables\Actions\BulkAction::make('adjustPrice')
                        ->label('Ajustar precios')
                        ->icon('heroicon-o-arrow-trending-up')
                        ->color('primary')
                        ->deselectRecordsAfterCompletion()
                        ->modalDescription('Cambia la tarifa de los planes elegidos. Los servicios ya contratados conservan su precio pactado.')
                        ->form([
                            Forms\Components\Radio::make('mode')->label('Cómo ajustar')
                                ->options([
                                    'percent' => 'Por porcentaje',
                                    'amount' => 'Sumando o restando un monto',
                                ])
                                ->default('percent')
                                ->required(),
                            Forms\Components\TextInput::make('value')->label('Valor')
                                ->numeric()
                                ->required()
                                ->helperText('Usa negativos para bajar precios: -10 es un 10 % menos o S/ 10 menos.'),
                            Forms\Components\Toggle::make('round')->label('Redondear a soles enteros')->default(true),
                        ])
                        ->action(function (Collection $records, array $data): void {
                            foreach ($records as $product) {
                                $price = $data['mode'] === 'percent'
                                    ? $product->price * (1 + ((float) $data['value'] / 100))
                                    : $product->price + (float) $data['value'];

                                // Nunca por debajo de cero: un precio negativo
                                // generaría facturas en negativo.
                                $price = max(0, $data['round'] ? round($price) : round($price, 2));

                                // Los precios de los otros ciclos siguen al principal:
                                // subir el mensual y dejar el anual viejo rompería la tabla.
                                $cyclePrices = collect($product->cycle_prices ?? [])
                                    ->map(function (array $row) use ($data) {
                                        $adjusted = $data['mode'] === 'percent'
                                            ? (float) $row['price'] * (1 + ((float) $data['value'] / 100))
                                            : (float) $row['price'] + (float) $data['value'];

                                        return ['cycle' => $row['cycle'], 'price' => max(0, $data['round'] ? round($adjusted) : round($adjusted, 2))];
                                    })
                                    ->values()->all();

                                $product->update(['price' => $price, 'cycle_prices' => $cyclePrices ?: null]);
                            }

                            Notification::make()
                                ->title($records->count().' precios actualizados')
                                ->success()
                                ->send();
                        }),

                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListProducts::route('/'),
            'create' => Pages\CreateProduct::route('/create'),
            'edit' => Pages\EditProduct::route('/{record}/edit'),
        ];
    }
}
