<?php
declare(strict_types=1);

use Omnigo\PortalMaintenance;

require dirname(__DIR__).'/src/PortalMaintenance.php';

$scheduled = 1798025610;
foreach ([-1, 0, 28799, 28800, 50399, 50400, 50401] as $delta) {
    foreach (['client', 'admin', null] as $role) {
        $expected = $role === 'client' && $delta >= 0 && $delta < 50400 ? $scheduled : null;
        if (PortalMaintenance::customerWindow($role, $scheduled + $delta) !== $expected) {
            throw new RuntimeException('Invalid customer maintenance window.');
        }
    }
}
$customer = PortalMaintenance::customerStatus($scheduled);
if (!$customer['active'] || !$customer['customerScreen'] || $customer['allowLogin']
    || $customer['startedAt'] !== $scheduled * 1000 || $customer['endsAt'] !== 1798076010000) {
    throw new RuntimeException('Unexpected extended maintenance deadline.');
}
$start = 1797768000;
$end = $start + 28800;
foreach ([[$start - 1, null], [$start, $start], [$end - 1, $start], [$end, null], [$end + 1, null]] as [$now, $expected]) {
    $active = PortalMaintenance::activeStart($start, $now);
    $state = PortalMaintenance::status($active);
    if ($active !== $expected || $state['active'] !== ($expected !== null)
        || $state['endsAt'] !== ($expected === null ? null : $end * 1000)) {
        throw new RuntimeException('Unexpected maintenance window at '.$now);
    }
}
foreach ([null, false, 0, -1, '123', []] as $invalid) {
    if (PortalMaintenance::activeStart($invalid, $start) !== null) throw new RuntimeException('Invalid start accepted.');
}
foreach ([
    ['admin', 'yigit.duman', true],
    ['admin', 'other', false],
    ['client', 'yigit.duman', false],
    ['client', 'other', false],
] as [$role, $username, $expected]) {
    $allowed = PortalMaintenance::allows(compact('role', 'username'));
    if ($allowed !== $expected || PortalMaintenance::status($start, $allowed)['active'] === $expected) {
        throw new RuntimeException('Unexpected maintenance permission.');
    }
}
$notice = PortalMaintenance::announcement($start);
if ($notice['nonce'] !== 'omnigo-maintenance-'.$start || !str_contains($notice['text'], '8 saatlik')
    || !str_contains($notice['text'], '20.12.2026 23:00')) throw new RuntimeException('Incorrect maintenance announcement.');
echo "Maintenance timing and access checks passed.\n";
