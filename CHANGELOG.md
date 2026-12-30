# Changelog

Alle wesentlichen Änderungen an COOL-Grades werden in dieser Datei dokumentiert.

Das Format orientiert sich an "Keep a Changelog". Die Versionsnummern folgen der App-Version in `version.json`.

## [Unreleased]

### Geplant

- Lernentwicklungs- und Reflexionsansicht (#10), aufbauend auf #4 (Lernziele und Lernstand-Stufen liegen bereits vor)
- Beteiligung der Schüler:innen (#8): Konzept für Zugang, Datenschutz, Selbst- und Peer-Feedback (Felder für Urheber und Sichtbarkeit sind vorbereitet)
- weitere Fehlerkorrekturen, Sicherheits- und Dokumentationspflege nach Bedarf

## [1.83.0] - 2026-12-30

### Hinzugefügt

- Mitarbeitsbild in der Auswertung (`lib/participation_profile.php` neu, `lib/report_evaluation.php`, `reports.php`, `assets/app.css`, `assets/dark.css`): Bisher floss von den Feldern eines Mitarbeitseintrags nur der Eindruck in den MA-Vorschlag ein; Beobachtungsbereich, Kriterien, Leistungsart, Anlass, Unterrichtsphase, Sozialform und Hausübung tauchten nur als „Schwerpunkte“ oder LBV-Zählung auf. Jetzt beschreiben sie den Vorschlag in einem eigenen Block „Mitarbeitsbild“ (Detailansicht und aufgeklappte Schüler:innen-Karte), ohne die Zahl zu verändern – sonst würden ausführlich dokumentierte Einträge anders gerechnet als knappe, ein Eindruck doppelt zählen und Situationen (Sozialform, Anlass) statt Leistungen bewertet. Der Block hat drei Teile:
  1. **Wo ist die Mitarbeit stark?** Durchschnittlicher Eindruck (−2 … +2) je Beobachtungsbereich und für die häufigsten Kriterien als Balken um die Mitte, mit Anzahl und positiv/neutral/negativ. Nicht beobachtete Bereiche werden als solche angezeigt.
  2. **Passt der Vorschlag?** Hinweise statt Automatik: Bei Vorschlag 1 oder 2 ohne positiven Eintrag in „Anwenden / Transfer“ oder „Gestalten / Eigene Lösung“ ein Verweis auf die Notendefinitionen der LBV § 14 (Eigenständigkeit, Anwendung auf neuartige Aufgaben); bei guter Gesamttendenz ein schwacher Bereich; bei 3–5 erkennbare Stärken; kritische Eindrücke, die sich auf einen Anlass oder eine Phase häufen; positive Eindrücke fast nur aus Gruppen-/Partnerarbeit; fehlende Beobachtungsbereiche.
  3. **Wie breit ist die Grundlage?** Abdeckung von Beobachtungsbereichen, Leistungsarten, Anlässen, Unterrichtsphasen und LBV § 4 a–e, zusammengefasst als „schmal / ausreichend / breit“. Nicht erfasste Details zählen nicht als Lücke, sondern werden als „nicht erfasst“ ausgewiesen. Dazu bis zu vier konkrete Hinweise für die nächsten Stunden (z. B. „Noch nicht beobachtet: …“, „Kein Beleg zu § 4 b“). Die Einschätzung steht auch in der Übersicht beim MA-Vorschlag und in der Druckansicht.

### Geändert

- Quick-Pick als Farbskala statt Liste „Länger nicht dran“ (`teacher/participation_new.php`, `account.php`, `assets/app.css`): Der Quick-Pick zeigte bisher nur in der Listenansicht eine begrenzte Zahl von Namen (Einstellung „Anzahl angezeigter Schüler:innen“); im Sitzplan fehlte er ganz. Jetzt wird jede Person in Liste, Raster- und freiem Sitzplan dezent eingefärbt – stufenlos von Rot (selten dran) über Gelb bis Grün (oft dran), ähnlich einer bedingten Formatierung in Excel. Maßstab ist die Zahl der Einträge in dieser Klasse und diesem Fach im Verhältnis zum Klassendurchschnitt (≤ 40 % rot, ≈ 75 % gelb, ≥ 110 % grün); liegt der letzte Eintrag mehr als 4 Wochen zurück, rückt die Farbe Richtung Gelb/Rot. Eine kleine Legende mit Farbverlauf und aufklappbarer Erklärung steht über der Auswahl; die genaue Zahl und das letzte Datum stehen im Tooltip. Ausgewählte Personen behalten die Auswahlfarbe. Weil die Anzahl damit keine Rolle mehr spielt, gibt es in den Einstellungen beim Quick-Pick nur noch „Anzeigen“ und „Ausblenden“ (die Spalte `pref_participation_quick_pick_limit` bleibt bestehen, wird aber nicht mehr verwendet).
- „In dieser Stunde schon erfasst“ als Häkchen-Symbol (`teacher/participation_new.php`, `assets/app.css`): Bisher waren bereits Erfasste grün hinterlegt – das würde mit der neuen Farbskala verwechselt. Sie tragen jetzt ein grünes Häkchen in der Ecke (Liste, Raster- und freier Sitzplan), das auch bei ausgewählten Personen sichtbar bleibt; die Hinweiszeile lautet „✓ = in dieser Stunde schon erfasst.“ Ist der Quick-Pick ausgeblendet, bleibt zusätzlich die bisherige grüne Hinterlegung.

- Erfassungsfenster: Auswahl sammeln, dann erfassen (`assets/entry_ui.js`, `lib/entry_ui.php`, `teacher/participation_new.php`, `teacher/learning_feedback.php`, `teacher/competence_quick.php`, `assets/app.css`, `assets/dark.css`): Meist bekommen mehrere Schüler:innen denselben Eintrag, bisher musste dafür erst „Mehrere“ eingeschaltet werden. Jetzt nimmt jeder Tipp auf einen Platz bzw. Namen die Person dazu oder wieder heraus; der Knopf „Mehrere“ entfällt. Unten erscheint eine Leiste mit Anzahl, Namen (bis drei), „×“ zum Leeren und „Für N erfassen“, die das Eingabefenster öffnet. Ein Doppelklick auf einen Platz erfasst sofort nur diese Person. Gilt in allen drei Fenstern (Mitarbeit, Lernrückmeldung, Kompetenz).
- Erfassungsfenster am Desktop wie am Smartphone (`assets/entry_ui.js`, `assets/app.css`, `assets/dark.css`): Die Eingabe stand bisher als schmale Spalte (rund 400 px) rechts neben dem Sitzplan. Jetzt nimmt „Wer?“ die volle Breite ein, und das Eingabefenster schiebt sich wie am Smartphone über den Sitzplan – am Desktop mittig von unten nach oben, bis zu 820 px breit, mit etwas Abstand oben, links und rechts, sodass der abgedunkelte Sitzplan sichtbar bleibt. (Eine erste Fassung klebte als Schublade am rechten Rand; das wirkte unruhig.) Schließen mit „×“, Escape oder Klick daneben; die Auswahl bleibt dabei erhalten. Die Tastaturbedienung bleibt im geöffneten Fenster (Fokus), bei reduzierter Bewegung ohne Animation.
- Mitarbeit erfassen, Reihenfolge (`teacher/participation_new.php`): Vorlage – Stunde – Eindruck – Anlass – Details – Beobachtungsbereich – Kurze Beobachtung. „Datum und Stunde“ steht nicht mehr in den Details, sondern als eigenes Feld zwischen Vorlage und Eindruck: bei einer Stunde aus Stundenplan/WebUntis kompakt mit Wochentag, Datum, UE, Uhrzeit und Raum; sonst Datum, Auswahl der Stunde und „Neue Stunde anlegen“.
- Mitarbeit erfassen, Stundeninhalt (`teacher/participation_new.php`): Unter der Stunde lässt sich der Stundeninhalt (Thema) direkt eintragen oder ändern – mit eigenem „Speichern“ (ohne Eintrag, ohne Neuladen) oder automatisch zusammen mit dem nächsten Eintrag. Neu ist dafür die Aktion `save_lesson_topic` (nur Stunden der gewählten Klasse und des Fachs, mit CSRF-Prüfung).
- Mitarbeit erfassen, Details (`teacher/participation_new.php`, `assets/app.css`): Die Details (Leistungsart, Unterricht, Kriterien) stehen direkt unter „Anlass“, sind als „optional“ gekennzeichnet und öffnen sich, sobald ein Anlass gewählt ist – ohne dass das Fenster dabei wegscrollt. Wer sie selbst zuklappt, bekommt sie nicht erneut geöffnet. „Als Vorlage speichern“ ist darin hinter einem eigenen Aufklapper zusammengefasst.
- Beobachtungsbereich (`assets/app.css`): Gewählte Bereiche sind jetzt wie bei „Anlass“ dunkel hinterlegt; in der kontrastreichen Darstellung war die Auswahl bisher kaum zu erkennen.

### Behoben

- Erfassungsfenster, Gestaltung (`assets/app.css`, `assets/dark.css`): Der farbige Kopf „Mitarbeit · zählt für die Note“ hatte oben keine runden Ecken. „Zählt für die Note“ war in der kontrastreichen Darstellung dunkel auf Grün geschrieben. Im freien Sitzplan waren bereits Erfasste orange statt grün markiert (passte nicht zum Hinweis „Grün = …“), ausgewählte Plätze heben sich jetzt deutlich in der Schulfarbe ab. In der Listenansicht wirkten bereits Erfasste ausgegraut wie deaktiviert; sie sind jetzt zart grün. Am Smartphone überdeckte in der kontrastreichen Darstellung die Farbleiste von „Wer?“ den Rand des Inhalts.
- Stundenzeile im Feld „Stunde“ zusammengedrückt (`assets/app.css`): Bei Stunden ohne Einträge erbte der Knopf „Stunde löschen“ die allgemeine Knopfbreite und nahm der Zeile „Do, 07.01.2027 · UE 7 · 13:00–13:50 · H“ fast den ganzen Platz, sodass jedes Wort in einer eigenen Zeile stand. Der Knopf ist jetzt nur so breit wie sein Text und steht rechts; reicht der Platz nicht, rutscht er in die nächste Zeile.

## [1.82.0] - 2026-11-30

### Hinzugefügt

- Lernrückmeldung erfassen (`teacher/learning_feedback.php`, `lib/learning_feedback.php`, GitHub-Issue #4, Schritt 2): Neues, von der Mitarbeitserfassung getrenntes Fenster für formative Rückmeldungen nach dem Muster der Kompetenz-Beobachtung. Klasse/Fach wählen, Schüler:in im Sitzplan (Raster oder Sitzplan-Editor) oder in der Liste antippen, kurz erfassen, speichern – ohne Neuladen der Seite. Felder: Lernziel (Pflicht), Lernstand als vier Stufen ohne Notencharakter („noch nicht“, „teilweise“, „weitgehend“, „sicher erreicht“), nächster Lernschritt sowie eingeklappt Erfolgskriterium, beobachteter Lernstand und Kommentar; neben dem Lernziel muss zumindest der Lernstand oder ein Text ausgefüllt sein. Damit die Erfassung im Unterricht schnell geht, schlägt die Maske die zuletzt verwendeten Lernziele je Klasse/Fach als Chips vor und wählt bei einer Person deren zuletzt bearbeitetes Lernziel vor; das zuletzt verwendete Erfolgskriterium wird je Lernziel vorgeschlagen. Der Schnellweg ist damit: Person antippen, Lernstand antippen, speichern. „Mehrere wählen“ erfasst dieselbe Rückmeldung für eine ganze Gruppe; unter „Zuletzt“ lassen sich die letzten Rückmeldungen einer Person bearbeiten oder löschen, nicht mehr benötigte Lernziele werden über „Liste bearbeiten“ aus den Vorschlägen genommen (die Rückmeldungen bleiben erhalten). Auf dem Smartphone öffnet sich die Erfassung als Fenster vom unteren Rand mit großen Schaltflächen, die Eingabefelder verwenden 16 px, damit iOS nicht hineinzoomt. Hintergrund: Lernfortschritte sollen dokumentiert werden können, ohne dass daraus eine Bewertung entsteht; das Fenster enthält deshalb bewusst kein Bewertungsfeld und ist durchgehend als „zählt nicht für die Note“ gekennzeichnet.
- Kennzeichnung der Bewertungsrelevanz (`teacher/participation_new.php`, `teacher/participation_edit.php`, `teacher/participation_list.php`, `lib/learning_feedback.php`, Issue #4, Schritt 1): Jeder Mitarbeitseintrag ist jetzt eindeutig „Zählt für die Note“ (Voreinstellung), „Nur Lernrückmeldung“ oder „Private Notiz“. Die Auswahl sitzt als dreiteiliger Schalter in der Speichern-Leiste, ein Satz darunter erklärt die Wirkung, und der Speichern-Button benennt sie („Als Lernrückmeldung speichern“). Die Liste „Einträge bearbeiten“ zeigt die Kennzeichnung als eigene Spalte und lässt sich danach filtern. Hintergrund: Die bisherige Einstufung „eher formativ / eher summativ“ war nur ein Hinweis – alle Einträge flossen trotzdem in den Notenvorschlag ein.
- Abschnitt „Formative Lernrückmeldungen“ in der Auswertung (`reports.php`, `reports_pdf.php`, Issue #4, Schritt 3): Eigener, farblich abgesetzter Abschnitt am Ende der Webauswertung, der Druckansicht und der PDF-Datei mit Datum, Lernziel bzw. Beobachtung, Lernstand und nächstem Lernschritt – für eine Person oder für die ganze Klasse – samt Hinweis, dass Lernrückmeldungen keine Note festlegen. Er enthält die strukturierten Lernrückmeldungen und die als „Nur Lernrückmeldung“ gekennzeichneten Mitarbeitseinträge. Als „Private Notiz“ gekennzeichnete Einträge erscheinen nur in der Webansicht, nur für die Lehrkraft, die sie angelegt hat, eingeklappt unter „Private Notizen – nur für dich sichtbar“, und nie in Druckansicht oder PDF.
- Umschalter „Mitarbeit | Lernrückmeldung | Kompetenz“ (`lib/learning_feedback.php`, `teacher/participation_new.php`, `teacher/learning_feedback.php`, `teacher/competence_quick.php`): Oben in allen drei Erfassungsfenstern; Klasse, Fach und – sofern vorhanden – die Stunde werden mitgenommen, sodass der Wechsel im Unterricht ein Tipp ist. Im Dashboard (`teacher/index.php`) gibt es einen eigenen Button „Lernrückmeldung“ neben der Kompetenz-Beobachtung.
- Datenbank (`migrations/2026-11-28_formative_feedback.sql`, `schema.sql`, `lib/db.php`): Neue Spalte `participation_events.assessment_relevance` (`graded` | `formative` | `private`, Standard `graded`) sowie die Tabellen `learning_goals` (wiederverwendbare Lernziele je Lehrkraft/Klasse/Fach) und `learning_feedback` (Lernziel als Snapshot, Erfolgskriterium, Lernstand, Beobachtung, nächster Schritt, Kommentar). Für die geplanten Issues #8 und #10 vorbereitet, aber noch ohne Funktion: `learning_feedback.author_role` (immer `teacher`) und `visible_to_student` (immer 0) für späteres Selbst-/Peer-Feedback, sowie eine feste Reihenfolge der Lernstand-Stufen für einen Verlauf je Lernziel. Die App ergänzt Spalte und Tabellen beim nächsten Aufruf selbst (`_ensure_schema()`).
- Smoke-Test (`tools/formative_feedback_smoke.php`, Aufruf `php tools/formative_feedback_smoke.php`, benötigt `pdo_sqlite`): Prüft mit einer SQLite-Datenbank im Arbeitsspeicher u. a., dass nicht bewertungsrelevante Einträge nachweislich nicht in den MA-Vorschlag einfließen und bestehende Einträge sich durch das Update nicht ändern.
- Lehrer:innen-Handbuch (`docs/lehrerhandbuch.md`, `docs/lehrerhandbuch.docx`): Sitzpläne sind jetzt beschrieben. Neu sind die Kontoeinstellung „Sitzplan“ (Kapitel 3), die Sitzplan-Ansicht bei der Auswahl der Schüler:innen in der Mitarbeitserfassung (Kapitel 4) und das neue Kapitel 8.6 „Sitzpläne anlegen und verwalten“ mit klassischem Raster, Sitzplan-Editor, allen Vorlagen und den Arbeitsschritten. Zwei neue Screenshots (`docs/screenshots/lehrerhandbuch/28-sitzplan-editor.png`, `29-sitzplan-mitarbeitserfassung.png`). Hintergrund: Der Sitzplan war seit 1.81.4 in der App, im Handbuch aber noch gar nicht erwähnt. Die Word-Fassung wurde mit `scripts/export-lehrerhandbuch.py` neu erzeugt (Stand 07.10.2026, Version 1.81.6).
- Handbuch im Browser (`docs/handbuch.html`, `docs/assets/marked.umd.js`): Das Lehrer:innen-Handbuch und die übrigen Dokumente (Demoinstallation, Schuljahreswechsel, Sicherheit & Betrieb) werden auf der Projektseite formatiert angezeigt, mit Inhaltsverzeichnis, Links zu einzelnen Abschnitten und vergrößerbaren Screenshots. Bisher öffnete der Link nur die rohe Markdown-Datei als Text. Die Seite liest die `.md`-Dateien direkt, bleibt also ohne zusätzlichen Arbeitsschritt aktuell; die Markdown-Bibliothek liegt lokal im Repository (MIT-Lizenz), damit beim Lesen keine Daten an fremde Server gehen.
- Demoinstallation (`lib/demo_installation.php`): Die Demo zeigt jetzt (fast) alle Funktionen mit Daten für ein ganzes Schuljahr: einen Stundenplan im WebUntis-Schema (Stunden mit Uhrzeit, UE inkl. Doppelstunden, Raum und Stundenthema, ohne Ferien und schulfreie Tage nach dem niederösterreichischen Schulkalender), das UE-Raster der Demoschule (`lesson_unit_times`), Beispiel-Zuordnungen von WebUntis-Kürzeln (RW → RWCO, KV ignoriert), Sitzpläne im Sitzplan-Editor für jede Klasse und jedes Fach (Reihen, EDV-Raum, Lerninseln, U-Form und eine Schularbeits-Sitzordnung, geometrisch identisch mit den Vorlagen aus `assets/seating_layout.js`), Projektteams und einen Förderkurs als Schüler:innengruppen, Kompetenz-Beobachtungen, mündliche Übungen mit schriftlicher Begründung sowie Schularbeiten, Tests, schriftliche Wiederholungen und Arbeitsaufträge. Die Daten werden mit festem Zufalls-Seed erzeugt (jeder Reset liefert denselben Stand), die Schüler:innen haben unterschiedliche Leistungsprofile und teils einen Trend im 2. Semester, damit Auswertungen und Notenvorschläge sichtbar unterschiedlich ausfallen. Hintergrund: Lehrkräfte sollen in der Demoversion einen vollständigen Eindruck bekommen; bisher fehlten Stundenplan, Sitzpläne, Gruppen und Kompetenz-Beobachtungen ganz.
- Zugriffsschutz für Apache (`.htaccess`): Neue `.htaccess` im App-Verzeichnis. Sie sperrt Verzeichnislisten, versteckte Dateien (`.git`, `.env` …), `config.php`, `config.example.php`, `version.json`, `install.lock` sowie Dateien mit den Endungen `.sql`, `.md`, `.log`, `.sh`, `.py` u. a. (damit auch `schema.sql`). Per `mod_rewrite` sind außerdem die Ordner `lib/`, `partials/`, `migrations/`, `scripts/`, `tools/`, `data/`, `docs/` und Laufzeitordner wie `logs/` oder `backups/` gesperrt, und `install.php`/`install_check.php` liefern einen 403, sobald `install.lock` existiert. Hintergrund: Bisher lag kein Webserver-Schutz bei, sodass z. B. die Smoke-Tests in `tools/` und die Hilfsdateien in `lib/` direkt im Browser aufrufbar waren und `schema.sql` frei heruntergeladen werden konnte. Statt `schema.sql` nach der Installation zu löschen (sie wird für Neuinstallation und Demo gebraucht und käme mit jedem Update zurück), sperrt die `.htaccess` den Zugriff dauerhaft, auch nach Updates. Die Regeln funktionieren auch, wenn die App in einem Unterordner liegt; Voraussetzung sind `AllowOverride All` und `mod_rewrite`. Für Nginx gilt weiterhin `docs/security-deployment.md`.

### Geändert

- Lehrer-Dashboard neu gestaltet (`teacher/index.php`, `assets/app.css`, `assets/dark.css`): Die Startseite wirkte mit einer großen Rahmenkarte, langem Einleitungstext, einer Reihe gleichrangiger Knöpfe und je drei Auswahlfeldern für mündliche und schriftliche Leistungen überladen. Neu: kurze Begrüßung mit Datum; „Mitarbeit erfassen“ als Hauptfläche mit dem Stundenplan (Wochenwechsel als kompakte Pfeilsteuerung, „Heute“ zurück zur aktuellen Woche, der heutige Tag markiert); darunter die Links „＋ Stunde anlegen“ (bisher „Stundenerfassung (Schnell + Detail)“) und „Einträge bearbeiten“ sowie der aktuelle Ansichtsmodus mit Sprung in die Kontoeinstellung. Lernrückmeldung und Kompetenz-Beobachtung stehen als eigene Kacheln unter „Beobachten ohne Note“. Mündliche und schriftliche Leistungen haben je eine kompakte Karte mit einer gemeinsamen Auswahl „Klasse · Fach“ (nur gültige Kombinationen statt zwei getrennter Listen), der Art und „Anlegen“ sowie „Alle anzeigen“. „Gruppen verwalten“ ist vom Dashboard entfernt; es bleibt unter „Verwaltung“ erreichbar. Bei nur einer Schule entfällt die doppelte Schulanzeige (sie steht bereits in der Kopfzeile). Auf dem Smartphone zeigt der Stundenplan einen Tag mit Reitern Mo–Fr (Punkte zeigen die Anzahl der Stunden), standardmäßig heute bzw. den ersten Tag mit Stunden, statt alle fünf Tage untereinander. Die Modi „Schaltflächen“ und „Auswahlliste“ bleiben erhalten; kontrastreiche und dunkle Darstellung werden berücksichtigt.
- Kontrastreiche Darstellung in den Erfassungsfenstern (`assets/app.css`, `assets/dark.css`, `teacher/participation_new.php`, `teacher/learning_feedback.php`, `teacher/competence_quick.php`): Die Kontoeinstellung „Farbliche Abhebung in Eingabebereichen und Menüs“ (Normal | Kontrastreich) wirkte sich auf den neuen Aufbau von Mitarbeit, Lernrückmeldung und Kompetenz kaum noch aus, weil die farbigen Abschnittskarten des alten Formulars entfallen waren. Kontrastreich gliedert die drei Fenster jetzt wieder deutlich: Die Auswahl „Wer?“ liegt auf einer blauen Fläche mit Farbleiste, jeder Eingabebereich (z. B. Eindruck, Anlass, Beobachtungsbereich, Kurze Beobachtung, Details bzw. Lernziel, Lernstand, Kompetenzbereiche) ist eine eigene getönte Karte mit farbiger Leiste links, Knöpfe und Felder stehen weiß mit kräftigerem Rand darauf, bereits Erfasste sind kräftiger grün, Hilfstexte dunkler, und der Kopf des Erfassungsfelds trägt den Farbton der jeweiligen Erfassungsart. Die Töne entsprechen den Abschnittsfarben, die die Einstellung bereits in anderen Formularen verwendet; für das dunkle Design gibt es eigene, gedämpfte Varianten. Die Bereiche tragen dafür ein Attribut `data-tone`. Normal bleibt unverändert ruhig und weiß.
- Einheitliche Bedienung der drei Erfassungsfenster (`teacher/participation_new.php`, `teacher/learning_feedback.php`, `teacher/competence_quick.php`, neu `lib/entry_ui.php`, neu `assets/entry_ui.js`, `assets/app.css`, `assets/dark.css`, `lib/learning_feedback.php`): Mitarbeit, Lernrückmeldung und Kompetenz unterschieden sich bisher im Detail – z. B. war die Klassen-/Fachauswahl in der Lernrückmeldung eingeklappt, in der Kompetenz-Beobachtung aber offen, die Kompetenz arbeitete mit einem Popover, die anderen mit einem Erfassungsfeld. Alle drei verwenden jetzt dieselben Bausteine: Kopf mit Klasse · Fach, Kurzinfo und eingeklapptem „Klasse, Fach ändern“ (ohne Klasse/Fach erscheint in allen drei dieselbe Auswahl, auch bei Mitarbeit statt des Sprungs zum Dashboard), dieselbe Schülerauswahl „Wer?“ mit „Mehrere“, Liste/Sitzplan und grüner Markierung bereits Erfasster („✓ heute“), dasselbe Erfassungsfeld rechts (Desktop) bzw. als Bottom-Sheet mit Leiste „Für N erfassen“ (Smartphone), dieselbe Speicherleiste und dieselbe Bestätigung als kurze Einblendung. Auch die Auswahllogik ist überall gleich: Ohne „Mehrere“ ersetzt ein Tipp die Auswahl, mit „Mehrere“ wird ergänzt. Die Kompetenz-Beobachtung kann dadurch erstmals für mehrere Personen gleichzeitig speichern; die gewählten Tags werden dabei ergänzt, bestehende Notizen des Tages bleiben erhalten (bei einer Person ersetzt die Auswahl wie bisher die Tagesnotiz, eine leere Auswahl löscht sie). Der lange Einleitungstext und der Knopf „Fertig – zum Dashboard“ der Kompetenz-Seite entfallen. Der Sitzplan bleibt in allen drei Fenstern vollständig erhalten (Ansicht „Sitzplan“, Link „Sitzpläne“, Sitzplan-Editor unverändert); weggefallen ist nur das Umsortieren der Formular-Kacheln.
- Mitarbeit erfassen, neuer Aufbau (`teacher/participation_new.php`, `assets/app.css`, `assets/dark.css`): Die zentrale Erfassungsmaske ist nach dem Ablauf im Unterricht neu geordnet – zuerst die Person, dann Eindruck, Anlass und Beobachtungsbereich, alles Seltene eingeklappt. Am Desktop stehen „Wer?“ (Sitzplan oder Liste) und der Eintrag nebeneinander; der Eintrag bleibt beim Scrollen stehen, die Seite passt in der Regel auf einen Bildschirm (vorher rund 3.250 px in einer Spalte). Am Smartphone steht der Sitzplan oben, Antippen einer Person öffnet den Eintrag als Fenster von unten (vorher rund 5.650 px, die Schülerauswahl erst nach etwa sechs Bildschirmen); „Mehrere“ schaltet auf Mehrfachauswahl um, eine Leiste unten öffnet dann den Eintrag für alle Ausgewählten. Eindruck und Anlass sind große Antipp-Flächen statt Auswahllisten (Anlässe nach eigener Nutzungshäufigkeit im Fach sortiert, seltene hinter „weitere …“), der Beobachtungsbereich steht in zwei Spalten. Unter „Details“ liegen Datum und Stunde (inkl. Stunde verknüpfen, neue Stunde anlegen, Stunde löschen), Leistungsart (jetzt als Chips), Unterrichtskontext, Kriterien und das Speichern von Vorlagen; die Kurzfassung in der Zeile zeigt, was dort gewählt ist. Gespeicherte Vorlagen („Presets“) erscheinen oben im Eintrag als Chips und werden mit einem Tipp angewendet. Der Text zu § 4 LBV und die Erklärung zur Bloom-Taxonomie sind über einen Link bzw. ein „?“ erreichbar statt im Formular zu stehen. Fehlende Pflichtangaben (Person, Eindruck, Anlass, Beobachtungsbereich) werden direkt im Eintrag markiert und als Satz genannt, statt erst nach dem Neuladen oben auf der Seite. Hintergrund: Usability-Prüfung vom 28.11.2026 – die Maske zeigte rund 50 Eingabeelemente in neun gleich gewichteten, unterschiedlich gefärbten Kästen, die häufigste Aufgabe (Person, Eindruck, Speichern) stand am Ende, und am Smartphone ließ sich die Seite seitwärts verschieben.
- Mitarbeit erfassen, Vorbelegung (`teacher/participation_new.php`): Nach dem Speichern bleiben Anlass, Beobachtungsbereich, Leistungsart und Unterrichtskontext für die nächste Person vorbelegt (gleiche Klasse, gleiches Fach, gleiche Stunde, höchstens vier Stunden lang); ein Hinweis im Eintrag zeigt das an, „Zurücksetzen“ leert die Vorbelegung. Eindruck, kurze Beobachtung, Kriterien und Personen werden nie übernommen. Im Normalfall braucht ein weiterer Eintrag damit drei Tipps: Person, Eindruck, Speichern.
- Mitarbeit erfassen, Smartphone (`teacher/participation_new.php`, `assets/app.css`): Die Seite verschiebt sich nicht mehr seitwärts. Ursache waren nicht umbrechende Vorlagen-Buttons, die Zeile „Ansicht“ und das Sitzplan-Raster mit fester Mindestbreite von 90 px je Spalte. Das Raster passt sich jetzt der Breite an (Nachname und Vorname untereinander, Silbentrennung), erst ab sieben Spalten scrollt es innerhalb seines Kastens. In dieser Stunde bereits erfasste Personen sind grün markiert und zeigen „✓ heute“ bzw. die Anzahl.
- Mitarbeit erfassen, Hinweis „eher formativ/summativ“ (`teacher/participation_new.php`): kürzer formuliert („Eher lernbegleitende Situation – hier besser keinen negativen Eindruck erfassen.“), weiterhin erst sichtbar, sobald ein Anlass gewählt ist.
- Mitarbeit erfassen, Meldungen (`teacher/participation_new.php`): „Preset“ heißt in der Maske und in den Meldungen jetzt „Vorlage“. Die gespeicherten Vorlagen, ihre Inhalte und die Seite „Presets verwalten“ bleiben unverändert.
- Mitarbeit erfassen, Kachel-Reihenfolge entfällt (`teacher/participation_new.php`): Das Umsortieren der Kacheln per Ziehen ist durch den festen Aufbau ersetzt; eine gespeicherte Reihenfolge (`users.pref_participation_tile_order`) wird auf dieser Seite nicht mehr verwendet. Die Einstellungen „Kompakte Eingabefenster“ und „Vereinfachte Eingabe“ bleiben erhalten; die vereinfachte Eingabe blendet weiterhin Stundenkontext, Vorlagen und Kriterien aus und verlangt eine kurze Beobachtung.
- MA-Vorschlag und Abschlussbeurteilung (`lib/report_evaluation.php`, `lib/assessment_weights.php`): Zählung, Tendenz und MA-Vorschlag berücksichtigen nur noch bewertungsrelevante Mitarbeitseinträge. Bestehende Einträge sind über den Standardwert als bewertungsrelevant gekennzeichnet; bereits berechnete Notenvorschläge und gespeicherte Abschlussbeurteilungen ändern sich durch das Update daher nicht. `pedagogical_mode` wird bewusst nicht rückwirkend umgedeutet.
- Auswertung (`reports.php`, `reports_pdf.php`): „Mitarbeit – Dokumentation“ und die Methodik des MA-Vorschlags weisen darauf hin, dass nur bewertungsrelevante Einträge enthalten sind.
- Mitarbeit erfassen (`teacher/participation_new.php`): Der automatische Hinweis „eher formativ“ bei Eindruck/Relevanz bietet jetzt „Als Lernrückmeldung kennzeichnen“ an und zeigt die aktuelle Kennzeichnung. Er schlägt nur vor und stellt nie selbst um – die Voreinstellung bleibt „Zählt für die Note“. Die Speichern-Leiste ist auf dem Smartphone kompakter (Schalter mit Kurzlabels, Wirkungssatz nur bei nicht bewertungsrelevanten Einträgen, Speichern und Zurück in einer Zeile), der große Kasten „Vereinfachte Eingabe verfügbar“ ist auf eine Zeile mit Link verkürzt. Hintergrund: Die Eingabe soll trotz des neuen Feldes nicht aufwendiger werden, besonders am Smartphone.
- Backup (`lib/backup.php`): Lehrkraft- und Schul-Export enthalten jetzt auch `learning_goals` und `learning_feedback`.
- Demoinstallation (`lib/demo_installation.php`): Die Demo legt je Klasse/Fach zwei Lernziele mit Lernrückmeldungen an, deren Lernstand im Laufe des Jahres steigt, und kennzeichnet einen kleinen Teil der Mitarbeit als Lernrückmeldung bzw. private Notiz; beim Reset werden die neuen Tabellen mitgeleert.
- Stundenerfassung (`teacher/lesson.php`): Das Feld „Thema“ ist jetzt ein mehrzeiliges, mitwachsendes Textfeld, sowohl beim Anlegen als auch in der Tabelle „Bisherige Stunden“, wo es rund die halbe Tabellenbreite einnimmt. Das Feld „UE“ ist dafür auf die Breite von zwei Werten (z. B. „3,4“) verkleinert. Hintergrund: Stundenthemen sind in der Praxis meist mehrere Sätze (Inhalt, Reflexion, Ausblick, Hausübung) und waren im einzeiligen Feld kaum lesbar, während das UE-Feld unnötig viel Platz belegte. Die Eingabetaste speichert die Zeile wie bisher, Umschalt+Eingabe fügt einen Zeilenumbruch ein.
- Stundenerfassung (`teacher/lesson.php`, `account.php`): In „Bisherige Stunden“ sind Stunden, die älter als der persönliche Zeitraum „Stundenkontext: rückwirkende Erfassung“ (Standard 14 Tage) sind, zunächst ausgeblendet und lassen sich mit „Ältere Stunden einblenden (n)“ wieder anzeigen. Neu sind außerdem der Button „Zu heute springen“, eine Markierung „heute“ und ein Sprung zurück zur gerade gespeicherten Zeile (mit kurzer Hervorhebung und Hinweis „gespeichert“). Hintergrund: Bei „Datum alt zuerst“ und einem ganzen Schuljahr aus WebUntis lag die aktuelle Woche weit unten, und nach jedem Speichern musste wieder dorthin gescrollt werden. Wird eine ältere Stunde gespeichert, bleiben die älteren Stunden eingeblendet. „Alle markieren“ erfasst nur sichtbare Zeilen, damit ausgeblendete Stunden nie unbemerkt zum Löschen markiert werden. Der Hinweistext in den Kontoeinstellungen erwähnt die zusätzliche Wirkung des Zeitraums.
- Mitarbeit erfassen und bearbeiten (`teacher/participation_new.php`, `teacher/participation_edit.php`): „Kurze Beobachtung / Anlass“ ist größer (fünf Zeilen) und wächst mit dem Text mit; beim Bearbeiten war es bisher sogar nur ein einzeiliges Feld. Hintergrund: Beobachtungen umfassen oft mehrere Sätze.
- Datenbank (`schema.sql`, `lib/db.php`, `migrations/2026-10-16_long_topic_and_observation_text.sql`): `lesson_sessions.topic` und `participation_events.reason_text` sind jetzt `TEXT` statt `VARCHAR(255)`, damit längere Stundenthemen und Beobachtungen nicht an 255 Zeichen scheitern. Die Spalten werden beim nächsten Aufruf automatisch erweitert (`_ensure_schema()`, nur solange sie noch `VARCHAR` sind); bestehende Daten bleiben unverändert.
- Demoinstallation (`lib/demo_installation.php`, `docs/demoinstallation.md`, `install.php`): Statt einer Klasse 2HLW mit 12 Schüler:innen legt die Demo jetzt zwei Klassen mit jeweils eigenen Schüler:innen an: 2HLW (21 Schüler:innen) mit BW, RWCO und APM sowie 3HLW (24 Schüler:innen) mit BW und RWCO. Das Fach RWCO (Rechnungswesen und Controlling) ist neu, inklusive Kriterien und Kriterienvorschlägen. Hintergrund: In der Demo gab es zuletzt zwei Klassen mit denselben Schüler:innen, was für Vorführungen nicht passte.
- Demoinstallation (`lib/demo_installation.php`): Das Demoschuljahr bleibt offen, es werden keine Abschlussbeurteilungen mehr angelegt (bisher: final gespeicherte Schulnachricht für das 1. Semester und Entwürfe der Jahresbeurteilung). So können Lehrkräfte Schulnachricht und Jahresbeurteilung selbst aus den vorhandenen Daten erstellen.
- Demoinstallation (`lib/demo_installation.php`): Neue Standardeinstellungen für beide Demo-Konten: Vereinfachte Eingabe aus, Schnellerfassung als Stundenplan, Quick-Pick mit 7 Vorschlägen, rückwirkende Erfassung 14 Tage, kompakte Eingabefenster, kontrastreiche Hervorhebung, helles Theme, Hauptnavigation nur mit Symbolen, Sitzplan mit Sitzplan-Editor, Gesetzeshinweise eingeblendet. Die Beobachtungsbereiche der Demo verwenden nur noch die vier Bereiche der Achse 1 (Achse 2 ist seit der Kompetenz-Beobachtung archiviert).
- Projektseite (`docs/index.html`): Kompakter gestaltet. Die Einblicke zeigen Screenshots als gleich große Vorschaubilder in vier Spalten statt bildschirmhoher Bilder in zwei Spalten (Klick vergrößert wie bisher); der Funktionsumfang steht in drei Spalten mit knapperem Abstand. Live-Demo und Zugangsdaten stehen jetzt in einem Block direkt unter der Einleitung, statt dass oben nur ein Link und die Zugangsdaten erst weiter unten erschienen. Der Sitzplan-Editor ist als Funktion und mit Screenshot (`docs/screenshots/lehrerhandbuch/28-sitzplan-editor.png`) aufgenommen. Die Seite ist dadurch etwa 40 % kürzer.
- Projektseite (`docs/index.html`, `docs/assets/logo.svg`, `docs/assets/icon-192.png`, `docs/assets/icon-512.png`, `docs/assets/apple-touch-icon.png`): Neu gestaltet und mit dem App-Logo versehen (Kopf- und Fußzeile, Favicon, Vorschaubild beim Teilen des Links). Die Farben stammen aus dem Logo: Grün, Papier-Creme als Hintergrund und das Rosa der Kopfleiste als sparsamer Akzent. Neben der Einleitung liegt der Sitzplan-Editor als schräges „Blatt“ wie im Logo, das Projektprofil steht als Leiste darunter, die Live-Demo als grünes Band mit den Zugangsdaten auf einer Karte, und der Funktionsumfang verwendet die Häkchen-Plakette aus dem Logo als Aufzählungszeichen. Hintergrund: Die bisherige Gestaltung mit vielen gleichförmigen Karten, Farbstreifen und Stichwort-Pillen wirkte austauschbar und hatte keinen sichtbaren Bezug zur App. Es werden weiterhin keine Webfonts oder Dateien von fremden Servern geladen; die Überschriften nutzen die abgerundete Systemschrift (am Mac/iPhone), sonst die normale Systemschrift. Die Logo-Dateien sind Kopien aus `assets/icons/`, weil GitHub Pages nur den Ordner `docs/` ausliefert. Texte und Inhalte der Seite sind unverändert.

### Behoben

- Schularbeiten/Tests bearbeiten löschte Noten ehemaliger Schüler:innen (`teacher/exam_edit.php`): Beim Speichern wurden alle Noten der Leistungsfeststellung gelöscht und nur für die im Formular angezeigten, aktiven Schüler:innen neu geschrieben. Noten von Personen, die die Klasse inzwischen verlassen hatten oder deaktiviert waren, gingen dadurch stillschweigend verloren. Jetzt werden nur die Noten der angezeigten Schüler:innen ersetzt; alle anderen bleiben erhalten, und ein Hinweis über der Tabelle nennt ihre Anzahl.
- Veraltete Datei `live access.php` entfernt: Sie stammte nicht aus der App, leitete auf eine fremde Seite (`la.mitnoten.bplaced.net`) weiter und war über den Browser aufrufbar.
- Sicherheits- und Datenschutzprüfung aller Bestandteile (Anlass: Meldungen des Server-Scanners „Ubusec“ zu `teacher/lesson.php` und `teacher/participation_new.php`). Die gemeldeten Zeilen waren bereits maskiert (`h()`) bzw. reine Zahlen; zur Klarheit werden IDs in `teacher/participation_new.php` und `teacher/participation_edit.php` jetzt ausdrücklich als Zahl ausgegeben. Bei der Prüfung wurden folgende echte Lücken gefunden und geschlossen:
  - Fremde Schüler:innen (`lib/school_years.php`, `teacher/participation_new.php`, `teacher/participation_edit.php`, `teacher/oral_new.php`, `teacher/oral_edit.php`, `teacher/competence_quick.php`, `teacher/learning_feedback.php`): Über manipulierte Formulardaten ließen sich Mitarbeitseinträge und mündliche Leistungen für Schüler:innen anderer Klassen anlegen bzw. auf sie umhängen. Neu prüft `class_enrolled_student_ids()`/`class_has_all_students()` an allen Speicherwegen die Klassenzugehörigkeit (Einschreibung). Auswahlwerte der Mitarbeit (Kriterien, Leistungsart, Beobachtungsbereich, Sozialform, Phase, Hausübung, Grund, Eindruck) werden nur noch übernommen, wenn sie in den eigenen bzw. zulässigen Listen stehen.
  - Kriterien anderer (`teacher/criteria.php`): Jede Lehrkraft konnte Kriterien beliebiger Sets – auch globaler Fachsets und der Sets anderer Lehrkräfte – aktivieren, deaktivieren, löschen, wiederherstellen oder ergänzen. Jetzt nur noch im eigenen Set.
  - Lehrkraft-Sicherung (`lib/backup.php`): Die Sicherung enthielt den Passwort-Hash der Lehrkraft (die Spalte heißt `pass_hash`, entfernt wurde aber `password_hash`) und den verschlüsselten WebUntis-Link. Zugangsgeheimnisse werden jetzt vollständig entfernt.
  - Passwort ändern (`account.php`): verlangt jetzt das aktuelle Passwort, damit eine offen gelassene Sitzung nicht zur Kontoübernahme reicht; die Sitzungs-ID wird danach erneuert.
  - WebUntis-Abruf (`lib/webuntis_ical.php`): Der Server rief jede eingetragene Adresse ab, auch interne (z. B. `http://127.0.0.1`, Router, Cloud-Metadaten). Jetzt nur öffentliche Adressen über Port 80/443/8080/8443, ohne Zugangsdaten in der Adresse; Weiterleitungen werden einzeln geprüft und die Verbindung auf die geprüfte IP festgelegt.
  - Installationsweite Seiten (`lib/schools.php`, `admin/logs.php`, `admin/settings.php`, `admin/legal_pages.php`): Administrator:innen, die nur einzelnen Schulen zugeordnet sind, konnten die Protokolle aller Schulen lesen sowie Sicherheitseinstellungen und Rechtstexte für alle ändern. Jetzt nur für Administrator:innen ohne Schulbeschränkung oder mit Zuordnung zu allen Schulen (bei nur einer Schule ändert sich nichts).
  - Protokolle (`lib/logger.php`): `logs/app.log` und `logs/error.log` wuchsen unbegrenzt und enthalten Benutzernamen, IP-Adressen und Seitenaufrufe. Ab 5 MB wird rotiert; die ältere Datei wird nach der eingestellten Aufbewahrungsfrist (wie bei den Ereignissen, Standard 30 Tage) gelöscht.
  - Browser-Cache (`lib/security.php`): Seiten werden mit `Cache-Control: no-store` ausgeliefert, damit Schüler:innendaten auf gemeinsam genutzten Schul-PCs nicht im Cache liegen bleiben (z. B. Zurück-Taste nach dem Abmelden).
  - Sitzungs-Cookie (`lib/auth.php`): wird auch hinter einem Reverse-Proxy als „Secure“ gesetzt.
  - Weiterleitung nach dem Löschen von Stunden (`teacher/lesson_delete.php`, `teacher/lesson_bulk_delete.php`): Adressen wie `//fremde-seite.at` werden nicht mehr als App-interner Pfad akzeptiert.
  - Kommandozeilen-Werkzeuge (`tools/*.php`, `scripts/setup_lehrerhandbuch_demo.php`): antworten bei Aufruf über den Browser mit 404, auch wenn die Ordnersperre aus `.htaccess` auf einem Server nicht greift (z. B. nginx). Betroffen war u. a. `tools/bump_version.php`, das `version.json` verändert.
  - Kleinere Härtungen: UE-Angabe in `teacher/participation_list.php` maskiert, Hinweisfenster bei fehlender Berechtigung (`lib/auth.php`) mit `JSON_HEX_TAG`.
- Erfassungsfenster, Springen beim Aufklappen und Antippen (`assets/entry_ui.js`, `assets/app.css`): Beim Öffnen von „Details“ klappte der Inhalt unterhalb der Leiste „Wirkung auf die Note“ auf, sodass man erst scrollen musste. Aufgeklappte Abschnitte im Erfassungsfeld werden jetzt automatisch so weit nach oben geschoben, dass sie sichtbar sind (höchstens bis die Überschrift oben steht) – in allen drei Erfassungsfenstern. Außerdem sprang die Ansicht beim Antippen einer Leistungsart oder eines Kriteriums ans Ende: Die versteckten Checkboxen dieser Chips waren nicht im Chip selbst verankert, und der Browser scrollte beim Fokussieren zu ihnen. Chips und Auswahlknöpfe (Leistungsart, Kriterien, Beobachtungsbereich, Wirkung auf die Note) verankern ihre versteckten Eingabefelder jetzt im eigenen Element.
- Kriterien-Profil (`teacher/criteria_profile.php`): Ein Klick auf „Profil ansehen“ (oder auf eine Zeile der Schüler:innen-Tabelle) springt jetzt direkt zum Profilbereich mit dem Balkendiagramm. Bisher wurde das Profil zwar korrekt geladen, es steht aber unterhalb der Tabelle; da die Seite nicht mitscrollte, sah es so aus, als würde der Button nichts tun. Die Auswahl-Chips im Profilbereich selbst lösen keinen Sprung aus; bei der Systemeinstellung „Bewegung reduzieren“ wird ohne Animation gesprungen.
- Demoinstallation (`lib/demo_installation.php`): Die Picklisten Sozialform, Unterrichtsphase und Hausübung-Status waren in der Demo leer, entsprechend fehlten diese Angaben auch in allen Mitarbeitseinträgen. Ursache: Der Reset leert alle Picklisten, angelegt wurden aber nur Anlass, Eindruck, Leistungsart und Beobachtungsbereich – und diese als persönliche Optionen der Demo-Lehrkraft statt als Vorgabe der Administration. Jetzt werden alle Picklisten als Vorgabe der Administration (`scope = 'global'`, Admin → Picklisten) angelegt und von der Demo-Lehrkraft beispielhaft erweitert, teils fachbezogen („Buchungsübung am Beleg“ und „digital (am PC)“ in RWCO, „Projektmeeting / Stand-up“ und „Projektarbeit im Team“ in APM), teils für alle Fächer („COOL-Arbeitsauftrag (selbstständig)“). So ist in der Demo sichtbar, wie Vorgaben und eigene Ergänzungen in der Mitarbeitserfassung zusammengeführt werden. Jeder Mitarbeitseintrag hat jetzt eine zum Anlass passende Sozialform und Unterrichtsphase; der Hausübung-Status ist beim Anlass „Hausübung / Sicherung“ und in Stunden mit Hausübungskontrolle gesetzt und passt zum Eindruck.
- Demo-Reset (`lib/demo_installation.php`, `demo_installation_table_exists()`): Das Zurücksetzen im Adminbereich (`admin/settings_index.php`) und per Cronjob hat keine Daten gelöscht, sondern die Demodaten nur zusätzlich zu den bestehenden angelegt. Ursache: Die Prüfung, ob eine Tabelle existiert, lief als Prepared Statement `SHOW TABLES LIKE ?`; das lehnt MySQL bei ausgeschalteter Prepare-Emulation (`PDO::ATTR_EMULATE_PREPARES=false`) ab, der Fehler wurde verschluckt und jede Tabelle galt als nicht vorhanden. Daher kamen u. a. doppelte Klassen mit denselben Schüler:innen und zuletzt der Fehler „Duplicate entry '2-RW' for key 'uniq_webuntis_subject_mapping'“. Die Prüfung verwendet jetzt eine Abfrage mit maskiertem Tabellennamen (wie in `lib/db.php`); zusätzlich ist das Anlegen der WebUntis-Zuordnungen idempotent. Der nächste Reset bereinigt auch die bisher angesammelten Altdaten.
- Demo-Reset (`lib/demo_installation.php`): Sitzpläne, Kompetenz-Beobachtungen, WebUntis-Zuordnungen und das UE-Raster wurden beim Zurücksetzen nicht gelöscht und blieben als verwaiste Datensätze in der Datenbank stehen. Diese Tabellen werden jetzt beim Reset mitgeleert.
- Handbuch-Export (`scripts/export-lehrerhandbuch.py`): Nummerierte Listen in der Word-Fassung begannen nicht bei 1, sondern zählten über das ganze Dokument weiter (z. B. „30. Einloggen“ in der Kurzanleitung). Jede nummerierte Liste beginnt jetzt wieder bei 1.
- Handbuch-Export (`scripts/export-lehrerhandbuch.py`): Als Autor der Word-Datei stand „OpenAI Codex“ in den Dokumenteigenschaften. Autor ist jetzt Christian Meysing, als erstellende Anwendung steht „COOL-Grades Handbuch-Export“.

## [1.81.6] - 2026-10-07

### Hinzugefügt

- Sitzplan-Editor (`teacher/seating_plan.php`, `lib/seating_plans.php`, `assets/seating_layout.js`, `assets/seating.css`): Neben dem bisherigen Raster aus Spalten × Reihen lassen sich Sitzpläne jetzt frei anordnen. Tische (Einzel-, Zweier-, Dreiertisch, Inseln mit 3–8 Plätzen, Konferenztische, Einzelstühle), Lehrertisch und Tafel werden per Ziehen verschoben und in 15°-Schritten gedreht; die Plätze bleiben dabei immer waagrecht lesbar, eine Lehnen-Markierung zeigt die Blickrichtung. Elf Vorlagen erzeugen die Anordnung aus der Schülerzahl der Klasse: Reihen und Fischgräte (Tischspalten, Reihen und Plätze je Tisch wählbar), EDV-Raum, U-Form (Tische hinten wählbar), Doppel-U, Konferenz und Bankett (Anzahl der Blöcke wählbar), Sitzkreis, Fishbowl, Lerninseln (Plätze je Insel wählbar) und kleine Hufeisen; „Leer“ startet ohne Tische. Beim Wechsel der Vorlage bleibt die Reihenfolge der Platzbelegung erhalten. Die Belegung funktioniert wie bisher (Name antippen, Platz antippen, belegte Plätze tauschen), zusätzlich gibt es „Freie Plätze alphabetisch belegen“. Standardmäßig wird der Plan aus Sicht des Lehrertischs gezeigt (Tafel unten), umschaltbar auf die Sicht von hinten. Hintergrund: Lerninseln, U-Form, Fischgräte und andere Sitzordnungen ließen sich im Raster nicht abbilden, die Zuordnung der Schüler:innen in der Mitarbeitserfassung soll aber zum tatsächlichen Raum passen (Feedback vom 2026-10-07, Vorlagen angelehnt an gängige Sitzordnungen im Klassenzimmer).
- Konto → Persönliche Einstellungen → Sitzplan (`account.php`): Neue Kategorie mit der Wahl zwischen „Klassisches Design (Spalten × Reihen)“ und „Mit Sitzplan-Editor“ sowie der Auswahl, welche Vorlagen der Editor anbietet (z. B. Sitzkreis ausblenden, wenn er nur ausnahmsweise gebraucht wird). Die Einstellung gilt für neu angelegte Sitzpläne; bestehende Sitzpläne werden immer in der Form bearbeitet, in der sie angelegt wurden. Voreinstellung ist „Klassisches Design“, damit sich für bestehende Nutzer:innen ohne eigenes Zutun nichts ändert.
- Datenbank (`migrations/2026-10-07_seating_plan_editor.sql`, `schema.sql`, `lib/db.php`): Neue Spalte `teacher_seating_plans.layout_json` für die Tische freier Sitzpläne (`layout_type = 'free'`) sowie `users.pref_seating_design` und `users.pref_seating_templates` für die neue Einstellung. Die Platzbelegung bleibt in `teacher_seating_plan_seats` (`seat_col` = Tischnummer, `seat_row` = Platz am Tisch), sodass die bestehenden eindeutigen Schlüssel ohne Änderung weiter gelten. Die App ergänzt die Spalten beim ersten Aufruf selbst.

### Geändert

- Mitarbeitserfassung (`teacher/participation_new.php`): Freie Sitzpläne erscheinen in der Sitzplan-Ansicht als Grafik aus Sicht des Lehrertischs. Antippen eines Platzes wählt die Person aus wie bisher, ausgewählte Plätze werden grün, in dieser Stunde bereits bewertete orange hervorgehoben. Die Namensliste bleibt umschaltbar; in der Sitzplan-Auswahl steht bei freien Plänen „frei, N Plätze“ statt Spalten × Reihen.
- Kompetenz-Beobachtung (`teacher/competence_quick.php`): Ist der zuletzt verwendete Sitzplan ein freier Sitzplan, wird er ebenfalls als Grafik gezeigt (Plätze mit Notiz von heute grün umrandet), statt fälschlich als Raster aus Tischzahl × Plätzen.
- Sitzplan-Übernahme aus einem anderen Fach (`teacher/seating_plan.php`): Kopiert bei freien Sitzplänen die Tische samt Belegung. Ein freier Sitzplan kann nicht versehentlich über das Raster-Formular überschrieben werden (`lib/seating_plans.php`, `save_seating_plan()`), weil das seine Platzbelegung zerstören würde.
- Roadmap (`ROADMAP.md`): An die zusammengelegten GitHub-Issues angepasst. #4 bündelt jetzt die formative Lernrückmeldung (vorher #4–#7), #8 die Beteiligung der Schüler:innen mit Selbst- und Peer-Feedback (vorher #8 und #9), #10 bleibt als Lernentwicklungsansicht und baut auf #4 auf. Der bereits umgesetzte WebUntis-Import (#2) steht nicht mehr als „nächster Schritt“ in der Roadmap. Hintergrund: Die bisherigen Issues beschrieben teils dasselbe Feature in Einzelschritten oder hingen an derselben, noch offenen Voraussetzung (Zugang für Schüler:innen).
- Mitarbeitserfassung (`teacher/participation_new.php`): Im Bereich „Schüler:innen auswählen“ wird jetzt automatisch der Sitzplan statt der Namensliste angezeigt, sobald für die Klasse/das Fach ein Sitzplan angelegt ist (vorher musste dafür jedes Mal manuell auf „Sitzplan“ umgeschaltet werden, Standard war immer die Liste). Die Umschalt-Buttons „Liste“/„Sitzplan“ bleiben erhalten, falls doch die Liste gebraucht wird (z. B. zur Volltextsuche). Hintergrund: Bei der Bewertung anhand des Sitzplatzes fällt die Zuordnung der Schüler:innen deutlich leichter als über eine alphabetische Liste.

### Behoben

- Login (`login.php`, `lib/auth.php`): Wenn der Browser komplett geschlossen und wieder geöffnet wurde, während die Login-Seite noch offen war (bzw. der Browser sie beim Neustart aus dem Tab-Speicher wiederherstellt), erschien beim nächsten Anmeldeversuch nur die rohe Fehlermeldung „Ungueltiger CSRF-Token.“ ohne Kontext. Ursache: Das Session-Cookie ist absichtlich ein reines Sitzungscookie (verfällt beim Schließen des Browsers), die wiederhergestellte Seite im Tab enthielt aber noch den alten, zu keiner aktiven Sitzung mehr passenden Token. Login.php erkennt eine aus dem Tab-Speicher wiederhergestellte Seite jetzt selbst (`pageshow`/`persisted`) und lädt sie automatisch neu, bevor es zu einem Absendeversuch kommt; falls das (z. B. ohne JavaScript) doch passiert, führt ein ungültiger CSRF-Token auf der Login-Seite jetzt zu einer automatischen Weiterleitung zurück auf das (frische) Formular mit der verständlichen Meldung „Diese Seite war im Hintergrund geöffnet und hatte veraltete Sicherheitsdaten. Bitte Benutzername und Passwort erneut eingeben.“ statt zur alten Rohtext-Fehlerseite. Die strikte Prüfung `verify_csrf()` (inkl. der harten Fehlerseite) bleibt für alle anderen 44 Formulare der App unverändert.

## [1.81.5] - 2026-10-04

### Hinzugefügt

- Kompetenz-Beobachtung (`teacher/competence_quick.php`, `teacher/competence_profile.php`, `admin/competence_tags.php`): Neues, von der täglichen Mitarbeitserfassung bewusst getrenntes Schnellnotiz-Werkzeug für Methoden-, Sozial- und Selbst-/Personalkompetenz. Pro Klasse/Fach lassen sich für einzelne Schüler:innen feste, global gepflegte Tags aus den drei Kategorien vergeben; erneutes Speichern am selben Tag ersetzt die bisherige Auswahl, statt eine wachsende Liste von Einzelnotizen anzulegen. Die Tag-Liste wird über eine neue Admin-Seite (`admin/competence_tags.php`) gepflegt (inkl. Reihenfolge per Drag&Drop, Archivieren statt Löschen für bereits verwendete Tags). Eine aggregierte Auswertung je Schüler:in steht über „Kompetenzprofil“ (von den Berichten aus verlinkt) zur Verfügung. Löst konzeptionell die bisherige „Achse 2“ des Beobachtungsbereichs ab, ohne deren historische Daten anzutasten.
- Kompetenz-Beobachtung (`teacher/competence_quick.php`): Nach Auswahl der Klasse werden nur noch die Fächer zur Auswahl angeboten, die die Lehrkraft in dieser Klasse tatsächlich unterrichtet, statt aller Fächer.
- Kriterien-Profil (`teacher/criteria_profile.php`, von den Berichten aus verlinkt): Aggregierte Auswertung, wie oft welches Kriterium je Schüler:in einer Klasse/eines Fachs in einem gewählten Zeitraum erfasst wurde – analog zum Kompetenzprofil, aber für die fachspezifischen Kriterien aus der Mitarbeitserfassung.
- Sitzplan-Verwaltung (`teacher/seating_plan.php`): Beim Anlegen eines neuen Sitzplans schlägt die App jetzt automatisch einen bereits vorhandenen Sitzplan derselben Klasse aus einem anderen Fach zur Übernahme vor (Name, Spalten/Reihen sowie die Platzzuweisungen der aktuell aktiven Schüler:innen). Hintergrund: Klassen bleiben in den meisten Fällen über die Fächer hinweg im selben Raum, sodass sich ein einmal angelegter Sitzplan meist unverändert weiterverwenden lässt.

### Geändert

- Mitarbeitserfassung (`teacher/participation_new.php`, `teacher/participation_edit.php`): Der „Beobachtungsbereich“ ist jetzt in zwei Achsen gegliedert statt einer freien Mehrfachauswahl aus fünf Kategorien. Achse 1 („Kognitiver Fokus“: Verstehen/Erfassen, Anwenden/Transfer, Argumentieren/Erklären, neu „Gestalten/Eigene Lösung“) ist eine Pflicht-Einfachauswahl; Achse 2 („Arbeits-/Sozialform“: Arbeitsweise/Genauigkeit, Kooperation/Selbstständigkeit) ist eine optionale Einfachauswahl. Hintergrund: Die bisherigen fünf Kategorien vermischten zwei unterschiedliche Dimensionen (aufeinanderfolgende kognitive Schwerpunkte einerseits, davon unabhängige Arbeits-/Sozialform andererseits), die sich teilweise gegenseitig ausschlossen, ohne dass die bisherige Checkbox-Auswahl das abbilden konnte. Die neue Kategorie „Gestalten/Eigene Lösung“ schließt außerdem die bisher fehlende Bloom-Stufe „Erschaffen“. Bestehende Einträge, deren gespeicherte Auswahl dem neuen Modell nicht entspricht (z. B. zwei Bereiche aus Achse 1), werden dadurch **nicht verändert**: Sie zeigen beim Bearbeiten weiterhin unverändert die bisherige freie Mehrfachauswahl inkl. Hinweis an und bleiben beim Speichern unangetastet, solange die Auswahl dort nicht aktiv angepasst wird; ein Link im Formular erlaubt den optionalen, expliziten Umstieg auf das neue Modell für einen einzelnen Eintrag.
- Mitarbeitserfassung (`teacher/participation_new.php`): Die Kriterien (fachspezifisch/LBV-orientiert) sind jetzt eine locker aufklappbare Chip-Auswahl statt nach Kategorie verschachtelter Pflicht-Checkboxen, sortiert nach bisheriger Nutzungshäufigkeit (meistgenutzte Kriterien direkt sichtbar, seltene hinter „+ weitere Kriterien“ zusammengeklappt). Bei Auswahl genau einer Schülerin/eines Schülers zeigt jeder Chip zusätzlich an, wie oft dieses Kriterium bei dieser Person bereits erfasst wurde, statt einer irreführenden Gesamtzahl über alle Schüler:innen.

### Behoben

- Sitzplan-Verwaltung (`teacher/seating_plan.php`): Das Formular zum Bearbeiten eines bestehenden Sitzplans (Name/Spalten/Reihen, „Speichern“) enthielt ungültig verschachteltes HTML – ein zweites `<form>` für den „Diesen Sitzplan löschen“-Button lag innerhalb des ersten. Browser ignorieren das innere `<form>`-Tag dabei, sodass dessen versteckte Felder (u. a. `action=delete_plan`) dem äußeren Formular zugerechnet wurden. Ein Klick auf „Speichern“ löste dadurch je nach Feldreihenfolge tatsächlich die Löschen-Aktion aus, statt die Änderungen zu speichern. Die beiden Formulare sind jetzt technisch getrennt (bei gleichem Aussehen), sodass „Speichern“ zuverlässig speichert.

## [1.81.4] - 2026-09-27

### Hinzugefügt

- Mitarbeitserfassung (`teacher/participation_new.php`): Neue Sitzplan-Ansicht als Alternative zur Schüler:innen-Liste. Ein eigener Bereich „Sitzplan“ (`teacher/seating_plan.php`, von der Mitarbeitserfassung aus verlinkt) erlaubt es, pro Klasse/Fach eine klassische Tischanordnung nach Spalten und Reihen anzulegen und Schüler:innen den einzelnen Plätzen zuzuweisen. In der Mitarbeitserfassung kann dann per Umschalter zwischen „Liste“ und „Sitzplan“ gewechselt werden; ein Klick auf einen Platz wählt die betreffende Person für den Mitarbeit-Eintrag aus bzw. ab, genau wie das entsprechende Kästchen in der Liste. Noch nicht im Sitzplan platzierte Schüler:innen bleiben zusätzlich als anklickbare Liste darunter sichtbar, damit niemand unauswählbar wird. Der Sitzplan gilt pro Lehrkraft (wie die bestehenden Gruppen). Weitere Tischanordnungen (Gruppentische/Inseln) sind als nächster Schritt vorgesehen; die Datenstruktur ist dafür bereits vorbereitet.
- Sitzplan-Verwaltung (`teacher/seating_plan.php`): Statt genau eines Sitzplans pro Lehrkraft/Klasse/Fach können jetzt mehrere benannte Sitzpläne für dieselbe Kombination angelegt werden (z. B. „Standard“ und „EDV-Saal“, wenn dieselbe Klasse im selben Fach in unterschiedlichen Räumen unterschiedlich sitzt, oder ein eigener Sitzplan für Gruppenstunden). In der Mitarbeitserfassung erscheint bei mehreren Sitzplänen eine Auswahl, mit der frei zwischen ihnen gewechselt werden kann, ohne dass ein bestehender Sitzplan überschrieben wird.
- Sitzplan-Verwaltung: Plätze werden jetzt per Klick statt über Dropdown-Menü und „setzen“-Button zugewiesen: zuerst auf eine Schülerin/einen Schüler in der Liste „Noch nicht platziert“ klicken, dann auf einen Platz. Ein Klick auf einen bereits belegten Platz nimmt die dort sitzende Person auf, damit sie direkt auf einen anderen Platz weitergesetzt werden kann (die zuvor dort sitzende Person wandert automatisch zurück in die Liste). Alles läuft ohne Neuladen der Seite, was die Zuweisung gerade bei größeren Klassen deutlich beschleunigt.
- Berichte & Auswertungen (`reports.php`): Wenn für eine gewählte Klasse/Fach-Kombination trotz vorhandener Schüler:innen bei Mitarbeit, besonderen mündlichen und besonderen schriftlichen Leistungen überall 0 angezeigt wird, erscheint jetzt automatisch ein Diagnose-Hinweis mit den rohen Datenbankzahlen dahinter (Einträge insgesamt zu dieser Klasse-ID/Fach-ID-Kombination unabhängig vom Zeitraum, Datumsspanne, Einträge im gewählten Zeitraum, sowie Vergleichszahlen für Klasse bzw. Fach allein). So lässt sich direkt erkennen, ob die Ursache ein falscher Zeitraum oder eine nicht mehr passende Klassen-/Fach-Zuordnung ist, ohne Zugriff auf die Datenbank selbst zu benötigen.

### Geändert

- Berichte & Auswertungen (`reports.php`) und Stundenerfassung (`teacher/lesson.php`, Bereich „Bestehende Stunden“): Die Zeitraumauswahl steht jetzt an erster Stelle und lädt bei Änderung automatisch neu, bevor Klasse und Fach ausgewählt werden – so passt sich die Klassenliste sofort an den gewählten Zeitraum an und es können keine zueinander unpassenden Klasse/Zeitraum-Kombinationen mehr abgeschickt werden.

### Behoben

- Sitzplan (`teacher_seating_plans`): Die Tabelle verwendete ursprünglich eine Spalte `rows` – seit MySQL 8.0.2 ein reserviertes Schlüsselwort, wodurch das Anlegen der Tabelle auf MySQL/MariaDB-Servern stillschweigend fehlschlug und die Mitarbeitserfassung mit „Es ist ein interner Fehler aufgetreten“ abbrach. Die Spalte heißt jetzt `grid_rows`.
- Sitzplan: Auch nach der obigen Korrektur trat derselbe Fehler weiter auf, weil eine der SQL-Abfragen die Spalte zusätzlich per `AS rows` unter ihrem alten Namen zurück-aliaste – und ein unquotierter Alias ist auf MySQL/MariaDB genauso ein reserviertes Wort wie ein Spaltenname. Der Alias steht jetzt in Backticks (`` `rows` ``). Zusätzlich protokollieren zuvor stillschweigend ignorierte Fehler beim Anlegen der Sitzplan-Tabellen jetzt einen Eintrag in `error.log`/`app.log`, damit ein ähnliches Problem künftig sofort auffällt.
- Sitzplan-Verwaltung (`teacher/seating_plan.php`): Der Link „+ neuer Sitzplan“ (bzw. „Neuen Sitzplan anlegen (statt bearbeiten)“) zeigte bei bereits vorhandenen Sitzplänen fälschlich wieder den zuletzt bearbeiteten Sitzplan zum Bearbeiten an, statt ein leeres Formular für einen neuen Sitzplan zu öffnen.
- Berichte & Auswertungen (`reports.php`): Wechselte man nur den Zeitraum auf ein vergangenes Schuljahr (ohne die Klasse neu auszuwählen), blieb die zuvor gewählte Klasse als ID im Formular bestehen – für ein vergangenes Schuljahr ist das aber die ID einer anderen (der jetzt aktuellen) Klasse, da jede Klasse beim Schuljahreswechsel als neue Datenbankzeile angelegt wird. Dadurch wurden zwar noch die (identischen) Schüler:innen angezeigt, aber „0 Einträge“, obwohl echte Mitarbeitsdaten vorhanden waren. Eine nicht mehr zum gewählten Zeitraum passende Klassenauswahl wird jetzt erkannt und zurückgesetzt, mit einem Hinweis, die passende (archivierte) Klasse für diesen Zeitraum neu auszuwählen.
- Stundenerfassung (`teacher/lesson.php`), Bereich „Bestehende Stunden anzeigen und bearbeiten“: Die dortige Zeitraumauswahl für vergangene Schuljahre war praktisch nicht nutzbar, da Klasse und Fach im selben Formular als Pflichtfelder markiert waren – nach einem Zeitraumwechsel zeigte die Klassenliste aber noch die Klassen des vorherigen Zeitraums, und ohne gültige Auswahl ließ sich das Formular gar nicht absenden, um die Liste zu aktualisieren. Dadurch waren Stundenthemen vergangener Schuljahre faktisch nicht einsehbar. Die Pflichtfelder wurden entfernt und die Zeitraumauswahl lädt jetzt automatisch neu, sobald sie geändert wird.
- Berichte & Auswertungen (`reports.php`): Für Schulen mit einem noch aus der Zeit vor „Zuweisungen und Mehrschulführung“ stammenden, schulunabhängigen (globalen) Schuljahr in der Datenbank wurde beim Wählen genau dieses Schuljahres im Zeitraum-Menü stillschweigend der aktuelle Zeitraum verwendet statt des gewählten – die Klasse wurde zwar richtig aufgelöst, aber Mitarbeit, besondere mündliche und besondere schriftliche Leistungen zeigten trotz vorhandener Daten überall 0, weil der tatsächlich verwendete Datumsbereich nicht zum gewählten Schuljahr passte. Ursache war, dass die Zeitraum-Auswahlliste und die Zeitraum-Auflösung mit unterschiedlichen Einstellungen liefen, ob globale (schulunabhängige) Schuljahre berücksichtigt werden – jetzt konsistent.

## [1.81.3] - 2026-09-11

### Hinzugefügt

- Admin → Einstellungen: Neuer Bereich „Logs & Fehleranalyse“ zeigt app.log, error.log und webuntis_cron.log direkt in der Anwendung an (mit Volltextsuche, Filter nach Stufe error/warn/info und Download der ganzen Datei), damit Fehler ohne FTP/SSH-Zugriff schneller analysiert werden können.

### Geändert

- Konto-Einstellungen: Die Bereiche „Schnelle Mitarbeitserfassung“, „Formulare und Darstellung“ und „Hinweise und Auswertung“ sind jetzt als zusammenklappbare Abschnitte (standardmäßig geschlossen) dargestellt, um bei der mittlerweile hohen Zahl an Einstellungen die Übersicht zu erhalten.
- Dashboard → Auswahlmodus „Stundenplan (aktuelle Woche)“: Jede Stunde zeigt jetzt dezent die Anzahl der UE neben der Uhrzeit an (z. B. „2 UE“ bei einer Doppelstunde), abgeleitet aus dem UE-Wert der Stunde (siehe Admin → UE-Zeiten).

### Behoben

- Konto-Einstellungen: Beim Speichern eines leeren WebUntis-Stundenplan-Links (iCal) erscheint jetzt ein Warnhinweis, dass dadurch der gespeicherte Link entfernt wird; nur nach Bestätigung wird der Link tatsächlich gelöscht.
- Berichte & Auswertungen sowie die Mitarbeitsliste (`teacher/participation_list.php`): Nach Wahl einer Klasse zeigte die Fach-Auswahl weiterhin die Fächer der zuvor gewählten Klasse, bis die Seite neu geladen wurde. Die Fach-Auswahl wird jetzt sofort beim Wechsel der Klasse auf die tatsächlich zugewiesenen Fächer eingeschränkt, ohne dass die Seite neu geladen werden muss.
- Zeitstempel wie „zuletzt importiert am“ (WebUntis) konnten je nach Aufrufweg um Stunden abweichen: Lief `config.php` noch ohne eigenen `timezone`-Eintrag (z. B. bei Installationen von vor Version 1.79), übernahm PHP das Zeitzonen-Default aus php.ini – das kann sich zwischen der Web-SAPI (Apache/PHP-FPM) und der CLI-SAPI (z. B. für den WebUntis-Cron-Import per Crontab) unterscheiden. Ohne eigenen `timezone`-Eintrag wird jetzt in jedem Aufrufweg einheitlich auf Europe/Vienna zurückgefallen.
- WebUntis-Fachkürzel prüfen (`teacher/webuntis_review.php`): Wurde ein Kürzel (z. B. „SPRE“ für Sprechstunde) einem Fach zugeordnet oder als „keine Unterrichtsstunde“ markiert, blieben Termine mit demselben Kürzel in abweichender Schreibweise (z. B. „Spre“) oder mit geschütztem Leerzeichen weiterhin unzugeordnet, obwohl die Übersichtsseite wegen der datenbankseitig groß-/kleinschreibungsunabhängigen Gruppierung nur ein einziges, bereits erledigt wirkendes Kürzel anzeigte. Der Abgleich beim Import vereinheitlicht Groß-/Kleinschreibung und Leerraum jetzt genauso wie die Übersichtsseite, sodass alle Schreibweisen desselben Kürzels korrekt erkannt werden.
- WebUntis-Fachkürzel prüfen: Termine ohne Titel im Feed (leeres Kürzel) ließen sich nicht als „keine Unterrichtsstunde“ markieren – die Speicherfunktion verlangte zwingend ein Fachkürzel. Das ist jetzt möglich; die Übersichtsseite zeigt solche Termine als „ohne Titel im Feed“ statt als leere Anführungszeichen an. Einem titellosen Termin ein Fach zuzuordnen bleibt weiterhin gesperrt, da es kein Unterscheidungsmerkmal zu anderen titellosen Terminen gäbe.
- WebUntis-Import: Auch nach einer Zuordnungsentscheidung (Fach oder „keine Unterrichtsstunde“) blieb ein Teil der Termine mit demselben Kürzel weiterhin als unzugeordnet stehen. Zwei Ursachen behoben: (1) Termine ohne eigene UID im Feed (typisch bei Terminen ohne Titel) erzeugten bei jedem Import eine neue Zeile statt eine bestehende zu aktualisieren, wodurch alte Zeilen nie als erledigt markiert wurden – der Abgleich erkennt solche Termine jetzt zusätzlich an Kürzel, Datum und Uhrzeit. (2) Termine, deren WebUntis-Vorkommen (z. B. wegen einer Absage) nicht mehr im aktuellen Import-Durchlauf auftauchten, blieben als Karteileiche für immer „unzugeordnet“ stehen – solche Zeilen werden jetzt wie bereits importierte Stunden automatisch bereinigt, sobald der jeweilige Termin innerhalb des vom Feed abgedeckten Zeitraums nicht mehr bestätigt wird.

## [1.81.2] - 2026-09-10

### Hinzugefügt

- Neuer Auswahlmodus „Stundenplan (aktuelle Woche)" für die Schnellerfassung im Dashboard (Konto → Schnellerfassung: Auswahlmodus): zeigt die eigenen Stunden der gewählten Woche (u. a. aus WebUntis) Montag bis Freitag als Wochenübersicht, mit Pfeilen zum Wechseln der Woche; ein Klick auf eine Stunde führt direkt zur Mitarbeit-Erfassung dafür.
- WebUntis-Import kann jetzt auch regelmäßig automatisiert laufen: neues Kommandozeilen-Skript `tools/webuntis_cron_import.php` für einen Cron-Job, sowie eine neue Kontoeinstellung „Import-Zeitpunkt" (manuell/automatisch), mit der jede Lehrkraft selbst entscheidet, ob sie einbezogen wird. Standard bleibt „Manuell", niemand wird ohne eigene Auswahl automatisch importiert.

### Behoben

- Automatischer Inaktivitäts-Logout: Ein GET-Aufruf von `logout.php` (z. B. wenn ein Browser einen lange inaktiven Tab neu lädt, dessen letzte Anfrage der Auto-Logout war) zeigte eine leere „Method Not Allowed"-Seite statt zur Login-Seite weiterzuleiten. Der eigentliche Logout bleibt weiterhin ausschließlich per POST mit CSRF-Schutz möglich.
- Fehlschläge der automatischen Datenbank-Migrationen beim Start (`_ensure_schema()`) wurden bisher vollständig stillschweigend ignoriert und blieben unbemerkt, bis eine spätere Abfrage mit einer verwirrenden „Unknown column"-Fehlermeldung scheiterte (z. B. bei einem Datenbank-Nutzer ohne ALTER-Recht). Solche Fehler werden jetzt zusätzlich geloggt.

## [1.81.1] - 2026-09-08

### Hinzugefügt

- Neue Admin-Einstellung „UE-Zeiten“: Uhrzeiten der Unterrichtseinheiten (UE) je Schule festlegen (verschiedene Schulen können unterschiedliche Zeiten haben). Importierte WebUntis-Stunden werden damit automatisch der passenden UE der jeweiligen Schule zugeordnet (Doppelstunden als z.B. „1,2“), ohne dass Lehrkräfte die UE von Hand nachtragen müssen. Bereits vorhandene UE-Angaben werden dabei nie überschrieben.
- In der Stundenerfassung lässt sich die bevorzugte Sortierung dauerhaft als persönlicher Standard speichern.
- Neue Kontoeinstellung „Stundenkontext: rückwirkende Erfassung“ (Standard: 14 Tage): steuert, wie viele Tage in die Vergangenheit die Auswahl „Bestehende Stunde auswählen“ bei der Mitarbeit-Erfassung zurückreicht.
- In der Stundenerfassung lassen sich bei „Bisherige Stunden“ mehrere Stunden markieren und gemeinsam löschen – praktisch zum Aufräumen alter, nicht mehr benötigter Stunden, die außerhalb des vom WebUntis-Import automatisch geprüften Zeitraums liegen. Stunden mit bereits vorhandenen Mitarbeit-Einträgen werden dabei übersprungen, genau wie beim einzelnen Löschen.

### Geändert

- „Klasse und Fach“ in der Stundenerfassung heißt jetzt „Bestehende Stunden anzeigen und bearbeiten“ – dort werden auch aus WebUntis importierte Stunden bearbeitet.
- Bestehende, aus WebUntis importierte Stunden ohne UE müssen beim Bearbeiten keine UE mehr angeben; stattdessen wird die importierte Uhrzeit angezeigt. Rein manuell angelegte Stunden benötigen weiterhin eine UE.
- Die Stundenauswahl im Stundenkontext der Mitarbeit-Erfassung zeigt jetzt zuverlässig auch länger zurückliegende Stunden (statt sie ggf. hinter vielen künftigen, z.B. aus WebUntis importierten Terminen zu verlieren), damit später nachgetragene Einträge ihre Stunde noch finden.
- Der WebUntis-Import räumt jetzt auf: Ändert sich der Stundenplan, werden nicht mehr vorhandene, zuvor importierte Stunden entfernt (im vom aktuellen Feed abgedeckten Zeitraum). Stunden mit bereits vorhandenen Mitarbeit-Einträgen bleiben immer erhalten; Stunden mit vergebenem Thema bleiben ebenfalls erhalten und lassen sich nur manuell löschen.
- In der Stundenerfassung (kompakte Ansicht) ist der Bereich „Stunde anlegen“ beim Öffnen jetzt eingeklappt statt aufgeklappt.

## [1.81] - 2026-09-06

### Hinzugefügt

- WebUntis-Stundenplan-Import: Lehrer:innen hinterlegen in ihrem Konto einen privaten, verschlüsselt gespeicherten WebUntis-iCal-Link und stoßen den Import selbst an. Importierte Stunden werden anhand von Uhrzeit und Klasse den eigenen aktiven Zuweisungen zugeordnet; nicht zuordenbare Fächercodes oder Klassen werden nicht geraten, sondern zur manuellen Klärung gemeldet.
- Neue Seite „WebUntis-Abgleich“: nicht erkannte Fächercodes lassen sich einem echten Fach zuordnen oder als „keine Unterrichtsstunde“ markieren.
- Stunden, die nur eine a/b-Gruppe betreffen, werden erkannt; über einen Schnellzugriff lassen sich passende Gruppen „a“/„b“ anlegen.
- Die Stundenauswahl bei der Mitarbeit-Erfassung zeigt importierte Stunden mit Uhrzeit/Raum, schlägt die zeitlich passende Stunde des Tages vor und markiert automatisch die Schüler:innen der passenden a/b-Gruppe.
- Die Abschnitte der Mitarbeit-Erfassung lassen sich per Ziehen neu anordnen; die Reihenfolge wird pro Lehrkraft gespeichert.
- Neue Kontoeinstellung für den Navigationsstil (Text / nur Symbol / Symbol und Text).
- „Mündliche Übung“ (§ 6 LBV) verlangt jetzt eine kurze schriftliche Rückmeldung, die die vergebene Note nachvollziehbar begründet.

### Geändert

- Besondere mündliche Leistungsfeststellungen (§ 5/6 LBV) werden mit einer echten Note (1–5), Tendenz und Gewichtung beurteilt statt der bisherigen Eindruck/Relevanz-Einstufung; Abschlussbeurteilung, Berichte & Auswertungen und PDF-Export berechnen daraus einen gewichteten Notendurchschnitt. Ältere Einträge ohne Note bleiben zur Nachvollziehbarkeit sichtbar, zählen aber nicht mehr in die Berechnung.
- In der Mitarbeit-Erfassung wurden „Unterrichtskontext“ und „Notiz (optional)“ zu einem Bereich zusammengeführt: Statt der Notiz wird direkt „Kurze Beobachtung / Anlass“ erfasst. Der Unterrichtskontext ist jetzt auch in der vereinfachten Eingabe sichtbar.
- Bestehende „Notiz“-Einträge wurden automatisch mit „Kurze Beobachtung / Anlass“ zusammengeführt; das separate Notizfeld entfällt in Erfassung, Presets, Berichten und PDF-Export.
- Schaltflächen zeigen jetzt einen Hover-/Klick-Effekt (Anheben mit Schatten); im Dunkelmodus mit eigener, deutlicherer Hervorhebung.

### Korrigiert

- Die Schriftfarbe auf farbigen Schaltflächen wird automatisch anhand der gewählten Markenfarbe berechnet, damit ausreichender Kontrast erhalten bleibt, statt immer Weiß zu verwenden.

## [1.80.1] - 2026-08-30

### Geändert

- Lehrer:innen-Dashboard auf die drei täglichen Erfassungswege reduziert: Mitarbeit, besondere mündliche Leistungsfeststellung und besondere schriftliche Leistungsfeststellung.
- Abschlussbeurteilung und Berichte & Auswertungen sind im Lehrer:innenbereich als eigene Menüpunkte erreichbar.
- Die Abschlussbeurteilung zeigt am Seitenanfang die zwei zentralen Einstiege „Semester- und Jahresbeurteilung festlegen“ und „Notenübersicht öffnen“.
- Berichte & Auswertungen werden klarer als zusammenfassende Auswertung der drei Erfassungsbereiche beschrieben.
- Die Versionslogik unterstützt nun Patch-Versionen wie `1.80.1`, damit kleine UI-Korrekturen die Roadmap-Meilensteine ab `v1.81` nicht blockieren.

## [1.80] - 2026-08-26

### Hinzugefügt

- Neuer geführter Installationsassistent in `install.php` mit Schritt-für-Schritt-Logik für Willkommen, Systemprüfung, Datenbankdaten, Installationsart, Admin-/Demoangaben, Zusammenfassung und Ausführung.
- Die frühere Funktion von `install_check.php` ist in `install.php` integriert; `install_check.php` leitet zur Systemprüfung weiter.
- `config.php` kann direkt aus dem Installationsassistenten erzeugt werden, inklusive Datenbankdaten, Base-Path, Session-Name, Zeitzone, Demo-Reset-Hinweis, Installations-Token, Localhost-Option und Logverzeichnis.
- Bei Standardinstallationen wird der erste Admin im Assistenten abgefragt und mit geprüftem Passwort angelegt.
- Demoinstallationen bleiben im Assistenten als eigene Installationsart mit Demoschuljahr auswählbar.

### Geändert

- Das Datenbankschema wird nicht mehr vor der eigentlichen Installationsbestätigung ausgeführt, sondern erst im finalen Ausführungsschritt.
- Datenbankpasswörter werden im Installationsassistenten nicht auf Folgeseiten angezeigt.
- Die Installationsdokumentation beschreibt nun den geführten Assistenten statt der manuellen `config.php`-/`schema.sql`-Einrichtung.

## [1.79] - 2026-08-25

### Geändert

- Der Bereich „Finale Abschlussbeurteilung festlegen“ erklärt nun deutlicher, ob der Notenvorschlag für Schulnachricht, Semesterbeurteilung oder Jahresbeurteilung gelesen werden muss.
- Bei Jahresbeurteilungen im Jahresmodell wird sichtbar gemacht, dass die Bereichskarten den aktuellen Leistungsstand des restlichen Schuljahres zeigen und mit der Schulnachricht / dem 1. Semester zum Jahresvorschlag verbunden werden.
- Die Bereichskarten unterscheiden klarer zwischen qualitativen Bereichswerten aus Eindruck/Relevanz und echten Noten besonderer schriftlicher Leistungsfeststellungen.
- Die Berechnung des Notenvorschlags wird in der Abschlussbeurteilung kompakter direkt im Entscheidungsbereich erklärt; das doppelte Detail-Accordion wurde entfernt.
- Globale Schuljahre bleiben in Lehrer:innenansichten auch bei ausgewählter Schule sichtbar und können im Adminbereich nachträglich einer Schule zugeordnet werden, ohne bestehende Leistungsdaten zu verschieben.
- Die nachträgliche Schulzuordnung globaler Schuljahre zeigt nun vorhandene Klassen samt Schule an und wählt die fachlich passende Zielschule vor.
- Beim Anlegen neuer Schuljahre wird bei mehreren Schulen keine globale Vorauswahl mehr gesetzt; Admins müssen bewusst eine Schule wählen oder den globalen Sonderfall auswählen.
- Die App berücksichtigt nun optional `timezone` aus `config.php`, damit Zeitangaben wie der letzte Demo-Reset in der lokalen App-Zeitzone gespeichert und angezeigt werden.
- Demoinstallationen können über `demo_reset_schedule` in `config.php` einen sicheren sichtbaren Reset-Hinweis anzeigen; die echte Crontab wird nicht ausgelesen.

### Korrigiert

- Die doppelte Anzeige „Mitarbeitsnotenvorschlag“ plus zusätzlicher Mitarbeit-Bereichswert in der Abschlussbeurteilung wurde reduziert, damit der Entscheidungsbereich weniger widersprüchlich wirkt.
- Abschlussbeurteilung, Notenübersicht, Auswertung, Verwaltung sowie mündliche/schriftliche Leistungsseiten zeigen globale Schuljahre nun konsistent an, wenn sie für die gewählte Schule nutzbar sind.
- Die Fehlermeldung bei blockierter Schuljahreszuordnung nennt nun die betroffenen Schulen und Klassen, statt nur allgemein auf „andere Schule“ hinzuweisen.
- In der Bearbeitung von Mitarbeitseinträgen bleiben gespeicherte Werte für „Grund/Anlass“ und „Eindruck/Relevanz“ sichtbar, auch wenn die ursprüngliche Picklistenoption inzwischen deaktiviert, archiviert, gelöscht oder umbenannt wurde.
- In der Bearbeitung von Mitarbeitseinträgen wird der gespeicherte Unterrichtskontext wieder zuverlässig vorbefüllt; verknüpfte Unterrichtsstunden außerhalb der letzten 60 Einträge werden in die Auswahl aufgenommen und das Datum wird aus der Stunde übernommen.
- Demo-Picklisten und globale Standard-Beobachtungsbereiche erzeugen keine neuen Umlaut-Dubletten mehr; falsch codierte Varianten wie `mÃ¼ndlich` werden bei der Anzeige mit der korrekten UTF-8-Schreibweise zusammengeführt.

## [1.78] - 2026-08-14

### Hinzugefügt

- Der Installer bietet nun eine klare Wahl zwischen Produktivinstallation und Demoinstallation.
- Die Demoinstallation erzeugt eine Demoschule HLW, die Demoklasse 2HLW, die Demofächer BW und APM, Demo-Benutzerkonten und umfangreiche anonymisierte Beispieldaten für ein ganzes Schuljahr.
- Demodaten enthalten laufende Mitarbeit, besondere mündliche Leistungsfeststellungen, besondere schriftliche Leistungsfeststellungen, Orientierungsgewichtungen sowie Entwürfe für Schulnachricht und Jahresbeurteilung.
- Das 1. Semester der Demodaten wird nun als final gespeicherte Schulnachricht angelegt; die Jahresbeurteilung bleibt als Entwurf zum Testen offen.
- Das Demo-Lehrerkonto `demolehrer` erhält nun feste Konto-Voreinstellungen für normale Mitarbeitserfassung, Button-Schnellzugriff, Quick-Pick mit 7 Vorschlägen, kompakte kontrastreiche Eingaben, helles Theme und eingeblendete Gesetzeshinweise.
- Im Adminbereich wird eine aktive Demoinstallation sichtbar angezeigt und kann manuell zurückgesetzt werden.
- Demoinstallationen können im Adminbereich gelöscht werden, nachdem ein neues echtes Administrationskonto angelegt wurde.
- Für öffentliche Testseiten steht ein CLI-Reset-Skript zur Verfügung, das per Cron z. B. täglich einen frischen Demo-Datenstand erzeugen kann.
- Eine kurze Dokumentation beschreibt Installation, Reset und Entfernung der Demodaten.
- Eine temporäre `install_check.php` prüft PHP-Version, Extensions, Log-Schreibrechte, Lockfile-Schreibrechte und Datenbankverbindung mit gültigem Install-Token.

### Geändert

- Angemeldete Benutzer:innen sehen in einer Demoinstallation einen dezenten Hinweis, dass keine echten Schüler:innendaten erfasst werden sollen.
- Der Installer kann nun auf Webhosting-Umgebungen mit gültigem Einmal-Token ausgeführt werden; eine zusätzliche Localhost-Sperre ist optional über `install_local_only` aktivierbar.
- Installationsfehler bei Datenbank, Schema oder Lockfile werden nun explizit protokolliert und mit einem verständlicheren Hinweis angezeigt.
- `install.lock` wird nicht mehr stillschweigend ignoriert, sondern bei fehlenden Schreibrechten als Installationsfehler gemeldet.
- Bei zu alter PHP-Version erscheint nun früh ein klarer Hinweis, bevor weitere App-Dateien geladen werden.

### Korrigiert

- Qualitative Bereiche im Notenvorschlag der Abschlussbeurteilung werden nun feiner aus dem Eindrucksdurchschnitt abgeleitet, statt vor der Gewichtung pauschal auf ganze Noten wie `2` verdichtet zu werden.
- Durchgehend positive Mitarbeitseinträge mit ausreichender Datenbasis werden im Mitarbeitsnotenvorschlag nun angemessener als sehr positive Tendenz berücksichtigt.
- Das Demo-Standardpasswort erfüllt nun die aktuelle Passwortrichtlinie der App und blockiert die Demoinstallation nicht mehr.
- Der Demo-Reset ist bei vorhandenen Demo-Konten idempotent und aktualisiert `demoadmin`/`demolehrer`, statt an doppelten Benutzernamen abzubrechen.
- Der Demo-Reset repariert nun auch teilweise angelegte Demo-Stammdaten wie Schule, Schulform, Schuljahr, Klasse und Fächer, statt an Unique-Key-Konflikten abzubrechen.
- Demo-Schuljahre werden nun ausschließlich schulbezogen für die `Demoschule HLW` geführt; globale Schuljahres-Fallbacks werden beim Demo-Seed entfernt, damit die Klasse `2HLW` in Lehrer:innen-Menüs stabil erscheint.
- Lehrer:innen-Menüs und Auswertungsseiten verwenden den gewählten Schulkontext nun auch bei der Schuljahr- und Fächerauswahl.
- Dokumentation und Admin-Hinweis zur Demoinstallation zeigen das Demo-Passwort `DemoZugang47!`.
- Versionsnummer auf 1.78 erhöht.

## [1.77] - 2026-08-12

### Geändert

- Die Abschlussbeurteilung berücksichtigt bei der automatischen Zeitraum-Vorauswahl nun das im Adminbereich als aktuell markierte Schuljahr.
- Wenn ein neues Schuljahr bereits während der Ferien als aktuell gesetzt ist, wird für dieses Schuljahr das 1. Semester bzw. im Jahresmodell die Schulnachricht vorausgewählt.
- Die Konto-Seite trennt persönliche Einstellungen und Passwortänderung klarer; die Speichern-Tasten sind eindeutig beschriftet und die Einstellungen praxisnäher gruppiert.
- Smoke-Tests sichern den Ferienfall zwischen altem Schuljahrende und neuem Schuljahrbeginn ab.
- Versionsnummer auf 1.77 erhöht.

## [1.76] - 2026-08-11

### Geändert

- Hinweise zu kontoabhängigen Darstellungsoptionen verlinken nun direkt auf die passende Kontoeinstellung.
- Die Mitarbeitserfassung zeigt auch bei ausgeschalteter vereinfachter Eingabe einen direkten Hinweis zur Aktivierung im Konto.
- Das Feld `Kurze Beobachtung / Anlass` ist nun als Accordion dargestellt und beim Öffnen der vereinfachten Eingabe geschlossen.
- Wird ein Stundenkontext ausgewählt oder neu angelegt, übernimmt die Mitarbeitserfassung das Datum aus diesem Kontext und sperrt das spätere Datumsfeld gegen manuelle Änderung.
- Versionsnummer auf 1.76 erhöht.

## [1.74] - 2026-08-10

### Hinzugefügt

- Personenverwaltung kann nun getrennte Konten für Lehrkräfte und Administrator:innen anlegen.
- Administrator:innen können einer oder mehreren Schulen zugeordnet werden und erscheinen mit ihrer Rolle in der Personenübersicht.
- Picklisten für `Eindruck/Relevanz` enthalten nun eine explizit pflegbare Wertungsrichtung: positiv, neutral, negativ oder ohne Wertung.
- Neue Mitarbeitseinträge und besondere mündliche Leistungen speichern diese Wertungsrichtung als Momentaufnahme mit dem Eintrag.
- Die Gewichtung für Notenvorschläge wurde zur unverbindlichen `Orientierungsgewichtung` erweitert, inklusive fachtypabhängiger Presets für Schularbeitsfächer und Nicht-Schularbeitsfächer.
- Besondere mündliche und schriftliche Leistungsfeststellungen können optional mit einem Einzelgewicht von `0,5 x` bis `3 x` versehen werden.
- Der schriftliche Bereich unterstützt nun `Diktat` als eigenen Typ zusätzlich zu Schularbeit, Test und den bisherigen schriftlichen Arten.
- Idempotente Migration ergänzt die Wertungsrichtung bei bestehenden Picklisten und historischen Einträgen; konfliktträchtige Fälle wie `kaum nachweisbar` werden als negativ eingeordnet.
- Die Löschung einer noch unbenutzten Stunde aus der vereinfachten Mitarbeitserfassung wurde repariert und führt mit erhaltenem Klasse-Fach-Kontext zurück zur Erfassung.
- Lehrkräfte mit mehreren Schulzuordnungen können im Dashboard ihre Arbeitsschule wählen; Klassen, Fächer und Schnellzugriffe werden darauf beschränkt.
- Die Schulbezeichnung im Kopfbereich übernimmt nun die im Dashboard gewählte Arbeitsschule und bleibt als geprüfter Sitzungs-Kontext auf weiteren Lehrer:innenseiten sichtbar.
- Die Arbeitsbereich-Schule bleibt bei Navigation in andere Lehrer:innenmenüs und beim anschließenden Rücksprung zum Dashboard erhalten.
- Schulgebundene Administrator:innen werden nun konsequent auf ihre zugeordneten Schulen begrenzt; Administrationskonten ohne Schulzuordnung gelten als Superadministrator:innen.
- Administrator:innen können neue Schulen anlegen; schulgebundene Admins werden neu angelegten Schulen automatisch zugeordnet.
- Zusätzlicher Prüffall sichert die Schultrennung für Schulen, Klassen, Schüler:innen, Fächer, Kriterienvorschläge, Schuljahre, Zuweisungen, Sicherungen und Ereignisse ab.

### Geändert

- Lehrkraft- und Administrationsrolle bleiben pro Konto fest getrennt; für beide Aufgaben derselben Person sind bewusst zwei Konten mit unterschiedlichen Usernames erforderlich.
- Administrator:innen werden nicht als Lehrkräfte in Klassen-Fach-Zuweisungen angeboten und erhalten dadurch keine Erfassungsrechte.
- Das letzte aktive Administrationskonto und das eigene Administrationskonto sind vor dem Löschen geschützt.
- Der Menüpunkt heißt nun `Personen & Rollen`.
- Die pädagogische Einordnung nutzt die gespeicherte Wertungsrichtung zentral in Erfassung, Berichten und Notenvorschlägen; die Textbezeichnung dient nur noch als Rückfall für Altdaten.
- Negative Eindruckswerte bleiben bei formativ vorgeschlagenem Anlass als sichtbarer Konflikthinweis erhalten; sie werden nicht stillschweigend zu einer summativen Bewertung umgedeutet.
- Löschversuche für Stunden werden nun vollständig protokolliert; ein optional fehlgeschlagenes Ereignisprotokoll meldet nicht mehr fälschlich einen fehlgeschlagenen Löschvorgang.
- Die Gewichtung für Notenvorschläge verwendet nun dieselbe ruhige Kartenoptik wie die übrigen Bereiche der Lehrkräfteverwaltung.
- Bestehende individuelle Gewichtungen werden nicht automatisch durch neue Orientierungs-Presets ersetzt; Presets wirken nur nach bewusster Auswahl.
- Schulbezogene Adminbereiche filtern und validieren Schule, Schulform, Klasse, Fach, Schuljahr und Benutzerkonto nun serverseitig gegen die Schulzuordnung des angemeldeten Administrationskontos.
- Schulübergreifende Fach- und Benutzerzuordnungen werden bei Bearbeitung durch schulgebundene Admins nicht versehentlich entfernt.
- Versionsnummer auf 1.74 erhöht.

## [1.73] - 2026-08-10

### Geändert

- Schulauswahlen im Adminbereich sind farblich und inhaltlich klarer gegliedert: Die aktuell gewählte Schule bleibt direkt am Auswahlfeld sichtbar.
- Mehrfachauswahlen für Schulen und Schulformen verwenden nun moderne, farblich getrennte Auswahlkacheln mit eindeutiger Zuordnung.
- Schulbezogene Auswahlfelder bei Klassen, Zuweisungen, Schuljahren, Schuljahreswechsel, Sicherungen, Ereignissen, Fächern und Kriterien-Vorschlägen folgen einem einheitlichen Design.
- Versionsnummer auf 1.73 erhöht.

## [1.72] - 2026-08-09

### Hinzugefügt

- Zuweisungen von Lehrkraft, Klasse und Fach können im Adminbereich nun sicher beendet und bei Bedarf reaktiviert werden
- beendete Zuweisungen werden als historische Zuweisung mit Lesemodus geführt, damit die bisherige Lehrkraft Einträge, Auswertungen und PDFs weiter einsehen kann
- kompakte Übersicht vorhandener Dokumentationen je Zuweisung, einschließlich Mitarbeit, Stunden, besonderer mündlicher und schriftlicher Leistungen sowie Abschlussbeurteilungen
- automatisierter Prüffall für die datensichere Behandlung von Lehrer:innen-Zuweisungen
- Lehrkräfte können einer oder mehreren Schulen zugeordnet werden
- Fächer können gezielt einer oder mehreren Schulformen zugeordnet werden
- konkrete Schulformzuordnung für Kriterien-Vorschläge; Vorschläge können auch bewusst für alle Schulformen gelten
- schulbezogene Schuljahre und Semestertermine zusätzlich zu bestehenden globalen Schuljahren
- Schulfilter im Schuljahreswechsel-Assistenten, damit Klassenwechsel innerhalb einer Schule erfolgen
- schulbezogene ZIP-Sicherung mit den Klassen-, Zuordnungs- und Leistungsdaten einer ausgewählten Schule
- Schulfilter in der Ereignisauswertung; neue Ereignisse werden anhand ihrer Klasse automatisch einer Schule zugeordnet

### Geändert

- Zuweisungen ohne gespeicherte Kontextdaten können endgültig gelöscht werden
- Zuweisungen mit vorhandenen Dokumentationen werden nicht mehr gelöscht, sondern beendet; Leistungsdaten werden weder verschoben noch gelöscht
- neue oder nachträgliche Eingaben sind bei beendeten Zuweisungen serverseitig gesperrt, historische Listen und Berichte bleiben zugänglich
- aktive Arbeitsbereiche zeigen nur aktive Zuweisungen als neue Erfassungskombinationen
- neue oder reaktivierte Zuweisungen berücksichtigen die Schulzuordnung der Lehrkraft sowie die Schulform der Klasse und des Fachs; die Prüfung erfolgt auch serverseitig
- die Zuordnungsmaske zeigt nach Auswahl einer Lehrkraft nur deren Klassen und die dazu passenden Fächer an
- Klassen mit derselben Bezeichnung können in unterschiedlichen Schulformen eines Schuljahres geführt werden
- bestehende globale Schuljahre und Kriterien-Vorschläge bleiben erhalten und weiterhin nutzbar
- Kriterien-Vorschläge werden für Lehrkräfte nach den Schulformen ihrer zugewiesenen Klassen gefiltert
- Versionsnummer auf 1.72 erhöht

## [1.71] - 2026-07-05

### Geändert

- bisheriger Lehrerbereich in `Dashboard` umbenannt und als eindeutigen Startpunkt für Lehrkräfte geführt
- separate Dashboard-Auswahl zwischen Lehrerbereich und Auswertung entfernt
- allgemeine Auswertung als Kachel `Berichte & Auswertungen` in das Lehrer:innen-Dashboard integriert
- Hauptnavigation für Lehrkräfte vereinfacht: `Dashboard`, `Verwaltung`, `Konto`
- Schuljahreswechsel um den Modus `Abschlussklasse ohne Zielklasse` ergänzt
- Admin-Dashboard im Bereich `Stammdaten` um eine aufklappbare empfohlene Reihenfolge für den Schuljahreswechsel erweitert
- Klassenanlage deutlicher als Funktion für neue Einstiegsklassen ohne Vorgängerklasse beschrieben
- archivierte und ausgeschiedene Vorjahresklassen bleiben für berechtigte Lehrkräfte in lesenden Auswertungs- und Übersichtsbereichen sichtbar
- störende Verlassen-Warnung im Schuljahreswechsel-Assistenten entfernt
- Admin-Gesamtsicherung als gepackte ZIP-Sicherung mit optionalem Kennwortschutz umgesetzt
- Lehrkraft-Datensicherung für zugewiesene Klassen, Fächer, Schuljahre und Leistungsdaten als gepackten Export mit optionalem Kennwortschutz ergänzt
- Klassenübersicht zeigt bei Abschluss- und Archivklassen aktive und historische Schüler:innen getrennt, z. B. `0 aktiv / 24 historisch`
- Lehrer:innen-Handbuch an die neue Dashboard-Struktur angepasst
- Versionsnummer auf 1.71 erhöht

## [1.70] - 2026-06-20

### Geändert

- Gewichtung für Notenvorschläge in der Lehrer:innen-Verwaltung als standardmäßig geschlossenes Accordion dargestellt
- Statuskennzahlen der Notenübersicht als direkt anklickbare Filter umgesetzt
- Schüler:innennamen in der Notenübersicht direkt mit der passenden Einzelbeurteilung verknüpft
- doppelte ausgeschriebene Darstellung gespeicherter Noten entfernt; die Zahl im Notenkreis bleibt maßgeblich
- Notenübersicht verwendet nun den aktuellen gewichteten Gesamtnotenvorschlag statt eines veralteten oder missverständlichen Mitarbeit-Vorschlags
- Begriffe appweit in `Mitarbeitsnotenvorschlag` und gewichteten `Notenvorschlag` getrennt
- PDF-Notenübersicht priorisiert Status, Aktualisierung und gespeicherte Note vor dem abgeschwächten Notenvorschlag
- Beurteilungen und Vorschläge in der Einzelansicht einheitlich rechts oben positioniert
- Entscheidungsbereich der Abschlussbeurteilung auf eine kompakte Gegenüberstellung der drei Leistungsbereiche reduziert; Rechendetails sind aufklappbar
- Versionsnummer auf 1.70 erhöht

## [1.69] - 2026-06-19

### Hinzugefügt

- lehrkraftbezogene Gewichtung für Notenvorschläge je Schuljahr, Klasse und Fach
- pädagogische Standardgewichtung von 60 % Mitarbeit, 20 % besondere mündliche und 20 % besondere schriftliche Leistungsfeststellungen
- zusätzliche 40/60-Gewichtung von Schulnachricht und restlichem Schuljahr ausschließlich im Jahresmodell
- transparente Anzeige von Bereichswerten, wirksamen Gewichten, herausgerechneten Bereichen und Warnhinweisen
- rechtlich vorsichtiger Hinweisblock zur Gleichwertigkeit der Leistungsformen und zur alleinigen Verantwortung der Lehrkraft
- idempotente Datenbankmigration und automatisierte Prüffälle für die Gewichtungslogik

### Geändert

- zentrale Notenvorschlagslogik berücksichtigt qualitative Werte bei Mitarbeit und besonderen mündlichen Leistungen sowie Noten bei besonderen schriftlichen Leistungen
- fehlende Leistungsbereiche werden nicht als 0 gewertet; vorhandene Gewichte werden proportional normalisiert
- ausschließlich schriftliche Leistungen erzeugen nur einen nicht ausreichend abgesicherten Zwischenwert
- SOST und NOST bleiben semesterbezogen und erzeugen keinen regulären Jahresvorschlag aus beiden Semestern
- PDF-Berichte und gespeicherte Vorschlags-Snapshots dokumentieren die verwendete Berechnungsgrundlage
- Versionsnummer auf 1.69 erhöht

## [1.68] - 2026-06-19

### Hinzugefügt

- lehrkraftbezogene Notenübersicht über alle zugeordneten Klassen und Fächer eines Schuljahres
- Filter nach Schuljahr, Beurteilungszeitraum, Klasse, Fach und Bearbeitungsstand
- Gesamtfortschritt für finale Beurteilungen, Entwürfe und noch offene Beurteilungen
- direkter Wechsel von der Übersicht zur Abschlussbeurteilung einer einzelnen Schüler:in
- PDF-Gesamtbericht im A4-Querformat, gruppiert nach Klasse und Fach

### Geändert

- Jahresmodell und semestrierte Modelle verwenden in der Gesamtübersicht jeweils den fachlich passenden aktuellen Beurteilungszeitraum
- Lehrer:innen-Handbuch um die neue Notenübersicht und ihre Filterwirkung ergänzt
- Versionsnummer auf 1.68 erhöht

## [1.67] - 2026-06-17

### Hinzugefügt

- GitHub-Issue-Templates für Fehlermeldungen, Funktionswünsche und Dokumentationshinweise
- GitHub-Discussion-Templates für allgemeine Nachrichten, Ideen und Fragen
- Issue-Konfiguration mit Hinweis auf Discussions für allgemeine Rückmeldungen und auf die Security Policy für Sicherheitsmeldungen

### Geändert

- Versionsnummer auf 1.67 erhöht

## [1.66] - 2026-06-17

### Hinzugefügt

- In der Mitarbeitserfassung werden Schüler:innen, die in der ausgewählten Stunde bereits bewertet wurden, blasser dargestellt
- Direkt am Namen erscheint ein kompakter Zähler der vorhandenen Einträge, z. B. `(1)` oder `(2)`
- Ein kurzer Hinweis erklärt die blasse Darstellung nur dann, wenn bereits Bewertungen in der Stunde vorhanden sind

### Geändert

- Die Ermittlung vorhandener Stundeneinträge erfolgt gesammelt über eine gruppierte Datenbankabfrage statt je Schüler:in einzeln
- Versionsnummer auf 1.66 erhöht

## [1.65] - 2026-06-16

### Geändert

- Beurteilungslogik für das Jahresmodell fachlich korrigiert
- Im Jahresmodell werden nur noch „Schulnachricht festlegen“ und „Jahresbeurteilung festlegen“ angeboten
- Die Option „2. Semesterbeurteilung festlegen“ wird im Jahresmodell nicht mehr angezeigt
- SOST- und NOST-Semesterlogik bleiben unverändert
- PDF-Ausgabe der Abschlussbeurteilung verwendet im Jahresmodell „Schulnachricht“ statt „1. Semester“
- Versionsnummer auf 1.65 erhöht

### Migration

- Bestehende „2. Semesterbeurteilungen“ aus Jahresmodell-Klassen werden einmalig nach „Jahresbeurteilung“ kopiert, wenn dort noch kein Jahresdatensatz existiert
- Bereits vorhandene Jahresbeurteilungen werden nicht überschrieben
- Konfliktfälle mit vorhandener 2.-Semester- und Jahresbeurteilung werden als Event `migration_yearly_semester2_to_year_conflict` protokolliert

## [1.64] - 2026-06-10

### Hinzugefügt

- zentrale Sicherheitsheader für gerenderte App-Seiten
- datenbankgestützte Login-Ratenbegrenzung mit konfigurierbarer Fehlversuchsanzahl, Verzögerung und temporärer Sperre
- konfigurierbare Passwortregeln im Adminbereich
- Einmal-Token und Lock-Datei für `install.php`
- konfigurierbarer Log-Pfad außerhalb des Webroots
- Betriebsdokumentation zu Sicherheitsheadern, Installation, Nginx und Logdateien

### Geändert

- Passwortprüfung für Kontoänderung, Lehrkräfteanlage und Passwort-Reset vereinheitlicht
- `.DS_Store`, AppleDouble-Dateien und `install.lock` explizit vom Git-Tracking ausgeschlossen
- Versionsnummer auf 1.64 erhöht

## [1.63] - 2026-06-08

### Hinzugefügt

- Admin-Pflegebereich für Impressum und Datenschutzbestimmung mit einfachem HTML-Editor
- öffentliche Seiten für Impressum und Datenschutz über die Fußzeile
- Migration für längere HTML-Inhalte in globalen App-Einstellungen

### Geändert

- Versionsnummer auf 1.63 erhöht

## [1.62] - 2026-06-07

### Hinzugefügt

- erste öffentliche Projektvorbereitung für GitHub
- AGPL-3.0-Lizenzdatei
- Sicherheitsrichtlinie
- Datenschutzhinweis für Repository und Betrieb
- Changelog als Grundlage für künftige Releases

### Enthaltene Hauptfunktionen

- Rollen für Administration und Lehrkräfte
- Verwaltung von Schulen, Schulformen, Schuljahren, Semestern, Klassen, Fächern, Lehrkräften und Schüler:innen
- schuljahresbezogene Klassenzuordnungen und Schuljahreswechsel
- schnelle Mitarbeitserfassung mit Kriterien, Presets, Gruppen und vereinfachter Eingabe
- besondere mündliche Leistungsfeststellungen
- besondere schriftliche Leistungsfeststellungen mit differenzierten Leistungsarten
- Auswertungen pro Klasse, Fach und Zeitraum
- PDF-Berichte
- Abschlussbeurteilungen als Entwurf oder final gespeicherte pädagogische Entscheidung
- Lehrer:innen-Handbuch und Administrationsdokumentation

### Sicherheit und Datenschutz

- lokale Konfigurationsdateien, Logs, Runtime-Daten und Datenbankdateien sind vom Git-Tracking ausgeschlossen
- `config.example.php` dient als Vorlage ohne echte Zugangsdaten

[Unreleased]: https://github.com/chrismey-71/cool-grades/compare/v1.67...HEAD
[1.67]: https://github.com/chrismey-71/cool-grades/compare/v1.66...v1.67
[1.66]: https://github.com/chrismey-71/cool-grades/compare/v1.65...v1.66
[1.65]: https://github.com/chrismey-71/cool-grades/compare/v1.64...v1.65
[1.64]: https://github.com/chrismey-71/cool-grades/compare/v1.63...v1.64
[1.63]: https://github.com/chrismey-71/cool-grades/compare/v1.62...v1.63
[1.62]: https://github.com/chrismey-71/cool-grades/releases/tag/v1.62
