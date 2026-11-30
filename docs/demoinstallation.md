# Demoinstallation

COOL-Grades kann bei der Installation wahlweise als Produktivinstallation oder als Demoinstallation angelegt werden.

Die Demoinstallation ist ausschließlich für Vorführungen, Tests und öffentliche Demo-Umgebungen gedacht. Sie darf nicht für echte Schüler:innendaten verwendet werden.

## Installation

1. `install.php` öffnen.
2. Im Assistenten Serverprüfung und Datenbankdaten ausfüllen.
3. Als Installationsart `Demoinstallation` auswählen.
4. Demoschuljahr im Format `2025/26` eintragen.
5. Installation ausführen.

Die Demo legt automatisch an:

- Schule: `Demoschule HLW`
- Klassen: `2HLW` (21 Schüler:innen) und `3HLW` (24 Schüler:innen), jeweils mit eigenen Schüler:innen
- Fächer: `BW` (Betriebswirtschaft), `RWCO` (Rechnungswesen und Controlling), `APM` (Angewandtes Projektmanagement)
- Lehrfächerverteilung: 2HLW mit BW, RWCO und APM; 3HLW mit BW und RWCO
- Admin: `demoadmin`
- Lehrkraft: `demolehrer`
- Passwort: `DemoZugang47!`

Für die Demo-Konten werden folgende Konto-Voreinstellungen gesetzt: Vereinfachte Eingabe aus, Schnellerfassung als Stundenplan, Quick-Pick mit 7 Vorschlägen, rückwirkende Erfassung 14 Tage, kompakte Eingabefenster, kontrastreiche Hervorhebungen, helles Theme, Hauptnavigation nur mit Symbolen, Sitzpläne mit dem Sitzplan-Editor und eingeblendete Gesetzeshinweise.

Die Daten umfassen ein ganzes Schuljahr:

- Stundenplan im WebUntis-Schema: wöchentliche Stunden mit Uhrzeit, UE (inkl. Doppelstunden), Raum und Stundenthema, ohne Ferien und schulfreie Tage (Niederösterreich, vereinfacht), dazu das UE-Raster der Demoschule und Beispiel-Zuordnungen von WebUntis-Kürzeln
- Picklisten als Vorgabe der Administration (Anlass, Eindruck, Leistungsart, Sozialform, Unterrichtsphase, Hausübung-Status, Beobachtungsbereich) plus einige Erweiterungen der Demo-Lehrkraft (z. B. „Buchungsübung am Beleg“ nur in RWCO, „Projektarbeit im Team“ nur in APM, „COOL-Arbeitsauftrag (selbstständig)“ für alle Fächer)
- Mitarbeitseinträge mit Anlass, Eindruck, Sozialform, Unterrichtsphase, Hausübung-Status (bei Hausübungskontrollen), Kriterien, Leistungsart und Beobachtungsbereich, mit unterschiedlichen Leistungsprofilen und Verläufen je Schüler:in
- besondere schriftliche Leistungsfeststellungen (Schularbeiten, Tests, schriftliche Wiederholungen, Arbeitsaufträge) und besondere mündliche Leistungsfeststellungen (mündliche Prüfungen und mündliche Übungen)
- Sitzpläne für jede Klasse und jedes Fach (Reihen, EDV-Raum, Lerninseln, U-Form, Schularbeits-Sitzordnung)
- Schüler:innengruppen (Projektteams in APM, Förderkurs in RWCO) und Kompetenz-Beobachtungen

Abschlussbeurteilungen (Schulnachricht und Jahresbeurteilung) werden bewusst nicht angelegt: Das Demoschuljahr ist noch offen, damit Lehrkräfte den Abschluss selbst aus den vorhandenen Daten ausprobieren können.

## Demo zurücksetzen

Eine aktive Demoinstallation kann im Adminbereich unter `Einstellungen` zurückgesetzt werden.

Für eine öffentliche Demo kann zusätzlich ein Cronjob eingerichtet werden:

```bash
0 3 * * * php /path/to/cool-grades/tools/reset_demo_installation.php
```

Optional kann ein anderes Demoschuljahr übergeben werden:

```bash
php /path/to/cool-grades/tools/reset_demo_installation.php --year=2026/27
```

Der Reset löscht Demo-Daten und erzeugt denselben Demo-Ausgangszustand neu. Er läuft nur, wenn die Installation als Demo markiert ist.

In der Demoinstallation werden die Musterdaten ausschließlich für die `Demoschule HLW` angelegt. Globale Schuljahres-Fallbacks aus der allgemeinen Erstinitialisierung werden beim Demo-Seed entfernt, damit Menüs und Auswertungen nicht versehentlich auf `global / alle Schulen` zeigen.

## Demo entfernen

Im Adminbereich unter `Einstellungen` kann eine aktive Demoinstallation gelöscht werden. Dabei muss zuerst ein neues echtes Administrationskonto angelegt werden. Danach werden Demo-Schule, Demo-Benutzer und Demodaten entfernt und die Installation wird auf Produktivbetrieb umgestellt.
