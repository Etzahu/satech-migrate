<?php

namespace App\Filament\Purchases\Resources\PurchaseRequisition;

use App\Filament\Purchases\Resources\PurchaseRequisition\HistoryResource\Pages;
use App\Models\Management;
use App\Models\PurchaseRequisition;
use App\Services\GoogleSheetsRequisitionService;
use App\Services\SpreadsheetExporter;
use Carbon\Carbon;
use Filament\Actions;
use Filament\Actions\ActionGroup;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Rap2hpoutre\FastExcel\SheetCollection;
use Tapp\FilamentAuditing\RelationManagers\AuditsRelationManager;

class HistoryResource extends Resource
{
    protected static ?string $model = PurchaseRequisition::class;

    protected static ?string $modelLabel = 'Historial de requisición';

    protected static ?string $pluralModelLabel = 'Historial de requisiciones';

    protected static ?string $navigationLabel = 'Historial';

    protected static ?string $slug = 'requisiciones-historial';

    protected static string|\UnitEnum|null $navigationGroup = 'Requisiciones';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-minus';

    protected static ?int $navigationSort = 12;

    public static function canAccess(): bool
    {
        return
            auth()->user()->hasRole('solicita_requisicion_compra') ||
            auth()->user()->hasRole('revisa_almacen_requisicion_compra') ||
            auth()->user()->hasRole('revisa_requisicion_compra') ||
            auth()->user()->hasRole('aprueba_requisicion_compra') ||
            auth()->user()->hasRole('autoriza_requisicion_compra') ||
            auth()->user()->hasRole('gerente_compras') ||
            auth()->user()->hasRole('visor_requisiciones') ||
            auth()->user()->hasRole('informativo_compras') ||
            auth()->user()->hasRole('comprador') ||
            auth()->user()->hasRole('super_admin') ||
            auth()->user()->hasRole('administrador_compras');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getCreateAuthorizationResponse(): Response
    {
        return Response::deny();
    }

    public static function form(Schema $form): Schema
    {
        return RequesterResource::form(
            $form,
            fn () => Tabs\Tab::make('Flujo de aprobación')
                ->hidden()
                ->schema([])
        );
    }

    public static function infolist(Schema $infolist): Schema
    {
        $options = [];

        return RequesterResource::infolist($infolist, $options);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('folio')
                    ->label('Folio')
                    ->copyable()
                    ->sortable()
                    ->searchable(),
                Tables\Columns\TextColumn::make('approvalChain.requester.name')
                    ->label('Solicitante')
                    ->searchable(),
                Tables\Columns\TextColumn::make('project.name')
                    ->label('Proyecto')
                    ->searchable(),
                Tables\Columns\TextColumn::make('motive')
                    ->label('Referencia')
                    ->words(5)
                    ->searchable(),
                Tables\Columns\TextColumn::make('date_delivery')
                    ->label('Fecha deseable de entrega')
                    ->date()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable(),
                Tables\Columns\TextColumn::make('status')
                    ->label('Estatus')
                    ->searchable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Fecha de creación')
                    ->dateTime('d-m-Y')->sinceTooltip()
                    ->sinceTooltip()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),
                Tables\Columns\TextColumn::make('updated_at')
                    ->label('Fecha de actualización')
                    ->dateTime('d-m-Y')->sinceTooltip()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label('Estatus')
                    ->options(PurchaseRequisition::select('id', 'status')->orderBy('status', 'asc')->get()->pluck('status', 'status')->unique())
                    ->attribute('status'),
                Tables\Filters\Filter::make('created_at')
                    ->schema([
                        Forms\Components\DatePicker::make('created_from')
                            ->label('Creados desde'),
                        Forms\Components\DatePicker::make('created_until')
                            ->label('Creados hasta'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['created_from'],
                                fn (Builder $query, $date): Builder => $query->whereDate('created_at', '>=', $date),
                            )
                            ->when(
                                $data['created_until'],
                                fn (Builder $query, $date): Builder => $query->whereDate('created_at', '<=', $date),
                            );
                    }),
                Tables\Filters\Filter::make('gerencias')
                    ->schema([
                        Forms\Components\Select::make('management_id')
                            ->label('Gerencia')
                            ->options(Management::all()->pluck('name', 'id')),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['management_id'],
                                fn (Builder $query, $management): Builder => $query
                                    ->withWhereHas('approvalChain.requester', function ($query) use ($management) {
                                        $query->where('management_id', $management);
                                    })
                                    ->orderBy('created_at', 'ASC'),
                            );
                    }),
            ])
            ->headerActions([
                Actions\Action::make('Generar reporte')
                    ->slideOver()
                    ->modalWidth(Width::FiveExtraLarge)
                    ->visible(
                        auth()->user()->hasRole('libera_orden_compra') ||
                            auth()->user()->hasRole('comprador') ||
                            auth()->user()->hasRole('gerente_compras') ||
                            auth()->user()->hasRole('super_admin') ||
                            auth()->user()->hasRole('visor_requisiciones') ||
                            auth()->user()->hasRole('administrador_compras')
                    )
                    ->schema(
                        [
                            Forms\Components\ToggleButtons::make('type_save')
                                ->label('Guardar información en:')
                                ->required()
                                ->options([
                                    'excel' => 'Excel',
                                    'sheets' => 'Google Sheets',
                                ])
                                ->icons([
                                    'excel' => 'fileicon-microsoft-excel',
                                    'sheets' => 'si-googlesheets',
                                ])
                                ->colors([
                                    'excel' => 'info',
                                    'sheets' => 'success',
                                ])
                                ->default('excel')
                                ->inline()
                                ->disableOptionWhen(fn (string $value): bool => $value === 'sheets' && ! auth()->user()->hasRole('comprador')),
                            Forms\Components\CheckboxList::make('columns')
                                ->label('Datos de la requisición')
                                ->bulkToggleable()
                                ->columns(4)
                                ->required()
                                ->options([
                                    'folio' => 'Folio',
                                    'motivo' => 'Motivo',
                                    'partidas' => 'Partidas',
                                    'prioridad' => 'Prioridad',
                                    'tipo' => 'Tipo',
                                    'observaciones' => 'Observaciones',
                                    'fecha de entrega' => 'Fecha de entrega',
                                    'dirección de entrega' => 'Dirección de entrega',
                                    'estatus' => 'Estatus',
                                    'empresa' => 'Empresa',
                                    'proyecto' => 'Proyecto',
                                    'solicitante' => 'Solicitante',
                                    'comprador' => 'Comprador',
                                    'fecha de creacion' => 'Fecha de creación',
                                ])
                                ->afterStateHydrated(function ($component, $state) {
                                    if (! filled($state)) {
                                        $component->state(['solicitante', 'motivo', 'comprador', 'folio', 'partidas', 'proyecto', 'partidas']);
                                    }
                                }),
                            Forms\Components\ToggleButtons::make('without_orders')
                                ->label('¿Qué requisiciones desea incluir?')
                                ->options([
                                    true => 'Solo las que tienen orden',
                                    false => 'Solo las que NO tienen orden',
                                ])
                                ->default(false)
                                ->inline(),
                            Schemas\Components\Grid::make([
                                'sm' => 1,
                                'md' => 2,
                                'lg' => 2,
                                'xl' => 2,
                            ])->schema([
                                Forms\Components\DatePicker::make('created_start')
                                    ->label('Creados desde')
                                    ->beforeOrEqual('created_end')
                                    ->required(),
                                Forms\Components\DatePicker::make('created_end')
                                    ->label('Creados hasta')
                                    ->afterOrEqual('created_start')
                                    ->default(now())
                                    ->required(),
                            ]),
                        ]
                    )
                    ->action(function (array $data) {
                        $startDate = Carbon::createFromFormat('Y-m-d', $data['created_start'])->startOfDay();
                        $endDate = Carbon::createFromFormat('Y-m-d', $data['created_end'])->endOfDay();

                        if ($data['type_save'] == 'sheets') {
                            try {
                                $sheetsService = new GoogleSheetsRequisitionService;
                                $result_sheets = $sheetsService->processRequisitionsReport($data);

                                // Sanitizar y codificar correctamente los datos para UTF-8
                                $userSheet = htmlspecialchars($result_sheets['user_sheet'], ENT_QUOTES, 'UTF-8');
                                $userName = htmlspecialchars($result_sheets['user_name'], ENT_QUOTES, 'UTF-8');
                                $dateRange = htmlspecialchars($result_sheets['date_range'], ENT_QUOTES, 'UTF-8');
                                $totalRequisitions = (int) $result_sheets['total_requisitions'];
                                $spreadsheetUrl = filter_var($result_sheets['spreadsheet_url'], FILTER_SANITIZE_URL);

                                return Notification::make()
                                    ->title('Reporte cargado correctamente en tu hoja personal')
                                    ->success()
                                    ->body("Las requisiciones se han cargado en tu hoja personal <strong>{$userSheet}</strong><br>
                                           <a href='{$spreadsheetUrl}' target='_blank' class='font-bold text-blue-600 underline hover:text-blue-800'>
                                               Abrir Google Sheets
                                           </a><br>
                                           <small class='text-gray-600'>
                                               Usuario: {$userName}<br>
                                               Rango: {$dateRange}<br>
                                               Total de requisiciones: {$totalRequisitions}
                                           </small>")
                                    ->persistent()
                                    ->send();
                            } catch (\Exception $e) {
                                $errorMessage = htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');

                                return Notification::make()
                                    ->title('Error al cargar en Google Sheets')
                                    ->danger()
                                    ->body("Error: {$errorMessage}")
                                    ->persistent()
                                    ->send();
                            }
                        } else {
                            // Exportación a Excel usando el servicio reestructurado
                            try {
                                $exportService = new GoogleSheetsRequisitionService;
                                $requisitionsData = $exportService->processRequisitionsReport($data);

                                // Preparar datos de items para la segunda hoja
                                $models = PurchaseRequisition::with(['items.product'])
                                    ->where('company_id', session()->get('company_id'))
                                    ->whereBetween('created_at', [$startDate, $endDate]);

                                if ($data['without_orders'] ?? false) {
                                    $models->whereHas('orders');
                                } else {
                                    $models->whereDoesntHave('orders')
                                        ->whereIn('status', ['comprador asignado', 'comprador reasignado']);
                                }
                                $models = $models->get();

                                if (blank($models)) {
                                    return Notification::make()
                                        ->title('No se encontraron registros')
                                        ->danger()
                                        ->send();
                                }

                                $dataItems = [];

                                // Se recorre por requisición para no cargar la
                                // requisición de cada partida por separado.
                                foreach ($models as $requisition) {
                                    foreach ($requisition->items as $item) {
                                        $dataItems[] = [
                                            'Requisición' => $requisition->folio,
                                            'Cantidad' => $item->quantity_purchase,
                                            'Producto-Servicio' => $item->product->name,
                                            'Tipo' => $item->product->type_purchase,
                                            'Observaciones' => $item->observation,
                                        ];
                                    }
                                }

                                $sheets = new SheetCollection([
                                    'requisiciones' => $requisitionsData,
                                    'partidas' => $dataItems,
                                ]);

                                return SpreadsheetExporter::make($sheets)
                                    ->download("requisiciones de compra {$startDate->format('d-m-Y')} {$endDate->format('d-m-Y')}.xlsx");
                            } catch (\Exception $e) {
                                $errorMessage = htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');

                                return Notification::make()
                                    ->title('Error al generar reporte Excel')
                                    ->danger()
                                    ->body("Error: {$errorMessage}")
                                    ->persistent()
                                    ->send();
                            }
                        }
                    }),
            ])
            ->recordActions([
                ActionGroup::make([
                    Actions\ViewAction::make(),
                    Actions\EditAction::make(),
                    Actions\Action::make('Ver pdf')
                        ->icon('heroicon-m-document')
                        ->url(fn ($record) => (string) route('requisition.pdf', ['id' => $record->id]))
                        ->openUrlInNewTab(),
                    // Para lo que nadie puede responder: saca la requisición del
                    // flujo desde el nivel en que esté. Con órdenes vivas no se
                    // ofrece; primero se cancelan las órdenes.
                    Actions\Action::make('cancelar_requisicion')
                        ->label('Cancelar requisición')
                        ->icon('heroicon-m-x-circle')
                        ->color('danger')
                        ->visible(fn (PurchaseRequisition $record) => (auth()->user()->hasRole('super_admin') || auth()->user()->hasRole('gerente_compras'))
                            && $record->canBeCancelledByAdmin())
                        ->requiresConfirmation()
                        ->modalHeading('¿Cancelar la requisición?')
                        ->modalDescription('La requisición sale del flujo desde el nivel en que esté, aunque nadie pueda responderlo. Si la cuenta del solicitante sigue activa, se le avisará por correo con el motivo.')
                        ->schema([
                            Forms\Components\Textarea::make('motivo')
                                ->label('Motivo')
                                ->required(),
                        ])
                        ->modalSubmitActionLabel('Sí, cancelar la requisición')
                        ->modalCancelActionLabel('No, volver')
                        ->action(function (PurchaseRequisition $record, array $data) {
                            if (! $record->canBeCancelledByAdmin()) {
                                Notification::make()
                                    ->title('La requisición ya no se puede cancelar')
                                    ->body("La requisición {$record->folio} ya terminó o tiene órdenes en curso.")
                                    ->warning()
                                    ->send();

                                return;
                            }

                            try {
                                $record->status()->transitionTo('cancelado por administrador', [
                                    'respuesta' => $data['motivo'],
                                    'admin_id' => auth()->id(),
                                    'admin_name' => auth()->user()->name,
                                    'previous_state' => $record->status,
                                ]);

                                Notification::make()
                                    ->title('Requisición cancelada')
                                    ->body("La requisición {$record->folio} salió del flujo.")
                                    ->success()
                                    ->send();
                            } catch (\Exception $e) {
                                Notification::make()
                                    ->title('Error al cancelar la requisición')
                                    ->body('No se pudo cancelar la requisición: '.$e->getMessage())
                                    ->danger()
                                    ->send();
                            }
                        }),
                    // Salta las firmas que falten: la requisición queda aprobada
                    // desde el nivel de revisión en que esté y pasa a asignación
                    // de comprador. El motivo queda en el historial.
                    Actions\Action::make('liberar_requisicion')
                        ->label('Liberar requisición')
                        ->icon('heroicon-m-check-badge')
                        ->color('success')
                        ->visible(fn (PurchaseRequisition $record) => auth()->user()->hasRole('super_admin')
                            && $record->canBeReleasedByAdmin())
                        ->requiresConfirmation()
                        ->modalHeading('¿Liberar la requisición?')
                        ->modalDescription('La requisición pasa directo a «aprobado por DG» desde borrador o desde el nivel de revisión en que esté, sin las firmas que falten, y queda lista para asignarle comprador. Se avisará como en cualquier requisición aprobada.')
                        ->schema([
                            Forms\Components\Textarea::make('motivo')
                                ->label('Motivo')
                                ->required(),
                        ])
                        ->modalSubmitActionLabel('Sí, liberar la requisición')
                        ->modalCancelActionLabel('No, volver')
                        ->action(function (PurchaseRequisition $record, array $data) {
                            if (! auth()->user()->hasRole('super_admin') || ! $record->canBeReleasedByAdmin()) {
                                Notification::make()
                                    ->title('La requisición ya no se puede liberar')
                                    ->body("La requisición {$record->folio} ya está en «{$record->status}».")
                                    ->warning()
                                    ->send();

                                return;
                            }

                            try {
                                $record->status()->transitionTo('aprobado por DG', [
                                    'respuesta' => $data['motivo'],
                                    'liberado_por_administrador' => true,
                                    'admin_id' => auth()->id(),
                                    'admin_name' => auth()->user()->name,
                                    'previous_state' => $record->status,
                                ]);

                                Notification::make()
                                    ->title('Requisición liberada')
                                    ->body("La requisición {$record->folio} quedó aprobada y lista para asignar comprador.")
                                    ->success()
                                    ->send();
                            } catch (\Exception $e) {
                                Notification::make()
                                    ->title('Error al liberar la requisición')
                                    ->body('No se pudo liberar la requisición: '.$e->getMessage())
                                    ->danger()
                                    ->send();
                            }
                        }),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            AuditsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManagePR::route('/'),
            'view' => Pages\View::route('/{record}'),
            'edit' => Pages\Edit::route('/{record}/edit'),
        ];
    }

    public static function contactDataItems($model)
    {
        $result = '';
        $items = $model->items;
        foreach ($items as $item) {
            $resum = "{$item->product->name} ({$item->product->type_purchase})\n";
            $result .= $resum;
        }

        return $result;
    }
}
