# Blueprint: Neues MCP-Werkzeug

Grundvorlage für jedes neue Werkzeug in diesem Bundle (Contao 5.3 LTS und 5.7 LTS,
`contao/core-bundle: ^5.3`).
Ablauf: Abschnitt 1 prüfen → Spezifikation (Abschnitt 8) ausfüllen und
freigeben lassen → bauen nach 2–6 → testen und veröffentlichen nach 7.

---

## 1. Vorprüfung (vor jeder Zeile Code)

- [ ] **Braucht es ein eigenes Werkzeug?** Reicht `record_list` / `record_get` /
      `record_save` mit `dca_describe`? Ein eigenes Werkzeug nur, wenn es
      Aufrufe, Tokens oder Risiko spart (mehrere Schritte, Kaskaden,
      Schutzmechanik).
- [ ] **Vorbild vorhanden?** Gibt es das Werkzeug in einem anderen
      Contao-MCP-Server (z. B. MCPhirsch), dessen Beschreibung lesen
      (Bedeutung, Randfälle, Rückgabe). Nach den Regeln dieses Bundles
      nachbauen, keinen Code übernehmen.
- [ ] **Lesend oder schreibend?** Schreibend ⇒ Abschnitt 5 vollständig.
- [ ] **Schutzentscheidungen berührt?** Sperrliste (`TableAccess`) und Löschen
      (nur `record_delete`, Schalter „Löschen erlauben“) nur bewusst ändern.
- [ ] **Code auf dem Server?** Werkzeuge, die ausführbaren Code ablegen
      (Templates schreiben), nur nach ausdrücklicher Entscheidung.
- [ ] **Beide Contao-Versionen?** Das Bundle unterstützt 5.3 und 5.7.
      Nutzt das Werkzeug etwas, das es erst ab 5.4 gibt, entweder für 5.3
      nachbilden oder abschalten (`isAvailable()`). Wird 5.3 dauerhaft zu
      aufwendig, steigt die Mindestversion auf `^5.7`.
      Contao 4.13 wird nicht unterstützt; neue Werkzeuge brauchen keine
      4.13-Zweige.

## 2. Gerüst und Namen

- Klasse `src/Tool/<Name>Tool.php`, erbt von `AbstractReadTool` oder
  `AbstractWriteTool` (beide setzen `ToolInterface` um). Anmeldung geschieht
  automatisch über das Tag `contao_claude.tool`; keine Attribute nötig.
- `__invoke()` mit benannten Parametern; die Namen müssen **genau** den
  Schlüsseln von `getInputSchema()` entsprechen (prüft `ToolContractTest`).
- **Werkzeugname:** `snake_case`, höchstens 64 Zeichen, Muster
  `<objekt>_<verb>` (`record_save`, `file_list`).
- **Parameter:** `camelCase` (`parentId`, `afterId`, `dryRun`).
- Fehler, die Claude sehen soll, als `Mcp\Exception\ToolCallException` werfen
  (kommen als `isError: true` an, nicht als Protokollfehler).
- Fachlogik nicht in die Werkzeugklasse, sondern in `src/Write/` bzw.
  `src/Data/`. Vorhandene Bausteine zuerst nutzen (Abschnitt 4).

## 3. Schema und Beschreibung (für Claude geschrieben)

**Beschreibung (Deutsch, mehr als 60 Zeichen, meist 2–5 Sätze):**
1. Was es tut, in Begriffen des Backends.
2. Wann verwenden – und wann stattdessen welches andere Werkzeug.
3. Wichtigste Regel oder Folge („Neues entsteht unveröffentlicht“,
   „Nur auf ausdrücklichen Wunsch des Benutzers verwenden“).

**Parameter:**
- Jeder mit deutscher `description` und Beispiel („etwa „tl_news““).
- IDs `type: integer`, `minimum: 1`; Auswahl immer als `enum`;
  Pflichtangaben in `required`.
- Wertformate wie `record_get` / `record_save` (siehe `ValueConverter`):
  Datum `JJJJ-MM-TT` bzw. `JJJJ-MM-TT HH:MM`, Dateien als Pfad,
  Checkboxen `true/false`, Mehrfachauswahl als Liste, HTML für Editorfelder.
- Positionen wie `record_save`: `position` = `end` | `start` | `after` mit `afterId`.

**Hinweise (Annotations):** kommen aus den Basisklassen. `destructive` nur,
wenn Daten entfernt oder überschrieben werden (`isDestructive()`
überschreiben und die Liste in `ToolContractTest` ergänzen).

**Rückgabe:**
- Schreibend: über `ResultBuilder` (Datensatz wie `record_get` und Link ins
  Backend), damit Claude ohne zweites Lesen prüfen kann.
- Lesend: über `RecordFormatter` (UUID → `{uuid, path}`, ISO-8601,
  serialisiert → Liste/Objekt, Contao-Ersatzzeichen zurückgewandelt).
- Kaskaden und Mengen immer als Zahl melden, damit Überraschungen sichtbar sind.
- Fehlermeldungen handlungsleitend: was fehlt, welches Werkzeug hilft,
  bei ungültigen Feldern die erlaubten nennen.

## 4. Vorhandene Bausteine

| Baustein | Aufgabe |
|---|---|
| `Data/TableAccess` | Sperrliste, Modulrecht, Datensatzrecht (SQL-Bedingung), lesbare/sichtbare Felder |
| `Data/PaletteResolver` | Felder der Palette je Typ |
| `Data/RecordFormatter` | Ausgabe lesbar machen |
| `Data/ContentUrls`, `ContentElements` | Adressen, Elementtypen |
| `Write/RecordWriter` | Anlegen, Ändern, Verstecken, Löschen, Wiederherstellen in drei Schichten (Prüfung → Contao → Protokoll), in einer Transaktion |
| `Write/WriteDataContainer` | ferngesteuertes `DC_Table`: Callbacks, Widgets, Voter, Versionen, Cache-Tags; heute `create`, `edit`/`save`, `restoreVersion`, `delete` – **kein `cut`/`copy`** |
| `Write/BackendEnvironment` | Anfrage als Backend-Aktion: GET/POST, Sitzung im Speicher, Request-Token (Altlast 4.13) |
| `Write/CapturedRedirect` | Weiterleitungen von `DC_Table` abfangen |
| `Write/ValueConverter` | Werte von Claude → Formularschreibweise |
| `Write/ReferenceFinder` | Verweise vor dem Löschen (Insert-Tags, `jumpTo`, Einbindungen, Kinddatensätze) |
| `Write/FileWriter`, `FileOrganizer` | Hochladen, Metadaten, Verschieben (UUID bleibt) |
| `Write/AuditLog` | Protokoll in `tl_claude_log` (nie Inhalte) |
| `Write/ResultBuilder` | Antwort schreibender Werkzeuge |

Fehlt eine Fähigkeit (z. B. `cut`/`copy`), den Baustein erweitern statt im
Werkzeug daran vorbei zu bauen.

## 5. Sicherheit und Schreibweg

**Immer, auch lesend:**
- Rechte über `TableAccess` (Sperrliste gilt auch für Administratoren,
  Modulrecht, Datensatzrecht, Feldfreigaben).
- Dateien nur innerhalb der Dateifreigaben (`tl_user.filemounts` sind UUIDs).
- Treffer ohne Leserecht nicht ausgeben, höchstens als anonymer Zähler.
- SQL nur über Doctrine DBAL mit Parametern; `LIKE`-Muster escapen (`%`, `_`).

**Zusätzlich schreibend:**
- `AbstractWriteTool`: Scope `contao:write`, nur sichtbar bei freigegebenem Schreiben.
- Schreiben über `RecordWriter` / `WriteDataContainer`, nie rohes SQL an
  Contao vorbei. Ausnahme nur mit Begründung in der Spezifikation (z. B.
  Sortierung, die Contao selbst nicht versioniert), dann mit Transaktion
  und Zeilensperren.
- Neu Angelegtes und Kopiertes ist **unveröffentlicht**; Veröffentlichen nur
  über `publish_toggle`.
- Rechte an **Quelle und Ziel** prüfen (Verschieben, Kopieren, Umhängen).
- Zyklen verhindern (Seite unter eigenen Teilbaum, Element in sich selbst).
- Wächter bei riskanten Änderungen: `dryRun` (Vorschau ohne Schreiben)
  und/oder erwartete Trefferzahl; bei Abweichung nichts schreiben.
- Jeder Versuch, auch abgewiesene, ins `AuditLog`.
- Löschen nicht in neuen Werkzeugen, nur über `record_delete`.

## 6. Contao-Fallstricke (Prüfliste)

- `ptable` bei `tl_content` (Artikel, Nachrichten, Termine, verschachtelte Elemente).
- `sorting`-Lücken (Schritt 128; bei Erschöpfung Geschwister neu nummerieren).
- `doNotCopy`-Felder, neuer Alias, Startseite (`fallback`, `dns` eindeutig).
- Binäre UUIDs (`singleSRC`, `multiSRC`, `orderSRC`) und serialisierte
  Felder (`tl_layout.modules`).
- `tl_files` kennt nur synchronisierte Dateien.
- Gespeicherte Texte enthalten Contaos Ersatzschreibweisen (`[nbsp]` …);
  Suchen gegen den Rohwert, Ausgabe über `RecordFormatter`.
- Caches und Verlauf (`tl_version`, `tl_log`, `tl_undo`, `tl_search`,
  `tl_claude_log`) nie als „Verwendung“ werten.
- Eigene Rechte von Erweiterungen stecken in deren `onload_callback`;
  `TableAccess` kennt dort nur Sperrliste und Modulrecht.
- Frontend-Rendering in Unteranfragen: globalen Zustand (`$GLOBALS['objPage']`,
  `TL_LANG`, Token, `Environment`) sichern und im `finally` wiederherstellen.

## 7. Tests, Prüfstand, Doku, Veröffentlichung

- [ ] `tests/Tool/ToolContractTest.php`: Werkzeug in `testAllToolsPresent`
      aufnehmen; bei `destructive` die Liste in `testMetadata` ergänzen.
- [ ] Eigene Unit-Tests: Erfolg, jede Fehlermeldung, Rechte verweigert,
      Sperrliste, Wächter.
- [ ] Wo sich 5.3 und 5.7 unterscheiden: auf beiden prüfen.
- [ ] Prüfstand (`pruefstand/`): Daten in `testdaten.php`, Proben in
      `mcp-probe.php`, bei Schreibrechten `schreib-probe*.php`.
- [ ] Alle Tests grün, dann Live-Probe auf einer Testinstallation
      (`composer require thuer-it/contao-claude-bundle:dev-<branch>`).
- [ ] README (Abschnitt „Werkzeuge“) und CHANGELOG unter „Unveröffentlicht“.
- [ ] Eigener Branch je Werkzeug; Merge nach Live-Probe; neues Werkzeug = Minor-Version.

## 8. Spezifikation je Werkzeug (Vorlage)

```
### `<werkzeug_name>`
Typ:            lesend | schreibend (contao:write)
Zweck:          <1 Satz, Begriffe des Backends>
Wann nicht:     <stattdessen Werkzeug X>
Tabellen:       <unterstützte Tabellen>
Parameter:      <name> (<typ>, Pflicht/optional, Vorgabe) – <Beschreibung>
Rückgabe:       { … }
Rechte:         <Prüfungen, Quelle/Ziel>
Schreibweg:     RecordWriter | WriteDataContainer (erweitert um …) | DBAL (Begründung)
Bausteine:      <genutzt / zu erweitern>
Wächter:        dryRun / erwartete Trefferzahl / –
Randfälle:      <aus Abschnitt 6>
Vorbild:        <Werkzeug> – übernommen: … / bewusst anders: …
Tests:          <Fälle>
```

## 9. Start-Prompt für einen neuen Chat

> „Wir bauen das Werkzeug `<name>` für `thuer-it/contao-claude-bundle` nach
> `docs/TOOL-BLUEPRINT.md`. Hänge das Repo mit add_repo (access: push) an.
> Lies zuerst die Werkzeuge `<ähnliche>` und die Bausteine aus Abschnitt 4,
> fülle die Spezifikation (Abschnitt 8) aus und warte auf meine Freigabe,
> bevor du Code schreibst.“

---

## Anhang: geplante Werkzeuge (Kurznotizen)

- `entity_move`: `position` `start|end|before|after`, optional neuer
  Elterndatensatz; Zyklusprüfung; Contao versioniert Sortierung nicht.
- `entity_duplicate`: Feldwerte für die Kopie gleich mitgeben (z. B. Titel)
  spart einen Aufruf; Zahl der kopierten Datensätze melden; Archive und
  Kalender kopieren alle Einträge. Braucht `copy` in `WriteDataContainer`.
- `usage_find`: `ReferenceFinder` erweitern um Dateifelder, Insert-Tags mit
  Alias, Dateiinhalte (SCSS `@import`, CSS `url()`) und Templates; je
  Treffer die Bindungsart (`uuid|path|name|id`), damit Umbenennen und
  Löschen unterschieden werden.
- `files_search`: Glob mit `**` und `{a,b}`; ohne `/` nur Dateiname in
  jeder Tiefe; über `tl_files`, Hinweis auf nicht synchronisierte Dateien.
- `entity_field_patch`: alter/neuer Text (leer = löschen), erwartete
  Trefferzahl, `dryRun`; Schreiben über `RecordWriter`.
