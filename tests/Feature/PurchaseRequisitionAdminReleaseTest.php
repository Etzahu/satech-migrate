<?php

namespace Tests\Feature;

use App\Filament\Purchases\Resources\PurchaseRequisition\HistoryResource\Pages\ManagePR;
use App\Mail\PurchaseRequisition\Notification;
use App\Models\PurchaseRequisition;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El super administrador libera una requisición en revisión sin las firmas
 * que falten: pasa directo a «aprobado por DG», lista para asignar comprador.
 *
 * Corre contra la base real dentro de una transacción.
 */
class PurchaseRequisitionAdminReleaseTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        Mail::fake();

        Filament::setCurrentPanel('compras');
    }

    private function actingAsRole(string $role): User
    {
        $user = User::forceCreate([
            'name' => "Prueba {$role}",
            'email' => "prueba.liberacion.{$role}@gptservices.com",
            'puesto' => 'Prueba',
            'active' => true,
        ]);

        $user->assignRole($role);

        $this->actingAs($user);

        return $user;
    }

    /**
     * Una requisición que espera una firma y cuyo solicitante sigue activo.
     */
    private function requisitionInReview(): PurchaseRequisition
    {
        $requisition = PurchaseRequisition::query()
            ->whereIn('status', PurchaseRequisition::REVIEW_STATUSES)
            ->whereNotNull('date_delivery')
            ->whereHas('project')
            ->whereHas('approvalChain.requester', fn ($query) => $query->where('active', 1)->whereNotNull('email')->whereNotNull('management_id'))
            ->latest('id')
            ->first();

        $this->assertNotNull($requisition, 'No hay requisiciones en revisión con solicitante activo para probar.');

        session(['company_id' => $requisition->company_id]);

        return $requisition;
    }

    private function requisitionIn(string $status): PurchaseRequisition
    {
        $requisition = new PurchaseRequisition;
        $requisition->status = $status;

        return $requisition;
    }

    public function test_el_super_admin_libera_una_requisicion_en_revision(): void
    {
        $admin = $this->actingAsRole('super_admin');
        $requisition = $this->requisitionInReview();
        $previous = $requisition->status;

        Livewire::test(ManagePR::class)
            ->set('activeTab', 'all')
            ->callTableAction('liberar_requisicion', $requisition, data: ['motivo' => 'El revisor está de incapacidad.'])
            ->assertHasNoTableActionErrors();

        $requisition->refresh();

        $this->assertSame('aprobado por DG', $requisition->status);

        $history = $requisition->status()->history()->latest('id')->first();

        $this->assertSame($previous, $history->from);
        $this->assertSame('El revisor está de incapacidad.', $history->getCustomProperty('respuesta'));
        $this->assertTrue($history->getCustomProperty('liberado_por_administrador'));
        $this->assertSame($admin->id, $history->getCustomProperty('admin_id'));

        Mail::assertSent(Notification::class, fn (Notification $mail) => $mail->hasTo($requisition->approvalChain->requester->email));
    }

    public function test_el_super_admin_libera_una_requisicion_en_borrador(): void
    {
        $this->actingAsRole('super_admin');

        $requisition = PurchaseRequisition::query()
            ->where('status', 'borrador')
            ->whereNotNull('date_delivery')
            ->whereHas('project')
            ->whereHas('approvalChain.requester', fn ($query) => $query->where('active', 1)->whereNotNull('email')->whereNotNull('management_id'))
            ->latest('id')
            ->first();

        if (! $requisition) {
            $this->markTestSkipped('No hay requisiciones en borrador con solicitante activo para probar.');
        }

        session(['company_id' => $requisition->company_id]);

        Livewire::test(ManagePR::class)
            ->set('activeTab', 'all')
            ->assertTableActionVisible('liberar_requisicion', $requisition)
            ->callTableAction('liberar_requisicion', $requisition, data: ['motivo' => 'Compra urgente autorizada por Dirección.'])
            ->assertHasNoTableActionErrors();

        $requisition->refresh();

        $this->assertSame('aprobado por DG', $requisition->status);
        $this->assertSame('borrador', $requisition->status()->history()->latest('id')->first()->from);
    }

    public function test_el_motivo_es_obligatorio(): void
    {
        $this->actingAsRole('super_admin');
        $requisition = $this->requisitionInReview();
        $previous = $requisition->status;

        Livewire::test(ManagePR::class)
            ->set('activeTab', 'all')
            ->callTableAction('liberar_requisicion', $requisition, data: ['motivo' => ''])
            ->assertHasTableActionErrors(['motivo' => 'required']);

        $this->assertSame($previous, $requisition->fresh()->status);

        Mail::assertNothingSent();
    }

    public function test_no_se_ofrece_al_gerente_de_compras(): void
    {
        $this->actingAsRole('gerente_compras');
        $requisition = $this->requisitionInReview();

        Livewire::test(ManagePR::class)
            ->set('activeTab', 'all')
            ->assertTableActionHidden('liberar_requisicion', $requisition);
    }

    public function test_solo_una_requisicion_en_borrador_o_en_revision_se_puede_liberar(): void
    {
        foreach (['borrador', ...PurchaseRequisition::REVIEW_STATUSES] as $status) {
            $this->assertTrue($this->requisitionIn($status)->canBeReleasedByAdmin(), "Debería poder liberarse en «{$status}».");
        }

        $notInReview = ['devuelto por revisor', 'aprobado por DG', 'comprador asignado', 'cerrada', 'cancelado por administrador'];

        foreach ($notInReview as $status) {
            $this->assertFalse($this->requisitionIn($status)->canBeReleasedByAdmin(), "No debería poder liberarse en «{$status}».");
        }
    }

    public function test_la_liberacion_no_aparece_como_respuesta_en_las_bandejas(): void
    {
        foreach (['revisión por almacén', 'revisión', 'aprobado por revisor'] as $status) {
            $this->assertFalse(
                $this->requisitionIn($status)->status()->canBe('aprobado por DG'),
                "Desde «{$status}» el flujo normal no debe ofrecer aprobar por DG.",
            );
        }
    }
}
