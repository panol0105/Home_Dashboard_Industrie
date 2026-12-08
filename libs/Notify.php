<?php

declare(strict_types=1);

/**
 * Push-Benachrichtigung über die Kachel-Visualisierung (VISU_PostNotification).
 * Tippen auf die Benachrichtigung öffnet die Kachel dieser Instanz.
 */
trait Notify
{
    protected function notify(int $visu, string $title, string $text, string $type = 'Warning'): bool
    {
        if ($visu <= 0 || !IPS_InstanceExists($visu) || !function_exists('VISU_PostNotification')) {
            return false;
        }
        try {
            VISU_PostNotification($visu, $title, $text, $type, $this->InstanceID);
            $this->SendDebug('Benachrichtigung', $title . ': ' . $text, 0);
            return true;
        } catch (Throwable $e) {
            $this->LogMessage('Benachrichtigung fehlgeschlagen: ' . $e->getMessage(), KL_WARNING);
            return false;
        }
    }

    // Statusvariable nur schreiben, wenn sich der Wert ändert (schont Archiv und Ereignisse)
    protected function setIfChanged(string $ident, $value): void
    {
        if (@$this->GetIDForIdent($ident) && $this->GetValue($ident) !== $value) {
            $this->SetValue($ident, $value);
        }
    }
}
