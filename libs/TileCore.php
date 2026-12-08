<?php

declare(strict_types=1);

/**
 * Gemeinsame Grundlage aller Kacheln: Aktualisierungen zuverlässig und sparsam an die Visualisierung senden.
 *
 * - Bündeln: Kommen viele Änderungen kurz hintereinander (z. B. „Alle aus“ mit 20 Rückmeldungen oder
 *   Zähler, die jede Sekunde melden), wird höchstens alle tileInterval() Sekunden gesendet.
 *   Die erste Änderung geht sofort raus, alle weiteren werden gesammelt und gemeinsam nachgeschickt.
 * - Doppeltes weglassen: Ist der neue Zustand gleich dem zuletzt gesendeten (z. B. zyklische
 *   Statusmeldungen vom Bus), wird nichts gesendet.
 * - Reihenfolge: Ein Semaphor verhindert, dass ein älterer Zustand einen neueren überholt,
 *   wenn mehrere Meldungen gleichzeitig verarbeitet werden.
 * - JSON: Ungültige Zeichen (z. B. aus KNX-Texten) werden ersetzt, statt die Kachel leer zu lassen.
 * - Fehler in der Kachel (JavaScript) erscheinen im Debug-Fenster der Instanz und höchstens einmal
 *   pro Stunde im Meldungsfenster von Symcon.
 *
 * Verwendung: tileRegister() in Create(), tileAction() als erste Zeile in RequestAction(),
 * $this->push() statt UpdateVisualizationValue(). Die Klasse liefert buildState(): string.
 */
trait TileCore
{
    protected function tileRegister(): void
    {
        $this->RegisterTimer('TilePush', 0, 'IPS_RequestAction($_IPS["TARGET"], "tile_push", 0);');
    }

    // Mindestabstand zwischen zwei Kachel-Updates in Sekunden
    protected function tileInterval(): float
    {
        return 0.3;
    }

    // Kachel aktualisieren (gebündelt, ohne Wiederholungen)
    protected function push(): void
    {
        $now = microtime(true);
        $wait = $this->tileInterval() - ($now - (float)$this->GetBuffer('TileLast'));
        if ($wait > 0) {
            if ($this->GetBuffer('TileDue') === '') {
                $this->SetBuffer('TileDue', '1');
                $this->SetTimerInterval('TilePush', max(50, (int)ceil($wait * 1000)));
            }
            return;
        }
        $this->tileSend();
    }

    protected function tileSend(bool $force = false): void
    {
        $this->SetTimerInterval('TilePush', 0);
        $this->SetBuffer('TileDue', '');
        $sem = 'Tile.' . $this->InstanceID;
        $locked = IPS_SemaphoreEnter($sem, 2000);
        try {
            $this->SetBuffer('TileLast', (string)microtime(true));
            $json = $this->buildState();
            // „now“ (Uhrzeit des Servers) ändert sich immer – für den Vergleich weglassen
            $hash = md5((string)preg_replace('/"now":\d+/', '', $json));
            if (!$force && $hash === $this->GetBuffer('TileHash')) {
                return;
            }
            $this->SetBuffer('TileHash', $hash);
            $this->UpdateVisualizationValue($json);
            $this->SendDebug('Kachel', strlen($json) . ' Byte gesendet', 0);
        } finally {
            if ($locked) {
                IPS_SemaphoreLeave($sem);
            }
        }
    }

    // Als erste Zeile in RequestAction aufrufen: true = von der Grundlage erledigt
    protected function tileAction(string $ident, $value): bool
    {
        switch ($ident) {
            case 'tile_push':
                $this->tileSend();
                return true;
            case 'tile_error':
                $msg = mb_substr(trim((string)$value), 0, 300);
                $this->SendDebug('Kachel-Fehler', $msg, 0);
                $seen = json_decode($this->GetBuffer('TileErrors') ?: '{}', true) ?: [];
                $key = md5($msg);
                if (time() - (int)($seen[$key] ?? 0) > 3600) {
                    $seen[$key] = time();
                    $this->SetBuffer('TileErrors', json_encode(array_slice($seen, -20, null, true)));
                    $this->LogMessage('Fehler in der Kachel: ' . $msg, KL_WARNING);
                }
                return true;
        }
        return false;
    }

    // JSON, das auch bei ungültigen Zeichen funktioniert
    protected function tileJson($data): string
    {
        $json = json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return $json === false ? '{}' : $json;
    }

    // Erstes Bild der Kachel: HTML + Schrift + Anfangszustand
    protected function tileHtml(string $file): string
    {
        $html = (string)@file_get_contents($file);
        return $this->tileFontCss() . $html . '<script>handleMessage(' . json_encode($this->buildState()) . ');</script>';
    }
}
