<?php
/**
 * Bezpieczne usunięcie pliku z danymi wrażliwymi: skrót SHA-256 (dowód, co zniszczono), nadpisanie losowymi bajtami,
 * fsync, usunięcie. Uwaga: na dyskach SSD i w systemach plików z kopiowaniem przy zapisie nadpisanie nie gwarantuje
 * fizycznego wymazania — dlatego dane i tak są szyfrowane w kopiach, a kopie wygasają wg rotacji.
 */
final class FileShredder {
    /** @return array{ok:bool, sha256:string, size:int, error:string} */
    public static function shred(string $file): array {
        if (!is_file($file) || is_link($file)) return ['ok' => false, 'sha256' => '', 'size' => 0, 'error' => 'Plik nie istnieje.'];
        $sha = (string)hash_file('sha256', $file);
        $size = (int)filesize($file);
        $h = @fopen($file, 'r+b');
        if ($h) {
            $left = $size;
            while ($left > 0) { $n = min($left, 65536); fwrite($h, random_bytes($n)); $left -= $n; }
            fflush($h);
            if (function_exists('fsync')) @fsync($h);
            fclose($h);
        }
        if (!@unlink($file)) return ['ok' => false, 'sha256' => $sha, 'size' => $size, 'error' => 'Nie udało się usunąć pliku.'];
        return ['ok' => true, 'sha256' => $sha, 'size' => $size, 'error' => ''];
    }
}
