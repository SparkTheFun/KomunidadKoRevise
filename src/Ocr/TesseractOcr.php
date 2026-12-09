<?php

declare(strict_types=1);

namespace KomunidadKo\Ocr;

use RuntimeException;
use Throwable;

final class TesseractOcr
{
    private const MIN_CONFIDENCE = 60.0;
    private const MIN_TEXT_LENGTH = 40;

    public function scan(string $path, string $contentType): array
    {
        $temporaryFiles = [];
        try {
            $inputs = [$path];
            if ($contentType === 'application/pdf') {
                $prefix = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'kk-ocr-' . bin2hex(random_bytes(8));
                $this->runCommand([
                    (string) \Database::env('PDFTOPPM_BIN', 'pdftoppm'),
                    '-png', '-r', '150', '-f', '1', '-l', '5', $path, $prefix,
                ]);
                $inputs = glob($prefix . '-*.png') ?: [];
                $temporaryFiles = $inputs;
                if ($inputs === []) {
                    throw new RuntimeException('PDF pages could not be rendered for OCR.');
                }
            }

            $textLength = 0;
            $confidenceTotal = 0.0;
            $confidenceCount = 0;
            foreach ($inputs as $input) {
                $tsv = $this->runCommand([
                    (string) \Database::env('TESSERACT_BIN', 'tesseract'),
                    $input, 'stdout', '--psm', '6', 'tsv',
                ]);
                foreach (preg_split('/\R/', $tsv) ?: [] as $line) {
                    if ($line === '' || str_starts_with($line, 'level\t')) {
                        continue;
                    }
                    $columns = str_getcsv($line, "\t");
                    $confidence = isset($columns[10]) ? (float) $columns[10] : -1;
                    $word = trim((string) ($columns[11] ?? ''));
                    if ($word !== '') {
                        $textLength += strlen($word);
                    }
                    if ($confidence >= 0 && $word !== '') {
                        $confidenceTotal += $confidence;
                        $confidenceCount++;
                    }
                }
            }

            $confidence = $confidenceCount > 0 ? round($confidenceTotal / $confidenceCount, 2) : 0.0;
            $flags = [];
            if ($textLength < self::MIN_TEXT_LENGTH) {
                $flags[] = 'little_or_no_readable_text';
            }
            if ($confidence < self::MIN_CONFIDENCE) {
                $flags[] = 'low_confidence';
            }
            if ($flags !== []) {
                $flags[] = 'admin_review_required';
            }

            return [
                'status' => $flags === [] ? 'clear' : 'needs_review',
                'confidence' => $confidence,
                'flags' => $flags,
            ];
        } catch (Throwable $exception) {
            error_log('KomunidadKo OCR failed: ' . $exception->getMessage());
            return [
                'status' => 'ocr_unavailable',
                'confidence' => null,
                'flags' => ['ocr_unavailable', 'admin_review_required'],
            ];
        } finally {
            foreach ($temporaryFiles as $temporaryFile) {
                if (is_file($temporaryFile)) {
                    @unlink($temporaryFile);
                }
            }
        }
    }

    private function runCommand(array $arguments): string
    {
        $command = implode(' ', array_map(static fn (string $argument): string => escapeshellarg($argument), $arguments));
        $pipes = [];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('OCR process could not be started.');
        }
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0) {
            throw new RuntimeException(trim((string) $stderr) ?: 'OCR process failed.');
        }
        return (string) $stdout;
    }
}
