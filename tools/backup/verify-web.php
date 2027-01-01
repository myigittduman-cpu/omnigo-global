<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__, 2).'/php/src/BackupStream.php';

// Authenticate all frames, including the end marker, before accepting the registry.
try {
    $archive = $argv[1] ?? '';
    if (!preg_match('/^portal-\d{8}-\d{6}-[0-9a-f]{8}\.ogbackup$/D', $archive)) throw new InvalidArgumentException();
    $key = base64_decode(trim(stream_get_contents(STDIN)), true);
    if ($key === false || strlen($key) !== 32) throw new InvalidArgumentException();
    $records = 0;
    foreach (\Omnigo\BackupStream::records($argv[2] ?? '', $key) as $record) {
        if (++$records === 1 && (($record['type'] ?? '') !== 'registry' || ($record['archive'] ?? '') !== $archive)) {
            throw new UnexpectedValueException();
        }
    }
    if (!$records) throw new UnexpectedValueException();
    echo "verified\n";
} catch (Throwable) { exit(1); }
