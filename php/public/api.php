<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/StoreReviewGateway.php';
\Omnigo\StoreReviewGateway::dispatch(dirname(__DIR__));
require dirname(__DIR__).'/bootstrap.php';
try {
    $configPath = getenv('OMNIGO_CONFIG') ?: dirname(__DIR__).'/config.php';
    if (!is_file($configPath)) \Omnigo\Http::fail(503,'Portal kurulum hazırlığı devam ediyor.');
    $config = \Omnigo\PortalConfiguration::load($configPath);
    $config = \Omnigo\PortalAccess::configure($config, $_SERVER['HTTP_HOST'] ?? '');
    if (parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)==='/api/cicek-panel-worker') {
        \Omnigo\Http::protect($config);
        if (!empty($config['store_review']) || ($config['portal_role'] ?? null) !== 'admin'
            || \Omnigo\PortalMaintenance::startedAt() !== null) {
            \Omnigo\Http::fail(403,'Erişim reddedildi.');
        }
        \Omnigo\CicekPayoutPanel::handle(new \Omnigo\Database($config['database']));
    }
    if (parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)==='/api/idefix-panel-worker') {
        \Omnigo\Http::protect($config);
        if (!empty($config['store_review']) || ($config['portal_role'] ?? null) !== 'admin'
            || \Omnigo\PortalMaintenance::startedAt() !== null) {
            \Omnigo\Http::fail(403,'Erişim reddedildi.');
        }
        \Omnigo\IdefixPanelWorker::handle(new \Omnigo\Database($config['database']));
    }
    if (parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)==='/api/vizyona-payout-worker') {
        \Omnigo\Http::protect($config);
        if (!empty($config['store_review']) || ($config['portal_role'] ?? null) !== 'admin'
            || \Omnigo\PortalMaintenance::startedAt() !== null) {
            \Omnigo\Http::fail(403,'Erişim reddedildi.');
        }
        \Omnigo\VizyonaPayoutWorker::handle(new \Omnigo\Database($config['database']));
    }
    if (parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)==='/api/workers/fiesta-ptt') {
        \Omnigo\Http::protect($config);
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !empty($config['store_review'])
            || ($config['portal_role'] ?? null) !== 'admin' || \Omnigo\PortalMaintenance::startedAt() !== null) {
            \Omnigo\Http::fail(403, 'Erişim reddedildi.');
        }
        \Omnigo\FiestaPttWorker::handle(new \Omnigo\Database($config['database']));
    }
    (new \Omnigo\Application(new \Omnigo\Database($config['database']),$config))->handle(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH),$_SERVER['REQUEST_METHOD']);
} catch (\Omnigo\HttpError $error) {
    \Omnigo\Http::json(['error'=>$error->getMessage()],$error->getCode());
} catch (\Throwable $error) {
    error_log('Omnigo portal: '.get_class($error).' code='.$error->getCode());
    \Omnigo\Http::json(['error'=>'İşlem tamamlanamadı. Lütfen tekrar deneyin.'],500);
}
