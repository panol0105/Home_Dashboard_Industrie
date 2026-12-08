<?php
declare(strict_types=1);

require_once __DIR__ . '/../libs/TileFont.php';
require_once __DIR__ . '/../libs/TileCore.php';
require_once __DIR__ . '/../libs/Notify.php';

/**
 * Status-Zentrale: zeigt den Zustand aller Lichter im Haus, nach Räumen sortiert.
 * Quellen: alle Lampen-Listen (automatisch oder ausgewählt) und beliebige weitere Licht-Variablen.
 * Bedienung: einzelne Lampen schalten, Raum aus, Alle aus, Status beim KNX-Gateway abfragen.
 */
class StatusZentrale extends IPSModule
{
    use TileFont;
    use TileCore;
    use Notify;

    private const LAMP_LIST = '{4E8B2D17-6C3A-4A90-B5F1-92D7E0C4A622}';   // Modul LampenListe

    public function Create()
    {
        parent::Create();
        $this->tileRegister();
        $this->RegisterPropertyBoolean('AutoLists', true);
        $this->RegisterPropertyString('Lists', '[]');      // [{InstanceID, Room, Hide}]
        $this->RegisterPropertyString('Extra', '[]');      // [{Name, Room, VariableID}]
        $this->RegisterPropertyBoolean('ConfirmAllOff', true);
        $this->RegisterPropertyBoolean('StartOn', true);    // Kachel zeigt zuerst nur eingeschaltete Lichter
        $this->RegisterPropertyInteger('PollMinutes', 0);   // Status regelmäßig abfragen, 0 = aus
        $this->RegisterAttributeString('Watched', '[]');
        $this->RegisterTimer('Refresh', 0, 'IPS_RequestAction($_IPS["TARGET"], "refresh", 0);');
        // für Automationen (z. B. „Haus verlassen“, Abwesenheit): wie viele Lichter an, ist irgendwo Licht an
        $this->RegisterVariableInteger('OnCount', 'Lichter an (Anzahl)', '', 1);
        $this->RegisterVariableBoolean('AnyOn', 'Licht an', '~Switch', 2);
        $this->SetVisualizationType(1);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        if (IPS_GetKernelRunlevel() != KR_READY) {
            return;
        }
        $this->SetBuffer('PollAt', '0');
        $this->watch();
        // jede Minute: neue Lampen erkennen, ggf. regelmäßig abfragen
        $this->SetTimerInterval('Refresh', 60 * 1000);
        $this->SetStatus(102);
        $this->push();
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message == IPS_KERNELSTARTED) {
            $this->ApplyChanges();
        } elseif ($Message == VM_UPDATE) {
            $this->push();
        }
    }

    public function GetConfigurationForm()
    {
        $lists = [];
        foreach ($this->lampLists(true) as $id) {
            $lists[] = IPS_GetName($id) . ' (' . $id . ')';
        }
        return $this->tileJson([
            'status'   => [['code' => 102, 'icon' => 'active', 'caption' => 'Aktiv']],
            'elements' => [
                ['type' => 'CheckBox', 'name' => 'AutoLists', 'caption' => 'Alle Lampen-Listen automatisch einbeziehen'],
                ['type' => 'Label', 'caption' => $lists ? 'Gefundene Lampen-Listen: ' . implode(', ', $lists) : 'Noch keine Lampen-Liste angelegt.'],
                ['type' => 'List', 'name' => 'Lists', 'caption' => 'Lampen-Listen (ohne Automatik: diese einbeziehen; mit Automatik: nur Raumname ändern oder ausblenden)',
                 'add' => true, 'delete' => true, 'changeOrder' => true, 'rowCount' => 6, 'columns' => [
                    ['caption' => 'Lampen-Liste', 'name' => 'InstanceID', 'width' => '260px', 'add' => 0, 'edit' => ['type' => 'SelectInstance', 'validModules' => [self::LAMP_LIST]]],
                    ['caption' => 'Raum (leer = Name der Instanz)', 'name' => 'Room', 'width' => '240px', 'add' => '', 'edit' => ['type' => 'ValidationTextBox']],
                    ['caption' => 'Ausblenden', 'name' => 'Hide', 'width' => 'auto', 'add' => false, 'edit' => ['type' => 'CheckBox']]
                 ]],
                ['type' => 'List', 'name' => 'Extra', 'caption' => 'Weitere Lichter (Variable: Boolean = an/aus, Zahl > 0 = an)',
                 'add' => true, 'delete' => true, 'changeOrder' => true, 'rowCount' => 6, 'columns' => [
                    ['caption' => 'Name', 'name' => 'Name', 'width' => '200px', 'add' => 'Licht', 'edit' => ['type' => 'ValidationTextBox']],
                    ['caption' => 'Raum', 'name' => 'Room', 'width' => '180px', 'add' => '', 'edit' => ['type' => 'ValidationTextBox']],
                    ['caption' => 'Variable', 'name' => 'VariableID', 'width' => 'auto', 'add' => 0, 'edit' => ['type' => 'SelectVariable']]
                 ]],
                ['type' => 'CheckBox', 'name' => 'ConfirmAllOff', 'caption' => '„Alle aus“ muss bestätigt werden (zweimal tippen)'],
                ['type' => 'CheckBox', 'name' => 'StartOn', 'caption' => 'Kachel zeigt zuerst nur eingeschaltete Lichter'],
                ['type' => 'NumberSpinner', 'name' => 'PollMinutes', 'caption' => 'Status regelmäßig abfragen', 'suffix' => 'Minuten (0 = aus)', 'minimum' => 0, 'maximum' => 1440]
            ],
            'actions'  => [
                ['type' => 'Button', 'caption' => 'Status aller Lichter abfragen', 'onClick' => 'STZ_RequestStatus($id);'],
                ['type' => 'Button', 'caption' => 'Alle Lichter ausschalten', 'onClick' => 'STZ_AllOff($id);', 'confirm' => 'Wirklich alle Lichter ausschalten?']
            ]
        ]);
    }

    public function GetVisualizationTile()
    {
        $html = file_get_contents(__DIR__ . '/module.html');
        return $this->tileFontCss() . $html . '<script>handleMessage(' . json_encode($this->buildState()) . ');</script>';
    }

    /**
     * Idents: "sw" (Wert {"k": Schlüssel, "on": bool}), "room_off" (Wert: Raum-Schlüssel), "all_off", "query", "refresh"
     * Schlüssel einer Lampe: "L<Lampen-Liste>_<Index>" oder "X<Index>" (weitere Lichter)
     */
    public function RequestAction($Ident, $Value)
    {
        if ($this->tileAction((string)$Ident, $Value)) {
            return;
        }
        switch ($Ident) {
            case 'refresh':
                $this->watch();
                $this->poll();
                return;
            case 'query':
                $this->RequestStatus();
                return;
            case 'all_off':
                $this->AllOff();
                return;
            case 'room_off':
                foreach ($this->collect() as $room) {
                    if ($room['key'] === (string)$Value) {
                        foreach ($room['lights'] as $l) {
                            if ($l['on'] !== false && $l['can']) {
                                $this->switchLight($l['k'], false);
                            }
                        }
                    }
                }
                return;
            case 'sw':
                $v = is_string($Value) ? json_decode($Value, true) : (array)$Value;
                if (!isset($v['k'])) {
                    throw new Exception('Ungültiger Wert für sw');
                }
                $this->switchLight((string)$v['k'], (bool)($v['on'] ?? false));
                return;
        }
        throw new Exception('Ungültiger Ident: ' . $Ident);
    }

    // Alle Lichter ausschalten (STZ_AllOff)
    public function AllOff(): void
    {
        foreach ($this->collect() as $room) {
            foreach ($room['lights'] as $l) {
                if ($l['on'] !== false && $l['can']) {
                    $this->switchLight($l['k'], false);
                }
            }
        }
    }

    // Zustand aller Lichter beim KNX-Gateway abfragen (STZ_RequestStatus)
    public function RequestStatus(): int
    {
        $n = 0;
        foreach ($this->lampLists() as $id => $room) {
            if (function_exists('LL_RequestStatus')) {
                $n += (int)@LL_RequestStatus($id);
            }
        }
        foreach ($this->extras() as $e) {
            $iid = IPS_GetParent($e['VariableID']);
            if ($this->isKnx($iid)) {
                @KNX_RequestStatus($iid);
                $n++;
            }
        }
        $this->SetBuffer('Queried', (string)time());
        $this->push();
        return $n;
    }

    // Zustand als JSON (STZ_GetState)
    public function GetState(): string
    {
        return $this->buildState();
    }

    // ---------- Quellen ----------

    // Lampen-Listen: Instanz-ID => Raumname
    private function lampLists(bool $all = false): array
    {
        $found = IPS_GetInstanceListByModuleID(self::LAMP_LIST);
        if ($all) {
            return $found;
        }
        $cfg = [];
        foreach (json_decode($this->ReadPropertyString('Lists'), true) ?: [] as $row) {
            $id = (int)($row['InstanceID'] ?? 0);
            if ($id > 0) {
                $cfg[$id] = $row;
            }
        }
        $ids = $this->ReadPropertyBoolean('AutoLists') ? array_unique(array_merge(array_keys($cfg), $found)) : array_keys($cfg);
        $out = [];
        foreach ($ids as $id) {
            if (!IPS_InstanceExists($id) || !empty($cfg[$id]['Hide'])) {
                continue;
            }
            $room = trim((string)($cfg[$id]['Room'] ?? ''));
            $out[$id] = $room !== '' ? $room : IPS_GetName($id);
        }
        return $out;
    }

    private function extras(): array
    {
        $out = [];
        foreach (json_decode($this->ReadPropertyString('Extra'), true) ?: [] as $i => $e) {
            $id = (int)($e['VariableID'] ?? 0);
            if ($id > 1 && IPS_VariableExists($id)) {
                $out[$i] = $e + ['VariableID' => $id];
            }
        }
        return $out;
    }

    // Räume mit Lampen: [{key, name, lights: [{k, name, on, dim, can}]}]
    private function collect(): array
    {
        $rooms = [];
        foreach ($this->lampLists() as $id => $room) {
            $lights = function_exists('LL_GetLights') ? (json_decode((string)@LL_GetLights($id), true) ?: []) : [];
            $key = 'R' . md5(mb_strtolower($room));
            $rooms[$key] ??= ['key' => $key, 'name' => $room, 'lights' => []];
            foreach ($lights as $l) {
                $rooms[$key]['lights'][] = [
                    'k'    => 'L' . $id . '_' . $l['i'],
                    'name' => (string)$l['name'],
                    'on'   => $l['on'],
                    'dim'  => $l['dim'] ?? null,
                    'can'  => (bool)($l['can'] ?? true)
                ];
            }
        }
        foreach ($this->extras() as $i => $e) {
            $room = trim((string)($e['Room'] ?? '')) ?: 'Weitere';
            $key = 'R' . md5(mb_strtolower($room));
            $rooms[$key] ??= ['key' => $key, 'name' => $room, 'lights' => []];
            $vid = $e['VariableID'];
            $v = IPS_GetVariable($vid);
            $known = $v['VariableUpdated'] > 0;
            $val = GetValue($vid);
            $dim = null;
            if ($v['VariableType'] == 1 || $v['VariableType'] == 2) {
                [$min, $max] = $this->range($vid);
                $dim = (int)round(((float)$val - $min) / max(0.000001, $max - $min) * 100);
            }
            $rooms[$key]['lights'][] = [
                'k'    => 'X' . $i,
                'name' => (string)($e['Name'] ?? IPS_GetName($vid)),
                'on'   => $known ? ($v['VariableType'] == 0 ? (bool)$val : (float)$val > 0) : null,
                'dim'  => $known ? $dim : null,
                'can'  => ($v['VariableCustomAction'] ?? 0) > 1 || (($v['VariableCustomAction'] ?? 0) == 0 && ($v['VariableAction'] ?? 0) > 0)
            ];
        }
        return array_values(array_filter($rooms, fn($r) => count($r['lights']) > 0));
    }

    // ---------- Schalten ----------

    private function switchLight(string $k, bool $on): void
    {
        if ($k !== '' && $k[0] === 'L' && preg_match('/^L(\d+)_(\d+)$/', $k, $m)) {
            if (IPS_InstanceExists((int)$m[1])) {
                IPS_RequestAction((int)$m[1], 'switch_' . $m[2], $on);
            }
            return;
        }
        if (preg_match('/^X(\d+)$/', $k, $m)) {
            $e = $this->extras()[(int)$m[1]] ?? null;
            if (!$e) {
                return;
            }
            $vid = $e['VariableID'];
            $t = IPS_GetVariable($vid)['VariableType'];
            if ($t == 0) {
                RequestAction($vid, $on);
            } else {
                [$min, $max] = $this->range($vid);
                RequestAction($vid, $t == 1 ? (int)($on ? $max : $min) : (float)($on ? $max : $min));
            }
        }
    }

    // ---------- Beobachten und Abfragen ----------

    // VM_UPDATE für alle beteiligten Variablen anmelden (neue Lampen werden jede Minute erkannt)
    private function watch(): void
    {
        $want = [];
        foreach ($this->lampLists() as $id => $room) {
            if (function_exists('LL_GetVariableIDs')) {
                $want = array_merge($want, json_decode((string)@LL_GetVariableIDs($id), true) ?: []);
            }
        }
        foreach ($this->extras() as $e) {
            $want[] = $e['VariableID'];
        }
        $want = array_values(array_unique(array_map('intval', $want)));
        $old = json_decode($this->ReadAttributeString('Watched'), true) ?: [];
        foreach (array_diff($old, $want) as $id) {
            $this->UnregisterMessage($id, VM_UPDATE);
        }
        foreach (array_diff($want, $old) as $id) {
            $this->RegisterMessage($id, VM_UPDATE);
        }
        if ($want !== $old) {
            $this->WriteAttributeString('Watched', json_encode($want));
            $this->push();
        }
    }

    private function poll(): void
    {
        $min = $this->ReadPropertyInteger('PollMinutes');
        if ($min <= 0) {
            return;
        }
        $last = (int)$this->GetBuffer('PollAt');
        if (time() - $last >= $min * 60 - 5) {
            $this->SetBuffer('PollAt', (string)time());
            $this->RequestStatus();
        }
    }

    // ---------- Hilfsfunktionen ----------

    private function isKnx(int $iid): bool
    {
        if ($iid <= 0 || !IPS_InstanceExists($iid) || !function_exists('KNX_RequestStatus')) {
            return false;
        }
        $inst = IPS_GetInstance($iid);
        $name = IPS_GetModule($inst['ModuleInfo']['ModuleID'])['ModuleName'] ?? '';
        return strpos($name, 'KNX') === 0 && $inst['ConnectionID'] > 0;
    }

    private function range(int $id): array
    {
        $v = IPS_GetVariable($id);
        $p = $v['VariableCustomProfile'] ?: $v['VariableProfile'];
        if ($p !== '' && IPS_VariableProfileExists($p)) {
            $pr = IPS_GetVariableProfile($p);
            if ($pr['MaxValue'] > $pr['MinValue']) {
                return [$pr['MinValue'], $pr['MaxValue']];
            }
        }
        return [0, 100];
    }

    private function buildState(): string
    {
        $rooms = $this->collect();
        $total = $on = $unknown = 0;
        foreach ($rooms as $r) {
            foreach ($r['lights'] as $l) {
                $total++;
                $on += $l['on'] === true ? 1 : 0;
                $unknown += $l['on'] === null ? 1 : 0;
            }
        }
        $this->setIfChanged('OnCount', $on);
        $this->setIfChanged('AnyOn', $on > 0);
        return $this->tileJson([
            'rooms'   => $rooms,
            'total'   => $total,
            'on'      => $on,
            'unknown' => $unknown,
            'confirm' => $this->ReadPropertyBoolean('ConfirmAllOff'),
            'startOn' => $this->ReadPropertyBoolean('StartOn'),
            'queried' => (int)$this->GetBuffer('Queried'),
            'now'     => time()
        ]);
    }

}
