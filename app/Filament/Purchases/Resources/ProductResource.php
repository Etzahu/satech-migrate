<?php

namespace App\Filament\Purchases\Resources;

use App\Filament\Purchases\Resources\ProductResource\Pages;
use App\Models\Brand;
use App\Models\CategoryFamily;
use App\Models\Product;
use App\Services\ProductSimilarity\ProductSimilarityFinder;
use App\Services\ProductSimilarity\SimilarProduct;
use Filament\Actions;
use Filament\Forms;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

class ProductResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static ?string $modelLabel = 'Catálogo';

    protected static ?string $pluralModelLabel = 'Catálogo';

    protected static ?string $navigationLabel = 'Catálogo';

    protected static ?string $slug = 'catálogo';

    protected static string|\UnitEnum|null $navigationGroup = 'Administración';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-minus';

    protected static ?int $navigationSort = 4;

    public static function canAccess(): bool
    {
        return auth()->user()->hasRole('gerente_compras') || auth()->user()->hasRole('super_admin') ||
            auth()->user()->hasRole('administrador_compras');
    }

    public static function getNavigationBadge(): ?string
    {
        return static::getModel()::where('status', 'pendiente')
            ->where('company_id', session()->get('company_id'))->count();
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Schemas\Components\Callout::make(fn (Get $get, Product $record): string => self::similarProductsHeading(self::similarProducts($get('name'), $record)->count()))
                    ->description(fn (Get $get, Product $record): string => self::similarProductsDescription(self::similarProducts($get('name'), $record)->count(), $record))
                    ->status(fn (Get $get, Product $record): string => self::similarProducts($get('name'), $record)->isEmpty() ? 'success' : 'warning')
                    ->footer([
                        Schemas\Components\View::make('filament.purchases.similar-products')
                            ->viewData(fn (Get $get, Product $record): array => [
                                'matches' => self::similarProducts($get('name'), $record),
                                'acknowledgedIds' => $record->acknowledgedSimilarProductIds(),
                            ])
                            ->visible(fn (Get $get, Product $record): bool => self::similarProducts($get('name'), $record)->isNotEmpty()),
                    ])
                    ->visible(fn (string $operation, ?Product $record): bool => $operation === 'edit' && $record?->status === 'pendiente')
                    ->columnSpanFull(),
                Schemas\Components\Section::make('')
                    ->schema([
                        Forms\Components\TextInput::make('code')
                            ->label('Código')
                            ->visible(fn (string $operation) => $operation == 'edit')
                            ->required(),
                        Forms\Components\Select::make('category_id')
                            ->label('Categoría')
                            ->relationship('category', 'name')
                            ->searchable()
                            ->preload()
                            ->live()
                            ->afterStateUpdated(function (Set $set) {
                                $set('category_family_id', null);
                            })
                            ->required(),
                        Forms\Components\Select::make('type_purchase')
                            ->label('Tipo de compra')
                            ->options([
                                'servicio' => 'Servicio',
                                'proveeduria' => 'Proveeduría',
                            ])
                            ->required(),
                        Forms\Components\Select::make('category_family_id')
                            ->label('Familia')
                            ->options(
                                function (Get $get) {
                                    $options = [];
                                    $data = CategoryFamily::query()
                                        ->where('category_id', $get('category_id'))
                                        ->select('id', 'name', 'type', 'code')
                                        ->get();
                                    if (filled($data)) {
                                        foreach ($data as $value) {
                                            $type = strtoupper($value->type);
                                            $options[$type][$value->id] = $value->name.' ('.$value->code.')';
                                        }
                                    }

                                    return $options;
                                }
                            )
                            ->searchable()
                            ->preload()
                            ->live()
                            ->required(),
                        Forms\Components\Select::make('brand_id')
                            ->label('Márca')
                            ->options(Brand::orderBy('name', 'asc')->pluck('name', 'id'))
                            ->searchable()
                            ->preload()
                            ->nullable(),
                    ]),
                Schemas\Components\Section::make('')
                    ->visible(fn ($operation) => $operation == 'view' || $operation == 'create')
                    ->schema([
                        Forms\Components\Checkbox::make('automatic_code')
                            ->label('Generar código de forma automática'),
                    ]),
                Schemas\Components\Section::make('')
                    ->schema([
                        Textarea::make('name')
                            ->label('Nombre del producto/servicio')
                            ->required()
                            ->maxLength(600)
                            ->rows(8)
                            ->live(onBlur: true)
                            ->columnSpanFull(),
                        Forms\Components\Select::make('unit_id')
                            ->label('Unidad de medida')
                            ->relationship('unit', 'name')
                            ->preload()
                            ->searchable()
                            ->required(),
                    ]),

            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('code')
                    ->label('Código')
                    ->searchable(),
                Tables\Columns\TextColumn::make('name')
                    ->label('Nombre')
                    ->words(5)
                    ->searchable(),
                Tables\Columns\TextColumn::make('status')
                    ->label('Estatus'),
                Tables\Columns\TextColumn::make('similar_products')
                    ->label('Similares')
                    ->tooltip('Productos/servicios parecidos en el catálogo de la empresa')
                    ->state(fn (Product $record): ?int => $record->status === 'pendiente'
                        ? self::similarProducts($record->name, $record)->count()
                        : null)
                    ->badge()
                    ->color(fn (?int $state): string => $state ? 'warning' : 'success')
                    ->visible(fn (HasTable $livewire): bool => ($livewire->activeTab ?? null) === 'pendiente'),
                Tables\Columns\TextColumn::make('type_purchase')
                    ->label('Tipo')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'servicio' => 'info',
                        'proveeduria' => 'success',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'servicio' => 'Servicio',
                        'proveeduria' => 'Producto',
                        default => $state,
                    }),
                Tables\Columns\TextColumn::make('unit.name')
                    ->label('Unidad de medida'),
                Tables\Columns\TextColumn::make('requester.name')
                    ->label('Solicitante')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Fecha de creación')
                    ->dateTime('d-m-Y')->sinceTooltip()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),
                Tables\Columns\TextColumn::make('updated_at')
                    ->label('Fecha de actualización')
                    ->dateTime('d-m-Y')->sinceTooltip()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                // Actions\ViewAction::make(),
                Actions\EditAction::make()
                    ->visible(fn ($record) => $record->status == 'aprobado' || $record->status == 'pendiente'),
            ])
            ->toolbarActions([
                Actions\BulkAction::make('aceptar')
                    ->requiresConfirmation()
                    ->action(function (Collection $records) {
                        try {
                            $records->each(function ($item) {
                                $item->status()->transitionTo('aprobado');
                            });
                            Notification::make()
                                ->title('Respuesta enviada')
                                ->success()
                                ->send();
                        } catch (\Exception $e) {
                            logger()->error($e->getMessages());
                            Notification::make()
                                ->title('Ocurrió un error.')
                                ->danger()
                                ->send();
                        }
                    }),
            ])
            ->checkIfRecordIsSelectableUsing(
                fn (Model $record): bool => $record->status == 'pendiente',
            );
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    /**
     * Productos/servicios del catálogo de la empresa de la solicitud que se
     * parecen a su descripción, sin contarse a sí misma.
     *
     * @return Collection<int, SimilarProduct>
     */
    public static function similarProducts(?string $description, Product $request): Collection
    {
        return app(ProductSimilarityFinder::class)->find($description, (int) $request->company_id, $request->id);
    }

    public static function similarProductsHeading(int $count): string
    {
        return match ($count) {
            0 => 'Sin productos/servicios similares en el catálogo',
            1 => 'Hay 1 producto/servicio similar en el catálogo',
            default => "Hay {$count} productos/servicios similares en el catálogo",
        };
    }

    private static function similarProductsDescription(int $count, Product $request): string
    {
        if ($count === 0) {
            return 'No se encontró nada parecido entre lo aprobado ni entre las solicitudes pendientes de la empresa.';
        }

        $acknowledgedCount = count($request->acknowledgedSimilarProductIds());

        if ($acknowledgedCount > 0) {
            return "Al capturar, el solicitante vio {$acknowledgedCount} ".($acknowledgedCount === 1 ? 'similar' : 'similares').' y confirmó que lo que pide es diferente. Revísalos antes de aprobar o rechazar.';
        }

        return 'Revísalos antes de aprobar o rechazar: podría ser un duplicado.';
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
