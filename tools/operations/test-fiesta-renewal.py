"""Run without a seller session or network."""
import runpy
from pathlib import Path

watch = runpy.run_path(str(Path(__file__).with_name('fiesta-renewal.py')))
base = watch['BASE']
start = 'attempt-started'
clear = 'marker-cleared'


def verify(expected, *codes, duration=400, healthy=True):
    rows = [(base + (index + 1) * 5, code, 'a') for index, code in enumerate(codes)]
    actual = watch['outcome'](rows, base + duration, healthy)[0]
    if actual != expected:
        raise AssertionError((expected, actual))


verify('waiting', 'updated')
verify('waiting', start, duration=30)
verify('waiting', 'seller-timeout', 'updated')
verify('renewed', start, clear, 'updated')
verify('renewed', start, clear, 'updated', 'viewer', 'updated')
verify('verification', start, 'seller-verification-required', 'seller-login', 'viewer', clear, 'updated')
verify('login', start, 'seller-login-pending')
verify('login', 'seller-login-rejected')
verify('profile', 'seller-autofill-unavailable')
verify('profile', 'wrong-seller')
verify('interrupted', start, 'viewer', clear, 'updated')
verify('interrupted', start, clear, 'boundary', 'updated')
verify('interrupted', start, 'updated')
verify('interrupted', clear, 'updated')
verify('receipt', start, clear, 'portal')
verify('receipt', start, clear)
verify('report', 'unverified')
verify('stale', duration=2200)
verify('observer', duration=1300, healthy=False)
for when, monitor in [(8, 'b'), (200, 'a')]:
    history = [(base+1, start, 'a'), (base+when, clear, monitor), (base+when+1, 'updated', None)]
    if watch['outcome'](history, base+300, True)[0] != 'interrupted':
        raise AssertionError('Timing or session mismatch')
print('21 renewal event cases passed')
