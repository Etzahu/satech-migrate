<?php

namespace App\Filament\Purchases\Resources\RequestIncorporation\CatalogResource\Pages;

use App\Filament\Purchases\Resources\RequestIncorporation\CatalogResource;
use App\Mail\CatalogNotification;
use App\Models\User;
use App\Services\ProductSimilarity\SimilarProduct;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class CreateProduct extends CreateRecord
{
    protected static string $resource = CatalogResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        // Lo que el solicitante vio en el aviso de similares y confirmó, para
        // que Compras lo tenga a la vista al revisar.
        $similarProducts = CatalogResource::similarProducts($data['name'])
            ->map(fn (SimilarProduct $similar): array => [
                'id' => $similar->product->id,
                'score' => round($similar->score, 2),
            ])
            ->all();

        $data['acknowledged_similar_products'] = $similarProducts ?: null;
        $data['name'] = Str::of($data['name'])->squish()->lower();
        $data['code'] = 'Sin código asignado';
        $data['company_id'] = session()->get('company_id');
        $data['requester_id'] = auth()->user()->id;

        return $data;
    }

    protected function afterCreate(): void
    {
        //   enviar correo al usuario que da de alta
        $this->record->load('company', 'requester', 'unit');
        $usersPurchase = User::withRole('gerente_compras')->get();
        $usersAdmin = User::withRole('administrador_compras')->get();

        $recipients = [];
        foreach ($usersPurchase as $user) {
            $recipients[] = $user->email;
        }
        foreach ($usersAdmin as $user) {
            $recipients[] = $user->email;
        }
        Mail::to($recipients)
        // ->bcc('ahernandezm@gptservices.com')
            ->send(new CatalogNotification($this->record));
    }
}
