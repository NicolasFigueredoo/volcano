<?php

use App\Models\Caja;
use App\Models\Categoria;
use App\Models\Producto;
use App\Models\Variante;
use App\Models\Venta;

function ventaEnEfectivo(): Venta
{
    $categoria = Categoria::create(['nombre' => 'Parrilla']);
    $producto = Producto::create(['categoria_id' => $categoria->id, 'nombre' => 'Choripán']);
    $variante = Variante::create([
        'producto_id' => $producto->id,
        'nombre' => 'Común',
        'precio_venta' => 3500,
        'costo_calculado' => 1000,
        'activo' => true,
    ]);

    $cajero = usuarioConRol('empleado');
    test()->actingAs($cajero)->postJson('/api/caja/abrir', [])->assertSuccessful();
    test()->actingAs($cajero)->postJson('/api/pos/venta', [
        'items' => [['variante_id' => $variante->id, 'cantidad' => 2]],
        'pagos' => [['metodo' => 'efectivo', 'monto' => 7000]],
    ])->assertCreated();

    return Venta::with('detalles')->first();
}

it('el admin cambia un pedido de efectivo a transferencia', function () {
    $venta = ventaEnEfectivo();

    test()->actingAs(usuarioConRol('admin'))->putJson("/api/caja/ventas/{$venta->id}", [
        'items' => [['variante_id' => $venta->detalles->first()->variante_id, 'cantidad' => 2]],
        'pagos' => [
            ['metodo' => 'efectivo', 'monto' => 0],
            ['metodo' => 'transferencia', 'monto' => 7000],
        ],
    ])->assertOk();

    $venta->refresh()->load('pagos');
    $caja = Caja::first();

    expect($venta->pagos)->toHaveCount(1)
        ->and($venta->pagos->first()->metodo)->toBe('transferencia')
        ->and($venta->metodo_pago)->toBe('transferencia')
        ->and((float) $caja->total_efectivo)->toBe(0.0)
        ->and((float) $caja->total_transferencia)->toBe(7000.0);
});

it('si no se mandan pagos, se mantienen los que tenía', function () {
    $venta = ventaEnEfectivo();

    test()->actingAs(usuarioConRol('admin'))->putJson("/api/caja/ventas/{$venta->id}", [
        'items' => [['variante_id' => $venta->detalles->first()->variante_id, 'cantidad' => 2]],
    ])->assertOk();

    $venta->refresh()->load('pagos');

    expect($venta->pagos)->toHaveCount(1)
        ->and($venta->pagos->first()->metodo)->toBe('efectivo');
});
