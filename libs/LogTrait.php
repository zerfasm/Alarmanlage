<?php

declare(strict_types=1);

/**
 * Ab v1.9.21: Protokolleinträge nach "LogDays" Tagen löschen (0 = nur nach Anzahl).
 * Das Modul braucht die Attribute "Log" und "LogPurged" und die Einstellung "LogDays".
 */
trait LogTrait
{
    /**
     * Ab v2.0.8: feste Schrift in jeder Zelle. Ohne Angabe nimmt der Browser je nach Ansicht mal die Schrift der
     * Visualisierung, mal seine eigene (Serifen). Nur Schriften, die auf den Geräten selbst vorhanden sind.
     */
    private function LogFont(): string
    {
        return "font-family:'Segoe UI',Roboto,Arial,sans-serif;font-size:15px;line-height:1.4;";
    }

    private function RecentLog(array $log): array
    {
        $days = $this->Cfg('LogDays');
        if ($days <= 0) {
            return $log;
        }
        $limit = time() - $days * 86400;
        return array_values(array_filter($log, fn ($row) => (int) ($row[0] ?? 0) >= $limit));
    }

    /** Höchstens einmal je Stunde nachsehen, damit alte Einträge auch ohne neue Ereignisse verschwinden. */
    private function PurgeLog(bool $force = false): void
    {
        $hour = date('YmdH');
        if (!$force && $this->ReadAttributeString('LogPurged') === $hour) {
            return;
        }
        $this->WriteAttributeString('LogPurged', $hour);
        $this->WithLock('Protokoll', function () {
            $log = json_decode($this->ReadAttributeString('Log'), true) ?: [];
            $recent = $this->RecentLog($log);
            if (count($recent) !== count($log)) {
                $this->WriteAttributeString('Log', json_encode($recent));
                $this->RenderLog();
            }
        }, 5000);
    }
}
