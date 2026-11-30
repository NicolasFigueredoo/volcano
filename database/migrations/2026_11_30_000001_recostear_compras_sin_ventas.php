<?php

use App\Models\Tanda;
use App\Services\TandaService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Compras de parrilla terminadas sin ventas (su carne se vendió con la
     * compra anterior): su costo pasa a los pedidos de la anterior, así la
     * ganancia de esas cajas lo descuenta.
     */
    public function up(): void
    {
        Tanda::cerradas()
            ->where('cantidad_vendida', '>', 0)
            ->get()
            ->filter(fn (Tanda $t) => TandaService::absorbidas($t)->isNotEmpty())
            ->each(fn (Tanda $t) => TandaService::recostear($t));
    }

    public function down(): void
    {
        //
    }
};
