<?php
declare(strict_types=1);
namespace Omnigo;

/** Observations from one run. Elapsed time must not depend on wall-clock adjustments. */
final class BackupRestoreMeasurement
{
    private readonly int $startedAt;
    private readonly int $startNs;

    public function __construct()
    {
        $this->startedAt=time();
        $this->startNs=hrtime(true);
    }

    /** Only call after successful restore, using the authenticated archive's creation time. */
    public function complete(mixed $createdAt): array
    {
        $elapsed=hrtime(true)-$this->startNs;
        $completedAt=time();
        $created=null;
        if(is_string($createdAt)&&preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/D',$createdAt)){
            $date=\DateTimeImmutable::createFromFormat(DATE_ATOM,$createdAt);
            if($date&&$date->format(DATE_ATOM)===$createdAt&&$date->getTimestamp()<=$this->startedAt){
                $created=$date->getTimestamp();
            }
        }
        return [
            'startedAt'=>gmdate('c',$this->startedAt),
            'completedAt'=>gmdate('c',$completedAt),
            'restoreDurationMs'=>intdiv($elapsed,1000000),
            'backupCreatedAt'=>$created===null?null:gmdate('c',$created),
            'backupAgeAtStartSeconds'=>$created===null?null:$this->startedAt-$created,
        ];
    }
}
