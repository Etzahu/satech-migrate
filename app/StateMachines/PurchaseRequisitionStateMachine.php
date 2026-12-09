<?php

namespace App\StateMachines;

use App\Mail\PurchaseRequisition\Notification;
use App\Models\User;
use App\Services\PurchaseRequisitionCreationService;
use App\Services\PurchaseRequisitionFlowService;
use Asantibanez\LaravelEloquentStateMachines\StateMachines\StateMachine;
use Illuminate\Support\Facades\Mail;
use Throwable;

class PurchaseRequisitionStateMachine extends StateMachine
{
    public function recordHistory(): bool
    {
        return true;
    }

    public function transitions(): array
    {
        return [
            // El comodín no distingue una requisición abierta de una que ya
            // terminó; para cancelar, eso lo decide canBeCancelledByAdmin(), y
            // para liberar sin las firmas que falten, canBeReleasedByAdmin().
            // Va en el comodín para que canBe() no la ofrezca en las bandejas.
            '*' => ['comprador reasignado', 'cerrada', 'revisión por almacén', 'revisión', 'cadena reasignada', 'cancelado por administrador', 'aprobado por DG'],
            'borrador' => ['revisión por almacén', 'revisión', 'aprobado por revisor'],

            'devuelto por revisor' => ['revisión por almacén', 'revisión'],
            'devuelto por gerencia' => ['revisión por almacén', 'revisión'],
            'devuelto por DG' => ['revisión por almacén', 'revisión'],
            'devuelto por almacén' => ['revisión por almacén', 'revisión'],
            'devuelto por comprador' => ['revisión por almacén', 'revisión'],
            'devuelto por gerente de compras' => ['revisión por almacén', 'revisión'],
            'cadena reasignada' => ['revisión por almacén', 'revisión'],

            'revisión por almacén' => ['revisión', 'devuelto por almacén'],
            'revisión' => ['aprobado por revisor', 'devuelto por revisor', 'cancelado por revisor'],
            'aprobado por revisor' => ['aprobado por gerencia', 'devuelto por gerencia', 'cancelado por gerencia'],
            'aprobado por gerencia' => ['aprobado por DG', 'devuelto por DG', 'cancelado por DG'],
            'aprobado por DG' => ['comprador asignado', 'devuelto por gerente de compras'],
            'comprador asignado' => ['devuelto por comprador'],
        ];
    }

    public function defaultState(): ?string
    {
        return 'borrador';
    }

    public function afterTransitionHooks(): array
    {
        // TODO: falta crear la logica en el caso donde los items de una partida si los tenga completo almacen
        return [
            'cadena reasignada' => [
                function ($to, $model) {
                    $recipient = $model->approvalChain->requester;
                    $service = new PurchaseRequisitionCreationService;

                    // Obtener el old_chain_id de la última transición
                    $latestHistory = $model->status()->history()
                        ->where('to', 'cadena reasignada')
                        ->orderBy('created_at', 'desc')
                        ->first();

                    $oldChainId = $latestHistory && isset($latestHistory->custom_properties['old_chain_id'])
                        ? $latestHistory->custom_properties['old_chain_id']
                        : $model->approval_chain_id;

                    $data = $service->generateDataForReassignmentEmail(
                        $model,
                        $oldChainId,
                        $model->approval_chain_id
                    );

                    Mail::to($recipient)->send(new Notification($data));
                },
            ],
            'revisión por almacén' => [
                function ($to, $model) {
                    $users = User::withRole('revisa_almacen_requisicion_compra')->get();
                    $service = new PurchaseRequisitionCreationService;
                    $recipient = $service->getUserForEmail($users?->toArray());
                    $data = $service->generateDataForEmail('revisar existencia', $model);
                    Mail::to($recipient)->send(new Notification($data));
                },
            ],
            // Si quien revisa es quien solicitó, la revisión se aprueba sola y
            // el aviso va directo al nivel siguiente.
            'revisión' => [
                function ($to, $model) {
                    if (app(PurchaseRequisitionFlowService::class)->approveRepeatedLink($model)) {
                        return;
                    }

                    $recipient = $model->approvalChain->reviewer;
                    $service = new PurchaseRequisitionCreationService;
                    $data = $service->generateDataForEmail('revisar', $model);
                    Mail::to($recipient)->send(new Notification($data));
                    if ($model->status()->latest()->from == 'revisar') {
                        $itemsHaveModifications = $service->compareRequestedAndPurchase($model->items);
                        if (count($itemsHaveModifications) > 0) {
                            $recipient = $model->approvalChain->requester;
                            $data = $service->generateDataForEmail('Almacén editó las partidas', $model);
                            $itemsForEmail = $service->getItemsForEmail($itemsHaveModifications);
                            $data['items'] = $itemsForEmail;
                            Mail::to($recipient)->send(new Notification($data));
                        }
                    }
                },
            ],
            // Si quien aprueba es quien revisó, la aprobación sale sola.
            'aprobado por revisor' => [
                function ($to, $model) {
                    if (app(PurchaseRequisitionFlowService::class)->approveRepeatedLink($model)) {
                        return;
                    }

                    $recipient = $model->approvalChain->approver;
                    $service = new PurchaseRequisitionCreationService;
                    // $recipient = $service->getUserForEmail($users?->toArray());
                    $data = $service->generateDataForEmail('revisar', $model);
                    Mail::to($recipient)->send(new Notification($data));
                },
            ],
            'devuelto por almacén' => [
                function ($to, $model) {
                    $recipient = $model->approvalChain->requester;
                    $service = new PurchaseRequisitionCreationService;
                    // $recipient = $service->getUserForEmail($users?->toArray());
                    $data = $service->generateDataForEmail('devuelto por almacén', $model);
                    Mail::to($recipient)->send(new Notification($data));
                },
            ],
            'devuelto por revisor' => [
                function ($to, $model) {
                    $recipient = $model->approvalChain->requester;
                    $service = new PurchaseRequisitionCreationService;
                    // $recipient = $service->getUserForEmail($users?->toArray());
                    $data = $service->generateDataForEmail('devuelto por revisor', $model);
                    Mail::to($recipient)->send(new Notification($data));
                },
            ],
            'cancelado por revisor' => [
                function ($to, $model) {
                    $recipient = $model->approvalChain->requester;
                    $service = new PurchaseRequisitionCreationService;
                    // $recipient = $service->getUserForEmail($users?->toArray());
                    $data = $service->generateDataForEmail('cancelado por revisor', $model);
                    Mail::to($recipient)->send(new Notification($data));
                },
            ],
            // La requisición no espera a nadie si la cadena no tiene autorizador
            // —el nivel se eliminó en Soldadura y Servicios Técnicos— o si quien
            // autoriza es quien aprobó: en ambos casos avanza sola y este correo
            // no sale. Se resuelve aquí, y no en cada vista, para que valga
            // igual cuando se llega en cascada desde un nivel repetido.
            'aprobado por gerencia' => [
                function ($to, $model) {
                    $flow = app(PurchaseRequisitionFlowService::class);

                    if (! $flow->requiresAuthorization($model)) {
                        $flow->advanceAfterManagementApproval($model);

                        return;
                    }

                    if ($flow->approveRepeatedLink($model)) {
                        return;
                    }

                    $recipient = $model->approvalChain?->authorizer;

                    if (! $recipient) {
                        return;
                    }

                    $service = new PurchaseRequisitionCreationService;
                    $data = $service->generateDataForEmail('aprobar', $model);
                    Mail::to($recipient)->send(new Notification($data));
                },
            ],
            'devuelto por gerencia' => [
                function ($to, $model) {
                    $recipient = $model->approvalChain->requester;
                    $service = new PurchaseRequisitionCreationService;
                    // $recipient = $service->getUserForEmail($users?->toArray());
                    $data = $service->generateDataForEmail('devuelto por gerencia', $model);
                    Mail::to($recipient)->send(new Notification($data));
                },
            ],
            'cancelado por gerencia' => [
                function ($to, $model) {
                    $recipient = $model->approvalChain->requester;
                    $service = new PurchaseRequisitionCreationService;
                    // $recipient = $service->getUserForEmail($users?->toArray());
                    $data = $service->generateDataForEmail('cancelado por gerencia', $model);
                    Mail::to($recipient)->send(new Notification($data));
                },
            ],
            'aprobado por DG' => [
                function ($to, $model) {
                    $recipient = $model->approvalChain->requester;
                    $service = new PurchaseRequisitionCreationService;
                    // $recipient = $service->getUserForEmail($users?->toArray());
                    $data = $service->generateDataForEmail('aprobado por dirección general', $model);
                    $moreUsers = $service->getUserForEmailPRFinish($model);
                    Mail::to($recipient)->cc($moreUsers)->send(new Notification($data));
                },
            ],
            'devuelto por DG' => [
                function ($to, $model) {
                    $recipient = $model->approvalChain->requester;
                    $service = new PurchaseRequisitionCreationService;
                    // $recipient = $service->getUserForEmail($users?->toArray());
                    $data = $service->generateDataForEmail('devuelto por dirección general', $model);
                    Mail::to($recipient)->send(new Notification($data));
                },
            ],
            'cancelado por DG' => [
                function ($to, $model) {
                    $recipient = $model->approvalChain->requester;
                    $service = new PurchaseRequisitionCreationService;
                    // $recipient = $service->getUserForEmail($users?->toArray());
                    $data = $service->generateDataForEmail('cancelado por dirección general', $model);
                    Mail::to($recipient)->send(new Notification($data));
                },
            ],
            // Saca la requisición del flujo desde cualquier nivel, para lo que
            // nadie puede responder. El motivo va en el correo. Si el correo
            // falla, la cancelación ya quedó guardada y no debe verse como error.
            'cancelado por administrador' => [
                function ($to, $model) {
                    $recipient = $model->approvalChain?->requester;

                    if (! $recipient?->active || blank($recipient->email)) {
                        return;
                    }

                    try {
                        $service = new PurchaseRequisitionCreationService;
                        $data = $service->generateDataForEmail('cancelado por administrador', $model);
                        $data['reason'] = $model->status()->history()
                            ->where('to', 'cancelado por administrador')
                            ->latest('id')
                            ->first()
                            ?->getCustomProperty('respuesta');

                        Mail::to($recipient)->send(new Notification($data));
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                },
            ],
            'comprador asignado' => [
                function ($to, $model) {
                    $model->load('responsiblePurchaseOrder');
                    $recipient = $model->responsiblePurchaseOrder->email;
                    $service = new PurchaseRequisitionCreationService;
                    $data = $service->generateDataForEmail('colocar orden de compra', $model);
                    $moreUsers = $service->getUserAssignedPurchaser($model);

                    Mail::to($recipient)
                        ->cc($moreUsers)
                        ->send(new Notification($data));
                },
            ],
            'comprador reasignado' => [
                function ($to, $model) {
                    $model->load('responsiblePurchaseOrder');
                    $recipient = $model->responsiblePurchaseOrder->email;
                    $service = new PurchaseRequisitionCreationService;
                    $data = $service->generateDataForEmail('comprador reasignado-colocar orden de compra', $model);
                    $moreUsers = $service->getUserAssignedPurchaser($model);

                    Mail::to($recipient)
                        ->cc($moreUsers)
                        ->send(new Notification($data));
                },
            ],
            'devuelto por comprador' => [
                function ($to, $model) {
                    $recipient = $model->approvalChain->requester;
                    $service = new PurchaseRequisitionCreationService;
                    $model->assign_user_id = null;
                    $model->save();
                    $data = $service->generateDataForEmail('devuelto por comprador', $model);
                    Mail::to($recipient)->send(new Notification($data));
                },
            ],
            'devuelto por gerente de compras' => [
                function ($to, $model) {
                    $recipient = $model->approvalChain->requester;
                    $service = new PurchaseRequisitionCreationService;
                    $model->assign_user_id = null;
                    $model->save();
                    $data = $service->generateDataForEmail('devuelto por gerente de compras', $model);
                    Mail::to($recipient)->send(new Notification($data));
                },
            ],
            'cerrada' => [
                function ($to, $model) {
                    $recipient = $model->approvalChain->requester;
                    $moreUsers[] = User::withRole('gerente_compras')->value('email');
                    $service = new PurchaseRequisitionCreationService;
                    $data = $service->generateDataForEmail('cerrada', $model);
                    Mail::to($recipient)
                        ->cc($moreUsers)
                        ->send(new Notification($data));
                },
            ],
        ];
    }
}
