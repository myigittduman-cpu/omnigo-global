<?php
declare(strict_types=1);

use Omnigo\{Database, FiestaPttIngest, HttpError, IntegrationVault};

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors', '0');
try {
    require_once dirname(__DIR__).'/bootstrap.php';
    // A forced command can use both modes without forwarding shell arguments.
    if ($argc === 2 && $argv[1] === '--config') $raw = '{"mode":"config"}';
    elseif ($argc === 1) $raw = stream_get_contents(STDIN, 24001);
    else throw new InvalidArgumentException();
    if ($raw === false || strlen($raw) > 24000) throw new InvalidArgumentException();
    $input = json_decode($raw, false, 8, JSON_THROW_ON_ERROR);
    if (!$input instanceof stdClass) throw new InvalidArgumentException();
    $config = require (getenv('OMNIGO_CONFIG') ?: dirname(__DIR__).'/config.php');
    $db = new Database($config['database']);
    $ingest = new FiestaPttIngest($db, new IntegrationVault($db, dirname(__DIR__).'/storage/backup.key'));
    $result = (array)$input === ['mode'=>'config'] ? $ingest->config() : $ingest->receive((array)$input);
    echo json_encode($result, JSON_THROW_ON_ERROR)."\n";
} catch (InvalidArgumentException|JsonException|HttpError $error) {
    fwrite(STDERR, "rejected\n");
    exit(2);
} catch (Throwable $error) {
    fwrite(STDERR, "unavailable\n");
    exit(1);
}
