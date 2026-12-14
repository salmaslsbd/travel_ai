<?php

namespace App\Services\Data;

/**
 * Pembaca CSV sederhana: menangani BOM UTF-8, akhir baris Windows, dan baris kosong.
 * Mengembalikan baris sebagai array asosiatif berdasarkan judul kolom.
 */
class CsvFile
{
    // Hasil: ['headers' => [...], 'rows' => [[judul => nilai, ...], ...]]
    public static function read(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new \RuntimeException('File tidak ditemukan atau tidak bisa dibaca: ' . $path);
        }

        $handle = fopen($path, 'rb');
        $header = fgetcsv($handle, 0, ',', '"', '\\');

        if (! $header) {
            fclose($handle);
            throw new \RuntimeException('CSV kosong atau tidak punya baris judul.');
        }

        // Buang BOM UTF-8 di judul pertama bila ada
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
        $header    = array_map(fn ($h) => trim((string) $h), $header);

        $rows = [];
        while (($cells = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            // Lewati baris yang seluruh selnya kosong
            if (count(array_filter($cells, fn ($c) => trim((string) $c) !== '')) === 0) {
                continue;
            }

            $cells  = array_pad($cells, count($header), '');
            $rows[] = array_combine($header, array_slice($cells, 0, count($header)));
        }

        fclose($handle);

        return ['headers' => $header, 'rows' => $rows];
    }
}
