<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Nfgarching\Files\Models\File;
use Nfgarching\Files\Services\FileExporter;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(User::factory()->create());
    Storage::fake('data');
    config(['files.export' => ['disk' => 'data', 'path' => 'exports/files']]);
});

/** @return array<string, string> Name => Inhalt */
function exportZip($response): array
{
    $zip = new ZipArchive;
    expect($zip->open($response->getFile()->getPathname()))->toBeTrue();
    $files = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
    }
    $zip->close();

    return $files;
}

function exportEntry(string $path, string $name, ?string $folder = null): array
{
    return ['disk' => 'data', 'path' => $path, 'name' => $name, 'folder' => $folder];
}

test('ZIP enthält Unterordner, nummerierte Dubletten, bereinigte Namen und ergänzte Endungen', function () {
    foreach (['a', 'b', 'c', 'd', 'mit leer'] as $f) {
        Storage::disk('data')->put("x/$f.pdf", $f);
    }

    $files = exportZip(app(FileExporter::class)->respond('zip', [
        exportEntry('x/a.pdf', 'Klage.pdf', 'Akte 1'),
        exportEntry('x/b.pdf', 'klage.PDF', 'Akte 1'),
        exportEntry('x/c.pdf', '../../böse:Datei.pdf'),
        exportEntry('x/d.pdf', 'Schreiben vom 12.03'),
        exportEntry('x/mit%20leer.pdf', ''),
    ], 'Test'));

    expect($files)->toBe([
        'Akte 1/Klage.pdf' => 'a',
        'Akte 1/klage (2).PDF' => 'b',
        '_.._böse_Datei.pdf' => 'c',
        'Schreiben vom 12.03.pdf' => 'd',
        'mit leer.pdf' => 'mit leer',
    ]);
});

test('fehlende Dateien und unbekannte Disks stehen in der Hinweisdatei', function () {
    Storage::disk('data')->put('a.pdf', 'a');

    $files = exportZip(app(FileExporter::class)->respond('zip', [
        exportEntry('a.pdf', 'a.pdf'),
        exportEntry('weg.pdf', 'Weg.pdf'),
        ['disk' => 'gibtsnicht', 'path' => 'x.pdf', 'name' => 'X.pdf'],
    ], 'Test'));

    expect($files)->toHaveKeys(['a.pdf', FileExporter::MISSING_FILE])
        ->and($files[FileExporter::MISSING_FILE])->toContain('Weg.pdf')->toContain('X.pdf');
});

test('Ordnerexport legt jedes Mal einen neuen Ordner an und lässt das Original stehen', function () {
    $this->freezeTime();
    Storage::disk('data')->put('a.pdf', 'a');
    $file = File::factory()->create(['disk' => 'data', 'file' => 'a.pdf', 'name' => 'A.pdf']);

    foreach (range(1, 2) as $i) {
        $this->from(route('files.index'))
            ->post(route('files.bulk-action'), ['switchTo' => 'folder', 'checks' => [$file->id]])
            ->assertRedirect(route('files.index'));
        expect(session('message'))->toContain('1 Datei kopiert nach data/exports/files/');
    }

    expect(Storage::disk('data')->directories('exports/files'))->toHaveCount(2)
        ->and(Storage::disk('data')->allFiles('exports/files'))->toHaveCount(2);
    Storage::disk('data')->assertExists('a.pdf');
});

test('Sammelaktion ZIP lädt nur die markierten Dateien', function () {
    Storage::disk('data')->put('a.pdf', 'a');
    Storage::disk('data')->put('b.pdf', 'b');
    $a = File::factory()->create(['disk' => 'data', 'file' => 'a.pdf', 'name' => 'A.pdf']);
    File::factory()->create(['disk' => 'data', 'file' => 'b.pdf', 'name' => 'B.pdf']);

    $response = $this->post(route('files.bulk-action'), ['switchTo' => 'zip', 'checks' => [$a->id]])
        ->assertOk()->assertDownload('Dateien '.now()->format('Y-m-d').'.zip');

    expect(exportZip($response->baseResponse))->toBe(['A.pdf' => 'a']);
});

test('fehlen alle Dateien, gibt es nur eine Meldung', function () {
    $file = File::factory()->create(['disk' => 'data', 'file' => 'weg.pdf', 'name' => 'Weg.pdf']);

    foreach (['zip', 'folder'] as $target) {
        $this->from(route('files.index'))
            ->post(route('files.bulk-action'), ['switchTo' => $target, 'checks' => [$file->id]])
            ->assertRedirect(route('files.index'))
            ->assertSessionHas('message', 'Export nicht möglich, Dateien nicht gefunden: Weg.pdf');
    }
    expect(Storage::disk('data')->allDirectories())->toBe([]);
});
