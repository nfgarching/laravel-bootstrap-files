<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Nfgarching\Files\Models\File;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

function inboxFiles(): array
{
    return [
        'user' => File::factory()->create(['model_type' => 'App\Models\User', 'model_id' => 1, 'name' => 'Portal-Eingang.pdf']),
        'ohne' => File::factory()->create(['model_type' => 'App\Models\Dokument', 'model_id' => 0, 'name' => 'Ohne-Id.pdf']),
        'dok' => File::factory()->create(['model_type' => 'App\Models\Dokument', 'model_id' => 42, 'name' => 'Im-Dokument.pdf']),
        'mail' => File::factory()->create(['model_type' => 'Nfgarching\Mails\Models\Mail', 'model_id' => 7, 'name' => 'Mail-Anhang.pdf']),
    ];
}

test('Dateien beim User oder ohne model_id gelten als nicht zugeordnet', function () {
    $files = inboxFiles();

    expect(File::unassigned()->pluck('id')->sort()->values()->all())
        ->toBe(collect([$files['user']->id, $files['ohne']->id])->sort()->values()->all())
        ->and(File::assigned()->count())->toBe(2)
        ->and(File::unassignedCount())->toBe(2)
        ->and($files['user']->isUnassigned())->toBeTrue()
        ->and($files['ohne']->isUnassigned())->toBeTrue()
        ->and($files['dok']->isUnassigned())->toBeFalse()
        ->and(File::ownerLabel('App\Models\Dokument'))->toBe('Dokument')
        ->and(File::ownerLabel('Nfgarching\Bea\Models\BeaMessage'))->toBe('beA')
        ->and(File::ownerLabel('Foo\Bar\Unbekannt'))->toBe('Unbekannt');
});

test('der Posteingang zeigt nur nicht zugeordnete Dateien', function () {
    inboxFiles();

    $this->get(route('files.index', ['zuordnung' => File::UNASSIGNED]))
        ->assertOk()
        ->assertSee('Portal-Eingang.pdf')
        ->assertSee('Ohne-Id.pdf')
        ->assertDontSee('Im-Dokument.pdf')
        ->assertDontSee('Mail-Anhang.pdf')
        ->assertSee('Zuordnung: Posteingang');
});

test('der Filter Zuordnung schränkt auf einen Besitzer-Typ ein', function () {
    inboxFiles();

    $this->get(route('files.index', ['zuordnung' => 'App\Models\Dokument']))
        ->assertOk()
        ->assertSee('Im-Dokument.pdf')
        ->assertDontSee('Ohne-Id.pdf')
        ->assertDontSee('Mail-Anhang.pdf')
        ->assertSee('Zuordnung: Dokument');
});

test('die Liste zeigt Posteingang statt Model-Knopf und behält die Status-Spalte', function () {
    inboxFiles();

    $response = $this->get(route('files.index'))->assertOk();

    $response->assertSee('Posteingang (2)')
        ->assertSee('Dokument (1)')
        ->assertSee('Mail (1)')
        ->assertSee(route('files.index', ['state' => 'active']), false)
        // model_id 0 darf nicht auf /dokumente/0 verlinken
        ->assertDontSee('/dokumente/0"', false);

    expect(substr_count($response->getContent(), 'title="Noch nicht zugeordnet"'))->toBe(2);
});
