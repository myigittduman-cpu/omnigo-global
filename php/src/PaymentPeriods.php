<?php
declare(strict_types=1);
namespace Omnigo;

final class PaymentPeriods
{
    public static function containing(string $anchor, string $date): array
    {
        $target = new \DateTimeImmutable($date, new \DateTimeZone('Europe/Istanbul'));
        $day = (int)$target->format('j');
        $first = $day < 10 ? 1 : ($day < 20 ? 10 : 20);
        $start = $target->setDate((int)$target->format('Y'),(int)$target->format('n'),$first);
        $end = match($first) {
            1 => $start->modify('+8 days'),
            10 => $start->modify('+9 days'),
            20 => $start->modify('last day of this month'),
        };
        return ['start'=>$start->format('Y-m-d'), 'end'=>$end->format('Y-m-d')];
    }

    public static function schedule(array $forecastDates, array $paymentDates, string $from, string $to,
        string $today, string $selected): array
    {
        $dates = array_values(array_unique([...$forecastDates, ...$paymentDates]));
        sort($dates);
        sort($forecastDates);
        $focus = $today >= $from && $today <= $to ? $today : $from;
        if ($focus === $from && $today !== $from) {
            foreach ($dates as $date) {
                if ($date >= $from && $date <= $to) { $focus = $date; break; }
            }
        }
        $anchor = $selected ?: ($forecastDates[0] ?? $today);
        $active = self::containing($anchor, $focus);
        $current = $selected ? self::containing($anchor, $selected) : $active;
        $periods = [$active['start']=>$active, $current['start']=>$current];
        foreach ($dates as $date) {
            $period = self::containing($anchor, $date);
            $periods[$period['start']] = $period;
        }
        unset($periods[$active['start']]);
        $past = array_filter($periods, static fn(array $period): bool => $period['start'] < $active['start']);
        $future = array_filter($periods, static fn(array $period): bool => $period['start'] > $active['start']);
        if ($past) {
            $earliest = min(array_keys($past));
            $previous = static fn(array $period):array => self::containing('',(new \DateTimeImmutable($period['start']))->modify('-1 day')->format('Y-m-d'));
            for ($cursor = $previous($active); $cursor['start'] >= $earliest; $cursor = $previous($cursor)) {
                $past[$cursor['start']] = $cursor;
            }
        }
        if ($future) {
            $latest = max(array_keys($future));
            $next = static fn(array $period):array => self::containing('',(new \DateTimeImmutable($period['end']))->modify('+1 day')->format('Y-m-d'));
            for ($cursor = $next($active); $cursor['start'] <= $latest; $cursor = $next($cursor)) {
                $future[$cursor['start']] = $cursor;
            }
        }
        krsort($past);
        ksort($future);
        return [$current, [$active, ...array_values($past), ...array_values($future)]];
    }
}
