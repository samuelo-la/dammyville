<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\UnableToWriteFile;

afterEach(function () {
    Storage::disk('local')->delete('private-storage-test.txt');
    Storage::disk('receipts')->deleteDirectory('private-storage-test');
});

it('registers no signed file-serving or upload routes for any disk', function () {
    foreach (array_keys(config('filesystems.disks')) as $disk) {
        expect(Route::has("storage.{$disk}"))->toBeFalse()
            ->and(Route::has("storage.{$disk}.upload"))->toBeFalse();
    }
});

it('does not serve or accept private files over HTTP', function () {
    Storage::disk('local')->put('private-storage-test.txt', 'secret');

    $this->get('/storage/private-storage-test.txt')->assertNotFound();
    $this->put('/storage/private-storage-test.txt', ['file' => 'overwrite'])->assertNotFound();

    expect(Storage::disk('local')->get('private-storage-test.txt'))->toBe('secret');
});

it('refuses to create temporary URLs for private disks', function (string $disk) {
    expect(fn () => Storage::disk($disk)->temporaryUrl('anything.pdf', now()->addMinutes(5)))
        ->toThrow(RuntimeException::class);
})->with(['local', 'receipts']);

it('configures the receipts disk as private, unserved, and failing loudly', function () {
    $config = config('filesystems.disks.receipts');

    expect($config['driver'])->toBe('local')
        ->and($config['root'])->toBe(storage_path('app/private/receipts'))
        ->and($config['visibility'])->toBe('private')
        ->and($config['serve'])->toBeFalse()
        ->and($config['throw'])->toBeTrue()
        ->and(str_starts_with($config['root'], public_path()))->toBeFalse()
        ->and(str_starts_with($config['root'], storage_path('app/public')))->toBeFalse();
});

it('stores receipt files under the receipts root', function () {
    $path = 'private-storage-test/'.Str::uuid().'.pdf';

    Storage::disk('receipts')->put($path, '%PDF-1.4 test');

    expect(is_file(storage_path('app/private/receipts/'.$path)))->toBeTrue();
});

it('writes receipt files with private permissions', function () {
    $path = 'private-storage-test/'.Str::uuid().'.pdf';

    Storage::disk('receipts')->put($path, '%PDF-1.4 test');

    expect(Storage::disk('receipts')->getVisibility($path))->toBe('private')
        ->and(fileperms(storage_path('app/private/receipts/'.$path)) & 0o077)->toBe(0);
})->skipOnWindows();

it('throws instead of returning false when a receipt cannot be written', function () {
    $path = 'private-storage-test/read-only.pdf';
    $absolutePath = storage_path('app/private/receipts/'.$path);
    Storage::disk('receipts')->put($path, '%PDF-1.4 original');
    chmod($absolutePath, 0o444);

    try {
        expect(fn () => Storage::disk('receipts')->put($path, '%PDF-1.4 replacement'))
            ->toThrow(UnableToWriteFile::class)
            ->and(file_get_contents($absolutePath))->toBe('%PDF-1.4 original');
    } finally {
        chmod($absolutePath, 0o644);
    }
})->skip(
    fn (): bool => PHP_OS_FAMILY !== 'Windows' && function_exists('posix_geteuid') && posix_geteuid() === 0,
    'Root ignores read-only file permissions.',
);
