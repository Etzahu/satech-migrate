<?php

namespace Tests\Feature;

use App\Filament\Purchases\Resources\PurchaseOrder\HistoryResource\Pages\ManagePR;
use App\Mail\PurchaseOrder\Notification;
use App\Models\PurchaseOrder;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El super administrador libera una orden en revisión sin las firmas que
 * falten: pasa directo a «autorizada para proveedor».
 *
 * Corre contra la base real dentro de una transacción. Bus::fake() evita que
 * el observer de la orden exporte a las hojas de Google reales al guardarla.
 */
class PurchaseOrderAdminReleaseTest extends TestCase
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
     * Una orden que espera una firma y cuyo comprador sigue activo.
     */
    private function orderInReview(): PurchaseOrder
    {
        $order = PurchaseOrder::query()
            ->whereIn('status', PurchaseOrder::REVIEW_STATUSES)
            ->whereHas('purchaser', fn ($query) => $query->where('active', 1)->whereNotNull('email'))
            ->whereHas('requisition.approvalChain')
            ->latest('id')
            ->first();

        $this->assertNotNull($order, 'No hay órdenes en revisión con comprador activo para probar.');

        session(['company_id' => $order->company_id]);

        return $order;
    }

    private function orderIn(string $status): PurchaseOrder
    {
        $order = new PurchaseOrder;
        $order->status = $status;

        return $order;
    }

    public function test_el_super_admin_libera_una_orden_en_revision(): void
    {
        $admin = $this->actingAsRole('super_admin');
        $order = $this->orderInReview();
        $previous = $order->status;

        Livewire::test(ManagePR::class)
            ->set('activeTab', 'all')
            ->callTableAction('liberar_orden', $order, data: ['motivo' => 'El autorizador está de vacaciones.'])
            ->assertHasNoTableActionErrors();

        $order->refresh();

        $this->assertSame('autorizada para proveedor', $order->status);
        $this->assertNotNull($order->final_delivery_date);

        $history = $order->status()->history()->latest('id')->first();

        $this->assertSame($previous, $history->from);
        $this->assertSame('El autorizador está de vacaciones.', $history->getCustomProperty('respuesta'));
        $this->assertTrue($history->getCustomProperty('liberado_por_administrador'));
        $this->assertSame($admin->id, $history->getCustomProperty('admin_id'));

        Mail::assertSent(Notification::class, fn (Notification $mail) => $mail->hasTo($order->purchaser->email));
    }

    public function test_el_super_admin_libera_una_orden_en_borrador(): void
    {
        $this->actingAsRole('super_admin');

        $order = PurchaseOrder::query()
            ->where('status', 'borrador')
            ->whereHas('purchaser', fn ($query) => $query->where('active', 1)->whereNotNull('email'))
            ->whereHas('requisition.approvalChain')
            ->latest('id')
            ->first();

        if (! $order) {
            $this->markTestSkipped('No hay órdenes en borrador con comprador activo para probar.');
        }

        session(['company_id' => $order->company_id]);

        Livewire::test(ManagePR::class)
            ->set('activeTab', 'all')
            ->assertTableActionVisible('liberar_orden', $order)
            ->callTableAction('liberar_orden', $order, data: ['motivo' => 'Compra urgente autorizada por Dirección.'])
            ->assertHasNoTableActionErrors();

        $order->refresh();

        $this->assertSame('autorizada para proveedor', $order->status);
        $this->assertSame('borrador', $order->status()->history()->latest('id')->first()->from);
    }

    public function test_el_motivo_es_obligatorio(): void
    {
        $this->actingAsRole('super_admin');
        $order = $this->orderInReview();
        $previous = $order->status;

        Livewire::test(ManagePR::class)
            ->set('activeTab', 'all')
            ->callTableAction('liberar_orden', $order, data: ['motivo' => ''])
            ->assertHasTableActionErrors(['motivo' => 'required']);

        $this->assertSame($previous, $order->fresh()->status);

        Mail::assertNothingSent();
    }

    public function test_no_se_ofrece_al_gerente_de_compras(): void
    {
        $this->actingAsRole('gerente_compras');
        $order = $this->orderInReview();

        Livewire::test(ManagePR::class)
            ->set('activeTab', 'all')
            ->assertTableActionHidden('liberar_orden', $order);
    }

    public function test_no_se_ofrece_para_una_orden_que_ya_salio_al_proveedor(): void
    {
        $this->actingAsRole('super_admin');

        $order = PurchaseOrder::where('status', 'autorizada para proveedor')->latest('id')->first();

        $this->assertNotNull($order, 'No hay órdenes autorizadas para probar.');

        session(['company_id' => $order->company_id]);

        Livewire::test(ManagePR::class)
            ->set('activeTab', 'all')
            ->assertTableActionHidden('liberar_orden', $order);
    }

    public function test_solo_una_orden_en_borrador_o_en_revision_se_puede_liberar(): void
    {
        foreach (['borrador', ...PurchaseOrder::REVIEW_STATUSES] as $status) {
            $this->assertTrue($this->orderIn($status)->canBeReleasedByAdmin(), "Debería poder liberarse en «{$status}».");
        }

        $notInReview = ['devuelto por gerente de compras', 'reabierta para edición', 'autorizada para proveedor', 'cancelado por administrador'];

        foreach ($notInReview as $status) {
            $this->assertFalse($this->orderIn($status)->canBeReleasedByAdmin(), "No debería poder liberarse en «{$status}».");
        }
    }

    public function test_la_liberacion_no_aparece_como_respuesta_en_las_bandejas(): void
    {
        foreach (['revisión gerente de compras', 'aprobado por gerente de compras', 'aprobado por gerente solicitante', 'aprobado por DG nivel 1'] as $status) {
            $this->assertFalse(
                $this->orderIn($status)->status()->canBe('autorizada para proveedor'),
                "Desde «{$status}» el flujo normal no debe ofrecer autorizar para proveedor.",
            );
        }
    }
}
