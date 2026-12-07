<?php

namespace App\Filament\Purchases\Resources\RequestIncorporation;

use App\Filament\Purchases\Resources\RequestIncorporation\CatalogResource\Pages;
use App\Models\Product;
use App\Services\ProductSimilarity\ProductSimilarityFinder;
use App\Services\ProductSimilarity\SimilarProduct;
use Filament\Actions;
use Filament\Forms;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Infolists;
use Filament\Resources\Resource;
use Filament\Schemas;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\Support\MediaStream;

class CatalogResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static ?string $modelLabel = 'Producto/Servicio';

    protected static ?string $pluralModelLabel = 'Productos/Servicios';

    protected static ?string $navigationLabel = 'Producto/Servicio';

    protected static ?string $slug = 'altas/catalogo';

    protected static string|\UnitEnum|null $navigationGroup = 'Altas';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-minus';

    protected static ?int $navigationSort = 1;

    public static function canAccess(): bool
    {
        return auth()->user()->hasRole('solicita_requisicion_compra');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('company_id', session()->get('company_id'))
            ->where('requester_id', auth()->user()->id);
    }

    public static function form(Schema $form): Schema
    {
        return $form
            ->columns(1)
            ->schema([
                Schemas\Components\Section::make('Información general')
                    ->schema([
                        // Descripción a la izquierda y, a su lado, lo que se
                        // parece en el catálogo; en pantallas chicas, uno abajo
                        // del otro.
                        Schemas\Components\Grid::make(['default' => 1, 'lg' => 2])
                            ->schema([
                                Forms\Components\Textarea::make('name')
                                    ->label('Descripción del producto/servicio')
                                    ->required()
                                    ->maxLength(600)
                                    ->rows(8)
                                    ->live(onBlur: true),
                                Schemas\Components\Group::make([
                                    Schemas\Components\Text::make('Al terminar de escribir la descripción verás aquí si ya hay productos/servicios parecidos en el catálogo.')
                                        ->color('gray')
                                        ->visible(fn (Get $get): bool => blank($get('name'))),
                                    Schemas\Components\Callout::make('Sin productos/servicios similares')
                                        ->description('No encontramos nada parecido en el catálogo ni en las solicitudes pendientes.')
                                        ->success()
                                        ->visible(fn (Get $get): bool => filled($get('name')) && self::similarProducts($get('name'))->isEmpty()),
                                    Schemas\Components\Callout::make(fn (Get $get): string => self::similarProductsHeading(self::similarProducts($get('name'))->count()))
                                        ->description('Revisa si lo que necesitas ya está en el catálogo o ya fue solicitado. Si es diferente, confírmalo para continuar.')
                                        ->warning()
                                        ->footer([
                                            Schemas\Components\View::make('filament.purchases.similar-products')
                                                ->viewData(fn (Get $get): array => ['matches' => self::similarProducts($get('name'))]),
                                        ])
                                        ->visible(fn (Get $get): bool => self::similarProducts($get('name'))->isNotEmpty()),
                                    Forms\Components\Checkbox::make('acknowledge_similar_products')
                                        ->label('Revisé los productos/servicios similares y lo que solicito es diferente')
                                        ->accepted()
                                        ->validationMessages([
                                            'accepted' => 'Confirma que revisaste los productos/servicios similares para continuar.',
                                        ])
                                        ->dehydrated(false)
                                        ->visible(fn (Get $get): bool => self::similarProducts($get('name'))->isNotEmpty()),
                                ]),
                            ])
                            ->columnSpanFull(),
                        Forms\Components\Select::make('unit_id')
                            ->label('Unidad de medida')
                            ->relationship('unit', 'name')
                            ->preload()
                            ->searchable()
                            ->required(),
                        Forms\Components\Select::make('type_purchase')
                            ->label('Seleccione el tipo de elemento a registrar')
                            ->options([
                                'servicio' => 'Servicio',
                                'proveeduria' => 'Producto',
                            ])
                            ->required(),
                    ]),
                Schemas\Components\Section::make('Documentación')
                    ->schema([
                        SpatieMediaLibraryFileUpload::make('documents')
                            ->label('(Opcional) Ficha técnica, etc')
                            ->hint('Puedes adjuntar más de un documento.')
                            ->hintColor('danger')
                            ->acceptedFileTypes(['application/pdf'])
                            ->collection('documents')
                            ->multiple(),
                    ]),
            ]);
    }

    public static function infolist(Schema $infolist): Schema
    {
        return $infolist
            ->schema([
                Schemas\Components\Section::make('Información general')
                    ->schema([
                        Infolists\Components\TextEntry::make('name')
                            ->label('Descripción del producto/servicio'),
                        Infolists\Components\TextEntry::make('unit.name')
                            ->label('Unidad de medida'),
                        Infolists\Components\TextEntry::make('type_purchase')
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
                        Infolists\Components\TextEntry::make('status')
                            ->label('Estatus')
                            ->badge()
                            ->color(fn (?string $state): string => self::statusColor($state))
                            ->formatStateUsing(fn (?string $state): string => self::statusLabel($state)),
                        Infolists\Components\TextEntry::make('rejection_reason')
                            ->label('Motivo del rechazo')
                            ->state(fn (Product $record): ?string => $record->rejectionReason())
                            ->visible(fn (Product $record): bool => filled($record->rejectionReason())),
                    ]),
                Schemas\Components\Section::make('Documentación')
                    ->visible(fn ($record) => $record->getMedia('documents')->count() > 0)
                    ->schema([
                        Infolists\Components\RepeatableEntry::make('media')
                            ->state(fn ($record) => $record->getMedia('documents'))
                            ->label('')
                            ->schema([
                                Infolists\Components\TextEntry::make('name')
                                    ->label('Nombre del archivo'),
                            ]),
                        Schemas\Components\Actions::make([
                            Actions\Action::make('Descargar')
                                ->action(function ($record) {
                                    $downloads = $record->getMedia('documents');

                                    return MediaStream::create($record->code.'-documentos.zip')->addMedia($downloads);
                                }),
                        ]),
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
                    ->label('Descripción'),
                Tables\Columns\TextColumn::make('unit.name')
                    ->label('Unidad de medida')
                    ->searchable(),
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
                Tables\Columns\TextColumn::make('status')
                    ->label('Estatus')
                    ->badge()
                    ->color(fn (?string $state): string => self::statusColor($state))
                    ->formatStateUsing(fn (?string $state): string => self::statusLabel($state))
                    ->description(fn (Product $record): ?string => filled($reason = $record->rejectionReason())
                        ? Str::limit($reason, 80)
                        : null),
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

                Actions\ViewAction::make(),
            ]);
    }

    /**
     * Productos/servicios del catálogo de la empresa en sesión que se parecen a
     * la descripción capturada.
     *
     * @return Collection<int, SimilarProduct>
     */
    public static function similarProducts(?string $description): Collection
    {
        return app(ProductSimilarityFinder::class)->find($description, (int) session()->get('company_id'));
    }

    public static function similarProductsHeading(int $count): string
    {
        return $count === 1
            ? 'Encontramos 1 producto/servicio similar'
            : "Encontramos {$count} productos/servicios similares";
    }

    private static function statusLabel(?string $status): string
    {
        return match ($status) {
            'pendiente' => 'Pendiente',
            'aprobado' => 'Aprobado',
            'rechazado' => 'Rechazado',
            default => (string) $status,
        };
    }

    private static function statusColor(?string $status): string
    {
        return match ($status) {
            'pendiente' => 'warning',
            'aprobado' => 'success',
            'rechazado' => 'danger',
            default => 'gray',
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListProducts::route('/'),
            'create' => Pages\CreateProduct::route('/create'),
        ];
    }
}
