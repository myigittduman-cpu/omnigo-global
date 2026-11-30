<?php
declare(strict_types=1);
namespace Omnigo;

final class PaymentPeriods
{
    public static function containing(string $anchor, string $date): array
    {
        $target = new \DateTimeImmutable($date, new \DateTimeZone('Europe/Istanbul'));
        $day = 1 + intdiv(min(20,(int)$target->format('j')-1),10)*10;
        $start = $target->modify('first day of this month')->setTime(0,0)->modify('+'.($day-1).' days');
        $end = $day===21 ? $start->modify('last day of this month') : $start->modify('+9 days');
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
            $previous = static fn(string $start):array => self::containing('',(new \DateTimeImmutable($start))->modify('-1 day')->format('Y-m-d'));
            for ($cursor = $previous($active['start']); $cursor['start'] >= $earliest; $cursor = $previous($cursor['start'])) {
                $past[$cursor['start']] = $cursor;
            }
        }
        krsort($past);
        ksort($future);
        return [$current, [$active, ...array_values($past), ...array_values($future)]];
    }
}
