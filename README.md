# Energieverteilung

Energiefluss vom Netzanschluss über das Gebäude zu den Transformatoren, Außentemperatur und
Strompreis vom Spotmarkt als **eine durchgängige Kachel** in der Kachel-Visualisierung.
Design wie die übrigen Kachel-Module (SystemDashboard, Maschinenmonitor, KompressorMonitor):
Poppins, RGB 84/87/90 auf RGB 240/240/240, weiße Karten und die Statusfarben Grün, Gelb und Rot.

![Dashboard](Vorschau_Dashboard.png)

## 1. Voraussetzungen

- Symcon **ab 7.1** (HTML-SDK der Kachel-Visualisierung)
- Kachel-Visualisierung. Das klassische WebFront zeigt die Kachel nicht.
- Archive Control für die Verläufe im Popup und die Tageswerte
- Symcon-Modul **Strompreis** (EPEX Spot, aWATTar oder Tibber) für den Strompreis
- Schrift Poppins unter `webfront/user/fonts/`:
  `Poppins-Regular`, `Poppins-SemiBold`, `Poppins-Bold` als `.woff2`, `.woff` oder `.ttf`.
  Alternativ im Formular „Poppins von Google Fonts“ oder „Arial“ wählen.

## 2. Installation

1. Ordner `SymconEnergieverteilung` in das Modulverzeichnis von Symcon kopieren
   (z. B. `/var/lib/symcon/modules/`) oder als Git-Repository über **Module Control** hinzufügen.
2. Instanz **Energieverteilung** anlegen.
3. Im Formular die Variablen zuweisen und **Übernehmen**.
4. In der Kachel-Visualisierung eine Kachel hinzufügen, die Instanz auswählen und die Kachel groß ziehen.

### Kopfzeile in der Kachel-Visualisierung

Die Kachel-Visualisierung zeigt über jeder Modul-Kachel den Kachelnamen (oben links) und das
Öffnen-Symbol ↗ (oben rechts). Damit nichts überlappt, lässt die Kachel oben einen Streifen frei
(Standard 46 px) und zeigt keinen eigenen Titel. Beides lässt sich im Formular unter **Anzeige**
ändern: „Abstand oben“ (0 = kein Streifen) und „Eigenen Titel zeigen“.

## 3. Aufbau

| Bereich | Inhalt |
|---|---|
| Kopfzeile | Netz, Anzahl Trafos, Summe der Trafo-Leistung, Differenz Netz − Trafos, Stand, Pills: Live, Bezug oder Einspeisung, Lastspitze (ab Warnschwelle), Überlast und über 80 %, aktueller Strompreis |
| Energiefluss | Netz, Gebäude bzw. Logo in der Mitte, Trafos. Punkte laufen in Flussrichtung, schneller bei höherer Leistung, grün bei Einspeisung. Der Ring um ein Symbol zeigt die Auslastung |
| Außentemperatur | aktueller Wert, Minimum und Maximum von heute |
| Lastspitze 15 min | Hochrechnung zum Ende der laufenden Viertelstunde mit Balken zum Grenzwert, verbleibende Zeit, bisheriger Mittelwert, höchste Viertelstunde heute, letzte Viertelstunde, Spitze Monat und Jahr mit Zeitpunkt |
| Strompreis | Balken je Marktintervall, aktueller Zeitraum blau markiert, gestrichelt der Durchschnitt, oben Aktuell, Min, Ø und Max |

Farben der Auslastung: unter 80 % grün, unter 100 % gelb, ab 100 % rot.
Ohne eingetragene Nennleistung entfällt der Auslastungsbalken in der Kachel.

## 4. Bedienung

| Klick auf | Popup |
|---|---|
| Netz-Kachel | Bezug/Einspeisung, Scheinleistung, cos φ, Auslastung, Bezug und Einspeisung heute, Zählerstände. Verläufe: Wirkleistung, Scheinleistung, Bezug, Einspeisung |
| Trafo-Kachel | Wirkleistung, Scheinleistung, cos φ, Auslastung, Wirkarbeit heute, Zählerstand. Verläufe: Wirkleistung, Scheinleistung, Wirkarbeit |
| Außentemperatur | aktuell, Minimum und Maximum heute, Temperaturverlauf |
| Lastspitze 15 min | Hochrechnung, bisheriger Mittelwert, Spitzen von heute, Monat und Jahr, Grenzwert. Diagramm: Tag = jede Viertelstunde, Woche/Monat = höchste Viertelstunde je Tag; blau unter, gelb ab Warnschwelle, rot ab Grenzwert, gestrichelt Grenzwert und Jahresspitze |

- Knöpfe **Tag / Woche / Monat**, mit ‹ und › in frühere Zeiträume blättern.
- Leistung und Temperatur: Linie = Durchschnitt, helle Fläche = Min bis Max im Zeitabschnitt
  (Tag = 5-Minuten-Werte, Woche/Monat = Stundenwerte).
- Wirkarbeit: Balken je Stunde (Tag) bzw. je Tag (Woche/Monat), dazu Summe, Ø und Max.
- Maus über einem Diagramm (auf dem Handy: antippen) zeigt den Zeitpunkt in allen Diagrammen und alle Werte dazu.
- Schließen mit ×, Klick neben das Popup oder Escape.

## 5. Konfiguration

| Bereich | Einstellung |
|---|---|
| Netzanschluss | Bezeichnung, Wirkleistung, Scheinleistung, Wirkarbeit Bezug, optional Wirkarbeit Einspeisung, Einheiten (Automatisch, W/kW/MW, Wh/kWh/MWh), Anschlussleistung, Vorzeichen invertieren |
| Transformatoren | Liste mit Name, Wirkleistung, Scheinleistung, Wirkarbeit, Einheiten und Nennleistung (kVA). Die Reihenfolge legt die Position fest: nach dem Netz zuerst die obere Reihe von links nach rechts, dann die untere |
| Lastspitze (15 min) | Berechnung aus Netz-Wirkleistung oder Zählerstand Bezug, Grenzwert (0 = bisherige Jahresspitze), Warnschwelle in % |
| Außentemperatur | Temperatur-Variable |
| Strompreis | Variablen „Marktdaten“ und optional „Aktueller Preis“ der Strompreis-Instanz, Einheit der Marktdaten, vergangene und zukünftige Stunden |
| Anzeige | Titel, eigener Titel ja/nein, Abstand oben, Schrift, Titel der Karten, Logo (Medienobjekt vom Typ Bild), Schwelle „kein Fluss“, Intervall der Tageswerte |

### Einheiten

Standard ist **„Automatisch“**: Das Modul liest die Einheit aus dem Profil bzw. der Darstellung jeder Variable
(W, kW, MW, VA, kVA, Wh, kWh, MWh …) und rechnet intern in kW, kVA und kWh.
Passt eine fest eingestellte Einheit nicht zum Profil der Variable, erscheint oben im Formular der Bereich
**„Einheiten prüfen“** mit einem Hinweis je Variable.

Wurden durch eine falsche Einheit bereits Viertelstundenwerte aufgezeichnet, lassen sich diese mit dem Knopf
**„Aufzeichnung Lastspitze löschen“** unten im Formular entfernen (Monats- und Jahresspitze werden mit zurückgesetzt).

### iPhone und schmale Kacheln

Unter 600 px Breite wechselt die Kachel automatisch in eine Handy-Ansicht: alle Karten untereinander, kleinere Schrift,
der Energiefluss senkrecht (Netz → Gebäude → Trafos zweispaltig an einer Sammelschiene), das Popup als Vollbild
mit zweispaltigen Kennzahlen. Werte im Diagramm per Finger antippen bzw. darüberziehen.

## 6. Viertelstunden-Lastspitze

Das Modul integriert die Netz-Wirkleistung (nur Bezug, Einspeisung zählt als 0) sekundengenau und schließt
jede Viertelstunde um :00, :15, :30 und :45 ab. Alternativ wird die Differenz des Bezugszählers verwendet.
Intervalle, die nicht zu mindestens 90 % erfasst wurden (z. B. nach einem Neustart), werden nicht aufgezeichnet.

Angelegte Variablen:

| Variable | Bedeutung |
|---|---|
| Viertelstunde (Mittelwert, letzte) | mittlerer Bezug der zuletzt abgeschlossenen Viertelstunde in kW. **Wird automatisch im Archiv aufgezeichnet** (Lastgang), der Wert steht kurz nach Intervallende |
| Viertelstunde Hochrechnung | erwarteter Mittelwert am Ende der laufenden Viertelstunde (alle 10 s aktualisiert) |
| Lastspitze droht | wahr, sobald die Hochrechnung die Warnschwelle erreicht – geeignet als Auslöser für Lastabwurf |
| Lastspitze Monat / Jahr | höchste Viertelstunde im laufenden Monat bzw. Jahr |
| … Zeitpunkt | Beginn der jeweiligen Viertelstunde |

Monats- und Jahresspitze werden bei jedem Übernehmen aus dem Archiv neu bestimmt und mit Monats- bzw. Jahreswechsel zurückgesetzt.

## 7. Ohne Netzmessung

Netzwerte, denen im Formular keine Variable zugewiesen ist (oder deren Variable nicht mehr existiert), bildet das Modul
automatisch aus der Summe der Trafos – jeder Wert für sich:

| Netzwert | Ersatz |
|---|---|
| Wirkleistung | Summe der Trafo-Wirkleistungen |
| Scheinleistung | Summe der Trafo-Scheinleistungen (arithmetisch – etwas höher als die tatsächliche Scheinleistung am Netz, wenn die cos φ der Trafos verschieden sind) |
| Wirkarbeit Bezug | Summe der Trafo-Zähler, auch für „Bezug heute“ |
| Wirkarbeit Einspeisung | kein Ersatz |

Die Summe gilt auch für die Viertelstunden-Lastspitze und die Verläufe im Popup (zu jedem Zeitpunkt, an dem alle Trafos Archivwerte haben).
Berechnete Werte sind in Kopfzeile, Netz-Kachel und Popup mit „Σ Trafos“ gekennzeichnet; die Differenz Netz − Trafos entfällt dann.
Verluste der Trafos und Verbraucher, die nicht über die Trafos laufen, sind in der Summe nicht enthalten.

## 8. Hinweise

- Wirkarbeit-Zähler am besten mit **Aggregationstyp „Zähler“** loggen. Bei „Standard“ rechnet das Modul
  näherungsweise mit Max − Min je Zeitabschnitt bzw. mit dem letzten Wert vor Mitternacht.
- Werte kommen ereignisgesteuert. Mehrere Änderungen innerhalb einer Sekunde werden zu einem Update
  zusammengefasst, die Marktdaten werden nur bei Änderung übertragen.
- Tageswerte (Wirkarbeit heute, Temperatur Min/Max) werden zyklisch aus dem Archiv gelesen (Standard 60 s).
- Verläufe werden beim Öffnen des Popups angefordert. Das Modul gibt nur konfigurierte Variablen heraus.
- Alle Zeiten werden in der Zeitzone des Symcon-Servers angezeigt.
- Keine externen Bibliotheken. Ohne Internet funktioniert alles außer der Schrift-Option „Google Fonts“.
