# Kalender-Abo (iCal und Google) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Das Modul bekommt eine öffentliche iCalendar-Feed-Adresse und, per Option, zwei Buttons „Kalender abonnieren“ (webcal) und „Google Kalender“ unten neben dem Druck-Button.

**Architecture:** Eine reine Klasse `IcsBuilder` erzeugt den ICS-Text und die Links (unit-testbar ohne WordPress). `IcsFeed` kapselt alles WordPress-Abhängige: Block-Suche im Paste-Mode, Feed-URLs und den REST-Callback `GET divi-csv-events/v1/ics`, der `text/calendar` roh ausliefert. `RenderCallbackTrait.php` und `edit.tsx` rendern die Buttons. `frontend.js` bleibt unverändert, weil die untere Leiste außerhalb des neu gerenderten Content-Containers liegt.

**Tech Stack:** PHP 8.0, WordPress 6.4 REST API, Divi 5 Module (module.json, React/TS im Builder), PHPUnit 9 ohne WordPress, SCSS, gettext (`msgfmt`).

**Spec:** `docs/superpowers/specs/2026-11-10-calendar-subscription-design.md`

## Global Constraints

- Minimum WP 6.4, PHP 8.0, Divi 5.0, Node 18. Keine neuen Composer- oder npm-Abhängigkeiten.
- Namespace `DiviCsvEvents\Includes`, Dateien in `includes/` mit 4 Spaces; Modul-Traits mit Tabs (WPCS).
- Alle Ausgaben escapen, alle sichtbaren Strings über `__()` mit Text Domain `divi-csv-events`. Frontend-Quellstrings deutsch, module.json-Labels englisch.
- CSS-Klassen BEM-artig `dcsve_csv_events__*`, kein `!important`.
- Keine externen Requests, kein Tracking.
- Neue Option heißt `showSubscribe`, Default `"off"`, Label „Show Calendar Subscription“.
- Button-Texte exakt: „Kalender abonnieren“, „Google Kalender“ (en_US: „Subscribe to Calendar“, „Google Calendar“).
- Feed: Termine ab dem 1. des aktuellen Monats (WP-Zeitzone), mehrtägige zählen nach letztem Tag; `REFRESH-INTERVAL;VALUE=DURATION:PT6H`, `X-PUBLISHED-TTL:PT6H`.
- Google-Link: `https://calendar.google.com/calendar/render?cid=` + `rawurlencode(<webcal-URL>)`.
- Die Feed-URL ist nach dem Release ein fester Vertrag: Route `divi-csv-events/v1/ics`, Parameter `csv_url` | `post_id` + `n`, optional `name`.
- Version 1.8.0 an allen drei Stellen (`package.json`, Plugin-Header, `DCSVE_VERSION`).
- Arbeit auf Branch `feature/calendar-subscription`, nicht auf `main`. Kein Release, kein Tag.

## Entscheidungen dieses Plans (über die Spec hinaus)

- **Zeiten in UTC** (`DTSTART:20261205T160000Z`), kein `VTIMEZONE`. Das ist RFC-konform, wird von Google, Apple und Outlook korrekt in Ortszeit angezeigt und funktioniert auch, wenn WordPress nur einen Offset wie `+01:00` statt eines Zonennamens hat. `X-WR-TIMEZONE` nur, wenn `$tz->getName()` ein Zonenname ist (enthält `/`).
- **Kalendername:** optionaler Query-Parameter `name` (die Modul-Überschrift, beim Rendern angehängt), `sanitize_text_field`, max. 100 Zeichen; leer → `get_bloginfo('name')`. Gleich für beide Modi.
- **Ende ohne Endzeit bei mehrtägigen Terminen mit Startzeit:** `DTEND` = `end_date` zur Startzeit + 3 h (dieselbe Fallback-Dauer wie `SchemaBuilder`), damit DTSTART und DTEND denselben Wertetyp haben.
- **Uhrzeit, die nicht `HH:MM` ist** (z. B. „abends“; `CsvParser` legt sie als `start_time` ab): ganztägig, Rohtext als erste Zeile der `DESCRIPTION`.
- **Rohausgabe:** Der REST-Callback gibt eine `WP_REST_Response` mit dem ICS-String und dem Header `Content-Type: text/calendar; charset=utf-8` zurück. Ein Filter `rest_pre_serve_request` gibt für diese Route `$result->get_data()` unverändert aus und liefert `true`. Die Header hat `WP_REST_Server` zu diesem Zeitpunkt bereits gesendet. Fehler laufen genauso, nur mit `text/plain`.
- **Paste-Mode-Blöcke mit leerem `csv_content` zählen nicht** beim Index `n` (sie rendern auch nichts).
- **Buttons nur bei öffentlichem Beitrag:** Im Paste-Mode werden sie nur gerendert, wenn der Beitrag `publish` und ohne Passwort ist (sonst würde der Feed mit 404 antworten, z. B. in der Vorschau eines Entwurfs).

## Review Focus

1. **Divi-Speicherformat weicht ab:** Liegt `csvContent` im `post_content` anders als in `$attrs` des Render-Callbacks (z. B. andere Escapes), findet `paste_index()` den eigenen Block nicht und die Buttons fehlen stillschweigend. → Task 2, Step 7: im Playground mit echtem Divi prüfen.
2. **Zwei Module mit identischem eingefügtem Text auf einer Seite:** Beide bekommen Index 0. Das ist harmlos, weil der Feed derselbe ist. → Test `test_find_paste_blocks_keeps_document_order_and_duplicates` in Task 2.
3. **Zeitumstellung:** Ein Termin am Tag der Umstellung (2026-10-25, 10:00 Berlin) muss `090000Z` ergeben, nicht `080000Z` (um 10 Uhr gilt schon wieder UTC+1). → Test `test_timed_event_on_dst_change_day` in Task 1.
4. **Lange Zeilen mit Umlauten:** Die Faltung darf kein Mehrbyte-Zeichen zerschneiden. → Test `test_folding_never_splits_multibyte_characters` in Task 1.
5. **Seiten ohne Pretty Permalinks:** Die Feed-URL enthält `?rest_route=…`, weitere Parameter müssen mit `&` angehängt werden, und der webcal-/Google-Link muss das überleben. → Task 2, Step 6 (Playground hat keine Pretty Permalinks) und `test_google_url_encodes_query_string` in Task 1.

---

### Task 1: `IcsBuilder` (reine ICS-Erzeugung und Links)

**Files:**
- Create: `includes/IcsBuilder.php`
- Test: `tests/phpunit/unit/IcsBuilderTest.php`

**Interfaces:**
- Consumes: Event-Arrays aus `CsvParser::parseCsvText()` mit den Schlüsseln `date, time, start_time, end_time, title, location, description, address, end_date, link` (alle Strings, `end_date`/`link` evtl. `''`).
- Produces:
  - `IcsBuilder::build( array $events, string $calendar_name, string $host, \DateTimeZone $tz, \DateTimeImmutable $dtstamp ): string`: kompletter VCALENDAR-Text, CRLF, gefaltet.
  - `IcsBuilder::filter_from_month( array $events, string $today ): array`: `$today` als `Y-m-d`; behält Events, deren letzter Tag (`end_date` sonst `date`) ≥ erster Tag des Monats von `$today` ist; reindiziert.
  - `IcsBuilder::webcal_url( string $url ): string`: ersetzt `http://` bzw. `https://` am Anfang durch `webcal://`.
  - `IcsBuilder::google_url( string $feed_url ): string`: `'https://calendar.google.com/calendar/render?cid=' . rawurlencode( self::webcal_url( $feed_url ) )`.

- [ ] **Step 1: Failing tests schreiben**

Testklasse `DiviCsvEvents\Tests\Unit\IcsBuilderTest` nach dem Muster von `SchemaBuilderTest` (Berlin-Zeitzone im `setUp`, Helper `event( array $overrides )` mit allen zehn Schlüsseln, Default `date '2026-12-05'`, `title 'Königsschießen'`, Rest `''`). Helper `build( array $events ): string` ruft `IcsBuilder::build( $events, 'Termine', 'example.org', $this->berlin, new \DateTimeImmutable( '2026-11-01 08:00:00', new \DateTimeZone( 'UTC' ) ) )` auf. Helper `unfold( string $ics ): array` ersetzt `"\r\n "` durch `''` und splittet an `"\r\n"`.

Tests und Assertions (Zeilen jeweils aus `unfold()`):
- `test_empty_events_still_valid_calendar`: beginnt mit `BEGIN:VCALENDAR`, endet mit `END:VCALENDAR\r\n`, enthält `VERSION:2.0`, eine `PRODID:`-Zeile, `CALSCALE:GREGORIAN`, kein `BEGIN:VEVENT`.
- `test_header_contains_name_timezone_and_refresh`: enthält `X-WR-CALNAME:Termine`, `X-WR-TIMEZONE:Europe/Berlin`, `REFRESH-INTERVAL;VALUE=DURATION:PT6H`, `X-PUBLISHED-TTL:PT6H`.
- `test_offset_timezone_omits_x_wr_timezone`: mit `new \DateTimeZone( '+01:00' )` keine Zeile, die mit `X-WR-TIMEZONE` beginnt.
- `test_all_day_event_uses_date_values`: `DTSTART;VALUE=DATE:20261205`, `DTEND;VALUE=DATE:20261206`.
- `test_multi_day_all_day_end_is_exclusive`: `end_date '2026-12-07'` → `DTEND;VALUE=DATE:20261208`.
- `test_timed_event_without_end_gets_three_hours_in_utc`: `start_time '17:00'` → `DTSTART:20261205T160000Z`, `DTEND:20261205T190000Z`.
- `test_timed_event_summer_time`: `date '2026-07-04'`, `10:00`–`12:00` → `DTSTART:20260704T080000Z`, `DTEND:20260704T100000Z`.
- `test_timed_event_on_dst_change_day`: `date '2026-10-25'`, `start_time '10:00'` → `DTSTART:20261025T090000Z`.
- `test_overnight_end_rolls_to_next_day`: `22:00`–`02:00` am 2026-12-05 → `DTEND:20261206T010000Z`.
- `test_multi_day_with_times`: `date '2026-07-04'`, `10:00`–`16:00`, `end_date '2026-07-05'` → `DTEND:20260705T140000Z`.
- `test_multi_day_with_start_time_only_ends_three_hours_after_start_on_end_date`: `start_time '10:00'`, `end_date '2026-12-06'` → `DTEND:20261206T120000Z`.
- `test_non_hhmm_time_is_all_day_and_kept_in_description`: `time 'abends'`, `start_time 'abends'`, `description 'Mit Essen'` → `DTSTART;VALUE=DATE:20261205` und `DESCRIPTION:abends\nMit Essen` (wörtlich Backslash-n).
- `test_location_combines_location_and_address`: `location 'Schützenhaus'`, `address 'Am Wald 1, Schneverdingen'` → `LOCATION:Schützenhaus\, Am Wald 1\, Schneverdingen`; nur Adresse → nur die Adresse.
- `test_link_sets_url_and_is_appended_to_description`: `link 'https://example.org/a'`, `description 'Info'` → `URL:https://example.org/a`, `DESCRIPTION:Info\n\nhttps://example.org/a`.
- `test_text_escaping`: `title "A, B; C\\D"` → `SUMMARY:A\, B\; C\\D`; `description "Zeile1\nZeile2"` → `DESCRIPTION:Zeile1\nZeile2` (wörtlich Backslash-n, keine echte Zeilenumbruch-Zeile).
- `test_dtstamp_uses_given_value`: `DTSTAMP:20261101T080000Z`.
- `test_uid_is_stable_and_scoped_to_host`: zweimal `build()` → identische `UID:`-Zeile, endet auf `@example.org`.
- `test_duplicate_events_get_suffixed_uid`: zwei identische Events → zweite UID = erste UID mit `-2` vor `@`.
- `test_lines_end_with_crlf_and_are_folded_at_75_octets`: Beschreibung 300 × `x` → jede Zeile (Split an `"\r\n"`) ≤ 75 Bytes (`strlen`), Fortsetzungszeilen beginnen mit Leerzeichen, `unfold()` ergibt `DESCRIPTION:` + 300 × `x`; kein nacktes `"\n"` ohne vorangehendes `"\r"`.
- `test_folding_never_splits_multibyte_characters`: Beschreibung 200 × `ü` → jede physische Zeile ist gültiges UTF-8 (`mb_check_encoding`), ≤ 75 Bytes.
- `test_filter_from_month_keeps_current_month_onwards`: `$today '2026-11-10'`; Events `2026-10-31` (raus), `2026-11-01` (drin), `2026-10-30` mit `end_date '2026-11-02'` (drin), `2026-10-01` mit `end_date '2026-10-31'` (raus), `2026-12-01` (drin); Ergebnis-Keys `0..2`.
- `test_webcal_url_replaces_scheme`: `https://x.de/?rest_route=/a&b=1` → `webcal://x.de/?rest_route=/a&b=1`; `http://x.de/f` → `webcal://x.de/f`.
- `test_google_url_encodes_query_string`: `google_url( 'https://x.de/?rest_route=/divi-csv-events/v1/ics&post_id=5&n=0' )` === `'https://calendar.google.com/calendar/render?cid=webcal%3A%2F%2Fx.de%2F%3Frest_route%3D%2Fdivi-csv-events%2Fv1%2Fics%26post_id%3D5%26n%3D0'`.

- [ ] **Step 2: Tests laufen lassen, Fehlschlag prüfen**

Run: `vendor/bin/phpunit tests/phpunit/unit/IcsBuilderTest.php`
Expected: FAIL / Error „Class "DiviCsvEvents\Includes\IcsBuilder" not found“.

- [ ] **Step 3: `includes/IcsBuilder.php` implementieren**

Kopf wie `SchemaBuilder.php` (Docblock „Pure“, `@since 1.8.0`, ABSPATH-Guard). Keine WordPress-Funktionen. Konstanten `DEFAULT_DURATION_MINUTES = 180`, `REFRESH = 'PT6H'`, `PRODID = '-//Divi CSV Events//DE'`.
- Reihenfolge der Kalenderkopf-Zeilen: `BEGIN:VCALENDAR`, `VERSION:2.0`, `PRODID`, `CALSCALE:GREGORIAN`, `METHOD:PUBLISH`, `X-WR-CALNAME`, ggf. `X-WR-TIMEZONE`, `REFRESH-INTERVAL;VALUE=DURATION:PT6H`, `X-PUBLISHED-TTL:PT6H`.
- VEVENT: `UID`, `DTSTAMP`, `DTSTART`, `DTEND`, `SUMMARY`, optional `LOCATION`, `DESCRIPTION`, `URL` (URL unescaped, nur Faltung).
- UID: `md5( date . '|' . start_time . '|' . title )`, bei Wiederholung derselben Basis `-2`, `-3` …, dann `@` . `$host`.
- Lokale Zeit → UTC: `new \DateTimeImmutable( "$date $time:00", $tz )->setTimezone( UTC )->format( 'Ymd\THis\Z' )`.
- Escaping (Reihenfolge wichtig): `\` → `\\`, dann `;` → `\;`, `,` → `\,`, `\r\n`/`\r`/`\n` → `\n`.
- Faltung: Zeile in Stücke von höchstens 75 Bytes (erste) bzw. 74 Bytes + führendes Leerzeichen (Folgezeilen) schneiden, Schnittstelle per `mb_strcut()` (schneidet nie in ein Mehrbyte-Zeichen), mit `"\r\n"` verbinden.

- [ ] **Step 4: Tests laufen lassen**

Run: `vendor/bin/phpunit tests/phpunit/unit/IcsBuilderTest.php --testdox`
Expected: alle PASS. Danach `composer test`: alle bestehenden Tests weiter grün.

- [ ] **Step 5: Commit**

```bash
git add includes/IcsBuilder.php tests/phpunit/unit/IcsBuilderTest.php
git commit -m "feat: IcsBuilder für iCalendar-Feed"
```

---

### Task 2: `IcsFeed` und REST-Route `GET divi-csv-events/v1/ics`

**Files:**
- Create: `includes/IcsFeed.php`
- Modify: `includes/RestApi.php` (Route im bestehenden `rest_api_init`-Callback, Filter `rest_pre_serve_request`, Docblock oben um die Route ergänzen)
- Test: `tests/phpunit/unit/IcsFeedTest.php`

**Interfaces:**
- Consumes: `IcsBuilder::build()`, `IcsBuilder::filter_from_month()` (Task 1); `CsvParser::parseUrl( $url, 'all', 0, true, 1 )` / `CsvParser::parseString( $text, 'all', 0, true, 1 )`; `validate_csv_url()` aus `RestApi.php` (Namespace-Funktion `DiviCsvEvents\Includes\validate_csv_url`).
- Produces:
  - `IcsFeed::find_paste_blocks( array $blocks ): array`: rein. Durchläuft `parse_blocks()`-Arrays rekursiv (`innerBlocks`) in Dokumentreihenfolge und liefert die `attrs` aller Blöcke mit `blockName === 'dcsve/csv-events'`, deren `csvSourceMode.innerContent.desktop.value.mode === 'paste'` und deren `csvContent.innerContent.desktop.value.content` nicht leer ist. Liste, Keys `0..n`.
  - `IcsFeed::paste_index( int $post_id, string $csv_content ): ?int`: Position des ersten Paste-Blocks mit identischem Inhalt im öffentlichen Beitrag, sonst `null` (auch wenn der Beitrag nicht öffentlich ist). `parse_blocks`-Ergebnis pro `post_id` statisch gecacht.
  - `IcsFeed::file_feed_url( string $csv_url, string $name ): ?string`: `null`, wenn `attachment_url_to_postid()` 0 liefert.
  - `IcsFeed::paste_feed_url( int $post_id, int $n, string $name ): string`
  - Beide URLs: `add_query_arg( rawurlencode`-te Parameter, `rest_url( 'divi-csv-events/v1/ics' ) )`; `name` nur, wenn nicht leer.
  - `IcsFeed::rest_get_ics( \WP_REST_Request $request ): \WP_REST_Response`
  - Konstante `IcsFeed::ROUTE = '/ics'`.

- [ ] **Step 1: Failing tests schreiben**

`DiviCsvEvents\Tests\Unit\IcsFeedTest`, Helper `block( string $mode, string $content, array $inner = [] )` liefert `[ 'blockName' => 'dcsve/csv-events', 'attrs' => [ 'csvSourceMode' => …mode, 'csvContent' => …content ], 'innerBlocks' => $inner ]`, plus ein Helper für Fremdblöcke (`'divi/section'`, `'divi/row'` mit `innerBlocks`).
- `test_find_paste_blocks_recurses_into_inner_blocks`: Section → Row → Paste-Block `"A"` → Ergebnis hat 1 Element mit Inhalt `"A"`.
- `test_find_paste_blocks_ignores_file_mode_and_empty_content`: File-Block, Paste-Block mit `''`, Paste-Block `"B"` → nur `"B"`, Index 0.
- `test_find_paste_blocks_keeps_document_order_and_duplicates`: `"A"`, verschachtelt `"B"`, `"A"` → Inhalte `["A","B","A"]`.
- `test_find_paste_blocks_ignores_other_block_names`: `core/paragraph` mit gleichen attrs → leer.

- [ ] **Step 2: Fehlschlag prüfen**

Run: `vendor/bin/phpunit tests/phpunit/unit/IcsFeedTest.php`
Expected: Error „Class "DiviCsvEvents\Includes\IcsFeed" not found“.

- [ ] **Step 3: `IcsFeed.php` implementieren**

`rest_get_ics()`:
1. Quelle bestimmen: `csv_url` gesetzt → File-Mode (Validierung erledigt die Route-Arg-Definition), DTSTAMP aus `get_post( attachment_url_to_postid( $url ) )->post_modified_gmt`. Sonst `post_id` + `n` → `get_post()`; nicht vorhanden, nicht `publish`, `post_password` gesetzt oder Post-Type nicht `is_post_type_viewable()` → 404 „Calendar not found.“; `find_paste_blocks( parse_blocks( $post->post_content ) )[ $n ]` fehlt → 404; DTSTAMP aus `$post->post_modified_gmt`. Keins von beiden → 400 „Either csv_url or post_id and n are required.“
2. Transient `dcsve_ics_` . `md5( wp_json_encode( [ csv_url, post_id, n, name, wp_date( 'Y-m' ), DTSTAMP ] ) )`, 5 Minuten (`5 * MINUTE_IN_SECONDS`). Treffer → direkt zurück.
3. Events über `CsvParser` (s. o.); `['error']` → 400 mit der Fehlermeldung als Text.
4. `IcsBuilder::filter_from_month( $events, wp_date( 'Y-m-d' ) )`, dann `IcsBuilder::build( $events, $name ?: get_bloginfo( 'name' ), wp_parse_url( home_url(), PHP_URL_HOST ), wp_timezone(), $dtstamp )`.
5. Antwort `new \WP_REST_Response( $ics, 200, [ 'Content-Type' => 'text/calendar; charset=utf-8', 'Content-Disposition' => 'inline; filename="termine.ics"', 'Cache-Control' => 'public, max-age=300' ] )`. Fehlerantworten mit `'Content-Type' => 'text/plain; charset=utf-8'`. Fehlermeldungen englisch hinter `__()` wie in `RestApi.php`.

- [ ] **Step 4: Route und Rohausgabe in `RestApi.php`**

Im bestehenden `rest_api_init`-Callback: `register_rest_route( 'divi-csv-events/v1', IcsFeed::ROUTE, [ 'methods' => 'GET', 'callback' => [ IcsFeed::class, 'rest_get_ics' ], 'permission_callback' => '__return_true', 'args' => [ csv_url (optional, esc_url_raw, validate_callback validate_csv_url nur wenn nicht leer), post_id (integer, absint), n (integer, absint), name (string, sanitize_text_field, danach mb_substr auf 100) ] ] )`.
Filter `rest_pre_serve_request` (Priorität 10, 4 Argumente): wenn `$request->get_route() === '/divi-csv-events/v1/ics'` und `is_string( $result->get_data() )` → `echo $result->get_data(); return true;` (Kommentar: Rohtext statt JSON, Header sind schon gesendet). Sonst `$served` unverändert zurück.

- [ ] **Step 5: Unit-Tests laufen lassen**

Run: `composer test`
Expected: alle PASS.

- [ ] **Step 6: Im Playground prüfen (File-Mode und Fehlerfälle)**

`npm run build`, `zsh -lc 'wpup'`, eine CSV mit Terminen im Oktober, November und Dezember 2026 über die Mediathek hochladen (z. B. per `wp-playground-cli`-Admin oder Browser), dann mit Cookie-Jar:
`curl -s -c /tmp/j -b /tmp/j -L -D - 'http://127.0.0.1:8881/?rest_route=/divi-csv-events/v1/ics&csv_url=<URL>&name=Vereinstermine'`
Expected: `Content-Type: text/calendar; charset=utf-8`, Body beginnt mit `BEGIN:VCALENDAR`, keine Anführungszeichen/JSON-Escapes, Oktober-Termine fehlen, `X-WR-CALNAME:Vereinstermine`. Ohne Parameter → 400 als Klartext. `post_id=999999&n=0` → 404. Datei-URL außerhalb der Mediathek → 400.

- [ ] **Step 7: Paste-Mode im Playground mit echtem Divi prüfen**

Seite mit dem Modul im Paste-Mode in Divi anlegen und veröffentlichen. `post_content` ansehen (`wp-playground-cli` oder REST `/?rest_route=/wp/v2/pages/<id>&context=edit` mit Cookie): Blockname `dcsve/csv-events` bestätigen und dass `csvContent.innerContent.desktop.value.content` per `parse_blocks` identisch mit dem gespeicherten Text ist. Dann `…&post_id=<id>&n=0` → gültiges ICS. Entwurf/Passwortschutz → 404. Weicht Blockname oder Attributpfad ab: `find_paste_blocks` und Tests anpassen, Abweichung in `docs/architektur.md` notieren.

- [ ] **Step 8: Commit**

```bash
git add includes/IcsFeed.php includes/RestApi.php tests/phpunit/unit/IcsFeedTest.php
git commit -m "feat: REST-Route für iCalendar-Feed (File- und Paste-Mode)"
```

---

### Task 3: Option `showSubscribe` und Buttons in allen Renderern

**Files:**
- Modify: `src/components/csv-events-module/module.json` (Default in `eventSettings.default…value` neben `showPrint`; Feld in `settings.innerContent.items`)
- Modify: `src/components/csv-events-module/module-default-render-attributes.json`
- Modify: `src/components/csv-events-module/types.ts` (neben `showPrint?: string;`)
- Modify: `modules/CsvEventsModule/CsvEventsModuleTrait/RenderCallbackTrait.php` (Einstellungen ab Z. 55, untere Leiste Z. 205–207)
- Modify: `src/components/csv-events-module/edit.tsx` (Z. 336–340 und 561)
- Modify: `src/components/csv-events-module/module.scss` (`&__print--bottom`, `&__btn`)

**Interfaces:**
- Consumes: `IcsFeed::file_feed_url()`, `IcsFeed::paste_feed_url()`, `IcsFeed::paste_index()` (Task 2); `IcsBuilder::webcal_url()`, `IcsBuilder::google_url()` (Task 1).
- Produces: Markup der unteren Leiste (für Doku in Task 4):
  `<div class="dcsve_csv_events__print dcsve_csv_events__print--bottom">[Druck-Button]<a class="dcsve_csv_events__btn dcsve_csv_events__btn-subscribe" href="webcal://…">Kalender abonnieren</a><a class="dcsve_csv_events__btn dcsve_csv_events__btn-google" href="https://calendar.google.com/…" target="_blank" rel="noopener noreferrer">Google Kalender</a></div>`

- [ ] **Step 1: module.json, Defaults, Typen**

Feld `showSubscribe`: `groupSlug "contentDisplay"`, `priority 93` (nach den Druck-Feldern), `subName "showSubscribe"`, `label "Show Calendar Subscription"`, `description "Adds \"Subscribe\" and \"Google Calendar\" buttons below the events. Visitors subscribe to all events from the start of the current month; calendars update automatically (Google Calendar may take up to 24 hours)."`, `features` alle `false`, `component divi/toggle`, also wie `showPrint`. Default `"showSubscribe": "off"` in module.json und `module-default-render-attributes.json`; `showSubscribe?: string;` in `types.ts`.

- [ ] **Step 2: PHP rendern**

In `render_callback` nach `$print_button`: `$show_subscribe = self::is_on( $settings['showSubscribe'] ?? 'off' );`. Nach dem CSV-Parsen, nur wenn `$show_subscribe && ! $csv_error`:
- `$name` = Überschrift wie bei `'heading'` in der Config (`wp_strip_all_tags(...)`).
- Paste-Mode mit Inhalt: `$n = IcsFeed::paste_index( (int) get_the_ID(), $csv_content )`; `null` → keine Buttons; sonst `IcsFeed::paste_feed_url(...)`.
- File-Mode mit URL: `IcsFeed::file_feed_url( $csv_url, $name )`; `null` → keine Buttons.
- Neue private statische Methode `subscribe_buttons( string $feed_url ): string` baut die beiden `<a>` aus dem Interfaces-Block, `href` per `esc_url( …, [ 'webcal', 'https' ] )` (ohne das Protokoll-Argument entfernt `esc_url` `webcal://`), Texte `esc_html__()`.
Untere Leiste: Bedingung wird `$print_bottom || '' !== $subscribe_html`, Inhalt `( $print_bottom ? $print_button : '' ) . $subscribe_html`.

- [ ] **Step 3: Builder-Preview**

`edit.tsx`: `const showSubscribe = isOn(settings.showSubscribe, false);` Zwei `<span>` mit denselben Klassen wie die `<a>` und den Texten über `__()`. Untere Leiste rendert bei `printBottom || showSubscribe`, Druck-Span nur bei `printBottom`. Keine Link-Logik in der Preview.

- [ ] **Step 4: SCSS**

`&__print--bottom` bekommt `gap: 8px; flex-wrap: wrap;`. Für Links in `&__btn`: `text-decoration: none; display: inline-block;` (gilt auch für `<span>` in der Preview, harmlos). Hover wie bestehende Buttons.

- [ ] **Step 5: Build und Typprüfung**

Run: `npm run build && npx tsc --noEmit`
Expected: Build ohne Fehler; `tsc` ohne neue Fehler gegenüber `main` (vorher einmal auf `main` laufen lassen, falls schon Fehler existieren).

- [ ] **Step 6: Im Playground prüfen**

Auf der Seite aus Task 2 (Paste) und einer zweiten Seite im File-Mode `showSubscribe` einschalten. Prüfen per Seiten-HTML (curl) und einem Playwright-Screenshot (deviceScaleFactor 1):
- Buttons unten, Reihenfolge Drucken, Kalender abonnieren, Google Kalender, wenn `printPosition` bottom/both; nur die zwei Abo-Buttons bei `top` oder ausgeschaltetem Druck.
- `href` beginnt mit `webcal://127.0.0.1:8881/?rest_route=/divi-csv-events/v1/ics&` bzw. `https://calendar.google.com/calendar/render?cid=webcal%3A%2F%2F`; `&amp;` im HTML ist korrekt escaped.
- Der `webcal`-Link liefert per curl (Schema auf `http` zurückgesetzt) gültiges ICS.
- Filterklick (Period-Button) lässt die untere Leiste unverändert.
- Option aus → keine Abo-Buttons, Markup identisch zu vorher.
- Im Visual Builder erscheinen die zwei Spans, wenn die Option an ist.

- [ ] **Step 7: Commit**

```bash
git add src/components/csv-events-module/module.json src/components/csv-events-module/module-default-render-attributes.json src/components/csv-events-module/types.ts src/components/csv-events-module/edit.tsx src/components/csv-events-module/module.scss modules/CsvEventsModule/CsvEventsModuleTrait/RenderCallbackTrait.php
git commit -m "feat: Buttons für Kalender-Abo und Google Kalender"
```

---

### Task 4: Übersetzungen, Version 1.8.0, Doku

**Files:**
- Modify: `languages/divi-csv-events.pot`, `languages/divi-csv-events-en_US.po`, `languages/divi-csv-events-en_US.mo`
- Modify: `package.json`, `divi-csv-events.php` (Header `Version:` und `DCSVE_VERSION`)
- Modify: `docs/architektur.md`, `docs/dateien.md`, `CLAUDE.md` („aktuell v1.7.5“), `PROJECT_CONTEXT.md` (Versionshistorie, falls dort geführt)

**Interfaces:**
- Consumes: alle neuen `__()`-Strings aus Task 2 und 3.
- Produces: nichts für andere Tasks.

- [ ] **Step 1: Strings ergänzen**

In `.pot` und `.po` (Format der vorhandenen Einträge, Quellverweise mit Datei:Zeile) die neuen msgids: „Kalender abonnieren“ → „Subscribe to Calendar“, „Google Kalender“ → „Google Calendar“; die englischen Fehlermeldungen aus `IcsFeed` mit identischem `msgstr`, wie es die `.po` für bestehende englische REST-Meldungen macht (vorher nachsehen und angleichen).

- [ ] **Step 2: `.mo` bauen**

Run: `msgfmt -o languages/divi-csv-events-en_US.mo languages/divi-csv-events-en_US.po && msgfmt -c --check-format -o /dev/null languages/divi-csv-events-en_US.po`
Expected: kein Fehler.

- [ ] **Step 3: Version 1.8.0**

`package.json` `"version": "1.8.0"`, Plugin-Header `Version:     1.8.0`, `define( 'DCSVE_VERSION', '1.8.0' );`.
Check: `grep -rn '1\.7\.5' package.json divi-csv-events.php` → keine Treffer.

- [ ] **Step 4: Doku**

`docs/architektur.md`: neuer Absatz „Kalender-Abo“ unter REST/Client-Interaktion (Route, Parameter, Index-Logik im Paste-Mode und warum, Monatsfilter, UTC, Cache, Rohausgabe über `rest_pre_serve_request`, Theme-Builder-Grenze, URL ist fester Vertrag); `showSubscribe` in die Liste der `eventSettings` aufnehmen. `docs/dateien.md`: Zeilen für `includes/IcsBuilder.php` und `includes/IcsFeed.php`. `CLAUDE.md`: Version auf v1.8.0, im Architekturüberblick eine Zeile zu `IcsBuilder`/`IcsFeed`; unter Tests ergänzen, dass `IcsBuilder` und `IcsFeed::find_paste_blocks` unit-testbar sind.

- [ ] **Step 5: Gesamtprüfung**

Run: `composer test && npm run zip`
Expected: alle Tests grün, `divi-csv-events-v1.8.0.zip` entsteht mit Top-Level-Ordner `divi-csv-events/` und enthält `includes/IcsBuilder.php` und `includes/IcsFeed.php` (`unzip -l divi-csv-events-v1.8.0.zip | grep Ics`). Nach `npm run zip` `composer install` erneut ausführen, damit PHPUnit wieder da ist. Das ZIP nicht committen.

- [ ] **Step 6: Commit**

```bash
git add languages/ package.json divi-csv-events.php docs/architektur.md docs/dateien.md CLAUDE.md PROJECT_CONTEXT.md
git commit -m "chore: Version 1.8.0, Übersetzungen und Doku für Kalender-Abo"
```

---

Danach gilt die Projektregel aus `~/Developer/CLAUDE.md`: `/code-review medium` über den Branch-Diff zu `main`, Befunde beheben oder begründen, Tests und Build erneut, dann Dennis berichten. Kein Merge, kein Release ohne seine Freigabe.
