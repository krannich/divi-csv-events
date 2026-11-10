# Kalender-Abo (iCal und Google), Design

Stand: 2026-11-10, Zielversion 1.8.0

## Zweck und Warum

Besucher (beim Schützenverein Schneverdingen: die Mitglieder) sollen die Termine des Moduls mit einem Tipp in ihren eigenen Kalender übernehmen können, auf iPhone/Mac, in Outlook und in Google Kalender. Entschieden wurde mit Dennis: **Abonnieren statt einmaliger Download.** Ein Abo bleibt aktuell, wenn die CSV geändert wird. Ein Download veraltet und erzeugt beim erneuten Import Dubletten.

Erfolg: Ein Mitglied tippt auf „Kalender abonnieren“ bzw. „Google Kalender“, bestätigt einen Dialog, und die Vereinstermine stehen dauerhaft und aktuell im eigenen Kalender.

## Ziele

- Öffentliche iCalendar-Adresse (`text/calendar`, RFC 5545) pro Modul-Instanz, die das Plugin selbst ausliefert.
- Zwei Buttons im Frontend, per Option einblendbar:
  - **„Kalender abonnieren“**: Link auf die Feed-Adresse mit `webcal://` (öffnet den Abo-Dialog in Apple Kalender, Outlook und den meisten Kalender-Apps).
  - **„Google Kalender“**: Link auf `https://calendar.google.com/calendar/render?cid=<url-kodierte webcal-Adresse>`, öffnet Google Kalender mit „Kalender hinzufügen?“.
- Funktioniert in **beiden** Quellmodi (CSV-Datei und eingefügter Text), weil das Plugin für den Divi Marketplace gedacht ist.

## Nicht-Ziele

- Kein einzelner .ics-Download-Button (bewusst weggelassen, um die Leiste übersichtlich zu halten).
- Kein „einzelnen Termin zum Kalender hinzufügen“ pro Event.
- Keine Anpassung der Google-Aktualisierungsrate (Google holt abonnierte Feeds nach eigenem Takt, etwa alle 12–24 h; das ist hinzunehmen und wird in der Feldbeschreibung erwähnt).

## Anti-Ziele

- Keine Dubletten oder „springenden“ Termine bei Aktualisierung: UIDs müssen stabil sein.
- Keine Preisgabe von Inhalten, die nicht ohnehin öffentlich auf der Seite stehen (Paste-Mode-Feed nur für veröffentlichte, nicht passwortgeschützte Beiträge).
- Kein Bruch bestehender Seiten: Default der neuen Option ist aus, bestehendes Markup/CSS der Druck-Leiste bleibt kompatibel.
- Keine externen Requests, kein Tracking (Projektgrundsatz).

## Verhalten

### Feed-Inhalt

- Der Feed enthält **alle Termine ab dem 1. des aktuellen Monats** (WP-Zeitzone), unabhängig von Zeitraum-Filter, `count` und `showPast` des Moduls, denn der Filter betrifft nur die Bildschirmansicht. Mehrtägige Termine zählen, wenn ihr Ende (`end_date`, sonst `date`) in oder nach diesem Monat liegt. So bleiben Termine der letzten Wochen im Kalender der Mitglieder, und am Monatswechsel fallen die alten weg. *(Entscheidung Dennis)*
- Keine Begrenzung der Anzahl.
- Zeitzone: WordPress-Zeitzone (`wp_timezone()`), wie bei `SchemaBuilder`.
- Abbildung CSV → VEVENT:
  - Ohne Uhrzeit: ganztägig (`DTSTART;VALUE=DATE`), `DTEND;VALUE=DATE` = (Enddatum oder Datum) + 1 Tag (exklusiv).
  - Mit Startzeit: `DTSTART` mit Zeit; Ende aus `end_time`, sonst Fallback-Dauer wie in `SchemaBuilder` (3 h). Mit `end_date` und Zeiten: Start am `date`, Ende am `end_date`.
  - `SUMMARY` = Titel, `LOCATION` = Ort, bei vorhandener Adresse „Ort, Adresse“, `DESCRIPTION` = Beschreibung (plus Link als Text, falls vorhanden), `URL` = Link.
  - `UID`: stabil aus Datum + Titel (+ Startzeit) gehasht, plus `@<Host der Seite>`. Ändert sich der Titel, entsteht ein neuer Termin und der alte verschwindet beim nächsten Abruf. Das ist akzeptabel, weil der Feed immer vollständig ersetzt wird. Identische Zeilen (gleiches Datum, gleicher Titel, gleiche Startzeit) bekommen ab dem zweiten Vorkommen ein Suffix `-2`, `-3` … *(Entscheidung Claude)*
  - `DTSTAMP` ist **stabil**, nicht die Abrufzeit, damit Clients nicht bei jedem Abruf alle Termine als geändert ansehen. Der Wert wird `IcsBuilder` als Parameter übergeben: im File-Mode `post_modified_gmt` des CSV-Attachments, im Paste-Mode `post_modified_gmt` des Beitrags. `IcsBuilder` bleibt damit deterministisch testbar. *(Entscheidung Claude)*
- Kalender-Kopf: `X-WR-CALNAME` = Modul-Überschrift, falls gesetzt, sonst Seitentitel (`get_bloginfo('name')`). `X-WR-TIMEZONE` = WP-Zeitzone. `REFRESH-INTERVAL;VALUE=DURATION:PT6H` und `X-PUBLISHED-TTL:PT6H` als Hinweis an Clients.
- Text-Escaping nach RFC 5545 (`\\`, `;`, `,`, Zeilenumbrüche als `\n`), Zeilen auf 75 Oktette falten, CRLF-Zeilenenden.

### Feed-Adresse

Neue öffentliche REST-Route `GET /divi-csv-events/v1/ics`, ausgeliefert mit `Content-Type: text/calendar; charset=utf-8` (nicht als JSON). Die Basis-URL kommt aus `rest_url()`, damit Seiten ohne Pretty Permalinks (`?rest_route=`) funktionieren.

- **File-Mode:** `?csv_url=<Media-Library-URL>`, gleiche Validierung wie die bestehende GET-Route (`validate_csv_url`: nur `.csv`, nur Media Library).
- **Paste-Mode:** `?post_id=<ID>&n=<Index>`. `n` ist die Position (0, 1, …) unter den `dcsve/csv-events`-Blöcken im Paste-Mode in diesem Beitrag, in Dokumentreihenfolge, rekursiv durch `innerBlocks` (Sections, Rows, Columns). Die Route lädt den Beitrag, prüft: veröffentlicht (`publish`), kein Passwort, öffentlicher Post-Type. Dann `parse_blocks()` auf `post_content` und nimmt den `n`-ten Paste-Block. *(Entscheidung Claude)*
  - Warum Index statt Inhalts-Hash: Die Adresse bleibt gültig, wenn der Redakteur Termine ändert. Das ist der Normalfall bei einem Abo. Sie bricht nur, wenn Module auf der Seite umsortiert oder entfernt werden, und das ist selten.
  - Kein Salt oder Geheimschlüssel nötig: Im Paste-Mode steht heute schon die **ungefilterte** Terminliste als `.dcsve-data` im Seiten-HTML (siehe `RenderCallbackTrait.php`), der Feed legt also nichts offen, was nicht schon öffentlich ist. Ebenso im File-Mode: Die CSV liegt öffentlich in `uploads`, und die bestehende GET-Route liefert sie schon aus.
  - Beim Rendern ermittelt das Modul seinen Index, indem es die Blöcke des aktuellen Beitrags (`get_the_ID()`) parst und den ersten Paste-Block mit identischem `csv_content` sucht. Das Ergebnis von `parse_blocks` wird pro Request statisch zwischengespeichert. Findet es sich nicht (Theme-Builder-Layout, Bibliotheks-Element, sonstiger Fremdkontext), rendert es **keine** Abo-Buttons.
- Fehler (ungültige Parameter, Beitrag nicht öffentlich, kein Block gefunden, CSV-Fehler) → passender HTTP-Status mit kurzer Textmeldung, kein JSON-Zwang.
- Parsen über `CsvParser::parseUrl`/`parseString` mit `period=all`, `count=0`, `show_past=true`, damit der bestehende 5-Minuten-Transient greift, danach Monatsfilter (s. o.). Zusätzlich wird die fertige ICS-Ausgabe 5 Minuten als Transient zwischengespeichert, Schlüssel aus den Request-Parametern und dem aktuellen Monat, weil Kalender-Clients regelmäßig abfragen. *(Entscheidung Claude)*

Bekannte Grenze: Paste-Mode-Module in Divi-Theme-Builder-Layouts oder anderen Orten außerhalb von `post_content` bekommen keinen Feed, siehe oben. File-Mode funktioniert überall. *(Entscheidung Claude)*

### Buttons und Platzierung

- Neue Option in `eventSettings`, Display-Gruppe neben den Druck-Optionen: **`showSubscribe`** („Show Calendar Subscription“, on/off, Default `off`). Die Feldbeschreibung erwähnt die Google-Verzögerung.
- Die Buttons erscheinen **immer unten** in der Leiste nach dem Content-Container, wo heute der untere Druck-Button sitzt, und zwar **neben** dem Druck-Button, falls der unten angezeigt wird (`printPosition` bottom/both). Steht der Druck-Button nur oben oder ist aus, enthält die untere Leiste nur die beiden Abo-Buttons.
- Reihenfolge: Drucken, Kalender abonnieren, Google Kalender.
- Markup: Die untere Leiste behält die Klasse `dcsve_csv_events__print dcsve_csv_events__print--bottom` (Kompatibilität mit vorhandenem Custom CSS). Die Abo-Buttons sind `<a>`-Elemente mit `dcsve_csv_events__btn` plus `__btn-subscribe` bzw. `__btn-google`, damit sie wie die bestehenden Buttons aussehen. Ob die Leiste zusätzlich eine neutralere Klasse (z. B. `__actions`) bekommt, entscheidet der Builder. Google-Link mit `target="_blank" rel="noopener noreferrer"`, webcal-Link ohne.
- Beschriftungen als deutsche Quellstrings hinter `__()`: „Kalender abonnieren“, „Google Kalender“. Keine eigenen Label-Felder im Modul.
- Ohne gültige Quelle (CSV-Fehler, keine Quelle, Theme-Builder-Paste-Fall) werden keine Abo-Buttons gerendert.

### Drei Renderer

- `RenderCallbackTrait.php`: Buttons rendern, Feed-URL bauen (Post-ID über `get_the_ID()` im Paste-Mode).
- `edit.tsx`: Buttons als `<span>` in der Builder-Preview zeigen (wie der Druck-Button), ohne Link.
- `frontend.js`: Die untere Leiste liegt außerhalb des Content-Containers und wird beim Filter-Rerender nicht angefasst. Hier ist keine Änderung nötig, außer sie stellt sich beim Bauen als nötig heraus.
- Option auch in `module-default-render-attributes.json` und `types.ts` nachziehen (Projektkonvention).

## Technische Rahmenbedingungen

- PHP 8.0, WP 6.4, Divi 5.0. Namespace `DiviCsvEvents`, `includes/` mit 4 Spaces.
- Hinweis: Die Feed-Adresse (Routenname, Parameter, UID-Schema) ist nach dem ersten Release ein fester Vertrag. Spätere Änderungen brechen bestehende Abos.
- Die ICS-Erzeugung als reine Klasse `includes/IcsBuilder.php` (analog `SchemaBuilder`: Events, Kalendername, Host, `DTSTAMP` und `\DateTimeZone` rein, String raus; der Monatsfilter mit einem übergebenen „heute“ ebenfalls rein und testbar), damit sie mit PHPUnit ohne WordPress testbar ist. Tests in `tests/phpunit/unit/IcsBuilderTest.php`: ganztägig, mit Zeit, mehrtägig, Escaping, Faltung, stabile UID.
- Neue Strings in `.pot`/`.po`/`.mo` nachziehen. Version auf 1.8.0 an allen drei Stellen.
- Doku: `docs/architektur.md` (Feed, Route, Buttons) und ggf. `docs/dateien.md` ergänzen.

## Dem Builder überlassen

- Genauer UID-Hash.
- Ob zusätzlich zu `X-WR-TIMEZONE` ein `VTIMEZONE`-Block ausgegeben wird oder Zeiten mit `TZID` stehen. Google und Apple müssen die Uhrzeit korrekt anzeigen (Prüfung mit der WP-Zeitzone Europe/Berlin über Sommer-/Winterzeit).
- Wie die REST-Antwort als Rohtext ausgeliefert wird (z. B. `rest_pre_serve_request` oder direktes Ausgeben im Callback).
- Feinheiten der Button-Optik, solange sie zu den vorhandenen Buttons passt.
