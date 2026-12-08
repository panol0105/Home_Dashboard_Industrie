<?php
declare(strict_types=1);

require_once __DIR__ . '/../libs/TileFont.php';
require_once __DIR__ . '/../libs/TileCore.php';

/**
 * Szenen: Szenen aus Instanzen der Symcon-Szenensteuerung (SZS) als Kachel aufrufen.
 * Die Szenen werden aus der Szenensteuerung gelesen (Variablen „Scene1“ … „SceneN“, Name = Variablenname),
 * die aktive Szene aus deren Variable „ActiveScene“. Optional können Szenen per langem Druck gespeichert werden.
 */
class Szenen extends IPSModule
{
    use TileFont;
    use TileCore;

    public function Create()
    {
        parent::Create();
        $this->tileRegister();
        $this->RegisterPropertyString('Groups', '[]');        // [{InstanceID, Title}]
        $this->RegisterPropertyBoolean('AllowSave', false);
        $this->RegisterPropertyBoolean('ShowTitles', true);
        $this->RegisterAttributeString('Watched', '[]');
        $this->RegisterAttributeString('LastCalled', '{}');   // Instanz => Szenennummer (falls keine „ActiveScene“-Variable)
        $this->RegisterTimer('Refresh', 0, 'IPS_RequestAction($_IPS["TARGET"], "refresh", 0);');
        $this->SetVisualizationType(1);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        if (IPS_GetKernelRunlevel() != KR_READY) {
            return;
        }
        $this->watch();
        // neue oder umbenannte Szenen jede Minute übernehmen
        $this->SetTimerInterval('Refresh', 60 * 1000);
        $bad = [];
        foreach ($this->groups() as $g) {
            if (!$this->scenes($g['id'])) {
                $bad[] = IPS_GetName($g['id']);
            }
        }
        $this->SetStatus(!$this->groups() ? 201 : ($bad ? 202 : 102));
        $this->push();
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message == IPS_KERNELSTARTED) {
            $this->ApplyChanges();
        } elseif ($Message == VM_UPDATE || (defined('OM_CHANGENAME') && $Message == OM_CHANGENAME)) {
            $this->push();
        }
    }

    public function GetConfigurationForm()
    {
        return $this->tileJson([
            'status'   => [
                ['code' => 102, 'icon' => 'active', 'caption' => 'Aktiv'],
                ['code' => 201, 'icon' => 'inactive', 'caption' => 'Bitte mindestens eine Szenensteuerung auswählen'],
                ['code' => 202, 'icon' => 'error', 'caption' => 'Mindestens eine ausgewählte Instanz enthält keine Szenen (ist es eine Szenensteuerung?)']
            ],
            'elements' => [
                ['type' => 'List', 'name' => 'Groups', 'caption' => 'Szenensteuerungen (jede wird als eigene Gruppe angezeigt)',
                 'add' => true, 'delete' => true, 'changeOrder' => true, 'rowCount' => 6, 'columns' => [
                    ['caption' => 'Szenensteuerung', 'name' => 'InstanceID', 'width' => '300px', 'add' => 0, 'edit' => ['type' => 'SelectInstance']],
                    ['caption' => 'Überschrift (leer = Name der Instanz)', 'name' => 'Title', 'width' => 'auto', 'add' => '', 'edit' => ['type' => 'ValidationTextBox']]
                 ]],
                ['type' => 'Label', 'caption' => 'Die Szenen und ihre Namen kommen aus der Szenensteuerung: Szenen-Variablen dort umbenennen (z. B. „Kochen“, „Fernsehen“) oder ausblenden. Das Symbol wählt die Kachel nach dem Namen.'],
                ['type' => 'CheckBox', 'name' => 'ShowTitles', 'caption' => 'Überschriften der Gruppen anzeigen'],
                ['type' => 'CheckBox', 'name' => 'AllowSave', 'caption' => 'Szene per langem Druck mit den aktuellen Werten speichern (mit Rückfrage)']
            ],
            'actions'  => [['type' => 'Label', 'caption' => 'Szenen aufrufen per Skript: SZN_CallScene($id, Szenensteuerung, Nummer);']]
        ]);
    }

    public function GetVisualizationTile()
    {
        $html = file_get_contents(__DIR__ . '/module.html');
        return $this->tileFontCss() . $html . '<script>handleMessage(' . json_encode($this->buildState()) . ');</script>';
    }

    /**
     * Idents: "call" / "save" (Wert: "<Instanz>_<Nummer>"), "refresh"
     */
    public function RequestAction($Ident, $Value)
    {
        if ($this->tileAction((string)$Ident, $Value)) {
            return;
        }
        if ($Ident === 'refresh') {
            $this->watch();
            $this->push();
            return;
        }
        if (!preg_match('/^(\d+)_(\d+)$/', (string)$Value, $m)) {
            throw new Exception('Ungültiger Wert: ' . $Value);
        }
        if ($Ident === 'call') {
            $this->CallScene((int)$m[1], (int)$m[2]);
        } elseif ($Ident === 'save') {
            if (!$this->ReadPropertyBoolean('AllowSave')) {
                throw new Exception('Speichern ist in der Instanz nicht freigegeben');
            }
            $this->SaveScene((int)$m[1], (int)$m[2]);
        } else {
            throw new Exception('Ungültiger Ident: ' . $Ident);
        }
    }

    // Szene aufrufen (SZN_CallScene)
    public function CallScene(int $SceneControl, int $Number): bool
    {
        if (!$this->known($SceneControl, $Number)) {
            return false;
        }
        $last = json_decode($this->ReadAttributeString('LastCalled'), true) ?: [];
        $last[(string)$SceneControl] = $Number;
        $this->WriteAttributeString('LastCalled', json_encode($last));
        $this->SetBuffer('Called', json_encode(['id' => $SceneControl, 'n' => $Number, 't' => time()]));
        $ok = function_exists('SZS_CallScene')
            ? (bool)SZS_CallScene($SceneControl, $Number)
            : $this->viaVariable($SceneControl, $Number, 2);
        $this->push();
        return $ok;
    }

    // Aktuelle Werte in Szene speichern (SZN_SaveScene)
    public function SaveScene(int $SceneControl, int $Number): bool
    {
        if (!$this->known($SceneControl, $Number)) {
            return false;
        }
        $ok = function_exists('SZS_SaveScene')
            ? (bool)SZS_SaveScene($SceneControl, $Number)
            : $this->viaVariable($SceneControl, $Number, 1);
        $this->SetBuffer('Saved', json_encode(['id' => $SceneControl, 'n' => $Number, 't' => time(), 'ok' => $ok]));
        $this->push();
        return $ok;
    }

    // Zustand als JSON (SZN_GetState)
    public function GetState(): string
    {
        return $this->buildState();
    }

    // ---------- Szenensteuerung lesen ----------

    private function groups(): array
    {
        $out = [];
        foreach (json_decode($this->ReadPropertyString('Groups'), true) ?: [] as $row) {
            $id = (int)($row['InstanceID'] ?? 0);
            if ($id > 0 && IPS_InstanceExists($id)) {
                $title = trim((string)($row['Title'] ?? ''));
                $out[] = ['id' => $id, 'title' => $title !== '' ? $title : IPS_GetName($id)];
            }
        }
        return $out;
    }

    // Szenen einer Szenensteuerung: [{n, name, var}], sortiert nach Nummer; ausgeblendete Szenen werden übersprungen
    private function scenes(int $inst): array
    {
        $out = [];
        foreach (IPS_GetChildrenIDs($inst) as $c) {
            $o = IPS_GetObject($c);
            if ($o['ObjectType'] != 2 || !preg_match('/^Scene(\d+)$/', (string)$o['ObjectIdent'], $m)) {
                continue;
            }
            if (!empty($o['ObjectIsHidden'])) {
                continue;
            }
            $out[] = ['n' => (int)$m[1], 'name' => IPS_GetName($c), 'var' => $c];
        }
        usort($out, fn($a, $b) => $a['n'] <=> $b['n']);
        return $out;
    }

    private function activeVar(int $inst): int
    {
        $id = @IPS_GetObjectIDByIdent('ActiveScene', $inst);
        return $id ? (int)$id : 0;
    }

    private function known(int $inst, int $n): bool
    {
        foreach ($this->groups() as $g) {
            if ($g['id'] === $inst) {
                foreach ($this->scenes($inst) as $sc) {
                    if ($sc['n'] === $n) {
                        return true;
                    }
                }
            }
        }
        $this->LogMessage('Szene ' . $n . ' der Instanz ' . $inst . ' ist in dieser Kachel nicht eingerichtet', KL_WARNING);
        return false;
    }

    // Ohne SZS-Funktionen (z. B. ältere Version): Aktion der Szenen-Variable auslösen (1 = Speichern, 2 = Ausführen)
    private function viaVariable(int $inst, int $n, int $action): bool
    {
        $id = @IPS_GetObjectIDByIdent('Scene' . $n, $inst);
        if (!$id) {
            return false;
        }
        RequestAction((int)$id, $action);
        return true;
    }

    // Aktive Szene (VM_UPDATE) und Namen der Szenen (OM_CHANGENAME) beobachten
    private function watch(): void
    {
        $want = [];
        foreach ($this->groups() as $g) {
            if ($a = $this->activeVar($g['id'])) {
                $want[] = [$a, VM_UPDATE];
            }
            if (defined('OM_CHANGENAME')) {
                foreach ($this->scenes($g['id']) as $sc) {
                    $want[] = [$sc['var'], OM_CHANGENAME];
                }
            }
        }
        $old = json_decode($this->ReadAttributeString('Watched'), true) ?: [];
        $key = fn($p) => $p[0] . ':' . $p[1];
        $oldK = array_map($key, $old);
        $wantK = array_map($key, $want);
        foreach ($old as $p) {
            if (!in_array($key($p), $wantK, true)) {
                $this->UnregisterMessage($p[0], $p[1]);
            }
        }
        foreach ($want as $p) {
            if (!in_array($key($p), $oldK, true)) {
                $this->RegisterMessage($p[0], $p[1]);
            }
        }
        $this->WriteAttributeString('Watched', json_encode($want));
    }

    private function buildState(): string
    {
        $last = json_decode($this->ReadAttributeString('LastCalled'), true) ?: [];
        $groups = [];
        foreach ($this->groups() as $g) {
            $scenes = $this->scenes($g['id']);
            $a = $this->activeVar($g['id']);
            $activeName = $a ? (string)GetValue($a) : null;
            $active = null;
            foreach ($scenes as $sc) {
                if ($activeName !== null ? $sc['name'] === $activeName : ($last[(string)$g['id']] ?? null) === $sc['n']) {
                    $active = $sc['n'];
                }
            }
            $groups[] = [
                'id'      => $g['id'],
                'title'   => $g['title'],
                'scenes'  => array_map(fn($sc) => ['n' => $sc['n'], 'name' => $sc['name']], $scenes),
                'active'  => $active,
                'hasActive' => $a > 0,
                'activeName' => $activeName
            ];
        }
        return $this->tileJson([
            'groups'     => $groups,
            'allowSave'  => $this->ReadPropertyBoolean('AllowSave'),
            'showTitles' => $this->ReadPropertyBoolean('ShowTitles'),
            'called'     => json_decode($this->GetBuffer('Called') ?: 'null', true),
            'saved'      => json_decode($this->GetBuffer('Saved') ?: 'null', true),
            'now'        => time()
        ]);
    }

}
