<?php

namespace Tests\Feature;

use App\Models\ManagementInformedRule;
use App\Models\PurchaseRequisition;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Quién puede abrir una requisición, y que revisarlo fila por fila en una tabla
 * no dispare consultas: la de Asignaciones llegó a pasar los 30 segundos.
 *
 * Corre contra la base real dentro de una transacción.
 */
class PurchaseRequisitionViewPolicyTest extends TestCase
{
    use DatabaseTransactions;

    private function userWithRole(?string $role, string $alias): User
    {
        $user = User::forceCreate([
            'name' => "Prueba {$alias}",
            'email' => "prueba.ver.requisicion.{$alias}@gptservices.com",
            'puesto' => 'Prueba',
            'active' => true,
        ]);

        if ($role) {
            $user->assignRole($role);
        }

        return $user;
    }

    /**
     * Requisiciones con cadena y solicitante con gerencia, como las lista la
     * tabla de Asignaciones.
     *
     * @return Collection<int, PurchaseRequisition>
     */
    private function requisitions(int $limit): Collection
    {
        $requisitions = PurchaseRequisition::query()
            ->whereHas('approvalChain.requester', fn ($query) => $query->whereNotNull('management_id'))
            ->with('approvalChain.requester')
            ->latest('id')
            ->take($limit)
            ->get();

        $this->assertNotEmpty($requisitions, 'No hay requisiciones con cadena para probar.');

        return $requisitions;
    }

    public function test_el_personal_de_compras_ve_cualquier_requisicion(): void
    {
        $manager = $this->userWithRole('gerente_compras', 'gerente');

        $this->assertTrue($manager->can('view', $this->requisitions(1)->first()));
    }

    public function test_un_solicitante_ajeno_a_la_cadena_no_la_ve(): void
    {
        $requester = $this->userWithRole('solicita_requisicion_compra', 'ajeno');

        $this->assertFalse($requester->can('view', $this->requisitions(1)->first()));
    }

    public function test_quien_firma_en_la_cadena_la_ve(): void
    {
        $reviewer = $this->userWithRole('solicita_requisicion_compra', 'revisor');
        $requisition = $this->requisitions(1)->first();
        $requisition->approvalChain->reviewer_id = $reviewer->id;

        $this->assertTrue($reviewer->can('view', $requisition));
    }

    public function test_el_comprador_asignado_la_ve(): void
    {
        $purchaser = $this->userWithRole('solicita_requisicion_compra', 'comprador.asignado');
        $requisition = $this->requisitions(1)->first();
        $requisition->assign_user_id = $purchaser->id;

        $this->assertTrue($purchaser->can('view', $requisition));
    }

    public function test_un_rol_de_compras_sin_el_permiso_no_la_ve(): void
    {
        $releaser = $this->userWithRole('libera_orden_compra', 'libera');

        $this->assertFalse($releaser->can('view', $this->requisitions(1)->first()));
    }

    public function test_el_informativo_la_ve_sin_permiso_ni_cadena(): void
    {
        $informed = $this->userWithRole(null, 'informativo');
        $requisition = $this->requisitions(1)->first();

        $this->assertFalse($informed->can('view', $requisition));

        ManagementInformedRule::create([
            'management_id' => $requisition->approvalChain->requester->management_id,
            'category' => null,
            'user_id' => $informed->id,
        ]);

        $this->assertTrue($informed->can('view', $requisition));
    }

    /**
     * La tabla evalúa la policy en cada fila: después de la primera, el
     * personal de compras no debe costar ni una consulta más.
     */
    public function test_revisar_muchas_filas_no_consulta_la_base(): void
    {
        $manager = $this->userWithRole('gerente_compras', 'gerente.filas');
        $requisitions = $this->requisitions(50);

        $this->assertTrue($manager->can('view', $requisitions->first()));

        DB::flushQueryLog();
        DB::enableQueryLog();

        foreach ($requisitions as $requisition) {
            $this->assertTrue($manager->can('view', $requisition));
        }

        $this->assertSame([], DB::getQueryLog());
    }
}
