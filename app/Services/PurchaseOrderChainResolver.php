<?php

namespace App\Services;

use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisitionApprovalChain;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Quién aprueba (nivel 2) y quién autoriza (nivel 3) una orden de compra.
 *
 * Conviven dos flujos y esta clase es lo único que sabe cuál aplica:
 *
 *  - **Por rol** — los cinco departamentos operativos del correo. Aprueba quien
 *    tenga `aprueba_orden_compra` (Alan Anaya) y autoriza quien tenga
 *    `autoriza_orden_compra` (Sergio Ordaz), sin importar cómo esté armada la
 *    cadena. La requisición sigue su camino de siempre.
 *  - **Por cadena** — el resto de la empresa, sin cambios: aprueba
 *    `chain.approver` y autoriza `chain.authorizer`.
 *
 * Una orden entra al flujo por rol si la gerencia del solicitante de su cadena
 * tiene `purchase_order_flow` y la cadena no está marcada `po_flow_excluded`.
 *
 * Regla de diseño heredada de la Fase A: el listado, el acceso a la sección y
 * el botón de respuesta tienen que leer **esto**. Si uno de los tres decide por
 * su cuenta, la orden aparece en la bandeja sin botón, o el botón aparece y el
 * detalle devuelve 403.
 */
class PurchaseOrderChainResolver
{
    public const APPROVER_ROLE = 'aprueba_orden_compra';

    public const AUTHORIZER_ROLE = 'autoriza_orden_compra';

    /**
     * Niveles de la cadena que la orden todavía tiene por delante al pasar a
     * cada estado: enviarla a revisión o aprobarla la encamina hacia ellos.
     *
     * @var array<string, array<int, string>>
     */
    private const CHAIN_LEVELS_AHEAD = [
        'revisión gerente de compras' => ['approver', 'authorizer'],
        'aprobado por gerente de compras' => ['approver', 'authorizer'],
        'aprobado por gerente solicitante' => ['authorizer'],
    ];

    /**
     * @var array<string, string>
     */
    private const LEVEL_LABELS = [
        'approver' => 'Aprueba',
        'authorizer' => 'Autoriza',
    ];

    /**
     * Cómo se nombra un nivel de la cadena que no tiene a nadie.
     */
    public const EMPTY_LEVEL = 'N/A, sin nadie en la cadena';

    /**
     * Niveles de la cadena que la orden todavía tiene por delante al pasar a
     * `$to` y que nadie puede firmar, como nivel => nombre: el firmante está
     * dado de baja, se eliminó o el nivel está vacío.
     *
     * Solo aplica por cadena: un nivel por rol lo responde quien tenga el rol,
     * y si nadie lo tiene se corrige asignándolo, sin tocar la orden.
     *
     * Un Autoriza vacío (N/A) sí cuenta. La requisición se salta ese nivel,
     * pero la orden por cadena no tiene a quién más mandarlo: T903/26 llegó
     * así a «aprobado por gerente solicitante» y se quedó sin quién la
     * autorizara (17-dic-2026). Bajo el flujo por rol, que es donde se usa N/A
     * a propósito (Soldadura y Servicios Técnicos), la orden la autoriza el rol.
     *
     * @return array<string, string>
     */
    public function unavailableSignersAhead(PurchaseOrder $order, string $to): array
    {
        $levels = self::CHAIN_LEVELS_AHEAD[$to] ?? [];
        $chain = $order->requisition?->approvalChain;

        if ($levels === [] || ! $chain || $this->usesRoleFlow($order)) {
            return [];
        }

        $unavailable = [];

        foreach ($levels as $level) {
            if ($chain->{$level.'_id'} === null) {
                $unavailable[self::LEVEL_LABELS[$level]] = self::EMPTY_LEVEL;

                continue;
            }

            $signer = $chain->{$level};

            if (! $signer?->active) {
                $unavailable[self::LEVEL_LABELS[$level]] = $signer?->name ?? 'usuario eliminado';
            }
        }

        return $unavailable;
    }

    /**
     * Por qué la orden no puede pasar a `$to`, o null si puede.
     *
     * Sin este freno la orden avanza hasta un nivel que nadie puede firmar y
     * ahí se queda: nadie la ve en su bandeja y el aviso no le llega a nadie.
     * Pasó con 17 órdenes de Contratos que Kevin siguió aprobando hacia Sergio
     * Ordaz cuando ya estaba inactivo (T401/26, el 25-nov-2026), y con T903/26,
     * cuya cadena no tenía a nadie en Autoriza.
     */
    public function advanceBlocker(PurchaseOrder $order, string $to): ?string
    {
        $unavailable = $this->unavailableSignersAhead($order, $to);

        if ($unavailable === []) {
            return null;
        }

        $signers = collect($unavailable)
            ->map(fn (string $name, string $level) => "{$level}: {$name}")
            ->implode('; ');

        $requisition = $order->requisition?->folio;

        return "La cadena de la requisición {$requisition} tiene niveles que nadie puede firmar ({$signers}), así que la orden se quedaría detenida sin que nadie pueda responderla. "
            .'Pide a Compras que le cambie la cadena en «Verificar requisiciones» o «Verificar órdenes».';
    }

    /**
     * ¿Esta orden se resuelve por rol en vez de por cadena?
     */
    public function usesRoleFlow(?PurchaseOrder $order): bool
    {
        return $this->chainUsesRoleFlow($order?->requisition?->approvalChain);
    }

    /**
     * ¿Las órdenes que salgan de esta cadena se resuelven por rol?
     *
     * Sirve antes de que exista la orden: una requisición asignada todavía sin
     * orden ya sabe por dónde va a pasar la que se le genere.
     */
    public function chainUsesRoleFlow(?PurchaseRequisitionApprovalChain $chain): bool
    {
        if (! $chain || $chain->po_flow_excluded) {
            return false;
        }

        return (bool) $chain->requester?->management?->purchase_order_flow;
    }

    /**
     * ¿El usuario es quien debe aprobar esta orden en el nivel 2?
     */
    public function isApprover(?PurchaseOrder $order, ?User $user): bool
    {
        if (! $order || ! $user) {
            return false;
        }

        return $this->usesRoleFlow($order)
            ? $user->hasRole(self::APPROVER_ROLE)
            : $order->isChainApprover($user);
    }

    /**
     * ¿El usuario es quien debe autorizar esta orden en el nivel 3?
     */
    public function isAuthorizer(?PurchaseOrder $order, ?User $user): bool
    {
        if (! $order || ! $user) {
            return false;
        }

        return $this->usesRoleFlow($order)
            ? $user->hasRole(self::AUTHORIZER_ROLE)
            : $order->isChainAuthorizer($user);
    }

    /**
     * ¿El usuario interviene en algún nivel de esta orden?
     *
     * Lo usa la policy: bajo el flujo por rol, Alan y Sergio no aparecen en la
     * cadena, así que `participatesInChain()` no basta para dejarlos abrir la
     * orden que les toca responder.
     */
    public function participates(?PurchaseOrder $order, ?User $user): bool
    {
        return $this->isApprover($order, $user) || $this->isAuthorizer($order, $user);
    }

    /**
     * Correos de quien debe aprobar esta orden en el nivel 2.
     *
     * @return array<int, string>
     */
    public function approverEmails(?PurchaseOrder $order): array
    {
        return $this->usesRoleFlow($order)
            ? $this->emailsWithRole(self::APPROVER_ROLE)
            : array_filter([$order?->requisition?->approvalChain?->approver?->email]);
    }

    /**
     * Correos de quien debe autorizar esta orden en el nivel 3.
     *
     * @return array<int, string>
     */
    public function authorizerEmails(?PurchaseOrder $order): array
    {
        return $this->usesRoleFlow($order)
            ? $this->emailsWithRole(self::AUTHORIZER_ROLE)
            : array_filter([$order?->requisition?->approvalChain?->authorizer?->email]);
    }

    /**
     * Nombres de quienes pueden aprobar esta orden hoy; vacío si no hay nadie
     * activo.
     *
     * Lo usan el avance y el PDF para los niveles que todavía no se firmaron.
     * Por rol son todos los titulares activos, porque cualquiera puede firmar;
     * por cadena, la persona de la cadena. Alguien dado de baja no cuenta,
     * venga del rol o de la cadena: ya no puede entrar a firmar, y su nombre en
     * un nivel pendiente haría creer que la orden está en su bandeja.
     *
     * @return array<int, string>
     */
    public function approverNames(?PurchaseOrder $order): array
    {
        return $this->usesRoleFlow($order)
            ? PurchaseOrder::activeNamesWithRole(self::APPROVER_ROLE)
            : $this->activeName($order?->requisition?->approvalChain?->approver);
    }

    /**
     * Nombres de quienes pueden autorizar esta orden hoy; vacío si no hay
     * nadie activo.
     *
     * @return array<int, string>
     */
    public function authorizerNames(?PurchaseOrder $order): array
    {
        return $this->usesRoleFlow($order)
            ? PurchaseOrder::activeNamesWithRole(self::AUTHORIZER_ROLE)
            : $this->activeName($order?->requisition?->approvalChain?->authorizer);
    }

    /**
     * @return array<int, string>
     */
    private function activeName(?User $user): array
    {
        return $user?->active ? [$user->name] : [];
    }

    /**
     * ¿El usuario puede entrar a la sección del nivel 2, con cualquier orden?
     */
    public function canAccessApproval(?User $user): bool
    {
        return $this->canAccessLevel($user, self::APPROVER_ROLE, 'approverChainsPR', 'aprobado por gerente de compras');
    }

    /**
     * ¿El usuario puede entrar a la sección del nivel 3, con cualquier orden?
     */
    public function canAccessAuthorization(?User $user): bool
    {
        return $this->canAccessLevel($user, self::AUTHORIZER_ROLE, 'authorizerChainsPR', 'aprobado por gerente solicitante');
    }

    /**
     * Órdenes que le tocan al usuario en el nivel 2.
     */
    public function applyApproverScope(Builder $query, ?User $user): Builder
    {
        return $this->applyScope($query, $user, self::APPROVER_ROLE, 'approverChainsPR');
    }

    /**
     * Órdenes que le tocan al usuario en el nivel 3.
     */
    public function applyAuthorizerScope(Builder $query, ?User $user): Builder
    {
        return $this->applyScope($query, $user, self::AUTHORIZER_ROLE, 'authorizerChainsPR');
    }

    /**
     * Órdenes cuya cadena corre bajo el flujo por rol.
     */
    public function whereInRoleFlow(Builder $query): Builder
    {
        return $query->whereHas('requisition.approvalChain', fn (Builder $chain) => $this->roleFlowChain($chain));
    }

    /**
     * Órdenes que siguen resolviéndose por cadena.
     *
     * Es el complemento exacto: incluye las que no tienen cadena o cuyo
     * solicitante no tiene gerencia, que deben seguir el camino de siempre.
     */
    public function whereNotInRoleFlow(Builder $query): Builder
    {
        return $query->whereDoesntHave('requisition.approvalChain', fn (Builder $chain) => $this->roleFlowChain($chain));
    }

    private function roleFlowChain(Builder $chain): Builder
    {
        return $chain
            ->where(fn (Builder $q) => $q->whereNull('po_flow_excluded')->orWhere('po_flow_excluded', 0))
            ->whereHas('requester.management', fn (Builder $m) => $m->where('purchase_order_flow', 1));
    }

    /**
     * Entra quien tiene el rol, quien está en una cadena vigente o quien tiene
     * una orden esperándolo en una cadena ya desactivada: sin esa última rama,
     * al aprobador que solo le quedan cadenas desactivadas se le escondería la
     * sección justo cuando tiene algo que responder.
     */
    private function canAccessLevel(?User $user, string $role, string $chainRelation, string $waitingStatus): bool
    {
        if (! $user) {
            return false;
        }

        return $user->hasRole($role)
            || $user->{$chainRelation}()->notArchived()->exists()
            || $this->applyScope(PurchaseOrder::query(), $user, $role, $chainRelation)
                ->where('status', $waitingStatus)
                ->exists();
    }

    /**
     * Une las dos ramas: las órdenes que le tocan por rol y las que le tocan
     * por cadena. El `1 = 0` final cierra el grupo cuando no aplica ninguna,
     * para que un usuario sin nada no termine viendo la tabla completa.
     *
     * Cuenta también las cadenas desactivadas. Desactivar una cadena solo la
     * retira para requisiciones nuevas; las órdenes que ya venían en ella
     * siguen esperando a su gente, igual que el botón de respuesta y la policy,
     * que tampoco miran si la cadena está desactivada. Filtrarlas dejó
     * T868–T875/26 sin bandeja cuando se rehicieron las cadenas de Contratos
     * el 18-nov-2026.
     */
    private function applyScope(Builder $query, ?User $user, string $role, string $chainRelation): Builder
    {
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        $chains = $user->{$chainRelation}()->pluck('id')->unique()->all();

        return $query->where(function (Builder $outer) use ($user, $role, $chains) {
            if ($user->hasRole($role)) {
                $outer->orWhere(fn (Builder $q) => $this->whereInRoleFlow($q));
            }

            if ($chains !== []) {
                $outer->orWhere(function (Builder $q) use ($chains) {
                    $this->whereNotInRoleFlow($q);
                    $q->whereHas('requisition', fn (Builder $r) => $r->whereIn('approval_chain_id', $chains));
                });
            }

            $outer->orWhereRaw('1 = 0');
        });
    }

    /**
     * @return array<int, string>
     */
    private function emailsWithRole(string $role): array
    {
        return User::withRole($role)
            ->where('active', 1)
            ->pluck('email')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}
