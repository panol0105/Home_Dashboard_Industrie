<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/KnxAuto.php';
require_once __DIR__ . '/../libs/TileFont.php';
require_once __DIR__ . '/../libs/TileCore.php';
require_once __DIR__ . '/../libs/Notify.php';

/**
 * Energie-Dashboard für Einfamilienhaus und Gewerbe/Industrie.
 *
 * Quellen (je Variable aus beliebiger Einbindung – Modbus, Wechselrichter, Zähler, KNX – oder KNX-Gruppenadresse):
 *   Netz (Pflicht), PV (eine oder mehrere), Batteriespeicher, Verbraucher (Wallbox, Wärmepumpe, Heizstab, sonstige).
 *
 * Ablauf:
 *   - Live-Werte (Leistung) kommen bei jeder Änderung, gebündelt alle paar Sekunden an die Kachel.
 *   - Alle 10 s wird abgerechnet: Zählerstände (bevorzugt) oder Leistung × Zeit ergeben die Energie je Fluss.
 *     Daraus entstehen eigene Zähler (kWh) – Netzbezug, Einspeisung, PV, Verbrauch, Speicher, je Verbraucher –,
 *     die im Archiv als Zähler gespeichert werden. Sie sind auch in Symcon selbst nutzbar.
 *   - Verläufe (Tag/Woche/Monat/Jahr) kommen aus dem Archiv dieser Zähler.
 *   - Gewerbe: Viertelstunden-Leistungsmittel aus dem Netzbezug, Prognose, Monatsspitze, Warnung bei drohender Lastspitze.
 */
class EnergieDashboard extends IPSModule
{
    use KnxAuto;
    use TileFont;
    use TileCore;
    use Notify;

    private const ARCHIVE = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';
    private const TICK = 10;                 // Abrechnung alle 10 s
    private const FLUSH = 300;               // Zähler alle 5 min ins Archiv
    private const KINDS = ['wallbox' => 'Wallbox', 'heatpump' => 'Wärmepumpe', 'heater' => 'Heizstab', 'other' => 'Verbraucher'];
    private const STALE_POWER = 3600;        // Hinweis, wenn eine Leistung länger nicht gemeldet wurde
    private const STALE_COUNTER = 86400;     // … ein Zähler

    public function Create()
    {
        parent::Create();
        $this->tileRegister();
        $this->RegisterPropertyInteger('SiteType', 0);            // 0 = Einfamilienhaus, 1 = Gewerbe / Industrie
        $this->RegisterPropertyInteger('KnxGateway', 0);
        // Netz
        $this->RegisterPropertyInteger('GridPowerID', 0);
        $this->RegisterPropertyString('GA_GridPower', '');
        $this->RegisterPropertyInteger('GridSign', 0);            // 0 = Bezug positiv, 1 = Einspeisung positiv
        $this->RegisterPropertyInteger('GridImportID', 0);
        $this->RegisterPropertyString('GA_GridImport', '');
        $this->RegisterPropertyInteger('GridExportID', 0);
        $this->RegisterPropertyString('GA_GridExport', '');
        $this->RegisterPropertyInteger('GridPowerUnit', 0);       // 0 = automatisch, 1 = W, 2 = kW
        $this->RegisterPropertyInteger('GridEnergyUnit', 0);      // 0 = automatisch, 1 = Wh, 2 = kWh
        // PV und Verbraucher (Listen)
        $this->RegisterPropertyString('PV', '[]');
        $this->RegisterPropertyString('Loads', '[]');
        // Speicher
        $this->RegisterPropertyInteger('BatPowerID', 0);
        $this->RegisterPropertyString('GA_BatPower', '');
        $this->RegisterPropertyInteger('BatSign', 0);             // 0 = Laden positiv, 1 = Entladen positiv
        $this->RegisterPropertyInteger('BatSocID', 0);
        $this->RegisterPropertyString('GA_BatSoc', '');
        $this->RegisterPropertyInteger('BatPowerUnit', 0);
        // Kosten und Lastspitze
        $this->RegisterPropertyFloat('PriceImport', 0.0);         // ct/kWh, 0 = keine Kosten anzeigen
        $this->RegisterPropertyFloat('PriceExport', 0.0);         // ct/kWh
        $this->RegisterPropertyFloat('PricePower', 0.0);          // €/kW und Jahr (Leistungspreis)
        $this->RegisterPropertyFloat('PeakLimit', 0.0);           // kW, 0 = keine Lastspitzen-Überwachung
        $this->RegisterPropertyInteger('PeakWarnPct', 90);
        $this->RegisterPropertyInteger('NotifyVisu', 0);
        // Darstellung
        $this->RegisterPropertyFloat('UpdateInterval', 2.0);
        $this->RegisterPropertyBoolean('Animate', true);
        $this->RegisterPropertyBoolean('Archive', true);
        $this->RegisterAttributeString('KnxHash', '');
        $this->RegisterAttributeString('Last', '');                // letzte Zählerstände (übersteht Neustarts)
        $this->RegisterAttributeString('Day', '');                 // Summen des laufenden Tages
        $this->RegisterAttributeString('PeakHist', '{}');          // Monatsspitzen: "2026-11" => [kW, Zeitpunkt]
        $this->RegisterTimer('Tick', 0, 'IPS_RequestAction($_IPS["TARGET"], "tick", 0);');
        $this->profiles();
        $this->SetVisualizationType(1);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->profiles();
        foreach ($this->GetMessageList() as $id => $msgs) {
            foreach ($msgs as $m) {
                $this->UnregisterMessage($id, $m);
            }
        }
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        // KNX-Gruppenadressen -> Instanzen
        $wanted = $this->knxWanted();
        $gw = $this->ReadPropertyInteger('KnxGateway');
        $hash = $this->knxHash($wanted, $gw);
        $errors = [];
        if ($hash !== $this->ReadAttributeString('KnxHash')) {
            $errors = $this->knxSync($wanted, $gw);
            $this->WriteAttributeString('KnxHash', $errors ? '' : $hash);
        }
        $this->variables();
        // Live-Werte beobachten (Zähler werden in der Abrechnung gelesen)
        foreach ($this->powerIDs() as $id) {
            $this->RegisterMessage($id, VM_UPDATE);
        }
        $this->SetBuffer('TickState', '');
        $this->SetBuffer('Sync', '');
        $this->SetBuffer('Debt', '');
        $this->SetBuffer('Hist', '');
        $this->SetTimerInterval('Tick', self::TICK * 1000);
        $src = $this->sources();
        $this->SetStatus($errors ? 201 : (($src['grid']['p'] || $src['grid']['imp']) ? 102 : 203));
        $this->tick();
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message == IPS_KERNELSTARTED) {
            $this->ApplyChanges();
        } elseif ($Message == VM_UPDATE) {
            $this->push();
        }
    }

    protected function tileInterval(): float
    {
        return max(0.5, $this->ReadPropertyFloat('UpdateInterval'));
    }

    public function GetConfigurationForm()
    {
        $unitP = [['caption' => 'automatisch', 'value' => 0], ['caption' => 'W', 'value' => 1], ['caption' => 'kW', 'value' => 2]];
        $unitE = [['caption' => 'automatisch', 'value' => 0], ['caption' => 'Wh', 'value' => 1], ['caption' => 'kWh', 'value' => 2]];
        $row = fn(string $name, string $caption, $add, array $edit, string $width = '170px') => ['caption' => $caption, 'name' => $name, 'width' => $width, 'add' => $add, 'edit' => $edit];
        return json_encode([
            'status'   => [
                ['code' => 102, 'icon' => 'active', 'caption' => 'Aktiv'],
                ['code' => 201, 'icon' => 'error', 'caption' => 'KNX: Gruppenadressen prüfen bzw. KNX-Gateway auswählen'],
                ['code' => 203, 'icon' => 'inactive', 'caption' => 'Bitte mindestens den Netzanschluss eintragen (Leistung oder Zähler)']
            ],
            'elements' => [
                ['type' => 'Select', 'name' => 'SiteType', 'caption' => 'Gebäude', 'options' => [
                    ['caption' => 'Einfamilienhaus', 'value' => 0], ['caption' => 'Gewerbe / Industrie', 'value' => 1]]],
                ['type' => 'Label', 'caption' => 'Je Wert entweder eine vorhandene Variable wählen (z. B. von Wechselrichter, Zähler, Modbus) oder eine KNX-Gruppenadresse eintragen. Einheiten werden am Profil erkannt.'],
                ['type' => 'ExpansionPanel', 'caption' => 'Netzanschluss (Pflicht)', 'expanded' => true, 'items' => [
                    ['type' => 'RowLayout', 'items' => [
                        ['type' => 'SelectVariable', 'name' => 'GridPowerID', 'caption' => 'Leistung'],
                        ['type' => 'ValidationTextBox', 'name' => 'GA_GridPower', 'caption' => 'oder GA (14.056 W)'],
                        ['type' => 'Select', 'name' => 'GridPowerUnit', 'caption' => 'Einheit', 'options' => $unitP]]],
                    ['type' => 'Select', 'name' => 'GridSign', 'caption' => 'Vorzeichen der Leistung', 'options' => [
                        ['caption' => 'Bezug positiv, Einspeisung negativ', 'value' => 0], ['caption' => 'Einspeisung positiv, Bezug negativ', 'value' => 1]]],
                    ['type' => 'RowLayout', 'items' => [
                        ['type' => 'SelectVariable', 'name' => 'GridImportID', 'caption' => 'Zähler Bezug (optional)'],
                        ['type' => 'ValidationTextBox', 'name' => 'GA_GridImport', 'caption' => 'oder GA (13.013 kWh)']]],
                    ['type' => 'RowLayout', 'items' => [
                        ['type' => 'SelectVariable', 'name' => 'GridExportID', 'caption' => 'Zähler Einspeisung (optional)'],
                        ['type' => 'ValidationTextBox', 'name' => 'GA_GridExport', 'caption' => 'oder GA (13.013 kWh)'],
                        ['type' => 'Select', 'name' => 'GridEnergyUnit', 'caption' => 'Einheit', 'options' => $unitE]]],
                    ['type' => 'Label', 'caption' => 'Ohne Zähler wird die Energie aus der Leistung berechnet. Mit Zählern ist sie genauer.']
                ]],
                ['type' => 'ExpansionPanel', 'caption' => 'PV-Anlage (optional, auch mehrere Wechselrichter)', 'items' => [
                    ['type' => 'List', 'name' => 'PV', 'add' => true, 'delete' => true, 'rowCount' => 3, 'columns' => [
                        $row('Name', 'Name', 'PV', ['type' => 'ValidationTextBox'], '140px'),
                        $row('PowerID', 'Leistung', 0, ['type' => 'SelectVariable']),
                        $row('GA_Power', 'oder GA (14.056 W)', '', ['type' => 'ValidationTextBox'], '150px'),
                        $row('EnergyID', 'Zähler (optional)', 0, ['type' => 'SelectVariable']),
                        $row('GA_Energy', 'oder GA (13.013 kWh)', '', ['type' => 'ValidationTextBox'], '160px'),
                        $row('PowerUnit', 'Einheit Leistung', 0, ['type' => 'Select', 'options' => $unitP], '130px'),
                        $row('EnergyUnit', 'Einheit Zähler', 0, ['type' => 'Select', 'options' => $unitE], 'auto')
                    ]]
                ]],
                ['type' => 'ExpansionPanel', 'caption' => 'Batteriespeicher (optional)', 'items' => [
                    ['type' => 'RowLayout', 'items' => [
                        ['type' => 'SelectVariable', 'name' => 'BatPowerID', 'caption' => 'Leistung'],
                        ['type' => 'ValidationTextBox', 'name' => 'GA_BatPower', 'caption' => 'oder GA (14.056 W)'],
                        ['type' => 'Select', 'name' => 'BatPowerUnit', 'caption' => 'Einheit', 'options' => $unitP]]],
                    ['type' => 'Select', 'name' => 'BatSign', 'caption' => 'Vorzeichen der Leistung', 'options' => [
                        ['caption' => 'Laden positiv, Entladen negativ', 'value' => 0], ['caption' => 'Entladen positiv, Laden negativ', 'value' => 1]]],
                    ['type' => 'RowLayout', 'items' => [
                        ['type' => 'SelectVariable', 'name' => 'BatSocID', 'caption' => 'Ladezustand %'],
                        ['type' => 'ValidationTextBox', 'name' => 'GA_BatSoc', 'caption' => 'oder GA (5.001 %)']]]
                ]],
                ['type' => 'ExpansionPanel', 'caption' => 'Verbraucher: Wallbox, Wärmepumpe, Heizstab, … (optional)', 'items' => [
                    ['type' => 'List', 'name' => 'Loads', 'add' => true, 'delete' => true, 'changeOrder' => true, 'rowCount' => 6, 'columns' => [
                        $row('Name', 'Name', 'Wallbox', ['type' => 'ValidationTextBox'], '150px'),
                        $row('Kind', 'Art', 'wallbox', ['type' => 'Select', 'options' => [
                            ['caption' => 'Wallbox', 'value' => 'wallbox'], ['caption' => 'Wärmepumpe', 'value' => 'heatpump'],
                            ['caption' => 'Heizstab', 'value' => 'heater'], ['caption' => 'Sonstiger Verbraucher', 'value' => 'other']]], '150px'),
                        $row('PowerID', 'Leistung', 0, ['type' => 'SelectVariable']),
                        $row('GA_Power', 'oder GA (14.056 W)', '', ['type' => 'ValidationTextBox'], '150px'),
                        $row('EnergyID', 'Zähler (optional)', 0, ['type' => 'SelectVariable']),
                        $row('GA_Energy', 'oder GA (13.013 kWh)', '', ['type' => 'ValidationTextBox'], '160px'),
                        $row('PowerUnit', 'Einheit Leistung', 0, ['type' => 'Select', 'options' => $unitP], '130px'),
                        $row('EnergyUnit', 'Einheit Zähler', 0, ['type' => 'Select', 'options' => $unitE], 'auto')
                    ]],
                    ['type' => 'Label', 'caption' => 'Was nicht einzeln gemessen wird, erscheint als „Sonstiges“ (Verbrauch minus gemessene Verbraucher).']
                ]],
                ['type' => 'ExpansionPanel', 'caption' => 'Kosten (optional)', 'items' => [
                    ['type' => 'NumberSpinner', 'name' => 'PriceImport', 'caption' => 'Arbeitspreis Bezug', 'suffix' => 'ct/kWh', 'digits' => 2, 'minimum' => 0],
                    ['type' => 'NumberSpinner', 'name' => 'PriceExport', 'caption' => 'Vergütung Einspeisung', 'suffix' => 'ct/kWh', 'digits' => 2, 'minimum' => 0],
                    ['type' => 'NumberSpinner', 'name' => 'PricePower', 'caption' => 'Leistungspreis (Gewerbe)', 'suffix' => '€ je kW und Jahr', 'digits' => 2, 'minimum' => 0]
                ]],
                ['type' => 'ExpansionPanel', 'caption' => 'Lastspitze (Gewerbe / Industrie)', 'items' => [
                    ['type' => 'NumberSpinner', 'name' => 'PeakLimit', 'caption' => 'Grenze für das Viertelstunden-Mittel', 'suffix' => 'kW (0 = aus)', 'digits' => 1, 'minimum' => 0],
                    ['type' => 'NumberSpinner', 'name' => 'PeakWarnPct', 'caption' => 'Vorwarnung ab', 'suffix' => '% der Grenze', 'minimum' => 50, 'maximum' => 100],
                    ['type' => 'SelectInstance', 'name' => 'NotifyVisu', 'caption' => 'Kachel-Visualisierung für Benachrichtigungen (optional)'],
                    ['type' => 'Label', 'caption' => 'Die Variable „Lastspitze droht“ kann z. B. Heizstab oder Wallbox abschalten (Ablaufplan / Ereignis).']
                ]],
                ['type' => 'ExpansionPanel', 'caption' => 'KNX-Gruppenadressen', 'items' => $this->knxGatewayElements()],
                ['type' => 'ExpansionPanel', 'caption' => 'Darstellung und Archiv', 'items' => [
                    ['type' => 'NumberSpinner', 'name' => 'UpdateInterval', 'caption' => 'Kachel höchstens aktualisieren alle', 'suffix' => 'Sekunden', 'digits' => 1, 'minimum' => 0.5, 'maximum' => 60],
                    ['type' => 'CheckBox', 'name' => 'Animate', 'caption' => 'Energiefluss animieren'],
                    ['type' => 'CheckBox', 'name' => 'Archive', 'caption' => 'Energiezähler dieser Instanz im Archiv speichern (nötig für Tag/Woche/Monat/Jahr)']
                ]]
            ],
            'actions'  => [
                ['type' => 'Button', 'caption' => 'Status der KNX-Adressen abfragen', 'onClick' => 'EDB_RequestStatus($id);'],
                ['type' => 'Button', 'caption' => 'Verbrauch neu berechnen', 'onClick' => 'EDB_RecalcConsumption($id);',
                 'confirm' => 'Der Zähler „Verbrauch gesamt“ und sein Archiv werden aus Netzbezug, Einspeisung, PV und Speicher neu berechnet. Fortfahren?'],
                ['type' => 'Label', 'caption' => 'Verbrauch neu berechnen: korrigiert Werte, die vor Version 4.3.1 zu hoch gezählt wurden (auch Tag/Woche/Monat/Jahr).'],
                ...$this->batteryHint(),
                ['type' => 'Label', 'caption' => 'Für Automationen: Variablen „PV-Überschuss“, „Verbrauch“, „Netz“ und bei Gewerbe „Lastspitze droht“.']
            ]
        ]);
    }

    public function GetVisualizationTile()
    {
        $hist = $this->tileJson(['hist' => $this->history('day', 0)]);
        return $this->tileFontCss() . (string)@file_get_contents(__DIR__ . '/module.html')
            . '<script>handleMessage(' . json_encode($this->buildState()) . ');handleMessage(' . json_encode($hist) . ');</script>';
    }

    /**
     * Idents: "tick" (Zeitgeber), "hist" (Wert „day:0“, „week:1“, „month:0“, „year:0“)
     */
    public function RequestAction($Ident, $Value)
    {
        if ($this->tileAction((string)$Ident, $Value)) {
            return;
        }
        switch ($Ident) {
            case 'tick':
                $this->tick();
                return;
            case 'pwr':
                // Leistungs-Diagramm: „Stunden:Versatz“, z. B. „6:0“ = letzte 6 Stunden
                [$h, $off] = array_pad(explode(':', (string)$Value), 2, '0');
                $h = in_array((int)$h, [1, 6, 24], true) ? (int)$h : 6;
                $this->UpdateVisualizationValue($this->tileJson(['pwr' => $this->powerHistory($h, max(0, min(2000, (int)$off)))]));
                return;
            case 'hist':
                [$period, $offset] = array_pad(explode(':', (string)$Value), 2, '0');
                if (!in_array($period, ['day', 'week', 'month', 'year'], true)) {
                    throw new Exception('Ungültiger Zeitraum: ' . $Value);
                }
                $this->UpdateVisualizationValue($this->tileJson(['hist' => $this->history($period, max(0, min(400, (int)$offset)))]));
                return;
        }
        throw new Exception('Ungültiger Ident: ' . $Ident);
    }

    // Zustand als JSON (EDB_GetState)
    public function GetState(): string
    {
        return $this->buildState();
    }

    // Verlauf als JSON (EDB_GetHistory): Zeitraum „day“, „week“, „month“, „year“, 0 = aktueller
    public function GetHistory(string $Period, int $Offset): string
    {
        return $this->tileJson($this->history($Period, $Offset));
    }

    // KNX-Status aller Adressen abfragen (EDB_RequestStatus)
    // ---------- Verbrauch neu berechnen (Korrektur für Werte vor 4.3.1) ----------

    public function RecalcConsumption(): void
    {
        $res = $this->recalc();
        echo $res['msg'];
    }

    private function recalc(): array
    {
        $ac = $this->archiveID();
        $cid = (int)@$this->GetIDForIdent('E_Consumption');
        if ($ac === 0 || !$cid || !AC_GetLoggingStatus($ac, $cid)) {
            return ['ok' => false, 'msg' => 'Abbruch: „Verbrauch gesamt“ wird nicht archiviert. Bitte „Energiezähler im Archiv speichern“ aktivieren.'];
        }
        // Bilanz-Zähler: Vorzeichen in der Verbrauchsformel
        $parts = ['E_Import' => 1, 'E_Export' => -1, 'E_PV' => 1, 'E_BatOut' => 1, 'E_BatIn' => -1];
        $series = [];
        foreach ($parts as $ident => $sign) {
            $id = (int)@$this->GetIDForIdent($ident);
            if ($id && AC_GetLoggingStatus($ac, $id)) {
                $series[$ident] = ['sign' => $sign, 'rows' => self::loggedAll($ac, $id), 'i' => 0, 'v' => 0.0];
            }
        }
        $cons = self::loggedAll($ac, $cid);
        if (!$cons || !isset($series['E_Import'])) {
            return ['ok' => false, 'msg' => 'Abbruch: Im Archiv fehlen Werte für „Verbrauch gesamt“ oder „Netzbezug“.'];
        }
        $old = (float)$this->GetValue('E_Consumption');
        $calc = function (int $ts) use (&$series): float {
            $sum = 0.0;
            foreach ($series as &$x) {
                while ($x['i'] < count($x['rows']) && $x['rows'][$x['i']][0] <= $ts) {
                    $x['v'] = $x['rows'][$x['i']][1];
                    $x['i']++;
                }
                $sum += $x['sign'] * $x['v'];
            }
            return $sum;
        };
        // Startwert bleibt erhalten (Abweichung beim ersten Eintrag ist noch winzig)
        $offset = $cons[0][1] - $calc($cons[0][0]);
        $new = [];
        $max = 0.0;
        foreach ($cons as [$ts, $v]) {
            $max = max($max, $calc($ts) + $offset, $new ? 0.0 : $v);
            $new[] = ['TimeStamp' => $ts, 'Value' => round($max, 4)];
        }
        $last = $max;
        if ($last > $old - 0.005) {
            return ['ok' => false, 'msg' => sprintf('Keine Korrektur nötig: berechnet %.2f kWh, gezählt %.2f kWh.', $last, $old)];
        }
        AC_DeleteVariableData($ac, $cid, 0, 0);
        AC_AddLoggedValues($ac, $cid, $new);
        $this->SetValue('E_Consumption', round($last, 4));
        AC_ReAggregateVariable($ac, $cid);
        // heutige Tagessumme ebenfalls aus der Bilanz
        $day = $this->day();
        $v = $day['v'];
        if ($v) {
            $day['v']['cons'] = max(0.0, ($v['imp'] ?? 0) - ($v['exp'] ?? 0) + ($v['pv'] ?? 0) + ($v['out'] ?? 0) - ($v['in'] ?? 0));
            $this->SetBuffer('Day', json_encode($day));
            $this->WriteAttributeString('Day', json_encode($day));
        }
        $this->SetBuffer('Hist', '');
        $this->UpdateVisualizationValue($this->buildState());
        $msg = sprintf('Verbrauch neu berechnet: %.2f kWh statt %.2f kWh (%.2f kWh weniger). Der Verlauf wird im Hintergrund neu aufgebaut.', $last, $old, $old - $last);
        $this->SendDebug('Neu berechnet', $msg, 0);
        return ['ok' => true, 'msg' => $msg, 'old' => $old, 'new' => $last];
    }

    // alle Archivwerte einer Variable, aufsteigend [[ts, wert], ...] (in Blöcken, das Archiv liefert höchstens 10.000)
    private static function loggedAll(int $ac, int $id): array
    {
        $out = [];
        $to = time();
        for ($guard = 0; $guard < 500; $guard++) {
            $rows = @AC_GetLoggedValues($ac, $id, 0, $to, 10000) ?: [];
            foreach ($rows as $r) {
                $out[] = [(int)$r['TimeStamp'], (float)$r['Value']];
            }
            if (count($rows) < 10000) {
                break;
            }
            $to = (int)end($rows)['TimeStamp'] - 1;
        }
        usort($out, fn($a, $b) => $a[0] <=> $b[0]);
        return $out;
    }

    // Hinweis im Konfigurationsformular, wenn der Speicher nur lädt und nie entlädt
    private function batteryHint(): array
    {
        $in = @$this->GetIDForIdent('E_BatIn') ? (float)$this->GetValue('E_BatIn') : 0.0;
        $out = @$this->GetIDForIdent('E_BatOut') ? (float)$this->GetValue('E_BatOut') : 0.0;
        if ($in < 5 || $out > $in * 0.05) {
            return [];
        }
        return [['type' => 'Label', 'caption' => sprintf('Hinweis Speicher: bisher %.2f kWh geladen, aber %.2f kWh entladen. Wenn der Speicher abends entlädt, stimmt das Vorzeichen oder die Leistungs-Variable nicht (Batteriespeicher → Vorzeichen der Leistung).', $in, $out)]];
    }

    public function RequestStatus(): int
    {
        $n = 0;
        foreach (array_keys($this->knxWanted()) as $ident) {
            $iid = $this->knxInstance($ident);
            if ($iid > 0 && IPS_GetInstance($iid)['ConnectionID'] > 0 && function_exists('KNX_RequestStatus')) {
                @KNX_RequestStatus($iid);
                $n++;
            }
        }
        return $n;
    }

    // ---------- Quellen ----------

    private function valid(int $id): bool
    {
        return $id > 1 && IPS_VariableExists($id);
    }

    private static function gaIdent(string $role, string $ga): string
    {
        return 'KNX_' . substr(md5($role . '|' . trim($ga)), 0, 12);
    }

    // gewählte Variable, sonst die aus der Gruppenadresse angelegte
    private function pick(int $var, string $ga, string $role): int
    {
        if ($this->valid($var)) {
            return $var;
        }
        $ga = trim($ga);
        return $ga !== '' ? $this->knxVar(self::gaIdent($role, $ga)) : 0;
    }

    private static function rowKey(array $r): string
    {
        return substr(md5((int)($r['PowerID'] ?? 0) . '|' . trim((string)($r['GA_Power'] ?? '')) . '|' . (int)($r['EnergyID'] ?? 0) . '|' . trim((string)($r['GA_Energy'] ?? ''))), 0, 8);
    }

    private function rows(string $prop): array
    {
        $out = [];
        foreach (json_decode($this->ReadPropertyString($prop), true) ?: [] as $r) {
            if ((int)($r['PowerID'] ?? 0) > 0 || (int)($r['EnergyID'] ?? 0) > 0 || trim((string)($r['GA_Power'] ?? '')) !== '' || trim((string)($r['GA_Energy'] ?? '')) !== '') {
                $out[] = $r;
            }
        }
        return $out;
    }

    /**
     * Alle Quellen normalisiert:
     *   grid: p, imp, exp (+ Einheiten, Vorzeichen); pv[]: key, name, p, e; bat: p, soc; loads[]: key, name, kind, p, e
     */
    private function sources(): array
    {
        $grid = [
            'p'   => $this->pick($this->ReadPropertyInteger('GridPowerID'), $this->ReadPropertyString('GA_GridPower'), 'grid_p'),
            'imp' => $this->pick($this->ReadPropertyInteger('GridImportID'), $this->ReadPropertyString('GA_GridImport'), 'grid_imp'),
            'exp' => $this->pick($this->ReadPropertyInteger('GridExportID'), $this->ReadPropertyString('GA_GridExport'), 'grid_exp'),
            'pu'  => $this->ReadPropertyInteger('GridPowerUnit'),
            'eu'  => $this->ReadPropertyInteger('GridEnergyUnit'),
            'neg' => $this->ReadPropertyInteger('GridSign') === 1
        ];
        $pv = [];
        foreach ($this->rows('PV') as $r) {
            $k = self::rowKey($r);
            $pv[] = ['key' => 'pv' . $k, 'name' => trim((string)($r['Name'] ?? '')) ?: 'PV',
                     'p' => $this->pick((int)($r['PowerID'] ?? 0), (string)($r['GA_Power'] ?? ''), 'pv_p_' . $k),
                     'e' => $this->pick((int)($r['EnergyID'] ?? 0), (string)($r['GA_Energy'] ?? ''), 'pv_e_' . $k),
                     'pu' => (int)($r['PowerUnit'] ?? 0), 'eu' => (int)($r['EnergyUnit'] ?? 0)];
        }
        $bat = [
            'p'   => $this->pick($this->ReadPropertyInteger('BatPowerID'), $this->ReadPropertyString('GA_BatPower'), 'bat_p'),
            'soc' => $this->pick($this->ReadPropertyInteger('BatSocID'), $this->ReadPropertyString('GA_BatSoc'), 'bat_soc'),
            'pu'  => $this->ReadPropertyInteger('BatPowerUnit'),
            'neg' => $this->ReadPropertyInteger('BatSign') === 1
        ];
        $loads = [];
        foreach ($this->rows('Loads') as $r) {
            $k = self::rowKey($r);
            $kind = isset(self::KINDS[$r['Kind'] ?? '']) ? $r['Kind'] : 'other';
            $loads[] = ['key' => 'L' . $k, 'name' => trim((string)($r['Name'] ?? '')) ?: self::KINDS[$kind], 'kind' => $kind,
                        'p' => $this->pick((int)($r['PowerID'] ?? 0), (string)($r['GA_Power'] ?? ''), 'ld_p_' . $k),
                        'e' => $this->pick((int)($r['EnergyID'] ?? 0), (string)($r['GA_Energy'] ?? ''), 'ld_e_' . $k),
                        'pu' => (int)($r['PowerUnit'] ?? 0), 'eu' => (int)($r['EnergyUnit'] ?? 0)];
        }
        return ['grid' => $grid, 'pv' => $pv, 'bat' => $bat, 'loads' => $loads];
    }

    // KNX: gewünschte Instanzen aus allen eingetragenen Gruppenadressen
    private function knxWanted(): array
    {
        $w = [];
        $add = function (string $role, string $ga, int $dpt, int $dim, string $name) use (&$w) {
            $ga = trim($ga);
            if ($ga !== '') {
                $w[self::gaIdent($role, $ga)] = ['ga' => $ga, 'dpt' => $dpt, 'dim' => $dim, 'write' => false, 'name' => $name];
            }
        };
        $add('grid_p', $this->ReadPropertyString('GA_GridPower'), 14, 56, 'Netz Leistung');
        $add('grid_imp', $this->ReadPropertyString('GA_GridImport'), 13, 13, 'Netz Zähler Bezug');
        $add('grid_exp', $this->ReadPropertyString('GA_GridExport'), 13, 13, 'Netz Zähler Einspeisung');
        $add('bat_p', $this->ReadPropertyString('GA_BatPower'), 14, 56, 'Speicher Leistung');
        $add('bat_soc', $this->ReadPropertyString('GA_BatSoc'), 5, 1, 'Speicher Ladezustand');
        foreach (['PV' => 'pv', 'Loads' => 'ld'] as $prop => $pre) {
            foreach ($this->rows($prop) as $r) {
                $k = self::rowKey($r);
                $n = trim((string)($r['Name'] ?? '')) ?: ($pre === 'pv' ? 'PV' : 'Verbraucher');
                $add($pre . '_p_' . $k, (string)($r['GA_Power'] ?? ''), 14, 56, $n . ' Leistung');
                $add($pre . '_e_' . $k, (string)($r['GA_Energy'] ?? ''), 13, 13, $n . ' Zähler');
            }
        }
        return $w;
    }

    // Variablen, deren Änderung die Live-Anzeige ändert
    private function powerIDs(): array
    {
        $s = $this->sources();
        $ids = [$s['grid']['p'], $s['bat']['p'], $s['bat']['soc']];
        foreach (array_merge($s['pv'], $s['loads']) as $r) {
            $ids[] = $r['p'];
        }
        return array_values(array_unique(array_filter($ids)));
    }

    // ---------- Einheiten ----------

    private function suffix(int $id): string
    {
        $v = IPS_GetVariable($id);
        $p = $v['VariableCustomProfile'] ?: $v['VariableProfile'];
        if ($p !== '' && IPS_VariableProfileExists($p)) {
            return trim((string)(IPS_GetVariableProfile($p)['Suffix'] ?? ''));
        }
        return '';
    }

    // Leistung in W (null = nicht vorhanden / noch nie gemeldet)
    private function watt(int $id, int $unit): ?float
    {
        if ($id <= 0 || !IPS_VariableExists($id) || IPS_GetVariable($id)['VariableUpdated'] === 0) {
            return null;
        }
        $f = $unit === 2 ? 1000.0 : ($unit === 1 ? 1.0 : null);
        if ($f === null) {
            $sx = $this->suffix($id);
            $f = preg_match('/^MW$/i', $sx) ? 1e6 : (preg_match('/^kW$/i', $sx) ? 1000.0 : 1.0);
        }
        return (float)GetValue($id) * $f;
    }

    // Zählerstand in kWh
    private function kwh(int $id, int $unit): ?float
    {
        if ($id <= 0 || !IPS_VariableExists($id) || IPS_GetVariable($id)['VariableUpdated'] === 0) {
            return null;
        }
        $f = $unit === 1 ? 0.001 : ($unit === 2 ? 1.0 : null);
        if ($f === null) {
            $sx = $this->suffix($id);
            $f = preg_match('/^MWh$/i', $sx) ? 1000.0 : (preg_match('/^Wh$/i', $sx) ? 0.001 : 1.0);
        }
        return (float)GetValue($id) * $f;
    }

    // ---------- Live-Werte ----------

    private function live(?array $s = null): array
    {
        $s = $s ?? $this->sources();
        $g = $this->watt($s['grid']['p'], $s['grid']['pu']);
        if ($g !== null && $s['grid']['neg']) {
            $g = -$g;
        }
        $pv = null;
        $pvs = [];
        foreach ($s['pv'] as $r) {
            $w = $this->watt($r['p'], $r['pu']);
            $pvs[$r['key']] = $w === null ? null : max(0.0, abs($w));   // Wechselrichter melden teils negativ
            if ($w !== null) {
                $pv = ($pv ?? 0.0) + max(0.0, abs($w));
            }
        }
        $b = $this->watt($s['bat']['p'], $s['bat']['pu']);
        if ($b !== null && $s['bat']['neg']) {
            $b = -$b;
        }
        $soc = $s['bat']['soc'] > 0 && IPS_VariableExists($s['bat']['soc']) && IPS_GetVariable($s['bat']['soc'])['VariableUpdated'] > 0
            ? (float)GetValue($s['bat']['soc']) : null;
        $loads = [];
        foreach ($s['loads'] as $r) {
            $w = $this->watt($r['p'], $r['pu']);
            $loads[$r['key']] = $w === null ? null : max(0.0, $w);
        }
        $cons = $g === null ? null : max(0.0, $g + ($pv ?? 0.0) - ($b ?? 0.0));
        return ['grid' => $g, 'pv' => $pv, 'pvs' => $pvs, 'bat' => $b, 'soc' => $soc, 'loads' => $loads, 'cons' => $cons];
    }

    // ---------- Abrechnung (alle 10 s) ----------

    private function counters(array $s): array
    {
        $c = ['imp' => $this->kwh($s['grid']['imp'], $s['grid']['eu']), 'exp' => $this->kwh($s['grid']['exp'], $s['grid']['eu'])];
        foreach (array_merge($s['pv'], $s['loads']) as $r) {
            $c[$r['key']] = $this->kwh($r['e'], $r['eu']);
        }
        return $c;
    }

    // Zuwachs eines Zählers; Rücksprung, Tausch oder unplausibler Sprung -> 0 (neu aufsetzen)
    private static function grow(?float $now, $prev, float $dt): ?float
    {
        if ($now === null || $prev === null) {
            return null;
        }
        $d = $now - (float)$prev;
        $max = max(1.0, $dt / 3600 * 20000);      // höchstens 20 MW über die Zeitspanne
        return ($d < 0 || $d > $max) ? 0.0 : $d;
    }

    /**
     * Energie eines Zeitschritts aus Leistung und Zähler:
     * - nur Zähler oder nur Leistung: diese Quelle
     * - beides: Leistung × Zeit für einen gleichmäßigen Verlauf; springt der Zähler (KNX 13.013 zählt in ganzen kWh),
     *   wird die Differenz seit dem letzten Sprung ausgeglichen. So stimmen die Summen genau wie der Zähler.
     */
    private function blend(string $k, ?float $c, ?float $p, array &$sync): float
    {
        if ($c === null) {
            unset($sync[$k]);
            return $p ?? 0.0;
        }
        if ($p === null) {
            unset($sync[$k]);
            return $c;
        }
        $st = $sync[$k] ?? ['p' => 0.0, 'ok' => false, 't' => time()];
        $st['p'] += $p;
        $out = $p;
        if ($c > 0) {
            if ($st['ok']) {
                $out = $p + ($c - $st['p']);        // seit dem letzten Sprung genau so viel wie der Zähler
            }
            $st = ['p' => 0.0, 'ok' => true, 't' => time()];  // erster Sprung nach dem Start: nur Bezugspunkt
        } elseif (time() - $st['t'] > 7200) {
            $st = ['p' => 0.0, 'ok' => false, 't' => time()]; // Zähler steht seit 2 h: nicht mehr abgleichen
        }
        $sync[$k] = $st;
        return $out;
    }

    private static function dbgW(?float $w): string
    {
        return $w === null ? '–' : (string)round($w);
    }

    private function tick(): void
    {
        $now = microtime(true);
        $s = $this->sources();
        $live = $this->live($s);
        $cnt = $this->counters($s);
        $last = json_decode($this->GetBuffer('TickState') ?: 'null', true);
        if (!is_array($last)) {
            // nach Neustart: letzte gespeicherte Zählerstände, Leistungen unbekannt
            $saved = json_decode($this->ReadAttributeString('Last') ?: 'null', true);
            $last = is_array($saved) ? ['t' => (float)$saved['t'], 'c' => $saved['c'], 'p' => null] : null;
        }
        $d = ['imp' => 0.0, 'exp' => 0.0, 'pv' => 0.0, 'in' => 0.0, 'out' => 0.0];
        foreach ($s['loads'] as $r) {
            $d[$r['key']] = 0.0;
        }
        if ($last) {
            $dt = max(0.0, min(900.0, $now - (float)$last['t']));
            $h = $dt / 3600;
            $lp = is_array($last['p']) ? $last['p'] : null;     // Leistungen der letzten Abrechnung (W)
            $sync = json_decode($this->GetBuffer('Sync') ?: '{}', true) ?: [];
            // Netz: Leistung × Zeit (gleichmäßig), Zähler gleicht an seinen Sprüngen genau ab
            $gp = $lp['grid'] ?? null;
            $d['imp'] = $this->blend('imp', self::grow($cnt['imp'], $last['c']['imp'] ?? null, $dt), $gp === null ? null : max(0.0, $gp) * $h / 1000, $sync);
            $d['exp'] = $this->blend('exp', self::grow($cnt['exp'], $last['c']['exp'] ?? null, $dt), $gp === null ? null : max(0.0, -$gp) * $h / 1000, $sync);
            // PV je Wechselrichter
            foreach ($s['pv'] as $r) {
                $w = $lp['pvs'][$r['key']] ?? null;
                $d['pv'] += $this->blend($r['key'], self::grow($cnt[$r['key']], $last['c'][$r['key']] ?? null, $dt), $w === null ? null : $w * $h / 1000, $sync);
            }
            // Speicher (aus Leistung)
            $bp = $lp['bat'] ?? null;
            if ($bp !== null) {
                $d['in'] = $bp > 0 ? $bp * $h / 1000 : 0.0;
                $d['out'] = $bp < 0 ? -$bp * $h / 1000 : 0.0;
            }
            foreach ($s['loads'] as $r) {
                $w = $lp['loads'][$r['key']] ?? null;
                $d[$r['key']] = $this->blend($r['key'], self::grow($cnt[$r['key']], $last['c'][$r['key']] ?? null, $dt), $w === null ? null : $w * $h / 1000, $sync);
            }
            $this->SetBuffer('Sync', json_encode($sync));
        }
        // Verbrauch aus der Bilanz. Negative Reste (z. B. Zählersprung bei Einspeisung) werden nicht verworfen,
        // sondern mit den folgenden Abrechnungen verrechnet – sonst wird der Verbrauch zu hoch.
        $d['cons'] = $d['imp'] - $d['exp'] + $d['pv'] + $d['out'] - $d['in'];
        $debt = json_decode($this->GetBuffer('Debt') ?: '{}', true) ?: [];
        foreach ($d as $k => $v) {
            $v += (float)($debt[$k] ?? 0.0);
            $d[$k] = max(0.0, $v);
            $debt[$k] = max(-50.0, min(0.0, $v));            // Begrenzung, falls ein Vorzeichen falsch eingestellt ist
        }
        $this->SetBuffer('Debt', json_encode(array_filter($debt)));
        $this->SendDebug('Bilanz', sprintf('Leistung: Netz %s W, PV %s W, Speicher %s W -> Verbrauch %s W | Abrechnung (Wh): Bezug %.1f, Einspeisung %.1f, PV %.1f, Laden %.1f, Entladen %.1f -> Verbrauch %.1f',
            self::dbgW($live['grid']), self::dbgW($live['pv']), self::dbgW($live['bat']), self::dbgW($live['cons']),
            $d['imp'] * 1000, $d['exp'] * 1000, $d['pv'] * 1000, $d['in'] * 1000, $d['out'] * 1000, $d['cons'] * 1000), 0);

        // offene Summen (bis zum nächsten Schreiben der Zähler) und Tagessummen
        $acc = json_decode($this->GetBuffer('Acc') ?: '{}', true) ?: [];
        foreach ($d as $k => $v) {
            $acc[$k] = ($acc[$k] ?? 0.0) + $v;
        }
        $this->SetBuffer('Acc', json_encode($acc));
        $day = $this->day();
        foreach ($d as $k => $v) {
            $day['v'][$k] = ($day['v'][$k] ?? 0.0) + $v;
        }
        $this->SetBuffer('Day', json_encode($day));

        // Lastspitze
        $this->peakTick($d['imp'], $live['grid']);

        // Minuten-Mittel der Leistungen (Leistungs-Diagramm)
        $this->powerTick($live, $s);

        // Zustand für die nächste Abrechnung
        $this->SetBuffer('TickState', json_encode(['t' => $now, 'c' => $cnt, 'p' => $live]));

        // Zähler kurz vor jeder 5-Minuten-Grenze schreiben, damit Stunden und Tage im Archiv stimmen
        $slot = intdiv(time() + self::TICK, self::FLUSH);
        if ((int)$this->GetBuffer('FlushSlot') !== $slot) {
            $this->SetBuffer('FlushSlot', (string)$slot);
            $this->flush($cnt, $now);
        }

        // Statusvariablen für Automationen
        $this->setIfChanged('Grid', round((float)($live['grid'] ?? 0)));
        $this->setIfChanged('Consumption', round((float)($live['cons'] ?? 0)));
        $this->setIfChanged('Surplus', round(max(0.0, -(float)($live['grid'] ?? 0))));
        if ($s['pv']) {
            $this->setIfChanged('PV', round((float)($live['pv'] ?? 0)));
        }
        if ($s['bat']['p']) {
            $this->setIfChanged('Battery', round((float)($live['bat'] ?? 0)));
        }
        $k = $this->kpi($day['v']);
        if ($k['aut'] !== null) {
            $this->setIfChanged('SelfSufficiency', (float)round($k['aut']));
        }
        if ($k['eig'] !== null && $s['pv']) {
            $this->setIfChanged('SelfConsumption', (float)round($k['eig']));
        }
        $this->push();
    }

    // ---------- Leistungs-Diagramm (ab 4.3) ----------

    // Kurven: [Ident, Schlüssel, Name, Art]
    private function powerSeries(?array $s = null): array
    {
        $s = $s ?? $this->sources();
        $out = [['P_Cons', 'cons', 'Verbrauch', 'cons']];
        if ($s['pv']) {
            $out[] = ['P_PV', 'pv', 'PV', 'pv'];
        }
        $out[] = ['P_Grid', 'grid', 'Netz', 'grid'];
        if ($s['bat']['p']) {
            $out[] = ['P_Bat', 'bat', 'Speicher', 'bat'];
        }
        foreach ($s['loads'] as $r) {
            $out[] = ['P_' . $r['key'], $r['key'], $r['name'], $r['kind'] ?? 'other'];
        }
        return $out;
    }

    // Leistungen je Abrechnung sammeln, zur vollen Minute den Mittelwert schreiben (wird archiviert)
    private function powerTick(array $live, array $s): void
    {
        $m = intdiv(time(), 60);
        $acc = json_decode($this->GetBuffer('PwrAcc') ?: 'null', true);
        if (is_array($acc) && $acc['m'] !== $m) {
            foreach ($acc['v'] as $ident => [$sum, $n]) {
                if ($n > 0 && @$this->GetIDForIdent($ident)) {
                    $this->SetValue($ident, round($sum / $n));
                }
            }
            $acc = null;
        }
        if (!is_array($acc)) {
            $acc = ['m' => $m, 'v' => []];
        }
        $vals = ['P_Cons' => $live['cons'], 'P_Grid' => $live['grid']];
        if ($s['pv']) {
            $vals['P_PV'] = $live['pv'];
        }
        if ($s['bat']['p']) {
            $vals['P_Bat'] = $live['bat'];
        }
        foreach ($s['loads'] as $r) {
            $vals['P_' . $r['key']] = $live['loads'][$r['key']] ?? null;
        }
        foreach ($vals as $k => $v) {
            if ($v !== null) {
                $acc['v'][$k] = [($acc['v'][$k][0] ?? 0.0) + (float)$v, ($acc['v'][$k][1] ?? 0) + 1];
            }
        }
        $this->SetBuffer('PwrAcc', json_encode($acc));
    }

    // Verlauf der Leistungen aus dem Archiv: 1 h in Minuten, 6 h in 5 Minuten, 24 h in 15 Minuten (Mittelwerte, W)
    private function powerHistory(int $h, int $off): array
    {
        $len = $h * 3600;
        $step = $h === 1 ? 60 : ($h === 6 ? 300 : 900);
        $level = $h === 1 ? 6 : 5;                            // Archiv: 1-Minuten- bzw. 5-Minuten-Mittel
        $end = time() - $off * $len;
        $start = intdiv($end - $len, $step) * $step;
        $n = (int)ceil(($end - $start) / $step);
        $ac = $this->archiveID();
        $series = [];
        $any = false;
        foreach ($this->powerSeries() as [$ident, $k, $name, $kind]) {
            $vals = array_fill(0, $n, null);
            $id = (int)@$this->GetIDForIdent($ident);
            if ($ac > 0 && $id > 0) {
                $sum = array_fill(0, $n, 0.0);
                $cnt = array_fill(0, $n, 0);
                foreach (@AC_GetAggregatedValues($ac, $id, $level, $start, $end, 0) ?: [] as $r) {
                    $i = intdiv((int)$r['TimeStamp'] - $start, $step);
                    if ($i >= 0 && $i < $n) {
                        $sum[$i] += (float)$r['Avg'];
                        $cnt[$i]++;
                    }
                }
                for ($i = 0; $i < $n; $i++) {
                    if ($cnt[$i] > 0) {
                        $vals[$i] = (int)round($sum[$i] / $cnt[$i]);
                        $any = true;
                    }
                }
            }
            $series[] = ['k' => $k, 'name' => $name, 'kind' => $kind, 'v' => $vals];
        }
        return ['key' => $h . ':' . $off, 'h' => $h, 'start' => $start, 'end' => $end, 'step' => $step, 'n' => $n,
                'series' => $series, 'any' => $any, 'archive' => $ac > 0];
    }

    // Tagessummen (Wechsel um Mitternacht)
    private function day(): array
    {
        $day = json_decode($this->GetBuffer('Day') ?: ($this->ReadAttributeString('Day') ?: 'null'), true);
        $today = date('Y-m-d');
        if (!is_array($day) || ($day['d'] ?? '') !== $today) {
            $day = ['d' => $today, 'v' => []];
        }
        return $day;
    }

    // offene Summen auf die eigenen Zähler schreiben (Archiv) und Stand sichern
    private function flush(array $cnt, float $now): void
    {
        $acc = json_decode($this->GetBuffer('Acc') ?: '{}', true) ?: [];
        $map = ['imp' => 'E_Import', 'exp' => 'E_Export', 'pv' => 'E_PV', 'cons' => 'E_Consumption', 'in' => 'E_BatIn', 'out' => 'E_BatOut'];
        foreach ($acc as $k => $v) {
            $ident = $map[$k] ?? ('E_' . $k);
            if ($v > 0 && @$this->GetIDForIdent($ident)) {
                $this->SetValue($ident, round((float)$this->GetValue($ident) + $v, 4));
            }
        }
        $this->SetBuffer('Acc', '{}');
        $this->WriteAttributeString('Day', $this->GetBuffer('Day'));
        $this->WriteAttributeString('Last', json_encode(['t' => $now, 'c' => $cnt]));
        $this->SetBuffer('Hist', '');     // Verläufe neu berechnen
        // laufenden Tag an alle offenen Kacheln
        $this->UpdateVisualizationValue($this->tileJson(['hist' => $this->history('day', 0)]));
    }

    // ---------- Lastspitze (Viertelstunden-Mittel) ----------

    private function peakOn(): bool
    {
        return $this->ReadPropertyFloat('PeakLimit') > 0 || $this->ReadPropertyInteger('SiteType') === 1;
    }

    private function peakTick(float $dImp, ?float $gridW): void
    {
        if (!$this->peakOn()) {
            return;
        }
        $q = intdiv(time(), 900);
        $st = json_decode($this->GetBuffer('Quarter') ?: 'null', true);
        if (!is_array($st) || $st['q'] !== $q) {
            // Viertelstunde abgeschlossen (die letzten Sekunden gehören noch dazu): Monatsspitze, wenn vollständig erfasst
            if (is_array($st) && $st['q'] === $q - 1 && $st['first'] <= $st['q'] * 900 + 60) {
                $kw = ($st['e'] + $dImp) / 0.25;
                $m = date('Y-m', $st['q'] * 900);
                $hist = json_decode($this->ReadAttributeString('PeakHist'), true) ?: [];
                if ($kw > (float)($hist[$m][0] ?? -1)) {
                    $hist[$m] = [round($kw, 2), $st['q'] * 900];
                    ksort($hist);
                    $this->WriteAttributeString('PeakHist', json_encode(array_slice($hist, -24, null, true)));
                    $this->setIfChanged('PeakMonth', round($kw, 2));
                }
            }
            $st = ['q' => $q, 'e' => 0.0, 'first' => time(), 'note' => 0];
        } else {
            $st['e'] += $dImp;
        }
        $limit = $this->ReadPropertyFloat('PeakLimit');
        $el = max(30, time() - $q * 900);
        $avg = $st['e'] / ($el / 3600);
        $fc = ($st['e'] + max(0.0, (float)$gridW) / 1000 * ((900 - min(900, $el)) / 3600)) / 0.25;
        $this->setIfChanged('PeakAvg', round($avg, 2));
        $this->setIfChanged('PeakForecast', round($fc, 2));
        $alarm = $limit > 0 && $fc >= $limit * $this->ReadPropertyInteger('PeakWarnPct') / 100;
        $this->setIfChanged('PeakAlarm', $alarm);
        if ($alarm && !$st['note'] && $el >= 120) {
            $text = 'Prognose ' . number_format($fc, 2, ',', '.') . ' kW, Grenze ' . number_format($limit, 2, ',', '.') . ' kW (Viertelstunde bis ' . date('H:i', ($q + 1) * 900) . ').';
            if ($this->notify($this->ReadPropertyInteger('NotifyVisu'), 'Lastspitze droht', $text, $fc >= $limit ? 'Alert' : 'Warning')) {
                $st['note'] = 1;
            }
        }
        $this->SetBuffer('Quarter', json_encode($st));
    }

    // ---------- Kennzahlen ----------

    private function kpi(array $v): array
    {
        $imp = (float)($v['imp'] ?? 0);
        $exp = (float)($v['exp'] ?? 0);
        $pv = (float)($v['pv'] ?? 0);
        $cons = (float)($v['cons'] ?? 0);
        $pi = $this->ReadPropertyFloat('PriceImport');
        $pe = $this->ReadPropertyFloat('PriceExport');
        return [
            'imp'  => round($imp, 3), 'exp' => round($exp, 3), 'pv' => round($pv, 3), 'cons' => round($cons, 3),
            'in'   => round((float)($v['in'] ?? 0), 3), 'out' => round((float)($v['out'] ?? 0), 3),
            'aut'  => $cons > 0.01 ? max(0.0, min(100.0, (1 - $imp / $cons) * 100)) : null,
            'eig'  => $pv > 0.01 ? max(0.0, min(100.0, (1 - $exp / $pv) * 100)) : null,
            'cost' => $pi > 0 || $pe > 0 ? round(($imp * $pi - $exp * $pe) / 100, 2) : null
        ];
    }

    // ---------- Verläufe aus dem Archiv ----------

    private function archiveID(): int
    {
        $ids = IPS_GetInstanceListByModuleID(self::ARCHIVE);
        return $ids ? (int)$ids[0] : 0;
    }

    // Zeitraum: [Beginn, Ende, Archiv-Stufe, Anzahl Fächer, Beschriftung]
    private static function range(string $period, int $offset): array
    {
        $y = (int)date('Y');
        $m = (int)date('n');
        $d = (int)date('j');
        switch ($period) {
            case 'week':
                $mon = mktime(0, 0, 0, $m, $d - ((int)date('N') - 1) - 7 * $offset, $y);
                return [$mon, mktime(0, 0, 0, (int)date('n', $mon), (int)date('j', $mon) + 7, (int)date('Y', $mon)), 1, 7, 'KW ' . (int)date('W', $mon) . ' · ' . date('d.m.', $mon) . '–' . date('d.m.', $mon + 6 * 86400 + 3600)];
            case 'month':
                $a = mktime(0, 0, 0, $m - $offset, 1, $y);
                $names = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
                return [$a, mktime(0, 0, 0, (int)date('n', $a) + 1, 1, (int)date('Y', $a)), 1, (int)date('t', $a), $names[(int)date('n', $a) - 1] . ' ' . date('Y', $a)];
            case 'year':
                $a = mktime(0, 0, 0, 1, 1, $y - $offset);
                return [$a, mktime(0, 0, 0, 1, 1, $y - $offset + 1), 3, 12, (string)($y - $offset)];
        }
        $a = mktime(0, 0, 0, $m, $d - $offset, $y);
        $label = $offset === 0 ? 'Heute' : ($offset === 1 ? 'Gestern' : date('d.m.Y', $a));
        return [$a, mktime(0, 0, 0, (int)date('n', $a), (int)date('j', $a) + 1, (int)date('Y', $a)), 0, 24, $label];
    }

    private static function bucket(string $period, int $ts): int
    {
        switch ($period) {
            case 'week':
                return (int)date('N', $ts) - 1;
            case 'month':
                return (int)date('j', $ts) - 1;
            case 'year':
                return (int)date('n', $ts) - 1;
        }
        return (int)date('G', $ts);
    }

    private function history(string $period, int $offset): array
    {
        $key = $period . ':' . $offset;
        $cache = json_decode($this->GetBuffer('Hist') ?: '{}', true) ?: [];
        if (isset($cache[$key]) && time() - $cache[$key]['at'] < 60) {
            return $cache[$key];
        }
        [$from, $to, $level, $n, $label] = self::range($period, $offset);
        $s = $this->sources();
        $ac = $this->archiveID();
        $series = ['imp' => 'E_Import', 'exp' => 'E_Export', 'pv' => 'E_PV', 'cons' => 'E_Consumption', 'in' => 'E_BatIn', 'out' => 'E_BatOut'];
        foreach ($s['loads'] as $r) {
            $series[$r['key']] = 'E_' . $r['key'];
        }
        $b = array_fill(0, $n, []);
        $archived = $ac > 0;
        foreach ($series as $k => $ident) {
            $id = (int)@$this->GetIDForIdent($ident);
            if (!$id || $ac === 0) {
                continue;
            }
            if (!AC_GetLoggingStatus($ac, $id)) {
                $archived = false;
                continue;
            }
            foreach (AC_GetAggregatedValues($ac, $id, $level, $from, $to - 1, 0) as $row) {
                $i = self::bucket($period, (int)$row['TimeStamp']);
                if ($i >= 0 && $i < $n && (int)$row['TimeStamp'] >= $from && (int)$row['TimeStamp'] < $to) {
                    $b[$i][$k] = ($b[$i][$k] ?? 0.0) + max(0.0, (float)$row['Avg']);
                }
            }
        }
        // noch nicht geschriebener Anteil gehört in das aktuelle Fach
        if (time() >= $from && time() < $to) {
            $i = self::bucket($period, time());
            foreach (json_decode($this->GetBuffer('Acc') ?: '{}', true) ?: [] as $k => $v) {
                if (isset($series[$k])) {
                    $b[$i][$k] = ($b[$i][$k] ?? 0.0) + (float)$v;
                }
            }
        }
        $tot = [];
        $rows = [];
        foreach ($b as $i => $v) {
            foreach ($v as $k => $x) {
                $tot[$k] = ($tot[$k] ?? 0.0) + $x;
            }
            $rows[] = ['imp' => round($v['imp'] ?? 0, 3), 'exp' => round($v['exp'] ?? 0, 3), 'pv' => round($v['pv'] ?? 0, 3), 'cons' => round($v['cons'] ?? 0, 3)];
        }
        $loads = [];
        foreach ($s['loads'] as $r) {
            $loads[] = ['name' => $r['name'], 'kind' => $r['kind'], 'kwh' => round($tot[$r['key']] ?? 0, 3)];
        }
        $out = [
            'key' => $key, 'period' => $period, 'offset' => $offset, 'label' => $label, 'from' => $from,
            'rows' => $rows, 'tot' => $this->kpi($tot), 'loads' => $loads, 'archive' => $archived, 'at' => time()
        ];
        if ($period === 'year' || $period === 'month') {
            $ph = json_decode($this->ReadAttributeString('PeakHist'), true) ?: [];
            $out['peak'] = $period === 'month' ? ($ph[date('Y-m', $from)] ?? null) : array_map(fn($i) => $ph[date('Y', $from) . '-' . sprintf('%02d', $i + 1)][0] ?? null, range(0, 11));
        }
        $cache[$key] = $out;
        if (count($cache) > 12) {
            $cache = array_slice($cache, -12, null, true);
        }
        $this->SetBuffer('Hist', json_encode($cache));
        return $out;
    }

    // ---------- Variablen ----------

    private function profiles(): void
    {
        foreach ([['EDB.Watt', ' W', 0], ['EDB.kW', ' kW', 2], ['EDB.Percent', ' %', 0]] as [$n, $sx, $dg]) {
            if (!IPS_VariableProfileExists($n)) {
                IPS_CreateVariableProfile($n, 2);
                IPS_SetVariableProfileText($n, '', $sx);
                IPS_SetVariableProfileDigits($n, $dg);
                IPS_SetVariableProfileIcon($n, $n === 'EDB.Percent' ? 'Intensity' : 'Electricity');
            } elseif ((int)(IPS_GetVariableProfile($n)['Digits'] ?? $dg) !== $dg) {
                IPS_SetVariableProfileDigits($n, $dg);       // ältere Version: kW mit einer Nachkommastelle
            }
        }
    }

    private function variables(): void
    {
        $s = $this->sources();
        $this->RegisterVariableFloat('Consumption', 'Verbrauch', 'EDB.Watt', 1);
        $this->RegisterVariableFloat('Grid', 'Netz (+ Bezug / − Einspeisung)', 'EDB.Watt', 2);
        $this->RegisterVariableFloat('Surplus', 'PV-Überschuss', 'EDB.Watt', 3);
        $this->RegisterVariableFloat('SelfSufficiency', 'Autarkie heute', 'EDB.Percent', 8);
        $counters = [['E_Import', 'Netzbezug', 20], ['E_Export', 'Einspeisung', 21], ['E_Consumption', 'Verbrauch gesamt', 23]];
        if ($s['pv']) {
            $this->RegisterVariableFloat('PV', 'PV-Leistung', 'EDB.Watt', 4);
            $this->RegisterVariableFloat('SelfConsumption', 'Eigenverbrauch heute', 'EDB.Percent', 9);
            $counters[] = ['E_PV', 'PV-Erzeugung', 22];
        }
        if ($s['bat']['p']) {
            $this->RegisterVariableFloat('Battery', 'Speicher (+ laden / − entladen)', 'EDB.Watt', 5);
            $counters[] = ['E_BatIn', 'Speicher geladen', 24];
            $counters[] = ['E_BatOut', 'Speicher entladen', 25];
        }
        foreach ($s['loads'] as $i => $r) {
            $counters[] = ['E_' . $r['key'], 'Energie ' . $r['name'], 30 + $i];
        }
        if ($this->peakOn()) {
            $this->RegisterVariableFloat('PeakAvg', 'Viertelstunde Ø', 'EDB.kW', 10);
            $this->RegisterVariableFloat('PeakForecast', 'Viertelstunde Prognose', 'EDB.kW', 11);
            $this->RegisterVariableFloat('PeakMonth', 'Monatsspitze', 'EDB.kW', 12);
            $this->RegisterVariableBoolean('PeakAlarm', 'Lastspitze droht', '~Alert', 13);
        }
        $ids = [];
        foreach ($counters as [$ident, $name, $pos]) {
            $this->RegisterVariableFloat($ident, $name, '~Electricity', $pos);
            $ids[] = $this->GetIDForIdent($ident);
        }
        // Minuten-Mittel der Leistungen für das Leistungs-Diagramm (Archiv, normale Aggregation)
        $pids = [];
        foreach ($this->powerSeries($s) as $i => [$ident, $k, $name]) {
            $this->RegisterVariableFloat($ident, 'Ø Leistung ' . $name . ' (1 min)', 'EDB.Watt', 50 + $i);
            $pids[] = $this->GetIDForIdent($ident);
        }
        // Zähler im Archiv als „Zähler“ speichern, damit Tag/Woche/Monat/Jahr die Differenzen liefern
        $ac = $this->archiveID();
        if ($ac > 0 && $this->ReadPropertyBoolean('Archive')) {
            $changed = false;
            foreach (array_fill_keys($ids, 1) + array_fill_keys($pids, 0) as $id => $type) {
                if (!AC_GetLoggingStatus($ac, $id)) {
                    AC_SetLoggingStatus($ac, $id, true);
                    $changed = true;
                }
                if (AC_GetAggregationType($ac, $id) !== $type) {
                    AC_SetAggregationType($ac, $id, $type);
                    $changed = true;
                }
            }
            if ($changed) {
                IPS_ApplyChanges($ac);
            }
        }
    }

    // ---------- Kachel ----------

    private function stale(array $s): array
    {
        $out = [];
        $check = function (int $id, string $what, int $max) use (&$out) {
            if ($id > 0 && IPS_VariableExists($id)) {
                $u = (int)IPS_GetVariable($id)['VariableUpdated'];
                if ($u === 0) {
                    $out[] = $what . ': noch kein Wert';
                } elseif (time() - $u > $max) {
                    $out[] = $what . ': letzter Wert ' . date('d.m. H:i', $u);
                }
            }
        };
        $check($s['grid']['p'], 'Netz', self::STALE_POWER);
        $check($s['grid']['imp'], 'Zähler Bezug', self::STALE_COUNTER);
        foreach ($s['pv'] as $r) {
            $check($r['p'], $r['name'], self::STALE_POWER * 24);   // nachts kann PV lange schweigen
        }
        $check($s['bat']['p'], 'Speicher', self::STALE_POWER);
        return $out;
    }

    private function buildState(): string
    {
        $s = $this->sources();
        $l = $this->live($s);
        $day = $this->day();
        $loads = [];
        foreach ($s['loads'] as $r) {
            $loads[] = ['k' => $r['key'], 'name' => $r['name'], 'kind' => $r['kind'], 'p' => $l['loads'][$r['key']] === null ? null : round($l['loads'][$r['key']])];
        }
        $peak = null;
        if ($this->peakOn()) {
            $q = intdiv(time(), 900);
            $ph = json_decode($this->ReadAttributeString('PeakHist'), true) ?: [];
            $mp = $ph[date('Y-m')] ?? null;
            $peak = [
                'limit' => $this->ReadPropertyFloat('PeakLimit'), 'warn' => $this->ReadPropertyInteger('PeakWarnPct'),
                'avg' => @$this->GetIDForIdent('PeakAvg') ? $this->GetValue('PeakAvg') : null,
                'fc' => @$this->GetIDForIdent('PeakForecast') ? $this->GetValue('PeakForecast') : null,
                'q0' => $q * 900, 'q1' => ($q + 1) * 900,
                'month' => $mp ? $mp[0] : null, 'monthT' => $mp ? $mp[1] : null,
                'pricePower' => $this->ReadPropertyFloat('PricePower')
            ];
        }
        return $this->tileJson([
            'site'  => $this->ReadPropertyInteger('SiteType') === 1 ? 'industry' : 'home',
            'has'   => ['grid' => $s['grid']['p'] > 0, 'pv' => (bool)$s['pv'], 'bat' => $s['bat']['p'] > 0, 'soc' => $s['bat']['soc'] > 0],
            'p'     => ['grid' => $l['grid'] === null ? null : round($l['grid']), 'pv' => $l['pv'] === null ? null : round($l['pv']),
                        'bat' => $l['bat'] === null ? null : round($l['bat']), 'soc' => $l['soc'] === null ? null : round($l['soc']),
                        'cons' => $l['cons'] === null ? null : round($l['cons'])],
            'loads' => $loads,
            'today' => $this->kpi($day['v']),
            'peak'  => $peak,
            'stale' => $this->stale($s),
            'anim'  => $this->ReadPropertyBoolean('Animate'),
            'now'   => time()
        ]);
    }
}
