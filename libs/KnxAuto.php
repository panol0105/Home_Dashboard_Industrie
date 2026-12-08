<?php
declare(strict_types=1);

/**
 * KnxAuto: legt aus eingetragenen KNX-Gruppenadressen automatisch
 * KNX-DPT-Instanzen (mit ihren Variablen) unterhalb der Modul-Instanz an,
 * hält Adresse, Datentyp und Namen aktuell und entfernt nicht mehr
 * benötigte Instanzen wieder.
 *
 * Angelegte Instanzen tragen ein Ident mit dem Präfix "KNX_".
 */
trait KnxAuto
{
    // "1/2/3" -> [1, 2, 3]; null bei ungültiger Adresse
    protected function knxParse(string $ga): ?array
    {
        if (!preg_match('~^\s*(\d{1,2})\s*/\s*(\d{1,2})\s*/\s*(\d{1,3})\s*$~', $ga, $m)) {
            return null;
        }
        $a = [(int)$m[1], (int)$m[2], (int)$m[3]];
        if ($a[0] > 31 || $a[1] > 7 || $a[2] > 255) {
            return null;
        }
        return $a;
    }

    // GUID des Symcon-Moduls "KNX DPT <n>" anhand des Modulnamens (gibt es mehrere, das zum Gateway passende)
    protected function knxModule(int $dpt, int $gateway = 0): string
    {
        static $cache = [];
        $key = $dpt . '|' . $gateway;
        if (isset($cache[$key])) {
            return $cache[$key];
        }
        $found = [];
        foreach (IPS_GetModuleList() as $guid) {
            if (IPS_GetModule($guid)['ModuleName'] === 'KNX DPT ' . $dpt) {
                $found[] = $guid;
            }
        }
        if (!$found) {
            throw new Exception('Symcon-Modul „KNX DPT ' . $dpt . '“ nicht gefunden');
        }
        foreach ($found as $guid) {
            if ($gateway > 1 && $this->knxFits($guid, $gateway) === true) {
                return $cache[$key] = $guid;
            }
        }
        return $cache[$key] = $found[0];
    }

    // Passt eine Instanz des Moduls $guid unter die Instanz $parent (Datenfluss)? null = nicht prüfbar
    protected function knxFits(string $guid, int $parent): ?bool
    {
        if ($parent <= 1 || !IPS_InstanceExists($parent)) {
            return false;
        }
        $need = IPS_GetModule($guid)['ParentRequirements'] ?? null;
        $impl = IPS_GetModule(IPS_GetInstance($parent)['ModuleInfo']['ModuleID'])['Implemented'] ?? null;
        if (!is_array($need) || !is_array($impl) || !$need) {
            return null;
        }
        return (bool)array_intersect(array_map('strtoupper', $need), array_map('strtoupper', $impl));
    }

    /**
     * Das ausgewählte KNX-Gateway – oder die passende Instanz daneben, wenn versehentlich die Schnittstelle (I/O)
     * oder der KNX-Konfigurator ausgewählt wurde. 0 = nichts Passendes gefunden.
     */
    protected function knxResolve(int $selected): int
    {
        if ($selected <= 1 || !IPS_InstanceExists($selected)) {
            return 0;
        }
        try {
            $ref = $this->knxModule(1);
        } catch (Throwable $e) {
            return $selected;
        }
        if ($this->knxFits($ref, $selected) !== false) {
            return $selected;           // passt (oder lässt sich nicht prüfen)
        }
        // übergeordnet, z. B. Konfigurator → Gateway
        $p = (int)IPS_GetInstance($selected)['ConnectionID'];
        for ($i = 0; $i < 3 && $p > 1 && IPS_InstanceExists($p); $i++) {
            if ($this->knxFits($ref, $p)) {
                return $p;
            }
            $p = (int)IPS_GetInstance($p)['ConnectionID'];
        }
        // untergeordnet, z. B. Schnittstelle (I/O) → Gateway
        $hit = [];
        foreach (IPS_GetInstanceList() as $iid) {
            if ((int)IPS_GetInstance($iid)['ConnectionID'] === $selected && $this->knxFits($ref, $iid)) {
                $hit[] = $iid;
            }
        }
        return count($hit) === 1 ? $hit[0] : 0;
    }

    // Module, die als KNX-Gateway in Frage kommen (für die Auswahlliste im Formular)
    protected function knxGatewayModules(): array
    {
        try {
            $need = IPS_GetModule($this->knxModule(1))['ParentRequirements'] ?? null;
        } catch (Throwable $e) {
            return [];
        }
        if (!is_array($need) || !$need) {
            return [];
        }
        $need = array_map('strtoupper', $need);
        $out = [];
        foreach (IPS_GetModuleList() as $g) {
            $impl = IPS_GetModule($g)['Implemented'] ?? null;
            if (is_array($impl) && array_intersect($need, array_map('strtoupper', $impl))) {
                $out[] = $g;
            }
        }
        return $out;
    }

    // Ausgewähltes KNX-Gateway (0, wenn keins ausgewählt ist)
    protected function knxGateway(int $selected): int
    {
        return ($selected > 1 && IPS_InstanceExists($selected)) ? $selected : 0;
    }

    // Anzahl automatisch angelegter Instanzen ohne Gateway-Verbindung
    protected function knxUnconnected(array $wanted): int
    {
        $n = 0;
        foreach (array_keys($wanted) as $ident) {
            $iid = $this->knxInstance($ident);
            if ($iid > 0 && IPS_GetInstance($iid)['ConnectionID'] === 0) {
                $n++;
            }
        }
        return $n;
    }

    // Prüft vor dem Senden, ob eine eigene KNX-Variable an einem Gateway hängt
    protected function knxCanSend(int $varID): bool
    {
        $iid = IPS_GetParent($varID);
        if ($iid > 0 && IPS_InstanceExists($iid) && IPS_GetParent($iid) === $this->InstanceID
            && IPS_GetInstance($iid)['ConnectionID'] === 0) {
            $this->LogMessage('„' . IPS_GetName($iid) . '“ ist mit keinem KNX-Gateway verbunden. Bitte unter „KNX-Gruppenadressen“ das Gateway auswählen.', KL_ERROR);
            $this->SetStatus(202);
            return false;
        }
        return true;
    }

    protected function knxInstance(string $ident): int
    {
        $id = (int)@IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        return ($id > 0 && IPS_InstanceExists($id)) ? $id : 0;
    }

    // Variable der automatisch angelegten Instanz (0, wenn es keine gibt)
    protected function knxVar(string $ident): int
    {
        $iid = $this->knxInstance($ident);
        if ($iid === 0) {
            return 0;
        }
        foreach (IPS_GetChildrenIDs($iid) as $c) {
            if (IPS_VariableExists($c)) {
                return $c;
            }
        }
        return 0;
    }

    /**
     * Gleicht die KNX-Instanzen mit der gewünschten Liste ab.
     * $wanted: ident => ['ga' => '1/2/3', 'dpt' => 9, 'dim' => 1, 'write' => true, 'name' => 'Solltemperatur']
     * Rückgabe: Liste der Fehlermeldungen
     */
    protected function knxSync(array $wanted, int $selected): array
    {
        $errors = [];
        $chosen = $this->knxGateway($selected);
        $gateway = $this->knxResolve($chosen);
        if ($wanted && $chosen === 0) {
            $errors[] = 'Kein KNX-Gateway ausgewählt. Bitte unter „KNX-Gruppenadressen“ das KNX-Gateway auswählen und übernehmen.';
        } elseif ($wanted && $gateway === 0) {
            $errors[] = '„' . IPS_GetName($chosen) . '“ ist kein KNX-Gateway. Bitte unter „KNX-Gruppenadressen“ das KNX-Gateway auswählen '
                . '(die Instanz, an der die KNX-Geräte hängen – nicht die Schnittstelle und nicht den Konfigurator).';
        } elseif ($gateway !== $chosen) {
            $this->SendDebug('KNX', '„' . IPS_GetName($chosen) . '“ ist nicht das Gateway selbst – verbunden wird mit „' . IPS_GetName($gateway) . '“', 0);
        }
        foreach ($wanted as $ident => $w) {
            try {
                $this->knxEnsure($ident, $w, $gateway);
            } catch (Throwable $e) {
                $errors[] = $e->getMessage();
            }
        }
        // nicht mehr benötigte Instanzen entfernen
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $c) {
            $o = IPS_GetObject($c);
            if ($o['ObjectType'] === 1 && strpos($o['ObjectIdent'], 'KNX_') === 0 && !isset($wanted[$o['ObjectIdent']])) {
                IPS_DeleteInstance($c);
            }
        }
        foreach ($errors as $e) {
            $this->LogMessage($e, KL_ERROR);
        }
        return $errors;
    }

    protected function knxEnsure(string $ident, array $w, int $gateway): void
    {
        $a = $this->knxParse((string)$w['ga']);
        if ($a === null) {
            throw new Exception('Ungültige Gruppenadresse „' . $w['ga'] . '“ bei ' . $w['name'] . ' (Format Haupt/Mittel/Unter, z. B. 3/1/20)');
        }
        $guid = $this->knxModule((int)$w['dpt'], $gateway);
        $iid = $this->knxInstance($ident);
        if ($iid > 0 && IPS_GetInstance($iid)['ModuleInfo']['ModuleID'] !== $guid) {
            IPS_DeleteInstance($iid);   // Datentyp geändert
            $iid = 0;
        }
        if ($iid === 0) {
            $iid = IPS_CreateInstance($guid);
            IPS_SetParent($iid, $this->InstanceID);
            IPS_SetIdent($iid, $ident);
        }
        // mit dem Gateway verbinden (vorher prüfen, damit keine Symcon-Warnung „Datenfluss ist inkompatibel“ entsteht)
        $failed = false;
        $con = (int)IPS_GetInstance($iid)['ConnectionID'];
        if ($gateway > 1 && $con !== $gateway) {
            if ($con > 0) {
                @IPS_DisconnectInstance($iid);
            }
            $failed = $this->knxFits($guid, $gateway) === false || @IPS_ConnectInstance($iid, $gateway) === false;
        }
        IPS_SetName($iid, $w['name']);
        IPS_SetInfo($iid, 'Automatisch angelegt von ' . IPS_GetName($this->InstanceID) . ' (GA ' . implode('/', $a) . ')');
        IPS_SetProperty($iid, 'Address1', $a[0]);
        IPS_SetProperty($iid, 'Address2', $a[1]);
        IPS_SetProperty($iid, 'Address3', $a[2]);
        IPS_SetProperty($iid, 'Dimension', (int)$w['dim']);
        IPS_SetProperty($iid, 'CapabilityReceive', true);
        IPS_SetProperty($iid, 'CapabilityWrite', (bool)$w['write']);
        IPS_SetProperty($iid, 'EmulateStatus', (bool)$w['write']);
        if (IPS_HasChanges($iid)) {
            IPS_ApplyChanges($iid);
        }
        $vid = $this->knxVar($ident);
        if ($vid > 0 && IPS_GetName($vid) !== $w['name']) {
            IPS_SetName($vid, $w['name']);
        }
        if ($failed) {
            throw new Exception('„' . $w['name'] . '“ ließ sich nicht mit „' . IPS_GetName($gateway) . '“ verbinden. Bitte unter „KNX-Gruppenadressen“ das KNX-Gateway prüfen.');
        }
    }

    // Prüfsumme der Wunschliste, damit nur bei Änderungen abgeglichen wird
    protected function knxHash(array $wanted, int $gateway): string
    {
        $missing = 0;
        foreach (array_keys($wanted) as $ident) {
            if ($this->knxInstance($ident) === 0) {
                $missing++;
            }
        }
        return md5(json_encode([$wanted, $gateway, $missing, $this->knxUnconnected($wanted)]));
    }

    // Formular-Elemente für Gateway-Auswahl (zur Auswahl stehen nur passende KNX-Gateways)
    protected function knxGatewayElements(): array
    {
        $select = ['type' => 'SelectInstance', 'name' => 'KnxGateway', 'caption' => 'KNX-Gateway (für Gruppenadressen erforderlich)'];
        $valid = $this->knxGatewayModules();
        if ($valid) {
            $select['validModules'] = $valid;
        }
        $out = [$select];
        try {
            $chosen = $this->knxGateway($this->ReadPropertyInteger('KnxGateway'));
            $gateway = $this->knxResolve($chosen);
            if ($chosen > 0 && $gateway === 0) {
                $out[] = ['type' => 'Label', 'caption' => '⚠ „' . IPS_GetName($chosen) . '“ ist kein KNX-Gateway. Bitte das KNX-Gateway wählen (die Instanz, an der die KNX-Geräte hängen).'];
            } elseif ($gateway !== $chosen) {
                $out[] = ['type' => 'Label', 'caption' => 'Hinweis: „' . IPS_GetName($chosen) . '“ ist nicht das Gateway selbst – verbunden wird mit „' . IPS_GetName($gateway) . '“.'];
            }
        } catch (Throwable $e) {
            // Formular trotzdem anzeigen
        }
        $out[] = ['type' => 'Label', 'caption' => 'Trägst du eine Gruppenadresse ein (Format 3/1/20), legt das Modul beim Übernehmen die passende KNX-Instanz samt Variable mit dem jeweiligen Namen an. Eine ausgewählte Variable hat Vorrang vor der Gruppenadresse.'];
        return $out;
    }
}
