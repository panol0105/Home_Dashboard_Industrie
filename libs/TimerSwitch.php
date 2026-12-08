<?php

declare(strict_types=1);

/**
 * Zeitschaltuhr ein/aus (ab Version 4.3)
 *
 * Variable „Zeitschaltuhr aktiv“ (~Switch, schaltbar, auch für Ereignisse und Skripte).
 * Aus = alle Schaltzeiten pausiert; sie bleiben gespeichert. Verpasste Zeiten werden nicht nachgeholt.
 * Nach dem Update ist die Zeitschaltuhr eingeschaltet (Verhalten wie bisher).
 */
trait TimerSwitch
{
    protected function timerSwitchSetup(): void
    {
        $new = !@$this->GetIDForIdent('TimerActive');
        $this->RegisterVariableBoolean('TimerActive', 'Zeitschaltuhr aktiv', '~Switch', 90);
        $this->EnableAction('TimerActive');
        if ($new) {
            $this->SetValue('TimerActive', true);
        }
    }

    protected function timersOn(): bool
    {
        return !$this->timerSwitchID() || (bool)$this->GetValue('TimerActive');
    }

    protected function timerSwitchID(): int
    {
        return (int)@$this->GetIDForIdent('TimerActive');
    }

    // true, wenn die Aktion zur Zeitschaltuhr gehörte
    protected function timerSwitchAction(string $ident, $value): bool
    {
        if ($ident !== 'TimerActive' && $ident !== 'timerActive') {
            return false;
        }
        $on = is_string($value) ? in_array(strtolower($value), ['1', 'true', 'on'], true) : (bool)$value;
        if ($this->timerSwitchID()) {
            $this->SetValue('TimerActive', $on);
        }
        $this->SendDebug('Zeitschaltuhr', $on ? 'aktiv' : 'pausiert', 0);
        $this->timerSwitchChanged($on);
        $this->push();
        return true;
    }

    // Erweiterungspunkt (Klima-Gruppe schaltet ihre Geräte mit)
    protected function timerSwitchChanged(bool $on): void
    {
    }
}
