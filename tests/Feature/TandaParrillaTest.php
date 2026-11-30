<?php

use App\Models\Caja;
use App\Models\Categoria;
use App\Models\Insumo;
use App\Models\Producto;
use App\Models\Receta;
use App\Models\Tanda;
use App\Models\Variante;
use App\Models\VentaInsumo;

beforeEach(function () {
    config(['separacion.fecha_corte' => '2000-01-01']);
});

/** Sanguche de "Chinchu" (250 g de receta + pan de $170) a $4.000. */
function escenarioTanda(): array
{
    $carne = Insumo::create([
        'nombre' => 'Chinchu test', 'unidad' => 'kg', 'costo_unitario' => 5000,
        'stock_actual' => 0, 'stock_minimo' => 0, 'descuenta_stock' => true, 'grupo_separacion' => 'chinchulin',
    ]);
    $pan = Insumo::create([
        'nombre' => 'Pan test', 'unidad' => 'unidad', 'costo_unitario' => 170,
        'stock_actual' => 100, 'stock_minimo' => 0, 'descuenta_stock' => true, 'grupo_separacion' => 'pan_sanguche',
    ]);

    $categoria = Categoria::create(['nombre' => 'Parrilla test', 'negocio' => 'parrilla', 'orden' => 9]);
    $producto = Producto::create(['categoria_id' => $categoria->id, 'nombre' => 'Chinchu', 'activo' => true]);
    $sanguche = Variante::create(['producto_id' => $producto->id, 'nombre' => 'Sanguche', 'precio_venta' => 4000, 'costo_calculado' => 0, 'activo' => true]);

    Receta::create(['variante_id' => $sanguche->id, 'insumo_id' => $carne->id, 'cantidad' => 0.25]);
    Receta::create(['variante_id' => $sanguche->id, 'insumo_id' => $pan->id, 'cantidad' => 1]);
    $sanguche->recalcularCosto();

    $cajero = usuarioConRol('empleado');
    $admin = usuarioConRol('admin');

    Caja::create([
        'fecha_operativa' => Caja::fechaOperativaActual(),
        'estado' => 'abierta',
        'abierta_por' => $cajero->id,
        'abierta_at' => now(),
    ]);

    return compact('carne', 'pan', 'sanguche', 'cajero', 'admin');
}

function venderSanguches(array $ctx, int $cantidad): void
{
    test()->actingAs($ctx['cajero'])->postJson('/api/pos/venta', [
        'items' => [['variante_id' => $ctx['sanguche']->id, 'cantidad' => $cantidad]],
        'pagos' => [['metodo' => 'efectivo', 'monto' => 4000 * $cantidad]],
    ])->assertCreated();
}

it('cada sanguche aparta lo pagado dividido los sanguches esperados', function () {
    $ctx = escenarioTanda();

    test()->actingAs($ctx['admin'])->postJson('/api/tandas', [
        'insumo_id' => $ctx['carne']->id, 'cantidad' => 4, 'total' => 28000, 'porciones_estimadas' => 8,
    ])->assertCreated()->assertJsonPath('abiertas.0.aparta_por_porcion', 3500);

    expect((float) $ctx['carne']->fresh()->stock_actual)->toEqual(4.0)
        ->and((float) $ctx['sanguche']->fresh()->costo_calculado)->toEqual(3670.0);

    venderSanguches($ctx, 6);

    expect((float) VentaInsumo::where('insumo_id', $ctx['carne']->id)->sum('subtotal'))->toEqual(21000.0);

    $dia = test()->actingAs($ctx['cajero'])->getJson('/api/separacion/dia')->assertOk()->json();

    expect($dia['tandas_abiertas'][0])
        ->porciones_vendidas->toBe(6)
        ->apartado->toEqual(21000)
        ->falta->toEqual(7000);
});

it('al terminarse suma lo que falta al sobre y aprende el rendimiento', function () {
    $ctx = escenarioTanda();

    test()->actingAs($ctx['admin'])->postJson('/api/tandas', [
        'insumo_id' => $ctx['carne']->id, 'cantidad' => 4, 'total' => 28000, 'porciones_estimadas' => 8,
    ])->assertCreated();

    venderSanguches($ctx, 6);

    $tanda = Tanda::firstOrFail();
    test()->actingAs($ctx['cajero'])->postJson("/api/tandas/{$tanda->id}/cerrar")->assertOk();

    $lineas = collect(test()->actingAs($ctx['cajero'])->getJson('/api/separacion/dia')->json('lineas'));
    $chinchu = $lineas->firstWhere('grupo', 'chinchulin');

    // 21.000 apartados por las ventas + 7.000 de ajuste = lo que se pagó.
    expect($chinchu['monto'])->toEqual(28000)
        ->and(collect($chinchu['insumos'])->firstWhere('ajuste', true)['monto'])->toEqual(7000);

    $historial = test()->actingAs($ctx['admin'])->getJson('/api/negocio/parrilla')->assertOk()->json('tandas.historial.0');

    // 6 sanguches × $4.000 − $28.000 de carne − 6 panes de $170.
    expect($historial)
        ->ganancia->toEqual(-5020)
        ->rendimiento->toEqual(1.5);

    $opcion = collect(test()->actingAs($ctx['admin'])->getJson('/api/tandas')->json('opciones'))->firstWhere('id', $ctx['carne']->id);
    expect($opcion['rendimiento'])->toEqual(1.5);
});

it('el cajero no puede cargar compras', function () {
    $ctx = escenarioTanda();

    test()->actingAs($ctx['cajero'])->postJson('/api/tandas', [
        'insumo_id' => $ctx['carne']->id, 'cantidad' => 4, 'total' => 28000, 'porciones_estimadas' => 8,
    ])->assertForbidden();
});

it('muestra las cuentas de un solo negocio', function () {
    $ctx = escenarioTanda();
    venderSanguches($ctx, 2);

    test()->actingAs($ctx['admin'])->getJson('/api/negocio/parrilla')
        ->assertOk()
        ->assertJsonPath('totales.ventas', 8000)
        ->assertJsonPath('totales.unidades', 2)
        ->assertJsonPath('productos.0.cantidad', 2);

    test()->actingAs($ctx['admin'])->getJson('/api/negocio/burger')
        ->assertOk()
        ->assertJsonPath('totales.jornadas', 0)
        ->assertJsonPath('tandas', null);
});

it('el cajero elimina pedidos de la caja abierta y salen del sobre, pero no de una caja cerrada', function () {
    $ctx = escenarioTanda();

    test()->actingAs($ctx['admin'])->postJson('/api/tandas', [
        'insumo_id' => $ctx['carne']->id, 'cantidad' => 4, 'total' => 28000, 'porciones_estimadas' => 8,
    ])->assertCreated();

    venderSanguches($ctx, 2);
    $venta = \App\Models\Venta::latest('id')->first();

    test()->actingAs($ctx['cajero'])->deleteJson("/api/caja/ventas/{$venta->id}")->assertOk();

    expect($venta->fresh()->estado)->toBe('anulado')
        ->and((float) VentaInsumo::where('insumo_id', $ctx['carne']->id)->sum('subtotal'))->toEqual(0.0);

    venderSanguches($ctx, 1);
    $otra = \App\Models\Venta::latest('id')->first();
    Caja::query()->update(['estado' => 'cerrada']);

    test()->actingAs($ctx['cajero'])->deleteJson("/api/caja/ventas/{$otra->id}")->assertForbidden();
    test()->actingAs($ctx['admin'])->deleteJson("/api/caja/ventas/{$otra->id}")->assertOk();
});

it('reabrir una compra terminada por error recupera lo vendido después y saca el ajuste', function () {
    $ctx = escenarioTanda();

    test()->actingAs($ctx['admin'])->postJson('/api/tandas', [
        'insumo_id' => $ctx['carne']->id, 'cantidad' => 4, 'total' => 28000, 'porciones_estimadas' => 8,
    ])->assertCreated();

    venderSanguches($ctx, 2);
    $tanda = Tanda::firstOrFail();
    test()->actingAs($ctx['cajero'])->postJson("/api/tandas/{$tanda->id}/cerrar")->assertOk();

    // Se siguió vendiendo con la compra cerrada: esas ventas quedan sin tanda.
    $this->travel(1)->minutes();
    venderSanguches($ctx, 3);
    expect(VentaInsumo::where('insumo_id', $ctx['carne']->id)->whereNull('tanda_id')->count())->toBe(1);

    test()->actingAs($ctx['admin'])->postJson("/api/tandas/{$tanda->id}/reabrir")->assertOk();

    $dia = test()->actingAs($ctx['cajero'])->getJson('/api/separacion/dia')->json();

    expect($dia['tandas_abiertas'][0])
        ->porciones_vendidas->toBe(5)
        ->apartado->toEqual(17500);

    // Sin ajuste en el sobre: solo lo apartado por los 5 sanguches.
    $chinchu = collect($dia['lineas'])->firstWhere('grupo', 'chinchulin');
    expect($chinchu['monto'])->toEqual(17500)
        // Los pedidos vuelven al costo estimado (3.500 de carne + 170 de pan).
        ->and((float) \App\Models\DetalleVenta::first()->costo_snapshot)->toEqual(3670.0);
});

it('al terminarse pasa los pedidos al costo real y corrige la ganancia de la caja cerrada', function () {
    $ctx = escenarioTanda();

    test()->actingAs($ctx['admin'])->postJson('/api/tandas', [
        'insumo_id' => $ctx['carne']->id, 'cantidad' => 4, 'total' => 28000, 'porciones_estimadas' => 8,
    ])->assertCreated();

    venderSanguches($ctx, 6);

    // Estimado: 28.000 ÷ 8 = 3.500 de carne + 170 de pan.
    expect((float) \App\Models\DetalleVenta::first()->costo_snapshot)->toEqual(3670.0);

    test()->actingAs($ctx['cajero'])->postJson('/api/caja/cerrar')->assertOk();
    $caja = Caja::firstOrFail();
    expect((float) $caja->fresh()->costo_insumos)->toEqual(22020.0);

    test()->actingAs($ctx['cajero'])->postJson('/api/tandas/'.Tanda::firstOrFail()->id.'/cerrar')->assertOk();

    // Real: 28.000 ÷ 6 vendidos = 4.666,67 + 170 de pan.
    expect((float) \App\Models\DetalleVenta::first()->costo_snapshot)->toEqual(4836.67)
        ->and(round((float) $caja->fresh()->costo_insumos))->toEqual(29020.0);

    // El sobre no cambia: 21.000 apartados + 7.000 de ajuste.
    expect((float) VentaInsumo::where('insumo_id', $ctx['carne']->id)->sum('subtotal'))->toEqual(21000.0);
});

it('con dos compras, al llegar a los sanguches estimados sigue vendiendo de la siguiente', function () {
    $ctx = escenarioTanda();

    test()->actingAs($ctx['admin'])->postJson('/api/tandas', [
        'insumo_id' => $ctx['carne']->id, 'cantidad' => 1, 'total' => 8000, 'porciones_estimadas' => 4,
    ])->assertCreated();
    $this->travel(1)->minutes();
    test()->actingAs($ctx['admin'])->postJson('/api/tandas', [
        'insumo_id' => $ctx['carne']->id, 'cantidad' => 1, 'total' => 12000, 'porciones_estimadas' => 4,
    ])->assertCreated();

    [$primera, $segunda] = Tanda::orderBy('id')->get();

    venderSanguches($ctx, 3);
    venderSanguches($ctx, 1); // llena la primera
    venderSanguches($ctx, 2); // ya va a la segunda

    expect((float) VentaInsumo::where('tanda_id', $primera->id)->sum('cantidad'))->toEqual(1.0)
        ->and((float) VentaInsumo::where('tanda_id', $segunda->id)->sum('cantidad'))->toEqual(0.5)
        ->and((float) VentaInsumo::where('tanda_id', $segunda->id)->sum('subtotal'))->toEqual(6000.0);
});

it('al cargar la segunda compra pasa a ella lo vendido de más en la primera', function () {
    $ctx = escenarioTanda();

    test()->actingAs($ctx['admin'])->postJson('/api/tandas', [
        'insumo_id' => $ctx['carne']->id, 'cantidad' => 1, 'total' => 8000, 'porciones_estimadas' => 4,
    ])->assertCreated();

    venderSanguches($ctx, 4);
    venderSanguches($ctx, 2); // de más: la primera ya llegó a lo estimado

    $this->travel(1)->minutes();
    test()->actingAs($ctx['admin'])->postJson('/api/tandas', [
        'insumo_id' => $ctx['carne']->id, 'cantidad' => 1, 'total' => 12000, 'porciones_estimadas' => 4,
    ])->assertCreated();

    $segunda = Tanda::orderByDesc('id')->first();

    expect((float) VentaInsumo::where('tanda_id', $segunda->id)->sum('cantidad'))->toEqual(0.5);
});

it('rehacer la separación borra lo separado y reabre la carne marcada "se terminó"', function () {
    $ctx = escenarioTanda();

    test()->actingAs($ctx['admin'])->postJson('/api/tandas', [
        'insumo_id' => $ctx['carne']->id, 'cantidad' => 1, 'total' => 8000, 'porciones_estimadas' => 4,
    ])->assertCreated();
    venderSanguches($ctx, 2);

    $tanda = Tanda::first();
    test()->actingAs($ctx['cajero'])->postJson("/api/tandas/{$tanda->id}/cerrar")->assertOk();

    $dia = test()->actingAs($ctx['cajero'])->getJson('/api/separacion/dia')->assertOk()->json();
    expect($dia['tandas_terminadas'])->toHaveCount(1);

    test()->actingAs($ctx['cajero'])->postJson("/api/separacion/caja/{$dia['caja']['id']}/confirmar", [
        'lineas' => collect($dia['lineas'])->map(fn ($l) => ['negocio' => $l['negocio'] ?? null, 'grupo' => $l['grupo'] ?? null, 'label' => $l['label'], 'monto' => $l['monto']])->all(),
    ])->assertCreated();

    test()->actingAs($ctx['cajero'])->deleteJson("/api/separacion/caja/{$dia['caja']['id']}")
        ->assertOk()
        ->assertJsonPath('separacion', null)
        ->assertJsonCount(1, 'tandas_abiertas');

    expect($tanda->fresh()->abierta)->toBeTrue();
});

it('deshace un "se terminó" tocado por error antes de confirmar la separación', function () {
    $ctx = escenarioTanda();

    test()->actingAs($ctx['admin'])->postJson('/api/tandas', [
        'insumo_id' => $ctx['carne']->id, 'cantidad' => 1, 'total' => 8000, 'porciones_estimadas' => 4,
    ])->assertCreated();
    venderSanguches($ctx, 2);

    $tanda = Tanda::first();
    test()->actingAs($ctx['cajero'])->postJson("/api/tandas/{$tanda->id}/cerrar")->assertOk();

    $cajaId = Caja::first()->id;
    test()->actingAs($ctx['cajero'])->postJson("/api/separacion/caja/{$cajaId}/tandas/{$tanda->id}/reabrir")
        ->assertOk()
        ->assertJsonCount(0, 'tandas_terminadas')
        ->assertJsonCount(1, 'tandas_abiertas');
});

it('una compra terminada sin ventas carga su costo en los pedidos de la anterior', function (bool $primeroLaVacia) {
    $ctx = escenarioTanda();

    test()->actingAs($ctx['admin'])->postJson('/api/tandas', [
        'insumo_id' => $ctx['carne']->id, 'cantidad' => 1, 'total' => 8000, 'porciones_estimadas' => 4,
    ])->assertCreated();
    venderSanguches($ctx, 4);

    $this->travel(1)->minutes();
    test()->actingAs($ctx['admin'])->postJson('/api/tandas', [
        'insumo_id' => $ctx['carne']->id, 'cantidad' => 1, 'total' => 12000, 'porciones_estimadas' => 4,
    ])->assertCreated();

    [$primera, $segunda] = Tanda::orderBy('id')->get();
    $orden = $primeroLaVacia ? [$segunda, $primera] : [$primera, $segunda];

    foreach ($orden as $t) {
        test()->actingAs($ctx['admin'])->postJson("/api/tandas/{$t->id}/cerrar")->assertOk();
    }

    // 1 kg vendido que costó $8.000 + $12.000: 0,25 kg × $20.000 + pan $170.
    $costos = App\Models\DetalleVenta::pluck('costo_snapshot')->map(fn ($c) => (float) $c)->unique()->values()->all();
    expect($costos)->toEqual([5170.0]);

    // Si la vacía se reabre, la anterior vuelve a su costo.
    test()->actingAs($ctx['admin'])->postJson("/api/tandas/{$segunda->id}/reabrir")->assertOk();
    expect((float) App\Models\DetalleVenta::first()->costo_snapshot)->toEqual(2170.0);
})->with([false, true]);
