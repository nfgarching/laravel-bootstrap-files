<?php

namespace Nfgarching\Files\Services;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use ZipArchive;

/**
 * Exportiert mehrere Dateien beliebiger Disks als ZIP-Download oder als Kopie
 * in einen neuen Ordner auf der Export-Disk (config files.export).
 *
 * Eintrag: ['disk' => …, 'path' => …, 'name' => Anzeigename, 'folder' => Unterordner (optional)].
 * Fehlende Dateien brechen den Export nicht ab, sondern stehen in MISSING_FILE.
 */
class FileExporter
{
    public const ZIP = 'zip';

    public const FOLDER = 'folder';

    public const MISSING_FILE = '_Fehlende Dateien.txt';

    /** Höchstlänge von Datei- und Ordnernamen (ohne Endung) */
    private const NAME_LIMIT = 100;

    /**
     * Führt den Export aus und liefert die Antwort: Download (ZIP) oder
     * zurück zur Liste mit Meldung (Ordner, bzw. nichts zu exportieren).
     *
     * @param  iterable<array{disk: string, path: string, name: ?string, folder?: ?string}>  $entries
     */
    public function respond(string $target, iterable $entries, string $label): Response
    {
        [$files, $missing] = $this->resolve($entries);

        if ($files === []) {
            return back()->with('message', $missing === []
                ? 'Keine Dateien zum Exportieren vorhanden'
                : 'Export nicht möglich, Dateien nicht gefunden: '.$this->summary($missing));
        }

        if ($target === self::ZIP) {
            return $this->zip($files, $missing, $label);
        }

        $result = $this->toFolder($files, $missing, $label);
        $message = ($result['count'] === 1 ? '1 Datei' : $result['count'].' Dateien')
            .' kopiert nach '.$result['disk'].'/'.$result['path'];

        if ($result['missing'] !== []) {
            $message .= "\nNicht kopiert: ".$this->summary($result['missing']);
        }

        return back()->with('message', $message)->with('sticky', true);
    }

    /**
     * Sucht die Dateien auf ihren Disks und vergibt eindeutige Zielnamen.
     *
     * @param  iterable<array{disk: string, path: string, name: ?string, folder?: ?string}>  $entries
     * @return array{0: array<int, array{disk: string, path: string, target: string}>, 1: array<int, string>}
     */
    private function resolve(iterable $entries): array
    {
        $files = [];
        $missing = [];
        $used = [mb_strtolower(self::MISSING_FILE) => true];

        foreach ($entries as $entry) {
            $name = $this->fileName((string) ($entry['name'] ?? ''), $entry['path']);
            $folder = filled($entry['folder'] ?? null) ? $this->sanitize($entry['folder']).'/' : '';
            $path = $this->existingPath($entry['disk'], $entry['path']);

            if ($path === null) {
                $missing[] = $folder.$name;

                continue;
            }

            $files[] = [
                'disk' => $entry['disk'],
                'path' => $path,
                'target' => $this->unique($folder.$name, $used),
            ];
        }

        return [$files, $missing];
    }

    /**
     * Pfad wie gespeichert, sonst URL-dekodiert: Dokument::get_attach() liefert
     * den Dateinamen kodiert. null, wenn die Datei (oder die Disk) fehlt.
     */
    private function existingPath(string $disk, string $path): ?string
    {
        foreach (array_unique([$path, rawurldecode($path)]) as $candidate) {
            try {
                if ($candidate !== '' && Storage::disk($disk)->fileExists($candidate)) {
                    return $candidate;
                }
            } catch (Throwable) {
                // unbekannte Disk oder ungültiger Pfad: wie fehlende Datei
            }
        }

        return null;
    }

    /**
     * @param  array<int, array{disk: string, path: string, target: string}>  $files
     * @param  array<int, string>  $missing
     */
    private function zip(array $files, array $missing, string $label): BinaryFileResponse
    {
        set_time_limit(0);

        $tmp = $this->tempFile();
        $copies = [];

        try {
            $zip = new ZipArchive;
            if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('ZIP-Datei konnte nicht angelegt werden.');
            }

            foreach ($files as $file) {
                if (config("filesystems.disks.{$file['disk']}.driver") === 'local') {
                    $source = Storage::disk($file['disk'])->path($file['path']);
                } else {
                    $copies[] = $source = $this->tempFile();
                    $this->download(Storage::disk($file['disk']), $file['path'], $source);
                }

                if (! $zip->addFile($source, $file['target'])) {
                    throw new RuntimeException("Datei konnte nicht gepackt werden: {$file['target']}");
                }
            }

            if ($missing !== []) {
                $zip->addFromString(self::MISSING_FILE, $this->missingText($missing));
            }

            if (! $zip->close()) {
                throw new RuntimeException('ZIP-Datei konnte nicht geschrieben werden.');
            }
        } catch (Throwable $e) {
            @unlink($tmp);

            throw $e;
        } finally {
            array_map(fn (string $copy) => @unlink($copy), $copies);
        }

        return response()
            ->download($tmp, $this->sanitize($label).'.zip', ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend();
    }

    /**
     * @param  array<int, array{disk: string, path: string, target: string}>  $files
     * @param  array<int, string>  $missing
     * @return array{disk: string, path: string, count: int, missing: array<int, string>}
     */
    private function toFolder(array $files, array $missing, string $label): array
    {
        set_time_limit(0);

        $diskName = config('files.export.disk') ?: config('files.save_disk');
        $disk = Storage::disk($diskName);
        $folder = $this->newFolder($disk, $label);
        // Ordner lesbar anlegen: Standard wäre 0700, über die Freigabe nicht zu öffnen
        $options = ['directory_visibility' => 'public'];
        $count = 0;

        foreach ($files as $file) {
            $stream = null;

            try {
                $stream = Storage::disk($file['disk'])->readStream($file['path']);
                $done = $stream && $disk->writeStream($folder.'/'.$file['target'], $stream, $options);
            } catch (Throwable $e) {
                report($e);
                $done = false;
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            $done ? $count++ : $missing[] = $file['target'];
        }

        if ($missing !== [] && $count > 0) {
            $disk->put($folder.'/'.self::MISSING_FILE, $this->missingText($missing), $options);
        }

        return ['disk' => $diskName, 'path' => $folder, 'count' => $count, 'missing' => $missing];
    }

    /** Noch nicht vorhandener Zielordner, damit kein Export einen anderen überschreibt */
    private function newFolder(Filesystem $disk, string $label): string
    {
        $base = trim((string) config('files.export.path', 'exports/files'), '/')
            .'/'.now()->format('Y-m-d_His').' '.$this->sanitize($label);
        $folder = $base;

        for ($i = 2; $disk->directoryExists($folder); $i++) {
            $folder = "{$base} ({$i})";
        }

        return $folder;
    }

    /** Anzeigename als Dateiname, mit der Endung der gespeicherten Datei, falls er keine hat */
    private function fileName(string $name, string $path): string
    {
        $stored = basename(rawurldecode($path));
        $name = trim($name) !== '' ? $name : $stored;
        $extension = pathinfo($name, PATHINFO_EXTENSION);

        // „Schreiben vom 12.03“ oder „Dr. Muster“: keine echte Endung
        if (! preg_match('/^(?=.*[a-z])[a-z0-9]{1,5}$/i', $extension)) {
            $extension = pathinfo($stored, PATHINFO_EXTENSION);
            $base = $name;
        } else {
            $base = substr($name, 0, -strlen($extension) - 1);
        }

        return $this->sanitize($base).($extension !== '' ? '.'.$extension : '');
    }

    /** Entfernt, was Windows, macOS oder das ZIP-Format in Namen nicht vertragen */
    private function sanitize(string $name): string
    {
        $name = mb_scrub($name, 'UTF-8');
        $name = preg_replace('#[/\\\\:*?"<>|\x00-\x1F\x7F]+#u', '_', $name);
        $name = Str::squish($name);
        $name = trim(mb_substr($name, 0, self::NAME_LIMIT), ' .');

        return $name !== '' ? $name : 'Datei';
    }

    /**
     * @param  array<string, bool>  $used  Vergebene Namen (klein geschrieben)
     */
    private function unique(string $target, array &$used): string
    {
        $extension = pathinfo($target, PATHINFO_EXTENSION);
        $suffix = $extension !== '' ? '.'.$extension : '';
        $base = $suffix !== '' ? substr($target, 0, -strlen($suffix)) : $target;
        $candidate = $target;

        for ($i = 2; isset($used[mb_strtolower($candidate)]); $i++) {
            $candidate = "{$base} ({$i}){$suffix}";
        }

        $used[mb_strtolower($candidate)] = true;

        return $candidate;
    }

    private function download(Filesystem $disk, string $path, string $target): void
    {
        $in = $disk->readStream($path);
        $out = fopen($target, 'wb');

        if (! $in || ! $out || stream_copy_to_stream($in, $out) === false) {
            throw new RuntimeException("Datei konnte nicht gelesen werden: {$path}");
        }

        fclose($in);
        fclose($out);
    }

    private function tempFile(): string
    {
        return tempnam(sys_get_temp_dir(), 'files-export')
            ?: throw new RuntimeException('Temporäre Datei konnte nicht angelegt werden.');
    }

    /** @param  array<int, string>  $missing */
    private function missingText(array $missing): string
    {
        return "Diese Dateien fehlen im Export (nicht gefunden oder nicht lesbar):\r\n\r\n".implode("\r\n", $missing)."\r\n";
    }

    /** @param  array<int, string>  $names */
    private function summary(array $names): string
    {
        return collect($names)->take(5)->implode('; ')
            .(count($names) > 5 ? ' und '.(count($names) - 5).' weitere' : '');
    }
}
