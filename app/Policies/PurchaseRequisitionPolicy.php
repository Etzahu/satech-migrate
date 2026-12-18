<?php

namespace App\Policies;

use App\Models\PurchaseRequisition;
use App\Models\User;
use App\Services\PurchaseInformedService;
use Illuminate\Auth\Access\HandlesAuthorization;

class PurchaseRequisitionPolicy
{
    use HandlesAuthorization;

    public function viewReviewWarehouse(User $user): bool
    {
        return $user->can('view_review_warehouse_purchase::requisition');
    }

    public function viewReview(User $user): bool
    {
        return $user->can('view_review_purchase::requisition');
    }

    public function viewApprove(User $user): bool
    {
        return $user->can('view_approve_purchase::requisition');
    }

    public function viewAuthorize(User $user): bool
    {
        return $user->can('view_authorize_purchase::requisition');
    }

    public function assign(User $user): bool
    {
        return $user->can('view_assing_purchase::requisition::requester');
    }

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return $user->can('view_any_purchase::requisition::requester');
    }

    /**
     * Roles que ven cualquier requisición sin estar en su cadena.
     *
     * Antes venían tres ids sueltos: 106 (Dirección Administrativa), 199 y 306
     * (las cuentas de sistemas). Cada uno se sostiene solo por su rol, así que
     * un cambio de persona ya no obliga a tocar código.
     *
     * @var list<string>
     */
    private const STAFF_ROLES = [
        'revisa_almacen_requisicion_compra',
        'gerente_compras',
        'comprador',
        'libera_orden_compra',
        'super_admin',
        'administrador_compras',
    ];

    /**
     * Determine whether the user can view the model.
     *
     * Las tablas la evalúan una vez por fila, así que lo barato va primero: el
     * permiso y los roles salen de lo que el usuario ya trae cargado, y la
     * cadena y el comprador son columnas de la requisición. Solo quien no pasa
     * por ahí llega a la consulta del nivel informativo.
     *
     * El informativo entra por su propia rama: no depende del permiso base ni
     * de estar en la cadena, y sin esto la bandeja lista la requisición pero
     * abrirla devuelve 403.
     */
    public function view(User $user, PurchaseRequisition $purchaseRequisition): bool
    {
        if (
            $user->can('view_purchase::requisition::requester') &&
            ($user->hasAnyRole(self::STAFF_ROLES) || $this->isSignerOrPurchaser($user, $purchaseRequisition))
        ) {
            return true;
        }

        return app(PurchaseInformedService::class)->isInformed($user, $purchaseRequisition);
    }

    /**
     * ¿Firma en la cadena de la requisición o es su comprador asignado?
     */
    private function isSignerOrPurchaser(User $user, PurchaseRequisition $purchaseRequisition): bool
    {
        $chain = $purchaseRequisition->approvalChain;

        $allowedIds = array_filter([
            $chain?->requester_id,
            $chain?->reviewer_id,
            $chain?->approver_id,
            $chain?->authorizer_id,
            $purchaseRequisition->assign_user_id,
        ]);

        return in_array($user->id, $allowedIds);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return $user->can('create_purchase::requisition::requester');
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, PurchaseRequisition $purchaseRequisition): bool
    {
        $states = [
            'borrador',
            'devuelto por almacén',
            'devuelto por revisor',
            'devuelto por gerencia',
            'devuelto por DG',
            'devuelto por comprador',
            'devuelto por gerente de compras',
        ];

        return ($user->can('update_purchase::requisition::requester') && in_array($purchaseRequisition->status, $states)) || $user->hasRole('super_admin') || $user->hasRole('administrador_compras');
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, PurchaseRequisition $purchaseRequisition): bool
    {
        return $user->can('delete_purchase::requisition::requester');
    }

    /**
     * Determine whether the user can bulk delete.
     */
    public function deleteAny(User $user): bool
    {
        return $user->can('delete_any_purchase::requisition::requester');
    }

    /**
     * Determine whether the user can permanently delete.
     */
    public function forceDelete(User $user, PurchaseRequisition $purchaseRequisition): bool
    {
        return $user->can('{{ ForceDelete }}');
    }

    /**
     * Determine whether the user can permanently bulk delete.
     */
    public function forceDeleteAny(User $user): bool
    {
        return $user->can('{{ ForceDeleteAny }}');
    }

    /**
     * Determine whether the user can restore.
     */
    public function restore(User $user, PurchaseRequisition $purchaseRequisition): bool
    {
        return $user->can('{{ Restore }}');
    }

    /**
     * Determine whether the user can bulk restore.
     */
    public function restoreAny(User $user): bool
    {
        return $user->can('{{ RestoreAny }}');
    }

    /**
     * Determine whether the user can replicate.
     */
    public function replicate(User $user, PurchaseRequisition $purchaseRequisition): bool
    {
        return true;
        // return $user->can('{{ Replicate }}');
    }

    /**
     * Determine whether the user can reorder.
     */
    public function reorder(User $user): bool
    {
        return $user->can('{{ Reorder }}');
    }
}
