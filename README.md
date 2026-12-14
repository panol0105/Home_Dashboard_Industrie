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

Die Einheit im Formular beschreibt den **Rohwert** der Variable (Wert im Archiv bzw. `GetValue`), nicht die Anzeige
der Variablendarstellung – diese kann den Rohwert umgerechnet zeigen (z. B. Rohwert in W, Anzeige in kW).
Profil und Darstellung werden deshalb nicht ausgewertet. Standard für neue Einträge: W / VA bzw. Wh.
Ist einer zugewiesenen Variable keine Einheit zugeordnet, erscheint oben im Formular **„Einheiten prüfen“**.

Wurden durch eine falsche Einheit bereits Viertelstundenwerte aufgezeichnet, lassen sich diese mit dem Knopf
**„Aufzeichnung Lastspitze löschen“** unten im Formular entfernen (Monats- und Jahresspitze werden mit zurückgesetzt).

### iPhone und schmale Kacheln

Unter 600 px Breite wechselt die Kachel automatisch in eine Handy-Ansicht: alle Karten untereinander, kleinere Schrift,
der Energiefluss senkrecht (Netz → Gebäude → Trafos zweispaltig an einer Sammelschiene), das Popup als Vollbild
mit zweispaltigen Kennzahlen. Werte im Diagramm per Finger antippen bzw. darüberziehen.

### Gesamtwerte

Die Summe aller Trafos wird in eigene Variablen geschrieben und im Archiv aufgezeichnet
(Standard alle 10 s, einstellbar unter **„Gesamtwerte (Summe der Trafos)“**, 0 = aus):

| Variable | Archiv |
|---|---|
| Gesamt Wirkleistung (kW) | Standard |
| Gesamt Scheinleistung (kVA) | Standard |
| Gesamt Wirkarbeit (kWh) | Zähler |

Geschrieben wird nur, wenn alle Trafos einen Wert liefern (sonst würde der Gesamtzähler kurz absinken).
Ein Klick auf die **mittlere Kachel** im Energiefluss (Logo bzw. Gebäude mit „Gesamt …“) öffnet Kennzahlen und
Verläufe der Gesamtwerte. Zeiträume vor Beginn der Aufzeichnung werden aus den Archiven der Trafos summiert
und im Diagrammkopf mit „aufgezeichnet seit …“ kenntlich gemacht.

### Abrechnung des Stromanbieters

Monatswerte laut Abrechnung (Stromverbrauch kWh, Leistung Höchstwert kW) werden im Formular unter
**„Abrechnung (Stromanbieter)“** gepflegt – eine Zeile je Monat. Mitgeliefert sind die Werte 2020–2025
(`abrechnung_2020-2025.csv`) und Januar bis November 2026. In eine bestehende Instanz übernimmt der Knopf
**„Mitgelieferte Abrechnungswerte 2020–2025 übernehmen“** die fehlenden Monate (vorhandene bleiben unverändert).
Weitere Werte lassen sich per Skript importieren: `EFV_ImportBilling($id, "2027;1;1.234.567;2.100,5\n…", true);`
(je Zeile Jahr;Monat;Verbrauch;Höchstwert, Trennzeichen ; oder Tab; letzter Parameter: vorhandene Monate überschreiben).

**Art des Höchstwerts:** „Automatisch je Jahr“ (Standard) erkennt, ob ein Jahr den laufenden Jahreshöchstwert
(Werte sinken nie, z. B. 2026) oder Monatshöchstwerte enthält (z. B. 2020–2025). Monate mit neuer Jahresspitze bzw.
der höchste Monat werden rot markiert (▲).

**Monatswerte in der Kachel:**

- Gesamt (mittlere Kachel) → **Jahr**: Monatsverbrauch laut Abrechnung neben der eigenen Messung, mit Tabelle; ‹ › durch alle Jahre
- Lastspitze 15 min → **Jahr**: Höchstwert je Monat laut Abrechnung (Monatswerte als Linie, laufender Höchstwert als Stufe)
- Lastspitze 15 min → **Tag/Woche/Monat**: Linie „Monatshöchstwert … (Abrechnung)“ für den angezeigten Monat;
  die Referenzlinien richten sich nach dem angezeigten Zeitraum
- Karte „Lastspitze 15 min“: „Spitze Monat“ berücksichtigt einen eingetragenen Monatshöchstwert des laufenden Monats

**Eintragen direkt in der Kachel:** Im Popup „Abrechnung“ gibt es über der Tabelle den Bereich zum Eintragen:
Monat wählen (vorgeschlagen wird der erste Monat ohne Wert), Stromverbrauch und Leistung Höchstwert eingeben
(wie auf der Rechnung, z. B. `1.305.370` bzw. `2.404,8`) und **Speichern** (oder Enter). Ein Klick auf eine Tabellenzeile
übernimmt deren Werte zum Ändern; **Löschen** entfernt den Monat (zweiter Klick bestätigt). Gespeichert wird in dieselbe
Liste wie im Formular. Beim laufenden Jahreshöchstwert wird ein Wert unter dem der Vormonate abgelehnt.
Das Bearbeiten in der Kachel lässt sich im Formular abschalten („Monatswerte in der Kachel eintragen und ändern erlauben“).

Der Knopf **„Abrechnung ⤢“** in der Kopfzeile öffnet je Jahr (‹ › zum Blättern):

- Kennzahlen: Jahresverbrauch, Ø je Monat, Hochrechnung Jahr, Höchstwert (mit Monat), Abweichung der eigenen Messung, eigene Jahresspitze
- Monatsbalken Verbrauch: Abrechnung neben eigener Messung (Zähler am Netzanschluss bzw. Summe der Trafo-Zähler); Monate,
  die nicht vollständig im Archiv liegen, werden hell dargestellt und nicht verglichen
- Höchstwert als Stufenlinie mit neuen Jahresspitzen (rot), eigene Monatsspitzen aus der Viertelstunden-Aufzeichnung (blau), ggf. Grenzwert
- Tabelle aller Monate mit Abweichungen und Jahressumme

Im Bereich **Lastspitze 15 min** sind die abgerechneten Spitzen ebenfalls eingebunden:

- Karte: „Spitze Jahr“ zeigt den höheren Wert aus eigener Aufzeichnung und Abrechnung (z. B. „2.404,8 kW · Abrechnung · Jun“)
- Popup: Kennzahl „Jahreshöchstwert Abrechnung“ mit Monat; in Tag/Woche/Monat als gestrichelte Linie
- Popup, Knopf **„Jahr“**: Höchstwert je Monat laut Abrechnung (Stufenlinie, neue Jahresspitzen rot) und höchste eigene
  Viertelstunde je Monat (blau) mit Tabelle; ‹ › blättert durch die Jahre

Ohne Grenzwert verwendet die Lastspitzen-Warnung als Referenz den höchsten dieser Werte: eigene Jahresspitze,
abgerechneter Jahreshöchstwert des laufenden Jahres und Spitze des Vorjahres (Abrechnung bzw. eigene Aufzeichnung).
Dadurch meldet die Warnung nach dem Jahreswechsel nicht jede Viertelstunde als drohende Spitze.
Hinweis: Wird ohne Netzmessung mit der Summe der Trafo-Zähler verglichen, fehlen dort die Trafoverluste –
die eigene Messung liegt dann systematisch etwas unter der Abrechnung.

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

## 8. Dauerbetrieb

Das Modul läuft ohne Eingriff unbegrenzt weiter:

- Viertelstunden, Monats- und Jahresspitzen werden zu jedem Monats- bzw. Jahreswechsel automatisch neu begonnen;
  die alte Jahresspitze bleibt als Vorjahresspitze erhalten (auch über Neustarts).
- Nach einem Neustart von Symcon werden Timer und Spitzen automatisch aus dem Archiv wiederhergestellt.
- Abrechnung: für jedes neue Jahr einfach die Monatswerte eintragen; nach Dezember wechselt die Eingabe ins neue Jahr.
- Speicherbedarf: Die Viertelstunden ergeben ca. 35.000 Werte pro Jahr. Die Gesamtwerte werden standardmäßig alle 10 s
  geschrieben (nur bei Änderung) – bei sehr großem Archiv das Intervall unter „Gesamtwerte“ z. B. auf 60 s erhöhen.

## 9. Hinweise

- Wirkarbeit-Zähler am besten mit **Aggregationstyp „Zähler“** loggen. Bei „Standard“ rechnet das Modul
  näherungsweise mit Max − Min je Zeitabschnitt bzw. mit dem letzten Wert vor Mitternacht.
- **Aktualisierung:** ereignisgesteuert. Nach mehr als 1 s Ruhe wird eine Änderung sofort gesendet, bei schnell
  wechselnden Werten höchstens einmal pro Sekunde gebündelt. Aktualisierungen ohne Wertänderung werden ignoriert.
- **Nur geänderte Werte:** Nach der Erstanzeige (vollständiger Zustand, ca. 5 KB) gehen nur noch die geänderten
  Werte an die Kachel (typisch 80–100 Byte). Marktdaten werden nur bei neuem Inhalt übertragen und serverseitig
  erst dann neu eingelesen. Erkannte Einheiten werden zwischengespeichert (alle 60 s erneuert).
- **Kein Flackern:** Karten, Kacheln und Kennzahlen werden einmal aufgebaut; danach ändert die Kachel nur die
  Textstellen, Balkenbreiten und Farben, die sich wirklich geändert haben. Das Strompreis-Diagramm wird nur bei
  neuen Marktdaten, einer Größenänderung oder beim Wechsel des Preisintervalls neu gezeichnet – ein geöffneter
  Tooltip bleibt dabei stehen.
- **Sekundengenaue Lastspitze:** Die Kachel rechnet Hochrechnung, bisherigen Mittelwert und Restzeit jede Sekunde
  selbst weiter (aus dem vom Server gemeldeten Bezug und der aktuellen Leistung); die Uhr wird mit der Serverzeit
  auf Millisekunden abgeglichen.
- Leistungen ab 1 MW werden mit drei Nachkommastellen angezeigt (1 kW Auflösung).
- Tageswerte (Wirkarbeit heute, Temperatur Min/Max) werden zyklisch aus dem Archiv gelesen (Standard 60 s).
- Verläufe werden beim Öffnen des Popups angefordert. Das Modul gibt nur konfigurierte Variablen heraus.
- Alle Zeiten werden in der Zeitzone des Symcon-Servers angezeigt.
- Keine externen Bibliotheken. Ohne Internet funktioniert alles außer der Schrift-Option „Google Fonts“.
