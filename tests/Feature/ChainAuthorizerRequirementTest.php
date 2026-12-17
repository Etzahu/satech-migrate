<?php

namespace Tests\Feature;

use App\Filament\Purchases\Resources\PurchaseRequisition\ChainResource\Pages\CreatePurchaseRequisitionApprovalChain;
use App\Filament\Purchases\Resources\PurchaseRequisition\ChainResource\Pages\EditPurchaseRequisitionApprovalChain;
use App\Models\PurchaseRequisitionApprovalChain;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Autoriza solo puede quedar en N/A cuando las órdenes del solicitante se
 * autorizan por rol (Soldadura, Servicios Técnicos y las demás gerencias con
 * `purchase_order_flow`). En una gerencia que autoriza por cadena, la
 * requisición se salta el nivel vacío pero la orden no tiene a quién
 * mandarse: así se quedó detenida T903/26, de Contratos, el 17-dic-2026.
 */
class ChainAuthorizerRequirementTest extends TestCase
{
    use DatabaseTransactions;

    private int $reviewerId;

    private int $approverId;

    private int $authorizerId;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('compras');

        $admin = User::role('super_admin')->first();

        $this->assertNotNull($admin, 'No hay un super_admin para probar el panel.');

        $this->actingAs($admin);

        $reviewer = User::query()
            ->where('active', 1)
            ->where('email', 'like', '%@gptservices.com')
            ->first();
        $approver = User::role('aprueba_requisicion_compra')->where('active', 1)->first();
        $authorizer = User::role('autoriza_requisicion_compra')->where('active', 1)->first();

        $this->assertNotNull($reviewer, 'No hay un revisor activo para probar.');
        $this->assertNotNull($approver, 'No hay un aprobador activo para probar.');
        $this->assertNotNull($authorizer, 'No hay un autorizador activo para probar.');

        $this->reviewerId = $reviewer->getKey();
        $this->approverId = $approver->getKey();
        $this->authorizerId = $authorizer->getKey();
    }

    /**
     * Un solicitante activo sin cadenas, para que la regla de duplicados no se
     * cruce con la que se prueba aquí.
     */
    private function requester(bool $roleFlowManagement): User
    {
        $requester = User::query()
            ->where('active', 1)
            ->where('email', 'like', '%@gptservices.com')
            ->whereKeyNot($this->reviewerId)
            ->whereNotIn('id', PurchaseRequisitionApprovalChain::query()->select('requester_id'))
            ->when(
                $roleFlowManagement,
                fn (Builder $query) => $query->whereHas('management', fn (Builder $management) => $management->where('purchase_order_flow', 1)),
                fn (Builder $query) => $query->whereDoesntHave('management', fn (Builder $management) => $management->where('purchase_order_flow', 1)),
            )
            ->first();

        $this->assertNotNull($requester, $roleFlowManagement
            ? 'No hay un solicitante sin cadenas en una gerencia que autorice por rol.'
            : 'No hay un solicitante sin cadenas en una gerencia que autorice por cadena.');

        return $requester;
    }

    /**
     * @return array{requester_id: int, reviewer_id: int, approver_id: int, authorizer_id: int|null}
     */
    private function levels(User $requester, ?int $authorizerId): array
    {
        return [
            'requester_id' => $requester->getKey(),
            'reviewer_id' => $this->reviewerId,
            'approver_id' => $this->approverId,
            'authorizer_id' => $authorizerId,
        ];
    }

    public function test_exige_autoriza_si_la_gerencia_autoriza_sus_ordenes_por_cadena(): void
    {
        $requester = $this->requester(roleFlowManagement: false);

        Livewire::test(CreatePurchaseRequisitionApprovalChain::class)
            ->fillForm($this->levels($requester, null))
            ->call('create')
            ->assertHasFormErrors(['authorizer_id' => 'required']);

        $this->assertDatabaseMissing('purchase_requisition_approval_chains', ['requester_id' => $requester->getKey()]);
    }

    public function test_crea_la_cadena_por_cadena_cuando_trae_autoriza(): void
    {
        $requester = $this->requester(roleFlowManagement: false);

        Livewire::test(CreatePurchaseRequisitionApprovalChain::class)
            ->fillForm($this->levels($requester, $this->authorizerId))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('purchase_requisition_approval_chains', $this->levels($requester, $this->authorizerId));
    }

    public function test_permite_autoriza_en_na_si_la_gerencia_autoriza_sus_ordenes_por_rol(): void
    {
        $requester = $this->requester(roleFlowManagement: true);

        Livewire::test(CreatePurchaseRequisitionApprovalChain::class)
            ->fillForm($this->levels($requester, null))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('purchase_requisition_approval_chains', $this->levels($requester, null));
    }

    public function test_exige_autoriza_al_excluir_la_cadena_del_flujo_por_rol(): void
    {
        // Excluida, la cadena firma sus órdenes con su propio autorizador
        // aunque la gerencia vaya por rol.
        $requester = $this->requester(roleFlowManagement: true);
        $chain = PurchaseRequisitionApprovalChain::create($this->levels($requester, null));

        Livewire::test(EditPurchaseRequisitionApprovalChain::class, ['record' => $chain->getRouteKey()])
            ->fillForm(['po_flow_excluded' => true])
            ->call('save')
            ->assertHasFormErrors(['authorizer_id' => 'required']);

        $this->assertFalse($chain->refresh()->po_flow_excluded);
    }
}
