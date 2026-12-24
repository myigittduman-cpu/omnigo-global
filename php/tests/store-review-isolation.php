<?php
declare(strict_types=1);

use Omnigo\HttpError;
use Omnigo\PortalAccess;
use Omnigo\StoreReviewGateway;
use Omnigo\StoreReviewPolicy;

require dirname(__DIR__).'/bootstrap.php';

// Synthetic routing and policy checks only. No credentials, API calls or live database.
$review = ['accounts' => ['review@example.invalid'], 'store_review' => true];
$cookie = [StoreReviewGateway::COOKIE => '1'];
$ordinary = 'test@example.invalid';
$sample = '  REVIEW@example.invalid ';
foreach ([
    [['email' => $sample], true],
    [['identifier' => $sample, 'loginType' => 'auto'], true],
    [['identifier' => $sample, 'email' => $ordinary], true],
    [['identifier' => $ordinary, 'email' => $sample], true],
    [['identifier' => $ordinary], false],
    [['email' => $ordinary], false],
    [['email' => [$sample]], false],
    [null, false],
] as [$body, $expected]) {
    foreach ([[], $cookie] as $cookies) {
        if (StoreReviewGateway::selects($review, '/api/login', 'POST', $body, $cookies) !== $expected) {
            throw new RuntimeException('Login routing does not isolate review identities.');
        }
    }
}
foreach (['admin', 'client'] as $role) {
    $portal = ['portal_role' => $role];
    if (PortalAccess::cookieName($review + $portal) === PortalAccess::cookieName($portal)) {
        throw new RuntimeException('Review and live session namespaces overlap.');
    }
}
foreach (['/api/orders', '/api/delivery/orders', '/api/dashboard'] as $route) {
    if (!StoreReviewGateway::selects($review, $route, 'GET', null, $cookie)
        || StoreReviewGateway::selects($review, $route, 'GET', null, [])) {
        throw new RuntimeException('Unexpected session routing for '.$route);
    }
}
foreach (['/api/setup', '/api/integrations/example', '/api/inbox/messages', '/api/push/register', '/api/password/reset'] as $route) {
    StoreReviewPolicy::protect([], $route, 'POST');
    try {
        StoreReviewPolicy::protect($review, $route, 'POST');
        throw new RuntimeException('Review policy allowed '.$route);
    } catch (HttpError $error) {
        if ($error->getCode() !== 409) throw $error;
    }
}
echo "Review routing, session isolation and external service restrictions passed.\n";
