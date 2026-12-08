# Symcon-Module

Module für IP-Symcon ab Version 7.1 (Kachel-Visualisierung mit HTML-SDK, entwickelt für 9.x).

- **LampenListe**: mehrere Lampen in einer Kachel als Liste (Schalten, Dimmer, Tunable White, RGBW)
- **KlimaKachel**: ein Klima-Innengerät über das Intesis/HMS-Gateway IN776-MHI per KNX (runder Temperatur-Slider, Betriebsart, Lüfter, Lamellen, Meldungen, Fernbedienungssperre, Zeitschaltuhr)
- **FensterTuerTor**: Fenster, Türen und Tore in einer Liste; mit Öffnen/Schließen-Adressen bedienbar, sonst nur Statusanzeige
- **Fussbodenheizung**: Fußbodenheizung eines Raums (KNX-Raumregler) mit Drehregler, Betriebsart, Ventilanzeige, Diagramm und Zeitschaltuhr
- **KlimaFBH**: Klimagerät und Fußbodenheizung eines Raums in einer Kachel
- **Steckdosen**: schaltbare Steckdosen als Liste, optional mit Wirkleistung und Wirkarbeit
- **Beschattung**: Rollläden und Jalousien mit Auf/Stopp/Ab, Schiebereglern für Position und Lamellen
- **KlimaGruppe**: mehrere KlimaKachel-Instanzen eines Raums als ein Gerät, parallel gesteuert, mit gemeinsamer Auswertung der Rückmeldungen
- **Szenen**: Szenen der Symcon-Szenensteuerung als Kachel aufrufen, aktive Szene hervorgehoben, optional per langem Druck speichern
- **StatusZentrale**: alle Lichter des Hauses auf einen Blick, nach Räumen, mit „Alle aus“, „Raum aus“ und „Status abfragen“
- **Bewegungsmelder**: schaltet bei Bewegung je nach Uhrzeit eine Szene oder Lampen, mit Nachlaufzeit, Helligkeitsbedingung und Sperre; alles in der Kachel einstellbar
- **EnergieDashboard**: Energiefluss und Verbrauch für Einfamilienhaus oder Gewerbe/Industrie – Netz, PV, Speicher, Wallbox, Wärmepumpe, Heizstab und weitere Verbraucher; Tag/Woche/Monat/Jahr, Autarkie, Kosten und Lastspitze

## Energie-Dashboard

**Für wen:** Ein Einfamilienhaus mit PV, Speicher, Wallbox, Wärmepumpe und Heizstab oder ein Gewerbe- bzw. Industriebetrieb mit Lastspitze und vielen Verbrauchern. Unter „Gebäude“ wählst du „Einfamilienhaus“ oder „Gewerbe / Industrie“.

**Quellen:** Je Wert wählst du entweder eine vorhandene Variable (Wechselrichter, Zähler, Modbus, Shelly …) oder trägst eine KNX-Gruppenadresse ein (Leistung DPT 14.056 in W, Zähler DPT 13.013 in kWh, Ladezustand DPT 5.001). Einheiten (W/kW/MW, Wh/kWh/MWh) erkennt das Modul am Profil; bei Bedarf lassen sie sich je Wert festlegen.

| Bereich | Eintragen |
|---|---|
| Netzanschluss (Pflicht) | Leistung (Vorzeichen wählbar), optional Zähler für Bezug und Einspeisung |
| PV-Anlage | einer oder mehrere Wechselrichter: Leistung, optional Zähler |
| Batteriespeicher | Leistung (Vorzeichen wählbar), Ladezustand |
| Verbraucher | Wallbox, Wärmepumpe, Heizstab oder sonstige: Leistung, optional Zähler |
| Kosten | Arbeitspreis, Einspeisevergütung, Leistungspreis (Gewerbe) |
| Lastspitze | Grenze für das Viertelstunden-Mittel, Vorwarnung, Benachrichtigung |

**In der Kachel:**
- **Energiefluss:** PV, Netz, Speicher und Haus bzw. Betrieb, mit Richtung (Bezug/Einspeisung, Laden/Entladen).
- **Verbraucher jetzt:** Leistung je Verbraucher. Was nicht gemessen wird, erscheint als „Sonstiges“.
- **Heute:** Verbrauch, Netzbezug, Einspeisung, PV, Speicher, Autarkie, Eigenverbrauch und Kosten.
- **Verlauf:** Tag, Woche, Monat und Jahr, mit ‹ › auch zurückliegende Zeiträume. Oberhalb der Achse steht der Verbrauch (Eigenversorgung und Netzbezug), unterhalb die Einspeisung. Ein Balken lässt sich antippen; dazu kommen Summen und der Anteil je Verbraucher.
- **Lastspitze (Gewerbe):** Mittel der laufenden Viertelstunde, Prognose für ihr Ende, Grenze und Monatsspitze. Optional zeigt die Karte den Leistungspreis, der sich aus der Monatsspitze ergibt.

**So rechnet das Modul:**
- **Abrechnung:** Alle 10 Sekunden wird abgerechnet. Zählerstände haben Vorrang; ohne Zähler rechnet das Modul Leistung × Zeit. Zählerrücksprünge und unplausible Sprünge werden ignoriert. Lücken über 15 Minuten werden nicht hochgerechnet.
- **Eigene Zähler:** Daraus entstehen eigene Zähler (kWh): Netzbezug, Einspeisung, PV-Erzeugung, Verbrauch, Speicher geladen/entladen und je Verbraucher. Sie werden alle 5 Minuten im Archiv als „Zähler“ gespeichert, jeweils kurz vor der vollen 5-Minuten-Grenze, damit Stunden und Tage stimmen. Die Verläufe kommen aus diesen Zählern, und du kannst sie auch in Symcon selbst verwenden.
- **Verbrauch:** Verbrauch = Netzbezug − Einspeisung + PV + Entladen − Laden.
- **Lastspitze:** Das Viertelstunden-Mittel kommt aus dem Netzbezug der laufenden Viertelstunde (:00/:15/:30/:45). Die Prognose ist Energie bisher plus aktuelle Leistung mal Restzeit. In die Monatsspitze zählen nur vollständig erfasste Viertelstunden.

**Für Automationen** (Statusvariablen):
- **Leistung:** „Verbrauch“, „Netz“, „PV-Überschuss“ (aktuelle Einspeisung, z. B. für Überschussladen oder den Heizstab), „PV-Leistung“, „Speicher“.
- **Quoten:** „Autarkie heute“ und „Eigenverbrauch heute“.
- **Gewerbe:** „Viertelstunde Ø“, „Prognose“, „Monatsspitze“ und „Lastspitze droht“. Die letzte eignet sich, um z. B. Heizstab oder Wallbox abzuschalten.

**Zahlen:** Leistung, Energie und Geld stehen immer mit zwei Nachkommastellen da (z. B. 2,83 kW, 18,70 kWh, 0,45 €). Ab 1.000 wechselt die Einheit (kW → MW, kWh → MWh), damit höchstens drei Stellen vor dem Komma stehen. Prozentwerte bleiben ganzzahlig.

**Kachelgrößen (ab Version 4.1):** Die Kachel passt in jeder Größe ohne Scrollen. Sie wird als Ganzes stufenlos skaliert und zeigt immer die ausführlichste Ansicht, die mit gut lesbarer Schrift hineinpasst.
- **iPad und Browser:** Breite Kacheln sind zwei- oder dreispaltig, mit Flussbild, Heute, Verbrauchern und Verlauf. Das passt auch, wenn die Kachel die Startseite mit zwei kleineren Kacheln teilt:
  - quer etwa zwei Drittel der Breite und volle Höhe, zwei kleine Kacheln rechts daneben
  - quer volle Breite und etwa die halbe Höhe, zwei kleine Kacheln darunter
  - hoch volle Breite und etwa 60 % der Höhe, zwei kleine Kacheln darunter
- **iPhone:** Ab 2×2 erscheinen Flussbild und Kennzahlen, ab 2×3 zusätzlich die Verbraucher. Der Verlauf öffnet sich über die Taste „Verlauf“ als eigene Seite; „Jetzt“ führt zurück (nach zwei Minuten ohne Bedienung auch automatisch). Kachel 1×1: Verbrauch und Netz.
- **Werte werden nie abgeschnitten:** Passt eine Zahl nicht in ihr Feld, wird die Schrift dieser Gruppe etwas kleiner.

**Leistungs-Diagramm (ab Version 4.3):** Ein Tipp aufs Flussbild (auf schmalen Kacheln auf die Zahlen) öffnet das Fenster „Leistung“.
- **Kurven:** alle Wirkleistungen als Linien in kW: Verbrauch, PV, Netz (über null Bezug, unter null Einspeisung), Speicher (über null laden, unter null entladen) und jeder Verbraucher einzeln.
- **Zeitraum:** 1 h, 6 h oder 24 h; ‹ › blättert in frühere Zeiträume. Der zuletzt gewählte Zeitraum wird gemerkt.
- **Bedienung:** Ein Tipp auf die Legende blendet eine Kurve aus und wieder ein. Antippen oder Ziehen im Diagramm zeigt alle Werte zu dieser Uhrzeit.
- **Daten:** Das Modul legt dafür die Variablen „Ø Leistung … (1 min)“ an (auch je Verbraucher), schreibt jede Minute den Mittelwert und speichert sie im Archiv (ca. 0,5 MB je Kurve und Jahr). Der Verlauf beginnt mit dem Update auf 4.3.

**Verbrauchsberechnung (korrigiert in 4.3.1):** Verbrauch = Netzbezug − Einspeisung + PV + Entladen − Laden.
- **Fehler bis 4.3:** Grobe Zähler (z. B. KNX DPT 13.013 in ganzen kWh) springen nur alle paar Minuten. Wurde in einem Abschnitt eingespeist, ergab die Bilanz kurz einen negativen Wert, der auf null gesetzt und verworfen wurde. Der Verbrauch war dadurch zu hoch (Beispiel: 3 kWh statt 1 kWh).
- **Jetzt:** Ist zur gleichen Größe eine Leistung eingetragen, verteilt die Leistung die Energie gleichmäßig und der Zähler gleicht bei jedem Sprung genau ab. Negative Reste werden mit den folgenden Abschnitten verrechnet statt verworfen.
- **Ohne Leistung:** Gibt es zu einem groben Zähler keine Leistung, stimmt die Summe erst nach dem Abgleich; kurz nach einem Zählersprung kann der Verbrauch für einige Minuten zu hoch oder zu niedrig stehen.
- **Alte Werte korrigieren (ab 4.3.2):** Die Taste „Verbrauch neu berechnen“ unten in der Instanz rechnet „Verbrauch gesamt“ und dessen Archiv aus Netzbezug, Einspeisung, PV und Speicher neu. Danach stimmen auch Tag/Woche/Monat/Jahr. Die Taste ändert nur etwas, wenn der gezählte Verbrauch zu hoch ist; ein zweiter Druck ändert nichts.
- **Speicher-Hinweis:** Wurde schon über 5 kWh geladen, aber (fast) nie entladen, steht unten in der Instanz ein Hinweis. Dann bitte Vorzeichen und Leistungs-Variable prüfen, bevor „Verbrauch neu berechnen“ gedrückt wird.
- **Prüfen:** In der Instanz unter „Debug“ zeigt der Eintrag „Bilanz“ alle 10 Sekunden die Leistungen und die abgerechneten Wh je Größe.

Die Kachel wird höchstens alle 2 Sekunden aktualisiert; der Wert ist in der Instanz einstellbar.

## Leistung und Zuverlässigkeit (ab Version 4.0, alle Module)

- **Gebündelte Updates:** Viele Meldungen kurz hintereinander, z. B. „Alle aus“ mit 20 Rückmeldungen, erzeugen nur wenige Kachel-Updates. Das erste geht sofort raus, der Rest gesammelt; beim Energie-Dashboard höchstens alle 2 Sekunden (einstellbar).
- **Keine Wiederholungen:** Unveränderte Zustände, z. B. aus zyklischen Statusmeldungen vom Bus, werden nicht erneut gesendet.
- **Reihenfolge:** Bei gleichzeitigen Meldungen sorgt ein Semaphor dafür, dass kein älterer Zustand einen neueren überholt.
- **Zeichnen:** Die Kachel zeichnet höchstens einmal pro Bild, und nicht sichtbare Kacheln zeichnen erst, wenn sie wieder sichtbar sind. Die passende Ansicht wird nur neu gesucht, wenn sich Größe oder Inhalt wirklich ändern. Im Test sank die Zeit für 100 Meldungen am Stück bei einer Liste mit 24 Einträgen von etwa 550 ms auf etwa 5 ms.
- **Fehler:** Ein Anzeigefehler legt die Kachel nicht mehr lahm. Sie zeigt ein kleines rotes Warnzeichen und meldet den Fehler an Symcon: im Debug-Fenster der Instanz und höchstens einmal pro Stunde im Meldungsfenster.
- **Robustes JSON:** Ungültige Zeichen, z. B. aus KNX-Texten, führen nicht mehr zu einer leeren Kachel.

**Neu für Automationen und Benachrichtigungen:**
- **Status-Zentrale:** „Lichter an (Anzahl)“ und „Licht an“.
- **Fenster, Türen, Tore:**
  - Statusvariablen „Offen (Anzahl)“ und „Etwas offen“.
  - Optional eine Push-Benachrichtigung über die Kachel-Visualisierung, wenn etwas länger als eingestellt offen ist: einmal je Öffnung. Tippen auf die Benachrichtigung öffnet die Kachel.

## Szenen

Voraussetzung ist das Modul **Szenensteuerung** von Symcon (Module Store). Die Kachel liest die Szenen direkt aus den ausgewählten Szenensteuerungs-Instanzen. Jede Instanz wird als eigene Gruppe angezeigt, z. B. „Wohnen“ und „Schlafen“.

- Die Namen der Szenen kommen von den Szenen-Variablen der Szenensteuerung. Benenne sie dort um, z. B. „Kochen“, „Fernsehen“ oder „Gute Nacht“. Ausgeblendete Szenen-Variablen erscheinen nicht in der Kachel.
- Das Symbol wählt die Kachel nach dem Namen: Kochen, Fernsehen, Nacht, Lesen, Party, Abwesend, Morgen, Entspannen, Hell, Aus, Arbeit und Bad. Für andere Namen erscheint ein Stern.
- Die aktive Szene kommt aus der Variable „Aktive Szene“ der Szenensteuerung. Bis die Szenensteuerung die neue Szene meldet, zeigt die Taste einen Ladekreis.
- Speichern ist optional und standardmäßig aus. Mit „Szene per langem Druck speichern“ öffnet ein langer Druck auf eine Szene eine Rückfrage. Danach werden die aktuellen Werte aller Geräte der Szenensteuerung in dieser Szene gespeichert.
- Aufruf per Skript: `SZN_CallScene($id, Szenensteuerung, Nummer)` bzw. direkt `SZS_CallScene(Szenensteuerung, Nummer)`.

## Status-Zentrale (Lichter)

Die Status-Zentrale zeigt, welche Lichter im Haus eingeschaltet sind.

- **Quellen:** Alle Lampen-Listen werden automatisch einbezogen. Jede Lampen-Liste ist ein Raum, benannt nach dem Namen der Instanz. In der Liste „Lampen-Listen“ kannst du Räume umbenennen oder ausblenden. Unter „Weitere Lichter“ kannst du beliebige Variablen ergänzen: Boolean bedeutet an/aus, eine Zahl größer als 0 bedeutet an.
- **Anzeige:** Oben steht, wie viele Lichter an sind, von wie vielen und in wie vielen Räumen. Darunter zeigt die Liste je Raum wahlweise nur die eingeschalteten Lichter, alle Lichter oder die Lichter ohne Rückmeldung.
- **Bedienung:** Du kannst einzelne Lampen schalten oder einen ganzen Raum ausschalten. „Alle aus“ muss mit zweimal Tippen bestätigt werden; das lässt sich abschalten. Geschaltet wird über die jeweilige Lampen-Liste, deshalb gelten deren Gruppenadressen und Dimmer-Logik.
- **Status abfragen:** Die Taste fragt alle Status-Adressen der Lampen beim KNX-Gateway ab, über `KNX_RequestStatus`. Das geht auch regelmäßig: Stelle dazu in der Instanz ein Intervall in Minuten ein. Eine Lampe, die noch nie eine Rückmeldung bekam, erscheint als „Keine Rückmeldung“.
- **Neue Lampen:** Neue Lampen in einer Lampen-Liste erscheinen nach spätestens einer Minute.

Die Lampen-Liste hat dafür drei neue Funktionen: `LL_GetLights`, `LL_GetVariableIDs` und `LL_RequestStatus`. Für die Lampen-Liste selbst gibt es außerdem die Taste „Status vom Gateway abfragen“.

## Bewegungsmelder

*Ab 4.0.1:* Beim Bearbeiten der Standard-Zeitfenster „Tag“ und „Nacht“ erscheinen bei „Lampen“ wieder die Lampen des Raums (vorher blieb die Liste leer).

**In der Instanz** (einmalig, technisch):
- **Welche Lampen kann dieser Melder schalten?**
  - **Lampen eines Raums:** Wähle die Lampen-Liste des Raums. Bleibt das Feld leer, nimmt der Melder die Lampen-Liste aus seiner eigenen Kategorie, z. B. „EG › Flur“.
  - **Lampen mehrerer Räume:** Wähle mehrere Lampen-Listen aus.
  - **Alle Lampen:** Der Melder bietet die Lampen aller Lampen-Listen an.

  Nur die so gewählten Lampen stehen in der Kachel zur Auswahl, und nur diese werden geschaltet. Unter der Auswahl zeigt die Instanz, aus welchen Lampen-Listen die Lampen gerade kommen.
- **Melder:** einer oder mehrere Melder eines Bereichs. Es genügt Bewegung an einem Melder. Je Melder gibst du an:
  - die Gruppenadresse für Bewegung (DPT 1.001) oder eine vorhandene Variable,
  - optional die Helligkeit (DPT 9.004 Lux),
  - optional die Sperr-Adresse am Melder. Sie wird beim Sperren mitgeschaltet, mit „0 = gesperrt“ umkehrbar.
- **Dunkelheit:** die Schwelle für „Nur wenn es dunkel ist“ in Lux.
- **Nur 1-Telegramme:** Sendet der Melder nur „1“ und kein „0“, das Häkchen setzen. Die Nachlaufzeit zählt dann ab der letzten Meldung.

**In der Kachel** (jederzeit, auch vom Handy):
- **Zeitfenster:** z. B. Tag 6–22 und Nacht 22–6, frei wählbar und auch über Mitternacht. Die farbige Tagesleiste zeigt, welches Zeitfenster wann gilt. Überschneiden sich Zeitfenster, gilt das obere; mit dem Pfeil änderst du den Vorrang. Außerhalb aller Zeitfenster schaltet Bewegung nichts.
- **Bei Bewegung:**
  - eine **Szene** aus der Symcon-Szenensteuerung,
  - **Lampen** des Raums, mit „Alle“ bzw. „Keine“ für den ganzen Raum, dimmbare Lampen mit wählbarer Helligkeit,
  - oder **nichts**.
  
  Optional gilt das „nur wenn es dunkel ist“.
- **Wenn keine Bewegung mehr:** Nach der Nachlaufzeit von 1 bis 120 Minuten wird ausgeschaltet, eine Szene aufgerufen (z. B. „Alles aus“) oder nichts getan.
- **Sperren:** 30 Minuten, 1 Stunde, 3 Stunden, bis morgen 6 Uhr oder dauerhaft. Gesperrt schaltet Bewegung nichts, eingeschaltetes Licht bleibt an. Nach der Freigabe läuft die Nachlaufzeit.

**Grundsatz „Hand geht vor“:** Ist das Licht bei Bewegung schon an, oder läuft die gewählte Szene schon, ändert der Melder nichts und schaltet später auch nicht aus. Ausgeschaltet wird nur, was der Melder selbst eingeschaltet hat.

**Statusvariablen:** „Bewegung“ und „Sperre“. „Sperre“ ist schaltbar, z. B. für andere Automationen. Per Skript gibt es `BWM_Lock($id, Minuten)` (0 = frei, -1 = dauerhaft) und `BWM_SetRules($id, JSON)`.

**Uhrzeit:** Die Zeitfenster richten sich nach der Uhrzeit des Symcon-Servers. Läuft Symcon in Docker, muss die Zeitzone des Containers stimmen, z. B. `TZ=Europe/Berlin`. Die Tagesleiste zeigt mit dem Strich, welche Uhrzeit Symcon gerade hat.

## Zeitschaltuhr (Klima-Kachel, Klima-Gruppe, Fußbodenheizung, ab Version 4.3)

- **Anzeige in der Kachel:** Ein blauer Chip zeigt die nächste Schaltzeit, z. B. „06:00 · Ein 21 °C“ oder an einem anderen Tag „Mo 06:00 · Ein 21 °C“. Das Uhr-Symbol ist dann blau hinterlegt. Ist die Zeitschaltuhr aus, steht dort grau „Zeitschaltuhr aus“. Ein Tipp auf den Chip öffnet die Schaltzeiten.
- **Ein/Aus:** Oben im Schaltzeiten-Fenster gibt es den Schalter „Zeitschaltuhr aktiv“. Er wirkt sofort. Aus heißt: alle Schaltzeiten pausiert, sie bleiben gespeichert. Verpasste Zeiten werden beim Wiedereinschalten nicht nachgeholt.
- **Variable:** „Zeitschaltuhr aktiv“ (Ein/Aus) je Instanz, schaltbar auch per Skript oder Ereignis, z. B. für einen Urlaubsmodus. Nach dem Update ist sie eingeschaltet.
- **Klima-Gruppe:** Der Schalter der Gruppe schaltet die Zeitschaltuhren aller Klima-Kacheln der Gruppe mit. Steht danach ein Gerät anders, zeigt die Gruppe „teilweise aktiv“.
- **Klima + Fußbodenheizung in einer Kachel:** Der Chip zeigt die frühere der beiden nächsten Schaltzeiten.

## Fußbodenheizung (Fussbodenheizung, KlimaFBH)

Geregelt wird im KNX-Raumregler. Symcon setzt Sollwert und Betriebsart und zeigt Ist-Temperatur und Ventil an.

| Feld | Datentyp | Richtung |
|---|---|---|
| Solltemperatur Steuern / Status | DPT 9.001 | schreibend / lesend |
| Betriebsart Steuern / Status | DPT 20.102 (1 Komfort, 2 Standby, 3 Nacht, 4 Frostschutz) | schreibend / lesend |
| Ist-Temperatur | DPT 9.001 | lesend |
| Stellgröße / Ventil | DPT 5.001 (Prozent) oder DPT 1.001 (Ein/Aus) | lesend |

Status-Adressen sind optional; ohne Status zeigt die Kachel den zuletzt gesendeten Wert. Fehlende Rückmeldungen werden angezeigt und beim Gateway nachgefragt. Ist- und Solltemperatur werden für das Diagramm aufgezeichnet.

**KlimaFBH** hat alle Funktionen der Klima-Kachel und darunter den Bereich „Fußbodenheizung“. Das Diagramm zeigt Klima- und FBH-Temperaturen, die Zeitschaltuhr kann zusätzlich die FBH-Betriebsart setzen. KlimaFBH-Instanzen lassen sich (noch) nicht in eine KlimaGruppe aufnehmen.

## Steckdosen

| Spalte | Datentyp | Hinweis |
|---|---|---|
| GA Schalten / GA Status | DPT 1.001 | ohne Schalt-Adresse nur Anzeige |
| GA Wirkleistung | DPT 14.056 (W) | optional, nur sichtbar wenn verknüpft |
| GA Wirkarbeit | DPT 13.013 (kWh) | optional, nur sichtbar wenn verknüpft |
| Nachfragen | – | Ausschalten muss bestätigt werden; „Alle aus“ lässt diese Steckdosen an |

## Beschattung (Rollläden, Jalousien)

| Spalte | Datentyp | Hinweis |
|---|---|---|
| GA Auf/Ab | DPT 1.008 (0 = auf, 1 = ab) | fehlt sie, fahren Auf/Ab über die Position |
| GA Stopp | DPT 1.007 | Stopp / Lamellenschritt |
| GA Position / Status | DPT 5.001 (0 % = offen, 100 % = geschlossen) | Schieberegler „Position“ |
| GA Lamelle / Status | DPT 5.001 | nur Jalousie, Schieberegler „Lamellen“ |
| Laufzeit | Sekunden | so lange zeigt die Kachel „Fährt auf/ab …“ |

Oben in der Kachel: „Alle auf“ und „Alle ab“ sowie eine Übersicht (in Fahrt, geschlossen, offen).

## Fenster, Türen und Tore

Pro Eintrag: Name, Art (Tor, Tür, Fenster) und die Gruppenadressen (alle DPT 1.001):

| Spalte | Bedeutung |
|---|---|
| GA Öffnen / GA Schließen | Befehl, es wird eine 1 gesendet. Leer = nur Statusanzeige |
| GA geöffnet / GA geschlossen | Endlagen-Rückmeldungen. Eine davon reicht (z. B. Fensterkontakt nur „geöffnet“) |
| Laufzeit | so lange zeigt die Kachel nach einem Befehl „Öffnet …“ / „Schließt …“ mit Fortschrittsbalken |
| Nachfragen | Befehl muss in der Kachel ein zweites Mal bestätigt werden (empfohlen für Tore) |

Zustände: Geöffnet, Geschlossen, Zwischenstellung (keine Endlage gemeldet), Endlagen-Fehler (beide gleichzeitig), Keine Rückmeldung. Wird die Endlage innerhalb der Laufzeit nicht erreicht, zeigt die Kachel einen Hinweis.

## Schrift

Die Kacheln nutzen die Schrift Poppins aus dem lokalen Ordner `libs/fonts` (eingebettet, keine Internetverbindung nötig). Poppins steht unter der SIL Open Font License, siehe `libs/fonts/OFL-Poppins.txt`.

**Gestaltung (ab Version 4.2, filigran):**
- **Schriftschnitte:** Poppins Light für große Zahlen (z. B. Temperatur), Regular für Text, Medium für Namen und Werte. Fett wird nicht mehr verwendet. Alle Texte stehen in Poppins, auch Eingabefelder und Tasten.
- **Schriftfarbe:** RGB 87, 87, 87 (#575757); Nebentexte etwas heller (#808080).
- **Linien:** Symbole, Drehregler, Diagramme und Energiefluss haben dünnere Linien.
- **Schriftdateien:** Eingebettet werden nur die drei verwendeten Schnitte, jeweils auf die benötigten Zeichen reduziert (je etwa 10 KB).

## Update von Version 2.2 oder älter

Das Gruppen-Modul hieß früher „KlimaRaum“ und hat ab Version 2.3 eine eigene Kennung.

1. Eine neue Instanz „KlimaGruppe“ anlegen, die Geräte eintragen und die neue Instanz in die Visualisierung aufnehmen.
2. Die alte Raum- bzw. Gruppen-Instanz löschen.
3. Den Ordner `KlimaRaum` aus dem Repository löschen.

## Installation

1. Diesen Ordner als öffentliches GitHub-Repository hochladen (library.json liegt ganz oben).
2. In der Symcon-Konsole: Kern-Instanzen → Modules → Hinzufügen → Repository-Adresse eintragen.
3. Instanzen anlegen, Variablen zuordnen und in der Kachel-Visualisierung hinzufügen.

## KNX-Gruppenadressen direkt eintragen

In der **KlimaKachel** steht neben jeder Variablen-Auswahl ein Feld „oder Gruppenadresse“, in der **LampenListe** gibt es pro Lampe Spalten für die Gruppenadressen (jeweils mit eigener Status-Adresse).

Beim Klick auf „Übernehmen“ legt das Modul für jede eingetragene Adresse eine passende KNX-Instanz unterhalb der Modul-Instanz an:

- Datentyp passend zum Datenpunkt (z. B. Solltemperatur DPT 9.001, Lüfterstufe DPT 5.010, Betriebsart je nach Codierung DPT 20.105 oder 5.010, Helligkeit DPT 5.001, Farbtemperatur DPT 7.600, Farbe DPT 232.600)
- Instanz und Variable bekommen den Namen „<Name in der Kachel> <Datenpunkt>“, z. B. „Wohnzimmer Fenster Solltemperatur Status“
- Status-Adressen werden nur lesend angelegt, Steuer-Adressen schreibend
- wird eine Adresse geändert, passt das Modul die bestehende Instanz an; wird sie gelöscht, entfernt es die Instanz
- unter „KNX-Gruppenadressen“ wählst du das KNX-Gateway; zur Auswahl stehen nur passende Gateways. Wurde versehentlich die Schnittstelle (I/O) oder der KNX-Konfigurator gewählt, verbindet das Modul mit dem Gateway daneben und weist im Formular darauf hin (ab 4.0.1, vorher kam die Meldung „Datenfluss ist inkompatibel“)

Format: dreistufig Haupt/Mittel/Unter, z. B. 3/1/20. Eine ausgewählte Variable hat Vorrang vor der Gruppenadresse. Bei ungültigen Adressen zeigt die Instanz einen Fehlerstatus, Details stehen im Meldungen-Fenster.

## Räume mit mehreren Klimageräten

1. Für jedes Innengerät eine **KlimaKachel**-Instanz anlegen und die KNX-Variablen zuordnen. Diese Instanzen nicht in die Visualisierung aufnehmen.
2. Eine **KlimaGruppe**-Instanz anlegen und die KlimaKachel-Instanzen des Raums in die Liste eintragen. Das erste Gerät ist das Hauptgerät.
3. Nur die KlimaGruppe-Instanz in die Visualisierung aufnehmen.

### Auswertung der Rückmeldungen

| Wert | Anzeige im Raum |
|---|---|
| Ein/Aus | an, sobald ein Gerät läuft; bei teilweisem Betrieb „2 von 3 an“ und Ring um die Ein-Aus-Taste |
| Sollwert | Wert des Hauptgeräts; weichen laufende Geräte ab, erscheint die Spanne als Hinweis |
| Ist-Temperatur | Mittelwert aller Geräte, bei mehr als 0,5 °C Abweichung mit Spanne |
| Betriebsart, Lüfter, Lamellen | nur bei Übereinstimmung aller laufenden Geräte markiert, sonst „Gemischt“ |
| Störung, Verbindung | jede Meldung mit Gerätename |
| Filter | sobald ein Gerät meldet |
| Verdichter / Temperatur erreicht | Verdichter, sobald einer läuft; „erreicht“ erst, wenn alle laufenden Geräte fertig sind |

Weichen die Geräte voneinander ab, zeigt die Kachel „≠ … · angleichen“. Ein Tipp bringt alle Geräte auf den Stand des Hauptgeräts.
Mit „Abweichungen automatisch angleichen“ übernimmt das Modul eine Bedienung an einem einzelnen Gerät (z. B. Fernbedienung) nach 15 Sekunden für alle Geräte des Raums.
Im Status-Fenster lässt sich jedes Gerät auch einzeln ein- und ausschalten.

## Anpassungsfähige Ansichten für iPhone, iPad und Browser (ab Version 3.3, korrigiert in 3.7)

Seit Version 3.7 messen die Kacheln den Platz an der sichtbaren Höhe der Kachel. Bis 3.6 zeigte die echte Visualisierung immer die größte Ansicht, wenn Symcon der Seite keine feste Höhe gab; im Test fiel das nicht auf.

Die Größe einer Kachel legst du in der Visualisierung fest. Symcon speichert sie je Anzeigeprofil (Computer, Tablet, Mobil) und je Ausrichtung (hoch/quer). Ein Modul kann sie nicht vorgeben. Die Kacheln messen den verfügbaren Platz und zeigen die umfangreichste Ansicht, die vollständig hineinpasst.

**Klima, Klima Gruppe, Klima + FBH, Fußbodenheizung**

| Ansicht | Inhalt |
|---|---|
| l | alles: Drehregler, Betriebsart, Lüfter, Lamellen bzw. Ventil, FBH-Karte |
| m | Drehregler und Betriebsart, FBH-Karte kompakt |
| s2 | kompakte Zeile (−, Soll, Ist, +) mit Betriebsart |
| s | kompakte Zeile, Status-Chips, Tasten oben |
| xs | nur Sollwert mit −/+, Ein/Aus und Warnsymbol, bei Klima + FBH zusätzlich die FBH-Zeile |
| xs0 | nur Sollwert mit −/+ und Ein/Aus (z. B. halbe Breite auf dem iPhone) |

- Der Drehregler wird kleiner, solange er mindestens 150 px groß bleibt.
- Breite, flache Kacheln (Querformat, iPad) zeigen den Regler links und die Bedienung rechts.
- Auf sehr schmalen Kacheln steht der Sollwert oben und die Tasten darunter.

**Listen (Lampen, Steckdosen, Beschattung, Fenster/Türen/Tore)**

- Dichte: voll → ohne Schieberegler → einzeilig. Es gilt die erste Dichte, die vollständig passt.
- Hohe Kacheln ab 640 px (z. B. die vergrößerte Ansicht auf dem iPhone) zeigen die volle Ansicht mit Schiebereglern auch dann, wenn gescrollt werden muss.
- Schmale Kacheln: Der Name steht oben, Status und Tasten darunter.
- Sehr kleine Kacheln mit weniger als 1,5 sichtbaren Einträgen zeigen nur die Übersicht, z. B. „1 offen“ mit „Alle auf/ab“ oder „Alle aus“. Die Einzelbedienung erreichst du über das Vergrößern-Symbol von Symcon.
- Ab 600 px Breite werden die Einträge zweispaltig angezeigt, ab 960 px dreispaltig.

**Touch-Bedienung**

- Keine Tipp-Verzögerung und kein Doppeltipp-Zoom.
- Hover-Effekte nur mit Maus, sichtbare Rückmeldung beim Antippen.
- Auf Touch-Geräten größere Tasten (40 px) und Schalter.
- Schieberegler: Tippen oder waagerechtes Ziehen auf der ganzen Leiste setzt den Wert. Senkrechtes Wischen scrollt und verändert nichts.
- Popups liegen unterhalb der Symcon-Kopfzeile. Auf kleinen Kacheln nutzen sie die volle Breite, die Schaltflächen bleiben sichtbar, und Tippen daneben schließt das Popup.

**Empfohlene Größen**

| Gerät | Kachel |
|---|---|
| iPhone | halbe Breite für die Grundbedienung, volle Breite und etwa quadratisch für Klima + FBH oder Listen |
| iPad | etwa 380 × 380 px für die kompakte Ansicht, ab etwa 380 × 600 px oder breit (z. B. 580 × 380 px) für die volle Bedienung |
