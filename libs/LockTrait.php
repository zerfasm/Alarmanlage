<?php

declare(strict_types=1);

/**
 * Sperre gegen gleichzeitige Abläufe (ab v1.9.5).
 *
 * Symcon führt Timer, Melder-Ereignisse, Bedienung aus der App und Aufrufe anderer Module
 * gleichzeitig in eigenen Threads aus. Ohne Sperre können sich zwei Abläufe gegenseitig
 * den Zustand überschreiben (z. B. Taste 1 am Telefon und der Anruftakt zur selben Zeit).
 *
 * WithLock() ist innerhalb desselben Ablaufs wiederholbar (verschachtelte Aufrufe warten nicht
 * auf sich selbst). Bekommt ein Ablauf die Sperre nicht rechtzeitig, läuft er trotzdem weiter
 * und hinterlässt eine Warnung im Meldungen-Log: Lieber ein seltener Wettlauf als ein
 * verschluckter Alarm.
 */
trait LockTrait
{
    /** Verschachtelungstiefe je Sperre in diesem Ablauf. */
    private array $lockDepth = [];

    /** Hält dieser Ablauf die Sperre gerade? */
    protected function InLock(string $name): bool
    {
        return ($this->lockDepth['Alarmanlage.' . $name . '.' . $this->InstanceID] ?? 0) > 0;
    }

    protected function WithLock(string $name, callable $work, int $waitMs = 20000)
    {
        $key = 'Alarmanlage.' . $name . '.' . $this->InstanceID;
        if (($this->lockDepth[$key] ?? 0) > 0) {
            return $work();
        }
        $entered = IPS_SemaphoreEnter($key, $waitMs);
        if (!$entered) {
            $this->LogMessage('Sperre ' . $name . ' nach ' . intdiv($waitMs, 1000) . ' s nicht frei, Ablauf läuft trotzdem weiter', KL_WARNING);
        }
        $this->lockDepth[$key] = ($this->lockDepth[$key] ?? 0) + 1;
        try {
            return $work();
        } finally {
            $this->lockDepth[$key]--;
            if ($entered) {
                IPS_SemaphoreLeave($key);
            }
        }
    }
}
