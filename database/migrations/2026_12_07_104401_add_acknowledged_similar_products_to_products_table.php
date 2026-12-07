<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Productos parecidos que el solicitante vio al capturar la solicitud y con
     * los que decidió continuar, para que Compras lo sepa al revisarla.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->json('acknowledged_similar_products')->nullable()->after('registered_user_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('acknowledged_similar_products');
        });
    }
};
