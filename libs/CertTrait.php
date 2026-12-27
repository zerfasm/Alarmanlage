<?php

declare(strict_types=1);

/**
 * Zertifikat eines Geräts im Heimnetz merken und bei jeder Verbindung vergleichen (ab v1.9.21).
 *
 * UniFi-Controller und Kameras haben meist ein selbst erstelltes Zertifikat, das keine öffentliche Stelle
 * bestätigt. Deshalb wird es einmal auf Knopfdruck gelesen (ohne Zugangsdaten zu senden) und der Fingerabdruck
 * des öffentlichen Schlüssels gespeichert. cURL vergleicht ihn beim Verbindungsaufbau, also bevor Zugangsdaten
 * gesendet werden, und bricht bei einem anderen Zertifikat ab. Ohne gespeicherten Fingerabdruck bleibt es wie
 * bisher, das Formular warnt dann. Das Modul braucht das Attribut "CertPins".
 */
trait CertTrait
{
    /** "host:port" einer https-Adresse, sonst ''. */
    private function CertHost(string $url): string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])) {
            return '';
        }
        return strtolower((string) $parts['host']) . ':' . (int) ($parts['port'] ?? 443);
    }

    /** Gespeicherte Fingerabdrücke: "host:port" => [Schlüssel-Hash (base64), Zertifikat SHA-256, Zeitpunkt]. */
    private function CertPins(): array
    {
        $pins = json_decode($this->ReadAttributeString('CertPins'), true);
        return is_array($pins) ? $pins : [];
    }

    /** cURL-Optionen für den Vergleich, leer ohne gespeicherten Fingerabdruck. */
    private function CertOptions(string $url): array
    {
        $pin = $this->CertPins()[$this->CertHost($url)][0] ?? '';
        return $pin !== '' ? [CURLOPT_PINNEDPUBLICKEY => 'sha256//' . $pin] : [];
    }

    /** Passt das Zertifikat nicht zum gespeicherten Fingerabdruck? (cURL-Fehler 90) */
    private function CertMismatch(int $errno): bool
    {
        return $errno === 90;
    }

    private function CertMismatchText(): string
    {
        return 'Zertifikat passt nicht zum gespeicherten Fingerabdruck, es wurden keine Zugangsdaten gesendet. Hast du das Gerät erneuert oder aktualisiert, den Fingerabdruck im Formular neu speichern';
    }

    /** Zertifikat lesen (ohne Zugangsdaten): [Schlüssel-Hash, Zertifikat SHA-256] oder null. */
    private function ReadCertificate(string $url): ?array
    {
        $ch = curl_init('https://' . $this->CertHost($url) . '/');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_NOBODY         => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_CERTINFO       => true
        ]);
        curl_exec($ch);
        $chain = curl_getinfo($ch, CURLINFO_CERTINFO);
        curl_close($ch);
        $pem = is_array($chain) ? (string) ($chain[0]['Cert'] ?? '') : '';
        $key = $pem !== '' ? @openssl_pkey_get_public($pem) : false;
        $details = $key !== false ? openssl_pkey_get_details($key) : false;
        if (!is_array($details)) {
            return null;
        }
        $der = base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', (string) $details['key']));
        return [base64_encode(hash('sha256', $der, true)), strtoupper((string) openssl_x509_fingerprint($pem, 'sha256'))];
    }

    /** Fingerabdrücke der angegebenen https-Adressen lesen und speichern. Ergebnis: Text für das Formular. */
    private function StoreCertificates(array $urls): string
    {
        $pins = [];
        $lines = [];
        $old = $this->CertPins();
        foreach ($urls as $url) {
            $host = $this->CertHost($url);
            if ($host === '' || isset($pins[$host])) {
                continue;
            }
            $cert = $this->ReadCertificate($url);
            if ($cert === null) {
                $lines[] = $host . ': Zertifikat nicht lesbar (Gerät erreichbar?). Nichts geändert.';
                if (isset($old[$host])) {
                    $pins[$host] = $old[$host];
                }
                continue;
            }
            $pins[$host] = [$cert[0], $cert[1], time()];
            $lines[] = $host . ': gespeichert. Fingerabdruck (SHA-256): ' . implode(':', str_split($cert[1], 2));
        }
        if (count($lines) === 0) {
            return 'Keine https-Adresse eingetragen, es gibt kein Zertifikat zu speichern.';
        }
        $this->WriteAttributeString('CertPins', json_encode((object) $pins));
        return implode("\n", $lines) . "\nVergleiche den Fingerabdruck einmal mit dem, den dein Browser beim Öffnen des Geräts unter „Zertifikat“ anzeigt.";
    }

    /** Hinweis für das Formular: gespeichert oder Warnung. */
    private function CertText(array $urls): string
    {
        $pins = $this->CertPins();
        $lines = [];
        foreach ($urls as $url) {
            $host = $this->CertHost($url);
            if ($host === '') {
                continue;
            }
            $lines[$host] = isset($pins[$host])
                ? 'Zertifikat von ' . $host . ' ist gespeichert (seit ' . date('d.m.Y', (int) $pins[$host][2]) . ') und wird vor dem Senden der Zugangsdaten verglichen.'
                : 'ACHTUNG: Für ' . $host . ' ist kein Fingerabdruck gespeichert. Das Zertifikat wird nicht geprüft, Zugangsdaten könnten an ein falsches Gerät gehen. Bitte „Fingerabdruck speichern“ drücken.';
        }
        return implode("\n\n", $lines);
    }
}
