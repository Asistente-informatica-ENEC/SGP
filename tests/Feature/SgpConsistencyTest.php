<?php

use App\Imports\AssetImport;
use App\Models\Asset;
use App\Models\Assignment;
use App\Models\CivilServant;
use App\Models\PendingDischarge;
use App\Models\ResponsabilityCard;
use App\Models\User;
use App\Orchid\Screens\Report\ReportBuilderScreen;
use App\Services\FixedAssetsManager;
use App\Services\PendingDischargeService;
use App\Services\ResponsabilityCardService;
use Database\Seeders\RolesSeeder;
use Orchid\Platform\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

uses(RefreshDatabase::class);

// ── Ayudantes ────────────────────────────────────────────────────────────────

function sgpUser(array $permissions): User
{
    $granted = ['platform.index' => true];
    foreach ($permissions as $permission) {
        $granted[$permission] = true;
    }

    return User::factory()->create([
        'permissions' => $granted,
        'must_change_password' => false,
    ]);
}

function sgpServant(string $name = 'Funcionario'): CivilServant
{
    return CivilServant::create(['name' => $name, 'sede' => 'Central', 'unit' => 'Unidad']);
}

function sgpAsset(string $sicoin, string $state = 'DISPONIBLE', string $category = 'EQUIPO DE COMPUTO'): Asset
{
    return Asset::create([
        'sicoin' => $sicoin,
        'description' => "Bien {$sicoin}",
        'value' => 100,
        'state' => $state,
        'category' => $category,
        'date' => now(),
    ]);
}

/** Crea una tarjeta con movimientos, igual que lo hacen los flujos de la app. */
function sgpCard(CivilServant $servant, string $type, string $code, array $assets): ResponsabilityCard
{
    $card = ResponsabilityCard::create([
        'civil_servant_id' => $servant->id,
        'assign_name' => $servant->name,
        'assignment_code' => $code,
        'type' => $type,
        'assign_date' => now(),
    ]);

    foreach ($assets as $asset) {
        Assignment::create(['responsability_card_id' => $card->id, 'asset_id' => $asset->id, 'date' => now()]);
        $asset->update(['state' => ResponsabilityCardService::STATE_BY_TYPE[$type]]);
    }

    return $card;
}

/** Usuario con uno de los roles de activos fijos (los roles se crean con RolesSeeder). */
function sgpRoleUser(string $role, ?CivilServant $servant = null): User
{
    if (!Role::where('slug', $role)->exists()) {
        (new RolesSeeder())->run();
    }

    $user = User::factory()->create(['must_change_password' => false, 'permissions' => []]);
    $user->addRole(Role::where('slug', $role)->first());

    if ($servant) {
        $user->forceFill(['civil_servant_id' => $servant->id])->save();
    }

    return $user->refresh();
}

/** Encargado de activos fijos vigente, con su funcionario vinculado. */
function sgpManager(string $name = 'Encargada Vigente'): User
{
    $user = sgpRoleUser(FixedAssetsManager::ROLE_MANAGER, sgpServant($name));
    app(FixedAssetsManager::class)->designate($user);

    return $user->refresh();
}

/** Genera desde la bandeja las tarjetas de todos (o algunos) descargos pendientes. */
function sgpIssue($test, User $user, ?string $firstDischarge, ?string $firstBadCondition = null, ?array $pendingIds = null)
{
    return $test->actingAs($user)->post('/admin/pending_discharges/issue', [
        'pending_ids' => $pendingIds ?? PendingDischarge::pluck('id')->all(),
        'first_discharge_code' => $firstDischarge,
        'first_bad_condition_code' => $firstBadCondition,
    ]);
}

function callPrivate(object $object, string $method, array $args = []): mixed
{
    $reflection = new ReflectionMethod($object, $method);

    return $reflection->invoke($object, ...$args);
}

// ── 1. Permisos ──────────────────────────────────────────────────────────────

it('bloquea por URL los módulos para los que el usuario no tiene permiso', function () {
    $user = sgpUser(['sgp.profile.view']);

    foreach (['/admin/assets', '/admin/civil_servants', '/admin/positions', '/admin/responsability_cards', '/admin/reports', '/admin/bad_condition_cards'] as $url) {
        $this->actingAs($user)->get($url)->assertForbidden();
    }
});

it('permite entrar a los módulos con el permiso correspondiente', function () {
    $user = sgpUser(['sgp.assets.view', 'sgp.reports.view']);

    $this->actingAs($user)->get('/admin/assets')->assertOk();
    $this->actingAs($user)->get('/admin/reports')->assertOk();
    $this->actingAs($user)->get('/admin/bad_condition_cards')->assertForbidden();
});

it('preparar un descargo no genera tarjetas ni cambia el estado, y no se prepara dos veces', function () {
    $servant = sgpServant();
    $asset = sgpAsset('A-1');
    sgpCard($servant, 'asignacion', '1', [$asset]);

    $user = sgpUser(['sgp.assets.view', 'sgp.civil_servants.view']);

    $this->actingAs($user)
        ->post('/admin/assets/batchDischargeBadCondition', [
            'selected_asset_ids_bad_condition' => [$asset->id],
            'observations_bad_condition' => [$asset->id => 'Dañado'],
        ])
        ->assertRedirect();

    $this->actingAs($user)
        ->post("/admin/civil_servants/{$servant->id}/kardex/dischargeAsset", [
            'discharge_asset_id' => $asset->id,
            'observation' => 'Devolución',
        ])
        ->assertSessionHasErrors('observation');

    $pending = PendingDischarge::sole();

    expect($asset->fresh()->state)->toBe('ASIGNADO')
        ->and(ResponsabilityCard::count())->toBe(1)
        ->and($pending->type)->toBe('mal_estado')
        ->and($pending->civil_servant_id)->toBe($servant->id)
        ->and($pending->requested_by)->toBe($user->id);

    // Sin el permiso del encargado no se ve la bandeja ni se generan tarjetas
    $this->actingAs($user)->get('/admin/pending_discharges')->assertForbidden();
    sgpIssue($this, $user, '2', '1')->assertForbidden();
});

it('no deja descargar desde el panel una tarjeta de mal estado sin permiso', function () {
    $card = sgpCard(sgpServant(), 'mal_estado', '1', [sgpAsset('A-1')]);

    $this->actingAs(sgpUser(['sgp.responsability_cards.view']))
        ->post('/admin/main/exportPdf', ['card' => $card->id])
        ->assertForbidden();
});

// ── 2. Estado de los bienes ──────────────────────────────────────────────────

it('al eliminar una tarjeta antigua no libera un bien que ya tiene otro funcionario', function () {
    $asset = sgpAsset('A-1');
    $old = sgpCard(sgpServant('Ana'), 'asignacion', '10', [$asset]);
    sgpCard(sgpServant('Ana'), 'descargo', '11', [$asset]);
    sgpCard(sgpServant('Beto'), 'asignacion', '15', [$asset]);

    app(ResponsabilityCardService::class)->delete($old);

    expect($asset->fresh()->state)->toBe('ASIGNADO');
});

it('al eliminar la tarjeta vigente el bien vuelve al estado de su movimiento anterior', function () {
    $ana = sgpServant('Ana');
    $asset = sgpAsset('A-1');
    sgpCard($ana, 'asignacion', '10', [$asset]);
    $discharge = sgpCard($ana, 'descargo', '11', [$asset]);
    $current = sgpCard(sgpServant('Beto'), 'asignacion', '15', [$asset]);

    $service = app(ResponsabilityCardService::class);

    $service->delete($current);
    expect($asset->fresh()->state)->toBe('DISPONIBLE');

    $service->delete($discharge);
    expect($asset->fresh()->state)->toBe('ASIGNADO');
});

it('no cambia bienes dados de baja al eliminar su tarjeta', function () {
    $asset = sgpAsset('A-1');
    $card = sgpCard(sgpServant(), 'asignacion', '10', [$asset]);
    $asset->update(['state' => 'DE BAJA']);

    app(ResponsabilityCardService::class)->delete($card);

    expect($asset->fresh()->state)->toBe('DE BAJA');
});

it('al editar una tarjeta antigua no reclama bienes que pasaron a otra', function () {
    $ana = sgpServant('Ana');
    $moved = sgpAsset('A-1');
    $kept = sgpAsset('A-2');
    $old = sgpCard($ana, 'asignacion', '10', [$moved, $kept]);
    sgpCard($ana, 'descargo', '11', [$moved]);
    $other = sgpCard(sgpServant('Beto'), 'asignacion', '12', [$moved]);

    app(ResponsabilityCardService::class)->save(
        $old,
        ['civil_servant_id' => $ana->id, 'assignment_code' => '10', 'assign_date' => now()->toDateString()],
        [$moved->id, $kept->id],
        [$kept->id => 'Revisado'],
        'asignacion'
    );

    expect($moved->fresh()->state)->toBe('ASIGNADO')
        ->and($moved->fresh()->latestAssignment->responsability_card_id)->toBe($other->id)
        ->and(Assignment::where('asset_id', $kept->id)->value('observation'))->toBe('Revisado');
});

it('al quitar un bien de su tarjeta vigente queda disponible', function () {
    $ana = sgpServant('Ana');
    $a = sgpAsset('A-1');
    $b = sgpAsset('A-2');
    $card = sgpCard($ana, 'asignacion', '10', [$a, $b]);

    app(ResponsabilityCardService::class)->save(
        $card,
        ['civil_servant_id' => $ana->id, 'assignment_code' => '10', 'assign_date' => now()->toDateString()],
        [$a->id],
        [],
        'asignacion'
    );

    expect($a->fresh()->state)->toBe('ASIGNADO')
        ->and($b->fresh()->state)->toBe('DISPONIBLE');
});

it('rechaza agregar a una tarjeta un bien que no está disponible', function () {
    $ana = sgpServant('Ana');
    $taken = sgpAsset('A-1');
    sgpCard(sgpServant('Beto'), 'asignacion', '5', [$taken]);

    app(ResponsabilityCardService::class)->save(
        new ResponsabilityCard(),
        ['civil_servant_id' => $ana->id, 'assignment_code' => '6', 'assign_date' => now()->toDateString()],
        [$taken->id],
        [],
        'asignacion'
    );
})->throws(ValidationException::class);

it('crea la tarjeta aunque no tenga bienes', function () {
    $ana = sgpServant('Ana');

    $codes = app(ResponsabilityCardService::class)->save(
        new ResponsabilityCard(),
        ['civil_servant_id' => $ana->id, 'assignment_code' => '7', 'assign_date' => now()->toDateString()],
        [],
        [],
        'asignacion'
    );

    expect($codes)->toBe(['7'])
        ->and(ResponsabilityCard::where('assignment_code', '7')->exists())->toBeTrue();
});

it('no elimina funcionarios con tarjetas ni bienes con historial', function () {
    $servant = sgpServant();
    $asset = sgpAsset('A-1');
    sgpCard($servant, 'asignacion', '1', [$asset]);

    $user = sgpUser(['sgp.civil_servants.view', 'sgp.assets.view']);

    $this->actingAs($user)->post("/admin/civil_servants/{$servant->id}/edit/remove");
    $this->actingAs($user)->post("/admin/assets/{$asset->id}/edit/remove");

    expect(CivilServant::find($servant->id))->not->toBeNull()
        ->and(Asset::find($asset->id))->not->toBeNull()
        ->and($asset->fresh()->state)->toBe('ASIGNADO');
});

it('no permite poner a mano un estado que solo dan las tarjetas', function () {
    $available = sgpAsset('A-1');
    $assigned = sgpAsset('A-2');
    sgpCard(sgpServant(), 'asignacion', '1', [$assigned]);

    $user = sgpUser(['sgp.assets.view', 'sgp.assets.write_off']);
    $payload = fn (Asset $a, string $state) => ['asset' => [
        'sicoin' => $a->sicoin, 'description' => $a->description, 'value' => 100,
        'state' => $state, 'category' => $a->category, 'date' => now()->format('Y-m-d'),
    ]];

    $this->actingAs($user)->post("/admin/assets/{$available->id}/edit/save", $payload($available, 'ASIGNADO'));
    $this->actingAs($user)->post("/admin/assets/{$assigned->id}/edit/save", $payload($assigned, 'DISPONIBLE'));
    $this->actingAs($user)->post("/admin/assets/{$assigned->id}/edit/save", $payload($assigned, 'SUSTRAÍDO'));

    expect($available->fresh()->state)->toBe('DISPONIBLE')
        ->and($assigned->fresh()->state)->toBe('SUSTRAÍDO');
});

it('solo permite descargar desde el kardex bienes asignados a ese funcionario', function () {
    $ana = sgpServant('Ana');
    $beto = sgpServant('Beto');
    $asset = sgpAsset('A-1');
    sgpCard($beto, 'asignacion', '1', [$asset]);

    $this->actingAs(sgpUser(['sgp.civil_servants.view']))
        ->post("/admin/civil_servants/{$ana->id}/kardex/dischargeAsset", [
            'discharge_asset_id' => $asset->id,
            'observation' => 'Devolución',
        ]);

    expect($asset->fresh()->state)->toBe('ASIGNADO')
        ->and(PendingDischarge::exists())->toBeFalse();
});

// ── 3. Importación de bienes ─────────────────────────────────────────────────

it('la importación no sobrescribe estados de tarjetas y omite filas inválidas', function () {
    $assigned = sgpAsset('100');
    sgpCard(sgpServant(), 'asignacion', '1', [$assigned]);
    $old = sgpAsset('200');
    $old->update(['date' => '2020-01-15', 'category' => 'DE COMUNICACIONES']);

    $csv = tempnam(sys_get_temp_dir(), 'sgp') . '.csv';
    file_put_contents($csv, implode("\n", [
        'sicoin,descripcion,libro,folio,valor,estado,categoria,fecha',
        '100,Bien asignado actualizado,L1,F1,500,DISPONIBLE,,',
        '200,Bien viejo,,,,,,',
        ',Sin sicoin,,,10,,,',
        '300,Nuevo asignado,,,10,ASIGNADO,,',
        '400,Nuevo sustraido,,,abc,SUSTRAIDO,,',
        '500,Nuevo ok,,,25.50,,DE OFICINA Y MUEBLES,03-12-2026',
    ]));

    $import = new AssetImport();
    Excel::import($import, $csv);

    expect($assigned->fresh()->state)->toBe('ASIGNADO')
        ->and($assigned->fresh()->description)->toBe('Bien asignado actualizado')
        ->and($old->fresh()->date->format('Y-m-d'))->toBe('2020-01-15')
        ->and($old->fresh()->category)->toBe('DE COMUNICACIONES')
        ->and(Asset::where('sicoin', '300')->exists())->toBeFalse()
        ->and(Asset::where('sicoin', '400')->exists())->toBeFalse()
        ->and(Asset::where('sicoin', '500')->first()->date->format('Y-m-d'))->toBe('2026-12-03')
        ->and($import->imported)->toBe(1)
        ->and($import->updated)->toBe(2)
        ->and($import->statesKept)->toBe(1)
        ->and($import->errors)->toHaveCount(3)
        ->and($import->errors[0])->toStartWith('Fila 4:');
});

// ── 4. PDF ───────────────────────────────────────────────────────────────────

it('genera PDF válidos en el constructor de reportes y en el panel', function () {
    $card = sgpCard(sgpServant(), 'asignacion', '1', [sgpAsset('A-1')]);
    $user = sgpUser(['sgp.reports.view', 'sgp.responsability_cards.view']);

    $report = $this->actingAs($user)->post('/admin/reports/exportBuilderPdf', [
        'data_source' => 'assets',
        'columns' => ['asset.sicoin', 'asset.description'],
    ]);
    $dashboard = $this->actingAs($user)->post('/admin/main/exportPdf', ['card' => $card->id]);

    $report->assertOk();
    $dashboard->assertOk();
    expect(substr($report->getContent(), 0, 5))->toBe('%PDF-')
        ->and(substr($dashboard->getContent(), 0, 5))->toBe('%PDF-');
});

// ── 5. Numeración ────────────────────────────────────────────────────────────

it('mal estado lleva su propia numeración y asignación/descargo comparten la suya', function () {
    $service = app(ResponsabilityCardService::class);
    $ana = sgpServant('Ana');
    sgpCard($ana, 'asignacion', '1', []);
    sgpCard($ana, 'descargo', '2', []);

    $badCodes = $service->save(
        new ResponsabilityCard(),
        ['civil_servant_id' => $ana->id, 'assignment_code' => '1', 'assign_date' => now()->toDateString()],
        [],
        [],
        'mal_estado'
    );

    expect($badCodes)->toBe(['1'])
        ->and($service->nextCode('mal_estado'))->toBe('2')
        ->and($service->nextCode('asignacion'))->toBe('3')
        ->and($service->nextCode('descargo'))->toBe('3');

    expect(fn () => $service->save(
        new ResponsabilityCard(),
        ['civil_servant_id' => $ana->id, 'assignment_code' => '2', 'assign_date' => now()->toDateString()],
        [],
        [],
        'asignacion'
    ))->toThrow(ValidationException::class);
});

// ── 6. Constructor de reportes ───────────────────────────────────────────────

it('el constructor de reportes aplica los filtros en todos los orígenes', function () {
    $ana = sgpServant('Ana');
    $beto = sgpServant('Beto');
    $pc = sgpAsset('PC', 'DISPONIBLE', 'EQUIPO DE COMPUTO');
    $desk = sgpAsset('ESC', 'DISPONIBLE', 'DE OFICINA Y MUEBLES');
    $anaCard = sgpCard($ana, 'asignacion', '1', [$pc]);
    sgpCard($beto, 'asignacion', '2', [$desk]);
    $anaCard->update(['assign_date' => '2026-01-10']);

    $screen = new ReportBuilderScreen();
    $filters = fn (array $f) => array_merge(['state' => '', 'category' => '', 'date_from' => '', 'date_to' => '', 'civil_servant_id' => ''], $f);

    $cards = callPrivate($screen, 'querySource', ['cards', $filters(['category' => 'EQUIPO DE COMPUTO'])]);
    $cardsByDate = callPrivate($screen, 'querySource', ['cards', $filters(['date_to' => '2026-02-01'])]);
    $servants = callPrivate($screen, 'querySource', ['civil_servants', $filters(['category' => 'DE OFICINA Y MUEBLES'])]);
    $movements = callPrivate($screen, 'querySource', ['movements', $filters(['category' => 'EQUIPO DE COMPUTO'])]);

    expect($cards->pluck('assignment_code')->all())->toBe(['1'])
        ->and($cardsByDate->pluck('assignment_code')->all())->toBe(['1'])
        ->and($servants->pluck('name')->all())->toBe(['Beto'])
        ->and($movements->pluck('asset_id')->all())->toBe([$pc->id]);
});

it('el reporte de movimientos distingue los de mal estado', function () {
    $asset = sgpAsset('A-1');
    sgpCard(sgpServant(), 'mal_estado', '1', [$asset]);

    $screen = new ReportBuilderScreen();
    $extractors = callPrivate($screen, 'getExtractors');
    $movement = Assignment::with('responsabilityCard')->first();

    expect($extractors['mov.type']($movement))->toBe('Mal Estado');
});

it('el kardex prepara y la bandeja genera las tarjetas con el número escrito a mano', function () {
    $ana = sgpServant('Ana');
    $toDischarge = sgpAsset('A-1');
    $toBadCondition = sgpAsset('A-2');
    sgpCard($ana, 'asignacion', '7', [$toDischarge, $toBadCondition]);

    $assistant = sgpRoleUser(FixedAssetsManager::ROLE_ASSISTANT);
    $manager = sgpManager();
    $encargado = $manager->civilServant;

    $this->actingAs($assistant)->post("/admin/civil_servants/{$ana->id}/kardex/dischargeAsset", [
        'discharge_asset_id' => $toDischarge->id,
        'observation' => 'Devolución',
    ])->assertRedirect();

    $this->actingAs($assistant)->post("/admin/civil_servants/{$ana->id}/kardex/dischargeAssetBadCondition", [
        'discharge_asset_id' => $toBadCondition->id,
        'observation' => 'Dañado',
    ])->assertRedirect();

    $this->actingAs($manager)->get('/admin/pending_discharges')->assertOk()->assertSee('Sugerido: 8')->assertSee('Sugerido: 1');

    sgpIssue($this, $manager, '8', '1')->assertSessionHasNoErrors();

    $discharge = ResponsabilityCard::where('type', 'descargo')->sole();
    $badCard = ResponsabilityCard::where('type', 'mal_estado')->sole();

    expect($toDischarge->fresh()->state)->toBe('DISPONIBLE')
        ->and($toBadCondition->fresh()->state)->toBe('EN MAL ESTADO')
        ->and($discharge->assignment_code)->toBe('8')
        ->and($discharge->assignments()->pluck('observation', 'asset_id')->all())->toBe([$toDischarge->id => 'Devolución', $toBadCondition->id => 'Dañado'])
        ->and($badCard->assignment_code)->toBe('1')
        ->and($badCard->civil_servant_id)->toBe($encargado->id)
        ->and($badCard->assignments()->pluck('asset_id')->all())->toBe([$toBadCondition->id])
        ->and(PendingDischarge::count())->toBe(0);
});

it('los números siguen consecutivos entre funcionarios y se validan antes de generar', function () {
    $manager = sgpManager();
    $ana = sgpServant('Ana');
    $beto = sgpServant('Beto');
    $a1 = sgpAsset('A-1');
    $b1 = sgpAsset('B-1');
    sgpCard($beto, 'asignacion', '11', [$b1]);
    sgpCard($ana, 'asignacion', '3', [$a1]);

    app(PendingDischargeService::class)->request([$a1->id, $b1->id], 'descargo', 'Devolución', $manager);

    // Falta el número
    sgpIssue($this, $manager, '')->assertSessionHasErrors('first_discharge_code');
    // El segundo número (11) ya existe: no se genera nada
    sgpIssue($this, $manager, '10')->assertSessionHasErrors('first_discharge_code');

    expect(ResponsabilityCard::where('type', 'descargo')->count())->toBe(0)
        ->and(PendingDischarge::count())->toBe(2)
        ->and($a1->fresh()->state)->toBe('ASIGNADO');

    sgpIssue($this, $manager, '20')->assertSessionHasNoErrors();

    $codes = ResponsabilityCard::where('type', 'descargo')->with('civilServant')->get()
        ->mapWithKeys(fn ($card) => [$card->civilServant->name => $card->assignment_code])->all();

    expect($codes)->toBe(['Ana' => '20', 'Beto' => '21']);
});

it('un bien con descargo pendiente queda bloqueado hasta generar o cancelar', function () {
    $manager = sgpManager();
    $ana = sgpServant('Ana');
    $asset = sgpAsset('A-1');
    $other = sgpAsset('A-2');
    $card = sgpCard($ana, 'asignacion', '1', [$asset, $other]);
    $cards = app(ResponsabilityCardService::class);

    app(PendingDischargeService::class)->request([$asset->id], 'descargo', 'Devolución', $manager);

    expect(fn () => $cards->delete($card))->toThrow(ValidationException::class)
        ->and(fn () => $cards->save($card, ['civil_servant_id' => $ana->id, 'assignment_code' => '1', 'assign_date' => now()], [$other->id], [], 'asignacion'))
        ->toThrow(ValidationException::class);

    $this->actingAs($manager)->post("/admin/assets/{$asset->id}/edit/save", ['asset' => [
        'sicoin' => 'A-1', 'description' => 'Bien A-1', 'value' => 100,
        'state' => 'DE BAJA', 'category' => $asset->category, 'date' => now()->format('Y-m-d'),
    ]])->assertSessionHasErrors('asset.state');

    expect(ResponsabilityCard::find($card->id))->not->toBeNull()
        ->and($asset->fresh()->state)->toBe('ASIGNADO');

    // Al cancelar, el bien vuelve a poder moverse
    $this->actingAs($manager)->post('/admin/pending_discharges/cancel', ['pending_ids' => PendingDischarge::pluck('id')->all()])
        ->assertRedirect();

    $cards->delete($card);

    expect(PendingDischarge::count())->toBe(0)
        ->and($asset->fresh()->state)->toBe('DISPONIBLE');
});

// ── Reparto en hojas ─────────────────────────────────────────────────────────

function sgpPdfPages(ResponsabilityCard $card): int
{
    $pdf = app(ResponsabilityCardService::class)->pdf($card);
    $pdf->render();

    return $pdf->getDomPDF()->getCanvas()->get_page_count();
}

function sgpLongAsset(string $sicoin, int $chars): Asset
{
    $asset = sgpAsset($sicoin);
    $asset->update(['description' => mb_substr(str_repeat('ESCRITORIO DE MADERA DE CEDRO CON TRES GAVETAS Y CHAPA ', 20), 0, $chars)]);

    return $asset;
}

it('llena cada hoja con todos los bienes que caben, sin pasar a una segunda página', function () {
    $service = app(ResponsabilityCardService::class);
    $lengths = [20, 300, 45, 160, 20, 20, 90, 20, 250, 20, 20, 60, 20, 20, 130, 20, 20, 20, 400, 20, 20, 75, 20, 20, 20, 20, 20, 20, 20, 20];
    $ids = [];
    foreach ($lengths as $i => $chars) {
        $ids[] = sgpLongAsset("M-{$i}", $chars)->id;
    }
    $observations = [$ids[3] => 'Pantalla rayada en la esquina inferior derecha'];

    $pages = $service->paginateAssets($ids, $observations);

    expect(array_merge(...$pages))->toBe($ids); // mismo orden, sin perder ni repetir bienes

    $fits = new ReflectionMethod($service, 'fitsOnOneSheet');
    $assets = Asset::whereIn('id', $ids)->get()->keyBy('id');
    $offset = 0;
    foreach ($pages as $page) {
        $offset += count($page);
        expect($fits->invoke($service, $page, $assets, $observations))->toBeTrue();
        if ($offset < count($ids)) {
            // Con el bien siguiente ya no cabría: la hoja va llena
            expect($fits->invoke($service, [...$page, $ids[$offset]], $assets, $observations))->toBeFalse();
        }
    }
});

it('caben 22 bienes de descripción corta por hoja', function () {
    $ids = [];
    foreach (range(1, 23) as $i) {
        $ids[] = sgpAsset("C-{$i}")->id;
    }

    $pages = app(ResponsabilityCardService::class)->paginateAssets($ids);

    expect(array_map('count', $pages))->toBe([22, 1]);
});

it('reparte en hojas los descargos en lote y cada constancia ocupa una página', function () {
    $ana = sgpServant('Ana');
    $assets = [];
    foreach (range(1, 14) as $i) {
        $assets[] = sgpLongAsset("D-{$i}", 160);
    }
    sgpCard($ana, 'asignacion', '40', $assets);

    $ids = array_map(fn ($a) => $a->id, $assets);
    $this->actingAs(sgpRoleUser(FixedAssetsManager::ROLE_ASSISTANT))
        ->post('/admin/assets/batchDischargeNormal', [
            'selected_asset_ids_normal' => $ids,
            'observations_normal' => array_fill_keys($ids, 'Devolución'),
        ])->assertRedirect();

    expect(ResponsabilityCard::where('type', 'descargo')->exists())->toBeFalse();

    sgpIssue($this, sgpManager(), '41')->assertSessionHasNoErrors();

    $discharges = ResponsabilityCard::where('type', 'descargo')->orderBy('id')->get();

    expect($discharges->count())->toBeGreaterThan(1)
        ->and($discharges->pluck('assignment_code')->all())->toBe(array_map('strval', range(41, 40 + $discharges->count())))
        ->and($discharges->sum(fn ($c) => $c->assignments()->count()))->toBe(14)
        ->and(Asset::whereIn('id', $ids)->where('state', 'DISPONIBLE')->count())->toBe(14);

    foreach ($discharges as $discharge) {
        expect(sgpPdfPages($discharge))->toBe(1);
    }
});

it('reparte en hojas el mal estado en lote para el funcionario y el encargado', function () {
    $ana = sgpServant('Ana');
    $assets = [];
    foreach (range(1, 14) as $i) {
        $assets[] = sgpLongAsset("E-{$i}", 160);
    }
    sgpCard($ana, 'asignacion', '40', $assets);

    $manager = sgpManager();

    $ids = array_map(fn ($a) => $a->id, $assets);
    $this->actingAs($manager)
        ->post('/admin/assets/batchDischargeBadCondition', [
            'selected_asset_ids_bad_condition' => $ids,
            'observations_bad_condition' => array_fill_keys($ids, 'Dañado'),
        ])->assertRedirect();

    sgpIssue($this, $manager, '41', '1')->assertSessionHasNoErrors();

    $discharges = ResponsabilityCard::where('type', 'descargo')->orderBy('id')->get();
    $badCards = ResponsabilityCard::where('type', 'mal_estado')->orderBy('id')->get();

    expect($discharges->count())->toBeGreaterThan(1)
        ->and($badCards->count())->toBe($discharges->count())
        ->and($badCards->pluck('assignment_code')->all())->toBe(array_map('strval', range(1, $badCards->count())))
        ->and(Asset::whereIn('id', $ids)->where('state', 'EN MAL ESTADO')->count())->toBe(14);

    foreach ($discharges->concat($badCards) as $card) {
        expect(sgpPdfPages($card))->toBe(1);
    }
});

it('al crear una tarjeta a mano con muchos bienes genera las hojas siguientes', function () {
    $ana = sgpServant('Ana');
    $ids = [];
    foreach (range(1, 30) as $i) {
        $ids[] = sgpAsset("F-{$i}")->id;
    }

    $codes = app(ResponsabilityCardService::class)->save(
        new ResponsabilityCard(),
        ['civil_servant_id' => $ana->id, 'assignment_code' => '50', 'assign_date' => now()->toDateString()],
        $ids,
        [],
        'asignacion'
    );

    expect($codes)->toBe(['50', '51']);

    foreach (ResponsabilityCard::all() as $card) {
        expect(sgpPdfPages($card))->toBe(1);
    }
});

it('sugiere el siguiente número sin rellenar el campo', function () {
    sgpCard(sgpServant(), 'asignacion', '8', []);
    sgpCard(sgpServant(), 'mal_estado', '3', []);

    $user = sgpUser(['sgp.responsability_cards.view', 'sgp.responsability_cards.create', 'sgp.bad_condition.view']);

    $normal = $this->actingAs($user)->get('/admin/responsability_cards/create')->assertOk()->getContent();
    $bad = $this->actingAs($user)->get('/admin/bad_condition_cards/create')->assertOk()->getContent();

    expect($normal)->toContain('placeholder="Sugerido: 9"')
        ->and($bad)->toContain('placeholder="Sugerido: 4"');

    preg_match('/<input[^>]*name="responsabilityCard\[assignment_code\]"[^>]*>/', $normal, $input);
    expect($input[0] ?? '')->not->toMatch('/value="[^"]+"/');
});

// ── Roles de activos fijos y encargado vigente ──────────────────────────────

it('crea los tres roles con el reparto de permisos acordado', function () {
    (new RolesSeeder())->run();
    (new RolesSeeder())->run(); // se puede ejecutar varias veces

    $permissions = fn (string $slug) => array_keys(array_filter(Role::where('slug', $slug)->first()->permissions));

    expect(Role::count())->toBe(3)
        ->and($permissions(FixedAssetsManager::ROLE_ASSISTANT))->not->toContain('sgp.bad_condition.view', 'sgp.assets.write_off', 'sgp.assets.delete', 'sgp.responsability_cards.delete', 'platform.systems.users')
        ->and($permissions(FixedAssetsManager::ROLE_ASSISTANT))->toContain('sgp.assets.view', 'sgp.responsability_cards.view', 'sgp.reports.view')
        ->and($permissions(FixedAssetsManager::ROLE_MANAGER))->toContain('sgp.bad_condition.view', 'sgp.assets.write_off', 'sgp.assets.delete', 'sgp.responsability_cards.delete')
        ->and($permissions(FixedAssetsManager::ROLE_MANAGER))->not->toContain('platform.systems.users', 'platform.systems.roles')
        ->and($permissions(FixedAssetsManager::ROLE_ADMIN))->toContain('platform.systems.users', 'sgp.bad_condition.view');
});

it('db:seed deja listos los roles de encargado y asistente sin crear usuarios', function () {
    $users = User::count();

    test()->artisan('db:seed')->assertSuccessful();

    expect(Role::whereIn('slug', [FixedAssetsManager::ROLE_MANAGER, FixedAssetsManager::ROLE_ASSISTANT])->pluck('name')->sort()->values()->all())
        ->toBe(['Asistente de Activos Fijos', 'Encargado de Activos Fijos'])
        ->and(User::count())->toBe($users)
        ->and(User::where('email', 'test@example.com')->exists())->toBeFalse();
});

it('el asistente prepara descargos pero no genera tarjetas, no entra a mal estado ni hace acciones irreversibles', function () {
    $assistant = sgpRoleUser(FixedAssetsManager::ROLE_ASSISTANT);
    sgpManager();
    $ana = sgpServant('Ana');
    $assigned = sgpAsset('A-1');
    $loose = sgpAsset('A-2');
    $card = sgpCard($ana, 'asignacion', '1', [$assigned]);

    foreach (['/admin/assets', '/admin/civil_servants', '/admin/responsability_cards', '/admin/reports', "/admin/civil_servants/{$ana->id}/kardex"] as $url) {
        $this->actingAs($assistant)->get($url)->assertOk();
    }

    $this->actingAs($assistant)->get('/admin/bad_condition_cards')->assertForbidden();
    $this->actingAs($assistant)->get('/admin/users')->assertForbidden();

    $this->actingAs($assistant)->post("/admin/civil_servants/{$ana->id}/kardex/dischargeAssetBadCondition", [
        'discharge_asset_id' => $assigned->id,
        'observation' => 'Dañado',
    ])->assertSessionHasNoErrors();

    $this->actingAs($assistant)->get('/admin/pending_discharges')->assertForbidden();
    sgpIssue($this, $assistant, '2', '1')->assertForbidden();
    $this->actingAs($assistant)->post('/admin/pending_discharges/cancel', ['pending_ids' => PendingDischarge::pluck('id')->all()])->assertForbidden();

    $this->actingAs($assistant)->post('/admin/responsability_cards/remove', ['id' => $card->id])->assertForbidden();
    $this->actingAs($assistant)->post("/admin/responsability_cards/{$card->id}/edit/remove")->assertForbidden();
    $this->actingAs($assistant)->post("/admin/assets/{$loose->id}/edit/remove")->assertForbidden();

    $this->actingAs($assistant)->post("/admin/assets/{$loose->id}/edit/save", ['asset' => [
        'sicoin' => 'A-2', 'description' => 'Bien A-2', 'value' => 100,
        'state' => 'DE BAJA', 'category' => $loose->category, 'date' => now()->format('Y-m-d'),
    ]])->assertSessionHasErrors('asset.state');

    // Sí puede editar datos sin tocar el estado
    $this->actingAs($assistant)->post("/admin/assets/{$loose->id}/edit/save", ['asset' => [
        'sicoin' => 'A-2', 'description' => 'Descripción corregida', 'value' => 100,
        'state' => 'DISPONIBLE', 'category' => $loose->category, 'date' => now()->format('Y-m-d'),
    ]])->assertSessionHasNoErrors();

    expect(ResponsabilityCard::find($card->id))->not->toBeNull()
        ->and($assigned->fresh()->state)->toBe('ASIGNADO')
        ->and(PendingDischarge::where('asset_id', $assigned->id)->exists())->toBeTrue()
        ->and($loose->fresh()->state)->toBe('DISPONIBLE')
        ->and($loose->fresh()->description)->toBe('Descripción corregida');
});

it('el encargado sí puede dar de baja, eliminar bienes y tarjetas', function () {
    $manager = sgpManager();
    $loose = sgpAsset('A-1');
    $toDelete = sgpAsset('A-2');
    $card = sgpCard(sgpServant('Ana'), 'asignacion', '1', [sgpAsset('A-3')]);

    $this->actingAs($manager)->post("/admin/assets/{$loose->id}/edit/save", ['asset' => [
        'sicoin' => 'A-1', 'description' => 'Bien A-1', 'value' => 100,
        'state' => 'DE BAJA', 'category' => $loose->category, 'date' => now()->format('Y-m-d'),
    ]])->assertSessionHasNoErrors();
    $this->actingAs($manager)->post("/admin/assets/{$toDelete->id}/edit/remove")->assertRedirect();
    $this->actingAs($manager)->post('/admin/responsability_cards/remove', ['id' => $card->id])->assertRedirect();

    expect($loose->fresh()->state)->toBe('DE BAJA')
        ->and(Asset::find($toDelete->id))->toBeNull()
        ->and(ResponsabilityCard::find($card->id))->toBeNull();
});

it('el asistente no puede dar de baja ni revertir bajas por importación', function () {
    sgpAsset('A-1');
    sgpAsset('A-2', 'DE BAJA');

    $import = new AssetImport(canWriteOff: false);
    $import->collection(collect([
        collect(['sicoin' => 'A-1', 'estado' => 'DE BAJA']),
        collect(['sicoin' => 'A-2', 'estado' => 'DISPONIBLE']),
        collect(['sicoin' => 'N-1', 'descripcion' => 'Nuevo', 'estado' => 'SUSTRAÍDO']),
        collect(['sicoin' => 'N-2', 'descripcion' => 'Nuevo disponible', 'valor' => '50']),
    ]));

    expect($import->errors)->toHaveCount(3)
        ->and($import->imported)->toBe(1)
        ->and(Asset::firstWhere('sicoin', 'A-1')->state)->toBe('DISPONIBLE')
        ->and(Asset::firstWhere('sicoin', 'A-2')->state)->toBe('DE BAJA')
        ->and(Asset::firstWhere('sicoin', 'N-1'))->toBeNull();
});

it('los bienes en mal estado van al encargado vigente aunque opere otro usuario', function () {
    $manager = sgpManager('Encargada Vigente');
    $admin = sgpRoleUser(FixedAssetsManager::ROLE_ADMIN);
    $ana = sgpServant('Ana');
    $asset = sgpAsset('A-1');
    sgpCard($ana, 'asignacion', '1', [$asset]);

    $this->actingAs($admin)->post('/admin/assets/batchDischargeBadCondition', [
        'selected_asset_ids_bad_condition' => [$asset->id],
        'observations_bad_condition' => [$asset->id => 'Dañado'],
    ])->assertRedirect();

    sgpIssue($this, $admin, '2', '1')->assertSessionHasNoErrors();

    $badCard = ResponsabilityCard::where('type', 'mal_estado')->first();

    expect($badCard->civil_servant_id)->toBe($manager->civil_servant_id)
        ->and($asset->fresh()->state)->toBe('EN MAL ESTADO');
});

it('sin encargado vigente el registro de mal estado avisa y no cambia nada', function () {
    $user = sgpRoleUser(FixedAssetsManager::ROLE_ADMIN);
    $ana = sgpServant('Ana');
    $asset = sgpAsset('A-1');
    sgpCard($ana, 'asignacion', '1', [$asset]);

    $this->actingAs($user)->post("/admin/civil_servants/{$ana->id}/kardex/dischargeAssetBadCondition", [
        'discharge_asset_id' => $asset->id,
        'observation' => 'Dañado',
    ])->assertSessionHasNoErrors();

    sgpIssue($this, $user, '2', '1')
        ->assertSessionHasErrors(['first_bad_condition_code' => app(FixedAssetsManager::class)->missingMessage()]);

    expect($asset->fresh()->state)->toBe('ASIGNADO')
        ->and(ResponsabilityCard::count())->toBe(1)
        ->and(PendingDischarge::count())->toBe(1);
});

it('solo hay un encargado vigente y debe tener el rol y un funcionario', function () {
    $manager = app(FixedAssetsManager::class);
    $first = sgpManager('Primera');
    $second = sgpRoleUser(FixedAssetsManager::ROLE_MANAGER, sgpServant('Segunda'));
    $noServant = sgpRoleUser(FixedAssetsManager::ROLE_MANAGER);
    $assistant = sgpRoleUser(FixedAssetsManager::ROLE_ASSISTANT, sgpServant('Asistente'));

    expect(fn () => $manager->designate($noServant))->toThrow(ValidationException::class)
        ->and(fn () => $manager->designate($assistant))->toThrow(ValidationException::class);

    $manager->designate($second);

    expect($first->fresh()->is_asset_manager)->toBeFalse()
        ->and($manager->current()->id)->toBe($second->id)
        ->and($manager->currentServant()->name)->toBe('Segunda');
});

it('la firma del encargado en la tarjeta es la del encargado vigente, no la de quien imprime', function () {
    sgpManager('Encargada Vigente');
    $assistant = sgpRoleUser(FixedAssetsManager::ROLE_ASSISTANT);
    $assistant->forceFill(['name' => 'Asistente Que Imprime'])->save();
    $card = sgpCard(sgpServant('Ana'), 'asignacion', '1', [sgpAsset('A-1')]);

    $this->actingAs($assistant);
    $html = view('pdf.responsability_card', app(ResponsabilityCardService::class)->pdfData($card))->render();

    expect($html)->toContain('Encargada Vigente')
        ->and($html)->not->toContain('Asistente Que Imprime');

    $this->actingAs($assistant)->post('/admin/responsability_cards/exportPdf?card=' . $card->id)
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');
});

it('desde Usuarios se vincula el funcionario y se marca al encargado; si pierde el rol deja de serlo', function () {
    $admin = sgpRoleUser(FixedAssetsManager::ROLE_ADMIN);
    $servant = sgpServant('Carla');
    $carla = sgpRoleUser(FixedAssetsManager::ROLE_MANAGER);
    $managerRole = Role::where('slug', FixedAssetsManager::ROLE_MANAGER)->first();
    $assistantRole = Role::where('slug', FixedAssetsManager::ROLE_ASSISTANT)->first();

    $this->actingAs($admin)->post("/admin/users/{$carla->id}/edit/save", ['user' => [
        'name' => $carla->name, 'email' => $carla->email,
        'civil_servant_id' => $servant->id, 'roles' => [$managerRole->id],
    ]])->assertSessionHasNoErrors();

    $this->actingAs($admin)->post("/admin/users/{$carla->id}/edit/markAsManager")->assertSessionHasNoErrors();

    expect($carla->fresh()->civil_servant_id)->toBe($servant->id)
        ->and($carla->fresh()->is_asset_manager)->toBeTrue();

    // Otro usuario no puede quedar vinculado al mismo funcionario
    $other = sgpRoleUser(FixedAssetsManager::ROLE_ASSISTANT);
    $this->actingAs($admin)->post("/admin/users/{$other->id}/edit/save", ['user' => [
        'name' => $other->name, 'email' => $other->email,
        'civil_servant_id' => $servant->id, 'roles' => [$assistantRole->id],
    ]])->assertSessionHasErrors('user.civil_servant_id');

    // Si Carla pasa a asistente, deja de ser la encargada vigente
    $this->actingAs($admin)->post("/admin/users/{$carla->id}/edit/save", ['user' => [
        'name' => $carla->name, 'email' => $carla->email,
        'civil_servant_id' => $servant->id, 'roles' => [$assistantRole->id],
    ]]);

    expect($carla->fresh()->is_asset_manager)->toBeFalse();

    // El perfil propio no permite vincularse ni marcarse como encargado
    $this->actingAs($other)->post('/admin/profile/save', ['user' => [
        'name' => $other->name, 'email' => $other->email,
        'civil_servant_id' => $servant->id, 'is_asset_manager' => true,
    ]]);

    expect($other->fresh()->civil_servant_id)->toBeNull()
        ->and($other->fresh()->is_asset_manager)->toBeFalse();
});

// ── Salida del inventario de mal estado ─────────────────────────────────────

it('el encargado saca bienes de mal estado por reparación o baja con una tarjeta de salida', function () {
    $manager = sgpManager();
    $repaired = sgpAsset('M-1');
    $writtenOff = sgpAsset('M-2');
    $kept = sgpAsset('M-3');
    sgpCard($manager->civilServant, 'mal_estado', '1', [$repaired, $writtenOff, $kept]);

    $prepare = fn (string $reason, array $assets, string $observation) => $this->actingAs($manager)
        ->post('/admin/bad_condition_cards/prepareExit', [
            'reason' => $reason,
            'exit_asset_ids' => array_map(fn ($a) => $a->id, $assets),
            'exit_observation' => $observation,
        ])->assertRedirect();

    $prepare('reparado', [$repaired], 'Cambio de fuente de poder');
    $prepare('baja', [$writtenOff], 'Dictamen técnico 15-2026');

    // Mientras está pendiente, el bien sigue en mal estado
    expect($repaired->fresh()->state)->toBe('EN MAL ESTADO')
        ->and(PendingDischarge::pluck('type')->sort()->values()->all())->toBe(['baja', 'reparado']);

    $this->actingAs($manager)->get('/admin/pending_discharges')->assertOk()
        ->assertSee('Sugerido: 2')
        ->assertDontSee('primera tarjeta de descargo');

    sgpIssue($this, $manager, null, '2')->assertSessionHasNoErrors();

    $exit = ResponsabilityCard::where('type', ResponsabilityCardService::TYPE_EXIT)->sole();

    expect($exit->assignment_code)->toBe('2')
        ->and($exit->civil_servant_id)->toBe($manager->civil_servant_id)
        ->and($exit->assignments()->pluck('exit_reason', 'asset_id')->all())->toBe([$repaired->id => 'reparado', $writtenOff->id => 'baja'])
        ->and($repaired->fresh()->state)->toBe('DISPONIBLE')
        ->and($writtenOff->fresh()->state)->toBe('DE BAJA')
        ->and($kept->fresh()->state)->toBe('EN MAL ESTADO')
        ->and(sgpPdfPages($exit))->toBe(1);

    // El saldo del libro de mal estado baja: vienen 300, van 100 (solo queda M-3)
    $data = app(ResponsabilityCardService::class)->pdfData($exit);
    $html = view('pdf.responsability_card', $data)->render();

    expect($data['vienenAmount'])->toEqual(300)
        ->and($data['vanAmount'])->toEqual(100)
        ->and($data['vienen'])->toBe('TARJETA No. 1')
        ->and($html)->toContain('REPARADO')
        ->and($html)->toContain('BAJA');

    // El bien reparado se puede volver a asignar
    $codes = app(ResponsabilityCardService::class)->save(new ResponsabilityCard(), [
        'civil_servant_id' => sgpServant('Ana')->id, 'assignment_code' => '30', 'assign_date' => now(),
    ], [$repaired->id], [], 'asignacion');

    expect($codes)->toBe(['30'])
        ->and($repaired->fresh()->state)->toBe('ASIGNADO');
});

it('ingresos y salidas de mal estado comparten numeración en la bandeja', function () {
    $manager = sgpManager();
    $ana = sgpServant('Ana');
    $incoming = sgpAsset('A-1');
    $outgoing = sgpAsset('M-1');
    sgpCard($ana, 'asignacion', '1', [$incoming]);
    sgpCard($manager->civilServant, 'mal_estado', '4', [$outgoing]);

    $pending = app(PendingDischargeService::class);
    $pending->request([$incoming->id], 'mal_estado', 'Dañado', $manager);
    $pending->request([$outgoing->id], 'reparado', 'Reparado', $manager);

    sgpIssue($this, $manager, '2', '')->assertSessionHasErrors('first_bad_condition_code');
    sgpIssue($this, $manager, '2', '5')->assertSessionHasNoErrors();

    expect(ResponsabilityCard::where('type', 'mal_estado')->latest('id')->value('assignment_code'))->toBe('5')
        ->and(ResponsabilityCard::where('type', ResponsabilityCardService::TYPE_EXIT)->value('assignment_code'))->toBe('6')
        ->and(app(ResponsabilityCardService::class)->nextCode('mal_estado'))->toBe('7')
        ->and($incoming->fresh()->state)->toBe('EN MAL ESTADO')
        ->and($outgoing->fresh()->state)->toBe('DISPONIBLE');
});

it('al eliminar la tarjeta de salida los bienes vuelven a mal estado, incluso los dados de baja', function () {
    $manager = sgpManager();
    $repaired = sgpAsset('M-1');
    $writtenOff = sgpAsset('M-2');
    sgpCard($manager->civilServant, 'mal_estado', '1', [$repaired, $writtenOff]);

    $pending = app(PendingDischargeService::class);
    $pending->request([$repaired->id], 'reparado', 'Reparado', $manager);
    $pending->request([$writtenOff->id], 'baja', 'Baja', $manager);
    $pending->issue(PendingDischarge::pluck('id')->all(), null, '2');

    $exit = ResponsabilityCard::where('type', ResponsabilityCardService::TYPE_EXIT)->sole();
    $this->actingAs($manager)->post('/admin/bad_condition_cards/remove', ['id' => $exit->id])->assertRedirect();

    expect(ResponsabilityCard::find($exit->id))->toBeNull()
        ->and($repaired->fresh()->state)->toBe('EN MAL ESTADO')
        ->and($writtenOff->fresh()->state)->toBe('EN MAL ESTADO');
});

it('un bien en mal estado no se da de baja ni vuelve a disponible a mano, y el asistente no prepara salidas', function () {
    $manager = sgpManager();
    $assistant = sgpRoleUser(FixedAssetsManager::ROLE_ASSISTANT);
    $asset = sgpAsset('M-1');
    $assigned = sgpAsset('A-1');
    sgpCard($manager->civilServant, 'mal_estado', '1', [$asset]);
    sgpCard(sgpServant('Ana'), 'asignacion', '1', [$assigned]);

    foreach (['DE BAJA', 'DISPONIBLE'] as $state) {
        $this->actingAs($manager)->post("/admin/assets/{$asset->id}/edit/save", ['asset' => [
            'sicoin' => 'M-1', 'description' => 'Bien M-1', 'value' => 100,
            'state' => $state, 'category' => $asset->category, 'date' => now()->format('Y-m-d'),
        ]])->assertSessionHasErrors('asset.state');
    }

    $this->actingAs($assistant)->post('/admin/bad_condition_cards/prepareExit', [
        'reason' => 'baja', 'exit_asset_ids' => [$asset->id], 'exit_observation' => 'Baja',
    ])->assertForbidden();

    // Solo salen de mal estado los bienes que están en ese inventario
    $this->actingAs($manager)->post('/admin/bad_condition_cards/prepareExit', [
        'reason' => 'reparado', 'exit_asset_ids' => [$assigned->id], 'exit_observation' => 'Reparado',
    ])->assertRedirect();

    expect($asset->fresh()->state)->toBe('EN MAL ESTADO')
        ->and(PendingDischarge::count())->toBe(0);
});

it('un bien en mal estado sin tarjeta (dato anterior al sistema) se corrige a mano', function () {
    $manager = sgpManager();
    $legacy = sgpAsset('S-001-B', 'EN MAL ESTADO');

    $this->actingAs($manager)->post("/admin/assets/{$legacy->id}/edit/save", ['asset' => [
        'sicoin' => 'S-001-B', 'description' => 'Bien S-001-B', 'value' => 100,
        'state' => 'DE BAJA', 'category' => $legacy->category, 'date' => now()->format('Y-m-d'),
    ]])->assertSessionHasNoErrors();

    expect($legacy->fresh()->state)->toBe('DE BAJA');
});

// ── Bienes activos y fuera de inventario ────────────────────────────────────

it('separa el inventario vigente de los bienes de baja y sustraídos', function () {
    $manager = sgpManager();
    $available = sgpAsset('A-1');
    $badCondition = sgpAsset('M-1');
    $writtenOff = sgpAsset('M-2');
    $stolen = sgpAsset('S-1', 'SUSTRAÍDO');
    $manual = sgpAsset('B-1', 'DE BAJA');
    sgpCard($manager->civilServant, 'mal_estado', '1', [$badCondition, $writtenOff]);

    $pending = app(PendingDischargeService::class);
    $pending->request([$writtenOff->id], 'baja', 'Dictamen 7-2026', $manager);
    $pending->issue(PendingDischarge::pluck('id')->all(), null, '2');

    $data = app(\App\Orchid\Screens\Asset\AssetListScreen::class)->query();
    $ids = fn ($paginator) => collect($paginator->items())->pluck('sicoin')->sort()->values()->all();

    expect($ids($data['assets']))->toBe(['A-1', 'M-1'])
        ->and($ids($data['outAssets']))->toBe(['B-1', 'M-2', 'S-1']);

    // Un filtro de estado aplica solo a la pestaña que lo contiene
    request()->merge(['state' => 'DE BAJA']);
    $filtered = app(\App\Orchid\Screens\Asset\AssetListScreen::class)->query();

    expect($ids($filtered['assets']))->toBe([])
        ->and($ids($filtered['outAssets']))->toBe(['B-1', 'M-2']);

    // La pantalla muestra la tarjeta de salida y marca las bajas manuales
    $this->actingAs($manager)->get('/admin/assets')->assertOk()
        ->assertSee('Bienes de baja y sustraídos')
        ->assertSee('Tarjeta de salida No. 002')
        ->assertSee('Dictamen 7-2026')
        ->assertSee('Registro manual');
});

it('el reporte de bienes muestra por defecto solo el inventario vigente', function () {
    $user = sgpUser(['sgp.reports.view']);
    $active = sgpAsset('ACT-1', 'DISPONIBLE');
    $bad = sgpAsset('MAL-1', 'EN MAL ESTADO');
    $baja = sgpAsset('BAJA-1', 'DE BAJA');
    $stolen = sgpAsset('SUS-1', 'SUSTRAÍDO');

    $screen = new ReportBuilderScreen();
    $filters = fn (array $f) => array_merge(['state' => '', 'category' => '', 'date_from' => '', 'date_to' => '', 'civil_servant_id' => ''], $f);
    $sicoins = fn (string $state) => callPrivate($screen, 'querySource', ['assets', $filters(['state' => $state])])->pluck('sicoin')->sort()->values()->all();

    expect($sicoins(ReportBuilderScreen::CURRENT_INVENTORY))->toBe(['ACT-1', 'MAL-1'])
        ->and($sicoins(''))->toBe(['ACT-1', 'BAJA-1', 'MAL-1', 'SUS-1'])
        ->and($sicoins('DE BAJA'))->toBe(['BAJA-1']);

    // Sin elegir estado, el formulario envía el inventario vigente
    $request = fn (array $data) => \Illuminate\Http\Request::create('/', 'POST', $data);
    expect(callPrivate($screen, 'extractFilters', [$request([]), 'assets'])['state'])->toBe(ReportBuilderScreen::CURRENT_INVENTORY)
        ->and(callPrivate($screen, 'extractFilters', [$request(['state_filter' => '_all']), 'assets'])['state'])->toBe('')
        ->and(callPrivate($screen, 'extractFilters', [$request(['state_filter' => ReportBuilderScreen::CURRENT_INVENTORY]), 'movements'])['state'])->toBe('');

    // En el Excel solo salen los vigentes
    $excel = $this->actingAs($user)->post('/admin/reports/exportBuilderExcel', [
        'data_source' => 'assets',
        'columns' => ['asset.sicoin'],
        'state_filter' => ReportBuilderScreen::CURRENT_INVENTORY,
    ]);
    $excel->assertOk();
    $path = $excel->baseResponse->getFile()->getPathname();
    $rows = \Maatwebsite\Excel\Facades\Excel::toArray(new class {}, $path, null, \Maatwebsite\Excel\Excel::XLSX)[0];
    $values = collect($rows)->flatten()->filter()->all();

    expect($values)->toContain('ACT-1', 'MAL-1')->not->toContain('BAJA-1', 'SUS-1');
});

it('los encabezados de grupo del reporte muestran el valor agrupado', function () {
    sgpAsset('A-1', 'DISPONIBLE', 'EQUIPO DE COMPUTO');
    sgpAsset('A-2', 'EN MAL ESTADO', 'DE OFICINA Y MUEBLES');

    $screen = new ReportBuilderScreen();
    $rows = Asset::all();
    $extractors = callPrivate($screen, 'getExtractors');
    $labels = callPrivate($screen, 'getColumnLabels');
    $headers = fn (string $groupBy) => collect(callPrivate($screen, 'buildDisplayRows', [$rows, ['asset.sicoin'], $extractors, $labels, $groupBy]))
        ->where('isGroupHeader', true)->pluck('label')->all();

    expect($headers('state'))->toBe(['Estado: DISPONIBLE', 'Estado: EN MAL ESTADO'])
        ->and($headers('category'))->toBe(['Categoría: DE OFICINA Y MUEBLES', 'Categoría: EQUIPO DE COMPUTO']);
});

// ── 9. Cambio de encargado, asignaciones y contraseñas ──────────────────────

it('cada tarjeta conserva la firma del encargado que la emitió aunque después cambie', function () {
    $pdfHtml = fn (ResponsabilityCard $card) => view('pdf.responsability_card', app(ResponsabilityCardService::class)->pdfData($card->refresh()))->render();

    // Emitida sin encargado vigente: firma el primero que se designe
    $legacy = sgpCard(sgpServant('Ana'), 'asignacion', '1', [sgpAsset('A-1')]);
    expect($legacy->refresh()->manager_name)->toBeNull();

    $first = sgpManager('Primera Encargada');
    $old = sgpCard(sgpServant('Beto'), 'asignacion', '2', [sgpAsset('A-2')]);
    expect($pdfHtml($legacy))->toContain('Primera Encargada')
        ->and($old->refresh()->manager_name)->toBe('Primera Encargada');

    // Cambia el encargado: lo anterior queda con su nombre, lo nuevo con el del nuevo
    $second = sgpManager('Segundo Encargado');
    $new = sgpCard(sgpServant('Carla'), 'asignacion', '3', [sgpAsset('A-3')]);

    expect($pdfHtml($legacy))->toContain('Primera Encargada')->not->toContain('Segundo Encargado')
        ->and($pdfHtml($old))->toContain('Primera Encargada')->not->toContain('Segundo Encargado')
        ->and($pdfHtml($new))->toContain('Segundo Encargado')
        ->and($first->refresh()->is_asset_manager)->toBeFalse()
        ->and($second->refresh()->is_asset_manager)->toBeTrue();
});

it('el mal estado anterior sigue a nombre del encargado saliente y lo nuevo va al nuevo', function () {
    sgpManager('Primera Encargada');
    $ana = sgpServant('Ana');
    $old = sgpAsset('A-1');
    $new = sgpAsset('A-2');
    sgpCard($ana, 'asignacion', '1', [$old, $new]);

    $assistant = sgpRoleUser(FixedAssetsManager::ROLE_ASSISTANT);
    app(PendingDischargeService::class)->request([$old->id], 'mal_estado', 'Dañado', $assistant);
    sgpIssue($this, sgpRoleUser(FixedAssetsManager::ROLE_MANAGER), '10', '1');

    $second = sgpManager('Segundo Encargado');
    app(PendingDischargeService::class)->request([$new->id], 'mal_estado', 'Dañado', $assistant);
    sgpIssue($this, $second, '11', '2');

    $holder = fn (Asset $asset) => $asset->refresh()->latestAssignment->responsabilityCard;

    expect($holder($old)->civilServant->name)->toBe('Primera Encargada')
        ->and($holder($old)->manager_name)->toBe('Primera Encargada')
        ->and($holder($new)->civilServant->name)->toBe('Segundo Encargado')
        ->and($holder($new)->manager_name)->toBe('Segundo Encargado');
});

it('solo el encargado crea y edita tarjetas de asignación; el asistente las consulta', function () {
    $card = sgpCard(sgpServant('Ana'), 'asignacion', '1', [sgpAsset('A-1')]);
    $assistant = sgpRoleUser(FixedAssetsManager::ROLE_ASSISTANT);
    $manager = sgpRoleUser(FixedAssetsManager::ROLE_MANAGER);

    $list = $this->actingAs($assistant)->get('/admin/responsability_cards')->assertOk()->getContent();
    expect($list)->not->toContain('Crear Nueva')
        ->and($list)->not->toContain(route('platform.responsability_card.edit', $card));

    $this->actingAs($assistant)->get('/admin/responsability_cards/create')->assertForbidden();
    $this->actingAs($assistant)->get("/admin/responsability_cards/{$card->id}/edit")->assertForbidden();
    $this->actingAs($assistant)->post('/admin/responsability_cards/create/save', ['responsabilityCard' => [
        'civil_servant_id' => $card->civil_servant_id, 'assignment_code' => '2', 'assign_date' => '2026-12-01',
    ]])->assertForbidden();
    expect(ResponsabilityCard::count())->toBe(1);

    $this->actingAs($manager)->get('/admin/responsability_cards/create')->assertOk();
    expect($this->actingAs($manager)->get('/admin/responsability_cards')->getContent())->toContain('Crear Nueva');
});

it('la contraseña que pone el administrador obliga a cambiarla al entrar', function () {
    $admin = sgpRoleUser(FixedAssetsManager::ROLE_ADMIN);
    $ana = sgpRoleUser(FixedAssetsManager::ROLE_ASSISTANT);
    $userData = fn (User $u, array $extra = []) => ['user' => array_merge(['name' => $u->name, 'email' => $u->email, 'roles' => $u->roles->pluck('id')->all()], $extra)];

    // Restablecer la contraseña de otro usuario la vuelve temporal
    $this->actingAs($admin)->post("/admin/users/{$ana->id}/edit/save", $userData($ana, ['password' => 'Temporal123']))->assertRedirect();
    expect($ana->refresh()->must_change_password)->toBeTrue();

    // Sin cambiarla solo puede ir a su perfil
    $this->actingAs($ana)->get('/admin/assets')->assertRedirect(route('platform.profile'));
    $this->actingAs($ana)->get('/admin/profile')->assertOk();

    $this->actingAs($ana)->post('/admin/profile/changePassword', [
        'old_password' => 'Temporal123',
        'password' => 'MiClave456',
        'password_confirmation' => 'MiClave456',
    ])->assertRedirect();

    expect($ana->refresh()->must_change_password)->toBeFalse();
    $this->actingAs($ana)->get('/admin/assets')->assertOk();

    // Un usuario nuevo también entra con contraseña temporal
    $this->actingAs($admin)->post('/admin/users/create/save', ['user' => [
        'name' => 'Nuevo', 'email' => 'nuevo@sgp.test', 'password' => 'Temporal123',
    ]])->assertRedirect();
    expect(User::where('email', 'nuevo@sgp.test')->first()->must_change_password)->toBeTrue();

    // El administrador que cambia la suya no queda obligado
    $this->actingAs($admin)->post("/admin/users/{$admin->id}/edit/save", $userData($admin, ['password' => 'OtraClave789']))->assertRedirect();
    expect($admin->refresh()->must_change_password)->toBeFalse();

    // Puede cerrar sesión aunque no la haya cambiado
    $this->actingAs($admin)->post("/admin/users/{$ana->id}/edit/save", $userData($ana->load('roles'), ['password' => 'Temporal999']));
    $this->actingAs($ana->refresh())->post('/admin/logout')->assertRedirect();
});

it('las tarjetas solo se descargan en PDF, ya no en Excel', function () {
    $manager = sgpManager();
    $card = sgpCard(sgpServant('Ana'), 'asignacion', '1', [sgpAsset('A-1')]);
    sgpCard(sgpServant('Beto'), 'mal_estado', '1', [sgpAsset('A-2', 'EN MAL ESTADO')]);

    foreach (['/admin/main', '/admin/responsability_cards', "/admin/responsability_cards?card={$card->id}", '/admin/bad_condition_cards'] as $url) {
        $html = $this->actingAs($manager)->get($url)->assertOk()->getContent();

        expect($html)->not->toContain('file-earmark-excel')
            ->and($html)->not->toContain('exportExcel');
    }

    $this->actingAs($manager)->post('/admin/responsability_cards/exportPdf?card=' . $card->id)
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');
});
