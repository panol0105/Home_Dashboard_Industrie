<?php

declare(strict_types=1);

/**
 * Energieverteilung – Kachel-Visualisierung (HTML-SDK) für IP-Symcon >= 7.1
 *
 * Zeigt den Energiefluss vom Netzanschluss über das Gebäude zu beliebig vielen
 * Transformatoren, die Außentemperatur und den Spotmarkt-Strompreis
 * (Symcon-Modul "Strompreis") in einer gemeinsamen Kachel an.
 */
class Energieverteilung extends IPSModule
{
    private const ARCHIVE_GUID = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';

    // Aggregationsstufen des Archivs (AC_GetAggregatedValues)
    private const AGG_HOUR = 0;
    private const AGG_DAY = 1;
    private const AGG_5MIN = 5;

    public function Create()
    {
        parent::Create();

        // Netz
        $this->RegisterPropertyString('GridName', 'Netz');
        $this->RegisterPropertyInteger('GridPower', 0);
        $this->RegisterPropertyInteger('GridApparent', 0);
        $this->RegisterPropertyInteger('GridEnergyImport', 0);
        $this->RegisterPropertyInteger('GridEnergyExport', 0);
        // Einheit des Rohwerts: 0.001 = W/Wh, 1 = kW/kWh, 1000 = MW/MWh
        $this->RegisterPropertyFloat('GridPowerUnit', 0.001);
        $this->RegisterPropertyFloat('GridEnergyUnit', 0.001);
        $this->RegisterPropertyFloat('GridNominal', 0.0);
        $this->RegisterPropertyBoolean('GridInvert', false);

        // Trafos
        $defaults = [];
        for ($i = 1; $i <= 5; $i++) {
            $defaults[] = [
                'Name'       => 'Trafo ' . $i,
                'Power'      => 0,
                'Apparent'   => 0,
                'Energy'     => 0,
                'PowerUnit'  => 0.001,
                'EnergyUnit' => 0.001,
                'Nominal'    => 0
            ];
        }
        $this->RegisterPropertyString('Transformers', json_encode($defaults));

        // Temperatur
        $this->RegisterPropertyInteger('TemperatureVariable', 0);

        // Strompreis
        $this->RegisterPropertyInteger('PriceMarketData', 0);
        $this->RegisterPropertyInteger('PriceCurrent', 0);
        $this->RegisterPropertyFloat('PriceUnitFactor', 1.0);
        $this->RegisterPropertyInteger('PricePastHours', 0);
        $this->RegisterPropertyInteger('PriceFutureHours', 0);

        // Darstellung
        $this->RegisterPropertyString('Title', 'Energieverteilung');
        $this->RegisterPropertyBoolean('ShowTitle', false);
        $this->RegisterPropertyInteger('TopOffset', 46);
        $this->RegisterPropertyString('Font', 'lokal');
        $this->RegisterPropertyString('TitleFlow', "Energieverteilung Trafo's");
        $this->RegisterPropertyString('TitleTemperature', 'Außentemperatur');
        $this->RegisterPropertyString('TitlePrice', 'Strompreis (EPEX Spot)');
        $this->RegisterPropertyInteger('LogoMedia', 0);
        $this->RegisterPropertyFloat('FlowThreshold', 0.5);
        $this->RegisterPropertyInteger('SlowInterval', 60);

        // Viertelstunden-Lastspitze
        $this->RegisterPropertyString('PeakSource', 'power');
        $this->RegisterPropertyFloat('PeakLimit', 0.0);
        $this->RegisterPropertyInteger('PeakWarnPercent', 90);

        // Aufzeichnung der Gesamtwerte (Summe der Trafos)
        $this->RegisterPropertyInteger('TotalInterval', 10);

        // Abrechnung des Stromanbieters: Monatswerte (Verbrauch kWh, Höchstleistung kW)
        $billing = [];
        $energy = [1346933, 1288060, 1449222, 1166535, 1356589, 1484279, 1496106, 1459933, 1397677, 1434319, 1305370];
        $peak = [2238.9, 2238.9, 2296.6, 2304.6, 2339.2, 2404.8, 2404.8, 2404.8, 2404.8, 2404.8, 2404.8];
        foreach ($energy as $index => $value) {
            $billing[] = ['Year' => 2026, 'Month' => $index + 1, 'Energy' => $value, 'Peak' => $peak[$index]];
        }
        $billing = array_merge(self::ReadBillingText((string) @file_get_contents(__DIR__ . '/abrechnung_2020-2025.csv')), $billing);
        $this->RegisterPropertyString('Billing', json_encode($billing));
        // Höchstwert: auto = je Jahr erkennen, running = laufender Jahreshöchstwert, monthly = Monatshöchstwert
        $this->RegisterPropertyString('BillingPeakMode', 'auto');
        $this->RegisterPropertyBoolean('BillingEditable', true);

        $this->RegisterAttributeString('PeakPrevYear', '');

        $this->RegisterTimer('FlushUpdate', 0, 'IPS_RequestAction($_IPS["TARGET"], "FlushUpdate", 0);');
        $this->RegisterTimer('SlowRefresh', 0, 'IPS_RequestAction($_IPS["TARGET"], "SlowRefresh", 0);');
        $this->RegisterTimer('Quarter', 0, 'IPS_RequestAction($_IPS["TARGET"], "Quarter", 0);');
        $this->RegisterTimer('Totals', 0, 'IPS_RequestAction($_IPS["TARGET"], "Totals", 0);');

        $this->SetVisualizationType(1);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }

        // Alte Nachrichten und Referenzen entfernen
        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $message) {
                if ($message === VM_UPDATE) {
                    $this->UnregisterMessage($senderID, VM_UPDATE);
                }
            }
        }
        foreach ($this->GetReferenceList() as $referenceID) {
            $this->UnregisterReference($referenceID);
        }

        $variables = $this->GetWatchedVariables();
        foreach ($variables as $variableID) {
            $this->RegisterMessage($variableID, VM_UPDATE);
            $this->RegisterReference($variableID);
        }
        $logo = $this->ReadPropertyInteger('LogoMedia');
        if ($logo > 0 && IPS_MediaExists($logo)) {
            $this->RegisterReference($logo);
        }

        $this->SetupPeakVariables();
        $this->SetupTotalVariables();
        $this->UpdateTotals();
        $interval = $this->ReadPropertyInteger('TotalInterval');
        $this->SetTimerInterval('Totals', $interval > 0 && count($this->GetTransformers()) > 0 ? max(1, $interval) * 1000 : 0);
        $this->IntegrateGrid($this->Now());
        $this->ArmQuarterTimer();

        $this->SetBuffer('Slow', '');
        $this->SetBuffer('PriceHash', '');
        $this->SetBuffer('PriceParsed', '');
        $this->SetTimerInterval('SlowRefresh', max(10, $this->ReadPropertyInteger('SlowInterval')) * 1000);

        if (count($variables) === 0) {
            $this->SetStatus(104);
        } elseif ($this->GetArchiveID() === 0) {
            $this->SetStatus(201);
        } else {
            $this->SetStatus(102);
        }

        $this->RefreshSlowValues();
        $this->Broadcast(true);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        switch ($Message) {
            case IPS_KERNELSTARTED:
                $this->ApplyChanges();
                break;
            case VM_UPDATE:
                if (in_array($SenderID, array_column($this->GridParts('P')['parts'], 0), true)) {
                    $this->IntegrateGrid($this->Now());
                }
                // Aktualisierung ohne Wertänderung: nichts zu senden
                if (is_array($Data) && array_key_exists(1, $Data) && !$Data[1]) {
                    break;
                }
                $this->ScheduleFlush();
                break;
        }
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'FlushUpdate':
                $this->SetTimerInterval('FlushUpdate', 0);
                $this->SetBuffer('FlushPending', '');
                $this->Broadcast(false);
                break;

            case 'SlowRefresh':
                $this->RefreshSlowValues();
                $this->Broadcast(false);
                break;

            case 'Bill':
                $request = is_string($Value) ? json_decode($Value, true) : $Value;
                if (is_array($request)) {
                    $this->UpdateVisualizationValue(json_encode($this->BuildBill($request)));
                }
                break;

            case 'ImportBundled':
                echo $this->ImportBilling((string) @file_get_contents(__DIR__ . '/abrechnung_2020-2025.csv'), false);
                break;

            case 'BillSave':
                $request = is_string($Value) ? json_decode($Value, true) : $Value;
                if (is_array($request)) {
                    $this->UpdateVisualizationValue(json_encode($this->SaveBill($request)));
                }
                break;

            case 'History':
                $request = is_string($Value) ? json_decode($Value, true) : $Value;
                if (is_array($request)) {
                    $this->UpdateVisualizationValue(json_encode($this->BuildHistory($request)));
                }
                break;

            case 'Refresh':
                $this->Broadcast(true);
                break;

            case 'ResetPeak':
                $this->ResetPeak();
                $this->Broadcast(false);
                break;

            case 'Totals':
                $this->UpdateTotals();
                break;

            case 'Quarter':
                $this->IntegrateGrid($this->Now());
                $this->ArmQuarterTimer();
                $this->Broadcast(false);
                break;

            default:
                throw new Exception('Invalid Ident: ' . $Ident);
        }
    }

    public function GetVisualizationTile()
    {
        $head = $this->FontCss()
            . '<style>:root{--top:' . max(0, $this->ReadPropertyInteger('TopOffset')) . 'px}</style>';
        $initial = '<script>'
            . 'window.EFV_LOGO=' . json_encode($this->GetLogoDataUri()) . ';'
            . 'handleMessage(' . json_encode($this->BuildMessage(true, false)) . ');'
            . '</script>';
        $html = (string) file_get_contents(__DIR__ . '/module.html');
        return str_replace('<!--%%HEAD%%-->', $head, $html) . $initial;
    }

    /**
     * Schrift Poppins wie bei den anderen Kachel-Modulen:
     * lokal aus webfront/user/fonts (URL /user/fonts/), von Google Fonts oder Arial.
     */
    private function FontCss(): string
    {
        $mode = $this->ReadPropertyString('Font');
        if ($mode === 'google') {
            return "<style>@import url('https://fonts.googleapis.com/css2?family=Poppins:wght@400;600;700&display=swap');</style>";
        }
        if ($mode !== 'lokal') {
            return '';
        }
        $dir = IPS_GetKernelDir() . 'webfront' . DIRECTORY_SEPARATOR . 'user' . DIRECTORY_SEPARATOR . 'fonts' . DIRECTORY_SEPARATOR;
        $cuts = [400 => 'Poppins-Regular', 600 => 'Poppins-SemiBold', 700 => 'Poppins-Bold'];
        $formats = ['woff2' => 'woff2', 'woff' => 'woff', 'ttf' => 'truetype'];
        $css = '';
        foreach ($cuts as $weight => $base) {
            foreach ($formats as $ext => $format) {
                if (is_file($dir . $base . '.' . $ext)) {
                    $css .= "@font-face{font-family:'Poppins';font-style:normal;font-weight:$weight;font-display:block;"
                        . "src:local('" . str_replace('-', ' ', $base) . "'),local('$base'),"
                        . "url('/user/fonts/" . rawurlencode($base . '.' . $ext) . "') format('$format');}";
                    break;
                }
            }
        }
        return $css === '' ? '' : '<style>' . $css . '</style>';
    }

    // ---------------------------------------------------------------------
    //  Konfiguration
    // ---------------------------------------------------------------------

    private function GetTransformers(): array
    {
        $list = json_decode($this->ReadPropertyString('Transformers'), true);
        return is_array($list) ? array_values($list) : [];
    }

    private function GetWatchedVariables(): array
    {
        $ids = [
            $this->ReadPropertyInteger('GridPower'),
            $this->ReadPropertyInteger('GridApparent'),
            $this->ReadPropertyInteger('GridEnergyImport'),
            $this->ReadPropertyInteger('GridEnergyExport'),
            $this->ReadPropertyInteger('TemperatureVariable'),
            $this->ReadPropertyInteger('PriceMarketData'),
            $this->ReadPropertyInteger('PriceCurrent')
        ];
        foreach ($this->GetTransformers() as $trafo) {
            $ids[] = (int) ($trafo['Power'] ?? 0);
            $ids[] = (int) ($trafo['Apparent'] ?? 0);
            $ids[] = (int) ($trafo['Energy'] ?? 0);
        }
        $result = [];
        foreach ($ids as $id) {
            if ($id > 0 && IPS_VariableExists($id)) {
                $result[$id] = $id;
            }
        }
        return array_values($result);
    }

    /**
     * Löst einen Knoten-Schlüssel (grid, t0..tn, temp) und eine Messgröße
     * (P, S, E, EX, T) in Variable + Umrechnungsfaktor auf.
     * Es werden ausschließlich konfigurierte Variablen herausgegeben.
     */
    private function ResolveSeries(string $key, string $metric): ?array
    {
        if ($key === 'temp') {
            return ['id' => $this->ReadPropertyInteger('TemperatureVariable'), 'factor' => 1.0, 'unit' => '°C', 'kind' => 'line'];
        }
        if ($key === 'peak') {
            return ['id' => (int) @$this->GetIDForIdent('Q15Last'), 'factor' => 1.0, 'unit' => 'kW', 'kind' => 'qbar'];
        }
        if ($key === 'total') {
            $meta = ['P' => ['TotalP', 'kW', 'line'], 'S' => ['TotalS', 'kVA', 'line'], 'E' => ['TotalE', 'kWh', 'bar']];
            if (!isset($meta[$metric]) || count($this->TrafoParts($metric)) === 0) {
                return null;
            }
            return ['id' => (int) @$this->GetIDForIdent($meta[$metric][0]), 'factor' => 1.0, 'unit' => $meta[$metric][1], 'kind' => $meta[$metric][2]];
        }
        if ($key === 'grid') {
            $meta = ['P' => ['kW', 'line'], 'S' => ['kVA', 'line'], 'E' => ['kWh', 'bar'], 'EX' => ['kWh', 'bar']];
            if (!isset($meta[$metric])) {
                return null;
            }
            $source = $this->GridParts($metric);
            $first = $source['parts'][0] ?? [0, 1.0];
            return ['id' => $first[0], 'factor' => $first[1], 'parts' => $source['parts'], 'calc' => $source['calc'],
                'unit' => $meta[$metric][0], 'kind' => $meta[$metric][1]];
        }
        if (preg_match('/^t(\d+)$/', $key, $m)) {
            $list = $this->GetTransformers();
            $trafo = $list[(int) $m[1]] ?? null;
            if ($trafo === null) {
                return null;
            }
            $columns = ['P' => ['Power', 'PowerUnit', 'kW', 'line'], 'S' => ['Apparent', 'PowerUnit', 'kVA', 'line'], 'E' => ['Energy', 'EnergyUnit', 'kWh', 'bar']];
            if (isset($columns[$metric])) {
                [$column, $unitColumn, $unit, $kind] = $columns[$metric];
                $id = (int) ($trafo[$column] ?? 0);
                return ['id' => $id, 'factor' => $this->Factor($id, $trafo[$unitColumn] ?? 0), 'unit' => $unit, 'kind' => $kind];
            }
        }
        return null;
    }

    /**
     * Quelle eines Netzwerts: die konfigurierte Netzvariable oder, wenn keine
     * zugewiesen ist bzw. sie nicht mehr existiert, die Summe der Trafo-Variablen.
     * Rückgabe: parts = [[VariablenID, Faktor], ...], calc = aus Trafos berechnet
     */
    private function GridParts(string $metric): array
    {
        $sign = $this->ReadPropertyBoolean('GridInvert') ? -1.0 : 1.0;
        $map = [
            'P'  => ['GridPower', 'GridPowerUnit', $sign, 'Power', 'PowerUnit'],
            'S'  => ['GridApparent', 'GridPowerUnit', 1.0, 'Apparent', 'PowerUnit'],
            'E'  => ['GridEnergyImport', 'GridEnergyUnit', 1.0, 'Energy', 'EnergyUnit'],
            'EX' => ['GridEnergyExport', 'GridEnergyUnit', 1.0, null, null]
        ];
        if (!isset($map[$metric])) {
            return ['parts' => [], 'calc' => false];
        }
        [$property, $unitProperty, $sign, $column, $unitColumn] = $map[$metric];
        $id = $this->ReadPropertyInteger($property);
        if ($id > 0 && IPS_VariableExists($id)) {
            return ['parts' => [[$id, $this->Factor($id, $this->ReadPropertyFloat($unitProperty)) * $sign]], 'calc' => false];
        }
        $parts = $column !== null ? $this->TrafoParts($metric) : [];
        return ['parts' => $parts, 'calc' => count($parts) > 0];
    }

    /** Variablen aller Trafos für eine Messgröße (P, S, E) als [[VariablenID, Faktor], ...] */
    private function TrafoParts(string $metric): array
    {
        $columns = ['P' => ['Power', 'PowerUnit'], 'S' => ['Apparent', 'PowerUnit'], 'E' => ['Energy', 'EnergyUnit']];
        if (!isset($columns[$metric])) {
            return [];
        }
        [$column, $unitColumn] = $columns[$metric];
        $parts = [];
        foreach ($this->GetTransformers() as $trafo) {
            $tid = (int) ($trafo[$column] ?? 0);
            if ($tid > 0 && IPS_VariableExists($tid)) {
                $parts[] = [$tid, $this->Factor($tid, $trafo[$unitColumn] ?? 0)];
            }
        }
        return $parts;
    }

    /** Summe nur, wenn jede Variable einen Wert liefert (sonst null) */
    private function ReadAllParts(array $parts): ?float
    {
        if (count($parts) === 0) {
            return null;
        }
        $sum = 0.0;
        foreach ($parts as $part) {
            $value = $this->ReadScaled($part[0], $part[1]);
            if ($value === null) {
                return null;
            }
            $sum += $value;
        }
        return round($sum, 6);
    }

    private function ReadSeries(?array $series): ?float
    {
        return $series === null ? null : $this->ReadScaled($series['id'], $series['factor']);
    }

    // ---------------------------------------------------------------------
    //  Einheiten
    // ---------------------------------------------------------------------

    /**
     * Umrechnungsfaktor des Rohwerts nach kW/kVA/kWh laut Einstellung im Formular.
     * Profil bzw. Darstellung der Variable werden bewusst nicht ausgewertet: Sie
     * können den Rohwert umgerechnet anzeigen (z. B. Rohwert W, Anzeige kW).
     */
    private function Factor(int $variableID, $configured): float
    {
        $configured = (float) $configured;
        return $configured > 0 ? $configured : 1.0;
    }

    /** Hinweise für das Formular: Variable zugewiesen, aber keine Einheit gewählt */
    private function UnitWarnings(): array
    {
        $checks = [];
        $label = $this->ReadPropertyString('GridName');
        $checks[] = [$label . ' – Leistung', [$this->ReadPropertyInteger('GridPower'), $this->ReadPropertyInteger('GridApparent')], $this->ReadPropertyFloat('GridPowerUnit')];
        $checks[] = [$label . ' – Wirkarbeit', [$this->ReadPropertyInteger('GridEnergyImport'), $this->ReadPropertyInteger('GridEnergyExport')], $this->ReadPropertyFloat('GridEnergyUnit')];
        foreach ($this->GetTransformers() as $index => $trafo) {
            $name = (string) ($trafo['Name'] ?? ('Trafo ' . ($index + 1)));
            $checks[] = [$name . ' – Leistung', [(int) ($trafo['Power'] ?? 0), (int) ($trafo['Apparent'] ?? 0)], (float) ($trafo['PowerUnit'] ?? 0)];
            $checks[] = [$name . ' – Wirkarbeit', [(int) ($trafo['Energy'] ?? 0)], (float) ($trafo['EnergyUnit'] ?? 0)];
        }
        $warnings = [];
        foreach ($checks as [$caption, $ids, $configured]) {
            $used = array_filter($ids, function ($id)
            {
                return $id > 0;
            });
            if (count($used) > 0 && $configured <= 0) {
                $warnings[] = '⚠ ' . $caption . ': keine Einheit gewählt – bitte die Einheit des Rohwerts einstellen (bis dahin wird k angenommen).';
            }
        }
        return $warnings;
    }

    public function GetConfigurationForm()
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        // Neue Zeilen der Abrechnung mit dem aktuellen Jahr vorbelegen
        $this->SetBillingAddYear($form['elements'], (int) date('Y'));
        $warnings = $this->UnitWarnings();
        if (count($warnings) > 0) {
            $items = [];
            foreach ($warnings as $warning) {
                $items[] = ['type' => 'Label', 'caption' => $warning];
            }
            array_unshift($form['elements'], ['type' => 'ExpansionPanel', 'caption' => 'Einheiten prüfen (' . count($warnings) . ')', 'expanded' => true, 'items' => $items]);
        }
        return json_encode($form);
    }

    private function SetBillingAddYear(array &$elements, int $year): void
    {
        foreach ($elements as &$element) {
            if (($element['name'] ?? '') === 'Billing' && isset($element['columns'])) {
                foreach ($element['columns'] as &$column) {
                    if ($column['name'] === 'Year') {
                        $column['add'] = $year;
                    }
                }
                unset($column);
            }
            if (isset($element['items']) && is_array($element['items'])) {
                $this->SetBillingAddYear($element['items'], $year);
            }
        }
        unset($element);
    }

    /** Summe der aktuellen Werte; null, wenn kein Teil einen Wert liefert */
    private function ReadParts(array $parts): ?float
    {
        $sum = null;
        foreach ($parts as $part) {
            $value = $this->ReadScaled($part[0], $part[1]);
            if ($value !== null) {
                $sum = ($sum ?? 0.0) + $value;
            }
        }
        return $sum === null ? null : round($sum, 6);
    }

    private function HasGridPower(): bool
    {
        return count($this->GridParts('P')['parts']) > 0;
    }

    // ---------------------------------------------------------------------
    //  Live-Werte
    // ---------------------------------------------------------------------

    /** Ab 1 s nach dem letzten Update sofort senden, sonst bündeln (höchstens 1 Update je Sekunde) */
    private function ScheduleFlush(): void
    {
        if ($this->GetBuffer('FlushPending') === '1') {
            return;
        }
        $wait = (int) $this->GetBuffer('LastFlush') + 1000 - (int) round(microtime(true) * 1000);
        if ($wait <= 0) {
            $this->Broadcast(false);
            return;
        }
        $this->SetBuffer('FlushPending', '1');
        $this->SetTimerInterval('FlushUpdate', $wait);
    }

    /** An alle offenen Kacheln senden. Ohne Änderungen wird nichts gesendet. */
    private function Broadcast(bool $full): void
    {
        $message = $this->BuildMessage($full, true);
        $this->SetBuffer('LastFlush', (string) (int) round(microtime(true) * 1000));
        if ($message !== null) {
            $this->UpdateVisualizationValue($message);
        }
    }

    /**
     * Vollständiger Zustand (type state) oder nur die geänderten Werte seit dem
     * letzten Senden (type delta). $remember = false für die Erstanzeige einer
     * einzelnen Kachel, damit der Stand der übrigen Kacheln unberührt bleibt.
     */
    private function BuildMessage(bool $full, bool $remember): ?string
    {
        $state = $this->BuildState();
        $price = $this->GetPriceData();
        $priceHash = md5(json_encode($price['items']));
        $old = json_decode($this->GetBuffer('Sent'), true);
        $message = ['nowMs' => (int) round(microtime(true) * 1000), 'tz' => (int) date('Z')];

        if ($full || !is_array($old)) {
            $message['type'] = 'state';
            $message += $state;
            $message['price'] = $price;
        } else {
            $diff = self::Diff($state, $old);
            $priceChanged = $priceHash !== $this->GetBuffer('PriceHash');
            if ($diff === null && !$priceChanged) {
                return null;
            }
            $message['type'] = 'delta';
            $message['d'] = self::ToObject($diff === null ? [] : $diff[0]);
            if ($priceChanged) {
                $message['price'] = $price;
            }
        }
        if ($remember) {
            $this->SetBuffer('Sent', json_encode($state));
            $this->SetBuffer('PriceHash', $priceHash);
        }
        return json_encode($message);
    }

    /** Unterschied zweier Zustände; null = unverändert, sonst [Teil-Zustand] */
    private static function Diff($new, $old): ?array
    {
        if (is_array($new) && is_array($old) && count($new) === count($old)) {
            $diff = [];
            foreach ($new as $key => $value) {
                if (!array_key_exists($key, $old)) {
                    $diff[$key] = $value;
                    continue;
                }
                $sub = self::Diff($value, $old[$key]);
                if ($sub !== null) {
                    $diff[$key] = $sub[0];
                }
            }
            return count($diff) > 0 ? [$diff] : null;
        }
        if (is_float($new) && is_numeric($old) && (float) $old === $new) {
            return null;
        }
        return $new === $old ? null : [$new];
    }

    /** Arrays als JSON-Objekte kodieren, damit Teil-Listen (z. B. nur Trafo 3) eindeutig bleiben */
    private static function ToObject($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        $object = new stdClass();
        foreach ($value as $key => $item) {
            $object->{$key} = self::ToObject($item);
        }
        return $object;
    }

    private function BuildState(): array
    {
        $slow = json_decode($this->GetBuffer('Slow'), true);
        if (!is_array($slow)) {
            $slow = [];
        }

        // Netzwerte: gemessen oder, falls nicht zugewiesen, Summe der Trafos
        $gP = $this->GridParts('P');
        $gS = $this->GridParts('S');
        $gE = $this->GridParts('E');
        $gEX = $this->GridParts('EX');
        $grid = [
            'name'     => $this->ReadPropertyString('GridName'),
            'P'        => $this->ReadParts($gP['parts']),
            'S'        => $this->ReadParts($gS['parts']),
            'E'        => $this->ReadParts($gE['parts']),
            'EX'       => $this->ReadParts($gEX['parts']),
            'calc'     => ['P' => $gP['calc'], 'S' => $gS['calc'], 'E' => $gE['calc']],
            'Etoday'   => $slow['grid']['E'] ?? null,
            'EXtoday'  => $slow['grid']['EX'] ?? null,
            'nominal'  => $this->ReadPropertyFloat('GridNominal'),
            'hasS'     => count($gS['parts']) > 0,
            'hasE'     => count($gE['parts']) > 0,
            'hasEX'    => count($gEX['parts']) > 0
        ];

        $trafos = [];
        foreach ($this->GetTransformers() as $index => $trafo) {
            $key = 't' . $index;
            $trafos[] = [
                'name'    => (string) ($trafo['Name'] ?? ('Trafo ' . ($index + 1))),
                'P'       => $this->ReadSeries($this->ResolveSeries($key, 'P')),
                'S'       => $this->ReadSeries($this->ResolveSeries($key, 'S')),
                'E'       => $this->ReadSeries($this->ResolveSeries($key, 'E')),
                'Etoday'  => $slow['t' . $index]['E'] ?? null,
                'nominal' => (float) ($trafo['Nominal'] ?? 0),
                'hasS'    => (int) ($trafo['Apparent'] ?? 0) > 0,
                'hasE'    => (int) ($trafo['Energy'] ?? 0) > 0
            ];
        }

        $tempID = $this->ReadPropertyInteger('TemperatureVariable');
        $temp = [
            'enabled' => $tempID > 0,
            'value'   => $this->ReadScaled($tempID, 1.0),
            'min'     => $slow['temp']['min'] ?? null,
            'max'     => $slow['temp']['max'] ?? null
        ];

        $peak = $this->GetPeakState();
        if ($peak !== null) {
            // abgeleitete Werte berechnet die Kachel sekundengenau selbst
            unset($peak['avg'], $peak['proj'], $peak['level']);
        }
        $price = $this->GetPriceData();
        return [
            'peak'   => $peak,
            'pc'     => $price['current'],
            'cfg'    => [
                'title'      => $this->ReadPropertyString('Title'),
                'showTitle'  => $this->ReadPropertyBoolean('ShowTitle'),
                'slow'       => max(10, $this->ReadPropertyInteger('SlowInterval')),
                'titleFlow'  => $this->ReadPropertyString('TitleFlow'),
                'titleTemp'  => $this->ReadPropertyString('TitleTemperature'),
                'titlePrice' => $this->ReadPropertyString('TitlePrice'),
                'threshold'  => $this->ReadPropertyFloat('FlowThreshold'),
                'pricePast'  => $this->ReadPropertyInteger('PricePastHours'),
                'hasBill'    => count($this->BillingData()) > 0 || $this->ReadPropertyBoolean('BillingEditable'),
                'billEdit'   => $this->ReadPropertyBoolean('BillingEditable'),
                'hasPrice'   => $this->ReadPropertyInteger('PriceMarketData') > 0 || $this->ReadPropertyInteger('PriceCurrent') > 0
            ],
            'grid'   => $grid,
            'trafos' => $trafos,
            'total'  => $this->GetTotalState($trafos),
            'temp'   => $temp
        ];
    }

    private function ReadScaled(int $variableID, float $factor): ?float
    {
        if ($variableID <= 0 || !IPS_VariableExists($variableID)) {
            return null;
        }
        $value = GetValue($variableID);
        if (!is_numeric($value)) {
            return null;
        }
        return round((float) $value * $factor, 6);
    }

    // ---------------------------------------------------------------------
    //  Strompreis (Symcon-Modul "Strompreis", Variable "Marktdaten")
    // ---------------------------------------------------------------------

    private $priceMemo = null;

    private function GetPriceData(): array
    {
        if ($this->priceMemo !== null) {
            return $this->priceMemo;
        }
        $items = $this->ParsedMarketData();
        $now = time();
        $from = $now - $this->ReadPropertyInteger('PricePastHours') * 3600;
        $future = $this->ReadPropertyInteger('PriceFutureHours');
        $until = $future > 0 ? $now + $future * 3600 : PHP_INT_MAX;
        $current = null;
        $filtered = [];
        foreach ($items as $item) {
            if ($item[0] <= $now && $now < $item[1]) {
                $current = $item[2];
            }
            if ($item[1] > $from && $item[0] < $until) {
                $filtered[] = $item;
            }
        }
        $currentID = $this->ReadPropertyInteger('PriceCurrent');
        if ($currentID > 0 && IPS_VariableExists($currentID)) {
            $current = round((float) GetValue($currentID), 3);
        }
        $this->priceMemo = ['items' => $filtered, 'current' => $current, 'unit' => 'ct'];
        return $this->priceMemo;
    }

    /** Marktdaten nur neu einlesen, wenn sich der Inhalt der Variable geändert hat */
    private function ParsedMarketData(): array
    {
        $marketID = $this->ReadPropertyInteger('PriceMarketData');
        if ($marketID <= 0 || !IPS_VariableExists($marketID)) {
            return [];
        }
        $text = (string) GetValue($marketID);
        $hash = md5($text);
        $cache = json_decode($this->GetBuffer('PriceParsed'), true);
        if (is_array($cache) && ($cache['h'] ?? '') === $hash) {
            return $cache['i'];
        }
        $items = $this->ParseMarketData($text);
        $this->SetBuffer('PriceParsed', json_encode(['h' => $hash, 'i' => $items]));
        return $items;
    }

    private function ParseMarketData(string $text): array
    {
        $factor = $this->ReadPropertyFloat('PriceUnitFactor');
        $items = [];
        $raw = json_decode($text, true);
        if (is_array($raw) && isset($raw['data']) && is_array($raw['data'])) {
            $raw = $raw['data'];
        }
        if (is_array($raw)) {
            foreach ($raw as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $start = $this->ParseTime($row['start'] ?? $row['start_timestamp'] ?? $row['startsAt'] ?? $row['from'] ?? null);
                $end = $this->ParseTime($row['end'] ?? $row['end_timestamp'] ?? $row['endsAt'] ?? $row['to'] ?? null);
                if (isset($row['price'])) {
                    $value = (float) $row['price'] * $factor;
                } elseif (isset($row['total'])) {
                    $value = (float) $row['total'] * $factor;
                } elseif (isset($row['marketprice'])) {
                    $value = (float) $row['marketprice'] / 10; // aWATTar-Rohdaten: €/MWh
                } else {
                    continue;
                }
                if ($start === null) {
                    continue;
                }
                $items[] = [$start, $end, round($value, 3)];
            }
        }

        usort($items, function ($a, $b)
        {
            return $a[0] <=> $b[0];
        });
        $count = count($items);
        for ($i = 0; $i < $count; $i++) {
            if ($items[$i][1] === null) {
                $items[$i][1] = ($i + 1 < $count) ? $items[$i + 1][0] : $items[$i][0] + 3600;
            }
        }

        return $items;
    }

    private function ParseTime($value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            $ts = (float) $value;
            return (int) ($ts > 100000000000 ? $ts / 1000 : $ts); // Millisekunden erkennen
        }
        $ts = strtotime((string) $value);
        return $ts === false ? null : $ts;
    }

    // ---------------------------------------------------------------------
    //  Archiv: Tageswerte (gecacht) und Verläufe
    // ---------------------------------------------------------------------

    private function GetArchiveID(): int
    {
        $list = IPS_GetInstanceListByModuleID(self::ARCHIVE_GUID);
        return count($list) > 0 ? $list[0] : 0;
    }

    private function IsLogged(int $archiveID, int $variableID): bool
    {
        return $archiveID > 0 && $variableID > 0 && IPS_VariableExists($variableID)
            && AC_GetLoggingStatus($archiveID, $variableID);
    }

    private function RefreshSlowValues(): void
    {
        $archiveID = $this->GetArchiveID();
        $todayStart = mktime(0, 0, 0);
        $slow = [];

        $grid = $this->ResolveSeries('grid', 'E');
        $slow['grid']['E'] = $this->EnergySince($archiveID, $grid, $todayStart);
        $grid = $this->ResolveSeries('grid', 'EX');
        $slow['grid']['EX'] = $this->EnergySince($archiveID, $grid, $todayStart);

        foreach ($this->GetTransformers() as $index => $trafo) {
            $slow['t' . $index]['E'] = $this->EnergySince($archiveID, $this->ResolveSeries('t' . $index, 'E'), $todayStart);
        }

        $tempID = $this->ReadPropertyInteger('TemperatureVariable');
        if ($this->IsLogged($archiveID, $tempID)) {
            $values = @AC_GetAggregatedValues($archiveID, $tempID, self::AGG_DAY, $todayStart, time(), 0);
            if (is_array($values) && count($values) > 0) {
                $slow['temp'] = ['min' => round((float) $values[0]['Min'], 2), 'max' => round((float) $values[0]['Max'], 2)];
            }
        }

        $this->SetBuffer('Slow', json_encode($slow));
    }

    /** Verbrauch eines Zählers seit $start in kWh */
    private function EnergySince(int $archiveID, ?array $series, int $start): ?float
    {
        if ($series !== null && !empty($series['calc'])) {
            // Summe der Trafos: nur vollständig, wenn jeder Trafo-Zähler geliefert hat
            $sum = 0.0;
            foreach ($series['parts'] as $part) {
                $value = $this->EnergySince($archiveID, ['id' => $part[0], 'factor' => $part[1]], $start);
                if ($value === null) {
                    return null;
                }
                $sum += $value;
            }
            return round($sum, 3);
        }
        if ($series === null || !$this->IsLogged($archiveID, $series['id'])) {
            return null;
        }
        $id = $series['id'];
        if (AC_GetAggregationType($archiveID, $id) === 1) {
            // Zähler-Aggregation: Avg enthält den Verbrauch des Zeitraums
            $values = @AC_GetAggregatedValues($archiveID, $id, self::AGG_DAY, $start, time(), 0);
            if (!is_array($values)) {
                return null;
            }
            $sum = 0.0;
            foreach ($values as $row) {
                $sum += (float) $row['Avg'];
            }
            return round($sum * $series['factor'], 3);
        }
        // Standard-Aggregation: aktueller Stand minus letzter Stand vor $start
        $before = @AC_GetLoggedValues($archiveID, $id, 0, $start - 1, 1);
        if (!is_array($before) || count($before) === 0) {
            $before = @AC_GetLoggedValues($archiveID, $id, $start, time(), 0);
            if (!is_array($before) || count($before) === 0) {
                return null;
            }
            $before = [end($before)]; // ältester Wert des Tages
        }
        return round(((float) GetValue($id) - (float) $before[0]['Value']) * $series['factor'], 3);
    }

    /** Messgrößen, die für einen Knoten konfiguriert sind */
    private function MetricsFor(string $key): array
    {
        if ($key === 'peak') {
            $candidates = ['Q'];
        } elseif ($key === 'total') {
            $candidates = ['P', 'S', 'E'];
        } else {
            $candidates = $key === 'temp' ? ['T'] : ($key === 'grid' ? ['P', 'S', 'E', 'EX'] : ['P', 'S', 'E']);
        }
        $result = [];
        foreach ($candidates as $metric) {
            $series = $this->ResolveSeries($key, $metric);
            if ($series !== null && isset($series['parts']) && count($series['parts']) > 0) {
                $result[] = $metric;
            } elseif ($series !== null && !isset($series['parts']) && $series['id'] > 0 && IPS_VariableExists($series['id'])) {
                $result[] = $metric;
            }
        }
        return $result;
    }

    private function BuildHistory(array $request): array
    {
        $key = (string) ($request['key'] ?? '');
        $range = (string) ($request['range'] ?? 'day');
        $offset = min(0, (int) ($request['offset'] ?? 0));

        // Zeitraum bestimmen
        $y = (int) date('Y');
        $m = (int) date('n');
        $d = (int) date('j');
        switch ($range) {
            case 'week':
                $dow = (int) date('N');
                $from = mktime(0, 0, 0, $m, $d - ($dow - 1) + 7 * $offset, $y);
                $to = mktime(0, 0, 0, $m, $d - ($dow - 1) + 7 * ($offset + 1), $y);
                break;
            case 'month':
                $from = mktime(0, 0, 0, $m + $offset, 1, $y);
                $to = mktime(0, 0, 0, $m + $offset + 1, 1, $y);
                break;
            default:
                $range = 'day';
                $from = mktime(0, 0, 0, $m, $d + $offset, $y);
                $to = mktime(0, 0, 0, $m, $d + $offset + 1, $y);
        }

        $response = [
            'type'   => 'history',
            'rid'    => $request['rid'] ?? null,
            'key'    => $key,
            'range'  => $range,
            'offset' => $offset,
            'from'   => $from,
            'to'     => $to,
            'series' => []
        ];

        $archiveID = $this->GetArchiveID();
        if ($archiveID === 0) {
            return $response + ['error' => 'Kein Archiv vorhanden.'];
        }
        $queryTo = min($to, time());
        foreach ($this->MetricsFor($key) as $metric) {
            $series = $this->ResolveSeries($key, $metric);
            $result = $this->BuildSeries($archiveID, $series, $metric, $range, $from, $queryTo);
            if ($key === 'total') {
                $result = $this->CompleteTotalSeries($archiveID, $series, $result, $metric, $range, $from, $queryTo);
            }
            $response['series'][] = $result;
        }
        if (count($response['series']) === 0) {
            $response['error'] = 'Keine Variablen konfiguriert.';
        }
        if ($key === 'peak') {
            $response['lines'] = $this->PeakReferenceLines($from, $range);
        }
        return $response;
    }

    private function BuildSeries(int $archiveID, array $series, string $metric, string $range, int $from, int $queryTo): array
    {
        if (!empty($series['calc'])) {
            return $this->BuildSumSeries($archiveID, $series, $metric, $range, $from, $queryTo);
        }
        $result = ['metric' => $metric, 'kind' => $series['kind'], 'unit' => $series['unit'], 'points' => []];
        $id = $series['id'];
        if (!$this->IsLogged($archiveID, $id)) {
            return $result + ['error' => 'Die Variable wird nicht im Archiv geloggt.'];
        }
        $factor = $series['factor'];
        $points = [];

        if ($series['kind'] === 'qbar') {
            if ($range === 'day') {
                // Einzelne Viertelstunden; der Wert wird kurz nach Intervallende geschrieben
                $values = @AC_GetLoggedValues($archiveID, $id, $from + 1, $queryTo + 60, 0);
                foreach (is_array($values) ? $values : [] as $row) {
                    $start = self::QuarterStart((int) $row['TimeStamp']) - 900;
                    if ($start >= $from && $start < $queryTo) {
                        $points[] = [$start, round((float) $row['Value'], 3)];
                    }
                }
            } else {
                // Höchste Viertelstunde je Tag
                $values = @AC_GetAggregatedValues($archiveID, $id, self::AGG_DAY, $from, $queryTo, 0);
                foreach (is_array($values) ? $values : [] as $row) {
                    $points[] = [(int) $row['TimeStamp'], round((float) $row['Max'], 3)];
                }
            }
        } elseif ($series['kind'] === 'bar') {
            // Wirkarbeit: Stunden (Tag) bzw. Tage (Woche/Monat)
            $span = $range === 'day' ? self::AGG_HOUR : self::AGG_DAY;
            $isCounter = AC_GetAggregationType($archiveID, $id) === 1;
            $values = @AC_GetAggregatedValues($archiveID, $id, $span, $from, $queryTo, 0);
            foreach (is_array($values) ? $values : [] as $row) {
                $v = $isCounter ? (float) $row['Avg'] : ((float) $row['Max'] - (float) $row['Min']);
                $points[] = [(int) $row['TimeStamp'], round($v * $factor, 3)];
            }
        } else {
            // Leistung/Temperatur: 5 Minuten (Tag) bzw. Stunden (Woche/Monat), Ø mit Min/Max
            $span = $range === 'day' ? self::AGG_5MIN : self::AGG_HOUR;
            $values = @AC_GetAggregatedValues($archiveID, $id, $span, $from, $queryTo, 0);
            foreach (is_array($values) ? $values : [] as $row) {
                $avg = (float) $row['Avg'] * $factor;
                $a = (float) $row['Min'] * $factor;
                $b = (float) $row['Max'] * $factor;
                $points[] = [(int) $row['TimeStamp'], round($avg, 3), round(min($a, $b), 3), round(max($a, $b), 3)];
            }
        }
        usort($points, function ($a, $b)
        {
            return $a[0] <=> $b[0];
        });
        $result['points'] = $points;
        return $result;
    }

    /** Verlauf als Summe mehrerer Variablen (Netz aus der Summe der Trafos) */
    private function BuildSumSeries(int $archiveID, array $series, string $metric, string $range, int $from, int $queryTo): array
    {
        $result = ['metric' => $metric, 'kind' => $series['kind'], 'unit' => $series['unit'], 'calc' => true, 'points' => []];
        $sum = [];
        $count = [];
        foreach ($series['parts'] as $part) {
            $single = $this->BuildSeries($archiveID, ['id' => $part[0], 'factor' => $part[1], 'kind' => $series['kind'], 'unit' => $series['unit']],
                $metric, $range, $from, $queryTo);
            if (isset($single['error'])) {
                return $result + ['error' => 'Summe der Trafos: ' . IPS_GetName($part[0]) . ' (#' . $part[0] . ') wird nicht im Archiv geloggt.'];
            }
            foreach ($single['points'] as $point) {
                $ts = $point[0];
                if (!isset($sum[$ts])) {
                    $sum[$ts] = array_fill(0, count($point) - 1, 0.0);
                    $count[$ts] = 0;
                }
                for ($i = 1; $i < count($point); $i++) {
                    $sum[$ts][$i - 1] += $point[$i];
                }
                $count[$ts]++;
            }
        }
        // Nur Zeitpunkte, zu denen alle Trafos Werte haben
        $total = count($series['parts']);
        ksort($sum);
        foreach ($sum as $ts => $values) {
            if ($count[$ts] === $total) {
                $result['points'][] = array_merge([$ts], array_map(function ($v)
                {
                    return round($v, 3);
                }, $values));
            }
        }
        return $result;
    }

    // ---------------------------------------------------------------------
    //  Abrechnung des Stromanbieters
    // ---------------------------------------------------------------------

    /** Monatswerte laut Abrechnung je Jahr: [Jahr => [Monat => ['e' => kWh, 'p' => kW]]] */
    private function BillingData(): array
    {
        $list = json_decode($this->ReadPropertyString('Billing'), true);
        $data = [];
        foreach (is_array($list) ? $list : [] as $row) {
            $year = (int) ($row['Year'] ?? 0);
            $month = (int) ($row['Month'] ?? 0);
            if ($year < 2000 || $month < 1 || $month > 12) {
                continue;
            }
            $energy = (float) ($row['Energy'] ?? 0);
            $peak = (float) ($row['Peak'] ?? 0);
            $data[$year][$month] = ['e' => $energy > 0 ? $energy : null, 'p' => $peak > 0 ? $peak : null];
        }
        ksort($data);
        return $data;
    }

    /**
     * Laufender Jahreshöchstwert (steigt nur) oder Monatshöchstwert?
     * Automatisch: laufend, wenn die Werte des Jahres nie sinken und mindestens einer wiederholt wird.
     */
    private function BillingRunning(array $months): bool
    {
        $mode = $this->ReadPropertyString('BillingPeakMode');
        if ($mode === 'running' || $mode === 'monthly') {
            return $mode === 'running';
        }
        ksort($months);
        $previous = null;
        $repeat = false;
        $count = 0;
        foreach ($months as $values) {
            if ($values['p'] === null) {
                continue;
            }
            $count++;
            if ($previous !== null) {
                if ($values['p'] < $previous) {
                    return false;
                }
                $repeat = $repeat || abs($values['p'] - $previous) < 0.001;
            }
            $previous = $values['p'];
        }
        return $count <= 1 || $repeat;
    }

    /**
     * Monatswerte aus Text einlesen: je Zeile „Jahr;Monat;Verbrauch;Höchstwert“
     * (Trennzeichen ; , oder Tab, Zahlen auch im deutschen Format, z. B. 1.305.370 und 2.404,8)
     */
    private static function ReadBillingText(string $text): array
    {
        $rows = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            $line = trim($line);
            if ($line === '' || !preg_match('/^\d{4}/', $line)) {
                continue;
            }
            $fields = preg_split('/\t|;/', $line);
            if (count($fields) < 3) {
                $fields = explode(',', $line);
            }
            if (count($fields) < 3) {
                continue;
            }
            $number = function ($text)
            {
                $text = trim(str_replace(['kWh', 'kW', ' '], '', (string) $text));
                if ($text === '') {
                    return 0.0;
                }
                if (strpos($text, ',') !== false) {
                    $text = str_replace(['.', ','], ['', '.'], $text);
                } elseif (substr_count($text, '.') > 1 || preg_match('/^\d{1,3}\.\d{3}$/', $text)) {
                    $text = str_replace('.', '', $text);
                }
                return is_numeric($text) ? (float) $text : 0.0;
            };
            $year = (int) $fields[0];
            $month = (int) $fields[1];
            if ($year < 2000 || $year > 2100 || $month < 1 || $month > 12) {
                continue;
            }
            $rows[] = ['Year' => $year, 'Month' => $month, 'Energy' => $number($fields[2]), 'Peak' => $number($fields[3] ?? '')];
        }
        return $rows;
    }

    /**
     * Abrechnungswerte importieren (EFV_ImportBilling). $Data: Text wie in ReadBillingText oder JSON-Liste
     * mit Year/Month/Energy/Peak. $Overwrite = false ergänzt nur fehlende Monate.
     */
    public function ImportBilling(string $Data, bool $Overwrite = true): string
    {
        $rows = json_decode($Data, true);
        if (!is_array($rows)) {
            $rows = self::ReadBillingText($Data);
        }
        if (count($rows) === 0) {
            return 'Keine gültigen Zeilen gefunden.';
        }
        $list = json_decode($this->ReadPropertyString('Billing'), true);
        $byKey = [];
        foreach (is_array($list) ? $list : [] as $row) {
            $byKey[sprintf('%04d-%02d', (int) $row['Year'], (int) $row['Month'])] = $row;
        }
        $added = 0;
        $changed = 0;
        foreach ($rows as $row) {
            $key = sprintf('%04d-%02d', (int) $row['Year'], (int) $row['Month']);
            $new = ['Year' => (int) $row['Year'], 'Month' => (int) $row['Month'], 'Energy' => (float) ($row['Energy'] ?? 0), 'Peak' => (float) ($row['Peak'] ?? 0)];
            if (!isset($byKey[$key])) {
                $byKey[$key] = $new;
                $added++;
            } elseif ($Overwrite && $byKey[$key] != $new) {
                $byKey[$key] = $new;
                $changed++;
            }
        }
        ksort($byKey);
        if ($added + $changed > 0) {
            IPS_SetProperty($this->InstanceID, 'Billing', json_encode(array_values($byKey)));
            IPS_ApplyChanges($this->InstanceID);
        }
        return sprintf('%d Monate ergänzt, %d geändert, %d übersprungen.', $added, $changed, count($rows) - $added - $changed);
    }

    /** Höchste abgerechnete Leistung eines Jahres mit dem Monat, in dem sie zuerst erreicht wurde */
    private function BilledYearPeakInfo(int $year): ?array
    {
        $best = null;
        foreach ($this->BillingData()[$year] ?? [] as $month => $values) {
            if ($values['p'] !== null && ($best === null || $values['p'] > $best[0])) {
                $best = [$values['p'], $month];
            }
        }
        return $best;
    }

    /** Höchste abgerechnete Leistung eines Jahres */
    private function BilledYearPeak(int $year): ?float
    {
        $max = null;
        foreach ($this->BillingData()[$year] ?? [] as $values) {
            if ($values['p'] !== null && ($max === null || $values['p'] > $max)) {
                $max = $values['p'];
            }
        }
        return $max;
    }

    /**
     * Eigene Monatsverbräuche am Netzanschluss (bzw. Summe der Trafos) aus dem Archiv.
     * Rückgabe je Monat: ['e' => kWh, 'cov' => erfasster Anteil 0..1] oder null.
     */
    private function OwnMonthlyEnergy(int $archiveID, int $year): array
    {
        $result = array_fill(1, 12, null);
        $parts = $this->GridParts('E')['parts'];
        if ($archiveID === 0 || count($parts) === 0) {
            return $result;
        }
        $from = mktime(0, 0, 0, 1, 1, $year);
        $to = min(mktime(0, 0, 0, 1, 1, $year + 1), $this->Now());
        if ($to <= $from) {
            return $result;
        }
        $sum = array_fill(1, 12, 0.0);
        $days = array_fill(1, 12, PHP_INT_MAX);
        foreach ($parts as $part) {
            if (!$this->IsLogged($archiveID, $part[0])) {
                return $result;
            }
            $isCounter = AC_GetAggregationType($archiveID, $part[0]) === 1;
            $values = @AC_GetAggregatedValues($archiveID, $part[0], self::AGG_DAY, $from, $to, 0);
            $partSum = array_fill(1, 12, 0.0);
            $partDays = array_fill(1, 12, 0);
            foreach (is_array($values) ? $values : [] as $row) {
                $month = (int) date('n', (int) $row['TimeStamp']);
                $value = $isCounter ? (float) $row['Avg'] : ((float) $row['Max'] - (float) $row['Min']);
                $partSum[$month] += $value * $part[1];
                $partDays[$month]++;
            }
            for ($m = 1; $m <= 12; $m++) {
                $sum[$m] += $partSum[$m];
                $days[$m] = min($days[$m], $partDays[$m]);   // ein Monat zählt nur so weit, wie alle Zähler Daten haben
            }
        }
        for ($m = 1; $m <= 12; $m++) {
            $monthStart = mktime(0, 0, 0, $m, 1, $year);
            if ($monthStart >= $to || $days[$m] === 0 || $days[$m] === PHP_INT_MAX) {
                continue;
            }
            $monthEnd = mktime(0, 0, 0, $m + 1, 1, $year);   // laufender Monat gilt bis zum Monatsende als unvollständig
            $possible = max(1, (int) round(($monthEnd - $monthStart) / 86400));   // round: Monate mit Zeitumstellung haben 23/25-h-Tage
            $result[$m] = ['e' => round($sum[$m], 1), 'cov' => round(min(1, $days[$m] / $possible), 3)];
        }
        return $result;
    }

    /** Höchste eigene Viertelstunde je Monat aus der Lastspitzen-Aufzeichnung */
    private function OwnMonthlyPeaks(int $archiveID, int $year): array
    {
        $result = array_fill(1, 12, null);
        $id = @$this->GetIDForIdent('Q15Last');
        if ($id === false || !$this->IsLogged($archiveID, $id)) {
            return $result;
        }
        $from = mktime(0, 0, 0, 1, 1, $year);
        $to = min(mktime(0, 0, 0, 1, 1, $year + 1), $this->Now() + 60);
        if ($to <= $from) {
            return $result;
        }
        $values = @AC_GetLoggedValues($archiveID, $id, $from + 1, $to, 0);
        foreach (is_array($values) ? $values : [] as $row) {
            $value = (float) $row['Value'];
            $start = self::QuarterStart((int) $row['TimeStamp']) - 900;
            if ($value <= 0 || $start < $from) {
                continue;
            }
            $month = (int) date('n', $start);
            if ($result[$month] === null || $value > $result[$month]['p']) {
                $result[$month] = ['p' => round($value, 3), 't' => $start];
            }
        }
        return $result;
    }

    /**
     * Monatswert aus der Kachel speichern oder löschen. Gespeichert wird in die
     * Eigenschaft „Billing“ (dieselbe Liste wie im Formular).
     */
    private function SaveBill(array $request): array
    {
        $response = ['type' => 'billSaved', 'rid' => $request['rid'] ?? null, 'ok' => false];
        if (!$this->ReadPropertyBoolean('BillingEditable')) {
            return $response + ['error' => 'Das Bearbeiten in der Kachel ist im Formular gesperrt.'];
        }
        $year = (int) ($request['year'] ?? 0);
        $month = (int) ($request['month'] ?? 0);
        if ($year < 2000 || $year > 2100 || $month < 1 || $month > 12) {
            return $response + ['error' => 'Ungültiger Monat.'];
        }
        $delete = !empty($request['delete']);
        $number = function ($value, float $max)
        {
            if ($value === null || $value === '') {
                return null;
            }
            if (!is_numeric($value) || (float) $value < 0 || (float) $value > $max) {
                return false;
            }
            return (float) $value;
        };
        $energy = $number($request['energy'] ?? null, 1.0e10);
        $peak = $number($request['peak'] ?? null, 1.0e7);
        if (!$delete && ($energy === false || $peak === false)) {
            return $response + ['error' => 'Bitte gültige Zahlen eingeben (nicht negativ).'];
        }
        if (!$delete && $energy === null && $peak === null) {
            return $response + ['error' => 'Bitte Verbrauch und/oder Höchstwert eintragen.'];
        }

        $list = json_decode($this->ReadPropertyString('Billing'), true);
        $list = array_values(array_filter(is_array($list) ? $list : [], function ($row) use ($year, $month)
        {
            return !((int) ($row['Year'] ?? 0) === $year && (int) ($row['Month'] ?? 0) === $month);
        }));
        if (!$delete) {
            $list[] = ['Year' => $year, 'Month' => $month, 'Energy' => round((float) $energy, 3), 'Peak' => round((float) $peak, 3)];
        }
        usort($list, function ($a, $b)
        {
            return [(int) $a['Year'], (int) $a['Month']] <=> [(int) $b['Year'], (int) $b['Month']];
        });
        IPS_SetProperty($this->InstanceID, 'Billing', json_encode($list));
        IPS_ApplyChanges($this->InstanceID);
        $this->SendDebug('Abrechnung', ($delete ? 'gelöscht: ' : 'gespeichert: ') . sprintf('%04d-%02d', $year, $month), 0);
        return ['type' => 'billSaved', 'rid' => $request['rid'] ?? null, 'ok' => true, 'year' => $year, 'month' => $month, 'deleted' => $delete];
    }

    private function BuildBill(array $request): array
    {
        $data = $this->BillingData();
        $nowYear = (int) date('Y', $this->Now());
        $years = array_keys($data);
        if (!in_array($nowYear, $years, true)) {
            $years[] = $nowYear;
        }
        sort($years);
        $year = (int) ($request['year'] ?? 0);
        if ($year >= 2000 && $year <= $nowYear && !in_array($year, $years, true)) {
            $years[] = $year;
            sort($years);
        }
        if (!in_array($year, $years, true)) {
            $year = count($data) > 0 && !isset($data[$nowYear]) ? (int) max(array_keys($data)) : $nowYear;
        }
        $archiveID = $this->GetArchiveID();
        $ownEnergy = $this->OwnMonthlyEnergy($archiveID, $year);
        $ownPeak = $this->OwnMonthlyPeaks($archiveID, $year);
        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $bill = $data[$year][$m] ?? ['e' => null, 'p' => null];
            $months[] = [
                'm'       => $m,
                'e'       => $bill['e'],
                'p'       => $bill['p'],
                'own'     => $ownEnergy[$m]['e'] ?? null,
                'ownCov'  => $ownEnergy[$m]['cov'] ?? null,
                'ownP'    => $ownPeak[$m]['p'] ?? null,
                'ownPT'   => $ownPeak[$m]['t'] ?? null
            ];
        }
        return [
            'type'      => 'bill',
            'rid'       => $request['rid'] ?? null,
            'year'      => $year,
            'years'     => $years,
            'running'   => $this->BillingRunning($data[$year] ?? []),
            'ownSource' => $this->GridParts('E')['calc'] ? 'Summe der Trafo-Zähler' : 'Zähler Netzanschluss',
            'limit'     => $this->ReadPropertyFloat('PeakLimit') > 0 ? $this->ReadPropertyFloat('PeakLimit') : null,
            'months'    => $months
        ];
    }

    // ---------------------------------------------------------------------
    //  Gesamtwerte (Summe der Trafos), eigene archivierte Variablen
    // ---------------------------------------------------------------------

    private function SetupTotalVariables(): void
    {
        $profiles = ['EFV.kVA' => ' kVA', 'EFV.kWh' => ' kWh'];
        foreach ($profiles as $name => $suffix) {
            if (!IPS_VariableProfileExists($name)) {
                IPS_CreateVariableProfile($name, VARIABLETYPE_FLOAT);
                IPS_SetVariableProfileDigits($name, 2);
                IPS_SetVariableProfileText($name, '', $suffix);
                IPS_SetVariableProfileIcon($name, 'Electricity');
            }
        }
        $this->RegisterVariableFloat('TotalP', 'Gesamt Wirkleistung', 'EFV.kW', 20);
        $this->RegisterVariableFloat('TotalS', 'Gesamt Scheinleistung', 'EFV.kVA', 21);
        $this->RegisterVariableFloat('TotalE', 'Gesamt Wirkarbeit', 'EFV.kWh', 22);

        // Aufzeichnung im Archiv: Leistungen Standard, Wirkarbeit als Zähler
        $archiveID = $this->GetArchiveID();
        if ($archiveID === 0) {
            return;
        }
        $changed = false;
        foreach (['TotalP' => 0, 'TotalS' => 0, 'TotalE' => 1] as $ident => $aggregation) {
            $id = $this->GetIDForIdent($ident);
            if (!AC_GetLoggingStatus($archiveID, $id)) {
                AC_SetLoggingStatus($archiveID, $id, true);
                AC_SetAggregationType($archiveID, $id, $aggregation);
                $changed = true;
            }
        }
        if ($changed) {
            IPS_ApplyChanges($archiveID);
        }
    }

    /**
     * Schreibt die Summen der Trafos in die eigenen Variablen (Timer, Standard alle 10 s).
     * Es wird nur geschrieben, wenn alle Trafos einen Wert liefern – sonst würde z. B.
     * der Gesamtzähler kurz absinken und als Zählerrücksprung aufgezeichnet.
     */
    private function UpdateTotals(): void
    {
        foreach (['P' => 'TotalP', 'S' => 'TotalS', 'E' => 'TotalE'] as $metric => $ident) {
            $id = @$this->GetIDForIdent($ident);
            if ($id === false) {
                continue;
            }
            $value = $this->ReadAllParts($this->TrafoParts($metric));
            if ($value !== null && abs((float) GetValue($id) - $value) > 1e-9) {
                $this->SetValue($ident, round($value, $metric === 'E' ? 4 : 3));
            }
        }
    }

    /**
     * Gesamt-Verlauf: eigene Aufzeichnung; Zeit davor (z. B. vor dem ersten Start
     * der Aufzeichnung) wird aus den Archiven der Trafos summiert und ergänzt.
     */
    private function CompleteTotalSeries(int $archiveID, array $series, array $own, string $metric, string $range, int $from, int $queryTo): array
    {
        $sum = $this->BuildSumSeries($archiveID, $series + ['parts' => $this->TrafoParts($metric)], $metric, $range, $from, $queryTo);
        $sumOk = !isset($sum['error']) && count($sum['points']) > 0;
        if (isset($own['error']) || count($own['points']) === 0) {
            return $sumOk ? $sum : $own;
        }
        if (!$sumOk) {
            return $own;
        }
        // Der erste eigene Abschnitt ist meist nur teilweise erfasst: bis einschließlich dort die Trafo-Summe nehmen
        $first = $own['points'][0][0];
        $before = array_values(array_filter($sum['points'], function ($point) use ($first)
        {
            return $point[0] <= $first;
        }));
        if (count($before) === 0) {
            return $own;
        }
        $own['points'] = array_merge($before, array_slice($own['points'], 1));
        $own['since'] = $first;
        return $own;
    }

    private function GetTotalState(array $trafos): ?array
    {
        if (count($trafos) === 0) {
            return null;
        }
        $total = ['P' => null, 'S' => null, 'E' => null, 'Etoday' => null, 'nominal' => 0.0, 'hasS' => false, 'hasE' => false];
        $energyToday = 0.0;
        $energyComplete = true;
        foreach ($trafos as $trafo) {
            foreach (['P', 'S', 'E'] as $field) {
                if ($trafo[$field] !== null) {
                    $total[$field] = ($total[$field] ?? 0.0) + $trafo[$field];
                }
            }
            if ($trafo['hasE']) {
                if ($trafo['Etoday'] === null) {
                    $energyComplete = false;
                } else {
                    $energyToday += $trafo['Etoday'];
                }
            }
            $total['nominal'] += (float) $trafo['nominal'];
            $total['hasS'] = $total['hasS'] || $trafo['hasS'];
            $total['hasE'] = $total['hasE'] || $trafo['hasE'];
        }
        $total['Etoday'] = $total['hasE'] && $energyComplete ? round($energyToday, 3) : null;
        foreach (['P', 'S', 'E'] as $field) {
            $total[$field] = $total[$field] === null ? null : round($total[$field], 6);
        }
        $total['name'] = 'Gesamt';
        return $total;
    }

    // ---------------------------------------------------------------------
    //  Viertelstunden-Lastspitze
    // ---------------------------------------------------------------------

    /** Aktuelle Zeit (für Tests überschreibbar) */
    protected function Now(): int
    {
        return time();
    }

    private static function QuarterStart(int $time): int
    {
        // Alle Zeitzonen-Versätze sind Vielfache von 15 Minuten
        return intdiv($time, 900) * 900;
    }

    private function SetupPeakVariables(): void
    {
        if (!IPS_VariableProfileExists('EFV.kW')) {
            IPS_CreateVariableProfile('EFV.kW', VARIABLETYPE_FLOAT);
            IPS_SetVariableProfileDigits('EFV.kW', 2);
            IPS_SetVariableProfileText('EFV.kW', '', ' kW');
            IPS_SetVariableProfileIcon('EFV.kW', 'Electricity');
        }
        $this->RegisterVariableFloat('Q15Last', 'Viertelstunde (Mittelwert, letzte)', 'EFV.kW', 10);
        $this->RegisterVariableFloat('Q15Projection', 'Viertelstunde Hochrechnung', 'EFV.kW', 11);
        $this->RegisterVariableBoolean('Q15Warning', 'Lastspitze droht', '~Alert', 12);
        $this->RegisterVariableFloat('PeakMonth', 'Lastspitze Monat', 'EFV.kW', 13);
        $this->RegisterVariableInteger('PeakMonthTime', 'Lastspitze Monat Zeitpunkt', '~UnixTimestamp', 14);
        $this->RegisterVariableFloat('PeakYear', 'Lastspitze Jahr', 'EFV.kW', 15);
        $this->RegisterVariableInteger('PeakYearTime', 'Lastspitze Jahr Zeitpunkt', '~UnixTimestamp', 16);

        // Die Viertelstundenwerte separat im Archiv aufzeichnen
        $archiveID = $this->GetArchiveID();
        $id = $this->GetIDForIdent('Q15Last');
        if ($archiveID > 0 && !AC_GetLoggingStatus($archiveID, $id)) {
            AC_SetLoggingStatus($archiveID, $id, true);
            AC_SetAggregationType($archiveID, $id, 0);
            IPS_ApplyChanges($archiveID);
        }
        $this->RecalculatePeaks();
    }

    private function GridPowerNow(): ?float
    {
        return $this->ReadParts($this->GridParts('P')['parts']);
    }

    private function CounterNow(): ?float
    {
        if ($this->ReadPropertyString('PeakSource') !== 'counter') {
            return null;
        }
        $parts = $this->GridParts('E')['parts'];
        // Bei mehreren Zählern nur, wenn alle einen Wert liefern
        foreach ($parts as $part) {
            if ($this->ReadScaled($part[0], $part[1]) === null) {
                return null;
            }
        }
        return count($parts) > 0 ? $this->ReadParts($parts) : null;
    }

    /** Zählerstand (kWh) zum Zeitpunkt $time aus dem Archiv, falls der Zähler geloggt wird */
    private function CounterAt(int $time): ?float
    {
        if ($this->ReadPropertyString('PeakSource') !== 'counter') {
            return null;
        }
        $parts = $this->GridParts('E')['parts'];
        $archiveID = $this->GetArchiveID();
        if (count($parts) === 0) {
            return null;
        }
        $sum = 0.0;
        foreach ($parts as $part) {
            if (!$this->IsLogged($archiveID, $part[0])) {
                return null;
            }
            $values = @AC_GetLoggedValues($archiveID, $part[0], 0, $time, 1);
            if (!is_array($values) || count($values) === 0 || $time - (int) $values[0]['TimeStamp'] > 300) {
                return null;
            }
            $sum += (float) $values[0]['Value'] * $part[1];
        }
        return $sum;
    }

    private function NewInterval(int $start, ?float $power, ?float $counter): array
    {
        // e = Bezug in kWh, cov = erfasste Sekunden, c0 = Zählerstand am Intervallbeginn
        return ['start' => $start, 'e' => 0.0, 'cov' => 0, 'ts' => $start, 'p' => $power, 'c0' => $counter];
    }

    /**
     * Integriert die Netz-Wirkleistung (nur Bezug) bis $now und schließt
     * abgelaufene Viertelstunden ab. Wird bei jeder Änderung der Netzleistung
     * und vom Viertelstunden-Timer aufgerufen.
     */
    private function IntegrateGrid(int $now): void
    {
        if (!$this->HasGridPower()) {
            return;
        }
        $semaphore = 'EFV_Q_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($semaphore, 3000)) {
            return;
        }
        try {
            $this->IntegrateGridLocked($now);
        } finally {
            IPS_SemaphoreLeave($semaphore);
        }
    }

    private function IntegrateGridLocked(int $now): void
    {
        $power = $this->GridPowerNow();
        $q = json_decode($this->GetBuffer('Q'), true);
        if (!is_array($q) || !isset($q['start']) || $now - $q['ts'] > 900) {
            // Erster Start oder Lücke über 15 Minuten: neu beginnen
            $start = self::QuarterStart($now);
            $q = $this->NewInterval($start, $power, $this->CounterAt($start));
            $q['ts'] = $now;
        }

        while ($now >= $q['start'] + 900) {
            $end = $q['start'] + 900;
            $this->Accumulate($q, $end);
            $this->FinishInterval($q, $end, $now);
            $q = $this->NewInterval($end, $q['p'], ($now - $end <= 30) ? $this->CounterNow() : $this->CounterAt($end));
        }
        $this->Accumulate($q, $now);
        if ($power !== null) {
            $q['p'] = $power;
        }
        $this->SetBuffer('Q', json_encode($q));

        // Hochrechnung und Warnung höchstens alle 10 Sekunden schreiben
        if ($now - (int) $this->GetBuffer('QWrite') >= 10) {
            $this->SetBuffer('QWrite', (string) $now);
            $state = $this->GetPeakState();
            $this->SetValue('Q15Projection', round((float) $state['proj'], 3));
            $this->SetValue('Q15Warning', $state['level'] !== 'ok');
        }
    }

    private function Accumulate(array &$q, int $until): void
    {
        $dt = $until - $q['ts'];
        if ($dt > 0 && $q['p'] !== null) {
            $q['e'] += max(0.0, (float) $q['p']) * $dt / 3600;
            $q['cov'] += $dt;
        }
        if ($until > $q['ts']) {
            $q['ts'] = $until;
        }
    }

    private function FinishInterval(array $q, int $end, int $now): void
    {
        $value = null;
        // Nur Intervalle aufzeichnen, die mindestens zu 90 % erfasst wurden
        if ($q['cov'] < 810) {
            $this->SendDebug('Lastspitze', 'Viertelstunde bis ' . date('H:i', $end) . ' unvollständig erfasst, nicht aufgezeichnet', 0);
            return;
        }
        if ($q['c0'] !== null && $now - $end <= 30) {
            $c1 = $this->CounterNow();
            if ($c1 !== null && $c1 >= $q['c0']) {
                $value = ($c1 - $q['c0']) / 0.25;
            }
        }
        if ($value === null) {
            $value = $q['e'] / 0.25;
        }
        $value = round($value, 3);
        $this->SetValue('Q15Last', $value);

        $today = json_decode($this->GetBuffer('QToday'), true);
        if (!is_array($today) || $today['d'] !== date('Ymd', $end - 900) || $value > $today['v']) {
            $this->SetBuffer('QToday', json_encode(['d' => date('Ymd', $end - 900), 'v' => $value, 't' => $end - 900]));
        }

        $month = date('Ym', $end - 1);
        if (date('Ym', (int) $this->GetValue('PeakMonthTime')) !== $month || $value > $this->GetValue('PeakMonth')) {
            $this->SetValue('PeakMonth', $value);
            $this->SetValue('PeakMonthTime', $end - 900);
        }
        $year = date('Y', $end - 1);
        $oldTime = (int) $this->GetValue('PeakYearTime');
        if ($oldTime > 0 && (int) date('Y', $oldTime) === (int) $year - 1 && (float) $this->GetValue('PeakYear') > 0) {
            // Jahreswechsel: bisherige Jahresspitze wird zur Vorjahresspitze
            $this->WriteAttributeString('PeakPrevYear', json_encode(['y' => (int) $year - 1, 'v' => (float) $this->GetValue('PeakYear'), 't' => $oldTime]));
        }
        if (date('Y', $oldTime) !== $year || $value > $this->GetValue('PeakYear')) {
            $this->SetValue('PeakYear', $value);
            $this->SetValue('PeakYearTime', $end - 900);
        }
    }

    /** Aufgezeichnete Viertelstunden und Spitzen löschen (z. B. nach falscher Einheit) */
    private function ResetPeak(): void
    {
        foreach (['Q15Last', 'Q15Projection', 'PeakMonth', 'PeakYear'] as $ident) {
            $this->SetValue($ident, 0.0);
        }
        $this->SetValue('PeakMonthTime', 0);
        $this->SetValue('PeakYearTime', 0);
        $this->SetValue('Q15Warning', false);
        // erst danach löschen, damit auch der eben geschriebene Nullwert entfernt wird
        $archiveID = $this->GetArchiveID();
        if ($archiveID > 0) {
            AC_DeleteVariableData($archiveID, $this->GetIDForIdent('Q15Last'), 0, time() + 60);
            @AC_ReAggregateVariable($archiveID, $this->GetIDForIdent('Q15Last'));
        }
        $this->SetBuffer('QToday', '');
        $this->SetBuffer('Q', '');
        $this->IntegrateGrid($this->Now());
        echo 'Aufzeichnung der Lastspitze gelöscht.';
    }

    /** Monats- und Jahresspitze aus den archivierten Viertelstunden neu bestimmen */
    private function RecalculatePeaks(): void
    {
        $archiveID = $this->GetArchiveID();
        $id = $this->GetIDForIdent('Q15Last');
        if (!$this->IsLogged($archiveID, $id)) {
            return;
        }
        $now = $this->Now();
        $monthStart = mktime(0, 0, 0, (int) date('n', $now), 1, (int) date('Y', $now));
        $yearStart = mktime(0, 0, 0, 1, 1, (int) date('Y', $now));

        $best = $this->MaxLogged($archiveID, $id, mktime(0, 0, 0, (int) date('n', $now), (int) date('j', $now), (int) date('Y', $now)), $now);
        if ($best !== null) {
            $this->SetBuffer('QToday', json_encode(['d' => date('Ymd', $best[0]), 'v' => $best[1], 't' => $best[0]]));
        }
        $best = $this->MaxLogged($archiveID, $id, $monthStart, $now);
        if ($best !== null) {
            $this->SetValue('PeakMonth', $best[1]);
            $this->SetValue('PeakMonthTime', $best[0]);
        }
        $best = $this->YearPeakLogged($archiveID, $id, $yearStart, $now);
        if ($best !== null) {
            $this->SetValue('PeakYear', $best[1]);
            $this->SetValue('PeakYearTime', $best[0]);
        }
        $previous = (int) date('Y', $now) - 1;
        $best = $this->YearPeakLogged($archiveID, $id, mktime(0, 0, 0, 1, 1, $previous), $yearStart);
        if ($best !== null) {
            $this->WriteAttributeString('PeakPrevYear', json_encode(['y' => $previous, 'v' => $best[1], 't' => $best[0]]));
        }
    }

    /** Höchste Viertelstunde in einem Zeitraum: erst den Tag über die Tagesmaxima, dann den genauen Zeitpunkt */
    private function YearPeakLogged(int $archiveID, int $id, int $from, int $to): ?array
    {
        $days = @AC_GetAggregatedValues($archiveID, $id, self::AGG_DAY, $from, $to, 0);
        if (!is_array($days) || count($days) === 0) {
            return null;
        }
        $day = null;
        foreach ($days as $row) {
            if ($day === null || (float) $row['Max'] > (float) $day['Max']) {
                $day = $row;
            }
        }
        if ((float) $day['Max'] <= 0) {
            return null;
        }
        return $this->MaxLogged($archiveID, $id, max($from, (int) $day['TimeStamp']), min($to + 60, (int) $day['TimeStamp'] + 86400 + 60));
    }

    /** Spitze des Vorjahres: höherer Wert aus Abrechnung und eigener Aufzeichnung */
    private function PreviousYearPeak(): ?array
    {
        $year = (int) date('Y', $this->Now()) - 1;
        $best = null;
        $billed = $this->BilledYearPeak($year);
        if ($billed !== null) {
            $best = [$billed, 'Vorjahresspitze (Abrechnung)'];
        }
        $own = json_decode($this->ReadAttributeString('PeakPrevYear'), true);
        if (is_array($own) && (int) ($own['y'] ?? 0) === $year && (float) $own['v'] > 0 && ($best === null || (float) $own['v'] > $best[0])) {
            $best = [round((float) $own['v'], 3), 'Vorjahresspitze'];
        }
        return $best;
    }

    /** [Intervallbeginn, Wert] des höchsten archivierten Viertelstundenwerts */
    private function MaxLogged(int $archiveID, int $id, int $from, int $to): ?array
    {
        $values = @AC_GetLoggedValues($archiveID, $id, $from + 1, $to, 0);
        $best = null;
        foreach (is_array($values) ? $values : [] as $row) {
            if ((float) $row['Value'] > 0 && ($best === null || (float) $row['Value'] > $best[1])) {
                $best = [self::QuarterStart((int) $row['TimeStamp']) - 900, round((float) $row['Value'], 3)];
            }
        }
        return $best;
    }

    private function ArmQuarterTimer(): void
    {
        if (!$this->HasGridPower()) {
            $this->SetTimerInterval('Quarter', 0);
            return;
        }
        // 1 Sekunde nach der nächsten Viertelstundengrenze
        $next = self::QuarterStart($this->Now()) + 900 + 1;
        $this->SetTimerInterval('Quarter', max(1, $next - $this->Now()) * 1000);
    }

    /** Referenz für Warnungen: Grenzwert aus dem Formular, sonst bisherige Jahresspitze */
    private function PeakReference(): array
    {
        $limit = $this->ReadPropertyFloat('PeakLimit');
        if ($limit > 0) {
            return [$limit, 'Grenzwert'];
        }
        // Ohne Grenzwert: höchster Wert aus eigener Jahresspitze, abgerechnetem Jahreshöchstwert
        // und Vorjahresspitze – so meldet die Warnung im Januar nicht jede Viertelstunde
        $candidates = [];
        $year = $this->CurrentPeak('PeakYear', 'Y');
        if ($year !== null) {
            $candidates[] = [$year, 'Jahresspitze'];
        }
        $billed = $this->BilledYearPeak((int) date('Y', $this->Now()));
        if ($billed !== null) {
            $candidates[] = [$billed, 'Jahreshöchstwert (Abrechnung)'];
        }
        $previous = $this->PreviousYearPeak();
        if ($previous !== null) {
            $candidates[] = $previous;
        }
        $best = [null, 'Jahresspitze'];
        foreach ($candidates as $candidate) {
            if ($best[0] === null || $candidate[0] > $best[0]) {
                $best = $candidate;
            }
        }
        return $best;
    }

    /** Spitze nur liefern, wenn sie aus dem laufenden Monat bzw. Jahr stammt */
    private function CurrentPeak(string $ident, string $format): ?float
    {
        $value = (float) @$this->GetValue($ident);
        $time = (int) @$this->GetValue($ident . 'Time');
        if ($value <= 0 || $time <= 0 || date($format, $time) !== date($format, $this->Now())) {
            return null;
        }
        return round($value, 3);
    }

    /**
     * Referenzlinien für die Diagramme der Lastspitze, passend zum angezeigten Zeitraum:
     * Grenzwert, Monatshöchstwert laut Abrechnung (Tag/Woche/Monat), Jahreshöchstwert laut Abrechnung,
     * im laufenden Jahr außerdem Vorjahresspitze und eigene Jahresspitze.
     */
    private function PeakReferenceLines(int $from, string $range): array
    {
        $months = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
        $lines = [];
        $limit = $this->ReadPropertyFloat('PeakLimit');
        if ($limit > 0) {
            $lines[] = ['label' => 'Grenzwert', 'value' => $limit, 'color' => '#dc2626'];
        }
        $year = (int) date('Y', $from);
        $month = (int) date('n', $from);
        $data = $this->BillingData();
        $running = $this->BillingRunning($data[$year] ?? []);
        $monthPeak = $data[$year][$month]['p'] ?? null;
        if ($range !== 'year' && $monthPeak !== null) {
            $lines[] = ['label' => ($running ? 'Höchstwert bis ' : 'Monatshöchstwert ') . $months[$month - 1] . ' ' . $year . ' (Abrechnung)', 'value' => $monthPeak, 'color' => '#0891b2'];
        }
        $billed = $this->BilledYearPeak($year);
        if ($billed !== null && ($monthPeak === null || abs($billed - $monthPeak) > 0.001 || $range === 'year')) {
            $lines[] = ['label' => 'Jahreshöchstwert ' . $year . ' (Abrechnung)', 'value' => $billed, 'color' => '#7c3aed'];
        }
        if ($year === (int) date('Y', $this->Now())) {
            $previous = $this->PreviousYearPeak();
            if ($previous !== null) {
                $lines[] = ['label' => $previous[1], 'value' => $previous[0], 'color' => '#64748b'];
            }
            $own = $this->CurrentPeak('PeakYear', 'Y');
            if ($own !== null) {
                $lines[] = ['label' => 'Jahresspitze', 'value' => $own, 'color' => '#d97706'];
            }
        }
        return $lines;
    }

    /** Abgerechneter Monatshöchstwert des laufenden Monats (nur wenn das Jahr Monatswerte enthält) */
    private function BilledCurrentMonthPeak(): ?float
    {
        $now = $this->Now();
        $data = $this->BillingData();
        $year = (int) date('Y', $now);
        if (!isset($data[$year]) || $this->BillingRunning($data[$year])) {
            return null;
        }
        return $data[$year][(int) date('n', $now)]['p'] ?? null;
    }

    private function GetPeakState(): ?array
    {
        if (!$this->HasGridPower() || @$this->GetIDForIdent('Q15Last') === false) {
            return null;
        }
        $now = $this->Now();
        $q = json_decode($this->GetBuffer('Q'), true);
        $start = self::QuarterStart($now);
        $power = $this->GridPowerNow();
        $p = max(0.0, (float) $power);
        $e = 0.0;
        $cov = 0;
        if (is_array($q) && ($q['start'] ?? 0) === $start) {
            $dt = max(0, $now - $q['ts']);
            $e = $q['e'] + ($q['p'] !== null ? max(0.0, (float) $q['p']) * $dt / 3600 : 0);
            $cov = $q['cov'] + $dt;
            if ($q['c0'] !== null && ($c = $this->CounterNow()) !== null && $c >= $q['c0']) {
                $e = $c - $q['c0'];
            }
        }
        $elapsed = max(1, $now - $start);
        $proj = ($e + $p * (900 - $elapsed) / 3600) / 0.25;
        [$ref, $refLabel] = $this->PeakReference();
        $warn = $this->ReadPropertyInteger('PeakWarnPercent') / 100;
        $level = 'ok';
        if ($ref !== null && $ref > 0) {
            if ($proj >= $ref) {
                $level = 'bad';
            } elseif ($proj >= $ref * $warn) {
                $level = 'warn';
            }
        }
        $today = json_decode($this->GetBuffer('QToday'), true);
        $todayValid = is_array($today) && $today['d'] === date('Ymd', $now) && $today['v'] > 0;
        $lastID = $this->GetIDForIdent('Q15Last');
        $last = IPS_GetVariable($lastID);
        return [
            'start'     => $start,
            'e'         => round($e, 6),
            'p'         => round($p, 4),
            'ts'        => $now,
            'avg'       => $cov > 0 ? round($e / ($elapsed / 3600), 3) : null,
            'proj'      => round($proj, 3),
            'last'      => $last['VariableUpdated'] > 0 && (float) GetValue($lastID) > 0 ? round((float) GetValue($lastID), 3) : null,
            'lastTime'  => $last['VariableUpdated'] > 0 ? self::QuarterStart($last['VariableUpdated']) - 900 : null,
            'today'     => $todayValid ? $today['v'] : null,
            'todayTime' => $todayValid ? $today['t'] : null,
            'month'     => $this->CurrentPeak('PeakMonth', 'Ym'),
            'monthTime' => (int) $this->GetValue('PeakMonthTime'),
            'year'      => $this->CurrentPeak('PeakYear', 'Y'),
            'billYear'  => ($billInfo = $this->BilledYearPeakInfo((int) date('Y', $now))) !== null ? $billInfo[0] : null,
            'billMonth' => $billInfo !== null ? $billInfo[1] : null,
            'billMonthPeak' => $this->BilledCurrentMonthPeak(),
            'yearTime'  => (int) $this->GetValue('PeakYearTime'),
            'ref'       => $ref,
            'refLabel'  => $refLabel,
            'warn'      => $warn,
            'level'     => $level
        ];
    }

    // ---------------------------------------------------------------------
    //  Logo
    // ---------------------------------------------------------------------

    private function GetLogoDataUri(): string
    {
        $mediaID = $this->ReadPropertyInteger('LogoMedia');
        if ($mediaID <= 0 || !IPS_MediaExists($mediaID)) {
            return '';
        }
        $media = IPS_GetMedia($mediaID);
        if ($media['MediaType'] !== MEDIATYPE_IMAGE) {
            return '';
        }
        $extension = strtolower(pathinfo((string) $media['MediaFile'], PATHINFO_EXTENSION));
        $mimeTypes = [
            'png'  => 'image/png',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif'  => 'image/gif',
            'svg'  => 'image/svg+xml',
            'webp' => 'image/webp'
        ];
        $mime = $mimeTypes[$extension] ?? 'image/png';
        $content = IPS_GetMediaContent($mediaID); // bereits Base64-kodiert
        return $content === '' ? '' : 'data:' . $mime . ';base64,' . $content;
    }
}
